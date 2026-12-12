<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_login();

$listUrl = url('materials');
$id = stock_req_id('id');
$r = null;
if ($id !== '') {
    $r = stock_own('rawMaterials', $id);
    if (!$r) {
        flash_error('Material not found');
        redirect($listUrl);
    }
}

$val = function (string $k, $def) use ($r) {
    return $r[$k] ?? $def;
};
$highStored = $r && !empty($r['highStockLevel']) ? $r['highStockLevel'] : '';
$currentUnit = (string)$val('unit', 'Kg');
$unitOptions = stock_unit_options();
if ($currentUnit !== '' && !in_array($currentUnit, $unitOptions, true)) $unitOptions[] = $currentUnit;

layout_start('materialform');
?>
    <div class="page-head"><div><h3><?= $r ? 'Edit Material' : 'Add Material' ?></h3><div class="desc"><?= h(current_company()['name']) ?></div></div></div>
    <div class="card-pp">
      <form method="post" id="matForm" action="<?= h(self_url()) ?>">
      <?= csrf_field() ?>
      <div id="matFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <div class="row g-3">
      <div class="col-12"><label class="form-label">MATERIAL NAME *</label><input class="form-control" name="name" maxlength="150" value="<?= h($val('name', '')) ?>" placeholder="e.g. MS Round Bar 20mm" required></div>
      <div class="col-4"><label class="form-label">UNIT *</label><select class="form-select" name="unit" <?= managed_select_attrs('materialUnits') ?>><?= options_html($unitOptions, $currentUnit) ?></select></div>
      <div class="col-4"><label class="form-label">CURRENT STOCK *</label><input type="number" step="any" class="form-control" name="currentStock" value="<?= h($val('currentStock', '')) ?>" placeholder="0"></div>
      <div class="col-4"><label class="form-label">LOW STOCK LEVEL *</label><input type="number" step="any" class="form-control" name="reorderLevel" value="<?= h($val('reorderLevel', '')) ?>" placeholder="0" title="Alert when stock falls at/below this level"></div>
      <input type="hidden" name="dailyAvg" value="<?= h($val('dailyAvg', 0) ?: 0) ?>">
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Material</button>
        <a class="btn-soft" href="<?= h($listUrl) ?>" style="text-decoration:none">Cancel</a>
      </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('matForm');
      var errBox = document.getElementById('matFormError');
      var isEdit = <?= json_encode((bool)$r) ?>;
      var matId = <?= json_encode($r['id'] ?? '') ?>;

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

        if (!payload.name || !payload.name.trim()) {
          showError('Please enter a material name.');
          return;
        }

        var url = BASE + '/api/rawmaterials.php' + (isEdit ? '?id=' + encodeURIComponent(matId) : '');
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
              window.location.href = '<?= url('materials') ?>';
            } else {
              showError(res.data.error || 'Could not save the material.');
            }
          })
          .catch(function () { showError('Could not save the material. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
