<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_login();

$listUrl = url('inventory', ['tab' => 'finished']);
$id = stock_req_id('fiEditId');
$f = null;
if ($id !== '') {
    $f = stock_own('finishedInventory', $id);
    if (!$f) {
        flash_error('Product not found');
        redirect($listUrl);
    }
}

$val = function (string $k, $def) use ($f) {
    return $f[$k] ?? $def;
};
$currentUnit = (string)$val('unit', 'Pcs');
$unitOptions = stock_unit_options();
if ($currentUnit !== '' && !in_array($currentUnit, $unitOptions, true)) $unitOptions[] = $currentUnit;

layout_start('finishedform');
?>
    <div class="page-head"><div><h3><?= $f ? 'Edit Finished Product' : 'Add Finished Product' ?></h3><div class="desc"><?= h(current_company()['name']) ?></div></div></div>
    <div class="card-pp">
      <form method="post" id="fiForm" action="<?= h(self_url()) ?>">
      <?= csrf_field() ?>
      <div id="fiFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <div class="row g-3">
      <div class="col-8"><label class="form-label">PRODUCT NAME *</label><input class="form-control" name="name" value="<?= h($val('name', '')) ?>"></div>
      <div class="col-4"><label class="form-label">UNIT *</label><select class="form-select" name="unit" <?= managed_select_attrs('materialUnits') ?>><?= options_html($unitOptions, $currentUnit) ?></select></div>
      <div class="col-4"><label class="form-label">CURRENT STOCK *</label><input type="number" step="any" class="form-control" name="currentStock" value="<?= h($val('currentStock', 0)) ?>"></div>
      <div class="col-4"><label class="form-label">LOW STOCK LEVEL</label><input type="number" step="any" class="form-control" name="lowStockLevel" value="<?= h($val('lowStockLevel', '')) ?>"></div>
      <div class="col-4"><label class="form-label">HIGH STOCK LEVEL</label><input type="number" step="any" class="form-control" name="highStockLevel" value="<?= h($val('highStockLevel', '')) ?>"></div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Product</button>
        <a class="btn-soft" href="<?= h($listUrl) ?>" style="text-decoration:none">Cancel</a>
      </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('fiForm');
      var errBox = document.getElementById('fiFormError');
      var isEdit = <?= json_encode((bool)$f) ?>;
      var fiId = <?= json_encode($f['id'] ?? '') ?>;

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

        var url = BASE + '/api/finishedinventory.php' + (isEdit ? '?id=' + encodeURIComponent(fiId) : '');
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
              window.location.href = '<?= url('inventory', ['tab' => 'finished']) ?>';
            } else {
              showError(res.data.error || 'Could not save the finished product.');
            }
          })
          .catch(function () { showError('Could not save the finished product. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
