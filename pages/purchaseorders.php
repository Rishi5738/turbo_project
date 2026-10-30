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
            flash_success('Goods received successfully! Received Quantity: ' . purchasing_num($res['receivedQty']) . ' Kg | Remaining Quantity: ' . purchasing_num($res['pendingQty']) . ' Kg.');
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
                flash_success('Stored to Inventory: ' . purchasing_num($res['receivedQty']) . ' Kg added to stock.');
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
                flash_success('Stored to Inventory: ' . purchasing_num($res['receivedQty']) . ' Kg added to stock.');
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
        if ($debitQty > $remainingQty + 0.0001) {
            flash_error('Qty to be Debited (' . purchasing_num($debitQty) . ' Kg) cannot exceed the Remaining Qty (' . purchasing_num($remainingQty) . ' Kg) for ' . $po['id'] . '.');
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
        db_tx(function () use ($po, $co, $debitQty, $debitRemarks, $debitAmountTotal, $totalAmount, $paidAmount, $balanceAmount, &$dnId) {
            do { $dnId = 'DN-' . $co['code'] . '-' . purchasing_pad(counter_next('dn')); } while (db_find('debitNotes', $dnId));
            $reason = 'PO ' . $po['id'] . ' closed - Qty debited: ' . purchasing_num($debitQty) . ' Kg';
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
        redirect(url('returns', ['q' => $po['id'], 'dn' => 'with']) . '#debitNotesIssued');
    }
    if ($action === 'delete_confirmed') {
        $po = purchasing_require('purchaseOrders', post('id'), 'purchaseorders', 'Purchase order');
        db_tx(function () use ($po) {
            purchasing_po_reverse_received($po);
            db_delete('purchaseOrders', $po['id']);
        });
        flash_success('Purchase order deleted');
        redirect(url('purchaseorders'));
    }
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
        'PO No.', 'SO No. / Customer', 'Vendor', 'Item / Material', 'Ordered Qty (Kg)', 'Received Qty (Kg)', 'Pending Qty (Kg)',
        'Rate (₹/Kg)', 'GST %', 'Line Taxable Amount (₹)', 'Order Subtotal (₹)', 'Order Total Amount (₹)',
        'Order Date', 'Expected Date', 'Status', 'Payment Terms', 'Reference No.',
        'Other References', 'Dispatched Through', 'Destination', 'Terms & Conditions'
    ], $rows);
}
if (get('export') === 'print') {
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
            $rows[] = array_merge($first ? $leadFields : $blankLeadFields, [
                h($l['item'] ?? '-'), h($ordered . ' / ' . $recvQ . ' Kg')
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
$badgeCls = ['received' => 'badge-green', 'partial' => 'badge-amber', 'sent' => 'badge-blue', 'closed' => 'badge-stone'];

// ---- Search + Status + Vendor + Order Date filter ----
$q = trim((string)get('q', ''));
$status = (string)get('status', '');
$vendorFilter = (string)get('vendor', '');
$dateFrom = (string)get('orderFrom', '');
$dateTo = (string)get('orderTo', '');
$filtered = array_values(array_filter($all, function ($p) use ($q, $status, $vendorFilter, $dateFrom, $dateTo, $vendorNames) {
    if ($status !== '' && ($p['status'] ?? 'sent') !== $status) return false;
    if ($vendorFilter !== '' && ($p['vendorId'] ?? '') !== $vendorFilter) return false;
    $od = (string)($p['orderDate'] ?? '');
    if ($dateFrom !== '' && ($od === '' || $od < $dateFrom)) return false;
    if ($dateTo !== '' && ($od === '' || $od > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($p['id'] ?? '') . ' ' . ($vendorNames[$p['vendorId'] ?? ''] ?? '') . ' ' . ($p['item'] ?? ''));
    return str_contains($hay, $needle);
}));

$pg = paginate($filtered, 10);
?>
    <div class="page-head">
      <div><h3>Purchase Orders</h3><div class="desc"><?= h($co['name']) ?> &middot; raw material purchase from vendors</div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
        <a class="btn btn-pp" href="<?= h(url('purchaseorderform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Purchase Order</a>
      </div>
    </div>

    <?= filter_bar_html('Search by PO No., vendor or item…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'sent' => 'Sent', 'partial' => 'Partial', 'received' => 'Received', 'closed' => 'Closed']],
        ['param' => 'vendor', 'label' => 'Vendor', 'options' => ['' => 'All Vendors'] + $vendorNames],
    ], 'q', [], [
        ['param' => 'order', 'label' => 'Order Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <div class="table-responsive" id="poTableWrap">
      <table class="pp-table" style="min-width:1400px">
        <thead><tr><th style="width:4%">S.No</th><th>Order Date</th><th>Expected Date</th><th>PO No.</th><th>SO No. / Customer</th><th>Vendor</th><th>Item</th><th>Qty (Ordered / Received)</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="poTbody">
        <?php foreach ($pg['rows'] as $i => $p):
            $detail = url('purchaseorderdetail', ['id' => $p['id'], 'detailBackView' => 'purchaseorders']);
            $editUrl = url('purchaseorderform', ['id' => $p['id']]);
            $returnUrl = url('returnform', ['poId' => $p['id']]);
            $receiptUrl = url('purchaseorderdetail', ['id' => $p['id'], 'export' => 'receipt']);
            $vendorName = $vendorNames[$p['vendorId'] ?? ''] ?? '-';
            $ordered = (float)($p['qty'] ?? 0);
            $received = purchasing_po_received_qty($p);
            $pending = max(0, $ordered - $received);
            // Live-derived, same as $received/$pending above, instead of trusting the separately-cached
            // status field - various receive/store/return actions don't always keep it perfectly synced
            // (see purchasing_po_received_qty()), which used to leave "Receive Goods" visible on a PO
            // that had nothing left to receive, or hidden on one that genuinely still did.
            $st = ($p['status'] ?? '') === 'closed' ? 'closed' : ($pending <= 0.0001 && $received > 0 ? 'received' : ($received > 0 ? 'partial' : ($p['status'] ?? 'sent')));
            $overdue = !empty($p['expectedDate']) && $st !== 'received' && $p['expectedDate'] < $todayIso;
            $unstocked = purchasing_po_unstocked_qty($p);
            // "Debit" confirmation modal: sum this PO's own returns/debit notes (returns carry poId
            // directly) so the popup always shows live figures, never a cached total.
            $poReturnsForRow = db_where('returns', 'poId', $p['id']);
            $returnedQtyForRow = 0.0;
            $debitAmountForRow = 0.0;
            $debitNoteIdsForRow = [];
            foreach ($poReturnsForRow as $pr) {
                $returnedQtyForRow += (float)($pr['qty'] ?? 0);
                $debitAmountForRow += (float)($pr['debitAmount'] ?? 0);
                if (!empty($pr['debitNoteId'])) $debitNoteIdsForRow[] = (string)$pr['debitNoteId'];
            }
            $debitNoteIdsForRow = array_values(array_unique($debitNoteIdsForRow));
            // Total Amount / Paid Amount / Balance Amount for the Debit confirmation popup: Paid Amount
            // is the sum of every debit note already issued against this PO (via db_find, not trusted
            // from the returns rows' own cached debitAmount, since a debit note can be edited after
            // issue); Balance Amount is simply what's left of the PO's own grand total.
            $totalAmountForRow = (float)($p['grandTotal'] ?? 0);
            $paidAmountForRow = 0.0;
            foreach ($debitNoteIdsForRow as $dnIdForRow) {
                $dnForRow = db_find('debitNotes', $dnIdForRow);
                if ($dnForRow) $paidAmountForRow += (float)($dnForRow['amount'] ?? 0);
            }
            $balanceAmountForRow = $totalAmountForRow - $paidAmountForRow;
            // Each line item's own remaining pending (its own qty minus what's been received against
            // its own material on this PO) - drives the per-item Receive Goods modal below, so items
            // are never blended into one combined quantity.
            $poLinesForRow = purchasing_po_lines($p);
            $lineData = [];
            foreach ($poLinesForRow as $line) {
                $lineMaterialId = (string)($line['materialId'] ?? '');
                $lineOrdered = (float)($line['qty'] ?? 0);
                $lineReceived = purchasing_po_line_received_qty($p, $lineMaterialId);
                $linePending = max(0, round($lineOrdered - $lineReceived, 3));
                $lineUnstocked = purchasing_po_line_unstocked_qty($p, $lineMaterialId);
                $lineData[] = ['materialId' => $lineMaterialId, 'item' => (string)($line['item'] ?? ''), 'pending' => $linePending, 'received' => $lineReceived, 'ordered' => $lineOrdered, 'unstocked' => $lineUnstocked];
            }
            // "Store Inventory" modal: one checkbox per item actually pending storage, so the user can
            // leave some out instead of always pushing every unstocked line at once.
            $storeLines = array_values(array_filter($lineData, fn($ld) => $ld['unstocked'] > 0));
        ?>
          <?php
            // One <tr> per PO line item (Item / Qty columns), with the PO-level columns (S.No, dates,
            // PO No, Vendor, Status, Actions) rowspan'd across the group - matches the grouped
            // Item / Qty (Ordered / Received) / Status layout, with a divider between each PO's group.
            // Beyond the first 2 items, the rest are only ever added to the DOM (by JS, on "+N more")
            // rather than rendered hidden - a rowspan'd cell over a display:none row renders inconsistently
            // across browsers and breaks the table's layout for every group after it.
            $rowCount = max(1, count($poLinesForRow));
            $visibleRowCount = min($rowCount, 2);
            $extraLines = array_slice($poLinesForRow, 2);
            $extraLineData = array_slice($lineData, 2);
            $extraRowsJson = [];
            foreach ($extraLines as $xi => $xline) {
                $xld = $extraLineData[$xi] ?? null;
                $extraRowsJson[] = ['item' => (string)($xline['item'] ?? '-'), 'ordered' => $xld['ordered'] ?? 0, 'received' => $xld['received'] ?? 0];
            }
          ?>
          <?php for ($li = 0; $li < $visibleRowCount; $li++): $line = $poLinesForRow[$li] ?? null; $ld = $lineData[$li] ?? null; ?>
          <tr data-href="<?= h($detail) ?>" data-po-group="<?= h($p['id']) ?>" class="<?= $overdue ? 'overdue-row ' : '' ?><?= $li === 0 ? 'po-group-start' : 'po-group-cont' ?>">
            <?php if ($li === 0): ?>
            <td class="mono" style="color:var(--pp-stone-400)" rowspan="<?= $visibleRowCount ?>"><?= $pg['start'] + $i + 1 ?></td>
            <td rowspan="<?= $visibleRowCount ?>"><?= h(!empty($p['orderDate']) ? fmt_date($p['orderDate']) : '') ?></td>
            <td rowspan="<?= $visibleRowCount ?>"><div class="date-stack"><span><?= !empty($p['expectedDate']) ? h(fmt_date($p['expectedDate'])) : '-' ?></span><?php if ($overdue): ?><span class="badge-pp badge-overdue">OVERDUE</span><?php endif; ?></div></td>
            <td class="mono" rowspan="<?= $visibleRowCount ?>"><a href="<?= h($detail) ?>" style="color:inherit;text-decoration:none"><?= h($p['id']) ?></a></td>
            <?php $soDisplay = $soNoDisplay((string)($p['referenceNo'] ?? '')); ?>
            <td class="mono" rowspan="<?= $visibleRowCount ?>"><?= h($soDisplay !== '' ? $soDisplay : '-') ?></td>
            <td rowspan="<?= $visibleRowCount ?>"><span style="font-weight:600"><?= h($vendorName) ?></span><?php if (!empty($p['isOutsource'])): ?> <span class="badge-pp badge-purple ms-1">OUTSOURCE</span><?php endif; ?></td>
            <?php endif; ?>
            <td><?= h((string)($line['item'] ?? '-')) ?><?php if ($li === $visibleRowCount - 1 && $extraRowsJson): ?> <button type="button" class="badge-pp badge-stone po-more-toggle" data-po-group="<?= h($p['id']) ?>" data-lines="<?= h(json_encode($extraRowsJson)) ?>">+<?= count($extraRowsJson) ?> more</button><?php endif; ?></td>
            <td class="mono"><?php if ($ld): ?><span class="qty-ordered-recv"><span class="qor-ordered"><?= h(purchasing_num($ld['ordered'])) ?> Kg</span><span class="qor-sep">/</span><span class="qor-recv" style="color:<?= $ld['received'] > 0 ? 'var(--pp-green-dark,#15803d)' : 'inherit' ?>;font-weight:600">Recv: <?= h(purchasing_num($ld['received'])) ?> Kg</span></span><?php else: ?>-<?php endif; ?></td>
            <?php if ($li === 0): ?>
            <td rowspan="<?= $visibleRowCount ?>"><span class="badge-pp <?= h($badgeCls[$st] ?? 'badge-stone') ?>"><?= h(strtoupper($st)) ?></span></td>
            <td style="white-space:nowrap;text-align:right" rowspan="<?= $visibleRowCount ?>">
              <?= action_menu([
                  ['label' => 'View', 'icon' => 'fa-eye', 'href' => $detail],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => $editUrl],
                  ['label' => 'Receipt', 'icon' => 'fa-receipt', 'href' => $receiptUrl, 'target' => '_blank'],
                  ($st !== 'received' && $st !== 'closed') ? ['label' => 'Receive Goods', 'icon' => 'fa-truck-ramp-box', 'href' => '#', 'class' => 'po-inward', 'data' => ['id' => $p['id'], 'vendor' => $vendorName, 'lines' => json_encode($lineData)]] : null,
                  ($st !== 'closed' && $received >= 1 && $pending > 0.0001) ? ['label' => 'Debit', 'icon' => 'fa-file-invoice', 'href' => '#', 'class' => 'po-debit', 'data' => [
                      'id' => $p['id'], 'vendor' => $vendorName,
                      'pending' => purchasing_num($pending), 'pendingraw' => $pending,
                      'amount' => inr($debitAmountForRow),
                      'totalraw' => $totalAmountForRow, 'paidraw' => $paidAmountForRow,
                      'dncount' => count($debitNoteIdsForRow), 'dnids' => implode(', ', $debitNoteIdsForRow),
                  ]] : null,
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('purchaseorders'), 'fields' => ['action' => 'delete_confirmed', 'id' => $p['id']], 'confirm' => 'Are you sure you want to delete this purchase order (' . $p['id'] . ')?', 'confirmTitle' => 'Delete Purchase Order?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
            <?php endif; ?>
          </tr>
          <?php endfor; ?>
        <?php endforeach; ?>
        <?php if (!$pg['rows']): ?>
          <tr><td colspan="10"><?= empty_state($q !== '' || $status !== '' || $vendorFilter !== '' ? 'No purchase orders match your search' : 'No purchase orders yet') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      </div>
      <?= $filtered ? pager_html($pg) : '' ?>
    </div>
    <!-- Receive Goods Modal -->
    <div id="receivePoModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:500px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:#fff;">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-truck-ramp-box" style="color:var(--pp-blue)"></i> Receive Goods / Inward Stock
          </h5>
          <button type="button" class="icon-btn" id="closeReceiveModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <div id="modalPoSummary" style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;line-height:1.6;">
          <div><b>PO No:</b> <span id="modalPoId" class="mono" style="font-weight:700"></span></div>
          <div><b>Vendor:</b> <span id="modalPoVendor"></span></div>
        </div>
        <form method="post" action="<?= h(url('purchaseorders')) ?>" id="receivePoForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="receive_goods">
          <input type="hidden" name="id" id="modalInputPoId" value="">
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">QUANTITY RECEIVED (Kg) — per item *</label>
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
      <div class="card-pp" style="max-width:460px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:#fff;">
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
      <div class="card-pp" style="max-width:620px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:#fff;">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-file-invoice" style="color:var(--pp-blue)"></i> Confirm Debit Note Closure
          </h5>
          <button type="button" class="icon-btn" id="closeDebitModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <div id="debitModalSummary" style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:13px;line-height:2;">
          <div><b>PO No:</b> <span id="debitModalPoId" class="mono" style="font-weight:700"></span></div>
          <div><b>Vendor:</b> <span id="debitModalVendor"></span></div>
          <div><b>Remaining Qty:</b> <span id="debitModalPending" class="mono"></span> Kg</div>
          <div><b>Qty Amount (Debit):</b> <span id="debitModalAmount" class="mono"></span></div>
          <div><b>Existing Debit Note(s):</b> <span id="debitModalDnIds" class="mono"></span></div>
        </div>
        <div id="debitModalNote" style="font-size:11.5px;color:var(--pp-stone-500);margin-bottom:14px;"></div>
        <form method="post" action="<?= h(url('purchaseorders')) ?>" id="debitConfirmForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="close_debit_notes">
          <input type="hidden" name="id" id="debitModalInputPoId" value="">
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">QTY TO BE DEBITED (Kg) *</label>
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
  var tbody = document.getElementById('poTbody');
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
        '<td class="mono"><span class="qty-ordered-recv"><span class="qor-ordered">' + escapeHtml(l.ordered) + ' Kg</span><span class="qor-sep">/</span><span class="qor-recv" style="color:' + recvColor + ';font-weight:600">Recv: ' + escapeHtml(l.received) + ' Kg</span></span></td>';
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
        '<div style="font-size:12px;font-weight:600;margin-bottom:4px">' + escapeHtml(l.item) + '</div>' +
        '<div style="font-size:11px;color:var(--pp-stone-500);margin-bottom:6px">Received so far: <span class="mono" style="color:var(--pp-green-dark,#15803d);font-weight:700">' + l.received + '</span> Kg &nbsp;|&nbsp; Remaining pending: <span class="mono" style="color:var(--pp-blue);font-weight:700">' + l.pending + '</span> Kg</div>' +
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
        '<span style="font-size:12.5px"><span style="font-weight:600">' + escapeHtml(l.item) + '</span>: <span class="mono" style="color:var(--pp-green-dark,#15803d);font-weight:700">' + l.unstocked + '</span> Kg</span>' +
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
    document.getElementById('debitModalAmount').textContent = data.amount || '';
    document.getElementById('debitModalDnIds').textContent = data.dnids || '-';
    document.getElementById('debitModalNote').textContent = 'Clicking OK will create a new debit note for the vendor, close this purchase order (Receive Goods / Debit will then be hidden for it), and open Returns / Debit Note -> Debit Notes Issued.';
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
    if (val > maxQty + 0.0001) {
      debitQtyError.textContent = 'Qty to be Debited (' + val + ' Kg) cannot exceed the Remaining Qty (' + maxQty + ' Kg).';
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
