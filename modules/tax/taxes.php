<?php
/**
 * NEW FILE: modules/tax/taxes.php — TAXES AND THEIR STATUS (Task 1.1).
 * Each tax: status (Applicable, Registered, … Future Tax), the reason it applies or not, registration details, threshold,
 * filing calendar; and what MY MOTIVE's records show about it. Changes need tax.manage, keep the reason, and are logged.
 * New taxes can be added (other applicable taxes).
 */
require __DIR__ . '/common.php';
tx_require($conn, 'view');
$can = txc($conn, 'manage');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!tx_csrf_ok()) { tx_go('taxes.php', 'error', 'The page had expired.'); }
    if (!$can) { tx_go('taxes.php', 'error', 'Only people allowed to manage taxes can change them.'); }
    $id = (int) ($_POST['id'] ?? 0);
    $t = fn ($k, $n = 255) => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n);
    $status = $t('status', 30); $reason = $t('status_reason', 2000); $name = $t('name', 120); $cat = $t('category', 60);
    if (!isset(TAX_STATUSES[$status])) { tx_go('taxes.php?id=' . $id, 'error', 'Choose a status.'); }
    if (mb_strlen($reason) < 10) { tx_go('taxes.php?id=' . $id, 'error', 'Explain why this status applies (at least a sentence).'); }
    $freq = isset(TAX_FREQ[$_POST['frequency'] ?? '']) ? $_POST['frequency'] : 'monthly';
    $day = max(1, min(31, (int) ($_POST['due_day'] ?? 15))); $off = max(-11, min(12, (int) ($_POST['due_offset_months'] ?? 1)));
    $reg = $t('registration_no', 60) ?: null; $regOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $t('registered_on', 10)) ? $t('registered_on', 10) : null;
    $th = $t('threshold_amount', 20) !== '' ? (float) str_replace(',', '', $t('threshold_amount', 20)) : null; $thn = $t('threshold_note') ?: null; $notes = $t('notes', 2000) ?: null;
    if ($status === 'Registered' && !$reg) { tx_go('taxes.php?id=' . $id, 'error', 'Give the registration number (TIN / certificate) for a Registered tax.'); }
    $u = tx_uid(); $now = tax_now();
    if ($id) {
        $old = tax_type($conn, $id); if (!$old) { tx_go('taxes.php', 'error', 'Tax not found.'); }
        $s = mysqli_prepare($conn, 'UPDATE tax_types SET status = ?, status_reason = ?, registration_no = ?, registered_on = ?, threshold_amount = ?, threshold_note = ?, frequency = ?, due_day = ?, due_offset_months = ?, notes = ?, updated_by = ?, updated_at = ? WHERE id = ?');
        mysqli_stmt_bind_param($s, 'ssssdssiisisi', $status, $reason, $reg, $regOn, $th, $thn, $freq, $day, $off, $notes, $u, $now, $id); mysqli_stmt_execute($s);
        $ch = []; foreach (['status', 'registration_no', 'frequency', 'due_day', 'due_offset_months'] as $k) { $nv = ['status' => $status, 'registration_no' => $reg, 'frequency' => $freq, 'due_day' => $day, 'due_offset_months' => $off][$k]; if ((string) $old[$k] !== (string) $nv) { $ch[] = $k . ': ' . $old[$k] . ' → ' . $nv; } }
        tax_log($conn, 'tax', $id, 'updated', ($ch ? implode('; ', $ch) . '. ' : '') . 'Reason: ' . $reason, $u);
        if ($old['status'] !== $status) { access_log($conn, $u, null, null, 'tax_status', $old['name'] . ': ' . $old['status'] . ' → ' . $status); }
    } else {
        if ($name === '' || $cat === '') { tx_go('taxes.php?id=new', 'error', 'Give the name and category of the tax.'); }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $t('code', 20))) ?: strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name), 0, 6));
        if (tax_type_by_code($conn, $code)) { tx_go('taxes.php?id=new', 'error', 'The code ' . $code . ' is already used.'); }
        $s = mysqli_prepare($conn, 'INSERT INTO tax_types (code, name, category, status, status_reason, registration_no, registered_on, threshold_amount, threshold_note, frequency, due_day, due_offset_months, notes, sort_order, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 99, ?, ?)');
        mysqli_stmt_bind_param($s, 'sssssssdssiisis', $code, $name, $cat, $status, $reason, $reg, $regOn, $th, $thn, $freq, $day, $off, $notes, $u, $now); mysqli_stmt_execute($s);
        $id = (int) mysqli_insert_id($conn); tax_log($conn, 'tax', $id, 'created', $name . ' (' . $status . '): ' . $reason, $u);
    }
    tax_sweep($conn, true);
    tx_go('taxes.php?id=' . $id, 'success', 'Saved. Obligations and estimates were recalculated.');
}
$sel = $_GET['id'] ?? '';
$tax = ctype_digit((string) $sel) ? tax_type($conn, (int) $sel) : null;
$isNew = $sel === 'new' && $can;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
tx_tabs($conn, 'taxes.php', 'Taxes & status', $can ? '<a href="?id=new" class="btn btn-outline-primary btn-sm"><i class="bi bi-plus"></i> Add a tax</a>' : '');
?>
<div class="row g-3">
<div class="col-lg-5"><div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table tx-tbl mb-0" data-no-export>
    <?php foreach (tax_types($conn) as $t) { ?><tr class="<?= $tax && (int) $tax['id'] === (int) $t['id'] ? 'table-active' : ''; ?>"><td class="ps-3"><a href="?id=<?= (int) $t['id']; ?>" class="text-decoration-none fw-semibold"><?= tax_e($t['name']); ?></a><div class="tx-note"><?= tax_e($t['category']); ?> · <?= tax_e(TAX_FREQ[$t['frequency']] ?? ''); ?></div></td><td class="text-end pe-3"><?= tx_pill($t['status']); ?></td></tr><?php } ?>
</table></div></div>
<div class="tx-note mt-2"><?php foreach (TAX_STATUSES as $k => $v) { ?><div><strong><?= tax_e($k); ?></strong>: <?= tax_e($v); ?></div><?php } ?></div></div>
<div class="col-lg-7">
<?php if ($tax || $isNew) { $t = $tax ?: ['id' => 0, 'code' => '', 'name' => '', 'category' => '', 'status' => 'Applicable', 'status_reason' => '', 'registration_no' => '', 'registered_on' => '', 'threshold_amount' => '', 'threshold_note' => '', 'frequency' => 'monthly', 'due_day' => 15, 'due_offset_months' => 1, 'notes' => '']; ?>
    <?php if ($tax) { $obs = tax_observations($conn, $tax); ?>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><div class="d-flex justify-content-between"><h5 class="mb-1"><?= tax_e($tax['name']); ?></h5><?= tx_pill($tax['status']); ?></div>
        <div class="small mb-2"><?= nl2br(tax_e($tax['status_reason'])); ?></div>
        <?php if ($obs) { ?><div class="small border-top pt-2"><div class="fw-semibold">What MY MOTIVE's records show</div><ul class="mb-0 ps-3"><?php foreach ($obs as $l) { ?><li><?= $l; ?></li><?php } ?></ul></div><?php } ?>
        <div class="small border-top pt-2 mt-2"><div class="fw-semibold">Rules in force today</div>
        <?php $rs = tax_rules_on($conn, (int) $tax['id'], date('Y-m-d')); if (!$rs) { ?><span class="text-muted">None approved.</span><?php } foreach ($rs as $r) { ?><div><?= tax_e($r['name']); ?>: <strong><?= tax_e(tax_rule_rate($r)); ?></strong> <span class="tx-note">(<?= tax_e(TAX_PAYERS[$r['payer']] ?? $r['payer']); ?>, since <?= tx_d($r['effective_from']); ?>)</span></div><?php } ?>
        <a href="rules.php?tax=<?= (int) $tax['id']; ?>" class="small">All rules and history</a></div>
        <?php if ($tax['registration_no']) { ?><div class="small mt-2">Registration: <strong><?= tax_e($tax['registration_no']); ?></strong><?= $tax['registered_on'] ? ' since ' . tx_d($tax['registered_on']) : ''; ?></div><?php } ?>
        <div class="small mt-1 text-muted">Deadline: day <?= (int) $tax['due_day']; ?>, <?= (int) $tax['due_offset_months']; ?> month(s) after the end of each <?= tax_e(['monthly' => 'month', 'quarterly' => 'quarter', 'annual' => 'year'][$tax['frequency']] ?? 'filing'); ?> period.</div>
    </div></div>
    <?php } ?>
    <?php if ($can) { ?>
    <div class="card border-0 shadow-sm"><div class="card-body"><h6><?= $isNew ? 'Add a tax' : 'Change status and details'; ?></h6>
    <form method="POST" class="row g-2 small"><?= tx_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $t['id']; ?>">
        <?php if ($isNew) { ?><div class="col-md-6"><label class="form-label mb-0">Name</label><input name="name" class="form-control form-control-sm" required></div>
        <div class="col-md-3"><label class="form-label mb-0">Category</label><input name="category" class="form-control form-control-sm" required placeholder="e.g. Excise"></div>
        <div class="col-md-3"><label class="form-label mb-0">Code</label><input name="code" maxlength="20" class="form-control form-control-sm" placeholder="e.g. EXC"></div><?php } ?>
        <div class="col-md-5"><label class="form-label mb-0">Status</label><select name="status" class="form-select form-select-sm"><?php foreach (TAX_STATUSES as $k => $v) { ?><option <?= $t['status'] === $k ? 'selected' : ''; ?>><?= tax_e($k); ?></option><?php } ?></select></div>
        <div class="col-md-4"><label class="form-label mb-0">Registration no. (TIN / certificate)</label><input name="registration_no" maxlength="60" class="form-control form-control-sm" value="<?= tax_e($t['registration_no']); ?>"></div>
        <div class="col-md-3"><label class="form-label mb-0">Registered on</label><input type="date" name="registered_on" class="form-control form-control-sm" value="<?= tax_e($t['registered_on']); ?>"></div>
        <div class="col-12"><label class="form-label mb-0">Why this status (shown to management)</label><textarea name="status_reason" rows="3" class="form-control form-control-sm" required><?= tax_e($t['status_reason']); ?></textarea></div>
        <div class="col-md-4"><label class="form-label mb-0">Threshold (RWF)</label><input name="threshold_amount" class="form-control form-control-sm" value="<?= tax_e($t['threshold_amount']); ?>"></div>
        <div class="col-md-8"><label class="form-label mb-0">Threshold applies to</label><input name="threshold_note" class="form-control form-control-sm" value="<?= tax_e($t['threshold_note']); ?>"></div>
        <div class="col-md-4"><label class="form-label mb-0">Filing</label><select name="frequency" class="form-select form-select-sm"><?php foreach (TAX_FREQ as $k => $v) { ?><option value="<?= $k; ?>" <?= $t['frequency'] === $k ? 'selected' : ''; ?>><?= $v; ?></option><?php } ?></select></div>
        <div class="col-md-4"><label class="form-label mb-0">Due on day</label><input type="number" name="due_day" min="1" max="31" class="form-control form-control-sm" value="<?= (int) $t['due_day']; ?>"></div>
        <div class="col-md-4"><label class="form-label mb-0">Months after the period</label><input type="number" name="due_offset_months" min="-11" max="12" class="form-control form-control-sm" value="<?= (int) $t['due_offset_months']; ?>" title="1 = the month after the period; negative = before the period ends (e.g. -11 for a yearly tax due in January)"></div>
        <div class="col-12"><label class="form-label mb-0">Notes</label><textarea name="notes" rows="2" class="form-control form-control-sm"><?= tax_e($t['notes']); ?></textarea></div>
        <div class="col-12"><button class="btn btn-primary btn-sm">Save</button> <span class="tx-note">Only Applicable and Registered taxes create obligations and reminders. VAT is charged on invoices only when its status is Registered.</span></div>
    </form></div></div>
    <?php } ?>
    <?php if ($tax) { $log = tax_rows($conn, "SELECT l.*, u.names FROM tax_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity = 'tax' AND l.entity_id = ? ORDER BY l.id DESC LIMIT 10", 'i', [(int) $tax['id']]); if ($log) { ?>
    <div class="small mt-3"><div class="fw-semibold">History</div><?php foreach ($log as $l) { ?><div class="border-bottom py-1"><span class="text-muted"><?= tx_d($l['created_at']); ?> · <?= tax_e($l['names'] ?: 'System'); ?>:</span> <?= tax_e($l['details']); ?></div><?php } ?></div>
    <?php } } ?>
<?php } else { ?><div class="text-muted small">Choose a tax to see why it applies, what the records show, its rules and its calendar.</div><?php } ?>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>