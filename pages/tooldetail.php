<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_login();

$listUrl = url('inventory', ['tab' => 'tools']);
$t = stock_own('tools', stock_req_id('toolDetailId'));
if (!$t) {
    flash_error('Tool not found');
    redirect($listUrl);
}
$selfUrl = url('tooldetail', ['id' => $t['id']]);

// Tool life logic (legacy logToolUsage / replaceTool)
if (is_post()) {
    csrf_verify();
    $act = post('action');
    if ($act === 'log_usage') {
        $t['usedLifeHours'] = ($t['usedLifeHours'] ?? 0) + 1;
        db_save('tools', $t);
        flash_success('Logged 1 hour of usage for ' . $t['name']);
    } elseif ($act === 'replace_confirmed') {
        $t['usedLifeHours'] = 0;
        $t['lastReplacedDate'] = today();
        $t['status'] = 'active';
        db_save('tools', $t);
        flash_success($t['name'] . ' marked as replaced');
    }
    redirect($selfUrl);
}
$u = ($t['unit'] ?? '') ?: 'Pcs';
$st = stock_tool_state($t);
$low = $st === 'low';
$high = $st === 'high';
$lp = stock_life_pct($t);
$rated = stock_truthy($t['ratedLifeHours'] ?? null) ? stock_n($t['ratedLifeHours']) . ' hrs' : '-';
$used = stock_truthy($t['usedLifeHours'] ?? null) ? stock_n($t['usedLifeHours']) . ' hrs' : '-';
$cat = ($t['category'] ?? '') ?: '-';

layout_start('tooldetail');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" href="<?= h($listUrl) ?>" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Tool — <?= h($t['name']) ?></h3><div class="desc"><?= h($t['id']) ?> &middot; <?= h($cat) ?></div></div>
      </div>
      <div class="page-head-right d-flex gap-2">
        <form method="post" action="<?= h($selfUrl) ?>" style="margin:0"><?= csrf_field() ?><input type="hidden" name="action" value="log_usage"><button class="btn-soft" type="submit"><i class="fa-solid fa-clock me-1"></i>Log 1 Hr Usage</button></form>
        <form method="post" action="<?= h($selfUrl) ?>" style="margin:0"><?= csrf_field() ?><input type="hidden" name="action" value="replace_confirmed"><button class="btn-soft" type="submit" data-confirm="Mark &quot;<?= h($t['name']) ?>&quot; as replaced? Used life will reset to 0." data-confirm-title="Replace Tool?" data-confirm-label="Mark Replaced"><i class="fa-solid fa-rotate me-1"></i>Mark Replaced</button></form>
        <a class="btn btn-pp" href="<?= h(url('toolform', ['id' => $t['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit Tool</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card <?= $low ? 'red' : ($high ? 'amber' : 'green') ?>"><div class="lbl">Current Stock</div><div class="val"><?= h(stock_n($t['currentStock'] ?? 0)) ?> <?= h($u) ?></div><div class="sub"><?= $low ? 'Low Stock Warning' : 'In Stock' ?></div></div>
      <div class="kpi-card blue"><div class="lbl">Category</div><div class="val" style="font-size:16px"><?= h($cat) ?></div><div class="sub">tool classification</div></div>
      <div class="kpi-card purple"><div class="lbl">Rated Life</div><div class="val"><?= h($rated) ?></div><div class="sub">total life capacity</div></div>
      <div class="kpi-card <?= ($lp !== null && $lp >= 90) ? 'red' : 'amber' ?>"><div class="lbl">Life Used</div><div class="val"><?= $lp !== null ? $lp . '%' : '-' ?></div><div class="sub"><?= h(stock_n($t['usedLifeHours'] ?? 0)) ?> hours used</div></div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-wrench" style="color:var(--pp-blue)"></i> Tool Specification
      </h5>
      <?= stock_detail_grid([
          ['Tool ID', h($t['id'])],
          ['Tool Name', h($t['name'])],
          ['Category', h($cat)],
          ['Machine Type', h(($t['machineType'] ?? '') ?: '-')],
          ['Unit', h($u)],
          ['Current Stock', '<span class="mono" style="font-weight:700">' . h(stock_n($t['currentStock'] ?? 0) . ' ' . $u) . '</span>'],
          ['Low Stock Level', '<span class="mono">' . h(stock_n($t['lowStockLevel'] ?? 0)) . '</span>'],
          ['High Stock Level', '<span class="mono">' . (stock_truthy($t['highStockLevel'] ?? null) ? h(stock_n($t['highStockLevel'])) : '-') . '</span>'],
          ['Rated Life', '<span class="mono">' . h($rated) . '</span>'],
          ['Used Life', '<span class="mono">' . h($used) . ' (' . ($lp !== null ? $lp . '%' : '-') . ')</span>'],
          ['Stock Status', stock_state_badge($st)],
      ]) ?>
    </div>
<?php layout_end();
