<?php
/**
 * NEW FILE: modules/service_queue/view.php — one ticket: customer, service, times (waiting before assignment, after
 * assignment, service duration, delays), history, and the actions allowed to this person.
 * Open to the assigned employee, the person who registered it, and service_queue.view.
 */
require __DIR__ . '/common.php';
$t = sq_get($conn, (int) ($_GET['id'] ?? 0));
if (!$t) { sq_go('index.php', 'error', 'Ticket not found.'); }
$sup = sqc('assign'); $mine = (int) $t['assigned_to'] === $SQ_ME;
if (!$mine && !sqc('view') && (int) $t['created_by'] !== $SQ_ME) { sq_go('index.php', 'error', 'This ticket is not yours.'); }
$ev = sq_events($conn, (int) $t['id']);
$staff = $sup && in_array($t['status'], ['Pending', 'Assigned'], true) ? sq_candidates($conn, $t['branch_id'] !== null ? (int) $t['branch_id'] : null) : [];
$open = in_array($t['status'], SQ_OPEN, true);
$m = function ($a, $b) { $x = sq_mins($a, $b); return $x === null ? '—' : $x . ' min'; };
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sq_tabs('');
$hid = '<input type="hidden" name="id" value="' . (int) $t['id'] . '"><input type="hidden" name="back" value="view">' . sq_csrf_field();
?>
<div class="row g-3">
<div class="col-lg-7">
<div class="card p-3">
    <div class="d-flex justify-content-between flex-wrap gap-2"><h5 class="mb-0"><?= sq_e($t['number']); ?> <?= sq_pill($t['status']); ?></h5>
        <div class="small text-muted">Registered <?= sq_t($t['registered_at']); ?> · <?= sq_e($t['source']); ?><?= $t['source_other'] ? ' (' . sq_e($t['source_other']) . ')' : ''; ?> · <?= sq_e(['portal' => 'Customer Portal', 'public' => 'public link', 'staff' => 'registered by staff'][$t['channel']] ?? $t['channel']); ?></div></div>
    <table class="table table-sm small mt-2 mb-0">
        <tr><th style="width:34%">Customer</th><td><?= sq_e($t['name']); ?><?= $t['phone'] ? ' · <a href="tel:' . sq_e($t['phone']) . '">' . sq_e($t['phone']) . '</a>' : ''; ?><?= $t['customer_id'] ? ' · <a href="../customers/view.php?id=' . (int) $t['customer_id'] . '">profile</a>' : ' · <span class="text-muted">not a registered customer</span>'; ?></td></tr>
        <tr><th>Service / product</th><td><?= sq_e($t['product_name'] ?: 'General request (not identified yet)'); ?> · usual time <?= (int) $t['service_minutes']; ?> min</td></tr>
        <?php if ($t['request_text']) { ?><tr><th>Request</th><td><?= nl2br(sq_e($t['request_text'])); ?></td></tr><?php } ?>
        <tr><th>Branch</th><td><?= sq_e($t['branch_name'] ?: '—'); ?></td></tr>
        <tr><th>Employee</th><td><?= $t['employee'] ? sq_e($t['employee']) . ($t['skill_verified'] ? ' <span class="badge bg-success-subtle text-success-emphasis">verified skill</span>' : '') . ' <span class="text-muted">(' . sq_e($t['assign_mode'] === 'manual' ? 'chosen by staff' : 'automatic') . ')</span>' : '<span class="text-muted">waiting for the first free employee' . ($t['status'] === 'Pending' ? ' · position ' . sq_position($conn, $t) : '') . '</span>'; ?>
            <?= $t['assign_note'] ? '<div class="text-muted">' . sq_e($t['assign_note']) . '</div>' : ''; ?></td></tr>
        <tr><th>Expected assistance</th><td class="<?= $t['delay_flagged_at'] ? 'text-danger fw-semibold' : ''; ?>"><?= sq_t($t['expected_at']); ?><?= $t['first_expected_at'] && $t['first_expected_at'] !== $t['expected_at'] ? ' <span class="text-muted">(first told ' . sq_t($t['first_expected_at']) . ')</span>' : ''; ?><?= $t['delay_flagged_at'] ? ' · delayed' : ''; ?><?= $t['delay_reason'] ? '<div class="text-muted">' . sq_e($t['delay_reason']) . '</div>' : ''; ?></td></tr>
        <tr><th>Waiting before assignment</th><td><?= $m($t['registered_at'], $t['assigned_at']); ?></td></tr>
        <tr><th>Waiting after assignment</th><td><?= $m($t['assigned_at'], $t['started_at']); ?></td></tr>
        <tr><th>Service duration</th><td><?= $m($t['started_at'], $t['completed_at']); ?><?= $t['overrun_flagged_at'] ? ' <span class="text-danger">· longer than usual</span>' : ''; ?></td></tr>
        <?php if ($t['outcome']) { ?><tr><th>Outcome</th><td><?= nl2br(sq_e($t['outcome'])); ?></td></tr><?php } ?>
        <?php if ($t['cancel_reason']) { ?><tr><th>Closed because</th><td><?= sq_e($t['cancel_reason']); ?></td></tr><?php } ?>
        <tr><th>Customer tracking link</th><td><input class="form-control form-control-sm" readonly value="<?= sq_e(sq_track_url($t)); ?>" onclick="this.select()"></td></tr>
    </table>
</div>
<?php if ($open && ($mine || $sup)) { ?>
<div class="card p-3 mt-3"><h6>Actions</h6><div class="d-flex flex-column gap-2">
    <?php if ($mine && $t['status'] === 'Assigned') { ?><form method="post"><?= $hid; ?><button name="act" value="start" formaction="index.php" class="btn btn-primary btn-sm">Start serving</button></form><?php } ?>
    <?php if ($mine && $t['status'] === 'In Progress') { ?><form method="post" action="index.php" class="d-flex gap-1"><?= $hid; ?><input name="outcome" required maxlength="600" class="form-control form-control-sm" placeholder="What was done for the customer"><button name="act" value="complete" class="btn btn-success btn-sm">Complete</button></form><?php } ?>
    <?php if ($mine && $t['status'] === 'Assigned') { ?><form method="post" action="index.php" class="d-flex gap-1"><?= $hid; ?><input name="reason" maxlength="200" class="form-control form-control-sm" placeholder="Why you cannot serve this customer"><button name="act" value="handback" class="btn btn-outline-secondary btn-sm">Hand back</button></form><?php } ?>
    <?php if ($sup && $staff) { ?><form method="post" action="index.php" class="d-flex flex-wrap gap-1"><?= $hid; ?><select name="to" class="form-select form-select-sm" style="max-width:260px"><?php foreach ($staff as $c) { ?><option value="<?= (int) $c['id']; ?>"><?= sq_e($c['names']) . ($c['available'] ? '' : ' — ' . sq_e($c['why'])); ?></option><?php } ?></select>
        <input name="note" maxlength="200" class="form-control form-control-sm" style="max-width:240px" placeholder="Reason (recorded)"><button name="act" value="reassign" class="btn btn-outline-primary btn-sm"><?= $t['assigned_to'] ? 'Reassign' : 'Assign'; ?></button></form>
    <form method="post" action="index.php" class="d-flex flex-wrap gap-1"><?= $hid; ?><input type="number" name="minutes" min="1" max="600" class="form-control form-control-sm" style="max-width:110px" placeholder="Minutes"><input name="note" maxlength="200" class="form-control form-control-sm" style="max-width:240px" placeholder="Reason (sent to the customer)"><button name="act" value="eta" class="btn btn-outline-primary btn-sm">Change expected time</button></form><?php } ?>
    <form method="post" action="index.php" class="d-flex flex-wrap gap-1"><?= $hid; ?><select name="reason" class="form-select form-select-sm" style="max-width:240px"><?php foreach (SQ_CANCEL_REASONS as $r) { ?><option><?= sq_e($r); ?></option><?php } ?></select>
        <input name="reason_other" maxlength="200" class="form-control form-control-sm" style="max-width:200px" placeholder="If other: explain"><button name="act" value="cancel" class="btn btn-outline-danger btn-sm">Cancel ticket</button>
        <?php if ($t['status'] === 'Assigned') { ?><button name="act" value="noshow" class="btn btn-outline-danger btn-sm">No show</button><?php } ?></form>
</div></div>
<?php } ?>
</div>
<div class="col-lg-5"><div class="card p-3"><h6>History</h6>
    <?php foreach ($ev as $e) { ?><div class="small border-bottom py-1"><b><?= sq_e(ucfirst($e['action'])); ?></b> · <?= sq_t($e['at']); ?> · <?= sq_e($e['actor_type'] === 'staff' ? ($e['names'] ?: 'staff') : $e['actor_type']); ?>
        <?= $e['note'] ? '<div class="text-muted">' . sq_e($e['note']) . '</div>' : ''; ?></div><?php } ?>
</div></div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>