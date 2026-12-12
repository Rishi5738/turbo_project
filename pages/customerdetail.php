<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();
$custId = sales_param(['id', 'customerDetailId']);
$c = sales_find_scoped('customers', $custId);
if (!$c) {
    flash_error('Customer not found.');
    redirect(url('customers'));
}

$sos = db_where('saleOrders', 'customerId', $c['id']);
$invs = db_where('invoices', 'customerId', $c['id']);
$pays = db_where('paymentReceipts', 'customerId', $c['id']);
$totalOrderValue = 0.0;
foreach ($sos as $o) $totalOrderValue += sales_subtotal($o);
$totalInvoiced = sum_by($invs, 'total');
$totalPaid = sum_by($pays, 'amount');
$soPg = paginate($sos, 10, 'so');
$invPg = paginate($invs, 10, 'inv');
$payPg = paginate($pays, 10, 'pay');

/** Section table for the print page. */
function sales_c360_print_table(string $title, array $head, array $rows): string {
    $h = '<h6 style="margin-top:18px">' . h($title) . '</h6><table class="pp-table"><thead><tr>';
    foreach ($head as $x) $h .= '<th>' . h($x) . '</th>';
    $h .= '</tr></thead><tbody>';
    if (!$rows) $h .= '<tr><td colspan="' . count($head) . '" style="color:#96887e">No records</td></tr>';
    foreach ($rows as $r) {
        $h .= '<tr>';
        foreach ($r as $cell) $h .= '<td>' . h($cell) . '</td>';
        $h .= '</tr>';
    }
    return $h . '</tbody></table>';
}

if (get('export') === 'print') {
    $meta = array_filter([
        !empty($c['gstin']) ? 'GSTIN: ' . $c['gstin'] : null,
        !empty($c['pan']) ? 'PAN: ' . $c['pan'] : null,
        $c['contactPerson'] ?? null, $c['phone'] ?? null, $c['email'] ?? null,
    ]);
    $kpi = function ($label, $val, $sub) {
        return '<div style="flex:1;border:1px solid #e1dcd7;padding:8px"><div style="font-size:10px;color:#8c827a;text-transform:uppercase">' . h($label) . '</div>'
             . '<div style="font-size:15px;font-weight:700">' . h($val) . '</div><div style="font-size:10px;color:#8c827a">' . h($sub) . '&nbsp;</div></div>';
    };
    $body = '<h5 style="margin:6px 0 2px">' . h($c['name'] ?? '') . '</h5><div style="font-size:12px;color:#6e645a">' . h(implode('   |   ', $meta)) . '</div>'
        . '<div class="d-flex gap-2 mt-3">'
        . $kpi('Sale Orders', (string)count($sos), inr($totalOrderValue) . ' total value')
        . $kpi('Total Invoiced', inr($totalInvoiced), count($invs) . ' invoices')
        . $kpi('Total Paid', inr($totalPaid), count($pays) . ' payments')
        . $kpi('Outstanding', inr($c['outstanding'] ?? 0), '') . '</div>'
        . '<div style="font-size:12.5px;margin-top:16px"><b>Billing Address:</b> ' . h(($c['address'] ?? '') ?: '-') . '<br><b>Payment Terms:</b> ' . h(($c['paymentTerms'] ?? '') ?: '-') . '</div>';
    $r1 = [];
    foreach ($sos as $s) $r1[] = [$s['id'], $s['item'] ?? '', (string)($s['qty'] ?? 0), inr(sales_subtotal($s)), $s['status'] ?? ''];
    $r2 = [];
    foreach ($invs as $i) $r2[] = [($i['billNo'] ?? '') ?: $i['id'], fmt_date($i['date'] ?? ''), inr($i['total'] ?? 0), inr($i['paidAmount'] ?? 0), $i['status'] ?? ''];
    $r3 = [];
    foreach ($pays as $p) $r3[] = [$p['id'], inr($p['amount'] ?? 0), $p['mode'] ?? '', fmt_date($p['date'] ?? '')];
    $body .= sales_c360_print_table('Sale Orders', ['SO No.', 'Item', 'Qty', 'Value', 'Status'], $r1)
           . sales_c360_print_table('Invoices', ['Invoice No.', 'Date', 'Total', 'Paid', 'Status'], $r2)
           . sales_c360_print_table('Payments', ['Receipt No.', 'Amount', 'Mode', 'Date'], $r3);
    print_document('Customer 360', [], [], $body, $co);
}

$back = url('customerdetail', ['id' => $c['id']]);
layout_start('customers');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" href="<?= h(url('customers')) ?>" title="Back to Customers" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Customer 360</h3><div class="desc"><?= h($c['name'] ?? 'Customer') ?></div></div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('customeroutstanding', ['id' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-triangle-exclamation me-1"></i>Pending Payment</a>
        <a class="btn-soft" href="<?= h(url('customerpaymentdetail', ['id' => $c['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-money-check-dollar me-1"></i>Payment Detail</a>
        <a class="btn-soft" href="<?= h(url('customerdetail', ['id' => $c['id'], 'export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:8px;display:flex;align-items:center;gap:8px"><?= h($c['name'] ?? '') ?> <span class="badge-pp badge-stone"><?= h(($c['type'] ?? '') ?: 'Company') ?></span></h5>
      <div style="font-size:12.5px;color:var(--pp-stone-600);background:var(--pp-stone-50);border:1px solid var(--pp-stone-100);border-radius:var(--radius-sm);padding:8px 12px;width:100%;display:flex;flex-wrap:wrap;align-items:center;gap:10px">
        <?php
        $items = array_values(array_filter([
            !empty($c['gstin']) ? 'GSTIN: <span class="mono">' . h($c['gstin']) . '</span>' : null,
            !empty($c['pan']) ? 'PAN: <span class="mono">' . h($c['pan']) . '</span>' : null,
            !empty($c['contactPerson']) ? h($c['contactPerson']) : null,
            !empty($c['phone']) ? h($c['phone']) : null,
            !empty($c['email']) ? h($c['email']) : null,
        ]));
        foreach ($items as $i => $item) {
            echo $i === 0 ? '<span>' . $item . '</span>' : '<span style="padding-left:10px;border-left:1px solid var(--pp-stone-200)">' . $item . '</span>';
        }
        ?>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card-v2 blue">
        <div class="kpi-top"><span class="kpi-icon blue"><i class="fa-solid fa-file-signature"></i></span><span class="lbl">Sale Orders</span></div>
        <div class="val"><?= count($sos) ?></div><div class="sub"><?= h(inr($totalOrderValue)) ?> total value</div>
      </div>
      <div class="kpi-card-v2 orange">
        <div class="kpi-top"><span class="kpi-icon orange"><i class="fa-solid fa-file-invoice"></i></span><span class="lbl">Total Invoiced</span></div>
        <div class="val"><?= h(inr($totalInvoiced)) ?></div><div class="sub"><?= count($invs) ?> invoices</div>
      </div>
      <div class="kpi-card-v2 green">
        <div class="kpi-top"><span class="kpi-icon green"><i class="fa-solid fa-money-check-dollar"></i></span><span class="lbl">Total Paid</span></div>
        <div class="val"><?= h(inr($totalPaid)) ?></div><div class="sub"><?= count($pays) ?> payments</div>
      </div>
      <div class="kpi-card-v2 red">
        <div class="kpi-top"><span class="kpi-icon red"><i class="fa-solid fa-triangle-exclamation"></i></span><span class="lbl">Outstanding</span></div>
        <div class="val"><?= h(inr($c['outstanding'] ?? 0)) ?></div>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-address-card"></i> Profile</h6>
      <div class="row g-3" style="font-size:12.8px">
        <div class="col-6"><b>Billing Address:</b> <?= h(($c['address'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Shipping Address:</b> <?= h(($c['shippingAddress'] ?? '') ?: (($c['address'] ?? '') ?: '-')) ?></div>
        <div class="col-6"><b>Billing City/State:</b> <?= h(($c['city'] ?? '') ?: '-') ?>, <?= h(($c['state'] ?? '') ?: '-') ?> <?= h($c['pincode'] ?? '') ?></div>
        <div class="col-6"><b>Shipping City/State:</b> <?= h(($c['shippingCity'] ?? '') ?: (($c['city'] ?? '') ?: '-')) ?>, <?= h(($c['shippingState'] ?? '') ?: (($c['state'] ?? '') ?: '-')) ?> <?= h(($c['shippingPincode'] ?? '') ?: ($c['pincode'] ?? '')) ?></div>
        <div class="col-6"><b>Credit Limit:</b> <?= h(inr($c['creditLimit'] ?? 0)) ?></div>
        <div class="col-6"><b>Payment Terms:</b> <?= h(($c['paymentTerms'] ?? '') ?: '-') ?></div>
        <?php if (!empty($c['notes'])): ?><div class="col-6"><b>Notes:</b> <?= h($c['notes']) ?></div><?php endif; ?>
      </div>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-file-signature"></i> Sale Orders</h6>
      <?php if ($sos): ?><table class="pp-table"><thead><tr><th style="width:4%">S.No</th><th>SO No.</th><th>Customer</th><th>Order Date</th><th>Due Date</th><th>Status</th><th style="text-align:right">View</th></tr></thead><tbody>
        <?php foreach ($soPg['rows'] as $i => $s): $i += $soPg['start'];
            $u = url('saleorderdetail', ['saleOrderDetailId' => $s['id'], 'detailBackView' => 'customerdetail']);
            // "View" here lists every Sale Order Bill uploaded for this order (one, two, three...),
            // each with its own View/Download link - via saleorderdetail.php's bill-list handler,
            // never just the first attachment and never the full Sale Order detail page.
            $docU = url('saleorderdetail', ['saleOrderDetailId' => $s['id'], 'bill' => 1]);
        ?>
        <tr><td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td><td class="mono"><a href="<?= h($u) ?>" style="color:inherit;text-decoration:none"><?= h($s['id']) ?></a></td>
          <td><?= h($c['name'] ?? '-') ?></td>
          <td><?= h(!empty($s['orderDate']) ? fmt_date($s['orderDate']) : '-') ?></td>
          <td><?= h(!empty($s['dueDate']) ? fmt_date($s['dueDate']) : '-') ?></td>
          <td><?= sales_so_status_badge($s) ?></td>
          <td style="white-space:nowrap;text-align:right"><a class="icon-btn" href="<?= h($docU) ?>" title="View Sale Order bills" style="text-decoration:none"><i class="fa-solid fa-eye"></i></a></td></tr>
        <?php endforeach; ?>
      </tbody></table><?= pager_html($soPg) ?><?php else: ?><div class="empty-state"><i class="fa-solid fa-inbox"></i>No sale orders yet</div><?php endif; ?>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-file-invoice"></i> Invoices</h6>
      <?php if ($invs): ?><table class="pp-table"><thead><tr><th style="width:4%">S.No</th><th>Invoice No.</th><th>Date</th><th>Total</th><th>Paid</th><th>Status</th><th style="text-align:right">View</th></tr></thead><tbody>
        <?php foreach ($invPg['rows'] as $idx => $i): $idx += $invPg['start'];
            $u = url('invoicedetail', ['invoiceDetailId' => $i['id'], 'detailBackView' => 'customerdetail', 'customerDetailId' => $c['id']]);
            // "View" shows the actual Invoice bill (same formatted document as Print/Download) directly,
            // not the generic detail page.
            $billU = url('invoicedetail', ['invoiceDetailId' => $i['id'], 'export' => 'preview', 'autoprint' => '0']);
        ?>
        <tr><td class="mono" style="color:var(--pp-stone-400)"><?= $idx + 1 ?></td><td class="mono"><a href="<?= h($u) ?>" style="color:inherit;text-decoration:none"><?= h(($i['billNo'] ?? '') ?: $i['id']) ?></a></td><td><?= h(fmt_date($i['date'] ?? '')) ?></td><td class="mono"><?= h(inr($i['total'] ?? 0)) ?></td><td class="mono"><?= h(inr($i['paidAmount'] ?? 0)) ?></td>
          <td><?= sales_invoice_status_badge($i) ?></td>
          <td style="white-space:nowrap;text-align:right"><a class="icon-btn" href="<?= h($billU) ?>" title="View Invoice bill" style="text-decoration:none"><i class="fa-solid fa-eye"></i></a></td></tr>
        <?php endforeach; ?>
      </tbody></table><?= pager_html($invPg) ?><?php else: ?><div class="empty-state"><i class="fa-solid fa-inbox"></i>No invoices yet</div><?php endif; ?>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-money-check-dollar"></i> Payments</h6>
      <?php if ($pays): ?><table class="pp-table"><thead><tr><th style="width:4%">S.No</th><th>Receipt No.</th><th>Invoice</th><th>Amount</th><th>Mode</th><th>Date</th><th style="text-align:right">View</th></tr></thead><tbody>
        <?php foreach ($payPg['rows'] as $i => $p): $i += $payPg['start'];
            $u = url('paymentdetail', ['paymentDetailId' => $p['id'], 'detailBackView' => 'customerdetail', 'customerDetailId' => $c['id']]);
            // "View" shows the actual Payment Receipt (same formatted document as Print/Download) directly,
            // not the generic detail page.
            $billU = url('paymentdetail', ['paymentDetailId' => $p['id'], 'export' => 'preview', 'autoprint' => '0']);
        ?>
        <tr><td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td><td class="mono"><a href="<?= h($u) ?>" style="color:inherit;text-decoration:none"><?= h($p['id']) ?></a></td><td class="mono"><?= h($p['invoiceId'] ?? '') ?></td><td class="mono" style="color:var(--pp-green);font-weight:700"><?= h(inr($p['amount'] ?? 0)) ?></td><td><span class="badge-pp badge-blue"><?= h($p['mode'] ?? '') ?></span></td><td><?= h(fmt_date($p['date'] ?? '')) ?></td>
          <td style="white-space:nowrap;text-align:right"><a class="icon-btn" href="<?= h($billU) ?>" title="View Payment Receipt" style="text-decoration:none"><i class="fa-solid fa-eye"></i></a></td></tr>
        <?php endforeach; ?>
      </tbody></table><?= pager_html($payPg) ?><?php else: ?><div class="empty-state"><i class="fa-solid fa-inbox"></i>No payments recorded yet</div><?php endif; ?>
    </div>
<?php layout_end();
