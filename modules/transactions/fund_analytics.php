<?php
/**
 * NEW FILE (spec 21, Task 3): modules/transactions/fund_analytics.php — FUNDS MANAGEMENT ANALYTICS (Admin, Manager).
 *
 * From the fund ledger (fund_movements, every allocation, capital inflow, expense, transfer and reversal):
 *   balance of each fund at the end of every month, money in and out by month, where the money came from and what it
 *   was spent on (by source), each fund's opening, in, out and closing for the period, the largest payments out.
 *   A reversal is shown in the month it was made, so history is never rewritten. Compared with the previous period.
 * Exports: Report PDF / PNG / JPG, PNG / JPG of each chart, Excel of each table (includes/export_kit.php).
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/fund_helpers.php';
require_once '../../includes/analytics_pages.php';
require_role(['Admin', 'Manager']);

$per = ap_period('6m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$funds = []; foreach (funds_all($conn) as $f) { $funds[(int) $f['id']] = $f; }
$fid = (int) ($_GET['fund'] ?? 0); if (!isset($funds[$fid])) { $fid = 0; }
$fw = $fid ? ' AND fund_id = ' . $fid : '';
$day = 'SUBSTR(created_at, 1, 10)';
$signed = "CASE WHEN direction = 'IN' THEN amount ELSE -amount END";

$opening = []; foreach (an_rows($conn, "SELECT fund_id, SUM($signed) v FROM fund_movements WHERE $day < ?$fw GROUP BY fund_id", 's', [$from]) as $r) { $opening[(int) $r['fund_id']] = (float) $r['v']; }
$mv = an_rows($conn, "SELECT id, fund_id, movement_type, direction, amount, source_type, description, ref_type, $day AS d, SUBSTR(created_at, 1, 7) AS ym FROM fund_movements WHERE $day BETWEEN ? AND ?$fw ORDER BY created_at, id", 'ss', [$from, $to]);
$prevIO = an_rows($conn, "SELECT direction, SUM(amount) v FROM fund_movements WHERE $day BETWEEN ? AND ?$fw AND movement_type NOT IN ('TRANSFER_IN', 'TRANSFER_OUT') GROUP BY direction", 'ss', [$pf, $pt]);
$pIn = 0.0; $pOut = 0.0; foreach ($prevIO as $r) { if ($r['direction'] === 'IN') { $pIn = (float) $r['v']; } else { $pOut = (float) $r['v']; } }

$months = an_months($from, $to);
$show = $fid ? [$fid => $funds[$fid]] : $funds;
$inM = array_fill_keys(array_keys($months), 0.0); $outM = $inM; $netByFund = [];
$sum = []; foreach ($show as $id => $f) { $sum[$id] = ['open' => $opening[$id] ?? 0.0, 'in' => 0.0, 'out' => 0.0]; $netByFund[$id] = array_fill_keys(array_keys($months), 0.0); }
$src = []; $use = []; $big = []; $types = [];
$label = function ($m) {
    $t = ['ALLOCATION' => 'Profit allocation', 'CAPITAL_INFLOW' => 'Capital put in / recovered', 'EXPENSE' => 'Expense', 'REVERSAL' => 'Reversal', 'STOCK_OUT' => 'Stock bought', 'TRANSFER_IN' => 'Transfer between funds', 'TRANSFER_OUT' => 'Transfer between funds'][$m['movement_type']] ?? ucfirst(strtolower($m['movement_type']));
    $s = trim((string) $m['source_type']);
    return $s !== '' ? $s : $t;
};
foreach ($mv as $m) {
    $id = (int) $m['fund_id']; if (!isset($sum[$id])) { continue; }
    $a = (float) $m['amount']; $in = $m['direction'] === 'IN';
    $sum[$id][$in ? 'in' : 'out'] += $a;
    if (isset($inM[$m['ym']])) { $netByFund[$id][$m['ym']] += $in ? $a : -$a; }
    $internal = in_array($m['movement_type'], ['TRANSFER_IN', 'TRANSFER_OUT'], true) && !$fid;   // a transfer between two funds is not money in or out of the business
    if (!$internal && isset($inM[$m['ym']])) { if ($in) { $inM[$m['ym']] += $a; } else { $outM[$m['ym']] += $a; } }
    if ($internal) { continue; }
    $k = $label($m);
    if ($in) { $src[$k] = ($src[$k] ?? 0) + $a; } else { $use[$k] = ($use[$k] ?? 0) + $a; $big[] = $m; }
    $types[$m['movement_type']] = ($types[$m['movement_type']] ?? 0) + ($in ? $a : -$a);
}
arsort($src); arsort($use);
usort($big, function ($a, $b) { return (float) $b['amount'] <=> (float) $a['amount']; }); $big = array_slice($big, 0, 15);
// balances at each month end
$bal = []; foreach ($show as $id => $f) { $run = $sum[$id]['open']; $bal[$id] = []; foreach (array_keys($months) as $ym) { $run += $netByFund[$id][$ym]; $bal[$id][] = round($run); } }
$totIn = array_sum($inM); $totOut = array_sum($outM);
$openAll = array_sum(array_column($sum, 'open')); $closeAll = $openAll + array_sum(array_map(function ($s) { return $s['in'] - $s['out']; }, $sum));

$tiles = [
    ['Money in the funds now', ap_money($closeAll), $fid ? $funds[$fid]['name'] : 'all funds, at ' . date('d M Y', strtotime($to))],
    ['At the start of the period', ap_money($openAll), ''],
    ['Money in', ap_money($totIn), ap_change($totIn, $pIn)],
    ['Money out', ap_money($totOut), ap_change($totOut, $pOut)],
    ['Net change', ap_money($totIn - $totOut), $openAll != 0.0 ? round(($closeAll - $openAll) / abs($openAll) * 100, 1) . '% of the opening' : ''],
    ['Profit allocated', ap_money(($types['ALLOCATION'] ?? 0)), 'shared by the allocation rules'],
    ['Entries', number_format(count($mv)), 'movements in the ledger'],
];
$tFund = ['title' => 'Each fund in the period', 'columns' => ['Fund', 'Share of profit', 'Opening', 'In', 'Out', 'Closing', 'Change'], 'num' => [false, true, true, true, true, true, true],
    'rows' => array_map(function ($id, $s) use ($funds) { $c = $s['open'] + $s['in'] - $s['out']; return [$funds[$id]['name'], rtrim(rtrim(number_format((float) $funds[$id]['allocation_percent'], 2), '0'), '.') . '%', number_format($s['open'], 0), number_format($s['in'], 0), number_format($s['out'], 0), number_format($c, 0), number_format($c - $s['open'], 0)]; }, array_keys($sum), $sum),
    'foot' => ['Total', '', number_format($openAll, 0), number_format(array_sum(array_column($sum, 'in')), 0), number_format(array_sum(array_column($sum, 'out')), 0), number_format($closeAll, 0), number_format($closeAll - $openAll, 0)],
    'note' => $fid ? '' : 'In and Out of each fund include transfers between funds; the totals at the top leave them out.'];
$tMonth = ['title' => 'Money in and out by month', 'columns' => ['Month', 'In', 'Out', 'Net', 'Balance at month end'], 'num' => [false, true, true, true, true],
    'rows' => array_map(function ($ym, $l) use ($inM, $outM, $bal, $months) { $i = array_search($ym, array_keys($months), true); return [$l, number_format($inM[$ym], 0), number_format($outM[$ym], 0), number_format($inM[$ym] - $outM[$ym], 0), number_format(array_sum(array_map(function ($b) use ($i) { return $b[$i]; }, $bal)), 0)]; }, array_keys($months), array_values($months))];
$tBig = ['title' => 'Largest payments out', 'columns' => ['Date', 'Fund', 'What', 'Amount'], 'num' => [false, false, false, true],
    'rows' => array_map(function ($m) use ($funds, $label) { return [date('d M Y', strtotime($m['d'])), $funds[(int) $m['fund_id']]['name'] ?? '#' . $m['fund_id'], trim($label($m) . ($m['description'] ? ' — ' . $m['description'] : '')), number_format((float) $m['amount'], 0)]; }, $big)];

$D = ['months' => array_values($months), 'in' => array_map('round', array_values($inM)), 'out' => array_map('round', array_values($outM)),
    'bal' => array_map(function ($id) use ($bal, $funds) { return [$funds[$id]['name'], $bal[$id]]; }, array_keys($bal)),
    'now' => [array_map(function ($id) use ($funds) { return $funds[$id]['name']; }, array_keys($sum)), array_map(function ($s) { return round($s['open'] + $s['in'] - $s['out']); }, array_values($sum))],
    'src' => [array_slice(array_keys($src), 0, 10), array_map('round', array_slice(array_values($src), 0, 10))],
    'use' => [array_slice(array_keys($use), 0, 10), array_map('round', array_slice(array_values($use), 0, 10))]];

include '../../includes/header.php';
include '../../includes/sidebar.php';
ap_head('Funds Analytics', 'Where the money in the five funds came from, where it went, and how each balance moved.', [['index.php', 'Transactions & funds'], ['fund_reports.php', 'Fund reports']]);
ap_filters($per, ap_select('fund', 'Fund', array_map(function ($f) { return $f['name']; }, $funds), $fid ? (string) $fid : '', 'All funds'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('fdBal', 'Balance of each fund', 'at the end of every month', 300); ?></div>
    <div class="col-lg-4"><?php an_chart_card('fdNow', 'Money in each fund', 'at the end of the period', 300); ?></div>
    <div class="col-12"><?php an_chart_card('fdIO', 'Money in and out by month', 'transfers between funds left out', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('fdSrc', 'Where the money came from', 'top 10 sources', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('fdUse', 'What the money was used for', 'top 10 uses', 300); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tFund); ?></div>
    <div class="col-lg-5"><?php ap_table($tMonth); ?></div>
    <div class="col-lg-7"><?php ap_table($tBig); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apLine('fdBal', D.months, D.bal, 'rwf-signed');
    apHBar('fdNow', D.now[0], D.now[1], 'rwf', '#1E2FE0');
    apBar('fdIO', D.months, [['In', D.in, '#0FA968'], ['Out', D.out, '#E24B4A']], 'rwf');
    apHBar('fdSrc', D.src[0], D.src[1], 'rwf', '#0FA968');
    apHBar('fdUse', D.use[0], D.use[1], 'rwf', '#E24B4A');
})();
</script>
<?php include '../../includes/footer.php'; ?>