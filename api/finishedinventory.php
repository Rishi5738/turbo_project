<?php
/**
 * Finished Inventory JSON API.
 * GET    ?id=<id>  -> single finished item
 * GET    (no id)   -> list (scoped to active company - mirrors pages/inventory.php's finished tab)
 * POST             -> create, mirrors pages/finishedform.php exactly
 * PUT    ?id=<id>  -> update, mirrors pages/finishedform.php exactly
 * DELETE ?id=<id>  -> delete, mirrors pages/inventory.php's finished-tab delete exactly (no dependency check there either)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function finishedinventory_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function finishedinventory_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Mirrors pages/finishedform.php exactly. Returns [data, errors]. */
function finishedinventory_api_validate(array $in): array {
    $_POST = $in;
    $errors = [];
    $name = stock_text('name', 'Product name', 150, $errors, true);
    $unit = stock_text('unit', 'Unit', 20, $errors);
    $max = 9999999999.0;
    $data = [
        'name' => $name,
        'unit' => $unit ?: 'Pcs',
        'currentStock' => stock_num('currentStock', 'Current stock', $max, $errors),
        'lowStockLevel' => stock_num('lowStockLevel', 'Low stock level', $max, $errors, null),
        'highStockLevel' => stock_num('highStockLevel', 'High stock level', $max, $errors, null),
    ];
    return [$data, $errors];
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $f = stock_own('finishedInventory', $id);
        if (!$f) json_error('Finished item not found.', 404);
        json_response(['finishedItem' => $f]);
    }
    json_response(['finishedInventory' => db_scoped('finishedInventory')]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = finishedinventory_api_input();
    [$data, $errors] = finishedinventory_api_validate($in);
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    $rec = array_merge(['id' => uid('FI'), 'companyId' => $co['id']], $data);
    $err = stock_try_save('finishedInventory', $rec);
    if ($err) json_error($err, 500);
    json_response(['finishedItem' => $rec], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = finishedinventory_api_input();
    $id = finishedinventory_api_id($in);
    $f = stock_own('finishedInventory', $id);
    if (!$f) json_error('Finished item not found.', 404);

    [$data, $errors] = finishedinventory_api_validate($in);
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    $rec = array_merge($f, $data);
    $err = stock_try_save('finishedInventory', $rec);
    if ($err) json_error($err, 500);
    json_response(['finishedItem' => $rec]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = finishedinventory_api_id($in);
    $f = stock_own('finishedInventory', $id);
    if (!$f) json_error('Finished item not found.', 404);
    db_delete('finishedInventory', $f['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
