<?php
/**
 * Purchase Orders JSON API.
 * GET    ?id=<id>  -> single purchase order
 * GET    (no id)   -> list (scoped to active company)
 * POST             -> create (JSON or form body), mirrors pages/purchaseorderform.php exactly
 * PUT    ?id=<id>  -> update, mirrors pages/purchaseorderform.php exactly. If status changes into or
 *                      out of 'received' (including via this plain field edit, not just the dedicated
 *                      "Mark Received" action below), raw material stock and the Purchases/GST Input
 *                      Credit/Accounts Payable ledger postings are reversed and/or re-applied so they
 *                      never go out of sync with the status field.
 * DELETE ?id=<id>  -> delete. If the PO was 'received', reverses its stock and ledger postings first.
 *
 * "Mark Received" (pages/purchaseorders.php action=receive) is a distinct workflow action from this
 * list+form pair, but shares the same purchasing_po_apply_received()/purchasing_po_reverse_received()
 * helpers (includes/modules/purchasing.php) so both paths post identically and never duplicate entries.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_register_unit_option() when a line edits its material's unit

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$co = current_company();

function purchaseorders_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function purchaseorders_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Scoped purchase order lookup (mirrors purchasing_require() but returns null instead of redirecting). */
function purchaseorders_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('purchaseOrders', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

/**
 * Parse+validate the posted `lineItems` array (one per item/material). Returns [cleanLines, error];
 * cleanLines is [] on error. Each clean line: ['item'=>string,'qty'=>float,'rate'=>float,'amount'=>float,
 * 'materialId'=>?string,'gstPct'=>float]. Qty must be a whole number (no decimals), matching the old
 * single-field Quantity rule. gstPct is each line's own total GST % (split evenly into CGST/SGST for
 * that line) - lines are not forced to share a single order-level rate.
 */
function purchaseorders_api_validate_lines(array $in): array {
    $raw = is_array($in['lineItems'] ?? null) ? $in['lineItems'] : [];
    $lines = [];
    $linkLines = [];
    $linkedMaterialIds = [];
    // materialId => unit a line asked to set on that material (Material Master's own Unit, the single
    // value used everywhere else) - only meaningful for a material that doesn't have a real unit yet,
    // since the form locks this choice once a material's own unit is already known.
    $materialUnitEdits = [];
    $error = null;
    foreach ($raw as $l) {
        if (!is_array($l)) continue;
        $n = count($lines) + 1;
        $item = trim((string)($l['item'] ?? ''));
        $qtyRaw = trim((string)($l['qty'] ?? ''));
        $rateRaw = trim((string)($l['rate'] ?? ''));
        $materialId = trim((string)($l['materialId'] ?? ''));
        $gstRaw = trim((string)($l['gst'] ?? ''));
        $unitRaw = trim((string)($l['unit'] ?? ''));
        if ($item === '' && $qtyRaw === '' && $rateRaw === '') continue; // skip a fully-blank trailing row
        if ($item === '') { $error = "Line $n: item is required"; break; }
        if (mb_strlen($item) > 150) { $error = "Line $n: item must be at most 150 characters"; break; }
        if ($qtyRaw === '' || !is_numeric($qtyRaw) || str_contains($qtyRaw, '.') || (float)$qtyRaw != (int)$qtyRaw) { $error = "Line $n: quantity must not contain decimal values"; break; }
        if ((int)$qtyRaw <= 0) { $error = "Line $n: quantity must be greater than 0"; break; }
        if ($rateRaw === '' || !is_numeric($rateRaw) || (float)$rateRaw < 0) { $error = "Line $n: rate must be a valid non-negative number"; break; }
        if ($gstRaw !== '' && ($e = purchasing_num_error($gstRaw, "Line $n GST %", 0, 100, false))) { $error = $e; break; }
        if ($unitRaw !== '' && ($e = purchasing_len_error($unitRaw, "Line $n unit", 20))) { $error = $e; break; }
        // Trust the material name from the linked Material Master record over free-typed text, so the
        // dropdown's chosen record and the stored item name never drift apart.
        if ($materialId !== '') {
            $mat = purchasing_company_material($materialId);
            if (!$mat) { $error = "Line $n: selected material was not found in Material Master"; break; }
            if (isset($linkedMaterialIds[$materialId])) { $error = '"' . ($mat['name'] ?? $item) . '" is added on more than one line - each material can only appear once'; break; }
            $item = (string)($mat['name'] ?? $item);
            // Every material used on a saved PO is auto-fetched into the vendor's own Item / Material
            // Supply List (Vendor Master) - no manual step. A material already in that vendor's supply
            // list is left untouched (purchasing_link_vendor_material() no-ops), so this never
            // overwrites a rate/GST% the vendor's own form explicitly set.
            if (!isset($linkedMaterialIds[$materialId])) {
                $linkedMaterialIds[$materialId] = true;
                $linkLines[] = ['materialId' => $materialId, 'qty' => (float)$qtyRaw, 'rate' => (float)$rateRaw, 'gstPct' => $gstRaw !== '' ? (float)$gstRaw : 0.0];
            }
            if ($unitRaw !== '') $materialUnitEdits[$materialId] = $unitRaw;
        }
        $lines[] = ['item' => $item, 'qty' => (float)$qtyRaw, 'rate' => (float)$rateRaw, 'amount' => round((float)$qtyRaw * (float)$rateRaw, 2), 'materialId' => $materialId ?: null, 'gstPct' => $gstRaw !== '' ? (float)$gstRaw : 0.0];
    }
    if (!$error && !$lines) $error = 'Please add at least one line item';
    return [$error ? [] : $lines, $error, $error ? [] : $linkLines, $error ? [] : $materialUnitEdits];
}

/**
 * Validate the Vendor Details section (saved back onto the vendor's own master record, not the PO).
 * Returns [vendorData, error].
 */
function purchaseorders_api_validate_vendor_details(array $in): array {
    $g = fn($k) => trim((string)($in[$k] ?? ''));
    $contactPerson = $g('poVendorContact');
    $email = $g('poVendorEmail');
    $altPhone = preg_replace('/\D/', '', $g('poVendorAltPhone'));
    $gstin = strtoupper($g('poVendorGstin'));
    $pan = strtoupper($g('poVendorPan'));
    $address = $g('poVendorAddress');
    $city = $g('poVendorCity');
    $state = $g('poVendorState');
    $pincode = preg_replace('/\D/', '', $g('poVendorPincode'));
    // Vendor's own Shipping Address (same shape as pages/vendorform.php's "same as billing" fields) -
    // saved back onto the vendor's record, not the PO.
    $sameShip = !empty($in['poVendorSameShip']);
    $shipAddress = $sameShip ? $address : $g('poVendorShipAddress');
    $shipCity = $sameShip ? $city : $g('poVendorShipCity');
    $shipState = $sameShip ? $state : $g('poVendorShipState');
    $shipPincode = $sameShip ? $pincode : preg_replace('/\D/', '', $g('poVendorShipPincode'));

    $err = null;
    if ($contactPerson === '') $err = 'Vendor Contact Person is required';
    elseif ($e = validate_email($email, true, 'Vendor Email')) $err = $e;
    elseif ($e = validate_phone($altPhone, false, 'Vendor Alternate Phone')) $err = $e;
    elseif ($e = validate_gstin($gstin, true, 'Vendor GSTIN')) $err = $e;
    elseif ($pan !== '' && ($e = validate_pan($pan, false, 'Vendor PAN'))) $err = $e;
    elseif ($address === '') $err = 'Vendor Address is required';
    elseif ($city === '') $err = 'Vendor City is required';
    elseif ($state === '') $err = 'Vendor State is required';
    elseif ($e = validate_pincode($pincode, true, 'Vendor Pincode')) $err = $e;
    elseif ($shipAddress === '') $err = 'Vendor Shipping Address is required';
    elseif ($shipCity === '') $err = 'Vendor Shipping City is required';
    elseif ($shipState === '') $err = 'Vendor Shipping State is required';
    elseif ($e = validate_pincode($shipPincode, true, 'Vendor Shipping Pincode')) $err = $e;
    else $err = purchasing_first_error([
        purchasing_len_error($contactPerson, 'Vendor Contact Person', 100),
        purchasing_len_error($email, 'Vendor Email', 100),
        purchasing_len_error($altPhone, 'Vendor Alternate Phone', 30),
        purchasing_len_error($gstin, 'Vendor GSTIN', 20),
        purchasing_len_error($pan, 'Vendor PAN', 20),
        purchasing_len_error($address, 'Vendor Address', 2000),
        purchasing_len_error($city, 'Vendor City', 60),
        purchasing_len_error($state, 'Vendor State', 60),
        purchasing_len_error($pincode, 'Vendor Pincode', 10),
        purchasing_len_error($shipAddress, 'Vendor Shipping Address', 2000),
        purchasing_len_error($shipCity, 'Vendor Shipping City', 60),
        purchasing_len_error($shipState, 'Vendor Shipping State', 60),
        purchasing_len_error($shipPincode, 'Vendor Shipping Pincode', 10),
    ]);

    $vendorData = [
        'contactPerson' => $contactPerson, 'email' => $email, 'altPhone' => $altPhone,
        'gstin' => $gstin, 'pan' => $pan, 'address' => $address,
        'city' => $city, 'state' => $state, 'pincode' => $pincode,
        'shippingAddress' => $shipAddress, 'shippingCity' => $shipCity,
        'shippingState' => $shipState, 'shippingPincode' => $shipPincode,
        'sameShip' => $sameShip ? 1 : 0,
    ];
    return [$vendorData, $err];
}

/**
 * Validate + build the data array for create/update. $po is null on create.
 * Returns [data, error, vendorData, linkLines, materialUnitEdits].
 */
function purchaseorders_api_validate(array $in, ?array $po): array {
    $g = fn($k, $d = '') => trim((string)($in[$k] ?? $d));
    $vendorId = $g('poVendor');
    [$lines, $lineError, $linkLines, $materialUnitEdits] = purchaseorders_api_validate_lines($in);
    [$vendorData, $vendorErr] = purchaseorders_api_validate_vendor_details($in);
    $terms = trim((string)($in['poTerms'] ?? ''));
    if ($terms === '' && $vendorId !== '' && !$po) $terms = (string)(purchasing_vendor($vendorId)['termsConditions'] ?? '');

    $paymentTerms = $g('poPaymentTerms');
    $referenceNo = $g('poReferenceNo');
    $otherReferences = $g('poOtherReferences');
    $dispatchedThrough = $g('poDispatchedThrough');
    $destination = $g('poDestination');
    $orderDateRaw = $g('poOrderDate');
    $expectedDateRaw = $g('poExpectedDate');
    $advanceRaw = $g('poAdvanceAmount', '0');
    $err = null;
    if ($vendorId === '') $err = db_scoped('vendors') ? 'Please select a vendor' : 'Please add a vendor first';
    elseif (!purchasing_company_vendor($vendorId)) $err = 'The selected vendor was not found in this company';
    elseif ($lineError) $err = $lineError;
    elseif ($vendorErr) $err = $vendorErr;
    elseif ($orderDateRaw === '') $err = 'Order date is a mandatory field';
    elseif (!purchasing_date_ok($orderDateRaw)) $err = 'Order date is not a valid date';
    elseif (!$po && $expectedDateRaw !== '' && $expectedDateRaw <= today()) $err = 'Expected date must be a future date';
    elseif ($expectedDateRaw !== '' && !purchasing_date_ok($expectedDateRaw)) $err = 'Expected date is not a valid date';
    elseif ($orderDateRaw !== '' && $expectedDateRaw !== '' && $expectedDateRaw < $orderDateRaw) $err = 'Expected date cannot be before the order date';
    else $err = purchasing_first_error([
        purchasing_len_error($terms, 'Terms & conditions', 5000),
        purchasing_len_error($paymentTerms, 'Mode/Terms of payment', 100),
        purchasing_len_error($referenceNo, 'Reference no.', 100),
        purchasing_len_error($otherReferences, 'Other references', 100),
        purchasing_len_error($dispatchedThrough, 'Dispatched through', 100),
        purchasing_len_error($destination, 'Destination', 100),
        purchasing_num_error($advanceRaw, 'Advance amount', 0, 9999999999, false),
    ]);

    $status = in_array($g('poStatus'), ['sent', 'partial', 'received'], true) ? $g('poStatus') : 'sent';
    $itemAmount = round(array_sum(array_column($lines, 'amount')), 2);
    $aggQty = array_sum(array_column($lines, 'qty'));
    $itemNames = implode(', ', array_column($lines, 'item'));
    // Downstream goods-receipt tracking (purchasing_po_received_qty/purchasing_po_receive_goods) still
    // works off one flat qty+rate per PO; a single blended rate keeps its qty*rate math equal to the
    // true multi-line subtotal so partial-receipt amounts/ledger postings stay correct either way.
    $rate = count($lines) === 1 ? $lines[0]['rate'] : ($aggQty > 0 ? round($itemAmount / $aggQty, 4) : 0.0);
    // Each line carries its own GST % (split evenly CGST/SGST), so the order-level cgstRate/sgstRate
    // stored below is the blended effective rate derived from the real per-line amounts - every
    // existing consumer that reads subtotal * cgstRate/100 still gets the exact correct total.
    $subtotal = $itemAmount;
    $totalCgstAmt = 0.0; $totalSgstAmt = 0.0;
    foreach ($lines as $l) {
        $lineTotal = (float)($l['amount'] ?? 0);
        $halfGst = ($l['gstPct'] ?? 0.0) / 2;
        $totalCgstAmt += $lineTotal * $halfGst / 100;
        $totalSgstAmt += $lineTotal * $halfGst / 100;
    }
    $cgstRate = $subtotal > 0 ? round($totalCgstAmt / $subtotal * 100, 4) : 0.0;
    $sgstRate = $subtotal > 0 ? round($totalSgstAmt / $subtotal * 100, 4) : 0.0;
    $cgstAmount = round($totalCgstAmt, 2);
    $sgstAmount = round($totalSgstAmt, 2);
    $grandTotal = round($subtotal + $cgstAmount + $sgstAmount, 2);
    $advanceAmount = is_numeric($advanceRaw) ? round((float)$advanceRaw, 2) : 0.0;
    if (!$err && $advanceAmount > $grandTotal + 0.005) {
        $err = 'Advance amount (' . inr($advanceAmount) . ') cannot exceed the order\'s own Grand Total (' . inr($grandTotal) . ')';
    }

    $data = [
        'vendorId' => $vendorId,
        'item' => $itemNames,
        'lineItems' => $lines,
        'qty' => $aggQty,
        'rate' => $rate,
        'cgstRate' => $cgstRate,
        'sgstRate' => $sgstRate,
        'subtotal' => $subtotal,
        'cgstAmount' => $cgstAmount,
        'sgstAmount' => $sgstAmount,
        'grandTotal' => $grandTotal,
        'advanceAmount' => $advanceAmount,
        'orderDate' => $orderDateRaw ?: today(),
        'expectedDate' => $expectedDateRaw,
        'termsConditions' => $terms,
        'status' => $status,
        'paymentTerms' => $paymentTerms,
        'referenceNo' => $referenceNo,
        'otherReferences' => $otherReferences,
        'dispatchedThrough' => $dispatchedThrough,
        'destination' => $destination,
    ];

    return [$data, $err, $vendorData, $linkLines, $materialUnitEdits];
}

/**
 * Per-line computed figures (ordered/received/pending/unstocked/unit) for the Receive Goods and Store
 * Inventory modals on pages/purchaseorders.php - mirrors that page's own $lineData computation exactly.
 */
function purchaseorders_api_line_data(array $p): array {
    $materialUnits = [];
    foreach (db_scoped('rawMaterials') as $m) $materialUnits[(string)$m['id']] = $m['unit'] ?? 'Kg';
    $out = [];
    foreach (purchasing_po_lines($p) as $line) {
        $mid = (string)($line['materialId'] ?? '');
        $ordered = (float)($line['qty'] ?? 0);
        $received = purchasing_po_line_received_qty($p, $mid);
        $pending = max(0, round($ordered - $received, 3));
        $unstocked = purchasing_po_line_unstocked_qty($p, $mid);
        $out[] = ['materialId' => $mid, 'item' => (string)($line['item'] ?? ''), 'ordered' => $ordered, 'received' => $received, 'pending' => $pending, 'unstocked' => $unstocked, 'unit' => $materialUnits[$mid] ?? 'Kg'];
    }
    return $out;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $p = purchaseorders_api_find($id);
        if (!$p) json_error('Purchase order not found.', 404);
        $p['orderedQty'] = (float)($p['qty'] ?? 0);
        $p['receivedQty'] = purchasing_po_received_qty($p);
        $p['pendingQty'] = purchasing_po_pending_qty($p);
        $p['unstockedQty'] = purchasing_po_unstocked_qty($p);
        $p['liveStatus'] = purchasing_po_live_status($p);
        $p['unit'] = purchasing_po_unit($p) ?: 'Kg';
        $p['vendorName'] = purchasing_vendor_name($p['vendorId'] ?? '');
        $p['receipts'] = is_array($p['receipts'] ?? null) ? $p['receipts'] : [];
        $p['lineData'] = purchaseorders_api_line_data($p);
        json_response(['purchaseOrder' => $p]);
    }
    $customerNamesById = [];
    foreach (db_scoped('customers') as $c) $customerNamesById[$c['id']] = $c['name'] ?? '';
    $soCustomerNames = [];
    foreach (db_scoped('saleOrders') as $s) $soCustomerNames[$s['id']] = $s['id'] . ' — ' . ($customerNamesById[$s['customerId'] ?? ''] ?? '');

    $list = db_scoped('purchaseOrders');
    foreach ($list as &$p) {
        $p['orderedQty'] = (float)($p['qty'] ?? 0);
        $p['receivedQty'] = purchasing_po_received_qty($p);
        $p['pendingQty'] = purchasing_po_pending_qty($p);
        $p['unstockedQty'] = purchasing_po_unstocked_qty($p);
        $p['liveStatus'] = purchasing_po_live_status($p);
        $p['unit'] = purchasing_po_unit($p) ?: 'Kg';
        $p['vendorName'] = purchasing_vendor_name($p['vendorId'] ?? '');
        $refNo = (string)($p['referenceNo'] ?? '');
        $p['soNoDisplay'] = $refNo !== '' ? ($soCustomerNames[$refNo] ?? $refNo) : '';
        $p['receipts'] = is_array($p['receipts'] ?? null) ? $p['receipts'] : [];
        $p['lineData'] = purchaseorders_api_line_data($p);
        // Debit confirmation modal figures: this PO's own returns/debit notes.
        $poReturns = db_where('returns', 'poId', $p['id']);
        $debitAmount = 0.0; $dnIds = [];
        foreach ($poReturns as $pr) {
            $debitAmount += (float)($pr['debitAmount'] ?? 0);
            if (!empty($pr['debitNoteId'])) $dnIds[] = (string)$pr['debitNoteId'];
        }
        $dnIds = array_values(array_unique($dnIds));
        $paidAmount = 0.0;
        foreach ($dnIds as $dnId) { $dn = db_find('debitNotes', $dnId); if ($dn) $paidAmount += (float)($dn['amount'] ?? 0); }
        $p['debitAmount'] = $debitAmount;
        $p['debitNoteIds'] = $dnIds;
        $p['debitPaidAmount'] = $paidAmount;
    }
    unset($p);
    json_response(['purchaseOrders' => $list]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = purchaseorders_api_input();

    // Check for goods receipt action
    $action = $in['action'] ?? '';
    if ($action === 'receive_goods') {
        $poId = trim((string)($in['id'] ?? $in['poId'] ?? ''));
        // `quantities` is [materialId => qty] for separately receiving each line item. A plain
        // `receivedQty`/`qty` is kept as a back-compat fallback for a single-line PO (applied to its
        // only line's material).
        $quantities = is_array($in['quantities'] ?? null) ? array_map('floatval', $in['quantities']) : [];
        if (!$quantities && isset($in['receivedQty'], $in['materialId'])) {
            $quantities = [(string)$in['materialId'] => (float)$in['receivedQty']];
        }
        $date = trim((string)($in['date'] ?? today()));
        $invoiceNo = trim((string)($in['invoiceNo'] ?? ''));
        $remarks = trim((string)($in['remarks'] ?? ''));
        $receivedBy = trim((string)($in['receivedBy'] ?? ''));

        $po = purchaseorders_api_find($poId);
        if (!$po) json_error('Purchase order not found.', 404);
        if (!$quantities) {
            $lines = purchasing_po_lines($po);
            if (count($lines) === 1 && isset($in['receivedQty'])) {
                $quantities = [(string)($lines[0]['materialId'] ?? '') => (float)$in['receivedQty']];
            }
        }

        try {
            $result = purchasing_po_receive_goods($po['id'], $quantities, $date, $invoiceNo, $remarks, $receivedBy);
            json_response([
                'ok' => true,
                'message' => 'Goods received successfully. Stock updated.',
                'po' => $result['po'],
                'receipts' => $result['receipts'],
                'receipt' => $result['receipt'],
                'rawMaterial' => $result['rawMaterial']
            ]);
        } catch (Throwable $ex) {
            json_error($ex->getMessage(), 400);
        }
    }

    [$data, $error, $vendorData, $linkLines, $materialUnitEdits] = purchaseorders_api_validate($in, null);
    if ($error) json_error($error, 400);

    try {
        $data['companyId'] = $co['id'];
        $data['id'] = db_tx(function () use ($co) {
            do { $newId = 'PO-' . $co['code'] . '-' . (500 + counter_next('po')); } while (db_find('purchaseOrders', $newId));
            return $newId;
        });

        // Link with matching raw material, preferring the first line's chosen Material Master record
        $firstLineMaterialId = $data['lineItems'][0]['materialId'] ?? null;
        $rm = purchasing_match_raw_material($co['id'], $data['item'] ?? '', $firstLineMaterialId ?: ($in['rawMaterialId'] ?? null));
        if ($rm) $data['rawMaterialId'] = $rm['id'];

        // On creation: stock is NOT increased. Initialized to 0 received.
        $data['receivedQty'] = 0.0;
        $data['pendingQty'] = (float)($data['qty'] ?? 0);
        $data['receipts'] = [];
        $data['status'] = 'sent';

        db_tx(function () use ($data, $vendorData, $linkLines, $materialUnitEdits) {
            db_save('purchaseOrders', $data);
            // Vendor Details section writes back to the vendor's own master record.
            $vendor = db_find('vendors', $data['vendorId']);
            if ($vendor) db_save('vendors', array_merge($vendor, $vendorData));
            // Every material used on this PO is auto-fetched into the vendor's own Item / Material
            // Supply List (no-ops for a material it already has).
            foreach ($linkLines as $l) purchasing_link_vendor_material($data['companyId'], $data['vendorId'], $l['materialId'], $l['qty'], $l['rate'], $l['gstPct']);
            // A line that picked a unit for its (newly-added, unit-less) material writes it back onto
            // that material's own Unit in Material Master, same as the Vendor form's supply-list rows.
            foreach ($materialUnitEdits as $mid => $newUnit) {
                $mat = db_find('rawMaterials', $mid);
                if ($mat && (string)($mat['unit'] ?? '') !== $newUnit) {
                    db_save('rawMaterials', array_merge($mat, ['unit' => $newUnit]));
                    stock_register_unit_option($newUnit);
                }
            }
            // This brand-new PO's own unpaid balance (Grand Total minus any Advance Amount) joins the
            // vendor's outstanding balance, same pool Vendor Payments pays down.
            purchasing_po_sync_vendor_outstanding('', 0.0, $data['vendorId'], purchasing_po_balance($data));
            // The advance itself is real cash leaving the bank right now (unlike the rest of the PO,
            // which isn't owed/posted until goods are actually received via GRN) - posted the same way
            // a Vendor Payment is, just tagged to this PO instead of a separate payment record.
            accounts_sync_entries('purchaseorder_advance', $data['id'], today(), 'Advance Paid - PO ' . $data['id'], [
                ['accountName' => 'Accounts Payable', 'accountType' => 'liability', 'drCr' => 'debit', 'amount' => (float)($data['advanceAmount'] ?? 0)],
                ['accountName' => 'Bank', 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => (float)($data['advanceAmount'] ?? 0)],
            ]);
        });
        json_response(['purchaseOrder' => $data], 201);
    } catch (Throwable $ex) {
        json_error('Could not save the purchase order. Please check the values and try again.', 500);
    }
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = purchaseorders_api_input();
    $id = purchaseorders_api_id($in);
    $po = purchaseorders_api_find($id);
    if (!$po) json_error('Purchase order not found.', 404);

    [$data, $error, $vendorData, $linkLines, $materialUnitEdits] = purchaseorders_api_validate($in, $po);
    if ($error) json_error($error, 400);

    // Prevent reducing ordered quantity below already received quantity
    $alreadyReceived = purchasing_po_received_qty($po);
    if ((float)($data['qty'] ?? 0) < $alreadyReceived) {
        $poApiUnit = purchasing_po_unit($po) ?: 'Kg';
        json_error("Ordered quantity cannot be less than already received quantity ({$alreadyReceived} {$poApiUnit}).", 400);
    }

    try {
        // This PO's own contribution to the vendor's outstanding balance, as it stood before this edit
        // - captured against the OLD record (and old vendor, in case the vendor itself is being
        // changed) before anything below overwrites it.
        $oldVendorId = (string)($po['vendorId'] ?? '');
        $oldBalance = purchasing_po_balance($po);

        $rec = array_merge($po, $data);
        $newOrdered = (float)($rec['qty'] ?? 0);
        $rec['receivedQty'] = $alreadyReceived;
        $rec['pendingQty'] = max(0.0, round($newOrdered - $alreadyReceived, 3));

        // Preserve status according to receipts unless explicitly marked received
        if ($rec['pendingQty'] <= 0.0001 && $alreadyReceived > 0) {
            $rec['status'] = 'received';
        } elseif ($alreadyReceived > 0) {
            $rec['status'] = 'partial';
        }

        // Link raw material if not set, preferring the first line's chosen Material Master record
        if (empty($rec['rawMaterialId'])) {
            $firstLineMaterialId = $rec['lineItems'][0]['materialId'] ?? null;
            $rm = purchasing_match_raw_material($co['id'], $rec['item'] ?? '', $firstLineMaterialId ?: null);
            if ($rm) $rec['rawMaterialId'] = $rm['id'];
        }

        db_tx(function () use ($rec, $vendorData, $linkLines, $materialUnitEdits, $oldVendorId, $oldBalance) {
            db_save('purchaseOrders', $rec);
            // Vendor Details section writes back to the vendor's own master record.
            $vendor = db_find('vendors', $rec['vendorId']);
            if ($vendor) db_save('vendors', array_merge($vendor, $vendorData));
            // Every material used on this PO is auto-fetched into the vendor's own Item / Material
            // Supply List (no-ops for a material it already has).
            foreach ($linkLines as $l) purchasing_link_vendor_material($rec['companyId'], $rec['vendorId'], $l['materialId'], $l['qty'], $l['rate'], $l['gstPct']);
            // A line that picked a unit for its (newly-added, unit-less) material writes it back onto
            // that material's own Unit in Material Master, same as the Vendor form's supply-list rows.
            foreach ($materialUnitEdits as $mid => $newUnit) {
                $mat = db_find('rawMaterials', $mid);
                if ($mat && (string)($mat['unit'] ?? '') !== $newUnit) {
                    db_save('rawMaterials', array_merge($mat, ['unit' => $newUnit]));
                    stock_register_unit_option($newUnit);
                }
            }
            // Move this PO's own contribution to what's owed from its old balance (and vendor, if that
            // changed) to its new one - never left double-counted on both, never dropped from either.
            purchasing_po_sync_vendor_outstanding($oldVendorId, $oldBalance, (string)$rec['vendorId'], purchasing_po_balance($rec));
            // Re-post the advance at whatever it is now - accounts_sync_entries() replaces the prior
            // posting outright, so an advance that changed (or was removed) never double-posts or lingers.
            accounts_sync_entries('purchaseorder_advance', $rec['id'], today(), 'Advance Paid - PO ' . $rec['id'], [
                ['accountName' => 'Accounts Payable', 'accountType' => 'liability', 'drCr' => 'debit', 'amount' => (float)($rec['advanceAmount'] ?? 0)],
                ['accountName' => 'Bank', 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => (float)($rec['advanceAmount'] ?? 0)],
            ]);
        });
        json_response(['purchaseOrder' => $rec]);
    } catch (Throwable $ex) {
        json_error('Could not save the purchase order. Please check the values and try again.', 500);
    }
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = purchaseorders_api_id($in);
    $p = purchaseorders_api_find($id);
    if (!$p) json_error('Purchase order not found.', 404);
    db_tx(function () use ($p) {
        // Reverse only actual received goods stock
        purchasing_po_reverse_received($p);
        // This PO's own unpaid balance comes back off the vendor's outstanding balance too - it's no
        // longer owed once the order itself is gone.
        purchasing_po_sync_vendor_outstanding((string)($p['vendorId'] ?? ''), purchasing_po_balance($p), '', 0.0);
        accounts_remove_entries('purchaseorder_advance', $p['id']);
        db_delete('purchaseOrders', $p['id']);
    });
    json_response(['ok' => true]);
}

if ($method !== '') json_error('Method not allowed', 405);
