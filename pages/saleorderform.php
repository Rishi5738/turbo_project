<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_file_size_label() for the Sale Order Bill upload
require_login();

$co = current_company();
$editId = sales_param(['id', 'editSoId'], false);
$so = null;
if ($editId !== '') {
    $so = sales_find_scoped('saleOrders', $editId);
    if (!$so) {
        flash_error('Sale order not found.');
        redirect(url('saleorders'));
    }
}
$billCopies = sales_bill_copies($so ?? []);

$custs = db_scoped('customers');
// Each customer's own saved Payment Terms, used by the client-side script to auto-populate the
// PAYMENT TERMS field the moment that customer is selected (no extra API round-trip).
$custPaymentTerms = [];
foreach ($custs as $c) {
    $pt = (string)($c['paymentTerms'] ?? '');
    if ($pt !== '' && $pt !== '-') $custPaymentTerms[$c['id']] = $pt;
}
$v = $so ?? [];   // values shown in the form
$g = fn($k, $d = '') => (string)($v[$k] ?? $d);
$isEdit = (bool)$so;
$orderDate = $g('orderDate') !== '' ? $g('orderDate') : today();
$dueVal = $g('dueDate') !== '' ? $g('dueDate') : ($isEdit ? today() : add_days(today(), 30));
// Legacy records only have a combined 'gstPct': split it evenly as a starting point when editing one.
if ($so && !isset($so['cgstPct']) && !isset($so['sgstPct']) && isset($so['gstPct'])) {
    $legacyHalf = (string)(((float)$so['gstPct']) / 2);
    $cgstPctVal = $legacyHalf;
    $sgstPctVal = $legacyHalf;
} else {
    $cgstPctVal = $g('cgstPct');
    $sgstPctVal = $g('sgstPct');
}
// GST % is a convenience field that auto-splits into equal CGST/SGST; only pre-fill it when the
// stored rates are actually an even split, otherwise leave it blank so an asymmetric split still
// shows its real CGST/SGST values untouched.
$gstPctVal = ($cgstPctVal !== '' && $sgstPctVal !== '' && is_numeric($cgstPctVal) && is_numeric($sgstPctVal) && (float)$cgstPctVal === (float)$sgstPctVal)
    ? (string)((float)$cgstPctVal * 2) : '';
// Fallback default for a line that has no GST % of its own yet (new row, or a legacy order saved
// before per-line GST existed) - the order's blended rate if there is one, else blank.
$defaultLineGstVal = $gstPctVal !== '' ? $gstPctVal : (string)(((float)$cgstPctVal) + ((float)$sgstPctVal));
if ($defaultLineGstVal === '0') $defaultLineGstVal = '';

layout_start('saleorders');
?>
    <div class="page-head"><div><h3><?= $isEdit ? 'Edit Sale Order' : 'New Sale Order' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp" style="overflow: visible;">
     <form method="post" id="soForm" action="<?= h(url('saleorderform')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= h($so['id'] ?? '') ?>">
      <div id="soFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3">
        <div class="col-12"><label class="form-label">CUSTOMER *</label>
          <select class="form-select" name="soCustomer" data-searchable="1" data-search-placeholder="Type to search customer…">
            <option value="" disabled <?= $g('customerId') === '' ? 'selected' : '' ?>>Select Customer...</option>
            <?php foreach ($custs as $c): ?><option value="<?= h($c['id']) ?>" <?= $g('customerId') === $c['id'] ? 'selected' : '' ?>><?= h($c['name'] ?? '') ?></option><?php endforeach; ?>
          </select>
        </div>

        <div class="col-12">
          <label class="form-label">LINE ITEMS *</label>
<?php
$soLines = sales_line_items($so ?? []);
if (!$soLines) $soLines = [['type' => 'company', 'item' => '', 'hsn' => '', 'revisionNo' => '', 'drawingNo' => '', 'qty' => '', 'rate' => '']];
$soMaterials = db_scoped('rawMaterials');
usort($soMaterials, fn($a, $b) => strcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? '')));
$soPool = sales_item_options();
$soUnitOptions = stock_unit_options();
?>
          <datalist id="soItemOptions"><?php foreach ($soPool as $it): ?><option value="<?= h($it) ?>"><?php endforeach; ?></datalist>
          <div class="table-responsive">
            <table class="pp-table" id="soLineItemsTable" style="table-layout:fixed;min-width:1260px">
              <thead><tr>
                <th style="width:170px">Item</th>
                <th style="width:90px">HSN Code</th>
                <th style="width:100px">Revision No.</th>
                <th style="width:130px">Drawing No.</th>
                <th style="width:130px">Client PO No.</th>
                <th style="width:80px">Qty</th>
                <th style="width:90px">Unit</th>
                <th style="width:110px">Rate / Cost (₹)</th>
                <th style="width:90px">GST %</th>
                <th style="width:130px;text-align:right">Line Total</th>
                <th style="width:36px"></th>
              </tr></thead>
              <tbody id="soLineItemsBody">
                <?php foreach ($soLines as $l):
                    // 'company' = we manufacture/sell this item (the full billable line, unchanged shape).
                    // 'customer' = the customer supplies this raw material themselves for job-work - just
                    // Material/Unit/Qty, excluded from billing, auto-synced into the Material Supply
                    // module against this same Sale Order's own customer (no separate party picker needed).
                    $lineType = (($l['type'] ?? 'company') === 'customer') ? 'customer' : 'company';
                ?>
                <tr class="so-line-row" data-type="<?= $lineType ?>">
                  <?php if ($lineType === 'customer'):
                      $lineMaterialName = (string)($l['material'] ?? '');
                  ?>
                  <td>
                    <select class="form-select so-line-item">
                      <option value="" disabled <?= $lineMaterialName === '' ? 'selected' : '' ?>>Select Material...</option>
                      <?php foreach ($soMaterials as $m): ?><option value="<?= h($m['name'] ?? '') ?>" data-unit="<?= h($m['unit'] ?? '') ?>" <?= $lineMaterialName === (string)($m['name'] ?? '') ? 'selected' : '' ?>><?= h($m['name'] ?? '') ?></option><?php endforeach; ?>
                    </select>
                  </td>
                  <td><input class="form-control mono so-line-hsn" placeholder="—" readonly></td>
                  <td></td>
                  <td></td>
                  <td></td>
                  <td><input type="number" step="any" min="0" class="form-control so-line-qty" value="<?= h($l['qty'] ?? '') ?>" placeholder="0"></td>
                  <td><input class="form-control mono so-line-unit" value="<?= h($l['unit'] ?? '') ?>" placeholder="—" readonly></td>
                  <td><input type="number" step="any" min="0" class="form-control so-line-rate" value="<?= h($l['cost'] ?? '') ?>" placeholder="0.00" title="Cost per unit (optional) - feeds the linked Material Supply entry's own cost, shown as MATERIAL COST on the Invoice"></td>
                  <td></td>
                  <td class="mono so-line-total" style="text-align:right">—</td>
                  <?php else: ?>
                  <td><input class="form-control so-line-item" list="soItemOptions" name="soLineItem[]" maxlength="150" value="<?= h($l['item'] ?? '') ?>" placeholder="Item / product name"></td>
                  <td><input class="form-control mono so-line-hsn" name="soLineHsn[]" maxlength="20" value="<?= h($l['hsn'] ?? '') ?>" placeholder="e.g. 7326"></td>
                  <td><input class="form-control so-line-revision" name="soLineRevision[]" maxlength="50" value="<?= h($l['revisionNo'] ?? '') ?>" placeholder="e.g. Rev-A"></td>
                  <td><input class="form-control so-line-drawing" name="soLineDrawing[]" maxlength="100" value="<?= h($l['drawingNo'] ?? '') ?>"></td>
                  <td><input class="form-control so-line-clientpo" name="soLineClientPO[]" maxlength="100" placeholder="Client's PO ref." value="<?= h($l['clientPO'] ?? '') ?>"></td>
                  <td><input type="number" step="any" min="0" class="form-control so-line-qty" name="soLineQty[]" value="<?= h($l['qty'] ?? '') ?>" placeholder="0" onkeydown="if(['e', 'E', '-', '+'].includes(event.key)) event.preventDefault();"></td>
                  <?php
                    $lineUnit = (string)($l['unit'] ?? '');
                    $lineUnitOpts = $soUnitOptions;
                    if ($lineUnit !== '' && !in_array($lineUnit, $lineUnitOpts, true)) $lineUnitOpts[] = $lineUnit;
                  ?>
                  <td><select class="form-select so-line-unit" name="soLineUnit[]" <?= managed_select_attrs('materialUnits') ?>><option value="" <?= $lineUnit === '' ? 'selected' : '' ?>>—</option><?= options_html($lineUnitOpts, $lineUnit) ?></select></td>
                  <td><input type="number" step="any" min="0" class="form-control so-line-rate" name="soLineRate[]" value="<?= h($l['rate'] ?? '') ?>" placeholder="0.00"></td>
                  <td><select class="form-select so-line-gst" title="This line's own GST % — automatically split equally into CGST and SGST for this line"><?= gst_rate_options_html($l['gstPct'] ?? $defaultLineGstVal) ?></select></td>
                  <td class="mono so-line-total" style="text-align:right">₹ 0.00</td>
                  <?php endif; ?>
                  <td style="text-align:center"><button type="button" class="icon-btn so-line-remove" title="Remove line"><i class="fa-solid fa-xmark"></i></button></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <button type="button" class="btn-soft" id="soAddLineBtn" style="margin-top:4px"><i class="fa-solid fa-plus me-1"></i>Add Item</button>
          <div id="soCustomerMaterialNote" style="display:none;margin-top:10px;font-size:11px;color:var(--pp-stone-500);max-width:420px">These materials will also be recorded in the Material Supply module, linked to this Sale Order's own customer.
          </div>
        </div>

        <div class="col-12">
          <div class="d-flex justify-content-end">
            <div style="min-width:220px;font-size:11px">
              <div class="d-flex justify-content-between py-1" style="font-size:11px;font-weight:400"><span>Subtotal</span><span class="mono" id="soCalcSubtotal">₹ 0.00</span></div>
              <div class="d-flex justify-content-between py-1" style="font-size:11px;font-weight:400"><span>CGST</span><span class="mono" id="soCalcCgstAmt">₹ 0.00</span></div>
              <div class="d-flex justify-content-between py-1" style="font-size:11px;font-weight:400"><span>SGST</span><span class="mono" id="soCalcSgstAmt">₹ 0.00</span></div>
              <div class="d-flex justify-content-between py-1" style="font-weight:700;font-size:13px"><span>Grand Total</span><span class="mono" id="soCalcGrandTotal">₹ 0.00</span></div>
              <div class="d-flex justify-content-between py-1" id="soAdvanceRow" style="display:none;font-size:11px;font-weight:400;color:var(--pp-stone-600)"><span>Advance Received</span><span class="mono">− <span id="soCalcAdvance">₹ 0.00</span></span></div>
              <div class="d-flex justify-content-between py-1" id="soBalanceRow" style="display:none;font-size:12px;font-weight:700;border-top:1px solid var(--pp-stone-200);margin-top:2px;padding-top:6px"><span>Balance Due</span><span class="mono" id="soCalcBalance">₹ 0.00</span></div>
            </div>
          </div>
        </div>

        <input type="hidden" name="soCgstPct" id="soCgstPct" value="<?= h($cgstPctVal) ?>">
        <input type="hidden" name="soSgstPct" id="soSgstPct" value="<?= h($sgstPctVal) ?>">
        <div class="col-4"><label class="form-label">ADVANCE RECEIVED (₹)</label><input type="number" step="any" class="form-control" id="soAdvanceVisible" placeholder="0" autocomplete="off" value="<?= h($g('advanceReceived')) ?>"><input type="hidden" name="soAdvance" id="soAdvance" value="<?= h($g('advanceReceived', '0')) ?>"></div>
        <div class="col-4"><label class="form-label">ORDER DATE *</label><input type="date" class="form-control" name="soOrderDate" value="<?= h($orderDate) ?>" required></div>
        <div class="col-4"><label class="form-label">DELIVERY DUE DATE *</label><input type="date" class="form-control" name="soDueDate" value="<?= h($dueVal) ?>" required></div>
        <div class="col-4">
          <label class="form-label">PAYMENT TERMS</label>
          <?php
            $ptOpts = sales_payment_terms_options();
            $ptCur = $g('paymentTerms') === '-' ? '' : $g('paymentTerms');
            if ($ptCur !== '' && !in_array($ptCur, $ptOpts, true)) $ptOpts[] = $ptCur;
          ?>
          <select class="form-select" name="soPaymentTermsInput" data-placeholder="Select" <?= managed_select_attrs('paymentTerms') ?>>
            <option value="" disabled hidden <?= $ptCur === '' ? 'selected' : '' ?>>Select</option>
            <?php foreach ($ptOpts as $o): ?><option <?= $ptCur === $o ? 'selected' : '' ?>><?= h($o) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="col-4"><label class="form-label">DELIVERY TERMS</label><input class="form-control" name="soDeliveryTerms" placeholder="e.g. Ex-works / FOR destination" value="<?= h($g('deliveryTerms')) ?>"></div>
        <div class="col-12"><label class="form-label">SPECIAL INSTRUCTIONS</label><textarea class="form-control" name="soInstructions" rows="2" placeholder="Any special packing / QC / delivery instructions"><?= h($g('instructions')) ?></textarea></div>

        <div class="col-12 mt-2"><label class="form-label" style="margin:0 0 4px">Sale Order Bill</label></div>
        <div class="col-12">
          <input type="file" class="form-control" name="soBill" accept=".pdf,.jpg,.jpeg,.png" multiple data-filepicker data-max-bytes="2097152">
          <div class="mt-2" style="font-size:11.5px;color:var(--pp-stone-400)" id="soBillExisting">
<?php if ($billCopies): foreach ($billCopies as $idx => $bc): ?>
            <div class="d-flex justify-content-between align-items-center py-1" style="border-bottom:1px solid var(--pp-stone-100)">
              <div style="font-size:12px"><i class="fa-solid fa-file-invoice me-1" style="color:var(--pp-stone-400)"></i><?php if ($so): $pvU = url('saleorderdetail', ['id' => $so['id'], 'bill' => 1, 'billIdx' => $idx, 'mode' => 'preview']); ?><a href="<?= h($pvU) ?>" data-preview="<?= h($pvU) ?>" data-download="<?= h(url('saleorderdetail', ['id' => $so['id'], 'bill' => 1, 'billIdx' => $idx, 'mode' => 'download'])) ?>" data-name="<?= h($bc['name'] ?? '') ?>" style="color:inherit"><?= h($bc['name'] ?? '') ?></a><?php else: ?><?= h($bc['name'] ?? '') ?><?php endif; ?> <span style="color:var(--pp-stone-400)">(<?= h(stock_file_size_label($bc['size'] ?? 0)) ?>)</span></div>
              <label style="font-size:12px;cursor:pointer"><input type="checkbox" class="so-bill-remove" name="removeBill[]" value="<?= (int)$idx ?>"> Remove</label>
            </div>
<?php endforeach; endif; ?>
            <div class="mt-1">PDF or photo of the sale order bill. Max 2 MB per file.</div>
          </div>
        </div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $isEdit ? 'Update Sale Order' : 'Create Sale Order' ?></button>
        <a class="btn-soft" href="<?= h(url('saleorders')) ?>" style="text-decoration:none">Cancel</a>
      </div>
     </form>
    </div>
    <script>
    (function () {
      var CUST_PAYMENT_TERMS = <?= json_encode($custPaymentTerms) ?>;
      var custSelect = document.querySelector('select[name="soCustomer"]');
      var ptSelect = document.querySelector('select[name="soPaymentTermsInput"]');

      function applyCustomerPaymentTerms() {
        if (!custSelect || !ptSelect) return;
        var terms = CUST_PAYMENT_TERMS[custSelect.value];
        if (!terms) return;
        var opts = ptSelect.options;
        for (var i = 0; i < opts.length; i++) {
          if (opts[i].value === terms || opts[i].text === terms) {
            ptSelect.selectedIndex = i;
            ptSelect.dispatchEvent(new Event('change', { bubbles: true }));
            return;
          }
        }
        var opt = document.createElement('option');
        opt.text = terms;
        opt.value = terms;
        ptSelect.appendChild(opt);
        ptSelect.value = terms;
        ptSelect.dispatchEvent(new Event('change', { bubbles: true }));
      }

      if (custSelect) custSelect.addEventListener('change', applyCustomerPaymentTerms);
    })();
    </script>
    <script>
    (function () {
      var tbody = document.getElementById('soLineItemsBody');
      var addBtn = document.getElementById('soAddLineBtn');
      var cgstInput = document.getElementById('soCgstPct');
      var sgstInput = document.getElementById('soSgstPct');
      var advanceInput = document.getElementById('soAdvanceVisible');
      var advanceHidden = document.getElementById('soAdvance');
      var customerMaterialNote = document.getElementById('soCustomerMaterialNote');
      function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
          return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
      }

      // Keeps a customer-material row's read-only Unit cell in sync with whichever material its
      // select currently holds.
      function syncCustomerMaterialUnit(tr) {
        var select = tr.querySelector('.so-line-item');
        var unitCell = tr.querySelector('.so-line-unit');
        if (!select || select.tagName !== 'SELECT' || !unitCell) return;
        var opt = select.options[select.selectedIndex];
        unitCell.value = (opt && opt.dataset.unit) || '';
      }

      function hasCustomerMaterialLines() {
        return !!tbody.querySelector('tr.so-line-row[data-type="customer"]');
      }
      function syncCustomerMaterialNote() {
        if (!customerMaterialNote) return;
        customerMaterialNote.style.display = hasCustomerMaterialLines() ? '' : 'none';
      }

      function fmtInr(n) {
        n = Number(n) || 0;
        return '₹ ' + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      }

      var GST_RATE_OPTIONS = [0, 5, 12, 18, 28];
      function gstOptionsHtml(selected) {
        var html = '<option value="">—</option>';
        GST_RATE_OPTIONS.forEach(function (rate) {
          html += '<option value="' + rate + '"' + (String(rate) === String(selected) ? ' selected' : '') + '>' + rate + '%</option>';
        });
        return html;
      }

      var SO_UNIT_OPTIONS = <?= json_encode($soUnitOptions) ?>;
      function unitOptionsHtml(selected) {
        var html = '<option value=""' + (selected ? '' : ' selected') + '>—</option>';
        SO_UNIT_OPTIONS.forEach(function (u) {
          html += '<option value="' + escapeHtml(u) + '"' + (u === selected ? ' selected' : '') + '>' + escapeHtml(u) + '</option>';
        });
        return html;
      }

      function currentGstPct() {
        var existing = tbody.querySelector('.so-line-gst');
        return existing ? existing.value : '';
      }

      function companyCellsHtml(l) {
        l = l || {};
        return '<td><input class="form-control so-line-item" list="soItemOptions" name="soLineItem[]" maxlength="150" placeholder="Item / product name" value="' + escapeHtml(l.item) + '"></td>' +
          '<td><input class="form-control mono so-line-hsn" name="soLineHsn[]" maxlength="20" placeholder="e.g. 7326" value="' + escapeHtml(l.hsn) + '"></td>' +
          '<td><input class="form-control so-line-revision" name="soLineRevision[]" maxlength="50" placeholder="e.g. Rev-A" value="' + escapeHtml(l.revisionNo) + '"></td>' +
          '<td><input class="form-control so-line-drawing" name="soLineDrawing[]" maxlength="100" value="' + escapeHtml(l.drawingNo) + '"></td>' +
          '<td><input class="form-control so-line-clientpo" name="soLineClientPO[]" maxlength="100" placeholder="Client\'s PO ref." value="' + escapeHtml(l.clientPO) + '"></td>' +
          '<td><input type="number" step="any" min="0" class="form-control so-line-qty" name="soLineQty[]" placeholder="0" value="' + escapeHtml(l.qty) + '" onkeydown="if([\'e\', \'E\', \'-\', \'+\'].includes(event.key)) event.preventDefault();"></td>' +
          '<td><select class="form-select so-line-unit" name="soLineUnit[]" data-manage="materialUnits" data-manage-url="<?= h(url('optionlist')) ?>" data-csrf="<?= h(csrf_token()) ?>">' + unitOptionsHtml(l.unit || '') + '</select></td>' +
          '<td><input type="number" step="any" min="0" class="form-control so-line-rate" name="soLineRate[]" placeholder="0.00" value="' + escapeHtml(l.rate) + '"></td>' +
          '<td><select class="form-select so-line-gst" title="This line\'s own GST % — automatically split equally into CGST and SGST for this line">' + gstOptionsHtml(l.gst || currentGstPct()) + '</select></td>' +
          '<td class="mono so-line-total" style="text-align:right">₹ 0.00</td>';
      }
      var removeCellHtml = '<td style="text-align:center"><button type="button" class="icon-btn so-line-remove" title="Remove line"><i class="fa-solid fa-xmark"></i></button></td>';

      function addRow() {
        var tr = document.createElement('tr');
        tr.className = 'so-line-row';
        tr.dataset.type = 'company';
        tr.innerHTML = companyCellsHtml({}) + removeCellHtml;
        tbody.appendChild(tr);
      }

      function recalc() {
        var subtotal = 0, cgstAmt = 0, sgstAmt = 0;
        tbody.querySelectorAll('tr.so-line-row').forEach(function (tr) {
          // Customer-type lines (raw material the customer supplies themselves for job-work) never
          // feed this order's own billing totals - tracked separately via the synced Material Supply
          // record. Their Line Total cell, if shown, is just a Qty x Cost reference for that record.
          if (tr.dataset.type === 'customer') {
            var cQty = parseFloat(tr.querySelector('.so-line-qty').value) || 0;
            var cCost = parseFloat(tr.querySelector('.so-line-rate').value) || 0;
            var totalCell = tr.querySelector('.so-line-total');
            if (totalCell) totalCell.textContent = cCost > 0 ? fmtInr(cQty * cCost) : '—';
            return;
          }
          var qty = parseFloat(tr.querySelector('.so-line-qty').value) || 0;
          var rate = parseFloat(tr.querySelector('.so-line-rate').value) || 0;
          var lineGstPct = parseFloat(tr.querySelector('.so-line-gst').value) || 0;
          var lineTotal = qty * rate;
          var lineHalfGst = lineGstPct / 2;
          subtotal += lineTotal;
          cgstAmt += lineTotal * lineHalfGst / 100;
          sgstAmt += lineTotal * lineHalfGst / 100;
          // Line Total cell shown to the user is tax-inclusive (qty x rate + this line's GST);
          // the Subtotal/CGST/SGST/Grand Total below still use the pre-tax lineTotal above.
          tr.querySelector('.so-line-total').textContent = fmtInr(lineTotal + lineTotal * lineGstPct / 100);
        });
        // CGST %/SGST % below are the blended effective rate across all lines (display only - each
        // line's own rate, set in the table above, is what actually drives the amounts).
        cgstInput.value = subtotal > 0 ? Math.round((cgstAmt / subtotal * 100) * 100) / 100 : 0;
        sgstInput.value = subtotal > 0 ? Math.round((sgstAmt / subtotal * 100) * 100) / 100 : 0;
        var grandTotal = subtotal + cgstAmt + sgstAmt;
        document.getElementById('soCalcSubtotal').textContent = fmtInr(subtotal);
        document.getElementById('soCalcCgstAmt').textContent = fmtInr(cgstAmt);
        document.getElementById('soCalcSgstAmt').textContent = fmtInr(sgstAmt);
        document.getElementById('soCalcGrandTotal').textContent = fmtInr(grandTotal);

        var advance = parseFloat(advanceInput && advanceInput.value) || 0;
        if (advanceHidden) advanceHidden.value = advance;
        var advanceRow = document.getElementById('soAdvanceRow');
        var balanceRow = document.getElementById('soBalanceRow');
        // Always refresh the displayed numbers to the current value, even while the row is
        // hidden — otherwise a leftover digit from before the field was cleared can keep
        // sitting in the DOM and reappear if the row is ever shown again.
        document.getElementById('soCalcAdvance').textContent = fmtInr(advance);
        document.getElementById('soCalcBalance').textContent = fmtInr(grandTotal - advance);
        if (advance > 0) {
          advanceRow.style.display = '';
          balanceRow.style.display = '';
        } else {
          advanceRow.style.display = 'none';
          balanceRow.style.display = 'none';
        }
      }

      addBtn.addEventListener('click', function () { addRow(); recalc(); syncCustomerMaterialNote(); });
      tbody.addEventListener('click', function (e) {
        var btn = e.target.closest('.so-line-remove');
        if (!btn) return;
        if (tbody.querySelectorAll('tr.so-line-row').length <= 1) {
          // keep at least one row; just clear it instead of removing
          var tr = btn.closest('tr');
          tr.querySelectorAll('input').forEach(function (inp) { inp.value = ''; });
          var gstSel = tr.querySelector('.so-line-gst');
          if (gstSel) gstSel.value = '';
          var unitSel = tr.querySelector('.so-line-unit');
          if (unitSel && unitSel.tagName === 'SELECT') unitSel.value = '';
          cgstInput.value = 0;
          sgstInput.value = 0;
          recalc();
          syncCustomerMaterialNote();
          return;
        }
        btn.closest('tr').remove();
        recalc();
        syncCustomerMaterialNote();
      });
      // Each line's own Qty, Rate or GST % recalculates independently - lines are no longer forced
      // to share a single order-level GST rate. CGST %/SGST % below are read-only, blended totals.
      tbody.addEventListener('input', function (e) {
        if (e.target.classList.contains('so-line-qty') || e.target.classList.contains('so-line-rate') || e.target.classList.contains('so-line-gst')) recalc();
      });
      tbody.addEventListener('change', function (e) {
        if (e.target.classList.contains('so-line-gst')) recalc();
      });
      // Picking a material on a Customer-type row auto-fills its read-only Unit cell.
      tbody.addEventListener('change', function (e) {
        if (!e.target.classList.contains('so-line-item') || e.target.tagName !== 'SELECT') return;
        syncCustomerMaterialUnit(e.target.closest('tr'));
      });
      cgstInput.addEventListener('input', recalc);
      sgstInput.addEventListener('input', recalc);
      if (advanceInput) advanceInput.addEventListener('input', recalc);
      recalc();
      syncCustomerMaterialNote();

      // Scrolling the page while the mouse happens to be resting over a focused number field
      // silently increments/decrements it in Chrome — blur the active field the moment a wheel
      // event fires so scrolling the page can never change a value you didn't type. Delegated
      // on the form (not per-input) so it also covers line-item rows added later via "Add Item".
      document.getElementById('soForm').addEventListener('wheel', function (e) {
        var el = document.activeElement;
        if (el && el.tagName === 'INPUT' && el.type === 'number' && e.target === el) el.blur();
      }, { passive: true });

      window.soCollectLineItems = function () {
        var lines = [];
        tbody.querySelectorAll('tr.so-line-row').forEach(function (tr) {
          if (tr.dataset.type === 'customer') {
            var material = tr.querySelector('.so-line-item').value.trim();
            var unit = tr.querySelector('.so-line-unit').value.trim();
            var cqty = tr.querySelector('.so-line-qty').value.trim();
            var cost = tr.querySelector('.so-line-rate').value.trim();
            if (material === '' && cqty === '') return;
            lines.push({ type: 'customer', material: material, unit: unit, qty: cqty, cost: cost });
            return;
          }
          var item = tr.querySelector('.so-line-item').value.trim();
          var hsn = tr.querySelector('.so-line-hsn').value.trim();
          var revisionNo = tr.querySelector('.so-line-revision').value.trim();
          var drawingNo = tr.querySelector('.so-line-drawing').value.trim();
          var clientPO = tr.querySelector('.so-line-clientpo').value.trim();
          var qty = tr.querySelector('.so-line-qty').value.trim();
          var lineUnit = tr.querySelector('.so-line-unit').value.trim();
          var rate = tr.querySelector('.so-line-rate').value.trim();
          var gst = tr.querySelector('.so-line-gst').value.trim();
          if (item === '' && qty === '' && rate === '') return;
          lines.push({ type: 'company', item: item, hsn: hsn, revisionNo: revisionNo, drawingNo: drawingNo, clientPO: clientPO, qty: qty, unit: lineUnit, rate: rate, gst: gst });
        });
        return lines;
      };
    })();
    </script>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('soForm');
      var errBox = document.getElementById('soFormError');
      var isEdit = <?= json_encode($isEdit) ?>;
      var soId = <?= json_encode($so['id'] ?? '') ?>;
      var billCopyCount = <?= json_encode(count($billCopies)) ?>;

      var lastFieldError = null;

      function clearLastFieldError() {
        if (lastFieldError && window.PPValidator) window.PPValidator.clearFieldError(lastFieldError);
        lastFieldError = null;
      }

      // Maps a validation message to the input/select it's actually about and puts the red
      // border + inline message on that field (via form-validate.js's own showFieldError), in
      // addition to the banner — so the user doesn't have to hunt for what's wrong.
      function highlightField(msg) {
        clearLastFieldError();
        if (!window.PPValidator || !msg) return;

        var lineMatch = /^Line (\d+)\b/.exec(msg);
        var el = null;
        if (lineMatch) {
          var rows = tbodyEl().querySelectorAll('tr.so-line-row');
          var row = rows[parseInt(lineMatch[1], 10) - 1];
          if (row) {
            if (/material/i.test(msg)) el = row.querySelector('.so-line-item');
            else if (/quantity/i.test(msg)) el = row.querySelector('.so-line-qty');
            else if (/\bcost\b/i.test(msg)) el = row.querySelector('.so-line-rate');
            else if (/item|description/i.test(msg)) el = row.querySelector('.so-line-item');
            else if (/hsn/i.test(msg)) el = row.querySelector('.so-line-hsn');
            else if (/revision/i.test(msg)) el = row.querySelector('.so-line-revision');
            else if (/drawing/i.test(msg)) el = row.querySelector('.so-line-drawing');
            else if (/client po/i.test(msg)) el = row.querySelector('.so-line-clientpo');
            else if (/unit/i.test(msg)) el = row.querySelector('.so-line-unit');
            else if (/gst/i.test(msg)) el = row.querySelector('.so-line-gst');
            else if (/\brate\b/i.test(msg)) el = row.querySelector('.so-line-rate');
          }
        } else if (/customer/i.test(msg)) {
          el = form.querySelector('[name="soCustomer"]');
        } else if (/order date/i.test(msg)) {
          el = form.querySelector('[name="soOrderDate"]');
        } else if (/delivery (due )?date/i.test(msg)) {
          el = form.querySelector('[name="soDueDate"]');
        } else if (/advance received/i.test(msg)) {
          el = document.getElementById('soAdvanceVisible');
        } else if (/payment terms/i.test(msg)) {
          el = form.querySelector('[name="soPaymentTermsInput"]');
        } else if (/delivery terms/i.test(msg)) {
          el = form.querySelector('[name="soDeliveryTerms"]');
        } else if (/special instructions/i.test(msg)) {
          el = form.querySelector('[name="soInstructions"]');
        } else if (/sale order bill|file ".*"/i.test(msg)) {
          el = form.querySelector('[name="soBill"]');
        }

        if (el) {
          window.PPValidator.showFieldError(el, msg);
          el.scrollIntoView({ behavior: 'smooth', block: 'center' });
          el.focus({ preventScroll: true });
          lastFieldError = el;
        }
      }

      function tbodyEl() { return document.getElementById('soLineItemsBody'); }

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        highlightField(msg);
        if (!lastFieldError) errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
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
        clearLastFieldError();

        var orderDate = (form.querySelector('input[name="soOrderDate"]').value || '').trim();
        var dueDate = (form.querySelector('input[name="soDueDate"]').value || '').trim();
        var todayStr = <?= json_encode(today()) ?>;
        var lineItems = window.soCollectLineItems();

        if (!orderDate) {
          showError('Order Date is a mandatory field.');
          return;
        }
        if (!dueDate) {
          showError('Delivery Date is a mandatory field.');
          return;
        }
        if (!lineItems.length) {
          showError('Please add at least one line item.');
          return;
        }
        var hasCompanyLine = false;
        for (var li = 0; li < lineItems.length; li++) {
          var l = lineItems[li], n = li + 1;
          if (l.type === 'customer') {
            if (!l.material) { showError('Line ' + n + ': material is required.'); return; }
            if (l.qty === '' || isNaN(l.qty) || parseFloat(l.qty) <= 0) {
              showError('Line ' + n + ': supply quantity must be greater than 0.');
              return;
            }
            continue;
          }
          hasCompanyLine = true;
          if (!l.item) { showError('Line ' + n + ': item / product description is required.'); return; }
          if (l.qty === '' || isNaN(l.qty) || parseFloat(l.qty) <= 0) {
            showError('Line ' + n + ': quantity must be greater than 0.');
            return;
          }
          if (l.rate === '' || isNaN(l.rate) || parseFloat(l.rate) < 0) {
            showError('Line ' + n + ': rate must be a valid non-negative number.');
            return;
          }
        }
        if (!hasCompanyLine) {
          showError('Please add at least one sellable item (Company type) — a Customer-type material line alone is not enough.');
          return;
        }
        if (!isEdit && dueDate <= todayStr) {
          showError('Delivery Date must be a future date.');
          return;
        }

        var skipKeys = ['soBill', 'removeBill[]', 'soLineItem[]', 'soLineHsn[]', 'soLineDrawing[]', 'soLineClientPO[]', 'soLineQty[]', 'soLineUnit[]', 'soLineRate[]'];
        var fd = new FormData(form);
        var payload = {};
        fd.forEach(function (v, k) { if (skipKeys.indexOf(k) === -1) payload[k] = v; });
        payload.lineItems = lineItems;

        var billInput = form.querySelector('input[name="soBill"]');
        var billFiles = billInput && billInput.files ? Array.prototype.slice.call(billInput.files) : [];
        var keepBills = [];
        for (var bi = 0; bi < billCopyCount; bi++) keepBills.push(bi);
        form.querySelectorAll('.so-bill-remove:checked').forEach(function (cb) {
          var v = parseInt(cb.value, 10);
          keepBills = keepBills.filter(function (x) { return x !== v; });
        });
        payload.keepBillCopies = keepBills;

        var submitBtn = form.querySelector('button[type=submit]');
        submitBtn.disabled = true;

        Promise.all(billFiles.map(function (f) {
          return readFileAsDataUrl(f).then(function (dataUrl) {
            return { name: f.name, type: f.type || 'application/octet-stream', size: f.size, dataUrl: dataUrl };
          });
        })).then(function (newBillCopies) {
          payload.newBillCopies = newBillCopies;
        }).then(function () {
          var url = BASE + '/api/saleorders.php' + (isEdit ? '?id=' + encodeURIComponent(soId) : '');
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
                window.location.href = '<?= url('saleorders') ?>';
              } else {
                submitBtn.disabled = false;
                showError(res.data.error || 'Could not save the sale order.');
              }
            });
        }).catch(function (err) {
          submitBtn.disabled = false;
          showError((err && err.message) || 'Could not save the sale order. Please check your connection and try again.');
        });
      });
    })();
    </script>
<?php layout_end();
