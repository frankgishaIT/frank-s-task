<?php
/**
 * CHANGED (Task 8, spec 19): the payslip is now a real PDF with the official RISE MOTIVE header, as on Sales Receipts
 * (includes/payslip_pdf.php). ?pdf=1 opens the PDF, ?pdf=1&dl=1 downloads it; the page shows the same PDF on screen
 * (readable on phones too) with Open and Download buttons. Before, "Download PDF" only opened the browser's print window.
 * Access unchanged: Admins see every payslip, everyone else only their own.
 */
require '../../config/db.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
require_once __DIR__ . '/../../includes/branch_helpers.php'; br_guard_record($conn, 'payroll', $id); // NEW (Multi-branch): records of other branches are refused (and logged)
if (!$id) { header('Location: index.php?error=' . urlencode('Invalid payslip requested.')); exit; }

$statement = mysqli_prepare($conn, 'SELECT payroll.*, users.names AS employee_name, users.email AS employee_email, departments.name AS department_name
    FROM payroll
    INNER JOIN users ON payroll.user_id = users.id
    LEFT JOIN departments ON users.department_id = departments.id
    WHERE payroll.id = ?');
mysqli_stmt_bind_param($statement, 'i', $id);
mysqli_stmt_execute($statement);
$payroll = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));

if (!$payroll) { header('Location: index.php?error=' . urlencode('Payslip not found.')); exit; }

// Admins can view any payslip. Everyone else may only view their own.
if (current_user_role() !== 'Admin' && (int) $payroll['user_id'] !== (int) current_user_id()) {
    http_response_code(403);
    include '../../includes/access_denied.php';
    exit;
}

require_once __DIR__ . '/../../includes/payslip_pdf.php';
if (!empty($_GET['pdf'])) { psl_output($conn, $payroll, !empty($_GET['dl'])); }

require_once __DIR__ . '/../../includes/portal_pdf_viewer.php';
$pslNo = psl_number((int) $payroll['id']);
$pslMonth = date('F Y', strtotime((string) $payroll['pay_period']));
$back = current_user_role() === 'Admin' ? 'index.php' : 'my.php';
include '../../includes/header.php';
include '../../includes/sidebar.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h3 class="mb-0">Payslip <?= htmlspecialchars($pslMonth, ENT_QUOTES, 'UTF-8'); ?></h3>
        <div class="small text-muted"><?= htmlspecialchars($payroll['employee_name'], ENT_QUOTES, 'UTF-8'); ?> · <?= htmlspecialchars($pslNo, ENT_QUOTES, 'UTF-8'); ?> · <?= $payroll['status'] === 'Paid' ? 'Paid' : 'Draft, not yet paid'; ?></div></div>
    <a href="<?= $back; ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back</a>
</div>
<div style="max-width:980px">
<?= portal_pdf_viewer('payslip.php?id=' . (int) $payroll['id'] . '&pdf=1', 'Payslip ' . $pslNo, 'payslip.php?id=' . (int) $payroll['id'] . '&pdf=1', 'payslip.php?id=' . (int) $payroll['id'] . '&pdf=1&dl=1'); ?>
</div>
<?php include '../../includes/footer.php'; ?>