<?php
/**
 * Shift Patterns JSON API (the OT policy card on pages/shifts.php stays a normal server-posted
 * form — it edits per-company settings, not a shiftPatterns record, so it is out of scope here).
 * GET    ?id=<id>  -> single shift pattern
 * GET    (no id)   -> list (scoped to active company - mirrors pages/shifts.php)
 * POST             -> create, mirrors pages/shiftform.php's non-edit branch exactly
 * PUT    ?id=<id>  -> update, mirrors pages/shiftform.php's edit branch exactly
 * DELETE ?id=<id>  -> delete, mirrors pages/shifts.php's delete_confirmed exactly
 *                     (refused while assigned to any employee)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function shift_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function shift_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

function shift_api_find(string $id): ?array {
    $sh = $id !== '' ? db_find('shiftPatterns', $id) : null;
    if (!$sh || ($sh['companyId'] ?? '') !== (current_company()['id'] ?? '')) return null;
    return $sh;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $sh = shift_api_find($id);
        if (!$sh) json_error('Shift pattern not found.', 404);
        json_response(['shiftPattern' => $sh]);
    }
    json_response(['shiftPatterns' => db_scoped('shiftPatterns')]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = shift_api_input();
    $name = trim((string)($in['name'] ?? ''));
    $start = trim((string)($in['start'] ?? ''));
    $end = trim((string)($in['end'] ?? ''));
    $hoursRaw = (string)($in['hours'] ?? '');
    $hrs = is_numeric($hoursRaw) ? (float)$hoursRaw : 0;
    // Optional per-shift OT multiplier override; blank/0 falls back to the company's OT Policy multiplier
    // (hrms_ot_rule()) wherever this shift's OT is actually computed (Attendance, Salary Slips).
    $otMultRaw = (string)($in['otMultiplier'] ?? '');
    $otMult = is_numeric($otMultRaw) ? (float)$otMultRaw : 0;

    if (mb_strlen($name) > 80) json_error('Shift name is too long (max 80 characters)', 400);
    if (!hrms_valid_time($start) || !hrms_valid_time($end)) json_error('Enter valid start and end times', 400);
    if ($hrs <= 0 || $hrs > 24) json_error('Duration must be between 0 and 24 hours', 400);
    if ($otMult < 0 || $otMult > 5) json_error('OT multiplier must be between 0 and 5 (leave 0 to use the company default)', 400);

    $rec = [
        'id' => uid('SH'), 'companyId' => $co['id'], 'name' => $name ?: 'New Shift',
        'startTime' => $start, 'endTime' => $end, 'hours' => ($hrs != 0 ? $hrs : 8), 'otMultiplier' => $otMult,
    ];
    db_save('shiftPatterns', $rec);
    json_response(['shiftPattern' => shift_api_find($rec['id'])], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = shift_api_input();
    $id = shift_api_id($in);
    $edit = shift_api_find($id);
    if (!$edit) json_error('Shift pattern not found.', 404);

    $name = trim((string)($in['name'] ?? ''));
    $start = trim((string)($in['start'] ?? ''));
    $end = trim((string)($in['end'] ?? ''));
    $hoursRaw = (string)($in['hours'] ?? '');
    $hrs = is_numeric($hoursRaw) ? (float)$hoursRaw : 0;
    $otMultRaw = (string)($in['otMultiplier'] ?? '');
    $otMult = is_numeric($otMultRaw) ? (float)$otMultRaw : 0;

    if (mb_strlen($name) > 80) json_error('Shift name is too long (max 80 characters)', 400);
    if (!hrms_valid_time($start) || !hrms_valid_time($end)) json_error('Enter valid start and end times', 400);
    if ($hrs <= 0 || $hrs > 24) json_error('Duration must be between 0 and 24 hours', 400);
    if ($otMult < 0 || $otMult > 5) json_error('OT multiplier must be between 0 and 5 (leave 0 to use the company default)', 400);

    // array_merge (not $edit + [...]) so these new values actually override $edit's old ones for keys
    // the record already has - PHP's `+` operator keeps the LEFT array's value on a key collision, which
    // would silently discard every edit to an already-saved field.
    db_save('shiftPatterns', array_merge($edit, [
        'name' => $name ?: 'New Shift', 'startTime' => $start, 'endTime' => $end, 'hours' => ($hrs != 0 ? $hrs : 8), 'otMultiplier' => $otMult,
    ]));
    json_response(['shiftPattern' => shift_api_find($id)]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = shift_api_id($in);
    $sh = shift_api_find($id);
    if (!$sh) json_error('Shift pattern not found.', 404);
    $inUse = false;
    foreach (db_scoped('employees') as $emp) if (($emp['shiftId'] ?? '') === $sh['id']) { $inUse = true; break; }
    if ($inUse) json_error('Cannot delete "' . $sh['name'] . '" — it is assigned to one or more employees', 422);
    db_delete('shiftPatterns', $sh['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
