<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_unit_options() for the line Unit dropdown
require_login();

$co = current_company();
$allSos = db_scoped('saleOrders');
// A Sale Order stays available here as long as it still has at least one billable line that hasn't
// been invoiced yet (sales_so_remaining_lines()) - it can be invoiced across more than one invoice
// over time, by leaving a line's checkbox unticked to bill it on a later invoice instead.
$sos = array_values(array_filter($allSos, fn($s) => sales_so_remaining_lines($s) !== []));

$selSoId = get('invoiceSoId');
if (!$selSoId && !empty($sos)) {
    $selSoId = $sos[0]['id'];
}
$selSo = null;
foreach ($allSos as $s) {
    if ($s['id'] === $selSoId) { $selSo = $s; break; }
}

// A Sale Order's own "Customer"-type lines (raw material the customer supplies themselves for
// job-work - material/unit/qty only, no item/hsn/rate) aren't a billable item; they're already
// reflected separately below via the MATERIAL COST (linked Material Supply) field, so they're
// excluded here rather than showing up as a blank, zero-rate Line Item row.
$invLineFields = fn(array $l) => [
    'item' => $l['item'] ?? '', 'hsn' => $l['hsn'] ?? '', 'drawingNo' => $l['drawingNo'] ?? '', 'clientPO' => $l['clientPO'] ?? '',
    'qty' => $l['qty'] ?? 0, 'unit' => $l['unit'] ?? '', 'rate' => $l['rate'] ?? 0, 'gstPct' => $l['gstPct'] ?? 0,
    'origIndex' => $l['origIndex'],
];

$advanceReceived = $selSo ? (float)($selSo['advanceReceived'] ?? 0) : 0;
$selLines = $selSo ? array_map($invLineFields, sales_so_remaining_lines($selSo)) : [];
$f = [
    'soId' => $selSoId ?: '',
    'billNo' => 'INV-' . $co['code'] . '-' . billing_next_inv_number(),
    'date' => today(),
];

$soUnitOptions = stock_unit_options();

$soMap = [];
foreach ($sos as $s) {
    $adv = (float)($s['advanceReceived'] ?? 0);
    $soMap[$s['id']] = [
        'lines' => array_map($invLineFields, sales_so_remaining_lines($s)),
        'advanceReceived' => $adv, 'advanceReceivedFmt' => inr($adv),
    ];
}

layout_start('invoices');
?>
    <div class="page-head"><div><h3>Generate Invoice</h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp" style="overflow:visible;">
      <div id="invFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <form method="post" id="invForm">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label">SALE ORDER *</label>
            <select class="form-select" name="soId" id="soSelect">
              <?php foreach ($sos as $s): ?>
                <option value="<?= h($s['id']) ?>"<?= $s['id'] === $f['soId'] ? ' selected' : '' ?>><?= h($s['id']) ?> — <?= h($s['item'] ?? '') ?> (Qty: <?= h($s['qty'] ?? 0) ?>, Subtotal: <?= h(inr(sales_subtotal($s))) ?>)</option>
              <?php endforeach; ?>
              <?php if (!$sos): ?>
                <option value="">Every sale order has already been fully invoiced</option>
              <?php endif; ?>
            </select>
          </div>
          <div class="col-6"><label class="form-label">BILL NO. *</label><input class="form-control mono" name="billNo" value="<?= h($f['billNo']) ?>" title="Editable bill/invoice number shown on the invoice and printouts"></div>
          <div class="col-6"><label class="form-label">BILL DATE</label><input type="date" class="form-control" name="date" value="<?= h($f['date']) ?>"></div>
          <div class="col-12">
            <label class="form-label">LINE ITEMS * <span style="font-weight:400;color:var(--pp-stone-500)">(auto-fetched from the Sale Order)</span></label>
            <div class="table-responsive">
              <table class="pp-table" id="invLineItemsTable">
                <thead><tr>
                  <th style="width:36px;text-align:center;vertical-align:middle"><input type="checkbox" class="inv-line-checkbox" id="invLineSelectAll" checked></th>
                  <th>Item</th><th style="width:95px">HSN</th><th style="width:100px">Drawing No</th><th style="width:110px">Client PO No.</th><th style="width:75px">Qty</th>
                  <th style="width:90px">Unit</th><th style="width:110px">Rate (₹)</th><th style="width:95px">GST %</th><th style="width:130px;text-align:right">Amount</th>
                </tr></thead>
                <tbody id="invLineItemsBody">
                  <?php foreach ($selLines as $l): ?>
                  <tr class="inv-line-row" data-orig-index="<?= h($l['origIndex']) ?>">
                    <td style="text-align:center;vertical-align:middle"><input type="checkbox" class="inv-line-checkbox inv-line-include" checked></td>
                    <td><input class="form-control inv-line-item" name="invLineItem[]" maxlength="150" value="<?= h($l['item']) ?>"></td>
                    <td><input class="form-control mono inv-line-hsn" name="invLineHsn[]" maxlength="20" value="<?= h($l['hsn']) ?>"></td>
                    <td><input class="form-control inv-line-drawing" name="invLineDrawing[]" maxlength="100" value="<?= h($l['drawingNo']) ?>"></td>
                    <td><input class="form-control mono inv-line-clientpo" name="invLineClientPO[]" maxlength="100" value="<?= h($l['clientPO']) ?>"></td>
                    <td><input type="number" step="any" min="0" class="form-control inv-line-qty" name="invLineQty[]" value="<?= h($l['qty']) ?>"></td>
                    <td><select class="form-select inv-line-unit" name="invLineUnit[]"><option value="" <?= $l['unit'] === '' ? 'selected' : '' ?>>—</option><?= options_html($soUnitOptions, $l['unit']) ?></select></td>
                    <td><input type="number" step="any" min="0" class="form-control inv-line-rate" name="invLineRate[]" value="<?= h($l['rate']) ?>"></td>
                    <td><select class="form-select inv-line-gst" name="invLineGst[]"><?= gst_rate_options_html($l['gstPct']) ?></select></td>
                    <td class="mono inv-line-amount" style="text-align:right">₹ 0.00</td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
          <div class="col-12"><label class="form-label">ADVANCE RECEIVED <span style="font-weight:400;color:var(--pp-stone-500)">(auto, from the Sale Order)</span></label><input class="form-control" id="invAdvanceReceived" value="<?= $advanceReceived > 0 ? h(inr($advanceReceived)) : '' ?>" placeholder="No advance recorded on this sale order" readonly></div>
          <div class="col-12">
            <div class="d-flex justify-content-end">
              <div style="min-width:280px;font-size:13px">
                <div class="d-flex justify-content-between py-1"><span>Item Amount</span><span class="mono" id="invSummaryItem">₹ 0.00</span></div>
                <div class="d-flex justify-content-between py-1"><span>CGST</span><span class="mono" id="invSummaryCgst">₹ 0.00</span></div>
                <div class="d-flex justify-content-between py-1"><span>SGST</span><span class="mono" id="invSummarySgst">₹ 0.00</span></div>
                <div class="d-flex justify-content-between py-1" style="border-top:1px solid var(--pp-stone-200)"><span>Total Invoice Value</span><span class="mono" id="invSummaryTotal">₹ 0.00</span></div>
                <div class="d-flex justify-content-between py-1" style="font-weight:700;font-size:15px"><span>Final Payable Amount</span><span class="mono" id="invSummaryPayable">₹ 0.00</span></div>
                <div class="d-flex justify-content-between py-1" id="invSummaryAdvanceRow" style="display:none;color:var(--pp-stone-600)"><span>− Advance Received</span><span class="mono" id="invSummaryAdvance">₹ 0.00</span></div>
                <div class="d-flex justify-content-between py-1" id="invSummaryBalanceRow" style="display:none;font-weight:700;font-size:15px;border-top:1px solid var(--pp-stone-200);padding-top:6px"><span>Balance Due to Collect</span><span class="mono" id="invSummaryBalance">₹ 0.00</span></div>
                <div id="invBalanceNote" style="display:none;font-size:11px;color:var(--pp-stone-500);margin-top:4px;max-width:280px">Shown for reference only — the invoice itself is still recorded at the Final Payable Amount above; apply the advance as a payment separately.</div>
              </div>
            </div>
          </div>
        </div>
        <div class="d-flex gap-2 mt-4">
          <button class="btn btn-pp" type="submit"<?= !$sos ? ' disabled' : '' ?>>Generate Invoice</button>
          <a class="btn-soft" href="<?= h(url('invoices')) ?>" style="text-decoration:none">Cancel</a>
        </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('invForm');
      var errBox = document.getElementById('invFormError');
      var SO_MAP = <?= json_encode($soMap) ?>;
      var SO_UNIT_OPTIONS = <?= json_encode($soUnitOptions) ?>;
      var GST_RATE_OPTIONS = [0, 5, 12, 18, 28];
      var soSelect = document.getElementById('soSelect');
      var advanceInput = document.getElementById('invAdvanceReceived');
      var lineBody = document.getElementById('invLineItemsBody');

      function fmtInr(n) {
        n = Number(n) || 0;
        return '₹ ' + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      }
      function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
          return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
      }
      function rawNum(input) {
        var raw = (input && input.value || '').replace(/[^0-9.]/g, '');
        return parseFloat(raw) || 0;
      }
      function unitOptionsHtml(selected) {
        var html = '<option value=""' + (selected ? '' : ' selected') + '>—</option>';
        SO_UNIT_OPTIONS.forEach(function (u) {
          html += '<option value="' + escapeHtml(u) + '"' + (u === selected ? ' selected' : '') + '>' + escapeHtml(u) + '</option>';
        });
        return html;
      }
      function gstOptionsHtml(selected) {
        var html = '';
        GST_RATE_OPTIONS.forEach(function (rate) {
          html += '<option value="' + rate + '"' + (String(rate) === String(selected) ? ' selected' : '') + '>' + rate + '%</option>';
        });
        return html;
      }

      function recalcLines() {
        // Each line's own GST % drives its own CGST/SGST split (same pattern as the Sale Order form) -
        // the invoice is no longer forced to a single flat rate across every line. Only checked
        // (inv-line-include) rows count toward the totals or the amount shown - an unchecked row is
        // excluded from the invoice entirely, same as it will be on submit.
        var itemAmount = 0, cgstAmt = 0, sgstAmt = 0;
        lineBody.querySelectorAll('tr.inv-line-row').forEach(function (tr) {
          var included = tr.querySelector('.inv-line-include').checked;
          tr.style.opacity = included ? '' : '0.45';
          var qty = parseFloat(tr.querySelector('.inv-line-qty').value) || 0;
          var rate = parseFloat(tr.querySelector('.inv-line-rate').value) || 0;
          var lineGstPct = parseFloat(tr.querySelector('.inv-line-gst').value) || 0;
          var lineTotal = qty * rate;
          var halfGst = lineGstPct / 2;
          if (included) {
            itemAmount += lineTotal;
            cgstAmt += lineTotal * halfGst / 100;
            sgstAmt += lineTotal * halfGst / 100;
          }
          tr.querySelector('.inv-line-amount').textContent = included ? fmtInr(lineTotal + lineTotal * lineGstPct / 100) : '—';
        });

        var advance = rawNum(advanceInput);

        var gst = cgstAmt + sgstAmt;
        var total = itemAmount + gst;
        // Note: a Sale Order with linked Material Supply cost still has that amount deducted from the
        // actual saved invoice's Payable Amount server-side (api/invoices.php computes it independently
        // from the Sale Order, not from this form) - it's just no longer shown/previewed on this form.
        var payable = total;

        document.getElementById('invSummaryItem').textContent = fmtInr(itemAmount);
        document.getElementById('invSummaryCgst').textContent = fmtInr(cgstAmt);
        document.getElementById('invSummarySgst').textContent = fmtInr(sgstAmt);
        document.getElementById('invSummaryTotal').textContent = fmtInr(total);
        document.getElementById('invSummaryPayable').textContent = fmtInr(payable);

        // Advance Received / Balance Due are reference-only figures (see invBalanceNote) - the invoice
        // itself is still recorded at Final Payable Amount, since there's no existing ledger entry for
        // advances received that this could safely net against without risking the books going out of
        // balance.
        var advanceRow = document.getElementById('invSummaryAdvanceRow');
        var balanceRow = document.getElementById('invSummaryBalanceRow');
        var balanceNote = document.getElementById('invBalanceNote');
        if (advance > 0) {
          advanceRow.style.display = '';
          balanceRow.style.display = '';
          balanceNote.style.display = '';
          document.getElementById('invSummaryAdvance').textContent = fmtInr(advance);
          document.getElementById('invSummaryBalance').textContent = fmtInr(Math.max(0, payable - advance));
        } else {
          advanceRow.style.display = 'none';
          balanceRow.style.display = 'none';
          balanceNote.style.display = 'none';
        }
      }

      function lineRowHtml(l) {
        return '<tr class="inv-line-row" data-orig-index="' + l.origIndex + '">' +
          '<td style="text-align:center;vertical-align:middle"><input type="checkbox" class="inv-line-checkbox inv-line-include" checked></td>' +
          '<td><input class="form-control inv-line-item" name="invLineItem[]" maxlength="150" value="' + escapeHtml(l.item) + '"></td>' +
          '<td><input class="form-control mono inv-line-hsn" name="invLineHsn[]" maxlength="20" value="' + escapeHtml(l.hsn) + '"></td>' +
          '<td><input class="form-control inv-line-drawing" name="invLineDrawing[]" maxlength="100" value="' + escapeHtml(l.drawingNo) + '"></td>' +
          '<td><input class="form-control mono inv-line-clientpo" name="invLineClientPO[]" maxlength="100" value="' + escapeHtml(l.clientPO) + '"></td>' +
          '<td><input type="number" step="any" min="0" class="form-control inv-line-qty" name="invLineQty[]" value="' + (l.qty || 0) + '"></td>' +
          '<td><select class="form-select inv-line-unit" name="invLineUnit[]">' + unitOptionsHtml(l.unit || '') + '</select></td>' +
          '<td><input type="number" step="any" min="0" class="form-control inv-line-rate" name="invLineRate[]" value="' + (l.rate || 0) + '"></td>' +
          '<td><select class="form-select inv-line-gst" name="invLineGst[]">' + gstOptionsHtml(l.gstPct || 0) + '</select></td>' +
          '<td class="mono inv-line-amount" style="text-align:right">₹ 0.00</td></tr>';
      }

      var selectAll = document.getElementById('invLineSelectAll');
      function syncSelectAllState() {
        if (!selectAll) return;
        var boxes = lineBody.querySelectorAll('.inv-line-include');
        var checkedCount = lineBody.querySelectorAll('.inv-line-include:checked').length;
        selectAll.checked = boxes.length > 0 && checkedCount === boxes.length;
        selectAll.indeterminate = checkedCount > 0 && checkedCount < boxes.length;
      }

      function syncSoDetails() {
        if (!soSelect) return;
        var d = SO_MAP[soSelect.value];
        if (d) {
          lineBody.innerHTML = (d.lines || []).map(lineRowHtml).join('');
          if (advanceInput) advanceInput.value = (Number(d.advanceReceived) || 0) > 0 ? d.advanceReceivedFmt : '';
          syncSelectAllState();
          recalcLines();
        }
      }
      if (soSelect) {
        soSelect.addEventListener('change', syncSoDetails);
      }
      if (selectAll) {
        selectAll.addEventListener('change', function () {
          lineBody.querySelectorAll('.inv-line-include').forEach(function (cb) { cb.checked = selectAll.checked; });
          syncSelectAllState();
          recalcLines();
        });
      }
      lineBody.addEventListener('input', function (e) {
        if (e.target.classList.contains('inv-line-qty') || e.target.classList.contains('inv-line-rate')) recalcLines();
      });
      lineBody.addEventListener('change', function (e) {
        if (e.target.classList.contains('inv-line-include')) { syncSelectAllState(); recalcLines(); }
        else if (e.target.classList.contains('inv-line-gst') || e.target.classList.contains('inv-line-unit')) recalcLines();
      });
      syncSelectAllState();
      recalcLines();

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var lineItems = [];
        lineBody.querySelectorAll('tr.inv-line-row').forEach(function (tr) {
          if (!tr.querySelector('.inv-line-include').checked) return;
          var item = tr.querySelector('.inv-line-item').value.trim();
          var hsn = tr.querySelector('.inv-line-hsn').value.trim();
          var drawingNo = tr.querySelector('.inv-line-drawing').value.trim();
          var clientPO = tr.querySelector('.inv-line-clientpo').value.trim();
          var qty = tr.querySelector('.inv-line-qty').value.trim();
          var unit = tr.querySelector('.inv-line-unit').value;
          var rate = tr.querySelector('.inv-line-rate').value.trim();
          var gstPct = tr.querySelector('.inv-line-gst').value;
          if (item === '' && qty === '' && rate === '') return;
          lineItems.push({ item: item, hsn: hsn, drawingNo: drawingNo, clientPO: clientPO, qty: qty, unit: unit, rate: rate, gstPct: gstPct, origIndex: tr.dataset.origIndex });
        });
        if (!lineItems.length) {
          showError('Select at least one line item to include in the invoice.');
          return;
        }
        var payload = {
          soId: fd.get('soId') || '',
          billNo: fd.get('billNo') || '',
          date: fd.get('date') || '',
          lineItems: lineItems
        };

        fetch(BASE + '/api/invoices.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = '<?= url('invoices') ?>';
            } else {
              showError(res.data.error || 'Could not generate the invoice.');
            }
          })
          .catch(function () { showError('Could not generate the invoice. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
