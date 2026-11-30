<?php
/**
 * NEW FILE: modules/skillbank/index.php — RM SKILLBANK overview.
 * Everyone: their own summary and what to do next. With skillbank.profiles: company capability — skills nobody has
 * verified (missing), skills only one person has (dependency), reassessments due, audit progress, verification workload.
 */
require __DIR__ . '/common.php';
sb_require($conn, 'view');
$me = $SB_ME;
$c = sb_person_counts($conn, 'employee', $me);
$mgmt = sbc($conn, 'profiles');
$cats = sb_categories($conn);
if ($mgmt) {
    $cap = sb_capability($conn);
    $missing = array_values(array_filter($cap, function ($r) { return (int) $r['confirmed'] === 0; }));
    $single = array_values(array_filter($cap, function ($r) { return (int) $r['confirmed'] === 1; }));
    $emp = (int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM users WHERE is_active = 1'))[0];
    $withProfile = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(DISTINCT ps.person_id) FROM sb_person_skills ps JOIN users u ON u.id = ps.person_id WHERE ps.person_type = 'employee' AND u.is_active = 1"))[0];
    $audited = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_audits a JOIN users u ON u.id = a.user_id WHERE a.status = 'Completed' AND u.is_active = 1"))[0];
    $st = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT ps.status, COUNT(*) n FROM sb_person_skills ps JOIN users u ON u.id = ps.person_id WHERE ps.person_type = 'employee' AND u.is_active = 1 GROUP BY ps.status"), MYSQLI_ASSOC) as $r) { $st[$r['status']] = (int) $r['n']; }
    $pendingV = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_assessments WHERE verification = 'Pending'"))[0];
    $openReq = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_requests WHERE status = 'Open'"))[0];
    $soon = date('Y-m-d', strtotime('+30 days'));
    $due = mysqli_fetch_all(mysqli_query($conn, "SELECT ps.id, ps.next_reassess, ps.expires_at, s.name skill, u.names FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id JOIN users u ON u.id = ps.person_id
        WHERE ps.person_type = 'employee' AND u.is_active = 1 AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven')
        AND ((ps.next_reassess IS NOT NULL AND ps.next_reassess <= '$soon') OR (ps.expires_at IS NOT NULL AND ps.expires_at <= '$soon')) ORDER BY COALESCE(ps.expires_at, ps.next_reassess) LIMIT 10"), MYSQLI_ASSOC);
    $nSkills = count($cap);
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'index.php', 'RM SkillBank');
$kp = function ($v, $l, $s = '', $link = '') { return '<div class="col-6 col-md-4 col-xl-2"><div class="sb-k"><div class="l">' . $l . '</div><div class="v">' . ($link ? '<a class="text-reset text-decoration-none" href="' . $link . '">' . $v . '</a>' : $v) . '</div><div class="s">' . $s . '</div></div></div>'; };
?>
<div class="sb-card d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div><div class="fw-semibold">My skills</div><div class="small text-muted"><?= $c['confirmed']; ?> verified (<?= $c['proven']; ?> proven at work) · <?= $c['declared']; ?> declared only · <?= $c['pending']; ?> under assessment<?= $c['attention'] ? ' · <span class="text-danger">' . $c['attention'] . ' need reassessment</span>' : ''; ?></div></div>
    <a href="profile.php" class="btn btn-primary btn-sm"><?= $c['total'] ? 'Open my skills profile' : 'Declare my skills'; ?></a>
</div>
<?php if ($mgmt) { ?>
<div class="row g-2 mb-3">
    <?= $kp($withProfile . ' / ' . $emp, 'Employees with a profile', $emp ? round($withProfile / $emp * 100) . '%' : '', 'profiles.php'); ?>
    <?= $kp($audited, 'Audits completed', $emp ? round($audited / $emp * 100) . '% of employees' : '', sbc($conn, 'audit') ? 'audit.php' : ''); ?>
    <?= $kp(($st['Verified'] ?? 0) + ($st['Partially Verified'] ?? 0), 'Verified skills', ($st['Partially Verified'] ?? 0) . ' partially'); ?>
    <?= $kp($st['Workplace Proven'] ?? 0, 'Workplace proven', ''); ?>
    <?= $kp(($st['Declared'] ?? 0) + ($st['Not Verified'] ?? 0), 'Declared, not verified', ($st['Under Assessment'] ?? 0) . ' under assessment', 'verify.php'); ?>
    <?= $kp($pendingV + $openReq, 'Waiting for action', $pendingV . ' verifications · ' . $openReq . ' requests', 'verify.php'); ?>
</div>
<div class="row g-3">
<div class="col-lg-4"><div class="sb-card h-100"><h6>Skills missing from the company <span class="sb-muted">(<?= count($missing); ?> of <?= $nSkills; ?>)</span></h6>
    <div class="sb-legend mb-1">No active employee has these verified. Train, assess or recruit.</div>
    <?php if (!$nSkills) { ?><div class="sb-muted">No skills defined yet. <a href="skills.php">Skills taxonomy</a></div><?php } elseif (!$missing) { ?><div class="sb-muted">Every skill has at least one verified employee.</div><?php } ?>
    <?php foreach (array_slice($missing, 0, 12) as $r) { ?><div class="small border-bottom py-1 d-flex justify-content-between"><a href="skill.php?id=<?= (int) $r['id']; ?>" class="text-decoration-none"><?= sb_e($r['name']); ?></a>
        <span class="sb-muted"><?= (int) $r['unconfirmed'] ? (int) $r['unconfirmed'] . ' declared' : 'nobody declared'; ?></span></div><?php } ?>
    <?php if (count($missing) > 12) { ?><div class="sb-muted mt-1">+<?= count($missing) - 12; ?> more</div><?php } ?>
</div></div>
<div class="col-lg-4"><div class="sb-card h-100"><h6>Single-person dependency <span class="sb-muted">(<?= count($single); ?>)</span></h6>
    <div class="sb-legend mb-1">Only one verified employee — train a second person.</div>
    <?php if (!$single) { ?><div class="sb-muted">None.</div><?php } ?>
    <?php foreach (array_slice($single, 0, 12) as $r) { ?><div class="small border-bottom py-1"><a href="skill.php?id=<?= (int) $r['id']; ?>" class="text-decoration-none"><?= sb_e($r['name']); ?></a></div><?php } ?>
</div></div>
<div class="col-lg-4"><div class="sb-card h-100"><h6>Reassessments &amp; expiries (30 days)</h6>
    <?php if (!$due) { ?><div class="sb-muted">Nothing due.</div><?php } ?>
    <?php foreach ($due as $r) { $d = $r['expires_at'] && (!$r['next_reassess'] || $r['expires_at'] <= $r['next_reassess']) ? ['expires', $r['expires_at']] : ['reassess', $r['next_reassess']]; ?>
        <div class="small border-bottom py-1"><a href="ps.php?id=<?= (int) $r['id']; ?>" class="text-decoration-none"><?= sb_e($r['names']); ?> — <?= sb_e($r['skill']); ?></a>
        <span class="sb-muted"> · <?= $d[0]; ?> <?= date('d M Y', strtotime($d[1])); ?></span></div><?php } ?>
</div></div>
</div>
<?php } ?>
<div class="sb-card sb-legend mt-3"><b>Declared</b> = claimed · <b>Under Assessment</b> = being assessed · <b>Verified</b> / <b>Partially Verified</b> = assessed and approved by an authorised verifier ·
    <b>Workplace Proven</b> = verified and demonstrated through actual work · <b>Needs Reassessment</b> / <b>Expired</b> = the review or validity date has passed.
    SkillBank recommends; people decide. A matching skill is never by itself proof of anything about an employee.</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>