<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // stock_stream_attachment()/stock_file_size_label() for the Payment Proof
require_login();

$payId = get('id') ?: get('paymentDetailId');
$p = billing_require('paymentReceipts', $payId, 'payments');
$proofFiles = billing_proof_files($p);

if (get('proof') === '1' && ctype_digit(get('proofIdx', '0'))) {
    $pf = $proofFiles[(int)get('proofIdx', '0')] ?? null;
    if ($pf) stock_stream_attachment($pf, get('mode') === 'preview');
}
if (get('export') === 'preview') billing_payment_receipt_print_preview($p, get('autoprint') !== '0');
if (get('export') === 'print') billing_payment_receipt_print($p);

$backUrl = url(billing_back_view('dashboard'));
$cust = billing_customer($p['customerId'] ?? null);
$inv = db_find('invoices', $p['invoiceId'] ?? '');

$grossAmt = billing_money($p['amount'] ?? 0);
$tdsPercent = (float)($p['tdsPercent'] ?? 0);
$tdsAmt = isset($p['tdsAmount']) ? billing_money($p['tdsAmount']) : billing_tds_amount($grossAmt, $tdsPercent);
$receivedAmt = isset($p['receivedAmount']) ? billing_money($p['receivedAmount']) : billing_money($grossAmt - $tdsAmt);
$invoiceAmt = $inv ? billing_payable($inv) : $grossAmt;
$balanceAfter = $inv ? billing_money(billing_payable($inv) - ($inv['paidAmount'] ?? 0))
    : ($cust ? billing_money($cust['outstanding'] ?? 0) : 0);

layout_start('payments');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h($backUrl) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Payment Receipt</h3><div class="desc"><?= h($p['id']) ?></div></div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('paymentdetail', ['id' => $p['id'], 'export' => 'preview'])) ?>" target="_blank" style="text-decoration:none"><i class="fa-solid fa-print me-1"></i>Print</a>
        <a class="btn btn-pp" href="<?= h(url('paymentdetail', ['id' => $p['id'], 'export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1"></i>Download PDF</a>
      </div>
    </div>
    <div class="card-pp">
    <div class="row g-3" style="font-size:13px">
      <div class="col-6"><b>Receipt No.:</b> <span class="mono"><?= h($p['id']) ?></span></div>
      <div class="col-6"><b>Date:</b> <?= h(fmt_date($p['date'] ?? '')) ?></div>
      <div class="col-6"><b>Customer:</b> <?= h($cust ? $cust['name'] : '-') ?></div>
      <div class="col-6"><b>Invoice:</b> <span class="mono"><?= h(($p['invoiceId'] ?? '') ?: '-') ?></span> <?= $inv ? '&middot; Total ' . h(inr($inv['total'] ?? 0)) : '' ?></div>
      <div class="col-6"><b>Invoice Amount:</b> <span class="mono"><?= h(inr($invoiceAmt)) ?></span></div>
      <div class="col-6"><b>Amount Settled:</b> <span class="mono" style="color:var(--pp-green);font-weight:700"><?= h(inr($grossAmt)) ?></span></div>
      <div class="col-6"><b>TDS Percentage:</b> <span class="mono"><?= h(number_format($tdsPercent, 2)) ?>%</span></div>
      <div class="col-6"><b>TDS Amount:</b> <span class="mono" style="color:var(--pp-red)"><?= h(inr($tdsAmt)) ?></span></div>
      <div class="col-6"><b>Amount Received:</b> <span class="mono" style="color:var(--pp-green);font-weight:700"><?= h(inr($receivedAmt)) ?></span></div>
      <div class="col-6"><b>Balance Outstanding:</b> <span class="mono"><?= h(inr($balanceAfter)) ?></span></div>
      <div class="col-6"><b>Mode:</b> <span class="badge-pp badge-blue"><?= h($p['mode'] ?? '') ?></span></div>
      <div class="col-6"><b>Reference No.:</b> <?= h(($p['refNo'] ?? '') ?: '-') ?></div>
    </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-file-invoice"></i> Payment Proof</h6>
<?php if ($proofFiles): foreach ($proofFiles as $idx => $pf): $pvU = url('paymentdetail', ['id' => $p['id'], 'proof' => 1, 'proofIdx' => $idx, 'mode' => 'preview']); $dlU = url('paymentdetail', ['id' => $p['id'], 'proof' => 1, 'proofIdx' => $idx, 'mode' => 'download']); ?>
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 py-1" style="font-size:12.8px;border-bottom:1px solid var(--pp-stone-100)">
        <div><i class="fa-solid fa-file-invoice me-2" style="color:var(--pp-stone-400)"></i><strong><?= h($pf['name'] ?? '') ?></strong> <span style="color:var(--pp-stone-400)">(<?= h(stock_file_size_label($pf['size'] ?? 0)) ?>)</span></div>
        <div>
          <a class="btn-soft me-1" href="<?= h($pvU) ?>" data-preview="<?= h($pvU) ?>" data-download="<?= h($dlU) ?>" data-name="<?= h($pf['name'] ?? '') ?>" style="text-decoration:none"><i class="fa-solid fa-eye me-1"></i>Preview</a>
          <a class="btn-soft" href="<?= h($dlU) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1"></i>Download</a>
        </div>
      </div>
<?php endforeach; else: ?>
      <div class="empty-state"><i class="fa-solid fa-inbox"></i>No payment proof uploaded yet</div>
<?php endif; ?>
    </div>
<?php layout_end();
