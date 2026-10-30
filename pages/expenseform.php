<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();
require_once __DIR__ . '/../includes/modules/accounts.php';
$c = current_company();
$heads = accounts_heads();
$categories = array_filter($heads, fn($x) => ($x['type'] ?? '') === 'expense');
$paidFromOpts = array_filter($heads, fn($x) => ($x['type'] ?? '') === 'asset');

$editId = get('id');
$edit = null;
if ($editId !== '') {
    $edit = db_find('expenses', $editId);
    if (!$edit || ($edit['companyId'] ?? '') !== $c['id']) { flash_error('Expense not found'); redirect(url('expenses')); }
}

$v = $edit
    ? ['date' => $edit['date'] ?? today(), 'cat' => $edit['categoryAccountId'] ?? '', 'amount' => (string)($edit['amount'] ?? ''), 'paid' => $edit['paidFromAccountId'] ?? '', 'narr' => $edit['narration'] ?? '']
    : ['date' => today(), 'cat' => '', 'amount' => '500', 'paid' => '', 'narr' => ''];

layout_start('expenseform');
?>
    <div class="page-head"><div><h3><?= $edit ? 'Edit Expense' : 'Add Expense' ?></h3><div class="desc"><?= h($c['name']) ?></div></div></div>
    <div id="expFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <form class="card-pp" id="expForm">
<?php if ($edit): ?>    <input type="hidden" name="id" value="<?= h($edit['id']) ?>">
<?php endif; ?>
    <div class="row g-3">
      <div class="col-6"><label class="form-label">DATE *</label><input type="date" class="form-control" name="expDate" value="<?= h($v['date']) ?>"></div>
      <div class="col-6"><label class="form-label">CATEGORY *</label><select class="form-select" name="expCategory" data-crud="<?= h(url('pooptions')) ?>" data-crud-key="expcat" data-csrf="<?= h(csrf_token()) ?>" data-quick-placeholder="Add new category" data-placeholder="Select"><option value="" disabled hidden<?= $v['cat'] === '' ? ' selected' : '' ?>></option><?php foreach ($categories as $hd): ?><option value="<?= h($hd['id']) ?>" <?= $hd['id'] === $v['cat'] ? 'selected' : '' ?>><?= h($hd['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-6"><label class="form-label">AMOUNT (₹) *</label><input type="number" step="any" class="form-control" name="expAmount" value="<?= h($v['amount']) ?>"></div>
      <div class="col-6"><label class="form-label">PAID FROM *</label><select class="form-select" name="expPaidFrom"><?php foreach ($paidFromOpts as $hd): ?><option value="<?= h($hd['id']) ?>" <?= $hd['id'] === $v['paid'] ? 'selected' : '' ?>><?= h($hd['name']) ?></option><?php endforeach; if (!$paidFromOpts): ?><option value="">Add Cash/Bank account first</option><?php endif; ?></select></div>
      <div class="col-12"><label class="form-label">NARRATION</label><input class="form-control" name="expNarration" maxlength="500" value="<?= h($v['narr']) ?>" placeholder="e.g. Diesel for delivery vehicle"></div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $edit ? 'Save Changes' : 'Save Expense' ?></button>
        <a class="btn-soft" href="<?= h(url('expenses')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('expForm');
      var errBox = document.getElementById('expFormError');
      var editId = <?= json_encode($edit ? $edit['id'] : null) ?>;

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var payload = {
          expDate: fd.get('expDate') || '',
          expCategory: fd.get('expCategory') || '',
          expAmount: fd.get('expAmount') || '',
          expPaidFrom: fd.get('expPaidFrom') || '',
          expNarration: fd.get('expNarration') || ''
        };

        var url = BASE + '/api/expenses.php' + (editId ? '?id=' + encodeURIComponent(editId) : '');
        fetch(url, {
          method: editId ? 'PUT' : 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = '<?= url('expenses') ?>';
            } else {
              showError(res.data.error || 'Could not save the expense.');
            }
          })
          .catch(function () { showError('Could not save the expense. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
