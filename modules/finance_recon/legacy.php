<?php
/**
 * NEW FILE: modules/finance_recon/legacy.php — LEGACY & TEST REVIEW (spec 5.3–5.4).
 *  1. Loans created before October 2026: what each one put into cash, the funds and the reports, and its review.
 *     An INVALID test / migration loan is removed from active reporting with the existing loan deletion (everything
 *     reversed, full snapshot kept). A legitimate loan is kept: mark it "Valid – keep".
 *  2. Transactions dated before August 2026, with the ones that look like tests first.
 *  3. Possible duplicates: two approved transactions with the same type, category, amount and date.
 * Nothing is removed only because of its date: each record is verified first.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/executive_delete_helpers.php';
fr_require($conn, 'view');
$L = fr_legacy($conn);
$can = frc($conn, 'correct');
$canLoan = $can && access_can('loans.executive_delete', $conn);
$tab = in_array($_GET['t'] ?? '', ['loans', 'tx', 'dups'], true) ? $_GET['t'] : 'loans';
$only = ($_GET['only'] ?? '') === 'test';
$txs = $L['tx'];
usort($txs, function ($a, $b) { return [$b['test'], $a['transaction_date']] <=> [$a['test'], $b['transaction_date']]; });
if ($only) { $txs = array_values(array_filter($txs, function ($t) { return $t['test']; })); }
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="legacy_review_' . $tab . '_' . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w');
    if ($tab === 'loans') { fputcsv($o, ['Loan', 'Created', 'Start', 'Lender', 'Type', 'Amount', 'Status', 'Principal repaid', 'Interest paid', 'Payments', 'In Capital Fund', 'Money received transaction', 'Review', 'Note']);
        foreach ($L['loans'] as $l) { fputcsv($o, ['LN-' . str_pad((string) $l['id'], 6, '0', STR_PAD_LEFT), $l['created_at'], $l['loan_start_date'], $l['lender'], $l['loan_type'], $l['loan_amount'], $l['status'], $l['principal_repaid'], $l['interest_paid'], $l['payments'], $l['in_fund'], $l['received_transaction_id'] ? tx_reference((int) $l['received_transaction_id']) . ' ' . $l['rx_status'] : '', $l['review'], $l['review_note']]); } }
    elseif ($tab === 'tx') { fputcsv($o, ['Transaction', 'Date', 'Type', 'Category', 'Expense category', 'Amount', 'Status', 'Fund entries', 'Recorded by', 'Description', 'Looks like a test', 'Review', 'Note']);
        foreach ($txs as $t) { fputcsv($o, [tx_reference((int) $t['id']), $t['transaction_date'], $t['transaction_type'], $t['category'], $t['expense_category'], $t['amount'], $t['status'], $t['fund_entries'], $t['by_name'], $t['description'], $t['test'] ? 'yes' : '', $t['review'], $t['review_note']]); } }
    else { fputcsv($o, ['First', 'Second', 'Date', 'Type', 'Category', 'Amount', 'First description', 'Second description', 'Review']);
        foreach ($L['dups'] as $d) { fputcsv($o, [tx_reference((int) $d['a_id']), tx_reference((int) $d['b_id']), $d['transaction_date'], $d['transaction_type'], $d['category'], $d['amount'], $d['a_desc'], $d['b_desc'], $d['review']]); } }
    exit;
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fr_tabs($conn, 'legacy.php', 'Legacy & test review', '<a href="?t=' . $tab . '&export=csv" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download"></i> Excel (CSV)</a>');
$csrf = fr_csrf_field();
$back = 'legacy.php?t=' . $tab . ($only ? '&only=test' : '');
$reviewForm = function (string $type, int $id, string $cur, string $note) use ($csrf, $back) {
    $o = '<form method="post" action="action.php" class="d-flex flex-wrap gap-1">' . $csrf . '<input type="hidden" name="do" value="review"><input type="hidden" name="type" value="' . $type . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="back" value="' . fr_e($back) . '">'
        . '<select name="status" class="form-select form-select-sm" style="width:auto">';
    foreach (FR_REVIEW as $x) { $o .= '<option ' . ($cur === $x ? 'selected' : '') . '>' . fr_e($x) . '</option>'; }
    return $o . '</select><input name="reason" value="' . fr_e($note) . '" class="form-control form-control-sm" style="width:200px" placeholder="What you checked"><button class="btn btn-outline-primary btn-sm py-0">Save</button></form>';
};
$fixForm = function (string $do, string $type, int $id, string $label) use ($csrf, $back) {
    return '<form method="post" action="action.php" class="mt-1" onsubmit="return confirm(\'This removes the record from active reporting (reversed, never erased). Continue?\')">' . $csrf . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="type" value="' . $type . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="back" value="' . fr_e($back) . '">'
        . '<input name="reason" class="form-control form-control-sm mb-1" placeholder="Why it is invalid (test, migration, duplicate…) — 15+ characters"><input name="verification" class="form-control form-control-sm mb-1" placeholder="What you verified (no bank movement, no contract, person asked…)">'
        . '<div class="d-flex gap-1"><input name="confirm" class="form-control form-control-sm" style="width:140px" placeholder="Type CORRECT"><button class="btn btn-danger btn-sm py-0">' . $label . '</button></div></form>';
};
?>
<div class="d-flex gap-2 mb-2 small">
    <a href="?t=loans" class="btn btn-sm <?= $tab === 'loans' ? 'btn-primary' : 'btn-light border'; ?>">Loans before Oct 2026 (<?= count($L['loans']); ?>)</a>
    <a href="?t=tx" class="btn btn-sm <?= $tab === 'tx' ? 'btn-primary' : 'btn-light border'; ?>">Transactions before Aug 2026 (<?= count($L['tx']); ?>)</a>
    <a href="?t=dups" class="btn btn-sm <?= $tab === 'dups' ? 'btn-primary' : 'btn-light border'; ?>">Possible duplicates (<?= count($L['dups']); ?>)</a>
</div>
<div class="small text-muted mb-2">Nothing is removed only because of its date. Verify each record first (contract, bank statement, the person who recorded it); keep legitimate ones as "Valid – keep" and correct their classification if needed.</div>

<?php if ($tab === 'loans') { ?>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm fr-tbl mb-0">
<thead><tr><th>Loan</th><th>Created / start</th><th>Lender</th><th class="text-end">Amount</th><th>Status</th><th class="text-end">Repaid (principal / interest)</th><th class="text-end">In Capital Fund</th><th>Money received</th><th style="min-width:300px">Review</th></tr></thead><tbody>
<?php foreach ($L['loans'] as $l) { $plan = $l['status'] !== 'Deleted' ? exec_loan_plan($conn, (int) $l['id']) : null; ?>
<tr><td><a href="../loans/view.php?id=<?= (int) $l['id']; ?>">LN-<?= str_pad((string) $l['id'], 6, '0', STR_PAD_LEFT); ?></a></td><td class="text-nowrap"><?= fr_e(substr($l['created_at'], 0, 10)); ?><div class="text-muted">start <?= fr_e($l['loan_start_date']); ?></div></td>
    <td><?= fr_e($l['lender']); ?><div class="text-muted"><?= fr_e($l['loan_type']); ?></div></td><td class="text-end"><?= number_format((float) $l['loan_amount'], 0); ?></td><td><?= fr_e($l['status']); ?></td>
    <td class="text-end"><?= number_format((float) $l['principal_repaid'], 0); ?> / <?= number_format((float) $l['interest_paid'], 0); ?><div class="text-muted"><?= (int) $l['payments']; ?> payment(s)</div></td><td class="text-end"><?= number_format((float) $l['in_fund'], 0); ?></td>
    <td><?= $l['received_transaction_id'] ? fr_e(tx_reference((int) $l['received_transaction_id']) . ' · ' . $l['rx_status']) : '<span class="text-muted">none</span>'; ?></td>
    <td><?= fr_pill($l['review']); ?> <?= $can ? $reviewForm('loan', (int) $l['id'], $l['review'], $l['review_note']) : fr_e($l['review_note']); ?>
        <?php if ($plan && $plan['loan']) { ?><div class="text-muted mt-1">Removing it would reverse <?= count($plan['movements']); ?> fund entr<?= count($plan['movements']) === 1 ? 'y' : 'ies'; ?> and <?= count($plan['transactions']); ?> transaction(s)<?= $plan['problems'] ? ' — <span class="text-danger">' . fr_e(implode(' ', $plan['problems'])) . '</span>' : ''; ?>.</div>
            <?php if ($canLoan && !$plan['problems'] && $l['review'] === 'Invalid – test / migration record') { echo $fixForm('exclude_loan', 'loan', (int) $l['id'], 'Remove the invalid loan'); } elseif ($can && !$canLoan) { echo '<div class="text-muted">Removing a loan also needs the loan deletion permission.</div>'; } elseif ($can && $l['review'] !== 'Invalid – test / migration record') { echo '<div class="text-muted">Mark it "Invalid" after verifying, to remove it.</div>'; } ?>
        <?php } ?></td></tr>
<?php } ?>
<?php if (!$L['loans']) { ?><tr><td colspan="9" class="text-center text-muted py-4">No loan created before 1 October 2026.</td></tr><?php } ?>
</tbody></table></div></div>
<?php } elseif ($tab === 'tx') { ?>
<div class="mb-2 small"><a href="?t=tx<?= $only ? '' : '&only=test'; ?>"><?= $only ? 'Show all' : 'Show only those that look like tests'; ?></a></div>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm fr-tbl mb-0">
<thead><tr><th>Transaction</th><th>Date</th><th>Type / category</th><th class="text-end">Amount</th><th>Status</th><th>Fund entries</th><th>Description</th><th style="min-width:300px">Review</th></tr></thead><tbody>
<?php foreach (array_slice($txs, 0, 300) as $t) { ?>
<tr><td><a href="../transactions/view.php?id=<?= (int) $t['id']; ?>"><?= fr_e(tx_reference((int) $t['id'])); ?></a><?= $t['test'] ? '<div><span class="fr-pill" style="background:#FFF4D6;color:#6B4E00">looks like a test</span></div>' : ''; ?></td><td class="text-nowrap"><?= fr_e($t['transaction_date']); ?></td>
    <td><?= fr_e($t['transaction_type']); ?><div class="text-muted"><?= fr_e($t['category'] . ($t['expense_category'] ? ' / ' . $t['expense_category'] : '')); ?></div></td><td class="text-end"><?= number_format((float) $t['amount'], 0); ?></td><td><?= fr_e($t['status']); ?></td>
    <td><?= (int) $t['fund_entries'] ? (int) $t['fund_entries'] : '<span class="text-danger">none</span>'; ?></td><td><?= fr_e(mb_substr((string) $t['description'], 0, 120)); ?><div class="text-muted">by <?= fr_e($t['by_name'] ?: '—'); ?></div></td>
    <td><?= fr_pill($t['review']); ?> <?= $can ? $reviewForm('transaction', (int) $t['id'], $t['review'], $t['review_note']) : fr_e($t['review_note']); ?>
        <?php if ($can && $t['review'] === 'Invalid – test / migration record' && $t['status'] !== 'deleted') { echo $fixForm('exclude_tx', 'transaction', (int) $t['id'], 'Exclude the invalid transaction'); } ?></td></tr>
<?php } ?>
<?php if (!$txs) { ?><tr><td colspan="8" class="text-center text-muted py-4">No transaction dated before 1 August 2026<?= $only ? ' that looks like a test' : ''; ?>.</td></tr><?php } ?>
</tbody></table></div></div>
<?php if (count($txs) > 300) { ?><div class="small text-muted mt-1">First 300 shown; the Excel export has all <?= count($txs); ?>.</div><?php } ?>
<?php } else { ?>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm fr-tbl mb-0">
<thead><tr><th>Date</th><th>Type / category</th><th class="text-end">Amount</th><th>First</th><th>Second</th><th style="min-width:300px">Review of the second</th></tr></thead><tbody>
<?php foreach ($L['dups'] as $d) { ?>
<tr><td class="text-nowrap"><?= fr_e($d['transaction_date']); ?></td><td><?= fr_e($d['transaction_type'] . ' · ' . $d['category']); ?></td><td class="text-end"><?= number_format((float) $d['amount'], 0); ?></td>
    <td><a href="../transactions/view.php?id=<?= (int) $d['a_id']; ?>"><?= fr_e(tx_reference((int) $d['a_id'])); ?></a><div class="text-muted"><?= fr_e(mb_substr((string) $d['a_desc'], 0, 80)); ?></div></td>
    <td><a href="../transactions/view.php?id=<?= (int) $d['b_id']; ?>"><?= fr_e(tx_reference((int) $d['b_id'])); ?></a><div class="text-muted"><?= fr_e(mb_substr((string) $d['b_desc'], 0, 80)); ?></div></td>
    <td><?= fr_pill($d['review']); ?> <?= $can ? $reviewForm('dup', (int) $d['b_id'], $d['review'], '') : ''; ?>
        <?php if ($can && $d['review'] === 'Invalid – test / migration record' && !(int) $d['b_auto']) { echo $fixForm('exclude_tx', 'transaction', (int) $d['b_id'], 'Exclude the duplicate'); } ?></td></tr>
<?php } ?>
<?php if (!$L['dups']) { ?><tr><td colspan="6" class="text-center text-muted py-4">No possible duplicate found.</td></tr><?php } ?>
</tbody></table></div></div>
<?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>