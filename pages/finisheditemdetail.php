<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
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
<?php layout_end();
