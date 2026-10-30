<?php
/**
 * Rework History JSON API - read only.
 * GET    ?id=<id>  -> single rework entry
 * GET    (no id)   -> list (scoped to active company, sorted newest date first - mirrors pages/rework.php)
 *
 * No POST/PUT/DELETE: pages/rework.php has no create form, entries come from production workflows,
 * and its only per-row action links to pages/completereworkform.php (a separate multi-step workflow
 * page, out of scope).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/production.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];

/** Scoped rework entry lookup. */
function rework_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('reworkEntries', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $r = rework_api_find($id);
        if (!$r) json_error('Rework entry not found.', 404);
        $r = production_hydrate_record_identity($r, true, 'reworkEntries');
        json_response(['reworkEntry' => $r]);
    }
    $list = array_map(function($r) {
        return production_hydrate_record_identity($r, true, 'reworkEntries');
    }, production_sorted_by_date(db_scoped('reworkEntries')));
    json_response(['reworkEntries' => $list]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = json_body();
    if (!$in) $in = $_POST;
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

    $pStage = trim((string)($in['stage'] ?? ($pb ? 'Finishing' : 'Machining')));
    $rwQty = (float)($in['qty'] ?? $in['rwQty'] ?? 0);
    $rwDate = trim((string)($in['date'] ?? $in['rwDate'] ?? today()));
    $rwReason = trim((string)($in['reason'] ?? $in['rwReason'] ?? ''));
    $rwAction = trim((string)($in['action'] ?? $in['rwAction'] ?? ''));
    $rwBy = trim((string)($in['reworkedBy'] ?? $in['rwBy'] ?? ''));
    $rwStatus = ($in['status'] ?? $in['rwStatus'] ?? '') === 'completed' ? 'completed' : 'in-progress';
    $recQty = (float)($in['recoveredQty'] ?? 0);
    $scrQty = (float)($in['scrappedQty'] ?? 0);

    if (!production_valid_date($rwDate)) json_error('Please enter a valid rework date', 400);
    if ($rwQty <= 0) json_error('Enter a rework quantity greater than zero', 400);

    $id = uid('RW');
    $ident = production_record_identity($refId);
    $reworkRow = array_merge($ident, [
        'id' => $id,
        'companyId' => $co['id'],
        'jobCardId' => $refId,
        'stage' => $pStage,
        'date' => $rwDate,
        'qty' => $rwQty,
        'reason' => $rwReason,
        'action' => $rwAction,
        'reworkedBy' => $rwBy,
        'status' => $rwStatus,
        'addedToProduction' => $rwStatus === 'completed' && !empty($in['addedToProduction']),
        'recoveredQty' => $recQty,
        'scrappedQty' => $scrQty,
        'completionDate' => $rwStatus === 'completed' ? ($in['completionDate'] ?? today()) : '',
        'completionNotes' => trim((string)($in['completionNotes'] ?? '')),
    ]);
    db_save('reworkEntries', $reworkRow);

    if ($rwStatus === 'completed' && $scrQty > 0) {
        production_sync_rework_scrap($reworkRow);
    }

    json_response(['reworkEntry' => $reworkRow], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = json_body();
    if (!$in) $in = $_POST;
    $id = trim((string)(get('id') ?: ($in['id'] ?? '')));
    $r = rework_api_find($id);
    if (!$r) json_error('Rework entry not found', 404);

    if (isset($in['date'])) {
        if (!production_valid_date($in['date'])) json_error('Please enter a valid rework date', 400);
        $r['date'] = $in['date'];
    }
    if (isset($in['stage'])) $r['stage'] = trim((string)$in['stage']);
    if (isset($in['qty'])) {
        $q = (float)$in['qty'];
        if ($q <= 0) json_error('Enter a rework quantity greater than zero', 400);
        $r['qty'] = $q;
    }
    if (isset($in['reason'])) $r['reason'] = trim((string)$in['reason']);
    if (isset($in['action'])) $r['action'] = trim((string)$in['action']);
    if (isset($in['reworkedBy'])) $r['reworkedBy'] = trim((string)$in['reworkedBy']);
    if (isset($in['status'])) $r['status'] = $in['status'] === 'completed' ? 'completed' : 'in-progress';
    if (isset($in['recoveredQty'])) $r['recoveredQty'] = max(0, (float)$in['recoveredQty']);
    if (isset($in['scrappedQty'])) $r['scrappedQty'] = max(0, (float)$in['scrappedQty']);
    if (isset($in['addedToProduction'])) $r['addedToProduction'] = (bool)$in['addedToProduction'];
    if (isset($in['completionDate'])) $r['completionDate'] = $in['completionDate'];
    if (isset($in['completionNotes'])) $r['completionNotes'] = trim((string)$in['completionNotes']);

    $r = production_hydrate_record_identity($r);
    db_save('reworkEntries', $r);
    production_sync_rework_scrap($r);

    json_response(['reworkEntry' => $r]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $id = trim((string)(get('id') ?: json_body()['id'] ?? ''));
    $r = rework_api_find($id);
    if (!$r) json_error('Rework entry not found', 404);

    production_delete_rework($id);
    json_response(['success' => true]);
}

json_error('Method not allowed', 405);

