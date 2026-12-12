<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
$co = current_company();

layout_start('jobcards');

$stageNames = stages();
?>
    <div class="page-head">
      <div><h3>Job Cards</h3><div class="desc"><?= h($co['name']) ?> &middot; Allocation → Cutting → Forging → Machining → Final Inspection → Dispatch</div></div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(url('jobcardform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Job Card</a></div>
    </div>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="jcSearch" class="list-search-box" placeholder="Search by Job Card No., item or customer…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Type</label>
        <select class="form-select form-select-sm" id="jcTypeFilter">
          <option value="">All Types</option>
          <option value="so">Sales Order</option>
          <option value="ms">Material Supply</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Stage</label>
        <select class="form-select form-select-sm" id="jcStageFilter">
          <option value="">All Stages</option>
          <?php foreach ($stageNames as $sn): ?><option value="<?= h($sn) ?>"><?= h($sn) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Status</label>
        <select class="form-select form-select-sm" id="jcStatusFilter">
          <option value="">All Status</option>
          <option value="progress">In Progress</option>
          <option value="done">Done</option>
        </select>
      </div>
    </div></div>

    <div id="jcEmptyState" class="card-pp" style="display:none"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></div>
    <div class="jc-card-grid" id="jcCardGrid"></div>
    <style>
      .jc-card-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
      @media (max-width: 992px) { .jc-card-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
      @media (max-width: 640px) { .jc-card-grid { grid-template-columns: 1fr; } }
      .jc-order-card { cursor: pointer; margin-bottom: 0; padding: 12px 16px; }
      .jc-order-card:hover { box-shadow: 0 4px 14px rgba(15,23,42,0.08); }
      .jc-order-card:focus-visible { outline: 2px solid var(--pp-orange); outline-offset: 2px; }
      .jc-order-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
      .jc-order-customer { font-size: 14.5px; font-weight: 700; color: var(--pp-ink, #1C1917); }
      .jc-order-row { display: flex; align-items: center; flex-wrap: wrap; gap: 20px; }
      .jc-order-field { display: flex; flex-direction: column; gap: 2px; font-size: 13px; color: var(--pp-ink, #1C1917); }
      .jc-order-label { color: var(--pp-stone-500); font-size: 11.5px; }
    </style>
    <script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var grid = document.getElementById('jcCardGrid');
  var emptyState = document.getElementById('jcEmptyState');
  var searchInput = document.getElementById('jcSearch');
  var typeFilter = document.getElementById('jcTypeFilter');
  var stageFilter = document.getElementById('jcStageFilter');
  var statusFilter = document.getElementById('jcStatusFilter');
  var allCards = [];
  var hasAny = false;

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function fmtDate(d) {
    if (!d) return '-';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '-';
    var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }

  function group(list) {
    var groups = {}, order = [];
    list.forEach(function (j) {
      var gkey = j.orderSoId ? 'so:' + j.orderSoId : (j.msId ? 'ms:' + j.msId : 'jc:' + j.id);
      if (!groups[gkey]) { groups[gkey] = { soId: j.orderSoId || '', msId: j.orderSoId ? '' : (j.msId || ''), customerName: j.customerName, orderDate: j.orderDate, dueDate: j.dueDate, items: [] }; order.push(gkey); }
      groups[gkey].items.push(j);
    });
    return order.map(function (k) {
      var g = groups[k];
      g.allDone = g.items.every(function (it) { return it.isDone; });
      return g;
    });
  }

  function render() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var type = typeFilter.value;
    var stage = stageFilter.value;
    var status = statusFilter.value;
    var filtered = allCards.filter(function (j) {
      if (type === 'so' && !j.hasSo) return false;
      if (type === 'ms' && j.hasSo) return false;
      if (stage && j.currentStageName !== stage) return false;
      if (q) {
        var hay = ((j.id || '') + ' ' + (j.item || '') + ' ' + (j.soId || '') + ' ' + (j.materialSupplyId || '') + ' ' + (j.customerName || '')).toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    var groups = group(filtered);
    if (status === 'done' || status === 'progress') {
      var wantDone = status === 'done';
      groups = groups.filter(function (g) { return g.allDone === wantDone; });
    }
    if (!groups.length) {
      emptyState.style.display = '';
      emptyState.innerHTML = '<div class="empty-state"><i class="fa-solid fa-inbox"></i>' + (hasAny ? 'No job cards match your search' : 'No job cards yet') + '</div>';
      grid.innerHTML = '';
      return;
    }
    emptyState.style.display = 'none';
    grid.innerHTML = groups.map(function (g) {
      var single = g.items.length === 1 ? g.items[0] : null;
      var soNo = g.soId || g.msId || '';
      var orderUrl = g.soId ? (BASE + '/pages/jobcardorder.php?so=' + encodeURIComponent(g.soId)) : (BASE + '/pages/jobcardorder.php?ms=' + encodeURIComponent(g.msId));
      var badgeHtml;
      if (single) {
        badgeHtml = '<span class="jc-stage-badge badge-pp ' + (single.isDone ? 'badge-green' : 'badge-orange') + '" data-jc-id="' + esc(single.id) + '">' + (single.isDone ? '<i class="fa-solid fa-check-double me-1"></i>Completed' : esc(single.currentStageName)) + '</span>';
      } else if (g.allDone) {
        badgeHtml = '<span class="badge-pp badge-green"><i class="fa-solid fa-check-double me-1"></i>Completed</span>';
      } else {
        badgeHtml = '<span class="badge-pp badge-stone">' + g.items.length + ' Job Cards</span>';
      }
      return '<div class="card-pp jc-order-card" data-href="' + esc(orderUrl) + '" role="link" tabindex="0" title="View Job Cards for ' + esc(g.customerName) + '">' +
        '<div class="jc-order-top"><div class="jc-order-customer">' + esc(g.customerName) + '</div>' + badgeHtml + '</div>' +
        '<div class="jc-order-row">' +
          '<div class="jc-order-field"><span class="jc-order-label">Sale Order No.</span><span class="mono">' + esc(soNo || '-') + '</span></div>' +
          '<div class="jc-order-field"><span class="jc-order-label">Order Date</span><span>' + esc(g.soId ? fmtDate(g.orderDate) : '-') + '</span></div>' +
          '<div class="jc-order-field"><span class="jc-order-label">Due Date</span><span>' + esc(g.soId ? fmtDate(g.dueDate) : '-') + '</span></div>' +
        '</div></div>';
    }).join('');
  }

  function load() {
    fetch(BASE + '/api/jobcards.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        allCards = data.jobCards || [];
        hasAny = allCards.length > 0;
        render();
      })
      .catch(function () { emptyState.style.display = ''; emptyState.innerHTML = '<div class="empty-state">Could not load job cards.</div>'; });
  }

  [searchInput, typeFilter, stageFilter, statusFilter].forEach(function (el) {
    el.addEventListener('input', render);
    el.addEventListener('change', render);
  });

  grid.addEventListener('click', function (e) {
    var card = e.target.closest('.jc-order-card');
    if (card) window.location.href = card.dataset.href;
  });
  grid.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    var card = e.target.closest('.jc-order-card');
    if (card) window.location.href = card.dataset.href;
  });

  load();
  // Keep the stage badges current without a full reload (same 3s-after-load refresh as before).
  setTimeout(load, 3000);
})();
    </script>
    <style>
      .jc-card-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
      @media (max-width: 992px) { .jc-card-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
      @media (max-width: 640px) { .jc-card-grid { grid-template-columns: 1fr; } }
      .jc-order-card { cursor: pointer; margin-bottom: 0; padding: 12px 16px; }
      .jc-order-card:hover { box-shadow: 0 4px 14px rgba(15,23,42,0.08); }
      .jc-order-card:focus-visible { outline: 2px solid var(--pp-orange); outline-offset: 2px; }
      .jc-order-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
      .jc-order-customer { font-size: 14.5px; font-weight: 700; color: var(--pp-ink, #1C1917); }
      .jc-order-row { display: flex; align-items: center; flex-wrap: wrap; gap: 20px; }
      .jc-order-field { display: flex; flex-direction: column; gap: 2px; font-size: 13px; color: var(--pp-ink, #1C1917); }
      .jc-order-label { color: var(--pp-stone-500); font-size: 11.5px; }
    </style>
<?php layout_end();
