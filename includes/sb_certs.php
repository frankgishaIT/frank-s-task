<?php
/**
 * NEW FILE: includes/sb_certs.php — EMPLOYEE RECOGNITION & SKILLBANK COMPETENCY CERTIFICATES (phase 3b), on the document engine.
 *
 * Recognition: management-defined award categories. "Automatic" categories select the employee from APPROVED records with a
 *   transparent, configurable rule — Best Employee of the Month uses the existing Best Employee ranking (KPIs); "highest monthly
 *   performance score" and "highest yearly average" use the monthly performance reports, with a minimum score. When the category
 *   requires approval the certificate waits as "Pending approval"; otherwise it is issued and delivered.
 * Competency certificates: every month, each employee with verified skills receives a statement of their VERIFIED competencies
 *   (never declared-only skills), the skills demonstrated through work and the work of the month.
 * Employment-period recommendation: prepared on request from the complete history, completed with RISE MOTIVE's statement,
 *   and issued only after approval. Nobody approves a document about themselves.
 * Delivery: saved on the employee record (My certificates), notification, e-mail when the employee has an address; PDF download.
 */
require_once __DIR__ . '/doc_engine.php';
require_once __DIR__ . '/skillbank_helpers.php';
require_once __DIR__ . '/sb_perf.php';

const SBC_SCHEMA = '1';
const SBC_RULES = ['manual' => 'Chosen by management (manual)', 'best_employee' => 'Best Employee ranking of the month (KPIs — same as the Dashboard banner)',
                   'top_month_score' => 'Highest monthly performance-report score', 'top_year_average' => 'Highest average of the year\'s monthly reports (at least 6 reports)'];

function sbc_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    de_ensure($conn); sbp_ensure($conn);
    if (sb_setting($conn, 'cert_schema') === SBC_SCHEMA) { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('sbc_ensure: ' . $e->getMessage()); } };
    $q('CREATE TABLE IF NOT EXISTS sb_award_categories (id INT(11) NOT NULL AUTO_INCREMENT, name VARCHAR(120) NOT NULL, description VARCHAR(300) NULL, frequency VARCHAR(8) NOT NULL DEFAULT \'none\',
        rule VARCHAR(20) NOT NULL DEFAULT \'manual\', min_score DECIMAL(5,1) NOT NULL DEFAULT 80, requires_approval TINYINT(1) NOT NULL DEFAULT 1, template_id INT(11) NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    if (!(int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM sb_award_categories'))[0]) {
        foreach ([['Best Employee of the Month', 'monthly', 'best_employee', 0, 1], ['Best Employee of the Year', 'yearly', 'top_year_average', 75, 1],
                  ['Outstanding Performance', 'none', 'manual', 80, 1], ['Special Achievement', 'none', 'manual', 0, 1]] as [$n, $f, $r, $m, $a]) {
            $s = mysqli_prepare($conn, 'INSERT INTO sb_award_categories (name, frequency, rule, min_score, requires_approval) VALUES (?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'sssdi', $n, $f, $r, $m, $a); mysqli_stmt_execute($s);
        }
    }
    if (sb_setting($conn, 'cert_competency_auto') === null) { sb_setting_set($conn, 'cert_competency_auto', '1'); }      // monthly competency statements on
    if (sb_setting($conn, 'cert_competency_approval') === null) { sb_setting_set($conn, 'cert_competency_approval', '0'); } // fact-based: issued directly
    if (sb_setting($conn, 'cert_signatory') === null) {
        $a = mysqli_fetch_row(mysqli_query($conn, "SELECT names FROM users WHERE role = 'Admin' AND is_active = 1 ORDER BY id LIMIT 1"));
        sb_setting_set($conn, 'cert_signatory', $a ? (string) $a[0] : 'Management');
    }
    sb_setting_set($conn, 'cert_schema', SBC_SCHEMA);
}

/** Common employee values for documents. */
function sbc_employee_values(mysqli $conn, int $uid): array
{
    $u = mysqli_fetch_assoc(mysqli_query($conn, "SELECT u.*, d.name department FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = $uid")) ?: [];
    $pos = '';
    try { if (!empty($u['role_id'])) { $pos = (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT name FROM roles WHERE id = ' . (int) $u['role_id']))[0] ?? ''); } } catch (Throwable $e) { }
    return ['employee_name' => (string) ($u['names'] ?? ''), 'department' => (string) ($u['department'] ?? '—'), 'position' => $pos !== '' ? $pos : (string) ($u['role'] ?? ''),
            'organization' => 'RISE MOTIVE Ltd', 'signatory' => (string) sb_setting($conn, 'cert_signatory'), 'custom_text' => '', '_email' => (string) ($u['email'] ?? ''), '_created' => (string) ($u['created_at'] ?? '')];
}

/** Verified skills selected by the template's option (all confirmed / proven only / minimum level). Declared-only skills never appear. */
function sbc_skill_rows(mysqli $conn, int $uid, array $settings, ?string $asOf = null): array
{
    $mode = $settings['skills_mode'] ?? 'confirmed'; $min = max(1, (int) ($settings['min_level'] ?? 1));
    $st = $mode === 'proven' ? "('Workplace Proven')" : "('Verified', 'Partially Verified', 'Workplace Proven')";
    $rows = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT s.name, c.name category, ps.verified_level, ps.status, ps.proven_at FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id JOIN sb_categories c ON c.id = s.category_id
        WHERE ps.person_type = 'employee' AND ps.person_id = $uid AND ps.status IN $st AND COALESCE(ps.verified_level, 0) >= $min" . ($asOf ? " AND ps.verified_at <= '$asOf 23:59:59'" : '') . "
        ORDER BY ps.status = 'Workplace Proven' DESC, s.name"), MYSQLI_ASSOC) as $r) {
        // A period's certificate shows the skill as it stood at the end of that period (proven later = still "Verified" then).
        $status = $r['status'] === 'Workplace Proven' && $asOf && $r['proven_at'] && substr($r['proven_at'], 0, 10) > $asOf ? 'Verified' : $r['status'];
        if ($mode === 'proven' && $status !== 'Workplace Proven') { continue; }
        $rows[] = ['name' => $r['name'], 'category' => $r['category'], 'level' => SB_LEVELS[(int) $r['verified_level']] ?? '—', 'status' => $status];
    }
    return $rows;
}

function sbc_work_summary(mysqli $conn, int $uid, string $from, string $to): array
{
    $tasks = 0; $high = 0; $uses = 0;
    try {
        $r = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*), SUM(CASE WHEN priority = 'High' THEN 1 ELSE 0 END) FROM tasks WHERE assigned_to = $uid AND status = 'Approved' AND COALESCE(reviewed_at, created_at) BETWEEN '$from 00:00:00' AND '$to 23:59:59'"));
        $tasks = (int) $r[0]; $high = (int) $r[1];
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT skill_ids FROM sb_task_eval WHERE user_id = $uid AND outcome = 'Approved' AND created_at BETWEEN '$from 00:00:00' AND '$to 23:59:59'"), MYSQLI_ASSOC) as $e) { $uses += count(sb_ids($e['skill_ids'])); }
    } catch (Throwable $e) { }
    $ach = array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT title FROM doc_issues WHERE doc_type = 'recognition' AND status = 'Issued' AND subject_type = 'employee' AND subject_id = $uid
        AND issued_at BETWEEN '$from 00:00:00' AND '$to 23:59:59' ORDER BY issued_at"), MYSQLI_ASSOC), 'title');
    return ['text' => $tasks . ' task(s) approved' . ($high ? ' (' . $high . ' high-priority)' : '') . ($uses ? '; verified skills used ' . $uses . ' time(s) in reviewed work' : ''), 'achievements' => $ach, 'tasks' => $tasks];
}

function sbc_proven(array $rows): string
{
    $p = array_column(array_filter($rows, function ($r) { return $r['status'] === 'Workplace Proven'; }), 'name');
    return $p ? implode(', ', $p) : 'none recorded yet';
}

/** Monthly competency certificate (only when the employee has at least one verified skill). */
/** NEW (Task 9): the template to use for a SkillBank document: the one chosen, else the default set in SkillBank, else the usual active one. */
function sbc_template(mysqli $conn, string $type, ?int $chosen = null): ?array
{
    $t = $chosen ? de_pick($conn, $type, $chosen) : null;
    if (!$t) { $def = (int) (sb_setting($conn, 'tpl_' . $type) ?? 0); $t = $def ? de_pick($conn, $type, $def) : null; }
    return $t ?: de_pick($conn, $type);
}

/** NEW (Task 9): active templates of a type (to choose from). id => name (version). */
function sbc_templates(mysqli $conn, string $type): array
{
    $o = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, name, version, is_default FROM doc_templates WHERE doc_type = '" . mysqli_real_escape_string($conn, $type) . "' AND status = 'Active' ORDER BY is_default DESC, name"), MYSQLI_ASSOC) as $t) { $o[(int) $t['id']] = $t['name'] . ' (v' . (int) $t['version'] . ')'; }
    return $o;
}

function sbc_competency(mysqli $conn, int $uid, string $monthStart, ?int $actor, string $source = 'auto', ?int $templateId = null): ?int
{
    sbc_ensure($conn);
    $p = substr($monthStart, 0, 7);
    if (mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM doc_issues WHERE doc_type = 'competency' AND subject_id = $uid AND ref_type = 'month' AND ref_period = '$p' AND status <> 'Rejected'"))) { return null; }
    $t = sbc_template($conn, 'competency', $templateId); // CHANGED (Task 9)
    if (!$t) { return null; }
    $to = date('Y-m-t', strtotime($monthStart));
    $rows = sbc_skill_rows($conn, $uid, $t['s'], $to); // only skills verified by the end of that month
    if (!$rows) { return null; }
    $w = sbc_work_summary($conn, $uid, $monthStart, $to);
    $v = sbc_employee_values($conn, $uid);
    $label = date('F Y', strtotime($monthStart));
    $v += ['period' => $label, 'proven_skills' => sbc_proven($rows), 'work_summary' => $w['text'], 'achievements' => !empty($t['s']['show_achievements']) && $w['achievements'] ? 'Recognition: ' . implode('; ', $w['achievements']) . '.' : ''];
    $status = sb_setting($conn, 'cert_competency_approval') === '1' ? 'Pending approval' : 'Issued';
    $id = de_create($conn, 'competency', 'employee', $uid, 'Competency certificate — ' . $label, $label, $v, ['skills_table' => de_skills_table($rows)], $status, $source, $actor, ['month', 0, $p], (int) $t['id']);
    sb_log($conn, $actor, 'employee', $uid, null, 'Competency certificate ' . ($status === 'Issued' ? 'issued' : 'prepared'), $label . ' · ' . count($rows) . ' verified skill(s)');
    if ($status === 'Issued') { sbc_deliver($conn, $id); }
    return $id;
}

/** Employment-period recommendation: prepared from the complete history; always needs approval. */
function sbc_recommendation(mysqli $conn, int $uid, string $statement, ?string $endDate, ?int $actor, string $note = '', ?int $templateId = null): int
{
    sbc_ensure($conn);
    $t = sbc_template($conn, 'recommendation', $templateId); // CHANGED (Task 9)
    if (!$t) { throw new RuntimeException('No active recommendation template.'); }
    $v = sbc_employee_values($conn, $uid);
    $start = $v['_created'] ? substr($v['_created'], 0, 10) : date('Y-m-d');
    $end = $endDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) ? $endDate : date('Y-m-d');
    $rows = sbc_skill_rows($conn, $uid, $t['s'], $end);
    $w = sbc_work_summary($conn, $uid, $start, $end);
    $cnt = array_count_values(array_map(function ($t) { return preg_replace('/ — .*$/', '', $t); }, $w['achievements']));
    $v += ['employment_period' => date('F Y', strtotime($start)) . ' – ' . ($endDate ? date('F Y', strtotime($end)) : 'present'), 'proven_skills' => sbc_proven($rows), 'work_summary' => $w['text'],
           'achievements' => $cnt ? implode('; ', array_map(function ($k, $n) { return $k . ($n > 1 ? ' (×' . $n . ')' : ''); }, array_keys($cnt), $cnt)) : 'none recorded',
           'statement' => $statement];
    $id = de_create($conn, 'recommendation', 'employee', $uid, 'Employment-period competency recommendation', $v['employment_period'], $v, ['skills_table' => de_skills_table($rows)], 'Pending approval', 'request', $actor, null, (int) $t['id']);
    if ($note !== '') { mysqli_query($conn, "UPDATE doc_issues SET note = '" . mysqli_real_escape_string($conn, $note) . "' WHERE id = $id"); }
    sb_log($conn, $actor, 'employee', $uid, null, 'Employment recommendation prepared', count($rows) . ' verified skill(s); waiting for approval');
    sbc_notify_approvers($conn, $id, $uid);
    return $id;
}

/** Winners of an award category for a period. Returns [[user_id, achievement text], ...]. */
function sbc_winners(mysqli $conn, array $cat, string $periodStart): array
{
    $min = (float) $cat['min_score'];
    if ($cat['rule'] === 'best_employee') {
        $rows = be_ranking($conn, substr($periodStart, 0, 7), true);
        $out = [];
        foreach ($rows as $r) { if (($r['rank'] ?? null) === 1 && $r['score'] !== null && (float) $r['score'] >= $min) { $out[] = [(int) $r['user_id'], 'Highest weighted KPI achievement (' . $r['score'] . '%), ' . $r['met'] . ' KPI(s) at or above target' . ($r['attendance'] !== null ? ', attendance ' . $r['attendance'] . '%' : '') . '.']; } }
        return $out;
    }
    if ($cat['rule'] === 'top_month_score') {
        $r = mysqli_fetch_all(mysqli_query($conn, "SELECT r.user_id, r.score FROM sb_perf_reports r JOIN users u ON u.id = r.user_id WHERE u.is_active = 1 AND r.period_type = 'monthly' AND r.period_start = '$periodStart' AND r.score IS NOT NULL ORDER BY r.score DESC"), MYSQLI_ASSOC);
        if (!$r || (float) $r[0]['score'] < $min) { return []; }
        return array_map(function ($x) { return [(int) $x['user_id'], 'Highest monthly performance score (' . number_format((float) $x['score'], 0) . '/100).']; }, array_values(array_filter($r, function ($x) use ($r) { return (float) $x['score'] === (float) $r[0]['score']; })));
    }
    if ($cat['rule'] === 'top_year_average') {
        $y = substr($periodStart, 0, 4);
        $r = mysqli_fetch_all(mysqli_query($conn, "SELECT r.user_id, AVG(r.score) a, COUNT(*) n FROM sb_perf_reports r JOIN users u ON u.id = r.user_id WHERE u.is_active = 1 AND r.period_type = 'monthly' AND r.period_start BETWEEN '$y-01-01' AND '$y-12-31'
            AND r.score IS NOT NULL GROUP BY r.user_id HAVING COUNT(*) >= 6 ORDER BY a DESC"), MYSQLI_ASSOC);
        if (!$r || (float) $r[0]['a'] < $min) { return []; }
        $top = round((float) $r[0]['a'], 1);
        return array_map(function ($x) { return [(int) $x['user_id'], 'Highest average monthly performance in ' . date('Y', strtotime('-1 year')) . ' (' . number_format((float) $x['a'], 1) . '/100 over ' . (int) $x['n'] . ' months).']; },
            array_values(array_filter($r, function ($x) use ($top) { return round((float) $x['a'], 1) === $top; })));
    }
    return [];
}

/** Recognition certificate for one employee (automatic or manual). */
function sbc_recognition(mysqli $conn, array $cat, int $uid, string $periodLabel, string $periodKey, string $achievement, string $customText, ?int $actor, string $source): int
{
    sbc_ensure($conn);
    $v = sbc_employee_values($conn, $uid);
    $v['award'] = $cat['name']; $v['period'] = $periodLabel; $v['achievement'] = $achievement; $v['custom_text'] = $customText;
    $status = (int) $cat['requires_approval'] ? 'Pending approval' : 'Issued';
    $id = de_create($conn, 'recognition', 'employee', $uid, $cat['name'] . ' — ' . $periodLabel, $periodLabel, $v, [], $status, $source, $actor, ['award', (int) $cat['id'], $periodKey], $cat['template_id'] ? (int) $cat['template_id'] : null);
    sb_log($conn, $actor, 'employee', $uid, null, 'Recognition certificate ' . ($status === 'Issued' ? 'issued' : 'prepared'), $cat['name'] . ' · ' . $periodLabel . ' · ' . $source);
    if ($status === 'Issued') { sbc_deliver($conn, $id); } else { sbc_notify_approvers($conn, $id, $uid); }
    return $id;
}

/** Automatic generation after each month (and year): award categories and competency certificates. At most every 6 hours. */
function sbc_auto(mysqli $conn): int
{
    sbc_ensure($conn);
    $last = (int) sb_setting($conn, 'cert_auto_at');
    if ($last > time() - 6 * 3600) { return 0; }
    sb_setting_set($conn, 'cert_auto_at', (string) time());
    $n = 0;
    $month = date('Y-m-01', strtotime('first day of last month'));
    $year = (string) ((int) date('Y') - 1);
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sb_award_categories WHERE is_active = 1 AND frequency IN ('monthly', 'yearly') AND rule <> 'manual'"), MYSQLI_ASSOC) as $cat) {
        [$start, $key, $label] = $cat['frequency'] === 'monthly' ? [$month, substr($month, 0, 7), date('F Y', strtotime($month))] : [$year . '-01-01', $year, $year];
        if ($cat['frequency'] === 'yearly' && date('n') > 3) { continue; } // the yearly award is prepared in the first quarter for the past year
        if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM doc_issues WHERE ref_type = 'award' AND ref_id = " . (int) $cat['id'] . " AND ref_period = '$key'"))) { continue; }
        try {
            foreach (sbc_winners($conn, $cat, $start) as [$uid, $why]) { sbc_recognition($conn, $cat, $uid, $label, $key, $why, '', null, 'auto'); $n++; }
        } catch (Throwable $e) { error_log('sbc_auto award: ' . $e->getMessage()); }
    }
    if (sb_setting($conn, 'cert_competency_auto') === '1') {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT ps.person_id FROM sb_person_skills ps JOIN users u ON u.id = ps.person_id WHERE ps.person_type = 'employee' AND u.is_active = 1
            AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven')"), MYSQLI_ASSOC) as $r) {
            try { if (sbc_competency($conn, (int) $r['person_id'], $month, null, 'auto')) { $n++; } } catch (Throwable $e) { error_log('sbc_auto competency: ' . $e->getMessage()); }
        }
    }
    return $n;
}

/** Delivery of an issued document: notification + e-mail (when the employee has an address). */
function sbc_deliver(mysqli $conn, int $id): void
{
    $r = de_get($conn, $id);
    if (!$r || $r['status'] !== 'Issued' || $r['subject_type'] !== 'employee') { return; }
    require_once __DIR__ . '/notification_helper.php';
    try { notifyUser($conn, (int) $r['subject_id'], 'New certificate: ' . $r['title'], $r['number'] . ' — RM SkillBank → Certificates (download the PDF).'); } catch (Throwable $e) { }
    $email = (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT email FROM users WHERE id = ' . (int) $r['subject_id']))[0] ?? '');
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && is_file(__DIR__ . '/mailer.php')) {
        try {
            require_once __DIR__ . '/mailer.php';
            require_once __DIR__ . '/email_center.php'; // CHANGED (spec 23): through Email Management
            if (function_exists('em_send_built')) {
                $ok = em_send_built($conn, 'CERTIFICATE_ISSUED', $email, (string) ($r['d']['values']['employee_name'] ?? ''), 'Your certificate from RISE MOTIVE: ' . $r['title'],
                    '<p>Dear ' . de_e($r['d']['values']['employee_name'] ?? '') . ',</p><p>RISE MOTIVE has issued your <b>' . de_e($r['title']) . '</b> (number ' . de_e($r['number']) . ').</p><p>You can download it in MY MOTIVE → RM SkillBank → Certificates.</p>', ['to' => 'employee', 'ref_type' => 'certificate', 'ref_id' => (int) $id]);
                de_log($conn, $id, null, null, $ok ? 'emailed' : 'email failed', $email);
            }
        } catch (Throwable $e) { error_log('sbc_deliver mail: ' . $e->getMessage()); }
    }
}

function sbc_notify_approvers(mysqli $conn, int $issueId, int $subjectId): void
{
    require_once __DIR__ . '/notification_helper.php';
    $r = de_get($conn, $issueId);
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Admin' AND id <> $subjectId"), MYSQLI_ASSOC) as $u) {
        try { notifyUser($conn, (int) $u['id'], 'Certificate waiting for approval', ($r['title'] ?? '') . ' — ' . sb_person_name($conn, 'employee', $subjectId) . '. RM SkillBank → Certificates.'); } catch (Throwable $e) { }
    }
}