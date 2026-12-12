<?php
/**
 * One customer order's Job Cards (reached by clicking its card on pages/jobcards.php): lists every job
 * card linked to the Sale Order (?so=<id>), or to a standalone Material Supply entry with no Sale Order
 * of its own (?ms=<id>). Clicking a job card opens its full workflow on pages/jobcarddetail.php.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();
production_guard('jobcards');
$co = current_company();

$soId = trim((string)get('so'));
$msId = trim((string)get('ms'));
$so = $soId !== '' ? db_find('saleOrders', $soId) : null;
if ($so && ($so['companyId'] ?? '') !== $co['id']) $so = null;
$ms = (!$so && $msId !== '') ? db_find('materialSupplies', $msId) : null;
if ($ms && ($ms['companyId'] ?? '') !== $co['id']) $ms = null;
if (!$so && !$ms) {
    flash_error('Order not found.');
    redirect(url('jobcards'));
}
$backParams = $so ? ['so' => $so['id']] : ['ms' => $ms['id']];

if (is_post() && in_array(post('action'), ['delete', 'delete_confirmed'], true)) {
    csrf_verify();
    $id = trim((string)post('id'));
    if (!production_delete_jobcard($id)) {
        flash_error('Job card not found.');
    } else {
        flash_success('Job Card ' . $id . ' deleted. Its order is now available again for new job cards.');
    }
    $remaining = production_jobcards_for_order($so, $ms);
    redirect($remaining ? url('jobcardorder', $backParams) : url('jobcards'));
}

$allItems = production_jobcards_for_order($so, $ms);
if (!$allItems) {
    flash_error('No job cards found for this order.');
    redirect(url('jobcards'));
}
$customerName = $so ? (production_customer_name($so) ?: '-') : production_ms_party_name($ms);
$soNo = $so ? $so['id'] : $ms['id'];

// ---- Search + Type + Stage + Status filter, same pattern as pages/jobcards.php ----
$stageNames = stages();
$q = trim((string)get('q', ''));
$type = (string)get('type', '');
$stageFilter = (string)get('stage', '');
$statusFilter = (string)get('status', '');
$items = array_values(array_filter($allItems, function ($r) use ($q, $type, $stageFilter, $statusFilter) {
    $j = $r['j'];
    $isSo = !empty($j['soId']);
    if ($type === 'so' && !$isSo) return false;
    if ($type === 'ms' && $isSo) return false;
    if ($stageFilter !== '' && $r['stageName'] !== $stageFilter) return false;
    if ($statusFilter === 'done' && !$r['isDone']) return false;
    if ($statusFilter === 'progress' && $r['isDone']) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($j['id'] ?? '') . ' ' . ($j['item'] ?? ''));
    return str_contains($hay, $needle);
}));

layout_start('jobcardorder');
?>
    <div class="page-head">
      <div>
        <div style="margin-bottom:4px"><a href="<?= h(url('jobcards')) ?>" class="btn-soft" style="text-decoration:none"><i class="fa-solid fa-arrow-left me-1"></i>All Job Cards</a></div>
        <h3><?= h($customerName) ?></h3>
        <div class="desc">
          <span class="mono"><?= h($soNo) ?></span>
          <?php if ($so): ?>
            &middot; Order Date: <?= h(fmt_date($so['orderDate'] ?? '')) ?>
            &middot; Due Date: <?= h(fmt_date($so['dueDate'] ?? '')) ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?= filter_bar_html('Search by Job Card No. or item…', [
        ['param' => 'type', 'label' => 'Type', 'options' => ['' => 'All Types', 'so' => 'Sales Order', 'ms' => 'Material Supply']],
        ['param' => 'stage', 'label' => 'Stage', 'options' => ['' => 'All Stages'] + array_combine($stageNames, $stageNames)],
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'progress' => 'In Progress', 'done' => 'Done']],
    ], 'q', $backParams) ?>

    <?php if (!$items): ?><div class="card-pp"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No job cards match your search</div></div><?php endif; ?>
    <?php foreach ($items as $r): $j = $r['j']; $detailUrl = url('jobcarddetail', ['id' => $j['id']]); ?>
    <div class="card-pp jc-order-detail-card" data-href="<?= h($detailUrl) ?>" role="link" tabindex="0" title="Open Job Card <?= h($j['id']) ?>">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
        <div>
          <b style="font-size:14.5px"><?= h($j['id']) ?></b>
          <span class="jc-stage-badge badge-pp <?= $r['isDone'] ? 'badge-green' : 'badge-orange' ?>" data-jc-id="<?= h($j['id']) ?>" style="margin-left:8px"><?= $r['isDone'] ? '<i class="fa-solid fa-check-double me-1"></i>Completed' : h($r['stageName']) ?></span>
        </div>
        <div class="jc-order-detail-actions">
          <a class="btn-soft" href="<?= h($detailUrl) ?>" style="text-decoration:none"><i class="fa-solid fa-list-check me-1"></i>Open Job Card</a>
          <button type="button" class="btn-soft text-danger btn-delete-jc" data-id="<?= h($j['id']) ?>" data-meta="<?= h($j['id'] . ' &middot; ' . ($j['item'] ?? '') . ' (' . ($j['qty'] ?? 0) . ' pcs)') ?>" title="Delete Job Card"><i class="fa-solid fa-trash me-1"></i>Delete</button>
        </div>
      </div>
      <div class="jc-order-detail-meta">
        <?= h($j['item'] ?? '') ?> &middot; Qty <?= h($j['qty'] ?? 0) ?>
        <?php if (!empty($j['assignedTo'])): ?> &middot; Assigned: <?= h($j['assignedTo']) ?><?php endif; ?>
        &middot; Created: <?= h(fmt_date($j['createdDate'] ?? '')) ?>
      </div>
      <?= production_stage_track($j) ?>
    </div>
    <?php endforeach; ?>

    <!-- Delete Confirmation Modal Popup -->
    <div id="deleteJcModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.6);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px)">
      <div class="card-pp" style="max-width:440px;width:92%;margin:auto;box-shadow:0 20px 40px rgba(0,0,0,0.25);border-radius:12px;padding:24px;background:var(--pp-card);border:1px solid var(--pp-stone-200);animation:jcPopIn .18s ease-out">
        <div class="d-flex align-items-center justify-content-between mb-3 pb-2" style="border-bottom:1px solid var(--pp-stone-200)">
          <h5 style="margin:0;font-size:16.5px;font-weight:700;color:#1C1917"><i class="fa-solid fa-triangle-exclamation text-danger me-2"></i>Delete Job Card</h5>
          <button type="button" onclick="closeJcDeleteModal()" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--pp-stone-400);line-height:1">&times;</button>
        </div>
        <form method="post" action="<?= h(url('jobcardorder', $backParams)) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" id="modalJcId" value="">
          <p style="font-size:14px;color:var(--pp-stone-700);margin-bottom:10px">
            Are you sure you want to delete Job Card <b id="modalJcText" class="mono text-dark"></b>?
          </p>
          <div class="alert alert-warning py-2 px-3" style="font-size:12.5px;margin-bottom:20px;border-radius:6px">
            <i class="fa-solid fa-circle-info me-1"></i>Its linked order will become available again in New Job Card. This action cannot be undone.
          </div>
          <div class="d-flex justify-content-end gap-2">
            <button type="button" class="btn btn-soft" onclick="closeJcDeleteModal()">Cancel</button>
            <button type="submit" class="btn btn-danger" style="background:#dc2626;border-color:#dc2626;color:#fff"><i class="fa-solid fa-trash me-1"></i>Delete Job Card</button>
          </div>
        </form>
      </div>
    </div>
    <style>
      @keyframes jcPopIn { from { opacity: 0; transform: scale(0.96); } to { opacity: 1; transform: scale(1); } }
      .jc-order-detail-card { cursor: pointer; margin-bottom: 14px; }
      .jc-order-detail-card:hover { box-shadow: 0 4px 14px rgba(15,23,42,0.08); }
      .jc-order-detail-card:focus-visible { outline: 2px solid var(--pp-orange); outline-offset: 2px; }
      .jc-order-detail-meta { font-size: 13px; color: var(--pp-stone-600); margin-bottom: 12px; }
      .jc-order-detail-actions { display: flex; align-items: center; gap: 8px; }
      .jc-order-detail-actions > * { position: relative; z-index: 1; }
    </style>
    <script>
      function openJcDeleteModal(id, meta) {
        var m = document.getElementById('deleteJcModal');
        if (!m) return;
        document.getElementById('modalJcId').value = id;
        document.getElementById('modalJcText').textContent = id;
        m.style.display = 'flex';
      }
      function closeJcDeleteModal() {
        var m = document.getElementById('deleteJcModal');
        if (m) m.style.display = 'none';
      }
      document.addEventListener('click', function (e) {
        var btn = e.target.closest('.btn-delete-jc');
        if (btn) {
          e.preventDefault();
          openJcDeleteModal(btn.dataset.id, btn.dataset.meta);
          return;
        }
        var modal = document.getElementById('deleteJcModal');
        if (modal && e.target === modal) { closeJcDeleteModal(); return; }
        var card = e.target.closest('.jc-order-detail-card');
        if (card && !e.target.closest('.jc-order-detail-actions')) window.location.href = card.dataset.href;
      });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeJcDeleteModal();
        if (e.key === 'Enter') {
          var card = e.target.closest('.jc-order-detail-card');
          if (card) window.location.href = card.dataset.href;
        }
      });
    </script>
<?php layout_end();
