<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_forge_only('reportToolLife');

layout_start('reportToolLife');
?>
    <div class="page-head"><div><h3>Tool Life Monitoring</h3><div class="desc"><?= h(current_company()['name']) ?> &middot; tracked against rated life in hours, most worn first</div></div></div>
    <div class="card-pp">
      <h6 style="margin-bottom:12px"><i class="fa-solid fa-ruler"></i> Insert Life Monitoring — Logged on Job Cards</h6>
      <table class="pp-table">
        <thead><tr><th>Job Card</th><th>Item</th><th>Tool No</th><th>Insert Name</th><th>Operation</th><th>Readings Logged</th><th>Average</th></tr></thead>
        <tbody id="toolLifeTbody"><tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('toolLifeTbody');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }

  function render(rows) {
    if (!rows.length) {
      tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-ruler"></i>No Insert Life Monitoring entries logged on any job card yet</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    rows.forEach(function (r) {
      var jcUrl = BASE + '/pages/jobcarddetail.php?id=' + encodeURIComponent(r.jcId) + '&tab=Machining';
      var avg = (r.average !== null && r.average !== '') ? esc(r.average) : '-';
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td><a href="' + esc(jcUrl) + '" class="mono" style="font-weight:700">' + esc(r.jcId) + '</a></td>' +
        '<td>' + esc(r.item || '-') + '</td>' +
        '<td>TOOL ' + (parseInt(r.slot, 10) || 0) + '</td>' +
        '<td>' + esc(r.insertName) + '</td>' +
        '<td>' + esc(r.operation || '-') + '</td>' +
        '<td class="mono">' + (parseInt(r.readingCount, 10) || 0) + ' / 12</td>' +
        '<td class="mono">' + avg + '</td>';
      tbody.appendChild(tr);
    });
  }

  fetch(BASE + '/api/reports.php?type=toollife', { credentials: 'same-origin' })
    .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
    .then(function (res) { if (res.ok) render(res.data.rows || []); else tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">' + (res.data.error || 'Could not load report.') + '</div></td></tr>'; })
    .catch(function () { tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">Could not load report.</div></td></tr>'; });
})();
</script>
<?php layout_end();
