<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();

if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $s = sales_find_scoped('saleOrders', post('id'));
    if (!$s) {
        flash_error('Sale order not found.');
    } elseif ($deps = sales_so_deps($s['id'])) {
        flash_error('Cannot delete ' . $s['id'] . ': it is linked to ' . implode(', ', $deps) . '. Delete those first.');
    } else {
        db_delete('saleOrders', $s['id']);
        flash_success('Sale Order deleted');
    }
    redirect(url('saleorders'));
}

$all = db_scoped('saleOrders');
// One Material Supply entry per Sale Order (kept in sync by soId, see api/saleorders.php) - used to
// toggle each row's "Material Supply" action between Add/Edit and to hide Delete once one exists.
$msBySo = [];
foreach (db_scoped('materialSupplies') as $m) {
    if (!empty($m['soId']) && !isset($msBySo[$m['soId']])) $msBySo[$m['soId']] = $m;
}

if (get('export') === 'csv') {
    // One row per line item (matching the order form's Line Items table). Order-level fields
    // (SO No., Customer, dates, totals, etc.) are shown only on that order's first line row and
    // left blank on the rest, so they're not repeated for every item of a multi-item order.
    $rows = [];
    foreach ($all as $s) {
        $cust = sales_customer($s['customerId'] ?? '');
        $gstPct = (float)($s['gstPct'] ?? 0);
        $taxable = sales_subtotal($s);
        $total = $taxable + ($taxable * $gstPct / 100);
        $orderFields = [
            $s['id'],
            $cust['name'] ?? '',
            $s['clientPO'] ?? '',
        ];
        $trailFields = [
            $taxable,
            $total,
            $s['advanceReceived'] ?? 0,
            fmt_date($s['orderDate'] ?? ''),
            fmt_date($s['dueDate'] ?? ''),
            $s['priority'] ?? 'medium',
            $s['paymentTerms'] ?? '',
            $s['deliveryTerms'] ?? '',
            $s['instructions'] ?? '',
            $s['status'] ?? ''
        ];
        $blankOrderFields = array_fill(0, count($orderFields), '');
        $blankTrailFields = array_fill(0, count($trailFields), '');
        $lines = sales_line_items($s);
        $first = true;
        foreach ($lines as $l) {
            $lead = $first ? $orderFields : $blankOrderFields;
            $trail = $first ? $trailFields : $blankTrailFields;
            $first = false;
            if (($l['type'] ?? 'company') === 'customer') {
                $qty = (float)($l['qty'] ?? 0);
                $rate = (float)($l['cost'] ?? 0);
                $rows[] = array_merge($lead, [
                    ($l['material'] ?? '') . ' (Customer-supplied material)',
                    '', '', '', $qty, $l['unit'] ?? '', $rate, 0, $qty * $rate
                ], $trail);
                continue;
            }
            $qty = (float)($l['qty'] ?? 0);
            $rate = (float)($l['rate'] ?? 0);
            $lineGst = (float)($l['gstPct'] ?? 0);
            $rows[] = array_merge($lead, [
                $l['item'] ?? '',
                $l['hsn'] ?? '',
                $l['revisionNo'] ?? '',
                $l['drawingNo'] ?? '',
                $qty,
                $l['unit'] ?? '',
                $rate,
                $lineGst,
                $qty * $rate
            ], $trail);
        }
        if (!$lines) {
            $rows[] = array_merge($orderFields, ['', '', '', '', 0, '', 0, 0, 0], $trailFields);
        }
    }
    csv_download($co['code'] . '_SaleOrders.csv', [
        'SO No.', 'Customer', 'Client PO No.', 'Item Description', 'HSN Code',
        'Revision No.', 'Drawing No.', 'Qty (Pcs)', 'Unit', 'Rate (₹)', 'GST %', 'Line Subtotal (₹)',
        'Order Subtotal (₹)', 'Order Total Amount (₹)', 'Advance Received (₹)', 'Order Date',
        'Delivery Due Date', 'Priority', 'Payment Terms', 'Delivery Terms',
        'Special Instructions', 'Status'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $s) {
        $cust = sales_customer($s['customerId'] ?? '');
        $rows[] = [h($i + 1), h(!empty($s['orderDate']) ? fmt_date($s['orderDate']) : '-'), h(!empty($s['dueDate']) ? fmt_date($s['dueDate']) : '-'), h($s['id']), h($cust['name'] ?? '-'), h(strtoupper(($s['status'] ?? '') ?: '-'))];
    }
    print_document('Sale Order List', ['#', 'Order Date', 'Due Date', 'SO No.', 'Customer', 'Status'], $rows, '', $co);
}

layout_start('saleorders');

// ---- Search + Status + Order Date filter ----
$q = trim((string)get('q', ''));
$status = (string)get('status', '');
$dateFrom = (string)get('orderFrom', '');
$dateTo = (string)get('orderTo', '');
$custNames = [];
foreach (db_scoped('customers') as $c) $custNames[$c['id']] = $c['name'] ?? '';

$filtered = array_values(array_filter($all, function ($s) use ($q, $status, $dateFrom, $dateTo, $custNames) {
    if ($status !== '' && ($s['status'] ?? '') !== $status) return false;
    $od = (string)($s['orderDate'] ?? '');
    if ($dateFrom !== '' && ($od === '' || $od < $dateFrom)) return false;
    if ($dateTo !== '' && ($od === '' || $od > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($s['id'] ?? '') . ' ' . ($custNames[$s['customerId'] ?? ''] ?? '') . ' ' . ($s['item'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
?>
    <div class="page-head">
      <div><h3>Sale Orders</h3><div class="desc"><?= h($co['name']) ?> &middot; client purchase orders received</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('saleorderform')) ?>"><i class="fa-solid fa-plus me-1"></i>New Sale Order</a>
      </div>
    </div>

    <?= filter_bar_html('Search by SO No., customer or item…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'in-progress' => 'In Progress', 'completed' => 'Completed']],
    ], 'q', [], [
        ['param' => 'order', 'label' => 'Order Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Order Date</th><th>Due Date</th><th>SO No.</th><th>Customer</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $s):
            $view = url('saleorderdetail', ['id' => $s['id']]);
            $due = $s['dueDate'] ?? '';
            $custName = $custNames[$s['customerId'] ?? ''] ?? '-';
            $ms = $msBySo[$s['id']] ?? null;
            $msUrl = $ms
                ? url('materialsupplyform', ['id' => $ms['id'], 'detailBackView' => 'saleorders'])
                : url('materialsupplyform', ['soId' => $s['id'], 'detailBackView' => 'saleorders']);
        ?>
          <tr data-href="<?= h($view) ?>">
            <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
            <td><?= h($s['orderDate'] ? fmt_date($s['orderDate']) : '') ?></td>
            <td><?= h($due ? fmt_date($due) : '') ?></td>
            <td class="mono"><a href="<?= h($view) ?>" style="color:inherit;text-decoration:none"><?= h($s['id']) ?></a></td>
            <td><?= h($custName) ?></td>
            <td><?= sales_so_status_badge($s) ?></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View', 'icon' => 'fa-eye', 'href' => $view],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('saleorderform', ['id' => $s['id']])],
                  ['label' => $ms ? 'Edit Material Supply' : 'Material Supply', 'icon' => 'fa-dolly', 'href' => $msUrl],
                  // Once a Material Supply entry is linked to this order, deleting the order would orphan
                  // it, so the Delete action is hidden instead of offered.
                  $ms ? null : ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('saleorders'), 'fields' => ['action' => 'delete_confirmed', 'id' => $s['id']], 'confirm' => 'Are you sure you want to delete Sale Order ' . $s['id'] . '? This action cannot be undone.', 'confirmTitle' => 'Delete Sale Order ' . $s['id'] . '?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$p['rows']): ?>
          <tr><td colspan="7"><?= empty_state($q !== '' || $status !== '' ? 'No sale orders match your search' : 'No sale orders yet') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($p) : '' ?>
    </div>
<?php layout_end();
