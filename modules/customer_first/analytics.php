<?php
/**
 * NEW FILE (spec 22): modules/customer_first/analytics.php — RM CUSTOMER FIRST ANALYTICS (permission customer_first.manage).
 *
 * Customers: total, new in the period, active (bought within the chosen number of days) and inactive, registration trend
 * by month, individuals and organisations, where they were registered (branch).
 * Customer service: requests recorded in RM Customer First by month and outcome, fulfilment rate, average time to close,
 * why requests could not be met, escalations (open, overdue), feedback, and the outstanding issues: open Customer First
 * requests, open escalations and open Customer Portal requests. Compared with the previous period of the same length.
 * Every figure is read from the records when the page opens; tiles and tables open the records behind them.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';
require_once __DIR__ . '/../../includes/customer_profile.php';
cf_require($conn, 'manage');
cp_ensure($conn);

$per = ap_period('6m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$win = in_array((int) ($_GET['win'] ?? 90), [30, 60, 90, 180, 365], true) ? (int) ($_GET['win'] ?? 90) : 90;
$since = date('Y-m-d', strtotime("-$win days"));
$months = an_months($from, $to);

// ---- customers ----
$cust = an_rows($conn, "SELECT c.id, c.created_at, c.customer_type, c.is_active, c.created_branch_id,
        (SELECT MAX(s.sale_date) FROM sales s WHERE s.customer_id = c.id AND s.status <> 'Cancelled') AS last_buy
    FROM customers c");
$branches = []; foreach (an_rows($conn, 'SELECT id, name FROM branches') as $b) { $branches[(int) $b['id']] = $b['name']; }
$total = count($cust); $active = 0; $newP = 0; $newPrev = 0; $seg = ['Individuals' => 0, 'Organisations' => 0]; $segNew = $seg;
$regM = ['Individuals' => array_fill_keys(array_keys($months), 0), 'Organisations' => array_fill_keys(array_keys($months), 0)];
$byBranch = []; $buyers = 0; $before = 0;
foreach ($cust as $c) {
    $org = ($c['customer_type'] ?? '') === 'Corporate'; $s = $org ? 'Organisations' : 'Individuals';
    $seg[$s]++;
    if ($c['last_buy'] && $c['last_buy'] >= $since) { $active++; }
    if ($c['last_buy']) { $buyers++; }
    $d = substr((string) $c['created_at'], 0, 10);
    if ($d < $from) { $before++; }
    if ($d >= $from && $d <= $to) { $newP++; $segNew[$s]++; $ym = substr($d, 0, 7); if (isset($regM[$s][$ym])) { $regM[$s][$ym]++; }
        $bk = $branches[(int) $c['created_branch_id']] ?? 'Not recorded'; $byBranch[$bk] = ($byBranch[$bk] ?? 0) + 1; }
    if ($d >= $pf && $d <= $pt) { $newPrev++; }
}
arsort($byBranch);
$cum = []; $run = $before; foreach (array_keys($months) as $ym) { $run += $regM['Individuals'][$ym] + $regM['Organisations'][$ym]; $cum[] = $run; }

// ---- customer service (RM Customer First requests) ----
$cases = an_rows($conn, "SELECT c.*, u.names hname, cu.name cname FROM cf_cases c LEFT JOIN users u ON u.id = c.handled_by LEFT JOIN customers cu ON cu.id = c.customer_id ORDER BY c.created_at");
$caseP = []; $casePrev = 0; $openCases = []; $outcome = []; $reasons = []; $hours = []; $fb = [];
$csM = ['Fulfilled or alternative' => array_fill_keys(array_keys($months), 0), 'Not met' => array_fill_keys(array_keys($months), 0), 'Still open' => array_fill_keys(array_keys($months), 0)];
$good = ['Fulfilled', 'Alternative Accepted'];
foreach ($cases as $c) {
    $d = substr((string) $c['created_at'], 0, 10);
    if (!$c['closed_at']) { $openCases[] = $c; }
    if ($d >= $pf && $d <= $pt) { $casePrev++; }
    if ($d < $from || $d > $to) { continue; }
    $caseP[] = $c; $ym = substr($d, 0, 7);
    $o = $c['closed_at'] ? ($c['outcome'] ?: 'Closed') : 'Still open';
    $outcome[$o] = ($outcome[$o] ?? 0) + 1;
    $g = !$c['closed_at'] ? 'Still open' : (in_array($c['outcome'], $good, true) ? 'Fulfilled or alternative' : 'Not met');
    if (isset($csM[$g][$ym])) { $csM[$g][$ym]++; }
    if ($c['unresolved_reason']) { $reasons[$c['unresolved_reason']] = ($reasons[$c['unresolved_reason']] ?? 0) + 1; }
    if ($c['closed_at']) { $hours[] = max(0, (strtotime($c['closed_at']) - strtotime($c['created_at'])) / 3600); }
    if ($c['feedback_rating']) { $fb[] = (float) $c['feedback_rating']; }
}
arsort($outcome); arsort($reasons);
$closedP = count(array_filter($caseP, function ($c) { return $c['closed_at']; }));
$met = count(array_filter($caseP, function ($c) use ($good) { return $c['closed_at'] && in_array($c['outcome'], $good, true); }));
$esc = an_rows($conn, "SELECT e.*, c.request_text, u.names toname FROM cf_escalations e LEFT JOIN cf_cases c ON c.id = e.case_id LEFT JOIN users u ON u.id = e.to_user WHERE e.status IN ('Open', 'More information') ORDER BY e.due_at");
$overdue = array_filter($esc, function ($e) { return $e['due_at'] && $e['due_at'] < date('Y-m-d H:i:s'); });
$portalOpen = (int) (an_rows($conn, "SELECT COUNT(*) n FROM portal_requests WHERE status IN ('Open', 'In progress')")[0]['n'] ?? 0);
$fmtH = function ($h) { return $h === null ? '—' : ($h < 1 ? max(1, round($h * 60)) . ' min' : ($h < 48 ? round($h, 1) . ' h' : round($h / 24, 1) . ' days')); };

$tiles = [
    ['Total customers', number_format($total), $buyers . ' have bought at least once', '../customers/index.php'],
    ['New customers', number_format($newP), ap_change($newP, $newPrev)],
    ['Active customers', number_format($active), 'bought in the last ' . $win . ' days' . ($total ? ' · ' . round($active / $total * 100) . '%' : '')],
    ['Inactive customers', number_format($total - $active), 'no purchase in ' . $win . ' days'],
    ['Individuals / organisations', number_format($seg['Individuals']) . ' / ' . number_format($seg['Organisations']), $total ? round($seg['Organisations'] / $total * 100, 1) . '% organisations' : '', '../customers/index.php?type=Corporate'],
    ['Customer requests', number_format(count($caseP)), ap_change(count($caseP), $casePrev), 'cases.php'],
    ['Requests met', count($caseP) ? round($met / count($caseP) * 100) . '%' : '—', $met . ' fulfilled or alternative accepted'],
    ['Average time to close', $fmtH($hours ? array_sum($hours) / count($hours) : null), $closedP . ' closed in the period'],
    ['Outstanding issues', number_format(count($openCases) + count($esc) + $portalOpen), count($openCases) . ' requests · ' . count($esc) . ' escalations · ' . $portalOpen . ' portal', 'cases.php'],
    ['Overdue escalations', number_format(count($overdue)), 'past their reply time', 'cases.php?view=escalated'],
    ['Customer feedback', $fb ? round(array_sum($fb) / count($fb), 1) . ' / 5' : '—', count($fb) . ' rating(s)'],
];
$tOpen = ['title' => 'Outstanding customer requests (oldest first)', 'columns' => ['Request', 'Customer', 'Asked for', 'Handled by', 'Status', 'Age'], 'num' => [false, false, false, false, false, true],
    'rows' => array_map(function ($c) use ($fmtH) { return [['#' . $c['id'], 'case.php?id=' . (int) $c['id']], $c['cname'] ?: ($c['walkin_name'] ?: 'Walk-in'), mb_strimwidth((string) $c['request_text'], 0, 60, '…'), $c['hname'] ?: '—', $c['outcome'] ?: $c['status'], $fmtH((time() - strtotime($c['created_at'])) / 3600)]; }, array_slice($openCases, 0, 25))];
$tEsc = ['title' => 'Open escalations', 'columns' => ['Request', 'To', 'Priority', 'Reply due', 'Status'], 'num' => [false, false, false, false, false],
    'rows' => array_map(function ($e) { return [['#' . $e['case_id'] . ' ' . mb_strimwidth((string) $e['request_text'], 0, 40, '…'), 'case.php?id=' . (int) $e['case_id']], $e['toname'] ?: '—', $e['priority'], $e['due_at'] ? date('d M Y H:i', strtotime($e['due_at'])) . ($e['due_at'] < date('Y-m-d H:i:s') ? ' (overdue)' : '') : '—', $e['status']]; }, $esc)];
$tReason = ['title' => 'Why requests could not be met', 'columns' => ['Reason', 'Requests'], 'num' => [false, true], 'rows' => array_map(function ($k, $n) { return [$k, $n]; }, array_keys($reasons), $reasons)];
$tBranch = ['title' => 'New customers by registration branch', 'columns' => ['Branch', 'New customers', 'Share'], 'num' => [false, true, true],
    'rows' => array_map(function ($k, $n) use ($newP) { return [$k, $n, $newP ? round($n / $newP * 100, 1) . '%' : '—']; }, array_keys($byBranch), $byBranch)];

$D = ['months' => array_values($months), 'ind' => array_values($regM['Individuals']), 'org' => array_values($regM['Organisations']), 'cum' => $cum,
    'seg' => [array_keys($seg), array_values($seg)], 'act' => [['Active', 'Inactive'], [$active, $total - $active]],
    'cs' => array_map(function ($k) use ($csM) { return [$k, array_values($csM[$k])]; }, array_keys($csM)),
    'out' => [array_keys($outcome), array_values($outcome)]];

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
cf_tabs($conn, 'analytics.php', 'Customer analytics');
ap_filters($per, ap_select('win', 'Active means bought within', [30 => '30 days', 60 => '60 days', 90 => '90 days', 180 => '180 days', 365 => '1 year'], (string) $win, '90 days'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('cfReg', 'Customer registrations', 'new individuals and organisations by month, and total customers', 290); ?></div>
    <div class="col-lg-4"><?php an_chart_card('cfAct', 'Active and inactive customers', 'bought in the last ' . $win . ' days', 290); ?></div>
    <div class="col-lg-4"><?php an_chart_card('cfSeg', 'Individuals and organisations', 'all customers', 260); ?></div>
    <div class="col-lg-8"><?php an_chart_card('cfCs', 'Customer service activity', 'requests recorded in RM Customer First, by month and result', 260); ?></div>
    <div class="col-lg-6"><?php an_chart_card('cfOut', 'Outcome of the requests', 'in the period', 280); ?></div>
    <div class="col-lg-6"><?php ap_table($tReason); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tOpen); ?></div>
    <div class="col-lg-7"><?php ap_table($tEsc); ?></div>
    <div class="col-lg-5"><?php ap_table($tBranch); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    if (typeof Chart !== 'undefined' && document.getElementById('cfReg')) {
        new Chart(document.getElementById('cfReg'), { data: { labels: D.months, datasets: [
            { type: 'bar', label: 'Individuals', data: D.ind, backgroundColor: '#1E2FE0', borderRadius: 4, stack: 's', yAxisID: 'y' },
            { type: 'bar', label: 'Organisations', data: D.org, backgroundColor: '#7C5CE0', borderRadius: 4, stack: 's', yAxisID: 'y' },
            { type: 'line', label: 'Total customers', data: D.cum, borderColor: '#0FA968', backgroundColor: '#0FA968', tension: .25, yAxisID: 'y1' }] },
            options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } }, scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } }, y1: { position: 'right', beginAtZero: true, grid: { drawOnChartArea: false }, ticks: { precision: 0 } } } } });
    }
    apDonut('cfAct', D.act[0], D.act[1], 'n');
    apDonut('cfSeg', D.seg[0], D.seg[1], 'n');
    apBar('cfCs', D.months, [[D.cs[0][0], D.cs[0][1], '#0FA968'], [D.cs[1][0], D.cs[1][1], '#E24B4A'], [D.cs[2][0], D.cs[2][1], '#E8590C']], 'n', true);
    apHBar('cfOut', D.out[0], D.out[1], 'n', '#159AA8');
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>