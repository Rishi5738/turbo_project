<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_login();

$co = current_company();
$all = production_rfd_rows();

if (get('export') === 'csv') {
    $rows = array_map(fn($r) => [
        $r['jc']['id'],
        $r['jc']['soId'] ?? '',
        $r['customerName'],
        $r['productName'],
        $r['drawingNumber'],
        $r['partName'],
        $r['jc']['qty'] ?? 0,
        $r['vehicleNo'],
        $r['dispatched'] ? 'DISPATCHED' : 'PENDING'
    ], $all);
    csv_download($co['code'] . '_ReadyForDispatch.csv', [
        'Job Card ID', 'Sale Order Ref', 'Customer Name', 'Product Name',
        'Drawing No.', 'Part Name', 'Qty (Pcs)', 'Vehicle No.', 'Dispatch Status'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $r) {
        $rows[] = [$i + 1, h($r['jc']['id']), h($r['customerName']), h($r['productName']), h($r['drawingNumber']), h($r['partName']), h($r['vehicleNo']), $r['dispatched'] ? 'DISPATCHED' : 'PENDING'];
    }
    print_document('Ready for Dispatch', ['#', 'Job Card', 'Customer', 'Product', 'Drawing No.', 'Part Name', 'Vehicle No.', 'Status'], $rows);
}

$p = paginate($all);
layout_start('readyfordispatch');
?>
    <div class="page-head"><div><h3>Ready for Dispatch</h3><div class="desc"><?= h($co['name']) ?> &middot; job cards cleared at Final Inspection, awaiting or completed dispatch</div></div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(self_url(['export' => 'csv'])) ?>" style="text-decoration:none"><i class="fa-solid fa-file-excel me-1" style="color:var(--pp-green)"></i>CSV / Excel</a>
        <a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1" style="color:var(--pp-red)"></i>PDF</a>
      </div>
    </div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Job Card</th><th>Customer Name</th><th>Product Name</th><th>Drawing No.</th><th>Part Name</th><th>Vehicle No.</th><th>Dispatch Status</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody>
        <?php foreach ($p['rows'] as $i => $r): ?><tr>
          <td class="mono" style="color:var(--pp-stone-400)"><?= $p['start'] + $i + 1 ?></td>
          <td class="mono"><?= h($r['jc']['id']) ?></td>
          <td><?= h($r['customerName']) ?></td>
          <td><?= h($r['productName']) ?></td>
          <td class="mono"><?= h($r['drawingNumber']) ?></td>
          <td><?= h($r['partName']) ?></td>
          <td class="mono"><?= h($r['vehicleNo']) ?></td>
          <td><span class="badge-pp <?= $r['dispatched'] ? 'badge-green' : 'badge-amber' ?>"><?= $r['dispatched'] ? 'DISPATCHED' : 'PENDING' ?></span></td>
          <td style="white-space:nowrap;text-align:right"><?= $r['dispatched'] ? '' : action_menu([['label' => 'Record Dispatch', 'icon' => 'fa-truck-fast', 'href' => url('recorddispatchform', ['dispatchJcId' => $r['jc']['id']])]]) ?></td>
        </tr><?php endforeach; ?>
        <?php if (!$p['rows']): ?><tr><td colspan="9"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No job cards have cleared Final Inspection yet</div></td></tr><?php endif; ?>
        </tbody>
      </table>
      <?= pager_html($p) ?>
    </div>
<?php layout_end();
