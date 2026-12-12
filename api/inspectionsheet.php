<?php
/**
 * Inspection Sheet JSON API.
 * GET (no id) -> list (scoped to active company, newest first), mirrors pages/inspectionsheet.php exactly.
 *
 * Read-only: inspection rows come only from the GRN/MS-GRN Inspection screens, never created, edited or
 * deleted here - this page has no Save/Delete/Edit of its own, only a "View GRN / Inspection" link.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$all = db_scoped('inspections');
usort($all, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

$materialNames = [];
$materialUnits = [];
foreach (db_scoped('rawMaterials') as $m) {
    $materialNames[$m['id']] = $m['name'] ?? '';
    $materialUnits[$m['id']] = $m['unit'] ?? 'Kg';
}
$grnById = [];
foreach (db_scoped('grn') as $gr) $grnById[$gr['id']] = $gr;
$msGrnById = [];
foreach (db_scoped('msGrn') as $gr) $msGrnById[$gr['id']] = $gr;
$returnReasonsByGrn = [];
foreach (db_scoped('returns') as $rt) {
    $gid = (string)($rt['grnId'] ?? '');
    if ($gid === '') continue;
    $reason = trim((string)($rt['reason'] ?? ''));
    if ($reason === '') continue;
    $returnReasonsByGrn[$gid][] = $reason;
}
foreach (db_scoped('msReturns') as $rt) {
    $gid = (string)($rt['grnId'] ?? '');
    if ($gid === '') continue;
    $reason = trim((string)($rt['reason'] ?? ''));
    if ($reason === '') continue;
    $returnReasonsByGrn[$gid][] = $reason;
}

$out = [];
foreach ($all as $r) {
    $rowSource = ($r['source'] ?? 'po') === 'ms' ? 'ms' : 'po';
    $itemName = $materialNames[$r['materialId'] ?? ''] ?? ($r['item'] ?? '-');
    $grnId = (string)($r['grnId'] ?? '');
    $grn = $grnId !== '' ? (($rowSource === 'ms' ? $msGrnById : $grnById)[$grnId] ?? null) : null;
    $receivedQty = isset($r['receivedQty']) ? (float)$r['receivedQty'] : (float)($grn['qty'] ?? 0);
    $returnedQty = $rowSource === 'ms' ? (float)($grn['returnedQty'] ?? ($r['returnedQty'] ?? 0)) : ($grnId !== '' ? purchasing_grn_total_returned($grnId) : 0.0);
    $stocked = ($grn['status'] ?? '') === 'stocked';
    $stockQty = isset($r['storedQty']) ? (float)$r['storedQty'] : ($stocked ? max(0.0, round($receivedQty - $returnedQty, 3)) : 0.0);
    $rowUnit = $rowSource === 'ms' ? (string)($grn['unit'] ?? 'Kg') : ($materialUnits[$r['materialId'] ?? ''] ?? 'Kg');
    $out[] = [
        'id' => $r['id'] ?? '', 'source' => $rowSource, 'itemName' => $itemName, 'grnId' => $grnId,
        'leftId' => $rowSource === 'ms' ? (($r['materialSupplyId'] ?? '') ?: '') : (($r['poId'] ?? '') ?: ''),
        'receivedQty' => $receivedQty, 'inspectedQty' => isset($r['inspectedQty']) ? (float)$r['inspectedQty'] : null,
        'hasStored' => isset($r['storedQty']) || $stocked, 'stockQty' => $stockQty,
        'returnedQty' => $returnedQty, 'returnReason' => implode('; ', $returnReasonsByGrn[$grnId] ?? []),
        'unit' => $rowUnit, 'date' => $r['date'] ?? '', 'result' => $r['result'] ?? '',
        'q' => mb_strtolower(($r['id'] ?? '') . ' ' . $grnId . ' ' . ($r['poId'] ?? '') . ' ' . ($r['materialSupplyId'] ?? '') . ' ' . $itemName . ' ' . ($r['inspector'] ?? '')),
    ];
}
json_response(['inspections' => $out]);
