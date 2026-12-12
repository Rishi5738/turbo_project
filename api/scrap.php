<?php
/**
 * Scrap Entries JSON API - read only.
 * GET    ?id=<id>  -> single scrap entry
 * GET    (no id)   -> list (scoped to active company, sorted newest date first - mirrors pages/scrap.php)
 *
 * No POST/PUT/DELETE: pages/scrap.php has no create form, entries come from production workflows.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_once __DIR__ . '/../includes/modules/accounts.php'; // accounts_sync_entries/accounts_remove_entries (Scrap Sold ledger posting)

/** Posts (or clears) this scrap entry's ledger impact - Credit, only once it's actually sold for real
 *  money (Dr Bank / Cr Scrap Sales); "in-store" or "sent-recycle" aren't a sale, so nothing posts for
 *  those - same idempotent pattern as every other module's accounts_sync_entries() call. */
function scrap_api_sync_ledger(array $s): void {
    $amt = ($s['disposedStatus'] ?? '') === 'sold' ? max(0.0, (float)($s['amount'] ?? 0)) : 0.0;
    accounts_sync_entries('scrap', $s['id'], $s['date'] ?? today(), 'Scrap Sold - ' . $s['id'] . (!empty($s['soldTo']) ? ' to ' . $s['soldTo'] : ''), [
        ['accountName' => 'Bank', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $amt],
        ['accountName' => 'Scrap Sales', 'accountType' => 'income', 'drCr' => 'credit', 'amount' => $amt],
    ]);
}

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];

/** Scoped scrap entry lookup. */
function scrap_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('scrapEntries', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $s = scrap_api_find($id);
        if (!$s) json_error('Scrap entry not found.', 404);
        $s = production_hydrate_record_identity($s, true, 'scrapEntries');
        json_response(['scrapEntry' => $s]);
    }
    $list = array_map(function($s) {
        return production_hydrate_record_identity($s, true, 'scrapEntries');
    }, production_sorted_by_date(db_scoped('scrapEntries')));
    json_response(['scrapEntries' => $list]);
}

$in = json_body();
if (!$in) $in = $_POST;
$isUpdate = ($method === 'PUT') || ($method === 'POST' && (get('action') === 'update' || ($in['action'] ?? '') === 'update'));

if ($isUpdate) {
    csrf_verify_api();
    $id = trim((string)(get('id') ?: ($in['id'] ?? '')));
    $s = scrap_api_find($id);
    if (!$s) json_error('Scrap entry not found', 404);

    if (isset($in['date'])) {
        if (!production_valid_date($in['date'])) json_error('Please enter a valid scrap date', 400);
        $s['date'] = $in['date'];
    }
    if (isset($in['stage'])) $s['stage'] = trim((string)$in['stage']);
    if (isset($in['type'])) {
        if (!in_array($in['type'], production_scrap_type_options(), true)) json_error('Please choose a valid scrap type', 400);
        $s['type'] = $in['type'];
    }
    if (isset($in['disposedStatus'])) {
        if (!in_array($in['disposedStatus'], ['in-store', 'sold', 'sent-recycle'], true)) json_error('Please choose a valid scrap status', 400);
        $s['disposedStatus'] = $in['disposedStatus'];
    }
    if (isset($in['qtyPcs'])) {
        $s['qtyPcs'] = max(0, (float)$in['qtyPcs']);
        if (!empty($s['reworkId'])) {
            $rw = db_find('reworkEntries', $s['reworkId']);
            if ($rw) {
                $rw['scrappedQty'] = $s['qtyPcs'];
                db_save('reworkEntries', $rw);
            }
        }
    }
    if (isset($in['weightKg'])) $s['weightKg'] = max(0, (float)$in['weightKg']);
    if (isset($in['soldTo'])) $s['soldTo'] = trim((string)$in['soldTo']);
    if (isset($in['amount'])) $s['amount'] = max(0, (float)$in['amount']);
    if (isset($in['remarks'])) $s['remarks'] = trim((string)$in['remarks']);

    $s = production_hydrate_record_identity($s);
    db_save('scrapEntries', $s);
    scrap_api_sync_ledger($s);

    json_response(['scrapEntry' => $s]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $refId = trim((string)($in['jobCardId'] ?? $in['id'] ?? ''));
    $co = current_company();

    $jc = null;
    $pb = null;
    if (strpos($refId, 'PB-') === 0 || strpos($refId, 'pb-') === 0) {
        $pb = db_find('plasticBatches', $refId);
        if (!$pb || ($pb['companyId'] ?? '') !== $co['id']) json_error('Plastic batch not found', 404);
    } else {
        $jc = db_find('jobCards', $refId);
        if (!$jc || ($jc['companyId'] ?? '') !== $co['id']) json_error('Job card not found', 404);
    }

    $pStage = trim((string)($in['stage'] ?? ($pb ? 'Finishing' : 'Final Inspection')));
    $sType = trim((string)($in['type'] ?? $in['scrapType'] ?? 'Machining Burr'));
    $sStatus = trim((string)($in['disposedStatus'] ?? $in['scrapStatus'] ?? 'in-store'));
    $sDate = trim((string)($in['date'] ?? $in['scrapDate'] ?? today()));
    $sQty = (float)($in['qtyPcs'] ?? $in['scrapQty'] ?? 0);
    $sWeight = (float)($in['weightKg'] ?? $in['scrapWeight'] ?? 0);

    if (!production_valid_date($sDate)) json_error('Please enter a valid scrap date', 400);
    if (!in_array($sType, production_scrap_type_options(), true)) json_error('Please choose a valid scrap type', 400);
    if (!in_array($sStatus, ['in-store', 'sold', 'sent-recycle'], true)) json_error('Please choose a valid scrap status', 400);
    if ($sQty <= 0 && $sWeight <= 0) json_error('Enter a scrap quantity or weight greater than zero', 400);

    $id = uid('SC');
    $ident = production_record_identity($refId);
    $scrapRow = array_merge($ident, [
        'id' => $id,
        'companyId' => $co['id'],
        'jobCardId' => $refId,
        'stage' => $pStage,
        'date' => $sDate,
        'qtyPcs' => $sQty,
        'weightKg' => $sWeight,
        'type' => $sType,
        'disposedStatus' => $sStatus,
        'remarks' => trim((string)($in['remarks'] ?? '')),
    ]);
    if (!empty($in['soldTo'])) $scrapRow['soldTo'] = trim((string)$in['soldTo']);
    if (!empty($in['amount'])) $scrapRow['amount'] = (float)$in['amount'];

    db_save('scrapEntries', $scrapRow);
    scrap_api_sync_ledger($scrapRow);
    json_response(['scrapEntry' => $scrapRow], 201);
}


if ($method === 'DELETE') {
    csrf_verify_api();
    $id = trim((string)(get('id') ?: json_body()['id'] ?? ''));
    $s = scrap_api_find($id);
    if (!$s) json_error('Scrap entry not found', 404);

    // If linked to rework entry, clear rework's scrappedQty
    if (!empty($s['reworkId'])) {
        $rw = db_find('reworkEntries', $s['reworkId']);
        if ($rw) {
            $rw['scrappedQty'] = 0;
            db_save('reworkEntries', $rw);
        }
    }

    accounts_remove_entries('scrap', $id);
    db_delete('scrapEntries', $id);
    json_response(['success' => true]);
}

json_error('Method not allowed', 405);

