<?php
/**
 * Raw Materials JSON API.
 * GET    ?id=<id>  -> single raw material
 * GET    (no id)   -> list (scoped to active company - mirrors pages/inventory.php's raw tab)
 * POST             -> create, mirrors pages/materialform.php (Material Master) exactly
 * PUT    ?id=<id>  -> update, mirrors pages/materialform.php (Material Master) exactly
 * DELETE ?id=<id>  -> delete, mirrors pages/inventory.php's raw-tab delete exactly (no dependency check there either)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function rawmaterials_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function rawmaterials_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/**
 * Validate + build the data array for create/update, mirroring pages/materialform.php exactly.
 * Temporarily populates $_POST from $in so the shared stock_text()/stock_num() helpers (which read
 * $_POST) produce identical validation messages. Returns [data, errors].
 */
function rawmaterials_api_validate(array $in): array {
    $_POST = $in;
    $errors = [];
    $name = stock_text('name', 'Material name', 150, $errors, true);
    $unit = stock_text('unit', 'Unit', 20, $errors);
    $max = 9999999999.0;
    $data = [
        'name' => $name,
        'unit' => $unit ?: 'Kg',
        'currentStock' => stock_num('currentStock', 'Current stock', $max, $errors),
        'reorderLevel' => stock_num('reorderLevel', 'Low stock level', $max, $errors),
        'highStockLevel' => stock_num('highStockLevel', 'High stock level', $max, $errors),
        'dailyAvg' => stock_num('dailyAvg', 'Daily avg consumption', 99999999.0, $errors),
    ];
    return [$data, $errors];
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $r = stock_own('rawMaterials', $id);
        if (!$r) json_error('Raw material not found.', 404);
        $r['incomingQty'] = purchasing_material_incoming_qty($co['id'], $r['id']);
        json_response(['rawMaterial' => $r]);
    }
    $list = db_scoped('rawMaterials');
    foreach ($list as &$r) {
        $r['incomingQty'] = purchasing_material_incoming_qty($co['id'], $r['id']);
    }
    unset($r);
    json_response(['rawMaterials' => $list]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = rawmaterials_api_input();
    [$data, $errors] = rawmaterials_api_validate($in);
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    // Check for duplicate material name in this company
    foreach (db_scoped('rawMaterials') as $existing) {
        if (strcasecmp(trim((string)($existing['name'] ?? '')), trim($data['name'])) === 0) {
            json_error('A raw material named "' . $data['name'] . '" already exists.', 422);
        }
    }

    $rec = array_merge(['id' => uid('RM'), 'companyId' => $co['id']], $data);
    $err = stock_try_save('rawMaterials', $rec);
    if ($err) json_error($err, 500);
    stock_register_unit_option($data['unit']);
    json_response(['rawMaterial' => $rec], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = rawmaterials_api_input();
    $id = rawmaterials_api_id($in);
    $r = stock_own('rawMaterials', $id);
    if (!$r) json_error('Raw material not found.', 404);

    [$data, $errors] = rawmaterials_api_validate($in);
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    // Check for duplicate material name in this company
    foreach (db_scoped('rawMaterials') as $existing) {
        if ($existing['id'] !== $id && strcasecmp(trim((string)($existing['name'] ?? '')), trim($data['name'])) === 0) {
            json_error('A raw material named "' . $data['name'] . '" already exists.', 422);
        }
    }

    $rec = array_merge($r, $data);
    $err = stock_try_save('rawMaterials', $rec);
    if ($err) json_error($err, 500);
    stock_register_unit_option($data['unit']);
    json_response(['rawMaterial' => $rec]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = rawmaterials_api_id($in);
    $r = stock_own('rawMaterials', $id);
    if (!$r) json_error('Raw material not found.', 404);
    db_delete('rawMaterials', $r['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
