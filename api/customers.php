<?php
/**
 * Customers JSON API.
 * GET    ?id=<id>        -> single customer
 * GET    (no id)         -> list (scoped to active company)
 * POST                   -> create (JSON or form body)
 * PUT    ?id=<id>        -> update
 * DELETE ?id=<id>        -> delete (blocked if dependencies exist)
 *
 * Validation mirrors pages/customerform.php exactly; delete mirrors pages/customers.php exactly.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

/** Merge JSON body + query string + form-encoded body into one input map. */
function customers_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function customers_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $c = sales_find_scoped('customers', $id);
        if (!$c) json_error('Customer not found.', 404);
        json_response(['customer' => $c]);
    }
    json_response(['customers' => db_scoped('customers')]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = customers_api_input();
    $get = fn($k, $d = '') => trim((string)($in[$k] ?? $d));
    $getNumRaw = fn($k) => isset($in[$k]) ? trim((string)$in[$k]) : '';

    $name = $get('custName');
    $openingBalance = is_numeric($getNumRaw('custOpeningBalance')) ? (float)$getNumRaw('custOpeningBalance') : 0.0;
    $closingBalance = is_numeric($getNumRaw('custClosingBalance')) ? (float)$getNumRaw('custClosingBalance') : 0.0;
    $bill = str_replace("\r\n", "\n", (string)($in['custBillAddr'] ?? ''));
    $ship = str_replace("\r\n", "\n", (string)($in['custShipAddr'] ?? ''));
    $sameShip = !empty($in['custSameShip']);
    $city = $get('custCity');
    $state = $get('custState');
    $pincode = $get('custPincode');
    $shipCity = $sameShip ? $city : $get('custShipCity');
    $shipState = $sameShip ? $state : $get('custShipState');
    $shipPincode = $sameShip ? $pincode : $get('custShipPincode');
    $data = [
        'name' => $name,
        'type' => $get('custType') ?: 'Company',
        'contactPerson' => $get('custContact'),
        'email' => $get('custEmail'),
        'phone' => preg_replace('/\D/', '', (string)$get('custPhone')),
        'altPhone' => preg_replace('/\D/', '', (string)$get('custAltPhone')),
        'gstin' => strtoupper((string)$get('custGstin')),
        'pan' => strtoupper((string)$get('custPan')),
        'address' => $bill,
        'city' => $city,
        'state' => $state,
        'pincode' => preg_replace('/\D/', '', (string)$pincode),
        'shippingAddress' => $sameShip ? $bill : $ship,
        'shippingCity' => $shipCity,
        'shippingState' => $shipState,
        'shippingPincode' => preg_replace('/\D/', '', (string)$shipPincode),
        'sameShip' => $sameShip ? 1 : 0,
        'creditLimit' => is_numeric($getNumRaw('custCreditLimit')) ? (float)$getNumRaw('custCreditLimit') : 0.0,
        'creditPeriod' => is_numeric($getNumRaw('custCreditPeriod')) ? (float)$getNumRaw('custCreditPeriod') : 0.0,
        'paymentTerms' => $get('custPaymentTerms'),
        'openingBalance' => $openingBalance,
        'closingBalance' => $closingBalance,
        'notes' => str_replace("\r\n", "\n", (string)($in['custNotes'] ?? '')),
    ];

    $error = null;
    if ($name === '') $error = 'Customer name is required';
    elseif (trim($data['contactPerson']) === '') $error = 'Contact person is required';
    elseif ($e = validate_email($data['email'], true, 'Email')) $error = $e;
    elseif ($e = validate_phone($data['phone'], true, 'Phone number')) $error = $e;
    elseif ($data['altPhone'] !== '' && ($e = validate_phone($data['altPhone'], false, 'Alternate phone number'))) $error = $e;
    elseif ($e = validate_gstin($data['gstin'], true, 'GSTIN')) $error = $e;
    elseif ($data['pan'] !== '' && ($e = validate_pan($data['pan'], false, 'PAN'))) $error = $e;
    elseif (trim($bill) === '') $error = 'Billing address is required';
    elseif (trim($data['city']) === '') $error = 'City is required';
    elseif (trim($data['state']) === '') $error = 'State is required';
    elseif ($e = validate_pincode($data['pincode'], true, 'Pincode')) $error = $e;
    elseif (trim($data['shippingAddress']) === '') $error = 'Shipping address is required';
    elseif (trim($data['shippingCity']) === '') $error = 'Shipping city is required';
    elseif (trim($data['shippingState']) === '') $error = 'Shipping state is required';
    elseif ($e = validate_pincode($data['shippingPincode'], true, 'Shipping pincode')) $error = $e;
    elseif ($e = sales_check_lengths([
        'Customer name' => [$name, 150], 'Contact person' => [$data['contactPerson'], 100], 'Email' => [$data['email'], 100],
        'Phone' => [$data['phone'], 30], 'Alternate phone' => [$data['altPhone'], 30], 'GSTIN' => [$data['gstin'], 20], 'PAN' => [$data['pan'], 20],
        'City' => [$data['city'], 60], 'State' => [$data['state'], 60], 'Pincode' => [$data['pincode'], 10],
        'Billing address' => [$bill, 1000], 'Shipping address' => [$data['shippingAddress'], 1000],
        'Shipping city' => [$data['shippingCity'], 60], 'Shipping state' => [$data['shippingState'], 60], 'Shipping pincode' => [$data['shippingPincode'], 10],
        'Notes' => [$data['notes'], 2000],
    ])) $error = $e;
    elseif ($e = sales_check_num($getNumRaw('custCreditLimit'), 'Credit limit', 0, 9999999999)) $error = $e;
    elseif ($e = sales_check_num($getNumRaw('custCreditPeriod'), 'Credit period', 0, 3650)) $error = $e;
    elseif ($e = sales_check_num($getNumRaw('custOpeningBalance'), 'Opening balance', -9999999999, 9999999999)) $error = $e;
    elseif ($e = sales_check_num($getNumRaw('custClosingBalance'), 'Closing balance', -9999999999, 9999999999)) $error = $e;
    elseif ($closingBalance > $openingBalance) $error = 'Closing balance cannot be greater than opening balance';
    else {
        $lname = mb_strtolower($name);
        foreach (db_scoped('customers') as $other) {
            if (mb_strtolower(trim((string)($other['name'] ?? ''))) === $lname) {
                $error = 'A customer named "' . $other['name'] . '" already exists';
                break;
            }
        }
    }
    if ($error) json_error($error, 400);

    try {
        $rec = db_tx(function () use ($data, $co, $openingBalance, $closingBalance) {
            $id = sales_next_customer_id();
            if (db_find('customers', $id)) throw new RuntimeException('Customer id clash, please retry');
            return db_save('customers', array_merge($data, ['id' => $id, 'companyId' => $co['id'], 'outstanding' => $openingBalance - $closingBalance, 'createdDate' => today()]));
        });
        json_response(['customer' => $rec], 201);
    } catch (Throwable $ex) {
        json_error('Could not save customer. Please check the values and try again.', 500);
    }
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = customers_api_input();
    $id = customers_api_id($in);
    $cu = sales_find_scoped('customers', $id);
    if (!$cu) json_error('Customer not found.', 404);

    $get = fn($k, $d = '') => trim((string)($in[$k] ?? $d));
    $getNumRaw = fn($k) => isset($in[$k]) ? trim((string)$in[$k]) : '';

    $name = $get('custName');
    $openingBalance = is_numeric($getNumRaw('custOpeningBalance')) ? (float)$getNumRaw('custOpeningBalance') : 0.0;
    $closingBalance = is_numeric($getNumRaw('custClosingBalance')) ? (float)$getNumRaw('custClosingBalance') : 0.0;
    $bill = str_replace("\r\n", "\n", (string)($in['custBillAddr'] ?? ''));
    $ship = str_replace("\r\n", "\n", (string)($in['custShipAddr'] ?? ''));
    $sameShip = !empty($in['custSameShip']);
    $city = $get('custCity');
    $state = $get('custState');
    $pincode = $get('custPincode');
    $shipCity = $sameShip ? $city : $get('custShipCity');
    $shipState = $sameShip ? $state : $get('custShipState');
    $shipPincode = $sameShip ? $pincode : $get('custShipPincode');
    $data = [
        'name' => $name,
        'type' => $get('custType') ?: 'Company',
        'contactPerson' => $get('custContact'),
        'email' => $get('custEmail'),
        'phone' => preg_replace('/\D/', '', (string)$get('custPhone')),
        'altPhone' => preg_replace('/\D/', '', (string)$get('custAltPhone')),
        'gstin' => strtoupper((string)$get('custGstin')),
        'pan' => strtoupper((string)$get('custPan')),
        'address' => $bill,
        'city' => $city,
        'state' => $state,
        'pincode' => preg_replace('/\D/', '', (string)$pincode),
        'shippingAddress' => $sameShip ? $bill : $ship,
        'shippingCity' => $shipCity,
        'shippingState' => $shipState,
        'shippingPincode' => preg_replace('/\D/', '', (string)$shipPincode),
        'sameShip' => $sameShip ? 1 : 0,
        'creditLimit' => is_numeric($getNumRaw('custCreditLimit')) ? (float)$getNumRaw('custCreditLimit') : 0.0,
        'creditPeriod' => is_numeric($getNumRaw('custCreditPeriod')) ? (float)$getNumRaw('custCreditPeriod') : 0.0,
        'paymentTerms' => $get('custPaymentTerms'),
        'openingBalance' => $openingBalance,
        'closingBalance' => $closingBalance,
        'notes' => str_replace("\r\n", "\n", (string)($in['custNotes'] ?? '')),
    ];

    $error = null;
    if ($name === '') $error = 'Customer name is required';
    elseif (trim($data['contactPerson']) === '') $error = 'Contact person is required';
    elseif ($e = validate_email($data['email'], true, 'Email')) $error = $e;
    elseif ($e = validate_phone($data['phone'], true, 'Phone number')) $error = $e;
    elseif ($data['altPhone'] !== '' && ($e = validate_phone($data['altPhone'], false, 'Alternate phone number'))) $error = $e;
    elseif ($e = validate_gstin($data['gstin'], true, 'GSTIN')) $error = $e;
    elseif ($data['pan'] !== '' && ($e = validate_pan($data['pan'], false, 'PAN'))) $error = $e;
    elseif (trim($bill) === '') $error = 'Billing address is required';
    elseif (trim($data['city']) === '') $error = 'City is required';
    elseif (trim($data['state']) === '') $error = 'State is required';
    elseif ($e = validate_pincode($data['pincode'], true, 'Pincode')) $error = $e;
    elseif (trim($data['shippingAddress']) === '') $error = 'Shipping address is required';
    elseif (trim($data['shippingCity']) === '') $error = 'Shipping city is required';
    elseif (trim($data['shippingState']) === '') $error = 'Shipping state is required';
    elseif ($e = validate_pincode($data['shippingPincode'], true, 'Shipping pincode')) $error = $e;
    elseif ($e = sales_check_lengths([
        'Customer name' => [$name, 150], 'Contact person' => [$data['contactPerson'], 100], 'Email' => [$data['email'], 100],
        'Phone' => [$data['phone'], 30], 'Alternate phone' => [$data['altPhone'], 30], 'GSTIN' => [$data['gstin'], 20], 'PAN' => [$data['pan'], 20],
        'City' => [$data['city'], 60], 'State' => [$data['state'], 60], 'Pincode' => [$data['pincode'], 10],
        'Billing address' => [$bill, 1000], 'Shipping address' => [$data['shippingAddress'], 1000],
        'Shipping city' => [$data['shippingCity'], 60], 'Shipping state' => [$data['shippingState'], 60], 'Shipping pincode' => [$data['shippingPincode'], 10],
        'Notes' => [$data['notes'], 2000],
    ])) $error = $e;
    elseif ($e = sales_check_num($getNumRaw('custCreditLimit'), 'Credit limit', 0, 9999999999)) $error = $e;
    elseif ($e = sales_check_num($getNumRaw('custCreditPeriod'), 'Credit period', 0, 3650)) $error = $e;
    elseif ($e = sales_check_num($getNumRaw('custOpeningBalance'), 'Opening balance', -9999999999, 9999999999)) $error = $e;
    elseif ($e = sales_check_num($getNumRaw('custClosingBalance'), 'Closing balance', -9999999999, 9999999999)) $error = $e;
    elseif ($closingBalance > $openingBalance) $error = 'Closing balance cannot be greater than opening balance';
    else {
        $lname = mb_strtolower($name);
        foreach (db_scoped('customers') as $other) {
            if (($other['id'] ?? '') !== $cu['id'] && mb_strtolower(trim((string)($other['name'] ?? ''))) === $lname) {
                $error = 'A customer named "' . $other['name'] . '" already exists';
                break;
            }
        }
    }
    if ($error) json_error($error, 400);

    try {
        $openingDelta = $openingBalance - sales_num($cu['openingBalance'] ?? 0);
        $closingDelta = $closingBalance - sales_num($cu['closingBalance'] ?? 0);
        $delta = $openingDelta - $closingDelta;
        $rec = array_merge($cu, $data, ['outstanding' => sales_num($cu['outstanding'] ?? 0) + $delta]);
        db_save('customers', $rec);
        json_response(['customer' => $rec]);
    } catch (Throwable $ex) {
        json_error('Could not save customer. Please check the values and try again.', 500);
    }
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = customers_api_id($in);
    $c = sales_find_scoped('customers', $id);
    if (!$c) json_error('Customer not found.', 404);
    if ($deps = sales_customer_deps($c['id'])) {
        json_error('Cannot delete "' . ($c['name'] ?? $c['id']) . '": it still has ' . implode(', ', $deps) . '. Delete or reassign those first.', 409);
    }
    db_delete('customers', $c['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
