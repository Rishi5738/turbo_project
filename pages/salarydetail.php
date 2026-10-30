<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();
$s = db_find('salarySlips', get('id'));
if (!$s || ($s['companyId'] ?? '') !== $co['id']) {
    flash_error('Salary slip not found');
    redirect(url('salary'));
}
$e = hrms_emp_any($s['empId'] ?? null);
$sh = $e ? hrms_shift($e['shiftId'] ?? null) : null;
layout_start('salary');
?>
    <div class="page-head">
      <div class="d-flex align-items-start gap-2">
        <a class="icon-btn" title="Back" style="margin-top:2px" href="<?= h(url('salary')) ?>"><i class="fa-solid fa-arrow-left"></i></a>
        <div><h3>Salary Slip</h3><div class="desc"><?= h($e ? $e['name'] : '-') ?> &middot; <?= h($s['month'] ?? '') ?></div></div>
      </div>
      <div class="page-head-right">
        <a class="btn-soft" href="<?= h(url('salaryform', ['id' => $s['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-pen me-1"></i>Edit</a>
        <a class="btn btn-pp" href="<?= h(url('salary', ['export' => 'slip', 'id' => $s['id']])) ?>" style="text-decoration:none"><i class="fa-solid fa-print me-1"></i>Print Slip</a>
      </div>
    </div>
    <div class="card-pp">
    <div class="row g-3" style="font-size:13px">
      <div class="col-6"><b>Employee:</b> <?= h($e ? $e['name'] : '-') ?></div>
      <div class="col-6"><b>Emp ID:</b> <span class="mono"><?= h($e['id'] ?? '-') ?></span></div>
      <div class="col-6"><b>Designation:</b> <?= h($e['designation'] ?? '-') ?></div>
      <div class="col-6"><b>Department:</b> <?= h($e['dept'] ?? '-') ?></div>
      <div class="col-6"><b>Shift:</b> <?= h($sh ? $sh['name'] : '-') ?></div>
      <div class="col-6"><b>Salary Month:</b> <?= h($s['month'] ?? '') ?></div>
      <div class="col-6"><b>Present / Absent Days:</b> <span class="mono"><?= h($s['presentDays'] ?? '-') ?> / <?= h($s['absentDays'] ?? '-') ?></span></div>
      <div class="col-6"><b>OT Hours:</b> <span class="mono"><?= h($s['otHours'] ?? 0) ?> hrs</span></div>
      <div class="col-6"><b>Basic Salary (pro-rated):</b> <span class="mono"><?= h(inr($s['basic'] ?? 0)) ?></span></div>
      <div class="col-6"><b>OT Amount:</b> <span class="mono" style="color:var(--pp-amber)"><?= h(inr($s['otAmount'] ?? 0)) ?></span></div>
      <div class="col-6"><b>Deductions:</b> <span class="mono" style="color:var(--pp-red)">-<?= h(inr($s['deductions'] ?? 0)) ?></span></div>
      <div class="col-6"><b>Advance Deducted:</b> <span class="mono" style="color:var(--pp-red)">-<?= h(inr($s['advanceDeducted'] ?? 0)) ?></span></div>
      <div class="col-6"><b>Net Pay:</b> <span class="mono" style="font-weight:800"><?= h(inr($s['netPay'] ?? 0)) ?></span></div>
      <div class="col-6"><b>Generated:</b> <?= h(fmt_date($s['generatedDate'] ?? '')) ?></div>
      <div class="col-6"><b>Status:</b> <span class="badge-pp badge-green"><?= h(strtoupper($s['status'] ?? 'paid')) ?></span></div>
    </div>
    </div>
<?php layout_end();
