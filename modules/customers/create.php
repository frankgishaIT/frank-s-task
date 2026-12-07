<?php
require '../../config/db.php';
require '../../includes/notification_helper.php';
require_once '../../includes/sms_messages.php'; // NEW: welcome SMS to the new customer
// NEW: this page had no role check of its own (every other page has one).
require_role(['Admin', 'Manager', 'Employee']);
require_once '../../includes/customer_name_helpers.php'; // NEW (Task 2A): First / Last Name
customer_names_ensure($conn);

require_once '../../includes/customer_profile.php'; // NEW (Task 6): country, location, identification, photo
cp_ensure($conn);
$cpVals = ['country' => 'RW', 'customer_type' => 'Individual'];

if (isset($_POST['save'])) {
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');
    // CHANGED (Task 6): country-aware phone and location; (Task 2, spec 19) Rwanda: District, Sector, Cell, Village, optional
    [$cp, $cpErr] = cp_from_post($_POST);
    // NEW (Task 2, spec 19): Individual (First / Last Name) or Corporate (Company Name, TIN, Company Representative)
    [$who, $whoErr] = cp_identity_from_post($conn, $_POST, strtoupper((string) ($_POST['country'] ?? 'RW')));
    $cpVals = array_merge($_POST, $cp, $who);
    $phone = $cp['phone'] ?? trim($_POST['phone'] ?? '');

    if ($whoErr) { $error = $whoErr; }
    elseif ($cpErr) { $error = $cpErr; }
    elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $error = 'Please enter a valid email address.'; }
    else {
        // A customer must be identifiable by phone number, and the same
        // phone number can't belong to two different customer records.
        $dupStatement = mysqli_prepare($conn, 'SELECT id FROM customers WHERE phone = ?');
        mysqli_stmt_bind_param($dupStatement, 's', $phone);
        mysqli_stmt_execute($dupStatement);
        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($dupStatement));

        if ($existing) {
            $error = 'A customer with this phone number already exists.';
        } else {
            try { $files = cp_save_files($conn, current_user_id() ? (int) current_user_id() : null); } catch (RuntimeException $e) { $files = null; $error = $e->getMessage(); }
            if ($files !== null) {
                $statement = mysqli_prepare($conn, 'INSERT INTO customers (name, first_name, last_name, phone, email, province, district, sector, address, country, region, city, cell, village, national_id, passport_number, passport_file, photo,
                    customer_type, company_name, tin, company_rep) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $pf = $files['passport_file'] ?? null; $photo = $files['photo'] ?? null;
                mysqli_stmt_bind_param($statement, 'ssssssssssssssssssssss', $who['name'], $who['first_name'], $who['last_name'], $phone, $email, $cp['province'], $cp['district'], $cp['sector'], $address,
                    $cp['country'], $cp['region'], $cp['city'], $cp['cell'], $cp['village'], $cp['national_id'], $cp['passport_number'], $pf, $photo,
                    $who['customer_type'], $who['company_name'], $who['tin'], $who['company_rep']);
                if (mysqli_stmt_execute($statement)) {
                    $customerId = (int) mysqli_insert_id($conn);
                    require_once __DIR__ . '/../../includes/branch_helpers.php'; br_stamp($conn, 'customers', $customerId); require_once __DIR__ . '/../../includes/customer_registration.php'; cr_record_new($conn, $customerId, current_user_id() ? (int) current_user_id() : null); // NEW: permanent original registration branch
                    // NEW: welcome SMS with the Customer ID (Rwandan numbers; no SMS is sent abroad).
                    $creator = current_user_id();
                    if ($cp['country'] === 'RW') { sms_notify_customer_welcome($conn, $customerId, $creator ? (int) $creator : null); }
                    header('Location: view.php?id=' . $customerId . '&success=' . urlencode('Customer added successfully. Customer ID: ' . sms_customer_code($conn, $customerId) . '.'));
                    exit;
                }
                $error = 'Unable to add customer.';
            }
        }
    }
}
include '../../includes/header.php';
include '../../includes/sidebar.php';
$modal_icon = 'bi-person-plus-fill';
$modal_title = 'Add Customer';
$modal_subtitle = 'Create a new customer profile.';
?>
<div class="rm-modal-backdrop">
    <div class="rm-modal">
    <?php include '../../includes/model_header.php'; ?>
    <div class="rm-modal-body">
        <?php if (isset($error)) { ?>
        <div class="alert alert-danger d-flex align-items-center gap-2 mb-3" style="border-radius:10px; border:none; background:var(--accent-red-bg); color:var(--accent-red); font-size:13px; padding:10px 14px;"><i class="bi bi-exclamation-circle-fill"></i><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php } ?>
        <form method="POST" enctype="multipart/form-data">
            <?= cp_identity_form($cpVals); // NEW (Task 2, spec 19): Individual or Corporate ?>
            <div class="mb-3"><label class="form-label small fw-semibold text-muted">Email</label><input type="email" name="email" class="form-control rm-input" value="<?= htmlspecialchars($email ?? '', ENT_QUOTES, 'UTF-8'); ?>"></div>
            <?= cp_form($conn, $cpVals, true); // NEW (Task 6): country, phone, location, identification, photo ?>
            <div class="mb-4"><label class="form-label small fw-semibold text-muted">Address (optional detail e.g. landmark, street)</label><textarea name="address" class="form-control rm-input" rows="3" style="height:auto;"><?= htmlspecialchars($address ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea></div>
            <div class="d-grid gap-2 d-md-flex justify-content-end mt-4">
                <button type="submit" name="save" class="rm-btn rm-btn-primary">
                    <i class="bi bi-check-circle-fill me-2"></i>Save Customer</button>
                <a href="index.php" class="rm-btn rm-btn-secondary">
                    <i class="bi bi-x-circle-fill me-2"></i>Cancel
                </a>
            </div>
        </form>
    </div>
</div></div>


<?php include '../../includes/footer.php'; ?>