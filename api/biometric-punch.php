<?php
/**
 * POST /api/biometric-punch.php
 * Receives a single punch record from the Python biometric service.
 * Inserts into biometric_punches; returns 409 on duplicate.
 *
 * Body (JSON):
 *   deviceSn, bioUserId, punchTime, verifyMode, inOutState, direction
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json');

// Accept only POST with a JSON body
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);

if (empty($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Empty or invalid JSON body']);
    exit;
}

// ── Required fields ──────────────────────────
$required = ['deviceSn', 'bioUserId', 'punchTime', 'direction'];
foreach ($required as $field) {
    if (empty($data[$field])) {
        http_response_code(400);
        echo json_encode(['error' => "Missing field: $field"]);
        exit;
    }
}

$deviceSn   = trim($data['deviceSn']);
$bioUserId  = trim($data['bioUserId']);
$punchTime  = trim($data['punchTime']);
$verifyMode = isset($data['verifyMode']) ? (int)$data['verifyMode'] : null;
$inOutState = isset($data['inOutState']) ? (int)$data['inOutState'] : null;
$direction  = in_array($data['direction'], ['in','out']) ? $data['direction'] : null;

// Validate datetime
if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $punchTime)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid punchTime format. Expected: YYYY-MM-DD HH:MM:SS']);
    exit;
}

// ── Lookup employee & company by bioUserId ────
$pdo = get_pdo();

$empStmt = $pdo->prepare(
    "SELECT e.id AS empId, e.company_id AS companyId
       FROM employees e
      WHERE e.bio_user_id = :uid
      LIMIT 1"
);
$empStmt->execute([':uid' => $bioUserId]);
$emp = $empStmt->fetch();

$empId     = $emp['empId']     ?? null;
$companyId = $emp['companyId'] ?? null;

// ── Insert (duplicate key → 409) ─────────────
$sql = "INSERT INTO biometric_punches
           (deviceSn, bioUserId, punchTime, verifyMode, inOutState, direction, empId, companyId)
        VALUES
           (:sn, :uid, :pt, :vm, :ios, :dir, :eid, :cid)";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':sn'  => $deviceSn,
        ':uid' => $bioUserId,
        ':pt'  => $punchTime,
        ':vm'  => $verifyMode,
        ':ios' => $inOutState,
        ':dir' => $direction,
        ':eid' => $empId,
        ':cid' => $companyId,
    ]);

    http_response_code(201);
    echo json_encode([
        'status'    => 'saved',
        'id'        => $pdo->lastInsertId(),
        'empId'     => $empId,
        'companyId' => $companyId,
    ]);

} catch (PDOException $e) {
    if ($e->getCode() === '23000') {   // duplicate key (UNIQUE KEY uniq_punch)
        http_response_code(409);
        echo json_encode(['status' => 'duplicate']);
    } else {
        error_log('biometric-punch.php DB error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Database error']);
    }
}
