<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/accounts.php';
require_login();

$co = current_company();
$d = purchasing_require('debitNotes', purchasing_id('debitNoteDetailId'), 'returns', 'Debit note');
$back = purchasing_back_url('returns');

// Edit Debit Note (was a modal)
if (is_post()) {
    csrf_verify();
    $status = post('editDnStatus');
    $err = purchasing_first_error([
        purchasing_num_error(post('editDnAmount'), 'Debit amount', 0, 99999999999, true),
        !purchasing_date_ok(post('editDnDate')) ? 'Date is not a valid date' : null,
        purchasing_len_error(post('editDnReason'), 'Reason', 500),
        ($status !== '' && !in_array($status, ['pending', 'issued'], true)) ? 'Invalid status' : null,
    ]);
    if ($err !== null) {
        flash_error($err);
        // keep the user's input in the edit form
        $d['date'] = post('editDnDate');
        $d['amount'] = post('editDnAmount');
        $d['status'] = $status ?: ($d['status'] ?? 'issued');
        $d['reason'] = post('editDnReason');
        $_GET['edit'] = '1';
    } else {
        $d['date'] = post('editDnDate') ?: $d['date'];
        $d['amount'] = post_num('editDnAmount');
        $d['status'] = $status ?: ($d['status'] ?? 'issued');
        $d['reason'] = post('editDnReason');
        db_tx(function () use ($d) {
            db_save('debitNotes', $d);
            foreach (db_where('returns', 'debitNoteId', $d['id']) as $r) {
                $r['debitAmount'] = $d['amount'];
                db_save('returns', $r);
                break;
            }
            purchasing_sync_debitnote_ledger($d['id'], 'Debit Note ' . $d['id'] . ' - ' . ($d['reason'] ?? ''), (float)$d['amount']);
        });
        flash_success('Debit note updated');
        redirect(purchasing_url('debitnotedetail', ['id' => $d['id'], 'detailBackView' => get('detailBackView')]));
    }
}

$v = purchasing_vendor($d['vendorId'] ?? '');
$st = $d['status'] ?? 'issued';

layout_start('returns');

if (get('edit') !== '') {
?>
    <div class="page-head"><div class="d-flex align-items-start gap-2">
      <?= purchasing_back_arrow(purchasing_url('debitnotedetail', ['id' => $d['id'], 'detailBackView' => get('detailBackView')])) ?>
      <div><h3>Edit Debit Note &mdash; <?= h($d['id']) ?></h3><div class="desc"><?= h($co['name']) ?></div></div>
    </div></div>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <div class="row g-3">
        <div class="col-6"><label class="form-label">DEBIT NOTE NO.</label><input class="form-control mono" value="<?= h($d['id']) ?>" disabled></div>
        <div class="col-6"><label class="form-label">DATE</label><input type="date" class="form-control" name="editDnDate" value="<?= h($d['date'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">DEBIT AMOUNT (₹)</label><input type="number" step="any" class="form-control" name="editDnAmount" value="<?= h($d['amount'] ?? 0) ?>"></div>
        <div class="col-6"><label class="form-label">STATUS</label>
          <select class="form-select" name="editDnStatus">
            <?= options_html(['pending' => 'PENDING', 'issued' => 'ISSUED'], $st) ?>
          </select>
        </div>
        <div class="col-12"><label class="form-label">REASON / REMARKS</label><input class="form-control" name="editDnReason" value="<?= h($d['reason'] ?? '') ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Changes</button>
        <a class="btn-soft" href="<?= h(purchasing_url('debitnotedetail', ['id' => $d['id'], 'detailBackView' => get('detailBackView')])) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
<?php
    layout_end();
    exit;
}
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow($back) ?>
        <div>
          <h3>Debit Note &mdash; <?= h($d['id']) ?></h3>
          <div class="desc"><?= h(fmt_date($d['date'] ?? '')) ?> &middot; <?= h($co['name']) ?> &middot; Status: <?= h(upper($st)) ?></div>
        </div>
      </div>
      <div class="page-head-right">
        <a class="btn btn-pp" href="<?= h(purchasing_url('debitnotedetail', ['id' => $d['id'], 'edit' => 1, 'detailBackView' => get('detailBackView')])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit Debit Note</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card green"><div class="lbl">Debit Amount</div><div class="val"><?= h(inr($d['amount'] ?? 0)) ?></div><div class="sub">amount debited</div></div>
      <div class="kpi-card blue"><div class="lbl">Status</div><div class="val" style="font-size:16px"><span class="badge-pp badge-blue"><?= h(upper($st)) ?></span></div><div class="sub">current status</div></div>
      <div class="kpi-card amber"><div class="lbl">Vendor</div><div class="val" style="font-size:16px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= h($v['name'] ?? '-') ?></div><div class="sub">supplier debited</div></div>
      <div class="kpi-card purple"><div class="lbl">Related Return</div><div class="val"><?= h(($d['returnId'] ?? '') ?: '-') ?></div><div class="sub">source return</div></div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-file-invoice" style="color:var(--pp-blue)"></i> Debit Note Details
        <span class="badge-pp badge-blue"><?= h(upper($st)) ?></span>
      </h5>
      <div class="row g-3" style="font-size:13.5px">
        <?= purchasing_field('Debit Note No.', '<div class="mono" style="font-weight:600">' . h($d['id']) . '</div>') ?>
        <?= purchasing_field('Date', '<div style="font-weight:600">' . h(fmt_date($d['date'] ?? '')) . '</div>') ?>
        <?= purchasing_field('Vendor', '<div style="font-weight:600;color:var(--pp-stone-800)">' . h($v['name'] ?? '-') . '</div>') ?>
        <?= purchasing_field('Related Return No.', '<div class="mono" style="font-weight:600">' . h(($d['returnId'] ?? '') ?: '-') . '</div>') ?>
        <?= purchasing_field('Debit Amount', '<div class="mono" style="font-weight:700;color:var(--pp-green);font-size:15px">' . h(inr($d['amount'] ?? 0)) . '</div>') ?>
        <?= purchasing_field('Status', '<div><span class="badge-pp badge-blue">' . h(upper($st)) . '</span></div>') ?>
        <?php if (isset($d['totalAmount'])): ?>
        <?= purchasing_field('Total Amount', '<div class="mono" style="font-weight:600">' . h(inr($d['totalAmount'] ?? 0)) . '</div>') ?>
        <?= purchasing_field('Paid Amount', '<div class="mono" style="font-weight:600">' . h(inr($d['paidAmount'] ?? 0)) . '</div>') ?>
        <?= purchasing_field('Balance Amount', '<div class="mono" style="font-weight:700;color:var(--pp-blue)">' . h(inr($d['balanceAmount'] ?? 0)) . '</div>') ?>
        <?php endif; ?>
        <?= purchasing_field('Reason / Remarks', '<div>' . h(($d['reason'] ?? '') ?: '-') . '</div>', 'col-sm-12') ?>
      </div>
    </div>
<?php layout_end();
