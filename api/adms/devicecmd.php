<?php
/**
 * ADMS command-result endpoint: the device reports back the outcome of a command we queued
 * (from getrequest.php) as ID=<our command id>&Return=<0 ok, non-zero error>. Marks it done/failed.
 */
require_once __DIR__ . '/../../includes/bootstrap.php';

header('Content-Type: text/plain');

$id = (int)($_REQUEST['ID'] ?? 0);
$return = $_REQUEST['Return'] ?? null;

if ($id > 0) {
    $status = ($return === null || (string)$return === '0') ? 'done' : 'failed';
    get_pdo()->prepare("UPDATE biometric_commands SET status = ?, ackAt = NOW() WHERE id = ? AND status = 'sent'")
        ->execute([$status, $id]);
}

echo 'OK';
