<?php
/**
 * Account Heads JSON API (mirrors pages/ledger.php's accounts tab and
 * pages/accountheadform.php exactly).
 * GET    ?id=<id>  -> single account head
 * GET    (no id)   -> list (scoped to active company - mirrors ledger.php accounts tab)
 * POST             -> create, mirrors pages/accountheadform.php exactly
 * PUT    ?id=<id>  -> rename/retype an account head (same name/type validation as create;
 *                      openingBalance/openingBalanceType are managed by pages/openingbalanceform.php
 *                      and are left untouched here, out of this batch's scope)
 * DELETE ?id=<id>  -> delete, guarded exactly like the "expcat" quick-add delete in
 *                      pages/pooptions.php: blocked if the account head is referenced by any
 *                      expense or journal entry
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/accounts.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$c = current_company();

function ah_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function ah_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('accountHeads', $id) : null;
    if (!$rec || ($rec['companyId'] ?? '') !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $a = ah_api_find($id);
        if (!$a) json_error('Account not found.', 404);
        json_response(['accountHead' => $a]);
    }
    json_response(['accountHeads' => accounts_heads()]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = ah_api_input();

    $name = trim((string)($in['ahName'] ?? ''));
    $type = (string)($in['ahType'] ?? '');
    if (!in_array($type, ['asset', 'liability', 'income', 'expense'], true)) $type = 'expense';

    $err = null;
    if ($name === '') $err = 'Account name is required';
    elseif (mb_strlen($name) > 150) $err = 'Account name is too long (max 150 characters)';
    else foreach (accounts_heads() as $x) if (mb_strtolower(trim($x['name'])) === mb_strtolower($name)) { $err = 'An account named "' . $x['name'] . '" already exists'; break; }
    if ($err !== null) json_error($err, 400);

    $id = uid('AH');
    db_save('accountHeads', ['id' => $id, 'companyId' => $c['id'], 'name' => $name, 'type' => $type, 'openingBalance' => 0,
        'openingBalanceType' => ($type === 'income' || $type === 'liability') ? 'credit' : 'debit']);
    json_response(['accountHead' => ah_api_find($id)], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = ah_api_input();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $edit = ah_api_find($id);
    if (!$edit) json_error('Account not found.', 404);

    $name = trim((string)($in['ahName'] ?? ''));
    $type = (string)($in['ahType'] ?? '');
    if (!in_array($type, ['asset', 'liability', 'income', 'expense'], true)) $type = 'expense';

    $err = null;
    if ($name === '') $err = 'Account name is required';
    elseif (mb_strlen($name) > 150) $err = 'Account name is too long (max 150 characters)';
    else foreach (accounts_heads() as $x) if ($x['id'] !== $id && mb_strtolower(trim($x['name'])) === mb_strtolower($name)) { $err = 'An account named "' . $x['name'] . '" already exists'; break; }
    if ($err !== null) json_error($err, 400);

    db_save('accountHeads', array_merge($edit, ['name' => $name, 'type' => $type]));
    json_response(['accountHead' => ah_api_find($id)]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $a = ah_api_find($id);
    if (!$a) json_error('Account not found.', 404);
    if (db_where('expenses', 'categoryAccountId', $id) || db_where('expenses', 'paidFromAccountId', $id) || db_where('journalEntries', 'accountId', $id))
        json_error('This account has expenses or journal entries linked to it and cannot be deleted.', 422);
    db_delete('accountHeads', $id);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
