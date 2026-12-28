<?php
/**
 * NEW FILE: includes/payment_display.php — PAYMENT DETAILS shown to customers (spec 23, Task 3).
 *
 * The bank account and MoMo code printed on invoices, proformas and receipts, and used in SMS ({momo_code},
 * {bank_account}, {payment_details}), are no longer written in the code. An Administrator chooses them in
 * Financial Accounts > Invoice & SMS payment details (fin_accounts.manage):
 *   - each line is a payment method: its title (e.g. "Bank Transfer – EQUITY BANK"), the label and value of the
 *     detail (Account No / MoMo Code), the account names, and whether it shows on invoices and / or in SMS;
 *   - a line can be LINKED to a Financial Account: its number and bank then come from that account, so a change made
 *     in Financial Accounts appears on the next invoice and SMS without any other step;
 *   - every change is kept in the history (who, when, before → after).
 * Until an Administrator changes anything, the two lines used so far are created as they were (Equity Bank
 * 4020201146022 and MTN MoMo code 070600, RISE MOTIVE Ltd), so invoices and SMS look exactly as before.
 * Every function is safe: if the table cannot be read, the earlier details are used and nothing breaks.
 */

const PD_KINDS = ['bank' => 'Bank transfer', 'momo' => 'Mobile Money (MoMo code)', 'other' => 'Other'];
const PD_DEFAULTS = [
    ['bank', 'Bank Transfer – EQUITY BANK', 'Account No', '4020201146022', '', 1, 1, 1],
    ['momo', 'MTN-MoMo Code', 'MoMo Code', '070600', 'RISE MOTIVE Ltd', 2, 1, 1],
];

function pd_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function pd_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS fa_payment_display (id INT(11) NOT NULL AUTO_INCREMENT, kind VARCHAR(10) NOT NULL DEFAULT 'bank', account_id INT(11) NULL,
        method VARCHAR(100) NULL, detail_label VARCHAR(40) NULL, detail_value VARCHAR(80) NULL, holder VARCHAR(120) NULL, sort INT(11) NOT NULL DEFAULT 0,
        on_invoice TINYINT(1) NOT NULL DEFAULT 1, on_sms TINYINT(1) NOT NULL DEFAULT 1, is_active TINYINT(1) NOT NULL DEFAULT 1, updated_by INT(11) NULL, updated_at DATETIME NULL,
        PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS fa_payment_display_log (id INT(11) NOT NULL AUTO_INCREMENT, at DATETIME NOT NULL, user_id INT(11) NULL, action VARCHAR(20) NOT NULL,
        before_text TEXT NULL, after_text TEXT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $r = mysqli_query($conn, 'SELECT COUNT(*) FROM fa_payment_display');
    if ($r && (int) mysqli_fetch_row($r)[0] === 0) {
        foreach (PD_DEFAULTS as [$k, $m, $l, $v, $h, $sort, $inv, $sms]) {
            $s = mysqli_prepare($conn, 'INSERT INTO fa_payment_display (kind, method, detail_label, detail_value, holder, sort, on_invoice, on_sms, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)');
            mysqli_stmt_bind_param($s, 'sssssiii', $k, $m, $l, $v, $h, $sort, $inv, $sms); mysqli_stmt_execute($s);
        }
    }
}

/**
 * The payment lines with their CURRENT values (a linked Financial Account gives its number and bank).
 * $where: 'invoice' | 'sms' | 'all' (all = also the inactive ones, for the settings page).
 */
function pd_lines(mysqli $conn, string $where = 'invoice'): array
{
    try {
        pd_ensure($conn);
        $cond = $where === 'invoice' ? 'p.is_active = 1 AND p.on_invoice = 1' : ($where === 'sms' ? 'p.is_active = 1 AND p.on_sms = 1' : '1 = 1');
        $hasFa = (bool) mysqli_num_rows(mysqli_query($conn, "SHOW TABLES LIKE 'fa_accounts'"));
        $sql = $hasFa
            ? "SELECT p.*, a.name acc_name, a.type acc_type, a.provider acc_provider, a.identifier acc_identifier, a.status acc_status FROM fa_payment_display p LEFT JOIN fa_accounts a ON a.id = p.account_id WHERE $cond ORDER BY p.sort, p.id"
            : "SELECT p.*, NULL acc_name, NULL acc_type, NULL acc_provider, NULL acc_identifier, NULL acc_status FROM fa_payment_display p WHERE $cond ORDER BY p.sort, p.id";
        $rows = mysqli_fetch_all(mysqli_query($conn, $sql), MYSQLI_ASSOC);
    } catch (Throwable $e) {
        error_log('pd_lines: ' . $e->getMessage());
        $rows = [];
        foreach (PD_DEFAULTS as $i => [$k, $m, $l, $v, $h, $sort]) { $rows[] = ['id' => 0, 'kind' => $k, 'account_id' => null, 'method' => $m, 'detail_label' => $l, 'detail_value' => $v, 'holder' => $h, 'sort' => $sort, 'on_invoice' => 1, 'on_sms' => 1, 'is_active' => 1, 'acc_name' => null, 'acc_type' => null, 'acc_provider' => null, 'acc_identifier' => null, 'acc_status' => null]; }
    }
    $out = [];
    foreach ($rows as $r) {
        $linked = !empty($r['account_id']) && $r['acc_name'] !== null;
        if ($linked && $where !== 'all' && $r['acc_status'] !== 'Active') { continue; } // a deactivated account is never shown to customers
        $r['linked'] = $linked;
        $r['show_method'] = trim((string) $r['method']) !== '' ? trim((string) $r['method']) : pd_method_for($r);
        $r['show_label'] = trim((string) $r['detail_label']) !== '' ? trim((string) $r['detail_label']) : ($r['kind'] === 'momo' ? 'MoMo Code' : 'Account No');
        $r['show_value'] = $linked && trim((string) $r['acc_identifier']) !== '' ? trim((string) $r['acc_identifier']) : trim((string) $r['detail_value']);
        if ($r['show_value'] === '') { continue; }
        $out[] = $r;
    }
    return $out;
}

/** Title of a line linked to an account when no title is typed: "Bank Transfer – EQUITY BANK" / "MTN-MoMo Code". */
function pd_method_for(array $r): string
{
    $prov = trim((string) ($r['acc_provider'] ?? '')) ?: trim((string) ($r['acc_name'] ?? ''));
    if ($r['kind'] === 'momo') { return ($prov !== '' ? mb_strtoupper($prov) . ' ' : '') . 'MoMo Code'; }
    if ($r['kind'] === 'bank') { return 'Bank Transfer' . ($prov !== '' ? ' – ' . mb_strtoupper($prov) : ''); }
    return $prov !== '' ? $prov : 'Payment';
}

/** The "ACCEPTED PAYMENT METHODS" lines of an invoice / proforma (same classes as before: pm-option, pm-detail, pm-label). */
function pd_invoice_html(mysqli $conn): string
{
    $h = '';
    foreach (pd_lines($conn, 'invoice') as $r) {
        $h .= '<div class="pm-option">' . pd_e($r['show_method']) . '</div>';
        $h .= '<div class="pm-detail"><span class="pm-label">' . pd_e($r['show_label']) . ':</span> <strong>' . pd_e($r['show_value']) . '</strong></div>';
        if (trim((string) $r['holder']) !== '') { $h .= '<div class="pm-detail"><span class="pm-label">Account Names:</span> <strong>' . pd_e($r['holder']) . '</strong></div>'; }
    }
    return $h !== '' ? $h : '<div class="pm-detail">Ask RISE MOTIVE for the payment details.</div>';
}

/** Placeholders for SMS: {momo_code}, {bank_account}, {payment_details}. */
function pd_sms_vars(mysqli $conn): array
{
    $momo = ''; $bank = ''; $all = [];
    foreach (pd_lines($conn, 'sms') as $r) {
        if ($r['kind'] === 'momo' && $momo === '') { $momo = $r['show_value']; }
        if ($r['kind'] === 'bank' && $bank === '') { $bank = trim(preg_replace('/^Bank Transfer\s*(?:–|-)\s*/iu', '', $r['show_method']) . ' ' . $r['show_value']); }
        $all[] = $r['show_label'] . ' ' . $r['show_value'] . ($r['kind'] === 'bank' ? ' (' . preg_replace('/^Bank Transfer\s*(?:–|-)\s*/iu', '', $r['show_method']) . ')' : '');
    }
    return ['momo_code' => $momo, 'bank_account' => $bank, 'payment_details' => implode(', ', $all)];
}

/** One line describing a payment line, for the history. */
function pd_describe(array $r): string
{
    return ($r['method'] ?: '(from account)') . ' · ' . ($r['detail_label'] ?: '—') . ': ' . ($r['detail_value'] ?: ($r['account_id'] ? 'account #' . $r['account_id'] : '—'))
        . ($r['holder'] ? ' · ' . $r['holder'] : '') . ' · invoice ' . ($r['on_invoice'] ? 'yes' : 'no') . ', SMS ' . ($r['on_sms'] ? 'yes' : 'no') . ($r['is_active'] ? '' : ' · hidden');
}

function pd_log(mysqli $conn, ?int $uid, string $action, ?string $before, ?string $after): void
{
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'INSERT INTO fa_payment_display_log (at, user_id, action, before_text, after_text) VALUES (?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sisss', $now, $uid, $action, $before, $after); mysqli_stmt_execute($s);
}