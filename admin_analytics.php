<?php
/**
 * Bella Vista Oasis Spa - Admin Analytics tab.
 * Included by admin_dashboard.php when ?tab=analytics (the admin login check already happened there).
 * Uses: $pdo, bv_h(), bv_money(), bv_badge(), bv_pay_badge(), $methodLabels, $statuses, BV_SLOTS from admin_dashboard.php.
 * No external libraries: charts are plain SVG / CSS.
 *
 * Chart choice per metric:
 *  - Revenue over time ........ line + area (with dashed line of the previous period)
 *  - Bookings over time ....... column chart
 *  - Status / payment method / payment status (parts of a whole) ... donut
 *  - Online vs walk-in ........ 100% stacked bar (bookings and revenue)
 *  - Top services, rooms (ranking) ..... horizontal bars
 *  - Busiest day x time ....... heatmap
 *
 * Status rule: an appointment dated in the FUTURE can only be Pending, Confirmed or Cancelled.
 * If old/bad data marks a future appointment as "Completed", analytics treats it as "Confirmed".
 */
if (!isset($pdo)) { http_response_code(403); exit; }

/* ---------- Small helpers ---------- */
if (!function_exists('bv_an_delta')) {
    function bv_an_delta(float $cur, float $prev): string
    {
        if ($prev <= 0) return $cur > 0 ? '<span class="an-delta up">new</span>' : '<span class="an-delta flat">–</span>';
        $p = ($cur - $prev) / $prev * 100;
        if (abs($p) < 0.5) return '<span class="an-delta flat">0%</span>';
        return '<span class="an-delta ' . ($p > 0 ? 'up' : 'down') . '">' . ($p > 0 ? '▲ ' : '▼ ') . number_format(abs($p), 0) . '%</span>';
    }

    /**
     * Statuses an appointment may have, depending on its date.
     * Future dates: Pending / Confirmed / Cancelled only. Today or past: everything incl. Completed.
     * (Use this in the status-update handler of admin_dashboard.php too, so bad data is never saved.)
     */
    function bv_an_allowed_statuses(string $date, array $all): array
    {
        if ($date > date('Y-m-d')) {
            return array_values(array_filter($all, fn($s) => $s !== 'Completed'));
        }
        return $all;
    }

    /**
     * Line (area) or column chart as inline SVG.
     * $cmp / $cmpLabels = optional previous-period values (line chart only, drawn as a dashed line).
     */
    function bv_an_chart(array $labels, array $vals, string $type, bool $money, ?array $cmp = null, ?array $cmpLabels = null): string
    {
        $n = count($vals);
        if ($n === 0) return '<div class="an-empty">No data in this period.</div>';
        $hasCmp = $type === 'line' && $cmp !== null && count($cmp) === $n;
        $W = 640; $H = 240; $pl = 52; $pr = 14; $pt = 14; $pb = 32;
        $max = max($vals);
        if ($hasCmp) $max = max($max, max($cmp));
        if ($max <= 0) $max = 1;
        $mag = pow(10, floor(log10($max)));
        $half = $mag / 2;
        $step = ceil(($max / 4) / $half) * $half;
        if (!$money) $step = max(1, ceil($step));
        $top = $step * 4;
        $iw = $W - $pl - $pr; $ih = $H - $pt - $pb;
        $slot = $iw / $n;
        $x = fn($i) => $pl + $slot * ($i + 0.5);
        $y = fn($v) => $pt + $ih * (1 - $v / $top);
        $fmt = function ($v) use ($money) {
            if (!$money) return number_format($v);
            return '₱' . ($v >= 1000 ? rtrim(rtrim(number_format($v / 1000, 1), '0'), '.') . 'k' : number_format($v));
        };
        $val = fn($v) => $money ? bv_money($v) : number_format($v);

        $s = '<svg class="an-svg" viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="xMidYMid meet" role="img">';
        for ($t = 0; $t <= 4; $t++) {
            $v = $step * $t; $yy = round($y($v), 1);
            $s .= '<line class="an-grid" x1="' . $pl . '" x2="' . ($W - $pr) . '" y1="' . $yy . '" y2="' . $yy . '"/>'
                . '<text class="an-ax" x="' . ($pl - 8) . '" y="' . ($yy + 4) . '" text-anchor="end">' . bv_h($fmt($v)) . '</text>';
        }
        $every = max(1, (int)ceil($n / 8));
        foreach ($labels as $i => $lb) {
            if ($i % $every !== 0) continue;
            $s .= '<text class="an-ax" x="' . round($x($i), 1) . '" y="' . ($H - 10) . '" text-anchor="middle">' . bv_h($lb) . '</text>';
        }

        $base = $H - $pb;
        if ($type === 'bar') {
            $bw = max(2, min(30, $slot * 0.7));
            foreach ($vals as $i => $v) {
                $tip = bv_h($labels[$i]) . ': ' . $val($v);
                $yy = $y($v);
                $s .= '<rect class="an-bar" x="' . round($x($i) - $bw / 2, 1) . '" y="' . round($yy, 1) . '" width="' . round($bw, 1) . '" height="' . round(max(0, $base - $yy), 1) . '" rx="3"><title>' . $tip . '</title></rect>';
                if ($v <= 0) $s .= '<rect class="an-hit" x="' . round($x($i) - $bw / 2, 1) . '" y="' . ($base - 6) . '" width="' . round($bw, 1) . '" height="6"><title>' . $tip . '</title></rect>';
            }
        } else {
            if ($hasCmp) {
                $cp = [];
                foreach ($cmp as $i => $v) $cp[] = round($x($i), 1) . ' ' . round($y($v), 1);
                $s .= '<path class="an-cmp" d="M' . implode(' L', $cp) . '"/>';
            }
            $pts = [];
            foreach ($vals as $i => $v) $pts[] = round($x($i), 1) . ' ' . round($y($v), 1);
            $s .= '<path class="an-area" d="M' . round($x(0), 1) . ' ' . $base . ' L' . implode(' L', $pts) . ' L' . round($x($n - 1), 1) . ' ' . $base . ' Z"/>';
            $s .= '<path class="an-line" d="M' . implode(' L', $pts) . '"/>';
            if ($n <= 45) {
                foreach ($vals as $i => $v) {
                    $tip = bv_h($labels[$i]) . ': ' . $val($v);
                    if ($hasCmp) $tip .= ' (before, ' . bv_h($cmpLabels[$i] ?? '') . ': ' . $val($cmp[$i]) . ')';
                    $s .= '<circle class="an-dot" cx="' . round($x($i), 1) . '" cy="' . round($y($v), 1) . '" r="3.5"><title>' . $tip . '</title></circle>';
                }
            }
        }
        return $s . '</svg>';
    }

    /** Donut chart with legend (parts of a whole). $items = [['label'=>, 'n'=>, 'color'=>, 'sub'=>?], ...] */
    function bv_an_donut(array $items, string $centerLabel): string
    {
        $total = 0; foreach ($items as $it) $total += $it['n'];
        if ($total <= 0) return '<div class="an-empty">No data in this period.</div>';
        $acc = 0; $stops = [];
        foreach ($items as $it) {
            if ($it['n'] <= 0) continue;
            $a = $acc / $total * 100; $acc += $it['n']; $b = $acc / $total * 100;
            $stops[] = $it['color'] . ' ' . round($a, 2) . '% ' . round($b, 2) . '%';
        }
        $h = '<div class="an-donut-wrap"><div class="an-donut" style="background:conic-gradient(' . implode(',', $stops) . ')"><div class="an-donut-in"><strong>' . number_format($total) . '</strong><small>' . bv_h($centerLabel) . '</small></div></div><ul class="an-legend">';
        foreach ($items as $it) {
            $h .= '<li><i style="background:' . $it['color'] . '"></i><span>' . bv_h($it['label']) . (!empty($it['sub']) ? '<small>' . bv_h($it['sub']) . '</small>' : '') . '</span><b>' . number_format($it['n']) . ' <em>' . round($it['n'] / $total * 100) . '%</em></b></li>';
        }
        return $h . '</ul></div>';
    }

    /** Horizontal bars (ranking). $rows = [['label'=>, 'value'=>, 'sub'=>?], ...] */
    function bv_an_hbars(array $rows, bool $money = false): string
    {
        if (!$rows) return '<div class="an-empty">No data in this period.</div>';
        $max = 0; foreach ($rows as $r) $max = max($max, $r['value']);
        if ($max <= 0) $max = 1;
        $h = '<ul class="an-bars">';
        foreach ($rows as $r) {
            $w = round($r['value'] / $max * 100, 1);
            $val = $money ? bv_money($r['value']) : number_format($r['value']);
            $h .= '<li><div class="an-bar-top"><span>' . bv_h($r['label']) . '</span><b>' . $val . (!empty($r['sub']) ? ' <i>' . bv_h($r['sub']) . '</i>' : '') . '</b></div><div class="an-track"><span style="width:' . $w . '%"></span></div></li>';
        }
        return $h . '</ul>';
    }

    /** 100% stacked bar (share of a total). $items = [['label'=>, 'value'=>, 'color'=>], ...] */
    function bv_an_stack(string $title, array $items, bool $money): string
    {
        $total = 0; foreach ($items as $it) $total += $it['value'];
        $h = '<div class="an-stack-row"><div class="an-stack-title"><span>' . bv_h($title) . '</span><b>' . ($money ? bv_money($total) : number_format($total)) . '</b></div>';
        if ($total <= 0) return $h . '<div class="an-stack"><em>No data</em></div></div>';
        $h .= '<div class="an-stack">';
        foreach ($items as $it) {
            if ($it['value'] <= 0) continue;
            $p = $it['value'] / $total * 100;
            $v = $money ? bv_money($it['value']) : number_format($it['value']);
            $h .= '<span style="width:' . round($p, 2) . '%;background:' . $it['color'] . '" title="' . bv_h($it['label']) . ': ' . bv_h($v) . ' (' . round($p) . '%)">' . ($p >= 12 ? round($p) . '%' : '') . '</span>';
        }
        $h .= '</div><ul class="an-stack-legend">';
        foreach ($items as $it) {
            $v = $money ? bv_money($it['value']) : number_format($it['value']);
            $h .= '<li><i style="background:' . $it['color'] . '"></i>' . bv_h($it['label']) . ' <b>' . bv_h($v) . '</b></li>';
        }
        return $h . '</ul></div>';
    }

    /** Heatmap. $rowLabels = day names, $colLabels = time slots, $matrix[row][col] = count */
    function bv_an_heat(array $rowLabels, array $colLabels, array $matrix): string
    {
        $max = 0;
        foreach ($matrix as $r) foreach ($r as $v) $max = max($max, $v);
        if ($max <= 0) return '<div class="an-empty">No data in this period.</div>';
        $cols = count($colLabels);
        $h = '<div class="an-heat-wrap"><div class="an-heat" style="grid-template-columns:96px repeat(' . $cols . ',minmax(46px,1fr)) 54px">';
        $h .= '<div></div>';
        foreach ($colLabels as $c) $h .= '<div class="an-hh">' . bv_h($c) . '</div>';
        $h .= '<div class="an-hh">Total</div>';
        foreach ($rowLabels as $ri => $rl) {
            $h .= '<div class="an-hr">' . bv_h($rl) . '</div>';
            foreach ($matrix[$ri] as $ci => $v) {
                $ratio = $v / $max;
                $tip = bv_h($rl . ', ' . $colLabels[$ci]) . ': ' . number_format($v) . ' booking' . ($v === 1 ? '' : 's');
                if ($v > 0) {
                    $a = round(0.12 + 0.88 * $ratio, 2);
                    $h .= '<div class="an-hc" style="background:rgba(100,133,104,' . $a . ');color:' . ($ratio > 0.5 ? '#fff' : '#36593b') . '" title="' . $tip . '">' . number_format($v) . '</div>';
                } else {
                    $h .= '<div class="an-hc zero" title="' . $tip . '">·</div>';
                }
            }
            $h .= '<div class="an-ht">' . number_format(array_sum($matrix[$ri])) . '</div>';
        }
        return $h . '</div></div><div class="an-heat-key"><span>Fewer</span><i></i><span>More bookings</span></div>';
    }
}

/* ---------- Date range ---------- */
/*
 * Default view = Last 30 days (real, historical performance).
 * The chosen range is remembered in the session, EXCEPT the "Next 30 days (upcoming)" view:
 * that one is opt-in only, so the page never opens on a future-only period by accident.
 */
$anRanges = ['30' => 'Last 30 days', 'month' => 'This month', '7' => 'Last 7 days', '90' => 'Last 90 days', '365' => 'Last 12 months', 'next30' => 'Next 30 days (upcoming)', 'custom' => 'Custom range'];
if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) { @session_start(); }
$anSaved = (isset($_SESSION['bv_an_range']) && is_array($_SESSION['bv_an_range'])) ? $_SESSION['bv_an_range'] : [];
$anIn = isset($_GET['range'])
    ? ['range' => (string)$_GET['range'], 'from' => (string)($_GET['from'] ?? ''), 'to' => (string)($_GET['to'] ?? '')]
    : ['range' => (string)($anSaved['range'] ?? '30'), 'from' => (string)($anSaved['from'] ?? ''), 'to' => (string)($anSaved['to'] ?? '')];
$anRange = $anIn['range'];
if (!isset($anRanges[$anRange])) $anRange = '30';
$anValid = function ($d): bool {
    $o = DateTime::createFromFormat('Y-m-d', (string)$d);
    return $o && $o->format('Y-m-d') === (string)$d;
};
$anToday  = new DateTimeImmutable('today');
$anTodayS = $anToday->format('Y-m-d');
if ($anRange === 'custom' && $anValid($anIn['from']) && $anValid($anIn['to'])) {
    $anFrom = new DateTimeImmutable($anIn['from']);
    $anTo   = new DateTimeImmutable($anIn['to']);
    if ($anFrom > $anTo) { $tmp = $anFrom; $anFrom = $anTo; $anTo = $tmp; }
    if ($anFrom->diff($anTo)->days > 730) $anFrom = $anTo->modify('-730 days');
} else {
    if ($anRange === 'custom') $anRange = '30';
    if ($anRange === 'month') {
        $anFrom = $anToday->modify('first day of this month');
        $anTo   = $anToday->modify('last day of this month');
    } elseif ($anRange === 'next30') {
        $anFrom = $anToday;
        $anTo   = $anToday->modify('+29 days');
    } else {
        $anTo   = $anToday;
        $anFrom = $anToday->modify('-' . ((int)$anRange - 1) . ' days');
    }
}
$anSpan  = $anFrom->diff($anTo)->days + 1;
$anPTo   = $anFrom->modify('-1 day');
$anPFrom = $anPTo->modify('-' . ($anSpan - 1) . ' days');
$F = $anFrom->format('Y-m-d'); $T = $anTo->format('Y-m-d');
$anUpcoming = $anFrom > $anToday;   // the whole period is in the future
$_SESSION['bv_an_range'] = ['range' => $anRange, 'from' => $F, 'to' => $T];

$anAct  = "status NOT IN ('Cancelled','Rejected','Declined')";
$anActA = "a.status NOT IN ('Cancelled','Rejected','Declined')";
$anPaid = "status IN ('Confirmed','Completed')";
/* Effective status: a future appointment can never be "Completed" -> shown as "Confirmed" */
$anStatX = "CASE WHEN appointment_date > '" . $anTodayS . "' AND status = 'Completed' THEN 'Confirmed' ELSE status END";
$anErr  = '';

/* Transaction list filters (only affect the Transactions table) */
$tPm   = in_array($_GET['pm'] ?? '', array_keys($methodLabels), true) ? (string)$_GET['pm'] : '';
$tSrc  = in_array($_GET['src'] ?? '', ['online', 'walkin'], true) ? (string)$_GET['src'] : '';
$tQ    = mb_substr(trim((string)($_GET['tq'] ?? '')), 0, 60);
$tPage = max(1, (int)($_GET['tp'] ?? 1));
$tPer  = 15;

/* Defaults so the page never breaks if a query fails */
$hasCust = false;
$srcItems = []; $srcRevRows = [];
$payItems = []; $payStItems = [];
$txRows = []; $txTotal = 0; $txSum = 0.0; $txPages = 1;
$cmpRev = null; $cmpLabels = null;
$heatRowLabels = []; $heatMatrix = []; $peakCell = null;
$topSvc = []; $roomRows = []; $topCust = [];
$monthly = false; $uniq = 0; $returning = 0;

try {
    $run = function (string $sql, array $p) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($p); return $st; };

    try { $hasCust = (bool)$pdo->query("SHOW COLUMNS FROM appointments LIKE 'customer_id'")->fetch(); } catch (Throwable $e) { $hasCust = false; }

    $summary = function (string $f, string $t) use ($run, $anAct, $anPaid): array {
        return $run("SELECT COUNT(*) total,
                COALESCE(SUM($anAct),0) active,
                COALESCE(SUM(status='Cancelled'),0) cancelled,
                COALESCE(SUM(status='Pending'),0) pending,
                COALESCE(SUM($anPaid),0) paidn,
                COALESCE(SUM(CASE WHEN $anPaid THEN total_price END),0) revenue,
                COALESCE(SUM(CASE WHEN $anAct THEN guests END),0) guests
            FROM appointments WHERE appointment_date BETWEEN ? AND ?", [$f, $t])->fetch();
    };
    $cur  = $summary($F, $T);
    $prev = $summary($anPFrom->format('Y-m-d'), $anPTo->format('Y-m-d'));

    /* Trend: daily, or monthly when the range is longer than ~3 months */
    $monthly = $anSpan > 92;
    $kExpr = $monthly ? "DATE_FORMAT(appointment_date,'%Y-%m')" : "appointment_date";
    $series = [];
    if ($monthly) {
        $c = $anFrom->modify('first day of this month');
        while ($c <= $anTo) { $series[$c->format('Y-m')] = ['label' => $c->format('M Y'), 'n' => 0, 'r' => 0]; $c = $c->modify('+1 month'); }
    } else {
        $c = $anFrom;
        while ($c <= $anTo) { $series[$c->format('Y-m-d')] = ['label' => $c->format('M j'), 'n' => 0, 'r' => 0]; $c = $c->modify('+1 day'); }
    }
    foreach ($run("SELECT $kExpr k, SUM($anAct) n, COALESCE(SUM(CASE WHEN $anPaid THEN total_price END),0) r
                   FROM appointments WHERE appointment_date BETWEEN ? AND ? GROUP BY k", [$F, $T])->fetchAll() as $r) {
        if (isset($series[$r['k']])) { $series[$r['k']]['n'] = (int)$r['n']; $series[$r['k']]['r'] = (float)$r['r']; }
    }
    $sLabels = array_column($series, 'label');
    $sBook   = array_map('intval', array_column($series, 'n'));
    $sRev    = array_map('floatval', array_column($series, 'r'));

    /* Previous-period revenue, day by day, for the dashed comparison line (daily view only) */
    if (!$monthly) {
        $pMap = [];
        foreach ($run("SELECT appointment_date k, COALESCE(SUM(CASE WHEN $anPaid THEN total_price END),0) r
                       FROM appointments WHERE appointment_date BETWEEN ? AND ? GROUP BY k", [$anPFrom->format('Y-m-d'), $anPTo->format('Y-m-d')])->fetchAll() as $r) {
            $pMap[(string)$r['k']] = (float)$r['r'];
        }
        $cmpRev = []; $cmpLabels = [];
        $pc = $anPFrom;
        for ($i = 0; $i < $anSpan; $i++) {
            $cmpRev[]    = $pMap[$pc->format('Y-m-d')] ?? 0.0;
            $cmpLabels[] = $pc->format('M j');
            $pc = $pc->modify('+1 day');
        }
    }

    /* Booking status breakdown (uses the effective status: future dates are never "Completed") */
    $statusColors = ['Pending' => '#b9842b', 'Confirmed' => '#648568', 'Completed' => '#4a6a86', 'Cancelled' => '#b83232'];
    $statusItems = [];
    $stRows = [];
    foreach ($run("SELECT $anStatX AS st, COUNT(*) n FROM appointments WHERE appointment_date BETWEEN ? AND ? GROUP BY st", [$F, $T])->fetchAll() as $r) $stRows[$r['st']] = (int)$r['n'];
    foreach ($statuses as $s) {
        if (!empty($stRows[$s])) $statusItems[] = ['label' => $s, 'n' => $stRows[$s], 'color' => $statusColors[$s] ?? '#8b7a6a'];
        unset($stRows[$s]);
    }
    foreach ($stRows as $s => $n) $statusItems[] = ['label' => $s, 'n' => $n, 'color' => '#8b7a6a'];

    /* Payment methods (count + confirmed revenue shown in the legend) */
    $methodColors = ['cash' => '#b58a52', 'ewallet' => '#648568', 'bank' => '#4a6a86'];
    foreach ($run("SELECT payment_method m, COUNT(*) n, COALESCE(SUM(CASE WHEN $anPaid THEN total_price END),0) r
                   FROM appointments WHERE appointment_date BETWEEN ? AND ? AND $anAct GROUP BY payment_method ORDER BY n DESC", [$F, $T])->fetchAll() as $r) {
        $lbl = $methodLabels[$r['m']] ?? ucfirst((string)$r['m']);
        $payItems[] = ['label' => $lbl, 'n' => (int)$r['n'], 'color' => $methodColors[$r['m']] ?? '#8b7a6a', 'sub' => bv_money($r['r'])];
    }

    /* Payment status (unpaid / pending / verified / refunded) */
    $pstColors = ['unpaid' => '#8b7a6a', 'pending' => '#b9842b', 'verified' => '#648568', 'refunded' => '#4a6a86'];
    $pstRaw = [];
    foreach ($run("SELECT payment_status ps, COUNT(*) n, COALESCE(SUM(total_price),0) r
                   FROM appointments WHERE appointment_date BETWEEN ? AND ? AND $anAct GROUP BY payment_status", [$F, $T])->fetchAll() as $r) {
        $pstRaw[(string)$r['ps']] = ['n' => (int)$r['n'], 'r' => (float)$r['r']];
    }
    foreach (['verified', 'pending', 'unpaid', 'refunded'] as $k) {
        if (!empty($pstRaw[$k]['n'])) $payStItems[] = ['label' => ucfirst($k), 'n' => $pstRaw[$k]['n'], 'color' => $pstColors[$k], 'sub' => bv_money($pstRaw[$k]['r'])];
        unset($pstRaw[$k]);
    }
    foreach ($pstRaw as $k => $v) $payStItems[] = ['label' => ucfirst($k ?: 'unknown'), 'n' => $v['n'], 'color' => '#8b7a6a', 'sub' => bv_money($v['r'])];

    /* Top services and packages */
    foreach ($run("SELECT i.item_name name, COUNT(*) n, COALESCE(SUM(i.line_total),0) rev
                   FROM appointment_items i JOIN appointments a ON a.id = i.appointment_id
                   WHERE i.item_type IN ('service','package') AND a.appointment_date BETWEEN ? AND ? AND $anActA
                   GROUP BY i.item_name ORDER BY n DESC, rev DESC LIMIT 8", [$F, $T])->fetchAll() as $r) {
        $topSvc[] = ['label' => $r['name'], 'value' => (int)$r['n'], 'sub' => bv_money($r['rev'])];
    }

    /* Busiest day x time slot (heatmap). The spa is closed on Monday, so that row is hidden when empty. */
    $dowNames = [1 => 'Sunday', 2 => 'Monday', 3 => 'Tuesday', 4 => 'Wednesday', 5 => 'Thursday', 6 => 'Friday', 7 => 'Saturday'];
    $heat = [];
    for ($d = 1; $d <= 7; $d++) $heat[$d] = array_fill_keys(BV_SLOTS, 0);
    foreach ($run("SELECT DAYOFWEEK(appointment_date) d, TIME_FORMAT(appointment_time,'%H:%i') t, COUNT(*) n
                   FROM appointments WHERE appointment_date BETWEEN ? AND ? AND $anAct GROUP BY d, t", [$F, $T])->fetchAll() as $r) {
        $d = (int)$r['d']; $t = (string)$r['t'];
        if (isset($heat[$d][$t])) $heat[$d][$t] = (int)$r['n'];
    }
    $dowN = array_fill(1, 7, 0);
    foreach ($heat as $d => $cols) $dowN[$d] = array_sum($cols);
    $slotLabels = array_map(fn($t) => date('g:i A', strtotime($t)), BV_SLOTS);
    $peakN = 0;
    foreach ([3, 4, 5, 6, 7, 1, 2] as $d) {
        if ($d === 2 && $dowN[2] === 0) continue;
        $heatRowLabels[] = $dowNames[$d];
        $heatMatrix[]    = array_values($heat[$d]);
        foreach (BV_SLOTS as $ci => $t) {
            if ($heat[$d][$t] > $peakN) { $peakN = $heat[$d][$t]; $peakCell = $dowNames[$d] . ' ' . $slotLabels[$ci]; }
        }
    }

    /* Rooms */
    try {
        foreach ($run("SELECT COALESCE(r.name,'Open Treatment Area') name, COUNT(*) n,
                              COALESCE(SUM(CASE WHEN a.status IN ('Confirmed','Completed') THEN a.total_price END),0) rev
                       FROM appointments a LEFT JOIN rooms r ON r.id = a.room_id
                       WHERE a.appointment_date BETWEEN ? AND ? AND $anActA GROUP BY name ORDER BY n DESC", [$F, $T])->fetchAll() as $r) {
            $roomRows[] = ['label' => $r['name'], 'value' => (int)$r['n'], 'sub' => bv_money($r['rev'])];
        }
    } catch (Throwable $e) {}

    /* Customers */
    $uniq = (int)$run("SELECT COUNT(DISTINCT email) FROM appointments WHERE appointment_date BETWEEN ? AND ? AND $anAct", [$F, $T])->fetchColumn();
    $returning = (int)$run("SELECT COUNT(DISTINCT a.email) FROM appointments a
                            WHERE a.appointment_date BETWEEN ? AND ? AND $anActA
                              AND EXISTS (SELECT 1 FROM appointments b WHERE b.email = a.email AND b.appointment_date < ? AND b.status NOT IN ('Cancelled','Rejected','Declined'))", [$F, $T, $F])->fetchColumn();
    $topCust = $run("SELECT MAX(a.customer_name) name, a.email, COUNT(*) n,
                            COALESCE(SUM(CASE WHEN a.status IN ('Confirmed','Completed') THEN a.total_price END),0) rev
                     FROM appointments a WHERE a.appointment_date BETWEEN ? AND ? AND $anActA
                     GROUP BY a.email ORDER BY rev DESC, n DESC LIMIT 5", [$F, $T])->fetchAll();

    /* Online account bookings vs walk-in / staff-made (needs appointments.customer_id) */
    if ($hasCust) {
        $sr = $run("SELECT COALESCE(SUM(customer_id IS NOT NULL),0) online, COALESCE(SUM(customer_id IS NULL),0) walk,
                           COALESCE(SUM(CASE WHEN customer_id IS NOT NULL AND $anPaid THEN total_price END),0) online_rev,
                           COALESCE(SUM(CASE WHEN customer_id IS NULL AND $anPaid THEN total_price END),0) walk_rev
                    FROM appointments WHERE appointment_date BETWEEN ? AND ? AND $anAct", [$F, $T])->fetch();
        $srcItems = [
            ['label' => 'Online (customer account)', 'n' => (int)$sr['online'], 'color' => '#648568'],
            ['label' => 'Walk-in / staff', 'n' => (int)$sr['walk'], 'color' => '#b58a52'],
        ];
        $srcRevRows = [
            ['label' => 'Online (customer account)', 'value' => (float)$sr['online_rev'], 'color' => '#648568'],
            ['label' => 'Walk-in / staff', 'value' => (float)$sr['walk_rev'], 'color' => '#b58a52'],
        ];
    }

    /* Transactions (bookings with payment details) */
    $tWhere = ['appointment_date BETWEEN ? AND ?']; $tParams = [$F, $T];
    if ($tPm !== '') { $tWhere[] = 'payment_method = ?'; $tParams[] = $tPm; }
    if ($tSrc !== '' && $hasCust) { $tWhere[] = $tSrc === 'online' ? 'customer_id IS NOT NULL' : 'customer_id IS NULL'; }
    if ($tQ !== '') {
        $tWhere[] = '(booking_code LIKE ? OR customer_name LIKE ? OR email LIKE ?)';
        for ($i = 0; $i < 3; $i++) $tParams[] = '%' . $tQ . '%';
    }
    $tSql = implode(' AND ', $tWhere);
    $tc = $run("SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN $anPaid THEN total_price END),0) s FROM appointments WHERE $tSql", $tParams)->fetch();
    $txTotal = (int)$tc['n'];
    $txSum   = (float)$tc['s'];
    $txPages = max(1, (int)ceil($txTotal / $tPer));
    $tPage   = min($tPage, $txPages);
    $tOff    = ($tPage - 1) * $tPer;
    $custCol = $hasCust ? 'customer_id' : 'NULL AS customer_id';
    $txRows = $run("SELECT id, booking_code, customer_name, email, appointment_date, appointment_time, created_at, guests,
                           total_price, payment_method, payment_provider, payment_status, status, $anStatX AS status_eff, $custCol
                    FROM appointments WHERE $tSql
                    ORDER BY appointment_date DESC, appointment_time DESC, id DESC
                    LIMIT " . (int)$tPer . ' OFFSET ' . (int)$tOff, $tParams)->fetchAll();
} catch (Throwable $e) {
    error_log('admin_analytics: ' . $e->getMessage());
    $anErr = 'Could not load analytics.';
}

/* ---------- Derived numbers ---------- */
if ($anErr === '') {
    $avgVal  = $cur['paidn'] > 0 ? $cur['revenue'] / $cur['paidn'] : 0;
    $pAvgVal = $prev['paidn'] > 0 ? $prev['revenue'] / $prev['paidn'] : 0;
    $cancelRate  = $cur['total'] > 0 ? $cur['cancelled'] / $cur['total'] * 100 : 0;
    $pCancelRate = $prev['total'] > 0 ? $prev['cancelled'] / $prev['total'] * 100 : 0;
    $retPct = $uniq > 0 ? $returning / $uniq * 100 : 0;

    /* Summary pills: exactly 4 */
    $insights = [];
    if ($peakCell)  $insights[] = 'Peak slot: <b>' . bv_h($peakCell) . '</b>';
    if ($topSvc)    $insights[] = 'Top treatment: <b>' . bv_h($topSvc[0]['label']) . '</b>';
    if ($payItems)  $insights[] = 'Most used payment: <b>' . bv_h($payItems[0]['label']) . '</b>';
    if ($srcItems) {
        $on = $srcItems[0]['n']; $wk = $srcItems[1]['n'];
        if ($on + $wk > 0) $insights[] = 'Walk-in share: <b>' . round($wk / ($on + $wk) * 100) . '%</b>';
    }

    /* Pager links for the transactions table */
    $pgQs = $_GET; unset($pgQs['tp']); $pgQs['tab'] = 'analytics';
    $pgBase = '?' . http_build_query($pgQs) . '&tp=';
}
?>
<style>
.an-filter { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:22px; }
.an-filter select, .an-filter input[type=date], .an-filter input[type=search] { font:inherit; font-size:14px; padding:10px 16px; border:1px solid var(--line); border-radius:999px; background:var(--card); color:var(--ink); }
.an-filter input[type=search] { flex:1; min-width:200px; }
.an-insights { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:22px; }
.an-insights span { padding:8px 16px; border-radius:999px; background:var(--green-l); color:#36593b; font-size:13px; }
.an-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:16px; margin-bottom:22px; }
.an-kpi { padding:20px 22px; }
.an-kpi span.l { display:block; font-size:13px; color:var(--muted); }
.an-kpi strong { display:block; margin-top:6px; font-family:var(--serif); font-size:34px; font-weight:600; line-height:1.1; }
.an-kpi small { display:block; margin-top:6px; font-size:12.5px; color:var(--muted); }
.an-delta { display:inline-block; padding:1px 8px; border-radius:999px; font-size:11.5px; font-weight:600; margin-right:4px; }
.an-delta.up { background:var(--green-l); color:var(--green); }
.an-delta.down { background:var(--red-l); color:var(--red); }
.an-delta.flat { background:#efe9e0; color:var(--muted); }

/* Layout rows */
.an-grid2 { display:grid; grid-template-columns:1fr 1fr; gap:20px; margin-bottom:20px; }
.an-grid3 { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:20px; margin-bottom:20px; }
.an-grid21 { display:grid; grid-template-columns:minmax(0,2fr) minmax(0,1fr); gap:20px; margin-bottom:20px; }
.an-card { padding:22px 24px; min-width:0; }
.an-card h2 { margin:0 0 4px; font-family:var(--serif); font-size:23px; font-weight:600; }
.an-card p.sub { margin:0 0 14px; font-size:12.5px; color:var(--muted); }

.an-svg { display:block; width:100%; height:auto; }
.an-grid { stroke:#eadfce; stroke-width:1; stroke-dasharray:3 4; }
.an-ax { fill:var(--muted); font-size:11px; font-family:var(--sans); }
.an-line { fill:none; stroke:var(--green); stroke-width:2.5; stroke-linejoin:round; stroke-linecap:round; }
.an-cmp { fill:none; stroke:#b9a88f; stroke-width:2; stroke-dasharray:5 4; stroke-linejoin:round; stroke-linecap:round; }
.an-area { fill:rgba(100,133,104,.14); }
.an-dot { fill:#fff; stroke:var(--green); stroke-width:2; }
.an-bar { fill:var(--brown); }
.an-bar:hover, .an-dot:hover { opacity:.75; }
.an-hit { fill:transparent; }
.an-key { display:inline-flex; align-items:center; gap:14px; margin-left:8px; }
.an-key i { display:inline-block; width:18px; height:0; border-top:2.5px solid var(--green); vertical-align:middle; margin-right:5px; }
.an-key i.d { border-top:2px dashed #b9a88f; }
.an-donut-wrap { display:flex; align-items:center; gap:22px; flex-wrap:wrap; }
.an-donut { width:150px; height:150px; border-radius:50%; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.an-donut-in { width:98px; height:98px; border-radius:50%; background:var(--card); display:flex; flex-direction:column; align-items:center; justify-content:center; }
.an-donut-in strong { font-family:var(--serif); font-size:28px; line-height:1; }
.an-donut-in small { font-size:11px; color:var(--muted); margin-top:2px; }
.an-legend { list-style:none; margin:0; padding:0; flex:1; min-width:150px; display:grid; gap:9px; }
.an-legend li { display:flex; align-items:center; gap:9px; font-size:13.5px; }
.an-legend i { width:10px; height:10px; border-radius:50%; flex-shrink:0; }
.an-legend span { flex:1; min-width:0; }
.an-legend small { display:block; font-size:11.5px; color:var(--muted); }
.an-legend b { font-weight:600; white-space:nowrap; }
.an-legend em { font-style:normal; color:var(--muted); font-weight:400; font-size:12px; }
.an-bars { list-style:none; margin:0; padding:0; display:grid; gap:13px; }
.an-bar-top { display:flex; justify-content:space-between; gap:12px; font-size:13.5px; margin-bottom:5px; }
.an-bar-top span { min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.an-bar-top b { font-weight:600; white-space:nowrap; }
.an-bar-top i { font-style:normal; font-weight:400; color:var(--muted); font-size:12px; }
.an-track { height:8px; border-radius:999px; background:#f0e7da; overflow:hidden; }
.an-track span { display:block; height:100%; border-radius:999px; background:var(--green); }
.an-stack-row { margin-bottom:22px; }
.an-stack-row:last-child { margin-bottom:0; }
.an-stack-title { display:flex; justify-content:space-between; font-size:13.5px; margin-bottom:8px; }
.an-stack-title b { font-weight:600; }
.an-stack { display:flex; height:30px; border-radius:999px; overflow:hidden; background:#f0e7da; }
.an-stack span { display:flex; align-items:center; justify-content:center; color:#fff; font-size:12px; font-weight:600; min-width:0; }
.an-stack em { margin:auto; font-style:normal; font-size:12px; color:var(--muted); }
.an-stack-legend { list-style:none; margin:10px 0 0; padding:0; display:flex; flex-wrap:wrap; gap:6px 18px; font-size:12.5px; color:var(--muted); }
.an-stack-legend i { display:inline-block; width:10px; height:10px; border-radius:50%; margin-right:6px; }
.an-stack-legend b { color:var(--ink); font-weight:600; margin-left:2px; }
.an-heat-wrap { overflow-x:auto; }
.an-heat { display:grid; gap:4px; min-width:430px; align-items:stretch; }
.an-hh { font-size:11px; color:var(--muted); text-align:center; padding:2px 0 4px; white-space:nowrap; }
.an-hr { font-size:13px; display:flex; align-items:center; }
.an-hc { display:flex; align-items:center; justify-content:center; min-height:38px; border-radius:8px; font-size:13px; font-weight:600; }
.an-hc.zero { background:#f6f0e7; color:#cdbfae; font-weight:400; }
.an-ht { display:flex; align-items:center; justify-content:center; font-size:13px; font-weight:600; color:var(--muted); }
.an-heat-key { display:flex; align-items:center; gap:8px; margin-top:12px; font-size:11.5px; color:var(--muted); }
.an-heat-key i { width:110px; height:8px; border-radius:999px; background:linear-gradient(90deg, rgba(100,133,104,.12), rgba(100,133,104,1)); }
.an-empty { padding:26px 10px; text-align:center; color:var(--muted); font-size:13.5px; border:1px dashed var(--line); border-radius:14px; }
.an-cust { width:100%; border-collapse:collapse; font-size:13.5px; }
.an-cust td { padding:9px 0; border-top:1px solid #f0e7da; vertical-align:top; }
.an-cust tr:first-child td { border-top:0; }
.an-cust small { display:block; color:var(--muted); font-size:12px; word-break:break-all; }
.an-cust td:last-child { text-align:right; white-space:nowrap; font-weight:600; padding-left:10px; }
.an-tx-head { display:flex; justify-content:space-between; align-items:flex-end; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
.an-tx-head p.sub { margin:0; }
.an-tx-wrap { overflow-x:auto; }
.an-tx { width:100%; border-collapse:collapse; min-width:860px; font-size:13.5px; }
.an-tx th { text-align:left; font-size:11px; letter-spacing:.14em; text-transform:uppercase; color:var(--muted); font-weight:500; padding:11px 12px; background:#f3ebdf; white-space:nowrap; }
.an-tx td { padding:12px; border-top:1px solid #f0e7da; vertical-align:top; }
.an-tx tr:hover td { background:#fcf8f1; }
.an-tx small { display:block; color:var(--muted); font-size:12px; }
.an-tx td.r, .an-tx th.r { text-align:right; }
.an-src { display:inline-block; padding:3px 11px; border-radius:999px; font-size:12px; font-weight:500; }
.an-src.online { background:var(--green-l); color:var(--green); }
.an-src.walk { background:#f6ead8; color:#a37a3f; }
.an-src.na { background:#efe9e0; color:var(--muted); }
.an-pager { display:flex; gap:6px; justify-content:center; margin-top:18px; flex-wrap:wrap; }
.an-pager a, .an-pager span { padding:6px 13px; border-radius:999px; border:1px solid var(--line); text-decoration:none; font-size:13px; background:var(--card); }
.an-pager .cur { background:var(--brown); border-color:var(--brown); color:#fff; }
.an-note { margin:0 0 20px; padding:12px 16px; border-radius:14px; background:var(--amber-l); color:#7a5a1c; font-size:13px; }

/* Responsive: no orphan card when a 3-column row drops to 2 columns */
@media (max-width:1100px) {
    .an-grid3 { grid-template-columns:1fr 1fr; }
    .an-grid3 > .an-card:last-child:nth-child(odd) { grid-column:1 / -1; }
    .an-grid21 { grid-template-columns:1fr; }
}
@media (max-width:900px) { .an-grid2, .an-grid3 { grid-template-columns:1fr; } }

/* Print: hide navigation, filters, search and buttons; keep charts + colours */
@page { margin:14mm; }
@media print {
    .topbar, .live-toast, .no-print, .an-filter, .an-pager, .page-head .btn, nav, header .btn { display:none !important; }
    body { background:#fff !important; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    .card { break-inside:avoid; box-shadow:none !important; }
    .an-grid2, .an-grid3, .an-grid21 { gap:12px; }
    .an-grid3 { grid-template-columns:repeat(3,minmax(0,1fr)); }
    .an-grid21 { grid-template-columns:minmax(0,2fr) minmax(0,1fr); }
    .an-tx-wrap, .an-heat-wrap { overflow:visible; }
    .an-tx { min-width:0; font-size:11px; }
    .an-heat { min-width:0; }
}
</style>

<div class="page-head">
    <div>
        <div class="eyebrow">Business insights</div>
        <h1>Analytics</h1>
        <p><?= bv_h($anFrom->format('M j, Y')) ?> – <?= bv_h($anTo->format('M j, Y')) ?> · <?= (int)$anSpan ?> day<?= $anSpan > 1 ? 's' : '' ?> · by appointment date</p>
    </div>
    <button type="button" class="btn btn-sm no-print" onclick="window.print()">Print report</button>
</div>

<form class="an-filter" method="get" id="anFilter">
    <input type="hidden" name="tab" value="analytics">
    <select name="range" id="anRange">
        <?php foreach ($anRanges as $k => $lbl): ?><option value="<?= bv_h($k) ?>" <?= $anRange === (string)$k ? 'selected' : '' ?>><?= bv_h($lbl) ?></option><?php endforeach; ?>
    </select>
    <span id="anCustom" style="display:<?= $anRange === 'custom' ? 'inline-flex' : 'none' ?>;gap:8px;align-items:center">
        <input type="date" name="from" value="<?= bv_h($F) ?>"> <span class="muted">to</span> <input type="date" name="to" value="<?= bv_h($T) ?>">
    </span>
    <button class="btn" type="submit">Apply</button>
</form>
<script>
(() => {
    const sel = document.getElementById('anRange'), box = document.getElementById('anCustom'), form = document.getElementById('anFilter');
    sel.addEventListener('change', () => {
        box.style.display = sel.value === 'custom' ? 'inline-flex' : 'none';
        if (sel.value !== 'custom') form.submit();
    });
})();

/* Remember the chosen range even if the PHP session is lost or the tab is opened without ?range= */
(() => {
    const KEY = 'bv_an_range';
    const cur = <?= json_encode(['range' => $anRange, 'from' => $F, 'to' => $T]) ?>;
    try {
        const qs = new URLSearchParams(location.search);
        if (!qs.has('range')) {
            const s = JSON.parse(localStorage.getItem(KEY) || 'null');
            if (s && s.range && s.range !== cur.range) {
                qs.set('tab', 'analytics');
                qs.set('range', s.range);
                if (s.range === 'custom' && s.from && s.to) { qs.set('from', s.from); qs.set('to', s.to); }
                location.replace('?' + qs.toString());
                return;
            }
        }
        const save = { range: cur.range };
        if (cur.range === 'custom') { save.from = cur.from; save.to = cur.to; }
        localStorage.setItem(KEY, JSON.stringify(save));
    } catch (e) {}
})();
</script>

<?php if ($anErr !== ''): ?>
    <div class="empty-state"><?= bv_h($anErr) ?></div>
<?php elseif ((int)$cur['total'] === 0): ?>
    <div class="empty-state">No bookings found for this period. Try a longer date range.</div>
<?php else: ?>

    <?php if ($anUpcoming): ?>
        <p class="an-note">Upcoming view: these appointments haven't happened yet, so they can only be Pending, Confirmed or Cancelled. Revenue shown is for confirmed bookings only. Switch to “Last 30 days” to see completed performance.</p>
    <?php endif; ?>

    <?php if ($insights): ?><div class="an-insights"><?php foreach ($insights as $i): ?><span><?= $i ?></span><?php endforeach; ?></div><?php endif; ?>
    <?php if (!$hasCust): ?>
        <p class="an-note">Walk-in vs online tracking is unavailable: the <code>appointments</code> table has no <code>customer_id</code> column. Add it (NULL = walk-in / staff-made) to enable that breakdown.</p>
    <?php endif; ?>

    <section class="an-kpis">
        <div class="card an-kpi"><span class="l">Bookings</span><strong><?= number_format($cur['active']) ?></strong>
            <small><?= bv_an_delta((float)$cur['active'], (float)$prev['active']) ?>vs previous <?= (int)$anSpan ?> days</small></div>
        <div class="card an-kpi"><span class="l">Confirmed revenue</span><strong><?= bv_h(bv_money($cur['revenue'])) ?></strong>
            <small><?= bv_an_delta((float)$cur['revenue'], (float)$prev['revenue']) ?>Confirmed &amp; completed</small></div>
        <div class="card an-kpi"><span class="l">Average booking value</span><strong><?= bv_h(bv_money($avgVal)) ?></strong>
            <small><?= bv_an_delta((float)$avgVal, (float)$pAvgVal) ?>per paid booking</small></div>
        <div class="card an-kpi"><span class="l">Guests served</span><strong><?= number_format($cur['guests']) ?></strong>
            <small><?= bv_an_delta((float)$cur['guests'], (float)$prev['guests']) ?>total guests</small></div>
        <div class="card an-kpi"><span class="l">Cancellation rate</span><strong><?= number_format($cancelRate, 1) ?>%</strong>
            <small><?= (int)$cur['cancelled'] ?> of <?= (int)$cur['total'] ?> requests<?= $prev['total'] > 0 ? ' · before: ' . number_format($pCancelRate, 1) . '%' : '' ?></small></div>
        <div class="card an-kpi"><span class="l">Unique customers</span><strong><?= number_format($uniq) ?></strong>
            <small><?= number_format($returning) ?> returning (<?= number_format($retPct, 0) ?>%)</small></div>
    </section>

    <!-- Row 1 - Trends over time: line for revenue, columns for booking counts -->
    <section class="an-grid2">
        <div class="card an-card">
            <h2>Revenue</h2>
            <p class="sub">Confirmed &amp; completed bookings, per <?= $monthly ? 'month' : 'day' ?>
                <?php if ($cmpRev !== null): ?><span class="an-key"><span><i></i>This period</span><span><i class="d"></i>Previous period</span></span><?php endif; ?></p>
            <?= bv_an_chart($sLabels, $sRev, 'line', true, $cmpRev, $cmpLabels) ?>
        </div>
        <div class="card an-card">
            <h2>Bookings</h2>
            <p class="sub">Excludes cancelled, per <?= $monthly ? 'month' : 'day' ?></p>
            <?= bv_an_chart($sLabels, $sBook, 'bar', false) ?>
        </div>
    </section>

    <!-- Row 2 - Parts of a whole: donuts (payment method already shows count, % and revenue) -->
    <section class="an-grid3">
        <div class="card an-card"><h2>Booking status</h2><p class="sub">All requests in this period</p><?= bv_an_donut($statusItems, 'requests') ?></div>
        <div class="card an-card"><h2>Payment method</h2><p class="sub">Bookings and confirmed revenue</p><?= bv_an_donut($payItems, 'bookings') ?></div>
        <div class="card an-card"><h2>Payment status</h2><p class="sub">Verified, pending, unpaid, refunded</p><?= bv_an_donut($payStItems, 'bookings') ?></div>
    </section>

    <!-- Row 3 - Breakdowns: services, rooms, online vs walk-in -->
    <section class="an-grid3">
        <div class="card an-card"><h2>Top services &amp; packages</h2><p class="sub">Most booked treatments</p><?= bv_an_hbars($topSvc) ?></div>
        <div class="card an-card"><h2>Rooms</h2><p class="sub">Bookings per accommodation</p><?= bv_an_hbars($roomRows) ?></div>
        <div class="card an-card">
            <h2>Online vs walk-in</h2><p class="sub">Share of bookings and of confirmed revenue</p>
            <?php if ($srcItems): ?>
                <?= bv_an_stack('Bookings', array_map(fn($s) => ['label' => $s['label'], 'value' => $s['n'], 'color' => $s['color']], $srcItems), false) ?>
                <?= bv_an_stack('Confirmed revenue', $srcRevRows, true) ?>
            <?php else: ?><div class="an-empty">Source tracking unavailable.</div><?php endif; ?>
        </div>
    </section>

    <!-- Row 4 - Busiest day x time (wide) + top customers -->
    <section class="an-grid21">
        <div class="card an-card">
            <h2>Busiest days &amp; times</h2><p class="sub">Bookings by weekday and start time (darker = busier)</p>
            <?= bv_an_heat($heatRowLabels, $slotLabels, $heatMatrix) ?>
        </div>
        <div class="card an-card">
            <h2>Top customers</h2><p class="sub">By confirmed spend</p>
            <?php if (!$topCust): ?><div class="an-empty">No data in this period.</div><?php else: ?>
            <table class="an-cust">
                <?php foreach ($topCust as $c): ?>
                <tr><td><?= bv_h($c['name']) ?><small><?= bv_h($c['email']) ?> · <?= (int)$c['n'] ?> booking<?= $c['n'] > 1 ? 's' : '' ?></small></td><td><?= bv_h(bv_money($c['rev'])) ?></td></tr>
                <?php endforeach; ?>
            </table>
            <?php endif; ?>
        </div>
    </section>

    <!-- ===== Transaction history ===== -->
    <section class="card an-card" id="transactions">
        <div class="an-tx-head">
            <div>
                <h2>Transaction history</h2>
                <p class="sub"><?= number_format($txTotal) ?> record<?= $txTotal === 1 ? '' : 's' ?> · confirmed &amp; completed total <?= bv_h(bv_money($txSum)) ?></p>
            </div>
        </div>
        <form class="an-filter" method="get" style="margin-bottom:16px">
            <input type="hidden" name="tab" value="analytics">
            <input type="hidden" name="range" value="<?= bv_h($anRange) ?>">
            <?php if ($anRange === 'custom'): ?><input type="hidden" name="from" value="<?= bv_h($F) ?>"><input type="hidden" name="to" value="<?= bv_h($T) ?>"><?php endif; ?>
            <input type="search" name="tq" value="<?= bv_h($tQ) ?>" placeholder="Search name, email or booking code">
            <select name="pm">
                <option value="">All payment methods</option>
                <?php foreach ($methodLabels as $mk => $ml): ?><option value="<?= bv_h($mk) ?>" <?= $tPm === $mk ? 'selected' : '' ?>><?= bv_h($ml) ?></option><?php endforeach; ?>
            </select>
            <?php if ($hasCust): ?>
            <select name="src">
                <option value="">Online &amp; walk-in</option>
                <option value="online" <?= $tSrc === 'online' ? 'selected' : '' ?>>Online only</option>
                <option value="walkin" <?= $tSrc === 'walkin' ? 'selected' : '' ?>>Walk-in / staff only</option>
            </select>
            <?php endif; ?>
            <button class="btn" type="submit">Filter</button>
            <?php if ($tPm !== '' || $tSrc !== '' || $tQ !== ''): ?>
                <a class="btn btn-sm btn-ghost" href="?tab=analytics&amp;range=<?= bv_h($anRange) ?><?= $anRange === 'custom' ? '&amp;from=' . bv_h($F) . '&amp;to=' . bv_h($T) : '' ?>#transactions">Clear</a>
            <?php endif; ?>
        </form>

        <?php if (!$txRows): ?>
            <div class="an-empty">No transactions match these filters.</div>
        <?php else: ?>
        <div class="an-tx-wrap">
        <table class="an-tx">
            <thead><tr>
                <th>Appointment</th><th>Booking</th><th>Guest</th><th>Source</th><th>Payment method</th><th>Payment</th><th>Status</th><th class="r">Total</th>
            </tr></thead>
            <tbody>
            <?php foreach ($txRows as $t):
                $pm = (string)($t['payment_method'] ?? 'cash');
                $prov = !empty($t['payment_provider']) ? strtoupper((string)$t['payment_provider']) : '';
            ?>
                <tr>
                    <td><strong><?= date('M j, Y', strtotime($t['appointment_date'])) ?></strong><small><?= date('g:i A', strtotime($t['appointment_time'])) ?> · <?= (int)$t['guests'] ?> guest<?= (int)$t['guests'] > 1 ? 's' : '' ?></small></td>
                    <td><strong><?= bv_h($t['booking_code']) ?></strong><small>Booked <?= date('M j, Y', strtotime($t['created_at'])) ?></small></td>
                    <td><strong><?= bv_h($t['customer_name']) ?></strong><small><?= bv_h($t['email']) ?></small></td>
                    <td>
                        <?php if (!$hasCust): ?><span class="an-src na">—</span>
                        <?php elseif ($t['customer_id'] !== null): ?><span class="an-src online">Online</span>
                        <?php else: ?><span class="an-src walk">Walk-in / staff</span><?php endif; ?>
                    </td>
                    <td><strong><?= bv_h($methodLabels[$pm] ?? $pm) ?></strong><?= $prov ? '<small>' . bv_h($prov) . '</small>' : '' ?></td>
                    <td><?= bv_pay_badge((string)$t['payment_status']) ?></td>
                    <td><?= bv_badge((string)$t['status_eff']) ?></td>
                    <td class="r"><strong><?= bv_h(bv_money($t['total_price'])) ?></strong></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <?php if ($txPages > 1): ?>
        <div class="an-pager">
            <?php
            $from = max(1, $tPage - 3); $to = min($txPages, $tPage + 3);
            if ($from > 1): ?><a href="<?= bv_h($pgBase . '1') ?>#transactions">1</a><?php if ($from > 2): ?><span>…</span><?php endif; endif;
            for ($i = $from; $i <= $to; $i++):
                if ($i === $tPage): ?><span class="cur"><?= $i ?></span><?php else: ?><a href="<?= bv_h($pgBase . $i) ?>#transactions"><?= $i ?></a><?php endif;
            endfor;
            if ($to < $txPages): if ($to < $txPages - 1): ?><span>…</span><?php endif; ?><a href="<?= bv_h($pgBase . $txPages) ?>#transactions"><?= $txPages ?></a><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </section>

<?php endif; ?>
