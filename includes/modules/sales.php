<?php
/**
 * Sales module helpers (customers, sale orders, delivery challans, e-way bills).
 * All function names are prefixed sales_ to avoid collisions with other modules.
 */

/** First non-empty query/POST value among several accepted param names (id or the legacy STATE name). */
function sales_param(array $names, bool $post = false): string {
    foreach ($names as $n) {
        $v = $post ? post($n) : get($n);
        if ($v !== '') return $v;
    }
    return '';
}

/** Record of $coll by id, only when it belongs to the active company. */
function sales_find_scoped(string $coll, string $id): ?array {
    $r = db_find($coll, $id);
    if (!$r) return null;
    return ($r['companyId'] ?? null) === (current_company()['id'] ?? '') ? $r : null;
}

function sales_customer(?string $id): ?array {
    return $id ? db_find('customers', $id) : null;
}

function sales_num($v): float {
    return is_numeric($v) ? (float)$v : 0.0;
}

/**
 * A saleOrders or invoices record's line items: the stored `lineItems` array if present, otherwise a
 * synthesized single-line array built from the legacy flat item/hsn/drawingNo/qty/rate fields, so every
 * record saved before multi-line items existed behaves as an implicit 1-line order everywhere.
 */
function sales_line_items(array $rec): array {
    if (!empty($rec['lineItems']) && is_array($rec['lineItems'])) return array_values($rec['lineItems']);
    if (($rec['item'] ?? '') === '' && sales_num($rec['qty'] ?? 0) == 0) return [];
    return [[
        'item' => (string)($rec['item'] ?? ''),
        'hsn' => (string)($rec['hsn'] ?? ''),
        'revisionNo' => (string)($rec['revisionNo'] ?? ''),
        'drawingNo' => (string)($rec['drawingNo'] ?? ''),
        'qty' => sales_num($rec['qty'] ?? 0),
        'rate' => sales_num($rec['rate'] ?? 0),
    ]];
}

/** A Sale Order's billable line items: filters out "Customer"-type lines (raw material the customer
 *  supplies themselves for job-work), which aren't invoiced directly - they're already reflected via
 *  the invoice's own MATERIAL COST deduction (see production_so_material_cost()). Keys are preserved
 *  as the original index within sales_line_items($s), so an invoice can record exactly which line(s)
 *  (by index) it billed - see sales_so_invoiced_line_indexes() - letting a Sale Order be invoiced
 *  across more than one invoice over time instead of only ever once. */
function sales_billable_lines(array $s): array {
    return array_filter(sales_line_items($s), fn($l) => ($l['type'] ?? 'company') !== 'customer');
}

/** Which of a Sale Order's billable line indices (per sales_billable_lines(), 0-based) have already
 *  been invoiced, across every invoice raised against it so far. */
function sales_so_invoiced_line_indexes(array $so): array {
    $out = [];
    $allIndexes = null;
    foreach (db_where('invoices', 'soId', $so['id'] ?? '') as $inv) {
        if (array_key_exists('soLineIndexes', $inv)) {
            foreach ($inv['soLineIndexes'] ?? [] as $idx) $out[(int)$idx] = true;
        } else {
            // A legacy invoice, saved before per-line tracking existed. Back then an invoice could only
            // ever be raised once per Sale Order, so its mere existence meant the WHOLE order was already
            // billed - treat every one of its billable lines as invoiced rather than risk showing them as
            // available (and double-billable) again.
            if ($allIndexes === null) $allIndexes = array_keys(sales_billable_lines($so));
            foreach ($allIndexes as $idx) $out[$idx] = true;
        }
    }
    return array_keys($out);
}

/** This Sale Order's billable lines that have NOT yet been invoiced by any existing invoice - what a
 *  new "Generate Invoice" pass still has available to bill. Each line carries its original index (key
 *  'origIndex') so the form can tell the API exactly which SO line(s) a new invoice is for. */
function sales_so_remaining_lines(array $s): array {
    $invoiced = array_flip(sales_so_invoiced_line_indexes($s));
    $out = [];
    foreach (sales_billable_lines($s) as $idx => $l) {
        if (isset($invoiced[$idx])) continue;
        $l['origIndex'] = $idx;
        $out[] = $l;
    }
    return $out;
}

/** A sale order's Sale Order Bill attachments; back-compat with legacy records that only ever
 *  had a single `billCopy` object (before multi-file upload was supported). */
function sales_bill_copies(array $so): array {
    if (isset($so['billCopies']) && is_array($so['billCopies'])) return array_values($so['billCopies']);
    return !empty($so['billCopy']) ? [$so['billCopy']] : [];
}

/** Sum of qty*rate across a record's line items; uses the stored `subtotal` when present. */
function sales_subtotal(array $rec): float {
    if (isset($rec['subtotal']) && is_numeric($rec['subtotal'])) return (float)$rec['subtotal'];
    $sum = 0.0;
    foreach (sales_line_items($rec) as $l) $sum += sales_num($l['qty'] ?? 0) * sales_num($l['rate'] ?? 0);
    return $sum;
}

/** This order's grand total including GST (subtotal + CGST + SGST, both already blended per-line). */
function sales_so_grand_total(array $so): float {
    $subtotal = sales_subtotal($so);
    $gstPct = sales_num($so['cgstPct'] ?? 0) + sales_num($so['sgstPct'] ?? 0);
    return round($subtotal * (1 + $gstPct / 100), 2);
}

/** Value of this Sale Order still owed and NOT already reflected elsewhere: Grand Total, minus
 *  whatever's already been invoiced off it (that portion already shows up in the customer's
 *  Outstanding via its own invoice - see api/invoices.php), minus any Advance Received against it.
 *  Floored at 0 so a fully-invoiced or fully-advanced order never goes negative. */
function sales_so_uninvoiced_balance(array $so): float {
    $grandTotal = sales_so_grand_total($so);
    $invoicedValue = sum_by(db_where('invoices', 'soId', $so['id']), 'total');
    $advance = sales_num($so['advanceReceived'] ?? 0);
    return max(0.0, round($grandTotal - $invoicedValue - $advance, 2));
}

/** Badge for a sale order status. */
function sales_so_status_badge(array $s): string {
    $st = (string)($s['status'] ?? '');
    return '<span class="badge-pp ' . ($st === 'in-progress' ? 'badge-amber' : 'badge-green') . '">' . h(strtoupper($st)) . '</span>';
}

function sales_invoice_status_badge(array $i): string {
    $st = (string)($i['status'] ?? '');
    $cls = $st === 'paid' ? 'badge-green' : ($st === 'partial-paid' ? 'badge-amber' : 'badge-red');
    return '<span class="badge-pp ' . $cls . '">' . h(strtoupper(str_replace('-', ' ', $st))) . '</span>';
}

/** Stage tracker used on the sale order 360 page (legacy stageTrackHtml). Mirrors
 *  production_stage_track() - a job card dispatched via the Finished Goods Stock skip shortcut
 *  (jc_dispatched_via_skip(), includes/data.php) shows every earlier stage complete here too, so this
 *  page doesn't disagree with the job card detail page's own track. */
function sales_stage_track_html(array $jc): string {
    $stageNames = stages();
    $lastIdx = count($stageNames) - 1;
    $cur = (int)($jc['currentStage'] ?? 0);
    $showSkipped = jc_dispatched_via_skip($jc);
    $html = '<div class="stage-track">';
    foreach ($stageNames as $i => $s) {
        $done = (($jc['stages'][$s]['status'] ?? '') === 'done') || ($showSkipped && $i < $lastIdx);
        $dotCls = $done ? 'done' : ($i === $cur ? 'active' : '');
        $leftDone = $i > 0 && ((($jc['stages'][$stageNames[$i - 1]]['status'] ?? '') === 'done') || ($showSkipped && $i - 1 < $lastIdx));
        $rowCls = ($leftDone ? ' line-l-done' : '') . ($done ? ' line-r-done' : '');
        $dot = $done ? '<i class="fa-solid fa-check"></i>' : ($i + 1);
        $html .= '<div class="stage-col"><div class="stage-dot-row' . $rowCls . '"><div class="stage-dot ' . $dotCls . '" title="' . h($s) . '">' . $dot . '</div></div>'
              . '<div class="stage-label">' . h(explode(' ', $s)[0]) . '</div></div>';
    }
    return $html . '</div>';
}

/** Production batch mini list (legacy renderPBMiniList). */
function sales_pb_mini_list(array $list): string {
    if (!$list) return '<div class="empty-state"><i class="fa-solid fa-inbox"></i>No production batches</div>';
    $html = '';
    foreach ($list as $p) {
        $produced = 0;
        foreach (($p['entries'] ?? []) as $e) $produced += sales_num($e['qtyProduced'] ?? 0);
        $target = sales_num($p['targetQty'] ?? 0);
        $pct = $target > 0 ? min(100, (int)round($produced / $target * 100)) : 0;
        $html .= '<div class="mb-3 pb-3" style="border-bottom:1px solid var(--pp-stone-100)">'
            . '<div class="d-flex justify-content-between mb-1"><div><b style="font-size:12.8px">' . h($p['id']) . '</b> <span style="color:var(--pp-stone-500);font-size:12px">— ' . h($p['item'] ?? '') . '</span></div>'
            . '<span class="badge-pp badge-blue">' . h(indian_number($produced, 2)) . '/' . h(indian_number($target, 2)) . ' pcs</span></div>'
            . '<div class="progress" style="height:7px;border-radius:6px;background:var(--pp-stone-100)"><div class="progress-bar" style="width:' . $pct . '%;background:var(--pp-orange)"></div></div></div>';
    }
    return $html;
}

/** Payments received against a sale order (through its invoices). */
function sales_payments_for_so(string $soId): array {
    $invIds = array_map(fn($i) => $i['id'], db_where('invoices', 'soId', $soId));
    return array_values(array_filter(db_all('paymentReceipts'), fn($p) => in_array($p['invoiceId'] ?? null, $invIds, true)));
}

/** Next customer id for the active company: CU-<code>-<max+1>. */
function sales_next_customer_id(): string {
    $code = current_company()['code'] ?? 'TG';
    $max = 0;
    foreach (db_all('customers') as $c) {
        if (preg_match('/^CU-' . preg_quote($code, '/') . '-(\d+)$/', (string)$c['id'], $m)) $max = max($max, (int)$m[1]);
    }
    return 'CU-' . $code . '-' . ($max + 1);
}

/** Small "page-head" block with a back arrow link. */
function sales_back_head(string $backUrl, string $title, string $desc, string $rightHtml = ''): string {
    return '<div class="page-head"><div class="d-flex align-items-start gap-2">'
        . '<a class="icon-btn" href="' . h($backUrl) . '" title="Back" style="margin-top:2px;text-decoration:none" data-back><i class="fa-solid fa-arrow-left"></i></a>'
        . '<div><h3>' . $title . '</h3><div class="desc">' . $desc . '</div></div></div>'
        . ($rightHtml !== '' ? '<div class="page-head-right">' . $rightHtml . '</div>' : '') . '</div>';
}

/** Payment-terms / item option pools stored as app settings. */
function sales_payment_terms_options(): array {
    $o = setting_get('paymentTermsOptions', null);
    return is_array($o) && $o ? array_values($o) : ['Advance', 'Net 30', 'Net 45', 'Net 60', 'Against Delivery'];
}

function sales_customer_type_options(): array {
    $o = setting_get('customerTypeOptions', null);
    return is_array($o) && $o ? array_values($o) : ['Company', 'Individual'];
}

/** Dropdown option lists the user may add to / rename / delete in place (see pages/optionlist.php). */
function editable_option_lists(): array {
    return [
        'paymentTerms' => ['setting' => 'paymentTermsOptions', 'get' => 'sales_payment_terms_options'],
        'customerType' => ['setting' => 'customerTypeOptions', 'get' => 'sales_customer_type_options'],
        'assetShops' => ['setting' => 'assetShops', 'get' => 'stock_asset_shops'],
        'materialUnits' => ['setting' => 'materialUnitOptions', 'get' => 'stock_unit_options'],
        'loggedMachines' => ['setting' => 'loggedMachines', 'get' => 'production_logged_machines'],
        'scrapTypes' => ['setting' => 'scrapTypeOptions', 'get' => 'production_scrap_type_options'],
        'departments' => ['setting' => 'departments', 'get' => 'hrms_departments'],
    ];
}

/** HTML attributes that turn a <select> into an editable dropdown (hover edit/delete icons + add box). */
function managed_select_attrs(string $key): string {
    return 'data-manage="' . h($key) . '" data-manage-url="' . h(url('optionlist')) . '" data-csrf="' . h(csrf_token()) . '"';
}

function sales_item_options(): array {
    $names = [];
    foreach (db_scoped('components') as $c) $names[] = (string)($c['name'] ?? '');
    foreach (db_scoped('finishedInventory') as $f) $names[] = (string)($f['name'] ?? '');
    foreach (db_scoped('saleOrders') as $s) foreach (sales_line_items($s) as $l) $names[] = trim((string)($l['item'] ?? ''));
    foreach ((array)setting_get('customItemOptions', []) as $x) $names[] = (string)$x;
    $norm = fn($n) => trim(preg_replace('/\s+/', ' ', str_replace(['-', '–', '—'], ' ', strtolower($n))));
    $hidden = array_map($norm, (array)setting_get('saleItemHidden', []));
    $seen = [];
    $out = [];
    foreach ($names as $n) {
        $k = $norm($n);
        if ($k !== '' && !isset($seen[$k]) && !in_array($k, $hidden, true)) { $seen[$k] = 1; $out[] = $n; }
    }
    sort($out);
    return $out;
}

/** Comma list => trimmed non-empty parts. */
function sales_split_list(string $s): array {
    return array_values(array_filter(array_map('trim', explode(',', $s)), fn($x) => $x !== ''));
}

/** Print-document body for the sale order. Built entirely from <table>/text-align markup (no
 *  Bootstrap flex utility classes) since Dompdf doesn't support flexbox - a d-flex/justify-content-
 *  between pair just stacks and loses its right-aligned column instead of sitting side by side. */
function sales_so_print_html(array $s, ?array $cust): string {
    $lines = array_values(array_filter(sales_line_items($s), fn($l) => ($l['type'] ?? 'company') === 'company'));
    $custLines = array_values(array_filter(sales_line_items($s), fn($l) => ($l['type'] ?? 'company') === 'customer'));
    $orderAmount = sales_subtotal($s);
    $gstPct = sales_num($s['gstPct'] ?? 0) ?: 18;
    $gstAmt = round($orderAmount * $gstPct / 100);
    $orderValue = $orderAmount + $gstAmt;
    $advance = sales_num($s['advanceReceived'] ?? 0);
    $rowsHtml = '';
    foreach ($lines as $l) {
        $lineGstPct = sales_num($l['gstPct'] ?? 0);
        $lineTaxable = sales_num($l['qty'] ?? 0) * sales_num($l['rate'] ?? 0);
        $lineGstAmt = round($lineTaxable * $lineGstPct / 100, 2);
        $lineTotal = $lineTaxable + $lineGstAmt;
        $specBits = [];
        if (!empty($l['drawingNo'])) $specBits[] = 'Drawing/Spec Ref: ' . h($l['drawingNo']);
        if (!empty($l['revisionNo'])) $specBits[] = 'Rev: ' . h($l['revisionNo']);
        $specHtml = $specBits ? '<div style="font-size:11px;color:#78716c">' . implode(' &middot; ', $specBits) . '</div>' : '';
        $rowsHtml .= '<tr><td>' . h($l['item'] ?? '') . $specHtml . '</td>'
            . '<td>' . h(($l['hsn'] ?? '') !== '' ? $l['hsn'] : '-') . '</td>'
            . '<td style="text-align:right">' . h($l['qty'] ?? 0) . (!empty($l['unit']) ? ' ' . h($l['unit']) : '') . '</td>'
            . '<td style="text-align:right">' . h(inr($l['rate'] ?? 0)) . '</td>'
            . '<td style="text-align:right">' . h($lineGstPct) . '%</td>'
            . '<td style="text-align:right">' . h(inr($lineGstAmt)) . '</td>'
            . '<td style="text-align:right">' . h(inr($lineTotal)) . '</td></tr>';
    }
    $custRowsHtml = '';
    foreach ($custLines as $l) {
        $cmQty = sales_num($l['qty'] ?? 0);
        $cmCost = sales_num($l['cost'] ?? 0);
        $custRowsHtml .= '<tr><td>' . h($l['material'] ?? '') . '</td><td>' . h(($l['unit'] ?? '') ?: '-') . '</td>'
            . '<td style="text-align:right">' . h($cmQty) . '</td><td style="text-align:right">' . ($cmCost > 0 ? h(inr($cmCost)) : '-') . '</td></tr>';
    }
    $h = '<div style="text-align:right;margin-bottom:10px"><div style="font-size:16px;font-weight:700">SALE ORDER</div>'
       . '<div style="font-size:12px">SO No: ' . h($s['id']) . '</div><div style="font-size:12px">Order Date: ' . h(fmt_date($s['orderDate'] ?? '')) . '</div>'
       . (!empty($s['clientPO']) ? '<div style="font-size:12px">Client PO: ' . h($s['clientPO']) . '</div>' : '') . '</div>'
       . '<hr>'
       . '<table style="width:100%;border:0;margin-bottom:12px"><tr>'
       . '<td style="width:60%;vertical-align:top;border:0;padding:0;font-size:12.5px">'
       . '<b>Customer:</b><br>' . h($cust['name'] ?? '-') . '<br>GSTIN: ' . h(!empty($cust['gstin']) ? $cust['gstin'] : '-')
       . (!empty($cust['phone']) ? '<br>Phone: ' . h($cust['phone']) : '')
       . (!empty($cust['address']) ? '<br>' . nl2br(h($cust['address'])) : '') . '</td>'
       . '<td style="width:40%;vertical-align:top;text-align:right;border:0;padding:0;font-size:12.5px">'
       . '<b>Delivery Due:</b><br>' . h(fmt_date($s['dueDate'] ?? ''))
       . '<br><b>Status:</b> ' . h(strtoupper(($s['status'] ?? '') ?: '-')) . '</td>'
       . '</tr></table>'
       . '<table class="pp-table"><thead><tr><th>Item</th><th>HSN</th><th style="text-align:right">Qty</th><th style="text-align:right">Rate</th><th style="text-align:right">GST %</th><th style="text-align:right">GST Amt</th><th style="text-align:right">Amount</th></tr></thead><tbody>'
       . $rowsHtml . '</tbody></table>';
    if ($custRowsHtml !== '') {
        $h .= '<div style="font-weight:700;font-size:12.5px;margin-top:16px">Customer Supplied Materials <span style="font-weight:400;color:#78716c">(job-work - not billed on this order)</span></div>'
            . '<table class="pp-table" style="margin-top:6px"><thead><tr><th>Material</th><th>Unit</th><th style="text-align:right">Qty</th><th style="text-align:right">Cost / Unit</th></tr></thead><tbody>'
            . $custRowsHtml . '</tbody></table>';
    }
    $h .= '<table style="width:100%;border:0;margin-top:12px"><tr><td style="width:60%;border:0"></td><td style="width:40%;border:0;vertical-align:top">'
       . '<table style="width:100%;border:0">'
       . '<tr><td style="border:0;padding:3px 0">Subtotal</td><td style="border:0;padding:3px 0;text-align:right">' . h(inr($orderAmount)) . '</td></tr>'
       . '<tr><td style="border:0;padding:3px 0">GST (' . h($gstPct) . '%)</td><td style="border:0;padding:3px 0;text-align:right">' . h(inr($gstAmt)) . '</td></tr>'
       . '<tr style="font-weight:700;font-size:15px"><td style="border:0;padding:3px 0">Order Value</td><td style="border:0;padding:3px 0;text-align:right">' . h(inr($orderValue)) . '</td></tr>'
       . ($advance ? '<tr style="color:#16a34a"><td style="border:0;padding:3px 0">Advance Received</td><td style="border:0;padding:3px 0;text-align:right">' . h(inr($advance)) . '</td></tr>'
           . '<tr style="font-weight:700;border-top:1px solid #e5e5e5"><td style="border:0;padding:3px 0">Balance Due</td><td style="border:0;padding:3px 0;text-align:right">' . h(inr(max(0, $orderValue - $advance))) . '</td></tr>' : '')
       . '</table></td></tr></table>'
       . '<div style="font-size:12.5px;margin-top:24px"><b>Terms:</b><br>Payment Terms: ' . h(($s['paymentTerms'] ?? '') !== '' ? $s['paymentTerms'] : '-')
       . '<br>Delivery Terms: ' . h(($s['deliveryTerms'] ?? '') !== '' ? $s['deliveryTerms'] : '-')
       . (!empty($s['instructions']) ? '<br>Special Instructions:<br>' . nl2br(h($s['instructions'])) : '') . '</div>'
       . '<div style="font-size:11px;color:#8c827a;margin-top:30px">This is a system generated Sale Order from Turbo Group ERP.</div>';
    return $h;
}

/** Delivery challan document markup (legacy dcDetail). */
function sales_dc_document_html(array $d): string {
    $c = company($d['companyId'] ?? '') ?: current_company();
    $inv = !empty($d['invoiceId']) ? db_find('invoices', $d['invoiceId']) : null;
    $cust = $inv ? sales_customer($inv['customerId'] ?? '') : null;
    return '<div style="font-family:\'JetBrains Mono\',monospace;font-size:12.5px;padding:8px">'
      . '<div class="text-center mb-3"><div style="font-weight:800;font-size:17px;font-family:Inter;letter-spacing:-0.2px">' . h($c['name']) . '</div>'
      . '<div style="color:var(--pp-stone-500);font-size:12px;margin-top:2px">' . h($c['address'] ?? '') . '</div>'
      . '<div style="color:var(--pp-stone-500);font-size:12px">GSTIN: <b>' . h($c['gstin'] ?? '') . '</b> &middot; Phone: ' . h($c['phone'] ?? '') . '</div></div>'
      . '<hr style="border-top:1px solid var(--pp-stone-200);margin:14px 0">'
      . '<div class="d-flex justify-content-between mb-3" style="font-size:13px"><div>'
      . '<div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:0.3px;margin-bottom:3px">Challan Details</div>'
      . '<div><b>DC Number:</b> <span class="mono" style="font-weight:700">' . h($d['id']) . '</span></div>'
      . '<div><b>Date:</b> ' . h(fmt_date($d['date'] ?? '')) . '</div>'
      . '<div><b>Invoice Ref:</b> <span class="mono">' . h(($d['invoiceId'] ?? '') !== '' ? $d['invoiceId'] : '-') . '</span></div></div>'
      . '<div class="text-end"><div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:0.3px;margin-bottom:3px">Consignee / Customer</div>'
      . '<div style="font-weight:700;font-size:14px;color:#1C1917">' . h($cust['name'] ?? '-') . '</div>'
      . '<div style="color:var(--pp-stone-500)">GSTIN: ' . h($cust ? ($cust['gstin'] ?? '') : '-') . '</div>'
      . '<div style="color:var(--pp-stone-500)">' . h($cust['address'] ?? '') . '</div></div></div>'
      . '<table class="pp-table mt-3"><thead><tr><th>Item Description</th><th>HSN/SAC</th><th style="text-align:right">Qty</th><th style="text-align:right">Amount (₹)</th></tr></thead><tbody><tr>'
      . '<td><strong>' . h($d['item'] ?? '') . '</strong></td><td class="mono">' . h(($d['hsn'] ?? '') !== '' ? $d['hsn'] : '-') . '</td>'
      . '<td class="mono" style="text-align:right;font-weight:700">' . h($d['qty'] ?? 0) . ' pcs</td>'
      . '<td class="mono" style="text-align:right;font-weight:700">' . h(inr($d['itemAmount'] ?? 0)) . '</td></tr></tbody></table>'
      . '<div class="mt-3" style="font-size:13px"><span style="color:var(--pp-stone-500)">Vehicle No:</span> <b class="mono">' . h(($d['vehicleNo'] ?? '') !== '' ? $d['vehicleNo'] : '-') . '</b>'
      . ' &nbsp;&middot;&nbsp; <span style="color:var(--pp-stone-500)">Driver Name:</span> <b>' . h(($d['driverName'] ?? '') !== '' ? $d['driverName'] : '-') . '</b></div></div>';
}

/** Delivery Challan print layout, styled to match billing_invoice_print()'s Tally-style tax invoice
 *  (same boxed grid, same header/title/info-block structure) so the two documents read as one
 *  consistent set. No GST breakup here — tax was already charged on the referenced invoice; this
 *  document only proves physical delivery, so it adds the vehicle/driver details and a receiver
 *  acknowledgement section instead. Bypasses print_document() for the same reason billing_invoice_print()
 *  does: Tally's bordered-grid look doesn't fit the app's own rounded-card print template. Exits. */
function sales_dc_print(array $d): void {
    $co = company($d['companyId'] ?? '') ?: current_company();
    $inv = !empty($d['invoiceId']) ? db_find('invoices', $d['invoiceId']) : null;
    $cust = $inv ? sales_customer($inv['customerId'] ?? '') : null;
    $qty = $d['qty'] ?? 0;
    $amount = (float)($d['itemAmount'] ?? 0);
    $hsn = ($d['hsn'] ?? '') !== '' ? $d['hsn'] : '-';
    // State code is always a GSTIN's first 2 digits and PAN its 3rd-12th characters.
    $gstinStateCode = function (?string $g): string {
        $g = strtoupper(trim((string)$g));
        return preg_match('/^\d{2}/', $g) ? substr($g, 0, 2) : '-';
    };
    $gstinPan = function (?string $g): string {
        $g = strtoupper(trim((string)$g));
        return strlen($g) === 15 ? substr($g, 2, 10) : '-';
    };
    $coStateCode = $gstinStateCode($co['gstin'] ?? '');
    $coPan = $gstinPan($co['gstin'] ?? '');
    $custStateCode = $cust ? $gstinStateCode($cust['gstin'] ?? '') : '-';

    ob_start();
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Delivery Challan <?= h($d['id']) ?></title>
<style>
  *{box-sizing:border-box;}
  body{font-family:"DejaVu Sans",Arial,Helvetica,sans-serif;color:#000;background:#f0f0f0;margin:0;font-size:11.5px;line-height:1.35;}
  .toolbar{padding:10px 20px;border-bottom:1px solid #ddd;display:flex;gap:10px;align-items:center;background:#fff;position:sticky;top:0;z-index:10;}
  .toolbar a{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border:1px solid #ccc;border-radius:6px;color:#333;text-decoration:none;font-size:12px;font-weight:600;}
  .toolbar a.print-btn{background:#c0392b;color:#fff;border-color:#c0392b;}
  .toolbar span{color:#777;font-size:11.5px;}
  .sheet{width:100%;margin:0;background:#fff;min-height:287mm;}
  <?php // A plain table (not flexbox - Dompdf doesn't reliably render display:flex; it was collapsing
        // the logo/brand/title into stacked lines instead of sitting side by side) for the dark
        // letterhead banner. ?>
  .doc-letterhead{width:100%;border-collapse:collapse;background:#1c1c1c;border-radius:4px;margin-bottom:8px;}
  .doc-letterhead td{border:0;padding:8px 14px;color:#fff;vertical-align:middle;}
  .doc-letterhead .brand-cell{width:1%;white-space:nowrap;}
  .doc-letterhead .brand-inner{border:0;border-collapse:collapse;}
  .doc-letterhead .brand-inner td{border:0;padding:0;vertical-align:middle;}
  .doc-letterhead .sq{width:28px;height:28px;border-radius:7px;background:linear-gradient(135deg,#ff8a3d,#e8590c);text-align:center;font-size:11px;font-weight:800;color:#fff;}
  .doc-letterhead .sq img{width:28px;height:28px;object-fit:cover;}
  .doc-letterhead .brand-label{font-size:15px;font-weight:700;padding-left:8px !important;white-space:nowrap;}
  .doc-letterhead .doc-title-label{font-size:18px;font-weight:800;letter-spacing:.3px;text-align:right;}
  @media print{.doc-letterhead{-webkit-print-color-adjust:exact;print-color-adjust:exact;}}
  .box{border:1.5px solid #000;min-height:262mm;}
  .t{width:100%;border-collapse:collapse;}
  .t td,.t th{border:0.5px solid #000;padding:4px 6px;font-size:11px;vertical-align:top;}
  .t th{font-weight:700;text-align:left;background:#f0f0f0;}
  .center{text-align:center;} .right{text-align:right;} .mono{font-variant-numeric:tabular-nums;}
  .company-logo-sq{width:46px;height:46px;flex:0 0 46px;border-radius:9px;background:linear-gradient(135deg,#ff8a3d,#e8590c);display:flex;align-items:center;justify-content:center;font-size:15px;font-weight:800;color:#fff;overflow:hidden;}
  .company-logo-sq img{width:100%;height:100%;object-fit:cover;}
  .company-name{font-weight:800;font-size:17px;letter-spacing:.1px;}
  .lbl{font-size:9.5px;font-weight:700;color:#555;text-transform:uppercase;letter-spacing:.3px;}
  .section-hdr{text-align:center;font-weight:700;font-size:10.5px;background:#f0f0f0;padding:3px 6px;}
  .grand td{font-weight:800;}
  .footer-note{text-align:center;font-size:9.5px;color:#555;padding:3px 0 0;}
  @page{size:A4 portrait;margin:5mm;}
  @media print{
    html,body{margin:0;padding:0;background:#fff;}
    .toolbar{display:none;}
    .t td,.t th{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    .t th,.section-hdr{background:#f0f0f0 !important;}
    .company-logo-sq{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
  }
</style>
</head>
<body>
  <div class="toolbar">
    <a href="<?= h($_SERVER['HTTP_REFERER'] ?? url('dc')) ?>">&larr; Back</a>
    <span>This is an A4 preview. Use Print (Ctrl+P) or Save as PDF.</span>
    <a href="javascript:window.print()" class="print-btn" style="margin-left:auto">&#128438; Print / Save PDF</a>
  </div>
  <div class="sheet">
    <table class="doc-letterhead"><tr>
      <td class="brand-cell">
        <table class="brand-inner"><tr>
          <td class="sq"><?php if (!empty($co['logo'])): ?><img src="<?= h($co['logo']) ?>"><?php else: ?><?= h(strtoupper(substr((string)($co['code'] ?? 'TG'), 0, 2))) ?><?php endif; ?></td>
          <td class="brand-label"><?= h($co['name'] ?? 'Turbo Group ERP') ?></td>
        </tr></table>
      </td>
      <td class="doc-title-label">Delivery Challan</td>
    </tr></table>
    <div class="box">
      <!-- Company header — logo + name/address centered -->
      <table class="t hdr-table" style="border-top:0.5px solid #000">
        <tr>
          <td style="text-align:center;padding:10px 8px;border:none">
            <?php if (!empty($co['address'])): ?><div><?= nl2br(h($co['address'])) ?></div><?php endif; ?>
            <?php $contactBits = array_filter([!empty($co['phone']) ? 'Ph: '.$co['phone'] : '', !empty($co['email']) ? 'E-mail: '.$co['email'] : '']); ?>
            <?php if ($contactBits): ?><div style="color:#444;margin-top:2px"><?= h(implode('  &middot;  ', $contactBits)) ?></div><?php endif; ?>
          </td>
        </tr>
      </table>
      <!-- GSTIN / State Code / PAN -->
      <table class="t" style="border-top:none">
        <tr>
          <td style="width:14%;border-left:none"><span class="lbl">GSTIN</span></td>
          <td style="width:36%"><b class="mono"><?= h(($co['gstin'] ?? '') !== '' ? $co['gstin'] : '-') ?></b></td>
          <td style="width:14%"><span class="lbl">State Code</span></td>
          <td style="width:12%"><b><?= h($coStateCode) ?></b></td>
          <td style="width:12%"><span class="lbl">PAN</span></td>
          <td style="width:12%;border-right:none"><b class="mono"><?= h($coPan) ?></b></td>
        </tr>
      </table>
      <!-- Receiver details / DC metadata -->
      <table class="t meta-table" style="border-top:none;table-layout:fixed">
        <tr>
          <td colspan="2" class="section-hdr" style="border-left:none">Details of receiver (Shipped To)</td>
          <td style="width:16%;border-left:none"><span class="lbl">DC No</span></td>
          <td colspan="2" style="border-right:none"><b class="mono"><?= h($d['id']) ?></b></td>
        </tr>
        <tr>
          <td style="width:16%;border-left:none"><span class="lbl">Name</span></td>
          <td colspan="2"><b><?= h($cust['name'] ?? '-') ?></b></td>
          <td style="width:16%"><span class="lbl">DC date</span></td>
          <td style="border-right:none"><?= h(fmt_date($d['date'] ?? '')) ?></td>
        </tr>
        <tr>
          <td style="border-left:none;vertical-align:top"><span class="lbl">Address</span></td>
          <td colspan="2" style="vertical-align:top"><?= !empty($cust['address']) ? nl2br(h($cust['address'])) : '-' ?></td>
          <td><span class="lbl">Reference no</span></td>
          <td style="border-right:none">-</td>
        </tr>
        <tr>
          <td style="border-left:none"><span class="lbl">State</span></td>
          <td colspan="2"><?= h(($cust['state'] ?? '') !== '' ? $cust['state'] : '-') ?></td>
          <td><span class="lbl">Mode of Transport</span></td>
          <td style="border-right:none">Road</td>
        </tr>
        <tr>
          <td style="border-left:none"><span class="lbl">GSTIN</span></td>
          <td colspan="2"><?= h(($cust['gstin'] ?? '') !== '' ? $cust['gstin'] : '-') ?></td>
          <td><span class="lbl">Vehicle no</span></td>
          <td style="border-right:none" class="mono"><?= h(($d['vehicleNo'] ?? '') !== '' ? $d['vehicleNo'] : '-') ?></td>
        </tr>
        <tr>
          <td style="border-left:none;border-bottom:none"><span class="lbl">State Code</span></td>
          <td colspan="2" style="border-bottom:none"><?= h($custStateCode) ?></td>
          <td style="border-bottom:none"><span class="lbl">Place of supply</span></td>
          <td style="border-right:none;border-bottom:none"><?= h(($cust['state'] ?? '') !== '' ? $cust['state'] : '-') ?></td>
        </tr>
      </table>
      <table class="t" style="border-top:none">
        <tr><td style="border-left:none;border-right:none"><span class="lbl">Nature of Processing Required</span></td></tr>
      </table>
      <!-- Items table -->
      <table class="t items-table" style="border-top:none">
        <thead><tr>
          <th style="width:6%">S.No</th>
          <th style="width:10%">Code</th>
          <th>Description of Goods</th>
          <th style="width:12%">HSN</th>
          <th class="right" style="width:9%">Qty</th>
          <th class="right" style="width:9%">Rate</th>
          <th style="width:8%">Per</th>
          <th class="right" style="width:14%">Amount</th>
        </tr></thead>
        <tbody>
          <tr>
            <td class="center">1</td>
            <td class="center">-</td>
            <td><?= h($d['item'] ?? '') ?></td>
            <td class="mono"><?= h($hsn) ?></td>
            <td class="right mono"><?= h($qty) ?></td>
            <td class="right mono">-</td>
            <td class="center">Nos</td>
            <td class="right mono"><?= h(indian_number($amount)) ?></td>
          </tr>
          <!-- Total row -->
          <tr style="border-top:0.5px solid #000">
            <td colspan="6" style="border-left:none;border-bottom:none"></td>
            <td class="right" style="border-bottom:none"><b>Total</b></td>
            <td class="right mono" style="border-bottom:none"><b><?= h(indian_number($amount)) ?></b></td>
          </tr>
        </tbody>
      </table>
      <!-- Remarks / Place / Date -->
      <table class="t" style="border-top:none">
        <tr>
          <td style="width:60%;border-left:none;vertical-align:top">
            <span class="lbl">Remarks</span>
            <?php if (!empty($d['invoiceId'])): ?><div style="margin-top:2px;font-size:10px;color:#333">Against Invoice: <span class="mono"><?= h(($inv['billNo'] ?? '') ?: $d['invoiceId']) ?></span></div><?php endif; ?>
          </td>
          <td style="width:40%;border-right:none;vertical-align:top" class="right">
            <div style="font-size:10.5px">for <b><?= h($co['name'] ?? '') ?></b></div>
            <div style="height:36px"></div>
            <div style="font-size:10.5px">signature of supplier/manufacturer/Authorised Signatory</div>
          </td>
        </tr>
        <tr>
          <td style="border-left:none;border-bottom:none"><span class="lbl">Place</span><br><?= h($co['city'] ?? ($co['state'] ?? '-')) ?></td>
          <td style="border-right:none;border-bottom:none" class="right"><span class="lbl">Date</span><br><?= h(fmt_date($d['date'] ?? '')) ?></td>
        </tr>
      </table>
      <!-- Processing factory acknowledgement -->
      <table class="t" style="border-top:none">
        <tr><td class="section-hdr" style="border-left:none;border-right:none">To be filled by the processing factory in Original and Duplicate Challans</td></tr>
      </table>
      <table class="t" style="border-top:none;table-layout:fixed">
        <tr>
          <td style="width:4%;border-left:none">1</td>
          <td style="width:16%">Date &amp; Time of receipt</td>
          <?php for ($i = 0; $i < 10; $i++): ?><td style="width:8%;<?= $i === 9 ? 'border-right:none' : '' ?>">&nbsp;</td><?php endfor; ?>
        </tr>
        <tr><td style="border-left:none">2</td><td colspan="11">Quantity Despatched (Nos / Weight / Meter) and entered in account</td></tr>
        <tr><td style="border-left:none">3</td><td colspan="11">Nature of Processing / manufacturing done</td></tr>
        <tr><td style="border-left:none">4</td><td colspan="11">Quantity of waste material returned to the Parent factory</td></tr>
        <tr><td style="border-left:none;border-right:none">5</td><td colspan="11" style="border-right:none">Value / Amount cleared in the job work / processing</td></tr>
      </table>
      <table class="t" style="border-top:none">
        <tr>
          <td style="border-left:none;border-right:none;border-top:none;border-bottom:none;font-size:10px;color:#333">Certified that we have received the goods under this challan and the same has been entered in the account book.</td>
        </tr>
      </table>
      <table class="t" style="border-top:none">
        <tr>
          <td style="border-left:none;border-right:none;border-top:none;border-bottom:none;height:70mm;vertical-align:bottom">
            <table style="width:100%;border:0;font-size:10.5px"><tr>
              <td style="border:0;padding:0;vertical-align:bottom">Name &amp; Address of the Factory<br>Date :</td>
              <td style="border:0;padding:0;vertical-align:bottom;text-align:right">Signature of the processor<br>with seal</td>
            </tr></table>
          </td>
        </tr>
      </table>
    </div>
    <div class="footer-note">This is a Computer Generated Delivery Challan</div>
  </div>
</body></html>
    <?php
    pdf_stream('Delivery Challan ' . $d['id'], ob_get_clean());
}

/** Next sale order id for the active company: SO-<code>-<max existing number + 1> (first is 1001). */
function sales_next_so_id(): string {
    $code = current_company()['code'] ?? 'TG';
    $max = 1000;
    foreach (db_all('saleOrders') as $s) {
        if (preg_match('/^SO-' . preg_quote($code, '/') . '-(\d+)$/', (string)$s['id'], $m)) $max = max($max, (int)$m[1]);
    }
    return 'SO-' . $code . '-' . ($max + 1);
}

/** Records that block deleting a customer (the DB would cascade-delete SOs/components; invoices/payments would be orphaned). */
function sales_customer_deps(string $custId): array {
    $out = [];
    foreach (['saleOrders' => 'sale order(s)', 'invoices' => 'invoice(s)', 'paymentReceipts' => 'payment(s)', 'components' => 'component(s)'] as $coll => $label) {
        $n = count(db_where($coll, 'customerId', $custId));
        if ($n) $out[] = $n . ' ' . $label;
    }
    return $out;
}

/** Records linked to a sale order (no FK, so they would be left dangling). */
function sales_so_deps(string $soId): array {
    $out = [];
    foreach (['invoices' => 'invoice(s)', 'jobCards' => 'job card(s)', 'plasticBatches' => 'production batch(es)', 'materialSupplies' => 'material supply entry/entries'] as $coll => $label) {
        $n = count(db_where($coll, 'soId', $soId));
        if ($n) $out[] = $n . ' ' . $label;
    }
    return $out;
}

/** Validates an optional Y-m-d date string. */
function sales_valid_date(string $d): bool {
    if ($d === '') return true;
    $x = DateTime::createFromFormat('Y-m-d', $d);
    return $x && $x->format('Y-m-d') === $d;
}

/** Numeric field check: returns error text or null. Empty string counts as valid (caller applies default). */
function sales_check_num(string $raw, string $label, float $min, float $max): ?string {
    if ($raw === '') return null;
    if (!is_numeric($raw)) return $label . ' must be a number';
    $n = (float)$raw;
    if ($n < $min) return $label . ' must be ' . ($min == 0 ? 'zero or more' : 'at least ' . $min);
    if ($n > $max) return $label . ' must be at most ' . ($max >= 1000000 ? number_format($max, 0, '.', '') : $max);
    return null;
}

/** First "too long" error among [label => [value, max]] pairs. */
function sales_check_lengths(array $fields): ?string {
    foreach ($fields as $label => [$val, $max]) {
        if (mb_strlen((string)$val) > $max) return $label . ' must be at most ' . $max . ' characters';
    }
    return null;
}
