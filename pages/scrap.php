<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();

$co = current_company();

if (is_post() && post('action') === 'update_scrap_status') {
    csrf_verify();
    $id = trim((string)post('id'));
    $s = db_find('scrapEntries', $id);
    if ($s && ($s['companyId'] ?? '') === $co['id']) {
        $st = post('disposedStatus');
        if (in_array($st, ['in-store', 'sold', 'sent-recycle'], true)) {
            $s['disposedStatus'] = $st;
            if ($st === 'sold') {
                $s['soldTo'] = trim((string)post('soldTo'));
                $s['amount'] = max(0, (float)post('amount'));
            } else {
                $s['soldTo'] = '';
                $s['amount'] = 0;
            }
            if (post('remarks') !== null) $s['remarks'] = trim((string)post('remarks'));
            $s = production_hydrate_record_identity($s, true, 'scrapEntries');
            db_save('scrapEntries', $s);
            flash_success('Scrap entry updated successfully.');
        }
    }
    redirect(url('scrap'));
}

$all = array_map(fn($s) => production_hydrate_record_identity($s, true, 'scrapEntries'), production_sorted_by_date(db_scoped('scrapEntries')));

if (get('export')) {
    if (!$all) {
        flash_error('No scrap entries to export');
        redirect(url('scrap'));
    }
    if (get('export') === 'csv') {
        $rows = array_map(function($s) {
            $w = (float)($s['weightKg'] ?? 0);
            $val = !empty($s['amount']) ? (float)$s['amount'] : (!empty($s['value']) ? (float)$s['value'] : round($w * 40.0, 2));
            return [
                $s['date'] ?? '', $s['jobCardId'] ?? '', $s['customerName'] ?? '', $s['productName'] ?? '', $s['drawingNumber'] ?? '',
                $s['stage'] ?? '', $s['type'] ?? '', $s['qtyPcs'] ?? 0, $w, $s['disposedStatus'] ?? '', $s['soldTo'] ?? '', $val
            ];
        }, $all);
        csv_download($co['code'] . '_Scrap_Report.csv', ['Date', 'Job Card / Batch', 'Customer', 'Product', 'Drawing No', 'Stage', 'Type', 'Qty (Pcs)', 'Weight (Kg)', 'Status', 'Sold To', 'Value (₹)'], $rows);
    }
    $rows = [];
    foreach ($all as $i => $s) {
        $w = (float)($s['weightKg'] ?? 0);
        $val = !empty($s['amount']) ? (float)$s['amount'] : (!empty($s['value']) ? (float)$s['value'] : round($w * 40.0, 2));
        $rows[] = [$i + 1, h(fmt_date($s['date'] ?? '')), h($s['jobCardId'] ?? '-'), h(($s['customerName'] ?? '') ?: '-'), h($s['productName'] ?? '-'),
            h(($s['drawingNumber'] ?? '') ?: '-'), h($s['stage'] ?? '-'), h($s['type'] ?? '-'), h(!empty($s['qtyPcs']) ? $s['qtyPcs'] : '-'),
            h(number_format($w, 2) . ' Kg'), h(strtoupper(str_replace('-', ' ', $s['disposedStatus'] ?? '')) ?: '-'), h($val > 0 ? inr($val) : '-')];
    }
    print_document('Scrap Report', ['#', 'Date', 'Job Card', 'Customer', 'Product', 'Drawing No', 'Stage', 'Type', 'Qty (Pcs)', 'Weight', 'Status', 'Value'], $rows);
}

layout_start('scrap');

// ---- KPIs (always over the full unfiltered set) ----
$totalKg = 0.0; $soldAmt = 0.0; $inStore = 0; $sentRecycle = 0; $totalVal = 0.0;
foreach ($all as $s) {
    $w = (float)($s['weightKg'] ?? 0);
    $totalKg += $w;
    $ds = $s['disposedStatus'] ?? '';
    $amt = (float)($s['amount'] ?? 0);
    $val = $amt > 0 ? $amt : ((float)($s['value'] ?? 0) ?: round($w * 40));
    $totalVal += $val;
    if ($ds === 'sold') $soldAmt += $amt;
    if ($ds === 'in-store') $inStore++;
    if ($ds === 'sent-recycle') $sentRecycle++;
}

// ---- Search + Status + Date filter ----
$q = trim((string)get('q', ''));
$status = (string)get('status', '');
$dateFrom = (string)get('scrapFrom', '');
$dateTo = (string)get('scrapTo', '');
$filtered = array_values(array_filter($all, function ($s) use ($q, $status, $dateFrom, $dateTo) {
    if ($status !== '' && ($s['disposedStatus'] ?? '') !== $status) return false;
    $sd = (string)($s['date'] ?? '');
    if ($dateFrom !== '' && ($sd === '' || $sd < $dateFrom)) return false;
    if ($dateTo !== '' && ($sd === '' || $sd > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($s['jobCardId'] ?? '') . ' ' . ($s['customerName'] ?? '') . ' ' . ($s['productName'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
?>
    <div class="page-head">
      <div><h3>Scrap Management</h3><div class="desc"><?= h($co['name']) ?> &middot; waste tracked across every production stage</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card amber"><div class="lbl">Total Scrap Logged</div><div class="val"><?= h(number_format($totalKg, 1)) ?> Kg</div></div>
      <div class="kpi-card green"><div class="lbl">Total Scrap Value</div><div class="val"><?= h(inr($totalVal)) ?></div><div class="sub"><?= h(inr($soldAmt)) ?> sold &middot; ₹40/Kg est.</div></div>
      <div class="kpi-card blue"><div class="lbl">In Store</div><div class="val"><?= $inStore ?></div><div class="sub">entries pending disposal</div></div>
      <div class="kpi-card purple"><div class="lbl">Sent for Recycle</div><div class="val"><?= $sentRecycle ?></div><div class="sub">entries</div></div>
    </div>

    <?= filter_bar_html('Search by job card, customer or product…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'in-store' => 'In Store', 'sold' => 'Sold', 'sent-recycle' => 'Sent for Recycle']],
    ], 'q', [], [
        ['param' => 'scrap', 'label' => 'Scrap Date'],
    ]) ?>

    <div class="card-pp card-flush has-table">
      <div class="table-responsive">
        <table class="pp-table compact-table">
          <thead>
            <tr>
              <th style="width:34px;text-align:center;">#</th>
              <th style="width:78px;white-space:nowrap;">Date</th>
              <th style="width:90px;white-space:nowrap;">Job Card / Batch</th>
              <th style="min-width:110px;">Customer</th>
              <th style="min-width:140px;">Product</th>
              <th style="width:85px;white-space:nowrap;">Drawing No</th>
              <th style="width:75px;white-space:nowrap;">Stage</th>
              <th style="width:65px;white-space:nowrap;">Type</th>
              <th style="width:60px;text-align:right;white-space:nowrap;">Qty (Pcs)</th>
              <th style="width:70px;text-align:right;white-space:nowrap;">Weight</th>
              <th style="width:85px;white-space:nowrap;">Status</th>
              <th style="width:85px;text-align:right;white-space:nowrap;">Value</th>
              <th style="width:130px;text-align:center;white-space:nowrap;">Action</th>
            </tr>
          </thead>
          <tbody id="scrapTbody">
          <?php foreach ($p['rows'] as $i => $s):
              $ds = $s['disposedStatus'] ?? '';
              $cls = $ds === 'sold' ? 'badge-green' : ($ds === 'sent-recycle' ? 'badge-purple' : 'badge-stone');
              $w = (float)($s['weightKg'] ?? 0);
              $amt = (float)($s['amount'] ?? 0);
              $val = $amt > 0 ? $amt : ((float)($s['value'] ?? 0) ?: round($w * 40));
              $scrapDataArr = [
                  'id' => $s['id'], 'jobcard' => $s['jobCardId'] ?? '', 'product' => ($s['productName'] ?? '') ?: ($s['customerName'] ?? ''),
                  'stage' => $s['stage'] ?? '', 'type' => $s['type'] ?? '', 'weight' => $w, 'qty' => $s['qtyPcs'] ?? '',
                  'value' => $val, 'status' => $ds, 'soldto' => $s['soldTo'] ?? '', 'amount' => $amt, 'remarks' => $s['remarks'] ?? '',
              ];
          ?>
            <tr>
              <td class="mono" style="text-align:center;color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
              <td style="white-space:nowrap"><?= h(fmt_date($s['date'] ?? '')) ?></td>
              <td class="mono" style="white-space:nowrap"><?= h($s['jobCardId'] ?? '') ?></td>
              <td style="min-width:110px;word-break:break-word"><?= h(($s['customerName'] ?? '') ?: '-') ?></td>
              <td style="min-width:140px;word-break:break-word"><?= h(($s['productName'] ?? '') ?: '-') ?></td>
              <td class="mono" style="white-space:nowrap"><?= h(($s['drawingNumber'] ?? '') ?: '-') ?></td>
              <td style="white-space:nowrap"><?= h($s['stage'] ?? '') ?></td>
              <td style="white-space:nowrap"><?= h($s['type'] ?? '') ?></td>
              <td class="mono" style="text-align:right;white-space:nowrap"><?= !empty($s['qtyPcs']) ? h($s['qtyPcs']) : '-' ?></td>
              <td class="mono" style="text-align:right;white-space:nowrap;font-weight:600"><?= h(number_format($w, 2)) ?> Kg</td>
              <td style="white-space:nowrap"><span class="badge-pp <?= h($cls) ?>"><?= h(strtoupper(str_replace('-', ' ', $ds))) ?></span></td>
              <td class="mono" style="text-align:right;white-space:nowrap;font-weight:600"><?= $val > 0 ? h(inr($val)) : '-' ?></td>
              <td style="text-align:center;white-space:nowrap">
                <?= action_menu(array_filter([
                    ['label' => 'Edit', 'icon' => 'fa-pen', 'class' => 'scrap-open', 'href' => '#', 'data' => $scrapDataArr],
                    $ds === 'in-store' ? ['label' => 'Mark as Sold', 'icon' => 'fa-tag', 'class' => 'scrap-open', 'href' => '#', 'data' => $scrapDataArr + ['target' => 'sold']] : null,
                    $ds === 'in-store' ? ['label' => 'Send to Recycle', 'icon' => 'fa-recycle', 'class' => 'scrap-open', 'href' => '#', 'data' => $scrapDataArr + ['target' => 'sent-recycle']] : null,
                ])) ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$p['rows']): ?>
            <tr><td colspan="13"><?= empty_state($q !== '' || $status !== '' ? 'No scrap entries match your search' : 'No scrap entries') ?></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
      <?= $filtered ? pager_html($p) : '' ?>
    </div>

    <!-- Update Scrap Status / Sold Modal -->
    <div id="scrapStatusModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:500px;width:95%;margin:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:#fff;">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-hand-holding-dollar" style="color:var(--pp-green)"></i> <span id="scrapModalTitle">Update Scrap Status</span>
          </h5>
          <button type="button" class="icon-btn" id="closeScrapModalBtn" style="border:0;background:none;font-size:18px;cursor:pointer;color:var(--pp-stone-500);">&times;</button>
        </div>
        <div id="scrapModalSummary" style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:12px 14px;margin-bottom:16px;font-size:12.5px;line-height:1.6;">
          <div><b>Job Card / Batch:</b> <span id="smJobCard" class="mono" style="font-weight:700"></span></div>
          <div><b>Product:</b> <span id="smProduct"></span></div>
          <div><b>Stage:</b> <span id="smStage"></span></div>
          <div style="color:var(--pp-stone-600)">Est. Value: <span id="smEstVal"></span></div>
        </div>
        <form id="scrapStatusForm" method="post" action="<?= h(url('scrap')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="update_scrap_status">
          <input type="hidden" name="id" id="smScrapId" value="">
          <div class="row g-3 mb-1">
            <div class="col-4">
              <label class="form-label" style="font-weight:600;font-size:12px;">TYPE</label>
              <select class="form-select" name="type" id="smType" <?= managed_select_attrs('scrapTypes') ?>>
                <?php foreach (production_scrap_type_options() as $t): ?><option><?= h($t) ?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-4">
              <label class="form-label" style="font-weight:600;font-size:12px;">QTY (PCS)</label>
              <input type="number" min="0" step="1" class="form-control" name="qtyPcs" id="smQty">
            </div>
            <div class="col-4">
              <label class="form-label" style="font-weight:600;font-size:12px;">WEIGHT (KG)</label>
              <input type="number" min="0" step="0.01" class="form-control" name="weightKg" id="smWeightInput">
            </div>
          </div>
          <!-- Status isn't user-editable here - it's set automatically: unchanged for a plain Edit,
               or to the target status when opened via "Mark as Sold" / "Send to Recycle" (see openModal()). -->
          <input type="hidden" name="disposedStatus" id="smDisposedStatus" value="">
          <div id="smSoldFields">
            <div class="mb-3">
              <label class="form-label" style="font-weight:600;font-size:12px;">SOLD TO (BUYER / DEALER NAME) *</label>
              <input type="text" class="form-control" name="soldTo" id="smSoldTo" placeholder="e.g. Local Scrap Dealer, Patel Traders">
            </div>
            <div class="mb-3">
              <label class="form-label" style="font-weight:600;font-size:12px;">SALE AMOUNT / REVENUE (₹) *</label>
              <input type="number" step="0.01" min="0" class="form-control" name="amount" id="smAmount" placeholder="Total realized sale value">
              <div style="font-size:11px;color:var(--pp-stone-500);margin-top:4px;">Pre-filled with estimated scrap value. You can adjust the exact agreed amount.</div>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">REMARKS / NOTES</label>
            <input type="text" class="form-control" name="remarks" id="smRemarks" placeholder="Optional notes or invoice/gate pass reference">
          </div>
          <div class="d-flex justify-content-end gap-2 mt-4">
            <button type="button" class="btn-soft" id="cancelScrapModalBtn">Cancel</button>
            <button type="submit" class="btn btn-pp" id="smSubmitBtn" style="background:var(--pp-green);border-color:var(--pp-green);"><i class="fa-solid fa-check me-1"></i>Save Status</button>
          </div>
        </form>
      </div>
    </div>

<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var tbody = document.getElementById('scrapTbody');

  var modal = document.getElementById('scrapStatusModal');
  var form = document.getElementById('scrapStatusForm');
  var statusSel = document.getElementById('smDisposedStatus');
  var soldFields = document.getElementById('smSoldFields');
  var closeBtn = document.getElementById('closeScrapModalBtn');
  var cancelBtn = document.getElementById('cancelScrapModalBtn');

  function inr(n) {
    n = Number(n) || 0;
    return '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 2 });
  }

  function openModal(d, targetStatus) {
    document.getElementById('smScrapId').value = d.id || '';
    document.getElementById('smJobCard').textContent = d.jobcard || '-';
    document.getElementById('smProduct').textContent = d.product || '-';
    document.getElementById('smStage').textContent = d.stage || '-';

    var typeSel = document.getElementById('smType');
    if (d.type && ![].slice.call(typeSel.options).some(function (o) { return o.value === d.type; })) {
      typeSel.add(new Option(d.type, d.type));
    }
    typeSel.value = d.type || '';
    // The custom dropdown widget (select.js) only repaints its visible button label on a real
    // 'change' event - setting .value programmatically doesn't fire one, so force a resync here,
    // otherwise the button keeps showing its stale/placeholder text until the user hovers it.
    typeSel.dispatchEvent(new Event('change', { bubbles: true }));
    document.getElementById('smQty').value = d.qty || '';
    document.getElementById('smWeightInput').value = d.weight || '';

    var w = Number(d.weight) || 0;
    var estVal = Number(d.value) || Math.round(w * 40);
    document.getElementById('smEstVal').textContent = inr(estVal);

    // Status isn't user-editable here: a plain Edit keeps the entry's current status unchanged, while
    // the "Mark as Sold" / "Send to Recycle" quick actions pass their own target status through.
    var curStatus = targetStatus || d.status || 'in-store';
    statusSel.value = curStatus;
    toggleSoldFields();

    document.getElementById('smSoldTo').value = d.soldto || (curStatus === 'sold' ? 'Local Scrap Dealer' : '');
    var currentAmt = Number(d.amount) || 0;
    document.getElementById('smAmount').value = currentAmt > 0 ? currentAmt : (estVal > 0 ? estVal : '');
    document.getElementById('smRemarks').value = d.remarks || '';

    modal.style.display = 'flex';
  }

  function closeModal() { modal.style.display = 'none'; }

  function toggleSoldFields() {
    var isSold = statusSel.value === 'sold';
    var isRecycle = statusSel.value === 'sent-recycle';
    soldFields.style.display = isSold ? 'block' : 'none';
    var soldToInput = document.getElementById('smSoldTo');
    var amountInput = document.getElementById('smAmount');
    var submitBtn = document.getElementById('smSubmitBtn');
    var modalTitle = document.getElementById('scrapModalTitle');
    var remarksInput = document.getElementById('smRemarks');

    if (isSold) {
      soldToInput.setAttribute('required', 'required');
      amountInput.setAttribute('required', 'required');
      modalTitle.textContent = 'Record Scrap Sale';
      submitBtn.style.background = 'var(--pp-green)';
      submitBtn.style.borderColor = 'var(--pp-green)';
      submitBtn.innerHTML = '<i class="fa-solid fa-check me-1"></i>Save as Sold';
      remarksInput.placeholder = 'Optional notes or invoice/gate pass reference';
    } else if (isRecycle) {
      soldToInput.removeAttribute('required');
      amountInput.removeAttribute('required');
      modalTitle.textContent = 'Send Scrap for Recycle';
      submitBtn.style.background = 'var(--pp-purple)';
      submitBtn.style.borderColor = 'var(--pp-purple)';
      submitBtn.innerHTML = '<i class="fa-solid fa-recycle me-1"></i>Confirm Sent for Recycle';
      remarksInput.placeholder = 'e.g. Sent to in-house furnace / EcoMetal Recyclers / DC reference';
    } else {
      soldToInput.removeAttribute('required');
      amountInput.removeAttribute('required');
      modalTitle.textContent = 'Update Scrap Status';
      submitBtn.style.background = 'var(--pp-stone-700)';
      submitBtn.style.borderColor = 'var(--pp-stone-700)';
      submitBtn.innerHTML = '<i class="fa-solid fa-check me-1"></i>Save Status';
      remarksInput.placeholder = 'Optional notes or reference';
    }
  }

  if (closeBtn) closeBtn.addEventListener('click', closeModal);
  if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
  modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var id = document.getElementById('smScrapId').value;
    var status = statusSel.value;
    var soldTo = document.getElementById('smSoldTo').value.trim();
    var amount = parseFloat(document.getElementById('smAmount').value) || 0;
    var remarks = document.getElementById('smRemarks').value.trim();
    var type = document.getElementById('smType').value;
    var qtyPcs = parseFloat(document.getElementById('smQty').value) || 0;
    var weightKg = parseFloat(document.getElementById('smWeightInput').value) || 0;

    if (status === 'sold' && !soldTo) {
      alert('Please enter the buyer or dealer name in Sold To.');
      document.getElementById('smSoldTo').focus();
      return;
    }
    if (qtyPcs <= 0 && weightKg <= 0) {
      alert('Enter a quantity or weight greater than zero.');
      return;
    }

    var submitBtn = document.getElementById('smSubmitBtn');
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Saving...';

    fetch(BASE + '/api/scrap.php?id=' + encodeURIComponent(id), {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': window.CSRF_TOKEN || ''
      },
      credentials: 'same-origin',
      body: JSON.stringify({
        id: id,
        disposedStatus: status,
        soldTo: status === 'sold' ? soldTo : '',
        amount: status === 'sold' ? amount : 0,
        remarks: remarks,
        type: type,
        qtyPcs: qtyPcs,
        weightKg: weightKg,
        csrf: window.CSRF_TOKEN || ''
      })
    })
    .then(function (r) { return r.json(); })
    .then(function (res) {
      submitBtn.disabled = false;
      submitBtn.innerHTML = '<i class="fa-solid fa-check me-1"></i>Save Status';
      if (res.error) {
        alert(res.error);
        return;
      }
      window.location.reload();
    })
    .catch(function () {
      // Fallback to standard form submit if fetch fails
      form.submit();
    });
  });

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.scrap-open');
    if (!btn) return;
    e.preventDefault();
    openModal(btn.dataset, btn.dataset.target || null);
  });
})();
</script>
<?php layout_end();
