<?php
/**
 * NEW FILE: portal/queue.php — RM Service Queue in the existing Customer Portal (spec 18, Task 1.2 A, 1.8).
 * A signed-in customer requests assistance (ticket), sees the ticket number, the employee assigned and the expected
 * time, and follows / cancels their tickets. No separate portal: same account, same menu.
 */
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/service_queue.php';
sq_ensure($conn);
$services = sq_services($conn); $branches = sq_branches($conn);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!portal_csrf_ok()) { header('Location: queue.php?error=' . urlencode('Your session expired. Please try again.')); exit; }
    if (($_POST['do'] ?? '') === 'cancel') {
        $t = sq_get($conn, (int) ($_POST['id'] ?? 0));
        if ($t && (int) $t['customer_id'] === $cid && sq_customer_cancel($conn, $t)) { header('Location: queue.php?success=' . urlencode('Ticket ' . $t['number'] . ' cancelled.')); exit; }
        header('Location: queue.php?error=' . urlencode('This ticket can no longer be cancelled.')); exit;
    }
    $open = mysqli_fetch_row(mysqli_query($conn, "SELECT number FROM sq_tickets WHERE customer_id = $cid AND status IN ('Pending', 'Assigned', 'In Progress') LIMIT 1"));
    if ($open) { header('Location: queue.php?error=' . urlencode('You already have an open ticket (' . $open[0] . ').')); exit; }
    [$tid, $err] = sq_create($conn, ['channel' => 'portal', 'source' => 'Customer Portal', 'customer_id' => $cid, 'name' => (string) $me['name'], 'phone' => (string) ($me['phone'] ?? ''),
        'branch_id' => isset($branches[(int) ($_POST['branch_id'] ?? 0)]) ? (int) $_POST['branch_id'] : (array_key_first($branches) ?? 0),
        'product_id' => isset($services[(int) ($_POST['product_id'] ?? 0)]) ? (int) $_POST['product_id'] : 0, 'request_text' => (string) ($_POST['request_text'] ?? '')]);
    if ($tid) { $t = sq_get($conn, $tid); header('Location: queue.php?success=' . urlencode('Ticket ' . $t['number'] . ' registered. Expected assistance time: ' . date('H:i', strtotime($t['expected_at'])) . '.')); exit; }
    header('Location: queue.php?error=' . urlencode((string) $err)); exit;
}
$mine = mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM sq_tickets WHERE customer_id = $cid ORDER BY id DESC LIMIT 20"), MYSQLI_ASSOC);
$mine = array_map(function ($x) use ($conn) { return sq_get($conn, (int) $x['id']); }, $mine);
portal_header('Service Queue', $me);
portal_alerts();
?>
<h1 class="p-title">Service Queue</h1>
<div class="row g-3">
<div class="col-lg-5"><form method="POST" class="card"><div class="card-body"><?= portal_csrf_field(); ?>
    <p class="small text-muted">Need assistance? Take a ticket: an employee is assigned to you and you see when you will be assisted.</p>
    <?php if (count($branches) > 1) { ?><label class="form-label small fw-semibold">Branch</label><select name="branch_id" class="form-select mb-2"><?php foreach ($branches as $i => $n) { ?><option value="<?= $i; ?>"><?= portal_e($n); ?></option><?php } ?></select><?php } ?>
    <label class="form-label small fw-semibold">What do you need?</label><select name="product_id" class="form-select mb-2"><option value="">Not sure — I explain below</option><?php foreach ($services as $i => $n) { ?><option value="<?= $i; ?>"><?= portal_e($n); ?></option><?php } ?></select>
    <label class="form-label small fw-semibold">Details</label><textarea name="request_text" class="form-control mb-2" rows="3" maxlength="600"></textarea>
    <button class="btn btn-primary">Get a ticket</button>
</div></form></div>
<div class="col-lg-7"><div class="card"><div class="card-body">
    <h6>My tickets</h6>
    <?php if (!$mine) { ?><p class="small text-muted mb-0">No ticket yet.</p><?php } ?>
    <?php foreach ($mine as $t) { $open = in_array($t['status'], SQ_OPEN, true); ?>
    <div class="border-bottom py-2 small"><div class="d-flex justify-content-between"><b><?= portal_e($t['number']); ?></b><span><?= sq_pill($t['status']); ?></span></div>
        <div><?= portal_e($t['product_name'] ?: 'General request'); ?> · <?= date('d M H:i', strtotime($t['registered_at'])); ?></div>
        <?php if ($open) { ?><div><?= $t['employee'] ? 'Assisted by ' . portal_e(strtok((string) $t['employee'], ' ')) . ' · ' : ''; ?><?= $t['status'] !== 'In Progress' ? 'expected ' . date('H:i', strtotime($t['expected_at'])) : 'being handled now'; ?></div><?php } ?>
        <div class="mt-1"><a href="<?= portal_e(sq_track_url($t)); ?>">Follow</a>
        <?php if (in_array($t['status'], ['Pending', 'Assigned'], true)) { ?> · <form method="POST" class="d-inline" onsubmit="return confirm('Cancel this ticket?')"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="cancel"><input type="hidden" name="id" value="<?= (int) $t['id']; ?>"><button class="btn btn-link btn-sm p-0 text-danger">Cancel</button></form><?php } ?></div>
    </div>
    <?php } ?>
</div></div></div>
</div>
<?php portal_footer();