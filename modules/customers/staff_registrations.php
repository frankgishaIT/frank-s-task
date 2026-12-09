<?php
/**
 * NEW FILE: modules/customers/staff_registrations.php — CUSTOMER REGISTRATIONS BY STAFF MEMBER (Task 2, spec 19).
 *   - How many customers each staff member registered in a period (Individual / Corporate), their share, a ranking and
 *     the top performers.
 *   - Their customer-registration target, from the staff member's KPI "New customers registered" (KPI module), scaled
 *     to the period, and the achievement. "Set a target" opens a new KPI ready for that staff member.
 *   - Monthly trend, the customers behind each figure (click a staff member), PDF with the charts; every table has
 *     Excel and every chart JPG (export kit).
 * "Registered by" is the staff member recorded when the customer was registered (customer_registrations); editing a
 * customer never changes it. Older customers get it from their welcome SMS; the others are counted as "Not recorded".
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/analytics_ui.php';
require_once '../../includes/customer_registration.php';
require_once '../../includes/customer_profile.php';
if (!in_array(current_user_role(), ['Admin', 'Manager'], true) || !access_can('customers.reports', $conn)) { http_response_code(403); include '../../includes/access_denied.php'; exit; }
cp_ensure($conn); cr_ensure($conn); cr_backfill($conn); cr_backfill_staff($conn);
$e = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); };

// ---- period ----
$presets = ['this_month' => ['This month', date('Y-m-01'), date('Y-m-d')], 'last_month' => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'this_quarter' => ['This quarter', date('Y-') . str_pad((string) (intdiv((int) date('n') - 1, 3) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01', date('Y-m-d')], 'this_year' => ['This year', date('Y-01-01'), date('Y-m-d')]];
$p = $_GET['p'] ?? (isset($_GET['from']) ? '' : 'this_month');
if (isset($presets[$p])) { [, $from, $to] = $presets[$p]; }
else {
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01');
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d');
    if ($to < $from) { [$from, $to] = [$to, $from]; }
    $p = '';
}
$F = mysqli_real_escape_string($conn, $from); $T = mysqli_real_escape_string($conn, $to);
$staffSel = (int) ($_GET['staff'] ?? 0);

// ---- figures per staff member ----
$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT r.registered_by uid, COUNT(*) n, SUM(CASE WHEN c.customer_type = 'Corporate' THEN 1 ELSE 0 END) corp
    FROM customer_registrations r JOIN customers c ON c.id = r.customer_id WHERE r.registered_at BETWEEN '$F 00:00:00' AND '$T 23:59:59' GROUP BY r.registered_by"), MYSQLI_ASSOC);
$names = [];
foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names, photo, is_active FROM users'), MYSQLI_ASSOC) as $u) { $names[(int) $u['id']] = $u; }
$total = 0; $totalCorp = 0; $unrec = ['n' => 0, 'corp' => 0]; $staff = [];
foreach ($rows as $r) {
    $total += (int) $r['n']; $totalCorp += (int) $r['corp'];
    if ($r['uid'] === null || !isset($names[(int) $r['uid']])) { $unrec['n'] += (int) $r['n']; $unrec['corp'] += (int) $r['corp']; continue; }
    $staff[(int) $r['uid']] = ['uid' => (int) $r['uid'], 'name' => $names[(int) $r['uid']]['names'], 'n' => (int) $r['n'], 'corp' => (int) $r['corp'], 'ind' => (int) $r['n'] - (int) $r['corp'], 'target' => null, 'kpi' => null];
}

// ---- targets: the staff member's active KPI "New customers registered", scaled to the period ----
// A period still running (it ends today or later) is measured against the target of its whole month: "This month" on the
// 7th shows progress towards the full monthly target, not a target cut to 7 days.
$tTo = $to >= date('Y-m-d') ? date('Y-m-t', strtotime($to)) : $to;
$days = (int) round((strtotime($tTo) - strtotime($from)) / 86400) + 1;
$wholeMonths = (date('d', strtotime($from)) === '01' && $tTo === date('Y-m-t', strtotime($tTo))) ? ((int) date('Y', strtotime($tTo)) * 12 + (int) date('n', strtotime($tTo))) - ((int) date('Y', strtotime($from)) * 12 + (int) date('n', strtotime($from))) + 1 : 0;
$scale = function (float $t, string $freq) use ($days, $wholeMonths): float {
    if ($wholeMonths > 0) { $m = ['monthly' => 1, 'quarterly' => 3, 'annual' => 12][$freq] ?? null; if ($m) { return round($t * $wholeMonths / $m, 1); } }
    $len = ['daily' => 1, 'weekly' => 7, 'monthly' => 30.4375, 'quarterly' => 91.3125, 'annual' => 365.25][$freq] ?? 30.4375;
    return round($t * $days / $len, 1);
};
$kpis = [];
try {
    $kpis = mysqli_fetch_all(mysqli_query($conn, "SELECT id, user_id, target, frequency, name FROM kpis WHERE level = 'employee' AND data_source = 'new_customers' AND status = 'Active'
        AND start_date <= '$T' AND (end_date IS NULL OR end_date >= '$F') ORDER BY id"), MYSQLI_ASSOC);
} catch (Throwable $ex) { $kpis = []; }
foreach ($kpis as $k) {
    $u = (int) $k['user_id'];
    if (!isset($names[$u])) { continue; }
    if (!isset($staff[$u])) { $staff[$u] = ['uid' => $u, 'name' => $names[$u]['names'], 'n' => 0, 'corp' => 0, 'ind' => 0, 'target' => null, 'kpi' => null]; } // a target with no registration yet
    $staff[$u]['target'] = ($staff[$u]['target'] ?? 0) + $scale((float) $k['target'], (string) $k['frequency']);
    $staff[$u]['kpi'] = (int) $k['id'];
}
foreach ($staff as &$s) { $s['pct'] = $s['target'] ? round($s['n'] / $s['target'] * 100, 1) : null; } unset($s);
usort($staff, function ($a, $b) { return [$b['n'], $b['corp'], $a['name']] <=> [$a['n'], $a['corp'], $b['name']]; });
$ranked = array_values(array_filter($staff, function ($s) { return $s['n'] > 0; }));
$top = array_slice($ranked, 0, 3);
$withTarget = array_filter($staff, function ($s) { return $s['target']; });
$metTarget = count(array_filter($withTarget, function ($s) { return $s['n'] >= $s['target']; }));

// ---- monthly trend (top 5 staff + others) ----
$months = an_months($from, $to);
$trendRaw = mysqli_fetch_all(mysqli_query($conn, "SELECT r.registered_by uid, DATE_FORMAT(r.registered_at, '%Y-%m') m, COUNT(*) n FROM customer_registrations r
    WHERE r.registered_at BETWEEN '$F 00:00:00' AND '$T 23:59:59' GROUP BY r.registered_by, m"), MYSQLI_ASSOC);
$topIds = array_column(array_slice($ranked, 0, 5), 'uid');
$trend = [];
foreach ($trendRaw as $r) {
    $k = $r['uid'] !== null && in_array((int) $r['uid'], $topIds, true) ? (string) (int) $r['uid'] : 'other';
    $trend[$k][$r['m']] = ($trend[$k][$r['m']] ?? 0) + (int) $r['n'];
}

// ---- the customers behind a staff member's figure ----
$detail = [];
if ($staffSel !== 0) {
    $who = $staffSel === -1 ? 'r.registered_by IS NULL' : 'r.registered_by = ' . $staffSel;
    $detail = mysqli_fetch_all(mysqli_query($conn, "SELECT c.id, c.name, c.customer_type, c.phone, r.registered_at, r.branch_id, r.staff_basis FROM customer_registrations r JOIN customers c ON c.id = r.customer_id
        WHERE $who AND r.registered_at BETWEEN '$F 00:00:00' AND '$T 23:59:59' ORDER BY r.registered_at DESC LIMIT 500"), MYSQLI_ASSOC);
}
$periodLabel = date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to));
$fmtT = function ($t) { return $t === null ? '—' : (floor($t) == $t ? number_format($t) : number_format($t, 1)); };

if (($_GET['export'] ?? '') === 'pdf' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rk = [];
    foreach ($ranked as $i => $s) { $rk[] = [$i + 1, $s['name'], $s['ind'], $s['corp'], $s['n'], $total ? round($s['n'] / $total * 100, 1) . '%' : '—', $fmtT($s['target']), $s['pct'] === null ? '—' : $s['pct'] . '%']; }
    foreach ($staff as $s) { if ($s['n'] === 0) { $rk[] = ['—', $s['name'], 0, 0, 0, '0%', $fmtT($s['target']), $s['pct'] === null ? '—' : '0%']; } }
    if ($unrec['n']) { $rk[] = ['—', 'Not recorded', $unrec['n'] - $unrec['corp'], $unrec['corp'], $unrec['n'], $total ? round($unrec['n'] / $total * 100, 1) . '%' : '—', '—', '—']; }
    an_render_pdf('Customer registrations by staff member', [['Period', $periodLabel], ['Prepared by', $_SESSION['user_name'] ?? '']],
        [['Customers registered', $total], ['Corporate', $totalCorp], ['Staff who registered', count($ranked)], ['Top performer', $top ? $top[0]['name'] . ' (' . $top[0]['n'] . ')' : '—'], ['Targets met', count($withTarget) ? $metTarget . ' of ' . count($withTarget) : '—']],
        an_posted_charts(), [['title' => 'Ranking', 'columns' => ['#', 'Staff member', 'Individual', 'Corporate', 'Total', 'Share', 'Target', 'Achievement'], 'rows' => $rk]],
        'customer-registrations-by-staff-' . date('Ymd') . '.pdf');
}

include '../../includes/header.php';
include '../../includes/sidebar.php';
$qs = function (array $x) use ($p, $from, $to) { return '?' . http_build_query(($p ? ['p' => $p] : ['from' => $from, 'to' => $to]) + $x); };
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h3 class="mb-0">Customer registrations by staff</h3><div class="small text-muted">Customers each staff member registered (Individual and Corporate), against their target. <?= $e($periodLabel); ?></div></div>
    <div class="d-flex flex-wrap gap-2"><a href="index.php" class="btn btn-sm btn-outline-secondary">Customers</a><a href="registrations.php" class="btn btn-sm btn-outline-secondary">By branch</a><?php an_pdf_buttons(); ?></div>
</div>
<form class="d-flex flex-wrap gap-2 align-items-end mb-3">
    <div class="btn-group btn-group-sm" role="group"><?php foreach ($presets as $k => [$l]) { ?><a class="btn btn-outline-primary <?= $p === $k ? 'active' : ''; ?>" href="?p=<?= $k; ?>"><?= $l; ?></a><?php } ?></div>
    <div><label class="form-label small mb-0">From</label><input type="date" name="from" value="<?= $e($from); ?>" class="form-control form-control-sm"></div>
    <div><label class="form-label small mb-0">To</label><input type="date" name="to" value="<?= $e($to); ?>" class="form-control form-control-sm"></div>
    <button class="btn btn-sm btn-primary">Show</button>
</form>
<div class="row g-2 mb-3">
    <?php foreach (['Customers registered' => number_format($total), 'Of which corporate' => number_format($totalCorp), 'Staff who registered' => count($ranked), 'Targets met' => count($withTarget) ? $metTarget . ' of ' . count($withTarget) : 'No target set'] as $l => $v) { ?>
    <div class="col-6 col-md-3"><div class="card border-0 shadow-sm"><div class="card-body py-2"><div class="small text-muted"><?= $e($l); ?></div><div class="fw-bold" style="font-size:1.1rem"><?= $e($v); ?></div></div></div></div><?php } ?>
</div>
<?php if ($top) { ?>
<h6 class="mb-2"><i class="bi bi-trophy text-warning"></i> Top performers</h6>
<div class="row g-2 mb-3">
    <?php foreach ($top as $i => $s) { $u = $names[$s['uid']]; ?>
    <div class="col-md-4"><a href="<?= $e($qs(['staff' => $s['uid']])); ?>#detail" class="card border-0 shadow-sm text-decoration-none text-reset h-100"><div class="card-body py-2 d-flex align-items-center gap-3">
        <?= an_avatar(!empty($u['photo']) ? '../../assets/uploads/users/' . rawurlencode(basename((string) $u['photo'])) : null, $s['name'], 44, ['#E6A400', '#8A90A3', '#B5651D'][$i]); ?>
        <div class="min-w-0"><div class="small text-muted"><?= ['1st', '2nd', '3rd'][$i]; ?></div><div class="fw-semibold text-truncate"><?= $e($s['name']); ?></div>
            <div class="small"><strong><?= (int) $s['n']; ?></strong> customer<?= $s['n'] === 1 ? '' : 's'; ?><?= $s['corp'] ? ' · ' . (int) $s['corp'] . ' corporate' : ''; ?><?= $s['pct'] !== null ? ' · <span class="' . ($s['pct'] >= 100 ? 'text-success' : 'text-muted') . '">' . $s['pct'] . '% of target</span>' : ''; ?></div></div>
    </div></a></div><?php } ?>
</div>
<?php } ?>
<div class="row g-3 mb-3">
    <div class="col-lg-6"><?php an_chart_card('srRank', 'Customers registered per staff member', 'Individual and Corporate', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('srTrend', 'Registrations per month', 'Top 5 staff members and the others', 280); ?></div>
</div>
<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 d-flex justify-content-between align-items-center"><span class="fw-semibold">Ranking</span><span class="small text-muted">Targets come from each staff member's KPI "New customers registered" (KPI module), for this period.</span></div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0" style="font-size:13px;">
        <thead><tr class="table-light"><th class="ps-3">#</th><th>Staff member</th><th class="text-end">Individual</th><th class="text-end">Corporate</th><th class="text-end">Total</th><th class="text-end">Share</th><th class="text-end">Target</th><th style="min-width:140px">Achievement</th><th></th></tr></thead>
        <tbody>
        <?php $i = 0; foreach ($staff as $s) { $i += $s['n'] > 0 ? 1 : 0; ?>
        <tr<?= $staffSel === $s['uid'] ? ' class="table-primary"' : ''; ?>><td class="ps-3"><?= $s['n'] > 0 ? $i : '—'; ?></td>
            <td><a href="<?= $e($qs(['staff' => $s['uid']])); ?>#detail"><?= $e($s['name']); ?></a><?= (int) ($names[$s['uid']]['is_active'] ?? 1) ? '' : ' <span class="badge bg-secondary">inactive</span>'; ?></td>
            <td class="text-end"><?= (int) $s['ind']; ?></td><td class="text-end"><?= (int) $s['corp']; ?></td><td class="text-end fw-semibold"><?= (int) $s['n']; ?></td>
            <td class="text-end"><?= $total ? round($s['n'] / $total * 100, 1) : 0; ?>%</td><td class="text-end"><?= $e($fmtT($s['target'])); ?></td>
            <td><?php if ($s['pct'] !== null) { $w = min(100, $s['pct']); ?><div class="d-flex align-items-center gap-2"><div class="progress flex-grow-1" style="height:6px"><div class="progress-bar <?= $s['pct'] >= 100 ? 'bg-success' : ($s['pct'] >= 70 ? 'bg-primary' : 'bg-warning'); ?>" style="width:<?= $w; ?>%"></div></div><span class="small"><?= $s['pct']; ?>%</span></div><?php } else { ?><span class="small text-muted">No target</span><?php } ?></td>
            <td class="text-end pe-3 text-nowrap"><?php if (access_can('kpi.create', $conn)) { ?><a class="small" href="<?= $s['kpi'] ? '../kpi/kpis.php?edit=' . (int) $s['kpi'] : '../kpi/kpis.php?preset=customer_registrations&user_id=' . (int) $s['uid']; ?>"><?= $s['kpi'] ? 'Edit target' : 'Set a target'; ?></a><?php } ?></td></tr>
        <?php } ?>
        <?php if ($unrec['n']) { ?><tr class="text-muted<?= $staffSel === -1 ? ' table-primary' : ''; ?>"><td class="ps-3">—</td><td><a class="text-muted" href="<?= $e($qs(['staff' => -1])); ?>#detail">Not recorded</a> <span class="small">(registered before it was recorded)</span></td><td class="text-end"><?= $unrec['n'] - $unrec['corp']; ?></td><td class="text-end"><?= $unrec['corp']; ?></td><td class="text-end"><?= $unrec['n']; ?></td><td class="text-end"><?= $total ? round($unrec['n'] / $total * 100, 1) : 0; ?>%</td><td></td><td></td><td></td></tr><?php } ?>
        <?php if (!$staff && !$unrec['n']) { ?><tr><td colspan="9" class="ps-3 text-muted py-3">No customer was registered in this period.</td></tr><?php } ?>
        </tbody>
        <?php if ($total) { ?><tfoot><tr class="fw-semibold"><td></td><td>Total</td><td class="text-end"><?= $total - $totalCorp; ?></td><td class="text-end"><?= $totalCorp; ?></td><td class="text-end"><?= $total; ?></td><td class="text-end">100%</td><td colspan="3"></td></tr></tfoot><?php } ?>
    </table></div>
</div></div>
<?php if ($staffSel !== 0) { $dn = $staffSel === -1 ? 'Not recorded' : ($names[$staffSel]['names'] ?? 'Staff member'); ?>
<div class="card border-0 shadow-sm mb-3" id="detail"><div class="card-body p-0">
    <div class="p-2 d-flex justify-content-between align-items-center"><span class="fw-semibold">Customers registered by <?= $e($dn); ?> (<?= count($detail); ?>)</span><a class="small" href="<?= $e($qs([])); ?>">Close</a></div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0" style="font-size:13px;">
        <thead><tr class="table-light"><th class="ps-3">Registered</th><th>Customer</th><th>Type</th><th>Phone</th><th>Branch</th><th>How it is known</th></tr></thead>
        <tbody><?php foreach ($detail as $d) { ?><tr><td class="ps-3 text-nowrap"><?= $e(substr((string) $d['registered_at'], 0, 16)); ?></td><td><a href="view.php?id=<?= (int) $d['id']; ?>"><?= $e($d['name']); ?></a></td>
            <td><?= $e(cp_type($d)); ?></td><td class="text-nowrap"><?= $e($d['phone']); ?></td><td><?= $e($d['branch_id'] !== null ? cr_branch_name($conn, (int) $d['branch_id']) : '—'); ?></td><td class="small text-muted"><?= $e(cr_staff_basis_label($d['staff_basis'])); ?></td></tr><?php } ?>
        <?php if (!$detail) { ?><tr><td colspan="6" class="ps-3 text-muted py-3">None in this period.</td></tr><?php } ?></tbody>
    </table></div>
</div></div>
<?php } ?>
<?php an_js(); ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') { return; }
    var st = <?= json_encode(array_map(function ($s) { return [$s['name'], $s['ind'], $s['corp']]; }, array_slice($ranked, 0, 15)), JSON_HEX_TAG); ?>;
    new Chart(document.getElementById('srRank'), { type: 'bar', data: { labels: st.map(function (x) { return x[0]; }), datasets: [
        { label: 'Individual', data: st.map(function (x) { return x[1]; }), backgroundColor: '#1E2FE0' }, { label: 'Corporate', data: st.map(function (x) { return x[2]; }), backgroundColor: '#0FA968' }] },
        options: { indexAxis: 'y', maintainAspectRatio: false, scales: { x: { stacked: true, beginAtZero: true, ticks: { precision: 0 } }, y: { stacked: true } } } });
    var keys = <?= json_encode(array_keys($months)); ?>, labels = <?= json_encode(array_values($months)); ?>, trend = <?= json_encode($trend, JSON_HEX_TAG); ?>;
    var nm = <?= json_encode(array_map(function ($id) use ($names) { return $names[$id]['names']; }, array_combine($topIds, $topIds) ?: []), JSON_HEX_TAG); ?>;
    var ds = Object.keys(trend).map(function (k, i) { var c = k === 'other' ? '#C5CAD6' : rmPalette[i % rmPalette.length]; return { label: k === 'other' ? 'Others / not recorded' : (nm[k] || k), data: keys.map(function (m) { return trend[k][m] || 0; }), backgroundColor: c, borderColor: c }; });
    new Chart(document.getElementById('srTrend'), { type: 'bar', data: { labels: labels, datasets: ds }, options: { maintainAspectRatio: false, scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } } } } });
});
</script>
<?php include '../../includes/footer.php'; ?>