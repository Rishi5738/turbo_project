<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();
require_once __DIR__ . '/../includes/modules/accounts.php';
$c = current_company();
$editId = get('id');
$edit = $editId !== '' ? accounts_company_head($editId) : null;
$v = $edit ? ['name' => $edit['name'] ?? '', 'type' => $edit['type'] ?? 'expense'] : ['name' => '', 'type' => 'expense'];
layout_start('accountheadform');
?>
    <div class="page-head"><div><h3><?= $edit ? 'Edit Account' : 'New Account' ?></h3><div class="desc"><?= h($c['name']) ?></div></div></div>
    <div id="ahFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <form class="card-pp" id="ahForm" data-id="<?= h($edit['id'] ?? '') ?>">
    <div class="row g-3">
      <div class="col-8"><label class="form-label">ACCOUNT NAME *</label><input class="form-control" name="ahName" maxlength="150" value="<?= h($v['name']) ?>" placeholder="e.g. Rent Expense"></div>
      <div class="col-4"><label class="form-label">TYPE *</label><select class="form-select" name="ahType">
        <?php foreach (['asset' => 'Asset', 'liability' => 'Liability', 'income' => 'Income', 'expense' => 'Expense'] as $k => $l): ?><option value="<?= $k ?>" <?= $v['type'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
      </select></div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $edit ? 'Save Changes' : 'Save Account' ?></button>
        <a class="btn-soft" href="<?= h(url('ledger')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('ahForm');
      var errBox = document.getElementById('ahFormError');
      var editId = form.dataset.id;

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var payload = { ahName: fd.get('ahName') || '', ahType: fd.get('ahType') || '' };
        var url = BASE + '/api/accountheads.php' + (editId ? '?id=' + encodeURIComponent(editId) : '');

        fetch(url, {
          method: editId ? 'PUT' : 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = '<?= url('ledger') ?>';
            } else {
              showError(res.data.error || 'Could not save the account.');
            }
          })
          .catch(function () { showError('Could not save the account. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
