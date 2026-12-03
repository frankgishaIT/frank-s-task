<?php
/**
 * NEW FILE: includes/payroll_statutory.php — PAYE AND RSSB ON PAYSLIPS (Task 1.4).
 *
 * The amounts come only from the APPROVED rules of Tax Intelligence in force for the pay month (PAYE bands, pension,
 * maternity leave, occupational hazards, CBHI) — nothing is hard-coded here, so a new rate approved there is used from
 * its effective date and past payslips keep the amounts they were made with (a copy is stored on each payroll line).
 *
 * Employee deductions (PAYE, pension and maternity employee shares, CBHI) and employer contributions (pension and
 * maternity employer shares, occupational hazards) are kept apart. Employer contributions are a cost of RISE MOTIVE and
 * are never taken from the employee's pay.
 *
 * Whether the employee deductions are taken from the net salary is a payroll setting (Payroll → "Deduct PAYE and RSSB"),
 * OFF by default, so nobody's pay changes without a decision. While it is off, the payslip shows the amounts as
 * information ("not deducted on this payslip").
 */
require_once __DIR__ . '/tax_helpers.php';

const PS_LABELS = ['paye' => 'PAYE', 'pension_ee' => 'Pension (employee)', 'maternity_ee' => 'Maternity leave (employee)', 'cbhi_ee' => 'CBHI',
    'pension_er' => 'Pension (employer)', 'maternity_er' => 'Maternity leave (employer)', 'hazards_er' => 'Occupational hazards (employer)'];

function ps_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    foreach (['paye' => 'DECIMAL(14,2) NULL', 'rssb_employee' => 'DECIMAL(14,2) NULL', 'cbhi' => 'DECIMAL(14,2) NULL', 'rssb_employer' => 'DECIMAL(14,2) NULL',
        'statutory_detail' => 'TEXT NULL', 'statutory_deducted' => 'TINYINT(1) NOT NULL DEFAULT 0'] as $c => $def) {
        try { $has = (bool) @mysqli_query($conn, "SELECT `$c` FROM payroll LIMIT 0"); } catch (Throwable $e) { $has = false; }
        if (!$has) { try { mysqli_query($conn, "ALTER TABLE payroll ADD COLUMN `$c` $def"); } catch (Throwable $e) { error_log('ps_ensure payroll.' . $c . ': ' . $e->getMessage()); } }
    }
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM payroll_settings LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if (!$ok) {
        try { mysqli_query($conn, "CREATE TABLE IF NOT EXISTS payroll_settings (setting_key VARCHAR(60) NOT NULL, setting_value VARCHAR(255) NULL, updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (setting_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Throwable $e) { error_log('ps_ensure settings: ' . $e->getMessage()); }
    }
}

function ps_deduct_on(mysqli $conn): bool
{
    ps_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT setting_value FROM payroll_settings WHERE setting_key = 'deduct_statutory'"));
    return ($r['setting_value'] ?? '0') === '1';
}

function ps_set_deduct(mysqli $conn, bool $on, int $uid): void
{
    ps_ensure($conn);
    $v = $on ? '1' : '0'; $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "DELETE FROM payroll_settings WHERE setting_key = 'deduct_statutory'");
    $s = mysqli_prepare($conn, "INSERT INTO payroll_settings (setting_key, setting_value, updated_by, updated_at) VALUES ('deduct_statutory', ?, ?, ?)");
    mysqli_stmt_bind_param($s, 'sis', $v, $uid, $now); mysqli_stmt_execute($s);
    try { tax_log($conn, 'setting', 0, 'payroll_deduct', 'PAYE and RSSB ' . ($on ? 'ARE now deducted from net salaries (new and edited payroll lines)' : 'are no longer deducted from net salaries (shown as information)'), $uid); } catch (Throwable $e) { }
}

/**
 * Gross = basic + overtime + performance bonus + commission + other bonus − attendance deduction (as Tax Intelligence uses).
 * $netBefore = the net salary before statutory deductions. $month = 'Y-m' or a date.
 * Returns ['lines' => [component => [label, payer, base, amount, rule]], 'employee', 'employer', 'paye', 'rssb_employee', 'cbhi', 'rssb_employer', 'missing' => [..], 'deduct' => bool].
 */
function ps_compute(mysqli $conn, float $gross, float $netBefore, string $month, bool $deduct): array
{
    ps_ensure($conn);
    $date = date('Y-m-t', strtotime(strlen($month) === 7 ? $month . '-01' : $month));
    $rules = []; $missing = [];
    foreach (['PAYE', 'RSSB'] as $code) {
        $t = tax_type_by_code($conn, $code);
        if (!$t || in_array($t['status'], ['Not Applicable', 'Exempt'], true)) { continue; }
        $r = tax_rules_on($conn, (int) $t['id'], $date);
        if (!$r) { $missing[] = $t['name']; }
        foreach ($r as $comp => $rule) { $rules[$comp === 'main' ? strtolower($code) : $comp] = $rule; }
    }
    $lines = []; $ee = 0.0; $er = 0.0;
    // gross-based components first, then those on the net (CBHI is on the net after PAYE and the RSSB employee shares)
    foreach ($rules as $comp => $rule) {
        if ($rule['base'] === 'payroll_net') { continue; }
        $amt = round(tax_apply_rule($rule, $gross), 2);
        $lines[$comp] = [PS_LABELS[$comp] ?? $rule['name'], $rule['payer'], $gross, $amt, tax_rule_rate($rule)];
        if ($rule['payer'] === 'employer') { $er += $amt; } else { $ee += $amt; }
    }
    $netForCbhi = max(0, $gross - $ee);
    foreach ($rules as $comp => $rule) {
        if ($rule['base'] !== 'payroll_net') { continue; }
        $amt = round(tax_apply_rule($rule, $netForCbhi), 2);
        $lines[$comp] = [PS_LABELS[$comp] ?? $rule['name'], $rule['payer'], $netForCbhi, $amt, tax_rule_rate($rule)];
        if ($rule['payer'] === 'employer') { $er += $amt; } else { $ee += $amt; }
    }
    $lines = ps_order($lines);
    $pick = function (array $keys, string $payer = '') use ($lines) { $s = 0.0; foreach ($lines as $k => $l) { if (in_array($k, $keys, true) || ($payer && $l[1] === $payer && !in_array($k, ['paye', 'cbhi_ee'], true))) { $s += $l[3]; } } return round($s, 2); };
    return ['lines' => $lines, 'employee' => round($ee, 2), 'employer' => round($er, 2), 'paye' => $pick(['paye']), 'cbhi' => $pick(['cbhi_ee']),
        'rssb_employee' => round(array_sum(array_map(function ($k, $l) { return $l[1] === 'employee' && !in_array($k, ['paye', 'cbhi_ee'], true) ? $l[3] : 0; }, array_keys($lines), $lines)), 2),
        'rssb_employer' => round($er, 2), 'missing' => $missing, 'deduct' => $deduct && $lines, 'gross' => $gross, 'net_before' => $netBefore];
}

/** Employee shares first (PAYE, pension, maternity, CBHI), then employer contributions. */
function ps_order(array $lines): array
{
    $order = array_flip(array_keys(PS_LABELS));
    uksort($lines, function ($a, $b) use ($order) { return ($order[$a] ?? 99) <=> ($order[$b] ?? 99); });
    return $lines;
}

/** Gross of a payroll row (stored values). */
function ps_gross(array $p): float
{
    return round((float) $p['basic_salary'] + (float) ($p['overtime_pay'] ?? 0) + (float) ($p['performance_bonus'] ?? 0) + (float) ($p['sales_commission'] ?? 0) + (float) ($p['bonus'] ?? 0) - (float) ($p['attendance_deduction'] ?? 0), 2);
}

/** Stores the copy on the payroll line (inside the payroll transaction). */
function ps_store(mysqli $conn, int $payrollId, array $ps): void
{
    ps_ensure($conn);
    $detail = json_encode(['lines' => $ps['lines'], 'missing' => $ps['missing'], 'calculated_at' => date('Y-m-d H:i:s')]);
    $d = $ps['deduct'] ? 1 : 0;
    $s = mysqli_prepare($conn, 'UPDATE payroll SET paye = ?, rssb_employee = ?, cbhi = ?, rssb_employer = ?, statutory_detail = ?, statutory_deducted = ? WHERE id = ?');
    mysqli_stmt_bind_param($s, 'ddddsii', $ps['paye'], $ps['rssb_employee'], $ps['cbhi'], $ps['rssb_employer'], $detail, $d, $payrollId);
    mysqli_stmt_execute($s);
}

/** For the payslip: the stored copy, or (older payslips) a calculation now, marked as such. */
function ps_for_payslip(mysqli $conn, array $p): array
{
    ps_ensure($conn);
    if (!empty($p['statutory_detail'])) {
        $j = json_decode((string) $p['statutory_detail'], true) ?: [];
        $lines = ps_order($j['lines'] ?? []);
        $ee = 0.0; $er = 0.0; foreach ($lines as $l) { if ($l[1] === 'employer') { $er += $l[3]; } else { $ee += $l[3]; } }
        return ['lines' => $lines, 'employee' => $ee, 'employer' => $er, 'deduct' => (int) ($p['statutory_deducted'] ?? 0) === 1, 'missing' => $j['missing'] ?? [], 'stored' => true];
    }
    $ps = ps_compute($conn, ps_gross($p), (float) $p['net_salary'], (string) $p['pay_period'], false);
    return $ps + ['stored' => false];
}