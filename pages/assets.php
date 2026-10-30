<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_login();

$co = current_company();
$listUrl = url('assets');

if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $a = stock_own('assets', post('id'));
    if (!$a) {
        flash_error('Asset not found.');
    } else {
        db_delete('assets', $a['id']);
        flash_success('Asset deleted');
    }
    redirect(url('assets'));
}

$all = db_scoped('assets');
$cats = db_all('assetCategories');
$catName = [];
foreach ($cats as $c) $catName[$c['id']] = $c['name'];
$empName = function ($id) {
    $e = $id ? db_find('employees', $id) : null;
    return $e ? $e['name'] : null;
};

// ---- exports ----
$export = get('export');
if ($export === 'csv') {
    $rows = [];
    foreach ($all as $a) {
        $rows[] = [
            $a['code'] ?? '',
            $a['name'] ?? '',
            $catName[$a['categoryId'] ?? ''] ?? '',
            $a['shop'] ?? '',
            $a['location'] ?? '',
            $a['value'] ?? 0,
            $empName($a['assignedTo'] ?? null) ?? 'Unassigned',
            fmt_date($a['purchaseDate'] ?? ''),
            !empty($a['warrantyExpiry']) ? fmt_date($a['warrantyExpiry']) : '',
            !empty($a['amcDueDate']) ? fmt_date($a['amcDueDate']) : '',
            $a['status'] ?? ''
        ];
    }
    csv_download($co['code'] . '_Assets.csv', [
        'Asset Code', 'Asset Name', 'Category', 'Shop', 'Location',
        'Value (₹)', 'Assigned To', 'Purchase Date', 'Warranty Expiry',
        'AMC / Service Due Date', 'Status'
    ], $rows);
}
if ($export === 'print') {
    $rows = [];
    foreach ($all as $i => $a) {
        $rows[] = [h($i + 1), h(($a['code'] ?? '') ?: '-'), h(($a['name'] ?? '') ?: '-'), h($catName[$a['categoryId'] ?? ''] ?? '-'), h(($a['shop'] ?? '') ?: '-'),
            h(!empty($a['purchaseDate']) ? fmt_date($a['purchaseDate']) : '-'), h(inr($a['value'] ?? 0)), h($empName($a['assignedTo'] ?? null) ?? 'Unassigned'), h(strtoupper($a['status'] ?? '-'))];
    }
    print_document('Asset List', ['#', 'Asset Code', 'Name', 'Category', 'Shop', 'Purchase Date', 'Value', 'Assigned To', 'Status'], $rows);
}

layout_start('assets');

// ---- Search + Status + Purchase Date filter ----
$q = trim((string)get('q', ''));
$status = (string)get('status', '');
$dateFrom = (string)get('purchaseFrom', '');
$dateTo = (string)get('purchaseTo', '');
$filtered = array_values(array_filter($all, function ($a) use ($q, $status, $dateFrom, $dateTo) {
    if ($status !== '' && ($a['status'] ?? '') !== $status) return false;
    $pd = (string)($a['purchaseDate'] ?? '');
    if ($dateFrom !== '' && ($pd === '' || $pd < $dateFrom)) return false;
    if ($dateTo !== '' && ($pd === '' || $pd > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($a['code'] ?? '') . ' ' . ($a['name'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);

$catCounts = [];
foreach ($all as $a) if (!empty($a['categoryId'])) $catCounts[$a['categoryId']] = ($catCounts[$a['categoryId']] ?? 0) + 1;
?>
    <div class="page-head">
      <div><h3>Asset Management</h3><div class="desc"><?= h($co['name']) ?> &middot; machinery, vehicles, tools &amp; other company assets</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn-soft" href="<?= h(url('assetcategoryform')) ?>" style="text-decoration:none"><i class="fa-solid fa-tags me-1"></i>Add Category</a>
        <a class="btn btn-pp" href="<?= h(url('assetform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>New Asset</a>
      </div>
    </div>
    <div class="stat-strip"><?php foreach ($cats as $c): ?><div class="chip"><?= h($c['name']) ?>: <b><?= $catCounts[$c['id']] ?? 0 ?></b></div><?php endforeach; ?></div>

    <?= filter_bar_html('Search by asset code or name…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'active' => 'Active', 'maintenance' => 'Under Maintenance', 'retired' => 'Retired']],
    ], 'q', [], [
        ['param' => 'purchase', 'label' => 'Purchase Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Asset Code</th><th>Name</th><th>Category</th><th>Shop</th><th>Purchase Date</th><th style="text-align:right">Value</th><th>Assigned To</th><th>Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $a):
            $status2 = $a['status'] ?? '';
            $badge = $status2 === 'active' ? 'badge-green' : ($status2 === 'maintenance' ? 'badge-amber' : 'badge-stone');
            $view = url('assetdetail', ['id' => $a['id']]);
            $assignedName = $empName($a['assignedTo'] ?? null);
        ?>
          <tr data-href="<?= h($view) ?>">
            <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
            <td class="mono" style="font-weight:600"><a href="<?= h($view) ?>" style="color:inherit;text-decoration:none"><?= h($a['code'] ?? '') ?></a></td>
            <td><strong><?= h($a['name'] ?? '') ?></strong></td>
            <td><span class="badge-pp badge-stone"><?= h($catName[$a['categoryId'] ?? ''] ?? '-') ?></span></td>
            <td><?= h(($a['shop'] ?? '') ?: '-') ?></td>
            <td><?= h(!empty($a['purchaseDate']) ? fmt_date($a['purchaseDate']) : '-') ?></td>
            <td class="mono" style="text-align:right;font-weight:600"><?= h(inr($a['value'] ?? 0)) ?></td>
            <td><?= $assignedName ? h($assignedName) : '<span style="color:var(--pp-stone-400)">Unassigned</span>' ?></td>
            <td><span class="badge-pp <?= h($badge) ?>"><?= h(strtoupper($status2)) ?></span></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View Details', 'icon' => 'fa-eye', 'href' => $view],
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('assetform', ['id' => $a['id']])],
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('assets'), 'fields' => ['action' => 'delete_confirmed', 'id' => $a['id']], 'confirm' => 'Delete "' . ($a['name'] ?? '') . '"? This cannot be undone.', 'confirmTitle' => 'Delete Asset?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$p['rows']): ?>
          <tr><td colspan="10"><?= empty_state($q !== '' || $status !== '' ? 'No assets match your search' : 'No assets recorded') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($p) : '' ?>
    </div>
<?php layout_end();
