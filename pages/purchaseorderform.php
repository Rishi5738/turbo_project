<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/sales.php'; // sales_payment_terms_options()/managed_select_attrs() for TERMS OF PAYMENT
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_unit_options() for each line's Unit dropdown
require_login();

$co = current_company();
$id = purchasing_id('editPoId');
$po = $id !== '' ? purchasing_require('purchaseOrders', $id, 'purchaseorders', 'Purchase order') : null;
$vendors = db_scoped('vendors');
// Sale Orders this purchase can be linked against, newest first - shown as "SO No. — Customer" so
// picking one records both which order and which customer this material purchase is actually for.
$soOptions = db_scoped('saleOrders');
usort($soOptions, fn($a, $b) => strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
$soCustomerNames = [];
foreach ($soOptions as $s) {
    if (isset($soCustomerNames[$s['id']])) continue;
    $soCustomerNames[$s['id']] = sales_customer($s['customerId'] ?? '')['name'] ?? '';
}

$selVendor = $po['vendorId'] ?? get('poPreselectVendorId');
$form = [
    'vendorId' => $selVendor,
    'orderDate' => $po ? ($po['orderDate'] ?? today()) : today(),
    'expectedDate' => $po['expectedDate'] ?? '',
    'status' => $po['status'] ?? 'sent',
    'terms' => $po ? ($po['termsConditions'] ?? '') : (purchasing_vendor($selVendor)['termsConditions'] ?? ''),
    'paymentTerms' => $po['paymentTerms'] ?? '',
    'referenceNo' => $po['referenceNo'] ?? '',
    'otherReferences' => $po['otherReferences'] ?? '',
    'dispatchedThrough' => $po['dispatchedThrough'] ?? '',
    'destination' => $po['destination'] ?? '',
    'cgstRate' => $po && isset($po['cgstRate']) && $po['cgstRate'] !== '' ? ((float)$po['cgstRate'] == 0 ? '0' : purchasing_num((float)$po['cgstRate'])) : '',
    'sgstRate' => $po && isset($po['sgstRate']) && $po['sgstRate'] !== '' ? ((float)$po['sgstRate'] == 0 ? '0' : purchasing_num((float)$po['sgstRate'])) : '',
    'advanceAmount' => $po && (float)($po['advanceAmount'] ?? 0) > 0 ? purchasing_num((float)$po['advanceAmount']) : '',
];

$poReceived = $po ? purchasing_po_received_qty($po) : 0.0;
$poReceivedUnit = $po ? (purchasing_po_unit($po) ?: 'Kg') : 'Kg';

// Each item line has its own qty/rate (mirrors saleorderform.php's LINE ITEMS table). A legacy PO saved
// before this field was per-line (flat item/qty/rate, or a comma-joined multi-item string) still opens
// correctly here, shown as a single row.
if ($po && !empty($po['lineItems']) && is_array($po['lineItems'])) {
    $poLines = array_values($po['lineItems']);
} elseif ($po && ((string)($po['item'] ?? '') !== '' || (float)($po['qty'] ?? 0) > 0)) {
    $poLines = [['item' => (string)($po['item'] ?? ''), 'qty' => (float)($po['qty'] ?? 0), 'rate' => (float)($po['rate'] ?? 0)]];
} else {
    $poLines = [];
}
if (!$poLines) $poLines = [['item' => '', 'qty' => '', 'rate' => '']];

$initSubtotal = 0.0;
foreach ($poLines as $l) $initSubtotal += (float)($l['qty'] ?? 0) * (float)($l['rate'] ?? 0);
$initSubtotal = round($initSubtotal, 2);
$initCgstRate = is_numeric($form['cgstRate']) ? (float)$form['cgstRate'] : 0.0;
$initSgstRate = is_numeric($form['sgstRate']) ? (float)$form['sgstRate'] : 0.0;
$initCgstAmt = round($initSubtotal * $initCgstRate / 100, 2);
$initSgstAmt = round($initSubtotal * $initSgstRate / 100, 2);
$initGrandTotal = round($initSubtotal + $initCgstAmt + $initSgstAmt, 2);
$initAdvance = is_numeric($form['advanceAmount']) ? (float)$form['advanceAmount'] : 0.0;
$initBalance = max(0.0, round($initGrandTotal - $initAdvance, 2));
// GST (%) is a convenience field (shown per line item) that auto-splits into equal CGST/SGST; only
// pre-fill it when the stored rates are actually an even split, otherwise leave it blank so an
// asymmetric legacy PO still shows its real CGST/SGST values untouched.
$initGstRate = ($form['cgstRate'] !== '' && $form['sgstRate'] !== '' && $initCgstRate === $initSgstRate) ? purchasing_num($initCgstRate * 2) : '';

$materials = db_scoped('rawMaterials');
usort($materials, fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
$materialById = [];
foreach ($materials as $m) $materialById[(string)$m['id']] = $m;
$unitOptions = stock_unit_options();

// Vendor Details section: always reflects the selected vendor's current master record (editing these
// fields here updates that vendor, same as editing them on the Vendor Master form).
$selectedVendor = purchasing_vendor($selVendor);
$vendorDetails = [
    'contactPerson' => $selectedVendor['contactPerson'] ?? '',
    'email' => $selectedVendor['email'] ?? '',
    'altPhone' => $selectedVendor['altPhone'] ?? '',
    'gstin' => $selectedVendor['gstin'] ?? '',
    'pan' => $selectedVendor['pan'] ?? '',
    'address' => $selectedVendor['address'] ?? '',
    'city' => $selectedVendor['city'] ?? '',
    'state' => $selectedVendor['state'] ?? '',
    'pincode' => $selectedVendor['pincode'] ?? '',
    'sameShip' => !empty($selectedVendor['sameShip']),
    'shippingAddress' => $selectedVendor['shippingAddress'] ?? '',
    'shippingCity' => $selectedVendor['shippingCity'] ?? '',
    'shippingState' => $selectedVendor['shippingState'] ?? '',
    'shippingPincode' => $selectedVendor['shippingPincode'] ?? '',
];
$vendorDetailsById = [];
$vendorMaterialsById = [];
foreach ($vendors as $vd) {
    $vendorDetailsById[$vd['id']] = [
        'contactPerson' => $vd['contactPerson'] ?? '', 'email' => $vd['email'] ?? '', 'altPhone' => $vd['altPhone'] ?? '',
        'gstin' => $vd['gstin'] ?? '', 'pan' => $vd['pan'] ?? '', 'address' => $vd['address'] ?? '',
        'city' => $vd['city'] ?? '', 'state' => $vd['state'] ?? '', 'pincode' => $vd['pincode'] ?? '',
        'sameShip' => !empty($vd['sameShip']),
        'shippingAddress' => $vd['shippingAddress'] ?? '', 'shippingCity' => $vd['shippingCity'] ?? '',
        'shippingState' => $vd['shippingState'] ?? '', 'shippingPincode' => $vd['shippingPincode'] ?? '',
    ];
    $vendorMaterialsById[$vd['id']] = purchasing_vendor_material_lines($vd['id']);
}

layout_start('purchaseorders');
?>
    <div class="page-head"><div><h3><?= $po ? 'Edit Purchase Order' : 'New Purchase Order' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" id="poForm" class="card-pp" style="overflow: visible;">
      <?= csrf_field() ?>
      <div id="poFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3">
        <div class="col-6"><label class="form-label">VENDOR *</label>
          <select class="form-select" name="poVendor" data-crud="<?= h(url('pooptions')) ?>" data-crud-key="vendor" data-quick-placeholder="Add new vendor" data-csrf="<?= h(csrf_token()) ?>">
            <option value="" disabled <?= !$form['vendorId'] ? 'selected' : '' ?>>Select Vendor...</option>
            <?php foreach ($vendors as $v): ?><option value="<?= h($v['id']) ?>" <?= $form['vendorId'] === $v['id'] ? 'selected' : '' ?>><?= h($v['name'] ?? '') ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="col-6"><label class="form-label">SO NO. / CUSTOMER</label>
          <select class="form-select" name="poReferenceNo">
            <option value="" <?= $form['referenceNo'] === '' ? 'selected' : '' ?>>None</option>
            <?php foreach ($soOptions as $s): ?><option value="<?= h($s['id']) ?>" <?= $form['referenceNo'] === $s['id'] ? 'selected' : '' ?>><?= h($s['id']) ?> &mdash; <?= h($soCustomerNames[$s['id']] ?? '') ?></option><?php endforeach; ?>
            <?php if ($form['referenceNo'] !== '' && !isset($soCustomerNames[$form['referenceNo']])): ?><option value="<?= h($form['referenceNo']) ?>" selected><?= h($form['referenceNo']) ?></option><?php endif; ?>
          </select>
        </div>

        <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Vendor Details</div></div>
        <div class="col-4"><label class="form-label">CONTACT PERSON *</label><input class="form-control" name="poVendorContact" id="poVendorContact" value="<?= h($vendorDetails['contactPerson']) ?>" placeholder="Contact person name"></div>
        <div class="col-4"><label class="form-label">EMAIL *</label><input type="email" class="form-control" name="poVendorEmail" id="poVendorEmail" value="<?= h($vendorDetails['email']) ?>" placeholder="email@company.com"></div>
        <div class="col-4"><label class="form-label">ALTERNATE PHONE</label><input class="form-control" name="poVendorAltPhone" id="poVendorAltPhone" maxlength="10" inputmode="numeric" value="<?= h($vendorDetails['altPhone']) ?>" placeholder="Optional 10-digit mobile number"></div>
        <div class="col-6"><label class="form-label">GSTIN *</label><input class="form-control mono" name="poVendorGstin" id="poVendorGstin" maxlength="15" value="<?= h($vendorDetails['gstin']) ?>" placeholder="33AAACA1234B1Z9"></div>
        <div class="col-6"><label class="form-label">PAN</label><input class="form-control mono" name="poVendorPan" id="poVendorPan" maxlength="10" value="<?= h($vendorDetails['pan']) ?>" placeholder="AAACA1234B"></div>
        <div class="col-4"></div>
        <div class="col-12"><label class="form-label">ADDRESS *</label><textarea class="form-control" name="poVendorAddress" id="poVendorAddress" rows="2" placeholder="Full billing address"><?= h($vendorDetails['address']) ?></textarea></div>
        <div class="col-4"><label class="form-label">CITY *</label><input class="form-control" name="poVendorCity" id="poVendorCity" value="<?= h($vendorDetails['city']) ?>" placeholder="Enter city" autocomplete="off"></div>
        <div class="col-4"><label class="form-label">STATE *</label><input class="form-control" name="poVendorState" id="poVendorState" value="<?= h($vendorDetails['state']) ?>" placeholder="Type or select state" autocomplete="off"></div>
        <div class="col-4"><label class="form-label">PINCODE *</label><input class="form-control mono" name="poVendorPincode" id="poVendorPincode" maxlength="6" inputmode="numeric" value="<?= h($vendorDetails['pincode']) ?>" placeholder="641021"></div>

        <div class="col-12">
          <div class="form-check"><input class="form-check-input" type="checkbox" name="poVendorSameShip" id="poVendorSameShip" value="1" <?= $vendorDetails['sameShip'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="poVendorSameShip" style="font-size:12px">Shipping address same as billing</label></div>
        </div>
        <div class="col-12"><label class="form-label">SHIPPING ADDRESS *</label><textarea class="form-control" name="poVendorShipAddress" id="poVendorShipAddress" rows="2" placeholder="Shipping address" <?= $vendorDetails['sameShip'] ? 'readonly' : '' ?>><?= h($vendorDetails['sameShip'] ? ($vendorDetails['address'] ?: $vendorDetails['shippingAddress']) : $vendorDetails['shippingAddress']) ?></textarea></div>
        <div class="col-4"><label class="form-label">SHIPPING CITY *</label><input class="form-control" name="poVendorShipCity" id="poVendorShipCity" value="<?= h($vendorDetails['sameShip'] ? ($vendorDetails['city'] ?: $vendorDetails['shippingCity']) : $vendorDetails['shippingCity']) ?>" placeholder="Enter city" autocomplete="off" <?= $vendorDetails['sameShip'] ? 'readonly' : '' ?>></div>
        <div class="col-4"><label class="form-label">SHIPPING STATE *</label><input class="form-control" name="poVendorShipState" id="poVendorShipState" value="<?= h($vendorDetails['sameShip'] ? ($vendorDetails['state'] ?: $vendorDetails['shippingState']) : $vendorDetails['shippingState']) ?>" placeholder="Type or select state" autocomplete="off" <?= $vendorDetails['sameShip'] ? 'readonly' : '' ?>></div>
        <div class="col-4"><label class="form-label">SHIPPING PINCODE *</label><input class="form-control mono" name="poVendorShipPincode" id="poVendorShipPincode" maxlength="6" inputmode="numeric" value="<?= h($vendorDetails['sameShip'] ? ($vendorDetails['pincode'] ?: $vendorDetails['shippingPincode']) : $vendorDetails['shippingPincode']) ?>" placeholder="641021" <?= $vendorDetails['sameShip'] ? 'readonly' : '' ?>></div>

        <div class="col-12">
          <label class="form-label">MATERIAL *</label>
          <?php if (!$materials): ?><div style="font-size:11px;color:var(--pp-stone-500);margin-bottom:4px">No materials in Material Master yet &mdash; <a href="<?= h(url('materialform')) ?>">add one first</a>.</div><?php endif; ?>
          <div id="poVendorMaterialsNote" style="display:none;font-size:11px;color:var(--pp-stone-500);margin-bottom:4px"><i class="fa-solid fa-circle-info me-1"></i>This vendor has no materials in their Item / Material Supply List yet &mdash; pick any material from Material Master below, or add some to the vendor's supply list from <a href="<?= h(url('vendors')) ?>">Vendor Master</a>.</div>
          <div class="table-responsive">
            <table class="pp-table" id="poLineItemsTable">
              <thead><tr>
                <th style="min-width:200px">Material (from Material Master)</th>
                <th style="width:110px">Qty</th>
                <th style="width:70px">Unit</th>
                <th style="width:130px">Rate (₹)</th>
                <th style="width:90px">GST %</th>
                <th style="width:130px;text-align:right">Line Total</th>
                <th style="width:36px"></th>
              </tr></thead>
              <tbody id="poLineItemsBody">
                <?php foreach ($poLines as $l):
                    $lineMaterialId = (string)($l['materialId'] ?? '');
                    $legacyUnmatched = $lineMaterialId !== '' ? !isset($materialById[$lineMaterialId]) : ((string)($l['item'] ?? '') !== '');
                    // Each line carries its own GST % once saved; a legacy PO with no per-line gstPct yet
                    // falls back to the order's old blended rate (only ever a true single value pre-change).
                    $lineGstVal = isset($l['gstPct']) && $l['gstPct'] !== '' ? purchasing_num((float)$l['gstPct']) : $initGstRate;
                    // Locked = this line already points at a known Material Master record, so its Unit is
                    // shown but not reassignable here (set via Material Master, or when the material is
                    // first created). Unlocked only for a material just added via "Add new material",
                    // which has no real unit yet.
                    $lineMaterial = ($lineMaterialId !== '' && !$legacyUnmatched) ? ($materialById[$lineMaterialId] ?? null) : null;
                    $lineLocked = $lineMaterial !== null;
                    $lineUnit = (string)($lineMaterial['unit'] ?? '');
                    $lineUnitOpts = $unitOptions;
                    if ($lineUnit !== '' && !in_array($lineUnit, $lineUnitOpts, true)) $lineUnitOpts[] = $lineUnit;
                ?>
                <tr class="po-line-row">
                  <td>
                    <select class="form-select po-line-item" name="poLineItem[]" data-crud="<?= h(url('pooptions')) ?>" data-crud-key="material" data-quick-placeholder="Add new material" data-csrf="<?= h(csrf_token()) ?>" data-crud-vendor="<?= h($form['vendorId']) ?>">
                      <option value="" disabled <?= $lineMaterialId === '' ? 'selected' : '' ?>>Select Material...</option>
                      <?php if ($legacyUnmatched): ?><option value="<?= h($lineMaterialId) ?>" disabled selected><?= h($l['item'] ?? '') ?> (not in Material Master)</option><?php endif; ?>
                      <?php foreach ($materials as $m): ?><option value="<?= h($m['id']) ?>" data-unit="<?= h($m['unit'] ?? '') ?>" <?= $lineMaterialId === (string)$m['id'] ? 'selected' : '' ?>><?= h($m['name'] ?? '') ?></option><?php endforeach; ?>
                    </select>
                  </td>
                  <td><input type="number" step="1" min="1" class="form-control po-line-qty" name="poLineQty[]" value="<?= h($l['qty'] ?? '') ?>" placeholder="0" onkeydown="if(['.', 'e', 'E', '-', '+'].includes(event.key)) event.preventDefault();"></td>
                  <td>
                    <select class="form-select po-line-unit" <?= $lineLocked ? '' : managed_select_attrs('materialUnits') ?> title="<?= h($lineLocked ? 'Set via Material Master — add a new material to choose its unit' : "Pick this new material's unit") ?>">
                      <?php foreach ($lineUnitOpts as $u): ?><option value="<?= h($u) ?>" <?= ($lineLocked && $u !== $lineUnit) ? 'disabled' : '' ?> <?= $u === $lineUnit ? 'selected' : '' ?>><?= h($u) ?></option><?php endforeach; ?>
                    </select>
                  </td>
                  <td><input type="number" step="any" min="0" class="form-control po-line-rate" name="poLineRate[]" value="<?= h($l['rate'] ?? '') ?>" placeholder="0.00"></td>
                  <td><select class="form-select po-line-gst" title="This line's own GST % — automatically split equally into CGST and SGST for this line"><?= gst_rate_options_html($lineGstVal) ?></select></td>
                  <td class="mono po-line-total" style="text-align:right">₹ 0.00</td>
                  <td style="text-align:center"><button type="button" class="icon-btn po-line-remove" title="Remove line"><i class="fa-solid fa-xmark"></i></button></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <button type="button" class="btn-soft" id="poAddLineBtn" style="margin-top:4px"><i class="fa-solid fa-plus me-1"></i>Add Item</button>
          <?php if ($poReceived > 0): ?>
          <div style="font-size:11px;color:var(--pp-stone-500);margin-top:4px;">Already received: <b class="text-success"><?= h($poReceived) ?> <?= h($poReceivedUnit) ?></b> (of total ordered quantity across all items)</div>
          <?php endif; ?>
        </div>
        <input type="hidden" name="poCgstRate" id="poCgstRate" value="<?= h($form['cgstRate']) ?>">
        <input type="hidden" name="poSgstRate" id="poSgstRate" value="<?= h($form['sgstRate']) ?>">
        <div class="col-6"><label class="form-label">ORDER DATE *</label><input type="date" class="form-control" name="poOrderDate" value="<?= h($form['orderDate']) ?>" required></div>
        <div class="col-6"><label class="form-label">EXPECTED DATE</label><input type="date" class="form-control" name="poExpectedDate" title="Expected delivery date from vendor (must be a future date)" value="<?= h($form['expectedDate']) ?>"></div>
        <div class="col-6"><label class="form-label">STATUS</label><select class="form-select" name="poStatus">
          <?= options_html(['sent' => 'Sent', 'partial' => 'Partial', 'received' => 'Received'], $form['status']) ?>
        </select></div>

        <!-- Order Calculation Summary -->
        <div class="col-12 mt-2">
          <div class="card-pp" style="background:var(--pp-stone-50, #f8fafc);border:1px solid var(--pp-stone-200, #e2e8f0);padding:14px 18px;border-radius:8px">
            <div style="font-size:12px;font-weight:700;color:var(--pp-stone-700);margin-bottom:10px;display:flex;align-items:center;gap:6px">
              <i class="fa-solid fa-calculator" style="color:var(--pp-blue, #2563eb)"></i> Order Calculation Summary
            </div>
            <div class="row g-3 align-items-center">
              <div class="col-6 col-md-3">
                <div style="font-size:11px;font-weight:600;color:var(--pp-stone-500);text-transform:uppercase;">Taxable Subtotal</div>
                <div id="poCalcSubtotal" style="font-size:16px;font-weight:600;color:#1C1917;"><?= h(inr($initSubtotal)) ?></div>
              </div>
              <div class="col-6 col-md-3">
                <div style="font-size:11px;font-weight:600;color:var(--pp-stone-500);text-transform:uppercase;">CGST Amount (<span id="poCalcCgstPct"><?= h(purchasing_num($initCgstRate)) ?></span>%)</div>
                <div id="poCalcCgstAmt" style="font-size:16px;font-weight:600;color:#1C1917;"><?= h(inr($initCgstAmt)) ?></div>
              </div>
              <div class="col-6 col-md-3">
                <div style="font-size:11px;font-weight:600;color:var(--pp-stone-500);text-transform:uppercase;">SGST Amount (<span id="poCalcSgstPct"><?= h(purchasing_num($initSgstRate)) ?></span>%)</div>
                <div id="poCalcSgstAmt" style="font-size:16px;font-weight:600;color:#1C1917;"><?= h(inr($initSgstAmt)) ?></div>
              </div>
              <div class="col-6 col-md-3">
                <div style="font-size:11px;font-weight:700;color:var(--pp-green, #16a34a);text-transform:uppercase;">Final Grand Total</div>
                <div id="poCalcGrandTotal" style="font-size:18px;font-weight:700;color:var(--pp-green, #16a34a);"><?= h(inr($initGrandTotal)) ?></div>
              </div>
              <div class="col-6 col-md-3">
                <label class="form-label" for="poAdvanceAmount" style="font-size:11px;font-weight:600;color:var(--pp-stone-500);text-transform:uppercase;margin-bottom:2px">Advance Amount (₹)</label>
                <input type="number" step="any" min="0" class="form-control" name="poAdvanceAmount" id="poAdvanceAmount" placeholder="0" autocomplete="off" value="<?= h($form['advanceAmount']) ?>">
                <div id="poAdvanceErr" style="display:none;font-size:11px;color:var(--pp-red,#dc2626);margin-top:3px;"></div>
              </div>
              <div class="col-6 col-md-3">
                <div style="font-size:11px;font-weight:700;color:var(--pp-red, #dc2626);text-transform:uppercase;">Balance Amount</div>
                <div id="poCalcBalance" style="font-size:16px;font-weight:700;color:var(--pp-red, #dc2626);"><?= h(inr($initBalance)) ?></div>
              </div>
            </div>
          </div>
        </div>

        <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Voucher Details</div></div>
        <div class="col-4">
          <label class="form-label">TERMS OF PAYMENT</label>
          <?php
            $ptOpts = sales_payment_terms_options();
            $ptCur = $form['paymentTerms'] === '-' ? '' : $form['paymentTerms'];
            if ($ptCur !== '' && !in_array($ptCur, $ptOpts, true)) $ptOpts[] = $ptCur;
          ?>
          <select class="form-select" name="poPaymentTerms" data-placeholder="Select" <?= managed_select_attrs('paymentTerms') ?>>
            <option value="" disabled hidden <?= $ptCur === '' ? 'selected' : '' ?>>Select</option>
            <?php foreach ($ptOpts as $o): ?><option <?= $ptCur === $o ? 'selected' : '' ?>><?= h($o) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="col-4"><label class="form-label">OTHER REFERENCES</label><input class="form-control" name="poOtherReferences" value="<?= h($form['otherReferences']) ?>"></div>
        <div class="col-6"><label class="form-label">DISPATCHED THROUGH</label><input class="form-control" name="poDispatchedThrough" placeholder="e.g. By road / courier" value="<?= h($form['dispatchedThrough']) ?>"></div>
        <div class="col-6"><label class="form-label">DESTINATION</label><input class="form-control" name="poDestination" placeholder="Delivery destination" value="<?= h($form['destination']) ?>"></div>

        <div class="col-12"><label class="form-label">TERMS &amp; CONDITIONS</label><textarea class="form-control" name="poTerms" rows="2" placeholder="Payment/delivery terms for this order"><?= h($form['terms']) ?></textarea></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $po ? 'Update Purchase Order' : 'Create Purchase Order' ?></button>
        <a class="btn-soft" href="<?= h(url('purchaseorders')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('poForm');
      var errBox = document.getElementById('poFormError');
      var isEdit = <?= json_encode((bool)$po) ?>;
      var poId = <?= json_encode($po['id'] ?? '') ?>;

      // Vendor Details auto-fill: selecting a vendor shows (and lets you edit) that vendor's own
      // master-record details; saving the PO writes any changes back to the vendor's profile.
      var vendorDetailsById = <?= json_encode($vendorDetailsById) ?>;
      var vendorSelect = form.querySelector('select[name="poVendor"]');
      var vdFields = {
        contactPerson: document.getElementById('poVendorContact'),
        email: document.getElementById('poVendorEmail'),
        altPhone: document.getElementById('poVendorAltPhone'),
        gstin: document.getElementById('poVendorGstin'),
        pan: document.getElementById('poVendorPan'),
        address: document.getElementById('poVendorAddress'),
        city: document.getElementById('poVendorCity'),
        state: document.getElementById('poVendorState'),
        pincode: document.getElementById('poVendorPincode')
      };

      // Vendor's own Shipping Address (same fields/checkbox as Vendor Master's "Shipping address same
      // as billing") - shown and editable right here so picking a vendor also shows where that vendor
      // ships from; saving the PO writes any change back onto the vendor's own record, same as the
      // billing fields above.
      var vendorShipSameCheck = document.getElementById('poVendorSameShip');
      var vendorShipFields = {
        address: document.getElementById('poVendorShipAddress'),
        city: document.getElementById('poVendorShipCity'),
        state: document.getElementById('poVendorShipState'),
        pincode: document.getElementById('poVendorShipPincode')
      };
      function syncVendorShipFields() {
        if (!vendorShipSameCheck) return;
        var checked = vendorShipSameCheck.checked;
        if (checked) {
          if (vendorShipFields.address && vdFields.address) vendorShipFields.address.value = vdFields.address.value;
          if (vendorShipFields.city && vdFields.city) vendorShipFields.city.value = vdFields.city.value;
          if (vendorShipFields.state && vdFields.state) vendorShipFields.state.value = vdFields.state.value;
          if (vendorShipFields.pincode && vdFields.pincode) vendorShipFields.pincode.value = vdFields.pincode.value;
        }
        Object.keys(vendorShipFields).forEach(function (k) { if (vendorShipFields[k]) vendorShipFields[k].readOnly = checked; });
      }
      if (vendorShipSameCheck) {
        vendorShipSameCheck.addEventListener('change', function () {
          syncVendorShipFields();
          if (!this.checked && vendorShipFields.address) vendorShipFields.address.focus();
        });
        [vdFields.address, vdFields.city, vdFields.state, vdFields.pincode].forEach(function (el) {
          if (!el) return;
          el.addEventListener('input', function () { if (vendorShipSameCheck.checked) syncVendorShipFields(); });
          el.addEventListener('change', function () { if (vendorShipSameCheck.checked) syncVendorShipFields(); });
        });
      }
      // Vendor's own "Item / Material Supply List" (vendormaterials table): vendorId -> [{materialId,
      // qty, rate, gstPct}]. Drives (a) restricting the item dropdown to just this vendor's own
      // materials, and (b) auto-filling a line's Rate/GST% from the vendor's own saved defaults for that
      // material. Saving the PO auto-fetches every line's material into this list server-side, so it's
      // always up to date the next time this vendor is selected - no manual step needed.
      var vendorMaterialsById = <?= json_encode($vendorMaterialsById) ?>;
      function currentVendorMaterialLines() {
        return (vendorSelect && vendorMaterialsById[vendorSelect.value]) || [];
      }

      if (vendorSelect) {
        vendorSelect.addEventListener('change', function () {
          var d = vendorDetailsById[vendorSelect.value] || {};
          Object.keys(vdFields).forEach(function (k) { if (vdFields[k]) vdFields[k].value = d[k] || ''; });
          if (vendorShipSameCheck) vendorShipSameCheck.checked = !!d.sameShip;
          if (vendorShipFields.address) vendorShipFields.address.value = d.sameShip ? (d.address || '') : (d.shippingAddress || '');
          if (vendorShipFields.city) vendorShipFields.city.value = d.sameShip ? (d.city || '') : (d.shippingCity || '');
          if (vendorShipFields.state) vendorShipFields.state.value = d.sameShip ? (d.state || '') : (d.shippingState || '');
          if (vendorShipFields.pincode) vendorShipFields.pincode.value = d.sameShip ? (d.pincode || '') : (d.shippingPincode || '');
          Object.keys(vendorShipFields).forEach(function (k) { if (vendorShipFields[k]) vendorShipFields[k].readOnly = !!d.sameShip; });
          // Keeps each line's quick-add "Add new material" wired to whichever vendor is now selected.
          tbody.querySelectorAll('.po-line-item').forEach(function (s) { s.dataset.crudVendor = vendorSelect.value; });
          syncVendorMaterials();
          recalculate();
          tbody.querySelectorAll('tr.po-line-row').forEach(syncRowMaterial);
        });
      }

      var materialsList = <?= json_encode(array_map(fn($m) => ['id' => (string)$m['id'], 'name' => (string)($m['name'] ?? ''), 'unit' => (string)($m['unit'] ?? '')], $materials)) ?>;
      var unitOptionsList = <?= json_encode($unitOptions) ?>;
      var poOptionListUrl = <?= json_encode(url('optionlist')) ?>;
      var poCsrfToken = <?= json_encode(csrf_token()) ?>;
      var tbody = document.getElementById('poLineItemsBody');
      var addBtn = document.getElementById('poAddLineBtn');
      var cgstInput = document.getElementById('poCgstRate');
      var sgstInput = document.getElementById('poSgstRate');

      var subtotalEl = document.getElementById('poCalcSubtotal');
      var cgstPctEl = document.getElementById('poCalcCgstPct');
      var cgstAmtEl = document.getElementById('poCalcCgstAmt');
      var sgstPctEl = document.getElementById('poCalcSgstPct');
      var sgstAmtEl = document.getElementById('poCalcSgstAmt');
      var grandTotalEl = document.getElementById('poCalcGrandTotal');
      var advanceInput = document.getElementById('poAdvanceAmount');
      var advanceErrEl = document.getElementById('poAdvanceErr');
      var balanceEl = document.getElementById('poCalcBalance');

      function fmtInr(n) {
        n = Number(n) || 0;
        return '₹ ' + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      }

      function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
          return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
      }

      var materialsById = {};
      materialsList.forEach(function (m) { materialsById[m.id] = m; });

      // Materials already picked on OTHER lines (so they can be disabled here) - a material can only
      // be on one line at a time, same guard as the Vendor form's own Supply List table.
      function materialIdsChosenElsewhere(excludeTr) {
        var chosen = {};
        tbody.querySelectorAll('tr.po-line-row').forEach(function (tr) {
          if (tr === excludeTr) return;
          var sel = tr.querySelector('.po-line-item');
          if (sel && sel.value) chosen[sel.value] = true;
        });
        return chosen;
      }

      // Restricts the item dropdown to only the selected vendor's own "Item / Material Supply List"
      // (each option still carrying that vendor's saved Rate/GST% as data attributes for auto-fill) -
      // a vendor with an empty supply list falls back to the full Material Master list instead (see the
      // "no materials in their Item / Material Supply List yet" note), and $selectedId's option is
      // preserved as selected after a rebuild. Any material already chosen on another line is disabled
      // here (passed in via $chosenElsewhere), so the same material can't be added twice.
      function materialOptionsHtml(selectedId, chosenElsewhere) {
        chosenElsewhere = chosenElsewhere || {};
        var vendorLines = currentVendorMaterialLines();
        var html = '<option value="" disabled' + (selectedId ? '' : ' selected') + '>Select Material...</option>';
        function optionHtml(m, extra) {
          var taken = m.id !== selectedId && chosenElsewhere[m.id];
          return '<option value="' + escapeHtml(m.id) + '" data-unit="' + escapeHtml(m.unit) + '"' + extra + (m.id === selectedId ? ' selected' : '') + (taken ? ' disabled' : '') + '>' + escapeHtml(m.name) + (taken ? ' (already added)' : '') + '</option>';
        }
        if (vendorLines.length) {
          var vendorIds = vendorLines.map(function (l) { return l.materialId; });
          vendorLines.forEach(function (l) {
            var m = materialsById[l.materialId];
            if (!m) return;
            html += optionHtml(m, ' data-rate="' + l.rate + '" data-gst="' + l.gstPct + '"');
          });
          // A line's already-chosen material isn't always in the now-selected vendor's own supply list
          // (e.g. it was picked before switching vendors, or on an older saved PO) - keep that one
          // option available too, rather than silently dropping the line's current selection.
          if (selectedId && vendorIds.indexOf(selectedId) === -1 && materialsById[selectedId]) {
            html += optionHtml(materialsById[selectedId], '');
          }
        } else {
          materialsList.forEach(function (m) { html += optionHtml(m, ''); });
        }
        return html;
      }

      // Rebuilds every line's item dropdown to reflect the newly selected vendor's supply list and the
      // current duplicate guard, preserving whatever material each line already has selected.
      function rebuildAllRowMaterialOptions() {
        tbody.querySelectorAll('tr.po-line-row').forEach(function (tr) {
          var select = tr.querySelector('.po-line-item');
          var selectedId = select.value;
          var selectedOpt = select.options[select.selectedIndex];
          // A legacy PO line whose material id isn't in Material Master renders its own disabled
          // "(not in Material Master)" option - leave that one row's dropdown untouched on rebuild.
          if (selectedId && selectedOpt && selectedOpt.disabled) return;
          select.innerHTML = materialOptionsHtml(selectedId, materialIdsChosenElsewhere(tr));
        });
      }

      var vendorMaterialsNote = document.getElementById('poVendorMaterialsNote');
      function syncVendorMaterialsNote() {
        if (!vendorMaterialsNote) return;
        var hasVendor = vendorSelect && vendorSelect.value;
        vendorMaterialsNote.style.display = (hasVendor && currentVendorMaterialLines().length === 0) ? '' : 'none';
      }

      // Picking a vendor only narrows the Material dropdown down to that vendor's own supply list (see
      // materialOptionsHtml()) - it never auto-fills or replaces the line items table itself, so
      // switching vendors mid-entry can never discard a row the user already built.
      function syncVendorMaterials() {
        rebuildAllRowMaterialOptions();
        syncVendorMaterialsNote();
      }

      // Auto-fills a line's Rate/GST% from the vendor's own saved supply-list defaults for whichever
      // material was just picked on that line - only when the vendor actually has a default for it.
      function syncRowVendorDefaults(tr) {
        var select = tr.querySelector('.po-line-item');
        var opt = select.options[select.selectedIndex];
        if (!opt || opt.dataset.rate === undefined) return;
        var rateInput = tr.querySelector('.po-line-rate');
        var gstSelect = tr.querySelector('.po-line-gst');
        var rate = parseFloat(opt.dataset.rate) || 0;
        var gst = opt.dataset.gst || '';
        if (rateInput && rate > 0) rateInput.value = rate;
        if (gstSelect && gst !== '' && gst !== '0') gstSelect.value = gst;
      }

      var GST_RATE_OPTIONS = [0, 5, 12, 18, 28];
      function gstOptionsHtml(selected) {
        var html = '<option value="">—</option>';
        GST_RATE_OPTIONS.forEach(function (rate) {
          html += '<option value="' + rate + '"' + (String(rate) === String(selected) ? ' selected' : '') + '>' + rate + '%</option>';
        });
        return html;
      }

      function currentGstPct() {
        var existing = tbody.querySelector('.po-line-gst');
        return existing ? existing.value : '';
      }

      function addRow() {
        var tr = document.createElement('tr');
        tr.className = 'po-line-row';
        tr.innerHTML =
          '<td><select class="form-select po-line-item" name="poLineItem[]" data-crud="<?= h(url('pooptions')) ?>" data-crud-key="material" data-quick-placeholder="Add new material" data-csrf="<?= h(csrf_token()) ?>" data-crud-vendor="' + escapeHtml(vendorSelect ? vendorSelect.value : '') + '">' + materialOptionsHtml('', materialIdsChosenElsewhere(null)) + '</select></td>' +
          '<td><input type="number" step="1" min="1" class="form-control po-line-qty" name="poLineQty[]" placeholder="0" onkeydown="if([\'.\', \'e\', \'E\', \'-\', \'+\'].includes(event.key)) event.preventDefault();"></td>' +
          '<td><select class="form-select po-line-unit"></select></td>' +
          '<td><input type="number" step="any" min="0" class="form-control po-line-rate" name="poLineRate[]" placeholder="0.00"></td>' +
          '<td><select class="form-select po-line-gst" title="This line\'s own GST % — automatically split equally into CGST and SGST for this line">' + gstOptionsHtml(currentGstPct()) + '</select></td>' +
          '<td class="mono po-line-total" style="text-align:right">₹ 0.00</td>' +
          '<td style="text-align:center"><button type="button" class="icon-btn po-line-remove" title="Remove line"><i class="fa-solid fa-xmark"></i></button></td>';
        tbody.appendChild(tr);
        setRowUnitOptions(tr, '', false);
      }

      // Rebuilds a row's Unit dropdown for the material picked in that row.
      // locked=true (an existing, already-known material): every option except that material's own
      // current unit is disabled, so the dropdown shows the full unit list but nothing else is pickable
      // - its unit is set via Material Master, not overridable from here.
      // locked=false (a blank row, or a material just quick-added and therefore has no real unit yet):
      // every option stays pickable, so the user can assign this new material its correct unit; saving
      // the PO then writes that choice onto the material's own Unit in Material Master.
      function setRowUnitOptions(tr, unit, locked) {
        var sel = tr.querySelector('.po-line-unit');
        var opts = unitOptionsList.slice();
        if (unit && opts.indexOf(unit) === -1) opts.push(unit);
        // Built as an HTML string (not createElement + the `.selected`/`.disabled` JS properties) so the
        // chosen option carries a real `selected` attribute - the page-wide "don't auto-pick a value on
        // a data-entry form" guard (assets/js/select.js) only honors an option explicitly marked selected
        // in markup (defaultSelected); a plain JS-property selection is invisible to it and gets reset to
        // blank the moment that select is first enhanced, which is exactly why this needed fixing.
        sel.innerHTML = opts.map(function (u) {
          return '<option value="' + escapeHtml(u) + '"' + ((locked && u !== unit) ? ' disabled' : '') + (u === unit ? ' selected' : '') + '>' + escapeHtml(u) + '</option>';
        }).join('');
        // The "+ Add new option" box only makes sense while this row's unit is actually choosable - for
        // a locked (already-known) material there's nothing to add it to, so drop the managed-select
        // attributes entirely rather than just disabling the other options.
        if (locked) {
          sel.removeAttribute('data-manage');
          sel.removeAttribute('data-manage-url');
        } else {
          sel.setAttribute('data-manage', 'materialUnits');
          sel.setAttribute('data-manage-url', poOptionListUrl);
          sel.setAttribute('data-csrf', poCsrfToken);
        }
        sel.title = locked ? 'Set via Material Master — add a new material to choose its unit' : 'Pick this new material\'s unit';
        sel.dispatchEvent(new Event('change', { bubbles: true }));
      }

      // Refills a row's Unit dropdown from whichever Material Master record its select now holds -
      // called when the material picked in that row changes, so switching materials doesn't leave
      // behind the previous material's unit/lock state.
      function syncRowMaterial(tr, unlocked) {
        var select = tr.querySelector('.po-line-item');
        var opt = select.options[select.selectedIndex];
        var unit = (opt && opt.dataset.unit) || '';
        setRowUnitOptions(tr, unit, !unlocked && !!(opt && opt.value));
      }

      // Each line carries its own GST % (split equally into CGST/SGST for that line) - lines are not
      // forced to share one order-level rate. CGST %/SGST % below are read-only, blended totals derived
      // from the real per-line amounts (mirrors saleorderform.php's recalc()).
      function recalculate() {
        var subtotal = 0, cgstAmt = 0, sgstAmt = 0;
        tbody.querySelectorAll('tr.po-line-row').forEach(function (tr) {
          var qty = parseFloat(tr.querySelector('.po-line-qty').value) || 0;
          var rate = parseFloat(tr.querySelector('.po-line-rate').value) || 0;
          var lineGstPct = parseFloat(tr.querySelector('.po-line-gst').value) || 0;
          var lineTotal = qty * rate;
          var halfGst = lineGstPct / 2;
          subtotal += lineTotal;
          cgstAmt += lineTotal * halfGst / 100;
          sgstAmt += lineTotal * halfGst / 100;
          // Line Total cell shown to the user is tax-inclusive (qty x rate + this line's GST);
          // the Taxable Subtotal/CGST/SGST/Grand Total below still use the pre-tax lineTotal above.
          tr.querySelector('.po-line-total').textContent = fmtInr(lineTotal + lineTotal * lineGstPct / 100);
        });
        subtotal = Math.round(subtotal * 100) / 100;
        cgstAmt = Math.round(cgstAmt * 100) / 100;
        sgstAmt = Math.round(sgstAmt * 100) / 100;
        var cgstRate = subtotal > 0 ? Math.round((cgstAmt / subtotal * 100) * 100) / 100 : 0;
        var sgstRate = subtotal > 0 ? Math.round((sgstAmt / subtotal * 100) * 100) / 100 : 0;
        var grandTotal = Math.round((subtotal + cgstAmt + sgstAmt) * 100) / 100;

        if (cgstInput) cgstInput.value = cgstRate;
        if (sgstInput) sgstInput.value = sgstRate;
        if (subtotalEl) subtotalEl.textContent = fmtInr(subtotal);
        if (cgstPctEl) cgstPctEl.textContent = cgstRate;
        if (cgstAmtEl) cgstAmtEl.textContent = fmtInr(cgstAmt);
        if (sgstPctEl) sgstPctEl.textContent = sgstRate;
        if (sgstAmtEl) sgstAmtEl.textContent = fmtInr(sgstAmt);
        if (grandTotalEl) grandTotalEl.textContent = fmtInr(grandTotal);

        // Advance Amount can never exceed the order's own Grand Total - flagged inline (never silently
        // clamped, so a figure typed while the line items are still being edited isn't yanked out from
        // under the user), same rule server-side validation re-checks on submit.
        var advance = parseFloat(advanceInput && advanceInput.value) || 0;
        if (balanceEl) balanceEl.textContent = fmtInr(Math.max(0, grandTotal - advance));
        if (advanceInput && advanceErrEl) {
          if (advance > grandTotal + 0.005) {
            advanceErrEl.textContent = 'Advance Amount cannot exceed the Final Grand Total (' + fmtInr(grandTotal) + ').';
            advanceErrEl.style.display = '';
            advanceInput.classList.add('is-invalid');
          } else {
            advanceErrEl.style.display = 'none';
            advanceInput.classList.remove('is-invalid');
          }
        }
      }

      if (advanceInput) advanceInput.addEventListener('input', recalculate);

      addBtn.addEventListener('click', function () { addRow(); recalculate(); });
      tbody.addEventListener('click', function (e) {
        var btn = e.target.closest('.po-line-remove');
        if (!btn) return;
        if (tbody.querySelectorAll('tr.po-line-row').length <= 1) {
          var tr = btn.closest('tr');
          var itemSel = tr.querySelector('.po-line-item');
          if (itemSel) itemSel.value = '';
          tr.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
          var gstSel = tr.querySelector('.po-line-gst');
          if (gstSel) gstSel.value = '';
          setRowUnitOptions(tr, '', false);
          rebuildAllRowMaterialOptions();
          recalculate();
          return;
        }
        btn.closest('tr').remove();
        rebuildAllRowMaterialOptions();
        recalculate();
      });
      tbody.addEventListener('input', function (e) {
        if (e.target.classList.contains('po-line-qty') || e.target.classList.contains('po-line-rate')) recalculate();
      });
      // Each line's own GST % selection recalculates independently - it only affects that line's
      // own CGST/SGST amount, not other lines.
      tbody.addEventListener('change', function (e) {
        if (!e.target.classList.contains('po-line-gst')) return;
        recalculate();
      });
      tbody.addEventListener('change', function (e) {
        if (!e.target.classList.contains('po-line-item')) return;
        var tr = e.target.closest('tr');
        // A value not yet in materialsById means this line's dropdown just quick-added a brand-new
        // material (its options were rebuilt server-side, already linked into the selected vendor's
        // supply list) - absorb the refreshed option list so the new material shows under "Vendor's
        // Supply List" everywhere, not just on this one line. That new material has no real unit yet
        // (Material Master defaults it to "Kg"), so unlike picking an already-known material, its Unit
        // field stays freely pickable here instead of locking.
        var isNewMaterial = e.target.value && !materialsById[e.target.value];
        if (isNewMaterial) {
          var list = [];
          Array.prototype.forEach.call(e.target.options, function (o) {
            if (!o.value) return;
            list.push({ id: o.value, name: o.textContent, unit: o.dataset.unit || '' });
          });
          if (list.length) {
            materialsList = list;
            materialsById = {};
            materialsList.forEach(function (m) { materialsById[m.id] = m; });
          }
          var vid = vendorSelect ? vendorSelect.value : '';
          if (vid) {
            var vlines = vendorMaterialsById[vid] || (vendorMaterialsById[vid] = []);
            if (!vlines.some(function (l) { return l.materialId === e.target.value; })) {
              vlines.push({ materialId: e.target.value, qty: 0, rate: 0, gstPct: 0 });
            }
          }
        }
        // Refreshes every line's duplicate guard so a material just picked here is disabled
        // elsewhere, and one just cleared/changed away from becomes pickable again.
        rebuildAllRowMaterialOptions();
        syncRowMaterial(tr, isNewMaterial);
        syncRowVendorDefaults(tr);
        recalculate();
      });
      if (cgstInput) cgstInput.addEventListener('input', recalculate);
      if (sgstInput) sgstInput.addEventListener('input', recalculate);
      syncVendorMaterials();
      recalculate();
      tbody.querySelectorAll('tr.po-line-row').forEach(syncRowMaterial);

      function collectLineItems() {
        var lines = [];
        tbody.querySelectorAll('tr.po-line-row').forEach(function (tr) {
          var select = tr.querySelector('.po-line-item');
          var opt = select.options[select.selectedIndex];
          var materialId = select.value.trim();
          var item = (opt && !opt.disabled) ? opt.textContent.trim() : '';
          var qty = tr.querySelector('.po-line-qty').value.trim();
          var rate = tr.querySelector('.po-line-rate').value.trim();
          var gst = tr.querySelector('.po-line-gst').value.trim();
          var unitSel = tr.querySelector('.po-line-unit');
          var unit = unitSel ? unitSel.value.trim() : '';
          if (item === '' && qty === '' && rate === '') return;
          lines.push({ item: item, qty: qty, rate: rate, materialId: materialId, gst: gst, unit: unit });
        });
        return lines;
      }

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';

        var orderDate = (form.querySelector('input[name="poOrderDate"]').value || '').trim();
        var expDate = (form.querySelector('input[name="poExpectedDate"]').value || '').trim();
        var todayStr = <?= json_encode(today()) ?>;
        var lineItems = collectLineItems();

        if (!vendorSelect || !vendorSelect.value) { showError('Please select a vendor.'); return; }
        var vc = vdFields.contactPerson.value.trim();
        var vemail = vdFields.email.value.trim();
        var valt = vdFields.altPhone.value.trim();
        var vgstin = vdFields.gstin.value.trim();
        var vpan = vdFields.pan.value.trim();
        var vaddr = vdFields.address.value.trim();
        var vcity = vdFields.city.value.trim();
        var vstate = vdFields.state.value.trim();
        var vpin = vdFields.pincode.value.trim();
        if (!vc) { showError('Vendor Contact Person is required.'); return; }
        if (!vemail || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(vemail)) { showError('Please enter a valid vendor email address.'); return; }
        if (valt && !/^\d{10}$/.test(valt)) { showError('Vendor Alternate Phone must be exactly 10 digits.'); return; }
        if (!vgstin || !/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/.test(vgstin.toUpperCase())) { showError('Please enter a valid 15-character vendor GSTIN.'); return; }
        if (vpan && !/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/.test(vpan.toUpperCase())) { showError('Please enter a valid vendor PAN.'); return; }
        if (!vaddr) { showError('Vendor Address is required.'); return; }
        if (!vcity) { showError('Vendor City is required.'); return; }
        if (!vstate) { showError('Vendor State is required.'); return; }
        if (!vpin || !/^\d{6}$/.test(vpin)) { showError('Vendor Pincode must be exactly 6 digits.'); return; }

        var vendorShipSame = vendorShipSameCheck ? vendorShipSameCheck.checked : true;
        if (!vendorShipSame) {
          if (!vendorShipFields.address.value.trim()) { showError('Vendor Shipping Address is required.'); return; }
          if (!vendorShipFields.city.value.trim()) { showError('Vendor Shipping City is required.'); return; }
          if (!vendorShipFields.state.value.trim()) { showError('Vendor Shipping State is required.'); return; }
          if (!/^\d{6}$/.test(vendorShipFields.pincode.value.trim())) { showError('Vendor Shipping Pincode must be exactly 6 digits.'); return; }
        }

        if (!orderDate) {
          showError('Order Date is a mandatory field.');
          return;
        }
        if (!lineItems.length) {
          showError('Please add at least one line item.');
          return;
        }
        var totalQty = 0;
        for (var li = 0; li < lineItems.length; li++) {
          var l = lineItems[li], n = li + 1;
          if (!l.item) { showError('Line ' + n + ': item / material description is required.'); return; }
          if (l.qty === '' || l.qty.indexOf('.') !== -1 || isNaN(l.qty) || !/^\d+$/.test(l.qty) || parseInt(l.qty, 10) <= 0) {
            showError('Line ' + n + ': quantity must not contain decimal values and must be greater than 0.');
            return;
          }
          if (l.rate === '' || isNaN(l.rate) || parseFloat(l.rate) < 0) {
            showError('Line ' + n + ': rate must be a valid non-negative number.');
            return;
          }
          totalQty += parseInt(l.qty, 10);
        }
        // Advance Amount can never exceed the order's own Grand Total - recomputed fresh from the
        // just-collected line items rather than trusted from the summary card's own display text.
        var checkSubtotal = 0, checkCgst = 0, checkSgst = 0;
        lineItems.forEach(function (l) {
          var lQty = parseFloat(l.qty) || 0, lRate = parseFloat(l.rate) || 0, lGst = parseFloat(l.gst) || 0;
          var lTotal = lQty * lRate, halfGst = lGst / 2;
          checkSubtotal += lTotal;
          checkCgst += lTotal * halfGst / 100;
          checkSgst += lTotal * halfGst / 100;
        });
        var checkGrandTotal = Math.round((checkSubtotal + checkCgst + checkSgst) * 100) / 100;
        var advanceVal = parseFloat(advanceInput && advanceInput.value) || 0;
        if (advanceVal > checkGrandTotal + 0.005) {
          showError('Advance Amount cannot exceed the Final Grand Total (' + fmtInr(checkGrandTotal) + ').');
          return;
        }
        var seenMaterialIds = {};
        for (var dli = 0; dli < lineItems.length; dli++) {
          var dmid = lineItems[dli].materialId;
          if (!dmid) continue;
          if (seenMaterialIds[dmid]) { showError('"' + lineItems[dli].item + '" is added on more than one line - each material can only appear once.'); return; }
          seenMaterialIds[dmid] = true;
        }
        var alreadyReceived = <?= json_encode($poReceived) ?>;
        var alreadyReceivedUnit = <?= json_encode($poReceivedUnit) ?>;
        if (isEdit && alreadyReceived > 0 && totalQty < alreadyReceived) {
          showError('Total ordered quantity cannot be reduced below already received quantity (' + alreadyReceived + ' ' + alreadyReceivedUnit + ').');
          return;
        }
        if (!isEdit && expDate && expDate <= todayStr) {
          showError('Expected Date must be a future date.');
          return;
        }

        var skipKeys = ['poLineItem[]', 'poLineQty[]', 'poLineRate[]', 'poLineMaterialId[]'];
        var fd = new FormData(form);
        var payload = {};
        fd.forEach(function (v, k) { if (skipKeys.indexOf(k) === -1) payload[k] = v; });
        payload.lineItems = lineItems;
        payload.poVendorSameShip = vendorShipSame ? '1' : '';

        var url = BASE + '/api/purchaseorders.php' + (isEdit ? '?id=' + encodeURIComponent(poId) : '');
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
              window.location.href = '<?= url('purchaseorders') ?>';
            } else {
              showError(res.data.error || 'Could not save the purchase order.');
            }
          })
          .catch(function () { showError('Could not save the purchase order. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
