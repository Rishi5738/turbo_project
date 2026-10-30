<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_forge_only('reportToolBased');

$co = current_company();
$tools = db_scoped('tools');

if (get('export') === 'csv') {
    if (!$tools) { flash_error('No tools to export'); redirect(url('reportToolBased')); }
    $rows = [];
    foreach ($tools as $t) {
        $rows[] = [$t['name'] ?? '', $t['category'] ?? '', $t['machineType'] ?? '', $t['currentStock'] ?? '', $t['lowStockLevel'] ?? '',
            !empty($t['highStockLevel']) ? $t['highStockLevel'] : '', !empty($t['ratedLifeHours']) ? $t['ratedLifeHours'] : '', $t['usedLifeHours'] ?? 0, $t['status'] ?? ''];
    }
    csv_download($co['code'] . '_Tool_Based_Report.csv', ['Tool', 'Category', 'Machine Type', 'Current Stock', 'Low Stock Level', 'High Stock Level', 'Rated Life (Hrs)', 'Used Life (Hrs)', 'Status'], $rows);
}

layout_start('reportToolBased');
?>
    <div class="page-head">
      <div><h3>Tool-Based Report</h3><div class="desc"><?= h($co['name']) ?> &middot; stock &amp; life status of every tool</div></div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-csv me-1"></i>Download</a></div>
    </div>
    <div class="card-pp">
      <table class="pp-table">
        <thead><tr><th>Tool</th><th>Category</th><th>Machine Type</th><th>Current Stock</th><th>Rated Life (Hrs)</th><th>Used Life (Hrs)</th><th>Life Used</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($tools as $t):
            $rated = (float)($t['ratedLifeHours'] ?? 0);
            $lifePct = $rated ? min(100, (int)round((float)($t['usedLifeHours'] ?? 0) / $rated * 100)) : null;
            $low = (float)($t['currentStock'] ?? 0) <= (float)($t['lowStockLevel'] ?? 0);
            $end = $lifePct !== null && $lifePct >= 90; ?>
          <tr><td><?= h($t['name'] ?? '') ?></td><td><?= h(($t['category'] ?? '') ?: '-') ?></td><td><?= h(($t['machineType'] ?? '') ?: '-') ?></td><td class="mono"><?= h(core_num($t['currentStock'] ?? 0)) ?> <?= h(($t['unit'] ?? '') ?: 'Pcs') ?></td>
            <td class="mono"><?= $rated ? h(core_num($rated)) : '-' ?></td><td class="mono"><?= h(core_num($t['usedLifeHours'] ?? 0)) ?></td>
            <td><?= $lifePct !== null ? $lifePct . '%' : '-' ?></td>
            <td><span class="badge-pp <?= $low ? 'badge-red' : ($end ? 'badge-amber' : 'badge-green') ?>"><?= $low ? 'LOW STOCK' : ($end ? 'LIFE END' : 'OK') ?></span></td>
          </tr>
        <?php endforeach; if (!$tools): ?>
          <tr><td colspan="8"><div class="empty-state"><i class="fa-solid fa-screwdriver-wrench"></i>No tools tracked yet — add tools under Inventory</div></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
<?php layout_end();
