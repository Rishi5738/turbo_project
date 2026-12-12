<?php
/** Shared helpers for the billing module (invoices, payments, outstanding, reminders). */
require_once __DIR__ . '/ewaybill.php'; // EWB_STATES (state-code -> name) and ewb_fmt_no() for the tax invoice header
require_once __DIR__ . '/sales.php'; // sales_line_items() for the tax invoice's per-item rows

function billing_customer(?string $id): ?array { return db_find('customers', $id); }

/** Invoice/payment must exist and belong to the active company, otherwise flash + redirect. */
function billing_require(string $coll, string $id, string $backView): array {
    $id = trim($id);
    $rec = $id !== '' ? db_find($coll, $id) : null;
    if (!$rec && $coll === 'invoices' && $id !== '') {
        foreach (db_scoped('invoices') as $row) {
            if (($row['billNo'] ?? '') === $id) {
                $rec = $row;
                break;
            }
        }
    }
    if (!$rec || ($rec['companyId'] ?? null) !== (current_company()['id'] ?? '')) {
        flash_error(($coll === 'invoices' ? 'Invoice' : 'Payment') . ' not found');
        redirect(url($backView));
    }
    return $rec;
}

/** Whitelisted "back" view (legacy STATE.detailBackView). */
function billing_back_view(string $default, ?string $v = null): string {
    $v ??= get('detailBackView');
    return preg_match('/^[a-z]+$/', $v) && is_file(__DIR__ . '/../../pages/' . $v . '.php') ? $v : $default;
}

/** Money to 2 decimals (avoids float drift such as 0.1+0.2). */
function billing_money($n): float { return round((float)$n, 2); }

/** TDS amount for a given settlement amount and percentage (0-100), rounded to 2 decimals. */
function billing_tds_amount(float $amount, float $tdsPercent): float {
    if ($tdsPercent <= 0 || $amount <= 0) return 0.0;
    return billing_money($amount * $tdsPercent / 100);
}

/** A payment receipt's Payment Proof attachments; back-compat with legacy records that only ever
 *  had a single `proofFile` object (before multi-file upload was supported). */
function billing_proof_files(array $p): array {
    if (isset($p['proofFiles']) && is_array($p['proofFiles'])) return array_values($p['proofFiles']);
    return !empty($p['proofFile']) ? [$p['proofFile']] : [];
}

/**
 * The amount actually collectible on an invoice: `total` minus any material cost credited back to the
 * customer (material cost is still taxed as part of `total`/GST, but isn't collected in cash since the
 * customer already covered it another way). Falls back to `total` for invoices saved before this field
 * existed, so old invoices keep their original (un-credited) payable amount with no migration needed.
 */
function billing_payable(array $inv): float {
    return isset($inv['payableAmount']) ? billing_money($inv['payableAmount']) : billing_money($inv['total'] ?? 0);
}

/** Invoice status from total/paid: paid / partial-paid / unpaid. */
function billing_status_for($total, $paid): string {
    $paid = billing_money($paid);
    if ($paid <= 0) return 'unpaid';
    return $paid >= billing_money($total) ? 'paid' : 'partial-paid';
}

/** Valid Y-m-d calendar date? */
function billing_valid_date(string $d): bool {
    $t = DateTime::createFromFormat('Y-m-d', $d);
    return $t && $t->format('Y-m-d') === $d;
}

function billing_status_badge(string $status): string {
    return ['paid' => 'badge-green', 'partial-paid' => 'badge-amber', 'unpaid' => 'badge-red'][$status] ?? 'badge-stone';
}
function billing_status_label(string $status): string { return strtoupper(str_replace('-', ' ', $status)); }

/** Legacy remindersFor(): reminders of a party, newest reminderDate first. */
function billing_reminders_for(string $type, string $partyId): array {
    $l = array_values(array_filter(db_all('reminders'), fn($r) => ($r['type'] ?? '') === $type && ($r['partyId'] ?? '') === $partyId));
    usort($l, fn($a, $b) => strcmp((string)($b['reminderDate'] ?? ''), (string)($a['reminderDate'] ?? '')));
    return $l;
}

/** Customers of the active company with outstanding > 0, largest first. */
function billing_debtors(): array {
    $l = array_values(array_filter(db_scoped('customers'), fn($c) => ($c['outstanding'] ?? 0) > 0));
    usort($l, fn($a, $b) => ($b['outstanding'] ?? 0) <=> ($a['outstanding'] ?? 0));
    return $l;
}

function billing_last_payment_text(string $customerId): string {
    $l = array_values(array_filter(db_all('paymentReceipts'), fn($p) => ($p['customerId'] ?? '') === $customerId));
    usort($l, fn($a, $b) => strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')));
    return $l ? fmt_date($l[0]['date'] ?? '') . ' — ' . inr($l[0]['amount'] ?? 0) : 'No payment yet';
}
function billing_last_reminder_text(string $customerId): string {
    $r = billing_reminders_for('debtor', $customerId);
    return $r ? fmt_date($r[0]['reminderDate'] ?? '') : 'Never';
}

/** Peek at the next invoice counter without consuming it (legacy DB.counters.inv+1). */
function billing_next_inv_number(): int {
    $c = setting_get('counters', []);
    return (int)($c['inv'] ?? 0) + 1;
}

/** The on-screen invoice document card body (legacy viewInvoicePrint). */
function billing_invoice_html(array $inv): string {
    $c = company($inv['companyId'] ?? null) ?: current_company();
    ob_start(); ?>
    <style><?= billing_invoice_css() ?></style>
    <div style="overflow-x:auto;padding:8px 0;">
      <?= billing_invoice_sheet_html($inv, $c) ?>
    </div>
    <?php return ob_get_clean();
}

/** Two-digit chars, if present: the state code embedded in every GSTIN's first 2 digits. */
function billing_gstin_state_code(?string $gstin): string {
    $gstin = strtoupper(trim((string)$gstin));
    return preg_match('/^\d{2}/', $gstin) ? substr($gstin, 0, 2) : '';
}

/** PAN is always embedded in a GSTIN's 3rd-12th characters. */
function billing_gstin_pan(?string $gstin): string {
    $gstin = strtoupper(trim((string)$gstin));
    return strlen($gstin) === 15 ? substr($gstin, 2, 10) : '';
}

/**
 * One invoice's tax split by seller/buyer GSTIN state (same logic as the Tax Invoice sheet):
 * same state -> CGST+SGST, different state -> IGST. Returns ['interState','cgst','sgst','igst'].
 */
function billing_invoice_tax_split(array $inv, array $co): array {
    $cust = billing_customer($inv['customerId'] ?? null);
    $coState = billing_gstin_state_code($co['gstin'] ?? '');
    $custState = billing_gstin_state_code($cust['gstin'] ?? '');
    $coStateName = EWB_STATES[$coState] ?? ($co['state'] ?? '');
    $custStateName = EWB_STATES[$custState] ?? ($cust['state'] ?? '');
    $interState = ($coState !== '' && $custState !== '')
        ? $coState !== $custState
        : (trim($coStateName) !== '' && trim($custStateName) !== '' && mb_strtolower(trim($coStateName)) !== mb_strtolower(trim($custStateName)));
    $gst = (float)($inv['gst'] ?? 0);
    return $interState
        ? ['interState' => true, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => $gst]
        : ['interState' => false, 'cgst' => round($gst / 2, 2), 'sgst' => $gst - round($gst / 2, 2), 'igst' => 0.0];
}

/** 0-9999 in words (helper for billing_num_words_indian). */
function billing_num_words_3(int $n, array $ones, array $tens): string {
    $h = intdiv($n, 100);
    $r = $n % 100;
    $parts = [];
    if ($h) $parts[] = $ones[$h] . ' Hundred';
    if ($r) $parts[] = $r < 20 ? $ones[$r] : ($r % 10 ? $tens[intdiv($r, 10)] . '-' . $ones[$r % 10] : $tens[intdiv($r, 10)]);
    return implode(' ', $parts);
}

/** Whole non-negative integer -> Indian-numbering words (Crore/Lakh/Thousand), e.g. 4700000 -> "Forty Seven Lakh". */
function billing_num_words_indian(int $n): string {
    if ($n === 0) return 'Zero';
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $crore = intdiv($n, 10000000); $n %= 10000000;
    $lakh = intdiv($n, 100000); $n %= 100000;
    $thousand = intdiv($n, 1000); $n %= 1000;
    $parts = [];
    if ($crore) $parts[] = billing_num_words_3($crore, $ones, $tens) . ' Crore';
    if ($lakh) $parts[] = billing_num_words_3($lakh, $ones, $tens) . ' Lakh';
    if ($thousand) $parts[] = billing_num_words_3($thousand, $ones, $tens) . ' Thousand';
    if ($n) $parts[] = billing_num_words_3($n, $ones, $tens);
    return implode(' ', $parts);
}

/** Tally's "Amount Chargeable (in words)" phrasing: "INR <words> Only". */
function billing_amount_in_words(float $amount): string {
    $amount = round($amount, 2);
    $neg = $amount < 0;
    $amount = abs($amount);
    $rupees = (int)floor($amount);
    $paise = (int)round(($amount - $rupees) * 100);
    $words = 'INR ' . billing_num_words_indian($rupees);
    if ($paise) $words .= ' and ' . billing_num_words_indian($paise) . ' Paise';
    return ($neg ? 'Minus ' : '') . $words . ' Only';
}

/** Returns the HTML for one Payment Receipt .sheet div (A4). Used by both
 *  billing_payment_receipt_print() (actual PDF download) and billing_payment_receipt_print_preview()
 *  (on-screen print preview), so the printed/downloaded page always matches what's shown on screen. */
function billing_payment_receipt_sheet_html(array $p): string {
    $co = company($p['companyId'] ?? null) ?: current_company();
    $cust = billing_customer($p['customerId'] ?? null);
    $inv = !empty($p['invoiceId']) ? db_find('invoices', $p['invoiceId']) : null;
    $amount = (float)($p['amount'] ?? 0);
    $tdsPercent = (float)($p['tdsPercent'] ?? 0);
    $tdsAmount = isset($p['tdsAmount']) ? billing_money($p['tdsAmount']) : billing_tds_amount($amount, $tdsPercent);
    $receivedAmount = isset($p['receivedAmount']) ? billing_money($p['receivedAmount']) : billing_money($amount - $tdsAmount);

    $coState = billing_gstin_state_code($co['gstin'] ?? '');
    $coStateName = EWB_STATES[$coState] ?? ($co['state'] ?? '');
    $custState = billing_gstin_state_code($cust['gstin'] ?? '');
    $custStateName = EWB_STATES[$custState] ?? ($cust['state'] ?? '');

    ob_start();
    ?>
  <div class="sheet">
    <div class="doc-top-bar"><table><tr>
      <td style="width:140px"></td>
      <td class="doc-title-main">Payment Receipt</td>
      <td class="doc-copy-mark">&nbsp;</td>
    </tr></table></div>

    <div class="invoice-box">
      <!-- Header Grid: Left (Company, Received From) | Right (Receipt metadata) -->
      <table class="grid-table hdr-grid">
        <tr>
          <td style="width:50%;vertical-align:top;padding:0;" class="cell-border-r">
            <div class="hdr-sec seller-sec">
              <div class="comp-name"><?= h($co['name'] ?? '') ?></div>
              <?php if (!empty($co['address'])): ?><div class="comp-addr"><?= nl2br(h($co['address'])) ?></div><?php endif; ?>
              <?php if (!empty($co['gstin'])): ?><div class="comp-gst">GSTIN/UIN: <?= h($co['gstin']) ?></div><?php endif; ?>
              <?php if ($coState): ?><div class="comp-state">State Name : <?= h($coStateName ?: '—') ?>, Code : <?= h($coState) ?></div><?php endif; ?>
            </div>
            <div class="hdr-sec ship-sec cell-border-t">
              <div class="sec-tag">Received From (Customer)</div>
              <div class="party-name"><?= h($cust['name'] ?? '-') ?></div>
              <?php if (!empty($cust['address'])): ?><div class="party-addr"><?= nl2br(h($cust['address'])) ?></div><?php endif; ?>
              <?php if (!empty($cust['gstin'])): ?><?= billing_lbl_row('GSTIN/UIN', h($cust['gstin'])) ?><?php endif; ?>
              <?php if ($custState): ?><?= billing_lbl_row('State Name', h($custStateName ?: '—') . ', Code : ' . h($custState)) ?><?php endif; ?>
            </div>
          </td>
          <td style="width:50%;vertical-align:top;padding:0;">
            <table class="grid-table meta-grid">
              <tr>
                <td class="cell-border-r cell-border-b">
                  <div class="m-lbl">Receipt No.</div>
                  <div class="m-val mono bold"><?= h($p['id']) ?></div>
                </td>
                <td class="cell-border-b">
                  <div class="m-lbl">Dated</div>
                  <div class="m-val bold"><?= h(fmt_date($p['date'] ?? '')) ?></div>
                </td>
              </tr>
              <tr>
                <td class="cell-border-r cell-border-b">
                  <div class="m-lbl">Mode of Payment</div>
                  <div class="m-val"><?= h($p['mode'] ?? '-') ?></div>
                </td>
                <td class="cell-border-b">
                  <div class="m-lbl">Reference No.</div>
                  <div class="m-val mono"><?= h(($p['refNo'] ?? '') ?: '-') ?></div>
                </td>
              </tr>
              <tr>
                <td class="cell-border-r cell-border-b">
                  <div class="m-lbl">Against Invoice</div>
                  <div class="m-val mono"><?= h(($p['invoiceId'] ?? '') ?: '-') ?></div>
                </td>
                <td class="cell-border-b">
                  <div class="m-lbl">Invoice Total</div>
                  <div class="m-val"><?= h($inv ? inr((float)($inv['total'] ?? 0)) : '-') ?></div>
                </td>
              </tr>
              <tr>
                <td colspan="2" style="min-height:220px;"></td>
              </tr>
            </table>
          </td>
        </tr>
      </table>

      <?php if ($tdsAmount > 0): ?>
      <!-- TDS Breakup -->
      <table class="grid-table words-grid cell-border-t cell-border-b">
        <tr>
          <td class="amount-sec cell-border-r" style="width:34%;">
            <div class="m-lbl">Settlement Amount</div>
            <div class="bold" style="font-size:13px;margin-top:2px;">₹ <?= h(indian_number($amount)) ?></div>
          </td>
          <td class="amount-sec cell-border-r" style="width:33%;">
            <div class="m-lbl">TDS Deducted (<?= h(number_format($tdsPercent, 2)) ?>%)</div>
            <div class="bold" style="font-size:13px;margin-top:2px;color:#b91c1c;">₹ <?= h(indian_number($tdsAmount)) ?></div>
          </td>
          <td class="amount-sec" style="width:33%;">
            <div class="m-lbl">Amount Received</div>
            <div class="amount-val">₹ <?= h(indian_number($receivedAmount)) ?></div>
          </td>
        </tr>
      </table>
      <?php else: ?>
      <!-- Amount Received -->
      <table class="grid-table words-grid cell-border-t cell-border-b">
        <tr>
          <td class="amount-sec" style="width:100%;">
            <div class="m-lbl">Amount Received</div>
            <div class="amount-val">₹ <?= h(indian_number($receivedAmount)) ?></div>
          </td>
        </tr>
      </table>
      <?php endif; ?>
      <table class="grid-table words-grid cell-border-b">
        <tr>
          <td style="padding:4px 8px;">
            <div class="m-lbl">Amount in Words</div>
            <div class="bold" style="font-size:11.5px;margin-top:2px;"><?= h(billing_amount_in_words($receivedAmount)) ?></div>
          </td>
        </tr>
      </table>

      <!-- Filler: stretches the sheet down near the bottom of the A4 page, Tally-style, instead of
           leaving the signature block floating high up with a large blank gap below it. -->
      <table class="grid-table cell-border-b">
        <tr><td style="height:470pt;"></td></tr>
      </table>

      <!-- Signatory Grid -->
      <table class="grid-table sig-grid">
        <tr>
          <td style="width:50%;vertical-align:top;padding:8px 8px;min-height:75px;" class="cell-border-r">
            <div class="bold" style="font-size:10.5px;">Received by</div>
            <div style="height:55px;"></div>
          </td>
          <td style="width:50%;vertical-align:top;padding:8px 8px;min-height:75px;text-align:right;">
            <div class="bold" style="font-size:11px;">for <?= h($co['name'] ?? '') ?></div>
            <div style="height:44px;"></div>
            <div style="font-size:10px;color:#000;">Authorised Signatory</div>
          </td>
        </tr>
      </table>
    </div>

    <div class="comp-gen-footer">This is a Computer Generated Payment Receipt</div>
  </div>
    <?php
    return ob_get_clean();
}

/** Payment Receipt — downloaded as a real PDF. Exits. */
function billing_payment_receipt_print(array $p): void {
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>' . h('Payment Receipt ' . $p['id']) . '</title>'
        . '<style>' . billing_invoice_css() . '.amount-sec{padding:8px 8px;}.amount-val{font-weight:800;font-size:17px;color:#15803d;margin-top:2px;}</style></head><body>'
        . billing_payment_receipt_sheet_html($p) . '</body></html>';
    pdf_stream('Payment Receipt ' . $p['id'], $html);
}

/** Payment Receipt print PREVIEW — opened as an HTML page (Ctrl+P / native print dialog), not
 *  downloaded. Same markup/CSS as billing_payment_receipt_print()/the on-screen view. Exits. */
function billing_payment_receipt_print_preview(array $p, bool $autoPrint = true): void {
    $back = $_SERVER['HTTP_REFERER'] ?? url('paymentdetail', ['id' => $p['id']]);
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Payment Receipt <?= h($p['id']) ?></title>
<style>
<?= billing_invoice_css() ?>
<?= billing_print_preview_css() ?>
  .amount-sec{padding:8px 8px;}
  .amount-val{font-weight:800;font-size:17px;color:#15803d;margin-top:2px;}
</style>
</head>
<body>
  <div class="toolbar">
    <a href="<?= h($back) ?>" data-back>&larr; Back</a>
    <span>This is an A4 preview. Use Print (Ctrl+P) or Save as PDF.</span>
    <a href="javascript:window.print()" class="print-btn" style="margin-left:auto">&#128438; Print / Save PDF</a>
  </div>
  <?= billing_payment_receipt_sheet_html($p) ?>
  <?php if ($autoPrint): ?><script>window.addEventListener('load', function () { window.print(); });</script><?php endif; ?>
</body></html>
    <?php
    exit;
}

/**
 * One "Label : value" line with the colon aligned at a fixed column — as a tiny 2-cell table,
 * not inline-block + a fixed-width span, because Dompdf (the PDF engine actually used for
 * Print/Download PDF) does not reliably honor inline-block widths and wraps/misaligns them.
 * $label/$value must already be HTML-escaped by the caller.
 */
function billing_lbl_row(string $label, string $value): string {
    return '<table style="width:100%;border-collapse:collapse;margin:0;"><tr>'
         . '<td style="border:none;padding:0;width:62px;white-space:nowrap;">' . $label . '</td>'
         . '<td style="border:none;padding:0;width:10px;">:</td>'
         . '<td style="border:none;padding:0;">' . $value . '</td>'
         . '</tr></table>';
}

/** Returns the HTML for one Tax Invoice .sheet div (A4, Tally-style). Used by billing_invoice_print()
 *  for a single invoice and by the custbill multi-invoice export to render each invoice as its own page. */
function billing_invoice_sheet_html(array $inv, array $co): string {
    $cust = billing_customer($inv['customerId'] ?? null);
    $so = !empty($inv['soId']) ? db_find('saleOrders', $inv['soId']) : null;
    $hsn = ($so['hsn'] ?? '') !== '' ? $so['hsn'] : '-';
    $ewbMatches = db_where('ewayBills', 'invoiceId', $inv['id']);
    $ewb = $ewbMatches ? $ewbMatches[0] : null;
    $dcMatches = db_where('deliveryChallans', 'invoiceId', $inv['id']);
    $dc = $dcMatches ? $dcMatches[0] : null;

    $no = ($inv['billNo'] ?? '') ?: $inv['id'];
    $amount = (float)($inv['amount'] ?? 0);
    $materialAmount = (float)($inv['materialAmount'] ?? 0);
    $itemAmount = isset($inv['itemAmount']) ? (float)$inv['itemAmount'] : $amount - $materialAmount;
    $gst = (float)($inv['gst'] ?? 0);
    $total = (float)($inv['total'] ?? ($amount + $gst));
    $payableAmount = billing_payable($inv);
    $gstPct = $amount > 0 ? round(($gst / $amount) * 100, 2) : 0.0;
    $paid    = (float)($inv['paidAmount'] ?? 0);
    $balance = $payableAmount - $paid;

    $coState = billing_gstin_state_code($co['gstin'] ?? '');
    $custState = billing_gstin_state_code($cust['gstin'] ?? '');
    $coStateName = EWB_STATES[$coState] ?? ($co['state'] ?? '');
    $custStateName = EWB_STATES[$custState] ?? ($cust['state'] ?? '');
    // Prefer comparing GSTIN state codes; fall back to comparing state names when a GSTIN is
    // missing/malformed so an invoice never silently defaults to "same state" (wrong CGST+SGST
    // split) just because one party's code couldn't be parsed.
    $interState = ($coState !== '' && $custState !== '')
        ? $coState !== $custState
        : (trim($coStateName) !== '' && trim($custStateName) !== '' && mb_strtolower(trim($coStateName)) !== mb_strtolower(trim($custStateName)));
    if ($interState) {
        $igstPct = $gstPct; $igstAmt = $gst; $cgstPct = $sgstPct = 0.0; $cgstAmt = $sgstAmt = 0.0;
    } else {
        $cgstPct = $sgstPct = round($gstPct / 2, 2);
        $cgstAmt = $sgstAmt = round($gst / 2, 2);
        $igstPct = 0.0; $igstAmt = 0.0;
    }
    $pct = fn($p) => rtrim(rtrim(number_format($p, 2, '.', ''), '0'), '.') . '%';
    $shipAddr = ($cust['shippingAddress'] ?? '') !== '' ? $cust['shippingAddress'] : ($cust['address'] ?? '');
    $pan = billing_gstin_pan($co['gstin'] ?? '');

    $ewbNo = $ewb && !empty($ewb['ewbNo']) ? ewb_fmt_no((string)$ewb['ewbNo']) : '';
    $dcId = $dc['id'] ?? '';
    $dcDate = !empty($dc['date']) ? date('d-M-y', strtotime($dc['date'])) : '';
    $soRef = $so['clientPO'] ?? '';
    $soId = $inv['soId'] ?? '';
    $soDate = !empty($so['date']) ? date('d-M-y', strtotime($so['date'])) : '';
    $invDate = !empty($inv['date']) ? date('d-M-y', strtotime($inv['date'])) : '-';
    $vehicle = $dc['vehicleNo'] ?? ($ewb['vehicleNo'] ?? '');
    $dest = $cust['city'] ?? '';
    $payTerms = (($so['paymentTerms'] ?? '') !== '' && ($so['paymentTerms'] ?? '') !== '-') ? $so['paymentTerms'] : '';
    $delTerms = $so['deliveryTerms'] ?? '';
    $unit = !empty($inv['unit']) ? $inv['unit'] : (!empty($so['unit']) ? $so['unit'] : 'Kgs');
    $qty = (float)($inv['qty'] ?? 0);
    $qtyStr = number_format($qty, 4) . ' ' . $unit;
    $invLines = sales_line_items($inv);
    $amtStr = number_format($amount, 2);
    $totalStr = number_format($total, 2);
    // Ruled blank space below the items (see comment at items-filler-row below) is sized down as line
    // items are added, so a multi-item invoice still fits one A4 page instead of always reserving room
    // for a single-item invoice and spilling onto a second page. Floor keeps a visible ledger gap.
    $fillerLineCount = max(1, count($invLines));
    // Measured (via Dompdf, this exact template including the letterhead banner, with the real 8mm
    // @page margin actually applied - see the html-descendant-selector fix above) the tallest filler
    // that still keeps 1-7 line items on one A4 page. Table stays a small safety margin under each
    // measurement so the ruled gap nearly fills the page without tipping onto a second page; beyond
    // 7 lines it stays at 0 (no more room to taper).
    $fillerTable = [200, 161, 118, 75, 31, 8, 0];
    $fillerHeight = $fillerLineCount <= 7 ? $fillerTable[$fillerLineCount - 1] : 0;

    ob_start(); ?>
<div class="sheet">
  <table class="doc-letterhead"><tr>
    <td class="brand-cell">
      <table class="brand-inner"><tr>
        <td class="sq"><?php if (!empty($co['logo'])): ?><img src="<?= h($co['logo']) ?>"><?php else: ?><?= h(strtoupper(substr((string)($co['code'] ?? 'TG'), 0, 2))) ?><?php endif; ?></td>
        <td class="brand-label"><?= h($co['name'] ?? 'Turbo Group ERP') ?></td>
      </tr></table>
    </td>
    <td>
      <div class="doc-title-label">Tax Invoice</div>
      <div class="doc-copy-mark">(ORIGINAL FOR RECIPIENT)</div>
    </td>
  </tr></table>

  <div class="invoice-box">
    <!-- Header Grid: Left (Seller, Consignee, Buyer) | Right (Invoice metadata) -->
    <table class="grid-table hdr-grid">
      <tr>
        <td style="width:50%;vertical-align:top;padding:0;" class="cell-border-r">
          <!-- Seller / Company -->
          <div class="hdr-sec seller-sec">
            <div class="comp-name"><?= h($co['name'] ?? '') ?></div>
            <div class="comp-addr"><?= nl2br(h($co['address'] ?? '')) ?></div>
            <div class="comp-gst">GSTIN/UIN: <?= h($co['gstin'] ?? '') ?></div>
            <div class="comp-state">State Name : <?= h($coStateName ?: '—') ?>, Code : <?= h($coState ?: '—') ?></div>
          </div>

          <!-- Consignee (Ship to) -->
          <div class="hdr-sec ship-sec cell-border-t">
            <div class="sec-tag">Consignee (Ship to)</div>
            <div class="party-name"><?= h($cust['name'] ?? '') ?></div>
            <div class="party-addr"><?= nl2br(h($shipAddr)) ?></div>
            <?= billing_lbl_row('GSTIN/UIN', h($cust['gstin'] ?? '')) ?>
            <?= billing_lbl_row('State Name', h($custStateName ?: '—') . ', Code : ' . h($custState ?: '—')) ?>
          </div>

          <!-- Buyer (Bill to) -->
          <div class="hdr-sec bill-sec cell-border-t">
            <div class="sec-tag">Buyer (Bill to)</div>
            <div class="party-name"><?= h($cust['name'] ?? '') ?></div>
            <div class="party-addr"><?= nl2br(h($cust['address'] ?? '')) ?></div>
            <?= billing_lbl_row('GSTIN/UIN', h($cust['gstin'] ?? '')) ?>
            <?= billing_lbl_row('State Name', h($custStateName ?: '—') . ', Code : ' . h($custState ?: '—')) ?>
          </div>
        </td>

        <td style="width:50%;vertical-align:top;padding:0;">
          <!-- Right side meta table -->
          <table class="grid-table meta-grid">
            <tr>
              <td style="width:50%;" class="cell-border-r cell-border-b">
                <div class="m-lbl">Invoice No.</div>
                <div class="m-val mono bold"><?= h($no) ?></div>
                <?php if ($ewbNo): ?>
                  <div class="m-sub-lbl" style="margin-top:2px;">e-Way Bill No.</div>
                  <div class="m-val mono"><?= h($ewbNo) ?></div>
                <?php endif; ?>
              </td>
              <td style="width:50%;" class="cell-border-b">
                <div class="m-lbl">Dated</div>
                <div class="m-val bold"><?= h($invDate) ?></div>
              </td>
            </tr>
            <tr>
              <td class="cell-border-r cell-border-b">
                <div class="m-lbl">Delivery Note</div>
                <div class="m-val mono"><?= h($dcId ?: '') ?></div>
              </td>
              <td class="cell-border-b">
                <div class="m-lbl">Mode/Terms of Payment</div>
                <div class="m-val"><?= h($payTerms ?: '') ?></div>
              </td>
            </tr>
            <tr>
              <td class="cell-border-r cell-border-b">
                <div class="m-lbl">Reference No. &amp; Date.</div>
                <div class="m-val mono"><?= h($soRef ?: '') ?></div>
              </td>
              <td class="cell-border-b">
                <div class="m-lbl">Other References</div>
                <div class="m-val">—</div>
              </td>
            </tr>
            <tr>
              <td class="cell-border-r cell-border-b">
                <div class="m-lbl">Buyer's Order No.</div>
                <div class="m-val mono"><?= h($soId ?: '') ?></div>
              </td>
              <td class="cell-border-b">
                <div class="m-lbl">Dated</div>
                <div class="m-val"><?= h($soDate ?: '') ?></div>
              </td>
            </tr>
            <tr>
              <td class="cell-border-r cell-border-b">
                <div class="m-lbl">Dispatch Doc No.</div>
                <div class="m-val mono"><?= h($dcId ?: '') ?></div>
              </td>
              <td class="cell-border-b">
                <div class="m-lbl">Delivery Note Date</div>
                <div class="m-val"><?= h($dcDate ?: '') ?></div>
              </td>
            </tr>
            <tr>
              <td class="cell-border-r cell-border-b">
                <div class="m-lbl">Dispatched through</div>
                <div class="m-val bold"><?= h($vehicle ?: '') ?></div>
              </td>
              <td class="cell-border-b">
                <div class="m-lbl">Destination</div>
                <div class="m-val"><?= h($dest ?: '') ?></div>
              </td>
            </tr>
            <tr>
              <td colspan="2" style="min-height:70px;">
                <div class="m-lbl">Terms of Delivery</div>
                <div class="m-val" style="min-height:50px;"><?= nl2br(h($delTerms ?: '')) ?></div>
              </td>
            </tr>
          </table>
        </td>
      </tr>
    </table>

    <!-- Main Items Table -->
    <table class="grid-table items-table cell-border-t cell-border-b">
      <thead>
        <tr>
          <th style="width:4%;text-align:center;">Sl<br>No.</th>
          <th style="width:40%;text-align:left;">Description of Goods</th>
          <th style="width:13%;text-align:left;">HSN/SAC</th>
          <th style="width:15%;text-align:right;">Quantity</th>
          <th style="width:10%;text-align:right;">Rate</th>
          <th style="width:6%;text-align:center;">per</th>
          <th style="width:12%;text-align:right;">Amount</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($invLines as $li => $l):
            $lQty = (float)($l['qty'] ?? 0);
            $lRate = (float)($l['rate'] ?? 0);
            $lHsn = ($l['hsn'] ?? '') !== '' ? $l['hsn'] : $hsn;
        ?>
        <tr class="item-row">
          <td class="center"><?= $li + 1 ?></td>
          <td>
            <div class="item-desc"><strong><?= h($l['item'] ?? '') ?></strong></div>
          </td>
          <td class="mono"><?= h($lHsn) ?></td>
          <td class="right mono bold"><?= h(number_format($lQty, 4)) ?> <?= h($unit) ?></td>
          <td class="right mono"><?= h(number_format($lRate, 2)) ?></td>
          <td class="center"><?= h($unit) ?></td>
          <td class="right mono bold"><?= h(number_format($lQty * $lRate, 2)) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$invLines && $amount > 0): ?>
        <tr class="item-row">
          <td class="center">1</td>
          <td>
            <div class="item-desc"><strong><?= h($inv['item'] ?? 'Goods / Services') ?></strong></div>
          </td>
          <td class="mono"><?= h($hsn) ?></td>
          <td class="right mono bold">-</td>
          <td class="right mono">-</td>
          <td class="center">-</td>
          <td class="right mono bold"><?= h(number_format($amount, 2)) ?></td>
        </tr>
        <?php endif; ?>
        <?php if ($interState): ?>
          <?php if ($igstAmt > 0): ?>
          <tr class="tax-line-row">
            <td></td>
            <td class="right italic" style="padding-right:20px;">Output IGST <?= $pct($igstPct) ?></td>
            <td></td>
            <td></td>
            <td class="right mono"><?= $pct($igstPct) ?></td>
            <td></td>
            <td class="right mono bold"><?= h(number_format($igstAmt, 2)) ?></td>
          </tr>
          <?php endif; ?>
        <?php else: ?>
          <?php if ($cgstAmt > 0): ?>
          <tr class="tax-line-row">
            <td></td>
            <td class="right italic" style="padding-right:20px;">Output CGST <?= $pct($cgstPct) ?></td>
            <td></td>
            <td></td>
            <td class="right mono"><?= $pct($cgstPct) ?></td>
            <td></td>
            <td class="right mono bold"><?= h(number_format($cgstAmt, 2)) ?></td>
          </tr>
          <?php endif; ?>
          <?php if ($sgstAmt > 0): ?>
          <tr class="tax-line-row">
            <td></td>
            <td class="right italic" style="padding-right:20px;">Output SGST <?= $pct($sgstPct) ?></td>
            <td></td>
            <td></td>
            <td class="right mono"><?= $pct($sgstPct) ?></td>
            <td></td>
            <td class="right mono bold"><?= h(number_format($sgstAmt, 2)) ?></td>
          </tr>
          <?php endif; ?>
        <?php endif; ?>

        <!-- Filler: real pre-printed invoice books reserve blank ruled space below the items so the
             Sl No./Description/HSN column grid lines run all the way down regardless of item count,
             instead of the table collapsing tight around just the typed rows. -->
        <?php $fillerTd = '<td style="height:' . $fillerHeight . 'px"></td>'; ?>
        <tr class="items-filler-row"><?= str_repeat($fillerTd, 7) ?></tr>

        <!-- Total Row -->
        <tr class="items-total-row">
          <td></td>
          <td class="right bold">Total</td>
          <td></td>
          <td class="right mono bold"><?= h($qtyStr) ?></td>
          <td></td>
          <td></td>
          <td class="right mono bold" style="font-size:12px;">₹ <?= h($totalStr) ?></td>
        </tr>
        <?php if ($payableAmount < $total): ?>
        <tr class="tax-line-row">
          <td></td>
          <td class="right italic" style="padding-right:20px;">Less: Material Cost Credit</td>
          <td></td><td></td><td></td><td></td>
          <td class="right mono">− ₹ <?= h(number_format($materialAmount, 2)) ?></td>
        </tr>
        <tr class="items-total-row">
          <td></td>
          <td class="right bold">Amount Payable</td>
          <td></td><td></td><td></td><td></td>
          <td class="right mono bold" style="font-size:12px;">₹ <?= h(number_format($payableAmount, 2)) ?></td>
        </tr>
        <?php endif; ?>
      </tbody>
    </table>

    <!-- Amount Chargeable in words -->
    <table class="grid-table words-grid cell-border-b">
      <tr>
        <td style="width:85%;padding:4px 8px;">
          <div class="m-lbl">Amount Chargeable (in words)</div>
          <div class="bold" style="font-size:11.5px;margin-top:2px;"><?= h(billing_amount_in_words($total)) ?></div>
        </td>
        <td style="width:15%;text-align:right;vertical-align:top;padding:4px 8px;font-size:10px;font-style:italic;">
          E. &amp; O.E
        </td>
      </tr>
    </table>

    <!-- HSN/SAC Tax Summary Table -->
    <table class="grid-table hsn-tax-table cell-border-b">
      <thead>
        <tr>
          <th rowspan="2" style="width:34%;text-align:center;">HSN/SAC</th>
          <th rowspan="2" style="width:14%;text-align:right;">Taxable<br>Value</th>
          <?php if ($interState): ?>
            <th colspan="2" style="width:38%;text-align:center;">Integrated Tax</th>
          <?php else: ?>
            <th colspan="2" style="width:19%;text-align:center;">CGST</th>
            <th colspan="2" style="width:19%;text-align:center;">SGST/UTGST</th>
          <?php endif; ?>
          <th rowspan="2" style="width:14%;text-align:right;">Total<br>Tax Amount</th>
        </tr>
        <tr>
          <?php if ($interState): ?>
            <th style="width:10%;text-align:right;">Rate</th>
            <th style="width:28%;text-align:right;">Amount</th>
          <?php else: ?>
            <th style="width:6%;text-align:right;">Rate</th>
            <th style="width:13%;text-align:right;">Amount</th>
            <th style="width:6%;text-align:right;">Rate</th>
            <th style="width:13%;text-align:right;">Amount</th>
          <?php endif; ?>
        </tr>
      </thead>
      <?php
        // Group taxable value by each line's own HSN/SAC (falling back to the sale order's HSN
        // when a line has none), so an invoice mixing several HSN codes gets one summary row per
        // code — not one row silently lumping every line under the first/only HSN.
        $hsnTaxable = [];
        foreach ($invLines as $l) {
            $lHsn = ($l['hsn'] ?? '') !== '' ? $l['hsn'] : $hsn;
            $hsnTaxable[$lHsn] = ($hsnTaxable[$lHsn] ?? 0) + (float)($l['qty'] ?? 0) * (float)($l['rate'] ?? 0);
        }
        if (!$hsnTaxable) $hsnTaxable[$hsn] = $amount;
        $gstRate = $amount > 0 ? $gst / $amount : 0.0; // overall tax rate, applied per HSN group's share
      ?>
      <tbody>
        <?php foreach ($hsnTaxable as $groupHsn => $groupTaxable):
            $groupTax = round($groupTaxable * $gstRate, 2);
            $groupCgst = $interState ? 0.0 : round($groupTax / 2, 2);
            $groupSgst = $interState ? 0.0 : $groupTax - $groupCgst;
            $groupIgst = $interState ? $groupTax : 0.0;
        ?>
        <tr>
          <td class="mono" style="padding-left:8px;"><?= h($groupHsn) ?></td>
          <td class="right mono"><?= h(number_format($groupTaxable, 2)) ?></td>
          <?php if ($interState): ?>
            <td class="right mono"><?= $pct($igstPct) ?></td>
            <td class="right mono"><?= h(number_format($groupIgst, 2)) ?></td>
          <?php else: ?>
            <td class="right mono"><?= $pct($cgstPct) ?></td>
            <td class="right mono"><?= h(number_format($groupCgst, 2)) ?></td>
            <td class="right mono"><?= $pct($sgstPct) ?></td>
            <td class="right mono"><?= h(number_format($groupSgst, 2)) ?></td>
          <?php endif; ?>
          <td class="right mono bold"><?= h(number_format($groupTax, 2)) ?></td>
        </tr>
        <?php endforeach; ?>
        <tr class="hsn-total-row">
          <td class="bold right" style="padding-right:8px;">Total</td>
          <td class="right mono bold"><?= h($amtStr) ?></td>
          <?php if ($interState): ?>
            <td></td>
            <td class="right mono bold"><?= h(number_format($igstAmt, 2)) ?></td>
          <?php else: ?>
            <td></td>
            <td class="right mono bold"><?= h(number_format($cgstAmt, 2)) ?></td>
            <td></td>
            <td class="right mono bold"><?= h(number_format($sgstAmt, 2)) ?></td>
          <?php endif; ?>
          <td class="right mono bold"><?= h(number_format($gst, 2)) ?></td>
        </tr>
      </tbody>
    </table>

    <!-- Tax words + PAN + Declaration Section -->
    <div class="tax-decl-sec cell-border-b" style="padding:6px 8px;min-height:90px;display:flex;flex-direction:column;justify-content:space-between;">
      <div style="font-size:11px;">
        Tax Amount (in words) &nbsp;:&nbsp; <strong><?= h(billing_amount_in_words($gst)) ?></strong>
      </div>
      <div style="margin-top:24px;">
        <?php if ($pan): ?><div style="font-size:11px;margin-bottom:3px;"><span style="color:#000;">Company's PAN</span> &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;:&nbsp; <strong><?= h($pan) ?></strong></div><?php endif; ?>
        <div style="font-size:10px;font-weight:700;text-decoration:underline;margin-top:4px;">Declaration</div>
        <div style="font-size:9.5px;color:#000;line-height:1.4;margin-top:2px;">We declare that this invoice shows the actual price of the goods described and that all particulars are true and correct.</div>
      </div>
    </div>

    <!-- Signatory Grid (Left: Customer Seal & Signature | Right: for Company / Authorised Signatory) -->
    <table class="grid-table sig-grid">
      <tr>
        <td style="width:50%;vertical-align:top;padding:8px 8px;min-height:75px;" class="cell-border-r">
          <div class="bold" style="font-size:10.5px;">Customer's Seal and Signature</div>
          <div style="height:55px;"></div>
        </td>
        <td style="width:50%;vertical-align:top;padding:8px 8px;min-height:75px;text-align:right;">
          <div class="bold" style="font-size:11px;">for <?= h($co['name'] ?? '') ?></div>
          <div style="height:44px;"></div>
          <div style="font-size:10px;color:#000;">Authorised Signatory</div>
        </td>
      </tr>
    </table>
  </div>

  <div class="comp-gen-footer">This is a Computer Generated Invoice</div>
</div>
    <?php
    return ob_get_clean();
}

/** Shared CSS block for the Tax Invoice A4 print layout. */
function billing_invoice_css(): string {
    return '
  /* Scoped to descendants of html, not `*` (which also matches html itself): Dompdf ties its @page
     margin (below) to the root html elements own margin, so a universal margin:0 reset on `*` was
     silently zeroing out the page margin in every downloaded/printed PDF even though @page says 8mm. */
  html *{box-sizing:border-box;margin:0;padding:0;}
  body{font-family:"DejaVu Sans",Arial,Helvetica,sans-serif;color:#000;background:#fff;font-size:11px;line-height:1.2;}
  /* ── Toolbar ── */
  .toolbar{padding:10px 24px;border-bottom:1px solid #cbd5e1;display:flex;gap:10px;align-items:center;background:#fff;position:sticky;top:0;z-index:10;}
  .toolbar a{display:inline-flex;align-items:center;gap:6px;padding:7px 15px;border:1px solid #94a3b8;border-radius:6px;color:#1e293b;text-decoration:none;font-size:12px;font-weight:600;}
  .toolbar a.print-btn{background:#ea580c;color:#fff;border-color:#ea580c;}
  .toolbar span{color:#64748b;font-size:11.5px;}

  /* ── Sheet ── */
  .sheet{width:100%;margin:0;background:#fff;font-family:"DejaVu Sans",Arial,Helvetica,sans-serif;color:#000;}

  /* A plain table (not flexbox - Dompdf doesn\'t reliably render display:flex; it was collapsing the
     logo/brand/title into stacked lines instead of sitting side by side) for the dark letterhead banner. */
  .doc-letterhead{width:100%;border-collapse:collapse;background:#1c1c1c;border-radius:4px;margin-bottom:8px;}
  .doc-letterhead td{border:0;padding:8px 14px;color:#fff;vertical-align:middle;}
  .doc-letterhead .brand-cell{width:1%;white-space:nowrap;}
  .doc-letterhead .brand-inner{border:0;border-collapse:collapse;}
  .doc-letterhead .brand-inner td{border:0;padding:0;vertical-align:middle;}
  .doc-letterhead .sq{width:28px;height:28px;border-radius:7px;background:linear-gradient(135deg,#ff8a3d,#e8590c);text-align:center;font-size:11px;font-weight:800;color:#fff;}
  .doc-letterhead .sq img{width:28px;height:28px;object-fit:cover;}
  .doc-letterhead .brand-label{font-size:15px;font-weight:700;padding-left:8px !important;white-space:nowrap;}
  .doc-letterhead .doc-title-label{font-size:18px;font-weight:800;letter-spacing:.3px;text-align:right;}
  .doc-letterhead .doc-copy-mark{font-size:9px;font-style:italic;color:#ddd;text-align:right;margin-top:1px;}
  @media print{.doc-letterhead{-webkit-print-color-adjust:exact;print-color-adjust:exact;}}

  .invoice-box{border:2px solid #000;}

  /* ── Grid Tables ── */
  .grid-table{width:100%;border-collapse:collapse;table-layout:fixed;}
  .grid-table td,.grid-table th{padding:2px 5px;font-size:10px;vertical-align:top;color:#000;}
  .cell-border-r{border-right:1px solid #000;}
  .cell-border-l{border-left:1px solid #000;}
  .cell-border-t{border-top:1px solid #000;}
  .cell-border-b{border-bottom:1px solid #000;}

  /* ── Header Sections ── */
  .hdr-sec{padding:3px 5px;font-size:10px;line-height:1.2;}
  .comp-name{font-size:12px;font-weight:800;letter-spacing:0.2px;margin-bottom:1px;}
  .comp-addr{font-size:10px;color:#222;margin-bottom:1px;}
  .comp-gst,.comp-state{font-size:10px;font-weight:700;}
  .sec-tag{font-size:9px;color:#000;margin-bottom:1px;}
  .party-name{font-size:11px;font-weight:800;margin-bottom:1px;}
  .party-addr{font-size:10px;color:#222;margin-bottom:1px;}
  .party-gst,.party-state{font-size:10px;}
  .party-gst table td,.party-state table td{font-size:10px;color:#000;}

  /* ── Meta Grid ── */
  .meta-grid td{padding:2px 5px;}
  .m-lbl{font-size:8.5px;color:#000;line-height:1.1;}
  .m-val{font-size:10px;color:#000;line-height:1.15;}
  .m-sub-lbl{font-size:8.5px;color:#000;line-height:1.1;}

  /* ── Items Table ── */
  .items-table th{border-bottom:2px solid #000;border-right:1px solid #000;font-weight:700;font-size:9.5px;padding:4px 5px;background:#fff;}
  .items-table th:last-child{border-right:none;}
  .items-table td{border-right:1px solid #000;border-bottom:none;padding:2.5px 5px;font-size:10px;}
  .items-table td:last-child{border-right:none;}
  .items-table tr.item-row td{padding-top:5px;}
  .items-table tr.tax-line-row td{padding-top:2px;padding-bottom:2px;}
  .items-table tr.items-filler-row td{height:220px;border-right:1px solid #000;padding:0;}
  .items-table tr.items-filler-row td:last-child{border-right:none;}
  .items-table tr.items-total-row td{border-top:2px solid #000;border-bottom:2px solid #000;font-weight:700;padding:4px 5px;background:#fff;}

  /* ── Words Grid ── */
  .words-grid td{padding:4px 6px;}

  /* ── HSN Tax Table ── */
  .hsn-tax-table th{border-top:1px solid #000;border-bottom:1px solid #000;border-right:1px solid #000;font-weight:700;font-size:9px;padding:3px 4px;background:#fff;}
  .hsn-tax-table thead tr:first-child th:last-child{border-right:none;}
  .hsn-tax-table thead tr:nth-child(2) th{border-right:1px solid #000;}
  .hsn-tax-table td{border-right:1px solid #000;border-bottom:none;padding:3px 4px;font-size:9.5px;white-space:nowrap;}
  .hsn-tax-table td:last-child{border-right:none;}
  .hsn-tax-table tr.hsn-total-row td{border-top:1px solid #000;border-bottom:1px solid #000;font-weight:700;}

  /* ── Tax words ── */
  .tax-words-sec{font-size:10px;padding:4px 6px;}

  /* ── Signatures ── */
  .sig-grid td{padding:5px 6px;}

  /* ── Utilities ── */
  .bold{font-weight:700;}
  .italic{font-style:italic;}
  .center{text-align:center;}
  .right{text-align:right;}
  .mono{font-family:"DejaVu Sans Mono","Courier New",monospace;}

  .comp-gen-footer{text-align:center;font-size:9px;color:#555;padding-top:4px;}

  @page{size:A4 portrait;margin:8mm;}
  /* Each .sheet is one invoice; the custbill view concatenates several, one per page. */
  .sheet{page-break-after:always;}
  .sheet:last-child{page-break-after:auto;}
  @media print{
    html,body{margin:0;padding:0;background:#fff;}
    .toolbar{display:none;}
  }
';
}

/** Extra on-screen-only CSS (A4-page look: centered, fixed-width sheet with a shadow on a neutral
 *  backdrop) for the HTML print PREVIEW pages. Kept separate from billing_invoice_css() - which is
 *  also used to build the actual downloaded/printed PDF via Dompdf - so the real PDF/print output is
 *  never affected by this; it only changes what the in-browser preview looks like before printing. */
function billing_print_preview_css(): string {
    return '
  @media screen {
    body{background:#75808c;}
    .sheet{width:210mm;max-width:210mm;min-height:297mm;margin:24px auto;padding:10mm;box-sizing:border-box;box-shadow:0 2px 4px rgba(0,0,0,.2),0 10px 24px rgba(0,0,0,.25);}
  }
';
}

/** Tax Invoice print layout — single invoice, downloaded as a real PDF. Exits.
 *  Builds its own complete <html> document (same as billing_invoice_print_preview()/
 *  billing_payment_receipt_print()) instead of passing a bare fragment to pdf_stream(), because a bare
 *  fragment falls back to pdf_stream()'s own generic report CSS, which defines its own unrelated
 *  `.grid-table td/th` border+padding rule that collides with this template's own `.grid-table` class
 *  and silently added enough extra height to tip a single-page invoice onto an unwanted second page. */
function billing_invoice_print(array $inv): void {
    $co = company($inv['companyId'] ?? null) ?: current_company();
    $no = ($inv['billNo'] ?? '') ?: $inv['id'];
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>' . h('Tax Invoice ' . $no) . '</title>'
        . '<style>' . billing_invoice_css() . '</style></head><body>' . billing_invoice_sheet_html($inv, $co) . '</body></html>';
    pdf_stream('Tax Invoice ' . $no, $html);
}

/** Tax Invoice print PREVIEW — single invoice, opened as an HTML page (Ctrl+P / native print dialog),
 *  not downloaded. Same markup/CSS as billing_invoice_print()/the on-screen view, so the printed
 *  page matches exactly what the browser already shows. Exits. */
function billing_invoice_print_preview(array $inv, bool $autoPrint = true): void {
    $co = company($inv['companyId'] ?? null) ?: current_company();
    $no = ($inv['billNo'] ?? '') ?: $inv['id'];
    $back = $_SERVER['HTTP_REFERER'] ?? url('invoicedetail', ['id' => $inv['id']]);
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Tax Invoice <?= h($no) ?></title>
<style><?= billing_invoice_css() ?><?= billing_print_preview_css() ?></style>
</head>
<body>
  <div class="toolbar">
    <a href="<?= h($back) ?>" data-back>&larr; Back</a>
    <span>This is an A4 preview. Use Print (Ctrl+P) or Save as PDF.</span>
    <a href="javascript:window.print()" class="print-btn" style="margin-left:auto">&#128438; Print / Save PDF</a>
  </div>
  <?= billing_invoice_sheet_html($inv, $co) ?>
  <?php if ($autoPrint): ?><script>window.addEventListener('load', function () { window.print(); });</script><?php endif; ?>
</body></html>
    <?php
    exit;
}
