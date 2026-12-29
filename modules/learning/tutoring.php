<?php
/**
 * NEW FILE: modules/learning/tutoring.php — TUTORING REQUESTS AND SESSIONS (spec 24 §8, batch 71).
 *   (default)  requests by status; reviews waiting for moderation; commission and cancellation settings
 *   ?id=ID     one request: choose the tutor, time and price (RM commission / tutor amount) → the tutor accepts in the
 *              RM Tasker portal → invoice → paid → scheduled → delivered → completed; reschedule, cancel, confirm,
 *              moderate the learner's rating, pay the tutor once completed.
 * learning.contributors to manage; learning.finance to pay; learning.settings for the defaults.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_work.php';
lcs_require($conn, 'contributors');
lc8_ensure($conn);
lc8_tsync($conn);
$self = 'tutoring.php'; $e = 'lc2_e';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0); $back = $id ? $self . '?id=' . $id : $self; $do = (string) ($_POST['do'] ?? '');
    if (!lcs_csrf_ok()) { lcs_go($back, 'error', 'The form expired.'); }
    $now = lc8_now(); $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 500);
    try {
        if ($do === 'settings') {
            if (!lcs_can($conn, 'settings')) { throw new RuntimeException('Only Learning Centre settings can change this.'); }
            lc_setting_set($conn, 'tutor_commission_pct', (string) max(0, min(100, (float) $_POST['commission']))); lc_setting_set($conn, 'tutor_cancel_hours', (string) max(0, (int) $_POST['cancel_hours']));
            lcs_go($self, 'success', 'Saved (applies to new offers).');
        }
        if ($do === 'review') {
            $st = ($_POST['decision'] ?? '') === 'approve' ? 'approved' : 'hidden'; mysqli_query($conn, "UPDATE lc_tutor_requests SET review_status = '$st' WHERE id = $id AND rating IS NOT NULL");
            lc8_tlog($conn, $id, 'staff', $LC2_ME, 'review_' . $st, null); lcs_go($self, 'success', $st === 'approved' ? 'The rating is shown on the tutor profile.' : 'Hidden.');
        }
        $r = lc8_request($conn, $id); if (!$r) { throw new RuntimeException('Not found.'); }
        if ($do === 'offer') {
            if (!in_array($r['status'], ['requested', 'offered'], true)) { throw new RuntimeException('A tutor can be chosen only before the booking is confirmed.'); }
            $pid = (int) $_POST['party_id']; $tu = lc8_contributor($conn, $pid); if (!lc8_is_tutor($tu) || $tu['tutor_status'] !== 'approved') { throw new RuntimeException('Choose an approved tutor.'); }
            $when = strtotime((string) $_POST['scheduled_at']); if (!$when || $when < time()) { throw new RuntimeException('Choose a time in the future.'); }
            $min = max(15, min(480, (int) $_POST['minutes'])); $price = max(0, round((float) $_POST['price'], 0)); $pct = max(0, min(100, (float) $_POST['commission_pct']));
            $tutorAmt = round($price * (100 - $pct) / 100, 0);
            lc8_tset($conn, $r, 'offered', ['party_id' => $pid, 'scheduled_at' => date('Y-m-d H:i:s', $when), 'minutes' => $min, 'price' => $price, 'commission_pct' => $pct, 'tutor_amount' => $tutorAmt]);
            lc8_tlog($conn, $id, 'staff', $LC2_ME, 'offered', $tu['display'] . ' · ' . date('d M Y H:i', $when) . ' · ' . $min . ' min · price ' . lc8_money($price) . ' (RM ' . lc8_money($price - $tutorAmt) . ', tutor ' . lc8_money($tutorAmt) . ')');
            lc8_notify_party($conn, $pid, $r['ref'], 'Tutoring request ' . $r['ref'] . ': ' . $r['subject'] . ' on ' . date('d M Y H:i', $when) . ' (' . $min . ' min), you earn ' . lc8_money($tutorAmt) . '. Please accept or decline.', 'tasker_learning.php?tab=tutoring');
            lcs_go($back, 'success', 'Offered to ' . $tu['display'] . ': waiting for the tutor.');
        }
        if ($do === 'reschedule') {
            if (!in_array($r['status'], ['payment', 'scheduled'], true)) { throw new RuntimeException('Only a booked session can be moved.'); }
            $when = strtotime((string) $_POST['scheduled_at']); if (!$when || $when < time()) { throw new RuntimeException('Choose a time in the future.'); } if (mb_strlen($note) < 3) { throw new RuntimeException('Give the reason.'); }
            lc8_tset($conn, $r, $r['status'], ['scheduled_at' => date('Y-m-d H:i:s', $when)]); lc8_tlog($conn, $id, 'staff', $LC2_ME, 'rescheduled', date('d M Y H:i', $when) . ' · ' . $note);
            lc3_notify($conn, (int) $r['customer_id'], 'Tutoring session moved', $r['ref'] . ' is now on ' . date('d M Y H:i', $when) . ': ' . $note, 'learn_tutor.php?id=' . $id);
            lc8_notify_party($conn, (int) $r['party_id'], $r['ref'], 'Session ' . $r['ref'] . ' moved to ' . date('d M Y H:i', $when) . ': ' . $note, 'tasker_learning.php?tab=tutoring');
            lcs_go($back, 'success', 'Moved; learner and tutor told.');
        }
        if ($do === 'complete') {
            if (!in_array($r['status'], ['delivered', 'scheduled'], true)) { throw new RuntimeException('Only a session that took place can be completed.'); }
            if ($r['status'] === 'scheduled' && strtotime($r['scheduled_at']) > time()) { throw new RuntimeException('The session has not taken place yet.'); }
            if (mb_strlen($note) < 3) { throw new RuntimeException('Say how it was confirmed (call with the learner, attendance …).'); }
            lc8_tset($conn, $r, 'completed', ['completed_at' => $now, 'completed_by' => 'staff']); lc8_tlog($conn, $id, 'staff', $LC2_ME, 'completed', $note);
            lc8_notify_party($conn, (int) $r['party_id'], $r['ref'], 'Session ' . $r['ref'] . ' is confirmed as completed: ' . lc8_money($r['tutor_amount']) . ' is now payable to you.', 'tasker_learning.php?tab=money');
            lcs_go($back, 'success', 'Completed: the tutor amount is now payable.');
        }
        if ($do === 'cancel') {
            if (in_array($r['status'], ['completed', 'cancelled'], true)) { throw new RuntimeException('This request is closed.'); } if (mb_strlen($note) < 3) { throw new RuntimeException('Give the reason.'); }
            lc8_tset($conn, $r, 'cancelled', ['cancelled_at' => $now, 'cancelled_by' => 'staff', 'cancel_reason' => $note]); lc8_tlog($conn, $id, 'staff', $LC2_ME, 'cancelled', $note);
            lc3_notify($conn, (int) $r['customer_id'], 'Tutoring request cancelled', $r['ref'] . ': ' . $note, 'learn_tutor.php?id=' . $id);
            if ($r['party_id']) { lc8_notify_party($conn, (int) $r['party_id'], $r['ref'], 'Tutoring ' . $r['ref'] . ' was cancelled: ' . $note, 'tasker_learning.php?tab=tutoring'); }
            lcs_go($back, 'success', 'Cancelled.' . ($r['sale_id'] ? ' Handle the invoice RM' . str_pad((string) $r['sale_id'], 6, '0', STR_PAD_LEFT) . ' in Sales (cancel it, or refund if paid).' : ''));
        }
        if ($do === 'pay') {
            if (!lcs_can($conn, 'finance')) { throw new RuntimeException('Only Learning Centre finance records payments.'); }
            lc8_pay($conn, (int) $r['party_id'], 'session', $id, round((float) str_replace(',', '', (string) $_POST['amount']), 2), (string) $_POST['paid_on'], (string) $_POST['method'], (string) $_POST['reference'], (int) $_POST['fund_id'], $LC2_ME);
            lcs_go($back, 'success', 'Payment recorded and posted to Transactions.');
        }
    } catch (RuntimeException $ex) { lcs_go($back, 'error', $ex->getMessage()); }
    lcs_go($back, 'error', 'Unknown action.');
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'contributors.php');
echo '<div class="d-flex gap-1 mb-2 small"><a href="contributors.php" class="btn btn-sm btn-outline-primary">Learning work</a><a href="contributors.php?view=people" class="btn btn-sm btn-outline-primary">Contributors &amp; tutors</a><a href="tutoring.php" class="btn btn-sm btn-primary">Tutoring requests</a></div>';
$who = function ($r) use ($e) { return $r['child'] ? $e($r['child']) . ' <span class="text-muted">(child of ' . $e($r['cname']) . ')</span>' : $e($r['cname']); };
if (isset($_GET['id'])) {
    $r = lc8_request($conn, (int) $_GET['id']); if (!$r) { echo '<div class="alert alert-light">Not found.</div>'; include __DIR__ . '/../../includes/footer.php'; exit; }
    $tu = $r['party_id'] ? lc8_contributor($conn, (int) $r['party_id']) : null; $id = (int) $r['id'];
    $log = mysqli_fetch_all(mysqli_query($conn, "SELECT l.*, u.names uname FROM lc_tutor_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.request_id = $id ORDER BY l.id DESC"), MYSQLI_ASSOC);
    $tutors = lc8_tutors($conn); usort($tutors, function ($a, $b) use ($r) { $m = function ($t) use ($r) { return stripos((string) $t['subjects'], $r['subject']) !== false ? 0 : 1; }; return $m($a) <=> $m($b); });
    $pref = $r['preferred_party'] ? lc8_contributor($conn, (int) $r['preferred_party']) : null; ?>
<div class="d-flex justify-content-between align-items-center mb-1"><h5 class="mb-0"><?= $e($r['ref'] . ' · ' . $r['subject']); ?></h5><span class="badge bg-light text-dark border"><?= $e(LC8_T_STATUS[$r['status']]); ?></span></div>
<div class="small text-muted mb-2"><?= $who($r); ?> · <?= $e($r['cphone']); ?> · <?= $e(LC8_T_KINDS[$r['kind']] ?? $r['kind']); ?> · <?= $r['mode'] === 'face' ? 'face to face' . ($r['location'] ? ' at ' . $e($r['location']) : '') : 'online'; ?> · <?= (int) $r['group_size'] > 1 ? 'group of ' . (int) $r['group_size'] : 'individual'; ?> · <?= (int) $r['minutes']; ?> min<?= $r['preferred_at'] ? ' · wishes ' . date('d M Y H:i', strtotime($r['preferred_at'])) : ''; ?><?= $pref ? ' · prefers ' . $e($pref['display']) : ''; ?></div>
<div class="row g-2"><div class="col-lg-7">
<div class="card border-0 shadow-sm mb-2"><div class="card-body small"><?= $r['topic'] ? '<div><b>Topic:</b> ' . $e($r['topic']) . '</div>' : ''; ?><div><b>Challenge:</b> <?= nl2br($e($r['challenge'])); ?></div>
    <?php if ($tu) { ?><div class="mt-1"><b>Tutor:</b> <a href="contributors.php?party=<?= (int) $tu['party_id']; ?>"><?= $e($tu['display']); ?></a> · <?= $r['scheduled_at'] ? date('d M Y H:i', strtotime($r['scheduled_at'])) : ''; ?> · price <?= lc8_money($r['price']); ?> = RM <?= lc8_money((float) $r['price'] - (float) $r['tutor_amount']); ?> + tutor <?= lc8_money($r['tutor_amount']); ?><?= $r['sale_id'] ? ' · invoice <a href="../sales/invoice.php?id=' . (int) $r['sale_id'] . '">RM' . str_pad((string) $r['sale_id'], 6, '0', STR_PAD_LEFT) . '</a>' : ''; ?><?= $r['meeting'] ? ' · ' . $e($r['meeting']) : ''; ?></div><?php } ?>
    <?= $r['tutor_notes'] ? '<div class="mt-1"><b>Tutor notes:</b> ' . nl2br($e($r['tutor_notes'])) . '</div>' : ''; ?><?= $r['cancel_reason'] ? '<div class="mt-1"><b>Cancelled</b> by ' . $e($r['cancelled_by']) . ': ' . $e($r['cancel_reason']) . ((int) $r['late_cancel'] ? ' <b style="color:#8A3305">(late: decide any refund)</b>' : '') . '</div>' : ''; ?>
    <?= $r['rating'] ? '<div class="mt-1"><b>Rating:</b> ' . str_repeat('★', (int) $r['rating']) . ' ' . $e($r['review']) . ' <span class="text-muted">(' . $e($r['review_status']) . ')</span></div>' : ''; ?></div></div>
<?php if (in_array($r['status'], ['requested', 'offered'], true)) { $t0 = $tu ?: ($pref ?: ($tutors[0] ?? null)); ?>
<form method="post" class="card border-0 shadow-sm mb-2"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="offer"><input type="hidden" name="id" value="<?= $id; ?>"><h6><?= $r['status'] === 'offered' ? 'Change the offer' : 'Choose the tutor, time and price'; ?></h6>
    <?php if (!$tutors) { echo '<div class="text-muted">No approved tutor yet (Contributors &amp; tutors).</div>'; } else { ?>
    <div class="row g-1"><div class="col-md-6"><label class="form-label mb-0">Tutor</label><select name="party_id" class="form-select form-select-sm" data-no-search><?php foreach ($tutors as $t) { $sp = lc8_price($t, (int) $r['minutes'], (int) $r['group_size']); ?><option value="<?= (int) $t['party_id']; ?>" data-price="<?= $sp; ?>" data-pct="<?= lc8_commission($conn, $t); ?>" <?= $t0 && (int) $t0['party_id'] === (int) $t['party_id'] ? 'selected' : ''; ?>><?= $e($t['display'] . ' · ' . ($t['subjects'] ?: '') . ' · ' . lc8_money($sp)); ?></option><?php } ?></select></div>
    <div class="col-md-3"><label class="form-label mb-0">Time</label><input type="datetime-local" name="scheduled_at" class="form-control form-control-sm" value="<?= $e(date('Y-m-d\TH:i', strtotime($r['scheduled_at'] ?: ($r['preferred_at'] ?: '+2 days 10:00')))); ?>" required></div><div class="col-md-3"><label class="form-label mb-0">Minutes</label><input type="number" name="minutes" min="15" max="480" value="<?= (int) $r['minutes']; ?>" class="form-control form-control-sm"></div>
    <?php $t1 = $t0 ?: $tutors[0]; ?><div class="col-md-3"><label class="form-label mb-0">Price (RWF)</label><input type="number" name="price" min="0" value="<?= $e($r['price'] ?? lc8_price($t1, (int) $r['minutes'], (int) $r['group_size'])); ?>" class="form-control form-control-sm"></div><div class="col-md-3"><label class="form-label mb-0">RM commission %</label><input type="number" name="commission_pct" min="0" max="100" step="0.5" value="<?= $e($r['commission_pct'] ?? lc8_commission($conn, $t1)); ?>" class="form-control form-control-sm"></div>
    <div class="col-md-6 d-flex align-items-end"><button class="btn btn-primary btn-sm">Offer to the tutor</button></div></div>
    <script>(function(){var f=document.currentScript.closest('form'),s=f.party_id;s.addEventListener('change',function(){var o=s.options[s.selectedIndex];f.price.value=o.dataset.price;f.commission_pct.value=o.dataset.pct;});})();</script><?php } ?></div></form><?php } ?>
<?php if (in_array($r['status'], ['payment', 'scheduled'], true)) { ?><form method="post" class="card border-0 shadow-sm mb-2"><div class="card-body small d-flex flex-wrap gap-1 align-items-end"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="reschedule"><input type="hidden" name="id" value="<?= $id; ?>"><div><label class="form-label mb-0">Move to</label><input type="datetime-local" name="scheduled_at" class="form-control form-control-sm" required></div><input name="note" class="form-control form-control-sm" style="max-width:280px" placeholder="Reason" required><button class="btn btn-outline-primary btn-sm">Reschedule</button></div></form><?php } ?>
<?php if ($r['status'] === 'delivered' || ($r['status'] === 'scheduled' && strtotime($r['scheduled_at']) < time())) { ?><form method="post" class="card border-0 shadow-sm mb-2"><div class="card-body small d-flex gap-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="complete"><input type="hidden" name="id" value="<?= $id; ?>"><input name="note" class="form-control form-control-sm" placeholder="How it was confirmed (the learner did not answer, call …)" required><button class="btn btn-primary btn-sm text-nowrap">Confirm completed</button></div></form><?php } ?>
<?php if (!in_array($r['status'], ['completed', 'cancelled'], true)) { ?><details class="small mb-2"><summary class="text-muted">Cancel this request</summary><form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="cancel"><input type="hidden" name="id" value="<?= $id; ?>"><input name="note" class="form-control form-control-sm" placeholder="Reason" required><button class="btn btn-outline-danger btn-sm">Cancel</button></form></details><?php } ?>
<?php if ($r['status'] === 'completed' && lcs_can($conn, 'finance')) { $m = lc8_money_of($conn, (int) $r['party_id']); $it = array_values(array_filter($m['items'], function ($x) use ($id) { return $x['type'] === 'session' && $x['id'] === $id; }))[0] ?? null; if ($it && $it['earned'] - $it['paid'] > 0.001) { $funds = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM funds ORDER BY id'), MYSQLI_ASSOC); ?>
<form method="post" class="card border-0 shadow-sm mb-2"><div class="card-body small row g-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="pay"><input type="hidden" name="id" value="<?= $id; ?>"><h6>Pay the tutor (owed <?= lc8_money($it['earned'] - $it['paid']); ?>)</h6>
    <div class="col-md-2"><input name="amount" class="form-control form-control-sm" value="<?= $e($it['earned'] - $it['paid']); ?>" aria-label="Amount"></div><div class="col-md-2"><input type="date" name="paid_on" value="<?= date('Y-m-d'); ?>" class="form-control form-control-sm" aria-label="Date"></div><div class="col-md-2"><select name="method" class="form-select form-select-sm" aria-label="Method"><?php foreach (LC8_PAY_METHODS as $x) { echo '<option>' . $x . '</option>'; } ?></select></div>
    <div class="col-md-2"><input name="reference" class="form-control form-control-sm" placeholder="Reference" required></div><div class="col-md-2"><select name="fund_id" class="form-select form-select-sm" aria-label="Fund" required><option value="">Fund…</option><?php foreach ($funds as $f) { ?><option value="<?= (int) $f['id']; ?>"><?= $e($f['name']); ?></option><?php } ?></select></div><div class="col-md-2"><button class="btn btn-primary btn-sm w-100">Record</button></div></div></form><?php } } ?>
</div><div class="col-lg-5"><div class="card border-0 shadow-sm"><div class="card-body small"><h6>History</h6><?php foreach ($log as $h) { ?><div class="border-bottom py-1"><span class="text-muted"><?= date('d M Y H:i', strtotime($h['at'])); ?></span> · <b><?= $e(str_replace('_', ' ', $h['action'])); ?></b> · <?= $e($h['uname'] ?? $h['actor']); ?><?= $h['note'] ? '<div>' . $e($h['note']) . '</div>' : ''; ?></div><?php } ?></div></div></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }

$st = isset(LC8_T_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, c.name cname, l.first_name child FROM lc_tutor_requests r JOIN customers c ON c.id = r.customer_id LEFT JOIN lc_learners l ON l.id = r.learner_id AND r.learner_id > 0" . ($st ? " WHERE r.status = '$st'" : " WHERE r.status NOT IN ('completed', 'cancelled')") . " ORDER BY CASE r.status WHEN 'requested' THEN 0 WHEN 'delivered' THEN 1 WHEN 'offered' THEN 2 ELSE 3 END, COALESCE(r.scheduled_at, r.created_at) LIMIT 300"), MYSQLI_ASSOC);
$reviews = mysqli_fetch_all(mysqli_query($conn, "SELECT id, party_id, rating, review FROM lc_tutor_requests WHERE rating IS NOT NULL AND review_status = 'pending' ORDER BY id LIMIT 50"), MYSQLI_ASSOC); ?>
<div class="d-flex flex-wrap gap-1 mb-2 small"><a href="?" class="btn btn-sm <?= $st === '' ? 'btn-secondary' : 'btn-outline-secondary'; ?>">Open</a><?php foreach (LC8_T_STATUS as $k => $l) { ?><a href="?status=<?= $k; ?>" class="btn btn-sm <?= $st === $k ? 'btn-secondary' : 'btn-outline-secondary'; ?>"><?= $l; ?></a><?php } ?></div>
<div class="card border-0 shadow-sm mb-2"><div class="card-body p-0"><table class="table table-sm small mb-0 align-middle"><thead><tr><th class="ps-3">Request</th><th>Learner</th><th>Tutor</th><th>When</th><th class="text-end">Price</th><th class="pe-3">Status</th></tr></thead><tbody>
<?php foreach ($rows as $r) { $tu = $r['party_id'] ? lc8_contributor($conn, (int) $r['party_id']) : null; ?><tr><td class="ps-3"><a href="?id=<?= (int) $r['id']; ?>"><?= $e(lc8_tref((int) $r['id']) . ' · ' . $r['subject']); ?></a></td><td><?= $who($r); ?></td><td><?= $e($tu['display'] ?? '—'); ?></td><td><?= $r['scheduled_at'] ? date('d M Y H:i', strtotime($r['scheduled_at'])) : ($r['preferred_at'] ? 'wishes ' . date('d M', strtotime($r['preferred_at'])) : '—'); ?></td><td class="text-end"><?= $r['price'] !== null ? lc8_money($r['price']) : ''; ?></td><td class="pe-3"><?= $e(LC8_T_STATUS[$r['status']]); ?></td></tr><?php } ?>
<?php if (!$rows) { ?><tr><td colspan="6" class="text-center text-muted py-3">Nothing here.</td></tr><?php } ?></tbody></table></div></div>
<?php if ($reviews) { ?><div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Ratings to moderate</h6><?php foreach ($reviews as $v) { $tu = lc8_contributor($conn, (int) $v['party_id']); ?><form method="post" class="d-flex justify-content-between border-bottom py-1 gap-2"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="review"><input type="hidden" name="id" value="<?= (int) $v['id']; ?>"><span><b><?= $e($tu['display'] ?? '?'); ?></b> <?= str_repeat('★', (int) $v['rating']); ?> <?= $e($v['review']); ?></span><span class="text-nowrap"><button name="decision" value="approve" class="btn btn-primary btn-sm py-0">Show</button> <button name="decision" value="hide" class="btn btn-outline-secondary btn-sm py-0">Hide</button></span></form><?php } ?></div></div><?php } ?>
<?php if (lcs_can($conn, 'settings')) { ?><form method="post" class="small d-flex flex-wrap gap-1 align-items-end"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="settings"><div><label class="form-label mb-0">Default RM commission %</label><input type="number" name="commission" min="0" max="100" step="0.5" value="<?= lc8_commission($conn, null); ?>" class="form-control form-control-sm"></div><div><label class="form-label mb-0">Late cancellation (hours before)</label><input type="number" name="cancel_hours" min="0" value="<?= lc8_late_hours($conn); ?>" class="form-control form-control-sm"></div><button class="btn btn-outline-primary btn-sm">Save</button></form><?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>