<?php
/**
 * Outsource Recycle PO JSON API.
 * GET    ?id=<id>  -> single outsource PO
 * GET    (no id)   -> list (scoped to active company)
 * POST             -> create, mirrors pages/outsourcepoform.php exactly
 *
 * No PUT/DELETE: pages/outsourcepoform.php only supports create, and pages/outsourcepo.php's only
 * per-row action is "Mark Received" (a distinct workflow action that also updates recycled raw
 * material stock, like purchase orders' receive action) - out of scope for this list+form conversion.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function outsourcepo_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

/** Scoped outsource PO lookup (mirrors purchasing_require() but returns null instead of redirecting). */
function outsourcepo_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('outsourcePOs', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $o = outsourcepo_api_find($id);
        if (!$o) json_error('Outsource PO not found.', 404);
        json_response(['outsourcePO' => $o]);
    }
    json_response(['outsourcePOs' => db_scoped('outsourcePOs')]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = outsourcepo_api_input();
    $g = fn($k, $d = '') => trim((string)($in[$k] ?? $d));

    $scoped = db_scoped('vendors');
    $vendorId = $g('opoVendor');
    $err = null;
    if ($vendorId === '' || !purchasing_company_vendor($vendorId)) $err = $scoped ? 'Please select a recycle vendor' : 'Please add a vendor first';
    else $err = purchasing_first_error([
        purchasing_num_error($g('opoQty'), 'Quantity sent', 0, 9999999999, true, true),
        purchasing_num_error($g('opoRate'), 'Rate', 0, 9999999999, true),
    ]);
    if ($err !== null) json_error($err, 400);

    try {
        $qtyRaw = $g('opoQty'); $rateRaw = $g('opoRate');
        $data = [
            'vendorId' => $vendorId, 'item' => 'Waste Plastic Regrind Processing',
            'qtySentKg' => is_numeric($qtyRaw) ? (float)$qtyRaw : 0.0, 'qtyReceivedKg' => 0,
            'sentDate' => today(), 'receivedDate' => null,
            'rate' => is_numeric($rateRaw) ? (float)$rateRaw : 0.0, 'status' => 'sent',
            'companyId' => $co['id'],
        ];
        $data['id'] = db_tx(function () use ($co) {
            do { $newId = 'OPO-' . $co['code'] . '-' . purchasing_pad(counter_next('opo')); } while (db_find('outsourcePOs', $newId));
            return $newId;
        });
        db_save('outsourcePOs', $data);
        json_response(['outsourcePO' => $data], 201);
    } catch (Throwable $ex) {
        json_error('Could not save the outsource PO. Please check the values and try again.', 500);
    }
}

json_error('Method not allowed', 405);
