<?php
/**
 * NEW FILE: portal/tasker_learning.php — RM Tasker: RM LEARNING CENTRE WORK (spec 24 §6–8, batch 71).
 * Inside the existing RM Tasker portal (no separate contributor portal). Only this Tasker's own learning work,
 * tutoring sessions and money are ever read.
 *   ?tab=work (default) · ?a=ID one piece of work (accept / decline, submit versions, revision comments, history)
 *   ?tab=tutoring  requests offered to me, my sessions (accept with the time, reschedule, mark as given)
 *   ?tab=money     earned / paid / owed with payment references
 *   ?tab=profile   my profile shown to learners (qualifications and affiliation only once verified by RISE MOTIVE)
 *   ?file=V&n=I    a file I submitted
 */
require_once __DIR__ . '/../includes/portal_helpers.php';
require_once __DIR__ . '/../includes/portal_layout.php';
$conn = portal_boot();
require_once __DIR__ . '/../includes/dl_portal.php';
require_once __DIR__ . '/../includes/lc_work.php';
require_once __DIR__ . '/../includes/evidence_store.php';
require_once __DIR__ . '/../includes/rich_content.php';
$t = dlp_require($conn);
$pid = (int) $t['id'];
$c = lc8_contributor($conn, $pid);
$e = 'portal_e';
$self = 'tasker_learning.php';
$go = function ($url, $type, $msg) { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; };
if (!$c) { dlp_header('Learning work', $t); portal_alerts(); echo '<h1>Learning work</h1><p class="text-muted">RISE MOTIVE has not given you RM Learning Centre work. If you are a subject expert, course developer or tutor, contact RISE MOTIVE.</p>'; portal_footer(); exit; }
$isTutor = lc8_is_tutor($c);
if (isset($_GET['file'])) {
    $v = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT v.* FROM lc_assignment_versions v JOIN lc_assignments a ON a.id = v.assignment_id WHERE v.id = ' . (int) $_GET['file'] . " AND a.party_id = $pid"));
    $f = $v ? (json_decode((string) $v['files'], true) ?: [])[(int) ($_GET['n'] ?? 0)] ?? null : null;
    if (!$f) { http_response_code(404); exit('Not found'); } evidence_output($conn, $f['ref'], pathinfo($f['name'], PATHINFO_FILENAME), null, true); exit;
}
if (isset($_GET['photo'])) { if (!$c['photo_ref']) { http_response_code(404); exit; } evidence_output($conn, $c['photo_ref'], 'photo'); exit; }
lc8_tsync($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? ''); $now = lc8_now(); $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 4000);
    if (!portal_csrf_ok()) { $go($self, 'error', 'Your session expired. Please try again.'); }
    try {
        if (in_array($do, ['accept', 'decline', 'submit'], true)) {
            $a = lc8_assignment($conn, (int) $_POST['id'], $pid); if (!$a) { throw new RuntimeException('Not found.'); } $back = $self . '?a=' . (int) $a['id'];
            if ($do === 'accept') { if ($a['status'] !== 'offered') { throw new RuntimeException('Already answered.'); } lc8_move($conn, $a, 'accepted', 'contributor', null, 'accepted', $note ?: null); lc8_notify_staff($conn, 'Learning work accepted: ' . $a['ref'], $c['display'] . ' accepted "' . $a['title'] . '".'); $go($back, 'success', 'Accepted. Submit the work here before the deadline.'); }
            if ($do === 'decline') { if ($a['status'] !== 'offered') { throw new RuntimeException('Already answered.'); } if (mb_strlen($note) < 3) { throw new RuntimeException('Tell RISE MOTIVE why (busy, outside my subject …).'); } lc8_move($conn, $a, 'declined', 'contributor', null, 'declined', $note); lc8_notify_staff($conn, 'Learning work declined: ' . $a['ref'], $c['display'] . ': ' . $note); $go($self, 'success', 'Declined.'); }
            $v = lc8_submit($conn, $a, $note); dl_audit($conn, 'tasker', $pid, 'lc_work_submitted', $a['ref'] . ' version ' . $v, null, 'tasker', $pid);
            $go($back, 'success', 'Version ' . $v . ' sent for review. You will be told the result.');
        }
        if (in_array($do, ['t_accept', 't_decline', 't_move', 't_given', 't_meeting'], true)) {
            if (!$isTutor) { throw new RuntimeException('You are not a tutor.'); }
            $r = lc8_request($conn, (int) $_POST['id']); if (!$r || (int) $r['party_id'] !== $pid) { throw new RuntimeException('Not found.'); } $back = $self . '?tab=tutoring';
            if ($do === 't_accept') {
                if ($r['status'] !== 'offered') { throw new RuntimeException('Already answered.'); }
                $meet = mb_substr(trim((string) ($_POST['meeting'] ?? '')), 0, 255) ?: null;
                $r['meeting'] = $meet; mysqli_query($conn, "UPDATE lc_tutor_requests SET meeting = " . ($meet === null ? 'NULL' : "'" . mysqli_real_escape_string($conn, $meet) . "'") . " WHERE id = " . (int) $r['id']);
                lc8_tlog($conn, (int) $r['id'], 'tutor', null, 'tutor_accepted', $meet); lc8_confirm_booking($conn, $r);
                $go($back, 'success', (float) $r['price'] > 0 ? 'Accepted: the learner was sent the invoice; you will be told when it is paid.' : 'Accepted: the session is confirmed.');
            }
            if ($do === 't_decline') {
                if ($r['status'] !== 'offered') { throw new RuntimeException('Already answered.'); } if (mb_strlen($note) < 3) { throw new RuntimeException('Give the reason (not available then, outside my subject …).'); }
                lc8_tset($conn, $r, 'requested', ['party_id' => null, 'price' => null, 'tutor_amount' => null, 'commission_pct' => null, 'scheduled_at' => null]); lc8_tlog($conn, (int) $r['id'], 'tutor', null, 'tutor_declined', $c['display'] . ': ' . $note);
                lc8_notify_staff($conn, 'Tutor declined ' . $r['ref'], $c['display'] . ': ' . $note . ' — choose another tutor.'); $go($back, 'success', 'Declined. RISE MOTIVE will find another tutor.');
            }
            if ($do === 't_meeting') { if (!in_array($r['status'], ['payment', 'scheduled'], true)) { throw new RuntimeException('Not now.'); } $meet = mb_substr(trim((string) ($_POST['meeting'] ?? '')), 0, 255); mysqli_query($conn, "UPDATE lc_tutor_requests SET meeting = '" . mysqli_real_escape_string($conn, $meet) . "' WHERE id = " . (int) $r['id']); lc8_tlog($conn, (int) $r['id'], 'tutor', null, 'meeting', $meet);
                lc3_notify($conn, (int) $r['customer_id'], 'Tutoring: where to meet', $r['ref'] . ': ' . $meet, 'learn_tutor.php?id=' . (int) $r['id']); $go($back, 'success', 'Sent to the learner.'); }
            if ($do === 't_move') {
                if (!in_array($r['status'], ['payment', 'scheduled'], true)) { throw new RuntimeException('Only a booked session can be moved.'); }
                $when = strtotime((string) $_POST['scheduled_at']); if (!$when || $when < time() + 3600) { throw new RuntimeException('Choose a time at least one hour from now.'); } if (mb_strlen($note) < 3) { throw new RuntimeException('Give the reason.'); }
                lc8_tset($conn, $r, $r['status'], ['scheduled_at' => date('Y-m-d H:i:s', $when)]); lc8_tlog($conn, (int) $r['id'], 'tutor', null, 'rescheduled', date('d M Y H:i', $when) . ' · ' . $note);
                lc3_notify($conn, (int) $r['customer_id'], 'Tutoring session moved', $r['ref'] . ' is now on ' . date('d M Y H:i', $when) . ' (' . $note . '). If this time does not suit you, cancel it or contact RISE MOTIVE.', 'learn_tutor.php?id=' . (int) $r['id']);
                lc8_notify_staff($conn, 'Tutor moved ' . $r['ref'], date('d M Y H:i', $when) . ': ' . $note); $go($back, 'success', 'Moved; the learner was told.');
            }
            if ($r['status'] !== 'scheduled' || strtotime($r['scheduled_at']) > time()) { throw new RuntimeException('Mark the session as given after it took place.'); }
            if (mb_strlen($note) < 10) { throw new RuntimeException('Write what was covered (a few lines).'); }
            lc8_tset($conn, $r, 'delivered', ['delivered_at' => $now, 'tutor_notes' => $note]); lc8_tlog($conn, (int) $r['id'], 'tutor', null, 'delivered', $note);
            lc3_notify($conn, (int) $r['customer_id'], 'Please confirm your tutoring session', $r['ref'] . ': ' . $c['display'] . ' says the session took place. Confirm it and rate the tutor.', 'learn_tutor.php?id=' . (int) $r['id']);
            $go($back, 'success', 'Thank you. The learner confirms the session; then the amount is payable to you.');
        }
        if ($do === 'profile') {
            $g = function ($k, $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n) ?: null; };
            $head = $g('headline', 150); $bio = $g('bio', 3000); $qual = $g('qualifications', 2000); $exp = $g('experience', 3000); $aff = $g('affiliation', 200); $subj = $g('subjects', 255); $lang = $g('languages', 120);
            $modes = in_array($_POST['modes'] ?? '', ['online', 'face', 'both'], true) ? $_POST['modes'] : 'online'; $grp = !empty($_POST['group_ok']) ? 1 : 0; $loc = $g('location', 150); $av = $g('availability', 255);
            $photo = null; if (!empty($_FILES['photo']['name'])) { $photo = evidence_save($conn, $_FILES['photo'], null, ['image/jpeg' => 'jpg', 'image/png' => 'png'], 3 * 1048576); }
            $qv = (string) $qual === (string) $c['qualifications'] ? (int) $c['qual_verified'] : 0; $avf = (string) $aff === (string) $c['affiliation'] ? (int) $c['aff_verified'] : 0;
            $s = mysqli_prepare($conn, 'UPDATE lc_contributors SET headline = ?, bio = ?, qualifications = ?, experience = ?, affiliation = ?, subjects = ?, languages = ?, modes = ?, group_ok = ?, location = ?, availability = ?, qual_verified = ?, aff_verified = ?, photo_ref = COALESCE(?, photo_ref), updated_at = ? WHERE party_id = ?');
            mysqli_stmt_bind_param($s, 'ssssssssissiissi', $head, $bio, $qual, $exp, $aff, $subj, $lang, $modes, $grp, $loc, $av, $qv, $avf, $photo, $now, $pid); mysqli_stmt_execute($s);
            if (!empty($_POST['apply']) && $c['tutor_status'] === 'none' && in_array('tutor', $c['role_list'], true)) { mysqli_query($conn, "UPDATE lc_contributors SET tutor_status = 'pending' WHERE party_id = $pid"); lc8_notify_staff($conn, 'Tutor profile to approve', $c['display'] . ' asks to be listed as a tutor.'); }
            dl_audit($conn, 'tasker', $pid, 'lc_profile', 'RM Learning Centre profile updated' . ((int) $c['qual_verified'] > $qv || (int) $c['aff_verified'] > $avf ? ' (changed details wait for verification again)' : ''), null, 'tasker', $pid);
            $go($self . '?tab=profile', 'success', 'Saved.' . ((int) $c['qual_verified'] > $qv || (int) $c['aff_verified'] > $avf ? ' Changed qualifications / affiliation are hidden from learners until RISE MOTIVE verifies them again.' : ''));
        }
    } catch (RuntimeException $ex) { $go($back ?? $self, 'error', $ex->getMessage()); }
    $go($self, 'error', 'Unknown action.');
}

dlp_header('Learning work', $t);
portal_alerts();
$tab = (string) ($_GET['tab'] ?? 'work'); if (isset($_GET['a'])) { $tab = 'work'; }
$tabs = ['work' => ['journal-text', 'My learning work'], 'tutoring' => ['person-video3', 'Tutoring'], 'money' => ['cash-stack', 'Earnings'], 'profile' => ['person-badge', 'Profile for learners']];
if (!in_array('tutor', $c['role_list'], true)) { unset($tabs['tutoring']); } ?>
<h1 class="mb-1">RM Learning Centre</h1><p class="text-muted mb-2 small"><?= $e(lc8_roles_text($c)); ?></p>
<div class="d-flex flex-wrap gap-1 mb-3"><?php foreach ($tabs as $k => [$ic, $l]) { ?><a href="?tab=<?= $k; ?>" class="btn btn-sm <?= $tab === $k ? 'btn-primary' : 'btn-outline-primary'; ?>"><i class="bi bi-<?= $ic; ?>"></i> <?= $l; ?></a><?php } ?></div>
<?php
if (isset($_GET['a'])) {
    $a = lc8_assignment($conn, (int) $_GET['a'], $pid); if (!$a) { echo '<div class="alert alert-light">Not found.</div>'; portal_footer(); exit; }
    $vers = lc8_versions($conn, (int) $a['id']); $hist = lc8_history($conn, (int) $a['id']); ?>
<div class="card mb-3"><div class="card-body">
    <div class="d-flex justify-content-between flex-wrap gap-2"><h2 class="mb-0"><?= $e($a['title']); ?></h2><span class="badge bg-light text-dark border"><?= $e(LC8_STATUS[$a['status']]); ?></span></div>
    <div class="small text-muted mb-2"><?= $e($a['ref'] . ' · ' . LC8_WORK_KINDS[$a['kind']]); ?><?= $a['ctitle'] ? ' · ' . $e($a['ctitle']) : ''; ?> · deadline <b><?= $a['deadline'] ? date('d M Y H:i', strtotime($a['deadline'])) : '—'; ?></b></div>
    <div class="p-2 rounded mb-2 small" style="background:#EEF3FF"><b>Agreed payment:</b> <?= $e(lc8_pay_text($a)); ?><?= $a['conditions'] ? '<br><b>Conditions:</b> ' . $e($a['conditions']) : ''; ?><br>The amount becomes payable only when the work is approved after the academic and quality review.<?= $a['earned'] !== null ? '<br><b>Earned: ' . lc8_money($a['earned']) . '</b>' : ''; ?></div>
    <div class="small"><?= rc_render($a['brief']); ?></div>
    <?php if ($a['status'] === 'offered') { ?><form method="post" class="d-flex flex-wrap gap-1 mt-2"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $a['id']; ?>"><input name="note" class="form-control form-control-sm" style="max-width:320px" placeholder="Note (required to decline)"><button name="do" value="accept" class="btn btn-primary btn-sm">Accept the work</button><button name="do" value="decline" class="btn btn-outline-secondary btn-sm">Decline</button></form><?php } ?>
</div></div>
<?php $rev = array_values(array_filter($hist, function ($h) { return $h['to_status'] === 'revision'; })); if ($a['status'] === 'revision' && $rev) { ?><div class="alert small" style="background:#FFF0E6;color:#8A3305"><b>Revision requested:</b> <?= nl2br($e($rev[0]['comment'])); ?></div><?php } ?>
<?php if (in_array($a['status'], ['accepted', 'revision'], true)) { ?>
<form method="post" enctype="multipart/form-data" class="card mb-3"><div class="card-body"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="submit"><input type="hidden" name="id" value="<?= (int) $a['id']; ?>"><h2>Submit <?= $vers ? 'a new version' : 'the work'; ?></h2>
    <textarea name="note" rows="3" class="form-control form-control-sm mb-2" placeholder="What you are sending, what changed, links to shared folders …"></textarea>
    <input type="file" name="files[]" multiple class="form-control form-control-sm mb-1" aria-label="Files"><div class="small text-muted mb-2">Up to 5 files of 25 MB (PDF, Word, Excel, PowerPoint, pictures, ZIP, MP4, MP3).</div><button class="btn btn-primary btn-sm">Send for review</button></div></form><?php } ?>
<div class="row g-3"><div class="col-lg-6"><div class="card"><div class="card-body small"><h2>My versions</h2><?php foreach ($vers as $v) { ?><div class="border-bottom pb-1 mb-1"><b>Version <?= (int) $v['version']; ?></b> · <?= date('d M Y H:i', strtotime($v['submitted_at'])); ?><div><?= nl2br($e($v['note'])); ?></div><?php foreach ($v['files'] as $n => $f) { ?><a href="?file=<?= (int) $v['id']; ?>&n=<?= $n; ?>" class="me-2"><i class="bi bi-paperclip"></i> <?= $e($f['name']); ?></a><?php } ?></div><?php } if (!$vers) { echo '<div class="text-muted">Nothing sent yet.</div>'; } ?></div></div></div>
<div class="col-lg-6"><div class="card"><div class="card-body small"><h2>History</h2><?php foreach ($hist as $h) { ?><div class="border-bottom py-1"><span class="text-muted"><?= date('d M Y H:i', strtotime($h['at'])); ?></span> · <?= $e(['offered' => 'Given to you', 'accepted' => 'You accepted', 'declined' => 'You declined', 'submitted' => 'You submitted', 'academic_pass' => 'Academic review passed', 'academic_revision' => 'Revision asked (academic review)', 'quality_revision' => 'Revision asked (quality review)', 'approved' => 'Approved', 'cancelled' => 'Cancelled'][$h['action']] ?? $h['action']); ?><?= $h['comment'] && $h['action'] !== 'offered' ? '<div>' . nl2br($e($h['comment'])) . '</div>' : ''; ?></div><?php } ?></div></div></div></div>
<?php portal_footer(); exit; }

if ($tab === 'tutoring' && isset($tabs['tutoring'])) {
    $rs = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, c.name cname, c.phone cphone, l.first_name child FROM lc_tutor_requests r JOIN customers c ON c.id = r.customer_id LEFT JOIN lc_learners l ON l.id = r.learner_id AND r.learner_id > 0 WHERE r.party_id = $pid ORDER BY CASE r.status WHEN 'offered' THEN 0 WHEN 'scheduled' THEN 1 WHEN 'payment' THEN 2 WHEN 'delivered' THEN 3 ELSE 4 END, r.scheduled_at DESC LIMIT 200"), MYSQLI_ASSOC);
    if ($c['tutor_status'] !== 'approved') { echo '<div class="alert alert-light small">Your tutor profile is ' . ($c['tutor_status'] === 'pending' ? 'waiting for approval by RISE MOTIVE' : ($c['tutor_status'] === 'suspended' ? 'suspended' : 'not listed yet: complete "Profile for learners" and ask to be listed')) . '.</div>'; }
    foreach ($rs as $r) { $ref = lc8_tref((int) $r['id']); $past = $r['scheduled_at'] && strtotime($r['scheduled_at']) < time(); ?>
    <div class="card mb-2"><div class="card-body small">
        <div class="d-flex justify-content-between flex-wrap gap-2"><b><?= $e($ref . ' · ' . $r['subject']); ?></b><span><?= $e(LC8_T_STATUS[$r['status']]); ?></span></div>
        <div class="text-muted"><?= $e($r['child'] ?: $r['cname']); ?> · <?= $r['mode'] === 'face' ? 'face to face' . ($r['location'] ? ' at ' . $e($r['location']) : '') : 'online'; ?> · <?= (int) $r['group_size'] > 1 ? 'group of ' . (int) $r['group_size'] . ' · ' : ''; ?><?= (int) $r['minutes']; ?> min · <b><?= $r['scheduled_at'] ? date('D d M Y H:i', strtotime($r['scheduled_at'])) : ''; ?></b> · you earn <b><?= lc8_money($r['tutor_amount']); ?></b></div>
        <?= $r['topic'] ? '<div><b>Topic:</b> ' . $e($r['topic']) . '</div>' : ''; ?><div><b>What the learner needs:</b> <?= nl2br($e($r['challenge'])); ?></div>
        <?php if (in_array($r['status'], ['scheduled', 'payment'], true)) { ?><div><b>Learner phone:</b> <?= $r['status'] === 'scheduled' ? $e($r['cphone']) : 'shown once paid'; ?><?= $r['meeting'] ? ' · <b>Meeting:</b> ' . $e($r['meeting']) : ''; ?></div><?php } ?>
        <?php if ($r['status'] === 'offered') { ?><form method="post" class="d-flex flex-wrap gap-1 mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><input name="meeting" class="form-control form-control-sm" style="max-width:260px" placeholder="<?= $r['mode'] === 'face' ? 'Where we meet' : 'Meeting link (Meet, Zoom …)'; ?>"><button name="do" value="t_accept" class="btn btn-primary btn-sm">Accept this time</button><input name="note" class="form-control form-control-sm" style="max-width:220px" placeholder="Reason to decline"><button name="do" value="t_decline" class="btn btn-outline-secondary btn-sm">Decline</button></form><?php } ?>
        <?php if (in_array($r['status'], ['scheduled', 'payment'], true)) { ?><details class="mt-1"><summary class="text-muted">Meeting place / link · move the session</summary>
            <form method="post" class="d-flex gap-1 mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="t_meeting"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><input name="meeting" class="form-control form-control-sm" value="<?= $e($r['meeting']); ?>" placeholder="Link or place" required><button class="btn btn-outline-primary btn-sm">Send</button></form>
            <form method="post" class="d-flex flex-wrap gap-1 mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="t_move"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><input type="datetime-local" name="scheduled_at" class="form-control form-control-sm" style="max-width:220px" required><input name="note" class="form-control form-control-sm" style="max-width:260px" placeholder="Reason" required><button class="btn btn-outline-primary btn-sm">Move</button></form></details><?php } ?>
        <?php if ($r['status'] === 'scheduled' && $past) { ?><form method="post" class="mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="t_given"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><textarea name="note" rows="2" class="form-control form-control-sm mb-1" placeholder="What we covered, what the learner should practise" required></textarea><button class="btn btn-primary btn-sm">The session took place</button></form><?php } ?>
        <?= $r['status'] === 'cancelled' ? '<div class="text-muted">Cancelled: ' . $e($r['cancel_reason']) . '</div>' : ''; ?>
    </div></div>
    <?php } if (!$rs) { echo '<p class="text-muted">No tutoring session yet.</p>'; }
    portal_footer(); exit;
}
if ($tab === 'money') {
    $m = lc8_money_of($conn, $pid); ?>
<div class="row g-2 mb-3"><?php foreach (['Earned' => $m['earned'], 'Paid to me' => $m['paid'], 'Still owed' => $m['outstanding']] as $l => $v) { ?><div class="col-4"><div class="card"><div class="card-body py-2"><div class="small text-muted"><?= $l; ?></div><div class="fw-bold"><?= lc8_money($v); ?></div></div></div></div><?php } ?></div>
<div class="card mb-3"><div class="card-body p-0"><table class="table table-sm small mb-0"><thead><tr><th class="ps-3">Work / session</th><th>Approved</th><th class="text-end">Earned</th><th class="text-end pe-3">Paid</th></tr></thead><tbody><?php foreach ($m['items'] as $it) { ?><tr><td class="ps-3"><?= $e($it['ref'] . ' · ' . $it['what']); ?></td><td><?= $it['at'] ? date('d M Y', strtotime($it['at'])) : ''; ?></td><td class="text-end"><?= lc8_money($it['earned']); ?></td><td class="text-end pe-3"><?= lc8_money($it['paid']); ?></td></tr><?php } if (!$m['items']) { ?><tr><td colspan="4" class="text-center text-muted py-3">Nothing earned yet: work earns when it is approved, tutoring when the session is confirmed.</td></tr><?php } ?></tbody></table></div></div>
<h2>Payments</h2><div class="list-group mb-3"><?php foreach ($m['payments'] as $p) { ?><div class="list-group-item small d-flex justify-content-between"><span><?= date('d M Y', strtotime($p['paid_on'])); ?> · <?= $e($p['method']); ?> · reference <b><?= $e($p['reference']); ?></b></span><b><?= lc8_money($p['amount']); ?></b></div><?php } if (!$m['payments']) { echo '<div class="list-group-item small text-muted">No payment yet.</div>'; } ?></div>
<p class="small text-muted">A problem with a payment? Write to RISE MOTIVE with the reference (Support).</p>
<?php portal_footer(); exit; }
if ($tab === 'profile') { $pub = lc8_public($c); ?>
<form method="post" enctype="multipart/form-data" class="card mb-3"><div class="card-body small"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="profile">
    <p class="text-muted">Learners see this on your tutor profile and on the courses you prepared. <b>Qualifications and affiliation are shown only after RISE MOTIVE verifies them</b>; changing them hides them again until checked.</p>
    <div class="row g-2"><div class="col-md-8"><label class="form-label mb-0">Headline</label><input name="headline" class="form-control form-control-sm" value="<?= $e($c['headline']); ?>" placeholder="e.g. Accountant (CPA), 8 years teaching bookkeeping"></div>
    <div class="col-md-4"><label class="form-label mb-0">Photograph (JPG/PNG)</label><input type="file" name="photo" accept="image/jpeg,image/png" class="form-control form-control-sm"></div>
    <div class="col-12"><label class="form-label mb-0">About me</label><textarea name="bio" rows="3" class="form-control form-control-sm"><?= $e($c['bio']); ?></textarea></div>
    <div class="col-md-6"><label class="form-label mb-0">Qualifications <?= (int) $c['qual_verified'] ? '<span style="color:#0A7A4B">✓ verified</span>' : '<span class="text-muted">(not verified yet)</span>'; ?></label><textarea name="qualifications" rows="3" class="form-control form-control-sm"><?= $e($c['qualifications']); ?></textarea></div>
    <div class="col-md-6"><label class="form-label mb-0">Academic and professional experience</label><textarea name="experience" rows="3" class="form-control form-control-sm"><?= $e($c['experience']); ?></textarea></div>
    <div class="col-md-6"><label class="form-label mb-0">Institution / affiliation <?= (int) $c['aff_verified'] ? '<span style="color:#0A7A4B">✓ verified</span>' : '<span class="text-muted">(not verified yet)</span>'; ?></label><input name="affiliation" class="form-control form-control-sm" value="<?= $e($c['affiliation']); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Subjects I teach</label><input name="subjects" class="form-control form-control-sm" value="<?= $e($c['subjects']); ?>" placeholder="Accounting, Excel, Mathematics"></div>
    <div class="col-md-4"><label class="form-label mb-0">Languages</label><input name="languages" class="form-control form-control-sm" value="<?= $e($c['languages']); ?>" placeholder="Kinyarwanda, English, French"></div>
    <div class="col-md-4"><label class="form-label mb-0">Teaching</label><select name="modes" class="form-select form-select-sm"><?php foreach (['online' => 'Online', 'face' => 'Face to face', 'both' => 'Online and face to face'] as $k => $l) { ?><option value="<?= $k; ?>" <?= $c['modes'] === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
    <div class="col-md-4 d-flex align-items-end"><label><input type="checkbox" name="group_ok" value="1" <?= (int) $c['group_ok'] ? 'checked' : ''; ?>> I also teach groups</label></div>
    <div class="col-md-6"><label class="form-label mb-0">Where (face to face)</label><input name="location" class="form-control form-control-sm" value="<?= $e($c['location']); ?>" placeholder="Kigali, Gasabo"></div>
    <div class="col-md-6"><label class="form-label mb-0">Availability</label><input name="availability" class="form-control form-control-sm" value="<?= $e($c['availability']); ?>" placeholder="Weekdays after 17:00, Saturday mornings"></div></div>
    <?php if (in_array('tutor', $c['role_list'], true) && $c['tutor_status'] === 'none') { ?><label class="mt-2"><input type="checkbox" name="apply" value="1"> List me as a tutor (RISE MOTIVE checks my profile and sets my rate)</label><?php } ?>
    <div class="mt-2"><button class="btn btn-primary btn-sm">Save</button> <span class="text-muted">Tutor status: <?= $e(['none' => 'not listed', 'pending' => 'waiting for approval', 'approved' => 'approved', 'suspended' => 'suspended'][$c['tutor_status']]); ?><?= $c['rate_hour'] || $c['rate_session'] ? ' · rate ' . ($c['rate_session'] ? lc8_money($c['rate_session']) . ' / session' : lc8_money($c['rate_hour']) . ' / hour') . ' (RM commission ' . lc8_commission($conn, $c) . '%)' : ''; ?></span></div></div></form>
<?php portal_footer(); exit; }

$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, c.title ctitle FROM lc_assignments a LEFT JOIN lc_courses c ON c.id = a.course_id WHERE a.party_id = $pid ORDER BY CASE a.status WHEN 'offered' THEN 0 WHEN 'revision' THEN 1 WHEN 'accepted' THEN 2 WHEN 'submitted' THEN 3 WHEN 'quality' THEN 3 ELSE 4 END, a.deadline LIMIT 200"), MYSQLI_ASSOC); ?>
<div class="list-group mb-3"><?php foreach ($rows as $r) { $r['agreed'] = 0; $late = $r['deadline'] && strtotime($r['deadline']) < time() && in_array($r['status'], ['offered', 'accepted', 'revision'], true); ?>
<a href="?a=<?= (int) $r['id']; ?>" class="list-group-item list-group-item-action"><div class="d-flex justify-content-between gap-2 flex-wrap"><div><div class="fw-semibold"><?= $e($r['title']); ?></div><div class="small text-muted"><?= $e(lc8_ref((int) $r['id']) . ' · ' . LC8_STATUS[$r['status']]); ?><?= $r['ctitle'] ? ' · ' . $e($r['ctitle']) : ''; ?></div></div>
<div class="text-end small"><div class="<?= $late ? 'text-danger fw-bold' : ''; ?>">Deadline <?= $r['deadline'] ? date('d M Y', strtotime($r['deadline'])) : '—'; ?></div><div><?= $r['earned'] !== null ? 'Earned <b>' . lc8_money($r['earned']) . '</b>' : $e(lc8_pay_text($r)); ?></div></div></div></a><?php } if (!$rows) { echo '<div class="list-group-item text-muted">No learning work yet.</div>'; } ?></div>
<?php portal_footer();