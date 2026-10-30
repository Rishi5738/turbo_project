<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();
require_once __DIR__ . '/../includes/modules/accounts.php';
$c = current_company();
$id = get('obAccountId') ?: get('id') ?: post('obAccountId');
$h = accounts_head($id);
if (!$h || ($h['companyId'] ?? '') !== $c['id']) { flash_error('Account not found'); redirect(url('ledger', ['tab' => 'accounts'])); }
$ob = $h['openingBalance'] ?? 0; $obType = $h['openingBalanceType'] ?? 'debit';
if (is_post()) {
    csrf_verify();
    $ob = post('obAmount'); $obType = post('obType') === 'credit' ? 'credit' : 'debit';
    [$amt, $err] = accounts_amount('obAmount', true);
    if ($err === null) {
        $h['openingBalance'] = $amt;
        $h['openingBalanceType'] = $obType;
        db_save('accountHeads', $h);
        flash_success('Opening balance updated for ' . $h['name']);
        redirect(url('ledger', ['tab' => 'accounts']));
    }
    flash_error($err);
}
layout_start('openingbalanceform');
?>
    <div class="page-head"><div><h3>Set Opening Balance</h3><div class="desc"><?= h($c['name']) ?></div></div></div>
    <form method="post" class="card-pp"><?= csrf_field() ?>
    <div class="row g-3">
      <input type="hidden" name="obAccountId" value="<?= h($h['id']) ?>">
      <div class="col-12" style="font-size:12.5px;color:var(--pp-stone-500)">Account: <b style="color:var(--pp-stone-800)"><?= h($h['name']) ?></b></div>
      <div class="col-6"><label class="form-label">OPENING BALANCE (₹)</label><input type="number" step="any" class="form-control" name="obAmount" value="<?= h($ob) ?>"></div>
      <div class="col-6"><label class="form-label">TYPE</label><select class="form-select" name="obType"><option value="debit" <?= $obType === 'debit' ? 'selected' : '' ?>>Debit</option><option value="credit" <?= $obType === 'credit' ? 'selected' : '' ?>>Credit</option></select></div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save</button>
        <a class="btn-soft" href="<?= h(url('ledger', ['tab' => 'accounts'])) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
<?php layout_end();
