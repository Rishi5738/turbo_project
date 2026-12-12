<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();

$all = db_scoped('customers');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $c) {
        $rows[] = [
            $c['id'] ?? '',
            $c['name'] ?? '',
            $c['type'] ?? 'Company',
            $c['contactPerson'] ?? '',
            $c['phone'] ?? '',
            $c['altPhone'] ?? '',
            $c['email'] ?? '',
            $c['gstin'] ?? '',
            $c['pan'] ?? '',
            $c['address'] ?? '',
            $c['city'] ?? '',
            $c['state'] ?? '',
            $c['pincode'] ?? '',
            $c['shippingAddress'] ?? '',
            $c['shippingCity'] ?? '',
            $c['shippingState'] ?? '',
            $c['shippingPincode'] ?? '',
            $c['creditLimit'] ?? 0,
            $c['creditPeriod'] ?? 0,
            $c['paymentTerms'] ?? '',
            $c['openingBalance'] ?? 0,
            $c['closingBalance'] ?? 0,
            $c['outstanding'] ?? 0,
            $c['notes'] ?? '',
            $c['createdDate'] ?? ''
        ];
    }
    csv_download($co['code'] . '_Customers.csv', [
        'Customer ID', 'Customer Name', 'Type', 'Contact Person', 'Phone', 'Alternate Phone',
        'Email', 'GSTIN', 'PAN', 'Billing Address', 'City', 'State', 'Pincode',
        'Shipping Address', 'Shipping City', 'Shipping State', 'Shipping Pincode',
        'Credit Limit (₹)', 'Credit Period (Days)', 'Payment Terms', 'Opening Balance (₹)',
        'Closing Balance (₹)', 'Outstanding (₹)', 'Notes', 'Created Date'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $c) {
        $out = sales_num($c['outstanding'] ?? 0);
        $rows[] = [
            h($i + 1),
            h(!empty($c['createdDate']) ? fmt_date($c['createdDate']) : '-'),
            h(($c['name'] ?? '') ?: '-'),
            h(($c['type'] ?? '') ?: 'Company'),
            h(($c['contactPerson'] ?? '') ?: '-'),
            h(($c['phone'] ?? '') ?: '-'),
            h(($c['city'] ?? '') ?: '-'),
            '<span style="color:' . ($out > 0 ? '#dc2626' : '#16a34a') . '">' . h(inr($out)) . '</span>'
        ];
    }
    print_document('Customer List', ['#', 'Date', 'Name', 'Type', 'Contact Person', 'Phone', 'City', 'Outstanding'], $rows, '', $co);
}

layout_start('customers');

// Pull the Type filter's options from whatever types are actually in use (plus the configured
// managed list), so a custom type like "Manufacturer" added via the form also shows up here.
$typeFilterOpts = ['' => 'All Types'];
foreach (sales_customer_type_options() as $t) $typeFilterOpts[$t] = $t;
foreach ($all as $c) { $t = ($c['type'] ?? '') ?: 'Company'; if (!isset($typeFilterOpts[$t])) $typeFilterOpts[$t] = $t; }
?>
    <div class="page-head">
      <div><h3>Customers</h3><div class="desc"><?= h($co['name']) ?> &middot; <?= count($all) ?> customers</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-pdf me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('customerform')) ?>"><i class="fa-solid fa-plus me-1"></i>Add Customer</a>
      </div>
    </div>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="custSearch" class="list-search-box" placeholder="Search by name or mobile…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:180px"><label>Type</label>
        <select class="form-select form-select-sm" id="custTypeFilter">
          <?php foreach ($typeFilterOpts as $val => $label): ?>
            <option value="<?= h($val) ?>"><?= h($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Created Date From</label><input type="date" class="form-control form-control-sm" id="custDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Created Date To</label><input type="date" class="form-control form-control-sm" id="custDateTo"></div>
    </div></div>

    <div class="card-pp card-flush">
      <table class="pp-table" style="table-layout:fixed">
        <thead><tr>
          <th style="width:4%">S.No</th>
          <th style="width:14%">Date</th>
          <th style="width:17%">Name</th><th style="width:9%">Type</th><th style="width:15%">Contact Person</th>
          <th style="width:11%">Phone</th><th style="width:10%">City</th>
          <th style="width:11%;text-align:right">Outstanding</th>
          <th style="width:9%;text-align:right">Actions</th>
        </tr></thead>
        <tbody id="custTbody"><tr><td colspan="9"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading customers&hellip;</div></td></tr></tbody>
      </table>
      <div id="custPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('custTbody');
  var pager = ppClientPaginate(document.getElementById('custPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 10 });
  var allCustomers = [];
  var searchInput = document.getElementById('custSearch');
  var typeFilter = document.getElementById('custTypeFilter');
  var dateFrom = document.getElementById('custDateFrom');
  var dateTo = document.getElementById('custDateTo');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function inr(n) { return '₹' + (Number(n) || 0).toLocaleString('en-IN'); }
  function fmtDate(d) {
    if (!d) return '-';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '-';
    var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }

  function render(list, start) {
    if (!list.length) {
      var msg = allCustomers.length ? 'No customers match your search' : 'No customers added yet';
      tbody.innerHTML = '<tr><td colspan="9"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (c, i) {
      i += start;
      var out = Number(c.outstanding) || 0;
      var detail = BASE + '/pages/customerdetail.php?id=' + encodeURIComponent(c.id);
      var editUrl = BASE + '/pages/customerform.php?id=' + encodeURIComponent(c.id);
      var outstandingUrl = BASE + '/pages/customeroutstanding.php?id=' + encodeURIComponent(c.id);
      var paymentUrl = BASE + '/pages/customerpaymentdetail.php?id=' + encodeURIComponent(c.id);
      var ctype = c.type || 'Company';
      var typeBadgeCls = ctype === 'Individual' ? 'badge-blue' : (ctype === 'Company' ? 'badge-green' : 'badge-stone');
      var tr = document.createElement('tr');
      tr.dataset.href = detail;
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td>' + esc(fmtDate(c.createdDate)) + '</td>' +
        '<td style="font-weight:700"><a href="' + esc(detail) + '" style="color:inherit;text-decoration:none">' + esc(c.name || '') + '</a></td>' +
        '<td><span class="badge-pp ' + typeBadgeCls + '">' + esc(ctype) + '</span></td>' +
        '<td>' + esc(c.contactPerson || '-') + '</td>' +
        '<td class="mono">' + esc(c.phone || '-') + '</td>' +
        '<td>' + esc(c.city || '-') + '</td>' +
        '<td class="mono" style="text-align:right;color:' + (out > 0 ? 'var(--pp-red)' : 'var(--pp-green)') + ';font-weight:700">' + esc(inr(out)) + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(detail) + '"><i class="fa-solid fa-eye"></i>View</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(outstandingUrl) + '"><i class="fa-solid fa-triangle-exclamation"></i>Pending Payment</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(paymentUrl) + '"><i class="fa-solid fa-money-check-dollar"></i>Payment Detail</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger cust-del" data-id="' + esc(c.id) + '" data-name="' + esc(c.name || '') + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var type = typeFilter.value;
    var from = dateFrom.value;
    var to = dateTo.value;
    var filtered = allCustomers.filter(function (c) {
      if (type && (c.type || 'Company') !== type) return false;
      var created = c.createdDate || '';
      if (from && (!created || created < from)) return false;
      if (to && (!created || created > to)) return false;
      if (q) {
        var hay = [c.name, c.phone, c.altPhone].join(' ').toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/customers.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allCustomers = data.customers || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="9"><div class="empty-state">Could not load customers.</div></td></tr>'; });
  }

  [searchInput, typeFilter, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.cust-del');
    if (!btn) return;
    var msg = 'Delete "' + btn.dataset.name + '"? This cannot be undone.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Customer?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/customers.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete customer.'); })
        .catch(function () { alert('Could not delete customer.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
