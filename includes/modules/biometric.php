<?php
/**
 * Turns raw fingerprint-device punches (pushed by the eSSL device's ADMS setting to
 * api/adms/cdata.php) into attendance rows. See api/adms/cdata.php for the receiver.
 */
require_once __DIR__ . '/hrms.php';

/** Employee (any company) whose bioId matches the device user id, or null. */
function bio_find_employee(string $bioUserId): ?array {
    foreach (db_all('employees') as $e) {
        if ((string)($e['bioId'] ?? '') !== '' && (string)$e['bioId'] === $bioUserId) return $e;
    }
    return null;
}

/**
 * Stores one punch (deduped by device+user+time) and, if it matches a known employee,
 * rebuilds that day's attendance row. Returns 'duplicate', 'new-unmatched' or 'new'.
 *
 * Direction is set immediately at insert time from inOutState so the live notification
 * feed fires the instant the punch arrives, without waiting for the full rebuild.
 *   inOutState 0 = Check-In  → 'in'
 *   inOutState 1 = Check-Out → 'out'
 *   NULL / unknown → toggle from the employee's most recent stored punch
 */
function bio_ingest_punch(string $deviceSn, string $bioUserId, string $time, ?int $verify, ?int $state): string {
    $emp = bio_find_employee($bioUserId);

    // Resolve direction immediately so notifications fire without waiting for rebuild
    $direction = null;
    if ($state === 0) {
        $direction = 'in';
    } elseif ($state === 1) {
        $direction = 'out';
    } elseif ($emp) {
        // Fallback: toggle from last known punch for this employee
        $pdo = get_pdo();
        $last = $pdo->prepare(
            'SELECT direction FROM biometric_punches WHERE empId = ? AND direction IS NOT NULL ORDER BY punchTime DESC LIMIT 1'
        );
        $last->execute([$emp['id']]);
        $lastDir = $last->fetchColumn();
        $direction = ($lastDir === 'in') ? 'out' : 'in';
    }

    $stmt = get_pdo()->prepare(
        'INSERT IGNORE INTO biometric_punches
            (deviceSn, bioUserId, punchTime, verifyMode, inOutState, direction, empId, companyId)
         VALUES (:sn, :uid, :time, :verify, :state, :dir, :empId, :companyId)'
    );
    $stmt->execute([
        ':sn'       => $deviceSn,
        ':uid'      => $bioUserId,
        ':time'     => $time,
        ':verify'   => $verify,
        ':state'    => $state,
        ':dir'      => $direction,
        ':empId'    => $emp['id'] ?? null,
        ':companyId'=> $emp['companyId'] ?? null,
    ]);
    if ($stmt->rowCount() === 0) return 'duplicate';
    if (!$emp) return 'new-unmatched';
    bio_rebuild_attendance_day($emp['id'], substr($time, 0, 10));
    return 'new';
}

/**
 * Call after an employee's bioId is set/changed: matches any punches that already arrived
 * before the mapping existed and rebuilds the affected attendance days. Returns days fixed.
 */
function bio_reprocess_unmatched(array $emp): int {
    $bioId = (string)($emp['bioId'] ?? '');
    if ($bioId === '') return 0;

    $pdo = get_pdo();
    $stmt = $pdo->prepare('SELECT DISTINCT DATE(punchTime) AS d FROM biometric_punches WHERE bioUserId = ? AND empId IS NULL');
    $stmt->execute([$bioId]);
    $dates = array_column($stmt->fetchAll(), 'd');
    if (!$dates) return 0;

    $pdo->prepare('UPDATE biometric_punches SET empId = ?, companyId = ? WHERE bioUserId = ? AND empId IS NULL')
        ->execute([$emp['id'], $emp['companyId'] ?? '', $bioId]);

    foreach ($dates as $date) bio_rebuild_attendance_day($emp['id'], $date);
    return count($dates);
}

/** Two scans closer together than this are treated as one accidental double-tap, not In+Out. */
const BIO_PUNCH_DEBOUNCE_SEC = 3;

/* ---------- device registry (Attendance > Manage Devices) ---------- */

/** A device is "connected" if it has talked to us within this window. */
const BIO_ONLINE_WINDOW_MIN = 10;

/** All known devices, each annotated with a live 'connected' flag. */
function bio_devices(): array {
    $rows = get_pdo()->query('SELECT * FROM biometric_devices ORDER BY name')->fetchAll();
    foreach ($rows as &$r) {
        $r['connected'] = $r['lastSyncAt'] !== null
            && (time() - strtotime($r['lastSyncAt'])) <= BIO_ONLINE_WINDOW_MIN * 60;
    }
    return $rows;
}

function bio_device_find(int $id): ?array {
    $stmt = get_pdo()->prepare('SELECT * FROM biometric_devices WHERE id = ?');
    $stmt->execute([$id]);
    $r = $stmt->fetch();
    return $r ?: null;
}

/** Called from api/adms/cdata.php on every contact: auto-registers a new device or marks it online. */
function bio_device_seen(string $sn): void {
    $pdo = get_pdo();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (str_starts_with($ip, '::ffff:')) $ip = substr($ip, 7); // IPv4-mapped IPv6 -> plain IPv4

    $stmt = $pdo->prepare('SELECT id FROM biometric_devices WHERE deviceSn = ?');
    $stmt->execute([$sn]);
    if ($stmt->fetch()) {
        // Keep the IP current — a device can get a new address (DHCP renewal, router reset, etc).
        $pdo->prepare('UPDATE biometric_devices SET ip = ?, lastSyncAt = NOW() WHERE deviceSn = ?')->execute([$ip, $sn]);
        return;
    }
    $pdo->prepare('INSERT INTO biometric_devices (name, deviceSn, ip, port, lastSyncAt) VALUES (?, ?, ?, ?, NOW())')
        ->execute(['Biometric Scanner', $sn, $ip, 4370]);
}

/** Add or edit a device from the Manage Devices UI. */
function bio_device_save(?int $id, string $name, string $sn, string $ip, int $port, string $location, string $companyId): void {
    $pdo = get_pdo();
    if ($id) {
        $pdo->prepare('UPDATE biometric_devices SET name=?, deviceSn=?, ip=?, port=?, location=?, companyId=? WHERE id=?')
            ->execute([$name, $sn, $ip, $port, $location, $companyId, $id]);
    } else {
        $pdo->prepare('INSERT INTO biometric_devices (name, deviceSn, ip, port, location, companyId) VALUES (?,?,?,?,?,?)')
            ->execute([$name, $sn, $ip, $port, $location, $companyId]);
    }
}

function bio_device_delete(int $id): void {
    get_pdo()->prepare('DELETE FROM biometric_devices WHERE id = ?')->execute([$id]);
}

/**
 * Queues a "DATA UPDATE USERINFO" ADMS command on every known device so the employee's
 * name/PIN gets enrolled/updated next time each device polls api/adms/getrequest.php
 * (typically within its poll interval — usually under a minute).
 */
function bio_push_employee_to_device(array $emp): void {
    $bioId = (string)($emp['bioId'] ?? '');
    if ($bioId === '') return;
    $devices = get_pdo()->query('SELECT deviceSn FROM biometric_devices')->fetchAll();
    if (!$devices) return;

    $name = str_replace("\t", ' ', (string)($emp['name'] ?? ''));
    $cmd = "DATA UPDATE USERINFO PIN=$bioId\tName=$name\tPri=0\tPasswd=\tCard=\tGrp=1\tTZ=0000000000000000\tVerify=0";
    $insert = get_pdo()->prepare('INSERT INTO biometric_commands (deviceSn, command, empId) VALUES (?, ?, ?)');
    foreach ($devices as $d) $insert->execute([$d['deviceSn'], $cmd, $emp['id']]);
}

/** "Sync Biometric Users": (re)enrolls every mapped employee's name/PIN on every device. */
function bio_sync_biometric_users(): int {
    $pushed = 0;
    foreach (db_all('employees') as $e) {
        if ((string)($e['bioId'] ?? '') === '') continue;
        bio_push_employee_to_device($e);
        $pushed++;
    }
    return $pushed;
}

/**
 * "Sync Attendance": rebuilds every employee+date that has stored punches (safety re-aggregation
 * in case a rebuild was missed) and re-matches any punches that arrived before their employee
 * had a bioId assigned. Returns a summary.
 */
function bio_sync_attendance(): array {
    $pdo = get_pdo();
    $rows = $pdo->query('SELECT DISTINCT empId, DATE(punchTime) AS d FROM biometric_punches WHERE empId IS NOT NULL')->fetchAll();
    foreach ($rows as $r) bio_rebuild_attendance_day($r['empId'], $r['d']);

    $matchedDays = 0;
    foreach (db_all('employees') as $e) {
        if ((string)($e['bioId'] ?? '') !== '') $matchedDays += bio_reprocess_unmatched($e);
    }
    return ['daysRebuilt' => count($rows), 'daysNewlyMatched' => $matchedDays];
}

/**
 * Assigns alternating IN / OUT directions to every punch for an employee+date.
 * Punches within BIO_PUNCH_DEBOUNCE_SEC of the previous accepted punch are
 * skipped (accidental double-tap) and left as NULL so they don't show in the feed.
 *
 * Example: punch1=in, punch2=out, punch3=in, punch4=out …
 * This makes the live notification feed and toast show the correct direction for
 * every scan, not just the first and the last of the day.
 *
 * $allPunchTimes: all punchTime values for this employee+date, ascending order.
 */
/**
 * Assigns alternating IN/OUT to every punch for an employee+date using a single
 * UPDATE per row (no blanket reset), so there is never a window where a punch has
 * direction=NULL while the notification poller might be running.
 */
function bio_set_directions_for_day(string $empId, string $date, array $allPunchTimes): void {
    if (!$allPunchTimes) return;

    $pdo       = get_pdo();
    $upd       = $pdo->prepare('UPDATE biometric_punches SET direction = ? WHERE empId = ? AND punchTime = ?');
    $nullify   = $pdo->prepare('UPDATE biometric_punches SET direction = NULL WHERE empId = ? AND punchTime = ?');
    $direction = 'in';
    $prevTs    = 0;
    $accepted  = [];

    foreach ($allPunchTimes as $pt) {
        $ts = strtotime($pt);
        if ($prevTs > 0 && ($ts - $prevTs) < BIO_PUNCH_DEBOUNCE_SEC) {
            $nullify->execute([$empId, $pt]); // double-tap → NULL
            continue;
        }
        $upd->execute([$direction, $empId, $pt]);
        $accepted[] = $pt;
        $direction = ($direction === 'in') ? 'out' : 'in';
        $prevTs    = $ts;
    }

    // NULL out any punches for this day that are not in the accepted list
    // (can happen if a punch was previously accepted but now falls inside a debounce window after a sync)
    if ($accepted) {
        $placeholders = implode(',', array_fill(0, count($accepted), '?'));
        $pdo->prepare(
            "UPDATE biometric_punches SET direction = NULL
              WHERE empId = ? AND DATE(punchTime) = ? AND punchTime NOT IN ($placeholders)"
        )->execute(array_merge([$empId, $date], $accepted));
    }
}

/**
 * New punches (with a resolved direction) since punch id $sinceId, for employees in the given
 * companies — used by the site-wide "just punched in/out" sound+toast notifier in footer.php.
 */
function bio_notifications_since(int $sinceId, array $companyIds): array {
    if (!$companyIds) return [];
    $placeholders = implode(',', array_fill(0, count($companyIds), '?'));
    $stmt = get_pdo()->prepare(
        "SELECT id, empId, punchTime, direction FROM biometric_punches
         WHERE id > ? AND direction IS NOT NULL AND companyId IN ($placeholders)
         ORDER BY id ASC LIMIT 20"
    );
    $stmt->execute(array_merge([$sinceId], $companyIds));
    $rows = $stmt->fetchAll();

    $out = [];
    foreach ($rows as $r) {
        $emp = db_find('employees', $r['empId']);
        if (!$emp) continue;
        $out[] = [
            'id'        => (int)$r['id'],
            'empId'     => $r['empId'],
            'name'      => $emp['name'] ?? '',
            'direction' => $r['direction'],
            'time'      => substr($r['punchTime'], 11, 5),
            'date'      => substr($r['punchTime'], 0, 10),
        ];
    }
    return $out;
}

/** Highest notifiable punch id visible to these companies — used to baseline a fresh browser without replaying history. */
function bio_max_notification_id(array $companyIds): int {
    if (!$companyIds) return 0;
    $placeholders = implode(',', array_fill(0, count($companyIds), '?'));
    $stmt = get_pdo()->prepare("SELECT MAX(id) FROM biometric_punches WHERE direction IS NOT NULL AND companyId IN ($placeholders)");
    $stmt->execute($companyIds);
    return (int)($stmt->fetchColumn() ?: 0);
}

/** Recomputes one employee's attendance row for one date from their stored punches (first in / last out). */
function bio_rebuild_attendance_day(string $empId, string $date): void {
    $emp = db_find('employees', $empId);
    if (!$emp) return;
    $co = company($emp['companyId'] ?? null);
    // OT threshold is the employee's own assigned shift's Duration when set, else the company-wide OT
    // Policy's standard hours - same rule hrms_ot_rule() applies at Salary Slip generation.
    [$shiftHours, ] = hrms_ot_rule(hrms_shift($emp['shiftId'] ?? null), $co);

    $stmt = get_pdo()->prepare(
        'SELECT punchTime FROM biometric_punches WHERE empId = ? AND DATE(punchTime) = ? ORDER BY punchTime ASC'
    );
    $stmt->execute([$empId, $date]);
    $times = array_column($stmt->fetchAll(), 'punchTime');
    if (!$times) return;

    // Assign alternating in/out directions (skipping accidental double-taps) BEFORE reading
    // first-in/last-out, so those two columns reflect genuine punch directions, not just
    // "earliest scan" / "latest scan" — a day with an odd number of accepted scans ends on
    // an "in", and Last Punch-Out must stay blank rather than showing that in-punch's time.
    bio_set_directions_for_day($empId, $date, $times);

    $dirStmt = get_pdo()->prepare(
        'SELECT punchTime, direction FROM biometric_punches
          WHERE empId = ? AND DATE(punchTime) = ? AND direction IS NOT NULL ORDER BY punchTime ASC'
    );
    $dirStmt->execute([$empId, $date]);
    $accepted = $dirStmt->fetchAll();
    if (!$accepted) return;

    $firstIn = null;
    foreach ($accepted as $p) { if ($p['direction'] === 'in') { $firstIn = $p['punchTime']; break; } }
    if ($firstIn === null) $firstIn = $accepted[0]['punchTime'];
    $inTime = substr($firstIn, 11, 5);

    $lastPunch = end($accepted);
    $outTime = $lastPunch['direction'] === 'out' ? substr($lastPunch['punchTime'], 11, 5) : null;

    $hoursWorked = 0.0;
    if ($outTime !== null) {
        $diff = (strtotime($date . ' ' . $outTime) - strtotime($date . ' ' . $inTime)) / 3600;
        $hoursWorked = max(0, round($diff, 2));
    }
    $otHours = $hoursWorked > $shiftHours ? round($hoursWorked - $shiftHours, 2) : 0.0;

    // One attendance row per employee+date: reuse an existing row (from a prior sync or the
    // web clock-in) instead of inserting a duplicate for the same day.
    $existing = null;
    foreach (db_where('attendance', 'empId', $empId) as $a) {
        if (($a['date'] ?? '') === $date) { $existing = $a; break; }
    }

    db_save('attendance', [
        'id' => $existing['id'] ?? uid('ATT'),
        'empId' => $empId,
        'companyId' => $emp['companyId'] ?? '',
        'date' => $date,
        'inTime' => $inTime,
        'outTime' => $outTime,
        'hoursWorked' => $hoursWorked,
        'otHours' => $otHours,
        'status' => 'present',
        'geoVerified' => true, // fingerprint match on-device stands in for geo verification
        'source' => 'biometric',
    ]);
}
