<?php
/**
 * NEW FILE (spec 21, Task 3): modules/market/analytics.php — RM MARKET INSIGHTS ANALYTICS (permission market.reports).
 *
 * From the customer requests, opportunities, decisions and capability gaps:
 *   requests by month (products and services), by source, urgency and outcome; the most requested items; how many
 *   customers asked; opportunities by status (from New to Launched), decisions taken (approved, rejected, deferred…),
 *   capability gaps by type; launched items: estimated against actual gross profit (Implementation & results).
 *   Compared with the previous period of the same length.
 * Exports: Report PDF / PNG / JPG, PNG / JPG of each chart, Excel of each table (includes/export_kit.php).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';
mi_require($conn, 'reports');

$per = ap_period('6m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$kind = in_array($_GET['kind'] ?? '', ['product', 'service'], true) ? $_GET['kind'] : '';
$kw = $kind !== '' ? " AND r.kind = '" . $kind . "'" : '';
$reqs = an_rows($conn, "SELECT r.*, SUBSTR(r.requested_at, 1, 7) AS ym, o.name AS oname, o.status AS ostatus FROM mi_requests r LEFT JOIN mi_opportunities o ON o.id = r.opportunity_id
    WHERE SUBSTR(r.requested_at, 1, 10) BETWEEN ? AND ?$kw ORDER BY r.requested_at", 'ss', [$from, $to]);
$prevN = (int) (an_rows($conn, "SELECT COUNT(*) n FROM mi_requests r WHERE SUBSTR(r.requested_at, 1, 10) BETWEEN ? AND ?$kw", 'ss', [$pf, $pt])[0]['n'] ?? 0);
$months = an_months($from, $to);
$byM = ['Products' => array_fill_keys(array_keys($months), 0), 'Services' => array_fill_keys(array_keys($months), 0)];
$src = []; $urg = []; $out = []; $items = []; $cust = []; $qty = 0.0; $value = 0.0; $ready = 0;
foreach ($reqs as $r) {
    $svc = $r['kind'] === 'service';
    if (isset($byM['Products'][$r['ym']])) { $byM[$svc ? 'Services' : 'Products'][$r['ym']]++; }
    $src[$r['source'] ?: 'Other'] = ($src[$r['source'] ?: 'Other'] ?? 0) + 1;
    $urg[$r['urgency'] ?: 'Normal'] = ($urg[$r['urgency'] ?: 'Normal'] ?? 0) + 1;
    $out[$r['outcome'] ?: '—'] = ($out[$r['outcome'] ?: '—'] ?? 0) + 1;
    $k = $r['oname'] ?: 'Not linked';
    if (!isset($items[$k])) { $items[$k] = ['kind' => $svc ? 'Service' : 'Product', 'n' => 0, 'qty' => 0.0, 'c' => [], 'status' => (string) $r['ostatus'], 'id' => (int) $r['opportunity_id']]; }
    $items[$k]['n']++; $items[$k]['qty'] += (float) $r['quantity'];
    $ck = $r['customer_id'] ? 'c' . $r['customer_id'] : 'w' . strtolower(trim((string) $r['walkin_phone'] ?: (string) $r['walkin_name'] ?: (string) $r['id']));
    $cust[$ck] = true; $items[$k]['c'][$ck] = true;
    $qty += (float) $r['quantity']; $value += (float) $r['quantity'] * (float) $r['expected_price'];
    if (!empty($r['ready_to_buy'])) { $ready++; }
}
uasort($items, function ($a, $b) { return [$b['n'], count($b['c'])] <=> [$a['n'], count($a['c'])]; });
arsort($src); arsort($out); arsort($urg);
$opps = an_rows($conn, "SELECT status, kind, COUNT(*) n FROM mi_opportunities WHERE merged_into IS NULL" . ($kind !== '' ? " AND kind = '$kind'" : '') . ' GROUP BY status, kind');
$stat = array_fill_keys(MI_STATUSES, 0); foreach ($opps as $o) { $stat[$o['status']] = ($stat[$o['status']] ?? 0) + (int) $o['n']; }
$dec = []; foreach (an_rows($conn, "SELECT d.action, COUNT(*) n FROM mi_decisions d JOIN mi_opportunities o ON o.id = d.opportunity_id WHERE SUBSTR(d.created_at, 1, 10) BETWEEN ? AND ?" . ($kind !== '' ? " AND o.kind = '$kind'" : '') . ' GROUP BY d.action', 'ss', [$from, $to]) as $d) { $dec[$d['action']] = (int) $d['n']; }
arsort($dec);
$gaps = []; foreach (an_rows($conn, "SELECT gap_type, status, COUNT(*) n FROM mi_gaps GROUP BY gap_type, status") as $g) { $t = MI_GAP_TYPES[$g['gap_type']] ?? $g['gap_type']; $gaps[$t] = ($gaps[$t] ?? 0) + ($g['status'] === 'Open' ? (int) $g['n'] : 0); }
$launched = an_rows($conn, "SELECT * FROM mi_opportunities WHERE status IN ('Launched/Active', 'Completed') AND merged_into IS NULL" . ($kind !== '' ? " AND kind = '$kind'" : '') . ' ORDER BY launched_at DESC LIMIT 15');
$res = [];
foreach ($launched as $o) { $p = mi_performance($conn, $o); $res[] = [$o['name'], $p ? (float) $p['exp_gp'] : null, $p ? (float) $p['gross_profit'] : null]; }   // same figures as Implementation & results

$tiles = [
    ['Customer requests', number_format(count($reqs)), ap_change(count($reqs), $prevN)],
    ['Customers who asked', number_format(count($cust)), ''],
    ['Products / services asked for', number_format(count($items)), ''],
    ['Ready to buy', number_format($ready), count($reqs) ? round($ready / count($reqs) * 100) . '% of requests' : ''],
    ['Value customers would pay', ap_money($value), 'quantity × expected price; not sales'],
    ['Opportunities open', number_format(array_sum(array_intersect_key($stat, array_flip(['New', 'Under Review', 'More Information Required', 'Recommended'])))), 'waiting for a decision'],
    ['Approved / in implementation', number_format($stat['Approved'] + $stat['In Implementation']), ''],
    ['Launched', number_format($stat['Launched/Active'] + $stat['Completed']), 'now in RM Offerings'],
];
$tItems = ['title' => 'Most requested', 'columns' => ['Product / service', 'Type', 'Requests', 'Customers', 'Quantity', 'Status'], 'num' => [false, false, true, true, true, false],
    'rows' => array_map(function ($k, $i) { return [$k, $i['kind'], $i['n'], count($i['c']), number_format($i['qty'], 2), $i['status'] ?: '—']; }, array_keys(array_slice($items, 0, 25, true)), array_slice($items, 0, 25, true))];
$tOut = ['title' => 'What happened to the customers', 'columns' => ['Outcome', 'Requests', 'Share'], 'num' => [false, true, true],
    'rows' => array_map(function ($k, $n) use ($reqs) { return [$k, $n, count($reqs) ? round($n / count($reqs) * 100, 1) . '%' : '—']; }, array_keys($out), $out)];
$tRes = ['title' => 'Launched: estimated against actual gross profit', 'columns' => ['Product / service', 'Estimated', 'Actual', 'Accuracy'], 'num' => [false, true, true, true],
    'rows' => array_map(function ($r) { return [$r[0], $r[1] === null ? '—' : number_format($r[1], 0), $r[2] === null ? '—' : number_format($r[2], 0), $r[1] ? round($r[2] / $r[1] * 100) . '%' : '—']; }, $res),
    'note' => 'Details on each item\'s Implementation & results page.'];

$D = ['months' => array_values($months), 'p' => array_values($byM['Products']), 's' => array_values($byM['Services']),
    'src' => [array_keys($src), array_values($src)], 'out' => [array_keys($out), array_values($out)], 'urg' => [array_keys($urg), array_values($urg)],
    'top' => [array_slice(array_keys($items), 0, 10), array_map(function ($i) { return $i['n']; }, array_slice(array_values($items), 0, 10))],
    'stat' => [array_keys(array_filter($stat)), array_values(array_filter($stat))], 'dec' => [array_keys($dec), array_values($dec)],
    'gaps' => [array_keys($gaps), array_values($gaps)]];

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
mi_tabs($conn, 'analytics.php', 'Market Insights Analytics');
ap_filters($per, ap_select('kind', 'Requests for', ['product' => 'Products', 'service' => 'Services'], $kind, 'Products and services'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('maMonth', 'Customer requests by month', 'products and services', 280); ?></div>
    <div class="col-lg-4"><?php an_chart_card('maSrc', 'How requests came', 'source', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('maTop', 'Most requested', 'top 10, number of requests', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('maOut', 'What happened to the customers', 'outcome of the requests', 300); ?></div>
    <div class="col-lg-4"><?php an_chart_card('maStat', 'Opportunities by status', 'all open records now', 280); ?></div>
    <div class="col-lg-4"><?php an_chart_card('maDec', 'Decisions taken', 'in the period', 280); ?></div>
    <div class="col-lg-4"><?php an_chart_card('maGap', 'Open capability gaps', 'by type', 280); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-lg-7"><?php ap_table($tItems); ?></div>
    <div class="col-lg-5"><?php ap_table($tOut); ?></div>
    <div class="col-12"><?php ap_table($tRes); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apBar('maMonth', D.months, [['Products', D.p, '#1E2FE0'], ['Services', D.s, '#7C5CE0']], 'n', true);
    apDonut('maSrc', D.src[0], D.src[1], 'n');
    apHBar('maTop', D.top[0], D.top[1], 'n', '#1E2FE0');
    apHBar('maOut', D.out[0], D.out[1], 'n', '#159AA8');
    apHBar('maStat', D.stat[0], D.stat[1], 'n', '#0B1A8C');
    apDonut('maDec', D.dec[0], D.dec[1], 'n');
    apHBar('maGap', D.gaps[0], D.gaps[1], 'n', '#E8590C');
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>