<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();

$editId = get('id');
$edit = null;
if ($editId !== '') {
    $edit = db_find('shiftPatterns', $editId);
    if (!$edit || ($edit['companyId'] ?? '') !== $co['id']) { flash_error('Shift pattern not found'); redirect(url('shifts')); }
}

$v = $edit
    ? ['name' => $edit['name'] ?? '', 'start' => $edit['startTime'] ?? '08:00', 'end' => $edit['endTime'] ?? '20:00', 'hours' => (string)($edit['hours'] ?? '12'), 'otMultiplier' => (string)($edit['otMultiplier'] ?? '0')]
    : ['name' => '', 'start' => '08:00', 'end' => '20:00', 'hours' => '12', 'otMultiplier' => '0'];

layout_start('shiftform');
?>
    <div class="page-head"><div><h3><?= $edit ? 'Edit Shift Pattern' : 'Add Shift Pattern' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp">
    <form id="shiftForm">
      <div id="shiftFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <div class="row g-3">
      <div class="col-12"><label class="form-label">SHIFT NAME</label><input class="form-control" name="name" placeholder="e.g. General 12hr" value="<?= h($v['name']) ?>"></div>
      <div class="col-6"><label class="form-label">START TIME</label><input type="time" class="form-control" name="start" value="<?= h($v['start']) ?>"></div>
      <div class="col-6"><label class="form-label">END TIME</label><input type="time" class="form-control" name="end" value="<?= h($v['end']) ?>"></div>
      <div class="col-6"><label class="form-label">DURATION (hrs)</label><input type="number" class="form-control" name="hours" value="<?= h($v['hours']) ?>"></div>
      <div class="col-6"><label class="form-label">OT MULTIPLIER (optional)</label><input type="number" step="0.1" class="form-control" name="otMultiplier" value="<?= h($v['otMultiplier']) ?>" placeholder="0 = use company default"></div>
    </div>
      <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:4px"><i class="fa-solid fa-circle-info me-1"></i>Work beyond this shift's Duration auto-converts to OT. Leave OT Multiplier at 0 to use the company-wide OT Policy's multiplier instead of a rate specific to this shift.</div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $edit ? 'Save Changes' : 'Add Shift' ?></button>
        <a class="btn-soft" href="<?= h(url('shifts')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('shiftForm');
      var errBox = document.getElementById('shiftFormError');
      var isEdit = <?= json_encode((bool)$edit) ?>;
      var shiftId = <?= json_encode($edit['id'] ?? '') ?>;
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
        var payload = { name: fd.get('name') || '', start: fd.get('start') || '', end: fd.get('end') || '', hours: fd.get('hours') || '', otMultiplier: fd.get('otMultiplier') || '0' };

        submitBtn.disabled = true;
        var url = BASE + '/api/shifts.php' + (isEdit ? '?id=' + encodeURIComponent(shiftId) : '');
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
              window.location.href = '<?= h(url('shifts')) ?>';
            } else {
              submitBtn.disabled = false;
              showError(res.data.error || 'Could not save the shift pattern.');
            }
          })
          .catch(function () {
            submitBtn.disabled = false;
            showError('Could not save the shift pattern. Please check your connection and try again.');
          });
      });
    })();
    </script>
<?php layout_end();
