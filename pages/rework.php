<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();

$co = current_company();
$all = array_map(fn($r) => production_hydrate_record_identity($r, true, 'reworkEntries'), production_sorted_by_date(db_scoped('reworkEntries')));

if (get('export') === 'csv') {
    $rows = array_map(fn($r) => [fmt_date($r['date'] ?? ''), $r['jobCardId'] ?? '', $r['customerName'] ?? '', $r['productName'] ?? '', $r['drawingNumber'] ?? '', $r['partName'] ?? '',
        $r['stage'] ?? '', $r['qty'] ?? 0, $r['reason'] ?? '', $r['action'] ?? '', $r['reworkedBy'] ?? '',
        !empty($r['addedToProduction']) ? (($r['recoveredQty'] ?? 0) . ' pcs added' . (!empty($r['scrappedQty']) ? ', ' . $r['scrappedQty'] . ' scrapped' : '')) : ($r['status'] ?? 'in-progress')], $all);
    csv_download($co['code'] . '_Rework.csv', ['Date', 'Job Card / Batch', 'Customer', 'Product', 'Drawing No', 'Part Name', 'Stage', 'Qty Sent', 'Reason', 'Action Taken', 'Reworked By', 'Production Status'], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $r) {
        $prodStatus = !empty($r['addedToProduction'])
            ? (($r['recoveredQty'] ?? 0) . ' pcs added' . (!empty($r['scrappedQty']) ? ', ' . $r['scrappedQty'] . ' scrapped' : ''))
            : strtoupper($r['status'] ?? 'in-progress');
        $rows[] = [$i + 1, h(fmt_date($r['date'] ?? '')), h($r['jobCardId'] ?? '-'), h(($r['customerName'] ?? '') ?: '-'), h($r['productName'] ?? '-'),
            h(($r['drawingNumber'] ?? '') ?: '-'), h($r['partName'] ?? '-'), h($r['stage'] ?? '-'), h($r['qty'] ?? 0), h(($r['reason'] ?? '') ?: '-'),
            h(($r['action'] ?? '') ?: '-'), h(($r['reworkedBy'] ?? '') ?: '-'), h($prodStatus)];
    }
    print_document('Rework History', ['#', 'Date', 'Job Card', 'Customer', 'Product', 'Drawing No', 'Part Name', 'Stage', 'Qty Sent', 'Reason', 'Action Taken', 'Reworked By', 'Production Status'], $rows);
}

layout_start('rework');
?>
    <div class="page-head"><div><h3>Rework History</h3><div class="desc"><?= h($co['name']) ?> &middot; rejected pieces sent back for correction</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="rwSearch" class="list-search-box" placeholder="Search by job card, customer, product or part…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:180px"><label>Status</label>
        <select class="form-select form-select-sm" id="rwStatusFilter">
          <option value="">All Status</option>
          <option value="in-progress">In Progress</option>
          <option value="added">Added to Production</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Rework Date From</label><input type="date" class="form-control form-control-sm" id="rwDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Rework Date To</label><input type="date" class="form-control form-control-sm" id="rwDateTo"></div>
    </div></div>

    <div class="card-pp card-flush has-table">
      <div class="table-responsive">
        <table class="pp-table rework-table">
          <thead>
            <tr>
              <th style="width:34px;text-align:center;">#</th>
              <th style="width:78px;white-space:nowrap;">Date</th>
              <th style="width:90px;white-space:nowrap;">Job Card / Batch</th>
              <th style="max-width:100px;">Customer</th>
              <th style="max-width:110px;">Product</th>
              <th style="width:80px;white-space:nowrap;">Drawing No</th>
              <th style="max-width:105px;">Part Name</th>
              <th style="width:75px;white-space:nowrap;">Stage</th>
              <th style="width:55px;text-align:right;white-space:nowrap;">Qty Sent</th>
              <th style="max-width:85px;">Reason</th>
              <th style="max-width:85px;">Action Taken</th>
              <th style="width:80px;">Reworked By</th>
              <th style="min-width:155px;text-align:right;white-space:nowrap;">Production Status</th>
            </tr>
          </thead>
          <tbody id="rwTbody"><tr><td colspan="13"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
        </table>
      </div>
      <div id="rwPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('rwTbody');
  var pager = ppClientPaginate(document.getElementById('rwPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 10 });
  var allEntries = [];
  var searchInput = document.getElementById('rwSearch');
  var statusFilter = document.getElementById('rwStatusFilter');
  var dateFrom = document.getElementById('rwDateFrom');
  var dateTo = document.getElementById('rwDateTo');

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(d) {
    if (!d) return '';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '';
    var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }
  function indianNum(n) { return (Number(n) || 0).toLocaleString('en-IN'); }

  // Mirrors includes/modules/production.php's production_rework_progress() exactly.
  function reworkProgress(r) {
    var qty = Number(r.qty) || 0;
    var completions = r.completions || [];
    if (!completions.length && ((Number(r.recoveredQty) || 0) > 0 || (Number(r.scrappedQty) || 0) > 0)) {
      completions = [{ id: 'legacy', date: r.completionDate || r.date, recoveredQty: Number(r.recoveredQty) || 0, scrappedQty: Number(r.scrappedQty) || 0, notes: r.completionNotes || '', fiEntryId: '' }];
    }
    var doneQty = 0;
    completions.forEach(function (c) { doneQty += (Number(c.recoveredQty) || 0) + (Number(c.scrappedQty) || 0); });
    return { completions: completions, doneQty: Math.round(doneQty * 1000) / 1000, remainingQty: Math.max(0, Math.round((qty - doneQty) * 1000) / 1000) };
  }

  function render(list, start) {
    if (!list.length) {
      var msg = allEntries.length ? 'No rework entries match your search' : 'No rework entries';
      tbody.innerHTML = '<tr><td colspan="13"><div class="empty-state"><i class="fa-solid fa-check-circle"></i>' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = '';
    list.forEach(function (r, i) {
      i += start;
      var progress = reworkProgress(r);
      var statusCell;
      if (r.addedToProduction) {
        statusCell = '<span class="badge-pp badge-green" title="Added to production on ' + esc(fmtDate(r.completionDate)) + '">' +
          '<i class="fa-solid fa-check-double me-1"></i>' + esc(r.recoveredQty || 0) + ' pcs added' + (r.scrappedQty ? ', ' + esc(r.scrappedQty) + ' scrapped' : '') + '</span>';
      } else {
        var completeUrl = BASE + '/pages/completereworkform.php?reworkCompleteId=' + encodeURIComponent(r.id);
        statusCell = '<span class="badge-pp badge-amber me-1">' + esc((r.status || 'in-progress').toUpperCase()) +
          (progress.doneQty > 0 ? ' &middot; ' + esc(indianNum(progress.doneQty)) + '/' + esc(indianNum(r.qty || 0)) + ' done' : '') + '</span>' +
          '<a class="icon-btn" style="text-decoration:none" title="Complete &amp; Add Recovered Qty to Production" href="' + esc(completeUrl) + '"><i class="fa-solid fa-arrow-turn-up"></i></a>';
      }
      if (progress.completions.length === 1) {
        var only = progress.completions[0];
        var editUrl = BASE + '/pages/editcompletereworkform.php?reworkEditId=' + encodeURIComponent(r.id) + '&batchId=' + encodeURIComponent(only.id || '');
        statusCell += '<a class="icon-btn" style="text-decoration:none" title="Edit Complete Rework" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i></a>';
      } else if (progress.completions.length > 1) {
        var items = progress.completions.map(function (batch, bi) {
          var u = BASE + '/pages/editcompletereworkform.php?reworkEditId=' + encodeURIComponent(r.id) + '&batchId=' + encodeURIComponent(batch.id || '');
          var pcs = (Number(batch.recoveredQty) || 0) + (Number(batch.scrappedQty) || 0);
          return '<li><a class="dropdown-item" href="' + esc(u) + '"><i class="fa-solid fa-pen"></i>Batch ' + (bi + 1) + ' &middot; ' + esc(fmtDate(batch.date)) + ' &middot; ' + esc(pcs) + ' pcs</a></li>';
        }).join('');
        statusCell += '<details class="action-menu"><summary class="icon-btn" title="Edit Complete Rework - choose a batch" style="gap:2px"><i class="fa-solid fa-pen"></i><i class="fa-solid fa-caret-down" style="font-size:9px"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end"><li class="dropdown-header" style="padding:4px 12px;font-size:10.5px;text-transform:uppercase;letter-spacing:.3px;color:var(--pp-stone-400)">Edit which batch?</li>' + items + '</ul></details>';
      }
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="text-align:center;color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td style="white-space:nowrap">' + esc(fmtDate(r.date)) + '</td>' +
        '<td class="mono" style="white-space:nowrap">' + esc(r.jobCardId || '') + '</td>' +
        '<td style="max-width:100px;word-break:break-word">' + esc(r.customerName || '-') + '</td>' +
        '<td style="max-width:110px;word-break:break-word">' + esc(r.productName || '-') + '</td>' +
        '<td class="mono" style="white-space:nowrap">' + esc(r.drawingNumber || '-') + '</td>' +
        '<td style="max-width:105px;word-break:break-word">' + esc(r.partName || '-') + '</td>' +
        '<td style="white-space:nowrap">' + esc(r.stage || '') + '</td>' +
        '<td class="mono" style="text-align:right;white-space:nowrap">' + esc(r.qty || 0) + '</td>' +
        '<td style="max-width:85px;word-break:break-word">' + esc(r.reason || '') + '</td>' +
        '<td style="max-width:85px;word-break:break-word">' + esc(r.action || '') + '</td>' +
        '<td style="max-width:80px;word-break:break-word">' + esc(r.reworkedBy || '') + '</td>' +
        '<td style="white-space:nowrap;text-align:right;min-width:155px">' + statusCell + '</td>';
      tbody.appendChild(tr);
    });
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var status = statusFilter.value;
    var from = dateFrom.value;
    var to = dateTo.value;
    var filtered = allEntries.filter(function (r) {
      var isAdded = !!r.addedToProduction;
      if (status === 'added' && !isAdded) return false;
      if (status === 'in-progress' && isAdded) return false;
      var rd = r.date || '';
      if (from && (!rd || rd < from)) return false;
      if (to && (!rd || rd > to)) return false;
      if (q) {
        var hay = [r.jobCardId, r.customerName, r.productName, r.partName].join(' ').toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    pager.setData(filtered);
  }

  fetch(BASE + '/api/rework.php', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (data) { allEntries = data.reworkEntries || []; applyFilters(); })
    .catch(function () { tbody.innerHTML = '<tr><td colspan="13"><div class="empty-state">Could not load rework entries.</div></td></tr>'; });

  [searchInput, statusFilter, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });
})();
</script>
<?php layout_end();
