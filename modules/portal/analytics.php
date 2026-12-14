<?php
/**
 * NEW FILE (spec 22): modules/portal/analytics.php — CUSTOMER PORTAL ANALYTICS (staff with portal.view).
 *
 * From the portal accounts, the customers' requests and messages, and the portal activity log:
 *   accounts (total, active, inactive, new today / this week / this month), requests (open = unresolved issues, waiting
 *   for our reply = pending, resolved, resolution rate, time to first reply and to resolution), engagement (customers
 *   who used the portal, sign-ins, invoices and documents viewed, what they use most), growth of accounts by month.
 *   "Active" = an active account used (sign-in or any action) within the chosen number of days.
 * Every figure is read from the records when the page opens; tiles and tables open the records behind them.
 * Exports: Export ▾ (PDF / PNG / JPG of the page), each chart PNG / JPG, each table Excel.
 */
require __DIR__ . '/portal_common.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';

$per = ap_period('6m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$win = in_array((int) ($_GET['win'] ?? 90), [30, 60, 90, 180], true) ? (int) ($_GET['win'] ?? 90) : 90;
$today = date('Y-m-d'); $since = date('Y-m-d', strtotime("-$win days"));

$acc = an_rows($conn, "SELECT a.customer_id, a.status, a.created_at, a.last_login_at, c.name,
        (SELECT MAX(x.created_at) FROM portal_activity x WHERE x.customer_id = a.customer_id) AS last_act
    FROM portal_accounts a LEFT JOIN customers c ON c.id = a.customer_id");
$total = count($acc); $active = 0; $blocked = 0; $never = 0;
$new = ['today' => 0, 'week' => 0, 'month' => 0, 'period' => 0, 'prev' => 0];
$weekStart = date('Y-m-d', strtotime('monday this week')); $monthStart = date('Y-m-01');
foreach ($acc as $a) {
    $last = max((string) $a['last_login_at'], (string) $a['last_act']);
    $isOn = strtolower((string) $a['status']) === 'active';
    if (!$isOn) { $blocked++; }
    if ($isOn && $last !== '' && substr($last, 0, 10) >= $since) { $active++; }
    if ($last === '') { $never++; }
    $d = substr((string) $a['created_at'], 0, 10);
    if ($d === $today) { $new['today']++; }
    if ($d >= $weekStart) { $new['week']++; }
    if ($d >= $monthStart) { $new['month']++; }
    if ($d >= $from && $d <= $to) { $new['period']++; }
    if ($d >= $pf && $d <= $pt) { $new['prev']++; }
}
$inactive = $total - $active;

// requests: open, waiting for our reply, resolved, times
$reqs = an_rows($conn, "SELECT r.id, r.customer_id, r.type, r.subject, r.status, r.created_at, r.updated_at, c.name,
        (SELECT MIN(m.created_at) FROM portal_request_messages m WHERE m.request_id = r.id AND m.from_customer = 0) AS first_reply,
        (SELECT m.from_customer FROM portal_request_messages m WHERE m.request_id = r.id ORDER BY m.id DESC LIMIT 1) AS last_from_customer
    FROM portal_requests r LEFT JOIN customers c ON c.id = r.customer_id ORDER BY r.created_at");
$open = []; $pending = 0; $resolvedP = 0; $openedP = 0; $openedPrev = 0; $resHours = []; $replyHours = [];
$months = an_months($from, $to);
$opM = array_fill_keys(array_keys($months), 0); $reM = $opM; $byType = [];
foreach ($reqs as $r) {
    $d = substr((string) $r['created_at'], 0, 10); $isOpen = in_array($r['status'], ['Open', 'In progress'], true);
    if ($isOpen) { $open[] = $r; if ($r['first_reply'] === null || (int) $r['last_from_customer'] === 1) { $pending++; } }
    $t = $r['type'] ?: 'Other';
    if ($d >= $from && $d <= $to) {
        $openedP++; $ym = substr($d, 0, 7); if (isset($opM[$ym])) { $opM[$ym]++; }
        if (!isset($byType[$t])) { $byType[$t] = ['n' => 0, 'done' => 0, 'hours' => [], 'open' => 0]; }
        $byType[$t]['n']++; if ($isOpen) { $byType[$t]['open']++; }
        if ($r['first_reply']) { $replyHours[] = max(0, (strtotime($r['first_reply']) - strtotime($r['created_at'])) / 3600); }
    }
    if ($d >= $pf && $d <= $pt) { $openedPrev++; }
    if (!$isOpen && $r['updated_at']) {
        $rd = substr((string) $r['updated_at'], 0, 10);
        if ($rd >= $from && $rd <= $to) {
            $resolvedP++; $h = max(0, (strtotime($r['updated_at']) - strtotime($r['created_at'])) / 3600); $resHours[] = $h;
            $ym = substr($rd, 0, 7); if (isset($reM[$ym])) { $reM[$ym]++; }
            if (!isset($byType[$t])) { $byType[$t] = ['n' => 0, 'done' => 0, 'hours' => [], 'open' => 0]; }
            $byType[$t]['done']++; $byType[$t]['hours'][] = $h;
        }
    }
}
$fmtH = function ($h) { if ($h === null) { return '—'; } return $h < 1 ? max(1, round($h * 60)) . ' min' : ($h < 48 ? round($h, 1) . ' h' : round($h / 24, 1) . ' days'); };
$avg = function ($a) { return $a ? array_sum($a) / count($a) : null; };
$resRate = $openedP ? round(count(array_filter($reqs, function ($r) use ($from, $to) { $d = substr((string) $r['created_at'], 0, 10); return $d >= $from && $d <= $to && !in_array($r['status'], ['Open', 'In progress'], true); })) / $openedP * 100) : null;

// engagement
$act = an_rows($conn, "SELECT customer_id, action, SUBSTR(created_at, 1, 10) AS d, SUBSTR(created_at, 1, 7) AS ym FROM portal_activity WHERE SUBSTR(created_at, 1, 10) BETWEEN ? AND ?", 'ss', [$from, $to]);
$actPrev = (int) (an_rows($conn, "SELECT COUNT(DISTINCT customer_id) n FROM portal_activity WHERE SUBSTR(created_at, 1, 10) BETWEEN ? AND ?", 'ss', [$pf, $pt])[0]['n'] ?? 0);
$label = ['login' => 'Sign-ins', 'login_ok' => 'Sign-ins', 'logout' => 'Sign-outs', 'login_failed' => 'Failed sign-ins', 'otp_sent' => 'Codes sent', 'invoice_viewed' => 'Invoices viewed', 'invoice_copy' => 'Invoice copies downloaded',
    'proforma_viewed' => 'Proformas viewed', 'library_opened' => 'Library opened', 'library_view' => 'Library documents read', 'library_download' => 'Library downloads', 'request_sent' => 'Requests sent',
    'job_application' => 'Job applications', 'document_download' => 'Documents downloaded', 'record_viewed' => 'Records viewed'];
$byAct = []; $users = []; $actM = array_fill_keys(array_keys($months), 0); $usersM = array_fill_keys(array_keys($months), []); $perCust = [];
foreach ($act as $a) {
    $k = $label[$a['action']] ?? ucfirst(str_replace('_', ' ', (string) $a['action'])); $byAct[$k] = ($byAct[$k] ?? 0) + 1;
    $cid = (int) $a['customer_id']; if ($cid) { $users[$cid] = true; $perCust[$cid] = ($perCust[$cid] ?? 0) + 1; }
    if (isset($actM[$a['ym']])) { $actM[$a['ym']]++; if ($cid) { $usersM[$a['ym']][$cid] = true; } }
}
arsort($byAct); arsort($perCust);
$names = []; foreach ($acc as $a) { $names[(int) $a['customer_id']] = $a['name']; }
// growth: accounts by month and running total
$before = count(array_filter($acc, function ($a) use ($from) { return substr((string) $a['created_at'], 0, 10) < $from; }));
$newM = array_fill_keys(array_keys($months), 0); foreach ($acc as $a) { $ym = substr((string) $a['created_at'], 0, 7); if (isset($newM[$ym]) && substr((string) $a['created_at'], 0, 10) <= $to) { $newM[$ym]++; } }
$cum = []; $run = $before; foreach ($newM as $v) { $run += $v; $cum[] = $run; }

$tiles = [
    ['Customer accounts', number_format($total), $never . ' never signed in', 'accounts.php'],
    ['Active accounts', number_format($active), 'used in the last ' . $win . ' days' . ($total ? ' · ' . round($active / $total * 100) . '%' : ''), 'accounts.php'],
    ['Inactive accounts', number_format($inactive), $blocked ? $blocked . ' blocked or closed' : 'not used in ' . $win . ' days', 'accounts.php'],
    ['New accounts', $new['today'] . ' · ' . $new['week'] . ' · ' . $new['month'], 'today · this week · this month'],
    ['New in the period', number_format($new['period']), ap_change($new['period'], $new['prev'])],
    ['Unresolved issues', number_format(count($open)), 'open or in progress', 'index.php'],
    ['Waiting for our reply', number_format($pending), 'pending requests', 'index.php'],
    ['Resolved in the period', number_format($resolvedP), $resRate === null ? '' : $resRate . '% of requests opened in the period'],
    ['Time to first reply', $fmtH($avg($replyHours)), 'average, requests in the period'],
    ['Time to resolve', $fmtH($avg($resHours)), 'average, resolved in the period'],
    ['Customers who used the portal', number_format(count($users)), ap_change(count($users), $actPrev), 'activity.php'],
    ['Actions in the portal', number_format(count($act)), count($users) ? round(count($act) / count($users), 1) . ' per customer' : ''],
];
$tOpen = ['title' => 'Unresolved requests (oldest first)', 'columns' => ['Request', 'Customer', 'Type', 'Subject', 'Status', 'Age', 'Waiting for'], 'num' => [false, false, false, false, false, true, false],
    'rows' => array_map(function ($r) use ($fmtH) { return [['#' . $r['id'], 'request.php?id=' . (int) $r['id']], $r['name'] ?: '—', $r['type'], $r['subject'], $r['status'], $fmtH((time() - strtotime($r['created_at'])) / 3600), $r['first_reply'] === null || (int) $r['last_from_customer'] === 1 ? 'Our reply' : 'The customer']; }, array_slice($open, 0, 30))];
$tType = ['title' => 'Service performance by type of request', 'columns' => ['Type', 'Opened', 'Still open', 'Resolved', 'Average time to resolve'], 'num' => [false, true, true, true, true],
    'rows' => array_map(function ($k, $t) use ($fmtH, $avg) { return [$k, $t['n'], $t['open'], $t['done'], $fmtH($avg($t['hours']))]; }, array_keys($byType), $byType)];
$tUse = ['title' => 'Most active customers in the period', 'columns' => ['Customer', 'Actions', 'Last used'], 'num' => [false, true, false],
    'rows' => array_map(function ($cid, $n) use ($names, $acc) { $l = ''; foreach ($acc as $a) { if ((int) $a['customer_id'] === $cid) { $l = max((string) $a['last_login_at'], (string) $a['last_act']); } } return [[$names[$cid] ?? ('Customer #' . $cid), '../customers/edit.php?id=' . $cid], $n, $l ? date('d M Y H:i', strtotime($l)) : '—']; }, array_keys(array_slice($perCust, 0, 15, true)), array_slice($perCust, 0, 15, true))];

$D = ['months' => array_values($months), 'new' => array_values($newM), 'cum' => $cum, 'op' => array_values($opM), 're' => array_values($reM),
    'act' => array_values($actM), 'users' => array_map('count', array_values($usersM)),
    'acts' => [array_slice(array_keys($byAct), 0, 10), array_slice(array_values($byAct), 0, 10)],
    'state' => [['Active', 'Inactive (signed in before)', 'Never signed in'], [$active, max(0, $inactive - $never), $never]],
    'type' => [array_keys($byType), array_map(function ($t) { return $t['n']; }, array_values($byType))]];

include '../../includes/header.php'; include '../../includes/sidebar.php';
portal_staff_tabs('analytics.php'); portal_staff_alerts();
echo '<div class="small text-muted mb-2">Who uses the portal, how quickly customers get answers, and what they use it for. Figures from the portal records; tiles open the records behind them.</div>';
ap_filters($per, ap_select('win', 'Active means used within', [30 => '30 days', 60 => '60 days', 90 => '90 days', 180 => '180 days'], (string) $win, '90 days'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('ptGrowth', 'Customer accounts', 'new by month and total accounts', 280); ?></div>
    <div class="col-lg-4"><?php an_chart_card('ptState', 'Active and inactive accounts', 'used in the last ' . $win . ' days', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('ptReq', 'Requests opened and resolved', 'by month', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('ptEng', 'Engagement', 'actions and customers using the portal, by month', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('ptActs', 'What customers use the portal for', 'top 10 actions in the period', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('ptType', 'Requests by type', 'opened in the period', 300); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tOpen); ?></div>
    <div class="col-lg-7"><?php ap_table($tType); ?></div>
    <div class="col-lg-5"><?php ap_table($tUse); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    if (typeof Chart !== 'undefined' && document.getElementById('ptGrowth')) {
        new Chart(document.getElementById('ptGrowth'), { data: { labels: D.months, datasets: [
            { type: 'bar', label: 'New accounts', data: D.new, backgroundColor: '#1E2FE0', borderRadius: 4, yAxisID: 'y' },
            { type: 'line', label: 'Total accounts', data: D.cum, borderColor: '#0FA968', backgroundColor: '#0FA968', tension: .25, yAxisID: 'y1' }] },
            options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } }, scales: { y: { beginAtZero: true, position: 'left', ticks: { precision: 0 } }, y1: { beginAtZero: true, position: 'right', grid: { drawOnChartArea: false }, ticks: { precision: 0 } } } } });
    }
    apDonut('ptState', D.state[0], D.state[1], 'n');
    apBar('ptReq', D.months, [['Opened', D.op, '#E8590C'], ['Resolved', D.re, '#0FA968']], 'n');
    apBar('ptEng', D.months, [['Actions', D.act, '#7C5CE0'], ['Customers', D.users, '#1E2FE0']], 'n');
    apHBar('ptActs', D.acts[0], D.acts[1], 'n', '#159AA8');
    apDonut('ptType', D.type[0], D.type[1], 'n');
})();
</script>
<?php include '../../includes/footer.php'; ?>