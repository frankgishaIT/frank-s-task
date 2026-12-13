<?php
/**
 * NEW FILE (spec 21, Task 3): modules/fin_accounts/analytics.php — FINANCIAL ACCOUNTS ANALYTICS (permission fin_accounts.view).
 *
 * From the account entries (sales, expenses, payroll, Tasker payments… linked to an account, transfers, adjustments,
 * opening balances — the same figures as each account page):
 *   balance of every account at the end of each month, money in and out by account and by kind of entry,
 *   transfers between accounts and their fees, how much of each account belongs to which fund, and each account's
 *   opening, in, out and closing for the period.
 * Exports: Report PDF / PNG / JPG, PNG / JPG of each chart, Excel of each table (includes/export_kit.php).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/fund_helpers.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';
fa_require($conn, 'view');

$per = ap_period('6m'); [$from, $to] = $per;
$accs = []; foreach (fa_accounts($conn) as $a) { $accs[(int) $a['id']] = $a; }
$aid = (int) ($_GET['account'] ?? 0); if (!isset($accs[$aid])) { $aid = 0; }
$show = $aid ? [$aid => $accs[$aid]] : $accs;
$funds = []; foreach (funds_all($conn) as $f) { $funds[(int) $f['id']] = $f['name']; }
$funds[0] = 'Not allocated to a fund';

$months = an_months($from, $to);
$ends = []; foreach (array_keys($months) as $ym) { $e = date('Y-m-t', strtotime($ym . '-01')); $ends[$ym] = $e > $to ? $to : $e; }
$bal = []; foreach ($show as $id => $a) { $bal[$id] = []; }
foreach ($ends as $ym => $e) { $M = fa_matrix($conn, $e); foreach ($show as $id => $a) { $bal[$id][] = round(array_sum($M[$id] ?? [])); } }
$Mopen = fa_matrix($conn, date('Y-m-d', strtotime($from . ' -1 day'))); $Mnow = fa_matrix($conn, $to);

$sum = []; $byType = []; $inM = array_fill_keys(array_keys($months), 0.0); $outM = $inM; $fees = 0.0; $nTr = 0; $trAmt = 0.0; $entries = 0;
foreach ($show as $id => $a) {
    $sum[$id] = ['open' => array_sum($Mopen[$id] ?? []), 'in' => 0.0, 'out' => 0.0, 'close' => array_sum($Mnow[$id] ?? [])];
    foreach (fa_ledger($conn, $id, $from, $to) as $e) {
        if (($e['status'] ?? 'Posted') !== 'Posted' && $e['amount'] == 0.0) { continue; }
        if ($e['type'] === 'Opening balance') { continue; }
        $v = (float) $e['amount']; $entries++;
        $transfer = strpos($e['type'], 'Transfer ') === 0 && $e['type'] !== 'Transfer fee / bank charge';
        $sum[$id][$v >= 0 ? 'in' : 'out'] += abs($v);
        if ($transfer && !$aid) { if ($v < 0) { $nTr++; $trAmt += -$v; } continue; }      // between two accounts: not money in or out of the business
        $ym = substr($e['date'], 0, 7);
        if (isset($inM[$ym])) { if ($v >= 0) { $inM[$ym] += $v; } else { $outM[$ym] += -$v; } }
        $k = $e['type'] === 'Expense' && $e['category'] ? $e['category'] : $e['type'];
        if (!isset($byType[$k])) { $byType[$k] = ['in' => 0.0, 'out' => 0.0, 'n' => 0]; }
        $byType[$k][$v >= 0 ? 'in' : 'out'] += abs($v); $byType[$k]['n']++;
        if ($e['type'] === 'Transfer fee / bank charge') { $fees += abs($v); }
    }
}
uasort($byType, function ($a, $b) { return ($b['in'] + $b['out']) <=> ($a['in'] + $a['out']); });
$open = array_sum(array_column($sum, 'open')); $close = array_sum(array_column($sum, 'close'));
$totIn = array_sum($inM); $totOut = array_sum($outM);
// fund composition now
$comp = []; foreach ($show as $id => $a) { foreach (($Mnow[$id] ?? []) as $f => $v) { if (abs($v) >= 0.5) { $comp[$f][$id] = $v; } } }
$compSets = []; foreach ($comp as $f => $byAcc) { $compSets[] = [$funds[$f] ?? 'Fund #' . $f, array_map(function ($id) use ($byAcc) { return round($byAcc[$id] ?? 0); }, array_keys($show))]; }

$tiles = [
    ['Money in the accounts', ap_money($close), 'at ' . date('d M Y', strtotime($to)) . ($aid ? ' · ' . $accs[$aid]['name'] : '')],
    ['At the start of the period', ap_money($open), ''],
    ['Money in', ap_money($totIn), 'sales, income, capital…'],
    ['Money out', ap_money($totOut), 'expenses, payroll, Tasker payments…'],
    ['Net change', ap_money($close - $open), ''],
    ['Transfers between accounts', number_format($nTr), $nTr ? ap_money($trAmt) . ' moved' : ''],
    ['Transfer fees and bank charges', ap_money($fees), ''],
    ['Entries', number_format($entries), count($show) . ' account(s)'],
];
$tAcc = ['title' => 'Each account in the period', 'columns' => ['Account', 'Type', 'Opening', 'In', 'Out', 'Closing', 'Change'], 'num' => [false, false, true, true, true, true, true],
    'rows' => array_map(function ($id, $s) use ($accs) { return [$accs[$id]['name'] . ($accs[$id]['status'] !== 'Active' ? ' (' . $accs[$id]['status'] . ')' : ''), $accs[$id]['type'], number_format($s['open'], 0), number_format($s['in'], 0), number_format($s['out'], 0), number_format($s['close'], 0), number_format($s['close'] - $s['open'], 0)]; }, array_keys($sum), $sum),
    'foot' => ['Total', '', number_format($open, 0), number_format(array_sum(array_column($sum, 'in')), 0), number_format(array_sum(array_column($sum, 'out')), 0), number_format($close, 0), number_format($close - $open, 0)],
    'note' => $aid ? '' : 'In and Out of each account include transfers between accounts; the totals at the top leave them out.'];
$tType = ['title' => 'Money in and out by kind of entry', 'columns' => ['Kind', 'Entries', 'In', 'Out'], 'num' => [false, true, true, true],
    'rows' => array_map(function ($k, $t) { return [$k, $t['n'], number_format($t['in'], 0), number_format($t['out'], 0)]; }, array_keys($byType), $byType)];
$tComp = ['title' => 'Whose money is in each account (by fund)', 'columns' => array_merge(['Fund'], array_map(function ($a) { return $a['name']; }, array_values($show)), ['Total']), 'num' => array_merge([false], array_fill(0, count($show) + 1, true)),
    'rows' => array_map(function ($f, $byAcc) use ($funds, $show) { return array_merge([$funds[$f] ?? 'Fund #' . $f], array_map(function ($id) use ($byAcc) { return number_format($byAcc[$id] ?? 0, 0); }, array_keys($show)), [number_format(array_sum($byAcc), 0)]); }, array_keys($comp), $comp)];

$D = ['months' => array_values($months), 'bal' => array_map(function ($id) use ($bal, $accs) { return [$accs[$id]['name'], $bal[$id]]; }, array_keys($bal)),
    'in' => array_map('round', array_values($inM)), 'out' => array_map('round', array_values($outM)),
    'accs' => array_map(function ($a) { return $a['name']; }, array_values($show)), 'comp' => $compSets,
    'type' => [array_slice(array_keys($byType), 0, 10), array_map(function ($t) { return round($t['in'] + $t['out']); }, array_slice(array_values($byType), 0, 10))]];

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fa_tabs($conn, 'analytics.php', 'Financial Accounts Analytics');
ap_filters($per, ap_select('account', 'Account', array_map(function ($a) { return $a['name']; }, $accs), $aid ? (string) $aid : '', 'All accounts'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('faBal', 'Balance of each account', 'at the end of every month', 300); ?></div>
    <div class="col-lg-4"><?php an_chart_card('faType', 'Biggest kinds of entry', 'in + out, top 10', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('faIO', 'Money in and out by month', 'transfers between accounts left out', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('faComp', 'Whose money is in each account', 'by fund, at the end of the period', 280); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tAcc); ?></div>
    <div class="col-lg-5"><?php ap_table($tType); ?></div>
    <div class="col-lg-7"><?php ap_table($tComp); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apLine('faBal', D.months, D.bal, 'rwf-signed');
    apHBar('faType', D.type[0], D.type[1], 'rwf', '#7C5CE0');
    apBar('faIO', D.months, [['In', D.in, '#0FA968'], ['Out', D.out, '#E24B4A']], 'rwf');
    apBar('faComp', D.accs, D.comp, 'rwf', true);
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>