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

layout_start('reportCycleTime');
?>
    <div class="page-head">
      <div><h3>Cycle Time Report</h3><div class="desc"><?= h($co['name']) ?> &middot; Machining operation-wise actual vs expected production</div></div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-csv me-1"></i>Download</a></div>
    </div>
    <div class="card-pp">
      <table class="pp-table">
        <thead><tr><th>Operation</th><th>Quantity</th><th>Expected Production</th><th>Efficiency</th></tr></thead>
        <tbody id="cycleRepTbody"><tr><td colspan="4"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('cycleRepTbody');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function num(v) { var f = Number(v) || 0; return f === Math.trunc(f) ? String(Math.trunc(f)) : String(f); }

  function render(rows) {
    if (!rows.length) {
      tbody.innerHTML = '<tr><td colspan="4"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No Machining entries logged yet</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    rows.forEach(function (r) {
      var eff = r.expected ? Math.round(r.actual / r.expected * 100) : null;
      var effCell = '-';
      if (eff !== null) {
        var cls = eff >= 100 ? 'badge-green' : (eff >= 75 ? 'badge-amber' : 'badge-red');
        effCell = '<span class="badge-pp ' + cls + '">' + eff + '%</span>';
      }
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td>' + esc(r.label) + '</td>' +
        '<td class="mono">' + esc(num(r.qty)) + '</td>' +
        '<td class="mono">' + (r.expected ? esc(num(r.expected)) : '-') + '</td>' +
        '<td>' + effCell + '</td>';
      tbody.appendChild(tr);
    });
  }

  fetch(BASE + '/api/reports.php?type=cycletime', { credentials: 'same-origin' })
    .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
    .then(function (res) { if (res.ok) render(res.data.rows || []); else tbody.innerHTML = '<tr><td colspan="4"><div class="empty-state">' + (res.data.error || 'Could not load report.') + '</div></td></tr>'; })
    .catch(function () { tbody.innerHTML = '<tr><td colspan="4"><div class="empty-state">Could not load report.</div></td></tr>'; });
})();
</script>
<?php layout_end();
