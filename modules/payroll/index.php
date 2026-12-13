<?php
require '../../config/db.php';
$pageSearchScope = 'payroll'; // tells the topbar search what module we're in
require_role(['Admin']);
require '../../includes/pagination.php';
// NEW (Task 1.4): the decision to deduct PAYE and RSSB from net salaries (off until an Admin turns it on; logged)
require_once __DIR__ . '/../../includes/payroll_statutory.php';
if (empty($_SESSION['ps_csrf'])) { $_SESSION['ps_csrf'] = bin2hex(random_bytes(16)); }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ps_deduct'])) {
    if (!hash_equals($_SESSION['ps_csrf'], (string) ($_POST['csrf'] ?? ''))) { header('Location: index.php?error=' . urlencode('The page had expired.')); exit; }
    ps_set_deduct($conn, $_POST['ps_deduct'] === '1', (int) $_SESSION['user_id']);
    header('Location: index.php?success=' . urlencode($_POST['ps_deduct'] === '1' ? 'PAYE and RSSB will be deducted on new and edited payroll lines. Existing lines are unchanged until edited.' : 'PAYE and RSSB will be shown on payslips for information only (not deducted).')); exit;
}
$psOn = ps_deduct_on($conn);
include '../../includes/header.php';
include '../../includes/sidebar.php';
define('PER_PAGE', pagination_per_page(10)); // CHANGED: rows per page chosen in the list (10 / 20 / 50 / 100)
$currentPage = get_current_page();
require_once __DIR__ . '/../../includes/branch_helpers.php'; // NEW (Multi-branch): lists follow the branch selected in the top bar
$prScope = ' WHERE ' . br_scope_sql($conn, 'payroll.branch_id');
$totalRows = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT COUNT(*) AS c FROM payroll' . $prScope))['c'];
$totalPages = max(1, (int) ceil($totalRows / PER_PAGE));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * PER_PAGE;
$payrolls = mysqli_query($conn, 'SELECT payroll.*, users.names AS employee_name, departments.name AS department_name FROM payroll INNER JOIN users ON payroll.user_id = users.id LEFT JOIN departments ON users.department_id = departments.id' . $prScope . ' ORDER BY payroll.pay_period DESC, users.names LIMIT ' . PER_PAGE . ' OFFSET ' . $offset);
?>
<?php if (isset($_GET['success'])) { ?><div class="alert alert-success alert-dismissible fade show" role="alert"><?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8'); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php } ?>
<?php if (isset($_GET['error'])) { ?><div class="alert alert-danger alert-dismissible fade show" role="alert"><?= htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php } ?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Payroll Management</h2>
    <!-- NEW: Reports, next to Generate Payroll -->
    <div class="d-flex gap-2">
        <a href="analytics.php" class="btn btn-outline-primary">Analytics</a> <a href="reports.php" class="btn btn-outline-primary">Reports</a>
        <a href="create.php" class="btn btn-primary">+ Generate Payroll</a>
    </div>
</div>
<form method="POST" class="small border rounded px-2 py-1 mb-3 d-flex align-items-center gap-2 flex-wrap" style="background:#FAFBFD" onsubmit="return confirm('Change how PAYE and RSSB are handled on new and edited payroll lines?')">
    <input type="hidden" name="csrf" value="<?= $_SESSION['ps_csrf']; ?>"><input type="hidden" name="ps_deduct" value="<?= $psOn ? '0' : '1'; ?>">
    <span><i class="bi bi-bank"></i> PAYE and RSSB (from the approved <a href="../tax/rules.php">tax rules</a>): <strong><?= $psOn ? 'deducted from net salaries' : 'shown on payslips for information, not deducted'; ?></strong>. Employer contributions are never taken from pay.</span>
    <button class="btn btn-outline-secondary btn-sm py-0"><?= $psOn ? 'Stop deducting' : 'Deduct from net salaries'; ?></button>
</form>
<div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive">
<table class="table table-bordered table-hover bg-white mb-0">
<tr><th>Pay Period</th><th>Employee</th><th>Basic</th><th>Attendance</th><th>Overtime</th><th>Performance</th><th>Commission</th><th>Bonus</th><th>Deductions</th><th>Net Salary</th><th>Status</th><th>Action</th></tr>
<?php if (mysqli_num_rows($payrolls) === 0) { ?><tr><td colspan="12" class="text-center text-muted py-4">No payroll records generated yet.</td></tr><?php } ?>
<?php while ($payroll = mysqli_fetch_assoc($payrolls)) { ?>
<tr>
    <td><?= date('F Y', strtotime($payroll['pay_period'])); ?></td>
    <td><?= htmlspecialchars($payroll['employee_name'], ENT_QUOTES, 'UTF-8'); ?></td>
    <td>RWF <?= number_format((float) $payroll['basic_salary'], 2); ?></td>
    <td class="text-danger">-<?= number_format((float) $payroll['attendance_deduction'], 2); ?><br><small class="text-muted"><?= (int) $payroll['absent_days']; ?> absent day(s)</small></td>
    <td class="text-success">+<?= number_format((float) $payroll['overtime_pay'], 2); ?></td>
    <td class="text-success">+<?= number_format((float) $payroll['performance_bonus'], 2); ?><br><small class="text-muted"><?= $payroll['avg_performance_score'] !== null ? htmlspecialchars((string) $payroll['avg_performance_score'], ENT_QUOTES, 'UTF-8') . '/100' : '—'; ?></small></td>
    <td>+<?= number_format((float) $payroll['sales_commission'], 2); ?></td>
    <td>+<?= number_format((float) $payroll['bonus'], 2); ?></td>
    <td class="text-danger">-<?= number_format((float) $payroll['deductions'], 2); ?></td>
    <td><strong>RWF <?= number_format((float) $payroll['net_salary'], 2); ?></strong></td>
    <td><span class="badge bg-<?= $payroll['status'] === 'Paid' ? 'success' : 'secondary'; ?>"><?= htmlspecialchars($payroll['status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
    <td class="text-nowrap"><a href="payslip.php?id=<?= (int) $payroll['id']; ?>" target="_blank" class="btn btn-outline-primary btn-sm">Payslip</a> <a href="edit.php?id=<?= (int) $payroll['id']; ?>" class="rm-btn rm-btn-warning rm-btn-sm">Edit</a> <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Delete this payroll record? If it was Paid, the money goes back to the Operating Fund.')"><input type="hidden" name="id" value="<?= (int) $payroll['id']; ?>"><button type="submit" class="rm-btn rm-btn-danger rm-btn-sm">Delete</button></form></td>
</tr>
<?php } ?>
</table>
</div><?php render_pagination($currentPage, $totalPages); ?></div></div>
<?php include '../../includes/footer.php'; ?>