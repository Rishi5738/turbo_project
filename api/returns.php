<?php
/**
 * Returns / Debit Notes JSON API.
 * GET    ?id=<id>  -> single return
 * GET    (no id)   -> list (scoped to active company - mirrors pages/returns.php)
 * POST             -> create, mirrors pages/returnform.php exactly. Accepts either a `lines` array
 *                      (one or more items on the same PO, each with its own materialId/qty/amount/
 *                      reason) or a legacy single-item payload (materialId/qty/amount/reason at the
 *                      top level). One return + linked debit note is created per item, atomically.
 * PUT    ?id=<id>  -> update a single return (editing is always one record), mirrors returnform.php
 * DELETE ?id=<id>  -> delete (reverses the return's own Recv/stock deduction and deletes the
 *                      linked debit note + journal entries in the same transaction)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/accounts.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function returns_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function returns_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Scoped return lookup (mirrors purchasing_require() but returns null instead of redirecting). */
function returns_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('returns', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

/** Vendor name + unit attached for the list/detail view (mirrors pages/returns.php's $vendorNames/$materialUnitsForReturns lookups). */
function returns_api_with_vendor(array $r): array {
    $r['vendorName'] = purchasing_vendor_name($r['vendorId'] ?? '');
    $mat = !empty($r['materialId']) ? db_find('rawMaterials', $r['materialId']) : null;
    $r['unit'] = $mat['unit'] ?? 'Kg';
    return $r;
}

/** Validate just the PO half of a return. Returns [po, error]. */
function returns_api_validate_po(array $in): array {
    $co = current_company();
    $poId = trim((string)($in['poId'] ?? ''));
    $po = $poId !== '' ? db_find('purchaseOrders', $poId) : null;
    if (!$po || ($po['companyId'] ?? null) !== ($co['id'] ?? null)) return [null, 'Please select a purchase order'];
    return [$po, null];
}

/**
 * Validate one return line: materialId/qty/amount/reason. Returns [material, qty, amt, reason, error].
 * Checks field presence/shape only - NOT whether $qty fits within the PO's current Recv or the
 * material's current stock, since for an edit those depend on first reversing the return's own prior
 * deduction (see returns_api_check_bounds()).
 */
function returns_api_validate_line(array $line, int $n): array {
    $materialId = trim((string)($line['materialId'] ?? ''));
    $material = $materialId !== '' ? purchasing_company_material($materialId) : null;
    $qtyRaw = trim((string)($line['qty'] ?? ''));
    $amtRaw = trim((string)($line['amount'] ?? ''));
    $reason = trim((string)($line['reason'] ?? ''));
    $qty = is_numeric($qtyRaw) ? (float)$qtyRaw : 0.0;
    $amt = is_numeric($amtRaw) ? (float)$amtRaw : 0.0;
    $err = null;
    if (!$material) {
        $err = "Item $n: please select the raw material being returned";
    } else {
        $err = purchasing_first_error([
            purchasing_num_error($qtyRaw, "Item $n returned quantity", 0, 9999999999, true, true),
            purchasing_num_error($amtRaw, "Item $n debit amount", 0, 99999999999, true),
            purchasing_len_error($reason, "Item $n reason", 500),
        ]);
    }
    return [$material, $qty, $amt, $reason, $err];
}

/**
 * Checks that $qty fits within this ONE line item's own current Recv (unstocked) quantity on $po -
 * a multi-item PO can have several different materials, each with its own received amount, so the
 * bound is always scoped to the specific material being returned, never the PO's blended total. Call
 * this right before deducting, using a freshly-fetched $po (after any prior-adjustment reversal for
 * an edit), so the bound always reflects what's really available.
 */
function returns_api_check_bounds(array $po, string $materialId, float $qty): ?string {
    $receivedQty = purchasing_po_line_unstocked_qty($po, $materialId);
    $unit = (purchasing_company_material($materialId)['unit'] ?? null) ?: 'Kg';
    return purchasing_first_error([
        $receivedQty <= 0 ? 'No received quantity (Recv) is available to return for this item on this purchase order' : null,
        ($receivedQty > 0 && $qty > $receivedQty) ? ('Returned quantity (' . purchasing_num($qty) . ' ' . $unit . ') cannot exceed the received quantity (Recv) for this item on this purchase order (' . purchasing_num($receivedQty) . ' ' . $unit . ')') : null,
    ]);
}

/** The amount actually deducted from a material's stock for a return of $qty: whatever is really
 *  on hand, floored at 0 - returning goods that were never pushed into Inventory can't drive stock negative. */
function returns_api_stock_deduction(array $material, float $qty): float {
    return max(0.0, min($qty, round((float)($material['currentStock'] ?? 0), 3)));
}

/** A line's optional, user-chosen GRN (the "Select GRN" dropdown) - validated to belong to the same
 *  PO and material. Returns [grnId or '', error or null]. Blank grnId keeps today's exact legacy
 *  behavior (deduct oldest-unstocked-first across the PO+material, no specific GRN recorded). */
function returns_api_validate_grn(array $line, array $po, string $materialId, int $n): array {
    $grnId = trim((string)($line['grnId'] ?? ''));
    if ($grnId === '') return ['', null];
    $grn = db_find('grn', $grnId);
    if (!$grn || (string)($grn['poId'] ?? '') !== (string)($po['id'] ?? '') || (string)($grn['materialId'] ?? '') !== $materialId) {
        return ['', "Item $n: the selected GRN was not found for this purchase order and material"];
    }
    return [$grnId, null];
}

if ($method === 'GET') {
    // source=ms: Material Supply returns (customer-supplied material handed back during job-work) -
    // a plain log with no debit note, mirrors pages/returns.php's own $source==='ms' branch.
    if (get('source') === 'ms') {
        $msCustomerNames = [];
        foreach (db_scoped('materialSupplies') as $msRec) {
            $name = '-';
            if (!empty($msRec['soId'])) {
                $msSo = db_find('saleOrders', $msRec['soId']);
                if ($msSo) { $msCust = purchasing_customer($msSo['customerId'] ?? ''); if ($msCust) $name = $msCust['name'] ?? '-'; }
            }
            $msCustomerNames[$msRec['id']] = $name;
        }
        $msAll = db_scoped('msReturns');
        usort($msAll, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
        foreach ($msAll as &$r) $r['customerName'] = $msCustomerNames[$r['materialSupplyId'] ?? ''] ?? '-';
        unset($r);
        json_response(['msReturns' => $msAll]);
    }
    $id = get('id');
    if ($id !== '') {
        $r = returns_api_find($id);
        if (!$r) json_error('Return not found.', 404);
        json_response(['return' => returns_api_with_vendor($r)]);
    }
    json_response(['returns' => array_map('returns_api_with_vendor', db_scoped('returns'))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = returns_api_input();

    // `lines` is [{materialId, qty, amount, reason}, ...] - one return + debit note is created per
    // line, all against the same PO, in a single atomic transaction (a multi-item PO can be returned
    // against several of its own items at once, each with its own reason, instead of one at a time).
    // A legacy single-line payload (materialId/qty/amount/reason at the top level, no `lines`) is
    // still supported.
    [$po, $poErr] = returns_api_validate_po($in);
    if ($poErr !== null) json_error($poErr, 400);

    $rawLines = is_array($in['lines'] ?? null) ? array_values($in['lines']) : [$in];
    $lines = [];
    foreach ($rawLines as $rawLine) {
        if (!is_array($rawLine)) continue;
        $qtyRaw = trim((string)($rawLine['qty'] ?? ''));
        $materialId = trim((string)($rawLine['materialId'] ?? ''));
        if ($qtyRaw === '' && $materialId === '') continue; // skip a blank trailing row
        [$material, $qty, $amt, $reason, $lineErr] = returns_api_validate_line($rawLine, count($lines) + 1);
        if ($lineErr !== null) json_error($lineErr, 400);
        [$grnId, $grnErr] = returns_api_validate_grn($rawLine, $po, $material['id'], count($lines) + 1);
        if ($grnErr !== null) json_error($grnErr, 400);
        if ($grnId === '') {
            $boundsErr = returns_api_check_bounds($po, $material['id'], $qty);
            if ($boundsErr !== null) json_error("Item " . (count($lines) + 1) . ": " . $boundsErr, 400);
        }
        $lines[] = ['material' => $material, 'qty' => $qty, 'amt' => $amt, 'reason' => $reason, 'grnId' => $grnId];
    }
    if (!$lines) json_error('Enter a returned quantity for at least one item.', 400);

    $poId = trim((string)($in['poId'] ?? ''));
    try {
        $results = db_tx(function () use ($co, $po, $poId, $lines) {
            $created = [];
            foreach ($lines as $line) {
                $material = $line['material']; $qty = $line['qty']; $amt = $line['amt']; $reason = $line['reason']; $grnId = $line['grnId'];
                do { $rtnId = 'RTN-' . $co['code'] . '-' . purchasing_pad(counter_next('rtn')); } while (db_find('returns', $rtnId));
                do { $dnId = 'DN-' . $co['code'] . '-' . purchasing_pad(counter_next('dn')); } while (db_find('debitNotes', $dnId));

                $grnStockPath = null; $stockDeduct = 0.0; $returnGrnRowId = null;
                if ($grnId !== '') {
                    // A specific, user-chosen GRN: capped against that GRN's own remaining qty
                    // (qty - already returned), regardless of whether it's been stocked yet.
                    $grnResult = purchasing_grn_deduct($poId, $grnId, $qty);
                    $grnStockPath = $grnResult['path'];
                    $stockDeduct = $grnResult['stockDelta'];
                    $returnGrnRowId = $grnResult['returnGrnRowId'];
                    if ($stockDeduct > 0.0001) {
                        db_save('stockTransactions', [
                            'id' => uid('STX'), 'companyId' => $co['id'], 'materialId' => $material['id'], 'date' => today(),
                            'qty' => $stockDeduct, 'type' => 'out', 'vendorId' => $po['vendorId'] ?? '', 'grnId' => $grnId, 'poId' => $poId,
                            'item' => $material['name'] ?? '',
                        ]);
                    }
                } else {
                    // Legacy path (no GRN selected) - unchanged: re-fetch and re-check bounds inside the
                    // transaction so a duplicate/concurrent submission can never deduct the same Recv twice.
                    $poFresh = db_find('purchaseOrders', $poId);
                    $materialFresh = db_find('rawMaterials', $material['id']);
                    if (!$poFresh || !$materialFresh) throw new RuntimeException('Purchase order or raw material no longer exists.');
                    $boundsErr2 = returns_api_check_bounds($poFresh, $material['id'], $qty);
                    if ($boundsErr2 !== null) throw new RuntimeException($boundsErr2);

                    purchasing_po_deduct_unstocked($poFresh, $qty, $material['id']);
                    db_save('purchaseOrders', $poFresh);
                    $stockDeduct = returns_api_stock_deduction($materialFresh, $qty);
                    if ($stockDeduct > 0.0001) purchasing_adjust_stock($material['id'], -$stockDeduct);
                }

                db_save('returns', [
                    'id' => $rtnId, 'companyId' => $co['id'], 'poId' => $poId, 'vendorId' => $po['vendorId'] ?? '', 'item' => $material['name'] ?? ($po['item'] ?? ''),
                    'materialId' => $material['id'], 'qty' => $qty, 'reason' => $reason, 'date' => today(), 'debitNoteId' => $dnId, 'debitAmount' => $amt,
                    'returnDCNo' => 'RDC-' . $co['code'] . '-' . purchasing_pad(count(db_all('returns')) + 1, 4),
                    'recvQtyAdjusted' => $qty, 'stockQtyAdjusted' => $stockDeduct,
                    'grnId' => $grnId !== '' ? $grnId : null, 'grnStockPath' => $grnStockPath, 'returnGrnRowId' => $returnGrnRowId,
                ]);
                db_save('debitNotes', [
                    'id' => $dnId, 'companyId' => $co['id'], 'vendorId' => $po['vendorId'] ?? '', 'returnId' => $rtnId,
                    'amount' => $amt, 'date' => today(), 'reason' => $reason, 'status' => 'issued',
                ]);
                purchasing_sync_debitnote_ledger($dnId, 'Debit Note ' . $dnId . ' - ' . ($material['name'] ?? $po['item'] ?? ''), $amt);
                $created[] = [$rtnId, $dnId];
            }
            return $created;
        });
    } catch (RuntimeException $e) {
        json_error($e->getMessage(), 400);
    }
    $returns = array_map(fn($pair) => returns_api_with_vendor(returns_api_find($pair[0])), $results);
    [$firstRtnId, $firstDnId] = $results[0];
    json_response(['return' => $returns[0], 'returns' => $returns, 'debitNoteId' => $firstDnId], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = returns_api_input();
    $id = returns_api_id($in);
    $r = returns_api_find($id);
    if (!$r) json_error('Return not found.', 404);

    [$po, $poErr] = returns_api_validate_po($in);
    if ($poErr !== null) json_error($poErr, 400);
    [$material, $qty, $amt, $reason, $lineErr] = returns_api_validate_line($in, 1);
    if ($lineErr !== null) json_error($lineErr, 400);
    [$newGrnId, $grnErr] = returns_api_validate_grn($in, $po, $material['id'], 1);
    if ($grnErr !== null) json_error($grnErr, 400);

    $poId = trim((string)($in['poId'] ?? ''));
    try {
        db_tx(function () use ($r, $po, $poId, $material, $qty, $amt, $reason, $newGrnId) {
            // First undo this return's own prior Recv/stock deduction, then re-check the new quantity
            // against the now-restored availability, so editing a return never double-deducts.
            $oldPoId = (string)($r['poId'] ?? '');
            $oldMaterialId = (string)($r['materialId'] ?? '');
            $oldGrnId = (string)($r['grnId'] ?? '');
            $oldReturnGrnRowId = (string)($r['returnGrnRowId'] ?? '');
            $oldRecvQty = isset($r['recvQtyAdjusted']) ? (float)$r['recvQtyAdjusted'] : 0.0;
            $oldStockQty = isset($r['stockQtyAdjusted']) ? (float)$r['stockQtyAdjusted'] : 0.0;
            if ($oldGrnId !== '' && $oldReturnGrnRowId !== '') {
                purchasing_grn_restore($oldReturnGrnRowId, $oldRecvQty);
            } else {
                if ($oldRecvQty > 0.0001 && $oldPoId !== '') {
                    $oldPo = db_find('purchaseOrders', $oldPoId);
                    if ($oldPo) {
                        purchasing_po_restore_unstocked($oldPo, $oldRecvQty, $oldMaterialId, $oldPo['item'] ?? '');
                        db_save('purchaseOrders', $oldPo);
                    }
                }
                if ($oldStockQty > 0.0001 && $oldMaterialId !== '') {
                    purchasing_adjust_stock($oldMaterialId, $oldStockQty);
                }
            }

            $grnStockPath = null; $stockDeduct = 0.0; $returnGrnRowId = null;
            if ($newGrnId !== '') {
                $grnResult = purchasing_grn_deduct($poId, $newGrnId, $qty);
                $grnStockPath = $grnResult['path'];
                $stockDeduct = $grnResult['stockDelta'];
                $returnGrnRowId = $grnResult['returnGrnRowId'];
                if ($stockDeduct > 0.0001) {
                    db_save('stockTransactions', [
                        'id' => uid('STX'), 'companyId' => $po['companyId'] ?? '', 'materialId' => $material['id'], 'date' => today(),
                        'qty' => $stockDeduct, 'type' => 'out', 'vendorId' => $po['vendorId'] ?? '', 'grnId' => $newGrnId, 'poId' => $poId,
                        'item' => $material['name'] ?? '',
                    ]);
                }
            } else {
                $poFresh = db_find('purchaseOrders', $poId);
                $materialFresh = db_find('rawMaterials', $material['id']);
                if (!$poFresh || !$materialFresh) throw new RuntimeException('Purchase order or raw material no longer exists.');
                $boundsErr = returns_api_check_bounds($poFresh, $material['id'], $qty);
                if ($boundsErr !== null) throw new RuntimeException($boundsErr);

                purchasing_po_deduct_unstocked($poFresh, $qty, $material['id']);
                db_save('purchaseOrders', $poFresh);
                $stockDeduct = returns_api_stock_deduction($materialFresh, $qty);
                if ($stockDeduct > 0.0001) purchasing_adjust_stock($material['id'], -$stockDeduct);
            }

            $r['poId'] = $poId;
            $r['vendorId'] = $po['vendorId'] ?? $r['vendorId'];
            $r['item'] = $material['name'] ?? ($po['item'] ?? $r['item']);
            $r['materialId'] = $material['id'];
            $r['qty'] = $qty;
            $r['reason'] = $reason;
            $r['debitAmount'] = $amt;
            $r['recvQtyAdjusted'] = $qty;
            $r['stockQtyAdjusted'] = $stockDeduct;
            $r['grnId'] = $newGrnId !== '' ? $newGrnId : null;
            $r['grnStockPath'] = $grnStockPath;
            $r['returnGrnRowId'] = $returnGrnRowId;
            db_save('returns', $r);
            $dn = !empty($r['debitNoteId']) ? db_find('debitNotes', $r['debitNoteId']) : null;
            if ($dn) {
                $dn['vendorId'] = $r['vendorId'];
                $dn['amount'] = $amt;
                $dn['reason'] = $reason;
                db_save('debitNotes', $dn);
                purchasing_sync_debitnote_ledger($dn['id'], 'Debit Note ' . $dn['id'] . ' - ' . ($r['item'] ?? ''), $amt);
            }
        });
    } catch (RuntimeException $e) {
        json_error($e->getMessage(), 400);
    }
    json_response(['return' => returns_api_with_vendor(returns_api_find($r['id']))]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = returns_api_id($in);
    $r = returns_api_find($id);
    if (!$r) json_error('Return not found.', 404);
    db_tx(function () use ($r) {
        // Undo this return's Recv/stock deduction so deleting a mistaken return restores accurate figures.
        $oldPoId = (string)($r['poId'] ?? '');
        $oldMaterialId = (string)($r['materialId'] ?? '');
        $oldGrnId = (string)($r['grnId'] ?? '');
        $oldReturnGrnRowId = (string)($r['returnGrnRowId'] ?? '');
        $oldRecvQty = isset($r['recvQtyAdjusted']) ? (float)$r['recvQtyAdjusted'] : 0.0;
        $oldStockQty = isset($r['stockQtyAdjusted']) ? (float)$r['stockQtyAdjusted'] : 0.0;
        if ($oldGrnId !== '' && $oldReturnGrnRowId !== '') {
            purchasing_grn_restore($oldReturnGrnRowId, $oldRecvQty);
        } else {
            if ($oldRecvQty > 0.0001 && $oldPoId !== '') {
                $oldPo = db_find('purchaseOrders', $oldPoId);
                if ($oldPo) {
                    purchasing_po_restore_unstocked($oldPo, $oldRecvQty, $oldMaterialId, $oldPo['item'] ?? '');
                    db_save('purchaseOrders', $oldPo);
                }
            }
            if ($oldStockQty > 0.0001 && $oldMaterialId !== '') {
                purchasing_adjust_stock($oldMaterialId, $oldStockQty);
            }
        }
        if (!empty($r['debitNoteId'])) {
            foreach (array_filter(db_where('journalEntries', 'refId', $r['debitNoteId']), fn($j) => ($j['refType'] ?? '') === 'debitnote') as $j) db_delete('journalEntries', $j['id']);
            db_delete('debitNotes', $r['debitNoteId']);
        }
        db_delete('returns', $r['id']);
    });
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
