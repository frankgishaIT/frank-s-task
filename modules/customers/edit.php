<?php
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); /* CHANGED: one staff session (RMSTAFF) */
}
require '../../config/db.php';
require '../../includes/notification_helper.php';
// CHANGED (Task 5): only Admins and Managers may edit customer records. Employees are refused here,
// on the server, so a direct address or a manually sent form cannot get around it.
require_role(['Admin', 'Manager']);
require_once '../../includes/customer_name_helpers.php'; // NEW (Task 2A): First / Last Name
customer_names_ensure($conn);

// CHANGED: problems are sent as "error" (they were sent as "success"), and messages are urlencoded.
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { header('Location: index.php?error=' . urlencode('Invalid customer selected.')); exit; }
$statement = mysqli_prepare($conn, 'SELECT * FROM customers WHERE id = ?');
mysqli_stmt_bind_param($statement, 'i', $id);
mysqli_stmt_execute($statement);
$customer = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));
if (!$customer) { header('Location: index.php?error=' . urlencode('Customer not found.')); exit; }

require_once '../../includes/customer_profile.php'; // NEW (Task 6)
cp_ensure($conn);
require_once '../../includes/access_control.php';
$canIdentity = access_can('customers.identity', $conn);

if (isset($_POST['update'])) {
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $post = $_POST;
    if (!$canIdentity) { $post['national_id'] = $customer['national_id'] ?? ''; $post['passport_number'] = $customer['passport_number'] ?? ''; } // cannot be changed without the permission
    // CHANGED (Task 6): country-aware phone and location; the same phone rules as Add Customer
    [$cp, $cpErr] = cp_from_post($post, $customer); // CHANGED (Task 2, spec 19): a location recorded before the official lists is kept
    // NEW (Task 2, spec 19): Individual (First / Last Name) or Corporate (Company Name, TIN, Company Representative)
    [$who, $whoErr] = cp_identity_from_post($conn, $post, strtoupper((string) ($post['country'] ?? 'RW')), (int) $id);
    $name = $who['name'] ?? '';
    $phone = $cp['phone'] ?? trim($_POST['phone'] ?? '');
    $dup = null;
    if (!$cpErr) {
        $dupStatement = mysqli_prepare($conn, 'SELECT id, name FROM customers WHERE phone = ? AND id <> ?');
        mysqli_stmt_bind_param($dupStatement, 'si', $phone, $id);
        mysqli_stmt_execute($dupStatement);
        $dup = mysqli_fetch_assoc(mysqli_stmt_get_result($dupStatement));
    }

    if ($whoErr) { $error = $whoErr; }
    elseif ($cpErr) { $error = $cpErr; }
    elseif ($dup) { $error = 'This phone number already belongs to another customer (' . $dup['name'] . ').'; }
    elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $error = 'Please enter a valid email address.'; }
    else {
        try { $files = cp_save_files($conn, current_user_id() ? (int) current_user_id() : null); } catch (RuntimeException $e) { $files = null; $error = $e->getMessage(); }
        if (!$canIdentity) { unset($files['passport_file']); }
        if ($files !== null) {
            $pf = $files['passport_file'] ?? ($customer['passport_file'] ?? null); $photo = $files['photo'] ?? ($customer['photo'] ?? null);
            // The record of who registered the customer (customer_registrations) is never touched by an edit.
            $statement = mysqli_prepare($conn, 'UPDATE customers SET name = ?, first_name = ?, last_name = ?, phone = ?, email = ?, province = ?, district = ?, sector = ?, address = ?,
                country = ?, region = ?, city = ?, cell = ?, village = ?, national_id = ?, passport_number = ?, passport_file = ?, photo = ?, customer_type = ?, company_name = ?, tin = ?, company_rep = ? WHERE id = ?');
            mysqli_stmt_bind_param($statement, 'ssssssssssssssssssssssi', $name, $who['first_name'], $who['last_name'], $phone, $email, $cp['province'], $cp['district'], $cp['sector'], $address,
                $cp['country'], $cp['region'], $cp['city'], $cp['cell'], $cp['village'], $cp['national_id'], $cp['passport_number'], $pf, $photo,
                $who['customer_type'], $who['company_name'], $who['tin'], $who['company_rep'], $id);
            mysqli_stmt_execute($statement);

            $editorName = $_SESSION['user_name'] ?? 'A user';
            notify($conn, 'Customer Updated', $editorName . ' updated customer "' . $name . '".');
            if (!empty($files)) { require_once '../../includes/access_control.php'; access_log($conn, current_user_id() ? (int) current_user_id() : null, null, null, 'customer_files', 'Customer #' . $id . ': ' . implode(' and ', array_map(function ($k) { return $k === 'photo' ? 'photograph' : 'passport copy'; }, array_keys($files))) . ' uploaded'); }

            header('Location: view.php?id=' . $id . '&success=' . urlencode('Customer updated successfully.')); exit;
        }
    }
    $customer = array_merge($customer, $post, ['email' => $email, 'address' => $address], $cp, $who);
}

include '../../includes/header.php';
include '../../includes/sidebar.php';
$modal_icon = 'bi-person-gear'; $modal_title = 'Edit Customer'; $modal_subtitle = 'Update this customer\'s details.';
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<div class="rm-modal-backdrop"><div class="rm-modal">
    <?php include '../../includes/model_header.php'; ?>
    <div class="rm-modal-body">
        <?php if (isset($error)) { ?>
        <div class="alert alert-danger d-flex align-items-center gap-2 mb-3" style="border-radius:10px; border:none; background:var(--accent-red-bg); color:var(--accent-red); font-size:13px; padding:10px 14px;"><i class="bi bi-exclamation-circle-fill"></i>
        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php } ?>
        <form method="POST" enctype="multipart/form-data">
            <?= cp_identity_form($customer); // NEW (Task 2, spec 19): Individual or Corporate ?>
            <div class="mb-3"><label class="form-label small fw-semibold text-muted">Email</label><input type="email" name="email" class="form-control rm-input" value="<?= htmlspecialchars($customer['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"></div>
            <?= cp_form($conn, $customer, $canIdentity); // NEW (Task 6): country, phone, location, identification, photo ?>
            <div class="mb-4">
                <label class="form-label small fw-semibold text-muted">Address (optional detail e.g. landmark, street)</label>
                <textarea name="address" class="form-control rm-input" rows="3" style="height:auto;"><?= htmlspecialchars($customer['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
            </div>
            <div class="d-grid gap-2 d-md-flex justify-content-end mt-4">
                <button class="rm-btn rm-btn-primary" type="submit" name="update">
                    <i class="bi bi-check-circle-fill me-2"></i>Update Customer</button>
                <a href="view.php?id=<?= (int) $id; ?>" class="rm-btn rm-btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div></div>

<?php /* NEW: original registration branch (permanent; every branch can still serve this customer) */
require_once '../../includes/customer_registration.php';
cr_backfill_staff($conn); // NEW (Task 2)
$crRec = cr_get($conn, (int) $id);
if ($crRec) {
    if (empty($_SESSION['cr_csrf'])) { $_SESSION['cr_csrf'] = bin2hex(random_bytes(16)); }
    $crBranches = br_enabled($conn) ? br_all($conn) : [];
    $crH = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }; ?>
<div class="card border-0 shadow-sm mt-3" id="origin" style="max-width:900px;"><div class="card-body">
    <div class="d-flex justify-content-between"><h6 class="mb-1">Original registration</h6><a class="small" href="registrations.php">Report</a></div>
    <div class="small"><span class="text-muted">Branch:</span> <strong><?= $crH($crRec['branch_id'] !== null ? cr_branch_name($conn, (int) $crRec['branch_id']) : 'Not established'); ?></strong>
        <?= $crRec['status'] === 'review' ? ' <span class="badge bg-warning text-dark">to review</span>' . ($crRec['suggested_branch_id'] ? ' <span class="text-muted">(suggestion: ' . $crH(cr_branch_name($conn, (int) $crRec['suggested_branch_id'])) . ')</span>' : '') : ''; ?>
        · <span class="text-muted">Date:</span> <?= $crH($crRec['registered_at'] ? substr($crRec['registered_at'], 0, 16) : '—'); ?>
        · <span class="text-muted">Registered by:</span> <?= $crH($crRec['registered_by_name'] ?: 'Not recorded'); ?> <span class="text-muted">(<?= $crH(cr_staff_basis_label($crRec['staff_basis'] ?? null)); ?>)</span></div>
    <div class="small text-muted"><?= $crH($crRec['basis']); ?>. It never changes when the customer is served at another branch.</div>
    <?php if (current_user_role() === 'Admin' && $crBranches) { ?>
    <form method="POST" action="registrations.php" class="row g-2 mt-1"><input type="hidden" name="csrf" value="<?= $crH($_SESSION['cr_csrf']); ?>"><input type="hidden" name="do" value="set"><input type="hidden" name="customer_id" value="<?= (int) $id; ?>"><input type="hidden" name="back" value="edit.php?id=<?= (int) $id; ?>">
        <div class="col-md-3"><select name="branch_id" class="form-select form-select-sm"><?php foreach ($crBranches as $bid => $b) { ?><option value="<?= (int) $bid; ?>" <?= (int) ($crRec['branch_id'] ?? $crRec['suggested_branch_id']) === (int) $bid ? 'selected' : ''; ?>><?= $crH($b['name']); ?></option><?php } ?></select></div>
        <div class="col-md-2"><input type="date" name="date" class="form-control form-control-sm" value="<?= $crH(substr((string) $crRec['registered_at'], 0, 10)); ?>"></div>
        <div class="col-md-5"><input name="reason" class="form-control form-control-sm" placeholder="Reason / source of the information (required)" required></div>
        <div class="col-md-2"><button name="mode" value="<?= $crRec['status'] === 'review' ? 'confirm' : 'correct'; ?>" class="btn btn-sm btn-outline-primary w-100" onclick="return confirm('Change the permanent original registration record?');"><?= $crRec['status'] === 'review' ? 'Confirm' : 'Correct'; ?></button></div>
    </form><?php } ?>
    <?php if (current_user_role() === 'Admin') { // NEW (Task 2): who registered the customer (Admin, with a reason; logged). Editing the customer never changes it.
        $crStaff = mysqli_fetch_all(mysqli_query($conn, "SELECT id, names FROM users WHERE role IN ('Admin', 'Manager', 'Employee') ORDER BY is_active DESC, names"), MYSQLI_ASSOC); ?>
    <form method="POST" action="registrations.php" class="row g-2 mt-1"><input type="hidden" name="csrf" value="<?= $crH($_SESSION['cr_csrf']); ?>"><input type="hidden" name="do" value="set_staff"><input type="hidden" name="customer_id" value="<?= (int) $id; ?>"><input type="hidden" name="back" value="edit.php?id=<?= (int) $id; ?>">
        <div class="col-md-5"><select name="staff_id" class="form-select form-select-sm" required><option value="">Registered by…</option><?php foreach ($crStaff as $u) { ?><option value="<?= (int) $u['id']; ?>" <?= (int) $crRec['registered_by'] === (int) $u['id'] ? 'selected' : ''; ?>><?= $crH($u['names']); ?></option><?php } ?></select></div>
        <div class="col-md-5"><input name="reason" class="form-control form-control-sm" placeholder="Reason / source (required)" required></div>
        <div class="col-md-2"><button class="btn btn-sm btn-outline-primary w-100" onclick="return confirm('Change who registered this customer?');">Set</button></div>
    </form><?php } ?>
</div></div>
<?php } ?>


<?php include '../../includes/footer.php'; ?>