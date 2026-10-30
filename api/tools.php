<?php
/**
 * Tools JSON API.
 * GET    ?id=<id>  -> single tool
 * GET    (no id)   -> list (scoped to active company - mirrors pages/inventory.php's tools tab)
 * POST             -> create, mirrors pages/toolform.php exactly
 * PUT    ?id=<id>  -> update, mirrors pages/toolform.php exactly
 * DELETE ?id=<id>  -> delete, mirrors pages/inventory.php's tools-tab delete exactly (no dependency check there either)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function tools_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function tools_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Mirrors pages/toolform.php exactly. Returns [data, errors]. */
function tools_api_validate(array $in): array {
    $_POST = $in;
    $errors = [];
    $name = stock_text('name', 'Tool name', 150, $errors, true);
    $unit = stock_text('unit', 'Unit', 20, $errors);
    $category = post('category');
    $customCat = trim((string)(post('customCategory') ?? ''));
    if (strcasecmp((string)$category, 'Other') === 0 || strcasecmp((string)$category, 'Others') === 0) {
        if ($customCat !== '') {
            $category = $customCat;
        }
    }
    if ($category !== '' && !in_array($category, STOCK_TOOL_CATEGORIES, true)) {
        if (mb_strlen($category) > 100) $errors[] = 'Category cannot exceed 100 characters';
    }
    $machineType = post('machineType');
    if ($machineType !== '' && !in_array($machineType, ['CNC', 'VMC', 'General'], true)) $errors[] = 'Please choose a valid machine type';
    $max = 99999999.0; // decimal(10,2)
    $data = [
        'name' => $name,
        'category' => $category,
        'machineType' => $machineType,
        'unit' => $unit ?: 'Pcs',
        'currentStock' => stock_num('currentStock', 'Current stock', $max, $errors),
        'lowStockLevel' => stock_num('lowStockLevel', 'Low stock level', $max, $errors),
        'highStockLevel' => stock_num('highStockLevel', 'High stock level', $max, $errors, null),
        'ratedLifeHours' => stock_num('ratedLifeHours', 'Rated life', $max, $errors, null),
        'usedLifeHours' => stock_num('usedLifeHours', 'Used life', $max, $errors),
    ];
    return [$data, $errors];
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $t = stock_own('tools', $id);
        if (!$t) json_error('Tool not found.', 404);
        json_response(['tool' => $t]);
    }
    json_response(['tools' => db_scoped('tools')]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = tools_api_input();
    [$data, $errors] = tools_api_validate($in);
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    $rec = array_merge(['id' => uid('TL'), 'companyId' => $co['id'], 'status' => 'active'], $data);
    $err = stock_try_save('tools', $rec);
    if ($err) json_error($err, 500);
    json_response(['tool' => $rec], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = tools_api_input();
    $id = tools_api_id($in);
    $t = stock_own('tools', $id);
    if (!$t) json_error('Tool not found.', 404);

    [$data, $errors] = tools_api_validate($in);
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    $rec = array_merge($t, $data);
    $err = stock_try_save('tools', $rec);
    if ($err) json_error($err, 500);
    json_response(['tool' => $rec]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = tools_api_id($in);
    $t = stock_own('tools', $id);
    if (!$t) json_error('Tool not found.', 404);
    db_delete('tools', $t['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
