<?php
/**
 * Vendors JSON API.
 * GET    ?id=<id>  -> single vendor
 * GET    (no id)   -> list (scoped to active company)
 * DELETE ?id=<id>  -> delete (blocked if it has purchase orders, returns or outsource POs linked),
 *                     mirrors pages/vendors.php exactly
 *
 * No POST/PUT here yet: pages/vendorform.php still handles create/update directly (Phase 2).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function vendors_api_own(string $id): ?array {
    $v = $id !== '' ? db_find('vendors', $id) : null;
    if (!$v || ($v['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $v;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $v = vendors_api_own($id);
        if (!$v) json_error('Vendor not found.', 404);
        json_response(['vendor' => $v]);
    }
    $list = db_scoped('vendors');
    foreach ($list as &$v) $v['poCount'] = purchasing_po_count($v['id']);
    unset($v);
    json_response(['vendors' => $list]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $v = vendors_api_own($id);
    if (!$v) json_error('Vendor not found.', 404);
    if (purchasing_po_count($v['id']) > 0 || db_where('outsourcePOs', 'vendorId', $v['id']) || db_where('returns', 'vendorId', $v['id'])) {
        json_error('Could not delete vendor: it has purchase orders, returns or outsource POs linked to it', 409);
    }
    db_delete('vendors', $v['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
