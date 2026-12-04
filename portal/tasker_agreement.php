<?php
/**
 * NEW FILE: portal/tasker_agreement.php — the RM Tasker reads and accepts the Partnership Agreement (Task 3.1).
 * Acceptance: signed-in RM Tasker, the exact text shown (SHA-256 checked), consent ticked, full name typed, and a one-time
 * code sent by SMS to the Tasker's phone. Recorded with date, time, IP address and browser. PDF available afterwards.
 */
require_once __DIR__ . '/../includes/portal_helpers.php';
require_once __DIR__ . '/../includes/portal_layout.php';
$conn = portal_boot();
require_once __DIR__ . '/../includes/dl_portal.php';
require_once __DIR__ . '/../includes/dl_agreements.php';
$t = dlp_require($conn);
$pid = (int) $t['id'];
dla_ensure($conn); dla_sweep($conn);
$e = 'portal_e';
$all = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM dl_agreements WHERE party_id = $pid AND status <> 'Cancelled' ORDER BY id DESC"), MYSQLI_ASSOC);
if (isset($_GET['pdf'])) {
    foreach ($all as $a) { if ((int) $a['id'] === (int) $_GET['pdf']) { dla_pdf($conn, $a, false); } }
    http_response_code(404); exit('Agreement not found.');
}
$pending = null; foreach ($all as $a) { if ($a['status'] === 'Awaiting Acceptance') { $pending = $a; break; } }
$err = ''; $codeSent = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pending) {
    try {
        if (!portal_csrf_ok()) { throw new RuntimeException('The page expired. Please try again.'); }
        if ((int) ($_POST['id'] ?? 0) !== (int) $pending['id'] || !hash_equals($pending['sha256'], (string) ($_POST['sha'] ?? ''))) { throw new RuntimeException('The agreement changed since you opened it. Please read it again.'); }
        if (($_POST['do'] ?? '') === 'code') {
            dla_send_code($conn, $t, 'agreement');
            dl_audit($conn, 'agreement', (int) $pending['id'], 'code_sent', $pending['number'] . ' · acceptance code sent to ' . $t['phone'], null, 'tasker', $pid);
            $codeSent = true;
        } else {
            if (empty($_POST['consent'])) { throw new RuntimeException('Tick the box to confirm that you agree.'); }
            $nm = (string) ($_POST['name'] ?? '');
            if (mb_strlen(trim($nm)) < 4 || strpos(trim($nm), ' ') === false) { $codeSent = true; throw new RuntimeException('Type your full name (first and last name).'); }
            if (!dla_check_code($conn, $pid, 'agreement', (string) ($_POST['code'] ?? ''))) { $codeSent = true; dl_audit($conn, 'agreement', (int) $pending['id'], 'wrong_code', $pending['number'], null, 'tasker', $pid); throw new RuntimeException('The code is wrong or has expired. Ask for a new code.'); }
            [$ok, $m] = dla_accept($conn, (int) $pending['id'], $t, $nm, (string) $_POST['sha']);
            if (!$ok) { throw new RuntimeException($m); }
            header('Location: tasker_agreement.php?success=' . urlencode($m)); exit;
        }
    } catch (RuntimeException $ex) { $err = $ex->getMessage(); }
}
dlp_header('My partnership agreement', $t);
portal_alerts();
?>
<a href="tasker.php" class="small">← My Tasks</a>
<h1 class="mb-2 mt-2">RM Tasker Partnership Agreement</h1>
<?php if ($err) { ?><div class="alert alert-danger small"><?= $e($err); ?></div><?php } ?>
<?php if ($codeSent && !$err) { ?><div class="alert alert-info small">We sent a 6-digit code to <?= $e($t['phone']); ?>. It is valid for <?= DLA_OTP_MINUTES; ?> minutes.</div><?php } ?>
<?php if ($pending) { ?>
<div class="card mb-3"><div class="card-body">
    <div class="small text-muted mb-2"><?= $e($pending['number']); ?> · version <?= (int) $pending['version']; ?> · valid <?= $e(date('d M Y', strtotime((string) $pending['valid_from']))); ?> – <?= $e(date('d M Y', strtotime((string) $pending['valid_until']))); ?> · <a href="?pdf=<?= (int) $pending['id']; ?>" target="_blank">open as PDF</a></div>
    <iframe srcdoc="<?= $e($pending['html']); ?>" style="width:100%;height:60vh;border:1px solid #E4E7EF;border-radius:8px;background:#fff" title="Agreement"></iframe>
</div></div>
<div class="card mb-3"><div class="card-body">
    <h2>Accept the agreement</h2>
    <p class="small mb-2">Your acceptance is your full name with a one-time code sent by SMS to <b><?= $e($t['phone']); ?></b>. We record the date and time, your device's IP address and browser, and the fingerprint of the exact text above.</p>
    <?php if (!$codeSent) { ?>
    <form method="post"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $pending['id']; ?>"><input type="hidden" name="sha" value="<?= $e($pending['sha256']); ?>"><input type="hidden" name="do" value="code">
        <button class="btn btn-outline-primary btn-sm">Send me the code</button></form>
    <?php } else { ?>
    <form method="post"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $pending['id']; ?>"><input type="hidden" name="sha" value="<?= $e($pending['sha256']); ?>"><input type="hidden" name="do" value="accept">
        <label class="small d-block mb-2"><input type="checkbox" name="consent" value="1" required> <?= $e(DLA_CONSENT); ?></label>
        <label class="small">Full name *</label><input name="name" class="form-control form-control-sm mb-2" required value="<?= $e($_POST['name'] ?? ''); ?>">
        <label class="small">Code received by SMS *</label><input name="code" class="form-control form-control-sm mb-2" inputmode="numeric" maxlength="6" required autocomplete="one-time-code">
        <button class="btn btn-success btn-sm">Accept the agreement</button> <span class="small text-muted ms-2">No code? Wait a minute, then <a href="tasker_agreement.php">ask again</a>.</span></form>
    <?php } ?>
</div></div>
<?php } ?>
<div class="card"><div class="card-body"><h2>My agreements</h2>
<?php foreach ($all as $a) { if ($a['status'] === 'Awaiting Acceptance') { continue; } ?>
    <div class="small border-top py-1"><?= $e($a['number']); ?> v<?= (int) $a['version']; ?> · <b><?= $e($a['status']); ?></b> · <?= $e(date('d M Y', strtotime((string) $a['valid_from']))); ?> – <?= $e(date('d M Y', strtotime((string) $a['valid_until']))); ?><?= $a['accepted_at'] ? ' · accepted ' . $e(date('d M Y', strtotime($a['accepted_at']))) : ''; ?> · <a href="?pdf=<?= (int) $a['id']; ?>" target="_blank">PDF</a></div>
<?php } ?>
<?php if (!array_filter($all, function ($a) { return $a['status'] !== 'Awaiting Acceptance'; })) { ?><div class="small text-muted">No accepted agreement yet.</div><?php } ?>
</div></div>
<?php portal_footer(); ?>