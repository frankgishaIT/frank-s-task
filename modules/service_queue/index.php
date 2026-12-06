<?php
/**
 * NEW FILE: modules/service_queue/index.php — RM Service Queue (spec 18, Task 1.5–1.7).
 * Every employee: the customers assigned to them (ticket, customer details, service, expected time) and the buttons to
 * serve them (start, complete, hand back, no show). Supervisors (service_queue.view): every ticket of the day with
 * filters, who is free or occupied now, waiting customers, delays, and employees who repeatedly delay.
 */
require __DIR__ . '/common.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sq_csrf_ok()) { sq_go('index.php', 'error', 'The form expired. Please try again.'); }
    [$ok, $msg] = sq_act($conn, (int) ($_POST['id'] ?? 0), (string) ($_POST['act'] ?? ''), $SQ_ME, sqc('assign'), $_POST);
    sq_go((string) ($_POST['back'] ?? '') === 'view' ? 'view.php?id=' . (int) $_POST['id'] : 'index.php', $ok ? 'success' : 'error', $msg);
}
$mine = mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM sq_tickets WHERE assigned_to = $SQ_ME AND status IN ('Assigned', 'In Progress') ORDER BY status = 'In Progress' DESC, expected_at, id"), MYSQLI_ASSOC);
$mine = array_map(function ($x) use ($conn) { return sq_get($conn, (int) $x['id']); }, $mine);
$sup = sqc('view');
if ($sup) {
    $f = ['day' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['day'] ?? '') ? $_GET['day'] : date('Y-m-d'), 'status' => in_array($_GET['status'] ?? '', SQ_STATUSES, true) ? $_GET['status'] : '',
          'branch' => (int) ($_GET['branch'] ?? 0), 'emp' => (int) ($_GET['emp'] ?? 0), 'source' => in_array($_GET['source'] ?? '', SQ_SOURCES, true) ? $_GET['source'] : ''];
    $w = ["(t.day = '" . $f['day'] . "'" . ($f['day'] === date('Y-m-d') ? " OR t.status IN ('Pending', 'Assigned', 'In Progress')" : '') . ')'];
    if ($f['status']) { $w[] = "t.status = '" . $f['status'] . "'"; }
    if ($f['branch']) { $w[] = 't.branch_id = ' . $f['branch']; }
    if ($f['emp']) { $w[] = 't.assigned_to = ' . $f['emp']; }
    if ($f['source']) { $w[] = "t.source = '" . mysqli_real_escape_string($conn, $f['source']) . "'"; }
    $rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT t.*, p.product_name, u.names employee FROM sq_tickets t LEFT JOIN products p ON p.id = t.product_id LEFT JOIN users u ON u.id = t.assigned_to WHERE '
        . implode(' AND ', $w) . " ORDER BY FIELD(t.status, 'In Progress', 'Assigned', 'Pending', 'Completed', 'No Show', 'Cancelled'), t.registered_at LIMIT 500"), MYSQLI_ASSOC);
    $day = $f['day'];
    $k = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) reg, SUM(status = 'Pending') pend, SUM(status = 'Assigned') ass, SUM(status = 'In Progress') prog, SUM(status = 'Completed') done,
        SUM(delay_flagged_at IS NOT NULL) late FROM sq_tickets WHERE day = '$day'" . ($f['branch'] ? ' AND branch_id = ' . $f['branch'] : '')));
    $waits = []; $svc = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT registered_at, started_at, completed_at FROM sq_tickets WHERE day = '$day' AND started_at IS NOT NULL" . ($f['branch'] ? ' AND branch_id = ' . $f['branch'] : '')), MYSQLI_ASSOC) as $x) {
        $waits[] = sq_mins($x['registered_at'], $x['started_at']); if ($x['completed_at']) { $svc[] = sq_mins($x['started_at'], $x['completed_at']); }
    }
    $avg = function ($a) { return $a ? round(array_sum($a) / count($a)) . ' min' : '—'; };
    $cands = sq_candidates($conn, $f['branch'] ?: null); $load = sq_load($conn, array_keys($cands));
    $since = date('Y-m-d', strtotime('-30 days'));
    $delays = mysqli_fetch_all(mysqli_query($conn, "SELECT u.names, t.assigned_to, COUNT(*) n, SUM(t.delay_flagged_at IS NOT NULL) late, SUM(t.overrun_flagged_at IS NOT NULL) longs FROM sq_tickets t JOIN users u ON u.id = t.assigned_to
        WHERE t.day >= '$since' GROUP BY t.assigned_to, u.names HAVING SUM(t.delay_flagged_at IS NOT NULL) + SUM(t.overrun_flagged_at IS NOT NULL) > 0 ORDER BY late DESC, longs DESC LIMIT 10"), MYSQLI_ASSOC);
    $users = mysqli_fetch_all(mysqli_query($conn, "SELECT id, names FROM users WHERE is_active = 1 AND role IN ('Admin', 'Manager', 'Employee') ORDER BY names"), MYSQLI_ASSOC);
    $branches = sq_branches($conn);
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sq_tabs('index.php');
?>
<style>.sq-card{border:1px solid #E3E7F2;border-radius:12px;padding:10px 12px;background:#fff;margin-bottom:10px}.sq-k{font-size:11px;color:#6B7287;text-transform:uppercase;letter-spacing:.03em}.sq-v{font-size:20px;font-weight:700}
.sq-late{color:#B42318;font-weight:600}.sq-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:5px}.sq-tbl td,.sq-tbl th{font-size:13px;vertical-align:top}</style>
<div class="row g-3">
<div class="<?= $sup ? 'col-xl-4' : 'col-lg-7'; ?>">
    <h6 class="mb-2">My customers <?= $mine ? '<span class="badge rounded-pill" style="background:#DC2626">' . count($mine) . '</span>' : ''; ?></h6>
    <?php if (!$mine) { ?><div class="sq-card small text-muted">No customer is waiting for you. New tickets appear here (and in Notifications) as soon as they are assigned to you.</div><?php } ?>
    <?php foreach ($mine as $t) { $late = $t['status'] === 'Assigned' && $t['expected_at'] && strtotime($t['expected_at']) < time(); ?>
    <div class="sq-card">
        <div class="d-flex justify-content-between align-items-start gap-2"><div><a href="view.php?id=<?= (int) $t['id']; ?>" class="fw-bold"><?= sq_e($t['number']); ?></a> <?= sq_pill($t['status']); ?>
            <?= $t['skill_verified'] ? '<span class="badge bg-success-subtle text-success-emphasis">verified skill</span>' : ''; ?></div>
            <div class="small <?= $late ? 'sq-late' : 'text-muted'; ?>"><?= $t['status'] === 'In Progress' ? 'Started ' . sq_t($t['started_at']) : 'Expected ' . sq_t($t['expected_at']) . ($late ? ' · late' : ''); ?></div></div>
        <div class="mt-1"><b><?= sq_e($t['name']); ?></b> <?= $t['phone'] ? '· <a href="tel:' . sq_e($t['phone']) . '">' . sq_e($t['phone']) . '</a>' : ''; ?>
            <?= $t['customer_id'] ? '· <a href="../customers/view.php?id=' . (int) $t['customer_id'] . '">customer profile</a>' : ''; ?></div>
        <div class="small"><?= sq_e($t['product_name'] ?: 'General request'); ?> · <?= sq_e($t['source']); ?><?= $t['branch_name'] ? ' · ' . sq_e($t['branch_name']) : ''; ?></div>
        <?php if ($t['request_text']) { ?><div class="small text-muted mt-1">“<?= sq_e($t['request_text']); ?>”</div><?php } ?>
        <div class="d-flex flex-wrap gap-1 mt-2">
        <?php if ($t['status'] === 'Assigned') { ?>
            <form method="post"><?= sq_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $t['id']; ?>"><button name="act" value="start" class="btn btn-primary btn-sm">Start serving</button></form>
            <form method="post" class="d-flex gap-1"><?= sq_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $t['id']; ?>"><input name="reason" class="form-control form-control-sm" style="width:150px" placeholder="Why not you?" maxlength="200"><button name="act" value="handback" class="btn btn-outline-secondary btn-sm">Hand back</button></form>
            <form method="post"><?= sq_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $t['id']; ?>"><button name="act" value="noshow" class="btn btn-outline-danger btn-sm" onclick="return confirm('The customer did not come?')">No show</button></form>
        <?php } else { ?>
            <form method="post" class="d-flex gap-1 w-100"><?= sq_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $t['id']; ?>"><input name="outcome" class="form-control form-control-sm" placeholder="What was done for the customer" maxlength="600" required><button name="act" value="complete" class="btn btn-success btn-sm">Complete</button></form>
        <?php } ?>
        </div>
    </div>
    <?php } ?>
    <?php if ($sup) { ?>
    <h6 class="mt-3 mb-2">Employees now</h6>
    <div class="sq-card p-0"><table class="table table-sm mb-0 sq-tbl"><tbody>
    <?php foreach ($cands as $c) { $l = $load[$c['id']]; $st = !$c['available'] ? ['#A0A6B5', $c['why']] : ($l['serving'] ? ['#D97706', 'serving a customer'] : ($l['waiting'] ? ['#1E2FE0', $l['waiting'] . ' waiting'] : ['#16A34A', 'free'])); ?>
        <tr><td><span class="sq-dot" style="background:<?= $st[0]; ?>"></span><?= sq_e($c['names']); ?></td><td class="text-muted"><?= sq_e($st[1]); ?></td><td class="text-end text-muted"><?= (int) $l['today']; ?> today</td></tr>
    <?php } if (!$cands) { ?><tr><td class="text-muted small">No employee serves customers here (check the serving roles in Settings).</td></tr><?php } ?>
    </tbody></table></div>
    <h6 class="mt-3 mb-2">Repeated delays · last 30 days</h6>
    <div class="sq-card p-0"><table class="table table-sm mb-0 sq-tbl"><thead><tr><th>Employee</th><th class="text-end">Tickets</th><th class="text-end">Late start</th><th class="text-end">Long service</th></tr></thead><tbody>
    <?php foreach ($delays as $d) { ?><tr><td><a href="?emp=<?= (int) $d['assigned_to']; ?>&day=<?= sq_e($f['day']); ?>"><?= sq_e($d['names']); ?></a></td><td class="text-end"><?= (int) $d['n']; ?></td><td class="text-end sq-late"><?= (int) $d['late']; ?></td><td class="text-end"><?= (int) $d['longs']; ?></td></tr><?php } ?>
    <?php if (!$delays) { ?><tr><td colspan="4" class="text-muted small">No delay recorded.</td></tr><?php } ?>
    </tbody></table></div>
    <?php } ?>
</div>
<?php if ($sup) { ?>
<div class="col-xl-8">
    <div class="row g-2 mb-2">
        <?php foreach ([['Registered', $k['reg']], ['Waiting', (int) $k['pend'] + (int) $k['ass']], ['Being served', $k['prog']], ['Completed', $k['done']], ['Delayed', $k['late']], ['Avg wait', $avg(array_filter($waits, 'is_int'))], ['Avg service', $avg(array_filter($svc, 'is_int'))]] as [$l, $v]) { ?>
        <div class="col-6 col-md"><div class="sq-card mb-0"><div class="sq-k"><?= $l; ?></div><div class="sq-v"><?= is_string($v) && !is_numeric($v) ? sq_e($v) : (int) $v; ?></div></div></div>
        <?php } ?>
    </div>
    <form class="row g-1 mb-2 small">
        <div class="col-6 col-md-2"><input type="date" name="day" value="<?= sq_e($f['day']); ?>" class="form-control form-control-sm"></div>
        <div class="col-6 col-md-2"><select name="status" class="form-select form-select-sm"><option value="">All statuses</option><?php foreach (SQ_STATUSES as $s) { ?><option <?= $f['status'] === $s ? 'selected' : ''; ?>><?= $s; ?></option><?php } ?></select></div>
        <?php if (count($branches) > 1) { ?><div class="col-6 col-md-2"><select name="branch" class="form-select form-select-sm"><option value="0">All branches</option><?php foreach ($branches as $i => $n) { ?><option value="<?= $i; ?>" <?= $f['branch'] === $i ? 'selected' : ''; ?>><?= sq_e($n); ?></option><?php } ?></select></div><?php } ?>
        <div class="col-6 col-md-2"><select name="emp" class="form-select form-select-sm"><option value="0">All employees</option><?php foreach ($users as $u) { ?><option value="<?= (int) $u['id']; ?>" <?= $f['emp'] === (int) $u['id'] ? 'selected' : ''; ?>><?= sq_e($u['names']); ?></option><?php } ?></select></div>
        <div class="col-6 col-md-2"><select name="source" class="form-select form-select-sm"><option value="">All sources</option><?php foreach (SQ_SOURCES as $s) { ?><option <?= $f['source'] === $s ? 'selected' : ''; ?>><?= sq_e($s); ?></option><?php } ?></select></div>
        <div class="col-6 col-md-2"><button class="btn btn-outline-primary btn-sm w-100">Filter</button></div>
    </form>
    <div class="sq-card p-0" style="overflow-x:auto"><table class="table table-sm table-hover mb-0 sq-tbl"><thead><tr><th>Ticket</th><th>Customer</th><th>Service</th><th>Source</th><th>Employee</th><th>Status</th><th>Registered</th><th>Expected</th><th>Wait</th></tr></thead><tbody>
    <?php foreach ($rows as $t) { $late = $t['delay_flagged_at'] !== null; $wait = sq_mins($t['registered_at'], $t['started_at'] ?: (in_array($t['status'], SQ_OPEN, true) ? sq_now() : null)); ?>
        <tr><td><a href="view.php?id=<?= (int) $t['id']; ?>"><?= sq_e($t['number']); ?></a></td><td><?= sq_e($t['name']); ?></td><td><?= sq_e($t['product_name'] ?: 'General'); ?></td><td><?= sq_e($t['source']); ?></td>
            <td><?= $t['employee'] ? sq_e($t['employee']) . ($t['skill_verified'] ? ' <span title="verified skill">✓</span>' : '') : '<span class="text-muted">—</span>'; ?></td><td><?= sq_pill($t['status']); ?></td>
            <td><?= sq_t($t['registered_at']); ?></td><td class="<?= $late ? 'sq-late' : ''; ?>"><?= sq_t($t['expected_at']); ?><?= $late ? ' · late' : ''; ?></td><td><?= $wait !== null ? $wait . ' min' : '—'; ?></td></tr>
    <?php } if (!$rows) { ?><tr><td colspan="9" class="text-muted small">No ticket for these filters.</td></tr><?php } ?>
    </tbody></table></div>
    <div class="small text-muted mt-1">Wait = from registration until the employee started serving (still counting for open tickets). “Late” = not assisted by the expected time.</div>
</div>
<?php } ?>
</div>
<script>setTimeout(function () { if (!document.querySelector('input:focus, select:focus')) { location.reload(); } }, 60000);</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>