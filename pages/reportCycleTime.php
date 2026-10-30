<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_forge_only('reportCycleTime');

$co = current_company();
$entries = core_machining_entries();
$procTypes = db_scoped('processTypes');
$ptExpected = function ($name) use ($procTypes) {
    foreach ($procTypes as $p) if (($p['name'] ?? null) === $name) return $p['expectedPerHour'] ?? 0;
    return null;
};

if (get('export') === 'csv') {
    if (!$entries) { flash_error('No Machining entries to export'); redirect(url('reportCycleTime')); }
    $rows = [];
    foreach ($entries as $e) {
        $m = db_find('machines', $e['machineId'] ?? '');
        $exp = $ptExpected($e['processType'] ?? null);
        $rows[] = [$e['jcId'], fmt_date($e['date'] ?? ''), $m['name'] ?? '', $e['operationNo'] ?? '', $e['processType'] ?? '', $e['qtyProduced'] ?? 0, $exp === null ? '' : core_num($exp)];
    }
    csv_download($co['code'] . '_Cycle_Time_Report.csv', ['Job Card ID', 'Date', 'Machine', 'Operation No', 'Process Type', 'Qty Produced', 'Expected / Hour'], $rows);
}

$blank = fn() => ['qty' => 0, 'actual' => 0, 'expected' => 0, 'count' => 0];
$byOp = []; foreach ([1, 2, 3, 4, 5, 6] as $n) $byOp[$n] = $blank();
$unassigned = $blank();
foreach ($entries as $e) {
    $ratePerHour = (float)($ptExpected($e['processType'] ?? null) ?? 0);
    $hours = core_hour_slot_hours((string)($e['hour'] ?? ''));
    $expected = $ratePerHour * $hours;
    $op = (int)($e['operationNo'] ?? 0);
    $q = (float)($e['qtyProduced'] ?? 0);
    $b = ($op && isset($byOp[$op])) ? $op : null;
    $ref = &$unassigned;
    if ($b !== null) $ref = &$byOp[$b];
    $ref['qty'] += $q; $ref['actual'] += $q; $ref['expected'] += $expected; $ref['count']++;
    unset($ref);
}
$rows = [];
foreach ($byOp as $n => $r) $rows[] = ['label' => core_ordinal($n) . ' Operation'] + $r;
if ($unassigned['count']) $rows[] = ['label' => 'Unassigned (legacy entries)'] + $unassigned;
$rows = array_values(array_filter($rows, fn($r) => $r['count'] > 0));

layout_start('reportCycleTime');
?>
    <div class="page-head">
      <div><h3>Cycle Time Report</h3><div class="desc"><?= h($co['name']) ?> &middot; Machining operation-wise actual vs expected production</div></div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-csv me-1"></i>Download</a></div>
    </div>
    <div class="card-pp">
      <table class="pp-table">
        <thead><tr><th>Operation</th><th>Quantity</th><th>Actual Production</th><th>Expected Production</th><th>Efficiency</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r):
            $eff = $r['expected'] ? (int)round($r['actual'] / $r['expected'] * 100) : null; ?>
          <tr><td><?= h($r['label']) ?></td><td class="mono"><?= h(core_num($r['qty'])) ?></td><td class="mono"><?= h(core_num($r['actual'])) ?></td><td class="mono"><?= $r['expected'] ? h(core_num($r['expected'])) : '-' ?></td>
            <td><?php if ($eff !== null): ?><span class="badge-pp <?= $eff >= 100 ? 'badge-green' : ($eff >= 75 ? 'badge-amber' : 'badge-red') ?>"><?= $eff ?>%</span><?php else: ?>-<?php endif; ?></td></tr>
        <?php endforeach; if (!$rows): ?>
          <tr><td colspan="5"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No Machining entries logged yet</div></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
<?php layout_end();
