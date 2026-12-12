<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();

$co = current_company();
$editId = sales_param(['id', 'editDcId'], false);
$d = null;
if ($editId !== '') {
    $d = sales_find_scoped('deliveryChallans', $editId);
    if (!$d) {
        flash_error('Delivery Challan not found.');
        redirect(url('dc'));
    }
}
$backView = sales_param(['detailBackView'], false);
$backUrl = ($backView === 'dcdetail' && $d) ? url('dcdetail', ['id' => $d['id']]) : url('dc');

$allInvs = db_scoped('invoices');
$usedDcInvoices = [];
$usedDcSoIds = [];
foreach (db_scoped('deliveryChallans') as $dcRow) {
    if (!empty($dcRow['invoiceId'])) {
        $usedDcInvoices[$dcRow['invoiceId']] = true;
        $invRow = db_find('invoices', $dcRow['invoiceId']);
        if ($invRow && !empty($invRow['soId'])) $usedDcSoIds[$invRow['soId']] = true;
    }
}
// Only an order whose production is actually finished (every one of its job cards reached Done) is
// ready to leave the building - an invoice raised earlier doesn't by itself mean the goods are ready.
$soAllDone = function (array $inv) {
    $soId = $inv['soId'] ?? '';
    if ($soId === '') return true; // no linked Sale Order to check against - don't block on it
    $so = db_find('saleOrders', $soId);
    if (!$so) return true;
    $items = production_jobcards_for_order($so, null);
    if (!$items) return true; // no job cards raised for this order yet - nothing to wait on
    foreach ($items as $it) if (!$it['isDone']) return false;
    return true;
};
$invs = array_values(array_filter($allInvs, function ($inv) use ($usedDcInvoices, $usedDcSoIds, $d, $soAllDone) {
    if ($d && ($d['invoiceId'] ?? '') === $inv['id']) return true;
    if (isset($usedDcInvoices[$inv['id']])) return false;
    if (!empty($inv['soId']) && isset($usedDcSoIds[$inv['soId']])) return false;
    if (!$soAllDone($inv)) return false;
    return true;
}));
$v = $d ?? [];
$vSoId = '';
if ($d && !empty($d['invoiceId'])) {
    $selInv = db_find('invoices', $d['invoiceId']);
    $vSoId = $selInv['soId'] ?? '';
}
$invHsn = function (array $inv): string {
    $distinct = array_values(array_unique(array_filter(array_column(sales_line_items($inv), 'hsn'))));
    if (count($distinct) > 1) return 'Multiple';
    return $distinct[0] ?? '-';
};

layout_start('dc');
?>
    <?= sales_back_head($backUrl, $d ? 'Edit Delivery Challan — ' . h($d['id']) : 'New Delivery Challan', h($co['name'])) ?>
    <div class="card-pp">
      <div id="dcFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
     <form method="post" id="dcForm">
      <input type="hidden" name="id" value="<?= h($d['id'] ?? '') ?>">
      <div class="row g-3">
        <div class="col-12"><label class="form-label">INVOICE *</label>
          <select class="form-select" name="dcInvoice" id="dcInvoiceSel">
            <?php foreach ($invs as $i): ?>
              <option value="<?= h($i['id']) ?>" data-item="<?= h($i['item'] ?? '') ?>" data-qty="<?= h($i['qty'] ?? 0) ?>" data-amount="<?= h($i['itemAmount'] ?? 0) ?>" data-hsn="<?= h($invHsn($i)) ?>" data-so="<?= h($i['soId'] ?? '') ?>" <?= ($v['invoiceId'] ?? '') === $i['id'] ? 'selected' : '' ?>><?= h((($i['billNo'] ?? '') ?: $i['id']) . ' — ' . ($i['item'] ?? '') . ' (Qty: ' . ($i['qty'] ?? 0) . ')' . (!empty($i['soId']) ? ' — SO: ' . $i['soId'] : '')) ?></option>
            <?php endforeach; ?>
            <?php if (!$invs): ?>
              <option value="">No invoices ready for dispatch — only a fully completed order can get a Delivery Challan</option>
            <?php endif; ?>
          </select>
        </div>
        <div class="col-12"><div class="nav-section" style="margin:0 0 4px">Item Being Dispatched (from the selected invoice)</div></div>
        <div class="col-3"><label class="form-label">SALE ORDER NO.</label><input class="form-control mono" id="dcSo" value="<?= h($vSoId) ?>" readonly placeholder="-"></div>
        <div class="col-3"><label class="form-label">QUANTITY</label><input class="form-control" id="dcQty" value="<?= h($v['qty'] ?? '') ?>" readonly placeholder="-"></div>
        <div class="col-3"><label class="form-label">ITEM AMOUNT (₹)</label><input class="form-control" id="dcRate" value="<?= h(isset($v['itemAmount']) ? indian_number($v['itemAmount']) : '') ?>" readonly placeholder="-"></div>
        <div class="col-3"><label class="form-label">HSN CODE</label><input class="form-control mono" id="dcHsn" value="<?= h($v['hsn'] ?? '') ?>" readonly placeholder="-"></div>
        <div class="col-6"><label class="form-label">VEHICLE NO</label><input class="form-control" name="dcVehicle" placeholder="TN-38-AB-1234" value="<?= h($v['vehicleNo'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">DRIVER NAME</label><input class="form-control" name="dcDriver" placeholder="Driver name" value="<?= h($v['driverName'] ?? '') ?>"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"<?= (!$invs && !$d) ? ' disabled' : '' ?>><?= $d ? 'Save Changes' : 'Create DC' ?></button>
        <a class="btn-soft" href="<?= h($backUrl) ?>" style="text-decoration:none">Cancel</a>
      </div>
     </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('dcForm');
      var errBox = document.getElementById('dcFormError');
      var isEdit = <?= json_encode((bool)$d) ?>;
      var dcId = <?= json_encode($d['id'] ?? '') ?>;
      var backUrl = <?= json_encode($backUrl) ?>;

      // Quantity / Price / HSN are always the selected invoice's own values (shown for clarity, not
      // independently editable — a DC's line item has to match the invoice it's delivering against).
      var invoiceSel = document.getElementById('dcInvoiceSel');
      var qtyEl = document.getElementById('dcQty');
      var rateEl = document.getElementById('dcRate');
      var hsnEl = document.getElementById('dcHsn');
      var soEl = document.getElementById('dcSo');
      function syncInvoiceFields() {
        var opt = invoiceSel.selectedOptions && invoiceSel.selectedOptions[0];
        if (!opt || opt.value === '') { qtyEl.value = ''; rateEl.value = ''; hsnEl.value = ''; soEl.value = ''; return; }
        qtyEl.value = opt.dataset.qty || '';
        rateEl.value = opt.dataset.amount ? Number(opt.dataset.amount).toLocaleString('en-IN') : '';
        hsnEl.value = opt.dataset.hsn && opt.dataset.hsn !== '-' ? opt.dataset.hsn : '';
        soEl.value = opt.dataset.so || '';
      }
      invoiceSel.addEventListener('change', syncInvoiceFields);
      // On a new DC, select.js intentionally blanks the selection shortly after load (so a POST form
      // never silently submits an unintended first option) — without dispatching a change event, so
      // syncing now would show stale data for a choice that's about to be cleared. Only editing has a
      // real server-rendered selection from the start, which select.js leaves alone.
      if (isEdit) syncInvoiceFields();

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
          invoiceId: fd.get('dcInvoice') || '',
          vehicleNo: fd.get('dcVehicle') || '',
          driverName: fd.get('dcDriver') || ''
        };

        var url = BASE + '/api/dc.php' + (isEdit ? '?id=' + encodeURIComponent(dcId) : '');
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
              window.location.href = isEdit ? backUrl : '<?= url('dc') ?>';
            } else {
              showError(res.data.error || 'Could not save the delivery challan.');
            }
          })
          .catch(function () { showError('Could not save the delivery challan. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
