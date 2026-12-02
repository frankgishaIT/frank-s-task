<?php
/**
 * NEW FILE: modules/tasks/overdue.php — MISSED DEADLINES & ACCOUNTABILITY.
 * Per employee: tasks completed on time (positive), missed deadlines, justified and unjustified ones, decisions pending;
 * and the list of missed deadlines with explanation, decision and action. Admins see everyone, Managers their department
 * (and themselves), Employees their own. ?export=pdf gives the same as a PDF report.
 */
require '../../config/db.php';
require_role(['Admin', 'Manager', 'Employee']);
require_once '../../includes/task_overdue.php';
require_once '../../includes/table_kit.php';
to_ensure($conn);
try { to_sweep($conn); } catch (Throwable $e) { error_log('to_sweep: ' . $e->getMessage()); }
$e = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); };
$me = (int) current_user_id(); $role = current_user_role();
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-01', strtotime('-2 months'));
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
$fs = (string) ($_GET['st'] ?? ''); $fu = (int) ($_GET['user'] ?? 0);
if ($role === 'Admin') { $scope = '1 = 1'; }
elseif ($role === 'Manager') { $dep = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT department_id FROM users WHERE id = $me"))[0] ?? 0); $scope = "(u.id = $me" . ($dep ? " OR u.department_id = $dep" : '') . ')'; }
else { $scope = "u.id = $me"; }
$w = [$scope, "o.due_date BETWEEN '$from' AND '$to'"];
if ($fu) { $w[] = "o.user_id = $fu"; }
$stMap = ['explain' => 'o.decision IS NULL AND o.explained_at IS NULL', 'decide' => 'o.decision IS NULL AND o.explained_at IS NOT NULL', 'Justified' => "o.decision = 'Justified'", 'Unjustified' => "o.decision = 'Unjustified'"];
if (isset($stMap[$fs])) { $w[] = $stMap[$fs]; }
$rows = to_rows($conn, 'SELECT o.*, t.title, t.priority, t.status task_status, u.names, d.names decided_name FROM task_overdue o JOIN tasks t ON t.id = o.task_id JOIN users u ON u.id = o.user_id
    LEFT JOIN users d ON d.id = o.decided_by WHERE ' . implode(' AND ', $w) . ' ORDER BY o.due_date DESC, o.id DESC');
// Per-employee summary for the period (positive and negative)
$sum = [];
foreach (to_rows($conn, "SELECT u.id, u.names, SUM(CASE WHEN t.status IN ('Completed', 'Approved') AND (t.due_date IS NULL OR SUBSTR(t.submitted_at, 1, 10) <= t.due_date) THEN 1 ELSE 0 END) ontime,
    SUM(CASE WHEN t.status IN ('Completed', 'Approved') THEN 1 ELSE 0 END) done FROM tasks t JOIN users u ON u.id = t.assigned_to
    WHERE $scope AND t.due_date BETWEEN '$from' AND '$to'" . ($fu ? " AND u.id = $fu" : '') . ' GROUP BY u.id, u.names') as $r) { $sum[(int) $r['id']] = ['name' => $r['names'], 'done' => (int) $r['done'], 'ontime' => (int) $r['ontime'], 'missed' => 0, 'just' => 0, 'unjust' => 0, 'pending' => 0]; }
foreach (to_rows($conn, "SELECT o.user_id, u.names, o.decision FROM task_overdue o JOIN users u ON u.id = o.user_id WHERE $scope AND o.due_date BETWEEN '$from' AND '$to'" . ($fu ? " AND o.user_id = $fu" : '')) as $r) {
    $k = (int) $r['user_id']; $sum[$k] = $sum[$k] ?? ['name' => $r['names'], 'done' => 0, 'ontime' => 0, 'missed' => 0, 'just' => 0, 'unjust' => 0, 'pending' => 0];
    $sum[$k]['missed']++; if ($r['decision'] === 'Justified') { $sum[$k]['just']++; } elseif ($r['decision'] === 'Unjustified') { $sum[$k]['unjust']++; } else { $sum[$k]['pending']++; }
}
uasort($sum, function ($a, $b) { return [$b['unjust'], $b['missed'], $a['name']] <=> [$a['unjust'], $a['missed'], $b['name']]; });
$people = to_rows($conn, "SELECT u.id, u.names FROM users u WHERE u.is_active = 1 AND $scope ORDER BY u.names");
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $role === 'Admin' && hash_equals(to_csrf(), (string) ($_POST['csrf'] ?? ''))) { // NEW: company policy for pay
    $v = !empty($_POST['payroll_policy']) ? '1' : '0';
    if ($v !== to_setting($conn, 'payroll_policy', '0')) { to_set_setting($conn, 'payroll_policy', $v); try { require_once '../../includes/access_control.php'; access_log($conn, $me, null, null, 'Tasks', 'Missed-deadline payroll policy ' . ($v === '1' ? 'switched on' : 'switched off')); } catch (Throwable $ex) { } }
    header('Location: overdue.php?success=' . urlencode('Saved.')); exit;
}
$policy = to_setting($conn, 'payroll_policy', '0') === '1';
$label = function ($o) { return $o['decision'] ?: ($o['explained_at'] ? 'Explained — awaiting decision' : 'Awaiting explanation'); };

if (($_GET['export'] ?? '') === 'pdf') {
    require_once '../../includes/report_kit.php';
    $cols = ['Due', 'Task', 'Employee', 'Reason given', 'Decision', 'Action', 'Decided by'];
    $pr = array_map(function ($o) use ($label) { return [date('Y-m-d', strtotime($o['due_date'])), $o['title'], $o['names'], TO_REASONS[$o['reason']] ?? '—', $label($o) . ($o['decided_reason'] ? ' (' . TO_REASONS[$o['decided_reason']] . ')' : ''), TO_ACTIONS[$o['action']] ?? '—', $o['decided_name'] ?: '—']; }, $rows);
    $notes = []; foreach ($sum as $s) { $notes[] = $s['name'] . ': ' . $s['ontime'] . ' on time of ' . $s['done'] . ' completed · ' . $s['missed'] . ' missed (' . $s['just'] . ' justified, ' . $s['unjust'] . ' unjustified, ' . $s['pending'] . ' pending)'; }
    $notes[] = 'Justified delays do not lower the performance score; unjustified missed deadlines are counted in the performance reports.';
    rk_pdf('Missed Deadlines & Accountability', [['Period', date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to))]], $cols, $pr, null, $notes, 'missed-deadlines-' . $from . '-' . $to);
}
include '../../includes/header.php'; include '../../includes/sidebar.php';
?>
<style>.od-tbl td,.od-tbl th{font-size:12.5px;vertical-align:middle;padding:5px 8px}.od-tbl th{color:#5B6275;background:#F7F8FB}.od-muted{font-size:11.5px;color:#8A90A2}</style>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
  <div><h3 class="mb-0">Missed deadlines &amp; accountability</h3><div class="small text-muted">Overdue tasks are recorded automatically. Employees explain; supervisors decide whether the delay is justified. Only unjustified delays lower the performance score.</div></div>
  <div class="d-flex gap-2"><a class="btn btn-light border btn-sm" href="index.php">Tasks</a><a class="btn btn-outline-primary btn-sm" target="_blank" href="?<?= $e(http_build_query(array_merge($_GET, ['export' => 'pdf']))); ?>">PDF</a><a class="btn btn-outline-primary btn-sm" href="?<?= $e(http_build_query(array_merge($_GET, ['export' => 'pdf', 'format' => 'xlsx']))); ?>"><i class="bi bi-file-earmark-excel"></i> Excel</a></div>
</div>
<?php if (!empty($_GET['success'])) { ?><div class="alert alert-success py-2 small"><?= $e($_GET['success']); ?></div><?php } ?>
<?php if ($role === 'Admin') { ?><form method="post" class="small mb-2"><input type="hidden" name="csrf" value="<?= $e(to_csrf()); ?>"><label><input type="checkbox" name="payroll_policy" value="1" class="form-check-input me-1"<?= $policy ? ' checked' : ''; ?> onchange="this.form.submit()">Company policy: count each unjustified missed deadline as a task score of 0 in the payroll performance bonus</label></form>
<?php } else { ?><div class="od-muted mb-2">Payroll policy: unjustified missed deadlines <?= $policy ? 'count as a score of 0 in the performance bonus' : 'do not change the performance bonus'; ?>.</div><?php } ?>
<form class="row g-2 mb-2 align-items-end" method="get">
  <div class="col-auto"><label class="od-muted d-block">From</label><input type="date" name="from" value="<?= $e($from); ?>" class="form-control form-control-sm"></div>
  <div class="col-auto"><label class="od-muted d-block">To</label><input type="date" name="to" value="<?= $e($to); ?>" class="form-control form-control-sm"></div>
  <?php if (count($people) > 1) { ?><div class="col-auto"><label class="od-muted d-block">Employee</label><select name="user" class="form-select form-select-sm"><option value="">All</option><?php foreach ($people as $p) { ?><option value="<?= (int) $p['id']; ?>"<?= $fu === (int) $p['id'] ? ' selected' : ''; ?>><?= $e($p['names']); ?></option><?php } ?></select></div><?php } ?>
  <div class="col-auto"><label class="od-muted d-block">Status</label><select name="st" class="form-select form-select-sm"><option value="">All</option><?php foreach (['explain' => 'Awaiting explanation', 'decide' => 'Awaiting decision', 'Justified' => 'Justified', 'Unjustified' => 'Unjustified'] as $k => $l) { ?><option value="<?= $k; ?>"<?= $fs === $k ? ' selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
  <div class="col-auto"><button class="btn btn-primary btn-sm">Show</button></div>
</form>
<div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table od-tbl mb-0" data-no-pager>
<thead><tr><th>Employee</th><th class="text-success">Completed on time</th><th>Completed</th><th class="text-danger">Missed deadlines</th><th>Justified</th><th class="text-danger">Unjustified</th><th>Decision pending</th></tr></thead><tbody>
<?php if (!$sum) { ?><tr><td colspan="7" class="od-muted">No task due in this period.</td></tr><?php } ?>
<?php foreach ($sum as $uid => $s) { ?><tr><td><a href="?<?= $e(http_build_query(array_merge($_GET, ['user' => $uid]))); ?>"><?= $e($s['name']); ?></a></td><td class="text-success fw-semibold"><?= $s['ontime']; ?></td><td><?= $s['done']; ?></td><td><?= $s['missed']; ?></td><td><?= $s['just']; ?></td><td class="<?= $s['unjust'] ? 'text-danger fw-semibold' : ''; ?>"><?= $s['unjust']; ?></td><td><?= $s['pending']; ?></td></tr><?php } ?>
</tbody></table></div></div>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table od-tbl mb-0" data-no-export>
<thead><tr><th>Due</th><th>Task</th><th>Employee</th><th>Recommended</th><th>Explanation</th><th>Decision</th><th>Action</th></tr></thead><tbody>
<?php if (!$rows) { ?><tr><td colspan="7" class="od-muted">No missed deadline in this period.</td></tr><?php } ?>
<?php foreach ($rows as $o) { ?><tr>
  <td class="text-nowrap"><?= date('d M Y', strtotime($o['due_date'])); ?></td>
  <td><a href="view.php?id=<?= (int) $o['task_id']; ?>"><?= $e($o['title']); ?></a><div class="od-muted"><?= $e($o['priority']); ?> · now <?= $e($o['task_status']); ?><?= $o['completed_at'] ? ' · submitted ' . date('d M', strtotime($o['completed_at'])) : ''; ?></div></td>
  <td><?= $e($o['names']); ?></td>
  <td class="od-muted"><?= $e(TO_ACTIONS[$o['recommendation']] ?? '—'); ?></td>
  <td><?= $o['explained_at'] ? $e(TO_REASONS[$o['reason']] ?? '') . '<div class="od-muted">' . $e(mb_strimwidth((string) $o['explanation'], 0, 90, '…')) . '</div>' : '<span class="od-muted">—</span>'; ?></td>
  <td><?php $l = $label($o); ?><span class="badge <?= $l === 'Justified' ? 'bg-success' : ($l === 'Unjustified' ? 'bg-danger' : 'bg-secondary'); ?>"><?= $e($l); ?></span><?= $o['decided_reason'] ? '<div class="od-muted">' . $e(TO_REASONS[$o['decided_reason']]) . ' · ' . $e($o['decided_name']) . '</div>' : ''; ?></td>
  <td class="od-muted"><?= $e(TO_ACTIONS[$o['action']] ?? '—'); ?><?= $o['new_due'] ? ' · ' . date('d M', strtotime($o['new_due'])) : ''; ?></td></tr><?php } ?>
</tbody></table></div></div>
<?php include '../../includes/footer.php'; ?>