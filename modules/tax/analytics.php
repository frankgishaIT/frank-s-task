<?php
/**
 * NEW FILE (spec 22): modules/tax/analytics.php — TAX INTELLIGENCE ANALYTICS (permission tax.view).
 *
 * From the tax obligations (one per tax and period), their declarations (filed), assessments, payments and credits,
 * with the same state rules as Obligations & payments (tax_figures): Paid, Overdue, To file, Filed (unpaid),
 * Current period, Nil (filed). Amounts are the assessed amount when the declaration was assessed, otherwise the
 * system estimate — each figure says which. Nothing is invented: an obligation with no estimate counts as 0.
 *   Tax records, declarations completed / pending / overdue, liabilities, paid, outstanding, money set aside;
 *   by month of the due date, by state and by tax; filing and payment activity; the obligations needing action.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';
tx_require($conn, 'view');

$per = ap_period('12m'); [$from, $to] = $per;
$taxF = (int) ($_GET['tax'] ?? 0);
$types = []; foreach (tax_types($conn) as $t) { $types[(int) $t['id']] = $t; }
if (!isset($types[$taxF])) { $taxF = 0; }
$today = date('Y-m-d');
$obs = tax_rows($conn, 'SELECT * FROM tax_obligations WHERE due_date BETWEEN ? AND ?' . ($taxF ? ' AND tax_type_id = ' . $taxF : '') . ' ORDER BY due_date', 'ss', [$from, $to]);
$months = an_months($from, $to);
$byM = ['Liability' => array_fill_keys(array_keys($months), 0.0), 'Paid' => array_fill_keys(array_keys($months), 0.0)];
$st = []; $byTax = []; $act = []; $tot = ['liab' => 0.0, 'paid' => 0.0, 'cred' => 0.0, 'out' => 0.0, 'filed' => 0, 'pending' => 0, 'overdue' => 0, 'assessed' => 0, 'est' => 0];
foreach ($obs as &$o) {
    $f = tax_figures($conn, $o); $o['f'] = $f;
    $st[$f['state']] = ($st[$f['state']] ?? 0) + 1;
    $tot['liab'] += $f['liability']; $tot['paid'] += $f['paid']; $tot['cred'] += $f['credits']; $tot['out'] += $f['outstanding'];
    if ($o['filed_on']) { $tot['filed']++; }
    if (!$o['filed_on'] && $o['period_end'] < $today && !in_array($f['state'], ['Paid', 'Nil (filed)'], true)) { $tot['pending']++; }   // the period has ended and nothing was declared
    if ($f['state'] === 'Overdue') { $tot['overdue']++; }
    if ($f['assessed']) { $tot['assessed']++; } else { $tot['est']++; }
    $ym = substr($o['due_date'], 0, 7);
    if (isset($byM['Liability'][$ym])) { $byM['Liability'][$ym] += $f['liability']; $byM['Paid'][$ym] += $f['paid'] + $f['credits']; }
    $tk = $types[(int) $o['tax_type_id']]['name'] ?? 'Tax #' . $o['tax_type_id'];
    if (!isset($byTax[$tk])) { $byTax[$tk] = ['n' => 0, 'liab' => 0.0, 'paid' => 0.0, 'out' => 0.0, 'filed' => 0, 'overdue' => 0, 'id' => (int) $o['tax_type_id']]; }
    $byTax[$tk]['n']++; $byTax[$tk]['liab'] += $f['liability']; $byTax[$tk]['paid'] += $f['paid']; $byTax[$tk]['out'] += $f['outstanding'];
    if ($o['filed_on']) { $byTax[$tk]['filed']++; } if ($f['state'] === 'Overdue') { $byTax[$tk]['overdue']++; }
}
unset($o);
uasort($byTax, function ($a, $b) { return $b['liab'] <=> $a['liab']; });
// activity: declarations filed and payments made, by month (in the period, whatever the obligation's due date)
$filedM = array_fill_keys(array_keys($months), 0); $payM = array_fill_keys(array_keys($months), 0.0);
foreach (tax_rows($conn, 'SELECT filed_on FROM tax_obligations WHERE filed_on BETWEEN ? AND ?' . ($taxF ? ' AND tax_type_id = ' . $taxF : ''), 'ss', [$from, $to]) as $r) { $ym = substr($r['filed_on'], 0, 7); if (isset($filedM[$ym])) { $filedM[$ym]++; } }
foreach (tax_rows($conn, "SELECT p.paid_on, p.amount FROM tax_payments p JOIN tax_obligations o ON o.id = p.obligation_id WHERE p.status = 'Recorded' AND p.paid_on BETWEEN ? AND ?" . ($taxF ? ' AND o.tax_type_id = ' . $taxF : ''), 'ss', [$from, $to]) as $r) { $ym = substr($r['paid_on'], 0, 7); if (isset($payM[$ym])) { $payM[$ym] += (float) $r['amount']; } }
$res = tax_reserve_status($conn);
$action = array_values(array_filter($obs, function ($o) { return in_array($o['f']['state'], ['Overdue', 'To file', 'Filed, unpaid'], true); }));
usort($action, function ($a, $b) { return strcmp($a['due_date'], $b['due_date']); });
$next = tax_rows($conn, 'SELECT * FROM tax_obligations WHERE due_date BETWEEN ? AND ?' . ($taxF ? ' AND tax_type_id = ' . $taxF : '') . ' ORDER BY due_date LIMIT 12', 'ss', [$today, date('Y-m-d', strtotime('+60 days'))]);
$all = (int) (tax_one($conn, 'SELECT COUNT(*) n FROM tax_obligations' . ($taxF ? ' WHERE tax_type_id = ' . $taxF : ''))['n'] ?? 0);
$ob = function ($o) { return 'obligations.php?id=' . (int) $o['id'] . '&year=' . substr($o['due_date'], 0, 4); };

$tiles = [
    ['Tax records', number_format(count($obs)), 'due in the period · ' . number_format($all) . ' in total', 'obligations.php'],
    ['Declarations completed', number_format($tot['filed']), count($obs) ? round($tot['filed'] / count($obs) * 100) . '% of the records in the period' : ''],
    ['Pending declarations', number_format($tot['pending']), 'period ended, not filed yet', 'obligations.php?state=To+file'],
    ['Overdue', number_format($tot['overdue']), 'past the due date and not paid', 'obligations.php?state=Overdue'],
    ['Tax due (liability)', ap_money($tot['liab']), $tot['assessed'] . ' assessed · ' . $tot['est'] . ' estimated'],
    ['Paid', ap_money($tot['paid']), $tot['cred'] > 0 ? '+ ' . ap_money($tot['cred']) . ' credits' : ''],
    ['Outstanding', ap_money($tot['out']), 'still to pay for the period'],
    ['Set aside for taxes', ap_money($res['held']), $res['gap'] > 0 ? 'short by ' . ap_money($res['gap']) . ' for all open obligations' : 'covers all open obligations', 'planning.php'],
];
$order = ['Overdue', 'To file', 'Filed, unpaid', 'Current period', 'Paid', 'Nil (filed)'];
$stK = array_values(array_filter($order, function ($k) use ($st) { return !empty($st[$k]); }));
$tTax = ['title' => 'By tax', 'columns' => ['Tax', 'Records', 'Filed', 'Overdue', 'Due', 'Paid', 'Outstanding'], 'num' => [false, true, true, true, true, true, true],
    'rows' => array_map(function ($k, $t) { return [[$k, 'obligations.php?tax=' . $t['id']], $t['n'], $t['filed'], $t['overdue'], number_format($t['liab'], 0), number_format($t['paid'], 0), number_format($t['out'], 0)]; }, array_keys($byTax), $byTax),
    'foot' => ['Total', count($obs), $tot['filed'], $tot['overdue'], number_format($tot['liab'], 0), number_format($tot['paid'], 0), number_format($tot['out'], 0)]];
$tAct = ['title' => 'Needing action: overdue, to file, filed but unpaid', 'columns' => ['Tax', 'Period', 'Due', 'State', 'Amount', 'Outstanding'], 'num' => [false, false, false, false, true, true],
    'rows' => array_map(function ($o) use ($types, $ob) { return [[$types[(int) $o['tax_type_id']]['code'] ?? '#', $ob($o)], date('d M Y', strtotime($o['period_start'])) . ' – ' . date('d M Y', strtotime($o['period_end'])), date('d M Y', strtotime($o['due_date'])), $o['f']['state'], number_format($o['f']['liability'], 0) . ($o['f']['assessed'] ? '' : ' (est.)'), number_format($o['f']['outstanding'], 0)]; }, array_slice($action, 0, 30))];
$tNext = ['title' => 'Coming up in the next 60 days', 'columns' => ['Tax', 'Period', 'Due', 'In', 'Amount'], 'num' => [false, false, false, true, true],
    'rows' => array_map(function ($o) use ($types, $conn, $ob) { $f = tax_figures($conn, $o); return [[$types[(int) $o['tax_type_id']]['code'] ?? '#', $ob($o)], date('M Y', strtotime($o['period_start'])), date('d M Y', strtotime($o['due_date'])), $f['days'] . ' days', number_format($f['liability'], 0) . ($f['assessed'] ? '' : ' (est.)')]; }, $next)];

$D = ['months' => array_values($months), 'liab' => array_map('round', array_values($byM['Liability'])), 'paid' => array_map('round', array_values($byM['Paid'])),
    'st' => [$stK, array_map(function ($k) use ($st) { return $st[$k]; }, $stK)],
    'tax' => [array_keys($byTax), array_map(function ($t) { return round($t['paid']); }, array_values($byTax)), array_map(function ($t) { return round($t['out']); }, array_values($byTax))],
    'filed' => array_values($filedM), 'pay' => array_map('round', array_values($payM))];

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
tx_tabs($conn, 'analytics.php', 'Tax analytics');
ap_filters($per, ap_select('tax', 'Tax', array_map(function ($t) { return $t['name']; }, $types), $taxF ? (string) $taxF : '', 'All taxes'));
echo '<div class="small text-muted mb-2">Tax records whose due date falls in the period. Amounts are the assessed amount when the declaration was assessed, otherwise the system estimate (marked "est.").</div>';
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('txM', 'Tax due and paid', 'by month of the due date', 290); ?></div>
    <div class="col-lg-4"><?php an_chart_card('txSt', 'Declaration status', 'records due in the period', 290); ?></div>
    <div class="col-lg-6"><?php an_chart_card('txTax', 'Paid and outstanding by tax', 'records due in the period', 290); ?></div>
    <div class="col-lg-6"><?php an_chart_card('txAct', 'Tax activity', 'declarations filed and payments made, by month', 290); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tTax); ?></div>
    <div class="col-lg-7"><?php ap_table($tAct); ?></div>
    <div class="col-lg-5"><?php ap_table($tNext); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apBar('txM', D.months, [['Tax due', D.liab, '#1E2FE0'], ['Paid or credited', D.paid, '#0FA968']], 'rwf');
    apDonut('txSt', D.st[0], D.st[1], 'n');
    apBar('txTax', D.tax[0], [['Paid', D.tax[1], '#0FA968'], ['Outstanding', D.tax[2], '#E24B4A']], 'rwf', true);
    if (typeof Chart !== 'undefined' && document.getElementById('txAct')) {
        new Chart(document.getElementById('txAct'), { data: { labels: D.months, datasets: [
            { type: 'bar', label: 'Payments (RWF)', data: D.pay, backgroundColor: '#7C5CE0', borderRadius: 4, yAxisID: 'y' },
            { type: 'line', label: 'Declarations filed', data: D.filed, borderColor: '#E8590C', backgroundColor: '#E8590C', tension: .25, yAxisID: 'y1' }] },
            options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } }, scales: { y: { beginAtZero: true, ticks: { callback: function (v) { return Number(v).toLocaleString('en-US'); } } }, y1: { position: 'right', beginAtZero: true, grid: { drawOnChartArea: false }, ticks: { precision: 0 } } } } });
    }
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>