<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/ewaybill.php';
require_login();

$co = current_company();
$id = get('id');
$e = $id !== '' ? ewb_require($id) : null;
if ($e && ewb_status($e) !== 'pending') {
    flash_error('Only a pending e-way bill can be edited. Use Update Vehicle or Cancel on the details page.');
    redirect(url('ewaybilldetail', ['id' => $e['id']]));
}

// Which invoice is this for?
$invId = $e ? ($e['invoiceId'] ?? '') : get('invoiceId');
$inv = $invId !== '' ? db_find('invoices', $invId) : null;
if ($inv && ($inv['companyId'] ?? null) !== $co['id']) $inv = null;
if (!$e && $invId !== '' && !$inv) {
    flash_error('Invoice not found');
    redirect(url('ewaybillform'));
}
if (!$e && $inv) {
    $soId = $inv['soId'] ?? '';
    foreach (db_scoped('ewayBills') as $x) {
        if (in_array(ewb_status($x), ['pending', 'generated'], true)) {
            if (($x['invoiceId'] ?? '') === $inv['id']) {
                flash_error('Invoice ' . $inv['id'] . ' already has an e-way bill (' . $x['id'] . ')');
                redirect(url('ewaybilldetail', ['id' => $x['id']]));
            }
            if ($soId !== '') {
                $xInv = db_find('invoices', $x['invoiceId'] ?? '');
                if ($xInv && ($xInv['soId'] ?? '') === $soId) {
                    flash_error('Sale Order ' . $soId . ' already has an e-way bill (' . $x['id'] . ')');
                    redirect(url('ewaybilldetail', ['id' => $x['id']]));
                }
            }
        }
    }
}

// Form values: invoice/party defaults, overlaid with what is saved.
$rec = $inv ? ewb_prefill($inv, $co) : [];
if ($e) $rec = array_merge($rec, array_filter($e, fn($v) => $v !== '' && $v !== null));

$v = fn($k, $d = '') => (string)($rec[$k] ?? $d);
$stateOpts = fn($sel) => '<option value="">Select state</option>' . implode('', array_map(
    fn($c, $n) => '<option value="' . h($c) . '"' . ((string)$sel === (string)$c ? ' selected' : '') . '>' . h($n) . ' (' . h($c) . ')</option>', array_keys(EWB_STATES), EWB_STATES));
$back = $e ? url('ewaybilldetail', ['id' => $e['id']]) : url('ewaybill');

layout_start('ewaybill');

// ---- Step 1: pick the invoice ----
if (!$inv):
    $open = ewb_open_invoices();
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h(url('ewaybill')) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Create E-Way Bill</h3><div class="desc"><?= h($co['name']) ?> &middot; step 1 of 2 - choose the invoice</div></div>
      </div>
    </div>
    <div class="card-pp">
      <form method="get" action="<?= h(url('ewaybillform')) ?>">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label">INVOICE *</label>
            <select class="form-select" name="invoiceId" data-placeholder="Select invoice">
              <option value="" disabled hidden selected>Select invoice</option>
              <?php foreach ($open as $i): $cu = db_find('customers', $i['customerId'] ?? ''); ?>
                <option value="<?= h($i['id']) ?>"><?= h(($i['billNo'] ?? '') ?: $i['id']) ?> &middot; <?= h($cu['name'] ?? '-') ?> &middot; <?= h(inr($i['total'] ?? 0)) ?> &middot; <?= h(fmt_date($i['date'] ?? '')) ?></option>
              <?php endforeach; ?>
            </select>
            <?php if (!$open): ?><div style="font-size:12px;color:var(--pp-stone-500);margin-top:6px">Every invoice already has an active e-way bill, or no invoice has been generated yet.</div><?php endif; ?>
          </div>
        </div>
        <div class="d-flex gap-2 mt-4">
          <button class="btn btn-pp" type="submit"<?= $open ? '' : ' disabled' ?>>Continue</button>
          <a class="btn-soft" href="<?= h(url('ewaybill')) ?>" style="text-decoration:none">Cancel</a>
        </div>
      </form>
    </div>
<?php layout_end(); exit; endif; ?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h($back) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3><?= $e ? 'Edit E-Way Bill ' . h($e['id']) : 'Create E-Way Bill' ?></h3><div class="desc"><?= h($co['name']) ?> &middot; invoice <?= h(($inv['billNo'] ?? '') ?: $inv['id']) ?></div></div>
      </div>
    </div>
    <div id="ewbFormError" class="pp-flash pp-flash-error" style="display:none;animation:none;margin-bottom:12px"></div>
    <form method="post" id="ewbForm">
      <input type="hidden" name="invoiceId" value="<?= h($inv['id']) ?>">
      <?php if ($e): ?><input type="hidden" name="id" value="<?= h($e['id']) ?>"><?php endif; ?>

      <div class="card-pp">
        <h6><i class="fa-solid fa-file-invoice"></i> Document Details</h6>
        <div class="row g-3">
          <div class="col-4"><label class="form-label">DOCUMENT TYPE *</label><select class="form-select" name="docType"><?= options_html(EWB_DOC_TYPES, $v('docType', 'INV')) ?></select></div>
          <div class="col-4"><label class="form-label">DOCUMENT NO. *</label><input class="form-control mono" name="docNo" maxlength="40" value="<?= h($v('docNo')) ?>"></div>
          <div class="col-4"><label class="form-label">DOCUMENT DATE *</label><input type="date" class="form-control" name="docDate" value="<?= h($v('docDate', today())) ?>"></div>
          <div class="col-4"><label class="form-label">TRANSACTION TYPE</label><input class="form-control" value="Outward" disabled></div>
          <div class="col-4"><label class="form-label">SUB SUPPLY TYPE *</label><select class="form-select" name="subSupplyType"><?= options_html(EWB_SUPPLY_SUBTYPES, $v('subSupplyType', '1')) ?></select></div>
        </div>
      </div>

      <div class="row g-3 mt-0">
        <?php foreach (['from' => ['Bill From / Dispatch From (Supplier)', 'fa-industry'], 'to' => ['Bill To / Ship To (Recipient)', 'fa-user-tie']] as $p => [$title, $ico]): ?>
        <div class="col-lg-6">
          <div class="card-pp h-100">
            <h6><i class="fa-solid <?= $ico ?>"></i> <?= h($title) ?></h6>
            <div class="row g-3">
              <div class="col-8"><label class="form-label">NAME *</label><input class="form-control" name="<?= $p ?>Name" maxlength="150" value="<?= h($v($p . 'Name')) ?>"></div>
              <div class="col-4"><label class="form-label">GSTIN *</label><input class="form-control mono" name="<?= $p ?>Gstin" maxlength="15" placeholder="15 characters, or URP" value="<?= h($v($p . 'Gstin')) ?>"></div>
              <div class="col-12"><label class="form-label">ADDRESS *</label><input class="form-control" name="<?= $p ?>Addr" maxlength="250" value="<?= h($v($p . 'Addr')) ?>"></div>
              <div class="col-4"><label class="form-label">PLACE *</label><input class="form-control" name="<?= $p ?>Place" maxlength="100" placeholder="City / town" value="<?= h($v($p . 'Place')) ?>"></div>
              <div class="col-4"><label class="form-label">PINCODE *</label><input class="form-control mono" name="<?= $p ?>Pincode" maxlength="6" inputmode="numeric" value="<?= h($v($p . 'Pincode')) ?>"></div>
              <div class="col-4"><label class="form-label">STATE *</label><select class="form-select" name="<?= $p ?>State"><?= $stateOpts($v($p . 'State')) ?></select></div>
            </div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <div class="card-pp">
        <h6><i class="fa-solid fa-box"></i> Item Details</h6>
        <div class="row g-3">
          <div class="col-6"><label class="form-label">PRODUCT / DESCRIPTION *</label><input class="form-control" name="itemDesc" maxlength="100" value="<?= h($v('itemDesc')) ?>"></div>
          <div class="col-2"><label class="form-label">HSN CODE *</label><input class="form-control mono" name="hsn" maxlength="8" inputmode="numeric" value="<?= h($v('hsn')) ?>"></div>
          <div class="col-2"><label class="form-label">QUANTITY *</label><input type="number" step="any" min="0" class="form-control" name="qty" value="<?= h($v('qty')) ?>"></div>
          <div class="col-2"><label class="form-label">UNIT *</label><select class="form-select" name="unit"><?= options_html(EWB_UNITS, $v('unit', 'NOS')) ?></select></div>
          <div class="col-4"><label class="form-label">TAXABLE VALUE (₹) *</label><input type="number" step="any" min="0" class="form-control" name="taxableValue" id="ewbTaxable" value="<?= h($v('taxableValue')) ?>"></div>
          <div class="col-4"><label class="form-label">GST RATE (%)</label><input type="number" step="any" min="0" max="100" class="form-control" name="gstRate" id="ewbRate" value="<?= h($v('gstRate')) ?>"></div>
          <div class="col-4"><label class="form-label">TOTAL INVOICE VALUE (₹)</label><input class="form-control mono" id="ewbTotal" disabled value=""><div style="font-size:11px;color:var(--pp-stone-500);margin-top:4px">CGST + SGST when both states match, otherwise IGST.</div></div>
        </div>
      </div>

      <div class="card-pp">
        <h6><i class="fa-solid fa-truck"></i> Transportation Details</h6>
        <div class="row g-3">
          <div class="col-3"><label class="form-label">MODE *</label><select class="form-select" name="transMode"><?= options_html(EWB_MODES_TRANSPORT, $v('transMode', '1')) ?></select></div>
          <div class="col-3"><label class="form-label">APPROX. DISTANCE (KM) *</label><input type="number" step="1" min="0" max="4000" class="form-control" name="distance" value="<?= h($v('distance')) ?>"></div>
          <div class="col-3"><label class="form-label">VEHICLE NO.</label><input class="form-control mono" name="vehicleNo" maxlength="15" placeholder="e.g. TN38AB1234" value="<?= h($v('vehicleNo')) ?>"></div>
          <div class="col-3"><label class="form-label">VEHICLE TYPE</label><select class="form-select" name="vehicleType"><?= options_html(EWB_VEHICLE_TYPES, $v('vehicleType', 'R')) ?></select></div>
          <div class="col-4"><label class="form-label">TRANSPORTER NAME</label><input class="form-control" name="transporterName" maxlength="100" value="<?= h($v('transporterName')) ?>"></div>
          <div class="col-4"><label class="form-label">TRANSPORTER ID (GSTIN)</label><input class="form-control mono" name="transporterId" maxlength="15" value="<?= h($v('transporterId')) ?>"></div>
          <div class="col-2"><label class="form-label">TRANSPORT DOC NO.</label><input class="form-control mono" name="transDocNo" maxlength="40" value="<?= h($v('transDocNo')) ?>"></div>
          <div class="col-2"><label class="form-label">TRANSPORT DOC DATE</label><input type="date" class="form-control" name="transDocDate" value="<?= h($v('transDocDate')) ?>"></div>
        </div>
        <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:10px">For road transport enter a vehicle number or a transporter ID. Rail, air and ship need the transport document number and date. Validity: 1 day per 200 km (ODC: per 20 km).</div>
      </div>

      <div class="d-flex gap-2 mt-3">
        <button class="btn btn-pp" type="submit" name="submit" value="save">Save E-Way Bill</button>
        <button class="btn-soft" type="submit" name="submit" value="generate"><i class="fa-solid fa-road me-1"></i>Save &amp; Generate</button>
        <a class="btn-soft" href="<?= h($back) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var t = document.getElementById('ewbTaxable'), r = document.getElementById('ewbRate'), o = document.getElementById('ewbTotal');
      function calc() {
        var v = parseFloat(t.value) || 0, g = parseFloat(r.value) || 0;
        o.value = v > 0 ? (v + v * g / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '';
      }
      t.addEventListener('input', calc); r.addEventListener('input', calc); calc();
    })();
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('ewbForm');
      var errBox = document.getElementById('ewbFormError');
      var isEdit = <?= json_encode((bool)$e) ?>;
      var ewbId = <?= json_encode($e['id'] ?? '') ?>;
      var listUrl = <?= json_encode(url('ewaybill')) ?>;
      var detailUrl = <?= json_encode(url('ewaybilldetail')) ?>;

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      var submitAction = 'save';
      form.querySelectorAll('button[name="submit"]').forEach(function (btn) {
        btn.addEventListener('click', function () { submitAction = btn.value; });
      });

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var payload = {};
        fd.forEach(function (val, key) { if (key !== 'submit') payload[key] = val; });
        payload.submit = submitAction;

        var url = BASE + '/api/ewaybill.php' + (isEdit ? '?id=' + encodeURIComponent(ewbId) : '');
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
              window.location.href = detailUrl + '?id=' + encodeURIComponent(res.data.ewayBill.id);
            } else {
              showError(res.data.error || 'Could not save the e-way bill.');
            }
          })
          .catch(function () { showError('Could not save the e-way bill. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
