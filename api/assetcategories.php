<?php
/**
 * Asset Categories JSON API.
 * GET    ?id=<id>  -> single category
 * GET    (no id)   -> list (mirrors pages/assets.php's category filter/stat strip)
 * POST             -> create, mirrors pages/assetcategoryform.php exactly (case-insensitive dup check)
 *
 * pages/assetcategoryform.php is create-only (no edit branch), so this endpoint offers no PUT.
 * A separate quick-add widget (api/pooptions.php key "assetcat") already offers rename/delete for
 * categories from the asset form's dropdown, with a "N asset(s) use this category" delete guard - that
 * endpoint is out of scope for this batch and is left untouched.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];

function assetcategories_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

if ($method === 'GET') {
    $id = get('id');
    $all = db_all('assetCategories');
    if ($id !== '') {
        $c = null;
        foreach ($all as $row) if ($row['id'] === $id) { $c = $row; break; }
        if (!$c) json_error('Asset category not found.', 404);
        json_response(['assetCategory' => $c]);
    }
    json_response(['assetCategories' => $all]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = assetcategories_api_input();
    $_POST = $in;
    $errors = [];
    $name = stock_text('name', 'Category name', 100, $errors, true);
    foreach (db_all('assetCategories') as $c) {
        if ($name !== '' && mb_strtolower(trim((string)($c['name'] ?? ''))) === mb_strtolower($name)) $errors[] = 'A category named "' . $name . '" already exists';
    }
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    $rec = ['id' => uid('AC'), 'name' => $name];
    $err = stock_try_save('assetCategories', $rec);
    if ($err) json_error($err, 500);
    json_response(['assetCategory' => $rec], 201);
}

json_error('Method not allowed', 405);
