<?php
/**
 * ADMS polling endpoint: the device calls this periodically asking "any commands queued for
 * me?" We hand back any 'pending' rows in biometric_commands (e.g. enroll/update an employee's
 * name on the device), one per line as "C:<id>:<command>", and mark them 'sent'. The device
 * later reports the result to devicecmd.php.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';

header('Content-Type: text/plain');

$sn = trim($_GET['SN'] ?? '');
if ($sn === '') { echo 'OK'; exit; }

$pdo = get_pdo();
$stmt = $pdo->prepare("SELECT id, command FROM biometric_commands WHERE deviceSn = ? AND status = 'pending' ORDER BY id ASC LIMIT 20");
$stmt->execute([$sn]);
$rows = $stmt->fetchAll();

if (!$rows) {
    echo 'OK';
    exit;
}

$ids = array_column($rows, 'id');
$pdo->prepare('UPDATE biometric_commands SET status = ?, sentAt = NOW() WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
    ->execute(array_merge(['sent'], $ids));

foreach ($rows as $r) {
    echo 'C:' . $r['id'] . ':' . $r['command'] . "\r\n";
}
