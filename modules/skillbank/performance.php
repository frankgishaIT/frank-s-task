<?php
/**
 * NEW FILE: modules/skillbank/performance.php — EMPLOYEE PERFORMANCE REPORTS.
 * Every employee: their own weekly and monthly reports (private). skillbank.reports: every employee's latest reports for a
 * period, generate / regenerate reports. Reports are generated automatically each week and month (sbp_auto) and archived.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_perf.php';
sb_require($conn, 'view');
sbp_ensure($conn);
try { sbp_auto($conn); } catch (Throwable $e) { error_log('sbp_auto: ' . $e->getMessage()); }
$me = $SB_ME;
$mgr = sbc($conn, 'reports');
$type = ($_GET['type'] ?? 'weekly') === 'monthly' ? 'monthly' : 'weekly';
$mine = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sb_perf_reports WHERE user_id = $me AND period_type = '$type' ORDER BY period_start DESC LIMIT 26"), MYSQLI_ASSOC);
if ($mgr) {
    $def = $type === 'monthly' ? date('Y-m-01', strtotime('first day of last month')) : date('Y-m-d', strtotime('monday last week'));
    $pIn = (string) ($_GET['p'] ?? ''); if (preg_match('/^\d{4}-\d{2}$/', $pIn)) { $pIn .= '-01'; }
    [$ps, $pe] = sbp_period($type, preg_match('/^\d{4}-\d{2}-\d{2}$/', $pIn) ? $pIn : $def);
    $fd = (int) ($_GET['dep'] ?? 0);
    $where = 'u.is_active = 1' . ($fd ? ' AND u.department_id = ' . $fd : '');
    $fs = (string) ($_GET['st'] ?? '');
    if (isset(SBP_STATUS[$fs])) { $where .= " AND r.status_label = '" . mysqli_real_escape_string($conn, $fs) . "'"; } elseif ($fs === 'none') { $where .= ' AND r.id IS NULL'; }
    $from = "FROM users u LEFT JOIN departments d ON d.id = u.department_id LEFT JOIN sb_perf_reports r ON r.user_id = u.id AND r.period_type = '$type' AND r.period_start = '$ps' WHERE $where";
    $total = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) $from"))[0];
    [$page, $per, $off] = tk_paging($total);
    [$col, $dir] = tk_sort(['name' => 'u.names', 'score' => 'r.score', 'dep' => 'd.name'], 'name');
    $team = mysqli_fetch_all(mysqli_query($conn, "SELECT u.id uid, u.names, d.name department, r.id, r.score, r.status_label, r.profile, r.generated_at, r.data $from ORDER BY $col $dir LIMIT $per OFFSET $off"), MYSQLI_ASSOC);
    $dist = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT r.status_label s, COUNT(*) n FROM sb_perf_reports r JOIN users u ON u.id = r.user_id WHERE u.is_active = 1 AND r.period_type = '$type' AND r.period_start = '$ps' GROUP BY r.status_label"), MYSQLI_ASSOC) as $x) { $dist[$x['s'] ?? ''] = (int) $x['n']; }
    $deps = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments ORDER BY name'), MYSQLI_ASSOC), 'name', 'id');
}
if ($mgr && ($_GET['export'] ?? '') === 'pdf') { // NEW: PDF of every employee's report for the period
    require_once __DIR__ . '/../../includes/report_kit.php';
    $all = mysqli_fetch_all(mysqli_query($conn, "SELECT u.names, d.name department, r.score, r.status_label, r.profile, r.data $from ORDER BY u.names"), MYSQLI_ASSOC);
    $prow = array_map(function ($t) { $d = $t['data'] ? json_decode($t['data'], true) : []; $g = $d['guidance'] ?? [];
        return [$t['names'], $t['department'] ?? '—', $t['profile'] ?? '—', $t['score'] !== null ? (float) $t['score'] : '', $t['status_label'] ?: ($t['data'] ? 'Not enough data' : 'No report'), mb_strimwidth((string) ($g['avoid'][0] ?? ($g['improve'][0] ?? ($g['maintain'][0] ?? ''))), 0, 90, '…')]; }, $all);
    $sc = array_values(array_filter(array_column($prow, 3), 'is_float'));
    rk_pdf('Employee Performance — ' . sbp_period_label($type, $ps, $pe), [['Period', sbp_period_label($type, $ps, $pe)], ['Department', $fd ? ($deps[$fd] ?? '') : 'All']],
        ['Employee', 'Department', 'Profile', 'Score', 'Status', 'Main point'], $prow, null,
        ['Average score: ' . ($sc ? round(array_sum($sc) / count($sc), 1) : '—') . ' over ' . count($sc) . ' scored report(s).', 'Status is a performance-management indicator, never an automatic decision about employment, pay or discipline. Private: authorised management only.'],
        'performance-' . $type . '-' . $ps);
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'performance.php', 'Performance reports', 'Weekly and monthly reports from attendance, tasks, KPIs, sales, customers and skills — private to the employee and authorised managers');
?>
<div class="d-flex gap-2 mb-2"><a href="?type=weekly" class="btn btn-sm <?= $type === 'weekly' ? 'btn-primary' : 'btn-outline-primary'; ?>">Weekly</a><a href="?type=monthly" class="btn btn-sm <?= $type === 'monthly' ? 'btn-primary' : 'btn-outline-primary'; ?>">Monthly</a>
    <?php if (sbc($conn, 'settings')) { ?><a href="perf_settings.php" class="btn btn-link btn-sm ms-auto">Scoring settings</a><?php } ?></div>
<div class="row g-3">
<div class="<?= $mgr ? 'col-xl-4' : 'col-12'; ?>"><div class="sb-card"><h6>My <?= $type; ?> reports</h6>
<?php if (!$mine) { ?><div class="sb-muted">No report yet. The first one is prepared automatically after the end of the <?= $type === 'weekly' ? 'week' : 'month'; ?>.</div><?php } ?>
<?php foreach ($mine as $r) { ?><a href="report.php?id=<?= (int) $r['id']; ?>" class="d-flex justify-content-between align-items-center border-bottom py-1 text-decoration-none text-reset">
    <span class="small"><?= sb_e(sbp_period_label($type, $r['period_start'], $r['period_end'])); ?><?= $r['seen_at'] ? '' : ' <span class="sb-pill" style="background:#1E2FE0;color:#fff">new</span>'; ?></span>
    <span class="text-nowrap"><b><?= $r['score'] !== null ? number_format((float) $r['score'], 0) : '—'; ?></b> <?= sbp_pill($r['status_label']); ?></span></a><?php } ?>
</div></div>
<?php if ($mgr) { ?>
<div class="col-xl-8"><div class="sb-card">
<form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get"><input type="hidden" name="type" value="<?= $type; ?>">
    <div><label class="small text-muted d-block"><?= $type === 'weekly' ? 'Week of' : 'Month'; ?></label><input type="<?= $type === 'weekly' ? 'date' : 'month'; ?>" name="p" value="<?= $type === 'weekly' ? sb_e($ps) : substr($ps, 0, 7); ?>" class="form-control form-control-sm"></div>
    <select name="dep" class="form-select form-select-sm" style="max-width:180px"><option value="">All departments</option><?php foreach ($deps as $id => $d) { ?><option value="<?= $id; ?>"<?= $fd === $id ? ' selected' : ''; ?>><?= sb_e($d); ?></option><?php } ?></select>
    <select name="st" class="form-select form-select-sm" style="max-width:190px"><option value="">All statuses</option><?php foreach (array_keys(SBP_STATUS) as $s) { ?><option<?= $fs === $s ? ' selected' : ''; ?>><?= $s; ?></option><?php } ?><option value="none"<?= $fs === 'none' ? ' selected' : ''; ?>>No report yet</option></select>
    <button class="btn btn-outline-primary btn-sm">Show</button>
    <a class="btn btn-outline-primary btn-sm" target="_blank" href="?<?= sb_e(http_build_query(array_merge($_GET, ['type' => $type, 'p' => $ps, 'export' => 'pdf']))); ?>"><i class="bi bi-file-earmark-pdf"></i> PDF</a><a class="btn btn-outline-primary btn-sm" href="?<?= sb_e(http_build_query(array_merge($_GET, ['type' => $type, 'p' => $ps, 'export' => 'pdf', 'format' => 'xlsx']))); ?>"><i class="bi bi-file-earmark-excel"></i> Excel</a></form>
<div class="d-flex flex-wrap gap-2 mb-2 align-items-center"><b class="small"><?= sb_e(sbp_period_label($type, $ps, $pe)); ?>:</b>
    <?php foreach (array_keys(SBP_STATUS) as $s) { ?><span class="small"><?= sbp_pill($s); ?> <?= $dist[$s] ?? 0; ?></span><?php } ?><span class="small"><?= sbp_pill(null); ?> <?= $dist[''] ?? 0; ?></span>
    <form method="post" action="action.php" class="ms-auto"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="perf_generate_all"><input type="hidden" name="type" value="<?= $type; ?>"><input type="hidden" name="start" value="<?= $ps; ?>">
        <button class="btn btn-outline-secondary btn-sm py-0" onclick="return confirm('Generate or refresh the reports of all active employees for this period?')">Generate / refresh all</button></form></div>
<?php if (!$team) { ?><div class="sb-muted text-center py-3">No employee matches.</div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"><tr><?= tk_th('Employee', 'name'); ?><?= tk_th('Department', 'dep'); ?><?= tk_th('Score', 'score', 'text-end'); ?><th>Status</th><th>Main point</th><th></th></tr>
<?php foreach ($team as $t) { $d = $t['data'] ? json_decode($t['data'], true) : null; $g = $d['guidance'] ?? []; $point = $g['avoid'][0] ?? ($g['improve'][0] ?? ($g['maintain'][0] ?? '')); ?>
    <tr><td class="fw-semibold"><?= sb_e($t['names']); ?></td><td class="small"><?= sb_e($t['department'] ?? '—'); ?></td>
        <td class="text-end fw-bold"><?= $t['id'] ? ($t['score'] !== null ? number_format((float) $t['score'], 0) : '—') : ''; ?></td><td><?= $t['id'] ? sbp_pill($t['status_label']) : '<span class="sb-muted">no report</span>'; ?><?= !empty($d['sustained_risk']) ? '<div class="small text-danger">management review recommended</div>' : ''; ?></td>
        <td class="small text-muted"><?= sb_e(mb_strimwidth($point, 0, 80, '…')); ?></td>
        <td class="text-end text-nowrap"><?php if ($t['id']) { ?><a href="report.php?id=<?= (int) $t['id']; ?>" class="btn btn-outline-primary btn-sm py-0">Open</a><?php } else { ?>
            <form method="post" action="action.php" class="d-inline"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="perf_generate"><input type="hidden" name="user" value="<?= (int) $t['uid']; ?>"><input type="hidden" name="type" value="<?= $type; ?>"><input type="hidden" name="start" value="<?= $ps; ?>"><button class="btn btn-link btn-sm p-0">Generate</button></form><?php } ?></td></tr>
<?php } ?></table></div>
<?= tk_nav($total, $page, $per, 'employees'); ?><?php } ?>
</div></div>
<?php } ?>
</div>
<div class="sb-card sb-legend mt-2"><b>How the score works.</b> Each dimension is scored 0–100 from existing records; the overall score is the weighted average of the dimensions that apply to the employee's
    profile (department). A dimension that does not apply, or has no data, never counts as poor performance; when less than 30% of the weight can be measured there is no overall score.
    Approved leave is excused. Supervisors can add context. The status is a performance-management indicator, never an automatic decision about employment, pay or discipline.</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>