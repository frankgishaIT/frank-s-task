<?php
/**
 * NEW FILE: includes/lc_work.php — RM LEARNING CENTRE: CONTRIBUTORS, TUTORS, ATTRIBUTION AND THEIR PAYMENTS
 * (spec 24 §6–8 and §13, batch 71).
 *
 * No separate portal: an external contributor or tutor is an RM Tasker (business party of type Tasker) who signs in
 * to the existing portal with the RM Tasker ID. lc_contributors adds the learning roles to that Tasker. A Tasker sees
 * only the learning work given to them, their own tutoring sessions and their own money.
 *
 *  Content work   lc_assignments (agreed payment and conditions) → versions submitted by the contributor →
 *                 academic review → quality review (another person unless Administrator) → approved, or back for
 *                 revision. Every step is in lc_assignment_log with the person who did it.
 *  Earning        calculated ONLY at approval: fixed amount, or rate × approved units, or the contract amount.
 *                 A submitted, rejected or cancelled deliverable never creates an amount payable.
 *  Tutoring       learner request → RISE MOTIVE chooses a tutor and the price → the tutor accepts the time →
 *                 invoice (an RM sale) → paid → scheduled → delivered (tutor) → completed (learner or staff).
 *                 The price is split: RM commission (RM revenue) and the tutor's amount (payable only once completed).
 *  Payments       lc_work_payments: one per payment, posted ONCE as an Expense in Transactions through the funds
 *                 (categories "RM Learning contributor payments" / "RM Tutor payments"); never above what is owed,
 *                 never with a reference already used.
 *  Attribution    approved course work adds the contributor (and the academic reviewer) to the course's existing
 *                 "Made and checked by" list (lc_course_people, batch 62), with the qualifications and affiliation
 *                 only when RISE MOTIVE verified them on the contributor's profile.
 */
require_once __DIR__ . '/lc_helpers.php';
require_once __DIR__ . '/lc_access.php';

const LC8_ROLES = ['expert' => 'Subject matter expert', 'developer' => 'Course developer', 'academic' => 'Academic content contributor', 'activity' => 'Practical activity developer',
    'assessment' => 'Assessment developer', 'tutor' => 'Tutor', 'assessor' => 'Practical assessor'];
const LC8_WORK_KINDS = ['course' => 'A full course', 'lesson' => 'Lessons', 'activity' => 'Practical activities', 'exam' => 'Examination / question set', 'assignment' => 'Other assignment'];
const LC8_PAY_MODELS = ['fixed' => 'Fixed amount for the work', 'unit' => 'Per approved unit', 'contract' => 'Contract amount'];
const LC8_STATUS = ['offered' => 'Waiting for the contributor', 'accepted' => 'In progress', 'declined' => 'Declined', 'submitted' => 'Submitted — academic review',
    'quality' => 'Quality review', 'revision' => 'Revision requested', 'approved' => 'Approved', 'cancelled' => 'Cancelled'];
const LC8_T_STATUS = ['requested' => 'Looking for a tutor', 'offered' => 'Waiting for the tutor', 'payment' => 'Waiting for payment', 'scheduled' => 'Scheduled',
    'delivered' => 'Session given — please confirm', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
const LC8_T_KINDS = ['subject' => 'Help with a subject', 'exam' => 'Examination preparation', 'course' => 'Help with an online course', 'other' => 'Other support'];
const LC8_PAY_METHODS = ['Mobile Money', 'Bank transfer', 'Cash', 'Cheque'];
const LC8_FILE_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'application/zip' => 'zip', 'text/plain' => 'txt',
    'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/vnd.ms-excel' => 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx', 'application/vnd.ms-powerpoint' => 'ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    'video/mp4' => 'mp4', 'audio/mpeg' => 'mp3'];

function lc8_ensure(mysqli $conn): void
{
    static $done = false; if ($done) { return; } $done = true;
    require_once __DIR__ . '/lc_content.php'; lc2_ensure($conn);
    if (lc_setting($conn, 'work_schema') === '1') { return; }
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'; $q = function ($s) use ($conn) { mysqli_query($conn, $s); };
    $q("CREATE TABLE IF NOT EXISTS lc_contributors (party_id INT(11) NOT NULL, roles VARCHAR(120) NOT NULL DEFAULT '', status VARCHAR(10) NOT NULL DEFAULT 'active', headline VARCHAR(150) NULL, bio TEXT NULL,
        qualifications TEXT NULL, qual_verified TINYINT(1) NOT NULL DEFAULT 0, experience TEXT NULL, affiliation VARCHAR(200) NULL, aff_verified TINYINT(1) NOT NULL DEFAULT 0, verified_by INT(11) NULL, verified_at DATETIME NULL,
        subjects VARCHAR(255) NULL, languages VARCHAR(120) NULL, modes VARCHAR(20) NOT NULL DEFAULT 'online', group_ok TINYINT(1) NOT NULL DEFAULT 0, location VARCHAR(150) NULL, availability VARCHAR(255) NULL,
        rate_hour DECIMAL(12,2) NULL, rate_session DECIMAL(12,2) NULL, commission_pct DECIMAL(5,2) NULL, tutor_status VARCHAR(10) NOT NULL DEFAULT 'none', photo_ref VARCHAR(40) NULL,
        created_by INT(11) NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL, PRIMARY KEY (party_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_assignments (id INT(11) NOT NULL AUTO_INCREMENT, party_id INT(11) NOT NULL, title VARCHAR(200) NOT NULL, kind VARCHAR(12) NOT NULL DEFAULT 'assignment', course_id INT(11) NULL,
        brief MEDIUMTEXT NULL, deadline DATETIME NULL, pay_model VARCHAR(10) NOT NULL DEFAULT 'fixed', unit_label VARCHAR(40) NULL, units INT(11) NULL, rate DECIMAL(12,2) NULL, amount DECIMAL(12,2) NULL,
        conditions VARCHAR(500) NULL, status VARCHAR(10) NOT NULL DEFAULT 'offered', approved_units INT(11) NULL, earned DECIMAL(12,2) NULL, academic_by INT(11) NULL, academic_at DATETIME NULL,
        approved_by INT(11) NULL, approved_at DATETIME NULL, assigned_by INT(11) NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY p (party_id), KEY s (status)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_assignment_versions (id INT(11) NOT NULL AUTO_INCREMENT, assignment_id INT(11) NOT NULL, version INT(11) NOT NULL, note TEXT NULL, files TEXT NULL, submitted_at DATETIME NOT NULL, PRIMARY KEY (id), KEY a (assignment_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_assignment_log (id INT(11) NOT NULL AUTO_INCREMENT, assignment_id INT(11) NOT NULL, actor VARCHAR(12) NOT NULL, user_id INT(11) NULL, action VARCHAR(30) NOT NULL,
        from_status VARCHAR(10) NULL, to_status VARCHAR(10) NULL, comment TEXT NULL, at DATETIME NOT NULL, PRIMARY KEY (id), KEY a (assignment_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_tutor_requests (id INT(11) NOT NULL AUTO_INCREMENT, customer_id INT(11) NOT NULL, learner_id INT(11) NOT NULL DEFAULT 0, kind VARCHAR(10) NOT NULL DEFAULT 'subject',
        subject VARCHAR(150) NOT NULL, course_id INT(11) NULL, topic VARCHAR(255) NULL, challenge TEXT NULL, mode VARCHAR(10) NOT NULL DEFAULT 'online', group_size INT(11) NOT NULL DEFAULT 1, location VARCHAR(200) NULL,
        preferred_party INT(11) NULL, preferred_at DATETIME NULL, minutes INT(11) NOT NULL DEFAULT 60, party_id INT(11) NULL, price DECIMAL(12,2) NULL, commission_pct DECIMAL(5,2) NULL, tutor_amount DECIMAL(12,2) NULL,
        sale_id INT(11) NULL, scheduled_at DATETIME NULL, meeting VARCHAR(255) NULL, status VARCHAR(10) NOT NULL DEFAULT 'requested', tutor_notes TEXT NULL, delivered_at DATETIME NULL, completed_at DATETIME NULL,
        completed_by VARCHAR(10) NULL, cancelled_at DATETIME NULL, cancelled_by VARCHAR(10) NULL, cancel_reason VARCHAR(300) NULL, late_cancel TINYINT(1) NOT NULL DEFAULT 0, rating INT(11) NULL, review TEXT NULL,
        review_status VARCHAR(10) NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY c (customer_id), KEY p (party_id), KEY s (status)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_tutor_log (id INT(11) NOT NULL AUTO_INCREMENT, request_id INT(11) NOT NULL, actor VARCHAR(10) NOT NULL, user_id INT(11) NULL, action VARCHAR(30) NOT NULL, note TEXT NULL, at DATETIME NOT NULL, PRIMARY KEY (id), KEY r (request_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_work_payments (id INT(11) NOT NULL AUTO_INCREMENT, party_id INT(11) NOT NULL, assignment_id INT(11) NULL, request_id INT(11) NULL, amount DECIMAL(12,2) NOT NULL, paid_on DATE NOT NULL,
        method VARCHAR(20) NOT NULL, reference VARCHAR(80) NOT NULL, fund_id INT(11) NULL, transaction_id INT(11) NULL, status VARCHAR(10) NOT NULL DEFAULT 'recorded', recorded_by INT(11) NULL, created_at DATETIME NOT NULL,
        PRIMARY KEY (id), KEY p (party_id), KEY r (reference)) $T");
    try { $have = []; $r = mysqli_query($conn, 'SHOW COLUMNS FROM lc_course_people'); while ($r && ($x = mysqli_fetch_assoc($r))) { $have[] = strtolower($x['Field']); } if ($have && !in_array('party_id', $have, true)) { $q('ALTER TABLE lc_course_people ADD COLUMN party_id INT(11) NULL'); } } catch (Throwable $e) { }
    lc_setting_set($conn, 'work_schema', '1');
}

function lc8_ref(int $id): string { return 'LW' . str_pad((string) $id, 5, '0', STR_PAD_LEFT); }
function lc8_tref(int $id): string { return 'TU' . str_pad((string) $id, 5, '0', STR_PAD_LEFT); }
function lc8_money($v): string { return 'RWF ' . number_format((float) $v, 0); }
function lc8_now(): string { return date('Y-m-d H:i:s'); }

/** The learning profile of a Tasker (null when the Tasker is not a learning contributor). */
function lc8_contributor(mysqli $conn, int $pid): ?array
{
    lc8_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT c.*, bp.name, bp.business_name, bp.phone, bp.email FROM lc_contributors c JOIN business_parties bp ON bp.id = c.party_id WHERE c.party_id = $pid"));
    if (!$r) { return null; }
    $r['display'] = trim((string) $r['business_name']) ?: trim((string) $r['name']);
    $r['role_list'] = array_values(array_filter(explode(',', (string) $r['roles']), function ($x) { return isset(LC8_ROLES[$x]); }));
    return $r;
}
function lc8_is_tutor(?array $c): bool { return $c && in_array('tutor', $c['role_list'], true) && $c['status'] === 'active'; }
function lc8_roles_text(array $c): string { return implode(', ', array_map(function ($r) { return LC8_ROLES[$r]; }, $c['role_list'])); }

/** Approved tutors (shown to learners). */
function lc8_tutors(mysqli $conn, string $subject = ''): array
{
    lc8_ensure($conn);
    $w = $subject !== '' ? " AND (c.subjects LIKE '%" . mysqli_real_escape_string($conn, addcslashes($subject, '%_')) . "%' OR c.headline LIKE '%" . mysqli_real_escape_string($conn, addcslashes($subject, '%_')) . "%')" : '';
    $o = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT c.party_id FROM lc_contributors c WHERE c.status = 'active' AND c.tutor_status = 'approved' AND c.roles LIKE '%tutor%'$w ORDER BY c.party_id"), MYSQLI_NUM) as [$p]) {
        $t = lc8_contributor($conn, (int) $p); $t['rating'] = lc8_rating($conn, (int) $p); $o[] = $t;
    }
    return $o;
}
function lc8_rating(mysqli $conn, int $pid): array
{
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT AVG(rating), COUNT(*) FROM lc_tutor_requests WHERE party_id = $pid AND rating IS NOT NULL AND review_status = 'approved'"));
    return ['avg' => $r[1] ? round((float) $r[0], 1) : null, 'n' => (int) $r[1]];
}

/** What a learner may see about a person: qualifications and affiliation only once verified. */
function lc8_public(array $c): array
{
    return ['name' => $c['display'], 'headline' => $c['headline'], 'bio' => $c['bio'], 'experience' => $c['experience'], 'subjects' => $c['subjects'], 'languages' => $c['languages'],
        'modes' => $c['modes'], 'group_ok' => (int) $c['group_ok'], 'availability' => $c['availability'], 'qualifications' => (int) $c['qual_verified'] ? $c['qualifications'] : null,
        'affiliation' => (int) $c['aff_verified'] ? $c['affiliation'] : null, 'verified' => (int) $c['qual_verified'] || (int) $c['aff_verified']];
}

/** Adds a person to a course's "Made and checked by" list (once per role). Verified details only. */
function lc8_add_credit(mysqli $conn, int $courseId, string $role, ?int $party, ?int $user, string $name, ?string $bg = null): void
{
    lc8_ensure($conn);
    if (!isset(LC2_ROLES[$role])) { return; }
    $w = $party ? "party_id = $party" : ($user ? "user_id = $user" : "name = '" . mysqli_real_escape_string($conn, $name) . "'");
    if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_course_people WHERE course_id = $courseId AND role = '$role' AND $w"))) { return; }
    $qual = null; $aff = null; $exp = null; $vb = null; $va = null; $vn = null;
    if ($party && ($c = lc8_contributor($conn, $party))) {
        $bg = $bg ?: $c['headline'];
        if ((int) $c['qual_verified']) { $qual = mb_substr((string) $c['qualifications'], 0, 250); }
        if ((int) $c['aff_verified']) { $aff = mb_substr((string) $c['affiliation'], 0, 200); }
        if ($qual || $aff) { $vb = $c['verified_by'] ? (int) $c['verified_by'] : null; $va = $c['verified_at']; $vn = 'Verified on the contributor profile'; }
    }
    $now = lc8_now(); $sort = (int) array_search($role, array_keys(LC2_ROLES), true);
    $s = mysqli_prepare($conn, 'INSERT INTO lc_course_people (course_id, role, user_id, party_id, name, qualification, background, affiliation, experience, verified_by, verified_at, verify_note, sort, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'isiisssssissis', $courseId, $role, $user, $party, $name, $qual, $bg, $aff, $exp, $vb, $va, $vn, $sort, $now); mysqli_stmt_execute($s);
}

/* ------------------------------------------------------------------ notifications */
function lc8_notify_party(mysqli $conn, int $pid, string $ref, string $message, string $link = 'tasker_learning.php'): void
{
    $t = mysqli_fetch_assoc(mysqli_query($conn, "SELECT name, business_name, phone, email FROM business_parties WHERE id = $pid")); if (!$t) { return; }
    $first = trim(explode(' ', trim((string) $t['name']))[0] ?? '') ?: 'RM Tasker';
    try {
        require_once __DIR__ . '/sms_center.php';
        if (function_exists('sms_notify')) { sms_notify($conn, 'DL_TASK_UPDATE', (string) $t['phone'], ['tasker_name' => $first, 'service' => 'RM Learning Centre', 'reference' => $ref, 'amount' => '', 'deadline' => '',
            'task_link' => 'https://' . (defined('SMS_PORTAL_URL_C') ? SMS_PORTAL_URL_C : 'myspace.risemotive.rw/portal') . '/' . $link, 'whatsapp' => '', 'message' => $message], ['to' => 'tasker', 'ref_type' => 'lc_work', 'ref_id' => $pid, 'user' => (int) ($_SESSION['user_id'] ?? 0) ?: null]); }
    } catch (Throwable $e) { error_log('lc8 sms: ' . $e->getMessage()); }
}
function lc8_notify_staff(mysqli $conn, string $title, string $message): void
{
    require_once __DIR__ . '/notification_helper.php';
    $ids = [];
    try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1"), MYSQLI_NUM) as [$u]) { if (function_exists('access_user_breakdown')) { $b = access_user_breakdown($conn, (int) $u)['effective'] ?? []; if (in_array('learning.contributors', $b, true)) { $ids[] = (int) $u; } } } } catch (Throwable $e) { }
    foreach (array_slice($ids, 0, 30) as $u) { try { notifyUser($conn, $u, $title, $message); } catch (Throwable $e) { } }
}

/* ------------------------------------------------------------------ content work */
function lc8_assignment(mysqli $conn, int $id, ?int $pid = null): ?array
{
    lc8_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT a.*, c.title ctitle FROM lc_assignments a LEFT JOIN lc_courses c ON c.id = a.course_id WHERE a.id = $id" . ($pid !== null ? " AND a.party_id = $pid" : '')));
    if ($r) { $r['ref'] = lc8_ref((int) $r['id']); $r['agreed'] = lc8_agreed($r); }
    return $r ?: null;
}
/** The agreed amount (the most that can become payable). */
function lc8_agreed(array $a): float
{
    if ($a['pay_model'] === 'unit') { return round((float) $a['rate'] * (int) $a['units'], 2); }
    return round((float) $a['amount'], 2);
}
function lc8_pay_text(array $a): string
{
    if ($a['pay_model'] === 'unit') { return lc8_money($a['rate']) . ' per approved ' . ($a['unit_label'] ?: 'unit') . ' × ' . (int) $a['units'] . ' = up to ' . lc8_money(lc8_agreed($a)); }
    return lc8_money($a['amount']) . ($a['pay_model'] === 'contract' ? ' (contract)' : ' for the work');
}
function lc8_log(mysqli $conn, int $aid, string $actor, ?int $uid, string $action, ?string $from, ?string $to, ?string $comment = null): void
{
    $now = lc8_now(); $s = mysqli_prepare($conn, 'INSERT INTO lc_assignment_log (assignment_id, actor, user_id, action, from_status, to_status, comment, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'isisssss', $aid, $actor, $uid, $action, $from, $to, $comment, $now); mysqli_stmt_execute($s);
}
function lc8_move(mysqli $conn, array $a, string $to, string $actor, ?int $uid, string $action, ?string $comment = null, array $set = []): void
{
    $now = lc8_now(); $sql = "status = '" . mysqli_real_escape_string($conn, $to) . "', updated_at = '$now'";
    foreach ($set as $k => $v) { $sql .= ', ' . $k . ' = ' . ($v === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string) $v) . "'"); }
    mysqli_query($conn, "UPDATE lc_assignments SET $sql WHERE id = " . (int) $a['id'] . " AND status = '" . mysqli_real_escape_string($conn, $a['status']) . "'");
    if (mysqli_affected_rows($conn) < 1) { throw new RuntimeException('This work was changed by someone else: open it again.'); }
    lc8_log($conn, (int) $a['id'], $actor, $uid, $action, $a['status'], $to, $comment);
}
function lc8_versions(mysqli $conn, int $aid): array
{
    $o = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_assignment_versions WHERE assignment_id = $aid ORDER BY version DESC"), MYSQLI_ASSOC);
    foreach ($o as &$v) { $v['files'] = json_decode((string) $v['files'], true) ?: []; } unset($v); return $o;
}
function lc8_history(mysqli $conn, int $aid): array
{
    return mysqli_fetch_all(mysqli_query($conn, "SELECT l.*, u.names uname FROM lc_assignment_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.assignment_id = $aid ORDER BY l.id DESC"), MYSQLI_ASSOC);
}

/** The contributor sends a version (text and up to 5 files from $_FILES[$field]). */
function lc8_submit(mysqli $conn, array $a, string $note, string $field = 'files'): int
{
    if (!in_array($a['status'], ['accepted', 'revision'], true)) { throw new RuntimeException('This work cannot be submitted now.'); }
    require_once __DIR__ . '/evidence_store.php';
    $files = []; $f = $_FILES[$field] ?? null;
    if ($f && is_array($f['name'])) {
        foreach ($f['name'] as $i => $n) {
            if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { continue; }
            if (count($files) >= 5) { throw new RuntimeException('At most 5 files per submission (put more in a ZIP file).'); }
            $one = ['name' => $n, 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
            $ref = evidence_save($conn, $one, null, LC8_FILE_TYPES, 25 * 1048576); if ($ref) { $files[] = ['ref' => $ref, 'name' => mb_substr(basename((string) $n), 0, 150)]; }
        }
    }
    if (!$files && mb_strlen(trim($note)) < 10) { throw new RuntimeException('Attach the work, or describe where it is (at least a few words).'); }
    $v = 1 + (int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COALESCE(MAX(version), 0) FROM lc_assignment_versions WHERE assignment_id = ' . (int) $a['id']))[0];
    $now = lc8_now(); $js = json_encode($files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $aid = (int) $a['id'];
    $s = mysqli_prepare($conn, 'INSERT INTO lc_assignment_versions (assignment_id, version, note, files, submitted_at) VALUES (?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'iisss', $aid, $v, $note, $js, $now); mysqli_stmt_execute($s);
    lc8_move($conn, $a, 'submitted', 'contributor', null, 'submitted', 'Version ' . $v . ($files ? ' · ' . count($files) . ' file(s)' : ''), ['academic_by' => null, 'academic_at' => null]);
    lc8_notify_staff($conn, 'Learning work submitted: ' . $a['ref'], $a['title'] . ' — version ' . $v . ' is waiting for academic review.');
    return $v;
}

/** Approval: the amount earned is calculated here and only here. */
function lc8_approve(mysqli $conn, array $a, int $uid, int $units, string $comment): float
{
    if ($a['status'] !== 'quality') { throw new RuntimeException('Approve after the academic review.'); }
    if ($a['pay_model'] === 'unit') { if ($units < 0 || $units > (int) $a['units']) { throw new RuntimeException('Approved units must be between 0 and ' . (int) $a['units'] . ' (the agreed number).'); } $earned = round($units * (float) $a['rate'], 2); }
    else { $units = null; $earned = lc8_agreed($a); }
    lc8_move($conn, $a, 'approved', 'staff', $uid, 'approved', ($comment !== '' ? $comment . ' · ' : '') . 'earned ' . lc8_money($earned), ['approved_units' => $units, 'earned' => $earned, 'approved_by' => $uid, 'approved_at' => lc8_now()]);
    if ($a['course_id'] && in_array($a['kind'], ['course', 'lesson', 'activity', 'exam'], true) && ($c = lc8_contributor($conn, (int) $a['party_id']))) {
        lc8_add_credit($conn, (int) $a['course_id'], $a['kind'] === 'course' ? 'developer' : 'expert', (int) $a['party_id'], null, $c['display']);
        if ($a['academic_by']) { $un = mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . (int) $a['academic_by'])); if ($un) { lc8_add_credit($conn, (int) $a['course_id'], 'reviewer', null, (int) $a['academic_by'], (string) $un[0], 'RISE MOTIVE'); } }
    }
    lc8_notify_party($conn, (int) $a['party_id'], $a['ref'], 'Your work "' . $a['title'] . '" was approved. Amount earned: ' . lc8_money($earned) . '.');
    try { lc_audit($conn, 'lc_work_approved', 'lc_assignment', (int) $a['id'], ['earned' => $earned, 'units' => $units]); } catch (Throwable $e) { }
    return $earned;
}

/* ------------------------------------------------------------------ tutoring */
function lc8_request(mysqli $conn, int $id): ?array
{
    lc8_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT r.*, c.name cname, c.phone cphone, l.first_name child FROM lc_tutor_requests r JOIN customers c ON c.id = r.customer_id LEFT JOIN lc_learners l ON l.id = r.learner_id AND r.learner_id > 0 WHERE r.id = $id"));
    if (!$r) { return null; } $r['ref'] = lc8_tref((int) $r['id']); return $r;
}
function lc8_tlog(mysqli $conn, int $rid, string $actor, ?int $uid, string $action, ?string $note = null): void
{
    $now = lc8_now(); $s = mysqli_prepare($conn, 'INSERT INTO lc_tutor_log (request_id, actor, user_id, action, note, at) VALUES (?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'isisss', $rid, $actor, $uid, $action, $note, $now); mysqli_stmt_execute($s);
}
function lc8_tset(mysqli $conn, array $r, string $to, array $set = []): void
{
    $now = lc8_now(); $sql = "status = '" . mysqli_real_escape_string($conn, $to) . "', updated_at = '$now'";
    foreach ($set as $k => $v) { $sql .= ', ' . $k . ' = ' . ($v === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, (string) $v) . "'"); }
    mysqli_query($conn, "UPDATE lc_tutor_requests SET $sql WHERE id = " . (int) $r['id'] . " AND status = '" . mysqli_real_escape_string($conn, $r['status']) . "'");
    if (mysqli_affected_rows($conn) < 1) { throw new RuntimeException('This request was changed in the meantime: open it again.'); }
}
function lc8_commission(mysqli $conn, ?array $tutor): float
{
    if ($tutor && $tutor['commission_pct'] !== null) { return (float) $tutor['commission_pct']; }
    $v = lc_setting($conn, 'tutor_commission_pct'); return $v === '' ? 20.0 : max(0, min(100, (float) $v));
}
/** Suggested price: the tutor's session rate, otherwise hourly rate × hours (× learners for a group). */
function lc8_price(array $tutor, int $minutes, int $group): float
{
    $base = $tutor['rate_session'] !== null && (float) $tutor['rate_session'] > 0 ? (float) $tutor['rate_session'] : (float) $tutor['rate_hour'] * $minutes / 60;
    return round($base * max(1, $group), 0);
}
/** RM invoice (credit sale) for a tutoring session; the request waits for its full payment. */
function lc8_invoice(mysqli $conn, array $r): int
{
    require_once __DIR__ . '/sales_helpers.php';
    $uid = lc3_online_user($conn); if (!$uid) { throw new RuntimeException('Online orders are not set up (Prices & access → online orders account).'); }
    $total = round((float) $r['price'], 2); $zero = 0.0; $today = date('Y-m-d'); $method = 'Credit'; $status = 'Credit'; $nca = 0; $null = null; $cid = (int) $r['customer_id'];
    mysqli_begin_transaction($conn);
    try {
        $s = mysqli_prepare($conn, 'INSERT INTO sales (customer_id, sale_date, subtotal, discount_amount, total_amount, amount_paid, payment_method, status, discount_requested_by, discount_approved_by, discount_approved_at, recorded_by, needs_credit_approval) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'isddddssiisii', $cid, $today, $total, $zero, $total, $zero, $method, $status, $null, $null, $null, $uid, $nca); mysqli_stmt_execute($s);
        $saleId = (int) mysqli_insert_id($conn);
        require_once __DIR__ . '/branch_helpers.php'; br_stamp($conn, 'sales', $saleId, (int) lc_setting($conn, 'online_sales_branch') ?: null);
        $pid = lc3_offering($conn); $it = 'Service'; $qty = 1; $unit = null; $pl = 'Piece'; $ps = 1;
        $line = mb_substr('Tutoring ' . $r['ref'] . ': ' . $r['subject'] . ' (' . (int) $r['minutes'] . ' min' . ((int) $r['group_size'] > 1 ? ', group of ' . (int) $r['group_size'] : '') . ')' . ((int) $r['learner_id'] ? ' — for ' . lc3_learner_name($conn, $cid, (int) $r['learner_id']) : ''), 0, 150);
        $i = mysqli_prepare($conn, 'INSERT INTO sale_items (sale_id, item_type, product_id, service_name, quantity, unit, unit_price, line_total, pack_label, pack_size) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($i, 'isisisddsi', $saleId, $it, $pid, $line, $qty, $unit, $total, $total, $pl, $ps); mysqli_stmt_execute($i);
        sales_finalize($conn, $saleId, $uid);
        mysqli_commit($conn);
    } catch (Throwable $e) { mysqli_rollback($conn); throw $e; }
    try { require_once __DIR__ . '/sms_messages.php'; if (function_exists('sms_notify_sale_created')) { sms_notify_sale_created($conn, $saleId, $uid); } } catch (Throwable $e) { error_log('lc8 invoice sms: ' . $e->getMessage()); }
    return $saleId;
}
/** Paid invoices open the session; cancelled invoices cancel the request. Returns the number of changes. */
function lc8_tsync(mysqli $conn, ?int $customerId = null): int
{
    lc8_ensure($conn); $n = 0;
    $w = $customerId ? ' AND r.customer_id = ' . (int) $customerId : '';
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, s.status s_status, s.total_amount s_total, s.amount_paid s_paid FROM lc_tutor_requests r LEFT JOIN sales s ON s.id = r.sale_id WHERE r.status = 'payment'$w"), MYSQLI_ASSOC) as $r) {
        $r['ref'] = lc8_tref((int) $r['id']);
        if ($r['s_status'] === null || in_array($r['s_status'], ['Cancelled', 'Refunded', 'Reversed'], true)) { lc8_tset($conn, $r, 'cancelled', ['cancelled_at' => lc8_now(), 'cancelled_by' => 'system', 'cancel_reason' => 'Invoice ' . ($r['s_status'] ?: 'deleted')]); lc8_tlog($conn, (int) $r['id'], 'system', null, 'cancelled', 'Invoice ' . ($r['s_status'] ?: 'deleted')); $n++; continue; }
        if ((float) $r['s_paid'] + 0.01 >= (float) $r['s_total']) {
            lc8_tset($conn, $r, 'scheduled'); lc8_tlog($conn, (int) $r['id'], 'system', null, 'paid', 'Invoice RM' . str_pad((string) $r['sale_id'], 6, '0', STR_PAD_LEFT) . ' paid');
            lc3_notify($conn, (int) $r['customer_id'], 'Tutoring session confirmed', $r['ref'] . ': ' . $r['subject'] . ' on ' . date('d M Y H:i', strtotime($r['scheduled_at'])) . '.', 'learn_tutor.php?id=' . (int) $r['id']);
            lc8_notify_party($conn, (int) $r['party_id'], $r['ref'], 'Tutoring session ' . $r['ref'] . ' is paid and confirmed for ' . date('d M Y H:i', strtotime($r['scheduled_at'])) . '.', 'tasker_learning.php?tab=tutoring');
            $n++;
        }
    }
    return $n;
}
/** After the tutor accepts: invoice (or straight to scheduled when the session is free). */
function lc8_confirm_booking(mysqli $conn, array $r): void
{
    if ((float) $r['price'] > 0) {
        $sale = lc8_invoice($conn, $r); lc8_tset($conn, $r, 'payment', ['sale_id' => $sale]);
        lc3_notify($conn, (int) $r['customer_id'], 'Tutoring: please pay to confirm', $r['ref'] . ' · ' . lc8_money($r['price']) . ': invoice RM' . str_pad((string) $sale, 6, '0', STR_PAD_LEFT) . '. The session is confirmed once it is paid.', 'invoice.php?id=' . $sale);
        lc8_tlog($conn, (int) $r['id'], 'system', null, 'invoiced', 'Invoice RM' . str_pad((string) $sale, 6, '0', STR_PAD_LEFT) . ' · ' . lc8_money($r['price']));
    } else {
        lc8_tset($conn, $r, 'scheduled');
        lc3_notify($conn, (int) $r['customer_id'], 'Tutoring session confirmed', $r['ref'] . ': ' . $r['subject'] . ' on ' . date('d M Y H:i', strtotime($r['scheduled_at'])) . '.', 'learn_tutor.php?id=' . (int) $r['id']);
    }
}
/** Hours before the session within which a learner's cancellation is "late" (RISE MOTIVE decides any refund). */
function lc8_late_hours(mysqli $conn): int { $v = lc_setting($conn, 'tutor_cancel_hours'); return $v === '' ? 24 : max(0, (int) $v); }

/* ------------------------------------------------------------------ money */
/** Everything a party has earned, been paid and is owed (approved work + completed sessions). */
function lc8_money_of(mysqli $conn, int $pid): array
{
    lc8_ensure($conn);
    $items = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, title, earned, approved_at FROM lc_assignments WHERE party_id = $pid AND status = 'approved' AND earned > 0 ORDER BY approved_at DESC"), MYSQLI_ASSOC) as $a) {
        $items['a' . $a['id']] = ['type' => 'assignment', 'id' => (int) $a['id'], 'ref' => lc8_ref((int) $a['id']), 'what' => $a['title'], 'earned' => (float) $a['earned'], 'at' => $a['approved_at'], 'paid' => 0.0];
    }
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, subject, tutor_amount, completed_at FROM lc_tutor_requests WHERE party_id = $pid AND status = 'completed' AND tutor_amount > 0 ORDER BY completed_at DESC"), MYSQLI_ASSOC) as $r) {
        $items['r' . $r['id']] = ['type' => 'session', 'id' => (int) $r['id'], 'ref' => lc8_tref((int) $r['id']), 'what' => 'Tutoring: ' . $r['subject'], 'earned' => (float) $r['tutor_amount'], 'at' => $r['completed_at'], 'paid' => 0.0];
    }
    $pays = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_work_payments WHERE party_id = $pid AND status = 'recorded' ORDER BY paid_on DESC, id DESC"), MYSQLI_ASSOC);
    foreach ($pays as $p) { $k = $p['assignment_id'] ? 'a' . $p['assignment_id'] : 'r' . $p['request_id']; if (isset($items[$k])) { $items[$k]['paid'] += (float) $p['amount']; } }
    $e = array_sum(array_column($items, 'earned')); $pd = array_sum(array_map(function ($p) { return (float) $p['amount']; }, $pays));
    return ['items' => array_values($items), 'payments' => $pays, 'earned' => $e, 'paid' => $pd, 'outstanding' => max(0, round($e - $pd, 2))];
}
/** Records a payment and posts it once as an expense. Returns the payment id. */
function lc8_pay(mysqli $conn, int $pid, string $type, int $itemId, float $amount, string $date, string $method, string $ref, int $fundId, int $uid): int
{
    $m = lc8_money_of($conn, $pid); $item = null;
    foreach ($m['items'] as $it) { if ($it['type'] === $type && $it['id'] === $itemId) { $item = $it; } }
    if (!$item) { throw new RuntimeException('Only approved work and completed sessions can be paid.'); }
    $left = round($item['earned'] - $item['paid'], 2);
    if ($amount <= 0 || $amount > $left + 0.001) { throw new RuntimeException('The amount must be more than 0 and at most what is still owed (' . lc8_money($left) . ').'); }
    if (!in_array($method, LC8_PAY_METHODS, true)) { throw new RuntimeException('Choose how it was paid.'); }
    $ref = mb_substr(trim($ref), 0, 80); if (mb_strlen($ref) < 3) { throw new RuntimeException('Give the payment reference (transaction ID, cheque number …).'); }
    $e = mysqli_real_escape_string($conn, $ref);
    if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_work_payments WHERE reference = '$e' AND status = 'recorded'"))) { throw new RuntimeException('This reference was already used for another payment.'); }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d')) { throw new RuntimeException('The payment date cannot be in the future.'); }
    require_once __DIR__ . '/fund_helpers.php';
    $fund = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, code FROM funds WHERE id = ' . $fundId)); if (!$fund) { throw new RuntimeException('Choose the fund the payment comes from.'); }
    $who = mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(NULLIF(business_name, ''), name) FROM business_parties WHERE id = $pid"))[0] ?? '';
    $now = lc8_now(); $aId = $type === 'assignment' ? $itemId : null; $rId = $type === 'session' ? $itemId : null;
    mysqli_begin_transaction($conn);
    try {
        $s = mysqli_prepare($conn, 'INSERT INTO lc_work_payments (party_id, assignment_id, request_id, amount, paid_on, method, reference, fund_id, recorded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'iiidsssiis', $pid, $aId, $rId, $amount, $date, $method, $ref, $fundId, $uid, $now); mysqli_stmt_execute($s); $payId = (int) mysqli_insert_id($conn);
        $desc = mb_substr(($type === 'assignment' ? 'RM Learning contributor payment ' : 'RM Tutor payment ') . $ref . ' · ' . $item['ref'] . ' · ' . $who . ' · ' . $item['what'], 0, 255);
        $tx = fund_post_automatic_expense($conn, $fund['code'], 'Service', $amount, $date, $desc, $uid, $type === 'assignment' ? 'RM Learning contributor payments' : 'RM Tutor payments', 'LC_WORK_PAY', $payId);
        try { $s = mysqli_prepare($conn, 'UPDATE transactions SET reference = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $ref, $tx); mysqli_stmt_execute($s); } catch (Throwable $e) { }
        mysqli_query($conn, "UPDATE lc_work_payments SET transaction_id = $tx WHERE id = $payId");
        mysqli_commit($conn);
    } catch (Throwable $e) { mysqli_rollback($conn); throw $e instanceof RuntimeException ? $e : new RuntimeException('The payment could not be posted: ' . $e->getMessage()); }
    try { if (is_file(__DIR__ . '/fin_accounts.php')) { require_once __DIR__ . '/fin_accounts.php'; if (function_exists('fa_sync')) { fa_sync($conn); } } } catch (Throwable $e) { }
    lc8_notify_party($conn, $pid, $item['ref'], 'RISE MOTIVE paid you ' . lc8_money($amount) . ' (' . $method . ', reference ' . $ref . ') for ' . $item['what'] . '.', 'tasker_learning.php?tab=money');
    try { lc_audit($conn, 'lc_work_paid', 'lc_work_payment', $payId, ['party' => $pid, 'item' => $item['ref'], 'amount' => $amount, 'reference' => $ref]); } catch (Throwable $e) { }
    return $payId;
}