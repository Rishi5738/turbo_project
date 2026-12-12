<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();

$all = db_scoped('vendors');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $v) {
        $rows[] = [
            $v['id'] ?? '',
            $v['name'] ?? '',
            $v['phone'] ?? '',
            $v['material'] ?? '',
            $v['gstin'] ?? '',
            $v['openingBalance'] ?? 0,
            $v['address'] ?? '',
            $v['termsConditions'] ?? '',
            purchasing_po_count($v['id'])
        ];
    }
    csv_download($co['code'] . '_Vendors.csv', [
        'Vendor ID', 'Vendor Name', 'Phone', 'Material / Service Supplied',
        'GSTIN', 'Opening Balance (₹)', 'Address', 'Terms & Conditions', 'Total Orders'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $v) {
        $rows[] = [$i + 1, h(!empty($v['createdDate']) ? fmt_date($v['createdDate']) : '-'), h($v['name'] ?? '-'), h(($v['contactPerson'] ?? '') ?: '-'), h(($v['phone'] ?? '') ?: '-'), purchasing_po_count($v['id'])];
    }
    print_document('Vendor List', ['#', 'Date', 'Vendor Name', 'Contact Person', 'Phone', 'Orders'], $rows);
}

// look records up before any output so a missing id can redirect
$viewV = get('view') !== '' ? purchasing_require('vendors', get('view'), 'vendors', 'Vendor') : null;

layout_start('vendors');

// "View / Terms" (was a modal)
if ($viewV) {
    $v = $viewV;
    $supplyLines = array_values(array_filter(array_map(
        fn($l) => ($m = db_find('rawMaterials', $l['materialId'])) ? $l + ['material' => $m] : null,
        purchasing_vendor_material_lines($v['id'])
    )));
    $pos = db_where('purchaseOrders', 'vendorId', $v['id']);
    usort($pos, fn($a, $b) => strcmp($b['orderDate'] ?? '', $a['orderDate'] ?? '') ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
    ?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow(url('vendors')) ?>
        <div><h3>Vendor &mdash; <?= h($v['name'] ?? '') ?></h3><div class="desc"><?= h($co['name']) ?></div></div>
      </div>
      <div class="page-head-right">
        <?php $vendorDue = (float)($v['outstanding'] ?? 0); if ($vendorDue > 0.005): ?>
        <a class="btn-soft" href="<?= h(url('vendorpaymentform', ['vendorId' => $v['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-hand-holding-dollar me-1"></i>Record Payment</a>
        <?php endif; ?>
        <a class="btn btn-pp" href="<?= h(url('vendorform', ['id' => $v['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit Vendor</a>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-address-card"></i> Profile</h6>
      <div class="row g-3" style="font-size:12.8px">
        <div class="col-6"><b>Contact Person:</b> <?= h(($v['contactPerson'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Phone:</b> <?= h(($v['phone'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Alternate Phone:</b> <?= h(($v['altPhone'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Email:</b> <?= h(($v['email'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>GSTIN:</b> <?= h(($v['gstin'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>PAN:</b> <?= h(($v['pan'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Billing Address:</b> <?= h(($v['address'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Shipping Address:</b> <?= h(($v['shippingAddress'] ?? '') ?: (($v['address'] ?? '') ?: '-')) ?></div>
        <div class="col-6"><b>Billing City/State:</b> <?= h(($v['city'] ?? '') ?: '-') ?>, <?= h(($v['state'] ?? '') ?: '-') ?> <?= h($v['pincode'] ?? '') ?></div>
        <div class="col-6"><b>Shipping City/State:</b> <?= h(($v['shippingCity'] ?? '') ?: (($v['city'] ?? '') ?: '-')) ?>, <?= h(($v['shippingState'] ?? '') ?: (($v['state'] ?? '') ?: '-')) ?> <?= h(($v['shippingPincode'] ?? '') ?: ($v['pincode'] ?? '')) ?></div>
        <div class="col-6"><b>Opening Balance:</b> <?= h(inr((float)($v['openingBalance'] ?? 0))) ?></div>
        <div class="col-6"><b>Outstanding Balance:</b> <span style="<?= $vendorDue > 0.005 ? 'color:var(--pp-red);font-weight:700' : '' ?>"><?= h(inr($vendorDue)) ?></span></div>
        <div class="col-6"><b>Date Added:</b> <?= !empty($v['createdDate']) ? h(fmt_date($v['createdDate'])) : '-' ?></div>
        <?php if (!empty($v['termsConditions'])): ?><div class="col-6"><b>Terms &amp; Conditions:</b> <?= h($v['termsConditions']) ?></div><?php endif; ?>
      </div>
    </div>
    <div class="card-pp mb-3">
      <h6><i class="fa-solid fa-boxes-stacked"></i> Item / Material Supply List</h6>
      <?php if ($supplyLines): ?>
      <table class="pp-table"><thead><tr><th>Material</th><th>Unit</th><th style="text-align:right">Rate (₹)</th></tr></thead><tbody>
        <?php foreach ($supplyLines as $sl): ?>
        <tr><td><?= h($sl['material']['name'] ?? '') ?></td><td class="mono"><?= h($sl['material']['unit'] ?? '') ?: '-' ?></td><td class="mono" style="text-align:right"><?= $sl['rate'] > 0 ? h(inr($sl['rate'])) : '-' ?></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php else: ?><?= empty_state('No materials in this vendor\'s supply list yet') ?><?php endif; ?>
    </div>
    <div class="card-pp mb-0">
      <h6><i class="fa-solid fa-cart-shopping"></i> Purchase Orders (<?= count($pos) ?>)</h6>
      <?php
        $vendorPoMaterialUnits = [];
        foreach (db_scoped('rawMaterials') as $mForVendorPos) $vendorPoMaterialUnits[(string)$mForVendorPos['id']] = $mForVendorPos['unit'] ?? 'Kg';
      ?>
      <?php if ($pos): ?>
      <table class="pp-table"><thead><tr><th>PO No.</th><th>Item</th><th>Qty</th><th>Order Date</th><th>Expected</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($pos as $p): $st = $p['status'] ?? 'sent'; $poLines = purchasing_po_lines($p); ?>
        <tr><td class="mono"><a href="<?= h(url('purchaseorderdetail', ['id' => $p['id']])) ?>" style="color:inherit;text-decoration:none"><?= h($p['id']) ?></a></td>
          <td><?php foreach ($poLines as $pli => $pl): ?><div<?= $pli > 0 ? ' style="margin-top:2px"' : '' ?>><?= h((string)($pl['item'] ?? '')) ?></div><?php endforeach; ?></td>
          <td class="mono"><?php foreach ($poLines as $pli => $pl): ?><div<?= $pli > 0 ? ' style="margin-top:2px"' : '' ?>><?= h(purchasing_num($pl['qty'] ?? 0)) ?> <?= h($vendorPoMaterialUnits[(string)($pl['materialId'] ?? '')] ?? 'Kg') ?></div><?php endforeach; ?></td>
          <td><?= h(fmt_date($p['orderDate'] ?? '')) ?></td><td><?= !empty($p['expectedDate']) ? h(fmt_date($p['expectedDate'])) : '-' ?></td>
          <td><span class="badge-pp <?= h(purchasing_po_badge($st)) ?>"><?= h(upper($st)) ?></span></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php else: ?><?= empty_state('No purchase orders raised for this vendor yet') ?><?php endif; ?>
    </div>
    </div>
    <?php
    layout_end();
    exit;
}

?>
    <div class="page-head">
      <div><h3>Vendor Master</h3><div class="desc"><?= h($co['name']) ?> &middot; raw material / process vendors</div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
        <a class="btn btn-pp" href="<?= h(url('vendorform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Vendor</a>
      </div>
    </div>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="venSearch" class="list-search-box" placeholder="Search by vendor name, contact or phone…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Created Date From</label><input type="date" class="form-control form-control-sm" id="venDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Created Date To</label><input type="date" class="form-control form-control-sm" id="venDateTo"></div>
    </div></div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Date</th><th>Vendor Name</th><th>Contact Person</th><th>Phone</th><th>Orders</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="venTbody"><tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading vendors&hellip;</div></td></tr></tbody>
      </table>
      <div id="venPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('venTbody');
  var pager = ppClientPaginate(document.getElementById('venPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 20 });
  var allVendors = [];
  var searchInput = document.getElementById('venSearch');
  var dateFrom = document.getElementById('venDateFrom');
  var dateTo = document.getElementById('venDateTo');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(d) {
    if (!d) return '-';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '-';
    var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }

  function render(list, start) {
    if (!list.length) {
      var msg = allVendors.length ? 'No vendors match your search' : 'No vendors added yet';
      tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (v, i) {
      i += start;
      var viewUrl = BASE + '/pages/vendors.php?view=' + encodeURIComponent(v.id);
      var editUrl = BASE + '/pages/vendorform.php?id=' + encodeURIComponent(v.id);
      var poUrl = BASE + '/pages/purchaseorderform.php?poPreselectVendorId=' + encodeURIComponent(v.id);
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td>' + esc(fmtDate(v.createdDate)) + '</td>' +
        '<td>' + esc(v.name || '') + '</td>' +
        '<td>' + esc(v.contactPerson || '-') + '</td>' +
        '<td class="mono">' + esc(v.phone || '-') + '</td>' +
        '<td class="mono">' + (v.poCount != null ? v.poCount : 0) + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(viewUrl) + '"><i class="fa-solid fa-eye"></i>View / Terms</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(poUrl) + '"><i class="fa-solid fa-cart-plus"></i>New Purchase Order</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger ven-del" data-id="' + esc(v.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var from = dateFrom.value;
    var to = dateTo.value;
    var filtered = allVendors.filter(function (v) {
      var created = v.createdDate || '';
      if (from && (!created || created < from)) return false;
      if (to && (!created || created > to)) return false;
      if (q) {
        var hay = [v.name, v.contactPerson, v.phone].join(' ').toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/vendors.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allVendors = data.vendors || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">Could not load vendors.</div></td></tr>'; });
  }

  [searchInput, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.ven-del');
    if (!btn) return;
    var msg = 'Delete this vendor? This cannot be undone.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Vendor?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/vendors.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete vendor.'); })
        .catch(function () { alert('Could not delete vendor.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
