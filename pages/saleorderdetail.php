<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_stream_attachment()/stock_file_size_label() for the Sale Order Bill
require_once __DIR__ . '/../includes/modules/purchasing.php'; // ms_line_items() for the Material Supply card
require_login();

$co = current_company();
$soId = sales_param(['id', 'saleOrderDetailId']);
$s = sales_find_scoped('saleOrders', $soId);
if (!$s) {
    flash_error('Sale order not found.');
    redirect(url('saleorders'));
}
$cust = sales_customer($s['customerId'] ?? '');
$billCopies = sales_bill_copies($s);

// Sale Order Bill preview / download handler - shows only the bill(s) (or a clear "no attachment"
// message), never the rest of the Sale Order's details, so "View" from Customer 360 stays focused.
if (get('bill') === '1' && get('billIdx', '') !== '' && ctype_digit(get('billIdx', '0'))) {
    // A specific bill was requested (billIdx given) - stream that one file directly, same as before.
    $bc = $billCopies[(int)get('billIdx', '0')] ?? null;
    if ($bc) stock_stream_attachment($bc, get('mode') === 'preview');
    layout_start('saleorders');
    ?>
    <div class="page-head"><div><h3>Sale Order Bill</h3><div class="desc"><?= h($s['id']) ?></div></div></div>
    <div class="card-pp">
      <?= empty_state('There is no attachment in this Sale Order bill.') ?>
    </div>
    <?php
    layout_end();
    exit;
}
if (get('bill') === '1') {
    // No specific billIdx given - a Sale Order can have multiple uploaded bills (one, two, three...),
    // so list every one of them here with its own View/Download link, instead of only ever opening
    // the first (billIdx=0).
    layout_start('saleorders');
    ?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" href="<?= h(url('saleorderdetail', ['id' => $s['id']])) ?>" title="Back" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Sale Order Bills</h3><div class="desc"><?= h($s['id']) ?></div></div>
      </div>
    </div>
    <div class="card-pp">
      <?php if ($billCopies): ?>
        <?php foreach ($billCopies as $idx => $bc):
            $viewU = url('saleorderdetail', ['id' => $s['id'], 'bill' => 1, 'billIdx' => $idx, 'mode' => 'preview']);
            $dlU = url('saleorderdetail', ['id' => $s['id'], 'bill' => 1, 'billIdx' => $idx, 'mode' => 'download']);
        ?>
        <div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">
          <div style="font-size:13px"><i class="fa-solid fa-file-invoice me-2" style="color:var(--pp-stone-400)"></i>Bill <?= $idx + 1 ?> &mdash; <?= h($bc['name'] ?? '') ?> <span style="color:var(--pp-stone-400)">(<?= h(stock_file_size_label($bc['size'] ?? 0)) ?>)</span></div>
          <div class="d-flex gap-2">
            <a class="btn-soft" href="<?= h($viewU) ?>" style="text-decoration:none"><i class="fa-solid fa-eye me-1"></i>View</a>
            <a class="btn-soft" href="<?= h($dlU) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1"></i>Download</a>
          </div>
        </div>
        <?php endforeach; ?>
      <?php else: ?>
        <?= empty_state('There is no attachment in this Sale Order bill.') ?>
      <?php endif; ?>
    </div>
    <?php
    layout_end();
    exit;
}

// Sales Order PDF (downloadSalesOrderPDF)
if (get('export') === 'print') {
    $c = company($s['companyId'] ?? '') ?: $co;
    print_document('Sale Order ' . $s['id'], [], [], sales_so_print_html($s, $cust), $c);
}

$invs = db_where('invoices', 'soId', $s['id']);
$pays = sales_payments_for_so($s['id']);
$qty = sales_num($s['qty'] ?? 0);
$orderValue = sales_subtotal($s);
$soLines = sales_line_items($s);
$invoicedQty = sum_by($invs, 'qty');
$invoicedValue = sum_by($invs, 'total');
$balanceQty = max(0, $qty - $invoicedQty);
$paidValue = sum_by($pays, 'amount');

$jc = null;
$pb = null;
if (($co['type'] ?? '') === 'forging') {
    foreach (db_all('jobCards') as $j) if (($j['soId'] ?? null) === $s['id']) { $jc = $j; break; }
}
if (($co['type'] ?? '') === 'plastic') {
    foreach (db_all('plasticBatches') as $b) if (($b['soId'] ?? null) === $s['id']) { $pb = $b; break; }
}
$status = $s['status'] ?? '';

layout_start('saleorders');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" href="<?= h(url('saleorders')) ?>" title="Back" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Sale Order</h3><div class="desc"><?= h($s['id']) ?></div></div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('saleorderdetail', ['id' => $s['id'], 'export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>
    <div class="card-pp">
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
          <h5 style="font-weight:800;margin-bottom:8px;display:flex;align-items:center;flex-wrap:wrap;gap:8px">
            <?= h($s['id']) ?>
            <span class="badge-pp <?= ($s['priority'] ?? '') === 'high' ? 'badge-red' : 'badge-stone' ?>"><?= h(strtoupper(($s['priority'] ?? '') ?: 'medium')) ?> PRIORITY</span>
            <?= sales_so_status_badge($s) ?>
          </h5>
          <div style="font-size:12.5px;color:var(--pp-stone-500);display:flex;align-items:center;flex-wrap:wrap;gap:6px">
            <span>Customer:</span>
            <a class="icon-btn" style="width:auto;padding:2px 8px;display:inline-flex;text-decoration:none" href="<?= h(url('customerdetail', ['customerDetailId' => $cust['id'] ?? ''])) ?>"><?= h($cust['name'] ?? '-') ?> <i class="fa-solid fa-up-right-from-square ms-1" style="font-size:9px"></i></a>
            <?php if (!empty($s['clientPO'])): ?><span>&middot; Client PO: <span class="mono"><?= h($s['clientPO']) ?></span></span><?php endif; ?>
          </div>
        </div>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card-v2 blue">
        <div class="kpi-top"><span class="kpi-icon blue"><i class="fa-solid fa-boxes-stacked"></i></span><span class="lbl">Order Qty / Value</span></div>
        <div class="val"><?= h($s['qty'] ?? 0) ?> pcs</div><div class="sub"><?= h(inr($orderValue)) ?></div>
      </div>
      <div class="kpi-card-v2 orange">
        <div class="kpi-top"><span class="kpi-icon orange"><i class="fa-solid fa-file-invoice"></i></span><span class="lbl">Invoiced</span></div>
        <div class="val"><?= h(indian_number($invoicedQty, 2)) ?> pcs</div><div class="sub"><?= h(inr($invoicedValue)) ?></div>
      </div>
      <div class="kpi-card-v2 amber">
        <div class="kpi-top"><span class="kpi-icon amber"><i class="fa-solid fa-scale-balanced"></i></span><span class="lbl">Balance Qty</span></div>
        <div class="val"><?= h(indian_number($balanceQty, 2)) ?> pcs</div>
      </div>
      <div class="kpi-card-v2 green">
        <div class="kpi-top"><span class="kpi-icon green"><i class="fa-solid fa-money-check-dollar"></i></span><span class="lbl">Payment Received</span></div>
        <div class="val"><?= h(inr($paidValue)) ?></div>
      </div>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-list"></i> Line Items</h6>
      <table class="pp-table"><thead><tr><th>Item</th><th>HSN</th><th>Revision No.</th><th>Drawing No.</th><th>Client PO No.</th><th style="text-align:right">Qty / Unit</th><th style="text-align:right">Rate</th><th style="text-align:right">GST %</th><th style="text-align:right">GST Amt</th><th style="text-align:right">Amount</th></tr></thead><tbody>
        <?php $soLineItemsTotal = 0.0; foreach ($soLines as $l):
            if (($l['type'] ?? 'company') === 'customer') continue; // Customer-type (job-work material supply) lines aren't a sold item - shown in the Material Supply module instead
            $lineGstPct = sales_num($l['gstPct'] ?? 0);
            $lineTaxable = sales_num($l['qty'] ?? 0) * sales_num($l['rate'] ?? 0);
            $lineGstAmt = round($lineTaxable * $lineGstPct / 100, 2);
            $lineAmt = $lineTaxable + $lineGstAmt; // rate x qty, inclusive of this line's own GST %
            $soLineItemsTotal += $lineAmt;
        ?>
        <tr><td><?= h($l['item'] ?? '') ?></td><td class="mono"><?= h(($l['hsn'] ?? '') ?: '-') ?></td><td><?= h(($l['revisionNo'] ?? '') ?: '-') ?></td><td><?= h(($l['drawingNo'] ?? '') ?: '-') ?></td><td class="mono"><?= h(($l['clientPO'] ?? '') ?: '-') ?></td>
          <td class="mono" style="text-align:right"><?= h($l['qty'] ?? 0) ?><?php if (!empty($l['unit'])): ?> <?= h($l['unit']) ?><?php endif; ?></td><td class="mono" style="text-align:right"><?= h(inr($l['rate'] ?? 0)) ?></td>
          <td class="mono" style="text-align:right"><?= h($lineGstPct) ?>%</td>
          <td class="mono" style="text-align:right"><?= h(inr($lineGstAmt)) ?></td>
          <td class="mono" style="text-align:right"><?= h(inr($lineAmt)) ?></td></tr>
        <?php endforeach; ?>
        <tr class="hsn-total-row" style="font-weight:700"><td colspan="9" style="text-align:right">Total (incl. GST)</td><td class="mono" style="text-align:right"><?= h(inr($soLineItemsTotal)) ?></td></tr>
      </tbody></table>
    </div>
<?php
$soCustomerMaterials = array_values(array_filter($soLines, fn($l) => ($l['type'] ?? 'company') === 'customer'));
if ($soCustomerMaterials):
?>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-dolly"></i> Customer Supplied Materials <span style="font-weight:400;color:var(--pp-stone-500);font-size:11.5px">(job-work - not billed on this order)</span></h6>
      <table class="pp-table"><thead><tr><th>Material</th><th>Unit</th><th style="text-align:right">Qty</th><th style="text-align:right">Cost / Unit</th><th style="text-align:right">Amount</th></tr></thead><tbody>
        <?php $soCustomerMaterialCost = 0.0; foreach ($soCustomerMaterials as $l):
            $cmQty = sales_num($l['qty'] ?? 0);
            $cmCost = sales_num($l['cost'] ?? 0);
            $cmAmt = $cmQty * $cmCost;
            $soCustomerMaterialCost += $cmAmt;
        ?>
        <tr><td><?= h($l['material'] ?? '') ?></td><td class="mono"><?= h(($l['unit'] ?? '') ?: '-') ?></td>
          <td class="mono" style="text-align:right"><?= h($cmQty) ?></td><td class="mono" style="text-align:right"><?= $cmCost > 0 ? h(inr($cmCost)) : '-' ?></td>
          <td class="mono" style="text-align:right"><?= $cmAmt > 0 ? h(inr($cmAmt)) : '-' ?></td></tr>
        <?php endforeach; ?>
        <?php if ($soCustomerMaterialCost > 0): ?>
        <tr class="hsn-total-row" style="font-weight:700"><td colspan="4" style="text-align:right">Material Cost</td><td class="mono" style="text-align:right"><?= h(inr($soCustomerMaterialCost)) ?></td></tr>
        <?php endif; ?>
      </tbody></table>
    </div>
<?php endif; ?>
<?php
$soMaterialSupply = null;
foreach (db_scoped('materialSupplies') as $msRow) {
    if (($msRow['soId'] ?? '') === $s['id']) { $soMaterialSupply = $msRow; break; }
}
$soMsLines = $soMaterialSupply ? ms_line_items($soMaterialSupply) : [];
$soMsUrl = $soMaterialSupply
    ? url('materialsupplyform', ['id' => $soMaterialSupply['id'], 'detailBackView' => 'saleorderdetail'])
    : url('materialsupplyform', ['soId' => $s['id'], 'detailBackView' => 'saleorderdetail']);
?>
    <div class="card-pp card-flush">
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2" style="padding:16px 20px 0">
        <h6 style="margin-bottom:0"><i class="fa-solid fa-dolly"></i> Material Supply <span style="font-weight:400;color:var(--pp-stone-500);font-size:11.5px">(job-work material received from the customer)</span></h6>
        <a class="btn-soft" href="<?= h($soMsUrl) ?>" style="text-decoration:none"><i class="fa-solid <?= $soMaterialSupply ? 'fa-pen' : 'fa-plus' ?> me-1"></i><?= $soMaterialSupply ? 'Edit' : 'Add' ?></a>
      </div>
      <?php if ($soMaterialSupply): ?>
      <div style="padding:10px 20px 16px;margin-bottom:4px;border-bottom:1px solid var(--pp-stone-100);font-size:12.5px;color:var(--pp-stone-500);display:flex;flex-direction:column;gap:4px">
        <div><span class="mono" style="font-weight:600;color:var(--pp-stone-700)"><?= h($soMaterialSupply['id']) ?></span> &middot; <?= h(fmt_date($soMaterialSupply['date'] ?? '')) ?></div>
        <?php if (!empty($soMaterialSupply['remarks'])): ?><div><b style="color:var(--pp-stone-600)">Remarks:</b> <?= h($soMaterialSupply['remarks']) ?></div><?php endif; ?>
      </div>
      <table class="pp-table"><thead><tr><th>Material</th><th style="text-align:right">Supply Qty</th><th>Unit</th></tr></thead><tbody>
        <?php foreach ($soMsLines as $l): ?>
        <tr><td><?= h($l['material'] ?? '') ?></td><td class="mono" style="text-align:right"><?= h($l['qty'] ?? 0) ?></td><td><?= h($l['unit'] ?? '') ?></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php else: ?>
      <div class="empty-state"><i class="fa-solid fa-inbox"></i>No material supply entry for this order yet</div>
      <?php endif; ?>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-circle-info"></i> Order Details</h6>
      <div class="row g-3" style="font-size:12.8px">
<?php
$due = $s['dueDate'] ?? '';
$daysToDue = ($due !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) ? (int)round((strtotime($due) - strtotime(today())) / 86400) : null;
$isDelivery15 = ($daysToDue !== null && $status !== 'completed' && $daysToDue <= 15 && $daysToDue >= 0);
?>
        <div class="col-6"><b>Order Date:</b> <?= h(fmt_date($s['orderDate'] ?? '')) ?></div>
        <div class="col-6"><b>Due Date:</b> <?= h(fmt_date($due)) ?> <?= $isDelivery15 ? '<span class="badge-pp badge-amber ms-1" title="Within 15 days of delivery date">15D ALERT</span>' : '' ?></div>
        <div class="col-6"><b>Payment Terms:</b> <?= h(($s['paymentTerms'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Delivery Terms:</b> <?= h(($s['deliveryTerms'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Advance Received:</b> <?= h(inr($s['advanceReceived'] ?? 0)) ?></div>
        <?php if (!empty($s['instructions'])): ?><div class="col-6"><b>Special Instructions:</b> <?= h($s['instructions']) ?></div><?php endif; ?>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-file-invoice"></i> Sale Order Bill</h6>
<?php if ($billCopies): foreach ($billCopies as $idx => $bc): $pvU = url('saleorderdetail', ['id' => $s['id'], 'bill' => 1, 'billIdx' => $idx, 'mode' => 'preview']); $dlU = url('saleorderdetail', ['id' => $s['id'], 'bill' => 1, 'billIdx' => $idx, 'mode' => 'download']); ?>
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 py-1" style="font-size:12.8px;border-bottom:1px solid var(--pp-stone-100)">
        <div><i class="fa-solid fa-file-invoice me-2" style="color:var(--pp-stone-400)"></i><strong><?= h($bc['name'] ?? '') ?></strong> <span style="color:var(--pp-stone-400)">(<?= h(stock_file_size_label($bc['size'] ?? 0)) ?>)</span></div>
        <div>
          <a class="btn-soft me-1" href="<?= h($pvU) ?>" data-preview="<?= h($pvU) ?>" data-download="<?= h($dlU) ?>" data-name="<?= h($bc['name'] ?? '') ?>" style="text-decoration:none"><i class="fa-solid fa-eye me-1"></i>Preview</a>
          <a class="btn-soft" href="<?= h($dlU) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1"></i>Download</a>
        </div>
      </div>
<?php endforeach; else: ?>
      <div class="empty-state"><i class="fa-solid fa-inbox"></i>No bill uploaded yet</div>
<?php endif; ?>
    </div>
    <?php if ($jc): ?><div class="card-pp"><h6><i class="fa-solid fa-diagram-project"></i> Linked Job Card — <?= h($jc['id']) ?></h6><?= sales_stage_track_html($jc) ?></div><?php endif; ?>
    <?php if ($pb): ?><div class="card-pp"><h6><i class="fa-solid fa-industry"></i> Linked Production Batch — <?= h($pb['id']) ?></h6><?= sales_pb_mini_list([$pb]) ?></div><?php endif; ?>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-file-invoice"></i> Invoices</h6>
      <?php if ($invs): ?><table class="pp-table"><thead><tr><th style="width:4%">S.No</th><th>Invoice No.</th><th>Date</th><th style="text-align:right">Total</th><th style="text-align:right">Paid</th><th>Status</th><th style="text-align:right">View</th></tr></thead><tbody>
        <?php foreach ($invs as $idx => $i): $u = url('invoicedetail', ['invoiceDetailId' => $i['id'], 'detailBackView' => 'saleorderdetail', 'saleOrderDetailId' => $s['id']]); ?>
        <tr><td class="mono" style="color:var(--pp-stone-400)"><?= $idx + 1 ?></td><td class="mono"><a href="<?= h($u) ?>" style="color:inherit;text-decoration:none"><?= h(($i['billNo'] ?? '') ?: $i['id']) ?></a></td><td><?= h(fmt_date($i['date'] ?? '')) ?></td><td class="mono" style="text-align:right"><?= h(inr($i['total'] ?? 0)) ?></td><td class="mono" style="text-align:right"><?= h(inr($i['paidAmount'] ?? 0)) ?></td>
          <td><?= sales_invoice_status_badge($i) ?></td>
          <td style="white-space:nowrap;text-align:right"><a class="icon-btn" href="<?= h($u) ?>" title="View" style="text-decoration:none"><i class="fa-solid fa-eye"></i></a></td></tr>
        <?php endforeach; ?>
      </tbody></table><?php else: ?><div class="empty-state"><i class="fa-solid fa-inbox"></i>No invoices generated for this order yet</div><?php endif; ?>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-money-check-dollar"></i> Payments Received</h6>
      <?php if ($pays): ?><table class="pp-table"><thead><tr><th style="width:4%">S.No</th><th>Receipt No.</th><th>Invoice</th><th style="text-align:right">Amount</th><th>Mode</th><th>Date</th><th style="text-align:right">View</th></tr></thead><tbody>
        <?php foreach ($pays as $i => $pp): $u = url('paymentdetail', ['paymentDetailId' => $pp['id'], 'detailBackView' => 'saleorderdetail', 'saleOrderDetailId' => $s['id']]); ?>
        <tr><td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td><td class="mono"><a href="<?= h($u) ?>" style="color:inherit;text-decoration:none"><?= h($pp['id']) ?></a></td><td class="mono"><?= h(($pp['invoiceId'] ?? '') ?: '-') ?></td><td class="mono" style="text-align:right;color:var(--pp-green);font-weight:700"><?= h(inr($pp['amount'] ?? 0)) ?></td><td><span class="badge-pp badge-blue"><?= h($pp['mode'] ?? '') ?></span></td><td><?= h(fmt_date($pp['date'] ?? '')) ?></td>
          <td style="white-space:nowrap;text-align:right"><a class="icon-btn" href="<?= h($u) ?>" title="View" style="text-decoration:none"><i class="fa-solid fa-eye"></i></a></td></tr>
        <?php endforeach; ?>
      </tbody></table><?php else: ?><div class="empty-state"><i class="fa-solid fa-inbox"></i>No payments received yet</div><?php endif; ?>
    </div>
<?php layout_end();
