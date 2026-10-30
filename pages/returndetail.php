<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$r = purchasing_require('returns', purchasing_id('returnDetailId'), 'returns', 'Return entry');
$v = purchasing_vendor($r['vendorId'] ?? '');
$dn = !empty($r['debitNoteId']) ? db_find('debitNotes', $r['debitNoteId']) : null;
$back = purchasing_back_url('returns');

layout_start('returns');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow($back) ?>
        <div>
          <h3>Material Return &mdash; <?= h($r['id']) ?></h3>
          <div class="desc"><?= h(fmt_date($r['date'] ?? '')) ?> &middot; <?= h($co['name']) ?> &middot; PO: <?= h($r['poId'] ?? '') ?></div>
        </div>
      </div>
      <div class="page-head-right">
        <a class="btn btn-pp" href="<?= h(url('returnform', ['id' => $r['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit Return</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card red"><div class="lbl">Returned Qty</div><div class="val"><?= h($r['qty'] ?? 0) ?> Kg</div><div class="sub">material returned</div></div>
      <div class="kpi-card green"><div class="lbl">Debit Amount</div><div class="val"><?= h(inr($r['debitAmount'] ?? 0)) ?></div><div class="sub">vendor debit</div></div>
      <div class="kpi-card blue"><div class="lbl">Vendor</div><div class="val" style="font-size:16px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= h($v['name'] ?? '-') ?></div><div class="sub">supplier</div></div>
      <div class="kpi-card purple"><div class="lbl">Debit Note</div><div class="val"><?= h(($r['debitNoteId'] ?? '') ?: '-') ?></div><div class="sub"><?= $dn ? h(upper($dn['status'] ?? 'issued')) : 'Linked DN' ?></div></div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-circle-info" style="color:var(--pp-blue)"></i> Return Details
        <span class="badge-pp badge-red">MATERIAL RETURN</span>
      </h5>
      <div class="row g-3" style="font-size:13.5px">
        <?= purchasing_field('Return No.', '<div class="mono" style="font-weight:600">' . h($r['id']) . '</div>') ?>
        <?= purchasing_field('Date', '<div style="font-weight:600">' . h(fmt_date($r['date'] ?? '')) . '</div>') ?>
        <?= purchasing_field('Vendor (Supplier)', '<div style="font-weight:600;color:var(--pp-stone-800)">' . h($v['name'] ?? '-') . '</div>') ?>
        <?= purchasing_field('Purchase Order Ref', '<div class="mono" style="font-weight:600">' . h($r['poId'] ?? '') . '</div>') ?>
        <?= purchasing_field('Material Description', '<div style="font-weight:600">' . h($r['item'] ?? '') . '</div>') ?>
        <?= purchasing_field('Qty Returned', '<div class="mono" style="font-weight:700;color:var(--pp-red)">' . h($r['qty'] ?? 0) . ' Kg</div>') ?>
        <?= purchasing_field('Return DC No.', '<div class="mono">' . h(($r['returnDCNo'] ?? '') ?: '-') . '</div>') ?>
        <?= purchasing_field('Debit Note Ref / Amount', '<div class="mono" style="font-weight:700">' . h(($r['debitNoteId'] ?? '') ?: '-') . ' &middot; <span style="color:var(--pp-green)">' . h(inr($r['debitAmount'] ?? 0)) . '</span></div>') ?>
        <?= purchasing_field('Reason for Return', '<div>' . h(($r['reason'] ?? '') ?: '-') . '</div>', 'col-sm-12') ?>
      </div>
    </div>
<?php layout_end();
