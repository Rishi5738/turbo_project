<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$listUrl = url('materials');

if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $r = stock_own('rawMaterials', post('id'));
    if (!$r) {
        flash_error('Material not found.');
    } else {
        db_delete('rawMaterials', $r['id']);
        flash_success('Deleted');
    }
    redirect($listUrl);
}

$materials = db_scoped('rawMaterials');

$export = get('export');
if ($export === 'csv' || $export === 'print') {
    $headers = ['Material Code', 'Material Name', 'Unit', 'Current Stock', 'Low Stock Level', 'Daily Avg Consumption', 'Status'];
    $rows = [];
    foreach ($materials as $m) {
        $rows[] = [
            $m['id'] ?? '', $m['name'] ?? '', $m['unit'] ?? '', $m['currentStock'] ?? 0,
            $m['reorderLevel'] ?? 0,
            $m['dailyAvg'] ?? 0, stock_state_text(stock_raw_state($m)),
        ];
    }
    $file = $co['code'] . '_MaterialMaster.csv';
    $pTitle = 'Material Master List';
    $pHeaders = ['#', 'Material ID', 'Material Name', 'Current Stock', 'Low Stock Level'];
    $pRows = [];
    foreach ($materials as $i => $m) {
        $u = $m['unit'] ?? '';
        $pRows[] = [$i + 1, h($m['id'] ?? ''), h($m['name']), h(stock_in($m['currentStock'] ?? 0) . ' ' . $u), h(stock_in($m['reorderLevel'] ?? 0) . ' ' . $u)];
    }
    if ($export === 'csv') csv_download($file, $headers, $rows);
    print_document($pTitle, $pHeaders, $pRows);
}

layout_start('materials');

$q = trim((string)get('q', ''));
$filtered = array_values(array_filter($materials, function ($m) use ($q) {
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($m['name'] ?? '') . ' ' . ($m['id'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
?>
    <div class="page-head">
      <div><h3>Material Master</h3><div class="desc"><?= h($co['name']) ?> &middot; master list of materials used across Purchase Orders &amp; Inventory</div></div>
      <div class="page-head-right d-flex gap-2">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <a class="btn btn-pp" href="<?= h(url('materialform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Add Material</a>
      </div>
    </div>

    <?= filter_bar_html('Search by name or code…', []) ?>

    <div class="card-pp card-flush"><table class="pp-table">
        <thead><tr>
          <th style="width:45px">S.No</th>
          <th style="white-space:nowrap">Material ID</th>
          <th style="min-width:180px">Material Name</th>
          <th style="white-space:nowrap">Current Stock</th>
          <th style="white-space:nowrap">Low Stock Level</th>
          <th style="width:85px;text-align:right;white-space:nowrap">Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $m):
            $u = $m['unit'] ?? '';
        ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
            <td class="mono"><?= h($m['id'] ?? '') ?></td>
            <td><?= h($m['name'] ?? '') ?></td>
            <td class="mono"><?= h(stock_in($m['currentStock'] ?? 0)) ?> <?= h($u) ?></td>
            <td class="mono"><?= h(stock_in($m['reorderLevel'] ?? 0)) ?> <?= h($u) ?></td>
            <td style="white-space:nowrap;text-align:right;width:85px">
              <?= action_menu([
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('materialform', ['id' => $m['id']])],
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => $listUrl, 'fields' => ['action' => 'delete_confirmed', 'id' => $m['id']], 'confirm' => 'Delete "' . ($m['name'] ?? '') . '"? This cannot be undone.', 'confirmTitle' => 'Delete Record?', 'confirmLabel' => 'Delete', 'danger' => true],
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$p['rows']): ?>
          <tr><td colspan="6"><?= empty_state($q !== '' ? 'No materials match your search' : 'No materials added yet') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($p) : '' ?>
      </div>
<?php layout_end();
