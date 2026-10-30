<?php
/**
 * Reminders JSON API.
 * GET  ?id=<id>  -> single reminder
 * GET  (no id)   -> list (scoped to active company - mirrors legacy usage of db_scoped/db_all('reminders'))
 * POST           -> create, mirrors pages/reminderform.php exactly
 *
 * No PUT/DELETE: reminderform.php only ever creates (uid('REM') every submit, no edit branch),
 * and no page in the app deletes a reminder.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function reminders_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function reminders_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('reminders', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $r = reminders_api_find($id);
        if (!$r) json_error('Reminder not found.', 404);
        json_response(['reminder' => $r]);
    }
    json_response(['reminders' => db_scoped('reminders')]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = reminders_api_input();

    $type = ($in['remFormType'] ?? '') === 'creditor' ? 'creditor' : 'debtor';
    $partyId = trim((string)($in['remFormPartyId'] ?? ''));
    $party = $type === 'debtor' ? db_find('customers', $partyId) : db_find('vendors', $partyId);
    if (!$party || ($type === 'debtor' && ($party['companyId'] ?? null) !== $co['id'])) {
        json_error(($type === 'debtor' ? 'Customer' : 'Vendor') . ' not found', 404);
    }

    $remDate = trim((string)($in['remDate'] ?? ''));
    $remAmount = trim((string)($in['remAmount'] ?? ''));
    $remNote = trim((string)($in['remNote'] ?? ''));

    $error = null;
    if ($remDate !== '' && !billing_valid_date($remDate)) $error = 'Invalid reminder date';
    elseif ($remAmount !== '' && (!is_numeric($remAmount) || (float)$remAmount < 0 || (float)$remAmount > 99999999999)) $error = 'Amount must be a valid non-negative number';
    elseif (mb_strlen($remNote) > 500) $error = 'Note must be 500 characters or fewer';
    if ($error !== null) json_error($error, 400);

    $rem = db_tx(function () use ($co, $type, $partyId, $remDate, $remAmount, $remNote) {
        $rec = [
            'id' => uid('REM'), 'companyId' => $co['id'], 'type' => $type, 'partyId' => $partyId,
            'reminderDate' => $remDate ?: today(),
            'amount' => billing_money(is_numeric($remAmount) ? (float)$remAmount : 0),
            'note' => $remNote, 'status' => 'sent',
        ];
        db_save('reminders', $rec);
        return $rec;
    });
    json_response(['reminder' => $rem], 201);
}

json_error('Method not allowed', 405);
