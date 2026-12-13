<?php
/**
 * NEW FILE: includes/test_cleanup.php — TEST DATA CLEANUP (Task 5, spec 19: Balance Sheet reconciliation).
 *
 * Removes test records COMPLETELY from the money figures, without touching genuine business records:
 *   1. Company loans chosen as test records   the existing executive loan deletion (money received, repayments, interest,
 *                                             fees and every fund entry reversed; frozen copy in Record deletions).
 *   2. RM Credit Hub loans chosen as test     disbursement, principal recovered, "Customer Loan Interest" income, their fund
 *                                             entries and allocations reversed; the postings that feed "Customer loans
 *                                             receivable" removed (frozen copy kept); the loan Cancelled and its payments
 *                                             marked "Void (test)" so they are never posted again.
 *   3. Transactions reviewed as "Invalid – test / migration record" (Financial Reconciliation → Legacy review).
 *   4. ORPHANS, found automatically: money left behind by records that no longer exist — e.g. income and interest of a
 *      test loan whose payments were deleted (the suspected cause of the Balance Sheet difference):
 *        - Credit Hub postings whose payment / loan no longer exists or is no longer valid,
 *        - Credit Hub transactions no posting refers to,
 *        - loan repayments, interest, fees and money received linked to a company loan that no longer exists or was deleted,
 *        - (to CHECK, not ticked by default) "Loan Received" money linked to no loan and no investor.
 * PREVIEW runs the whole cleanup inside a database transaction, measures the Balance Sheet, the fund ledger and the
 * reconciliation, then ROLLS BACK: the exact effect is shown and nothing is saved. APPLY does the same and commits,
 * after a typed confirmation and a reason; every step is logged (Corrections log, Record deletions, transaction audit).
 * Nothing is erased: transactions are marked deleted and fund entries reversed (linked to their originals), so every
 * report leaves them out and the audit trail stays complete.
 */
require_once __DIR__ . '/recon_helpers.php';
require_once __DIR__ . '/executive_delete_helpers.php';
require_once __DIR__ . '/capital_flows.php';
require_once __DIR__ . '/financial_report_queries.php';

const TC_TEST_RE = '/\btest(ing|s)?\b|\bdemo\b|\btrial\b|\bsample\b|\bdummy\b|\bfake\b|\bessai\b|\bigerageza\b|\bxxx+\b/i';
const TC_CL_CATS = ['Customer Loan Interest', 'Loan Principal Recovered', 'Customer Loan Disbursed'];

function tc_rows(mysqli $conn, string $sql): array { try { $r = @mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { error_log('tc: ' . $e->getMessage()); return []; } }
function tc_one(mysqli $conn, string $sql) { $r = tc_rows($conn, $sql); return $r ? reset($r[0]) : null; }
function tc_testlike(?string $s): bool { return (bool) preg_match(TC_TEST_RE, (string) $s); }
function tc_cl_ref(int $appId, ?string $createdAt): string { return 'CL-' . date('Y', strtotime((string) ($createdAt ?: 'now'))) . '-' . str_pad((string) $appId, 5, '0', STR_PAD_LEFT); }

/** Every table and column the cleanup uses exists BEFORE a transaction starts (a table change inside it would save it). */
function tc_ensure(mysqli $conn): void
{
    fr_ensure($conn); exec_delete_ensure($conn); cf_ensure($conn); tx_audit_ensure($conn);
    if (function_exists('cl_ensure')) { cl_ensure($conn); }
}

/* ============================================================================ what can be cleaned */

/** Company loans (not deleted), with the signs of a test record. */
function tc_loans(mysqli $conn): array
{
    $rev = []; foreach (tc_rows($conn, "SELECT record_id, status, note FROM fr_reviews WHERE record_type = 'loan'") as $r) { $rev[(int) $r['record_id']] = $r; }
    $out = [];
    foreach (tc_rows($conn, "SELECT l.id, l.lender, l.loan_type, l.loan_amount, l.loan_start_date, l.status, l.loan_purpose, l.created_at,
            (SELECT COUNT(*) FROM loan_payments p WHERE p.loan_id = l.id) n_pay, (SELECT COALESCE(SUM(p.amount), 0) FROM loan_payments p WHERE p.loan_id = l.id) paid_rows,
            (SELECT COALESCE(SUM(t.amount), 0) FROM transactions t WHERE t.status = 'approved' AND t.id IN (SELECT m.transaction_id FROM fund_movements m WHERE BINARY m.ref_type = 'LOAN' AND m.ref_id = l.id)) paid_tx
        FROM loans l WHERE l.status <> 'Deleted' ORDER BY l.created_at, l.id") as $l) {
        $r = $rev[(int) $l['id']] ?? null;
        $l['review'] = $r['status'] ?? 'Not reviewed';
        $l['flags'] = [];
        if (($r['status'] ?? '') === 'Invalid – test / migration record') { $l['flags'][] = 'reviewed as test record'; }
        if (tc_testlike($l['lender'] . ' ' . $l['loan_type'] . ' ' . $l['loan_purpose'])) { $l['flags'][] = 'name looks like a test'; }
        if ((float) $l['paid_tx'] > (float) $l['paid_rows'] + 1) { $l['flags'][] = 'repayment money (RWF ' . number_format((float) $l['paid_tx']) . ') exceeds its payment rows (RWF ' . number_format((float) $l['paid_rows']) . '): payments deleted?'; }
        $l['preselect'] = ($r['status'] ?? '') === 'Invalid – test / migration record';
        $out[] = $l;
    }
    return $out;
}

/** RM Credit Hub loans that have money recorded, with the signs of a test record. */
function tc_cl_loans(mysqli $conn): array
{
    if (!fr_has_table($conn, 'cl_applications')) { return []; }
    $out = [];
    foreach (tc_rows($conn, "SELECT a.id, a.status, a.approved_amount, a.created_at, a.customer_id, c.name customer,
            (SELECT COUNT(*) FROM cl_payments p WHERE p.application_id = a.id AND p.status = 'Verified') n_pay,
            (SELECT COALESCE(SUM(p.amount), 0) FROM cl_payments p WHERE p.application_id = a.id AND p.status = 'Verified') paid
        FROM cl_applications a LEFT JOIN customers c ON c.id = a.customer_id
        WHERE EXISTS (SELECT 1 FROM cf_postings x WHERE x.kind = 'CL_DISBURSE' AND x.ref_id = a.id)
           OR EXISTS (SELECT 1 FROM cl_payments p JOIN cf_postings x ON x.kind = 'CL_PAYMENT' AND x.ref_id = p.id WHERE p.application_id = a.id)
        ORDER BY a.created_at, a.id") as $a) {
        $a['ref'] = tc_cl_ref((int) $a['id'], $a['created_at']);
        $a['interest'] = (float) tc_one($conn, "SELECT COALESCE(SUM(x.interest), 0) FROM cf_postings x JOIN cl_payments p ON p.id = x.ref_id WHERE x.kind = 'CL_PAYMENT' AND p.application_id = " . (int) $a['id']);
        $a['flags'] = [];
        if (tc_testlike($a['customer'])) { $a['flags'][] = 'customer name looks like a test'; }
        if ($a['status'] === 'Cancelled') { $a['flags'][] = 'loan Cancelled but its money is still recorded'; }
        $a['preselect'] = false;
        $out[] = $a;
    }
    return $out;
}

/** Transactions reviewed as test / migration records that still count. */
function tc_test_tx(mysqli $conn): array
{
    return tc_rows($conn, "SELECT t.*, r.note review_note FROM fr_reviews r JOIN transactions t ON t.id = r.record_id
        WHERE r.record_type = 'transaction' AND r.status = 'Invalid – test / migration record' AND t.status <> 'deleted' ORDER BY t.transaction_date, t.id");
}

/**
 * Money left behind by records that no longer exist. Each: [key, kind, label, amount, why, preselect, ref].
 * kind: cfpost (a Credit Hub posting) | tx (a transaction) | mv (a fund entry with no transaction).
 */
function tc_orphans(mysqli $conn): array
{
    $out = []; $seenTx = [];
    // 1. Credit Hub postings whose source is gone or no longer valid
    if (fr_has_table($conn, 'cl_payments')) {
        foreach (tc_rows($conn, "SELECT x.*, p.status pstatus, p.application_id FROM cf_postings x LEFT JOIN cl_payments p ON p.id = x.ref_id
            WHERE x.kind = 'CL_PAYMENT' AND (p.id IS NULL OR p.status <> 'Verified')") as $x) {
            $why = $x['pstatus'] === null ? 'its payment no longer exists' : 'its payment is now "' . $x['pstatus'] . '"';
            $out[] = ['cfpost:' . $x['id'], 'cfpost', 'Customer loan repayment posting #' . $x['ref_id'] . ' (principal RWF ' . number_format((float) $x['principal'], 2) . ', interest RWF ' . number_format((float) $x['interest'], 2) . ')',
                (float) $x['amount'], 'Income, cash and Capital Fund still include it, but ' . $why . '.', true, (int) $x['id']];
            foreach (['transaction_id', 'transaction2_id'] as $k) { if ($x[$k]) { $seenTx[(int) $x[$k]] = true; } }
        }
        foreach (tc_rows($conn, "SELECT x.*, a.status astatus FROM cf_postings x LEFT JOIN cl_applications a ON a.id = x.ref_id
            WHERE x.kind = 'CL_DISBURSE' AND (a.id IS NULL OR a.status NOT IN ('" . implode("','", CF_CL_LIVE) . "'))") as $x) {
            $why = $x['astatus'] === null ? 'the loan no longer exists' : 'the loan is "' . $x['astatus'] . '"';
            $out[] = ['cfpost:' . $x['id'], 'cfpost', 'Customer loan disbursement posting (loan #' . $x['ref_id'] . ', RWF ' . number_format((float) $x['amount'], 2) . ')',
                (float) $x['amount'], 'Cash and "Customer loans receivable" still include it, but ' . $why . '.', true, (int) $x['id']];
            if ($x['transaction_id']) { $seenTx[(int) $x['transaction_id']] = true; }
        }
    }
    // 2. Credit Hub transactions that no posting refers to
    $ref = []; foreach (tc_rows($conn, 'SELECT transaction_id a, transaction2_id b FROM cf_postings') as $r) { foreach ($r as $v) { if ($v) { $ref[(int) $v] = true; } } }
    foreach (tc_rows($conn, "SELECT * FROM transactions WHERE status = 'approved' AND category IN ('" . implode("','", TC_CL_CATS) . "') ORDER BY id") as $t) {
        if (isset($ref[(int) $t['id']]) || isset($seenTx[(int) $t['id']])) { continue; }
        $out[] = ['tx:' . $t['id'], 'tx', tx_reference((int) $t['id']) . ' · ' . $t['category'] . ' · ' . $t['transaction_date'], (float) $t['amount'],
            'No customer loan posting refers to it (its loan / payment record was removed).', true, (int) $t['id']];
        $seenTx[(int) $t['id']] = true;
    }
    // 3. Company-loan money linked to a loan that no longer exists or was deleted
    foreach (tc_rows($conn, "SELECT m.*, l.status lstatus FROM fund_movements m LEFT JOIN loans l ON l.id = m.ref_id LEFT JOIN fund_movements r ON r.reverses_movement_id = m.id
        WHERE r.id IS NULL AND m.movement_type <> 'REVERSAL' AND m.ref_type IN ('loan', 'LOAN', 'LOAN_FEE') AND (l.id IS NULL OR l.status = 'Deleted') ORDER BY m.id") as $m) {
        $why = $m['lstatus'] === null ? 'loan #' . $m['ref_id'] . ' no longer exists' : 'loan #' . $m['ref_id'] . ' was deleted';
        if ($m['transaction_id']) {
            $tid = (int) $m['transaction_id'];
            if (isset($seenTx[$tid])) { continue; }
            $t = tc_rows($conn, "SELECT * FROM transactions WHERE id = $tid AND status <> 'deleted'")[0] ?? null;
            if (!$t) { continue; }
            $out[] = ['tx:' . $tid, 'tx', tx_reference($tid) . ' · ' . $t['category'] . ' · ' . $t['transaction_date'], (float) $t['amount'], 'Linked to company loan money, but ' . $why . '.', true, $tid];
            $seenTx[$tid] = true;
        } else {
            $out[] = ['mv:' . $m['id'], 'mv', 'Fund entry #' . $m['id'] . ' · ' . $m['movement_type'] . ' ' . $m['direction'] . ' · ' . substr((string) $m['created_at'], 0, 10), (float) $m['amount'],
                'Company loan money still in the funds, but ' . $why . '.', true, (int) $m['id']];
        }
    }
    foreach (tc_rows($conn, "SELECT t.*, l.status lstatus FROM loans l JOIN transactions t ON t.id = l.received_transaction_id WHERE l.status = 'Deleted' AND t.status = 'approved'") as $t) {
        if (isset($seenTx[(int) $t['id']])) { continue; }
        $out[] = ['tx:' . $t['id'], 'tx', tx_reference((int) $t['id']) . ' · Loan Received · ' . $t['transaction_date'], (float) $t['amount'], 'Money received of a deleted loan still counts.', true, (int) $t['id']];
        $seenTx[(int) $t['id']] = true;
    }
    // 4. To check: "Loan Received" money that no loan and no investor refers to
    $linked = []; foreach (tc_rows($conn, 'SELECT received_transaction_id i FROM loans WHERE received_transaction_id IS NOT NULL') as $r) { $linked[(int) $r['i']] = true; }
    foreach (tc_rows($conn, "SELECT transaction_id i FROM cf_postings WHERE transaction_id IS NOT NULL") as $r) { $linked[(int) $r['i']] = true; }
    foreach (tc_rows($conn, "SELECT * FROM transactions WHERE status = 'approved' AND category = 'Loan Received' ORDER BY id") as $t) {
        if (isset($linked[(int) $t['id']]) || isset($seenTx[(int) $t['id']])) { continue; }
        $out[] = ['tx:' . $t['id'], 'tx', tx_reference((int) $t['id']) . ' · Loan Received · ' . $t['transaction_date'] . ' · ' . mb_strimwidth((string) $t['description'], 0, 60, '…'), (float) $t['amount'],
            'CHECK: no loan and no investor refers to this money received. Tick it only if it was a test.', false, (int) $t['id']];
    }
    return $out;
}

/* ============================================================================ doing it */

/** Reverses a transaction's fund entries and marks it deleted (audit trail). Returns a line, or '' when already done. */
function tc_drop_tx(mysqli $conn, int $tid, string $why, string $reason, int $uid): string
{
    $t = tc_rows($conn, "SELECT * FROM transactions WHERE id = $tid")[0] ?? null;
    if (!$t || $t['status'] === 'deleted') { return ''; }
    $note = 'Test data cleanup: ' . $reason;
    fund_reverse_movements($conn, 'm.transaction_id = ?', 'i', [$tid], $uid, $note);
    fund_reverse_movements($conn, "m.ref_type IN ('TX_INCOME', 'LOAN_TX') AND m.ref_id = ?", 'i', [$tid], $uid, $note);
    $u = mysqli_prepare($conn, "UPDATE transactions SET status = 'deleted', deleted_by = ?, deleted_at = ? WHERE id = ? AND status <> 'deleted'");
    $now = date('Y-m-d H:i:s'); mysqli_stmt_bind_param($u, 'isi', $uid, $now, $tid); mysqli_stmt_execute($u);
    if (mysqli_stmt_affected_rows($u) !== 1) { throw new RuntimeException(tx_reference($tid) . ' could not be marked deleted. Nothing was changed.'); }
    tx_audit_log($conn, $t, 'Deleted (test data cleanup)', $reason, $why . '; its fund entries reversed.', $uid);
    return tx_reference($tid) . ' (' . $t['transaction_type'] . ' ' . $t['category'] . ', RWF ' . number_format((float) $t['amount'], 2) . ') deleted: ' . $why;
}

/** Removes a Credit Hub posting completely: its transactions, its fund entries, the posting (frozen copy kept). */
function tc_drop_cfpost(mysqli $conn, int $postId, string $why, string $reason, int $uid): array
{
    $x = tc_rows($conn, "SELECT * FROM cf_postings WHERE id = $postId")[0] ?? null;
    if (!$x) { return []; }
    $lines = [];
    foreach (['transaction_id', 'transaction2_id'] as $k) { if ($x[$k]) { $l = tc_drop_tx($conn, (int) $x[$k], $why, $reason, $uid); if ($l !== '') { $lines[] = $l; } } }
    $refTypes = $x['kind'] === 'CL_PAYMENT' ? "'CL_PRINCIPAL', 'CL_INTEREST', 'CL_LATEFEE'" : "'CL_DISBURSE'";
    $n = fund_reverse_movements($conn, "m.ref_type IN ($refTypes) AND m.ref_id = ?", 'i', [(int) $x['ref_id']], $uid, 'Test data cleanup: ' . $reason);
    if ($n) { $lines[] = $n . ' remaining fund entr' . ($n === 1 ? 'y' : 'ies') . ' of ' . $x['kind'] . ' #' . $x['ref_id'] . ' reversed'; }
    $snap = json_encode(['posting' => $x], JSON_UNESCAPED_UNICODE); $rt = 'cf_posting'; $ref = $x['kind'] . '-' . $x['ref_id']; $aff = implode("\n", $lines) ?: 'Posting removed';
    $s = mysqli_prepare($conn, 'INSERT INTO record_deletions (record_type, record_id, reference, reason, snapshot, affected, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sissssi', $rt, $postId, $ref, $reason, $snap, $aff, $uid); mysqli_stmt_execute($s);
    mysqli_query($conn, "DELETE FROM cf_postings WHERE id = $postId");
    $lines[] = 'Posting ' . $ref . ' (RWF ' . number_format((float) $x['amount'], 2) . ') removed from "Customer loans receivable" and income: ' . $why;
    return $lines;
}

/** A Credit Hub loan as a whole (test record): every posting, the loan Cancelled, its payments "Void (test)". */
function tc_drop_cl_loan(mysqli $conn, int $appId, string $reason, int $uid): array
{
    $a = tc_rows($conn, "SELECT * FROM cl_applications WHERE id = $appId")[0] ?? null;
    if (!$a) { return []; }
    $ref = tc_cl_ref($appId, $a['created_at']); $why = 'test customer loan ' . $ref; $lines = [];
    $pays = tc_rows($conn, "SELECT * FROM cl_payments WHERE application_id = $appId");
    foreach (tc_rows($conn, "SELECT x.id FROM cf_postings x WHERE (x.kind = 'CL_DISBURSE' AND x.ref_id = $appId) OR (x.kind = 'CL_PAYMENT' AND x.ref_id IN (SELECT id FROM cl_payments WHERE application_id = $appId))") as $x) {
        $lines = array_merge($lines, tc_drop_cfpost($conn, (int) $x['id'], $why, $reason, $uid));
    }
    // transactions of this loan no posting refers to (matched by its reference in the description)
    foreach (tc_rows($conn, "SELECT id FROM transactions WHERE status = 'approved' AND category IN ('" . implode("','", TC_CL_CATS) . "') AND description LIKE '%" . mysqli_real_escape_string($conn, $ref) . "%'") as $t) {
        $l = tc_drop_tx($conn, (int) $t['id'], $why, $reason, $uid); if ($l !== '') { $lines[] = $l; }
    }
    mysqli_query($conn, "UPDATE cl_payments SET status = 'Void (test)' WHERE application_id = $appId AND status = 'Verified'");
    mysqli_query($conn, "UPDATE cl_applications SET status = 'Cancelled' WHERE id = $appId");
    $snap = json_encode(['application' => $a, 'payments' => $pays], JSON_UNESCAPED_UNICODE); $rt = 'cl_loan'; $aff = implode("\n", $lines);
    $s = mysqli_prepare($conn, 'INSERT INTO record_deletions (record_type, record_id, reference, reason, snapshot, affected, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sissssi', $rt, $appId, $ref, $reason, $snap, $aff, $uid); mysqli_stmt_execute($s);
    $lines[] = $ref . ' cancelled as a test loan; its ' . count($pays) . ' payment(s) marked "Void (test)" so they are never posted again';
    return $lines;
}

/** Key figures measured before / after: Balance Sheet, profit, fund ledger, reconciliation. */
function tc_figures(mysqli $conn): array
{
    $p = fin_position($conn, date('Y-m-d'));
    $pl = fin_pnl($conn, null, date('Y-m-d'));
    $fr = fr_reconcile($conn);
    $inc = 0.0; foreach (fin_other_income($conn, null, date('Y-m-d')) as $v) { $inc += $v; }
    return ['Cash (Balance Sheet)' => $p['cash'], 'Money in the funds (fund ledger)' => $fr['ledger_cash'], 'Difference Balance Sheet – fund ledger' => $fr['diff'],
        'Receivables (customers)' => $p['receivables'], 'Customer loans receivable (RM Credit Hub)' => $p['customer_loans'], 'Total assets' => $p['total_assets'],
        'Loans owed (company loans)' => $p['loan_principal'], 'Total liabilities' => $p['total_liabilities'], 'Other income (all time)' => round($inc, 2),
        'Net profit (all time)' => round((float) ($pl['net'] ?? 0), 2), 'Owners\' capital' => $p['contributed'], 'Unexplained opening difference' => $p['opening'],
        '_accounts' => $fr['accounts'] ?? null];
}

/**
 * Runs the cleanup. $sel = ['loans' => [ids], 'cl' => [ids], 'tx' => [ids], 'orphans' => [keys]].
 * $commit false = PREVIEW (everything is rolled back). Returns ['before', 'after', 'lines', 'counts'].
 */
function tc_run(mysqli $conn, array $sel, string $reason, int $uid, bool $commit): array
{
    tc_ensure($conn);
    $reason = trim($reason) !== '' ? trim($reason) : 'Test record (preview)';
    if ($commit && mb_strlen($reason) < 10) { throw new RuntimeException('Give the reason (at least 10 characters).'); }
    $loans = array_values(array_unique(array_map('intval', (array) ($sel['loans'] ?? []))));
    $cls = array_values(array_unique(array_map('intval', (array) ($sel['cl'] ?? []))));
    $txs = array_values(array_unique(array_map('intval', (array) ($sel['tx'] ?? []))));
    $orph = array_values(array_unique(array_map('strval', (array) ($sel['orphans'] ?? []))));
    if (!$loans && !$cls && !$txs && !$orph) { throw new RuntimeException('Tick at least one record to remove.'); }
    if ($loans && !access_can('loans.executive_delete', $conn)) { throw new RuntimeException('Removing company loans needs the permission "Delete loans (executive)".'); }
    $valid = []; foreach (tc_orphans($conn) as $o) { $valid[$o[0]] = $o; }

    $before = tc_figures($conn);
    mysqli_begin_transaction($conn);
    $lines = []; $counts = ['loans' => 0, 'cl' => 0, 'tx' => 0, 'orphans' => 0];
    try {
        foreach ($loans as $id) { $lines[] = exec_delete($conn, 'loan', $id, 'Test record: ' . $reason, $uid, true); $counts['loans']++; }
        foreach ($cls as $id) { $lines = array_merge($lines, tc_drop_cl_loan($conn, $id, $reason, $uid)); $counts['cl']++; }
        foreach ($txs as $id) { $l = tc_drop_tx($conn, $id, 'reviewed as a test / migration record', $reason, $uid); if ($l !== '') { $lines[] = $l; $counts['tx']++; } }
        foreach ($orph as $k) {
            $o = $valid[$k] ?? null;
            if (!$o) { continue; }   // already removed with a loan above, or no longer an orphan
            if ($o[1] === 'cfpost') { $lines = array_merge($lines, tc_drop_cfpost($conn, (int) $o[6], 'orphan: ' . $o[4], $reason, $uid)); }
            elseif ($o[1] === 'tx') { $l = tc_drop_tx($conn, (int) $o[6], 'orphan: ' . $o[4], $reason, $uid); if ($l !== '') { $lines[] = $l; } }
            else { $n = fund_reverse_movements($conn, 'm.id = ?', 'i', [(int) $o[6]], $uid, 'Test data cleanup: ' . $reason); if ($n) { $lines[] = $o[2] . ' reversed: orphan'; } }
            $counts['orphans']++;
        }
        $after = tc_figures($conn);
        if ($commit) {
            $affected = implode("\n", $lines);
            fr_log($conn, 'test_cleanup', 'batch', 0, 'TEST-CLEANUP-' . date('YmdHis'),
                ['figures' => array_diff_key($before, ['_accounts' => 1])], ['figures' => array_diff_key($after, ['_accounts' => 1]), 'selection' => $sel],
                $reason, 'Previewed (dry run) and confirmed by typing REMOVE', $affected,
                ['bs_cash' => $before['Cash (Balance Sheet)'], 'ledger_cash' => $before['Money in the funds (fund ledger)']], ['bs_cash' => $after['Cash (Balance Sheet)'], 'ledger_cash' => $after['Money in the funds (fund ledger)']]);
            mysqli_commit($conn);
        } else {
            mysqli_rollback($conn);
        }
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        throw $e instanceof RuntimeException && !($e instanceof mysqli_sql_exception) ? $e : new RuntimeException('Stopped, nothing was changed: ' . $e->getMessage());
    }
    return ['before' => $before, 'after' => $after, 'lines' => $lines, 'counts' => $counts];
}