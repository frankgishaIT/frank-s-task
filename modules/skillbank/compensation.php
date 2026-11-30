<?php
/**
 * NEW FILE: modules/skillbank/compensation.php — SALARY REVIEW & PROMOTION RECOMMENDATIONS (skillbank.compensation).
 * Evidence from monthly performance reports, verified / workplace-proven skills and their use in reviewed tasks, responsibilities
 * (high-priority work, successful stretch assignments), reliability and KPIs. SkillBank recommends with its evidence;
 * management decides and the decision is recorded. Nothing changes payroll automatically: a salary change is made in Employees.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_perf.php';
sb_require($conn, 'compensation');
sbp_ensure($conn);
$uid = (int) ($_GET['user'] ?? 0);
$months = in_array((int) ($_GET['m'] ?? 6), [3, 6, 12], true) ? (int) ($_GET['m'] ?? 6) : 6;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
$money = function ($v) { return 'RWF ' . number_format((float) $v, 0); };
if (!$uid) {
    sb_tabs($conn, 'compensation.php', 'Salary & promotion recommendations', 'Evidence-based recommendations; management makes the final decision');
    $fr = (string) ($_GET['rec'] ?? '');
    $rows = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id FROM users WHERE is_active = 1 ORDER BY names'), MYSQLI_ASSOC) as $u) {
        $e = sbp_comp_evidence($conn, (int) $u['id'], $months);
        if ($fr !== '' && !in_array($fr, $e['recommendations'], true)) { continue; }
        $rows[] = $e;
    }
    $total = count($rows);
    [$page, $per, $off] = tk_paging($total);
    $recTypes = ['Consider salary review', 'Consider promotion or additional responsibilities', 'Special assignment', 'Use verified skills more', 'Professional development', 'Management review of performance', 'No change recommended now', 'Not enough evidence yet'];
    ?>
    <form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
        <select name="m" class="form-select form-select-sm" style="max-width:150px"><?php foreach ([3, 6, 12] as $m) { ?><option value="<?= $m; ?>"<?= $months === $m ? ' selected' : ''; ?>>Last <?= $m; ?> months</option><?php } ?></select>
        <select name="rec" class="form-select form-select-sm" style="max-width:300px"><option value="">All recommendations</option><?php foreach ($recTypes as $t) { ?><option<?= $fr === $t ? ' selected' : ''; ?>><?= sb_e($t); ?></option><?php } ?></select>
        <button class="btn btn-outline-primary btn-sm">Show</button></form>
    <div class="sb-card">
    <?php if (!$rows) { ?><div class="sb-muted text-center py-3">No employee matches.</div><?php } else { ?>
    <div class="table-responsive"><table class="table sb-tbl mb-0"><tr><th>Employee</th><th class="text-end">Avg score</th><th class="text-end">KPI</th><th class="text-end">Verified / proven</th><th class="text-end">Skill uses</th><th>Recommendation</th><th></th></tr>
    <?php foreach (array_slice($rows, $off, $per) as $e) { $v = $e['evidence']; ?>
        <tr><td class="fw-semibold"><?= sb_e($e['user']['names']); ?><div class="sb-muted"><?= sb_e(($e['user']['department'] ?? '') . ' · ' . $v['months'] . ' monthly report(s)'); ?></div></td>
            <td class="text-end"><?= $v['avg_score'] ?? '—'; ?></td><td class="text-end"><?= $v['kpi'] !== null ? $v['kpi'] . '%' : '—'; ?></td><td class="text-end"><?= $v['verified']; ?> / <?= $v['proven']; ?></td><td class="text-end"><?= $v['utilisation']; ?></td>
            <td class="small"><?= sb_e(implode(' · ', $e['recommendations'])); ?></td><td class="text-end"><a href="?user=<?= (int) $e['user']['id']; ?>&m=<?= $months; ?>" class="btn btn-outline-primary btn-sm py-0">Evidence</a></td></tr>
    <?php } ?></table></div><?= tk_nav($total, $page, $per, 'employees'); ?><?php } ?>
    </div>
    <div class="sb-card sb-legend">Rules: a salary review is suggested only for sustained high performance (average ≥ 80 over at least 3 monthly reports) <b>with skills actually used at work</b> and KPIs on track —
        possessing many skills alone never triggers it. Promotion / additional responsibilities also needs high-priority work or successful stretch assignments and workplace-proven skills.
        Budget and salary structure are for management to apply when deciding.</div>
    <?php
    include __DIR__ . '/../../includes/footer.php';
    exit;
}
$e = sbp_comp_evidence($conn, $uid, $months);
if (!$e['user']) { sb_go('compensation.php', 'error', 'Employee not found.'); }
$v = $e['evidence'];
$hist = mysqli_fetch_all(mysqli_query($conn, "SELECT c.*, u.names FROM sb_comp_decisions c LEFT JOIN users u ON u.id = c.decided_by WHERE c.user_id = $uid ORDER BY c.id DESC"), MYSQLI_ASSOC);
$reps = mysqli_fetch_all(mysqli_query($conn, "SELECT id, period_start, period_end, score, status_label FROM sb_perf_reports WHERE user_id = $uid AND period_type = 'monthly' ORDER BY period_start DESC LIMIT 12"), MYSQLI_ASSOC);
$skills = mysqli_fetch_all(mysqli_query($conn, "SELECT ps.id, ps.status, ps.verified_level, s.name FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id WHERE ps.person_type = 'employee' AND ps.person_id = $uid AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven') ORDER BY s.name"), MYSQLI_ASSOC);
sb_tabs($conn, 'compensation.php', 'Recommendation: ' . $e['user']['names'], trim(($e['user']['department'] ?? '') . ' · ' . $e['user']['role'], ' ·'));
?>
<div class="mb-2"><a href="compensation.php?m=<?= $months; ?>" class="small text-decoration-none">← All employees</a></div>
<div class="row g-3">
<div class="col-xl-7">
<div class="sb-card"><h6>Recommendation (last <?= $months; ?> months)</h6>
    <?php foreach ($e['recommendations'] as $i => $rec) { ?><div class="mb-1"><b><?= sb_e($rec); ?></b><div class="small text-muted"><?= sb_e($e['why'][$i] ?? ''); ?></div></div><?php } ?>
    <div class="sb-legend mt-1">SkillBank recommends; management decides. Many skills alone never raise a recommendation.</div></div>
<div class="sb-card"><h6>Evidence</h6><table class="table sb-tbl mb-0">
    <tr><th style="width:45%">Monthly reports</th><td><?= $v['months']; ?> · average score <?= $v['avg_score'] ?? '—'; ?><?= $v['risk_months'] ? ' · ' . $v['risk_months'] . ' below 50' : ''; ?></td></tr>
    <tr><th>KPI achievement (avg)</th><td><?= $v['kpi'] !== null ? $v['kpi'] . '%' : '—'; ?></td></tr>
    <tr><th>Task quality &amp; timeliness (avg)</th><td><?= $v['tasks'] ?? '—'; ?></td></tr>
    <tr><th>Attendance &amp; reliability (avg)</th><td><?= $v['attendance'] ?? '—'; ?></td></tr>
    <tr><th>Verified competencies</th><td><?= $v['verified']; ?> (<?= $v['proven']; ?> workplace proven)</td></tr>
    <tr><th>Actual use of skills</th><td><?= $v['utilisation']; ?> skill use(s) in reviewed tasks</td></tr>
    <tr><th>Responsibilities</th><td><?= $v['high_tasks']; ?> high-priority task(s) approved · <?= $v['stretch_ok']; ?> successful assignment(s) beyond verified skills</td></tr>
    <tr><th>Current monthly salary</th><td><?= $money($v['salary']); ?></td></tr>
</table></div>
<div class="row g-3"><div class="col-md-6"><div class="sb-card h-100"><h6>Monthly reports</h6>
    <?php if (!$reps) { ?><div class="sb-muted">None yet.</div><?php } foreach ($reps as $r) { ?><div class="d-flex justify-content-between small border-bottom py-1"><a href="report.php?id=<?= (int) $r['id']; ?>"><?= date('M Y', strtotime($r['period_start'])); ?></a><span><?= $r['score'] !== null ? number_format((float) $r['score'], 0) : '—'; ?> <?= sbp_pill($r['status_label']); ?></span></div><?php } ?></div></div>
<div class="col-md-6"><div class="sb-card h-100"><h6>Verified skills</h6>
    <?php if (!$skills) { ?><div class="sb-muted">None.</div><?php } foreach ($skills as $s) { ?><div class="d-flex justify-content-between small border-bottom py-1"><a href="ps.php?id=<?= (int) $s['id']; ?>"><?= sb_e($s['name']); ?></a><span><?= sb_pill($s['status']); ?></span></div><?php } ?></div></div></div>
</div>
<div class="col-xl-5">
<div class="sb-card"><h6>Management decision</h6>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="comp_decide"><input type="hidden" name="user" value="<?= $uid; ?>"><input type="hidden" name="months" value="<?= $months; ?>">
    <div class="mb-1"><label>About *</label><select name="kind" class="form-select" required><option value="">Choose…</option><?php foreach (['Salary review', 'Promotion', 'Additional responsibilities', 'Special assignment', 'Professional development', 'Performance review'] as $k) { ?><option><?= $k; ?></option><?php } ?></select></div>
    <div class="mb-1"><label>Decision *</label><select name="decision" class="form-select" required><option value="">Choose…</option><option>Approved</option><option>Declined</option><option>Deferred</option></select></div>
    <div class="row g-1"><div class="col-6"><label>New monthly amount (if salary)</label><input name="amount" inputmode="numeric" class="form-control"></div><div class="col-6"><label>Effective from</label><input type="date" name="effective" class="form-control"></div></div>
    <div class="mb-1 mt-1"><label>Note * (budget, salary structure, conditions)</label><textarea name="note" class="form-control" rows="3" required maxlength="2000"></textarea></div>
    <button class="btn btn-primary btn-sm">Record decision</button></form>
<div class="sb-muted mt-1">The evidence shown here is saved with the decision. An approved salary change is then applied in <a href="../users/edit.php?id=<?= $uid; ?>">Employees</a> (payroll is not changed automatically).</div></div>
<div class="sb-card"><h6>Decision history</h6>
<?php if (!$hist) { ?><div class="sb-muted">None.</div><?php } foreach ($hist as $h) { ?><div class="small border-bottom py-1"><b><?= sb_e($h['kind']); ?>: <?= sb_e($h['decision']); ?></b><?= $h['amount'] !== null ? ' · ' . $money($h['amount']) : ''; ?><?= $h['effective'] ? ' from ' . date('d M Y', strtotime($h['effective'])) : ''; ?>
    <div><?= sb_e($h['note']); ?></div><div class="sb-muted"><?= sb_e($h['names']); ?> · <?= date('d M Y', strtotime($h['created_at'])); ?> · recommendation then: <?= sb_e($h['recommendation']); ?></div></div><?php } ?>
</div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>