<?php
/**
 * NEW FILE: modules/skillbank/ps.php — ONE SKILL OF ONE PERSON: status, evidence, assessments, verification and history.
 * The person adds evidence and asks for assessment or correction; assessors record assessments; authorised verifiers
 * approve them (category rule) and mark verified skills Workplace Proven. Nobody acts on their own skill.
 */
require __DIR__ . '/common.php';
sb_require($conn, 'view');
$ps = sb_person_skill($conn, (int) ($_GET['id'] ?? 0));
if (!$ps) { sb_go('profile.php', 'error', 'Skill record not found.'); }
$isEmp = $ps['person_type'] === 'employee';
$own = $isEmp && (int) $ps['person_id'] === $SB_ME;
$isTasker = $ps['person_type'] === 'tasker'; // NEW: RM Taskers' skills use the same page
$staff = sbc($conn, 'profiles') || sbc($conn, 'audit') || sbc($conn, 'assess') || sbc($conn, 'verify') || ($ps['person_type'] === 'candidate' && sbc($conn, 'recruit'));
if (!$own && !$staff) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
$sk = sb_skill($conn, (int) $ps['skill_id']);
$psid = (int) $ps['id'];
$names = sb_users($conn);
[$canAssess, $whyA] = sb_can_assess($conn, $SB_ME, $ps);
[$canVerify, $whyV] = sb_can_verify($conn, $SB_ME, $ps);
$assess = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sb_assessments WHERE person_skill_id = $psid ORDER BY id DESC"), MYSQLI_ASSOC);
$pending = null; foreach ($assess as $a) { if ($a['verification'] === 'Pending') { $pending = $a; } }
$evidence = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sb_evidence WHERE person_skill_id = $psid ORDER BY id DESC"), MYSQLI_ASSOC);
$log = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sb_log WHERE person_type = '" . mysqli_real_escape_string($conn, $ps['person_type']) . "' AND person_id = " . (int) $ps['person_id'] . " AND skill_id = " . (int) $ps['skill_id'] . " ORDER BY id DESC LIMIT 40"), MYSQLI_ASSOC);
$openReq = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_requests WHERE person_skill_id = $psid AND kind = 'assessment' AND status = 'Open'"))[0];
$methods = array_filter(explode(',', (string) $sk['methods'])) ?: array_keys(SB_METHODS);
$person = sb_person_name($conn, $ps['person_type'], (int) $ps['person_id']);
$canOpen = $canAssess && !$pending && in_array($ps['status'], ['Declared', 'Not Verified', 'Needs Reassessment', 'Expired', 'Partially Verified'], true);
$canRecord = $canAssess && !$pending && !in_array($ps['status'], ['Verified', 'Workplace Proven'], true);
$back = $isEmp ? 'profile.php?user=' . (int) $ps['person_id'] : ($isTasker ? 'taskers.php?party=' . (int) $ps['person_id'] : 'application.php?id=' . (int) $ps['person_id']); // candidate = recruitment application

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, $own ? 'profile.php' : ($isEmp ? 'profiles.php' : ($isTasker ? 'taskers.php' : 'opportunities.php')), $ps['skill'] . ' — ' . $person, $sk['category'] . ' · required level ' . SB_LEVELS[(int) $sk['required_level']]);
?>
<div class="mb-2"><a href="<?= sb_e($back); ?>" class="small text-decoration-none">← <?= $own ? 'My skills profile' : ($isEmp || $isTasker ? sb_e($person) : 'Application of ' . sb_e($person)); ?></a></div>
<div class="row g-3">
<div class="col-lg-7">
<div class="sb-card"><div class="d-flex justify-content-between align-items-start"><h6>Status</h6><?= sb_pill($ps['status']); ?></div>
    <table class="table sb-tbl mb-1">
        <tr><th style="width:38%">Declared</th><td><?= sb_level($ps['declared_level'] !== null ? (int) $ps['declared_level'] : null); ?> · <?= sb_e(ucfirst((string) $ps['source'])); ?><?= $ps['declared_at'] ? ' · ' . date('d M Y', strtotime($ps['declared_at'])) : ''; ?>
            <?= $ps['declared_by'] && (int) $ps['declared_by'] !== (int) $ps['person_id'] ? '<span class="sb-muted"> by ' . sb_e($names[(int) $ps['declared_by']] ?? '') . '</span>' : ''; ?>
            <?php if ($ps['declared_note']) { ?><div class="sb-muted"><?= sb_e($ps['declared_note']); ?></div><?php } ?></td></tr>
        <tr><th>Verified level</th><td><?= sb_level($ps['verified_level'] !== null ? (int) $ps['verified_level'] : null); ?><?= $ps['verified_by'] ? ' · by ' . sb_e($names[(int) $ps['verified_by']] ?? '') . ' on ' . date('d M Y', strtotime($ps['verified_at'])) : ''; ?></td></tr>
        <?php if ($ps['proven_at']) { ?><tr><th>Workplace proven</th><td><?= date('d M Y', strtotime($ps['proven_at'])); ?></td></tr><?php } ?>
        <tr><th>Next reassessment / expiry</th><td><?= $ps['next_reassess'] ? 'reassess ' . date('d M Y', strtotime($ps['next_reassess'])) : '—'; ?><?= $ps['expires_at'] ? ' · expires ' . date('d M Y', strtotime($ps['expires_at'])) : ''; ?></td></tr>
        <?php if ($ps['assessor_id'] && $ps['status'] === 'Under Assessment') { ?><tr><th>Assessor</th><td><?= sb_e($names[(int) $ps['assessor_id']] ?? ''); ?></td></tr><?php } ?>
    </table>
    <div class="sb-muted"><b>How it is verified:</b> <?= sb_e(implode(', ', array_map(function ($k) { return SB_METHODS[$k] ?? $k; }, $methods))); ?><?= (int) $sk['cert_required'] ? ' · certificate required' : ''; ?>.
        <?= $sk['verification_req'] ? sb_e($sk['verification_req']) : ''; ?> Verifier: <?= sb_e(SB_VERIFY_BY[$sk['verify_by']] ?? ''); ?>.</div>
</div>

<?php if ($pending) { ?>
<div class="sb-card" style="border-color:#F5C451"><h6>Assessment waiting for verification</h6>
    <div class="small"><?= date('d M Y', strtotime($pending['assessed_on'])); ?> · <?= sb_e(SB_METHODS[$pending['method']] ?? $pending['method']); ?> · <b><?= sb_e($pending['result']); ?></b><?= $pending['level_awarded'] ? ' · ' . sb_level((int) $pending['level_awarded']) : ''; ?>
        · assessed by <?= sb_e($names[(int) $pending['assessed_by']] ?? '—'); ?> <?= sb_evidence_link($pending['evidence_ref']); ?></div>
    <div class="small mb-2"><?= nl2br(sb_e($pending['notes'])); ?></div>
    <?php if ($canVerify) { $would = sb_status_from($ps, (string) $pending['result'], $pending['level_awarded'] !== null ? (int) $pending['level_awarded'] : null); ?>
    <form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="decide"><input type="hidden" name="assessment" value="<?= (int) $pending['id']; ?>">
        <div class="mb-1"><label>Verifier's note (required when not approving)</label><input name="note" class="form-control" maxlength="1000"></div>
        <button name="decision" value="approve" class="btn btn-success btn-sm">Approve → <?= sb_e($would); ?></button>
        <button name="decision" value="reject" class="btn btn-outline-danger btn-sm">Not approved</button></form>
    <?php } else { ?><div class="sb-muted"><?= sb_e($whyV); ?></div><?php } ?>
</div>
<?php } ?>

<?php if ($canOpen || $canRecord) { ?>
<div class="sb-card"><h6>Assess this skill</h6>
    <?php if ($canOpen && $ps['status'] !== 'Under Assessment') { ?>
    <form method="post" action="action.php" class="sb-form row g-2 align-items-end mb-2"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="open"><input type="hidden" name="ps" value="<?= $psid; ?>">
        <div class="col-md-5"><label>Assessor</label><select name="assessor" class="form-select"><option value="">— (me / later)</option><?php foreach (sb_users($conn, true) as $id => $n) { if ($isEmp && $id === (int) $ps['person_id']) { continue; } ?><option value="<?= $id; ?>"><?= sb_e($n); ?></option><?php } ?></select></div>
        <div class="col-md-5"><label>Note (when, what to prepare)</label><input name="note" class="form-control" maxlength="500"></div>
        <div class="col-md-2"><button class="btn btn-outline-primary btn-sm w-100">Open</button></div></form>
    <?php } ?>
    <?php if ($canRecord) { ?>
    <form method="post" action="action.php" enctype="multipart/form-data" class="sb-form row g-2"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="assess"><input type="hidden" name="ps" value="<?= $psid; ?>">
        <div class="col-md-4"><label>Method *</label><select name="method" class="form-select" required><option value="">Choose…</option><?php foreach ($methods as $m) { if (isset(SB_METHODS[$m])) { ?><option value="<?= $m; ?>"><?= sb_e(SB_METHODS[$m]); ?></option><?php } } ?></select></div>
        <div class="col-md-3"><label>Result *</label><select name="result" class="form-select" required><option value="">Choose…</option><?php foreach (SB_RESULTS as $r) { ?><option><?= $r; ?></option><?php } ?></select></div>
        <div class="col-md-3"><label>Level shown</label><?= sb_level_select('level', null); ?></div>
        <div class="col-md-2"><label>Date</label><input type="date" name="assessed_on" class="form-control" value="<?= date('Y-m-d'); ?>" max="<?= date('Y-m-d'); ?>"></div>
        <div class="col-12"><label>Assessment notes * (what was assessed, how, observations)</label><textarea name="notes" class="form-control" rows="2" required></textarea></div>
        <div class="col-md-6"><label>Evidence (test sheet, certificate, sample — PDF/JPG/PNG)</label><input type="file" name="evidence" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>
        <div class="col-md-6 d-flex align-items-end gap-2 flex-wrap">
            <?php if ($canVerify) { ?><div class="form-check small"><input class="form-check-input" type="checkbox" name="approve_now" value="1" id="an" checked><label class="form-check-label" for="an">I am an authorised verifier: approve now</label></div><?php } ?>
            <button class="btn btn-primary btn-sm">Record assessment</button></div>
        <?php if (!$canVerify) { ?><div class="col-12 sb-muted">It will wait for an authorised verifier. <?= sb_e($whyV); ?></div><?php } ?>
    </form>
    <?php } ?>
</div>
<?php } elseif (!$own && !$canAssess && $staff) { ?><div class="sb-muted mb-2"><?= sb_e($whyA); ?></div><?php } ?>

<?php if ($canVerify && in_array($ps['status'], ['Verified', 'Partially Verified'], true)) { ?>
<div class="sb-card"><h6>Proven at work</h6>
<form method="post" action="action.php" enctype="multipart/form-data" class="sb-form row g-2 align-items-end"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="proven"><input type="hidden" name="ps" value="<?= $psid; ?>">
    <div class="col-md-7"><label>The work that demonstrated it (task, sale, project) *</label><input name="note" class="form-control" maxlength="500" required></div>
    <div class="col-md-3"><label>Evidence</label><input type="file" name="evidence" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>
    <div class="col-md-2"><button class="btn btn-success btn-sm w-100">Workplace Proven</button></div></form>
<div class="sb-muted mt-1">Completed tasks will feed this automatically once Task-to-Skill matching is in place.</div></div>
<?php } ?>

<div class="sb-card"><h6>Assessment history</h6>
<?php if (!$assess) { ?><div class="sb-muted">No assessments yet.</div><?php } ?>
<?php foreach ($assess as $a) { ?><div class="small border-bottom py-1"><b><?= date('d M Y', strtotime($a['assessed_on'])); ?></b> · <?= sb_e(SB_METHODS[$a['method']] ?? $a['method']); ?> · <?= sb_e($a['result']); ?><?= $a['level_awarded'] ? ' · ' . sb_level((int) $a['level_awarded']) : ''; ?>
    · assessor <?= sb_e($names[(int) $a['assessed_by']] ?? '—'); ?> <?= sb_evidence_link($a['evidence_ref']); ?>
    <div class="sb-muted"><?= sb_e($a['notes']); ?></div>
    <div class="sb-muted">Verification: <b><?= sb_e($a['verification']); ?></b><?= $a['verified_by'] ? ' by ' . sb_e($names[(int) $a['verified_by']] ?? '') . ' · ' . date('d M Y H:i', strtotime($a['verified_at'])) : ''; ?><?= $a['verify_note'] ? ' — ' . sb_e($a['verify_note']) : ''; ?><?= $a['next_reassess'] ? ' · reassess ' . date('d M Y', strtotime($a['next_reassess'])) : ''; ?></div></div><?php } ?>
</div>
</div>

<div class="col-lg-5">
<div class="sb-card"><h6>Evidence &amp; supporting documents</h6>
<?php if (!$evidence) { ?><div class="sb-muted mb-1">No evidence yet.</div><?php } ?>
<?php foreach ($evidence as $e) { ?><div class="small border-bottom py-1"><span class="sb-pill" style="background:#EEF3FF;color:#1E2FE0"><?= sb_e($e['kind']); ?></span> <?= sb_e($e['note']); ?> <?= sb_evidence_link($e['ref']); ?>
    <?php if ($e['link']) { ?><a href="<?= sb_e($e['link']); ?>" target="_blank" rel="noopener" class="small">link</a><?php } ?>
    <div class="sb-muted"><?= sb_e($names[(int) $e['uploaded_by']] ?? ''); ?> · <?= date('d M Y', strtotime($e['created_at'])); ?></div></div><?php } ?>
<?php if ($own || $staff) { ?>
<form method="post" action="action.php" enctype="multipart/form-data" class="sb-form mt-2"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="evidence"><input type="hidden" name="ps" value="<?= $psid; ?>">
    <div class="mb-1"><label>Type</label><select name="kind" class="form-select"><option value="document">Document</option><option value="certificate">Certificate</option><option value="portfolio">Portfolio / work sample</option><option value="reference">Reference</option></select></div>
    <div class="mb-1"><label>Description *</label><input name="note" class="form-control" maxlength="500" required></div>
    <div class="mb-1"><label>File (PDF/JPG/PNG, 5 MB)</label><input type="file" name="evidence" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>
    <div class="mb-1"><label>or a link (portfolio, online certificate)</label><input name="link" type="url" class="form-control" maxlength="300" placeholder="https://"></div>
    <button class="btn btn-outline-primary btn-sm">Add evidence</button></form>
<?php } ?>
</div>
<?php /* NEW (phase 2): work evidence from reviewed tasks where this skill was demonstrated */
$work = [];
try { require_once __DIR__ . '/../../includes/sb_match.php'; sbm_ensure($conn);
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT e.*, t.title FROM sb_task_eval e LEFT JOIN tasks t ON t.id = e.task_id WHERE e.user_id = " . (int) $ps['person_id'] . " ORDER BY e.id DESC LIMIT 100"), MYSQLI_ASSOC) as $ev) {
        if ($isEmp && in_array((int) $ps['skill_id'], sb_ids($ev['skill_ids']), true)) { $work[] = $ev; } } } catch (Throwable $e) { }
// NEW (Task 9): documents about this skill, from a chosen template (verification statement / assessment record)
if ($isEmp && !$own && sbc($conn, 'certificates')) { require_once __DIR__ . '/../../includes/sb_certs.php'; $tv = sbc_templates($conn, 'skill_verification'); $ta = sbc_templates($conn, 'assessment_form'); ?>
<div class="sb-card"><h6>Documents</h6>
<form method="post" action="skill_doc.php" class="sb-form row g-1 align-items-end"><?= sb_csrf_field(); ?><input type="hidden" name="ps" value="<?= (int) $ps['id']; ?>">
    <div class="col-md-5"><label>Document</label><select name="type" class="form-select" onchange="document.querySelectorAll('.sbdt').forEach(function(x){x.style.display=x.dataset.t===this.value?'':'none';x.disabled=x.dataset.t!==this.value;},this)"><option value="skill_verification">Skill verification statement</option><option value="assessment_form">Skill assessment record</option></select></div>
    <div class="col-md-5"><label>Template</label><select name="template_id" class="form-select sbdt" data-t="skill_verification"><?php foreach ($tv as $k => $n) { ?><option value="<?= $k; ?>"><?= sb_e($n); ?></option><?php } ?></select><select name="template_id" class="form-select sbdt" data-t="assessment_form" style="display:none" disabled><?php foreach ($ta as $k => $n) { ?><option value="<?= $k; ?>"><?= sb_e($n); ?></option><?php } ?></select></div>
    <div class="col-md-2"><button class="btn btn-outline-primary btn-sm w-100">Prepare</button></div>
    <div class="col-12"><input name="custom_text" maxlength="300" class="form-control" placeholder="Text added to the document (optional)"></div></form>
<div class="sb-legend mt-1">Filled from the SkillBank records. Templates are edited in Document Templates; several templates per purpose can exist.</div></div>
<?php }
// NEW (Task 7.3): services delivered with this skill (automatic records; they never verify the skill)
$sku = []; try { require_once __DIR__ . '/../../includes/sb_utilization.php'; $sku = array_values(array_filter(sku_for_person($conn, (string) $ps['person_type'], (int) $ps['person_id'], 200), function ($x) use ($ps) { return (int) $x['skill_id'] === (int) $ps['skill_id']; })); } catch (Throwable $e) { }
if ($sku) { ?>
<div class="sb-card"><h6>Used at work <span class="sb-muted">(<?= count($sku); ?> service(s) delivered)</span></h6>
<?php foreach (array_slice($sku, 0, 15) as $x) { ?><div class="small border-bottom py-1"><?= sb_e(date('d M Y', strtotime($x['completed_on']))); ?> · <?= sb_e($x['product_name']); ?> · <a href="../sales/delivery.php?sale=<?= (int) $x['sale_id']; ?>">RM<?= str_pad((string) $x['sale_id'], 6, '0', STR_PAD_LEFT); ?></a><?= $x['delegation_id'] ? ' · DL' . str_pad((string) $x['delegation_id'], 6, '0', STR_PAD_LEFT) : ''; ?> <span class="sb-muted">· <?= sb_e(SKU_ROLES[$x['role']] ?? $x['role']); ?></span></div><?php } ?>
<div class="sb-legend mt-1">Recorded automatically when the service was delivered. Using a skill does not verify it: verification follows the assessment.</div></div>
<?php }
if ($isEmp) { ?>
<div class="sb-card"><h6>Tasks completed using this skill <span class="sb-muted">(<?= count($work); ?>)</span></h6>
<?php if (!$work) { ?><div class="sb-muted">No reviewed task records this skill as demonstrated yet.</div><?php } ?>
<?php foreach (array_slice($work, 0, 15) as $ev) { ?><div class="small border-bottom py-1"><a href="../tasks/view.php?id=<?= (int) $ev['task_id']; ?>">#<?= (int) $ev['task_id']; ?> <?= sb_e($ev['title'] ?? ''); ?></a> · <?= sb_e($ev['outcome']); ?>
    <div class="sb-muted"><?= sb_e(trim(($ev['quality'] ? 'quality ' . $ev['quality'] . '/5 · ' : '') . ($ev['timeliness'] ? 'timeliness ' . $ev['timeliness'] . '/5 · ' : '') . ($ev['accuracy'] ? 'accuracy ' . $ev['accuracy'] . '/5 · ' : '') . ($ev['corrections'] !== null ? $ev['corrections'] . ' correction(s) · ' : '') . date('d M Y', strtotime($ev['created_at'])), ' ·')); ?></div></div><?php } ?>
<div class="sb-legend mt-1">Evidence of work; a verifier may use it to mark a verified skill Workplace Proven.</div></div>
<?php } ?>
<?php if ($own) { ?>
<div class="sb-card"><h6>Ask for an assessment</h6>
<?php if ($openReq) { ?><div class="sb-muted">Your request is waiting in the Verification Centre.</div>
<?php } elseif (in_array($ps['status'], ['Declared', 'Not Verified', 'Needs Reassessment', 'Expired', 'Partially Verified'], true)) { ?>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="request"><input type="hidden" name="kind" value="assessment"><input type="hidden" name="ps" value="<?= $psid; ?>">
    <div class="mb-1"><label>Message (availability, what you can show)</label><textarea name="body" class="form-control" rows="2" maxlength="1500" required></textarea></div>
    <button class="btn btn-outline-primary btn-sm">Request assessment</button></form>
<?php } else { ?><div class="sb-muted">Not needed now (<?= sb_e($ps['status']); ?>).</div><?php } ?>
<div class="sb-muted mt-1">You cannot verify your own skills; you can add evidence and request a correction from your profile.</div></div>
<?php } ?>
<div class="sb-card"><h6>History</h6>
<?php foreach ($log as $l) { ?><div class="small border-bottom py-1"><b><?= sb_e($l['action']); ?></b><?= $l['details'] ? ' — ' . sb_e($l['details']) : ''; ?>
    <div class="sb-muted"><?= sb_e($l['user_id'] ? ($names[(int) $l['user_id']] ?? '') : 'System'); ?> · <?= date('d M Y H:i', strtotime($l['created_at'])); ?></div></div><?php } ?>
</div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>