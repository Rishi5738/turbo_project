<?php
/**
 * Salary Advances JSON API.
 * GET    ?id=<id>          -> single advance (with employee name + outstanding balance)
 * GET    (no id)           -> list (scoped to active company - mirrors pages/attendance.php?tab=advances,
 *                              the only place advances are currently listed in the app)
 * POST                     -> create, mirrors pages/advanceform.php exactly
 * POST ?action=repay&id=.. -> record a repayment, mirrors pages/repayadvanceform.php exactly
 *                              (also accepts action:'repay' in the JSON body instead of the query string)
 * DELETE ?id=<id>          -> not offered by any existing page (attendance.php has no delete-advance
 *                              action), so intentionally NOT implemented here - out of scope.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function adv_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function adv_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

function adv_api_find(string $id): ?array {
    $a = $id !== '' ? db_find('advances', $id) : null;
    if (!$a || ($a['companyId'] ?? '') !== (current_company()['id'] ?? '')) return null;
    return $a;
}

/** Attaches employee name + outstanding balance, mirroring pages/attendance.php's advances tab. */
function adv_api_with_emp(array $a): array {
    $e = hrms_emp_any($a['empId'] ?? null);
    $a['empName'] = $e['name'] ?? null;
    $a['balance'] = ($a['amount'] ?? 0) - ($a['repaidAmount'] ?? 0);
    return $a;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $a = adv_api_find($id);
        if (!$a) json_error('Advance not found.', 404);
        json_response(['advance' => adv_api_with_emp($a)]);
    }
    json_response(['advances' => array_map('adv_api_with_emp', db_scoped('advances'))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = adv_api_input();
    $action = (string)($_GET['action'] ?? $in['action'] ?? '');

    if ($action === 'repay') {
        $id = adv_api_id($in);
        $a = adv_api_find($id);
        if (!$a) json_error('Advance not found.', 404);

        $amtRaw = (string)($in['amount'] ?? '');
        $amt = is_numeric($amtRaw) ? (float)$amtRaw : 0;
        $bal = ($a['amount'] ?? 0) - ($a['repaidAmount'] ?? 0);

        if ($bal <= 0) json_error('This advance is already fully repaid.', 422);
        if ($amt <= 0) json_error('Enter a repayment amount greater than zero', 400);
        if ($amt > $bal + 0.005) json_error('Repayment cannot exceed the outstanding balance of ' . inr($bal), 400);

        $a['repaidAmount'] = ($a['repaidAmount'] ?? 0) + $amt;
        $a['status'] = $a['repaidAmount'] >= $a['amount'] ? 'repaid' : 'partial';
        $rec = db_save('advances', $a);
        json_response(['advance' => adv_api_with_emp($rec)]);
    }

    // ---- create, mirrors pages/advanceform.php ----
    $empId = trim((string)($in['empId'] ?? ''));
    $date = trim((string)($in['date'] ?? ''));
    $amountRaw = (string)($in['amount'] ?? '');
    $amount = is_numeric($amountRaw) ? (float)$amountRaw : 0.0;
    $reason = trim((string)($in['reason'] ?? ''));

    $e = hrms_emp($empId);
    if (!$e || $amount <= 0) {
        json_error('Employee and a valid amount are required', 400);
    } elseif ($amount > 9999999) {
        json_error('Amount is too large', 400);
    } elseif ($date !== '' && !hrms_valid_date($date)) {
        json_error('Enter a valid date', 400);
    } elseif (mb_strlen($reason) > 200) {
        json_error('Reason is too long (max 200 characters)', 400);
    }

    $rec = db_save('advances', [
        'id' => uid('ADV'), 'companyId' => $co['id'], 'empId' => $empId, 'date' => $date ?: today(),
        'amount' => $amount + 0, 'reason' => $reason, 'status' => 'pending', 'repaidAmount' => 0,
    ]);
    json_response(['advance' => adv_api_with_emp($rec)], 201);
}

json_error('Method not allowed', 405);
