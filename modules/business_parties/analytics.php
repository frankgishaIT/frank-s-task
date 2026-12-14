<?php
/**
 * NEW FILE (spec 22): modules/business_parties/analytics.php — BUSINESS PARTIES ANALYTICS (Admin, Manager).
 *
 * The same figures as Receivables & Payables (includes/party_report_queries.php: expenses and income linked to a
 * business party, and payments of purchase orders to their supplier; approved = paid / received, pending = outstanding):
 *   business parties by type, total payables and receivables, outstanding of each, payables against receivables,
 *   payments and collections by month, the parties we pay and collect most from, and the oldest outstanding records.
 * Every figure is read from the records when the page opens; tables open each party's statement.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require '../../includes/report_helpers.php';
require '../../includes/party_report_queries.php';
require_once '../../includes/analytics_pages.php';
require_role(['Admin', 'Manager']);

$per = ap_period('12m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$typeF = in_array($_GET['ptype'] ?? '', ['Supplier', 'Payee', 'Partner', 'Tasker'], true) ? $_GET['ptype'] : '';
$rowsOf = function (string $kind, string $f, string $t) use ($conn, $typeF) {
    $r = party_report_build($conn, $kind, ['period' => 'custom', 'from' => $f, 'to' => $t]);
    $rows = $r['error'] ? [] : $r['rows'];
    return $typeF === '' ? $rows : array_values(array_filter($rows, function ($x) use ($typeF) { return $x['party_type'] === $typeF; }));
};
$pay = $rowsOf('payables', $from, $to); $rec = $rowsOf('receivables', $from, $to);
$payPrev = $rowsOf('payables', $pf, $pt); $recPrev = $rowsOf('receivables', $pf, $pt);
$payAll = $rowsOf('payables', '2000-01-01', date('Y-m-d')); $recAll = $rowsOf('receivables', '2000-01-01', date('Y-m-d'));   // outstanding: every open record, whatever its date
$sum = function ($rows, $k) { return array_sum(array_map(function ($r) use ($k) { return (float) $r[$k]; }, $rows)); };

$parties = an_rows($conn, "SELECT type, is_active, COUNT(*) n FROM business_parties GROUP BY type, is_active");
$byType = []; $nAll = 0; $nActive = 0;
foreach ($parties as $p) { $byType[$p['type']] = ($byType[$p['type']] ?? 0) + (int) $p['n']; $nAll += (int) $p['n']; if ((int) $p['is_active'] === 1) { $nActive += (int) $p['n']; } }
$months = an_months($from, $to);
$m = ['paid' => array_fill_keys(array_keys($months), 0.0)]; $m['payOpen'] = $m['paid']; $m['rec'] = $m['paid']; $m['recOpen'] = $m['paid'];
foreach ($pay as $r) { $ym = substr($r['transaction_date'], 0, 7); if (isset($m['paid'][$ym])) { $m['paid'][$ym] += $r['done']; $m['payOpen'][$ym] += $r['outstanding']; } }
foreach ($rec as $r) { $ym = substr($r['transaction_date'], 0, 7); if (isset($m['rec'][$ym])) { $m['rec'][$ym] += $r['done']; $m['recOpen'][$ym] += $r['outstanding']; } }
$per2 = function ($rows) { $o = []; foreach ($rows as $r) { $k = (int) $r['party_id']; if (!isset($o[$k])) { $o[$k] = ['name' => $r['party'], 'type' => $r['party_type'], 'n' => 0, 'amt' => 0.0, 'done' => 0.0, 'open' => 0.0, 'last' => '']; } $o[$k]['n']++; $o[$k]['amt'] += (float) $r['amount']; $o[$k]['done'] += $r['done']; $o[$k]['open'] += $r['outstanding']; $o[$k]['last'] = max($o[$k]['last'], $r['transaction_date']); } uasort($o, function ($a, $b) { return $b['amt'] <=> $a['amt']; }); return $o; };
$payBy = $per2($pay); $recBy = $per2($rec);
$openRows = array_merge(array_map(function ($r) { $r['k'] = 'Payable'; return $r; }, array_filter($payAll, function ($r) { return $r['outstanding'] > 0; })), array_map(function ($r) { $r['k'] = 'Receivable'; return $r; }, array_filter($recAll, function ($r) { return $r['outstanding'] > 0; })));
usort($openRows, function ($a, $b) { return strcmp($a['transaction_date'], $b['transaction_date']); });

$P = $sum($pay, 'amount'); $R = $sum($rec, 'amount'); $oP = $sum($payAll, 'outstanding'); $oR = $sum($recAll, 'outstanding');
$tiles = [
    ['Business parties', number_format($nAll), $nActive . ' active · ' . implode(' · ', array_map(function ($k, $v) { return $v . ' ' . strtolower($k) . ($v === 1 ? '' : 's'); }, array_keys($byType), $byType)), 'index.php'],
    ['Total payables', ap_money($P), ap_change($P, $sum($payPrev, 'amount')), 'reports.php?report=payables&period=custom&from=' . $from . '&to=' . $to],
    ['Paid', ap_money($sum($pay, 'done')), $P > 0 ? round($sum($pay, 'done') / $P * 100) . '% of payables in the period' : ''],
    ['Outstanding payables', ap_money($oP), count(array_filter($payAll, function ($r) { return $r['outstanding'] > 0; })) . ' record(s) pending approval', 'reports.php?report=payables&period=custom&from=2000-01-01&to=' . date('Y-m-d') . '&status=Pending+approval'],
    ['Total receivables', ap_money($R), ap_change($R, $sum($recPrev, 'amount')), 'reports.php?report=receivables&period=custom&from=' . $from . '&to=' . $to],
    ['Received', ap_money($sum($rec, 'done')), $R > 0 ? round($sum($rec, 'done') / $R * 100) . '% collected' : ''],
    ['Outstanding receivables', ap_money($oR), count(array_filter($recAll, function ($r) { return $r['outstanding'] > 0; })) . ' record(s) expected', 'reports.php?report=receivables&period=custom&from=2000-01-01&to=' . date('Y-m-d') . '&status=Expected'],
    ['Net position', ap_money($oR - $oP), $oR - $oP >= 0 ? 'more to collect than to pay' : 'more to pay than to collect'],
];
$stmt = function ($id, $kind) use ($from, $to) { return 'reports.php?report=' . $kind . '&period=custom&from=' . $from . '&to=' . $to . '&party_id=' . $id; };
$tPay = ['title' => 'Parties we pay most', 'columns' => ['Business party', 'Type', 'Records', 'Payable', 'Paid', 'Outstanding'], 'num' => [false, false, true, true, true, true],
    'rows' => array_map(function ($id, $p) use ($stmt) { return [[$p['name'], $stmt($id, 'payables')], $p['type'], $p['n'], number_format($p['amt'], 0), number_format($p['done'], 0), number_format($p['open'], 0)]; }, array_keys(array_slice($payBy, 0, 15, true)), array_slice($payBy, 0, 15, true))];
$tRec = ['title' => 'Parties we collect most from', 'columns' => ['Business party', 'Type', 'Records', 'Receivable', 'Received', 'Outstanding'], 'num' => [false, false, true, true, true, true],
    'rows' => array_map(function ($id, $p) use ($stmt) { return [[$p['name'], $stmt($id, 'receivables')], $p['type'], $p['n'], number_format($p['amt'], 0), number_format($p['done'], 0), number_format($p['open'], 0)]; }, array_keys(array_slice($recBy, 0, 15, true)), array_slice($recBy, 0, 15, true))];
$tOpen = ['title' => 'Outstanding records (oldest first)', 'columns' => ['Date', 'Kind', 'Business party', 'Purpose', 'Reference', 'Outstanding', 'Days'], 'num' => [false, false, false, false, false, true, true],
    'rows' => array_map(function ($r) { return [date('d M Y', strtotime($r['transaction_date'])), $r['k'], $r['party'], mb_strimwidth((string) $r['purpose'], 0, 50, '…'), $r['reference'], number_format($r['outstanding'], 0), (int) round((time() - strtotime($r['transaction_date'])) / 86400)]; }, array_slice($openRows, 0, 30))];
$D = ['months' => array_values($months), 'paid' => array_map('round', array_values($m['paid'])), 'payOpen' => array_map('round', array_values($m['payOpen'])), 'rec' => array_map('round', array_values($m['rec'])), 'recOpen' => array_map('round', array_values($m['recOpen'])),
    'cmp' => [['Payables', 'Receivables'], [round($sum($pay, 'done')), round($sum($rec, 'done'))], [round($sum($pay, 'outstanding')), round($sum($rec, 'outstanding'))]],
    'types' => [array_keys($byType), array_values($byType)]];

include '../../includes/header.php'; include '../../includes/sidebar.php';
ap_head('Business Parties Analytics', 'What we pay suppliers, payees and RM Taskers, what partners owe us, and what is still outstanding.', [['index.php', 'Business parties'], ['reports.php', 'Receivables & Payables']]);
ap_filters($per, ap_select('ptype', 'Party type', ['Supplier' => 'Suppliers', 'Payee' => 'Payees', 'Partner' => 'Partners', 'Tasker' => 'RM Taskers'], $typeF, 'All types'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('bpTrend', 'Payments and collections', 'by month: paid and received, and what is still outstanding', 290); ?></div>
    <div class="col-lg-4"><?php an_chart_card('bpCmp', 'Payables and receivables', 'in the period', 290); ?></div>
    <div class="col-lg-4"><?php an_chart_card('bpTypes', 'Business parties by type', 'all parties', 260); ?></div>
    <div class="col-lg-8"><?php ap_table($tOpen); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-lg-6"><?php ap_table($tPay); ?></div>
    <div class="col-lg-6"><?php ap_table($tRec); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apBar('bpTrend', D.months, [['Paid', D.paid, '#E24B4A'], ['Payables outstanding', D.payOpen, '#F4A3A2'], ['Received', D.rec, '#0FA968'], ['Receivables outstanding', D.recOpen, '#8FD9B6']], 'rwf');
    apBar('bpCmp', D.cmp[0], [['Paid / received', D.cmp[1], '#1E2FE0'], ['Outstanding', D.cmp[2], '#E8590C']], 'rwf', true);
    apDonut('bpTypes', D.types[0], D.types[1], 'n');
})();
</script>
<?php include '../../includes/footer.php'; ?>