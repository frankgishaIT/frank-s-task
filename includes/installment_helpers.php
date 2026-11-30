<?php
/**
 * NEW FILE: includes/installment_helpers.php — INSTALLMENT PAYMENT AGREEMENTS on sales.
 *
 * A sale paid in installments keeps its normal sales row (total, amount_paid = principal paid, charges_accrued /
 * charges_paid = overdue charges), so receivables, income, the Balance Sheet, statements and the portal stay
 * correct with no change. The schedule adds one row per installment: due date, percentage, amount, principal paid,
 * its OWN overdue charges, and status.
 *
 * Penalty (existing policy preserved: CREDIT_CHARGE_DAILY_RATE, 1% per day, compounding): applied to EACH installment
 * separately, only after ITS own due date, on what is still owed on THAT installment (its unpaid amount + its unpaid
 * charges). An installment that is not yet due never attracts a charge. Each charge day is numbered per installment
 * (credit_ledger.charge_day_no = installment no. × 100000 + day) so the database refuses charging the same day twice.
 *
 * Payments are allocated to the OLDEST open installment first: its charges, then its amount, then the next one.
 */
require_once __DIR__ . '/credit_charge_helpers.php';

const INST_FREQUENCIES = ['Weekly', 'Monthly', 'Annually', 'Custom'];
const INST_DAY_BASE = 100000;
const INST_MAX = 60;

function inst_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS sale_installment_plans (
        sale_id INT(11) NOT NULL, frequency VARCHAR(10) NOT NULL, installments INT(11) NOT NULL, start_date DATE NOT NULL, notes VARCHAR(500) NULL,
        created_by INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (sale_id)) $T");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS sale_installments (
        id INT(11) NOT NULL AUTO_INCREMENT, sale_id INT(11) NOT NULL, inst_no INT(11) NOT NULL, due_date DATE NOT NULL, percent DECIMAL(7,4) NOT NULL, amount DECIMAL(15,2) NOT NULL,
        paid_principal DECIMAL(15,2) NOT NULL DEFAULT 0, charges_accrued DECIMAL(15,2) NOT NULL DEFAULT 0, charges_paid DECIMAL(15,2) NOT NULL DEFAULT 0, charge_days INT(11) NOT NULL DEFAULT 0,
        paid_at DATETIME NULL, PRIMARY KEY (id), UNIQUE KEY sale_no (sale_id, inst_no), KEY due (due_date)) $T");
}

function inst_has_plan(mysqli $conn, int $saleId): bool
{
    try { $r = mysqli_query($conn, 'SELECT 1 FROM sale_installment_plans WHERE sale_id = ' . $saleId); return $r && mysqli_fetch_row($r); }
    catch (Throwable $e) { return false; }
}

/** Due dates for a frequency (Custom: the caller's dates). */
function inst_due_dates(string $frequency, int $count, string $firstDue): array
{
    $out = []; $d = new DateTimeImmutable($firstDue);
    $step = ['Weekly' => '+1 week', 'Monthly' => '+1 month', 'Annually' => '+1 year'][$frequency] ?? '+1 month';
    for ($i = 0; $i < $count; $i++) {
        // Months: keep the day of the first due date (31 Jan → 28/29 Feb → 31 Mar), never drifting.
        if ($frequency === 'Monthly' && $i > 0) {
            $base = new DateTimeImmutable($firstDue);
            $m = $base->modify('first day of this month')->modify('+' . $i . ' month');
            $day = min((int) $base->format('d'), (int) $m->format('t'));
            $out[] = $m->format('Y-m-') . str_pad((string) $day, 2, '0', STR_PAD_LEFT);
            continue;
        }
        $out[] = $d->format('Y-m-d');
        $d = $d->modify($step);
    }
    return $out;
}

/**
 * Validates the schedule posted with a sale. Rows: [['due' => Y-m-d, 'amount' => float, 'percent' => float]...].
 * Amounts must add up exactly to the total; each percentage must match its amount; dates must increase.
 */
function inst_validate(array $rows, float $total, string $saleDate, float $paidNow, ?string $frequency): ?string
{
    $n = count($rows);
    if (!in_array($frequency, INST_FREQUENCIES, true)) { return 'Choose the payment frequency of the installments.'; }
    if ($n < 2 || $n > INST_MAX) { return 'An installment agreement has between 2 and ' . INST_MAX . ' installments.'; }
    if ($total <= 0) { return 'The total amount payable must be more than zero.'; }
    if ($paidNow >= $total - 0.009) { return 'Everything is paid now: choose "Full payment" instead of installments.'; }
    $sum = 0.0; $prev = null; $pctSum = 0.0;
    foreach ($rows as $i => $r) {
        $k = $i + 1;
        $d = DateTime::createFromFormat('Y-m-d', (string) $r['due']);
        if (!$d || $d->format('Y-m-d') !== $r['due']) { return 'Give the due date of installment ' . $k . '.'; }
        if ($r['due'] < $saleDate) { return 'Installment ' . $k . ' is due before the sale date.'; }
        if ($prev !== null && $r['due'] <= $prev) { return 'Each installment must be due after the previous one (installment ' . $k . ').'; }
        if ($r['amount'] <= 0) { return 'Installment ' . $k . ' must be more than zero.'; }
        if (abs($r['percent'] - $r['amount'] / $total * 100) > 0.05) { return 'Installment ' . $k . ': ' . $r['percent'] . '% of RWF ' . number_format($total, 2) . ' is not RWF ' . number_format($r['amount'], 2) . '.'; }
        $sum += $r['amount']; $pctSum += $r['percent']; $prev = $r['due'];
    }
    if (abs(round($sum, 2) - round($total, 2)) > 0.009) { return 'The installments add up to RWF ' . number_format($sum, 2) . ' but the total payable is RWF ' . number_format($total, 2) . '.'; }
    if (abs($pctSum - 100) > 0.1) { return 'The percentages add up to ' . round($pctSum, 2) . '%, not 100%.'; }
    return null;
}

/** Reads the posted schedule (from the New Sale form). */
function inst_rows_from_post(array $post): array
{
    $rows = [];
    foreach ((array) ($post['inst_due'] ?? []) as $i => $due) {
        $rows[] = ['due' => (string) $due, 'amount' => round((float) str_replace(',', '', (string) ($post['inst_amount'][$i] ?? 0)), 2), 'percent' => round((float) ($post['inst_pct'][$i] ?? 0), 4)];
    }
    return $rows;
}

/**
 * Records the agreement (inside the sale's transaction, after sales_finalize). Money paid at checkout goes to the
 * first installments. The sale's payment deadline becomes the last due date (loyalty points pending until then).
 */
function inst_create(mysqli $conn, int $saleId, string $frequency, array $rows, string $notes, ?int $userId): void
{
    inst_ensure($conn);
    $now = date('Y-m-d H:i:s'); $n = count($rows); $start = $rows[0]['due']; $nt = $notes !== '' ? $notes : null;
    $s = mysqli_prepare($conn, 'INSERT INTO sale_installment_plans (sale_id, frequency, installments, start_date, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'isissis', $saleId, $frequency, $n, $start, $nt, $userId, $now);
    mysqli_stmt_execute($s);
    $sale = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT amount_paid FROM sales WHERE id = ' . $saleId));
    $left = round((float) ($sale['amount_paid'] ?? 0), 2);
    foreach ($rows as $i => $r) {
        $no = $i + 1; $paid = round(min($left, $r['amount']), 2); $left = round($left - $paid, 2);
        $pa = $paid >= $r['amount'] - 0.009 ? $now : null;
        $q = mysqli_prepare($conn, 'INSERT INTO sale_installments (sale_id, inst_no, due_date, percent, amount, paid_principal, paid_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($q, 'iisddds', $saleId, $no, $r['due'], $r['percent'], $r['amount'], $paid, $pa);
        mysqli_stmt_execute($q);
    }
    $last = end($rows)['due'] . ' 23:59:59';
    $u = mysqli_prepare($conn, 'UPDATE sales SET payment_deadline = ? WHERE id = ?');
    mysqli_stmt_bind_param($u, 'si', $last, $saleId);
    mysqli_stmt_execute($u);
}

/** Schedule with each installment's status and balances. */
function inst_schedule(mysqli $conn, int $saleId): array
{
    try { $rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sale_installments WHERE sale_id = ' . $saleId . ' ORDER BY inst_no'), MYSQLI_ASSOC); }
    catch (Throwable $e) { return []; }
    $today = date('Y-m-d');
    foreach ($rows as &$r) {
        $r['principal_due'] = round((float) $r['amount'] - (float) $r['paid_principal'], 2);
        $r['charges_due'] = round((float) $r['charges_accrued'] - (float) $r['charges_paid'], 2);
        $r['outstanding'] = round($r['principal_due'] + $r['charges_due'], 2);
        $r['status'] = $r['outstanding'] <= 0.009 ? 'Paid' : ($r['due_date'] < $today ? 'Overdue' : ($r['due_date'] === $today ? 'Due today' : ((float) $r['paid_principal'] > 0.009 ? 'Partially paid' : 'Upcoming')));
        if ($r['status'] === 'Overdue' && (float) $r['paid_principal'] > 0.009) { $r['status'] = 'Overdue (partly paid)'; }
    }
    unset($r);
    return $rows;
}

function inst_plan(mysqli $conn, int $saleId): ?array
{
    try { return mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM sale_installment_plans WHERE sale_id = ' . $saleId)) ?: null; }
    catch (Throwable $e) { return null; }
}

/**
 * Overdue charges per installment (inside the caller's transaction, sale row locked). Same 1% daily compounding rule
 * as the rest of MY MOTIVE, applied to the installment alone, from the day after its own due date.
 */
function inst_accrue(mysqli $conn, array $sale, ?int $userId): float
{
    $saleId = (int) $sale['id'];
    $insts = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sale_installments WHERE sale_id = ' . $saleId . ' ORDER BY inst_no FOR UPDATE'), MYSQLI_ASSOC);
    $added = 0.0; $now = new DateTimeImmutable('now');
    foreach ($insts as $in) {
        $deadline = new DateTimeImmutable($in['due_date'] . ' 23:59:59');
        if ($now <= $deadline) { continue; }                       // not yet overdue: no charge, ever
        $due = (int) floor(($now->getTimestamp() - $deadline->getTimestamp()) / 86400);
        if (CREDIT_CHARGE_MAX_DAYS > 0) { $due = min($due, CREDIT_CHARGE_MAX_DAYS); }
        $acc = (float) $in['charges_accrued']; $start = (int) $in['charge_days']; $days = $start;
        for ($day = $start + 1; $day <= $due; $day++) {
            $owed = round((float) $in['amount'] - (float) $in['paid_principal'] + $acc - (float) $in['charges_paid'], 2);
            if ($owed <= 0.009) { break; }
            $charge = round($owed * CREDIT_CHARGE_DAILY_RATE, 2);
            $acc = round($acc + $charge, 2); $days = $day;
            $sale['charges_accrued'] = round((float) $sale['charges_accrued'] + $charge, 2);
            credit_ledger_add($conn, $sale, 'CHARGE', $charge, (int) $in['inst_no'] * INST_DAY_BASE + $day, $deadline->modify('+' . $day . ' days')->format('Y-m-d'), null,
                'Installment ' . $in['inst_no'] . ' (due ' . date('d M Y', strtotime($in['due_date'])) . '), day ' . $day . ': ' . (CREDIT_CHARGE_DAILY_RATE * 100) . '% of RWF ' . number_format($owed, 2), $userId);
            $added += $charge;
        }
        if ($days !== $start) {
            $u = mysqli_prepare($conn, 'UPDATE sale_installments SET charges_accrued = ?, charge_days = ? WHERE id = ?');
            $iid = (int) $in['id']; mysqli_stmt_bind_param($u, 'dii', $acc, $days, $iid); mysqli_stmt_execute($u);
        }
    }
    if ($added > 0) {
        $u = mysqli_prepare($conn, 'UPDATE sales SET charges_accrued = ? WHERE id = ?');
        $ca = (float) $sale['charges_accrued']; mysqli_stmt_bind_param($u, 'di', $ca, $saleId); mysqli_stmt_execute($u);
    }
    return round($added, 2);
}

/**
 * Splits a payment over the installments, oldest first (its charges, then its amount) and updates them.
 * Returns ['to_charges', 'to_principal', 'detail' => text]. Inside the caller's transaction.
 */
function inst_allocate(mysqli $conn, int $saleId, float $amount): array
{
    $insts = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sale_installments WHERE sale_id = ' . $saleId . ' ORDER BY inst_no FOR UPDATE'), MYSQLI_ASSOC);
    $left = round($amount, 2); $toC = 0.0; $toP = 0.0; $parts = []; $now = date('Y-m-d H:i:s');
    foreach ($insts as $in) {
        if ($left <= 0.009) { break; }
        $c = round(min($left, (float) $in['charges_accrued'] - (float) $in['charges_paid']), 2); $c = max(0, $c); $left = round($left - $c, 2);
        $p = round(min($left, (float) $in['amount'] - (float) $in['paid_principal']), 2); $p = max(0, $p); $left = round($left - $p, 2);
        if ($c + $p <= 0.009) { continue; }
        $cp = round((float) $in['charges_paid'] + $c, 2); $pp = round((float) $in['paid_principal'] + $p, 2);
        $paidAt = ($pp >= (float) $in['amount'] - 0.009 && $cp >= (float) $in['charges_accrued'] - 0.009) ? $now : null;
        $u = mysqli_prepare($conn, 'UPDATE sale_installments SET charges_paid = ?, paid_principal = ?, paid_at = COALESCE(paid_at, ?) WHERE id = ?');
        $iid = (int) $in['id']; mysqli_stmt_bind_param($u, 'ddsi', $cp, $pp, $paidAt, $iid); mysqli_stmt_execute($u);
        $toC += $c; $toP += $p;
        $parts[] = 'installment ' . $in['inst_no'] . ': ' . ($c > 0 ? 'charges RWF ' . number_format($c, 2) . ($p > 0 ? ' + ' : '') : '') . ($p > 0 ? 'amount RWF ' . number_format($p, 2) : '');
    }
    // Anything left (rounding / overpayment guard) goes to principal as before.
    if ($left > 0.009) { $toP += $left; $parts[] = 'unallocated RWF ' . number_format($left, 2); }
    return ['to_charges' => round($toC, 2), 'to_principal' => round($toP, 2), 'detail' => implode('; ', $parts)];
}

/** Waiver of overdue charges (oldest installments first; all when $amount is null). Inside the caller's transaction. */
function inst_waive(mysqli $conn, int $saleId, float $amount): void
{
    $left = round($amount, 2);
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sale_installments WHERE sale_id = ' . $saleId . ' ORDER BY inst_no'), MYSQLI_ASSOC) as $in) {
        if ($left <= 0.009) { break; }
        $w = round(min($left, (float) $in['charges_accrued'] - (float) $in['charges_paid']), 2);
        if ($w <= 0.009) { continue; }
        $u = mysqli_prepare($conn, 'UPDATE sale_installments SET charges_accrued = charges_accrued - ? WHERE id = ?');
        $iid = (int) $in['id']; mysqli_stmt_bind_param($u, 'di', $w, $iid); mysqli_stmt_execute($u);
        $left = round($left - $w, 2);
    }
}

/** HTML table of the schedule (staff pages). */
function inst_table_html(array $rows, bool $compact = false): string
{
    if (!$rows) { return ''; }
    $h = '<div class="table-responsive"><table class="table table-sm mb-0" style="font-size:12.5px"><thead><tr><th>#</th><th>Due date</th><th class="text-end">%</th><th class="text-end">Amount</th><th class="text-end">Paid</th><th class="text-end">Overdue charges</th><th class="text-end">Outstanding</th><th>Status</th></tr></thead><tbody>';
    $tot = ['amount' => 0, 'paid' => 0, 'ch' => 0, 'out' => 0];
    foreach ($rows as $r) {
        $col = ['Paid' => '#0A6B43', 'Overdue' => '#B42318', 'Overdue (partly paid)' => '#B42318', 'Due today' => '#8A5A00'][$r['status']] ?? '#1E2FE0';
        $h .= '<tr><td>' . (int) $r['inst_no'] . '</td><td>' . date('d M Y', strtotime($r['due_date'])) . '</td><td class="text-end">' . rtrim(rtrim(number_format((float) $r['percent'], 2), '0'), '.') . '%</td><td class="text-end">' . number_format((float) $r['amount'], 2)
            . '</td><td class="text-end">' . number_format((float) $r['paid_principal'] + (float) $r['charges_paid'], 2) . '</td><td class="text-end">' . number_format((float) $r['charges_accrued'], 2) . '</td><td class="text-end fw-semibold">' . number_format($r['outstanding'], 2)
            . '</td><td><span style="color:' . $col . ';font-weight:600">' . htmlspecialchars($r['status'], ENT_QUOTES, 'UTF-8') . '</span></td></tr>';
        $tot['amount'] += (float) $r['amount']; $tot['paid'] += (float) $r['paid_principal'] + (float) $r['charges_paid']; $tot['ch'] += (float) $r['charges_accrued']; $tot['out'] += $r['outstanding'];
    }
    $h .= '<tr class="fw-bold"><td colspan="3">Total</td><td class="text-end">' . number_format($tot['amount'], 2) . '</td><td class="text-end">' . number_format($tot['paid'], 2) . '</td><td class="text-end">' . number_format($tot['ch'], 2) . '</td><td class="text-end">' . number_format($tot['out'], 2) . '</td><td></td></tr></tbody></table></div>';
    return $h;
}
