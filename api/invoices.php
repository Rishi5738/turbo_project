<?php
/**
 * Invoices JSON API.
 * GET    ?id=<id>  -> single invoice
 * GET    (no id)   -> list (scoped to active company - mirrors pages/invoices.php)
 * POST             -> create, mirrors pages/invoiceform.php exactly (updates the customer's outstanding)
 * DELETE ?id=<id>  -> delete, mirrors pages/invoices.php's delete_confirmed exactly
 *                      (blocked if payment receipts exist; reduces the customer's outstanding)
 *
 * No PUT: invoiceform.php only supports creating a new invoice (there is no edit branch there).
 * Editing the bill number is done on the separate editbillnoform.php workflow page, which is out of
 * scope for this batch (it is a detail/workflow page, not the plain list+form pair).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/billing.php';
require_once __DIR__ . '/../includes/modules/accounts.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_once __DIR__ . '/../includes/modules/sales.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

$method = $_SERVER['REQUEST_METHOD'];
$co = current_company();

function invoices_api_input(): array {
    $in = json_body();
    if (!$in) $in = $_POST;
    return $in;
}

function invoices_api_id(array $in): string {
    return (string)($_GET['id'] ?? $in['id'] ?? '');
}

/** Scoped invoice lookup (mirrors billing_require() but returns null instead of redirecting). */
function invoices_api_find(string $id): ?array {
    $rec = $id !== '' ? db_find('invoices', $id) : null;
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $rec;
}

/** Customer display name attached for the list/detail view (mirrors pages/invoices.php's billing_customer()). */
function invoices_api_with_customer(array $inv): array {
    $cust = billing_customer($inv['customerId'] ?? null);
    $inv['customerName'] = $cust ? $cust['name'] : null;
    return $inv;
}

function invoices_api_receipts(string $invId): array {
    return db_where('paymentReceipts', 'invoiceId', $invId);
}

if ($method === 'GET') {
    $id = get('id');
    if ($id !== '') {
        $inv = invoices_api_find($id);
        if (!$inv) json_error('Invoice not found.', 404);
        json_response(['invoice' => invoices_api_with_customer($inv)]);
    }
    json_response(['invoices' => array_map('invoices_api_with_customer', db_scoped('invoices'))]);
}

if ($method === 'POST') {
    csrf_verify_api();
    $in = invoices_api_input();

    $sos = db_scoped('saleOrders');
    $soId = trim((string)($in['soId'] ?? ''));
    $so = null;
    foreach ($sos as $s) if ($s['id'] === $soId) $so = $s;

    $billNo = trim((string)($in['billNo'] ?? ''));
    $error = null;
    $remainingLines = []; // origIndex => line, only set once $so is known
    if (!$so) $error = 'Please select a sale order';
    elseif ($billNo === '') $error = 'Bill No. is required';
    elseif (mb_strlen($billNo) > 40) $error = 'Bill No. must be 40 characters or fewer';
    else {
        foreach (db_all('invoices') as $i) if (($i['billNo'] ?? null) === $billNo) $error = 'Bill No. "' . $billNo . '" is already in use';
        if (!$error) {
            foreach (sales_so_remaining_lines($so) as $l) $remainingLines[$l['origIndex']] = $l;
            if (!$remainingLines) $error = 'Every line item on Sale Order ' . $so['id'] . ' has already been invoiced.';
        }
    }

    $linesRaw = is_array($in['lineItems'] ?? null) ? $in['lineItems'] : [];
    $date = trim((string)($in['date'] ?? ''));

    // Each line now carries its own GST % (same model as Sale Orders), rather than one flat rate for
    // the whole invoice - cgstAmt/sgstAmt below are the sum of every line's own half-split. Each line
    // also carries origIndex, the position of this line within sales_billable_lines($so) - it's how a
    // Sale Order can be invoiced across more than one invoice over time: a line already billed by an
    // earlier invoice (tracked via sales_so_invoiced_line_indexes()) is rejected here.
    $lines = [];
    $usedIndexes = [];
    $cgstAmt = 0.0;
    $sgstAmt = 0.0;
    if (!$error) {
        foreach ($linesRaw as $i => $l) {
            if (!is_array($l)) continue;
            $n = count($lines) + 1;
            $item = trim((string)($l['item'] ?? ''));
            $hsn = trim((string)($l['hsn'] ?? ''));
            $drawingNo = trim((string)($l['drawingNo'] ?? ''));
            $clientPO = trim((string)($l['clientPO'] ?? ''));
            $unit = trim((string)($l['unit'] ?? ''));
            $qtyRaw = trim((string)($l['qty'] ?? ''));
            $rateRaw = trim((string)($l['rate'] ?? ''));
            $gstRaw = trim((string)($l['gstPct'] ?? ''));
            $origIndexRaw = $l['origIndex'] ?? null;
            if ($item === '' && $qtyRaw === '' && $rateRaw === '') continue;
            $qty = is_numeric($qtyRaw) ? (float)$qtyRaw : 0.0;
            $rate = is_numeric($rateRaw) ? (float)$rateRaw : 0.0;
            $lineGstPct = is_numeric($gstRaw) ? (float)$gstRaw : 0.0;
            if ($item === '') { $error = "Line $n: item is required"; break; }
            if (!is_numeric($qtyRaw) || $qty <= 0) { $error = "Line $n: quantity must be greater than zero"; break; }
            if (!is_numeric($rateRaw) || $rate < 0) { $error = "Line $n: rate cannot be negative"; break; }
            if ($qty > 10000000 || $rate > 10000000 || $qty * $rate > 99999999999) { $error = "Line $n: quantity / rate is too large"; break; }
            if ($lineGstPct < 0 || $lineGstPct > 100) { $error = "Line $n: GST % must be between 0 and 100"; break; }
            if (!is_numeric($origIndexRaw) || !isset($remainingLines[(int)$origIndexRaw])) { $error = "Line $n ($item) has already been invoiced or is not part of this Sale Order."; break; }
            $origIndex = (int)$origIndexRaw;
            if (isset($usedIndexes[$origIndex])) { $error = "Line $n ($item) was selected more than once."; break; }
            $usedIndexes[$origIndex] = true;
            $lineTotal = $qty * $rate;
            $halfGst = $lineGstPct / 2;
            $cgstAmt += $lineTotal * $halfGst / 100;
            $sgstAmt += $lineTotal * $halfGst / 100;
            $lines[] = [
                'item' => $item, 'hsn' => $hsn, 'drawingNo' => $drawingNo, 'clientPO' => $clientPO, 'qty' => $qty, 'unit' => $unit,
                'rate' => $rate, 'gstPct' => $lineGstPct, 'amount' => billing_money($lineTotal), 'origIndex' => $origIndex,
            ];
        }
        if (!$error && !$lines) $error = 'Please select at least one line item to invoice';
        if (!$error && $date !== '' && !billing_valid_date($date)) $error = 'Invalid bill date';
    }
    if ($error !== null) json_error($error, 400);

    $itemAmount = billing_money(array_sum(array_column($lines, 'amount')));
    $cgstAmt = billing_money($cgstAmt);
    $sgstAmt = billing_money($sgstAmt);
    $cgstPct = $itemAmount > 0 ? round($cgstAmt / $itemAmount * 100, 4) : 0.0;
    $sgstPct = $itemAmount > 0 ? round($sgstAmt / $itemAmount * 100, 4) : 0.0;
    $aggQty = array_sum(array_column($lines, 'qty'));
    $itemNames = implode(', ', array_column($lines, 'item'));
    $soLineIndexes = array_column($lines, 'origIndex');
    // The Sale Order's full material cost is a single lump sum (tied to the whole order's linked
    // Material Supply, not any one line), so it can't be meaningfully split per line. Instead it's
    // deducted in full on whichever invoice turns out to be the LAST one needed to bill every
    // remaining line - every earlier partial invoice for this SO carries materialAmount 0 - so the
    // total deducted across all of a Sale Order's invoices always equals the full cost exactly once,
    // never double-counted and never missed.
    $isFinalInvoice = count($remainingLines) === count($lines);
    $materialAmount = $isFinalInvoice
        ? max(0, billing_money(production_so_material_cost($so['id']) - sum_by(db_where('invoices', 'soId', $so['id']), 'materialAmount')))
        : 0.0;
    // Advance Received is carried over from the Sale Order purely as reference info (shown on the
    // invoice as "what's already been collected") - it deliberately never reduces payableAmount or any
    // ledger entry below, since advances aren't posted anywhere in this app's accounting (no "Advance
    // from Customer" liability exists to close out), and doing so here would leave the books unbalanced.
    $advanceAmount = (float)($so['advanceReceived'] ?? 0);
    $amount = $itemAmount;
    $gst = (int)round($cgstAmt + $sgstAmt);
    $total = billing_money($amount + $gst);
    // Material cost is already recovered by other means (the material itself), so it's never added as a
    // charge - GST is computed on the item amount alone, and material cost is purely deducted from the
    // invoice total to arrive at what the customer actually needs to pay.
    $payableAmount = max(0, billing_money($total - $materialAmount));
    $invId = db_tx(function () use (
        $co, $so, $billNo, $date, $lines, $soLineIndexes, $aggQty, $itemNames, $itemAmount, $materialAmount, $amount, $gst,
        $total, $payableAmount, $cgstAmt, $sgstAmt, $cgstPct, $sgstPct, $advanceAmount
    ) {
        $id = 'INV-' . $co['code'] . '-' . counter_next('inv');
        db_save('invoices', [
            'id' => $id, 'billNo' => $billNo, 'companyId' => $co['id'], 'soId' => $so['id'], 'customerId' => $so['customerId'] ?? '',
            'date' => $date ?: today(), 'lineItems' => $lines, 'soLineIndexes' => $soLineIndexes, 'item' => $itemNames, 'qty' => $aggQty,
            'rate' => count($lines) === 1 ? $lines[0]['rate'] : 0,
            'itemAmount' => $itemAmount, 'materialAmount' => $materialAmount, 'advanceAmount' => $advanceAmount,
            'cgstAmt' => $cgstAmt, 'sgstAmt' => $sgstAmt, 'cgstPct' => $cgstPct, 'sgstPct' => $sgstPct,
            'amount' => $amount, 'gst' => $gst, 'total' => $total, 'payableAmount' => $payableAmount, 'status' => 'unpaid', 'paidAmount' => 0,
        ]);
        $cust = billing_customer($so['customerId'] ?? null);
        if ($cust) {
            $cust['outstanding'] = billing_money(($cust['outstanding'] ?? 0) + $payableAmount);
            db_save('customers', $cust);
        }
        // Material cost is recovered another way, not as sales income, so it's netted out of Sales here
        // (not added anywhere) - AR only reflects payableAmount, and Sales + GST Payable still balance
        // against it exactly.
        $netSales = max(0, billing_money($itemAmount - $materialAmount));
        $lns = [['accountName' => 'Accounts Receivable', 'accountType' => 'asset', 'drCr' => 'debit', 'amount' => $payableAmount],
            ['accountName' => 'Sales', 'accountType' => 'income', 'drCr' => 'credit', 'amount' => $netSales],
            ['accountName' => 'GST Payable', 'accountType' => 'liability', 'drCr' => 'credit', 'amount' => $gst]];
        accounts_sync_entries('invoice', $id, $date ?: today(), 'Invoice ' . $id . ' - ' . $itemNames, $lns);
        return $id;
    });
    json_response(['invoice' => invoices_api_with_customer(invoices_api_find($invId))], 201);
}

if ($method === 'DELETE') {
    csrf_verify_api();
    $in = json_body();
    $id = invoices_api_id($in);
    $inv = invoices_api_find($id);
    if (!$inv) json_error('Invoice not found.', 404);
    if (invoices_api_receipts($inv['id'])) {
        json_error('Invoice ' . $inv['id'] . ' has payment receipts. Delete those payments first.', 400);
    }
    db_tx(function () use ($inv) {
        $cust = billing_customer($inv['customerId'] ?? null);
        if ($cust) {
            $bal = max(0, billing_money(billing_payable($inv) - ($inv['paidAmount'] ?? 0)));
            $cust['outstanding'] = max(0, billing_money(($cust['outstanding'] ?? 0) - $bal));
            db_save('customers', $cust);
        }
        accounts_remove_entries('invoice', $inv['id']);
        db_delete('invoices', $inv['id']);
    });
    json_response(['ok' => true]);
}

json_error('Method not allowed', 405);
