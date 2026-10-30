<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();

$co = current_company();
$all = array_map(fn($r) => production_hydrate_record_identity($r, true, 'reworkEntries'), production_sorted_by_date(db_scoped('reworkEntries')));

if (get('export') === 'csv') {
    $rows = array_map(fn($r) => [fmt_date($r['date'] ?? ''), $r['jobCardId'] ?? '', $r['customerName'] ?? '', $r['productName'] ?? '', $r['drawingNumber'] ?? '', $r['partName'] ?? '',
        $r['stage'] ?? '', $r['qty'] ?? 0, $r['reason'] ?? '', $r['action'] ?? '', $r['reworkedBy'] ?? '',
        !empty($r['addedToProduction']) ? (($r['recoveredQty'] ?? 0) . ' pcs added' . (!empty($r['scrappedQty']) ? ', ' . $r['scrappedQty'] . ' scrapped' : '')) : ($r['status'] ?? 'in-progress')], $all);
    csv_download($co['code'] . '_Rework.csv', ['Date', 'Job Card / Batch', 'Customer', 'Product', 'Drawing No', 'Part Name', 'Stage', 'Qty Sent', 'Reason', 'Action Taken', 'Reworked By', 'Production Status'], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $r) {
        $prodStatus = !empty($r['addedToProduction'])
            ? (($r['recoveredQty'] ?? 0) . ' pcs added' . (!empty($r['scrappedQty']) ? ', ' . $r['scrappedQty'] . ' scrapped' : ''))
            : strtoupper($r['status'] ?? 'in-progress');
        $rows[] = [$i + 1, h(fmt_date($r['date'] ?? '')), h($r['jobCardId'] ?? '-'), h(($r['customerName'] ?? '') ?: '-'), h($r['productName'] ?? '-'),
            h(($r['drawingNumber'] ?? '') ?: '-'), h($r['partName'] ?? '-'), h($r['stage'] ?? '-'), h($r['qty'] ?? 0), h(($r['reason'] ?? '') ?: '-'),
            h(($r['action'] ?? '') ?: '-'), h(($r['reworkedBy'] ?? '') ?: '-'), h($prodStatus)];
    }
    print_document('Rework History', ['#', 'Date', 'Job Card', 'Customer', 'Product', 'Drawing No', 'Part Name', 'Stage', 'Qty Sent', 'Reason', 'Action Taken', 'Reworked By', 'Production Status'], $rows);
}

layout_start('rework');

// ---- Search + Status + Date filter ----
$q = trim((string)get('q', ''));
$status = (string)get('status', '');
$dateFrom = (string)get('reworkFrom', '');
$dateTo = (string)get('reworkTo', '');
$filtered = array_values(array_filter($all, function ($r) use ($q, $status, $dateFrom, $dateTo) {
    $isAdded = !empty($r['addedToProduction']);
    if ($status === 'added' && !$isAdded) return false;
    if ($status === 'in-progress' && $isAdded) return false;
    $rd = (string)($r['date'] ?? '');
    if ($dateFrom !== '' && ($rd === '' || $rd < $dateFrom)) return false;
    if ($dateTo !== '' && ($rd === '' || $rd > $dateTo)) return false;
    if ($q === '') return true;
    $needle = mb_strtolower($q);
    $hay = mb_strtolower(($r['jobCardId'] ?? '') . ' ' . ($r['customerName'] ?? '') . ' ' . ($r['productName'] ?? '') . ' ' . ($r['partName'] ?? ''));
    return str_contains($hay, $needle);
}));

$p = paginate($filtered, 10);
?>
    <div class="page-head"><div><h3>Rework History</h3><div class="desc"><?= h($co['name']) ?> &middot; rejected pieces sent back for correction</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>

    <?= filter_bar_html('Search by job card, customer, product or part…', [
        ['param' => 'status', 'label' => 'Status', 'options' => ['' => 'All Status', 'in-progress' => 'In Progress', 'added' => 'Added to Production']],
    ], 'q', [], [
        ['param' => 'rework', 'label' => 'Rework Date'],
    ]) ?>

    <div class="card-pp card-flush has-table">
      <div class="table-responsive">
        <table class="pp-table rework-table">
          <thead>
            <tr>
              <th style="width:34px;text-align:center;">#</th>
              <th style="width:78px;white-space:nowrap;">Date</th>
              <th style="width:90px;white-space:nowrap;">Job Card / Batch</th>
              <th style="max-width:100px;">Customer</th>
              <th style="max-width:110px;">Product</th>
              <th style="width:80px;white-space:nowrap;">Drawing No</th>
              <th style="max-width:105px;">Part Name</th>
              <th style="width:75px;white-space:nowrap;">Stage</th>
              <th style="width:55px;text-align:right;white-space:nowrap;">Qty Sent</th>
              <th style="max-width:85px;">Reason</th>
              <th style="max-width:85px;">Action Taken</th>
              <th style="width:80px;">Reworked By</th>
              <th style="min-width:155px;text-align:right;white-space:nowrap;">Production Status</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($p['rows'] as $i => $r): ?>
            <tr>
              <td class="mono" style="text-align:center;color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
              <td style="white-space:nowrap"><?= h(fmt_date($r['date'] ?? '')) ?></td>
              <td class="mono" style="white-space:nowrap"><?= h($r['jobCardId'] ?? '') ?></td>
              <td style="max-width:100px;word-break:break-word"><?= h(($r['customerName'] ?? '') ?: '-') ?></td>
              <td style="max-width:110px;word-break:break-word"><?= h(($r['productName'] ?? '') ?: '-') ?></td>
              <td class="mono" style="white-space:nowrap"><?= h(($r['drawingNumber'] ?? '') ?: '-') ?></td>
              <td style="max-width:105px;word-break:break-word"><?= h(($r['partName'] ?? '') ?: '-') ?></td>
              <td style="white-space:nowrap"><?= h($r['stage'] ?? '') ?></td>
              <td class="mono" style="text-align:right;white-space:nowrap"><?= h($r['qty'] ?? 0) ?></td>
              <td style="max-width:85px;word-break:break-word"><?= h($r['reason'] ?? '') ?></td>
              <td style="max-width:85px;word-break:break-word"><?= h($r['action'] ?? '') ?></td>
              <td style="max-width:80px;word-break:break-word"><?= h($r['reworkedBy'] ?? '') ?></td>
              <td style="white-space:nowrap;text-align:right;min-width:155px">
                <?php if (!empty($r['addedToProduction'])): ?>
                  <span class="badge-pp badge-green" title="Added to production on <?= h(fmt_date($r['completionDate'] ?? '')) ?>">
                    <i class="fa-solid fa-check-double me-1"></i><?= h($r['recoveredQty'] ?? 0) ?> pcs added<?= !empty($r['scrappedQty']) ? ', ' . h($r['scrappedQty']) . ' scrapped' : '' ?>
                  </span>
                <?php else: ?>
                  <span class="badge-pp badge-amber me-1"><?= h(strtoupper($r['status'] ?? 'in-progress')) ?></span>
                  <a class="icon-btn" style="text-decoration:none" title="Complete &amp; Add Recovered Qty to Production" href="<?= h(url('completereworkform', ['reworkCompleteId' => $r['id']])) ?>"><i class="fa-solid fa-arrow-turn-up"></i></a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$p['rows']): ?>
            <tr><td colspan="13"><?= empty_state($q !== '' || $status !== '' ? 'No rework entries match your search' : 'No rework entries', 'fa-check-circle') ?></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
      <?= $filtered ? pager_html($p) : '' ?>
    </div>
<?php layout_end();
