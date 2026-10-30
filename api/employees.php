<?php
/**
 * Employees JSON API.
 * GET    ?id=<id>  -> single employee
 * GET    (no id)   -> list (scoped to active company - mirrors pages/employees.php)
 * POST             -> create, mirrors pages/empform.php's non-edit branch exactly
 * PUT    ?id=<id>  -> update, mirrors pages/empform.php's edit branch exactly
 * DELETE ?id=<id>  -> delete, mirrors pages/employees.php's delete_confirmed exactly
 *                     (refused while an advance is outstanding; cascades attendance/salarySlips/advances)
 *
 * Attachments: the browser reads files with FileReader into {name,type,size,dataUrl,uploadDate}
 * objects and posts them as "newAttachments" (mirrors pages/api/assets.php's approach), instead of
 * $_FILES which hrms_read_attachments() expects for the classic multipart form.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/biometric.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function emp_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function emp_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Validates new attachment payloads (dataUrl based), same rules as hrms_read_attachments(). Returns [records, error|null]. */
function emp_api_read_attachments(array $items): array {
    $out = [];
    $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'csv'];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $name = basename(str_replace('\\', '/', (string)($item['name'] ?? '')));
        if ($name === '') continue;
        $dataUrl = (string)($item['dataUrl'] ?? '');
        if (!preg_match('/^data:([^;,]*)(;base64)?,/', $dataUrl, $m)) return [[], 'File "' . $name . '" could not be read.'];
        $size = (int)($item['size'] ?? 0);
        if ($size > 2 * 1024 * 1024) return [[], $name . ' is larger than 2 MB'];
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed, true)) return [[], $name . ': file type not allowed (use PDF, image, Word, Excel, TXT or CSV)'];
        if (count($out) >= 10) return [[], 'Maximum 10 files at a time'];
        $type = (string)($item['type'] ?? '') ?: ($m[1] ?: 'application/octet-stream');
        $out[] = ['name' => mb_substr($name, 0, 150), 'type' => $type, 'size' => $size, 'dataUrl' => $dataUrl, 'uploadDate' => today()];
    }
    return [$out, null];
}

/**
 * Validates + builds the save-ready values, mirroring pages/empform.php exactly.
 * Returns [values, error|null, newFiles].
 */
function emp_api_validate(array $in, ?array $edit): array {
    $co = current_company();
    $shifts = db_scoped('shiftPatterns');
    $depts = hrms_departments();

    $v = [
        'name' => trim((string)($in['name'] ?? '')), 'dept' => trim((string)($in['dept'] ?? '')),
        'desig' => trim((string)($in['desig'] ?? '')), 'shift' => trim((string)($in['shift'] ?? '')),
        'phone' => preg_replace('/\D/', '', trim((string)($in['phone'] ?? ''))), 'doj' => trim((string)($in['doj'] ?? '')),
        'salary' => trim((string)($in['salary'] ?? '')),
        'address' => trim((string)($in['address'] ?? '')), 'city' => trim((string)($in['city'] ?? '')),
        'state' => trim((string)($in['state'] ?? '')), 'pincode' => trim((string)($in['pincode'] ?? '')),
        'bankName' => trim((string)($in['bankName'] ?? '')), 'bankBranch' => trim((string)($in['bankBranch'] ?? '')),
        'bankAcc' => preg_replace('/\D/', '', trim((string)($in['bankAcc'] ?? ''))), 'bankIfsc' => strtoupper(trim((string)($in['bankIfsc'] ?? ''))),
        'bankHolder' => trim((string)($in['bankHolder'] ?? '')), 'bioId' => trim((string)($in['bioId'] ?? '')),
    ];

    [$files, $err] = emp_api_read_attachments((array)($in['newAttachments'] ?? []));

    $maxLen = ['name' => 120, 'dept' => 60, 'desig' => 80, 'phone' => 20, 'address' => 200, 'city' => 60, 'state' => 60, 'pincode' => 10,
        'bankName' => 80, 'bankBranch' => 80, 'bankAcc' => 30, 'bankIfsc' => 15, 'bankHolder' => 120, 'bioId' => 20];
    $shiftOk = false;
    foreach ($shifts as $s) if ($s['id'] === $v['shift']) $shiftOk = true;
    $tooLong = '';
    foreach ($maxLen as $k => $m) if (mb_strlen($v[$k]) > $m) { $tooLong = $k; break; }

    if ($err) {
        // keep $err
    } elseif ($v['name'] === '') {
        $err = 'Employee name is required';
    } elseif ($v['address'] === '') {
        $err = 'Address is required';
    } elseif ($v['city'] === '') {
        $err = 'City is required';
    } elseif ($v['state'] === '') {
        $err = 'State is required';
    } elseif ($v['pincode'] === '') {
        $err = 'Pincode is required';
    } elseif (!preg_match('/^[0-9]{6}$/', $v['pincode'])) {
        $err = 'Pincode must be a 6-digit number';
    } elseif ($tooLong !== '') {
        $err = 'Value too long for ' . $tooLong . ' (max ' . $maxLen[$tooLong] . ' characters)';
    } elseif ($v['phone'] !== '' && ($pe = validate_phone($v['phone'], false, 'Phone number'))) {
        $err = $pe;
    } elseif ($v['bankIfsc'] !== '' && !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $v['bankIfsc'])) {
        $err = 'Invalid IFSC code format (e.g. SBIN0001234: 4 letters, 0, 6 letters/digits)';
    } elseif ($v['bankAcc'] !== '' && !preg_match('/^[0-9]{9,18}$/', $v['bankAcc'])) {
        $err = 'Bank account number must be between 9 and 18 digits';
    } elseif ($v['dept'] !== '' && !in_array($v['dept'], $depts, true)) {
        $err = 'Select a valid department';
    } elseif ($shifts && !$shiftOk) {
        $err = 'Select a valid shift';
    } elseif (!hrms_valid_date($v['doj'])) {
        $err = 'Enter a valid date of joining';
    } elseif (!is_numeric($v['salary']) || (float)$v['salary'] < 0 || (float)$v['salary'] > 9999999) {
        $err = 'Monthly salary must be a number between 0 and 99,99,999';
    } elseif ($v['bioId'] !== '' && ($other = bio_find_employee($v['bioId'])) && (!$edit || $other['id'] !== $edit['id'])) {
        $err = 'That Biometric Device User ID is already assigned to ' . $other['name'];
    }

    return [$v, $err, $files];
}

/** Attaches shift name for display convenience (list/detail). */
function emp_api_with_shift(array $e): array {
    $sh = hrms_shift($e['shiftId'] ?? null);
    $e['shiftName'] = $sh ? $sh['name'] : null;
    return $e;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $e = hrms_emp($id);
        if (!$e) json_error('Employee not found.', 404);
        json_response(['employee' => emp_api_with_shift($e)]);
    }
    json_response(['employees' => array_map('emp_api_with_shift', db_scoped('employees'))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = emp_api_input();
    [$v, $err, $files] = emp_api_validate($in, null);
    if ($err !== null) json_error($err, 400);

    $name = $v['name'];
    $saved = db_tx(function () use ($v, $name, $co, $files) {
        $n = count(db_all('employees')) + 1;
        while (db_find('employees', 'EMP' . str_pad((string)$n, 3, '0', STR_PAD_LEFT))) $n++;
        return db_save('employees', [
            'id' => 'EMP' . str_pad((string)$n, 3, '0', STR_PAD_LEFT), 'companyId' => $co['id'], 'name' => $name,
            'dept' => $v['dept'], 'designation' => $v['desig'], 'shiftId' => $v['shift'],
            'phone' => $v['phone'], 'doj' => $v['doj'], 'salary' => hrms_num_or0($v['salary']),
            'status' => 'active', 'geoLock' => true,
            'address' => $v['address'], 'city' => $v['city'], 'state' => $v['state'], 'pincode' => $v['pincode'],
            'bankName' => $v['bankName'], 'bankBranch' => $v['bankBranch'],
            'bankAccountNo' => $v['bankAcc'], 'bankIfsc' => $v['bankIfsc'],
            'bankAccountHolder' => $v['bankHolder'] ?: $name,
            'bioId' => $v['bioId'],
            'attachments' => $files,
        ]);
    });

    if ($saved['bioId'] ?? '') {
        bio_reprocess_unmatched($saved);
        bio_push_employee_to_device($saved);
    }
    json_response(['employee' => emp_api_with_shift(hrms_emp($saved['id']))], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = emp_api_input();
    $id = emp_api_id($in);
    $edit = hrms_emp($id);
    if (!$edit) json_error('Employee not found.', 404);

    [$v, $err, $files] = emp_api_validate($in, $edit);
    if ($err !== null) json_error($err, 400);

    $name = $v['name'];
    // The edited values must win over $edit's own stale copy of these same keys - PHP's array union
    // (+) keeps the LEFT operand's value on a key collision, so the new values go first and $edit only
    // fills in whatever this form doesn't cover (id, companyId, status, geoLock, ...).
    $saved = db_save('employees', [
        'name' => $name, 'dept' => $v['dept'], 'designation' => $v['desig'], 'shiftId' => $v['shift'],
        'phone' => $v['phone'], 'doj' => $v['doj'], 'salary' => hrms_num_or0($v['salary']),
        'address' => $v['address'], 'city' => $v['city'], 'state' => $v['state'], 'pincode' => $v['pincode'],
        'bankName' => $v['bankName'], 'bankBranch' => $v['bankBranch'],
        'bankAccountNo' => $v['bankAcc'], 'bankIfsc' => $v['bankIfsc'],
        'bankAccountHolder' => $v['bankHolder'] ?: $name,
        'bioId' => $v['bioId'],
        'attachments' => array_merge($edit['attachments'] ?? [], $files),
    ] + $edit);

    if ($saved['bioId'] ?? '') {
        bio_reprocess_unmatched($saved);
        bio_push_employee_to_device($saved);
    }
    json_response(['employee' => emp_api_with_shift(hrms_emp($id))]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = emp_api_id($in);
    $emp = hrms_emp($id);
    if (!$emp) json_error('Employee not found.', 404);
    $dep = hrms_dependents($emp['id']);
    if ($dep['outstanding'] > 0) {
        json_error('Cannot delete ' . ($emp['name'] ?? $emp['id']) . ': salary advance of ' . inr($dep['outstanding']) . ' is still outstanding. Record the repayment first.', 422);
    }
    db_tx(function () use ($emp, $dep) {
        foreach ($dep['attendance'] as $r) db_delete('attendance', $r['id']);
        foreach ($dep['salarySlips'] as $r) db_delete('salarySlips', $r['id']);
        foreach ($dep['advances'] as $r) db_delete('advances', $r['id']);
        db_delete('employees', $emp['id']);
    });
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
