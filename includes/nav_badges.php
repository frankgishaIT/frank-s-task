<?php
/**
 * NEW FILE: includes/nav_badges.php — pending-item counters for the sidebar (spec 18, Task 3).
 *
 * Each module counts the items that wait for the logged-in employee's ACTION (assigned to them, or waiting for a
 * decision they are allowed to take). Closed, completed, cancelled and rejected items are never counted.
 * Counts change only when the item itself changes status in its module: opening a module does NOT resolve anything.
 *
 * "New" is kept apart from "pending": nav_seen records when the employee last opened each module; pending items
 * created after that moment are "new" (shown in the badge tooltip and as a ring). Opening the module clears "new"
 * only. Example: a task already read but not finished stays in the count.
 *
 * Every counter is checked against the same permission the module itself uses, and is wrapped so a module that is
 * not installed (missing table) simply counts 0. Results are cached for 20 seconds per user in the session.
 */

const NB_CACHE_SECONDS = 20;

function nb_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS nav_seen (user_id INT(11) NOT NULL, module VARCHAR(40) NOT NULL, seen_at DATETIME NOT NULL,
        PRIMARY KEY (user_id, module)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

/** The employee opened this module: items received so far are no longer "new" (they stay pending). */
function nb_mark_seen(mysqli $conn, int $uid, string $module): void
{
    if ($uid <= 0 || $module === '') { return; }
    nb_ensure($conn);
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'REPLACE INTO nav_seen (user_id, module, seen_at) VALUES (?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iss', $uid, $module, $now);
    mysqli_stmt_execute($s);
    unset($_SESSION['nb_cache']);
}

/** Last time the employee opened each module. */
function nb_seen(mysqli $conn, int $uid): array
{
    nb_ensure($conn);
    $o = [];
    $r = mysqli_query($conn, 'SELECT module, seen_at FROM nav_seen WHERE user_id = ' . $uid);
    while ($r && ($x = mysqli_fetch_assoc($r))) { $o[$x['module']] = $x['seen_at']; }
    return $o;
}

/**
 * Counter definitions: module => list of [condition, table/from, where, created column].
 * The condition is evaluated per user; {me} is replaced by the user id. One module may add up several sources
 * (for example Delegations: approvals + verifications + suggestions) — they are different items, never the same one twice.
 */
function nb_definitions(mysqli $conn, int $me, string $role): array
{
    $can = function (string $p) use ($conn): bool { try { return access_can($p, $conn); } catch (Throwable $e) { return false; } };
    $mgr = in_array($role, ['Admin', 'Manager'], true);
    $adm = $role === 'Admin';
    $d = [];
    // RM Home
    $d['staff_cards'][] = [$can('staff_cards.approve'), 'sdc_cards', "status = 'Pending'", 'created_at'];
    // RM TaskSpot
    $d['sales'][] = [$mgr && $can('sales.approve'), 'sales', "status = 'Pending Discount Approval'", 'created_at'];
    $d['sales'][] = [$mgr && $can('sales.approve'), 'sales', "cancel_requested_at IS NOT NULL AND status <> 'Cancelled' AND cancelled_at IS NULL", 'cancel_requested_at'];
    $d['delegations'][] = [$can('delegations.approve'), 'dl_delegations', "status = 'Pending Approval'", 'created_at'];
    $d['delegations'][] = [$can('delegations.quality'), 'dl_delegations', "status = 'Completed – Awaiting Verification'", 'completed_at'];
    $d['delegations'][] = [$can('delegations.taskers'), 'dl_suggestions', "status IN ('Submitted', 'Under Review')", 'created_at'];
    $d['skillbank'][] = [$can('skillbank.verify'), 'sb_assessments', "verification = 'Pending' AND (assessed_by IS NULL OR assessed_by <> {me})", 'created_at'];
    $d['tasks'][] = [true, 'tasks', "assigned_to = {me} AND status IN ('Pending', 'Accepted', 'In Progress', 'Rejected')", 'created_at'];
    $d['tasks'][] = [$mgr && $can('tasks.approve'), 'tasks', "status = 'Completed' AND (assigned_to IS NULL OR assigned_to <> {me})", 'submitted_at'];
    // RM ProSpot
    $d['purchase_orders'][] = [$mgr, 'purchase_orders', "status IN ('Draft', 'Ordered')", 'created_at'];
    // RM Customers
    $d['portal'][] = [$can('portal.edit') || $can('portal.manage'), 'portal_requests', "status = 'Open'", 'created_at'];
    $d['service_queue'][] = [true, 'sq_tickets', "assigned_to = {me} AND status IN ('Assigned', 'In Progress')", 'assigned_at']; // NEW: customers waiting for me
    $d['service_queue'][] = [$can('service_queue.assign'), 'sq_tickets', "status = 'Pending'", 'registered_at']; // waiting for any free employee
    $d['customer_first'][] = [$can('customer_first.manage'), 'cf_cases', "status = 'Open'", 'created_at'];
    $d['customer_first'][] = [!$can('customer_first.manage') && $can('customer_first.record'), 'cf_cases', "status = 'Open' AND handled_by = {me}", 'created_at'];
    // RM InfoSpot
    $d['marketing'][] = [$can('marketing.approve'), 'mkt_materials', "status = 'Submitted'", 'created_at'];
    // RM Workforce
    $d['attendance'][] = [$mgr || $can('attendance.approve'), 'attendance', "workflow_status IN ('Pending Clock-In Approval', 'Pending Clock-Out Confirmation') AND user_id <> {me}", null];
    $d['timetable'][] = [$mgr || $can('timetable.approve'), 'tt_corrections', "status = 'Pending' AND user_id <> {me}", 'created_at'];
    $d['timetable'][] = [$mgr || $can('timetable.approve'), 'tt_overtime', "status = 'Pending' AND user_id <> {me}", 'created_at'];
    $d['leave'][] = [$mgr, 'leave_requests', "status = 'Pending' AND user_id <> {me}", 'created_at'];
    $d['leave'][] = [$adm, 'leave_requests', "status = 'Manager Approved' AND user_id <> {me}", 'manager_acted_at'];
    $d['staffdocs'][] = [true, 'sd_authorizations', "status = 'Pending' AND manager_id = {me}", 'created_at'];
    $d['payroll'][] = [$adm, 'payroll', "status = 'Draft'", null];
    // RM Finance
    $d['transactions'][] = [$adm, 'transactions', "status = 'pending'", 'created_at'];
    $d['budget'][] = [$can('budget.approve'), 'budgets', "status = 'Pending Approval'", 'created_at'];
    $d['loan_intel'][] = [$can('loan_intel.approve'), 'li_proposals', "status = 'Submitted'", 'created_at'];
    $d['rm_loans'][] = [$can('rm_loans.approve') || $can('rm_loans.edit'), 'cl_applications', "status IN ('Submitted', 'Under Review')", 'submitted_at'];
    $d['rm_invest'][] = [$can('rm_invest.approve') || $can('rm_invest.edit'), 'inv_applications', "status IN ('Submitted', 'Under Review')", 'created_at'];
    // Tax: obligations due within 7 days or overdue that are not paid / filed nil (the module's own state rule)
    $d['tax'][] = [$can('tax.payments') || $can('tax.manage'), function () use ($conn): int {
        require_once __DIR__ . '/tax_helpers.php';
        $n = 0; $lim = date('Y-m-d', strtotime('+7 days'));
        $r = mysqli_query($conn, "SELECT * FROM tax_obligations WHERE due_date <= '$lim'");
        while ($r && ($o = mysqli_fetch_assoc($r))) { if (in_array(tax_figures($conn, $o)['state'], ['Overdue', 'To file', 'Filed, unpaid'], true)) { $n++; } }
        return $n;
    }, '', null];
    // RM Learning
    $d['learning'][] = [$can('learning.admissions'), 'lc_applications', "status IN ('Submitted', 'Application Fee Paid')", 'submitted_at'];
    $d['library'][] = [$can('library.approve'), 'lib_documents', "status = 'Pending Review' AND deleted_at IS NULL", 'created_at'];
    return $d;
}

/** Counts for one employee: module => ['n' => pending, 'new' => pending items received since last opened]. */
function nb_counts(mysqli $conn, int $me, string $role, bool $fresh = false): array
{
    if ($me <= 0) { return []; }
    $c = $_SESSION['nb_cache'] ?? null;
    if (!$fresh && is_array($c) && ($c['uid'] ?? 0) === $me && ($c['at'] ?? 0) > time() - NB_CACHE_SECONDS) { return $c['v']; }
    $seen = nb_seen($conn, $me);
    $out = [];
    foreach (nb_definitions($conn, $me, $role) as $mod => $sources) {
        $n = 0; $new = 0;
        foreach ($sources as [$ok, $table, $where, $created]) {
            if (!$ok) { continue; }
            if ($table instanceof Closure) { try { $n += (int) $table(); } catch (Throwable $e) {} continue; }
            $w = str_replace('{me}', (string) $me, $where);
            try {
                $r = mysqli_query($conn, "SELECT COUNT(*) FROM $table WHERE $w");
                $k = $r ? (int) (mysqli_fetch_row($r)[0] ?? 0) : 0;
                $n += $k;
                if ($k > 0 && $created) {
                    $since = $seen[$mod] ?? '1970-01-01 00:00:00';
                    $r2 = mysqli_query($conn, "SELECT COUNT(*) FROM $table WHERE $w AND $created > '" . mysqli_real_escape_string($conn, $since) . "'");
                    $new += $r2 ? (int) (mysqli_fetch_row($r2)[0] ?? 0) : 0;
                }
            } catch (Throwable $e) { continue; } // module not installed here
        }
        if ($n > 0) { $out[$mod] = ['n' => $n, 'new' => min($new, $n)]; }
    }
    // Messages and Notifications: unread is the pending action itself
    try { require_once __DIR__ . '/comm_helpers.php'; $m = (int) comm_unread_total($conn, $me, $role); if ($m > 0) { $out['messages'] = ['n' => $m, 'new' => $m]; } } catch (Throwable $e) {}
    try { $r = mysqli_query($conn, 'SELECT COUNT(*) FROM notifications WHERE is_read = 0 AND user_id = ' . $me); $m = $r ? (int) mysqli_fetch_row($r)[0] : 0; if ($m > 0) { $out['notifications'] = ['n' => $m, 'new' => $m]; } } catch (Throwable $e) {}
    $_SESSION['nb_cache'] = ['uid' => $me, 'at' => time(), 'v' => $out];
    return $out;
}

/** The badge HTML (hidden when zero). */
function nb_badge(?array $c, string $key, string $extraClass = ''): string
{
    $n = (int) ($c['n'] ?? 0); $new = (int) ($c['new'] ?? 0);
    $title = $n . ' pending' . ($new > 0 ? ', ' . $new . ' new since you last opened it' : '');
    return '<span class="rm-nb ' . $extraClass . ($new > 0 ? ' rm-nb-new' : '') . '" data-nb="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '"'
        . ($n > 0 ? '' : ' hidden') . ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">' . ($n > 99 ? '99+' : $n) . '</span>';
}