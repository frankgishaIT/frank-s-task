<?php
require '../../config/db.php';
require '../../includes/sales_helpers.php'; // for customer_credit_status()
require_once '../../includes/sms_messages.php'; // NEW: sms_customer_code() (the same Customer ID as the welcome SMS)
// NEW: this page had no role check of its own (every other page has one).
require_role(['Admin', 'Manager', 'Employee']);
$pageSearchScope = 'customers'; // tells the topbar search what module we're in
require '../../includes/pagination.php';
require_once '../../includes/customer_profile.php'; cp_ensure($conn); // NEW (Task 6): photo, country, profile link
include '../../includes/header.php';
include '../../includes/sidebar.php';

define('PER_PAGE', pagination_per_page(10)); // CHANGED: rows per page chosen in the list (10 / 20 / 50 / 100)
$canSendSms = in_array(current_user_role(), ['Admin', 'Manager'], true); // NEW: same roles as the Send SMS page

$currentPage = get_current_page();
// NEW (Task 2, spec 19): All / Individual / Corporate
$typeFilter = in_array($_GET['type'] ?? '', CP_TYPES, true) ? $_GET['type'] : '';
$typeSql = $typeFilter === 'Corporate' ? " AND customers.customer_type = 'Corporate'" : ($typeFilter === 'Individual' ? " AND (customers.customer_type IS NULL OR customers.customer_type <> 'Corporate')" : '');
$totalRows = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM customers WHERE is_active = 1" . $typeSql))['c'];
$totalPages = max(1, (int) ceil($totalRows / PER_PAGE));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * PER_PAGE;

// CHANGED: the balance counts only sales that are really owed (Credit and Partially Paid).
// Before, a sale still waiting for discount/credit approval was also counted as owed, although it
// is not finalized yet. Now it matches the Sales list, the SMS and the credit reminders.
$customers = mysqli_query($conn, "SELECT customers.*,
        COALESCE(SUM(CASE WHEN sales.status IN ('Credit', 'Partially Paid') THEN sales.total_amount - sales.amount_paid + sales.charges_accrued - sales.charges_paid ELSE 0 END), 0) AS balance
    FROM customers LEFT JOIN sales ON sales.customer_id = customers.id
    WHERE customers.is_active = 1" . $typeSql . "
    GROUP BY customers.id ORDER BY customers.name LIMIT " . PER_PAGE . ' OFFSET ' . $offset);
?>
<?php if (isset($_GET['success'])) { ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div><?php } ?>
<?php if (isset($_GET['error'])) { ?>
<!-- NEW: error messages were not shown on this page. -->
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div><?php } ?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Customers</h2>
    <div class="d-flex flex-wrap justify-content-end align-items-center gap-2">
        <?php if (in_array(current_user_role(), ['Admin', 'Manager'], true)) { ?>
            <!-- NEW: Customers & Credit reports -->
            <a href="reports.php" class="btn btn-sm btn-outline-primary">Reports</a>
            <!-- NEW (Task 2): Customer Analytics -->
            <a href="analytics.php" class="btn btn-sm btn-outline-primary"><i class="bi bi-bar-chart-line"></i> Analytics</a>
            <!-- NEW: new customers by original registration branch -->
            <a href="registrations.php" class="btn btn-sm btn-outline-primary"><i class="bi bi-diagram-3"></i> Registration branches</a>
            <!-- NEW (Task 2, spec 19): customers registered by each staff member, targets, top performers -->
            <a href="staff_registrations.php" class="btn btn-sm btn-outline-primary"><i class="bi bi-person-badge"></i> Registrations by staff</a>
            <!-- NEW: Rewards Management -->
            <a href="rewards.php" class="btn btn-sm btn-outline-primary">Rewards</a>
        <?php } ?>
        <a href="create.php" class="rm-btn rm-btn-primary">+ Add Customer</a>
    </div>
</div>
<ul class="nav nav-pills small mb-2"><?php foreach (['' => 'All', 'Individual' => 'Individual', 'Corporate' => 'Corporate'] as $k => $l) { ?><li class="nav-item"><a class="nav-link py-1 <?= $typeFilter === $k ? 'active' : ''; ?>" href="?type=<?= $k; ?>"><?= $l; ?></a></li><?php } ?></ul>
<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div id="pageResultsContainer">
        <div class="table-responsive">
        <table class="table table-bordered table-hover bg-white mb-0">
<tr>
    <th>Customer ID</th>
    <th>Name</th>
    <th>Phone</th>
    <th>Email</th>
    <th>Location</th>
    <th>Outstanding Balance</th>
    <th>Loyalty Points</th>
    <th>Credit Status</th>
    <th>Action</th>
</tr>
<?php if (mysqli_num_rows($customers) === 0) { ?>
<tr><td colspan="9" class="text-center text-muted py-4">No customers yet.</td></tr><?php } ?>
<?php while ($customer = mysqli_fetch_assoc($customers)) {
    $loyaltyPoints = (int) $customer['loyalty_points'];
    $creditStatus = customer_credit_status($loyaltyPoints);
    $balance = (float) $customer['balance'];
    // NEW: a phone number that cannot receive SMS (not 07 + 8 digits) is flagged, so it gets corrected.
    $phoneOk = sms_normalize_phone($customer['phone'] ?? null) !== null;
?>
<tr>
    <!-- NEW: the Customer ID used in the welcome SMS (RMC + the customer number with 6 digits). -->
    <td class="text-nowrap fw-semibold"><?= htmlspecialchars(sms_customer_code($conn, (int) $customer['id']), ENT_QUOTES, 'UTF-8'); ?></td>
    <td><a href="view.php?id=<?= (int) $customer['id']; ?>" class="d-inline-flex align-items-center gap-2 text-decoration-none"><?= cp_avatar($customer, 26, ''); ?><span><?= htmlspecialchars($customer['name'], ENT_QUOTES, 'UTF-8'); ?></span></a><?= cp_type_badge($customer); ?></td>
    <td class="text-nowrap">
        <?= htmlspecialchars($customer['phone'] ?? '—', ENT_QUOTES, 'UTF-8'); ?>
        <?php if (strpos((string) ($customer['phone'] ?? ''), '+') === 0) { ?><span class="badge bg-info text-dark" title="International number: no SMS is sent abroad">Intl</span><?php } elseif (!$phoneOk) { ?>
            <span class="badge bg-warning text-dark" title="This number cannot receive SMS. It must be 10 digits starting with 07.">Check number</span>
        <?php } ?>
    </td>
    <td><?= htmlspecialchars($customer['email'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?php
        $locTxt = cp_location($customer); // CHANGED (Task 6): Rwanda or abroad
        echo $locTxt !== '' ? htmlspecialchars($locTxt, ENT_QUOTES, 'UTF-8') : '<span class="text-muted">—</span>';
    ?></td>
    <td><?php if ($balance > 0.009) { ?>
    <span class="text-danger fw-semibold">RWF <?= number_format($balance, 2); ?></span>
    <?php } else { ?><span class="text-muted">RWF 0.00</span><?php } ?></td>
    <td><span class="fw-semibold"><?= $loyaltyPoints; ?></span></td>
    <td>
        <span class="badge bg-<?= $creditStatus === 'Allowed' ? 'success' : 'danger'; ?>"><?= htmlspecialchars($creditStatus, ENT_QUOTES, 'UTF-8'); ?></span>
    </td>
    <td class="text-nowrap">
        <?php if ($canSendSms) { ?>
            <!-- CHANGED (Task 5): only Admins and Managers can edit customers -->
            <a href="edit.php?id=<?= (int) $customer['id']; ?>" class="rm-btn rm-btn-warning rm-btn-sm">Edit</a>
            <?php if (in_array((string) ($_SESSION['user_role'] ?? ''), ['Admin', 'Manager'], true)) { ?><a href="../tasks/create.php?from=customer:<?= (int) $customer['id']; ?>" class="rm-btn rm-btn-secondary rm-btn-sm" title="Assign a follow-up task for this customer">Task</a><?php } ?>
        <?php } ?>
        <?php if ($canSendSms) { ?>
            <!-- NEW: this customer's Rewards section (history, points balance, record a reward) -->
            <a href="rewards.php?customer_id=<?= (int) $customer['id']; ?>" class="btn btn-outline-success btn-sm" title="Rewards"><i class="bi bi-gift"></i> Rewards</a>
        <?php } ?>
        <?php if ($canSendSms && $phoneOk) { ?>
            <!-- NEW: SMS to this customer. With a balance it opens the credit reminder; otherwise a blank message. -->
            <a href="../sms/sms_compose.php?group=customer&id=<?= (int) $customer['id']; ?>&template=<?= $balance > 0.009 ? 'credit' : 'custom'; ?>" class="btn btn-outline-primary btn-sm" title="Send an SMS to this customer"><i class="bi bi-chat-dots"></i> SMS</a>
        <?php } ?>
    </td>
</tr>
<?php } ?>
</table>
        </div>
        </div>
        <div id="pageResultsPagination">
        <?php render_pagination($currentPage, $totalPages, $typeFilter !== '' ? ['type' => $typeFilter] : []); ?>
        </div>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>