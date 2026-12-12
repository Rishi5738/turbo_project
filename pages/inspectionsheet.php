<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();

layout_start('inspectionsheet');
?>
    <div class="page-head">
      <div><h3>Inspection Sheet</h3><div class="desc"><?= h($co['name']) ?> &middot; every saved inspection record, newest first</div></div>
    </div>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="inspSearch" class="list-search-box" placeholder="Search by Inspection No., GRN No., PO No., item or inspector…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Result</label>
        <select class="form-select form-select-sm" id="inspResultFilter">
          <option value="">All Results</option>
          <option value="Pass">Pass</option>
          <option value="Fail">Fail</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Inspection Date From</label><input type="date" class="form-control form-control-sm" id="inspDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Inspection Date To</label><input type="date" class="form-control form-control-sm" id="inspDateTo"></div>
    </div></div>

    <div class="card-pp card-flush">
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr>
          <th style="width:4%">S.No</th><th>Inspection No.</th><th>Material Name</th><th>PO/GRN No.</th>
          <th>Received Qty</th><th>Inspected Qty</th>
          <th>Stock Qty</th><th>Returned Qty</th><th>Return Reason</th><th>Date</th><th>Status</th>
          <th style="text-align:right">Actions</th>
        </tr></thead>
        <tbody id="inspTbody"><tr><td colspan="12"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      </div>
      <div id="inspPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('inspTbody');
  var pager = ppClientPaginate(document.getElementById('inspPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 15 });
  var allRows = [];
  var searchInput = document.getElementById('inspSearch');
  var resultFilter = document.getElementById('inspResultFilter');
  var dateFrom = document.getElementById('inspDateFrom');
  var dateTo = document.getElementById('inspDateTo');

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
      var msg = allRows.length ? 'No inspection records match your search' : 'No inspection records saved yet &mdash; use "Inspection" on a Goods Receipt to add one';
      tbody.innerHTML = '<tr><td colspan="12"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = list.map(function (r, idx) {
      var grnUrl = r.grnId ? (BASE + '/pages/' + (r.source === 'ms' ? 'msgrninspection.php?id=' : 'grninspection.php?id=') + encodeURIComponent(r.grnId)) : '';
      var status = r.result ? r.result.toUpperCase() : 'NOT RECORDED';
      var badgeCls = r.result === 'Pass' ? 'badge-green' : (r.result === 'Fail' ? 'badge-red' : 'badge-stone');
      return '<tr>' +
        '<td class="mono" style="color:var(--pp-stone-400)">' + (start + idx + 1) + '</td>' +
        '<td class="mono" style="font-weight:600">' + esc(r.id) + '</td>' +
        '<td>' + esc(r.itemName) + '</td>' +
        '<td class="mono">' + esc(r.leftId || '-') + ' / ' + esc(r.grnId || '-') + '</td>' +
        '<td class="mono">' + esc(pnum(r.receivedQty)) + ' ' + esc(r.unit) + '</td>' +
        '<td class="mono">' + (r.inspectedQty != null ? esc(pnum(r.inspectedQty)) + ' ' + esc(r.unit) : '-') + '</td>' +
        '<td class="mono">' + (r.hasStored ? esc(pnum(r.stockQty)) + ' ' + esc(r.unit) : '-') + '</td>' +
        '<td class="mono">' + (r.returnedQty > 0.0001 ? esc(pnum(r.returnedQty)) + ' ' + esc(r.unit) : '-') + '</td>' +
        '<td>' + esc(r.returnReason || '-') + '</td>' +
        '<td>' + esc(fmtDate(r.date)) + '</td>' +
        '<td><span class="badge-pp ' + badgeCls + '">' + esc(status) + '</span></td>' +
        '<td style="text-align:right">' + (grnUrl ? ('<a class="icon-btn" title="View GRN / Inspection" href="' + esc(grnUrl) + '"><i class="fa-solid fa-eye"></i></a>') : '-') + '</td>' +
        '</tr>';
    }).join('');
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var result = resultFilter.value;
    var from = dateFrom.value, to = dateTo.value;
    var filtered = allRows.filter(function (r) {
      if (result && (r.result || '') !== result) return false;
      var d = r.date || '';
      if (from && (!d || d < from)) return false;
      if (to && (!d || d > to)) return false;
      if (q && (r.q || '').indexOf(q) === -1) return false;
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/inspectionsheet.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allRows = data.inspections || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="12"><div class="empty-state">Could not load inspection records.</div></td></tr>'; });
  }

  [searchInput, resultFilter, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });

  load();
})();
</script>
<?php layout_end();
