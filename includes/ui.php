<?php
/**
 * Reusable server-rendered UI pieces that replace what used to be done with JavaScript:
 * row action menus, pagination, delete confirmation, tabs, CSV export and printable documents.
 * All of them emit the existing CSS classes (.action-menu, .table-pager, .tab-pp ...).
 */

/**
 * Three-dot row menu (pure HTML <details>, no JS).
 * Each item: ['label'=>, 'icon'=>'fa-eye', 'href'=>url]                         => link
 *            ['label'=>, 'icon'=>, 'post'=>url, 'fields'=>['id'=>..,'action'=>..]] => POST button (CSRF added)
 *            add 'danger'=>true for red items. A null/false item is skipped.
 */
function action_menu(array $items): string {
    $html = '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>'
          . '<ul class="dropdown-menu dropdown-menu-end">';
    foreach ($items as $it) {
        if (!$it) continue;
        $cls = 'dropdown-item' . (!empty($it['danger']) ? ' text-danger' : '') . (!empty($it['class']) ? ' ' . $it['class'] : '');
        $icon = '<i class="fa-solid ' . h($it['icon'] ?? 'fa-circle') . '"></i>';
        $dataAttrs = '';
        foreach ($it['data'] ?? [] as $k => $v) $dataAttrs .= ' data-' . h($k) . '="' . h($v) . '"';
        if (isset($it['post'])) {
            // Submitting this form is intercepted by assets/js/confirm-modal.js (via the submit button's
            // data-confirm attribute), which shows the shared styled popup instead of a native confirm().
            $confirmAttrs = '';
            if (!empty($it['confirm'])) {
                $confirmAttrs = ' data-confirm="' . h($it['confirm']) . '"';
                if (!empty($it['confirmTitle'])) $confirmAttrs .= ' data-confirm-title="' . h($it['confirmTitle']) . '"';
                if (!empty($it['confirmLabel'])) $confirmAttrs .= ' data-confirm-label="' . h($it['confirmLabel']) . '"';
                if (!empty($it['confirmVariant'])) $confirmAttrs .= ' data-confirm-variant="' . h($it['confirmVariant']) . '"';
            }
            $html .= '<li><form method="post" action="' . h($it['post']) . '" style="margin:0">' . csrf_field();
            foreach ($it['fields'] ?? [] as $k => $v) {
                $html .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
            }
            $html .= '<button type="submit" class="' . $cls . '"' . $dataAttrs . $confirmAttrs . ' style="width:100%;border:0;background:none;text-align:left">' . $icon . h($it['label']) . '</button></form></li>';
        } else {
            $target = !empty($it['target']) ? ' target="' . h($it['target']) . '"' : '';
            $html .= '<li><a class="' . $cls . '" href="' . h($it['href'] ?? '#') . '"' . $target . $dataAttrs . '>' . $icon . h($it['label']) . '</a></li>';
        }
    }
    return $html . '</ul></details>';
}

/**
 * Paginate an array using ?page= and ?per= from the query string (or ?{$key}Page=/?{$key}Per=
 * when $key is set, so a page with more than one independently-paginated table doesn't have
 * them fight over the same query params).
 * Returns ['rows'=>slice, 'start'=>offset (for S.No), 'total'=>n, 'page'=>, 'pages'=>, 'per'=>, 'key'=>].
 * Keep 'page'/'per' (or their keyed names) when building other links on the page via self_url().
 */
function paginate(array $items, int $defaultPer = 20, string $key = ''): array {
    $pageParam = $key !== '' ? $key . 'Page' : 'page';
    $perParam = $key !== '' ? $key . 'Per' : 'per';
    $per = (int)get($perParam, (string)$defaultPer);
    if (!in_array($per, [10, 20, 50, 100], true)) $per = $defaultPer;
    $total = count($items);
    $pages = max(1, (int)ceil($total / $per));
    $page = min(max(1, (int)get($pageParam, '1')), $pages);
    $start = ($page - 1) * $per;
    return ['rows' => array_slice($items, $start, $per), 'start' => $start, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per, 'key' => $key];
}

/** The ".table-pager" bar for a paginate() result (links instead of the old selects/JS). */
function pager_html(array $p): string {
    if ($p['total'] < 1) return '';
    $key = $p['key'] ?? '';
    $pageParam = $key !== '' ? $key . 'Page' : 'page';
    $perParam = $key !== '' ? $key . 'Per' : 'per';
    $prev = $p['page'] <= 1 ? '<span class="pager-btn disabled"><i class="fa-solid fa-chevron-left"></i></span>'
        : '<a class="pager-btn" href="' . h(self_url([$pageParam => $p['page'] - 1])) . '"><i class="fa-solid fa-chevron-left"></i></a>';
    $next = $p['page'] >= $p['pages'] ? '<span class="pager-btn disabled"><i class="fa-solid fa-chevron-right"></i></span>'
        : '<a class="pager-btn" href="' . h(self_url([$pageParam => $p['page'] + 1])) . '"><i class="fa-solid fa-chevron-right"></i></a>';
    // dropdown (navigates on change via assets/js/select.js) with plain links as the no-JS fallback
    $sizes = '<select class="form-select form-select-sm" data-nav aria-label="Rows per page">';
    $links = '';
    foreach ([10, 20, 50, 100] as $n) {
        $u = self_url([$perParam => $n, $pageParam => 1]);
        $sizes .= '<option value="' . h($u) . '"' . ($n === $p['per'] ? ' selected' : '') . '>' . $n . '</option>';
        $links .= $n === $p['per'] ? '<b style="margin:0 4px">' . $n . '</b>' : '<a href="' . h($u) . '" style="margin:0 4px">' . $n . '</a>';
    }
    $sizes .= '</select><noscript>' . $links . '</noscript>';
    return '<div class="table-pager"><div>Total Records: ' . $p['total'] . '</div>'
         . '<div class="pager-size">Rows per page: ' . $sizes . '</div>'
         . '<div class="pager-nav">' . $prev . '<span>Page ' . $p['page'] . ' of ' . $p['pages'] . '</span>' . $next . '</div></div>';
}

/**
 * Search box + dropdown filters above a list table (search-by-text + "All X" <select> filters).
 * $dropdowns = [['param'=>'status','label'=>'Status','options'=>['' => 'All Status', 'sent' => 'Sent', ...]], ...]
 * Each filter navigates via the shared data-nav <select> behaviour (assets/js/select.js), resetting to page 1.
 * The search box submits a GET form on Enter, preserving any active dropdown + date values as hidden fields.
 * $dateFields = [['param'=>'created','label'=>'Created Date'], ...] adds a "{param}From"/"{param}To" date-range
 * pair (auto-enhanced into the shared calendar widget by assets/js/datepicker.js); read them back with
 * get('{param}From') / get('{param}To') and filter the page's own array by date range.
 */
function filter_bar_html(string $searchPlaceholder, array $dropdowns = [], string $searchParam = 'q', array $extraHidden = [], array $dateFields = []): string {
    $q = (string)get($searchParam, '');
    $action = h(strtok($_SERVER['REQUEST_URI'], '?'));
    // The <form> wraps the search field + date fields so they all submit together, but uses
    // display:contents so its children sit as direct flex items in .list-filter-row (same row as
    // the dropdowns below, which live outside the form and navigate on their own via data-nav).
    $html = '<div class="card-pp list-filter-card"><div class="list-filter-row">'
          . '<form method="get" action="' . $action . '" style="display:contents">';
    foreach ($extraHidden as $k => $v) {
        if ($v !== '' && $v !== null) $html .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    foreach ($dropdowns as $d) {
        $cur = (string)get($d['param'], '');
        if ($cur !== '') $html .= '<input type="hidden" name="' . h($d['param']) . '" value="' . h($cur) . '">';
    }
    $html .= '<div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>'
          . '<div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>'
          . '<input type="text" name="' . h($searchParam) . '" class="list-search-box" value="' . h($q) . '" placeholder="' . h($searchPlaceholder) . '" autocomplete="off"></div></div>';
    foreach ($dateFields as $df) {
        $fromVal = (string)get($df['param'] . 'From', '');
        $toVal = (string)get($df['param'] . 'To', '');
        $html .= '<div class="list-filter-field" style="min-width:140px"><label>' . h($df['label']) . ' From</label>'
              . '<input type="date" class="form-control form-control-sm" name="' . h($df['param']) . 'From" value="' . h($fromVal) . '" onchange="this.form.submit()"></div>'
              . '<div class="list-filter-field" style="min-width:140px"><label>' . h($df['label']) . ' To</label>'
              . '<input type="date" class="form-control form-control-sm" name="' . h($df['param']) . 'To" value="' . h($toVal) . '" onchange="this.form.submit()"></div>';
    }
    $html .= '</form>';
    foreach ($dropdowns as $d) {
        $cur = (string)get($d['param'], '');
        $html .= '<div class="list-filter-field" style="min-width:180px"><label>' . h($d['label']) . '</label>'
              . '<select class="form-select form-select-sm" data-nav aria-label="Filter by ' . h($d['label']) . '">';
        foreach ($d['options'] as $val => $label) {
            $u = self_url([$d['param'] => $val, 'page' => 1]);
            $html .= '<option value="' . h($u) . '"' . ($cur === (string)$val ? ' selected' : '') . '>' . h($label) . '</option>';
        }
        $html .= '</select></div>';
    }
    return $html . '</div></div>';
}

/**
 * Tab strip (.tab-pp) made of links. $tabs = ['key'=>'Label', ...]; the active one comes from ?$param=.
 * Returns the active key so the page can render that tab's body.
 */
function tabs_html(array $tabs, string $param = 'tab', ?string &$active = null): string {
    $active = get($param);
    if (!isset($tabs[$active])) $active = array_key_first($tabs);
    $html = '<div class="tab-pp">';
    foreach ($tabs as $key => $label) {
        $html .= '<a class="t' . ($key === $active ? ' active' : '') . '" href="' . h(self_url([$param => $key], ['page'])) . '" style="text-decoration:none">' . h($label) . '</a>';
    }
    return $html . '</div>';
}

/**
 * Full-page delete/confirm screen. Superseded everywhere by the shared #ppConfirmModal popup (see
 * action_menu()'s 'post'+'confirm' items and assets/js/confirm-modal.js) - no page in the app calls this
 * anymore. Kept only for a page that genuinely needs a dedicated full-page confirmation step instead of
 * a popup. The Confirm button POSTs $fields (+csrf) to $postUrl.
 */
function confirm_card(string $title, string $message, string $cancelUrl, string $postUrl, array $fields, string $confirmLabel = 'Delete'): void {
    echo '<div class="page-head"><div><h3>' . h($title) . '</h3></div></div>'
       . '<div class="card-pp"><p>' . h($message) . '</p>'
       . '<form method="post" action="' . h($postUrl) . '" class="d-flex gap-2 mt-3">' . csrf_field();
    foreach ($fields as $k => $v) echo '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    echo '<button class="btn btn-pp" type="submit">' . h($confirmLabel) . '</button>'
       . '<a class="btn-soft" href="' . h($cancelUrl) . '" style="text-decoration:none">Cancel</a></form></div>';
}

/**
 * Format cell content cleanly for CSV/spreadsheets without artificial word breaking or wrapping.
 * Stores words and sentences naturally on a single line without breaking up-down.
 */
function csv_format_cell($val, int $width = 0): string {
    if ($val === null) return '';
    if (is_int($val) || is_float($val) || is_bool($val)) return (string)$val;
    if (!is_scalar($val)) $val = json_encode($val, JSON_UNESCAPED_UNICODE);

    $val = (string)$val;
    // Decode HTML entities (e.g. &amp;, &quot;, &middot;)
    if (strpos($val, '&') !== false) {
        $val = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    // Strip HTML tags if present
    if (strpos($val, '<') !== false) {
        $val = strip_tags($val);
    }

    $trimmed = trim($val);
    if ($trimmed === '') return '';

    // Replace line breaks with a single space so full sentences stay on a single line without breaking
    $singleLine = str_replace(["\r\n", "\r", "\n"], ' ', $trimmed);
    $singleLine = preg_replace('/[ \t]+/', ' ', $singleLine);

    return trim($singleLine);
}

/** Convert 1-based column index to Excel column letter (e.g. 1 -> A, 27 -> AA). */
function excel_col_letter(int $colIndex): string {
    $letter = '';
    while ($colIndex > 0) {
        $mod = ($colIndex - 1) % 26;
        $letter = chr(65 + $mod) . $letter;
        $colIndex = (int)(($colIndex - $mod) / 26);
    }
    return $letter;
}

/**
 * Pack an associative array of [filename => content] into a ZIP archive binary.
 * Prefers ZipArchive if available, with a fast pure PHP fallback using gzdeflate.
 */
function xlsx_zip_pack(array $files): string {
    if (class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->close();
            $data = file_get_contents($tmp);
            @unlink($tmp);
            if ($data !== false && strlen($data) > 0) {
                return $data;
            }
        }
    }

    $datasec = '';
    $cdrec = '';
    $offset = 0;

    foreach ($files as $name => $data) {
        $name = str_replace('\\', '/', $name);
        $uncLen = strlen($data);
        $crc = crc32($data);

        $compressed = function_exists('gzdeflate') ? gzdeflate($data) : false;
        if ($compressed !== false && strlen($compressed) < $uncLen) {
            $cMethod = 8;
            $cLen = strlen($compressed);
            $cData = $compressed;
        } else {
            $cMethod = 0;
            $cLen = $uncLen;
            $cData = $data;
        }

        $dtime = 0;
        $ddate = 0;

        $fr = "\x50\x4b\x03\x04\x14\x00\x00\x00"
            . pack('v', $cMethod)
            . pack('v', $dtime)
            . pack('v', $ddate)
            . pack('V', $crc)
            . pack('V', $cLen)
            . pack('V', $uncLen)
            . pack('v', strlen($name))
            . pack('v', 0)
            . $name
            . $cData;
        $datasec .= $fr;

        $cd = "\x50\x4b\x01\x02\x14\x00\x14\x00\x00\x00"
            . pack('v', $cMethod)
            . pack('v', $dtime)
            . pack('v', $ddate)
            . pack('V', $crc)
            . pack('V', $cLen)
            . pack('V', $uncLen)
            . pack('v', strlen($name))
            . pack('v', 0)
            . pack('v', 0)
            . pack('v', 0)
            . pack('v', 0)
            . pack('V', 32)
            . pack('V', $offset)
            . $name;
        $cdrec .= $cd;
        $offset = strlen($datasec);
    }

    $eocd = "\x50\x4b\x05\x06\x00\x00\x00\x00"
        . pack('v', count($files))
        . pack('v', count($files))
        . pack('V', strlen($cdrec))
        . pack('V', strlen($datasec))
        . "\x00\x00";

    return $datasec . $cdrec . $eocd;
}

/**
 * Generate a standard OpenXML Spreadsheet (.xlsx) binary with auto-calculated column widths based on
 * cell content length, Wrap Text enabled on every cell, and no fixed row height - so Excel/Google
 * Sheets auto-fit each row to however tall its wrapped content needs to be, and nothing is ever cut
 * off or hidden.
 */
function xlsx_generate_workbook(array $headers, array $rows): string {
    $colCount = count($headers);
    if ($colCount === 0) return '';

    // Calculate maximum content width for each column (Calibri 11pt approx character widths)
    $colWidths = array_fill(1, $colCount, 12.0);

    foreach ($headers as $i => $h) {
        $len = mb_strwidth((string)$h, 'UTF-8');
        if ($len + 4.5 > $colWidths[$i + 1]) {
            $colWidths[$i + 1] = $len + 4.5;
        }
    }

    foreach ($rows as $r) {
        $vals = array_values($r);
        foreach ($vals as $i => $v) {
            if ($i >= $colCount) break;
            $len = mb_strwidth((string)$v, 'UTF-8');
            if ($len + 4.5 > $colWidths[$i + 1]) {
                $colWidths[$i + 1] = $len + 4.5;
            }
        }
    }

    // Ensure comfortable bounds: min 12.0 for breathing room, max 100.0 for wide descriptions
    foreach ($colWidths as $i => $w) {
        $colWidths[$i] = max(12.0, min(100.0, (float)$w));
    }

    // Build cols XML
    $colsXml = "  <cols>\n";
    foreach ($colWidths as $i => $w) {
        $colsXml .= sprintf("    <col min=\"%d\" max=\"%d\" width=\"%.2f\" customWidth=\"1\"/>\n", $i, $i, $w);
    }
    $colsXml .= "  </cols>\n";

    // Build sheetData XML
    $sheetDataXml = "  <sheetData>\n";

    // Header row: styled with light grey background, bold text, center vertical alignment. No explicit
    // row height is set (no customHeight/ht) so Excel/Google Sheets auto-fit the row height to whatever
    // the wrapped header text needs on open, instead of clipping it to a fixed height.
    $sheetDataXml .= "    <row r=\"1\">\n";
    foreach ($headers as $i => $h) {
        $ref = excel_col_letter($i + 1) . '1';
        $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$h);
        $safeVal = htmlspecialchars($str, ENT_XML1, 'UTF-8');
        $sheetDataXml .= "      <c r=\"{$ref}\" t=\"inlineStr\" s=\"1\"><is><t>{$safeVal}</t></is></c>\n";
    }
    $sheetDataXml .= "    </row>\n";

    // Data rows
    $rowNum = 2;
    foreach ($rows as $r) {
        $vals = array_values($r);
        // No explicit row height here either - combined with wrapText="1" in the cell styles below,
        // this is what lets Excel/Google Sheets auto-expand each row so wrapped text is fully visible.
        $sheetDataXml .= "    <row r=\"{$rowNum}\">\n";
        foreach ($vals as $i => $v) {
            $ref = excel_col_letter($i + 1) . $rowNum;
            $str = (string)$v;
            $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $str);
            $str = trim(preg_replace('/[ \t\r\n]+/', ' ', $str));

            if ($str === '') {
                $sheetDataXml .= "      <c r=\"{$ref}\" s=\"2\"/>\n";
                continue;
            }

            // Numeric check: strictly numbers without leading zero and not huge identifier strings (> 9 digits)
            $isNumeric = is_numeric($str) && !preg_match('/^0\d+/', $str) && strlen($str) < 10;
            if ($isNumeric) {
                $sheetDataXml .= "      <c r=\"{$ref}\" s=\"3\"><v>{$str}</v></c>\n";
            } else {
                $safeVal = htmlspecialchars($str, ENT_XML1, 'UTF-8');
                $sheetDataXml .= "      <c r=\"{$ref}\" t=\"inlineStr\" s=\"2\"><is><t>{$safeVal}</t></is></c>\n";
            }
        }
        $sheetDataXml .= "    </row>\n";
        $rowNum++;
    }
    $sheetDataXml .= "  </sheetData>\n";

    $sheetXml = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?>\n"
        . "<worksheet xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\">\n"
        . $colsXml
        . $sheetDataXml
        . "</worksheet>";

    $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>';

    $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>';

    $wbRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>';

    $wbXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Sheet1" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>';

    // styles: 0 = Normal, 1 = Header, 2 = Data String, 3 = Data Number (right align) - all three wrap
    // text (wrapText="1") so long cell content folds onto extra visual lines within its column instead
    // of being cut off; combined with the rows above having no fixed height, Excel/Google Sheets then
    // auto-fit each row's height to whatever the wrapped text needs.
    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="2">
    <font><sz val="11"/><name val="Calibri"/><family val="2"/></font>
    <font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>
  </fonts>
  <fills count="3">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFF1F3F5"/></patternFill></fill>
  </fills>
  <borders count="2">
    <border><left/><right/><top/><bottom/></border>
    <border><left/><right/><top/><bottom style="thin"><color rgb="FFD1D5DB"/></bottom></border>
  </borders>
  <cellStyleXfs count="1">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
  </cellStyleXfs>
  <cellXfs count="4">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>
  </cellXfs>
</styleSheet>';

    $files = [
        '[Content_Types].xml' => $contentTypesXml,
        '_rels/.rels' => $relsXml,
        'xl/_rels/workbook.xml.rels' => $wbRelsXml,
        'xl/workbook.xml' => $wbXml,
        'xl/styles.xml' => $stylesXml,
        'xl/worksheets/sheet1.xml' => $sheetXml,
    ];

    return xlsx_zip_pack($files);
}

/**
 * Send an auto-expanded spreadsheet download (or raw CSV if ?format=raw_csv is requested).
 * Automatically calculates column widths so all text is visible on a single continuous line
 * without hiding, clipping, or breaking.
 */
function csv_download(string $filename, array $headers, array $rows, int $cellWrapWidth = 0): void {
    $cleanHeaders = array_map('csv_format_cell', $headers);
    $cleanRows = [];
    foreach ($rows as $r) {
        $cleanRows[] = array_map('csv_format_cell', array_values($r));
    }

    if (isset($_GET['format']) && $_GET['format'] === 'raw_csv') {
        // Output classic plain CSV if raw_csv format is explicitly requested
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $cleanHeaders);
        foreach ($cleanRows as $r) {
            fputcsv($out, $r);
        }
        fclose($out);
        exit;
    }

    // Default: Output auto-expanded Excel workbook (.xlsx) so all columns open expanded to fit full text
    $xlsxName = preg_replace('/\.csv$/i', '.xlsx', $filename);
    if (!str_ends_with(strtolower($xlsxName), '.xlsx')) {
        $xlsxName .= '.xlsx';
    }

    $xlsxBinary = xlsx_generate_workbook($cleanHeaders, $cleanRows);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $xlsxName) . '"');
    header('Content-Length: ' . strlen($xlsxBinary));
    header('Cache-Control: max-age=0, no-cache, must-revalidate, proxy-revalidate');
    header('Pragma: public');
    echo $xlsxBinary;
    exit;
}

/**
 * Renders an HTML fragment (a full <body>'s worth of markup - tables, divs, etc; Dompdf only understands
 * basic CSS2.1/partial CSS3, so keep it to simple block/table layout, not flexbox/grid) into a real PDF
 * file via Dompdf and sends it as a forced download (Content-Disposition: attachment), so every "Print" /
 * "PDF" / "Download PDF" button across the app downloads an actual .pdf instead of opening an HTML preview
 * the user has to Ctrl+P / "Save as PDF" themselves. Exits.
 */
function pdf_stream(string $title, string $bodyHtml, string $extraCss = '', string $paper = 'a4', string $orientation = 'portrait', bool $inline = false): void {
    // A caller that already built (and output-buffer-captured) a complete <html>...<style>...<body> page
    // (its own doctype/head/css) is used as-is, minus its on-screen Back/Print toolbar (not part of a
    // downloaded file) - only a bare body fragment gets the shared wrapper/base styles below.
    if (stripos($bodyHtml, '<html') !== false) {
        $html = preg_replace('/<div class="(?:toolbar|print-toolbar)"[\s\S]*?<\/div>\s*/i', '', $bodyHtml, 1);
    } else {
        $css = '
          @page { margin: 12mm 10mm; }
          * { box-sizing: border-box; }
          body { font-family: "DejaVu Sans", Helvetica, Arial, sans-serif; font-size: 11px; color: #1f2937; margin: 0; }
          h4, h5, h6 { margin: 0; }
          table { border-collapse: collapse; width: 100%; }
          .pp-table, .grid-table { border: 1px solid #e2e8f0; }
          .pp-table th, .pp-table td, .grid-table th, .grid-table td { border: 1px solid #e2e8f0; padding: 6px 8px; text-align: left; vertical-align: top; }
          .pp-table thead th, .grid-table thead th { background: #f8fafc; font-weight: 700; }
          .mono { font-family: "DejaVu Sans Mono", monospace; }
          .right, .text-right { text-align: right; }
          .center, .text-center { text-align: center; }
          .bold { font-weight: 700; }
          hr { border: none; border-top: 1px solid #e5e5e5; margin: 0 0 16px; }
          .pdoc-sheet { border: 1px solid #d0d5dd; border-radius: 8px; padding: 14px 16px 16px; }
          .pdoc-coname { font-size: 18px; font-weight: 700; color: #111827; }
          .pdoc-title { font-size: 15px; font-weight: 700; color: #111827; }
          .pdoc-hr { margin: 14px 0 16px; }
          .pdoc-table th, .pdoc-table td { padding: 9px 10px; vertical-align: middle; }
          .pdoc-table thead th { border-top: none; }
        ';
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>' . h($title) . '</title>'
            . '<style>' . $css . $extraCss . '</style></head><body>' . $bodyHtml . '</body></html>';
    }

    $dompdf = new \Dompdf\Dompdf([
        'isRemoteEnabled' => false,
        'isHtml5ParserEnabled' => true,
        'defaultFont' => 'DejaVu Sans',
        'chroot' => realpath(__DIR__ . '/..'),
    ]);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->setPaper($paper, $orientation);
    $dompdf->render();
    $filename = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $title) . '.pdf';
    $dompdf->stream($filename, ['Attachment' => !$inline]);
    exit;
}

/**
 * Printable page content: the company header and either a table ($headers + $rows, cells are
 * already-safe HTML/text you escape yourself) or raw $bodyHtml, downloaded as a real PDF via pdf_stream().
 * Exits.
 */
function print_document(string $title, array $headers = [], array $rows = [], string $bodyHtml = '', ?array $co = null): void {
    $co = $co ?: current_company();
    $html = '<div class="pdoc-sheet"><table class="pdoc-head" style="width:100%;border:0"><tr>'
       . '<td style="width:66%;vertical-align:top;border:0;padding:0">';
    // Nested table (not a float) for the logo + name/address/contact block, so every text line lines
    // up at the same left indent next to the logo - Dompdf's float support doesn't reliably wrap
    // multi-line text next to a floated image the way a browser does.
    $html .= '<table style="width:100%;border:0"><tr>';
    if (!empty($co['logo'])) $html .= '<td style="width:52px;vertical-align:middle;border:0;padding:0"><img src="' . h($co['logo']) . '" style="height:48px;width:48px;object-fit:cover;border-radius:8px"></td>';
    $html .= '<td style="vertical-align:top;border:0;padding:0 0 0 14px">'
       . '<div class="pdoc-coname">' . h($co['name'] ?? '') . '</div>'
       . '<div style="font-size:11px;color:#555;line-height:1.5;margin-top:3px">' . h($co['address'] ?? '') . '</div>'
       . '<div style="font-size:11px;color:#555;margin-top:6px">' . h($co['phone'] ?? '') . ' &middot; ' . h($co['email'] ?? '') . ' &middot; GSTIN ' . h($co['gstin'] ?? '') . '</div>'
       . '</td></tr></table>'
       . '</td><td style="width:34%;text-align:right;vertical-align:top;border:0;padding:0"><div class="pdoc-title">' . h($title) . '</div><div style="font-size:11px;color:#666;margin-top:3px">Generated: ' . h(fmt_date(today())) . '</div></td>'
       . '</tr></table><hr class="pdoc-hr">';
    if ($headers) {
        // auto right-align columns whose values are all numeric/currency (matches the on-screen tables),
        // and center the '#' serial-number column; text columns are left-aligned as before.
        $isNum = array_fill(0, count($headers), true);
        $seen = array_fill(0, count($headers), false);
        foreach ($rows as $r) {
            foreach ($headers as $ci => $hd) {
                $val = trim(strip_tags((string)($r[$ci] ?? '')));
                if ($val === '' || $val === '-') continue;
                $seen[$ci] = true;
                if (!preg_match('/^-?₹?[\d,]+(\.\d+)?%?( (Dr|Cr|[A-Za-z]{1,6}))?$/u', $val)) $isNum[$ci] = false;
            }
        }
        $align = function (int $ci, string $hd) use ($isNum, $seen) {
            $hd = trim($hd);
            if ($hd === '#') return ' style="text-align:center"';
            // identifier-looking columns (phone/mobile numbers) are numeric strings but not magnitudes
            if (preg_match('/phone|mobile/i', $hd)) return '';
            return ($seen[$ci] && $isNum[$ci]) ? ' style="text-align:right"' : '';
        };
        $html .= '<table class="pp-table pdoc-table"><thead><tr>';
        foreach ($headers as $ci => $hd) $html .= '<th' . $align($ci, $hd) . '>' . h($hd) . '</th>';
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $html .= '<tr>';
            foreach ($r as $ci => $c) $html .= '<td' . $align($ci, $headers[$ci] ?? '') . '>' . $c . '</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
    }
    $html .= $bodyHtml . '</div>';
    pdf_stream($title, $html);
}

/** "empty-state" row/card used by every list. */
function empty_state(string $text, string $icon = 'fa-inbox'): string {
    return '<div class="empty-state"><i class="fa-solid ' . h($icon) . '"></i>' . h($text) . '</div>';
}

/** <option> list. $options = [value => label] (or list of values); $selected compared as strings. */
function options_html(array $options, $selected = null): string {
    $html = '';
    $isList = $options === [] || array_keys($options) === range(0, count($options) - 1);
    foreach ($options as $k => $label) {
        $value = $isList ? $label : $k;
        $sel = (string)$value === (string)$selected ? ' selected' : '';
        $html .= '<option value="' . h($value) . '"' . $sel . '>' . h($label) . '</option>';
    }
    return $html;
}
