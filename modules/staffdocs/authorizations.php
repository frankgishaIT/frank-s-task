<?php
/**
 * NEW FILE: modules/staffdocs/authorizations.php — OFFICIAL FIELD ASSIGNMENT AUTHORIZATION LETTERS (Task 5.2).
 * Employee: request a letter (purpose, organisation / person visited, location, date, expected duration, instructions) from a
 * manager allowed to approve; follow it; cancel it while pending; download the approved letter (PDF).
 * Manager (staffdocs.approve): the requests sent to them — approve (the letter is generated from the template and kept as an
 * exact copy) or reject with a reason; revoke an approved letter. Admins see and decide all. Never one's own request.
 */
require __DIR__ . '/common.php';
$canApprove = sdc('approve');
$back = 'authorizations.php' . (isset($_GET['id']) ? '?id=' . (int) $_GET['id'] : '');
$get = function (int $id) use ($conn) { $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT a.*, u.names emp, m.names mgr FROM sd_authorizations a JOIN users u ON u.id = a.user_id LEFT JOIN users m ON m.id = a.manager_id WHERE a.id = $id")); return $a ?: null; };
$mayView = function (?array $a) use ($sdUid, $sdAdmin) { return $a && ((int) $a['user_id'] === $sdUid || (int) $a['manager_id'] === $sdUid || $sdAdmin || sdc('view_all')); };
if (isset($_GET['pdf'])) {
    $a = $get((int) $_GET['pdf']);
    if (!$mayView($a) || $a['status'] === 'Pending' || !$a['html']) { sd_go('authorizations.php', 'error', 'Letter not available.'); }
    sd_log($conn, 'letter', (int) $a['id'], 'downloaded', null, $sdUid);
    sd_letter_pdf($conn, $a, !isset($_GET['view']));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sd_csrf_ok()) { sd_go($back, 'error', 'The form expired.'); }
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'request') { [$ok, $m, $nid] = sd_request($conn, $sdUid, $_POST); if (!$ok) { $_SESSION['sd_form'] = $_POST; } sd_go($ok ? 'authorizations.php?id=' . $nid : 'authorizations.php?new=1', $ok ? 'success' : 'error', $m); }
    $a = $get((int) ($_POST['id'] ?? 0));
    if (!$a) { sd_go('authorizations.php', 'error', 'Request not found.'); }
    if ($act === 'cancel') {
        if ((int) $a['user_id'] !== $sdUid || $a['status'] !== 'Pending') { sd_go($back, 'error', 'Only your own pending request can be cancelled.'); }
        mysqli_query($conn, "UPDATE sd_authorizations SET status = 'Cancelled' WHERE id = " . (int) $a['id']); sd_log($conn, 'letter', (int) $a['id'], 'cancelled', null, $sdUid);
        sd_go($back, 'success', 'Request cancelled.');
    }
    if (in_array($act, ['approve', 'reject'], true)) {
        if (!$canApprove && !$sdAdmin) { sd_go($back, 'error', 'Only authorized managers can decide.'); }
        [$ok, $m] = sd_decide($conn, (int) $a['id'], $act === 'approve', (string) ($_POST['note'] ?? ''), $sdUid, $sdAdmin);
        sd_go($back, $ok ? 'success' : 'error', $m);
    }
    if ($act === 'revoke') {
        if (!($sdAdmin || ($canApprove && (int) $a['manager_id'] === $sdUid)) || $a['status'] !== 'Approved') { sd_go($back, 'error', 'Only the approving manager or an Admin can revoke an approved letter.'); }
        $r = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 500); if (mb_strlen($r) < 5) { sd_go($back, 'error', 'Give the reason.'); }
        $s = mysqli_prepare($conn, "UPDATE sd_authorizations SET status = 'Revoked', decision_note = CONCAT(COALESCE(decision_note, ''), ' · Revoked: ', ?) WHERE id = ?"); $aid = (int) $a['id'];
        mysqli_stmt_bind_param($s, 'si', $r, $aid); mysqli_stmt_execute($s); sd_log($conn, 'letter', $aid, 'revoked', $r, $sdUid);
        sd_go($back, 'success', 'Letter revoked: the verification page now shows it as not valid.');
    }
    sd_go($back, 'error', 'Unknown action.');
}
$mine = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, m.names mgr FROM sd_authorizations a LEFT JOIN users m ON m.id = a.manager_id WHERE a.user_id = $sdUid ORDER BY a.id DESC LIMIT 100"), MYSQLI_ASSOC);
$queue = ($canApprove || $sdAdmin) ? mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, u.names emp FROM sd_authorizations a JOIN users u ON u.id = a.user_id WHERE a.user_id <> $sdUid AND " . ($sdAdmin ? '1 = 1' : 'a.manager_id = ' . $sdUid) . " ORDER BY a.status = 'Pending' DESC, a.id DESC LIMIT 150"), MYSQLI_ASSOC) : [];
$cur = isset($_GET['id']) ? $get((int) $_GET['id']) : null; if ($cur && !$mayView($cur)) { $cur = null; }
$new = isset($_GET['new']) || (!$mine && !$queue && !$cur);
$f = $_SESSION['sd_form'] ?? []; unset($_SESSION['sd_form']);
$apps = $new ? sd_approvers($conn, $sdUid) : [];
$pill = function ($st) { $c = ['Pending' => 'warning', 'Approved' => 'success', 'Rejected' => 'danger', 'Cancelled' => 'secondary', 'Revoked' => 'danger'][$st] ?? 'secondary'; return '<span class="badge bg-' . $c . '">' . sd_e($st) . '</span>'; };
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sd_tabs('authorizations.php');
?>
<div class="row g-3">
<div class="col-lg-5">
    <a href="?new=1" class="btn btn-primary btn-sm mb-2"><i class="bi bi-plus"></i> Request an authorization letter</a>
    <?php if ($queue) { $pend = count(array_filter($queue, function ($x) { return $x['status'] === 'Pending'; })); ?>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body p-0"><div class="p-2 small fw-semibold">To decide<?= $pend ? ' <span class="badge bg-warning text-dark">' . $pend . ' pending</span>' : ''; ?></div><div class="list-group list-group-flush small">
    <?php foreach ($queue as $q) { ?><a href="?id=<?= (int) $q['id']; ?>" class="list-group-item list-group-item-action <?= $cur && (int) $cur['id'] === (int) $q['id'] ? 'active' : ''; ?>"><div class="d-flex justify-content-between"><b><?= sd_e($q['emp']); ?></b><?= $pill($q['status']); ?></div><?= sd_e($q['visited']); ?> · <?= sd_e(date('d M Y', strtotime($q['assignment_date']))); ?></a><?php } ?>
    </div></div></div>
    <?php } ?>
    <div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="p-2 small fw-semibold">My requests</div><div class="list-group list-group-flush small">
    <?php foreach ($mine as $q) { ?><a href="?id=<?= (int) $q['id']; ?>" class="list-group-item list-group-item-action <?= $cur && (int) $cur['id'] === (int) $q['id'] ? 'active' : ''; ?>"><div class="d-flex justify-content-between"><b><?= sd_e($q['visited']); ?></b><?= $pill($q['status']); ?></div><?= sd_e(date('d M Y', strtotime($q['assignment_date']))); ?> · <?= sd_e($q['ref'] ?: 'to ' . $q['mgr']); ?></a><?php } ?>
    <?php if (!$mine) { ?><div class="p-2 text-muted">No request yet.</div><?php } ?>
    </div></div></div>
</div>
<div class="col-lg-7">
<?php if ($new) { ?>
<div class="card border-0 shadow-sm"><div class="card-body">
<h6>Request an official field assignment authorization</h6>
<form method="post" class="row g-2 small"><?= sd_csrf_field(); ?><input type="hidden" name="act" value="request">
    <div class="col-12"><label class="form-label mb-0">Purpose of the visit *</label><textarea name="purpose" rows="2" maxlength="500" required class="form-control form-control-sm"><?= sd_e($f['purpose'] ?? ''); ?></textarea></div>
    <div class="col-md-6"><label class="form-label mb-0">Organisation / person visited *</label><input name="visited" maxlength="200" required class="form-control form-control-sm" value="<?= sd_e($f['visited'] ?? ''); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Location *</label><input name="location" maxlength="255" required class="form-control form-control-sm" placeholder="District, sector, address" value="<?= sd_e($f['location'] ?? ''); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">Assignment date *</label><input type="date" name="assignment_date" min="<?= date('Y-m-d'); ?>" required class="form-control form-control-sm" value="<?= sd_e($f['assignment_date'] ?? date('Y-m-d')); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">Expected duration *</label><div class="d-flex gap-1"><input type="number" name="duration_value" min="1" max="72" required class="form-control form-control-sm" value="<?= sd_e($f['duration_value'] ?? '1'); ?>"><select name="duration_unit" class="form-select form-select-sm"><?php foreach (SD_DURATION_UNITS as $k => $l) { ?><option value="<?= $k; ?>" <?= ($f['duration_unit'] ?? 'days') === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div></div>
    <div class="col-md-4"><label class="form-label mb-0">Manager who approves *</label><select name="manager_id" required class="form-select form-select-sm"><option value="">Choose…</option><?php foreach ($apps as $m) { ?><option value="<?= (int) $m['id']; ?>" <?= (int) ($f['manager_id'] ?? 0) === (int) $m['id'] ? 'selected' : ''; ?>><?= sd_e($m['names']); ?><?= $m['department'] ? ' · ' . sd_e($m['department']) : ''; ?></option><?php } ?></select></div>
    <div class="col-12"><label class="form-label mb-0">Additional instructions</label><textarea name="instructions" rows="2" maxlength="1000" class="form-control form-control-sm"><?= sd_e($f['instructions'] ?? ''); ?></textarea></div>
    <div class="col-12"><button class="btn btn-success btn-sm">Send the request</button></div>
</form></div></div>
<?php } elseif ($cur) { [$okL, $lbl] = $cur['status'] === 'Approved' || $cur['status'] === 'Revoked' ? sd_letter_state($cur) : [false, '']; $isMgr = ($canApprove && (int) $cur['manager_id'] === $sdUid) || $sdAdmin; ?>
<div class="card border-0 shadow-sm"><div class="card-body small">
    <div class="d-flex justify-content-between gap-2"><h6 class="mb-1"><?= sd_e($cur['visited']); ?></h6><?= $pill($cur['status']); ?></div>
    <div class="text-muted mb-2"><?= sd_e($cur['ref'] ?: 'Request #' . (int) $cur['id']); ?> · <?= sd_e($cur['emp']); ?> · to <?= sd_e($cur['mgr']); ?> · sent <?= sd_e(date('d M Y H:i', strtotime($cur['created_at']))); ?></div>
    <table class="table table-sm mb-2"><?php foreach (['Purpose' => $cur['purpose'], 'Location' => $cur['location'], 'Assignment date' => date('d M Y', strtotime($cur['assignment_date'])), 'Expected duration' => (int) $cur['duration_value'] . ' ' . SD_DURATION_UNITS[$cur['duration_unit']], 'Valid until' => date('d M Y', strtotime($cur['valid_until'])), 'Instructions' => $cur['instructions'], 'Decision' => $cur['decision_note']] as $k => $v) { if ($v === null || $v === '') { continue; } ?><tr><td class="text-muted" style="width:32%"><?= $k; ?></td><td><?= nl2br(sd_e($v)); ?></td></tr><?php } ?></table>
    <?php if (in_array($cur['status'], ['Approved', 'Revoked'], true)) { ?>
        <div class="mb-2"><span class="badge <?= $okL ? 'bg-success' : 'bg-danger'; ?>"><?= sd_e($lbl); ?></span> <a href="?pdf=<?= (int) $cur['id']; ?>" class="btn btn-primary btn-sm py-0 ms-1"><i class="bi bi-file-earmark-pdf"></i> Download the letter</a> <a href="?pdf=<?= (int) $cur['id']; ?>&view=1" target="_blank" class="btn btn-outline-secondary btn-sm py-0">Open</a></div>
        <?php if ($cur['status'] === 'Approved' && $isMgr) { ?><form method="post" class="d-flex gap-1"><?= sd_csrf_field(); ?><input type="hidden" name="act" value="revoke"><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input name="note" class="form-control form-control-sm" placeholder="Reason to revoke"><button class="btn btn-outline-danger btn-sm" onclick="return confirm('Revoke this letter?')">Revoke</button></form><?php } ?>
    <?php } ?>
    <?php if ($cur['status'] === 'Pending' && $isMgr && (int) $cur['user_id'] !== $sdUid) { ?>
        <form method="post" class="border rounded p-2"><?= sd_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input name="note" class="form-control form-control-sm mb-1" placeholder="Note (required to reject)">
            <button name="act" value="approve" class="btn btn-success btn-sm">Approve and generate the letter</button> <button name="act" value="reject" class="btn btn-outline-danger btn-sm">Reject</button></form>
    <?php } ?>
    <?php if ($cur['status'] === 'Pending' && (int) $cur['user_id'] === $sdUid) { ?><form method="post" class="mt-2"><?= sd_csrf_field(); ?><input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><button class="btn btn-link btn-sm text-danger p-0">Cancel my request</button></form><?php } ?>
</div></div>
<?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>