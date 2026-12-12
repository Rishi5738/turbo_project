<?php
/**
 * Dashboard JSON API. GET only — mirrors the exact computation in pages/dashboard.php,
 * reusing core_dashboard_metrics() (and friends) so the numbers never diverge from the
 * server-rendered page. Honors the same dashPeriod + From/To filter params (core_dashboard_period())
 * so a poll from an already-filtered page stays on that same period.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_once __DIR__ . '/../includes/modules/sales.php';

header('Content-Type: application/json');
if (!is_logged_in()) json_error('Not logged in.', 401);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed', 405);
}

$c = current_company();
$period = core_dashboard_period();
$m = core_dashboard_metrics($period);
$isForge = $m['isForge']; $jc = $m['jc']; $pb = $m['pb']; $dates = $m['dates'];
$so = db_scoped('saleOrders'); // live, unfiltered — matches the hero's "open sale orders" badge
$soPeriod = core_dashboard_sale_orders($period);
$lowStock = array_values(array_filter(db_scoped('rawMaterials'), fn($r) => (float)($r['currentStock'] ?? 0) <= (float)($r['reorderLevel'] ?? 0)));
$customers = db_scoped('customers');
// Matches pages/dashboard.php and the Outstanding page's grand total: invoice-based outstanding plus
// each customer's unbilled Sale Order value (net of advances).
$soBalanceByCustomer = [];
foreach (db_scoped('saleOrders') as $so_) {
    $bal = sales_so_uninvoiced_balance($so_);
    if ($bal <= 0.005) continue;
    $cid = $so_['customerId'] ?? '';
    if ($cid === '') continue;
    $soBalanceByCustomer[$cid] = ($soBalanceByCustomer[$cid] ?? 0) + $bal;
}
foreach ($customers as &$cu_) $cu_['totalDue'] = round((float)($cu_['outstanding'] ?? 0) + ($soBalanceByCustomer[$cu_['id']] ?? 0), 2);
unset($cu_);
$outstandingTotal = 0; foreach ($customers as $cu) $outstandingTotal += (float)$cu['totalDue'];
$scrapTotal = core_scrap_total($period);
$att = core_dashboard_attendance($period);
$activeUnits = $isForge ? count($jc) : count($pb);
$unitLabel = $isForge ? 'job cards' : 'production batches';
$openSO = count(array_filter($so, fn($s) => ($s['status'] ?? '') === 'in-progress')); // live
$openSOPeriod = count(array_filter($soPeriod, fn($s) => ($s['status'] ?? '') === 'in-progress'));
$completedPeriod = count($soPeriod) - $openSOPeriod;

$withOutstanding = array_values(array_filter($customers, fn($x) => (float)($x['totalDue'] ?? 0) > 0));
usort($withOutstanding, fn($a, $b) => $b['totalDue'] <=> $a['totalDue']);

$stageNames = stages();
$unitsMini = [];
if ($isForge) {
    foreach ($jc as $j) {
        $entries = $j['stages']['Final Inspection']['entries'] ?? [];
        $produced = 0; foreach ($entries as $e) $produced += (float)($e['qtyPassed'] ?? 0);
        $target = (float)($j['qty'] ?? 0);
        $unitsMini[] = [
            'id' => $j['id'], 'item' => $j['item'] ?? '', 'qty' => $target, 'produced' => $produced,
            'pct' => $target > 0 ? min(100, (int)round($produced / $target * 100)) : 0,
            'currentStage' => (int)($j['currentStage'] ?? 0),
            'currentStageName' => jc_display_stage_name($j),
        ];
    }
} else {
    foreach ($pb as $p) {
        $produced = 0; foreach (($p['entries'] ?? []) as $e) $produced += (float)($e['qtyProduced'] ?? 0);
        $target = (float)($p['targetQty'] ?? 0);
        $unitsMini[] = [
            'id' => $p['id'], 'item' => $p['item'] ?? '', 'qty' => $target, 'produced' => $produced,
            'pct' => $target > 0 ? min(100, (int)round($produced / $target * 100)) : 0,
        ];
    }
}

$lowStockRows = array_map(fn($r) => [
    'name' => $r['name'] ?? '', 'currentStock' => core_num($r['currentStock'] ?? 0), 'reorderLevel' => core_num($r['reorderLevel'] ?? 0),
    'dailyAvg' => core_num($r['dailyAvg'] ?? 0), 'unit' => $r['unit'] ?? '',
], $lowStock);

$topOutstanding = array_map(fn($cu) => ['name' => $cu['name'] ?? '', 'gstin' => $cu['gstin'] ?? '', 'outstanding' => (float)($cu['totalDue'] ?? 0)], $withOutstanding);

$reminderAll = core_so_reminders_list();
$reminders = array_map(fn($r) => [
    'id' => $r['so']['id'] ?? '', 'customer' => $r['cust']['name'] ?? '', 'item' => $r['so']['item'] ?? '',
    'dueDate' => fmt_date($r['dueDate']), 'daysLeft' => $r['daysLeft'],
], array_slice($reminderAll, 0, 6));

$trendLabels = $m['byMonth'] ? array_map(fn($d) => date('M Y', strtotime($d . '-01')), $dates) : array_map('fmt_date', $dates);
$latestEntryFmt = $dates ? ($m['byMonth'] ? date('M Y', strtotime(end($dates) . '-01')) : fmt_date(end($dates))) : null;

json_response([
    'company' => ['name' => $c['name'] ?? '', 'gstin' => $c['gstin'] ?? '', 'isForge' => $isForge],
    'period' => ['type' => $period['type'], 'label' => $period['label']],
    'hero' => [
        'total' => $m['total'], 'activeUnits' => $activeUnits, 'unitLabel' => $unitLabel,
        'latestEntryDate' => $latestEntryFmt,
        'openSO' => $openSO, 'lowStockCount' => count($lowStock),
    ],
    'statRail' => [
        'outstandingTotal' => $outstandingTotal, 'lowStockCount' => count($lowStock), 'scrapTotal' => $scrapTotal,
        'presentToday' => $att['mode'] === 'daily' ? $att['present'] : null,
        'attendanceRatePct' => $att['mode'] === 'daily' ? null : $att['ratePct'],
        'activeEmployees' => $att['activeEmployees'], 'saleOrderCount' => count($soPeriod),
        'reminderOrderCount' => count($reminderAll),
    ],
    'unitsMini' => $unitsMini,
    'stageNames' => $stageNames,
    'lowStock' => $lowStockRows,
    'topOutstanding' => $topOutstanding,
    'reminders' => $reminders,
    'attendance' => $att['list'],
    'trend' => core_dashboard_trend($period, $m['entries']),
    'pipeline' => ['openSO' => $openSOPeriod, 'completed' => $completedPeriod],
]);
