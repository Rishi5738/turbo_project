<?php
/**
 * Vendor Payments JSON API (accounts payable - money paid OUT to a vendor against their opening
 * balance). Mirrors api/payments.php's shape but for the payable side: no invoice concept, just a
 * vendor's `outstanding` balance.
 * GET    ?id=<id>  -> single vendor payment
 * GET    (no id)   -> list (scoped to active company - mirrors pages/vendorpayments.php)
 * POST             -> create (reduces the vendor's outstanding)
 * PUT    ?id=<id>  -> edit (reverses the old amount, applies the new one)
 * DELETE ?id=<id>  -> delete (reverses - adds the amount back to the vendor's outstanding)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/purchasing.php';
require_once __DIR__ . '/../includes/modules/accounts.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // STOCK_ALLOWED_EXT for the Payment Proof upload

/** 'Cash' mode debits the Cash account; everything else (NEFT/UPI/Cheque) debits Bank. */
function vendorpayments_api_cash_or_bank(string $mode): string {
    return strcasecmp($mode, 'Cash') === 0 ? 'Cash' : 'Bank';
}

/**
 * Validate new Payment Proof uploads (the browser reads each with FileReader into a
 * {name,type,size,dataUrl} object, mirroring api/payments.php's payments_api_read_proofs()).
 * Returns [records, errors].
 */
function vendorpayments_api_read_proofs(array $items): array {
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
        $out[] = ['name' => $name, 'type' => $mime, 'size' => $size, 'dataUrl' => $dataUrl, 'uploadDate' => today()];
    }
    return [$out, $errors];
}

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function vendorpayments_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function vendorpayments_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('vendorPayments', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

function vendorpayments_api_with_vendor(array $pm): array {
    $v = purchasing_company_vendor($pm['vendorId'] ?? '');
    $pm['vendorName'] = $v ? $v['name'] : null;
    return $pm;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $pm = vendorpayments_api_find($id);
        if (!$pm) json_error('Vendor payment not found.', 404);
        json_response(['vendorPayment' => vendorpayments_api_with_vendor($pm)]);
    }
    json_response(['vendorPayments' => array_map('vendorpayments_api_with_vendor', db_scoped('vendorPayments'))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = vendorpayments_api_input();

    $vendorId = trim((string)($in['vendorId'] ?? ''));
    $amountRaw = trim((string)($in['amount'] ?? ''));
    $mode = trim((string)($in['mode'] ?? ''));
    $refNo = trim((string)($in['refNo'] ?? ''));
    $amt = billing_money(is_numeric($amountRaw) ? (float)$amountRaw : 0);

    $vendor = purchasing_company_vendor($vendorId);
    $error = null;
    if (!$vendor) $error = 'Please select a valid vendor';
    else {
        $due = (float)($vendor['outstanding'] ?? 0);
        if (!is_numeric($amountRaw) || $amt <= 0) $error = 'Amount must be greater than zero';
        elseif ($due > 0.005 && $amt > $due + 0.005) $error = 'Amount ' . inr($amt) . ' exceeds the outstanding balance of ' . inr($due);
    }
    if (!$error) {
        if (!in_array($mode, ['NEFT', 'UPI', 'Cash', 'Cheque'], true)) $error = 'Please select a valid payment mode';
        elseif (mb_strlen($refNo) > 100) $error = 'Reference No. must be 100 characters or fewer';
    }
    [$proofFiles, $proofErrors] = vendorpayments_api_read_proofs((array)($in['newProofFiles'] ?? []));
    if (!$error && $proofErrors) $error = $proofErrors[0];
    if ($error !== null) json_error($error, 400);

    $id = db_tx(function () use ($co, $vendor, $amt, $mode, $refNo, $proofFiles) {
        $id = 'VP-' . $co['code'] . '-' . str_pad((string)counter_next('vp'), 3, '0', STR_PAD_LEFT);
        db_save('vendorPayments', [
            'id' => $id, 'companyId' => $co['id'], 'vendorId' => $vendor['id'],
            'date' => today(), 'amount' => $amt, 'mode' => $mode, 'refNo' => $refNo, 'proofFiles' => $proofFiles,
        ]);
        $v = purchasing_company_vendor($vendor['id']);
        if ($v) {
            $v['outstanding'] = max(0, billing_money(($v['outstanding'] ?? 0) - $amt));
            db_save('vendors', $v);
        }
        accounts_sync_entries('vendorpayment', $id, today(), 'Vendor Payment ' . $id . ' to ' . $vendor['name'], [
            ['accountName' => 'Accounts Payable', 'accountType' => 'liability', 'drCr' => 'debit', 'amount' => $amt],
            ['accountName' => vendorpayments_api_cash_or_bank($mode), 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => $amt],
        ]);
        return $id;
    });
    json_response(['vendorPayment' => vendorpayments_api_with_vendor(vendorpayments_api_find($id))], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = vendorpayments_api_input();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $edit = vendorpayments_api_find($id);
    if (!$edit) json_error('Vendor payment not found.', 404);

    $oldAmt = billing_money($edit['amount'] ?? 0);
    $vendorId = trim((string)($in['vendorId'] ?? ''));
    $amountRaw = trim((string)($in['amount'] ?? ''));
    $mode = trim((string)($in['mode'] ?? ''));
    $refNo = trim((string)($in['refNo'] ?? ''));
    $amt = billing_money(is_numeric($amountRaw) ? (float)$amountRaw : 0);

    $vendor = purchasing_company_vendor($vendorId);
    $error = null;
    if (!$vendor) $error = 'Please select a valid vendor';
    else {
        // The old amount is reversed first, so if this edit keeps the same vendor its due is back to
        // what it was before this payment - only a vendor switch starts from that vendor's own due as-is.
        $due = ($vendor['id'] === ($edit['vendorId'] ?? '')) ? billing_money(($vendor['outstanding'] ?? 0) + $oldAmt) : (float)($vendor['outstanding'] ?? 0);
        if (!is_numeric($amountRaw) || $amt <= 0) $error = 'Amount must be greater than zero';
        elseif ($due > 0.005 && $amt > $due + 0.005) $error = 'Amount ' . inr($amt) . ' exceeds the outstanding balance of ' . inr($due);
    }
    if (!$error) {
        if (!in_array($mode, ['NEFT', 'UPI', 'Cash', 'Cheque'], true)) $error = 'Please select a valid payment mode';
        elseif (mb_strlen($refNo) > 100) $error = 'Reference No. must be 100 characters or fewer';
    }
    if ($error !== null) json_error($error, 400);

    db_tx(function () use ($edit, $oldAmt, $vendor, $amt, $mode, $refNo) {
        $oldVendor = purchasing_company_vendor($edit['vendorId'] ?? '');
        if ($oldVendor) {
            $oldVendor['outstanding'] = billing_money(($oldVendor['outstanding'] ?? 0) + $oldAmt);
            db_save('vendors', $oldVendor);
        }
        $newVendor = purchasing_company_vendor($vendor['id']);
        if ($newVendor) {
            $newVendor['outstanding'] = max(0, billing_money(($newVendor['outstanding'] ?? 0) - $amt));
            db_save('vendors', $newVendor);
        }
        $edit['vendorId'] = $vendor['id'];
        $edit['amount'] = $amt;
        $edit['mode'] = $mode;
        $edit['refNo'] = $refNo;
        db_save('vendorPayments', $edit);
        accounts_sync_entries('vendorpayment', $edit['id'], $edit['date'] ?? today(), 'Vendor Payment ' . $edit['id'] . ' to ' . $vendor['name'], [
            ['accountName' => 'Accounts Payable', 'accountType' => 'liability', 'drCr' => 'debit', 'amount' => $amt],
            ['accountName' => vendorpayments_api_cash_or_bank($mode), 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => $amt],
        ]);
    });
    json_response(['vendorPayment' => vendorpayments_api_with_vendor(vendorpayments_api_find($id))]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $pay = vendorpayments_api_find($id);
    if (!$pay) json_error('Vendor payment not found.', 404);
    db_tx(function () use ($pay) {
        $amt = billing_money($pay['amount'] ?? 0);
        $vendor = purchasing_company_vendor($pay['vendorId'] ?? '');
        if ($vendor) {
            $vendor['outstanding'] = billing_money(($vendor['outstanding'] ?? 0) + $amt);
            db_save('vendors', $vendor);
        }
        accounts_remove_entries('vendorpayment', $pay['id']);
        db_delete('vendorPayments', $pay['id']);
    });
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
