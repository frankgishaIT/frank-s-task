<?php
/**
 * NEW FILE: includes/ref_gen.php — AUTOMATIC REFERENCE NUMBERS (Task 8).
 *
 * Every money record gets an internal reference the moment it exists, so nobody types one:
 *     TYPE-ACCT-YYYYMMDD-HHMMSS-INI-0001      e.g.  RCV-EQUI-20261203-091500-JHP-0001
 *     TYPE  what kind of record (RCV money received, PAY money paid out, TRF transfer between accounts, SPY sale payment,
 *           DLP payment to an RM Tasker, CLR customer-loan repayment, LNR company-loan repayment)
 *     ACCT  the financial account (its reference code, e.g. EQUI for Equity Bank; editable in Financial Accounts →
 *           Reference codes) or, without an account, the payment method (CASH, MOMO, BANK, CARD, GEN)
 *     date and time the record was made · INI the initials of the employee who recorded it (SYS when automatic)
 *     0001  a sequence per type and day, so the reference is unique
 *
 * Unique: every reference is registered once in ref_registry (primary key) before it is written on the record.
 * Kept across edits: a record that has a reference keeps it; only records without one get one.
 * External references (bank slip, MoMo ID, receipt number) stay in their own field, separate from ours.
 * Searchable: ref_find() looks any reference up (Search page, Transactions list).
 * Covered automatically, whichever page or process creates the record: ref_sweep() gives a reference to every record
 * that has none (run on the Dashboard and the money pages); the main forms call ref_assign() at once.
 */

const REF_SOURCES = [
    // source => [table, date column, time column, user column, account column|null, method column|null, label, [page, id column]]
    'transactions'  => ['transactions', 'transaction_date', 'created_at', 'recorded_by', 'account_id', null, 'Transaction', ['../transactions/view.php?id=', 'id']],
    'fa_transfers'  => ['fa_transfers', 'transfer_date', 'created_at', 'created_by', 'from_account', null, 'Account transfer', ['../fin_accounts/transfers.php?id=', 'id']],
    'sale_payments' => ['sale_payments', 'payment_date', 'created_at', 'recorded_by', null, 'payment_method', 'Sale payment', ['../sales/invoice.php?id=', 'sale_id']],
    'dl_payments'   => ['dl_payments', 'paid_on', 'created_at', 'recorded_by', 'account_id', 'method', 'RM Tasker payment', ['../delegations/view.php?id=', 'delegation_id']],
    'cl_payments'   => ['cl_payments', 'paid_on', 'created_at', 'verified_by', null, 'method', 'Customer loan repayment', ['../rm_loans/application.php?id=', 'application_id']],
    'loan_payments' => ['loan_payments', 'payment_date', 'created_at', 'recorded_by', null, null, 'Company loan repayment', ['../loans/view.php?id=', 'loan_id']],
    'tax_payments'  => ['tax_payments', 'paid_on', 'created_at', 'recorded_by', null, 'method', 'Tax payment', ['../tax/obligations.php?id=', 'obligation_id']], // NEW (Task 1.5)
];
const REF_TYPES = ['RCV' => 'Money received', 'PAY' => 'Money paid out', 'TRF' => 'Transfer between accounts', 'SPY' => 'Sale payment',
    'DLP' => 'Payment to an RM Tasker', 'CLR' => 'Customer loan repayment', 'LNR' => 'Company loan repayment', 'TAX' => 'Tax payment'];

function ref_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    // Table changes only when something is missing (a table change would end an open database transaction):
    // pages that record payments inside a transaction call ref_ensure() first, before the transaction starts.
    $missing = false;
    try { $missing = !@mysqli_query($conn, 'SELECT 1 FROM ref_registry LIMIT 0') || !@mysqli_query($conn, 'SELECT 1 FROM ref_account_codes LIMIT 0'); } catch (Throwable $e) { $missing = true; }
    if ($missing) {
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS ref_registry (ref_no VARCHAR(48) NOT NULL, source VARCHAR(20) NOT NULL, record_id INT(11) NOT NULL,
        type_code VARCHAR(4) NOT NULL, created_by INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (ref_no), KEY src (source, record_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS ref_account_codes (account_id INT(11) NOT NULL, code VARCHAR(6) NOT NULL, set_by INT(11) NULL, set_at DATETIME NOT NULL, PRIMARY KEY (account_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
    foreach (REF_SOURCES as $src => $c) {
        try {
            if (!@mysqli_query($conn, "SELECT 1 FROM `{$c[0]}` LIMIT 0")) { continue; }       // module not installed
        } catch (Throwable $e) { continue; }
        try { $has = (bool) @mysqli_query($conn, "SELECT ref_no FROM `{$c[0]}` LIMIT 0"); } catch (Throwable $e) { $has = false; }
        if (!$has) {
            try { mysqli_query($conn, "ALTER TABLE `{$c[0]}` ADD COLUMN ref_no VARCHAR(48) NULL"); } catch (Throwable $e2) { error_log('ref_ensure ' . $c[0] . ': ' . $e2->getMessage()); }
        }
    }
}

/** Reference code of a financial account: the one set by management, else from its name (Equity Bank → EQUI). */
function ref_account_code(mysqli $conn, ?int $accountId): ?string
{
    static $cache = [];
    if (!$accountId) { return null; }
    if (isset($cache[$accountId])) { return $cache[$accountId]; }
    ref_ensure($conn);
    $set = mysqli_fetch_row(mysqli_query($conn, 'SELECT code FROM ref_account_codes WHERE account_id = ' . (int) $accountId));
    if ($set) { return $cache[$accountId] = $set[0]; }
    $a = null;
    try { $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT name, type FROM fa_accounts WHERE id = ' . (int) $accountId)); } catch (Throwable $e) { }
    if (!$a) { return $cache[$accountId] = 'AC' . (int) $accountId; }
    return $cache[$accountId] = ref_code_from_name((string) $a['name']);
}

function ref_code_from_name(string $name): string
{
    $clean = strtoupper(preg_replace('/[^A-Za-z0-9 ]/', '', $name));
    $words = array_values(array_filter(explode(' ', $clean), function ($w) { return $w !== '' && !in_array($w, ['BANK', 'THE', 'OF', 'LTD', 'PLC', 'ACCOUNT'], true); }));
    if (!$words) { $words = array_values(array_filter(explode(' ', $clean))); }
    if (!$words) { return 'GEN'; }
    if (count($words) >= 2 && strlen($words[0]) <= 3) { return substr($words[0] . $words[1], 0, 4); }     // "MTN Mobile Money" → MTNM
    return substr($words[0], 0, 4);                                                                        // "Equity Bank" → EQUI, "Cash on Hand" → CASH, "Mobile Money" → MOBI
}

/** Payment method → code when there is no account. */
function ref_method_code(?string $method): string
{
    $m = strtolower((string) $method);
    if ($m === '') { return 'GEN'; }
    if (strpos($m, 'cash') !== false) { return 'CASH'; }
    if (strpos($m, 'momo') !== false || strpos($m, 'mobile') !== false || strpos($m, 'mtn') !== false || strpos($m, 'airtel') !== false) { return 'MOMO'; }
    if (strpos($m, 'card') !== false || strpos($m, 'visa') !== false) { return 'CARD'; }
    if (strpos($m, 'bank') !== false || strpos($m, 'transfer') !== false || strpos($m, 'cheque') !== false) { return 'BANK'; }
    return 'GEN';
}

/** Employee initials: "Joe H. Patrick" → JHP; nobody → SYS (automatic records). */
function ref_initials(mysqli $conn, ?int $uid): string
{
    static $cache = [];
    if (!$uid) { return 'SYS'; }
    if (isset($cache[$uid])) { return $cache[$uid]; }
    $n = mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . (int) $uid));
    $parts = $n ? preg_split('/[\s.\-]+/', trim((string) $n[0])) : [];
    $ini = '';
    foreach ($parts as $p) { if ($p !== '' && ctype_alpha($p[0])) { $ini .= strtoupper($p[0]); } }
    return $cache[$uid] = ($ini !== '' ? substr($ini, 0, 3) : 'U' . $uid);
}

/** Type code of a record. */
function ref_type(string $source, array $row): string
{
    switch ($source) {
        case 'transactions': return strcasecmp((string) ($row['transaction_type'] ?? ''), 'Income') === 0 ? 'RCV' : 'PAY';
        case 'fa_transfers': return 'TRF';
        case 'sale_payments': return 'SPY';
        case 'dl_payments': return 'DLP';
        case 'cl_payments': return 'CLR';
        case 'loan_payments': return 'LNR';
        case 'tax_payments': return 'TAX';
    }
    return 'GEN';
}

/** Give one record its reference (if it has none) and return it. */
function ref_assign(mysqli $conn, string $source, int $id): ?string
{
    if (!isset(REF_SOURCES[$source]) || $id <= 0) { return null; }
    ref_ensure($conn);
    [$table, $dCol, $tCol, $uCol, $aCol, $mCol] = REF_SOURCES[$source];
    try { $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM `$table` WHERE id = $id")); } catch (Throwable $e) { return null; }
    if (!$row) { return null; }
    if (!empty($row['ref_no'])) { return $row['ref_no']; }                       // kept across edits
    $type = ref_type($source, $row);
    $acct = ($aCol && !empty($row[$aCol])) ? ref_account_code($conn, (int) $row[$aCol]) : null;
    if (!$acct) { $acct = ref_method_code($mCol ? ($row[$mCol] ?? '') : ($source === 'transactions' ? '' : '')); }
    $created = (string) ($row[$tCol] ?? '') ?: date('Y-m-d H:i:s');
    $day = substr((string) ($row[$dCol] ?? '') ?: $created, 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) { $day = substr($created, 0, 10); }
    $time = preg_match('/\d{2}:\d{2}:\d{2}/', $created, $m) ? str_replace(':', '', $m[0]) : date('His');
    $uid = ($uCol && !empty($row[$uCol])) ? (int) $row[$uCol] : null;
    $ini = ref_initials($conn, $uid);
    $stem = $type . '-' . $acct . '-' . str_replace('-', '', $day) . '-' . $time . '-' . $ini . '-';
    $seq = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM ref_registry WHERE type_code = '$type' AND ref_no LIKE '%-" . str_replace('-', '', $day) . "-%'"))[0] ?? 0) + 1;
    $now = date('Y-m-d H:i:s');
    for ($try = 0; $try < 50; $try++, $seq++) {
        $ref = $stem . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
        $s = mysqli_prepare($conn, 'INSERT INTO ref_registry (ref_no, source, record_id, type_code, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'ssisis', $ref, $source, $id, $type, $uid, $now);
        try { $ok = mysqli_stmt_execute($s); } catch (Throwable $e) { $ok = false; }    // taken → next number
        if ($ok) {
            $u = mysqli_prepare($conn, "UPDATE `$table` SET ref_no = ? WHERE id = ? AND (ref_no IS NULL OR ref_no = '')");
            mysqli_stmt_bind_param($u, 'si', $ref, $id); mysqli_stmt_execute($u);
            if (mysqli_stmt_affected_rows($u) !== 1) {                                       // someone else was faster: keep theirs
                mysqli_query($conn, "DELETE FROM ref_registry WHERE ref_no = '" . mysqli_real_escape_string($conn, $ref) . "'");
                return mysqli_fetch_row(mysqli_query($conn, "SELECT ref_no FROM `$table` WHERE id = $id"))[0] ?? null;
            }
            return $ref;
        }
    }
    error_log("ref_assign: no free reference for $source #$id");
    return null;
}

/** Give a reference to every record that has none (oldest first, at most $limit per source per run). */
function ref_sweep(mysqli $conn, int $limit = 300): int
{
    ref_ensure($conn);
    $n = 0;
    foreach (REF_SOURCES as $src => $c) {
        try { $res = mysqli_query($conn, "SELECT id FROM `{$c[0]}` WHERE ref_no IS NULL OR ref_no = '' ORDER BY id LIMIT " . (int) $limit); }
        catch (Throwable $e) { continue; }
        while ($res && ($r = mysqli_fetch_row($res))) { if (ref_assign($conn, $src, (int) $r[0])) { $n++; } }
    }
    return $n;
}

/** Look a reference up (full or partial): [[ref, source label, record id, link], …]. */
function ref_find(mysqli $conn, string $q, int $limit = 20): array
{
    ref_ensure($conn);
    $q = strtoupper(trim($q));
    if (strlen($q) < 4) { return []; }
    $s = mysqli_prepare($conn, 'SELECT ref_no, source, record_id FROM ref_registry WHERE ref_no LIKE ? ORDER BY created_at DESC LIMIT ' . (int) $limit);
    $like = '%' . $q . '%'; mysqli_stmt_bind_param($s, 's', $like); mysqli_stmt_execute($s);
    $out = [];
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($s), MYSQLI_ASSOC) as $r) {
        $c = REF_SOURCES[$r['source']] ?? null;
        $link = '';
        if ($c) {
            [$page, $col] = $c[7];
            $pid = $col === 'id' ? (int) $r['record_id'] : (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT `$col` FROM `{$c[0]}` WHERE id = " . (int) $r['record_id']))[0] ?? 0);
            $link = $page . $pid;
        }
        $out[] = [$r['ref_no'], $c ? $c[6] : $r['source'], (int) $r['record_id'], $link];
    }
    return $out;
}

/** Small note for forms: our reference is automatic; the external one is optional. */
function ref_form_note(string $example = 'RCV-EQUI-20261203-091500-JHP-0001'): string
{
    return '<div class="form-text" style="font-size:11.5px">Our reference is created automatically when you save (for example <code>' . htmlspecialchars($example, ENT_QUOTES, 'UTF-8') . '</code>). Type here only the bank slip, MoMo ID or receipt number given by someone else, if any.</div>';
}