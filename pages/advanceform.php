<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();
$emps = db_scoped('employees');
$v = ['empId' => '', 'date' => today(), 'amount' => '5000', 'reason' => ''];
$back = url('attendance', ['tab' => 'advances']);

layout_start('advanceform');
?>
    <div class="page-head"><div><h3>Add Salary Advance</h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp">
    <form id="advanceForm">
      <div id="advanceFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <div class="row g-3">
      <div class="col-12"><label class="form-label">EMPLOYEE *</label><select class="form-select" name="empId"><?php foreach ($emps as $e): ?><option value="<?= h($e['id']) ?>"<?= $e['id'] === $v['empId'] ? ' selected' : '' ?>><?= h($e['name'] ?? '') ?></option><?php endforeach; ?></select></div>
      <div class="col-6"><label class="form-label">DATE</label><input type="date" class="form-control" name="date" value="<?= h($v['date']) ?>"></div>
      <div class="col-6"><label class="form-label">AMOUNT (₹) *</label><input type="number" class="form-control" name="amount" value="<?= h($v['amount']) ?>"></div>
      <div class="col-12"><label class="form-label">REASON</label><input class="form-control" name="reason" placeholder="e.g. Medical emergency" value="<?= h($v['reason']) ?>"></div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save</button>
        <a class="btn-soft" href="<?= h($back) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('advanceForm');
      var errBox = document.getElementById('advanceFormError');
      var submitBtn = form.querySelector('button[type=submit]');

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var payload = { empId: fd.get('empId') || '', date: fd.get('date') || '', amount: fd.get('amount') || '', reason: fd.get('reason') || '' };

        submitBtn.disabled = true;
        fetch(BASE + '/api/advances.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = '<?= h($back) ?>';
            } else {
              submitBtn.disabled = false;
              showError(res.data.error || 'Could not save the advance.');
            }
          })
          .catch(function () {
            submitBtn.disabled = false;
            showError('Could not save the advance. Please check your connection and try again.');
          });
      });
    })();
    </script>
<?php layout_end();
