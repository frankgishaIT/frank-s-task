<?php
/**
 * NEW FILE: modules/skillbank/skill_doc.php — a SkillBank document about one person-skill (Task 9): skill verification statement
 * or skill assessment record, made from the template chosen (any active template of that purpose; default set in Award
 * categories) and filled automatically from the SkillBank records. Employees only; skillbank.certificates; never about oneself.
 * Then it follows the usual document flow (approval if required, PDF, revoke) on the certificate page.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_certs.php';
require_once __DIR__ . '/../../includes/sb_utilization.php';
sb_require($conn, 'certificates');
sbc_ensure($conn);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !sb_csrf_ok()) { sb_go('certificates.php', 'error', 'The form expired.'); }
$psId = (int) ($_POST['ps'] ?? 0); $type = in_array($_POST['type'] ?? '', ['skill_verification', 'assessment_form'], true) ? $_POST['type'] : '';
$ps = mysqli_fetch_assoc(mysqli_query($conn, "SELECT ps.*, s.name skill, s.required_level, c.name category FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id LEFT JOIN sb_categories c ON c.id = s.category_id WHERE ps.id = $psId"));
if (!$ps || !$type) { sb_go('certificates.php', 'error', 'Skill record not found.'); }
$back = 'ps.php?id=' . $psId;
if ($ps['person_type'] !== 'employee') { sb_go($back, 'error', 'These documents are for employees.'); }
if ((int) $ps['person_id'] === $SB_ME) { sb_go($back, 'error', 'Documents about yourself are prepared by someone else.'); }
if ($type === 'skill_verification' && !in_array($ps['status'], SB_CONFIRMED, true)) { sb_go($back, 'error', 'A verification statement is only for a verified skill (status ' . $ps['status'] . ').'); }
$a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT a.*, u.names assessor, v.names verifier FROM sb_assessments a LEFT JOIN users u ON u.id = a.assessed_by LEFT JOIN users v ON v.id = a.verified_by WHERE a.person_skill_id = $psId ORDER BY a.id DESC LIMIT 1"));
if ($type === 'assessment_form' && !$a) { sb_go($back, 'error', 'No assessment has been recorded for this skill yet.'); }
$t = sbc_template($conn, $type, (int) ($_POST['template_id'] ?? 0) ?: null);
if (!$t) { sb_go($back, 'error', 'No active template for this document: create or activate one in Document Templates.'); }
$v = sbc_employee_values($conn, (int) $ps['person_id']);
$vb = $ps['verified_by'] ? (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . (int) $ps['verified_by']))[0] ?? '') : '';
$used = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_skill_use WHERE person_type = 'employee' AND person_id = " . (int) $ps['person_id'] . ' AND skill_id = ' . (int) $ps['skill_id'] . " AND status = 'Active'"))[0];
$ev = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_evidence WHERE person_skill_id = $psId"))[0];
$lvl = function ($x) { return $x ? (SB_LEVELS[(int) $x] ?? (string) $x) : '—'; };
$v += ['skill' => $ps['skill'], 'skill_category' => (string) ($ps['category'] ?? '—'), 'level' => $lvl($ps['verified_level'] ?: ($a['level_awarded'] ?? null)), 'skill_status' => $ps['status'],
    'verified_on' => $ps['verified_at'] ? date('d F Y', strtotime($ps['verified_at'])) : '—', 'verified_by' => $vb ?: '—', 'method' => $a ? ucfirst(str_replace('_', ' ', (string) $a['method'])) : '—',
    'assessed_by' => (string) ($a['assessor'] ?? '—'), 'times_used' => (string) $used, 'next_review' => $ps['next_reassess'] ? date('d F Y', strtotime($ps['next_reassess'])) : '—',
    'required_level' => $lvl($ps['required_level']), 'declared_level' => $lvl($ps['declared_level']), 'result' => (string) ($a['result'] ?? '—'), 'assessed_on' => $a ? date('d F Y', strtotime($a['assessed_on'])) : '—',
    'assessment_notes' => trim((string) ($a['notes'] ?? '')) ?: '—', 'verification' => $a ? $a['verification'] . ($a['verifier'] ? ' by ' . $a['verifier'] : '') : '—', 'evidence' => $ev . ' document(s)',
    'custom_text' => mb_substr(trim((string) ($_POST['custom_text'] ?? '')), 0, 300)];
$label = $ps['skill'];
$status = sb_setting($conn, 'cert_competency_approval') === '1' ? 'Pending approval' : 'Issued';
$id = de_create($conn, $type, 'employee', (int) $ps['person_id'], (de_types()[$type]['label'] ?? $type) . ' — ' . $label, $label, $v, [], $status, 'manual', $SB_ME, ['ps', $psId, date('Y-m-d')], (int) $t['id']);
sb_log($conn, $SB_ME, 'employee', (int) $ps['person_id'], (int) $ps['skill_id'], ($type === 'skill_verification' ? 'Verification statement' : 'Assessment record') . ' ' . ($status === 'Issued' ? 'issued' : 'prepared'), 'template #' . (int) $t['id'] . ' v' . (int) $t['version']);
if ($status === 'Issued') { sbc_deliver($conn, $id); }
sb_go('certificate.php?id=' . $id, 'success', $status === 'Issued' ? 'Document issued.' : 'Document prepared; it waits for approval.');