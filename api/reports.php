<?php
/**
 * Reports JSON API (data behind Report Master's sub-reports; Tool-Based Report uses api/tools.php directly).
 * GET ?type=cycletime        -> Cycle Time Report rows (forging companies only), mirrors pages/reportCycleTime.php
 * GET ?type=toollife         -> Tool Life Monitoring rows (forging companies only), mirrors pages/reportToolLife.php
 * GET ?type=inspectionparams&materialId=<id> -> checklist parameters for a raw material, mirrors pages/reportInspection.php
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_own() for inspectionparams

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$type = (string)get('type', '');

function reports_api_guard(string $view): void {
    if (!can_access_view($view)) json_error('You do not have access to that report.', 403);
}

function reports_api_forge_only(string $view): void {
    reports_api_guard($view);
    if ((current_company()['type'] ?? '') !== 'forging') json_error('This report is only available for forging companies.', 403);
}

if ($type === 'cycletime') {
    reports_api_forge_only('reportCycleTime');
    $entries = core_machining_entries();
    $procTypes = db_scoped('processTypes');
    $ptExpected = function ($name) use ($procTypes) {
        foreach ($procTypes as $p) if (($p['name'] ?? null) === $name) return $p['expectedPerHour'] ?? 0;
        return null;
    };
    $blank = fn() => ['qty' => 0, 'actual' => 0, 'expected' => 0, 'count' => 0];
    $byOp = [];
    $unassigned = $blank();
    foreach ($entries as $e) {
        $ratePerHour = (float)($ptExpected($e['processType'] ?? null) ?? 0);
        $hours = core_hour_slot_hours((string)($e['hour'] ?? ''));
        $expected = $ratePerHour * $hours;
        $op = (int)($e['operationNo'] ?? 0);
        $q = (float)($e['qtyProduced'] ?? 0);
        if ($op > 0) {
            $byOp[$op] = $byOp[$op] ?? $blank();
            $ref = &$byOp[$op];
        } else {
            $ref = &$unassigned;
        }
        $ref['qty'] += $q; $ref['actual'] += $q; $ref['expected'] += $expected; $ref['count']++;
        unset($ref);
    }
    ksort($byOp);
    $rows = [];
    foreach ($byOp as $n => $r) $rows[] = ['label' => core_ordinal($n) . ' Operation'] + $r;
    if ($unassigned['count']) $rows[] = ['label' => 'Unassigned (legacy entries)'] + $unassigned;
    $rows = array_values(array_filter($rows, fn($r) => $r['count'] > 0));
    json_response(['rows' => $rows]);
}

if ($type === 'toollife') {
    reports_api_forge_only('reportToolLife');
    $jcInserts = [];
    foreach (db_scoped('jobCards') as $jc) {
        foreach ($jc['insertLifeChecks'] ?? [] as $i => $row) {
            $name = trim((string)($row['insertName'] ?? ''));
            if ($name === '') continue;
            $readings = array_values(array_filter($row['readings'] ?? [], fn($v) => $v !== null && $v !== ''));
            $jcInserts[] = ['jcId' => $jc['id'], 'item' => $jc['item'] ?? '', 'slot' => $i + 1, 'insertName' => $name,
                'operation' => $row['operation'] ?? '', 'readingCount' => count($readings), 'average' => $row['average'] ?? null];
        }
    }
    usort($jcInserts, fn($a, $b) => strnatcasecmp((string)($b['jcId'] ?? ''), (string)($a['jcId'] ?? '')));
    json_response(['rows' => $jcInserts]);
}

if ($type === 'inspectionparams') {
    reports_api_guard('reportInspection');
    $materialId = (string)get('materialId', '');
    $mat = $materialId !== '' ? stock_own('rawMaterials', $materialId) : null;
    json_response(['params' => $mat ? core_inspection_params($mat['name'] ?? '') : []]);
}

json_error('Unknown report type', 400);
