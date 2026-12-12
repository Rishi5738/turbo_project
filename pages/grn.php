<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$source = in_array(get('source'), ['po', 'ms'], true) ? get('source') : 'po';
$tab = in_array(get('tab'), ['grn', 'movements'], true) ? get('tab') : 'grn';

if (is_post() && post('action') === 'store_inventory') {
    csrf_verify();
    try {
        // A Material Supply GRN row's id always starts with "MSGRN-" (see ms_receive_goods()) - a
        // Purchase Order GRN row's id never does, so the prefix alone tells the two apart safely.
        $isMs = str_starts_with((string)post('id'), 'MSGRN-');
        $storeUnit = '';
        if (!$isMs) {
            $storeGrn = db_find('grn', post('id'));
            $storeMat = $storeGrn ? db_find('rawMaterials', (string)($storeGrn['materialId'] ?? '')) : null;
            $storeUnit = $storeMat['unit'] ?? 'Kg';
        }
        $res = $isMs ? ms_grn_apply_received(post('id')) : purchasing_grn_apply_received(post('id'));
        flash_success('Stored to Inventory: ' . purchasing_num($res['qty']) . ($isMs ? '' : ' ' . $storeUnit) . ' added to stock.');
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
    }
    redirect(url('grn', ['tab' => $tab, 'source' => $source]));
}
if (is_post() && post('action') === 'delete_grn') {
    csrf_verify();
    // Still used by pages/grnbatchdetail.php and pages/msgrnbatchdetail.php, which post here directly -
    // this list's own Delete action now goes through DELETE api/grn.php (same underlying helpers)
    // instead, via AJAX, but those two detail pages' full-page POST still lands here.
    // Same "MSGRN-" prefix test the other handlers above use to tell a Material Supply GRN apart from
    // a Purchase Order one.
    $isMsDelete = str_starts_with((string)post('id'), 'MSGRN-');
    try {
        if ($isMsDelete) ms_grn_delete(post('id'));
        else purchasing_grn_delete(post('id'));
        flash_success('GRN record deleted.');
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
    }
    // The Purchase Order detail page's own GRN history table (pages/purchaseorderdetail.php) posts here
    // with returnTo=po&poId=... so Delete takes the user back to that same PO instead of this list.
    if (post('returnTo') === 'po' && post('poId') !== '') {
        redirect(url('purchaseorderdetail', ['id' => post('poId')]));
    }
    redirect(url('grn', ['tab' => 'grn', 'source' => $isMsDelete ? 'ms' : 'po']));
}
if (is_post() && post('action') === 'edit_grn') {
    csrf_verify();
    try {
        $isMs = str_starts_with((string)post('id'), 'MSGRN-');
        if ($isMs) ms_grn_edit(post('id'), trim((string)post('date')), (string)post('qty'), (string)post('invoiceNo'), (string)post('remarks'));
        else purchasing_grn_edit(post('id'), trim((string)post('date')), (string)post('qty'), (string)post('invoiceNo'), (string)post('remarks'));
        flash_success('GRN updated.');
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
    }
    // "Inspection Edit" (pages/grninspection.php or pages/msgrninspection.php) posts here with
    // returnTo=inspection so Save takes the user back to that same GRN's Inspection page instead of this
    // list - the id is re-read from post(), never trusted from a free-text redirect URL. Same "MSGRN-"
    // prefix test the other handlers above use to tell which of the two Inspection pages it came from.
    if (post('returnTo') === 'inspection' && post('id') !== '') {
        $isMsReturn = str_starts_with((string)post('id'), 'MSGRN-');
        redirect(url($isMsReturn ? 'msgrninspection' : 'grninspection', ['id' => post('id')]));
    }
    redirect(url('grn', ['tab' => $tab, 'source' => $source]));
}

layout_start('grn');
?>
    <div class="page-head">
      <div><h3>GRN &mdash; Goods Receipt Notes</h3><div class="desc"><?= h($co['name']) ?> &middot; inward receipts against purchase orders, and stock IN/OUT movements</div></div>
    </div>
    <?= tabs_html(['po' => 'Purchase Orders - GRN', 'ms' => 'Material Supply - GRN'], 'source', $source) ?>
    <?= tabs_html(['grn' => 'Goods Receipts', 'movements' => 'Stock Movements (IN/OUT)'], 'tab', $tab) ?>

<?php if ($tab === 'grn'): ?>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="grnSearch" class="list-search-box" placeholder="<?= $source === 'po' ? 'Search by GRN No., PO No., vendor or item…' : 'Search by GRN No., MS No., SO No., customer or item…' ?>" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Status</label>
        <select class="form-select form-select-sm" id="grnStatusFilter">
          <option value="">All Status</option>
          <option value="pending_stock">Pending Stock</option>
          <option value="stocked">Stocked</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Received Date From</label><input type="date" class="form-control form-control-sm" id="grnDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Received Date To</label><input type="date" class="form-control form-control-sm" id="grnDateTo"></div>
    </div></div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <?php if ($source === 'po'): ?>
        <thead><tr>
          <th style="width:4%">S.No</th><th>GRN No.</th><th>PO No.</th><th>Vendor</th><th>Received Date</th><th>Item</th>
          <th style="text-align:right">Received Qty</th><th style="text-align:right">Returned Qty</th><th>Status</th><th style="text-align:right">Actions</th>
        </tr></thead>
        <?php else: ?>
        <thead><tr>
          <th style="width:4%">S.No</th><th>GRN No.</th><th>MS No.</th><th>SO No.</th><th>Customer</th><th>Received Date</th><th>Item</th>
          <th style="text-align:right">Received Qty</th><th style="text-align:right">Returned Qty</th><th>Status</th><th style="text-align:right">Actions</th>
        </tr></thead>
        <?php endif; ?>
        <tbody id="grnTbody"><tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      <div id="grnPager"></div>
    </div>
<?php else: ?>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="grnSearch" class="list-search-box" placeholder="<?= $source === 'po' ? 'Search by GRN No., PO No., vendor or item…' : 'Search by GRN No., MS No., SO No., customer or item…' ?>" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:180px"><label>Type</label>
        <select class="form-select form-select-sm" id="grnTypeFilter">
          <option value="">All Types</option>
          <option value="in"><?= $source === 'po' ? 'IN (Received)' : 'IN (Stocked)' ?></option>
          <option value="out">OUT (Used in Production)</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Movement Date From</label><input type="date" class="form-control form-control-sm" id="grnDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Movement Date To</label><input type="date" class="form-control form-control-sm" id="grnDateTo"></div>
    </div></div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <?php if ($source === 'po'): ?>
        <thead><tr>
          <th style="width:4%">S.No</th><th>Date</th><th>Item</th><th style="text-align:right">Quantity</th><th>Type</th><th>Vendor / Job Card</th><th>GRN No.</th><th>PO No.</th>
        </tr></thead>
        <?php else: ?>
        <thead><tr>
          <th style="width:4%">S.No</th><th>Date</th><th>Item</th><th style="text-align:right">Quantity</th><th>Type</th><th>Customer / Job Card</th><th>MS No.</th><th>SO No.</th>
        </tr></thead>
        <?php endif; ?>
        <tbody id="grnTbody"><tr><td colspan="8"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      <div id="grnPager"></div>
    </div>
<?php endif; ?>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tab = <?= json_encode($tab) ?>;
  var source = <?= json_encode($source) ?>;
  var tbody = document.getElementById('grnTbody');
  var pager = ppClientPaginate(document.getElementById('grnPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 15 });
  var allRows = [];
  var searchInput = document.getElementById('grnSearch');
  var dateFrom = document.getElementById('grnDateFrom');
  var dateTo = document.getElementById('grnDateTo');
  var statusFilter = document.getElementById('grnStatusFilter');
  var typeFilter = document.getElementById('grnTypeFilter');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function pnum(n) { n = Math.round((Number(n) || 0) * 1000) / 1000; return String(n); }
  function fmtDate(d) {
    if (!d) return '-';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '-';
    var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }

  function buildGrnRow(b, idx, start) {
    var isPo = source === 'po';
    var entityUrl = isPo ? (BASE + '/pages/purchaseorderdetail.php?id=' + encodeURIComponent(b.poId)) : (BASE + '/pages/materialsupplydetail.php?id=' + encodeURIComponent(b.materialSupplyId));
    var batchUrl = BASE + '/pages/' + (isPo ? 'grnbatchdetail.php?key=' : 'msgrnbatchdetail.php?key=') + encodeURIComponent(b.batchKey);
    var totalQtyStr = '+' + pnum(b.totalQty) + (b.unit ? ' ' + esc(b.unit) : '');
    var returnedStr = b.totalReturned > 0 ? ('-' + pnum(b.totalReturned) + (b.unit ? ' ' + esc(b.unit) : '')) : '-';
    var idCell = b.multi
      ? '<a href="' + esc(batchUrl) + '" style="color:inherit" onclick="event.stopPropagation()">' + esc(isPo ? b.poId : b.materialSupplyId) + ' <span class="badge-pp badge-blue">' + b.itemCount + ' items</span></a>'
      : esc(b.id);
    var itemCell = b.multi ? (b.itemCount + ' items') : esc(b.itemName);
    var actions;
    if (b.multi) {
      actions = '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary><ul class="dropdown-menu dropdown-menu-end">' +
        '<li><a class="dropdown-item" href="' + esc(batchUrl) + '"><i class="fa-solid fa-list"></i>View Items</a></li>' +
        '<li><a class="dropdown-item" href="' + esc(entityUrl) + '"><i class="fa-solid fa-eye"></i>View ' + (isPo ? 'Purchase Order' : 'Material Supply') + '</a></li>' +
        '</ul></details>';
    } else {
      var inspUrl = BASE + '/pages/' + (isPo ? 'grninspection.php?id=' : 'msgrninspection.php?id=') + encodeURIComponent(b.id);
      var editUrl = inspUrl + '&edit=1';
      var items = '<li><a class="dropdown-item" href="' + esc(entityUrl) + '"><i class="fa-solid fa-eye"></i>View ' + (isPo ? 'Purchase Order' : 'Material Supply') + '</a></li>';
      if (!b.allCompleted) items += '<li><a class="dropdown-item" href="' + esc(inspUrl) + '"><i class="fa-solid fa-clipboard-check"></i>Inspection</a></li>';
      items += '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>';
      items += '<li><button type="button" class="dropdown-item text-danger grn-delete" data-id="' + esc(b.id) + '" data-has-returns="' + (b.hasReturns ? '1' : '0') + '" data-entity="' + esc(isPo ? b.poId : b.materialSupplyId) + '"><i class="fa-solid fa-trash"></i>Delete</button></li>';
      actions = '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary><ul class="dropdown-menu dropdown-menu-end">' + items + '</ul></details>';
    }
    var tr = '<tr' + (b.multi ? ' style="cursor:pointer" onclick="window.location=\'' + esc(batchUrl) + '\'"' : '') + '>' +
      '<td class="mono" style="color:var(--pp-stone-400)">' + (start + idx + 1) + '</td>' +
      '<td class="mono" style="font-weight:600">' + idCell + '</td>' +
      '<td class="mono"><a href="' + esc(entityUrl) + '" style="color:inherit;text-decoration:none" onclick="event.stopPropagation()">' + esc(isPo ? b.poId : b.materialSupplyId) + '</a></td>';
    if (isPo) {
      tr += '<td>' + esc(b.vendorName) + '</td>';
    } else {
      tr += '<td class="mono">' + esc(b.soId || '-') + '</td><td>' + esc(b.customerName) + '</td>';
    }
    tr += '<td>' + esc(fmtDate(b.date)) + '</td>' +
      '<td>' + itemCell + '</td>' +
      '<td class="mono" style="text-align:right"><span class="text-success" style="font-weight:700">' + esc(totalQtyStr) + '</span></td>' +
      '<td class="mono" style="text-align:right">' + esc(returnedStr) + '</td>' +
      '<td><span class="badge-pp ' + (b.allCompleted ? 'badge-green' : 'badge-amber') + '">' + (b.allCompleted ? 'COMPLETED' : 'PENDING') + '</span></td>' +
      '<td style="white-space:nowrap;text-align:right" onclick="event.stopPropagation()">' + actions + '</td>' +
      '</tr>';
    return tr;
  }

  function buildMoveRow(mv, idx, start) {
    var isIn = mv.type === 'in';
    var isPo = source === 'po';
    var qtyCell = (isIn ? '+' : '-') + pnum(mv.qty) + ' ' + esc(mv.unit);
    var partyCell;
    if (mv.jobCardId) {
      partyCell = '<a href="' + esc(BASE + '/pages/jobcarddetail.php?id=' + encodeURIComponent(mv.jobCardId)) + '" style="color:inherit;text-decoration:none"><span class="badge-pp badge-orange">Used in ' + esc(mv.jobCardId) + '</span></a>';
    } else {
      partyCell = esc(isPo ? (mv.vendorName || '-') : (mv.customerName || '-'));
    }
    var tr = '<tr>' +
      '<td class="mono" style="color:var(--pp-stone-400)">' + (start + idx + 1) + '</td>' +
      '<td>' + esc(fmtDate(mv.date)) + '</td>' +
      '<td>' + esc(mv.item) + '</td>' +
      '<td class="mono ' + (isIn ? 'text-success' : 'text-danger') + '" style="text-align:right;font-weight:700">' + esc(qtyCell) + '</td>' +
      '<td><span class="badge-pp ' + (isIn ? 'badge-green' : 'badge-red') + '">' + (isIn ? 'IN' : 'OUT') + '</span></td>' +
      '<td>' + partyCell + '</td>';
    if (isPo) {
      tr += '<td class="mono">' + esc(mv.grnId || '-') + '</td>' +
        '<td class="mono">' + (mv.poId ? ('<a href="' + esc(BASE + '/pages/purchaseorderdetail.php?id=' + encodeURIComponent(mv.poId)) + '" style="color:inherit;text-decoration:none">' + esc(mv.poId) + '</a>') : '-') + '</td>';
    } else {
      tr += '<td class="mono">' + (mv.materialSupplyId ? ('<a href="' + esc(BASE + '/pages/materialsupplydetail.php?id=' + encodeURIComponent(mv.materialSupplyId)) + '" style="color:inherit;text-decoration:none">' + esc(mv.materialSupplyId) + '</a>') : '-') + '</td>' +
        '<td class="mono">' + esc(mv.soId || '-') + '</td>';
    }
    tr += '</tr>';
    return tr;
  }

  function render(list, start) {
    var colspan = tab === 'grn' ? 10 : 8;
    if (!list.length) {
      var msg = allRows.length ? 'No records match your search' : (tab === 'grn' ? 'No goods receipts recorded yet' : 'No stock movements recorded yet');
      tbody.innerHTML = '<tr><td colspan="' + colspan + '"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = list.map(function (item, idx) { return tab === 'grn' ? buildGrnRow(item, idx, start) : buildMoveRow(item, idx, start); }).join('');
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var from = dateFrom.value, to = dateTo.value;
    var filtered = allRows.filter(function (r) {
      if (tab === 'grn' && statusFilter.value && (r.status || 'pending_stock') !== statusFilter.value) return false;
      if (tab === 'movements' && typeFilter.value && r.type !== typeFilter.value) return false;
      var d = r.date || '';
      if (from && (!d || d < from)) return false;
      if (to && (!d || d > to)) return false;
      if (q && (r.q || '').indexOf(q) === -1) return false;
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/grn.php?source=' + encodeURIComponent(source) + '&tab=' + encodeURIComponent(tab), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allRows = (tab === 'grn' ? data.batches : data.moves) || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state">Could not load records.</div></td></tr>'; });
  }

  [searchInput, dateFrom, dateTo].forEach(function (el) { el.addEventListener('input', applyFilters); el.addEventListener('change', applyFilters); });
  if (statusFilter) { statusFilter.addEventListener('change', applyFilters); }
  if (typeFilter) { typeFilter.addEventListener('change', applyFilters); }

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.grn-delete');
    if (!btn) return;
    var id = btn.dataset.id;
    var hasReturns = btn.dataset.hasReturns === '1';
    var entity = btn.dataset.entity;
    var isPo = source === 'po';
    var msg = 'Are you sure you want to delete GRN ' + id + '? This removes only this receipt' + (isPo ? (' - it reverses any stock it already added, but leaves purchase order ' + entity + ' and every other GRN untouched.') : (' - it leaves material supply entry ' + entity + ' and every other GRN untouched.'));
    if (isPo && hasReturns) msg += ' Any Return / Debit Note raised against it will also be deleted and reversed (receipt qty / stock restored, debit note removed).';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: (isPo && hasReturns) ? 'Delete GRN Record and its linked Return?' : 'Delete GRN Record?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/grn.php?id=' + encodeURIComponent(id), { method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete GRN record.'); })
        .catch(function () { alert('Could not delete GRN record.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
