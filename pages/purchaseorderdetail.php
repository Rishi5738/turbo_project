<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

// Resolves a PO's referenceNo (set via the form's "SO No. / Customer" picker) into the linked Sale
// Order's id + customer name, same lookup pages/purchaseorders.php's list uses for its own "SO No. /
// Customer" column. A referenceNo that isn't an actual Sale Order id (legacy free text, or blank)
// just leaves $poSoCustomerName blank, so the id alone still shows where it's displayed.
function purchaseorderdetail_so_customer(string $refNo): array {
    if ($refNo === '') return ['', ''];
    $so = db_find('saleOrders', $refNo);
    if (!$so) return [$refNo, ''];
    $cust = db_find('customers', (string)($so['customerId'] ?? ''));
    return [$refNo, (string)($cust['name'] ?? '')];
}

$id = purchasing_id('purchaseOrderDetailId');
$p = $id !== '' ? db_find('purchaseOrders', $id) : null;
if ($p && ($p['companyId'] ?? null) !== current_company()['id']) $p = null;
if (!$p) {
    flash_error('Purchase Order not found');
    redirect(url('purchaseorders'));
}
$v = purchasing_vendor($p['vendorId'] ?? '');
$st = $p['status'] ?? 'sent';
$qty = (float)($p['qty'] ?? 0);
$rate = (float)($p['rate'] ?? 0);
// Totals always come from each line's own qty/rate/GST% (purchasing_po_tax_totals), never from
// reapplying the PO's stored blended cgstRate/sgstRate to the whole subtotal - that double-rounds and
// can land a paisa or two off (see purchasing_po_tax_totals() for why). cgstRate/sgstRate below are
// still shown as the blended % label on each GST line, same as before - only the amounts changed.
$taxTotals = purchasing_po_tax_totals($p);
$subtotal = $taxTotals['subtotal'];
$orderValue = $subtotal;
$cgstRate = (float)($p['cgstRate'] ?? 0);
$sgstRate = (float)($p['sgstRate'] ?? 0);
$cgstAmount = $taxTotals['cgstAmount'];
$sgstAmount = $taxTotals['sgstAmount'];
$grandTotal = $taxTotals['grandTotal'];

$receivedQty = purchasing_po_received_qty($p);
$pendingQty = purchasing_po_pending_qty($p);
$receipts = is_array($p['receipts'] ?? null) ? $p['receipts'] : [];

// Each line item's own remaining pending (its own qty minus what's been received against its own
// material on this PO) - drives the per-item Receive Goods modal below.
[$poSoId, $poSoCustomerName] = purchaseorderdetail_so_customer((string)($p['referenceNo'] ?? ''));
$poLinesDetail = purchasing_po_lines($p);
$materialByIdDetail = [];
foreach (db_scoped('rawMaterials') as $rmDetail) $materialByIdDetail[(string)$rmDetail['id']] = $rmDetail;
$lineDataDetail = [];
foreach ($poLinesDetail as $line) {
    $lineMaterialId = (string)($line['materialId'] ?? '');
    $lineOrdered = (float)($line['qty'] ?? 0);
    $lineReceived = purchasing_po_line_received_qty($p, $lineMaterialId);
    $linePending = max(0, round($lineOrdered - $lineReceived, 3));
    $lineDataDetail[] = ['materialId' => $lineMaterialId, 'item' => (string)($line['item'] ?? ''), 'pending' => $linePending, 'received' => $lineReceived];
}

if (is_post()) {
    csrf_verify();
    $action = post('action');
    if ($action === 'receive_goods') {
        // recvQty[<materialId>] inputs - one per line item - are parsed by PHP into $_POST['recvQty'].
        $rawQuantities = is_array($_POST['recvQty'] ?? null) ? $_POST['recvQty'] : [];
        $date = trim((string)post('date'));
        $inv = trim((string)post('invoiceNo'));
        $remarks = trim((string)post('remarks'));
        $by = trim((string)post('receivedBy'));

        // recvQty fields allow 0 (min="0" in the HTML) - only reject non-numeric or negative values.
        $qtyErr = null;
        foreach ($rawQuantities as $q) {
            $qv = trim((string)$q);
            if ($qv === '') continue;
            if (!is_numeric($qv) || (float)$qv < 0) { $qtyErr = 'Quantity received must be a non-negative number'; break; }
        }
        $dateErr = $qtyErr ?: validate_date($date, true, 'Receipt date');

        if ($dateErr) {
            flash_error($dateErr);
            redirect(url('purchaseorderdetail', ['id' => $p['id']]));
        }

        $quantities = array_map('floatval', $rawQuantities);
        try {
            $res = purchasing_po_receive_goods($p['id'], $quantities, $date, $inv, $remarks, $by);
            flash_success('Goods received successfully! Received Quantity: ' . purchasing_num($res['receivedQty']) . ' Kg | Remaining Quantity: ' . purchasing_num($res['pendingQty']) . ' Kg.');
        } catch (Throwable $ex) {
            flash_error($ex->getMessage());
        }
        redirect(url('purchaseorderdetail', ['id' => $p['id']]));
    }
}

// Purchase Order Receipt: Tally-style purchase voucher, opened as a live HTML preview page (Back link
// + "Print / Save PDF" button triggering the native print dialog) - same UX as Invoice's "Print" button.
if (get('export') === 'receipt') {
    purchasing_po_print($p, true);
}

// Purchase Order PDF (was downloadPurchaseOrderPDF)
if (get('export') === 'print') {
    $poCo = company($p['companyId']) ?: current_company();
    ob_start(); ?>
    <div style="display:flex;justify-content:space-between;border-top:1px solid #e6e6e6;padding-top:12px;font-size:13px">
      <div>
        <b>Vendor:</b><br>
        <?= h($v['name'] ?? '-') ?><br>
        <?php if (!empty($v['contactPerson'])): ?>Contact: <?= h($v['contactPerson']) ?><br><?php endif; ?>
        <?php if (!empty($v['phone'])): ?>Phone: <?= h($v['phone']) ?><?php if (!empty($v['altPhone'])): ?> / <?= h($v['altPhone']) ?><?php endif; ?><br><?php endif; ?>
        <?php if (!empty($v['email'])): ?>Email: <?= h($v['email']) ?><br><?php endif; ?>
        <?php if (!empty($v['gstin'])): ?>GSTIN: <?= h($v['gstin']) ?><br><?php endif; ?>
        <?php if (!empty($v['pan'])): ?>PAN: <?= h($v['pan']) ?><br><?php endif; ?>
        <?php if (!empty($v['address'])): ?><?= h($v['address']) ?><?php endif; ?>
        <?php $cityStatePin = implode(', ', array_filter([$v['city'] ?? '', $v['state'] ?? '', $v['pincode'] ?? ''])); ?>
        <?php if ($cityStatePin !== ''): ?><br><?= h($cityStatePin) ?><?php endif; ?>
      </div>
      <div style="text-align:right">
        <b>PO No:</b> <?= h($p['id']) ?><br>
        <b>Order Date:</b> <?= h(fmt_date($p['orderDate'] ?? '')) ?><br>
        <b>Status:</b> <?= h(upper($st)) ?>
        <?php if (!empty($p['expectedDate'])): ?><br><b>Expected Delivery:</b> <?= h(fmt_date($p['expectedDate'])) ?><?php endif; ?>
      </div>
    </div>
    <table class="pp-table" style="margin-top:24px">
      <thead><tr><th>Item / Description</th><th style="text-align:right">Qty</th><th style="text-align:right">Rate/Kg</th><th style="text-align:right">GST %</th><th style="text-align:right">Amount</th></tr></thead>
      <tbody>
        <?php foreach ($poLinesDetail as $pld):
            $pldQty = (float)($pld['qty'] ?? 0);
            $pldRate = (float)($pld['rate'] ?? 0);
            $pldGst = (float)($pld['gstPct'] ?? 0);
            $pldAmount = round($pldQty * $pldRate, 2);
        ?>
        <tr><td><?= h((string)($pld['item'] ?? '')) ?></td><td style="text-align:right"><?= h(purchasing_num($pldQty)) ?> Kg</td><td style="text-align:right"><?= h(inr($pldRate)) ?></td><td style="text-align:right"><?= $pldGst > 0 ? h(purchasing_num($pldGst)) . '%' : '-' ?></td><td style="text-align:right"><?= h(inr($pldAmount)) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <div style="text-align:right;font-size:12.5px;margin-top:12px">
      <?php if ($cgstRate > 0): ?><div>CGST (<?= h(purchasing_num($cgstRate)) ?>%) &nbsp;&nbsp; <?= h(inr($cgstAmount)) ?></div><?php endif; ?>
      <?php if ($sgstRate > 0): ?><div>SGST (<?= h(purchasing_num($sgstRate)) ?>%) &nbsp;&nbsp; <?= h(inr($sgstAmount)) ?></div><?php endif; ?>
    </div>
    <div style="text-align:right;font-weight:700;font-size:15px;margin-top:4px;border-top:1px solid #ccc;padding-top:10px">Order Value &nbsp;&nbsp; <?= h(inr($grandTotal)) ?></div>
    <?php if (!empty($p['termsConditions'])): ?>
    <div style="margin-top:24px;font-size:12px"><b>Terms &amp; Conditions:</b><br><?= nl2br(h($p['termsConditions'])) ?></div>
    <?php endif; ?>
    <div style="margin-top:36px;font-size:11px;color:#8c8278">This is a system generated Purchase Order from Turbo Group ERP.</div>
    <?php
    print_document('PURCHASE ORDER ' . $p['id'], [], [], ob_get_clean(), $poCo);
}

layout_start('purchaseorders');
$badge = purchasing_po_badge($st);
$overdue = !empty($p['expectedDate']) && $st !== 'received' && $p['expectedDate'] < today();
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow(purchasing_back_url('purchaseorders')) ?>
        <div><h3>Purchase Order</h3><div class="desc"><?= h($p['id']) ?></div></div>
      </div>
      <div class="page-head-right d-flex gap-2">
        <?php if ($pendingQty > 0): ?>
        <button type="button" class="btn btn-pp" id="openReceiveModalBtn"><i class="fa-solid fa-truck-ramp-box me-1"></i>Receive Goods</button>
        <?php endif; ?>
        <a class="btn-soft" href="<?= h(url('purchaseorderform', ['id' => $p['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'receipt'])) ?>" target="_blank" style="text-decoration:none"><i class="fa-solid fa-receipt me-1"></i>Receipt</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>
    <div class="card-pp">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
          <h5 style="font-weight:800;margin-bottom:8px;display:flex;align-items:center;flex-wrap:wrap;gap:8px">
            <?= h($p['id']) ?>
            <span class="badge-pp <?= h($badge) ?>"><?= h(upper($st)) ?></span>
            <?= $overdue ? '<span class="badge-pp badge-red">OVERDUE</span>' : '' ?>
          </h5>
          <div style="font-size:12.5px;color:var(--pp-stone-500);display:flex;align-items:center;flex-wrap:wrap;gap:6px">
            <span>Vendor:</span>
            <span style="color:var(--pp-stone-800);font-weight:600;"><?= h($v['name'] ?? '-') ?></span>
          </div>
        </div>
        <?php if ($poSoId !== ''): ?>
        <div style="font-size:12.5px;color:var(--pp-stone-500);display:flex;align-items:center;flex-wrap:wrap;gap:6px">
          <span>SO No. / Customer:</span>
          <span style="color:var(--pp-stone-800);font-weight:600;"><?= h($poSoId) ?><?= $poSoCustomerName !== '' ? ' &mdash; ' . h($poSoCustomerName) : '' ?></span>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-address-card"></i> Vendor Details</h6>
      <div class="row g-3" style="font-size:12.8px">
        <div class="col-6"><b>Vendor Name:</b> <?= h($v['name'] ?? '-') ?></div>
        <div class="col-6"><b>Contact Person:</b> <?= h(($v['contactPerson'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Email:</b> <?= h(($v['email'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Phone:</b> <?= h(($v['phone'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Alternate Phone:</b> <?= h(($v['altPhone'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>GSTIN:</b> <?= h(($v['gstin'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>PAN:</b> <?= h(($v['pan'] ?? '') ?: '-') ?></div>
        <div class="col-12"><b>Address:</b> <?= h(($v['address'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>City:</b> <?= h(($v['city'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>State:</b> <?= h(($v['state'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Pincode:</b> <?= h(($v['pincode'] ?? '') ?: '-') ?></div>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-circle-info"></i> Order Details</h6>
      <div class="row g-3" style="font-size:12.8px">
        <div class="col-6"><b>Item Description:</b> <?php foreach ($poLinesDetail as $pldi => $pld): ?><div<?= $pldi > 0 ? ' style="margin-top:2px"' : '' ?>><?= h((string)($pld['item'] ?? '')) ?></div><?php endforeach; ?></div>
        <div class="col-6"><b>Order Date:</b> <?= h(fmt_date($p['orderDate'] ?? '')) ?></div>
        <div class="col-6"><b>Expected Date:</b> <?= !empty($p['expectedDate']) ? h(fmt_date($p['expectedDate'])) : '-' ?></div>
        <div class="col-6"><b>Mode/Terms of Payment:</b> <?= h(($p['paymentTerms'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>SO No. / Customer:</b> <?= $poSoId !== '' ? h($poSoId) . ($poSoCustomerName !== '' ? ' &mdash; ' . h($poSoCustomerName) : '') : '-' ?></div>
        <div class="col-6"><b>Other References:</b> <?= h(($p['otherReferences'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Dispatched Through:</b> <?= h(($p['dispatchedThrough'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Destination:</b> <?= h(($p['destination'] ?? '') ?: '-') ?></div>
        <div class="col-12"><b>Terms &amp; Conditions:</b> <?= h(($p['termsConditions'] ?? '') ?: '-') ?></div>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-boxes-stacked"></i> Line Items</h6>
      <div class="table-responsive">
        <table class="pp-table">
          <thead><tr><th>Item / Material</th><th style="text-align:right">Qty</th><th>Unit</th><th style="text-align:right">Rate</th><th style="text-align:right">GST %</th><th style="text-align:right">Line Total</th></tr></thead>
          <tbody>
            <?php foreach ($poLinesDetail as $pld):
                $pldQty = (float)($pld['qty'] ?? 0);
                $pldRate = (float)($pld['rate'] ?? 0);
                $pldGst = (float)($pld['gstPct'] ?? 0);
                $pldAmount = round($pldQty * $pldRate * (1 + $pldGst / 100), 2);
                $pldMaterialId = (string)($pld['materialId'] ?? '');
                $pldUnit = $pldMaterialId !== '' ? (string)($materialByIdDetail[$pldMaterialId]['unit'] ?? '') : '';
            ?>
            <tr><td><?= h((string)($pld['item'] ?? '')) ?></td><td style="text-align:right" class="mono"><?= h(purchasing_num($pldQty)) ?></td><td class="mono"><?= h($pldUnit) ?: '-' ?></td><td style="text-align:right" class="mono"><?= h(inr($pldRate)) ?></td><td style="text-align:right" class="mono"><?= $pldGst > 0 ? h(purchasing_num($pldGst)) . '%' : '-' ?></td><td style="text-align:right" class="mono"><?= h(inr($pldAmount)) ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Tax & Calculation Summary -->
    <div class="card-pp mt-3">
      <h6><i class="fa-solid fa-calculator"></i> Tax &amp; Calculation Summary</h6>
      <div class="table-responsive">
        <table class="pp-table">
          <thead>
            <tr>
              <th>Component</th>
              <th style="text-align:right">Rate / %</th>
              <th style="text-align:right">Amount (₹)</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><b>Taxable Subtotal</b> (<?= h(purchasing_num($qty)) ?> Kg &times; <?= h(inr($rate)) ?>/Kg)</td>
              <td style="text-align:right">-</td>
              <td style="text-align:right;font-weight:600"><?= h(inr($subtotal)) ?></td>
            </tr>
            <tr>
              <td>CGST</td>
              <td style="text-align:right"><?= h(purchasing_num($cgstRate)) ?>%</td>
              <td style="text-align:right"><?= h(inr($cgstAmount)) ?></td>
            </tr>
            <tr>
              <td>SGST</td>
              <td style="text-align:right"><?= h(purchasing_num($sgstRate)) ?>%</td>
              <td style="text-align:right"><?= h(inr($sgstAmount)) ?></td>
            </tr>
            <tr style="border-top:2px solid var(--pp-stone-300,#cbd5e1);font-weight:700">
              <td style="color:var(--pp-green)"><b>Final Grand Total</b></td>
              <td style="text-align:right;color:var(--pp-green)"><?= h(purchasing_num($cgstRate + $sgstRate)) ?>% GST</td>
              <td style="text-align:right;color:var(--pp-green);font-size:16px"><?= h(inr($grandTotal)) ?></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Goods Receipt & Stock Inward History (GRN) -->
    <div class="card-pp mt-3">
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 style="margin-bottom:0"><i class="fa-solid fa-truck-ramp-box" style="color:var(--pp-green)"></i> Goods Receipt &amp; Stock Inward History (GRN)</h6>
        <?php if ($pendingQty > 0): ?>
        <button type="button" class="btn btn-pp" id="openReceiveModalBtn2" style="padding:4px 12px;font-size:12px;"><i class="fa-solid fa-plus me-1"></i>Receive Goods</button>
        <?php else: ?>
        <span class="badge-pp badge-green"><i class="fa-solid fa-check me-1"></i>Fully Received</span>
        <?php endif; ?>
      </div>
      <div style="font-size:12px;color:var(--pp-stone-500);margin-bottom:12px;">
        Every inward delivery automatically updates available on-hand stock in the database and links to the Inventory module.
      </div>
      <div class="table-responsive">
        <table class="pp-table">
          <thead>
            <tr>
              <th style="width:36px;text-align:center">#</th>
              <th>GRN / Receipt No.</th>
              <th>Date</th>
              <th style="text-align:right">Qty Inward</th>
              <th style="text-align:right">Rate (₹)</th>
              <th style="text-align:right">Inward Total (₹)</th>
              <th>Supplier Inv / DC No.</th>
              <th>Received By</th>
              <th>Remarks</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$receipts): ?>
            <tr><td colspan="9"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No inward receipts recorded yet. Stock will update automatically upon receiving goods.</div></td></tr>
            <?php else: ?>
            <?php foreach ($receipts as $idx => $rc): ?>
            <tr>
              <td class="mono" style="text-align:center;color:var(--pp-stone-400)"><?= $idx + 1 ?></td>
              <td class="mono" style="font-weight:600"><?= h($rc['id'] ?? '') ?></td>
              <td><?= h(fmt_date($rc['date'] ?? '')) ?></td>
              <td class="mono text-success" style="text-align:right;font-weight:700">+<?= h(stock_in($rc['qty'] ?? 0)) ?> Kg</td>
              <td class="mono" style="text-align:right"><?= h(inr($rc['rate'] ?? $rate)) ?></td>
              <td class="mono" style="text-align:right"><?= h(inr($rc['amount'] ?? ((float)($rc['qty'] ?? 0) * $rate))) ?></td>
              <td class="mono"><?= h(($rc['invoiceNo'] ?? '') ?: '-') ?></td>
              <td><?= h(($rc['receivedBy'] ?? '') ?: 'Stores') ?></td>
              <td><?= h(($rc['remarks'] ?? '') ?: '-') ?></td>
            </tr>
            <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Receive Goods Modal -->
    <div id="receivePoModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:500px;width:95%;margin:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:#fff;">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-truck-ramp-box" style="color:var(--pp-blue)"></i> Receive Goods / Inward Stock
          </h5>
          <button type="button" class="icon-btn" id="closeReceiveModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <div style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;line-height:1.6;">
          <div><b>PO No:</b> <span class="mono" style="font-weight:700"><?= h($p['id']) ?></span></div>
          <div><b>Vendor:</b> <?= h($v['name'] ?? '-') ?></div>
        </div>
        <form method="post" action="<?= h(url('purchaseorderdetail', ['id' => $p['id']])) ?>" id="receivePoForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="receive_goods">
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">QUANTITY RECEIVED (Kg) — per item *</label>
            <?php foreach ($lineDataDetail as $idx => $l): if ($l['pending'] <= 0) continue; ?>
            <div style="border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:8px 10px;margin-top:<?= $idx > 0 ? '8px' : '0' ?>">
              <div style="font-size:12px;font-weight:600;margin-bottom:4px"><?= h($l['item']) ?></div>
              <div style="font-size:11px;color:var(--pp-stone-500);margin-bottom:6px">Received so far: <span class="mono" style="color:var(--pp-green-dark,#15803d);font-weight:700"><?= h(purchasing_num($l['received'])) ?></span> Kg &nbsp;|&nbsp; Remaining pending: <span class="mono" style="color:var(--pp-blue);font-weight:700"><?= h(purchasing_num($l['pending'])) ?></span> Kg</div>
              <input type="number" step="any" min="0" max="<?= h($l['pending']) ?>" class="form-control" name="recvQty[<?= h($l['materialId']) ?>]" value="<?= h($l['pending']) ?>" placeholder="0">
            </div>
            <?php endforeach; ?>
            <div style="font-size:11px;color:var(--pp-stone-500);margin-top:3px;">Each item's received quantity is recorded separately against its own material. Stock in Inventory is updated when you later click Store Inventory.</div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIPT DATE *</label>
              <input type="date" class="form-control" name="date" value="<?= h(today()) ?>" required>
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

<script>
(function () {
  var modal = document.getElementById('receivePoModal');
  var openBtn1 = document.getElementById('openReceiveModalBtn');
  var openBtn2 = document.getElementById('openReceiveModalBtn2');
  var closeBtn = document.getElementById('closeReceiveModalBtn');
  var cancelBtn = document.getElementById('cancelReceiveModalBtn');

  function openM() { if (modal) modal.style.display = 'flex'; }
  function closeM() { if (modal) modal.style.display = 'none'; }

  if (openBtn1) openBtn1.addEventListener('click', openM);
  if (openBtn2) openBtn2.addEventListener('click', openM);
  if (closeBtn) closeBtn.addEventListener('click', closeM);
  if (cancelBtn) cancelBtn.addEventListener('click', closeM);
  if (modal) {
    modal.addEventListener('click', function (e) {
      if (e.target === modal) closeM();
    });
  }

  var receiveForm = document.getElementById('receivePoForm');
  if (receiveForm) {
    receiveForm.addEventListener('submit', function (e) {
      var hasQty = Array.prototype.some.call(receiveForm.querySelectorAll('input[name^="recvQty"]'), function (inp) {
        return (parseFloat(inp.value) || 0) > 0;
      });
      if (!hasQty) {
        e.preventDefault();
        alert('Enter a received quantity for at least one item.');
      }
    });
  }
})();
</script>
<?php layout_end();
