<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_once __DIR__ . '/../includes/modules/biometric.php';
require_login();

$co = current_company();

// ---- Simulate web clock-in (legacy simulateClockIn; fixed simulated coordinates) ----
if (is_post()) {
    csrf_verify();
    if (post('action') === 'biosyncusers') {
        $n = bio_sync_biometric_users();
        flash_success($n > 0 ? $n . ' employee(s) pushed to the biometric device(s)' : 'No employees have a Biometric Device User ID set yet');
    } elseif (post('action') === 'biosyncattendance') {
        $r = bio_sync_attendance();
        flash_success($r['daysRebuilt'] . ' attendance day(s) refreshed from device punches' . ($r['daysNewlyMatched'] ? ', ' . $r['daysNewlyMatched'] . ' newly matched' : ''));
    } elseif (post('action') === 'biodevicesave') {
        $name = trim(post('devName')); $sn = trim(post('devSn')); $ip = trim(post('devIp'));
        $port = (int)post('devPort', '4370'); $loc = trim(post('devLocation'));
        $id = post('devId') !== '' ? (int)post('devId') : null;
        if ($name === '' || $sn === '') {
            flash_error('Device name and serial number are required');
        } else {
            try {
                bio_device_save($id, $name, $sn, $ip, $port ?: 4370, $loc, $co['id']);
                flash_success('Device saved');
            } catch (PDOException $e) {
                flash_error(str_contains($e->getMessage(), 'uniq_sn')
                    ? 'Another device is already registered with that serial number'
                    : 'Could not save device');
            }
        }
    } elseif (post('action') === 'biodevicedelete') {
        bio_device_delete((int)post('devId'));
        flash_success('Device removed');
    } elseif (post('action') === 'clockin') {
        $done = [];
        foreach (db_all('attendance') as $a) {
            if (($a['date'] ?? '') === DEMO_TODAY) $done[$a['empId'] ?? ''] = true;
        }
        $emps = array_values(array_filter(db_scoped('employees'), fn($e) => empty($done[$e['id']])));
        if (!$emps) {
            flash_error('All employees already clocked in today');
        } else {
            $e = $emps[0];
            db_save('attendance', [
                'id' => uid('ATT'), 'empId' => $e['id'], 'companyId' => $co['id'], 'date' => DEMO_TODAY,
                'inTime' => date('H:i'), 'outTime' => null, 'hoursWorked' => 0, 'otHours' => 0, 'status' => 'present',
                'geoLat' => 11.0168, 'geoLng' => 76.9558, 'geoVerified' => true,
            ]);
            flash_success($e['name'] . ' clocked in via Web Geo-location — verified');
        }
    }
    redirect(url('attendance'));
}

$tabs = ['daily' => 'Daily', 'monthly' => 'Monthly Attendance', 'yearly' => 'Yearly Attendance', 'summary' => 'Attendance Summary', 'advances' => 'Advances'];
$tabHtml = tabs_html($tabs, 'tab', $tab);
$emps = db_scoped('employees');
$att = db_scoped('attendance');
$shiftHours = hrms_n($co['shiftHours'] ?? 12);

/** Per-employee present/absent/hours table used by the monthly and yearly tabs. */
function hrms_att_table(array $emps, array $recs, string $emptyText): void { ?>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th>Employee</th><th>Present Days</th><th>Absent Days</th><th>Total Hours</th><th>OT Hours</th><th>Attendance %</th></tr></thead>
      <tbody><?php $any = false; foreach ($emps as $e):
        $er = array_values(array_filter($recs, fn($a) => ($a['empId'] ?? '') === $e['id']));
        if (!$er) continue;
        $any = true;
        $presentDays = count(array_filter($er, fn($a) => ($a['status'] ?? '') === 'present'));
        $absentDays = count(array_filter($er, fn($a) => ($a['status'] ?? '') === 'absent'));
        $totalHours = array_sum(array_map(fn($a) => $a['hoursWorked'] ?? 0, $er));
        $otHours = array_sum(array_map(fn($a) => $a['otHours'] ?? 0, $er));
        $pct = (int)round($presentDays / count($er) * 100); ?><tr><td><?= h($e['name'] ?? '') ?></td><td class="mono"><?= $presentDays ?></td><td class="mono"><?= $absentDays ?></td><td class="mono"><?= hrms_fix1($totalHours) ?></td><td class="mono"><?= hrms_fix1($otHours) ?></td>
          <td><span class="badge-pp <?= $pct >= 90 ? 'badge-green' : ($pct >= 75 ? 'badge-amber' : 'badge-red') ?>"><?= $pct ?>%</span></td></tr><?php endforeach;
        if (!$any): ?><tr><td colspan="6"><?= empty_state($emptyText) ?></td></tr><?php endif; ?></tbody>
    </table></div>
<?php }

/** "Manage Devices" popup: lists registered scanners with live connected/disconnected status, add/edit/delete. */
function bio_devices_modal(): void {
    $devices = bio_devices(); ?>
    <div id="bioDevicesModal" style="display:none;position:fixed;inset:0;background:rgba(15,15,15,.45);z-index:1000;align-items:center;justify-content:center" onclick="if(event.target===this)this.style.display='none'">
      <div class="card-pp" style="width:640px;max-width:94vw;max-height:88vh;overflow:auto;background:var(--pp-card)">
        <div class="d-flex justify-content-between align-items-center mb-3">
          <h5 style="margin:0"><i class="fa-solid fa-server me-1"></i>Biometric Devices</h5>
          <button type="button" class="icon-btn" onclick="document.getElementById('bioDevicesModal').style.display='none'"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <table class="pp-table mb-3">
          <thead><tr><th>Device</th><th>Serial</th><th>IP</th><th>Location</th><th>Status</th><th>Last Sync</th><th></th></tr></thead>
          <tbody><?php foreach ($devices as $d): ?>
            <tr>
              <td><?= h($d['name']) ?></td>
              <td class="mono"><?= h($d['deviceSn']) ?></td>
              <td class="mono"><?= h($d['ip']) ?><?= $d['port'] ? ':' . (int)$d['port'] : '' ?></td>
              <td><?= h($d['location'] ?: '-') ?></td>
              <td><span class="badge-pp <?= $d['connected'] ? 'badge-green' : 'badge-red' ?>"><?= $d['connected'] ? 'CONNECTED' : 'DISCONNECTED' ?></span></td>
              <td class="mono"><?= h($d['lastSyncAt'] ? fmt_date(substr($d['lastSyncAt'], 0, 10)) . ' ' . substr($d['lastSyncAt'], 11, 5) : 'never') ?></td>
              <td>
                <button type="button" class="icon-btn" title="Edit"
                  onclick="bioEditDevice(<?= (int)$d['id'] ?>,<?= json_encode($d['name']) ?>,<?= json_encode($d['deviceSn']) ?>,<?= json_encode($d['ip']) ?>,<?= (int)$d['port'] ?>,<?= json_encode($d['location']) ?>)">
                  <i class="fa-solid fa-pen"></i>
                </button>
                <form method="post" style="display:inline" onsubmit="return confirm('Remove this device?')">
                  <?= csrf_field() ?><input type="hidden" name="action" value="biodevicedelete"><input type="hidden" name="devId" value="<?= (int)$d['id'] ?>">
                  <button class="icon-btn" type="submit" title="Delete"><i class="fa-solid fa-trash"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; if (!$devices): ?><tr><td colspan="7"><?= empty_state('No devices registered yet — one is added automatically the first time it contacts this server, or add one manually below') ?></td></tr><?php endif; ?></tbody>
        </table>
        <div class="nav-section" style="margin:0 0 8px" id="bioDeviceFormTitle">Add Device Manually</div>
        <form method="post" id="bioDeviceForm">
          <?= csrf_field() ?><input type="hidden" name="action" value="biodevicesave"><input type="hidden" name="devId" id="bioDevId" value="">
          <div class="row g-2">
            <div class="col-6"><input class="form-control" id="bioDevName" name="devName" placeholder="Device name (e.g. Main Entrance Scanner)" required></div>
            <div class="col-6"><input class="form-control mono" id="bioDevSn" name="devSn" placeholder="Serial / Device UID" required></div>
            <div class="col-6"><input class="form-control mono" id="bioDevIp" name="devIp" placeholder="IP address"></div>
            <div class="col-3"><input class="form-control mono" id="bioDevPort" name="devPort" placeholder="Port" value="4370"></div>
            <div class="col-3"><input class="form-control" id="bioDevLocation" name="devLocation" placeholder="Location"></div>
          </div>
          <div class="mt-2 d-flex gap-2">
            <button class="btn btn-pp" type="submit" id="bioDeviceFormSubmit"><i class="fa-solid fa-plus me-1"></i>Add Device</button>
            <button class="btn-soft" type="button" id="bioDeviceFormCancel" style="display:none" onclick="bioResetDeviceForm()">Cancel Edit</button>
          </div>
        </form>
        <script>
        function bioEditDevice(id, name, sn, ip, port, location) {
          document.getElementById('bioDevId').value = id;
          document.getElementById('bioDevName').value = name;
          document.getElementById('bioDevSn').value = sn;
          document.getElementById('bioDevIp').value = ip;
          document.getElementById('bioDevPort').value = port;
          document.getElementById('bioDevLocation').value = location;
          document.getElementById('bioDeviceFormTitle').textContent = 'Edit Device';
          document.getElementById('bioDeviceFormSubmit').innerHTML = '<i class="fa-solid fa-floppy-disk me-1"></i>Save Changes';
          document.getElementById('bioDeviceFormCancel').style.display = '';
          document.getElementById('bioDeviceForm').scrollIntoView({behavior: 'smooth', block: 'nearest'});
        }
        function bioResetDeviceForm() {
          document.getElementById('bioDeviceForm').reset();
          document.getElementById('bioDevId').value = '';
          document.getElementById('bioDevPort').value = '4370';
          document.getElementById('bioDeviceFormTitle').textContent = 'Add Device Manually';
          document.getElementById('bioDeviceFormSubmit').innerHTML = '<i class="fa-solid fa-plus me-1"></i>Add Device';
          document.getElementById('bioDeviceFormCancel').style.display = 'none';
        }
        </script>
      </div>
    </div>
<?php }

/** Month/year picker (GET form). */
function hrms_att_picker(string $tab, string $param, string $label, array $options, string $selected): void { ?>
    <form method="get" class="row g-3 mb-2">
      <input type="hidden" name="tab" value="<?= h($tab) ?>">
      <div class="col-4"><label class="form-label"><?= h($label) ?></label>
        <select class="form-select" name="<?= h($param) ?>"><?= options_html($options, $selected) ?></select>
      </div>
      <div class="col-4 d-flex align-items-end"><button class="btn-soft" type="submit">Show</button></div>
    </form>
<?php }

layout_start('attendance');
?>
    <div class="page-head">
      <div><h3>Attendance</h3><div class="desc"><?= h($co['name']) ?> &middot; Web-based Geo-location Clock In/Out (no mobile app)</div></div>
      <?php if ($tab === 'daily'): ?><div class="page-head-right">
        <button type="button" class="btn-soft" onclick="document.getElementById('bioDevicesModal').style.display='flex'"><i class="fa-solid fa-server me-1"></i>Manage Devices</button>
        <form method="post" style="display:contents"><?= csrf_field() ?><input type="hidden" name="action" value="biosyncattendance"><button class="btn-soft" type="submit"><i class="fa-solid fa-rotate me-1"></i>Sync Attendance</button></form>
        <form method="post" style="display:contents"><?= csrf_field() ?><input type="hidden" name="action" value="biosyncusers"><button class="btn-soft" type="submit"><i class="fa-solid fa-fingerprint me-1"></i>Sync Biometric Users</button></form>
        <form method="post" id="clockInForm" style="display:contents"><?= csrf_field() ?><input type="hidden" name="action" value="clockin"><button class="btn btn-pp" id="btnClockIn" type="submit"><i class="fa-solid fa-location-dot me-1"></i>Simulate Web Clock-In</button></form>
      </div><?php endif; ?>
      <?php if ($tab === 'advances'): ?><div class="page-head-right"><a class="btn btn-pp" id="btnNewAdvance" href="<?= h(url('advanceform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Add Advance</a></div><?php endif; ?>
    </div>
    <?= $tabHtml ?>
<?php
if ($tab === 'daily') {
    $todayAtt = array_values(array_filter($att, fn($a) => ($a['date'] ?? '') === DEMO_TODAY));
    // Index attendance rows by empId for quick lookup
    $attByEmp = [];
    foreach ($todayAtt as $a) $attByEmp[$a['empId'] ?? ''] = $a;

    // Show ALL employees with a biometric ID assigned, plus any with attendance rows today
    $shownEmpIds = [];
    $list = [];
    // First: all employees with a bioId
    foreach ($emps as $e) {
        if ((string)($e['bioId'] ?? '') === '') continue;
        $shownEmpIds[$e['id']] = true;
        $list[] = $attByEmp[$e['id']] ?? ['empId' => $e['id'], 'date' => DEMO_TODAY,
            'inTime' => '', 'outTime' => '', 'hoursWorked' => 0, 'otHours' => 0,
            'status' => 'absent', 'source' => '', 'geoVerified' => false];
    }
    // Also include employees without bioId but who have attendance today
    foreach ($todayAtt as $a) {
        if (isset($shownEmpIds[$a['empId'] ?? ''])) continue;
        $list[] = $a;
    }

    $present = count(array_filter($list, fn($a) => ($a['status'] ?? '') === 'present'));
    $absent  = count(array_filter($list, fn($a) => ($a['status'] ?? '') === 'absent'));
    $ot      = array_sum(array_map(fn($a) => $a['otHours'] ?? 0, $list)); ?>
    <div class="kpi-row" id="attKpiRow">
      <div class="kpi-card green"><div class="lbl">Present Today</div><div class="val" id="kpiPresent"><?= $present ?></div><div class="sub" id="kpiEmpCount">of <?= count($emps) ?> employees</div></div>
      <div class="kpi-card red"><div class="lbl">Absent Today</div><div class="val" id="kpiAbsent"><?= $absent ?></div></div>
      <div class="kpi-card amber"><div class="lbl">Total OT Hours</div><div class="val" id="kpiOt"><?= hrms_fix1($ot) ?></div><div class="sub">beyond <?= h($shiftHours) ?>hr shift</div></div>
    </div>
    <!-- Live feed hidden elements kept for biometric-notify.js compatibility -->
    <span id="bioFeedBadge" style="display:none"></span>
    <span id="bioLastChecked" style="display:none"></span>
    <div id="bioLiveFeed" style="display:none"></div>

    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="attSearch" class="list-search-box" placeholder="Search by employee or biometric ID…" autocomplete="off"></div>
      </div>
      <div class="list-filter-field" style="min-width:180px"><label>Status</label>
        <select class="form-select form-select-sm" id="attStatusFilter">
          <option value="">All Status</option>
          <option value="in">Checked In</option>
          <option value="out">Checked Out</option>
          <option value="absent">Absent</option>
        </select>
      </div>
    </div></div>
    <div class="card-pp card-flush">
      <table class="pp-table">
        <thead><tr>
          <th>#</th><th>Employee</th><th>Biometric ID</th><th>Date</th>
          <th style="color:var(--pp-green)">First Punch-In</th>
          <th style="color:var(--pp-red)">Last Punch-Out</th>
          <th>Hours Worked</th>
          <th>OT Hours</th>
          <th>Status</th>
        </tr></thead>
        <tbody id="attTableBody"><?php $rowNum=0; foreach ($list as $a):
          $e = hrms_emp_any($a['empId'] ?? null); if (!$e) continue;
          $rowNum++;
          $inT       = ($a['inTime']  ?? '') ?: '';
          $outT      = ($a['outTime'] ?? '') ?: '';
          $pdo2  = get_pdo();
          $dStmt = $pdo2->prepare('SELECT direction FROM biometric_punches WHERE empId = ? AND DATE(punchTime) = ? AND direction IS NOT NULL ORDER BY punchTime DESC LIMIT 1');
          $dStmt->execute([$a['empId'], $a['date'] ?? '']);
          $lastDir = $dStmt->fetchColumn() ?: '';
          // No biometric scanner punch today (web geo-clock-in only, or no punch at all yet) —
          // fall back to the attendance row's own in/out columns instead of defaulting to "Checked Out".
          if ($lastDir === '') $lastDir = $outT !== '' ? 'out' : ($inT !== '' ? 'in' : '');
          $checkedIn      = ($lastDir === 'in');
          $hasPunchedToday = ($inT !== '' || $lastDir !== '');
          ?><tr
            data-empid="<?= h($e['id'] ?? '') ?>"
            data-empname="<?= h($e['name'] ?? '') ?>"
            data-bioid="<?= h($e['bioId'] ?? '') ?>"
            onclick="attSelectMember(this)"
            style="cursor:pointer">
            <td class="mono" style="color:var(--pp-stone-400)"><?= $rowNum ?></td>
            <td style="font-weight:600"><?= h($e['name'] ?? '') ?></td>
            <td class="mono"><?= h($e['bioId'] ?? '') ?: '<span style="color:var(--pp-stone-400)">-</span>' ?></td>
            <td><?= h(fmt_date($a['date'])) ?></td>
            <td class="mono" style="color:var(--pp-green);font-weight:600">
              <?php if ($inT): ?>
                <i class="fa-solid fa-arrow-right-to-bracket" style="margin-right:5px;font-size:12px"></i><?= h($inT) ?>
              <?php else: ?>
                <span style="color:var(--pp-stone-300)">—</span>
              <?php endif; ?>
            </td>
            <td class="mono" style="color:var(--pp-red);font-weight:600">
              <?php if ($outT): ?>
                <i class="fa-solid fa-arrow-right-from-bracket" style="margin-right:5px;font-size:12px"></i><?= h($outT) ?>
              <?php else: ?>
                <span style="color:var(--pp-stone-300)">—</span>
              <?php endif; ?>
            </td>
            <td class="mono"><?= hrms_fix1($a['hoursWorked'] ?? 0) ?> hrs</td>
            <td class="mono" style="color:<?= ($a['otHours'] ?? 0) > 0 ? 'var(--pp-amber)' : 'inherit' ?>;font-weight:<?= ($a['otHours'] ?? 0) > 0 ? '700' : '400' ?>"><?= hrms_fix1($a['otHours'] ?? 0) ?> hrs</td>
            <td><span class="badge-pp <?= !$hasPunchedToday ? 'badge-stone' : ($checkedIn ? 'badge-green' : 'badge-red') ?>"><?= !$hasPunchedToday ? 'Absent' : ($checkedIn ? 'Checked In' : 'Checked Out') ?></span></td>
          </tr><?php endforeach; if (!$list): ?><tr id="attEmptyRow"><td colspan="9"><?= empty_state('No attendance records for today') ?></td></tr><?php endif; ?></tbody>
      </table>
    </div>

    <!-- ── Member Detail Modal ──────────────────────────────────────── -->
    <div id="attMemberPanel" style="display:none;position:fixed;inset:0;z-index:1050;background:rgba(0,0,0,.45);overflow-y:auto" onclick="if(event.target===this)attCloseMember()">
      <div style="background:var(--pp-card);border-radius:14px;width:min(820px,96vw);margin:40px auto;box-shadow:0 20px 60px rgba(0,0,0,.18);overflow:hidden">

        <!-- modal header -->
        <div style="display:flex;align-items:center;gap:12px;padding:16px 20px;border-bottom:1px solid var(--pp-stone-100)">
          <div style="width:40px;height:40px;border-radius:50%;background:var(--pp-stone-100);display:flex;align-items:center;justify-content:center;flex:none">
            <i class="fa-solid fa-user" style="color:var(--pp-stone-500);font-size:17px"></i>
          </div>
          <div>
            <div id="mpName" style="font-weight:800;font-size:16px"></div>
            <div id="mpBioId" style="font-size:12px;color:var(--pp-stone-400)"></div>
          </div>
          <span id="mpStatus" class="badge-pp badge-green" style="margin-left:auto;font-size:12px;padding:4px 14px"></span>
          <button type="button" onclick="attCloseMember()"
            style="background:none;border:none;cursor:pointer;color:var(--pp-stone-400);font-size:20px;padding:4px 8px;border-radius:6px;line-height:1;margin-left:8px"
            title="Close">&#10005;</button>
        </div>

        <!-- check-in / check-out / hours cards -->
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;border-bottom:1px solid var(--pp-stone-100)">
          <div style="padding:20px 22px;border-right:1px solid var(--pp-stone-100)">
            <div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px">
              <i class="fa-solid fa-arrow-right-to-bracket" style="color:var(--pp-green);margin-right:5px"></i>Check-In
            </div>
            <div id="mpInTime" style="font-size:28px;font-weight:800;color:var(--pp-green);font-family:monospace">--:--</div>
            <div id="mpInDate" style="font-size:12px;color:var(--pp-stone-400);margin-top:3px"></div>
          </div>
          <div style="padding:20px 22px;border-right:1px solid var(--pp-stone-100)">
            <div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px">
              <i class="fa-solid fa-arrow-right-from-bracket" style="color:var(--pp-red);margin-right:5px"></i>Check-Out
            </div>
            <div id="mpOutTime" style="font-size:28px;font-weight:800;color:var(--pp-red);font-family:monospace">--:--</div>
            <div id="mpOutDate" style="font-size:12px;color:var(--pp-stone-400);margin-top:3px"></div>
          </div>
          <div style="padding:20px 22px;border-right:1px solid var(--pp-stone-100)">
            <div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px">
              <i class="fa-solid fa-clock" style="margin-right:5px"></i>Hours Worked
            </div>
            <div id="mpHours" style="font-size:28px;font-weight:800;font-family:monospace">0.0</div>
            <div style="font-size:12px;color:var(--pp-stone-400);margin-top:3px">hrs today</div>
          </div>
          <div style="padding:20px 22px">
            <div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px">
              <i class="fa-solid fa-star" style="color:var(--pp-amber);margin-right:5px"></i>OT Hours
            </div>
            <div id="mpOt" style="font-size:28px;font-weight:800;font-family:monospace;color:var(--pp-stone-400)">0.0</div>
            <div style="font-size:12px;color:var(--pp-stone-400);margin-top:3px">hrs overtime</div>
          </div>
        </div>

        <!-- punch log -->
        <div style="padding:14px 20px 18px">
          <div style="font-size:11px;font-weight:700;color:var(--pp-stone-400);text-transform:uppercase;letter-spacing:.05em;margin-bottom:10px">
            Today's Punch Log &nbsp;<span id="mpLiveTag" style="color:var(--pp-green);font-size:10px">● live</span>
          </div>
          <div id="mpPunchLog" style="max-height:340px;overflow-y:auto">
            <span style="color:var(--pp-stone-300);font-size:13px">No punches yet</span>
          </div>
        </div>

      </div>
    </div>
    <?php bio_devices_modal(); ?>

    <script>
    // Clear stale localStorage baseline on every Daily tab load
    try { localStorage.removeItem('bioNotifyLastId'); } catch(e) {}
    </script>
    <script>
    (function () {
      /* ── attendance table auto-refresh ────────────────────────── */
      var ATT_API  = '<?= h(BASE_URL) ?>/api/attendance-live.php';
      var MBR_API  = '<?= h(BASE_URL) ?>/api/attendance-member.php';
      var INTERVAL = 2000;

      function fix1(n) { return (Math.round((+n||0) * 10) / 10).toFixed(1); }
      function fmtDate(d) {
        if (!d) return '-';
        var p = d.split('-'), mo = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
        return p[2] + ' ' + mo[parseInt(p[1],10)-1] + ' ' + p[0];
      }
      function timeCell(t, dir) {
        if (!t) return '<span style="color:var(--pp-stone-300)">—</span>';
        var col = dir === 'in' ? 'var(--pp-green)' : 'var(--pp-red)';
        var ico = dir === 'in' ? 'fa-arrow-right-to-bracket' : 'fa-arrow-right-from-bracket';
        return '<i class="fa-solid ' + ico + '" style="color:' + col + ';margin-right:5px;font-size:12px"></i>' +
               '<span style="color:' + col + ';font-weight:600">' + t + '</span>';
      }

      /* ── search/status filter over the live-polled rows ─────────── */
      var lastAttRows = [];
      var attSearchEl = document.getElementById('attSearch');
      var attStatusEl = document.getElementById('attStatusFilter');

      function filteredAttRows() {
        var q = (attSearchEl && attSearchEl.value || '').trim().toLowerCase();
        var status = attStatusEl ? attStatusEl.value : '';
        return lastAttRows.filter(function (r) {
          var lastDir = r.lastDirection || (r.outTime ? 'out' : (r.inTime ? 'in' : ''));
          var hasPunched = !!(r.inTime || lastDir);
          var rowStatus = !hasPunched ? 'absent' : (lastDir === 'in' ? 'in' : 'out');
          if (status && rowStatus !== status) return false;
          if (!q) return true;
          var hay = ((r.name || '') + ' ' + (r.bioId || '')).toLowerCase();
          return hay.indexOf(q) !== -1;
        });
      }

      if (attSearchEl) attSearchEl.addEventListener('input', function () { renderRows(filteredAttRows()); });
      if (attStatusEl) attStatusEl.addEventListener('change', function () { renderRows(filteredAttRows()); });

      /* Redraw attendance table rows — 7 columns: # Employee BioID Date In Out Status */
      function renderRows(rows) {
        var tbody = document.getElementById('attTableBody');
        if (!tbody) return;
        if (!rows || !rows.length) {
          tbody.innerHTML = '<tr><td colspan="9" style="text-align:center;color:var(--pp-stone-400);padding:32px">No attendance records for today</td></tr>';
          return;
        }
        var sel  = window._mpEmpId || '';
        var html = '';
        rows.forEach(function (r, i) {
          // Mirror the server's fallback: no biometric punch today means lastDirection is '' —
          // in that case go by the web clock-in/out columns instead of assuming "Checked Out".
          var lastDir     = r.lastDirection || (r.outTime ? 'out' : (r.inTime ? 'in' : ''));
          var hasPunched  = !!(r.inTime || lastDir);
          var checkedIn   = lastDir === 'in';
          var badge      = !hasPunched ? 'badge-pp badge-stone' : (checkedIn ? 'badge-pp badge-green' : 'badge-pp badge-red');
          var statusText = !hasPunched ? 'Absent' : (checkedIn ? 'Checked In' : 'Checked Out');
          var hl         = (sel && r.empId === sel) ? 'background:var(--pp-stone-50);' : '';
          var otStyle = (+r.otHours > 0) ? 'color:var(--pp-amber);font-weight:700' : '';
          html += '<tr onclick="attSelectMember(this)" style="cursor:pointer;' + hl + '"' +
            ' data-empid="' + r.empId + '" data-empname="' + r.name + '" data-bioid="' + (r.bioId||'') + '">' +
            '<td class="mono" style="color:var(--pp-stone-400)">' + (i+1) + '</td>' +
            '<td style="font-weight:600">' + r.name + '</td>' +
            '<td class="mono">' + (r.bioId || '<span style="color:var(--pp-stone-400)">-</span>') + '</td>' +
            '<td>' + fmtDate(r.date) + '</td>' +
            '<td class="mono">' + timeCell(r.inTime,  'in')  + '</td>' +
            '<td class="mono">' + timeCell(r.outTime, 'out') + '</td>' +
            '<td class="mono">' + fix1(r.hoursWorked) + ' hrs</td>' +
            '<td class="mono" style="' + otStyle + '">' + fix1(r.otHours) + ' hrs</td>' +
            '<td><span class="' + badge + '">' + statusText + '</span></td>' +
            '</tr>';
        });
        tbody.innerHTML = html;
      }

      /* Poll attendance table + KPIs */
      function pollTable() {
        fetch(ATT_API, { credentials: 'same-origin' })
          .then(function(r){ return r.ok ? r.json() : null; })
          .then(function(d){
            if (!d) return;
            var ep=document.getElementById('kpiPresent'), ea=document.getElementById('kpiAbsent'),
                eo=document.getElementById('kpiOt'),     ec=document.getElementById('kpiEmpCount');
            if(ep) ep.textContent = d.present;
            if(ea) ea.textContent = d.absent;
            if(eo) eo.textContent = fix1(d.otHours);
            if(ec) ec.textContent = 'of ' + d.empCount + ' employees';
            lastAttRows = d.rows || [];
            renderRows(filteredAttRows());
          }, function(){});
      }

      if (document.getElementById('attTableBody')) {
        setInterval(pollTable, INTERVAL);
      }

      /* Clock-in: submit in the background and refresh the table instantly,
         instead of waiting on a full page reload + the next poll tick. */
      var clockInForm = document.getElementById('clockInForm');
      if (clockInForm) {
        clockInForm.addEventListener('submit', function (e) {
          e.preventDefault();
          var btn = document.getElementById('btnClockIn');
          if (btn) btn.disabled = true;
          fetch(window.location.href, { method: 'POST', body: new FormData(clockInForm), credentials: 'same-origin' })
            .then(function () { pollTable(); })
            .finally(function () { if (btn) btn.disabled = false; });
        });
      }

      /* ── member detail panel ───────────────────────────────────── */
      window._mpEmpId    = null;
      window._mpEmpName  = null;
      window._mpTimer    = null;

      window.attSelectMember = function(tr) {
        var empId   = tr.dataset.empid;
        var empName = tr.dataset.empname;
        var bioId   = tr.dataset.bioid;
        if (!empId) return;

        // highlight row
        document.querySelectorAll('#attTableBody tr').forEach(function(r){ r.style.background=''; });
        tr.style.background = 'var(--pp-stone-50)';

        window._mpEmpId   = empId;
        window._mpEmpName = empName;

        document.getElementById('mpName').textContent  = empName;
        document.getElementById('mpBioId').textContent = bioId ? 'Biometric ID: ' + bioId : 'Biometric ID not assigned';
        document.getElementById('attMemberPanel').style.display = 'block';
        document.body.style.overflow = 'hidden';  // lock background scroll

        loadMemberData();
        clearInterval(window._mpTimer);
        window._mpTimer = setInterval(loadMemberData, 2000);
      };

      window.attCloseMember = function() {
        clearInterval(window._mpTimer);
        window._mpEmpId = null;
        document.getElementById('attMemberPanel').style.display = 'none';
        document.body.style.overflow = '';
        document.querySelectorAll('#attTableBody tr').forEach(function(r){ r.style.background=''; });
      };

      function loadMemberData() {
        var empId = window._mpEmpId;
        if (!empId) return;
        fetch(MBR_API + '?empId=' + encodeURIComponent(empId), { credentials: 'same-origin' })
          .then(function(r){ return r.ok ? r.json() : null; })
          .then(function(d){
            if (!d || d.error) return;

            // Check-In / Check-Out big times
            var inEl  = document.getElementById('mpInTime');
            var outEl = document.getElementById('mpOutTime');
            if (inEl)  inEl.textContent  = d.inTime  || '--:--';
            if (outEl) outEl.textContent = d.outTime || '--:--';

            // date labels
            var inDate  = document.getElementById('mpInDate');
            var outDate = document.getElementById('mpOutDate');
            if (inDate)  inDate.textContent  = d.inTime  ? fmtDate(d.date) : '';
            if (outDate) outDate.textContent = d.outTime ? fmtDate(d.date) : '';

            // hours
            var hEl = document.getElementById('mpHours');
            var oEl = document.getElementById('mpOt');
            if (hEl) hEl.textContent = fix1(d.hoursWorked);
            if (oEl) {
              oEl.textContent = fix1(d.otHours);
              oEl.style.color = d.otHours > 0 ? 'var(--pp-amber)' : 'var(--pp-stone-400)';
            }

            // status badge
            var stEl = document.getElementById('mpStatus');
            if (stEl) {
              stEl.textContent  = d.status === 'present' ? 'PRESENT' : 'ABSENT';
              stEl.className    = 'badge-pp ' + (d.status === 'present' ? 'badge-green' : 'badge-red');
              stEl.style.cssText = 'margin-left:auto;font-size:12px;padding:4px 12px';
            }

            // punch log table — paired IN/OUT sessions: Employee | Punch In | Punch Out
            var logEl = document.getElementById('mpPunchLog');
            if (logEl) {
              if (!d.punchLog || !d.punchLog.length) {
                logEl.innerHTML = '<span style="color:var(--pp-stone-300);font-size:13px">No punches yet</span>';
              } else {
                // Group flat punch list into [{ in, out }] session pairs
                var sessions = [], cur = null;
                d.punchLog.forEach(function(p) {
                  if (p.direction === 'in') {
                    cur = { inTime: p.time, outTime: null };
                    sessions.push(cur);
                  } else if (p.direction === 'out') {
                    if (cur && cur.outTime === null) {
                      cur.outTime = p.time;
                    } else {
                      sessions.push({ inTime: null, outTime: p.time });
                    }
                    cur = null;
                  }
                });
                var empName = window._mpEmpName || '';
                var rows = '';
                sessions.forEach(function(s, i) {
                  var bg = i % 2 === 0 ? 'var(--pp-stone-50)' : '#fff';
                  var inCell  = s.inTime
                    ? '<i class="fa-solid fa-arrow-right-to-bracket" style="color:var(--pp-green);margin-right:5px;font-size:12px"></i>' +
                      '<span style="color:var(--pp-green);font-weight:700;font-family:monospace;font-size:14px">' + s.inTime + '</span>'
                    : '<span style="color:var(--pp-stone-300)">—</span>';
                  var outCell = s.outTime
                    ? '<i class="fa-solid fa-arrow-right-from-bracket" style="color:var(--pp-red);margin-right:5px;font-size:12px"></i>' +
                      '<span style="color:var(--pp-red);font-weight:700;font-family:monospace;font-size:14px">' + s.outTime + '</span>'
                    : '<span style="color:var(--pp-stone-300)">—</span>';
                  rows +=
                    '<tr style="background:' + bg + '">' +
                    '<td style="padding:9px 16px;font-weight:600;font-size:13px">' + empName + '</td>' +
                    '<td style="padding:9px 16px">' + inCell  + '</td>' +
                    '<td style="padding:9px 16px">' + outCell + '</td>' +
                    '</tr>';
                });
                var th = 'padding:8px 16px;text-align:left;font-size:11px;font-weight:700;color:var(--pp-stone-500);letter-spacing:.05em;text-transform:uppercase';
                logEl.innerHTML =
                  '<table style="width:100%;border-collapse:collapse;border:1px solid var(--pp-stone-100);border-radius:8px;overflow:hidden">' +
                  '<thead><tr style="background:var(--pp-stone-100)">' +
                  '<th style="' + th + '">Employee</th>' +
                  '<th style="' + th + ';color:var(--pp-green)">Punch In</th>' +
                  '<th style="' + th + ';color:var(--pp-red)">Punch Out</th>' +
                  '</tr></thead><tbody>' + rows + '</tbody></table>';
              }
            }
          }, function(){});
      }

      /* When a new punch arrives in the live feed, auto-refresh member panel if it's open */
      window.bioOnNewPunch = function(ev) {
        if (window._mpEmpId && ev.empId === window._mpEmpId) {
          loadMemberData();
        }
      };

    })();

    /* ── feed clear button ─────────────────────────────────────────── */
    function bioFeedClear() {
      try { localStorage.removeItem('bioNotifyLastId'); } catch(e) {}
      var feed = document.getElementById('bioLiveFeed');
      if (feed) {
        feed.innerHTML =
          '<div class="bio-feed-empty" style="padding:18px 16px;color:var(--pp-stone-400);' +
          'font-size:13px;text-align:center">' +
          '<i class="fa-solid fa-fingerprint" style="margin-right:6px"></i>' +
          'Waiting for punches — IN &amp; OUT appear here automatically</div>';
      }
      var lc = document.getElementById('bioLastChecked');
      if (lc) lc.textContent = 'reset — next punch will appear';
    }
    </script>
<?php
} elseif ($tab === 'monthly') {
    $months = array_values(array_unique(array_filter(array_map(fn($a) => substr($a['date'] ?? '', 0, 7), $att), fn($m) => strlen($m) === 7)));
    sort($months);
    if (!$months) $months = [substr(DEMO_TODAY, 0, 7)];
    $sel = in_array(get('month'), $months, true) ? get('month') : end($months);
    hrms_att_picker('monthly', 'month', 'MONTH', $months, $sel);
    hrms_att_table($emps, array_values(array_filter($att, fn($a) => substr($a['date'] ?? '', 0, 7) === $sel)), 'No attendance records for this month');
} elseif ($tab === 'yearly') {
    $years = array_values(array_unique(array_filter(array_map(fn($a) => substr($a['date'] ?? '', 0, 4), $att), fn($y) => strlen($y) === 4)));
    sort($years);
    if (!$years) $years = [substr(DEMO_TODAY, 0, 4)];
    $sel = in_array(get('year'), $years, true) ? get('year') : end($years);
    hrms_att_picker('yearly', 'year', 'YEAR', $years, $sel);
    hrms_att_table($emps, array_values(array_filter($att, fn($a) => substr($a['date'] ?? '', 0, 4) === $sel)), 'No attendance records for this year');
} elseif ($tab === 'summary') {
    $totalPresent = count(array_filter($att, fn($a) => ($a['status'] ?? '') === 'present'));
    $totalAbsent = count(array_filter($att, fn($a) => ($a['status'] ?? '') === 'absent'));
    $overall = ($totalPresent + $totalAbsent) ? (int)round($totalPresent / ($totalPresent + $totalAbsent) * 100) : 0;
    $perEmp = [];
    foreach ($emps as $e) {
        $er = array_filter($att, fn($a) => ($a['empId'] ?? '') === $e['id']);
        $abs = count(array_filter($er, fn($a) => ($a['status'] ?? '') === 'absent'));
        if (count($er) > 0) $perEmp[] = ['name' => $e['name'] ?? '', 'absentDays' => $abs, 'total' => count($er)];
    }
    usort($perEmp, fn($a, $b) => $b['absentDays'] <=> $a['absentDays']); ?>
    <div class="kpi-row">
      <div class="kpi-card blue"><div class="lbl">Overall Attendance %</div><div class="val"><?= $overall ?>%</div><div class="sub">all recorded days</div></div>
      <div class="kpi-card green"><div class="lbl">Total Present Days</div><div class="val"><?= $totalPresent ?></div></div>
      <div class="kpi-card red"><div class="lbl">Total Absent Days</div><div class="val"><?= $totalAbsent ?></div></div>
      <div class="kpi-card amber"><div class="lbl">Total OT Hours</div><div class="val"><?= hrms_fix1(array_sum(array_map(fn($a) => $a['otHours'] ?? 0, $att))) ?></div></div>
    </div>
    <div class="card-pp card-flush">
      <h6 style="padding:16px 20px 0"><i class="fa-solid fa-ranking-star"></i> Most Absences (Top 5)</h6>
      <table class="pp-table"><thead><tr><th>Employee</th><th>Absent Days</th><th>Total Days Recorded</th></tr></thead>
      <tbody><?php foreach (array_slice($perEmp, 0, 5) as $r): ?><tr><td><?= h($r['name']) ?></td><td class="mono" style="color:var(--pp-red);font-weight:700"><?= $r['absentDays'] ?></td><td class="mono"><?= $r['total'] ?></td></tr><?php endforeach; if (!$perEmp): ?><tr><td colspan="3"><?= empty_state('No attendance records yet') ?></td></tr><?php endif; ?></tbody></table>
    </div>
<?php
} else {
    $list = db_scoped('advances');
    usort($list, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));
    $pg = paginate($list, 20); ?>
    <div class="card-pp card-flush"><table class="pp-table">
      <thead><tr><th>Employee</th><th>Date</th><th>Amount</th><th>Reason</th><th>Repaid</th><th>Balance</th><th>Status</th><th></th></tr></thead>
      <tbody><?php foreach ($pg['rows'] as $a):
        $e = hrms_emp_any($a['empId'] ?? null);
        $st = $a['status'] ?? 'pending';
        $balance = ($a['amount'] ?? 0) - ($a['repaidAmount'] ?? 0); ?><tr><td><?= h($e ? $e['name'] : '-') ?></td><td><?= h(fmt_date($a['date'] ?? '')) ?></td><td class="mono"><?= h(inr($a['amount'] ?? 0)) ?></td><td><?= h(($a['reason'] ?? '') ?: '-') ?></td>
          <td class="mono"><?= h(inr($a['repaidAmount'] ?? 0)) ?></td><td class="mono" style="font-weight:700"><?= h(inr($balance)) ?></td>
          <td><span class="badge-pp <?= $st === 'repaid' ? 'badge-green' : ($st === 'partial' ? 'badge-amber' : 'badge-red') ?>"><?= h(strtoupper($st)) ?></span></td>
          <td><?php if ($st !== 'repaid'): ?><a class="icon-btn" href="<?= h(url('repayadvanceform', ['repayAdvanceId' => $a['id']])) ?>" title="Record Repayment"><i class="fa-solid fa-hand-holding-dollar"></i></a><?php endif; ?></td></tr><?php endforeach; if (!$pg['rows']): ?><tr><td colspan="8"><?= empty_state('No salary advances recorded') ?></td></tr><?php endif; ?></tbody>
    </table>
    <?= $list ? pager_html($pg) : '' ?>
    </div>
<?php
}
layout_end();
