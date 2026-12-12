<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/ewaybill.php';
require_login();

$co = current_company();
$e = ewb_require(get('id') ?: post('id'));
$detail = url('ewaybilldetail', ['id' => $e['id']]);

// ---- POST actions ----
if (is_post()) {
    csrf_verify();
    $act = post('action');
    if ($act === 'generate') {
        [$ok, $msg] = ewb_op_generate($e);
        $ok ? flash_success($msg) : flash_error($msg);
        redirect($detail);
    }
    if ($act === 'cancel') {
        [$ok, $msg] = ewb_op_cancel($e, post('reason'), post('remarks'));
        if ($ok) { flash_success($msg); redirect($detail); }
        flash_error($msg);
        $_GET['action'] = 'cancel';
    }
    if ($act === 'vehicle') {
        [$ok, $msg] = ewb_op_vehicle($e, post('vehicleNo'), post('reason'), post('remarks'), post('place'), post('state'));
        if ($ok) { flash_success($msg); redirect($detail); }
        flash_error($msg);
        $_GET['action'] = 'vehicle';
    }
}

$st = ewb_status($e);
$t = ewb_taxes($e);
$hasNo = !empty($e['ewbNo']);
$cell = fn($label, $val, $col = 4) => '<div class="col-' . $col . '"><div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:.3px;margin-bottom:2px">' . h($label)
    . '</div><div style="font-weight:600;color:#1C1917;word-break:break-word">' . ($val === '' || $val === null ? '-' : $val) . '</div></div>';
$stateName = fn($c) => isset(EWB_STATES[$c]) ? EWB_STATES[$c] . ' (' . $c . ')' : '';

// ---- printable e-way bill ----
if (get('export') === 'print') {
    if (!$hasNo) { flash_error('Generate the e-way bill first to print it'); redirect($detail); }
    $row = fn($k, $v) => '<tr><td style="width:32%;color:#666">' . h($k) . '</td><td><b>' . h($v === '' ? '-' : $v) . '</b></td></tr>';
    $party = fn($p) => h($e[$p . 'Name'] ?? '') . '<br>GSTIN: ' . h($e[$p . 'Gstin'] ?? '') . '<br>' . h($e[$p . 'Addr'] ?? '') . '<br>' . h($e[$p . 'Place'] ?? '') . ' - ' . h($e[$p . 'Pincode'] ?? '') . '<br>' . h($stateName($e[$p . 'State'] ?? ''));
    $body = '<div style="border:1px solid #ccc;padding:12px;margin-bottom:12px"><div style="display:flex;justify-content:space-between"><div><div style="font-size:11px;color:#666">E-WAY BILL NO.</div><div style="font-size:24px;font-weight:800;letter-spacing:2px">' . h(ewb_fmt_no($e['ewbNo'])) . '</div></div>'
        . '<div style="text-align:right;font-size:12px">Generated: <b>' . h(ewb_dt($e['ewbDate'] ?? '')) . '</b><br>Valid until: <b>' . h(ewb_dt($e['validUpto'] ?? '')) . '</b><br>Status: <b>' . h(EWB_STATUS_LABELS[$st]) . '</b></div></div></div>'
        . '<h6>Part A</h6><table class="pp-table"><tbody>'
        . $row('Supply type', 'Outward - ' . (EWB_SUPPLY_SUBTYPES[$e['subSupplyType'] ?? '1'] ?? '')) . $row('Document', (EWB_DOC_TYPES[$e['docType'] ?? 'INV'] ?? '') . ' ' . ($e['docNo'] ?? '') . ' dated ' . fmt_date($e['docDate'] ?? ''))
        . '</tbody></table><div style="display:flex;gap:16px;margin:12px 0"><div style="flex:1;border:1px solid #ddd;padding:10px;font-size:12px"><b>From</b><br>' . $party('from') . '</div><div style="flex:1;border:1px solid #ddd;padding:10px;font-size:12px"><b>To</b><br>' . $party('to') . '</div></div>'
        . '<table class="pp-table"><thead><tr><th>Product</th><th>HSN</th><th>Qty</th><th style="text-align:right">Taxable</th><th style="text-align:right">CGST</th><th style="text-align:right">SGST</th><th style="text-align:right">IGST</th><th style="text-align:right">Total</th></tr></thead><tbody><tr>'
        . '<td>' . h($e['itemDesc'] ?? '') . '</td><td>' . h($e['hsn'] ?? '') . '</td><td>' . h($e['qty'] ?? '') . ' ' . h($e['unit'] ?? '') . '</td><td style="text-align:right">' . h(inr($e['taxableValue'] ?? 0)) . '</td><td style="text-align:right">' . h(inr($t['cgst'])) . '</td><td style="text-align:right">' . h(inr($t['sgst'])) . '</td><td style="text-align:right">' . h(inr($t['igst'])) . '</td><td style="text-align:right"><b>' . h(inr($t['total'])) . '</b></td></tr></tbody></table>'
        . '<h6 style="margin-top:16px">Part B</h6><table class="pp-table"><tbody>'
        . $row('Mode', EWB_MODES_TRANSPORT[$e['transMode'] ?? '1'] ?? '') . $row('Approx. distance', ($e['distance'] ?? '') . ' km') . $row('Vehicle no.', $e['vehicleNo'] ?? '') . $row('Vehicle type', EWB_VEHICLE_TYPES[$e['vehicleType'] ?? 'R'] ?? '')
        . $row('Transporter', trim(($e['transporterName'] ?? '') . ' ' . ($e['transporterId'] ?? ''))) . $row('Transport doc', trim(($e['transDocNo'] ?? '') . ' ' . (($e['transDocDate'] ?? '') ? fmt_date($e['transDocDate']) : ''))) . '</tbody></table>';
    if ($st === 'cancelled') $body .= '<p style="color:#b91c1c;font-weight:700;margin-top:12px">CANCELLED on ' . h(ewb_dt($e['cancelDate'] ?? '')) . ' - ' . h($e['cancelReason'] ?? '') . '</p>';
    print_document('E-Way Bill ' . ewb_fmt_no($e['ewbNo']), [], [], $body);
}

layout_start('ewaybill');

// ---- Cancel form ----
if (get('action') === 'cancel' && in_array($st, ['generated', 'expired'], true)):
    $within = empty($e['ewbDate']) || time() - strtotime((string)$e['ewbDate']) <= 86400; ?>
    <div class="page-head"><div class="d-flex align-items-start gap-2"><a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h($detail) ?>"><i class="fa-solid fa-arrow-left"></i></a>
      <div><h3>Cancel E-Way Bill</h3><div class="desc"><?= h(ewb_fmt_no($e['ewbNo'])) ?> &middot; <?= h($e['id']) ?></div></div></div></div>
    <div class="card-pp">
      <?php if (!$within): ?><div class="alert alert-warning" style="font-size:12.5px">This e-way bill was generated more than 24 hours ago, so it can no longer be cancelled.</div><?php endif; ?>
      <form method="post" action="<?= h($detail) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= h($e['id']) ?>">
        <div class="row g-3">
          <div class="col-6"><label class="form-label">REASON *</label><select class="form-select" name="reason" data-placeholder="Select reason"><option value="" disabled hidden selected>Select reason</option><?= options_html(EWB_CANCEL_REASONS, post('reason')) ?></select></div>
          <div class="col-6"><label class="form-label">REMARKS</label><input class="form-control" name="remarks" maxlength="100" value="<?= h(post('remarks')) ?>"></div>
        </div>
        <div class="d-flex gap-2 mt-4"><button class="btn btn-pp" type="submit"<?= $within ? '' : ' disabled' ?>>Cancel E-Way Bill</button><a class="btn-soft" href="<?= h($detail) ?>" style="text-decoration:none">Back</a></div>
      </form>
    </div>
<?php layout_end(); exit; endif;

// ---- Update vehicle (Part B) form ----
if (get('action') === 'vehicle' && $st === 'generated'):
    $stateSel = post('state') ?: ($e['fromState'] ?? ''); ?>
    <div class="page-head"><div class="d-flex align-items-start gap-2"><a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h($detail) ?>"><i class="fa-solid fa-arrow-left"></i></a>
      <div><h3>Update Vehicle (Part B)</h3><div class="desc"><?= h(ewb_fmt_no($e['ewbNo'])) ?> &middot; current vehicle <?= h(($e['vehicleNo'] ?? '') ?: '-') ?></div></div></div></div>
    <div class="card-pp">
      <form method="post" action="<?= h($detail) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="vehicle"><input type="hidden" name="id" value="<?= h($e['id']) ?>">
        <div class="row g-3">
          <div class="col-4"><label class="form-label">NEW VEHICLE NO. *</label><input class="form-control mono" name="vehicleNo" maxlength="15" placeholder="e.g. TN38AB1234" value="<?= h(post('vehicleNo')) ?>"></div>
          <div class="col-4"><label class="form-label">REASON *</label><select class="form-select" name="reason" data-placeholder="Select reason"><option value="" disabled hidden selected>Select reason</option><?= options_html(EWB_VEHICLE_REASONS, post('reason')) ?></select></div>
          <div class="col-4"><label class="form-label">REMARKS</label><input class="form-control" name="remarks" maxlength="100" value="<?= h(post('remarks')) ?>"></div>
          <div class="col-6"><label class="form-label">CURRENT PLACE (FROM) *</label><input class="form-control" name="place" maxlength="100" value="<?= h(post('place') ?: ($e['fromPlace'] ?? '')) ?>"></div>
          <div class="col-6"><label class="form-label">CURRENT STATE *</label><select class="form-select" name="state"><option value="">Select state</option>
            <?php foreach (EWB_STATES as $c => $n): ?><option value="<?= h($c) ?>"<?= (string)$stateSel === (string)$c ? ' selected' : '' ?>><?= h($n) ?> (<?= h($c) ?>)</option><?php endforeach; ?></select></div>
        </div>
        <div class="d-flex gap-2 mt-4"><button class="btn btn-pp" type="submit">Update Vehicle</button><a class="btn-soft" href="<?= h($detail) ?>" style="text-decoration:none">Cancel</a></div>
      </form>
    </div>
<?php layout_end(); exit; endif;

$cancelable = in_array($st, ['generated', 'expired'], true) && (empty($e['ewbDate']) || time() - strtotime((string)$e['ewbDate']) <= 86400);
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h(url('ewaybill')) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>E-Way Bill &mdash; <?= h($e['id']) ?> <?= ewb_badge($e) ?></h3><div class="desc"><?= h($co['name']) ?> &middot; invoice <a href="<?= h(url('invoicedetail', ['id' => $e['invoiceId'] ?? '', 'detailBackView' => 'ewaybill'])) ?>" style="color:inherit"><?= h($e['invoiceId'] ?? '') ?></a></div></div>
      </div>
      <div class="page-head-right">
        <?php if ($st === 'pending'): ?>
          <form method="post" action="<?= h($detail) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="generate"><input type="hidden" name="id" value="<?= h($e['id']) ?>"><button class="btn btn-pp" type="submit"><i class="fa-solid fa-road me-1"></i>Generate EWB</button></form>
          <a class="btn-soft" href="<?= h(url('ewaybillform', ['id' => $e['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a>
        <?php endif; ?>
        <?php if ($st === 'generated'): ?><a class="btn-soft" href="<?= h(self_url(['action' => 'vehicle'])) ?>" style="text-decoration:none"><i class="fa-solid fa-truck me-1"></i>Update Vehicle</a><?php endif; ?>
        <?php if ($cancelable): ?><a class="btn-soft" href="<?= h(self_url(['action' => 'cancel'])) ?>" style="text-decoration:none"><i class="fa-solid fa-ban me-1"></i>Cancel EWB</a><?php endif; ?>
        <?php if ($hasNo && $st !== 'cancelled'): ?><a class="btn-soft" href="<?= h(self_url(['export' => 'print'])) ?>" style="text-decoration:none"><i class="fa-solid fa-print me-1"></i>Print</a><?php endif; ?>
      </div>
    </div>

    <div class="kpi-row">
      <div class="kpi-card blue"><div class="lbl">E-Way Bill No.</div><div class="val mono" style="font-size:18px"><?= $hasNo ? h(ewb_fmt_no($e['ewbNo'])) : '-' ?></div><div class="sub"><?= $hasNo ? 'generated ' . h(ewb_dt($e['ewbDate'] ?? '')) : 'not generated yet' ?></div></div>
      <div class="kpi-card <?= $st === 'expired' ? 'red' : 'green' ?>"><div class="lbl">Valid Upto</div><div class="val" style="font-size:16px"><?= $hasNo ? h(ewb_dt($e['validUpto'] ?? '')) : '-' ?></div><div class="sub"><?= $hasNo ? (($e['distance'] ?? '') . ' km &middot; ' . (($e['vehicleType'] ?? 'R') === 'O' ? '20' : '200') . ' km/day') : 'set on generation' ?></div></div>
      <div class="kpi-card amber"><div class="lbl">Invoice Value</div><div class="val"><?= h(inr($t['total'])) ?></div><div class="sub">taxable <?= h(inr($e['taxableValue'] ?? 0)) ?> + <?= h($t['intra'] ? 'CGST/SGST' : 'IGST') ?></div></div>
      <div class="kpi-card purple"><div class="lbl">Vehicle</div><div class="val mono" style="font-size:16px"><?= h(($e['vehicleNo'] ?? '') ?: '-') ?></div><div class="sub"><?= h(EWB_MODES_TRANSPORT[$e['transMode'] ?? '1'] ?? '') ?></div></div>
    </div>

    <?php if ($st === 'cancelled'): ?>
    <div class="card-pp" style="background:rgba(239, 68, 68, .14);border-color:rgba(239, 68, 68, .4)"><div style="font-size:12.5px;color:#F87171"><b>Cancelled</b> on <?= h(ewb_dt($e['cancelDate'] ?? '')) ?> &middot; <?= h($e['cancelReason'] ?? '') ?><?= !empty($e['cancelRemarks']) ? ' &middot; ' . h($e['cancelRemarks']) : '' ?></div></div>
    <?php elseif ($st === 'expired'): ?>
    <div class="card-pp" style="background:rgba(245, 158, 11, .12);border-color:rgba(245, 158, 11, .4)"><div style="font-size:12.5px;color:#FBBF24"><b>Expired.</b> The validity of this e-way bill has ended. Create a new e-way bill (or extend validity on the GST portal) if the goods are still in transit.</div></div>
    <?php endif; ?>

    <div class="card-pp">
      <h6><i class="fa-solid fa-file-invoice"></i> Document</h6>
      <div class="row g-3">
        <?= $cell('Document type', h(EWB_DOC_TYPES[$e['docType'] ?? 'INV'] ?? '')) ?>
        <?= $cell('Document no.', '<span class="mono">' . h($e['docNo'] ?? '') . '</span>') ?>
        <?= $cell('Document date', h(fmt_date($e['docDate'] ?? ''))) ?>
        <?= $cell('Supply type', 'Outward') ?>
        <?= $cell('Sub supply type', h(EWB_SUPPLY_SUBTYPES[$e['subSupplyType'] ?? '1'] ?? '')) ?>
        <?= $cell('Generated via', $hasNo ? h(($e['generatedVia'] ?? 'demo') === 'demo' ? 'Demo mode (local)' : 'Whitebooks GSP (' . $e['generatedVia'] . ')') : '') ?>
      </div>
    </div>

    <div class="row g-3">
      <?php foreach (['from' => ['Bill From / Dispatch From', 'fa-industry'], 'to' => ['Bill To / Ship To', 'fa-user-tie']] as $p => [$title, $ico]): ?>
      <div class="col-lg-6"><div class="card-pp h-100">
        <h6><i class="fa-solid <?= $ico ?>"></i> <?= h($title) ?></h6>
        <div class="row g-3">
          <?= $cell('Name', h($e[$p . 'Name'] ?? ''), 8) ?>
          <?= $cell('GSTIN', '<span class="mono">' . h($e[$p . 'Gstin'] ?? '') . '</span>', 4) ?>
          <?= $cell('Address', h($e[$p . 'Addr'] ?? ''), 12) ?>
          <?= $cell('Place', h($e[$p . 'Place'] ?? '')) ?>
          <?= $cell('Pincode', '<span class="mono">' . h($e[$p . 'Pincode'] ?? '') . '</span>') ?>
          <?= $cell('State', h($stateName($e[$p . 'State'] ?? ''))) ?>
        </div>
      </div></div>
      <?php endforeach; ?>
    </div>

    <div class="card-pp">
      <h6><i class="fa-solid fa-box"></i> Item &amp; Tax</h6>
      <table class="pp-table">
        <thead><tr><th>Product</th><th>HSN</th><th>Qty</th><th style="text-align:right">Taxable</th><th style="text-align:right">GST %</th><th style="text-align:right">CGST</th><th style="text-align:right">SGST</th><th style="text-align:right">IGST</th><th style="text-align:right">Total</th></tr></thead>
        <tbody><tr>
          <td><strong><?= h($e['itemDesc'] ?? '') ?></strong></td><td class="mono"><?= h(($e['hsn'] ?? '') ?: '-') ?></td><td class="mono"><?= h($e['qty'] ?? '') ?> <?= h($e['unit'] ?? '') ?></td>
          <td class="mono" style="text-align:right"><?= h(inr($e['taxableValue'] ?? 0)) ?></td><td class="mono" style="text-align:right"><?= h($e['gstRate'] ?? 0) ?>%</td>
          <td class="mono" style="text-align:right"><?= h(inr($t['cgst'])) ?></td><td class="mono" style="text-align:right"><?= h(inr($t['sgst'])) ?></td><td class="mono" style="text-align:right"><?= h(inr($t['igst'])) ?></td>
          <td class="mono" style="text-align:right;font-weight:700"><?= h(inr($t['total'])) ?></td>
        </tr></tbody>
      </table>
    </div>

    <div class="card-pp">
      <h6><i class="fa-solid fa-truck"></i> Transportation</h6>
      <div class="row g-3">
        <?= $cell('Mode', h(EWB_MODES_TRANSPORT[$e['transMode'] ?? '1'] ?? '')) ?>
        <?= $cell('Approx. distance', h(($e['distance'] ?? '') !== '' ? $e['distance'] . ' km' : '')) ?>
        <?= $cell('Vehicle type', h(EWB_VEHICLE_TYPES[$e['vehicleType'] ?? 'R'] ?? '')) ?>
        <?= $cell('Vehicle no.', '<span class="mono">' . h($e['vehicleNo'] ?? '') . '</span>') ?>
        <?= $cell('Transporter', h(trim(($e['transporterName'] ?? '') . ' ' . (($e['transporterId'] ?? '') !== '' ? '(' . $e['transporterId'] . ')' : '')))) ?>
        <?= $cell('Transport doc', h(trim(($e['transDocNo'] ?? '') . ' ' . (($e['transDocDate'] ?? '') ? fmt_date($e['transDocDate']) : '')))) ?>
      </div>
      <?php if (!empty($e['vehicleHistory'])): ?>
      <h6 style="margin-top:18px">Vehicle history</h6>
      <table class="pp-table"><thead><tr><th>Date</th><th>Vehicle</th><th>Reason</th><th>Place</th><th>Remarks</th></tr></thead><tbody>
        <?php foreach (array_reverse($e['vehicleHistory']) as $vh): ?><tr><td><?= h(ewb_dt($vh['at'] ?? '')) ?></td><td class="mono"><?= h($vh['vehicleNo'] ?? '') ?></td><td><?= h($vh['reason'] ?? '') ?></td><td><?= h(($vh['place'] ?? '') ?: '-') ?></td><td><?= h(($vh['remarks'] ?? '') ?: '-') ?></td></tr><?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
    </div>

    <?php if (!empty($e['apiLog'])): ?>
    <div class="card-pp"><div style="font-size:12px;color:var(--pp-stone-500)"><i class="fa-solid fa-clock-rotate-left me-1"></i>Last activity: <b><?= h($e['apiLog']['action'] ?? '') ?></b> at <?= h(ewb_dt($e['apiLog']['at'] ?? '')) ?> &mdash; <?= !empty($e['apiLog']['ok']) ? 'success' : '<span style="color:var(--pp-red)">failed</span>' ?>: <?= h($e['apiLog']['message'] ?? '') ?></div></div>
    <?php endif; ?>
<?php layout_end();
