<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_login();

$listUrl = url('assets');
$a = stock_own('assets', stock_req_id('assetDetailId'));
if (!$a) {
    flash_error('Asset not found');
    redirect($listUrl);
}
$attachments = $a['attachments'] ?? [];

// attachment preview / download handler
if (get('file') !== '' && ctype_digit(get('file'))) {
    $att = $attachments[(int)get('file')] ?? null;
    if (!$att) {
        flash_error('Attachment not found');
        redirect(url('assetdetail', ['id' => $a['id']]));
    }
    stock_stream_attachment($att, get('mode') === 'preview');
}

$co = current_company();
$cat = null;
foreach (db_all('assetCategories') as $c) if ($c['id'] === ($a['categoryId'] ?? null)) $cat = $c;
$catName = $cat ? $cat['name'] : '-';
$emp = !empty($a['assignedTo']) ? db_find('employees', $a['assignedTo']) : null;
$status = $a['status'] ?? '';
$badge = $status === 'active' ? 'badge-green' : ($status === 'maintenance' ? 'badge-amber' : 'badge-stone');
$kpiCls = $status === 'active' ? 'green' : ($status === 'maintenance' ? 'amber' : 'stone');
$lbl = 'font-size:11.5px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:0.3px;margin-bottom:2px';

layout_start('assetdetail');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" href="<?= h($listUrl) ?>" style="margin-top:2px;text-decoration:none"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
          <h3>Asset — <?= h($a['name'] ?? '') ?></h3>
          <div class="desc"><span class="mono" style="font-weight:600"><?= h($a['code'] ?? '') ?></span> &middot; <?= h($co['name']) ?> &middot; Category: <?= h($catName) ?></div>
        </div>
      </div>
      <div class="page-head-right">
        <a class="btn btn-pp" href="<?= h(url('assetform', ['id' => $a['id'], 'from' => 'detail'])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit Asset</a>
      </div>
    </div>
    <div class="kpi-row">
      <div class="kpi-card green"><div class="lbl">Asset Value</div><div class="val"><?= h(inr($a['value'] ?? 0)) ?></div><div class="sub">current valuation</div></div>
      <div class="kpi-card blue"><div class="lbl">Assigned To</div><div class="val" style="font-size:16px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= $emp ? h($emp['name']) : 'Unassigned' ?></div><div class="sub"><?= ($emp && !empty($a['assignedDate'])) ? 'Since ' . h(fmt_date($a['assignedDate'])) : 'No custodian' ?></div></div>
      <div class="kpi-card <?= $kpiCls ?>"><div class="lbl">Asset Status</div><div class="val" style="font-size:18px"><?= h(strtoupper($status)) ?></div><div class="sub"><?= h($cat ? $cat['name'] : 'General') ?></div></div>
      <div class="kpi-card purple"><div class="lbl">Attachments</div><div class="val"><?= count($attachments) ?></div><div class="sub">uploaded docs / photos</div></div>
    </div>
    <div class="card-pp mb-3">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-cube" style="color:var(--pp-blue)"></i> Asset Information
        <span class="badge-pp <?= $badge ?>"><?= h(strtoupper($status)) ?></span>
      </h5>
      <div class="row g-3" style="font-size:13.5px">
        <div class="col-sm-6"><div style="<?= $lbl ?>">Asset Code</div><div class="mono" style="font-weight:600"><?= h($a['code'] ?? '') ?></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">Asset Name</div><div style="font-weight:600;color:var(--pp-stone-800)"><?= h($a['name'] ?? '') ?></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">Category</div><div><span class="badge-pp badge-stone"><?= h($catName) ?></span></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">Shop / Bay</div><div style="font-weight:600"><?= h(($a['shop'] ?? '') ?: '-') ?></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">Location</div><div style="font-weight:600"><?= h(($a['location'] ?? '') ?: '-') ?></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">Asset Value</div><div class="mono" style="font-weight:700;color:var(--pp-green)"><?= h(inr($a['value'] ?? 0)) ?></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">Purchase Date</div><div style="font-weight:600"><?= h(fmt_date($a['purchaseDate'] ?? '')) ?></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">Warranty Expiry</div><div style="font-weight:600"><?= !empty($a['warrantyExpiry']) ? h(fmt_date($a['warrantyExpiry'])) : '-' ?></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">AMC / Service Due Date</div><div style="font-weight:600"><?= !empty($a['amcDueDate']) ? h(fmt_date($a['amcDueDate'])) : '-' ?></div></div>
        <div class="col-sm-6"><div style="<?= $lbl ?>">Assigned Custodian</div><div style="font-weight:600"><?= $emp ? h($emp['name']) . (!empty($a['assignedDate']) ? ' (since ' . h(fmt_date($a['assignedDate'])) . ')' : '') : '<span style="color:var(--pp-stone-400)">Unassigned</span>' ?></div></div>
      </div>
    </div>
    <div class="card-pp">
      <h5 style="font-weight:800;margin-bottom:16px;display:flex;align-items:center;gap:8px">
        <i class="fa-solid fa-paperclip" style="color:var(--pp-amber)"></i> Attachments (<?= count($attachments) ?>)
      </h5>
<?php if ($attachments): ?>
      <div class="table-responsive">
        <table class="pp-table">
          <thead><tr><th>Document Name</th><th>File Size</th><th>Uploaded On</th><th style="text-align:right">Action</th></tr></thead>
          <tbody>
<?php foreach ($attachments as $idx => $f): ?>
            <tr>
              <td><a href="<?= h(self_url(['file' => $idx, 'mode' => 'preview'])) ?>" data-preview="<?= h(self_url(['file' => $idx, 'mode' => 'preview'])) ?>" data-download="<?= h(self_url(['file' => $idx, 'mode' => 'download'])) ?>" data-name="<?= h($f['name'] ?? '') ?>" style="color:inherit;text-decoration:none"><i class="fa-solid <?= ($f['tag'] ?? '') === 'bill' ? 'fa-file-invoice' : 'fa-file' ?> me-2" style="color:var(--pp-stone-400)"></i><strong><?= h($f['name'] ?? '') ?></strong></a> <?php if (($f['tag'] ?? '') === 'bill'): ?><span class="badge-pp badge-blue">BILL COPY</span><?php endif; ?></td>
              <td class="mono"><?= h(stock_file_size_label($f['size'] ?? 0)) ?></td>
              <td><?= h(fmt_date($f['uploadDate'] ?? '')) ?></td>
              <td style="text-align:right;white-space:nowrap">
                <a class="btn-soft me-1" href="<?= h(self_url(['file' => $idx, 'mode' => 'preview'])) ?>" data-preview="<?= h(self_url(['file' => $idx, 'mode' => 'preview'])) ?>" data-download="<?= h(self_url(['file' => $idx, 'mode' => 'download'])) ?>" data-name="<?= h($f['name'] ?? '') ?>" style="text-decoration:none"><i class="fa-solid fa-eye me-1"></i>Preview</a>
                <a class="btn-soft" href="<?= h(self_url(['file' => $idx, 'mode' => 'download'])) ?>" style="text-decoration:none"><i class="fa-solid fa-download me-1"></i>Download</a>
              </td>
            </tr>
<?php endforeach; ?>
          </tbody>
        </table>
      </div>
<?php else: ?>
      <div class="empty-state"><i class="fa-solid fa-inbox"></i>No attachments uploaded for this asset</div>
<?php endif; ?>
    </div>
<?php layout_end();
