<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();
$editId = sales_param(['id', 'customerEditId'], is_post());
$cu = null;
if ($editId !== '') {
    $cu = sales_find_scoped('customers', $editId);
    if (!$cu) {
        flash_error('Customer not found.');
        redirect(url('customers'));
    }
}

$posted = null;

if (is_post()) {
    csrf_verify();
    $name = post('custName');
    $openingBalance = post_num('custOpeningBalance');
    $closingBalance = post_num('custClosingBalance');
    $sameShip = isset($_POST['custSameShip']);
    $bill = str_replace("\r\n", "\n", (string)($_POST['custBillAddr'] ?? ''));
    $ship = str_replace("\r\n", "\n", (string)($_POST['custShipAddr'] ?? ''));
    $city = post('custCity');
    $state = post('custState');
    $pincode = post('custPincode');
    $shipCity = $sameShip ? $city : post('custShipCity');
    $shipState = $sameShip ? $state : post('custShipState');
    $shipPincode = $sameShip ? $pincode : post('custShipPincode');
    $data = [
        'name' => $name,
        'type' => post('custType') ?: 'Company',
        'contactPerson' => post('custContact'),
        'email' => post('custEmail'),
        'phone' => preg_replace('/\D/', '', (string)post('custPhone')),
        'altPhone' => preg_replace('/\D/', '', (string)post('custAltPhone')),
        'gstin' => strtoupper((string)post('custGstin')),
        'pan' => strtoupper((string)post('custPan')),
        'address' => $bill,
        'city' => $city,
        'state' => $state,
        'pincode' => preg_replace('/\D/', '', (string)$pincode),
        'shippingAddress' => $sameShip ? $bill : $ship,
        'shippingCity' => $shipCity,
        'shippingState' => $shipState,
        'shippingPincode' => preg_replace('/\D/', '', (string)$shipPincode),
        'sameShip' => $sameShip ? 1 : 0,
        'creditLimit' => post_num('custCreditLimit'),
        'creditPeriod' => post_num('custCreditPeriod'),
        'paymentTerms' => post('custPaymentTerms'),
        'openingBalance' => $openingBalance,
        'closingBalance' => $closingBalance,
        'notes' => str_replace("\r\n", "\n", (string)($_POST['custNotes'] ?? '')),
    ];
    $error = null;
    if ($name === '') $error = 'Customer name is required';
    elseif (trim($data['contactPerson']) === '') $error = 'Contact person is required';
    elseif ($e = validate_email($data['email'], true, 'Email')) $error = $e;
    elseif ($e = validate_phone($data['phone'], true, 'Phone number')) $error = $e;
    elseif ($data['altPhone'] !== '' && ($e = validate_phone($data['altPhone'], false, 'Alternate phone number'))) $error = $e;
    elseif ($e = validate_gstin($data['gstin'], true, 'GSTIN')) $error = $e;
    elseif ($data['pan'] !== '' && ($e = validate_pan($data['pan'], false, 'PAN'))) $error = $e;
    elseif (trim($bill) === '') $error = 'Billing address is required';
    elseif (trim($data['city']) === '') $error = 'City is required';
    elseif (trim($data['state']) === '') $error = 'State is required';
    elseif ($e = validate_pincode($data['pincode'], true, 'Pincode')) $error = $e;
    elseif (trim($data['shippingAddress']) === '') $error = 'Shipping address is required';
    elseif (trim($data['shippingCity']) === '') $error = 'Shipping city is required';
    elseif (trim($data['shippingState']) === '') $error = 'Shipping state is required';
    elseif ($e = validate_pincode($data['shippingPincode'], true, 'Shipping pincode')) $error = $e;
    elseif ($e = sales_check_lengths([
        'Customer name' => [$name, 150], 'Contact person' => [$data['contactPerson'], 100], 'Email' => [$data['email'], 100],
        'Phone' => [$data['phone'], 30], 'Alternate phone' => [$data['altPhone'], 30], 'GSTIN' => [$data['gstin'], 20], 'PAN' => [$data['pan'], 20],
        'City' => [$data['city'], 60], 'State' => [$data['state'], 60], 'Pincode' => [$data['pincode'], 10],
        'Billing address' => [$bill, 1000], 'Shipping address' => [$data['shippingAddress'], 1000],
        'Shipping city' => [$data['shippingCity'], 60], 'Shipping state' => [$data['shippingState'], 60], 'Shipping pincode' => [$data['shippingPincode'], 10],
        'Notes' => [$data['notes'], 2000],
    ])) $error = $e;
    elseif ($e = sales_check_num(post('custCreditLimit'), 'Credit limit', 0, 9999999999)) $error = $e;
    elseif ($e = sales_check_num(post('custCreditPeriod'), 'Credit period', 0, 3650)) $error = $e;
    elseif ($e = sales_check_num(post('custOpeningBalance'), 'Opening balance', -9999999999, 9999999999)) $error = $e;
    elseif ($e = sales_check_num(post('custClosingBalance'), 'Closing balance', -9999999999, 9999999999)) $error = $e;
    elseif ($closingBalance > $openingBalance) $error = 'Closing balance cannot be greater than opening balance';
    else {
        $lname = mb_strtolower($name);
        foreach (db_scoped('customers') as $other) {
            if (($other['id'] ?? '') !== ($cu['id'] ?? null) && mb_strtolower(trim((string)($other['name'] ?? ''))) === $lname) {
                $error = 'A customer named "' . $other['name'] . '" already exists';
                break;
            }
        }
    }
    if ($error) {
        flash_error($error);
        $posted = $data + ['sameShip' => $sameShip];
    } else {
        try {
            if ($cu) {
                $openingDelta = $openingBalance - sales_num($cu['openingBalance'] ?? 0);
                $closingDelta = $closingBalance - sales_num($cu['closingBalance'] ?? 0);
                $delta = $openingDelta - $closingDelta;
                $rec = array_merge($cu, $data, ['outstanding' => sales_num($cu['outstanding'] ?? 0) + $delta]);
                db_save('customers', $rec);
                flash_success('Customer updated');
            } else {
                db_tx(function () use ($data, $co, $openingBalance, $closingBalance, $name) {
                    $id = sales_next_customer_id();
                    if (db_find('customers', $id)) throw new RuntimeException('Customer id clash, please retry');
                    db_save('customers', array_merge($data, ['id' => $id, 'companyId' => $co['id'], 'outstanding' => $openingBalance - $closingBalance, 'createdDate' => today()]));
                });
                flash_success('Customer "' . $name . '" added');
            }
            redirect(url('customers'));
        } catch (Throwable $ex) {
            flash_error('Could not save customer. Please check the values and try again.');
            $posted = $data + ['sameShip' => $sameShip];
        }
    }
}
// Values shown in the form
$v = $posted ?? ($cu ?? []);
$val = fn($k) => (string)($v[$k] ?? '');
$sameShip = $posted ? (bool)$posted['sameShip'] : (!empty($cu['sameShip']));
$termsOpts = sales_payment_terms_options();
$curTerms = ($cu || $posted) ? ($v['paymentTerms'] ?? '') : '';
if ($curTerms !== '' && !in_array($curTerms, $termsOpts, true)) $termsOpts[] = $curTerms;
$typeOpts = sales_customer_type_options();
$curType = $v['type'] ?? '';
if ($curType !== '' && !in_array($curType, $typeOpts, true)) $typeOpts[] = $curType;
$isEdit = (bool)$cu;

layout_start('customers');
?>
    <div class="page-head"><div><h3><?= $isEdit ? 'Edit Customer' : 'Add New Customer' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp">
     <form method="post" id="customerForm" action="<?= h(url('customerform')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= h($cu['id'] ?? '') ?>">
      <div id="customerFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3">
        <div class="col-7"><label class="form-label">CUSTOMER / COMPANY NAME *</label><input class="form-control" name="custName" value="<?= h($val('name')) ?>" placeholder="e.g. Ashok Leyland Ltd" required></div>
        <div class="col-2"><label class="form-label">TYPE</label><select class="form-select" name="custType" <?= managed_select_attrs('customerType') ?>><?php foreach ($typeOpts as $t): ?><option <?= $curType === $t ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select></div>
        <div class="col-3"><label class="form-label">PHONE *</label><input class="form-control" name="custPhone" id="custPhone" maxlength="10" inputmode="numeric" value="<?= h($val('phone')) ?>" placeholder="10-digit mobile number" required></div>
        <div class="col-4"><label class="form-label">CONTACT PERSON *</label><input class="form-control" name="custContact" value="<?= h($val('contactPerson')) ?>" placeholder="Contact person name" required></div>
        <div class="col-4"><label class="form-label">EMAIL *</label><input type="email" class="form-control" name="custEmail" id="custEmail" value="<?= h($val('email')) ?>" placeholder="email@company.com" required></div>
        <div class="col-4"><label class="form-label">ALTERNATE PHONE</label><input class="form-control" name="custAltPhone" id="custAltPhone" maxlength="10" inputmode="numeric" value="<?= h($val('altPhone')) ?>" placeholder="Optional 10-digit mobile number"></div>
        <div class="col-4"><label class="form-label">GSTIN *</label><input class="form-control mono" name="custGstin" id="custGstin" maxlength="15" value="<?= h($val('gstin')) ?>" placeholder="33AAACA1234B1Z9" required></div>
        <div class="col-4"><label class="form-label">PAN</label><input class="form-control mono" name="custPan" id="custPan" maxlength="10" value="<?= h($val('pan')) ?>" placeholder="AAACA1234B"></div>
        <div class="col-4"><label class="form-label">PAYMENT TERMS</label>
          <select class="form-select" name="custPaymentTerms" <?= managed_select_attrs('paymentTerms') ?>><?php foreach ($termsOpts as $t): ?><option <?= $curTerms === $t ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select>
        </div>
        <div class="col-12"><label class="form-label">BILLING ADDRESS *</label><textarea class="form-control" name="custBillAddr" id="custBillAddr" rows="2" placeholder="Full billing address" required><?= h($val('address')) ?></textarea></div>
        <div class="col-4"><label class="form-label">CITY *</label><input class="form-control" name="custCity" id="custCity" value="<?= h($val('city')) ?>" placeholder="Enter city" data-combobox="off" autocomplete="off" required></div>
        <div class="col-4"><label class="form-label">STATE *</label><input class="form-control" name="custState" id="custState" value="<?= h($val('state')) ?>" placeholder="Type or select state" data-combobox="state" autocomplete="off" required></div>
        <div class="col-4"><label class="form-label">PINCODE *</label><input class="form-control mono" name="custPincode" id="custPincode" maxlength="6" inputmode="numeric" value="<?= h($val('pincode')) ?>" placeholder="641021" required></div>
        <div class="col-12">
          <div class="form-check"><input class="form-check-input" type="checkbox" name="custSameShip" id="custSameShip" value="1" <?= $sameShip ? 'checked' : '' ?>><label class="form-check-label" for="custSameShip" style="font-size:12px">Shipping address same as billing</label></div>
        </div>
        <div class="col-12"><label class="form-label">SHIPPING ADDRESS *</label><textarea class="form-control" name="custShipAddr" id="custShipAddr" rows="2" placeholder="Shipping address" <?= $sameShip ? 'readonly' : '' ?> required><?= h($sameShip ? ($val('address') ?: $val('shippingAddress')) : $val('shippingAddress')) ?></textarea></div>
        <div class="col-4"><label class="form-label">SHIPPING CITY *</label><input class="form-control" name="custShipCity" id="custShipCity" value="<?= h($sameShip ? ($val('city') ?: $val('shippingCity')) : $val('shippingCity')) ?>" placeholder="Enter city" data-combobox="off" autocomplete="off" <?= $sameShip ? 'readonly' : '' ?> required></div>
        <div class="col-4"><label class="form-label">SHIPPING STATE *</label><input class="form-control" name="custShipState" id="custShipState" value="<?= h($sameShip ? ($val('state') ?: $val('shippingState')) : $val('shippingState')) ?>" placeholder="Type or select state" data-combobox="state" autocomplete="off" <?= $sameShip ? 'readonly' : '' ?> required></div>
        <div class="col-4"><label class="form-label">SHIPPING PINCODE *</label><input class="form-control mono" name="custShipPincode" id="custShipPincode" maxlength="6" inputmode="numeric" value="<?= h($sameShip ? ($val('pincode') ?: $val('shippingPincode')) : $val('shippingPincode')) ?>" placeholder="641021" <?= $sameShip ? 'readonly' : '' ?> required></div>
        <div class="col-4"><label class="form-label">CREDIT LIMIT (₹)</label><input type="number" step="any" class="form-control" name="custCreditLimit" value="<?= h($v ? ($v['creditLimit'] ?? 0) : '') ?>" placeholder="0"></div>
        <div class="col-4"><label class="form-label">CREDIT PERIOD (Days)</label><input type="number" step="any" class="form-control" name="custCreditPeriod" value="<?= h($v ? ($v['creditPeriod'] ?? 0) : '') ?>" placeholder="0"></div>
        <div class="col-4"><label class="form-label">OPENING BALANCE (₹)</label><input type="number" step="any" class="form-control" name="custOpeningBalance" id="custOpeningBalance" value="<?= h(!empty($v['openingBalance']) ? $v['openingBalance'] : '') ?>" placeholder="0" title="The amount owed when this customer's records started — added to their Outstanding balance."></div>
        <div class="col-4">
          <label class="form-label">CLOSING BALANCE (₹)</label>
          <input type="number" step="any" class="form-control" name="custClosingBalance" id="custClosingBalance" value="<?= h(!empty($v['closingBalance']) ? $v['closingBalance'] : '') ?>" placeholder="0" title="Amount already settled — subtracted from their Outstanding balance.">
          <div class="invalid-feedback" id="custClosingBalanceError" style="display:none;color:#dc3545;font-size:12px;margin-top:4px">Closing balance cannot be greater than Opening balance.</div>
        </div>
        <div class="col-12"><label class="form-label">NOTES</label><textarea class="form-control" name="custNotes" rows="2" placeholder="Any special notes about this customer"><?= h($val('notes')) ?></textarea></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $isEdit ? 'Save Customer' : 'Add Customer' ?></button>
        <a class="btn-soft" href="<?= h(url('customers')) ?>" style="text-decoration:none">Cancel</a>
      </div>
     </form>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var form = document.getElementById('customerForm');
  var errBox = document.getElementById('customerFormError');
  var isEdit = <?= json_encode($isEdit) ?>;
  var custId = <?= json_encode($cu['id'] ?? '') ?>;
  var sameShipCheck = document.getElementById('custSameShip');
  var billAddr = document.getElementById('custBillAddr') || form.querySelector('[name="custBillAddr"]');
  var billCity = document.getElementById('custCity') || form.querySelector('[name="custCity"]');
  var billState = document.getElementById('custState') || form.querySelector('[name="custState"]');
  var billPincode = document.getElementById('custPincode') || form.querySelector('[name="custPincode"]');

  var shipAddr = document.getElementById('custShipAddr') || form.querySelector('[name="custShipAddr"]');
  var shipCity = document.getElementById('custShipCity') || form.querySelector('[name="custShipCity"]');
  var shipState = document.getElementById('custShipState') || form.querySelector('[name="custShipState"]');
  var shipPincode = document.getElementById('custShipPincode') || form.querySelector('[name="custShipPincode"]');

  function syncShippingFields() {
    if (!sameShipCheck) return;
    var checked = sameShipCheck.checked;
    if (checked) {
      if (shipAddr && billAddr) shipAddr.value = billAddr.value;
      if (shipCity && billCity) shipCity.value = billCity.value;
      if (shipState && billState) shipState.value = billState.value;
      if (shipPincode && billPincode) shipPincode.value = billPincode.value;
    }
    if (shipAddr) shipAddr.readOnly = checked;
    if (shipCity) shipCity.readOnly = checked;
    if (shipState) shipState.readOnly = checked;
    if (shipPincode) shipPincode.readOnly = checked;
  }

  if (sameShipCheck) {
    sameShipCheck.addEventListener('change', function () {
      syncShippingFields();
      if (!this.checked && shipAddr) {
        shipAddr.focus();
      }
    });

    [billAddr, billCity, billState, billPincode].forEach(function (el) {
      if (!el) return;
      el.addEventListener('input', function () {
        if (sameShipCheck.checked) syncShippingFields();
      });
      el.addEventListener('change', function () {
        if (sameShipCheck.checked) syncShippingFields();
      });
    });

    syncShippingFields();
  }

  var openInput = document.getElementById('custOpeningBalance') || form.querySelector('[name="custOpeningBalance"]');
  var closeInput = document.getElementById('custClosingBalance') || form.querySelector('[name="custClosingBalance"]');
  var closeError = document.getElementById('custClosingBalanceError');

  function validateClosingBalance(report) {
    if (!closeInput || !openInput) return true;
    var openRaw = openInput.value.trim();
    var openVal = openRaw === '' ? 0 : parseFloat(openRaw);
    if (isNaN(openVal)) openVal = 0;

    var closeRaw = closeInput.value.trim();
    if (closeRaw === '') {
      closeInput.classList.remove('is-invalid');
      closeInput.setCustomValidity('');
      if (closeError) {
        closeError.textContent = '';
        closeError.style.display = 'none';
      }
      return true;
    }

    var closeVal = parseFloat(closeRaw);
    if (!isNaN(closeVal) && closeVal > openVal) {
      var msg = 'Closing balance cannot be greater than Opening balance (₹' + openVal.toLocaleString('en-IN') + ').';
      closeInput.classList.add('is-invalid');
      closeInput.setCustomValidity(msg);
      if (closeError) {
        closeError.textContent = msg;
        closeError.style.display = 'block';
      }
      if (report) {
        closeInput.reportValidity();
      }
      return false;
    } else {
      closeInput.classList.remove('is-invalid');
      closeInput.setCustomValidity('');
      if (closeError) {
        closeError.textContent = '';
        closeError.style.display = 'none';
      }
      return true;
    }
  }

  if (closeInput && openInput) {
    closeInput.addEventListener('input', function () { validateClosingBalance(false); });
    closeInput.addEventListener('change', function () { validateClosingBalance(false); });
    openInput.addEventListener('input', function () {
      if (closeInput.value.trim() !== '') validateClosingBalance(false);
    });
    openInput.addEventListener('change', function () {
      if (closeInput.value.trim() !== '') validateClosingBalance(false);
    });
  }

  function showError(msg) {
    errBox.textContent = msg;
    errBox.style.display = '';
    errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    errBox.style.display = 'none';

    var nameInput = form.querySelector('[name="custName"]');
    var contactInput = form.querySelector('[name="custContact"]');
    var phoneInput = form.querySelector('[name="custPhone"]');
    var altPhoneInput = form.querySelector('[name="custAltPhone"]');
    var emailInput = form.querySelector('[name="custEmail"]');
    var gstinInput = form.querySelector('[name="custGstin"]');
    var panInput = form.querySelector('[name="custPan"]');
    var billInput = form.querySelector('[name="custBillAddr"]');
    var cityInput = form.querySelector('[name="custCity"]');
    var stateInput = form.querySelector('[name="custState"]');
    var pincodeInput = form.querySelector('[name="custPincode"]');

    if (!nameInput.value.trim()) {
      showError('Customer Name is a mandatory field.');
      nameInput.focus();
      return;
    }
    if (!contactInput.value.trim()) {
      showError('Contact Person is a mandatory field.');
      contactInput.focus();
      return;
    }
    if (!phoneInput || !phoneInput.value.trim()) {
      showError('Phone number is a mandatory field.');
      if (phoneInput) phoneInput.focus();
      return;
    }
    if (!/^\d{10}$/.test(phoneInput.value.trim())) {
      showError('Phone number must be exactly 10 digits (numbers only).');
      phoneInput.focus();
      return;
    }
    if (altPhoneInput && altPhoneInput.value.trim() && !/^\d{10}$/.test(altPhoneInput.value.trim())) {
      showError('Alternate phone number must be exactly 10 digits (numbers only).');
      altPhoneInput.focus();
      return;
    }
    if (!emailInput.value.trim()) {
      showError('Email is a mandatory field.');
      emailInput.focus();
      return;
    }
    if (!/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/.test(emailInput.value.trim())) {
      showError('Please enter a valid email address (e.g. name@company.com).');
      emailInput.focus();
      return;
    }
    if (!gstinInput.value.trim()) {
      showError('GSTIN is a mandatory field.');
      gstinInput.focus();
      return;
    }
    if (!/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/i.test(gstinInput.value.trim())) {
      showError('Invalid GSTIN format. GSTIN must be 15 characters (e.g. 33AAAAA0000A1Z5).');
      gstinInput.focus();
      return;
    }
    if (panInput && panInput.value.trim() && !/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/i.test(panInput.value.trim())) {
      showError('Invalid PAN format. PAN must be 10 characters (e.g. ABCDE1234F: 5 letters, 4 digits, 1 letter).');
      panInput.focus();
      return;
    }
    if (!billInput.value.trim()) {
      showError('Billing Address is a mandatory field.');
      billInput.focus();
      return;
    }
    if (!cityInput.value.trim()) {
      showError('City is a mandatory field.');
      cityInput.focus();
      return;
    }
    if (!stateInput.value.trim()) {
      showError('State is a mandatory field.');
      stateInput.focus();
      return;
    }
    if (!pincodeInput.value.trim()) {
      showError('Pincode is a mandatory field.');
      pincodeInput.focus();
      return;
    }
    if (!/^\d{6}$/.test(pincodeInput.value.trim())) {
      showError('Pincode must be exactly 6 digits.');
      pincodeInput.focus();
      return;
    }

    var sameShip = sameShipCheck && sameShipCheck.checked;
    if (sameShip) {
      if (shipAddr && billInput) shipAddr.value = billInput.value;
      if (shipCity && cityInput) shipCity.value = cityInput.value;
      if (shipState && stateInput) shipState.value = stateInput.value;
      if (shipPincode && pincodeInput) shipPincode.value = pincodeInput.value;
    } else {
      if (!shipAddr || !shipAddr.value.trim()) {
        showError('Shipping Address is a mandatory field.');
        if (shipAddr) shipAddr.focus();
        return;
      }
      if (!shipCity || !shipCity.value.trim()) {
        showError('Shipping City is a mandatory field.');
        if (shipCity) shipCity.focus();
        return;
      }
      if (!shipState || !shipState.value.trim()) {
        showError('Shipping State is a mandatory field.');
        if (shipState) shipState.focus();
        return;
      }
      if (!shipPincode || !shipPincode.value.trim()) {
        showError('Shipping Pincode is a mandatory field.');
        if (shipPincode) shipPincode.focus();
        return;
      }
      if (!/^\d{6}$/.test(shipPincode.value.trim())) {
        showError('Shipping Pincode must be exactly 6 digits.');
        shipPincode.focus();
        return;
      }
    }

    if (!validateClosingBalance(true)) {
      closeInput.focus();
      return;
    }
    var fd = new FormData(form);
    var payload = {};
    fd.forEach(function (v, k) { payload[k] = v; });
    payload.custShipAddr = shipAddr ? shipAddr.value : '';
    payload.custShipCity = shipCity ? shipCity.value : '';
    payload.custShipState = shipState ? shipState.value : '';
    payload.custShipPincode = shipPincode ? shipPincode.value : '';
    // checkbox isn't included by FormData when unchecked
    payload.custSameShip = sameShip ? '1' : '';

    var url = BASE + '/api/customers.php' + (isEdit ? '?id=' + encodeURIComponent(custId) : '');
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
          window.location.href = '<?= url('customers') ?>';
        } else {
          showError(res.data.error || 'Could not save customer.');
        }
      })
      .catch(function () { showError('Could not save customer. Please check your connection and try again.'); });
  });
})();
</script>
<?php layout_end();
