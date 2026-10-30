<?php
// JSON endpoint behind the editable dropdowns (add / rename / delete an option). POST only.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_once __DIR__ . '/../includes/modules/production.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

header('Content-Type: application/json');
function opt_out(array $j, int $code = 200): void { http_response_code($code); echo json_encode($j); exit; }

if (!is_post()) opt_out(['error' => 'POST only'], 405);
if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) opt_out(['error' => 'Session expired, refresh the page.'], 400);

$key = post('key');
$lists = editable_option_lists();
if (!isset($lists[$key])) opt_out(['error' => 'Unknown list'], 400);

$opts = $lists[$key]['get']();
$action = post('action');
$value = preg_replace('/\s+/', ' ', post('value'));
$old = post('old');
$exists = fn($v, $skip = null) => (bool)array_filter($opts, fn($o) => $o !== $skip && mb_strtolower($o) === mb_strtolower($v));

if ($action === 'add' || $action === 'rename') {
    if ($value === '') opt_out(['error' => 'Value cannot be empty'], 422);
}
if ($action === 'add') {
    if ($exists($value)) opt_out(['error' => '"' . $value . '" already exists'], 422);
    $opts[] = $value;
} elseif ($action === 'rename') {
    if (!in_array($old, $opts, true)) opt_out(['error' => 'Option not found'], 404);
    if ($exists($value, $old)) opt_out(['error' => '"' . $value . '" already exists'], 422);
    $opts = array_map(fn($o) => $o === $old ? $value : $o, $opts);
} elseif ($action === 'delete') {
    if (!in_array($old, $opts, true)) opt_out(['error' => 'Option not found'], 404);
    if (count($opts) <= 1) opt_out(['error' => 'At least one option must remain'], 422);
    $opts = array_values(array_filter($opts, fn($o) => $o !== $old));
} else {
    opt_out(['error' => 'Unknown action'], 400);
}

setting_set($lists[$key]['setting'], array_values($opts));
opt_out(['ok' => true, 'options' => array_values($opts)]);
