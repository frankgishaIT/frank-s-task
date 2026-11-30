<?php
/**
 * NEW FILE: modules/skillbank/application.php — ONE JOB APPLICATION: the applicant's information and documents, the skills they
 * declared (assessed and verified here during recruitment, like employees' skills), the decision steps, and hiring — which links
 * the application to the EXISTING employee account and moves the skill records onto it.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_recruit.php';
sb_require($conn, 'recruit');
sbr_ensure($conn);
$a = sbr_app($conn, (int) ($_GET['id'] ?? 0));
if (!$a) { sb_go('applications.php', 'error', 'Application not found.'); }
$id = (int) $a['id'];
$names = sb_users($conn);
$cats = sb_categories($conn);
$skills = mysqli_fetch_all(mysqli_query($conn, "SELECT ps.*, s.name skill, s.required_level, s.category_id FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id
    WHERE ps.person_type = 'candidate' AND ps.person_id = $id ORDER BY s.name"), MYSQLI_ASSOC);
$moved = $a['hired_user_id'] ? mysqli_fetch_all(mysqli_query($conn, "SELECT ps.id, ps.status, s.name skill FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id
    WHERE ps.person_type = 'employee' AND ps.person_id = " . (int) $a['hired_user_id'] . " AND ps.source = 'application'"), MYSQLI_ASSOC) : [];
$log = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sb_app_log WHERE app_id = $id ORDER BY id DESC"), MYSQLI_ASSOC);
$answers = json_decode((string) $a['answers'], true) ?: [];
$opp = sbr_opp($conn, (int) $a['opp_id']);
$required = sb_ids($opp['skill_ids'] ?? '');
$other = mysqli_fetch_all(mysqli_query($conn, "SELECT id, ref, title, status FROM (SELECT a.id, a.ref, o.title, a.status FROM sb_applications a JOIN sb_opportunities o ON o.id = a.opp_id
    WHERE a.phone_key = '" . mysqli_real_escape_string($conn, $a['phone_key']) . "' AND a.id <> $id) x"), MYSQLI_ASSOC);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'opportunities.php', $a['full_name'], $a['ref'] . ' · ' . $a['opp_title'] . ' (' . $a['opp_type'] . ')');
$f = function (?string $ref, string $label) { return $ref ? '<a href="file.php?ref=' . urlencode($ref) . '" target="_blank" class="btn btn-outline-primary btn-sm py-0 me-1"><i class="bi bi-paperclip"></i> ' . $label . '</a>' : ''; };
?>
<div class="mb-2"><a href="applications.php?opp=<?= (int) $a['opp_id']; ?>" class="small text-decoration-none">← Applications for <?= sb_e($a['opp_title']); ?></a> · <?= sbr_pill($a['status']); ?></div>
<div class="row g-3">
<div class="col-xl-7">
<div class="sb-card"><h6>Applicant</h6>
    <table class="table sb-tbl mb-2">
        <tr><th style="width:32%">Name</th><td><?= sb_e($a['full_name']); ?><?= $a['customer_id'] ? ' <a href="../customers/edit.php?id=' . (int) $a['customer_id'] . '" class="small">existing customer</a>' : ''; ?></td></tr>
        <tr><th>Telephone / email</th><td><?= sb_e($a['phone']); ?><?= $a['email'] ? ' · ' . sb_e($a['email']) : ''; ?></td></tr>
        <tr><th>Location</th><td><?= sb_e($a['location'] ?: '—'); ?></td></tr>
        <tr><th>Channel</th><td><?= $a['channel'] === 'portal' ? 'RM Customer Portal' : 'RM Learning Centre website'; ?> · <?= date('d M Y H:i', strtotime($a['created_at'])); ?></td></tr>
        <tr><th>Education &amp; background</th><td style="white-space:pre-line"><?= sb_e($a['education']); ?></td></tr>
        <tr><th>Work experience</th><td style="white-space:pre-line"><?= sb_e($a['experience'] ?: '—'); ?></td></tr>
        <tr><th>Languages</th><td><?= sb_e($a['languages'] ?: '—'); ?></td></tr>
        <tr><th>Certificates</th><td><?= sb_e($a['certificates'] ?: '—'); ?></td></tr>
        <?php foreach ($answers as $an) { ?><tr><th><?= sb_e($an['q']); ?></th><td style="white-space:pre-line"><?= sb_e($an['a']); ?></td></tr><?php } ?>
    </table>
    <div><?= $f($a['cv_ref'], 'CV'); ?><?= $f($a['cert_ref'], 'Certificate'); ?><?= $f($a['sample_ref'], 'Work sample'); ?>
        <?php if ($a['portfolio_link']) { ?><a href="<?= sb_e($a['portfolio_link']); ?>" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm py-0"><i class="bi bi-box-arrow-up-right"></i> Portfolio</a><?php } ?>
        <?= !$a['cv_ref'] && !$a['cert_ref'] && !$a['sample_ref'] && !$a['portfolio_link'] ? '<span class="sb-muted">No documents attached.</span>' : ''; ?></div>
    <?php if ($other) { ?><div class="sb-muted mt-2">Same telephone also applied: <?php foreach ($other as $x) { ?><a href="application.php?id=<?= (int) $x['id']; ?>"><?= sb_e($x['ref']); ?></a> (<?= sb_e($x['title'] . ', ' . $x['status']); ?>) <?php } ?></div><?php } ?>
</div>
<div class="sb-card"><h6>Declared skills <span class="sb-muted">— assess them during recruitment; declaring never verifies</span></h6>
<?php if (!$skills && !$moved) { ?><div class="sb-muted">No skills declared.</div><?php } ?>
<?php if ($skills) { ?><table class="table sb-tbl mb-0"><tr><th>Skill</th><th>Declared</th><th>Status</th><th></th></tr>
<?php foreach ($skills as $s) { ?><tr><td><?= sb_e($s['skill']); ?><?= in_array((int) $s['skill_id'], $required, true) ? ' <span class="sb-pill" style="background:#EEF3FF;color:#1E2FE0">required</span>' : ''; ?><div class="sb-muted"><?= sb_e($cats[(int) $s['category_id']]['path'] ?? ''); ?> · needed <?= sb_level((int) $s['required_level']); ?></div></td>
    <td class="small"><?= sb_level($s['declared_level'] !== null ? (int) $s['declared_level'] : null); ?></td><td><?= sb_pill($s['status']); ?><?= $s['verified_level'] ? ' <span class="sb-muted">' . sb_level((int) $s['verified_level']) . '</span>' : ''; ?></td>
    <td class="text-end"><a href="ps.php?id=<?= (int) $s['id']; ?>" class="btn btn-outline-primary btn-sm py-0"><?= in_array($s['status'], ['Declared', 'Not Verified'], true) ? 'Assess' : 'Open'; ?></a></td></tr><?php } ?>
</table><?php } ?>
<?php $missing = array_diff($required, array_map('intval', array_column($skills, 'skill_id'))); if ($missing && $a['status'] !== 'Hired') { ?><div class="sb-muted mt-1">Required skills not declared: <?= sb_e(implode(', ', array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT name FROM sb_skills WHERE id IN (' . implode(',', $missing) . ')'), MYSQLI_ASSOC), 'name'))); ?></div><?php } ?>
<?php if ($moved) { ?><div class="small mt-2"><b>Moved to the employee profile at hiring:</b> <?php foreach ($moved as $m) { ?><a href="ps.php?id=<?= (int) $m['id']; ?>"><?= sb_e($m['skill']); ?></a> (<?= sb_e($m['status']); ?>) <?php } ?></div><?php } ?>
</div>
</div>
<div class="col-xl-5">
<?php if ($a['status'] === 'Hired') { ?>
<div class="sb-card" style="border-color:#9FD9BC"><h6>Hired</h6><div class="small">Linked to employee <a href="profile.php?user=<?= (int) $a['hired_user_id']; ?>"><b><?= sb_e($names[(int) $a['hired_user_id']] ?? ''); ?></b></a>
    on <?= date('d M Y', strtotime($a['decided_at'])); ?> by <?= sb_e($names[(int) $a['decided_by']] ?? ''); ?>.</div></div>
<?php } else { ?>
<div class="sb-card"><h6>Decision</h6>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="app_status"><input type="hidden" name="id" value="<?= $id; ?>">
    <div class="mb-1"><label>Move to</label><select name="to" class="form-select"><?php foreach (SBR_APP_STATUSES as $s) { if (in_array($s, ['Submitted', 'Hired'], true)) { continue; } ?><option<?= $s === $a['status'] ? ' selected' : ''; ?>><?= $s; ?></option><?php } ?></select></div>
    <div class="mb-1"><label>Note</label><textarea name="note" class="form-control" rows="2" maxlength="1500" placeholder="e.g. Interview on 5 Dec at 10:00, Main Branch"></textarea></div>
    <div class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="public" value="1" id="pub"><label class="form-check-label" for="pub">Show this note to the applicant</label></div>
    <button class="btn btn-primary btn-sm">Save</button></form>
<div class="sb-muted mt-1">Without a shared note the applicant sees a short standard message. <?= $a['customer_id'] ? 'They are notified in the Customer Portal.' : 'They check with their reference and telephone on the Learning Centre website.'; ?></div>
</div>
<div class="sb-card"><h6>Hire</h6>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="app_hire"><input type="hidden" name="id" value="<?= $id; ?>">
    <div class="mb-1"><label>Employee account *</label><select name="user" class="form-select" required><option value="">Choose…</option><?php foreach (sb_users($conn, true) as $uid => $n) { ?><option value="<?= $uid; ?>"><?= sb_e($n); ?></option><?php } ?></select></div>
    <div class="mb-1"><label>Note</label><input name="note" class="form-control" maxlength="500"></div>
    <button class="btn btn-success btn-sm" onclick="return confirm('Link this application to the chosen employee and move the declared skills to their profile?')">Hire &amp; link</button></form>
<div class="sb-muted mt-1">First create the person in <a href="../users/create.php">Employees</a> (the one employee record), then link it here. Declared and assessed skills move to the employee's SkillBank profile with their assessments; nothing is copied.</div>
</div>
<?php } ?>
<div class="sb-card"><h6>History</h6>
<?php foreach ($log as $l) { ?><div class="small border-bottom py-1"><b><?= sb_e($l['to_status'] ?? ''); ?></b><?= $l['note'] ? ' — ' . sb_e($l['note']) : ''; ?><?= (int) $l['public'] ? ' <span class="sb-pill" style="background:#EEF3FF;color:#1E2FE0">shared</span>' : ''; ?>
    <div class="sb-muted"><?= sb_e($l['user_id'] ? ($names[(int) $l['user_id']] ?? '') : 'Applicant'); ?> · <?= date('d M Y H:i', strtotime($l['created_at'])); ?></div></div><?php } ?>
</div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>