<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();

$all = db_scoped('vendorPayments');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $pm) {
        $v = purchasing_company_vendor($pm['vendorId'] ?? '');
        $rows[] = [
            $pm['id'],
            fmt_date($pm['date'] ?? ''),
            $v ? $v['name'] : '',
            $v['gstin'] ?? '',
            $v['phone'] ?? '',
            $pm['amount'] ?? 0,
            strtoupper((string)($pm['mode'] ?? '')),
            $pm['refNo'] ?? '',
        ];
    }
    csv_download($co['code'] . '_VendorPayments.csv', [
        'Payment No.', 'Payment Date', 'Vendor', 'Vendor GSTIN', 'Vendor Phone',
        'Amount (₹)', 'Payment Mode', 'Reference / Cheque No.'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $pm) {
        $v = purchasing_company_vendor($pm['vendorId'] ?? '');
        $rows[] = [$i + 1, h($pm['id'] ?? '-'), h($v ? $v['name'] : '-'), '<span style="color:#dc2626">' . h(inr($pm['amount'] ?? 0)) . '</span>', h(($pm['mode'] ?? '') ?: '-'), h(($pm['refNo'] ?? '') ?: '-'), h(!empty($pm['date']) ? fmt_date($pm['date']) : '-')];
    }
    print_document('Vendor Payments List', ['#', 'Payment No.', 'Vendor', 'Amount', 'Mode', 'Ref No.', 'Date'], $rows);
}

layout_start('vendorpayments');
?>
    <div class="page-head">
      <div><h3>Vendor Payments</h3><div class="desc"><?= h($co['name']) ?> &middot; payments made to vendors against their opening balance</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('vendorpaymentform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Record Payment</a>
      </div>
    </div>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="vpaySearch" class="list-search-box" placeholder="Search by payment no., vendor or ref no…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Mode</label>
        <select class="form-select form-select-sm" id="vpayModeFilter">
          <option value="">All Modes</option><option>NEFT</option><option>UPI</option><option>Cash</option><option>Cheque</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Date From</label><input type="date" class="form-control form-control-sm" id="vpayDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Date To</label><input type="date" class="form-control form-control-sm" id="vpayDateTo"></div>
    </div></div>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th style="width:16%">Payment No.</th><th style="width:22%">Vendor</th><th style="width:13%;text-align:right">Amount</th><th style="width:11%">Mode</th><th style="width:14%">Ref No.</th><th style="width:12%">Date</th><th style="width:8%;text-align:right">Actions</th></tr></thead>
      <tbody id="vpayTbody"><tr><td colspan="8"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading payments&hellip;</div></td></tr></tbody>
    </table>
    <div id="vpayPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('vpayTbody');
  var pager = ppClientPaginate(document.getElementById('vpayPager'), function (pageItems, start) { render(pageItems, start); });
  var allPayments = [];
  var searchInput = document.getElementById('vpaySearch');
  var modeFilter = document.getElementById('vpayModeFilter');
  var dateFrom = document.getElementById('vpayDateFrom');
  var dateTo = document.getElementById('vpayDateTo');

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
      var msg = allPayments.length ? 'No vendor payments match your search' : 'No vendor payments recorded';
      tbody.innerHTML = '<tr><td colspan="8"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (pm, i) {
      i += start;
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td class="mono">' + esc(pm.id) + ((pm.proofFiles || []).length ? ' <i class="fa-solid fa-paperclip" style="color:var(--pp-stone-400);font-size:11px" title="' + (pm.proofFiles.length) + ' attachment(s)"></i>' : '') + '</td>' +
        '<td>' + esc(pm.vendorName || '-') + '</td>' +
        '<td class="mono" style="text-align:right;color:var(--pp-red);font-weight:700">' + esc(inr(pm.amount || 0)) + '</td>' +
        '<td><span class="badge-pp badge-blue">' + esc(pm.mode || '') + '</span></td>' +
        '<td class="mono">' + esc(pm.refNo || '') + '</td>' +
        '<td>' + esc(fmtDate(pm.date)) + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            (pm.proofFiles || []).map(function (pf) {
              return '<li><a class="dropdown-item" href="' + (pf.dataUrl || '#') + '" download="' + esc(pf.name || 'attachment') + '" target="_blank" rel="noopener"><i class="fa-solid fa-paperclip"></i>' + esc(pf.name || 'Attachment') + '</a></li>';
            }).join('') +
            '<li><button type="button" class="dropdown-item text-danger vpay-del" data-id="' + esc(pm.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var mode = modeFilter.value;
    var from = dateFrom.value;
    var to = dateTo.value;
    var filtered = allPayments.filter(function (pm) {
      if (mode && pm.mode !== mode) return false;
      if (from && (!pm.date || pm.date < from)) return false;
      if (to && (!pm.date || pm.date > to)) return false;
      if (q) {
        var hay = [pm.id, pm.vendorName, pm.refNo].join(' ').toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/vendorpayments.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allPayments = data.vendorPayments || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="8"><div class="empty-state">Could not load vendor payments.</div></td></tr>'; });
  }

  [searchInput, modeFilter, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.vpay-del');
    if (!btn) return;
    var msg = 'Are you sure you want to delete payment "' + btn.dataset.id + '"? This cannot be undone. The amount will be added back to the vendor\'s outstanding balance.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Payment?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/vendorpayments.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete payment.'); })
        .catch(function () { alert('Could not delete payment.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
