<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_login();

layout_start('machinemaster');
?>
    <div class="page-head">
      <div><h3>Process Master</h3><div class="desc"><?= h(current_company()['name']) ?> &middot; machining process types</div></div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(url('processtypeform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Add Process Type</a></div>
    </div>
    <div class="card-pp">
        <table class="pp-table">
          <thead><tr><th>Process Type</th><th>Expected / Hour (Pcs)</th><th></th></tr></thead>
          <tbody id="ptTbody"><tr><td colspan="3"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
        </table>
        <div id="ptPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('ptTbody');
  var pager = ppClientPaginate(document.getElementById('ptPager'), function (pageItems) { render(pageItems); }, { perPage: 20 });

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function num(v) { var f = Number(v) || 0; return f === Math.trunc(f) ? String(Math.trunc(f)) : String(f); }

  function render(list) {
    if (!list.length) {
      tbody.innerHTML = '<tr><td colspan="3"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No process types added yet</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (pt) {
      var editUrl = BASE + '/pages/processtypeform.php?ptEditId=' + encodeURIComponent(pt.id);
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td>' + esc(pt.name || '') + '</td>' +
        '<td class="mono">' + (pt.expectedPerHour != null ? esc(num(pt.expectedPerHour)) : '-') + '</td>' +
        '<td><a class="icon-btn" href="' + esc(editUrl) + '" title="Edit"><i class="fa-solid fa-pen"></i></a></td>';
      tbody.appendChild(tr);
    });
  }

  fetch(BASE + '/api/processtypes.php', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (data) { pager.setData(data.processTypes || []); })
    .catch(function () { tbody.innerHTML = '<tr><td colspan="3"><div class="empty-state">Could not load process types.</div></td></tr>'; });
})();
</script>
<?php layout_end();
