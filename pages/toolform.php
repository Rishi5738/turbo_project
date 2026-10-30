<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_login();

$listUrl = url('inventory', ['tab' => 'tools']);
$id = stock_req_id('toolEditId');
$t = null;
if ($id !== '') {
    $t = stock_own('tools', $id);
    if (!$t) {
        flash_error('Tool not found');
        redirect($listUrl);
    }
}

$val = function (string $k, $def) use ($t) {
    return $t[$k] ?? $def;
};
$cat = $val('category', '');
$mt = $t ? ($t['machineType'] ?? '') : 'General';

layout_start('toolform');
?>
    <div class="page-head"><div><h3><?= $t ? 'Edit Tool' : 'Add Tool' ?></h3><div class="desc"><?= h(current_company()['name']) ?></div></div></div>
    <div class="card-pp">
      <form method="post" id="toolForm" action="<?= h(self_url()) ?>">
      <?= csrf_field() ?>
      <div id="toolFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <div class="row g-3">
      <div class="col-6"><label class="form-label">TOOL NAME *</label><input class="form-control" name="name" value="<?= h($val('name', '')) ?>" placeholder="e.g. Carbide Insert CNMG120408"></div>
      <div class="col-3"><label class="form-label">CATEGORY</label>
        <select class="form-select" name="category" id="catSelect">
          <?php foreach (STOCK_TOOL_CATEGORIES as $c): ?>
            <option value="<?= h($c) ?>"<?= ($cat === $c || ($c === 'Other' && !in_array($cat, STOCK_TOOL_CATEGORIES, true) && $cat !== 'Others')) ? ' selected' : '' ?>><?= h($c) ?></option>
          <?php endforeach; ?>
          <option value="Others"<?= ($cat === 'Others') ? ' selected' : '' ?>>Others</option>
        </select>
      </div>
      <div class="col-3" id="customCatWrap" style="display:none">
        <label class="form-label">CUSTOM CATEGORY *</label>
        <input class="form-control" name="customCategory" id="customCatInput" placeholder="Enter custom category" value="<?= (!in_array($cat, STOCK_TOOL_CATEGORIES, true) && $cat !== 'Other' && $cat !== 'Others') ? h($cat) : '' ?>">
      </div>
      <div class="col-3"><label class="form-label">MACHINE TYPE</label><select class="form-select" name="machineType"><option value="CNC"<?= $mt === 'CNC' ? ' selected' : '' ?>>CNC</option><option value="VMC"<?= $mt === 'VMC' ? ' selected' : '' ?>>VMC</option><option value="General"<?= ($mt === 'General' || $mt === '') ? ' selected' : '' ?>>General</option></select></div>
      <div class="col-3"><label class="form-label">UNIT</label><input class="form-control" name="unit" value="<?= h($val('unit', 'Pcs')) ?>"></div>
      <div class="col-3"><label class="form-label">CURRENT STOCK *</label><input type="number" step="any" class="form-control" name="currentStock" value="<?= h($val('currentStock', 0)) ?>"></div>
      <div class="col-3"><label class="form-label">LOW STOCK LEVEL *</label><input type="number" step="any" class="form-control" name="lowStockLevel" value="<?= h($val('lowStockLevel', 0)) ?>"></div>
      <div class="col-3"><label class="form-label">HIGH STOCK LEVEL</label><input type="number" step="any" class="form-control" name="highStockLevel" value="<?= h($val('highStockLevel', '')) ?>"></div>
      <div class="col-6"><label class="form-label">RATED LIFE (Hours)</label><input type="number" step="any" class="form-control" name="ratedLifeHours" value="<?= h($val('ratedLifeHours', '')) ?>" title="Expected tool life before replacement, in hours"></div>
      <div class="col-6"><label class="form-label">USED LIFE (Hours)</label><input type="number" step="any" class="form-control" name="usedLifeHours" value="<?= h($val('usedLifeHours', 0)) ?>"></div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Tool</button>
        <a class="btn-soft" href="<?= h($listUrl) ?>" style="text-decoration:none">Cancel</a>
      </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('toolForm');
      var errBox = document.getElementById('toolFormError');
      var isEdit = <?= json_encode((bool)$t) ?>;
      var toolId = <?= json_encode($t['id'] ?? '') ?>;
      var catSelect = document.getElementById('catSelect');
      var customCatWrap = document.getElementById('customCatWrap');
      var customCatInput = document.getElementById('customCatInput');

      function syncCategory() {
        var val = (catSelect.value || '').toLowerCase();
        if (val === 'other' || val === 'others') {
          customCatWrap.style.display = '';
          customCatInput.required = true;
        } else {
          customCatWrap.style.display = 'none';
          customCatInput.required = false;
        }
      }
      if (catSelect) {
        catSelect.addEventListener('change', function () {
          syncCategory();
          if (customCatWrap.style.display !== 'none') customCatInput.focus();
        });
        syncCategory();
      }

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

        var url = BASE + '/api/tools.php' + (isEdit ? '?id=' + encodeURIComponent(toolId) : '');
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
              window.location.href = '<?= url('inventory', ['tab' => 'tools']) ?>';
            } else {
              showError(res.data.error || 'Could not save the tool.');
            }
          })
          .catch(function () { showError('Could not save the tool. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
