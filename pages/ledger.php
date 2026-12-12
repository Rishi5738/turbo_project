<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login();
require_once __DIR__ . '/../includes/modules/accounts.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/purchasing.php'; // purchasing_po_tax_totals() for the Ledger Totals view
require_once __DIR__ . '/../includes/modules/sales.php'; // sales_so_grand_total() for the Ledger Totals view
$c = current_company();
$heads = accounts_heads();
$entries = accounts_journal();
$customers = db_scoped('customers');
$tabsHtml = tabs_html([
    'summary' => 'Ledger Summary',
    'pnl' => 'Profit & Loss', 'netpayment' => 'Net Payment',
    'gstbilling' => 'GST Billing',
    'balances' => 'Opening Balance & Closing Balance',
], 'tab', $tab);

layout_start('ledger');
?>
    <div class="ledger-fixed" id="ledgerFixed">
    <div class="page-head">
      <div><h3>Accounts Ledger</h3><div class="desc"><?= h($c['name']) ?> &middot; Summary, Profit &amp; Loss, Net Payment, GST Billing</div></div>
    </div>
    <?= $tabsHtml ?>
    </div>
<?php if ($tab === 'pnl'):
    $netFor = function ($hd) use ($entries) {
        $dr = 0; $cr = 0;
        foreach ($entries as $j) if (($j['accountId'] ?? '') === $hd['id']) {
            if (($j['drCr'] ?? '') === 'debit') $dr += (float)$j['amount']; elseif (($j['drCr'] ?? '') === 'credit') $cr += (float)$j['amount'];
        }
        return $hd['type'] === 'income' ? $cr - $dr : $dr - $cr;
    };
    $incomeRows = []; $expenseRows = [];
    foreach ($heads as $hd) {
        if ($hd['type'] !== 'income' && $hd['type'] !== 'expense') continue;
        $amt = $netFor($hd);
        if (!$amt) continue;
        if ($hd['type'] === 'income') $incomeRows[] = ['name' => $hd['name'], 'amount' => $amt]; else $expenseRows[] = ['name' => $hd['name'], 'amount' => $amt];
    }
    $totalIncome = array_sum(array_column($incomeRows, 'amount'));
    $totalExpense = array_sum(array_column($expenseRows, 'amount'));
    $net = $totalIncome - $totalExpense; ?>
    <div class="kpi-row">
      <div class="kpi-card green"><div class="lbl">Total Income</div><div class="val"><?= h(inr($totalIncome)) ?></div></div>
      <div class="kpi-card red"><div class="lbl">Total Expense</div><div class="val"><?= h(inr($totalExpense)) ?></div></div>
      <div class="kpi-card <?= $net >= 0 ? 'blue' : 'amber' ?>"><div class="lbl"><?= $net >= 0 ? 'Net Profit' : 'Net Loss' ?></div><div class="val"><?= h(inr(abs($net))) ?></div></div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-arrow-trend-up"></i> Income</h6>
      <table class="pp-table"><tbody><?php foreach ($incomeRows as $r): ?><tr><td><?= h($r['name']) ?></td><td class="mono text-end"><?= h(inr($r['amount'])) ?></td></tr><?php endforeach;
      if (!$incomeRows): ?><tr><td><?= empty_state('No income entries yet') ?></td></tr><?php endif; ?></tbody></table>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-arrow-trend-down"></i> Expense</h6>
      <table class="pp-table"><tbody><?php foreach ($expenseRows as $r): ?><tr><td><?= h($r['name']) ?></td><td class="mono text-end"><?= h(inr($r['amount'])) ?></td></tr><?php endforeach;
      if (!$expenseRows): ?><tr><td><?= empty_state('No expense entries yet') ?></td></tr><?php endif; ?></tbody></table>
    </div>

<?php elseif ($tab === 'netpayment'):
    // Cash-basis view, same Credit/Debit split as the Ledger Summary tab: money coming in (Sale
    // Orders + Payment Receipts) vs money going out (Purchase Orders + Expenses + Vendor Payments),
    // regardless of which period the underlying order/invoice was originally booked in.
    $receipts = db_scoped('paymentReceipts');
    $expRows = accounts_expenses();
    $poRows = db_scoped('purchaseOrders');
    $soRows = db_scoped('saleOrders');
    $vpRows = db_scoped('vendorPayments');
    $scrapRows = array_values(array_filter(db_scoped('scrapEntries'), fn($s) => ($s['disposedStatus'] ?? '') === 'sold' && (float)($s['amount'] ?? 0) > 0));
    $totalReceived = array_sum(array_map(fn($p) => (float)($p['amount'] ?? 0), $receipts))
        + array_sum(array_map(fn($so) => sales_so_grand_total($so), $soRows))
        + array_sum(array_map(fn($s) => (float)($s['amount'] ?? 0), $scrapRows));
    $totalPaidOut = array_sum(array_map(fn($e) => (float)($e['amount'] ?? 0), $expRows))
        + array_sum(array_map(fn($po) => purchasing_po_tax_totals($po)['grandTotal'], $poRows))
        + array_sum(array_map(fn($vp) => (float)($vp['amount'] ?? 0), $vpRows));
    $netPayment = $totalReceived - $totalPaidOut;
    $netRows = [];
    foreach ($receipts as $p) $netRows[] = ['date' => $p['date'] ?? '', 'type' => 'Received', 'desc' => 'Payment from ' . (db_find('customers', $p['customerId'] ?? '')['name'] ?? '-'), 'amount' => (float)($p['amount'] ?? 0)];
    foreach ($soRows as $so) $netRows[] = ['date' => $so['orderDate'] ?? '', 'type' => 'Received', 'desc' => 'Sale Order ' . $so['id'], 'amount' => sales_so_grand_total($so)];
    foreach ($scrapRows as $s) $netRows[] = ['date' => $s['date'] ?? '', 'type' => 'Received', 'desc' => 'Scrap Sold ' . $s['id'], 'amount' => (float)($s['amount'] ?? 0)];
    foreach ($expRows as $e) $netRows[] = ['date' => $e['date'] ?? '', 'type' => 'Paid', 'desc' => ($e['narration'] ?? '') ?: 'Expense', 'amount' => -(float)($e['amount'] ?? 0)];
    foreach ($poRows as $po) $netRows[] = ['date' => $po['orderDate'] ?? '', 'type' => 'Paid', 'desc' => 'Purchase Order ' . $po['id'], 'amount' => -purchasing_po_tax_totals($po)['grandTotal']];
    foreach ($vpRows as $vp) $netRows[] = ['date' => $vp['date'] ?? '', 'type' => 'Paid', 'desc' => 'Vendor Payment ' . $vp['id'], 'amount' => -(float)($vp['amount'] ?? 0)];
    usort($netRows, fn($a, $b) => strcmp($b['date'], $a['date']));
    $lp = paginate($netRows, 15);
    ?>
    <div class="kpi-row">
      <div class="kpi-card green"><div class="lbl">Total Received</div><div class="val"><?= h(inr($totalReceived)) ?></div><div class="sub">Sale Orders + Payment Receipts + Scrap Sold</div></div>
      <div class="kpi-card red"><div class="lbl">Total Paid Out</div><div class="val"><?= h(inr($totalPaidOut)) ?></div><div class="sub">Purchase Orders + Expenses + Vendor Payments</div></div>
      <div class="kpi-card <?= $netPayment >= 0 ? 'blue' : 'amber' ?>"><div class="lbl">Net Payment</div><div class="val"><?= h(inr(abs($netPayment))) ?></div><div class="sub"><?= $netPayment >= 0 ? 'net cash in' : 'net cash out' ?></div></div>
    </div>
    <div class="card-pp card-flush"><div class="ledger-scroll"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th>Date</th><th>Type</th><th>Description</th><th style="text-align:right">Amount</th></tr></thead>
      <tbody>
        <?php foreach ($lp['rows'] as $ri => $r): ?><tr><td class="mono" style="color:var(--pp-stone-400)"><?= $lp['start'] + $ri + 1 ?></td><td><?= h(fmt_date($r['date'])) ?></td>
        <td><span class="badge-pp <?= $r['amount'] >= 0 ? 'badge-green' : 'badge-red' ?>"><?= h($r['type']) ?></span></td><td><?= h($r['desc']) ?></td>
        <td class="mono" style="text-align:right;color:<?= $r['amount'] >= 0 ? 'var(--pp-green)' : 'var(--pp-red)' ?>"><?= $r['amount'] >= 0 ? '+' : '-' ?><?= h(inr(abs($r['amount']))) ?></td></tr><?php endforeach;
        if (!$netRows): ?><tr><td colspan="5"><?= empty_state('No payments received or paid out yet') ?></td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <?= $netRows ? pager_html($lp) : '' ?>
    </div>

<?php elseif ($tab === 'summary'):
    $period = in_array(get('period'), ['daily', 'yearly'], true) ? get('period') : 'monthly';
    $view = in_array(get('view'), ['sales', 'incomeexpense'], true) ? get('view') : 'ledger';
    $dateFrom = get('from');
    $dateTo = get('to');
    if ($dateFrom !== '' && !strtotime($dateFrom)) $dateFrom = '';
    if ($dateTo !== '' && !strtotime($dateTo)) $dateTo = '';
    $inRange = function ($d) use ($dateFrom, $dateTo) {
        if ($d === '' || !strtotime($d)) return false;
        if ($dateFrom !== '' && $d < $dateFrom) return false;
        if ($dateTo !== '' && $d > $dateTo) return false;
        return true;
    };
    $fmt = $period === 'daily' ? 'Y-m-d' : ($period === 'yearly' ? 'Y' : 'Y-m');
    $periodLabel = fn($key) => $period === 'daily' ? fmt_date($key) : ($period === 'yearly' ? $key : date('F Y', strtotime($key . '-01')));
    $periodKey = fn($d) => $inRange($d) ? date($fmt, strtotime($d)) : null;

    if ($view === 'sales') {
        $groups = [];
        foreach (db_scoped('invoices') as $inv) {
            $key = $periodKey($inv['date'] ?? '');
            if (!$key) continue;
            $groups[$key]['sales'] = ($groups[$key]['sales'] ?? 0) + (float)($inv['total'] ?? 0);
            $groups[$key]['collected'] ??= 0;
        }
        foreach (db_scoped('paymentReceipts') as $p) {
            $key = $periodKey($p['date'] ?? '');
            if (!$key) continue;
            $groups[$key]['collected'] = ($groups[$key]['collected'] ?? 0) + (float)($p['amount'] ?? 0);
            $groups[$key]['sales'] ??= 0;
        }
    } elseif ($view === 'incomeexpense') {
        $headType = [];
        foreach ($heads as $hd) $headType[$hd['id']] = $hd['type'] ?? '';
        $groups = [];
        foreach ($entries as $j) {
            $type = $headType[$j['accountId'] ?? ''] ?? '';
            if ($type !== 'income' && $type !== 'expense') continue;
            $key = $periodKey($j['date'] ?? '');
            if (!$key) continue;
            $dr = ($j['drCr'] ?? '') === 'debit' ? (float)$j['amount'] : 0.0;
            $cr = ($j['drCr'] ?? '') === 'credit' ? (float)$j['amount'] : 0.0;
            $groups[$key]['income'] = ($groups[$key]['income'] ?? 0) + ($type === 'income' ? $cr - $dr : 0);
            $groups[$key]['expense'] = ($groups[$key]['expense'] ?? 0) + ($type === 'expense' ? $dr - $cr : 0);
        }
    } else {
        // Debit = money going out (Purchase Orders + Expenses + Vendor Payments), Credit = money coming
        // in (Sale Orders + Payment Receipts) - a plain business total, not the formal double-entry
        // journal (which always balances to zero by construction and so never shows which side actually
        // moved).
        $groups = [];
        $bump = function ($date, $side, $amt) use (&$groups, $periodKey) {
            $key = $periodKey($date);
            if (!$key || $amt <= 0) return;
            if (!isset($groups[$key])) $groups[$key] = ['dr' => 0.0, 'cr' => 0.0];
            $groups[$key][$side] += $amt;
        };
        foreach (db_scoped('purchaseOrders') as $po) $bump($po['orderDate'] ?? '', 'dr', purchasing_po_tax_totals($po)['grandTotal']);
        foreach (accounts_expenses() as $e) $bump($e['date'] ?? '', 'dr', (float)($e['amount'] ?? 0));
        foreach (db_scoped('vendorPayments') as $vp) $bump($vp['date'] ?? '', 'dr', (float)($vp['amount'] ?? 0));
        foreach (db_scoped('saleOrders') as $so) $bump($so['orderDate'] ?? '', 'cr', sales_so_grand_total($so));
        foreach (db_scoped('paymentReceipts') as $p) $bump($p['date'] ?? '', 'cr', (float)($p['amount'] ?? 0));
        foreach (db_scoped('scrapEntries') as $s) if (($s['disposedStatus'] ?? '') === 'sold') $bump($s['date'] ?? '', 'cr', (float)($s['amount'] ?? 0));
    }
    krsort($groups);
    ?>
    <?php $rangeParams = array_filter(['from' => $dateFrom, 'to' => $dateTo], fn($v) => $v !== ''); ?>
    <div class="card-pp list-filter-card mb-3"><form class="list-filter-row ledger-period-form" method="get" action="<?= h(url('ledger')) ?>">
      <input type="hidden" name="tab" value="summary">
      <input type="hidden" name="view" value="<?= h($view) ?>">
      <div class="list-filter-field ledger-view-toggle" style="flex-direction:row;display:flex;gap:8px;flex-basis:100%">
        <?php foreach (['ledger' => 'Ledger Totals (Debit/Credit)', 'sales' => 'Sales & Collections', 'incomeexpense' => 'Income vs Expense'] as $vKey => $vLabel): ?>
          <a class="btn-soft<?= $view === $vKey ? ' active' : '' ?>" style="text-decoration:none<?= $view === $vKey ? ';background:var(--pp-blue);color:#fff;border-color:var(--pp-blue)' : '' ?>" href="<?= h(url('ledger', ['tab' => 'summary', 'view' => $vKey, 'period' => $period] + $rangeParams)) ?>"><?= h($vLabel) ?></a>
        <?php endforeach; ?>
      </div>
      <div class="list-filter-field ledger-period-toggle" style="flex-direction:row;display:flex;gap:8px">
        <?php foreach (['daily' => 'Daily Summary', 'monthly' => 'Monthly Summary', 'yearly' => 'Yearly Summary'] as $pKey => $pLabel): ?>
          <a class="btn-soft<?= $period === $pKey ? ' active' : '' ?>" style="text-decoration:none<?= $period === $pKey ? ';background:var(--pp-orange);color:#fff;border-color:var(--pp-orange)' : '' ?>" href="<?= h(url('ledger', ['tab' => 'summary', 'view' => $view, 'period' => $pKey] + $rangeParams)) ?>"><?= h($pLabel) ?></a>
        <?php endforeach; ?>
      </div>
      <div class="list-filter-row ledger-period-dates" style="gap:16px">
        <div class="list-filter-field" style="min-width:160px"><label>Date From</label><input type="date" class="form-control form-control-sm" name="from" value="<?= h($dateFrom) ?>"></div>
        <div class="list-filter-field" style="min-width:160px"><label>Date To</label><input type="date" class="form-control form-control-sm" name="to" value="<?= h($dateTo) ?>"></div>
        <div class="list-filter-field">
          <button type="submit" class="btn btn-pp btn-sm"><i class="fa-solid fa-filter me-1"></i>Apply</button>
          <?php if ($dateFrom !== '' || $dateTo !== ''): ?>
          <a class="btn-soft" style="text-decoration:none" href="<?= h(url('ledger', ['tab' => 'summary', 'view' => $view, 'period' => $period])) ?>">Clear</a>
          <?php endif; ?>
        </div>
      </div>
    </form></div>
    <div class="card-pp card-flush"><div class="ledger-scroll"><table class="pp-table" style="table-layout:fixed">
      <thead><tr>
        <th style="width:6%">S.No</th>
        <?php if ($period === 'monthly'): ?>
          <th style="width:14%">Month</th><th style="width:10%">Year</th>
        <?php else: ?>
          <th style="width:24%"><?= $period === 'daily' ? 'Date' : 'Year' ?></th>
        <?php endif; ?>
        <?php if ($view === 'sales'): ?>
          <th style="width:23.33%;text-align:right">Sales Invoiced</th><th style="width:23.33%;text-align:right">Payments Collected</th><th style="width:23.34%;text-align:right">Difference</th>
        <?php elseif ($view === 'incomeexpense'): ?>
          <th style="width:23.33%;text-align:right">Income</th><th style="width:23.33%;text-align:right">Expense</th><th style="width:23.34%;text-align:right">Net</th>
        <?php else: ?>
          <th style="width:23.33%;text-align:right">Total Debit</th><th style="width:23.33%;text-align:right">Total Credit</th><th style="width:23.34%;text-align:right">Net (Cr − Dr)</th>
        <?php endif; ?>
      </tr></thead>
      <tbody>
        <?php $ri = 0; foreach ($groups as $key => $g): ?>
        <tr><td class="mono" style="color:var(--pp-stone-400)"><?= ++$ri ?></td>
        <?php if ($period === 'monthly'): ?>
          <td><strong><?= h(date('F', strtotime($key . '-01'))) ?></strong></td><td class="mono"><?= h(date('Y', strtotime($key . '-01'))) ?></td>
        <?php else: ?>
          <td><strong><?= h($periodLabel($key)) ?></strong></td>
        <?php endif; ?>
        <?php if ($view === 'sales'):
            $sales = $g['sales'] ?? 0; $collected = $g['collected'] ?? 0; $diff = $sales - $collected; ?>
          <td class="mono" style="text-align:right"><?= h(inr($sales)) ?></td><td class="mono" style="text-align:right"><?= h(inr($collected)) ?></td>
          <td class="mono" style="text-align:right;font-weight:700;color:<?= $diff <= 0 ? 'var(--pp-green)' : 'var(--pp-red)' ?>"><?= h(inr(abs($diff))) ?></td>
        <?php elseif ($view === 'incomeexpense'):
            $income = $g['income'] ?? 0; $expense = $g['expense'] ?? 0; $net = $income - $expense; ?>
          <td class="mono" style="text-align:right"><?= h(inr($income)) ?></td><td class="mono" style="text-align:right"><?= h(inr($expense)) ?></td>
          <td class="mono" style="text-align:right;font-weight:700;color:<?= $net >= 0 ? 'var(--pp-green)' : 'var(--pp-red)' ?>"><?= $net >= 0 ? '+' : '-' ?><?= h(inr(abs($net))) ?></td>
        <?php else:
            $net = $g['cr'] - $g['dr']; ?>
          <td class="mono" style="text-align:right"><?= h(inr($g['dr'])) ?></td><td class="mono" style="text-align:right"><?= h(inr($g['cr'])) ?></td>
          <td class="mono" style="text-align:right;font-weight:700;color:<?= $net >= 0 ? 'var(--pp-green)' : 'var(--pp-red)' ?>"><?= $net >= 0 ? '+' : '-' ?><?= h(inr(abs($net))) ?></td>
        <?php endif; ?>
        </tr>
        <?php endforeach;
        if (!$groups): ?><tr><td colspan="<?= $period === 'monthly' ? 6 : 5 ?>"><?= empty_state('No data for this period yet') ?></td></tr><?php endif; ?>
      </tbody>
    </table></div></div>

<?php elseif ($tab === 'gstbilling'):
    $gview = get('gview') === 'bygstin' ? 'bygstin' : 'bymonth';
    $invs = db_scoped('invoices');
    $gGroups = [];
    foreach ($invs as $inv) {
        $cust = billing_customer($inv['customerId'] ?? null);
        $split = billing_invoice_tax_split($inv, $c);
        $key = $gview === 'bygstin'
            ? (($cust['gstin'] ?? '') ?: 'No GSTIN') . '|' . ($cust['name'] ?? '-')
            : substr($inv['date'] ?? '', 0, 7);
        if ($key === '' || $key === '|') continue;
        if (!isset($gGroups[$key])) $gGroups[$key] = ['taxable' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0, 'total' => 0.0, 'count' => 0];
        $gGroups[$key]['taxable'] += (float)($inv['amount'] ?? 0);
        $gGroups[$key]['cgst'] += $split['cgst'];
        $gGroups[$key]['sgst'] += $split['sgst'];
        $gGroups[$key]['igst'] += $split['igst'];
        $gGroups[$key]['total'] += (float)($inv['total'] ?? 0);
        $gGroups[$key]['count']++;
    }
    krsort($gGroups);
    $gGrandTaxable = array_sum(array_column($gGroups, 'taxable'));
    $gGrandCgst = array_sum(array_column($gGroups, 'cgst'));
    $gGrandSgst = array_sum(array_column($gGroups, 'sgst'));
    $gGrandIgst = array_sum(array_column($gGroups, 'igst'));
    $gGrandTotal = array_sum(array_column($gGroups, 'total'));
    $gGrandTax = $gGrandCgst + $gGrandSgst + $gGrandIgst;
    ?>
    <div class="d-flex gap-2 mb-3">
      <?php foreach (['bymonth' => 'By Month', 'bygstin' => 'By GSTIN'] as $gKey => $gLabel): ?>
        <a class="btn-soft<?= $gview === $gKey ? ' active' : '' ?>" style="text-decoration:none<?= $gview === $gKey ? ';background:var(--pp-blue);color:#fff;border-color:var(--pp-blue)' : '' ?>" href="<?= h(url('ledger', ['tab' => 'gstbilling', 'gview' => $gKey])) ?>"><?= h($gLabel) ?></a>
      <?php endforeach; ?>
    </div>
    <div class="kpi-row">
      <div class="kpi-card blue"><div class="lbl">Taxable Value</div><div class="val"><?= h(inr2($gGrandTaxable)) ?></div></div>
      <div class="kpi-card amber"><div class="lbl">CGST + SGST</div><div class="val"><?= h(inr2($gGrandCgst + $gGrandSgst)) ?></div></div>
      <div class="kpi-card amber"><div class="lbl">IGST</div><div class="val"><?= h(inr2($gGrandIgst)) ?></div></div>
      <div class="kpi-card green"><div class="lbl">Total Invoice Value</div><div class="val"><?= h(inr2($gGrandTotal)) ?></div><div class="sub"><?= h(inr2($gGrandTax)) ?> total tax</div></div>
    </div>
    <div class="card-pp card-flush"><div class="ledger-scroll"><table class="pp-table">
      <thead><tr>
        <th style="width:4%">S.No</th>
        <th><?= $gview === 'bygstin' ? 'Customer (GSTIN)' : 'Month' ?></th>
        <th style="text-align:right">Invoices</th>
        <th style="text-align:right">Taxable Value</th>
        <th style="text-align:right">CGST</th>
        <th style="text-align:right">SGST</th>
        <th style="text-align:right">IGST</th>
        <th style="text-align:right">Total Tax</th>
        <th style="text-align:right">Total Invoice Value</th>
      </tr></thead>
      <tbody>
        <?php $gri = 0; foreach ($gGroups as $gKey => $g):
            [$gstin, $custName] = $gview === 'bygstin' ? explode('|', $gKey, 2) : [null, null];
            $label = $gview === 'bygstin' ? $custName : date('F Y', strtotime($gKey . '-01'));
        ?>
        <tr>
          <td class="mono" style="color:var(--pp-stone-400)"><?= ++$gri ?></td>
          <td><strong><?= h($label) ?></strong><?php if ($gview === 'bygstin'): ?><div class="mono" style="font-size:11px;color:var(--pp-stone-400)"><?= h($gstin) ?></div><?php endif; ?></td>
          <td class="mono" style="text-align:right"><?= $g['count'] ?></td>
          <td class="mono" style="text-align:right"><?= h(inr2($g['taxable'])) ?></td>
          <td class="mono" style="text-align:right"><?= h(inr2($g['cgst'])) ?></td>
          <td class="mono" style="text-align:right"><?= h(inr2($g['sgst'])) ?></td>
          <td class="mono" style="text-align:right"><?= h(inr2($g['igst'])) ?></td>
          <td class="mono" style="text-align:right;font-weight:700"><?= h(inr2($g['cgst'] + $g['sgst'] + $g['igst'])) ?></td>
          <td class="mono" style="text-align:right;font-weight:700"><?= h(inr2($g['total'])) ?></td>
        </tr>
        <?php endforeach;
        if (!$gGroups): ?><tr><td colspan="9"><?= empty_state('No invoices yet') ?></td></tr><?php endif; ?>
      </tbody>
      <?php if ($gGroups): ?>
      <tfoot><tr style="font-weight:800;border-top:2px solid var(--pp-stone-300)">
        <td colspan="3">TOTAL</td>
        <td class="mono" style="text-align:right"><?= h(inr2($gGrandTaxable)) ?></td>
        <td class="mono" style="text-align:right"><?= h(inr2($gGrandCgst)) ?></td>
        <td class="mono" style="text-align:right"><?= h(inr2($gGrandSgst)) ?></td>
        <td class="mono" style="text-align:right"><?= h(inr2($gGrandIgst)) ?></td>
        <td class="mono" style="text-align:right"><?= h(inr2($gGrandTax)) ?></td>
        <td class="mono" style="text-align:right"><?= h(inr2($gGrandTotal)) ?></td>
      </tr></tfoot>
      <?php endif; ?>
    </table></div></div>

<?php elseif ($tab === 'balances'): ?>
    <div class="card-pp card-flush">
      <h6 style="padding:14px 16px 0"><i class="fa-solid fa-users"></i> Customers</h6>
      <div class="ledger-scroll"><table class="pp-table">
      <thead><tr>
        <th style="width:4%">S.No</th>
        <th>Customer / Company Name</th>
        <th>Type</th>
        <th>Contact Person</th>
        <th>Phone</th>
        <th style="text-align:right">Opening Balance (₹)</th>
        <th style="text-align:right">Closing Balance (₹)</th>
        <th style="text-align:right">Actions</th>
      </tr></thead>
      <tbody>
        <?php foreach ($customers as $ri => $cu):
            $openBal = isset($cu['openingBalance']) && $cu['openingBalance'] !== '' ? (float)$cu['openingBalance'] : 0.0;
            $closeBal = (isset($cu['closingBalance']) && $cu['closingBalance'] !== '' && (float)$cu['closingBalance'] > 0)
                ? (float)$cu['closingBalance']
                : (float)($cu['outstanding'] ?? 0.0);
        ?><tr>
          <td class="mono" style="color:var(--pp-stone-400)"><?= $ri + 1 ?></td>
          <td><strong><a href="<?= h(url('customerdetail', ['id' => $cu['id']])) ?>" style="color:inherit;text-decoration:none"><?= h($cu['name'] ?? '-') ?></a></strong></td>
          <td style="text-transform:capitalize"><?= h($cu['type'] ?? 'Company') ?></td>
          <td><?= h(($cu['contactPerson'] ?? '') ?: '-') ?></td>
          <td class="mono"><?= h(($cu['phone'] ?? '') ?: '-') ?></td>
          <td class="mono" style="text-align:right"><?= $openBal > 0 ? h(inr($openBal)) : inr(0) ?></td>
          <td class="mono" style="font-weight:700;text-align:right"><?= h(inr($closeBal)) ?></td>
          <td style="white-space:nowrap;text-align:right">
            <details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>
            <ul class="dropdown-menu dropdown-menu-end">
              <li><a class="dropdown-item" href="<?= h(url('customerdetail', ['id' => $cu['id']])) ?>"><i class="fa-solid fa-eye"></i>View Customer</a></li>
              <li><a class="dropdown-item" href="<?= h(url('customerform', ['id' => $cu['id']])) ?>"><i class="fa-solid fa-pen"></i>Edit Balances</a></li>
            </ul></details>
          </td>
        </tr><?php endforeach;
        if (!$customers): ?><tr><td colspan="8"><?= empty_state('No customers yet') ?></td></tr><?php endif; ?>
      </tbody>
    </table></div></div>
<?php endif; ?>
    <script>
    // keep the page header + tabs pinned, and let only the table body scroll underneath
    (function () {
      var f = document.getElementById('ledgerFixed'); if (!f) return;
      function set() { document.documentElement.style.setProperty('--lf-h', f.offsetHeight + 'px'); }
      set(); window.addEventListener('resize', set);
    })();
    </script>
<?php
layout_end();
