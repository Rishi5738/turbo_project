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
        <tbody id="toolRepTbody"><tr><td colspan="8"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading tools&hellip;</div></td></tr></tbody>
      </table>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('toolRepTbody');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function num(n) { return (Number(n) || 0).toLocaleString('en-IN'); }

  function render(tools) {
    if (!tools.length) {
      tbody.innerHTML = '<tr><td colspan="8"><div class="empty-state"><i class="fa-solid fa-screwdriver-wrench"></i>No tools tracked yet — add tools under Inventory</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    tools.forEach(function (t) {
      var rated = Number(t.ratedLifeHours) || 0;
      var used = Number(t.usedLifeHours) || 0;
      var lifePct = rated ? Math.min(100, Math.round(used / rated * 100)) : null;
      var low = (Number(t.currentStock) || 0) <= (Number(t.lowStockLevel) || 0);
      var end = lifePct !== null && lifePct >= 90;
      var statusCls = low ? 'badge-red' : (end ? 'badge-amber' : 'badge-green');
      var statusLabel = low ? 'LOW STOCK' : (end ? 'LIFE END' : 'OK');
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td>' + esc(t.name || '') + '</td>' +
        '<td>' + esc(t.category || '-') + '</td>' +
        '<td>' + esc(t.machineType || '-') + '</td>' +
        '<td class="mono">' + esc(num(t.currentStock || 0)) + ' ' + esc(t.unit || 'Pcs') + '</td>' +
        '<td class="mono">' + (rated ? esc(num(rated)) : '-') + '</td>' +
        '<td class="mono">' + esc(num(used)) + '</td>' +
        '<td>' + (lifePct !== null ? lifePct + '%' : '-') + '</td>' +
        '<td><span class="badge-pp ' + statusCls + '">' + statusLabel + '</span></td>';
      tbody.appendChild(tr);
    });
  }

  fetch(BASE + '/api/tools.php', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (data) { render(data.tools || []); })
    .catch(function () { tbody.innerHTML = '<tr><td colspan="8"><div class="empty-state">Could not load tools.</div></td></tr>'; });
})();
</script>
<?php layout_end();
