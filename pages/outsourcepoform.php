<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$scoped = db_scoped('vendors');
$recycle = array_values(array_filter($scoped, fn($v) => str_contains(strtolower((string)($v['material'] ?? '')), 'recycl')));
$vends = $recycle ?: $scoped;
$form = ['vendorId' => '', 'qty' => 500, 'rate' => 35];

layout_start('outsourcepo');
?>
    <div class="page-head"><div><h3>New Outsource Recycle PO</h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" id="opoForm" class="card-pp">
      <?= csrf_field() ?>
      <div id="opoFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">RECYCLE VENDOR</label><select class="form-select" name="opoVendor">
          <?php if (!$vends): ?><option value="">No vendors available</option><?php endif; ?>
          <?php foreach ($vends as $v): ?><option value="<?= h($v['id']) ?>" <?= $form['vendorId'] === $v['id'] ? 'selected' : '' ?>><?= h($v['name'] ?? '') ?></option><?php endforeach; ?>
        </select></div>
        <div class="col-6"><label class="form-label">QTY SENT (Kg)</label><input type="number" step="any" class="form-control" name="opoQty" value="<?= h($form['qty']) ?>"></div>
        <div class="col-6"><label class="form-label">RATE (₹/Kg)</label><input type="number" step="any" class="form-control" name="opoRate" value="<?= h($form['rate']) ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Create Outsource PO</button>
        <a class="btn-soft" href="<?= h(url('outsourcepo')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('opoForm');
      var errBox = document.getElementById('opoFormError');

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var payload = {};
        fd.forEach(function (v, k) { payload[k] = v; });

        fetch(BASE + '/api/outsourcepo.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = '<?= url('outsourcepo') ?>';
            } else {
              showError(res.data.error || 'Could not save the outsource PO.');
            }
          })
          .catch(function () { showError('Could not save the outsource PO. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
