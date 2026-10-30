<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_login();

$id = stock_req_id('assetEditId');
$a = null;
if ($id !== '') {
    $a = stock_own('assets', $id);
    if (!$a) {
        flash_error('Asset not found');
        redirect(url('assets'));
    }
}
// coming from the detail page (legacy detailBackView) => return there after save / cancel
$fromDetail = $a && get('from') === 'detail';
$backUrl = $fromDetail ? url('assetdetail', ['id' => $a['id']]) : url('assets');
$co = current_company();
$cats = db_all('assetCategories');
$emps = array_values(array_filter(db_scoped('employees'), fn($e) => ($e['status'] ?? '') === 'active'));

$val = function (string $k, $def) use ($a) {
    return $a[$k] ?? $def;
};
$curCat = $val('categoryId', '');
$curShop = $val('shop', '');
$curStatus = $val('status', 'active');
$curEmp = $val('assignedTo', '');
$attachments = $a['attachments'] ?? [];
// machine bill copies are stored as normal attachments tagged 'bill', kept separate from the
// generic attachments list below (and shown in their own dedicated upload field). Multiple bill
// copies are supported, same as the generic attachments list.
$billCopyIdxs = [];
foreach ($attachments as $idx => $f) {
    if (($f['tag'] ?? '') === 'bill') $billCopyIdxs[] = $idx;
}
$otherAttachments = array_filter($attachments, fn($i) => !in_array($i, $billCopyIdxs, true), ARRAY_FILTER_USE_KEY);

layout_start('assetform');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" href="<?= h($backUrl) ?>" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3><?= $a ? 'Edit Asset' : 'New Asset' ?></h3><div class="desc"><?= h($co['name']) ?></div></div>
      </div>
    </div>
    <div class="card-pp">
      <form method="post" id="assetForm">
      <?= csrf_field() ?>
      <div id="assetFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <div class="row g-3">
      <div class="col-12"><label class="form-label">ASSET NAME *</label><input class="form-control" name="name" value="<?= h($val('name', '')) ?>" placeholder="e.g. CNC-02"></div>
      <div class="col-4"><label class="form-label">CATEGORY</label><select class="form-select" name="categoryId" data-crud="<?= h(url('pooptions')) ?>" data-crud-key="assetcat" data-csrf="<?= h(csrf_token()) ?>" data-quick-placeholder="Add new category"><option value="" disabled hidden<?= $curCat === '' ? ' selected' : '' ?>>Select</option><?php foreach ($cats as $c): ?><option value="<?= h($c['id']) ?>"<?= $curCat === $c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-4"><label class="form-label">SHOP</label><?php $shopList = stock_asset_shops(); if ($curShop !== '' && !in_array($curShop, $shopList, true)) $shopList[] = $curShop; ?><select class="form-select" name="shop" <?= managed_select_attrs('assetShops') ?>><option value="">-</option><?php foreach ($shopList as $s): ?><option<?= $curShop === $s ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select></div>
      <div class="col-4"><label class="form-label">LOCATION</label><input class="form-control" name="location" value="<?= h($val('location', '')) ?>" placeholder="e.g. Bay 3"></div>
      <div class="col-4"><label class="form-label">VALUE (₹)</label><input type="number" step="any" class="form-control" name="value" value="<?= h($val('value', 100000)) ?>"></div>
      <div class="col-4"><label class="form-label">STATUS</label><select class="form-select" name="status"><option value="active"<?= $curStatus === 'active' ? ' selected' : '' ?>>Active</option><option value="maintenance"<?= $curStatus === 'maintenance' ? ' selected' : '' ?>>Under Maintenance</option><option value="retired"<?= $curStatus === 'retired' ? ' selected' : '' ?>>Retired</option></select></div>
      <div class="col-4"><label class="form-label">ASSIGNED TO</label><select class="form-select" name="assignedTo"><option value="">Unassigned</option><?php foreach ($emps as $e): ?><option value="<?= h($e['id']) ?>"<?= $curEmp === $e['id'] ? ' selected' : '' ?>><?= h($e['name']) ?></option><?php endforeach; ?></select></div>

      <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Important Dates</div></div>
      <div class="col-4"><label class="form-label">PURCHASE DATE</label><input type="date" class="form-control" name="purchaseDate" value="<?= h($val('purchaseDate', today())) ?>"></div>
      <div class="col-4"><label class="form-label">WARRANTY EXPIRY</label><input type="date" class="form-control" name="warrantyExpiry" value="<?= h($val('warrantyExpiry', '')) ?>"></div>
      <div class="col-4"><label class="form-label">AMC / SERVICE DUE DATE</label><input type="date" class="form-control" name="amcDueDate" value="<?= h($val('amcDueDate', '')) ?>"></div>

      <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Machine Bill Copy</div></div>
      <div class="col-12">
        <input type="file" class="form-control" name="billCopy" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp" multiple data-filepicker data-max-bytes="2097152">
        <div class="mt-2" style="font-size:11.5px;color:var(--pp-stone-400)" id="assetBillCopyExisting">
<?php if ($billCopyIdxs): foreach ($billCopyIdxs as $idx): $f = $attachments[$idx]; ?>
          <div class="d-flex justify-content-between align-items-center py-1" style="border-bottom:1px solid var(--pp-stone-100)">
            <div style="font-size:12px"><i class="fa-solid fa-file-invoice me-1" style="color:var(--pp-stone-400)"></i><?php if ($a): $pvU = url('assetdetail', ['id' => $a['id'], 'file' => $idx, 'mode' => 'preview']); ?><a href="<?= h($pvU) ?>" data-preview="<?= h($pvU) ?>" data-download="<?= h(url('assetdetail', ['id' => $a['id'], 'file' => $idx, 'mode' => 'download'])) ?>" data-name="<?= h($f['name'] ?? '') ?>" style="color:inherit"><?= h($f['name'] ?? '') ?></a><?php else: ?><?= h($f['name'] ?? '') ?><?php endif; ?> <span style="color:var(--pp-stone-400)">(<?= h(stock_file_size_label($f['size'] ?? 0)) ?>)</span></div>
            <label style="font-size:12px;cursor:pointer"><input type="checkbox" class="asset-remove-att" name="remove[]" value="<?= (int)$idx ?>"> Remove</label>
          </div>
<?php endforeach; endif; ?>
          <div class="mt-1">PDF or photo of the purchase / machine bill. Max 2 MB per file.</div>
        </div>
      </div>

      <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Attachments (Warranty Card, Photos etc.)</div></div>
      <div class="col-12">
        <input type="file" class="form-control" name="attachments[]" multiple data-filepicker data-max-bytes="2097152">
        <div class="mt-2" style="font-size:11.5px;color:var(--pp-stone-400)" id="assetExistingFiles">
<?php if ($otherAttachments): foreach ($otherAttachments as $idx => $f): ?>
          <div class="d-flex justify-content-between align-items-center py-1" style="border-bottom:1px solid var(--pp-stone-100)">
            <div style="font-size:12px"><i class="fa-solid fa-paperclip me-1" style="color:var(--pp-stone-400)"></i><?php if ($a): $pvU = url('assetdetail', ['id' => $a['id'], 'file' => $idx, 'mode' => 'preview']); ?><a href="<?= h($pvU) ?>" data-preview="<?= h($pvU) ?>" data-download="<?= h(url('assetdetail', ['id' => $a['id'], 'file' => $idx, 'mode' => 'download'])) ?>" data-name="<?= h($f['name'] ?? '') ?>" style="color:inherit"><?= h($f['name'] ?? '') ?></a><?php else: ?><?= h($f['name'] ?? '') ?><?php endif; ?> <span style="color:var(--pp-stone-400)">(<?= h(stock_file_size_label($f['size'] ?? 0)) ?>)</span></div>
            <label style="font-size:12px;cursor:pointer"><input type="checkbox" class="asset-remove-att" name="remove[]" value="<?= (int)$idx ?>"> Remove</label>
          </div>
<?php endforeach; else: ?>No files attached yet<?php endif; ?>
          <div class="mt-1">Max 2 MB per file. Allowed: PDF, images, Office documents, CSV, TXT, ZIP.</div>
        </div>
      </div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $a ? 'Save Asset' : 'Add Asset' ?></button>
        <a class="btn-soft" href="<?= h($backUrl) ?>" style="text-decoration:none">Cancel</a>
      </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('assetForm');
      var errBox = document.getElementById('assetFormError');
      var isEdit = <?= json_encode((bool)$a) ?>;
      var assetId = <?= json_encode($a['id'] ?? '') ?>;
      var attachmentCount = <?= json_encode(count($attachments)) ?>;
      var submitBtn = form.querySelector('button[type=submit]');

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      function readFileAsDataUrl(file) {
        return new Promise(function (resolve, reject) {
          var reader = new FileReader();
          reader.onload = function () { resolve(reader.result); };
          reader.onerror = function () { reject(new Error('Could not read file "' + file.name + '"')); };
          reader.readAsDataURL(file);
        });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';

        var fd = new FormData(form);
        var fileInput = form.querySelector('input[name="attachments[]"]');
        var files = fileInput && fileInput.files ? Array.prototype.slice.call(fileInput.files) : [];
        var billInput = form.querySelector('input[name="billCopy"]');
        var billFiles = billInput && billInput.files ? Array.prototype.slice.call(billInput.files) : [];
        var keep = [];
        for (var i = 0; i < attachmentCount; i++) keep.push(i);
        form.querySelectorAll('.asset-remove-att:checked').forEach(function (cb) {
          var v = parseInt(cb.value, 10);
          keep = keep.filter(function (x) { return x !== v; });
        });

        submitBtn.disabled = true;

        Promise.all(files.map(function (f) {
          return readFileAsDataUrl(f).then(function (dataUrl) {
            return { name: f.name, type: f.type || 'application/octet-stream', size: f.size, dataUrl: dataUrl };
          });
        }).concat(billFiles.map(function (f) {
          return readFileAsDataUrl(f).then(function (dataUrl) {
            return { name: f.name, type: f.type || 'application/octet-stream', size: f.size, dataUrl: dataUrl, tag: 'bill' };
          });
        }))).then(function (newAttachments) {
          var payload = {
            name: fd.get('name') || '',
            categoryId: fd.get('categoryId') || '',
            shop: fd.get('shop') || '',
            location: fd.get('location') || '',
            value: fd.get('value') || '',
            status: fd.get('status') || '',
            assignedTo: fd.get('assignedTo') || '',
            purchaseDate: fd.get('purchaseDate') || '',
            warrantyExpiry: fd.get('warrantyExpiry') || '',
            amcDueDate: fd.get('amcDueDate') || '',
            keepAttachments: keep,
            newAttachments: newAttachments
          };

          var url = BASE + '/api/assets.php' + (isEdit ? '?id=' + encodeURIComponent(assetId) : '');
          var method = isEdit ? 'PUT' : 'POST';

          return fetch(url, {
            method: method,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
            body: JSON.stringify(payload)
          })
            .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
            .then(function (res) {
              if (res.ok) {
                window.location.href = '<?= h($backUrl) ?>';
              } else {
                submitBtn.disabled = false;
                showError(res.data.error || 'Could not save the asset.');
              }
            });
        }).catch(function (err) {
          submitBtn.disabled = false;
          showError((err && err.message) || 'Could not save the asset. Please check your connection and try again.');
        });
      });
    })();
    </script>
<?php layout_end();
