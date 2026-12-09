<?php
/**
 * NEW FILE: modules/skillbank/taskers.php — RM SkillBank · RM TASKERS: every Tasker with their skills (verified, waiting,
 * declared) and open verification requests; ?party=<id> opens one Tasker's skills profile, where authorised staff record a
 * skill and assess / verify it on their own initiative (e.g. after watching the Tasker work) or answer a request.
 * Assessments and verification use the same pages and rules as for employees (ps.php).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_tasker.php';
require_once __DIR__ . '/../../includes/dl_helpers.php';
if (!sbc($conn, 'profiles') && !sbc($conn, 'assess') && !sbc($conn, 'verify')) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
$party = (int) ($_GET['party'] ?? 0);
$canRecord = sbc($conn, 'assess') || sbc($conn, 'verify');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $party) {
    if (!sb_csrf_ok()) { sb_go('taskers.php?party=' . $party, 'error', 'The page had expired. Please try again.'); }
    if (!$canRecord) { sb_go('taskers.php?party=' . $party, 'error', 'You need the "Assess skills" or "Verify skills" permission.'); }
    if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM business_parties WHERE id = $party AND type = 'Tasker'"))) { sb_go('taskers.php', 'error', 'RM Tasker not found.'); }
    [$ok, $msg, $psid] = sb_declare($conn, 'tasker', $party, (int) ($_POST['skill_id'] ?? 0), (int) ($_POST['level'] ?? 0), mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 500), 'staff', $SB_ME);
    if ($psid && !empty($_FILES['evidence']['name'])) { try { $ref = evidence_save($conn, $_FILES['evidence'], $SB_ME, EVIDENCE_TYPES, 8 * 1024 * 1024); sb_add_evidence($conn, sb_person_skill($conn, (int) $psid), $SB_ME, 'document', $ref, null, 'Added by RISE MOTIVE staff'); } catch (RuntimeException $e) { sb_go('taskers.php?party=' . $party, 'error', $e->getMessage()); } }
    // Straight to the skill page, where the assessment is recorded (and verified, by an authorised verifier)
    sb_go($psid ? 'ps.php?id=' . (int) $psid : 'taskers.php?party=' . $party, $ok || $psid ? 'success' : 'error', ($ok ? 'Skill recorded for the RM Tasker. ' : $msg . ' ') . ($psid ? 'Record the assessment below.' : ''));
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
if (!$party) {
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT bp.id, COALESCE(NULLIF(bp.business_name, ''), bp.name) nm, bp.phone, t.id tno, t.status,
        (SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.person_type = 'tasker' AND ps.person_id = bp.id AND ps.status IN ('" . implode("','", SB_CONFIRMED) . "')) verified,
        (SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.person_type = 'tasker' AND ps.person_id = bp.id AND ps.status NOT IN ('" . implode("','", SB_CONFIRMED) . "')) other,
        (SELECT COUNT(*) FROM sb_requests r JOIN sb_person_skills ps ON ps.id = r.person_skill_id WHERE ps.person_type = 'tasker' AND ps.person_id = bp.id AND r.status = 'Open') req
        FROM business_parties bp JOIN dl_taskers t ON t.party_id = bp.id WHERE bp.type = 'Tasker' ORDER BY req DESC, nm"), MYSQLI_ASSOC);
    sb_tabs($conn, 'taskers.php', 'RM Taskers — skills', 'Skills declared by RM Taskers in their portal, verification requests, and skills verified by RISE MOTIVE');
    ?>
    <div class="sb-card p-0"><div class="table-responsive"><table class="table sb-tbl mb-0">
    <thead><tr><th>RM Tasker</th><th>Status</th><th>Verified skills</th><th>Declared / in progress</th><th>Verification requests</th><th></th></tr></thead><tbody>
    <?php if (!$rows) { ?><tr><td colspan="6" class="sb-muted">No RM Tasker yet.</td></tr><?php } ?>
    <?php foreach ($rows as $r) { ?><tr><td class="fw-semibold"><?= sb_e($r['nm']); ?> <span class="sb-muted"><?= sb_e(dl_code((int) $r['tno'])); ?> · <?= sb_e($r['phone']); ?></span></td><td><?= sb_e($r['status']); ?></td>
        <td class="text-success fw-semibold"><?= (int) $r['verified']; ?></td><td><?= (int) $r['other']; ?></td><td class="<?= (int) $r['req'] ? 'text-danger fw-semibold' : ''; ?>"><?= (int) $r['req']; ?></td>
        <td><a class="btn btn-light border btn-sm py-0" href="taskers.php?party=<?= (int) $r['id']; ?>">Skills profile</a></td></tr><?php } ?>
    </tbody></table></div></div>
    <?php include __DIR__ . '/../../includes/footer.php'; exit;
}
$tk = dl_tasker($conn, $party);
if (!$tk) { echo '<div class="alert alert-danger">RM Tasker not found.</div>'; include __DIR__ . '/../../includes/footer.php'; exit; }
$skills = sbt_skills($conn, $party);
$reqs = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, s.name skill FROM sb_requests r JOIN sb_person_skills ps ON ps.id = r.person_skill_id JOIN sb_skills s ON s.id = ps.skill_id WHERE ps.person_type = 'tasker' AND ps.person_id = $party AND r.status = 'Open' ORDER BY r.id"), MYSQLI_ASSOC);
$have = array_map('intval', array_column($skills, 'skill_id'));
$offer = mysqli_fetch_all(mysqli_query($conn, "SELECT p.id, p.product_name FROM dl_tasker_offerings o JOIN products p ON p.id = o.product_id WHERE o.party_id = $party AND o.status = 'Active' ORDER BY p.product_name"), MYSQLI_ASSOC);
sb_tabs($conn, 'taskers.php', $tk['display'] . ' — skills', 'RM Tasker ' . $tk['code'] . ' · ' . ($tk['specialization'] ?: 'no specialization recorded'));
?>
<div class="mb-2"><a href="taskers.php" class="small text-decoration-none">← RM Taskers</a> · <a href="../delegations/tasker.php?id=<?= $party; ?>" class="small text-decoration-none">Tasker record in RM Taskers</a></div>
<div class="row g-3"><div class="col-lg-7">
<div class="sb-card"><h6>Skills</h6>
<?php if (!$skills) { ?><div class="sb-muted">No skill recorded yet. The Tasker can add skills in the portal (My Skills), or you can record one here.</div><?php } ?>
<table class="table sb-tbl mb-0"><?php foreach ($skills as $s) { ?><tr>
  <td><a href="ps.php?id=<?= (int) $s['id']; ?>" class="fw-semibold"><?= sb_e($s['skill']); ?></a><div class="sb-muted"><?= sb_e($s['category']); ?> · declared <?= sb_e(SB_LEVELS[(int) $s['declared_level']] ?? '—'); ?><?= $s['verified_level'] ? ' · verified ' . sb_e(SB_LEVELS[(int) $s['verified_level']]) : ''; ?> · <?= sb_e($s['source']); ?> · <?= (int) $s['evidence_n']; ?> evidence</div></td>
  <td><?= sb_pill($s['status']); ?><?= (int) $s['open_req'] ? ' <span class="sb-muted">request open</span>' : ''; ?></td><td><a class="btn btn-light border btn-sm py-0" href="ps.php?id=<?= (int) $s['id']; ?>"><?= $canRecord && !in_array($s['status'], SB_CONFIRMED, true) ? 'Assess / verify' : 'Open'; ?></a></td></tr><?php } ?></table>
</div>
<?php if ($offer) { ?><div class="sb-card"><h6>Services offered and skill check</h6><table class="table sb-tbl mb-0"><?php foreach ($offer as $o) { ?><tr><td><?= sb_e($o['product_name']); ?></td><td><?= sbt_badge(sbt_check($conn, $party, (int) $o['id'])); ?></td></tr><?php } ?></table>
<div class="sb-muted mt-1">The skills a service needs are set on each skill (RM SkillBank → Skills → linked services).</div></div><?php } ?>
</div><div class="col-lg-5">
<?php if ($reqs) { ?><div class="sb-card"><h6>Verification requests</h6><?php foreach ($reqs as $r) { ?><div class="small border-bottom py-1"><b><?= sb_e($r['skill']); ?></b> · <?= date('d M Y', strtotime($r['created_at'])); ?><div class="sb-muted"><?= sb_e(str_replace(' [RM Tasker request]', '', $r['body'])); ?></div><a href="ps.php?id=<?= (int) $r['person_skill_id']; ?>" class="small">Open the skill to assess it</a></div><?php } ?></div><?php } ?>
<?php if ($canRecord) { ?><div class="sb-card sb-form"><h6>Record a skill for this Tasker</h6>
  <form method="post" enctype="multipart/form-data"><?= sb_csrf_field(); ?>
    <label>Skill</label><select name="skill_id" class="form-select mb-1" required><option value="">Choose…</option><?php foreach (sb_skill_options($conn) as $path => $list) { ?><optgroup label="<?= sb_e($path); ?>"><?php foreach ($list as $sk) { if (in_array((int) $sk['id'], $have, true)) { continue; } ?><option value="<?= (int) $sk['id']; ?>"><?= sb_e($sk['name']); ?></option><?php } ?></optgroup><?php } ?></select>
    <label>Level observed</label><select name="level" class="form-select mb-1"><?php foreach (SB_LEVELS as $k => $l) { ?><option value="<?= $k; ?>"><?= $l; ?></option><?php } ?></select>
    <label>How do you know? (e.g. watched them install a system on 2 Dec)</label><input name="note" class="form-control mb-1" maxlength="500">
    <label>Evidence (optional)</label><input type="file" name="evidence" class="form-control form-control-sm mb-2">
    <button class="btn btn-primary btn-sm">Record and assess</button>
  </form><div class="sb-muted mt-1">The skill is recorded as declared by RISE MOTIVE; you then record the assessment (practical, observation, certificate…) and an authorised verifier approves it — the same rules as for employees.</div></div><?php } ?>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>