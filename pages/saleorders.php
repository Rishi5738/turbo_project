<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();

$all = db_scoped('saleOrders');

if (get('export') === 'csv') {
    // One row per line item (matching the order form's Line Items table). Order-level fields
    // (SO No., Customer, dates, totals, etc.) are shown only on that order's first line row and
    // left blank on the rest, so they're not repeated for every item of a multi-item order.
    $rows = [];
    foreach ($all as $s) {
        $cust = sales_customer($s['customerId'] ?? '');
        $gstPct = (float)($s['gstPct'] ?? 0);
        $taxable = sales_subtotal($s);
        $total = $taxable + ($taxable * $gstPct / 100);
        $orderFields = [
            $s['id'],
            $cust['name'] ?? '',
            $s['clientPO'] ?? '',
        ];
        $trailFields = [
            $taxable,
            $total,
            $s['advanceReceived'] ?? 0,
            fmt_date($s['orderDate'] ?? ''),
            fmt_date($s['dueDate'] ?? ''),
            $s['priority'] ?? 'medium',
            $s['paymentTerms'] ?? '',
            $s['deliveryTerms'] ?? '',
            $s['instructions'] ?? '',
            $s['status'] ?? ''
        ];
        $blankOrderFields = array_fill(0, count($orderFields), '');
        $blankTrailFields = array_fill(0, count($trailFields), '');
        $lines = sales_line_items($s);
        $first = true;
        foreach ($lines as $l) {
            $lead = $first ? $orderFields : $blankOrderFields;
            $trail = $first ? $trailFields : $blankTrailFields;
            $first = false;
            if (($l['type'] ?? 'company') === 'customer') {
                $qty = (float)($l['qty'] ?? 0);
                $rate = (float)($l['cost'] ?? 0);
                $rows[] = array_merge($lead, [
                    ($l['material'] ?? '') . ' (Customer-supplied material)',
                    '', '', '', $qty, $l['unit'] ?? '', $rate, 0, $qty * $rate
                ], $trail);
                continue;
            }
            $qty = (float)($l['qty'] ?? 0);
            $rate = (float)($l['rate'] ?? 0);
            $lineGst = (float)($l['gstPct'] ?? 0);
            $rows[] = array_merge($lead, [
                $l['item'] ?? '',
                $l['hsn'] ?? '',
                $l['revisionNo'] ?? '',
                $l['drawingNo'] ?? '',
                $qty,
                $l['unit'] ?? '',
                $rate,
                $lineGst,
                $qty * $rate
            ], $trail);
        }
        if (!$lines) {
            $rows[] = array_merge($orderFields, ['', '', '', '', 0, '', 0, 0, 0], $trailFields);
        }
    }
    csv_download($co['code'] . '_SaleOrders.csv', [
        'SO No.', 'Customer', 'Client PO No.', 'Item Description', 'HSN Code',
        'Revision No.', 'Drawing No.', 'Qty (Pcs)', 'Unit', 'Rate (₹)', 'GST %', 'Line Subtotal (₹)',
        'Order Subtotal (₹)', 'Order Total Amount (₹)', 'Advance Received (₹)', 'Order Date',
        'Delivery Due Date', 'Priority', 'Payment Terms', 'Delivery Terms',
        'Special Instructions', 'Status'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $s) {
        $cust = sales_customer($s['customerId'] ?? '');
        $rows[] = [h($i + 1), h(!empty($s['orderDate']) ? fmt_date($s['orderDate']) : '-'), h(!empty($s['dueDate']) ? fmt_date($s['dueDate']) : '-'), h($s['id']), h($cust['name'] ?? '-'), h(strtoupper(($s['status'] ?? '') ?: '-'))];
    }
    print_document('Sale Order List', ['#', 'Order Date', 'Due Date', 'SO No.', 'Customer', 'Status'], $rows, '', $co);
}

layout_start('saleorders');
?>
    <div class="page-head">
      <div><h3>Sale Orders</h3><div class="desc"><?= h($co['name']) ?> &middot; client purchase orders received</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('saleorderform')) ?>"><i class="fa-solid fa-plus me-1"></i>New Sale Order</a>
      </div>
    </div>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="soSearch" class="list-search-box" placeholder="Search by SO No., customer or item…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:180px"><label>Status</label>
        <select class="form-select form-select-sm" id="soStatusFilter">
          <option value="">All Status</option>
          <option value="in-progress">In Progress</option>
          <option value="completed">Completed</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Order Date From</label><input type="date" class="form-control form-control-sm" id="soDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Order Date To</label><input type="date" class="form-control form-control-sm" id="soDateTo"></div>
    </div></div>

    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Order Date</th><th>Due Date</th><th>SO No.</th><th>Customer</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="soTbody"><tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading sale orders&hellip;</div></td></tr></tbody>
      </table>
      <div id="soPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('soTbody');
  var pager = ppClientPaginate(document.getElementById('soPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 10 });
  var allOrders = [];
  var custNames = {};
  var msBySo = {};
  var searchInput = document.getElementById('soSearch');
  var statusFilter = document.getElementById('soStatusFilter');
  var dateFrom = document.getElementById('soDateFrom');
  var dateTo = document.getElementById('soDateTo');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(d) {
    if (!d) return '';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '';
    var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }
  function statusBadge(s) {
    var st = s.status || '';
    var cls = st === 'in-progress' ? 'badge-amber' : 'badge-green';
    return '<span class="badge-pp ' + cls + '">' + esc(st.toUpperCase()) + '</span>';
  }

  function render(list, start) {
    if (!list.length) {
      var msg = allOrders.length ? 'No sale orders match your search' : 'No sale orders yet';
      tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (s, i) {
      i += start;
      var view = BASE + '/pages/saleorderdetail.php?id=' + encodeURIComponent(s.id);
      var editUrl = BASE + '/pages/saleorderform.php?id=' + encodeURIComponent(s.id);
      var custName = custNames[s.customerId] || '-';
      var ms = msBySo[s.id] || null;
      var msUrl = ms
        ? BASE + '/pages/materialsupplyform.php?id=' + encodeURIComponent(ms.id) + '&detailBackView=saleorders'
        : BASE + '/pages/materialsupplyform.php?soId=' + encodeURIComponent(s.id) + '&detailBackView=saleorders';
      var tr = document.createElement('tr');
      tr.dataset.href = view;
      // Once a Material Supply entry is linked to this order, deleting the order would orphan it,
      // so the Delete action is hidden instead of offered (mirrors api/saleorders.php DELETE's own check).
      var deleteItem = ms ? '' :
          '<li><button type="button" class="dropdown-item text-danger so-del" data-id="' + esc(s.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>';
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td>' + esc(fmtDate(s.orderDate)) + '</td>' +
        '<td>' + esc(fmtDate(s.dueDate)) + '</td>' +
        '<td class="mono"><a href="' + esc(view) + '" style="color:inherit;text-decoration:none">' + esc(s.id) + '</a></td>' +
        '<td>' + esc(custName) + '</td>' +
        '<td>' + statusBadge(s) + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(view) + '"><i class="fa-solid fa-eye"></i>View</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(msUrl) + '"><i class="fa-solid fa-dolly"></i>' + (ms ? 'Edit Material Supply' : 'Material Supply') + '</a></li>' +
            deleteItem +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var status = statusFilter.value;
    var from = dateFrom.value;
    var to = dateTo.value;
    var filtered = allOrders.filter(function (s) {
      if (status && (s.status || '') !== status) return false;
      var od = s.orderDate || '';
      if (from && (!od || od < from)) return false;
      if (to && (!od || od > to)) return false;
      if (q) {
        var hay = [s.id, custNames[s.customerId] || '', s.item || ''].join(' ').toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    Promise.all([
      fetch(BASE + '/api/saleorders.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }),
      fetch(BASE + '/api/customers.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }),
      fetch(BASE + '/api/materialsupply.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); })
    ]).then(function (results) {
      allOrders = results[0].saleOrders || [];
      custNames = {};
      (results[1].customers || []).forEach(function (c) { custNames[c.id] = c.name || ''; });
      // One Material Supply entry per Sale Order (kept in sync by soId, see api/saleorders.php).
      msBySo = {};
      (results[2].materialSupplies || []).forEach(function (m) { if (m.soId && !msBySo[m.soId]) msBySo[m.soId] = m; });
      applyFilters();
    }).catch(function () { tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state">Could not load sale orders.</div></td></tr>'; });
  }

  [searchInput, statusFilter, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.so-del');
    if (!btn) return;
    var msg = 'Are you sure you want to delete Sale Order ' + btn.dataset.id + '? This action cannot be undone.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Sale Order ' + btn.dataset.id + '?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/saleorders.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete sale order.'); })
        .catch(function () { alert('Could not delete sale order.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
