<?php
/**
 * Payment Receipts JSON API.
 * GET    ?id=<id>  -> single payment receipt
 * GET    (no id)   -> list (scoped to active company - mirrors pages/payments.php)
 * POST             -> create, mirrors pages/paymentform.php's non-edit branch exactly
 *                      (bumps invoice paidAmount/status, reduces customer outstanding)
 * PUT    ?id=<id>  -> edit, mirrors pages/paymentform.php's edit branch exactly
 *                      (reverses old payment, applies new one, possibly on a different invoice)
 * DELETE ?id=<id>  -> delete, mirrors pages/payments.php's delete_confirmed exactly
 *                      (reverses invoice paidAmount/status, adds amount back to customer outstanding)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/accounts.php';
require_once __DIR__ . '/../includes/modules/stock.php'; // STOCK_ALLOWED_EXT for the Payment Proof upload

/** 'Cash' mode debits the Cash account; everything else (NEFT/UPI/Cheque) debits Bank. */
function payments_api_cash_or_bank(string $mode): string {
    return strcasecmp($mode, 'Cash') === 0 ? 'Cash' : 'Bank';
}

/**
 * Validate new Payment Proof uploads (the browser reads each with FileReader into a
 * {name,type,size,dataUrl} object, mirroring api/assets.php's assets_api_read_attachments()).
 * Returns [records, errors].
 */
function payments_api_read_proofs(array $items): array {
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

function payments_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function payments_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('paymentReceipts', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

function payments_api_with_customer(array $pm): array {
    $cust = billing_customer($pm['customerId'] ?? null);
    $pm['customerName'] = $cust ? $cust['name'] : null;
    return $pm;
}

/** Mirrors pages/paymentform.php's $pending build: invoices selectable for this payment. */
function payments_api_pending(?array $edit, float $oldAmt): array {
    $pending = [];
    foreach (db_scoped('invoices') as $i) {
        if ($edit && $i['id'] === ($edit['invoiceId'] ?? '')) {
            $i['paidAmount'] = max(0, billing_money(($i['paidAmount'] ?? 0) - $oldAmt));
            $pending[] = $i;
            continue;
        }
        $bal = billing_money(billing_payable($i) - ($i['paidAmount'] ?? 0));
        if (($i['status'] ?? '') !== 'paid' && $bal > 0.005) {
            $pending[] = $i;
        }
    }
    return $pending;
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $pm = payments_api_find($id);
        if (!$pm) json_error('Payment not found.', 404);
        json_response(['payment' => payments_api_with_customer($pm)]);
    }
    json_response(['payments' => array_map('payments_api_with_customer', db_scoped('paymentReceipts'))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = payments_api_input();

    $invoiceId = trim((string)($in['invoiceId'] ?? ''));
    $customerId = trim((string)($in['customerId'] ?? ''));
    $targetId = trim((string)($in['targetId'] ?? ''));
    $amountRaw = trim((string)($in['amount'] ?? ''));
    $tdsPercentRaw = trim((string)($in['tdsPercent'] ?? ''));
    $mode = trim((string)($in['mode'] ?? ''));
    $refNo = trim((string)($in['refNo'] ?? ''));

    $directField = null; // null = invoice/none, 'closingBalance' or 'openingBalance' for a direct customer due
    if (str_starts_with($invoiceId, 'closing:')) {
        $customerId = substr($invoiceId, 8);
        $invoiceId = '';
        $directField = 'closingBalance';
    } elseif (str_starts_with($targetId, 'closing:')) {
        $customerId = substr($targetId, 8);
        $invoiceId = '';
        $directField = 'closingBalance';
    } elseif (str_starts_with($invoiceId, 'opening:')) {
        $customerId = substr($invoiceId, 8);
        $invoiceId = '';
        $directField = 'openingBalance';
    } elseif (str_starts_with($targetId, 'opening:')) {
        $customerId = substr($targetId, 8);
        $invoiceId = '';
        $directField = 'openingBalance';
    }

    $inv = null;
    $cust = null;
    $balance = 0.0;
    $amt = billing_money(is_numeric($amountRaw) ? (float)$amountRaw : 0);
    $tdsPercent = is_numeric($tdsPercentRaw) ? (float)$tdsPercentRaw : 0.0;
    $error = null;

    if (!is_finite($tdsPercent) || $tdsPercent < 0 || $tdsPercent > 100) $error = 'TDS Percentage must be between 0 and 100';

    if ($invoiceId !== '') {
        $inv = db_find('invoices', $invoiceId);
        if (!$inv || ($inv['companyId'] ?? null) !== ($co['id'] ?? '')) {
            $error = 'Please select a valid invoice';
        } else {
            $customerId = $inv['customerId'] ?? $customerId;
            $cust = billing_customer($customerId);
            $invBal = billing_money(billing_payable($inv) - ($inv['paidAmount'] ?? 0));
            $custOut = $cust ? (float)($cust['outstanding'] ?? 0) : $invBal;
            $balance = max($invBal, $custOut);
            if (!$error) {
                if (!is_numeric($amountRaw) || $amt <= 0) $error = 'Amount must be greater than zero';
                elseif ($amt > $balance + 0.005) $error = 'Amount ' . inr($amt) . ' exceeds the outstanding balance of ' . inr($balance);
            }
        }
    } else {
        $cust = billing_customer($customerId);
        if (!$cust || ($cust['companyId'] ?? null) !== ($co['id'] ?? '')) {
            $error = 'Please select a valid customer or invoice';
        } else {
            $custOut = (float)($cust['outstanding'] ?? 0);
            $custDirect = (float)($cust[$directField ?? 'closingBalance'] ?? 0);
            $balance = max($custOut, $custDirect);
            if (!$error) {
                if (!is_numeric($amountRaw) || $amt <= 0) $error = 'Amount must be greater than zero';
                elseif ($balance > 0.005 && $amt > $balance + 0.005) $error = 'Amount ' . inr($amt) . ' exceeds the outstanding balance of ' . inr($balance);
            }
        }
    }

    if (!$error) {
        if (!in_array($mode, ['NEFT', 'UPI', 'Cash', 'Cheque'], true)) $error = 'Please select a valid payment mode';
        elseif (mb_strlen($refNo) > 100) $error = 'Reference No. must be 100 characters or fewer';
    }

    [$proofFiles, $proofErrors] = payments_api_read_proofs((array)($in['newProofFiles'] ?? []));
    if (!$error && $proofErrors) $error = $proofErrors[0];

    if ($error !== null) json_error($error, 400);

    $tdsAmt = billing_tds_amount($amt, $tdsPercent);
    $receivedAmt = billing_money($amt - $tdsAmt);

    $id = db_tx(function () use ($co, $inv, $cust, $customerId, $amt, $tdsPercent, $tdsAmt, $receivedAmt, $mode, $refNo, $directField, $proofFiles) {
        $id = 'PR-' . $co['code'] . '-' . str_pad((string)counter_next('pr'), 3, '0', STR_PAD_LEFT);
        $finalCustId = $inv ? ($inv['customerId'] ?? $customerId) : ($cust['id'] ?? $customerId);

        db_save('paymentReceipts', [
            'id' => $id,
            'companyId' => $co['id'],
            'customerId' => $finalCustId,
            'invoiceId' => $inv ? $inv['id'] : null,
            'date' => today(),
            'amount' => $amt,
            'tdsPercent' => $tdsPercent,
            'tdsAmount' => $tdsAmt,
            'receivedAmount' => $receivedAmt,
            'mode' => $mode,
            'refNo' => $refNo,
            'proofFiles' => $proofFiles
        ]);

        $c = billing_customer($finalCustId);

        if ($inv) {
            $invBal = billing_money(billing_payable($inv) - ($inv['paidAmount'] ?? 0));
            $applyToInv = min($amt, $invBal);
            $remainder = max(0, billing_money($amt - $applyToInv));

            $inv['paidAmount'] = billing_money(($inv['paidAmount'] ?? 0) + $applyToInv);
            $inv['status'] = billing_status_for(billing_payable($inv), $inv['paidAmount']);
            db_save('invoices', $inv);

            if ($c) {
                $c['outstanding'] = max(0, billing_money(($c['outstanding'] ?? 0) - $amt));
                $df = $directField ?? 'closingBalance';
                if ($remainder > 0 && !empty($c[$df])) {
                    $c[$df] = max(0, billing_money(($c[$df] ?? 0) - $remainder));
                }
                db_save('customers', $c);
            }
            $narr = 'Payment Receipt ' . $id . ' against ' . $inv['id'];
        } else {
            if ($c) {
                $c['outstanding'] = max(0, billing_money(($c['outstanding'] ?? 0) - $amt));
                $df = $directField ?? 'closingBalance';
                if (!empty($c[$df])) {
                    $c[$df] = max(0, billing_money(($c[$df] ?? 0) - $amt));
                }
                db_save('customers', $c);
            }
            $narr = 'Payment Receipt ' . $id . ' against Customer Outstanding';
        }

        accounts_sync_entries('payment', $id, today(), $narr, [
            ['accountName' => payments_api_cash_or_bank($mode), 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $receivedAmt],
            ['accountName' => 'TDS Receivable', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $tdsAmt],
            ['accountName' => 'Accounts Receivable', 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => $amt],
        ]);
        return $id;
    });
    json_response(['payment' => payments_api_with_customer(payments_api_find($id))], 201);
}

if ($method === 'PUT') {
    csrf_verify_api();
    $in = payments_api_input();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $edit = payments_api_find($id);
    if (!$edit) json_error('Payment not found.', 404);

    $oldAmt = billing_money($edit['amount'] ?? 0);
    $invoiceId = trim((string)($in['invoiceId'] ?? ''));
    $customerId = trim((string)($in['customerId'] ?? ''));
    $targetId = trim((string)($in['targetId'] ?? ''));
    $amountRaw = trim((string)($in['amount'] ?? ''));
    $tdsPercentRaw = trim((string)($in['tdsPercent'] ?? ''));
    $mode = trim((string)($in['mode'] ?? ''));
    $refNo = trim((string)($in['refNo'] ?? ''));

    $directField = null; // null = invoice/none, 'closingBalance' or 'openingBalance' for a direct customer due
    if (str_starts_with($invoiceId, 'closing:')) {
        $customerId = substr($invoiceId, 8);
        $invoiceId = '';
        $directField = 'closingBalance';
    } elseif (str_starts_with($targetId, 'closing:')) {
        $customerId = substr($targetId, 8);
        $invoiceId = '';
        $directField = 'closingBalance';
    } elseif (str_starts_with($invoiceId, 'opening:')) {
        $customerId = substr($invoiceId, 8);
        $invoiceId = '';
        $directField = 'openingBalance';
    } elseif (str_starts_with($targetId, 'opening:')) {
        $customerId = substr($targetId, 8);
        $invoiceId = '';
        $directField = 'openingBalance';
    }

    $inv = null;
    $cust = null;
    $balance = 0.0;
    $amt = billing_money(is_numeric($amountRaw) ? (float)$amountRaw : 0);
    $tdsPercent = is_numeric($tdsPercentRaw) ? (float)$tdsPercentRaw : 0.0;
    $error = null;

    if (!is_finite($tdsPercent) || $tdsPercent < 0 || $tdsPercent > 100) $error = 'TDS Percentage must be between 0 and 100';

    if ($invoiceId !== '') {
        $inv = db_find('invoices', $invoiceId);
        if (!$inv || ($inv['companyId'] ?? null) !== ($co['id'] ?? '')) {
            $error = 'Please select a valid invoice';
        } else {
            $customerId = $inv['customerId'] ?? $customerId;
            $cust = billing_customer($customerId);
            $currentPaid = $inv['id'] === ($edit['invoiceId'] ?? '') ? max(0, billing_money(($inv['paidAmount'] ?? 0) - $oldAmt)) : ($inv['paidAmount'] ?? 0);
            $invBal = billing_money(billing_payable($inv) - $currentPaid);
            $currentCustOut = ($cust && $cust['id'] === ($edit['customerId'] ?? '')) ? billing_money(($cust['outstanding'] ?? 0) + $oldAmt) : ($cust ? (float)($cust['outstanding'] ?? 0) : $invBal);
            $balance = max($invBal, $currentCustOut);
            if (!$error) {
                if (!is_numeric($amountRaw) || $amt <= 0) $error = 'Amount must be greater than zero';
                elseif ($amt > $balance + 0.005) $error = 'Amount ' . inr($amt) . ' exceeds the outstanding balance of ' . inr($balance);
            }
        }
    } else {
        $cust = billing_customer($customerId);
        if (!$cust || ($cust['companyId'] ?? null) !== ($co['id'] ?? '')) {
            $error = 'Please select a valid customer or invoice';
        } else {
            $custOut = ($cust['id'] === ($edit['customerId'] ?? '')) ? billing_money(($cust['outstanding'] ?? 0) + $oldAmt) : (float)($cust['outstanding'] ?? 0);
            $custDirect = (float)($cust[$directField ?? 'closingBalance'] ?? 0);
            $balance = max($custOut, $custDirect);
            if (!$error) {
                if (!is_numeric($amountRaw) || $amt <= 0) $error = 'Amount must be greater than zero';
                elseif ($balance > 0.005 && $amt > $balance + 0.005) $error = 'Amount ' . inr($amt) . ' exceeds the outstanding balance of ' . inr($balance);
            }
        }
    }

    if (!$error) {
        if (!in_array($mode, ['NEFT', 'UPI', 'Cash', 'Cheque'], true)) $error = 'Please select a valid payment mode';
        elseif (mb_strlen($refNo) > 100) $error = 'Reference No. must be 100 characters or fewer';
    }

    $existingProofs = billing_proof_files($edit);
    [$newProofFiles, $proofErrors] = payments_api_read_proofs((array)($in['newProofFiles'] ?? []));
    if (!$error && $proofErrors) $error = $proofErrors[0];

    if ($error !== null) json_error($error, 400);

    $keepProofs = array_map('intval', (array)($in['keepProofFiles'] ?? []));
    $keptProofs = [];
    foreach ($existingProofs as $i => $pf) if (in_array($i, $keepProofs, true)) $keptProofs[] = $pf;
    $edit['proofFiles'] = array_merge($keptProofs, $newProofFiles);
    $edit['proofFile'] = null; // superseded by proofFiles (array); cleared so stale legacy data doesn't linger

    $tdsAmt = billing_tds_amount($amt, $tdsPercent);
    $receivedAmt = billing_money($amt - $tdsAmt);

    db_tx(function () use ($edit, $oldAmt, $inv, $cust, $customerId, $amt, $tdsPercent, $tdsAmt, $receivedAmt, $mode, $refNo, $directField) {
        // Reverse old payment
        if (!empty($edit['invoiceId'])) {
            $oldInv = db_find('invoices', $edit['invoiceId']);
            if ($oldInv) {
                $oldInv['paidAmount'] = max(0, billing_money(($oldInv['paidAmount'] ?? 0) - $oldAmt));
                $oldInv['status'] = billing_status_for(billing_payable($oldInv), $oldInv['paidAmount']);
                db_save('invoices', $oldInv);
            }
        }
        $oldCust = billing_customer($edit['customerId'] ?? null);
        if ($oldCust) {
            $oldCust['outstanding'] = billing_money(($oldCust['outstanding'] ?? 0) + $oldAmt);
            db_save('customers', $oldCust);
        }

        // Apply new payment
        $finalCustId = $inv ? ($inv['customerId'] ?? $customerId) : ($cust['id'] ?? $customerId);
        $newCust = billing_customer($finalCustId);

        if ($inv) {
            $invRow = db_find('invoices', $inv['id']);
            $invBal = billing_money(billing_payable($invRow) - ($invRow['paidAmount'] ?? 0));
            $applyToInv = min($amt, $invBal);
            $remainder = max(0, billing_money($amt - $applyToInv));

            $invRow['paidAmount'] = billing_money(($invRow['paidAmount'] ?? 0) + $applyToInv);
            $invRow['status'] = billing_status_for(billing_payable($invRow), $invRow['paidAmount']);
            db_save('invoices', $invRow);

            if ($newCust) {
                $newCust['outstanding'] = max(0, billing_money(($newCust['outstanding'] ?? 0) - $amt));
                $df = $directField ?? 'closingBalance';
                if ($remainder > 0 && !empty($newCust[$df])) {
                    $newCust[$df] = max(0, billing_money(($newCust[$df] ?? 0) - $remainder));
                }
                db_save('customers', $newCust);
            }
            $narr = 'Payment Receipt ' . $edit['id'] . ' against ' . $inv['id'];
            $edit['invoiceId'] = $inv['id'];
        } else {
            if ($newCust) {
                $newCust['outstanding'] = max(0, billing_money(($newCust['outstanding'] ?? 0) - $amt));
                $df = $directField ?? 'closingBalance';
                if (!empty($newCust[$df])) {
                    $newCust[$df] = max(0, billing_money(($newCust[$df] ?? 0) - $amt));
                }
                db_save('customers', $newCust);
            }
            $narr = 'Payment Receipt ' . $edit['id'] . ' against Customer Outstanding';
            $edit['invoiceId'] = null;
        }

        $edit['customerId'] = $finalCustId;
        $edit['amount'] = $amt;
        $edit['tdsPercent'] = $tdsPercent;
        $edit['tdsAmount'] = $tdsAmt;
        $edit['receivedAmount'] = $receivedAmt;
        $edit['mode'] = $mode;
        $edit['refNo'] = $refNo;
        db_save('paymentReceipts', $edit);

        accounts_sync_entries('payment', $edit['id'], $edit['date'] ?? today(), $narr, [
            ['accountName' => payments_api_cash_or_bank($mode), 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $receivedAmt],
            ['accountName' => 'TDS Receivable', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $tdsAmt],
            ['accountName' => 'Accounts Receivable', 'accountType' => 'asset', 'drCr' => 'credit', 'amount' => $amt],
        ]);
    });
    json_response(['payment' => payments_api_with_customer(payments_api_find($id))]);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = (string)($_GET['id'] ?? $in['id'] ?? '');
    $pay = payments_api_find($id);
    if (!$pay) json_error('Payment not found.', 404);
    db_tx(function () use ($pay) {
        $amt = billing_money($pay['amount'] ?? 0);
        if (!empty($pay['invoiceId'])) {
            $inv = db_find('invoices', $pay['invoiceId']);
            if ($inv) {
                $inv['paidAmount'] = max(0, billing_money(($inv['paidAmount'] ?? 0) - $amt));
                $inv['status'] = billing_status_for(billing_payable($inv), $inv['paidAmount']);
                db_save('invoices', $inv);
            }
        }
        $cust = billing_customer($pay['customerId'] ?? null);
        if ($cust) {
            $cust['outstanding'] = billing_money(($cust['outstanding'] ?? 0) + $amt);
            db_save('customers', $cust);
        }
        accounts_remove_entries('payment', $pay['id']);
        db_delete('paymentReceipts', $pay['id']);
    });
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
