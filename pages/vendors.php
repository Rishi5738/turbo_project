<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();

// Delete (confirmed)
if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $v = purchasing_require('vendors', post('id'), 'vendors', 'Vendor');
    if (purchasing_po_count($v['id']) > 0 || db_where('outsourcePOs', 'vendorId', $v['id']) || db_where('returns', 'vendorId', $v['id'])) {
        // the purchaseorders table cascades on vendor delete, so refuse rather than silently wipe POs
        flash_error('Could not delete vendor: it has purchase orders, returns or outsource POs linked to it');
        redirect(url('vendors'));
    }
    db_delete('vendors', $v['id']);
    flash_success('Vendor deleted');
    redirect(url('vendors'));
}

$all = db_scoped('vendors');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $v) {
        $rows[] = [
            $v['id'] ?? '',
            $v['name'] ?? '',
            $v['phone'] ?? '',
            $v['material'] ?? '',
            $v['gstin'] ?? '',
            $v['openingBalance'] ?? 0,
            $v['address'] ?? '',
            $v['termsConditions'] ?? '',
            purchasing_po_count($v['id'])
        ];
    }
    csv_download($co['code'] . '_Vendors.csv', [
        'Vendor ID', 'Vendor Name', 'Phone', 'Material / Service Supplied',
        'GSTIN', 'Opening Balance (₹)', 'Address', 'Terms & Conditions', 'Total Orders'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $v) {
        $rows[] = [$i + 1, h(!empty($v['createdDate']) ? fmt_date($v['createdDate']) : '-'), h($v['name'] ?? '-'), h(($v['contactPerson'] ?? '') ?: '-'), h(($v['phone'] ?? '') ?: '-'), purchasing_po_count($v['id'])];
    }
    print_document('Vendor List', ['#', 'Date', 'Vendor Name', 'Contact Person', 'Phone', 'Orders'], $rows);
}

// look records up before any output so a missing id can redirect
$viewV = get('view') !== '' ? purchasing_require('vendors', get('view'), 'vendors', 'Vendor') : null;

layout_start('vendors');

// "View / Terms" (was a modal)
if ($viewV) {
    $v = $viewV;
    $supplyLines = array_values(array_filter(array_map(
        fn($l) => ($m = db_find('rawMaterials', $l['materialId'])) ? $l + ['material' => $m] : null,
        purchasing_vendor_material_lines($v['id'])
    )));
    $pos = db_where('purchaseOrders', 'vendorId', $v['id']);
    usort($pos, fn($a, $b) => strcmp($b['orderDate'] ?? '', $a['orderDate'] ?? '') ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
    ?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <?= purchasing_back_arrow(url('vendors')) ?>
        <div><h3>Vendor &mdash; <?= h($v['name'] ?? '') ?></h3><div class="desc"><?= h($co['name']) ?></div></div>
      </div>
      <div class="page-head-right">
        <?php $vendorDue = (float)($v['outstanding'] ?? 0); if ($vendorDue > 0.005): ?>
        <a class="btn-soft" href="<?= h(url('vendorpaymentform', ['vendorId' => $v['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-hand-holding-dollar me-1"></i>Record Payment</a>
        <?php endif; ?>
        <a class="btn btn-pp" href="<?= h(url('vendorform', ['id' => $v['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit Vendor</a>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-address-card"></i> Profile</h6>
      <div class="row g-3" style="font-size:12.8px">
        <div class="col-6"><b>Contact Person:</b> <?= h(($v['contactPerson'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Phone:</b> <?= h(($v['phone'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Alternate Phone:</b> <?= h(($v['altPhone'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Email:</b> <?= h(($v['email'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>GSTIN:</b> <?= h(($v['gstin'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>PAN:</b> <?= h(($v['pan'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Billing Address:</b> <?= h(($v['address'] ?? '') ?: '-') ?></div>
        <div class="col-6"><b>Shipping Address:</b> <?= h(($v['shippingAddress'] ?? '') ?: (($v['address'] ?? '') ?: '-')) ?></div>
        <div class="col-6"><b>Billing City/State:</b> <?= h(($v['city'] ?? '') ?: '-') ?>, <?= h(($v['state'] ?? '') ?: '-') ?> <?= h($v['pincode'] ?? '') ?></div>
        <div class="col-6"><b>Shipping City/State:</b> <?= h(($v['shippingCity'] ?? '') ?: (($v['city'] ?? '') ?: '-')) ?>, <?= h(($v['shippingState'] ?? '') ?: (($v['state'] ?? '') ?: '-')) ?> <?= h(($v['shippingPincode'] ?? '') ?: ($v['pincode'] ?? '')) ?></div>
        <div class="col-6"><b>Opening Balance:</b> <?= h(inr((float)($v['openingBalance'] ?? 0))) ?></div>
        <div class="col-6"><b>Outstanding Balance:</b> <span style="<?= $vendorDue > 0.005 ? 'color:var(--pp-red);font-weight:700' : '' ?>"><?= h(inr($vendorDue)) ?></span></div>
        <div class="col-6"><b>Date Added:</b> <?= !empty($v['createdDate']) ? h(fmt_date($v['createdDate'])) : '-' ?></div>
        <?php if (!empty($v['termsConditions'])): ?><div class="col-6"><b>Terms &amp; Conditions:</b> <?= h($v['termsConditions']) ?></div><?php endif; ?>
      </div>
    </div>
    <div class="card-pp mb-3">
      <h6><i class="fa-solid fa-boxes-stacked"></i> Item / Material Supply List</h6>
      <?php if ($supplyLines): ?>
      <table class="pp-table"><thead><tr><th>Material</th><th>Unit</th><th style="text-align:right">Rate (₹)</th></tr></thead><tbody>
        <?php foreach ($supplyLines as $sl): ?>
        <tr><td><?= h($sl['material']['name'] ?? '') ?></td><td class="mono"><?= h($sl['material']['unit'] ?? '') ?: '-' ?></td><td class="mono" style="text-align:right"><?= $sl['rate'] > 0 ? h(inr($sl['rate'])) : '-' ?></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php else: ?><?= empty_state('No materials in this vendor\'s supply list yet') ?><?php endif; ?>
    </div>
    <div class="card-pp mb-0">
      <h6><i class="fa-solid fa-cart-shopping"></i> Purchase Orders (<?= count($pos) ?>)</h6>
      <?php if ($pos): ?>
      <table class="pp-table"><thead><tr><th>PO No.</th><th>Item</th><th>Qty</th><th>Order Date</th><th>Expected</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($pos as $p): $st = $p['status'] ?? 'sent'; $poLines = purchasing_po_lines($p); ?>
        <tr><td class="mono"><a href="<?= h(url('purchaseorderdetail', ['id' => $p['id']])) ?>" style="color:inherit;text-decoration:none"><?= h($p['id']) ?></a></td>
          <td><?php foreach ($poLines as $pli => $pl): ?><div<?= $pli > 0 ? ' style="margin-top:2px"' : '' ?>><?= h((string)($pl['item'] ?? '')) ?></div><?php endforeach; ?></td>
          <td class="mono"><?php foreach ($poLines as $pli => $pl): ?><div<?= $pli > 0 ? ' style="margin-top:2px"' : '' ?>><?= h(purchasing_num($pl['qty'] ?? 0)) ?> Kg</div><?php endforeach; ?></td>
          <td><?= h(fmt_date($p['orderDate'] ?? '')) ?></td><td><?= !empty($p['expectedDate']) ? h(fmt_date($p['expectedDate'])) : '-' ?></td>
          <td><span class="badge-pp <?= h(purchasing_po_badge($st)) ?>"><?= h(upper($st)) ?></span></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php else: ?><?= empty_state('No purchase orders raised for this vendor yet') ?><?php endif; ?>
    </div>
    </div>
    <?php
    layout_end();
    exit;
}

$p = paginate($all);
?>
    <div class="page-head">
      <div><h3>Vendor Master</h3><div class="desc"><?= h($co['name']) ?> &middot; raw material / process vendors</div></div>
      <div class="page-head-right">
        <?= purchasing_export_buttons() ?>
        <a class="btn btn-pp" href="<?= h(url('vendorform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Vendor</a>
      </div>
    </div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Date</th><th>Vendor Name</th><th>Contact Person</th><th>Phone</th><th>Orders</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $v): ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
            <td><?= h(!empty($v['createdDate']) ? fmt_date($v['createdDate']) : '-') ?></td>
            <td><?= h($v['name'] ?? '') ?></td>
            <td><?= h(($v['contactPerson'] ?? '') ?: '-') ?></td>
            <td class="mono"><?= h(($v['phone'] ?? '') ?: '-') ?></td>
            <td class="mono"><?= purchasing_po_count($v['id']) ?></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View / Terms', 'icon' => 'fa-eye', 'href' => url('vendors', ['view' => $v['id']])],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('vendorform', ['id' => $v['id']])],
                  ['label' => 'New Purchase Order', 'icon' => 'fa-cart-plus', 'href' => url('purchaseorderform', ['poPreselectVendorId' => $v['id']])],
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('vendors'), 'fields' => ['action' => 'delete_confirmed', 'id' => $v['id']], 'confirm' => 'Delete this vendor? This cannot be undone.', 'confirmTitle' => 'Delete Vendor?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$p['rows']): ?><tr><td colspan="7"><?= empty_state('No vendors added yet') ?></td></tr><?php endif; ?>
        </tbody>
      </table>
      <?= $all ? pager_html($p) : '' ?>
    </div>
<?php layout_end();
