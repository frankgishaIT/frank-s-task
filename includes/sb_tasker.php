<?php
/**
 * NEW FILE: includes/sb_tasker.php — RM TASKERS IN RM SKILLBANK.
 * Taskers keep their skills in the same RM SkillBank as employees (person_type 'tasker' = business_parties.id): the same
 * skills list, levels, evidence, assessments and verification rules — nothing is copied. A Tasker declares skills, adds
 * evidence and asks for verification in the Tasker portal, also for skills learned after joining. Authorised staff can
 * record and verify a Tasker's skill on their own initiative (e.g. after watching them work). Before a delegation, the
 * Tasker's verified skills are compared with the skills the service needs.
 */
require_once __DIR__ . '/skillbank_helpers.php';
require_once __DIR__ . '/sb_match.php';
require_once __DIR__ . '/evidence_store.php';

/** The Tasker's skills (all statuses) with skill and category names. */
function sbt_skills(mysqli $conn, int $party): array
{
    sb_ensure($conn);
    return mysqli_fetch_all(mysqli_query($conn, "SELECT ps.*, s.name skill, s.required_level, c.name category,
        (SELECT COUNT(*) FROM sb_evidence e WHERE e.person_skill_id = ps.id) evidence_n,
        (SELECT COUNT(*) FROM sb_requests r WHERE r.person_skill_id = ps.id AND r.status = 'Open') open_req
        FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id JOIN sb_categories c ON c.id = s.category_id
        WHERE ps.person_type = 'tasker' AND ps.person_id = $party ORDER BY CASE ps.status WHEN 'Workplace Proven' THEN 1 WHEN 'Verified' THEN 2 WHEN 'Partially Verified' THEN 3 WHEN 'Under Assessment' THEN 4 WHEN 'Declared' THEN 5 ELSE 6 END, s.name"), MYSQLI_ASSOC);
}

/** Does the Tasker hold the skills a service needs? [required skill names, ok, gaps (names), has requirements]. */
function sbt_check(mysqli $conn, int $party, int $productId): array
{
    $need = sbm_product_skills($conn, $productId);
    if (!$need) { return [[], true, [], false]; }
    $names = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name, required_level FROM sb_skills WHERE id IN (' . implode(',', $need) . ')'), MYSQLI_ASSOC) as $s) { $names[(int) $s['id']] = $s; }
    $have = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT skill_id, COALESCE(verified_level, 0) lvl FROM sb_person_skills WHERE person_type = 'tasker' AND person_id = $party AND status IN ('" . implode("','", SB_CONFIRMED) . "')"), MYSQLI_ASSOC) as $r) { $have[(int) $r['skill_id']] = (int) $r['lvl']; }
    $gaps = [];
    foreach ($names as $id => $s) { if (!isset($have[$id]) || $have[$id] < (int) $s['required_level']) { $gaps[] = $s['name'] . (isset($have[$id]) ? ' (level below ' . SB_LEVELS[(int) $s['required_level']] . ')' : ''); } }
    return [array_column($names, 'name'), !$gaps, $gaps, true];
}

/** Badge for staff lists. */
function sbt_badge(array $chk): string
{
    [$req, $ok, $gaps, $has] = $chk;
    if (!$has) { return '<span class="small text-muted">no skill set for this service</span>'; }
    return $ok ? '<span class="badge bg-success">Verified skills</span>' : '<span class="badge bg-warning text-dark" title="' . htmlspecialchars('Missing: ' . implode(', ', $gaps), ENT_QUOTES, 'UTF-8') . '">Not verified: ' . htmlspecialchars(implode(', ', $gaps), ENT_QUOTES, 'UTF-8') . '</span>';
}

/** Tasker (portal): declare a new skill or update a declaration; optional evidence file; optional request for verification. */
function sbt_declare(mysqli $conn, int $party, int $skillId, int $level, string $note, ?array $file, bool $askVerify): array
{
    [$ok, $msg, $psid] = sb_declare($conn, 'tasker', $party, $skillId, $level, mb_substr($note, 0, 500), 'self', null);
    if (!$ok && !$psid) { return [false, $msg]; }
    $ps = sb_person_skill($conn, (int) $psid);
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        try { $ref = evidence_save($conn, $file, null, EVIDENCE_TYPES, 8 * 1024 * 1024); sb_add_evidence($conn, $ps, null, 'document', $ref, null, 'Uploaded by the RM Tasker'); }
        catch (RuntimeException $e) { return [false, $e->getMessage()]; }
    }
    if ($ok && $askVerify) { sbt_request($conn, $party, (int) $psid, 'Verification requested with the declaration.'); }
    return [$ok || $psid > 0, $ok ? $msg . ($askVerify ? ' Verification requested.' : '') : $msg];
}

/** Tasker: request verification of one of their skills (one open request at a time). Staff are notified. */
function sbt_request(mysqli $conn, int $party, int $psid, string $body): array
{
    $ps = sb_person_skill($conn, $psid);
    if (!$ps || $ps['person_type'] !== 'tasker' || (int) $ps['person_id'] !== $party) { return [false, 'Skill not found.']; }
    if (in_array($ps['status'], ['Verified', 'Workplace Proven', 'Under Assessment'], true)) { return [false, 'This skill is already ' . $ps['status'] . '.']; }
    if ((int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_requests WHERE person_skill_id = $psid AND status = 'Open'"))[0] > 0) { return [false, 'You already asked; RISE MOTIVE will contact you.']; }
    $kind = 'assessment'; $b = mb_substr(trim($body) ?: 'Please verify this skill.', 0, 2000) . ' [RM Tasker request]'; $zero = 0;
    $s = mysqli_prepare($conn, 'INSERT INTO sb_requests (user_id, person_skill_id, kind, body) VALUES (?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'iiss', $zero, $psid, $kind, $b); mysqli_stmt_execute($s);
    sb_log($conn, null, 'tasker', $party, (int) $ps['skill_id'], 'Verification requested', mb_substr($body, 0, 300));
    try {
        require_once __DIR__ . '/notification_helper.php';
        $who = sb_person_name($conn, 'tasker', $party);
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1 AND role IN ('Admin', 'Manager')"), MYSQLI_ASSOC) as $u) { notifyUser($conn, (int) $u['id'], 'RM Tasker asks for skill verification', $who . ' — ' . $ps['skill'] . '. Open RM SkillBank → RM Taskers.'); }
    } catch (Throwable $e) { error_log('sbt_request notify: ' . $e->getMessage()); }
    return [true, 'Verification requested. RISE MOTIVE will assess the skill and you will see the result here.'];
}

/** Tasker: add evidence to one of their skills. */
function sbt_evidence(mysqli $conn, int $party, int $psid, ?array $file, string $note): array
{
    $ps = sb_person_skill($conn, $psid);
    if (!$ps || $ps['person_type'] !== 'tasker' || (int) $ps['person_id'] !== $party) { return [false, 'Skill not found.']; }
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { return [false, 'Choose the file (certificate, photo of your work, reference letter…).']; }
    try { $ref = evidence_save($conn, $file, null, EVIDENCE_TYPES, 8 * 1024 * 1024); } catch (RuntimeException $e) { return [false, $e->getMessage()]; }
    sb_add_evidence($conn, $ps, null, 'document', $ref, null, mb_substr(trim($note), 0, 300) ?: 'Uploaded by the RM Tasker');
    return [true, 'Evidence added.'];
}