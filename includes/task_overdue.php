<?php
/**
 * NEW FILE: includes/task_overdue.php — OVERDUE TASKS AND ACCOUNTABILITY.
 * When a task passes its due date without being submitted, a missed-deadline record is created (one per deadline), the
 * employee and their supervisor are notified, and the system recommends an action (return with a revised deadline,
 * reassign, or escalate). The employee may explain the delay (reason + evidence). A supervisor classifies it:
 *   justified (justified delay, caused by the customer, system/technical, lack of resources, other approved reason)
 *   → no negative effect on the performance report;
 *   unjustified (negligence / poor time management) → counted as a missed deadline in the performance report,
 *   and so in KPI-based recognition and the salary and promotion recommendations that read those reports.
 * Nobody reviews their own missed deadline except the business owner. Every step is kept (no overwriting).
 */
require_once __DIR__ . '/owner_helpers.php';

const TO_REASONS = ['justified' => 'Justified delay', 'customer' => 'Delay caused by the customer', 'system' => 'System or technical problem',
    'resources' => 'Lack of required resources', 'negligence' => 'Negligence or poor time management', 'other' => 'Other approved reason'];
const TO_JUSTIFIED = ['justified', 'customer', 'system', 'resources', 'other'];
const TO_OPEN = ['Pending', 'Accepted', 'In Progress', 'Rejected'];
const TO_ACTIONS = ['extend' => 'Return to the employee with a revised deadline', 'reassign' => 'Reassign to another employee', 'escalate' => 'Escalate to management', 'none' => 'No further action'];

function to_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS task_overdue (id INT(11) NOT NULL AUTO_INCREMENT, task_id INT(11) NOT NULL, user_id INT(11) NOT NULL, due_date DATE NOT NULL,
        detected_at DATETIME NOT NULL, recommendation VARCHAR(12) NULL, recommendation_text VARCHAR(500) NULL, reason VARCHAR(12) NULL, explanation TEXT NULL, evidence_ref VARCHAR(40) NULL,
        explained_at DATETIME NULL, decision VARCHAR(12) NULL, decided_reason VARCHAR(12) NULL, review_note TEXT NULL, decided_by INT(11) NULL, decided_at DATETIME NULL,
        action VARCHAR(12) NULL, new_due DATE NULL, new_user INT(11) NULL, completed_at DATETIME NULL,
        PRIMARY KEY (id), UNIQUE KEY td (task_id, due_date), KEY u (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function to_rows(mysqli $conn, string $sql): array { try { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { error_log('task_overdue: ' . $e->getMessage()); return []; } }

/** Supervisors of an employee: active Managers of the same department, otherwise the Admins. */
function to_supervisors(mysqli $conn, int $uid): array
{
    $dep = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT department_id FROM users WHERE id = $uid"))[0] ?? 0);
    $m = $dep ? array_map('intval', array_column(to_rows($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Manager' AND department_id = $dep AND id <> $uid"), 'id')) : [];
    return $m ?: array_map('intval', array_column(to_rows($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Admin' AND id <> $uid"), 'id'));
}

/** May $actor review this missed deadline? Admins and the employee's department Managers, never for themselves (business owner excepted). */
function to_can_review(mysqli $conn, array $rec, int $actor, string $role): bool
{
    if ((int) $rec['user_id'] === $actor) { return is_owner($conn, $actor); }
    if ($role === 'Admin') { return true; }
    return $role === 'Manager' && in_array($actor, to_supervisors($conn, (int) $rec['user_id']), true);
}

/** Suggested action: [key, explanation, suggested employee id or null]. */
function to_recommend(mysqli $conn, array $task, int $uid): array
{
    $late = max(0, (int) floor((strtotime(date('Y-m-d')) - strtotime($task['due_date'])) / 86400));
    $open = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM tasks WHERE assigned_to = $uid AND status IN ('Pending', 'Accepted', 'In Progress')"))[0] ?? 0);
    $since = date('Y-m-d', strtotime('-90 days'));
    $prev = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM task_overdue WHERE user_id = $uid AND decision = 'Unjustified' AND detected_at >= '$since 00:00:00'"))[0] ?? 0);
    require_once __DIR__ . '/sb_match.php';
    $leave = false; try { $leave = isset(sbm_on_leave($conn)[$uid]); } catch (Throwable $e) { }
    $alt = null;
    if ($leave || $open >= 6) {
        try {
            $skills = array_map('intval', array_column(to_rows($conn, 'SELECT skill_id FROM sb_task_skills WHERE task_id = ' . (int) $task['id']), 'skill_id'));
            if ($skills) { foreach (sbm_rank($conn, $skills, (string) ($task['priority'] ?: 'Medium')) as $c) { if ((int) $c['user'] !== $uid && empty($c['on_leave'])) { $alt = (int) $c['user']; break; } } }
        } catch (Throwable $e) { }
        if (!$alt) {
            $dep = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT department_id FROM users WHERE id = $uid"))[0] ?? 0);
            $r = to_rows($conn, "SELECT u.id, (SELECT COUNT(*) FROM tasks t WHERE t.assigned_to = u.id AND t.status IN ('Pending', 'Accepted', 'In Progress')) n FROM users u
                WHERE u.is_active = 1 AND u.id <> $uid AND u.role IN ('Employee', 'Manager')" . ($dep ? " AND u.department_id = $dep" : '') . ' ORDER BY n, u.id LIMIT 1');
            $alt = $r ? (int) $r[0]['id'] : null;
        }
        $altName = $alt ? (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT names FROM users WHERE id = $alt"))[0] ?? '') : '';
        return ['reassign', ($leave ? 'The employee is on approved leave: reassign the task.' : 'The employee has ' . $open . ' open tasks: reassign to someone with capacity.') . ($altName !== '' ? ' Suggested: ' . $altName . '.' : ''), $alt];
    }
    if ($prev >= 2 || ($task['priority'] === 'High' && $late >= 3) || $late >= 7) {
        return ['escalate', ($prev >= 2 ? $prev . ' unjustified missed deadlines in 90 days' : ($late >= 7 ? $late . ' days late' : 'High-priority task ' . $late . ' days late')) . ': escalate to management.', null];
    }
    return ['extend', 'First delay with a normal workload: return the task to the employee with a revised deadline.', null];
}

/**
 * Find newly overdue tasks, record them, notify the employee and the supervisor(s) (deadlines of the last 7 days; older ones,
 * e.g. found when this is first installed, are recorded without a notification each). Runs at most every 30 minutes.
 * Returns the number of new missed deadlines.
 */
function to_sweep(mysqli $conn): int
{
    to_ensure($conn);
    $flag = sys_get_temp_dir() . '/rm_to_sweep_' . md5((string) (defined('DB_NAME') ? DB_NAME : 'x'));
    if (is_file($flag) && filemtime($flag) > time() - 1800) { return 0; }
    @touch($flag);
    $today = date('Y-m-d'); $now = date('Y-m-d H:i:s'); $n = 0;
    $rows = to_rows($conn, "SELECT t.id, t.title, t.assigned_to, t.due_date, t.priority FROM tasks t LEFT JOIN task_overdue o ON o.task_id = t.id AND o.due_date = t.due_date
        WHERE o.id IS NULL AND t.assigned_to IS NOT NULL AND t.due_date IS NOT NULL AND t.due_date < '$today' AND t.status IN ('" . implode("','", TO_OPEN) . "')");
    if ($rows) { require_once __DIR__ . '/notification_helper.php'; }
    foreach ($rows as $t) {
        $uid = (int) $t['assigned_to'];
        [$rk, $rt, $alt] = to_recommend($conn, $t, $uid);
        $s = mysqli_prepare($conn, 'INSERT IGNORE INTO task_overdue (task_id, user_id, due_date, detected_at, recommendation, recommendation_text) VALUES (?, ?, ?, ?, ?, ?)');
        $tid = (int) $t['id']; $due = substr((string) $t['due_date'], 0, 10); mysqli_stmt_bind_param($s, 'iissss', $tid, $uid, $due, $now, $rk, $rt); mysqli_stmt_execute($s);
        if (mysqli_affected_rows($conn) !== 1) { continue; }
        $n++;
        if ($due < date('Y-m-d', strtotime('-7 days'))) { continue; } // older backlog (e.g. at installation): recorded for review, not notified one by one
        try {
            notifyUser($conn, $uid, 'Task overdue: ' . $t['title'], 'The deadline (' . date('d M Y', strtotime($due)) . ') has passed. Submit the task, or explain the delay on the task page so your supervisor can take it into account.');
            foreach (to_supervisors($conn, $uid) as $sup) { notifyUser($conn, $sup, 'Overdue task needs a decision', $t['title'] . ' (' . (mysqli_fetch_row(mysqli_query($conn, "SELECT names FROM users WHERE id = $uid"))[0] ?? '') . ') — recommended: ' . TO_ACTIONS[$rk] . '. ' . $rt); }
        } catch (Throwable $e) { error_log('to_sweep notify: ' . $e->getMessage()); }
    }
    // A task finally submitted: note when (kept for the record; the delay stays visible)
    try { mysqli_query($conn, "UPDATE task_overdue SET completed_at = (SELECT t.submitted_at FROM tasks t WHERE t.id = task_overdue.task_id) WHERE completed_at IS NULL
        AND task_id IN (SELECT id FROM tasks WHERE submitted_at IS NOT NULL AND status IN ('Completed', 'Approved'))"); } catch (Throwable $e) { error_log('to_sweep completed: ' . $e->getMessage()); }
    return $n;
}

/** The current missed-deadline record of a task (the latest), or null. */
function to_for_task(mysqli $conn, int $taskId): ?array
{
    to_ensure($conn);
    $r = to_rows($conn, "SELECT o.*, d.names decided_name FROM task_overdue o LEFT JOIN users d ON d.id = o.decided_by WHERE o.task_id = $taskId ORDER BY o.id DESC");
    if (!$r) { return null; }
    $r[0]['history'] = array_slice($r, 1);
    return $r[0];
}

/** Employee: explain the delay (reason, text, optional evidence file). */
function to_explain(mysqli $conn, int $recId, int $uid, string $reason, string $text, ?array $file): array
{
    $r = to_rows($conn, "SELECT * FROM task_overdue WHERE id = $recId")[0] ?? null;
    if (!$r || (int) $r['user_id'] !== $uid) { return [false, 'Record not found.']; }
    if ($r['decision']) { return [false, 'Your supervisor already decided on this delay.']; }
    if (!isset(TO_REASONS[$reason])) { return [false, 'Choose the reason.']; }
    $text = trim($text); if (mb_strlen($text) < 10) { return [false, 'Explain what happened (at least a sentence).']; }
    $ref = $r['evidence_ref'];
    if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        require_once __DIR__ . '/evidence_store.php';
        try { $ref = evidence_save($conn, $file, $uid, EVIDENCE_TYPES, 8 * 1024 * 1024); } catch (RuntimeException $e) { return [false, $e->getMessage()]; }
    }
    $now = date('Y-m-d H:i:s'); $text = mb_substr($text, 0, 3000);
    $s = mysqli_prepare($conn, 'UPDATE task_overdue SET reason = ?, explanation = ?, evidence_ref = ?, explained_at = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'ssssi', $reason, $text, $ref, $now, $recId); mysqli_stmt_execute($s);
    try { require_once __DIR__ . '/notification_helper.php'; $title = mysqli_fetch_row(mysqli_query($conn, 'SELECT title FROM tasks WHERE id = ' . (int) $r['task_id']))[0] ?? '';
        foreach (to_supervisors($conn, $uid) as $sup) { notifyUser($conn, $sup, 'Delay explained: ' . $title, TO_REASONS[$reason] . ' — ' . mb_strimwidth($text, 0, 160, '…') . ' Review it on the task page.'); } } catch (Throwable $e) { }
    return [true, 'Explanation sent to your supervisor.'];
}

/** Supervisor: classify the delay and take an action. */
function to_review(mysqli $conn, int $recId, int $actor, string $role, string $reason, string $note, string $action, ?string $newDue, ?int $newUser): array
{
    $r = to_rows($conn, "SELECT o.*, t.title, t.status task_status FROM task_overdue o JOIN tasks t ON t.id = o.task_id WHERE o.id = $recId")[0] ?? null;
    if (!$r) { return [false, 'Record not found.']; }
    if ($r['decision']) { return [false, 'This delay was already decided.']; }
    if (!to_can_review($conn, $r, $actor, $role)) { return [false, 'Only the employee\'s supervisor or an Admin decides on a missed deadline (never the employee).']; }
    if (!isset(TO_REASONS[$reason])) { return [false, 'Classify the reason.']; }
    if (!isset(TO_ACTIONS[$action])) { return [false, 'Choose the action.']; }
    $justified = in_array($reason, TO_JUSTIFIED, true);
    if (!$justified && trim($note) === '') { return [false, 'Write a note when the delay is not justified.']; }
    $tid = (int) $r['task_id']; $now = date('Y-m-d H:i:s');
    if ($action === 'extend') {
        if (!$newDue || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDue) || $newDue < date('Y-m-d')) { return [false, 'Give the revised deadline (today or later).']; }
        if (!in_array($r['task_status'], TO_OPEN, true)) { return [false, 'The task is no longer open.']; }
        $s = mysqli_prepare($conn, 'UPDATE tasks SET due_date = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $newDue, $tid); mysqli_stmt_execute($s);
    } elseif ($action === 'reassign') {
        if (!$newUser || $newUser === (int) $r['user_id'] || !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM users WHERE id = $newUser AND is_active = 1"))) { return [false, 'Choose the employee who takes over.']; }
        if (!in_array($r['task_status'], TO_OPEN, true)) { return [false, 'The task is no longer open.']; }
        if (!$newDue || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDue) || $newDue < date('Y-m-d')) { return [false, 'Give the new deadline for the new employee.']; }
        $s = mysqli_prepare($conn, "UPDATE tasks SET assigned_to = ?, due_date = ?, status = 'Pending', accepted_at = NULL WHERE id = ?"); mysqli_stmt_bind_param($s, 'isi', $newUser, $newDue, $tid); mysqli_stmt_execute($s);
    }
    $dec = $justified ? 'Justified' : 'Unjustified'; $note = mb_substr(trim($note), 0, 2000); $nd = in_array($action, ['extend', 'reassign'], true) ? $newDue : null; $nu = $action === 'reassign' ? $newUser : null;
    $s = mysqli_prepare($conn, 'UPDATE task_overdue SET decision = ?, decided_reason = ?, review_note = ?, decided_by = ?, decided_at = ?, action = ?, new_due = ?, new_user = ? WHERE id = ? AND decision IS NULL');
    mysqli_stmt_bind_param($s, 'sssisssii', $dec, $reason, $note, $actor, $now, $action, $nd, $nu, $recId); mysqli_stmt_execute($s);
    try {
        require_once __DIR__ . '/notification_helper.php';
        notifyUser($conn, (int) $r['user_id'], 'Missed deadline reviewed: ' . $r['title'], $dec . ' (' . TO_REASONS[$reason] . ')' . ($justified ? ' — no effect on your performance score.' : ' — counted as a missed deadline in your performance report.')
            . ($action === 'extend' ? ' New deadline: ' . date('d M Y', strtotime($newDue)) . '.' : ($action === 'reassign' ? ' The task was reassigned.' : '')) . ($note !== '' ? ' Note: ' . $note : ''));
        if ($action === 'reassign') { notifyUser($conn, $newUser, 'Task assigned to you: ' . $r['title'], 'Reassigned after a missed deadline. Due ' . date('d M Y', strtotime($newDue)) . '.'); }
        if ($action === 'escalate') { foreach (array_merge(owner_ids($conn), array_map('intval', array_column(to_rows($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Admin'"), 'id'))) as $a) { if ($a !== $actor) { notifyUser($conn, $a, 'Escalated overdue task: ' . $r['title'], $dec . ' — ' . TO_REASONS[$reason] . ($note !== '' ? '. ' . $note : '')); } } }
    } catch (Throwable $e) { error_log('to_review notify: ' . $e->getMessage()); }
    return [true, 'Decision recorded: ' . $dec . ' — ' . TO_ACTIONS[$action] . '.'];
}

/** Accountability settings (Admin, on Tasks → Missed deadlines). payroll_policy = 1: unjustified missed deadlines count as 0 in the payroll performance average. */
function to_setting(mysqli $conn, string $k, string $default): string
{
    to_ensure($conn);
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS task_settings (k VARCHAR(40) NOT NULL, v VARCHAR(255) NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT v FROM task_settings WHERE k = '" . mysqli_real_escape_string($conn, $k) . "'"));
    return $r && $r[0] !== null ? (string) $r[0] : $default;
}
function to_set_setting(mysqli $conn, string $k, string $v): void
{
    to_setting($conn, $k, '');
    $s = mysqli_prepare($conn, 'REPLACE INTO task_settings (k, v) VALUES (?, ?)'); mysqli_stmt_bind_param($s, 'ss', $k, $v); mysqli_stmt_execute($s);
}

function to_csrf(): string { if (empty($_SESSION['to_csrf'])) { $_SESSION['to_csrf'] = bin2hex(random_bytes(16)); } return $_SESSION['to_csrf']; }

/** For the performance reports: task id => latest decision ('Justified' / 'Unjustified' / null = not decided yet). */
function to_decisions(mysqli $conn, int $uid): array
{
    to_ensure($conn);
    $o = []; foreach (to_rows($conn, "SELECT task_id, decision FROM task_overdue WHERE user_id = $uid ORDER BY id") as $r) { $o[(int) $r['task_id']] = $r['decision']; }
    return $o;
}