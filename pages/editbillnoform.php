<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_login();

$invId = get('editBillNoInvId') ?: get('invoiceDetailId') ?: get('invoiceId') ?: get('id') ?: post('id');
$inv = billing_require('invoices', $invId, 'invoices');
$back = billing_back_view('invoices', is_post() ? post('back') : get('detailBackView'));
$detailId = get('invoiceDetailId') ?: post('detailId');

$billNo = ($inv['billNo'] ?? '') ?: $inv['id'];
if (is_post()) {
    csrf_verify();
    $billNo = post('billNo');
    $error = null;
    if ($billNo === '') $error = 'Bill No. is required';
    elseif (mb_strlen($billNo) > 40) $error = 'Bill No. must be 40 characters or fewer';
    else foreach (db_all('invoices') as $i) if (($i['billNo'] ?? null) === $billNo && $i['id'] !== $inv['id']) $error = 'Bill No. "' . $billNo . '" is already in use';
    if ($error) {
        flash_error($error);
    } else {
        $inv['billNo'] = $billNo;
        db_save('invoices', $inv);
        flash_success('Bill No. updated to ' . $billNo);
        if ($back === 'invoicedetail' || $detailId === $inv['id']) redirect(url('invoicedetail', ['id' => $inv['id'], 'detailBackView' => 'invoices']));
        redirect(url($back));
    }
}

$cancel = $back === 'invoicedetail' ? url('invoicedetail', ['id' => $inv['id']]) : url($back);
layout_start('invoices');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h($cancel) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Edit Bill No.</h3><div class="desc"><?= h($inv['item'] ?? '') ?> &middot; <?= h(current_company()['name']) ?></div></div>
      </div>
    </div>
    <div class="card-pp">
      <form method="post" action="<?= h(url('editbillnoform', ['editBillNoInvId' => $inv['id']])) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= h($inv['id']) ?>">
        <input type="hidden" name="back" value="<?= h($back) ?>">
        <input type="hidden" name="detailId" value="<?= h($detailId) ?>">
        <div class="row g-3"><div class="col-12"><label class="form-label">BILL NO. *</label><input class="form-control mono" name="billNo" value="<?= h($billNo) ?>"></div></div>
        <div class="d-flex gap-2 mt-4">
          <button class="btn btn-pp" type="submit">Save</button>
          <a class="btn-soft" href="<?= h($cancel) ?>" style="text-decoration:none">Cancel</a>
        </div>
      </form>
    </div>
<?php layout_end();
