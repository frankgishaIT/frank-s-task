<?php
/**
 * NEW FILE: modules/service_queue/new.php — staff register a ticket on behalf of a customer (phone call, walk-in,
 * WhatsApp …) (spec 18, Task 1.2 B, 1.3). The source is chosen from a list; the employee is chosen automatically
 * unless someone with service_queue.assign picks one (recorded as an override with its reason).
 */
require __DIR__ . '/common.php';
if (!sqc('create')) { sq_go('index.php', 'error', 'You may not register tickets.'); }
$branches = sq_branches($conn); $services = sq_services($conn); $canAssign = sqc('assign');
$curBranch = 0; try { require_once __DIR__ . '/../../includes/branch_helpers.php'; $curBranch = br_current($conn); } catch (Throwable $e) { $curBranch = 0; }
$v = $_POST + ['branch_id' => $curBranch ?: (array_key_first($branches) ?? 0), 'source' => '', 'name' => '', 'phone' => '', 'product_id' => '', 'request_text' => '', 'source_other' => '', 'assign_to' => '', 'assign_note' => ''];
if (!empty($_GET['customer']) && !$_POST) {
    $c = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, name, phone FROM customers WHERE id = ' . (int) $_GET['customer']));
    if ($c) { $v['name'] = $c['name']; $v['phone'] = $c['phone']; $v['customer_id'] = $c['id']; }
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sq_csrf_ok()) { $error = 'The form expired. Please try again.'; }
    elseif ((int) ($v['assign_to'] ?? 0) && !$canAssign) { $error = 'Only supervisors choose the employee; leave it on automatic.'; }
    elseif ((int) ($v['assign_to'] ?? 0) && mb_strlen(trim((string) $v['assign_note'])) < 3) { $error = 'Give the reason for choosing this employee.'; }
    else {
        [$tid, $error] = sq_create($conn, ['channel' => 'staff', 'source' => $v['source'], 'source_other' => $v['source_other'], 'branch_id' => (int) $v['branch_id'], 'customer_id' => (int) ($v['customer_id'] ?? 0),
            'name' => $v['name'], 'phone' => $v['phone'], 'product_id' => (int) $v['product_id'], 'request_text' => $v['request_text'], 'created_by' => $SQ_ME,
            'assign_to' => (int) ($v['assign_to'] ?? 0), 'assign_note' => trim((string) $v['assign_note'])]);
        if ($tid) { $t = sq_get($conn, $tid); sq_go('view.php?id=' . $tid, 'success', 'Ticket ' . $t['number'] . ' registered' . ($t['employee'] ? ' and given to ' . $t['employee'] : ' — waiting for the first free employee') . '. Expected assistance time: ' . sq_t($t['expected_at']) . '.'); }
    }
}
$staff = $canAssign ? sq_candidates($conn, (int) $v['branch_id'] ?: null) : [];
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sq_tabs('new.php');
?>
<?php if ($error) { ?><div class="alert alert-danger py-2 small"><?= sq_e($error); ?></div><?php } ?>
<form method="post" class="card p-3" style="max-width:760px"><?= sq_csrf_field(); ?>
    <?php if (!empty($v['customer_id'])) { ?><input type="hidden" name="customer_id" value="<?= (int) $v['customer_id']; ?>"><?php } ?>
    <div class="row g-2">
        <div class="col-md-6"><label class="form-label small mb-0">Customer name *</label><input name="name" class="form-control form-control-sm" maxlength="120" required value="<?= sq_e($v['name']); ?>"></div>
        <div class="col-md-6"><label class="form-label small mb-0">Phone (for the SMS updates)</label><input name="phone" class="form-control form-control-sm" maxlength="20" placeholder="0788123456" value="<?= sq_e($v['phone']); ?>">
            <div class="form-text">A customer with this number is linked automatically.</div></div>
        <div class="col-md-6"><label class="form-label small mb-0">How did the customer contact us? *</label><select name="source" class="form-select form-select-sm" required onchange="document.getElementById('sqOther').style.display=this.value==='Other'?'block':'none'">
            <option value="">Choose…</option><?php foreach (SQ_SOURCES as $s) { if ($s === 'Customer Portal') { continue; } ?><option <?= $v['source'] === $s ? 'selected' : ''; ?>><?= sq_e($s); ?></option><?php } ?></select>
            <input id="sqOther" name="source_other" class="form-control form-control-sm mt-1" maxlength="80" placeholder="Specify" value="<?= sq_e($v['source_other']); ?>" style="display:<?= $v['source'] === 'Other' ? 'block' : 'none'; ?>"></div>
        <?php if (count($branches) > 1) { ?><div class="col-md-6"><label class="form-label small mb-0">Branch *</label><select name="branch_id" class="form-select form-select-sm"><?php foreach ($branches as $i => $n) { ?><option value="<?= $i; ?>" <?= (int) $v['branch_id'] === $i ? 'selected' : ''; ?>><?= sq_e($n); ?></option><?php } ?></select></div>
        <?php } else { ?><input type="hidden" name="branch_id" value="<?= (int) $v['branch_id']; ?>"><?php } ?>
        <div class="col-md-6"><label class="form-label small mb-0">Service / product requested</label><select name="product_id" class="form-select form-select-sm"><option value="">Not known yet (general request)</option>
            <?php foreach ($services as $i => $n) { ?><option value="<?= $i; ?>" <?= (int) $v['product_id'] === $i ? 'selected' : ''; ?>><?= sq_e($n); ?></option><?php } ?></select></div>
        <div class="col-12"><label class="form-label small mb-0">What the customer needs</label><textarea name="request_text" class="form-control form-control-sm" rows="2" maxlength="600"><?= sq_e($v['request_text']); ?></textarea></div>
        <?php if ($canAssign) { ?>
        <div class="col-md-6"><label class="form-label small mb-0">Employee</label><select name="assign_to" class="form-select form-select-sm"><option value="">Automatic (free employee, verified skill first)</option>
            <?php foreach ($staff as $c) { ?><option value="<?= (int) $c['id']; ?>" <?= (int) $v['assign_to'] === $c['id'] ? 'selected' : ''; ?>><?= sq_e($c['names']) . ($c['available'] ? '' : ' — ' . sq_e($c['why'])); ?></option><?php } ?></select></div>
        <div class="col-md-6"><label class="form-label small mb-0">Reason for choosing (override)</label><input name="assign_note" class="form-control form-control-sm" maxlength="200" value="<?= sq_e($v['assign_note']); ?>"></div>
        <?php } ?>
    </div>
    <div class="mt-3"><button class="btn btn-primary btn-sm">Register the ticket</button> <span class="small text-muted ms-2">The customer receives the ticket number and expected time by SMS.</span></div>
</form>
<?php include __DIR__ . '/../../includes/footer.php'; ?>