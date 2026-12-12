<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();

if (is_post()) {
    csrf_verify();
    $action = post('action');
    if ($action === 'receive_goods') {
        $po = purchasing_require('purchaseOrders', post('id'), 'purchaseorders', 'Purchase order');
        // recvQty[<materialId>] inputs - one per line item - are parsed by PHP into $_POST['recvQty'].
        $quantities = is_array($_POST['recvQty'] ?? null) ? array_map('floatval', $_POST['recvQty']) : [];
        $date = trim((string)post('date'));
        $inv = trim((string)post('invoiceNo'));
        $remarks = trim((string)post('remarks'));
        $by = trim((string)post('receivedBy'));
        try {
            $res = purchasing_po_receive_goods($po['id'], $quantities, $date, $inv, $remarks, $by);
            $poUnitMsg = purchasing_po_unit($po) ?: 'Kg';
            flash_success('Goods received successfully! Received Quantity: ' . purchasing_num($res['receivedQty']) . ' ' . $poUnitMsg . ' | Remaining Quantity: ' . purchasing_num($res['pendingQty']) . ' ' . $poUnitMsg . '.');
            // Land on GRN - Goods Receipts (not back on this list) so the freshly logged receipt is
            // immediately visible, same record the Receive Goods modal above just created.
            redirect(url('grn', ['tab' => 'grn', 'source' => 'po']));
        } catch (Throwable $ex) {
            flash_error($ex->getMessage());
        }
        redirect(url('purchaseorders'));
    }
    if ($action === 'receive') {
        $po = purchasing_require('purchaseOrders', post('id'), 'purchaseorders', 'Purchase order');
        try {
            $res = purchasing_po_apply_received($po);
            if ($res) {
                flash_success('Stored to Inventory: ' . purchasing_num($res['receivedQty']) . ' ' . (purchasing_po_unit($po) ?: 'Kg') . ' added to stock.');
            } else {
                flash_error('Nothing to store for ' . $po['id'] . ' yet - log a received quantity with Receive Goods first.');
            }
        } catch (Throwable $ex) {
            flash_error($ex->getMessage());
        }
        redirect(url('purchaseorders'));
    }
    if ($action === 'store_selected') {
        $po = purchasing_require('purchaseOrders', post('id'), 'purchaseorders', 'Purchase order');
        $materialIds = is_array($_POST['materialIds'] ?? null) ? array_values(array_filter(array_map('strval', $_POST['materialIds']))) : [];
        try {
            if (!$materialIds) throw new InvalidArgumentException('Select at least one item to store.');
            $res = purchasing_po_apply_received_for_materials($po, $materialIds);
            if ($res) {
                $selUnits = [];
                foreach ($materialIds as $selMid) { $selM = purchasing_company_material($selMid); $selUnits[(string)($selM['unit'] ?? 'Kg')] = true; }
                $selUnit = count($selUnits) === 1 ? array_key_first($selUnits) : 'Kg';
                flash_success('Stored to Inventory: ' . purchasing_num($res['receivedQty']) . ' ' . $selUnit . ' added to stock.');
            } else {
                flash_error('Nothing to store for the selected item(s) - they may already be stocked.');
            }
        } catch (Throwable $ex) {
            flash_error($ex->getMessage());
        }
        redirect(url('purchaseorders'));
    }
    if ($action === 'close_debit_notes') {
        $po = purchasing_require('purchaseOrders', post('id'), 'purchaseorders', 'Purchase order');
        $debitQty = post_num('debitQty');
        $debitRemarks = trim((string)post('debitRemarks'));
        $remainingQty = purchasing_po_pending_qty($po);
        $debitUnit = purchasing_po_unit($po) ?: 'Kg';
        if ($debitQty > $remainingQty + 0.0001) {
            flash_error('Qty to be Debited (' . purchasing_num($debitQty) . ' ' . $debitUnit . ') cannot exceed the Remaining Qty (' . purchasing_num($remainingQty) . ' ' . $debitUnit . ') for ' . $po['id'] . '.');
            redirect(url('purchaseorders'));
        }
        // Sum this PO's own returns for the debit amount, same live figure shown in the confirmation
        // popup - never a cached/stale total.
        $debitAmountTotal = 0.0;
        foreach (db_where('returns', 'poId', $po['id']) as $pr) $debitAmountTotal += (float)($pr['debitAmount'] ?? 0);
        // Total Amount / Paid Amount: editable in the popup (pre-filled from the PO's grand total and
        // the sum of every debit note already issued against it), so the typed-in values are what's
        // authoritative here - never recomputed over top of what the user entered. Balance Amount is
        // always derived, never trusted from the posted value.
        $totalAmount = post_num('totalAmount');
        $paidAmount = post_num('paidAmount');
        if ($paidAmount > $totalAmount + 0.0001) {
            flash_error('Paid Amount (' . inr($paidAmount) . ') cannot exceed the Total Amount (' . inr($totalAmount) . ') for ' . $po['id'] . '.');
            redirect(url('purchaseorders'));
        }
        $balanceAmount = $totalAmount - $paidAmount;
        $dnId = null;
        db_tx(function () use ($po, $co, $debitQty, $debitUnit, $debitRemarks, $debitAmountTotal, $totalAmount, $paidAmount, $balanceAmount, &$dnId) {
            do { $dnId = 'DN-' . $co['code'] . '-' . purchasing_pad(counter_next('dn')); } while (db_find('debitNotes', $dnId));
            $reason = 'PO ' . $po['id'] . ' closed - Qty debited: ' . purchasing_num($debitQty) . ' ' . $debitUnit;
            if ($debitRemarks !== '') $reason .= ' - ' . $debitRemarks;
            db_save('debitNotes', [
                'id' => $dnId, 'companyId' => $co['id'], 'vendorId' => $po['vendorId'] ?? '', 'poId' => $po['id'],
                'amount' => $debitAmountTotal, 'qty' => $debitQty, 'date' => today(), 'reason' => $reason, 'status' => 'issued',
                'totalAmount' => $totalAmount, 'paidAmount' => $paidAmount, 'balanceAmount' => $balanceAmount,
            ]);
            purchasing_sync_debitnote_ledger($dnId, 'Debit Note ' . $dnId . ' - PO ' . $po['id'] . ' closed', $debitAmountTotal);
            $po['status'] = 'closed';
            db_save('purchaseOrders', $po);
        });
        flash_success('Debit note ' . $dnId . ' created and purchase order ' . $po['id'] . ' closed.');
        redirect(url('debitnotedetail', ['id' => $dnId]));
    }
    // Delete is handled client-side via DELETE api/purchaseorders.php (also syncs vendor outstanding
    // and removes the advance ledger entry, which this page's own handler used to skip).
}

$all = db_scoped('purchaseOrders');

// Maps a Sale Order id (a PO's referenceNo, when it's linked to one via the "SO No. / Customer"
// picker) to "SO No. — Customer", for display everywhere this PO list shows "SO No.". A referenceNo
// that isn't an actual Sale Order id (legacy free text, or blank) just falls back to itself/'-'.
$soCustomerNames = [];
$customerNamesById = [];
foreach (db_scoped('customers') as $c) $customerNamesById[$c['id']] = $c['name'] ?? '';
foreach (db_scoped('saleOrders') as $s) {
    $soCustomerNames[$s['id']] = $s['id'] . ' — ' . ($customerNamesById[$s['customerId'] ?? ''] ?? '');
}
$soNoDisplay = function (string $refNo) use ($soCustomerNames): string {
    if ($refNo === '') return '';
    return $soCustomerNames[$refNo] ?? $refNo;
};

if (get('export') === 'csv') {
    $exportMaterialUnits = [];
    foreach (db_scoped('rawMaterials') as $mForExport) $exportMaterialUnits[(string)$mForExport['id']] = $mForExport['unit'] ?? 'Kg';
    // One row per line item (matching the order form's Line Items table). Order-level fields
    // (PO No., Vendor, dates, totals, etc.) are shown only on that order's first line row and
    // left blank on the rest, so they're not repeated for every material of a multi-item PO.
    $rows = [];
    foreach ($all as $p) {
        $vn = purchasing_vendor_name($p['vendorId'] ?? '');
        $tax = purchasing_po_tax_totals($p);
        $orderFields = [$p['id'], $soNoDisplay((string)($p['referenceNo'] ?? '')), $vn === '-' ? '' : $vn];
        $trailFields = [
            $tax['subtotal'] ?? 0,
            $tax['grandTotal'] ?? 0,
            fmt_date($p['orderDate'] ?? ''),
            !empty($p['expectedDate']) ? fmt_date($p['expectedDate']) : '',
            $p['status'] ?? '',
            $p['paymentTerms'] ?? '',
            $p['referenceNo'] ?? '',
            $p['otherReferences'] ?? '',
            $p['dispatchedThrough'] ?? '',
            $p['destination'] ?? '',
            $p['termsConditions'] ?? ''
        ];
        $blankOrderFields = array_fill(0, count($orderFields), '');
        $blankTrailFields = array_fill(0, count($trailFields), '');
        $first = true;
        foreach (purchasing_po_lines($p) as $l) {
            $materialId = (string)($l['materialId'] ?? '');
            $qty = (float)($l['qty'] ?? 0);
            $rate = (float)($l['rate'] ?? 0);
            $gstPct = (float)($l['gstPct'] ?? 0);
            $recvQty = purchasing_po_line_received_qty($p, $materialId);
            $pendQty = max(0.0, round($qty - $recvQty, 3));
            $taxable = round($qty * $rate, 2);
            $rows[] = array_merge($first ? $orderFields : $blankOrderFields, [
                $l['item'] ?? '',
                $exportMaterialUnits[$materialId] ?? 'Kg',
                $qty,
                $recvQty,
                $pendQty,
                $rate,
                $gstPct,
                $taxable
            ], $first ? $trailFields : $blankTrailFields);
            $first = false;
        }
    }
    csv_download($co['code'] . '_PurchaseOrders.csv', [
        'PO No.', 'SO No. / Customer', 'Vendor', 'Item / Material', 'Unit', 'Ordered Qty', 'Received Qty', 'Pending Qty',
        'Rate (₹)', 'GST %', 'Line Taxable Amount (₹)', 'Order Subtotal (₹)', 'Order Total Amount (₹)',
        'Order Date', 'Expected Date', 'Status', 'Payment Terms', 'Reference No.',
        'Other References', 'Dispatched Through', 'Destination', 'Terms & Conditions'
    ], $rows);
}
if (get('export') === 'print') {
    $exportMaterialUnits = [];
    foreach (db_scoped('rawMaterials') as $mForExport) $exportMaterialUnits[(string)$mForExport['id']] = $mForExport['unit'] ?? 'Kg';
    // One row per line item (matching the on-screen table's "+N more" line items), instead of
    // collapsing every material into one comma-joined "Item" cell with a single blended Qty - the
    // PO-level fields (#, dates, PO No., SO No., Vendor, Status) are shown only on that PO's first
    // line row and left blank on the rest.
    $rows = [];
    foreach ($all as $i => $p) {
        $soDisplay = $soNoDisplay((string)($p['referenceNo'] ?? ''));
        $leadFields = [$i + 1, h(!empty($p['orderDate']) ? fmt_date($p['orderDate']) : '-'), h(!empty($p['expectedDate']) ? fmt_date($p['expectedDate']) : '-'),
            h($p['id']), h($soDisplay !== '' ? $soDisplay : '-'), h(purchasing_vendor_name($p['vendorId'] ?? ''))];
        $trailFields = [h(upper($p['status'] ?? '-'))];
        $blankLeadFields = array_fill(0, count($leadFields), '');
        $blankTrailFields = array_fill(0, count($trailFields), '');
        $lines = purchasing_po_lines($p);
        $first = true;
        foreach ($lines as $l) {
            $materialId = (string)($l['materialId'] ?? '');
            $ordered = purchasing_num((float)($l['qty'] ?? 0));
            $recvQ = purchasing_num(purchasing_po_line_received_qty($p, $materialId));
            $puUnit = $exportMaterialUnits[$materialId] ?? 'Kg';
            $rows[] = array_merge($first ? $leadFields : $blankLeadFields, [
                h($l['item'] ?? '-'), h($ordered . ' / ' . $recvQ . ' ' . $puUnit)
            ], $first ? $trailFields : $blankTrailFields);
            $first = false;
        }
        if (!$lines) {
            $rows[] = array_merge($leadFields, ['-', '-'], $trailFields);
        }
    }
    print_document('Purchase Order List', ['#', 'Order Date', 'Expected Date', 'PO No.', 'SO No. / Customer', 'Vendor', 'Item', 'Qty (Ordered / Received)', 'Status'], $rows);
}

layout_start('purchaseorders');

$todayIso = today();
$vendorNames = [];
foreach (db_scoped('vendors') as $v) $vendorNames[$v['id']] = $v['name'] ?? '';
asort($vendorNames, SORT_NATURAL | SORT_FLAG_CASE);
?>
    <div class="page-head">
      <div><h3>Purchase Orders</h3><div class="desc"><?= h($co['name']) ?> &middot; raw material purchase from vendors</div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
        <a class="btn btn-pp" href="<?= h(url('purchaseorderform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Purchase Order</a>
      </div>
    </div>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="poSearch" class="list-search-box" placeholder="Search by PO No., vendor or item…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:160px"><label>Status</label>
        <select class="form-select form-select-sm" id="poStatusFilter">
          <option value="">All Status</option>
          <option value="partial">Partial</option>
          <option value="received">Received</option>
          <option value="completed">Completed</option>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:180px"><label>Vendor</label>
        <select class="form-select form-select-sm" id="poVendorFilter">
          <option value="">All Vendors</option>
          <?php foreach ($vendorNames as $vid => $vname): ?><option value="<?= h($vid) ?>"><?= h($vname) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="list-filter-field" style="min-width:140px"><label>Order Date From</label><input type="date" class="form-control form-control-sm" id="poDateFrom"></div>
      <div class="list-filter-field" style="min-width:140px"><label>Order Date To</label><input type="date" class="form-control form-control-sm" id="poDateTo"></div>
    </div></div>

    <div class="card-pp card-flush">
      <div class="table-responsive" id="poTableWrap">
      <table class="pp-table" style="min-width:1400px">
        <thead><tr><th style="width:4%">S.No</th><th>Order Date</th><th>Expected Date</th><th>PO No.</th><th>SO No. / Customer</th><th>Vendor</th><th>Item</th><th>Qty (Ordered / Received)</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="poTbody"><tr><td colspan="10"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading&hellip;</div></td></tr></tbody>
      </table>
      </div>
      <div id="poPager"></div>
    </div>
    <!-- Receive Goods Modal -->
    <div id="receivePoModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:500px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:var(--pp-card);">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-truck-ramp-box" style="color:var(--pp-blue)"></i> Receive Goods / Inward Stock
          </h5>
          <button type="button" class="icon-btn" id="closeReceiveModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <div id="modalPoSummary" style="background:#1A1A1A;border:1px solid #303030;border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;line-height:1.6;color:#fff;">
          <div><b>PO No:</b> <span id="modalPoId" class="mono" style="font-weight:700;color:#fff"></span></div>
          <div><b>Vendor:</b> <span id="modalPoVendor" style="color:#fff"></span></div>
        </div>
        <form method="post" action="<?= h(url('purchaseorders')) ?>" id="receivePoForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="receive_goods">
          <input type="hidden" name="id" id="modalInputPoId" value="">
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">QUANTITY RECEIVED — per item *</label>
            <div id="modalLinesBody"></div>
            <div style="font-size:11px;color:var(--pp-stone-500);margin-top:3px;">Each item's received quantity is recorded separately against its own material. Stock in Inventory is updated when you later click Store Inventory.</div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIPT DATE *</label>
              <input type="date" class="form-control" name="date" id="modalInputDate" value="<?= h(today()) ?>" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">INVOICE / DC NO.</label>
              <input type="text" class="form-control" name="invoiceNo" placeholder="e.g. INV-2026/01">
            </div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIVED BY</label>
              <input type="text" class="form-control" name="receivedBy" value="Stores" placeholder="Person / Department">
            </div>
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">REMARKS / INSPECTION</label>
              <input type="text" class="form-control" name="remarks" placeholder="Condition / Gate Entry">
            </div>
          </div>
          <div class="d-flex justify-content-end gap-2 mt-4">
            <button type="button" class="btn-soft" id="cancelReceiveModalBtn">Cancel</button>
            <button type="submit" class="btn btn-pp"><i class="fa-solid fa-check me-1"></i>Receive &amp; Update Stock</button>
          </div>
        </form>
      </div>
    </div>
    <!-- Store Inventory Modal -->
    <div id="storePoModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:460px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:var(--pp-card);">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-circle-check" style="color:var(--pp-green)"></i> Store to Inventory?
          </h5>
          <button type="button" class="icon-btn" id="closeStoreModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <form method="post" action="<?= h(url('purchaseorders')) ?>" id="storePoForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="store_selected">
          <input type="hidden" name="id" id="storeModalInputPoId" value="">
          <div class="mb-3">
            <div id="storeModalLinesBody"></div>
            <div style="font-size:11px;color:var(--pp-stone-500);margin-top:6px;">Only the checked items are pushed into Inventory / Stock - uncheck anything you want to leave pending.</div>
          </div>
          <div class="d-flex justify-content-end gap-2 mt-4">
            <button type="button" class="btn-soft" id="cancelStoreModalBtn">Cancel</button>
            <button type="submit" class="btn btn-pp"><i class="fa-solid fa-check me-1"></i>Store</button>
          </div>
        </form>
      </div>
    </div>
    <!-- Debit Confirmation Modal -->
    <div id="debitConfirmModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:620px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:var(--pp-card);">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-file-invoice" style="color:var(--pp-blue)"></i> Confirm Debit Note Closure
          </h5>
          <button type="button" class="icon-btn" id="closeDebitModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <div id="debitModalSummary" style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:13px;line-height:2;">
          <div><b>PO No:</b> <span id="debitModalPoId" class="mono" style="font-weight:700"></span></div>
          <div><b>Vendor:</b> <span id="debitModalVendor"></span></div>
          <div><b>Remaining Qty:</b> <span id="debitModalPending" class="mono"></span> <span id="debitModalPendingUnit">Kg</span></div>
          <div><b>Qty Amount (Debit):</b> <span id="debitModalAmount" class="mono"></span></div>
          <div><b>Existing Debit Note(s):</b> <span id="debitModalDnIds" class="mono"></span></div>
        </div>
        <div id="debitModalNote" style="font-size:11.5px;color:var(--pp-stone-500);margin-bottom:14px;"></div>
        <form method="post" action="<?= h(url('purchaseorders')) ?>" id="debitConfirmForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="close_debit_notes">
          <input type="hidden" name="id" id="debitModalInputPoId" value="">
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">QTY TO BE DEBITED (<span id="debitModalQtyUnit">Kg</span>) *</label>
            <input type="number" step="any" min="0" class="form-control" name="debitQty" id="debitModalQtyInput" required>
            <div style="font-size:11px;color:var(--pp-stone-500);margin-top:3px;">Pre-filled with the Remaining Qty - adjust if the vendor is being debited (and the deal closed) for a different quantity, e.g. material not received or damaged again and again.</div>
            <div id="debitModalQtyError" style="display:none;font-size:12px;color:var(--pp-red,#dc2626);margin-top:4px;font-weight:600;"></div>
          </div>
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">TOTAL AMOUNT (₹) *</label>
            <input type="number" step="any" min="0" class="form-control" name="totalAmount" id="debitModalTotalInput" required>
          </div>
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">PAID AMOUNT (₹) *</label>
            <input type="number" step="any" min="0" class="form-control" name="paidAmount" id="debitModalPaidInput" required>
            <div id="debitModalPaidError" style="display:none;font-size:12px;color:var(--pp-red,#dc2626);margin-top:4px;font-weight:600;"></div>
          </div>
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">BALANCE AMOUNT (₹)</label>
            <input type="number" step="any" class="form-control" name="balanceAmount" id="debitModalBalanceInput" readonly style="background:var(--pp-stone-50,#f8f9fa)">
            <div style="font-size:11px;color:var(--pp-stone-500);margin-top:3px;">Auto-filled: Total Amount minus Paid Amount.</div>
          </div>
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">CLOSING REMARKS</label>
            <input type="text" class="form-control" name="debitRemarks" id="debitModalRemarksInput" placeholder="e.g. Vendor not supplying / material damaged repeatedly">
          </div>
          <div class="d-flex justify-content-end gap-2 mt-2">
            <button type="button" class="btn-soft" id="cancelDebitModalBtn">Cancel</button>
            <button type="submit" class="btn btn-pp"><i class="fa-solid fa-check me-1"></i>OK</button>
          </div>
        </form>
      </div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('poTbody');
  var pager = ppClientPaginate(document.getElementById('poPager'), function (pageItems, start) { render(pageItems, start); }, { perPage: 10 });
  var allPOs = [];
  var searchInput = document.getElementById('poSearch');
  var statusFilter = document.getElementById('poStatusFilter');
  var vendorFilter = document.getElementById('poVendorFilter');
  var dateFrom = document.getElementById('poDateFrom');
  var dateTo = document.getElementById('poDateTo');
  var badgeCls = { completed: 'badge-green', received: 'badge-blue', partial: 'badge-amber', sent: 'badge-blue', closed: 'badge-stone' };
  var todayIso = new Date().toISOString().slice(0, 10);

  function pnum(n) { n = Math.round((Number(n) || 0) * 1000) / 1000; return String(n); }
  function inr(n) { return '₹' + Math.round(Number(n) || 0).toLocaleString('en-IN'); }
  function fmtDate(d) {
    if (!d) return '';
    var t = new Date(d);
    if (isNaN(t.getTime())) return '';
    var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return t.getUTCDate() + ' ' + months[t.getUTCMonth()] + ' ' + t.getUTCFullYear();
  }

  function buildRow(p, idx, start) {
    var detail = BASE + '/pages/purchaseorderdetail.php?id=' + encodeURIComponent(p.id) + '&detailBackView=purchaseorders';
    var editUrl = BASE + '/pages/purchaseorderform.php?id=' + encodeURIComponent(p.id);
    var receiptUrl = BASE + '/pages/purchaseorderdetail.php?id=' + encodeURIComponent(p.id) + '&export=receipt';
    var vendorName = p.vendorName || '-';
    var received = Number(p.receivedQty) || 0, pending = Number(p.pendingQty) || 0;
    var st = p.liveStatus || 'sent';
    var overdue = !!p.expectedDate && st !== 'received' && st !== 'completed' && p.expectedDate < todayIso;
    var lineData = p.lineData || [];
    var rowCount = Math.max(1, lineData.length);
    var visibleRowCount = Math.min(rowCount, 2);
    var extraLines = lineData.slice(2).map(function (ld) { return { item: ld.item || '-', ordered: pnum(ld.ordered), received: pnum(ld.received), unit: ld.unit || 'Kg' }; });
    var soDisplay = p.soNoDisplay || '';
    var html = '';
    for (var li = 0; li < visibleRowCount; li++) {
      var ld = lineData[li] || null;
      var cls = (overdue ? 'overdue-row ' : '') + (li === 0 ? 'po-group-start' : 'po-group-cont');
      html += '<tr data-href="' + escapeHtml(detail) + '" data-po-group="' + escapeHtml(p.id) + '" class="' + cls + '">';
      if (li === 0) {
        html += '<td class="mono" style="color:var(--pp-stone-400)" rowspan="' + visibleRowCount + '">' + (start + idx + 1) + '</td>';
        html += '<td rowspan="' + visibleRowCount + '">' + (p.orderDate ? escapeHtml(fmtDate(p.orderDate)) : '') + '</td>';
        html += '<td rowspan="' + visibleRowCount + '"><div class="date-stack"><span>' + (p.expectedDate ? escapeHtml(fmtDate(p.expectedDate)) : '-') + '</span>' + (overdue ? '<span class="badge-pp badge-overdue">OVERDUE</span>' : '') + '</div></td>';
        html += '<td class="mono" rowspan="' + visibleRowCount + '"><a href="' + escapeHtml(detail) + '" style="color:inherit;text-decoration:none">' + escapeHtml(p.id) + '</a></td>';
        html += '<td class="mono" rowspan="' + visibleRowCount + '">' + escapeHtml(soDisplay !== '' ? soDisplay : '-') + '</td>';
        html += '<td rowspan="' + visibleRowCount + '"><span style="font-weight:600">' + escapeHtml(vendorName) + '</span>' + (p.isOutsource ? ' <span class="badge-pp badge-purple ms-1">OUTSOURCE</span>' : '') + '</td>';
      }
      var itemLabel = ld ? (ld.item || '-') : '-';
      var moreBtn = '';
      if (li === visibleRowCount - 1 && extraLines.length) {
        moreBtn = ' <button type="button" class="badge-pp badge-stone po-more-toggle" data-po-group="' + escapeHtml(p.id) + '" data-lines=\'' + escapeHtml(JSON.stringify(extraLines)) + '\'>+' + extraLines.length + ' more</button>';
      }
      html += '<td>' + escapeHtml(itemLabel) + moreBtn + '</td>';
      if (ld) {
        var recvColor = (Number(ld.received) || 0) > 0 ? 'var(--pp-green-dark,#15803d)' : 'inherit';
        html += '<td class="mono"><span class="qty-ordered-recv"><span class="qor-ordered">' + escapeHtml(pnum(ld.ordered)) + ' ' + escapeHtml(ld.unit || 'Kg') + '</span><span class="qor-sep">/</span><span class="qor-recv" style="color:' + recvColor + ';font-weight:600">Recv: ' + escapeHtml(pnum(ld.received)) + ' ' + escapeHtml(ld.unit || 'Kg') + '</span></span></td>';
      } else {
        html += '<td class="mono">-</td>';
      }
      if (li === 0) {
        html += '<td rowspan="' + visibleRowCount + '"><span class="badge-pp ' + (badgeCls[st] || 'badge-stone') + '">' + escapeHtml(st.toUpperCase()) + '</span></td>';
        var items = '';
        items += '<li><a class="dropdown-item" href="' + escapeHtml(detail) + '"><i class="fa-solid fa-eye"></i>View</a></li>';
        items += '<li><a class="dropdown-item" href="' + escapeHtml(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>';
        items += '<li><a class="dropdown-item" href="' + escapeHtml(receiptUrl) + '" target="_blank"><i class="fa-solid fa-receipt"></i>Receipt</a></li>';
        if (st !== 'received' && st !== 'completed' && st !== 'closed') {
          items += '<li><button type="button" class="dropdown-item po-inward" data-id="' + escapeHtml(p.id) + '" data-vendor="' + escapeHtml(vendorName) + '" data-lines=\'' + escapeHtml(JSON.stringify(lineData)) + '\'><i class="fa-solid fa-truck-ramp-box"></i>Receive Goods</button></li>';
        }
        if (st !== 'closed' && received >= 1 && pending > 0.0001) {
          var debitAmount = Number(p.debitAmount) || 0, totalraw = Number(p.grandTotal) || 0, paidraw = Number(p.debitPaidAmount) || 0;
          var dnids = (p.debitNoteIds || []).join(', ');
          items += '<li><button type="button" class="dropdown-item po-debit" data-id="' + escapeHtml(p.id) + '" data-vendor="' + escapeHtml(vendorName) + '" data-pending="' + escapeHtml(pnum(pending)) + '" data-pendingraw="' + pending + '" data-unit="' + escapeHtml(p.unit || 'Kg') + '" data-amount="' + escapeHtml(inr(debitAmount)) + '" data-totalraw="' + totalraw + '" data-paidraw="' + paidraw + '" data-dncount="' + (p.debitNoteIds || []).length + '" data-dnids="' + escapeHtml(dnids || '-') + '"><i class="fa-solid fa-file-invoice"></i>Debit</button></li>';
        }
        items += '<li><button type="button" class="dropdown-item text-danger po-delete" data-id="' + escapeHtml(p.id) + '"><i class="fa-solid fa-trash"></i>Delete</button></li>';
        html += '<td style="white-space:nowrap;text-align:right" rowspan="' + visibleRowCount + '"><details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary><ul class="dropdown-menu dropdown-menu-end">' + items + '</ul></details></td>';
      }
      html += '</tr>';
    }
    return html;
  }

  function render(list, start) {
    if (!list.length) {
      var msg = allPOs.length ? 'No purchase orders match your search' : 'No purchase orders yet';
      tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state">' + msg + '</div></td></tr>';
      return;
    }
    tbody.innerHTML = list.map(function (p, idx) { return buildRow(p, idx, start); }).join('');
  }

  function applyFilters() {
    var q = (searchInput.value || '').trim().toLowerCase();
    var status = statusFilter.value;
    var vendor = vendorFilter.value;
    var from = dateFrom.value;
    var to = dateTo.value;
    var filtered = allPOs.filter(function (p) {
      if (status && (p.liveStatus || '') !== status) return false;
      if (vendor && (p.vendorId || '') !== vendor) return false;
      var od = p.orderDate || '';
      if (from && (!od || od < from)) return false;
      if (to && (!od || od > to)) return false;
      if (q) {
        var hay = ((p.id || '') + ' ' + (p.vendorName || '') + ' ' + (p.item || '')).toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    pager.setData(filtered);
  }

  function load() {
    fetch(BASE + '/api/purchaseorders.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allPOs = data.purchaseOrders || []; applyFilters(); })
      .catch(function () { tbody.innerHTML = '<tr><td colspan="10"><div class="empty-state">Could not load purchase orders.</div></td></tr>'; });
  }

  [searchInput, statusFilter, vendorFilter, dateFrom, dateTo].forEach(function (el) {
    el.addEventListener('input', applyFilters);
    el.addEventListener('change', applyFilters);
  });

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.po-delete');
    if (!btn) return;
    var id = btn.dataset.id;
    var msg = 'Are you sure you want to delete this purchase order (' + id + ')? This cannot be undone.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Purchase Order?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/purchaseorders.php?id=' + encodeURIComponent(id), {
        method: 'DELETE', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) { if (res.ok) load(); else alert(res.data.error || 'Could not delete purchase order.'); })
        .catch(function () { alert('Could not delete purchase order.'); });
    });
  });

  load();

  var modal = document.getElementById('receivePoModal');
  var modalPoId = document.getElementById('modalPoId');
  var modalPoVendor = document.getElementById('modalPoVendor');
  var modalInputPoId = document.getElementById('modalInputPoId');
  var modalLinesBody = document.getElementById('modalLinesBody');
  var closeBtn = document.getElementById('closeReceiveModalBtn');
  var cancelBtn = document.getElementById('cancelReceiveModalBtn');

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // "+N more" toggle: a rowspan'd cell over a display:none row renders inconsistently across browsers
  // (it broke the whole table's layout for every group after it), so extra line items are only ever
  // inserted into / removed from the DOM here, with the PO-level cells' own rowSpan adjusted to match -
  // never just hidden in place.
  tbody.addEventListener('click', function (e) {
    var toggle = e.target.closest('.po-more-toggle');
    if (!toggle) return;
    var group = toggle.dataset.poGroup;
    var startRow = tbody.querySelector('tr.po-group-start[data-po-group="' + CSS.escape(group) + '"]');
    if (!startRow) return;
    var spanCells = startRow.querySelectorAll('td[rowspan]');
    var existingExtra = tbody.querySelectorAll('tr.po-line-extra[data-po-group="' + CSS.escape(group) + '"]');
    if (!toggle._homeCell) toggle._homeCell = toggle.parentNode;
    if (existingExtra.length) {
      var n = existingExtra.length;
      existingExtra.forEach(function (r) { r.remove(); });
      spanCells.forEach(function (c) { c.rowSpan = c.rowSpan - n; });
      toggle._homeCell.appendChild(toggle);
      toggle.textContent = '+' + n + ' more';
      return;
    }
    var lines = [];
    try { lines = JSON.parse(toggle.dataset.lines || '[]'); } catch (err) { lines = []; }
    if (!lines.length) return;
    var afterRow = toggle.closest('tr');
    var lastItemCell = null;
    lines.forEach(function (l) {
      var tr = document.createElement('tr');
      tr.className = 'po-group-cont po-line-extra';
      tr.dataset.poGroup = group;
      tr.dataset.href = startRow.dataset.href || '';
      var recvColor = (parseFloat(l.received) || 0) > 0 ? 'var(--pp-green-dark,#15803d)' : 'inherit';
      tr.innerHTML = '<td>' + escapeHtml(l.item) + '</td>' +
        '<td class="mono"><span class="qty-ordered-recv"><span class="qor-ordered">' + escapeHtml(l.ordered) + ' ' + escapeHtml(l.unit || 'Kg') + '</span><span class="qor-sep">/</span><span class="qor-recv" style="color:' + recvColor + ';font-weight:600">Recv: ' + escapeHtml(l.received) + ' ' + escapeHtml(l.unit || 'Kg') + '</span></span></td>';
      afterRow.insertAdjacentElement('afterend', tr);
      afterRow = tr;
      lastItemCell = tr.firstElementChild;
    });
    spanCells.forEach(function (c) { c.rowSpan = Number(c.rowSpan) + lines.length; });
    if (lastItemCell) { lastItemCell.appendChild(document.createTextNode(' ')); lastItemCell.appendChild(toggle); }
    toggle.textContent = 'Show less';
  });

  // One row per line item - each with its own Qty Received input, capped at that item's own
  // remaining pending quantity, so items are never blended into one combined field.
  function openModal(id, vendor, lines) {
    modalPoId.textContent = id;
    modalPoVendor.textContent = vendor;
    modalInputPoId.value = id;
    modalLinesBody.innerHTML = lines.filter(function (l) { return l.pending > 0; }).map(function (l, idx) {
      return '<div style="border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:8px 10px;margin-top:' + (idx > 0 ? '8px' : '0') + '">' +
        '<div style="font-size:12px;font-weight:600;margin-bottom:4px">' + escapeHtml(l.item) + ' (' + escapeHtml(l.unit || 'Kg') + ')</div>' +
        '<div style="font-size:11px;color:var(--pp-stone-500);margin-bottom:6px">Received so far: <span class="mono" style="color:var(--pp-green-dark,#15803d);font-weight:700">' + l.received + '</span> ' + escapeHtml(l.unit || 'Kg') + ' &nbsp;|&nbsp; Remaining pending: <span class="mono" style="color:var(--pp-blue);font-weight:700">' + l.pending + '</span> ' + escapeHtml(l.unit || 'Kg') + '</div>' +
        '<input type="number" step="any" min="0" max="' + l.pending + '" class="form-control" name="recvQty[' + escapeHtml(l.materialId) + ']" value="' + l.pending + '" placeholder="0">' +
        '</div>';
    }).join('') || '<div style="font-size:12px;color:var(--pp-stone-500)">Nothing left to receive on this purchase order.</div>';
    modal.style.display = 'flex';
    var firstInput = modalLinesBody.querySelector('input');
    if (firstInput) firstInput.focus();
  }
  function closeModal() { modal.style.display = 'none'; }
  if (closeBtn) closeBtn.addEventListener('click', closeModal);
  if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
  modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

  var receiveForm = document.getElementById('receivePoForm');
  if (receiveForm) {
    receiveForm.addEventListener('submit', function (e) {
      var hasQty = Array.prototype.some.call(modalLinesBody.querySelectorAll('input[name^="recvQty"]'), function (inp) {
        return (parseFloat(inp.value) || 0) > 0;
      });
      if (!hasQty) {
        e.preventDefault();
        alert('Enter a received quantity for at least one item.');
      }
    });
  }

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.po-inward');
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();
    var lines = [];
    try { lines = JSON.parse(btn.dataset.lines || '[]'); } catch (err) { lines = []; }
    openModal(btn.dataset.id, btn.dataset.vendor, lines);
  });

  // "Store Inventory": one checkbox per item still pending storage, checked by default - unchecking
  // an item leaves it pending instead of pushing it into stock with the rest.
  var storeModal = document.getElementById('storePoModal');
  var storeModalInputPoId = document.getElementById('storeModalInputPoId');
  var storeModalLinesBody = document.getElementById('storeModalLinesBody');
  var closeStoreBtn = document.getElementById('closeStoreModalBtn');
  var cancelStoreBtn = document.getElementById('cancelStoreModalBtn');

  function openStoreModal(id, lines) {
    storeModalInputPoId.value = id;
    storeModalLinesBody.innerHTML = lines.map(function (l, idx) {
      return '<label style="display:flex;align-items:center;gap:8px;border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:8px 10px;margin-top:' + (idx > 0 ? '8px' : '0') + ';cursor:pointer">' +
        '<input type="checkbox" name="materialIds[]" value="' + escapeHtml(l.materialId) + '" checked>' +
        '<span style="font-size:12.5px"><span style="font-weight:600">' + escapeHtml(l.item) + '</span>: <span class="mono" style="color:var(--pp-green-dark,#15803d);font-weight:700">' + l.unstocked + '</span> ' + escapeHtml(l.unit || 'Kg') + '</span>' +
        '</label>';
    }).join('') || '<div style="font-size:12px;color:var(--pp-stone-500)">Nothing left to store for this purchase order.</div>';
    storeModal.style.display = 'flex';
  }
  function closeStoreModal() { storeModal.style.display = 'none'; }
  if (closeStoreBtn) closeStoreBtn.addEventListener('click', closeStoreModal);
  if (cancelStoreBtn) cancelStoreBtn.addEventListener('click', closeStoreModal);
  storeModal.addEventListener('click', function (e) { if (e.target === storeModal) closeStoreModal(); });

  var storeForm = document.getElementById('storePoForm');
  if (storeForm) {
    storeForm.addEventListener('submit', function (e) {
      var hasChecked = Array.prototype.some.call(storeModalLinesBody.querySelectorAll('input[name="materialIds[]"]'), function (inp) { return inp.checked; });
      if (!hasChecked) {
        e.preventDefault();
        alert('Select at least one item to store.');
      }
    });
  }

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.po-store');
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();
    var lines = [];
    try { lines = JSON.parse(btn.dataset.lines || '[]'); } catch (err) { lines = []; }
    openStoreModal(btn.dataset.id, lines);
  });

  // "Debit": confirmation popup with live PO/returns figures, closes the linked debit note(s) and
  // navigates to Returns -> Debit Notes Issued only after the user clicks OK (never on the click
  // that opens the popup).
  var debitModal = document.getElementById('debitConfirmModal');
  var debitModalInputPoId = document.getElementById('debitModalInputPoId');
  var closeDebitBtn = document.getElementById('closeDebitModalBtn');
  var cancelDebitBtn = document.getElementById('cancelDebitModalBtn');

  function openDebitModal(data) {
    document.getElementById('debitModalPoId').textContent = data.id || '';
    document.getElementById('debitModalVendor').textContent = data.vendor || '';
    document.getElementById('debitModalPending').textContent = data.pending || '0';
    document.getElementById('debitModalPendingUnit').textContent = data.unit || 'Kg';
    document.getElementById('debitModalQtyUnit').textContent = data.unit || 'Kg';
    document.getElementById('debitModalQtyInput').dataset.unit = data.unit || 'Kg';
    document.getElementById('debitModalAmount').textContent = data.amount || '';
    document.getElementById('debitModalDnIds').textContent = data.dnids || '-';
    document.getElementById('debitModalNote').textContent = 'Clicking OK will create a new debit note for the vendor, close this purchase order (Receive Goods / Debit will then be hidden for it), and open the new debit note.';
    debitModalInputPoId.value = data.id || '';
    var qtyInput = document.getElementById('debitModalQtyInput');
    var maxQty = parseFloat(data.pendingraw || '0') || 0;
    qtyInput.max = maxQty;
    qtyInput.dataset.maxQty = maxQty;
    qtyInput.value = data.pendingraw || '0';
    document.getElementById('debitModalTotalInput').value = data.totalraw || '0';
    document.getElementById('debitModalPaidInput').value = data.paidraw || '0';
    document.getElementById('debitModalRemarksInput').value = '';
    hideDebitQtyError();
    syncDebitBalance();
    debitModal.style.display = 'flex';
  }
  function closeDebitModal() { debitModal.style.display = 'none'; }
  if (closeDebitBtn) closeDebitBtn.addEventListener('click', closeDebitModal);
  if (cancelDebitBtn) cancelDebitBtn.addEventListener('click', closeDebitModal);
  debitModal.addEventListener('click', function (e) { if (e.target === debitModal) closeDebitModal(); });

  // Qty to be Debited can never exceed the PO's own Remaining Qty - validated both as the user types
  // and again on submit, so a stray/changed value can't silently close a debit note for more than
  // is actually still pending on this purchase order.
  var debitQtyError = document.getElementById('debitModalQtyError');
  function hideDebitQtyError() { debitQtyError.style.display = 'none'; debitQtyError.textContent = ''; }
  function debitQtyExceedsRemaining() {
    var qtyInput = document.getElementById('debitModalQtyInput');
    var maxQty = parseFloat(qtyInput.dataset.maxQty || '0') || 0;
    var val = parseFloat(qtyInput.value) || 0;
    var unit = qtyInput.dataset.unit || 'Kg';
    if (val > maxQty + 0.0001) {
      debitQtyError.textContent = 'Qty to be Debited (' + val + ' ' + unit + ') cannot exceed the Remaining Qty (' + maxQty + ' ' + unit + ').';
      debitQtyError.style.display = 'block';
      return true;
    }
    hideDebitQtyError();
    return false;
  }
  var debitQtyInputEl = document.getElementById('debitModalQtyInput');
  if (debitQtyInputEl) debitQtyInputEl.addEventListener('input', debitQtyExceedsRemaining);

  // Balance Amount is always auto-computed (Total Amount minus Paid Amount), never typed in directly -
  // Paid Amount also can't exceed Total Amount (can't have paid more than the total being debited).
  var debitPaidError = document.getElementById('debitModalPaidError');
  function syncDebitBalance() {
    var totalInput = document.getElementById('debitModalTotalInput');
    var paidInput = document.getElementById('debitModalPaidInput');
    var balanceInput = document.getElementById('debitModalBalanceInput');
    var total = parseFloat(totalInput.value) || 0;
    var paid = parseFloat(paidInput.value) || 0;
    var exceeds = paid > total + 0.0001;
    if (exceeds) {
      debitPaidError.textContent = 'Paid Amount (₹' + paid + ') cannot exceed the Total Amount (₹' + total + ').';
      debitPaidError.style.display = 'block';
      paidInput.classList.add('is-invalid');
    } else {
      debitPaidError.textContent = '';
      debitPaidError.style.display = 'none';
      paidInput.classList.remove('is-invalid');
    }
    balanceInput.value = Math.round((total - paid) * 100) / 100;
    return exceeds;
  }
  var debitTotalInputEl = document.getElementById('debitModalTotalInput');
  var debitPaidInputEl = document.getElementById('debitModalPaidInput');
  if (debitTotalInputEl) debitTotalInputEl.addEventListener('input', syncDebitBalance);
  if (debitPaidInputEl) debitPaidInputEl.addEventListener('input', syncDebitBalance);

  var debitConfirmForm = document.getElementById('debitConfirmForm');
  if (debitConfirmForm) {
    debitConfirmForm.addEventListener('submit', function (e) {
      var blocked = false;
      if (debitQtyExceedsRemaining()) blocked = true;
      if (syncDebitBalance()) blocked = true;
      if (blocked) e.preventDefault();
    });
  }

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.po-debit');
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();
    openDebitModal(btn.dataset);
  });
})();
</script>
<?php layout_end();
