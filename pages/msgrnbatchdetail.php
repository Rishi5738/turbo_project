<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$listUrl = url('grn', ['tab' => 'grn', 'source' => 'ms']);
$key = (string)get('key');
if ($key === '') {
    flash_error('Goods receipt not found.');
    redirect($listUrl);
}

$all = array_values(array_filter(db_scoped('msGrn'), fn($g) => !str_contains((string)($g['id'] ?? ''), '-stored-')));
$batch = array_values(array_filter($all, fn($g) => ms_grn_batch_key($g) === $key));
if (!$batch) {
    flash_error('Goods receipt not found.');
    redirect($listUrl);
}
usort($batch, fn($a, $b) => strnatcasecmp((string)($a['id'] ?? ''), (string)($b['id'] ?? '')));

$first = $batch[0];
$msId = (string)($first['materialSupplyId'] ?? '');
$msUrl = url('materialsupplydetail', ['id' => $msId]);
$msCustomerName = '-';
if (!empty($first['soId'])) {
    $msSo = db_find('saleOrders', $first['soId']);
    if ($msSo) { $msCust = purchasing_customer($msSo['customerId'] ?? ''); if ($msCust) $msCustomerName = $msCust['name'] ?? '-'; }
}

layout_start('grn');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow($listUrl) ?>
        <div><h3>Goods Receipt &mdash; <?= h($msId) ?></h3><div class="desc"><?= h(!empty($first['date']) ? fmt_date($first['date']) : '-') ?> &middot; <?= h($msCustomerName) ?> &middot; <?= count($batch) ?> item<?= count($batch) === 1 ? '' : 's' ?> received together</div></div>
      </div>
      <div class="page-head-right d-flex gap-2 flex-wrap">
        <a class="btn-soft" href="<?= h($msUrl) ?>" style="text-decoration:none"><i class="fa-solid fa-eye me-1"></i>View Material Supply</a>
      </div>
    </div>

    <div class="card-pp" style="margin-bottom:16px">
      <div class="row g-3">
        <?= purchasing_field('MS No.', '<a href="' . h($msUrl) . '" style="color:inherit">' . h($msId) . '</a>', 'col-sm-3') ?>
        <?= purchasing_field('SO No.', h($first['soId'] ?? '') ?: '-', 'col-sm-3') ?>
        <?= purchasing_field('Customer', h($msCustomerName), 'col-sm-3') ?>
        <?= purchasing_field('Received Date', h(!empty($first['date']) ? fmt_date($first['date']) : '-'), 'col-sm-3') ?>
        <?= purchasing_field('Invoice No.', h($first['invoiceNo'] ?? '') ?: '-', 'col-sm-3') ?>
        <?= purchasing_field('Received By', h($first['receivedBy'] ?? '') ?: '-', 'col-sm-3') ?>
        <?= purchasing_field('Remarks', h($first['remarks'] ?? '') ?: '-', 'col-sm-9') ?>
      </div>
    </div>

    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr>
          <th style="width:4%">S.No</th><th>GRN No.</th><th>Item</th>
          <th style="text-align:right">Received Qty</th><th style="text-align:right">Returned Qty</th><th>Status</th><th style="text-align:right">Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($batch as $i => $g):
            $itemName = $g['item'] ?? '-';
            $gUnit = $g['unit'] ?? 'Kg';
            $returnedForThis = (float)($g['returnedQty'] ?? 0);
            $stockedForThis = ($g['status'] ?? 'pending_stock') === 'stocked';
            $remainingForThis = round((float)($g['qty'] ?? 0) - $returnedForThis - (float)($g['storedQtyTotal'] ?? 0), 3);
            $completed = $stockedForThis || $remainingForThis <= 0.0001;
            $menuItems = [
                ['label' => 'View Material Supply', 'icon' => 'fa-eye', 'href' => $msUrl],
                !$completed ? ['label' => 'Inspection', 'icon' => 'fa-clipboard-check', 'href' => url('msgrninspection', ['id' => $g['id']])] : null,
                ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('msgrninspection', ['id' => $g['id'], 'edit' => 1])],
                ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('grn', ['tab' => 'grn', 'source' => 'ms']), 'fields' => ['action' => 'delete_grn', 'id' => $g['id'] ?? ''], 'confirm' => 'Are you sure you want to delete GRN ' . ($g['id'] ?? '') . '? This removes only this receipt - it leaves material supply entry ' . $msId . ' and every other GRN untouched.', 'confirmTitle' => 'Delete GRN Record?', 'confirmLabel' => 'Delete', 'danger' => true],
            ];
        ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $i + 1 ?></td>
            <td class="mono" style="font-weight:600"><?= h($g['id'] ?? '') ?></td>
            <td><?= h($itemName) ?></td>
            <td class="mono" style="text-align:right"><span class="text-success" style="font-weight:700">+<?= h(purchasing_num($g['qty'] ?? 0)) ?> <?= h($gUnit) ?></span></td>
            <td class="mono" style="text-align:right"><?= $returnedForThis > 0 ? '-' . h(purchasing_num($returnedForThis)) . ' ' . h($gUnit) : '-' ?></td>
            <td><span class="badge-pp <?= $completed ? 'badge-green' : 'badge-amber' ?>"><?= $completed ? 'COMPLETED' : 'PENDING' ?></span></td>
            <td style="white-space:nowrap;text-align:right"><?= action_menu($menuItems) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
<?php layout_end();
