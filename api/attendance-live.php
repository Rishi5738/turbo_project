<?php
/**
 * GET /api/attendance-live.php
 * Returns today's attendance rows + KPI counts as JSON.
 * Polled every few seconds by the Daily tab to update the UI without a page reload.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_once __DIR__ . '/../includes/modules/biometric.php';

header('Content-Type: application/json');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'not logged in']);
    exit;
}

$co       = current_company();
$today    = DEMO_TODAY;
$emps     = db_scoped('employees');
$att      = db_scoped('attendance');
$shiftHrs = (float)($co['shiftHours'] ?? 12);

$todayAtt = array_values(array_filter($att, fn($a) => ($a['date'] ?? '') === $today));

// Index attendance by empId
$attByEmp = [];
foreach ($todayAtt as $a) $attByEmp[$a['empId'] ?? ''] = $a;

// Show ALL employees with a bioId + any others who have attendance today
$empIndex = [];
foreach ($emps as $e) $empIndex[$e['id']] = $e;

$list = [];
$shownIds = [];
foreach ($emps as $e) {
    if ((string)($e['bioId'] ?? '') === '') continue;
    $shownIds[$e['id']] = true;
    $list[] = $attByEmp[$e['id']] ?? ['empId' => $e['id'], 'date' => $today,
        'inTime' => '', 'outTime' => '', 'hoursWorked' => 0, 'otHours' => 0,
        'status' => 'absent', 'source' => '', 'geoVerified' => false];
}
foreach ($todayAtt as $a) {
    if (isset($shownIds[$a['empId'] ?? ''])) continue;
    $list[] = $a;
}

$present = count(array_filter($list, fn($a) => ($a['status'] ?? '') === 'present'));
$absent  = count(array_filter($list, fn($a) => ($a['status'] ?? '') === 'absent'));
$ot      = array_sum(array_map(fn($a) => $a['otHours'] ?? 0, $list));

$pdo = get_pdo();

$rows = [];
foreach ($list as $a) {
    $e = $empIndex[$a['empId'] ?? ''] ?? null;
    if (!$e) continue;
    $otH = (float)($a['otHours'] ?? 0);

    // Last accepted punch direction → drives Checked In / Checked Out status
    $dStmt = $pdo->prepare(
        'SELECT direction FROM biometric_punches WHERE empId = ? AND DATE(punchTime) = ? AND direction IS NOT NULL ORDER BY punchTime DESC LIMIT 1'
    );
    $dStmt->execute([$a['empId'], $a['date'] ?? '']);
    $lastDir = $dStmt->fetchColumn() ?: '';
    // No biometric scanner punch today (web geo-clock-in only, or no punch at all yet) — fall back
    // to the attendance row's own in/out columns instead of defaulting to "Checked Out".
    if ($lastDir === '') $lastDir = !empty($a['outTime']) ? 'out' : (!empty($a['inTime']) ? 'in' : '');

    $rows[] = [
        'empId'         => $a['empId'] ?? '',
        'name'          => $e['name']  ?? '',
        'bioId'         => $e['bioId'] ?? '',
        'date'          => $a['date']  ?? $today,
        'inTime'        => $a['inTime']  ?? '',
        'outTime'       => $a['outTime'] ?? '',
        'hoursWorked'   => round((float)($a['hoursWorked'] ?? 0), 1),
        'otHours'       => round((float)($a['otHours']     ?? 0), 1),
        'source'        => $a['source'] ?? '',
        'geoVerified'   => !empty($a['geoVerified']),
        'lastDirection' => $lastDir,
        'status'        => $a['status'] ?? 'absent',
    ];
}

usort($rows, function ($a, $b) {
    $timeA = $a['outTime'] ?: ($a['inTime'] ?: '');
    $timeB = $b['outTime'] ?: ($b['inTime'] ?: '');
    if ($timeA !== '' && $timeB !== '') {
        $cmp = strcmp($timeB, $timeA);
        if ($cmp !== 0) return $cmp;
    } elseif ($timeB !== '') {
        return 1;
    } elseif ($timeA !== '') {
        return -1;
    }
    return strnatcasecmp((string)($b['empId'] ?? ''), (string)($a['empId'] ?? ''));
});

echo json_encode([
    'present'    => $present,
    'absent'     => $absent,
    'otHours'    => round($ot, 1),
    'empCount'   => count($emps),
    'shiftHours' => $shiftHrs,
    'rows'       => $rows,
    'ts'         => time(),
]);
