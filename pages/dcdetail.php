<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$co = current_company();
$dcId = sales_param(['id', 'dcDetailId'], is_post());

if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $d = sales_find_scoped('deliveryChallans', $dcId);
    if ($d) {
        db_delete('deliveryChallans', $d['id']);
        flash_success('Delivery Challan deleted');
    } else {
        flash_error('Delivery Challan not found.');
    }
    redirect(url('dc'));
}

$d = sales_find_scoped('deliveryChallans', $dcId);
if (!$d) {
    flash_error('Delivery Challan not found.');
    redirect(url('dc'));
}

if (get('export') === 'print') {
    sales_dc_print($d);
}

$c = company($d['companyId'] ?? '') ?: $co;
$inv = !empty($d['invoiceId']) ? db_find('invoices', $d['invoiceId']) : null;
$cust = $inv ? sales_customer($inv['customerId'] ?? '') : null;

layout_start('dc');

$right = '<a class="btn-soft" href="' . h(url('dcform', ['id' => $d['id'], 'detailBackView' => 'dcdetail'])) . '" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a>'
       . '<a class="btn-soft" href="' . h(url('dcdetail', ['id' => $d['id'], 'export' => 'print'])) . '" style="text-decoration:none"><i class="fa-solid fa-print me-1"></i>Print</a>'
       . '<form method="post" action="' . h(url('dcdetail', ['id' => $d['id']])) . '" style="display:inline-block">' . csrf_field()
       . '<input type="hidden" name="action" value="delete_confirmed">'
       . '<button type="submit" class="btn-soft text-danger" style="border:0" data-confirm="Are you sure? This cannot be undone." data-confirm-title="Delete Delivery Challan ' . h($d['id']) . '?" data-confirm-label="Delete"><i class="fa-solid fa-trash text-danger me-1"></i>Delete</button></form>';
?>
    <?= sales_back_head(url('dc'), 'Delivery Challan — ' . h($d['id']), h(fmt_date($d['date'] ?? '')) . ' &middot; ' . h($c['name']) . ' &middot; Customer: ' . h($cust['name'] ?? '-'), $right) ?>
    <div class="card-pp"><?= sales_dc_document_html($d) ?></div>
<?php layout_end();
