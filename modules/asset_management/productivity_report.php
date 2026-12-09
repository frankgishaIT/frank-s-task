<?php
/**
 * NEW FILE: modules/asset_management/productivity_report.php — ASSET PRODUCTIVITY AND CONTRIBUTION REPORT (Task 10, spec 19).
 *   - every asset compared over a period: services it supports, revenue attributed, running costs, depreciation, net
 *     contribution, return (period and per year), usage, utilization, revenue per unit of use; productive equipment first;
 *   - each service: its revenue, the equipment share, how it was shared between its assets, what stays unattributed
 *     (labour, materials, or no asset in service that day) — so revenue is never counted twice;
 *   - the allocation rule of each service (equipment share and method), editable with asset_management.edit;
 *   - monthly trend, investment plans (expected vs actual), PDF with the charts; Excel and JPG on every table and chart.
 * Calculation: includes/asset_productivity.php.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/analytics_ui.php';
require_once '../../includes/asset_productivity.php';
require_role(['Admin', 'Manager']);
if (!access_can('asset_management.reports', $conn) && !access_can('asset_management.view', $conn)) { http_response_code(403); include '../../includes/access_denied.php'; exit; }
ap_ensure($conn);
$canEdit = access_can('asset_management.edit', $conn);
$me = (int) ($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['ap_csrf'])) { $_SESSION['ap_csrf'] = bin2hex(random_bytes(16)); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'rule') {
    if (!$canEdit || !hash_equals($_SESSION['ap_csrf'], (string) ($_POST['csrf'] ?? ''))) { http_response_code(403); include '../../includes/access_denied.php'; exit; }
    try { ap_set_rule($conn, (int) $_POST['product_id'], (string) ($_POST['method'] ?? 'fixed'), (float) ($_POST['asset_share'] ?? 100), $me); $msg = ['success', 'Allocation rule saved.']; }
    catch (RuntimeException $e) { $msg = ['error', $e->getMessage()]; }
    header('Location: productivity_report.php?' . http_build_query(['p' => $_POST['p'] ?? 'this_year', $msg[0] => $msg[1]]) . '#rules'); exit;
}

// ---- period and filters ----
$presets = ['this_month' => ['This month', date('Y-m-01'), date('Y-m-d')], 'last_month' => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'this_quarter' => ['This quarter', date('Y-') . str_pad((string) (intdiv((int) date('n') - 1, 3) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01', date('Y-m-d')],
    'this_year' => ['This year', date('Y-01-01'), date('Y-m-d')], 'last_12' => ['Last 12 months', date('Y-m-d', strtotime('-12 months +1 day')), date('Y-m-d')]];
$p = $_GET['p'] ?? (isset($_GET['from']) ? '' : 'this_year');
if (isset($presets[$p])) { [, $from, $to] = $presets[$p]; }
else { $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-01-01'); $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d'); if ($to < $from) { [$from, $to] = [$to, $from]; } $p = ''; }
$onlyProd = !empty($_GET['productive']);
$type = (string) ($_GET['type'] ?? '');

$C = ap_compute($conn, $from, $to);
$rows = array_filter($C['assets'], function ($x) use ($onlyProd, $type) { return (!$onlyProd || (int) $x['asset']['is_productive']) && ($type === '' || $x['asset']['asset_type'] === $type); });
uasort($rows, function ($a, $b) { return [(int) $b['asset']['is_productive'], $b['revenue']] <=> [(int) $a['asset']['is_productive'], $a['revenue']]; });
$types = array_values(array_unique(array_map(function ($x) { return $x['asset']['asset_type']; }, $C['assets']))); sort($types);
$svc = ap_services($conn); $rules = ap_rules($conn);
$linkedSvc = array_values(array_unique(array_map('intval', array_column(ap_links($conn), 'product_id'))));
$monthly = ap_monthly($conn, $from, $to);
$plans = ap_plans($conn);
$life = ap_lifetime($conn);
$tot = $C['totals'];
$top = $rows ? reset($rows) : null; foreach ($rows as $x) { if ($x['revenue'] > ($top['revenue'] ?? 0)) { $top = $x; } }
$periodLabel = date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to));
$m = function ($v) { return number_format((float) $v, 0); };
$pct = function ($v) { return $v === null ? '—' : $v . '%'; };

if (($_GET['export'] ?? '') === 'pdf' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $t1 = []; foreach ($rows as $x) { $a = $x['asset']; $t1[] = [$a['asset_code'] . ' ' . $a['asset_name'], implode(', ', $x['services']) ?: '—', $m($x['revenue']), $m($x['costs']), $m($x['depreciation']), $m($x['net']), $pct($x['roi']), $x['usage'] ? number_format($x['usage']) . ' ' . ($a['usage_unit'] ?: '') : '—', $pct($x['utilization'])]; }
    $t2 = []; foreach ($C['services'] as $pid => $s) { $parts = []; foreach ($s['by_asset'] as $aid => $v) { $parts[] = ($C['assets'][$aid]['asset']['asset_code'] ?? $aid) . ' ' . $m($v); } $t2[] = [$s['name'], $m($s['revenue']), $s['share'] . '% · ' . ($s['used_usage'] ? 'by usage' : 'by shares'), $m($s['attributed']), $m($s['revenue'] - $s['attributed']), implode('; ', $parts)]; }
    $t3 = []; foreach ($plans as $pl) { $t3[] = [$pl['name'], $pl['status'], $m($pl['est_cost']), $m($pl['expected_monthly_revenue']), $pl['actual'] ? $m($pl['actual']['monthly_revenue']) : '—', $pl['actual'] && $pl['actual']['payback'] !== null ? $pl['actual']['payback'] . '%' : '—']; }
    an_render_pdf('Asset productivity and contribution', [['Period', $periodLabel], ['Assets', $onlyProd ? 'Productive equipment' : 'All'] , ['Type', $type ?: 'All']],
        [['Revenue attributed to assets', 'RWF ' . $m($tot['revenue'])], ['Net contribution', 'RWF ' . $m($tot['net'])], ['Running costs', 'RWF ' . $m($tot['costs'])], ['Depreciation', 'RWF ' . $m($tot['depreciation'])],
         ['Average utilization', $pct($tot['avg_utilization'])], ['Top asset', $top ? $top['asset']['asset_name'] . ' (RWF ' . $m($top['revenue']) . ')' : '—']],
        an_posted_charts(), [
            ['title' => 'Assets compared', 'columns' => ['Asset', 'Services', 'Revenue', 'Costs', 'Depreciation', 'Net', 'Return', 'Usage', 'Utilization'], 'rows' => $t1],
            ['title' => 'Revenue of each service and how it is shared (never counted twice)', 'columns' => ['Service', 'Revenue', 'Equipment share', 'To assets', 'Not attributed', 'By asset'], 'rows' => $t2],
            ['title' => 'Investment plans: expected vs actual', 'columns' => ['Plan', 'Status', 'Cost', 'Expected / month', 'Actual / month', 'Paid back'], 'rows' => $t3],
        ], 'asset-productivity-' . date('Ymd') . '.pdf');
}

include '../../includes/header.php';
include '../../includes/sidebar.php';
$qs = function (array $x = []) use ($p, $from, $to, $onlyProd, $type) { return '?' . http_build_query(($p ? ['p' => $p] : ['from' => $from, 'to' => $to]) + ($onlyProd ? ['productive' => 1] : []) + ($type !== '' ? ['type' => $type] : []) + $x); };
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <div><h3 class="mb-0">Asset productivity</h3><div class="small text-muted">What each asset does, which services it supports, how much it is used and the revenue it contributes · <?= ap_e($periodLabel); ?></div></div>
    <div class="d-flex flex-wrap gap-2"><a href="index.php" class="btn btn-sm btn-outline-secondary">Assets</a><a href="investment_plans.php" class="btn btn-sm btn-outline-primary">Investment plans</a><?php an_pdf_buttons(); ?></div>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . ap_e($_GET[$k]) . '</div>'; } } ?>
<form class="d-flex flex-wrap gap-2 align-items-end mb-3">
    <div class="btn-group btn-group-sm flex-wrap" role="group"><?php foreach ($presets as $k => [$l]) { ?><a class="btn btn-outline-primary <?= $p === $k ? 'active' : ''; ?>" href="?p=<?= $k; ?><?= $onlyProd ? '&productive=1' : ''; ?>"><?= $l; ?></a><?php } ?></div>
    <div><label class="form-label small mb-0">From</label><input type="date" name="from" value="<?= ap_e($from); ?>" class="form-control form-control-sm"></div>
    <div><label class="form-label small mb-0">To</label><input type="date" name="to" value="<?= ap_e($to); ?>" class="form-control form-control-sm"></div>
    <div><label class="form-label small mb-0">Type</label><select name="type" class="form-select form-select-sm"><option value="">All</option><?php foreach ($types as $t) { ?><option <?= $type === $t ? 'selected' : ''; ?>><?= ap_e($t); ?></option><?php } ?></select></div>
    <div class="form-check mb-1"><input class="form-check-input" type="checkbox" name="productive" value="1" id="pf" <?= $onlyProd ? 'checked' : ''; ?>><label for="pf" class="form-check-label small">Productive equipment only</label></div>
    <button class="btn btn-sm btn-primary">Show</button>
</form>

<div class="row g-2 mb-3">
<?php foreach (['Revenue attributed to assets' => 'RWF ' . $m($tot['revenue']), 'Net contribution' => 'RWF ' . $m($tot['net']), 'Running costs + depreciation' => 'RWF ' . $m($tot['costs'] + $tot['depreciation']), 'Average utilization' => $pct($tot['avg_utilization'])] as $l => $v) { ?>
    <div class="col-6 col-lg-3"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-muted"><?= ap_e($l); ?></div><div class="fw-bold" style="font-size:1.1rem"><?= ap_e($v); ?></div></div></div></div>
<?php } ?>
</div>
<div class="small text-muted mb-3">Revenue of the services linked to assets: RWF <?= $m($tot['service_revenue']); ?>, of which RWF <?= $m($tot['revenue']); ?> attributed to assets and RWF <?= $m($tot['unattributed']); ?> not attributed (labour / materials share, or no asset in service that day). Each franc is attributed once.</div>

<div class="row g-3 mb-3">
    <div class="col-lg-6"><?php an_chart_card('apRev', 'Revenue and net contribution by asset', 'RWF, ' . $periodLabel, 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('apUtil', 'Utilization and return by asset', 'Utilization % of capacity · return % of the investment', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('apSvc', 'Revenue of each service, by asset', 'Stacked: attributed to each asset, and not attributed', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('apTrend', 'Revenue attributed per month', 'Top 5 assets', 300); ?></div>
</div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 fw-semibold">Assets compared</div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0" style="font-size:12.5px">
        <thead><tr class="table-light"><th class="ps-2">Asset</th><th>Services supported</th><th class="text-end">Revenue</th><th class="text-end">Costs</th><th class="text-end">Depreciation</th><th class="text-end">Net</th><th class="text-end">Return</th><th class="text-end">Per year</th><th class="text-end">Usage</th><th class="text-end">Utilization</th><th class="text-end">RWF / unit</th><th class="text-end">Paid back</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $aid => $x) { $a = $x['asset']; $lf = $life[$aid] ?? null; ?>
            <tr><td class="ps-2"><a href="services.php?id=<?= $aid; ?>"><?= ap_e($a['asset_name']); ?></a> <span class="text-muted"><?= ap_e($a['asset_code']); ?></span><?= (int) $a['is_productive'] ? ' <span class="badge" style="background:#E7F7EF;color:#0A6B43">productive</span>' : ''; ?><div class="small text-muted"><?= ap_e($a['asset_type']); ?> · RWF <?= $m($a['acquisition_value']); ?><?= $a['disposed_on'] ? ' · disposed ' . ap_e($a['disposed_on']) : ''; ?></div></td>
                <td class="small"><?= ap_e(implode(', ', $x['services']) ?: '— none linked'); ?></td>
                <td class="text-end"><?= $m($x['revenue']); ?></td><td class="text-end"><?= $m($x['costs']); ?></td><td class="text-end"><?= $m($x['depreciation']); ?></td>
                <td class="text-end fw-semibold <?= $x['net'] < 0 ? 'text-danger' : ''; ?>"><?= $m($x['net']); ?></td><td class="text-end"><?= $pct($x['roi']); ?></td><td class="text-end"><?= $pct($x['roi_year']); ?></td>
                <td class="text-end text-nowrap"><?= $x['usage'] ? number_format($x['usage']) . ' ' . ap_e($a['usage_unit']) : '—'; ?></td><td class="text-end"><?= $pct($x['utilization']); ?></td>
                <td class="text-end"><?= $x['rev_per_unit'] === null ? '—' : number_format($x['rev_per_unit'], 1); ?></td><td class="text-end"><?= $lf && $lf['payback'] !== null ? $lf['payback'] . '%' : '—'; ?></td></tr>
        <?php } ?>
        <?php if (!$rows) { ?><tr><td colspan="12" class="ps-2 text-muted py-3">No asset<?= $onlyProd ? ' marked as productive equipment' : ''; ?>. Open an asset → Services &amp; productivity to link the services it supports.</td></tr><?php } ?>
        </tbody>
        <?php if ($rows) { ?><tfoot><tr class="fw-semibold"><td class="ps-2">Total</td><td></td><td class="text-end"><?= $m(array_sum(array_column($rows, 'revenue'))); ?></td><td class="text-end"><?= $m(array_sum(array_column($rows, 'costs'))); ?></td><td class="text-end"><?= $m(array_sum(array_column($rows, 'depreciation'))); ?></td><td class="text-end"><?= $m(array_sum(array_column($rows, 'net'))); ?></td><td colspan="6"></td></tr></tfoot><?php } ?>
    </table></div>
    <div class="small text-muted p-2">Return = net contribution ÷ acquisition value; per year = the same over 365 days in service; paid back = net contribution since acquisition ÷ acquisition value. Net = revenue attributed − running costs − depreciation of the period.</div>
</div></div>

<div class="card border-0 shadow-sm mb-3" id="rules"><div class="card-body p-0">
    <div class="p-2 fw-semibold">Services and how their revenue is shared</div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0" style="font-size:12.5px">
        <thead><tr class="table-light"><th class="ps-2">Service</th><th class="text-end">Revenue</th><th class="text-end">Sale lines</th><th>Rule</th><th class="text-end">To assets</th><th class="text-end">Not attributed</th><th>By asset</th></tr></thead>
        <tbody>
        <?php foreach ($linkedSvc as $pid) { $s = $C['services'][$pid] ?? null; $r = $rules[$pid] ?? ['method' => 'fixed', 'share' => 100.0]; ?>
            <tr><td class="ps-2"><?= ap_e($svc[$pid] ?? '#' . $pid); ?></td><td class="text-end"><?= $m($s['revenue'] ?? 0); ?></td><td class="text-end"><?= (int) ($s['lines'] ?? 0); ?></td>
                <td class="small"><?php if ($canEdit) { ?><form method="post" class="d-flex flex-wrap gap-1 align-items-center"><input type="hidden" name="csrf" value="<?= $_SESSION['ap_csrf']; ?>"><input type="hidden" name="do" value="rule"><input type="hidden" name="p" value="<?= ap_e($p ?: 'this_year'); ?>"><input type="hidden" name="product_id" value="<?= $pid; ?>">
                    <input name="asset_share" type="number" min="0" max="100" step="0.01" value="<?= (float) $r['share']; ?>" class="form-control form-control-sm" style="width:76px" title="Equipment share of the revenue (%)"><span>%</span>
                    <select name="method" class="form-select form-select-sm" style="width:auto"><?php foreach (AP_METHODS as $k => $l) { ?><option value="<?= $k; ?>" <?= $r['method'] === $k ? 'selected' : ''; ?>><?= ap_e($l); ?></option><?php } ?></select><button class="btn btn-sm btn-outline-primary py-0">Save</button></form>
                    <?php } else { ?><?= (float) $r['share']; ?>% · <?= ap_e(AP_METHODS[$r['method']]); ?><?php } ?><?= $s && $r['method'] === 'usage' && !$s['used_usage'] ? '<div class="text-warning-emphasis">No usage recorded in the period: shared by weights.</div>' : ''; ?></td>
                <td class="text-end"><?= $m($s['attributed'] ?? 0); ?></td><td class="text-end"><?= $m(($s['revenue'] ?? 0) - ($s['attributed'] ?? 0)); ?></td>
                <td class="small"><?php foreach (($s['by_asset'] ?? []) as $aid => $v) { ?><div><?= ap_e($C['assets'][$aid]['asset']['asset_name'] ?? '#' . $aid); ?>: <?= $m($v); ?></div><?php } ?></td></tr>
        <?php } ?>
        <?php if (!$linkedSvc) { ?><tr><td colspan="7" class="ps-2 text-muted py-2">No service is linked to an asset yet.</td></tr><?php } ?>
        </tbody></table></div>
    <div class="small text-muted p-2">Equipment share: the part of the service's revenue that comes from the equipment (the rest is labour, materials…). It is shared between the service's assets by their weights, only on the days each asset is in service, or by their recorded usage. The total attributed never exceeds the service's revenue.</div>
</div></div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 d-flex justify-content-between"><span class="fw-semibold">Investment plans: expected vs actual</span><a href="investment_plans.php" class="small">Manage plans</a></div>
    <div class="table-responsive"><table class="table table-sm mb-0" style="font-size:12.5px"><thead><tr class="table-light"><th class="ps-2">Plan</th><th>Status</th><th>Services</th><th class="text-end">Cost</th><th class="text-end">Expected / month</th><th class="text-end">Actual / month</th><th class="text-end">Paid back</th></tr></thead><tbody>
    <?php foreach ($plans as $pl) { ?><tr><td class="ps-2"><?= ap_e($pl['name']); ?><?= $pl['asset_code'] ? '<div class="small text-muted">→ ' . ap_e($pl['asset_code'] . ' ' . $pl['asset_name']) . '</div>' : ''; ?></td><td><?= ap_e($pl['status']); ?></td><td class="small"><?= ap_e(implode(', ', $pl['services'])); ?></td>
        <td class="text-end"><?= $m($pl['est_cost']); ?></td><td class="text-end"><?= $m($pl['expected_monthly_revenue']); ?></td>
        <td class="text-end <?= $pl['actual'] && $pl['actual']['monthly_revenue'] < (float) $pl['expected_monthly_revenue'] ? 'text-danger' : ''; ?>"><?= $pl['actual'] ? $m($pl['actual']['monthly_revenue']) : '—'; ?></td><td class="text-end"><?= $pl['actual'] && $pl['actual']['payback'] !== null ? $pl['actual']['payback'] . '%' : '—'; ?></td></tr><?php } ?>
    <?php if (!$plans) { ?><tr><td colspan="7" class="ps-2 text-muted py-2">No investment plan yet.</td></tr><?php } ?>
    </tbody></table></div>
</div></div>
<?php an_js(); ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') { return; }
    var A = <?= json_encode(array_values(array_map(function ($x) { return [$x['asset']['asset_name'], $x['revenue'], $x['net'], $x['utilization'], $x['roi']]; }, $rows)), JSON_HEX_TAG); ?>;
    new Chart(document.getElementById('apRev'), { type: 'bar', data: { labels: A.map(function (a) { return a[0]; }), datasets: [{ label: 'Revenue attributed', data: A.map(function (a) { return a[1]; }), backgroundColor: '#1E2FE0' }, { label: 'Net contribution', data: A.map(function (a) { return a[2]; }), backgroundColor: '#0FA968' }] }, options: { maintainAspectRatio: false } });
    new Chart(document.getElementById('apUtil'), { type: 'bar', data: { labels: A.map(function (a) { return a[0]; }), datasets: [{ label: 'Utilization %', data: A.map(function (a) { return a[3]; }), backgroundColor: '#E6A400' }, { label: 'Return %', data: A.map(function (a) { return a[4]; }), backgroundColor: '#7B61FF' }] }, options: { maintainAspectRatio: false } });
    var S = <?= json_encode(array_values(array_map(function ($s) { return [$s['name'], $s['by_asset'], round($s['revenue'] - $s['attributed'], 2)]; }, $C['services'])), JSON_HEX_TAG); ?>;
    var names = <?= json_encode(array_map(function ($x) { return $x['asset']['asset_name']; }, $C['assets']), JSON_HEX_TAG); ?>;
    var ids = {}; S.forEach(function (s) { Object.keys(s[1]).forEach(function (k) { ids[k] = 1; }); });
    var ds = Object.keys(ids).map(function (k, i) { return { label: names[k] || k, data: S.map(function (s) { return s[1][k] || 0; }), backgroundColor: rmPalette[i % rmPalette.length] }; });
    ds.push({ label: 'Not attributed', data: S.map(function (s) { return s[2]; }), backgroundColor: '#D5D9E3' });
    new Chart(document.getElementById('apSvc'), { type: 'bar', data: { labels: S.map(function (s) { return s[0]; }), datasets: ds }, options: { maintainAspectRatio: false, indexAxis: 'y', scales: { x: { stacked: true }, y: { stacked: true } } } });
    var M = <?= json_encode($monthly, JSON_HEX_TAG); ?>, top = <?= json_encode(array_slice(array_keys($rows), 0, 5)); ?>;
    var months = []; Object.keys(M).forEach(function (k) { Object.keys(M[k]).forEach(function (mm) { if (months.indexOf(mm) < 0) { months.push(mm); } }); }); months.sort();
    new Chart(document.getElementById('apTrend'), { type: 'line', data: { labels: months, datasets: top.map(function (k, i) { return { label: names[k] || k, data: months.map(function (mm) { return (M[k] || {})[mm] || 0; }), borderColor: rmPalette[i % rmPalette.length], backgroundColor: rmPalette[i % rmPalette.length], tension: .25 }; }) }, options: { maintainAspectRatio: false } });
});
</script>
<?php include '../../includes/footer.php'; ?>