<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_login();

$co = current_company();
$tabs = ['payment' => 'Payment Reminders (Debtor)', 'purchase' => 'Purchase Reminders (Creditor)', 'report' => 'Payment Reports'];
if (get('remTab') !== '' && get('tab') === '') $_GET['tab'] = get('remTab');
$tab = isset($tabs[get('tab')]) ? get('tab') : 'payment';

// Payment report CSV (legacy downloadPaymentReport)
if ($tab === 'report' && get('export') === 'csv') {
    $list = db_scoped('paymentReceipts');
    if (!$list) { flash_error('No payments to export'); redirect(url('reminders', ['tab' => 'report'])); }
    $rows = [];
    foreach ($list as $pm) {
        $cust = billing_customer($pm['customerId'] ?? null);
        $rows[] = [$pm['id'], $cust ? $cust['name'] : '', $pm['invoiceId'] ?? '', $pm['amount'] ?? 0, $pm['mode'] ?? '', $pm['refNo'] ?? '', $pm['date'] ?? ''];
    }
    csv_download($co['code'] . '_Payment_Report.csv', ['Receipt No.', 'Customer', 'Invoice Ref', 'Amount', 'Mode', 'Ref No.', 'Date'], $rows);
}

layout_start('reminders');
?>
    <div class="page-head"><div><h3>Payment &amp; Purchase Reminders</h3><div class="desc"><?= h($co['name']) ?> &middot; debtor (customer) &amp; creditor (vendor) follow-ups</div></div></div>
    <?= tabs_html($tabs, 'tab', $tab) ?>
<?php if ($tab === 'payment'): $list = billing_debtors(); $pg = paginate($list); ?>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th>Customer</th><th>Phone</th><th style="text-align:right">Outstanding</th><th>Last Reminder</th><th style="text-align:center">Reminders Logged</th><th style="text-align:right">Actions</th></tr></thead>
      <tbody>
<?php foreach ($pg['rows'] as $i => $c): $rems = billing_reminders_for('debtor', $c['id']); ?>
        <tr>
          <td class="mono" style="color:var(--pp-stone-400)"><?= $pg['start'] + $i + 1 ?></td>
          <td><strong><?= h($c['name']) ?></strong></td>
          <td class="mono"><?= h(($c['phone'] ?? '') ?: '-') ?></td>
          <td class="mono" style="text-align:right;color:var(--pp-red);font-weight:700"><?= h(inr($c['outstanding'])) ?></td>
          <td><?= $rems ? h(fmt_date($rems[0]['reminderDate'] ?? '')) : '<span class="badge-pp badge-stone">NEVER</span>' ?></td>
          <td class="mono" style="text-align:center"><?= count($rems) ?></td>
          <td style="text-align:right;white-space:nowrap"><a class="btn-soft" style="text-decoration:none" href="<?= h(url('reminderform', ['remFormType' => 'debtor', 'remFormPartyId' => $c['id'], 'remFormAmount' => $c['outstanding'], 'remFormReturnView' => 'reminders'])) ?>"><i class="fa-solid fa-bell me-1"></i>Add Reminder</a></td>
        </tr>
<?php endforeach; if (!$list): ?>
        <tr><td colspan="7"><?= empty_state('No customers with outstanding dues', 'fa-check-circle') ?></td></tr>
<?php endif; ?>
      </tbody>
    </table><?= pager_html($pg) ?></div>
<?php elseif ($tab === 'purchase'):
    $list = array_values(array_filter(db_scoped('purchaseOrders'), fn($x) => ($x['status'] ?? '') !== 'received'));
    usort($list, fn($a, $b) => strcmp((string)($b['expectedDate'] ?? $b['orderDate'] ?? ''), (string)($a['expectedDate'] ?? $a['orderDate'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? ''))); $pg = paginate($list); ?>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th>PO No.</th><th>Vendor</th><th>Item</th><th style="text-align:right">Amount</th><th>Expected Date</th><th>Last Reminder</th><th style="text-align:right">Actions</th></tr></thead>
      <tbody>
<?php foreach ($pg['rows'] as $i => $po):
        $v = db_find('vendors', $po['vendorId'] ?? '');
        $rems = billing_reminders_for('creditor', (string)($po['vendorId'] ?? ''));
        $amt = ($po['qty'] ?? 0) * ($po['rate'] ?? 0);
        $late = !empty($po['expectedDate']) && $po['expectedDate'] < today(); ?>
        <tr>
          <td class="mono" style="color:var(--pp-stone-400)"><?= $pg['start'] + $i + 1 ?></td>
          <td class="mono" style="font-weight:600"><a href="<?= h(url('purchaseorderdetail', ['id' => $po['id'], 'detailBackView' => 'reminders'])) ?>" style="color:inherit;text-decoration:none"><?= h($po['id']) ?></a></td>
          <td><strong><?= h($v ? $v['name'] : '-') ?></strong></td>
          <td><?= h($po['item'] ?? '') ?></td>
          <td class="mono" style="text-align:right;font-weight:700"><?= h(inr($amt)) ?></td>
          <td><?php if (!empty($po['expectedDate'])): ?><?= h(fmt_date($po['expectedDate'])) ?><?= $late ? ' <span class="badge-pp badge-red">OVERDUE</span>' : '' ?><?php else: ?>-<?php endif; ?></td>
          <td><?= $rems ? h(fmt_date($rems[0]['reminderDate'] ?? '')) : '<span class="badge-pp badge-stone">NEVER</span>' ?></td>
          <td style="text-align:right;white-space:nowrap"><a class="btn-soft" style="text-decoration:none" href="<?= h(url('reminderform', ['remFormType' => 'creditor', 'remFormPartyId' => $po['vendorId'] ?? '', 'remFormAmount' => $amt, 'remFormReturnView' => 'reminders'])) ?>"><i class="fa-solid fa-bell me-1"></i>Add Reminder</a></td>
        </tr>
<?php endforeach; if (!$list): ?>
        <tr><td colspan="8"><?= empty_state('No pending purchase orders', 'fa-check-circle') ?></td></tr>
<?php endif; ?>
      </tbody>
    </table><?= pager_html($pg) ?></div>
<?php else:
    $list = db_scoped('paymentReceipts');
    usort($list, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
    $total = 0; $byMode = [];
    foreach ($list as $pm) { $total += $pm['amount'] ?? 0; $byMode[$pm['mode'] ?? ''] = ($byMode[$pm['mode'] ?? ''] ?? 0) + ($pm['amount'] ?? 0); }
    $pg = paginate($list); ?>
    <div class="page-head-right mb-2"><a class="btn btn-pp" style="text-decoration:none" href="<?= h(self_url(['tab' => 'report', 'export' => 'csv'])) ?>"><i class="fa-solid fa-file-csv me-1"></i>Download Report</a></div>
    <div class="kpi-row">
      <div class="kpi-card green"><div class="lbl">Total Received</div><div class="val"><?= h(inr($total)) ?></div><div class="sub"><?= count($list) ?> receipts</div></div>
<?php foreach ($byMode as $m => $amt): ?>
      <div class="kpi-card blue"><div class="lbl"><?= h($m) ?></div><div class="val"><?= h(inr($amt)) ?></div></div>
<?php endforeach; ?>
    </div>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th style="width:4%">S.No</th><th>Receipt No.</th><th>Customer</th><th>Invoice Ref</th><th style="text-align:right">Amount</th><th>Mode</th><th>Ref No.</th><th>Date</th></tr></thead>
      <tbody>
<?php foreach ($pg['rows'] as $i => $pm): $cust = billing_customer($pm['customerId'] ?? null); ?>
        <tr>
          <td class="mono" style="color:var(--pp-stone-400)"><?= $pg['start'] + $i + 1 ?></td>
          <td class="mono" style="font-weight:600"><?= h($pm['id']) ?></td>
          <td><strong><?= h($cust ? $cust['name'] : '-') ?></strong></td>
          <td class="mono"><?= h(($pm['invoiceId'] ?? '') ?: '-') ?></td>
          <td class="mono" style="text-align:right;color:var(--pp-green);font-weight:700"><?= h(inr($pm['amount'] ?? 0)) ?></td>
          <td><span class="badge-pp badge-blue"><?= h($pm['mode'] ?? '') ?></span></td>
          <td class="mono"><?= h(($pm['refNo'] ?? '') ?: '-') ?></td>
          <td><?= h(fmt_date($pm['date'] ?? '')) ?></td>
        </tr>
<?php endforeach; if (!$list): ?>
        <tr><td colspan="8"><?= empty_state('No payments recorded') ?></td></tr>
<?php endif; ?>
      </tbody>
    </table><?= pager_html($pg) ?></div>
<?php endif;
layout_end();
