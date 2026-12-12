<?php
/**
 * Inventory / Stock JSON API - Material Supply side only (source=ms).
 * The PO-side raw/finished/tools tabs are already served by api/rawmaterials.php, api/finishedinventory.php
 * and api/tools.php respectively; this endpoint covers only pages/inventory.php's source=ms stock-on-hand
 * view, which has no API of its own elsewhere.
 *
 * GET ?source=ms -> customer-supplied material currently on hand (stocked MS-GRN qty minus returns),
 *                   minus whatever's already been issued to a job card, mirrors pages/inventory.php exactly.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/production.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

if ($_SERVER['REQUEST_METHOD'] !== 'GET' || get('source') !== 'ms') json_error('Invalid request.', 400);

$onHand = [];
foreach (db_scoped('msGrn') as $g) {
    if (($g['status'] ?? '') !== 'stocked') continue;
    $key = ($g['soId'] ?? '') . '|' . ($g['item'] ?? '') . '|' . ($g['unit'] ?? 'Kg');
    if (!isset($onHand[$key])) $onHand[$key] = ['soId' => $g['soId'] ?? '', 'item' => $g['item'] ?? '', 'unit' => $g['unit'] ?? 'Kg', 'qty' => 0.0];
    $onHand[$key]['qty'] += round((float)($g['qty'] ?? 0) - (float)($g['returnedQty'] ?? 0), 3);
}
foreach (db_scoped('msReturns') as $r) {
    $key = ($r['soId'] ?? '') . '|' . ($r['item'] ?? '') . '|' . ($r['unit'] ?? 'Kg');
    if (isset($onHand[$key])) $onHand[$key]['qty'] -= (float)($r['qty'] ?? 0);
}
$onHand = array_values(array_filter($onHand, fn($o) => round($o['qty'], 3) > 0.0001));
usort($onHand, fn($a, $b) => strcmp($a['soId'], $b['soId']) ?: strcasecmp($a['item'], $b['item']));

$issuedByGroup = [];
foreach (db_scoped('jobCards') as $jIssued) {
    foreach ($jIssued['materialIssues'] ?? [] as $mi) {
        if (empty($mi['msId'])) continue;
        $mSrc = db_find('materialSupplies', $mi['msId']);
        if (!$mSrc) continue;
        $issuedKey = ($mSrc['soId'] ?? '') . '|' . ($mi['materialName'] ?? '') . '|' . ($mi['unit'] ?? 'Kg');
        $issuedByGroup[$issuedKey] = ($issuedByGroup[$issuedKey] ?? 0) + (float)($mi['qty'] ?? 0);
    }
}
$totalSupplied = [];
foreach (db_scoped('materialSupplies') as $msEntry) {
    foreach (ms_line_items($msEntry) as $li) {
        $tsKey = ($msEntry['soId'] ?? '') . '|' . ($li['material'] ?? '') . '|' . ($li['unit'] ?? 'Kg');
        $totalSupplied[$tsKey] = ($totalSupplied[$tsKey] ?? 0) + (float)($li['qty'] ?? 0);
    }
}
$msCustomerNames = [];
foreach (db_scoped('saleOrders') as $msSo) {
    $msCust = purchasing_customer($msSo['customerId'] ?? '');
    $msCustomerNames[$msSo['id']] = $msCust['name'] ?? '-';
}
foreach ($onHand as &$oRow) {
    $oKey = $oRow['soId'] . '|' . $oRow['item'] . '|' . $oRow['unit'];
    $oRow['currentStock'] = round($oRow['qty'] - ($issuedByGroup[$oKey] ?? 0), 2);
    $oRow['incoming'] = max(0.0, round(($totalSupplied[$oKey] ?? 0) - $oRow['qty'], 3));
    $oRow['customerName'] = $msCustomerNames[$oRow['soId']] ?? '-';
}
unset($oRow);

json_response(['onHand' => $onHand]);
