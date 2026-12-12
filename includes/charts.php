<?php
/**
 * Server-drawn SVG charts (replace Chart.js). Each returns an inline <svg> string, responsive via viewBox.
 * Colors are CSS variables from the design system, so the look matches the rest of the UI.
 */

const CHART_COLORS = ['var(--pp-orange)', 'var(--pp-blue, #2563eb)', 'var(--pp-green, #16a34a)', 'var(--pp-amber, #d97706)', 'var(--pp-purple, #7c3aed)', 'var(--pp-red, #dc2626)'];

/**
 * Line/area chart. $labels = x labels, $series = ['Name' => [values...], ...].
 * $opts: height (px, default 220), fill (bool area under first series)
 */
function chart_line(array $labels, array $series, array $opts = []): string {
    $W = 640; $H = (int)($opts['height'] ?? 220);
    $padL = 44; $padR = 12; $padT = 12; $padB = 28;
    $n = count($labels);
    if ($n === 0) return '<div class="empty-state"><i class="fa-solid fa-chart-line"></i>No data yet</div>';
    $max = 0;
    foreach ($series as $vals) foreach ($vals as $v) $max = max($max, (float)$v);
    $max = $max > 0 ? $max : 1;
    $iw = $W - $padL - $padR; $ih = $H - $padT - $padB;
    $x = fn($i) => $padL + ($n > 1 ? $i * $iw / ($n - 1) : $iw / 2);
    $y = fn($v) => $padT + $ih - ((float)$v / $max) * $ih;
    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" style="width:100%;height:auto" role="img">';
    for ($g = 0; $g <= 4; $g++) {
        $gv = $max * $g / 4; $gy = $y($gv);
        $svg .= '<line x1="' . $padL . '" x2="' . ($W - $padR) . '" y1="' . $gy . '" y2="' . $gy . '" stroke="#E7E5E4" stroke-width="1"/>'
              . '<text x="' . ($padL - 6) . '" y="' . ($gy + 3) . '" text-anchor="end" font-size="10" fill="var(--pp-stone-500)">' . h(indian_number($gv, 0)) . '</text>';
    }
    $step = max(1, (int)ceil($n / 8));
    foreach ($labels as $i => $lb) {
        if ($i % $step) continue;
        // keep the first / last label inside the plot instead of clipping it at the edge
        $anchor = $n > 1 && $i === $n - 1 ? 'end' : ($n > 1 && $i === 0 ? 'start' : 'middle');
        $lx = $anchor === 'end' ? $W - 2 : $x($i);
        $svg .= '<text x="' . $lx . '" y="' . ($H - 8) . '" text-anchor="' . $anchor . '" font-size="10" fill="var(--pp-stone-500)">' . h($lb) . '</text>';
    }
    $si = 0;
    $defs = '';
    foreach ($series as $name => $vals) {
        $color = CHART_COLORS[$si % count(CHART_COLORS)];
        $pts = [];
        foreach (array_values($vals) as $i => $v) $pts[] = [$x($i), $y($v)];
        $path = chart_smooth_path($pts);
        if ($si === 0 && !empty($opts['fill']) && $pts) {
            $gid = 'lg' . substr(md5($name . $si . $W . $H), 0, 8);
            $defs .= '<linearGradient id="' . $gid . '" x1="0" y1="' . $padT . '" x2="0" y2="' . ($padT + $ih) . '" gradientUnits="userSpaceOnUse">'
                   . '<stop offset="0%" stop-color="' . $color . '" stop-opacity="0.35"/>'
                   . '<stop offset="100%" stop-color="' . $color . '" stop-opacity="0.02"/>'
                   . '</linearGradient>';
            $base = $padT + $ih;
            $svg .= $defs . '<path d="' . $path . ' L ' . round(end($pts)[0], 1) . ',' . $base . ' L ' . round($pts[0][0], 1) . ',' . $base . ' Z" fill="url(#' . $gid . ')" stroke="none"/>';
        }
        $svg .= '<path d="' . $path . '" fill="none" stroke="' . $color . '" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>';
        foreach (array_values($vals) as $i => $v) {
            $svg .= '<circle cx="' . $x($i) . '" cy="' . $y($v) . '" r="2.5" fill="' . $color . '"><title>' . h($labels[$i] ?? '') . ': ' . h(indian_number($v)) . '</title></circle>';
        }
        $si++;
    }
    return $svg . '</svg>';
}

/** Catmull-Rom-to-Bezier smoothed SVG path through $pts = [[x,y], ...]. */
function chart_smooth_path(array $pts): string {
    $n = count($pts);
    if ($n === 0) return '';
    if ($n === 1) return 'M ' . round($pts[0][0], 1) . ',' . round($pts[0][1], 1);
    $d = 'M ' . round($pts[0][0], 1) . ',' . round($pts[0][1], 1);
    for ($i = 0; $i < $n - 1; $i++) {
        $p0 = $pts[$i - 1] ?? $pts[$i];
        $p1 = $pts[$i];
        $p2 = $pts[$i + 1];
        $p3 = $pts[$i + 2] ?? $p2;
        $c1x = $p1[0] + ($p2[0] - $p0[0]) / 6;
        $c1y = $p1[1] + ($p2[1] - $p0[1]) / 6;
        $c2x = $p2[0] - ($p3[0] - $p1[0]) / 6;
        $c2y = $p2[1] - ($p3[1] - $p1[1]) / 6;
        $d .= ' C ' . round($c1x, 1) . ',' . round($c1y, 1) . ' ' . round($c2x, 1) . ',' . round($c2y, 1) . ' ' . round($p2[0], 1) . ',' . round($p2[1], 1);
    }
    return $d;
}

/**
 * Vertical bar chart. $labels = x labels, $series = ['Name' => [values...], ...] (grouped bars).
 * $opts: height (px, default 220)
 */
function chart_bar(array $labels, array $series, array $opts = []): string {
    $W = 640; $H = (int)($opts['height'] ?? 220);
    $padL = 44; $padR = 12; $padT = 12; $padB = 28;
    $n = count($labels);
    if ($n === 0) return '<div class="empty-state"><i class="fa-solid fa-chart-column"></i>No data yet</div>';
    $max = 0;
    foreach ($series as $vals) foreach ($vals as $v) $max = max($max, (float)$v);
    $max = $max > 0 ? $max : 1;
    $iw = $W - $padL - $padR; $ih = $H - $padT - $padB;
    $slot = $iw / $n; $k = max(1, count($series)); $bw = min(34, ($slot * 0.7) / $k);
    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" style="width:100%;height:auto" role="img">';
    for ($g = 0; $g <= 4; $g++) {
        $gv = $max * $g / 4; $gy = $padT + $ih - ($gv / $max) * $ih;
        $svg .= '<line x1="' . $padL . '" x2="' . ($W - $padR) . '" y1="' . $gy . '" y2="' . $gy . '" stroke="#E7E5E4" stroke-width="1"/>'
              . '<text x="' . ($padL - 6) . '" y="' . ($gy + 3) . '" text-anchor="end" font-size="10" fill="var(--pp-stone-500)">' . h(indian_number($gv, 0)) . '</text>';
    }
    foreach ($labels as $i => $lb) {
        $cx = $padL + $slot * $i + $slot / 2;
        $svg .= '<text x="' . $cx . '" y="' . ($H - 8) . '" text-anchor="middle" font-size="10" fill="var(--pp-stone-500)">' . h($lb) . '</text>';
        $si = 0;
        foreach ($series as $name => $vals) {
            $v = (float)(array_values($vals)[$i] ?? 0);
            $bh = ($v / $max) * $ih;
            $bx = $cx - ($k * $bw) / 2 + $si * $bw;
            $svg .= '<rect x="' . round($bx, 1) . '" y="' . round($padT + $ih - $bh, 1) . '" width="' . round($bw - 2, 1) . '" height="' . round($bh, 1) . '" rx="3" fill="' . CHART_COLORS[$si % count(CHART_COLORS)] . '"><title>' . h($name . ' — ' . $lb . ': ' . indian_number($v)) . '</title></rect>';
            $si++;
        }
    }
    return $svg . '</svg>';
}

/**
 * Dark "trading terminal" style trend chart: glowing green/red bars (green = up on the
 * previous point, red = down) with a smoothed glow line on top and small up-arrows marking
 * local peaks. Meant to sit inside a dark-themed card (see .chart-card.dark-trend in CSS).
 * $labels = x labels, $values = [values...] (one series only).
 */
function chart_trend_glow(array $labels, array $values, array $opts = []): string {
    $W = 640; $H = (int)($opts['height'] ?? 220);
    $padL = 40; $padR = 10; $padT = 20; $padB = 26;
    $values = array_values($values);
    $labels = array_values($labels);
    $n = count($values);
    if ($n === 0) return '<div class="empty-state"><i class="fa-solid fa-chart-line"></i>No data yet</div>';
    $rawMax = 0;
    foreach ($values as $v) $rawMax = max($rawMax, (float)$v);
    $max = $rawMax > 0 ? $rawMax * 1.15 : 1;
    $iw = $W - $padL - $padR; $ih = $H - $padT - $padB;
    $slot = $iw / $n; $bw = min(28, $slot * 0.55);
    $x = fn($i) => $padL + $slot * $i + $slot / 2;
    $y = fn($v) => $padT + $ih - ((float)$v / $max) * $ih;
    $base = $padT + $ih;

    $fid = 'glow' . substr(md5(implode(',', $values) . $W . $H), 0, 8);
    $svg = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" style="width:100%;height:auto" role="img">'
         . '<defs><filter id="' . $fid . '" x="-60%" y="-60%" width="220%" height="220%">'
         . '<feGaussianBlur stdDeviation="3" result="blur"/>'
         . '<feMerge><feMergeNode in="blur"/><feMergeNode in="SourceGraphic"/></feMerge>'
         . '</filter></defs>';

    for ($g = 0; $g <= 4; $g++) {
        $gv = ($rawMax > 0 ? $rawMax : 1) * $g / 4; $gy = $y($gv);
        $svg .= '<line x1="' . $padL . '" x2="' . ($W - $padR) . '" y1="' . $gy . '" y2="' . $gy . '" stroke="rgba(255,255,255,.08)" stroke-width="1"/>'
              . '<text x="' . ($padL - 6) . '" y="' . ($gy + 3) . '" text-anchor="end" font-size="10" fill="#94A3B8">' . h(indian_number($gv, 0)) . '</text>';
    }

    $step = max(1, (int)ceil($n / 8));
    foreach ($labels as $i => $lb) {
        if ($i % $step) continue;
        $svg .= '<text x="' . $x($i) . '" y="' . ($H - 8) . '" text-anchor="middle" font-size="10" fill="#94A3B8">' . h($lb) . '</text>';
    }

    $prev = null;
    foreach ($values as $i => $v) {
        $up = $prev === null || $v >= $prev;
        $color = $up ? '#22C55E' : '#EF4444';
        $bx = $x($i) - $bw / 2; $by = $y($v); $bh = max($base - $by, 1);
        $svg .= '<rect x="' . round($bx, 1) . '" y="' . round($by, 1) . '" width="' . round($bw, 1) . '" height="' . round($bh, 1)
              . '" rx="3" fill="' . $color . '" opacity="0.85" filter="url(#' . $fid . ')"><title>' . h(($labels[$i] ?? '') . ': ' . indian_number($v)) . '</title></rect>';
        $prev = $v;
    }

    $pts = [];
    foreach ($values as $i => $v) $pts[] = [$x($i), $y($v)];
    $svg .= '<path d="' . chart_smooth_path($pts) . '" fill="none" stroke="#FB923C" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" filter="url(#' . $fid . ')" opacity="0.9"/>';

    foreach ($values as $i => $v) {
        $pv = $values[$i - 1] ?? null; $nv = $values[$i + 1] ?? null;
        if ($pv !== null && $nv !== null && $v > $pv && $v >= $nv) {
            $ax = $x($i); $ay = $y($v) - 9;
            $svg .= '<path d="M ' . round($ax, 1) . ' ' . round($ay - 6, 1) . ' L ' . round($ax - 5, 1) . ' ' . round($ay + 4, 1)
                  . ' L ' . round($ax + 5, 1) . ' ' . round($ay + 4, 1) . ' Z" fill="#4ADE80" filter="url(#' . $fid . ')"/>';
        }
    }

    return $svg . '</svg>';
}

/** Doughnut chart. $data = ['Label' => value, ...]. Returns svg + legend. */
function chart_donut(array $data, array $opts = []): string {
    $total = array_sum($data);
    $size = (int)($opts['size'] ?? 160); $r = $size / 2 - 14; $c = 2 * M_PI * $r; $cx = $size / 2;
    if ($total <= 0) return '<div class="empty-state"><i class="fa-solid fa-chart-pie"></i>No data yet</div>';
    $svg = '<svg viewBox="0 0 ' . $size . ' ' . $size . '" style="width:' . $size . 'px;max-width:100%" role="img"><g transform="rotate(-90 ' . $cx . ' ' . $cx . ')">';
    $offset = 0; $i = 0; $legend = '';
    foreach ($data as $label => $v) {
        $len = $v / $total * $c;
        $color = CHART_COLORS[$i % count(CHART_COLORS)];
        $svg .= '<circle cx="' . $cx . '" cy="' . $cx . '" r="' . $r . '" fill="none" stroke="' . $color . '" stroke-width="22" stroke-dasharray="' . round($len, 2) . ' ' . round($c - $len, 2) . '" stroke-dashoffset="' . round(-$offset, 2) . '"><title>' . h($label . ': ' . indian_number($v)) . '</title></circle>';
        $legend .= '<div style="font-size:12px"><span style="display:inline-block;width:10px;height:10px;border-radius:3px;background:' . $color . ';margin-right:6px"></span>' . h($label) . ' — <b>' . h(indian_number($v)) . '</b></div>';
        $offset += $len; $i++;
    }
    return $svg . '</g></svg><div class="mt-2">' . $legend . '</div>';
}
