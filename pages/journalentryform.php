<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();
require_once __DIR__ . '/../includes/modules/accounts.php';
$c = current_company();
$heads = accounts_heads();
$jid = get('id');
$je = $jid !== '' ? db_find('journalEntries', $jid) : null;
if ($jid !== '' && (!$je || ($je['companyId'] ?? '') !== $c['id'])) { flash_error('Journal entry not found'); redirect(url('ledger')); }
if ($je && !empty($je['refType'])) { flash_error('This entry was posted automatically from ' . $je['refType'] . ' ' . ($je['refId'] ?? '') . ' and cannot be edited here.'); redirect(url('ledger')); }
$v = $je
    ? ['date' => $je['date'] ?? today(), 'account' => $je['accountId'] ?? '', 'drcr' => ($je['drCr'] ?? '') === 'credit' ? 'credit' : 'debit', 'amount' => (string)($je['amount'] ?? ''), 'narr' => (string)($je['narration'] ?? '')]
    : ['date' => today(), 'account' => '', 'drcr' => 'debit', 'amount' => '', 'narr' => ''];
layout_start('journalentryform');
?>
    <div class="page-head"><div><h3><?= $je ? 'Edit Journal Entry' : 'New Journal Entry' ?></h3><div class="desc"><?= h($c['name']) ?></div></div></div>
    <div id="jeFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <form class="card-pp" id="jeForm"><?php if ($je): ?><input type="hidden" name="id" value="<?= h($je['id']) ?>"><?php endif; ?>
    <div class="row g-3">
      <div class="col-6"><label class="form-label">DATE</label><input type="date" class="form-control" name="jeDate" value="<?= h($v['date']) ?>"></div>
      <div class="col-6"><label class="form-label">ACCOUNT *</label><select class="form-select" name="jeAccount"><?php foreach ($heads as $hd): ?><option value="<?= h($hd['id']) ?>" <?= $hd['id'] === $v['account'] ? 'selected' : '' ?>><?= h($hd['name']) ?> (<?= h($hd['type']) ?>)</option><?php endforeach; ?></select></div>
      <div class="col-6"><label class="form-label">TYPE *</label><select class="form-select" name="jeDrCr"><option value="debit" <?= $v['drcr'] === 'debit' ? 'selected' : '' ?>>Debit</option><option value="credit" <?= $v['drcr'] === 'credit' ? 'selected' : '' ?>>Credit</option></select></div>
      <div class="col-6"><label class="form-label">AMOUNT (₹) *</label><input type="number" step="any" class="form-control" name="jeAmount" value="<?= h($v['amount']) ?>"></div>
      <div class="col-12"><label class="form-label">NARRATION</label><input class="form-control" name="jeNarration" maxlength="500" value="<?= h($v['narr']) ?>" placeholder="e.g. Cash paid for tool purchase"></div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $je ? 'Save Changes' : 'Post Entry' ?></button>
        <a class="btn-soft" href="<?= h(url('ledger')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('jeForm');
      var errBox = document.getElementById('jeFormError');
      var editId = <?= json_encode($je ? $je['id'] : null) ?>;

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
          jeDate: fd.get('jeDate') || '',
          jeAccount: fd.get('jeAccount') || '',
          jeDrCr: fd.get('jeDrCr') || '',
          jeAmount: fd.get('jeAmount') || '',
          jeNarration: fd.get('jeNarration') || ''
        };

        var url = BASE + '/api/journalentries.php' + (editId ? '?id=' + encodeURIComponent(editId) : '');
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
              showError(res.data.error || 'Could not save the journal entry.');
            }
          })
          .catch(function () { showError('Could not save the journal entry. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
