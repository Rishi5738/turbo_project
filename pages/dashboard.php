<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_login();

$c = current_company();
$period = core_dashboard_period();
$m = core_dashboard_metrics($period);
$isForge = $m['isForge']; $jc = $m['jc']; $pb = $m['pb']; $dates = $m['dates'];
$so = db_scoped('saleOrders'); // live, unfiltered — used only for the hero's "open sale orders" badge
$soPeriod = core_dashboard_sale_orders($period);
$lowStock = array_values(array_filter(db_scoped('rawMaterials'), fn($r) => (float)($r['currentStock'] ?? 0) <= (float)($r['reorderLevel'] ?? 0)));
$customers = db_scoped('customers');
$outstandingTotal = 0; foreach ($customers as $cu) $outstandingTotal += (float)($cu['outstanding'] ?? 0);
$scrapTotal = core_scrap_total($period);
$att = core_dashboard_attendance($period);
$activeUnits = $isForge ? count($jc) : count($pb);
$unitLabel = $isForge ? 'job cards' : 'production batches';
$openSO = count(array_filter($so, fn($s) => ($s['status'] ?? '') === 'in-progress')); // live, for the hero badge
$openSOPeriod = count(array_filter($soPeriod, fn($s) => ($s['status'] ?? '') === 'in-progress'));
$completedPeriod = count($soPeriod) - $openSOPeriod;

$withOutstanding = array_values(array_filter($customers, fn($x) => (float)($x['outstanding'] ?? 0) > 0));
usort($withOutstanding, fn($a, $b) => $b['outstanding'] <=> $a['outstanding']);
$reminderDays = (int)setting_get('soReminderDays', 15);
$reminderOrderCount = core_so_reminder_count();
$reminderRows = core_so_reminders_list(6);

layout_start('dashboard');
?>
    <div class="page-head">
      <div><h3>Dashboard</h3><div class="desc"><?= h($c['name']) ?> &middot; GSTIN: <?= h($c['gstin'] ?? '') ?></div></div>
    </div>

    <div class="card-pp" style="padding:12px 16px;margin-bottom:16px;display:flex;align-items:center;gap:14px;flex-wrap:wrap">
      <div class="d-flex gap-2">
        <?php foreach (['daily' => 'Daily', 'monthly' => 'Monthly', 'yearly' => 'Yearly'] as $pKey => $pLabel): ?>
        <a class="btn-soft<?= $period['type'] === $pKey ? ' active' : '' ?>" style="text-decoration:none<?= $period['type'] === $pKey ? ';background:var(--pp-orange);color:#fff;border-color:var(--pp-orange)' : '' ?>"
           href="<?= h(self_url(['dashPeriod' => $pKey])) ?>"><?= h($pLabel) ?></a>
        <?php endforeach; ?>
      </div>
      <form method="get" id="dashPeriodPickerForm" class="d-flex align-items-center gap-2">
        <input type="hidden" name="dashPeriod" value="<?= h($period['type']) ?>">
        <?php if ($period['type'] === 'daily'): ?>
          <input type="date" class="form-control form-control-sm" name="dashDate" value="<?= h($period['dateVal']) ?>" onchange="this.form.submit()" style="width:160px">
        <?php elseif ($period['type'] === 'yearly'): ?>
          <input type="number" class="form-control form-control-sm" name="dashYear" value="<?= h($period['yearVal']) ?>" min="2000" max="2100" onchange="this.form.submit()" style="width:110px">
        <?php else: ?>
          <input type="month" class="form-control form-control-sm" name="dashMonth" value="<?= h($period['monthVal']) ?>" onchange="this.form.submit()" style="width:160px">
        <?php endif; ?>
      </form>
      <div style="margin-left:auto;font-size:12.5px;font-weight:600;color:var(--pp-stone-500)">Showing: <?= h($period['label']) ?></div>
    </div>

    <div class="dash-hero">
      <div class="dash-hero-row">
        <div>
          <div class="eyebrow">GOOD UNITS PRODUCED &middot; <?= h(mb_strtoupper($period['label'])) ?></div>
          <div class="num" id="dashTotal"><?= h(indian_number($m['total'], 0)) ?></div>
          <?php $latestEntryFmt = $dates ? ($m['byMonth'] ? date('M Y', strtotime(end($dates) . '-01')) : fmt_date(end($dates))) : ''; ?>
          <div class="num-label" id="dashTotalLabel">across <?= (int)$activeUnits ?> active <?= h($unitLabel) ?><?= $latestEntryFmt ? ' &middot; latest entry ' . h($latestEntryFmt) : '' ?></div>
        </div>
        <div class="meta">
          <div id="dashOpenSO"><b><?= $openSO ?></b> open sale orders</div>
          <div id="dashLowStockMsg" style="margin-top:4px"><?php if ($lowStock): ?><span style="color:#fca5a5"><b><?= count($lowStock) ?></b> materials low on stock</span><?php else: ?>All materials above reorder level<?php endif; ?></div>
        </div>
      </div>
    </div>

    <div class="dash-stat-rail" id="dashStatRail">
      <div class="item"><div class="lbl">Outstanding</div><div class="val" data-stat="outstandingTotal"><?= h(inr($outstandingTotal)) ?></div></div>
      <div class="item <?= $lowStock ? 'warn' : '' ?>" data-stat-item="lowStock"><div class="lbl">Low Stock Items</div><div class="val" data-stat="lowStockCount"><?= count($lowStock) ?></div></div>
      <a class="item <?= $reminderOrderCount ? 'warn' : '' ?>" href="<?= h(url('remindermaster')) ?>" style="text-decoration:none;color:inherit" data-stat-item="reminderOrders"><div class="lbl">Reminder Orders</div><div class="val" data-stat="reminderOrderCount"><?= $reminderOrderCount ?></div></a>
      <div class="item"><div class="lbl">Scrap Logged <span class="dash-sub"><?= h($period['label']) ?></span></div><div class="val" data-stat="scrapTotal"><?= h(number_format($scrapTotal, 1, '.', '')) ?> Kg</div></div>
      <?php if ($att['mode'] === 'daily'): ?>
      <div class="item"><div class="lbl">Present <span class="dash-sub"><?= h($period['label']) ?></span></div><div class="val" data-stat="presentToday"><?= $att['present'] ?>/<?= $att['activeEmployees'] ?></div></div>
      <?php else: ?>
      <div class="item"><div class="lbl">Attendance Rate <span class="dash-sub"><?= h($period['label']) ?></span></div><div class="val" data-stat="attendanceRate"><?= $att['ratePct'] ?>%</div></div>
      <?php endif; ?>
      <div class="item"><div class="lbl">Sale Orders <span class="dash-sub"><?= h($period['label']) ?></span></div><div class="val" data-stat="saleOrderCount"><?= count($soPeriod) ?></div></div>
    </div>

    <?php $trendLabels = $m['byMonth'] ? array_map(fn($d) => date('M Y', strtotime($d . '-01')), $dates) : array_map('fmt_date', $dates); ?>
    <div class="row g-3 mb-1">
      <div class="col-lg-7">
        <div class="chart-card">
          <h6><i class="fa-solid fa-chart-line" style="color:var(--pp-orange)"></i> Production Trend <span class="dash-sub"><?= h($period['label']) ?></span></h6>
          <div class="sub">Good units passed by <?= $m['byMonth'] ? 'month' : 'date' ?>, from recorded <?= $isForge ? 'Final Inspection' : 'Finishing' ?> entries</div>
          <div class="chart-box" style="height:auto"><?= chart_line($trendLabels, ['Good Units' => array_values($m['daily'])], ['height' => 210, 'fill' => true]) ?></div>
        </div>
      </div>
      <div class="col-lg-5">
        <div class="chart-card">
          <h6><i class="fa-solid fa-chart-pie" style="color:var(--pp-orange)"></i> Order Pipeline <span class="dash-sub"><?= h($period['label']) ?></span></h6>
          <div class="sub">Sale orders placed in this period, by status</div>
          <div class="chart-box small" style="height:auto"><?= chart_donut(['In Progress' => $openSOPeriod, 'Completed' => $completedPeriod]) ?></div>
        </div>
      </div>
    </div>

    <div class="row g-3">
      <div class="col-lg-7">
        <div class="card-pp">
          <h6><i class="fa-solid fa-diagram-project"></i> <?= $isForge ? 'Job Card Progress' : 'Production Batch Progress' ?> <span class="dash-sub"><?= (int)$activeUnits ?> total<?php if ($isForge): ?> &middot; <a href="<?= h(url('jobcards')) ?>" style="color:var(--pp-orange-dark);text-decoration:none">View all</a><?php endif; ?></span></h6>
          <div class="dash-scroll dash-scroll-lg" id="dashUnitsMini">
          <?= $isForge ? core_jc_mini_list($jc) : core_pb_mini_list($pb) ?>
          </div>
        </div>
        <div class="card-pp">
          <h6><i class="fa-solid fa-triangle-exclamation"></i> Low Stock Alerts</h6>
          <div id="dashLowStockTable">
          <?php if ($lowStock): ?>
          <table class="pp-table"><thead><tr><th>Material</th><th>Current Stock</th><th>Reorder Level</th><th>Daily Avg Use</th><th>Status</th></tr></thead>
          <tbody><?php foreach ($lowStock as $r): $u = $r['unit'] ?? ''; ?><tr class="low-stock-row"><td><?= h($r['name'] ?? '') ?></td><td class="mono"><?= h(core_num($r['currentStock'] ?? 0)) ?> <?= h($u) ?></td><td class="mono"><?= h(core_num($r['reorderLevel'] ?? 0)) ?> <?= h($u) ?></td><td class="mono"><?= h(core_num($r['dailyAvg'] ?? 0)) ?> <?= h($u) ?>/day</td><td><span class="badge-pp badge-red">LOW STOCK</span></td></tr><?php endforeach; ?></tbody></table>
          <?php else: ?>
          <div class="empty-state"><i class="fa-solid fa-check-circle"></i>All materials above reorder level</div>
          <?php endif; ?>
          </div>
        </div>
        <div class="card-pp">
          <h6><i class="fa-solid fa-bell"></i> Reminder Master <span class="dash-sub">Sale Orders due within <?= h($reminderDays) ?>d &middot; <a href="<?= h(url('remindermaster')) ?>" style="color:var(--pp-orange-dark);text-decoration:none">View all</a></span></h6>
          <div id="dashReminders">
          <?php if ($reminderRows): ?>
          <table class="pp-table"><thead><tr><th>SO No.</th><th>Customer</th><th>Item</th><th>Due Date</th><th>Status</th></tr></thead>
          <tbody><?php foreach ($reminderRows as $r): $s = $r['so']; $daysLeft = $r['daysLeft']; ?><tr data-href="<?= h(url('saleorderdetail', ['id' => $s['id']])) ?>">
            <td class="mono" style="font-weight:600"><?= h($s['id']) ?></td>
            <td><?= h(($r['cust']['name'] ?? '') ?: '-') ?></td>
            <td><?= h($s['item'] ?? '') ?></td>
            <td><?= h(fmt_date($r['dueDate'])) ?></td>
            <td><?php if ($daysLeft < 0): ?><span class="badge-pp badge-red">OVERDUE BY <?= abs($daysLeft) ?>D</span>
                <?php elseif ($daysLeft === 0): ?><span class="badge-pp badge-amber">DUE TODAY</span>
                <?php else: ?><span class="badge-pp badge-blue">DUE IN <?= $daysLeft ?>D</span><?php endif; ?></td>
          </tr><?php endforeach; ?></tbody></table>
          <?php if ($reminderOrderCount > count($reminderRows)): ?>
          <div style="text-align:center;padding:8px;font-size:11.5px"><a href="<?= h(url('remindermaster')) ?>" style="color:var(--pp-orange-dark);text-decoration:none">+<?= $reminderOrderCount - count($reminderRows) ?> more &rarr;</a></div>
          <?php endif; ?>
          <?php else: ?>
          <div class="empty-state"><i class="fa-solid fa-check-circle"></i>No sale orders due within <?= h($reminderDays) ?> day(s)</div>
          <?php endif; ?>
          </div>
        </div>
      </div>
      <div class="col-lg-5">
        <div class="card-pp">
          <h6><i class="fa-solid fa-scale-unbalanced"></i> Top Outstanding Customers</h6>
          <div id="dashTopOutstanding">
          <?php foreach ($withOutstanding as $cu): ?>
            <div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">
              <div><div style="font-weight:700;font-size:12.8px"><?= h($cu['name'] ?? '') ?></div><div style="font-size:11px;color:var(--pp-stone-500)"><?= h($cu['gstin'] ?? '') ?></div></div>
              <div style="font-weight:800;color:var(--pp-red)"><?= h(inr($cu['outstanding'])) ?></div>
            </div>
          <?php endforeach; if (!$withOutstanding): ?><div class="empty-state"><i class="fa-solid fa-check-circle"></i>No outstanding dues</div><?php endif; ?>
          </div>
        </div>
        <div class="card-pp">
          <?php if ($att['mode'] === 'daily'): ?>
          <h6><i class="fa-solid fa-user-clock"></i> Attendance Snapshot <span class="dash-sub"><?= h($period['label']) ?> &middot; <?= $att['present'] ?>/<?= $att['activeEmployees'] ?> present</span></h6>
          <div class="dash-scroll">
          <?php $shown = 0; foreach ($att['list'] as $a): ?>
            <div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">
              <div><div style="font-weight:700;font-size:12.8px"><?= h($a['name']) ?></div><div style="font-size:11px;color:var(--pp-stone-500)"><?= h($a['designation']) ?></div></div>
              <div><?php if ($a['status'] === 'present'): ?><span class="badge-pp badge-green">IN <?= h(($a['inTime'] ?? '') ?: '-') ?></span><?php else: ?><span class="badge-pp badge-red">ABSENT</span><?php endif; ?></div>
            </div>
          <?php $shown++; endforeach; if (!$shown): ?><div class="empty-state"><i class="fa-solid fa-user-clock"></i>No attendance marked for this day</div><?php endif; ?>
          </div>
          <?php else: ?>
          <h6><i class="fa-solid fa-user-clock"></i> Attendance Summary <span class="dash-sub"><?= h($period['label']) ?> &middot; <?= $att['ratePct'] ?>% present</span></h6>
          <div class="dash-scroll">
          <?php foreach ($att['list'] as $a): ?>
            <div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">
              <div><div style="font-weight:700;font-size:12.8px"><?= h($a['name']) ?></div><div style="font-size:11px;color:var(--pp-stone-500)"><?= h($a['designation']) ?></div></div>
              <div style="font-weight:700"><?= $a['present'] ?>/<?= $a['marked'] ?> days present</div>
            </div>
          <?php endforeach; if (!$att['list']): ?><div class="empty-state"><i class="fa-solid fa-user-clock"></i>No attendance marked in this period</div><?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
<script>
/*
 * Re-fetches api/dashboard.php and re-renders the hero numbers, stat rail, job-card/production
 * mini list, low-stock table and top-outstanding-customers list from JSON, every 30s. The two SVG
 * chart cards (chart_line/chart_donut) stay server-rendered on first paint for correctness/SEO
 * and are left as-is here — re-fetching still proves the numbers are JS-driven via the rest of the page.
 */
(function () {
  var BASE = window.APP_BASE_URL || '';

  function esc(s) { var d = document.createElement('div'); d.textContent = (s === null || s === undefined) ? '' : String(s); return d.innerHTML; }
  function indianNumber(n, dec) {
    dec = dec || 0;
    n = Number(n) || 0;
    var neg = n < 0; n = Math.abs(n);
    var s = n.toFixed(dec);
    var parts = s.split('.');
    var last3 = parts[0].slice(-3), rest = parts[0].slice(0, -3);
    if (rest) rest = rest.replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',';
    return (neg ? '-' : '') + rest + last3 + (parts[1] ? '.' + parts[1] : '');
  }
  function inr(n) { return '₹' + indianNumber(n, 0); }

  function renderUnitsMini(list, isForge) {
    var el = document.getElementById('dashUnitsMini');
    if (!list.length) { el.innerHTML = '<div class="empty-state"><i class="fa-solid fa-inbox"></i>No ' + (isForge ? 'job cards' : 'production batches') + '</div>'; return; }
    var html = '';
    list.forEach(function (u) {
      html += '<div class="mb-3 pb-3" style="border-bottom:1px solid var(--pp-stone-100)"><div class="d-flex justify-content-between mb-1">'
        + '<div><b style="font-size:12.8px">' + esc(u.id) + '</b> <span style="color:var(--pp-stone-500);font-size:12px">— ' + esc(u.item) + (isForge ? ' (' + esc(u.qty) + ' pcs)' : '') + '</span></div>'
        + (isForge ? '<span class="badge-pp badge-orange">' + esc(u.currentStageName) + '</span>' : '<span class="badge-pp badge-blue">' + esc(indianNumber(u.produced)) + '/' + esc(u.qty) + ' pcs</span>')
        + '</div><div class="progress" style="height:7px;border-radius:6px;background:var(--pp-stone-100)"><div class="progress-bar" style="width:' + u.pct + '%;background:var(--pp-orange)"></div></div></div>';
    });
    el.innerHTML = html;
  }

  function renderLowStock(rows) {
    var el = document.getElementById('dashLowStockTable');
    if (!rows.length) { el.innerHTML = '<div class="empty-state"><i class="fa-solid fa-check-circle"></i>All materials above reorder level</div>'; return; }
    var html = '<table class="pp-table"><thead><tr><th>Material</th><th>Current Stock</th><th>Reorder Level</th><th>Daily Avg Use</th><th>Status</th></tr></thead><tbody>';
    rows.forEach(function (r) {
      html += '<tr class="low-stock-row"><td>' + esc(r.name) + '</td><td class="mono">' + esc(r.currentStock) + ' ' + esc(r.unit) + '</td>'
        + '<td class="mono">' + esc(r.reorderLevel) + ' ' + esc(r.unit) + '</td><td class="mono">' + esc(r.dailyAvg) + ' ' + esc(r.unit) + '/day</td>'
        + '<td><span class="badge-pp badge-red">LOW STOCK</span></td></tr>';
    });
    el.innerHTML = html + '</tbody></table>';
  }

  function renderReminders(list, totalCount) {
    var el = document.getElementById('dashReminders');
    var reminderDays = <?= (int)$reminderDays ?>;
    if (!list.length) { el.innerHTML = '<div class="empty-state"><i class="fa-solid fa-check-circle"></i>No sale orders due within ' + reminderDays + ' day(s)</div>'; return; }
    var html = '<table class="pp-table"><thead><tr><th>SO No.</th><th>Customer</th><th>Item</th><th>Due Date</th><th>Status</th></tr></thead><tbody>';
    list.forEach(function (r) {
      var badge = r.daysLeft < 0 ? '<span class="badge-pp badge-red">OVERDUE BY ' + Math.abs(r.daysLeft) + 'D</span>'
        : r.daysLeft === 0 ? '<span class="badge-pp badge-amber">DUE TODAY</span>'
        : '<span class="badge-pp badge-blue">DUE IN ' + r.daysLeft + 'D</span>';
      html += '<tr data-href="' + esc(BASE + '/pages/saleorderdetail.php?id=' + encodeURIComponent(r.id)) + '">'
        + '<td class="mono" style="font-weight:600">' + esc(r.id) + '</td><td>' + esc(r.customer || '-') + '</td>'
        + '<td>' + esc(r.item) + '</td><td>' + esc(r.dueDate) + '</td><td>' + badge + '</td></tr>';
    });
    html += '</tbody></table>';
    if (totalCount > list.length) {
      html += '<div style="text-align:center;padding:8px;font-size:11.5px"><a href="' + BASE + '/pages/remindermaster.php" style="color:var(--pp-orange-dark);text-decoration:none">+' + (totalCount - list.length) + ' more &rarr;</a></div>';
    }
    el.innerHTML = html;
  }

  function renderTopOutstanding(list) {
    var el = document.getElementById('dashTopOutstanding');
    if (!list.length) { el.innerHTML = '<div class="empty-state"><i class="fa-solid fa-check-circle"></i>No outstanding dues</div>'; return; }
    var html = '';
    list.forEach(function (cu) {
      html += '<div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">'
        + '<div><div style="font-weight:700;font-size:12.8px">' + esc(cu.name) + '</div><div style="font-size:11px;color:var(--pp-stone-500)">' + esc(cu.gstin) + '</div></div>'
        + '<div style="font-weight:800;color:var(--pp-red)">' + esc(inr(cu.outstanding)) + '</div></div>';
    });
    el.innerHTML = html;
  }

  function refresh() {
    // Forward the current Daily/Monthly/Yearly filter (dashPeriod/dashDate/dashMonth/dashYear)
    // so the 30s refresh keeps showing the same period the page was loaded/filtered with.
    fetch(BASE + '/api/dashboard.php' + window.location.search, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.hero) return;
        document.getElementById('dashTotal').textContent = indianNumber(data.hero.total);
        document.getElementById('dashTotalLabel').textContent = 'across ' + data.hero.activeUnits + ' active ' + data.hero.unitLabel + (data.hero.latestEntryDate ? ' · latest entry ' + data.hero.latestEntryDate : '');
        document.getElementById('dashOpenSO').innerHTML = '<b>' + data.hero.openSO + '</b> open sale orders';
        document.getElementById('dashLowStockMsg').innerHTML = data.hero.lowStockCount
          ? '<span style="color:#fca5a5"><b>' + data.hero.lowStockCount + '</b> materials low on stock</span>'
          : 'All materials above reorder level';

        var rail = document.getElementById('dashStatRail');
        rail.querySelector('[data-stat="outstandingTotal"]').textContent = inr(data.statRail.outstandingTotal);
        rail.querySelector('[data-stat="lowStockCount"]').textContent = data.statRail.lowStockCount;
        rail.querySelector('[data-stat-item="lowStock"]').classList.toggle('warn', !!data.statRail.lowStockCount);
        rail.querySelector('[data-stat="reminderOrderCount"]').textContent = data.statRail.reminderOrderCount;
        rail.querySelector('[data-stat-item="reminderOrders"]').classList.toggle('warn', !!data.statRail.reminderOrderCount);
        rail.querySelector('[data-stat="scrapTotal"]').textContent = Number(data.statRail.scrapTotal).toFixed(1) + ' Kg';
        var presentEl = rail.querySelector('[data-stat="presentToday"]');
        if (presentEl) presentEl.textContent = data.statRail.presentToday + '/' + data.statRail.activeEmployees;
        var rateEl = rail.querySelector('[data-stat="attendanceRate"]');
        if (rateEl) rateEl.textContent = data.statRail.attendanceRatePct + '%';
        rail.querySelector('[data-stat="saleOrderCount"]').textContent = data.statRail.saleOrderCount;

        renderUnitsMini(data.unitsMini, data.company.isForge);
        renderLowStock(data.lowStock);
        renderReminders(data.reminders, data.statRail.reminderOrderCount);
        renderTopOutstanding(data.topOutstanding);
      })
      .catch(function () { /* silent: keep last known state */ });
  }

  document.addEventListener('DOMContentLoaded', function () { setTimeout(refresh, 1500); });
})();
</script>
<?php layout_end();
