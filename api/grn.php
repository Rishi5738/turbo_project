<?php
/**
 * GRN (Goods Receipt Notes) JSON API - backs pages/grn.php's 4 tab/source combinations.
 * GET ?source=po&tab=grn        -> Purchase Order Goods Receipts, batched (mirrors pages/grn.php)
 * GET ?source=ms&tab=grn        -> Material Supply Goods Receipts, batched
 * GET ?source=po&tab=movements  -> Raw material stock IN/OUT movements (read-only)
 * GET ?source=ms&tab=movements  -> Material Supply stock IN/OUT movements (read-only)
 * DELETE ?id=<grnId>            -> delete one GRN record (PO- or MS- side, told apart by the
 *                                   "MSGRN-" id prefix, mirrors pages/grn.php's delete_grn action)
 *
 * Store Inventory / Edit / Inspection stay page-level actions (full-page POST / navigation) - same
 * "lists first" boundary as every other converted list in this app.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function grn_api_material_names(): array {
    $names = [];
    foreach (db_scoped('rawMaterials') as $m) $names[$m['id']] = $m['name'] ?? '';
    return $names;
}
function grn_api_material_units(): array {
    $units = [];
    foreach (db_scoped('rawMaterials') as $m) $units[$m['id']] = $m['unit'] ?? 'Kg';
    return $units;
}
function grn_api_vendor_names(): array {
    $names = [];
    foreach (db_scoped('vendors') as $v) $names[$v['id']] = $v['name'] ?? '';
    return $names;
}
function grn_api_ms_customer_names(): array {
    $names = [];
    foreach (db_scoped('materialSupplies') as $msRec) {
        $name = '-';
        if (!empty($msRec['soId'])) {
            $msSo = db_find('saleOrders', $msRec['soId']);
            if ($msSo) { $msCust = purchasing_customer($msSo['customerId'] ?? ''); if ($msCust) $name = $msCust['name'] ?? '-'; }
        }
        $names[$msRec['id']] = $name;
    }
    return $names;
}

if ($method === 'GET') {
    $source = in_array(get('source'), ['po', 'ms'], true) ? get('source') : 'po';
    $tab = in_array(get('tab'), ['grn', 'movements'], true) ? get('tab') : 'grn';

    if ($tab === 'grn' && $source === 'po') {
        $materialNames = grn_api_material_names();
        $materialUnits = grn_api_material_units();
        $vendorNames = grn_api_vendor_names();
        $all = array_values(array_filter(db_scoped('grn'), fn($g) => ($g['kind'] ?? '') !== 'return'));
        usort($all, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
        $batches = purchasing_grn_batches($all);
        $out = [];
        foreach ($batches as $batch) {
            $first = $batch[0];
            $multi = count($batch) > 1;
            $itemNames = array_map(fn($g) => $materialNames[$g['materialId'] ?? ''] ?? ($g['item'] ?? '-'), $batch);
            $totalQty = array_sum(array_map(fn($g) => (float)($g['qty'] ?? 0), $batch));
            $totalReturned = array_sum(array_map(fn($g) => purchasing_grn_total_returned((string)($g['id'] ?? '')), $batch));
            $batchUnits = array_unique(array_map(fn($g) => $materialUnits[$g['materialId'] ?? ''] ?? 'Kg', $batch));
            $batchUnit = count($batchUnits) === 1 ? $batchUnits[0] : '';
            $allCompleted = true;
            foreach ($batch as $g) {
                $returnedForThis = purchasing_grn_total_returned((string)($g['id'] ?? ''));
                $storedForThis = (float)($g['storedQtyTotal'] ?? 0);
                if (($returnedForThis + $storedForThis) < ((float)($g['qty'] ?? 0) - 0.0001)) { $allCompleted = false; break; }
            }
            $hasReturns = (bool)db_where('returns', 'grnId', $first['id'] ?? '');
            $out[] = [
                'id' => $first['id'] ?? '', 'poId' => $first['poId'] ?? '', 'vendorName' => $vendorNames[$first['vendorId'] ?? ''] ?? '-',
                'date' => $first['date'] ?? '', 'multi' => $multi, 'itemCount' => count($batch), 'itemName' => $itemNames[0] ?? '-',
                'totalQty' => $totalQty, 'totalReturned' => $totalReturned, 'unit' => $batchUnit, 'allCompleted' => $allCompleted,
                'batchKey' => purchasing_grn_batch_key($first), 'hasReturns' => $hasReturns,
                'q' => mb_strtolower(($first['id'] ?? '') . ' ' . ($first['poId'] ?? '') . ' ' . ($vendorNames[$first['vendorId'] ?? ''] ?? '') . ' ' . implode(' ', $itemNames)),
                'status' => $first['status'] ?? 'pending_stock',
            ];
        }
        json_response(['batches' => $out]);
    }

    if ($tab === 'grn' && $source === 'ms') {
        $msCustomerNames = grn_api_ms_customer_names();
        $all = array_values(array_filter(db_scoped('msGrn'), fn($g) => !str_contains((string)($g['id'] ?? ''), '-stored-')));
        usort($all, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
        $batches = ms_grn_batches($all);
        $out = [];
        foreach ($batches as $batch) {
            $first = $batch[0];
            $multi = count($batch) > 1;
            $itemNames = array_map(fn($g) => $g['item'] ?? '-', $batch);
            $totalQty = array_sum(array_map(fn($g) => (float)($g['qty'] ?? 0), $batch));
            $totalReturned = array_sum(array_map(fn($g) => (float)($g['returnedQty'] ?? 0), $batch));
            $batchUnits = array_unique(array_map(fn($g) => $g['unit'] ?? 'Kg', $batch));
            $batchUnit = count($batchUnits) === 1 ? $batchUnits[0] : '';
            $allCompleted = true;
            foreach ($batch as $g) {
                $stockedForThis = ($g['status'] ?? 'pending_stock') === 'stocked';
                $remainingForThis = round((float)($g['qty'] ?? 0) - (float)($g['returnedQty'] ?? 0) - (float)($g['storedQtyTotal'] ?? 0), 3);
                if (!$stockedForThis && $remainingForThis > 0.0001) { $allCompleted = false; break; }
            }
            $out[] = [
                'id' => $first['id'] ?? '', 'materialSupplyId' => $first['materialSupplyId'] ?? '', 'soId' => $first['soId'] ?? '',
                'customerName' => $msCustomerNames[$first['materialSupplyId'] ?? ''] ?? '-',
                'date' => $first['date'] ?? '', 'multi' => $multi, 'itemCount' => count($batch), 'itemName' => $itemNames[0] ?? '-',
                'totalQty' => $totalQty, 'totalReturned' => $totalReturned, 'unit' => $batchUnit, 'allCompleted' => $allCompleted,
                'batchKey' => ms_grn_batch_key($first),
                'q' => mb_strtolower(($first['id'] ?? '') . ' ' . ($first['materialSupplyId'] ?? '') . ' ' . ($first['soId'] ?? '') . ' ' . ($msCustomerNames[$first['materialSupplyId'] ?? ''] ?? '') . ' ' . implode(' ', $itemNames)),
                'status' => $first['status'] ?? 'pending_stock',
            ];
        }
        json_response(['batches' => $out]);
    }

    if ($tab === 'movements' && $source === 'ms') {
        $msCustomerNames = grn_api_ms_customer_names();
        $msMoves = [];
        $msSplitTotalsByParent = [];
        foreach (db_scoped('msGrn') as $g) {
            $gid = (string)($g['id'] ?? '');
            $pos = strpos($gid, '-stored-');
            if ($pos === false) continue;
            $parent = substr($gid, 0, $pos);
            $msSplitTotalsByParent[$parent] = ($msSplitTotalsByParent[$parent] ?? 0.0) + (float)($g['qty'] ?? 0);
        }
        foreach (db_scoped('msGrn') as $g) {
            if (($g['status'] ?? 'pending_stock') !== 'stocked') continue;
            $gid = (string)($g['id'] ?? '');
            if (strpos($gid, '-stored-') !== false) {
                $inQty = round((float)($g['qty'] ?? 0) - (float)($g['returnedQty'] ?? 0), 3);
            } else {
                $inQty = round((float)($g['storedQtyTotal'] ?? 0) - ($msSplitTotalsByParent[$gid] ?? 0.0), 3);
            }
            if ($inQty <= 0.0001) continue;
            $msMoves[] = [
                'date' => (string)($g['date'] ?? ''), 'type' => 'in', 'item' => (string)($g['item'] ?? '-'),
                'unit' => (string)($g['unit'] ?? 'Kg'), 'qty' => $inQty,
                'materialSupplyId' => (string)($g['materialSupplyId'] ?? ''), 'soId' => (string)($g['soId'] ?? ''),
                'grnId' => (string)($g['id'] ?? ''), 'jobCardId' => '', 'customerName' => $msCustomerNames[$g['materialSupplyId'] ?? ''] ?? '-',
                'sortKey' => (string)($g['date'] ?? '') . ' ' . (string)($g['id'] ?? ''),
            ];
        }
        foreach (db_scoped('jobCards') as $jcRow) {
            foreach ($jcRow['materialIssues'] ?? [] as $mi) {
                if (empty($mi['msId'])) continue;
                $msSrc = db_find('materialSupplies', $mi['msId']);
                $msMoves[] = [
                    'date' => (string)($mi['date'] ?? ''), 'type' => 'out', 'item' => (string)($mi['materialName'] ?? '-'),
                    'unit' => (string)($mi['unit'] ?? 'Kg'), 'qty' => (float)($mi['qty'] ?? 0),
                    'materialSupplyId' => $mi['msId'], 'soId' => (string)($msSrc['soId'] ?? ''),
                    'grnId' => '', 'jobCardId' => (string)($jcRow['id'] ?? ''), 'customerName' => $msCustomerNames[$mi['msId']] ?? '-',
                    'sortKey' => (string)($mi['date'] ?? '') . ' ' . (string)($mi['id'] ?? ''),
                ];
            }
        }
        usort($msMoves, fn($a, $b) => strcmp($b['sortKey'], $a['sortKey']));
        foreach ($msMoves as &$mv) $mv['q'] = mb_strtolower($mv['grnId'] . ' ' . $mv['jobCardId'] . ' ' . $mv['materialSupplyId'] . ' ' . $mv['soId'] . ' ' . $mv['customerName'] . ' ' . $mv['item']);
        unset($mv);
        json_response(['moves' => $msMoves]);
    }

    if ($tab === 'movements' && $source === 'po') {
        $materialNames = grn_api_material_names();
        $materialUnits = grn_api_material_units();
        $vendorNames = grn_api_vendor_names();
        $allTx = array_values(array_filter(db_scoped('stockTransactions'), fn($t) => ($t['type'] ?? '') === 'in' || !empty($t['jobCardId'])));
        usort($allTx, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
        $out = [];
        foreach ($allTx as $t) {
            $itemName = $materialNames[$t['materialId'] ?? ''] ?? ($t['item'] ?? '-');
            $out[] = [
                'date' => $t['date'] ?? '', 'type' => $t['type'] ?? '', 'item' => $itemName, 'qty' => (float)($t['qty'] ?? 0),
                'unit' => $materialUnits[$t['materialId'] ?? ''] ?? 'Kg', 'jobCardId' => $t['jobCardId'] ?? '',
                'vendorName' => $vendorNames[$t['vendorId'] ?? ''] ?? '-', 'grnId' => $t['grnId'] ?? '', 'poId' => $t['poId'] ?? '',
                'q' => mb_strtolower(($t['grnId'] ?? '') . ' ' . ($t['poId'] ?? '') . ' ' . ($vendorNames[$t['vendorId'] ?? ''] ?? '') . ' ' . $itemName),
            ];
        }
        json_response(['moves' => $out]);
    }
    json_error('Invalid source/tab combination.', 400);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    if ($id === '') json_error('GRN id required.', 400);
    $isMs = str_starts_with($id, 'MSGRN-');
    try {
        if ($isMs) ms_grn_delete($id);
        else purchasing_grn_delete($id);
        json_response(['ok' => true]);
    } catch (Throwable $ex) {
        json_error($ex->getMessage(), 400);
    }
}

json_error('Method not allowed', 405);
