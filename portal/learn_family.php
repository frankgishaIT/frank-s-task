<?php
/**
 * NEW FILE: portal/learn_family.php — MY CHILDREN (spec 24 §9.1, batch 64).
 * A parent / guardian adds child profiles (under 18; no separate account), follows each child's courses, time and
 * marks, pauses a child, sets a daily time limit, switches submissions on or off, buys for a child ("learning as"),
 * and hands the device over in child mode. Leaving child mode needs the guardian's portal password.
 *   ?as=ID   learn / buy as that child (0 = me)          ?exit=1  leave child mode (password)
 */
require __DIR__ . '/learn_common.php';
// ---- leaving child mode (the only thing a child may do here)
if (!empty($_GET['exit']) || ($LC_CHILD_MODE && ($_POST['do'] ?? '') === 'exit')) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'exit') {
        if (!portal_csrf_ok()) { lc3p_go('learn_family.php?exit=1', 'error', 'The page expired. Please try again.'); }
        $h = (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT password_hash FROM portal_accounts WHERE customer_id = $cid"))[0] ?? '');
        if ($h === '' || !password_verify((string) ($_POST['password'] ?? ''), $h)) {
            portal_log($conn, $cid, 'child_mode_exit_failed', 'Learner ' . $LID);
            $fails = (int) ($_SESSION['lc_exit_fails'] ?? 0) + 1; $_SESSION['lc_exit_fails'] = $fails;
            if ($fails >= 5) { session_destroy(); header('Location: login.php'); exit; }
            lc3p_go('learn_family.php?exit=1', 'error', 'Wrong password.');
        }
        unset($_SESSION['lc_child_mode'], $_SESSION['lc_exit_fails']); $_SESSION['lc_learner'] = 0;
        portal_log($conn, $cid, 'child_mode_exit', 'Learner ' . $LID);
        lc3p_go('learn_family.php', 'success', 'Welcome back.');
    }
    if (!$LC_CHILD_MODE) { header('Location: learn_family.php'); exit; }
    portal_header('Back to the parent account', $me); portal_alerts(); ?>
    <div class="card mx-auto" style="max-width:420px"><div class="card-body small"><h1 class="h6 fw-bold">Back to the parent account</h1><div class="text-muted mb-2">The parent or guardian types the Customer Portal password.</div>
        <form method="post"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="exit"><input type="password" name="password" class="form-control form-control-sm mb-2" autocomplete="current-password" placeholder="Password" required aria-label="Password">
            <button class="btn btn-sm btn-primary">Continue</button> <a href="learn.php" class="btn btn-sm btn-outline-secondary">Stay in <?= portal_e($LC_CHILD['first_name']); ?>'s learning</a></form></div></div>
    <?php portal_footer(); exit;
}
if ($LC_CHILD_MODE) { header('Location: learn.php'); exit; }
if (isset($_GET['as'])) {
    $as = (int) $_GET['as']; $k = $as ? lc4_child($conn, $cid, $as) : null;
    $_SESSION['lc_learner'] = $k ? (int) $k['id'] : 0;
    lc3p_go('learn.php', 'success', $k ? 'Now learning / choosing courses for ' . $k['first_name'] . '.' : 'Now learning as yourself.');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!portal_csrf_ok()) { lc3p_go('learn_family.php', 'error', 'The page expired. Please try again.'); }
    $do = (string) ($_POST['do'] ?? ''); $kid = (int) ($_POST['child'] ?? 0); $k = $kid ? lc4_child($conn, $cid, $kid) : null;
    if ($kid && !$k) { lc3p_go('learn_family.php', 'error', 'Child profile not found.'); }
    try {
        if ($do === 'save') {
            if (empty($_POST['consent']) && !$k) { throw new RuntimeException('Confirm that you are the parent / legal guardian (or have their consent).'); }
            $id = lc4_child_save($conn, $cid, $_POST, $k ? (int) $k['id'] : null);
            portal_log($conn, $cid, $k ? 'child_profile_changed' : 'child_profile_added', 'Learner ' . $id);
            lc3p_go('learn_family.php#c' . $id, 'success', $k ? 'Saved.' : 'Child profile added. Choose "Learning as" to find courses for the child.');
        }
        if ($do === 'rules' && $k) {
            $min = (int) ($_POST['daily_minutes'] ?? 0); $min = $min > 0 ? max(10, min(600, $min)) : null; $sub = !empty($_POST['may_submit']) ? 1 : 0; $st = ($_POST['status'] ?? '') === 'paused' ? 'paused' : 'active'; $now = lc2_now();
            $s = mysqli_prepare($conn, 'UPDATE lc_learners SET daily_minutes = ?, may_submit = ?, status = ?, updated_at = ? WHERE id = ? AND guardian_customer_id = ?'); mysqli_stmt_bind_param($s, 'iissii', $min, $sub, $st, $now, $kid, $cid); mysqli_stmt_execute($s);
            portal_log($conn, $cid, 'child_rules', 'Learner ' . $kid . ': ' . $st . ', ' . ($min ?: 'no') . ' min/day, submit ' . $sub);
            lc3p_go('learn_family.php#c' . $kid, 'success', 'Saved.');
        }
        if ($do === 'remove' && $k) {
            if ((int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_entitlements WHERE customer_id = $cid AND learner_id = $kid AND status IN ('pending', 'active')"))[0] > 0 && empty($_POST['sure'])) { throw new RuntimeException('This child still has open or waiting access. Tick "I understand" to remove the profile anyway.'); }
            mysqli_query($conn, "UPDATE lc_learners SET status = 'removed', updated_at = '" . lc2_now() . "' WHERE id = $kid AND guardian_customer_id = $cid");
            portal_log($conn, $cid, 'child_profile_removed', 'Learner ' . $kid);
            lc3p_go('learn_family.php', 'success', 'Profile removed. Learning records are kept by RISE MOTIVE as required.');
        }
        if ($do === 'child_mode' && $k) {
            if ($k['status'] !== 'active') { throw new RuntimeException('Resume this child\'s learning first.'); }
            if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM portal_accounts WHERE customer_id = $cid AND password_hash IS NOT NULL AND password_hash <> ''"))) { throw new RuntimeException('Set a portal password first (child mode is closed with it).'); }
            $_SESSION['lc_learner'] = $kid; $_SESSION['lc_child_mode'] = 1;
            portal_log($conn, $cid, 'child_mode_start', 'Learner ' . $kid);
            lc3p_go('learn.php', 'success', 'Hello ' . $k['first_name'] . '!');
        }
    } catch (RuntimeException $e) { lc3p_go('learn_family.php' . ($kid ? '#c' . $kid : ''), 'error', $e->getMessage()); }
}
$kids = lc4_children($conn, $cid);
$levels = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM lc_levels WHERE is_active = 1 ORDER BY sort, id'), MYSQLI_ASSOC);
$edit = isset($_GET['edit']) ? lc4_child($conn, $cid, (int) $_GET['edit']) : null;
$E = $edit ?: ['id' => 0, 'first_name' => '', 'last_name' => '', 'birth_date' => '', 'relationship' => 'parent', 'school' => '', 'level_id' => null];
portal_header('My children', $me);
portal_alerts();
?>
<h1 class="h4 fw-bold mb-2">RM Learning Centre</h1>
<?php lc3p_tabs('learn_family.php'); ?>
<div class="small text-muted mb-2">Children under 18 learn inside your account: you choose and pay for their courses and follow their progress. Only you (and RISE MOTIVE staff who need it) can see a child's profile.</div>
<div class="row g-3">
<div class="col-lg-8">
<?php foreach ($kids as $k) { $kid = (int) $k['id']; $rep = lc4_learner_report($conn, $cid, $kid); $today = (int) round(lc4_today_seconds($conn, $cid, $kid) / 60);
    $waitM = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_activity_attempts WHERE customer_id = $cid AND learner_id = $kid AND status = 'submitted'"))[0];
    $marks = mysqli_fetch_all(mysqli_query($conn, "SELECT a.score, a.max_score, a.feedback, a.marked_at, t.title FROM lc_activity_attempts a JOIN lc_activities t ON t.id = a.activity_id WHERE a.customer_id = $cid AND a.learner_id = $kid AND a.status = 'marked' ORDER BY a.marked_at DESC LIMIT 3"), MYSQLI_ASSOC); ?>
<div class="card mb-3" id="c<?= $kid; ?>"><div class="card-body small">
    <div class="d-flex flex-wrap justify-content-between gap-2"><div><span class="fw-bold" style="font-size:1rem"><?= portal_e(trim($k['first_name'] . ' ' . $k['last_name'])); ?></span> <span class="text-muted"><?= lc4_age($k['birth_date']); ?> years<?= $k['school'] ? ' · ' . portal_e($k['school']) : ''; ?></span>
        <?= $k['status'] === 'paused' ? ' <span class="badge" style="background:#FFF0E6;color:#8A3305">paused</span>' : ''; ?></div>
        <div class="d-flex gap-1"><a href="learn_family.php?as=<?= $kid; ?>" class="btn btn-sm btn-outline-primary py-0">Find courses for <?= portal_e($k['first_name']); ?></a>
            <form method="post"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="child_mode"><input type="hidden" name="child" value="<?= $kid; ?>"><button class="btn btn-sm btn-primary py-0" title="Only <?= portal_e($k['first_name']); ?>'s lessons are shown until you type your password"><i class="bi bi-phone"></i> Hand over</button></form></div></div>
    <div class="text-muted mb-1">Today: <?= $today; ?> min<?= $k['daily_minutes'] ? ' of ' . (int) $k['daily_minutes'] : ''; ?> · waiting for marking: <?= $waitM; ?></div>
    <?php if ($rep) { ?><table class="table table-sm mb-1"><thead><tr><th>Course</th><th style="width:30%">Progress</th><th class="text-end">Time</th><th class="text-end">Marks</th></tr></thead><tbody>
        <?php foreach ($rep as $r) { ?><tr><td><?= portal_e($r['title']); ?><?= $r['open'] ? '' : ' <span class="text-muted">(access ended)</span>'; ?></td><td><?= lc3p_bar($r['pct']); ?><span class="text-muted"><?= $r['done']; ?>/<?= $r['lessons']; ?> lessons</span></td><td class="text-end"><?= $r['minutes']; ?> min</td><td class="text-end"><?= $r['score_pct'] !== null ? $r['score_pct'] . '%' : '—'; ?></td></tr><?php } ?></tbody></table>
    <?php } else { ?><div class="text-muted mb-1">No course yet.</div><?php } ?>
    <?php foreach ($marks as $m) { ?><div class="border-start ps-2 mb-1"><b><?= portal_e($m['title']); ?></b> · <?= (float) $m['score']; ?>/<?= (float) $m['max_score']; ?> · <span class="text-muted"><?= portal_e(mb_strimwidth((string) $m['feedback'], 0, 140, '…')); ?></span></div><?php } ?>
    <details class="mt-1"><summary>Rules and profile</summary>
        <form method="post" class="row g-1 align-items-end mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="rules"><input type="hidden" name="child" value="<?= $kid; ?>">
            <div class="col-sm-4"><label class="form-label mb-0">Learning</label><select name="status" class="form-select form-select-sm"><option value="active">Allowed</option><option value="paused" <?= $k['status'] === 'paused' ? 'selected' : ''; ?>>Paused</option></select></div>
            <div class="col-sm-4"><label class="form-label mb-0">Daily limit (minutes, empty = none)</label><input type="number" min="10" max="600" name="daily_minutes" value="<?= (int) $k['daily_minutes'] ?: ''; ?>" class="form-control form-control-sm"></div>
            <div class="col-sm-4"><label><input type="checkbox" name="may_submit" value="1" <?= (int) $k['may_submit'] ? 'checked' : ''; ?>> may submit activities</label></div>
            <div class="col-12"><button class="btn btn-sm btn-outline-primary py-0">Save rules</button> <a href="learn_family.php?edit=<?= $kid; ?>#form" class="btn btn-sm btn-link py-0">Edit profile</a></div></form>
        <form method="post" class="mt-2" onsubmit="return confirm('Remove this child profile?')"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="remove"><input type="hidden" name="child" value="<?= $kid; ?>"><label class="me-2"><input type="checkbox" name="sure" value="1"> I understand</label><button class="btn btn-sm btn-link text-danger p-0">Remove profile</button></form>
    </details>
</div></div>
<?php } ?>
<?php if (!$kids) { ?><div class="card mb-3"><div class="card-body small text-muted">No child profile yet. Add your child on the right to choose courses for them and follow their learning.</div></div><?php } ?>
</div>
<div class="col-lg-4"><form method="post" class="card" id="form"><div class="card-body small"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="save"><input type="hidden" name="child" value="<?= (int) $E['id']; ?>">
    <h2 class="h6 fw-bold"><?= $E['id'] ? 'Edit ' . portal_e($E['first_name']) : 'Add a child'; ?></h2>
    <div class="row g-1">
        <div class="col-6"><input name="first_name" class="form-control form-control-sm" maxlength="80" value="<?= portal_e($E['first_name']); ?>" placeholder="First name" required aria-label="First name"></div>
        <div class="col-6"><input name="last_name" class="form-control form-control-sm" maxlength="80" value="<?= portal_e($E['last_name']); ?>" placeholder="Last name" aria-label="Last name"></div>
        <div class="col-6"><label class="form-label mb-0">Date of birth</label><input type="date" name="birth_date" class="form-control form-control-sm" value="<?= portal_e($E['birth_date']); ?>" max="<?= date('Y-m-d'); ?>" required></div>
        <div class="col-6"><label class="form-label mb-0">You are the</label><select name="relationship" class="form-select form-select-sm"><?php foreach (LC4_RELATIONS as $k => $l) { ?><option value="<?= $k; ?>" <?= $E['relationship'] === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
        <div class="col-12"><input name="school" class="form-control form-control-sm" maxlength="150" value="<?= portal_e($E['school']); ?>" placeholder="School (optional)" aria-label="School"></div>
        <div class="col-12"><select name="level_id" class="form-select form-select-sm" aria-label="Level"><option value="">Level / class (optional)</option><?php foreach ($levels as $l) { ?><option value="<?= (int) $l['id']; ?>" <?= (int) $E['level_id'] === (int) $l['id'] ? 'selected' : ''; ?>><?= portal_e($l['name']); ?></option><?php } ?></select></div>
        <?php if (!$E['id']) { ?><div class="col-12"><label><input type="checkbox" name="consent" value="1" required> I am this child's parent / legal guardian, or act with their consent.</label></div><?php } ?>
    </div>
    <button class="btn btn-sm btn-primary mt-2"><?= $E['id'] ? 'Save' : 'Add child'; ?></button><?php if ($E['id']) { ?> <a href="learn_family.php" class="btn btn-sm btn-outline-secondary mt-2">Cancel</a><?php } ?>
</div></form></div>
</div>
<?php portal_footer();