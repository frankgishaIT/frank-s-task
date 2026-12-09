<?php
/**
 * NEW FILE: includes/tax_helpers.php — TAX INTELLIGENCE (Task 1.1, 1.2, 1.5).
 *
 *   Taxes        each tax RISE MOTIVE deals with (VAT, CIT, PAYE, WHT, RSSB, Trading Licence, Property Tax, others) has a
 *                status (Applicable, Registered, Not Registered, Not Applicable, Zero-Rated, Exempt, Threshold Monitoring,
 *                Future Tax), the reason for it, registration details and its filing calendar. The system adds what it
 *                observes in the records (turnover against the VAT threshold, employees paid, payments to service providers).
 *   Rules        rates and how they are calculated, by country, dated (effective from / to), with the legal reference and a
 *                supporting document. A rule is a Draft until approved; an approved rule is never edited: a change is a new
 *                version with its own start date, and the previous version ends the day before. History is kept, and each
 *                period is calculated with the rule in force on its dates. Rates live in the database, not in the code.
 *   Obligations  one per tax and period (month, quarter or year) for taxes that are Applicable or Registered, with its
 *                filing / payment deadline. Each carries the ESTIMATE the system calculates from MY MOTIVE's records and,
 *                separately, the amount OFFICIALLY ASSESSED (declared / assessed by RRA) once known. Payments, credits
 *                and what is still outstanding follow from the assessed amount when there is one, else from the estimate.
 *   Reserve      money set aside for taxes, against what the open obligations need.
 *   Reminders    before each deadline (14, 7, 3 and 1 day, the day itself, then overdue) to the people who handle taxes.
 *
 * The seeded Rwandan rules are a starting point taken from the laws in force as known in 2026. They are created as
 * "Pending Approval" with their legal reference: management must check them against RRA's current publications and
 * approve them before they are used. Estimates are planning figures, never a tax declaration.
 */

const TAX_STATUSES = [
    'Applicable' => 'RISE MOTIVE must pay or account for this tax',
    'Registered' => 'Registered with RRA for this tax (and may charge it where the law allows)',
    'Not Registered' => 'The tax would apply but RISE MOTIVE is not registered: it must not be charged',
    'Not Applicable' => 'The tax does not concern RISE MOTIVE\'s activities',
    'Zero-Rated' => 'Taxable at 0%',
    'Exempt' => 'Exempt by law',
    'Threshold Monitoring' => 'Not due yet; the system watches the threshold that would make it due',
    'Future Tax' => 'Announced or expected; not in force yet',
];
const TAX_PLANNED = ['Applicable', 'Registered'];            // statuses that create obligations
const TAX_RULE_STATUSES = ['Draft', 'Pending Approval', 'Approved', 'Rejected', 'Retired'];
const TAX_METHODS = ['percent' => 'Percentage of the base', 'inclusive' => 'Included in the price (rate / (100 + rate))', 'tiered' => 'Bands (progressive)', 'fixed' => 'Fixed amount per period'];
const TAX_BASES = [
    'sales' => 'Sales value (taxable supplies)', 'payroll_gross' => 'Gross salary per employee per month', 'payroll_net' => 'Net salary per employee per month',
    'service_payments' => 'Payments to service providers (RM Taskers)', 'profit' => 'Taxable profit (income − expenses)', 'fixed' => 'Fixed amount', 'manual' => 'Entered manually',
];
const TAX_TX_TYPES = ['sale' => 'Sales', 'purchase' => 'Purchases', 'payroll' => 'Payroll', 'payment' => 'Payments to providers', 'annual' => 'Annual return'];
const TAX_PAYERS = ['company' => 'RISE MOTIVE', 'customer' => 'Customer (collected by RISE MOTIVE)', 'employee' => 'Employee (deducted)', 'employer' => 'Employer contribution', 'provider' => 'Service provider (withheld)'];
const TAX_FREQ = ['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'annual' => 'Annual', 'none' => 'No periodic filing'];
const TAX_REMIND_DAYS = [14, 7, 3, 1, 0];

function tax_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM tax_reminders LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if (!$ok) {
        $q = [
            "CREATE TABLE IF NOT EXISTS tax_types (id INT(11) NOT NULL AUTO_INCREMENT, code VARCHAR(20) NOT NULL, name VARCHAR(120) NOT NULL, category VARCHAR(60) NOT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'Threshold Monitoring', status_reason TEXT NULL, registration_no VARCHAR(60) NULL, registered_on DATE NULL,
                threshold_amount DECIMAL(16,2) NULL, threshold_note VARCHAR(255) NULL, frequency VARCHAR(10) NOT NULL DEFAULT 'monthly', due_day TINYINT NOT NULL DEFAULT 15,
                due_offset_months TINYINT NOT NULL DEFAULT 1, notes TEXT NULL, sort_order INT NOT NULL DEFAULT 0, updated_by INT(11) NULL, updated_at DATETIME NULL,
                PRIMARY KEY (id), UNIQUE KEY code (code)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS tax_rules (id INT(11) NOT NULL AUTO_INCREMENT, tax_type_id INT(11) NOT NULL, name VARCHAR(120) NOT NULL, component VARCHAR(60) NOT NULL DEFAULT 'main',
                country VARCHAR(2) NOT NULL DEFAULT 'RW', jurisdiction VARCHAR(80) NOT NULL DEFAULT 'National (RRA)', payer VARCHAR(12) NOT NULL DEFAULT 'company',
                method VARCHAR(10) NOT NULL DEFAULT 'percent', rate DECIMAL(9,4) NULL, amount DECIMAL(16,2) NULL, tiers TEXT NULL, base VARCHAR(20) NOT NULL DEFAULT 'manual', base_note VARCHAR(255) NULL,
                effective_from DATE NOT NULL, effective_to DATE NULL, registration_required TINYINT(1) NOT NULL DEFAULT 0, tx_types VARCHAR(80) NOT NULL DEFAULT '',
                legal_reference VARCHAR(255) NULL, document VARCHAR(255) NULL, status VARCHAR(20) NOT NULL DEFAULT 'Draft', previous_id INT(11) NULL,
                created_by INT(11) NULL, created_at DATETIME NOT NULL, approved_by INT(11) NULL, approved_at DATETIME NULL, decision_note VARCHAR(500) NULL,
                PRIMARY KEY (id), KEY tax (tax_type_id, status, effective_from)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS tax_obligations (id INT(11) NOT NULL AUTO_INCREMENT, tax_type_id INT(11) NOT NULL, period_start DATE NOT NULL, period_end DATE NOT NULL, due_date DATE NOT NULL,
                estimated DECIMAL(16,2) NOT NULL DEFAULT 0, estimate_detail TEXT NULL, estimated_at DATETIME NULL,
                assessed DECIMAL(16,2) NULL, assessed_ref VARCHAR(80) NULL, assessed_on DATE NULL, assessed_by INT(11) NULL,
                filed_on DATE NULL, filed_by INT(11) NULL, notes VARCHAR(500) NULL,
                PRIMARY KEY (id), UNIQUE KEY tp (tax_type_id, period_start), KEY due (due_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS tax_payments (id INT(11) NOT NULL AUTO_INCREMENT, obligation_id INT(11) NOT NULL, amount DECIMAL(16,2) NOT NULL, paid_on DATE NOT NULL,
                method VARCHAR(40) NULL, external_ref VARCHAR(80) NULL, transaction_ref VARCHAR(48) NULL, recorded_by INT(11) NULL, created_at DATETIME NOT NULL,
                status VARCHAR(10) NOT NULL DEFAULT 'Recorded', void_reason VARCHAR(300) NULL, ref_no VARCHAR(48) NULL,
                PRIMARY KEY (id), KEY ob (obligation_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS tax_credits (id INT(11) NOT NULL AUTO_INCREMENT, tax_type_id INT(11) NOT NULL, obligation_id INT(11) NULL, amount DECIMAL(16,2) NOT NULL,
                credit_date DATE NOT NULL, reason VARCHAR(300) NOT NULL, recorded_by INT(11) NULL, created_at DATETIME NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'Active',
                PRIMARY KEY (id), KEY tax (tax_type_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS tax_reserve (id INT(11) NOT NULL AUTO_INCREMENT, tax_type_id INT(11) NULL, amount DECIMAL(16,2) NOT NULL, moved_on DATE NOT NULL,
                note VARCHAR(300) NOT NULL, recorded_by INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS tax_log (id INT(11) NOT NULL AUTO_INCREMENT, entity VARCHAR(20) NOT NULL, entity_id INT(11) NOT NULL, action VARCHAR(40) NOT NULL, details TEXT NULL,
                user_id INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY ent (entity, entity_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS tax_reminders (obligation_id INT(11) NOT NULL, kind VARCHAR(12) NOT NULL, sent_at DATETIME NOT NULL, PRIMARY KEY (obligation_id, kind)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($q as $sql) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('tax_ensure: ' . $e->getMessage()); } }
    }
    if ((int) (mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM tax_types'))[0] ?? 0) === 0) { tax_seed($conn); }
    elseif ((int) (mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM tax_rules'))[0] ?? 0) === 0 && !(int) (mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM tax_log WHERE entity = 'seed'"))[0] ?? 0)) { tax_seed($conn, true); }
}

function tax_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function tax_now(): string { return date('Y-m-d H:i:s'); }
function tax_rows(mysqli $conn, string $sql, string $types = '', array $p = []): array
{
    $s = mysqli_prepare($conn, $sql);
    if ($types !== '') { mysqli_stmt_bind_param($s, $types, ...$p); }
    mysqli_stmt_execute($s);
    return mysqli_fetch_all(mysqli_stmt_get_result($s), MYSQLI_ASSOC);
}
function tax_one(mysqli $conn, string $sql, string $types = '', array $p = []): ?array { $r = tax_rows($conn, $sql, $types, $p); return $r[0] ?? null; }
function tax_log(mysqli $conn, string $entity, int $id, string $action, string $details, ?int $uid): void
{
    $now = tax_now();
    $s = mysqli_prepare($conn, 'INSERT INTO tax_log (entity, entity_id, action, details, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sissis', $entity, $id, $action, $details, $uid, $now); mysqli_stmt_execute($s);
}

/** Rwandan starting point (to be checked and approved by management). */
function tax_seed(mysqli $conn, bool $rulesOnly = false): void
{
    $now = tax_now();
    mysqli_query($conn, "INSERT INTO tax_log (entity, entity_id, action, details, created_at) VALUES ('seed', 0, 'seeded', 'Starting Rwandan taxes and rules loaded', '$now')");
    $types = [
        // code, name, category, status, reason, threshold, threshold note, frequency, due day, offset months
        ['VAT', 'Value Added Tax (VAT)', 'Indirect tax', 'Threshold Monitoring', 'VAT registration is required once turnover passes RWF 20,000,000 in 12 months or RWF 5,000,000 in a quarter. Until RISE MOTIVE is registered, VAT must not be charged on invoices. Change the status to Registered (with the TIN / VAT certificate date) when registered.', 20000000, 'Turnover of the last 12 months (or RWF 5,000,000 in a quarter)', 'monthly', 15, 1],
        ['CIT', 'Corporate Income Tax (CIT)', 'Direct tax', 'Applicable', 'RISE MOTIVE Ltd is a company resident in Rwanda: its taxable profit is subject to corporate income tax (annual return by 31 March; quarterly prepayments).', null, null, 'annual', 31, 3],
        ['PAYE', 'Pay As You Earn (PAYE)', 'Employment tax', 'Applicable', 'RISE MOTIVE pays salaries: PAYE is deducted from employees\' pay and declared and paid monthly.', null, null, 'monthly', 15, 1],
        ['RSSB', 'RSSB social security contributions', 'Social security', 'Applicable', 'Employers must declare and pay pension, maternity leave and occupational hazards contributions for their employees, and the CBHI contribution.', null, null, 'monthly', 15, 1],
        ['WHT', 'Withholding Tax (WHT)', 'Withholding', 'Applicable', 'Withholding tax applies to certain payments RISE MOTIVE makes (for example services from persons not registered or without a quitus fiscal). Confirm which payments to RM Taskers and suppliers it covers.', null, null, 'monthly', 15, 1],
        ['TLT', 'Trading Licence Tax (Patente)', 'Local government tax', 'Applicable', 'Paid each year to the district for carrying out a business activity; the amount depends on the turnover band.', null, null, 'annual', 31, -11],
        ['PROP', 'Property Tax (Fixed Asset Tax)', 'Local government tax', 'Not Applicable', 'Applies to owners of land and buildings. Change to Applicable if RISE MOTIVE owns immovable property.', null, null, 'annual', 31, 0],
    ];
    $s = mysqli_prepare($conn, 'INSERT INTO tax_types (code, name, category, status, status_reason, threshold_amount, threshold_note, frequency, due_day, due_offset_months, sort_order, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($rulesOnly ? [] : $types as $i => $t) {
        [$c, $n, $cat, $st, $why, $th, $thn, $fr, $dd, $off] = $t; $o = $i + 1;
        mysqli_stmt_bind_param($s, 'sssssdssiiis', $c, $n, $cat, $st, $why, $th, $thn, $fr, $dd, $off, $o, $now); mysqli_stmt_execute($s);
    }
    $id = function ($code) use ($conn) { return (int) mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM tax_types WHERE code = '$code'"))[0]; };
    $paye = json_encode([[0, 60000, 0], [60000, 100000, 10], [100000, 200000, 20], [200000, null, 30]]);
    $rules = [
        // tax, name, component, payer, method, rate, amount, tiers, base, base note, from, to, reg required, tx types, legal reference
        ['VAT', 'VAT standard rate', 'main', 'customer', 'percent', 18, null, null, 'sales', 'Value of taxable supplies (excluding VAT)', '2012-01-01', null, 1, 'sale,purchase', 'Law n° 049/2012 of 14/01/2013 establishing VAT, as amended'],
        ['CIT', 'Corporate income tax rate', 'main', 'company', 'percent', 28, null, null, 'profit', 'Taxable profit of the year', '2023-01-01', null, 0, 'annual', 'Law n° 027/2022 of 20/10/2022 on income tax (rate 28%)'],
        ['PAYE', 'PAYE monthly bands', 'main', 'employee', 'tiered', null, null, $paye, 'payroll_gross', 'Monthly taxable employment income: 0–60,000: 0% · 60,001–100,000: 10% · 100,001–200,000: 20% · above 200,000: 30%', '2023-01-01', null, 0, 'payroll', 'Law n° 027/2022 of 20/10/2022 on income tax, art. 57'],
        ['RSSB', 'Pension — employee', 'pension_ee', 'employee', 'percent', 3, null, null, 'payroll_gross', 'Gross salary', '2010-01-01', '2024-12-31', 0, 'payroll', 'Pension scheme contribution rates (RSSB) before 2025'],
        ['RSSB', 'Pension — employer', 'pension_er', 'employer', 'percent', 3, null, null, 'payroll_gross', 'Gross salary', '2010-01-01', '2024-12-31', 0, 'payroll', 'Pension scheme contribution rates (RSSB) before 2025'],
        ['RSSB', 'Pension — employee', 'pension_ee', 'employee', 'percent', 6, null, null, 'payroll_gross', 'Gross salary', '2025-01-01', null, 0, 'payroll', 'Presidential Order on pension contribution rates (12% from January 2025)'],
        ['RSSB', 'Pension — employer', 'pension_er', 'employer', 'percent', 6, null, null, 'payroll_gross', 'Gross salary', '2025-01-01', null, 0, 'payroll', 'Presidential Order on pension contribution rates (12% from January 2025)'],
        ['RSSB', 'Maternity leave — employee', 'maternity_ee', 'employee', 'percent', 0.3, null, null, 'payroll_gross', 'Gross salary', '2016-07-01', null, 0, 'payroll', 'Law n° 003/2016 on maternity leave benefits scheme'],
        ['RSSB', 'Maternity leave — employer', 'maternity_er', 'employer', 'percent', 0.3, null, null, 'payroll_gross', 'Gross salary', '2016-07-01', null, 0, 'payroll', 'Law n° 003/2016 on maternity leave benefits scheme'],
        ['RSSB', 'Occupational hazards — employer', 'hazards_er', 'employer', 'percent', 2, null, null, 'payroll_gross', 'Gross salary', '2010-01-01', null, 0, 'payroll', 'Occupational hazards scheme (RSSB)'],
        ['RSSB', 'Community-based health insurance (CBHI)', 'cbhi_ee', 'employee', 'percent', 0.5, null, null, 'payroll_net', 'Net salary', '2020-07-01', null, 0, 'payroll', 'Presidential Order n° 034/01 of 2020 (CBHI 0.5% of net salary)'],
        ['WHT', 'Withholding tax on services', 'main', 'provider', 'percent', 15, null, null, 'service_payments', 'Amount paid for the service (where withholding applies)', '2019-01-01', null, 0, 'payment', 'Law on income tax: withholding tax of 15% on certain payments'],
        ['TLT', 'Trading licence (annual)', 'main', 'company', 'fixed', null, 60000, null, 'fixed', 'Amount by turnover band and district: enter the amount on RISE MOTIVE\'s assessment notice', '2019-01-01', null, 0, 'annual', 'Law n° 075/2018 on sources of revenue of decentralised entities'],
    ];
    $s = mysqli_prepare($conn, "INSERT INTO tax_rules (tax_type_id, name, component, payer, method, rate, amount, tiers, base, base_note, effective_from, effective_to, registration_required, tx_types, legal_reference, status, created_at, decision_note)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending Approval', ?, 'Starting point loaded by MY MOTIVE: check against current RRA publications before approving.')");
    foreach ($rules as $r) {
        [$code, $n, $comp, $payer, $m, $rate, $amt, $tiers, $base, $bn, $from, $to, $reg, $tx, $legal] = $r; $tid = $id($code);
        mysqli_stmt_bind_param($s, 'issssddsssssisss', $tid, $n, $comp, $payer, $m, $rate, $amt, $tiers, $base, $bn, $from, $to, $reg, $tx, $legal, $now); mysqli_stmt_execute($s);
    }
}

/* ------------------------------------------------------------------ types and rules */

function tax_types(mysqli $conn): array { tax_ensure($conn); return tax_rows($conn, 'SELECT * FROM tax_types ORDER BY sort_order, name'); }
function tax_type(mysqli $conn, int $id): ?array { tax_ensure($conn); return tax_one($conn, 'SELECT * FROM tax_types WHERE id = ?', 'i', [$id]); }
function tax_type_by_code(mysqli $conn, string $code): ?array { tax_ensure($conn); return tax_one($conn, 'SELECT * FROM tax_types WHERE code = ?', 's', [$code]); }

/** Approved rules of a tax in force on a date (one per component). */
function tax_rules_on(mysqli $conn, int $taxId, string $date): array
{
    $rows = tax_rows($conn, "SELECT * FROM tax_rules WHERE tax_type_id = ? AND status = 'Approved' AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?) ORDER BY component, effective_from DESC", 'iss', [$taxId, $date, $date]);
    $out = [];
    foreach ($rows as $r) { if (!isset($out[$r['component']])) { $out[$r['component']] = $r; } }
    return $out;
}

/** Tax on an amount with one rule. */
function tax_apply_rule(array $rule, float $base): float
{
    switch ($rule['method']) {
        case 'percent': return round($base * (float) $rule['rate'] / 100, 2);
        case 'inclusive': return round($base * (float) $rule['rate'] / (100 + (float) $rule['rate']), 2);
        case 'fixed': return round((float) $rule['amount'], 2);
        case 'tiered':
            $tax = 0.0;
            foreach (json_decode((string) $rule['tiers'], true) ?: [] as [$lo, $hi, $pct]) {
                if ($base <= $lo) { break; }
                $part = ($hi === null ? $base : min($base, (float) $hi)) - (float) $lo;
                $tax += max(0, $part) * (float) $pct / 100;
            }
            return round($tax, 2);
    }
    return 0.0;
}

/** Text of a rule's rate: "18%", "RWF 60,000", "0% / 10% / 20% / 30%". */
function tax_rule_rate(array $r): string
{
    if ($r['method'] === 'fixed') { return 'RWF ' . number_format((float) $r['amount'], 0); }
    if ($r['method'] === 'tiered') {
        return implode(' · ', array_map(function ($t) { return number_format((float) $t[0], 0) . ($t[1] === null ? '+' : '–' . number_format((float) $t[1], 0)) . ': ' . rtrim(rtrim(number_format((float) $t[2], 2), '0'), '.') . '%'; }, json_decode((string) $r['tiers'], true) ?: []));
    }
    return rtrim(rtrim(number_format((float) $r['rate'], 4), '0'), '.') . '%' . ($r['method'] === 'inclusive' ? ' (inclusive)' : '');
}

/** May RISE MOTIVE charge this tax to customers on this date? Only when registered and an approved rule is in force (Task 1.3). */
function tax_may_charge(mysqli $conn, string $code, string $date): array
{
    $t = tax_type_by_code($conn, $code);
    if (!$t) { return [false, 'This tax is not set up.', null]; }
    if ($t['status'] !== 'Registered') { return [false, $t['name'] . ' is "' . $t['status'] . '": RISE MOTIVE must not charge it.', null]; }
    $rules = tax_rules_on($conn, (int) $t['id'], $date);
    $r = $rules['main'] ?? null;
    if (!$r) { return [false, 'No approved ' . $t['name'] . ' rule is in force on ' . date('d M Y', strtotime($date)) . '.', null]; }
    return [true, '', $r];
}

/* ------------------------------------------------------------------ what the records show (1.1: why a tax applies) */

function tax_observations(mysqli $conn, array $t): array
{
    $o = [];
    $y = date('Y-m-d', strtotime('-12 months')); $q = date('Y-m-d', strtotime('-3 months'));
    $sum = function ($sql, $types = '', $p = []) use ($conn) { $r = tax_one($conn, $sql, $types, $p); return (float) ($r ? array_values($r)[0] : 0); };
    switch ($t['code']) {
        case 'VAT':
            $t12 = $sum("SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE status IN ('Paid', 'Partially Paid', 'Credit') AND sale_date >= ?", 's', [$y]);
            $t3 = $sum("SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE status IN ('Paid', 'Partially Paid', 'Credit') AND sale_date >= ?", 's', [$q]);
            $th = (float) ($t['threshold_amount'] ?: 20000000);
            $o[] = 'Sales of the last 12 months: RWF ' . number_format($t12, 0) . ' (' . round(100 * $t12 / max(1, $th)) . '% of the RWF ' . number_format($th, 0) . ' threshold); last 3 months: RWF ' . number_format($t3, 0) . ' (quarterly threshold RWF 5,000,000).';
            if (($t12 >= $th || $t3 >= 5000000) && !in_array($t['status'], ['Registered', 'Exempt', 'Zero-Rated'], true)) { $o[] = '<strong>The turnover has reached the VAT registration threshold: registration with RRA is required.</strong>'; }
            if ($t['status'] !== 'Registered') { $o[] = 'VAT is not charged on invoices while the status is not "Registered".'; }
            break;
        case 'PAYE': case 'RSSB':
            $r = tax_one($conn, "SELECT COUNT(DISTINCT user_id) n, MAX(pay_period) last FROM payroll WHERE pay_period >= ?", 's', [$y]);
            $o[] = (int) ($r['n'] ?? 0) . ' employee(s) paid in the last 12 months' . (!empty($r['last']) ? '; last payroll ' . date('F Y', strtotime($r['last'])) : '') . '.';
            break;
        case 'WHT':
            try { $p12 = $sum("SELECT COALESCE(SUM(amount), 0) FROM dl_payments WHERE status <> 'Void' AND paid_on >= ?", 's', [$y]); $o[] = 'Payments to RM Taskers in the last 12 months: RWF ' . number_format($p12, 0) . '.'; } catch (Throwable $e) { }
            break;
        case 'CIT':
            $inc = $sum("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE transaction_type = 'Income' AND status = 'approved' AND transaction_date >= ?", 's', [date('Y') . '-01-01']);
            $exp = $sum("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE transaction_type = 'Expense' AND status = 'approved' AND transaction_date >= ?", 's', [date('Y') . '-01-01']);
            $o[] = 'This year so far: income RWF ' . number_format($inc, 0) . ', expenses RWF ' . number_format($exp, 0) . ', result RWF ' . number_format($inc - $exp, 0) . ' (before tax adjustments).';
            break;
    }
    $rules = tax_rules_on($conn, (int) $t['id'], date('Y-m-d'));
    if (!$rules) { $pend = (int) (tax_one($conn, "SELECT COUNT(*) n FROM tax_rules WHERE tax_type_id = ? AND status = 'Pending Approval'", 'i', [(int) $t['id']])['n'] ?? 0); $o[] = 'No approved rule is in force today' . ($pend ? ' (' . $pend . ' waiting for approval)' : '') . ': nothing is calculated until one is approved.'; }
    return $o;
}

/* ------------------------------------------------------------------ obligations */

/** Periods [start, end] of a tax between two dates. */
function tax_periods(string $freq, string $from, string $to): array
{
    $out = [];
    if ($freq === 'none') { return $out; }
    $step = ['monthly' => 1, 'quarterly' => 3, 'annual' => 12][$freq] ?? 1;
    $d = new DateTime(date('Y-m-01', strtotime($from)));
    if ($step === 3) { $m = (int) $d->format('n'); $d->setDate((int) $d->format('Y'), $m - (($m - 1) % 3), 1); }
    if ($step === 12) { $d->setDate((int) $d->format('Y'), 1, 1); }
    while ($d->format('Y-m-d') <= $to) {
        $s = $d->format('Y-m-d'); $e = (clone $d)->modify('+' . $step . ' months')->modify('-1 day')->format('Y-m-d');
        $out[] = [$s, $e]; $d->modify('+' . $step . ' months');
    }
    return $out;
}

/** Deadline of a period: day N of the month that is X months after the period's last month (day clamped to the month). */
function tax_due(array $t, string $periodEnd): string
{
    $d = new DateTime(date('Y-m-01', strtotime($periodEnd)));
    $d->modify(((int) $t['due_offset_months'] >= 0 ? '+' : '') . (int) $t['due_offset_months'] . ' months');
    $day = min((int) $t['due_day'], (int) $d->format('t'));
    return $d->format('Y-m-') . str_pad((string) $day, 2, '0', STR_PAD_LEFT);
}

/** Creates the missing obligations (from January of this year — or of the year the tax was registered — to today + 3 months). Earlier periods can be added by choosing an earlier year on the Obligations page. */
function tax_generate(mysqli $conn, ?string $from = null, ?string $to = null): int
{
    $n = 0;
    $from = $from ?: date('Y') . '-01-01'; $to = $to ?: date('Y-m-d', strtotime('+3 months'));
    foreach (tax_types($conn) as $t) {
        if (!in_array($t['status'], TAX_PLANNED, true)) { continue; }
        foreach (tax_periods($t['frequency'], $from, $to) as [$s, $e]) {
            if ($t['registered_on'] && $e < $t['registered_on'] && $t['status'] === 'Registered') { continue; }
            $due = tax_due($t, $e); $tid = (int) $t['id'];
            $st = mysqli_prepare($conn, 'INSERT IGNORE INTO tax_obligations (tax_type_id, period_start, period_end, due_date) VALUES (?, ?, ?, ?)');
            mysqli_stmt_bind_param($st, 'isss', $tid, $s, $e, $due); mysqli_stmt_execute($st);
            $n += mysqli_stmt_affected_rows($st) > 0 ? 1 : 0;
        }
    }
    return $n;
}

/** The system's estimate for a tax over a period: [amount, lines of how it was calculated]. */
function tax_estimate(mysqli $conn, array $t, string $s, string $e): array
{
    $rules = tax_rules_on($conn, (int) $t['id'], $e);
    if (!$rules) { return [0.0, ['No approved rule in force on ' . date('d M Y', strtotime($e)) . '.']]; }
    $total = 0.0; $lines = [];
    $payroll = null;
    $payrollRows = function () use ($conn, $s, $e, &$payroll) {
        if ($payroll === null) {
            $payroll = tax_rows($conn, 'SELECT user_id, pay_period, basic_salary + COALESCE(overtime_pay, 0) + COALESCE(performance_bonus, 0) + COALESCE(sales_commission, 0) + COALESCE(bonus, 0) - COALESCE(attendance_deduction, 0) AS gross, net_salary
                FROM payroll WHERE pay_period BETWEEN ? AND ?', 'ss', [$s, $e]);
        }
        return $payroll;
    };
    foreach ($rules as $comp => $r) {
        $amt = 0.0; $what = '';
        switch ($r['base']) {
            case 'sales':
                $recorded = null; // VAT recorded on each sale (Task 1.3) is used when there is any
                try { if (@mysqli_query($conn, 'SELECT vat_amount FROM sales LIMIT 0')) { $recorded = tax_one($conn, "SELECT COALESCE(SUM(vat_amount), 0) v, COUNT(*) n FROM sales WHERE status IN ('Paid', 'Partially Paid', 'Credit') AND sale_date BETWEEN ? AND ? AND vat_amount IS NOT NULL", 'ss', [$s, $e]); } } catch (Throwable $x) { $recorded = null; }
                $sales = (float) (tax_one($conn, "SELECT COALESCE(SUM(total_amount), 0) v FROM sales WHERE status IN ('Paid', 'Partially Paid', 'Credit') AND sale_date BETWEEN ? AND ?", 'ss', [$s, $e])['v'] ?? 0);
                if ($recorded && (int) $recorded['n'] > 0) { $amt = (float) $recorded['v']; $what = 'VAT recorded on ' . (int) $recorded['n'] . ' sale(s)'; }
                else { $amt = round($sales * (float) $r['rate'] / (100 + (float) $r['rate']), 2); $what = 'sales RWF ' . number_format($sales, 0) . ' treated as VAT-inclusive at ' . tax_rule_rate($r); }
                break;
            case 'payroll_gross': case 'payroll_net':
                $n = 0; $base = 0.0;
                foreach ($payrollRows() as $p) { $b = (float) ($r['base'] === 'payroll_net' ? $p['net_salary'] : $p['gross']); $base += $b; $amt += tax_apply_rule($r, $b); $n++; }
                $what = $n . ' payslip(s), ' . ($r['base'] === 'payroll_net' ? 'net' : 'gross') . ' RWF ' . number_format($base, 0) . ' × ' . tax_rule_rate($r);
                break;
            case 'service_payments':
                $paid = 0.0;
                try { $paid = (float) (tax_one($conn, "SELECT COALESCE(SUM(amount), 0) v FROM dl_payments WHERE status <> 'Void' AND paid_on BETWEEN ? AND ?", 'ss', [$s, $e])['v'] ?? 0); } catch (Throwable $x) { }
                $amt = tax_apply_rule($r, $paid); $what = 'payments to RM Taskers RWF ' . number_format($paid, 0) . ' × ' . tax_rule_rate($r) . ' (only where withholding applies)';
                break;
            case 'profit':
                $inc = (float) (tax_one($conn, "SELECT COALESCE(SUM(amount), 0) v FROM transactions WHERE transaction_type = 'Income' AND status = 'approved' AND transaction_date BETWEEN ? AND ?", 'ss', [$s, $e])['v'] ?? 0);
                $exp = (float) (tax_one($conn, "SELECT COALESCE(SUM(amount), 0) v FROM transactions WHERE transaction_type = 'Expense' AND status = 'approved' AND transaction_date BETWEEN ? AND ?", 'ss', [$s, $e])['v'] ?? 0);
                $amt = max(0, tax_apply_rule($r, $inc - $exp)); $what = 'income RWF ' . number_format($inc, 0) . ' − expenses RWF ' . number_format($exp, 0) . ' × ' . tax_rule_rate($r) . ' (before tax adjustments)';
                break;
            case 'fixed':
                $amt = tax_apply_rule($r, 0); $what = 'fixed amount';
                break;
            default:
                $what = 'entered manually (no automatic base)';
        }
        $total += $amt;
        $lines[] = $r['name'] . ': RWF ' . number_format($amt, 0) . ' — ' . $what;
    }
    return [round($total, 2), $lines];
}

/** Refreshes the estimates of obligations not yet filed. */
function tax_refresh(mysqli $conn): void
{
    $now = tax_now();
    foreach (tax_rows($conn, 'SELECT o.*, t.code, t.name FROM tax_obligations o JOIN tax_types t ON t.id = o.tax_type_id WHERE o.filed_on IS NULL AND o.period_start <= CURDATE()') as $o) {
        $t = tax_type($conn, (int) $o['tax_type_id']);
        [$amt, $lines] = tax_estimate($conn, $t, $o['period_start'], min($o['period_end'], date('Y-m-d')));
        if ($o['period_end'] > date('Y-m-d')) { $lines[] = 'Period not finished: figure so far.'; }
        $d = implode("\n", $lines); $oid = (int) $o['id'];
        $s = mysqli_prepare($conn, 'UPDATE tax_obligations SET estimated = ?, estimate_detail = ?, estimated_at = ? WHERE id = ?');
        mysqli_stmt_bind_param($s, 'dssi', $amt, $d, $now, $oid); mysqli_stmt_execute($s);
    }
}

/** Figures of an obligation: liability (assessed, else estimate), paid, credits, outstanding, state. */
function tax_figures(mysqli $conn, array $o): array
{
    $paid = (float) (tax_one($conn, "SELECT COALESCE(SUM(amount), 0) v FROM tax_payments WHERE obligation_id = ? AND status = 'Recorded'", 'i', [(int) $o['id']])['v'] ?? 0);
    $cred = (float) (tax_one($conn, "SELECT COALESCE(SUM(amount), 0) v FROM tax_credits WHERE obligation_id = ? AND status = 'Active'", 'i', [(int) $o['id']])['v'] ?? 0);
    $isAssessed = $o['assessed'] !== null;
    $liab = $isAssessed ? (float) $o['assessed'] : (float) $o['estimated'];
    $out = max(0, round($liab - $paid - $cred, 2));
    $today = date('Y-m-d');
    if ($liab > 0 && $out <= 0.004) { $state = 'Paid'; }
    elseif ($liab <= 0.004 && $o['period_end'] < $today && $o['filed_on']) { $state = 'Nil (filed)'; }
    elseif ($o['due_date'] < $today && $out > 0) { $state = 'Overdue'; }
    elseif ($o['period_end'] >= $today) { $state = 'Current period'; }
    elseif ($o['filed_on']) { $state = 'Filed, unpaid'; }
    else { $state = 'To file'; }
    return ['liability' => $liab, 'assessed' => $isAssessed, 'paid' => $paid, 'credits' => $cred, 'outstanding' => $out, 'state' => $state, 'days' => (int) floor((strtotime($o['due_date']) - strtotime($today)) / 86400)];
}

/** Money set aside for taxes, and what open obligations need. */
function tax_reserve_status(mysqli $conn): array
{
    $held = (float) (tax_one($conn, 'SELECT COALESCE(SUM(amount), 0) v FROM tax_reserve')['v'] ?? 0);
    $need = 0.0; $next90 = 0.0;
    foreach (tax_rows($conn, 'SELECT * FROM tax_obligations WHERE period_start <= CURDATE()') as $o) {
        $f = tax_figures($conn, $o);
        $need += $f['outstanding'];
        if ($f['days'] <= 90) { $next90 += $f['outstanding']; }
    }
    return ['held' => round($held, 2), 'need' => round($need, 2), 'next90' => round($next90, 2), 'gap' => round(max(0, $need - $held), 2)];
}

/* ------------------------------------------------------------------ the routine: obligations, estimates, reminders */

/** Who handles taxes: users holding tax.payments or tax.manage (Admins when nobody does). */
function tax_handlers(mysqli $conn): array
{
    $ids = [];
    try {
        foreach (tax_rows($conn, "SELECT DISTINCT ur.user_id FROM acl_user_roles ur JOIN acl_role_permissions rp ON rp.role_id = ur.role_id JOIN users u ON u.id = ur.user_id WHERE u.is_active = 1 AND rp.permission IN ('tax.payments', 'tax.manage')") as $r) { $ids[] = (int) $r['user_id']; }
    } catch (Throwable $e) { }
    if (!$ids) { foreach (tax_rows($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Admin'") as $r) { $ids[] = (int) $r['id']; } }
    return array_values(array_unique($ids));
}

/** Runs at most every 30 minutes (Dashboard and Tax pages). */
function tax_sweep(mysqli $conn, bool $force = false): void
{
    tax_ensure($conn);
    $flag = sys_get_temp_dir() . '/rm_tax_sweep_' . md5(__DIR__);
    if (!$force && is_file($flag) && filemtime($flag) > time() - 1800) { return; }
    @touch($flag);
    tax_generate($conn);
    tax_refresh($conn);
    require_once __DIR__ . '/notification_helper.php';
    $handlers = tax_handlers($conn);
    $today = date('Y-m-d'); $now = tax_now();
    foreach (tax_rows($conn, 'SELECT o.*, t.name FROM tax_obligations o JOIN tax_types t ON t.id = o.tax_type_id WHERE o.due_date BETWEEN ? AND ?', 'ss', [date('Y-m-d', strtotime('-60 days')), date('Y-m-d', strtotime('+14 days'))]) as $o) {
        $f = tax_figures($conn, $o);
        if ($f['outstanding'] <= 0.004 && $o['filed_on']) { continue; }
        $days = $f['days'];
        $kind = null;
        if ($days < 0) { $kind = 'overdue'; }
        else { foreach (TAX_REMIND_DAYS as $d) { if ($days <= $d) { $kind = 'd' . $d; } } }
        if ($kind === null) { continue; }
        $s = mysqli_prepare($conn, 'INSERT IGNORE INTO tax_reminders (obligation_id, kind, sent_at) VALUES (?, ?, ?)');
        $oid = (int) $o['id']; mysqli_stmt_bind_param($s, 'iss', $oid, $kind, $now); mysqli_stmt_execute($s);
        if (mysqli_stmt_affected_rows($s) < 1) { continue; }
        $per = date('M Y', strtotime($o['period_start'])) . ($o['period_start'] !== date('Y-m-01', strtotime($o['period_end'])) ? ' – ' . date('M Y', strtotime($o['period_end'])) : '');
        $msg = $o['name'] . ' for ' . $per . ($days < 0 ? ' was due on ' : ' is due on ') . date('d M Y', strtotime($o['due_date'])) . ($days > 0 ? ' (in ' . $days . ' day' . ($days === 1 ? '' : 's') . ')' : ($days === 0 ? ' (today)' : ''))
            . '. ' . ($f['assessed'] ? 'Assessed' : 'Estimated') . ' RWF ' . number_format($f['liability'], 0) . ', outstanding RWF ' . number_format($f['outstanding'], 0) . ($o['filed_on'] ? '.' : '; not filed yet.');
        foreach ($handlers as $u) { try { notifyUser($conn, $u, $days < 0 ? 'Tax overdue' : 'Tax deadline', $msg); } catch (Throwable $e) { error_log('tax reminder: ' . $e->getMessage()); } }
    }
}