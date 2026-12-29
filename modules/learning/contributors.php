<?php
/**
 * NEW FILE: modules/learning/contributors.php — CONTRIBUTORS, TUTORS AND LEARNING WORK (spec 24 §6–7, §13; batch 71).
 *   (default)       learning work: assignments by status, new assignment
 *   ?view=people    contributors and tutors (RM Taskers with learning roles); add a Tasker
 *   ?party=ID       one person: roles, profile, verification of qualifications / affiliation, tutor approval and rates, money
 *   ?a=ID           one assignment: brief, versions and files, history, academic review → quality review → approval, payments
 *   ?file=V&n=I     a file of a submitted version
 * learning.contributors to manage; learning.review for the reviews (the quality review by another person unless
 * Administrator); learning.finance to record payments.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_work.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
lcs_require($conn, 'contributors');
lc8_ensure($conn);
$self = 'contributors.php';
$e = 'lc2_e';
if (isset($_GET['file'])) {
    $v = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_assignment_versions WHERE id = ' . (int) $_GET['file']));
    $f = $v ? (json_decode((string) $v['files'], true) ?: [])[(int) ($_GET['n'] ?? 0)] ?? null : null;
    if (!$f || !preg_match('/^db:\d+$/', $f['ref'])) { http_response_code(404); exit('Not found'); }
    evidence_output($conn, $f['ref'], pathinfo($f['name'], PATHINFO_FILENAME), null, true); exit;
}
if (isset($_GET['photo'])) { $c = lc8_contributor($conn, (int) $_GET['photo']); if (!$c || !$c['photo_ref']) { http_response_code(404); exit; } evidence_output($conn, $c['photo_ref'], 'photo'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? ''); $back = (string) ($_POST['back'] ?? $self);
    if (!preg_match('/^contributors\.php(\?[\w=&%.-]*)?$/', $back)) { $back = $self; }
    if (!lcs_csrf_ok()) { lcs_go($back, 'error', 'The form expired.'); }
    $t = function ($k, $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
    $now = lc8_now();
    try {
        if ($do === 'add_person') {
            $pid = (int) ($_POST['party_id'] ?? 0);
            if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM business_parties bp JOIN dl_taskers t ON t.party_id = bp.id WHERE bp.id = $pid AND bp.type = 'Tasker'"))) { throw new RuntimeException('Choose an RM Tasker (register the person in RM Taskers first).'); }
            if (lc8_contributor($conn, $pid)) { lcs_go($self . '?party=' . $pid, 'success', 'Already a contributor.'); }
            $roles = implode(',', array_values(array_intersect(array_keys(LC8_ROLES), (array) ($_POST['roles'] ?? [])))); if ($roles === '') { throw new RuntimeException('Choose at least one role.'); }
            $s = mysqli_prepare($conn, 'INSERT INTO lc_contributors (party_id, roles, created_by, created_at) VALUES (?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'isis', $pid, $roles, $LC2_ME, $now); mysqli_stmt_execute($s);
            lc_audit($conn, 'lc_contributor_added', 'business_party', $pid, $roles);
            lc8_notify_party($conn, $pid, 'RM Learning Centre', 'You can now receive RM Learning Centre work (' . str_replace(',', ', ', $roles) . '). Sign in with your RM Tasker ID → Learning work.');
            lcs_go($self . '?party=' . $pid, 'success', 'Added. The person finds the work under Learning work in the RM Tasker portal.');
        }
        if ($do === 'save_person') {
            $pid = (int) $_POST['party_id']; $c = lc8_contributor($conn, $pid); if (!$c) { throw new RuntimeException('Not found.'); }
            $roles = implode(',', array_values(array_intersect(array_keys(LC8_ROLES), (array) ($_POST['roles'] ?? [])))); if ($roles === '') { throw new RuntimeException('Choose at least one role.'); }
            $st = in_array($_POST['status'] ?? '', ['active', 'paused', 'ended'], true) ? $_POST['status'] : 'active';
            $ts = in_array($_POST['tutor_status'] ?? '', ['none', 'pending', 'approved', 'suspended'], true) ? $_POST['tutor_status'] : 'none';
            if ($ts === 'approved' && strpos($roles, 'tutor') === false) { throw new RuntimeException('Give the Tutor role before approving as a tutor.'); }
            $rh = $_POST['rate_hour'] !== '' ? max(0, (float) $_POST['rate_hour']) : null; $rs = $_POST['rate_session'] !== '' ? max(0, (float) $_POST['rate_session']) : null;
            if ($ts === 'approved' && !$rh && !$rs) { throw new RuntimeException('An approved tutor needs an hourly or a session rate.'); }
            $cp = $_POST['commission_pct'] !== '' ? max(0, min(100, (float) $_POST['commission_pct'])) : null;
            $qv = !empty($_POST['qual_verified']) && trim((string) $c['qualifications']) !== '' ? 1 : 0; $av = !empty($_POST['aff_verified']) && trim((string) $c['affiliation']) !== '' ? 1 : 0;
            $vb = ($qv && !(int) $c['qual_verified']) || ($av && !(int) $c['aff_verified']) ? $LC2_ME : ($qv || $av ? $c['verified_by'] : null); $va = $vb === $LC2_ME && $vb !== $c['verified_by'] ? $now : ($qv || $av ? $c['verified_at'] : null);
            $s = mysqli_prepare($conn, 'UPDATE lc_contributors SET roles = ?, status = ?, tutor_status = ?, rate_hour = ?, rate_session = ?, commission_pct = ?, qual_verified = ?, aff_verified = ?, verified_by = ?, verified_at = ?, updated_at = ? WHERE party_id = ?');
            mysqli_stmt_bind_param($s, 'sssdddiiissi', $roles, $st, $ts, $rh, $rs, $cp, $qv, $av, $vb, $va, $now, $pid); mysqli_stmt_execute($s);
            lc_audit($conn, 'lc_contributor_changed', 'business_party', $pid, ['roles' => $roles, 'status' => $st, 'tutor' => $ts, 'qual_verified' => $qv, 'aff_verified' => $av, 'rate_hour' => $rh, 'rate_session' => $rs]);
            if ($ts === 'approved' && $c['tutor_status'] !== 'approved') { lc8_notify_party($conn, $pid, 'RM Learning Centre', 'You are approved as an RM Learning Centre tutor: learners can now see your profile and request you.', 'tasker_learning.php?tab=tutoring'); }
            lcs_go($self . '?party=' . $pid, 'success', 'Saved.');
        }
        if ($do === 'new_work') {
            $pid = (int) $_POST['party_id']; $c = lc8_contributor($conn, $pid); if (!$c || $c['status'] !== 'active') { throw new RuntimeException('Choose an active contributor.'); }
            $title = $t('title', 200); if (mb_strlen($title) < 4) { throw new RuntimeException('Give the work a title.'); }
            $kind = isset(LC8_WORK_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'assignment'; $model = isset(LC8_PAY_MODELS[$_POST['pay_model'] ?? '']) ? $_POST['pay_model'] : 'fixed';
            $cid = (int) ($_POST['course_id'] ?? 0) ?: null; if ($cid && !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_courses WHERE id = $cid"))) { $cid = null; }
            $dl = $t('deadline', 20); $dl = $dl !== '' && strtotime($dl) ? date('Y-m-d H:i:s', strtotime($dl)) : null; if ($dl && $dl < $now) { throw new RuntimeException('The deadline is in the past.'); }
            $units = $model === 'unit' ? max(0, (int) $_POST['units']) : null; $rate = $model === 'unit' ? max(0, (float) $_POST['rate']) : null; $amt = $model !== 'unit' ? max(0, (float) $_POST['amount']) : null;
            if ($model === 'unit' && (!$units || !$rate)) { throw new RuntimeException('Give the number of units and the rate per unit.'); }
            $ul = $model === 'unit' ? ($t('unit_label', 40) ?: 'unit') : null; $cond = $t('conditions', 500) ?: null; $brief = rc_clean((string) ($_POST['brief'] ?? ''));
            if (mb_strlen(trim(strip_tags($brief))) < 10) { throw new RuntimeException('Describe the work (the brief).'); }
            $s = mysqli_prepare($conn, "INSERT INTO lc_assignments (party_id, title, kind, course_id, brief, deadline, pay_model, unit_label, units, rate, amount, conditions, status, assigned_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'offered', ?, ?)");
            mysqli_stmt_bind_param($s, 'ississssiddsis', $pid, $title, $kind, $cid, $brief, $dl, $model, $ul, $units, $rate, $amt, $cond, $LC2_ME, $now); mysqli_stmt_execute($s); $aid = (int) mysqli_insert_id($conn);
            lc8_log($conn, $aid, 'staff', $LC2_ME, 'offered', null, 'offered', lc8_pay_text(lc8_assignment($conn, $aid)) . ($cond ? ' · ' . $cond : ''));
            lc8_notify_party($conn, $pid, lc8_ref($aid), 'New RM Learning Centre work: "' . $title . '"' . ($dl ? ', deadline ' . date('d M Y', strtotime($dl)) : '') . '. Please accept or decline it.', 'tasker_learning.php?a=' . $aid);
            lcs_go($self . '?a=' . $aid, 'success', 'Sent to the contributor.');
        }
        if (in_array($do, ['academic_pass', 'revision', 'approve', 'cancel'], true)) {
            $a = lc8_assignment($conn, (int) $_POST['id']); if (!$a) { throw new RuntimeException('Not found.'); } $back = $self . '?a=' . (int) $a['id']; $cm = $t('comment', 3000);
            if ($do === 'cancel') {
                if (in_array($a['status'], ['approved', 'cancelled', 'declined'], true)) { throw new RuntimeException('This work is closed.'); } if (mb_strlen($cm) < 5) { throw new RuntimeException('Give the reason.'); }
                lc8_move($conn, $a, 'cancelled', 'staff', $LC2_ME, 'cancelled', $cm); lc8_notify_party($conn, (int) $a['party_id'], $a['ref'], 'The work "' . $a['title'] . '" was cancelled: ' . $cm);
                lcs_go($back, 'success', 'Cancelled (nothing becomes payable).');
            }
            if (!lcs_can($conn, 'review')) { throw new RuntimeException('Only reviewers review learning work.'); }
            if ($do === 'revision') {
                if (!in_array($a['status'], ['submitted', 'quality'], true)) { throw new RuntimeException('Nothing to review.'); } if (mb_strlen($cm) < 5) { throw new RuntimeException('Say what must change.'); }
                lc8_move($conn, $a, 'revision', 'staff', $LC2_ME, $a['status'] === 'submitted' ? 'academic_revision' : 'quality_revision', $cm);
                lc8_notify_party($conn, (int) $a['party_id'], $a['ref'], 'Revision requested on "' . $a['title'] . '": ' . mb_substr($cm, 0, 200), 'tasker_learning.php?a=' . (int) $a['id']);
                lcs_go($back, 'success', 'Sent back for revision.');
            }
            if ($do === 'academic_pass') {
                if ($a['status'] !== 'submitted') { throw new RuntimeException('Nothing to review.'); }
                lc8_move($conn, $a, 'quality', 'staff', $LC2_ME, 'academic_pass', $cm ?: null, ['academic_by' => $LC2_ME, 'academic_at' => $now]); lcs_go($back, 'success', 'Academic review passed: now the quality review.');
            }
            if ((int) $a['academic_by'] === $LC2_ME && !$LC2_ADMIN) { throw new RuntimeException('Another reviewer does the quality review.'); }
            $earned = lc8_approve($conn, $a, $LC2_ME, (int) ($_POST['approved_units'] ?? 0), $cm);
            lcs_go($back, 'success', 'Approved: ' . lc8_money($earned) . ' is now payable.');
        }
        if ($do === 'pay') {
            if (!lcs_can($conn, 'finance')) { throw new RuntimeException('Only Learning Centre finance records payments.'); }
            [$type, $iid] = explode(':', (string) $_POST['item'] . ':0'); $pid = (int) $_POST['party_id'];
            lc8_pay($conn, $pid, $type === 'session' ? 'session' : 'assignment', (int) $iid, round((float) str_replace(',', '', (string) $_POST['amount']), 2), (string) $_POST['paid_on'], (string) $_POST['method'], (string) $_POST['reference'], (int) $_POST['fund_id'], $LC2_ME);
            lcs_go($back, 'success', 'Payment recorded and posted to Transactions.');
        }
    } catch (RuntimeException $ex) { lcs_go($back, 'error', $ex->getMessage()); }
    lcs_go($self, 'error', 'Unknown action.');
}

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'contributors.php');
$sub = function ($active) use ($self) { echo '<div class="d-flex gap-1 mb-2 small">'; foreach (['work' => 'Learning work', 'people' => 'Contributors & tutors', 'tutoring' => 'Tutoring requests'] as $k => $l) { $u = $k === 'tutoring' ? 'tutoring.php' : $self . ($k === 'people' ? '?view=people' : ''); echo '<a href="' . $u . '" class="btn btn-sm ' . ($active === $k ? 'btn-primary' : 'btn-outline-primary') . '">' . $l . '</a>'; } echo '</div>'; };
$funds = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, code, name FROM funds ORDER BY id'), MYSQLI_ASSOC);
$moneyBox = function (int $pid, string $back) use ($conn, $funds, $e) {
    $m = lc8_money_of($conn, $pid); ?>
    <div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Money</h6>
    <div class="mb-1">Earned <b><?= lc8_money($m['earned']); ?></b> · paid <b><?= lc8_money($m['paid']); ?></b> · still owed <b style="color:#8A3305"><?= lc8_money($m['outstanding']); ?></b></div>
    <table class="table table-sm mb-1"><thead><tr><th>Item</th><th class="text-end">Earned</th><th class="text-end">Paid</th></tr></thead><tbody><?php foreach ($m['items'] as $it) { ?><tr><td><?= $e($it['ref'] . ' · ' . $it['what']); ?></td><td class="text-end"><?= lc8_money($it['earned']); ?></td><td class="text-end"><?= lc8_money($it['paid']); ?></td></tr><?php } if (!$m['items']) { ?><tr><td colspan="3" class="text-muted">Nothing earned yet (only approved work and completed sessions earn).</td></tr><?php } ?></tbody></table>
    <?php if ($m['payments']) { ?><div class="text-muted">Payments: <?php foreach ($m['payments'] as $p) { echo $e(date('d M Y', strtotime($p['paid_on'])) . ' ' . lc8_money($p['amount']) . ' (' . $p['method'] . ', ' . $p['reference'] . ', transaction #' . (int) $p['transaction_id'] . ')') . '; '; } ?></div><?php } ?>
    <?php $open = array_filter($m['items'], function ($it) { return $it['earned'] - $it['paid'] > 0.001; }); if ($open && lcs_can($conn, 'finance')) { ?>
    <form method="post" class="row g-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="pay"><input type="hidden" name="party_id" value="<?= $pid; ?>"><input type="hidden" name="back" value="<?= $e($back); ?>">
        <div class="col-12"><select name="item" class="form-select form-select-sm" aria-label="For" required><?php foreach ($open as $it) { ?><option value="<?= $it['type'] . ':' . $it['id']; ?>"><?= $e($it['ref'] . ' · owed ' . lc8_money($it['earned'] - $it['paid'])); ?></option><?php } ?></select></div>
        <div class="col-6"><input name="amount" class="form-control form-control-sm" placeholder="Amount" required></div><div class="col-6"><input type="date" name="paid_on" value="<?= date('Y-m-d'); ?>" class="form-control form-control-sm" aria-label="Paid on"></div>
        <div class="col-6"><select name="method" class="form-select form-select-sm" aria-label="Method"><?php foreach (LC8_PAY_METHODS as $x) { echo '<option>' . $x . '</option>'; } ?></select></div><div class="col-6"><input name="reference" class="form-control form-control-sm" placeholder="Reference" required></div>
        <div class="col-6"><select name="fund_id" class="form-select form-select-sm" aria-label="Fund" required><option value="">Paid from fund…</option><?php foreach ($funds as $f) { ?><option value="<?= (int) $f['id']; ?>"><?= $e($f['name']); ?></option><?php } ?></select></div>
        <div class="col-6"><button class="btn btn-primary btn-sm w-100">Record payment</button></div></form><?php } ?>
    </div></div>
<?php };

/* ---------------- one assignment */
if (isset($_GET['a'])) {
    $a = lc8_assignment($conn, (int) $_GET['a']); if (!$a) { echo '<div class="alert alert-light">Not found.</div>'; include __DIR__ . '/../../includes/footer.php'; exit; }
    $c = lc8_contributor($conn, (int) $a['party_id']); $vers = lc8_versions($conn, (int) $a['id']); $hist = lc8_history($conn, (int) $a['id']); $back = $self . '?a=' . (int) $a['id']; $sub('work'); ?>
<div class="d-flex justify-content-between align-items-center mb-1"><h5 class="mb-0"><?= $e($a['ref'] . ' · ' . $a['title']); ?></h5><span class="badge bg-light text-dark border"><?= $e(LC8_STATUS[$a['status']]); ?></span></div>
<div class="small text-muted mb-2"><a href="?party=<?= (int) $a['party_id']; ?>"><?= $e($c['display'] ?? '?'); ?></a> · <?= $e(LC8_WORK_KINDS[$a['kind']]); ?><?= $a['ctitle'] ? ' · ' . $e($a['ctitle']) : ''; ?> · deadline <?= $a['deadline'] ? date('d M Y H:i', strtotime($a['deadline'])) : '—'; ?> · <?= $e(lc8_pay_text($a)); ?><?= $a['earned'] !== null ? ' · <b>earned ' . lc8_money($a['earned']) . '</b>' : ''; ?></div>
<div class="row g-2"><div class="col-lg-7">
    <div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Brief</h6><?= rc_render($a['brief']); ?><?= $a['conditions'] ? '<div class="mt-1"><b>Payment conditions:</b> ' . $e($a['conditions']) . '</div>' : ''; ?></div></div>
    <div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Submitted versions</h6><?php foreach ($vers as $v) { ?><div class="border-bottom pb-1 mb-1"><b>Version <?= (int) $v['version']; ?></b> · <?= date('d M Y H:i', strtotime($v['submitted_at'])); ?><div><?= nl2br($e($v['note'])); ?></div><?php foreach ($v['files'] as $n => $f) { ?><a href="?file=<?= (int) $v['id']; ?>&n=<?= $n; ?>" class="me-2"><i class="bi bi-paperclip"></i> <?= $e($f['name']); ?></a><?php } ?></div><?php } if (!$vers) { echo '<div class="text-muted">Nothing submitted yet.</div>'; } ?></div></div>
    <?php if (in_array($a['status'], ['submitted', 'quality'], true) && lcs_can($conn, 'review')) { ?>
    <div class="card border-0 shadow-sm mb-2" style="border-left:4px solid #E8590C !important"><div class="card-body small"><h6><?= $a['status'] === 'submitted' ? 'Academic review' : 'Quality review and approval'; ?></h6>
        <?php if ($a['status'] === 'quality') { ?><div class="text-muted mb-1">Academic review passed by <?= $e(mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . (int) $a['academic_by']))[0] ?? '?'); ?> on <?= date('d M Y', strtotime($a['academic_at'])); ?>.</div><?php } ?>
        <form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $a['id']; ?>"><textarea name="comment" class="form-control form-control-sm mb-1" rows="2" placeholder="Comments (required to ask for a revision)"></textarea>
            <?php if ($a['status'] === 'quality' && $a['pay_model'] === 'unit') { ?><label class="me-1">Approved <?= $e($a['unit_label']); ?>(s)</label><input type="number" name="approved_units" min="0" max="<?= (int) $a['units']; ?>" value="<?= (int) $a['units']; ?>" class="form-control form-control-sm d-inline-block mb-1" style="width:90px"> of <?= (int) $a['units']; ?><br><?php } ?>
            <button name="do" value="<?= $a['status'] === 'submitted' ? 'academic_pass' : 'approve'; ?>" class="btn btn-primary btn-sm"><?= $a['status'] === 'submitted' ? 'Academic review passed' : 'Approve (makes it payable)'; ?></button> <button name="do" value="revision" class="btn btn-outline-secondary btn-sm">Ask for a revision</button></form></div></div><?php } ?>
    <?php if (!in_array($a['status'], ['approved', 'cancelled', 'declined'], true)) { ?><details class="small mb-2"><summary class="text-muted">Cancel this work</summary><form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="cancel"><input type="hidden" name="id" value="<?= (int) $a['id']; ?>"><input name="comment" class="form-control form-control-sm" placeholder="Reason" required><button class="btn btn-outline-danger btn-sm">Cancel</button></form></details><?php } ?>
</div><div class="col-lg-5">
    <?php $moneyBox((int) $a['party_id'], $back); ?>
    <div class="card border-0 shadow-sm"><div class="card-body small"><h6>History</h6><?php foreach ($hist as $h) { ?><div class="border-bottom py-1"><span class="text-muted"><?= date('d M Y H:i', strtotime($h['at'])); ?></span> · <b><?= $e(str_replace('_', ' ', $h['action'])); ?></b> by <?= $h['actor'] === 'contributor' ? $e($c['display'] ?? 'contributor') : $e($h['uname'] ?? $h['actor']); ?><?= $h['comment'] ? '<div>' . nl2br($e($h['comment'])) . '</div>' : ''; ?></div><?php } ?></div></div>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }

/* ---------------- one person */
if (isset($_GET['party'])) {
    $pid = (int) $_GET['party']; $c = lc8_contributor($conn, $pid); if (!$c) { echo '<div class="alert alert-light">Not found.</div>'; include __DIR__ . '/../../includes/footer.php'; exit; }
    $t = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM dl_taskers WHERE party_id = $pid")); $sub('people');
    $works = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_assignments WHERE party_id = $pid ORDER BY id DESC LIMIT 100"), MYSQLI_ASSOC);
    $rt = lc8_rating($conn, $pid); ?>
<div class="d-flex align-items-center gap-2 mb-2"><?php if ($c['photo_ref']) { ?><img src="?photo=<?= $pid; ?>" alt="" style="width:48px;height:48px;border-radius:50%;object-fit:cover"><?php } ?><div><h5 class="mb-0"><?= $e($c['display']); ?></h5><div class="small text-muted"><?= $t ? 'RMST' . str_pad((string) $t[0], 5, '0', STR_PAD_LEFT) . ' · ' : ''; ?><?= $e($c['phone']); ?> · <?= $e(lc8_roles_text($c)); ?><?= $rt['n'] ? ' · ★ ' . $rt['avg'] . ' (' . $rt['n'] . ')' : ''; ?></div></div></div>
<div class="row g-2"><div class="col-lg-7">
<div class="card border-0 shadow-sm mb-2"><div class="card-body small"><h6>Profile (written by the person)</h6>
    <div><b><?= $e($c['headline'] ?: '—'); ?></b></div><div><?= nl2br($e($c['bio'] ?: '')); ?></div>
    <div class="mt-1"><b>Qualifications:</b> <?= nl2br($e($c['qualifications'] ?: '—')); ?></div><div><b>Experience:</b> <?= nl2br($e($c['experience'] ?: '—')); ?></div><div><b>Affiliation:</b> <?= $e($c['affiliation'] ?: '—'); ?></div>
    <div><b>Subjects:</b> <?= $e($c['subjects'] ?: '—'); ?> · <b>Languages:</b> <?= $e($c['languages'] ?: '—'); ?> · <b>Teaching:</b> <?= $e(['online' => 'online', 'face' => 'face to face', 'both' => 'online and face to face'][$c['modes']] ?? $c['modes']); ?><?= (int) $c['group_ok'] ? ', groups' : ''; ?><?= $c['location'] ? ' · ' . $e($c['location']) : ''; ?></div><div><b>Availability:</b> <?= $e($c['availability'] ?: '—'); ?></div>
    <div class="text-muted mt-1">Learners see qualifications and affiliation only once you tick them as verified below. A change by the person removes the tick.</div></div></div>
<form method="post" class="card border-0 shadow-sm mb-2"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="save_person"><input type="hidden" name="party_id" value="<?= $pid; ?>"><h6>Roles, verification and tutoring</h6>
    <div class="mb-1"><?php foreach (LC8_ROLES as $k => $l) { ?><label class="me-2"><input type="checkbox" name="roles[]" value="<?= $k; ?>" <?= in_array($k, $c['role_list'], true) ? 'checked' : ''; ?>> <?= $l; ?></label><?php } ?></div>
    <div class="row g-1"><div class="col-4"><label class="form-label mb-0">Status</label><select name="status" class="form-select form-select-sm"><?php foreach (['active' => 'Active', 'paused' => 'Paused', 'ended' => 'Ended'] as $k => $l) { ?><option value="<?= $k; ?>" <?= $c['status'] === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
        <div class="col-8 d-flex align-items-end gap-2"><label><input type="checkbox" name="qual_verified" value="1" <?= (int) $c['qual_verified'] ? 'checked' : ''; ?>> qualifications verified</label><label><input type="checkbox" name="aff_verified" value="1" <?= (int) $c['aff_verified'] ? 'checked' : ''; ?>> affiliation verified</label></div>
        <div class="col-3"><label class="form-label mb-0">Tutor</label><select name="tutor_status" class="form-select form-select-sm"><?php foreach (['none' => 'Not a tutor', 'pending' => 'Applying', 'approved' => 'Approved', 'suspended' => 'Suspended'] as $k => $l) { ?><option value="<?= $k; ?>" <?= $c['tutor_status'] === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
        <div class="col-3"><label class="form-label mb-0">Rate / hour</label><input name="rate_hour" type="number" min="0" class="form-control form-control-sm" value="<?= $e($c['rate_hour']); ?>"></div><div class="col-3"><label class="form-label mb-0">or / session</label><input name="rate_session" type="number" min="0" class="form-control form-control-sm" value="<?= $e($c['rate_session']); ?>"></div>
        <div class="col-3"><label class="form-label mb-0">RM commission %</label><input name="commission_pct" type="number" min="0" max="100" step="0.5" class="form-control form-control-sm" value="<?= $e($c['commission_pct']); ?>" placeholder="<?= lc8_commission($conn, null); ?> (default)"></div></div>
    <?= $c['verified_at'] ? '<div class="text-muted mt-1">Verified by ' . $e(mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . (int) $c['verified_by']))[0] ?? '?') . ' on ' . date('d M Y', strtotime($c['verified_at'])) . '</div>' : ''; ?>
    <button class="btn btn-primary btn-sm mt-1">Save</button></div></form>
<div class="card border-0 shadow-sm"><div class="card-body small"><h6>Learning work</h6><?php foreach ($works as $w) { ?><div><a href="?a=<?= (int) $w['id']; ?>"><?= $e(lc8_ref((int) $w['id']) . ' · ' . $w['title']); ?></a> <span class="text-muted">· <?= $e(LC8_STATUS[$w['status']]); ?></span></div><?php } if (!$works) { echo '<div class="text-muted">None yet.</div>'; } ?></div></div>
</div><div class="col-lg-5"><?php $moneyBox($pid, $self . '?party=' . $pid); ?></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }

/* ---------------- people */
if (($_GET['view'] ?? '') === 'people') {
    $sub('people');
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT party_id FROM lc_contributors ORDER BY status, party_id DESC"), MYSQLI_NUM);
    $taskers = mysqli_fetch_all(mysqli_query($conn, "SELECT bp.id, bp.name, bp.business_name, t.id tno FROM business_parties bp JOIN dl_taskers t ON t.party_id = bp.id WHERE bp.type = 'Tasker' AND t.status = 'Active' AND bp.id NOT IN (SELECT party_id FROM lc_contributors) ORDER BY bp.name"), MYSQLI_ASSOC); ?>
<div class="card border-0 shadow-sm mb-2"><div class="card-body p-0"><table class="table table-sm small mb-0 align-middle"><thead><tr><th class="ps-3">Person</th><th>Roles</th><th>Tutor</th><th>Verified</th><th class="text-end">Owed</th><th class="text-end pe-3">Status</th></tr></thead><tbody>
<?php foreach ($rows as [$p]) { $c = lc8_contributor($conn, (int) $p); $m = lc8_money_of($conn, (int) $p); ?><tr><td class="ps-3"><a href="?party=<?= (int) $p; ?>"><?= $e($c['display']); ?></a></td><td><?= $e(lc8_roles_text($c)); ?></td><td><?= $e($c['tutor_status'] === 'none' ? '' : $c['tutor_status']); ?></td><td><?= (int) $c['qual_verified'] ? 'qualifications ' : ''; ?><?= (int) $c['aff_verified'] ? 'affiliation' : ''; ?></td><td class="text-end"><?= $m['outstanding'] > 0 ? lc8_money($m['outstanding']) : ''; ?></td><td class="text-end pe-3"><?= $e($c['status']); ?></td></tr><?php } ?>
<?php if (!$rows) { ?><tr><td colspan="6" class="text-center text-muted py-3">No contributor yet.</td></tr><?php } ?></tbody></table></div></div>
<form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="add_person"><input type="hidden" name="back" value="contributors.php?view=people"><h6>Add an RM Tasker as a contributor or tutor</h6>
    <div class="row g-1"><div class="col-md-4"><select name="party_id" class="form-select form-select-sm" aria-label="RM Tasker" required><option value="">RM Tasker…</option><?php foreach ($taskers as $x) { ?><option value="<?= (int) $x['id']; ?>"><?= $e((trim((string) $x['business_name']) ?: $x['name']) . ' · RMST' . str_pad((string) $x['tno'], 5, '0', STR_PAD_LEFT)); ?></option><?php } ?></select></div>
    <div class="col-md-8"><?php foreach (LC8_ROLES as $k => $l) { ?><label class="me-2"><input type="checkbox" name="roles[]" value="<?= $k; ?>"> <?= $l; ?></label><?php } ?></div></div>
    <div class="text-muted mt-1">A new person is registered first in RM Taskers (identity, phone, payment details); they then sign in with the RM Tasker ID — there is no separate contributor portal.</div>
    <button class="btn btn-primary btn-sm mt-1">Add</button></div></form>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }

/* ---------------- learning work */
$sub('work');
$st = isset(LC8_STATUS[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, c.title ctitle FROM lc_assignments a LEFT JOIN lc_courses c ON c.id = a.course_id" . ($st ? " WHERE a.status = '$st'" : " WHERE a.status NOT IN ('cancelled', 'declined')") . " ORDER BY CASE a.status WHEN 'submitted' THEN 0 WHEN 'quality' THEN 1 WHEN 'revision' THEN 2 WHEN 'offered' THEN 3 WHEN 'accepted' THEN 4 ELSE 5 END, a.deadline LIMIT 300"), MYSQLI_ASSOC);
$people = array_filter(array_map(function ($r) use ($conn) { return lc8_contributor($conn, (int) $r[0]); }, mysqli_fetch_all(mysqli_query($conn, "SELECT party_id FROM lc_contributors WHERE status = 'active'"), MYSQLI_NUM)));
$courses = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, title FROM lc_courses ORDER BY title'), MYSQLI_ASSOC); ?>
<div class="d-flex flex-wrap gap-1 mb-2 small"><a href="?" class="btn btn-sm <?= $st === '' ? 'btn-secondary' : 'btn-outline-secondary'; ?>">Open</a><?php foreach (LC8_STATUS as $k => $l) { ?><a href="?status=<?= $k; ?>" class="btn btn-sm <?= $st === $k ? 'btn-secondary' : 'btn-outline-secondary'; ?>"><?= $l; ?></a><?php } ?></div>
<div class="card border-0 shadow-sm mb-2"><div class="card-body p-0"><table class="table table-sm small mb-0 align-middle"><thead><tr><th class="ps-3">Work</th><th>Contributor</th><th>Deadline</th><th>Payment</th><th class="pe-3">Status</th></tr></thead><tbody>
<?php foreach ($rows as $r) { $c = lc8_contributor($conn, (int) $r['party_id']); $late = $r['deadline'] && $r['deadline'] < lc8_now() && in_array($r['status'], ['offered', 'accepted', 'revision'], true); ?><tr><td class="ps-3"><a href="?a=<?= (int) $r['id']; ?>"><?= $e(lc8_ref((int) $r['id']) . ' · ' . $r['title']); ?></a><?= $r['ctitle'] ? '<div class="text-muted">' . $e($r['ctitle']) . '</div>' : ''; ?></td><td><?= $e($c['display'] ?? '?'); ?></td><td style="<?= $late ? 'color:#B42318;font-weight:700' : ''; ?>"><?= $r['deadline'] ? date('d M Y', strtotime($r['deadline'])) : '—'; ?></td><td><?= $e($r['earned'] !== null ? 'earned ' . lc8_money($r['earned']) : lc8_pay_text($r + ['agreed' => 0])); ?></td><td class="pe-3"><?= $e(LC8_STATUS[$r['status']]); ?></td></tr><?php } ?>
<?php if (!$rows) { ?><tr><td colspan="5" class="text-center text-muted py-3">Nothing here.</td></tr><?php } ?></tbody></table></div></div>
<?php if ($people) { ?><details class="card border-0 shadow-sm"><summary class="card-body small fw-semibold">Give new work to a contributor</summary><form method="post" class="card-body small pt-0"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="new_work">
    <div class="row g-1"><div class="col-md-4"><label class="form-label mb-0">Contributor</label><select name="party_id" class="form-select form-select-sm" required><?php foreach ($people as $c) { ?><option value="<?= (int) $c['party_id']; ?>"><?= $e($c['display'] . ' · ' . lc8_roles_text($c)); ?></option><?php } ?></select></div>
    <div class="col-md-5"><label class="form-label mb-0">Title</label><input name="title" class="form-control form-control-sm" required></div><div class="col-md-3"><label class="form-label mb-0">Kind</label><select name="kind" class="form-select form-select-sm"><?php foreach (LC8_WORK_KINDS as $k => $l) { echo '<option value="' . $k . '">' . $l . '</option>'; } ?></select></div>
    <div class="col-md-5"><label class="form-label mb-0">Course</label><select name="course_id" class="form-select form-select-sm"><option value="">—</option><?php foreach ($courses as $x) { ?><option value="<?= (int) $x['id']; ?>"><?= $e($x['title']); ?></option><?php } ?></select></div><div class="col-md-3"><label class="form-label mb-0">Deadline</label><input type="datetime-local" name="deadline" class="form-control form-control-sm"></div>
    <div class="col-md-4"><label class="form-label mb-0">Payment</label><select name="pay_model" class="form-select form-select-sm" data-no-search onchange="this.form.querySelectorAll('[data-pm]').forEach(function(x){x.hidden=x.dataset.pm.indexOf(this.value)<0}.bind(this))"><?php foreach (LC8_PAY_MODELS as $k => $l) { echo '<option value="' . $k . '">' . $l . '</option>'; } ?></select></div>
    <div class="col-md-3" data-pm="fixed contract"><label class="form-label mb-0">Amount (RWF)</label><input name="amount" type="number" min="0" class="form-control form-control-sm"></div>
    <div class="col-md-2" data-pm="unit" hidden><label class="form-label mb-0">Units</label><input name="units" type="number" min="1" class="form-control form-control-sm"></div><div class="col-md-3" data-pm="unit" hidden><label class="form-label mb-0">Unit (lesson, activity …)</label><input name="unit_label" class="form-control form-control-sm" placeholder="lesson"></div><div class="col-md-3" data-pm="unit" hidden><label class="form-label mb-0">Rate per unit</label><input name="rate" type="number" min="0" class="form-control form-control-sm"></div>
    <div class="col-12"><label class="form-label mb-0">Payment conditions</label><input name="conditions" class="form-control form-control-sm" placeholder="e.g. paid within 14 days of approval; 50% after the first 4 lessons are approved"></div>
    <div class="col-12"><label class="form-label mb-0">Brief (what to deliver, standards, format)</label><?= rc_editor('brief', '', 90, 0, 'What to deliver, standards, format'); ?></div></div>
    <div class="text-muted mt-1">Nothing becomes payable before the work is approved after the academic and the quality review.</div><button class="btn btn-primary btn-sm mt-1">Send to the contributor</button></form></details><?php } else { ?><div class="small text-muted">Add contributors first (Contributors &amp; tutors).</div><?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>