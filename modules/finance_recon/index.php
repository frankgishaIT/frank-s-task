<?php
/**
 * NEW FILE: modules/finance_recon/index.php — FINANCIAL RECONCILIATION overview.
 * The bridge from the cash the Balance Sheet showed before the fixes, through the two formula errors fixed and every
 * group of records that make the Balance Sheet and the funds differ, to the fund ledger and the Financial Accounts.
 * ?export=csv gives the reconciliation report (original balance, verified balance, difference, root cause, correction,
 * financial impact, status).
 */
require __DIR__ . '/common.php';
fr_require($conn, 'view');
$R = fr_reconcile($conn);
$A = $R['accounts'];
$checks = fr_rows($conn, 'SELECT * FROM fr_checks ORDER BY id DESC LIMIT 14');
$nCorr = (int) (fr_rows($conn, 'SELECT COUNT(*) n FROM fr_corrections')[0]['n'] ?? 0);
$errors = array_values(array_filter($R['groups'], function ($g) { return $g['kind'] === 'error'; }));
$errSum = array_sum(array_column($errors, 'diff'));

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="financial_reconciliation_' . date('Y-m-d_Hi') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['MY MOTIVE – Financial reconciliation report', date('d M Y H:i')]);
    fputcsv($o, ['Item', 'Original balance', 'Verified balance', 'Difference', 'Root cause', 'Correction', 'Financial impact', 'Status']);
    fputcsv($o, ['Balance Sheet cash & bank', $R['old_cash'], $R['bs_cash'], round($R['old_cash'] - $R['bs_cash'], 2), 'Formula errors A (loan repayments from the Capital Fund added back: ' . $R['bug_repay'] . ') and B (fund transfers counted as capital: ' . $R['bug_xfer'] . ')', 'Balance Sheet formula fixed', 'Balance Sheet cash, equity (capital put in), Financial Position', 'Corrected']);
    fputcsv($o, ['Balance Sheet cash vs fund ledger', $R['bs_cash'], $R['ledger_cash'], $R['diff'], count($R['items']) . ' records (see below)', 'Review each record', 'Balance Sheet, Funds', $errors ? 'Pending verification' : 'Explained']);
    if ($A['exists']) { fputcsv($o, ['Fund ledger vs Financial Accounts', $R['ledger_cash'], $A['total'], $A['diff'], 'History before account tracking ' . $A['before_tracking'] . '; opening balances ' . $A['opening'] . '; adjustments ' . $A['adjustments'] . '; movements not linked to an account ' . $A['unassigned'], 'Link movements / verify opening balances', 'Financial Accounts, Funds', abs($A['diff']) < 1 ? 'Corrected' : 'Pending verification']); }
    // NEW (spec 21): integration checks — service cost, automatic expenses, late payment charges, adjustments.
    $svcGap = fr_service_cost_gap($conn); $svcMiss = round(array_sum(array_column($svcGap, 'missing')), 2); $svcN = count(array_filter($svcGap, function ($g) { return abs($g['missing']) >= 0.01; }));
    $svcIn = (float) (fr_rows($conn, "SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN amount ELSE -amount END), 0) v FROM fund_movements WHERE ref_type = 'SALE_SVC_COST'")[0]['v'] ?? 0);
    fputcsv($o, ['Service cost (20%) of paid sales in the RM Capital Fund', round($svcIn + $svcMiss, 2), $svcIn, $svcMiss, $svcN . ' paid sales without it', 'Integration fixes › post the service cost of past sales', 'Funds, Financial Accounts, Balance Sheet (not profit)', $svcN ? 'Pending correction' : 'Corrected']);
    $autoX = (float) (fr_rows($conn, "SELECT COALESCE(SUM(amount), 0) v FROM transactions WHERE transaction_type = 'Expense' AND status = 'approved' AND is_automatic = 1 AND category = 'Service'")[0]['v'] ?? 0);
    fputcsv($o, ['Expenses posted automatically (RM Tasker payments, bonuses, bank charges)', 0, $autoX, $autoX, 'Left out of the Income Statement and Expense Analysis', 'Now counted as operating expenses', 'Income Statement, Expense Analysis', 'Corrected']);
    if ($A['exists']) { $adjN = fr_rows($conn, "SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN direction = 'IN' THEN amount ELSE -amount END), 0) v FROM fa_adjustments WHERE status = 'Posted'")[0];
        fputcsv($o, ['Manual account adjustments (posted)', '', $adjN['v'], '', $adjN['n'] . ' adjustments', 'Review in Integration fixes; reverse those that only made up for missing money', 'Financial Accounts, Balance Sheet cash', 'Review']); }
    fputcsv($o, []);
    fputcsv($o, ['Every transaction and where it is reported']);   // NEW (spec 21, Task 5)
    fputcsv($o, ['Kind', 'Category', 'Entries', 'Amount', 'Reported in', 'In a fund', 'In an account (from tracking start)', 'Status']);
    foreach (fr_money_audit($conn) as $r) { fputcsv($o, [$r['kind'], $r['category'], $r['n'], $r['amount'], $r['where'], $r['fund_n'] . ' / ' . $r['n'], $r['acc_due'] ? $r['acc_n'] . ' / ' . $r['acc_due'] : '', $r['ok'] ? 'Reported' : 'Not in any report']); }
    fputcsv($o, []);
    fputcsv($o, ['Record', 'Date', 'What', 'Counted by the Balance Sheet', 'In the funds', 'Difference', 'Root cause', 'Explanation', 'Type', 'Flags', 'Review', 'Note']);
    foreach ($R['items'] as $i) { fputcsv($o, [$i['ref'], $i['date'], $i['what'], $i['bs'], $i['ledger'], $i['diff'], $i['cause_label'], $i['explain'], $i['kind'], implode(', ', $i['flags']), $i['review'], $i['review_note']]); }
    fputcsv($o, []);
    fputcsv($o, ['Corrections made']);
    fputcsv($o, ['Ref', 'Date', 'Record', 'Kind', 'Original', 'Corrected', 'Reason', 'Verification', 'Reports affected', 'BS cash before', 'BS cash after']);
    foreach (fr_rows($conn, 'SELECT * FROM fr_corrections ORDER BY id') as $c) { fputcsv($o, ['FR-' . str_pad((string) $c['id'], 5, '0', STR_PAD_LEFT), $c['created_at'], $c['record_ref'], $c['kind'], $c['original'], $c['corrected'], $c['reason'], $c['verification'], $c['affected'], $c['cash_before'], $c['cash_after']]); }
    exit;
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fr_tabs($conn, 'index.php', 'Financial reconciliation', '<a href="?export=csv" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download"></i> Reconciliation report (Excel)</a>');
?>
<div class="row g-2 mb-3">
    <div class="col-6 col-lg"><div class="fr-k"><div class="l">Balance Sheet cash before the fixes</div><div class="v"><?= fr_money($R['old_cash']); ?></div><div class="s">what was displayed</div></div></div>
    <div class="col-6 col-lg"><div class="fr-k"><div class="l">Balance Sheet cash now</div><div class="v"><?= fr_money($R['bs_cash']); ?></div><div class="s">every recorded sale, income, loan, capital and expense</div></div></div>
    <div class="col-6 col-lg"><div class="fr-k"><div class="l">Money in the funds</div><div class="v"><?= fr_money($R['ledger_cash']); ?></div><div class="s">fund ledger, stock and assets excluded</div></div></div>
    <div class="col-6 col-lg"><div class="fr-k"><div class="l">Money in Financial Accounts</div><div class="v"><?= $A['exists'] ? fr_money($A['total']) : '—'; ?></div><div class="s"><?= $A['exists'] ? 'bank, Mobile Money, cash' : 'no account set up'; ?></div></div></div>
    <div class="col-12 col-lg"><div class="fr-k" style="<?= $errors ? 'border-color:#F3B4B4;background:#FFF8F8' : 'border-color:#9AD9BD;background:#F4FBF7'; ?>"><div class="l">Records to correct</div><div class="v" style="color:<?= $errors ? '#B42318' : '#0A7A4B'; ?>"><?= array_sum(array_column($errors, 'n')); ?> · <?= fr_money($errSum); ?></div><div class="s"><?= $nCorr; ?> correction(s) made so far</div></div></div>
</div>

<div class="row g-3">
<div class="col-xl-7">
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <div class="fw-semibold mb-1">From the Balance Sheet figure to the money that really exists</div>
    <table class="table table-sm fr-bridge mb-0"><tbody>
        <tr><td>Cash &amp; bank shown by the Balance Sheet before the fixes</td><td class="text-end"><?= number_format($R['old_cash'], 2); ?></td><td></td></tr>
        <tr><td>− <b>Error A</b> (fixed): loan repayments paid from the RM Capital Fund were added back to cash (<?= count($R['bug_rows']['repay']); ?> entries)</td><td class="text-end"><?= fr_amt(-$R['bug_repay']); ?></td><td class="small text-muted">formula: MySQL ignored the case of 'loan' / 'LOAN'</td></tr>
        <tr><td>− <b>Error B</b> (fixed): transfers between funds counted as capital put in / taken out (<?= count($R['bug_rows']['xfer']); ?> entries)</td><td class="text-end"><?= fr_amt(-$R['bug_xfer']); ?></td><td class="small text-muted">money already counted when it came in</td></tr>
        <tr class="t"><td>Balance Sheet cash now (fixed formula)</td><td class="text-end"><?= number_format($R['bs_cash'], 2); ?></td><td></td></tr>
        <?php foreach ($R['groups'] as $g) { ?><tr><td>− <a href="records.php?cause=<?= fr_e($g['cause']); ?>"><?= fr_e($g['label']); ?></a> <span class="text-muted">(<?= (int) $g['n']; ?>)</span></td><td class="text-end"><?= fr_amt(-$g['diff']); ?></td><td><?= fr_pill($g['kind']); ?></td></tr><?php } ?>
        <tr class="t"><td>Money in the funds (fund ledger)</td><td class="text-end"><?= number_format($R['ledger_cash'], 2); ?></td><td></td></tr>
        <?php if ($A['exists']) { ?>
        <tr><td>− fund history before account tracking started (<?= fr_e($A['first_date']); ?>)</td><td class="text-end"><?= fr_amt(-$A['before_tracking']); ?></td><td class="small text-muted">replaced by the opening balances</td></tr>
        <tr><td>+ opening balances of the accounts</td><td class="text-end"><?= fr_amt($A['opening']); ?></td><td></td></tr>
        <tr><td>− movements not linked to any account yet (<?= (int) $A['unassigned_n']; ?>)</td><td class="text-end"><?= fr_amt(-$A['unassigned']); ?></td><td class="small"><a href="../fin_accounts/assign.php">link them</a></td></tr>
        <tr><td>+ account adjustments</td><td class="text-end"><?= fr_amt($A['adjustments']); ?></td><td></td></tr>
        <?php $resid = round($A['total'] - ($R['ledger_cash'] - $A['before_tracking'] + $A['opening'] - $A['unassigned'] + $A['adjustments']), 2); if (abs($resid) >= 0.01) { ?><tr><td>± other (movements dated before an account's own opening date)</td><td class="text-end"><?= fr_amt($resid); ?></td><td></td></tr><?php } ?>
        <tr class="t"><td>Money in Financial Accounts</td><td class="text-end"><?= number_format($A['total'], 2); ?></td><td></td></tr>
        <?php } ?>
    </tbody></table>
    <div class="small text-muted mt-2">"To correct": records that should not count, or count wrongly. "Timing" and "Rule": real money correctly in the Balance Sheet that the funds receive later (part-payments) or never (estimated service cost) — explained, nothing to delete.</div>
</div></div>
</div>
<div class="col-xl-5">
<?php if ($A['exists']) { ?><div class="card border-0 shadow-sm mb-3"><div class="card-body small"><div class="fw-semibold mb-1">Financial Accounts</div>
    <?php foreach ($A['list'] as $a) { if ($a['status'] !== 'Active' && abs($a['balance']) < 0.5) { continue; } ?><div class="d-flex justify-content-between border-bottom py-1"><span><?= fr_e($a['name']); ?> <span class="text-muted"><?= fr_e($a['type']); ?></span></span><b><?= fr_money($a['balance']); ?></b></div><?php } ?>
    <div class="text-muted mt-1">Check each balance against the real bank / MoMo statement in <a href="../fin_accounts/reconcile.php">Bank reconciliation</a>.</div></div></div><?php } ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body small"><div class="fw-semibold mb-1">Daily checks</div>
    <?php foreach ($checks as $c) { ?><div class="d-flex justify-content-between border-bottom py-1"><span><?= fr_e(date('d M Y', strtotime($c['checked_at']))); ?><?= (int) $c['alerted'] ? ' <span class="fr-pill" style="background:#FDECEC;color:#9B1C1C">alert sent</span>' : ''; ?></span><span>Balance Sheet − funds <b><?= number_format((float) $c['diff_bs_ledger'], 0); ?></b><?= $c['diff_ledger_accounts'] !== null ? ' · funds − accounts <b>' . number_format((float) $c['diff_ledger_accounts'], 0) . '</b>' : ''; ?></span></div><?php } ?>
    <?php if (!$checks) { ?><div class="text-muted">The first check runs when someone opens the Dashboard today.</div><?php } ?>
    <div class="text-muted mt-1">Run once a day. People with this page are alerted when a record makes the figures disagree or the difference changes.</div></div></div>
<div class="card border-0 shadow-sm"><div class="card-body small"><div class="fw-semibold mb-1">How the figures are kept consistent from now on</div>
    <ul class="mb-0 ps-3">
        <li>The Balance Sheet formula no longer counts loan repayments or fund transfers as money in.</li>
        <li>A Tasker payment, loan or other linked transaction cannot be deleted on its own: it is reversed from its source, with the reason.</li>
        <li>Possible duplicates (same type, category, amount and date) are flagged before saving.</li>
        <li>Every correction here is logged with original and corrected values and reverses entries instead of deleting them.</li>
    </ul></div></div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>