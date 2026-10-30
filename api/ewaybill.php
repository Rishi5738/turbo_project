<?php
/**
 * E-Way Bill JSON API.
 * GET    ?id=<id>       -> single e-way bill
 * GET    (no id)        -> list (scoped to active company - mirrors pages/ewaybill.php, newest id first)
 * POST                  -> create a pending e-way bill for an invoice, mirrors pages/ewaybillform.php exactly.
 *                           Body may include "submit":"generate" to save-and-generate in one call (mirrors the
 *                           form's "Save & Generate" button), matching ewb_op_generate() exactly.
 * PUT    ?id=<id>       -> update a pending e-way bill, mirrors pages/ewaybillform.php exactly (same "submit":"generate" option).
 * POST   action=generate (id in body) -> generate the EWB number for an already-saved pending record,
 *                           mirrors pages/ewaybill.php's "Generate EWB" button (ewb_op_generate()) exactly.
 * DELETE ?id=<id>       -> delete (pending/cancelled only), mirrors pages/ewaybill.php's delete_confirmed exactly.
 *
 * Out of scope (left untouched, same rule as other detail/workflow pages): pages/ewaybilldetail.php's
 * "Update Vehicle" and "Cancel EWB" actions (ewb_op_vehicle / ewb_op_cancel) and pages/ewaybillsettings.php
 * (admin API credentials) - these are multi-action workflow/detail pages, not the plain list+form pair.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/ewaybill.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function ewb_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function ewb_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Scoped e-way bill lookup (mirrors ewb_require() but returns null instead of redirecting). */
function ewb_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('ewayBills', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

function ewb_api_with_meta(array $e): array {
    $e['effectiveStatus'] = ewb_status($e);
    $e['taxes'] = ewb_taxes($e);
    return $e;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $e = ewb_api_find($id);
        if (!$e) json_error('E-way bill not found.', 404);
        json_response(['ewayBill' => ewb_api_with_meta($e)]);
    }
    $all = db_scoped('ewayBills');
    usort($all, fn($a, $b) => strcmp((string)($b['date'] ?? $b['ewayBillDate'] ?? $b['ewbDate'] ?? $b['createdAt'] ?? ''), (string)($a['date'] ?? $a['ewayBillDate'] ?? $a['ewbDate'] ?? $a['createdAt'] ?? '')) ?: strnatcasecmp((string)($b['id'] ?? ''), (string)($a['id'] ?? '')));
    json_response(['ewayBills' => array_map('ewb_api_with_meta', $all)]);
}

if ($method === 'POST') {
    $in = ewb_api_input();

    // ---- Generate the e-way bill number for an existing pending record (mirrors pages/ewaybill.php) ----
    if (($in['action'] ?? '') === 'generate') {
        csrf_verify_api();
        $id = ewb_api_id($in);
        $e = ewb_api_find($id);
        if (!$e) json_error('E-way bill not found.', 404);
        [$ok, $msg] = ewb_op_generate($e);
        if (!$ok) json_error($msg, 400);
        json_response(['ewayBill' => ewb_api_with_meta($e), 'message' => $msg]);
    }

    // ---- Create (mirrors pages/ewaybillform.php's create branch) ----
    csrf_verify_api();
    $invId = trim((string)($in['invoiceId'] ?? ''));
    $inv = $invId !== '' ? db_find('invoices', $invId) : null;
    if ($inv && ($inv['companyId'] ?? null) !== $co['id']) $inv = null;
    if (!$inv) json_error('Invoice not found', 400);

    $soId = $inv['soId'] ?? '';
    foreach (db_scoped('ewayBills') as $x) {
        if (in_array(ewb_status($x), ['pending', 'generated'], true)) {
            if (($x['invoiceId'] ?? '') === $inv['id']) {
                json_error('Invoice ' . $inv['id'] . ' already has an e-way bill (' . $x['id'] . ')', 400);
            }
            if ($soId !== '') {
                $xInv = db_find('invoices', $x['invoiceId'] ?? '');
                if ($xInv && ($xInv['soId'] ?? '') === $soId) {
                    json_error('Sale Order ' . $soId . ' already has an e-way bill (' . $x['id'] . ')', 400);
                }
            }
        }
    }

    $_POST = $in;
    $d = ewb_from_post();
    $d['invoiceId'] = $inv['id'];
    $errs = ewb_validate($d);
    if ($errs) json_error($errs[0], 400, ['errors' => $errs]);

    $t = ewb_taxes($d);
    $d['cgst'] = $t['cgst']; $d['sgst'] = $t['sgst']; $d['igst'] = $t['igst']; $d['invoiceValue'] = $t['total'];
    $e = array_merge(['id' => ewb_next_id($co), 'companyId' => $co['id'], 'status' => 'pending', 'ewbNo' => '', 'createdAt' => date('Y-m-d H:i:s')], $d);
    $e['status'] = 'pending';
    $e['companyId'] = $co['id'];
    db_save('ewayBills', $e);

    $message = 'E-way bill ' . $e['id'] . ' saved';
    if (($in['submit'] ?? '') === 'generate') {
        [$ok, $msg] = ewb_op_generate($e);
        $message = $ok ? $msg : 'Saved as pending, but not generated: ' . $msg;
    }
    json_response(['ewayBill' => ewb_api_with_meta($e), 'message' => $message], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = ewb_api_input();
    $id = ewb_api_id($in);
    $e = ewb_api_find($id);
    if (!$e) json_error('E-way bill not found.', 404);
    if (ewb_status($e) !== 'pending') {
        json_error('Only a pending e-way bill can be edited. Use Update Vehicle or Cancel on the details page.', 400);
    }

    $invId = trim((string)($in['invoiceId'] ?? ($e['invoiceId'] ?? '')));
    $inv = $invId !== '' ? db_find('invoices', $invId) : null;
    if ($inv && ($inv['companyId'] ?? null) !== $co['id']) $inv = null;
    if (!$inv) json_error('Invoice not found', 400);

    $_POST = $in;
    $d = ewb_from_post();
    $d['invoiceId'] = $inv['id'];
    $errs = ewb_validate($d);
    if ($errs) json_error($errs[0], 400, ['errors' => $errs]);

    $t = ewb_taxes($d);
    $d['cgst'] = $t['cgst']; $d['sgst'] = $t['sgst']; $d['igst'] = $t['igst']; $d['invoiceValue'] = $t['total'];
    $e = array_merge($e, $d);
    $e['status'] = 'pending';
    $e['companyId'] = $co['id'];
    db_save('ewayBills', $e);

    $message = 'E-way bill ' . $e['id'] . ' saved';
    if (($in['submit'] ?? '') === 'generate') {
        [$ok, $msg] = ewb_op_generate($e);
        $message = $ok ? $msg : 'Saved as pending, but not generated: ' . $msg;
    }
    json_response(['ewayBill' => ewb_api_with_meta($e), 'message' => $message]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = ewb_api_id($in);
    $e = ewb_api_find($id);
    if (!$e) json_error('E-way bill not found.', 404);
    if (!in_array(ewb_status($e), ['pending', 'cancelled'], true)) {
        json_error('A generated e-way bill cannot be deleted. Cancel it first (within 24 hours of generation).', 400);
    }
    db_delete('ewayBills', $e['id']);
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
