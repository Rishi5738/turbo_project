<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_login();

$co = current_company();
$custId = sales_param(['id', 'custId']);
$c = sales_find_scoped('customers', $custId);
if (!$c) {
    flash_error('Customer not found.');
    redirect(url('customers'));
}

$pays = db_where('paymentReceipts', 'customerId', $c['id']);
usort($pays, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
$totalPaid = sum_by($pays, 'amount');
$modeTotals = [];
foreach ($pays as $p) {
    $mode = ($p['mode'] ?? '') ?: 'Other';
    $modeTotals[$mode] = ($modeTotals[$mode] ?? 0) + (float)($p['amount'] ?? 0);
}
$payPg = paginate($pays, 20);

if (get('export') === 'print') {
    $rows = [];
    foreach ($pays as $i => $p) {
        $inv = !empty($p['invoiceId']) ? db_find('invoices', $p['invoiceId']) : null;
        $rows[] = [
            h($i + 1),
            h($p['id']),
            h(fmt_date($p['date'] ?? '')),
            h($inv ? (($inv['billNo'] ?? '') ?: $inv['id']) : '-'),
            '<span style="color:#16a34a;font-weight:700">' . h(inr($p['amount'] ?? 0)) . '</span>',
            h(($p['mode'] ?? '') ?: '-'),
            h(($p['refNo'] ?? '') ?: '-'),
        ];
    }
    if ($pays) $rows[] = ['', '<strong>Total</strong>', '', '', '<strong>' . h(inr($totalPaid)) . '</strong>', '', ''];
    print_document('Payment Detail — ' . ($c['name'] ?? ''), ['#', 'Receipt No.', 'Date', 'Against Invoice', 'Amount', 'Mode', 'Reference No.'], $rows);
}

layout_start('customers');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" href="<?= h(url('customers')) ?>" title="Back to Customers" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Payment Detail</h3><div class="desc"><?= h($c['name'] ?? 'Customer') ?></div></div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('customeroutstanding', ['id' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-triangle-exclamation me-1"></i>Pending Payment</a>
        <a class="btn-soft" href="<?= h(url('customerdetail', ['id' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-address-card me-1"></i>Customer 360</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card-v2 green">
        <div class="kpi-top"><span class="kpi-icon green"><i class="fa-solid fa-money-check-dollar"></i></span><span class="lbl">Total Paid</span></div>
        <div class="val"><?= h(inr($totalPaid)) ?></div><div class="sub"><?= count($pays) ?> payment<?= count($pays) === 1 ? '' : 's' ?></div>
      </div>
      <?php foreach ($modeTotals as $mode => $amt): ?>
      <div class="kpi-card-v2 blue">
        <div class="kpi-top"><span class="kpi-icon blue"><i class="fa-solid fa-wallet"></i></span><span class="lbl"><?= h($mode) ?></span></div>
        <div class="val"><?= h(inr($amt)) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-money-check-dollar"></i> Payment History</h6>
      <?php if ($pays): ?>
      <table class="pp-table">
        <thead><tr>
          <th style="width:4%">S.No</th><th>Receipt No.</th><th>Date</th><th>Against Invoice</th>
          <th style="text-align:right">Amount</th><th>Mode</th><th>Reference No.</th><th style="text-align:right">View</th>
        </tr></thead>
        <tbody>
        <?php foreach ($payPg['rows'] as $i => $p): $i += $payPg['start'];
            $inv = !empty($p['invoiceId']) ? db_find('invoices', $p['invoiceId']) : null;
            $u = url('paymentdetail', ['paymentDetailId' => $p['id'], 'detailBackView' => 'customerpaymentdetail', 'custId' => $c['id']]);
        ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td>
            <td class="mono"><a href="<?= h($u) ?>" style="color:inherit;text-decoration:none;font-weight:700"><?= h($p['id']) ?></a></td>
            <td><?= h(fmt_date($p['date'] ?? '')) ?></td>
            <td class="mono"><?= $inv ? h(($inv['billNo'] ?? '') ?: $inv['id']) : '-' ?></td>
            <td class="mono" style="text-align:right;color:var(--pp-green);font-weight:700"><?= h(inr($p['amount'] ?? 0)) ?></td>
            <td><span class="badge-pp badge-blue"><?= h(($p['mode'] ?? '') ?: '-') ?></span></td>
            <td class="mono"><?= h(($p['refNo'] ?? '') ?: '-') ?></td>
            <td style="white-space:nowrap;text-align:right"><a class="icon-btn" href="<?= h($u) ?>" title="View" style="text-decoration:none"><i class="fa-solid fa-eye"></i></a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr style="background:var(--pp-stone-50);font-weight:700;border-top:2px solid var(--pp-stone-200)">
            <td colspan="4" style="text-align:right;padding:10px 14px">Total Paid:</td>
            <td class="mono" style="text-align:right;color:var(--pp-green);font-weight:800;font-size:12.5px;padding:10px 14px"><?= h(inr($totalPaid)) ?></td>
            <td colspan="3"></td>
          </tr>
        </tfoot>
      </table>
      <?= pager_html($payPg) ?>
      <?php else: ?>
      <div class="empty-state" style="padding:48px 20px">
        <i class="fa-solid fa-inbox" style="font-size:32px;margin-bottom:12px;display:block"></i>
        <div style="font-size:15px;font-weight:700;color:#1C1917">No Payments Recorded</div>
        <div style="font-size:12px;color:var(--pp-stone-500);margin-top:4px">This customer has no payment history yet.</div>
      </div>
      <?php endif; ?>
    </div>
<?php layout_end();
