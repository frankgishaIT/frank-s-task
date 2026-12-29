<?php
/**
 * NEW FILE: portal/learn_tutor.php — TUTORS in the Customer Portal (spec 24 §8, batch 71).
 *   (default)   approved tutors (search by subject) and my requests
 *   ?tutor=ID   a tutor's profile: qualifications and affiliation only when verified by RISE MOTIVE; moderated ratings
 *   ?new=1      request a tutor (or let RISE MOTIVE choose): subject, course, topic, challenge, online / face to face,
 *               individual / group, preferred time and duration
 *   ?id=ID      my request: tutor, time, price and invoice, meeting place; cancel, ask to move, confirm, rate
 * The account holder requests for themselves or for the child they are learning as ($LID). Not in child mode.
 */
require __DIR__ . '/learn_common.php';
require_once __DIR__ . '/../includes/lc_work.php';
require_once __DIR__ . '/../includes/evidence_store.php';
lc8_ensure($conn);
lc8_tsync($conn, $cid);
$self = 'learn_tutor.php'; $e = 'portal_e';
if (isset($_GET['photo'])) { $t = lc8_contributor($conn, (int) $_GET['photo']); if (!$t || $t['tutor_status'] !== 'approved' || !$t['photo_ref']) { http_response_code(404); exit; } evidence_output($conn, $t['photo_ref'], 'tutor'); exit; }
$mine = function (int $id) use ($conn, $cid) { $r = lc8_request($conn, $id); return $r && (int) $r['customer_id'] === (int) $cid ? $r : null; };

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? ''); $now = lc8_now(); $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 2000);
    if (!portal_csrf_ok()) { lc3p_go($self, 'error', 'The page expired. Please try again.'); }
    try {
        if ($do === 'request') {
            $subj = mb_substr(trim((string) ($_POST['subject'] ?? '')), 0, 150); $ch = mb_substr(trim((string) ($_POST['challenge'] ?? '')), 0, 3000);
            if (mb_strlen($subj) < 2) { throw new RuntimeException('Which subject?'); } if (mb_strlen($ch) < 10) { throw new RuntimeException('Describe what you need help with (a few words).'); }
            $kind = isset(LC8_T_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'subject'; $mode = ($_POST['mode'] ?? '') === 'face' ? 'face' : 'online';
            $loc = mb_substr(trim((string) ($_POST['location'] ?? '')), 0, 200) ?: null; if ($mode === 'face' && !$loc) { throw new RuntimeException('Where should the face-to-face session take place?'); }
            $grp = max(1, min(30, (int) ($_POST['group_size'] ?? 1))); $min = in_array((int) ($_POST['minutes'] ?? 60), [30, 45, 60, 90, 120, 180], true) ? (int) $_POST['minutes'] : 60;
            $pa = strtotime((string) ($_POST['preferred_at'] ?? '')); $pa = $pa && $pa > time() ? date('Y-m-d H:i:s', $pa) : null;
            $pt = (int) ($_POST['tutor'] ?? 0) ?: null; if ($pt) { $x = lc8_contributor($conn, $pt); if (!$x || $x['tutor_status'] !== 'approved') { $pt = null; } }
            $co = (int) ($_POST['course_id'] ?? 0) ?: null; if ($co && !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_courses WHERE id = $co"))) { $co = null; } $topic = mb_substr(trim((string) ($_POST['topic'] ?? '')), 0, 255) ?: null;
            if ((int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_tutor_requests WHERE customer_id = $cid AND status IN ('requested', 'offered')"))[0] >= 5) { throw new RuntimeException('You already have 5 requests waiting: RISE MOTIVE answers them first.'); }
            $s = mysqli_prepare($conn, "INSERT INTO lc_tutor_requests (customer_id, learner_id, kind, subject, course_id, topic, challenge, mode, group_size, location, preferred_party, preferred_at, minutes, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'requested', ?)");
            mysqli_stmt_bind_param($s, 'iississsisisis', $cid, $LID, $kind, $subj, $co, $topic, $ch, $mode, $grp, $loc, $pt, $pa, $min, $now); mysqli_stmt_execute($s); $id = (int) mysqli_insert_id($conn);
            lc8_tlog($conn, $id, 'learner', null, 'requested', $subj . ($pt ? ' · preferred tutor ' . $x['display'] : ''));
            lc8_notify_staff($conn, 'New tutoring request ' . lc8_tref($id), $subj . ' · ' . ($mode === 'face' ? 'face to face' : 'online') . ($LID ? ' · for ' . $LC_WHO : '') . ': ' . mb_substr($ch, 0, 200));
            portal_log($conn, $cid, 'tutor_request', lc8_tref($id));
            lc3p_go($self . '?id=' . $id, 'success', 'Request sent. RISE MOTIVE chooses the tutor and confirms the time and price with you.');
        }
        $r = $mine((int) ($_POST['id'] ?? 0)); if (!$r) { throw new RuntimeException('Not found.'); } $back = $self . '?id=' . (int) $r['id'];
        if ($do === 'cancel') {
            if (!in_array($r['status'], ['requested', 'offered', 'payment', 'scheduled'], true)) { throw new RuntimeException('This request can no longer be cancelled here: contact RISE MOTIVE.'); }
            if (mb_strlen($note) < 3) { throw new RuntimeException('Tell us why.'); }
            $late = $r['scheduled_at'] && $r['status'] === 'scheduled' && strtotime($r['scheduled_at']) - time() < lc8_late_hours($conn) * 3600 ? 1 : 0;
            lc8_tset($conn, $r, 'cancelled', ['cancelled_at' => $now, 'cancelled_by' => 'learner', 'cancel_reason' => $note, 'late_cancel' => $late]); lc8_tlog($conn, (int) $r['id'], 'learner', null, 'cancelled', $note . ($late ? ' (late)' : ''));
            lc8_notify_staff($conn, 'Tutoring cancelled by the learner: ' . $r['ref'], $note . ($late ? ' — LATE cancellation' : '') . ($r['sale_id'] ? ' · invoice RM' . str_pad((string) $r['sale_id'], 6, '0', STR_PAD_LEFT) : ''));
            if ($r['party_id'] && $r['status'] !== 'requested') { lc8_notify_party($conn, (int) $r['party_id'], $r['ref'], 'The learner cancelled ' . $r['ref'] . ': ' . $note, 'tasker_learning.php?tab=tutoring'); }
            lc3p_go($back, 'success', 'Cancelled.' . ($r['sale_id'] ? ($late ? ' This is less than ' . lc8_late_hours($conn) . ' hours before the session: RISE MOTIVE decides about any refund.' : ' RISE MOTIVE settles the invoice with you.') : ''));
        }
        if ($do === 'move') {
            if (!in_array($r['status'], ['payment', 'scheduled'], true)) { throw new RuntimeException('Only a booked session can be moved.'); } if (mb_strlen($note) < 3) { throw new RuntimeException('Which time would suit you?'); }
            lc8_tlog($conn, (int) $r['id'], 'learner', null, 'move_asked', $note); lc8_notify_staff($conn, 'Learner asks to move ' . $r['ref'], $note);
            if ($r['party_id']) { lc8_notify_party($conn, (int) $r['party_id'], $r['ref'], 'The learner asks to move ' . $r['ref'] . ': ' . $note, 'tasker_learning.php?tab=tutoring'); }
            lc3p_go($back, 'success', 'Sent to the tutor and RISE MOTIVE. The time stays as it is until they move it.');
        }
        if ($do === 'confirm') {
            if ($r['status'] !== 'delivered') { throw new RuntimeException('Confirm after the tutor reports the session.'); }
            lc8_tset($conn, $r, 'completed', ['completed_at' => $now, 'completed_by' => 'learner']); lc8_tlog($conn, (int) $r['id'], 'learner', null, 'completed', null);
            lc8_notify_party($conn, (int) $r['party_id'], $r['ref'], 'The learner confirmed session ' . $r['ref'] . ': ' . lc8_money($r['tutor_amount']) . ' is now payable to you.', 'tasker_learning.php?tab=money');
            lc3p_go($back, 'success', 'Thank you. You can rate the tutor below.');
        }
        if ($do === 'not_given') {
            if ($r['status'] !== 'delivered') { throw new RuntimeException('Not now.'); } if (mb_strlen($note) < 3) { throw new RuntimeException('Tell us what happened.'); }
            lc8_tlog($conn, (int) $r['id'], 'learner', null, 'disputed', $note); lc8_notify_staff($conn, 'Learner disputes session ' . $r['ref'], $note);
            lc3p_go($back, 'success', 'RISE MOTIVE will contact you. Nothing is paid to the tutor before this is settled.');
        }
        if ($do === 'rate') {
            if ($r['status'] !== 'completed' || $r['rating'] !== null) { throw new RuntimeException('You can rate once, after the session.'); }
            $rt = max(1, min(5, (int) ($_POST['rating'] ?? 0))); $rv = mb_substr(trim((string) ($_POST['review'] ?? '')), 0, 1000) ?: null;
            $s = mysqli_prepare($conn, "UPDATE lc_tutor_requests SET rating = ?, review = ?, review_status = 'pending' WHERE id = ?"); $rid = (int) $r['id']; mysqli_stmt_bind_param($s, 'isi', $rt, $rv, $rid); mysqli_stmt_execute($s);
            lc8_tlog($conn, $rid, 'learner', null, 'rated', $rt . '/5'); lc3p_go($back, 'success', 'Thank you. Ratings are shown after RISE MOTIVE checks them.');
        }
    } catch (RuntimeException $ex) { lc3p_go($back ?? $self . (isset($_POST['id']) ? '?id=' . (int) $_POST['id'] : '?new=1'), 'error', $ex->getMessage()); }
    lc3p_go($self, 'error', 'Unknown action.');
}

portal_header('Tutors', $me); portal_alerts(); lc3p_tabs($self); lc3p_who();
$card = function (array $t, bool $full = false) use ($e, $self) { $p = lc8_public($t); ?>
<div class="card mb-2"><div class="card-body small d-flex gap-3">
    <?php if ($t['photo_ref']) { ?><img src="<?= $self; ?>?photo=<?= (int) $t['party_id']; ?>" alt="" style="width:64px;height:64px;border-radius:50%;object-fit:cover"><?php } else { ?><div style="width:64px;height:64px;border-radius:50%;background:#EEF3FF;display:flex;align-items:center;justify-content:center;font-weight:800;color:#0B1A8C"><?= $e(mb_strtoupper(mb_substr($p['name'], 0, 1))); ?></div><?php } ?>
    <div class="flex-grow-1"><div class="d-flex justify-content-between flex-wrap gap-1"><a href="<?= $self; ?>?tutor=<?= (int) $t['party_id']; ?>" class="fw-bold"><?= $e($p['name']); ?></a><span><?= $t['rating']['n'] ? '★ ' . $t['rating']['avg'] . ' (' . $t['rating']['n'] . ')' : ''; ?></span></div>
        <?= $p['headline'] ? '<div>' . $e($p['headline']) . '</div>' : ''; ?>
        <div class="text-muted"><?= $e($p['subjects'] ?: ''); ?><?= $p['languages'] ? ' · ' . $e($p['languages']) : ''; ?> · <?= ['online' => 'online', 'face' => 'face to face', 'both' => 'online or face to face'][$p['modes']] ?? ''; ?><?= $p['group_ok'] ? ' · groups' : ''; ?></div>
        <?php if ($p['qualifications']) { ?><div><b>Qualifications</b> <span style="color:#0A7A4B">✓ verified by RISE MOTIVE</span>: <?= nl2br($e($p['qualifications'])); ?></div><?php } ?>
        <?php if ($p['affiliation']) { ?><div><b>Affiliation</b> <span style="color:#0A7A4B">✓ verified</span>: <?= $e($p['affiliation']); ?></div><?php } ?>
        <?php if ($full) { ?><?= $p['bio'] ? '<div class="mt-1">' . nl2br($e($p['bio'])) . '</div>' : ''; ?><?= $p['experience'] ? '<div class="mt-1"><b>Experience:</b> ' . nl2br($e($p['experience'])) . '</div>' : ''; ?><?= $p['availability'] ? '<div><b>Availability:</b> ' . $e($p['availability']) . '</div>' : ''; ?><?php } ?>
        <div class="mt-1"><span class="text-muted"><?= $t['rate_session'] ? 'From ' . lc8_money($t['rate_session']) . ' a session' : ($t['rate_hour'] ? 'From ' . lc8_money($t['rate_hour']) . ' an hour' : ''); ?></span> <a href="<?= $self; ?>?new=1&tutor=<?= (int) $t['party_id']; ?>" class="btn btn-primary btn-sm py-0 ms-1">Request</a></div></div>
</div></div>
<?php };

if (isset($_GET['tutor'])) {
    $t = lc8_contributor($conn, (int) $_GET['tutor']); if (!$t || $t['tutor_status'] !== 'approved' || $t['status'] !== 'active') { echo '<div class="alert alert-light">This tutor is not available.</div>'; portal_footer(); exit; }
    $t['rating'] = lc8_rating($conn, (int) $t['party_id']); $card($t, true);
    $rv = mysqli_fetch_all(mysqli_query($conn, "SELECT rating, review, completed_at FROM lc_tutor_requests WHERE party_id = " . (int) $t['party_id'] . " AND review_status = 'approved' ORDER BY completed_at DESC LIMIT 20"), MYSQLI_ASSOC);
    if ($rv) { echo '<h2 class="h6 fw-bold">What learners say</h2>'; foreach ($rv as $x) { echo '<div class="small border-bottom py-1">' . str_repeat('★', (int) $x['rating']) . ' ' . $e($x['review']) . '</div>'; } }
    echo '<a href="' . $self . '" class="small">All tutors</a>'; portal_footer(); exit;
}
if (isset($_GET['new'])) {
    $pt = (int) ($_GET['tutor'] ?? 0); $pT = $pt ? lc8_contributor($conn, $pt) : null; if ($pT && $pT['tutor_status'] !== 'approved') { $pT = null; }
    $courses = mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT c.id, c.title FROM lc_courses c WHERE c.id IN (SELECT course_id FROM lc_entitlements WHERE customer_id = $cid AND learner_id = $LID AND course_id IS NOT NULL) ORDER BY c.title"), MYSQLI_ASSOC); ?>
<form method="post" class="card mb-3"><div class="card-body small"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="request"><input type="hidden" name="tutor" value="<?= $pT ? (int) $pT['party_id'] : ''; ?>">
    <h1 class="h5 fw-bold">Request a tutor<?= $LID ? ' for ' . $e($LC_WHO) : ''; ?></h1><?= $pT ? '<p>Preferred tutor: <b>' . $e($pT['display']) . '</b> (RISE MOTIVE confirms availability).</p>' : '<p class="text-muted">RISE MOTIVE chooses a suitable tutor and confirms the time and price before you pay.</p>'; ?>
    <div class="row g-2"><div class="col-md-4"><label class="form-label mb-0">Kind of help</label><select name="kind" class="form-select form-select-sm"><?php foreach (LC8_T_KINDS as $k => $l) { echo '<option value="' . $k . '">' . $l . '</option>'; } ?></select></div>
    <div class="col-md-4"><label class="form-label mb-0">Subject</label><input name="subject" class="form-control form-control-sm" required placeholder="Mathematics, Excel, Accounting …"></div>
    <div class="col-md-4"><label class="form-label mb-0">Online course (optional)</label><select name="course_id" class="form-select form-select-sm"><option value="">—</option><?php foreach ($courses as $x) { ?><option value="<?= (int) $x['id']; ?>" <?= (int) ($_GET['course'] ?? 0) === (int) $x['id'] ? 'selected' : ''; ?>><?= $e($x['title']); ?></option><?php } ?></select></div>
    <div class="col-12"><label class="form-label mb-0">Topic</label><input name="topic" class="form-control form-control-sm" placeholder="e.g. fractions, VLOOKUP, trial balance"></div>
    <div class="col-12"><label class="form-label mb-0">What do you find difficult? What do you want to reach?</label><textarea name="challenge" rows="3" class="form-control form-control-sm" required></textarea></div>
    <div class="col-md-3"><label class="form-label mb-0">How</label><select name="mode" class="form-select form-select-sm" onchange="this.form.location.closest('div').hidden=this.value!=='face'"><option value="online">Online</option><option value="face">Face to face</option></select></div>
    <div class="col-md-5" hidden><label class="form-label mb-0">Where</label><input name="location" class="form-control form-control-sm" placeholder="Place, district"></div>
    <div class="col-md-2"><label class="form-label mb-0">Learners</label><input type="number" name="group_size" min="1" max="30" value="1" class="form-control form-control-sm"></div>
    <div class="col-md-4"><label class="form-label mb-0">Preferred date and time</label><input type="datetime-local" name="preferred_at" class="form-control form-control-sm"></div>
    <div class="col-md-3"><label class="form-label mb-0">Duration</label><select name="minutes" class="form-select form-select-sm"><?php foreach ([30, 45, 60, 90, 120, 180] as $m) { echo '<option value="' . $m . '"' . ($m === 60 ? ' selected' : '') . '>' . ($m < 60 ? $m . ' min' : ($m / 60) . ' h') . '</option>'; } ?></select></div></div>
    <button class="btn btn-primary btn-sm mt-2">Send the request</button> <a href="<?= $self; ?>" class="btn btn-link btn-sm">Back</a></div></form>
<?php portal_footer(); exit; }
if (isset($_GET['id'])) {
    $r = $mine((int) $_GET['id']); if (!$r) { echo '<div class="alert alert-light">Not found.</div>'; portal_footer(); exit; }
    $tu = $r['party_id'] && $r['status'] !== 'requested' ? lc8_contributor($conn, (int) $r['party_id']) : null; ?>
<a href="<?= $self; ?>" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Tutors</a>
<div class="card my-2"><div class="card-body small">
    <div class="d-flex justify-content-between flex-wrap gap-1"><h1 class="h5 fw-bold mb-0"><?= $e($r['subject']); ?></h1><span class="badge bg-light text-dark border"><?= $e(LC8_T_STATUS[$r['status']]); ?></span></div>
    <div class="text-muted mb-2"><?= $e($r['ref'] . ' · ' . (LC8_T_KINDS[$r['kind']] ?? '')); ?> · <?= $r['mode'] === 'face' ? 'face to face' : 'online'; ?> · <?= (int) $r['minutes']; ?> min<?= $r['child'] ? ' · for ' . $e($r['child']) : ''; ?></div>
    <?php if ($tu) { ?><div><b>Tutor:</b> <a href="?tutor=<?= (int) $tu['party_id']; ?>"><?= $e($tu['display']); ?></a></div><?php } ?>
    <?php if ($r['scheduled_at'] && $r['status'] !== 'requested') { ?><div><b>When:</b> <?= date('l d M Y \a\t H:i', strtotime($r['scheduled_at'])); ?><?= $r['status'] === 'offered' ? ' (waiting for the tutor to confirm)' : ''; ?></div><?php } ?>
    <?php if ($r['meeting'] && in_array($r['status'], ['scheduled', 'delivered'], true)) { ?><div><b><?= $r['mode'] === 'face' ? 'Where' : 'Join'; ?>:</b> <?= preg_match('#^https://#', $r['meeting']) ? '<a href="' . $e($r['meeting']) . '" target="_blank" rel="noopener">' . $e($r['meeting']) . '</a>' : $e($r['meeting']); ?></div><?php } ?>
    <?php if ($r['price'] !== null && $r['status'] !== 'requested') { ?><div><b>Price:</b> <?= lc8_money($r['price']); ?><?= $r['sale_id'] ? ' · <a href="invoice.php?id=' . (int) $r['sale_id'] . '">invoice RM' . str_pad((string) $r['sale_id'], 6, '0', STR_PAD_LEFT) . '</a>' : ''; ?><?= $r['status'] === 'payment' ? ' — <b>pay it to confirm the session</b>' : ''; ?></div><?php } ?>
    <?= $r['tutor_notes'] ? '<div class="mt-1 p-2 rounded" style="background:#EEF3FF"><b>From the tutor:</b> ' . nl2br($e($r['tutor_notes'])) . '</div>' : ''; ?>
    <?= $r['status'] === 'cancelled' ? '<div class="mt-1 text-muted">Cancelled: ' . $e($r['cancel_reason']) . '</div>' : ''; ?>
    <?php if ($r['status'] === 'delivered') { ?><div class="mt-2 p-2 rounded" style="background:#FFF0E6;color:#8A3305">The tutor says the session took place. Please confirm.</div>
        <form method="post" class="d-flex flex-wrap gap-1 mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><button name="do" value="confirm" class="btn btn-primary btn-sm">Yes, the session took place</button><input name="note" class="form-control form-control-sm" style="max-width:280px" placeholder="If not: what happened?"><button name="do" value="not_given" class="btn btn-outline-secondary btn-sm">It did not take place</button></form><?php } ?>
    <?php if ($r['status'] === 'completed' && $r['rating'] === null) { ?><form method="post" class="mt-2 d-flex flex-wrap gap-1 align-items-center"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="rate"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><b>Rate the tutor</b><select name="rating" class="form-select form-select-sm" style="width:auto"><?php for ($i = 5; $i >= 1; $i--) { echo '<option value="' . $i . '">' . str_repeat('★', $i) . '</option>'; } ?></select><input name="review" class="form-control form-control-sm" style="max-width:320px" placeholder="What helped you (optional)"><button class="btn btn-primary btn-sm">Send</button></form><?php } elseif ($r['rating'] !== null) { echo '<div class="mt-1">Your rating: ' . str_repeat('★', (int) $r['rating']) . '</div>'; } ?>
    <?php if (in_array($r['status'], ['payment', 'scheduled'], true)) { ?><details class="mt-2"><summary class="text-muted">Ask to move the session</summary><form method="post" class="d-flex gap-1 mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="move"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><input name="note" class="form-control form-control-sm" placeholder="Which days and times suit you?" required><button class="btn btn-outline-primary btn-sm">Send</button></form></details><?php } ?>
    <?php if (in_array($r['status'], ['requested', 'offered', 'payment', 'scheduled'], true)) { ?><details class="mt-1"><summary class="text-muted">Cancel</summary><form method="post" class="d-flex gap-1 mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="cancel"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><input name="note" class="form-control form-control-sm" placeholder="Reason" required><button class="btn btn-outline-danger btn-sm">Cancel the request</button></form><?php if ($r['status'] === 'scheduled') { ?><div class="text-muted mt-1">Less than <?= lc8_late_hours($conn); ?> hours before the session, a paid session may not be refunded.</div><?php } ?></details><?php } ?>
</div></div>
<?php portal_footer(); exit; }

$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60); $tutors = lc8_tutors($conn, $q);
$reqs = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_tutor_requests WHERE customer_id = $cid AND learner_id = $LID ORDER BY id DESC LIMIT 50"), MYSQLI_ASSOC); ?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2"><h1 class="h5 fw-bold mb-0">Tutors</h1><a href="?new=1" class="btn btn-primary btn-sm">Request help — RISE MOTIVE chooses the tutor</a></div>
<?php if ($reqs) { ?><h2 class="h6 fw-bold">My requests</h2><div class="list-group mb-3"><?php foreach ($reqs as $r) { ?><a href="?id=<?= (int) $r['id']; ?>" class="list-group-item list-group-item-action small d-flex justify-content-between"><span><b><?= $e($r['subject']); ?></b> · <?= lc8_tref((int) $r['id']); ?><?= $r['scheduled_at'] && !in_array($r['status'], ['requested', 'cancelled'], true) ? ' · ' . date('d M Y H:i', strtotime($r['scheduled_at'])) : ''; ?></span><span><?= $e(LC8_T_STATUS[$r['status']]); ?></span></a><?php } ?></div><?php } ?>
<form class="d-flex gap-1 mb-2"><input name="q" value="<?= $e($q); ?>" class="form-control form-control-sm" style="max-width:280px" placeholder="Subject (e.g. Mathematics)" aria-label="Subject"><button class="btn btn-outline-primary btn-sm">Search</button></form>
<?php foreach ($tutors as $t) { $card($t); } if (!$tutors) { echo '<p class="text-muted small">No tutor listed' . ($q !== '' ? ' for “' . $e($q) . '”' : '') . ' yet. Send a request: RISE MOTIVE will find one.</p>'; } ?>
<?php portal_footer();