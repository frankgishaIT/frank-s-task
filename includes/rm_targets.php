<?php
/**
 * NEW FILE: includes/rm_targets.php — RM TARGETS, automated (spec 18, Task 4.1–4.6, 4.10).
 *
 * A target (a row of the existing `projects` table, unchanged) gets a definition in tg_targets: category, unit,
 * expected value, how it is measured (which module, which verified records), owner and team, start and deadline.
 * Progress is never typed in: the actual achievement is read from verified records of the source module
 * (paid sales, converted leads, approved tasks, completed service tickets, approved income …), plus authorized manual
 * adjustments that need a permission, a reason and evidence. The status is calculated from the progress, the time
 * elapsed and the deadline:
 *   Not Started · On Track · At Risk · Behind Schedule · Achieved · Expired · Cancelled (only by an authorized user).
 * CHANGED (spec 23, Task 2): a target whose deadline has passed is EXPIRED (closed): no new task, milestone, link or
 * adjustment, and it is not offered when tasks are assigned. Its figures stay for history, reports and analytics.
 * It opens again only when its deadline is extended (with a reason, kept in the history).
 * Milestones measure ACTIVITY (their linked tasks, approved = verified); they never count as the business result
 * unless the target itself is measured on its milestones. Every change of value, deadline, status, adjustment and
 * link is kept in tg_history; a daily snapshot keeps the progress history.
 */

require_once __DIR__ . '/notification_helper.php';

const TG_STATUSES = ['Not Started', 'On Track', 'At Risk', 'Behind Schedule', 'Achieved', 'Expired', 'Cancelled'];
const TG_CATEGORIES = ['Sales & revenue', 'Customer acquisition', 'Marketing', 'Customer service', 'Operations', 'Finance', 'Workforce', 'Projects & delivery', 'Other'];
const TG_ON_TRACK = 0.90;   // progress ≥ 90% of where it should be by now
const TG_AT_RISK = 0.70;    // 70–90%: at risk; below 70%: behind schedule
const TG_QUIET_DAYS = 14;   // no qualifying record for this long = "no recent activity"

/**
 * How a target can be measured: key => [label, unit, module, kind (sum = accumulates over the period / rate = a
 * percentage over the period), what counts as verified, attributed to].
 */
const TG_MEASURES = [
    'sales_revenue'     => ['Sales value (approved sales)', 'RWF', 'Sales', 'sum', 'Sales not cancelled and not waiting for a price/discount approval', 'the employee who recorded the sale'],
    'payments_received' => ['Sales fully paid (RWF)', 'RWF', 'Sales / RM Finance', 'sum', 'Sales whose payment is complete (fully paid date)', 'the employee who recorded the sale'],
    'paying_customers'  => ['Paying customers', 'customers', 'Sales', 'sum', 'Distinct customers with a fully paid sale in the period (option: first purchase only)', 'the employee who recorded the first paid sale'],
    'sales_count'       => ['Number of sales', 'sales', 'Sales', 'sum', 'Sales not cancelled and not waiting for approval', 'the employee who recorded the sale'],
    'units_sold'        => ['Units sold of a product / service', 'units', 'Sales', 'sum', 'Quantities on approved sales', 'the employee who recorded the sale'],
    'new_customers'     => ['New customers registered', 'customers', 'Customers', 'sum', 'Customers registered in the period', '—'],
    'leads_converted'   => ['Leads converted (won)', 'leads', 'Marketing & Growth', 'sum', 'Leads marked Won / converted to a customer', 'the lead owner'],
    'leads_created'     => ['New leads', 'leads', 'Marketing & Growth', 'sum', 'Leads recorded in the period', 'the lead owner'],
    'income_received'   => ['Income received (approved)', 'RWF', 'RM Finance', 'sum', 'Approved Income transactions (option: linked to this target)', 'the employee who recorded it'],
    'tasks_approved'    => ['Tasks of this target approved', 'tasks', 'Tasks', 'sum', 'Tasks of this target reviewed and Approved', 'the employee assigned'],
    'milestones_done'   => ['Milestones completed', '%', 'RM Targets', 'progress', 'Share of milestones whose linked tasks are all approved', 'milestone owners'],
    'sq_completed'      => ['Customer tickets completed', 'tickets', 'RM Service Queue', 'sum', 'Service Queue tickets Completed', 'the employee who served'],
    'sq_within_pct'     => ['Tickets handled within the estimated time', '%', 'RM Service Queue', 'rate', 'Started by the time given to the customer', 'the employee who served'],
    'delegations_done'  => ['Delegations completed and verified', 'delegations', 'RM TaskSpot (Delegations)', 'sum', 'Delegations verified by quality control', 'the employee who delegated'],
    'attendance_rate'   => ['Attendance rate', '%', 'RM Workforce', 'rate', 'Present or late ÷ working days recorded', 'each employee'],
    'manual'            => ['Recorded results (authorized adjustments only)', '', 'Manual', 'sum', 'Only adjustments recorded with permission, reason and evidence', 'the person recorded'],
];

function tg_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function tg_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_targets (project_id INT(11) NOT NULL, category VARCHAR(40) NULL, unit VARCHAR(30) NULL, target_value DECIMAL(16,2) NULL, original_value DECIMAL(16,2) NULL,
        original_deadline DATE NULL, measure VARCHAR(24) NOT NULL DEFAULT \'tasks_approved\', params TEXT NULL, scope VARCHAR(10) NOT NULL DEFAULT \'business\', owner_id INT(11) NULL, team_ids VARCHAR(500) NULL,
        department_id INT(11) NULL, auto_status VARCHAR(20) NULL, actual DECIMAL(16,2) NULL, pct DECIMAL(7,2) NULL, expected_pct DECIMAL(7,2) NULL, last_activity_at DATETIME NULL, computed_at DATETIME NULL,
        cancelled_at DATETIME NULL, cancelled_by INT(11) NULL, cancel_reason VARCHAR(300) NULL, created_by INT(11) NULL, created_at DATETIME NULL, updated_at DATETIME NULL,
        PRIMARY KEY (project_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_milestones (id INT(11) NOT NULL AUTO_INCREMENT, project_id INT(11) NOT NULL, title VARCHAR(160) NOT NULL, expected_result VARCHAR(400) NULL,
        owner_ids VARCHAR(300) NULL, start_date DATE NULL, due_date DATE NULL, sort INT(11) NOT NULL DEFAULT 0, done_at DATETIME NULL, alerted_at DATE NULL, created_by INT(11) NULL, created_at DATETIME NULL,
        PRIMARY KEY (id), KEY p (project_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_task_milestone (task_id INT(11) NOT NULL, milestone_id INT(11) NOT NULL, linked_by INT(11) NULL, linked_at DATETIME NULL,
        PRIMARY KEY (task_id), KEY m (milestone_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_adjustments (id INT(11) NOT NULL AUTO_INCREMENT, project_id INT(11) NOT NULL, amount DECIMAL(16,2) NOT NULL, user_id INT(11) NULL, reason VARCHAR(400) NOT NULL,
        evidence VARCHAR(300) NULL, recorded_by INT(11) NOT NULL, recorded_at DATETIME NOT NULL, voided_at DATETIME NULL, voided_by INT(11) NULL, void_reason VARCHAR(300) NULL,
        PRIMARY KEY (id), KEY p (project_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_history (id INT(11) NOT NULL AUTO_INCREMENT, project_id INT(11) NOT NULL, at DATETIME NOT NULL, actor_id INT(11) NULL, kind VARCHAR(20) NOT NULL,
        field VARCHAR(40) NULL, old_value VARCHAR(300) NULL, new_value VARCHAR(300) NULL, reason VARCHAR(500) NULL, PRIMARY KEY (id), KEY p (project_id, at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_snapshots (project_id INT(11) NOT NULL, day DATE NOT NULL, actual DECIMAL(16,2) NULL, pct DECIMAL(7,2) NULL, expected_pct DECIMAL(7,2) NULL, status VARCHAR(20) NULL,
        PRIMARY KEY (project_id, day)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_alerts (project_id INT(11) NOT NULL, kind VARCHAR(30) NOT NULL, ref_id INT(11) NOT NULL DEFAULT 0, sent_on DATE NOT NULL,
        PRIMARY KEY (project_id, kind, ref_id, sent_on)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_settings (k VARCHAR(40) NOT NULL, v TEXT NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function tg_setting(mysqli $conn, string $k, string $def = ''): string { tg_ensure($conn); $r = mysqli_query($conn, "SELECT v FROM tg_settings WHERE k = '" . mysqli_real_escape_string($conn, $k) . "'"); $x = $r ? mysqli_fetch_row($r) : null; return $x ? (string) $x[0] : $def; }
function tg_setting_set(mysqli $conn, string $k, string $v): void { tg_ensure($conn); $s = mysqli_prepare($conn, 'REPLACE INTO tg_settings (k, v) VALUES (?, ?)'); mysqli_stmt_bind_param($s, 'ss', $k, $v); mysqli_stmt_execute($s); }

function tg_history(mysqli $conn, int $pid, ?int $actor, string $kind, ?string $field = null, $old = null, $new = null, ?string $reason = null): void
{
    $now = date('Y-m-d H:i:s'); $o = $old === null ? null : mb_substr((string) $old, 0, 300); $n = $new === null ? null : mb_substr((string) $new, 0, 300); $r = $reason === null ? null : mb_substr($reason, 0, 500);
    $s = mysqli_prepare($conn, 'INSERT INTO tg_history (project_id, at, actor_id, kind, field, old_value, new_value, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'isisssss', $pid, $now, $actor, $kind, $field, $o, $n, $r); mysqli_stmt_execute($s);
}

/** One target: the project row + its definition (defaults when the project was never defined: approved tasks of the project). */
function tg_get(mysqli $conn, int $pid): ?array
{
    tg_ensure($conn);
    $r = mysqli_query($conn, 'SELECT * FROM projects WHERE id = ' . $pid);
    $p = $r ? mysqli_fetch_assoc($r) : null;
    if (!$p) { return null; }
    $d = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM tg_targets WHERE project_id = ' . $pid)) ?: [];
    $t = $p + $d + ['project_id' => $pid, 'measure' => 'tasks_approved', 'scope' => 'business', 'target_value' => null, 'unit' => null, 'category' => null, 'owner_id' => null, 'team_ids' => '', 'params' => null, 'cancelled_at' => null];
    $t['defined'] = (bool) $d;
    $t['start_date'] = $p['start_date'] ?? null; $t['end_date'] = $p['end_date'] ?? null;
    $t['p'] = json_decode((string) ($t['params'] ?? ''), true) ?: [];
    if (!isset(TG_MEASURES[$t['measure']])) { $t['measure'] = 'tasks_approved'; }
    if ($t['target_value'] === null && $t['measure'] === 'tasks_approved') { // undefined legacy project: all of its tasks
        $t['target_value'] = (float) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM tasks WHERE project_id = $pid AND status NOT IN ('Cancelled')"))[0];
    }
    if ($t['measure'] === 'milestones_done' && $t['target_value'] === null) { $t['target_value'] = 100; }
    $t['unit'] = $t['unit'] ?: TG_MEASURES[$t['measure']][1];
    return $t;
}

/** Employees responsible: owner + team members + department members. */
function tg_team(mysqli $conn, array $t): array
{
    $ids = array_filter(array_map('intval', explode(',', (string) $t['team_ids'])));
    if ($t['owner_id']) { $ids[] = (int) $t['owner_id']; }
    if (!empty($t['department_id'])) { $r = mysqli_query($conn, 'SELECT id FROM users WHERE is_active = 1 AND department_id = ' . (int) $t['department_id']); while ($r && ($x = mysqli_fetch_row($r))) { $ids[] = (int) $x[0]; } }
    return array_values(array_unique($ids));
}

/**
 * The actual achievement from the source module between two dates (inclusive).
 * Returns ['actual' => float|null, 'by_user' => [uid => value], 'last_at' => datetime|null, 'records' => int, 'den' => int (rates)].
 */
function tg_measure(mysqli $conn, array $t, string $from, string $to): array
{
    $out = ['actual' => 0.0, 'by_user' => [], 'last_at' => null, 'records' => 0];
    $p = $t['p']; $pid = (int) $t['project_id'];
    $team = $t['scope'] === 'team' ? tg_team($conn, $t) : null;
    if (is_array($team) && !$team) { $team = [0]; }
    $in = function (string $col) use ($team) { return $team === null ? '' : " AND $col IN (" . implode(',', $team) . ')'; };
    $br = function (string $col) use ($p) { return !empty($p['branch_id']) ? " AND $col = " . (int) $p['branch_id'] : ''; };
    $pr = !empty($p['product_id']) ? (int) $p['product_id'] : 0;
    $f = mysqli_real_escape_string($conn, $from); $tt = mysqli_real_escape_string($conn, $to);
    $rows = function (string $sql) use ($conn) { try { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { error_log('tg_measure: ' . $e->getMessage()); return []; } };
    $sum = function (array $rs, string $v = 'v', string $u = 'u', string $d = 'd') use (&$out) {
        foreach ($rs as $x) { $val = (float) $x[$v]; $out['actual'] += $val; $out['records']++; if ($x[$u] !== null) { $out['by_user'][(int) $x[$u]] = ($out['by_user'][(int) $x[$u]] ?? 0) + $val; } if ($x[$d] && ($out['last_at'] === null || $x[$d] > $out['last_at'])) { $out['last_at'] = $x[$d]; } }
    };
    $okSale = "s.status NOT IN ('Cancelled', 'Pending Discount Approval', 'Pending Price Approval') AND s.cancelled_at IS NULL";
    switch ($t['measure']) {
        case 'sales_revenue':
        case 'sales_count':
        case 'units_sold':
            if ($pr || $t['measure'] === 'units_sold') {
                $v = $t['measure'] === 'sales_revenue' ? 'si.line_total' : ($t['measure'] === 'units_sold' ? 'si.quantity * GREATEST(COALESCE(si.pack_size, 1), 1)' : '1');
                $sum($rows("SELECT $v v, s.recorded_by u, s.created_at d FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE $okSale AND s.sale_date BETWEEN '$f' AND '$tt'"
                    . ($pr ? ' AND si.product_id = ' . $pr : '') . $in('s.recorded_by') . $br('s.branch_id')));
            } else {
                $v = $t['measure'] === 'sales_revenue' ? 's.total_amount' : '1';
                $sum($rows("SELECT $v v, s.recorded_by u, s.created_at d FROM sales s WHERE $okSale AND s.sale_date BETWEEN '$f' AND '$tt'" . $in('s.recorded_by') . $br('s.branch_id')));
            }
            break;
        case 'payments_received':
            $sum($rows("SELECT s.total_amount v, s.recorded_by u, s.fully_paid_at d FROM sales s WHERE s.status <> 'Cancelled' AND s.fully_paid_at IS NOT NULL AND DATE(s.fully_paid_at) BETWEEN '$f' AND '$tt'"
                . ($pr ? " AND EXISTS (SELECT 1 FROM sale_items si WHERE si.sale_id = s.id AND si.product_id = $pr)" : '') . $in('s.recorded_by') . $br('s.branch_id')));
            break;
        case 'paying_customers':
            $first = !empty($p['new_only']);
            $rs = $rows("SELECT s.customer_id c, MIN(s.fully_paid_at) d, MIN(s.recorded_by) u FROM sales s WHERE s.status <> 'Cancelled' AND s.fully_paid_at IS NOT NULL AND s.customer_id IS NOT NULL
                AND DATE(s.fully_paid_at) BETWEEN '$f' AND '$tt'" . ($pr ? " AND EXISTS (SELECT 1 FROM sale_items si WHERE si.sale_id = s.id AND si.product_id = $pr)" : '') . $in('s.recorded_by') . $br('s.branch_id')
                . ($first ? " AND NOT EXISTS (SELECT 1 FROM sales s2 WHERE s2.customer_id = s.customer_id AND s2.status <> 'Cancelled' AND s2.fully_paid_at IS NOT NULL AND DATE(s2.fully_paid_at) < '$f')" : '') . ' GROUP BY s.customer_id');
            foreach ($rs as &$x) { $x['v'] = 1; } unset($x);
            $sum($rs);
            break;
        case 'new_customers':
            // CHANGED (Task 2, spec 19): credited to the staff member who registered the customer (customer_registrations)
            require_once __DIR__ . '/customer_registration.php'; cr_ensure($conn); cr_backfill($conn); cr_backfill_staff($conn);
            $sum($rows("SELECT 1 v, r.registered_by u, r.registered_at d FROM customer_registrations r JOIN customers c ON c.id = r.customer_id WHERE DATE(r.registered_at) BETWEEN '$f' AND '$tt'"
                . (!empty($p['branch_id']) ? ' AND c.created_branch_id = ' . (int) $p['branch_id'] : '') . $in('r.registered_by')));
            break;
        case 'leads_converted':
            $sum($rows("SELECT 1 v, l.owner_id u, l.converted_at d FROM mkt_leads l WHERE (l.status = 'Won' OR l.customer_id IS NOT NULL) AND l.converted_at IS NOT NULL AND DATE(l.converted_at) BETWEEN '$f' AND '$tt'"
                . ($pr ? ' AND l.product_id = ' . $pr : '') . $in('l.owner_id')));
            break;
        case 'leads_created':
            $sum($rows("SELECT 1 v, l.owner_id u, l.created_at d FROM mkt_leads l WHERE DATE(l.created_at) BETWEEN '$f' AND '$tt'" . ($pr ? ' AND l.product_id = ' . $pr : '') . $in('l.owner_id')));
            break;
        case 'income_received':
            $sum($rows("SELECT x.amount v, x.recorded_by u, x.created_at d FROM transactions x WHERE x.transaction_type = 'Income' AND x.status = 'approved' AND x.deleted_at IS NULL AND x.transaction_date BETWEEN '$f' AND '$tt'"
                . (!empty($p['linked_only']) ? ' AND x.project_id = ' . $pid : '') . (!empty($p['category']) ? " AND x.category = '" . mysqli_real_escape_string($conn, (string) $p['category']) . "'" : '') . $in('x.recorded_by') . $br('x.branch_id')));
            break;
        case 'tasks_approved':
            $sum($rows("SELECT 1 v, assigned_to u, COALESCE(reviewed_at, submitted_at) d FROM tasks WHERE project_id = $pid AND status = 'Approved'"));
            break;
        case 'milestones_done':
            $ms = tg_milestones($conn, $pid);
            $out['actual'] = $ms ? round(100 * count(array_filter($ms, function ($m) { return $m['done']; })) / count($ms), 1) : 0.0;
            $out['records'] = count($ms);
            foreach ($ms as $m) { if ($m['last_at'] && ($out['last_at'] === null || $m['last_at'] > $out['last_at'])) { $out['last_at'] = $m['last_at']; } foreach ($m['by_user'] as $u => $n) { $out['by_user'][$u] = ($out['by_user'][$u] ?? 0) + $n; } }
            break;
        case 'sq_completed':
            $sum($rows("SELECT 1 v, assigned_to u, completed_at d FROM sq_tickets WHERE status = 'Completed' AND DATE(completed_at) BETWEEN '$f' AND '$tt'"
                . (!empty($p['service_id']) ? ' AND product_id = ' . (int) $p['service_id'] : '') . $in('assigned_to') . $br('branch_id')));
            break;
        case 'sq_within_pct':
            $rs = $rows("SELECT assigned_to u, started_at d, COALESCE(first_expected_at, expected_at) e FROM sq_tickets
                WHERE started_at IS NOT NULL AND DATE(started_at) BETWEEN '$f' AND '$tt'" . $in('assigned_to') . $br('branch_id'));
            foreach ($rs as &$x) { $x['ok'] = $x['e'] && strtotime($x['d']) <= strtotime($x['e']) + 60 ? 1 : 0; } unset($x);
            $n = count($rs); $ok = 0; $per = [];
            foreach ($rs as $x) { $ok += (int) $x['ok']; $u = (int) $x['u']; $per[$u] = [($per[$u][0] ?? 0) + (int) $x['ok'], ($per[$u][1] ?? 0) + 1]; if ($out['last_at'] === null || $x['d'] > $out['last_at']) { $out['last_at'] = $x['d']; } }
            $out['actual'] = $n ? round(100 * $ok / $n, 1) : null; $out['records'] = $n;
            foreach ($per as $u => [$a, $b]) { $out['by_user'][$u] = round(100 * $a / $b, 1); }
            break;
        case 'delegations_done':
            $sum($rows("SELECT 1 v, created_by u, verified_at d FROM dl_delegations WHERE verified_at IS NOT NULL AND DATE(verified_at) BETWEEN '$f' AND '$tt'" . ($pr ? ' AND product_id = ' . $pr : '') . $in('created_by')));
            break;
        case 'attendance_rate':
            $rs = $rows("SELECT user_id u, COUNT(*) n, SUM(status IN ('Present', 'Late')) ok, MAX(attendance_date) d FROM attendance WHERE attendance_date BETWEEN '$f' AND '$tt' AND status IN ('Present', 'Late', 'Absent')" . $in('user_id') . ' GROUP BY user_id');
            $n = 0; $ok = 0;
            foreach ($rs as $x) { $n += (int) $x['n']; $ok += (int) $x['ok']; $out['by_user'][(int) $x['u']] = round(100 * (int) $x['ok'] / max(1, (int) $x['n']), 1); if ($out['last_at'] === null || $x['d'] > $out['last_at']) { $out['last_at'] = $x['d']; } }
            $out['actual'] = $n ? round(100 * $ok / $n, 1) : null; $out['records'] = $n;
            break;
        case 'manual':
            break;
    }
    // authorized manual adjustments (sum measures only)
    if (TG_MEASURES[$t['measure']][3] === 'sum') {
        foreach ($rows('SELECT amount v, user_id u, recorded_at d FROM tg_adjustments WHERE voided_at IS NULL AND project_id = ' . $pid) as $x) {
            $out['actual'] += (float) $x['v']; $out['records']++; if ($x['u'] !== null) { $out['by_user'][(int) $x['u']] = ($out['by_user'][(int) $x['u']] ?? 0) + (float) $x['v']; }
            if ($out['last_at'] === null || $x['d'] > $out['last_at']) { $out['last_at'] = $x['d']; }
        }
    }
    if ($out['actual'] !== null) { $out['actual'] = round((float) $out['actual'], 2); }
    arsort($out['by_user']);
    return $out;
}

/** Milestones with their linked tasks and progress (approved tasks ÷ linked tasks). */
function tg_milestones(mysqli $conn, int $pid): array
{
    tg_ensure($conn);
    $ms = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM tg_milestones WHERE project_id = $pid ORDER BY sort, due_date, id"), MYSQLI_ASSOC);
    foreach ($ms as &$m) {
        $tasks = mysqli_fetch_all(mysqli_query($conn, 'SELECT t.id, t.title, t.status, t.due_date, t.assigned_to, t.reviewed_at, t.submitted_at, u.names FROM tg_task_milestone l JOIN tasks t ON t.id = l.task_id LEFT JOIN users u ON u.id = t.assigned_to
            WHERE l.milestone_id = ' . (int) $m['id'] . ' ORDER BY t.due_date, t.id'), MYSQLI_ASSOC);
        $tasks = array_values(array_filter($tasks, function ($x) { return $x['status'] !== 'Cancelled'; }));
        $ok = array_filter($tasks, function ($x) { return $x['status'] === 'Approved'; });
        $m['tasks'] = $tasks; $m['n'] = count($tasks); $m['approved'] = count($ok);
        $m['progress'] = $m['n'] ? round(100 * $m['approved'] / $m['n'], 1) : 0.0;
        $m['done'] = $m['n'] > 0 && $m['approved'] === $m['n'];
        $m['late_tasks'] = array_values(array_filter($tasks, function ($x) { return $x['status'] !== 'Approved' && $x['due_date'] && $x['due_date'] < date('Y-m-d'); }));
        $m['late'] = !$m['done'] && $m['due_date'] && $m['due_date'] < date('Y-m-d');
        $m['last_at'] = null; $m['by_user'] = [];
        foreach ($ok as $x) { $d = $x['reviewed_at'] ?: $x['submitted_at']; if ($d && ($m['last_at'] === null || $d > $m['last_at'])) { $m['last_at'] = $d; } if ($x['assigned_to']) { $m['by_user'][(int) $x['assigned_to']] = ($m['by_user'][(int) $x['assigned_to']] ?? 0) + 1; } }
        $m['status'] = $m['done'] ? 'Completed' : ($m['late'] ? 'Delayed' : ($m['approved'] > 0 || array_filter($tasks, function ($x) { return in_array($x['status'], ['In Progress', 'Completed', 'Accepted'], true); }) ? 'In progress' : ($m['n'] ? 'Not started' : 'No tasks linked')));
    }
    unset($m);
    return $ms;
}

/** Everything about where a target stands (nothing is stored here). */
function tg_compute(mysqli $conn, array $t): array
{
    $today = date('Y-m-d');
    $start = $t['start_date'] ?: (isset($t['created_at']) && $t['created_at'] ? substr((string) $t['created_at'], 0, 10) : $today);
    $end = $t['end_date'] ?: null;
    $kind = TG_MEASURES[$t['measure']][3];
    $upTo = $end && $end < $today ? $end : $today;
    $m = $start <= $upTo ? tg_measure($conn, $t, $start, $upTo) : ['actual' => 0.0, 'by_user' => [], 'last_at' => null, 'records' => 0];
    $target = $t['target_value'] !== null ? (float) $t['target_value'] : null;
    $actual = $m['actual'];
    $c = ['start' => $start, 'end' => $end, 'actual' => $actual, 'target' => $target, 'by_user' => $m['by_user'], 'last_at' => $m['last_at'], 'records' => $m['records'], 'kind' => $kind];
    $c['pct'] = ($target && $actual !== null) ? round(100 * $actual / $target, 1) : null;
    $c['remaining'] = ($target !== null && $actual !== null) ? max(0, $target - $actual) : null;
    $c['pct_remaining'] = $c['pct'] !== null ? max(0, 100 - $c['pct']) : null;
    $total = $end ? max(1, (int) round((strtotime($end) - strtotime($start)) / 86400) + 1) : null;
    $elapsed = max(0, min($total ?? PHP_INT_MAX, (int) round((strtotime($today) - strtotime($start)) / 86400) + 1));
    if ($start > $today) { $elapsed = 0; }
    $c['days_total'] = $total; $c['days_elapsed'] = $elapsed; $c['days_left'] = $end ? max(0, (int) round((strtotime($end) - strtotime($today)) / 86400)) : null;
    $c['time_pct'] = $total ? round(100 * $elapsed / $total, 1) : null;
    $c['expected_pct'] = $kind === 'rate' ? 100.0 : $c['time_pct'];
    $c['expected_now'] = ($target !== null && $c['expected_pct'] !== null) ? round($target * min(100, $c['expected_pct']) / 100, 2) : null;
    // pace: what is needed per day / week to finish on time, and what the current pace gives by the deadline
    $c['need_per_day'] = ($kind === 'sum' && $c['remaining'] !== null && $c['days_left']) ? round($c['remaining'] / $c['days_left'], 2) : null;
    $c['pace_per_day'] = ($kind === 'sum' && $elapsed > 0 && $actual !== null) ? round($actual / $elapsed, 2) : null;
    $c['forecast'] = ($kind === 'sum' && $c['pace_per_day'] !== null && $total) ? round($c['pace_per_day'] * $total, 2) : ($kind === 'rate' ? $actual : null);
    $c['forecast_date'] = ($kind === 'sum' && $c['pace_per_day'] && $c['remaining'] !== null && $c['remaining'] > 0) ? date('Y-m-d', strtotime($today . ' +' . (int) ceil($c['remaining'] / $c['pace_per_day']) . ' days')) : null;
    // status
    $quiet = $m['last_at'] ? (int) floor((time() - strtotime((string) $m['last_at'])) / 86400) : null;
    $c['quiet_days'] = $quiet;
    if (!empty($t['cancelled_at'])) { $st = 'Cancelled'; }
    elseif ($target !== null && $actual !== null && $kind !== 'rate' && $actual >= $target && $target > 0) { $st = 'Achieved'; }
    elseif ($kind === 'rate' && $end && $today > $end) { $st = ($actual !== null && $actual >= $target) ? 'Achieved' : 'Expired'; }
    elseif ($end && $today > $end) { $st = 'Expired'; } // CHANGED (spec 23): was "Overdue"; the target is closed
    elseif ($start > $today || (!$m['records'] && !(float) $actual)) { $st = 'Not Started'; }
    elseif ($target === null || $target <= 0) { $st = 'On Track'; }
    else {
        $exp = $kind === 'rate' ? $target : max(0.0001, (float) $c['expected_now']);
        $ratio = $actual / $exp;
        if ($kind !== 'rate' && $c['time_pct'] !== null && $c['time_pct'] < 15 && $actual > 0) { $ratio = max($ratio, TG_ON_TRACK); } // too early to judge
        $st = $ratio >= TG_ON_TRACK ? 'On Track' : ($ratio >= TG_AT_RISK ? 'At Risk' : 'Behind Schedule');
        if ($st === 'On Track' && $kind === 'sum' && $c['forecast'] !== null && $c['forecast'] < 0.9 * $target && ($c['time_pct'] ?? 0) >= 50) { $st = 'At Risk'; }
    }
    $c['status'] = $st;
    $c['closed'] = tg_closed($t); // NEW (spec 23): deadline passed or cancelled — no further activity
    $c['decision'] = $c['closed'] && empty($t['cancelled_at']) ? tg_expiry_advice($t, $c) : null;
    $c['recommendations'] = tg_recommend($conn, $t, $c);
    return $c;
}

/**
 * NEW (spec 23, Task 2): a target is CLOSED when it is cancelled or its deadline has passed. A closed target takes no
 * new task, milestone, task link or adjustment and is not offered when tasks are assigned; its figures stay visible.
 */
function tg_closed(array $t): bool
{
    return !empty($t['cancelled_at']) || (!empty($t['end_date']) && $t['end_date'] < date('Y-m-d'));
}

/**
 * NEW (spec 23): SQL condition for the targets (rows of `projects`) that can still receive tasks: not completed, not
 * cancelled, deadline today or later (or none). $a is the table alias ('' for none).
 */
function tg_open_sql(string $a = ''): string
{
    $p = $a !== '' ? $a . '.' : '';
    return "{$p}status <> 'Completed' AND ({$p}end_date IS NULL OR {$p}end_date >= '" . date('Y-m-d') . "') AND {$p}id NOT IN (SELECT project_id FROM tg_targets WHERE cancelled_at IS NOT NULL)";
}

/**
 * NEW (spec 23, Task 1): the `projects.status` value for a new target. The column is an ENUM on the server
 * (Planning, In Progress, Completed, On Hold); "Active" is not one of them, which made saving fail.
 */
function tg_new_project_status(mysqli $conn): string
{
    try {
        $r = mysqli_query($conn, "SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'projects' AND column_name = 'status'");
        $type = $r ? (string) (mysqli_fetch_row($r)[0] ?? '') : '';
        if (stripos($type, 'enum(') === 0 && preg_match_all("/'((?:[^']|'')*)'/", $type, $m)) {
            foreach (['In Progress', 'Active', 'Planning'] as $want) { if (in_array($want, $m[1], true)) { return $want; } }
            return $m[1][0];
        }
    } catch (Throwable $e) { }
    return 'In Progress';
}

/** NEW (spec 23): true when tasks may still be assigned to this target id. */
function tg_is_open(mysqli $conn, int $pid): bool
{
    tg_ensure($conn);
    $r = mysqli_query($conn, 'SELECT 1 FROM projects WHERE id = ' . $pid . ' AND ' . tg_open_sql());
    return $r && (bool) mysqli_fetch_row($r);
}

/**
 * NEW (spec 23): what to do with an expired target, from its results: restart with a new target, extend the deadline,
 * or keep it closed. Returns ['choice' => new|extend|close, 'title', 'why', 'line', 'new_deadline' (extend), 'new_value' (new)].
 */
function tg_expiry_advice(array $t, array $c): array
{
    $pct = (float) ($c['pct'] ?? 0); $u = $t['unit'] ?: '';
    $recent = $c['quiet_days'] !== null && $c['quiet_days'] < TG_QUIET_DAYS;
    $end = $c['end'] ? date('d M Y', strtotime($c['end'])) : '';
    $out = ['new_deadline' => null, 'new_value' => null];
    if ($c['status'] === 'Achieved' || ($c['target'] && $pct >= 100)) {
        $out += ['choice' => 'close', 'title' => 'Keep it closed', 'why' => 'The target was achieved (' . round($pct, 1) . '%). Keep it closed for the record; create a new target if you want to go further.'];
    } elseif ($c['kind'] === 'sum' && $pct >= 75 && $recent && $c['pace_per_day'] > 0 && $c['remaining'] > 0) {
        $days = (int) ceil($c['remaining'] / $c['pace_per_day']);
        $out['new_deadline'] = date('Y-m-d', strtotime('+' . max(7, $days) . ' days'));
        $out += ['choice' => 'extend', 'title' => 'Extend the deadline', 'why' => round($pct, 1) . '% was reached by ' . $end . ' and results are still coming in: at the current pace the remaining ' . tg_fmt($c['remaining'], $u) . ' need about ' . $days . ' more day(s) — extend to around ' . date('d M Y', strtotime($out['new_deadline'])) . '.'];
    } elseif ($c['kind'] === 'rate' && $c['target'] && (float) $c['actual'] >= 0.9 * (float) $c['target']) {
        $out['new_deadline'] = date('Y-m-d', strtotime('+30 days'));
        $out += ['choice' => 'extend', 'title' => 'Extend the deadline', 'why' => 'The rate reached ' . tg_fmt($c['actual'], $u) . ' against ' . tg_fmt($c['target'], $u) . ': it is close — extend the period (for example 30 days) to confirm it.'];
    } elseif ($pct >= 30 && ($c['records'] ?? 0) > 0) {
        $plan = $c['kind'] === 'sum' && $c['pace_per_day'] > 0 && $c['days_total'] ? round($c['pace_per_day'] * $c['days_total']) : null;
        $out['new_value'] = $plan;
        $out += ['choice' => 'new', 'title' => 'Create a new target and restart', 'why' => 'Only ' . round($pct, 1) . '% was reached by ' . $end . ($recent ? '' : ' and there has been no result recently') . ': restart with a new target and plan' . ($plan ? ' — a realistic value at the pace seen is about ' . tg_fmt($plan, $u) . ' for the same length of time' : '') . '.'];
    } else {
        $out += ['choice' => 'close', 'title' => 'Keep it closed', 'why' => ($c['records'] ?? 0) ? 'Only ' . round($pct, 1) . '% was reached by ' . $end . ': keep it closed and review what prevented it before setting a new target.' : 'Nothing was recorded for this target before ' . $end . ': keep it closed, or create a new target only once the work and its recording are planned.'];
    }
    $out['line'] = 'Expired — recommended: ' . $out['title'] . '. ' . $out['why'];
    return $out;
}

/** Plain recommendations to bring a target back on track. */
function tg_recommend(mysqli $conn, array $t, array $c): array
{
    $o = []; $u = $t['unit'] ?: ''; $fmt = function ($v) { return number_format((float) $v, (floor((float) $v) == (float) $v) ? 0 : 1); };
    if (!empty($c['decision'])) { return [$c['decision']['line']]; } // NEW (spec 23): an expired target gets the decision advice only
    if (in_array($c['status'], ['Achieved', 'Cancelled'], true)) { return $o; }
    if ($c['kind'] === 'sum' && $c['need_per_day'] !== null && $c['pace_per_day'] !== null && $c['need_per_day'] > $c['pace_per_day'] * 1.05) {
        $o[] = 'Increase the pace: ' . $fmt($c['need_per_day'] * 7) . ' ' . $u . ' per week are needed, against ' . $fmt($c['pace_per_day'] * 7) . ' per week so far'
            . ($c['pace_per_day'] > 0 ? ' (+' . round(100 * ($c['need_per_day'] / $c['pace_per_day'] - 1)) . '%).' : '.');
    }
    if ($c['forecast_date'] && $c['end'] && $c['forecast_date'] > $c['end']) { $o[] = 'At the current pace the target is reached on ' . date('d M Y', strtotime($c['forecast_date'])) . ', after the deadline (' . date('d M Y', strtotime($c['end'])) . ').'; }
    if ($c['quiet_days'] !== null && $c['quiet_days'] >= TG_QUIET_DAYS) { $o[] = 'No qualifying result for ' . $c['quiet_days'] . ' days: hold a review with the team and agree on the next actions.'; }
    if ($c['records'] === 0 && $c['status'] !== 'Not Started') { $o[] = 'Nothing has been recorded yet in ' . TG_MEASURES[$t['measure']][2] . ': check that the work is recorded there.'; }
    foreach (tg_milestones($conn, (int) $t['project_id']) as $m) {
        if ($m['late']) { $o[] = 'Milestone “' . $m['title'] . '” is late (due ' . date('d M', strtotime($m['due_date'])) . ', ' . $m['progress'] . '% done): support or reassign ' . ($m['late_tasks'] ? 'the late tasks (' . count($m['late_tasks']) . ')' : 'its owners') . '.'; }
        elseif (!$m['n'] && $m['due_date'] && $m['due_date'] <= date('Y-m-d', strtotime('+14 days'))) { $o[] = 'Milestone “' . $m['title'] . '” is due soon and has no task: create the tasks for it.'; }
    }
    $pend = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM tasks WHERE project_id = " . (int) $t['project_id'] . " AND status = 'Completed'"))[0];
    if ($pend) { $o[] = $pend . ' task(s) of this target wait for review: approve them so they count.'; }
    if ($c['status'] === 'Behind Schedule' && count(tg_team($conn, $t)) <= 1) { $o[] = 'One person carries this target: consider adding team members.'; }
    return array_slice(array_values(array_unique($o)), 0, 6);
}

/** Recalculate, store, keep the daily snapshot, record status changes and send warnings. Returns the computation. */
function tg_refresh(mysqli $conn, int $pid, bool $alerts = true): ?array
{
    $t = tg_get($conn, $pid);
    if (!$t) { return null; }
    $c = tg_compute($conn, $t);
    $now = date('Y-m-d H:i:s'); $today = date('Y-m-d');
    $old = $t['auto_status'] ?? null;
    if ($t['defined']) {
        $s = mysqli_prepare($conn, 'UPDATE tg_targets SET auto_status = ?, actual = ?, pct = ?, expected_pct = ?, last_activity_at = ?, computed_at = ? WHERE project_id = ?');
        $a = $c['actual']; $p = $c['pct']; $e = $c['expected_pct']; $l = $c['last_at'];
        mysqli_stmt_bind_param($s, 'sdddssi', $c['status'], $a, $p, $e, $l, $now, $pid); mysqli_stmt_execute($s);
        $s = mysqli_prepare($conn, 'REPLACE INTO tg_snapshots (project_id, day, actual, pct, expected_pct, status) VALUES (?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'isddds', $pid, $today, $a, $p, $e, $c['status']); mysqli_stmt_execute($s);
        if ($old !== $c['status']) {
            tg_history($conn, $pid, null, 'status', 'status', $old ?: '—', $c['status'], 'Calculated: ' . ($c['pct'] !== null ? $c['pct'] . '% achieved' : 'no value') . ($c['expected_pct'] !== null ? ', ' . $c['expected_pct'] . '% expected by now' : '') . '.');
            if ($alerts && $old !== null && in_array($c['status'], ['At Risk', 'Behind Schedule', 'Expired'], true)) { tg_alert($conn, $t, 'status_' . $c['status'], 0, $t['project_name'] . ': ' . $c['status'], tg_status_line($t, $c)); }
            if ($alerts && $old !== null && $c['status'] === 'Achieved') { tg_alert($conn, $t, 'achieved', 0, $t['project_name'] . ': target achieved', 'Achieved ' . tg_fmt($c['actual'], $t['unit']) . ' of ' . tg_fmt($c['target'], $t['unit']) . '.'); }
        }
        if ($alerts && !in_array($c['status'], ['Achieved', 'Cancelled', 'Not Started'], true) && $c['quiet_days'] !== null && $c['quiet_days'] >= TG_QUIET_DAYS) {
            tg_alert($conn, $t, 'quiet', 0, $t['project_name'] . ': no recent activity', 'No qualifying result for ' . $c['quiet_days'] . ' days.', 7);
        }
        if ($alerts && !in_array($c['status'], ['Achieved', 'Cancelled'], true)) {
            foreach (tg_milestones($conn, $pid) as $m) {
                if ($m['late'] && $m['alerted_at'] !== $today) {
                    $owners = array_filter(array_map('intval', explode(',', (string) $m['owner_ids'])));
                    foreach ($m['late_tasks'] as $lt) { if ($lt['assigned_to']) { $owners[] = (int) $lt['assigned_to']; } }
                    tg_alert($conn, $t, 'milestone', (int) $m['id'], 'Milestone late: ' . $m['title'], $t['project_name'] . ' — due ' . date('d M', strtotime($m['due_date'])) . ', ' . $m['progress'] . '% done.', 3, $owners);
                }
                if ($m['done'] && !$m['done_at']) { mysqli_query($conn, "UPDATE tg_milestones SET done_at = '$now' WHERE id = " . (int) $m['id']); tg_history($conn, $pid, null, 'milestone', $m['title'], null, 'Completed', 'All linked tasks approved.'); }
                if (!$m['done'] && $m['done_at']) { mysqli_query($conn, 'UPDATE tg_milestones SET done_at = NULL WHERE id = ' . (int) $m['id']); }
            }
        }
    }
    return $c;
}

function tg_fmt($v, ?string $unit): string
{
    if ($v === null) { return '—'; }
    $n = number_format((float) $v, floor((float) $v) == (float) $v ? 0 : 1);
    return $unit === 'RWF' ? 'RWF ' . $n : ($unit === '%' ? $n . '%' : $n . ($unit ? ' ' . $unit : ''));
}

function tg_status_line(array $t, array $c): string
{
    return tg_fmt($c['actual'], $t['unit']) . ' of ' . tg_fmt($c['target'], $t['unit']) . ' (' . ($c['pct'] ?? 0) . '%)' . ($c['expected_pct'] !== null && $c['kind'] !== 'rate' ? '; ' . $c['expected_pct'] . '% expected by now' : '')
        . ($c['end'] && date('Y-m-d') > $c['end'] ? '; deadline passed on ' . date('d M Y', strtotime($c['end'])) : ($c['days_left'] !== null ? '; ' . $c['days_left'] . ' day(s) left' : '')) . '.';
}

/** A warning to the owner, the team and the managers — once per kind per $everyDays days. */
function tg_alert(mysqli $conn, array $t, string $kind, int $ref, string $title, string $msg, int $everyDays = 1, array $extra = []): void
{
    $pid = (int) $t['project_id']; $since = date('Y-m-d', strtotime('-' . max(0, $everyDays - 1) . ' days'));
    $k = mysqli_real_escape_string($conn, $kind);
    if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM tg_alerts WHERE project_id = $pid AND kind = '$k' AND ref_id = $ref AND sent_on >= '$since' LIMIT 1"))) { return; }
    $today = date('Y-m-d'); mysqli_query($conn, "INSERT INTO tg_alerts (project_id, kind, ref_id, sent_on) VALUES ($pid, '$k', $ref, '$today')");
    if ($ref && $kind === 'milestone') { mysqli_query($conn, "UPDATE tg_milestones SET alerted_at = '$today' WHERE id = $ref"); }
    $to = array_merge(tg_team($conn, $t), $extra);
    $r = mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1 AND role IN ('Admin', 'Manager')"); while ($r && ($x = mysqli_fetch_row($r))) { $to[] = (int) $x[0]; }
    foreach (array_unique(array_filter($to)) as $u) { try { notifyUser($conn, $u, $title, $msg . ' Open RM Targets.'); } catch (Throwable $e) {} }
}

/** Recalculates every open target (at most once an hour; warnings are sent from here). */
function tg_sweep(mysqli $conn, bool $force = false): int
{
    tg_ensure($conn);
    if (!$force && (int) tg_setting($conn, 'last_sweep', '0') > time() - 3600) { return 0; }
    tg_setting_set($conn, 'last_sweep', (string) time());
    $n = 0;
    $r = mysqli_query($conn, "SELECT project_id FROM tg_targets WHERE cancelled_at IS NULL AND (auto_status IS NULL OR auto_status <> 'Achieved' OR computed_at < '" . date('Y-m-d H:i:s', strtotime('-1 day')) . "')");
    $ids = []; while ($r && ($x = mysqli_fetch_row($r))) { $ids[] = (int) $x[0]; }
    foreach ($ids as $id) { try { tg_refresh($conn, $id); $n++; } catch (Throwable $e) { error_log('tg_refresh ' . $id . ': ' . $e->getMessage()); } }
    return $n;
}

/**
 * Saves the definition. A change of the expected value or of the deadline needs a reason (kept in the history with the
 * old and new values). Returns an error or null.
 */
function tg_save(mysqli $conn, int $pid, array $in, int $actor): ?string
{
    tg_ensure($conn);
    $cur = tg_get($conn, $pid); if (!$cur) { return 'Target not found.'; }
    $measure = (string) ($in['measure'] ?? ''); if (!isset(TG_MEASURES[$measure])) { return 'Choose how the target is measured.'; }
    $val = ($in['target_value'] ?? '') === '' ? null : (float) $in['target_value'];
    if ($val === null || $val <= 0) { return 'Give the expected achievement (a number above 0).'; }
    if (TG_MEASURES[$measure][1] === '%' && $val > 100) { return 'A percentage target cannot be above 100.'; }
    $cat = in_array($in['category'] ?? '', TG_CATEGORIES, true) ? $in['category'] : 'Other';
    $unit = mb_substr(trim((string) ($in['unit'] ?? '')), 0, 30) ?: TG_MEASURES[$measure][1];
    $scope = ($in['scope'] ?? '') === 'team' ? 'team' : 'business';
    $owner = (int) ($in['owner_id'] ?? 0) ?: null;
    $team = implode(',', array_unique(array_filter(array_map('intval', (array) ($in['team'] ?? [])))));
    $dept = (int) ($in['department_id'] ?? 0) ?: null;
    $params = array_filter(['product_id' => (int) ($in['p_product'] ?? 0) ?: null, 'branch_id' => (int) ($in['p_branch'] ?? 0) ?: null, 'service_id' => (int) ($in['p_service'] ?? 0) ?: null,
        'new_only' => !empty($in['p_new_only']) ? 1 : null, 'linked_only' => !empty($in['p_linked_only']) ? 1 : null, 'category' => trim((string) ($in['p_category'] ?? '')) ?: null], function ($v) { return $v !== null; });
    $pj = $params ? json_encode($params) : null;
    $reason = trim((string) ($in['change_reason'] ?? ''));
    $now = date('Y-m-d H:i:s');
    if ($cur['defined']) {
        $changes = [];
        if ((float) $cur['target_value'] !== $val) { $changes[] = ['target_value', tg_fmt($cur['target_value'], $cur['unit']), tg_fmt($val, $unit)]; }
        if ($cur['measure'] !== $measure) { $changes[] = ['measure', TG_MEASURES[$cur['measure']][0], TG_MEASURES[$measure][0]]; }
        if ((string) ($cur['params'] ?? '') !== (string) $pj) { $changes[] = ['measure_filters', (string) $cur['params'], (string) $pj]; }
        if (($in['end_date'] ?? null) !== null && (string) $cur['end_date'] !== (string) $in['end_date']) { $changes[] = ['deadline', $cur['end_date'] ?: '—', $in['end_date'] ?: '—']; }
        if (($in['start_date'] ?? null) !== null && (string) $cur['start_date'] !== (string) $in['start_date']) { $changes[] = ['start_date', $cur['start_date'] ?: '—', $in['start_date'] ?: '—']; }
        if ($changes && mb_strlen($reason) < 5) { return 'Give the reason for changing ' . implode(', ', array_map(function ($c) { return str_replace('_', ' ', $c[0]); }, $changes)) . ' (kept in the history).'; }
        $s = mysqli_prepare($conn, 'UPDATE tg_targets SET category = ?, unit = ?, target_value = ?, measure = ?, params = ?, scope = ?, owner_id = ?, team_ids = ?, department_id = ?, updated_at = ? WHERE project_id = ?');
        mysqli_stmt_bind_param($s, 'ssdsssisisi', $cat, $unit, $val, $measure, $pj, $scope, $owner, $team, $dept, $now, $pid); mysqli_stmt_execute($s);
        foreach ($changes as [$f, $o, $n]) { tg_history($conn, $pid, $actor, $f === 'deadline' ? 'deadline' : 'value', $f, $o, $n, $reason); }
        $old = [(string) $cur['owner_id'], (string) $cur['team_ids']]; if ($old !== [(string) $owner, $team]) { tg_history($conn, $pid, $actor, 'team', 'owner / team', implode(' / ', $old), $owner . ' / ' . $team, $reason ?: null); }
    } else {
        $dl = ($in['end_date'] ?? '') ?: null;
        $s = mysqli_prepare($conn, 'INSERT INTO tg_targets (project_id, category, unit, target_value, original_value, original_deadline, measure, params, scope, owner_id, team_ids, department_id, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'issddssssisiiss', $pid, $cat, $unit, $val, $val, $dl, $measure, $pj, $scope, $owner, $team, $dept, $actor, $now, $now); mysqli_stmt_execute($s);
        tg_history($conn, $pid, $actor, 'created', 'definition', null, TG_MEASURES[$measure][0] . ': ' . tg_fmt($val, $unit) . ($dl ? ' by ' . $dl : ''), 'Target defined');
    }
    return null;
}

/** Authorized manual adjustment (needs targets permission "adjust"): amount, reason and evidence. */
function tg_adjust(mysqli $conn, int $pid, float $amount, ?int $uid, string $reason, string $evidence, int $actor): ?string
{
    $t = tg_get($conn, $pid);
    if (!$t || !$t['defined']) { return 'Define the target first.'; }
    if (TG_MEASURES[$t['measure']][3] !== 'sum') { return 'Percentages and milestone progress are calculated only; they cannot be adjusted.'; }
    if ($amount == 0.0) { return 'Give the amount to add (or a negative amount to remove).'; }
    if (mb_strlen(trim($reason)) < 10) { return 'Explain why the adjustment is needed (at least 10 characters).'; }
    if (mb_strlen(trim($evidence)) < 3) { return 'Give the evidence (document, receipt, reference …).'; }
    $now = date('Y-m-d H:i:s'); $r = mb_substr(trim($reason), 0, 400); $e = mb_substr(trim($evidence), 0, 300);
    $s = mysqli_prepare($conn, 'INSERT INTO tg_adjustments (project_id, amount, user_id, reason, evidence, recorded_by, recorded_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'idissis', $pid, $amount, $uid, $r, $e, $actor, $now); mysqli_stmt_execute($s);
    tg_history($conn, $pid, $actor, 'adjustment', 'actual', null, ($amount > 0 ? '+' : '') . tg_fmt($amount, $t['unit']), $r . ' · evidence: ' . $e);
    tg_refresh($conn, $pid, false);
    return null;
}

function tg_cancel(mysqli $conn, int $pid, string $reason, int $actor): ?string
{
    $t = tg_get($conn, $pid);
    if (!$t || !$t['defined']) { return 'Define the target first.'; }
    if (!empty($t['cancelled_at'])) { return 'Already cancelled.'; }
    if (mb_strlen(trim($reason)) < 5) { return 'Give the reason for cancelling.'; }
    $now = date('Y-m-d H:i:s'); $r = mb_substr(trim($reason), 0, 300);
    $s = mysqli_prepare($conn, 'UPDATE tg_targets SET cancelled_at = ?, cancelled_by = ?, cancel_reason = ? WHERE project_id = ?'); mysqli_stmt_bind_param($s, 'sisi', $now, $actor, $r, $pid); mysqli_stmt_execute($s);
    tg_history($conn, $pid, $actor, 'status', 'status', $t['auto_status'] ?: '—', 'Cancelled', $r);
    tg_refresh($conn, $pid, false);
    return null;
}

function tg_pill(string $st): string
{
    $c = ['Not Started' => '#5B6275;background:#EEF0F5', 'On Track' => '#0A7A4B;background:#E7F6EE', 'At Risk' => '#8A3305;background:#FFF0E6', 'Behind Schedule' => '#B42318;background:#FDECEC',
          'Achieved' => '#1E2FE0;background:#E8EDFD', 'Expired' => '#fff;background:#6B7287', 'Cancelled' => '#8A90A3;background:#F1F2F6'][$st] ?? '#333;background:#eee';
    return '<span style="color:' . $c . ';padding:2px 9px;border-radius:10px;font-size:12px;font-weight:600;white-space:nowrap">' . tg_e($st) . '</span>';
}

/** Progress bar with a marker at the expected progress for today. */
function tg_bar(?float $pct, ?float $expected, string $status): string
{
    $col = ['On Track' => '#0FA968', 'At Risk' => '#E8590C', 'Behind Schedule' => '#E24B4A', 'Expired' => '#6B7287', 'Achieved' => '#1E2FE0'][$status] ?? '#8A90A3';
    $w = max(0, min(100, (float) $pct));
    return '<div style="position:relative;height:9px;background:#EEF0F5;border-radius:5px;min-width:110px" title="' . tg_e(($pct ?? 0) . '% achieved' . ($expected !== null ? ' · ' . $expected . '% expected by now' : '')) . '">'
        . '<div style="width:' . $w . '%;height:9px;background:' . $col . ';border-radius:5px"></div>'
        . ($expected !== null && $expected < 100 ? '<div style="position:absolute;top:-3px;left:' . max(0, min(100, $expected)) . '%;width:2px;height:15px;background:#1E2333" title="expected by now"></div>' : '') . '</div>';
}

/**
 * The verified records counted (latest first, at most $limit): what the achievement is made of.
 * Each: [date, label, value, employee, link].
 */
function tg_evidence(mysqli $conn, array $t, string $from, string $to, int $limit = 30): array
{
    $p = $t['p']; $pid = (int) $t['project_id']; $pr = (int) ($p['product_id'] ?? 0); $L = (int) $limit;
    $f = mysqli_real_escape_string($conn, $from); $tt = mysqli_real_escape_string($conn, $to);
    $team = $t['scope'] === 'team' ? (tg_team($conn, $t) ?: [0]) : null;
    $in = function (string $col) use ($team) { return $team === null ? '' : " AND $col IN (" . implode(',', $team) . ')'; };
    $br = function (string $col) use ($p) { return !empty($p['branch_id']) ? " AND $col = " . (int) $p['branch_id'] : ''; };
    $q = function (string $sql) use ($conn) { try { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { return []; } };
    $okSale = "s.status NOT IN ('Cancelled', 'Pending Discount Approval', 'Pending Price Approval') AND s.cancelled_at IS NULL";
    $prod = $pr ? " AND EXISTS (SELECT 1 FROM sale_items si WHERE si.sale_id = s.id AND si.product_id = $pr)" : '';
    switch ($t['measure']) {
        case 'sales_revenue': case 'sales_count': case 'units_sold':
            $rs = $q("SELECT s.sale_date d, s.id, c.name cn, s.total_amount v, u.names e FROM sales s LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN users u ON u.id = s.recorded_by WHERE $okSale AND s.sale_date BETWEEN '$f' AND '$tt'$prod" . $in('s.recorded_by') . $br('s.branch_id') . " ORDER BY s.id DESC LIMIT $L");
            return array_map(function ($x) { return [$x['d'], 'Sale #' . $x['id'] . ($x['cn'] ? ' — ' . $x['cn'] : ''), tg_fmt($x['v'], 'RWF'), $x['e'], '../sales/invoice.php?id=' . $x['id']]; }, $rs);
        case 'payments_received': case 'paying_customers':
            $rs = $q("SELECT s.fully_paid_at d, s.id, c.name cn, s.total_amount v, u.names e FROM sales s LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN users u ON u.id = s.recorded_by WHERE s.status <> 'Cancelled' AND s.fully_paid_at IS NOT NULL AND DATE(s.fully_paid_at) BETWEEN '$f' AND '$tt'$prod" . $in('s.recorded_by') . $br('s.branch_id') . " ORDER BY s.fully_paid_at DESC LIMIT $L");
            return array_map(function ($x) { return [$x['d'], 'Paid sale #' . $x['id'] . ($x['cn'] ? ' — ' . $x['cn'] : ''), tg_fmt($x['v'], 'RWF'), $x['e'], '../sales/invoice.php?id=' . $x['id']]; }, $rs);
        case 'new_customers':
            return array_map(function ($x) { return [$x['d'], $x['name'], '1', (string) $x['e'], '../customers/view.php?id=' . $x['id']]; }, $q("SELECT c.id, c.name, r.registered_at d, u.names e FROM customer_registrations r JOIN customers c ON c.id = r.customer_id
                LEFT JOIN users u ON u.id = r.registered_by WHERE DATE(r.registered_at) BETWEEN '$f' AND '$tt'" . $in('r.registered_by') . " ORDER BY r.registered_at DESC LIMIT $L"));
        case 'leads_converted': case 'leads_created':
            $c = $t['measure'] === 'leads_converted' ? "(l.status = 'Won' OR l.customer_id IS NOT NULL) AND l.converted_at IS NOT NULL AND DATE(l.converted_at)" : 'DATE(l.created_at)';
            return array_map(function ($x) { return [$x['d'], $x['name'] . ' (' . $x['status'] . ')', '1', $x['e'], '../marketing/lead.php?id=' . $x['id']]; },
                $q("SELECT l.id, l.name, l.status, COALESCE(l.converted_at, l.created_at) d, u.names e FROM mkt_leads l LEFT JOIN users u ON u.id = l.owner_id WHERE $c BETWEEN '$f' AND '$tt'" . ($pr ? " AND l.product_id = $pr" : '') . $in('l.owner_id') . " ORDER BY l.id DESC LIMIT $L"));
        case 'income_received':
            return array_map(function ($x) { return [$x['transaction_date'], ($x['ref_no'] ?: '#' . $x['id']) . ' — ' . $x['category'], tg_fmt($x['amount'], 'RWF'), $x['e'], '../transactions/view.php?id=' . $x['id']]; },
                $q("SELECT x.id, x.ref_no, x.category, x.amount, x.transaction_date, u.names e FROM transactions x LEFT JOIN users u ON u.id = x.recorded_by WHERE x.transaction_type = 'Income' AND x.status = 'approved' AND x.deleted_at IS NULL AND x.transaction_date BETWEEN '$f' AND '$tt'"
                . (!empty($p['linked_only']) ? " AND x.project_id = $pid" : '') . (!empty($p['category']) ? " AND x.category = '" . mysqli_real_escape_string($conn, (string) $p['category']) . "'" : '') . $in('x.recorded_by') . $br('x.branch_id') . " ORDER BY x.id DESC LIMIT $L"));
        case 'tasks_approved': case 'milestones_done':
            return array_map(function ($x) { return [$x['d'], 'Task #' . $x['id'] . ' — ' . $x['title'], 'approved', $x['e'], '../tasks/view.php?id=' . $x['id']]; },
                $q("SELECT t.id, t.title, COALESCE(t.reviewed_at, t.submitted_at) d, u.names e FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE t.project_id = $pid AND t.status = 'Approved' ORDER BY d DESC LIMIT $L"));
        case 'sq_completed': case 'sq_within_pct':
            return array_map(function ($x) { return [$x['d'], $x['number'] . ' — ' . $x['name'], $x['status'], $x['e'], '../service_queue/view.php?id=' . $x['id']]; },
                $q("SELECT t.id, t.number, t.name, t.status, COALESCE(t.completed_at, t.started_at) d, u.names e FROM sq_tickets t LEFT JOIN users u ON u.id = t.assigned_to WHERE " . ($t['measure'] === 'sq_completed' ? "t.status = 'Completed' AND DATE(t.completed_at)" : 't.started_at IS NOT NULL AND DATE(t.started_at)')
                . " BETWEEN '$f' AND '$tt'" . (!empty($p['service_id']) ? ' AND t.product_id = ' . (int) $p['service_id'] : '') . $in('t.assigned_to') . $br('t.branch_id') . " ORDER BY t.id DESC LIMIT $L"));
        case 'delegations_done':
            return array_map(function ($x) { return [$x['verified_at'], 'Delegation #' . $x['id'], 'verified', $x['e'], '../delegations/view.php?id=' . $x['id']]; },
                $q("SELECT d.id, d.verified_at, u.names e FROM dl_delegations d LEFT JOIN users u ON u.id = d.created_by WHERE d.verified_at IS NOT NULL AND DATE(d.verified_at) BETWEEN '$f' AND '$tt'" . ($pr ? " AND d.product_id = $pr" : '') . $in('d.created_by') . " ORDER BY d.id DESC LIMIT $L"));
    }
    return [];
}

/* ================================================================== performance (spec 18, Task 4.7) */

/**
 * The Best Performer score — transparent, out of 100, never from the number of tasks alone:
 *   Verified results    45  30 × (own verified result ÷ the top contributor's) + 15 × (own result ÷ fair share of the
 *                           target, capped at 1; fair share = target ÷ people responsible)
 *   Quality             20  average reviewer score of the approved tasks × share of tasks approved (not rejected);
 *                           verified module records without reviewed tasks count 15 of 20
 *   Timeliness          15  approved tasks finished by their due date ÷ approved tasks with a due date, minus overdue
 *                           cases recorded by Tasks; no dated task = 7.5 (neutral)
 *   Responsibility      10  milestones owned and completed (6) + role on the target: owner 4, team or milestone
 *                           owner 3, contributor outside the team 1
 * Only people with a verified contribution (a counted record or an approved task of the target) can be suggested.
 */
const TG_SCORE_PARTS = ['results' => 45, 'quality' => 20, 'timeliness' => 15, 'responsibility' => 10];

function tg_people(mysqli $conn, array $t, array $c): array
{
    tg_ensure($conn);
    $pid = (int) $t['project_id']; $team = tg_team($conn, $t); $ms = tg_milestones($conn, $pid);
    $ids = array_merge($team, array_keys($c['by_user']));
    $msOwn = [];
    foreach ($ms as $m) { foreach (array_filter(array_map('intval', explode(',', (string) $m['owner_ids']))) as $u) { $msOwn[$u][] = $m; $ids[] = $u; } }
    $tasks = mysqli_fetch_all(mysqli_query($conn, "SELECT id, title, assigned_to, status, due_date, submitted_at, reviewed_at, performance_score FROM tasks WHERE project_id = $pid AND status <> 'Cancelled' AND assigned_to IS NOT NULL"), MYSQLI_ASSOC);
    foreach ($tasks as $x) { $ids[] = (int) $x['assigned_to']; }
    $od = []; try { $r = mysqli_query($conn, "SELECT o.user_id, COUNT(*) n FROM task_overdue o JOIN tasks t ON t.id = o.task_id WHERE t.project_id = $pid GROUP BY o.user_id"); while ($r && ($x = mysqli_fetch_assoc($r))) { $od[(int) $x['user_id']] = (int) $x['n']; } } catch (Throwable $e) {}
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) { return []; }
    $names = []; $r = mysqli_query($conn, 'SELECT id, names FROM users WHERE id IN (' . implode(',', $ids) . ')'); while ($r && ($x = mysqli_fetch_assoc($r))) { $names[(int) $x['id']] = $x['names']; }
    $vals = $c['by_user']; $max = $vals ? max(array_map('floatval', $vals)) : 0.0;
    $nResp = max(1, count($team));
    $out = [];
    foreach ($ids as $u) {
        $mine = array_values(array_filter($tasks, function ($x) use ($u) { return (int) $x['assigned_to'] === $u; }));
        $appr = array_values(array_filter($mine, function ($x) { return $x['status'] === 'Approved'; }));
        $rej = count(array_filter($mine, function ($x) { return $x['status'] === 'Rejected'; }));
        $dated = array_values(array_filter($appr, function ($x) { return $x['due_date']; }));
        $onTime = count(array_filter($dated, function ($x) { $d = $x['submitted_at'] ?: $x['reviewed_at']; return $d && substr((string) $d, 0, 10) <= $x['due_date']; }));
        $scores = array_values(array_filter(array_map(function ($x) { return $x['performance_score'] !== null ? (float) $x['performance_score'] : null; }, $appr), function ($v) { return $v !== null; }));
        $v = (float) ($vals[$u] ?? 0);
        // results
        if ($c['kind'] === 'sum' || $c['kind'] === 'progress') { $fair = $c['target'] ? $c['target'] / $nResp : 0; $res = ($max > 0 ? 30 * $v / $max : 0) + ($fair > 0 ? 15 * min(1, $v / $fair) : 0); }
        else { $res = $c['target'] ? 45 * min(1, $v / $c['target']) : 0; }
        // quality
        if ($appr || $rej) { $q = 20 * ($scores ? array_sum($scores) / count($scores) / 100 : 0.75) * (count($appr) / max(1, count($appr) + $rej)); }
        else { $q = $v > 0 ? 15 : 0; }
        // timeliness
        $tm = $dated ? 15 * $onTime / count($dated) : 7.5; $tm = max(0, $tm - 2 * ($od[$u] ?? 0)); if (!$appr && $v <= 0) { $tm = 0; }
        // responsibility
        $own = $msOwn[$u] ?? []; $ownDone = count(array_filter($own, function ($m) { return $m['done']; }));
        $role = (int) $t['owner_id'] === $u ? 4 : (in_array($u, $team, true) || $own ? 3 : 1);
        $resp = ($own ? 6 * $ownDone / count($own) : 0) + $role;
        $verified = $v > 0 || count($appr) > 0;
        $score = round($res + $q + $tm + $resp, 1);
        $out[$u] = ['id' => $u, 'name' => $names[$u] ?? '#' . $u, 'role' => (int) $t['owner_id'] === $u ? 'Owner' : (in_array($u, $team, true) ? 'Team member' : ($own ? 'Milestone owner' : 'Contributor')),
            'result' => $v, 'share' => ($c['kind'] === 'sum' && $c['actual']) ? round(100 * $v / (float) $c['actual'], 1) : null,
            'tasks' => count($mine), 'approved' => count($appr), 'rejected' => $rej, 'dated' => count($dated), 'on_time' => $onTime, 'overdue_cases' => $od[$u] ?? 0,
            'avg_review' => $scores ? round(array_sum($scores) / count($scores), 1) : null, 'ms_owned' => count($own), 'ms_done' => $ownDone,
            'parts' => ['results' => round($res, 1), 'quality' => round($q, 1), 'timeliness' => round($tm, 1), 'responsibility' => round($resp, 1)], 'score' => $score, 'eligible' => $verified,
            'approved_tasks' => array_map(function ($x) { return '#' . $x['id'] . ' ' . $x['title']; }, array_slice($appr, 0, 10))];
    }
    uasort($out, function ($a, $b) { return [$b['eligible'], $b['score'], $b['result']] <=> [$a['eligible'], $a['score'], $a['result']]; });
    return $out;
}

/** The suggested best performer (eligible, highest score) or null. */
function tg_best(array $people): ?array { foreach ($people as $p) { if ($p['eligible'] && $p['score'] > 0) { return $p; } } return null; }

function tg_rec_ensure(mysqli $conn): void
{
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS tg_recognitions (id INT(11) NOT NULL AUTO_INCREMENT, project_id INT(11) NOT NULL, user_id INT(11) NOT NULL, suggested_user_id INT(11) NULL, score DECIMAL(6,1) NULL,
        details TEXT NULL, status VARCHAR(12) NOT NULL, note VARCHAR(500) NULL, decided_by INT(11) NOT NULL, decided_at DATETIME NOT NULL, PRIMARY KEY (id), KEY p (project_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

/** Latest management decision on the best performer of a target (or null). */
function tg_recognition(mysqli $conn, int $pid): ?array
{
    tg_rec_ensure($conn);
    $r = mysqli_query($conn, "SELECT r.*, u.names who, d.names decider FROM tg_recognitions r LEFT JOIN users u ON u.id = r.user_id LEFT JOIN users d ON d.id = r.decided_by WHERE r.project_id = $pid ORDER BY r.id DESC LIMIT 1");
    return ($r ? mysqli_fetch_assoc($r) : null) ?: null;
}

/**
 * Management confirms the recognition after reviewing the evidence: the suggested person, or someone else (reason
 * needed); or withdraws it. The scores and evidence at that moment are kept with the decision.
 */
function tg_recognize(mysqli $conn, int $pid, int $uid, string $status, string $note, int $actor): ?string
{
    tg_rec_ensure($conn);
    $t = tg_get($conn, $pid); if (!$t) { return 'Target not found.'; }
    $c = tg_compute($conn, $t); $people = tg_people($conn, $t, $c); $best = tg_best($people);
    if (!in_array($status, ['Confirmed', 'Withdrawn'], true)) { return 'Unknown decision.'; }
    if ($status === 'Confirmed' && !isset($people[$uid])) { return 'Choose a person who worked on this target.'; }
    if ($status === 'Confirmed' && !$people[$uid]['eligible']) { return 'This person has no verified contribution on this target.'; }
    if ($status === 'Confirmed' && $best && $uid !== $best['id'] && mb_strlen(trim($note)) < 10) { return 'Explain why someone other than the suggested best performer is recognised (at least 10 characters).'; }
    if ($status === 'Withdrawn' && mb_strlen(trim($note)) < 5) { return 'Give the reason for withdrawing the recognition.'; }
    $now = date('Y-m-d H:i:s'); $sug = $best['id'] ?? null; $score = $people[$uid]['score'] ?? null; $n = mb_substr(trim($note), 0, 500);
    $det = json_encode(array_map(function ($p) { return array_intersect_key($p, array_flip(['name', 'role', 'result', 'share', 'approved', 'rejected', 'on_time', 'dated', 'avg_review', 'ms_done', 'ms_owned', 'parts', 'score'])); }, $people));
    $s = mysqli_prepare($conn, 'INSERT INTO tg_recognitions (project_id, user_id, suggested_user_id, score, details, status, note, decided_by, decided_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iiidsssis', $pid, $uid, $sug, $score, $det, $status, $n, $actor, $now); mysqli_stmt_execute($s);
    $name = $people[$uid]['name'] ?? ('#' . $uid);
    tg_history($conn, $pid, $actor, 'recognition', 'best performer', $sug ? ($people[$sug]['name'] . ' (suggested, ' . $people[$sug]['score'] . ')') : null, $status . ': ' . $name . ($score !== null ? ' (' . $score . ')' : ''), $n ?: null);
    if ($status === 'Confirmed') { try { notifyUser($conn, $uid, 'Recognised as best performer', 'You are recognised as the best performer on the target "' . $t['project_name'] . '". Well done!'); } catch (Throwable $e) {} }
    return null;
}