<?php
/**
 * NEW FILE: modules/skillbank/profile.php — EMPLOYEE SKILLS PROFILE, linked to the existing user record (users.id).
 * ?user=ID — own profile without it. Others' profiles need skillbank.profiles (or audit / assess / verify).
 * Declared, verified and workplace-proven skills are shown separately; training, requests, assessments and history follow.
 */
require __DIR__ . '/common.php';
sb_require($conn, 'view');
$uid = (int) ($_GET['user'] ?? $SB_ME) ?: $SB_ME;
$own = $uid === $SB_ME;
$staff = sbc($conn, 'profiles') || sbc($conn, 'audit') || sbc($conn, 'assess') || sbc($conn, 'verify');
if (!$own && !$staff) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
$u = mysqli_fetch_assoc(mysqli_query($conn, "SELECT u.*, d.name department FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = $uid"));
if (!$u) { sb_go('profiles.php', 'error', 'Employee not found.'); }
$canDeclare = $own || sbc($conn, 'audit');
$cats = sb_categories($conn);
$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT ps.*, s.name skill, s.required_level, s.category_id, s.is_active skill_active,
    (SELECT COUNT(*) FROM sb_evidence e WHERE e.person_skill_id = ps.id) evidence,
    (SELECT MAX(a.assessed_on) FROM sb_assessments a WHERE a.person_skill_id = ps.id) last_assessed,
    (SELECT COUNT(*) FROM sb_assessments a WHERE a.person_skill_id = ps.id AND a.verification = 'Pending') pending
    FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id WHERE ps.person_type = 'employee' AND ps.person_id = $uid ORDER BY s.name"), MYSQLI_ASSOC);
$groups = ['Workplace Proven' => [], 'Verified' => [], 'In progress / declared' => [], 'Needs attention' => []];
foreach ($rows as $r) {
    if ($r['status'] === 'Workplace Proven') { $groups['Workplace Proven'][] = $r; }
    elseif (in_array($r['status'], ['Verified', 'Partially Verified'], true)) { $groups['Verified'][] = $r; }
    elseif (in_array($r['status'], ['Needs Reassessment', 'Expired'], true)) { $groups['Needs attention'][] = $r; }
    else { $groups['In progress / declared'][] = $r; }
}
$c = sb_person_counts($conn, 'employee', $uid);
$taskUse = []; // NEW (phase 2): reviewed tasks where each skill was demonstrated
try { require_once __DIR__ . '/../../includes/sb_match.php'; sbm_ensure($conn);
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT skill_ids FROM sb_task_eval WHERE user_id = $uid AND outcome = 'Approved'"), MYSQLI_ASSOC) as $ev) { foreach (sb_ids($ev['skill_ids']) as $sid) { $taskUse[$sid] = ($taskUse[$sid] ?? 0) + 1; } } } catch (Throwable $e) { }
$audit = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sb_audits WHERE user_id = $uid"));
$reco = sb_training_recommendations($conn, $uid);
$lcCerts = []; // NEW (integration): RM Learning Centre certificates of this employee not yet in the training record
try { require_once __DIR__ . '/../../includes/rm_insights.php'; $lcCerts = ri_lc_certs($conn, $uid, true); } catch (Throwable $e) { error_log('lc certs: ' . $e->getMessage()); }
$training = mysqli_fetch_all(mysqli_query($conn, "SELECT t.*, s.name skill, c.title course FROM sb_training t LEFT JOIN sb_skills s ON s.id = t.skill_id LEFT JOIN lc_courses c ON c.id = t.lc_course_id
    WHERE t.user_id = $uid ORDER BY COALESCE(t.completed_on, t.created_at) DESC"), MYSQLI_ASSOC);
$requests = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, s.name skill FROM sb_requests r LEFT JOIN sb_person_skills ps ON ps.id = r.person_skill_id LEFT JOIN sb_skills s ON s.id = ps.skill_id
    WHERE r.user_id = $uid ORDER BY r.id DESC LIMIT 20"), MYSQLI_ASSOC);
$assess = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, s.name skill FROM sb_assessments a JOIN sb_person_skills ps ON ps.id = a.person_skill_id JOIN sb_skills s ON s.id = ps.skill_id
    WHERE ps.person_type = 'employee' AND ps.person_id = $uid ORDER BY a.id DESC LIMIT 30"), MYSQLI_ASSOC);
$names = sb_users($conn);
$courses = []; try { $courses = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, code, title FROM lc_courses ORDER BY title'), MYSQLI_ASSOC); } catch (Throwable $e) { }
$have = array_map('intval', array_column(array_filter($rows, function ($r) { return !in_array($r['status'], ['Declared', 'Not Verified'], true); }), 'skill_id'));

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, $own ? 'profile.php' : 'profiles.php', $own ? 'My skills profile' : 'Skills profile: ' . $u['names'], trim(($u['department'] ?? '') . ' · ' . $u['role'], ' ·'));
$kp = function ($v, $l, $s = '') { return '<div class="col-6 col-md"><div class="sb-k"><div class="l">' . $l . '</div><div class="v">' . $v . '</div><div class="s">' . $s . '</div></div></div>'; };
?>
<div class="row g-2 mb-3">
    <?= $kp($c['proven'], 'Workplace proven', 'shown through actual work'); ?>
    <?= $kp($c['confirmed'] - $c['proven'], 'Verified', 'assessed &amp; approved'); ?>
    <?= $kp($c['declared'], 'Declared only', 'not verified yet'); ?>
    <?= $kp($c['pending'], 'Under assessment', ''); ?>
    <?= $kp($c['attention'], 'Needs attention', 'reassessment / expired'); ?>
    <div class="col-12 col-md"><div class="sb-k"><div class="l">Initial skills audit</div><div class="v" style="font-size:1rem"><?= $audit ? sb_e($audit['status']) : 'Not started'; ?></div>
        <div class="s"><?= $audit && $audit['completed_at'] ? 'completed ' . date('d M Y', strtotime($audit['completed_at'])) : ''; ?><?php if (sbc($conn, 'audit')) { ?> <a href="audit.php?user=<?= $uid; ?>">open audit</a><?php } ?></div></div></div>
</div>

<div class="row g-3">
<div class="col-xl-8">
<div class="sb-card"><div class="d-flex justify-content-between align-items-center"><h6 class="mb-1">Skills</h6><span class="sb-legend">Only <b>Verified</b> and <b>Workplace Proven</b> skills count as confirmed. Declared skills are claims.</span></div>
<?php if (!$rows) { ?><div class="text-center text-muted small py-4"><?= $own ? 'Your profile has no skills yet. Declare the skills you have below; an authorised verifier will assess them.' : 'No skills recorded yet.' . (sbc($conn, 'audit') ? ' Use the skills audit to record them.' : ''); ?></div><?php } ?>
<?php foreach ($groups as $g => $list) { if (!$list) { continue; } ?>
    <div class="fw-semibold small mt-2 mb-1" style="color:#0B1A8C"><?= sb_e($g); ?> <span class="sb-muted">(<?= count($list); ?>)</span></div>
    <div class="table-responsive"><table class="table sb-tbl mb-1"><tr><th>Skill</th><th>Status</th><th>Declared</th><th>Verified level</th><th class="text-end">Tasks</th><th class="text-end">Evidence</th></tr>
    <?php foreach ($list as $r) { $due = $r['expires_at'] ?: $r['next_reassess']; ?>
        <tr><td><a href="ps.php?id=<?= (int) $r['id']; ?>" class="fw-semibold text-decoration-none"><?= sb_e($r['skill']); ?></a><div class="sb-muted"><?= sb_e($cats[(int) $r['category_id']]['path'] ?? ''); ?></div></td>
            <td><?= sb_pill($r['status']); ?><?= (int) $r['pending'] ? '<div class="sb-muted">waiting for verifier</div>' : ''; ?>
                <?= $due ? '<div class="sb-muted">' . ($r['expires_at'] ? 'expires ' : 'reassess ') . date('d M Y', strtotime($due)) . '</div>' : ''; ?><?= $r['last_assessed'] ? '<div class="sb-muted">assessed ' . date('d M Y', strtotime($r['last_assessed'])) . '</div>' : ''; ?></td><td class="small"><?= sb_level($r['declared_level'] !== null ? (int) $r['declared_level'] : null); ?></td>
            <td class="small"><?= sb_level($r['verified_level'] !== null ? (int) $r['verified_level'] : null); ?><div class="sb-muted">required <?= sb_level((int) $r['required_level']); ?></div></td>
            <td class="text-end small"><?= (int) ($taskUse[(int) $r['skill_id']] ?? 0); ?></td><td class="text-end small"><?= (int) $r['evidence']; ?></td></tr>
    <?php } ?></table></div>
<?php } ?>
</div>

<?php if ($canDeclare) { ?>
<div class="sb-card"><h6><?= $own ? 'Declare a skill' : 'Record a skill for ' . sb_e($u['names']) . ' (skills audit)'; ?></h6>
<form method="post" action="action.php" enctype="multipart/form-data" class="sb-form row g-2 align-items-end"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="declare"><input type="hidden" name="user" value="<?= $uid; ?>">
    <div class="col-md-4"><label>Skill *</label><?= sb_skill_select($conn, 'skill_id', $have, 'required'); ?></div>
    <div class="col-md-2"><label>Level *</label><?= sb_level_select('level', null, true, 'required'); ?></div>
    <div class="col-md-6"><label>Experience / how acquired</label><input name="note" class="form-control" maxlength="500" placeholder="e.g. 3 years preparing tax declarations at …"></div>
    <div class="col-md-6"><label>Supporting document (optional: certificate, sample — PDF/JPG/PNG, 5 MB)</label><input type="file" name="evidence" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>
    <div class="col-md-6"><button class="btn btn-primary btn-sm">Declare</button> <span class="sb-muted">A declared skill is not verified until an authorised verifier approves an assessment.</span></div>
</form>
<?php if (!sb_skill_options($conn)) { ?><div class="sb-muted mt-1">No skills are defined yet in the Skills taxonomy.</div><?php } ?>
</div>
<?php } ?>

<div class="sb-card"><h6>Assessment history</h6>
<?php if (!$assess) { ?><div class="sb-muted">No assessments yet.</div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"><tr><th>Date</th><th>Skill</th><th>Method</th><th>Result</th><th>Assessor</th><th>Verification</th></tr>
<?php foreach ($assess as $a) { ?><tr><td class="text-nowrap"><?= date('d M Y', strtotime($a['assessed_on'])); ?></td><td><a href="ps.php?id=<?= (int) $a['person_skill_id']; ?>" class="text-decoration-none"><?= sb_e($a['skill']); ?></a></td>
    <td class="small"><?= sb_e(SB_METHODS[$a['method']] ?? $a['method']); ?></td><td class="small"><?= sb_e($a['result']); ?><?= $a['level_awarded'] ? ' · ' . sb_level((int) $a['level_awarded']) : ''; ?></td>
    <td class="small"><?= sb_e($names[(int) $a['assessed_by']] ?? '—'); ?></td>
    <td class="small"><?= sb_e($a['verification']); ?><?= $a['verified_by'] ? ' · ' . sb_e($names[(int) $a['verified_by']] ?? '') : ''; ?><?= $a['status_after'] ? ' → ' . sb_pill($a['status_after']) : ''; ?></td></tr><?php } ?>
</table></div><?php } ?>
</div>
</div>

<div class="col-xl-4">
<div class="sb-card"><h6>Recommended training</h6>
<?php if (!$reco) { ?><div class="sb-muted">Nothing to recommend now.</div><?php } ?>
<?php foreach ($reco as $t) { ?><div class="border-bottom pb-1 mb-1"><div class="small fw-semibold"><?= sb_e($t['ps']['skill']); ?> <span class="sb-muted">· <?= sb_e($t['why']); ?></span></div>
    <?php foreach ($t['courses'] as $co) { ?><div class="small"><i class="bi bi-mortarboard"></i> <a href="../learning/course.php?id=<?= (int) $co['id']; ?>"><?= sb_e($co['code'] . ' · ' . $co['title']); ?></a></div><?php } ?>
    <?php foreach ($t['docs'] as $d) { ?><div class="small"><i class="bi bi-journal-text"></i> <a href="../library/document.php?id=<?= (int) $d['id']; ?>"><?= sb_e($d['title']); ?></a></div><?php } ?>
    <?php if (!$t['courses'] && !$t['docs']) { ?><div class="sb-muted">No course or SOP linked to this skill yet.</div><?php } ?></div><?php } ?>
<div class="sb-legend mt-1">Completing training does not verify a skill; the assessment does.</div>
</div>

<div class="sb-card"><h6>Training &amp; development</h6>
<?php if (!$training) { ?><div class="sb-muted mb-1">No training recorded.</div><?php } ?>
<?php foreach ($training as $t) { ?><div class="small border-bottom py-1"><span class="fw-semibold"><?= sb_e($t['title']); ?></span><?= $t['course'] ? ' <span class="sb-muted">(Learning Centre)</span>' : ''; ?>
    <div class="sb-muted"><?= sb_e(trim(($t['provider'] ?: '') . ($t['skill'] ? ' · ' . $t['skill'] : '') . ($t['completed_on'] ? ' · completed ' . date('d M Y', strtotime($t['completed_on'])) : ''), ' ·')); ?> <?= sb_evidence_link($t['evidence_ref']); ?></div></div><?php } ?>
<?php if ($lcCerts) { ?><div class="sb-muted mt-2">Found in RM Learning Centre (same phone or e-mail):</div>
<?php foreach ($lcCerts as $lc) { ?><div class="small d-flex justify-content-between align-items-center border-bottom py-1 gap-2"><span><span class="fw-semibold"><?= sb_e($lc['course_title']); ?></span> <span class="sb-muted">· <?= sb_e($lc['number']); ?><?= $lc['completed_on'] ? ' · ' . date('d M Y', strtotime($lc['completed_on'])) : ''; ?></span></span>
    <?php if ($canDeclare) { ?><form method="post" action="action.php" class="m-0"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="lc_import"><input type="hidden" name="user" value="<?= $uid; ?>"><input type="hidden" name="cert" value="<?= (int) $lc['id']; ?>"><button class="btn btn-link btn-sm p-0 text-nowrap">Add to training record</button></form><?php } ?></div><?php } ?>
<?php } ?>
<?php if ($canDeclare) { ?>
<button class="btn btn-link btn-sm px-0" type="button" data-bs-toggle="collapse" data-bs-target="#trNew">+ Record training</button>
<form id="trNew" class="collapse sb-form" method="post" action="action.php" enctype="multipart/form-data"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="training"><input type="hidden" name="user" value="<?= $uid; ?>">
    <div class="mb-1"><label>Training title *</label><input name="title" class="form-control" maxlength="200" required></div>
    <div class="mb-1"><label>RM Learning Centre course (if it was one)</label><select name="lc_course_id" class="form-select"><option value="">—</option><?php foreach ($courses as $co) { ?><option value="<?= (int) $co['id']; ?>"><?= sb_e($co['code'] . ' · ' . $co['title']); ?></option><?php } ?></select></div>
    <div class="mb-1"><label>Provider</label><input name="provider" class="form-control" maxlength="150"></div>
    <div class="mb-1"><label>Related skill</label><?= sb_skill_select($conn, 'skill_id'); ?></div>
    <div class="mb-1"><label>Completed on</label><input type="date" name="completed_on" class="form-control" max="<?= date('Y-m-d'); ?>"></div>
    <div class="mb-1"><label>Certificate (optional)</label><input type="file" name="evidence" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>
    <button class="btn btn-primary btn-sm">Save training</button></form>
<?php } ?>
</div>

<div class="sb-card"><h6>Requests &amp; corrections</h6>
<?php if (!$requests) { ?><div class="sb-muted">No requests.</div><?php } ?>
<?php foreach ($requests as $r) { ?><div class="small border-bottom py-1"><span class="sb-pill" style="background:<?= $r['status'] === 'Open' ? '#FFF4D6;color:#6B4E00' : '#F1F2F6;color:#5B6275'; ?>"><?= sb_e($r['status']); ?></span>
    <?= sb_e($r['kind'] === 'assessment' ? 'Assessment request' : 'Correction'); ?><?= $r['skill'] ? ' · ' . sb_e($r['skill']) : ''; ?><div><?= sb_e($r['body']); ?></div>
    <?php if ($r['response']) { ?><div class="sb-muted">Answer: <?= sb_e($r['response']); ?></div><?php } ?></div><?php } ?>
<?php if ($own) { ?>
<button class="btn btn-link btn-sm px-0" type="button" data-bs-toggle="collapse" data-bs-target="#rqNew">+ Request a correction</button>
<form id="rqNew" class="collapse sb-form" method="post" action="action.php"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="request"><input type="hidden" name="kind" value="correction">
    <div class="mb-1"><label>Which skill (optional)</label><select name="ps" class="form-select"><option value="">— the profile in general</option><?php foreach ($rows as $r) { ?><option value="<?= (int) $r['id']; ?>"><?= sb_e($r['skill']); ?></option><?php } ?></select></div>
    <div class="mb-1"><label>What is inaccurate? *</label><textarea name="body" class="form-control" rows="2" maxlength="1500" required></textarea></div>
    <button class="btn btn-primary btn-sm">Send to HR / verifiers</button></form>
<?php } ?>
</div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>