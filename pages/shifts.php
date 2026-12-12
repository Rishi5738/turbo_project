<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_login();

$co = current_company();

// ---- Save OT policy ----
if (is_post()) {
    csrf_verify();
    if (post('action') === 'save_ot') {
        $hours = (int)post_num('shiftHours', 0);
        $mult = post_num('otMultiplier', 0);
        if ($hours < 1 || $hours > 24 || post_num('shiftHours', 0) != $hours) {
            flash_error('Standard shift hours must be a whole number between 1 and 24');
            redirect(url('shifts'));
        }
        if ($mult < 1 || $mult > 5) {
            flash_error('OT multiplier must be between 1 and 5');
            redirect(url('shifts'));
        }
        $mult = round($mult, 2);
        $stmt = get_pdo()->prepare('UPDATE companies SET shiftHours = ?, otMultiplier = ? WHERE id = ?');
        $stmt->execute([$hours, $mult, $co['id']]);
        flash_success('OT policy updated for ' . $co['name']);
    }
    redirect(url('shifts'));
}

if (is_post() && post('action') === 'delete_confirmed') {
    csrf_verify();
    $sh = db_find('shiftPatterns', post('id'));
    if (!$sh || ($sh['companyId'] ?? '') !== $co['id']) { flash_error('Shift pattern not found'); redirect(url('shifts')); }
    $inUse = false;
    foreach (db_scoped('employees') as $emp) if (($emp['shiftId'] ?? '') === $sh['id']) { $inUse = true; break; }
    if ($inUse) {
        flash_error('Cannot delete "' . $sh['name'] . '" — it is assigned to one or more employees');
    } else {
        db_delete('shiftPatterns', $sh['id']);
        flash_success('Shift pattern deleted');
    }
    redirect(url('shifts'));
}

$all = db_scoped('shiftPatterns');

if (get('export') === 'csv') {
    $rows = [];
    foreach ($all as $s) {
        $rows[] = [
            $s['id'] ?? '',
            $s['name'] ?? '',
            $s['startTime'] ?? '',
            $s['endTime'] ?? '',
            $s['hours'] ?? 0,
            ((float)($s['otMultiplier'] ?? 0) > 0) ? $s['otMultiplier'] : 'Company default',
            $s['breakMinutes'] ?? 0,
            $s['description'] ?? ''
        ];
    }
    csv_download($co['code'] . '_ShiftPatterns.csv', [
        'Shift ID', 'Shift Name', 'Start Time', 'End Time', 'Duration (hrs)', 'OT Multiplier',
        'Break Duration (mins)', 'Description / Notes'
    ], $rows);
}
if (get('export') === 'print') {
    $rows = [];
    foreach ($all as $i => $s) {
        $rows[] = [$i + 1, h(($s['name'] ?? '') ?: '-'), h(($s['startTime'] ?? '') ?: '-'), h(($s['endTime'] ?? '') ?: '-'), h(hrms_n($s['hours'] ?? 0) . ' hrs')];
    }
    print_document('Shift Patterns List', ['#', 'Shift Name', 'Start', 'End', 'Duration'], $rows);
}

$shiftHours = hrms_n($co['shiftHours'] ?? 12);
$otMult = (string)($co['otMultiplier'] ?? '1.5');
layout_start('shifts');
?>
    <div class="page-head">
      <div><h3>Shift &amp; OT Configuration</h3><div class="desc"><?= h($co['name']) ?> &middot; dynamic shift patterns, per-company OT rules</div></div>
      <div class="page-head-right">
        <?= hrms_export_buttons('btnExportShifts') ?>
        <a class="btn btn-pp" id="btnNewShift" href="<?= h(url('shiftform')) ?>" style="text-decoration:none"><i class="fa-solid fa-plus me-1"></i>Add Shift Pattern</a>
      </div>
    </div>
    <div class="card-pp">
      <h6><i class="fa-solid fa-business-time"></i> OT Policy — <?= h($co['name']) ?></h6>
      <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_ot">
      <div class="row g-3">
        <div class="col-5"><label class="form-label">STANDARD SHIFT HOURS</label><input type="number" class="form-control" name="shiftHours" id="cfgShiftHours" value="<?= h($shiftHours) ?>"></div>
        <div class="col-5"><label class="form-label">OT MULTIPLIER</label><input type="number" step="0.1" class="form-control" name="otMultiplier" id="cfgOtMult" value="<?= h($otMult) ?>"></div>
        <div class="col-2 d-flex align-items-end"><button class="btn btn-pp" id="btnSaveOtPolicy" type="submit" style="width:100%">Save OT Policy</button></div>
      </div>
      </form>
      <div style="font-size:11.5px;color:var(--pp-stone-500);margin-top:8px"><i class="fa-solid fa-circle-info me-1"></i>Any work beyond <?= h($shiftHours) ?> hrs/day auto-converts to OT at <?= h($otMult) ?>x rate. Configurable per company.</div>
    </div>
    <div class="card-pp list-filter-card"><div class="list-filter-row">
      <div class="list-filter-field" style="flex:1;min-width:220px"><label>Search</label>
        <div class="list-search-wrap"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" id="shiftSearch" class="list-search-box" placeholder="Search by shift name…" autocomplete="off"></div>
      </div>
    </div></div>
    <div class="card-pp card-flush">
      <h6 style="padding:14px 16px 0"><i class="fa-solid fa-clock"></i> Shift Patterns</h6>
      <table class="pp-table">
        <thead><tr><th style="width:4%">S.No</th><th>Shift Name</th><th>Start</th><th>End</th><th>Duration</th><th>OT Multiplier</th><th style="text-align:right">Actions</th></tr></thead>
        <tbody id="shiftTbody"><tr><td colspan="6"><div class="empty-state"><i class="fa-solid fa-spinner fa-spin"></i>Loading shift patterns&hellip;</div></td></tr></tbody>
      </table>
      <div id="shiftPager"></div>
    </div>
<script>
(function () {
  var BASE = window.APP_BASE_URL || '';
  var csrf = window.CSRF_TOKEN || '';
  var tbody = document.getElementById('shiftTbody');
  var pager = ppClientPaginate(document.getElementById('shiftPager'), function (pageItems, start) { render(pageItems, start); });
  var searchEl = document.getElementById('shiftSearch');
  var allShifts = [];

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function n(v) { var f = Number(v) || 0; return f === Math.floor(f) ? String(f) : String(f); }

  function applyFilters() {
    var q = (searchEl.value || '').trim().toLowerCase();
    var filtered = !q ? allShifts : allShifts.filter(function (s) {
      return (s.name || '').toLowerCase().indexOf(q) !== -1;
    });
    pager.setData(filtered);
  }

  searchEl.addEventListener('input', applyFilters);

  function load() {
    fetch(BASE + '/api/shifts.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) { allShifts = data.shiftPatterns || []; applyFilters(); })
      .catch(function () {
        tbody.innerHTML = '<tr><td colspan="6"><div class="empty-state">Could not load shift patterns.</div></td></tr>';
      });
  }

  function render(list, start) {
    if (!list.length) { tbody.innerHTML = '<tr><td colspan="7"><div class="empty-state"><i class="fa-solid fa-inbox"></i>No shift patterns configured</div></td></tr>'; return; }
    tbody.innerHTML = '';
    list.forEach(function (s, i) {
      i += start;
      var viewUrl = BASE + '/pages/shiftdetail.php?id=' + encodeURIComponent(s.id);
      var editUrl = BASE + '/pages/shiftform.php?id=' + encodeURIComponent(s.id);
      var tr = document.createElement('tr');
      tr.innerHTML =
        '<td class="mono" style="color:var(--pp-stone-400)">' + (i + 1) + '</td>' +
        '<td>' + esc(s.name || '') + '</td><td class="mono">' + esc(s.startTime || '') + '</td><td class="mono">' + esc(s.endTime || '') + '</td>' +
        '<td class="mono">' + esc(n(s.hours)) + ' hrs</td>' +
        '<td class="mono">' + (Number(s.otMultiplier) > 0 ? esc(n(s.otMultiplier)) + 'x' : 'Company default') + '</td>' +
        '<td style="white-space:nowrap;text-align:right">' +
          '<details class="action-menu"><summary class="icon-btn" title="Actions"><i class="fa-solid fa-ellipsis-vertical"></i></summary>' +
          '<ul class="dropdown-menu dropdown-menu-end">' +
            '<li><a class="dropdown-item" href="' + esc(viewUrl) + '"><i class="fa-solid fa-eye"></i>View</a></li>' +
            '<li><a class="dropdown-item" href="' + esc(editUrl) + '"><i class="fa-solid fa-pen"></i>Edit</a></li>' +
            '<li><button type="button" class="dropdown-item text-danger shift-del" data-id="' + esc(s.id) + '" data-name="' + esc(s.name || s.id) + '" style="width:100%;border:0;background:none;text-align:left"><i class="fa-solid fa-trash"></i>Delete</button></li>' +
          '</ul></details>' +
        '</td>';
      tbody.appendChild(tr);
    });
  }

  tbody.addEventListener('click', function (e) {
    var btn = e.target.closest('.shift-del');
    if (!btn) return;
    var msg = 'Delete Shift Pattern "' + btn.dataset.name + '"? This cannot be undone. It cannot be deleted while assigned to an employee.';
    var confirmed = window.ppConfirm ? window.ppConfirm(msg, { title: 'Delete Shift Pattern?', label: 'Delete' }) : Promise.resolve(confirm(msg));
    confirmed.then(function (ok) {
      if (!ok) return;
      fetch(BASE + '/api/shifts.php?id=' + encodeURIComponent(btn.dataset.id), {
        method: 'DELETE',
        credentials: 'same-origin',
        headers: { 'X-CSRF-Token': csrf }
      })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) {
          if (res.ok) { load(); }
          else { alert(res.data.error || 'Could not delete shift pattern.'); }
        })
        .catch(function () { alert('Could not delete shift pattern.'); });
    });
  });

  load();
})();
</script>
<?php layout_end();
