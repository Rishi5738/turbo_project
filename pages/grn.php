<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();
$source = in_array(get('source'), ['po', 'ms'], true) ? get('source') : 'po';
$tab = in_array(get('tab'), ['grn', 'movements'], true) ? get('tab') : 'grn';

if (is_post() && post('action') === 'store_inventory') {
    csrf_verify();
    try {
        // A Material Supply GRN row's id always starts with "MSGRN-" (see ms_receive_goods()) - a
        // Purchase Order GRN row's id never does, so the prefix alone tells the two apart safely.
        $isMs = str_starts_with((string)post('id'), 'MSGRN-');
        $res = $isMs ? ms_grn_apply_received(post('id')) : purchasing_grn_apply_received(post('id'));
        flash_success('Stored to Inventory: ' . purchasing_num($res['qty']) . ($isMs ? '' : ' Kg') . ' added to stock.');
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
    }
    redirect(url('grn', ['tab' => $tab, 'source' => $source]));
}
if (is_post() && post('action') === 'delete_grn') {
    csrf_verify();
    try {
        // Deletes only this one GRN record - never the Purchase Order it was logged against, and never
        // any other GRN; see purchasing_grn_delete() for exactly what it reverses/touches.
        purchasing_grn_delete(post('id'));
        flash_success('GRN record deleted.');
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
    }
    redirect(url('grn', ['tab' => 'grn', 'source' => 'po']));
}
if (is_post() && post('action') === 'edit_grn') {
    csrf_verify();
    try {
        $isMs = str_starts_with((string)post('id'), 'MSGRN-');
        if ($isMs) ms_grn_edit(post('id'), trim((string)post('date')), (string)post('qty'), (string)post('invoiceNo'), (string)post('remarks'));
        else purchasing_grn_edit(post('id'), trim((string)post('date')), (string)post('qty'), (string)post('invoiceNo'), (string)post('remarks'));
        flash_success('GRN updated.');
    } catch (Throwable $ex) {
        flash_error($ex->getMessage());
    }
    // "Inspection Edit" (pages/grninspection.php) posts here with returnTo=inspection so Save takes the
    // user back to that same GRN's Inspection page instead of this list - the id is re-read from post(),
    // never trusted from a free-text redirect URL.
    if (post('returnTo') === 'inspection' && post('id') !== '') {
        redirect(url('grninspection', ['id' => post('id')]));
    }
    redirect(url('grn', ['tab' => $tab, 'source' => $source]));
}

$materialNames = [];
foreach (db_scoped('rawMaterials') as $m) $materialNames[$m['id']] = $m['name'] ?? '';
$vendorNames = [];
foreach (db_scoped('vendors') as $v) $vendorNames[$v['id']] = $v['name'] ?? '';
$msCustomerNames = [];
foreach (db_scoped('materialSupplies') as $msRec) {
    $name = '-';
    if (!empty($msRec['soId'])) {
        $msSo = db_find('saleOrders', $msRec['soId']);
        if ($msSo) { $msCust = purchasing_customer($msSo['customerId'] ?? ''); if ($msCust) $name = $msCust['name'] ?? '-'; }
    }
    $msCustomerNames[$msRec['id']] = $name;
}

layout_start('grn');
?>
    <div class="page-head">
      <div><h3>GRN &mdash; Goods Receipt Notes</h3><div class="desc"><?= h($co['name']) ?> &middot; inward receipts against purchase orders, and stock IN/OUT movements</div></div>
    </div>
    <?= tabs_html(['po' => 'Purchase Orders - GRN', 'ms' => 'Material Supply - GRN'], 'source', $source) ?>
    <?= tabs_html(['grn' => 'Goods Receipts', 'movements' => 'Stock Movements (IN/OUT)'], 'tab', $tab) ?>

<?php if ($tab === 'grn' && $source === 'po'):
    // A return against a receipt (purchasing_grn_deduct()) creates its own kind=return row so it's
    // never lost from the data - but here on the list, its amount is rolled back onto its original
    // receipt's own row (Returned Qty column, via purchasing_grn_total_returned()) instead of showing
    // as a second, separate line.
    $all = array_values(array_filter(db_scoped('grn'), fn($g) => ($g['kind'] ?? '') !== 'return'));
    usort($all, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

    $q = trim((string)get('q', ''));
    $status = (string)get('status', '');
    $dateFrom = (string)get('receivedFrom', '');
    $dateTo = (string)get('receivedTo', '');
    $filtered = array_values(array_filter($all, function ($g) use ($q, $status, $dateFrom, $dateTo, $materialNames, $vendorNames) {
        if ($status !== '' && ($g['status'] ?? 'pending_stock') !== $status) return false;
        $gd = (string)($g['date'] ?? '');
        if ($dateFrom !== '' && ($gd === '' || $gd < $dateFrom)) return false;
        if ($dateTo !== '' && ($gd === '' || $gd > $dateTo)) return false;
        if ($q === '') return true;
        $needle = mb_strtolower($q);
        $hay = mb_strtolower(($g['id'] ?? '') . ' ' . ($g['poId'] ?? '') . ' ' . ($vendorNames[$g['vendorId'] ?? ''] ?? '') . ' ' . ($materialNames[$g['materialId'] ?? ''] ?? ($g['item'] ?? '')));
        return str_contains($hay, $needle);
    }));
    $pg = paginate($filtered, 15);
    ?>
    <?= filter_bar_html('Search by GRN No., PO No., vendor or item…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'pending_stock' => 'Pending Stock', 'stocked' => 'Stocked']],
    ], 'q', [], [
        ['param' => 'received', 'label' => 'Received Date'],
    ]) ?>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr>
          <th style="width:4%">S.No</th><th>GRN No.</th><th>PO No.</th><th>Vendor</th><th>Received Date</th><th>Item</th>
          <th style="text-align:right">Received Qty</th><th style="text-align:right">Returned Qty</th><th>Status</th><th style="text-align:right">Actions</th>
        </tr></thead>
        <tbody id="grnTbody">
        <?php foreach ($pg['rows'] as $i => $g):
            $stocked = ($g['status'] ?? 'pending_stock') === 'stocked';
            $poUrl = url('purchaseorderdetail', ['id' => $g['poId'] ?? '']);
            $itemName = $materialNames[$g['materialId'] ?? ''] ?? ($g['item'] ?? '-');
            // Everything returned against this one receipt (its own separate kind=return row(s), see
            // purchasing_grn_deduct()), rolled back onto this row's own Returned Qty column.
            $returnedForThis = purchasing_grn_total_returned((string)($g['id'] ?? ''));
            // Status = COMPLETED once this one receipt's full quantity has been fully accounted for -
            // either Returned or moved to Inventory (storedQtyTotal, kept in sync by every "Store
            // Inventory" path, full or partial) - PENDING while some of it is still sitting received
            // but neither returned nor stored yet.
            $storedForThis = (float)($g['storedQtyTotal'] ?? 0);
            $completed = ($returnedForThis + $storedForThis) >= ((float)($g['qty'] ?? 0) - 0.0001);
        ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $pg['start'] + $i + 1 ?></td>
            <td class="mono" style="font-weight:600"><?= h($g['id'] ?? '') ?></td>
            <td class="mono"><a href="<?= h($poUrl) ?>" style="color:inherit;text-decoration:none"><?= h($g['poId'] ?? '') ?></a></td>
            <td><?= h($vendorNames[$g['vendorId'] ?? ''] ?? '-') ?></td>
            <td><?= h(!empty($g['date']) ? fmt_date($g['date']) : '-') ?></td>
            <td><?= h($itemName) ?></td>
            <td class="mono" style="text-align:right"><span class="text-success" style="font-weight:700">+<?= h(purchasing_num($g['qty'] ?? 0)) ?> Kg</span></td>
            <td class="mono" style="text-align:right"><?= $returnedForThis > 0 ? '-' . h(purchasing_num($returnedForThis)) . ' Kg' : '-' ?></td>
            <td><span class="badge-pp <?= $completed ? 'badge-green' : 'badge-amber' ?>"><?= $completed ? 'COMPLETED' : 'PENDING' ?></span></td>
            <td style="white-space:nowrap;text-align:right">
              <?php
                // Raise Return and Store Inventory are no longer in this three-dot menu - both are
                // still reachable from the Inspection screen (pages/grninspection.php), which already
                // hosts its own independent Raise Return and Store Inventory sections.
                $menuItems = [
                  ['label' => 'View Purchase Order', 'icon' => 'fa-eye', 'href' => $poUrl],
                  !$completed ? ['label' => 'Inspection', 'icon' => 'fa-clipboard-check', 'href' => url('grninspection', ['id' => $g['id']])] : null,
                  ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => url('grninspection', ['id' => $g['id'], 'edit' => 1])],
                  ['label' => 'Delete', 'icon' => 'fa-trash', 'post' => url('grn', ['tab' => 'grn', 'source' => 'po']), 'fields' => ['action' => 'delete_grn', 'id' => $g['id'] ?? ''], 'confirm' => 'Are you sure you want to delete GRN ' . ($g['id'] ?? '') . '? This removes only this receipt - it reverses any stock it already added, but leaves purchase order ' . ($g['poId'] ?? '') . ' and every other GRN untouched.', 'confirmTitle' => 'Delete GRN Record?', 'confirmLabel' => 'Delete', 'danger' => true],
                ];
              ?>
              <?= action_menu($menuItems) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pg['rows']): ?>
          <tr><td colspan="10"><?= empty_state($q !== '' || $status !== '' ? 'No GRN records match your search' : 'No goods receipts recorded yet &mdash; use "Receive Goods" on a Purchase Order to create one') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($pg) : '' ?>
    </div>

<?php elseif ($tab === 'grn' && $source === 'ms'):
    $all = db_scoped('msGrn');
    usort($all, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

    $q = trim((string)get('q', ''));
    $status = (string)get('status', '');
    $dateFrom = (string)get('receivedFrom', '');
    $dateTo = (string)get('receivedTo', '');
    $filtered = array_values(array_filter($all, function ($g) use ($q, $status, $dateFrom, $dateTo, $msCustomerNames) {
        if ($status !== '' && ($g['status'] ?? 'pending_stock') !== $status) return false;
        $gd = (string)($g['date'] ?? '');
        if ($dateFrom !== '' && ($gd === '' || $gd < $dateFrom)) return false;
        if ($dateTo !== '' && ($gd === '' || $gd > $dateTo)) return false;
        if ($q === '') return true;
        $needle = mb_strtolower($q);
        $hay = mb_strtolower(($g['id'] ?? '') . ' ' . ($g['materialSupplyId'] ?? '') . ' ' . ($g['soId'] ?? '') . ' ' . ($msCustomerNames[$g['materialSupplyId'] ?? ''] ?? '') . ' ' . ($g['item'] ?? ''));
        return str_contains($hay, $needle);
    }));
    $pg = paginate($filtered, 15);
    ?>
    <?= filter_bar_html('Search by GRN No., MS No., SO No., customer or item…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'pending_stock' => 'Pending Stock', 'stocked' => 'Stocked']],
    ], 'q', [], [
        ['param' => 'received', 'label' => 'Received Date'],
    ]) ?>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr>
          <th style="width:4%">S.No</th><th>GRN No.</th><th>MS No.</th><th>SO No.</th><th>Customer</th><th>Received Date</th><th>Item</th>
          <th style="text-align:right">Received Qty</th><th style="text-align:right">Returned Qty</th><th>Status</th><th style="text-align:right">Actions</th>
        </tr></thead>
        <tbody id="msGrnTbody">
        <?php foreach ($pg['rows'] as $i => $g):
            $stocked = ($g['status'] ?? 'pending_stock') === 'stocked';
            // Mirrors the Purchase Order GRN list's own COMPLETED gate: nothing left to inspect once
            // this row is stocked, or its own remaining qty has been fully returned (shrunk to 0 by
            // ms_grn_deduct() via the Inspection screen).
            $msCompleted = $stocked || (float)($g['qty'] ?? 0) <= 0.0001;
            $msUrl = url('materialsupplydetail', ['id' => $g['materialSupplyId'] ?? '']);
            $itemName = $g['item'] ?? '-';
            $m = db_find('materialSupplies', $g['materialSupplyId'] ?? '');
            $editMaxQty = (float)($g['qty'] ?? 0);
            if ($m) {
                $lines = ms_line_items($m);
                $lineQty = (float)($lines[(int)($g['lineIndex'] ?? 0)]['qty'] ?? 0);
                $otherReceived = 0.0;
                foreach (($m['receipts'] ?? []) as $rc) {
                    if (($rc['id'] ?? '') !== $g['id'] && (int)($rc['lineIndex'] ?? -1) === (int)($g['lineIndex'] ?? 0)) $otherReceived += (float)($rc['qty'] ?? 0);
                }
                $editMaxQty = max((float)($g['qty'] ?? 0), round($lineQty - $otherReceived, 3));
            }
        ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $pg['start'] + $i + 1 ?></td>
            <td class="mono" style="font-weight:600"><?= h($g['id'] ?? '') ?></td>
            <td class="mono"><a href="<?= h($msUrl) ?>" style="color:inherit;text-decoration:none"><?= h($g['materialSupplyId'] ?? '') ?></a></td>
            <td class="mono"><?= h($g['soId'] ?? '') ?: '-' ?></td>
            <td><?= h($msCustomerNames[$g['materialSupplyId'] ?? ''] ?? '-') ?></td>
            <td><?= h(!empty($g['date']) ? fmt_date($g['date']) : '-') ?></td>
            <td><?= h($itemName) ?></td>
            <td class="mono text-success" style="text-align:right;font-weight:700">+<?= h(purchasing_num($g['qty'] ?? 0)) ?> <?= h($g['unit'] ?? 'Kg') ?></td>
            <td class="mono" style="text-align:right"><?= (float)($g['returnedQty'] ?? 0) > 0 ? '-' . h(purchasing_num($g['returnedQty'])) . ' ' . h($g['unit'] ?? 'Kg') : '-' ?></td>
            <td><span class="badge-pp <?= $stocked ? 'badge-green' : 'badge-amber' ?>"><?= $stocked ? 'STOCKED' : 'PENDING STOCK' ?></span></td>
            <td style="white-space:nowrap;text-align:right">
              <?= action_menu([
                  ['label' => 'View Material Supply', 'icon' => 'fa-eye', 'href' => $msUrl],
                  !$msCompleted ? ['label' => 'Inspection', 'icon' => 'fa-clipboard-check', 'href' => url('msgrninspection', ['id' => $g['id']])] : null,
                  !$stocked ? ['label' => 'Edit', 'icon' => 'fa-pen', 'href' => '#', 'class' => 'grn-edit', 'data' => [
                      'id' => $g['id'], 'item' => $itemName, 'date' => $g['date'] ?? '', 'qty' => purchasing_num($g['qty'] ?? 0),
                      'maxqty' => purchasing_num($editMaxQty), 'invoiceno' => $g['invoiceNo'] ?? '', 'remarks' => $g['remarks'] ?? '',
                      'stocked' => $stocked ? 'true' : 'false',
                  ]] : null,
              ]) ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pg['rows']): ?>
          <tr><td colspan="11"><?= empty_state($q !== '' || $status !== '' ? 'No GRN records match your search' : 'No goods receipts recorded yet &mdash; use "Receive Goods" on a Material Supply entry to create one') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filtered ? pager_html($pg) : '' ?>
    </div>

<?php elseif ($tab === 'movements' && $source === 'ms'):
    // Material Supply's own IN/OUT ledger: an IN row straight from msGrn (stocked into the stores area),
    // and an OUT row whenever a job card issues Material-Supply-sourced material out of it
    // (pages/jobcarddetail.php's "Issue Material", see production_jc_material_supplies()/msLineKey) -
    // computed live from materialIssues rather than a stored ledger row, the same way the available
    // balance itself is computed live (production_ms_line_issued()), so this never drifts out of sync.
    // Returned-to-customer stock (msReturns) is deliberately left out of this tab - it has its own view
    // in the Returns module, and this tab stays focused on material received into, and used out of,
    // stores. Deliberately never touches rawMaterials or stockTransactions (that ledger is
    // company-owned stock only) - this is a read-only view over the customer-owned material's own movements.
    $msMoves = [];
    foreach (db_scoped('msGrn') as $g) {
        if (($g['status'] ?? 'pending_stock') !== 'stocked') continue;
        $msMoves[] = [
            'date' => (string)($g['date'] ?? ''), 'type' => 'in', 'item' => (string)($g['item'] ?? '-'),
            'unit' => (string)($g['unit'] ?? 'Kg'), 'qty' => (float)($g['qty'] ?? 0),
            'materialSupplyId' => (string)($g['materialSupplyId'] ?? ''), 'soId' => (string)($g['soId'] ?? ''),
            'grnId' => (string)($g['id'] ?? ''), 'jobCardId' => '', 'sortKey' => (string)($g['date'] ?? '') . ' ' . (string)($g['id'] ?? ''),
        ];
    }
    foreach (db_scoped('jobCards') as $jcRow) {
        foreach ($jcRow['materialIssues'] ?? [] as $mi) {
            if (empty($mi['msId'])) continue;
            $msSrc = db_find('materialSupplies', $mi['msId']);
            $msMoves[] = [
                'date' => (string)($mi['date'] ?? ''), 'type' => 'out', 'item' => (string)($mi['materialName'] ?? '-'),
                'unit' => (string)($mi['unit'] ?? 'Kg'), 'qty' => (float)($mi['qty'] ?? 0),
                'materialSupplyId' => $mi['msId'], 'soId' => (string)($msSrc['soId'] ?? ''),
                'grnId' => '', 'jobCardId' => (string)($jcRow['id'] ?? ''), 'sortKey' => (string)($mi['date'] ?? '') . ' ' . (string)($mi['id'] ?? ''),
            ];
        }
    }
    usort($msMoves, fn($a, $b) => strcmp($b['sortKey'], $a['sortKey']));

    $q = trim((string)get('q', ''));
    $type = (string)get('type', '');
    $dateFrom = (string)get('txFrom', '');
    $dateTo = (string)get('txTo', '');
    $filteredMoves = array_values(array_filter($msMoves, function ($mv) use ($q, $type, $dateFrom, $dateTo, $msCustomerNames) {
        if ($type !== '' && $mv['type'] !== $type) return false;
        if ($dateFrom !== '' && ($mv['date'] === '' || $mv['date'] < $dateFrom)) return false;
        if ($dateTo !== '' && ($mv['date'] === '' || $mv['date'] > $dateTo)) return false;
        if ($q === '') return true;
        $needle = mb_strtolower($q);
        $hay = mb_strtolower($mv['grnId'] . ' ' . $mv['jobCardId'] . ' ' . $mv['materialSupplyId'] . ' ' . $mv['soId'] . ' ' . ($msCustomerNames[$mv['materialSupplyId']] ?? '') . ' ' . $mv['item']);
        return str_contains($hay, $needle);
    }));
    $pgMv = paginate($filteredMoves, 15);
    ?>
    <?= filter_bar_html('Search by GRN No., MS No., SO No., customer or item…', [
        ['param' => 'type', 'label' => 'Type', 'options' => ['' => 'All Types', 'in' => 'IN (Stocked)', 'out' => 'OUT (Used in Production)']],
    ], 'q', [], [
        ['param' => 'tx', 'label' => 'Movement Date'],
    ]) ?>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr>
          <th style="width:4%">S.No</th><th>Date</th><th>Item</th><th style="text-align:right">Quantity</th><th>Type</th><th>Customer / Job Card</th><th>MS No.</th><th>SO No.</th><th style="text-align:right">Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($pgMv['rows'] as $i => $mv):
            $isIn = $mv['type'] === 'in';
            $msUrl = url('materialsupplydetail', ['id' => $mv['materialSupplyId']]);
        ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $pgMv['start'] + $i + 1 ?></td>
            <td><?= h($mv['date'] !== '' ? fmt_date($mv['date']) : '-') ?></td>
            <td><?= h($mv['item']) ?></td>
            <td class="mono <?= $isIn ? 'text-success' : 'text-danger' ?>" style="text-align:right;font-weight:700"><?= $isIn ? '+' : '-' ?><?= h(purchasing_num($mv['qty'])) ?> <?= h($mv['unit']) ?></td>
            <td><span class="badge-pp <?= $isIn ? 'badge-green' : 'badge-red' ?>"><?= $isIn ? 'IN' : 'OUT' ?></span></td>
            <td>
              <?php if (!empty($mv['jobCardId'])): ?>
              <a href="<?= h(url('jobcarddetail', ['id' => $mv['jobCardId']])) ?>" style="color:inherit;text-decoration:none"><span class="badge-pp badge-orange">Used in <?= h($mv['jobCardId']) ?></span></a>
              <?php else: ?><?= h($msCustomerNames[$mv['materialSupplyId']] ?? '-') ?><?php endif; ?>
            </td>
            <td class="mono"><?php if ($mv['materialSupplyId'] !== ''): ?><a href="<?= h($msUrl) ?>" style="color:inherit;text-decoration:none"><?= h($mv['materialSupplyId']) ?></a><?php else: ?>-<?php endif; ?></td>
            <td class="mono"><?= h($mv['soId']) ?: '-' ?></td>
            <td style="text-align:right"><a class="icon-btn" title="View Material Supply" href="<?= h($msUrl) ?>"><i class="fa-solid fa-eye"></i></a></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pgMv['rows']): ?>
          <tr><td colspan="9"><?= empty_state($q !== '' || $type !== '' ? 'No stock movements match your search' : 'No Material Supply stock movements recorded yet &mdash; use Store Inventory on a Goods Receipt to log one') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filteredMoves ? pager_html($pgMv) : '' ?>
    </div>
<?php elseif ($tab === 'movements' && $source === 'po'):
    // Every real stock-affecting event for raw materials, across every PO: an IN row when a GRN is
    // stocked, an OUT row when a job card issues GRN-sourced material to make a product
    // (pages/jobcarddetail.php). A GRN that's merely logged via Receive Goods but never stocked has no
    // row here - Goods Receipts already covers that case; this tab exists for the part Goods Receipts
    // can't show, the OUT side. Vendor-return OUT movements are deliberately left out of this tab (shown
    // instead in the Returns / Debit Note module) so this view stays focused on material used in production.
    $allTx = array_values(array_filter(db_scoped('stockTransactions'), fn($t) => ($t['type'] ?? '') === 'in' || !empty($t['jobCardId'])));
    usort($allTx, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

    $q = trim((string)get('q', ''));
    $type = (string)get('type', '');
    $dateFrom = (string)get('txFrom', '');
    $dateTo = (string)get('txTo', '');
    $filteredTx = array_values(array_filter($allTx, function ($t) use ($q, $type, $dateFrom, $dateTo, $materialNames, $vendorNames) {
        if ($type !== '' && ($t['type'] ?? '') !== $type) return false;
        $td = (string)($t['date'] ?? '');
        if ($dateFrom !== '' && ($td === '' || $td < $dateFrom)) return false;
        if ($dateTo !== '' && ($td === '' || $td > $dateTo)) return false;
        if ($q === '') return true;
        $needle = mb_strtolower($q);
        $hay = mb_strtolower(($t['grnId'] ?? '') . ' ' . ($t['poId'] ?? '') . ' ' . ($vendorNames[$t['vendorId'] ?? ''] ?? '') . ' ' . ($materialNames[$t['materialId'] ?? ''] ?? ($t['item'] ?? '')));
        return str_contains($hay, $needle);
    }));
    $pgTx = paginate($filteredTx, 15);
    ?>
    <?= filter_bar_html('Search by GRN No., PO No., vendor or item…', [
        ['param' => 'type', 'label' => 'Type', 'options' => ['' => 'All Types', 'in' => 'IN (Received)', 'out' => 'OUT (Used in Production)']],
    ], 'q', [], [
        ['param' => 'tx', 'label' => 'Movement Date'],
    ]) ?>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr>
          <th style="width:4%">S.No</th><th>Date</th><th>Item</th><th style="text-align:right">Quantity</th><th>Type</th><th>Vendor / Job Card</th><th>GRN No.</th><th>PO No.</th><th style="text-align:right">Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($pgTx['rows'] as $i => $t):
            $isIn = ($t['type'] ?? '') === 'in';
            $itemName = $materialNames[$t['materialId'] ?? ''] ?? ($t['item'] ?? '-');
            // Only an IN movement (goods received) traces back to an editable GRN; an OUT movement
            // (return) has its own edit flow in the Returns / Debit Note module instead.
            $txGrn = ($isIn && !empty($t['grnId'])) ? db_find('grn', $t['grnId']) : null;
            $txEditMaxQty = 0.0;
            if ($txGrn) {
                $txEditMaxQty = (float)($txGrn['qty'] ?? 0);
                $txPo = db_find('purchaseOrders', $txGrn['poId'] ?? '');
                if ($txPo) {
                    $txLineOrdered = 0.0;
                    foreach (purchasing_po_lines($txPo) as $line) {
                        if ((string)($line['materialId'] ?? '') === (string)($txGrn['materialId'] ?? '')) { $txLineOrdered = (float)($line['qty'] ?? 0); break; }
                    }
                    $txOtherReceived = 0.0;
                    foreach (($txPo['receipts'] ?? []) as $rc) {
                        if (($rc['id'] ?? '') !== $txGrn['id'] && (string)($rc['rawMaterialId'] ?? '') === (string)($txGrn['materialId'] ?? '')) $txOtherReceived += (float)($rc['qty'] ?? 0);
                    }
                    $txEditMaxQty = max((float)($txGrn['qty'] ?? 0), round($txLineOrdered - $txOtherReceived, 3));
                }
            }
        ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $pgTx['start'] + $i + 1 ?></td>
            <td><?= h(!empty($t['date']) ? fmt_date($t['date']) : '-') ?></td>
            <td><?= h($itemName) ?></td>
            <td class="mono <?= $isIn ? 'text-success' : 'text-danger' ?>" style="text-align:right;font-weight:700"><?= $isIn ? '+' : '-' ?><?= h(purchasing_num($t['qty'] ?? 0)) ?> Kg</td>
            <td><span class="badge-pp <?= $isIn ? 'badge-green' : 'badge-red' ?>"><?= $isIn ? 'IN' : 'OUT' ?></span></td>
            <td>
              <?php if (!empty($t['jobCardId'])): ?>
              <a href="<?= h(url('jobcarddetail', ['id' => $t['jobCardId']])) ?>" style="color:inherit;text-decoration:none"><span class="badge-pp badge-orange">Used in <?= h($t['jobCardId']) ?></span></a>
              <?php else: ?><?= h($vendorNames[$t['vendorId'] ?? ''] ?? '-') ?><?php endif; ?>
            </td>
            <td class="mono"><?= h($t['grnId'] ?? '-') ?></td>
            <td class="mono"><?php if (!empty($t['poId'])): ?><a href="<?= h(url('purchaseorderdetail', ['id' => $t['poId']])) ?>" style="color:inherit;text-decoration:none"><?= h($t['poId']) ?></a><?php else: ?>-<?php endif; ?></td>
            <td style="text-align:right">
              <?php if ($txGrn): ?>
              <a href="#" class="icon-btn grn-edit" title="Edit GRN" data-id="<?= h($txGrn['id']) ?>" data-item="<?= h($itemName) ?>" data-date="<?= h($txGrn['date'] ?? '') ?>" data-qty="<?= h(purchasing_num($txGrn['qty'] ?? 0)) ?>" data-maxqty="<?= h(purchasing_num($txEditMaxQty)) ?>" data-invoiceno="<?= h($txGrn['invoiceNo'] ?? '') ?>" data-remarks="<?= h($txGrn['remarks'] ?? '') ?>" data-stocked="true"><i class="fa-solid fa-pen"></i></a>
              <?php else: ?>-<?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pgTx['rows']): ?>
          <tr><td colspan="9"><?= empty_state($q !== '' || $type !== '' ? 'No stock movements match your search' : 'No stock movements recorded yet') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      <?= $filteredTx ? pager_html($pgTx) : '' ?>
    </div>
<?php endif; ?>
    <!-- Edit GRN Modal (shared by both tabs above) -->
    <div id="editGrnModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.45);z-index:9999;align-items:center;justify-content:center;backdrop-filter:blur(2px);">
      <div class="card-pp" style="max-width:460px;width:95%;margin:auto;max-height:90vh;overflow-y:auto;box-shadow:0 12px 32px rgba(0,0,0,0.22);border-radius:10px;padding:22px;background:#fff;">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;">
            <i class="fa-solid fa-pen" style="color:var(--pp-blue)"></i> Edit GRN
          </h5>
          <button type="button" class="icon-btn" id="closeEditGrnModalBtn" style="border:0;background:none;font-size:16px;cursor:pointer;">&times;</button>
        </div>
        <div id="editGrnSummary" style="background:var(--pp-stone-50,#f8fafc);border:1px solid var(--pp-stone-200,#e2e8f0);border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;line-height:1.6;">
          <div><b>GRN No:</b> <span id="editGrnId" class="mono" style="font-weight:700"></span></div>
          <div><b>Item:</b> <span id="editGrnItem"></span></div>
        </div>
        <form method="post" action="<?= h(url('grn', ['tab' => $tab, 'source' => $source])) ?>" id="editGrnForm">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="edit_grn">
          <input type="hidden" name="id" id="editGrnInputId" value="">
          <div class="row g-2 mb-3">
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIVED DATE *</label>
              <input type="date" class="form-control" name="date" id="editGrnInputDate" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label" style="font-weight:600;font-size:12px;">RECEIVED QTY (Kg) *</label>
              <input type="number" step="any" min="0" class="form-control" name="qty" id="editGrnInputQty" required>
              <div style="font-size:11px;color:var(--pp-stone-500);margin-top:3px;">Max <span id="editGrnMaxQty"></span> Kg - this item's own remaining pending, including what's already logged here.</div>
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">INVOICE / DC NO.</label>
            <input type="text" class="form-control" name="invoiceNo" id="editGrnInputInvoice" placeholder="e.g. INV-2026/01">
          </div>
          <div class="mb-3">
            <label class="form-label" style="font-weight:600;font-size:12px;">REMARKS / INSPECTION</label>
            <input type="text" class="form-control" name="remarks" id="editGrnInputRemarks" placeholder="Condition / Gate Entry">
          </div>
          <div id="editGrnStockedNote" style="display:none;font-size:11px;color:var(--pp-amber-dark,#b45309);background:var(--pp-amber-light,#fffbeb);border:1px solid var(--pp-amber,#f59e0b);border-radius:6px;padding:8px 10px;margin-bottom:12px;">
            <i class="fa-solid fa-triangle-exclamation me-1"></i>This GRN has already been stored to inventory - changing the quantity will immediately adjust the raw material's current stock by the difference.
          </div>
          <div class="d-flex justify-content-end gap-2 mt-4">
            <button type="button" class="btn-soft" id="cancelEditGrnModalBtn">Cancel</button>
            <button type="submit" class="btn btn-pp"><i class="fa-solid fa-check me-1"></i>Save Changes</button>
          </div>
        </form>
      </div>
    </div>
    <script>
    (function () {
      var modal = document.getElementById('editGrnModal');
      if (!modal) return;
      var closeBtn = document.getElementById('closeEditGrnModalBtn');
      var cancelBtn = document.getElementById('cancelEditGrnModalBtn');

      function openModal(d) {
        document.getElementById('editGrnId').textContent = d.id || '';
        document.getElementById('editGrnItem').textContent = d.item || '';
        document.getElementById('editGrnInputId').value = d.id || '';
        document.getElementById('editGrnInputDate').value = d.date || '';
        document.getElementById('editGrnInputQty').value = d.qty || '';
        document.getElementById('editGrnInputQty').max = d.maxqty || '';
        document.getElementById('editGrnMaxQty').textContent = d.maxqty || '0';
        document.getElementById('editGrnInputInvoice').value = d.invoiceno || '';
        document.getElementById('editGrnInputRemarks').value = d.remarks || '';
        document.getElementById('editGrnStockedNote').style.display = d.stocked === 'true' ? '' : 'none';
        modal.style.display = 'flex';
      }
      function closeModal() { modal.style.display = 'none'; }
      if (closeBtn) closeBtn.addEventListener('click', closeModal);
      if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
      modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

      document.addEventListener('click', function (e) {
        var btn = e.target.closest('.grn-edit');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        openModal(btn.dataset);
      });
    })();
    </script>
<?php layout_end();
