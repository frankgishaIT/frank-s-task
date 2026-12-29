<?php
/**
 * NEW FILE: includes/lc_journey.php — RM LEARNING CENTRE: THE LEARNER'S JOURNEY ACROSS RM (spec 24 §9, §11, §12; batch 72).
 *
 *  Certificates for online courses   on the EXISTING certificate register (lc_certificates: same numbering, templates,
 *        QR code, public verification, revoke / reissue). Issued only when the access the learner holds includes a
 *        certificate (product "certificate" ticked), every published lesson is completed and every published
 *        Examination of the course is passed. learner_id keeps a child's certificate apart; source = 'online'.
 *  RM Digital Library                 resources stay in the library (no copies): a course's resources are the library
 *        documents linked to the course that the customer may open; online access now counts as being enrolled
 *        (see lib_access.php). A child in child mode opens only documents of their own courses.
 *  RM SkillBank                       a course can build SkillBank skills (Skill → courses). With a certificate, an
 *        RM Tasker with the same phone gets the skill declared with the certificate as evidence — never verified
 *        automatically: a SkillBank verifier decides.
 *  Notifications (daily)              examination closing soon, tutoring session tomorrow, contributor deadlines,
 *        "you have not studied for a week"; each sent once (lc_notices). Run from sms_cron.php (task "learning").
 *  Learner record                     lc9_record(): courses, progress, examinations, certificates, tutoring, invoices.
 */
require_once __DIR__ . '/lc_helpers.php';
require_once __DIR__ . '/lc_access.php';
require_once __DIR__ . '/lc_academic.php';

function lc9_ensure(mysqli $conn): void
{
    static $done = false; if ($done) { return; } $done = true;
    lc_acad_ensure($conn); lc3_ensure($conn);
    if (lc_setting($conn, 'journey_schema') === '1') { return; }
    $cols = []; try { $r = mysqli_query($conn, 'SHOW COLUMNS FROM lc_certificates'); while ($r && ($x = mysqli_fetch_assoc($r))) { $cols[] = strtolower($x['Field']); } } catch (Throwable $e) { }
    if (!in_array('learner_id', $cols, true)) { mysqli_query($conn, 'ALTER TABLE lc_certificates ADD COLUMN learner_id INT(11) NOT NULL DEFAULT 0'); }
    if (!in_array('source', $cols, true)) { mysqli_query($conn, "ALTER TABLE lc_certificates ADD COLUMN source VARCHAR(10) NOT NULL DEFAULT 'class'"); }
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS lc_notices (k VARCHAR(120) NOT NULL, at DATETIME NOT NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    lc_setting_set($conn, 'journey_schema', '1');
}

/** True the first time a key is seen (notifications are sent once). */
function lc9_once(mysqli $conn, string $key): bool
{
    $k = mysqli_real_escape_string($conn, mb_substr($key, 0, 120));
    if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_notices WHERE k = '$k'"))) { return false; }
    try { mysqli_query($conn, "INSERT INTO lc_notices (k, at) VALUES ('$k', '" . date('Y-m-d H:i:s') . "')"); } catch (Throwable $e) { return false; }
    return true;
}

function lc9_learner_name(mysqli $conn, int $cid, int $lid): string
{
    if ($lid) { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT TRIM(CONCAT(first_name, ' ', COALESCE(last_name, ''))) FROM lc_learners WHERE id = $lid AND guardian_customer_id = $cid")); if ($r) { return (string) $r[0]; } }
    return (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT name FROM customers WHERE id = $cid"))[0] ?? '');
}

/* ------------------------------------------------------------------ certificates */
/** The learner's valid online certificate of a course, if any. */
function lc9_cert(mysqli $conn, int $cid, int $lid, int $courseId): ?array
{
    lc9_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_certificates WHERE customer_id = $cid AND learner_id = $lid AND course_id = $courseId AND source = 'online' AND status = 'Valid' ORDER BY id DESC LIMIT 1"));
    return $r ?: null;
}

/**
 * Where the learner stands: ['offered' => access includes a certificate, 'have' => valid certificate, 'steps' => [[label, done]],
 * 'eligible' => can be issued now, 'grade' => best examination %].
 */
function lc9_cert_check(mysqli $conn, int $cid, int $lid, int $courseId): array
{
    lc9_ensure($conn);
    $offered = false;
    foreach (lc3_active($conn, $cid, $lid) as $e) {
        if (!lc3_covers_course($conn, $e, $courseId)) { continue; }
        $p = mysqli_fetch_row(mysqli_query($conn, 'SELECT certificate FROM lc_products WHERE id = ' . (int) $e['product_id']));
        if ($p && (int) $p[0]) { $offered = true; }
    }
    $pg = lc3_progress($conn, $cid, $courseId, $lid);
    $steps = [['Complete every lesson (' . $pg['done'] . ' of ' . $pg['lessons'] . ')', $pg['lessons'] > 0 && $pg['done'] >= $pg['lessons']]];
    $grade = null;
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, title FROM lc_papers WHERE course_id = $courseId AND status = 'published' AND kind = 'exam' ORDER BY id"), MYSQLI_ASSOC) as $P) {
            $best = mysqli_fetch_row(mysqli_query($conn, 'SELECT MAX(pct) FROM lc_exam_attempts WHERE paper_id = ' . (int) $P['id'] . " AND customer_id = $cid AND learner_id = $lid AND status = 'marked' AND passed = 1"));
            $ok = $best && $best[0] !== null; if ($ok) { $grade = max((float) $grade, (float) $best[0]); }
            $steps[] = ['Pass the examination “' . $P['title'] . '”', $ok];
        }
    } catch (Throwable $e) { /* examinations not installed */ }
    $have = lc9_cert($conn, $cid, $lid, $courseId);
    // a REVOKED certificate is never issued again by itself or by the learner: RISE MOTIVE decides (Learner records)
    $revoked = (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_certificates WHERE customer_id = $cid AND learner_id = $lid AND course_id = $courseId AND source = 'online' AND status = 'Revoked'"));
    $all = !in_array(false, array_column($steps, 1), true);
    return ['offered' => $offered, 'have' => $have, 'steps' => $steps, 'met' => $offered && $all, 'revoked' => $revoked && !$have, 'eligible' => $offered && $all && !$have && !$revoked, 'grade' => $grade, 'progress' => $pg];
}

/** Issues the online certificate (on the existing register). $replaces: reissue of a certificate. */
function lc9_issue(mysqli $conn, int $cid, int $lid, int $courseId, ?array $replaces = null, ?int $by = null): array
{
    $chk = lc9_cert_check($conn, $cid, $lid, $courseId);
    $staffAfterRevoke = $by && $chk['revoked'] && $chk['met'];
    if (!$replaces && !$chk['eligible'] && !$staffAfterRevoke) { throw new RuntimeException($chk['have'] ? 'The certificate was already issued.' : ($chk['revoked'] ? 'The certificate of this course was revoked: please contact RISE MOTIVE.' : ($chk['offered'] ? 'The requirements are not met yet.' : 'This access does not include a certificate.'))); }
    require_once __DIR__ . '/lc_finance.php';
    if (function_exists('lc_clearance_ok') && !lc_clearance_ok($conn, $cid, 'certificate')) { throw new RuntimeException('Invoices are overdue: the certificate is issued once they are paid.'); }
    $course = lc_course($conn, $courseId); if (!$course) { throw new RuntimeException('Course not found.'); }
    $name = $replaces ? (string) $replaces['student_name'] : lc9_learner_name($conn, $cid, $lid);
    if ($replaces) { $nm = lc9_learner_name($conn, $cid, $lid); if ($nm !== '') { $name = $nm; } }
    $last = mysqli_fetch_row(mysqli_query($conn, "SELECT MAX(completed_at) FROM lc_progress WHERE customer_id = $cid AND learner_id = $lid AND course_id = $courseId"))[0] ?? null;
    $done = $last ? substr((string) $last, 0, 10) : date('Y-m-d'); if ($done > date('Y-m-d')) { $done = date('Y-m-d'); }
    $grade = $chk['grade'] !== null ? rtrim(rtrim(number_format($chk['grade'], 1), '0'), '.') . '%' : ($replaces['grade'] ?? null);
    $no = lc_cert_number($conn); $tok = bin2hex(random_bytes(12)); $now = date('Y-m-d H:i:s'); $title = (string) $course['title']; $rep = $replaces ? (int) $replaces['id'] : null; $zero = 0; $src = 'online';
    $s = mysqli_prepare($conn, 'INSERT INTO lc_certificates (number, token, customer_id, enrollment_id, class_id, course_id, student_name, course_title, grade, completed_on, issued_at, issued_by, replaces_id, learner_id, source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'ssiiiisssssiiis', $no, $tok, $cid, $zero, $zero, $courseId, $name, $title, $grade, $done, $now, $by, $rep, $lid, $src); mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    require_once __DIR__ . '/lc_docs.php';
    $tpl = lc_doc_pick($conn, 'certificate', $courseId); if ($tpl) { mysqli_query($conn, 'UPDATE lc_certificates SET template_id = ' . (int) $tpl['id'] . ', template_version = ' . (int) $tpl['version'] . " WHERE id = $id"); }
    if ($replaces) { mysqli_query($conn, "UPDATE lc_certificates SET status = 'Replaced', replaced_by_id = $id WHERE id = " . (int) $replaces['id']); }
    lc_audit($conn, $replaces ? 'certificate_reissue' : 'certificate_issue', 'certificate', $id, ['number' => $no, 'online' => true, 'learner' => $lid, 'replaces' => $replaces['number'] ?? null], $cid);
    lc3_notify($conn, $cid, 'Certificate issued' . ($lid ? ' for ' . $name : ''), 'Certificate ' . $no . ' — ' . $title . '. Download it from the course page; anyone can verify it with its number.', 'learn_course.php?id=' . $courseId);
    $cert = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_certificates WHERE id = $id"));
    try { lc9_skillbank($conn, $cid, $courseId, $cert); } catch (Throwable $e) { error_log('lc9 skillbank: ' . $e->getMessage()); }
    return $cert;
}

/* ------------------------------------------------------------------ SkillBank */
/** SkillBank skills a course builds (Skill → Courses). */
function lc9_skills(mysqli $conn, int $courseId): array
{
    $o = [];
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, name, required_level, course_ids FROM sb_skills WHERE is_active = 1 AND course_ids IS NOT NULL AND course_ids <> ''"), MYSQLI_ASSOC) as $s) {
            if (in_array($courseId, array_map('intval', explode(',', (string) $s['course_ids'])), true)) { $o[] = $s; }
        }
    } catch (Throwable $e) { }
    return $o;
}
/** With a certificate: the RM Tasker with the same phone gets the course's skills declared with the certificate as evidence (not verified). */
function lc9_skillbank(mysqli $conn, int $cid, int $courseId, array $cert): int
{
    if ((int) $cert['learner_id']) { return 0; } // a child's certificate is not an adult's work profile
    $skills = lc9_skills($conn, $courseId); if (!$skills) { return 0; }
    $ph = preg_replace('/\D/', '', (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT phone FROM customers WHERE id = $cid"))[0] ?? '')); if (strlen($ph) < 9) { return 0; }
    $l9 = mysqli_real_escape_string($conn, substr($ph, -9));
    $party = mysqli_fetch_row(mysqli_query($conn, "SELECT bp.id FROM business_parties bp JOIN dl_taskers t ON t.party_id = bp.id WHERE bp.type = 'Tasker' AND RIGHT(REPLACE(REPLACE(bp.phone, ' ', ''), '+', ''), 9) = '$l9' LIMIT 1"));
    if (!$party) { return 0; }
    require_once __DIR__ . '/skillbank_helpers.php'; sb_ensure($conn); $n = 0;
    foreach ($skills as $s) {
        $note = 'RM Learning Centre certificate ' . $cert['number'] . ' — ' . $cert['course_title'];
        [, , $psid] = sb_declare($conn, 'tasker', (int) $party[0], (int) $s['id'], max(1, min(4, (int) $s['required_level'])), $note, 'course', null);
        if (!$psid) { continue; }
        $ps = sb_person_skill($conn, (int) $psid); if (!$ps) { continue; }
        sb_add_evidence($conn, $ps, null, 'certificate', null, lc_cert_verify_url($conn, $cert), $note . ' (verify with the link)'); $n++;
    }
    return $n;
}

/* ------------------------------------------------------------------ RM Digital Library */
/** Library documents of a course that the customer may open (newest first). */
function lc9_course_library(mysqli $conn, int $cid, int $courseId): array
{
    try {
        if (!is_file(__DIR__ . '/lib_access.php')) { return []; }
        require_once __DIR__ . '/lib_access.php'; lib_access_ensure($conn);
        if (lib_aud_settings($conn)['portal_enabled'] !== '1') { return []; }
        return lib_customer_documents($conn, $cid, '', $courseId);
    } catch (Throwable $e) { return []; }
}
/** Child mode: a document opens only when it belongs to one of the child's own courses. */
function lc9_child_doc_ok(mysqli $conn, int $cid, int $lid, int $docId): bool
{
    $courses = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT course_id FROM lib_doc_courses WHERE document_id = $docId UNION SELECT course_id FROM lib_documents WHERE id = $docId AND course_id IS NOT NULL"), MYSQLI_NUM), 0));
    foreach (array_unique($courses) as $c) { foreach (lc3_active($conn, $cid, $lid) as $e) { if ($c && lc3_covers_course($conn, $e, $c)) { return true; } } }
    return false;
}

/* ------------------------------------------------------------------ the learner's record */
/** Everything about one learner (account holder or child): the "learning journey" (spec §9.3). */
function lc9_record(mysqli $conn, int $cid, int $lid): array
{
    lc9_ensure($conn);
    $courses = [];
    foreach (lc3_catalogue($conn) as $c) { foreach (lc3_active($conn, $cid, $lid) as $e) { if (lc3_covers_course($conn, $e, (int) $c['id']) || (in_array($e['kind'], ['unit', 'lesson', 'activity', 'exam'], true) && (int) $e['course_id'] === (int) $c['id'])) { $courses[(int) $c['id']] = $c; } } }
    foreach ($courses as $k => $c) { $courses[$k]['pg'] = lc3_progress($conn, $cid, $k, $lid); }
    $ents = mysqli_fetch_all(mysqli_query($conn, "SELECT e.*, p.name pname, p.kind pkind FROM lc_entitlements e JOIN lc_products p ON p.id = e.product_id WHERE e.customer_id = $cid AND e.learner_id = $lid ORDER BY e.id DESC"), MYSQLI_ASSOC);
    $exams = []; try { $exams = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, p.title ptitle FROM lc_exam_attempts a JOIN lc_papers p ON p.id = a.paper_id WHERE a.customer_id = $cid AND a.learner_id = $lid AND a.status <> 'void' ORDER BY a.id DESC LIMIT 50"), MYSQLI_ASSOC); } catch (Throwable $e) { }
    $certs = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_certificates WHERE customer_id = $cid AND learner_id = $lid ORDER BY id DESC"), MYSQLI_ASSOC);
    $tutor = []; try { $tutor = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_tutor_requests WHERE customer_id = $cid AND learner_id = $lid ORDER BY id DESC LIMIT 50"), MYSQLI_ASSOC); } catch (Throwable $e) { }
    $acts = mysqli_fetch_all(mysqli_query($conn, "SELECT t.*, a.title atitle, a.course_id FROM lc_activity_attempts t JOIN lc_activities a ON a.id = t.activity_id WHERE t.customer_id = $cid AND t.learner_id = $lid ORDER BY t.id DESC LIMIT 200"), MYSQLI_ASSOC);
    $latest = []; foreach ($acts as $t) { if (!isset($latest[(int) $t['activity_id']])) { $latest[(int) $t['activity_id']] = $t; } }
    $weak = array_values(array_filter($latest, function ($t) { return $t['status'] === 'marked' && $t['passed'] !== null && !(int) $t['passed']; }));
    $sales = array_values(array_unique(array_filter(array_merge(array_column($ents, 'sale_id'), array_column($tutor, 'sale_id')))));
    $inv = $sales ? mysqli_fetch_all(mysqli_query($conn, 'SELECT id, sale_date, total_amount, amount_paid, status FROM sales WHERE id IN (' . implode(',', array_map('intval', $sales)) . ') ORDER BY id DESC'), MYSQLI_ASSOC) : [];
    $owed = 0.0; foreach ($inv as $s) { if (!in_array($s['status'], ['Cancelled', 'Refunded', 'Reversed'], true)) { $owed += max(0, (float) $s['total_amount'] - (float) $s['amount_paid']); } }
    return ['courses' => $courses, 'entitlements' => $ents, 'exams' => $exams, 'certificates' => $certs, 'tutoring' => $tutor, 'attempts' => $acts, 'weak' => $weak, 'invoices' => $inv, 'owed' => $owed];
}

/* ------------------------------------------------------------------ daily notices */
function lc9_daily(mysqli $conn): array
{
    lc9_ensure($conn);
    $n = ['access_changes' => 0, 'exam_reminders' => 0, 'session_reminders' => 0, 'deadline_reminders' => 0, 'study_nudges' => 0, 'certificates' => 0, 'admission_letters' => 0];
    // NEW (batch 74): every admitted applicant has an admission letter (issued here if it was missed)
    try { require_once __DIR__ . '/lc_admission.php'; $n['admission_letters'] = lc_adm_sweep($conn)['issued']; } catch (Throwable $e) { error_log('lc9 admission letters: ' . $e->getMessage()); }
    $n['access_changes'] = lc3_sync($conn);
    if (is_file(__DIR__ . '/lc_work.php')) { require_once __DIR__ . '/lc_work.php'; try { $n['access_changes'] += lc8_tsync($conn); } catch (Throwable $e) { } }
    $now = date('Y-m-d H:i:s'); $in48 = date('Y-m-d H:i:s', time() + 48 * 3600); $in24 = date('Y-m-d H:i:s', time() + 24 * 3600);
    $holders = mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT customer_id, learner_id FROM lc_entitlements WHERE status = 'active'"), MYSQLI_NUM);
    // examinations closing in the next 48 hours, not yet attempted
    try {
        require_once __DIR__ . '/lc_exam.php'; lc7_ensure($conn);
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_papers WHERE status = 'published' AND closes_at IS NOT NULL AND closes_at > '$now' AND closes_at <= '$in48'"), MYSQLI_ASSOC) as $P) {
            foreach ($holders as [$c, $l]) {
                if (lc7_can($conn, (int) $c, (int) $l, $P) !== '' || lc7_attempts($conn, (int) $P['id'], (int) $c, (int) $l)) { continue; }
                if (!lc9_once($conn, "exam:{$P['id']}:$c:$l")) { continue; }
                $who = (int) $l ? ' for ' . lc9_learner_name($conn, (int) $c, (int) $l) : '';
                lc3_notify($conn, (int) $c, 'Examination closes soon' . $who, '“' . $P['title'] . '” closes on ' . date('d M Y H:i', strtotime($P['closes_at'])) . '. Start it before then.', 'learn_exam.php?id=' . (int) $P['id']); $n['exam_reminders']++;
            }
        }
    } catch (Throwable $e) { error_log('lc9 exams: ' . $e->getMessage()); }
    // tutoring sessions in the next 24 hours
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_tutor_requests WHERE status = 'scheduled' AND scheduled_at > '$now' AND scheduled_at <= '$in24'"), MYSQLI_ASSOC) as $r) {
            if (!lc9_once($conn, 'session:' . (int) $r['id'] . ':' . $r['scheduled_at'])) { continue; }
            $ref = lc8_tref((int) $r['id']); $when = date('D d M H:i', strtotime($r['scheduled_at']));
            lc3_notify($conn, (int) $r['customer_id'], 'Tutoring session ' . $when, $ref . ': ' . $r['subject'] . ($r['meeting'] ? ' · ' . $r['meeting'] : ''), 'learn_tutor.php?id=' . (int) $r['id']);
            if ($r['party_id']) { lc8_notify_party($conn, (int) $r['party_id'], $ref, 'Reminder: tutoring session ' . $ref . ' (' . $r['subject'] . ') on ' . $when . '.', 'tasker_learning.php?tab=tutoring'); }
            $n['session_reminders']++;
        }
        // contributor deadlines (48 h before; and once when passed, to RISE MOTIVE)
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_assignments WHERE status IN ('offered', 'accepted', 'revision') AND deadline IS NOT NULL AND deadline <= '$in48'"), MYSQLI_ASSOC) as $a) {
            $ref = lc8_ref((int) $a['id']);
            if ($a['deadline'] > $now) { if (lc9_once($conn, 'deadline:' . $a['id'] . ':' . $a['deadline'])) { lc8_notify_party($conn, (int) $a['party_id'], $ref, 'Reminder: "' . $a['title'] . '" is due on ' . date('d M Y H:i', strtotime($a['deadline'])) . '.', 'tasker_learning.php?a=' . (int) $a['id']); $n['deadline_reminders']++; } }
            elseif (lc9_once($conn, 'late:' . $a['id'] . ':' . $a['deadline'])) { lc8_notify_staff($conn, 'Learning work overdue: ' . $ref, '"' . $a['title'] . '" was due on ' . date('d M Y H:i', strtotime($a['deadline'])) . '.'); $n['deadline_reminders']++; }
        }
    } catch (Throwable $e) { error_log('lc9 tutoring/work: ' . $e->getMessage()); }
    // learners who have not studied for 7 days (once every 14 days per course); automatic certificates
    $period = (int) floor(time() / (14 * 86400)); $auto = lc_setting($conn, 'online_cert_auto') !== '0';
    foreach ($holders as [$c, $l]) {
        $c = (int) $c; $l = (int) $l;
        foreach (lc9_record_courses($conn, $c, $l) as $courseId) {
            $pg = lc3_progress($conn, $c, $courseId, $l);
            if ($auto && $pg['lessons'] && $pg['done'] >= $pg['lessons']) { try { $chk = lc9_cert_check($conn, $c, $l, $courseId); if ($chk['eligible']) { lc9_issue($conn, $c, $l, $courseId); $n['certificates']++; continue; } } catch (Throwable $e) { } }
            if ($pg['pct'] >= 100 || !$pg['last'] || strtotime((string) $pg['last']['last_at']) > time() - 7 * 86400) { continue; }
            if (!lc9_once($conn, "idle:$c:$l:$courseId:$period")) { continue; }
            $title = (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT title FROM lc_courses WHERE id = $courseId"))[0] ?? '');
            lc3_notify($conn, $c, 'Continue ' . $title . ($l ? ' with ' . lc9_learner_name($conn, $c, $l) : ''), $pg['done'] . ' of ' . $pg['lessons'] . ' lessons done. A few minutes today keeps the progress going.', 'learn_lesson.php?id=' . (int) $pg['resume']);
            $n['study_nudges']++;
        }
    }
    return $n;
}
/** Courses a learner has access to (ids). */
function lc9_record_courses(mysqli $conn, int $cid, int $lid): array
{
    $o = [];
    foreach (lc3_catalogue($conn) as $c) { foreach (lc3_active($conn, $cid, $lid) as $e) { if (lc3_covers_course($conn, $e, (int) $c['id'])) { $o[(int) $c['id']] = true; } } }
    return array_keys($o);
}