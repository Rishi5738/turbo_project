<?php
/**
 * Delivery Challans JSON API.
 * GET    ?id=<id>  -> single delivery challan
 * GET    (no id)   -> list (scoped to active company - mirrors pages/dc.php)
 * POST             -> create, mirrors pages/dcform.php exactly
 * PUT    ?id=<id>  -> update, mirrors pages/dcform.php exactly
 * DELETE ?id=<id>  -> delete, mirrors pages/dc.php's delete_confirmed exactly
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function dc_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function dc_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** The invoice's HSN for display on a DC: the single HSN when all lines share one, else "Multiple". */
function dc_api_invoice_hsn(array $inv): string {
    $distinct = array_values(array_unique(array_filter(array_column(sales_line_items($inv), 'hsn'))));
    if (count($distinct) > 1) return 'Multiple';
    return $distinct[0] ?? '';
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $d = sales_find_scoped('deliveryChallans', $id);
        if (!$d) json_error('Delivery Challan not found.', 404);
        json_response(['dc' => $d]);
    }
    json_response(['dcs' => db_scoped('deliveryChallans')]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = dc_api_input();

    $invId = trim((string)($in['invoiceId'] ?? ''));
    $inv = $invId !== '' ? sales_find_scoped('invoices', $invId) : null;
    $vehicle = trim((string)($in['vehicleNo'] ?? ''));
    $driver = trim((string)($in['driverName'] ?? ''));
    $lenErr = sales_check_lengths(['Vehicle no' => [$vehicle, 30], 'Driver name' => [$driver, 100]]);
    if (!$inv || $lenErr) {
        json_error($lenErr ?: 'Please select an invoice', 400);
    }

    $soId = $inv['soId'] ?? '';
    foreach (db_scoped('deliveryChallans') as $existingDc) {
        if (($existingDc['invoiceId'] ?? '') === $inv['id']) {
            json_error('A Delivery Challan has already been generated for this invoice', 400);
        }
        if ($soId !== '') {
            $eInv = db_find('invoices', $existingDc['invoiceId'] ?? '');
            if ($eInv && ($eInv['soId'] ?? '') === $soId) {
                json_error('A Delivery Challan has already been generated for Sale Order ' . $soId, 400);
            }
        }
    }

    $id = 'DC-' . $co['code'] . '-' . counter_next('dc');
    $rec = ['id' => $id, 'companyId' => $co['id'], 'invoiceId' => $invId, 'date' => today(), 'item' => $inv['item'] ?? '', 'qty' => $inv['qty'] ?? 0,
        'itemAmount' => $inv['itemAmount'] ?? 0, 'hsn' => dc_api_invoice_hsn($inv), 'vehicleNo' => $vehicle, 'driverName' => $driver];
    db_save('deliveryChallans', $rec);
    json_response(['dc' => $rec], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = dc_api_input();
    $id = dc_api_id($in);
    $d = sales_find_scoped('deliveryChallans', $id);
    if (!$d) json_error('Delivery Challan not found.', 404);

    $invId = trim((string)($in['invoiceId'] ?? ''));
    $inv = $invId !== '' ? sales_find_scoped('invoices', $invId) : null;
    $vehicle = trim((string)($in['vehicleNo'] ?? ''));
    $driver = trim((string)($in['driverName'] ?? ''));
    $lenErr = sales_check_lengths(['Vehicle no' => [$vehicle, 30], 'Driver name' => [$driver, 100]]);
    if (!$inv || $lenErr) {
        json_error($lenErr ?: 'Please select an invoice', 400);
    }

    $d['invoiceId'] = $invId;
    $d['item'] = $inv['item'] ?? '';
    $d['qty'] = $inv['qty'] ?? 0;
    $d['itemAmount'] = $inv['itemAmount'] ?? 0;
    $d['hsn'] = dc_api_invoice_hsn($inv);
    $d['vehicleNo'] = $vehicle;
    $d['driverName'] = $driver;
    db_save('deliveryChallans', $d);
    json_response(['dc' => $d]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = dc_api_id($in);
    $d = sales_find_scoped('deliveryChallans', $id);
    if (!$d) json_error('Delivery Challan not found.', 404);
    db_delete('deliveryChallans', $d['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
