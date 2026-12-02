<?php
/** NEW FILE: modules/skillbank/file.php — opens a SkillBank evidence file, only for the person it belongs to and authorised staff. */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
sb_require($conn, 'view');
$ref = (string) ($_GET['ref'] ?? '');
if (!preg_match('/^db:\d+$/', $ref)) { http_response_code(404); exit('Not found'); }
$owner = null;
foreach (["SELECT ps.person_type, ps.person_id FROM sb_evidence e JOIN sb_person_skills ps ON ps.id = e.person_skill_id WHERE e.ref = ?",
          "SELECT ps.person_type, ps.person_id FROM sb_assessments a JOIN sb_person_skills ps ON ps.id = a.person_skill_id WHERE a.evidence_ref = ?",
          "SELECT 'employee' person_type, user_id person_id FROM sb_training WHERE evidence_ref = ?"] as $sql) {
    $s = mysqli_prepare($conn, $sql); mysqli_stmt_bind_param($s, 's', $ref); mysqli_stmt_execute($s);
    if ($owner = mysqli_fetch_assoc(mysqli_stmt_get_result($s))) { break; }
}
if (!$owner) { // NEW (referrals): evidence of a referral review — reviewers only
    $s = mysqli_prepare($conn, 'SELECT id FROM sb_referrals WHERE evidence_ref = ?'); mysqli_stmt_bind_param($s, 's', $ref); mysqli_stmt_execute($s);
    if (mysqli_fetch_row(mysqli_stmt_get_result($s))) { if (!sbc($conn, 'review')) { http_response_code(403); exit('You may not open this file.'); } evidence_output($conn, $ref, 'referral-evidence'); exit; }
}
if (!$owner) { // NEW (recruitment): CV / certificate / work sample of an application — recruiters only
    $s = mysqli_prepare($conn, 'SELECT id FROM sb_applications WHERE cv_ref = ? OR cert_ref = ? OR sample_ref = ?'); mysqli_stmt_bind_param($s, 'sss', $ref, $ref, $ref); mysqli_stmt_execute($s);
    if (mysqli_fetch_row(mysqli_stmt_get_result($s))) {
        if (!sbc($conn, 'recruit')) { http_response_code(403); exit('You may not open this file.'); }
        evidence_output($conn, $ref, 'application-document'); exit;
    }
}
if (!$owner) { http_response_code(404); exit('Not found'); }
$own = $owner['person_type'] === 'employee' && (int) $owner['person_id'] === $SB_ME;
if ($owner['person_type'] === 'candidate' && sbc($conn, 'recruit')) { $own = true; }
if ($owner['person_type'] === 'tasker' && (sbc($conn, 'profiles') || sbc($conn, 'assess') || sbc($conn, 'verify'))) { $own = true; } // NEW: RM Taskers' evidence
if (!$own && !(sbc($conn, 'profiles') || sbc($conn, 'audit') || sbc($conn, 'assess') || sbc($conn, 'verify'))) { http_response_code(403); exit('You may not open this file.'); }
evidence_output($conn, $ref, 'skillbank-evidence');