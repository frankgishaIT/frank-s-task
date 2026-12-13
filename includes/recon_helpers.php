<?php
/**
 * NEW FILE: includes/recon_helpers.php — FINANCIAL RECONCILIATION & DATA INTEGRITY.
 *
 * MY MOTIVE has three views of the business's money:
 *   1. The Balance Sheet formula   (financial_report_queries.php fin_position): cash = sales collected + other income
 *                                   + capital and loans in − everything paid out. It never looked at the funds.
 *   2. The fund ledger              (fund_movements, cash part only — stock and asset values excluded): the money
 *                                   each fund really received and paid.
 *   3. Financial Accounts           (fin_accounts.php): where the money is held (bank, Mobile Money, cash), checked
 *                                   against statements.
 * This engine compares 1 and 2 RECORD BY RECORD (each sale, transaction, loan and fund entry gets one key), so every
 * franc of difference is traced to the records behind it, and compares 2 and 3 by component.
 *
 * Root causes found in the Balance Sheet formula (fixed in financial_report_queries.php, measured here so the
 * reconciliation report shows their effect on the figure that was displayed before):
 *   A. Loan repayments paid from the RM Capital Fund (ref 'LOAN') were added back to cash: the query that removes the
 *      double-counted loan money matched ref 'loan' without BINARY, and MySQL compares text without case.
 *   B. Transfers between funds (budget transfers, ref FUND_TRANSFER) into / out of the RM Capital Fund were counted as
 *      capital put in / taken out, although the money was already counted when it first came in.
 *
 * Corrections are never silent: every one is recorded in fr_corrections (original and corrected values, reason,
 * verification, user, time, reports affected, Balance Sheet cash before and after) and uses reversals, not deletion.
 */
require_once __DIR__ . '/fund_helpers.php';
require_once __DIR__ . '/fin_accounts.php';
require_once __DIR__ . '/transaction_audit_helpers.php';

const FR_LEGACY_TX_BEFORE = '2026-08-01';   // spec 5.3: transactions created before August 2026 are reviewed
const FR_LEGACY_LOAN_BEFORE = '2026-10-01'; // spec 5.3: loans created before October 2026 are reviewed
const FR_REVIEW = ['Not reviewed', 'Valid – keep', 'Investigating', 'Invalid – test / migration record', 'Valid – wrong classification'];

function fr_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS fr_corrections (
        id INT(11) NOT NULL AUTO_INCREMENT, kind VARCHAR(30) NOT NULL, record_type VARCHAR(20) NOT NULL, record_id INT(11) NOT NULL, record_ref VARCHAR(40) NOT NULL,
        original TEXT NOT NULL, corrected TEXT NOT NULL, reason TEXT NOT NULL, verification TEXT NOT NULL, affected TEXT NOT NULL,
        cash_before DECIMAL(16,2) NULL, cash_after DECIMAL(16,2) NULL, ledger_before DECIMAL(16,2) NULL, ledger_after DECIMAL(16,2) NULL,
        user_id INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY rec (record_type, record_id)) $T");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS fr_reviews (
        record_type VARCHAR(20) NOT NULL, record_id INT(11) NOT NULL, status VARCHAR(40) NOT NULL, note TEXT NULL, user_id INT(11) NULL, updated_at DATETIME NOT NULL,
        PRIMARY KEY (record_type, record_id)) $T");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS fr_checks (
        id INT(11) NOT NULL AUTO_INCREMENT, checked_at DATETIME NOT NULL, bs_cash DECIMAL(16,2) NOT NULL, ledger_cash DECIMAL(16,2) NOT NULL, accounts_cash DECIMAL(16,2) NULL,
        diff_bs_ledger DECIMAL(16,2) NOT NULL, diff_ledger_accounts DECIMAL(16,2) NULL, items INT(11) NOT NULL DEFAULT 0, alerted TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (id)) $T");
}

function fr_money($v): string { return 'RWF ' . number_format((float) $v, 2); }
function fr_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function fr_rows(mysqli $conn, string $sql): array { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; }
function fr_has_table(mysqli $conn, string $t): bool { try { return (bool) @mysqli_query($conn, "SELECT 1 FROM `$t` LIMIT 1"); } catch (Throwable $e) { return false; } }

/** The fund-ledger key of a movement: the record it belongs to. */
function fr_mkey(array $m): string
{
    $rt = (string) $m['ref_type'];
    if ($rt === 'SALE' || $rt === 'SALE_COST' || $rt === 'SALE_SVC_COST') { return 'sale:' . (int) $m['ref_id']; } // CHANGED (spec 21): + service cost
    if ($rt === 'TX_INCOME') { return 'tx:' . (int) $m['ref_id']; }
    if ($m['transaction_id'] !== null && $m['transaction_id'] !== '') { return 'tx:' . (int) $m['transaction_id']; }
    if ($rt === 'loan') { return 'loan:' . (int) $m['ref_id']; }
    if ($rt === 'LOAN_TX') { return 'tx:' . (int) $m['ref_id']; }
    if ($rt === 'FUND_TRANSFER') { return 'xfer:' . (int) $m['ref_id']; }
    return 'mv:' . (int) ($m['reverses_movement_id'] ?: $m['id']);
}

/** Effective type of a movement (a reversal has the type of the entry it reverses). */
function fr_eff(array $m): string { return $m['movement_type'] === 'REVERSAL' ? (string) $m['orig_type'] : (string) $m['movement_type']; }

/** Cash movement? (same rule as fa_cash_sql: stock and asset values are not money). */
function fr_is_cash(array $m): bool
{
    $e = fr_eff($m); $rt = (string) $m['ref_type'];
    return !($rt === 'ASSET' || in_array($e, ['STOCK_IN', 'STOCK_OUT'], true) || in_array($rt, ['STOCK_OPENING', 'STOCK_RECONCILE'], true) || ($e === 'CAPITAL_INFLOW' && $rt === 'PO'));
}

/** Balance-sheet "contribution" category (same rule as fund_movement_category_sql = 'contrib'). */
function fr_is_contrib(array $m): bool
{
    if (!fr_is_cash($m)) { return false; }
    if (fr_eff($m) === 'EXPENSE') { return false; }
    if ($m['movement_type'] === 'REVERSAL' && !$m['reverses_movement_id'] && $m['transaction_id']) { return false; }
    return true;
}

/**
 * The reconciliation of Balance Sheet cash with the fund ledger, today.
 * Returns totals, the effect of the two formula errors, and every record whose two figures differ.
 */
function fr_reconcile(mysqli $conn): array
{
    fr_ensure($conn);
    $today = date('Y-m-d');
    $BS = []; $LG = []; $why = [];
    $add = function (array &$arr, string $k, float $v) { $arr[$k] = round(($arr[$k] ?? 0) + $v, 2); };

    // ---- 1. Balance Sheet side, record by record (the formula of fin_position) ----
    foreach (fr_rows($conn, "SELECT id, amount_paid FROM sales WHERE status IN ('Paid', 'Partially Paid', 'Credit') AND amount_paid <> 0 AND sale_date <= '$today'") as $s) { $add($BS, 'sale:' . $s['id'], (float) $s['amount_paid']); }
    foreach (fr_rows($conn, "SELECT t.id, t.amount FROM transactions t LEFT JOIN sales s ON s.transaction_id = t.id WHERE t.transaction_type = 'Income' AND t.status = 'approved'
        AND t.is_automatic = 0 AND s.id IS NULL AND t.category <> 'Loan Received' AND t.transaction_date <= '$today'") as $t) { $add($BS, 'tx:' . $t['id'], (float) $t['amount']); }
    foreach (fr_rows($conn, "SELECT id, amount FROM transactions WHERE transaction_type = 'Income' AND status = 'approved' AND category = 'Overdue Charges' AND transaction_date <= '$today'") as $t) { $add($BS, 'tx:' . $t['id'], (float) $t['amount']); }
    foreach (fr_rows($conn, "SELECT id, amount FROM transactions WHERE transaction_type = 'Income' AND status = 'approved' AND category = 'Loan Received' AND transaction_date <= '$today'") as $t) { $add($BS, 'tx:' . $t['id'], (float) $t['amount']); }
    foreach (fr_rows($conn, "SELECT id, amount FROM transactions WHERE transaction_type = 'Expense' AND status = 'approved' AND category <> 'Asset Loss' AND transaction_date <= '$today'") as $t) { $add($BS, 'tx:' . $t['id'], -(float) $t['amount']); }

    // ---- 2. Fund ledger (and the capital part the formula reads from it) ----
    $mv = fr_rows($conn, "SELECT m.id, m.fund_id, f.code fund_code, f.name fund_name, m.movement_type, o.movement_type orig_type, m.direction, m.amount, m.transaction_id, m.ref_type, m.ref_id,
        m.reverses_movement_id, m.source_type, m.description, m.created_at FROM fund_movements m JOIN funds f ON f.id = m.fund_id LEFT JOIN fund_movements o ON o.id = m.reverses_movement_id
        WHERE m.created_at <= '$today 23:59:59' ORDER BY m.id");
    // a loan's money in the Capital Fund belongs to the same record as its "Loan Received" transaction
    $loanRx = [];
    foreach (fr_rows($conn, 'SELECT id, received_transaction_id FROM loans WHERE received_transaction_id IS NOT NULL') as $l) { $loanRx[(int) $l['id']] = (int) $l['received_transaction_id']; }
    $keyOf = function (array $m) use ($loanRx) { $k = fr_mkey($m); if ($m['ref_type'] === 'loan' && isset($loanRx[(int) $m['ref_id']])) { $k = 'tx:' . $loanRx[(int) $m['ref_id']]; } return $k; };
    $loanOk = [];
    foreach (fr_rows($conn, "SELECT l.id FROM loans l JOIN transactions t ON t.id = l.received_transaction_id WHERE t.status = 'approved' AND t.category = 'Loan Received'") as $l) { $loanOk[(int) $l['id']] = true; }
    $bugRepay = 0.0; $bugXfer = 0.0; $bugRows = ['repay' => [], 'xfer' => []];
    $mvInfo = [];
    foreach ($mv as $m) {
        $signed = $m['direction'] === 'IN' ? (float) $m['amount'] : -(float) $m['amount'];
        $k = $keyOf($m);
        if (fr_is_cash($m)) { $add($LG, $k, $signed); $mvInfo[$k][] = $m; }
        if ($m['fund_code'] !== 'CAPITAL') { continue; }
        $rt = (string) $m['ref_type'];
        // capital put in (contributions), without the cost of goods returned by paid sales and — FIXED — without fund transfers
        if (fr_is_contrib($m) && $rt !== 'SALE_COST' && $rt !== 'SALE_SVC_COST') { // CHANGED (spec 21): the service cost of a sale is sale money, not capital put in
            if ($rt === 'FUND_TRANSFER') { $bugXfer += $signed; $bugRows['xfer'][] = $m; }
            else { $add($BS, $k, $signed); }
        }
        // loan money already counted through its "Loan Received" transaction: removed once
        if ($rt === 'LOAN_TX' || ($rt === 'loan' && isset($loanOk[(int) $m['ref_id']]))) { $add($BS, $k, -$signed); }
        // ERROR A (old formula, case-insensitive 'loan'): repayments 'LOAN' of those loans were removed too, i.e. added back to cash
        if ($rt === 'LOAN' && isset($loanOk[(int) $m['ref_id']])) { $bugRepay -= $signed; $bugRows['repay'][] = $m; }
    }
    $bsCash = round(array_sum($BS), 2);
    $ledgerCash = round(array_sum($LG), 2);

    // ---- 3. Record by record ----
    $items = [];
    foreach (array_unique(array_merge(array_keys($BS), array_keys($LG))) as $k) {
        $b = $BS[$k] ?? 0.0; $l = $LG[$k] ?? 0.0; $d = round($b - $l, 2);
        if (abs($d) < 0.01) { continue; }
        $items[] = ['key' => $k, 'bs' => $b, 'ledger' => $l, 'diff' => $d];
    }
    fr_describe($conn, $items, $mvInfo);
    usort($items, function ($a, $b) { return abs($b['diff']) <=> abs($a['diff']); });
    $groups = [];
    foreach ($items as $i) { $g = &$groups[$i['cause']]; $g = $g ?? ['cause' => $i['cause'], 'label' => $i['cause_label'], 'n' => 0, 'diff' => 0.0, 'kind' => $i['kind']]; $g['n']++; $g['diff'] = round($g['diff'] + $i['diff'], 2); unset($g); }
    uasort($groups, function ($a, $b) { return abs($b['diff']) <=> abs($a['diff']); });

    // ---- 4. Financial Accounts ----
    $acc = fr_accounts_view($conn, $ledgerCash);

    return ['date' => $today, 'bs_cash' => $bsCash, 'ledger_cash' => $ledgerCash, 'diff' => round($bsCash - $ledgerCash, 2),
        'old_cash' => round($bsCash + $bugRepay + $bugXfer, 2), 'bug_repay' => round($bugRepay, 2), 'bug_xfer' => round($bugXfer, 2), 'bug_rows' => $bugRows,
        'items' => $items, 'groups' => array_values($groups), 'accounts' => $acc];
}

/**
 * NEW (spec 21, Task 1a / Task 5): EVERY APPROVED TRANSACTION AND WHERE IT IS REPORTED.
 * Groups the approved income and expense transactions by kind and category and says which report line counts them
 * (Income Statement, Expense Analysis, Balance Sheet) — or "not in any report" (a problem to review). Also checks the
 * trail: each one has its fund entry, and, from the account tracking start, its Financial Account.
 * Returns rows: kind, category, n, amount, where, ok (false = not reported), in_fund, fund_n, acc_n, acc_due.
 */
function fr_money_audit(mysqli $conn): array
{
    $hasFa = fr_has_table($conn, 'fa_movement_accounts');
    $track = null;
    if ($hasFa) { require_once __DIR__ . '/fin_accounts.php'; $track = fa_tracking_start($conn); }
    $rows = fr_rows($conn, "SELECT t.transaction_type kind, COALESCE(NULLIF(t.category, ''), '—') cat, COALESCE(NULLIF(t.expense_category, ''), '') ecat, t.is_automatic auto,
            (CASE WHEN s.id IS NULL THEN 0 ELSE 1 END) sale, COUNT(*) n, SUM(t.amount) amount,
            SUM(CASE WHEN EXISTS (SELECT 1 FROM fund_movements m WHERE m.transaction_id = t.id OR (s.id IS NOT NULL AND m.ref_type IN ('SALE', 'SALE_COST', 'SALE_SVC_COST') AND m.ref_id = s.id)) THEN 1 ELSE 0 END) fund_n,   /* a sale payment reaches the funds through its sale */
            SUM(CASE WHEN " . ($track ? "t.transaction_date >= '" . mysqli_real_escape_string($conn, $track) . "'" : '0') . " THEN 1 ELSE 0 END) acc_due,
            SUM(CASE WHEN " . ($hasFa && $track ? "t.transaction_date >= '" . mysqli_real_escape_string($conn, $track) . "' AND EXISTS (SELECT 1 FROM fund_movements m JOIN fa_movement_accounts x ON x.movement_id = m.id WHERE m.transaction_id = t.id OR (s.id IS NOT NULL AND m.ref_type IN ('SALE', 'SALE_COST', 'SALE_SVC_COST') AND m.ref_id = s.id))" : '0') . " THEN 1 ELSE 0 END) acc_n
        FROM transactions t LEFT JOIN sales s ON s.transaction_id = t.id
        WHERE t.status = 'approved' AND t.transaction_type IN ('Income', 'Expense')
        GROUP BY t.transaction_type, cat, ecat, t.is_automatic, sale ORDER BY t.transaction_type DESC, amount DESC");
    $out = [];
    foreach ($rows as $r) {
        $c = $r['cat']; $e = $r['ecat']; $auto = (int) $r['auto'] === 1; $ok = true;
        if ($r['kind'] === 'Income') {
            if ((int) $r['sale']) { $w = 'Income Statement › Revenue (the sale itself)'; }
            elseif ($c === 'Loan Received') { $w = 'Balance Sheet › Loans (money borrowed, not income)'; }
            elseif ($c === 'Customer Loan Late Fees') { $w = 'Income Statement › Late payment charges — customer loans'; }
            elseif ($c === 'Loan Principal Recovered') { $w = 'Balance Sheet › Customer loans receivable (principal back, not income)'; }
            elseif ($c === 'Overdue Charges') { $w = 'Income Statement › Late payment charges — sales invoices (counted from the credit ledger)'; }
            elseif (in_array($c, ['Capital', 'Capital Contribution', 'Investor Capital', 'Investment'], true)) { $w = 'Balance Sheet › Equity (capital put in)'; }
            elseif (!$auto) { $w = 'Income Statement › Other income — ' . $c; }
            else { $w = 'Not in any report — review'; $ok = false; }
        } else {
            if (!$auto) { $w = 'Income Statement and Expense Analysis › Operating expenses — ' . ($e ?: 'Uncategorised expenses'); }
            elseif ($c === 'Service') { $w = 'Income Statement and Expense Analysis › Operating expenses — ' . ($e ?: 'Service') . ' (posted automatically)'; }
            elseif ($c === 'Loyalty Reward') { $w = 'Income Statement › Customer loyalty rewards'; }
            elseif ($c === 'Loan Charges') { $w = 'Income Statement › Finance costs (loan fees and charges)'; }
            elseif ($c === 'Payroll') { $w = 'Income Statement › Salaries & wages (from the payslips; this is the payment)'; }
            elseif ($c === 'Purchase (Re-stock)') { $w = 'Balance Sheet › Inventory; cost of sales when sold'; }
            elseif ($c === 'Customer Loan Disbursed') { $w = 'Balance Sheet › Customer loans receivable (money lent, not an expense)'; }
            elseif ($c === 'Loan Repayment') { $w = 'Balance Sheet › Loans (principal); interest in Finance costs'; }
            elseif (in_array($c, ['Asset Purchase', 'Capital Fund purchase'], true)) { $w = 'Balance Sheet › Property & equipment; depreciation in the Income Statement'; }
            else { $w = 'Not in any report — review'; $ok = false; }
        }
        $out[] = ['kind' => $r['kind'], 'category' => $c . ($e !== '' && $e !== $c ? ' › ' . $e : '') . ((int) $r['sale'] ? ' (sale payments)' : '') . ($auto ? ' · automatic' : ''),
            'n' => (int) $r['n'], 'amount' => round((float) $r['amount'], 2), 'where' => $w, 'ok' => $ok,
            'fund_n' => (int) $r['fund_n'], 'acc_n' => (int) $r['acc_n'], 'acc_due' => (int) $r['acc_due']];
    }
    return $out;
}

/**
 * NEW (spec 21, 1b): for each sale id, the 20% service cost due (profit rule) and what is already in the RM Capital Fund.
 * [sale_id => ['due' => float, 'posted' => float, 'missing' => float]] (only sales with services).
 */
function fr_service_cost_gap(mysqli $conn, array $saleIds = []): array
{
    require_once __DIR__ . '/profit_rules.php';
    $cost = sales_report_line_cost_sql('s', 'si', 'p');
    $where = $saleIds ? 's.id IN (' . implode(',', array_map('intval', $saleIds)) . ')' : "s.status = 'Paid'";
    $out = [];
    foreach (fr_rows($conn, "SELECT s.id, SUM(CASE WHEN si.item_type = 'Service' THEN $cost ELSE 0 END) due FROM sales s JOIN sale_items si ON si.sale_id = s.id LEFT JOIN products p ON p.id = si.product_id
        WHERE $where GROUP BY s.id HAVING SUM(CASE WHEN si.item_type = 'Service' THEN 1 ELSE 0 END) > 0") as $r) { $out[(int) $r['id']] = ['due' => round((float) $r['due'], 2), 'posted' => 0.0]; }
    if ($out) {
        foreach (fr_rows($conn, "SELECT ref_id, SUM(CASE WHEN direction = 'IN' THEN amount ELSE -amount END) v FROM fund_movements WHERE ref_type = 'SALE_SVC_COST' AND ref_id IN (" . implode(',', array_keys($out)) . ') GROUP BY ref_id') as $r) {
            if (isset($out[(int) $r['ref_id']])) { $out[(int) $r['ref_id']]['posted'] = round((float) $r['v'], 2); }
        }
    }
    foreach ($out as &$o) { $o['missing'] = round($o['due'] - $o['posted'], 2); } unset($o);
    return $out;
}

/** Explains each differing record in plain words, with its date and flags. */
function fr_describe(mysqli $conn, array &$items, array $mvInfo): void
{
    $ids = ['sale' => [], 'tx' => [], 'loan' => [], 'xfer' => [], 'mv' => []];
    foreach ($items as $i) { [$t, $id] = explode(':', $i['key']); $ids[$t][] = (int) $id; }
    $in = function ($a) { return $a ? implode(',', array_map('intval', $a)) : '0'; };
    $sales = []; foreach (fr_rows($conn, 'SELECT s.*, c.name cname FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.id IN (' . $in($ids['sale']) . ')') as $r) { $sales[(int) $r['id']] = $r; }
    $txs = []; foreach (fr_rows($conn, 'SELECT * FROM transactions WHERE id IN (' . $in($ids['tx']) . ')') as $r) { $txs[(int) $r['id']] = $r; }
    $loans = []; foreach (fr_rows($conn, 'SELECT * FROM loans WHERE id IN (' . $in($ids['loan']) . ')') as $r) { $loans[(int) $r['id']] = $r; }
    $rev = [];
    foreach (fr_rows($conn, 'SELECT record_type, record_id, status, note FROM fr_reviews') as $r) { $rev[$r['record_type'] . ':' . $r['record_id']] = $r; }
    $svcGap = fr_service_cost_gap($conn, $ids['sale']); // NEW (spec 21): 20% service cost of each sale, due and already in the Capital Fund
    foreach ($items as &$i) {
        [$t, $id] = explode(':', $i['key']); $id = (int) $id;
        $b = $i['bs']; $l = $i['ledger'];
        $i += ['ref' => '', 'date' => null, 'what' => '', 'cause' => 'other', 'cause_label' => '', 'explain' => '', 'kind' => 'error', 'link' => '', 'flags' => [], 'record_type' => $t, 'record_id' => $id];
        if ($t === 'sale') {
            $s = $sales[$id] ?? null;
            $i['ref'] = 'Sale #' . $id; $i['link'] = '../sales/view.php?id=' . $id;
            if ($s) {
                $i['date'] = $s['sale_date']; $i['what'] = ($s['cname'] ?: 'Walk-in') . ' · ' . $s['status'] . ' · total ' . fr_money($s['total_amount']) . ' · paid ' . fr_money($s['amount_paid']);
                if (in_array($s['status'], ['Partially Paid', 'Credit'], true) && abs($l) < 0.01) {
                    $i['cause'] = 'sale_partial'; $i['kind'] = 'timing';
                    $i['explain'] = 'Money received on an invoice that is not fully paid: the Balance Sheet counts it as cash, but the funds receive a sale\'s money only when it is fully paid.';
                } elseif (!in_array($s['status'], ['Paid', 'Partially Paid', 'Credit'], true)) {
                    $i['cause'] = 'sale_invalid_in_funds';
                    $i['explain'] = 'Sale is ' . $s['status'] . ' (not a valid sale) but its fund entries (' . fr_money($l) . ') were not reversed: the funds hold money the business does not have.';
                } elseif ($s['status'] === 'Paid' && abs($l - ($svcGap[$id]['posted'] ?? 0)) < 0.01) { // CHANGED (spec 21): a sale holding only its 20% service cost still never had its profit put in the funds
                    $i['cause'] = 'sale_not_allocated';
                    $i['explain'] = 'Paid sale that never reached any fund (paid before the funds existed, or the allocation failed).';
                } elseif ($b > $l && $s['status'] === 'Paid' && ($svcGap[$id]['missing'] ?? 0) >= 0.01) {
                    // NEW (spec 21, 1b): the 20% service cost belongs to the RM Capital Fund and is not there yet
                    $g = $svcGap[$id];
                    $i['cause'] = 'sale_svc_unposted'; $i['kind'] = 'error';
                    $i['explain'] = 'The ' . round((1 - SALES_SERVICE_PROFIT_RATE) * 100) . '% service cost of this sale (' . fr_money($g['due']) . ') belongs to the RM Capital Fund but ' . ($g['posted'] > 0.004 ? 'only ' . fr_money($g['posted']) . ' was posted' : 'was never posted') . '. Post it from Integration fixes › Service cost of past sales.'
                        . (abs(($b - $l) - $g['missing']) >= 0.01 ? ' The other ' . fr_money(($b - $l) - $g['missing']) . ' is rounding or a part outside the profit rule.' : '');
                } elseif ($b > $l) {
                    $i['cause'] = 'sale_part_outside'; $i['kind'] = 'structural';
                    $i['explain'] = 'Only the profit and the cost of goods reach the funds; ' . fr_money($b - $l) . ' of the money received (estimated service cost or rounding) is counted as cash but sits in no fund.';
                } else {
                    $i['cause'] = 'sale_funds_exceed';
                    $i['explain'] = 'The funds received ' . fr_money($l - $b) . ' more than the money collected on this sale (profit allocated on an amount later reduced, or allocated twice).';
                }
            } else { $i['cause'] = 'orphan_entries'; $i['explain'] = 'Fund entries point to a sale that no longer exists.'; }
        } elseif ($t === 'tx') {
            $x = $txs[$id] ?? null;
            $i['ref'] = function_exists('tx_reference') ? tx_reference($id) : 'TX#' . $id; $i['link'] = '../transactions/view.php?id=' . $id;
            if ($x) {
                $i['date'] = $x['transaction_date']; $i['what'] = $x['transaction_type'] . ' · ' . $x['category'] . ($x['expense_category'] ? ' / ' . $x['expense_category'] : '') . ' · ' . fr_money($x['amount']) . ' · ' . $x['status'] . ' · ' . mb_substr((string) $x['description'], 0, 90);
                if (abs($b) >= 0.01 && abs($l) < 0.01) {
                    if ($x['category'] === 'Loan Received') { $i['cause'] = 'loan_outside_funds'; $i['explain'] = 'Loan money recorded as received, but it never went into any fund: counted as cash by the Balance Sheet only (often a loan recorded before MY MOTIVE was fully in use).'; }
                    elseif ($x['transaction_type'] === 'Income') { $i['cause'] = 'income_no_fund'; $i['explain'] = 'Approved income with no fund entry: counted as cash by the Balance Sheet, never added to the funds.'; }
                    else { $i['cause'] = 'expense_no_fund'; $i['explain'] = 'Approved expense with no fund entry: lowers Balance Sheet cash, never taken from a fund.'; }
                } elseif (abs($b) < 0.01) {
                    $i['cause'] = 'fund_entry_not_counted';
                    $i['explain'] = 'Fund entries of ' . fr_money($l) . ' exist for a transaction the Balance Sheet does not count (status ' . $x['status'] . ($x['category'] === 'Asset Loss' ? ', Asset Loss' : '') . ($x['is_automatic'] ? ', automatic' : '') . ').'
                        . ($x['status'] !== 'approved' ? ' Its fund entries should have been reversed when it stopped being approved.' : '');
                } else {
                    $i['cause'] = 'amount_mismatch';
                    $i['explain'] = 'The transaction counts ' . fr_money($b) . ' but its fund entries total ' . fr_money($l) . ' (amount changed without the fund following, or posted twice).';
                }
                if ($x['transaction_date'] < FR_LEGACY_TX_BEFORE) { $i['flags'][] = 'before Aug 2026'; }
                if (preg_match('/\btest(ing)?\b|\bdemo\b|\btrial\b|\bessai\b|\bigerageza/i', (string) $x['description'])) { $i['flags'][] = 'looks like a test'; }
            } else { $i['cause'] = 'orphan_entries'; $i['explain'] = 'Fund entries point to a transaction that no longer exists.'; }
        } elseif ($t === 'loan') {
            $ln = $loans[$id] ?? null;
            $i['ref'] = 'LN-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT); $i['link'] = '../loans/view.php?id=' . $id;
            if ($ln) {
                $i['date'] = $ln['loan_start_date']; $i['what'] = $ln['lender'] . ' · ' . $ln['loan_type'] . ' · ' . fr_money($ln['loan_amount']) . ' · ' . $ln['status'];
                if (substr((string) $ln['created_at'], 0, 10) < FR_LEGACY_LOAN_BEFORE) { $i['flags'][] = 'loan before Oct 2026'; }
            }
            $i['cause'] = 'loan_fund_only';
            $i['explain'] = 'Loan money in the RM Capital Fund (' . fr_money($l) . ') whose "Loan Received" transaction is missing or not approved: the funds count it, the Balance Sheet does not.';
        } else {
            $m = $mvInfo[$i['key']][0] ?? null;
            $i['ref'] = $t === 'xfer' ? 'Fund transfer #' . $id : 'Fund entry #' . $id;
            if ($m) {
                $i['date'] = substr((string) $m['created_at'], 0, 10);
                $i['what'] = $m['fund_name'] . ' · ' . fr_eff($m) . ' ' . $m['direction'] . ' ' . fr_money($m['amount']) . ($m['ref_type'] ? ' · ' . $m['ref_type'] : '') . ' · ' . mb_substr((string) $m['description'], 0, 90);
                if ($m['fund_code'] !== 'CAPITAL' && fr_eff($m) === 'CAPITAL_INFLOW') {
                    $i['cause'] = 'inflow_other_fund'; $i['explain'] = 'Money put directly into ' . $m['fund_name'] . ' (capital / opening balance). The Balance Sheet formula only counts capital put into the RM Capital Fund.';
                } else {
                    $i['cause'] = 'fund_only_entry'; $i['explain'] = 'Fund entry not linked to any sale or transaction: the funds count it, the Balance Sheet formula does not.';
                }
                if ($i['date'] < FR_LEGACY_TX_BEFORE) { $i['flags'][] = 'before Aug 2026'; }
            }
        }
        $labels = ['sale_partial' => 'Part-payments on invoices not fully paid (timing)', 'sale_svc_unposted' => 'Service cost (20%) of paid sales not yet in the RM Capital Fund', 'sale_part_outside' => 'Sale money outside the funds (rounding or outside the profit rule)', 'sale_not_allocated' => 'Paid sales never put in a fund',
            'sale_invalid_in_funds' => 'Cancelled / invalid sales still in the funds', 'sale_funds_exceed' => 'Funds received more than the sale collected', 'income_no_fund' => 'Income with no fund entry', 'expense_no_fund' => 'Expenses with no fund entry',
            'loan_outside_funds' => 'Loans received outside the funds', 'loan_fund_only' => 'Loan money in the fund without its transaction', 'fund_entry_not_counted' => 'Fund entries of transactions not counted (pending, rejected, deleted…)',
            'amount_mismatch' => 'Transaction and fund amounts differ', 'inflow_other_fund' => 'Capital put into a fund other than the Capital Fund', 'fund_only_entry' => 'Fund entries without a source record', 'orphan_entries' => 'Fund entries of records that no longer exist', 'other' => 'Other'];
        $i['cause_label'] = $labels[$i['cause']] ?? $i['cause'];
        $r = $rev[$t === 'tx' ? 'transaction:' . $id : ($t === 'mv' ? 'movement:' . $id : $t . ':' . $id)] ?? null;
        $i['review'] = $r['status'] ?? 'Not reviewed'; $i['review_note'] = $r['note'] ?? '';
    }
    unset($i);
}

/** Financial Accounts total compared with the fund ledger's cash. */
function fr_accounts_view(mysqli $conn, float $ledgerCash): array
{
    if (!fr_has_table($conn, 'fa_accounts')) { return ['exists' => false]; }
    fa_ensure($conn);
    $accs = fa_accounts($conn);
    if (!$accs) { return ['exists' => false]; }
    $bal = fa_balances(fa_matrix($conn));
    $total = round(array_sum($bal), 2);
    $opening = (float) (fr_rows($conn, 'SELECT COALESCE(SUM(opening_balance), 0) v FROM fa_accounts')[0]['v'] ?? 0);
    $adj = (float) (fr_rows($conn, "SELECT COALESCE(SUM(CASE WHEN direction = 'IN' THEN amount ELSE -amount END), 0) v FROM fa_adjustments WHERE status = 'Posted'")[0]['v'] ?? 0);
    $unassigned = 0.0; $unN = 0;
    foreach (fa_unassigned($conn, 100000) as $u) { $unassigned += $u['direction'] === 'IN' ? (float) $u['amount'] : -(float) $u['amount']; $unN++; }
    $first = fr_rows($conn, 'SELECT MIN(opening_date) d FROM fa_accounts')[0]['d'] ?? null;
    $before = $first ? (float) (fr_rows($conn, "SELECT COALESCE(SUM(CASE WHEN m.direction = 'IN' THEN m.amount ELSE -m.amount END), 0) v FROM fund_movements m LEFT JOIN fund_movements o ON o.id = m.reverses_movement_id
        LEFT JOIN transactions t ON t.id = m.transaction_id WHERE " . fa_mdate_sql() . " < '" . mysqli_real_escape_string($conn, $first) . "' AND " . fa_cash_sql())[0]['v'] ?? 0) : 0.0;
    $accList = [];
    foreach ($accs as $a) { $accList[] = ['id' => (int) $a['id'], 'name' => $a['name'], 'type' => $a['type'], 'status' => $a['status'], 'balance' => round($bal[(int) $a['id']] ?? 0, 2)]; }
    return ['exists' => true, 'total' => $total, 'diff' => round($ledgerCash - $total, 2), 'opening' => round($opening, 2), 'adjustments' => round($adj, 2), 'unassigned' => round($unassigned, 2), 'unassigned_n' => $unN,
        'before_tracking' => round($before, 2), 'first_date' => $first, 'list' => $accList];
}

/** The cash the Balance Sheet should show: the Financial Accounts when they are set up (reconciled with statements), otherwise the fund ledger. */
function fr_verified_cash(mysqli $conn): array
{
    static $cache = null;
    if ($cache !== null) { return $cache; }
    $acc = ['exists' => false];
    if (fr_has_table($conn, 'fa_accounts') && fa_has_accounts($conn)) { $acc = ['exists' => true, 'total' => round(array_sum(fa_balances(fa_matrix($conn))), 2)]; }
    if ($acc['exists']) { return $cache = ['amount' => $acc['total'], 'source' => 'Financial Accounts (bank, Mobile Money and cash accounts)']; }
    $v = (float) (fr_rows($conn, "SELECT COALESCE(SUM(CASE WHEN m.direction = 'IN' THEN m.amount ELSE -m.amount END), 0) v FROM fund_movements m LEFT JOIN fund_movements o ON o.id = m.reverses_movement_id WHERE " . fa_cash_sql())[0]['v'] ?? 0);
    return $cache = ['amount' => round($v, 2), 'source' => 'Fund ledger (money received and paid by each fund)'];
}

/** Records to review (spec 5.3): loans before October 2026, transactions before August 2026, possible duplicates. */
function fr_legacy(mysqli $conn): array
{
    fr_ensure($conn);
    $rev = [];
    foreach (fr_rows($conn, 'SELECT * FROM fr_reviews') as $r) { $rev[$r['record_type'] . ':' . $r['record_id']] = $r; }
    $loans = fr_rows($conn, "SELECT l.*, (SELECT COUNT(*) FROM loan_payments p WHERE p.loan_id = l.id) payments,
        (SELECT COALESCE(SUM(CASE WHEN m.direction = 'IN' THEN m.amount ELSE -m.amount END), 0) FROM fund_movements m WHERE BINARY m.ref_type = 'loan' AND m.ref_id = l.id) in_fund,
        t.status rx_status, t.amount rx_amount FROM loans l LEFT JOIN transactions t ON t.id = l.received_transaction_id
        WHERE l.created_at < '" . FR_LEGACY_LOAN_BEFORE . " 00:00:00' ORDER BY l.created_at, l.id");
    foreach ($loans as &$l) { $r = $rev['loan:' . $l['id']] ?? null; $l['review'] = $r['status'] ?? 'Not reviewed'; $l['review_note'] = $r['note'] ?? ''; }
    unset($l);
    $tx = fr_rows($conn, "SELECT t.*, u.names by_name, (SELECT COUNT(*) FROM fund_movements m WHERE m.transaction_id = t.id OR (m.ref_type IN ('TX_INCOME', 'LOAN_TX') AND m.ref_id = t.id)) fund_entries
        FROM transactions t LEFT JOIN users u ON u.id = t.recorded_by WHERE t.transaction_date < '" . FR_LEGACY_TX_BEFORE . "' AND t.status <> 'deleted' ORDER BY t.transaction_date, t.id");
    foreach ($tx as &$t) {
        $r = $rev['transaction:' . $t['id']] ?? null; $t['review'] = $r['status'] ?? 'Not reviewed'; $t['review_note'] = $r['note'] ?? '';
        $t['test'] = (bool) preg_match('/\btest(ing)?\b|\bdemo\b|\btrial\b|\bessai\b|\bigerageza/i', (string) $t['description']);
    }
    unset($t);
    // Possible duplicates: same type, category, amount and date, both counted (approved).
    $dups = fr_rows($conn, "SELECT a.id a_id, b.id b_id, a.transaction_type, a.category, a.amount, a.transaction_date, a.description a_desc, b.description b_desc, a.is_automatic a_auto, b.is_automatic b_auto
        FROM transactions a JOIN transactions b ON b.id > a.id AND b.transaction_type = a.transaction_type AND b.category = a.category AND b.amount = a.amount AND b.transaction_date = a.transaction_date
        WHERE a.status = 'approved' AND b.status = 'approved' ORDER BY a.transaction_date DESC LIMIT 200");
    foreach ($dups as &$d) { $r = $rev['dup:' . $d['b_id']] ?? null; $d['review'] = $r['status'] ?? 'Not reviewed'; }
    unset($d);
    return ['loans' => $loans, 'tx' => $tx, 'dups' => $dups];
}

function fr_set_review(mysqli $conn, string $type, int $id, string $status, string $note): void
{
    fr_ensure($conn);
    $u = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null; $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'REPLACE INTO fr_reviews (record_type, record_id, status, note, user_id, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sissis', $type, $id, $status, $note, $u, $now);
    mysqli_stmt_execute($s);
}

/** Records a correction (spec 5.5). */
function fr_log(mysqli $conn, string $kind, string $type, int $id, string $ref, array $orig, array $corr, string $reason, string $verify, string $affected, ?array $before, ?array $after): int
{
    fr_ensure($conn);
    $u = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null; $now = date('Y-m-d H:i:s');
    $o = json_encode($orig, JSON_UNESCAPED_UNICODE); $c = json_encode($corr, JSON_UNESCAPED_UNICODE);
    $cb = $before['bs_cash'] ?? null; $ca = $after['bs_cash'] ?? null; $lb = $before['ledger_cash'] ?? null; $la = $after['ledger_cash'] ?? null;
    $s = mysqli_prepare($conn, 'INSERT INTO fr_corrections (kind, record_type, record_id, record_ref, original, corrected, reason, verification, affected, cash_before, cash_after, ledger_before, ledger_after, user_id, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'ssissssssddddis', $kind, $type, $id, $ref, $o, $c, $reason, $verify, $affected, $cb, $ca, $lb, $la, $u, $now);
    mysqli_stmt_execute($s);
    return (int) mysqli_insert_id($conn);
}

/**
 * Daily discrepancy check (spec 5.6): at most once a day, from the dashboard. Records the figures and alerts the
 * people who can reconcile when an error-type difference exists or the difference changed since the last check.
 */
function fr_daily_check(mysqli $conn): void
{
    $flag = sys_get_temp_dir() . '/rm_fr_check_' . md5(__DIR__) . '_' . date('Ymd');
    if (is_file($flag)) { return; }
    @touch($flag);
    try {
        fr_ensure($conn);
        if (fr_rows($conn, "SELECT id FROM fr_checks WHERE DATE(checked_at) = '" . date('Y-m-d') . "' LIMIT 1")) { return; }
        $r = fr_reconcile($conn);
        $errors = array_filter($r['items'], function ($i) { return $i['kind'] === 'error'; });
        $last = fr_rows($conn, 'SELECT * FROM fr_checks ORDER BY id DESC LIMIT 1')[0] ?? null;
        $accDiff = $r['accounts']['exists'] ? $r['accounts']['diff'] : null;
        $changed = !$last || abs((float) $last['diff_bs_ledger'] - $r['diff']) >= 1 || ($accDiff !== null && abs((float) $last['diff_ledger_accounts'] - $accDiff) >= 1);
        $alert = ($errors || ($accDiff !== null && abs($accDiff) >= 1)) && $changed;
        $now = date('Y-m-d H:i:s'); $acc = $r['accounts']['exists'] ? $r['accounts']['total'] : null; $n = count($r['items']); $al = $alert ? 1 : 0;
        $s = mysqli_prepare($conn, 'INSERT INTO fr_checks (checked_at, bs_cash, ledger_cash, accounts_cash, diff_bs_ledger, diff_ledger_accounts, items, alerted) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'sddddiii', $now, $r['bs_cash'], $r['ledger_cash'], $acc, $r['diff'], $accDiff, $n, $al);
        mysqli_stmt_execute($s);
        if ($alert) {
            require_once __DIR__ . '/access_control.php';
            require_once __DIR__ . '/notification_helper.php';
            $msg = 'Financial check: ' . count($errors) . ' record(s) make the Balance Sheet and the funds disagree (difference ' . fr_money($r['diff']) . ')' . ($accDiff !== null && abs($accDiff) >= 1 ? '; funds and Financial Accounts differ by ' . fr_money($accDiff) : '') . '. Open Financial Reconciliation.';
            foreach (fr_rows($conn, 'SELECT id, role FROM users WHERE is_active = 1') as $u) {
                $can = false; try { $can = in_array('finance_recon.view', access_user_breakdown($conn, (int) $u['id'])['effective'], true); } catch (Throwable $e) { $can = $u['role'] === 'admin'; }
                if ($can) {
                    if (function_exists('notifyUser')) { notifyUser($conn, (int) $u['id'], 'Financial discrepancy detected', $msg); }
                    else { $t = 'Financial discrepancy detected'; $st = mysqli_prepare($conn, 'INSERT INTO notifications (user_id, title, message) VALUES (?, ?, ?)'); $uid = (int) $u['id']; mysqli_stmt_bind_param($st, 'iss', $uid, $t, $msg); @mysqli_stmt_execute($st); }
                }
            }
        }
    } catch (Throwable $e) { error_log('fr_daily_check: ' . $e->getMessage()); }
}