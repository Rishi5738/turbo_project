<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$reqVendorId = get('vendorId');

$vendorDues = [];
foreach (db_scoped('vendors') as $vd) {
    $due = round((float)($vd['outstanding'] ?? 0), 2);
    if ($due > 0.005) $vendorDues[$vd['id']] = ['vendor' => $vd, 'due' => $due];
}

$selectedVendorId = ($reqVendorId !== '' && isset($vendorDues[$reqVendorId])) ? $reqVendorId
    : (count($vendorDues) === 1 ? array_key_first($vendorDues) : '');

layout_start('vendorpaymentform');
?>
    <div class="page-head"><div><h3>Record Vendor Payment</h3><div class="desc"><?= h($co['name']) ?> &middot; payment made to a vendor against their opening balance</div></div></div>
    <div class="card-pp">
      <div id="vpayFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <form method="post" id="vpayForm">
        <div class="row g-3">
          <div class="col-12"><label class="form-label">SELECT VENDOR *</label>
            <select class="form-select" name="vendorId" id="vendorSelect">
              <option value="" disabled <?= $selectedVendorId === '' ? 'selected' : '' ?>>Select Vendor...</option>
<?php foreach ($vendorDues as $vid => $vd): ?>
              <option value="<?= h($vid) ?>" data-due="<?= h($vd['due']) ?>"<?= $selectedVendorId === $vid ? ' selected' : '' ?>><?= h($vd['vendor']['name'] ?? '') ?> — Balance <?= h(inr($vd['due'])) ?></option>
<?php endforeach; if (!$vendorDues): ?>
              <option value="">No vendors with an outstanding balance</option>
<?php endif; ?>
            </select>
          </div>
          <div class="col-md-6 col-12"><label class="form-label">AMOUNT (₹) *</label><input type="number" class="form-control" name="amount" id="vpayAmount" step="any" placeholder="Enter amount" value="<?= $selectedVendorId !== '' ? h($vendorDues[$selectedVendorId]['due']) : '' ?>"></div>
          <div class="col-md-6 col-12"><label class="form-label">MODE</label><select class="form-select" name="mode"><?= options_html(['NEFT', 'UPI', 'Cash', 'Cheque'], 'NEFT') ?></select></div>
          <div class="col-12"><label class="form-label">REFERENCE NO.</label><input class="form-control" name="refNo" placeholder="Transaction reference"></div>
          <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Payment Proof</div></div>
          <div class="col-12">
            <input type="file" class="form-control" name="proof" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.doc,.docx,.xls,.xlsx,.csv,.txt,.ppt,.pptx,.zip" multiple data-filepicker data-max-bytes="2097152">
            <div class="mt-1" style="font-size:11.5px;color:var(--pp-stone-400)">PDF, JPG, PNG or other common document formats. Max 2 MB per file.</div>
          </div>
        </div>
        <div class="d-flex gap-2 mt-4">
          <button class="btn btn-pp" type="submit" id="vpaySubmitBtn"<?= !$vendorDues ? ' disabled' : '' ?>>Record Payment</button>
          <a class="btn-soft" href="<?= h(url('vendorpayments')) ?>" style="text-decoration:none">Cancel</a>
        </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('vpayForm');
      var errBox = document.getElementById('vpayFormError');
      var vendorSelect = document.getElementById('vendorSelect');
      var amtInput = document.getElementById('vpayAmount');

      if (vendorSelect) {
        vendorSelect.addEventListener('change', function () {
          var opt = vendorSelect.options[vendorSelect.selectedIndex];
          var due = opt ? parseFloat(opt.dataset.due) : NaN;
          if (!isNaN(due)) amtInput.value = due;
        });
      }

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
        var payload = {
          vendorId: fd.get('vendorId') || '',
          amount: fd.get('amount') || '',
          mode: fd.get('mode') || '',
          refNo: fd.get('refNo') || ''
        };
        var submitBtn = document.getElementById('vpaySubmitBtn');
        submitBtn.disabled = true;

        var proofInput = form.querySelector('input[name="proof"]');
        var proofFiles = proofInput && proofInput.files ? Array.prototype.slice.call(proofInput.files) : [];

        Promise.all(proofFiles.map(function (f) {
          return readFileAsDataUrl(f).then(function (dataUrl) {
            return { name: f.name, type: f.type || 'application/octet-stream', size: f.size, dataUrl: dataUrl };
          });
        })).then(function (newProofFiles) {
          payload.newProofFiles = newProofFiles;
        }).then(function () {
          return fetch(BASE + '/api/vendorpayments.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
            body: JSON.stringify(payload)
          });
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = '<?= url('vendorpayments') ?>';
            } else {
              submitBtn.disabled = false;
              showError(res.data.error || 'Could not save the vendor payment.');
            }
          })
          .catch(function (err) {
            submitBtn.disabled = false;
            showError((err && err.message) || 'Could not save the vendor payment. Please check your connection and try again.');
          });
      });
    })();
    </script>
<?php layout_end();
