<?php
/**
 * Sale Orders JSON API.
 * GET    ?id=<id>  -> single sale order
 * GET    (no id)   -> list (scoped to active company)
 * POST             -> create (JSON or form body), mirrors pages/saleorderform.php exactly
 * PUT    ?id=<id>  -> update, mirrors pages/saleorderform.php exactly
 * DELETE ?id=<id>  -> delete (blocked if dependencies exist), mirrors pages/saleorders.php exactly
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/accounts.php'; // accounts_sync_entries/accounts_remove_entries (Advance Received ledger posting)
require_once __DIR__ . '/../includes/modules/stock.php'; // STOCK_ALLOWED_EXT for the Sale Order Bill upload
require_once __DIR__ . '/../includes/modules/production.php'; // production_used_job_sources_has_removed_so_lines() guard

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'] ?? '';
$co = current_company();

function saleorders_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function saleorders_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/**
 * Validate new Sale Order Bill uploads (the browser reads each with FileReader into a
 * {name,type,size,dataUrl} object, mirroring api/assets.php's assets_api_read_attachments()).
 * Returns [records, errors].
 */
function saleorders_api_read_bills(array $items): array {
    $out = [];
    $errors = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $name = basename(str_replace('\\', '/', (string)($item['name'] ?? '')));
        if ($name === '') continue;
        if (mb_strlen($name) > 150) $name = mb_substr($name, 0, 100) . '.' . pathinfo($name, PATHINFO_EXTENSION);
        $dataUrl = (string)($item['dataUrl'] ?? '');
        if (!preg_match('/^data:([^;,]*)(;base64)?,/', $dataUrl, $m)) {
            $errors[] = 'File "' . $name . '" could not be read.';
            continue;
        }
        $size = (int)($item['size'] ?? 0);
        if ($size > 2 * 1024 * 1024) {
            $errors[] = 'File "' . $name . '" is larger than the 2 MB limit.';
            continue;
        }
        if ($size === 0) {
            $errors[] = 'File "' . $name . '" is empty.';
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, STOCK_ALLOWED_EXT, true)) {
            $errors[] = 'File "' . $name . '" has an unsupported type.';
            continue;
        }
        $mime = (string)($item['type'] ?? '') ?: ($m[1] ?: 'application/octet-stream');
        $out[] = ['name' => $name, 'type' => $mime, 'size' => $size, 'dataUrl' => $dataUrl, 'uploadDate' => today()];
    }
    return [$out, $errors];
}

/**
 * Parse+validate the posted `lineItems` array. Returns [cleanLines, error]; cleanLines is [] on error.
 * Each line carries its own `type`: 'company' (default, the sellable line - unchanged shape:
 * item/hsn/drawingNo/qty/unit/rate/gstPct, we manufacture/sell it) or 'customer' (raw material the customer
 * supplies themselves for job-work - material/unit/qty only, excluded from billing, auto-synced into
 * the Material Supply module against this same order's own customer). gstPct is each company line's
 * own total GST % (split evenly into CGST/SGST for that line).
 */
function saleorders_api_validate_lines(array $in): array {
    $raw = is_array($in['lineItems'] ?? null) ? $in['lineItems'] : [];
    $lines = [];
    $error = null;
    foreach ($raw as $i => $l) {
        if (!is_array($l)) continue;
        $n = count($lines) + 1;
        $type = (($l['type'] ?? 'company') === 'customer') ? 'customer' : 'company';
        if ($type === 'customer') {
            $material = trim((string)($l['material'] ?? ''));
            $unit = trim((string)($l['unit'] ?? '')) ?: 'Kg';
            $qtyRaw = trim((string)($l['qty'] ?? ''));
            $costRaw = trim((string)($l['cost'] ?? ''));
            if ($material === '' && $qtyRaw === '') continue; // skip a fully-blank trailing row
            if ($material === '') { $error = "Line $n: material is required"; break; }
            if (mb_strlen($material) > 150) { $error = "Line $n: material description must be at most 150 characters"; break; }
            if (mb_strlen($unit) > 20) { $error = "Line $n: unit must be at most 20 characters"; break; }
            if ($qtyRaw === '' || !is_numeric($qtyRaw) || (float)$qtyRaw <= 0) { $error = "Line $n: supply quantity must be greater than 0"; break; }
            if ($costRaw !== '' && (!is_numeric($costRaw) || (float)$costRaw < 0)) { $error = "Line $n: cost must be a valid non-negative number"; break; }
            $lines[] = ['type' => 'customer', 'material' => $material, 'unit' => $unit, 'qty' => (float)$qtyRaw, 'cost' => $costRaw !== '' ? (float)$costRaw : 0.0];
            continue;
        }
        $item = trim((string)($l['item'] ?? ''));
        $hsn = trim((string)($l['hsn'] ?? ''));
        $revisionNo = trim((string)($l['revisionNo'] ?? ''));
        $drawingNo = trim((string)($l['drawingNo'] ?? ''));
        $clientPO = trim((string)($l['clientPO'] ?? ''));
        $qtyRaw = trim((string)($l['qty'] ?? ''));
        $unit = trim((string)($l['unit'] ?? ''));
        $rateRaw = trim((string)($l['rate'] ?? ''));
        $gstRaw = trim((string)($l['gst'] ?? ''));
        if ($item === '' && $qtyRaw === '' && $rateRaw === '') continue; // skip a fully-blank trailing row
        if ($item === '') { $error = "Line $n: item / product description is required"; break; }
        if (mb_strlen($item) > 150) { $error = "Line $n: item description must be at most 150 characters"; break; }
        if ($hsn !== '' && mb_strlen($hsn) > 20) { $error = "Line $n: HSN code must be at most 20 characters"; break; }
        if ($revisionNo !== '' && mb_strlen($revisionNo) > 50) { $error = "Line $n: revision no. must be at most 50 characters"; break; }
        if ($drawingNo !== '' && mb_strlen($drawingNo) > 100) { $error = "Line $n: drawing no. must be at most 100 characters"; break; }
        if ($clientPO !== '' && mb_strlen($clientPO) > 100) { $error = "Line $n: client PO number must be at most 100 characters"; break; }
        if ($unit !== '' && mb_strlen($unit) > 20) { $error = "Line $n: unit must be at most 20 characters"; break; }
        if ($qtyRaw === '' || !is_numeric($qtyRaw) || str_contains($qtyRaw, '.') || !preg_match('/^\d+$/', $qtyRaw) || (int)$qtyRaw <= 0) {
            $error = "Line $n: quantity must be a whole number greater than 0"; break;
        }
        if ($e = sales_check_num($rateRaw, "Line $n rate", 0, 9999999999)) { $error = $e; break; }
        if ($gstRaw !== '' && ($e = sales_check_num($gstRaw, "Line $n GST %", 0, 100))) { $error = $e; break; }
        $lines[] = ['type' => 'company', 'item' => $item, 'hsn' => $hsn, 'revisionNo' => $revisionNo, 'drawingNo' => $drawingNo, 'clientPO' => $clientPO, 'qty' => (int)$qtyRaw, 'unit' => $unit, 'rate' => (float)$rateRaw, 'gstPct' => $gstRaw !== '' ? (float)$gstRaw : 0.0];
    }
    if (!$error && !$lines) $error = 'Please add at least one line item';
    if (!$error && $lines && !array_filter($lines, fn($l) => $l['type'] === 'company')) {
        $error = 'Please add at least one sellable item - a Customer-type material line alone is not enough';
    }
    return [$error ? [] : $lines, $error];
}

/** Creates/updates/removes the single Material Supply record this Sale Order's own Customer-type
 *  lines sync to (one record per SO, found/kept in sync by soId + source=Customer) - the party is this
 *  same order's own customer (no separate picker), matching how the Material Supply form's own
 *  "Customer (job-work material)" source already derives its party from a linked Sale Order. Never
 *  touches any other materialSupplies record. No-op (and deletes a stale synced record) when
 *  $customerMaterialLines is empty. */
function saleorders_api_sync_customer_material_supply(string $companyId, string $soId, string $customerId, array $customerMaterialLines): void {
    $existing = null;
    foreach (db_where('materialSupplies', 'soId', $soId) as $m) {
        if (($m['source'] ?? '') === 'Customer') { $existing = $m; break; }
    }
    if (!$customerMaterialLines) {
        if ($existing) db_delete('materialSupplies', $existing['id']);
        return;
    }
    $lines = array_map(fn($l) => ['material' => $l['material'], 'unit' => $l['unit'], 'qty' => $l['qty'], 'cost' => (float)($l['cost'] ?? 0.0)], $customerMaterialLines);
    $materialNames = array_column($lines, 'material');
    $materialCost = 0.0;
    foreach ($lines as $l) $materialCost += $l['qty'] * $l['cost'];
    $data = [
        'source' => 'Customer', 'partyId' => $customerId, 'soId' => $soId,
        'lineItems' => $lines,
        'material' => implode(', ', $materialNames),
        'unit' => $lines[0]['unit'] ?? 'Kg',
        'suppliedQty' => array_sum(array_column($lines, 'qty')),
        'cost' => count($lines) === 1 ? $lines[0]['cost'] : 0.0, 'materialCost' => round($materialCost, 2),
        'date' => $existing['date'] ?? today(),
        'remarks' => 'Auto-synced from Sale Order ' . $soId,
    ];
    db_save('materialSupplies', $existing ? array_merge($existing, $data) : array_merge(['id' => uid('MS'), 'companyId' => $companyId, 'productQty' => 0.0, 'finishedQty' => 0.0], $data));
}

/**
 * Validate + build the data array for create/update. $so is null on create.
 * Returns [data, error, items, terms].
 */
function saleorders_api_validate(array $in, ?array $so): array {
    $g = fn($k, $d = '') => trim((string)($in[$k] ?? $d));
    $custId = $g('soCustomer');
    [$lines, $lineError] = saleorders_api_validate_lines($in);
    // Customer-type lines (raw material the customer supplies themselves for job-work) are tracked
    // separately - excluded entirely from this order's own billing totals, since they're not something
    // sold to the customer. They're synced into the Material Supply module after save (see
    // saleorders_api_sync_customer_material_supply()) against this same order's own customer, not
    // stored as sale line items for billing purposes.
    $companyLines = array_values(array_filter($lines, fn($l) => $l['type'] === 'company'));
    $customerMaterialLines = array_values(array_filter($lines, fn($l) => $l['type'] === 'customer'));
    $terms = sales_split_list($g('soPaymentTermsInput'));
    $orderDateRaw = $g('soOrderDate');
    $dueDate = $g('soDueDate');
    $advRaw = $g('soAdvance');
    $num = fn($raw) => is_numeric($raw) ? (float)$raw : 0.0; // mirrors post_num()

    $itemNames = array_column($companyLines, 'item');
    $aggQty = array_sum(array_column($companyLines, 'qty'));
    // Each line carries its own GST % (split evenly CGST/SGST), so the order-level cgstPct/sgstPct
    // stored below is the blended effective rate derived from the real per-line amounts - every
    // existing consumer that reads subtotal * cgstPct/100 still gets the exact correct total.
    $subtotal = 0.0; $totalCgstAmt = 0.0; $totalSgstAmt = 0.0;
    foreach ($companyLines as $l) {
        $lineTotal = $l['qty'] * $l['rate'];
        $subtotal += $lineTotal;
        $halfGst = ($l['gstPct'] ?? 0.0) / 2;
        $totalCgstAmt += $lineTotal * $halfGst / 100;
        $totalSgstAmt += $lineTotal * $halfGst / 100;
    }
    $cgstPct = $subtotal > 0 ? round($totalCgstAmt / $subtotal * 100, 4) : 0.0;
    $sgstPct = $subtotal > 0 ? round($totalSgstAmt / $subtotal * 100, 4) : 0.0;

    // clientPO is now entered per line item (each line can reference a different client PO) rather
    // than once for the whole order - this order-level field is kept in sync as a derived summary
    // (every distinct non-blank value across the company lines) purely so the several pages/reports
    // that still show one "Client PO" per Sale Order (list CSV, print layouts, invoice header) keep
    // working unchanged.
    $data = [
        'customerId' => $custId,
        'clientPO' => implode(', ', array_values(array_unique(array_filter(array_column($companyLines, 'clientPO'))))),
        'lineItems' => $lines, // all lines (company + customer-material), in original order/index
        'item' => implode(', ', $itemNames),
        'hsn' => $companyLines[0]['hsn'] ?? '',
        'revisionNo' => $companyLines[0]['revisionNo'] ?? '',
        'drawingNo' => $companyLines[0]['drawingNo'] ?? '',
        'qty' => $aggQty ?: 1,
        'rate' => count($companyLines) === 1 ? $companyLines[0]['rate'] : 0.0,
        'subtotal' => $subtotal,
        'cgstPct' => $cgstPct,
        'sgstPct' => $sgstPct,
        'gstPct' => $cgstPct + $sgstPct, // kept for pages/reports that only read a combined GST %
        'advanceReceived' => $num($advRaw),
        'orderDate' => $orderDateRaw !== '' ? $orderDateRaw : today(),
        'dueDate' => $dueDate,
        'priority' => $g('soPriority') ?: 'medium',
        'paymentTerms' => implode(', ', $terms) ?: '-',
        'deliveryTerms' => $g('soDeliveryTerms'),
        'instructions' => str_replace("\r\n", "\n", (string)($in['soInstructions'] ?? '')),
    ];

    $existingBills = sales_bill_copies($so ?? []);
    [$newBills, $billErrors] = saleorders_api_read_bills((array)($in['newBillCopies'] ?? []));
    $keepBills = array_map('intval', (array)($in['keepBillCopies'] ?? []));
    $keptBills = [];
    foreach ($existingBills as $i => $bc) if (in_array($i, $keepBills, true)) $keptBills[] = $bc;
    $data['billCopies'] = array_merge($keptBills, $newBills);
    $data['billCopy'] = null; // superseded by billCopies (array); cleared so stale legacy data doesn't linger

    $error = $billErrors ? $billErrors[0] : null;
    if ($error !== null) { /* bill upload error wins first */ }
    elseif ($custId === '') $error = 'Please add a customer first';
    elseif (!sales_find_scoped('customers', $custId)) $error = 'Please add a customer first';
    elseif ($lineError) $error = $lineError;
    elseif ($e = sales_check_lengths([
        'Payment terms' => [$data['paymentTerms'], 100], 'Delivery terms' => [$data['deliveryTerms'], 100],
        'Special instructions' => [$data['instructions'], 2000],
    ])) $error = $e;
    elseif (!in_array($data['priority'], ['high', 'medium', 'low'], true)) $error = 'Invalid priority';
    elseif ($orderDateRaw === '') $error = 'Order date is a mandatory field';
    elseif ($dueDate === '') $error = 'Delivery date is a mandatory field';
    elseif (!sales_valid_date($orderDateRaw) || !sales_valid_date($dueDate)) $error = 'Please enter valid dates';
    elseif (!$so && $dueDate <= today()) $error = 'Delivery date must be a future date';
    elseif ($dueDate < $orderDateRaw) $error = 'Delivery due date cannot be before the order date';
    elseif ($e = sales_check_num($advRaw, 'Advance received', 0, 9999999999)) $error = $e;
    elseif ($data['subtotal'] > 9999999999) $error = 'Order value is too large';
    elseif ($data['advanceReceived'] > $data['subtotal'] * (1 + $data['gstPct'] / 100) + 0.005) $error = 'Advance received cannot exceed the order value (incl. GST)';
    elseif ($so && $custId !== ($so['customerId'] ?? '') && db_where('invoices', 'soId', $so['id'])) $error = 'Customer cannot be changed: invoices already exist for this sale order';
    elseif ($so && $data['qty'] < sum_by(db_where('invoices', 'soId', $so['id']), 'qty')) $error = 'Quantity cannot be less than the quantity already invoiced';
    elseif ($so && production_used_job_sources_has_removed_so_lines($so, $lines)) $error = 'Cannot remove or reorder a line item that already has a job card or production batch linked to it';

    return [$data, $error, $itemNames, $terms, $customerMaterialLines];
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $s = sales_find_scoped('saleOrders', $id);
        if (!$s) json_error('Sale order not found.', 404);
        json_response(['saleOrder' => $s]);
    }
    json_response(['saleOrders' => db_scoped('saleOrders')]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = saleorders_api_input();
    [$data, $error, $items, $terms, $customerMaterialLines] = saleorders_api_validate($in, null);
    if ($error) json_error($error, 400);

    try {
        $newId = null;
        db_tx(function () use ($data, $items, $terms, $co, $customerMaterialLines, &$newId) {
            $knownItems = array_map('strtolower', sales_item_options());
            $custom = (array)setting_get('customItemOptions', []);
            foreach ($items as $it) if (!in_array(strtolower($it), $knownItems, true)) $custom[] = $it;
            if ($custom !== (array)setting_get('customItemOptions', [])) setting_set('customItemOptions', array_values(array_unique($custom)));
            $ptOpts = sales_payment_terms_options();
            $newOpts = array_merge($ptOpts, array_diff($terms, $ptOpts));
            if ($newOpts !== $ptOpts) setting_set('paymentTermsOptions', array_values($newOpts));

            $newId = sales_next_so_id();
            if (db_find('saleOrders', $newId)) throw new RuntimeException('Sale order id clash, please retry');
            db_save('saleOrders', array_merge($data, ['id' => $newId, 'companyId' => $co['id'], 'status' => 'in-progress']));
            saleorders_api_sync_customer_material_supply($co['id'], $newId, $data['customerId'], $customerMaterialLines);
            // Advance Received is real cash already in the bank against this order - posted the same
            // way a Payment Receipt is (Dr Bank / Cr Accounts Receivable), distinct from the Invoice's
            // own Dr AR / Cr Sales posting raised later, so the two never double-count the same rupee.
            accounts_sync_entries('saleorder_advance', $newId, today(), 'Advance Received - SO ' . $newId, [
                ['accountName' => 'Bank', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => (float)($data['advanceReceived'] ?? 0)],
                ['accountName' => 'Accounts Receivable', 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => (float)($data['advanceReceived'] ?? 0)],
            ]);
        });
        $rec = db_find('saleOrders', $newId);
        json_response(['saleOrder' => $rec], 201);
    } catch (Throwable $ex) {
        json_error('Could not save the sale order. Please check the values and try again.', 500);
    }
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = saleorders_api_input();
    $id = saleorders_api_id($in);
    $so = sales_find_scoped('saleOrders', $id);
    if (!$so) json_error('Sale order not found.', 404);

    [$data, $error, $items, $terms, $customerMaterialLines] = saleorders_api_validate($in, $so);
    if ($error) json_error($error, 400);

    try {
        db_tx(function () use ($so, $data, $items, $terms, $customerMaterialLines) {
            $knownItems = array_map('strtolower', sales_item_options());
            $custom = (array)setting_get('customItemOptions', []);
            foreach ($items as $it) if (!in_array(strtolower($it), $knownItems, true)) $custom[] = $it;
            if ($custom !== (array)setting_get('customItemOptions', [])) setting_set('customItemOptions', array_values(array_unique($custom)));
            $ptOpts = sales_payment_terms_options();
            $newOpts = array_merge($ptOpts, array_diff($terms, $ptOpts));
            if ($newOpts !== $ptOpts) setting_set('paymentTermsOptions', array_values($newOpts));

            db_save('saleOrders', array_merge($so, $data));
            saleorders_api_sync_customer_material_supply($so['companyId'], $so['id'], $data['customerId'], $customerMaterialLines);
            accounts_sync_entries('saleorder_advance', $so['id'], today(), 'Advance Received - SO ' . $so['id'], [
                ['accountName' => 'Bank', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => (float)($data['advanceReceived'] ?? 0)],
                ['accountName' => 'Accounts Receivable', 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => (float)($data['advanceReceived'] ?? 0)],
            ]);
        });
        $rec = db_find('saleOrders', $so['id']);
        json_response(['saleOrder' => $rec]);
    } catch (Throwable $ex) {
        json_error('Could not save the sale order. Please check the values and try again.', 500);
    }
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = saleorders_api_id($in);
    $s = sales_find_scoped('saleOrders', $id);
    if (!$s) json_error('Sale order not found.', 404);
    if ($deps = sales_so_deps($s['id'])) {
        json_error('Cannot delete ' . $s['id'] . ': it is linked to ' . implode(', ', $deps) . '. Delete those first.', 409);
    }
    accounts_remove_entries('saleorder_advance', $s['id']);
    db_delete('saleOrders', $s['id']);
    json_response(['ok' => true]);
}

if ($method !== '') json_error('Method not allowed', 405);
