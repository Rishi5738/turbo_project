<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$listUrl = url('grn', ['tab' => 'grn', 'source' => 'po']);
$key = (string)get('key');
if ($key === '') {
    flash_error('Goods receipt not found.');
    redirect($listUrl);
}

$all = array_values(array_filter(db_scoped('grn'), fn($g) => ($g['kind'] ?? '') !== 'return'));
$batch = array_values(array_filter($all, fn($g) => purchasing_grn_batch_key($g) === $key));
if (!$batch) {
    flash_error('Goods receipt not found.');
    redirect($listUrl);
}
usort($batch, fn($a, $b) => strnatcasecmp((string)($a['id'] ?? ''), (string)($b['id'] ?? '')));

$first = $batch[0];
$po = db_find('purchaseOrders', $first['poId'] ?? '');
$vendor = purchasing_vendor($first['vendorId'] ?? '');
$materialNames = [];
$materialUnits = [];
foreach (db_scoped('rawMaterials') as $m) {
    $materialNames[$m['id']] = $m['name'] ?? '';
    $materialUnits[$m['id']] = $m['unit'] ?? 'Kg';
}
$poUrl = url('purchaseorderdetail', ['id' => $first['poId'] ?? '']);

layout_start('grn');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow($listUrl) ?>
        <div><h3>Goods Receipt &mdash; <?= h($first['poId'] ?? '') ?></h3><div class="desc"><?= h(!empty($first['date']) ? fmt_date($first['date']) : '-') ?> &middot; <?= h($vendor['name'] ?? '-') ?> &middot; <?= count($batch) ?> item<?= count($batch) === 1 ? '' : 's' ?> received together</div></div>
      </div>
      <div class="page-head-right d-flex gap-2 flex-wrap">
        <a class="btn-soft" href="<?= h($poUrl) ?>" style="text-decoration:none"><i class="fa-solid fa-eye me-1"></i>View Purchase Order</a>
      </div>
    </div>

    <div class="card-pp" style="margin-bottom:16px">
      <div class="row g-3">
        <?= purchasing_field('PO No.', '<a href="' . h($poUrl) . '" style="color:inherit">' . h($first['poId'] ?? '') . '</a>', 'col-sm-3') ?>
        <?= purchasing_field('Vendor', h($vendor['name'] ?? '-'), 'col-sm-3') ?>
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
            $itemName = $materialNames[$g['materialId'] ?? ''] ?? ($g['item'] ?? '-');
            $gUnit = $materialUnits[$g['materialId'] ?? ''] ?? 'Kg';
            $returnedForThis = purchasing_grn_total_returned((string)($g['id'] ?? ''));
            $storedForThis = (float)($g['storedQtyTotal'] ?? 0);
            $completed = ($returnedForThis + $storedForThis) >= ((float)($g['qty'] ?? 0) - 0.0001);
            $gHasReturns = $returnedForThis > 0.0001;
            $gDeleteConfirm = 'Are you sure you want to delete GRN ' . ($g['id'] ?? '') . '? This removes only this receipt - it reverses any stock it already added, but leaves purchase order ' . ($g['poId'] ?? '') . ' and every other GRN untouched.';
            $gDeleteConfirm .= $gHasReturns ? ' Any Return / Debit Note raised against it will also be deleted and reversed (receipt qty / stock restored, debit note removed).' : '';
            $menuItems = [
                ['label' => 'View Purchase Order', 'icon' => 'fa-eye', 'href' => $poUrl],
                !$completed ? ['label' => 'Inspection', 'icon' => 'fa-clipboard-check', 'href' => url('grninspection', ['id' => $g['id']])] : null,
                ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('grninspection', ['id' => $g['id'], 'edit' => 1])],
                ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('grn', ['tab' => 'grn', 'source' => 'po']), 'fields' => ['action' => 'delete_grn', 'id' => $g['id'] ?? ''], 'confirm' => $gDeleteConfirm, 'confirmTitle' => $gHasReturns ? 'Delete GRN Record and its linked Return?' : 'Delete GRN Record?', 'confirmLabel' => 'Delete', 'danger' => true],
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
