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

// Fetch latest fresh data from the database
$invs = db_where('invoices', 'customerId', $c['id']);
$pays = db_where('paymentReceipts', 'customerId', $c['id']);
$totalInvoiced = sum_by($invs, 'total');
$totalPaid = sum_by($pays, 'amount');
$outstanding = (float)($c['outstanding'] ?? 0);
$closingBalance = (float)($c['closingBalance'] ?? 0);
$openingBalance = (float)($c['openingBalance'] ?? 0);

// Gather all pending dues: invoices, closing balance, and other outstanding balances
$items = [];

// 1. Invoices that still carry a balance due, latest first
$dueInvs = array_values(array_filter($invs, fn($i) => billing_payable($i) - (float)($i['paidAmount'] ?? 0) > 0.005));
usort($dueInvs, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

$invDueTotal = 0.0;
foreach ($dueInvs as $i) {
    $tot = billing_payable($i);
    $pd = (float)($i['paidAmount'] ?? 0);
    $bal = max(0.0, $tot - $pd);
    $invDueTotal += $bal;
    $items[] = [
        'type' => 'Invoice',
        'ref' => ($i['billNo'] ?? '') ?: $i['id'],
        'url' => url('invoicedetail', ['id' => $i['id'], 'invoiceDetailId' => $i['id'], 'detailBackView' => 'customeroutstanding', 'custId' => $c['id']]),
        'date' => $i['date'] ?? '',
        'total' => $tot,
        'paid' => $pd,
        'due' => $bal,
        'status' => (string)($i['status'] ?? 'unpaid'),
        'invoiceId' => $i['id'],
    ];
}

// 2. Closing Balance Due (if recorded on customer)
if ($closingBalance > 0.005) {
    $items[] = [
        'type' => 'Closing Balance',
        'ref' => 'Account Closing Balance',
        'url' => url('customerform', ['id' => $c['id']]),
        'date' => $c['createdDate'] ?? '',
        'total' => $closingBalance,
        'paid' => 0.0,
        'due' => $closingBalance,
        'status' => 'unpaid',
        'invoiceId' => null,
    ];
}

// 3. Direct / Opening Ledger Adjustment (if tracked outstanding exceeds invoices + closing balance)
$trackedDiff = $outstanding - ($invDueTotal + $closingBalance);
if ($trackedDiff > 0.5) {
    $items[] = [
        'type' => 'Opening Balance',
        'ref' => 'Opening / Direct Balance Adjustment',
        'url' => url('customerform', ['id' => $c['id']]),
        'date' => $c['createdDate'] ?? '',
        'total' => $trackedDiff,
        'paid' => 0.0,
        'due' => $trackedDiff,
        'status' => 'unpaid',
        'invoiceId' => null,
    ];
}

$itemsPg = paginate($items, 20);

// Print / PDF export
if (get('export') === 'print') {
    $rows = [];
    foreach ($items as $idx => $it) {
        $rows[] = [
            h($idx + 1),
            h($it['type']),
            h($it['ref']),
            h(!empty($it['date']) ? fmt_date($it['date']) : '-'),
            h(inr($it['total'])),
            h(inr($it['paid'])),
            '<span style="color:#dc2626;font-weight:700">' . h(inr($it['due'])) . '</span>',
            h(strtoupper(str_replace('-', ' ', (string)$it['status'])))
        ];
    }
    if ($items) {
        $rows[] = ['', '<strong>Total</strong>', '', '', '', '', '<strong>' . h(inr($outstanding)) . '</strong>', ''];
    }
    print_document('Outstanding Payments — ' . ($c['name'] ?? ''), ['#', 'Type', 'Reference', 'Date', 'Total', 'Paid', 'Balance Due', 'Status'], $rows);
}

layout_start('customers');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" href="<?= h(url('customers')) ?>" title="Back to Customers" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Outstanding Payment</h3><div class="desc"><?= h($c['name'] ?? 'Customer') ?></div></div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('customerdetail', ['id' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-address-card me-1"></i>Customer 360</a>
        <a class="btn-soft" href="<?= h(url('customerpaymentdetail', ['id' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-money-check-dollar me-1"></i>Payment Detail</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <?php if ($outstanding > 0.005): ?>
        <a class="btn btn-pp" href="<?= h(url('paymentform', array_filter(count($dueInvs) === 1 ? ['invoiceId' => $dueInvs[0]['id'], 'customerId' => $c['id'], 'amount' => billing_payable($dueInvs[0]) - (float)($dueInvs[0]['paidAmount'] ?? 0)] : ['customerId' => $c['id'], 'amount' => $outstanding]))) ?>" style="text-decoration:none"><i class="fa-solid fa-money-check-dollar me-1"></i>Record Payment</a>
        <?php endif; ?>
      </div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:8px;display:flex;align-items:center;gap:8px"><?= h($c['name'] ?? '') ?> <span class="badge-pp badge-stone"><?= h(($c['type'] ?? '') ?: 'Company') ?></span></h5>
      <div style="font-size:12.5px;color:var(--pp-stone-600);background:var(--pp-stone-50);border:1px solid var(--pp-stone-100);border-radius:var(--radius-sm);padding:8px 12px;width:100%;display:flex;flex-wrap:wrap;align-items:center;gap:10px">
        <?php
        $itemsMeta = array_values(array_filter([
            !empty($c['gstin']) ? 'GSTIN: <span class="mono">' . h($c['gstin']) . '</span>' : null,
            !empty($c['contactPerson']) ? h($c['contactPerson']) : null,
            !empty($c['phone']) ? h($c['phone']) : null,
            !empty($c['email']) ? h($c['email']) : null,
            !empty($c['city']) ? h($c['city']) : null,
        ]));
        foreach ($itemsMeta as $i => $item) {
            echo $i === 0 ? '<span>' . $item . '</span>' : '<span style="padding-left:10px;border-left:1px solid var(--pp-stone-200)">' . $item . '</span>';
        }
        ?>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card-v2 red">
        <div class="kpi-top"><span class="kpi-icon red"><i class="fa-solid fa-triangle-exclamation"></i></span><span class="lbl">Outstanding</span></div>
        <div class="val"><?= h(inr($outstanding)) ?></div><div class="sub"><?= count($items) ?> pending due<?= count($items) === 1 ? '' : 's' ?></div>
      </div>
      <div class="kpi-card-v2 orange">
        <div class="kpi-top"><span class="kpi-icon orange"><i class="fa-solid fa-scale-balanced"></i></span><span class="lbl">Closing Balance</span></div>
        <div class="val"><?= h(inr($closingBalance)) ?></div><div class="sub"><?= $closingBalance > 0 ? 'Recorded customer balance' : 'Zero balance' ?></div>
      </div>
      <div class="kpi-card-v2 blue">
        <div class="kpi-top"><span class="kpi-icon blue"><i class="fa-solid fa-file-invoice"></i></span><span class="lbl">Total Invoiced</span></div>
        <div class="val"><?= h(inr($totalInvoiced)) ?></div><div class="sub"><?= count($invs) ?> invoice<?= count($invs) === 1 ? '' : 's' ?></div>
      </div>
      <div class="kpi-card-v2 green">
        <div class="kpi-top"><span class="kpi-icon green"><i class="fa-solid fa-money-check-dollar"></i></span><span class="lbl">Total Paid</span></div>
        <div class="val"><?= h(inr($totalPaid)) ?></div><div class="sub"><?= count($pays) ?> payment<?= count($pays) === 1 ? '' : 's' ?></div>
      </div>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-file-invoice-dollar"></i> Pending &amp; Outstanding Amounts</h6>
      <?php if ($items): ?>
      <table class="pp-table">
        <thead>
          <tr>
            <th style="width:4%">S.No</th>
            <th style="width:14%">Type</th>
            <th>Reference / Detail</th>
            <th style="width:12%">Date</th>
            <th style="width:12%;text-align:right">Total</th>
            <th style="width:12%;text-align:right">Paid</th>
            <th style="width:14%;text-align:right">Balance Due</th>
            <th style="width:12%">Status</th>
            <th style="width:10%;text-align:right">Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($itemsPg['rows'] as $idx => $it): $idx += $itemsPg['start']; ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $idx + 1 ?></td>
            <td>
              <?php if ($it['type'] === 'Invoice'): ?>
                <span class="badge-pp badge-blue"><i class="fa-solid fa-file-invoice me-1"></i>Invoice</span>
              <?php elseif ($it['type'] === 'Closing Balance'): ?>
                <span class="badge-pp badge-orange"><i class="fa-solid fa-scale-balanced me-1"></i>Closing Balance</span>
              <?php else: ?>
                <span class="badge-pp badge-stone"><?= h($it['type']) ?></span>
              <?php endif; ?>
            </td>
            <td class="mono">
              <?php if (!empty($it['url']) && $it['type'] === 'Invoice'): ?>
                <a href="<?= h($it['url']) ?>" style="color:inherit;text-decoration:none;font-weight:700"><?= h($it['ref']) ?></a>
              <?php else: ?>
                <span style="font-weight:600"><?= h($it['ref']) ?></span>
              <?php endif; ?>
            </td>
            <td><?= !empty($it['date']) ? h(fmt_date($it['date'])) : '-' ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($it['total'])) ?></td>
            <td class="mono" style="text-align:right"><?= h(inr($it['paid'])) ?></td>
            <td class="mono" style="text-align:right;color:var(--pp-red);font-weight:700"><?= h(inr($it['due'])) ?></td>
            <td>
              <?php if ($it['type'] === 'Invoice'): ?>
                <?= sales_invoice_status_badge(['status' => $it['status']]) ?>
              <?php else: ?>
                <span class="badge-pp badge-red">Unpaid</span>
              <?php endif; ?>
            </td>
            <td style="white-space:nowrap;text-align:right">
              <?php
              $menuItems = [];
              if ($it['type'] === 'Invoice') {
                  $menuItems[] = ['label' => 'Record Payment', 'icon' => 'fa-money-check-dollar', 'href' => url('paymentform', ['invoiceId' => $it['invoiceId'], 'customerId' => $c['id'], 'amount' => $it['due']])];
                  $menuItems[] = ['label' => 'View Invoice', 'icon' => 'fa-eye', 'href' => $it['url']];
              } else {
                  $menuItems[] = ['label' => 'Record Payment', 'icon' => 'fa-money-check-dollar', 'href' => url('paymentform', ['target' => 'closing:' . $c['id'], 'customerId' => $c['id'], 'amount' => $it['due']])];
                  $menuItems[] = ['label' => 'Edit Balance', 'icon' => 'fa-pen', 'href' => $it['url']];
              }
              echo action_menu($menuItems);
              ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr style="background:var(--pp-stone-50);font-weight:700;border-top:2px solid var(--pp-stone-200)">
            <td colspan="6" style="text-align:right;padding:10px 14px">Total Outstanding:</td>
            <td class="mono" style="text-align:right;color:var(--pp-red);font-weight:800;font-size:12.5px;padding:10px 14px"><?= h(inr($outstanding)) ?></td>
            <td colspan="2"></td>
          </tr>
        </tfoot>
      </table>
      <?= pager_html($itemsPg) ?>
      <?php else: ?>
      <div class="empty-state" style="padding:48px 20px">
        <i class="fa-solid fa-circle-check" style="color:var(--pp-green);font-size:32px;margin-bottom:12px;display:block"></i>
        <div style="font-size:15px;font-weight:700;color:#1C1917">No Outstanding Payments</div>
        <div style="font-size:12px;color:var(--pp-stone-500);margin-top:4px">All customer dues, invoices, and closing balances are fully settled.</div>
      </div>
      <?php endif; ?>
    </div>
<?php layout_end();
