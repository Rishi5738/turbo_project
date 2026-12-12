<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();
$all = billing_debtors();

// Each customer's own unbilled Sale Order value (orders placed but not yet invoiced, net of any
// advance received) - not part of customer.outstanding, which is only kept in sync with invoices,
// not raw Sale Orders. See sales_so_uninvoiced_balance() for how double-counting with an order's own
// invoice (already inside Outstanding Amount) is avoided.
$soBalanceByCustomer = [];
foreach (db_scoped('saleOrders') as $so) {
    $bal = sales_so_uninvoiced_balance($so);
    if ($bal <= 0.005) continue;
    $cid = $so['customerId'] ?? '';
    if ($cid === '') continue;
    $soBalanceByCustomer[$cid] = ($soBalanceByCustomer[$cid] ?? 0) + $bal;
}

$seenIds = [];
foreach ($all as &$c) {
    $c['soBalance'] = round($soBalanceByCustomer[$c['id']] ?? 0, 2);
    $c['totalDue'] = round(($c['outstanding'] ?? 0) + $c['soBalance'], 2);
    $seenIds[$c['id']] = true;
}
unset($c);
// Customers with no invoice-based Outstanding yet, but with an unbilled Sale Order balance, still
// belong on this page - otherwise their pending Sale Order value would be invisible here.
foreach ($soBalanceByCustomer as $custId => $bal) {
    if (isset($seenIds[$custId]) || $bal <= 0.005) continue;
    $cust = db_find('customers', $custId);
    if (!$cust) continue;
    $cust['soBalance'] = round($bal, 2);
    $cust['totalDue'] = $cust['soBalance'];
    $all[] = $cust;
}
usort($all, fn($a, $b) => $b['totalDue'] <=> $a['totalDue']);

$total = 0;
foreach ($all as $c) $total += $c['totalDue'];

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $c) {
        $rows[] = [
            $c['id'] ?? '',
            $c['name'] ?? '',
            $c['contactPerson'] ?? '',
            $c['phone'] ?? '',
            $c['email'] ?? '',
            $c['gstin'] ?? '',
            $c['city'] ?? '',
            $c['state'] ?? '',
            $c['creditLimit'] ?? 0,
            $c['creditPeriod'] ?? 0,
            $c['outstanding'] ?? 0,
            $c['soBalance'] ?? 0,
            $c['totalDue'] ?? 0,
            str_replace('—', '-', billing_last_payment_text($c['id'])),
            billing_last_reminder_text($c['id'])
        ];
    }
    csv_download($co['code'] . '_Outstanding.csv', [
        'Customer ID', 'Customer Name', 'Contact Person', 'Phone', 'Email',
        'GSTIN', 'City', 'State', 'Credit Limit (₹)', 'Credit Period (Days)',
        'Outstanding Amount (₹)', 'Balance Amount (₹)', 'Total Due (₹)', 'Last Payment', 'Last Reminder'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $c) $rows[] = [$i + 1, h($c['name'] ?: '-'), h(($c['gstin'] ?? '') ?: '-'), h(inr($c['outstanding'] ?? 0)), h(inr($c['soBalance'] ?? 0)), '<span style="color:#dc2626;font-weight:700">' . h(inr($c['totalDue'] ?? 0)) . '</span>', h(str_replace('—', '-', billing_last_payment_text($c['id'])))];
    print_document('Outstanding Receivables', ['#', 'Customer', 'GSTIN', 'Outstanding Amount', 'Balance Amount', 'Total Due', 'Last Payment'], $rows);
}

// ---- Search filter ----
$q = trim((string)get('q', ''));
$filtered = $q === '' ? $all : array_values(array_filter($all, function ($c) use ($q) {
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($c['name'] ?? '') . ' ' . ($c['gstin'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered);
layout_start('outstanding');
?>
    <div class="page-head"><div><h3>Outstanding</h3><div class="desc"><?= h($co['name']) ?> &middot; customer-wise pending receivables</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>
    <div class="kpi-row"><div class="kpi-card red"><div class="lbl">Total Outstanding</div><div class="val"><?= h(inr($total)) ?></div><div class="sub">across <?= count($all) ?> customers &middot; includes unbilled Sale Order balance</div></div></div>
    <?= filter_bar_html('Search by customer or GSTIN…', []) ?>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th style="width:26%">Customer</th><th style="width:18%">GSTIN</th><th style="width:15%;text-align:right">Outstanding Amount</th><th style="width:15%;text-align:right">Balance Amount</th><th style="width:15%;text-align:right">Total Due</th><th style="width:16%">Last Payment</th></tr></thead>
      <tbody>
<?php foreach ($p['rows'] as $i => $c): ?>
        <tr><td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td><td><?= h($c['name']) ?></td><td class="mono"><?= h($c['gstin'] ?? '') ?></td><td class="mono" style="text-align:right"><?= h(inr($c['outstanding'] ?? 0)) ?></td><td class="mono" style="text-align:right"><?= h(inr($c['soBalance'] ?? 0)) ?></td><td class="mono" style="text-align:right;color:var(--pp-red);font-weight:800"><?= h(inr($c['totalDue'] ?? 0)) ?></td><td><?= h(billing_last_payment_text($c['id'])) ?></td></tr>
<?php endforeach; if (!$p['rows']): ?>
        <tr><td colspan="7"><?= empty_state($q !== '' ? 'No customers match your search' : 'No outstanding dues', 'fa-check-circle') ?></td></tr>
<?php endif; ?>
      </tbody>
    </table>
    <?= pager_html($p) ?>
    </div>
<?php layout_end();
