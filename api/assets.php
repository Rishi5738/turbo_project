<?php
/**
 * Assets JSON API.
 * GET    ?id=<id>  -> single asset
 * GET    (no id)   -> list (scoped to active company - mirrors pages/assets.php)
 * POST             -> create, mirrors pages/assetform.php exactly
 * PUT    ?id=<id>  -> update, mirrors pages/assetform.php exactly
 * DELETE ?id=<id>  -> delete, mirrors pages/assets.php's delete_confirmed exactly (via stock_own)
 *
 * Attachments: the browser reads files with FileReader into {name,type,size,dataUrl,uploadDate}
 * objects (see pages/assetform.php) and posts them as "newAttachments"; "keepAttachments" lists the
 * indexes (into the existing record's attachments array) to retain. This mirrors stock_read_uploads()'s
 * validation exactly, just operating on pre-encoded data instead of $_FILES.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function assets_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function assets_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Assigned employee's display name attached for the list/detail view (mirrors pages/assets.php's $empName()). */
function assets_api_with_employee(array $a): array {
    $id = $a['assignedTo'] ?? null;
    $e = $id ? db_find('employees', $id) : null;
    $a['assignedToName'] = $e ? ($e['name'] ?? null) : null;
    return $a;
}

/**
 * Validate new attachment payloads, mirroring stock_read_uploads()'s rules exactly
 * (150-char name cap, 2 MB size cap, allowed extensions). Returns [records, errors].
 */
function assets_api_read_attachments(array $items): array {
    $out = [];
    $errors = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $name = basename(str_replace('\\', '/', (string)($item['name'] ?? '')));
        if ($name === '') continue;
        if (mb_strlen($name) > 150) $name = mb_substr($name, 0, 100) . '.' . pathinfo($name, PATHINFO_EXTENSION);
        $dataUrl = (string)($item['dataUrl'] ?? '');
        if (!preg_match('/^data:([^;,]*)(;base64)?,/', $dataUrl, $m)) {
            $errors[] = 'File "' . $name . '" could not be read.';
            continue;
        }
        $size = (int)($item['size'] ?? 0);
        if ($size > 2 * 1024 * 1024) {
            $errors[] = 'File "' . $name . '" is larger than the 2 MB limit.';
            continue;
        }
        if ($size === 0) {
            $errors[] = 'File "' . $name . '" is empty.';
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, STOCK_ALLOWED_EXT, true)) {
            $errors[] = 'File "' . $name . '" has an unsupported type.';
            continue;
        }
        $mime = (string)($item['type'] ?? '') ?: ($m[1] ?: 'application/octet-stream');
        $rec = ['name' => $name, 'type' => $mime, 'size' => $size, 'dataUrl' => $dataUrl, 'uploadDate' => today()];
        if (($item['tag'] ?? '') === 'bill') $rec['tag'] = 'bill';
        $out[] = $rec;
    }
    return [$out, $errors];
}

/**
 * Validate + build the data array for create/update, mirroring pages/assetform.php exactly.
 * Temporarily populates $_POST from $in so the shared stock_text()/stock_num()/stock_date() helpers
 * (which read $_POST) produce identical validation messages. Returns [data, errors].
 */
function assets_api_validate(array $in, ?array $a): array {
    $_POST = $in;
    $co = current_company();
    $cats = db_all('assetCategories');
    $emps = array_values(array_filter(db_scoped('employees'), fn($e) => ($e['status'] ?? '') === 'active'));

    $errors = [];
    $name = stock_text('name', 'Asset name', 150, $errors, true);
    $catIds = array_column($cats, 'id');
    $categoryId = post('categoryId');
    if ($categoryId !== '' && !in_array($categoryId, $catIds, true)) $errors[] = 'Please choose a valid category';
    $shop = post('shop');
    if ($shop !== '' && !in_array($shop, stock_asset_shops(), true)) $errors[] = 'Please choose a valid shop';
    $location = stock_text('location', 'Location', 150, $errors);
    $status = post('status') ?: 'active';
    if (!in_array($status, ['active', 'maintenance', 'retired'], true)) $errors[] = 'Please choose a valid status';
    $assignedTo = post('assignedTo') ?: null;
    if ($assignedTo !== null && !in_array($assignedTo, array_column($emps, 'id'), true)) {
        if (!($a && $assignedTo === ($a['assignedTo'] ?? null))) $errors[] = 'Please choose a valid employee';
    }
    $value = stock_num('value', 'Asset value', 99999999999999.0, $errors);
    $purchaseDate = stock_date('purchaseDate', 'Purchase date', $errors);
    $warranty = stock_date('warrantyExpiry', 'Warranty expiry', $errors);
    $amc = stock_date('amcDueDate', 'AMC / service due date', $errors);
    [$newFiles, $uploadErrors] = assets_api_read_attachments((array)($in['newAttachments'] ?? []));
    $errors = array_merge($errors, $uploadErrors);

    $data = null;
    if (!$errors) {
        $kept = [];
        $keep = array_map('intval', (array)($in['keepAttachments'] ?? []));
        foreach (($a['attachments'] ?? []) as $i => $att) {
            if (in_array($i, $keep, true)) $kept[] = $att;
        }
        $data = [
            'categoryId' => $categoryId,
            'name' => $name,
            'shop' => $shop,
            'location' => $location,
            'value' => $value,
            'status' => $status,
            'assignedTo' => $assignedTo,
            'purchaseDate' => $purchaseDate,
            'warrantyExpiry' => $warranty,
            'amcDueDate' => $amc,
            'attachments' => array_merge($kept, $newFiles),
        ];
    }
    return [$data, $errors];
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $a = stock_own('assets', $id);
        if (!$a) json_error('Asset not found.', 404);
        json_response(['asset' => assets_api_with_employee($a)]);
    }
    json_response(['assets' => array_map('assets_api_with_employee', db_scoped('assets'))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = assets_api_input();
    [$data, $errors] = assets_api_validate($in, null);
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    $data['assignedDate'] = $data['assignedTo'] ? today() : null;
    $n = count(db_scoped('assets')) + 1;
    $existingCodes = array_column(db_all('assets'), 'code');
    do {
        $code = $co['code'] . '-AST-' . str_pad((string)$n, 3, '0', STR_PAD_LEFT);
        $n++;
    } while (in_array($code, $existingCodes, true));
    $rec = array_merge(['id' => uid('AS'), 'companyId' => $co['id'], 'code' => $code], $data);

    $err = stock_try_save('assets', $rec);
    if ($err) json_error($err, 500);
    json_response(['asset' => assets_api_with_employee($rec)], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = assets_api_input();
    $id = assets_api_id($in);
    $a = stock_own('assets', $id);
    if (!$a) json_error('Asset not found.', 404);

    [$data, $errors] = assets_api_validate($in, $a);
    if ($errors) json_error($errors[0], 400, ['errors' => $errors]);

    $assignedTo = $data['assignedTo'];
    if ($assignedTo && $assignedTo !== ($a['assignedTo'] ?? null)) $data['assignedDate'] = today();
    elseif (!$assignedTo) $data['assignedDate'] = null;
    else $data['assignedDate'] = $a['assignedDate'] ?? null;
    $rec = array_merge($a, $data);

    $err = stock_try_save('assets', $rec);
    if ($err) json_error($err, 500);
    json_response(['asset' => assets_api_with_employee($rec)]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = assets_api_id($in);
    $a = stock_own('assets', $id);
    if (!$a) json_error('Asset not found.', 404);
    db_delete('assets', $a['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
