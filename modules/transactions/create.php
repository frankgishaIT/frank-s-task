<?php
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); /* CHANGED: one staff session (RMSTAFF) */
}
require '../../config/db.php';
require '../../includes/notification_helper.php';
require '../../includes/business_party_helpers.php';
require '../../includes/fund_helpers.php';
require_once '../../includes/income_allocation_helpers.php'; // NEW: manual Income -> four Funds
require_once '../../includes/category_helpers.php'; // NEW (Task 3): Admin-managed categories
// CHANGED: the page had no login/role check of its own (every other page has one).
require_role(['Admin', 'Manager', 'Employee']);

$isAdmin = isset($_SESSION['user_role']) && strtolower($_SESSION['user_role']) === 'admin';
$payeeList = business_parties_of_type($conn, 'Payee');
$partnerList = business_parties_of_type($conn, 'Partner');
$fundList = funds_all($conn);
$categoryList = categories_active($conn, 'expense'); // CHANGED (Task 3): managed by Admins under Categories
// NEW (Budget module): an expense can be attributed to a department and a project (departmental / project budgets).
require_once '../../includes/budget_helpers.php';
bdg_ensure($conn);
$deptList = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments ORDER BY name'), MYSQLI_ASSOC);
$projectList = bdg_open_projects($conn); // CHANGED (batch 74): only active targets (an expired target takes no new transaction; its history stays)
// NEW (batch 75): an expense can pay a PLANNED ITEM of an approved budget (planned vs actual per item)
$lineList = bdg_open_lines($conn);
$lineId = (int) ($_POST['budget_line_id'] ?? $_GET['line'] ?? 0) ?: null;
if (!isset($_POST['save']) && $lineId) { foreach ($lineList as $ln) { if ((int) $ln['id'] === $lineId) { $type = 'Expense'; $fundId = $ln['fund_id'] ? (int) $ln['fund_id'] : null; $projectId = $ln['project_id'] ? (int) $ln['project_id'] : ($ln['b_project'] ? (int) $ln['b_project'] : null); $deptId = $ln['department_id'] ? (int) $ln['department_id'] : null; $expenseCategory = (string) $ln['category']; $description = $ln['item']; } } }
$myDept = (int) (mysqli_fetch_row(mysqli_query($conn, 'SELECT department_id FROM users WHERE id = ' . (int) ($_SESSION['user_id'] ?? 0)))[0] ?? 0);
// NEW (Financial Accounts): each income / expense identifies the account where the money was received or paid from.
require_once '../../includes/fin_accounts.php';
fa_ensure($conn);
$faAccounts = fa_accounts($conn, true);

if (isset($_POST['save'])) {
    $category = $_POST['category'] ?? '';
    $type = $_POST['transaction_type'] ?? '';
    $amount = filter_input(INPUT_POST, 'amount', FILTER_VALIDATE_FLOAT);
    $transactionDate = $_POST['transaction_date'] ?? '';
    $description = trim($_POST['description'] ?? '');
    $partyId = filter_input(INPUT_POST, 'party_id', FILTER_VALIDATE_INT) ?: null;
    $fundId = filter_input(INPUT_POST, 'fund_id', FILTER_VALIDATE_INT) ?: null;
    $expenseCategory = trim($_POST['expense_category'] ?? '');
    $deptId = filter_input(INPUT_POST, 'department_id', FILTER_VALIDATE_INT) ?: null;
    $projectId = filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT) ?: null;
    $recordedBy = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
    $accountId = filter_input(INPUT_POST, 'account_id', FILTER_VALIDATE_INT) ?: null; // NEW (Financial Accounts)
    $reference = mb_substr(trim((string) ($_POST['reference'] ?? '')), 0, 80); // NEW (Financial Accounts)
    $amount = ($amount === false || $amount === null) ? $amount : round($amount, 2); // NEW: no float leftovers in the fund
    $validDate = DateTime::createFromFormat('Y-m-d', $transactionDate);

    // NEW: the party must be a real RM Payee (Expense) or RM Partner (Income).
    $allowedParties = array_map(function ($p) { return (int) $p['id']; }, $type === 'Expense' ? $payeeList : $partnerList);

    // NEW (Multi-branch): income and expenses are recorded in the branch you are working in. A CLOSED or TEMPORARILY SUSPENDED branch cannot record new ones.
    require_once __DIR__ . '/../../includes/branch_helpers.php'; // NEW (Multi-branch)
    $brBranch = br_write_branch($conn);
    if (($brBlock = br_operation_block($conn, $brBranch, $type === 'Expense' ? 'expenses' : 'sales')) !== null) {
        $error = $brBlock;
    } elseif (!in_array($category, ['Product', 'Service'], true) || !in_array($type, ['Income', 'Expense'], true) || $amount === false || $amount === null || $amount <= 0 || !$validDate || $validDate->format('Y-m-d') !== $transactionDate) {
        $error = 'Please provide a valid category, type, amount, and date.';
    } elseif ($type === 'Expense' && $lineId && ($lnErr = (function () use ($conn, $lineId, $transactionDate, $fundId, &$projectId, &$deptId, &$expenseCategory) {
        // NEW (batch 75): the planned item must belong to an approved budget whose period and fund match; its target / department / category fill the blanks
        try { $ln = bdg_line_check($conn, (int) $lineId, $transactionDate, $fundId); } catch (RuntimeException $x) { return $x->getMessage(); }
        if (!$projectId) { $projectId = $ln['project_id'] ? (int) $ln['project_id'] : ($ln['b_project'] ? (int) $ln['b_project'] : null); }
        if (!$deptId && $ln['b_dept']) { $deptId = (int) $ln['b_dept']; }
        if ($expenseCategory === '' && $ln['b_category']) { $expenseCategory = (string) $ln['b_category']; }
        return '';
    })()) !== '') {
        $error = $lnErr;
    } elseif (($tgWhy = bdg_project_refusal($conn, $projectId)) !== '') {
        $error = $tgWhy; // NEW (batch 74): no new transaction on an expired target
    } elseif ($transactionDate > date('Y-m-d')) {
        // NEW: a future date would take money out of a fund before it is spent.
        $error = 'The date cannot be in the future.';
    } elseif ($faAccounts && (!$accountId || !in_array($accountId, array_map('intval', array_column($faAccounts, 'id')), true))) {
        $error = 'Please choose the financial account ' . ($type === 'Expense' ? 'the money was paid from.' : 'where the money was received.'); // NEW (Financial Accounts)
    } elseif ($partyId && !in_array($partyId, $allowedParties, true)) {
        $error = 'Please select a valid party.';
    } elseif ($type === 'Expense' && (!$fundId || !fund_get($conn, $fundId))) {
        $error = 'Please select the Fund this expense will be paid from.';
    } elseif ($type === 'Expense' && $expenseCategory === '') {
        // CHANGED (Task 3): an expense must always have its category.
        $error = 'Please choose the Expense Category.';
    } elseif ($type === 'Expense' && !category_is_valid($conn, 'expense', $expenseCategory)) {
        $error = 'Please choose an Expense Category from the list.';
    } elseif (empty($_POST['not_duplicate']) && ($dupRow = (function () use ($conn, $type, $category, $amount, $transactionDate) {
        // NEW (Financial Reconciliation): the same type, category, amount and date already recorded (approved or pending) = possible duplicate.
        $d = mysqli_prepare($conn, "SELECT id, description, status FROM transactions WHERE transaction_type = ? AND category = ? AND amount = ? AND transaction_date = ? AND status IN ('approved', 'pending') ORDER BY id DESC LIMIT 1");
        mysqli_stmt_bind_param($d, 'ssds', $type, $category, $amount, $transactionDate);
        mysqli_stmt_execute($d);
        return mysqli_fetch_assoc(mysqli_stmt_get_result($d)) ?: null;
    })())) {
        $dupFound = true;
        $error = 'Possible duplicate: TX-' . str_pad((string) $dupRow['id'], 6, '0', STR_PAD_LEFT) . ' (' . $dupRow['status'] . ') already records ' . strtolower($type) . ' of RWF ' . number_format((float) $amount, 2) . ' in ' . $category . ' on this date'
            . ($dupRow['description'] ? ' ("' . mb_substr($dupRow['description'], 0, 80) . '")' : '') . '. Nothing was saved. If this is a different payment, tick "This is not a duplicate" and save again.';
    } else {
        if ($type === 'Income') { $fundId = null; $expenseCategory = null; }
        if ($expenseCategory === '') { $expenseCategory = null; }

        // CHANGED: an admin's entries are approved at once. An employee's Expense needs approval,
        // and now an employee's Income too (INCOME_NEEDS_APPROVAL), because approved Income goes
        // straight into the Funds.
        $status = ($isAdmin || ($type === 'Income' && !INCOME_NEEDS_APPROVAL)) ? 'approved' : 'pending';

        mysqli_begin_transaction($conn);
        try {
            if ($type === 'Expense') {
                fund_lock($conn, $fundId);
                $fund = fund_get($conn, $fundId);
                // CHANGED (Task 4): checked on the server (the screen check can be bypassed), with the figures.
                $availableNow = round(fund_available($conn, $fundId), 2);
                if ($amount > $availableNow + 0.001) {
                    throw new InsufficientFundException($availableNow <= 0
                        ? $fund['name'] . ' has no available money, so this expense cannot be recorded against it. Choose another fund.'
                        : 'Not enough money in ' . $fund['name'] . ': available RWF ' . number_format($availableNow, 2)
                          . ', this expense needs RWF ' . number_format($amount, 2) . '. Nothing was recorded.');
                }
            }

            $deptIdV = $type === 'Expense' ? $deptId : null; $projectIdV = $type === 'Expense' ? $projectId : null; // NEW (Budget module)
            $statement = mysqli_prepare($conn, 'INSERT INTO transactions (category, transaction_type, amount, transaction_date, description, recorded_by, status, party_id, fund_id, expense_category, department_id, project_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($statement, 'ssdssisiisii', $category, $type, $amount, $transactionDate, $description, $recordedBy, $status, $partyId, $fundId, $expenseCategory, $deptIdV, $projectIdV);
            mysqli_stmt_execute($statement);
            $newId = mysqli_insert_id($conn);
            br_stamp($conn, 'transactions', (int) $newId, $brBranch); // NEW (Multi-branch)
            if ($type === 'Expense' && $lineId) { mysqli_query($conn, 'UPDATE transactions SET budget_line_id = ' . (int) $lineId . ' WHERE id = ' . (int) $newId); } // NEW (batch 75)
            if ($accountId || $reference !== '') { // NEW (Financial Accounts): account + reference, before the fund entries so they are linked to the account
                $fa = mysqli_prepare($conn, 'UPDATE transactions SET account_id = ?, reference = ? WHERE id = ?'); $refV = $reference !== '' ? $reference : null; $nid = (int) $newId;
                mysqli_stmt_bind_param($fa, 'isi', $accountId, $refV, $nid); mysqli_stmt_execute($fa);
            }
            require_once '../../includes/ref_gen.php'; $ourRef = ref_assign($conn, 'transactions', (int) $newId); // NEW (Task 8): automatic reference

            // Approved expense = money leaves the fund now.
            // Pending expense = only reserved; the ledger entry is written on approval.
            if ($type === 'Expense' && $status === 'approved') {
                fund_record_movement(
                    $conn, $fundId, 'EXPENSE', 'OUT', $amount,
                    substr($transactionDate, 0, 7), $newId, $recordedBy,
                    $expenseCategory ?: ($description ?: 'Expense')
                );
            }

            // NEW (spec section 1): approved Income is profit, so it is allocated to the four
            // Funds right away by the fund percentages (like sales profit).
            if ($type === 'Income' && $status === 'approved') {
                allocate_income_transaction($conn, (int) $newId, (float) $amount, $recordedBy);
            }

            mysqli_commit($conn);

            if ($status === 'pending') {
                $admins = mysqli_query($conn, "SELECT id FROM users WHERE role = 'admin' AND is_active = 1");
                while ($admin = mysqli_fetch_assoc($admins)) {
                    notifyUser(
                        $conn,
                        $admin['id'],
                        'Transaction Approval Needed',
                        'A new ' . strtolower($type) . ' of RWF ' . number_format($amount, 2) . ' is awaiting your approval (#' . $newId . ').'
                    );
                }
                header('Location: index.php?success=' . urlencode('Transaction submitted for admin approval.' . (!empty($ourRef) ? ' Reference ' . $ourRef . '.' : '')));
            } else {
                header('Location: index.php?success=' . urlencode('Transaction recorded successfully.' . (!empty($ourRef) ? ' Reference ' . $ourRef . '.' : '')));
            }
            exit;
        } catch (InsufficientFundException $e) {
            mysqli_rollback($conn);
            $error = $e->getMessage();
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            error_log('create transaction failed: ' . $e->getMessage()); // NEW: the cause is logged
            $error = 'Unable to save the transaction. Nothing was saved.';
        }
    }
}

include '../../includes/header.php'; include '../../includes/sidebar.php';

$modal_icon = 'bi-cash-coin';
$modal_title = 'Add Transaction';
$modal_subtitle = $isAdmin ? 'Record a new income or expense entry.' : 'Submit an entry for admin approval.';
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

            <?php if (!$isAdmin) { ?>
<div class="alert alert-info d-flex align-items-center gap-2 mb-3" style="border-radius:10px; border:none; font-size:13px; padding:10px 14px;">
    <i class="bi bi-info-circle-fill"></i>
    Income and expenses are sent to an admin for approval before they appear in totals and Funds.
    Product and service sales must be recorded in Sales, not here.
</div>
<?php } ?>

            <form method="POST">
                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Category</label>
                    <select name="category" class="form-select rm-input" required>
                        <option value="">Select category</option>
                        <option value="Product" <?= ($category ?? '') === 'Product' ? 'selected' : ''; ?>>Product</option>
                        <option value="Service" <?= ($category ?? '') === 'Service' ? 'selected' : ''; ?>>Service</option>
                    </select>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold text-muted">Type</label>
                        <select name="transaction_type" id="transactionTypeSelect" class="form-select rm-input" required>
                            <?php foreach (['Income', 'Expense'] as $option) { ?>
                                <option value="<?= $option; ?>" <?= ($type ?? 'Expense') === $option ? 'selected' : ''; ?>><?= $option; ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold text-muted">Amount (RWF)</label>
                        <input type="number" name="amount" class="form-control rm-input" min="0.01" step="0.01" value="<?= htmlspecialchars(isset($amount) && $amount !== false ? (string) $amount : '', ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                </div>

                <!-- FUND SELECTION + EXPENSE CATEGORY (Expense only) -->
                <div id="expenseFields">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Select Fund</label>
                        <select name="fund_id" id="fundSelect" class="form-select rm-input">
                            <option value="">Select fund</option>
                            <?php foreach ($fundList as $f) { ?>
                            <option value="<?= (int) $f['id']; ?>" <?= (isset($fundId) && $fundId == $f['id']) ? 'selected' : ''; ?>><?= htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php } ?>
                        </select>
                        <div id="fundBalance" class="small fw-semibold mt-1"></div>
                        <!-- NEW (Budget module): everything about the fund, before submission. -->
                        <div id="fundPanel" class="border rounded-3 p-2 mt-2 small" style="display:none; background:#F6F8FC;">
                            <div class="d-flex justify-content-between"><span>Selected fund</span><strong id="fpFund"></strong></div>
                            <div class="d-flex justify-content-between"><span>Current fund balance</span><span id="fpBalance"></span></div>
                            <div class="d-flex justify-content-between"><span>Pending reserved amount</span><span id="fpReserved"></span></div>
                            <div class="d-flex justify-content-between"><span>Available balance</span><strong id="fpAvailable"></strong></div>
                            <div class="d-flex justify-content-between"><span>Expense amount</span><span id="fpAmount"></span></div>
                            <div class="d-flex justify-content-between"><span>Expected remaining balance</span><strong id="fpAfter"></strong></div>
                            <div class="d-flex justify-content-between"><span>Fund status</span><span id="fpStatus" class="badge"></span></div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Expense Category <span class="text-danger">*</span></label>
                        <select name="expense_category" id="expenseCategorySelect" class="form-select rm-input">
                            <option value="">Select category</option>
                            <?php foreach ($categoryList as $c) { ?>
                            <option value="<?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8'); ?>" <?= (($expenseCategory ?? '') === $c) ? 'selected' : ''; ?>><?= htmlspecialchars($c, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>

                <!-- NEW (Financial Accounts): where the money was received / paid from, and the reference -->
                <div class="row g-3 mb-3">
                    <div class="col-md-6"><label class="form-label small fw-semibold text-muted">Financial account<?= $faAccounts ? ' <span class="text-danger">*</span>' : ''; ?></label>
                        <select name="account_id" class="form-select rm-input" <?= $faAccounts ? 'required' : 'disabled'; ?>><option value=""><?= $faAccounts ? 'Where was the money received / paid from?' : 'No financial account yet'; ?></option>
                        <?php foreach ($faAccounts as $fa) { ?><option value="<?= (int) $fa['id']; ?>" <?= (int) ($accountId ?? 0) === (int) $fa['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($fa['name'] . ' (' . $fa['type'] . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php } ?></select></div>
                    <div class="col-md-6"><label class="form-label small fw-semibold text-muted">External reference (optional)</label>
                        <input name="reference" maxlength="80" class="form-control rm-input" value="<?= htmlspecialchars($reference ?? '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="Bank slip, MoMo ID or receipt number given to you">
                        <?php require_once '../../includes/ref_gen.php'; echo ref_form_note(); // NEW (Task 8) ?></div>
                </div>

                <?php if ($lineList) { ?><div class="mb-3" id="budgetLineField"><label class="form-label small fw-semibold text-muted">Planned budget item (optional)</label>
                    <select name="budget_line_id" class="form-select rm-input"><option value="">— not a planned item —</option>
                    <?php $lastB = null; foreach ($lineList as $ln) { if ($lastB !== $ln['budget_id']) { if ($lastB !== null) { echo '</optgroup>'; } echo '<optgroup label="' . htmlspecialchars($ln['budget'], ENT_QUOTES, 'UTF-8') . '">'; $lastB = $ln['budget_id']; } ?><option value="<?= (int) $ln['id']; ?>" <?= (int) ($lineId ?? 0) === (int) $ln['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($ln['item'] . ' · planned RWF ' . number_format((float) $ln['total']), ENT_QUOTES, 'UTF-8'); ?></option><?php } echo $lastB !== null ? '</optgroup>' : ''; ?></select>
                    <div class="form-text">Choose what this expense pays from an approved budget plan: it is then compared with what was planned.</div></div><?php } /* NEW (batch 75) */ ?>
                <div class="row g-3 mb-3" id="budgetFields">
                    <div class="col-md-6"><label class="form-label small fw-semibold text-muted">Department (for budgets)</label>
                        <select name="department_id" class="form-select rm-input"><option value="">—</option>
                        <?php foreach ($deptList as $d) { ?><option value="<?= (int) $d['id']; ?>" <?= (int) ($deptId ?? $myDept) === (int) $d['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($d['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php } ?></select></div>
                    <div class="col-md-6"><label class="form-label small fw-semibold text-muted">Project / RM Target (optional)</label>
                        <select name="project_id" class="form-select rm-input"><option value="">—</option>
                        <?php foreach ($projectList as $p) { ?><option value="<?= (int) $p['id']; ?>" <?= (int) ($projectId ?? 0) === (int) $p['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php } ?></select></div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Party (optional)</label>
                    <select name="party_id" id="partySelect" class="form-select rm-input">
                        <option value="">None</option>
                        <?php foreach ($payeeList as $p) { ?>
                        <option value="<?= (int) $p['id']; ?>" data-for="Expense" <?= (isset($partyId) && $partyId == $p['id']) ? 'selected' : ''; ?>><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8'); ?> (RM Payee)</option>
                        <?php } ?>
                        <?php foreach ($partnerList as $p) { ?>
                        <option value="<?= (int) $p['id']; ?>" data-for="Income" <?= (isset($partyId) && $partyId == $p['id']) ? 'selected' : ''; ?>><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8'); ?> (RM Partner)</option>
                        <?php } ?>
                    </select>
                    <small class="text-muted">Filtered automatically: Expense → RM Payees, Income → RM Partners.</small>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Transaction Date</label>
                    <input type="date" name="transaction_date" class="form-control rm-input" max="<?= date('Y-m-d'); ?>" value="<?= htmlspecialchars($transactionDate ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>" required>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Description</label>
                    <textarea name="description" class="form-control rm-input" rows="4" style="height:auto;"><?= htmlspecialchars($description ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>

                <?php if (!empty($dupFound)) { ?><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="not_duplicate" value="1" id="notDup"><label class="form-check-label small" for="notDup">This is not a duplicate: it is a different payment (NEW: duplicate check)</label></div><?php } ?>
                <div class="d-grid gap-2 d-md-flex justify-content-end mt-4">
                    <button type="submit" name="save" class="rm-btn rm-btn-primary">
                        <i class="bi bi-check-circle-fill me-2"></i><?= $isAdmin ? 'Save Transaction' : 'Submit for Approval'; ?>
                    </button>
                    <a href="index.php" class="rm-btn rm-btn-secondary">
                        <i class="bi bi-x-circle-fill me-2"></i>Cancel
                    </a>
                </div>
            </form>
        </div> <!-- rm-modal-body -->
    </div> <!-- rm-modal -->
</div> <!-- rm-modal-backdrop -->

<script>
(function () {
    var typeSelect = document.getElementById('transactionTypeSelect');
    var partySelect = document.getElementById('partySelect');
    var options = Array.prototype.slice.call(partySelect.querySelectorAll('option[data-for]'));

    function filterParties() {
        var current = typeSelect.value;
        var matched = false;
        options.forEach(function (opt) {
            var show = opt.getAttribute('data-for') === current;
            opt.hidden = !show;
            if (show && opt.value === partySelect.value) { matched = true; }
        });
        if (!matched) { partySelect.value = ''; }
    }

    typeSelect.addEventListener('change', filterParties);
    filterParties();

    // ---- Fund selection ----
    var expenseFields = document.getElementById('expenseFields');
    var fundSelect = document.getElementById('fundSelect');
    var fundBalance = document.getElementById('fundBalance');
    var amountInput = document.querySelector('input[name="amount"]');
    var currentBalance = null;

    function toggleExpenseFields() {
        var isExpense = typeSelect.value === 'Expense';
        expenseFields.style.display = isExpense ? '' : 'none';
        document.getElementById('budgetFields').style.display = isExpense ? '' : 'none';
        if (document.getElementById('budgetLineField')) { document.getElementById('budgetLineField').style.display = isExpense ? '' : 'none'; } // NEW (batch 75)
        fundSelect.required = isExpense;
        document.getElementById('expenseCategorySelect').required = isExpense; // NEW (Task 3)
        if (!isExpense) { fundSelect.value = ''; fundBalance.textContent = ''; currentBalance = null; }
    }

    // NEW (Budget module): the full fund panel (balance, reserved, available, amount, expected remaining, status).
    var panelTimer = null, submitBtn = document.querySelector('button[name="save"]');
    function fmt(v) { return Number(v).toLocaleString() + ' Frw'; }
    function loadPanel() {
        var panel = document.getElementById('fundPanel');
        if (!fundSelect.value || typeSelect.value !== 'Expense') { panel.style.display = 'none'; if (submitBtn) { submitBtn.disabled = false; } return; }
        fetch('fund_status.php?fund_id=' + encodeURIComponent(fundSelect.value) + '&amount=' + encodeURIComponent(amountInput.value || 0), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); }).then(function (d) {
                if (d.error) { return; }
                panel.style.display = '';
                document.getElementById('fpFund').textContent = d.fund; document.getElementById('fpBalance').textContent = fmt(d.balance);
                document.getElementById('fpReserved').textContent = fmt(d.reserved); document.getElementById('fpAvailable').textContent = fmt(d.available);
                document.getElementById('fpAmount').textContent = fmt(d.amount); var a = document.getElementById('fpAfter'); a.textContent = fmt(d.after); a.style.color = d.after < 0 ? '#E24B4A' : '';
                var st = document.getElementById('fpStatus'); st.textContent = d.status; st.className = 'badge ' + (d.ok ? (d.status === 'Sufficient' ? 'bg-success' : 'bg-primary') : 'bg-danger');
                if (submitBtn) { submitBtn.disabled = !d.ok && (parseFloat(amountInput.value) || 0) > 0; }
            }).catch(function () {});
    }
    function schedulePanel() { clearTimeout(panelTimer); panelTimer = setTimeout(loadPanel, 250); }
    fundSelect.addEventListener('change', schedulePanel); amountInput.addEventListener('input', schedulePanel); typeSelect.addEventListener('change', schedulePanel);

    function checkAmount() {
        if (currentBalance === null || typeSelect.value !== 'Expense') { return; }
        var amt = parseFloat(amountInput.value) || 0;
        if (amt > currentBalance) {
            fundBalance.style.color = 'var(--accent-red)';
            fundBalance.textContent = 'No Available Money. Available Balance: ' + currentBalance.toLocaleString() + ' Frw';
        } else {
            fundBalance.style.color = '';
            fundBalance.textContent = 'Available Balance: ' + currentBalance.toLocaleString() + ' Frw';
        }
    }

    function loadFundBalance() {
        if (!fundSelect.value) { fundBalance.textContent = ''; currentBalance = null; return; }
        fetch('get_fund_balance.php?fund_id=' + encodeURIComponent(fundSelect.value))
            .then(function (r) { return r.json(); })
            .then(function (d) { currentBalance = d.balance; checkAmount(); })
            .catch(function () { fundBalance.textContent = 'Could not load balance.'; });
    }

    typeSelect.addEventListener('change', toggleExpenseFields);
    fundSelect.addEventListener('change', loadFundBalance);
    amountInput.addEventListener('input', checkAmount);
    toggleExpenseFields();
    loadFundBalance();
})();
</script>

<?php include '../../includes/footer.php'; ?>