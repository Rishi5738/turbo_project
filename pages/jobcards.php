<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
$co = current_company();

layout_start('jobcards');

$stageNames = stages();
$all = db_scoped('jobCards');

// Pre-compute each job card's derived display fields once, shared by both filtering and rendering.
$rows = [];
foreach ($all as $j) {
    $so = db_find('saleOrders', $j['soId'] ?? '');
    $ms = $so ? null : db_find('materialSupplies', $j['materialSupplyId'] ?? '');
    // A job card sourced from a Material Supply entry that was itself auto-synced from a Sale Order
    // (production_customer-material lines) still belongs to that same order's card - only a Material
    // Supply entry with no linked order at all gets its own standalone card.
    $orderSo = $so ?: ($ms && !empty($ms['soId']) ? db_find('saleOrders', $ms['soId']) : null);
    $stageIdx = (int)($j['currentStage'] ?? 0);
    $stageName = $stageNames[$stageIdx] ?? '';
    $isDone = ($j['stages'][$stageName]['status'] ?? '') === 'done';
    $customerName = $orderSo ? (production_customer_name($orderSo) ?: '-') : ($ms ? production_ms_party_name($ms) : '-');
    $rows[] = ['j' => $j, 'so' => $so, 'ms' => $ms, 'orderSo' => $orderSo, 'stageName' => $stageName, 'isDone' => $isDone, 'customerName' => $customerName];
}

// ---- Search + Type + Stage + Status filter ----
$q = trim((string)get('q', ''));
$type = (string)get('type', '');
$stageFilter = (string)get('stage', '');
$statusFilter = (string)get('status', '');
$list = array_values(array_filter($rows, function ($r) use ($q, $type, $stageFilter, $statusFilter) {
    $j = $r['j'];
    if ($type === 'so' && !$r['so']) return false;
    if ($type === 'ms' && $r['so']) return false;
    if ($stageFilter !== '' && $r['stageName'] !== $stageFilter) return false;
    if ($statusFilter === 'done' && !$r['isDone']) return false;
    if ($statusFilter === 'progress' && $r['isDone']) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($j['id'] ?? '') . ' ' . ($j['item'] ?? '') . ' ' . ($j['soId'] ?? '') . ' ' . ($j['materialSupplyId'] ?? '') . ' ' . $r['customerName']);
    return str_contains($hay, $needle);
}));

// ---- Group job cards into one card per customer order (Sale Order), so a multi-line order's several
// job cards - and any Material Supply entry synced from it - render as a single customer-order card.
// Clicking it opens pages/jobcardorder.php, which lists that order's job card(s) on their own page. A
// Material Supply entry with no linked Sale Order at all still gets its own standalone group.
$groups = [];
foreach ($list as $r) {
    $gkey = $r['orderSo'] ? 'so:' . $r['orderSo']['id'] : ($r['ms'] ? 'ms:' . $r['ms']['id'] : 'jc:' . $r['j']['id']);
    if (!isset($groups[$gkey])) {
        $groups[$gkey] = ['so' => $r['orderSo'], 'ms' => $r['orderSo'] ? null : $r['ms'], 'customerName' => $r['customerName'], 'items' => []];
    }
    $groups[$gkey]['items'][] = $r;
}
?>
    <div class="page-head">
      <div><h3>Job Cards</h3><div class="desc"><?= h($co['name']) ?> &middot; Allocation → Cutting → Forging → Machining → Final Inspection → Dispatch</div></div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(url('jobcardform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Job Card</a></div>
    </div>

    <?= filter_bar_html('Search by Job Card No., item or customer…', [
        ['param' => 'type', 'label' => 'Type', 'options' => ['' => 'All Types', 'so' => 'Sales Order', 'ms' => 'Material Supply']],
        ['param' => 'stage', 'label' => 'Stage', 'options' => ['' => 'All Stages'] + array_combine($stageNames, $stageNames)],
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'progress' => 'In Progress', 'done' => 'Done']],
    ]) ?>

    <?php if (!$list): ?><div class="card-pp"><div class="empty-state"><i class="fa-solid fa-inbox"></i><?= $all ? 'No job cards match your search' : 'No job cards yet' ?></div></div><?php endif; ?>
    <div class="jc-card-grid">
    <?php foreach ($groups as $g):
        $so = $g['so']; $ms = $g['ms']; $single = count($g['items']) === 1 ? $g['items'][0] : null;
        $soNo = $so ? $so['id'] : ($ms ? $ms['id'] : '');
        $orderUrl = url('jobcardorder', $so ? ['so' => $so['id']] : ['ms' => $ms['id']]); ?>
    <div class="card-pp jc-order-card" data-href="<?= h($orderUrl) ?>" role="link" tabindex="0" title="View Job Cards for <?= h($g['customerName']) ?>">
      <div class="jc-order-top">
        <div class="jc-order-customer"><?= h($g['customerName']) ?></div>
        <?php if ($single): ?><span class="jc-stage-badge badge-pp badge-orange" data-jc-id="<?= h($single['j']['id']) ?>"><?= h($single['isDone'] ? 'Done' : $single['stageName']) ?></span>
        <?php else: ?><span class="badge-pp badge-stone"><?= count($g['items']) ?> Job Cards</span><?php endif; ?>
      </div>
      <div class="jc-order-row">
        <div class="jc-order-field"><span class="jc-order-label">Sale Order No.</span><span class="mono"><?= h($soNo ?: '-') ?></span></div>
        <div class="jc-order-field"><span class="jc-order-label">Order Date</span><span><?= h($so ? fmt_date($so['orderDate'] ?? '') : '-') ?></span></div>
        <div class="jc-order-field"><span class="jc-order-label">Due Date</span><span><?= h($so ? fmt_date($so['dueDate'] ?? '') : '-') ?></span></div>
      </div>
    </div>
    <?php endforeach; ?>
    </div>
    <style>
      .jc-card-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; }
      @media (max-width: 992px) { .jc-card-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
      @media (max-width: 640px) { .jc-card-grid { grid-template-columns: 1fr; } }
      .jc-order-card { cursor: pointer; margin-bottom: 0; padding: 12px 16px; }
      .jc-order-card:hover { box-shadow: 0 4px 14px rgba(15,23,42,0.08); }
      .jc-order-card:focus-visible { outline: 2px solid var(--pp-orange); outline-offset: 2px; }
      .jc-order-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
      .jc-order-customer { font-size: 14.5px; font-weight: 700; color: var(--pp-stone-900); }
      .jc-order-row { display: flex; align-items: center; flex-wrap: wrap; gap: 20px; }
      .jc-order-field { display: flex; flex-direction: column; gap: 2px; font-size: 13px; color: var(--pp-stone-800); }
      .jc-order-label { color: var(--pp-stone-500); font-size: 11.5px; }
    </style>
    <script>
      document.addEventListener('click', function (e) {
        var card = e.target.closest('.jc-order-card');
        if (card) window.location.href = card.dataset.href;
      });
      document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        var card = e.target.closest('.jc-order-card');
        if (card) window.location.href = card.dataset.href;
      });
    </script>
<?php if ($list): ?>
<script>
/*
 * Poll api/jobcards.php every 25s and update just the current-stage badge text in place, so the main
 * list stays current without a full reload.
 */
(function () {
  var BASE = window.APP_BASE_URL || '';
  function refresh() {
    fetch(BASE + '/api/jobcards.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.jobCards) return;
        data.jobCards.forEach(function (j) {
          var badge = document.querySelector('.jc-stage-badge[data-jc-id="' + j.id + '"]');
          if (badge) badge.textContent = j.currentStageName || '';
        });
      })
      .catch(function () { /* silent: keep last known state */ });
  }
  setTimeout(refresh, 3000);
})();
</script>
<?php endif; ?>
<?php layout_end();
