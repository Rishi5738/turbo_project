<?php
/** Shared helpers for the HRMS module (employees, attendance, advances, shifts, salary). */

/** JS-style `Number(x) || $default` for a POST field (0 / empty / non-numeric => default). */
function hrms_num(string $key, float $default): float {
    $v = post_num($key, 0);
    return $v != 0 ? $v : $default;
}

/** Employee of the active company or null. */
function hrms_emp(?string $id): ?array {
    $e = db_find('employees', $id);
    return ($e && ($e['companyId'] ?? '') === current_company()['id']) ? $e : null;
}

/** Any employee (all companies) by id, like legacy getEmp(). */
function hrms_emp_any(?string $id): ?array {
    return db_find('employees', $id);
}

function hrms_shift(?string $id): ?array {
    return db_find('shiftPatterns', $id);
}

function hrms_departments(): array {
    $d = setting_get('departments');
    return is_array($d) && $d ? $d : ['Production', 'Quality', 'Stores', 'Accounts', 'HR', 'Admin', 'Dispatch', 'Maintenance'];
}

/** CSV + PDF buttons as GET forms (keep the .btn-soft look and id-based hover colours). */
function hrms_export_buttons(string $idPrefix): string {
    $keep = '';
    foreach ($_GET as $k => $v) {
        if ($k === 'export' || is_array($v)) continue;
        $keep .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    $out = '';
    foreach ([['Csv', 'csv', 'CSV', 'green'], ['Pdf', 'print', 'PDF', 'red']] as [$suffix, $val, $label, $col]) {
        $out .= '<form method="get" style="display:contents">' . $keep . '<input type="hidden" name="export" value="' . $val . '">'
              . '<button class="btn-soft" id="' . h($idPrefix . $suffix) . '"><i class="fa-solid fa-download me-1" style="color:var(--pp-' . $col . ')"></i>' . $label . '</button></form>';
    }
    return $out;
}

/** Number as JS would print it (no trailing zeros). */
function hrms_n($n): string {
    if ($n === null || $n === '') return '0';
    $f = (float)$n;
    return $f == floor($f) ? (string)(int)$f : rtrim(rtrim(number_format($f, 10, '.', ''), '0'), '.');
}

/** JS toFixed(1). */
function hrms_fix1($n): string {
    return number_format((float)$n, 1, '.', '');
}

/** Read uploaded files (input name[] multiple) into legacy attachment records. Returns [attachments, errorOrNull]. */
function hrms_read_attachments(string $field): array {
    $out = [];
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'])) return [$out, null];
    foreach ($f['name'] as $i => $name) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        if ($f['error'][$i] !== UPLOAD_ERR_OK) return [[], 'Upload failed for ' . $name];
        if ($f['size'][$i] > 2 * 1024 * 1024) return [[], $name . ' is larger than 2 MB'];
        $ext = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'csv'], true)) return [[], $name . ': file type not allowed (use PDF, image, Word, Excel, TXT or CSV)'];
        if (count($out) >= 10) return [[], 'Maximum 10 files at a time'];
        $type = $f['type'][$i] ?: 'application/octet-stream';
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($f['tmp_name'][$i]) : '';
        if ($mime !== '') $type = $mime;
        $out[] = [
            'name' => mb_substr(basename((string)$name), 0, 150), 'type' => $type, 'size' => (int)$f['size'][$i],
            'dataUrl' => 'data:' . $type . ';base64,' . base64_encode((string)file_get_contents($f['tmp_name'][$i])),
            'uploadDate' => today(),
        ];
    }
    return [$out, null];
}

function hrms_file_size_label(int $bytes): string {
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1024 * 1024) return number_format($bytes / 1024, 1, '.', '') . ' KB';
    return number_format($bytes / 1024 / 1024, 1, '.', '') . ' MB';
}

/** JS `Number(x) || 0` for an already-read string. */
function hrms_num_or0(string $s) {
    return is_numeric($s) ? $s + 0 : 0;
}

/** True for a real YYYY-MM-DD calendar date. */
function hrms_valid_date(string $s): bool {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

/** True for HH:MM (24h). */
function hrms_valid_time(string $s): bool {
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s);
}

/** Records that reference an employee: attendance / salary slips / advances (+ outstanding advance balance). */
function hrms_dependents(string $empId): array {
    $att = db_where('attendance', 'empId', $empId);
    $sal = db_where('salarySlips', 'empId', $empId);
    $adv = array_values(array_filter(db_all('advances'), fn($a) => ($a['empId'] ?? '') === $empId));
    $outstanding = 0;
    foreach ($adv as $a) $outstanding += max(0, ($a['amount'] ?? 0) - ($a['repaidAmount'] ?? 0));
    return ['attendance' => $att, 'salarySlips' => $sal, 'advances' => $adv, 'outstanding' => $outstanding];
}

/** The standard-hours / OT-multiplier an employee's OT is actually computed against: their assigned
 *  shift pattern's own values when set, else the company-wide OT Policy (Shift & OT Configuration). */
function hrms_ot_rule(?array $shift, array $co): array {
    $stdHours = (float)($shift['hours'] ?? 0);
    if ($stdHours <= 0) $stdHours = (float)($co['shiftHours'] ?? 12);
    $otMult = (float)($shift['otMultiplier'] ?? 0);
    if ($otMult <= 0) $otMult = (float)($co['otMultiplier'] ?? 1.5);
    return [$stdHours, $otMult];
}

/** An employee's attendance rows for one "YYYY-MM" month. */
function hrms_month_attendance(string $empId, string $month): array {
    $rows = [];
    foreach (db_where('attendance', 'empId', $empId) as $a) {
        if (strncmp((string)($a['date'] ?? ''), $month, 7) === 0) $rows[] = $a;
    }
    return $rows;
}

/** Present days / OT hours for an employee's month, straight off the attendance records logged there
 *  (manual or biometric) - this is what Salary Slip generation pulls instead of manual OT entry. */
function hrms_month_summary(string $empId, string $month): array {
    $rows = hrms_month_attendance($empId, $month);
    $present = 0;
    $ot = 0.0;
    foreach ($rows as $a) {
        if (($a['status'] ?? '') === 'present') $present++;
        $ot += (float)($a['otHours'] ?? 0);
    }
    return ['presentDays' => $present, 'absentDays' => max(0, count($rows) - $present), 'otHours' => round($ot, 2), 'daysLogged' => count($rows)];
}

/** Applies $amount across an employee's outstanding advances, oldest first, updating each one's
 *  repaidAmount/status exactly like api/advances.php's own repay action (capped at the total
 *  outstanding, so a salary slip can never over-repay). Returns the per-advance breakdown actually
 *  applied - [['advanceId'=>.., 'amount'=>..], ...] - so a deleted/edited slip can reverse precisely
 *  the same advances via hrms_unrepay_advances() instead of guessing. */
function hrms_repay_advances_fifo(string $empId, float $amount): array {
    if ($amount <= 0) return [];
    $adv = array_values(array_filter(db_all('advances'), fn($a) => ($a['empId'] ?? '') === $empId && ($a['status'] ?? '') !== 'repaid'));
    usort($adv, fn($a, $b) => strcmp((string)($a['date'] ?? ''), (string)($b['date'] ?? '')));
    $remaining = $amount;
    $breakdown = [];
    foreach ($adv as $a) {
        if ($remaining <= 0.0001) break;
        $bal = max(0, (float)($a['amount'] ?? 0) - (float)($a['repaidAmount'] ?? 0));
        if ($bal <= 0) continue;
        $pay = round(min($bal, $remaining), 2);
        $a['repaidAmount'] = (float)($a['repaidAmount'] ?? 0) + $pay;
        $a['status'] = $a['repaidAmount'] >= $a['amount'] ? 'repaid' : 'partial';
        db_save('advances', $a);
        $remaining -= $pay;
        $breakdown[] = ['advanceId' => $a['id'], 'amount' => $pay];
    }
    return $breakdown;
}

/** Reverses exactly the advance repayments a salary slip's own 'advanceRepayments' breakdown recorded -
 *  called when that slip is deleted or regenerated, so its advance deduction isn't left stuck repaid. */
function hrms_unrepay_advances(array $breakdown): void {
    foreach ($breakdown as $r) {
        $a = db_find('advances', (string)($r['advanceId'] ?? ''));
        if (!$a) continue;
        $a['repaidAmount'] = max(0, (float)($a['repaidAmount'] ?? 0) - (float)($r['amount'] ?? 0));
        $a['status'] = $a['repaidAmount'] <= 0 ? 'pending' : (($a['repaidAmount'] ?? 0) >= ($a['amount'] ?? 0) ? 'repaid' : 'partial');
        db_save('advances', $a);
    }
}
