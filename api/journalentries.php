<?php
/**
 * Journal Entries JSON API (manual entries only — mirrors pages/ledger.php's journal tab
 * and pages/journalentryform.php exactly).
 * GET    ?id=<id>  -> single journal entry
 * GET    (no id)   -> list (scoped to active company, newest date first - mirrors ledger.php journal tab)
 * POST             -> create, mirrors pages/journalentryform.php's non-edit branch exactly
 * PUT    ?id=<id>  -> edit, mirrors pages/journalentryform.php's edit branch exactly
 * DELETE ?id=<id>  -> delete, mirrors pages/ledger.php's delete_confirmed (journal tab) exactly
 *
 * Auto-created entries (refType set, e.g. posted from an expense) are protected: they cannot
 * be edited or deleted through this endpoint, exactly like journalentryform.php / ledger.php.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/accounts.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$c = current_company();

function je_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function je_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('journalEntries', $id) : null;
    if (!$rec || ($rec['companyId'] ?? '') !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

/** Attaches the account name for display (mirrors ledger.php's journal tab). */
function je_api_with_name(array $j): array {
    $a = accounts_head($j['accountId'] ?? null);
    $j['accountName'] = $a ? $a['name'] : '';
    return $j;
}

/** Validates a posted amount per accounts_amount(), but from an arbitrary string (not $_POST). */
function je_api_amount(string $raw): array {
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
        $j = je_api_find($id);
        if (!$j) json_error('Journal entry not found.', 404);
        json_response(['journalEntry' => je_api_with_name($j)]);
    }
    json_response(['journalEntries' => array_map('je_api_with_name', accounts_sort_date(accounts_journal(), true))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = je_api_input();

    $dateIn = trim((string)($in['jeDate'] ?? ''));
    $account = trim((string)($in['jeAccount'] ?? ''));
    $drcr = ($in['jeDrCr'] ?? '') === 'credit' ? 'credit' : 'debit';
    $narr = trim((string)($in['jeNarration'] ?? ''));
    $amountRaw = (string)($in['jeAmount'] ?? '');

    [$amount, $err] = je_api_amount($amountRaw);
    $date = $dateIn === '' ? today() : accounts_date($dateIn);
    if (!$account) $err = 'Add an account head first';
    elseif (!accounts_company_head($account)) $err = 'Selected account was not found';
    elseif ($err === null && $date === '') $err = 'Enter a valid date';
    elseif ($err === null && mb_strlen($narr) > 500) $err = 'Narration is too long (max 500 characters)';
    if ($err !== null) json_error($err, 400);

    $id = uid('JE');
    db_save('journalEntries', ['id' => $id, 'companyId' => $c['id'], 'date' => $date, 'accountId' => $account, 'drCr' => $drcr, 'amount' => $amount, 'narration' => $narr]);
    json_response(['journalEntry' => je_api_with_name(je_api_find($id))], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = je_api_input();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $edit = je_api_find($id);
    if (!$edit) json_error('Journal entry not found.', 404);
    if (!empty($edit['refType'])) json_error('This entry was posted automatically from ' . $edit['refType'] . ' ' . ($edit['refId'] ?? '') . ' and cannot be edited here.', 422);

    $dateIn = trim((string)($in['jeDate'] ?? ''));
    $account = trim((string)($in['jeAccount'] ?? ''));
    $drcr = ($in['jeDrCr'] ?? '') === 'credit' ? 'credit' : 'debit';
    $narr = trim((string)($in['jeNarration'] ?? ''));
    $amountRaw = (string)($in['jeAmount'] ?? '');

    [$amount, $err] = je_api_amount($amountRaw);
    $date = $dateIn === '' ? today() : accounts_date($dateIn);
    if (!$account) $err = 'Add an account head first';
    elseif (!accounts_company_head($account)) $err = 'Selected account was not found';
    elseif ($err === null && $date === '') $err = 'Enter a valid date';
    elseif ($err === null && mb_strlen($narr) > 500) $err = 'Narration is too long (max 500 characters)';
    if ($err !== null) json_error($err, 400);

    db_save('journalEntries', array_merge($edit, ['date' => $date, 'accountId' => $account, 'drCr' => $drcr, 'amount' => $amount, 'narration' => $narr]));
    json_response(['journalEntry' => je_api_with_name(je_api_find($id))]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $j = je_api_find($id);
    if (!$j) json_error('Journal entry not found.', 404);
    if (!empty($j['refType'])) json_error('This entry was posted automatically from ' . $j['refType'] . ' ' . ($j['refId'] ?? '') . ' and cannot be deleted here.', 422);
    db_delete('journalEntries', $j['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
