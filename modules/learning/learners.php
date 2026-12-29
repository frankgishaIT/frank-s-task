<?php
/**
 * NEW FILE: modules/learning/learners.php — ONLINE LEARNER RECORD (spec 24 §9.3, batch 72).
 * One place for staff to see a learner's relationship with RM Learning Centre: access bought or given (and its invoice),
 * progress per course, examinations, activities, certificates, tutoring and what is still owed.
 *   ?q=…              find a customer (name, phone, Customer ID)
 *   ?c=ID&l=LEARNER   the record of the account holder (l=0) or of one of their children
 * learning.view to open; online certificates: issue when the requirements are met, revoke or reissue (learning.academic).
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_journey.php';
lcs_require($conn, 'view');
lc9_ensure($conn);
$self = 'learners.php'; $e = 'lc2_e';
$num = function ($v) { return rtrim(rtrim(number_format((float) $v, 1), '0'), '.'); };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $c = (int) ($_POST['c'] ?? 0); $l = (int) ($_POST['l'] ?? 0); $back = $self . '?c=' . $c . '&l=' . $l;
    if (!lcs_csrf_ok()) { lcs_go($back, 'error', 'The form expired.'); }
    if (!lcs_can($conn, 'academic')) { lcs_go($back, 'error', 'Only academic staff manage certificates.'); }
    try {
        $do = (string) ($_POST['do'] ?? '');
        if ($do === 'issue') { $ct = lc9_issue($conn, $c, $l, (int) $_POST['course'], null, $LC2_ME); lcs_go($back, 'success', 'Certificate ' . $ct['number'] . ' issued.'); }
        $ct = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_certificates WHERE id = ' . (int) $_POST['cert'] . " AND customer_id = $c AND learner_id = $l AND source = 'online'"));
        if (!$ct) { throw new RuntimeException('Certificate not found.'); }
        if ($do === 'revoke') { lc_revoke_certificate($conn, $ct, (string) ($_POST['reason'] ?? '')); lcs_go($back, 'success', 'Certificate ' . $ct['number'] . ' revoked.'); }
        if ($do === 'reissue') {
            if ($ct['status'] === 'Replaced') { throw new RuntimeException('Already replaced.'); }
            $why = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 300); if (mb_strlen($why) < 5) { throw new RuntimeException('Give the reason (e.g. name corrected).'); }
            if ($ct['status'] === 'Valid') { mysqli_query($conn, "UPDATE lc_certificates SET reason = '" . mysqli_real_escape_string($conn, $why) . "' WHERE id = " . (int) $ct['id']); }
            $n = lc9_issue($conn, $c, $l, (int) $ct['course_id'], $ct, $LC2_ME); lcs_go($back, 'success', 'New certificate ' . $n['number'] . ' issued; ' . $ct['number'] . ' is now Replaced.');
        }
    } catch (RuntimeException $ex) { lcs_go($back, 'error', $ex->getMessage()); }
    lcs_go($back, 'error', 'Unknown action.');
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'learners.php');
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60); $c = (int) ($_GET['c'] ?? 0); ?>
<form class="d-flex gap-1 mb-2"><input name="q" value="<?= $e($q); ?>" class="form-control form-control-sm" style="max-width:320px" placeholder="Customer name, phone or Customer ID" aria-label="Find a learner"><button class="btn btn-outline-primary btn-sm">Find</button></form>
<?php
if ($q !== '' && !$c) {
    $x = mysqli_real_escape_string($conn, addcslashes($q, '%_')); $idq = (int) preg_replace('/\D/', '', $q);
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT id, name, phone FROM customers WHERE name LIKE '%$x%' OR phone LIKE '%$x%'" . ($idq ? " OR id = $idq" : '') . ' ORDER BY name LIMIT 30'), MYSQLI_ASSOC); ?>
<div class="list-group mb-2 small"><?php foreach ($rows as $r) { $n = (int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM lc_entitlements WHERE customer_id = ' . (int) $r['id']))[0]; ?><a href="?c=<?= (int) $r['id']; ?>" class="list-group-item list-group-item-action d-flex justify-content-between"><span><?= $e($r['name']); ?> · <?= $e($r['phone']); ?> · <?= $e(lc_customer_id_label($conn, (int) $r['id'])); ?></span><span class="text-muted"><?= $n ? $n . ' online access(es)' : ''; ?></span></a><?php } if (!$rows) { echo '<div class="list-group-item text-muted">No customer found.</div>'; } ?></div>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }
if (!$c) { ?><div class="small text-muted">Find a customer to see their online learning: access and invoices, progress, examinations, activities, certificates and tutoring.</div><?php include __DIR__ . '/../../includes/footer.php'; exit; }
$cu = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, name, phone FROM customers WHERE id = $c")); if (!$cu) { echo '<div class="alert alert-light">Not found.</div>'; include __DIR__ . '/../../includes/footer.php'; exit; }
$kids = mysqli_fetch_all(mysqli_query($conn, "SELECT id, first_name, last_name, status FROM lc_learners WHERE guardian_customer_id = $c AND status <> 'removed' ORDER BY first_name"), MYSQLI_ASSOC);
$l = (int) ($_GET['l'] ?? 0); if ($l && !in_array($l, array_map('intval', array_column($kids, 'id')), true)) { $l = 0; }
$rec = lc9_record($conn, $c, $l); ?>
<h5 class="mb-1"><?= $e($cu['name']); ?> <span class="text-muted small"><?= $e($cu['phone']); ?> · <?= $e(lc_customer_id_label($conn, $c)); ?></span></h5>
<?php if ($kids) { ?><div class="d-flex flex-wrap gap-1 mb-2 small"><a href="?c=<?= $c; ?>&amp;l=0" class="btn btn-sm <?= $l ? 'btn-outline-secondary' : 'btn-secondary'; ?>">Account holder</a><?php foreach ($kids as $k) { ?><a href="?c=<?= $c; ?>&amp;l=<?= (int) $k['id']; ?>" class="btn btn-sm <?= $l === (int) $k['id'] ? 'btn-secondary' : 'btn-outline-secondary'; ?>">Child: <?= $e($k['first_name']); ?></a><?php } ?></div><?php } ?>
<div class="row g-2"><div class="col-lg-7">
<div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Courses and progress</h6><?php foreach ($rec['courses'] as $cid2 => $co) { $chk = lc9_cert_check($conn, $c, $l, $cid2); ?>
    <div class="border-bottom py-1"><div class="d-flex justify-content-between"><b><?= $e($co['title']); ?></b><span><?= $co['pg']['done']; ?>/<?= $co['pg']['lessons']; ?> lessons · <?= $co['pg']['pct']; ?>%<?= $co['pg']['last'] ? ' · last ' . date('d M Y', strtotime($co['pg']['last']['last_at'])) : ''; ?></span></div>
    <div class="text-muted"><?= $chk['have'] ? 'Certificate ' . $e($chk['have']['number']) : ($chk['offered'] ? 'Certificate: ' . implode(' · ', array_map(function ($s) use ($e) { return ($s[1] ? '✓ ' : '✗ ') . $e($s[0]); }, $chk['steps'])) : 'No certificate in this access'); ?></div>
    <?php if ($chk['revoked']) { ?><div style="color:#8A3305">A certificate of this course was revoked: it is not issued again automatically.</div><?php } ?>
    <?php if (($chk['eligible'] || ($chk['revoked'] && $chk['met'])) && lcs_can($conn, 'academic')) { ?><form method="post" class="mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="issue"><input type="hidden" name="c" value="<?= $c; ?>"><input type="hidden" name="l" value="<?= $l; ?>"><input type="hidden" name="course" value="<?= $cid2; ?>"><button class="btn btn-primary btn-sm py-0">Issue the certificate</button></form><?php } ?></div>
<?php } if (!$rec['courses']) { echo '<div class="text-muted">No online course open now.</div>'; } ?></div></div>
<div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Examinations</h6><?php foreach ($rec['exams'] as $a) { ?><div class="d-flex justify-content-between border-bottom py-1"><span><a href="exam_marking.php?attempt=<?= (int) $a['id']; ?>"><?= $e($a['ptitle']); ?></a> · <?= date('d M Y', strtotime($a['started_at'])); ?></span><span><?= $e($a['status']); ?><?= $a['score'] !== null ? ' · ' . $num($a['pct']) . '%' . ($a['status'] === 'marked' ? ((int) $a['passed'] ? ' ✓' : ' ✗') : '') : ''; ?></span></div><?php } if (!$rec['exams']) { echo '<div class="text-muted">None.</div>'; } ?></div></div>
<div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Activities (latest <?= min(30, count($rec['attempts'])); ?>)</h6><?php foreach (array_slice($rec['attempts'], 0, 30) as $t) { ?><div class="d-flex justify-content-between border-bottom py-1"><span><?= $e($t['atitle']); ?> · <?= date('d M Y', strtotime($t['created_at'])); ?></span><span><?= $e($t['status']); ?><?= $t['score'] !== null ? ' · ' . $num($t['score']) . '/' . $num($t['max_score']) : ''; ?><?= $t['passed'] !== null ? ((int) $t['passed'] ? ' ✓' : ' ✗') : ''; ?></span></div><?php } if (!$rec['attempts']) { echo '<div class="text-muted">None.</div>'; } ?></div></div>
</div><div class="col-lg-5">
<div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Access</h6><?php foreach ($rec['entitlements'] as $en) { ?><div class="border-bottom py-1"><b><?= $e($en['pname']); ?></b> · <?= $e($en['status']); ?> · <?= $e($en['source']); ?><?= $en['sale_id'] ? ' · <a href="../sales/invoice.php?id=' . (int) $en['sale_id'] . '">RM' . str_pad((string) $en['sale_id'], 6, '0', STR_PAD_LEFT) . '</a>' : ''; ?><?= $en['ends_at'] ? '<div class="text-muted">until ' . date('d M Y', strtotime($en['ends_at'])) . '</div>' : ''; ?></div><?php } if (!$rec['entitlements']) { echo '<div class="text-muted">None.</div>'; } ?>
    <?php if ($rec['owed'] > 0.5) { ?><div class="mt-1" style="color:#8A3305">Still to pay on these invoices: <b><?= lc3_money($rec['owed']); ?></b></div><?php } ?></div></div>
<div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Certificates</h6><?php foreach ($rec['certificates'] as $ct) { ?><div class="border-bottom py-1"><b><?= $e($ct['number']); ?></b> · <?= $e($ct['course_title']); ?> · <?= $e($ct['status']); ?><?= $ct['source'] === 'online' ? '' : ' (classroom)'; ?><?= $ct['grade'] ? ' · ' . $e($ct['grade']) : ''; ?>
    <?php if ($ct['source'] === 'online' && $ct['status'] === 'Valid' && lcs_can($conn, 'academic')) { ?><form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="c" value="<?= $c; ?>"><input type="hidden" name="l" value="<?= $l; ?>"><input type="hidden" name="cert" value="<?= (int) $ct['id']; ?>"><input name="reason" class="form-control form-control-sm" placeholder="Reason" required><button name="do" value="reissue" class="btn btn-outline-primary btn-sm py-0">Reissue</button><button name="do" value="revoke" class="btn btn-outline-danger btn-sm py-0" onclick="return confirm('Revoke this certificate?')">Revoke</button></form><?php } ?></div><?php } if (!$rec['certificates']) { echo '<div class="text-muted">None.</div>'; } ?></div></div>
<div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Tutoring</h6><?php foreach ($rec['tutoring'] as $r) { ?><div class="border-bottom py-1"><a href="tutoring.php?id=<?= (int) $r['id']; ?>"><?= $e('TU' . str_pad((string) $r['id'], 5, '0', STR_PAD_LEFT) . ' · ' . $r['subject']); ?></a> · <?= $e($r['status']); ?><?= $r['scheduled_at'] ? ' · ' . date('d M Y H:i', strtotime($r['scheduled_at'])) : ''; ?></div><?php } if (!$rec['tutoring']) { echo '<div class="text-muted">None.</div>'; } ?></div></div>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>