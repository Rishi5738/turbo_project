<?php
/**
 * General-purpose helpers shared by every page: escaping, formatting, URLs,
 * redirects, flash messages, CSRF and request input.
 */

/** HTML-escape (the PHP twin of the old esc()). null => ''. */
function h($s): string {
    if ($s === null) return '';
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** The only GST % rates selectable anywhere in the app (Purchase Orders, Sale Orders, Invoices). */
const GST_RATE_OPTIONS = [0, 5, 12, 18, 28];

/** <option> list for a GST % dropdown. $selected may be '' (no selection) or any numeric string/float;
 *  a legacy/custom value outside GST_RATE_OPTIONS (e.g. from data saved before this dropdown existed)
 *  is kept as its own selected option instead of being silently discarded or snapped to the nearest rate. */
function gst_rate_options_html($selected = ''): string {
    $selRaw = trim((string)$selected);
    $selNum = $selRaw === '' ? null : (float)$selRaw;
    $html = '<option value="">—</option>';
    $matched = false;
    foreach (GST_RATE_OPTIONS as $rate) {
        $isSel = $selNum !== null && abs($selNum - $rate) < 0.0001;
        if ($isSel) $matched = true;
        $html .= '<option value="' . $rate . '"' . ($isSel ? ' selected' : '') . '>' . $rate . '%</option>';
    }
    if ($selNum !== null && !$matched) {
        $html .= '<option value="' . h($selRaw) . '" selected>' . h($selRaw) . '%</option>';
    }
    return $html;
}

/** Indian digit grouping: 1234567.5 => "12,34,567.5" (max $dec decimals, trailing zeros trimmed
 *  unless $trim is false, which always shows exactly $dec decimals — e.g. for a money column where
 *  some rows legitimately have paise (a 50/50 CGST+SGST split of an odd total) and others don't;
 *  trimming there would show "9,977.5" next to "1,10,860", which reads as a formatting bug). */
function indian_number($n, int $dec = 2, bool $trim = true): string {
    $n = (float)$n;
    $neg = $n < 0;
    $s = number_format(abs($n), $dec, '.', '');
    if ($trim && str_contains($s, '.')) $s = rtrim(rtrim($s, '0'), '.');
    [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');
    if (strlen($int) > 3) {
        $last3 = substr($int, -3);
        $rest = substr($int, 0, -3);
        $int = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3;
    }
    return ($neg ? '-' : '') . $int . ($frac !== '' ? '.' . $frac : '');
}

/** Rupee amount, e.g. inr(125000) => "₹1,25,000". */
function inr($n): string {
    return '₹' . indian_number((float)$n);
}

/** Rupee amount, always exactly 2 decimals (no trimming) — for a table column where paise rows
 *  (e.g. a split tax amount) must line up with whole-rupee rows instead of looking inconsistent. */
function inr2($n): string {
    return '₹' . indian_number((float)$n, 2, false);
}

/** 2026-08-30 => "30 Aug 2026"; empty => "-". */
function fmt_date($d): string {
    if (!$d) return '-';
    $t = strtotime((string)$d);
    return $t ? date('d M Y', $t) : '-';
}

function today(): string {
    return date('Y-m-d');
}

function add_days(?string $date, int $days): string {
    if (!$date) return '';
    $t = strtotime($date . ' 00:00:00');
    return $t ? date('Y-m-d', strtotime("$days days", $t)) : '';
}

/** Unique-ish record id: uid('SO') => "SO-K3F9A1234". */
function uid(string $prefix): string {
    return $prefix . '-' . strtoupper(substr(base_convert((string)random_int(36 ** 4, 36 ** 5 - 1), 10, 36), 0, 5)) . substr((string)(int)(microtime(true) * 1000), -4);
}

/** URL of a page: url('saleorderdetail', ['id' => 'SO-1']) => /turboproject/pages/saleorderdetail.php?id=SO-1 */
function url(string $view, array $params = []): string {
    return BASE_URL . '/pages/' . $view . '.php' . ($params ? '?' . http_build_query($params) : '');
}

/** URL of a static asset, e.g. asset('css/style.css'). */
function asset(string $path): string {
    return BASE_URL . '/assets/' . ltrim($path, '/');
}

function redirect(string $to): void {
    header('Location: ' . $to);
    exit;
}

/** Remove one or more keys from the current page's query string, keep the rest. */
function self_url(array $set = [], array $remove = []): string {
    $q = $_GET;
    foreach ($remove as $k) unset($q[$k]);
    foreach ($set as $k => $v) $q[$k] = $v;
    return strtok($_SERVER['REQUEST_URI'], '?') . ($q ? '?' . http_build_query($q) : '');
}

/* ---------- request input ---------- */

function is_post(): bool {
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

/** Trimmed string from $_POST (or $default). */
function post(string $key, string $default = ''): string {
    $v = $_POST[$key] ?? $default;
    return is_array($v) ? $default : trim((string)$v);
}

/** Numeric value from $_POST (empty => $default). */
function post_num(string $key, float $default = 0): float {
    $v = post($key);
    return is_numeric($v) ? (float)$v : $default;
}

/** Trimmed string from $_GET. */
function get(string $key, string $default = ''): string {
    $v = $_GET[$key] ?? $default;
    return is_array($v) ? $default : trim((string)$v);
}

/* ---------- flash messages (replace the old toast()) ---------- */

function flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function flash_success(string $message): void { flash('success', $message); }
function flash_error(string $message): void { flash('error', $message); }

/** Outputs and clears queued flash messages as popup toast cards (called by the layout). */
function flash_render(): void {
    $list = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    if (!$list) return;
    $meta = ['success' => ['fa-circle-check', 'Success'], 'error' => ['fa-circle-exclamation', 'Error']];
    echo '<div class="pp-toasts" role="status" aria-live="polite">';
    foreach ($list as $f) {
        $t = isset($meta[$f['type']]) ? $f['type'] : 'info';
        [$icon, $title] = $meta[$t] ?? ['fa-circle-info', 'Notice'];
        echo '<div class="pp-toast pp-toast-' . h($t) . '"><i class="fa-solid ' . $icon . ' pp-toast-icon"></i>'
            . '<div class="pp-toast-body"><div class="pp-toast-title">' . $title . '</div><div class="pp-toast-msg">' . h($f['message']) . '</div></div>'
            . '<button type="button" class="pp-toast-x" aria-label="Close" onclick="this.parentNode.remove()"><i class="fa-solid fa-xmark"></i></button>'
            . '<span class="pp-toast-bar"></span></div>';
    }
    echo '</div>';
}

/* ---------- CSRF ---------- */

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

/** Hidden input — put inside every <form method="post">. */
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

/** Call at the top of every POST handler; aborts with 400 if the token is missing/wrong. */
function csrf_verify(): void {
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        die('Invalid or expired form. Go back, refresh the page and try again.');
    }
}

/* ---------- JSON API helpers ---------- */

/** Send a JSON success response and stop execution. */
function json_response(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

/** Send a JSON error response and stop execution. Compatible with db.php's function_exists('json_error') fallback. */
function json_error(string $message, int $code = 400, array $extra = []): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(array_merge(['error' => $message], $extra));
    exit;
}

/** Decoded JSON request body, or [] if not JSON / empty. */
function json_body(): array {
    static $body = null;
    if ($body === null) {
        $raw = file_get_contents('php://input');
        $decoded = $raw !== false && $raw !== '' ? json_decode($raw, true) : null;
        $body = is_array($decoded) ? $decoded : [];
    }
    return $body;
}

/** CSRF check for JSON API endpoints: header X-CSRF-Token, falling back to a "csrf" field in the JSON body. */
function csrf_verify_api(): void {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if ($token === '') $token = (string)(json_body()['csrf'] ?? '');
    if (!hash_equals(csrf_token(), $token)) {
        json_error('Invalid or expired session token.', 403);
    }
}

/** Status text like "in-progress" => "IN-PROGRESS" for badges. */
function upper($s): string {
    return strtoupper((string)$s);
}

/** Sum of $field over rows. */
function sum_by(array $rows, string $field): float {
    return array_reduce($rows, fn($c, $r) => $c + (float)($r[$field] ?? 0), 0.0);
}

/* ---------- Input validation helpers ---------- */

/**
 * Validate Indian 10-digit mobile/phone number (numbers only, exactly 10 digits).
 * Returns null if valid, or an error message string if invalid.
 */
function validate_phone(?string $phone, bool $required = false, string $label = 'Phone number'): ?string {
    $p = trim((string)$phone);
    if ($p === '') {
        return $required ? $label . ' is required' : null;
    }
    if (!preg_match('/^[0-9]{10}$/', $p)) {
        return $label . ' must be exactly 10 digits (numbers only)';
    }
    return null;
}

/**
 * Validate email address format.
 * Returns null if valid, or an error message string if invalid.
 */
function validate_email(?string $email, bool $required = false, string $label = 'Email'): ?string {
    $e = trim((string)$email);
    if ($e === '') {
        return $required ? $label . ' is required' : null;
    }
    if (!filter_var($e, FILTER_VALIDATE_EMAIL) || !preg_match('/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $e)) {
        return 'Please enter a valid email address';
    }
    return null;
}

/**
 * Validate Indian PAN format (5 uppercase letters, 4 digits, 1 uppercase letter).
 * Returns null if valid, or an error message string if invalid.
 */
function validate_pan(?string $pan, bool $required = false, string $label = 'PAN'): ?string {
    $p = strtoupper(trim((string)$pan));
    if ($p === '') {
        return $required ? $label . ' is required' : null;
    }
    if (!preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]{1}$/', $p)) {
        return 'Invalid PAN format. PAN must be 10 characters (e.g. ABCDE1234F: 5 letters, 4 digits, 1 letter)';
    }
    return null;
}

/**
 * Validate Indian GSTIN format (15 characters: 2 digits, 5 letters, 4 digits, 1 letter, 1 alphanumeric, Z, 1 alphanumeric).
 * Returns null if valid, or an error message string if invalid.
 */
function validate_gstin(?string $gstin, bool $required = false, string $label = 'GSTIN'): ?string {
    $g = strtoupper(trim((string)$gstin));
    if ($g === '') {
        return $required ? $label . ' is required' : null;
    }
    if ($g === 'URP') {
        return null; // Unregistered person accepted in e-way bill
    }
    if (!preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/', $g)) {
        return 'Invalid GSTIN format. GSTIN must be 15 characters (e.g. 33AAAAA0000A1Z5)';
    }
    return null;
}

/**
 * Validate Indian PIN code (exactly 6 digits).
 * Returns null if valid, or an error message string if invalid.
 */
function validate_pincode(?string $pin, bool $required = false, string $label = 'Pincode'): ?string {
    $p = trim((string)$pin);
    if ($p === '') {
        return $required ? $label . ' is required' : null;
    }
    if (!preg_match('/^[0-9]{6}$/', $p)) {
        return $label . ' must be exactly 6 digits';
    }
    return null;
}

/**
 * Validate a required text field is present (non-empty after trim).
 * Returns null if valid, or an error message string if invalid.
 */
function validate_required(?string $value, string $label = 'This field'): ?string {
    $v = trim((string)$value);
    return $v === '' ? $label . ' is required' : null;
}

/**
 * Validate a date string (Y-m-d, or any format strtotime() understands).
 * Returns null if valid, or an error message string if invalid.
 */
function validate_date($date, bool $required = false, string $label = 'Date'): ?string {
    $d = trim((string)$date);
    if ($d === '') {
        return $required ? $label . ' is required' : null;
    }
    $t = strtotime($d);
    if ($t === false) {
        return $label . ' is not a valid date';
    }
    // Reject anything that doesn't round-trip (e.g. 2024-02-31 silently rolling to 2024-03-02).
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m) && !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return $label . ' is not a valid date';
    }
    return null;
}

/**
 * Validate a quantity/amount value: must be numeric and positive (> 0).
 * Pass $integer = true for fields that must be whole numbers (e.g. piece counts).
 * Returns null if valid, or an error message string if invalid.
 */
function validate_qty($value, bool $required = false, string $label = 'Quantity', bool $integer = false): ?string {
    $v = trim((string)$value);
    if ($v === '') {
        return $required ? $label . ' is required' : null;
    }
    if (!is_numeric($v)) {
        return $label . ' must be a number';
    }
    $n = (float)$v;
    if ($n <= 0) {
        return $label . ' must be greater than zero';
    }
    if ($integer && $n != (int)$n) {
        return $label . ' must be a whole number';
    }
    return null;
}

/**
 * Numeric formatting helper: format as JS would print it (no trailing .0).
 * Defined globally so any module or page can safely format numbers.
 */
if (!function_exists('core_num')) {
    function core_num($v): string {
        $f = (float)$v;
        return $f == (int)$f ? (string)(int)$f : (string)$f;
    }
}
