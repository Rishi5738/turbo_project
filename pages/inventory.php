<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

// legacy STATE.invTab
if (get('tab') === '' && get('invTab') !== '') $_GET['tab'] = get('invTab');
$tab = in_array(get('tab'), ['raw', 'finished', 'tools'], true) ? get('tab') : 'raw';
$source = in_array(get('source'), ['po', 'ms'], true) ? get('source') : 'po';
$co = current_company();

$listUrl = url('inventory', ['tab' => $tab]);
$coll = ['raw' => 'rawMaterials', 'finished' => 'finishedInventory', 'tools' => 'tools'][$tab];
$detailPage = ['raw' => 'rawmaterialdetail', 'finished' => 'finisheditemdetail', 'tools' => 'tooldetail'][$tab];
$formPage = ['raw' => 'materialform', 'finished' => 'finishedform', 'tools' => 'toolform'][$tab];

if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $r = stock_own($coll, post('id'));
    if (!$r) {
        flash_error('Record not found.');
    } else {
        db_delete($coll, $r['id']);
        flash_success('Deleted');
    }
    redirect($listUrl);
}

// ---- data ----
$raw = db_scoped('rawMaterials');
$fin = db_scoped('finishedInventory');
$tools = db_scoped('tools');
$current = ['raw' => $raw, 'finished' => $fin, 'tools' => $tools][$tab];

function inv_state_badge(string $state): string {
    $cls = ['low' => 'badge-red', 'high' => 'badge-amber', 'life' => 'badge-red'][$state] ?? 'badge-green';
    return '<span class="badge-pp ' . $cls . '">' . h(stock_state_text($state)) . '</span>';
}

// ---- exports ----
$export = get('export');
if ($export === 'csv' || $export === 'print') {
    if ($tab === 'raw') {
        $headers = ['Raw Material Code', 'Material Name', 'Current Stock', 'Unit', 'Low Stock Level', 'Cost / Unit (₹)', 'Total Value (₹)', 'Status'];
        $rows = [];
        foreach ($raw as $r) {
            $stock = (float)($r['currentStock'] ?? 0);
            $cost = (float)($r['costPerUnit'] ?? ($r['cost'] ?? 0));
            $rows[] = [
                $r['id'] ?? '',
                $r['name'] ?? '',
                $stock,
                $r['unit'] ?? '',
                $r['reorderLevel'] ?? 0,
                $cost,
                $stock * $cost,
                stock_state_text(stock_raw_state($r))
            ];
        }
        $file = $co['code'] . '_RawMaterialStock.csv';
        $pTitle = 'Raw Material Stock List';
        $pHeaders = ['#', 'Material', 'Current Stock', 'Low Stock Level', 'Status'];
        $pRows = [];
        foreach ($raw as $i => $r) {
            $u = $r['unit'] ?? '';
            $pRows[] = [$i + 1, h($r['name']), h(stock_in($r['currentStock'] ?? 0) . ' ' . $u), h(stock_in($r['reorderLevel'] ?? 0) . ' ' . $u),
                stock_state_text(stock_raw_state($r))];
        }
    } elseif ($tab === 'finished') {
        $headers = ['Item Code', 'Product Name', 'Current Stock', 'Unit', 'Low Stock Level', 'High Stock Level', 'Cost / Unit (₹)', 'Total Value (₹)', 'Status'];
        $rows = [];
        foreach ($fin as $f) {
            $stock = (float)($f['currentStock'] ?? 0);
            $cost = (float)($f['costPerUnit'] ?? ($f['rate'] ?? ($f['cost'] ?? 0)));
            $rows[] = [
                $f['id'] ?? '',
                $f['name'] ?? '',
                $stock,
                $f['unit'] ?? '',
                $f['lowStockLevel'] ?? '-',
                $f['highStockLevel'] ?? '-',
                $cost,
                $stock * $cost,
                stock_state_text(stock_fin_state($f))
            ];
        }
        $file = $co['code'] . '_FinishedGoodsStock.csv';
        $pTitle = 'Finished Goods Stock List';
        $pHeaders = ['#', 'Product', 'Current Stock', 'Unit', 'Low Stock Level', 'High Stock Level', 'Status'];
        $pRows = [];
        foreach ($fin as $i => $f) {
            $u = $f['unit'] ?? '';
            $hasLow = isset($f['lowStockLevel']) && $f['lowStockLevel'] !== '';
            $hasHigh = isset($f['highStockLevel']) && $f['highStockLevel'] !== '';
            $pRows[] = [$i + 1, h($f['name']), h(stock_in($f['currentStock'] ?? 0)), h($u),
                $hasLow ? h(stock_n($f['lowStockLevel'])) : '-', $hasHigh ? h(stock_n($f['highStockLevel'])) : '-',
                stock_state_text(stock_fin_state($f))];
        }
    } else {
        $headers = ['Tool Code', 'Tool Name', 'Category', 'Machine Type', 'Current Stock', 'Unit', 'Low Stock Level', 'High Stock Level', 'Rated Life (Hrs)', 'Used Life (Hrs)', 'Life Used %', 'Cost / Unit (₹)', 'Status'];
        $rows = [];
        foreach ($tools as $t) {
            $p = stock_life_pct($t);
            $cost = (float)($t['cost'] ?? ($t['rate'] ?? 0));
            $rows[] = [
                $t['id'] ?? '',
                $t['name'] ?? '',
                ($t['category'] ?? '') ?: '-',
                ($t['machineType'] ?? '') ?: '-',
                $t['currentStock'] ?? 0,
                ($t['unit'] ?? '') ?: 'Pcs',
                $t['lowStockLevel'] ?? 0,
                stock_truthy($t['highStockLevel'] ?? null) ? $t['highStockLevel'] : '-',
                $t['ratedLifeHours'] ?? ($t['ratedLife'] ?? '-'),
                $t['usedLifeHours'] ?? ($t['usedLife'] ?? '-'),
                $p !== null ? $p . '%' : '-',
                $cost,
                stock_state_text(stock_tool_state($t))
            ];
        }
        $file = $co['code'] . '_ToolsInventory.csv';
        $pTitle = 'Tools Inventory List';
        $pHeaders = ['#', 'Tool', 'Category', 'Machine Type', 'Current Stock', 'Low Stock', 'High Stock', 'Life Used', 'Status'];
        $pRows = [];
        foreach ($tools as $i => $t) {
            $p = stock_life_pct($t);
            $pRows[] = [$i + 1, h($t['name']), h(($t['category'] ?? '') ?: '-'), h(($t['machineType'] ?? '') ?: '-'),
                h(stock_n($t['currentStock'] ?? 0) . ' ' . (($t['unit'] ?? '') ?: 'Pcs')),
                h(stock_n($t['lowStockLevel'] ?? 0)),
                stock_truthy($t['highStockLevel'] ?? null) ? h(stock_n($t['highStockLevel'])) : '-',
                $p !== null ? $p . '%' : '-', stock_state_text(stock_tool_state($t))];
        }
    }
    if ($export === 'csv') csv_download($file, $headers, $rows);
    print_document($pTitle, $pHeaders, $pRows);
}

$addBtn = ['raw' => null, 'finished' => ['Add Finished Product', 'finishedform'], 'tools' => ['Add Tool', 'toolform']][$tab];

layout_start('inventory');

// ---- Search + Status filter ----
$q = trim((string)get('q', ''));
$status = (string)get('status', '');
$stateFn = ['raw' => 'stock_raw_state', 'finished' => 'stock_fin_state', 'tools' => 'stock_tool_state'][$tab];

$filtered = array_values(array_filter($current, function ($item) use ($q, $status, $stateFn) {
    if ($status !== '' && $stateFn($item) !== $status) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($item['name'] ?? '') . ' ' . ($item['id'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
$statusOptions = ['' => 'All Status', 'low' => 'Low Stock', 'high' => 'High Stock', 'ok' => 'OK'];
if ($tab === 'tools') $statusOptions = ['' => 'All Status', 'low' => 'Low Stock', 'high' => 'High Stock', 'life' => 'Life End', 'ok' => 'OK'];
?>
    <div class="page-head">
      <div><h3>Inventory / Stock</h3><div class="desc"><?= h($co['name']) ?> &middot; raw material, finished goods &amp; tool stock</div></div>
      <div class="page-head-right d-flex gap-2">
        <?php if ($source === 'po'): ?>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'], ['page'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
        <?php if ($tab === 'raw'): ?>
        <a class="btn-soft" href="<?= h(url('materials')) ?>" style="text-decoration:none"><i class="fa-solid fa-boxes-packing me-1"></i>Manage in Material Master</a>
        <?php else: ?>
        <a class="btn btn-pp" href="<?= h(url($addBtn[1])) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i><?= h($addBtn[0]) ?></a>
        <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?= tabs_html(['po' => 'Purchase Orders - Inventory', 'ms' => 'Material Supply - Inventory'], 'source', $source) ?>

<?php if ($source === 'po'): ?>
    <?= tabs_html(['raw' => 'Raw Material', 'finished' => 'Finished Goods', 'tools' => 'Tools'], 'tab', $tab) ?>

    <?= filter_bar_html('Search by name or code…', [
        ['param' => 'status', 'label' => 'Status', 'options' => $statusOptions],
    ]) ?>

    <div id="invTabContent">
<?php if ($tab === 'raw'): ?>
<div class="card-pp card-flush"><table class="pp-table">
    <thead><tr>
      <th style="width:45px">S.No</th>
      <th style="min-width:180px">Material</th>
      <th style="white-space:nowrap">Current Stock</th>
      <th style="white-space:nowrap">Low Stock Level</th>
      <th style="width:125px;text-align:center;white-space:nowrap">Status</th>
      <th style="width:85px;text-align:right;white-space:nowrap">Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($p['rows'] as $i => $r):
        $st = stock_raw_state($r);
        $u = $r['unit'] ?? '';
        $view = url('rawmaterialdetail', ['id' => $r['id']]);
        $incoming = purchasing_material_incoming_qty($co['id'], $r['id']);
    ?>
      <tr data-href="<?= h($view) ?>"<?= $st === 'low' ? ' class="low-stock-row"' : '' ?>>
        <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
        <td><a href="<?= h($view) ?>" style="color:inherit;text-decoration:none"><?= h($r['name'] ?? '') ?></a></td>
        <td><span class="mono"><?= h(stock_in($r['currentStock'] ?? 0)) ?> <?= h($u) ?></span>
          <?php if ($incoming > 0): ?><div style="font-size:10.5px;color:var(--pp-blue);font-weight:600">+<?= h(stock_in($incoming)) ?> on order</div><?php endif; ?>
        </td>
        <td class="mono"><?= h(stock_in($r['reorderLevel'] ?? 0)) ?> <?= h($u) ?></td>
        <td style="text-align:center;white-space:nowrap"><?= inv_state_badge($st) ?></td>
        <td style="white-space:nowrap;text-align:right;width:85px">
          <?php
            // No "Edit" here on purpose: editing straight from Inventory/Stock let a raw currentStock
            // number be overwritten with no audit trail. A wrong received quantity is corrected via
            // GRN -> Purchase Orders - GRN -> Edit on the specific GRN row instead (purchasing_grn_edit()),
            // which adjusts the stock balance by the exact delta and keeps the ledger in sync. Name/unit/
            // reorder-level edits still happen in Material Master ("Manage in Material Master" above).
          ?>
          <?= action_menu([
              ['label' => 'View', 'icon' => 'fa-eye', 'href' => $view],
              ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('inventory', ['tab' => 'raw']), 'fields' => ['action' => 'delete_confirmed', 'id' => $r['id']], 'confirm' => 'Delete "' . ($r['name'] ?? '') . '"? This cannot be undone.', 'confirmTitle' => 'Delete Record?', 'confirmLabel' => 'Delete', 'danger' => true],
          ]) ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$p['rows']): ?>
      <tr><td colspan="6"><?= empty_state($q !== '' || $status !== '' ? 'No raw materials match your search' : 'No raw materials tracked') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  <?= $filtered ? pager_html($p) : '' ?>
  </div>
<?php elseif ($tab === 'finished'): ?>
<div class="card-pp card-flush"><table class="pp-table">
    <thead><tr>
      <th style="width:45px">S.No</th>
      <th style="min-width:180px">Product</th>
      <th style="white-space:nowrap">Current Stock</th>
      <th style="white-space:nowrap">Unit</th>
      <th style="white-space:nowrap">Low Stock Level</th>
      <th style="white-space:nowrap">High Stock Level</th>
      <th style="width:125px;text-align:center;white-space:nowrap">Status</th>
      <th style="width:85px;text-align:right;white-space:nowrap">Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($p['rows'] as $i => $f):
        $st = stock_fin_state($f);
        $view = url('finisheditemdetail', ['id' => $f['id']]);
        $hasLow = isset($f['lowStockLevel']) && $f['lowStockLevel'] !== '';
        $hasHigh = isset($f['highStockLevel']) && $f['highStockLevel'] !== '';
    ?>
      <tr data-href="<?= h($view) ?>"<?= $st === 'low' ? ' class="low-stock-row"' : '' ?>>
        <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
        <td><a href="<?= h($view) ?>" style="color:inherit;text-decoration:none"><?= h($f['name'] ?? '') ?></a></td>
        <td class="mono"><?= h(stock_in($f['currentStock'] ?? 0)) ?></td><td><?= h($f['unit'] ?? '') ?></td>
        <td class="mono"><?= $hasLow ? h(stock_n($f['lowStockLevel'])) : '-' ?></td>
        <td class="mono"><?= $hasHigh ? h(stock_n($f['highStockLevel'])) : '-' ?></td>
        <td style="text-align:center;white-space:nowrap"><?= inv_state_badge($st) ?></td>
        <td style="white-space:nowrap;text-align:right;width:85px">
          <?= action_menu([
              ['label' => 'View', 'icon' => 'fa-eye', 'href' => $view],
              ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('finishedform', ['id' => $f['id']])],
              ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('inventory', ['tab' => 'finished']), 'fields' => ['action' => 'delete_confirmed', 'id' => $f['id']], 'confirm' => 'Delete "' . ($f['name'] ?? '') . '"? This cannot be undone.', 'confirmTitle' => 'Delete Record?', 'confirmLabel' => 'Delete', 'danger' => true],
          ]) ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$p['rows']): ?>
      <tr><td colspan="8"><?= empty_state($q !== '' || $status !== '' ? 'No finished goods match your search' : 'No finished goods tracked') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  <?= $filtered ? pager_html($p) : '' ?>
  </div>
<?php else: ?>
<div class="card-pp card-flush"><table class="pp-table">
    <thead><tr>
      <th style="width:45px">S.No</th>
      <th style="min-width:180px">Tool</th>
      <th style="white-space:nowrap">Category</th>
      <th style="white-space:nowrap">Machine Type</th>
      <th style="white-space:nowrap">Current Stock</th>
      <th style="white-space:nowrap">Low Stock</th>
      <th style="white-space:nowrap">High Stock</th>
      <th style="white-space:nowrap">Life Used</th>
      <th style="width:125px;text-align:center;white-space:nowrap">Status</th>
      <th style="width:85px;text-align:right;white-space:nowrap">Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($p['rows'] as $i => $t):
        $st = stock_tool_state($t);
        $lp = stock_life_pct($t);
        $view = url('tooldetail', ['id' => $t['id']]);
    ?>
      <tr data-href="<?= h($view) ?>"<?= $st === 'low' ? ' class="low-stock-row"' : '' ?>>
        <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
        <td><a href="<?= h($view) ?>" style="color:inherit;text-decoration:none"><?= h($t['name'] ?? '') ?></a></td>
        <td><?= h(($t['category'] ?? '') ?: '-') ?></td><td><?= h(($t['machineType'] ?? '') ?: '-') ?></td>
        <td class="mono"><?= h(stock_n($t['currentStock'] ?? 0)) ?> <?= h(($t['unit'] ?? '') ?: 'Pcs') ?></td>
        <td class="mono"><?= h(stock_n($t['lowStockLevel'] ?? 0)) ?></td>
        <td class="mono"><?= stock_truthy($t['highStockLevel'] ?? null) ? h(stock_n($t['highStockLevel'])) : '-' ?></td>
        <td class="mono"><?= $lp !== null ? h($lp) . '%' : '-' ?></td>
        <td style="text-align:center;white-space:nowrap"><?= inv_state_badge($st) ?></td>
        <td style="white-space:nowrap;text-align:right;width:85px">
          <?= action_menu([
              ['label' => 'View', 'icon' => 'fa-eye', 'href' => $view],
              ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('toolform', ['id' => $t['id']])],
              ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('inventory', ['tab' => 'tools']), 'fields' => ['action' => 'delete_confirmed', 'id' => $t['id']], 'confirm' => 'Delete "' . ($t['name'] ?? '') . '"? This cannot be undone.', 'confirmTitle' => 'Delete Record?', 'confirmLabel' => 'Delete', 'danger' => true],
          ]) ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$p['rows']): ?>
      <tr><td colspan="10"><?= empty_state($q !== '' || $status !== '' ? 'No tools match your search' : 'No tools tracked yet', 'fa-screwdriver-wrench') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  <?= $filtered ? pager_html($p) : '' ?>
  </div>
<?php endif; ?>
    </div>
<?php else:
    // Material Supply's own stock on hand: the customer's material that's been Received and Stored
    // (msGrn rows with status 'stocked') minus whatever's since gone back to the customer (msReturns) -
    // deliberately never mixed into rawMaterials' own stock, see ms_grn_apply_received() in purchasing.php.
    $onHand = [];
    foreach (db_scoped('msGrn') as $g) {
        if (($g['status'] ?? '') !== 'stocked') continue;
        $key = ($g['soId'] ?? '') . '|' . ($g['item'] ?? '') . '|' . ($g['unit'] ?? 'Kg');
        if (!isset($onHand[$key])) $onHand[$key] = ['soId' => $g['soId'] ?? '', 'item' => $g['item'] ?? '', 'unit' => $g['unit'] ?? 'Kg', 'qty' => 0.0];
        $onHand[$key]['qty'] += (float)($g['qty'] ?? 0);
    }
    foreach (db_scoped('msReturns') as $r) {
        $key = ($r['soId'] ?? '') . '|' . ($r['item'] ?? '') . '|' . ($r['unit'] ?? 'Kg');
        if (isset($onHand[$key])) $onHand[$key]['qty'] -= (float)($r['qty'] ?? 0);
    }
    $onHand = array_values(array_filter($onHand, fn($o) => round($o['qty'], 3) > 0.0001));
    usort($onHand, fn($a, $b) => strcmp($a['soId'], $b['soId']) ?: strcasecmp($a['item'], $b['item']));

    // Current Stock = On Hand minus whatever's already been issued out to a job card (production.php's
    // "Issue Material" feature, which draws from these same Material Supply lines) - so this reflects
    // what's actually still available, not just the total ever received.
    $issuedByGroup = [];
    foreach (db_scoped('jobCards') as $jIssued) {
        foreach ($jIssued['materialIssues'] ?? [] as $mi) {
            if (empty($mi['msId'])) continue;
            $mSrc = db_find('materialSupplies', $mi['msId']);
            if (!$mSrc) continue;
            $issuedKey = ($mSrc['soId'] ?? '') . '|' . ($mi['materialName'] ?? '') . '|' . ($mi['unit'] ?? 'Kg');
            $issuedByGroup[$issuedKey] = ($issuedByGroup[$issuedKey] ?? 0) + (float)($mi['qty'] ?? 0);
        }
    }
    foreach ($onHand as &$oRow) {
        $oKey = $oRow['soId'] . '|' . $oRow['item'] . '|' . $oRow['unit'];
        $oRow['currentStock'] = round($oRow['qty'] - ($issuedByGroup[$oKey] ?? 0), 2);
    }
    unset($oRow);

    $msCustomerNamesInv = [];
    foreach (db_scoped('saleOrders') as $msSo) {
        $msCust = purchasing_customer($msSo['customerId'] ?? '');
        $msCustomerNamesInv[$msSo['id']] = $msCust['name'] ?? '-';
    }

    $qInv = trim((string)get('q', ''));
    $onHandFiltered = $qInv === '' ? $onHand : array_values(array_filter($onHand, function ($o) use ($qInv, $msCustomerNamesInv) {
        $needle = mb_strtolower($qInv);
        $hay = mb_strtolower($o['soId'] . ' ' . $o['item'] . ' ' . ($msCustomerNamesInv[$o['soId']] ?? ''));
        return str_contains($hay, $needle);
    }));
    $pInv = paginate($onHandFiltered, 10);
    ?>
    <?= filter_bar_html('Search by SO No., customer or material…', []) ?>
    <div class="card-pp card-flush"><table class="pp-table">
        <thead><tr>
          <th style="width:45px">S.No</th><th>SO No.</th><th>Customer</th><th style="min-width:180px">Material</th>
          <th style="white-space:nowrap">On Hand</th><th style="white-space:nowrap">Current Stock</th><th style="width:100px;text-align:right">Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($pInv['rows'] as $i => $o): ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $pInv['start'] + $i + 1 ?></td>
            <td class="mono"><?php if ($o['soId'] !== ''): ?><a href="<?= h(url('saleorderdetail', ['id' => $o['soId']])) ?>" style="color:inherit;text-decoration:none"><?= h($o['soId']) ?></a><?php else: ?>-<?php endif; ?></td>
            <td><?= h($msCustomerNamesInv[$o['soId']] ?? '-') ?></td>
            <td><?= h($o['item']) ?></td>
            <td class="mono"><?= h(purchasing_num($o['qty'])) ?> <?= h($o['unit']) ?></td>
            <td class="mono" style="font-weight:700"><?= h(purchasing_num($o['currentStock'])) ?> <?= h($o['unit']) ?></td>
            <td style="text-align:right"><a class="btn-soft" href="<?= h(url('grn', ['tab' => 'grn', 'source' => 'ms', 'q' => $o['soId']])) ?>" style="text-decoration:none;font-size:11px">View GRNs</a></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pInv['rows']): ?>
          <tr><td colspan="7"><?= empty_state($qInv !== '' ? 'No customer-supplied material matches your search' : 'No customer-supplied material currently in stores - use Store Inventory on a Material Supply entry once it\'s received') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $onHandFiltered ? pager_html($pInv) : '' ?>
    </div>
<?php endif; ?>
<?php layout_end();
