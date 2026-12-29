<?php
/**
 * NEW FILE: portal/learning.php — "RM Learning Centre" in the Customer Portal.
 * Tabs: Explore courses · My applications (with the details of one application) · My learning (Student ID = Customer ID).
 * A guest application made on the public website can be added here with its reference, only when its telephone number
 * is the customer's own number (no one can attach somebody else's application).
 */
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/lc_helpers.php';
require_once __DIR__ . '/../includes/lc_academic.php'; // NEW (stage 2)
require_once __DIR__ . '/../includes/lc_finance.php'; // NEW (stage 3)
require_once __DIR__ . '/../includes/lc_accommodation.php'; // NEW (stage 4)
require_once __DIR__ . '/../includes/lc_internship.php'; // NEW (stage 4)
require_once __DIR__ . '/../includes/evidence_store.php';
lc_ensure($conn);
lc_acad_ensure($conn);
lc_fin_ensure($conn);
lc_fin_sync($conn);
lc_acc_ensure($conn);
lc_int_ensure($conn);
$tab = in_array($_GET['tab'] ?? '', ['explore', 'apps', 'learning', 'internships'], true) ? $_GET['tab'] : 'apps';
$myKey = lc_phone_key((string) $me['phone']);
// NEW (batch 74): applications made with this customer's own telephone number join the account by themselves (the same
// rule as "add my application"), so an admitted applicant finds the admission letter here without asking.
if (strlen($myKey) === 9) {
    try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM lc_applications WHERE customer_id IS NULL AND phone_key = '" . mysqli_real_escape_string($conn, $myKey) . "' AND status <> 'Draft'"), MYSQLI_NUM) as [$xa]) { lc_link_customer($conn, (int) $xa, $cid, 'added automatically in the Customer Portal: telephone matched'); } } catch (Throwable $e) { error_log('portal app link: ' . $e->getMessage()); }
}
$go = function (string $q, string $k, string $m) { header('Location: learning.php?' . $q . '&' . $k . '=' . urlencode($m)); exit; };
$appRef = strtoupper(trim((string) ($_GET['app'] ?? $_POST['app'] ?? '')));
$mine = function (string $ref) use ($conn, $cid): ?array {
    $s = mysqli_prepare($conn, 'SELECT id FROM lc_applications WHERE ref = ? AND customer_id = ?'); mysqli_stmt_bind_param($s, 'si', $ref, $cid); mysqli_stmt_execute($s);
    $id = (int) (mysqli_fetch_row(mysqli_stmt_get_result($s))[0] ?? 0);
    return $id ? lc_application($conn, $id) : null;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    try {
        if (!portal_csrf_ok()) { throw new RuntimeException('Your session expired. Please try again.'); }
        if ($do === 'intern') {
            // NEW (stage 4): internship application from the portal (name and telephone from the customer record)
            $ip = lc_int_post($conn, (int) ($_POST['post'] ?? 0));
            if (!$ip || $ip['status'] !== 'Open') { throw new RuntimeException('This internship is closed.'); }
            if (empty($_POST['consent'])) { throw new RuntimeException('Please confirm your information.'); }
            $r = lc_int_submit($conn, $ip, $_POST, $_FILES['cv'] ?? null, $me, 'portal');
            $go('tab=internships', 'success', ($r['duplicate'] ? 'You already applied: ' : 'Application sent: ') . $r['ref'] . '.');
        }
        if ($do === 'claim') {
            if (!lc_rate_ok($conn, 'claim', 10, 15)) { throw new RuntimeException('Too many attempts. Please wait 15 minutes.'); }
            lc_rate_hit($conn, 'claim');
            $s = mysqli_prepare($conn, 'SELECT id, phone_key, customer_id FROM lc_applications WHERE ref = ?'); mysqli_stmt_bind_param($s, 's', $appRef); mysqli_stmt_execute($s);
            $a = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
            // Same message whether the reference exists or not (nothing is revealed about other people's applications).
            if (!$a || strlen($myKey) !== 9 || !hash_equals($a['phone_key'], $myKey) || ($a['customer_id'] && (int) $a['customer_id'] !== $cid)) {
                throw new RuntimeException('This reference could not be added. It must be an application made with your own telephone number (' . $me['phone'] . '). Otherwise please contact us.');
            }
            if (!$a['customer_id']) { lc_link_customer($conn, (int) $a['id'], $cid, 'added by the customer in the portal, telephone matched'); }
            $go('app=' . rawurlencode($appRef), 'success', 'The application was added to your account.');
        }
        $a = $mine($appRef);
        if (!$a) { throw new RuntimeException('Application not found.'); }
        $aid = (int) $a['id'];
        if ($do === 'accept' || $do === 'decline') {
            if ($a['status'] !== 'Accepted' || ($a['offer_status'] ?: 'Pending') !== 'Pending') { throw new RuntimeException('There is no admission offer waiting for your answer.'); }
            $resp = $do === 'accept' ? 'Accepted' : 'Declined';
            mysqli_query($conn, "UPDATE lc_applications SET offer_status = '$resp', updated_at = NOW() WHERE id = $aid");
            lc_log($conn, $aid, 'offer', null, 'Offer ' . strtolower($resp), 'The applicant ' . strtolower($resp) . ' the admission offer in the Customer Portal.', true);
            lc_audit($conn, 'offer_' . strtolower($resp), 'application', $aid, ['portal' => true], $cid);
            lc_notify_staff($conn, 'Offer ' . strtolower($resp) . ': ' . $a['ref'], $a['full_name'] . ' ' . strtolower($resp) . ' the offer for ' . $a['course_title'] . '.');
            $go('app=' . rawurlencode($a['ref']), 'success', $resp === 'Accepted' ? 'You accepted your offer. We will contact you to complete your registration.' : 'You declined the offer.');
        }
        if ($do === 'reply') {
            if (!in_array($a['status'], LC_APP_OPEN, true) || $a['registered_at']) { throw new RuntimeException('This application can no longer be changed here.'); }
            $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 2000); $n = 0; $files = $_FILES['files'] ?? null;
            if ($files && is_array($files['name'])) {
                foreach (array_keys($files['name']) as $i) {
                    if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || $n >= 5) { continue; }
                    $f = ['name' => $files['name'][$i], 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
                    if ($fref = evidence_save($conn, $f, null)) { $label = mb_substr(trim((string) ($_POST['label'] ?? '')) ?: 'Additional document', 0, 150); $on = mb_substr((string) $f['name'], 0, 255);
                        $d = mysqli_prepare($conn, 'INSERT INTO lc_application_docs (application_id, label, file_ref, original_name) VALUES (?, ?, ?, ?)');
                        mysqli_stmt_bind_param($d, 'isss', $aid, $label, $fref, $on); mysqli_stmt_execute($d); $n++; }
                }
            }
            if ($note === '' && !$n) { throw new RuntimeException('Please write a message or attach a document.'); }
            lc_log($conn, $aid, 'reply', null, null, 'Applicant replied' . ($n ? ' and sent ' . $n . ' document(s)' : '') . ($note !== '' ? ': ' . $note : '.'), true);
            lc_audit($conn, 'applicant_reply', 'application', $aid, ['files' => $n, 'portal' => true], $cid);
            lc_notify_staff($conn, 'Applicant replied: ' . $a['ref'], $a['full_name'] . ' answered in the Customer Portal' . ($n ? ' (' . $n . ' document(s))' : '') . '.');
            $go('app=' . rawurlencode($a['ref']), 'success', 'Your answer was sent to the admissions team.');
        }
        if ($do === 'withdraw') {
            if (!in_array($a['status'], LC_APP_OPEN, true) || $a['registered_at'] || empty($_POST['confirm'])) { throw new RuntimeException('Please tick the box to confirm the withdrawal.'); }
            mysqli_query($conn, "UPDATE lc_applications SET status = 'Withdrawn', updated_at = NOW() WHERE id = $aid");
            lc_log($conn, $aid, 'status', $a['status'], 'Withdrawn', 'Withdrawn by the applicant in the Customer Portal.', true);
            lc_audit($conn, 'application_withdraw', 'application', $aid, ['portal' => true], $cid);
            $go('app=' . rawurlencode($a['ref']), 'success', 'Your application was withdrawn.');
        }
    } catch (RuntimeException $e) { $go($do === 'intern' ? 'tab=internships' : ($appRef !== '' && $do !== 'claim' ? 'app=' . rawurlencode($appRef) : 'tab=apps'), 'error', $e->getMessage()); }
}

$sid = lc_customer_id_label($conn, $cid);
$isStudent = lc_is_student($conn, $cid);
portal_header('RM Learning Centre', $me);
portal_alerts();
$tabs = ['explore' => ['compass', 'Explore courses'], 'apps' => ['file-earmark-text', 'My applications'], 'learning' => ['mortarboard', 'My learning'], 'internships' => ['briefcase', 'Internships']];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h1 class="h4 fw-bold mb-0">RM Learning Centre</h1><div class="small text-muted">Your <?= $isStudent ? 'Student ID' : 'Customer ID'; ?>: <strong><?= portal_e($sid); ?></strong><?= $isStudent ? ' (same as your Customer ID)' : ''; ?></div></div>
    <a href="<?= portal_e(lc_public_base($conn)); ?>/" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary"><i class="bi bi-box-arrow-up-right"></i> Learning Centre website</a>
</div>
<ul class="nav nav-pills mb-3 small"><?php foreach ($tabs as $k => [$i, $l]) { ?><li class="nav-item"><a class="nav-link <?= $tab === $k && $appRef === '' ? 'active' : ''; ?>" href="learning.php?tab=<?= $k; ?>"><i class="bi bi-<?= $i; ?>"></i> <?= $l; ?></a></li><?php if ($k === 'learning' && is_file(__DIR__ . '/learn.php')) { ?><li class="nav-item"><a class="nav-link" href="learn.php"><i class="bi bi-play-btn"></i> Online courses</a></li><?php if (is_file(__DIR__ . '/learn_family.php')) { ?><li class="nav-item"><a class="nav-link" href="learn_family.php"><i class="bi bi-people"></i> My children</a></li><?php } } /* NEW (batch 63, 64) */ } ?></ul>
<?php
if ($appRef !== '' && ($a = $mine($appRef))) {
    $hist = lc_public_history($conn, (int) $a['id']);
    $req = null; foreach ($hist as $h) { if ($h['kind'] === 'request') { $req = $h; } }
    $docs = mysqli_fetch_all(mysqli_query($conn, 'SELECT label, original_name FROM lc_application_docs WHERE application_id = ' . (int) $a['id'] . ' ORDER BY id'), MYSQLI_ASSOC);
    $open = in_array($a['status'], LC_APP_OPEN, true) && !$a['registered_at'];
    ?>
    <div class="small mb-2"><a href="learning.php?tab=apps"><i class="bi bi-arrow-left"></i> My applications</a></div>
    <div class="card mb-3"><div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2"><div><div class="small text-muted">Application <?= portal_e($a['ref']); ?></div><div class="h5 fw-bold mb-1"><?= portal_e($a['course_title']); ?></div>
            <div class="small text-muted"><?= portal_e($a['intake_name'] ?? ''); ?> · <?= portal_e(lc_branch_name($conn, $a['branch_id'] ? (int) $a['branch_id'] : null)); ?><?= $a['mode'] ? ' · ' . portal_e($a['mode']) : ''; ?></div></div>
            <div><span class="badge bg-<?= $a['registered_at'] ? 'success' : 'primary'; ?>"><?= portal_e($a['registered_at'] ? 'Registered' : $a['status']); ?></span><?= $a['status'] === 'Accepted' ? ' <span class="badge bg-light text-dark border">Offer: ' . portal_e($a['offer_status'] ?: 'Pending') . '</span>' : ''; ?></div></div>
        <p class="small mt-2 mb-0"><?= $a['registered_at'] ? 'You are registered. Your Student ID is <strong>' . portal_e($sid) . '</strong>.' : portal_e(lc_status_help($a['status'], $a['offer_status'])); ?></p>
        <?php if ($a['status'] === 'Accepted' && ($a['offer_status'] ?: 'Pending') === 'Pending') { ?>
        <div class="border rounded p-2 mt-2 bg-light"><?php if ($a['offer_note']) { ?><div class="small mb-2" style="white-space:pre-line;"><?= portal_e($a['offer_note']); ?></div><?php } ?>
            <form method="POST" class="d-inline"><?= portal_csrf_field(); ?><input type="hidden" name="app" value="<?= portal_e($a['ref']); ?>"><input type="hidden" name="do" value="accept"><button class="btn btn-sm btn-success">Accept the offer</button></form>
            <form method="POST" class="d-inline" onsubmit="return confirm('Decline the admission offer?');"><?= portal_csrf_field(); ?><input type="hidden" name="app" value="<?= portal_e($a['ref']); ?>"><input type="hidden" name="do" value="decline"><button class="btn btn-sm btn-outline-danger">Decline</button></form></div>
        <?php } ?>
    </div></div>
    <?php /* NEW (stage 3): fees of this application and the admission letter */ $invs = array_filter(lc_invoices_for($conn, (int) $a['id']), function ($x) { return !$x['pending']; });
    if ($invs || $a['status'] === 'Accepted') { ?>
    <div class="card mb-3"><div class="card-body"><div class="d-flex justify-content-between"><div class="fw-bold small mb-1">Fees and documents</div><?php if ($a['status'] === 'Accepted') { ?><a class="small" href="view.php?doc=admission&app=<?= rawurlencode($a['ref']); ?>"><i class="bi bi-file-earmark-pdf"></i> Admission letter</a><?php } ?></div>
        <?php foreach ($invs as $iv) { ?><div class="small border-top py-1"><div class="d-flex justify-content-between"><a href="invoice.php?id=<?= (int) $iv['sale_id']; ?>"><?= portal_e($iv['number']); ?></a><span><?= portal_e($iv['cancelled'] ? 'Cancelled' : ($iv['balance'] <= 0.009 ? 'Paid' : 'Balance ' . lc_money($iv['balance']))); ?></span></div>
            <div class="text-muted"><?= lc_money($iv['total']); ?> · paid <?= lc_money($iv['paid']); ?><?= $iv['next'] && !$iv['cancelled'] ? ' · next: ' . lc_money($iv['next']['due']) . ' by ' . date('d M Y', strtotime($iv['next']['due_date'])) . ($iv['next']['state'] === 'Overdue' ? ' (overdue)' : '') : ''; ?></div></div><?php } ?>
        <?php if (!$invs) { ?><div class="small text-muted">No invoice yet.</div><?php } ?>
        <div class="small text-muted mt-1">Pay at RISE MOTIVE (cash, MoMo, bank) and keep your receipt. Paying a fee does not by itself mean admission.</div>
    </div></div>
    <?php } ?>
    <?php if ($open) { ?>
    <div class="card mb-3"><div class="card-body"><div class="fw-bold small mb-1"><?= $a['status'] === 'Additional Information Required' ? 'Information requested' : 'Send a message or a document'; ?></div>
        <?php if ($req && $a['status'] === 'Additional Information Required') { ?><div class="alert alert-warning small py-2"><?= portal_e($req['note']); ?></div><?php } ?>
        <form method="POST" enctype="multipart/form-data"><?= portal_csrf_field(); ?><input type="hidden" name="app" value="<?= portal_e($a['ref']); ?>"><input type="hidden" name="do" value="reply">
            <textarea name="note" class="form-control form-control-sm mb-2" rows="2" maxlength="2000" placeholder="Your message"></textarea>
            <div class="row g-2"><div class="col-md-5"><input name="label" class="form-control form-control-sm" maxlength="150" placeholder="What is the document?"></div><div class="col-md-5"><input type="file" name="files[]" multiple class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div><div class="col-md-2"><button class="btn btn-sm btn-primary w-100">Send</button></div></div></form>
    </div></div>
    <?php } ?>
    <div class="row g-3"><div class="col-md-7"><div class="card h-100"><div class="card-body"><div class="fw-bold small mb-2">History</div>
        <?php foreach (array_reverse($hist) as $h) { ?><div class="border-start border-3 ps-2 mb-2 small"><div class="text-muted"><?= date('d M Y H:i', strtotime($h['created_at'])); ?></div><?= $h['to_status'] ? '<strong>' . portal_e($h['to_status']) . '</strong>' : ''; ?><?= $h['note'] ? '<div>' . portal_e($h['note']) . '</div>' : ''; ?></div><?php } ?></div></div></div>
        <div class="col-md-5"><div class="card h-100"><div class="card-body"><div class="fw-bold small mb-2">Documents</div><?php foreach ($docs as $d) { ?><div class="small"><i class="bi bi-paperclip"></i> <?= portal_e($d['label']); ?></div><?php } ?><?= $docs ? '' : '<div class="small text-muted">None.</div>'; ?></div></div></div></div>
    <?php if ($open) { ?><details class="mt-3"><summary class="small text-muted">Withdraw this application</summary><form method="POST" class="mt-2"><?= portal_csrf_field(); ?><input type="hidden" name="app" value="<?= portal_e($a['ref']); ?>"><input type="hidden" name="do" value="withdraw">
        <div class="form-check"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="wd"><label class="form-check-label small" for="wd">I want to withdraw this application.</label></div><button class="btn btn-sm btn-outline-danger mt-1">Withdraw</button></form></details><?php } ?>
<?php } elseif ($tab === 'explore') {
    $courses = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_courses WHERE status IN ('" . implode("','", LC_PUBLIC_VISIBLE) . "') ORDER BY (status = 'Applications Open') DESC, title"), MYSQLI_ASSOC);
    ?>
    <div class="row g-3"><?php foreach ($courses as $c) { $av = lc_availability($conn, $c); $ok = lc_course_accepting($conn, $c)[0]; ?>
        <div class="col-md-6 col-xl-4"><div class="card h-100"><div class="card-body d-flex flex-column">
            <div class="d-flex justify-content-between gap-2"><span class="small text-muted"><?= portal_e($c['category']); ?> · <?= portal_e($c['code']); ?></span><span class="badge bg-<?= $av[1]; ?>"><?= portal_e($av[0]); ?></span></div>
            <div class="fw-bold mt-1"><?= portal_e($c['title']); ?></div><div class="small text-muted mb-2"><?= portal_e(mb_strimwidth((string) $c['summary'], 0, 130, '…')); ?></div>
            <div class="small mb-2"><?= $c['duration_value'] ? (int) $c['duration_value'] . ' ' . portal_e($c['duration_unit']) . ' · ' : ''; ?><?= portal_e(str_replace(',', ', ', (string) $c['modes'])); ?><?= $c['fees_public'] && (float) $c['course_fee'] > 0 ? ' · ' . lc_money($c['course_fee']) : ''; ?></div>
            <div class="mt-auto d-flex gap-2"><a class="btn btn-sm btn-light border" target="_blank" rel="noopener" href="<?= portal_e(lc_course_url($conn, $c, 'portal')); ?>">Details</a><?php if ($ok) { ?><a class="btn btn-sm btn-primary" href="learning_apply.php?course=<?= portal_e(strtolower($c['code'])); ?>">Apply</a><?php } ?></div>
        </div></div></div><?php } ?>
        <?php if (!$courses) { ?><div class="col-12 text-muted small">No course is published yet.</div><?php } ?></div>
<?php } elseif ($tab === 'internships') {
    // NEW (stage 4): internships open to this customer, and their internship applications
    $stu = $isStudent;
    $posts = array_filter(mysqli_fetch_all(mysqli_query($conn, "SELECT p.*, d.name department FROM lc_int_posts p LEFT JOIN departments d ON d.id = p.department_id WHERE p.status = 'Open' ORDER BY p.id DESC"), MYSQLI_ASSOC),
        function ($p) use ($stu) { return $p['open_to'] === 'both' || ($p['open_to'] === 'students') === $stu; });
    $mine = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, p.title FROM lc_int_apps a JOIN lc_int_posts p ON p.id = a.post_id WHERE a.customer_id = $cid ORDER BY a.id DESC"), MYSQLI_ASSOC);
    $sel = null; foreach ($posts as $p) { if ((int) $p['id'] === (int) ($_GET['post'] ?? 0)) { $sel = $p; } }
    ?>
    <?php if ($mine) { ?><div class="card mb-3"><div class="card-body p-0"><table class="table table-sm align-middle mb-0 small"><thead><tr><th class="ps-3">Reference</th><th>Internship</th><th>Period</th><th>Status</th><th></th></tr></thead><tbody>
        <?php foreach ($mine as $m) { ?><tr><td class="ps-3 font-monospace"><?= portal_e($m['ref']); ?></td><td><?= portal_e($m['title']); ?></td><td><?= $m['start_date'] ? date('d M Y', strtotime($m['start_date'])) . ' – ' . ($m['end_date'] ? date('d M Y', strtotime($m['end_date'])) : '') : '—'; ?></td>
            <td><span class="badge bg-primary"><?= portal_e($m['status']); ?></span></td><td class="text-end pe-3"><?php if ($m['status'] === 'Completed' && $m['completion_approved_at']) { ?><a href="learning_doc.php?type=internship&id=<?= (int) $m['id']; ?>" target="_blank">Completion letter</a><?php } ?></td></tr><?php } ?>
    </tbody></table></div></div><?php } ?>
    <?php if ($sel) { [$ok, $why] = lc_int_post_open($conn, $sel); ?>
    <div class="card mb-3"><div class="card-body"><div class="small"><a href="learning.php?tab=internships">All internships</a></div><div class="fw-bold mt-1"><?= portal_e($sel['title']); ?></div>
        <div class="small text-muted mb-1"><?= portal_e($sel['department'] ?? ''); ?> · <?= portal_e(lc_branch_name($conn, (int) $sel['branch_id'] ?: null)); ?><?= $sel['start_date'] ? ' · ' . date('d M Y', strtotime($sel['start_date'])) . ' – ' . ($sel['end_date'] ? date('d M Y', strtotime($sel['end_date'])) : '') : ''; ?></div>
        <div class="small" style="white-space:pre-line;"><?= portal_e($sel['description']); ?></div>
        <?php if (!$ok) { ?><div class="alert alert-secondary small mt-2 mb-0"><?= portal_e($why); ?></div><?php } else { ?>
        <form method="POST" enctype="multipart/form-data" class="row g-2 mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="intern"><input type="hidden" name="post" value="<?= (int) $sel['id']; ?>">
            <div class="col-md-6"><input class="form-control form-control-sm" value="<?= portal_e($me['name'] . ' · ' . $me['phone']); ?>" readonly></div><div class="col-md-6"><input type="file" name="cv" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>
            <div class="col-12"><textarea name="education" class="form-control form-control-sm" rows="2" maxlength="2000" placeholder="Education and experience"></textarea></div>
            <div class="col-12"><textarea name="motivation" class="form-control form-control-sm" rows="2" maxlength="2000" placeholder="Why this internship?"></textarea></div>
            <div class="col-12 form-check small ms-2"><input class="form-check-input" type="checkbox" name="consent" value="1" id="ic" required><label class="form-check-label" for="ic">I confirm my information.</label></div>
            <div class="col-12"><button class="btn btn-sm btn-primary">Apply</button></div></form>
        <?php } ?>
    </div></div>
    <?php } ?>
    <div class="row g-3"><?php foreach ($posts as $p) { ?><div class="col-md-6"><div class="card h-100"><div class="card-body"><div class="small text-muted"><?= portal_e($p['department'] ?? 'RISE MOTIVE'); ?></div><div class="fw-bold"><?= portal_e($p['title']); ?></div>
        <div class="small text-muted mb-2"><?= portal_e(mb_strimwidth((string) $p['description'], 0, 120, '…')); ?></div><a class="btn btn-sm btn-outline-primary" href="learning.php?tab=internships&post=<?= (int) $p['id']; ?>">Details and apply</a></div></div></div><?php } ?>
        <?php if (!$posts) { ?><div class="col-12 small text-muted">No internship is open for you at the moment.</div><?php } ?></div>
<?php } elseif ($tab === 'learning') {
    $enr = mysqli_fetch_all(mysqli_query($conn, "SELECT e.*, c.title, c.code, i.name intake_name, i.start_date, i.end_date FROM lc_enrollments e JOIN lc_courses c ON c.id = e.course_id LEFT JOIN lc_intakes i ON i.id = e.intake_id WHERE e.customer_id = $cid ORDER BY e.id DESC"), MYSQLI_ASSOC);
    ?>
    <?php if (!$isStudent) { ?><div class="card"><div class="card-body small text-muted">You are not registered on a course yet. When you are admitted and registered, your courses appear here. Your Student ID will be your Customer ID <strong><?= portal_e($sid); ?></strong>.</div></div>
    <?php } else { ?>
    <?php /* NEW (stage 3): Learning Centre fees summary */ $myInv = array_filter(lc_invoices_for($conn, null, $cid), function ($x) { return !$x['pending'] && !$x['cancelled']; }); $bal = array_sum(array_column($myInv, 'balance')); ?>
    <div class="card mb-3"><div class="card-body d-flex align-items-center gap-3"><span class="p-mini-ico"><i class="bi bi-person-badge"></i></span><div><div class="small text-muted">Student ID</div><div class="h5 fw-bold mb-0 font-monospace"><?= portal_e($sid); ?></div><div class="small text-muted">Same number as your RISE MOTIVE Customer ID.</div></div>
        <?php if ($myInv) { ?><div class="ms-auto text-end"><div class="small text-muted">Learning Centre fees</div><div class="fw-bold <?= $bal > 0 ? 'text-danger' : 'text-success'; ?>"><?= $bal > 0 ? 'Balance ' . lc_money($bal) : 'All paid'; ?></div>
            <div class="small"><?php foreach ($myInv as $iv) { ?><a href="invoice.php?id=<?= (int) $iv['sale_id']; ?>" class="me-1"><?= portal_e($iv['number']); ?></a><?php } ?></div></div><?php } ?></div></div>
    <?php /* NEW: course materials (RM Digital Library) */ if (!empty($GLOBALS['PORTAL_LIBRARY_ON'])) { require_once __DIR__ . '/../includes/lib_access.php'; lib_access_ensure($conn); $mat = lib_customer_documents($conn, $cid); $mat = array_filter($mat, function ($x) { return $x['audience'] === 'courses' || $x['audience'] === 'enrolled'; }); ?>
    <a href="library.php" class="card mb-3 text-decoration-none text-reset"><div class="card-body py-2 d-flex align-items-center gap-3"><i class="bi bi-journal-bookmark fs-4 text-primary"></i><div class="flex-grow-1"><div class="fw-bold">Course materials &amp; assignments</div><div class="small text-muted"><?= count($mat) ? count($mat) . ' item(s) from your instructors in RM Digital Library' : 'Materials from your instructors will appear in RM Digital Library'; ?></div></div><i class="bi bi-chevron-right text-muted"></i></div></a>
    <?php } ?>
    <?php /* NEW (stage 4): accommodation */ foreach (lc_acc_customer_bookings($conn, $cid) as $bk) { ?>
    <div class="card mb-3"><div class="card-body small d-flex flex-wrap justify-content-between gap-2"><div><i class="bi bi-house-door text-primary"></i> <strong>Accommodation</strong> · <?= portal_e($bk['facility']); ?>, room <?= portal_e($bk['room']); ?> (<?= portal_e($bk['room_type']); ?>), bed <?= (int) $bk['bed_no']; ?>
        <div class="text-muted"><?= date('d M Y', strtotime($bk['start_date'])); ?> → <?= date('d M Y', strtotime($bk['end_date'])); ?><?= $bk['address'] ? ' · ' . portal_e($bk['address']) : ''; ?></div><?php if ($bk['rules']) { ?><div class="text-muted" style="white-space:pre-line;"><?= portal_e($bk['rules']); ?></div><?php } ?></div>
        <div class="text-end"><span class="badge bg-<?= $bk['status'] === 'Checked in' ? 'primary' : ($bk['status'] === 'Reserved' ? 'info text-dark' : 'secondary'); ?>"><?= portal_e($bk['status']); ?></span><?php if ($bk['sale_id']) { ?><div><a href="invoice.php?id=<?= (int) $bk['sale_id']; ?>">Invoice <?= portal_e(lc_sale_number((int) $bk['sale_id'])); ?></a></div><?php } ?></div></div></div>
    <?php } ?>
    <?php foreach ($enr as $e2) {
        // NEW (stage 2): class, timetable, attendance, published results, transcript and certificate.
        $k = $e2['class_id'] ? lc_class($conn, (int) $e2['class_id']) : null;
        $pub = $k ? lc_published_result($conn, (int) $k['id'], $cid) : null;
        $att = $k ? (lc_class_attendance($conn, (int) $k['id'])[$cid] ?? null) : null;
        $next = $k ? mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_sessions WHERE class_id = ' . (int) $k['id'] . " AND session_date >= '" . date('Y-m-d') . "' ORDER BY session_date, start_time LIMIT 8"), MYSQLI_ASSOC) : [];
        $exams = $k ? mysqli_fetch_all(mysqli_query($conn, 'SELECT name, type, due_date FROM lc_assessments WHERE class_id = ' . (int) $k['id'] . " AND due_date >= '" . date('Y-m-d') . "' ORDER BY due_date LIMIT 5"), MYSQLI_ASSOC) : [];
        $cert = lc_enrollment_certificate($conn, (int) $e2['id']);
        $mods = $pub ? (json_decode((string) $pub['modules'], true) ?: []) : [];
        ?>
    <div class="card mb-3"><div class="card-body">
        <div class="d-flex flex-wrap justify-content-between gap-2"><div><div class="fw-bold"><?= portal_e($e2['title']); ?> <span class="text-muted small"><?= portal_e($e2['code']); ?></span></div>
            <div class="small text-muted"><?= portal_e($e2['intake_name'] ?? ''); ?> · <?= portal_e(lc_branch_name($conn, $e2['branch_id'] ? (int) $e2['branch_id'] : null)); ?><?= $k ? ' · class ' . portal_e($k['code']) . ($k['classroom'] ? ' · ' . portal_e($k['classroom']) : '') : ''; ?>
                <?= $e2['start_date'] ? ' · ' . date('d M Y', strtotime($e2['start_date'])) . ($e2['end_date'] ? ' – ' . date('d M Y', strtotime($e2['end_date'])) : '') : ''; ?></div></div>
            <div><span class="badge bg-<?= $e2['status'] === 'Failed' ? 'danger' : 'success'; ?>"><?= portal_e($e2['status']); ?></span></div></div>
        <?php if (!$k) { ?><div class="small text-muted mt-2">Your class and timetable will appear here soon.</div><?php } else { ?>
        <div class="row g-3 mt-1">
            <div class="col-md-6"><div class="small fw-semibold mb-1"><i class="bi bi-calendar-week"></i> Next sessions</div>
                <?php foreach ($next as $s2) { ?><div class="small border-bottom py-1 <?= $s2['status'] === 'Cancelled' ? 'text-decoration-line-through text-muted' : ''; ?>"><?= date('D d M', strtotime($s2['session_date'])); ?> <?= portal_e(substr((string) $s2['start_time'], 0, 5)); ?><?= $s2['end_time'] ? '–' . portal_e(substr($s2['end_time'], 0, 5)) : ''; ?>
                    <span class="text-muted"><?= portal_e($s2['classroom'] ?? ''); ?><?= $s2['topic'] ? ' · ' . portal_e($s2['topic']) : ''; ?></span><?= $s2['status'] === 'Cancelled' ? ' <span class="badge bg-secondary">cancelled</span>' : ''; ?></div><?php } ?>
                <?php if (!$next) { ?><div class="small text-muted">No upcoming session.</div><?php } ?>
                <?php foreach ($exams as $x) { ?><div class="small mt-1"><i class="bi bi-pencil-square text-primary"></i> <?= portal_e($x['name']); ?> (<?= portal_e($x['type']); ?>) — <?= date('D d M Y', strtotime($x['due_date'])); ?></div><?php } ?></div>
            <div class="col-md-6"><div class="small fw-semibold mb-1"><i class="bi bi-clipboard-check"></i> Attendance and results</div>
                <div class="small">Attendance: <strong class="<?= $att && $att['pct'] !== null && $att['pct'] < (float) $k['attendance_min'] ? 'text-danger' : ''; ?>"><?= $att && $att['pct'] !== null ? $att['pct'] . '%' : '—'; ?></strong>
                    <span class="text-muted"><?= $att ? '(' . $att['present'] . ' present of ' . ($att['held'] - $att['excused']) . ' sessions; minimum ' . (float) $k['attendance_min'] . '%)' : ''; ?></span></div>
                <?php if ($pub) { ?>
                <div class="small mt-1">Final mark: <strong><?= $pub['final_pct'] !== null ? number_format((float) $pub['final_pct'], 1) . '%' : '—'; ?></strong> · Grade <strong><?= portal_e($pub['grade'] ?? '—'); ?></strong> ·
                    <span class="badge bg-<?= $pub['decision'] === 'Pass' ? 'success' : ($pub['decision'] === 'Fail' ? 'danger' : 'warning text-dark'); ?>"><?= portal_e($pub['decision']); ?></span></div>
                <?php if ($pub['reason']) { ?><div class="small text-muted"><?= portal_e($pub['reason']); ?></div><?php } ?>
                <?php foreach ($mods as $m) { ?><div class="small text-muted"><?= portal_e($m['module']); ?>: <?= number_format((float) $m['pct'], 1); ?>% (<?= portal_e($m['grade']); ?>)</div><?php } ?>
                <?php } else { ?><div class="small text-muted mt-1">Results are shown here when they are published.</div><?php } ?>
                <div class="mt-2 d-flex flex-wrap gap-2"><a class="btn btn-sm btn-light border" href="view.php?doc=transcript&amp;enrollment=<?= (int) $e2['id']; ?>"><i class="bi bi-file-earmark-text"></i> Transcript<?= $pub ? '' : ' (provisional)'; ?></a>
                    <?php if ($cert) { ?><a class="btn btn-sm btn-primary" href="view.php?doc=certificate&amp;id=<?= (int) $cert['id']; ?>"><i class="bi bi-patch-check"></i> Certificate <?= portal_e($cert['number']); ?></a><?php } ?></div></div>
        </div>
        <?php } ?>
    </div></div>
    <?php } ?>
    <?php } ?>
<?php } else {
    $apps = mysqli_fetch_all(mysqli_query($conn, "SELECT a.ref, a.status, a.offer_status, a.registered_at, a.submitted_at, c.title, i.name intake_name FROM lc_applications a JOIN lc_courses c ON c.id = a.course_id LEFT JOIN lc_intakes i ON i.id = a.intake_id WHERE a.customer_id = $cid ORDER BY a.id DESC"), MYSQLI_ASSOC);
    ?>
    <div class="d-flex justify-content-end mb-2"><a href="learning.php?tab=explore" class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> New application</a></div>
    <div class="card mb-3"><div class="card-body p-0"><table class="table table-sm align-middle mb-0 small"><thead><tr><th class="ps-3">Reference</th><th>Course</th><th>Intake</th><th>Submitted</th><th>Status</th><th></th></tr></thead><tbody>
        <?php foreach ($apps as $r) { ?><tr><td class="ps-3 font-monospace"><?= portal_e($r['ref']); ?></td><td><?= portal_e($r['title']); ?></td><td><?= portal_e($r['intake_name'] ?? '—'); ?></td><td><?= $r['submitted_at'] ? date('d M Y', strtotime($r['submitted_at'])) : '—'; ?></td>
            <td><span class="badge bg-<?= $r['registered_at'] ? 'success' : 'primary'; ?>"><?= portal_e($r['registered_at'] ? 'Registered' : $r['status']); ?></span><?= $r['status'] === 'Accepted' && ($r['offer_status'] ?: 'Pending') === 'Pending' ? ' <span class="badge bg-warning text-dark">Answer the offer</span>' : ''; ?></td>
            <td class="text-end pe-3 text-nowrap"><?php if ($r['status'] === 'Accepted') { ?><a class="btn btn-sm btn-primary py-0" href="view.php?doc=admission&amp;app=<?= rawurlencode($r['ref']); ?>"><i class="bi bi-file-earmark-pdf"></i> Admission letter</a> <?php } /* NEW (batch 74) */ ?><a class="btn btn-sm btn-light border" href="learning.php?app=<?= rawurlencode($r['ref']); ?>">Open</a></td></tr><?php } ?>
        <?php if (!$apps) { ?><tr><td colspan="6" class="text-muted ps-3 py-3">No application yet.</td></tr><?php } ?>
    </tbody></table></div></div>
    <div class="card"><div class="card-body"><div class="fw-bold small mb-1">Applied on the website without signing in?</div><div class="small text-muted mb-2">Add it here with its reference. It must have been made with your telephone number <?= portal_e($me['phone']); ?>.</div>
        <form method="POST" class="d-flex gap-2" style="max-width:420px;"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="claim"><input name="app" class="form-control form-control-sm font-monospace text-uppercase" placeholder="RMLC<?= date('Y'); ?>-0001" required maxlength="30"><button class="btn btn-sm btn-outline-primary text-nowrap">Add</button></form></div></div>
<?php }
portal_footer();