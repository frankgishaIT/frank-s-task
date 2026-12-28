<?php
/**
 * NEW FILE: portal/login_verify.php — second step of the customer sign-in (spec 23, Task 4A/4D).
 * The customer gave the right password; the portal opens only after the 6-digit code. The code goes by email
 * (by SMS when the customer has no email). After 3 email codes that did not arrive, the customer can ask for it by SMS.
 */
require_once __DIR__ . '/../includes/portal_helpers.php';
require_once __DIR__ . '/../includes/portal_layout.php';
require_once __DIR__ . '/../includes/login_security.php';
$conn = portal_boot();
if (portal_customer($conn)) { header('Location: index.php'); exit; }
$p = ls_pending('customer', 'login');
if (!$p) { header('Location: login.php?error=' . urlencode('The sign-in took too long. Please sign in again.')); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    if (!portal_csrf_ok()) { $error = 'Your session expired. Please try again.'; }
    elseif ($do === 'cancel') { ls_pending_clear(); header('Location: login.php'); exit; }
    elseif ($do === 'resend' || $do === 'sms') { [$ok, $why] = ls_send($conn, $do === 'sms' || !filter_var($p['email'], FILTER_VALIDATE_EMAIL) ? 'sms' : 'email'); $info = $ok ? 'A new code was sent.' : $why; }
    elseif ($do === 'verify') {
        $res = ls_code_check($conn, 'customer', (int) $p['id'], 'login', (string) ($_POST['code'] ?? ''));
        $a = portal_account($conn, (int) $p['id']);
        if ($res === 'ok' && $a && $a['status'] === 'active') {
            ls_pending_clear();
            session_regenerate_id(true);
            unset($_SESSION['portal_tasker_id']);
            $_SESSION['portal_customer_id'] = (int) $p['id'];
            mysqli_query($conn, 'UPDATE portal_accounts SET last_login_at = NOW() WHERE customer_id = ' . (int) $p['id']);
            portal_log($conn, (int) $p['id'], 'login', 'with a one-time code');
            ls_event($conn, 'customer', (int) $p['id'], 'signed_in', '');
            header('Location: index.php'); exit;
        }
        if ($res === 'ok') { ls_pending_clear(); header('Location: login.php'); exit; }
        ls_event($conn, 'customer', (int) $p['id'], 'wrong_code', $res);
        $error = ['wrong' => 'This code is not right. Check the latest message and try again.', 'expired' => 'This code has expired. Ask for a new code.', 'locked' => 'Too many wrong codes. Ask for a new code.', 'none' => 'Ask for a new code.'][$res] ?? 'Try again.';
    }
    $p = ls_pending('customer', 'login') ?? $p;
}
$byEmail = $p['channel'] !== 'sms';
portal_header('Verify your sign-in');
?>
<div class="d-flex align-items-center justify-content-center" style="min-height:calc(100vh - 260px);">
<div class="card w-100" style="max-width:440px;"><div class="card-body p-4">
    <div class="text-center mb-3">
        <div class="mx-auto mb-2 d-flex align-items-center justify-content-center rounded-circle" style="width:52px; height:52px; background:#EEF3FF;"><i class="bi bi-<?= $byEmail ? 'envelope-check' : 'phone'; ?>" style="font-size:1.4rem; color:#1E2FE0;"></i></div>
        <h1 class="mb-1" style="font-size:1.35rem;">Enter your code</h1>
        <div class="text-muted small">We sent a 6-digit code <?= $byEmail ? 'to' : 'by SMS to'; ?> <b><?= portal_e($p['dest'] ?: ($byEmail ? ls_mask_email($p['email']) : ls_mask_phone($p['phone']))); ?></b>.</div>
    </div>
    <?php if (isset($error)) { ?><div class="alert alert-danger small py-2"><?= portal_e($error); ?></div><?php } elseif (!empty($info)) { ?><div class="alert alert-success small py-2"><?= portal_e($info); ?></div><?php } ?>
    <form method="POST" autocomplete="off"><?= portal_csrf_field(); ?>
        <input name="code" class="form-control form-control-lg text-center fw-bold mb-3" style="letter-spacing:.45em;" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" placeholder="••••••" required autofocus>
        <button class="btn btn-primary w-100" name="do" value="verify">Verify and sign in</button>
    </form>
    <form method="POST" class="d-flex flex-wrap justify-content-between gap-2 mt-3 small"><?= portal_csrf_field(); ?>
        <button class="btn btn-link btn-sm p-0" name="do" value="resend" formnovalidate>Send a new code<?= $byEmail ? ' by email' : ''; ?></button>
        <button class="btn btn-link btn-sm p-0 text-muted" name="do" value="cancel" formnovalidate>Cancel</button>
        <?php if ($byEmail && ls_sms_allowed($conn, $p)) { ?><div class="w-100 border rounded p-2" style="border-style:dashed !important;">Still no email? <button class="btn btn-link btn-sm p-0 align-baseline" name="do" value="sms" formnovalidate>I did not receive it — send the code by SMS to <?= portal_e(ls_mask_phone($p['phone'])); ?></button></div>
        <?php } elseif ($byEmail && $p['emails'] >= 1) { ?><div class="w-100 text-muted">Check your spam folder. After <?= (int) ls_setting($conn, 'sms_after'); ?> emails you can ask for the code by SMS.</div><?php } ?>
    </form>
</div></div>
</div>
<?php portal_footer();