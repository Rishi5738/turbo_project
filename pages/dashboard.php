<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
require_once __DIR__ . '/../includes/modules/sales.php';
require_login();

$c = current_company();
$period = core_dashboard_period();
$m = core_dashboard_metrics($period);
$isForge = $m['isForge']; $jc = $m['jc']; $pb = $m['pb']; $dates = $m['dates'];
$so = db_scoped('saleOrders'); // live, unfiltered — used only for the hero's "open sale orders" badge
$soPeriod = core_dashboard_sale_orders($period);
$lowStock = array_values(array_filter(db_scoped('rawMaterials'), fn($r) => (float)($r['currentStock'] ?? 0) <= (float)($r['reorderLevel'] ?? 0)));
$customers = db_scoped('customers');
// Matches the Outstanding page's grand total: invoice-based outstanding plus each customer's unbilled
// Sale Order value (net of advances) - a customer's goods can be fully ordered and in production
// without an invoice raised yet, and that pending value still belongs in the dashboard's headline figure.
$soBalanceByCustomer = [];
foreach (db_scoped('saleOrders') as $so_) {
    $bal = sales_so_uninvoiced_balance($so_);
    if ($bal <= 0.005) continue;
    $cid = $so_['customerId'] ?? '';
    if ($cid === '') continue;
    $soBalanceByCustomer[$cid] = ($soBalanceByCustomer[$cid] ?? 0) + $bal;
}
foreach ($customers as &$cu_) $cu_['totalDue'] = round((float)($cu_['outstanding'] ?? 0) + ($soBalanceByCustomer[$cu_['id']] ?? 0), 2);
unset($cu_);
$outstandingTotal = 0; foreach ($customers as $cu) $outstandingTotal += (float)$cu['totalDue'];
$scrapTotal = core_scrap_total($period);
$att = core_dashboard_attendance($period);
$activeUnits = $isForge ? count($jc) : count($pb);
$unitLabel = $isForge ? 'job cards' : 'production batches';
$openSO = count(array_filter($so, fn($s) => ($s['status'] ?? '') === 'in-progress')); // live, for the hero badge
$openSOPeriod = count(array_filter($soPeriod, fn($s) => ($s['status'] ?? '') === 'in-progress'));
$completedPeriod = count($soPeriod) - $openSOPeriod;
$allTimeMetrics = core_dashboard_metrics(['from' => '0000-01-01', 'to' => '9999-12-31', 'bucket' => 'day']); // all-time, for the hero's "good units produced" total
$goodUnitsTotal = $allTimeMetrics['total'];
$latestEntryDate = $allTimeMetrics['dates'] ? max($allTimeMetrics['dates']) : '';

$withOutstanding = array_values(array_filter($customers, fn($x) => (float)($x['totalDue'] ?? 0) > 0));
usort($withOutstanding, fn($a, $b) => $b['totalDue'] <=> $a['totalDue']);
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
        <label style="font-size:12.5px;font-weight:600;color:var(--pp-stone-500)">From</label>
        <?php if ($period['type'] === 'daily'): ?>
          <input type="date" class="form-control form-control-sm" name="dashDateFrom" value="<?= h($period['dateFromVal']) ?>" onchange="this.form.submit()" style="width:160px">
        <?php elseif ($period['type'] === 'yearly'): ?>
          <input type="date" data-cal-precision="year" class="form-control form-control-sm" name="dashYearFrom" value="<?= h($period['yearFromVal'] . '-01-01') ?>" onchange="this.form.submit()" style="width:120px">
        <?php else: ?>
          <input type="date" data-cal-precision="month" class="form-control form-control-sm" name="dashMonthFrom" value="<?= h($period['monthFromVal'] . '-01') ?>" onchange="this.form.submit()" style="width:160px">
        <?php endif; ?>
        <label style="font-size:12.5px;font-weight:600;color:var(--pp-stone-500)">To</label>
        <?php if ($period['type'] === 'daily'): ?>
          <input type="date" class="form-control form-control-sm" name="dashDateTo" value="<?= h($period['dateToVal']) ?>" onchange="this.form.submit()" style="width:160px">
        <?php elseif ($period['type'] === 'yearly'): ?>
          <input type="date" data-cal-precision="year" class="form-control form-control-sm" name="dashYearTo" value="<?= h($period['yearToVal'] . '-01-01') ?>" onchange="this.form.submit()" style="width:120px">
        <?php else: ?>
          <input type="date" data-cal-precision="month" class="form-control form-control-sm" name="dashMonthTo" value="<?= h($period['monthToVal'] . '-01') ?>" onchange="this.form.submit()" style="width:160px">
        <?php endif; ?>
      </form>
      <div style="margin-left:auto;font-size:12.5px;font-weight:600;color:var(--pp-stone-500)">Showing: <?= h($period['label']) ?></div>
    </div>

    <div class="dash-hero">
      <div class="dash-hero-embers">
        <span style="left:82%;animation-delay:0s"></span>
        <span style="left:90%;animation-delay:1.2s"></span>
        <span style="left:75%;animation-delay:2.4s"></span>
        <span style="left:94%;animation-delay:3.6s"></span>
      </div>
      <div class="dash-hero-row">
        <div>
          <div class="eyebrow">Good Units Produced &middot; All Recorded Entries</div>
          <div class="num" id="dashTotal"><?= h(indian_number($goodUnitsTotal, 0)) ?></div>
          <div class="num-label" id="dashTotalLabel">across <?= (int)$activeUnits ?> active <?= h($unitLabel) ?><?= $latestEntryDate ? ' &middot; latest entry ' . h(fmt_date($latestEntryDate)) : '' ?></div>
        </div>
        <div class="meta">
          <div id="dashOpenSO"><b><?= $openSO ?></b> open sale orders</div>
          <div id="dashLowStockMsg"><a href="<?= h(url('inventory')) ?>" class="dash-hero-warn-link"><b><?= count($lowStock) ?></b> materials low on stock</a></div>
        </div>
      </div>
    </div>

    <div class="dash-stat-rail" id="dashStatRail">
      <div class="item" data-tone="blue"><div class="ico"><i class="fa-solid fa-chart-line"></i></div><div class="lbl">Outstanding</div><div class="val" data-stat="outstandingTotal"><?= h(inr($outstandingTotal)) ?></div></div>
      <div class="item <?= $lowStock ? 'warn' : '' ?>" data-tone="orange" data-stat-item="lowStock"><div class="ico"><i class="fa-solid fa-boxes-stacked"></i></div><div class="lbl">Low Stock Items</div><div class="val" data-stat="lowStockCount"><?= count($lowStock) ?></div></div>
      <a class="item <?= $reminderOrderCount ? 'warn' : '' ?>" href="<?= h(url('remindermaster')) ?>" style="text-decoration:none" data-tone="violet" data-stat-item="reminderOrders"><div class="ico"><i class="fa-solid fa-bell"></i></div><div class="lbl">Reminder Orders</div><div class="val" data-stat="reminderOrderCount"><?= $reminderOrderCount ?></div></a>
      <div class="item" data-tone="teal"><div class="ico"><i class="fa-solid fa-recycle"></i></div><div class="lbl">Scrap Logged <span class="dash-sub"><?= h($period['label']) ?></span></div><div class="val" data-stat="scrapTotal"><?= h(number_format($scrapTotal, 1, '.', '')) ?> Kg</div></div>
      <?php if ($att['mode'] === 'daily'): ?>
      <div class="item" data-tone="amber"><div class="ico"><i class="fa-solid fa-calendar-check"></i></div><div class="lbl">Present <span class="dash-sub"><?= h($period['label']) ?></span></div><div class="val" data-stat="presentToday"><?= $att['present'] ?>/<?= $att['activeEmployees'] ?></div></div>
      <?php else: ?>
      <div class="item" data-tone="amber"><div class="ico"><i class="fa-solid fa-calendar-check"></i></div><div class="lbl">Attendance Rate <span class="dash-sub"><?= h($period['label']) ?></span></div><div class="val" data-stat="attendanceRate"><?= $att['ratePct'] ?>%</div></div>
      <?php endif; ?>
      <div class="item" data-tone="pink"><div class="ico"><i class="fa-solid fa-cart-shopping"></i></div><div class="lbl">Sale Orders <span class="dash-sub"><?= h($period['label']) ?></span></div><div class="val" data-stat="saleOrderCount"><?= count($soPeriod) ?></div></div>
    </div>

    <?php
    $trend = core_dashboard_trend($period, $m['entries']);
    $trendUnit = $period['type'] === 'yearly' ? 'year' : ($period['type'] === 'monthly' ? 'month' : 'day');
    ?>
    <div class="row g-3 mb-1">
      <div class="col-lg-7">
        <div class="chart-card dark-trend">
          <h6><i class="fa-solid fa-chart-line" style="color:var(--pp-orange)"></i> Production Trend <span class="dash-sub">last 12 <?= h($trendUnit) ?>s</span></h6>
          <div class="sub">Good units passed per <?= h($trendUnit) ?>, from recorded <?= $isForge ? 'Final Inspection' : 'Finishing' ?> entries</div>
          <div class="chart-box" style="height:auto"><?= chart_trend_glow($trend['labels'], $trend['values'], ['height' => 210]) ?></div>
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
          <div id="dashUnitsMini">
          <?= $isForge ? core_jc_mini_list(array_slice($jc, 0, 5)) : core_pb_mini_list(array_slice($pb, 0, 5)) ?>
          </div>
        </div>
        <div class="card-pp">
          <h6><i class="fa-solid fa-triangle-exclamation"></i> Low Stock Alerts <?php if ($lowStock): ?><span class="dash-sub"><?= count($lowStock) ?> total &middot; <a href="<?= h(url('inventory')) ?>" style="color:var(--pp-orange-dark);text-decoration:none">View all</a></span><?php endif; ?></h6>
          <div id="dashLowStockTable">
          <?php if ($lowStock): ?>
          <table class="pp-table"><thead><tr><th>Material</th><th>Current Stock</th><th>Reorder Level</th><th>Daily Avg Use</th><th>Status</th></tr></thead>
          <tbody><?php foreach (array_slice($lowStock, 0, 5) as $r): $u = $r['unit'] ?? ''; ?><tr class="low-stock-row"><td><?= h($r['name'] ?? '') ?></td><td class="mono"><?= h(core_num($r['currentStock'] ?? 0)) ?> <?= h($u) ?></td><td class="mono"><?= h(core_num($r['reorderLevel'] ?? 0)) ?> <?= h($u) ?></td><td class="mono"><?= h(core_num($r['dailyAvg'] ?? 0)) ?> <?= h($u) ?>/day</td><td><span class="badge-pp badge-red">LOW STOCK</span></td></tr><?php endforeach; ?></tbody></table>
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
          <h6><i class="fa-solid fa-scale-unbalanced"></i> Top Outstanding Customers <?php if ($withOutstanding): ?><span class="dash-sub"><?= count($withOutstanding) ?> total &middot; <a href="<?= h(url('outstanding')) ?>" style="color:var(--pp-orange-dark);text-decoration:none">View all</a></span><?php endif; ?></h6>
          <div id="dashTopOutstanding">
          <?php foreach (array_slice($withOutstanding, 0, 5) as $cu): ?>
            <div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">
              <div><div style="font-weight:700;font-size:12.8px"><?= h($cu['name'] ?? '') ?></div><div style="font-size:11px;color:var(--pp-stone-500)"><?= h($cu['gstin'] ?? '') ?></div></div>
              <div style="font-weight:800;color:var(--pp-red)"><?= h(inr($cu['totalDue'])) ?></div>
            </div>
          <?php endforeach; if (!$withOutstanding): ?><div class="empty-state"><i class="fa-solid fa-check-circle"></i>No outstanding dues</div><?php endif; ?>
          </div>
        </div>
        <div class="card-pp">
          <?php if ($att['mode'] === 'daily'): ?>
          <h6><i class="fa-solid fa-user-clock"></i> Attendance Snapshot <span class="dash-sub"><?= h($period['label']) ?> &middot; <?= $att['present'] ?>/<?= $att['activeEmployees'] ?> present &middot; <a href="<?= h(url('attendance')) ?>" style="color:var(--pp-orange-dark);text-decoration:none">View all</a></span></h6>
          <div class="dash-scroll">
          <?php $shown = 0; foreach (array_slice($att['list'], 0, 5) as $a): ?>
            <div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">
              <div><div style="font-weight:700;font-size:12.8px"><?= h($a['name']) ?></div><div style="font-size:11px;color:var(--pp-stone-500)"><?= h($a['designation']) ?></div></div>
              <div><?php if ($a['status'] === 'present'): ?><span class="badge-pp badge-green">IN <?= h(($a['inTime'] ?? '') ?: '-') ?></span><?php else: ?><span class="badge-pp badge-red">ABSENT</span><?php endif; ?></div>
            </div>
          <?php $shown++; endforeach; if (!$shown): ?><div class="empty-state"><i class="fa-solid fa-user-clock"></i>No attendance marked for this day</div><?php endif; ?>
          </div>
          <?php else: ?>
          <h6><i class="fa-solid fa-user-clock"></i> Attendance Summary <span class="dash-sub"><?= h($period['label']) ?> &middot; <?= $att['ratePct'] ?>% present &middot; <a href="<?= h(url('attendance', ['tab' => 'summary'])) ?>" style="color:var(--pp-orange-dark);text-decoration:none">View all</a></span></h6>
          <div class="dash-scroll">
          <?php foreach (array_slice($att['list'], 0, 5) as $a): ?>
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

  function stageTrack(currentStage, stageNames) {
    var html = '<div class="stage-track">';
    stageNames.forEach(function (s, i) {
      var done = i < currentStage;
      var active = i === currentStage;
      var rowCls = (i > 0 && i - 1 < currentStage ? ' line-l-done' : '') + (done ? ' line-r-done' : '');
      var dotCls = done ? 'done' : (active ? 'active' : '');
      var content = done ? '<i class="fa-solid fa-check"></i>' : (i + 1);
      html += '<div class="stage-col"><div class="stage-dot-row' + rowCls + '"><div class="stage-dot ' + dotCls + '" title="' + esc(s) + '">' + content + '</div></div>'
        + '<div class="stage-label">' + esc(s.split(' ')[0]) + '</div></div>';
    });
    return html + '</div>';
  }

  function renderUnitsMini(list, isForge, stageNames) {
    var el = document.getElementById('dashUnitsMini');
    if (!list.length) { el.innerHTML = '<div class="empty-state"><i class="fa-solid fa-inbox"></i>No ' + (isForge ? 'job cards' : 'production batches') + '</div>'; return; }
    var html = '';
    list.slice(0, 5).forEach(function (u) {
      html += '<div class="mb-3 pb-3" style="border-bottom:1px solid var(--pp-stone-100)"><div class="d-flex justify-content-between mb-1">'
        + '<div><b style="font-size:12.8px">' + esc(u.id) + '</b> <span style="color:var(--pp-stone-500);font-size:12px">— ' + esc(u.item) + (isForge ? ' (' + esc(u.qty) + ' pcs)' : '') + '</span></div>'
        + (isForge ? '<span class="badge-pp badge-orange">' + esc(u.currentStageName) + '</span>' : '<span class="badge-pp badge-blue">' + esc(indianNumber(u.produced)) + '/' + esc(u.qty) + ' pcs</span>')
        + '</div>'
        + (isForge ? stageTrack(u.currentStage, stageNames) : '<div class="progress" style="height:7px;border-radius:6px;background:var(--pp-stone-100)"><div class="progress-bar" style="width:' + u.pct + '%;background:var(--pp-orange)"></div></div>')
        + '</div>';
    });
    el.innerHTML = html;
  }

  function renderLowStock(rows) {
    var el = document.getElementById('dashLowStockTable');
    if (!rows.length) { el.innerHTML = '<div class="empty-state"><i class="fa-solid fa-check-circle"></i>All materials above reorder level</div>'; return; }
    var html = '<table class="pp-table"><thead><tr><th>Material</th><th>Current Stock</th><th>Reorder Level</th><th>Daily Avg Use</th><th>Status</th></tr></thead><tbody>';
    rows.slice(0, 5).forEach(function (r) {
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
    list.slice(0, 5).forEach(function (cu) {
      html += '<div class="d-flex justify-content-between align-items-center py-2" style="border-bottom:1px solid var(--pp-stone-100)">'
        + '<div><div style="font-weight:700;font-size:12.8px">' + esc(cu.name) + '</div><div style="font-size:11px;color:var(--pp-stone-500)">' + esc(cu.gstin) + '</div></div>'
        + '<div style="font-weight:800;color:var(--pp-red)">' + esc(inr(cu.outstanding)) + '</div></div>';
    });
    el.innerHTML = html;
  }

  function refresh() {
    // Forward the current Daily/Monthly/Yearly filter (dashPeriod + its From/To params)
    // so the 30s refresh keeps showing the same period the page was loaded/filtered with.
    fetch(BASE + '/api/dashboard.php' + window.location.search, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.hero) return;
        document.getElementById('dashTotal').textContent = indianNumber(data.hero.total);
        document.getElementById('dashTotalLabel').textContent = 'across ' + data.hero.activeUnits + ' active ' + data.hero.unitLabel + (data.hero.latestEntryDate ? ' · latest entry ' + data.hero.latestEntryDate : '');
        document.getElementById('dashOpenSO').innerHTML = '<b>' + data.hero.openSO + '</b> open sale orders';
        document.getElementById('dashLowStockMsg').innerHTML = data.hero.lowStockCount
          ? '<a href="' + BASE + '/pages/inventory.php" class="dash-hero-warn-link"><b>' + data.hero.lowStockCount + '</b> materials low on stock</a>'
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

        renderUnitsMini(data.unitsMini, data.company.isForge, data.stageNames);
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
