<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_register_unit_option() when a material's unit is edited from the supply-list row
require_login();

$co = current_company();
$id = purchasing_id('vendorEditId');
$v = $id !== '' ? purchasing_require('vendors', $id, 'vendors', 'Vendor') : null;

$materials = db_scoped('rawMaterials');
usort($materials, fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
$materialById = [];
foreach ($materials as $m) $materialById[(string)$m['id']] = $m;
$prefillLines = $v ? purchasing_vendor_material_lines($v['id']) : [];
$unitOptions = stock_unit_options();

if (is_post()) {
    csrf_verify();
    $name = post('vendorName');
    $phone = preg_replace('/\D/', '', (string)post('vendorPhone'));
    $altPhone = preg_replace('/\D/', '', (string)post('vendorAltPhone'));
    $gstin = strtoupper((string)post('vendorGstin'));
    $pan = strtoupper((string)post('vendorPan'));
    $pincode = preg_replace('/\D/', '', (string)post('vendorPincode'));
    $vendorDate = trim((string)post('vendorDate'));
    // vendorMaterialId[]/Rate[] are parallel arrays, one entry per supply-list row (mirrors the
    // Purchase Order item table's layout). Rate is a per-vendor reference only - not tied to any
    // order - so it's optional and defaults to 0 when left blank. Qty/GST% aren't editable from this
    // form; each line keeps whatever qty/gstPct it already had (auto-linked from a Purchase Order,
    // see purchasing_link_vendor_material()) so re-saving the vendor never wipes that out.
    $existingByMaterial = [];
    foreach ($prefillLines as $pl) $existingByMaterial[$pl['materialId']] = $pl;
    $rawMaterialIds = (array)($_POST['vendorMaterialId'] ?? []);
    $rawRates = (array)($_POST['vendorMaterialRate'] ?? []);
    // vendorMaterialUnit[] lets this row's Unit be corrected right from the supply list - it edits that
    // material's own Unit in Material Master (the single value used everywhere else: Purchase Orders,
    // Inventory, GRN, etc.), not a vendor-specific override. Left blank, the material's unit is untouched.
    $rawUnits = (array)($_POST['vendorMaterialUnit'] ?? []);
    $materialIds = [];
    $materialLines = [];
    $materialUnitEdits = [];
    foreach ($rawMaterialIds as $i => $mid) {
        $mid = trim((string)$mid);
        if ($mid === '') continue;
        $materialIds[] = $mid;
        $unitEdit = isset($rawUnits[$i]) ? trim((string)$rawUnits[$i]) : '';
        $materialLines[] = [
            'materialId' => $mid,
            'rate' => isset($rawRates[$i]) ? trim((string)$rawRates[$i]) : '',
            'qty' => $existingByMaterial[$mid]['qty'] ?? 0,
            'gstPct' => $existingByMaterial[$mid]['gstPct'] ?? 0,
            'unitInput' => $unitEdit,
        ];
        if ($unitEdit !== '') $materialUnitEdits[$mid] = $unitEdit;
    }
    $uniqueMaterialIds = array_values(array_unique($materialIds));
    $sameShip = isset($_POST['vendorSameShip']);
    $address = post('vendorAddress');
    $city = post('vendorCity');
    $state = post('vendorState');
    $shipAddress = $sameShip ? $address : post('vendorShipAddress');
    $shipCity = $sameShip ? $city : post('vendorShipCity');
    $shipState = $sameShip ? $state : post('vendorShipState');
    $shipPincode = $sameShip ? $pincode : preg_replace('/\D/', '', (string)post('vendorShipPincode'));
    $data = [
        'name' => $name, 'phone' => $phone,
        'contactPerson' => post('vendorContact'),
        'email' => post('vendorEmail'),
        'altPhone' => $altPhone,
        'gstin' => $gstin,
        'pan' => $pan,
        'openingBalance' => post_num('vendorOpeningBalance'),
        'address' => $address,
        'city' => $city,
        'state' => $state,
        'pincode' => $pincode,
        'shippingAddress' => $shipAddress,
        'shippingCity' => $shipCity,
        'shippingState' => $shipState,
        'shippingPincode' => $shipPincode,
        'sameShip' => $sameShip ? 1 : 0,
        'createdDate' => $vendorDate !== '' ? $vendorDate : ($v['createdDate'] ?? today()),
        'termsConditions' => trim((string)($_POST['vendorTerms'] ?? '')),
    ];
    $err = null;
    if ($name === '') $err = 'Vendor name is required';
    elseif ($e = validate_phone($phone, true, 'Phone number')) $err = $e;
    elseif ($e = validate_phone($altPhone, false, 'Alternate phone number')) $err = $e;
    elseif ($data['email'] !== '' && ($e = validate_email($data['email'], false, 'Email'))) $err = $e;
    elseif ($gstin !== '' && ($e = validate_gstin($gstin, false, 'GSTIN'))) $err = $e;
    elseif ($pan !== '' && ($e = validate_pan($pan, false, 'PAN'))) $err = $e;
    elseif ($pincode !== '' && ($e = validate_pincode($pincode, false, 'Pincode'))) $err = $e;
    elseif ($shipPincode !== '' && ($e = validate_pincode($shipPincode, false, 'Shipping pincode'))) $err = $e;
    elseif ($vendorDate !== '' && !purchasing_date_ok($vendorDate)) $err = 'Date is not a valid date';
    else $err = purchasing_first_error([
        purchasing_len_error($name, 'Vendor name', 150),
        purchasing_len_error($data['contactPerson'], 'Contact person', 100),
        purchasing_len_error($data['email'], 'Email', 100),
        purchasing_len_error($phone, 'Phone number', 30),
        purchasing_len_error($altPhone, 'Alternate phone number', 30),
        purchasing_len_error($data['gstin'], 'GSTIN', 20),
        purchasing_len_error($data['pan'], 'PAN', 20),
        purchasing_len_error($data['address'], 'Address', 2000),
        purchasing_len_error($data['city'], 'City', 60),
        purchasing_len_error($data['state'], 'State', 60),
        purchasing_len_error($pincode, 'Pincode', 10),
        purchasing_len_error($data['shippingAddress'], 'Shipping address', 2000),
        purchasing_len_error($data['shippingCity'], 'Shipping city', 60),
        purchasing_len_error($data['shippingState'], 'Shipping state', 60),
        purchasing_len_error($shipPincode, 'Shipping pincode', 10),
        purchasing_len_error($data['termsConditions'], 'Terms & conditions', 5000),
        purchasing_num_error(post('vendorOpeningBalance'), 'Opening balance', 0, 9999999999, false),
    ]);
    if ($err === null) {
        if (!$uniqueMaterialIds) {
            $err = $materials ? 'Please add at least one item/material to the supply list' : 'Please add a material in Material Master first';
        } elseif (count($materialIds) !== count($uniqueMaterialIds)) {
            $err = 'Duplicate materials selected in the item / material supply list';
        } else {
            foreach ($materialLines as $n => $line) {
                if (!purchasing_company_material($line['materialId'])) { $err = 'One of the selected supply-list materials was not found in Material Master'; break; }
                if ($e = purchasing_num_error($line['rate'], 'Item ' . ($n + 1) . ' rate', 0, 9999999999, false)) { $err = $e; break; }
                $unitEdit = $materialUnitEdits[$line['materialId']] ?? '';
                if ($unitEdit !== '' && ($e = purchasing_len_error($unitEdit, 'Item ' . ($n + 1) . ' unit', 20))) { $err = $e; break; }
            }
        }
    }
    if ($err !== null) {
        flash_error($err);
    } else {
        if ($v) {
            // outstanding (what's still owed to this vendor) tracks openingBalance minus any payments
            // already made - shift it by exactly the opening balance's own change, mirroring how
            // api/customers.php keeps customers' outstanding in sync with their opening/closing balance edits.
            $openingDelta = (float)$data['openingBalance'] - (float)($v['openingBalance'] ?? 0);
            $data['outstanding'] = max(0, (float)($v['outstanding'] ?? 0) + $openingDelta);
            db_save('vendors', array_merge($v, $data));
            $vendorId = $v['id'];
            flash_success('Vendor updated');
        } else {
            $vendorId = uid('V');
            $data['outstanding'] = (float)$data['openingBalance'];
            db_save('vendors', array_merge(['id' => $vendorId, 'companyId' => $co['id']], $data));
            flash_success('Vendor ' . $name . ' added');
        }
        purchasing_save_vendor_materials($co['id'], $vendorId, $materialLines);
        foreach ($materialUnitEdits as $mid => $newUnit) {
            $mat = $materialById[$mid] ?? null;
            if ($mat && (string)($mat['unit'] ?? '') !== $newUnit) {
                db_save('rawMaterials', array_merge($mat, ['unit' => $newUnit]));
                stock_register_unit_option($newUnit);
            }
        }
        redirect(url('vendors'));
    }
    // validation failed: redisplay posted values
    $v = array_merge($v ?? [], $data);
    $v['id'] = $id;
    $prefillLines = $materialLines;
}

layout_start('vendors');
$f = fn($k) => h($v[$k] ?? '');
?>
    <div class="page-head"><div><h3><?= $id !== '' ? 'Edit Vendor' : 'Add New Vendor' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" class="card-pp">
      <?= csrf_field() ?>
      <div class="row g-3">
        <div class="col-5"><label class="form-label">VENDOR NAME *</label><input class="form-control" name="vendorName" value="<?= $f('name') ?>" placeholder="e.g. SAIL Steel Distributors" required></div>
        <div class="col-3"><label class="form-label">PHONE *</label><input class="form-control" name="vendorPhone" id="vendorPhone" maxlength="10" inputmode="numeric" value="<?= $f('phone') ?>" placeholder="10-digit mobile number" required></div>
        <div class="col-4"><label class="form-label">CONTACT PERSON</label><input class="form-control" name="vendorContact" value="<?= $f('contactPerson') ?>" placeholder="Contact person name"></div>
        <div class="col-4"><label class="form-label">EMAIL</label><input type="email" class="form-control" name="vendorEmail" id="vendorEmail" value="<?= $f('email') ?>" placeholder="email@company.com"></div>
        <div class="col-4"><label class="form-label">ALTERNATE PHONE</label><input class="form-control" name="vendorAltPhone" id="vendorAltPhone" maxlength="10" inputmode="numeric" value="<?= $f('altPhone') ?>" placeholder="Optional 10-digit mobile number"></div>
        <div class="col-4"><label class="form-label">GSTIN</label><input class="form-control mono" name="vendorGstin" id="vendorGstin" maxlength="15" value="<?= $f('gstin') ?>" placeholder="15-digit GSTIN (e.g. 33AAAAA0000A1Z5)"></div>
        <div class="col-4"><label class="form-label">PAN</label><input class="form-control mono" name="vendorPan" id="vendorPan" maxlength="10" value="<?= $f('pan') ?>" placeholder="AAACA1234B"></div>
        <div class="col-4"><label class="form-label">OPENING BALANCE (₹)</label><input type="number" step="any" class="form-control" name="vendorOpeningBalance" value="<?= h(!empty($v['openingBalance']) ? $v['openingBalance'] : '') ?>" placeholder="0" title="Amount already owed to this vendor before using this system"></div>
        <div class="col-4"><label class="form-label">DATE</label><input type="date" class="form-control" name="vendorDate" value="<?= h(($v['createdDate'] ?? '') ?: today()) ?>"></div>
        <div class="col-12"><label class="form-label">ADDRESS</label><input class="form-control" name="vendorAddress" id="vendorAddress" value="<?= $f('address') ?>" placeholder="Full billing address"></div>
        <div class="col-4"><label class="form-label">CITY</label><input class="form-control" name="vendorCity" id="vendorCity" value="<?= $f('city') ?>" placeholder="Enter city" data-combobox="off" autocomplete="off"></div>
        <div class="col-4"><label class="form-label">STATE</label><input class="form-control" name="vendorState" id="vendorState" value="<?= $f('state') ?>" placeholder="Type or select state" data-combobox="state" autocomplete="off"></div>
        <div class="col-4"><label class="form-label">PINCODE</label><input class="form-control mono" name="vendorPincode" id="vendorPincode" maxlength="6" inputmode="numeric" value="<?= $f('pincode') ?>" placeholder="641021"></div>

        <div class="col-12">
          <div class="form-check"><input class="form-check-input" type="checkbox" name="vendorSameShip" id="vendorSameShip" value="1" <?= !empty($v['sameShip']) ? 'checked' : '' ?>>
            <label class="form-check-label" for="vendorSameShip" style="font-size:12px">Shipping address same as billing</label></div>
        </div>
        <?php $shipSame = !empty($v['sameShip']); ?>
        <div class="col-12"><label class="form-label">SHIPPING ADDRESS</label><input class="form-control" name="vendorShipAddress" id="vendorShipAddress" value="<?= h($shipSame ? ($v['address'] ?? '') : ($v['shippingAddress'] ?? '')) ?>" placeholder="Where this vendor ships/dispatches from, if different" <?= $shipSame ? 'readonly' : '' ?>></div>
        <div class="col-4"><label class="form-label">SHIPPING CITY</label><input class="form-control" name="vendorShipCity" id="vendorShipCity" value="<?= h($shipSame ? ($v['city'] ?? '') : ($v['shippingCity'] ?? '')) ?>" placeholder="Enter city" data-combobox="off" autocomplete="off" <?= $shipSame ? 'readonly' : '' ?>></div>
        <div class="col-4"><label class="form-label">SHIPPING STATE</label><input class="form-control" name="vendorShipState" id="vendorShipState" value="<?= h($shipSame ? ($v['state'] ?? '') : ($v['shippingState'] ?? '')) ?>" placeholder="Type or select state" data-combobox="state" autocomplete="off" <?= $shipSame ? 'readonly' : '' ?>></div>
        <div class="col-4"><label class="form-label">SHIPPING PINCODE</label><input class="form-control mono" name="vendorShipPincode" id="vendorShipPincode" maxlength="6" inputmode="numeric" value="<?= h($shipSame ? ($v['pincode'] ?? '') : ($v['shippingPincode'] ?? '')) ?>" placeholder="641021" <?= $shipSame ? 'readonly' : '' ?>></div>

        <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Material Supply List</div></div>
        <div class="col-12">
          <label class="form-label">MATERIAL SUPPLY LIST *</label>
          <?php if (!$materials): ?><div style="font-size:11px;color:var(--pp-stone-500);margin-bottom:4px">No materials in Material Master yet &mdash; <a href="<?= h(url('materialform')) ?>">add one first</a>.</div><?php endif; ?>
          <div class="table-responsive">
            <table class="pp-table" id="vendorMaterialsTable">
              <thead><tr>
                <th style="min-width:200px">Material (from Material Master)</th>
                <th style="width:70px">Unit</th>
                <th style="width:130px">Rate (₹)</th>
                <th style="width:36px"></th>
              </tr></thead>
              <tbody id="vendorMaterialsBody">
                <?php $rowLines = $prefillLines ?: [['materialId' => '', 'rate' => '']]; foreach ($rowLines as $rl):
                    $rmid = (string)($rl['materialId'] ?? '');
                    $rowMaterial = $rmid !== '' ? ($materialById[$rmid] ?? null) : null;
                    // Locked = this row already points at a known Material Master record, so its Unit is
                    // shown but not reassignable here (it's set via Material Master, or when the material
                    // is first created). Unlocked only for a brand-new row / a material just added via the
                    // "Add new material" quick-add, which has no real unit yet.
                    $rowLocked = $rowMaterial !== null;
                    $rowSelectedUnit = ($rl['unitInput'] ?? '') !== '' ? $rl['unitInput'] : (string)($rowMaterial['unit'] ?? '');
                    $rowUnitOpts = $unitOptions;
                    if ($rowSelectedUnit !== '' && !in_array($rowSelectedUnit, $rowUnitOpts, true)) $rowUnitOpts[] = $rowSelectedUnit;
                ?>
                <tr class="vendor-material-row">
                  <td>
                    <select class="form-select vendor-material-select" name="vendorMaterialId[]" data-crud="<?= h(url('pooptions')) ?>" data-crud-key="material" data-quick-placeholder="Add new material" data-csrf="<?= h(csrf_token()) ?>">
                      <option value="" disabled <?= $rmid === '' ? 'selected' : '' ?>>Select Material...</option>
                      <?php foreach ($materials as $m): ?><option value="<?= h($m['id']) ?>" data-unit="<?= h($m['unit'] ?? '') ?>" <?= $rmid === (string)$m['id'] ? 'selected' : '' ?>><?= h($m['name'] ?? '') ?></option><?php endforeach; ?>
                    </select>
                  </td>
                  <td>
                    <select class="form-select vendor-material-unit" name="vendorMaterialUnit[]" <?= $rowLocked ? '' : managed_select_attrs('materialUnits') ?> title="<?= h($rowLocked ? 'Set via Material Master — add a new material to choose its unit' : "Pick this new material's unit") ?>">
                      <?php foreach ($rowUnitOpts as $u): ?><option value="<?= h($u) ?>" <?= ($rowLocked && $u !== $rowSelectedUnit) ? 'disabled' : '' ?> <?= $u === $rowSelectedUnit ? 'selected' : '' ?>><?= h($u) ?></option><?php endforeach; ?>
                    </select>
                  </td>
                  <td><input type="number" step="any" min="0" class="form-control vendor-material-rate" name="vendorMaterialRate[]" value="<?= h($rl['rate'] !== '' && $rl['rate'] !== null && (float)$rl['rate'] != 0 ? $rl['rate'] : '') ?>" placeholder="0.00"></td>
                  <td style="text-align:center"><button type="button" class="icon-btn vendor-material-remove" title="Remove item"><i class="fa-solid fa-xmark"></i></button></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <button type="button" class="btn-soft" id="vendorAddMaterialBtn" style="margin-top:4px"><i class="fa-solid fa-plus me-1"></i>Add Item</button>
        </div>

        <div class="col-12"><label class="form-label">TERMS &amp; CONDITIONS</label><textarea class="form-control" name="vendorTerms" rows="3" placeholder="Default payment/delivery terms for this vendor"><?= $f('termsConditions') ?></textarea></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Vendor</button>
        <a class="btn-soft" href="<?= h(url('vendors')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var sameShipCheck = document.getElementById('vendorSameShip');
      var billAddr = document.getElementById('vendorAddress');
      var billCity = document.getElementById('vendorCity');
      var billState = document.getElementById('vendorState');
      var billPincode = document.getElementById('vendorPincode');
      var shipAddr = document.getElementById('vendorShipAddress');
      var shipCity = document.getElementById('vendorShipCity');
      var shipState = document.getElementById('vendorShipState');
      var shipPincode = document.getElementById('vendorShipPincode');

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
          if (!this.checked && shipAddr) shipAddr.focus();
        });
        [billAddr, billCity, billState, billPincode].forEach(function (el) {
          if (!el) return;
          el.addEventListener('input', function () { if (sameShipCheck.checked) syncShippingFields(); });
          el.addEventListener('change', function () { if (sameShipCheck.checked) syncShippingFields(); });
        });
      }

      var materialsList = <?= json_encode(array_map(fn($m) => ['id' => (string)$m['id'], 'name' => (string)($m['name'] ?? ''), 'unit' => (string)($m['unit'] ?? '')], $materials)) ?>;
      var materialsById = {};
      materialsList.forEach(function (m) { materialsById[m.id] = m; });
      var unitOptionsList = <?= json_encode($unitOptions) ?>;
      var vendorOptionListUrl = <?= json_encode(url('optionlist')) ?>;
      var vendorCsrfToken = <?= json_encode(csrf_token()) ?>;
      var tbody = document.getElementById('vendorMaterialsBody');
      var addBtn = document.getElementById('vendorAddMaterialBtn');

      function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
          return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
      }

      function materialOptionsHtml(selectedId) {
        var html = '<option value="" disabled' + (selectedId ? '' : ' selected') + '>Select Material...</option>';
        materialsList.forEach(function (m) {
          html += '<option value="' + escapeHtml(m.id) + '" data-unit="' + escapeHtml(m.unit) + '"' + (m.id === selectedId ? ' selected' : '') + '>' + escapeHtml(m.name) + '</option>';
        });
        return html;
      }

      // Rebuilds every row's option list from the (possibly just-refreshed) materialsList, keeping
      // each row's own current selection - used after a material is quick-added from any one row's
      // dropdown, so the new material shows up as a choice in every other row too.
      function rebuildAllRowOptions() {
        tbody.querySelectorAll('tr.vendor-material-row').forEach(function (tr) {
          var select = tr.querySelector('.vendor-material-select');
          select.innerHTML = materialOptionsHtml(select.value);
        });
        refreshDuplicateGuard();
      }

      // After a quick-add, the select's own options (rebuilt server-side via the crud response) are
      // the freshest full material list available - read them back instead of a separate fetch.
      function refreshMaterialsFromSelect(select) {
        var list = [];
        Array.prototype.forEach.call(select.options, function (o) {
          if (!o.value) return;
          list.push({ id: o.value, name: o.textContent, unit: o.dataset.unit || '' });
        });
        if (!list.length) return;
        materialsList = list;
        materialsById = {};
        materialsList.forEach(function (m) { materialsById[m.id] = m; });
      }

      // Rebuilds a row's Unit dropdown for the material picked in that row.
      // locked=true (an existing, already-known material): every option except that material's own
      // current unit is disabled, so the dropdown shows the full unit list but nothing else is pickable
      // - its unit is set via Material Master, not overridable from here.
      // locked=false (a blank row, or a material just quick-added and therefore has no real unit yet):
      // every option stays pickable, so the user can assign this new material its correct unit; saving
      // the vendor then writes that choice onto the material's own Unit in Material Master.
      function setRowUnitOptions(tr, unit, locked) {
        var sel = tr.querySelector('.vendor-material-unit');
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
        // The "+ Add new option" box only makes sense while this row's unit is actually choosable -
        // for a locked (already-known) material there's nothing to add it to, so drop the managed-select
        // attributes entirely rather than just disabling the other options.
        if (locked) {
          sel.removeAttribute('data-manage');
          sel.removeAttribute('data-manage-url');
        } else {
          sel.setAttribute('data-manage', 'materialUnits');
          sel.setAttribute('data-manage-url', vendorOptionListUrl);
          sel.setAttribute('data-csrf', vendorCsrfToken);
        }
        sel.title = locked ? 'Set via Material Master — add a new material to choose its unit' : 'Pick this new material\'s unit';
        sel.dispatchEvent(new Event('change', { bubbles: true }));
      }

      // Refills a row's Unit dropdown from whichever Material Master record its select now holds -
      // called when the material picked in that row changes, so switching materials doesn't leave
      // behind the previous material's unit/lock state.
      function syncRowUnit(tr, unlocked) {
        var select = tr.querySelector('.vendor-material-select');
        var opt = select.options[select.selectedIndex];
        var unit = (opt && opt.dataset.unit) || '';
        setRowUnitOptions(tr, unit, !unlocked && !!(opt && opt.value));
      }

      // Disables options already picked in another row so the same material can't be added twice.
      function refreshDuplicateGuard() {
        var chosen = [];
        tbody.querySelectorAll('.vendor-material-select').forEach(function (sel) { if (sel.value) chosen.push(sel.value); });
        tbody.querySelectorAll('.vendor-material-select').forEach(function (sel) {
          Array.prototype.forEach.call(sel.options, function (opt) {
            if (!opt.value) return;
            opt.disabled = chosen.indexOf(opt.value) !== -1 && sel.value !== opt.value;
          });
        });
      }

      function addRow() {
        var tr = document.createElement('tr');
        tr.className = 'vendor-material-row';
        tr.innerHTML =
          '<td><select class="form-select vendor-material-select" name="vendorMaterialId[]" data-crud="<?= h(url('pooptions')) ?>" data-crud-key="material" data-quick-placeholder="Add new material" data-csrf="<?= h(csrf_token()) ?>">' + materialOptionsHtml() + '</select></td>' +
          '<td><select class="form-select vendor-material-unit" name="vendorMaterialUnit[]"></select></td>' +
          '<td><input type="number" step="any" min="0" class="form-control vendor-material-rate" name="vendorMaterialRate[]" placeholder="0.00"></td>' +
          '<td style="text-align:center"><button type="button" class="icon-btn vendor-material-remove" title="Remove item"><i class="fa-solid fa-xmark"></i></button></td>';
        tbody.appendChild(tr);
        setRowUnitOptions(tr, '', false);
        refreshDuplicateGuard();
      }

      addBtn.addEventListener('click', addRow);

      tbody.addEventListener('click', function (e) {
        var btn = e.target.closest('.vendor-material-remove');
        if (!btn) return;
        if (tbody.querySelectorAll('tr.vendor-material-row').length <= 1) {
          var tr = btn.closest('tr');
          tr.querySelector('select.vendor-material-select').value = '';
          tr.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
          syncRowUnit(tr);
        } else {
          btn.closest('tr').remove();
        }
        refreshDuplicateGuard();
      });

      tbody.addEventListener('change', function (e) {
        if (e.target.classList.contains('vendor-material-select')) {
          // A value not yet in materialsById means this row's dropdown just quick-added a brand-new
          // material (its options were rebuilt server-side) - propagate that new option to every
          // other row before syncing this one. That new material has no real unit yet (Material
          // Master defaults it to "Kg"), so unlike picking an already-known material, its Unit field
          // stays freely pickable here instead of locking.
          var isNewMaterial = e.target.value && !materialsById[e.target.value];
          if (isNewMaterial) {
            refreshMaterialsFromSelect(e.target);
            rebuildAllRowOptions();
          }
          syncRowUnit(e.target.closest('tr'), isNewMaterial);
          refreshDuplicateGuard();
        }
      });

      // Not calling syncRowUnit() here on purpose: each row's Unit field is already server-rendered
      // with the right value (the material's current unit, or a not-yet-saved edit redisplayed after
      // a validation error) - re-running it here would blow that away back to the dropdown's default.
      refreshDuplicateGuard();
    })();
    </script>
<?php layout_end();
