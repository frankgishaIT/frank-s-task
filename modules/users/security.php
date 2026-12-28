<?php
/**
 * NEW FILE: modules/users/security.php — SIGN-IN SECURITY (spec 23, Task 4 A–D). Administrators only.
 *   - Blocked staff accounts (after repeated wrong passwords): review and restore access.
 *   - Rules: one-time code for staff and for customers (on / off), wrong passwords before blocking (3–10),
 *     minutes a code is valid, email codes before the SMS option is offered.
 *   - The latest sign-in security events (wrong passwords, codes sent, blocks, restores, resets) of staff and customers.
 */
require '../../config/db.php';
require_role(['Admin']);
require_once __DIR__ . '/../../includes/login_security.php';
ls_ensure($conn);
$me = (int) current_user_id();
if (empty($_SESSION['ls_admin_csrf'])) { $_SESSION['ls_admin_csrf'] = bin2hex(random_bytes(16)); }
$e = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); };
$go = function (string $t, string $m) { header('Location: security.php?' . $t . '=' . urlencode($m)); exit; };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['ls_admin_csrf'], (string) ($_POST['csrf'] ?? ''))) { $go('error', 'The page had expired. Please try again.'); }
    $do = (string) ($_POST['do'] ?? '');
    if ($do === 'restore') {
        $uid = (int) ($_POST['user_id'] ?? 0); $why = trim((string) ($_POST['note'] ?? ''));
        if (mb_strlen($why) < 3) { $go('error', 'Write what you checked before restoring the account (kept in the history).'); }
        if (ls_unlock($conn, 'staff', $uid, $me)) { ls_event($conn, 'staff', $uid, 'restore_note', mb_substr($why, 0, 250), $me); $go('success', 'Access restored. The employee was told by email.'); }
        $go('error', 'This account is not blocked.');
    }
    if ($do === 'settings') {
        $old = []; foreach (array_keys(LS_DEFAULTS) as $k) { $old[$k] = ls_setting($conn, $k); }
        $new = ['otp_staff' => !empty($_POST['otp_staff']) ? '1' : '0', 'otp_customer' => !empty($_POST['otp_customer']) ? '1' : '0',
                'max_fails' => (string) max(3, min(10, (int) ($_POST['max_fails'] ?? 3))), 'otp_minutes' => (string) max(3, min(30, (int) ($_POST['otp_minutes'] ?? 10))),
                'reset_minutes' => (string) max(5, min(60, (int) ($_POST['reset_minutes'] ?? 15))), 'sms_after' => (string) max(1, min(5, (int) ($_POST['sms_after'] ?? 3)))];
        foreach ($new as $k => $v) { ls_setting_set($conn, $k, $v); }
        $chg = []; foreach ($new as $k => $v) { if ((string) $old[$k] !== $v) { $chg[] = $k . ': ' . $old[$k] . ' → ' . $v; } }
        if ($chg) { ls_event($conn, 'staff', null, 'settings', implode('; ', $chg), $me); }
        $go('success', $chg ? 'Sign-in rules saved.' : 'Nothing changed.');
    }
    $go('error', 'Unknown action.');
}
$blocked = mysqli_fetch_all(mysqli_query($conn, "SELECT l.*, u.names, u.email, u.role FROM auth_lock l JOIN users u ON u.id = l.subject_id WHERE l.who = 'staff' AND l.locked_at IS NOT NULL ORDER BY l.locked_at DESC"), MYSQLI_ASSOC);
$f = ['who' => in_array($_GET['who'] ?? '', ['staff', 'customer'], true) ? $_GET['who'] : '', 'event' => preg_replace('/[^a-z_]/', '', (string) ($_GET['event'] ?? ''))];
$where = '1 = 1' . ($f['who'] ? " AND e.who = '" . $f['who'] . "'" : '') . ($f['event'] ? " AND e.event = '" . $f['event'] . "'" : '');
$events = mysqli_fetch_all(mysqli_query($conn, "SELECT e.*, u.names staff_name, c.name customer_name, a.names actor FROM auth_events e LEFT JOIN users u ON e.who = 'staff' AND u.id = e.subject_id LEFT JOIN customers c ON e.who = 'customer' AND c.id = e.subject_id LEFT JOIN users a ON a.id = e.actor_id WHERE $where ORDER BY e.id DESC LIMIT 150"), MYSQLI_ASSOC);
$since = date('Y-m-d H:i:s', strtotime('-30 days'));
$count = function (string $ev) use ($conn, $since) { return (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM auth_events WHERE event = '$ev' AND created_at >= '$since'"))[0]; };
$labels = ['wrong_password' => 'Wrong password', 'blocked' => 'Blocked', 'blocked_attempt' => 'Tried while blocked', 'restored' => 'Restored', 'restore_note' => 'Restore note', 'code_sent' => 'Code sent', 'code_not_sent' => 'Code NOT sent',
           'wrong_code' => 'Wrong code', 'signed_in' => 'Signed in', 'reset_requested' => 'Reset asked', 'reset_refused' => 'Reset refused (blocked)', 'password_reset' => 'Password changed', 'settings' => 'Rules changed'];
$S = []; foreach (array_keys(LS_DEFAULTS) as $k) { $S[$k] = ls_setting($conn, $k); }
include '../../includes/header.php';
include '../../includes/sidebar.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <div><h3 class="mb-0">Sign-in security</h3><div class="small text-muted">Codes after the password, blocked accounts and the sign-in history of staff and customers.</div></div>
    <a href="index.php" class="btn btn-outline-secondary btn-sm">Employees</a>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { ?><div class="alert alert-<?= $c; ?> py-2 small"><?= $e($_GET[$k]); ?></div><?php } } ?>
<div class="row g-2 mb-3">
    <?php foreach ([['Blocked now', count($blocked)], ['Wrong passwords (30 days)', $count('wrong_password')], ['Blocks (30 days)', $count('blocked')], ['Codes sent (30 days)', $count('code_sent')], ['Codes not sent (30 days)', $count('code_not_sent')], ['Password resets (30 days)', $count('password_reset')]] as [$l, $v]) { ?>
    <div class="col-6 col-md-4 col-xl-2"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-muted"><?= $e($l); ?></div><div class="fs-5 fw-bold <?= $l === 'Blocked now' && $v ? 'text-danger' : ''; ?>"><?= (int) $v; ?></div></div></div></div>
    <?php } ?>
</div>
<div class="row g-3">
<div class="col-xl-7">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-1">Blocked staff accounts</h6>
        <div class="small text-muted mb-2">Blocked after <?= (int) $S['max_fails']; ?> wrong passwords in a row. Check with the person (and the history below) before restoring access; they are told by email.</div>
        <?php foreach ($blocked as $b) { ?>
        <div class="border rounded p-2 mb-2 small d-flex flex-wrap justify-content-between gap-2 align-items-center">
            <div><b><?= $e($b['names']); ?></b> · <?= $e($b['email']); ?> · <?= $e($b['role']); ?><div class="text-muted">Blocked <?= date('d M Y H:i', strtotime($b['locked_at'])); ?><?= $b['lock_ip'] ? ' from ' . $e($b['lock_ip']) : ''; ?> · <?= (int) $b['fails']; ?> wrong passwords</div></div>
            <form method="post" class="d-flex gap-1"><input type="hidden" name="csrf" value="<?= $e($_SESSION['ls_admin_csrf']); ?>"><input type="hidden" name="user_id" value="<?= (int) $b['subject_id']; ?>">
                <input name="note" class="form-control form-control-sm" style="width:220px" placeholder="What you checked (e.g. called the person)" required><button name="do" value="restore" class="btn btn-success btn-sm">Restore access</button></form>
        </div>
        <?php } if (!$blocked) { ?><div class="small text-muted">No account is blocked.</div><?php } ?>
    </div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><div class="d-flex flex-wrap justify-content-between gap-2 mb-1"><h6 class="mb-0">History</h6>
        <form class="d-flex gap-1 small"><select name="who" class="form-select form-select-sm"><option value="">Staff and customers</option><option value="staff" <?= $f['who'] === 'staff' ? 'selected' : ''; ?>>Staff</option><option value="customer" <?= $f['who'] === 'customer' ? 'selected' : ''; ?>>Customers</option></select>
            <select name="event" class="form-select form-select-sm"><option value="">All events</option><?php foreach ($labels as $k => $l) { ?><option value="<?= $k; ?>" <?= $f['event'] === $k ? 'selected' : ''; ?>><?= $e($l); ?></option><?php } ?></select><button class="btn btn-outline-primary btn-sm">Filter</button></form></div>
        <div class="table-responsive" style="max-height:460px"><table class="table table-sm small mb-0"><thead><tr><th>When</th><th>Who</th><th>Event</th><th>Details</th><th>From</th></tr></thead><tbody>
        <?php foreach ($events as $ev) { ?><tr class="<?= in_array($ev['event'], ['blocked', 'blocked_attempt', 'code_not_sent'], true) ? 'table-danger' : ''; ?>">
            <td class="text-nowrap"><?= date('d M H:i', strtotime($ev['created_at'])); ?></td>
            <td><?= $ev['subject_id'] ? $e($ev['who'] === 'staff' ? ($ev['staff_name'] ?? '#' . $ev['subject_id']) : (($ev['customer_name'] ?? 'Customer') . ' (customer)')) : '—'; ?></td>
            <td class="text-nowrap"><?= $e($labels[$ev['event']] ?? $ev['event']); ?></td><td><?= $e($ev['detail']); ?><?= $ev['actor'] ? ' <span class="text-muted">· by ' . $e($ev['actor']) . '</span>' : ''; ?></td><td class="text-muted"><?= $e($ev['ip']); ?></td></tr><?php } ?>
        <?php if (!$events) { ?><tr><td colspan="5" class="text-muted">Nothing recorded yet.</td></tr><?php } ?></tbody></table></div>
    </div></div>
</div>
<div class="col-xl-5">
    <form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body small"><input type="hidden" name="csrf" value="<?= $e($_SESSION['ls_admin_csrf']); ?>"><input type="hidden" name="do" value="settings">
        <h6 class="mb-2">Rules</h6>
        <div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" name="otp_staff" value="1" id="o1" <?= $S['otp_staff'] === '1' ? 'checked' : ''; ?>><label class="form-check-label" for="o1">Staff enter a code after the password (MY MOTIVE)</label></div>
        <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="otp_customer" value="1" id="o2" <?= $S['otp_customer'] === '1' ? 'checked' : ''; ?>><label class="form-check-label" for="o2">Customers enter a code after the password (Customer Portal)</label></div>
        <div class="row g-2">
            <div class="col-6"><label class="form-label mb-0">Wrong passwords before blocking</label><input type="number" name="max_fails" min="3" max="10" class="form-control form-control-sm" value="<?= (int) $S['max_fails']; ?>"></div>
            <div class="col-6"><label class="form-label mb-0">Email codes before the SMS option</label><input type="number" name="sms_after" min="1" max="5" class="form-control form-control-sm" value="<?= (int) $S['sms_after']; ?>"></div>
            <div class="col-6"><label class="form-label mb-0">Sign-in code valid (minutes)</label><input type="number" name="otp_minutes" min="3" max="30" class="form-control form-control-sm" value="<?= (int) $S['otp_minutes']; ?>"></div>
            <div class="col-6"><label class="form-label mb-0">Reset code valid (minutes)</label><input type="number" name="reset_minutes" min="5" max="60" class="form-control form-control-sm" value="<?= (int) $S['reset_minutes']; ?>"></div>
        </div>
        <div class="text-muted mt-2">Codes are sent by email. The SMS option appears only after the number of email codes above, or at once when the email could not be sent or a customer has no email. Customer account activation keeps using SMS. The email wording is edited in Communication &gt; Email Management, the SMS wording in SMS Management.</div>
        <button class="btn btn-primary btn-sm mt-2">Save the rules</button>
    </div></form>
</div>
</div>
<?php include '../../includes/footer.php'; ?>