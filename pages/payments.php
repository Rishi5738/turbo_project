<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_login();

$co = current_company();

$all = db_scoped('paymentReceipts');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $pm) {
        $cust = billing_customer($pm['customerId'] ?? null);
        $rows[] = [
            $pm['id'],
            fmt_date($pm['date'] ?? ''),
            $cust ? $cust['name'] : '',
            $cust['gstin'] ?? '',
            $cust['phone'] ?? '',
            $pm['invoiceId'] ?? '',
            $pm['amount'] ?? 0,
            $pm['tdsPercent'] ?? 0,
            $pm['tdsAmount'] ?? 0,
            $pm['receivedAmount'] ?? ($pm['amount'] ?? 0),
            strtoupper((string)($pm['mode'] ?? '')),
            $pm['refNo'] ?? '',
            $pm['notes'] ?? ''
        ];
    }
    csv_download($co['code'] . '_PaymentReceipts.csv', [
        'Receipt No.', 'Receipt Date', 'Customer', 'Customer GSTIN', 'Customer Phone',
        'Invoice Ref', 'Amount (₹)', 'TDS %', 'TDS Amount (₹)', 'Amount Received (₹)', 'Payment Mode', 'Reference / Cheque No.', 'Notes / Remarks'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $pm) {
        $cust = billing_customer($pm['customerId'] ?? null);
        $rows[] = [$i + 1, h($pm['id'] ?? '-'), h($cust ? $cust['name'] : '-'), h(($pm['invoiceId'] ?? '') ?: '-'), '<span style="color:#16a34a">' . h(inr($pm['amount'] ?? 0)) . '</span>', h(number_format((float)($pm['tdsAmount'] ?? 0) > 0 ? ($pm['tdsPercent'] ?? 0) : 0, 2)) . '%', h(inr($pm['tdsAmount'] ?? 0)), h(inr($pm['receivedAmount'] ?? ($pm['amount'] ?? 0))), h(($pm['mode'] ?? '') ?: '-'), h(($pm['refNo'] ?? '') ?: '-'), h(!empty($pm['date']) ? fmt_date($pm['date']) : '-')];
    }
    print_document('Payment Receipts List', ['#', 'Receipt No.', 'Customer', 'Invoice Ref', 'Amount', 'TDS %', 'TDS Amount', 'Received', 'Mode', 'Ref No.', 'Date'], $rows);
}

layout_start('payments');
?>
    <div class="page-head">
      <div><h3>Payment Receipts</h3><div class="desc"><?= h($co['name']) ?> &middot; advance &amp; invoice payments received</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('paymentform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Record Payment</a>
      </div>
    </div>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="paySearch" class="list-search-box" placeholder="Search by receipt no., customer, invoice ref or ref no…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Mode</label>
        <select class="form-select form-select-sm" id="payModeFilter">
          <option value="">All Modes</option><option>NEFT</option><option>UPI</option><option>Cash</option><option>Cheque</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Date From</label><input type="date" class="form-control form-control-sm" id="payDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Date To</label><input type="date" class="form-control form-control-sm" id="payDateTo"></div>
    </div></div>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th style="width:12%">Receipt No.</th><th style="width:15%">Customer</th><th style="width:10%">Invoice Ref</th><th style="width:10%;text-align:right">Amount</th><th style="width:9%;text-align:right">TDS</th><th style="width:10%;text-align:right">Received</th><th style="width:8%">Mode</th><th style="width:10%">Ref No.</th><th style="width:8%">Date</th><th style="width:4%;text-align:right">Actions</th></tr></thead>
      <tbody id="payTbody"><tr><td colspan="11"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading payments&hellip;</div></td></tr></tbody>
    </table>
    <div id="payPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('payTbody');
  var pager = ppClientPaginate(document.getElementById('payPager'), function (pageItems, start) { render(pageItems, start); });
  var allPayments = [];
  var searchInput = document.getElementById('paySearch');
  var modeFilter = document.getElementById('payModeFilter');
  var dateFrom = document.getElementById('payDateFrom');
  var dateTo = document.getElementById('payDateTo');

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
      var msg = allPayments.length ? 'No payments match your search' : 'No payments recorded';
      tbody.innerHTML = '<tr><td colspan="11"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (pm, i) {
      i += start;
      var detail = BASE + '/pages/paymentdetail.php?id=' + encodeURIComponent(pm.id) + '&detailBackView=payments';
      var editUrl = BASE + '/pages/paymentform.php?id=' + encodeURIComponent(pm.id);
      var receiptUrl = BASE + '/pages/paymentdetail.php?id=' + encodeURIComponent(pm.id) + '&export=print';
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td class="mono">' + esc(pm.id) + '</td>' +
        '<td>' + esc(pm.customerName || '-') + '</td>' +
        '<td class="mono">' + esc(pm.invoiceId || '') + '</td>' +
        '<td class="mono" style="text-align:right;color:var(--pp-green);font-weight:700">' + esc(inr(pm.amount || 0)) + '</td>' +
        '<td class="mono" style="text-align:right;color:var(--pp-red)">' + ((pm.tdsAmount || 0) > 0 ? esc(inr(pm.tdsAmount)) + ' (' + esc(pm.tdsPercent || 0) + '%)' : '-') + '</td>' +
        '<td class="mono" style="text-align:right">' + esc(inr(pm.receivedAmount != null ? pm.receivedAmount : pm.amount || 0)) + '</td>' +
        '<td><span class="badge-pp badge-blue">' + esc(pm.mode || '') + '</span></td>' +
        '<td class="mono">' + esc(pm.refNo || '') + '</td>' +
        '<td>' + esc(fmtDate(pm.date)) + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(detail) + '"><i class="fa-solid fa-eye"></i>View</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(receiptUrl) + '" target="_blank"><i class="fa-solid fa-receipt"></i>Payment Receipt</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger pay-del" data-id="' + esc(pm.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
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
        var hay = [pm.id, pm.customerName, pm.invoiceId, pm.refNo].join(' ').toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/payments.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allPayments = data.payments || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="11"><div class="empty-state">Could not load payments.</div></td></tr>'; });
  }

  [searchInput, modeFilter, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.pay-del');
    if (!btn) return;
    var msg = 'Are you sure you want to delete payment "' + btn.dataset.id + '"? This cannot be undone. The amount will be reversed on the invoice and the customer\'s outstanding.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Payment?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/payments.php?id=' + encodeURIComponent(btn.dataset.id), {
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
