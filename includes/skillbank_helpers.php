<?php
/**
 * NEW FILE: includes/skillbank_helpers.php — RM SKILLBANK (workforce competency & performance intelligence), phase 1.
 *
 * Skills taxonomy (categories with sub-categories, skills with required level, assessment method, verification rule,
 * reassessment / expiry periods, linked services, Learning Centre courses and Digital Library SOPs), employee skills
 * profiles linked to the EXISTING user record (no second employee identity), the initial skills audit, and the
 * Assessment & Verification Centre.
 *
 * Three different things are never mixed:
 *   Declared          — claimed by the employee / candidate (or recorded for them during the skills audit)
 *   Verified          — assessed AND approved by an authorised verifier (never by the person themselves)
 *   Workplace Proven  — a verified skill demonstrated successfully through actual work
 * Training completion is recorded but never verifies a skill by itself. Every change is written to sb_log.
 */
require_once __DIR__ . '/access_control.php';

const SB_SCHEMA = '1';
const SB_LEVELS = [1 => 'Basic', 2 => 'Intermediate', 3 => 'Advanced', 4 => 'Expert'];
const SB_STATUSES = [
    'Declared' => '#F1F2F6;color:#5B6275', 'Under Assessment' => '#FFF4D6;color:#6B4E00', 'Verified' => '#E7F7EF;color:#0A6B43',
    'Partially Verified' => '#E6F0FF;color:#1E2FE0', 'Workplace Proven' => '#0A6B43;color:#fff', 'Needs Reassessment' => '#FFE8CC;color:#8A4B00',
    'Expired' => '#FDECEC;color:#9B1C1C', 'Not Verified' => '#FDECEC;color:#9B1C1C',
];
const SB_CONFIRMED = ['Verified', 'Partially Verified', 'Workplace Proven'];   // the only statuses that count as "the company knows they can"
const SB_METHODS = ['practical' => 'Practical assessment', 'written' => 'Written assessment', 'oral' => 'Oral assessment', 'certificate' => 'Certificate verification',
                    'portfolio' => 'Portfolio review', 'work' => 'Demonstration of completed work', 'reference' => 'Reference verification'];
const SB_RESULTS = ['Passed', 'Partially passed', 'Not passed'];
const SB_VERIFY_BY = ['any' => 'Any authorised verifier', 'supervisor' => 'The employee\'s supervisor (Manager of their department) or an Admin', 'listed' => 'Only the verifiers listed for this category'];
const SB_DEFAULT_CATEGORIES = ['Digital Services', 'Customer Service', 'Sales and Marketing', 'Administration', 'Finance and Accounting', 'Software and Programming',
                               'Business Development', 'Data Management', 'Technical Support', 'Project Management', 'Communication and Languages'];

function sb_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function sb_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('sb_ensure: ' . $e->getMessage()); } };
    $q('CREATE TABLE IF NOT EXISTS sb_settings (k VARCHAR(40) NOT NULL, v TEXT NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    if (sb_setting($conn, 'schema') === SB_SCHEMA) { return; }
    $q('CREATE TABLE IF NOT EXISTS sb_categories (id INT(11) NOT NULL AUTO_INCREMENT, name VARCHAR(100) NOT NULL, parent_id INT(11) NULL, description VARCHAR(300) NULL,
        verify_by VARCHAR(12) NOT NULL DEFAULT \'any\', verifier_ids VARCHAR(300) NULL, sort_order INT(11) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY parent (parent_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_skills (id INT(11) NOT NULL AUTO_INCREMENT, category_id INT(11) NOT NULL, name VARCHAR(120) NOT NULL, description TEXT NULL,
        required_level TINYINT(1) NOT NULL DEFAULT 2, methods VARCHAR(120) NULL, verification_req TEXT NULL, product_ids VARCHAR(500) NULL, applicable_tasks VARCHAR(300) NULL,
        cert_required TINYINT(1) NOT NULL DEFAULT 0, reassess_months INT(11) NOT NULL DEFAULT 0, expiry_months INT(11) NOT NULL DEFAULT 0,
        course_ids VARCHAR(300) NULL, library_ids VARCHAR(300) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_by INT(11) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL, PRIMARY KEY (id), KEY cat (category_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // One row per person and skill. person_type 'employee' = users.id; 'candidate' = a recruitment application (batch 2).
    $q('CREATE TABLE IF NOT EXISTS sb_person_skills (id INT(11) NOT NULL AUTO_INCREMENT, person_type VARCHAR(10) NOT NULL DEFAULT \'employee\', person_id INT(11) NOT NULL,
        skill_id INT(11) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT \'Declared\', declared_level TINYINT(1) NULL, verified_level TINYINT(1) NULL, source VARCHAR(12) NOT NULL DEFAULT \'self\',
        declared_note TEXT NULL, declared_by INT(11) NULL, declared_at DATETIME NULL, assessor_id INT(11) NULL, verified_by INT(11) NULL, verified_at DATETIME NULL,
        proven_at DATETIME NULL, next_reassess DATE NULL, expires_at DATE NULL, updated_at DATETIME NULL,
        PRIMARY KEY (id), UNIQUE KEY person_skill (person_type, person_id, skill_id), KEY skill (skill_id), KEY st (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // Assessment & verification records. A record is never edited after the verification decision (history is kept).
    $q('CREATE TABLE IF NOT EXISTS sb_assessments (id INT(11) NOT NULL AUTO_INCREMENT, person_skill_id INT(11) NOT NULL, method VARCHAR(12) NOT NULL, result VARCHAR(20) NOT NULL,
        level_awarded TINYINT(1) NULL, evidence_ref VARCHAR(40) NULL, assessed_by INT(11) NULL, assessed_on DATE NOT NULL, notes TEXT NULL, next_reassess DATE NULL,
        verification VARCHAR(10) NOT NULL DEFAULT \'Pending\', verified_by INT(11) NULL, verified_at DATETIME NULL, verify_note TEXT NULL, status_after VARCHAR(20) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY ps (person_skill_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_evidence (id INT(11) NOT NULL AUTO_INCREMENT, person_skill_id INT(11) NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT \'document\', ref VARCHAR(40) NULL,
        link VARCHAR(300) NULL, note VARCHAR(500) NULL, uploaded_by INT(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY ps (person_skill_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // Requests from the employee: correction of their profile, or "please assess me".
    $q('CREATE TABLE IF NOT EXISTS sb_requests (id INT(11) NOT NULL AUTO_INCREMENT, user_id INT(11) NOT NULL, person_skill_id INT(11) NULL, kind VARCHAR(12) NOT NULL, body TEXT NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT \'Open\', response TEXT NULL, decided_by INT(11) NULL, decided_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY u (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_training (id INT(11) NOT NULL AUTO_INCREMENT, user_id INT(11) NOT NULL, skill_id INT(11) NULL, title VARCHAR(200) NOT NULL, provider VARCHAR(150) NULL,
        lc_course_id INT(11) NULL, completed_on DATE NULL, evidence_ref VARCHAR(40) NULL, recorded_by INT(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY u (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_audits (user_id INT(11) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT \'In progress\', started_by INT(11) NULL, started_at DATETIME NULL,
        completed_by INT(11) NULL, completed_at DATETIME NULL, notes TEXT NULL, PRIMARY KEY (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_log (id INT(11) NOT NULL AUTO_INCREMENT, user_id INT(11) NULL, person_type VARCHAR(10) NULL, person_id INT(11) NULL, skill_id INT(11) NULL,
        action VARCHAR(40) NOT NULL, details TEXT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY person (person_type, person_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $n = (int) (mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM sb_categories'))[0] ?? 0);
    if ($n === 0) {
        $s = mysqli_prepare($conn, 'INSERT INTO sb_categories (name, sort_order, verify_by) VALUES (?, ?, \'supervisor\')');
        foreach (SB_DEFAULT_CATEGORIES as $i => $name) { $o = ($i + 1) * 10; mysqli_stmt_bind_param($s, 'si', $name, $o); mysqli_stmt_execute($s); }
    }
    sb_setting_set($conn, 'schema', SB_SCHEMA);
}

function sb_setting(mysqli $conn, string $k): ?string
{
    try { $s = mysqli_prepare($conn, 'SELECT v FROM sb_settings WHERE k = ?'); mysqli_stmt_bind_param($s, 's', $k); mysqli_stmt_execute($s);
          $r = mysqli_fetch_row(mysqli_stmt_get_result($s)); return $r ? (string) $r[0] : null; } catch (Throwable $e) { return null; }
}
function sb_setting_set(mysqli $conn, string $k, string $v): void
{
    $s = mysqli_prepare($conn, 'INSERT INTO sb_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    mysqli_stmt_bind_param($s, 'ss', $k, $v); mysqli_stmt_execute($s);
}

function sb_log(mysqli $conn, ?int $actor, ?string $ptype, ?int $pid, ?int $skillId, string $action, string $details = ''): void
{
    try {
        $s = mysqli_prepare($conn, 'INSERT INTO sb_log (user_id, person_type, person_id, skill_id, action, details) VALUES (?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'isiiss', $actor, $ptype, $pid, $skillId, $action, $details); mysqli_stmt_execute($s);
    } catch (Throwable $e) { error_log('sb_log: ' . $e->getMessage()); }
}

function sb_pill(string $status): string
{
    return '<span class="sb-pill" style="background:' . (SB_STATUSES[$status] ?? '#F1F2F6;color:#5B6275') . '">' . sb_e($status) . '</span>';
}
function sb_level(?int $l): string { return $l ? sb_e(SB_LEVELS[$l] ?? (string) $l) : '—'; }
function sb_ids(?string $csv): array { return array_values(array_filter(array_map('intval', explode(',', (string) $csv)))); }
function sb_users(mysqli $conn, bool $activeOnly = false): array
{
    return array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names FROM users' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY names'), MYSQLI_ASSOC), 'names', 'id');
}

/** Categories as id => row, with 'path' ("Parent › Child"). */
function sb_categories(mysqli $conn, bool $activeOnly = false): array
{
    $rows = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sb_categories ORDER BY sort_order, name'), MYSQLI_ASSOC) as $r) { $rows[(int) $r['id']] = $r; }
    foreach ($rows as $id => $r) {
        $p = (int) $r['parent_id'];
        $rows[$id]['path'] = ($p && isset($rows[$p]) ? $rows[$p]['name'] . ' › ' : '') . $r['name'];
        $rows[$id]['effective_active'] = (int) $r['is_active'] === 1 && (!$p || !isset($rows[$p]) || (int) $rows[$p]['is_active'] === 1);
    }
    if ($activeOnly) { $rows = array_filter($rows, function ($r) { return $r['effective_active']; }); }
    // Order: each top-level category followed by its sub-categories.
    $out = [];
    foreach ($rows as $id => $r) { if (!(int) $r['parent_id'] || !isset($rows[(int) $r['parent_id']])) { $out[$id] = $r; foreach ($rows as $cid => $c) { if ((int) $c['parent_id'] === $id) { $out[$cid] = $c; } } } }
    return $out;
}

function sb_skill(mysqli $conn, int $id): ?array
{
    $s = mysqli_prepare($conn, 'SELECT s.*, c.name category, c.parent_id cat_parent, c.verify_by, c.verifier_ids FROM sb_skills s JOIN sb_categories c ON c.id = s.category_id WHERE s.id = ?');
    mysqli_stmt_bind_param($s, 'i', $id); mysqli_stmt_execute($s);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($s)) ?: null;
}

/** Active skills grouped by category path (for pickers). */
function sb_skill_options(mysqli $conn): array
{
    $cats = sb_categories($conn, true);
    $out = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sb_skills WHERE is_active = 1 ORDER BY name'), MYSQLI_ASSOC) as $s) {
        if (isset($cats[(int) $s['category_id']])) { $out[$cats[(int) $s['category_id']]['path']][] = $s; }
    }
    $order = array_flip(array_column($cats, 'path'));
    uksort($out, function ($a, $b) use ($order) { return ($order[$a] ?? 0) <=> ($order[$b] ?? 0); });
    return $out;
}

function sb_person_skill(mysqli $conn, int $id): ?array
{
    $s = mysqli_prepare($conn, 'SELECT ps.*, s.name skill, s.required_level, s.category_id, s.reassess_months, s.expiry_months, s.cert_required, s.methods,
        c.name category, c.verify_by, c.verifier_ids FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id JOIN sb_categories c ON c.id = s.category_id WHERE ps.id = ?');
    mysqli_stmt_bind_param($s, 'i', $id); mysqli_stmt_execute($s);
    return mysqli_fetch_assoc(mysqli_stmt_get_result($s)) ?: null;
}

/** The person's display name (employee = users.names). */
function sb_person_name(mysqli $conn, string $ptype, int $pid): string
{
    if ($ptype === 'employee') {
        $r = mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . $pid));
        return $r ? (string) $r[0] : 'Employee #' . $pid;
    }
    if ($ptype === 'tasker') { // NEW: RM Taskers (business_parties.id) have their skills in RM SkillBank too
        $r = mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(NULLIF(business_name, ''), name) FROM business_parties WHERE id = " . $pid));
        return $r ? (string) $r[0] . ' (RM Tasker)' : 'RM Tasker #' . $pid;
    }
    try { $r = mysqli_fetch_row(mysqli_query($conn, 'SELECT full_name FROM sb_applications WHERE id = ' . $pid)); return $r ? (string) $r[0] . ' (candidate)' : 'Candidate #' . $pid; }
    catch (Throwable $e) { return 'Candidate #' . $pid; }
}

/** NEW: is this user the business owner (Roles & Permissions → Business owner)? The owner is not bound by "nobody acts on their own record". */
function sb_is_owner(mysqli $conn, int $userId): bool
{
    static $c = [];
    if (!isset($c[$userId])) { require_once __DIR__ . '/owner_helpers.php'; try { $c[$userId] = is_owner($conn, $userId); } catch (Throwable $e) { $c[$userId] = false; } }
    return $c[$userId];
}

/**
 * May $actor approve (verify) this person-skill? Returns [bool, reason].
 * Needs skillbank.verify, never one's own skill, and the category's rule (any / supervisor / listed verifiers).
 */
function sb_can_verify(mysqli $conn, int $actor, array $ps): array
{
    if (sb_is_owner($conn, $actor)) { return [true, '']; } // NEW: the business owner (Roles & Permissions → Business owner) verifies any skill, his own included
    if ($ps['person_type'] === 'employee' && (int) $ps['person_id'] === $actor) { return [false, 'Nobody may verify their own skills.']; }
    if (!access_can('skillbank.verify', $conn)) { return [false, 'You do not have the "Verify skills" permission.']; }
    $me = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, role, department_id FROM users WHERE id = ' . $actor)) ?: [];
    $rule = (string) ($ps['verify_by'] ?? 'any');
    // A sub-category without its own list uses its parent's rule.
    $listed = sb_ids($ps['verifier_ids'] ?? '');
    if ($rule === 'listed') {
        return in_array($actor, $listed, true) ? [true, ''] : [false, 'Only the verifiers listed for the category "' . $ps['category'] . '" may verify this skill.'];
    }
    if ($rule === 'supervisor') {
        if (in_array($actor, $listed, true) || ($me['role'] ?? '') === 'Admin') { return [true, '']; }
        if ($ps['person_type'] !== 'employee') { return [true, '']; } // candidates have no department yet
        $dep = mysqli_fetch_row(mysqli_query($conn, 'SELECT department_id FROM users WHERE id = ' . (int) $ps['person_id']));
        if (($me['role'] ?? '') === 'Manager' && $dep && (int) $dep[0] === (int) ($me['department_id'] ?? -1)) { return [true, '']; }
        return [false, 'Skills in "' . $ps['category'] . '" are verified by the employee\'s supervisor (a Manager of their department), a listed verifier or an Admin.'];
    }
    return [true, ''];
}

/** May $actor record an assessment? (skillbank.assess, never for oneself) */
function sb_can_assess(mysqli $conn, int $actor, array $ps): array
{
    if (sb_is_owner($conn, $actor)) { return [true, '']; } // NEW: business owner
    if ($ps['person_type'] === 'employee' && (int) $ps['person_id'] === $actor) { return [false, 'Nobody may assess their own skills.']; }
    if (!access_can('skillbank.assess', $conn) && !access_can('skillbank.verify', $conn)) { return [false, 'You do not have the "Assess skills" permission.']; }
    return [true, ''];
}

/**
 * Declare a skill (self-declaration, skills audit or recruitment application). Never verifies anything.
 * Returns [ok, message, person_skill_id].
 */
function sb_declare(mysqli $conn, string $ptype, int $pid, int $skillId, int $level, string $note, string $source, ?int $actor): array
{
    $sk = sb_skill($conn, $skillId);
    if (!$sk || !(int) $sk['is_active']) { return [false, 'Choose an active skill.', 0]; }
    if (!isset(SB_LEVELS[$level])) { return [false, 'Choose the proficiency level.', 0]; }
    $s = mysqli_prepare($conn, 'SELECT id, status FROM sb_person_skills WHERE person_type = ? AND person_id = ? AND skill_id = ?');
    mysqli_stmt_bind_param($s, 'sii', $ptype, $pid, $skillId); mysqli_stmt_execute($s);
    $ex = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    $now = date('Y-m-d H:i:s');
    if ($ex) {
        if (!in_array($ex['status'], ['Declared', 'Not Verified'], true)) {
            return [false, '"' . $sk['name'] . '" is already on the profile (' . $ex['status'] . '). Add evidence or request a correction or reassessment instead.', (int) $ex['id']];
        }
        $u = mysqli_prepare($conn, 'UPDATE sb_person_skills SET declared_level = ?, declared_note = ?, status = \'Declared\', declared_by = ?, declared_at = ?, updated_at = ? WHERE id = ?');
        $id = (int) $ex['id'];
        mysqli_stmt_bind_param($u, 'isissi', $level, $note, $actor, $now, $now, $id); mysqli_stmt_execute($u);
        sb_log($conn, $actor, $ptype, $pid, $skillId, 'Skill declaration updated', SB_LEVELS[$level] . ($note !== '' ? ' — ' . $note : ''));
        return [true, 'Updated the declaration of "' . $sk['name'] . '".', $id];
    }
    $i = mysqli_prepare($conn, 'INSERT INTO sb_person_skills (person_type, person_id, skill_id, status, declared_level, source, declared_note, declared_by, declared_at, updated_at)
        VALUES (?, ?, ?, \'Declared\', ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($i, 'siiississ', $ptype, $pid, $skillId, $level, $source, $note, $actor, $now, $now); mysqli_stmt_execute($i);
    $id = (int) mysqli_insert_id($conn);
    sb_log($conn, $actor, $ptype, $pid, $skillId, 'Skill declared', SB_LEVELS[$level] . ' · source: ' . $source . ($note !== '' ? ' — ' . $note : ''));
    return [true, 'Declared "' . $sk['name'] . '" (' . SB_LEVELS[$level] . '). It is not verified until an authorised verifier approves an assessment.', $id];
}

function sb_set_status(mysqli $conn, array $ps, string $status, ?int $actor, string $why, array $extra = []): void
{
    $sets = ['status = ?', 'updated_at = ?']; $types = 'ss'; $vals = [$status, date('Y-m-d H:i:s')];
    foreach ($extra as $col => $v) { $sets[] = "$col = ?"; $types .= is_int($v) ? 'i' : 's'; $vals[] = $v; }
    $types .= 'i'; $vals[] = (int) $ps['id'];
    $s = mysqli_prepare($conn, 'UPDATE sb_person_skills SET ' . implode(', ', $sets) . ' WHERE id = ?');
    mysqli_stmt_bind_param($s, $types, ...$vals); mysqli_stmt_execute($s);
    sb_log($conn, $actor, $ps['person_type'], (int) $ps['person_id'], (int) $ps['skill_id'], 'Status: ' . $ps['status'] . ' → ' . $status, $why);
}

/** Open an assessment (status Under Assessment), optionally naming the assessor. */
function sb_start_assessment(mysqli $conn, array $ps, int $actor, ?int $assessor, string $note): array
{
    if (!in_array($ps['status'], ['Declared', 'Not Verified', 'Needs Reassessment', 'Expired', 'Partially Verified'], true)) {
        return [false, 'This skill is ' . $ps['status'] . '; an assessment cannot be opened now.'];
    }
    if ($assessor && $ps['person_type'] === 'employee' && $assessor === (int) $ps['person_id'] && !sb_is_owner($conn, $assessor)) { return [false, 'The employee cannot assess their own skill.']; }
    sb_set_status($conn, $ps, 'Under Assessment', $actor, 'Assessment opened' . ($assessor ? ' · assessor: ' . sb_person_name($conn, 'employee', $assessor) : '') . ($note !== '' ? ' — ' . $note : ''),
        ['assessor_id' => $assessor ?: null]);
    if ($assessor && function_exists('notifyUser')) {
        @notifyUser($conn, $assessor, 'Skill assessment to do', sb_person_name($conn, $ps['person_type'], (int) $ps['person_id']) . ' — ' . $ps['skill'] . '. Open RM SkillBank → Verification Centre.');
    }
    return [true, 'Assessment opened for "' . $ps['skill'] . '".'];
}

/** The status an approved assessment gives. */
function sb_status_from(array $ps, string $result, ?int $level): string
{
    if ($result === 'Not passed') { return 'Not Verified'; }
    if ($result === 'Partially passed' || ($level !== null && $level < (int) $ps['required_level'])) { return 'Partially Verified'; }
    return 'Verified';
}

/**
 * Record an assessment. When the actor may also verify and ticks "approve", it is decided at once;
 * otherwise it waits in the Verification Centre for an authorised verifier.
 */
function sb_record_assessment(mysqli $conn, array $ps, int $actor, array $in, ?string $evidenceRef, bool $approveNow): array
{
    [$ok, $why] = sb_can_assess($conn, $actor, $ps);
    if (!$ok) { return [false, $why]; }
    $method = (string) ($in['method'] ?? '');
    $result = (string) ($in['result'] ?? '');
    $level = (int) ($in['level'] ?? 0) ?: null;
    $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in['assessed_on'] ?? '')) ? $in['assessed_on'] : date('Y-m-d');
    $notes = trim((string) ($in['notes'] ?? ''));
    if (!isset(SB_METHODS[$method])) { return [false, 'Choose the assessment method.']; }
    if (!in_array($result, SB_RESULTS, true)) { return [false, 'Choose the result.']; }
    if ($result !== 'Not passed' && !$level) { return [false, 'Choose the proficiency level demonstrated.']; }
    if ($notes === '') { return [false, 'Write the assessment notes (what was assessed and how).']; }
    if ($on > date('Y-m-d')) { return [false, 'The assessment date cannot be in the future.']; }
    if ($method === 'certificate' && !$evidenceRef && (int) $ps['cert_required']) { return [false, 'This skill requires a certificate: attach it.']; }
    if ($ps['status'] === 'Workplace Proven' || $ps['status'] === 'Verified') { return [false, 'This skill is already ' . $ps['status'] . '. Open a reassessment first if needed.']; }
    $pend = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_assessments WHERE person_skill_id = " . (int) $ps['id'] . " AND verification = 'Pending'"));
    if ((int) ($pend[0] ?? 0) > 0) { return [false, 'An assessment of this skill is already waiting for verification. Decide that one first.']; }
    $next = (int) $ps['reassess_months'] > 0 ? date('Y-m-d', strtotime($on . ' +' . (int) $ps['reassess_months'] . ' months')) : null;
    $i = mysqli_prepare($conn, 'INSERT INTO sb_assessments (person_skill_id, method, result, level_awarded, evidence_ref, assessed_by, assessed_on, notes, next_reassess) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $psid = (int) $ps['id'];
    mysqli_stmt_bind_param($i, 'issisisss', $psid, $method, $result, $level, $evidenceRef, $actor, $on, $notes, $next); mysqli_stmt_execute($i);
    $aid = (int) mysqli_insert_id($conn);
    sb_log($conn, $actor, $ps['person_type'], (int) $ps['person_id'], (int) $ps['skill_id'], 'Skill assessed', SB_METHODS[$method] . ' · ' . $result . ($level ? ' · ' . SB_LEVELS[$level] : '') . ' — ' . $notes);
    if ($ps['status'] !== 'Under Assessment') { sb_set_status($conn, $ps, 'Under Assessment', $actor, 'Assessment recorded', ['assessor_id' => $actor]); $ps['status'] = 'Under Assessment'; }
    if ($approveNow) {
        [$can, $why] = sb_can_verify($conn, $actor, $ps);
        if ($can) { return sb_decide($conn, $aid, $actor, true, 'Approved by the assessor (authorised verifier).'); }
        return [true, 'Assessment recorded. ' . $why . ' It now waits in the Verification Centre for an authorised verifier.'];
    }
    return [true, 'Assessment recorded. It now waits for an authorised verifier to approve it.'];
}

/** The verifier's decision on a pending assessment. Approve = status from the result; Reject = back to Declared. */
function sb_decide(mysqli $conn, int $assessmentId, int $actor, bool $approve, string $note): array
{
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM sb_assessments WHERE id = ' . $assessmentId));
    if (!$a || $a['verification'] !== 'Pending') { return [false, 'This assessment was already decided.']; }
    $ps = sb_person_skill($conn, (int) $a['person_skill_id']);
    if (!$ps) { return [false, 'Skill record not found.']; }
    [$can, $why] = sb_can_verify($conn, $actor, $ps);
    if (!$can) { return [false, $why]; }
    if (!$approve && trim($note) === '') { return [false, 'Write why the assessment is not approved.']; }
    $now = date('Y-m-d H:i:s');
    $status = $approve ? sb_status_from($ps, (string) $a['result'], $a['level_awarded'] !== null ? (int) $a['level_awarded'] : null) : $ps['status'];
    $verif = $approve ? 'Approved' : 'Rejected';
    $u = mysqli_prepare($conn, "UPDATE sb_assessments SET verification = ?, verified_by = ?, verified_at = ?, verify_note = ?, status_after = ? WHERE id = ? AND verification = 'Pending'");
    mysqli_stmt_bind_param($u, 'sisssi', $verif, $actor, $now, $note, $status, $assessmentId); mysqli_stmt_execute($u);
    if (mysqli_affected_rows($conn) !== 1) { return [false, 'This assessment was already decided.']; }
    if (!$approve) {
        sb_log($conn, $actor, $ps['person_type'], (int) $ps['person_id'], (int) $ps['skill_id'], 'Assessment not approved', $note);
        sb_set_status($conn, $ps, 'Declared', $actor, 'Assessment #' . $assessmentId . ' not approved — ' . $note);
        return [true, 'The assessment was not approved; the skill is back to Declared.'];
    }
    $extra = ['verified_by' => $actor, 'verified_at' => $now];
    if ($status !== 'Not Verified') {
        $extra['verified_level'] = (int) $a['level_awarded'];
        $extra['next_reassess'] = $a['next_reassess'];
        $extra['expires_at'] = (int) $ps['expiry_months'] > 0 ? date('Y-m-d', strtotime($a['assessed_on'] . ' +' . (int) $ps['expiry_months'] . ' months')) : null;
    }
    sb_set_status($conn, $ps, $status, $actor, 'Assessment #' . $assessmentId . ' approved (' . $a['result'] . ')' . ($note !== '' ? ' — ' . $note : ''), $extra);
    if ($ps['person_type'] === 'employee' && function_exists('notifyUser')) {
        @notifyUser($conn, (int) $ps['person_id'], 'Skill ' . strtolower($status), $ps['skill'] . ': ' . $status . ($status !== 'Not Verified' ? ' (' . SB_LEVELS[(int) $a['level_awarded']] . ')' : '') . '. See My Skills Profile.');
    }
    return [true, '"' . $ps['skill'] . '" is now ' . $status . '.'];
}

/** Mark a verified skill Workplace Proven (demonstrated successfully through actual work). Never from Declared. */
function sb_mark_proven(mysqli $conn, array $ps, int $actor, string $note, ?string $evidenceRef): array
{
    [$can, $why] = sb_can_verify($conn, $actor, $ps);
    if (!$can) { return [false, $why]; }
    if (!in_array($ps['status'], ['Verified', 'Partially Verified'], true)) { return [false, 'Only a verified skill can become Workplace Proven (the skill is ' . $ps['status'] . ').']; }
    if (trim($note) === '') { return [false, 'Describe the work that demonstrated the skill (task, sale or project).']; }
    $now = date('Y-m-d H:i:s');
    sb_add_evidence($conn, $ps, $actor, 'work', $evidenceRef, null, $note);
    sb_set_status($conn, $ps, 'Workplace Proven', $actor, $note, ['proven_at' => $now]);
    return [true, '"' . $ps['skill'] . '" is now Workplace Proven.'];
}

function sb_add_evidence(mysqli $conn, array $ps, ?int $actor, string $kind, ?string $ref, ?string $link, string $note): void
{
    $s = mysqli_prepare($conn, 'INSERT INTO sb_evidence (person_skill_id, kind, ref, link, note, uploaded_by) VALUES (?, ?, ?, ?, ?, ?)');
    $id = (int) $ps['id'];
    mysqli_stmt_bind_param($s, 'issssi', $id, $kind, $ref, $link, $note, $actor); mysqli_stmt_execute($s);
    sb_log($conn, $actor, $ps['person_type'], (int) $ps['person_id'], (int) $ps['skill_id'], 'Evidence added', $kind . ($note !== '' ? ' — ' . $note : ''));
}

/** Reassessment and expiry dates (run at most every hour). */
function sb_sweep(mysqli $conn): void
{
    $last = (int) sb_setting($conn, 'sweep_at');
    if ($last > time() - 3600) { return; }
    sb_setting_set($conn, 'sweep_at', (string) time());
    $today = date('Y-m-d');
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT ps.*, s.name skill FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id
        WHERE ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven', 'Needs Reassessment') AND ((ps.expires_at IS NOT NULL AND ps.expires_at < '$today')
        OR (ps.next_reassess IS NOT NULL AND ps.next_reassess < '$today' AND ps.status <> 'Needs Reassessment'))"), MYSQLI_ASSOC);
    foreach ($rows as $ps) {
        $expired = $ps['expires_at'] !== null && $ps['expires_at'] < $today;
        sb_set_status($conn, $ps, $expired ? 'Expired' : 'Needs Reassessment', null, $expired ? 'Expiry date ' . $ps['expires_at'] . ' passed' : 'Reassessment date ' . $ps['next_reassess'] . ' passed');
        if ($ps['person_type'] === 'employee' && function_exists('notifyUser')) {
            @notifyUser($conn, (int) $ps['person_id'], 'Skill ' . ($expired ? 'expired' : 'needs reassessment'), $ps['skill'] . ' — see My Skills Profile.');
        }
    }
}

/** Counts for one person: declared / confirmed / proven / pending / attention. */
function sb_person_counts(mysqli $conn, string $ptype, int $pid): array
{
    $c = ['total' => 0, 'declared' => 0, 'confirmed' => 0, 'proven' => 0, 'pending' => 0, 'attention' => 0];
    $s = mysqli_prepare($conn, 'SELECT status, COUNT(*) n FROM sb_person_skills WHERE person_type = ? AND person_id = ? GROUP BY status');
    mysqli_stmt_bind_param($s, 'si', $ptype, $pid); mysqli_stmt_execute($s);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($s), MYSQLI_ASSOC) as $r) {
        $n = (int) $r['n']; $c['total'] += $n;
        if (in_array($r['status'], SB_CONFIRMED, true)) { $c['confirmed'] += $n; }
        if ($r['status'] === 'Workplace Proven') { $c['proven'] += $n; }
        if (in_array($r['status'], ['Declared', 'Not Verified'], true)) { $c['declared'] += $n; }
        if ($r['status'] === 'Under Assessment') { $c['pending'] += $n; }
        if (in_array($r['status'], ['Needs Reassessment', 'Expired'], true)) { $c['attention'] += $n; }
    }
    return $c;
}

/**
 * Training recommendations for an employee: skills below the required level, not yet verified, needing reassessment
 * or expired, with the Learning Centre courses and Digital Library SOPs linked to each skill.
 */
function sb_training_recommendations(mysqli $conn, int $userId): array
{
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT ps.*, s.name skill, s.required_level, s.course_ids, s.library_ids FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id
        WHERE ps.person_type = 'employee' AND ps.person_id = $userId AND s.is_active = 1"), MYSQLI_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $lvl = (int) ($r['verified_level'] ?: 0);
        $why = '';
        if (in_array($r['status'], ['Needs Reassessment', 'Expired'], true)) { $why = $r['status']; }
        elseif (in_array($r['status'], ['Declared', 'Not Verified'], true)) { $why = 'Not verified yet'; }
        elseif ($lvl && $lvl < (int) $r['required_level']) { $why = 'Below the required level (' . SB_LEVELS[(int) $r['required_level']] . ')'; }
        if ($why === '') { continue; }
        $out[] = ['ps' => $r, 'why' => $why, 'courses' => sb_courses($conn, sb_ids($r['course_ids'])), 'docs' => sb_library_docs($conn, sb_ids($r['library_ids']))];
    }
    return $out;
}

function sb_courses(mysqli $conn, array $ids): array
{
    if (!$ids) { return []; }
    try { return mysqli_fetch_all(mysqli_query($conn, 'SELECT id, code, title, status FROM lc_courses WHERE id IN (' . implode(',', $ids) . ') ORDER BY title'), MYSQLI_ASSOC); }
    catch (Throwable $e) { return []; }
}
function sb_library_docs(mysqli $conn, array $ids): array
{
    if (!$ids) { return []; }
    try { return mysqli_fetch_all(mysqli_query($conn, 'SELECT id, title FROM lib_documents WHERE id IN (' . implode(',', $ids) . ') ORDER BY title'), MYSQLI_ASSOC); }
    catch (Throwable $e) { return []; }
}

/** Company-wide capability: per skill, how many employees have it confirmed / declared only. */
function sb_capability(mysqli $conn): array
{
    return mysqli_fetch_all(mysqli_query($conn, "SELECT s.id, s.name, s.category_id, s.required_level,
        SUM(CASE WHEN ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven') AND u.is_active = 1 THEN 1 ELSE 0 END) confirmed,
        SUM(CASE WHEN ps.status = 'Workplace Proven' AND u.is_active = 1 THEN 1 ELSE 0 END) proven,
        SUM(CASE WHEN ps.status IN ('Declared', 'Under Assessment', 'Not Verified') AND u.is_active = 1 THEN 1 ELSE 0 END) unconfirmed
        FROM sb_skills s LEFT JOIN sb_person_skills ps ON ps.skill_id = s.id AND ps.person_type = 'employee' LEFT JOIN users u ON u.id = ps.person_id
        WHERE s.is_active = 1 GROUP BY s.id, s.name, s.category_id, s.required_level ORDER BY s.name"), MYSQLI_ASSOC);
}