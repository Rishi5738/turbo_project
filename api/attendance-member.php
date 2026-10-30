<?php
/**
 * GET /api/attendance-member.php?empId=EMP-C1-1
 * Returns today's attendance + every individual punch for one employee.
 * Used by the member detail panel on the Daily tab.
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

$empId = trim($_GET['empId'] ?? '');
if ($empId === '') {
    http_response_code(400);
    echo json_encode(['error' => 'empId required']);
    exit;
}

$today = DEMO_TODAY;

// Re-run direction assignment so the punch log always shows correct IN/OUT alternation.
// This corrects any punches that were stored with the raw device direction (mostly OUT)
// before bio_rebuild_attendance_day() had a chance to set them properly.
$pdo2  = get_pdo();
$tStmt = $pdo2->prepare(
    'SELECT punchTime FROM biometric_punches WHERE empId = ? AND DATE(punchTime) = ? ORDER BY punchTime ASC'
);
$tStmt->execute([$empId, $today]);
$allTimes = array_column($tStmt->fetchAll(), 'punchTime');
if ($allTimes) {
    bio_set_directions_for_day($empId, $today, $allTimes);
}

// Attendance row for today
$att  = db_where('attendance', 'empId', $empId);
$row  = null;
foreach ($att as $a) {
    if (($a['date'] ?? '') === $today) { $row = $a; break; }
}

// Every individual punch from biometric_punches for today
$pdo  = get_pdo();
$stmt = $pdo->prepare(
    'SELECT punchTime, direction, inOutState
       FROM biometric_punches
      WHERE empId = ? AND DATE(punchTime) = ? AND direction IS NOT NULL
      ORDER BY punchTime ASC'
);
$stmt->execute([$empId, $today]);
$punches = $stmt->fetchAll();

$punchLog = [];
$lastInTime  = null;
$lastOutTime = null;
foreach ($punches as $p) {
    $t = substr($p['punchTime'], 11, 5);
    $punchLog[] = [
        'time'      => $t,
        'direction' => $p['direction'],
        'state'     => $p['inOutState'],
    ];
    // Track the most recent IN and most recent OUT punch
    if ($p['direction'] === 'in')  $lastInTime  = $t;
    if ($p['direction'] === 'out') $lastOutTime = $t;
}

// Use latest IN / latest OUT from the punch log so the panel
// updates every time the employee punches in or out again.
$displayIn  = $lastInTime  ?? ($row['inTime']  ?? null);
$displayOut = $lastOutTime ?? ($row['outTime'] ?? null);

// If the last accepted punch was IN (still inside), clear the OUT display
// so it doesn't show a stale earlier OUT while they are currently clocked in.
$lastPunch = end($punches);
if ($lastPunch && ($lastPunch['direction'] ?? '') === 'in') {
    $displayOut = null;
}

echo json_encode([
    'empId'       => $empId,
    'date'        => $today,
    'inTime'      => $displayIn,
    'outTime'     => $displayOut,
    'hoursWorked' => round((float)($row['hoursWorked'] ?? 0), 1),
    'otHours'     => round((float)($row['otHours']     ?? 0), 1),
    'status'      => $row['status']      ?? 'absent',
    'source'      => $row['source']      ?? '',
    'punchLog'    => $punchLog,
]);
