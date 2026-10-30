<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_unit_options() for the Unit dropdown
require_login();

$co = current_company();
$id = purchasing_id('msEditId');
$m = $id !== '' ? purchasing_require('materialSupplies', $id, 'materialsupply', 'Material supply entry') : null;
$sos = db_scoped('saleOrders');
$custNames = [];
foreach (db_scoped('customers') as $cu) $custNames[$cu['id']] = $cu['name'] ?? '';
// Pre-select the Sale Order when arriving via a "Material Supply" link from a Sale Order row (new entries only).
$soIdParam = !$m ? (string)get('soId') : '';
if ($soIdParam !== '' && !in_array($soIdParam, array_column($sos, 'id'), true)) $soIdParam = '';
// Arriving from a Sale Order's own detail page returns there (showing the saved entry immediately)
// instead of the generic Material Supply list - purchasing_back_url() alone can't carry the SO's id.
$backSoId = $m['soId'] ?? $soIdParam;
$back = (get('detailBackView') === 'saleorderdetail' && $backSoId !== '')
    ? url('saleorderdetail', ['id' => $backSoId])
    : purchasing_back_url('materialsupply');

$form = [
    // New entries are always customer-supplied (job-work) material; an existing entry keeps whatever
    // source it already had (e.g. a legacy Vendor-sourced row) so editing it doesn't silently reassign it.
    'source' => $m ? ($m['source'] ?? 'Customer') : 'Customer', 'partyId' => $m['partyId'] ?? '', 'soId' => $m['soId'] ?? $soIdParam,
    'date' => $m ? ($m['date'] ?? today()) : today(),
    'remarks' => $m['remarks'] ?? '', 'jobCardId' => $m['jobCardId'] ?? '',
];
// Once a sale order line already has a Material Supply entry logged against it, it's dropped from the
// picker for new entries (editing an entry keeps showing its own current line, via $excludeMsId below).
$usedSoLines = production_used_ms_so_lines($m['id'] ?? null);
$currentSoLineKey = ($m && $form['soId'] !== '') ? $form['soId'] . '|' . (int)($m['soLineIndex'] ?? 0) : '';

$msLines = ms_line_items($m ?? []);
if (!$msLines) $msLines = [['material' => '', 'unit' => 'Kg', 'qty' => '']];
$msUnitOptions = stock_unit_options();

// Autocomplete suggestions for the Material field: Material Master names (the customer may supply
// something we also stock ourselves) plus every distinct material name already used on a past Material
// Supply entry (most of this customer-owned material is never in Material Master at all).
$msMaterialSuggestions = [];
foreach (db_scoped('rawMaterials') as $rm) $msMaterialSuggestions[] = (string)($rm['name'] ?? '');
foreach (db_scoped('materialSupplies') as $pastM) foreach (ms_line_items($pastM) as $pl) $msMaterialSuggestions[] = (string)($pl['material'] ?? '');
$msMaterialSuggestions = array_values(array_unique(array_filter($msMaterialSuggestions, fn($n) => $n !== '')));
sort($msMaterialSuggestions, SORT_NATURAL | SORT_FLAG_CASE);

layout_start('materialsupply');
?>
    <div class="page-head"><div><h3><?= $m ? 'Edit Material Supply Entry' : 'New Material Supply Entry' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <form method="post" id="msForm" class="card-pp">
      <?= csrf_field() ?>
      <div id="msFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3">
        <input type="hidden" name="msSource" value="<?= h($form['source']) ?>">
        <?php if ($form['source'] === 'Vendor'): ?><input type="hidden" name="msPartyVendor" value="<?= h($form['partyId']) ?>"><?php endif; ?>
        <?php if ($form['source'] === 'Customer'): ?>
        <div class="col-4">
          <label class="form-label">SALE ORDER <span class="req-star">*</span></label>
          <select class="form-select" name="msSaleOrder" data-highlight="&middot;" data-searchable="1" data-search-placeholder="Type to search sale order…" required>
            <option value="" disabled <?= $form['soId'] === '' ? 'selected' : '' ?>>Select Sale Order...</option>
            <?php
            $msSoDefaultPicked = false;
            foreach ($sos as $s):
                $soLines = array_filter(sales_line_items($s), fn($l) => ($l['type'] ?? 'company') === 'company');
                if (!$soLines) $soLines = [['item' => $s['item'] ?? '', 'qty' => $s['qty'] ?? 0]];
                // The dropdown shows one option per Sale Order (not per material line). The option's value
                // is still a specific soId|lineIndex: the entry's own line when editing it, otherwise the
                // first line not already supplied via another Material Supply entry.
                $pickedLineKey = null;
                foreach ($soLines as $li => $sl) {
                    $lineKey = $s['id'] . '|' . $li;
                    if ($lineKey === $currentSoLineKey) { $pickedLineKey = $lineKey; break; }
                }
                if ($pickedLineKey === null) {
                    foreach ($soLines as $li => $sl) {
                        $lineKey = $s['id'] . '|' . $li;
                        if (!isset($usedSoLines[$lineKey])) { $pickedLineKey = $lineKey; break; }
                    }
                }
                if ($pickedLineKey === null) continue; // every line of this SO is already supplied
                $isSelected = $currentSoLineKey !== '' ? $pickedLineKey === $currentSoLineKey
                    : (!$m && $soIdParam === $s['id'] && !$msSoDefaultPicked);
                if ($isSelected) $msSoDefaultPicked = true;
            ?><option value="<?= h($pickedLineKey) ?>" <?= $isSelected ? 'selected' : '' ?>><?= h($s['id']) ?> &middot; <?= h($custNames[$s['customerId'] ?? ''] ?? '-') ?></option><?php
            endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div class="col-4"><label class="form-label">DATE</label><input type="date" class="form-control" name="msDate" value="<?= h($form['date']) ?>"></div>

        <div class="col-12">
          <label class="form-label">MATERIALS *</label>
          <div class="table-responsive">
            <table class="pp-table" id="msLineItemsTable">
              <thead><tr>
                <th style="min-width:180px">Material</th>
                <th style="width:120px">Supply Qty</th>
                <th style="width:90px">Unit</th>
                <th style="width:36px"></th>
              </tr></thead>
              <tbody id="msLineItemsBody">
                <?php foreach ($msLines as $l):
                    $lineUnit = (string)($l['unit'] ?? 'Kg');
                    $lineUnitOpts = $msUnitOptions;
                    if ($lineUnit !== '' && !in_array($lineUnit, $lineUnitOpts, true)) $lineUnitOpts[] = $lineUnit;
                ?>
                <tr class="ms-line-row">
                  <td><input class="form-control ms-line-material" name="msLineMaterial[]" list="msMaterialOptions" maxlength="150" value="<?= h($l['material'] ?? '') ?>" placeholder="e.g. Steel Round Bar 40mm"></td>
                  <td><input type="number" step="any" min="0" class="form-control ms-line-qty" name="msLineQty[]" value="<?= h($l['qty'] ?? '') ?>"></td>
                  <td><select class="form-select ms-line-unit" name="msLineUnit[]" <?= managed_select_attrs('materialUnits') ?>><?= options_html($lineUnitOpts, $lineUnit) ?></select></td>
                  <td style="text-align:center"><button type="button" class="icon-btn ms-line-remove" title="Remove material"><i class="fa-solid fa-xmark"></i></button></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <button type="button" class="btn-soft" id="msAddLineBtn" style="margin-top:4px"><i class="fa-solid fa-plus me-1"></i>Add Material</button>
          <datalist id="msMaterialOptions">
            <?php foreach ($msMaterialSuggestions as $sg): ?><option value="<?= h($sg) ?>"><?php endforeach; ?>
          </datalist>
        </div>

        <div class="col-12"><label class="form-label">REMARKS</label><input class="form-control" name="msRemarks" value="<?= h($form['remarks']) ?>"></div>
        <input type="hidden" name="msJobCard" value="<?= h($form['jobCardId']) ?>">
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Entry</button>
        <a class="btn-soft" href="<?= h($back) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('msForm');
      var errBox = document.getElementById('msFormError');
      var isEdit = <?= json_encode((bool)$m) ?>;
      var msId = <?= json_encode($m['id'] ?? '') ?>;
      var backUrl = <?= json_encode($back) ?>;
      var tbody = document.getElementById('msLineItemsBody');
      var addBtn = document.getElementById('msAddLineBtn');
      var unitOptionsHtml = <?= json_encode(options_html($msUnitOptions, 'Kg')) ?>;

      function addRow() {
        var tr = document.createElement('tr');
        tr.className = 'ms-line-row';
        tr.innerHTML =
          '<td><input class="form-control ms-line-material" name="msLineMaterial[]" list="msMaterialOptions" maxlength="150" placeholder="e.g. Steel Round Bar 40mm"></td>' +
          '<td><input type="number" step="any" min="0" class="form-control ms-line-qty" name="msLineQty[]"></td>' +
          '<td><select class="form-select ms-line-unit" name="msLineUnit[]">' + unitOptionsHtml + '</select></td>' +
          '<td style="text-align:center"><button type="button" class="icon-btn ms-line-remove" title="Remove material"><i class="fa-solid fa-xmark"></i></button></td>';
        tbody.appendChild(tr);
      }

      addBtn.addEventListener('click', addRow);
      tbody.addEventListener('click', function (e) {
        var btn = e.target.closest('.ms-line-remove');
        if (!btn) return;
        if (tbody.querySelectorAll('tr.ms-line-row').length <= 1) {
          var tr = btn.closest('tr');
          tr.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
          var unitSel = tr.querySelector('.ms-line-unit');
          if (unitSel) unitSel.value = 'Kg';
          return;
        }
        btn.closest('tr').remove();
      });

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';

        var soSelect = form.querySelector('select[name="msSaleOrder"]');
        if (soSelect && !soSelect.value) {
          showError('Please select a Sale Order.');
          return;
        }

        var lineItems = [];
        tbody.querySelectorAll('tr.ms-line-row').forEach(function (tr) {
          var material = tr.querySelector('.ms-line-material').value.trim();
          var unit = tr.querySelector('.ms-line-unit').value.trim();
          var qty = tr.querySelector('.ms-line-qty').value.trim();
          if (material === '' && qty === '') return;
          lineItems.push({ material: material, unit: unit, qty: qty });
        });
        if (!lineItems.length) {
          showError('Please add at least one material.');
          return;
        }
        for (var li = 0; li < lineItems.length; li++) {
          var l = lineItems[li], n = li + 1;
          if (!l.material) { showError('Material ' + n + ': material is required.'); return; }
          if (l.qty === '' || isNaN(l.qty) || parseFloat(l.qty) <= 0) { showError('Material ' + n + ': supply qty must be greater than 0.'); return; }
        }
        var seenMaterials = {};
        for (var di = 0; di < lineItems.length; di++) {
          var dKey = lineItems[di].material.toLowerCase();
          if (seenMaterials[dKey]) { showError('"' + lineItems[di].material + '" is added on more than one line - each material can only appear once.'); return; }
          seenMaterials[dKey] = true;
        }

        var skipKeys = ['msLineMaterial[]', 'msLineUnit[]', 'msLineQty[]'];
        var fd = new FormData(form);
        var payload = {};
        fd.forEach(function (v, k) { if (skipKeys.indexOf(k) === -1) payload[k] = v; });
        payload.lineItems = lineItems;

        var url = BASE + '/api/materialsupply.php' + (isEdit ? '?id=' + encodeURIComponent(msId) : '');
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
              window.location.href = backUrl;
            } else {
              showError(res.data.error || 'Could not save the material supply entry.');
            }
          })
          .catch(function () { showError('Could not save the material supply entry. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
