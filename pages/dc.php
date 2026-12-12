<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();

$all = db_scoped('deliveryChallans');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $d) {
        $inv = !empty($d['invoiceId']) ? db_find('invoices', $d['invoiceId']) : null;
        $cust = $inv && !empty($inv['customerId']) ? db_find('customers', $inv['customerId']) : null;
        $custName = $cust ? ($cust['name'] ?? '') : '';
        $billNo = $inv ? (($inv['billNo'] ?? '') ?: $inv['id']) : ($d['invoiceId'] ?? '');
        $rows[] = [
            $d['id'],
            fmt_date($d['date'] ?? ''),
            $billNo,
            $custName,
            $d['item'] ?? '',
            $d['hsn'] ?? '',
            $d['qty'] ?? 0,
            $d['itemAmount'] ?? 0,
            $d['vehicleNo'] ?? '',
            $d['driverName'] ?? ''
        ];
    }
    csv_download($co['code'] . '_DeliveryChallans.csv', [
        'DC No.', 'DC Date', 'Invoice / Bill No.', 'Customer', 'Item Description',
        'HSN Code', 'Qty Dispatched', 'Item Amount (₹)', 'Vehicle No.', 'Driver Name'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $d) $rows[] = [h($i + 1), h($d['id']), h(($d['invoiceId'] ?? '') ?: '-'), h(($d['item'] ?? '') ?: '-'), h($d['qty'] ?? 0), h(!empty($d['date']) ? fmt_date($d['date']) : '-'), h(($d['vehicleNo'] ?? '') ?: '-'), h(($d['driverName'] ?? '') ?: '-')];
    print_document('Delivery Challan List', ['#', 'DC No.', 'Invoice Ref', 'Item', 'Qty', 'Date', 'Vehicle No', 'Driver'], $rows, '', $co);
}

layout_start('dc');
?>
    <div class="page-head">
      <div><h3>Delivery Challan</h3><div class="desc"><?= h($co['name']) ?> &middot; dispatch documentation</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('dcform', ['detailBackView' => 'dc'])) ?>"><i class="fa-solid fa-plus me-1"></i>New Delivery Challan</a>
      </div>
    </div>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="dcSearch" class="list-search-box" placeholder="Search by DC no., invoice ref, item, vehicle or driver…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Date From</label><input type="date" class="form-control form-control-sm" id="dcDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Date To</label><input type="date" class="form-control form-control-sm" id="dcDateTo"></div>
    </div></div>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th>DC No.</th><th>Invoice Ref</th><th>Item</th><th>Qty</th><th>Date</th><th>Vehicle No</th><th>Driver</th><th style="text-align:right">Actions</th></tr></thead>
      <tbody id="dcTbody"><tr><td colspan="9"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading delivery challans&hellip;</div></td></tr></tbody>
    </table>
    <div id="dcPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('dcTbody');
  var pager = ppClientPaginate(document.getElementById('dcPager'), function (pageItems, start) { render(pageItems, start); });
  var allDcs = [];
  var searchInput = document.getElementById('dcSearch');
  var dateFrom = document.getElementById('dcDateFrom');
  var dateTo = document.getElementById('dcDateTo');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(iso) {
    if (!iso) return '-';
    var p = String(iso).split('-');
    if (p.length !== 3) return '-';
    var m = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return p[2] + ' ' + m[parseInt(p[1], 10) - 1] + ' ' + p[0];
  }

  function render(list, start) {
    if (!list.length) {
      var msg = allDcs.length ? 'No delivery challans match your search' : 'No DCs yet';
      tbody.innerHTML = '<tr><td colspan="9"><div class="empty-state"><i class="fa-solid fa-inbox"></i>' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (d, i) {
      i += start;
      var view = BASE + '/pages/dcdetail.php?id=' + encodeURIComponent(d.id) + '&detailBackView=dc';
      var editUrl = BASE + '/pages/dcform.php?id=' + encodeURIComponent(d.id) + '&detailBackView=dc';
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td class="mono" style="font-weight:600"><a href="' + esc(view) + '" style="color:inherit;text-decoration:none">' + esc(d.id) + '</a></td>' +
        '<td class="mono">' + esc(d.invoiceId || '') + '</td>' +
        '<td>' + esc(d.item || '') + '</td>' +
        '<td class="mono">' + esc(d.qty || '') + '</td>' +
        '<td>' + esc(fmtDate(d.date || '')) + '</td>' +
        '<td class="mono">' + esc(d.vehicleNo || '') + '</td>' +
        '<td>' + esc(d.driverName || '') + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(view) + '"><i class="fa-solid fa-eye"></i>View</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger dc-del" data-id="' + esc(d.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var from = dateFrom.value;
    var to = dateTo.value;
    var filtered = allDcs.filter(function (d) {
      if (from && (!d.date || d.date < from)) return false;
      if (to && (!d.date || d.date > to)) return false;
      if (q) {
        var hay = [d.id, d.invoiceId, d.item, d.vehicleNo, d.driverName].join(' ').toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/dc.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allDcs = data.dcs || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="9"><div class="empty-state">Could not load delivery challans.</div></td></tr>'; });
  }

  [searchInput, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.dc-del');
    if (!btn) return;
    var msg = 'Are you sure you want to delete delivery challan "' + btn.dataset.id + '"? This cannot be undone.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Delivery Challan?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/dc.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete delivery challan.'); })
        .catch(function () { alert('Could not delete delivery challan.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
