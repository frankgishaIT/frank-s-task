<?php
/**
 * NEW FILE: modules/finance_recon/cleanup.php — TEST DATA CLEANUP (Task 5, spec 19). See includes/test_cleanup.php.
 *   1. Tick the test records (company loans, RM Credit Hub loans, transactions reviewed as test); orphans (money left
 *      behind by records that no longer exist) are listed and ticked automatically, except those marked CHECK.
 *   2. Preview: the cleanup is carried out inside a database transaction, the Balance Sheet, the fund ledger and the
 *      reconciliation are measured, and everything is rolled back. Nothing is saved.
 *   3. Apply: the same, saved, after typing REMOVE and giving the reason. Logged in the Corrections log.
 * Permissions: finance_recon.view to see; finance_recon.correct to preview and apply; company loans also need
 * loans.executive_delete.
 */
require __DIR__ . '/common.php';
fr_require($conn, 'view');
require_once __DIR__ . '/../../includes/test_cleanup.php';
tc_ensure($conn);
$canCorrect = frc($conn, 'correct');
$me = (int) ($_SESSION['user_id'] ?? 0);
$result = null; $err = null; $applied = false;
$sel = ['loans' => (array) ($_POST['loans'] ?? []), 'cl' => (array) ($_POST['cl'] ?? []), 'tx' => (array) ($_POST['tx'] ?? []), 'orphans' => (array) ($_POST['orphans'] ?? [])];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canCorrect) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
    if (!fr_csrf_ok()) { fr_go('cleanup.php', 'error', 'Your session expired. Please try again.'); }
    $do = (string) ($_POST['do'] ?? '');
    try {
        if ($do === 'apply') {
            if (trim((string) ($_POST['confirm'] ?? '')) !== 'REMOVE') { throw new RuntimeException('Type REMOVE (capital letters) to confirm.'); }
            $result = tc_run($conn, $sel, (string) ($_POST['reason'] ?? ''), $me, true); $applied = true;
        } else {
            $result = tc_run($conn, $sel, (string) ($_POST['reason'] ?? ''), $me, false);
        }
    } catch (RuntimeException $e) { $err = $e->getMessage(); }
}
$loans = tc_loans($conn); $cls = tc_cl_loans($conn); $txs = tc_test_tx($conn); $orphans = tc_orphans($conn);
$posted = $_SERVER['REQUEST_METHOD'] === 'POST';
$isSel = function (string $group, $v, bool $pre) use ($sel, $posted) { return $posted ? in_array((string) $v, array_map('strval', $sel[$group]), true) : $pre; };
$m = function ($v) { return number_format((float) $v, 2); };
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fr_tabs($conn, 'cleanup.php', 'Test data cleanup');
?>
<div class="small text-muted mb-2">Removes test records and every amount they left in cash, bank, income, receivables, liabilities and the funds. Genuine records are never touched: only what you tick, plus <b>orphans</b> (money whose record no longer exists). Preview first: it shows the exact effect and saves nothing. Removed records are reversed and marked deleted (never erased), with a frozen copy in the audit trail.</div>
<?php if ($err) { ?><div class="alert alert-danger py-2 small"><?= fr_e($err); ?></div><?php } ?>

<?php if ($result) { ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <h6 class="fw-bold mb-1"><?= $applied ? '<span class="text-success">Done: the test records were removed.</span>' : 'Preview: what the cleanup would change (nothing was saved)'; ?></h6>
    <div class="small text-muted mb-2"><?= (int) $result['counts']['loans']; ?> company loan(s), <?= (int) $result['counts']['cl']; ?> RM Credit Hub loan(s), <?= (int) $result['counts']['tx']; ?> transaction(s), <?= (int) $result['counts']['orphans']; ?> orphan(s).</div>
    <div class="table-responsive"><table class="table table-sm fr-tbl mb-2"><thead><tr class="table-light"><th>Figure</th><th class="text-end">Now<?= $applied ? ' (before)' : ''; ?></th><th class="text-end"><?= $applied ? 'After' : 'After cleanup'; ?></th><th class="text-end">Change</th></tr></thead><tbody>
    <?php foreach ($result['before'] as $k => $v) { if ($k[0] === '_') { continue; } $a = (float) $result['after'][$k]; $d = round($a - (float) $v, 2); ?>
        <tr<?= abs($d) > 0.004 ? ' class="table-warning"' : ''; ?>><td><?= fr_e($k); ?></td><td class="text-end"><?= $m($v); ?></td><td class="text-end fw-semibold"><?= $m($a); ?></td><td class="text-end"><?= abs($d) > 0.004 ? fr_amt($d) : '—'; ?></td></tr>
    <?php } ?></tbody></table></div>
    <details<?= $applied ? '' : ' open'; ?>><summary class="small fw-semibold">Every change (<?= count($result['lines']); ?>)</summary><ul class="small mb-0 mt-1"><?php foreach ($result['lines'] as $l) { ?><li><?= nl2br(fr_e($l)); ?></li><?php } ?></ul></details>
    <?php if (!$applied && $canCorrect) { ?>
    <form method="post" class="row g-2 align-items-end mt-2 border-top pt-2"><?= fr_csrf_field(); ?><input type="hidden" name="do" value="apply">
        <?php foreach ($sel as $g => $vals) { foreach ($vals as $v) { ?><input type="hidden" name="<?= $g; ?>[]" value="<?= fr_e($v); ?>"><?php } } ?>
        <div class="col-md-6"><label class="form-label small mb-0">Reason (kept in the Corrections log)</label><input name="reason" class="form-control form-control-sm" minlength="10" required value="<?= fr_e($_POST['reason'] ?? 'Records created while testing the system'); ?>"></div>
        <div class="col-md-3"><label class="form-label small mb-0">Type <b>REMOVE</b> to confirm</label><input name="confirm" class="form-control form-control-sm" autocomplete="off" required></div>
        <div class="col-md-3"><button class="btn btn-sm btn-danger w-100">Apply the cleanup</button></div>
    </form>
    <?php } ?>
</div></div>
<?php } ?>

<?php if ($applied) { ?><a href="cleanup.php" class="btn btn-sm btn-outline-primary mb-3">Check again</a> <a href="index.php" class="btn btn-sm btn-outline-secondary mb-3">Reconciliation overview</a><?php } else { ?>
<form method="post"><?= fr_csrf_field(); ?><input type="hidden" name="do" value="preview">
<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 fw-semibold">1. Orphans: money whose record no longer exists <span class="fw-normal small text-muted">(found automatically; the suspected cause of the difference)</span></div>
    <div class="table-responsive"><table class="table table-sm fr-tbl mb-0"><thead><tr class="table-light"><th style="width:28px"></th><th>Record</th><th class="text-end">Amount (RWF)</th><th>Why it is an orphan</th></tr></thead><tbody>
    <?php foreach ($orphans as $o) { ?><tr><td><input type="checkbox" class="form-check-input" name="orphans[]" value="<?= fr_e($o[0]); ?>" <?= $isSel('orphans', $o[0], $o[5]) ? 'checked' : ''; ?>></td><td><?= fr_e($o[2]); ?></td><td class="text-end"><?= $m($o[3]); ?></td><td class="small<?= $o[5] ? '' : ' text-warning-emphasis'; ?>"><?= fr_e($o[4]); ?></td></tr><?php } ?>
    <?php if (!$orphans) { ?><tr><td colspan="4" class="text-muted small p-2">No orphan found: every amount belongs to an existing record.</td></tr><?php } ?>
    </tbody></table></div>
</div></div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 fw-semibold">2. Company loans <span class="fw-normal small text-muted">(tick the test loans; everything linked is reversed: money received, repayments, interest, fees, fund entries)</span></div>
    <div class="table-responsive"><table class="table table-sm fr-tbl mb-0"><thead><tr class="table-light"><th style="width:28px"></th><th>Loan</th><th>Start</th><th class="text-end">Amount</th><th>Status</th><th>Payments</th><th>Signs of a test</th></tr></thead><tbody>
    <?php foreach ($loans as $l) { ?><tr><td><input type="checkbox" class="form-check-input" name="loans[]" value="<?= (int) $l['id']; ?>" <?= $isSel('loans', $l['id'], $l['preselect']) ? 'checked' : ''; ?>></td>
        <td>LN-<?= str_pad((string) $l['id'], 6, '0', STR_PAD_LEFT); ?> · <?= fr_e($l['lender']); ?> <span class="text-muted">(<?= fr_e($l['loan_type']); ?>)</span></td><td class="text-nowrap"><?= fr_e($l['loan_start_date']); ?></td>
        <td class="text-end"><?= $m($l['loan_amount']); ?></td><td><?= fr_e($l['status']); ?></td><td class="small"><?= (int) $l['n_pay']; ?> · RWF <?= number_format((float) $l['paid_rows']); ?></td>
        <td class="small text-danger"><?= fr_e(implode('; ', $l['flags'])); ?></td></tr><?php } ?>
    <?php if (!$loans) { ?><tr><td colspan="7" class="text-muted small p-2">No company loan.</td></tr><?php } ?>
    </tbody></table></div>
</div></div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 fw-semibold">3. RM Credit Hub loans with money recorded <span class="fw-normal small text-muted">(tick the test loans; disbursement, principal recovered, interest income and fund entries are reversed)</span></div>
    <div class="table-responsive"><table class="table table-sm fr-tbl mb-0"><thead><tr class="table-light"><th style="width:28px"></th><th>Loan</th><th>Customer</th><th class="text-end">Amount</th><th>Status</th><th>Verified payments</th><th class="text-end">Interest income</th><th>Signs of a test</th></tr></thead><tbody>
    <?php foreach ($cls as $a) { ?><tr><td><input type="checkbox" class="form-check-input" name="cl[]" value="<?= (int) $a['id']; ?>" <?= $isSel('cl', $a['id'], $a['preselect']) ? 'checked' : ''; ?>></td>
        <td class="text-nowrap"><?= fr_e($a['ref']); ?></td><td><?= fr_e($a['customer'] ?: '—'); ?></td><td class="text-end"><?= $m($a['approved_amount']); ?></td><td><?= fr_e($a['status']); ?></td>
        <td class="small"><?= (int) $a['n_pay']; ?> · RWF <?= number_format((float) $a['paid']); ?></td><td class="text-end"><?= $m($a['interest']); ?></td><td class="small text-danger"><?= fr_e(implode('; ', $a['flags'])); ?></td></tr><?php } ?>
    <?php if (!$cls) { ?><tr><td colspan="8" class="text-muted small p-2">No RM Credit Hub loan has money recorded.</td></tr><?php } ?>
    </tbody></table></div>
</div></div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 fw-semibold">4. Transactions reviewed as test / migration records <span class="fw-normal small text-muted">(Legacy &amp; test review; still counted)</span></div>
    <div class="table-responsive"><table class="table table-sm fr-tbl mb-0"><thead><tr class="table-light"><th style="width:28px"></th><th>Transaction</th><th>Date</th><th>Type · category</th><th class="text-end">Amount</th><th>Review note</th></tr></thead><tbody>
    <?php foreach ($txs as $t) { ?><tr><td><input type="checkbox" class="form-check-input" name="tx[]" value="<?= (int) $t['id']; ?>" <?= $isSel('tx', $t['id'], true) ? 'checked' : ''; ?>></td><td><?= fr_e(tx_reference((int) $t['id'])); ?> · <?= fr_e(mb_strimwidth((string) $t['description'], 0, 60, '…')); ?></td>
        <td class="text-nowrap"><?= fr_e($t['transaction_date']); ?></td><td><?= fr_e($t['transaction_type'] . ' · ' . $t['category']); ?></td><td class="text-end"><?= $m($t['amount']); ?></td><td class="small"><?= fr_e($t['review_note']); ?></td></tr><?php } ?>
    <?php if (!$txs) { ?><tr><td colspan="6" class="text-muted small p-2">None. Mark test transactions in <a href="legacy.php">Legacy &amp; test review</a> first.</td></tr><?php } ?>
    </tbody></table></div>
</div></div>
<?php if ($canCorrect) { ?>
<div class="d-flex flex-wrap gap-2 align-items-center mb-3"><input name="reason" class="form-control form-control-sm" style="max-width:420px" placeholder="Reason (e.g. Records created while testing the system)" value="<?= fr_e($_POST['reason'] ?? ''); ?>">
    <button class="btn btn-sm btn-primary"><i class="bi bi-eye"></i> Preview the cleanup (saves nothing)</button></div>
<?php } else { ?><div class="small text-muted mb-3">You can see this page; the cleanup needs the permission "Financial Reconciliation: correct".</div><?php } ?>
</form>
<?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>