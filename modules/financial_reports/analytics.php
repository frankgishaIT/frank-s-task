<?php
/**
 * NEW FILE (spec 21, Task 3): modules/financial_reports/analytics.php — FINANCIAL ANALYTICS (Admin, Manager).
 *
 * Trends of the financial statements, month by month, with the same calculations as Financial Reports
 * (fin_pnl for the Income Statement and Expense Analysis, fin_position for the Balance Sheet and Financial Position):
 *   revenue, cost of sales, gross profit, operating expenses (by category, RM Tasker payments included), other income
 *   (late payment charges apart) and net profit by month, with gross and net margins;
 *   assets, liabilities and equity at every month end; cash, receivables and stock; current ratio.
 * Exports: Report PDF / PNG / JPG, PNG / JPG of each chart, Excel of each table (includes/export_kit.php).
 */
require '../../config/db.php';
require '../../includes/report_helpers.php';
require_once '../../includes/asset_helpers.php';
require_once '../../includes/financial_report_queries.php';
require_once '../../includes/analytics_pages.php';
require_role(['Admin', 'Manager']);
asset_run_depreciation_catchup_all($conn);                // as Financial Reports: depreciation up to today first

$per = ap_period('6m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$months = an_months($from, $to);
$P = []; $B = [];
foreach (array_keys($months) as $ym) {
    $s = max($from, $ym . '-01'); $e = min($to, date('Y-m-t', strtotime($ym . '-01')));
    $P[$ym] = fin_pnl($conn, $s, $e);
    $B[$ym] = fin_position($conn, $e);
}
$all = fin_pnl($conn, $from, $to); $prev = fin_pnl($conn, $pf, $pt); $now = end($B);
$col = function ($k) use ($P) { return array_map(function ($p) use ($k) { return round((float) $p[$k]); }, array_values($P)); };
$pct = function ($a, $b) { return $b != 0.0 ? round($a / $b * 100, 1) : null; };

// expense categories by month (largest 8, the rest together)
$cats = []; foreach ($all['opex'] as $k => $v) { if (abs((float) $v) >= 0.5) { $cats[$k] = (float) $v; } } arsort($cats);
$top = array_slice(array_keys($cats), 0, 8);
$exSets = []; foreach ($top as $k) { $exSets[] = [$k, array_map(function ($p) use ($k) { return round((float) ($p['opex'][$k] ?? 0)); }, array_values($P))]; }
if (count($cats) > 8) { $exSets[] = ['Other expenses', array_map(function ($p) use ($top) { $o = 0.0; foreach ($p['opex'] as $k => $v) { if (!in_array($k, $top, true)) { $o += (float) $v; } } return round($o); }, array_values($P))]; }
$other = []; foreach ($all['other_income'] as $k => $v) { if (abs((float) $v) >= 0.5) { $other[$k] = (float) $v; } } arsort($other);

$tiles = [
    ['Revenue', ap_money($all['revenue']), ap_change((float) $all['revenue'], (float) $prev['revenue'])],
    ['Gross profit', ap_money($all['gross']), ($pct((float) $all['gross'], (float) $all['revenue']) ?? '—') . '% gross margin'],
    ['Operating expenses', ap_money($all['opex_total']), ap_change((float) $all['opex_total'], (float) $prev['opex_total'])],
    ['Net profit', ap_money($all['net']), ($pct((float) $all['net'], (float) $all['revenue']) ?? '—') . '% net margin · ' . ap_change((float) $all['net'], (float) $prev['net'])],
    ['Other income', ap_money($all['other_total']), 'late payment charges included, apart'],
    ['Total assets', ap_money($now['total_assets']), 'at ' . date('d M Y', strtotime($to))],
    ['Total liabilities', ap_money($now['total_liabilities']), ''],
    ['Equity (net worth)', ap_money($now['net_assets']), ''],
    ['Cash and bank', ap_money($now['cash']), ''],
    ['Current ratio', $now['current_liabilities'] > 0 ? round($now['current_assets'] / $now['current_liabilities'], 2) . ' : 1' : '—', 'current assets / current liabilities'],
];
$money = function ($v) { return number_format((float) $v, 0); };
$tPnl = ['title' => 'Income Statement by month', 'columns' => array_merge(['Line'], array_values($months), ['Total']), 'num' => array_merge([false], array_fill(0, count($months) + 1, true)),
    'rows' => [], 'note' => 'Same rules as Financial Reports › Income Statement. Operating expenses include RM Tasker payments, bonuses and bank charges posted automatically.'];
foreach ([['Revenue', 'revenue'], ['Cost of sales', 'cos'], ['Gross profit', 'gross'], ['Operating expenses', 'opex_total'], ['Other income', 'other_total'], ['Finance costs', 'interest'], ['Net profit', 'net']] as [$l, $k]) {
    $tPnl['rows'][] = array_merge([$l], array_map($money, $col($k)), [$money($all[$k])]);
}
$tPnl['rows'][] = array_merge(['Gross margin'], array_map(function ($p) use ($pct) { $v = $pct((float) $p['gross'], (float) $p['revenue']); return $v === null ? '—' : $v . '%'; }, array_values($P)), [($pct((float) $all['gross'], (float) $all['revenue']) ?? '—') . '%']);
$tPnl['rows'][] = array_merge(['Net margin'], array_map(function ($p) use ($pct) { $v = $pct((float) $p['net'], (float) $p['revenue']); return $v === null ? '—' : $v . '%'; }, array_values($P)), [($pct((float) $all['net'], (float) $all['revenue']) ?? '—') . '%']);
$tExp = ['title' => 'Operating expenses by category', 'columns' => ['Category', 'Amount', 'Share', 'Previous period', 'Change'], 'num' => [false, true, true, true, true],
    'rows' => array_map(function ($k, $v) use ($all, $prev) { $p = (float) ($prev['opex'][$k] ?? 0); return [$k, number_format($v, 0), $all['opex_total'] > 0 ? round($v / $all['opex_total'] * 100, 1) . '%' : '—', number_format($p, 0), $p != 0.0 ? (($v - $p) / abs($p) * 100 > 0 ? '+' : '') . round(($v - $p) / abs($p) * 100, 1) . '%' : '—']; }, array_keys($cats), $cats),
    'foot' => ['Total', number_format((float) $all['opex_total'], 0), '100%', number_format((float) $prev['opex_total'], 0), ap_change((float) $all['opex_total'], (float) $prev['opex_total'])]];
$tOther = ['title' => 'Other income', 'columns' => ['Line', 'Amount'], 'num' => [false, true], 'rows' => array_map(function ($k, $v) { return [$k, number_format($v, 0)]; }, array_keys($other), $other)];
$tBs = ['title' => 'Balance Sheet at each month end', 'columns' => array_merge(['Line'], array_values($months)), 'num' => array_merge([false], array_fill(0, count($months), true)), 'rows' => []];
foreach ([['Cash and bank', 'cash'], ['Receivables (customers)', 'receivables'], ['Stock', 'inventory'], ['Customer loans', 'customer_loans'], ['Fixed assets', 'fixed_assets'], ['Total assets', 'total_assets'], ['Total liabilities', 'total_liabilities'], ['Equity (net worth)', 'net_assets']] as [$l, $k]) {
    $tBs['rows'][] = array_merge([$l], array_map(function ($b) use ($k, $money) { return $money($b[$k] ?? 0); }, array_values($B)));
}
$bcol = function ($k) use ($B) { return array_map(function ($b) use ($k) { return round((float) ($b[$k] ?? 0)); }, array_values($B)); };

$D = ['months' => array_values($months), 'rev' => $col('revenue'), 'cos' => $col('cos'), 'gross' => $col('gross'), 'opex' => $col('opex_total'), 'net' => $col('net'),
    'gm' => array_map(function ($p) use ($pct) { return $pct((float) $p['gross'], (float) $p['revenue']) ?? 0; }, array_values($P)),
    'nm' => array_map(function ($p) use ($pct) { return $pct((float) $p['net'], (float) $p['revenue']) ?? 0; }, array_values($P)),
    'ex' => $exSets, 'cats' => [array_keys($cats), array_map('round', array_values($cats))],
    'assets' => $bcol('total_assets'), 'liab' => $bcol('total_liabilities'), 'equity' => $bcol('net_assets'),
    'cash' => $bcol('cash'), 'recv' => $bcol('receivables'), 'stock' => $bcol('inventory'),
    'mix' => [['Product sales', 'Service sales'], [round((float) $all['product_revenue']), round((float) $all['service_revenue'])]]];

include '../../includes/header.php';
include '../../includes/sidebar.php';
ap_head('Financial Analytics', 'Income Statement, Expense Analysis and Balance Sheet month by month, from the same figures as Financial Reports.', [['index.php', 'Financial Reports'], ['../transactions/fund_analytics.php', 'Funds analytics'], ['../fin_accounts/analytics.php', 'Accounts analytics']]);
ap_filters($per);
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('fiPnl', 'Revenue, costs and net profit', 'by month', 300); ?></div>
    <div class="col-lg-4"><?php an_chart_card('fiMix', 'Revenue mix', 'products and services', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('fiMargin', 'Gross and net margin', '% of revenue, by month', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('fiExM', 'Operating expenses by month', 'largest categories', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('fiCats', 'Operating expenses by category', 'whole period', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('fiBs', 'Assets, liabilities and equity', 'at each month end', 300); ?></div>
    <div class="col-12"><?php an_chart_card('fiLiq', 'Cash, receivables and stock', 'at each month end', 260); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tPnl); ?></div>
    <div class="col-lg-7"><?php ap_table($tExp); ?></div>
    <div class="col-lg-5"><?php ap_table($tOther); ?></div>
    <div class="col-12"><?php ap_table($tBs); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apBar('fiPnl', D.months, [['Revenue', D.rev, '#1E2FE0'], ['Cost of sales', D.cos, '#5B6275'], ['Operating expenses', D.opex, '#E24B4A'], ['Net profit', D.net, '#0FA968']], 'rwf');
    apDonut('fiMix', D.mix[0], D.mix[1], 'rwf');
    apLine('fiMargin', D.months, [['Gross margin', D.gm, '#1E2FE0'], ['Net margin', D.nm, '#0FA968']], 'pct');
    apBar('fiExM', D.months, D.ex, 'rwf', true);
    apHBar('fiCats', D.cats[0], D.cats[1], 'rwf', '#E24B4A');
    apLine('fiBs', D.months, [['Total assets', D.assets, '#1E2FE0'], ['Total liabilities', D.liab, '#E24B4A'], ['Equity', D.equity, '#0FA968']], 'rwf');
    apLine('fiLiq', D.months, [['Cash and bank', D.cash, '#1E2FE0'], ['Receivables', D.recv, '#7C5CE0'], ['Stock', D.stock, '#159AA8']], 'rwf');
})();
</script>
<?php include '../../includes/footer.php'; ?>