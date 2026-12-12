<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/accounts.php';
require_login();

$co = current_company();
$source = in_array(get('source'), ['po', 'ms'], true) ? get('source') : 'po';

$all = db_scoped('returns');
$materialUnitsForReturns = [];
foreach (db_scoped('rawMaterials') as $mForReturns) $materialUnitsForReturns[(string)$mForReturns['id']] = $mForReturns['unit'] ?? 'Kg';

// Customer-supplied material handed back during job-work (ms_grn_deduct() - a plain log, no debit
// note, since nothing is owed to a customer the way it is to a vendor). Raised from the "Inspection"
// action on a Material Supply GRN (pages/msgrninspection.php), not from this page.
$msReturnsAll = db_scoped('msReturns');
$msCustomerNames = [];
foreach (db_scoped('materialSupplies') as $msRec) {
    $name = '-';
    if (!empty($msRec['soId'])) {
        $msSo = db_find('saleOrders', $msRec['soId']);
        if ($msSo) { $msCust = purchasing_customer($msSo['customerId'] ?? ''); if ($msCust) $name = $msCust['name'] ?? '-'; }
    }
    $msCustomerNames[$msRec['id']] = $name;
}

if ($source === 'po' && get('export') === 'csv') {
    $rows = [];
    foreach ($all as $r) {
        $vn = purchasing_vendor_name($r['vendorId'] ?? '');
        $rows[] = [
            $r['id'],
            fmt_date($r['date'] ?? ''),
            $r['poId'] ?? '',
            $vn === '-' ? '' : $vn,
            $r['item'] ?? '',
            $r['qty'] ?? 0,
            $materialUnitsForReturns[$r['materialId'] ?? ''] ?? 'Kg',
            $r['reason'] ?? '',
            $r['action'] ?? '',
            $r['returnDCNo'] ?? '',
            $r['debitNoteId'] ?? '',
            $r['debitAmount'] ?? 0,
            $r['status'] ?? ''
        ];
    }
    csv_download($co['code'] . '_Returns.csv', [
        'Return No.', 'Return Date', 'PO Ref', 'Vendor', 'Item Description',
        'Qty Returned', 'Unit', 'Reason for Return', 'Action Taken', 'Return DC No.',
        'Debit Note No.', 'Debit Amount (₹)', 'Status'
    ], $rows);
}
if ($source === 'po' && get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $r) {
        $rows[] = [$i + 1, h($r['id']), h($r['poId'] ?? '-'), h(purchasing_vendor_name($r['vendorId'] ?? '')), h($r['item'] ?? '-'),
            h($r['qty'] ?? 0) . ' ' . h($materialUnitsForReturns[$r['materialId'] ?? ''] ?? 'Kg'), h(($r['reason'] ?? '') ?: '-'), h(($r['returnDCNo'] ?? '') ?: '-'), h(($r['debitNoteId'] ?? '') ?: '-'), h(inr($r['debitAmount'] ?? 0))];
    }
    print_document('Returns List', ['#', 'Return No.', 'PO Ref', 'Vendor', 'Item', 'Qty Returned', 'Reason', 'Return DC', 'Debit Note', 'Amount'], $rows);
}
if ($source === 'ms' && get('export') === 'csv') {
    $rows = [];
    foreach ($msReturnsAll as $r) {
        $rows[] = [
            $r['id'], fmt_date($r['date'] ?? ''), $r['materialSupplyId'] ?? '', $r['soId'] ?? '',
            $msCustomerNames[$r['materialSupplyId'] ?? ''] ?? '', $r['item'] ?? '', $r['qty'] ?? 0, $r['unit'] ?? 'Kg', $r['reason'] ?? '',
        ];
    }
    csv_download($co['code'] . '_MaterialSupplyReturns.csv', [
        'Return No.', 'Return Date', 'MS No.', 'SO No.', 'Customer', 'Item Description', 'Qty Returned', 'Unit', 'Reason for Return',
    ], $rows);
}
if ($source === 'ms' && get('export') === 'print') {
    $rows = [];
    foreach ($msReturnsAll as $i => $r) {
        $rows[] = [$i + 1, h($r['id']), h($r['materialSupplyId'] ?? '-'), h(($r['soId'] ?? '') ?: '-'), h($msCustomerNames[$r['materialSupplyId'] ?? ''] ?? '-'),
            h($r['item'] ?? '-'), h(purchasing_num($r['qty'] ?? 0)) . ' ' . h($r['unit'] ?? 'Kg'), h(($r['reason'] ?? '') ?: '-'), h(!empty($r['date']) ? fmt_date($r['date']) : '-')];
    }
    print_document('Material Supply Returns List', ['#', 'Return No.', 'MS No.', 'SO No.', 'Customer', 'Item', 'Qty Returned', 'Reason', 'Date'], $rows);
}

layout_start('returns');
?>
    <div class="page-head">
      <div><h3>Returns</h3><div class="desc"><?= h($co['name']) ?> &middot; <?= $source === 'po' ? 'raw material returned to vendor due to Dia/Weight variation' : 'customer-supplied material handed back during job-work' ?></div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
      </div>
    </div>
    <?= tabs_html(['po' => 'Purchase Orders - Return', 'ms' => 'Material Supply - Return'], 'source', $source) ?>

<?php if ($source === 'po'): ?>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="rtnSearch" class="list-search-box" placeholder="Search by return no., PO, vendor or item…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Return Date From</label><input type="date" class="form-control form-control-sm" id="rtnFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Return Date To</label><input type="date" class="form-control form-control-sm" id="rtnTo"></div>
    </div></div>

    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-rotate-left"></i> Material Returns</h6>
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Date</th><th>Return No.</th><th>PO Ref</th><th>Return DC</th><th>Vendor</th><th>Item</th><th>Qty Returned</th><th>Debit Note</th><th style="text-align:right">Amount</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="rtnTbody"><tr><td colspan="11"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      </div>
      <div id="rtnPager"></div>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var tbody = document.getElementById('rtnTbody');
      var pager = ppClientPaginate(document.getElementById('rtnPager'), function (items, start) { render(items, start); }, { perPage: 10 });
      var allRows = [];
      var searchInput = document.getElementById('rtnSearch');
      var fromInput = document.getElementById('rtnFrom');
      var toInput = document.getElementById('rtnTo');

      function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
      function fmtDate(d) {
        if (!d) return '-';
        var t = new Date(d);
        if (isNaN(t.getTime())) return '-';
        var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
      }
      function inr(n) { n = Number(n) || 0; return '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 2 }); }

      function render(list, start) {
        if (!list.length) {
          var msg = allRows.length ? 'No returns match your search' : 'No returns raised';
          tbody.innerHTML = '<tr><td colspan="11"><div class="empty-state">' + msg + '</div></td></tr>';
          return;
        }
        tbody.innerHTML = list.map(function (r, idx) {
          var detail = BASE + '/pages/returndetail.php?id=' + encodeURIComponent(r.id) + '&detailBackView=returns';
          return '<tr data-href="' + esc(detail) + '">' +
            '<td class="mono" style="color:var(--pp-stone-400)">' + (start + idx + 1) + '</td>' +
            '<td>' + esc(fmtDate(r.date)) + '</td>' +
            '<td class="mono"><a href="' + esc(detail) + '" style="color:inherit;text-decoration:none">' + esc(r.id) + '</a></td>' +
            '<td class="mono">' + esc(r.poId || '') + '</td>' +
            '<td class="mono">' + esc(r.returnDCNo || '') + '</td>' +
            '<td>' + esc(r.vendorName || '-') + '</td>' +
            '<td>' + esc(r.item || '') + '</td>' +
            '<td class="mono">' + esc(r.qty || 0) + ' ' + esc(r.unit || 'Kg') + '</td>' +
            '<td class="mono">' + esc(r.debitNoteId || '') + '</td>' +
            '<td class="mono" style="text-align:right">' + inr(r.debitAmount || 0) + '</td>' +
            '<td style="white-space:nowrap;text-align:right"><a class="icon-btn" title="View" href="' + esc(detail) + '"><i class="fa-solid fa-eye"></i></a></td>' +
            '</tr>';
        }).join('');
      }

      function applyFilters() {
        var q = (searchInput.value || '').trim().toLowerCase();
        var from = fromInput.value, to = toInput.value;
        var filtered = allRows.filter(function (r) {
          var rd = r.date || '';
          if (from && (!rd || rd < from)) return false;
          if (to && (!rd || rd > to)) return false;
          if (!q) return true;
          var hay = ((r.id || '') + ' ' + (r.poId || '') + ' ' + (r.vendorName || '') + ' ' + (r.item || '')).toLowerCase();
          return hay.indexOf(q) !== -1;
        });
        pager.setData(filtered);
      }

      function load() {
        fetch(BASE + '/api/returns.php', { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) { allRows = data.returns || []; applyFilters(); })
          .catch(function () { tbody.innerHTML = '<tr><td colspan="11"><div class="empty-state">Could not load returns.</div></td></tr>'; });
      }

      [searchInput, fromInput, toInput].forEach(function (el) {
        el.addEventListener('input', applyFilters);
        el.addEventListener('change', applyFilters);
      });

      load();
    })();
    </script>
<?php else: ?>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="msRtnSearch" class="list-search-box" placeholder="Search by return no., MS No., SO No., customer or item…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Return Date From</label><input type="date" class="form-control form-control-sm" id="msRtnFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Return Date To</label><input type="date" class="form-control form-control-sm" id="msRtnTo"></div>
    </div></div>

    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-rotate-left"></i> Material Returns</h6>
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Return No.</th><th>MS No.</th><th>SO No.</th><th>Customer</th><th>Item</th><th>Qty Returned</th><th>Reason</th><th>Date</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="msRtnTbody"><tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      </div>
      <div id="msRtnPager"></div>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var tbody = document.getElementById('msRtnTbody');
      var pager = ppClientPaginate(document.getElementById('msRtnPager'), function (items, start) { render(items, start); }, { perPage: 10 });
      var allRows = [];
      var searchInput = document.getElementById('msRtnSearch');
      var fromInput = document.getElementById('msRtnFrom');
      var toInput = document.getElementById('msRtnTo');

      function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
      function pnum(n) { n = Math.round((Number(n) || 0) * 1000) / 1000; return String(n); }
      function fmtDate(d) {
        if (!d) return '-';
        var t = new Date(d);
        if (isNaN(t.getTime())) return '-';
        var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
      }

      function render(list, start) {
        if (!list.length) {
          var msg = allRows.length ? 'No returns match your search' : 'No Material Supply returns raised yet &mdash; use "Raise Return" on a Material Supply entry';
          tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state">' + msg + '</div></td></tr>';
          return;
        }
        tbody.innerHTML = list.map(function (r, idx) {
          var msUrl = BASE + '/pages/materialsupplydetail.php?id=' + encodeURIComponent(r.materialSupplyId || '');
          return '<tr data-href="' + esc(msUrl) + '">' +
            '<td class="mono" style="color:var(--pp-stone-400)">' + (start + idx + 1) + '</td>' +
            '<td class="mono">' + esc(r.id || '') + '</td>' +
            '<td class="mono">' + (r.materialSupplyId ? ('<a href="' + esc(msUrl) + '" style="color:inherit;text-decoration:none">' + esc(r.materialSupplyId) + '</a>') : '-') + '</td>' +
            '<td class="mono">' + esc(r.soId || '-') + '</td>' +
            '<td>' + esc(r.customerName || '-') + '</td>' +
            '<td>' + esc(r.item || '') + '</td>' +
            '<td class="mono">' + pnum(r.qty) + ' ' + esc(r.unit || 'Kg') + '</td>' +
            '<td style="max-width:200px">' + esc(r.reason || '-') + '</td>' +
            '<td>' + esc(fmtDate(r.date)) + '</td>' +
            '<td style="text-align:right"><a class="icon-btn" title="View Material Supply" href="' + esc(msUrl) + '"><i class="fa-solid fa-eye"></i></a></td>' +
            '</tr>';
        }).join('');
      }

      function applyFilters() {
        var q = (searchInput.value || '').trim().toLowerCase();
        var from = fromInput.value, to = toInput.value;
        var filtered = allRows.filter(function (r) {
          var rd = r.date || '';
          if (from && (!rd || rd < from)) return false;
          if (to && (!rd || rd > to)) return false;
          if (!q) return true;
          var hay = ((r.id || '') + ' ' + (r.materialSupplyId || '') + ' ' + (r.soId || '') + ' ' + (r.customerName || '') + ' ' + (r.item || '')).toLowerCase();
          return hay.indexOf(q) !== -1;
        });
        pager.setData(filtered);
      }

      function load() {
        fetch(BASE + '/api/returns.php?source=ms', { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) { allRows = data.msReturns || []; applyFilters(); })
          .catch(function () { tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state">Could not load returns.</div></td></tr>'; });
      }

      [searchInput, fromInput, toInput].forEach(function (el) {
        el.addEventListener('input', applyFilters);
        el.addEventListener('change', applyFilters);
      });

      load();
    })();
    </script>
<?php endif; ?>
<?php layout_end();
