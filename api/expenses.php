<?php
/**
 * Expenses JSON API.
 * GET    ?id=<id>  -> single expense
 * GET    (no id)   -> list (scoped to active company - mirrors pages/expenses.php)
 * POST             -> create, mirrors pages/expenseform.php's non-edit branch exactly
 *                      (also creates the debit/credit journal entry pair, refType 'expense')
 * PUT    ?id=<id>  -> edit, mirrors pages/expenseform.php's edit branch exactly
 *                      (updates the expense and its linked journal entries in place)
 * DELETE ?id=<id>  -> delete, mirrors pages/expenses.php's delete_confirmed exactly
 *                      (removes the expense and its linked journal entries)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/accounts.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$c = current_company();

function expenses_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function expenses_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('expenses', $id) : null;
    if (!$rec || ($rec['companyId'] ?? '') !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

/** Attaches category/paid-from account names for display (mirrors pages/expenses.php's nm()). */
function expenses_api_with_names(array $e): array {
    $cat = accounts_head($e['categoryAccountId'] ?? null);
    $paid = accounts_head($e['paidFromAccountId'] ?? null);
    $e['categoryName'] = $cat ? $cat['name'] : '';
    $e['paidFromName'] = $paid ? $paid['name'] : '';
    return $e;
}

/** Validates a posted amount per accounts_amount(), but from an arbitrary string (not $_POST). */
function expenses_api_amount(string $raw): array {
    $raw = trim($raw);
    if (!is_numeric($raw)) return [0.0, 'Amount must be a valid number'];
    $v = (float)$raw;
    if (!is_finite($v)) return [0.0, 'Amount is too large'];
    if ($v <= 0) return [0.0, 'Amount must be greater than zero'];
    if ($v > ACCOUNTS_MAX_AMOUNT) return [0.0, 'Amount is too large (max 9,999,999,999.99)'];
    return [round($v, 2), null];
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $e = expenses_api_find($id);
        if (!$e) json_error('Expense not found.', 404);
        json_response(['expense' => expenses_api_with_names($e)]);
    }
    json_response(['expenses' => array_map('expenses_api_with_names', accounts_sort_date(accounts_expenses(), true))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = expenses_api_input();

    $dateIn = trim((string)($in['expDate'] ?? ''));
    $cat = trim((string)($in['expCategory'] ?? ''));
    $paid = trim((string)($in['expPaidFrom'] ?? ''));
    $narration = trim((string)($in['expNarration'] ?? ''));
    $amountRaw = (string)($in['expAmount'] ?? '');

    [$amount, $err] = expenses_api_amount($amountRaw);
    $date = $dateIn === '' ? today() : accounts_date($dateIn);
    if (!$cat || !$paid) $err = 'Add both an expense category and a Cash/Bank account first';
    elseif (!accounts_company_head($cat, ['expense']) || !accounts_company_head($paid, ['asset'])) $err = 'Selected category or paid-from account was not found';
    elseif ($err === null && $date === '') $err = 'Enter a valid date';
    elseif ($err === null && mb_strlen($narration) > 500) $err = 'Narration is too long (max 500 characters)';
    if ($err !== null) json_error($err, 400);

    $id = uid('EXP');
    db_tx(function () use ($c, $cat, $paid, $amount, $date, $narration, $id) {
        db_save('expenses', ['id' => $id, 'companyId' => $c['id'], 'date' => $date, 'categoryAccountId' => $cat, 'amount' => $amount, 'paidFromAccountId' => $paid, 'narration' => $narration]);
        db_save('journalEntries', ['id' => uid('JE'), 'companyId' => $c['id'], 'date' => $date, 'accountId' => $cat, 'drCr' => 'debit', 'amount' => $amount, 'narration' => $narration, 'refType' => 'expense', 'refId' => $id]);
        db_save('journalEntries', ['id' => uid('JE'), 'companyId' => $c['id'], 'date' => $date, 'accountId' => $paid, 'drCr' => 'credit', 'amount' => $amount, 'narration' => $narration, 'refType' => 'expense', 'refId' => $id]);
    });
    json_response(['expense' => expenses_api_with_names(expenses_api_find($id))], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = expenses_api_input();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $edit = expenses_api_find($id);
    if (!$edit) json_error('Expense not found.', 404);

    $dateIn = trim((string)($in['expDate'] ?? ''));
    $cat = trim((string)($in['expCategory'] ?? ''));
    $paid = trim((string)($in['expPaidFrom'] ?? ''));
    $narration = trim((string)($in['expNarration'] ?? ''));
    $amountRaw = (string)($in['expAmount'] ?? '');

    [$amount, $err] = expenses_api_amount($amountRaw);
    $date = $dateIn === '' ? today() : accounts_date($dateIn);
    if (!$cat || !$paid) $err = 'Add both an expense category and a Cash/Bank account first';
    elseif (!accounts_company_head($cat, ['expense']) || !accounts_company_head($paid, ['asset'])) $err = 'Selected category or paid-from account was not found';
    elseif ($err === null && $date === '') $err = 'Enter a valid date';
    elseif ($err === null && mb_strlen($narration) > 500) $err = 'Narration is too long (max 500 characters)';
    if ($err !== null) json_error($err, 400);

    db_tx(function () use ($c, $cat, $paid, $amount, $date, $narration, $id, $edit) {
        db_save('expenses', array_merge($edit, ['date' => $date, 'categoryAccountId' => $cat, 'amount' => $amount, 'paidFromAccountId' => $paid, 'narration' => $narration]));
        foreach (db_where('journalEntries', 'refId', $id) as $j) {
            if (($j['refType'] ?? '') !== 'expense') continue;
            $isDebit = $j['drCr'] === 'debit';
            db_save('journalEntries', array_merge($j, ['date' => $date, 'accountId' => $isDebit ? $cat : $paid, 'amount' => $amount, 'narration' => $narration]));
        }
    });
    json_response(['expense' => expenses_api_with_names(expenses_api_find($id))]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $e = expenses_api_find($id);
    if (!$e) json_error('Expense not found.', 404);
    db_tx(function () use ($e) {
        foreach (db_where('journalEntries', 'refId', $e['id']) as $j) if (($j['refType'] ?? '') === 'expense') db_delete('journalEntries', $j['id']);
        db_delete('expenses', $e['id']);
    });
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
