<?php
/**
 * NEW FILE: modules/customers/view.php — CUSTOMER PROFILE (Task 6).
 * Photo, contact, country and location, identification (masked unless the viewer has customers.identity),
 * purchases at a glance, and links to edit, the statement and the sales.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/customer_profile.php';
require_once '../../includes/sms_messages.php';
require_role(['Admin', 'Manager', 'Employee']);
cp_ensure($conn);
$id = (int) ($_GET['id'] ?? 0);
$s = mysqli_prepare($conn, 'SELECT * FROM customers WHERE id = ?'); mysqli_stmt_bind_param($s, 'i', $id); mysqli_stmt_execute($s);
$c = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
if (!$c) { header('Location: index.php?error=' . urlencode('Customer not found.')); exit; }
$canIdentity = access_can('customers.identity', $conn);
$canEdit = in_array(current_user_role(), ['Admin', 'Manager'], true);
$iso = cp_country($c);
[$score, $missing] = cp_completeness($c);
$sum = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) n, COALESCE(SUM(total_amount), 0) total, MAX(sale_date) last,
    COALESCE(SUM(CASE WHEN status IN ('Credit', 'Partially Paid') THEN total_amount - amount_paid ELSE 0 END), 0) owed
    FROM sales WHERE customer_id = $id AND status IN ('Paid', 'Partially Paid', 'Credit')"));
$code = sms_customer_code($conn, $id);
// NEW (Task 2, spec 19): who registered the customer (kept when others edit), and where
require_once '../../includes/customer_registration.php';
cr_backfill_staff($conn);
$reg = cr_get($conn, $id);
$isCorp = cp_type($c) === 'Corporate';
include '../../includes/header.php';
include '../../includes/sidebar.php';
$row = function ($label, $value) { return '<div class="d-flex justify-content-between border-bottom py-1 small"><span class="text-muted">' . cp_e($label) . '</span><span class="text-end">' . $value . '</span></div>'; };
?>
<div class="container-fluid" style="max-width:1100px">
<?php if (!empty($_GET['success'])) { ?><div class="alert alert-success py-2 small"><?= cp_e($_GET['success']); ?></div><?php } ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <div class="d-flex align-items-center gap-3">
        <?= cp_avatar($c, 72); ?>
        <div><h4 class="mb-0"><?= cp_e($c['name']); ?><?= cp_type_badge($c); ?></h4>
            <div class="small text-muted">Customer ID <strong><?= cp_e($code); ?></strong> · <?= cp_e(cp_country_name($iso)); ?><?= $iso !== 'RW' ? ' · international customer' : ''; ?><?= (int) ($c['is_active'] ?? 1) ? '' : ' · <span class="text-danger">inactive</span>'; ?></div></div>
    </div>
    <div class="d-flex gap-1">
        <?php if ($canEdit) { ?><a href="edit.php?id=<?= $id; ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-pencil"></i> Edit</a><?php } ?>
        <a href="reports.php?report=statement&customer_id=<?= $id; ?>&period=all_time" class="btn btn-outline-secondary btn-sm"><i class="bi bi-file-text"></i> Statement</a>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">Customers</a>
    </div>
</div>
<div class="row g-3">
<div class="col-lg-6">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h6 class="fw-semibold">Contact and location</h6>
        <?= $row('Customer type', $isCorp ? 'Corporate' : 'Individual'); ?>
        <?php if ($isCorp) { ?><?= $row('Company Name', cp_e($c['company_name'] ?: $c['name'])); ?><?= $row('TIN', cp_e($c['tin'] ?: '—')); ?><?= $row('Company Representative', cp_e($c['company_rep'] ?: '—')); ?><?php } ?>
        <?= $row('Phone', cp_e($c['phone'] ?: '—')); ?>
        <?= $row('Email', cp_e($c['email'] ?: '—')); ?>
        <?= $row('Country', cp_e(cp_country_name($iso))); ?>
        <?php if ($iso === 'RW') { ?>
            <?= $row('Province', cp_e($c['province'] ?: '—')); ?><?= $row('District', cp_e($c['district'] ?: '—')); ?><?= $row('Sector', cp_e($c['sector'] ?: '—')); ?>
            <?= $row('Cell', cp_e($c['cell'] ?: '—')); ?><?= $row('Village', cp_e($c['village'] ?: '—')); ?>
        <?php } else { ?>
            <?= $row('State / Region', cp_e($c['region'] ?: '—')); ?><?= $row('City', cp_e($c['city'] ?: '—')); ?>
        <?php } ?>
        <?= $row('Address', cp_e($c['address'] ?: '—')); ?>
        <?= $row('Registered', $c['created_at'] ? date('d M Y', strtotime($c['created_at'])) : '—'); ?>
        <?php // NEW (Task 2, spec 19): the staff member who registered the customer; editing the customer never changes it
        $regBy = $reg && $reg['registered_by_name'] ? '<strong>' . cp_e($reg['registered_by_name']) . '</strong>' . (($reg['staff_basis'] ?? '') === 'recorded' ? '' : ' <span class="text-muted" style="font-size:11px">(' . cp_e(cr_staff_basis_label($reg['staff_basis'] ?? null)) . ')</span>') : '<span class="text-muted">Not recorded</span>';
        echo $row('Registered by', $regBy);
        if ($reg && $reg['branch_id'] !== null) { echo $row('Registration branch', cp_e(cr_branch_name($conn, (int) $reg['branch_id']))); } ?>
    </div></div>
</div>
<div class="col-lg-6">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h6 class="fw-semibold d-flex justify-content-between">Identification <span class="badge <?= $score === 4 ? 'bg-success' : ($score >= 2 ? 'bg-warning text-dark' : 'bg-danger'); ?>"><?= $score; ?>/4 complete</span></h6>
        <?php if ($missing) { ?><div class="small text-muted mb-1">Missing: <?= cp_e(implode(', ', $missing)); ?></div><?php } ?>
        <?= $row('National ID', $canIdentity ? cp_e($c['national_id'] ?: '—') : cp_e(cp_mask($c['national_id'] ?? ''))); ?>
        <?= $row('Passport number', $canIdentity ? cp_e($c['passport_number'] ?: '—') : cp_e(cp_mask($c['passport_number'] ?? ''))); ?>
        <?= $row('Passport copy', !empty($c['passport_file']) ? ($canIdentity ? '<a href="file.php?id=' . $id . '" target="_blank">Open</a>' : 'on file') : '—'); ?>
        <?= $row('Photograph', !empty($c['photo']) ? 'on file' : '—'); ?>
        <?php if (!$canIdentity) { ?><div class="small text-muted mt-1">ID numbers are partly hidden. Staff with "See ID numbers and passport copies" see them in full.</div><?php } ?>
    </div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h6 class="fw-semibold">Purchases</h6>
        <?= $row('Purchases', number_format((int) $sum['n'])); ?>
        <?= $row('Total bought', 'RWF ' . number_format((float) $sum['total'], 0)); ?>
        <?= $row('Owed now', 'RWF ' . number_format(max(0, (float) $sum['owed']), 0)); ?>
        <?= $row('Last purchase', $sum['last'] ? date('d M Y', strtotime($sum['last'])) : '—'); ?>
        <?= $row('Loyalty points', number_format((int) ($c['loyalty_points'] ?? 0))); ?>
    </div></div>
</div>
</div>
</div>
<?php include '../../includes/footer.php'; ?>