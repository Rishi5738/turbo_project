<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_login();

$co = current_company();

$all = db_scoped('inspections');
usort($all, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')) ?: strcmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));

$materialNames = [];
foreach (db_scoped('rawMaterials') as $m) $materialNames[$m['id']] = $m['name'] ?? '';

// One lookup per GRN (received qty, stocked/pending status, returnedQty) and the return reasons
// raised against it, so every inspection row can show the full receiving picture without re-querying
// per row. Purchase Order and Material Supply GRNs live in separate tables (grn / msGrn) - every
// inspections row carries its own 'source' ('po' by default, 'ms' for pages/msgrninspection.php), which
// says which lookup its own grnId belongs to.
$grnById = [];
foreach (db_scoped('grn') as $gr) $grnById[$gr['id']] = $gr;
$msGrnById = [];
foreach (db_scoped('msGrn') as $gr) $msGrnById[$gr['id']] = $gr;
$returnReasonsByGrn = [];
foreach (db_scoped('returns') as $rt) {
    $gid = (string)($rt['grnId'] ?? '');
    if ($gid === '') continue;
    $reason = trim((string)($rt['reason'] ?? ''));
    if ($reason === '') continue;
    $returnReasonsByGrn[$gid][] = $reason;
}
foreach (db_scoped('msReturns') as $rt) {
    $gid = (string)($rt['grnId'] ?? '');
    if ($gid === '') continue;
    $reason = trim((string)($rt['reason'] ?? ''));
    if ($reason === '') continue;
    $returnReasonsByGrn[$gid][] = $reason;
}

$q = trim((string)get('q', ''));
$result = (string)get('result', '');
$dateFrom = (string)get('inspFrom', '');
$dateTo = (string)get('inspTo', '');
$filtered = array_values(array_filter($all, function ($r) use ($q, $result, $dateFrom, $dateTo, $materialNames) {
    if ($result !== '' && ($r['result'] ?? '') !== $result) return false;
    $rd = (string)($r['date'] ?? '');
    if ($dateFrom !== '' && ($rd === '' || $rd < $dateFrom)) return false;
    if ($dateTo !== '' && ($rd === '' || $rd > $dateTo)) return false;
    if ($q === '') return true;
    $itemName = $materialNames[$r['materialId'] ?? ''] ?? ($r['item'] ?? '');
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($r['id'] ?? '') . ' ' . ($r['grnId'] ?? '') . ' ' . ($r['poId'] ?? '') . ' ' . ($r['materialSupplyId'] ?? '') . ' ' . $itemName . ' ' . ($r['inspector'] ?? ''));
    return str_contains($hay, $needle);
}));
$pg = paginate($filtered, 15);

layout_start('inspectionsheet');
?>
    <div class="page-head">
      <div><h3>Inspection Sheet</h3><div class="desc"><?= h($co['name']) ?> &middot; every saved inspection record, newest first</div></div>
    </div>

    <?= filter_bar_html('Search by Inspection No., GRN No., PO No., item or inspector…', [
        ['param' => 'result', 'label' => 'Result', 'options' => ['' => 'All Results', 'Pass' => 'Pass', 'Fail' => 'Fail']],
    ], 'q', [], [
        ['param' => 'insp', 'label' => 'Inspection Date'],
    ]) ?>

    <div class="card-pp card-flush">
      <div class="table-responsive">
      <table class="pp-table">
        <thead><tr>
          <th style="width:4%">S.No</th><th>Inspection No.</th><th>Material Name</th><th>PO/GRN No.</th>
          <th>Received Qty</th><th>Inspected Qty</th>
          <th>Stock Qty</th><th>Returned Qty</th><th>Return Reason</th><th>Date</th><th>Status</th>
          <th style="text-align:right">Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($pg['rows'] as $i => $r):
            $rowSource = ($r['source'] ?? 'po') === 'ms' ? 'ms' : 'po';
            $itemName = $materialNames[$r['materialId'] ?? ''] ?? ($r['item'] ?? '-');
            $grnId = (string)($r['grnId'] ?? '');
            $grn = $grnId !== '' ? (($rowSource === 'ms' ? $msGrnById : $grnById)[$grnId] ?? null) : null;
            $grnUrl = $grnId !== '' ? url($rowSource === 'ms' ? 'msgrninspection' : 'grninspection', ['id' => $grnId]) : '';
            $receivedQty = isset($r['receivedQty']) ? (float)$r['receivedQty'] : (float)($grn['qty'] ?? 0);
            $returnedQty = $rowSource === 'ms' ? (float)($grn['returnedQty'] ?? ($r['returnedQty'] ?? 0)) : ($grnId !== '' ? purchasing_grn_total_returned($grnId) : 0.0);
            $stocked = ($grn['status'] ?? '') === 'stocked';
            $stockQty = isset($r['storedQty']) ? (float)$r['storedQty'] : ($stocked ? max(0.0, round($receivedQty - $returnedQty, 3)) : 0.0);
            $returnReason = implode('; ', $returnReasonsByGrn[$grnId] ?? []);
            $status = ($r['result'] ?? '') !== '' ? strtoupper($r['result']) : 'NOT RECORDED';
            $statusBadge = ($r['result'] ?? '') === 'Pass' ? 'badge-green' : (($r['result'] ?? '') === 'Fail' ? 'badge-red' : 'badge-stone');
            $leftId = $rowSource === 'ms' ? (($r['materialSupplyId'] ?? '') ?: '-') : (($r['poId'] ?? '') ?: '-');
        ?>
          <tr>
            <td class="mono" style="color:var(--pp-stone-400)"><?= $pg['start'] + $i + 1 ?></td>
            <td class="mono" style="font-weight:600"><?= h($r['id'] ?? '') ?></td>
            <td><?= h($itemName) ?></td>
            <td class="mono"><?= h($leftId) ?> / <?= h($grnId ?: '-') ?></td>
            <td class="mono"><?= h(purchasing_num($receivedQty)) ?> Kg</td>
            <td class="mono"><?= isset($r['inspectedQty']) ? h(purchasing_num($r['inspectedQty'])) . ' Kg' : '-' ?></td>
            <td class="mono"><?= (isset($r['storedQty']) || $stocked) ? h(purchasing_num($stockQty)) . ' Kg' : '-' ?></td>
            <td class="mono"><?= $returnedQty > 0.0001 ? h(purchasing_num($returnedQty)) . ' Kg' : '-' ?></td>
            <td><?= h($returnReason ?: '-') ?></td>
            <td><?= h(!empty($r['date']) ? fmt_date($r['date']) : '-') ?></td>
            <td><span class="badge-pp <?= $statusBadge ?>"><?= h($status) ?></span></td>
            <td style="text-align:right"><?php if ($grnUrl): ?><a class="icon-btn" title="View GRN / Inspection" href="<?= h($grnUrl) ?>"><i class="fa-solid fa-eye"></i></a><?php else: ?>-<?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$pg['rows']): ?>
          <tr><td colspan="12"><?= empty_state($q !== '' || $result !== '' ? 'No inspection records match your search' : 'No inspection records saved yet &mdash; use "Inspection" on a Goods Receipt to add one') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      </div>
      <?= $filtered ? pager_html($pg) : '' ?>
    </div>
<?php layout_end();
