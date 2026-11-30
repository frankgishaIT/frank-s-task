<?php
/**
 * NEW FILE: modules/access/owner.php — Roles & Permissions → BUSINESS OWNER.
 * The owner (Joe H. Patrick) completes their own leave requests and other administrative actions without anyone
 * approving them; their actions are still recorded in the audit trails. Everyone else keeps the normal approvals.
 */
require '_common.php';
require_once '../../includes/owner_helpers.php';
owner_ensure($conn);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['own_csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) { header('Location: owner.php?error=' . urlencode('The page had expired.')); exit; }
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['owner'] ?? [])))));
    $valid = $ids ? array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Admin' AND id IN (" . implode(',', $ids) . ')'), MYSQLI_ASSOC), 'id')) : [];
    $before = owner_ids($conn);
    mysqli_query($conn, 'DELETE FROM rm_owners');
    $now = date('Y-m-d H:i:s');
    foreach ($valid as $id) { $s = mysqli_prepare($conn, 'INSERT INTO rm_owners (user_id, set_by, set_at) VALUES (?, ?, ?)'); mysqli_stmt_bind_param($s, 'iis', $id, $me, $now); mysqli_stmt_execute($s); }
    $names = function ($ids) use ($conn) { return $ids ? implode(', ', array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT names FROM users WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')'), MYSQLI_ASSOC), 'names')) : 'none (automatic: Joe H. Patrick)'; };
    try { access_log($conn, $me, null, null, 'Business owner', 'Business owner changed: ' . $names($before) . ' → ' . $names($valid)); } catch (Throwable $e) { error_log('owner log: ' . $e->getMessage()); }
    header('Location: owner.php?success=' . urlencode('Saved. Business owner: ' . $names($valid) . '.')); exit;
}
$_SESSION['own_csrf'] = $_SESSION['own_csrf'] ?? bin2hex(random_bytes(16));
$admins = mysqli_fetch_all(mysqli_query($conn, "SELECT id, names FROM users WHERE is_active = 1 AND role = 'Admin' ORDER BY names"), MYSQLI_ASSOC);
$set = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT user_id FROM rm_owners'), MYSQLI_ASSOC), 'user_id'));
$cur = owner_ids($conn);
include '../../includes/header.php'; include '../../includes/sidebar.php';
?>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . $e($_GET[$k]) . '</div>'; } } ?>
<h2 class="mb-1">Roles &amp; Permissions</h2>
<p class="text-muted small">The business owner does not need anyone to approve the actions they initiate. Everyone else keeps the normal approvals.</p>
<?php access_tabs('owner.php'); ?>
<div class="card border-0 shadow-sm" style="max-width:720px"><div class="card-body">
    <div class="fw-semibold mb-1">Business owner</div>
    <div class="small text-muted mb-2">Current owner: <b><?= $e($cur ? implode(', ', array_column(array_filter($admins, function ($a) use ($cur) { return in_array((int) $a['id'], $cur, true); }), 'names')) : 'nobody found'); ?></b><?= $set ? '' : ' (automatic: the Administrator account named Joe H. Patrick)'; ?>.</div>
    <ul class="small mb-3">
        <li>Their own <b>leave requests</b> are recorded as approved at once (no manager or HR step).</li>
        <li>Actions they propose that normally need a second person (Tasker incentives, recoveries from Taskers…) can be completed by them.</li>
        <li>Everything stays in the audit trails, marked "<?= $e(OWNER_NOTE); ?>".</li>
    </ul>
    <form method="post"><input type="hidden" name="csrf" value="<?= $e($_SESSION['own_csrf']); ?>">
        <?php foreach ($admins as $a) { ?><label class="d-block small"><input type="checkbox" name="owner[]" value="<?= (int) $a['id']; ?>" <?= in_array((int) $a['id'], $set ?: $cur, true) ? 'checked' : ''; ?>> <?= $e($a['names']); ?></label><?php } ?>
        <div class="small text-muted mt-1">Only Administrator accounts can be the owner.</div>
        <button class="btn btn-primary btn-sm mt-2">Save</button></form>
</div></div>
<?php include '../../includes/footer.php'; ?>