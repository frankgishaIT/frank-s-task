<?php
/**
 * NEW FILE: modules/finance_recon/action.php — CONTROLLED FINANCIAL CORRECTIONS (spec 5.4–5.6).
 *   review         record the review of a record (Valid – keep / Investigating / Invalid / Wrong classification) with a note
 *   reverse        reverse fund entries that have no valid source (cancelled sale, transaction not approved, entry with no record)
 *   exclude_tx     remove an INVALID test / migration transaction from active reporting: its fund entries are reversed and it
 *                  is marked deleted (kept with its full history in the transactions audit)
 *   exclude_loan   remove an INVALID test / migration loan: the existing loan deletion (reverses its money received, repayments
 *                  and fund entries; full snapshot in Record Deletions)
 *   reclassify     correct the category of a VALID transaction (e.g. a loan recorded as income)
 *   post_missing   post the fund entries a VALID record never received (paid sale, income, expense)
 * Every correction: reason, what was verified, typed confirmation, and a line in fr_corrections with the original and
 * corrected values, the user, the time, the reports affected and Balance Sheet / fund cash before and after.
 */
require __DIR__ . '/common.php';
fr_require($conn, 'view');
$back = (string) ($_POST['back'] ?? 'records.php');
if (!preg_match('#^(records|legacy|index)\.php(\?[A-Za-z0-9_=&%.-]*)?$#', $back)) { $back = 'records.php'; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !fr_csrf_ok()) { fr_go($back, 'error', 'The page had expired. Please try again.'); }
if (!frc($conn, 'correct')) { fr_go($back, 'error', 'Only people allowed to make financial corrections can do this.'); }
$do = (string) ($_POST['do'] ?? '');
$type = (string) ($_POST['type'] ?? '');
$id = (int) ($_POST['id'] ?? 0);
$reason = trim((string) ($_POST['reason'] ?? ''));
$verify = trim((string) ($_POST['verification'] ?? ''));
$uid = (int) ($_SESSION['user_id'] ?? 0);

if ($do === 'review') {
    $st = in_array($_POST['status'] ?? '', FR_REVIEW, true) ? $_POST['status'] : '';
    $rt = in_array($type, ['sale', 'transaction', 'loan', 'movement', 'xfer', 'dup'], true) ? $type : '';
    if ($st === '' || $rt === '' || !$id) { fr_go($back, 'error', 'Choose the review result.'); }
    if ($st !== 'Not reviewed' && $st !== 'Investigating' && mb_strlen($reason) < 5) { fr_go($back, 'error', 'Say what you checked to reach this result.'); }
    fr_set_review($conn, $rt, $id, $st, mb_substr($reason, 0, 1000));
    fr_go($back, 'success', 'Review saved: ' . $st . '.');
}

if (mb_strlen($reason) < 15) { fr_go($back, 'error', 'Give the reason for the correction (at least 15 characters).'); }
if (mb_strlen($verify) < 10) { fr_go($back, 'error', 'Say what you verified (receipt, bank statement, person asked…) before correcting.'); }
if (($_POST['confirm'] ?? '') !== 'CORRECT') { fr_go($back, 'error', 'Type CORRECT in capital letters to confirm.'); }

$before = fr_reconcile($conn);
$ref = ''; $orig = []; $corr = []; $affected = ''; $kind = $do; $recType = $type; $msg = '';
$openMv = function (string $where) use ($conn) {
    return fr_rows($conn, "SELECT m.* FROM fund_movements m LEFT JOIN fund_movements r ON r.reverses_movement_id = m.id WHERE m.movement_type <> 'REVERSAL' AND r.id IS NULL AND ($where)");
};
try {
    switch ($do) {
        case 'reverse':
            $where = ['movement' => 'm.id = ' . $id, 'sale' => "m.ref_type IN ('SALE', 'SALE_COST', 'SALE_SVC_COST') AND m.ref_id = $id", 'loan' => "BINARY m.ref_type = 'loan' AND m.ref_id = $id",
                'transaction' => "(m.transaction_id = $id OR (m.ref_type IN ('TX_INCOME', 'LOAN_TX') AND m.ref_id = $id))", 'xfer' => "m.ref_type = 'FUND_TRANSFER' AND m.ref_id = $id"][$type] ?? null;
            if (!$where) { throw new RuntimeException('Unknown record.'); }
            if ($type === 'sale') { $s = fr_rows($conn, 'SELECT status FROM sales WHERE id = ' . $id)[0] ?? null; if ($s && in_array($s['status'], ['Paid', 'Partially Paid', 'Credit'], true)) { throw new RuntimeException('This sale is valid (' . $s['status'] . '): its fund entries are not reversed here.'); } }
            if ($type === 'transaction') { $t = fr_rows($conn, 'SELECT status FROM transactions WHERE id = ' . $id)[0] ?? null; if ($t && $t['status'] === 'approved') { throw new RuntimeException('This transaction is approved: use "Exclude" if it is invalid, so the transaction and its fund entries go together.'); } }
            if ($type === 'loan') { $l = fr_rows($conn, "SELECT l.status, t.status ts FROM loans l LEFT JOIN transactions t ON t.id = l.received_transaction_id WHERE l.id = $id")[0] ?? null; if ($l && $l['ts'] === 'approved') { throw new RuntimeException('This loan\'s money received is approved: exclude the loan instead.'); } }
            $mv = $openMv($where);
            if (!$mv) { throw new RuntimeException('There is no open fund entry to reverse (already reversed?).'); }
            mysqli_begin_transaction($conn);
            foreach (array_unique(array_column($mv, 'fund_id')) as $f) { fund_lock($conn, (int) $f); }
            $n = fund_reverse_movements($conn, "($where) AND ? = 1", 'i', [1], $uid ?: null, 'Financial reconciliation: ' . $reason);
            mysqli_commit($conn);
            $tot = array_sum(array_map(function ($m) { return $m['direction'] === 'IN' ? (float) $m['amount'] : -(float) $m['amount']; }, $mv));
            $ref = ['movement' => 'Fund entry #', 'sale' => 'Sale #', 'loan' => 'LN-', 'transaction' => 'TX#', 'xfer' => 'Fund transfer #'][$type] . $id;
            $orig = ['fund_entries' => array_map(function ($m) { return ['id' => (int) $m['id'], 'fund_id' => (int) $m['fund_id'], 'type' => $m['movement_type'], 'dir' => $m['direction'], 'amount' => (float) $m['amount'], 'ref' => $m['ref_type']]; }, $mv), 'net' => $tot];
            $corr = ['reversed_entries' => $n, 'net_after' => 0];
            $affected = 'Funds (balances), Financial Accounts (linked account), Fund reports';
            $msg = $n . ' fund entr' . ($n === 1 ? 'y' : 'ies') . ' reversed (' . fr_money(-$tot) . ').';
            break;

        case 'exclude_tx':
            $t = fr_rows($conn, 'SELECT * FROM transactions WHERE id = ' . $id)[0] ?? null;
            if (!$t || $t['status'] === 'deleted') { throw new RuntimeException('Transaction not found or already removed.'); }
            if (fr_rows($conn, 'SELECT id FROM sales WHERE transaction_id = ' . $id . ' LIMIT 1')) { throw new RuntimeException('This transaction belongs to a sale: correct the sale instead.'); }
            $src = tx_source($conn, $t);
            if ($src) { throw new RuntimeException('It belongs to ' . $src['label'] . '. ' . $src['how']); }
            $where = "(m.transaction_id = $id OR (m.ref_type IN ('TX_INCOME', 'LOAN_TX') AND m.ref_id = $id))";
            $mv = $openMv($where);
            mysqli_begin_transaction($conn);
            foreach (array_unique(array_column($mv, 'fund_id')) as $f) { fund_lock($conn, (int) $f); }
            $n = $mv ? fund_reverse_movements($conn, "($where) AND ? = 1", 'i', [1], $uid ?: null, tx_reference($id) . ' excluded (invalid record): ' . $reason) : 0;
            $s = mysqli_prepare($conn, "UPDATE transactions SET status = 'deleted', deleted_by = ?, deleted_at = NOW() WHERE id = ? AND status <> 'deleted'");
            mysqli_stmt_bind_param($s, 'ii', $uid, $id); mysqli_stmt_execute($s);
            tx_audit_ensure($conn);
            tx_audit_log($conn, $t, 'Deleted', 'Invalid test / migration record (Financial Reconciliation): ' . $reason, 'Verified: ' . $verify . ($n ? ' · ' . $n . ' fund entries reversed' : ' · it had no fund entry'), $uid ?: null);
            mysqli_commit($conn);
            fr_set_review($conn, 'transaction', $id, 'Invalid – test / migration record', mb_substr($reason, 0, 1000));
            $ref = tx_reference($id);
            $orig = ['type' => $t['transaction_type'], 'category' => $t['category'], 'expense_category' => $t['expense_category'], 'amount' => (float) $t['amount'], 'date' => $t['transaction_date'], 'status' => $t['status'], 'fund_id' => $t['fund_id'], 'description' => $t['description']];
            $corr = ['status' => 'deleted (excluded from all reports)', 'fund_entries_reversed' => $n];
            $affected = 'Balance Sheet (cash), Profit & Loss (' . ($t['transaction_type'] === 'Income' ? 'income' : 'expenses') . '), Funds, Financial Accounts, Transactions reports, Dashboard';
            $msg = $ref . ' excluded from active reporting' . ($n ? ' and its ' . $n . ' fund entries reversed' : '') . '. It stays in the transactions audit.';
            break;

        case 'exclude_loan':
            require_once __DIR__ . '/../../includes/executive_delete_helpers.php';
            if (!access_can('loans.executive_delete', $conn)) { throw new RuntimeException('Removing a loan also needs the loan deletion permission (Managing Director).'); }
            $plan = exec_loan_plan($conn, $id);
            if (!$plan['loan']) { throw new RuntimeException('Loan not found.'); }
            if ($plan['problems']) { throw new RuntimeException(implode(' ', $plan['problems'])); }
            $L = $plan['loan'];
            $m = exec_delete($conn, 'loan', $id, 'Test record. Invalid test / migration loan (Financial Reconciliation): ' . $reason . ' Verified: ' . $verify, $uid);
            fr_set_review($conn, 'loan', $id, 'Invalid – test / migration record', mb_substr($reason, 0, 1000));
            $ref = 'LN-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
            $orig = ['lender' => $L['lender'], 'type' => $L['loan_type'], 'amount' => (float) $L['loan_amount'], 'start' => $L['loan_start_date'], 'created' => $L['created_at'], 'status' => $L['status'],
                'principal_repaid' => (float) $L['principal_repaid'], 'interest_paid' => (float) $L['interest_paid'], 'transactions' => array_map(function ($t) { return tx_reference((int) $t['id']) . ' ' . $t['why'] . ' ' . $t['amount']; }, $plan['transactions'])];
            $corr = ['status' => 'Deleted (snapshot kept in Record Deletions)', 'result' => $m];
            $affected = 'Balance Sheet (cash, loans payable), Profit & Loss (loan interest and charges), Funds (RM Capital Fund), Financial Accounts, Loans reports, Dashboard';
            $msg = $ref . ' removed from active reporting. ' . $m;
            break;

        case 'reclassify':
            $t = fr_rows($conn, 'SELECT * FROM transactions WHERE id = ' . $id)[0] ?? null;
            if (!$t || $t['status'] !== 'approved') { throw new RuntimeException('Only an approved transaction can be reclassified.'); }
            // A sale's income or an automatic posting belongs to its module: reclassifying it here would count its money twice.
            if (fr_rows($conn, 'SELECT id FROM sales WHERE transaction_id = ' . $id . ' LIMIT 1')) { throw new RuntimeException('This transaction belongs to a sale (its money is counted through the sale): correct the sale instead.'); }
            if ((int) $t['is_automatic']) { throw new RuntimeException('This is an automatic posting from another module: correct it at its source.'); }
            if ($src = tx_source($conn, $t)) { throw new RuntimeException('It belongs to ' . $src['label'] . '. ' . $src['how']); }
            $cat = trim((string) ($_POST['category'] ?? ''));
            $ecat = trim((string) ($_POST['expense_category'] ?? ''));
            $allowed = array_column(fr_rows($conn, "SELECT DISTINCT category FROM transactions WHERE transaction_type = '" . mysqli_real_escape_string($conn, $t['transaction_type']) . "'"), 'category');
            if ($t['transaction_type'] === 'Income') { $allowed[] = 'Loan Received'; }
            if (!in_array($cat, $allowed, true)) { throw new RuntimeException('Choose a category used for ' . strtolower($t['transaction_type']) . '.'); }
            if ($cat === $t['category'] && $ecat === (string) $t['expense_category']) { throw new RuntimeException('Nothing changes.'); }
            $ecatV = $t['transaction_type'] === 'Expense' && $ecat !== '' ? $ecat : $t['expense_category'];
            $s = mysqli_prepare($conn, 'UPDATE transactions SET category = ?, expense_category = ? WHERE id = ?');
            mysqli_stmt_bind_param($s, 'ssi', $cat, $ecatV, $id); mysqli_stmt_execute($s);
            tx_audit_ensure($conn);
            tx_audit_log($conn, $t, 'Edited', 'Reclassified (Financial Reconciliation): ' . $reason, 'Category ' . $t['category'] . ' → ' . $cat . ($t['transaction_type'] === 'Expense' ? '; expense category ' . ($t['expense_category'] ?: '—') . ' → ' . ($ecatV ?: '—') : '') . '. Verified: ' . $verify, $uid ?: null);
            fr_set_review($conn, 'transaction', $id, 'Valid – wrong classification', mb_substr($reason, 0, 1000));
            $ref = tx_reference($id);
            $orig = ['category' => $t['category'], 'expense_category' => $t['expense_category'], 'amount' => (float) $t['amount']];
            $corr = ['category' => $cat, 'expense_category' => $ecatV, 'amount' => (float) $t['amount']];
            $affected = 'Profit & Loss (' . ($cat === 'Loan Received' || $t['category'] === 'Loan Received' ? 'income ↔ financing' : 'category totals') . '), Income / Expense reports' . ($cat === 'Loan Received' || $t['category'] === 'Loan Received' ? ', Balance Sheet (equity / financing)' : '');
            $msg = $ref . ' reclassified: ' . $t['category'] . ' → ' . $cat . '. The amount and the cash are unchanged.';
            break;

        case 'post_missing':
            mysqli_begin_transaction($conn);
            if ($type === 'sale') {
                require_once __DIR__ . '/../../includes/profit_rules.php';
                $s = fr_rows($conn, 'SELECT * FROM sales WHERE id = ' . $id)[0] ?? null;
                if (!$s || $s['status'] !== 'Paid') { throw new RuntimeException('Only a fully paid sale is put into the funds.'); }
                if ($openMv("m.ref_type IN ('SALE', 'SALE_COST') AND m.ref_id = $id AND m.movement_type IN ('ALLOCATION', 'CAPITAL_INFLOW')")) /* (spec 21) the 20% service cost alone does not count: the profit can still be posted */ { throw new RuntimeException('This sale already has fund entries.'); }
                allocate_sale_profit($conn, $id, $uid ?: null);
                $ref = 'Sale #' . $id; $orig = ['status' => 'Paid', 'amount_paid' => (float) $s['amount_paid'], 'fund_entries' => 0];
            } elseif ($type === 'transaction') {
                $t = fr_rows($conn, 'SELECT * FROM transactions WHERE id = ' . $id)[0] ?? null;
                if (!$t || $t['status'] !== 'approved') { throw new RuntimeException('Only an approved transaction can be posted.'); }
                if ($openMv("(m.transaction_id = $id OR (m.ref_type IN ('TX_INCOME', 'LOAN_TX') AND m.ref_id = $id))")) { throw new RuntimeException('This transaction already has fund entries.'); }
                $ref = tx_reference($id); $orig = ['type' => $t['transaction_type'], 'amount' => (float) $t['amount'], 'fund_entries' => 0];
                if ($t['transaction_type'] === 'Income') {
                    if ($t['category'] === 'Loan Received') { throw new RuntimeException('Loan money is put into the RM Capital Fund through the loan, not here.'); }
                    require_once __DIR__ . '/../../includes/income_allocation_helpers.php';
                    allocate_income_transaction($conn, $id, (float) $t['amount'], $uid ?: null);
                } else {
                    $fund = (int) ($_POST['fund_id'] ?? 0) ?: (int) $t['fund_id'];
                    if (!$fund || !fund_get($conn, $fund)) { throw new RuntimeException('Choose the fund the money was paid from.'); }
                    fund_lock($conn, $fund);
                    fund_record_movement($conn, $fund, 'EXPENSE', 'OUT', (float) $t['amount'], substr($t['transaction_date'], 0, 7), $id, $uid ?: null, mb_substr(($t['expense_category'] ?: 'Expense') . ' (posted by reconciliation)', 0, 255));
                    if (!$t['fund_id']) { mysqli_query($conn, "UPDATE transactions SET fund_id = $fund WHERE id = $id"); }
                    tx_audit_ensure($conn);
                    tx_audit_log($conn, $t, 'Edited', 'Missing fund entry posted (Financial Reconciliation): ' . $reason, 'Expense taken from fund #' . $fund . '. Verified: ' . $verify, $uid ?: null);
                }
            } else { throw new RuntimeException('Nothing to post for this record.'); }
            mysqli_commit($conn);
            $corr = ['fund_entries' => 'posted'];
            $affected = 'Funds (balances), Financial Accounts, Fund reports (the Balance Sheet and Profit & Loss do not change)';
            $msg = 'Missing fund entries posted for ' . $ref . '.';
            break;
        default:
            throw new RuntimeException('Unknown correction.');
    }
} catch (Throwable $e) {
    @mysqli_rollback($conn);
    fr_go($back, 'error', 'Nothing was changed: ' . $e->getMessage());
}
$after = fr_reconcile($conn);
$recId = $recType === 'transaction' ? $id : $id;
$fid = fr_log($conn, $kind, $recType, $recId, $ref, $orig, $corr, $reason, $verify, $affected, $before, $after);
fr_go($back, 'success', 'FR-' . str_pad((string) $fid, 5, '0', STR_PAD_LEFT) . ': ' . $msg . ' Balance Sheet cash ' . fr_money($before['bs_cash']) . ' → ' . fr_money($after['bs_cash']) . '; funds ' . fr_money($before['ledger_cash']) . ' → ' . fr_money($after['ledger_cash']) . '.');