<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();
$back = url('attendance', ['tab' => 'advances']);
$advId = get('repayAdvanceId') ?: get('id');
$a = db_find('advances', $advId);
if (!$a || ($a['companyId'] ?? '') !== $co['id']) {
    flash_error('Advance not found.');
    redirect($back);
}

$balance = ($a['amount'] ?? 0) - ($a['repaidAmount'] ?? 0);
layout_start('repayadvanceform');
?>
    <div class="page-head"><div><h3>Record Repayment</h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp">
    <form id="repayForm">
      <div id="repayFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3">
    <div class="col-12" style="font-size:12.5px;color:var(--pp-stone-500)">Outstanding balance: <b><?= h(inr($balance)) ?></b></div>
    <div class="col-12"><label class="form-label">REPAYMENT AMOUNT (₹)</label><input type="number" class="form-control" name="amount" value="<?= h(hrms_n($balance)) ?>"></div>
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
      var form = document.getElementById('repayForm');
      var errBox = document.getElementById('repayFormError');
      var advanceId = <?= json_encode($a['id']) ?>;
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
        var payload = { id: advanceId, action: 'repay', amount: fd.get('amount') || '' };

        submitBtn.disabled = true;
        fetch(BASE + '/api/advances.php?action=repay&id=' + encodeURIComponent(advanceId), {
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
              showError(res.data.error || 'Could not record the repayment.');
            }
          })
          .catch(function () {
            submitBtn.disabled = false;
            showError('Could not record the repayment. Please check your connection and try again.');
          });
      });
    })();
    </script>
<?php layout_end();
