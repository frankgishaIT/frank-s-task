<?php
/**
 * NEW FILE: portal/agreements.php — THE CUSTOMER'S SERVICE AGREEMENTS in the RM Customer Portal.
 * The customer reads the full agreement, accepts its terms or rejects it (with a reason), then signs electronically:
 * full name typed + a one-time code sent by SMS to the phone on their customer record. Recorded: who, when, IP address,
 * browser, the version and the SHA-256 fingerprint of the exact document signed. A copy of the signed agreement stays here.
 */
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/sa_helpers.php';
sa_ensure($conn);
try { sa_sweep($conn); } catch (Throwable $e) { error_log('sa_sweep: ' . $e->getMessage()); }
$err = ''; $msg = ''; $codeSent = false;
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$a = $id ? sa_get($conn, $id) : null;
if ($a && ((int) $a['customer_id'] !== $cid || (!in_array($a['status'], SA_PORTAL, true) && !$a['signed_version']))) { $a = null; }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a) {
    try {
        if (!portal_csrf_ok()) { throw new RuntimeException('Your session expired. Please try again.'); }
        $do = (string) ($_POST['do'] ?? '');
        if ((int) ($_POST['v'] ?? 0) !== (int) $a['version']) { throw new RuntimeException('The agreement was changed since you opened it. Please read the new version.'); }
        if ($do === 'accept') {
            if (empty($_POST['read'])) { throw new RuntimeException('Confirm that you have read the whole agreement.'); }
            [$ok, $m] = sa_customer_decide($conn, $id, $cid, 'accept');
        } elseif ($do === 'reject') {
            [$ok, $m] = sa_customer_decide($conn, $id, $cid, 'reject', (string) ($_POST['reason'] ?? ''));
        } elseif ($do === 'code') {
            if ($a['status'] !== 'Awaiting Electronic Signature') { throw new RuntimeException('Accept the terms first.'); }
            portal_send_otp($conn, $me, 'agreement_sign');
            sa_log($conn, $id, null, $cid, 'signing code sent', 'to ' . $me['phone']);
            [$ok, $m] = [true, 'We sent a 6-digit code to ' . $me['phone'] . '. It is valid for ' . PORTAL_OTP_MINUTES . ' minutes.']; $codeSent = true;
        } elseif ($do === 'sign') {
            if (empty($_POST['consent'])) { throw new RuntimeException('Tick the declaration to sign.'); }
            $nm = trim(preg_replace('/\s+/', ' ', (string) ($_POST['name'] ?? '')));
            if (mb_strlen($nm) < 4 || strpos($nm, ' ') === false) { throw new RuntimeException('Type your full name (first and last name) as your signature.'); } // checked before the code is used
            if (!portal_check_otp($conn, $cid, 'agreement_sign', (string) ($_POST['code'] ?? ''))) { sa_log($conn, $id, null, $cid, 'wrong signing code', ''); throw new RuntimeException('The code is wrong or has expired. Ask for a new code.'); }
            [$ok, $m] = sa_sign_electronic($conn, $id, $cid, (string) ($_POST['name'] ?? ''), (string) ($_POST['role'] ?? ''), (int) $_POST['v'], (string) $me['phone']);
        } else { throw new RuntimeException('Unknown action.'); }
        if (!$ok) { throw new RuntimeException($m); }
        if ($do !== 'code') { header('Location: agreements.php?id=' . $id . '&success=' . urlencode($m)); exit; }
        $msg = $m;
    } catch (RuntimeException $e) { $err = $e->getMessage(); $codeSent = ($_POST['do'] ?? '') === 'sign'; }
    $a = sa_get($conn, $id);
}
if ($a && in_array($a['status'], ['Awaiting Customer Review', 'Awaiting Electronic Signature'], true) && !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM sa_log WHERE agreement_id = $id AND action = 'opened by customer' AND details = 'Version " . (int) $a['version'] . "'"))) {
    sa_log($conn, $id, null, $cid, 'opened by customer', 'Version ' . (int) $a['version']);
}
$list = $a ? [] : sa_rows($conn, "SELECT a.*, p.product_name FROM sa_agreements a LEFT JOIN products p ON p.id = a.product_id WHERE a.customer_id = $cid AND (a.status IN ('" . implode("','", SA_PORTAL) . "') OR a.signed_version IS NOT NULL) ORDER BY a.id DESC");
portal_header('My Agreements', $me);
portal_alerts();
?>
<h1 class="p-title">My agreements</h1>
<?php if ($err) { ?><div class="alert alert-danger"><?= portal_e($err); ?></div><?php } ?>
<?php if ($msg) { ?><div class="alert alert-success"><?= portal_e($msg); ?></div><?php } ?>
<?php if (!$a) { ?>
<div class="card"><div class="card-body"><div class="table-responsive"><table class="table mb-0 align-middle">
  <tr><th>Agreement</th><th>Service</th><th>Status</th><th></th></tr>
  <?php if (!$list) { ?><tr><td colspan="4" class="text-muted">You have no agreement to review or sign.</td></tr><?php } ?>
  <?php foreach ($list as $r) { ?><tr><td class="fw-semibold"><?= portal_e($r['number']); ?></td><td><?= portal_e($r['product_name']); ?></td>
    <td><?= sa_pill(in_array($r['status'], SA_PORTAL, true) ? $r['status'] : 'Signed version ' . (int) $r['signed_version']); ?></td>
    <td><a class="btn btn-sm <?= in_array($r['status'], ['Awaiting Customer Review', 'Awaiting Electronic Signature'], true) ? 'btn-primary' : 'btn-outline-primary'; ?>" href="agreements.php?id=<?= (int) $r['id']; ?>"><?= in_array($r['status'], ['Awaiting Customer Review', 'Awaiting Electronic Signature'], true) ? 'Review & sign' : 'Open'; ?></a></td></tr><?php } ?>
</table></div></div></div>
<?php } else { $v = (int) $a['version']; $waiting = in_array($a['status'], ['Awaiting Customer Review', 'Awaiting Electronic Signature'], true);
    $showV = in_array($a['status'], SA_PORTAL, true) ? $v : (int) $a['signed_version']; ?>
<div class="mb-2"><a href="agreements.php" class="text-decoration-none"><i class="bi bi-arrow-left"></i> All agreements</a></div>
<div class="card mb-3"><div class="card-body">
  <div class="d-flex flex-wrap justify-content-between gap-2"><div><div class="fw-bold"><?= portal_e($a['number']); ?> · <?= portal_e($a['product_name']); ?></div>
    <div class="small text-muted">Version <?= $showV; ?><?= $waiting && $a['expires_at'] ? ' · please decide before ' . date('d M Y', strtotime($a['expires_at'])) : ''; ?></div></div>
    <div><?= sa_pill(in_array($a['status'], SA_PORTAL, true) ? $a['status'] : 'Signed version ' . (int) $a['signed_version']); ?></div></div>
  <?php if (!in_array($a['status'], SA_PORTAL, true) && $a['signed_version']) { ?><div class="small mt-2">A new version of this agreement is being prepared by RISE MOTIVE. The signed version <?= (int) $a['signed_version']; ?> below remains valid.</div><?php } ?>
</div></div>
<iframe src="agreement_file.php?id=<?= $id; ?>&v=<?= $showV; ?>&html=1" style="width:100%;height:720px;border:1px solid #E4E7EF;border-radius:10px;background:#fff"></iframe>
<div class="d-flex gap-2 my-2"><a class="btn btn-sm btn-outline-primary" href="agreement_file.php?id=<?= $id; ?>&v=<?= $showV; ?>" target="_blank"><i class="bi bi-file-earmark-pdf"></i> Open as PDF</a>
  <?php if ($a['signed_version']) { ?><a class="btn btn-sm btn-outline-success" href="agreement_file.php?id=<?= $id; ?>&v=<?= (int) $a['signed_version']; ?>&dl=1"><i class="bi bi-download"></i> Download the signed agreement</a><?php } ?></div>

<?php if ($a['status'] === 'Awaiting Customer Review') { ?>
<div class="card mb-3"><div class="card-body">
  <h2 class="h6 fw-bold">1. Review the agreement</h2>
  <form method="post" class="mb-3"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="v" value="<?= $v; ?>"><input type="hidden" name="do" value="accept">
    <label class="d-block small mb-2"><input type="checkbox" name="read" value="1" required class="form-check-input me-1">I have read the whole agreement (version <?= $v; ?>) and I accept its terms.</label>
    <button class="btn btn-primary btn-sm">Accept the terms and continue to signing</button></form>
  <?php $rejectForm = true; ?>
</div></div>
<?php } elseif ($a['status'] === 'Awaiting Electronic Signature') { ?>
<div class="card mb-3"><div class="card-body">
  <h2 class="h6 fw-bold">2. Sign electronically</h2>
  <p class="small mb-2">Your signature is your full name together with a one-time code sent by SMS to <b><?= portal_e($me['phone']); ?></b>, the phone on your customer record. We record the date and time, your device's IP address and browser, and the fingerprint of this exact version.</p>
  <?php if (!$codeSent) { ?>
  <form method="post"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="v" value="<?= $v; ?>"><input type="hidden" name="do" value="code">
    <button class="btn btn-outline-primary btn-sm">Send me the signing code</button></form>
  <?php } else { ?>
  <form method="post" style="max-width:520px"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="v" value="<?= $v; ?>"><input type="hidden" name="do" value="sign">
    <label class="small">Your full name *</label><input name="name" class="form-control form-control-sm mb-2" maxlength="150" required value="<?= portal_e($_POST['name'] ?? $me['name']); ?>">
    <label class="small">Signing on behalf of a company? Your capacity (optional)</label><input name="role" class="form-control form-control-sm mb-2" maxlength="150" placeholder="e.g. Director, ABC Ltd" value="<?= portal_e($_POST['role'] ?? ''); ?>">
    <label class="small">Code received by SMS *</label><input name="code" class="form-control form-control-sm mb-2" inputmode="numeric" maxlength="6" required autocomplete="one-time-code">
    <label class="d-block small mb-2"><input type="checkbox" name="consent" value="1" required class="form-check-input me-1"><?= portal_e(SA_CONSENT); ?></label>
    <button class="btn btn-success btn-sm">Sign the agreement</button> <span class="small text-muted ms-2">No code? Wait a minute, then <a href="agreements.php?id=<?= $id; ?>">ask again</a>.</span></form>
  <?php } ?>
  <?php $rejectForm = true; ?>
</div></div>
<?php } elseif ($a['status'] === 'Rejected') { ?><div class="alert alert-secondary small">You rejected this version. RISE MOTIVE will contact you; a revised version will appear here.</div>
<?php } elseif ($a['status'] === 'Expired') { ?><div class="alert alert-secondary small">The time to sign this version has passed. Please contact RISE MOTIVE if you still need the service.</div>
<?php } elseif (in_array($a['status'], SA_SIGNED, true)) { ?><div class="alert alert-success small"><?= $a['status'] === 'Signed Electronically' ? 'You signed this agreement electronically on ' : 'This agreement was signed on paper on '; ?><?= date('d M Y', strtotime($a['signed_at'])); ?>. The signature record is at the end of the document.</div><?php } ?>
<?php if (!empty($rejectForm)) { ?>
<details class="mb-3"><summary class="small text-danger">I do not agree with this agreement</summary>
  <form method="post" class="mt-2" style="max-width:520px"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="v" value="<?= $v; ?>"><input type="hidden" name="do" value="reject">
    <textarea name="reason" class="form-control form-control-sm mb-2" rows="3" maxlength="1000" required placeholder="What would you like RISE MOTIVE to change?"></textarea>
    <button class="btn btn-outline-danger btn-sm">Reject this version</button></form></details>
<?php } ?>
<?php } ?>
<?php portal_footer();