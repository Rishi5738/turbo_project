<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();
$s = db_find('shiftPatterns', get('id'));
if (!$s || ($s['companyId'] ?? '') !== $co['id']) {
    flash_error('Shift pattern not found');
    redirect(url('shifts'));
}
$empCount = 0;
foreach (db_scoped('employees') as $emp) if (($emp['shiftId'] ?? '') === $s['id']) $empCount++;
layout_start('shifts');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h(url('shifts')) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3><?= h($s['name'] ?? '') ?></h3><div class="desc">Shift Pattern</div></div>
      </div>
      <div class="page-head-right"><a class="btn btn-pp" href="<?= h(url('shiftform', ['id' => $s['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a></div>
    </div>
    <div class="card-pp">
      <div class="row g-3" style="font-size:13px">
        <div class="col-6"><b>Shift Name:</b> <?= h($s['name'] ?? '') ?></div>
        <div class="col-6"><b>Duration:</b> <span class="mono"><?= h(hrms_n($s['hours'] ?? 0)) ?> hrs</span></div>
        <div class="col-6"><b>Start Time:</b> <span class="mono"><?= h($s['startTime'] ?? '') ?></span></div>
        <div class="col-6"><b>End Time:</b> <span class="mono"><?= h($s['endTime'] ?? '') ?></span></div>
        <div class="col-12"><b>Employees on this shift:</b> <?= h($empCount) ?></div>
      </div>
    </div>
<?php layout_end();
