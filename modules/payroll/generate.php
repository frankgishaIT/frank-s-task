<?php
require '../../config/db.php';
require '../../includes/notification_helper.php';
require '../../includes/fund_helpers.php';
require_once '../../includes/sms_messages.php'; // NEW: SMS to the employee when paid (MY MOTIVE SMS, message 10)
require_role(['Admin']);
// NEW (Marketing & Growth): approved marketing commissions are paid through this payroll.
if (is_file(__DIR__ . '/../../includes/mkt_helpers.php')) { require_once __DIR__ . '/../../includes/mkt_helpers.php'; }
function payroll_mkt_ready(mysqli $conn): bool {
    return function_exists('mkt_payroll_due') && (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'mkt_commissions'"))[0] > 0;
}

const WORKING_HOURS_PER_DAY = 8;
const PERFORMANCE_BONUS_RATE = 0.05; // up to 5% of basic salary, scaled by average score
const SALES_COMMISSION_RATE = 0.02; // 2% of an employee's finalized sales in the month

function calculate_payroll_preview($conn, $userId, $period) {
    $employeeStatement = mysqli_prepare($conn, 'SELECT monthly_salary FROM users WHERE id = ? AND is_active = 1');
    mysqli_stmt_bind_param($employeeStatement, 'i', $userId);
    mysqli_stmt_execute($employeeStatement);
    $employee = mysqli_fetch_assoc(mysqli_stmt_get_result($employeeStatement));
    if (!$employee) {
        return null;
    }

    $basicSalary = (float) $employee['monthly_salary'];
    $monthStart = $period . '-01';
    $daysInMonth = (int) date('t', strtotime($monthStart));

    // Count weekdays (Mon-Fri) in the month as expected working days.
    $expectedWorkingDays = 0;
    for ($day = 1; $day <= $daysInMonth; $day++) {
        $dow = (int) date('N', strtotime("$monthStart +" . ($day - 1) . ' days'));
        if ($dow <= 5) {
            $expectedWorkingDays++;
        }
    }

    // Confirmed attendance for this employee within the month.
    // CHANGED: only Present, Late and Leave days count as paid days. Before, EVERY confirmed
    // record was counted, so a confirmed "Absent" day was paid as if the employee had worked.
    // Leave (approved leave) is paid; unpaid leave must be recorded as Absent.
    // Overtime only comes from days actually worked (Present or Late).
    $attendanceStatement = mysqli_prepare($conn, "SELECT
            COALESCE(SUM(CASE WHEN status IN ('Present', 'Late', 'Leave') THEN 1 ELSE 0 END), 0) AS present_days,
            COALESCE(SUM(CASE WHEN status IN ('Present', 'Late') THEN overtime_minutes ELSE 0 END), 0) AS overtime_minutes
        FROM attendance
        WHERE user_id = ? AND workflow_status = 'Confirmed'
            AND DATE_FORMAT(attendance_date, '%Y-%m') = ?
            AND WEEKDAY(attendance_date) < 5");
    mysqli_stmt_bind_param($attendanceStatement, 'is', $userId, $period);
    mysqli_stmt_execute($attendanceStatement);
    $attendance = mysqli_fetch_assoc(mysqli_stmt_get_result($attendanceStatement));

    $presentDays = (int) $attendance['present_days'];
    $overtimeMinutes = (int) $attendance['overtime_minutes'];
    $absentDays = max(0, $expectedWorkingDays - $presentDays);

    $dailyRate = $expectedWorkingDays > 0 ? $basicSalary / $expectedWorkingDays : 0;
    $hourlyRate = $dailyRate / WORKING_HOURS_PER_DAY;

    $attendanceDeduction = round($absentDays * $dailyRate, 2);
    $overtimePay = round(($overtimeMinutes / 60) * $hourlyRate, 2);

    // Average performance score from tasks approved within the month.
    $taskStatement = mysqli_prepare($conn, "SELECT AVG(performance_score) AS avg_score, COUNT(*) AS n
        FROM tasks
        WHERE assigned_to = ? AND status = 'Approved' AND performance_score IS NOT NULL
            AND DATE_FORMAT(COALESCE(reviewed_at, submitted_at), '%Y-%m') = ?");
    mysqli_stmt_bind_param($taskStatement, 'is', $userId, $period);
    mysqli_stmt_execute($taskStatement);
    $taskResult = mysqli_fetch_assoc(mysqli_stmt_get_result($taskStatement));
    $avgScore = $taskResult['avg_score'] !== null ? round((float) $taskResult['avg_score'], 2) : null;
    // NEW (accountability policy, Tasks → Missed deadlines → settings): when the company policy is switched on, each UNJUSTIFIED
    // missed deadline of the month counts as a task score of 0 in this average. Justified delays never count.
    $unjust = 0;
    try {
        require_once __DIR__ . '/../../includes/task_overdue.php';
        if (to_setting($conn, 'payroll_policy', '0') === '1') {
            $unjust = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM task_overdue WHERE user_id = " . (int) $userId . " AND decision = 'Unjustified' AND SUBSTR(due_date, 1, 7) = '" . mysqli_real_escape_string($conn, $period) . "'"))[0] ?? 0);
            if ($unjust) { $n = (int) $taskResult['n']; $avgScore = round((($avgScore ?? 0) * $n) / ($n + $unjust), 2); }
        }
    } catch (Throwable $e) { error_log('payroll missed deadlines: ' . $e->getMessage()); }
    $performanceBonus = $avgScore !== null ? round(($avgScore / 100) * ($basicSalary * PERFORMANCE_BONUS_RATE), 2) : 0.00;

    // Sales commission: a percentage of this employee's finalized sales in the month
    // (excludes sales still pending discount approval or cancelled).
    $salesStatement = mysqli_prepare($conn, "SELECT COALESCE(SUM(total_amount), 0) AS total_sales
        FROM sales
        WHERE recorded_by = ? AND status IN ('Paid', 'Partially Paid', 'Credit')
            AND DATE_FORMAT(sale_date, '%Y-%m') = ?");
    mysqli_stmt_bind_param($salesStatement, 'is', $userId, $period);
    mysqli_stmt_execute($salesStatement);
    $salesResult = mysqli_fetch_assoc(mysqli_stmt_get_result($salesStatement));
    $totalSales = (float) $salesResult['total_sales'];
    $salesCommission = round($totalSales * SALES_COMMISSION_RATE, 2);

    return [
        'basic_salary' => $basicSalary,
        'expected_working_days' => $expectedWorkingDays,
        'present_days' => $presentDays,
        'absent_days' => $absentDays,
        'overtime_minutes' => $overtimeMinutes,
        'attendance_deduction' => $attendanceDeduction,
        'overtime_pay' => $overtimePay,
        'avg_performance_score' => $avgScore,
        'unjustified_missed' => $unjust,
        'performance_bonus' => $performanceBonus,
        'total_sales' => $totalSales,
        'sales_commission' => $salesCommission,
    ];
}

$employees = mysqli_query($conn, 'SELECT id, names, monthly_salary FROM users WHERE is_active = 1 ORDER BY names');

$selectedUserId = isset($_REQUEST['user_id']) ? filter_var($_REQUEST['user_id'], FILTER_VALIDATE_INT) : false;
$selectedUserId = $selectedUserId ?: null;
$selectedPeriod = $_REQUEST['pay_period'] ?? date('Y-m');
$preview = ($selectedUserId && preg_match('/^\d{4}-\d{2}$/', $selectedPeriod))
    ? calculate_payroll_preview($conn, $selectedUserId, $selectedPeriod)
    : null;
// NEW: approved marketing pay due for this person and month (pre-fills Bonus; clawbacks pre-fill Deductions).
$mktDue = $preview && payroll_mkt_ready($conn) ? mkt_payroll_due($conn, (int) $selectedUserId, $selectedPeriod) : ['ids' => [], 'plus' => 0.0, 'minus' => 0.0, 'count' => 0];

if (isset($_POST['save'])) {
    $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    $period = $_POST['pay_period'] ?? '';
    $bonus = filter_input(INPUT_POST, 'bonus', FILTER_VALIDATE_FLOAT);
    $deductions = filter_input(INPUT_POST, 'deductions', FILTER_VALIDATE_FLOAT);
    $salesCommission = filter_input(INPUT_POST, 'sales_commission', FILTER_VALIDATE_FLOAT);
    $status = $_POST['status'] ?? '';

    if (!$userId || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) || $bonus === false || $bonus === null || $bonus < 0
        || $deductions === false || $deductions === null || $deductions < 0 || $salesCommission === false || $salesCommission === null || $salesCommission < 0
        || !in_array($status, ['Draft', 'Paid'], true)) {
        $error = 'Please enter valid payroll details.';
    } elseif ($period > date('Y-m')) {
        // NEW: a future month cannot be paid yet.
        $error = 'Payroll cannot be generated for a future month.';
    } else {
        $calc = calculate_payroll_preview($conn, $userId, $period);
        if (!$calc) {
            $error = 'Select a valid active employee.';
        } else {
            $periodDate = $period . '-01';

            $duplicateCheck = mysqli_prepare($conn, 'SELECT id FROM payroll WHERE user_id = ? AND pay_period = ?');
            mysqli_stmt_bind_param($duplicateCheck, 'is', $userId, $periodDate);
            mysqli_stmt_execute($duplicateCheck);
            // FIX: read the result now; leaving it unread made the next queries fail ("Commands out of sync") on MySQL.
            $duplicateExists = mysqli_num_rows(mysqli_stmt_get_result($duplicateCheck)) > 0;
            mysqli_stmt_close($duplicateCheck);

            // CHANGED: rounded, and checked below so it can never be negative.
            $netSalary = round($calc['basic_salary']
                + $calc['overtime_pay']
                + $calc['performance_bonus']
                + $salesCommission
                + $bonus
                - $deductions
                - $calc['attendance_deduction'], 2);
            // NEW (Task 1.4): PAYE and RSSB from the approved tax rules of that month. Employee shares are taken from the net
            // only when the payroll setting says so; employer contributions are never taken from the employee.
            require_once __DIR__ . '/../../includes/payroll_statutory.php';
            $psCalc = ps_compute($conn, round($calc['basic_salary'] + $calc['overtime_pay'] + $calc['performance_bonus'] + $salesCommission + $bonus - $calc['attendance_deduction'], 2), $netSalary, $period, ps_deduct_on($conn));
            if ($psCalc['deduct']) { $netSalary = round($netSalary - $psCalc['employee'], 2); }

            if ($duplicateExists) {
                $error = 'Payroll already exists for this employee and month.';
            } elseif ($netSalary < 0) {
                // NEW: deductions larger than the salary used to save a negative payroll.
                $error = 'The deductions are larger than the salary (Net Salary would be RWF ' . number_format($netSalary, 2) . '). Please check the amounts.';
            } else {
            $paidAt = $status === 'Paid' ? date('Y-m-d H:i:s') : null;

            // Fetched once here and reused both for the auto-posted Transaction
            // description (Paid runs only) and the notification to the employee
            // below (all runs) — avoids querying it twice.
            $nameStatement = mysqli_prepare($conn, 'SELECT names FROM users WHERE id = ?');
            mysqli_stmt_bind_param($nameStatement, 'i', $userId);
            mysqli_stmt_execute($nameStatement);
            $employeeRow = mysqli_fetch_assoc(mysqli_stmt_get_result($nameStatement));
            $employeeName = $employeeRow['names'] ?? ('Employee #' . $userId);
            $adminId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;

            mysqli_begin_transaction($conn);
            try {
                $statement = mysqli_prepare($conn, "INSERT INTO payroll
                    (user_id, pay_period, basic_salary, present_days, absent_days, overtime_minutes,
                     attendance_deduction, overtime_pay, avg_performance_score, performance_bonus,
                     sales_commission, bonus, deductions, net_salary, status, paid_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                mysqli_stmt_bind_param(
                    $statement, 'isdiiiddddddddss',
                    $userId, $periodDate, $calc['basic_salary'], $calc['present_days'], $calc['absent_days'], $calc['overtime_minutes'],
                    $calc['attendance_deduction'], $calc['overtime_pay'], $calc['avg_performance_score'], $calc['performance_bonus'],
                    $salesCommission, $bonus, $deductions, $netSalary, $status, $paidAt
                );
                mysqli_stmt_execute($statement);
                $payrollId = (int) mysqli_insert_id($conn);
                ps_store($conn, $payrollId, $psCalc); // NEW (Task 1.4): copy of PAYE / RSSB on the payroll line
                require_once __DIR__ . '/../../includes/branch_helpers.php'; // NEW (Multi-branch): payroll belongs to the employee's primary branch
                if (br_enabled($conn)) { br_stamp($conn, 'payroll', $payrollId, br_primary_id($conn, (int) $userId)); }

                // NEW (Marketing): link the approved marketing pay to this payroll line, in the same transaction, only
                // if the Bonus / Deductions still include it (if the amounts were lowered, it waits for a later payroll).
                if (payroll_mkt_ready($conn)) {
                    $mktNow = mkt_payroll_due($conn, (int) $userId, $period);
                    if ($mktNow['count'] && $bonus + 0.001 >= $mktNow['plus'] && $deductions + 0.001 >= $mktNow['minus']) {
                        mkt_payroll_link($conn, $payrollId, $mktNow['ids'], $status === 'Paid');
                    }
                }

                // Paid payroll is an automatic Expense paid from the RM Business
                // Operating Fund. The helper checks the fund balance first and
                // throws InsufficientFundException if there is not enough money,
                // which cancels the whole payroll run below.
                // A Draft hasn't paid anyone yet, so it does not touch the fund.
                if ($status === 'Paid' && $netSalary > 0) {
                    $paidDate = date('Y-m-d');
                    $description = 'Payroll: ' . $employeeName . ' (' . date('F Y', strtotime($periodDate)) . ')';

                    // CHANGED: linked to this payroll ('PAYROLL' + id), so if the payroll is ever
                    // cancelled or corrected, exactly this fund expense can be reversed.
                    fund_post_automatic_expense(
                        $conn, 'OPERATING', 'Payroll', (float) $netSalary,
                        $paidDate, $description, $adminId, null, 'PAYROLL', $payrollId
                    );
                }

                mysqli_commit($conn);

                // Let the employee know their payroll was generated/paid.
                $periodLabel = date('F Y', strtotime($periodDate));
                notifyUser(
                    $conn,
                    $userId,
                    $status === 'Paid' ? 'Payslip ready — payment made' : 'Payslip generated (draft)',
                    'Your payroll for ' . $periodLabel . ' has been '
                        . ($status === 'Paid' ? 'processed and paid' : 'generated as a draft')
                        . '. Net salary: RWF ' . number_format($netSalary, 2) . '.'
                );

                // NEW (MY MOTIVE SMS, message 10): SMS only when it is actually paid, not for a Draft.
                if ($status === 'Paid') {
                    sms_notify_payroll_paid($conn, $payrollId, $adminId);
                }

                // CHANGED: message is urlencoded.
                header('Location: index.php?success=' . urlencode('Payroll generated successfully.'));
                exit;
            } catch (InsufficientFundException $e) {
                mysqli_rollback($conn);
                $error = $e->getMessage() . ' You can save this payroll as a Draft instead.';
            } catch (Throwable $e) {
                // CHANGED: Throwable (was Exception), and the cause is logged.
                mysqli_rollback($conn);
                error_log('payroll generate failed for user #' . $userId . ' ' . $period . ': ' . $e->getMessage());
                $error = ($e instanceof mysqli_sql_exception && (int) $e->getCode() === 1062)
                    ? 'Payroll already exists for this employee and month.'
                    : 'Unable to generate payroll. Nothing was saved. Please try again.';
            }
            }
        }
    }
}

// Shown on the form so the admin can see if a Paid run will be blocked.
$operatingFund = fund_by_code($conn, 'OPERATING');
$operatingAvailable = $operatingFund ? fund_available($conn, (int) $operatingFund['id']) : null;

include '../../includes/header.php';
include '../../includes/sidebar.php';

$modal_icon = 'bi-cash-stack';
$modal_title = 'Generate Payroll';
$modal_subtitle = 'Basic salary, attendance, and task performance are calculated automatically.';
?>

<div class="rm-modal-backdrop">
    <div class="rm-modal">
        <?php include '../../includes/model_header.php'; ?>

        <div class="rm-modal-body">
            <?php if (isset($error)) { ?>
            <div class="alert alert-danger d-flex align-items-center gap-2 mb-3" style="border-radius:10px; border:none; background:var(--accent-red-bg); color:var(--accent-red); font-size:13px; padding:10px 14px;">
                <i class="bi bi-exclamation-circle-fill"></i>
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
            </div>
            <?php } ?>

            <form method="GET" class="mb-3">
                <div class="row g-3">
                    <div class="col-7">
                        <label class="form-label small fw-semibold text-muted">Employee</label>
                        <select name="user_id" class="form-select rm-input" onchange="this.form.submit()" required>
                            <option value="">Select employee</option>
                            <?php while ($employee = mysqli_fetch_assoc($employees)) { ?>
                                <option value="<?= (int) $employee['id']; ?>" <?= $selectedUserId === (int) $employee['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($employee['names'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-5">
                        <label class="form-label small fw-semibold text-muted">Pay Period</label>
                        <input type="month" name="pay_period" class="form-control rm-input" max="<?= date('Y-m'); ?>" value="<?= htmlspecialchars($selectedPeriod, ENT_QUOTES, 'UTF-8'); ?>" onchange="this.form.submit()" required>
                    </div>
                </div>
            </form>

            <?php if ($preview) { ?>
            <div class="mb-3 p-3" style="background:#F8FAFC; border-radius:12px;">
                <div class="row g-2 small">
                    <div class="col-6"><span class="text-muted">Basic Salary:</span> <strong>RWF <?= number_format($preview['basic_salary'], 2); ?></strong></div>
                    <div class="col-6"><span class="text-muted">Expected Working Days:</span> <strong><?= $preview['expected_working_days']; ?></strong></div>
                    <div class="col-6"><span class="text-muted">Paid Days (present, late or leave; confirmed):</span> <strong><?= $preview['present_days']; ?></strong></div>
                    <div class="col-6"><span class="text-muted">Absent Days:</span> <strong><?= $preview['absent_days']; ?></strong></div>
                    <div class="col-6"><span class="text-muted">Overtime:</span> <strong><?= round($preview['overtime_minutes'] / 60, 1); ?> hrs</strong></div>
                    <div class="col-6"><span class="text-muted">Avg Task Score:</span> <strong><?= $preview['avg_performance_score'] !== null ? $preview['avg_performance_score'] . '/100' : 'No reviewed tasks'; ?></strong><?= !empty($preview['unjustified_missed']) ? ' <span class="small text-danger">incl. ' . (int) $preview['unjustified_missed'] . ' unjustified missed deadline(s) as 0</span>' : ''; ?></div>
                    <div class="col-6"><span class="text-muted">Total Sales Recorded:</span> <strong>RWF <?= number_format($preview['total_sales'], 2); ?></strong></div>
                    <div class="col-6"><span class="text-muted">Attendance Deduction:</span> <strong class="text-danger">- RWF <?= number_format($preview['attendance_deduction'], 2); ?></strong></div>
                    <div class="col-6"><span class="text-muted">Overtime Pay:</span> <strong class="text-success">+ RWF <?= number_format($preview['overtime_pay'], 2); ?></strong></div>
                    <div class="col-6"><span class="text-muted">Performance Bonus:</span> <strong class="text-success">+ RWF <?= number_format($preview['performance_bonus'], 2); ?></strong></div>
                </div>
                <?php
                // NEW (Work Timetable): unworked time recorded by the timetable, for evaluation. It is NOT deducted
                // automatically: any deduction follows the approved payroll policy (enter it as an adjustment).
                // Overtime above only counts overtime a supervisor approved on the timetable.
                $ttPay = null;
                try { require_once '../../includes/timetable_helpers.php'; $ttPay = tt_payroll_summary($conn, (int) $selectedUserId, $selectedPeriod); }
                catch (Throwable $e) { error_log('payroll timetable summary: ' . $e->getMessage()); }
                if ($ttPay) { ?>
                <div class="small mt-2 pt-2 border-top">
                    <strong>Work Timetable (<?= htmlspecialchars($selectedPeriod, ENT_QUOTES, 'UTF-8'); ?>):</strong>
                    unworked time recorded <strong class="<?= $ttPay['lost_minutes'] ? 'text-danger' : ''; ?>"><?= tt_dur($ttPay['lost_minutes']); ?></strong><?php
                    $parts = []; foreach ($ttPay['by_reason'] as $r => $m) { $parts[] = (TT_LOST_REASONS[$r] ?? $r) . ' ' . tt_dur($m); }
                    echo $parts ? ' (' . htmlspecialchars(implode(', ', $parts), ENT_QUOTES, 'UTF-8') . ')' : ''; ?>;
                    overtime approved <strong><?= tt_dur($ttPay['overtime_approved']); ?></strong><?= $ttPay['overtime_pending'] ? ', waiting for approval ' . tt_dur($ttPay['overtime_pending']) : ''; ?>.
                    <div class="text-muted">For evaluation only: not deducted automatically. Apply any deduction according to the approved payroll policy. <a href="../timetable/reports.php?view=daily&period=custom&from=<?= urlencode($selectedPeriod . '-01'); ?>&to=<?= urlencode(date('Y-m-t', strtotime($selectedPeriod . '-01'))); ?>&employee=<?= (int) $selectedUserId; ?>">Daily details</a></div>
                </div>
                <?php } ?>
            </div>

            <form method="POST">
                <input type="hidden" name="user_id" value="<?= (int) $selectedUserId; ?>">
                <input type="hidden" name="pay_period" value="<?= htmlspecialchars($selectedPeriod, ENT_QUOTES, 'UTF-8'); ?>">

                <div class="row g-3 mb-3">
                    <div class="col-4">
                        <label class="form-label small fw-semibold text-muted">Sales Commission (RWF)</label>
                        <input type="number" name="sales_commission" class="form-control rm-input" min="0" step="0.01" value="<?= htmlspecialchars((string) $preview['sales_commission'], ENT_QUOTES, 'UTF-8'); ?>">
                        <small class="text-muted">Auto: 2% of this employee's finalized sales this month.</small>
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold text-muted">Extra Bonus (RWF)</label>
                        <input type="number" name="bonus" class="form-control rm-input" min="0" step="0.01" value="<?= htmlspecialchars((string) $mktDue['plus'], ENT_QUOTES, 'UTF-8'); ?>" required>
                        <?php if ($mktDue['count']) { ?><div class="form-text text-success">Includes approved marketing pay: RWF <?= number_format($mktDue['plus'], 2); ?> (<?= (int) $mktDue['count']; ?> line(s) in Marketing &amp; Growth → Commissions). Lower it only if you want to pay it later.</div><?php } ?>
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold text-muted">Other Deductions (RWF)</label>
                        <input type="number" name="deductions" class="form-control rm-input" min="0" step="0.01" value="<?= htmlspecialchars((string) $mktDue['minus'], ENT_QUOTES, 'UTF-8'); ?>" required>
                        <?php if ($mktDue['minus'] > 0) { ?><div class="form-text text-danger">Includes the recovery of marketing commission already paid: RWF <?= number_format($mktDue['minus'], 2); ?> (approved clawback).</div><?php } ?>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="form-label small fw-semibold text-muted">Status</label>
                    <select name="status" class="form-select rm-input">
                        <option value="Draft">Draft</option>
                        <option value="Paid">Paid</option>
                    </select>
                    <?php if ($operatingAvailable !== null) { ?>
                    <small class="text-muted">"Paid" is taken from the RM Business Operating Fund and the employee gets an SMS. Available now: <strong>RWF <?= number_format($operatingAvailable, 2); ?></strong>.</small>
                    <?php } ?>
                </div>

                <p class="text-muted mb-4">
                    Estimated Net Salary: <strong>RWF <?= number_format(
                        $preview['basic_salary'] + $preview['overtime_pay'] + $preview['performance_bonus'] + $preview['sales_commission'] - $preview['attendance_deduction'], 2
                    ); ?></strong> <small>+ extra bonus &minus; other deductions entered above</small>
                </p>

                <div class="d-grid gap-2 d-md-flex justify-content-end mt-4">
                    <button type="submit" name="save" class="rm-btn rm-btn-primary">
                        <i class="bi bi-check-circle-fill me-2"></i>Generate Payroll
                    </button>
                    <a href="index.php" class="rm-btn rm-btn-secondary">
                        <i class="bi bi-x-circle-fill me-2"></i>Cancel
                    </a>
                </div>
            </form>
            <?php } else { ?>
                <p class="text-muted">Select an employee and pay period to calculate payroll from attendance and task performance.</p>
                <a href="index.php" class="rm-btn rm-btn-secondary">
                    <i class="bi bi-x-circle-fill me-2"></i>Cancel
                </a>
            <?php } ?>
        </div> <!-- rm-modal-body -->
    </div> <!-- rm-modal -->
</div> <!-- rm-modal-backdrop -->

<?php include '../../includes/footer.php'; ?>