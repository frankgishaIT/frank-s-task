<?php
/**
 * NEW FILE: includes/sb_match.php — RM SKILLBANK phase 2: OPERATIONAL SKILL UTILISATION.
 *
 *  - Matching engine: ranks employees for a set of skills using verified skills, workplace-proven experience, proficiency level,
 *    current workload (open tasks), availability (approved leave today), task complexity (priority), previous task performance,
 *    and says whether supervision is needed. It RECOMMENDS; a person decides.
 *  - Tasks: required skills per task; an assignment outside verified skills is recorded as an "Unverified Assignment"
 *    (skill gap, assigning supervisor, reason, supervised execution); at review the supervisor records workplace evidence
 *    (quality, timeliness, accuracy, corrections, customer feedback, skills demonstrated, new capability). Evidence never
 *    verifies a skill by itself; a verifier may use it to mark a verified skill "Workplace Proven".
 *  - Customer Portal service requests: the requested service → its required skills → the Primary Recommended Assignee
 *    (internal only; customers never see names, scores or assessments).
 *  - External referrals / delegations / unavailable requests while an employee has matching verified skills →
 *    "Potential Missed Internal Opportunity": mandatory explanation, then supervisor review. Never an automatic conclusion.
 */
require_once __DIR__ . '/skillbank_helpers.php';

const SBM_SCHEMA = '1';
const SBM_STATUS_WEIGHT = ['Workplace Proven' => 1.0, 'Verified' => 0.85, 'Partially Verified' => 0.55, 'Needs Reassessment' => 0.5, 'Under Assessment' => 0.25, 'Declared' => 0.15, 'Not Verified' => 0.05, 'Expired' => 0.1];
const SBM_OPEN_TASK = ['Pending', 'Accepted', 'In Progress'];
const SBM_REFERRAL_REASONS = ['No available qualified employee', 'System or internet failure', 'Required equipment unavailable', 'Employee workload or scheduling conflict',
    'Required authorization unavailable', 'Customer documentation incomplete', 'Service requires an external professional or institution', 'Skill or process no longer applicable', 'Other reason'];
const SBM_REFERRAL_OUTCOMES = ['Valid External Referral', 'Internal Service Could Have Been Delivered', 'Opportunity Recovered', 'Pending Further Investigation', 'Other documented conclusion'];

function sbm_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    sb_ensure($conn);
    if (sb_setting($conn, 'match_schema') === SBM_SCHEMA) { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('sbm_ensure: ' . $e->getMessage()); } };
    $q('CREATE TABLE IF NOT EXISTS sb_task_skills (task_id INT(11) NOT NULL, skill_id INT(11) NOT NULL, PRIMARY KEY (task_id, skill_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_task_assign (id INT(11) NOT NULL AUTO_INCREMENT, task_id INT(11) NOT NULL, user_id INT(11) NOT NULL, verified TINYINT(1) NOT NULL DEFAULT 1,
        gap TEXT NULL, reason TEXT NULL, supervised TINYINT(1) NOT NULL DEFAULT 0, assigned_by INT(11) NULL, score DECIMAL(5,1) NULL, source VARCHAR(40) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY task (task_id), KEY u (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_task_eval (id INT(11) NOT NULL AUTO_INCREMENT, task_id INT(11) NOT NULL, user_id INT(11) NOT NULL, outcome VARCHAR(10) NOT NULL,
        quality TINYINT(1) NULL, timeliness TINYINT(1) NULL, accuracy TINYINT(1) NULL, corrections INT(11) NULL, customer_feedback TEXT NULL, notes TEXT NULL,
        skill_ids VARCHAR(300) NULL, new_capability VARCHAR(300) NULL, evaluated_by INT(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY task (task_id), KEY u (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_request_match (request_id INT(11) NOT NULL, product_id INT(11) NULL, primary_user_id INT(11) NULL, candidates TEXT NULL,
        matched_at DATETIME NULL, matched_by INT(11) NULL, PRIMARY KEY (request_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_referrals (id INT(11) NOT NULL AUTO_INCREMENT, kind VARCHAR(12) NOT NULL, ref_id INT(11) NULL, product_id INT(11) NULL, service_text VARCHAR(200) NULL,
        customer_id INT(11) NULL, customer_name VARCHAR(150) NULL, revenue DECIMAL(14,2) NULL, user_id INT(11) NULL, category VARCHAR(80) NOT NULL, explanation TEXT NOT NULL,
        limitations TEXT NULL, snapshot TEXT NULL, status VARCHAR(30) NOT NULL DEFAULT \'Awaiting review\', outcome VARCHAR(60) NULL, review_note TEXT NULL, evidence_ref VARCHAR(40) NULL,
        reviewed_by INT(11) NULL, reviewed_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY k (kind, ref_id), KEY st (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    sb_setting_set($conn, 'match_schema', SBM_SCHEMA);
}

/** Skills linked to an RM Offering (sb_skills.product_ids). */
function sbm_product_skills(mysqli $conn, int $productId): array
{
    if ($productId <= 0) { return []; }
    $out = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, product_ids FROM sb_skills WHERE is_active = 1 AND product_ids IS NOT NULL AND product_ids <> \'\''), MYSQLI_ASSOC) as $s) {
        if (in_array($productId, sb_ids($s['product_ids']), true)) { $out[] = (int) $s['id']; }
    }
    return $out;
}

function sbm_workload(mysqli $conn): array
{
    static $w = null;
    if ($w !== null) { return $w; }
    $w = [];
    try {
        $today = date('Y-m-d');
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT assigned_to u, COUNT(*) n, SUM(CASE WHEN due_date IS NOT NULL AND due_date < '$today' THEN 1 ELSE 0 END) late FROM tasks
            WHERE assigned_to IS NOT NULL AND status IN ('" . implode("','", SBM_OPEN_TASK) . "') GROUP BY assigned_to"), MYSQLI_ASSOC) as $r) { $w[(int) $r['u']] = ['open' => (int) $r['n'], 'late' => (int) $r['late']]; }
    } catch (Throwable $e) { }
    return $w;
}

function sbm_on_leave(mysqli $conn): array
{
    static $l = null;
    if ($l !== null) { return $l; }
    $l = [];
    try {
        $today = date('Y-m-d');
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT user_id, end_date FROM leave_requests WHERE status = 'Approved' AND start_date <= '$today' AND end_date >= '$today'"), MYSQLI_ASSOC) as $r) { $l[(int) $r['user_id']] = $r['end_date']; }
    } catch (Throwable $e) { }
    return $l;
}

function sbm_performance(mysqli $conn): array
{
    static $p = null;
    if ($p !== null) { return $p; }
    $p = [];
    try {
        $since = date('Y-m-d', strtotime('-180 days'));
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT assigned_to u, AVG(performance_score) avg_s, COUNT(*) n FROM tasks WHERE status = 'Approved' AND performance_score IS NOT NULL
            AND assigned_to IS NOT NULL AND (reviewed_at IS NULL OR reviewed_at >= '$since') GROUP BY assigned_to"), MYSQLI_ASSOC) as $r) { $p[(int) $r['u']] = ['avg' => (float) $r['avg_s'], 'n' => (int) $r['n']]; }
    } catch (Throwable $e) { }
    return $p;
}

/** Successful workplace evidence per user and skill (approved tasks where the supervisor recorded the skill as demonstrated). */
function sbm_experience(mysqli $conn, array $skillIds): array
{
    $x = [];
    if (!$skillIds) { return $x; }
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT user_id, skill_ids FROM sb_task_eval WHERE outcome = 'Approved' AND skill_ids IS NOT NULL AND skill_ids <> ''"), MYSQLI_ASSOC) as $r) {
        foreach (array_intersect(sb_ids($r['skill_ids']), $skillIds) as $sid) { $x[(int) $r['user_id']][$sid] = ($x[(int) $r['user_id']][$sid] ?? 0) + 1; }
    }
    return $x;
}

/**
 * Rank employees for the skills. $priority: Low / Medium / High (High = complex: below-required or unverified skills need supervision).
 * Returns rows sorted by score: user, name, score (0-100), verified (all skills confirmed at or above the required level), gaps[],
 * skills[] (per skill: name, status, level, required), open, late, on_leave, perf, experience, supervision, why (explanation).
 */
function sbm_rank(mysqli $conn, array $skillIds, string $priority = 'Medium', ?array $onlyUsers = null): array
{
    sbm_ensure($conn);
    $skillIds = array_values(array_unique(array_filter(array_map('intval', $skillIds))));
    if (!$skillIds) { return []; }
    $skills = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name, required_level FROM sb_skills WHERE id IN (' . implode(',', $skillIds) . ')'), MYSQLI_ASSOC) as $s) { $skills[(int) $s['id']] = $s; }
    $held = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT person_id, skill_id, status, declared_level, verified_level FROM sb_person_skills WHERE person_type = 'employee' AND skill_id IN (" . implode(',', array_keys($skills)) . ')'), MYSQLI_ASSOC) as $r) {
        $held[(int) $r['person_id']][(int) $r['skill_id']] = $r;
    }
    $users = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names, role, department_id FROM users WHERE is_active = 1' . ($onlyUsers ? ' AND id IN (' . implode(',', array_map('intval', $onlyUsers)) . ')' : '')), MYSQLI_ASSOC);
    $work = sbm_workload($conn); $leave = sbm_on_leave($conn); $perf = sbm_performance($conn); $exp = sbm_experience($conn, array_keys($skills));
    $out = [];
    foreach ($users as $u) {
        $uid = (int) $u['id'];
        if (!isset($held[$uid]) && !$onlyUsers) { continue; } // nobody without any of the skills is "recommended"
        $fit = 0.0; $detail = []; $gaps = []; $allOk = true; $expN = 0;
        foreach ($skills as $sid => $s) {
            $h = $held[$uid][$sid] ?? null;
            $req = (int) $s['required_level'];
            if (!$h) { $detail[] = ['name' => $s['name'], 'status' => 'Not on profile', 'level' => null, 'required' => $req]; $gaps[] = $s['name'] . ': not on profile'; $allOk = false; continue; }
            $confirmed = in_array($h['status'], SB_CONFIRMED, true);
            $lvl = $confirmed ? (int) $h['verified_level'] : (int) $h['declared_level'];
            $lf = $req > 0 ? min(1.0, ($confirmed ? $lvl : $lvl * 0.7) / $req) : 1.0;
            $fit += (SBM_STATUS_WEIGHT[$h['status']] ?? 0) * $lf;
            $detail[] = ['name' => $s['name'], 'status' => $h['status'], 'level' => $lvl ?: null, 'required' => $req];
            if (!$confirmed) { $gaps[] = $s['name'] . ': ' . $h['status']; $allOk = false; }
            elseif ($lvl < $req) { $gaps[] = $s['name'] . ': ' . (SB_LEVELS[$lvl] ?? '?') . ' (needs ' . SB_LEVELS[$req] . ')'; $allOk = false; }
            $expN += $exp[$uid][$sid] ?? 0;
        }
        $fit /= count($skills);
        $open = $work[$uid]['open'] ?? 0; $late = $work[$uid]['late'] ?? 0;
        $pf = $perf[$uid] ?? null;
        $score = 55 * $fit + 15 * min(1, $expN / 5) + 10 * ($pf ? $pf['avg'] / 100 : 0.6) + 15 * max(0, 1 - $open / 8) + 5 * ($late ? 0 : 1);
        $onLeave = isset($leave[$uid]);
        if ($onLeave) { $score *= 0.3; }
        $supervision = !$allOk || ($priority === 'High' && $expN === 0);
        $why = [];
        $why[] = $allOk ? 'all required skills verified at the required level' : 'gaps: ' . implode('; ', $gaps);
        if ($expN) { $why[] = $expN . ' successful task(s) using these skills'; }
        $why[] = $open . ' open task(s)' . ($late ? ', ' . $late . ' overdue' : '');
        $why[] = $pf ? 'average task score ' . round($pf['avg']) . ' (' . $pf['n'] . ')' : 'no reviewed tasks yet';
        if ($onLeave) { $why[] = 'ON LEAVE until ' . date('d M', strtotime($leave[$uid])); }
        if ($supervision) { $why[] = 'supervision recommended'; }
        $out[] = ['user' => $uid, 'name' => $u['names'], 'role' => $u['role'], 'score' => round($score, 1), 'verified' => $allOk, 'gaps' => $gaps, 'skills' => $detail, 'open' => $open, 'late' => $late,
                  'on_leave' => $onLeave, 'perf' => $pf, 'experience' => $expN, 'supervision' => $supervision, 'why' => implode(' · ', $why)];
    }
    usort($out, function ($a, $b) { return [$b['verified'] && !$b['on_leave'], $b['score']] <=> [$a['verified'] && !$a['on_leave'], $a['score']]; });
    return $out;
}

/** Recommendations as compact HTML (used in Tasks, portal requests, referral review). $pickJs: JS called with the user id, or ''. */
function sbm_rank_html(array $rows, string $pickJs = '', int $limit = 6, bool $markPrimary = false): string
{
    if (!$rows) { return '<div class="small text-muted">Nobody has these skills on their SkillBank profile yet.</div>'; }
    $h = '<div class="sbm-list">';
    foreach (array_slice($rows, 0, $limit) as $i => $r) {
        $primary = $markPrimary && $i === 0 && $r['verified'] && !$r['on_leave'];
        $h .= '<div class="d-flex justify-content-between align-items-start gap-2 py-1 border-bottom"><div class="min-w-0"><div class="small fw-semibold">' . sb_e($r['name'])
            . ($primary ? ' <span class="badge" style="background:#0A6B43">Primary Recommended Assignee</span>' : '')
            . ($r['verified'] ? ' <span class="badge" style="background:#E7F7EF;color:#0A6B43">verified</span>' : ' <span class="badge" style="background:#FFF4D6;color:#6B4E00">unverified</span>')
            . ($r['on_leave'] ? ' <span class="badge bg-secondary">on leave</span>' : '') . '</div>'
            . '<div class="text-muted" style="font-size:11.5px">' . sb_e($r['why']) . '</div></div>'
            . '<div class="text-end text-nowrap"><div class="fw-bold" style="color:#0B1A8C">' . number_format($r['score'], 0) . '</div>'
            . ($pickJs !== '' ? '<button type="button" class="btn btn-outline-primary btn-sm py-0" style="font-size:11px" onclick="' . sb_e($pickJs) . '(' . (int) $r['user'] . ')">Assign</button>' : '') . '</div></div>';
    }
    return $h . '</div><div class="text-muted mt-1" style="font-size:11px">Score /100: skills fit 55 · proven experience 15 · task performance 10 · workload 15 · no overdue work 5; on leave ×0.3. SkillBank recommends — you decide.</div>';
}

/** Is this user verified for all the skills? [bool, gap text] */
function sbm_check_user(mysqli $conn, int $userId, array $skillIds, string $priority = 'Medium'): array
{
    $r = sbm_rank($conn, $skillIds, $priority, [$userId]);
    if (!$r) { return [true, '', null]; }
    return [$r[0]['verified'], implode('; ', $r[0]['gaps']), $r[0]];
}

/** Save a task's skills and the assignment record (verified or Unverified Assignment). */
function sbm_task_saved(mysqli $conn, int $taskId, array $skillIds, ?int $userId, string $reason, bool $supervised, ?int $actor, string $priority = 'Medium', ?string $source = null): void
{
    sbm_ensure($conn);
    $skillIds = array_values(array_unique(array_filter(array_map('intval', $skillIds))));
    mysqli_query($conn, 'DELETE FROM sb_task_skills WHERE task_id = ' . $taskId);
    foreach ($skillIds as $sid) { mysqli_query($conn, "INSERT INTO sb_task_skills (task_id, skill_id) VALUES ($taskId, $sid)"); }
    if (!$userId || !$skillIds) { return; }
    [$ok, $gap, $row] = sbm_check_user($conn, $userId, $skillIds, $priority);
    $v = $ok ? 1 : 0; $sup = $supervised ? 1 : 0; $score = $row ? (float) $row['score'] : null;
    $s = mysqli_prepare($conn, 'INSERT INTO sb_task_assign (task_id, user_id, verified, gap, reason, supervised, assigned_by, score, source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $g = $gap ?: null; $rs = $reason !== '' ? $reason : null;
    mysqli_stmt_bind_param($s, 'iiissiids', $taskId, $userId, $v, $g, $rs, $sup, $actor, $score, $source); mysqli_stmt_execute($s);
    if (!$ok) { sb_log($conn, $actor, 'employee', $userId, null, 'Unverified Assignment (task #' . $taskId . ')', 'Gap: ' . $gap . ' · reason: ' . $reason . ($supervised ? ' · supervised execution' : '')); }
}

function sbm_task_info(mysqli $conn, int $taskId): array
{
    sbm_ensure($conn);
    $skills = mysqli_fetch_all(mysqli_query($conn, "SELECT s.id, s.name, s.required_level FROM sb_task_skills t JOIN sb_skills s ON s.id = t.skill_id WHERE t.task_id = $taskId ORDER BY s.name"), MYSQLI_ASSOC);
    $assign = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sb_task_assign WHERE task_id = $taskId ORDER BY id DESC LIMIT 1")) ?: null;
    $eval = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sb_task_eval WHERE task_id = $taskId ORDER BY id DESC LIMIT 1")) ?: null;
    return ['skills' => $skills, 'assign' => $assign, 'eval' => $eval];
}

/** Supervisor's workplace evidence at review. Never changes a skill status. */
function sbm_task_eval(mysqli $conn, int $taskId, int $userId, string $outcome, array $in, ?int $actor): void
{
    sbm_ensure($conn);
    $r = function (string $k) use ($in): ?int { $v = (int) ($in[$k] ?? 0); return $v >= 1 && $v <= 5 ? $v : null; };
    $q = $r('ev_quality'); $t = $r('ev_timeliness'); $a = $r('ev_accuracy');
    $corr = ($in['ev_corrections'] ?? '') === '' ? null : max(0, (int) $in['ev_corrections']);
    $fb = mb_substr(trim((string) ($in['ev_feedback'] ?? '')), 0, 1000) ?: null;
    $notes = mb_substr(trim((string) ($in['ev_notes'] ?? '')), 0, 1000) ?: null;
    $task = array_map('intval', array_column(sbm_task_info($conn, $taskId)['skills'], 'id'));
    $dem = implode(',', array_intersect(array_map('intval', (array) ($in['ev_skills'] ?? [])), $task)) ?: null;
    $new = mb_substr(trim((string) ($in['ev_new'] ?? '')), 0, 300) ?: null;
    if ($q === null && $t === null && $a === null && $corr === null && !$fb && !$notes && !$dem && !$new && !$task) { return; } // nothing recorded and no skills on the task
    $s = mysqli_prepare($conn, 'INSERT INTO sb_task_eval (task_id, user_id, outcome, quality, timeliness, accuracy, corrections, customer_feedback, notes, skill_ids, new_capability, evaluated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iisiiiissssi', $taskId, $userId, $outcome, $q, $t, $a, $corr, $fb, $notes, $dem, $new, $actor); mysqli_stmt_execute($s);
    $names = $dem ? implode(', ', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT name FROM sb_skills WHERE id IN ($dem)"), MYSQLI_ASSOC), 'name')) : '';
    sb_log($conn, $actor, 'employee', $userId, null, 'Workplace evidence (task #' . $taskId . ', ' . strtolower($outcome) . ')',
        trim(($q ? 'quality ' . $q . '/5 ' : '') . ($t ? 'timeliness ' . $t . '/5 ' : '') . ($a ? 'accuracy ' . $a . '/5 ' : '') . ($corr !== null ? $corr . ' correction(s) ' : '') . ($names ? '· demonstrated: ' . $names . ' ' : '') . ($new ? '· new capability: ' . $new : '')));
}

/** Review fields for tasks/review.php (workplace competency). */
function sbm_review_fields(mysqli $conn, int $taskId): string
{
    $info = sbm_task_info($conn, $taskId);
    $sel = function (string $n) { $o = '<select name="' . $n . '" class="form-select form-select-sm"><option value="">—</option>'; foreach ([5 => '5 excellent', 4 => '4 good', 3 => '3 acceptable', 2 => '2 weak', 1 => '1 poor'] as $k => $l) { $o .= '<option value="' . $k . '">' . $l . '</option>'; } return $o . '</select>'; };
    $h = '<div class="border rounded p-2 mb-3" style="background:#F8FAFF"><div class="small fw-semibold mb-1" style="color:#0B1A8C"><i class="bi bi-patch-check"></i> Workplace evidence (RM SkillBank)</div>';
    if ($info['assign'] && !(int) $info['assign']['verified']) { $h .= '<div class="small mb-1" style="color:#8A4B00">Unverified Assignment — gap: ' . sb_e($info['assign']['gap']) . ($info['assign']['reason'] ? ' · reason: ' . sb_e($info['assign']['reason']) : '') . '. Your evaluation is the outcome of this assignment.</div>'; }
    $h .= '<div class="row g-2"><div class="col-4"><label class="small text-muted">Quality</label>' . $sel('ev_quality') . '</div><div class="col-4"><label class="small text-muted">Timeliness</label>' . $sel('ev_timeliness') . '</div>'
        . '<div class="col-4"><label class="small text-muted">Accuracy</label>' . $sel('ev_accuracy') . '</div><div class="col-4"><label class="small text-muted">Corrections needed</label><input type="number" min="0" max="99" name="ev_corrections" class="form-control form-control-sm"></div>'
        . '<div class="col-8"><label class="small text-muted">Customer feedback (if any)</label><input name="ev_feedback" maxlength="1000" class="form-control form-control-sm"></div>';
    if ($info['skills']) {
        $h .= '<div class="col-12"><label class="small text-muted">Skills demonstrated successfully in this task</label><div class="d-flex flex-wrap gap-2">';
        foreach ($info['skills'] as $s) { $h .= '<label class="small"><input type="checkbox" name="ev_skills[]" value="' . (int) $s['id'] . '"> ' . sb_e($s['name']) . '</label>'; }
        $h .= '</div></div>';
    }
    $h .= '<div class="col-12"><label class="small text-muted">New capability shown (not yet on the profile)</label><input name="ev_new" maxlength="300" class="form-control form-control-sm"></div>'
        . '<div class="col-12"><label class="small text-muted">Supervisor evaluation</label><input name="ev_notes" maxlength="1000" class="form-control form-control-sm"></div></div>'
        . '<div class="text-muted mt-1" style="font-size:11px">Evidence of work performance — it does not verify skills by itself.</div></div>';
    return $h;
}

/** Task skills block for task create / edit (with live recommendations). */
function sbm_task_form_block(mysqli $conn, array $selected, string $assignSelectName = 'assigned_to', ?array $state = null): string
{
    $opts = sb_skill_options($conn);
    if (!$opts) { return ''; }
    $h = '<div class="mb-3"><label class="form-label small fw-semibold text-muted">Required skills (RM SkillBank, optional)</label><select name="skill_ids[]" id="sbmSkills" class="form-select rm-input" multiple size="4" style="height:auto">';
    foreach ($opts as $cat => $list) { $h .= '<optgroup label="' . sb_e($cat) . '">'; foreach ($list as $s) { $h .= '<option value="' . (int) $s['id'] . '"' . (in_array((int) $s['id'], $selected, true) ? ' selected' : '') . '>' . sb_e($s['name']) . '</option>'; } $h .= '</optgroup>'; }
    $h .= '</select><div class="form-text">Ctrl / Cmd for several. SkillBank then suggests suitable employees.</div><div id="sbmRec" class="mt-2"></div></div>';
    $need = $state['need_reason'] ?? false;
    $h .= '<div id="sbmUnv" class="mb-3 p-2 rounded" style="background:#FFF8E6;' . ($need ? '' : 'display:none') . '"><div class="small fw-semibold" style="color:#8A4B00">Unverified Assignment</div>'
        . '<div class="small" id="sbmGap" style="color:#8A4B00">' . sb_e($state['gap'] ?? '') . '</div>'
        . '<label class="small text-muted mt-1">Reason for assigning this person *</label><input name="sbm_reason" class="form-control form-control-sm" maxlength="500" value="' . sb_e($state['reason'] ?? '') . '">'
        . '<label class="small mt-1"><input type="checkbox" name="sbm_supervised" value="1"' . (!empty($state['supervised']) ? ' checked' : '') . '> Supervised execution</label>'
        . '<div class="text-muted" style="font-size:11px">Allowed; it is recorded with the skill gap and you as the assigning supervisor. Success later counts as work evidence, never as verification.</div></div>';
    $h .= '<script>(function(){var sk=document.getElementById("sbmSkills"),as=document.querySelector("[name=' . $assignSelectName . ']"),pr=document.querySelector("[name=priority]"),box=document.getElementById("sbmRec"),unv=document.getElementById("sbmUnv"),gap=document.getElementById("sbmGap"),ver={};'
        . 'function ids(){return Array.from(sk.selectedOptions).map(function(o){return o.value;});}'
        . 'function chk(){var u=as?as.value:"";if(!u||!ids().length){unv.style.display="none";return;}if(ver[u]){unv.style.display=ver[u].ok?"none":"";gap.textContent=ver[u].ok?"":"Skill gap: "+ver[u].gap;}else{fetch("../skillbank/match.php?skills="+ids().join(",")+"&user="+u+"&priority="+(pr?pr.value:"")).then(function(r){return r.json();}).then(function(d){ver[u]=d.check;chk();});}}'
        . 'function load(){ver={};if(!ids().length){box.innerHTML="";chk();return;}fetch("../skillbank/match.php?skills="+ids().join(",")+"&priority="+(pr?pr.value:"")).then(function(r){return r.json();}).then(function(d){box.innerHTML=d.html;d.rows.forEach(function(x){ver[x.user]={ok:x.verified,gap:x.gaps.join("; ")};});chk();});}'
        . 'window.sbmPick=function(u){if(as){as.value=u;as.dispatchEvent(new Event("change"));}chk();};sk.addEventListener("change",load);if(as)as.addEventListener("change",chk);if(pr)pr.addEventListener("change",load);load();})();</script>';
    return $h;
}

/** Server-side check for task create / edit. Returns [errorOrNull, state for the form]. */
function sbm_task_validate(mysqli $conn, array $skillIds, ?int $userId, string $priority): array
{
    $reason = mb_substr(trim((string) ($_POST['sbm_reason'] ?? '')), 0, 500);
    $state = ['reason' => $reason, 'supervised' => !empty($_POST['sbm_supervised']), 'need_reason' => false, 'gap' => ''];
    if (!$userId || !$skillIds) { return [null, $state]; }
    [$ok, $gap] = sbm_check_user($conn, $userId, $skillIds, $priority);
    if ($ok) { return [null, $state]; }
    $state['need_reason'] = true; $state['gap'] = 'Skill gap: ' . $gap;
    if ($reason === '') { return ['This is an Unverified Assignment (' . $gap . '). Give the reason for assigning this person, or choose a verified employee.', $state]; }
    return [null, $state];
}

/* ---------- Customer Portal service requests ---------- */

/** Match a portal request to employees (by the requested RM Offering). Notifies the Primary Recommended Assignee. */
function sbm_route_request(mysqli $conn, int $requestId, int $productId, ?int $actor = null): ?array
{
    sbm_ensure($conn);
    $skills = sbm_product_skills($conn, $productId);
    $rows = $skills ? sbm_rank($conn, $skills, 'Medium') : [];
    $primary = null;
    foreach ($rows as $r) { if ($r['verified'] && !$r['on_leave']) { $primary = $r; break; } }
    $cand = json_encode(array_map(function ($r) { return ['user' => $r['user'], 'score' => $r['score'], 'verified' => $r['verified'], 'on_leave' => $r['on_leave'], 'why' => $r['why']]; }, array_slice($rows, 0, 8)), JSON_UNESCAPED_UNICODE);
    $now = date('Y-m-d H:i:s'); $pu = $primary ? (int) $primary['user'] : null; $pid = $productId ?: null;
    $s = mysqli_prepare($conn, 'INSERT INTO sb_request_match (request_id, product_id, primary_user_id, candidates, matched_at, matched_by) VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE product_id = VALUES(product_id), primary_user_id = VALUES(primary_user_id), candidates = VALUES(candidates), matched_at = VALUES(matched_at), matched_by = VALUES(matched_by)');
    mysqli_stmt_bind_param($s, 'iiissi', $requestId, $pid, $pu, $cand, $now, $actor); mysqli_stmt_execute($s);
    if ($primary) {
        require_once __DIR__ . '/notification_helper.php';
        try { notifyUser($conn, $pu, 'Customer service request for you', 'You are the Primary Recommended Assignee for customer request CR-' . str_pad((string) $requestId, 6, '0', STR_PAD_LEFT) . '. Open Customer Portal → Requests.'); } catch (Throwable $e) { }
        sb_log($conn, $actor, 'employee', $pu, null, 'Primary Recommended Assignee', 'Customer request CR-' . str_pad((string) $requestId, 6, '0', STR_PAD_LEFT) . ' · score ' . $primary['score']);
    }
    return $primary;
}

/** Internal panel on the staff request page: requested service, Primary Recommended Assignee, others, tasks created from it. */
function sbm_request_panel(mysqli $conn, array $req, string $csrfField): string
{
    sbm_ensure($conn);
    $rid = (int) $req['id'];
    $m = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sb_request_match WHERE request_id = $rid")) ?: null;
    $tasks = mysqli_fetch_all(mysqli_query($conn, "SELECT a.task_id, a.user_id, a.verified, u.names, t.status FROM sb_task_assign a JOIN users u ON u.id = a.user_id LEFT JOIN tasks t ON t.id = a.task_id
        WHERE a.source = 'portal_request:$rid' ORDER BY a.id DESC"), MYSQLI_ASSOC);
    if (!$m && $req['type'] !== 'Service request' && !$tasks) { return ''; }
    $svcs = mysqli_fetch_all(mysqli_query($conn, "SELECT id, product_name FROM products WHERE is_active = 1 AND item_type = 'Service' ORDER BY product_name"), MYSQLI_ASSOC);
    $h = '<div class="card border-0 shadow-sm mb-3" style="border-left:3px solid #0A6B43 !important"><div class="card-body py-2"><div class="d-flex justify-content-between flex-wrap gap-2"><div class="fw-semibold small" style="color:#0B1A8C"><i class="bi bi-patch-check"></i> Service matching — RM SkillBank <span class="text-muted fw-normal">(internal: the customer sees only the service and its progress)</span></div></div>';
    $svcName = '';
    foreach ($svcs as $sv) { if ($m && (int) $sv['id'] === (int) $m['product_id']) { $svcName = $sv['product_name']; } }
    $h .= '<form method="post" action="../skillbank/action.php" class="d-flex gap-1 align-items-center my-1">' . $csrfField . '<input type="hidden" name="do" value="route_request"><input type="hidden" name="request" value="' . $rid . '">'
        . '<select name="product_id" class="form-select form-select-sm" style="max-width:320px"><option value="">Requested service…</option>';
    foreach ($svcs as $sv) { $h .= '<option value="' . (int) $sv['id'] . '"' . ($m && (int) $sv['id'] === (int) $m['product_id'] ? ' selected' : '') . '>' . sb_e($sv['product_name']) . '</option>'; }
    $h .= '</select><button class="btn btn-outline-primary btn-sm">' . ($m ? 'Match again' : 'Match') . '</button></form>';
    if ($m) {
        $skills = sbm_product_skills($conn, (int) $m['product_id']);
        if (!$skills) { $h .= '<div class="small text-muted">No SkillBank skill is linked to "' . sb_e($svcName) . '" yet (Skills taxonomy → RM Offerings).</div>'; }
        else {
            $rows = sbm_rank($conn, $skills, 'Medium');
            $h .= sbm_rank_html($rows, '', 5, true);
            $first = $rows[0] ?? null;
            $assign = $m['primary_user_id'] ? (int) $m['primary_user_id'] : ($first ? (int) $first['user'] : 0);
            $q = http_build_query(['title' => $svcName . ' — ' . 'CR-' . str_pad((string) $rid, 6, '0', STR_PAD_LEFT) . ' ' . $req['subject'], 'description' => 'Customer request CR-' . str_pad((string) $rid, 6, '0', STR_PAD_LEFT) . ' (' . ($req['name'] ?? '') . '): ' . $req['subject'],
                'skills' => implode(',', $skills), 'assign' => $assign, 'source' => 'portal_request:' . $rid]);
            $h .= '<div class="mt-1"><a class="btn btn-primary btn-sm py-0" href="../tasks/create.php?' . sb_e($q) . '">Create a task for this request</a> <span class="small text-muted">' . ($m['primary_user_id'] ? 'Primary Recommended Assignee pre-selected; ' : '') . 'you choose the final assignee.</span></div>';
        }
    }
    foreach ($tasks as $t) { $h .= '<div class="small mt-1">Task <a href="../tasks/view.php?id=' . (int) $t['task_id'] . '">#' . (int) $t['task_id'] . '</a> → ' . sb_e($t['names']) . ' (' . sb_e($t['status'] ?? '') . ')' . ((int) $t['verified'] ? '' : ' · <span style="color:#8A4B00">Unverified Assignment</span>') . '</div>'; }
    return $h . '</div></div>';
}

/* ---------- External referrals / delegations / unavailable requests ---------- */

/** Active employees with CONFIRMED skills for the offering, with workload / availability at this moment. */
function sbm_internal_capable(mysqli $conn, int $productId): array
{
    sbm_ensure($conn);
    $skills = sbm_product_skills($conn, $productId);
    if (!$skills) { return []; }
    return array_values(array_filter(sbm_rank($conn, $skills, 'Medium'), function ($r) {
        foreach ($r['skills'] as $s) { if (in_array($s['status'], SB_CONFIRMED, true)) { return true; } }
        return false;
    }));
}

/** The mandatory explanation block shown before an external referral / delegation / unavailable request is completed. */
function sbm_referral_block(array $capable, array $post = []): string
{
    if (!$capable) { return ''; }
    $h = '<div class="p-2 mb-3 rounded" style="background:#FFF4E5;border:1px solid #F5C451"><div class="fw-semibold small" style="color:#8A4B00"><i class="bi bi-exclamation-triangle"></i> Potential Missed Internal Opportunity</div>'
        . '<div class="small mb-1">RM SkillBank shows employees with verified skills for this service. This is <b>not</b> a conclusion about anyone: explain why it goes outside, and a supervisor reviews it.</div><ul class="small mb-1">';
    foreach (array_slice($capable, 0, 5) as $r) {
        $st = implode(', ', array_map(function ($s) { return $s['name'] . ' ' . $s['status']; }, array_filter($r['skills'], function ($s) { return in_array($s['status'], SB_CONFIRMED, true); })));
        $h .= '<li>' . sb_e($r['name']) . ' — ' . sb_e($st) . ' · ' . (int) $r['open'] . ' open task(s)' . ($r['on_leave'] ? ' · on leave' : '') . '</li>';
    }
    $h .= '</ul><div class="row g-2"><div class="col-md-5"><select name="sbm_ref_category" class="form-select form-select-sm" required><option value="">Explanation category *</option>';
    foreach (SBM_REFERRAL_REASONS as $r) { $h .= '<option' . (($post['sbm_ref_category'] ?? '') === $r ? ' selected' : '') . '>' . sb_e($r) . '</option>'; }
    $h .= '</select></div><div class="col-md-7"><input name="sbm_ref_explanation" class="form-control form-control-sm" maxlength="1500" required placeholder="Explanation * (what happened, why no internal employee)" value="' . sb_e($post['sbm_ref_explanation'] ?? '') . '"></div>'
        . '<div class="col-12"><input name="sbm_ref_limitations" class="form-control form-control-sm" maxlength="500" placeholder="System or operational limitations at that moment (optional)" value="' . sb_e($post['sbm_ref_limitations'] ?? '') . '"></div></div></div>';
    return $h;
}

/** Validate the explanation. Returns an error message or null. */
function sbm_referral_error(array $capable, array $post): ?string
{
    if (!$capable) { return null; }
    $cat = (string) ($post['sbm_ref_category'] ?? ''); $ex = trim((string) ($post['sbm_ref_explanation'] ?? ''));
    if (!in_array($cat, SBM_REFERRAL_REASONS, true)) { return 'Potential Missed Internal Opportunity: choose the explanation category before completing.'; }
    if (mb_strlen($ex) < 10) { return 'Potential Missed Internal Opportunity: write the explanation (at least a short sentence).'; }
    return null;
}

/** Record the case and notify the reviewing supervisors. */
function sbm_referral_record(mysqli $conn, string $kind, ?int $refId, int $productId, ?string $serviceText, ?int $customerId, ?string $customerName, ?float $revenue, int $userId, array $capable, array $post): int
{
    sbm_ensure($conn);
    $cat = (string) $post['sbm_ref_category']; $ex = mb_substr(trim((string) $post['sbm_ref_explanation']), 0, 1500);
    $lim = mb_substr(trim((string) ($post['sbm_ref_limitations'] ?? '')), 0, 500) ?: null;
    $snap = json_encode(['at' => date('Y-m-d H:i:s'), 'employees' => array_map(function ($r) { return ['user' => $r['user'], 'name' => $r['name'], 'skills' => $r['skills'], 'open' => $r['open'], 'late' => $r['late'], 'on_leave' => $r['on_leave'], 'score' => $r['score']]; }, array_slice($capable, 0, 10))], JSON_UNESCAPED_UNICODE);
    $pid = $productId ?: null;
    $s = mysqli_prepare($conn, 'INSERT INTO sb_referrals (kind, ref_id, product_id, service_text, customer_id, customer_name, revenue, user_id, category, explanation, limitations, snapshot) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'siisisdissss', $kind, $refId, $pid, $serviceText, $customerId, $customerName, $revenue, $userId, $cat, $ex, $lim, $snap); mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    if (!$capable) { sb_log($conn, $userId, 'employee', $userId, null, 'External referral #' . $id, $kind . ' · ' . ($serviceText ?? '') . ' · ' . $cat . ' — ' . $ex); return $id; }
    sb_log($conn, $userId, 'employee', $userId, null, 'Potential Missed Internal Opportunity #' . $id, $kind . ' · ' . ($serviceText ?? '') . ' · ' . $cat . ' — ' . $ex);
    require_once __DIR__ . '/notification_helper.php';
    foreach (sbm_reviewers($conn, $userId) as $rid) {
        try { notifyUser($conn, $rid, 'Referral to review (SkillBank)', sb_person_name($conn, 'employee', $userId) . ' — ' . ($serviceText ?? 'service') . ': ' . $cat . '. RM SkillBank → Referral reviews.'); } catch (Throwable $e) { }
    }
    return $id;
}

function sbm_status_pill(string $s): string
{
    $c = ['Awaiting review' => '#FFF4D6;color:#6B4E00', 'Pending Further Investigation' => '#FFE8CC;color:#8A4B00', 'Valid External Referral' => '#E7F7EF;color:#0A6B43',
          'Internal Service Could Have Been Delivered' => '#FDECEC;color:#9B1C1C', 'Opportunity Recovered' => '#0A6B43;color:#fff', 'Other documented conclusion' => '#EEF3FF;color:#1E2FE0'][$s] ?? '#F1F2F6;color:#5B6275';
    return '<span class="sb-pill" style="background:' . $c . '">' . sb_e($s) . '</span>';
}

/** Supervisors who review: Managers of the employee's department, else Admins; never the employee. */
function sbm_reviewers(mysqli $conn, int $userId): array
{
    $dep = (int) (mysqli_fetch_row(mysqli_query($conn, 'SELECT department_id FROM users WHERE id = ' . $userId))[0] ?? 0);
    $ids = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Manager' AND department_id = $dep AND id <> $userId"), MYSQLI_ASSOC), 'id'));
    if (!$ids) { $ids = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Admin' AND id <> $userId"), MYSQLI_ASSOC), 'id')); }
    return $ids;
}