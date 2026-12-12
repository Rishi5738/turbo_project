<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();

$listUrl = url('inventory', ['tab' => 'finished']);
$f = stock_own('finishedInventory', stock_req_id('finishedDetailId'));
if (!$f) {
    flash_error('Item not found');
    redirect($listUrl);
}
$u = $f['unit'] ?? '';
$st = stock_fin_state($f);
$low = $st === 'low';
$high = $st === 'high';
$cs = $f['currentStock'] ?? 0;
$lo = isset($f['lowStockLevel']) ? stock_n($f['lowStockLevel']) : '-';
$hi = isset($f['highStockLevel']) ? stock_n($f['highStockLevel']) : '-';

// This finished item's current stock is already kept in sync with production (Final Inspection PASSED
// qty adds to it, Dispatch draws it back down - see production_add_finished_stock()/production_deduct_
// finished_stock() in pages/jobcarddetail.php). What was missing was VISIBILITY: which Sale Order(s) are actually
// asking for this item, and which Job Card(s) are making it - matched purely by item name, the same
// way Machining/Dispatch already match against jobCards.item.
$itemName = trim((string)($f['name'] ?? ''));
$relatedSOs = [];
if ($itemName !== '') {
    foreach (db_scoped('saleOrders') as $so) {
        $qty = 0.0;
        foreach (sales_line_items($so) as $l) {
            if (strcasecmp(trim((string)($l['item'] ?? '')), $itemName) === 0) $qty += (float)($l['qty'] ?? 0);
        }
        if ($qty > 0.0001) $relatedSOs[] = ['so' => $so, 'qty' => $qty];
    }
    usort($relatedSOs, fn($a, $b) => strcmp((string)($b['so']['orderDate'] ?? ''), (string)($a['so']['orderDate'] ?? '')));
}
$relatedJCs = [];
if ($itemName !== '') {
    foreach (db_scoped('jobCards') as $jc) {
        if (strcasecmp(trim((string)($jc['item'] ?? '')), $itemName) !== 0) continue;
        $stageName = production_jc_display_stage_name($jc);
        $relatedJCs[] = ['jc' => $jc, 'stageName' => $stageName, 'isDone' => production_jc_is_done($jc)];
    }
    usort($relatedJCs, fn($a, $b) => strcmp((string)($b['jc']['createdDate'] ?? ''), (string)($a['jc']['createdDate'] ?? '')));
}

layout_start('finisheditemdetail');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" href="<?= h($listUrl) ?>" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Finished Item — <?= h($f['name']) ?></h3><div class="desc"><?= h($f['id']) ?> &middot; <?= h(current_company()['name']) ?></div></div>
      </div>
      <div class="page-head-right">
        <a class="btn btn-pp" href="<?= h(url('finishedform', ['id' => $f['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit Item</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card <?= $low ? 'red' : ($high ? 'amber' : 'green') ?>"><div class="lbl">Current Stock</div><div class="val"><?= h(stock_in($cs)) ?> <?= h($u) ?></div><div class="sub"><?= $low ? 'Low Stock Warning' : ($high ? 'High Stock Level' : 'Normal Stock') ?></div></div>
      <div class="kpi-card blue"><div class="lbl">Low Stock Level</div><div class="val"><?= h($lo) ?> <?= h($u) ?></div><div class="sub">minimum limit</div></div>
      <div class="kpi-card purple"><div class="lbl">High Stock Level</div><div class="val"><?= h($hi) ?> <?= h($u) ?></div><div class="sub">maximum limit</div></div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-box" style="color:var(--pp-blue)"></i> Product Details
      </h5>
      <?= stock_detail_grid([
          ['Product ID', h($f['id'])],
          ['Product Name', h($f['name'])],
          ['Unit', h($u)],
          ['Current Stock', '<span class="mono" style="font-weight:700">' . h(stock_in($cs) . ' ' . $u) . '</span>'],
          ['Low Stock Level', '<span class="mono">' . h($lo . ' ' . $u) . '</span>'],
          ['High Stock Level', '<span class="mono">' . h($hi . ' ' . $u) . '</span>'],
          ['Stock Status', stock_state_badge($st)],
      ]) ?>
    </div>
    <div class="card-pp card-flush">
      <h5 style="font-weight:800;margin:14px 16px 12px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-file-invoice" style="color:var(--pp-orange)"></i> Sale Order Details <span class="badge-pp badge-stone"><?= count($relatedSOs) ?></span>
      </h5>
      <div class="ledger-scroll"><table class="pp-table">
        <thead><tr><th style="width:4%">#</th><th>Sale Order No.</th><th>Customer</th><th>Order Date</th><th>Due Date</th><th style="text-align:right">Qty (this item)</th></tr></thead>
        <tbody>
        <?php foreach ($relatedSOs as $i => $row): $so = $row['so']; ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td>
            <td class="mono"><a href="<?= h(url('saleorderdetail', ['id' => $so['id']])) ?>" style="text-decoration:none"><?= h($so['id']) ?></a></td>
            <td><?= h(production_customer_name($so) ?: '-') ?></td>
            <td><?= h(fmt_date($so['orderDate'] ?? '')) ?></td>
            <td><?= h(fmt_date($so['dueDate'] ?? '')) ?></td>
            <td class="mono" style="text-align:right"><?= h(stock_in($row['qty'])) ?> <?= h($u) ?></td>
          </tr>
        <?php endforeach; if (!$relatedSOs): ?>
          <tr><td colspan="6"><?= empty_state('No Sale Order currently asks for this item') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table></div>
    </div>
    <div class="card-pp card-flush">
      <h5 style="font-weight:800;margin:14px 16px 12px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-diagram-project" style="color:var(--pp-blue)"></i> Job Cards Making This Item <span class="badge-pp badge-stone"><?= count($relatedJCs) ?></span>
      </h5>
      <div class="ledger-scroll"><table class="pp-table">
        <thead><tr><th style="width:4%">#</th><th>Job Card</th><th>Sale Order</th><th>Stage</th><th style="text-align:right">Status</th></tr></thead>
        <tbody>
        <?php foreach ($relatedJCs as $i => $row): $jc = $row['jc']; ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td>
            <td class="mono"><a href="<?= h(url('jobcarddetail', ['id' => $jc['id']])) ?>" style="text-decoration:none"><?= h($jc['id']) ?></a></td>
            <td class="mono"><?= h($jc['soId'] ?? '-') ?></td>
            <td><?= h($row['isDone'] ? 'Dispatch' : $row['stageName']) ?></td>
            <td style="text-align:right"><span class="badge-pp <?= $row['isDone'] ? 'badge-green' : 'badge-amber' ?>"><?= $row['isDone'] ? 'DONE' : 'IN PROGRESS' ?></span></td>
          </tr>
        <?php endforeach; if (!$relatedJCs): ?>
          <tr><td colspan="5"><?= empty_state('No Job Card has been raised for this item yet') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table></div>
    </div>
<?php layout_end();
