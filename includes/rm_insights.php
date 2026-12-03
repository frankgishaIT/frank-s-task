<?php
/**
 * NEW FILE: includes/rm_insights.php — CROSS-MODULE BUSINESS INSIGHTS (spec 12.3).
 * Reads records that already exist in other modules (no copies): Sales, Delegations, RM SkillBank, Tasks, Attendance,
 * KPIs, RM Offerings stock, Market Intelligence requests, Transactions, Customers, Learning Centre.
 * Each rule returns insights: ['key', 'area', 'severity' (high|medium|low), 'title', 'finding', 'evidence' => [[label, value]],
 * 'action', 'links' => [[label, url]], 'dept' => department id or null (limits who sees it), 'notify' => bool].
 * Insights are recommendations for people to review: none of them changes a record or decides anything about an employee.
 */
require_once __DIR__ . '/skillbank_helpers.php';
require_once __DIR__ . '/sb_match.php';
require_once __DIR__ . '/sb_perf.php';

const RI_AREAS = ['service' => 'Workforce & sales', 'people' => 'Employee performance', 'stock' => 'Demand & inventory',
                  'skills' => 'Skills & training', 'finance' => 'Finance & operations', 'data' => 'Data consistency'];
const RI_SEV = ['high' => ['High', '#FDECEC;color:#B42318'], 'medium' => ['Medium', '#FFF4E0;color:#9A5B00'], 'low' => ['Low', '#EEF4FF;color:#2F4BB5']];
const RI_CACHE_MIN = 15;      // the page recomputes after 15 minutes (or on "Refresh")
const RI_AUTO_HOURS = 6;      // the dashboard recomputes and notifies at most every 6 hours

function ri_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS ri_state (ikey VARCHAR(120) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT \'Open\', note VARCHAR(500) NULL,
        decided_by INT(11) NULL, decided_at DATETIME NULL, until_date DATE NULL, first_seen DATETIME NULL, notified_at DATETIME NULL, PRIMARY KEY (ikey)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS ri_log (id INT(11) NOT NULL AUTO_INCREMENT, ikey VARCHAR(120) NOT NULL, action VARCHAR(20) NOT NULL, title VARCHAR(200) NULL,
        note VARCHAR(500) NULL, user_id INT(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY k (ikey)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS ri_meta (k VARCHAR(40) NOT NULL, v MEDIUMTEXT NULL, updated_at DATETIME NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function ri_rows(mysqli $conn, string $sql): array
{
    try { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { error_log('rm_insights: ' . $e->getMessage()); return []; }
}
function ri_one(mysqli $conn, string $sql) { $r = ri_rows($conn, $sql); return $r ? reset($r[0]) : null; }
function ri_money($v): string { return 'RWF ' . number_format((float) $v, 0); }
function ri_names(array $names, int $max = 4): string { $n = count($names); return implode(', ', array_slice($names, 0, $max)) . ($n > $max ? ' and ' . ($n - $max) . ' more' : ''); }

/* ------------------------------------------------------------------ Example 1: customer demand vs internal capability */
function ri_rule_service(mysqli $conn): array
{
    $since = date('Y-m-d', strtotime('-90 days')); $out = []; $d = [];
    $add = function ($pid, $n, $rev, $src) use (&$d) { $pid = (int) $pid; if ($pid <= 0) { return; } $d[$pid]['n'] = ($d[$pid]['n'] ?? 0) + (int) $n; $d[$pid]['rev'] = ($d[$pid]['rev'] ?? 0) + (float) $rev; $d[$pid]['src'][$src] = ($d[$pid]['src'][$src] ?? 0) + (int) $n; };
    foreach (ri_rows($conn, "SELECT product_id, COUNT(*) n, COALESCE(SUM(revenue), 0) rev FROM dl_delegations WHERE created_at >= '$since 00:00:00' AND status NOT LIKE 'Cancel%' GROUP BY product_id") as $r) { $add($r['product_id'], $r['n'], $r['rev'], 'delegated to RM Taskers'); }
    foreach (ri_rows($conn, "SELECT product_id, COUNT(*) n, COALESCE(SUM(revenue), 0) rev FROM sb_referrals WHERE kind IN ('unavailable', 'manual') AND product_id IS NOT NULL AND created_at >= '$since 00:00:00' GROUP BY product_id") as $r) { $add($r['product_id'], $r['n'], $r['rev'], 'referred out or recorded as unavailable'); }
    foreach (ri_rows($conn, "SELECT o.product_id, COUNT(*) n, COALESCE(SUM(r.expected_price * r.quantity), 0) rev FROM mi_requests r JOIN mi_opportunities o ON o.id = r.opportunity_id
        WHERE r.kind = 'service' AND o.product_id IS NOT NULL AND r.requested_at >= '$since 00:00:00' GROUP BY o.product_id") as $r) { $add($r['product_id'], $r['n'], $r['rev'], 'requested but not delivered (Market Intelligence)'); }
    if (!$d) { return []; }
    $names = array_column(ri_rows($conn, 'SELECT id, product_name FROM products WHERE id IN (' . implode(',', array_keys($d)) . ')'), 'product_name', 'id');
    foreach ($d as $pid => $x) {
        if ($x['n'] < 2 || !isset($names[$pid])) { continue; }
        $internal = (int) ri_one($conn, "SELECT COUNT(*) FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.product_id = $pid AND s.status <> 'Cancelled' AND s.sale_date >= '$since'
            AND si.id NOT IN (SELECT sale_item_id FROM dl_delegations WHERE sale_item_id IS NOT NULL)");
        $capable = sbm_internal_capable($conn, $pid);
        $src = []; foreach ($x['src'] as $k => $n) { $src[] = $n . ' ' . $k; }
        $ev = [['Requests in 90 days', $x['n'] . ' (' . implode('; ', $src) . ')'], ['Value handled outside', ri_money($x['rev'])], ['Delivered internally in 90 days', $internal ? $internal . ' sale line(s)' : 'none']];
        if ($capable) {
            $avail = array_values(array_filter($capable, function ($c) { return !$c['on_leave']; }));
            $ev[] = ['Employees with verified skills', ri_names(array_map(function ($c) { return $c['name'] . ($c['on_leave'] ? ' (on leave)' : '') . ' · ' . $c['open'] . ' open task(s)'; }, $capable))];
            $out[] = ['key' => 'svc-internal-' . $pid, 'area' => 'service', 'severity' => $internal === 0 && $x['rev'] >= 100000 ? 'high' : 'medium', 'dept' => null, 'notify' => $internal === 0,
                'title' => 'Deliver "' . $names[$pid] . '" internally',
                'finding' => 'Customers asked for this service ' . $x['n'] . ' time(s) in 90 days and it was handled outside the company, while ' . count($capable) . ' employee(s) hold verified skills for it.',
                'evidence' => $ev,
                'action' => 'Make the service available internally: confirm equipment and time with ' . ($avail ? $avail[0]['name'] : 'the qualified employee once back from leave') . ', update its availability in RM Offerings, and route the next requests to the recommended employee. Review the referral cases for this service.',
                'links' => [['Referrals', '../skillbank/referrals.php?product=' . $pid], ['Service', '../products/view.php?id=' . $pid]]];
        } elseif ($x['n'] >= 3) {
            $skills = sbm_product_skills($conn, $pid);
            $out[] = ['key' => 'svc-capability-' . $pid, 'area' => 'skills', 'severity' => 'medium', 'dept' => null, 'notify' => false,
                'title' => 'Build capability for "' . $names[$pid] . '"',
                'finding' => 'Customers asked for this service ' . $x['n'] . ' time(s) in 90 days; no employee has a verified skill for it' . ($skills ? '' : ' (no skill is linked to this service in RM SkillBank yet)') . '.',
                'evidence' => $ev,
                'action' => $skills ? 'Compare training an employee (or recruiting) with continuing to delegate: start assessments for employees who declared the skill, or plan training.' : 'Link the skills this service needs to it in RM SkillBank so qualified employees can be found, then decide between training, recruiting and delegating.',
                'links' => [['Skills', '../skillbank/skills.php'], ['Market Intelligence', '../market/index.php']]];
        }
    }
    return $out;
}

/* ------------------------------------------------------------------ Example 2: good attendance, late tasks */
function ri_rule_people(mysqli $conn): array
{
    $from = date('Y-m-d', strtotime('-60 days')); $to = date('Y-m-d', strtotime('-1 day')); $out = [];
    $work = sbm_workload($conn);
    foreach (ri_rows($conn, "SELECT id, names, department_id FROM users WHERE is_active = 1 AND role IN ('Employee', 'Manager') ORDER BY names") as $u) {
        $uid = (int) $u['id'];
        $f = sbp_facts($conn, $uid, $from, $to);
        $a = $f['attendance']; $t = $f['tasks'];
        $worked = $a['present'] + $a['late'] + $a['absent'];
        if ($worked < 10 || $t['due'] < 3) { continue; }
        $attRate = ($a['present'] + $a['late']) / $worked;
        $lateTasks = $t['due'] - $t['on_time'];
        if ($attRate < 0.9 || $lateTasks / $t['due'] < 0.5) { continue; }
        $open = $work[$uid]['open'] ?? 0; $unv = $f['skills']['unverified_assign'];
        $kpi = $f['kpi']['score'];
        if ($open >= 6) { $why = 'Workload looks high (' . $open . ' open tasks): the problem may be capacity rather than effort.'; $act = 'Review and rebalance the workload, agree priorities and realistic due dates, and check again in 30 days.'; }
        elseif ($unv > 0) { $why = $unv . ' task(s) were assigned outside verified skills: missing skills may be slowing the work.'; $act = 'Provide supervision or training for the skills involved (see the skills profile) and consider assigning such tasks to verified colleagues meanwhile.'; }
        else { $why = 'Attendance is good and the workload is moderate, so the cause is not visible in the records.'; $act = 'Hold a supportive conversation to understand the obstacles (unclear instructions, dependencies, tools), agree priorities, and review again in 30 days.'; }
        $out[] = ['key' => 'ppl-late-' . $uid, 'area' => 'people', 'severity' => $lateTasks / $t['due'] >= 0.75 ? 'high' : 'medium', 'dept' => (int) $u['department_id'] ?: null, 'notify' => false, 'subject' => $uid,
            'title' => $u['names'] . ': good attendance, but tasks are often late',
            'finding' => 'In the last 60 days ' . $lateTasks . ' of ' . $t['due'] . ' tasks due were late or still overdue, while attendance was ' . round($attRate * 100) . '%. ' . $why,
            'evidence' => [['Attendance (60 days)', ($a['present'] + $a['late']) . ' of ' . $worked . ' working days present (' . $a['late'] . ' late arrivals)'],
                ['Tasks due', $t['due'] . ' · on time ' . $t['on_time'] . ' · overdue and open ' . $t['overdue_open'] . ' · returned ' . $t['rejected']],
                ['Current workload', $open . ' open task(s)'], ['Assignments outside verified skills', (string) $unv], ['KPI achievement', $kpi !== null ? $kpi . '%' : 'no KPI measured']],
            'action' => $act . ' This is information for the supervisor, not a disciplinary finding.',
            'links' => array_merge(($rid = (int) ri_one($conn, "SELECT MAX(id) FROM sb_perf_reports WHERE user_id = $uid")) ? [['Latest performance report', '../skillbank/report.php?id=' . $rid]] : [],
                [['Skills profile', '../skillbank/profile.php?user=' . $uid], ['Tasks', '../tasks/index.php']])];
    }
    return $out;
}

/* ------------------------------------------------------------------ Example 3: rising demand, low stock */
function ri_rule_stock(mysqli $conn): array
{
    $d30 = date('Y-m-d', strtotime('-30 days')); $d60 = date('Y-m-d', strtotime('-60 days')); $d90 = date('Y-m-d', strtotime('-90 days')); $out = [];
    $q = [];
    foreach (ri_rows($conn, "SELECT si.product_id, SUM(CASE WHEN s.sale_date >= '$d30' THEN si.quantity ELSE 0 END) recent, SUM(CASE WHEN s.sale_date < '$d30' THEN si.quantity ELSE 0 END) prior
        FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.status <> 'Cancelled' AND s.sale_date >= '$d60' AND si.product_id IS NOT NULL GROUP BY si.product_id") as $r) { $q[(int) $r['product_id']] = $r; }
    $oos = [];
    foreach (ri_rows($conn, "SELECT o.product_id, COUNT(*) n FROM mi_requests r JOIN mi_opportunities o ON o.id = r.opportunity_id WHERE o.product_id IS NOT NULL AND r.reason = 'Out of stock' AND r.requested_at >= '$d90 00:00:00' GROUP BY o.product_id") as $r) { $oos[(int) $r['product_id']] = (int) $r['n']; }
    if (!$q && !$oos) { return []; }
    $ids = array_unique(array_merge(array_keys($q), array_keys($oos)));
    foreach (ri_rows($conn, "SELECT id, product_name, quantity, reorder_level, unit FROM products WHERE is_active = 1 AND item_type <> 'Service' AND id IN (" . implode(',', $ids) . ')') as $p) {
        $pid = (int) $p['id']; $recent = (float) ($q[$pid]['recent'] ?? 0); $prior = (float) ($q[$pid]['prior'] ?? 0); $stock = (float) $p['quantity']; $reorder = (float) $p['reorder_level'];
        $rising = $recent >= 5 && ($prior <= 0 || $recent >= $prior * 1.15);
        $missed = $oos[$pid] ?? 0;
        $daily = $recent / 30; $cover = $daily > 0 ? $stock / $daily : null;
        $low = $stock <= 0 || ($reorder > 0 && $stock <= $reorder) || ($cover !== null && $cover < 14);
        if (!(($rising && $low) || ($missed >= 2 && $low))) { continue; }
        $suggest = max(0, (int) ceil($daily * 45 - $stock));
        $unit = $p['unit'] ?: 'units';
        $out[] = ['key' => 'stk-' . $pid, 'area' => 'stock', 'severity' => $stock <= 0 || $missed >= 2 ? 'high' : 'medium', 'dept' => null, 'notify' => true,
            'title' => 'Replenish "' . $p['product_name'] . '": demand is rising and stock is low',
            'finding' => 'Sales in the last 30 days were ' . rtrim(rtrim(number_format($recent, 2), '0'), '.') . ' ' . $unit . ($prior > 0 ? ' (' . ($recent >= $prior ? '+' : '') . round(($recent / $prior - 1) * 100) . '% on the previous 30 days)' : '')
                . '; ' . ($stock <= 0 ? 'it is out of stock' : 'stock covers about ' . ($cover !== null ? round($cover) . ' day(s)' : 'an unknown period')) . ($missed ? ', and ' . $missed . ' customer request(s) were lost because it was out of stock' : '') . '.',
            'evidence' => [['Sold, last 30 days', rtrim(rtrim(number_format($recent, 2), '0'), '.') . ' ' . $unit], ['Sold, previous 30 days', rtrim(rtrim(number_format($prior, 2), '0'), '.') . ' ' . $unit],
                ['In stock now', rtrim(rtrim(number_format($stock, 2), '0'), '.') . ' ' . $unit . ($reorder > 0 ? ' (reorder level ' . rtrim(rtrim(number_format($reorder, 2), '0'), '.') . ')' : '')],
                ['Requests lost (out of stock, 90 days)', (string) $missed]],
            'action' => 'Order stock' . ($suggest ? ' (about ' . $suggest . ' ' . $unit . ' covers 45 days at the current rate)' : '') . ' and review the reorder level so the product does not run out again.',
            'links' => [['Product', '../products/view.php?id=' . $pid], ['Purchase orders', '../purchase_orders/index.php']]];
    }
    return $out;
}

/* ------------------------------------------------------------------ Example 4: only one employee can do it */
function ri_rule_dependency(mysqli $conn): array
{
    $since = date('Y-m-d', strtotime('-180 days')); $out = []; $need = [];
    foreach (ri_rows($conn, "SELECT ts.skill_id, COUNT(*) n FROM sb_task_skills ts JOIN tasks t ON t.id = ts.task_id WHERE t.created_at >= '$since 00:00:00' GROUP BY ts.skill_id") as $r) { $need[(int) $r['skill_id']]['tasks'] = (int) $r['n']; }
    foreach (ri_rows($conn, "SELECT si.product_id, COUNT(*) n FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.status <> 'Cancelled' AND s.sale_date >= '$since' AND si.item_type = 'Service' GROUP BY si.product_id") as $r) {
        foreach (sbm_product_skills($conn, (int) $r['product_id']) as $sid) { $need[$sid]['sales'] = ($need[$sid]['sales'] ?? 0) + (int) $r['n']; }
    }
    if (!$need) { return []; }
    $skills = []; foreach (ri_rows($conn, 'SELECT id, name, course_ids FROM sb_skills WHERE is_active = 1 AND id IN (' . implode(',', array_keys($need)) . ')') as $s) { $skills[(int) $s['id']] = $s; }
    $leave = sbm_on_leave($conn); $work = sbm_workload($conn);
    foreach ($skills as $sid => $s) {
        $n = ($need[$sid]['tasks'] ?? 0) + ($need[$sid]['sales'] ?? 0);
        if ($n < 3) { continue; }
        $holders = ri_rows($conn, "SELECT u.id, u.names FROM sb_person_skills ps JOIN users u ON u.id = ps.person_id WHERE ps.person_type = 'employee' AND ps.skill_id = $sid AND u.is_active = 1 AND ps.status IN ('" . implode("','", SB_CONFIRMED) . "')");
        if (count($holders) > 1) { continue; }
        $learners = array_column(ri_rows($conn, "SELECT u.names FROM sb_person_skills ps JOIN users u ON u.id = ps.person_id WHERE ps.person_type = 'employee' AND ps.skill_id = $sid AND u.is_active = 1 AND ps.status IN ('Declared', 'Under Assessment', 'Needs Reassessment')"), 'names');
        $h = $holders[0] ?? null; $hid = $h ? (int) $h['id'] : 0;
        $risk = !$h || isset($leave[$hid]) || ($work[$hid]['open'] ?? 0) >= 6;
        $ev = [['Work needing it (180 days)', ($need[$sid]['tasks'] ?? 0) . ' task(s) · ' . ($need[$sid]['sales'] ?? 0) . ' service sale line(s)'],
               ['Employees with the verified skill', $h ? $h['names'] . (isset($leave[$hid]) ? ' (on leave now)' : '') . ' · ' . ($work[$hid]['open'] ?? 0) . ' open task(s)' : 'nobody'],
               ['Could be assessed next', $learners ? ri_names($learners) : 'nobody has declared it'], ['Linked courses', sb_ids((string) $s['course_ids']) ? count(sb_ids((string) $s['course_ids'])) . ' course(s)' : 'none linked']];
        $out[] = ['key' => 'dep-' . $sid, 'area' => 'skills', 'severity' => $risk ? 'high' : 'medium', 'dept' => null, 'notify' => $risk,
            'title' => $h ? 'Only ' . $h['names'] . ' can do "' . $s['name'] . '"' : 'Nobody is verified for "' . $s['name'] . '"',
            'finding' => 'This skill was needed ' . $n . ' time(s) in 180 days, and ' . ($h ? 'only one employee holds it, so the work stops when they are absent or overloaded.' : 'no employee holds it as verified.'),
            'evidence' => $ev,
            'action' => 'Train at least one more employee' . ($learners ? ' (start with ' . ri_names($learners, 2) . ', who already declared it)' : '') . ', using the linked courses or on-the-job training with ' . ($h ? $h['names'] : 'an external trainer') . ', then assess and verify them.',
            'links' => [['Skill', '../skillbank/skill.php?id=' . $sid], ['Match employees', '../skillbank/match.php?view=page&skills=' . $sid]]];
    }
    return $out;
}

/* ------------------------------------------------------------------ Example 5: department spending up, revenue down */
function ri_rule_finance(mysqli $conn): array
{
    $m0 = date('Y-m-01'); $r1 = date('Y-m-01', strtotime($m0 . ' -3 months')); $p1 = date('Y-m-01', strtotime($m0 . ' -6 months')); $out = [];
    $exp = []; $rev = [];
    foreach (ri_rows($conn, "SELECT department_id d, SUBSTR(transaction_date, 1, 7) m, SUM(amount) a FROM transactions WHERE transaction_type = 'Expense' AND department_id IS NOT NULL
        AND deleted_at IS NULL AND LOWER(COALESCE(status, '')) NOT IN ('deleted', 'rejected', 'cancelled') AND transaction_date >= '$p1' AND transaction_date < '$m0' GROUP BY department_id, SUBSTR(transaction_date, 1, 7)") as $r) { $exp[(int) $r['d']][$r['m']] = (float) $r['a']; }
    foreach (ri_rows($conn, "SELECT u.department_id d, SUBSTR(s.sale_date, 1, 7) m, SUM(s.total_amount) a FROM sales s JOIN users u ON u.id = s.recorded_by WHERE s.status <> 'Cancelled'
        AND u.department_id IS NOT NULL AND s.sale_date >= '$p1' AND s.sale_date < '$m0' GROUP BY u.department_id, SUBSTR(s.sale_date, 1, 7)") as $r) { $rev[(int) $r['d']][$r['m']] = (float) $r['a']; }
    $months = []; for ($i = 6; $i >= 1; $i--) { $months[] = date('Y-m', strtotime($m0 . ' -' . $i . ' months')); }
    $deps = array_column(ri_rows($conn, 'SELECT id, name FROM departments'), 'name', 'id');
    $rm = date('Y-m', strtotime($r1));
    foreach ($exp as $d => $e) {
        $ep = $er = $vp = $vr = 0.0;
        foreach ($months as $m) { $recent = $m >= $rm; if ($recent) { $er += $e[$m] ?? 0; $vr += $rev[$d][$m] ?? 0; } else { $ep += $e[$m] ?? 0; $vp += $rev[$d][$m] ?? 0; } }
        if ($vp <= 0 || $ep <= 0 || $er < $ep * 1.15 || $er - $ep < 50000 || $vr > $vp * 0.9) { continue; }
        $trend = []; foreach ($months as $m) { $trend[] = [date('M Y', strtotime($m . '-01')), 'expenses ' . ri_money($e[$m] ?? 0) . ' · revenue ' . ri_money($rev[$d][$m] ?? 0)]; }
        $out[] = ['key' => 'fin-dept-' . $d . '-' . $rm, 'area' => 'finance', 'severity' => $er > $vr ? 'high' : 'medium', 'dept' => $d, 'notify' => true,
            'title' => ($deps[$d] ?? 'Department #' . $d) . ': spending up ' . round(($er / $ep - 1) * 100) . '%, revenue down ' . round((1 - $vr / $vp) * 100) . '%',
            'finding' => 'Over the last 3 full months, expenses were ' . ri_money($er) . ' (previous 3 months: ' . ri_money($ep) . ') while revenue recorded by the department was ' . ri_money($vr) . ' (previous: ' . ri_money($vp) . ').',
            'evidence' => $trend,
            'action' => 'Review the department\'s main expense categories and the reasons for lower sales (demand, staffing, stock, pricing) at the next management meeting. Revenue is attributed to the department of the employee who recorded each sale.',
            'links' => [['Transactions', '../transactions/index.php'], ['Financial reports', '../financial_reports/index.php']]];
    }
    return $out;
}

/* ------------------------------------------------------------------ 12.2: shared data and consistency checks */
function ri_rule_data(mysqli $conn): array
{
    $out = [];
    $t = ri_rows($conn, "SELECT u.names, COUNT(*) n FROM tasks t JOIN users u ON u.id = t.assigned_to WHERE u.is_active = 0 AND t.status IN ('" . implode("','", SBM_OPEN_TASK) . "') GROUP BY u.id, u.names");
    if ($t) {
        $out[] = ['key' => 'dat-tasks-inactive', 'area' => 'data', 'severity' => 'high', 'dept' => null, 'notify' => true, 'title' => array_sum(array_column($t, 'n')) . ' open task(s) belong to employees who are no longer active',
            'finding' => 'Tasks and HR disagree: the work is still assigned to deactivated accounts, so nobody is doing it.', 'evidence' => array_map(function ($r) { return [$r['names'], $r['n'] . ' open task(s)']; }, array_slice($t, 0, 8)),
            'action' => 'Reassign these tasks (RM SkillBank will suggest qualified employees).', 'links' => [['Tasks', '../tasks/index.php']]];
    }
    $dup = ri_rows($conn, "SELECT SUBSTR(REPLACE(REPLACE(phone, ' ', ''), '+', ''), -9) p, COUNT(*) n, MIN(name) a, MAX(name) b FROM customers WHERE is_active = 1 AND phone IS NOT NULL AND LENGTH(phone) >= 9 GROUP BY SUBSTR(REPLACE(REPLACE(phone, ' ', ''), '+', ''), -9) HAVING COUNT(*) > 1");
    if ($dup) {
        $out[] = ['key' => 'dat-cust-dup', 'area' => 'data', 'severity' => count($dup) >= 5 ? 'medium' : 'low', 'dept' => null, 'notify' => false, 'title' => count($dup) . ' phone number(s) are shared by more than one customer record',
            'finding' => 'Sales, invoices, loyalty points and the Customer Portal may be split across duplicate customer records.', 'evidence' => array_map(function ($r) { return ['…' . substr($r['p'], -4), $r['n'] . ' records (' . $r['a'] . ($r['a'] !== $r['b'] ? ' / ' . $r['b'] : '') . ')']; }, array_slice($dup, 0, 8)),
            'action' => 'Check each group; where it is the same person, keep one record and move the history to it (family members sharing a phone are fine).', 'links' => [['Customers', '../customers/index.php']]];
    }
    $orph = (int) ri_one($conn, 'SELECT COUNT(*) FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.customer_id IS NOT NULL AND s.customer_id > 0 AND c.id IS NULL');
    if ($orph) {
        $out[] = ['key' => 'dat-sales-orphan', 'area' => 'data', 'severity' => 'medium', 'dept' => null, 'notify' => false, 'title' => $orph . ' sale(s) point to a customer record that no longer exists',
            'finding' => 'Customer reports, statements and the portal cannot show these sales.', 'evidence' => [['Sales affected', (string) $orph]],
            'action' => 'Link the sales to the right customer, or restore the customer record.', 'links' => [['Sales', '../sales/index.php']]];
    }
    $mi = ri_rows($conn, "SELECT m.skill, u.names FROM mi_skills m JOIN users u ON u.id = m.user_id WHERE u.is_active = 1");
    if ($mi) {
        $sbNames = []; foreach (ri_rows($conn, "SELECT ps.person_id, LOWER(s.name) n FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id WHERE ps.person_type = 'employee'") as $r) { $sbNames[(int) $r['person_id']][] = $r['n']; }
        $uids = array_column(ri_rows($conn, 'SELECT names, id FROM users'), 'id', 'names');
        $miss = array_values(array_filter($mi, function ($r) use ($sbNames, $uids) { $have = $sbNames[(int) ($uids[$r['names']] ?? 0)] ?? []; return !in_array(mb_strtolower(trim($r['skill'])), $have, true); }));
        if ($miss) {
            $out[] = ['key' => 'dat-mi-skills', 'area' => 'data', 'severity' => 'low', 'dept' => null, 'notify' => false, 'title' => count($miss) . ' skill entr' . (count($miss) === 1 ? 'y' : 'ies') . ' exist only in the Market Intelligence skills list',
                'finding' => 'RM SkillBank is the single record of employee skills. These older entries are still used by capability checks but are not verified there.',
                'evidence' => array_map(function ($r) { return [$r['names'], $r['skill']]; }, array_slice($miss, 0, 10)),
                'action' => 'Record each of these skills on the employee\'s SkillBank profile (skills audit), then assess and verify it. Capability checks already prefer SkillBank.', 'links' => [['Skills audit', '../skillbank/audit.php'], ['Market skills list', '../market/skills.php']]];
        }
    }
    $nod = array_column(ri_rows($conn, "SELECT names FROM users WHERE is_active = 1 AND role IN ('Employee', 'Manager') AND (department_id IS NULL OR department_id = 0)"), 'names');
    if ($nod) {
        $out[] = ['key' => 'dat-no-dept', 'area' => 'data', 'severity' => 'low', 'dept' => null, 'notify' => false, 'title' => count($nod) . ' active employee(s) have no department',
            'finding' => 'Performance profiles, verification rules, budgets and department reports depend on the department.', 'evidence' => [['Employees', ri_names($nod, 8)]],
            'action' => 'Set the department on each employee record.', 'links' => [['Users', '../users/index.php']]];
    }
    $lc = 0; $who = [];
    foreach (ri_rows($conn, 'SELECT id, names FROM users WHERE is_active = 1') as $u) { $n = count(ri_lc_certs($conn, (int) $u['id'], true)); if ($n) { $lc += $n; $who[] = $u['names']; } }
    if ($lc) {
        $out[] = ['key' => 'dat-lc-training', 'area' => 'data', 'severity' => 'low', 'dept' => null, 'notify' => false, 'title' => $lc . ' Learning Centre certificate(s) of employees are not on their SkillBank profile',
            'finding' => 'Training completed at RM Learning Centre should appear in the employee\'s training record.', 'evidence' => [['Employees', ri_names($who, 8)]],
            'action' => 'Open each profile and choose "Add to training record" under Learning Centre certificates.', 'links' => [['Profiles', '../skillbank/profiles.php']]];
    }
    return $out;
}

/**
 * RM Learning Centre certificates that belong to an employee (same phone, last 9 digits, or same e-mail as a customer / student record).
 * $onlyNew: only those not yet in the employee's SkillBank training record.
 */
function ri_lc_certs(mysqli $conn, int $uid, bool $onlyNew = false): array
{
    $u = ri_rows($conn, "SELECT phone, email FROM users WHERE id = $uid");
    if (!$u) { return []; }
    $ph = preg_replace('/\D/', '', (string) $u[0]['phone']); $em = mb_strtolower(trim((string) $u[0]['email']));
    $w = [];
    if (strlen($ph) >= 9) { $w[] = "SUBSTR(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '+', ''), '-', ''), -9) = '" . substr($ph, -9) . "'"; }
    if ($em !== '' && strpos($em, '@') !== false) { $w[] = "LOWER(c.email) = '" . mysqli_real_escape_string($conn, $em) . "'"; }
    if (!$w) { return []; }
    $rows = ri_rows($conn, "SELECT l.id, l.number, l.course_id, l.course_title, l.grade, l.completed_on, l.issued_at FROM lc_certificates l JOIN customers c ON c.id = l.customer_id
        WHERE l.status = 'Valid' AND (" . implode(' OR ', $w) . ') ORDER BY l.issued_at DESC');
    if (!$onlyNew) { return $rows; }
    $have = array_column(ri_rows($conn, "SELECT provider FROM sb_training WHERE user_id = $uid AND provider LIKE 'RM Learning Centre%'"), 'provider');
    return array_values(array_filter($rows, function ($r) use ($have) { foreach ($have as $p) { if (strpos($p, $r['number']) !== false) { return false; } } return true; }));
}

/* ------------------------------------------------------------------ running, caching, state */
function ri_compute(mysqli $conn): array
{
    ri_ensure($conn);
    $all = [];
    foreach (['ri_rule_service', 'ri_rule_people', 'ri_rule_stock', 'ri_rule_dependency', 'ri_rule_finance', 'ri_rule_data'] as $fn) {
        try { foreach ($fn($conn) as $i) { $all[$i['key']] = $i; } } catch (Throwable $e) { error_log('rm_insights ' . $fn . ': ' . $e->getMessage()); }
    }
    $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
    uasort($all, function ($a, $b) use ($rank) { return [$rank[$a['severity']], $a['area'], $a['title']] <=> [$rank[$b['severity']], $b['area'], $b['title']]; });
    $now = date('Y-m-d H:i:s');
    foreach (array_keys($all) as $k) { $s = mysqli_prepare($conn, 'INSERT IGNORE INTO ri_state (ikey, status, first_seen) VALUES (?, \'Open\', ?)'); mysqli_stmt_bind_param($s, 'ss', $k, $now); mysqli_stmt_execute($s); }
    $json = json_encode(array_values($all));
    $s = mysqli_prepare($conn, 'REPLACE INTO ri_meta (k, v, updated_at) VALUES (\'cache\', ?, ?)'); mysqli_stmt_bind_param($s, 'ss', $json, $now); mysqli_stmt_execute($s);
    return array_values($all);
}

/** Cached list; recomputed when older than $maxMinutes. Returns [insights, computed_at]. */
function ri_get(mysqli $conn, int $maxMinutes = RI_CACHE_MIN, bool $force = false): array
{
    ri_ensure($conn);
    $m = ri_rows($conn, "SELECT v, updated_at FROM ri_meta WHERE k = 'cache'");
    if (!$force && $m && $m[0]['updated_at'] && strtotime($m[0]['updated_at']) > time() - $maxMinutes * 60) { return [json_decode((string) $m[0]['v'], true) ?: [], $m[0]['updated_at']]; }
    return [ri_compute($conn), date('Y-m-d H:i:s')];
}

function ri_states(mysqli $conn): array { ri_ensure($conn); $o = []; foreach (ri_rows($conn, 'SELECT * FROM ri_state') as $r) { $o[$r['ikey']] = $r; } return $o; }

/** Hidden = dismissed or actioned, until its review date. After that, if the condition is still there, it shows again. */
function ri_is_open(?array $st): bool { return !$st || $st['status'] === 'Open' || $st['status'] === 'Acknowledged' || ($st['until_date'] && $st['until_date'] <= date('Y-m-d')); }

/** Who may see an insight: Admins everything; others only company-wide insights and those of their own department; never one about oneself. */
function ri_visible(array $i, array $me): bool
{
    if (!empty($i['subject']) && (int) $i['subject'] === (int) ($me['id'] ?? 0)) { return false; } // nobody reviews an insight about themselves
    return $me['role'] === 'Admin' || empty($i['dept']) || (int) $i['dept'] === (int) $me['department_id'];
}

/** Dashboard: recompute at most every 6 hours and send one digest to the people who should act. */
function ri_auto(mysqli $conn): void
{
    ri_ensure($conn);
    $last = ri_one($conn, "SELECT updated_at FROM ri_meta WHERE k = 'auto'");
    if ($last && strtotime($last) > time() - RI_AUTO_HOURS * 3600) { return; }
    $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "REPLACE INTO ri_meta (k, v, updated_at) VALUES ('auto', NULL, '$now')");
    $list = ri_compute($conn); $st = ri_states($conn);
    $send = array_values(array_filter($list, function ($i) use ($st) { $s = $st[$i['key']] ?? null; return !empty($i['notify']) && $i['severity'] === 'high' && ri_is_open($s) && (!$s || !$s['notified_at']); }));
    if (!$send) { return; }
    require_once __DIR__ . '/notification_helper.php';
    $people = ri_rows($conn, "SELECT id, role, department_id FROM users WHERE is_active = 1 AND role IN ('Admin', 'Manager')");
    foreach ($people as $p) {
        $mine = array_values(array_filter($send, function ($i) use ($p) { return ri_visible($i, $p); }));
        if (!$mine) { continue; }
        $lines = array_map(function ($i) { return '• ' . $i['title']; }, array_slice($mine, 0, 6));
        try { notifyUser($conn, (int) $p['id'], count($mine) . ' new business insight(s) need attention', implode("\n", $lines) . (count($mine) > 6 ? "\n…" : '') . "\nOpen Business Insights to review them."); } catch (Throwable $e) { error_log('ri_auto notify: ' . $e->getMessage()); }
    }
    foreach ($send as $i) { $s = mysqli_prepare($conn, 'UPDATE ri_state SET notified_at = ? WHERE ikey = ?'); mysqli_stmt_bind_param($s, 'ss', $now, $i['key']); mysqli_stmt_execute($s); }
}