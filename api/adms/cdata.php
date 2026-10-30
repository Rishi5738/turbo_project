<?php
/**
 * ADMS/iClock push receiver — the eSSL device (Cloud Server Setting) posts here directly.
 * Reached via the routing shim at htdocs/iclock/cdata.php, since the device's protocol
 * always calls a fixed "/iclock/cdata" path with no configurable subfolder.
 *
 * GET  ?SN=<serial>            -> initial handshake; must reply with the plain-text ADMS
 *      option block or the device will not start pushing.
 * POST ?SN=<serial>&table=ATTLOG -> body is one punch per line, tab-separated:
 *      PIN<TAB>YYYY-MM-DD HH:MM:SS<TAB>status<TAB>verify<TAB>...; must reply exactly "OK"
 *      or the device resends the same data forever.
 * POST ?table=<anything else>  -> accepted, ignored (USER/OPERLOG/FACE rows etc).
 */
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/modules/biometric.php';

header('Content-Type: text/plain');

$sn = trim($_GET['SN'] ?? 'unknown');
if ($sn !== '' && $sn !== 'unknown') {
    bio_device_seen($sn); // auto-register/mark-connected — powers the Manage Devices list
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo "GET OPTION FROM: $sn\r\n";
    echo "Stamp=9999\r\n";
    echo "OpStamp=9999\r\n";
    echo "ErrorDelay=30\r\n";
    echo "Delay=30\r\n";
    echo "TransTimes=00:00;14:05\r\n";
    echo "TransInterval=1\r\n";
    echo "TransFlag=1111000000\r\n";
    echo "Realtime=1\r\n";
    echo "Encrypt=0\r\n";
    exit;
}

$table = trim($_GET['table'] ?? '');
if ($table !== 'ATTLOG') {
    echo 'OK';
    exit;
}

$body = trim(file_get_contents('php://input'));
if ($body === '') {
    echo 'OK';
    exit;
}

foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
    $line = trim($line);
    if ($line === '') continue;
    $fields = preg_split('/\t/', $line);
    $pin = trim($fields[0] ?? '');
    $timestampRaw = trim($fields[1] ?? '');
    if ($pin === '' || $timestampRaw === '' || !strtotime($timestampRaw)) {
        error_log("ADMS cdata (turboproject2): could not parse ATTLOG line '$line'");
        continue;
    }
    $time = date('Y-m-d H:i:s', strtotime($timestampRaw));
    $status = isset($fields[2]) && ctype_digit($fields[2]) ? (int)$fields[2] : null;
    $verify = isset($fields[3]) && ctype_digit($fields[3]) ? (int)$fields[3] : null;

    try {
        bio_ingest_punch($sn, $pin, $time, $verify, $status);
    } catch (Throwable $e) {
        error_log('ADMS cdata (turboproject2): failed to record punch for PIN ' . $pin . ': ' . $e->getMessage());
    }
}

echo 'OK';
