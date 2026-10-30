<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/accounts.php';
require_login();

$co = current_company();
$source = in_array(get('source'), ['po', 'ms'], true) ? get('source') : 'po';

if (is_post() && post('action') === 'delete_return_confirmed') {
    csrf_verify();
    $r = db_find('returns', post('id'));
    if (!$r || ($r['companyId'] ?? '') !== $co['id']) {
        flash_error('Return not found.');
    } else {
        db_tx(function () use ($r) {
            // Undo this return's own Recv/stock deduction - and only this one's - so deleting a
            // mistaken return restores exactly the quantity it took, same as api/returns.php's DELETE.
            $oldPoId = (string)($r['poId'] ?? '');
            $oldMaterialId = (string)($r['materialId'] ?? '');
            $oldGrnId = (string)($r['grnId'] ?? '');
            $oldReturnGrnRowId = (string)($r['returnGrnRowId'] ?? '');
            $oldRecvQty = isset($r['recvQtyAdjusted']) ? (float)$r['recvQtyAdjusted'] : 0.0;
            $oldStockQty = isset($r['stockQtyAdjusted']) ? (float)$r['stockQtyAdjusted'] : 0.0;
            if ($oldGrnId !== '' && $oldReturnGrnRowId !== '') {
                purchasing_grn_restore($oldReturnGrnRowId, $oldRecvQty);
            } else {
                if ($oldRecvQty > 0.0001 && $oldPoId !== '') {
                    $oldPo = db_find('purchaseOrders', $oldPoId);
                    if ($oldPo) {
                        purchasing_po_restore_unstocked($oldPo, $oldRecvQty, $oldMaterialId, $oldPo['item'] ?? '');
                        db_save('purchaseOrders', $oldPo);
                    }
                }
                if ($oldStockQty > 0.0001 && $oldMaterialId !== '') {
                    purchasing_adjust_stock($oldMaterialId, $oldStockQty);
                }
            }
            if (!empty($r['debitNoteId'])) {
                foreach (array_filter(db_where('journalEntries', 'refId', $r['debitNoteId']), fn($j) => ($j['refType'] ?? '') === 'debitnote') as $j) db_delete('journalEntries', $j['id']);
                db_delete('debitNotes', $r['debitNoteId']);
            }
            db_delete('returns', $r['id']);
        });
        flash_success('Return deleted');
    }
    redirect(url('returns'));
}
if (is_post() && post('action') === 'record_dn_payment') {
    csrf_verify();
    $d = db_find('debitNotes', post('id'));
    if (!$d || ($d['companyId'] ?? '') !== $co['id']) {
        flash_error('Debit note not found.');
        redirect(url('returns', ['q' => get('q', ''), 'dn' => 'with']) . '#debitNotesIssued');
    }
    $payNow = post_num('payAmount');
    // Same fallback as the list display: a debit note issued before Total/Paid/Balance Amount were
    // tracked starts from its own Amount as the total, nothing yet paid.
    $hasAmounts = isset($d['totalAmount']);
    $total = $hasAmounts ? (float)($d['totalAmount'] ?? 0) : (float)($d['amount'] ?? 0);
    $paidSoFar = $hasAmounts ? (float)($d['paidAmount'] ?? 0) : 0.0;
    $balance = round($total - $paidSoFar, 2);
    if ($payNow <= 0.0001) {
        flash_error('Enter an amount greater than 0 to record.');
    } elseif ($payNow > $balance + 0.0001) {
        flash_error('Amount Paid Now (' . inr($payNow) . ') cannot exceed the Balance Amount (' . inr($balance) . ').');
    } else {
        $d['totalAmount'] = $total;
        $d['paidAmount'] = round($paidSoFar + $payNow, 2);
        $d['balanceAmount'] = round($total - $d['paidAmount'], 2);
        if ($d['balanceAmount'] <= 0.0001) $d['status'] = 'issued';
        db_save('debitNotes', $d);
        flash_success('Recorded ' . inr($payNow) . ' paid against debit note ' . $d['id'] . '.');
    }
    redirect(url('returns', ['q' => get('q', ''), 'dn' => 'with']) . '#debitNotesIssued');
}
if (is_post() && post('action') === 'delete_dn_confirmed') {
    csrf_verify();
    $d = db_find('debitNotes', post('id'));
    if (!$d || ($d['companyId'] ?? '') !== $co['id']) {
        flash_error('Debit note not found.');
    } else {
        db_tx(function () use ($d) {
            foreach (array_filter(db_where('journalEntries', 'refId', $d['id']), fn($j) => ($j['refType'] ?? '') === 'debitnote') as $j) db_delete('journalEntries', $j['id']);
            db_delete('debitNotes', $d['id']);
        });
        flash_success('Debit note deleted');
    }
    redirect(url('returns', ['dn' => 'with']) . '#debitNotesIssued');
}

$all = db_scoped('returns');
$debitNotes = db_scoped('debitNotes');

// Customer-supplied material handed back during job-work (ms_grn_deduct() - a plain log, no debit
// note, since nothing is owed to a customer the way it is to a vendor). Raised from the "Inspection"
// action on a Material Supply GRN (pages/msgrninspection.php), not from this page.
$msReturnsAll = db_scoped('msReturns');
$msCustomerNames = [];
foreach (db_scoped('materialSupplies') as $msRec) {
    $name = '-';
    if (!empty($msRec['soId'])) {
        $msSo = db_find('saleOrders', $msRec['soId']);
        if ($msSo) { $msCust = purchasing_customer($msSo['customerId'] ?? ''); if ($msCust) $name = $msCust['name'] ?? '-'; }
    }
    $msCustomerNames[$msRec['id']] = $name;
}

if ($source === 'po' && get('export') === 'csv') {
    $rows = [];
    foreach ($all as $r) {
        $vn = purchasing_vendor_name($r['vendorId'] ?? '');
        $rows[] = [
            $r['id'],
            fmt_date($r['date'] ?? ''),
            $r['poId'] ?? '',
            $vn === '-' ? '' : $vn,
            $r['item'] ?? '',
            $r['qty'] ?? 0,
            $r['reason'] ?? '',
            $r['action'] ?? '',
            $r['returnDCNo'] ?? '',
            $r['debitNoteId'] ?? '',
            $r['debitAmount'] ?? 0,
            $r['status'] ?? ''
        ];
    }
    csv_download($co['code'] . '_Returns.csv', [
        'Return No.', 'Return Date', 'PO Ref', 'Vendor', 'Item Description',
        'Qty Returned', 'Reason for Return', 'Action Taken', 'Return DC No.',
        'Debit Note No.', 'Debit Amount (₹)', 'Status'
    ], $rows);
}
if ($source === 'po' && get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $r) {
        $rows[] = [$i + 1, h($r['id']), h($r['poId'] ?? '-'), h(purchasing_vendor_name($r['vendorId'] ?? '')), h($r['item'] ?? '-'),
            h($r['qty'] ?? 0), h(($r['reason'] ?? '') ?: '-'), h(($r['returnDCNo'] ?? '') ?: '-'), h(($r['debitNoteId'] ?? '') ?: '-'), h(inr($r['debitAmount'] ?? 0))];
    }
    print_document('Returns / Debit Note List', ['#', 'Return No.', 'PO Ref', 'Vendor', 'Item', 'Qty Returned', 'Reason', 'Return DC', 'Debit Note', 'Amount'], $rows);
}
if ($source === 'ms' && get('export') === 'csv') {
    $rows = [];
    foreach ($msReturnsAll as $r) {
        $rows[] = [
            $r['id'], fmt_date($r['date'] ?? ''), $r['materialSupplyId'] ?? '', $r['soId'] ?? '',
            $msCustomerNames[$r['materialSupplyId'] ?? ''] ?? '', $r['item'] ?? '', $r['qty'] ?? 0, $r['unit'] ?? 'Kg', $r['reason'] ?? '',
        ];
    }
    csv_download($co['code'] . '_MaterialSupplyReturns.csv', [
        'Return No.', 'Return Date', 'MS No.', 'SO No.', 'Customer', 'Item Description', 'Qty Returned', 'Unit', 'Reason for Return',
    ], $rows);
}
if ($source === 'ms' && get('export') === 'print') {
    $rows = [];
    foreach ($msReturnsAll as $i => $r) {
        $rows[] = [$i + 1, h($r['id']), h($r['materialSupplyId'] ?? '-'), h(($r['soId'] ?? '') ?: '-'), h($msCustomerNames[$r['materialSupplyId'] ?? ''] ?? '-'),
            h($r['item'] ?? '-'), h(purchasing_num($r['qty'] ?? 0)) . ' ' . h($r['unit'] ?? 'Kg'), h(($r['reason'] ?? '') ?: '-'), h(!empty($r['date']) ? fmt_date($r['date']) : '-')];
    }
    print_document('Material Supply Returns List', ['#', 'Return No.', 'MS No.', 'SO No.', 'Customer', 'Item', 'Qty Returned', 'Reason', 'Date'], $rows);
}

layout_start('returns');

// ---- Search + Debit Note + Date filter (Material Returns table) ----
$q = trim((string)get('q', ''));
$dnFilter = (string)get('dn', '');
$dateFrom = (string)get('returnFrom', '');
$dateTo = (string)get('returnTo', '');
$vendorNames = [];
foreach (db_scoped('vendors') as $v) $vendorNames[$v['id']] = $v['name'] ?? '';

$filtered = array_values(array_filter($all, function ($r) use ($q, $dnFilter, $dateFrom, $dateTo, $vendorNames) {
    $hasDn = !empty($r['debitNoteId']);
    if ($dnFilter === 'with' && !$hasDn) return false;
    if ($dnFilter === 'without' && $hasDn) return false;
    $rd = (string)($r['date'] ?? '');
    if ($dateFrom !== '' && ($rd === '' || $rd < $dateFrom)) return false;
    if ($dateTo !== '' && ($rd === '' || $rd > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($r['id'] ?? '') . ' ' . ($r['poId'] ?? '') . ' ' . ($vendorNames[$r['vendorId'] ?? ''] ?? '') . ' ' . ($r['item'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
?>
    <div class="page-head">
      <div><h3>Returns / Debit Note</h3><div class="desc"><?= h($co['name']) ?> &middot; <?= $source === 'po' ? 'raw material returned to vendor due to Dia/Weight variation' : 'customer-supplied material handed back during job-work' ?></div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
        <?php if ($source === 'po'): ?>
        <a class="btn btn-pp" href="<?= h(url('returnform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Return</a>
        <?php else: ?>
        <a class="btn btn-pp" href="<?= h(url('materialsupply')) ?>" style="text-decoration:none"><i class="fa-solid fa-rotate-left me-1"></i>Raise Return</a>
        <?php endif; ?>
      </div>
    </div>
    <?= tabs_html(['po' => 'Purchase Orders - Return', 'ms' => 'Material Supply - Return'], 'source', $source) ?>

<?php if ($source === 'po'): ?>
    <?= filter_bar_html('Search by return no., PO, vendor or item…', [
        ['param' => 'dn', 'label' => 'Debit Note', 'options' => ['' => 'All Returns', 'with' => 'With Debit Note', 'without' => 'Without Debit Note']],
    ], 'q', [], [
        ['param' => 'return', 'label' => 'Return Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-rotate-left"></i> Material Returns</h6>
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Return No.</th><th>PO Ref</th><th>Vendor</th><th>Item</th><th>Qty Returned</th><th>Reason</th><th>Return DC</th><th>Debit Note</th><th style="text-align:right">Amount</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $r):
            $detail = url('returndetail', ['id' => $r['id'], 'detailBackView' => 'returns']);
        ?>
          <tr data-href="<?= h($detail) ?>">
            <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
            <td class="mono"><a href="<?= h($detail) ?>" style="color:inherit;text-decoration:none"><?= h($r['id']) ?></a></td>
            <td class="mono"><?= h($r['poId'] ?? '') ?></td>
            <td><?= h($vendorNames[$r['vendorId'] ?? ''] ?? '-') ?></td>
            <td><?= h($r['item'] ?? '') ?></td>
            <td class="mono"><?= h($r['qty'] ?? 0) ?></td>
            <td style="max-width:200px"><?= h($r['reason'] ?? '') ?></td>
            <td class="mono"><?= h($r['returnDCNo'] ?? '') ?></td>
            <td class="mono"><?= h($r['debitNoteId'] ?? '') ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($r['debitAmount'] ?? 0)) ?></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View', 'icon' => 'fa-eye', 'href' => $detail],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('returnform', ['id' => $r['id']])],
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('returns'), 'fields' => ['action' => 'delete_return_confirmed', 'id' => $r['id']], 'confirm' => 'Delete return ' . $r['id'] . '? This will also remove the associated debit note. This cannot be undone.', 'confirmTitle' => 'Delete Return?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$p['rows']): ?>
          <tr><td colspan="11"><?= empty_state($q !== '' || $dnFilter !== '' ? 'No returns match your search' : 'No returns raised', 'fa-check-circle') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($p) : '' ?>
    </div>
    <?php if ($dnFilter !== 'with'): ?>
    <div style="font-size:12px;color:var(--pp-stone-500);margin:-4px 0 12px 2px">Select <b>Debit Note &rarr; With Debit Note</b> above to view issued Debit Notes.</div>
    <?php endif; ?>
    <?php if ($dnFilter === 'with'): ?>
    <div class="card-pp card-flush" id="debitNotesIssued">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-file-invoice"></i> Debit Notes Issued</h6>
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>DN No.</th><th>Vendor</th><th>Related Return</th><th style="text-align:right">Amount</th><th style="text-align:right">Total Amount</th><th style="text-align:right">Paid Amount</th><th style="text-align:right">Balance Amount</th><th>Date</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($debitNotes as $i => $d):
            $detail = url('debitnotedetail', ['id' => $d['id'], 'detailBackView' => 'returns']);
            $editUrl = url('debitnotedetail', ['id' => $d['id'], 'edit' => 1, 'detailBackView' => 'returns']);
            // Older debit notes (issued before Total/Paid/Balance Amount were tracked) fall back to
            // their own Amount as the total with nothing yet paid, so the columns never show blank.
            $dnHasAmounts = isset($d['totalAmount']);
            $dnTotal = $dnHasAmounts ? (float)($d['totalAmount'] ?? 0) : (float)($d['amount'] ?? 0);
            $dnPaid = $dnHasAmounts ? (float)($d['paidAmount'] ?? 0) : 0.0;
            $dnBalance = $dnHasAmounts ? (float)($d['balanceAmount'] ?? 0) : $dnTotal;
            // Any Balance Amount still outstanding shows as PENDING (red), regardless of the stored
            // status - only once fully paid off does the debit note's own saved status show through.
            $dnDisplayStatus = $dnBalance > 0.0001 ? 'pending' : (($d['status'] ?? '') ?: 'issued');
            $dnBadgeCls = $dnBalance > 0.0001 ? 'badge-red' : 'badge-blue';
        ?>
          <tr data-href="<?= h($detail) ?>">
            <td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td>
            <td class="mono"><a href="<?= h($detail) ?>" style="color:inherit;text-decoration:none"><?= h($d['id']) ?></a></td>
            <td><?= h($vendorNames[$d['vendorId'] ?? ''] ?? '-') ?></td>
            <td class="mono"><?= h($d['returnId'] ?? '') ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($d['amount'] ?? 0)) ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($dnTotal)) ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($dnPaid)) ?></td>
            <td class="mono" style="text-align:right;font-weight:700"><?= h(inr($dnBalance)) ?></td>
            <td><?= !empty($d['date']) ? h(fmt_date($d['date'])) : '-' ?></td>
            <td><span class="badge-pp <?= h($dnBadgeCls) ?>"><?= h(strtoupper($dnDisplayStatus)) ?></span></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View', 'icon' => 'fa-eye', 'href' => $detail],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => $editUrl],
                  $dnBalance > 0.0001 ? ['label' => 'Pending Payment', 'icon' => 'fa-money-bill-wave', 'href' => '#', 'class' => 'dn-pay', 'data' => [
                      'id' => $d['id'], 'total' => inr($dnTotal), 'paid' => inr($dnPaid), 'balance' => inr($dnBalance), 'balanceraw' => $dnBalance,
                  ]] : null,
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('returns'), 'fields' => ['action' => 'delete_dn_confirmed', 'id' => $d['id']], 'confirm' => 'Delete debit note ' . $d['id'] . '? This cannot be undone.', 'confirmTitle' => 'Delete Debit Note?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$debitNotes): ?>
          <tr><td colspan="11"><?= empty_state('No debit notes issued') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
    <!-- Pending Payment Modal -->
    <div id="dnPayModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:420px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:#fff;">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-money-bill-wave" style="color:var(--pp-green)"></i> Record Payment
          </h5>
          <button type="button" class="icon-btn" id="closeDnPayModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <div style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:13px;line-height:2;">
          <div><b>DN No:</b> <span id="dnPayModalId" class="mono" style="font-weight:700"></span></div>
          <div><b>Total Amount:</b> <span id="dnPayModalTotal" class="mono"></span></div>
          <div><b>Paid Amount:</b> <span id="dnPayModalPaid" class="mono"></span></div>
          <div><b>Balance Amount:</b> <span id="dnPayModalBalance" class="mono" style="font-weight:700"></span></div>
        </div>
        <form method="post" action="<?= h(url('returns')) ?>" id="dnPayForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="record_dn_payment">
          <input type="hidden" name="id" id="dnPayModalInputId" value="">
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">AMOUNT PAID NOW (₹) *</label>
            <input type="number" step="any" min="0.01" class="form-control" name="payAmount" id="dnPayAmountInput" required>
            <div id="dnPayAmountErr" style="display:none;font-size:12px;color:var(--pp-red,#dc2626);margin-top:4px;font-weight:600;"></div>
          </div>
          <div class="d-flex justify-content-end gap-2 mt-2">
            <button type="button" class="btn-soft" id="cancelDnPayModalBtn">Cancel</button>
            <button type="submit" class="btn btn-pp"><i class="fa-solid fa-check me-1"></i>Record Payment</button>
          </div>
        </form>
      </div>
    </div>
    <script>
    (function () {
      var modal = document.getElementById('dnPayModal');
      var idInput = document.getElementById('dnPayModalInputId');
      var amountInput = document.getElementById('dnPayAmountInput');
      var amountErr = document.getElementById('dnPayAmountErr');
      var closeBtn = document.getElementById('closeDnPayModalBtn');
      var cancelBtn = document.getElementById('cancelDnPayModalBtn');
      var form = document.getElementById('dnPayForm');

      function openModal(data) {
        document.getElementById('dnPayModalId').textContent = data.id || '';
        document.getElementById('dnPayModalTotal').textContent = data.total || '';
        document.getElementById('dnPayModalPaid').textContent = data.paid || '';
        document.getElementById('dnPayModalBalance').textContent = data.balance || '';
        idInput.value = data.id || '';
        var maxAmt = parseFloat(data.balanceraw || '0') || 0;
        amountInput.max = maxAmt;
        amountInput.dataset.maxAmt = maxAmt;
        amountInput.value = maxAmt;
        amountErr.style.display = 'none';
        amountInput.classList.remove('is-invalid');
        modal.style.display = 'flex';
      }
      function closeModal() { modal.style.display = 'none'; }
      if (closeBtn) closeBtn.addEventListener('click', closeModal);
      if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
      modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

      function amountExceedsBalance() {
        var max = parseFloat(amountInput.dataset.maxAmt || '0') || 0;
        var val = parseFloat(amountInput.value) || 0;
        if (val <= 0 || val > max + 0.0001) {
          amountErr.textContent = 'Amount Paid Now must be greater than 0 and cannot exceed the Balance Amount (' + max + ').';
          amountErr.style.display = 'block';
          amountInput.classList.add('is-invalid');
          return true;
        }
        amountErr.style.display = 'none';
        amountInput.classList.remove('is-invalid');
        return false;
      }
      amountInput.addEventListener('input', amountExceedsBalance);
      form.addEventListener('submit', function (e) { if (amountExceedsBalance()) e.preventDefault(); });

      document.addEventListener('click', function (e) {
        var btn = e.target.closest('.dn-pay');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        openModal(btn.dataset);
      });
    })();
    </script>
    <?php endif; ?>
<?php else:
    // Material Supply returns: a plain log (qty/reason/date) - no debit note or amount, since nothing
    // is owed to a customer the way it is to a vendor (see ms_grn_deduct() in purchasing.php).
    $msQ = trim((string)get('q', ''));
    $msDateFrom = (string)get('returnFrom', '');
    $msDateTo = (string)get('returnTo', '');
    $msFiltered = array_values(array_filter($msReturnsAll, function ($r) use ($msQ, $msDateFrom, $msDateTo, $msCustomerNames) {
        $rd = (string)($r['date'] ?? '');
        if ($msDateFrom !== '' && ($rd === '' || $rd < $msDateFrom)) return false;
        if ($msDateTo !== '' && ($rd === '' || $rd > $msDateTo)) return false;
        if ($msQ === '') return true;
        $needle = mb_strtolower($msQ);
        $hay = mb_strtolower(($r['id'] ?? '') . ' ' . ($r['materialSupplyId'] ?? '') . ' ' . ($r['soId'] ?? '') . ' ' . ($msCustomerNames[$r['materialSupplyId'] ?? ''] ?? '') . ' ' . ($r['item'] ?? ''));
        return str_contains($hay, $needle);
    }));
    usort($msFiltered, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
    $pMs = paginate($msFiltered, 10);
    ?>
    <?= filter_bar_html('Search by return no., MS No., SO No., customer or item…', [], 'q', [], [
        ['param' => 'return', 'label' => 'Return Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-rotate-left"></i> Material Returns</h6>
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Return No.</th><th>MS No.</th><th>SO No.</th><th>Customer</th><th>Item</th><th>Qty Returned</th><th>Reason</th><th>Date</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($pMs['rows'] as $i => $r):
            $msUrl = url('materialsupplydetail', ['id' => $r['materialSupplyId'] ?? '']);
        ?>
          <tr data-href="<?= h($msUrl) ?>">
            <td class="mono" style="color:var(--pp-stone-400)"><?= $pMs['start'] + $i + 1 ?></td>
            <td class="mono"><?= h($r['id'] ?? '') ?></td>
            <td class="mono"><?php if (!empty($r['materialSupplyId'])): ?><a href="<?= h($msUrl) ?>" style="color:inherit;text-decoration:none"><?= h($r['materialSupplyId']) ?></a><?php else: ?>-<?php endif; ?></td>
            <td class="mono"><?= h($r['soId'] ?? '') ?: '-' ?></td>
            <td><?= h($msCustomerNames[$r['materialSupplyId'] ?? ''] ?? '-') ?></td>
            <td><?= h($r['item'] ?? '') ?></td>
            <td class="mono"><?= h(purchasing_num($r['qty'] ?? 0)) ?> <?= h($r['unit'] ?? 'Kg') ?></td>
            <td style="max-width:200px"><?= h($r['reason'] ?? '') ?: '-' ?></td>
            <td><?= h(!empty($r['date']) ? fmt_date($r['date']) : '-') ?></td>
            <td style="text-align:right"><a class="icon-btn" title="View Material Supply" href="<?= h($msUrl) ?>"><i class="fa-solid fa-eye"></i></a></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pMs['rows']): ?>
          <tr><td colspan="10"><?= empty_state($msQ !== '' ? 'No returns match your search' : 'No Material Supply returns raised yet &mdash; use "Raise Return" on a Material Supply entry', 'fa-check-circle') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $msFiltered ? pager_html($pMs) : '' ?>
    </div>
<?php endif; ?>
<?php layout_end();
