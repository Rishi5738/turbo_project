<?php
/** Shared helpers for the HRMS module (employees, attendance, advances, shifts, salary). */
require_once __DIR__ . '/billing.php'; // billing_invoice_css()/billing_lbl_row()/billing_amount_in_words() reused by the Salary Slip print layout

/** JS-style `Number(x) || $default` for a POST field (0 / empty / non-numeric => default). */
function hrms_num(string $key, float $default): float {
    $v = post_num($key, 0);
    return $v != 0 ? $v : $default;
}

/** Employee of the active company or null. */
function hrms_emp(?string $id): ?array {
    $e = db_find('employees', $id);
    return ($e && ($e['companyId'] ?? '') === current_company()['id']) ? $e : null;
}

/** Any employee (all companies) by id, like legacy getEmp(). */
function hrms_emp_any(?string $id): ?array {
    return db_find('employees', $id);
}

function hrms_shift(?string $id): ?array {
    return db_find('shiftPatterns', $id);
}

function hrms_departments(): array {
    $d = setting_get('departments');
    return is_array($d) && $d ? $d : ['Production', 'Quality', 'Stores', 'Accounts', 'HR', 'Admin', 'Dispatch', 'Maintenance'];
}

/** CSV + PDF buttons as GET forms (keep the .btn-soft look and id-based hover colours). */
function hrms_export_buttons(string $idPrefix): string {
    $keep = '';
    foreach ($_GET as $k => $v) {
        if ($k === 'export' || is_array($v)) continue;
        $keep .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    $out = '';
    foreach ([['Csv', 'csv', 'CSV', 'green'], ['Pdf', 'print', 'PDF', 'red']] as [$suffix, $val, $label, $col]) {
        $out .= '<form method="get" style="display:contents">' . $keep . '<input type="hidden" name="export" value="' . $val . '">'
              . '<button class="btn-soft" id="' . h($idPrefix . $suffix) . '"><i class="fa-solid fa-download me-1" style="color:var(--pp-' . $col . ')"></i>' . $label . '</button></form>';
    }
    return $out;
}

/** The Salary Slip A4 print document - built in the same bordered-letterhead "tax invoice" style as
 *  billing_invoice_sheet_html() (see includes/modules/billing.php), so every printable document in the
 *  app shares one visual language. Used for both the forced PDF download (hrms_salary_slip_print())
 *  and could be reused for an on-screen preview later. */
function hrms_salary_slip_sheet_html(array $s, array $e, ?array $sh, array $co, int $fillerHeight = 430, bool $compact = false): string {
    $sig1 = $compact ? 40 : 55;
    $sig2 = $compact ? 32 : 44;
    $gross = (float)($s['basic'] ?? 0) + (float)($s['otAmount'] ?? 0);
    $totalDeductions = (float)($s['deductions'] ?? 0) + (float)($s['advanceDeducted'] ?? 0);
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
      <div class="doc-title-label">Salary Slip</div>
      <div class="doc-copy-mark"><?= h($s['month'] ?? '') ?></div>
    </td>
  </tr></table>

  <div class="invoice-box">
    <table class="grid-table hdr-grid">
      <tr>
        <td style="width:50%;vertical-align:top;padding:0;" class="cell-border-r">
          <div class="hdr-sec seller-sec">
            <div class="comp-name"><?= h($co['name'] ?? '') ?></div>
            <?php if (!empty($co['address'])): ?><div class="comp-addr"><?= nl2br(h($co['address'])) ?></div><?php endif; ?>
            <?php if (!empty($co['phone']) || !empty($co['email'])): ?><div class="comp-addr"><?= h(trim(($co['phone'] ?? '') . (($co['phone'] ?? '') && ($co['email'] ?? '') ? ' · ' : '') . ($co['email'] ?? ''))) ?></div><?php endif; ?>
            <?php if (!empty($co['gstin'])): ?><div class="comp-gst">GSTIN: <?= h($co['gstin']) ?></div><?php endif; ?>
          </div>
          <div class="hdr-sec ship-sec cell-border-t">
            <div class="sec-tag">Employee</div>
            <div class="party-name"><?= h($e['name'] ?? '-') ?></div>
            <?= billing_lbl_row('Emp ID', h($e['id'] ?? '-')) ?>
            <?= billing_lbl_row('Designation', h($e['designation'] ?? '-')) ?>
            <?= billing_lbl_row('Department', h($e['dept'] ?? '-')) ?>
            <?= billing_lbl_row('Shift', h($sh ? $sh['name'] : '-')) ?>
          </div>
        </td>
        <td style="width:50%;vertical-align:top;padding:0;">
          <table class="grid-table meta-grid">
            <tr>
              <td style="width:50%;" class="cell-border-r cell-border-b">
                <div class="m-lbl">Slip No.</div>
                <div class="m-val mono bold"><?= h($s['id'] ?? '-') ?></div>
              </td>
              <td style="width:50%;" class="cell-border-b">
                <div class="m-lbl">Salary Month</div>
                <div class="m-val bold"><?= h($s['month'] ?? '-') ?></div>
              </td>
            </tr>
            <tr>
              <td class="cell-border-r cell-border-b">
                <div class="m-lbl">Bank A/C</div>
                <div class="m-val mono"><?= h(($e['bankAccountNo'] ?? '') ?: '-') ?></div>
              </td>
              <td class="cell-border-b">
                <div class="m-lbl">Generated</div>
                <div class="m-val bold"><?= h(fmt_date($s['generatedDate'] ?? '')) ?></div>
              </td>
            </tr>
            <tr>
              <td class="cell-border-r cell-border-b">
                <div class="m-lbl">Present / Absent Days</div>
                <div class="m-val mono bold"><?= h(($s['presentDays'] ?? '-') . ' / ' . ($s['absentDays'] ?? '-')) ?></div>
              </td>
              <td class="cell-border-b">
                <div class="m-lbl">OT Hours</div>
                <div class="m-val mono bold"><?= h(($s['otHours'] ?? 0) . ' hrs') ?></div>
              </td>
            </tr>
          </table>
        </td>
      </tr>
    </table>

    <!-- Earnings | Deductions: the standard two-column payslip breakdown (each side with its own
         subtotal) instead of one stacked list with a blank ruled gap underneath it - real content
         fills the page, not empty space. -->
    <table class="grid-table pay-table cell-border-t cell-border-b">
      <thead>
        <tr>
          <th style="width:35%;text-align:left;">Earnings</th>
          <th style="width:15%;text-align:right;">Amount</th>
          <th style="width:35%;text-align:left;" class="cell-border-l">Deductions</th>
          <th style="width:15%;text-align:right;">Amount</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td>Basic Salary (pro-rated)</td>
          <td class="right mono"><?= h(inr($s['basic'] ?? 0)) ?></td>
          <td class="cell-border-l">Deductions</td>
          <td class="right mono" style="color:#b91c1c">-<?= h(inr($s['deductions'] ?? 0)) ?></td>
        </tr>
        <tr>
          <td>Overtime (OT) Amount</td>
          <td class="right mono" style="color:#b45309"><?= h(inr($s['otAmount'] ?? 0)) ?></td>
          <td class="cell-border-l">Advance Deducted</td>
          <td class="right mono" style="color:#b91c1c">-<?= h(inr($s['advanceDeducted'] ?? 0)) ?></td>
        </tr>
        <!-- Filler: a modest ruled gap (the two-column layout + roomy row padding already fill most of
             the page on their own, so this only has to make up the small remainder) measured via Dompdf
             (see billing_invoice_sheet_html()'s own filler comment) so Net Pay/words/Status/signatures
             still land at the very end of the page without a large empty band above them. -->
        <tr class="pay-filler-row"><td style="height:<?= $fillerHeight ?>px"></td><td></td><td class="cell-border-l"></td><td></td></tr>
        <tr class="pay-total-row">
          <td class="bold">Gross Earnings</td>
          <td class="right mono bold"><?= h(inr($gross)) ?></td>
          <td class="bold cell-border-l">Total Deductions</td>
          <td class="right mono bold">-<?= h(inr($totalDeductions)) ?></td>
        </tr>
      </tbody>
    </table>

    <!-- Net Pay bar: pulled out of the table and given the company's own orange brand gradient (same
         as the letterhead logo tile) so the one figure that matters most reads at a glance. -->
    <table class="net-pay-bar"><tr>
      <td>NET PAY</td>
      <td class="right">₹ <?= h(number_format((float)($s['netPay'] ?? 0), 2)) ?></td>
    </tr></table>

    <div class="tax-decl-sec cell-border-b" style="padding:8px;margin-top:10px;">
      <div style="font-size:11px;">
        Amount (in words) &nbsp;:&nbsp; <strong><?= h(billing_amount_in_words((float)($s['netPay'] ?? 0))) ?></strong>
      </div>
      <div style="font-size:11px;margin-top:6px;">
        Status: <strong><?= h(strtoupper($s['status'] ?? 'paid')) ?></strong>
      </div>
    </div>

    <table class="grid-table sig-grid">
      <tr>
        <td style="width:50%;vertical-align:top;padding:8px 8px;min-height:75px;" class="cell-border-r">
          <div class="bold" style="font-size:10.5px;">Employee Signature</div>
          <div style="height:<?= $sig1 ?>px;"></div>
        </td>
        <td style="width:50%;vertical-align:top;padding:8px 8px;min-height:75px;text-align:right;">
          <div class="bold" style="font-size:11px;">for <?= h($co['name'] ?? '') ?></div>
          <div style="height:<?= $sig2 ?>px;"></div>
          <div style="font-size:10px;color:#000;">Authorised Signatory</div>
        </td>
      </tr>
    </table>
  </div>

  <div class="comp-gen-footer">This is a Computer Generated Salary Slip</div>
</div>
    <?php
    return ob_get_clean();
}

/** Extra CSS specific to the Salary Slip sheet (on top of billing_invoice_css(), which already
 *  carries the shared letterhead/grid-table/invoice-box rules used by every bordered print document). */
function hrms_salary_slip_css(): string {
    return '
  .pay-table th{background:#fff7ed;color:#9a3412;font-size:9.5px;font-weight:800;padding:6px 8px;border-bottom:2px solid #e8590c;text-transform:uppercase;letter-spacing:.3px;}
  .pay-table td{padding:7px 8px;font-size:10.5px;}
  .pay-table tr.pay-total-row td{border-top:1.5px solid #000;font-weight:800;padding-top:9px;padding-bottom:9px;}
  .pay-table tr.pay-filler-row td{padding:0;}
  .net-pay-bar{width:100%;border-collapse:collapse;background:linear-gradient(135deg,#ff8a3d,#e8590c);margin-top:10px;border-radius:4px;}
  .net-pay-bar td{color:#fff;font-weight:800;padding:11px 16px;font-size:14px;border:none;}
  @media print{.net-pay-bar{-webkit-print-color-adjust:exact;print-color-adjust:exact;}}
';
}

/** Salary Slip print layout - single slip, downloaded as a real PDF (same bordered "tax invoice" look
 *  as billing_invoice_print()). Exits. */
function hrms_salary_slip_print(array $s, array $e, ?array $sh, array $co): void {
    $title = 'Salary Slip - ' . ($e['name'] ?? '') . ' - ' . ($s['month'] ?? '');
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>' . h($title) . '</title>'
        . '<style>' . billing_invoice_css() . hrms_salary_slip_css() . '</style></head><body>' . hrms_salary_slip_sheet_html($s, $e, $sh, $co) . '</body></html>';
    pdf_stream($title, $html);
}

/** Salary Slip print PREVIEW — opened as an HTML page (Back link + "Print / Save PDF" button
 *  triggering the native print dialog), not downloaded - same pattern as
 *  billing_invoice_print_preview(). Exits. */
function hrms_salary_slip_print_preview(array $s, array $e, ?array $sh, array $co, bool $autoPrint = true): void {
    $title = 'Salary Slip - ' . ($e['name'] ?? '') . ' - ' . ($s['month'] ?? '');
    $back = $_SERVER['HTTP_REFERER'] ?? url('salary');
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title><?= h($title) ?></title>
<style><?= billing_invoice_css() ?><?= hrms_salary_slip_css() ?><?= billing_print_preview_css() ?></style>
</head>
<body>
  <div class="toolbar">
    <a href="<?= h($back) ?>" data-back>&larr; Back</a>
    <span>This is an A4 preview. Use Print (Ctrl+P) or Save as PDF.</span>
    <a href="javascript:window.print()" class="print-btn" style="margin-left:auto">&#128438; Print / Save PDF</a>
  </div>
  <?= hrms_salary_slip_sheet_html($s, $e, $sh, $co) ?>
  <?php if ($autoPrint): ?><script>window.addEventListener('load', function () { window.print(); });</script><?php endif; ?>
</body></html>
    <?php
    exit;
}

/** Markup for one A4 page carrying up to 2 Salary Slips, stacked one above the other (half the sheet
 *  each, with a cut-line between them) - the standard "2 payslips per printed sheet" layout. Each half
 *  is built from only that one slip's own $s/$e/$sh/$co, so the two never share or mix figures; a
 *  compact filler height (not the 430px used for a single full-page slip) keeps both halves within one
 *  physical page instead of spilling the second slip onto its own page. $pair has 1 or 2 rows (an odd
 *  slip out leaves the bottom half of its sheet blank, not a stray page of its own). */
function hrms_salary_slips_pair_html(array $pair): string {
    $html = '<div class="slip-pair-page"><div class="slip-pair-vcenter">';
    foreach ($pair as $i => $row) {
        $html .= '<div class="slip-pair-half' . ($i === 1 ? ' slip-pair-half-2' : '') . '">'
            . hrms_salary_slip_sheet_html($row['s'], $row['e'], $row['sh'], $row['co'], 0, true)
            . '</div>';
        if ($i === 0 && count($pair) > 1) $html .= '<div class="slip-pair-cut"><span>&#9986;&nbsp; cut here</span></div>';
    }
    return $html . '</div></div>';
}

/** CSS for hrms_salary_slips_pair_html()'s 2-per-sheet layout. Each .slip-pair-page is one physical A4
 *  page (page-break-after:always, reset on the last one); the .sheet halves inside it must NOT also
 *  carry billing_invoice_css()'s own page-break-after:always (that would force each slip onto its own
 *  page again) - overridden back to auto here, scoped to just this container so the normal single-slip
 *  print functions are unaffected. The rest trims paddings/margins that the full-page single-slip
 *  layout can afford but two-to-a-sheet can't - real size reductions (not a visual transform:scale,
 *  which only changes how a box paints, not the height it reserves in the page's flow/pagination). */
function hrms_salary_slips_pair_css(): string {
    return '
  .slip-pair-page{page-break-after:always;display:table;width:100%;height:281mm;}
  .slip-pair-page:last-child{page-break-after:auto;}
  .slip-pair-vcenter{display:table-cell;vertical-align:middle;}
  .slip-pair-page .sheet{page-break-after:auto;}
  .slip-pair-half .sheet{min-height:0 !important;width:auto !important;max-width:none !important;margin:0 !important;padding:0 !important;box-shadow:none !important;}
  .slip-pair-cut{text-align:center;font-size:9px;color:#888;border-top:1px dashed #999;margin:3mm 0;padding-top:2px;}
  .slip-pair-half .doc-letterhead td{padding:4px 10px;}
  .slip-pair-half .hdr-sec{padding:2px 5px;}
  .slip-pair-half .pay-table td{padding:3px 8px;}
  .slip-pair-half .pay-table th{padding:3px 8px;}
  .slip-pair-half .net-pay-bar td{padding:5px 14px;font-size:12px;}
  .slip-pair-half .tax-decl-sec{padding:4px 8px !important;margin-top:4px !important;}
  .slip-pair-half .sig-grid td{padding:3px 6px;min-height:0 !important;}
  .slip-pair-half .comp-gen-footer{padding-top:2px;}
';
}

/** Several Salary Slips downloaded as ONE real PDF, 2 slips per A4 sheet (hrms_salary_slips_pair_html())
 *  - not merged/summed together, each half is built from only that one slip's own $s/$e/$sh/$co, so one
 *  employee's figures never leak onto another's. $slips is a list of
 *  ['s' => slip, 'e' => employee, 'sh' => shift|null, 'co' => company]. Exits. */
function hrms_salary_slips_print(array $slips): void {
    $title = count($slips) === 1
        ? 'Salary Slip - ' . ($slips[0]['e']['name'] ?? '') . ' - ' . ($slips[0]['s']['month'] ?? '')
        : 'Salary Slips (' . count($slips) . ')';
    $body = implode('', array_map('hrms_salary_slips_pair_html', array_chunk($slips, 2)));
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>' . h($title) . '</title>'
        . '<style>' . billing_invoice_css() . hrms_salary_slip_css() . hrms_salary_slips_pair_css() . '</style></head><body>' . $body . '</body></html>';
    pdf_stream($title, $html);
}

/** Same 2-slips-per-sheet layout as hrms_salary_slips_print(), but opened as an HTML print PREVIEW
 *  (Back link + "Print / Save PDF" button), not downloaded - same pattern as
 *  hrms_salary_slip_print_preview(). Exits. */
function hrms_salary_slips_print_preview(array $slips, bool $autoPrint = true): void {
    $title = count($slips) === 1
        ? 'Salary Slip - ' . ($slips[0]['e']['name'] ?? '') . ' - ' . ($slips[0]['s']['month'] ?? '')
        : 'Salary Slips (' . count($slips) . ')';
    $back = $_SERVER['HTTP_REFERER'] ?? url('salary');
    $pageCount = (int)ceil(count($slips) / 2);
    ?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title><?= h($title) ?></title>
<style><?= billing_invoice_css() ?><?= hrms_salary_slip_css() ?><?= billing_print_preview_css() ?><?= hrms_salary_slips_pair_css() ?>
  /* On-screen only: the two slip halves have no card styling of their own (hrms_salary_slips_pair_css()
     zeroes each .sheet's width/margin/padding/shadow above) - instead the OUTER .slip-pair-page gets the
     normal A4 "sheet" look (210mm wide, centered, padded, shadowed) so what's on screen reads as one
     single A4 page holding both slips, matching what actually prints/saves as one physical page, not two
     separate-looking sheets. Never applies to the real PDF download, which only ever gets
     hrms_salary_slips_pair_css() above (this block exists solely in this preview markup). */
  @media screen {
    body.pair-preview .slip-pair-page{width:210mm;max-width:210mm;min-height:297mm;margin:24px auto;padding:10mm;box-sizing:border-box;background:#fff;box-shadow:0 2px 4px rgba(0,0,0,.2),0 10px 24px rgba(0,0,0,.25);}
    body.pair-preview .slip-pair-cut{display:none;}
  }
</style>
</head>
<body class="pair-preview">
  <div class="toolbar">
    <a href="<?= h($back) ?>" data-back>&larr; Back</a>
    <span>This is an A4 preview (<?= count($slips) ?> slip<?= count($slips) === 1 ? '' : 's' ?>, 2 per sheet &middot; <?= $pageCount ?> page<?= $pageCount === 1 ? '' : 's' ?>). Use Print (Ctrl+P) or Save as PDF.</span>
    <a href="javascript:window.print()" class="print-btn" style="margin-left:auto">&#128438; Print / Save PDF</a>
  </div>
  <?php foreach (array_chunk($slips, 2) as $pair): ?>
  <?= hrms_salary_slips_pair_html($pair) ?>
  <?php endforeach; ?>
  <?php if ($autoPrint): ?><script>window.addEventListener('load', function () { window.print(); });</script><?php endif; ?>
</body></html>
    <?php
    exit;
}

/** Number as JS would print it (no trailing zeros). */
function hrms_n($n): string {
    if ($n === null || $n === '') return '0';
    $f = (float)$n;
    return $f == floor($f) ? (string)(int)$f : rtrim(rtrim(number_format($f, 10, '.', ''), '0'), '.');
}

/** JS toFixed(1). */
function hrms_fix1($n): string {
    return number_format((float)$n, 1, '.', '');
}

/** Read uploaded files (input name[] multiple) into legacy attachment records. Returns [attachments, errorOrNull]. */
function hrms_read_attachments(string $field): array {
    $out = [];
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'])) return [$out, null];
    foreach ($f['name'] as $i => $name) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        if ($f['error'][$i] !== UPLOAD_ERR_OK) return [[], 'Upload failed for ' . $name];
        if ($f['size'][$i] > 2 * 1024 * 1024) return [[], $name . ' is larger than 2 MB'];
        $ext = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'csv'], true)) return [[], $name . ': file type not allowed (use PDF, image, Word, Excel, TXT or CSV)'];
        if (count($out) >= 10) return [[], 'Maximum 10 files at a time'];
        $type = $f['type'][$i] ?: 'application/octet-stream';
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($f['tmp_name'][$i]) : '';
        if ($mime !== '') $type = $mime;
        $out[] = [
            'name' => mb_substr(basename((string)$name), 0, 150), 'type' => $type, 'size' => (int)$f['size'][$i],
            'dataUrl' => 'data:' . $type . ';base64,' . base64_encode((string)file_get_contents($f['tmp_name'][$i])),
            'uploadDate' => today(),
        ];
    }
    return [$out, null];
}

function hrms_file_size_label(int $bytes): string {
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1024 * 1024) return number_format($bytes / 1024, 1, '.', '') . ' KB';
    return number_format($bytes / 1024 / 1024, 1, '.', '') . ' MB';
}

/** JS `Number(x) || 0` for an already-read string. */
function hrms_num_or0(string $s) {
    return is_numeric($s) ? $s + 0 : 0;
}

/** True for a real YYYY-MM-DD calendar date. */
function hrms_valid_date(string $s): bool {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

/** True for HH:MM (24h). */
function hrms_valid_time(string $s): bool {
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s);
}

/** Records that reference an employee: attendance / salary slips / advances (+ outstanding advance balance). */
function hrms_dependents(string $empId): array {
    $att = db_where('attendance', 'empId', $empId);
    $sal = db_where('salarySlips', 'empId', $empId);
    $adv = array_values(array_filter(db_all('advances'), fn($a) => ($a['empId'] ?? '') === $empId));
    $outstanding = 0;
    foreach ($adv as $a) $outstanding += max(0, ($a['amount'] ?? 0) - ($a['repaidAmount'] ?? 0));
    return ['attendance' => $att, 'salarySlips' => $sal, 'advances' => $adv, 'outstanding' => $outstanding];
}

/** The standard-hours / OT-multiplier an employee's OT is actually computed against: their assigned
 *  shift pattern's own values when set, else the company-wide OT Policy (Shift & OT Configuration). */
function hrms_ot_rule(?array $shift, array $co): array {
    $stdHours = (float)($shift['hours'] ?? 0);
    if ($stdHours <= 0) $stdHours = (float)($co['shiftHours'] ?? 12);
    $otMult = (float)($shift['otMultiplier'] ?? 0);
    if ($otMult <= 0) $otMult = (float)($co['otMultiplier'] ?? 1.5);
    return [$stdHours, $otMult];
}

/** An employee's attendance rows for one "YYYY-MM" month. */
function hrms_month_attendance(string $empId, string $month): array {
    $rows = [];
    foreach (db_where('attendance', 'empId', $empId) as $a) {
        if (strncmp((string)($a['date'] ?? ''), $month, 7) === 0) $rows[] = $a;
    }
    return $rows;
}

/** Present days / OT hours for an employee's month, straight off the attendance records logged there
 *  (manual or biometric) - this is what Salary Slip generation pulls instead of manual OT entry. */
function hrms_month_summary(string $empId, string $month): array {
    $rows = hrms_month_attendance($empId, $month);
    $present = 0;
    $ot = 0.0;
    foreach ($rows as $a) {
        if (($a['status'] ?? '') === 'present') $present++;
        $ot += (float)($a['otHours'] ?? 0);
    }
    return ['presentDays' => $present, 'absentDays' => max(0, count($rows) - $present), 'otHours' => round($ot, 2), 'daysLogged' => count($rows)];
}

/** Applies $amount across an employee's outstanding advances, oldest first, updating each one's
 *  repaidAmount/status exactly like api/advances.php's own repay action (capped at the total
 *  outstanding, so a salary slip can never over-repay). Returns the per-advance breakdown actually
 *  applied - [['advanceId'=>.., 'amount'=>..], ...] - so a deleted/edited slip can reverse precisely
 *  the same advances via hrms_unrepay_advances() instead of guessing. */
function hrms_repay_advances_fifo(string $empId, float $amount): array {
    if ($amount <= 0) return [];
    $adv = array_values(array_filter(db_all('advances'), fn($a) => ($a['empId'] ?? '') === $empId && ($a['status'] ?? '') !== 'repaid'));
    usort($adv, fn($a, $b) => strcmp((string)($a['date'] ?? ''), (string)($b['date'] ?? '')));
    $remaining = $amount;
    $breakdown = [];
    foreach ($adv as $a) {
        if ($remaining <= 0.0001) break;
        $bal = max(0, (float)($a['amount'] ?? 0) - (float)($a['repaidAmount'] ?? 0));
        if ($bal <= 0) continue;
        $pay = round(min($bal, $remaining), 2);
        $a['repaidAmount'] = (float)($a['repaidAmount'] ?? 0) + $pay;
        $a['status'] = $a['repaidAmount'] >= $a['amount'] ? 'repaid' : 'partial';
        db_save('advances', $a);
        $remaining -= $pay;
        $breakdown[] = ['advanceId' => $a['id'], 'amount' => $pay];
    }
    return $breakdown;
}

/** Reverses exactly the advance repayments a salary slip's own 'advanceRepayments' breakdown recorded -
 *  called when that slip is deleted or regenerated, so its advance deduction isn't left stuck repaid. */
function hrms_unrepay_advances(array $breakdown): void {
    foreach ($breakdown as $r) {
        $a = db_find('advances', (string)($r['advanceId'] ?? ''));
        if (!$a) continue;
        $a['repaidAmount'] = max(0, (float)($a['repaidAmount'] ?? 0) - (float)($r['amount'] ?? 0));
        $a['status'] = $a['repaidAmount'] <= 0 ? 'pending' : (($a['repaidAmount'] ?? 0) >= ($a['amount'] ?? 0) ? 'repaid' : 'partial');
        db_save('advances', $a);
    }
}
