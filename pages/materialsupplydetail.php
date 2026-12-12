<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$m = purchasing_require('materialSupplies', purchasing_id('msDetailId'), 'materialsupply', 'Material supply entry');

if (is_post() && post('action') === 'ms_receive_goods') {
    csrf_verify();
    $quantities = is_array($_POST['recvQty'] ?? null) ? array_map('floatval', $_POST['recvQty']) : [];
    try {
        $res = ms_receive_goods($m['id'], $quantities, (string)post('date'), (string)post('invoiceNo'), (string)post('remarks'), (string)post('receivedBy'));
        $msDetailUnits = array_unique(array_map(fn($l) => (string)($l['unit'] ?? 'Kg'), ms_line_items($m)));
        $msDetailUnit = count($msDetailUnits) === 1 ? $msDetailUnits[0] : 'Kg';
        flash_success('Goods received successfully! Received Quantity: ' . purchasing_num($res['receivedQty']) . ' ' . $msDetailUnit . '.');
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
    }
    redirect(url('materialsupplydetail', ['id' => $m['id']]));
}
// Actions above can replace $m (receipts/receipts history, line qtys) - re-fetch so everything below
// (status badge, line data, modals) reflects what was just saved, not a stale copy from before the POST.
$m = purchasing_require('materialSupplies', $m['id'], 'materialsupply', 'Material supply entry');

$src = $m['source'] ?? 'Vendor';
$linkedSo = !empty($m['soId']) ? purchasing_company_sale_order($m['soId']) : null;
$party = $linkedSo ? purchasing_customer($linkedSo['customerId'] ?? '') : ($src === 'Customer' ? purchasing_customer($m['partyId'] ?? '') : purchasing_vendor($m['partyId'] ?? ''));
$badge = $src === 'Customer' ? 'badge-purple' : 'badge-blue';
$linkedJc = !empty($m['jobCardId']) ? db_find('jobCards', $m['jobCardId']) : null;

// Same per-line Receive figures - and the same Receive Goods workflow action - as the Material Supply
// list's three-dot menu, mirroring how the Purchase Order detail page offers its own Receive Goods
// action inline instead of only from its list. Store Inventory / Raise Return are no longer here -
// both now happen per-receipt via the GRN list's own "Inspection" action (pages/msgrninspection.php),
// mirroring how the Purchase Order flow moved those same two actions out of its list/detail pages.
$isCustomerSourced = $src === 'Customer';
$msLineData = ms_line_data($m);
$msStatus = ms_entry_status($m);
$msUnstocked = ms_unstocked_qty($m);

layout_start('materialsupply');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow(purchasing_back_url('materialsupply')) ?>
        <div><h3>Material Supply Entry &mdash; <?= h($m['id']) ?></h3><div class="desc"><?= h(fmt_date($m['date'] ?? '')) ?> &middot; <?= h($co['name']) ?></div></div>
      </div>
      <div class="page-head-right d-flex gap-2 flex-wrap">
        <?php if ($isCustomerSourced && $msStatus !== 'received' && $msStatus !== 'completed'): ?>
        <button type="button" class="btn btn-pp" id="msdOpenReceiveBtn"><i class="fa-solid fa-truck-ramp-box me-1"></i>Receive Goods</button>
        <?php endif; ?>
      </div>
    </div>
    <div class="card-pp">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
          <h5 style="font-weight:800;margin-bottom:8px;display:flex;align-items:center;flex-wrap:wrap;gap:8px">
            <?= h($m['id']) ?>
            <span class="badge-pp <?= h(ms_badge($msStatus)) ?>"><?= h(strtoupper($msStatus)) ?></span>
            <span class="badge-pp <?= $badge ?>"><?= h(upper($src)) ?></span>
          </h5>
          <div style="font-size:12.5px;color:var(--pp-stone-500);display:flex;align-items:center;flex-wrap:wrap;gap:6px">
            <span><?= $src === 'Customer' ? 'Customer:' : 'Vendor:' ?></span>
            <span style="color:#1C1917;font-weight:600;"><?= h($party['name'] ?? '-') ?></span>
          </div>
        </div>
        <?php if ($linkedSo): ?>
        <div style="font-size:12.5px;color:var(--pp-stone-500);display:flex;align-items:center;flex-wrap:wrap;gap:6px">
          <span>SO No. / Customer:</span>
          <span style="color:#1C1917;font-weight:600;"><a href="<?= h(url('saleorderdetail', ['id' => $linkedSo['id']])) ?>" style="color:inherit;text-decoration:none" class="mono"><?= h($linkedSo['id']) ?></a><?= ($party['name'] ?? '') !== '' ? ' &mdash; ' . h($party['name']) : '' ?></span>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-circle-info" style="color:var(--pp-blue)"></i> Entry Details
      </h5>
      <div class="row g-3" style="font-size:13.5px">
        <?= purchasing_field('Entry ID', '<div class="mono" style="font-weight:600">' . h($m['id']) . '</div>') ?>
        <?= purchasing_field('Date', '<div style="font-weight:600">' . h(fmt_date($m['date'] ?? '')) . '</div>') ?>
        <?php if ($linkedSo): ?>
        <?= purchasing_field('Sale Order', '<a href="' . h(url('saleorderdetail', ['id' => $linkedSo['id']])) . '" class="mono" style="font-weight:700">' . h($linkedSo['id']) . '</a>') ?>
        <?= purchasing_field('Customer', '<div style="font-weight:600;color:#1C1917">' . h($party['name'] ?? '-') . '</div>') ?>
        <?php else: ?>
        <?= purchasing_field(($src === 'Customer' ? 'Customer' : 'Vendor') . ' (Party Name)', '<div style="font-weight:600;color:#1C1917">' . h($party['name'] ?? '-') . '</div>') ?>
        <?php endif; ?>
        <?= purchasing_field('Linked Job Card', $linkedJc ? '<a href="' . h(url('jobcarddetail', ['id' => $linkedJc['id']])) . '" class="mono" style="font-weight:700">' . h($linkedJc['id']) . ' &mdash; ' . h($linkedJc['item'] ?? '') . '</a>' : '<div>-</div>') ?>
        <?= purchasing_field('Remarks', '<div>' . h(($m['remarks'] ?? '') ?: '-') . '</div>', 'col-sm-12') ?>
      </div>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-list"></i> Materials</h6>
      <div class="table-responsive">
      <table class="pp-table"><thead><tr><th>Material</th><th style="text-align:right">Supply Qty</th><th>Unit</th><th style="text-align:right">Qty (Received / Pending)</th><th style="text-align:right">Returned</th></tr></thead><tbody>
        <?php foreach ($msLineData as $ld): ?>
        <tr><td><?= h($ld['item']) ?></td>
          <td class="mono" style="text-align:right"><?= h(purchasing_num($ld['qty'])) ?></td>
          <td><?= h($ld['unit']) ?></td>
          <td class="mono" style="text-align:right"><span class="qty-ordered-recv"><span class="qor-recv" style="color:<?= $ld['received'] > 0 ? 'var(--pp-green-dark,#15803d)' : 'inherit' ?>;font-weight:600">Recv: <?= h(purchasing_num($ld['received'])) ?></span><span class="qor-sep">/</span><span class="qor-ordered">Pend: <?= h(purchasing_num($ld['pending'])) ?></span></span></td>
          <td class="mono" style="text-align:right"><?= h(purchasing_num(ms_line_returned_qty($m['id'], $ld['lineIndex']))) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody></table>
      </div>
    </div>
    <?php
    // A partial "Store Inventory" split row ("<id>-stored-N", see ms_grn_store_partial()) is never a
    // receipt anyone logged - it's left off this list the same way it's left off the GRN module's own
    // Goods Receipts list (pages/grn.php).
    $msGrnRows = array_values(array_filter(db_where('msGrn', 'materialSupplyId', $m['id']), fn($g) => !str_contains((string)($g['id'] ?? ''), '-stored-')));
    usort($msGrnRows, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? ''))); ?>
    <?php if ($msGrnRows): ?>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-truck-ramp-box"></i> Goods Receipts</h6>
      <table class="pp-table"><thead><tr><th>GRN No.</th><th>Date</th><th>Item</th><th style="text-align:right">Qty</th><th style="text-align:right">Returned</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead><tbody>
        <?php foreach ($msGrnRows as $g):
            $stocked = ($g['status'] ?? 'pending_stock') === 'stocked';
            // This row's own 'qty' is always its fixed original received amount (never mutated by a
            // return or a store - see ms_grn_deduct()/ms_grn_store_partial()), so completion is derived
            // the same way the GRN list's own $msCompleted is (pages/grn.php).
            $gRemaining = round((float)($g['qty'] ?? 0) - (float)($g['returnedQty'] ?? 0) - (float)($g['storedQtyTotal'] ?? 0), 3);
            $gCompleted = $stocked || $gRemaining <= 0.0001;
        ?>
        <tr><td class="mono" style="font-weight:600"><?= h($g['id'] ?? '') ?></td>
          <td><?= h(!empty($g['date']) ? fmt_date($g['date']) : '-') ?></td>
          <td><?= h($g['item'] ?? '') ?></td>
          <td class="mono text-success" style="text-align:right;font-weight:700">+<?= h(purchasing_num($g['qty'] ?? 0)) ?> <?= h($g['unit'] ?? 'Kg') ?></td>
          <td class="mono" style="text-align:right"><?= (float)($g['returnedQty'] ?? 0) > 0 ? '-' . h(purchasing_num($g['returnedQty'])) . ' ' . h($g['unit'] ?? 'Kg') : '-' ?></td>
          <td><span class="badge-pp <?= $stocked ? 'badge-green' : 'badge-amber' ?>"><?= $stocked ? 'STOCKED' : 'PENDING STOCK' ?></span></td>
          <td style="text-align:right"><?php if (!$gCompleted): ?><a class="icon-btn" title="Inspection" href="<?= h(url('msgrninspection', ['id' => $g['id']])) ?>"><i class="fa-solid fa-clipboard-check"></i></a><?php else: ?>-<?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php endif; ?>
    <?php $msReturnRows = db_where('msReturns', 'materialSupplyId', $m['id']); usort($msReturnRows, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? ''))); ?>
    <?php if ($msReturnRows): ?>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-rotate-left"></i> Returned to Customer</h6>
      <table class="pp-table"><thead><tr><th>Date</th><th>Item</th><th style="text-align:right">Qty</th><th>Reason</th></tr></thead><tbody>
        <?php foreach ($msReturnRows as $r): ?>
        <tr><td><?= h(!empty($r['date']) ? fmt_date($r['date']) : '-') ?></td>
          <td><?= h($r['item'] ?? '') ?></td>
          <td class="mono text-danger" style="text-align:right;font-weight:700">-<?= h(purchasing_num($r['qty'] ?? 0)) ?> <?= h($r['unit'] ?? 'Kg') ?></td>
          <td><?= h(($r['reason'] ?? '') ?: '-') ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody></table>
    </div>
    <?php endif; ?>

    <?php if ($isCustomerSourced): ?>
    <!-- Receive Goods Modal -->
    <div id="msdReceiveModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:500px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:var(--pp-card);">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-truck-ramp-box" style="color:var(--pp-blue)"></i> Receive Goods
          </h5>
          <button type="button" class="icon-btn" id="msdCloseReceiveModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <form method="post" action="<?= h(url('materialsupplydetail', ['id' => $m['id']])) ?>" id="msdReceiveForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="ms_receive_goods">
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">QUANTITY RECEIVED — per item *</label>
            <div id="msdReceiveLinesBody"></div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIPT DATE *</label>
              <input type="date" class="form-control" name="date" value="<?= h(today()) ?>" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">INVOICE / DC NO.</label>
              <input type="text" class="form-control" name="invoiceNo" placeholder="e.g. DC-2026/01">
            </div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIVED BY</label>
              <input type="text" class="form-control" name="receivedBy" value="Stores" placeholder="Person / Department">
            </div>
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">REMARKS / INSPECTION</label>
              <input type="text" class="form-control" name="remarks" placeholder="Condition / Gate Entry">
            </div>
          </div>
          <div class="d-flex justify-content-end gap-2 mt-4">
            <button type="button" class="btn-soft" id="msdCancelReceiveModalBtn">Cancel</button>
            <button type="submit" class="btn btn-pp"><i class="fa-solid fa-check me-1"></i>Receive Goods</button>
          </div>
        </form>
      </div>
    </div>

<script>
(function () {
  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  var msLines = <?= json_encode($msLineData) ?>;

  // ---- Receive Goods ----
  var receiveModal = document.getElementById('msdReceiveModal');
  var receiveLinesBody = document.getElementById('msdReceiveLinesBody');
  var openReceiveBtn = document.getElementById('msdOpenReceiveBtn');
  function openReceiveModal() {
    receiveLinesBody.innerHTML = msLines.filter(function (l) { return l.pending > 0; }).map(function (l, idx) {
      return '<div style="border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:8px 10px;margin-top:' + (idx > 0 ? '8px' : '0') + '">' +
        '<div style="font-size:12px;font-weight:600;margin-bottom:4px">' + escapeHtml(l.item) + '</div>' +
        '<div style="font-size:11px;color:var(--pp-stone-500);margin-bottom:6px">Received so far: <span class="mono" style="color:var(--pp-green-dark,#15803d);font-weight:700">' + l.received + '</span> ' + escapeHtml(l.unit) + ' &nbsp;|&nbsp; Remaining pending: <span class="mono" style="color:var(--pp-blue);font-weight:700">' + l.pending + '</span> ' + escapeHtml(l.unit) + '</div>' +
        '<input type="number" step="any" min="0" max="' + l.pending + '" class="form-control" name="recvQty[' + l.lineIndex + ']" value="' + l.pending + '" placeholder="0">' +
        '</div>';
    }).join('') || '<div style="font-size:12px;color:var(--pp-stone-500)">Nothing left to receive on this entry.</div>';
    receiveModal.style.display = 'flex';
    var firstInput = receiveLinesBody.querySelector('input');
    if (firstInput) firstInput.focus();
  }
  function closeReceiveModal() { receiveModal.style.display = 'none'; }
  if (openReceiveBtn) openReceiveBtn.addEventListener('click', openReceiveModal);
  document.getElementById('msdCloseReceiveModalBtn').addEventListener('click', closeReceiveModal);
  document.getElementById('msdCancelReceiveModalBtn').addEventListener('click', closeReceiveModal);
  receiveModal.addEventListener('click', function (e) { if (e.target === receiveModal) closeReceiveModal(); });
  document.getElementById('msdReceiveForm').addEventListener('submit', function (e) {
    var hasQty = Array.prototype.some.call(receiveLinesBody.querySelectorAll('input[name^="recvQty"]'), function (inp) {
      return (parseFloat(inp.value) || 0) > 0;
    });
    if (!hasQty) { e.preventDefault(); alert('Enter a received quantity for at least one item.'); }
  });
})();
</script>
    <?php endif; ?>
<?php layout_end();
