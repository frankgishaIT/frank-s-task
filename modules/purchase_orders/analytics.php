<?php
/**
 * NEW FILE (spec 21, Task 3): modules/purchase_orders/analytics.php — PURCHASE ORDERS ANALYTICS (Admin, Manager).
 *
 * Purchase orders dated in the period (order date), by status and supplier, from the purchase orders and their lines:
 *   spend (ordered and received, cancelled ones counted apart), orders by month, spend by supplier and by category,
 *   products bought most, delivery performance (days from ordered to received, received by the expected date),
 *   orders still open and late. Compared with the previous period of the same length.
 * Exports: Report PDF / PNG / JPG of the page, PNG / JPG of each chart, Excel of each table (includes/export_kit.php).
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/analytics_pages.php';
require_role(['Admin', 'Manager']);

$per = ap_period('6m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$sup = trim((string) ($_GET['supplier'] ?? ''));
$suppliers = array_column(an_rows($conn, "SELECT DISTINCT supplier FROM purchase_orders WHERE supplier IS NOT NULL AND supplier <> '' ORDER BY supplier"), 'supplier');
if ($sup !== '' && !in_array($sup, $suppliers, true)) { $sup = ''; }
$w = 'order_date BETWEEN ? AND ?' . ($sup !== '' ? ' AND supplier = ?' : '');
$args = function ($f, $t) use ($sup) { return $sup !== '' ? [$f, $t, $sup] : [$f, $t]; };
$types = $sup !== '' ? 'sss' : 'ss';

$pos = an_rows($conn, "SELECT id, supplier, order_date, expected_delivery_date, status, total_amount, ordered_at, received_at, SUBSTR(order_date, 1, 7) AS ym FROM purchase_orders WHERE $w ORDER BY order_date", $types, $args($from, $to));
$prev = an_rows($conn, "SELECT status, total_amount FROM purchase_orders WHERE $w", $types, $args($pf, $pt));
$lines = an_rows($conn, "SELECT i.purchase_order_id, i.product_id, i.quantity, i.line_total, p.product_name, p.category, p.unit, o.status
    FROM purchase_order_items i JOIN purchase_orders o ON o.id = i.purchase_order_id LEFT JOIN products p ON p.id = i.product_id
    WHERE " . str_replace(['order_date', 'supplier'], ['o.order_date', 'o.supplier'], $w), $types, $args($from, $to));

$months = an_months($from, $to);
$stat = ['Draft' => 0, 'Ordered' => 0, 'Received' => 0, 'Cancelled' => 0];
$byM = ['Received' => array_fill_keys(array_keys($months), 0.0), 'Ordered / draft' => array_fill_keys(array_keys($months), 0.0)];
$cnt = array_fill_keys(array_keys($months), 0);
$bySup = []; $spend = 0.0; $received = 0.0; $open = 0.0; $cancelled = 0.0; $lead = []; $onTime = 0; $withDue = 0; $late = [];
foreach ($pos as $o) {
    $a = (float) $o['total_amount']; $s = $o['status'];
    $stat[$s] = ($stat[$s] ?? 0) + 1;
    if ($s === 'Cancelled') { $cancelled += $a; continue; }
    $spend += $a;
    if (isset($cnt[$o['ym']])) { $cnt[$o['ym']]++; $byM[$s === 'Received' ? 'Received' : 'Ordered / draft'][$o['ym']] += $a; }
    $k = $o['supplier'] ?: 'No supplier';
    if (!isset($bySup[$k])) { $bySup[$k] = ['n' => 0, 'amt' => 0.0, 'rec' => 0, 'days' => [], 'ontime' => 0, 'due' => 0]; }
    $bySup[$k]['n']++; $bySup[$k]['amt'] += $a;
    if ($s === 'Received') {
        $received += $a; $bySup[$k]['rec']++;
        $start = $o['ordered_at'] ?: $o['order_date'];
        if ($o['received_at']) { $dd = max(0, (int) round((strtotime(substr($o['received_at'], 0, 10)) - strtotime(substr($start, 0, 10))) / 86400)); $lead[] = $dd; $bySup[$k]['days'][] = $dd; }
        if ($o['expected_delivery_date'] && $o['received_at']) { $withDue++; $bySup[$k]['due']++; if (substr($o['received_at'], 0, 10) <= $o['expected_delivery_date']) { $onTime++; $bySup[$k]['ontime']++; } }
    } else {
        $open += $a;
        if ($o['expected_delivery_date'] && $o['expected_delivery_date'] < date('Y-m-d')) { $late[] = $o; }
    }
}
uasort($bySup, function ($a, $b) { return $b['amt'] <=> $a['amt']; });
$prevSpend = 0.0; foreach ($prev as $o) { if ($o['status'] !== 'Cancelled') { $prevSpend += (float) $o['total_amount']; } }
$byProd = []; $byCat = [];
foreach ($lines as $l) {
    if ($l['status'] === 'Cancelled') { continue; }
    $n = $l['product_name'] ?: 'Removed product #' . (int) $l['product_id'];
    if (!isset($byProd[$n])) { $byProd[$n] = ['qty' => 0.0, 'amt' => 0.0, 'unit' => (string) $l['unit'], 'n' => 0]; }
    $byProd[$n]['qty'] += (float) $l['quantity']; $byProd[$n]['amt'] += (float) $l['line_total']; $byProd[$n]['n']++;
    $c = trim((string) $l['category']) ?: 'No category'; $byCat[$c] = ($byCat[$c] ?? 0) + (float) $l['line_total'];
}
uasort($byProd, function ($a, $b) { return $b['amt'] <=> $a['amt']; }); arsort($byCat);
$nLive = count($pos) - $stat['Cancelled'];
$avgLead = $lead ? round(array_sum($lead) / count($lead), 1) : null;

$tiles = [
    ['Purchase orders', number_format($nLive), $stat['Cancelled'] ? $stat['Cancelled'] . ' cancelled (not counted)' : 'cancelled ones not counted'],
    ['Spend ordered', ap_money($spend), ap_change($spend, $prevSpend)],
    ['Received', ap_money($received), $stat['Received'] . ' order(s)'],
    ['Still open', ap_money($open), ($stat['Ordered'] + $stat['Draft']) . ' order(s), ' . count($late) . ' late'],
    ['Average order', $nLive ? ap_money($spend / $nLive) : '—', ''],
    ['Suppliers used', number_format(count($bySup)), ''],
    ['Days to receive', $avgLead === null ? '—' : $avgLead . ' days', 'from ordered to received, average'],
    ['Received on time', $withDue ? round($onTime / $withDue * 100) . '%' : '—', $withDue ? $onTime . ' of ' . $withDue . ' with an expected date' : 'no expected dates'],
];
$tSup = ['title' => 'Supplier performance', 'columns' => ['Supplier', 'Orders', 'Spend', 'Share', 'Received', 'Avg days to receive', 'On time'], 'num' => [false, true, true, true, true, true, true],
    'rows' => array_map(function ($k, $s) use ($spend) { return [$k, $s['n'], number_format($s['amt'], 0), $spend > 0 ? round($s['amt'] / $spend * 100, 1) . '%' : '—', $s['rec'], $s['days'] ? round(array_sum($s['days']) / count($s['days']), 1) : '—', $s['due'] ? round($s['ontime'] / $s['due'] * 100) . '%' : '—']; }, array_keys($bySup), $bySup),
    'foot' => ['Total', $nLive, number_format($spend, 0), $spend > 0 ? '100%' : '—', $stat['Received'], $avgLead ?? '—', $withDue ? round($onTime / $withDue * 100) . '%' : '—']];
$tProd = ['title' => 'Products bought most (by value)', 'columns' => ['Product', 'Orders', 'Quantity', 'Value', 'Average unit cost'], 'num' => [false, true, true, true, true],
    'rows' => array_map(function ($k, $p) { return [$k, $p['n'], number_format($p['qty'], 2) . ' ' . $p['unit'], number_format($p['amt'], 0), $p['qty'] > 0 ? number_format($p['amt'] / $p['qty'], 0) : '—']; }, array_keys(array_slice($byProd, 0, 20, true)), array_slice($byProd, 0, 20, true))];
$tLate = ['title' => 'Open orders past their expected date', 'columns' => ['PO', 'Supplier', 'Ordered', 'Expected', 'Days late', 'Amount', 'Status'], 'num' => [false, false, false, false, true, true, false],
    'rows' => array_map(function ($o) { return ['PO #' . $o['id'], $o['supplier'], date('d M Y', strtotime($o['order_date'])), date('d M Y', strtotime($o['expected_delivery_date'])), (int) round((time() - strtotime($o['expected_delivery_date'])) / 86400), number_format((float) $o['total_amount'], 0), $o['status']]; }, $late)];

$D = ['months' => array_values($months), 'rec' => array_map('round', array_values($byM['Received'])), 'open' => array_map('round', array_values($byM['Ordered / draft'])), 'cnt' => array_values($cnt),
    'sup' => [array_slice(array_keys($bySup), 0, 10), array_map(function ($s) { return round($s['amt']); }, array_slice(array_values($bySup), 0, 10))],
    'cat' => [array_keys($byCat), array_map('round', array_values($byCat))],
    'stat' => [array_keys(array_filter($stat)), array_values(array_filter($stat))],
    'prod' => [array_slice(array_keys($byProd), 0, 10), array_map(function ($p) { return round($p['amt']); }, array_slice(array_values($byProd), 0, 10))]];

include '../../includes/header.php';
include '../../includes/sidebar.php';
ap_head('Purchase Orders Analytics', 'What was bought, from whom, and how well suppliers deliver.', [['index.php', 'Purchase orders'], ['purchase_orders_reports.php', 'Reports']]);
ap_filters($per, ap_select('supplier', 'Supplier', array_combine($suppliers, $suppliers) ?: [], $sup, 'All suppliers'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('poMonth', 'Spend by month', 'received and still open (cancelled left out)', 280); ?></div>
    <div class="col-lg-4"><?php an_chart_card('poStat', 'Orders by status', 'number of orders in the period', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('poSup', 'Spend by supplier', 'top 10', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('poCat', 'Spend by product category', 'order lines', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('poProd', 'Products bought most', 'top 10 by value', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('poCnt', 'Orders by month', 'number of orders', 300); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tSup); ?></div>
    <div class="col-lg-7"><?php ap_table($tProd); ?></div>
    <div class="col-lg-5"><?php ap_table($tLate); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apBar('poMonth', D.months, [['Received', D.rec, '#0FA968'], ['Ordered / draft', D.open, '#1E2FE0']], 'rwf', true);
    apDonut('poStat', D.stat[0], D.stat[1], 'n');
    apHBar('poSup', D.sup[0], D.sup[1], 'rwf', '#1E2FE0');
    apHBar('poCat', D.cat[0], D.cat[1], 'rwf', '#7C5CE0');
    apHBar('poProd', D.prod[0], D.prod[1], 'rwf', '#159AA8');
    apBar('poCnt', D.months, [['Orders', D.cnt]], 'n');
})();
</script>
<?php include '../../includes/footer.php'; ?>