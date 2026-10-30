<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_login();

// Resolve invoice ID: prioritize invoiceDetailId or invoiceId over generic id (which could be a customerId or saleOrderId from a previous view)
$id = '';
$candidates = array_values(array_filter([get('invoiceDetailId'), get('invoiceId'), get('id')]));
foreach ($candidates as $cand) {
    if (db_find('invoices', $cand)) {
        $id = $cand;
        break;
    }
}
if (!$id && !empty($candidates)) {
    // Check if any candidate matches a billNo
    foreach ($candidates as $cand) {
        foreach (db_scoped('invoices') as $row) {
            if (($row['billNo'] ?? '') === $cand) {
                $id = $row['id'];
                break 2;
            }
        }
    }
}
if (!$id && !empty($candidates)) {
    $id = $candidates[0];
}

$inv = billing_require('invoices', (string)$id, 'invoices');

if (get('export') === 'print') billing_invoice_print($inv);
if (get('export') === 'preview') billing_invoice_print_preview($inv, get('autoprint') !== '0');

$back = billing_back_view('invoices');
$backUrl = url($back);
if ($back === 'customeroutstanding') {
    $backUrl = url('customeroutstanding', ['id' => $inv['customerId'] ?? get('custId') ?? get('id')]);
} elseif ($back === 'customerdetail') {
    $backUrl = url('customerdetail', ['id' => $inv['customerId'] ?? get('customerDetailId')]);
} elseif ($back === 'saleorderdetail') {
    $backUrl = url('saleorderdetail', ['id' => $inv['soId'] ?? get('saleOrderDetailId')]);
}
$co = company($inv['companyId'] ?? null) ?: current_company();
$cust = billing_customer($inv['customerId'] ?? null);
$status = $inv['status'] ?? 'unpaid';
$total = $inv['total'] ?? 0; $paid = $inv['paidAmount'] ?? 0;
$materialAmount = (float)($inv['materialAmount'] ?? 0);
$payable = billing_payable($inv);
$balanceDue = $payable - $paid;
layout_start('invoices');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h($backUrl) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
          <h3>Invoice — <?= h(($inv['billNo'] ?? '') ?: $inv['id']) ?></h3>
          <div class="desc"><?= h(fmt_date($inv['date'] ?? '')) ?> &middot; <?= h($co['name']) ?> &middot; Customer: <?= h($cust ? $cust['name'] : '-') ?></div>
        </div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('editbillnoform', ['editBillNoInvId' => $inv['id'], 'invoiceDetailId' => $inv['id'], 'detailBackView' => $back])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit Bill No.</a>
        <a class="btn-soft" href="<?= h(url('invoicedetail', ['id' => $inv['id'], 'export' => 'preview'])) ?>" target="_blank" style="text-decoration:none"><i class="fa-solid fa-print me-1"></i>Print</a>
        <a class="btn btn-pp" href="<?= h(url('invoicedetail', ['id' => $inv['id'], 'export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1"></i>Download PDF</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card purple"><div class="lbl">Total Invoice Value</div><div class="val"><?= h(inr($total)) ?></div><div class="sub">incl. GST <?= h(inr($inv['gst'] ?? 0)) ?></div></div>
      <?php if ($materialAmount > 0): ?>
      <div class="kpi-card amber"><div class="lbl">Payable Amount</div><div class="val"><?= h(inr($payable)) ?></div><div class="sub">after ₹<?= h(inr($materialAmount)) ?> material cost credit</div></div>
      <?php endif; ?>
      <div class="kpi-card green"><div class="lbl">Paid Amount</div><div class="val"><?= h(inr($paid)) ?></div><div class="sub">received so far</div></div>
      <div class="kpi-card <?= $balanceDue > 0 ? 'red' : 'green' ?>"><div class="lbl">Balance Due</div><div class="val"><?= h(inr($balanceDue)) ?></div><div class="sub"><?= $balanceDue > 0 ? 'payment pending' : 'fully settled' ?></div></div>
      <div class="kpi-card blue"><div class="lbl">Invoice Status</div><div class="val" style="font-size:18px"><span class="badge-pp <?= h(billing_status_badge($status)) ?>"><?= h(billing_status_label($status)) ?></span></div><div class="sub">SO Ref: <?= h(($inv['soId'] ?? '') ?: '-') ?></div></div>
    </div>
    <div class="card-pp"><?= billing_invoice_html($inv) ?></div>
<?php layout_end();
