<?php
require '../../config/db.php';
$pageSearchScope = 'employees'; // tells the topbar search what module we're in
require_role(['Admin']);
require '../../includes/pagination.php';
include '../../includes/header.php';
include '../../includes/sidebar.php';

define('PER_PAGE', pagination_per_page(10)); // CHANGED: rows per page chosen in the list (10 / 20 / 50 / 100)
$currentPage = get_current_page();
require_once __DIR__ . '/../../includes/branch_helpers.php'; // NEW (Multi-branch): lists follow the branch selected in the top bar
$usScope = ' WHERE ' . br_user_scope_sql($conn, 'users.id');
$totalRows = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT COUNT(*) AS c FROM users' . $usScope))['c'];
$totalPages = max(1, (int) ceil($totalRows / PER_PAGE));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * PER_PAGE;
?>

<?php if (isset($_GET['success'])) { ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="rm-btn-close" data-bs-dismiss="alert"></button>
</div>
<?php } ?>

<?php
$query = "
SELECT users.*, departments.name AS department_name
FROM users
LEFT JOIN departments ON users.department_id = departments.id" . $usScope . "
ORDER BY users.id ASC
LIMIT " . PER_PAGE . " OFFSET " . $offset;
$result = mysqli_query($conn, $query);
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Employees Management</h2>
    <div class="d-flex gap-2">
        <?php if (in_array(current_user_role(), ['Admin', 'Manager'], true)) { ?>
            <!-- NEW (Task 2): Employees Dashboard (charts and Best Employee of the Month) -->
            <a href="analytics.php" class="btn btn-outline-primary"><i class="bi bi-bar-chart-line"></i> Employees Dashboard</a>
        <?php } ?>
        <?php require_once __DIR__ . '/../../includes/login_security.php'; ls_ensure($conn); $lsBlocked = []; try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT subject_id FROM auth_lock WHERE who = 'staff' AND locked_at IS NOT NULL")) as $lb) { $lsBlocked[(int) $lb[0]] = true; } } catch (Throwable $e) { } /* NEW (spec 23) */ ?>
        <a href="security.php" class="btn btn-outline-secondary"><i class="bi bi-shield-lock"></i> Sign-in security<?= $lsBlocked ? ' <span class="badge bg-danger">' . count($lsBlocked) . ' blocked</span>' : ''; ?></a>
        <a href="create.php" class="rm-btn rm-btn-primary">+ Add Employee</a>
    </div>
</div>

<div class="card border-0 shadow-sm">
<div class="card-body p-0">
<!-- Live-search wires up against this container: it caches this exact markup
     on page load and swaps it out for filtered results as you type in the
     topbar search box, restoring it when the box is cleared. -->
<div id="pageResultsContainer">
<div style="overflow-x:auto;">
<table class="table table-bordered table-hover bg-white mb-0">
<tr>
    <th>ID</th>
    <th>Full Name</th>
    <th>Email</th>
    <th>Role</th>
    <th>Department</th>
    <th>Status</th>
    <th>Created At</th>
    <th>Action</th>
</tr>
<?php if (mysqli_num_rows($result) === 0) { ?>
<tr>
    <td colspan="8" class="text-center text-muted py-4">No employees yet.</td>
</tr><?php } ?>
<?php while ($row = mysqli_fetch_assoc($result)) { ?>
<tr>
    <td><?= (int) $row['id']; ?></td>
    <td><?= htmlspecialchars($row['names'], ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?= htmlspecialchars($row['email'], ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?= htmlspecialchars(ucfirst($row['role']), ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?= htmlspecialchars($row['department_name'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
    <td>
        <?php if (isset($lsBlocked[(int) $row['id']])) { ?>
            <a href="security.php" class="badge bg-danger text-decoration-none" title="Blocked after repeated wrong passwords: restore it in Sign-in security">Blocked</a>
        <?php } elseif ($row['is_active']) { ?>
            <span class="badge bg-success">Active</span>
        <?php } else { ?>
            <span class="badge bg-danger">Inactive</span>
        <?php } ?>
    </td>
    <td><?= htmlspecialchars(date('d M Y', strtotime($row['created_at'])), ENT_QUOTES, 'UTF-8'); ?></td>
    <td class="text-nowrap">
        <a href="view.php?id=<?= (int) $row['id']; ?>" class="rm-btn rm-btn-info rm-btn-sm">View</a>
        <a href="edit.php?id=<?= (int) $row['id']; ?>" class="rm-btn rm-btn-warning rm-btn-sm">Edit</a>
        <form method="POST" action="toggle_status.php" class="d-inline" onsubmit="return confirm('<?= $row['is_active'] ? 'Deactivate this employee? Their history is kept but they will no longer be able to log in.' : 'Reactivate this employee? They will be able to log in again.'; ?>')">
            <input type="hidden" name="id" value="<?= (int) $row['id']; ?>">
            <button type="submit" class="rm-btn <?= $row['is_active'] ? 'rm-btn-secondary' : 'rm-btn-success'; ?> rm-btn-sm"><?= $row['is_active'] ? 'Deactivate' : 'Reactivate'; ?></button>
        </form>
        <form method="POST" action="delete_permanent.php" class="d-inline" onsubmit="return confirm('Permanently delete this employee? This cannot be undone. It only works if they have no attendance, tasks, sales, payroll, or leave history.')">
            <input type="hidden" name="id" value="<?= (int) $row['id']; ?>">
            <button type="submit" class="rm-btn rm-btn-danger rm-btn-sm">Delete</button>
        </form>
    </td>
</tr>
<?php } ?>
</table>
</div>
</div>
<div id="pageResultsPagination">
<?php render_pagination($currentPage, $totalPages); ?>
</div>
</div>
</div>
<script>
setTimeout(function () {
    let alert = document.querySelector('.alert');
    if (alert) { alert.remove(); }
}, 3000);
</script>
<?php include '../../includes/footer.php'; ?>