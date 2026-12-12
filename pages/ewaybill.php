<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/ewaybill.php';
require_login();

$co = current_company();

$all = db_scoped('ewayBills');
usort($all, fn($a, $b) => strcmp((string)($b['date'] ?? $b['ewayBillDate'] ?? $b['ewbDate'] ?? $b['createdAt'] ?? ''), (string)($a['date'] ?? $a['ewayBillDate'] ?? $a['ewbDate'] ?? $a['createdAt'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $e) {
        $taxes = ewb_taxes($e);
        $rows[] = [
            $e['id'],
            $e['invoiceId'] ?? '',
            $e['ewbNo'] ?? '',
            $e['toName'] ?? '',
            $e['toGstin'] ?? '',
            $e['toPlace'] ?? '',
            $e['toPincode'] ?? '',
            $e['fromPlace'] ?? '',
            $e['fromPincode'] ?? '',
            $e['vehicleNo'] ?? '',
            $e['distance'] ?? '',
            $e['transMode'] ?? 'Road',
            $e['transName'] ?? '',
            $e['transDocNo'] ?? '',
            $taxes['total'] ?? 0,
            $e['ewbDate'] ?? '',
            $e['validUpto'] ?? '',
            EWB_STATUS_LABELS[ewb_status($e)] ?? ewb_status($e)
        ];
    }
    csv_download($co['code'] . '_EWayBills.csv', [
        'EWB Ref ID', 'Invoice No.', 'E-Way Bill No.', 'Recipient / Consignee',
        'Recipient GSTIN', 'Destination City', 'Destination Pincode',
        'Dispatch From City', 'Dispatch From Pincode', 'Vehicle No.',
        'Distance (km)', 'Transport Mode', 'Transporter Name', 'Transporter Doc No.',
        'Invoice Value (₹)', 'Generated On', 'Valid Upto', 'Status'
    ], $rows);
}

$isAdmin = current_user_role() === 'admin';
layout_start('ewaybill');
?>
    <div class="page-head"><div><h3>E-Way Bill</h3><div class="desc"><?= h($co['name']) ?> &middot; GST E-Way Bill generation</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <?php if ($isAdmin): ?><a class="btn-soft" href="<?= h(url('ewaybillsettings')) ?>" style="text-decoration:none"><i class="fa-solid fa-gear me-1"></i>API Settings</a><?php endif; ?>
        <a class="btn btn-pp" href="<?= h(url('ewaybillform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Create E-Way Bill</a>
      </div>
    </div>
    <div class="card-pp mb-3" style="background:rgba(245, 158, 11, .12);border-color:rgba(245, 158, 11, .4)">
      <div class="d-flex gap-2"><i class="fa-solid fa-circle-info mt-1" style="color:var(--pp-amber)"></i>
      <div style="font-size:12.5px;color:#FBBF24">
      <?php if (ewb_api_ready()): ?>
        <b>Connected:</b> E-way bills are generated through the <b>Whitebooks GSP EWB API</b> (<?= h(ewb_config()['mode']) ?>). Numbers, validity, vehicle updates and cancellations are exchanged with the GST portal.
      <?php else: ?>
        <b>Demo Note:</b> E-Way Bill generation connects to <b>Whitebooks GSP EWB API</b> once the API credentials are saved under API Settings. Until then, numbers are issued locally so you can use the full workflow (create, generate, update vehicle, cancel, print).
      <?php endif; ?>
      </div></div>
    </div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>EWB Ref</th><th>Invoice</th><th>Recipient</th><th>EWB No.</th><th>Valid Upto</th><th>Vehicle No</th><th style="text-align:right">Invoice Value</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="ewbTbody"><tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading e-way bills&hellip;</div></td></tr></tbody>
      </table>
      <div id="ewbPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('ewbTbody');
  var pager = ppClientPaginate(document.getElementById('ewbPager'), function (pageItems, start) { render(pageItems, start); });
  var statusLabels = { pending: 'PENDING', generated: 'GENERATED', cancelled: 'CANCELLED', expired: 'EXPIRED' };
  var statusBadges = { pending: 'badge-amber', generated: 'badge-green', cancelled: 'badge-red', expired: 'badge-stone' };

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(iso) {
    if (!iso) return '-';
    var p = String(iso).substring(0, 10).split('-');
    if (p.length !== 3) return '-';
    var m = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return p[2] + ' ' + m[parseInt(p[1], 10) - 1] + ' ' + p[0];
  }
  function inr(n) { return '₹' + (Number(n) || 0).toLocaleString('en-IN'); }
  function fmtEwbNo(n) { return String(n || '').replace(/\D/g, '').replace(/(\d{4})(?=\d)/g, '$1 ').trim(); }

  function render(list, start) {
    if (!list.length) { tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No e-way bill records</div></td></tr>'; return; }
    tbody.innerHTML = '';
    list.forEach(function (e, i) {
      i += start;
      var st = e.effectiveStatus || 'pending';
      var val = (e.taxableValue > 0) ? (e.taxes ? e.taxes.total : 0) : 0;
      var detail = BASE + '/pages/ewaybilldetail.php?id=' + encodeURIComponent(e.id);
      var invUrl = BASE + '/pages/invoicedetail.php?id=' + encodeURIComponent(e.invoiceId || '') + '&detailBackView=ewaybill';
      var tr = document.createElement('tr');
      var actions = '<li><a class="dropdown-item" href="' + esc(detail) + '"><i class="fa-solid fa-eye"></i>View</a></li>';
      if (st === 'pending') actions += '<li><a class="dropdown-item" href="' + esc(BASE + '/pages/ewaybillform.php?id=' + encodeURIComponent(e.id)) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>';
      if (st === 'generated') actions += '<li><a class="dropdown-item" href="' + esc(BASE + '/pages/ewaybilldetail.php?id=' + encodeURIComponent(e.id) + '&action=vehicle') + '"><i class="fa-solid fa-truck"></i>Update Vehicle</a></li>';
      if (st === 'generated') actions += '<li><a class="dropdown-item" href="' + esc(BASE + '/pages/ewaybilldetail.php?id=' + encodeURIComponent(e.id) + '&action=cancel') + '"><i class="fa-solid fa-ban"></i>Cancel EWB</a></li>';
      if (st === 'generated' || st === 'expired') actions += '<li><a class="dropdown-item" href="' + esc(BASE + '/pages/ewaybilldetail.php?id=' + encodeURIComponent(e.id) + '&export=print') + '"><i class="fa-solid fa-print"></i>Print</a></li>';
      if (st === 'pending' || st === 'cancelled') actions += '<li><button type="button" class="dropdown-item text-danger ewb-del" data-id="' + esc(e.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>';
      actions = '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary><ul class="dropdown-menu dropdown-menu-end">' + actions + '</ul></details>';
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td class="mono" style="font-weight:600"><a href="' + esc(detail) + '" style="color:inherit;text-decoration:none">' + esc(e.id) + '</a></td>' +
        '<td class="mono"><a href="' + esc(invUrl) + '" style="color:inherit;text-decoration:none">' + esc(e.invoiceId || '') + '</a></td>' +
        '<td><strong>' + esc(e.toName || '-') + '</strong></td>' +
        '<td class="mono">' + (e.ewbNo ? esc(fmtEwbNo(e.ewbNo)) : '-') + '</td>' +
        '<td>' + (e.validUpto ? esc(fmtDate(e.validUpto)) : '-') + '</td>' +
        '<td class="mono">' + esc(e.vehicleNo || '-') + '</td>' +
        '<td class="mono" style="text-align:right;font-weight:700">' + esc(inr(val)) + '</td>' +
        '<td><span class="badge-pp ' + (statusBadges[st] || 'badge-stone') + '">' + statusLabels[st] + '</span></td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          (st === 'pending' ? '<button type="button" class="btn-soft ewb-gen" data-id="' + esc(e.id) + '" title="Generate the e-way bill number"><i class="fa-solid fa-road me-1"></i>Generate EWB</button> ' : '') +
          actions +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  function load() {
    fetch(BASE + '/api/ewaybill.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { if (data.ewayBills) pager.setData(data.ewayBills); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state">Could not load e-way bills.</div></td></tr>'; });
  }

  tbody.addEventListener('click', function (e) {
    var genBtn = e.target.closest('.ewb-gen');
    if (genBtn) {
      genBtn.disabled = true;
      fetch(BASE + '/api/ewaybill.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ action: 'generate', id: genBtn.dataset.id })
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else { alert(res.data.error || 'Could not generate the e-way bill.'); load(); } })
        .catch(function () { alert('Could not generate the e-way bill.'); load(); });
      return;
    }
    var delBtn = e.target.closest('.ewb-del');
    if (delBtn) {
      var msg = 'Are you sure you want to delete e-way bill "' + delBtn.dataset.id + '"? This cannot be undone.';
      var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete E-Way Bill?', label: 'Delete' }) : Promise.resolve(confirm(msg));
      confirmed.then(function (ok) {
        if (!ok) return;
        fetch(BASE + '/api/ewaybill.php?id=' + encodeURIComponent(delBtn.dataset.id), {
          method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete e-way bill.'); })
          .catch(function () { alert('Could not delete e-way bill.'); });
      });
    }
  });

  load();
})();
</script>
<?php layout_end();
