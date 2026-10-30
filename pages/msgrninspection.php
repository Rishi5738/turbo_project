<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_detail_grid() for the saved-details summary
require_login();

$co = current_company();
$listUrl = url('grn', ['tab' => 'grn', 'source' => 'ms']);
$grnId = (string)get('id');
$grn = $grnId !== '' ? db_find('msGrn', $grnId) : null;
if (!$grn || ($grn['companyId'] ?? '') !== $co['id']) {
    flash_error('GRN not found.');
    redirect($listUrl);
}
$m = db_find('materialSupplies', (string)($grn['materialSupplyId'] ?? ''));
if (!$m) {
    flash_error('Material supply entry not found for this GRN.');
    redirect($listUrl);
}
$lineIndex = (int)($grn['lineIndex'] ?? 0);
$lines = ms_line_items($m);
$itemName = $grn['item'] ?? (string)($lines[$lineIndex]['material'] ?? '-');
$unit = $grn['unit'] ?? (string)($lines[$lineIndex]['unit'] ?? 'Kg');
$selfUrl = url('msgrninspection', ['id' => $grn['id']]);

// This GRN row's own current remaining qty - everything not yet returned or stored - is the single cap
// every quantity on this page is validated against. Mirrors the Purchase Order Inspection screen's own
// per-GRN cap, but simpler: a Material Supply GRN row is never split into several "-stored-N" rows (see
// ms_grn_apply_received()), so there's exactly one number to cap against, not a blended total.
$remainingQty = (float)($grn['qty'] ?? 0);
$stocked = ($grn['status'] ?? 'pending_stock') === 'stocked';
$completed = $stocked || $remainingQty <= 0.0001;

if (is_post() && post('action') === 'save_inspection') {
    csrf_verify();
    if ($completed) {
        flash_error('Nothing left to inspect on this GRN - it has already been fully returned or stored.');
        redirect($selfUrl);
    }
    $inspector = trim((string)post('inspector'));
    $inspDate = trim((string)post('inspDate'));
    $remarks = trim((string)post('remarks'));
    $raiseReturn = post('raiseReturn') === '1';
    $returnQtyRaw = trim((string)post('returnQty'));
    $returnReason = trim((string)post('returnReason'));
    $storeRemaining = post('storeRemaining') === '1';

    $inspectedQtyRaw = trim((string)post('inspectedQty'));

    $errors = [];
    if (mb_strlen($inspector) > 150) $errors[] = 'Inspector name must be at most 150 characters.';
    if ($inspDate !== '' && ($e = validate_date($inspDate, false, 'Inspection date'))) $errors[] = $e;
    if (mb_strlen($remarks) > 1000) $errors[] = 'Remarks must be at most 1000 characters.';
    if (($e = purchasing_num_error($inspectedQtyRaw, 'Inspected Qty', 0, $remainingQty, true, true)) !== null) $errors[] = $e;
    $inspectedQty = $inspectedQtyRaw !== '' && is_numeric($inspectedQtyRaw) ? (float)$inspectedQtyRaw : $remainingQty;

    $returnQty = 0.0;
    if ($raiseReturn) {
        if (($e = purchasing_num_error($returnQtyRaw, 'Qty Returned', 0, $remainingQty, true, true)) !== null) $errors[] = $e;
        if (($e = purchasing_len_error($returnReason, 'Reason', 500)) !== null) $errors[] = $e;
        $returnQty = $returnQtyRaw !== '' ? (float)$returnQtyRaw : 0.0;
    }

    // Inspection Report / Photo: required on every save (at least one file), same rule (5 MB each,
    // PDF/JPG/PNG) as the Purchase Order Inspection screen - multiple files are supported.
    [$reportFilesData, $reportFileErr] = purchasing_read_uploaded_files('reportFile', 5 * 1024 * 1024,
        ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'], 'Inspection Report / Photo');
    if ($reportFileErr) {
        $errors[] = $reportFileErr;
    } elseif (!$reportFilesData) {
        $errors[] = 'Inspection Report / Photo is required.';
    }

    if ($errors) {
        flash_error(implode(' ', $errors));
        redirect($selfUrl);
    }

    try {
        db_tx(function () use ($co, $grn, $m, $lineIndex, $itemName, $unit, $inspector, $inspDate, $remarks, $remainingQty, $inspectedQty, $raiseReturn, $returnQty, $returnReason, $storeRemaining, $reportFilesData) {
            $storedQty = 0.0;
            if ($raiseReturn && $returnQty > 0.0001) {
                ms_grn_deduct($grn['id'], $returnQty, $returnReason, $inspDate);
            }
            if ($storeRemaining) {
                $grnAfter = db_find('msGrn', $grn['id']);
                if ($grnAfter && ($grnAfter['status'] ?? '') !== 'stocked' && (float)($grnAfter['qty'] ?? 0) > 0.0001) {
                    $res = ms_grn_apply_received($grn['id']);
                    $storedQty = (float)($res['qty'] ?? 0);
                }
            }
            db_save('inspections', [
                'id' => uid('INSP'),
                'companyId' => $co['id'],
                'source' => 'ms',
                'grnId' => $grn['id'],
                'materialSupplyId' => $m['id'],
                'soId' => $m['soId'] ?? '',
                'lineIndex' => $lineIndex,
                'item' => $itemName,
                'unit' => $unit,
                'date' => $inspDate !== '' ? $inspDate : today(),
                'inspector' => $inspector,
                'remarks' => $remarks,
                'receivedQty' => $remainingQty,
                'inspectedQty' => $inspectedQty,
                'returnedQty' => $raiseReturn ? $returnQty : 0.0,
                'storedQty' => $storedQty,
                'reportFiles' => $reportFilesData,
            ]);
        });
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
        redirect($selfUrl);
    }

    $msg = 'Inspection saved.';
    if ($raiseReturn && $returnQty > 0.0001) $msg .= ' Return logged to Material Supply.';
    if ($storeRemaining) $msg .= ' Remaining qty stored to inventory.';
    flash_success($msg);
    redirect($listUrl);
}

// Every inspection ever saved against this GRN - a brand-new row per Save, never overwritten, so the
// full history stays visible and survives a refresh.
$savedInspections = db_where('inspections', 'grnId', $grn['id']);
usort($savedInspections, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

layout_start('grn');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" href="<?= h($listUrl) ?>" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Inspection Sheet</h3><div class="desc"><?= h($co['name']) ?> &middot; <?= h($grn['id']) ?></div></div>
      </div>
    </div>
    <div class="card-pp">
      <div class="nav-section" style="margin:0 0 10px">Receipt Details</div>
      <?= stock_detail_grid([
          ['GRN No.', h($grn['id'])],
          ['MS No.', h($m['id'])],
          ['SO No.', h(($m['soId'] ?? '') ?: '-')],
          ['Item', h($itemName)],
          ['Remaining Qty', h(purchasing_num($remainingQty)) . ' ' . h($unit)],
          ['Returned So Far', h(purchasing_num((float)($grn['returnedQty'] ?? 0))) . ' ' . h($unit)],
          ['Received Date', !empty($grn['date']) ? h(fmt_date($grn['date'])) : '-'],
          ['Invoice / DC No.', h(($grn['invoiceNo'] ?? '') ?: '-')],
          ['Received By', h(($grn['receivedBy'] ?? '') ?: '-')],
          ['Remarks', h(($grn['remarks'] ?? '') ?: '-')],
      ]) ?>
    </div>
    <div class="card-pp">
      <div class="nav-section" style="margin:0 0 10px">Saved Inspection Records (<?= count($savedInspections) ?>)</div>
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr><th style="width:4%">#</th><th>Date</th><th>Inspector</th><th>Inspected</th><th>Returned</th><th>Stored</th><th style="width:220px">Remarks</th><th>Report</th></tr></thead>
        <tbody>
          <?php foreach ($savedInspections as $i => $r): ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td>
            <td><?= h(!empty($r['date']) ? fmt_date($r['date']) : '-') ?></td>
            <td><?= h(($r['inspector'] ?? '') ?: '-') ?></td>
            <td class="mono"><?= isset($r['inspectedQty']) ? h(purchasing_num($r['inspectedQty'])) . ' ' . h($unit) : '-' ?></td>
            <td class="mono"><?= (float)($r['returnedQty'] ?? 0) > 0 ? h(purchasing_num($r['returnedQty'])) . ' ' . h($unit) : '-' ?></td>
            <td class="mono"><?= (float)($r['storedQty'] ?? 0) > 0 ? h(purchasing_num($r['storedQty'])) . ' ' . h($unit) : '-' ?></td>
            <td style="white-space:normal;max-width:220px"><div style="display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden" title="<?= h(($r['remarks'] ?? '') ?: '') ?>"><?= h(($r['remarks'] ?? '') ?: '-') ?></div></td>
            <td><?php
              $repFiles = !empty($r['reportFiles']) && is_array($r['reportFiles']) ? $r['reportFiles'] : (!empty($r['reportFile']['dataUrl']) ? [$r['reportFile']] : []);
              if ($repFiles) {
                  foreach ($repFiles as $rfi => $rf) {
                      if (empty($rf['dataUrl'])) continue;
                      echo ($rfi > 0 ? ' ' : '') . '<a href="' . h($rf['dataUrl']) . '" target="_blank" rel="noopener" title="' . h($rf['name'] ?? '') . '"><i class="fa-solid fa-paperclip"></i></a>';
                  }
              } else {
                  echo '-';
              }
            ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$savedInspections): ?>
          <tr><td colspan="8"><?= empty_state('No inspection saved yet for this GRN - fill in the form below and click Save') ?></td></tr>
          <?php endif; ?>
        </tbody>
      </table>
      </div>
    </div>
    <?php if ($completed): ?>
    <div class="card-pp">
      <div style="font-size:13px;color:var(--pp-stone-500)">This GRN has already been fully <?= $stocked ? 'stored to inventory' : 'returned' ?> - there is nothing left to inspect.</div>
    </div>
    <?php else: ?>
    <div class="card-pp">
      <div id="inspFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="nav-section" style="margin:0 0 10px">New Inspection Entry</div>
      <form method="post" action="<?= h($selfUrl) ?>" id="inspectionForm" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_inspection">
        <div class="row g-3 mb-2">
          <div class="col-6">
            <label class="form-label">INSPECTOR NAME</label>
            <input class="form-control" name="inspector" maxlength="150" placeholder="Name of inspector">
          </div>
          <div class="col-6">
            <label class="form-label">INSPECTION DATE</label>
            <input type="date" class="form-control" name="inspDate" value="<?= h(today()) ?>">
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label">INSPECTED QTY (<?= h($unit) ?>) *</label>
          <input type="number" step="any" min="0.001" max="<?= h($remainingQty) ?>" class="form-control" name="inspectedQty" id="inspInspectedQty" value="<?= h(purchasing_num($remainingQty)) ?>">
          <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:4px">Up to this GRN's full remaining qty (<?= h(purchasing_num($remainingQty)) ?> <?= h($unit) ?>) - split it below into Returned / Stored.</div>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspInspectedQtyErr"></div>
        </div>
        <div class="mb-3">
          <label class="form-label">REMARKS / CONDITION</label>
          <textarea class="form-control" name="remarks" rows="3" maxlength="1000" placeholder="Condition / Gate Entry / inspection notes"></textarea>
        </div>
        <div class="mb-3">
          <label class="form-label">INSPECTION REPORT / PHOTO (PDF, JPG or PNG) *</label>
          <input type="file" class="form-control" name="reportFile[]" id="inspReportFile" accept=".pdf,.jpg,.jpeg,.png" multiple>
          <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:4px">Required - max 5 MB each. You can select multiple files.</div>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspReportFileErr"></div>
        </div>

        <div class="nav-section" style="margin:24px 0 10px">Raise Return / Store Inventory</div>
        <div class="mb-3" style="display:flex;align-items:center;gap:8px">
          <input type="checkbox" name="raiseReturn" id="inspEnableReturn" value="1" style="width:16px;height:16px;margin:0">
          <label for="inspEnableReturn" style="font-size:12.5px;font-weight:600;margin:0">Raise Return (material handed back to the customer - no debit note, no money changes hands)</label>
        </div>
        <div class="mb-3">
          <label class="form-label">QTY RETURNED (<?= h($unit) ?>) *</label>
          <input type="number" step="any" min="1" max="<?= h($remainingQty) ?>" class="form-control" name="returnQty" id="inspQty" placeholder="e.g. 5" disabled>
          <div style="font-size:11.5px;color:var(--pp-stone-400);margin-top:4px" id="inspQtyHint">Check "Raise Return" above to enter the return details.</div>
          <div style="font-size:11.5px;color:#dc2626;margin-top:4px;display:none" id="inspQtyErr"></div>
        </div>
        <div class="mb-3">
          <label class="form-label">REASON</label>
          <textarea class="form-control" name="returnReason" id="inspReason" rows="3" placeholder="e.g. Excess material, not required" disabled></textarea>
        </div>
        <div class="mb-3" style="display:flex;align-items:center;gap:8px">
          <input type="checkbox" name="storeRemaining" id="inspStoreRemaining" value="1" checked style="width:16px;height:16px;margin:0">
          <label for="inspStoreRemaining" style="font-size:12.5px;font-weight:600;margin:0">Store remaining qty to Inventory (whatever's left of the Inspected Qty after any Return)</label>
        </div>
        <div style="font-size:11.5px;color:var(--pp-stone-400);margin-bottom:14px" id="inspStoreHint">Will store <?= h(purchasing_num($remainingQty)) ?> <?= h($unit) ?> to inventory.</div>

        <div class="d-flex gap-2 mt-2">
          <a href="<?= h($listUrl) ?>" class="btn btn-pp-outline">Cancel</a>
          <button type="submit" class="btn btn-pp"><i class="fa-solid fa-floppy-disk me-1"></i>Save</button>
        </div>
      </form>
    </div>
    <script>
    (function () {
      var remainingQty = <?= json_encode($remainingQty) ?>;
      var unit = <?= json_encode($unit) ?>;

      var enableCheckbox = document.getElementById('inspEnableReturn');
      var qtyInput = document.getElementById('inspQty');
      var qtyHint = document.getElementById('inspQtyHint');
      var qtyErr = document.getElementById('inspQtyErr');
      var reasonInput = document.getElementById('inspReason');
      var storeCheckbox = document.getElementById('inspStoreRemaining');
      var storeHint = document.getElementById('inspStoreHint');
      var errBox = document.getElementById('inspFormError');
      var form = document.getElementById('inspectionForm');

      function setFieldError(input, errEl, msg) {
        if (msg) {
          errEl.textContent = msg;
          errEl.style.display = '';
          input.classList.add('is-invalid');
        } else {
          errEl.textContent = '';
          errEl.style.display = 'none';
          input.classList.remove('is-invalid');
        }
      }
      function syncHint() {
        qtyHint.textContent = enableCheckbox.checked
          ? ('Allowed: 1 to ' + remainingQty + ' ' + unit)
          : 'Check "Raise Return" above to enter the return details.';
      }
      function syncStoreHint() {
        var returned = enableCheckbox.checked ? (parseFloat(qtyInput.value) || 0) : 0;
        var remaining = Math.max(0, Math.round((remainingQty - returned) * 1000) / 1000);
        storeHint.textContent = storeCheckbox.checked
          ? ('Will store ' + remaining + ' ' + unit + ' to inventory.')
          : (remaining > 0 ? (remaining + ' ' + unit + ' will stay pending for a later inspection.') : '');
      }
      function validateReturnQty() {
        if (!enableCheckbox.checked) { setFieldError(qtyInput, qtyErr, ''); return true; }
        var val = parseFloat(qtyInput.value);
        if (!isFinite(val) || val < 1) { setFieldError(qtyInput, qtyErr, 'Returned quantity must be at least 1 ' + unit + '.'); return false; }
        if (val > remainingQty) { setFieldError(qtyInput, qtyErr, 'Returned quantity cannot exceed the available quantity (' + remainingQty + ' ' + unit + ').'); return false; }
        setFieldError(qtyInput, qtyErr, '');
        return true;
      }

      var inspectedQtyInput = document.getElementById('inspInspectedQty');
      var inspectedQtyErr = document.getElementById('inspInspectedQtyErr');
      function validateInspectedQty() {
        var val = parseFloat(inspectedQtyInput.value);
        if (!isFinite(val) || val <= 0) { setFieldError(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty must be greater than 0 ' + unit + '.'); return false; }
        if (val > remainingQty) { setFieldError(inspectedQtyInput, inspectedQtyErr, 'Inspected Qty cannot exceed the Remaining Qty (' + remainingQty + ' ' + unit + ').'); return false; }
        setFieldError(inspectedQtyInput, inspectedQtyErr, '');
        return true;
      }
      inspectedQtyInput.addEventListener('input', validateInspectedQty);

      enableCheckbox.addEventListener('change', function () {
        var on = enableCheckbox.checked;
        qtyInput.disabled = !on;
        reasonInput.disabled = !on;
        if (!on) { qtyInput.value = ''; reasonInput.value = ''; setFieldError(qtyInput, qtyErr, ''); }
        syncHint();
        syncStoreHint();
      });
      qtyInput.addEventListener('input', function () { validateReturnQty(); syncStoreHint(); });
      storeCheckbox.addEventListener('change', syncStoreHint);
      syncHint();
      syncStoreHint();

      var reportFileInput = document.getElementById('inspReportFile');
      var reportFileErr = document.getElementById('inspReportFileErr');
      function validateReportFile() {
        var hasFile = reportFileInput.files && reportFileInput.files.length > 0;
        if (!hasFile) { setFieldError(reportFileInput, reportFileErr, 'Please upload the Inspection Report / Photo before saving.'); return false; }
        setFieldError(reportFileInput, reportFileErr, '');
        return true;
      }
      reportFileInput.addEventListener('change', validateReportFile);

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        errBox.style.display = 'none';
        var ok = true;
        if (!validateInspectedQty()) ok = false;
        if (!validateReportFile()) ok = false;
        if (enableCheckbox.checked && !validateReturnQty()) ok = false;
        if (!ok) {
          e.preventDefault();
          var firstInvalid = form.querySelector('.is-invalid');
          if (firstInvalid) firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
      });
    })();
    </script>
    <?php endif; ?>
<?php layout_end();
