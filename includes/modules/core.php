<?php
/** Shared helpers for the core module (dashboard, reports, machine master, settings). */
require_once __DIR__ . '/sales.php';

const CORE_MACHINE_TYPES = ['Cutting', 'Forging', 'Machining', 'Molding', 'Finishing'];

function core_ordinal(int $n): string {
    return [1 => '1st', 2 => '2nd', 3 => '3rd'][$n] ?? ($n . 'th');
}

/** The four report definitions (legacy REPORT_MASTER_LIST). Descriptions are HTML-safe literals. */
function core_report_list(): array {
    return [
        ['id' => 'reportCycleTime', 'label' => 'Cycle Time Report', 'icon' => 'fa-stopwatch', 'desc' => 'Operation, Quantity, Actual vs Expected Production', 'onlyForge' => true],
        ['id' => 'reportToolBased', 'label' => 'Tool-Based Report', 'icon' => 'fa-screwdriver-wrench', 'desc' => 'Stock &amp; life status of every tool', 'onlyForge' => true],
        ['id' => 'reportToolLife', 'label' => 'Tool Life Monitoring', 'icon' => 'fa-hourglass-half', 'desc' => 'Tools tracked against rated life, most worn first', 'onlyForge' => true],
    ];
}

/** Report Master card grid (shared by the dashboard and reportmaster). */
function core_report_cards(bool $isForge): string {
    $html = '<div class="kpi-row" style="margin-bottom:0">';
    foreach (core_report_list() as $r) {
        if (!empty($r['onlyForge']) && !$isForge) continue;
        $html .= '<a href="' . h(url($r['id'])) . '" class="kpi-card orange" style="cursor:pointer;text-decoration:none;color:inherit">'
            . '<div class="lbl"><i class="fa-solid ' . h($r['icon']) . ' me-1"></i>' . h($r['label']) . '</div>'
            . '<div class="sub" style="margin-top:6px">' . $r['desc'] . '</div></a>';
    }
    return $html . '</div>';
}

/** Legacy stageTrackHtml(). Mirrors production_stage_track() (includes/modules/production.php),
 *  including treating a job card dispatched via the Finished Goods Stock skip shortcut
 *  (jc_dispatched_via_skip(), includes/data.php) as having every earlier stage complete too, so the
 *  dashboard mini-list's dots don't disagree with the job card detail page's own track. */
function core_stage_track(array $jc): string {
    $stages = stages();
    $lastIdx = count($stages) - 1;
    $showSkipped = jc_dispatched_via_skip($jc);
    $html = '<div class="stage-track">';
    foreach ($stages as $i => $s) {
        $done = (($jc['stages'][$s]['status'] ?? '') === 'done') || ($showSkipped && $i < $lastIdx);
        $prevDone = $i > 0 && ((($jc['stages'][$stages[$i - 1]]['status'] ?? '') === 'done') || ($showSkipped && $i - 1 < $lastIdx));
        $dotCls = $done ? 'done' : ($i === (int)($jc['currentStage'] ?? 0) ? 'active' : '');
        $rowCls = ($prevDone ? ' line-l-done' : '') . ($done ? ' line-r-done' : '');
        $content = $done ? '<i class="fa-solid fa-check"></i>' : ($i + 1);
        $html .= '<div class="stage-col"><div class="stage-dot-row' . $rowCls . '"><div class="stage-dot ' . $dotCls . '" title="' . h($s) . '">' . $content . '</div></div>'
            . '<div class="stage-label">' . h(explode(' ', $s)[0]) . '</div></div>';
    }
    return $html . '</div>';
}

function core_jc_mini_list(array $list): string {
    if (!$list) return '<div class="empty-state"><i class="fa-solid fa-inbox"></i>No job cards</div>';
    $html = '';
    foreach ($list as $j) {
        $html .= '<div class="mb-3 pb-3" style="border-bottom:1px solid var(--pp-stone-100)"><div class="d-flex justify-content-between mb-1">'
            . '<div><a href="' . h(url('jobcarddetail', ['id' => $j['id']])) . '" style="color:inherit;text-decoration:none"><b style="font-size:12.8px">' . h($j['id']) . '</b></a> <span style="color:var(--pp-stone-500);font-size:12px">— ' . h($j['item'] ?? '') . ' (' . h($j['qty'] ?? 0) . ' pcs)</span></div>'
            . '<span class="badge-pp badge-orange">' . h(jc_display_stage_name($j)) . '</span></div>'
            . core_stage_track($j) . '</div>';
    }
    return $html;
}

function core_pb_mini_list(array $list): string {
    if (!$list) return '<div class="empty-state"><i class="fa-solid fa-inbox"></i>No production batches</div>';
    $html = '';
    foreach ($list as $p) {
        $produced = 0;
        foreach ($p['entries'] ?? [] as $e) $produced += (float)($e['qtyProduced'] ?? 0);
        $target = (float)($p['targetQty'] ?? 0);
        $pct = $target > 0 ? min(100, (int)round($produced / $target * 100)) : 0;
        $html .= '<div class="mb-3 pb-3" style="border-bottom:1px solid var(--pp-stone-100)"><div class="d-flex justify-content-between mb-1">'
            . '<div><b style="font-size:12.8px">' . h($p['id']) . '</b> <span style="color:var(--pp-stone-500);font-size:12px">— ' . h($p['item'] ?? '') . '</span></div>'
            . '<span class="badge-pp badge-blue">' . h(indian_number($produced, 0)) . '/' . h($p['targetQty'] ?? 0) . ' pcs</span></div>'
            . '<div class="progress" style="height:7px;border-radius:6px;background:var(--pp-stone-100)"><div class="progress-bar" style="width:' . $pct . '%;background:var(--pp-orange)"></div></div></div>';
    }
    return $html;
}

/**
 * The Dashboard's Daily/Monthly/Yearly filter, resolved from GET params (dashPeriod=daily|monthly|yearly,
 * plus a From/To pair sized to the active mode: dashDateFrom/dashDateTo for Daily, dashMonthFrom/dashMonthTo
 * for Monthly, dashYearFrom/dashYearTo for Yearly). Defaults to the current month when nothing (or
 * something invalid) is selected, matching the dashboard's previous fixed behavior.
 * 'bucket' says how core_dashboard_metrics() should group entries for the trend chart: by day for a
 * short span, by month once the From/To span exceeds ~2 months (so a wide range doesn't flood the chart
 * with one point per day).
 */
function core_dashboard_period(): array {
    $type = get('dashPeriod', 'monthly');
    if (!in_array($type, ['daily', 'monthly', 'yearly'], true)) $type = 'monthly';
    $today = today();

    if ($type === 'daily') {
        $from = get('dashDateFrom', $today);
        $to = get('dashDateTo', $today);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !strtotime($from)) $from = $today;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || !strtotime($to)) $to = $today;
        if ($to < $from) $to = $from;
        $label = $from === $to ? fmt_date($from) : (fmt_date($from) . ' - ' . fmt_date($to));
        return ['type' => 'daily', 'from' => $from, 'to' => $to, 'bucket' => core_dashboard_bucket($from, $to), 'label' => $label,
            'dateFromVal' => $from, 'dateToVal' => $to, 'monthFromVal' => substr($today, 0, 7), 'monthToVal' => substr($today, 0, 7),
            'yearFromVal' => substr($today, 0, 4), 'yearToVal' => substr($today, 0, 4)];
    }
    if ($type === 'yearly') {
        // The year picker (pp-cal, data-cal-precision="year") submits a full "YYYY-01-01" date -
        // just the leading 4 digits are the year.
        $yFrom = substr((string)get('dashYearFrom', ''), 0, 4);
        $yTo = substr((string)get('dashYearTo', ''), 0, 4);
        if (!preg_match('/^\d{4}$/', $yFrom)) $yFrom = substr($today, 0, 4);
        if (!preg_match('/^\d{4}$/', $yTo)) $yTo = substr($today, 0, 4);
        if ($yTo < $yFrom) $yTo = $yFrom;
        $from = $yFrom . '-01-01'; $to = $yTo . '-12-31';
        $label = $yFrom === $yTo ? $yFrom : ($yFrom . ' - ' . $yTo);
        return ['type' => 'yearly', 'from' => $from, 'to' => $to, 'bucket' => 'month', 'label' => $label,
            'dateFromVal' => $today, 'dateToVal' => $today, 'monthFromVal' => substr($today, 0, 7), 'monthToVal' => substr($today, 0, 7),
            'yearFromVal' => $yFrom, 'yearToVal' => $yTo];
    }
    // The month picker (pp-cal, data-cal-precision="month") submits a full "YYYY-MM-01" date -
    // just the leading 7 chars are the year-month.
    $moFrom = substr((string)get('dashMonthFrom', ''), 0, 7);
    $moTo = substr((string)get('dashMonthTo', ''), 0, 7);
    if (!preg_match('/^\d{4}-\d{2}$/', $moFrom) || !strtotime($moFrom . '-01')) $moFrom = substr($today, 0, 7);
    if (!preg_match('/^\d{4}-\d{2}$/', $moTo) || !strtotime($moTo . '-01')) $moTo = substr($today, 0, 7);
    if ($moTo < $moFrom) $moTo = $moFrom;
    $from = $moFrom . '-01';
    $to = date('Y-m-t', strtotime($moTo . '-01'));
    $label = $moFrom === $moTo ? date('F Y', strtotime($from)) : (date('M Y', strtotime($from)) . ' - ' . date('M Y', strtotime($to)));
    return ['type' => 'monthly', 'from' => $from, 'to' => $to, 'bucket' => core_dashboard_bucket($from, $to), 'label' => $label,
        'dateFromVal' => $today, 'dateToVal' => $today, 'monthFromVal' => $moFrom, 'monthToVal' => $moTo,
        'yearFromVal' => substr($moFrom, 0, 4), 'yearToVal' => substr($moTo, 0, 4)];
}

/** Day bucket for a short From/To span, month bucket once it exceeds ~2 months (keeps the trend chart readable). */
function core_dashboard_bucket(string $from, string $to): string {
    $days = (strtotime($to) - strtotime($from)) / 86400;
    return $days > 60 ? 'month' : 'day';
}

/** Good-unit entries (Final Inspection for Forge, Finishing for Plastic), each ['date' => Y-m-d, 'qty' => float]. */
function core_dashboard_entries(bool $isForge, array $jc, array $pb): array {
    $entries = [];
    if ($isForge) {
        foreach ($jc as $j) foreach ($j['stages']['Final Inspection']['entries'] ?? [] as $e) {
            $entries[] = ['date' => $e['date'] ?? '', 'qty' => (float)($e['qtyPassed'] ?? 0)];
        }
    } else {
        foreach ($pb as $p) foreach ($p['finishingEntries'] ?? [] as $e) {
            $entries[] = ['date' => $e['date'] ?? '', 'qty' => (float)($e['qtyFinished'] ?? 0)];
        }
    }
    return $entries;
}

/** Legacy computeDashboardMetrics(): good-unit totals bucketed by day (or by month, for a Yearly
 *  filter), restricted to the given dashboard period ($period['from']..$period['to'] inclusive). */
function core_dashboard_metrics(array $period): array {
    $isForge = (current_company()['type'] ?? '') === 'forging';
    $jc = db_scoped('jobCards');
    $pb = db_scoped('plasticBatches');
    $daily = [];
    $total = 0;
    $from = $period['from']; $to = $period['to']; $byMonth = ($period['bucket'] ?? 'day') === 'month';
    $entries = core_dashboard_entries($isForge, $jc, $pb);
    foreach ($entries as $e) {
        $d = $e['date'];
        if ($d === '' || $d < $from || $d > $to) continue;
        $key = $byMonth ? substr($d, 0, 7) : $d;
        $daily[$key] = ($daily[$key] ?? 0) + $e['qty'];
        $total += $e['qty'];
    }
    ksort($daily);
    return ['isForge' => $isForge, 'jc' => $jc, 'pb' => $pb, 'daily' => $daily, 'dates' => array_map('strval', array_keys($daily)), 'total' => $total, 'byMonth' => $byMonth, 'entries' => $entries];
}

/**
 * Trend-chart data for the dashboard: always exactly 12 buckets, zero-filled, so the chart reads as
 * a consistent trailing window instead of just the handful of buckets that happen to have entries
 * (which could collapse to a single bar when the picked From/To span is wide). The bucket size follows
 * the active Daily/Monthly/Yearly tab — 12 days, 12 months or 12 years — trailing up to $period['to'],
 * independent of how wide the From/To filter itself is set.
 */
function core_dashboard_trend(array $period, array $entries): array {
    $n = 12;
    $buckets = [];
    $labels = [];
    if ($period['type'] === 'yearly') {
        $endY = (int)substr($period['to'], 0, 4);
        for ($i = $n - 1; $i >= 0; $i--) {
            $y = (string)($endY - $i);
            $buckets[$y] = 0;
            $labels[] = $y;
        }
        foreach ($entries as $e) {
            $y = substr($e['date'] ?? '', 0, 4);
            if ($y !== '' && isset($buckets[$y])) $buckets[$y] += $e['qty'];
        }
    } elseif ($period['type'] === 'monthly') {
        $endYm = substr($period['to'], 0, 7) . '-01';
        for ($i = $n - 1; $i >= 0; $i--) {
            $ym = date('Y-m', strtotime($endYm . ' -' . $i . ' months'));
            $buckets[$ym] = 0;
            $labels[] = date('M Y', strtotime($ym . '-01'));
        }
        foreach ($entries as $e) {
            $ym = substr($e['date'] ?? '', 0, 7);
            if ($ym !== '' && isset($buckets[$ym])) $buckets[$ym] += $e['qty'];
        }
    } else {
        $end = $period['to'];
        for ($i = $n - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime($end . ' -' . $i . ' days'));
            $buckets[$d] = 0;
            $labels[] = fmt_date($d);
        }
        foreach ($entries as $e) {
            $d = $e['date'] ?? '';
            if ($d !== '' && isset($buckets[$d])) $buckets[$d] += $e['qty'];
        }
    }
    return ['labels' => $labels, 'values' => array_values($buckets)];
}

/** Total scrap weight (Kg) logged within the given dashboard period. */
function core_scrap_total(array $period): float {
    $total = 0;
    foreach (db_scoped('scrapEntries') as $x) {
        $d = (string)($x['date'] ?? '');
        if ($d < $period['from'] || $d > $period['to']) continue;
        $total += (float)($x['weightKg'] ?? 0);
    }
    return $total;
}

/** Sale orders whose Order Date falls within the given dashboard period. */
function core_dashboard_sale_orders(array $period): array {
    return array_values(array_filter(db_scoped('saleOrders'), function ($s) use ($period) {
        $d = (string)($s['orderDate'] ?? '');
        return $d !== '' && $d >= $period['from'] && $d <= $period['to'];
    }));
}

/** Count of active (not completed) Sale Orders whose Delivery Due Date falls inside the Reminder
 *  Master threshold (pages/remindermaster.php - "days before Delivery Due Date", default 15) - same
 *  live, unfiltered-by-dashboard-period count the Reminder Master page and the notification bell both
 *  use, so the dashboard card always agrees with them. */
function core_so_reminder_count(): int {
    return count(core_so_reminders_list());
}

/** The actual Sale Orders behind core_so_reminder_count(), soonest-due first - same list
 *  pages/remindermaster.php renders as a table, shared here so the Dashboard's reminder card always
 *  agrees with the Reminder Master page and the notification bell. Pass $limit to cap the row count
 *  (e.g. for a compact dashboard card); null returns every matching row, as remindermaster.php does. */
function core_so_reminders_list(?int $limit = null): array {
    $reminderDays = (int)setting_get('soReminderDays', 15);
    $today = today();
    $rows = [];
    foreach (db_scoped('saleOrders') as $s) {
        if (($s['status'] ?? '') === 'completed') continue;
        $dueDate = (string)($s['dueDate'] ?? '');
        if ($dueDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) continue;
        $daysLeft = (int)round((strtotime($dueDate) - strtotime($today)) / 86400);
        if ($daysLeft > $reminderDays) continue;
        $rows[] = ['so' => $s, 'cust' => sales_customer($s['customerId'] ?? ''), 'dueDate' => $dueDate, 'daysLeft' => $daysLeft];
    }
    usort($rows, fn($a, $b) => $a['daysLeft'] <=> $b['daysLeft']);
    return $limit !== null ? array_slice($rows, 0, $limit) : $rows;
}

/** Attendance for the given dashboard period: for a single day (Daily filter), the usual
 *  present-count/active-employee snapshot; for Monthly/Yearly, a present-days-vs-marked-days rate
 *  since there's no calendar of expected working days to divide by — only actual logged records. */
function core_dashboard_attendance(array $period): array {
    $employees = db_scoped('employees');
    $activeEmp = count(array_filter($employees, fn($e) => ($e['status'] ?? '') === 'active'));

    if ($period['type'] === 'daily') {
        $byEmp = [];
        foreach (db_scoped('attendance') as $a) {
            if (($a['date'] ?? '') === $period['from']) $byEmp[$a['empId'] ?? ''] = $a;
        }
        $rows = array_values($byEmp);
        $present = count(array_filter($rows, fn($a) => ($a['status'] ?? '') === 'present'));
        $list = [];
        foreach ($rows as $a) {
            $e = db_find('employees', $a['empId'] ?? '');
            if (!$e) continue;
            $list[] = ['name' => $e['name'] ?? '', 'designation' => $e['designation'] ?? '', 'status' => $a['status'] ?? '', 'inTime' => $a['inTime'] ?? ''];
        }
        return ['mode' => 'daily', 'present' => $present, 'activeEmployees' => $activeEmp, 'ratePct' => null, 'list' => $list];
    }

    $byEmpDay = []; // empId => [date => status]
    foreach (db_scoped('attendance') as $a) {
        $d = (string)($a['date'] ?? '');
        if ($d < $period['from'] || $d > $period['to']) continue;
        $byEmpDay[$a['empId'] ?? ''][$d] = $a['status'] ?? '';
    }
    $totalMarked = 0; $totalPresent = 0; $list = [];
    foreach ($byEmpDay as $empId => $days) {
        $e = db_find('employees', $empId);
        if (!$e) continue;
        $marked = count($days);
        $present = count(array_filter($days, fn($s) => $s === 'present'));
        $totalMarked += $marked; $totalPresent += $present;
        $list[] = ['name' => $e['name'] ?? '', 'designation' => $e['designation'] ?? '', 'present' => $present, 'marked' => $marked];
    }
    usort($list, fn($a, $b) => $b['present'] <=> $a['present']);
    $ratePct = $totalMarked > 0 ? (int)round($totalPresent / $totalMarked * 100) : 0;
    return ['mode' => 'period', 'present' => $totalPresent, 'marked' => $totalMarked, 'activeEmployees' => $activeEmp, 'ratePct' => $ratePct, 'list' => $list];
}

/** Hours spanned by a free-typed hour-slot string, or 0 if blank/unparseable/non-positive.
 *  Tolerates the formats operators actually type: "08:00-09:00", "11:00 AM - 12:00 PM",
 *  "08:00Am to 06:00Pm", en/em dashes, "to" as a separator, and missing space before AM/PM. */
function core_hour_slot_hours(string $hour): float {
    $s = trim($hour);
    if ($s === '') return 0.0;
    $s = str_replace(["\xE2\x80\x93", "\xE2\x80\x94", "\xC2\xA0"], ['-', '-', ' '], $s); // en/em dash, nbsp
    $s = (string)preg_replace('/(\d)\s*(am|pm)\b/i', '$1 $2', $s); // "08:00Am" -> "08:00 Am"
    if (!preg_match('/^(.*?)\s*(?:-|\bto\b)\s*(.*)$/i', $s, $m)) return 0.0;
    $startStr = trim($m[1]); $endStr = trim($m[2]);
    if ($startStr === '' || $endStr === '') return 0.0;
    $start = strtotime('2000-01-01 ' . $startStr);
    $end = strtotime('2000-01-01 ' . $endStr);
    if ($start === false || $end === false) return 0.0;
    $diff = $end - $start;
    if ($diff <= 0) $diff += 86400; // crosses midnight
    $hours = $diff / 3600;
    return $hours > 0 && $hours <= 24 ? round($hours, 4) : 0.0;
}

/** All Machining entries of the active company's job cards (with jcId). */
function core_machining_entries(): array {
    $out = [];
    foreach (db_scoped('jobCards') as $j) foreach ($j['stages']['Machining']['entries'] ?? [] as $e) {
        $e['jcId'] = $j['id'];
        $out[] = $e;
    }
    return $out;
}

function core_inspection_params(string $name): array {
    if (preg_match('/steel|round bar|forg/i', $name)) return ['Outer Diameter (mm)', 'Overall Length (mm)', 'Weight (Kg)', 'Hardness (HRC)', 'Surface Finish', 'Visual Crack Check'];
    if (preg_match('/hdpe|pp granules|plastic|regrind/i', $name)) return ['Wall Thickness (mm)', 'Weight (g)', 'Color Match', 'Warpage Check', 'Flash / Burr Check'];
    return ['Dimension Check', 'Weight Check', 'Visual / Surface Check'];
}

if (!function_exists('core_num')) {
    /** Numeric value the way JS prints it (no trailing .0). */
    function core_num($v): string {
        $f = (float)$v;
        return $f == (int)$f ? (string)(int)$f : (string)$f;
    }
}

/** Role check that must run BEFORE a page's POST handler (layout_start checks too late). */
function core_guard(string $view): void {
    require_login();
    if (!can_access_view($view)) {
        flash_error('You do not have access to that page.');
        redirect(url('dashboard'));
    }
}

/** Validate company profile input; returns [cleanValues, errors]. */
function core_company_validate(array $in): array {
    $err = [];
    $lim = ['name' => 150, 'contact' => 100, 'gstin' => 20, 'phone' => 30, 'email' => 100, 'tagline' => 200, 'address' => 2000];
    foreach ($lim as $k => $n) {
        if (mb_strlen($in[$k] ?? '') > $n) $err[] = ucfirst($k) . " must be at most $n characters";
    }
    if (($in['name'] ?? '') === '') $err[] = 'Company name is required';
    if (!empty($in['gstin']) && ($e = validate_gstin($in['gstin'], false, 'GSTIN'))) $err[] = $e;
    if (!empty($in['email']) && ($e = validate_email($in['email'], false, 'Email'))) $err[] = $e;
    if (!empty($in['phone']) && ($e = validate_phone($in['phone'], false, 'Phone number'))) $err[] = $e;
    return $err;
}

/** Forging-only reports: role check, then bounce plastic companies back to Report Master. */
function core_forge_only(string $view): void {
    core_guard($view);
    if ((current_company()['type'] ?? '') !== 'forging') {
        flash_error('This report is only available for forging companies.');
        redirect(url('reportmaster'));
    }
}
