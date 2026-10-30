<?php
require_once __DIR__ . '/sales.php'; // managed_select_attrs() for the editable dropdowns
/** Shared helpers for the stock module (inventory, tools, assets). Function names are prefixed stock_. */

const STOCK_TOOL_CATEGORIES = ['Insert', 'Drill', 'Endmill', 'Tap', 'Reamer', 'Boring Bar', 'Other'];
const STOCK_ASSET_SHOPS = ['Cutting Shop', 'Forging Shop', 'Machining Shop', 'Finishing Shop', 'Tool Room', 'Stores', 'Office', 'Molding Shop'];
const STOCK_UNITS = ['Pcs', 'Kg', 'g', 'L', 'm', 'mm', 'ft', 'Box', 'Set'];

/** Shops offered on the asset form (editable list; defaults to the built-in set). */
function stock_asset_shops(): array {
    $o = setting_get('assetShops', null);
    return is_array($o) && $o ? array_values($o) : STOCK_ASSET_SHOPS;
}

/** Unit choices offered on the Material Master form (editable list; defaults to the built-in set).
 *  Used consistently wherever a material's unit is stored/shown (Purchase Orders, Inventory / Stock). */
function stock_unit_options(): array {
    $o = setting_get('materialUnitOptions', null);
    return is_array($o) && $o ? array_values($o) : STOCK_UNITS;
}

/** Adds $unit to the shared Unit list (stock_unit_options()) if it's not already there (case-insensitive),
 *  so a unit typed freehand on the Material Master form immediately becomes a pickable option everywhere
 *  else a unit is chosen (Sale Order / Material Supply line items, Finished Goods). No-ops on blank input. */
function stock_register_unit_option(string $unit): void {
    $unit = trim($unit);
    if ($unit === '') return;
    $opts = stock_unit_options();
    foreach ($opts as $o) if (mb_strtolower($o) === mb_strtolower($unit)) return;
    $opts[] = $unit;
    setting_set('materialUnitOptions', array_values($opts));
}
const STOCK_ALLOWED_EXT = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'ppt', 'pptx', 'zip'];

/** Assets of the active company whose warranty expires within $days (today included, already-expired too),
 *  soonest first. Each row gains 'daysLeft' (negative once expired) for the notification bell. */
function stock_assets_expiring_soon(int $days = 15): array {
    $todayT = strtotime(today());
    $out = [];
    foreach (db_scoped('assets') as $a) {
        $exp = $a['warrantyExpiry'] ?? '';
        if ($exp === '') continue;
        $expT = strtotime($exp);
        if ($expT === false) continue;
        $daysLeft = (int)round(($expT - $todayT) / 86400);
        if ($daysLeft <= $days) { $a['daysLeft'] = $daysLeft; $out[] = $a; }
    }
    usort($out, fn($a, $b) => $a['daysLeft'] <=> $b['daysLeft']);
    return $out;
}

/** Record by id, only when it belongs to the active company. */
function stock_own(string $coll, ?string $id): ?array {
    $r = db_find($coll, $id);
    if (!$r || ($r['companyId'] ?? null) !== (current_company()['id'] ?? '')) return null;
    return $r;
}

/** Record id from ?id= or the legacy STATE name (e.g. rawDetailId). */
function stock_req_id(string ...$names): string {
    foreach (array_merge(['id'], $names) as $n) {
        $v = $_POST[$n] ?? $_GET[$n] ?? '';
        if (is_string($v) && $v !== '') return trim($v);
    }
    return '';
}

/** Plain number as JS would print it (no grouping). */
function stock_n($n): string {
    return (string)(($n ?? 0) + 0);
}

/** toLocaleString('en-IN') equivalent. */
function stock_in($n): string {
    return indian_number((float)($n ?? 0), 3);
}

function stock_truthy($v): bool {
    return $v !== null && $v !== '' && (float)$v != 0;
}

/** Status of a raw material: 'low' | 'high' | 'ok'. */
function stock_raw_state(array $r): string {
    $cs = $r['currentStock'] ?? 0;
    if ($cs <= ($r['reorderLevel'] ?? 0)) return 'low';
    if (stock_truthy($r['highStockLevel'] ?? null) && $cs >= $r['highStockLevel']) return 'high';
    return 'ok';
}

function stock_fin_state(array $f): string {
    $cs = $f['currentStock'] ?? 0;
    if (isset($f['lowStockLevel']) && $cs <= $f['lowStockLevel']) return 'low';
    if (stock_truthy($f['highStockLevel'] ?? null) && $cs >= $f['highStockLevel']) return 'high';
    return 'ok';
}

/** Life used percent (0-100) or null when no rated life. */
function stock_life_pct(array $t): ?int {
    if (!stock_truthy($t['ratedLifeHours'] ?? null)) return null;
    return (int)min(100, round(($t['usedLifeHours'] ?? 0) / $t['ratedLifeHours'] * 100));
}

/** Status of a tool: 'low' | 'high' | 'life' | 'ok'. */
function stock_tool_state(array $t): string {
    $cs = $t['currentStock'] ?? 0;
    if ($cs <= ($t['lowStockLevel'] ?? 0)) return 'low';
    if (stock_truthy($t['highStockLevel'] ?? null) && $cs >= $t['highStockLevel']) return 'high';
    $p = stock_life_pct($t);
    if ($p !== null && $p >= 90) return 'life';
    return 'ok';
}

function stock_state_badge(string $s): string {
    return match ($s) {
        'low' => '<span class="badge-pp badge-red">LOW STOCK</span>',
        'high' => '<span class="badge-pp badge-amber">HIGH STOCK</span>',
        'life' => '<span class="badge-pp badge-red">LIFE END</span>',
        default => '<span class="badge-pp badge-green">OK</span>',
    };
}

function stock_state_text(string $s): string {
    return ['low' => 'LOW STOCK', 'high' => 'HIGH STOCK', 'life' => 'LIFE END'][$s] ?? 'OK';
}

/** The label/value grid used by the detail pages. $rows = [[label, html-value], ...] */
function stock_detail_grid(array $rows): string {
    $html = '<div class="row g-3" style="font-size:13.5px">';
    foreach ($rows as [$label, $val]) {
        $html .= '<div class="col-sm-6"><div style="font-size:11.5px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:0.3px;margin-bottom:2px">'
              . $label . '</div><div>' . $val . '</div></div>';
    }
    return $html . '</div>';
}

function stock_file_size_label($bytes): string {
    $bytes = (float)$bytes;
    if ($bytes < 1024) return (int)$bytes . ' B';
    if ($bytes < 1024 * 1024) return number_format($bytes / 1024, 1, '.', '') . ' KB';
    return number_format($bytes / 1024 / 1024, 1, '.', '') . ' MB';
}

/**
 * Turn uploaded $_FILES[$field] (multiple) into attachment records like the legacy FileReader did.
 * Returns [records, errors].
 */
function stock_read_uploads(string $field): array {
    $out = [];
    $errors = [];
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'])) return [$out, $errors];
    foreach ($f['name'] as $i => $name) {
        $err = $f['error'][$i];
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        $name = basename(str_replace('\\', '/', (string)$name));
        if (mb_strlen($name) > 150) $name = mb_substr($name, 0, 100) . '.' . pathinfo($name, PATHINFO_EXTENSION);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || ($err === UPLOAD_ERR_OK && $f['size'][$i] > 2 * 1024 * 1024)) {
            $errors[] = 'File "' . $name . '" is larger than the 2 MB limit.';
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            $errors[] = 'File "' . $name . '" failed to upload. Please try again.';
            continue;
        }
        if ($f['size'][$i] === 0) {
            $errors[] = 'File "' . $name . '" is empty.';
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, STOCK_ALLOWED_EXT, true)) {
            $errors[] = 'File "' . $name . '" has an unsupported type.';
            continue;
        }
        $tmp = $f['tmp_name'][$i];
        if (!is_uploaded_file($tmp)) continue;
        $mime = function_exists('mime_content_type') ? (mime_content_type($tmp) ?: 'application/octet-stream') : 'application/octet-stream';
        $out[] = [
            'name' => $name,
            'type' => $mime,
            'size' => (int)$f['size'][$i],
            'dataUrl' => 'data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($tmp)),
            'uploadDate' => today(),
        ];
    }
    return [$out, $errors];
}

/** Stream an attachment (data-URL) to the browser and exit. $inline = preview. */
function stock_stream_attachment(array $att, bool $inline): void {
    if (!preg_match('/^data:([^;,]*)(;base64)?,(.*)$/s', (string)($att['dataUrl'] ?? ''), $m)) {
        http_response_code(404);
        exit('Attachment not available');
    }
    $mime = strtolower($m[1] ?: 'application/octet-stream');
    $bin = $m[2] ? base64_decode($m[3]) : rawurldecode($m[3]);
    // previewable types are decided by the file extension (stored mime can be wrong/unsafe); everything else downloads
    $extMap = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8'];
    $ext = strtolower(pathinfo((string)($att['name'] ?? ''), PATHINFO_EXTENSION));
    $safeInline = isset($extMap[$ext]);
    if ($safeInline) $mime = $extMap[$ext];
    $show = $inline && $safeInline;
    if (!$show) $mime = 'application/octet-stream';
    $fn = preg_replace('/[^A-Za-z0-9._ -]/', '_', (string)($att['name'] ?? 'file'));
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . ($show ? 'inline' : 'attachment') . '; filename="' . $fn . '"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}

/**
 * Validate a non-negative number from POST. Blank => $blank (null or 0). Adds to $errors on bad input.
 * $max is the largest value the DB column can hold.
 */
function stock_num(string $key, string $label, float $max, array &$errors, ?float $blank = 0.0): ?float {
    $v = post($key);
    if ($v === '') return $blank;
    if (!is_numeric($v) || !is_finite((float)$v)) { $errors[] = $label . ' must be a number'; return $blank; }
    $n = (float)$v;
    if ($n < 0) { $errors[] = $label . ' cannot be negative'; return $blank; }
    if ($n > $max) { $errors[] = $label . ' is too large (max ' . number_format($max, 0, '.', ',') . ')'; return $blank; }
    return round($n, 2);
}

/** Required/limited text from POST. */
function stock_text(string $key, string $label, int $max, array &$errors, bool $required = false): string {
    $v = post($key);
    if ($required && $v === '') { $errors[] = $label . ' is required'; return $v; }
    if (mb_strlen($v) > $max) { $errors[] = $label . ' must be at most ' . $max . ' characters'; }
    return $v;
}

/** Valid Y-m-d (or blank). */
function stock_date(string $key, string $label, array &$errors): string {
    $v = post($key);
    if ($v === '') return '';
    $d = DateTime::createFromFormat('Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v || (int)$d->format('Y') < 1900 || (int)$d->format('Y') > 2100) {
        $errors[] = $label . ' is not a valid date';
        return '';
    }
    return $v;
}

function stock_flash_errors(array $errors): void {
    foreach ($errors as $e) flash_error($e);
}

/** True when the request body exceeded post_max_size (PHP then empties $_POST/$_FILES). */
function stock_post_overflow(): bool {
    return is_post() && !$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
}

/** Bytes the DB accepts per statement (max_allowed_packet), with a safety margin for the rest of the query. */
function stock_packet_limit(): int {
    static $lim = null;
    if ($lim === null) {
        try {
            $lim = (int)get_pdo()->query('SELECT @@max_allowed_packet')->fetchColumn();
        } catch (Throwable $e) {
            $lim = 1048576;
        }
    }
    return max(0, $lim - 64 * 1024);
}

/**
 * db_save that never fatals: returns null on success or a user-facing error message.
 * The record's JSON is written twice by the query (bound once), so check size first.
 */
function stock_try_save(string $coll, array $rec): ?string {
    $json = json_encode($rec, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json !== false && strlen($json) > stock_packet_limit()) {
        return 'The attachments are too large to store in the database (' . stock_file_size_label(strlen($json))
             . ' of ' . stock_file_size_label(stock_packet_limit()) . ' allowed per record). Remove or shrink some files and try again.';
    }
    try {
        db_save($coll, $rec);
    } catch (PDOException $e) {
        error_log('stock_try_save(' . $coll . '): ' . $e->getMessage());
        $m = $e->getMessage();
        if (stripos($m, 'max_allowed_packet') !== false || stripos($m, 'gone away') !== false) {
            return 'The record is too large for the database (max_allowed_packet). Remove or shrink the attachments.';
        }
        return 'Could not save the record. Please check the values and try again.';
    }
    return null;
}

