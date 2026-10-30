<?php
/**
 * Salary Slips JSON API.
 * GET  ?preview=1&empId=&month=  -> read-only pay-figure preview for the Generate form (no save, no
 *                                    advance deduction applied yet)
 * GET  ?id=<id>                  -> single salary slip (with employee name/designation for display)
 * GET  (no id)                   -> list (scoped to active company - mirrors pages/salary.php)
 * POST                           -> generate: client only supplies empId + month. Basic/OT/Deductions/
 *                                    Net Pay are computed server-side from Attendance (present days,
 *                                    OT hours - manual or biometric) and the employee's own assigned
 *                                    Shift's OT rule (or the company OT Policy), and any outstanding
 *                                    Advance balance is auto-deducted from net pay and marked repaid.
 * PUT  ?id=<id>                  -> regenerate: same computation: reverses this slip's own previous
 *                                    advance deduction first, then re-applies against the new figures.
 * DELETE ?id=<id>                -> delete, reversing any advance deduction this slip had applied.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function salary_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function salary_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

function salary_api_find(string $id): ?array {
    $s = $id !== '' ? db_find('salarySlips', $id) : null;
    if (!$s || ($s['companyId'] ?? '') !== (current_company()['id'] ?? '')) return null;
    return $s;
}

/** Attaches employee display fields, mirroring pages/salary.php's row rendering. */
function salary_api_with_emp(array $s): array {
    $e = hrms_emp_any($s['empId'] ?? null);
    $s['empName'] = $e['name'] ?? null;
    $s['empDesignation'] = $e['designation'] ?? null;
    return $s;
}

/** Standard working days assumed per month for the per-day/per-hour rate (same 26 the old manual-entry
 *  formula already assumed) - used both to pro-rate Basic by Present Days and to derive the OT per-hour
 *  rate from the monthly salary. */
const HRMS_STANDARD_DAYS_PER_MONTH = 26;

/**
 * Validates the employee/month, mirroring pages/salaryform.php exactly. The actual pay figures are no
 * longer client-supplied - they're computed in salary_api_figures() straight from Attendance/Advances.
 * Returns [values, error|null, employeeRecord|null].
 */
function salary_api_validate(array $in, ?array $edit): array {
    $empId = trim((string)($in['empId'] ?? ''));
    $month = trim((string)($in['month'] ?? ''));

    $e = hrms_emp($empId);
    $dup = false;
    if ($e) foreach (db_where('salarySlips', 'empId', $e['id']) as $sl) if (($sl['month'] ?? '') === $month && (!$edit || $sl['id'] !== $edit['id'])) $dup = true;

    $err = null;
    if (!$e) {
        $err = 'Select an employee';
    } elseif (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        $err = 'Select a valid salary month';
    } elseif ($dup) {
        $err = 'A salary slip for ' . $e['name'] . ' already exists for ' . $month;
    }

    return [['empId' => $empId, 'month' => $month], $err, $e];
}

/**
 * Pure (no side effects) pay figures: Present Days / OT Hours come straight from Attendance (manual or
 * biometric) for that employee+month, Basic is pro-rated by Present Days (loss-of-pay for absences), and
 * OT uses the employee's own assigned shift's standard hours/multiplier (falling back to the
 * company-wide OT Policy). 'advanceDeducted' here is only what WOULD be deducted - it does not touch the
 * advances table; actually applying it (hrms_repay_advances_fifo()) is left to the POST/PUT handlers,
 * so a read-only preview can call this function safely.
 */
function salary_api_figures(array $e, string $month): array {
    $co = current_company();
    [$stdHours, $otMult] = hrms_ot_rule(hrms_shift($e['shiftId'] ?? null), $co);
    $summary = hrms_month_summary($e['id'], $month);
    $salary = (float)($e['salary'] ?? 0);
    $stdDays = HRMS_STANDARD_DAYS_PER_MONTH;

    $perDay = $stdDays > 0 ? $salary / $stdDays : 0;
    $basic = (int)round($perDay * $summary['presentDays']);
    $perHour = ($stdDays * $stdHours) > 0 ? $salary / ($stdDays * $stdHours) : 0;
    $otAmount = (int)round($perHour * $summary['otHours'] * $otMult);
    $deductions = (int)round($basic * 0.05);
    $beforeAdvance = max(0, $basic + $otAmount - $deductions);
    $outstanding = hrms_dependents($e['id'])['outstanding'];
    $advanceDeduct = round(min($outstanding, $beforeAdvance), 2);

    return [
        'basic' => $basic, 'otAmount' => $otAmount, 'deductions' => $deductions,
        'netPay' => round($beforeAdvance - $advanceDeduct, 2),
        'presentDays' => $summary['presentDays'], 'absentDays' => $summary['absentDays'],
        'otHours' => $summary['otHours'], 'advanceDeducted' => $advanceDeduct,
    ];
}

if ($method === 'GET') {
    if (get('preview') === '1') {
        $e = hrms_emp(trim((string)get('empId')));
        $month = trim((string)get('month'));
        if (!$e || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) json_error('Select an employee and a valid month', 400);
        json_response(['preview' => salary_api_figures($e, $month)]);
    }
    $id = get('id');
    if ($id !== '') {
        $s = salary_api_find($id);
        if (!$s) json_error('Salary slip not found.', 404);
        json_response(['salarySlip' => salary_api_with_emp($s)]);
    }
    json_response(['salarySlips' => array_map('salary_api_with_emp', db_scoped('salarySlips'))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = salary_api_input();
    [$v, $err, $e] = salary_api_validate($in, null);
    if ($err !== null) json_error($err, 400);

    $f = salary_api_figures($e, $v['month']);
    $repayments = $f['advanceDeducted'] > 0 ? hrms_repay_advances_fifo($e['id'], $f['advanceDeducted']) : [];
    $rec = db_save('salarySlips', [
        'id' => uid('SAL'), 'empId' => $e['id'], 'companyId' => $co['id'], 'month' => $v['month'],
        'basic' => $f['basic'], 'otAmount' => $f['otAmount'], 'deductions' => $f['deductions'], 'netPay' => $f['netPay'],
        'presentDays' => $f['presentDays'], 'absentDays' => $f['absentDays'], 'otHours' => $f['otHours'],
        'advanceDeducted' => array_sum(array_column($repayments, 'amount')), 'advanceRepayments' => $repayments,
        'generatedDate' => today(), 'status' => 'paid',
    ]);
    json_response(['salarySlip' => salary_api_with_emp($rec)], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = salary_api_input();
    $id = salary_api_id($in);
    $edit = salary_api_find($id);
    if (!$edit) json_error('Salary slip not found.', 404);

    [$v, $err, $e] = salary_api_validate($in, $edit);
    if ($err !== null) json_error($err, 400);

    // Reverse this slip's previous advance deduction before recomputing, so editing it (e.g. a different
    // month) never leaves a stale repayment stuck against the employee's advances, and the fresh
    // outstanding-balance figure salary_api_figures() reads reflects that reversal.
    if (!empty($edit['advanceRepayments'])) hrms_unrepay_advances($edit['advanceRepayments']);
    $f = salary_api_figures($e, $v['month']);
    $repayments = $f['advanceDeducted'] > 0 ? hrms_repay_advances_fifo($e['id'], $f['advanceDeducted']) : [];
    // array_merge (not $edit + [...]) - see the matching note in api/shifts.php PUT.
    $rec = db_save('salarySlips', array_merge($edit, [
        'empId' => $e['id'], 'month' => $v['month'], 'basic' => $f['basic'], 'otAmount' => $f['otAmount'],
        'deductions' => $f['deductions'], 'netPay' => $f['netPay'], 'presentDays' => $f['presentDays'],
        'absentDays' => $f['absentDays'], 'otHours' => $f['otHours'],
        'advanceDeducted' => array_sum(array_column($repayments, 'amount')), 'advanceRepayments' => $repayments,
    ]));
    json_response(['salarySlip' => salary_api_with_emp($rec)]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = salary_api_id($in);
    $s = salary_api_find($id);
    if (!$s) json_error('Salary slip not found.', 404);
    // Give back whatever advance balance this slip had deducted before removing it.
    if (!empty($s['advanceRepayments'])) hrms_unrepay_advances($s['advanceRepayments']);
    db_delete('salarySlips', $s['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
