<?php
/**
 * Debit Notes JSON API (read + delete only).
 * Debit notes are only ever created as a side effect of raising a return (see api/returns.php) and
 * are edited independently only from the pages/debitnotedetail.php workflow page, which is out of
 * scope for this batch and still uses its own server-rendered POST form.
 *
 * GET    ?id=<id>  -> single debit note
 * GET    (no id)   -> list (scoped to active company - mirrors pages/returns.php's "Debit Notes Issued" table)
 * DELETE ?id=<id>  -> delete (standalone path from the Returns list "Debit Notes Issued" table).
 *                      Also removes the linked refType=debitnote journal entries so the ledger never
 *                      keeps a posting for a debit note that no longer exists. Does not touch the
 *                      linked return or its stock - the material was still physically returned to the
 *                      vendor; only the accounting side is undone here (same asymmetry as before).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];

function debitnotes_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Scoped debit note lookup (mirrors purchasing_require() but returns null instead of redirecting). */
function debitnotes_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('debitNotes', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

/** Vendor display name attached for the list/detail view (mirrors pages/returns.php's use of purchasing_vendor_name()). */
function debitnotes_api_with_vendor(array $d): array {
    $d['vendorName'] = purchasing_vendor_name($d['vendorId'] ?? '');
    return $d;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $d = debitnotes_api_find($id);
        if (!$d) json_error('Debit note not found.', 404);
        json_response(['debitNote' => debitnotes_api_with_vendor($d)]);
    }
    json_response(['debitNotes' => array_map('debitnotes_api_with_vendor', db_scoped('debitNotes'))]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = debitnotes_api_id($in);
    $d = debitnotes_api_find($id);
    if (!$d) json_error('Debit note not found.', 404);
    db_tx(function () use ($d) {
        foreach (array_filter(db_where('journalEntries', 'refId', $d['id']), fn($j) => ($j['refType'] ?? '') === 'debitnote') as $j) db_delete('journalEntries', $j['id']);
        db_delete('debitNotes', $d['id']);
    });
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
