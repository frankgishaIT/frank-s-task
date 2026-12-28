<?php
/**
 * NEW FILE: modules/tasks/followups.php — CUSTOMER FOLLOW-UPS (Smart tasks).
 * Customers who need a follow-up are found in the records: Customer Portal requests still open, services requested but
 * not available (referrals / Market Intelligence), and unpaid balances. A manager ticks the customers and the employees,
 * and one follow-up task per customer is created and spread over the employees (fewest open follow-ups first). Each task
 * is linked to the customer and to the record it comes from, so nobody retypes the details.
 * Below: how many customers each employee is responsible for and has followed up.
 */
require '../../config/db.php';
require_role(['Admin', 'Manager']);
require_once '../../includes/task_links.php';
require_once '../../includes/notification_helper.php';
tl_ensure($conn);
$e = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); };
$me = (int) current_user_id();
if (empty($_SESSION['tl_csrf'])) { $_SESSION['tl_csrf'] = bin2hex(random_bytes(16)); }
$open = "('Pending', 'Accepted', 'In Progress', 'Rejected')";
// Customers who already have an open follow-up task
$busy = array_map('intval', array_column(tl_rows($conn, "SELECT DISTINCT l.customer_id FROM task_links l JOIN tasks t ON t.id = l.task_id WHERE l.customer_id IS NOT NULL AND t.status IN $open"), 'customer_id'));

// Candidates: [key, customer_id, name, phone, reason, date, source_type, source_id]
$cand = [];
foreach (tl_rows($conn, "SELECT r.id, r.customer_id, r.subject, r.created_at, c.name, c.phone FROM portal_requests r JOIN customers c ON c.id = r.customer_id
    WHERE r.status NOT IN ('Resolved', 'Closed', 'Completed', 'Cancelled') ORDER BY r.id") as $r) {
    $cand['request:' . $r['id']] = [(int) $r['customer_id'], $r['name'], $r['phone'], 'Portal request still open: ' . $r['subject'], $r['created_at'], 'request', (int) $r['id']];
}
$since = date('Y-m-d', strtotime('-90 days'));
foreach (tl_rows($conn, "SELECT f.id, f.customer_id, f.created_at, COALESCE(p.product_name, f.service_text) svc, c.name, c.phone FROM sb_referrals f JOIN customers c ON c.id = f.customer_id LEFT JOIN products p ON p.id = f.product_id
    WHERE f.kind IN ('unavailable', 'manual') AND f.created_at >= '$since 00:00:00'") as $r) {
    $cand['customer:' . $r['customer_id'] . ':ref' . $r['id']] = [(int) $r['customer_id'], $r['name'], $r['phone'], 'Asked for a service that was not delivered: ' . $r['svc'], $r['created_at'], 'customer', (int) $r['customer_id']];
}
foreach (tl_rows($conn, "SELECT q.id, q.customer_id, q.requested_at, q.reason, o.name title, c.name, c.phone FROM mi_requests q JOIN mi_opportunities o ON o.id = q.opportunity_id JOIN customers c ON c.id = q.customer_id
    WHERE q.requested_at >= '$since 00:00:00' AND (q.outcome IS NULL OR q.outcome NOT IN ('Converted', 'Sold'))") as $r) {
    $cand['customer:' . $r['customer_id'] . ':mi' . $r['id']] = [(int) $r['customer_id'], $r['name'], $r['phone'], 'Requested "' . $r['title'] . '" (' . ($r['reason'] ?: 'not available') . ')', $r['requested_at'], 'customer', (int) $r['customer_id']];
}
foreach (tl_rows($conn, "SELECT s.id, s.customer_id, s.sale_date, s.total_amount - s.amount_paid bal, c.name, c.phone FROM sales s JOIN customers c ON c.id = s.customer_id
    WHERE s.status IN ('Credit', 'Partially Paid') AND s.total_amount - s.amount_paid > 0.5") as $r) {
    $cand['sale:' . $r['id']] = [(int) $r['customer_id'], $r['name'], $r['phone'], 'Unpaid balance RWF ' . number_format((float) $r['bal'], 0) . ' on RM' . str_pad((string) $r['id'], 6, '0', STR_PAD_LEFT), $r['sale_date'], 'sale', (int) $r['id']];
}
uasort($cand, function ($a, $b) { return strcmp((string) $a[4], (string) $b[4]); });
$staff = tl_rows($conn, "SELECT id, names, role FROM users WHERE is_active = 1 AND role IN ('Admin', 'Manager', 'Employee') ORDER BY names");
require_once __DIR__ . '/../../includes/rm_targets.php'; tg_ensure($conn); // CHANGED (spec 23): only targets still open (not expired)
$projects = tl_rows($conn, 'SELECT id, project_name FROM projects WHERE ' . tg_open_sql() . ' ORDER BY project_name');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $err = '';
    if (!hash_equals($_SESSION['tl_csrf'], (string) ($_POST['csrf'] ?? ''))) { $err = 'The page had expired. Please try again.'; }
    $keys = array_values(array_filter((array) ($_POST['c'] ?? []), function ($k) use ($cand) { return isset($cand[$k]); }));
    $emp = array_values(array_intersect(array_map('intval', (array) ($_POST['emp'] ?? [])), array_map('intval', array_column($staff, 'id'))));
    $due = (string) ($_POST['due'] ?? ''); $prio = in_array($_POST['priority'] ?? '', ['Low', 'Medium', 'High'], true) ? $_POST['priority'] : 'Medium';
    $proj = (int) ($_POST['project'] ?? 0);
    if (!$err && !$keys) { $err = 'Tick at least one customer.'; }
    if (!$err && !$emp) { $err = 'Choose at least one employee.'; }
    if (!$err && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $due < date('Y-m-d'))) { $err = 'Give a due date (today or later).'; }
    if (!$err && !in_array($proj, array_map('intval', array_column($projects, 'id')), true)) { $err = 'Choose the project.'; }
    if ($err) { header('Location: followups.php?error=' . urlencode($err)); exit; }
    // Spread: fewest open follow-ups first, then in turn
    $load = []; foreach ($emp as $u) { $load[$u] = (int) (tl_rows($conn, "SELECT COUNT(*) n FROM task_links l JOIN tasks t ON t.id = l.task_id WHERE t.assigned_to = $u AND l.kind = 'follow_up' AND t.status IN $open")[0]['n'] ?? 0); }
    $batch = 'FU' . date('YmdHis'); $made = []; $seen = [];
    require_once '../../includes/branch_helpers.php';
    foreach ($keys as $k) {
        [$cid, $name, $phone, $why, , $stype, $sid] = $cand[$k];
        if (isset($seen[$cid])) { continue; } $seen[$cid] = true; // one task per customer
        asort($load); $uid = (int) array_key_first($load); $load[$uid]++;
        $src = tl_source($conn, $stype, $sid);
        $title = mb_substr('Follow up with ' . $name, 0, 200);
        $desc = mb_substr($why . '. ' . ($src[5] ?? ('Contact ' . $name . ' (' . $phone . ') and record the outcome.')), 0, 3000);
        $s = mysqli_prepare($conn, "INSERT INTO tasks (project_id, title, description, assigned_to, priority, status, due_date) VALUES (?, ?, ?, ?, ?, 'Pending', ?)");
        mysqli_stmt_bind_param($s, 'ississ', $proj, $title, $desc, $uid, $prio, $due); mysqli_stmt_execute($s);
        $tid = (int) mysqli_insert_id($conn);
        try { br_stamp($conn, 'tasks', $tid, br_enabled($conn) ? br_write_branch($conn) : null); } catch (Throwable $ex) { }
        tl_save($conn, $tid, ['source_type' => $stype, 'source_id' => $sid, 'customer_id' => $cid, 'kind' => 'follow_up'], $me, $batch);
        $made[$uid][] = $name;
    }
    foreach ($made as $uid => $names) { try { notifyUser($conn, $uid, count($names) . ' customer follow-up task(s) assigned', 'Customers: ' . implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? '…' : '') . '. Due ' . date('d M Y', strtotime($due)) . '.'); } catch (Throwable $ex) { } }
    header('Location: followups.php?success=' . urlencode(array_sum(array_map('count', $made)) . ' follow-up task(s) created for ' . count($made) . ' employee(s).')); exit;
}
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-01', strtotime('-2 months'));
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
$load = tl_followup_load($conn, $from, $to);
include '../../includes/header.php'; include '../../includes/sidebar.php';
?>
<style>.fu-tbl td,.fu-tbl th{font-size:12.5px;vertical-align:middle;padding:5px 8px}.fu-tbl th{color:#5B6275;background:#F7F8FB}.fu-muted{font-size:11.5px;color:#8A90A2}</style>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
  <div><h3 class="mb-0">Customer follow-ups</h3><div class="small text-muted">Customers who need a follow-up, found in Customer Portal requests, unmet service requests and unpaid balances. One task per customer, linked to the record.</div></div>
  <a class="btn btn-light border btn-sm" href="index.php">Tasks</a>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { ?><div class="alert alert-<?= $c; ?> py-2 small"><?= $e($_GET[$k]); ?></div><?php } } ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $e($_SESSION['tl_csrf']); ?>">
<div class="card border-0 shadow-sm mb-2"><div class="table-responsive" style="max-height:460px;overflow:auto"><table class="table fu-tbl mb-0" data-no-pager>
<thead><tr><th><input type="checkbox" class="form-check-input" onclick="document.querySelectorAll('.fu-c').forEach(function(x){if(!x.disabled){x.checked=this.checked;}},this)"></th><th>Customer</th><th>Why</th><th>Since</th><th></th></tr></thead><tbody>
<?php if (!$cand) { ?><tr><td colspan="5" class="fu-muted">No customer needs a follow-up right now. You can still link a single task to any customer from Tasks → Add Task.</td></tr><?php } ?>
<?php foreach ($cand as $k => $c) { $isBusy = in_array($c[0], $busy, true); ?><tr>
  <td><input type="checkbox" name="c[]" value="<?= $e($k); ?>" class="form-check-input fu-c"<?= $isBusy ? ' disabled' : ''; ?>></td>
  <td><?= $e($c[1]); ?><div class="fu-muted"><?= $e($c[2]); ?></div></td><td><?= $e($c[3]); ?></td><td class="text-nowrap"><?= $c[4] ? date('d M Y', strtotime($c[4])) : '—'; ?></td>
  <td><?= $isBusy ? '<span class="fu-muted">follow-up already open</span>' : '<a class="fu-muted" href="create.php?from=' . $e($c[5] . ':' . $c[6]) . '">single task</a>'; ?></td></tr><?php } ?>
</tbody></table></div></div>
<div class="card border-0 shadow-sm mb-3"><div class="card-body row g-2 align-items-end">
  <div class="col-md-4"><label class="fu-muted d-block">Employees (tasks are spread over them, fewest open follow-ups first)</label><select name="emp[]" multiple size="5" class="form-select form-select-sm"><?php foreach ($staff as $s) { ?><option value="<?= (int) $s['id']; ?>"><?= $e($s['names'] . ' · ' . $s['role']); ?></option><?php } ?></select></div>
  <div class="col-md-2"><label class="fu-muted d-block">Due date</label><input type="date" name="due" min="<?= date('Y-m-d'); ?>" value="<?= date('Y-m-d', strtotime('+3 days')); ?>" class="form-control form-control-sm"></div>
  <div class="col-md-2"><label class="fu-muted d-block">Priority</label><select name="priority" class="form-select form-select-sm"><option>Medium</option><option>High</option><option>Low</option></select></div>
  <div class="col-md-2"><label class="fu-muted d-block">Project</label><select name="project" class="form-select form-select-sm"><?php foreach ($projects as $p) { ?><option value="<?= (int) $p['id']; ?>"><?= $e($p['project_name']); ?></option><?php } ?></select></div>
  <div class="col-md-2"><button class="btn btn-primary btn-sm w-100">Create follow-up tasks</button></div>
</div></div></form>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-1"><h6 class="mb-0">Who follows up which customers</h6>
<form class="d-flex gap-2" method="get"><input type="date" name="from" value="<?= $e($from); ?>" class="form-control form-control-sm"><input type="date" name="to" value="<?= $e($to); ?>" class="form-control form-control-sm"><button class="btn btn-outline-primary btn-sm">Show</button></form></div>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table fu-tbl mb-0" data-no-pager>
<thead><tr><th>Employee</th><th>Customers to follow up (open)</th><th>Overdue</th><th>Customers followed up (completed)</th></tr></thead><tbody>
<?php if (!$load) { ?><tr><td colspan="4" class="fu-muted">No customer follow-up task in this period.</td></tr><?php } ?>
<?php foreach ($load as $l) { ?><tr><td><?= $e($l['names']); ?></td><td class="fw-semibold"><?= (int) $l['open_c']; ?></td><td class="<?= (int) $l['late'] ? 'text-danger' : ''; ?>"><?= (int) $l['late']; ?></td><td class="text-success"><?= (int) $l['done_c']; ?></td></tr><?php } ?>
</tbody></table></div></div>
<?php include '../../includes/footer.php'; ?>