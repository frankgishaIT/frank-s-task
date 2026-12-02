<?php
/**
 * NEW FILE: includes/sb_perf.php — EMPLOYEE PERFORMANCE INTELLIGENCE (RM SkillBank phase 3).
 *
 * Weekly and monthly reports for every employee, built ONLY from records that already exist:
 *   attendance (Attendance; approved leave days are excused), tasks (Tasks: completion, on time, review scores, rejections,
 *   overdue), KPIs (Performance & KPIs, same achievement formula as Best Employee), sales recorded (Sales), new customers
 *   registered (Customer registrations), skills (SkillBank: skills demonstrated in reviewed tasks, newly verified skills,
 *   unverified assignments), customer feedback (task reviews).
 * Scoring: each dimension 0–100; the overall score is the weighted average of the dimensions that APPLY to the employee.
 *   Weights depend on the employee's scoring profile (per department, configurable). A dimension with weight 0 is "not applicable"
 *   (e.g. sales for an administrator); a dimension without data is "no data" — neither counts as poor performance.
 *   Supervisors may add context and exclude a dimension for a documented reason (approved circumstances).
 * Status: Performing Well / Meeting Expectations / Needs Improvement / Performance at Risk. Sustained "at risk" adds
 *   "management review recommended" — a performance-management indicator, NEVER an automatic employment decision.
 * Salary & promotion recommendations combine verified competencies, skill utilisation, work quality, KPIs, reliability and
 *   responsibilities; many skills alone never raise a recommendation. Management decides.
 */
require_once __DIR__ . '/skillbank_helpers.php';
require_once __DIR__ . '/kpi_helpers.php';
require_once __DIR__ . '/best_employee.php';

const SBP_SCHEMA = '1';
const SBP_DIMS = ['attendance' => 'Attendance & reliability', 'tasks' => 'Tasks (completion, timeliness, quality)', 'kpi' => 'KPI achievement', 'sales' => 'Sales contribution',
                  'customers' => 'New customers', 'skills' => 'Skills used & developed'];
const SBP_DEFAULT_PROFILES = [
    'General'  => ['weights' => ['attendance' => 25, 'tasks' => 35, 'kpi' => 30, 'sales' => 0, 'customers' => 0, 'skills' => 10], 'sales_week' => 0, 'customers_week' => 0],
    'Sales'    => ['weights' => ['attendance' => 15, 'tasks' => 20, 'kpi' => 25, 'sales' => 25, 'customers' => 10, 'skills' => 5], 'sales_week' => 500000, 'customers_week' => 3],
];
const SBP_STATUS = ['Performing Well' => [80, '#E7F7EF;color:#0A6B43'], 'Meeting Expectations' => [65, '#E6F0FF;color:#1E2FE0'], 'Needs Improvement' => [50, '#FFF4D6;color:#6B4E00'], 'Performance at Risk' => [0, '#FDECEC;color:#9B1C1C']];

function sbp_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    sb_ensure($conn);
    if (sb_setting($conn, 'perf_schema') === SBP_SCHEMA) { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('sbp_ensure: ' . $e->getMessage()); } };
    $q('CREATE TABLE IF NOT EXISTS sb_perf_reports (id INT(11) NOT NULL AUTO_INCREMENT, user_id INT(11) NOT NULL, period_type VARCHAR(7) NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL,
        score DECIMAL(5,1) NULL, status_label VARCHAR(30) NULL, profile VARCHAR(40) NULL, data MEDIUMTEXT NULL, generated_at DATETIME NOT NULL, generated_by INT(11) NULL, version INT(11) NOT NULL DEFAULT 1,
        seen_at DATETIME NULL, PRIMARY KEY (id), UNIQUE KEY one (user_id, period_type, period_start)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_perf_context (id INT(11) NOT NULL AUTO_INCREMENT, report_id INT(11) NOT NULL, user_id INT(11) NOT NULL, dimension VARCHAR(12) NULL, exclude TINYINT(1) NOT NULL DEFAULT 0,
        note TEXT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY r (report_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_comp_decisions (id INT(11) NOT NULL AUTO_INCREMENT, user_id INT(11) NOT NULL, kind VARCHAR(30) NOT NULL, recommendation TEXT NULL, evidence MEDIUMTEXT NULL,
        decision VARCHAR(12) NOT NULL, amount DECIMAL(14,2) NULL, effective DATE NULL, note TEXT NULL, decided_by INT(11) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY u (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    if (sb_setting($conn, 'perf_profiles') === null) { sb_setting_set($conn, 'perf_profiles', json_encode(SBP_DEFAULT_PROFILES)); }
    if (sb_setting($conn, 'perf_dept_profiles') === null) {
        $map = [];
        try { foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments'), MYSQLI_ASSOC) as $d) { if (stripos($d['name'], 'sale') !== false || stripos($d['name'], 'market') !== false) { $map[(int) $d['id']] = 'Sales'; } } } catch (Throwable $e) { }
        sb_setting_set($conn, 'perf_dept_profiles', json_encode($map));
    }
    sb_setting_set($conn, 'perf_schema', SBP_SCHEMA);
}

function sbp_profiles(mysqli $conn): array { $p = json_decode((string) sb_setting($conn, 'perf_profiles'), true); return is_array($p) && $p ? $p : SBP_DEFAULT_PROFILES; }
function sbp_dept_map(mysqli $conn): array { $m = json_decode((string) sb_setting($conn, 'perf_dept_profiles'), true); return is_array($m) ? $m : []; }

function sbp_profile_for(mysqli $conn, array $user): array
{
    $profiles = sbp_profiles($conn);
    $name = sbp_dept_map($conn)[(int) ($user['department_id'] ?? 0)] ?? 'General';
    if (!isset($profiles[$name])) { $name = array_key_first($profiles); }
    return [$name, $profiles[$name]];
}

function sbp_status(?float $score): ?string
{
    if ($score === null) { return null; }
    foreach (SBP_STATUS as $label => [$min]) { if ($score >= $min) { return $label; } }
    return 'Performance at Risk';
}
function sbp_pill(?string $s): string { return $s ? '<span class="sb-pill" style="background:' . (SBP_STATUS[$s][1] ?? '#F1F2F6;color:#5B6275') . '">' . sb_e($s) . '</span>' : '<span class="sb-pill" style="background:#F1F2F6;color:#5B6275">Not enough data</span>'; }

/** Week = Monday–Sunday. */
function sbp_period(string $type, string $anyDate): array
{
    if ($type === 'monthly') { $s = date('Y-m-01', strtotime($anyDate)); return [$s, date('Y-m-t', strtotime($s))]; }
    $s = date('Y-m-d', strtotime('monday this week', strtotime($anyDate)));
    return [$s, date('Y-m-d', strtotime($s . ' +6 days'))];
}
function sbp_period_label(string $type, string $start, string $end): string
{
    return $type === 'monthly' ? date('F Y', strtotime($start)) : 'Week ' . date('W', strtotime($start)) . ' · ' . date('d M', strtotime($start)) . ' – ' . date('d M Y', strtotime($end));
}

/** Collect the raw facts for one employee and period (no scoring). */
function sbp_facts(mysqli $conn, int $uid, string $from, string $to): array
{
    $a = "'$from'"; $b = "'$to'"; $bt = "'$to 23:59:59'"; $at = "'$from 00:00:00'";
    $f = [];
    // Attendance (approved leave excused)
    $leaveDays = [];
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT start_date, end_date FROM leave_requests WHERE user_id = $uid AND status = 'Approved' AND start_date <= $b AND end_date >= $a"), MYSQLI_ASSOC) as $l) {
            for ($d = max($l['start_date'], $from); $d <= min($l['end_date'], $to); $d = date('Y-m-d', strtotime($d . ' +1 day'))) { $leaveDays[$d] = true; }
        }
    } catch (Throwable $e) { }
    $att = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0, 'late_minutes' => 0, 'records' => 0];
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT attendance_date d, status, late_minutes FROM attendance WHERE user_id = $uid AND attendance_date BETWEEN $a AND $b"), MYSQLI_ASSOC) as $r) {
            $att['records']++;
            if ($r['status'] === 'Present') { $att['present']++; }
            elseif ($r['status'] === 'Late') { $att['late']++; $att['late_minutes'] += (int) $r['late_minutes']; }
            elseif ($r['status'] === 'Absent') { if (isset($leaveDays[$r['d']])) { $att['excused']++; } else { $att['absent']++; } }
        }
    } catch (Throwable $e) { }
    $att['leave_days'] = count($leaveDays);
    $f['attendance'] = $att;
    // Tasks: due in the period (or created in it without a due date)
    $t = ['due' => 0, 'done' => 0, 'on_time' => 0, 'overdue_open' => 0, 'rejected' => 0, 'scores' => [], 'high' => 0, 'excused' => 0, 'unjustified' => 0];
    // CHANGED (overdue accountability): a delay the supervisor classified as justified never counts against the employee;
    // an unjustified missed deadline counts even after the task was reassigned to someone else.
    $odec = []; $counted = []; try { require_once __DIR__ . '/task_overdue.php'; $odec = to_decisions($conn, $uid); } catch (Throwable $e) { }
    try {
        $today = date('Y-m-d');
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, status, due_date, submitted_at, performance_score, priority, created_at FROM tasks WHERE assigned_to = $uid
            AND ((due_date BETWEEN $a AND $b) OR (due_date IS NULL AND created_at BETWEEN $at AND $bt))"), MYSQLI_ASSOC) as $r) {
            $done = in_array($r['status'], ['Approved', 'Completed'], true);
            if (!$done && $r['due_date'] && $r['due_date'] >= $today) { continue; } // not due yet (running period): never counted against the employee
            $dec = $odec[(int) $r['id']] ?? null;
            if ($dec === 'Justified' && !$done) { $t['excused']++; continue; } // justified delay, still open: not counted
            $t['due']++; $counted[(int) $r['id']] = substr((string) $r['due_date'], 0, 10);
            if ($r['priority'] === 'High') { $t['high']++; }
            if ($done) { $t['done']++; if (!$r['due_date'] || ($r['submitted_at'] && substr($r['submitted_at'], 0, 10) <= $r['due_date']) || $dec === 'Justified') { $t['on_time']++; if ($dec === 'Justified') { $t['excused']++; } } }
            elseif ($r['status'] === 'Rejected') { $t['rejected']++; }
            elseif ($r['due_date'] && $r['due_date'] < $today) { $t['overdue_open']++; }
            if ($r['status'] === 'Approved' && $r['performance_score'] !== null) { $t['scores'][] = (float) $r['performance_score']; }
        }
        // Unjustified missed deadlines (by the missed date) stay on the record, also when the task was later given a new
        // deadline or reassigned to someone else; a deadline already counted above as missed is not counted twice.
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT task_id, due_date FROM task_overdue WHERE user_id = $uid AND decision = 'Unjustified' AND due_date BETWEEN $a AND $b"), MYSQLI_ASSOC) as $x) {
            $t['unjustified']++;
            if (($counted[(int) $x['task_id']] ?? null) !== substr((string) $x['due_date'], 0, 10)) { $t['due']++; $t['overdue_open']++; }
        }
    } catch (Throwable $e) { }
    $f['tasks'] = $t;
    // KPIs (employee level, same achievement as Performance & KPIs)
    $k = ['measured' => 0, 'met' => 0, 'score' => null, 'items' => []];
    try {
        $w = 0.0; $sum = 0.0;
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM kpis WHERE level = 'employee' AND user_id = $uid AND status IN ('Active', 'Completed') AND start_date <= $b AND (end_date IS NULL OR end_date >= $a)"), MYSQLI_ASSOC) as $kp) {
            $ach = be_kpi_month_achievement($conn, $kp, $from, $to);
            $k['items'][] = ['name' => $kp['name'], 'achievement' => $ach, 'weight' => (float) $kp['weight']];
            if ($ach === null) { continue; }
            $k['measured']++; if ($ach >= 100) { $k['met']++; }
            $w += (float) $kp['weight']; $sum += (float) $kp['weight'] * $ach;
        }
        $k['score'] = $w > 0 ? round($sum / $w, 1) : null;
    } catch (Throwable $e) { }
    $f['kpi'] = $k;
    // Sales recorded by the employee, and new customers registered
    $f['sales'] = ['count' => 0, 'amount' => 0.0];
    try { $s = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*), COALESCE(SUM(total_amount), 0) FROM sales WHERE recorded_by = $uid AND status <> 'Cancelled' AND sale_date BETWEEN $a AND $bt"));
          $f['sales'] = ['count' => (int) $s[0], 'amount' => (float) $s[1]]; } catch (Throwable $e) { }
    $f['customers'] = 0;
    try { $f['customers'] = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM customer_registrations WHERE registered_by = $uid AND registered_at BETWEEN $at AND $bt"))[0]; } catch (Throwable $e) { }
    // Skills (SkillBank)
    $sk = ['demonstrated' => [], 'evals' => 0, 'quality' => [], 'corrections' => 0, 'feedback' => [], 'new_verified' => [], 'unverified_assign' => 0, 'new_capability' => []];
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sb_task_eval WHERE user_id = $uid AND created_at BETWEEN $at AND $bt"), MYSQLI_ASSOC) as $e) {
            $sk['evals']++;
            foreach (sb_ids($e['skill_ids']) as $sid) { if ($e['outcome'] === 'Approved') { $sk['demonstrated'][$sid] = ($sk['demonstrated'][$sid] ?? 0) + 1; } }
            if ($e['quality']) { $sk['quality'][] = (int) $e['quality']; }
            $sk['corrections'] += (int) $e['corrections'];
            if ($e['customer_feedback']) { $sk['feedback'][] = $e['customer_feedback']; }
            if ($e['new_capability']) { $sk['new_capability'][] = $e['new_capability']; }
        }
        $sk['unverified_assign'] = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_task_assign WHERE user_id = $uid AND verified = 0 AND created_at BETWEEN $at AND $bt"))[0];
    } catch (Throwable $e) { }
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT s.name FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id WHERE ps.person_type = 'employee' AND ps.person_id = $uid
            AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven') AND ((ps.verified_at BETWEEN $at AND $bt) OR (ps.proven_at BETWEEN $at AND $bt))"), MYSQLI_ASSOC) as $r) { $sk['new_verified'][] = $r['name']; }
    } catch (Throwable $e) { }
    if ($sk['demonstrated']) { $sk['demonstrated_names'] = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM sb_skills WHERE id IN (' . implode(',', array_keys($sk['demonstrated'])) . ')'), MYSQLI_ASSOC), 'name', 'id'); }
    $f['skills'] = $sk;
    return $f;
}

/**
 * Score the facts. $excluded: dimensions a supervisor excluded (documented). Returns
 * ['dims' => [key => [score|null, weight, state (scored|na|nodata|excluded), why]], 'score', 'status', 'missing' => [...]].
 */
function sbp_score(array $f, array $profile, string $type, array $excluded = []): array
{
    $mult = $type === 'monthly' ? 4.33 : 1;
    $W = $profile['weights'];
    $d = [];
    $a = $f['attendance']; $exp = $a['present'] + $a['late'] + $a['absent'];
    $d['attendance'] = $exp > 0 ? [round(100 * ($a['present'] + 0.8 * $a['late']) / $exp, 1), $a['present'] . ' present, ' . $a['late'] . ' late (' . $a['late_minutes'] . ' min), ' . $a['absent'] . ' unexcused absence(s)' . ($a['excused'] ? ', ' . $a['excused'] . ' excused by approved leave' : '')]
                                 : [null, $a['leave_days'] ? 'on approved leave' : 'no attendance recorded'];
    $t = $f['tasks'];
    if ($t['due'] > 0) {
        $completion = $t['done'] / $t['due']; $ontime = $t['done'] ? $t['on_time'] / $t['done'] : 0;
        $quality = $t['scores'] ? array_sum($t['scores']) / count($t['scores']) / 100 : null;
        $s = $quality === null ? 100 * (0.55 * $completion + 0.45 * $ontime) : 100 * (0.4 * $completion + 0.3 * $ontime + 0.3 * $quality);
        $d['tasks'] = [round($s, 1), $t['done'] . ' of ' . $t['due'] . ' completed, ' . $t['on_time'] . ' on time' . ($t['overdue_open'] ? ', ' . $t['overdue_open'] . ' overdue' : '') . ($t['rejected'] ? ', ' . $t['rejected'] . ' rejected' : '') . (!empty($t['unjustified']) ? ', ' . $t['unjustified'] . ' unjustified missed deadline(s)' : '') . (!empty($t['excused']) ? ', ' . $t['excused'] . ' justified delay(s) not counted' : '') . ($quality !== null ? ', average review ' . round($quality * 100) : '')];
    } else { $d['tasks'] = [null, 'no task due in the period']; }
    $k = $f['kpi'];
    $d['kpi'] = $k['score'] !== null ? [min(100, (float) $k['score']), $k['met'] . ' of ' . $k['measured'] . ' measured KPI(s) at target, weighted achievement ' . $k['score'] . '%'] : [null, $k['items'] ? 'KPIs without results yet' : 'no KPI assigned'];
    $st = (float) ($profile['sales_week'] ?? 0) * $mult;
    $d['sales'] = $st > 0 ? [min(100, round(100 * $f['sales']['amount'] / $st, 1)), number_format($f['sales']['amount'], 0) . ' RWF in ' . $f['sales']['count'] . ' sale(s), target ' . number_format($st, 0)]
                          : [null, number_format($f['sales']['amount'], 0) . ' RWF in ' . $f['sales']['count'] . ' sale(s) (no target in this profile)'];
    $ct = (float) ($profile['customers_week'] ?? 0) * $mult;
    $d['customers'] = $ct > 0 ? [min(100, round(100 * $f['customers'] / $ct, 1)), $f['customers'] . ' new customer(s) registered, target ' . round($ct)] : [null, $f['customers'] . ' new customer(s) registered (no target)'];
    $sk = $f['skills'];
    $used = array_sum($sk['demonstrated']);
    $d['skills'] = ($sk['evals'] > 0 || $sk['new_verified']) ? [min(100, 50 + 15 * $used + 20 * count($sk['new_verified'])), $used . ' successful use(s) of skills in reviewed tasks' . ($sk['new_verified'] ? ', newly verified: ' . implode(', ', $sk['new_verified']) : '')]
                                                         : [null, 'no reviewed task evidence yet'];
    $out = []; $sum = 0; $w = 0; $missing = [];
    foreach (SBP_DIMS as $key => $label) {
        [$score, $why] = $d[$key];
        $weight = (float) ($W[$key] ?? 0);
        if (in_array($key, $excluded, true)) { $state = 'excluded'; }
        elseif ($weight <= 0) { $state = 'na'; }
        elseif ($score === null) { $state = 'nodata'; $missing[] = $label . ' (' . $why . ')'; }
        else { $state = 'scored'; $sum += $weight * $score; $w += $weight; }
        $out[$key] = ['score' => $score, 'weight' => $weight, 'state' => $state, 'why' => $why];
    }
    $score = $w >= 30 ? round($sum / $w, 1) : null; // below 30% of the weight measured, no overall score (low confidence)
    // Data confidence: one scored dimension, or a task score from fewer than 3 tasks, is shown as LOW confidence.
    $scored = array_keys(array_filter($out, function ($x) { return $x['state'] === 'scored'; }));
    $low = [];
    if ($score !== null && count($scored) < 2) { $low[] = 'only one dimension could be measured'; }
    if (in_array('tasks', $scored, true) && $f['tasks']['due'] < 3) { $low[] = 'the task score rests on ' . $f['tasks']['due'] . ' task(s)'; }
    return ['dims' => $out, 'score' => $score, 'status' => sbp_status($score !== null ? round($score) : null), 'measured_weight' => $w, 'missing' => $missing, 'low_confidence' => $low];
}

/** Practical guidance from the evidence: what to improve, maintain, avoid, and actions. */
function sbp_guidance(array $f, array $sc): array
{
    $imp = []; $keep = []; $avoid = []; $act = [];
    $D = $sc['dims'];
    $a = $f['attendance']; $t = $f['tasks'];
    if ($D['attendance']['state'] === 'scored') {
        if ($D['attendance']['score'] >= 95) { $keep[] = 'Consistent attendance and punctuality.'; }
        if ($a['late'] >= 2) { $imp[] = 'Punctuality: ' . $a['late'] . ' late arrivals (' . $a['late_minutes'] . ' minutes).'; $act[] = 'Plan to arrive before the start time every day next ' . ($sc['type'] ?? 'period') . '.'; }
        if ($a['absent'] > 0) { $avoid[] = 'Unjustified absence (' . $a['absent'] . ' day(s) without approved leave).'; $act[] = 'Request leave in advance for any planned absence.'; }
    }
    if ($t['due'] > 0) {
        if ($t['overdue_open'] > 0) { $avoid[] = 'Missed deadlines: ' . $t['overdue_open'] . ' task(s) overdue and not submitted.'; $act[] = 'Finish or re-plan the overdue task(s) with your supervisor first.'; }
        if ($t['done'] && $t['on_time'] < $t['done']) { $imp[] = 'Task completion time: ' . ($t['done'] - $t['on_time']) . ' task(s) submitted after the due date.'; }
        if ($t['rejected'] > 0) { $avoid[] = 'Incomplete or rejected submissions (' . $t['rejected'] . ').'; $act[] = 'Check the review notes of rejected tasks before resubmitting.'; }
        if ($t['done'] === $t['due'] && $t['on_time'] === $t['done']) { $keep[] = 'Every task due was completed on time.'; }
        if ($t['scores'] && array_sum($t['scores']) / count($t['scores']) >= 80) { $keep[] = 'High-quality work (average review ' . round(array_sum($t['scores']) / count($t['scores'])) . '/100).'; }
        elseif ($t['scores'] && array_sum($t['scores']) / count($t['scores']) < 60) { $imp[] = 'Accuracy and quality of work (average review ' . round(array_sum($t['scores']) / count($t['scores'])) . '/100).'; }
    }
    if ($f['skills']['corrections'] >= 3) { $imp[] = 'Accuracy: ' . $f['skills']['corrections'] . ' corrections were needed in reviewed tasks.'; }
    if ($D['kpi']['state'] === 'scored') {
        if ($D['kpi']['score'] >= 100) { $keep[] = 'All measured KPIs at or above target.'; }
        else { foreach ($f['kpi']['items'] as $k) { if ($k['achievement'] !== null && $k['achievement'] < 80) { $imp[] = 'KPI "' . $k['name'] . '": ' . $k['achievement'] . '% of target.'; } } }
    }
    if ($D['sales']['state'] === 'scored' && $D['sales']['score'] < 60) { $imp[] = 'Sales contribution is below the target.'; $act[] = 'Increase customer follow-up: contact recent and waiting customers.'; }
    if ($D['customers']['state'] === 'scored' && $D['customers']['score'] < 50) { $imp[] = 'New customer acquisition is below the target.'; }
    if ($D['customers']['state'] === 'scored' && $D['customers']['score'] >= 100) { $keep[] = 'Strong customer acquisition.'; }
    foreach ($f['skills']['feedback'] as $fb) { $keep[] = 'Customer feedback: "' . mb_strimwidth($fb, 0, 100, '…') . '"'; }
    if ($f['skills']['new_verified']) { $keep[] = 'New verified skill(s): ' . implode(', ', $f['skills']['new_verified']) . '.'; }
    if ($f['skills']['new_capability']) { $keep[] = 'New capability shown: ' . implode('; ', array_slice($f['skills']['new_capability'], 0, 3)) . '.'; $act[] = 'Ask for an assessment of the new capability in RM SkillBank.'; }
    if ($f['skills']['unverified_assign'] > 0) { $act[] = 'You worked outside your verified skills ' . $f['skills']['unverified_assign'] . ' time(s): request an assessment to have these skills verified.'; }
    if (!$imp && !$avoid && $sc['score'] !== null) { $act[] = 'Keep the same standard and take on one development goal with your supervisor.'; }
    return ['improve' => array_values(array_unique($imp)), 'maintain' => array_values(array_unique($keep)), 'avoid' => array_values(array_unique($avoid)), 'actions' => array_values(array_unique($act))];
}

/** Generate (or regenerate) one report. Returns the report id. */
function sbp_generate(mysqli $conn, int $uid, string $type, string $start, ?int $actor = null): int
{
    sbp_ensure($conn);
    [$from, $to] = sbp_period($type, $start);
    $u = mysqli_fetch_assoc(mysqli_query($conn, "SELECT u.id, u.names, u.role, u.department_id, d.name department FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = $uid"));
    if (!$u) { return 0; }
    [$pname, $profile] = sbp_profile_for($conn, $u);
    $ex = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, version FROM sb_perf_reports WHERE user_id = $uid AND period_type = '$type' AND period_start = '$from'"));
    $excluded = $ex ? array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT dimension FROM sb_perf_context WHERE exclude = 1 AND dimension IS NOT NULL AND report_id = ' . (int) $ex['id']), MYSQLI_ASSOC), 'dimension') : [];
    $facts = sbp_facts($conn, $uid, $from, $to);
    $sc = sbp_score($facts, $profile, $type, $excluded);
    $sc['type'] = $type === 'monthly' ? 'month' : 'week';
    $g = sbp_guidance($facts, $sc);
    // Comparison with the previous period of the same type
    [$pf] = sbp_period($type, date('Y-m-d', strtotime($from . ' -1 day')));
    $prev = mysqli_fetch_assoc(mysqli_query($conn, "SELECT score, status_label FROM sb_perf_reports WHERE user_id = $uid AND period_type = '$type' AND period_start = '$pf'")) ?: null;
    // Sustained risk: this and the two previous reports of the type all below 50
    $risk = false;
    if ($sc['score'] !== null && $sc['score'] < 50) {
        $last = mysqli_fetch_all(mysqli_query($conn, "SELECT score FROM sb_perf_reports WHERE user_id = $uid AND period_type = '$type' AND period_start < '$from' ORDER BY period_start DESC LIMIT 2"), MYSQLI_ASSOC);
        $risk = count($last) === 2 && $last[0]['score'] !== null && $last[1]['score'] !== null && (float) $last[0]['score'] < 50 && (float) $last[1]['score'] < 50;
    }
    $data = json_encode(['facts' => $facts, 'score' => $sc, 'guidance' => $g, 'profile' => $pname, 'weights' => $profile['weights'], 'previous' => $prev, 'sustained_risk' => $risk,
        'employee' => ['name' => $u['names'], 'role' => $u['role'], 'department' => $u['department']]], JSON_UNESCAPED_UNICODE);
    $now = date('Y-m-d H:i:s'); $score = $sc['score']; $status = $sc['status'];
    if ($ex) {
        $s = mysqli_prepare($conn, 'UPDATE sb_perf_reports SET period_end = ?, score = ?, status_label = ?, profile = ?, data = ?, generated_at = ?, generated_by = ?, version = version + 1 WHERE id = ?');
        $id = (int) $ex['id']; mysqli_stmt_bind_param($s, 'sdssssii', $to, $score, $status, $pname, $data, $now, $actor, $id); mysqli_stmt_execute($s);
    } else {
        $s = mysqli_prepare($conn, 'INSERT INTO sb_perf_reports (user_id, period_type, period_start, period_end, score, status_label, profile, data, generated_at, generated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'isssdssssi', $uid, $type, $from, $to, $score, $status, $pname, $data, $now, $actor); mysqli_stmt_execute($s);
        $id = (int) mysqli_insert_id($conn);
    }
    sb_log($conn, $actor, 'employee', $uid, null, ucfirst($type) . ' performance report ' . ($ex ? 'regenerated' : 'generated'), sbp_period_label($type, $from, $to) . ' · ' . ($score !== null ? $score . ' · ' . $status : 'not enough data'));
    return $id;
}

/**
 * Automatic delivery: the last completed week and month for every active employee, once; each employee is notified.
 * Runs at most every 6 hours (called from the Dashboard and SkillBank pages).
 */
function sbp_auto(mysqli $conn): int
{
    sbp_ensure($conn);
    $last = (int) sb_setting($conn, 'perf_auto_at');
    if ($last > time() - 6 * 3600) { return 0; }
    sb_setting_set($conn, 'perf_auto_at', (string) time());
    require_once __DIR__ . '/notification_helper.php';
    $n = 0;
    $jobs = [['weekly', date('Y-m-d', strtotime('monday last week'))], ['monthly', date('Y-m-01', strtotime('first day of last month'))]];
    $users = mysqli_fetch_all(mysqli_query($conn, 'SELECT id FROM users WHERE is_active = 1'), MYSQLI_ASSOC);
    foreach ($jobs as [$type, $start]) {
        foreach ($users as $u) {
            $uid = (int) $u['id'];
            if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM sb_perf_reports WHERE user_id = $uid AND period_type = '$type' AND period_start = '$start'"))) { continue; }
            try {
                $id = sbp_generate($conn, $uid, $type, $start, null);
                if ($id) { $n++; [$s, $e] = sbp_period($type, $start); @notifyUser($conn, $uid, 'Your ' . $type . ' performance report is ready', sbp_period_label($type, $s, $e) . ' — RM SkillBank → My performance.'); }
            } catch (Throwable $e) { error_log('sbp_auto: ' . $e->getMessage()); }
        }
    }
    return $n;
}

/* ---------- Salary & promotion recommendations ---------- */

/** Evidence over the last $months months (from monthly reports, SkillBank and tasks) and the recommendation. Management decides. */
function sbp_comp_evidence(mysqli $conn, int $uid, int $months = 6): array
{
    sbp_ensure($conn);
    $since = date('Y-m-01', strtotime('-' . $months . ' months'));
    $reps = mysqli_fetch_all(mysqli_query($conn, "SELECT period_start, score, status_label, data FROM sb_perf_reports WHERE user_id = $uid AND period_type = 'monthly' AND period_start >= '$since' ORDER BY period_start"), MYSQLI_ASSOC);
    $scores = array_values(array_filter(array_map(function ($r) { return $r['score'] !== null ? (float) $r['score'] : null; }, $reps), function ($v) { return $v !== null; }));
    $kpi = []; $att = []; $taskQ = [];
    foreach ($reps as $r) {
        $d = json_decode((string) $r['data'], true) ?: [];
        if (($d['score']['dims']['kpi']['state'] ?? '') === 'scored') { $kpi[] = (float) $d['score']['dims']['kpi']['score']; }
        if (($d['score']['dims']['attendance']['state'] ?? '') === 'scored') { $att[] = (float) $d['score']['dims']['attendance']['score']; }
        if (($d['score']['dims']['tasks']['state'] ?? '') === 'scored') { $taskQ[] = (float) $d['score']['dims']['tasks']['score']; }
    }
    $avg = function (array $v) { return $v ? round(array_sum($v) / count($v), 1) : null; };
    $skills = mysqli_fetch_all(mysqli_query($conn, "SELECT ps.status, s.name FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id WHERE ps.person_type = 'employee' AND ps.person_id = $uid AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven')"), MYSQLI_ASSOC);
    $proven = count(array_filter($skills, function ($s) { return $s['status'] === 'Workplace Proven'; }));
    $util = 0; $high = 0; $unvOk = 0;
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT skill_ids FROM sb_task_eval WHERE user_id = $uid AND outcome = 'Approved' AND created_at >= '$since'"), MYSQLI_ASSOC) as $e) { $util += count(sb_ids($e['skill_ids'])); }
        $high = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM tasks WHERE assigned_to = $uid AND priority = 'High' AND status = 'Approved' AND COALESCE(reviewed_at, created_at) >= '$since'"))[0];
        $unvOk = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_task_assign a JOIN sb_task_eval e ON e.task_id = a.task_id AND e.user_id = a.user_id WHERE a.user_id = $uid AND a.verified = 0 AND e.outcome = 'Approved' AND e.created_at >= '$since'"))[0];
    } catch (Throwable $e) { }
    $u = mysqli_fetch_assoc(mysqli_query($conn, "SELECT u.id, u.names, u.role, u.monthly_salary, u.created_at, d.name department FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = $uid"));
    $ev = ['months' => count($reps), 'avg_score' => $avg($scores), 'kpi' => $avg($kpi), 'attendance' => $avg($att), 'tasks' => $avg($taskQ), 'verified' => count($skills), 'proven' => $proven,
           'utilisation' => $util, 'high_tasks' => $high, 'stretch_ok' => $unvOk, 'salary' => (float) ($u['monthly_salary'] ?? 0), 'risk_months' => count(array_filter($scores, function ($v) { return $v < 50; }))];
    // Recommendation rules (transparent). Skills only count when they are used and the work is good.
    $rec = []; $why = [];
    $good = $ev['avg_score'] !== null && $ev['avg_score'] >= 80 && $ev['months'] >= 3;
    $solid = $ev['avg_score'] !== null && $ev['avg_score'] >= 70 && $ev['months'] >= 3;
    if ($ev['months'] < 3) { $rec[] = 'Not enough evidence yet'; $why[] = 'Fewer than 3 monthly reports in the last ' . $months . ' months.'; }
    if ($good && ($ev['proven'] >= 1 || $ev['utilisation'] >= 5) && ($ev['kpi'] === null || $ev['kpi'] >= 90)) { $rec[] = 'Consider salary review'; $why[] = 'Sustained high performance (' . $ev['avg_score'] . ') with skills actually used at work (' . $ev['utilisation'] . ' uses, ' . $ev['proven'] . ' proven).'; }
    if ($good && ($ev['high_tasks'] >= 3 || $ev['stretch_ok'] >= 2) && $ev['proven'] >= 2) { $rec[] = 'Consider promotion or additional responsibilities'; $why[] = $ev['high_tasks'] . ' high-priority task(s) approved, ' . $ev['stretch_ok'] . ' successful assignment(s) beyond verified skills, ' . $ev['proven'] . ' workplace-proven skills.'; }
    if ($solid && $ev['stretch_ok'] >= 1) { $rec[] = 'Special assignment'; $why[] = 'Succeeded in work outside verified skills (' . $ev['stretch_ok'] . ').'; }
    if ($solid && $ev['verified'] > 0 && $ev['utilisation'] === 0) { $rec[] = 'Use verified skills more'; $why[] = $ev['verified'] . ' verified skill(s) but none recorded in reviewed tasks: assign work that uses them.'; }
    if ($ev['avg_score'] !== null && $ev['avg_score'] < 65 && $ev['months'] >= 2) { $rec[] = 'Professional development'; $why[] = 'Average score ' . $ev['avg_score'] . ': training and a development plan.'; }
    if ($ev['risk_months'] >= 3) { $rec[] = 'Management review of performance'; $why[] = $ev['risk_months'] . ' months below 50. This is an indicator for review, not a decision.'; }
    if (!$rec) { $rec[] = 'No change recommended now'; $why[] = 'Performance is steady; keep monitoring.'; }
    return ['user' => $u, 'evidence' => $ev, 'recommendations' => $rec, 'why' => $why];
}