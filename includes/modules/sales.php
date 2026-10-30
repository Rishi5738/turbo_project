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

/** Stage tracker used on the sale order 360 page (legacy stageTrackHtml). */
function sales_stage_track_html(array $jc): string {
    $stageNames = stages();
    $cur = (int)($jc['currentStage'] ?? 0);
    $html = '<div class="stage-track">';
    foreach ($stageNames as $i => $s) {
        $done = (($jc['stages'][$s]['status'] ?? '') === 'done');
        $dotCls = $done ? 'done' : ($i === $cur ? 'active' : '');
        $leftDone = $i > 0 && (($jc['stages'][$stageNames[$i - 1]]['status'] ?? '') === 'done');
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
      . '<div style="font-weight:700;font-size:14px;color:var(--pp-stone-800)">' . h($cust['name'] ?? '-') . '</div>'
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
  .sheet{width:100%;margin:0;background:#fff;}
  .doc-title{text-align:center;font-weight:800;font-size:13px;letter-spacing:1.5px;padding:3px 8px;}
  .box{border:1px solid #000;}
  .t{width:100%;border-collapse:collapse;}
  .t td,.t th{border:0.5px solid #000;padding:4px 6px;font-size:11px;vertical-align:top;}
  .t th{font-weight:700;text-align:left;background:#f0f0f0;}
  .center{text-align:center;} .right{text-align:right;} .mono{font-variant-numeric:tabular-nums;}
  .company-name{font-weight:800;font-size:15px;letter-spacing:.1px;}
  .lbl{font-size:9.5px;font-weight:700;color:#555;text-transform:uppercase;letter-spacing:.3px;}
  .grand td{font-weight:800;}
  .footer-note{text-align:center;font-size:9.5px;color:#555;padding:3px 0 0;}
  @page{size:A4 portrait;margin:8mm;}
  @media print{
    html,body{margin:0;padding:0;background:#fff;}
    .toolbar{display:none;}
    .t td,.t th{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
    .t th{background:#f0f0f0 !important;}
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
    <div class="doc-title">DELIVERY CHALLAN</div>
    <div class="box">
      <!-- Company header — centered -->
      <table class="t hdr-table">
        <tr>
          <td style="text-align:center;padding:10px 8px;border:none">
            <div class="company-name"><?= h($co['name'] ?? '') ?></div>
            <?php if (!empty($co['address'])): ?><div style="margin-top:2px"><?= nl2br(h($co['address'])) ?></div><?php endif; ?>
            <?php if (!empty($co['gstin'])): ?><div style="margin-top:3px">GSTIN/UIN: <b><?= h($co['gstin']) ?></b></div><?php endif; ?>
            <?php $contactBits = array_filter([!empty($co['phone']) ? 'Phone: '.$co['phone'] : '', !empty($co['email']) ? 'Email: '.$co['email'] : '']); ?>
            <?php if ($contactBits): ?><div style="color:#444;margin-top:2px"><?= h(implode('  |  ', $contactBits)) ?></div><?php endif; ?>
          </td>
        </tr>
      </table>
      <!-- DC No / Date / Consignee -->
      <table class="t meta-table" style="border-top:0.5px solid #000">
        <tr>
          <td style="width:50%;border-left:none">
            <div><span class="lbl">Delivery Challan No.</span><br><b class="mono" style="font-size:12px"><?= h($d['id']) ?></b></div>
            <div style="margin-top:5px"><span class="lbl">Dated</span><br><b><?= h(fmt_date($d['date'] ?? '')) ?></b></div>
            <?php if (!empty($d['invoiceId'])): ?>
            <div style="margin-top:5px"><span class="lbl">Against Invoice No.</span><br><span class="mono"><?= h(($inv['billNo'] ?? '') ?: $d['invoiceId']) ?></span></div>
            <?php endif; ?>
          </td>
          <td style="width:50%;border-right:none">
            <span class="lbl">Consignee (Ship To)</span>
            <div style="font-weight:700;font-size:12px;margin-top:2px"><?= h($cust['name'] ?? '-') ?></div>
            <?php if (!empty($cust['address'])): ?><div style="margin-top:2px"><?= nl2br(h($cust['address'])) ?></div><?php endif; ?>
            <?php if (!empty($cust['gstin'])): ?><div style="margin-top:3px">GSTIN/UIN: <b><?= h($cust['gstin']) ?></b></div><?php endif; ?>
          </td>
        </tr>
      </table>
      <!-- Items table — grows to fill space; spacer row expands -->
      <table class="t items-table" style="border-top:none">
        <thead><tr>
          <th style="width:5%">Sl<br>No</th>
          <th>Description of Goods</th>
          <th style="width:13%">HSN/SAC</th>
          <th class="right" style="width:10%">Qty</th>
          <th class="right" style="width:15%">Amount (₹)</th>
        </tr></thead>
        <tbody>
          <tr>
            <td class="center">1</td>
            <td><?= h($d['item'] ?? '') ?></td>
            <td class="mono"><?= h($hsn) ?></td>
            <td class="right mono"><?= h($qty) ?></td>
            <td class="right mono"><?= h(indian_number($amount)) ?></td>
          </tr>
          <!-- Total row -->
          <tr style="border-top:0.5px solid #000">
            <td colspan="3" style="border-left:none;border-bottom:none"></td>
            <td class="right" style="border-bottom:none"><b>Total</b></td>
            <td class="right mono" style="border-bottom:none"><b>₹ <?= h(indian_number($amount)) ?></b></td>
          </tr>
        </tbody>
      </table>
      <!-- Vehicle / Driver -->
      <table class="t" style="border-top:none">
        <tr>
          <td style="width:50%;border-left:none">
            <span class="lbl">Vehicle No.</span><br><b class="mono"><?= h(($d['vehicleNo'] ?? '') !== '' ? $d['vehicleNo'] : '-') ?></b>
          </td>
          <td style="width:50%;border-right:none">
            <span class="lbl">Driver Name</span><br><b><?= h(($d['driverName'] ?? '') !== '' ? $d['driverName'] : '-') ?></b>
          </td>
        </tr>
      </table>
      <!-- Declaration + Signature -->
      <table class="t" style="border-top:none">
        <tr>
          <td style="width:58%;border-left:none;border-bottom:none;padding:5px 6px;vertical-align:top">
            <div class="lbl">Declaration</div>
            <div style="font-size:10px;margin-top:2px;color:#333">Goods once dispatched are subject to the terms of the referenced invoice. Certified that the above particulars are true and correct.</div>
          </td>
          <td style="width:42%;border-right:none;border-bottom:none;padding:5px 6px;vertical-align:top" class="right">
            <div style="font-size:10.5px">for <b><?= h($co['name'] ?? '') ?></b></div>
            <div style="height:45px"></div>
            <div style="font-size:10.5px">Authorised Signatory</div>
          </td>
        </tr>
        <tr>
          <td colspan="2" style="border-left:none;border-right:none;border-bottom:none;padding:5px 6px">
            <div class="lbl">Received the above goods in good condition</div>
            <div style="height:40px"></div>
            <div style="display:flex;justify-content:space-between;font-size:10.5px;color:#333">
              <span>Receiver's Signature &amp; Seal</span>
              <span>Date: _______________</span>
            </div>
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
