<?php
/**
 * NEW FILE (spec 21, Task 1): modules/finance_recon/integration.php — INTEGRATION FIXES.
 * Root causes found in the audit of Balance Sheet, funds and Financial Accounts, and their corrections:
 *   1b  The 20% service cost of service sales (the cost share under the profit rule, not profit) reached no fund:
 *       counted as cash, in no fund. New sales now post it to the RM Capital Fund when paid (ref SALE_SVC_COST).
 *       Past paid sales: "Post the service cost of past sales" — preview, then apply with a reason, what was verified
 *       and the typed word CORRECT. Each sale gets its own entry dated on the sale day; one line in the Corrections log.
 *   1d  Manual Financial Account adjustments that made up for that missing money: listed here to review. Reversing
 *       one keeps it (status Reversed, who, when, why) and logs the correction. Nothing is deleted.
 *   1a  RM Tasker payments, Tasker bonuses and bank charges posted automatically: now in the Income Statement and
 *       Expense Analysis (shown here as a check).
 *   1c  Late payment charges: sales invoices and customer loans, apart from revenue, interest and principal.
 * Permissions: finance_recon.view to see; finance_recon.correct to apply.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/fund_helpers.php';
require_once __DIR__ . '/../../includes/profit_rules.php';
fr_require($conn, 'view');
$canFix = frc($conn, 'correct');
$uid = (int) ($_SESSION['user_id'] ?? 0);
$hasFa = fr_has_table($conn, 'fa_accounts');
if ($hasFa) { require_once __DIR__ . '/../../includes/fin_accounts.php'; fa_ensure($conn); }
$trackStart = $hasFa ? fa_tracking_start($conn) : null;

/** Paid sales whose 20% service cost is not (fully) in the RM Capital Fund. */
$pending = function () use ($conn) {
    $gap = fr_service_cost_gap($conn);
    $ids = array_keys(array_filter($gap, function ($g) { return abs($g['missing']) >= 0.01; }));
    $rows = [];
    if ($ids) {
        foreach (fr_rows($conn, 'SELECT s.id, s.sale_date, s.total_amount, s.payment_method, c.name cname FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.id IN (' . implode(',', $ids) . ') ORDER BY s.sale_date, s.id') as $r) {
            $r += $gap[(int) $r['id']]; $rows[] = $r;
        }
    }
    return $rows;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fr_csrf_ok()) { fr_go('integration.php', 'error', 'The page had expired. Please try again.'); }
    if (!$canFix) { fr_go('integration.php', 'error', 'Only people allowed to make financial corrections can do this.'); }
    $do = (string) ($_POST['do'] ?? '');
    $reason = trim((string) ($_POST['reason'] ?? '')); $verify = trim((string) ($_POST['verification'] ?? ''));
    if (mb_strlen($reason) < 15) { fr_go('integration.php', 'error', 'Give the reason for the correction (at least 15 characters).'); }
    if (mb_strlen($verify) < 10) { fr_go('integration.php', 'error', 'Say what you verified before correcting.'); }
    if (($_POST['confirm'] ?? '') !== 'CORRECT') { fr_go('integration.php', 'error', 'Type CORRECT in capital letters to confirm.'); }
    try {
        if ($do === 'post_svc_cost') {
            $rows = $pending();
            if (!$rows) { throw new RuntimeException('Nothing to post: every paid sale already has its service cost in the RM Capital Fund.'); }
            $before = fr_reconcile($conn);
            $cap = fund_by_code($conn, 'CAPITAL'); if (!$cap) { throw new RuntimeException('RM Capital Fund was not found.'); }
            mysqli_begin_transaction($conn);
            fund_lock($conn, (int) $cap['id']);
            $posted = 0.0; $list = [];
            foreach ($rows as $r) {
                $v = capital_record_service_cost($conn, (int) $r['id'], $uid ?: null, (string) $r['sale_date']);
                if (abs($v) >= 0.01) { $posted += $v; $list[] = ['sale' => (int) $r['id'], 'date' => $r['sale_date'], 'amount' => $v]; }
            }
            mysqli_commit($conn);
            if ($hasFa) { try { fa_sync($conn); } catch (Throwable $e) { error_log('fa_sync after service cost: ' . $e->getMessage()); } }
            $after = fr_reconcile($conn);
            $ref = fr_log($conn, 'post_svc_cost', 'sale', 0, count($list) . ' paid sales', ['service_cost_in_capital_fund' => 0, 'sales' => count($list)],
                ['posted_to_capital_fund' => round($posted, 2), 'entries' => $list], $reason, $verify, 'RM Capital Fund, Funds Management, Financial Accounts (sales account), Balance Sheet (funds), Fund reports — the Income Statement does not change (the 20% was already a cost there)', $before, $after);
            fr_go('integration.php', 'success', 'Posted RWF ' . number_format($posted, 2) . ' of service cost for ' . count($list) . ' sales to the RM Capital Fund (correction FR-' . str_pad((string) $ref, 5, '0', STR_PAD_LEFT) . ').');
        }
        if ($do === 'reverse_adj' && $hasFa) {
            $id = (int) ($_POST['id'] ?? 0);
            $a = fr_rows($conn, "SELECT * FROM fa_adjustments WHERE id = $id AND status = 'Posted'")[0] ?? null;
            if (!$a) { throw new RuntimeException('Adjustment not found or already reversed.'); }
            $before = fr_reconcile($conn);
            $now = date('Y-m-d H:i:s'); $why = mb_substr('Financial reconciliation: ' . $reason, 0, 255);
            $s = mysqli_prepare($conn, "UPDATE fa_adjustments SET status = 'Reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ? WHERE id = ? AND status = 'Posted'");
            mysqli_stmt_bind_param($s, 'issi', $uid, $now, $why, $id); mysqli_stmt_execute($s);
            fa_audit($conn, 'adjustment', $id, 'reversed', $why);
            $after = fr_reconcile($conn);
            $ref = fr_log($conn, 'reverse_adjustment', 'adjustment', $id, 'Account adjustment #' . $id, ['status' => 'Posted', 'account_id' => (int) $a['account_id'], 'direction' => $a['direction'], 'amount' => (float) $a['amount'], 'date' => $a['adj_date'], 'reason' => $a['reason']],
                ['status' => 'Reversed'], $reason, $verify, 'Financial Accounts, Balance Sheet (cash)', $before, $after);
            fr_go('integration.php', 'success', 'Adjustment #' . $id . ' reversed (correction FR-' . str_pad((string) $ref, 5, '0', STR_PAD_LEFT) . ').');
        }
        throw new RuntimeException('Unknown action.');
    } catch (Throwable $e) {
        try { mysqli_rollback($conn); } catch (Throwable $x) {}
        fr_go('integration.php', 'error', $e->getMessage());
    }
}

$R = fr_reconcile($conn);
$A = $R['accounts'];
$rows = $pending();
$svcTotal = round(array_sum(array_column($rows, 'missing')), 2);
$svcAfterStart = $trackStart ? round(array_sum(array_map(function ($r) use ($trackStart) { return $r['sale_date'] >= $trackStart ? $r['missing'] : 0; }, $rows)), 2) : 0.0;
$byMonth = []; foreach ($rows as $r) { $m = substr($r['sale_date'], 0, 7); $byMonth[$m] = [($byMonth[$m][0] ?? 0) + 1, ($byMonth[$m][1] ?? 0) + $r['missing']]; } ksort($byMonth);
$svcPostedAll = (float) (fr_rows($conn, "SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN amount ELSE -amount END), 0) v FROM fund_movements WHERE ref_type = 'SALE_SVC_COST'")[0]['v'] ?? 0);
$adj = $hasFa ? fr_rows($conn, "SELECT j.*, a.name aname, f.name fname, u.names uname FROM fa_adjustments j JOIN fa_accounts a ON a.id = j.account_id LEFT JOIN funds f ON f.id = j.fund_id LEFT JOIN users u ON u.id = j.created_by WHERE j.status = 'Posted' ORDER BY j.adj_date, j.id") : [];
$adjNet = round(array_sum(array_map(function ($j) { return $j['direction'] === 'IN' ? (float) $j['amount'] : -(float) $j['amount']; }, $adj)), 2);
$auto = fr_rows($conn, "SELECT COALESCE(NULLIF(expense_category, ''), 'Other automatic expenses') cat, COUNT(*) n, SUM(amount) amt, MIN(transaction_date) d1, MAX(transaction_date) d2 FROM transactions
    WHERE transaction_type = 'Expense' AND status = 'approved' AND is_automatic = 1 AND category = 'Service' GROUP BY cat ORDER BY amt DESC");
$salesLate = fr_has_table($conn, 'credit_ledger') ? (float) (fr_rows($conn, "SELECT COALESCE(SUM(CASE WHEN entry_type = 'CHARGE' THEN amount WHEN entry_type = 'WAIVER' THEN -amount ELSE 0 END), 0) v FROM credit_ledger")[0]['v'] ?? 0) : 0.0;
$loanLateCharged = fr_has_table($conn, 'cl_late_fees') ? (float) (fr_rows($conn, 'SELECT COALESCE(SUM(amount), 0) v FROM cl_late_fees')[0]['v'] ?? 0) : 0.0;
$loanLateReceived = (float) (fr_rows($conn, "SELECT COALESCE(SUM(amount), 0) v FROM transactions WHERE transaction_type = 'Income' AND status = 'approved' AND category = 'Customer Loan Late Fees'")[0]['v'] ?? 0);
$loanPct = fr_has_table($conn, 'cl_settings') ? (string) (fr_rows($conn, "SELECT value FROM cl_settings WHERE name = 'late_fee_pct'")[0]['value'] ?? '0') : '0';
$pct = round((1 - SALES_SERVICE_PROFIT_RATE) * 100);
$audit = fr_money_audit($conn); $auditBad = array_filter($audit, function ($r) { return !$r['ok']; });

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fr_tabs($conn, 'integration.php', 'Integration fixes');
$form = function (string $do, string $label, string $note, array $hidden = []) use ($canFix) {
    if (!$canFix) { return; }
    echo '<form method="post" class="border rounded p-2 mt-2 bg-light small">' . fr_csrf_field() . '<input type="hidden" name="do" value="' . fr_e($do) . '">';
    foreach ($hidden as $k => $v) { echo '<input type="hidden" name="' . fr_e($k) . '" value="' . fr_e($v) . '">'; }
    echo '<div class="fw-semibold mb-1">' . fr_e($label) . '</div><div class="text-muted mb-2">' . fr_e($note) . '</div><div class="row g-2">'
        . '<div class="col-md-5"><label class="form-label mb-0">Reason</label><input name="reason" class="form-control form-control-sm" minlength="15" required></div>'
        . '<div class="col-md-4"><label class="form-label mb-0">What you verified</label><input name="verification" class="form-control form-control-sm" minlength="10" required></div>'
        . '<div class="col-md-2"><label class="form-label mb-0">Type CORRECT</label><input name="confirm" class="form-control form-control-sm" pattern="CORRECT" required autocomplete="off"></div>'
        . '<div class="col-md-1 d-flex align-items-end"><button class="btn btn-sm btn-primary w-100">Apply</button></div></div></form>';
};
?>
<div class="row g-2 mb-3">
    <div class="col-6 col-lg-3"><div class="fr-k"><div class="l">Balance Sheet cash</div><div class="v"><?= fr_money($R['bs_cash']); ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="fr-k"><div class="l">Money in the funds</div><div class="v"><?= fr_money($R['ledger_cash']); ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="fr-k"><div class="l">Money in Financial Accounts</div><div class="v"><?= $A['exists'] ? fr_money($A['total']) : '—'; ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="fr-k" style="<?= $svcTotal >= 0.01 ? 'border-color:#F3B4B4;background:#FFF8F8' : 'border-color:#9AD9BD;background:#F4FBF7'; ?>"><div class="l">Service cost not yet in the Capital Fund</div><div class="v"><?= fr_money($svcTotal); ?></div><div class="s"><?= count($rows); ?> paid sales</div></div></div>
</div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <h5 class="mb-1">1b · Service cost (<?= $pct; ?>%) of service sales → RM Capital Fund</h5>
    <p class="small text-muted mb-2">The profit rule counts <?= 100 - $pct; ?>% of a service's price as profit (shared by the four funds) and <?= $pct; ?>% as the cost of delivering it. That <?= $pct; ?>% is cost of sales, not profit, but it reached no fund: the Balance Sheet counted it as cash while no fund held it. <b>New sales now post it to the RM Capital Fund when they are paid</b> (and take it back if cancelled). Already in the Capital Fund: <b><?= fr_money($svcPostedAll); ?></b>. Net profit does not change: the Income Statement already counted the <?= $pct; ?>% as a cost.</p>
    <?php if (!$rows) { ?><div class="alert alert-success py-2 small mb-0">Every paid sale has its service cost in the RM Capital Fund.</div><?php } else { ?>
    <div class="row g-3">
        <div class="col-lg-5"><table class="table table-sm small fr-tbl mb-0"><thead><tr><th>Month</th><th class="text-end">Sales</th><th class="text-end">Service cost to post</th></tr></thead><tbody>
            <?php foreach ($byMonth as $m => [$n, $v]) { ?><tr><td><?= fr_e(date('M Y', strtotime($m . '-01'))); ?></td><td class="text-end"><?= (int) $n; ?></td><td class="text-end"><?= number_format($v, 2); ?></td></tr><?php } ?>
            <tr class="fw-bold"><td>Total</td><td class="text-end"><?= count($rows); ?></td><td class="text-end"><?= number_format($svcTotal, 2); ?></td></tr></tbody></table></div>
        <div class="col-lg-7 small">
            <div class="fw-semibold mb-1">What posting does</div>
            <ul class="mb-2 ps-3">
                <li>One entry per sale in the RM Capital Fund, dated on the sale day, linked to the sale (trail: sale → <?= $pct; ?>% of its services → Capital Fund).</li>
                <li>Money in the funds rises by <?= fr_money($svcTotal); ?>, closing that part of the gap with the Balance Sheet.</li>
                <?php if ($A['exists']) { ?><li>Sales dated from <?= fr_e($trackStart ?: '—'); ?> (account tracking start) are linked to the sales account: <b>Financial Accounts rise by <?= fr_money($svcAfterStart); ?></b>. If manual adjustments (section 1d) were made to cover this same money, reverse them, or the accounts would count it twice.</li><?php } ?>
                <li>Profit, sales and the Income Statement do not change.</li>
            </ul>
            <details><summary>First <?= min(30, count($rows)); ?> sales</summary><table class="table table-sm small mt-1"><tr><th>Sale</th><th>Date</th><th>Customer</th><th class="text-end">Service cost</th><th class="text-end">Already posted</th></tr>
                <?php foreach (array_slice($rows, 0, 30) as $r) { ?><tr><td><a href="../sales/view.php?id=<?= (int) $r['id']; ?>">#<?= (int) $r['id']; ?></a></td><td><?= fr_e($r['sale_date']); ?></td><td><?= fr_e($r['cname'] ?: 'Walk-in'); ?></td><td class="text-end"><?= number_format($r['due'], 2); ?></td><td class="text-end"><?= number_format($r['posted'], 2); ?></td></tr><?php } ?></table></details>
        </div>
    </div>
    <?php $form('post_svc_cost', 'Post the service cost of these ' . count($rows) . ' sales (' . fr_money($svcTotal) . ') to the RM Capital Fund', 'Each sale gets its own entry; the whole correction is one line in the Corrections log, with the figures before and after.'); ?>
    <?php } ?>
</div></div>

<?php if ($hasFa) { ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <h5 class="mb-1">1d · Manual Financial Account adjustments to review</h5>
    <p class="small text-muted mb-2">Adjustments change an account balance without a sale, expense or transfer behind it. Those made only to make the accounts match the real balance while the service cost was missing from the funds would count the same money twice once it is posted (1b). Review each: keep it if it corrects a real difference (bank charge, error on the statement…), reverse it if it only made up for the missing money. A reversal keeps the adjustment with who, when and why.</p>
    <?php if (!$adj) { ?><div class="small text-muted">No posted adjustment.</div><?php } else { ?>
    <div class="table-responsive"><table class="table table-sm small fr-tbl align-middle mb-0"><thead><tr><th>#</th><th>Date</th><th>Account</th><th>Fund</th><th class="text-end">Amount</th><th>Reason given</th><th>By</th><th></th></tr></thead><tbody>
        <?php foreach ($adj as $j) { $v = $j['direction'] === 'IN' ? (float) $j['amount'] : -(float) $j['amount']; ?>
        <tr><td>#<?= (int) $j['id']; ?></td><td class="text-nowrap"><?= fr_e($j['adj_date']); ?></td><td><?= fr_e($j['aname']); ?></td><td><?= fr_e($j['fname'] ?: 'Not allocated'); ?></td><td class="text-end"><?= fr_amt($v); ?></td><td><?= fr_e($j['reason']); ?></td><td><?= fr_e($j['uname'] ?: '—'); ?></td>
            <td><?php if ($canFix) { ?><details><summary class="text-primary">Reverse</summary><?php $form('reverse_adj', 'Reverse adjustment #' . $j['id'], 'The account balance goes back by ' . fr_money(abs($v)) . '.', ['id' => $j['id']]); ?></details><?php } ?></td></tr>
        <?php } ?>
        <tr class="fw-bold"><td colspan="4">Net of all posted adjustments</td><td class="text-end"><?= fr_amt($adjNet); ?></td><td colspan="3"></td></tr></tbody></table></div>
    <?php } ?>
</div></div>
<?php } ?>

<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <h5 class="mb-1">Every transaction and where it is reported</h5>
    <p class="small text-muted mb-2">All approved money in and out, by kind, and the report line that counts it. Money that is not income or an expense (loans, stock, equipment, capital) is shown on the Balance Sheet instead. <?= $auditBad ? '<b class="text-danger">' . count($auditBad) . ' group(s) are not in any report: review them.</b>' : '<b class="text-success">Every transaction is counted in a report.</b>'; ?> "In a fund" and "In an account" show the trail of each one (accounts: from the tracking start).</p>
    <div class="table-responsive"><table class="table table-sm small fr-tbl align-middle mb-0"><thead><tr><th>Kind</th><th>Category</th><th class="text-end">Entries</th><th class="text-end">Amount</th><th>Reported in</th><th class="text-end">In a fund</th><th class="text-end">In an account</th></tr></thead><tbody>
    <?php foreach ($audit as $r) { ?><tr<?= $r['ok'] ? '' : ' class="table-danger"'; ?>><td><?= $r['kind'] === 'Income' ? 'Money in' : 'Money out'; ?></td><td><?= fr_e($r['category']); ?></td><td class="text-end"><?= $r['n']; ?></td><td class="text-end text-nowrap"><?= number_format($r['amount'], 2); ?></td><td><?= fr_e($r['where']); ?></td>
        <td class="text-end<?= $r['fund_n'] < $r['n'] ? ' text-danger' : ''; ?>"><?= $r['fund_n'] . ' / ' . $r['n']; ?></td><td class="text-end<?= $r['acc_n'] < $r['acc_due'] ? ' text-danger' : ''; ?>"><?= $r['acc_due'] ? $r['acc_n'] . ' / ' . $r['acc_due'] : '—'; ?></td></tr><?php } ?>
    </tbody></table></div>
</div></div>

<div class="row g-3 mb-4">
<div class="col-lg-6"><div class="card border-0 shadow-sm h-100"><div class="card-body">
    <h5 class="mb-1">1a · Expenses the system posts by itself</h5>
    <p class="small text-muted mb-2">RM Tasker payments, Tasker bonuses and bank charges are paid from a fund and an account. They were missing from the Income Statement and Expense Analysis (which read only manual expenses). They are now there, under Operating expenses, by category.</p>
    <table class="table table-sm small fr-tbl mb-0"><thead><tr><th>Category</th><th class="text-end">Entries</th><th class="text-end">Amount</th><th>Period</th></tr></thead><tbody>
        <?php foreach ($auto as $r) { ?><tr><td><?= fr_e($r['cat']); ?></td><td class="text-end"><?= (int) $r['n']; ?></td><td class="text-end"><?= number_format((float) $r['amt'], 2); ?></td><td class="text-nowrap"><?= fr_e($r['d1'] . ' – ' . $r['d2']); ?></td></tr><?php } ?>
        <?php if (!$auto) { ?><tr><td colspan="4" class="text-muted">None yet.</td></tr><?php } ?></tbody></table>
</div></div></div>
<div class="col-lg-6"><div class="card border-0 shadow-sm h-100"><div class="card-body">
    <h5 class="mb-1">1c · Late payment charges</h5>
    <p class="small text-muted mb-2">Shown on their own lines in the Income Statement (Other income), apart from sales revenue, loan interest and principal.</p>
    <table class="table table-sm small fr-tbl mb-0"><tbody>
        <tr><td>Late payment charges — sales invoices (charged, less waivers)</td><td class="text-end"><?= number_format($salesLate, 2); ?></td></tr>
        <tr><td>Late payment charges — customer loans, charged</td><td class="text-end"><?= number_format($loanLateCharged, 2); ?></td></tr>
        <tr><td>Late payment charges — customer loans, received (income)</td><td class="text-end"><?= number_format($loanLateReceived, 2); ?></td></tr>
        <tr><td>Customer loan late fee rate (RM Credit Hub › Settings)</td><td class="text-end"><?= fr_e(rtrim(rtrim($loanPct, '0'), '.') ?: '0'); ?>%</td></tr></tbody></table>
    <?php if ((float) $loanPct <= 0) { ?><div class="small text-muted mt-2">The loan late fee is 0%, so no late fee is charged. Set it in RM Credit Hub › Settings; from then on each overdue instalment is charged once.</div><?php } ?>
</div></div></div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>