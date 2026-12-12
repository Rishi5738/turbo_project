<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$listUrl = url('materials');

$materials = db_scoped('rawMaterials');

$export = get('export');
if ($export === 'csv' || $export === 'print') {
    $headers = ['Material Code', 'Material Name', 'Unit', 'Current Stock', 'Low Stock Level', 'Daily Avg Consumption', 'Status'];
    $rows = [];
    foreach ($materials as $m) {
        $rows[] = [
            $m['id'] ?? '', $m['name'] ?? '', $m['unit'] ?? '', $m['currentStock'] ?? 0,
            $m['reorderLevel'] ?? 0,
            $m['dailyAvg'] ?? 0, stock_state_text(stock_raw_state($m)),
        ];
    }
    $file = $co['code'] . '_MaterialMaster.csv';
    $pTitle = 'Material Master List';
    $pHeaders = ['#', 'Material ID', 'Material Name', 'Current Stock', 'Low Stock Level'];
    $pRows = [];
    foreach ($materials as $i => $m) {
        $u = $m['unit'] ?? '';
        $pRows[] = [$i + 1, h($m['id'] ?? ''), h($m['name']), h(stock_in($m['currentStock'] ?? 0) . ' ' . $u), h(stock_in($m['reorderLevel'] ?? 0) . ' ' . $u)];
    }
    if ($export === 'csv') csv_download($file, $headers, $rows);
    print_document($pTitle, $pHeaders, $pRows);
}

layout_start('materials');
?>
    <div class="page-head">
      <div><h3>Material Master</h3><div class="desc"><?= h($co['name']) ?> &middot; master list of materials used across Purchase Orders &amp; Inventory</div></div>
      <div class="page-head-right d-flex gap-2">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('materialform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Add Material</a>
      </div>
    </div>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="matSearch" class="list-search-box" placeholder="Search by name or code…" autocomplete="off"></div>
      </div>
    </div></div>

    <div class="card-pp card-flush"><table class="pp-table">
        <thead><tr>
          <th style="width:45px">S.No</th>
          <th style="white-space:nowrap">Material ID</th>
          <th style="min-width:180px">Material Name</th>
          <th style="white-space:nowrap">Current Stock</th>
          <th style="white-space:nowrap">Low Stock Level</th>
          <th style="width:85px;text-align:right;white-space:nowrap">Actions</th>
        </tr></thead>
        <tbody id="matTbody"><tr><td colspan="6"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading materials&hellip;</div></td></tr></tbody>
      </table>
      <div id="matPager"></div>
      </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('matTbody');
  var pager = ppClientPaginate(document.getElementById('matPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 10 });
  var allMaterials = [];
  var searchInput = document.getElementById('matSearch');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function num(n) { var f = Number(n) || 0; return f === Math.trunc(f) ? String(Math.trunc(f)) : String(f); }

  function render(list, start) {
    if (!list.length) {
      var msg = allMaterials.length ? 'No materials match your search' : 'No materials added yet';
      tbody.innerHTML = '<tr><td colspan="6"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (m, i) {
      i += start;
      var editUrl = BASE + '/pages/materialform.php?id=' + encodeURIComponent(m.id);
      var u = m.unit || '';
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td class="mono">' + esc(m.id || '') + '</td>' +
        '<td>' + esc(m.name || '') + '</td>' +
        '<td class="mono">' + esc(num(m.currentStock || 0)) + ' ' + esc(u) + '</td>' +
        '<td class="mono">' + esc(num(m.reorderLevel || 0)) + ' ' + esc(u) + '</td>' +
        '<td style="white-space:nowrap;text-align:right;width:85px">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger mat-del" data-id="' + esc(m.id) + '" data-name="' + esc(m.name || '') + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var filtered = allMaterials.filter(function (m) {
      if (!q) return true;
      var hay = [m.name, m.id].join(' ').toLowerCase();
      return hay.indexOf(q) !== -1;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/rawmaterials.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allMaterials = data.rawMaterials || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="6"><div class="empty-state">Could not load materials.</div></td></tr>'; });
  }

  searchInput.addEventListener('input', applyFilters);

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.mat-del');
    if (!btn) return;
    var msg = 'Delete "' + btn.dataset.name + '"? This cannot be undone.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Record?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/rawmaterials.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete material.'); })
        .catch(function () { alert('Could not delete material.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
