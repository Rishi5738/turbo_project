<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_login();

$co = current_company();
$type = get('remFormType') === 'creditor' ? 'creditor' : 'debtor';
$partyId = get('remFormPartyId');
$amount = get('remFormAmount');
$returnView = billing_back_view('reminders', get('remFormReturnView'));
$party = $type === 'debtor' ? db_find('customers', $partyId) : db_find('vendors', $partyId);

// Party must exist (and, for customers, belong to the active company)
if (!$party || ($type === 'debtor' && ($party['companyId'] ?? null) !== $co['id'])) {
    flash_error(($type === 'debtor' ? 'Customer' : 'Vendor') . ' not found');
    redirect(url($returnView));
}
$remDate = today(); $remAmount = $amount !== '' ? $amount : '0'; $remNote = '';

layout_start($returnView === 'outstanding' ? 'outstanding' : 'reminders');
?>
    <div class="page-head"><div><h3>Log Reminder</h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp">
      <div id="remFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <form method="post" id="remForm">
        <input type="hidden" name="remFormType" value="<?= h($type) ?>">
        <input type="hidden" name="remFormPartyId" value="<?= h($partyId) ?>">
        <input type="hidden" name="remFormAmount" value="<?= h($amount) ?>">
        <input type="hidden" name="remFormReturnView" value="<?= h($returnView) ?>">
        <div class="row g-3">
          <div class="col-12" style="font-size:12.5px;color:var(--pp-stone-500)"><?= $type === 'debtor' ? 'Customer' : 'Vendor' ?>: <b style="color:var(--pp-stone-800)"><?= h($party ? $party['name'] : '-') ?></b></div>
          <div class="col-6"><label class="form-label">REMINDER DATE</label><input type="date" class="form-control" name="remDate" value="<?= h($remDate) ?>"></div>
          <div class="col-6"><label class="form-label">AMOUNT (₹)</label><input type="number" class="form-control" name="remAmount" value="<?= h($remAmount) ?>" step="any"></div>
          <div class="col-12"><label class="form-label">NOTE</label><textarea class="form-control" name="remNote" rows="2" placeholder="e.g. Called and reminded, promised payment by 25th"><?= h($remNote) ?></textarea></div>
        </div>
        <div class="d-flex gap-2 mt-4">
          <button class="btn btn-pp" type="submit">Save Reminder</button>
          <a class="btn-soft" href="<?= h(url($returnView)) ?>" style="text-decoration:none">Cancel</a>
        </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('remForm');
      var errBox = document.getElementById('remFormError');
      var returnUrl = <?= json_encode(url($returnView)) ?>;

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
          remFormType: fd.get('remFormType') || '',
          remFormPartyId: fd.get('remFormPartyId') || '',
          remDate: fd.get('remDate') || '',
          remAmount: fd.get('remAmount') || '',
          remNote: fd.get('remNote') || ''
        };

        fetch(BASE + '/api/reminders.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = returnUrl;
            } else {
              showError(res.data.error || 'Could not save the reminder.');
            }
          })
          .catch(function () { showError('Could not save the reminder. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
