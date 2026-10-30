<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();
$emps = db_scoped('employees');

$editId = get('id');
$edit = null;
if ($editId !== '') {
    $edit = db_find('salarySlips', $editId);
    if (!$edit || ($edit['companyId'] ?? '') !== $co['id']) { flash_error('Salary slip not found'); redirect(url('salary')); }
}

$v = $edit
    ? ['empId' => $edit['empId'] ?? '', 'month' => $edit['month'] ?? '']
    : ['empId' => '', 'month' => date('Y-m')];

layout_start('salaryform');
?>
    <div class="page-head"><div><h3><?= $edit ? 'Edit Salary Slip' : 'Generate Salary Slip' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp">
    <form id="salaryForm">
      <div id="salaryFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <div class="row g-3">
      <div class="col-12"><label class="form-label">EMPLOYEE</label><select class="form-select" name="empId" id="salEmp"><option value="">Select employee...</option><?php foreach ($emps as $e): ?><option value="<?= h($e['id']) ?>"<?= $e['id'] === $v['empId'] ? ' selected' : '' ?>><?= h($e['name'] ?? '') ?> — <?= h($e['designation'] ?? '') ?></option><?php endforeach; ?></select></div>
      <div class="col-6"><label class="form-label">MONTH</label><input type="month" class="form-control" name="month" id="salMonth" value="<?= h($v['month']) ?>"></div>
    </div>
      <div id="salPreview" class="row g-3 mt-1" style="display:none">
        <div class="col-12" style="font-size:11.5px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:0.3px"><i class="fa-solid fa-calculator me-1"></i>Computed from Attendance &amp; Advances</div>
        <div class="col-4"><div class="form-label">PRESENT / ABSENT DAYS</div><div class="mono" id="pvDays" style="font-size:14px">-</div></div>
        <div class="col-4"><div class="form-label">OT HOURS</div><div class="mono" id="pvOt" style="font-size:14px">-</div></div>
        <div class="col-4"><div class="form-label">BASIC (pro-rated)</div><div class="mono" id="pvBasic" style="font-size:14px">-</div></div>
        <div class="col-4"><div class="form-label">OT AMOUNT</div><div class="mono" id="pvOtAmt" style="font-size:14px;color:var(--pp-amber)">-</div></div>
        <div class="col-4"><div class="form-label">DEDUCTIONS</div><div class="mono" id="pvDed" style="font-size:14px;color:var(--pp-red)">-</div></div>
        <div class="col-4"><div class="form-label">ADVANCE DEDUCTED</div><div class="mono" id="pvAdv" style="font-size:14px;color:var(--pp-red)">-</div></div>
        <div class="col-12"><div class="form-label">NET PAY</div><div class="mono" id="pvNet" style="font-size:18px;font-weight:800">-</div></div>
      </div>
      <div id="salPreviewMsg" style="font-size:11.5px;color:var(--pp-stone-500);margin-top:8px"><i class="fa-solid fa-circle-info me-1"></i>Pick an employee and month to see the computed figures.</div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $edit ? 'Save Changes' : 'Generate' ?></button>
        <a class="btn-soft" href="<?= h(url('salary')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('salaryForm');
      var errBox = document.getElementById('salaryFormError');
      var isEdit = <?= json_encode((bool)$edit) ?>;
      var slipId = <?= json_encode($edit['id'] ?? '') ?>;
      var submitBtn = form.querySelector('button[type=submit]');
      var empSel = document.getElementById('salEmp');
      var monthInp = document.getElementById('salMonth');
      var pvBox = document.getElementById('salPreview');
      var pvMsg = document.getElementById('salPreviewMsg');

      function inr(v) { var n = Number(v) || 0; return '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 2 }); }

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      function loadPreview() {
        var empId = empSel.value, month = monthInp.value;
        if (!empId || !month) { pvBox.style.display = 'none'; pvMsg.style.display = ''; return; }
        fetch(BASE + '/api/salary.php?preview=1&empId=' + encodeURIComponent(empId) + '&month=' + encodeURIComponent(month), { credentials: 'same-origin' })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (!res.ok) { pvBox.style.display = 'none'; pvMsg.style.display = ''; pvMsg.textContent = res.data.error || 'Could not compute preview.'; return; }
            var p = res.data.preview;
            document.getElementById('pvDays').textContent = p.presentDays + ' / ' + p.absentDays;
            document.getElementById('pvOt').textContent = p.otHours + ' hrs';
            document.getElementById('pvBasic').textContent = inr(p.basic);
            document.getElementById('pvOtAmt').textContent = inr(p.otAmount);
            document.getElementById('pvDed').textContent = '-' + inr(p.deductions);
            document.getElementById('pvAdv').textContent = '-' + inr(p.advanceDeducted);
            document.getElementById('pvNet').textContent = inr(p.netPay);
            pvBox.style.display = '';
            pvMsg.style.display = 'none';
          })
          .catch(function () { pvBox.style.display = 'none'; pvMsg.style.display = ''; pvMsg.textContent = 'Could not compute preview.'; });
      }
      empSel.addEventListener('change', loadPreview);
      monthInp.addEventListener('change', loadPreview);
      loadPreview();

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var payload = { empId: fd.get('empId') || '', month: fd.get('month') || '' };

        submitBtn.disabled = true;
        var url = BASE + '/api/salary.php' + (isEdit ? '?id=' + encodeURIComponent(slipId) : '');
        var method = isEdit ? 'PUT' : 'POST';

        fetch(url, {
          method: method,
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = '<?= h(url('salary')) ?>';
            } else {
              submitBtn.disabled = false;
              showError(res.data.error || 'Could not save the salary slip.');
            }
          })
          .catch(function () {
            submitBtn.disabled = false;
            showError('Could not save the salary slip. Please check your connection and try again.');
          });
      });
    })();
    </script>
<?php layout_end();
