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
        $svg .= '<line x1="' . $padL . '" x2="' . ($W - $padR) . '" y1="' . $gy . '" y2="' . $gy . '" stroke="var(--pp-stone-200)" stroke-width="1"/>'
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
    foreach ($series as $name => $vals) {
        $color = CHART_COLORS[$si % count(CHART_COLORS)];
        $pts = [];
        foreach (array_values($vals) as $i => $v) $pts[] = round($x($i), 1) . ',' . round($y($v), 1);
        if ($si === 0 && !empty($opts['fill']) && $pts) {
            $svg .= '<polygon points="' . $x(0) . ',' . ($padT + $ih) . ' ' . implode(' ', $pts) . ' ' . $x(count($pts) - 1) . ',' . ($padT + $ih) . '" fill="' . $color . '" opacity="0.12"/>';
        }
        $svg .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $color . '" stroke-width="2.5" stroke-linejoin="round"/>';
        foreach (array_values($vals) as $i => $v) {
            $svg .= '<circle cx="' . $x($i) . '" cy="' . $y($v) . '" r="3" fill="' . $color . '"><title>' . h($labels[$i] ?? '') . ': ' . h(indian_number($v)) . '</title></circle>';
        }
        $si++;
    }
    return $svg . '</svg>';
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
        $svg .= '<line x1="' . $padL . '" x2="' . ($W - $padR) . '" y1="' . $gy . '" y2="' . $gy . '" stroke="var(--pp-stone-200)" stroke-width="1"/>'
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
