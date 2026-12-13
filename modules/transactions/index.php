<?php
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); /* CHANGED: one staff session (RMSTAFF) */
}
require '../../config/db.php';
require '../../includes/profit_rules.php'; // shared profit rules (same as the Sales reports)
require_once '../../includes/fund_helpers.php'; // RM Funds
require_once '../../includes/fund_report_helpers.php'; // NEW: fund card figures (spec sections 13 and 14)
$pageSearchScope = 'transactions'; // tells the topbar search what module we're in
require '../../includes/pagination.php';
require_once '../../includes/ref_gen.php'; try { ref_sweep($conn, 200); } catch (Throwable $e) { error_log('ref_sweep: ' . $e->getMessage()); } // NEW (Task 8)
include '../../includes/header.php'; include '../../includes/sidebar.php';
define('PER_PAGE', pagination_per_page(10)); // CHANGED: rows per page chosen in the list (10 / 20 / 50 / 100)
$isAdmin = isset($_SESSION['user_role']) && strtolower($_SESSION['user_role']) === 'admin';
$canSeeFundReports = in_array(strtolower($_SESSION['user_role'] ?? ''), ['admin', 'manager'], true);
$currentUserId = (int) ($_SESSION['user_id'] ?? 0);

// Visibility: admin sees every transaction. Non-admin sees approved ones
// plus their own pending/rejected submissions.
$visibilityWhere = $isAdmin
    ? '1=1'
    : "(transactions.status = 'approved' OR transactions.recorded_by = $currentUserId)";
require_once __DIR__ . '/../../includes/branch_helpers.php'; // NEW (Multi-branch): lists follow the branch selected in the top bar
$visibilityWhere = '(' . $visibilityWhere . ')' . br_and($conn, 'transactions.branch_id');

$currentPage = get_current_page();
$totalRows = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM transactions WHERE $visibilityWhere"))['c'];
$totalPages = max(1, (int) ceil($totalRows / PER_PAGE));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * PER_PAGE;

// Totals only ever count approved transactions.
// CHANGED: capital movements (borrowed money, loan principal, investor capital) are not income or expenses.
$summary = mysqli_query($conn, "SELECT COALESCE(SUM(CASE WHEN transaction_type = 'Income' THEN amount ELSE 0 END), 0) AS income, COALESCE(SUM(CASE WHEN transaction_type = 'Expense' THEN amount ELSE 0 END), 0) AS expense FROM transactions WHERE status = 'approved'
    AND category NOT IN ('Loan Received', 'Loan Principal Recovered', 'Investor Capital Contribution', 'Customer Loan Disbursed', 'Investor Loan Principal Repaid', 'Investor Capital Returned')" . br_and($conn, 'transactions.branch_id'));
$totals = mysqli_fetch_assoc($summary);

// Profit Overview — uses the shared rules in includes/profit_rules.php so it
// always agrees with the Sales reports:
//   Product profit = net amount (after discount) - buying price x base units sold
//   Service profit = SALES_SERVICE_PROFIT_RATE (80%) of the net amount
// Only counts sales that actually completed (excludes pending and cancelled).
$lineNet  = sales_report_line_net_sql('sales', 'sale_items');
$lineCost = sales_report_line_cost_sql('sales', 'sale_items', 'products');
$profitSummary = mysqli_query($conn, "SELECT
        COALESCE(SUM(CASE WHEN sale_items.item_type = 'Product' THEN $lineNet - $lineCost ELSE 0 END), 0) AS product_profit,
        COALESCE(SUM(CASE WHEN sale_items.item_type = 'Service' THEN $lineNet - $lineCost ELSE 0 END), 0) AS service_profit
    FROM sale_items
    JOIN sales ON sale_items.sale_id = sales.id
    LEFT JOIN products ON sale_items.product_id = products.id
    WHERE sales.status NOT IN ('Pending Discount Approval', 'Cancelled')");
$profitTotals = mysqli_fetch_assoc($profitSummary);
$productProfit = (float) $profitTotals['product_profit'];
$serviceProfit = (float) $profitTotals['service_profit'];
$totalProfit = $productProfit + $serviceProfit;

// ---- RM Fund cards ----
// CHANGED: figures come from fund_breakdown() (includes/fund_report_helpers.php).
// Before, the new movement types were counted wrongly: a cancelled sale's reversal showed as
// money "Used", cost of stock sold and depreciation showed as "Used", and stock received or
// assets added were not counted at all, so Contributed - Used did not match the balance.
// Now every movement is in exactly one group (Contributed, Used, Stock, Assets) and a
// reversal stays in the group of what it reverses.
$currentPeriod = date('Y-m');
$breakdown = fund_breakdown($conn, $currentPeriod);
$fundRows = mysqli_fetch_all(mysqli_query($conn, "SELECT id, code, name, allocation_percent FROM funds WHERE is_active = 1
    ORDER BY FIELD(code, 'FUTURE_PLANS', 'EMERGENCY', 'TEAM_GROWTH', 'OPERATING', 'CAPITAL')"), MYSQLI_ASSOC);

// The colour is only a thin bar at the top of each card. Balances stay dark and neutral.
$fundColor = [
    // CHANGED (Task 5): only the approved colours (green, blue, red, black).
    'FUTURE_PLANS' => '#1E2FE0',
    'EMERGENCY'    => '#dc3545',
    'TEAM_GROWTH'  => '#1E2333',
    'OPERATING'    => '#198754',
    'CAPITAL'      => '#0B1A8C',
];

// Add the numbers each card needs, then split: Operating is the featured card.
$operatingCard = null;
$otherCards = [];
foreach ($fundRows as $fc) {
    $b = $breakdown[(int) $fc['id']] ?? ['contrib' => 0.0, 'used' => 0.0, 'stock' => 0.0, 'assets' => 0.0, 'period_contrib' => 0.0, 'last_date' => null];
    $fc['total_contrib'] = $b['contrib'];
    $fc['total_used'] = $b['used'];
    $fc['stock_value'] = $b['stock'];
    $fc['asset_value'] = $b['assets'];
    $fc['period_contrib'] = $b['period_contrib'];
    $fc['last_date'] = $b['last_date'];
    $fc['available'] = fund_available($conn, (int) $fc['id']);
    $fc['pending'] = fund_pending_total($conn, (int) $fc['id']);
    $fc['is_empty'] = $b['contrib'] == 0.0 && $b['used'] == 0.0 && $b['stock'] == 0.0 && $b['assets'] == 0.0;
    $fc['color'] = $fundColor[$fc['code']] ?? '#6c757d';
    $fc['share'] = $fc['allocation_percent'] !== null
        ? rtrim(rtrim(number_format((float) $fc['allocation_percent'], 2), '0'), '.') . '% of Net Profit'
        : 'Capital: cash + stock + assets';
    $fc['hint'] = $fc['code'] === 'CAPITAL' ? 'No capital recorded yet' : 'No allocation yet';
    if ($fc['code'] === 'OPERATING') {
        $operatingCard = $fc;
    } else {
        $otherCards[] = $fc;
    }
}

// CHANGED: also finds the sale a transaction belongs to (sales.transaction_id), so automatic
// sale income can be told apart from manual entries.
$sql = "SELECT transactions.*, users.names AS recorder_name, funds.name AS fund_name, linked_sale.id AS linked_sale_id
    FROM transactions
    LEFT JOIN users ON transactions.recorded_by = users.id
    LEFT JOIN funds ON transactions.fund_id = funds.id
    LEFT JOIN sales linked_sale ON linked_sale.transaction_id = transactions.id
    WHERE $visibilityWhere ORDER BY transaction_date DESC, transactions.id DESC LIMIT " . PER_PAGE . ' OFFSET ' . $offset;
$transactions = mysqli_query($conn, $sql);

$statusBadge = [
    'approved' => 'success',
    'pending' => 'warning text-dark',
    'rejected' => 'danger',
    'deleted' => 'dark', // NEW: kept for the audit trail
];
?>
<style>
    .rm-fund-card { border: 0; border-top: 4px solid var(--fund-color, #6c757d); box-shadow: 0 1px 4px rgba(0,0,0,.08); }
    .rm-fund-title { min-height: 3.6rem; }
    .rm-fund-name { font-weight: 600; font-size: 14px; line-height: 1.25; }
    .rm-fund-share { font-size: 12px; color: #6c757d; }
    .rm-fund-label { font-size: 11px; color: #6c757d; margin-top: 6px; }
    .rm-fund-balance { font-size: 1.35rem; font-weight: 700; color: #212529; white-space: nowrap; }
    .rm-fund-hint { font-size: 11px; color: #8a8f98; font-style: italic; min-height: 16px; }
    .rm-fund-stat { display: flex; justify-content: space-between; font-size: 12px; white-space: nowrap; gap: 8px; }
    .rm-fund-stat span:first-child { color: #6c757d; }
    .rm-fund-main .rm-fund-balance { font-size: 1.9rem; }
    .rm-fund-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; }
    .rm-fund-grid .k { font-size: 11px; color: #6c757d; }
    .rm-fund-grid .v { font-size: 14px; font-weight: 600; white-space: nowrap; }
</style>

<?php if (isset($_GET['success'])) { ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php } ?>
<?php if (isset($_GET['error'])) { ?>
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php } ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Transactions Management</h2>
    <div class="d-flex gap-2 align-items-center">
        <?php if (in_array(current_user_role(), ['Admin', 'Manager'], true)) { ?>
            <a href="transactions_reports.php" class="btn btn-outline-primary">Reports</a>
        <?php } ?>
        <?php if ($isAdmin || $canSeeFundReports) { ?>
        <div class="dropdown">
            <button class="btn btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">Funds</button>
            <ul class="dropdown-menu dropdown-menu-end">
                <?php if ($isAdmin) { ?>
                <li><a class="dropdown-item" href="allocate_profit.php">Allocate Net Profit</a></li>
                <li><a class="dropdown-item" href="capital_inflow.php">Add Capital</a></li>
                <?php } ?>
                <?php if ($canSeeFundReports) { ?>
                <li><a class="dropdown-item" href="fund_reports.php">Fund Reports</a></li><li><a class="dropdown-item" href="fund_analytics.php">Funds Analytics</a></li>
                <!-- NEW -->
                <li><a class="dropdown-item" href="capital_check.php">Capital Fund Check</a></li>
                <?php } ?>
            </ul>
        </div>
        <?php } ?>
        <?php if ($isAdmin) { ?><a href="audit.php" class="rm-btn rm-btn-secondary"><i class="bi bi-journal-text me-1"></i>Audit Trail</a><?php } ?>
        <a href="create.php" class="rm-btn rm-btn-primary">+ Add Transaction</a>
    </div>
</div>

<?php if ($isAdmin) { ?>
<!-- CHANGED (Task 4): the Fund cards and the Total Income / Expenses / Balance / Profit cards are for
     Administrators only. Employees see only the transactions and the actions they need. -->
<!-- RM FUND CARDS -->
<?php if ($operatingCard) { $fc = $operatingCard; ?>
<div class="card rm-fund-card rm-fund-main mb-3" style="--fund-color: <?= $fc['color']; ?>;">
    <div class="card-body">
        <div class="row g-3 align-items-center">
            <div class="col-lg-5">
                <div class="rm-fund-name"><?= htmlspecialchars($fc['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="rm-fund-share"><?= $fc['share']; ?> &middot; used for normal business expenses</div>
                <div class="rm-fund-label">Available Balance Now</div>
                <div class="rm-fund-balance">RWF <?= number_format($fc['available'], 2); ?></div>
                <div class="rm-fund-hint">
                    <?php if ($fc['pending'] > 0) { ?>Includes RWF <?= number_format($fc['pending'], 2); ?> reserved for pending approval
                    <?php } elseif ($fc['is_empty']) { echo $fc['hint']; } ?>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="rm-fund-grid">
                    <div><div class="k">This period</div><div class="v"><?= number_format((float) $fc['period_contrib'], 2); ?></div></div>
                    <div><div class="k">Contributed</div><div class="v"><?= number_format((float) $fc['total_contrib'], 2); ?></div></div>
                    <div><div class="k">Used</div><div class="v"><?= number_format((float) $fc['total_used'], 2); ?></div></div>
                    <div><div class="k">Last activity</div><div class="v"><?= $fc['last_date'] ? date('d M Y', strtotime($fc['last_date'])) : '—'; ?></div></div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php } ?>

<div class="row row-cols-1 row-cols-sm-2 row-cols-xl-4 g-3 mb-4">
    <?php foreach ($otherCards as $fc) { ?>
    <div class="col">
        <div class="card rm-fund-card h-100" style="--fund-color: <?= $fc['color']; ?>;">
            <div class="card-body">
                <div class="rm-fund-title">
                    <div class="rm-fund-name"><?= htmlspecialchars($fc['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="rm-fund-share"><?= $fc['share']; ?></div>
                </div>
                <div class="rm-fund-label">Available Balance Now</div>
                <div class="rm-fund-balance">RWF <?= number_format($fc['available'], 2); ?></div>
                <div class="rm-fund-hint">
                    <?php if ($fc['pending'] > 0) { ?>Includes <?= number_format($fc['pending'], 2); ?> reserved for pending approval
                    <?php } elseif ($fc['is_empty']) { echo $fc['hint']; } ?>
                </div>
                <hr class="my-2">
                <?php if ($fc['code'] === 'CAPITAL') { ?>
                <!-- NEW (spec section 13): what the Capital Fund is made of. -->
                <div class="rm-fund-stat"><span>Cash &amp; other</span><span><?= number_format((float) $fc['total_contrib'] - (float) $fc['total_used'], 2); ?></span></div>
                <div class="rm-fund-stat"><span>Stock value</span><span><?= number_format((float) $fc['stock_value'], 2); ?></span></div>
                <div class="rm-fund-stat"><span>Assets value</span><span><?= number_format((float) $fc['asset_value'], 2); ?></span></div>
                <div class="rm-fund-stat"><span>Last activity</span><span><?= $fc['last_date'] ? date('d M Y', strtotime($fc['last_date'])) : '—'; ?></span></div>
                <?php if ($canSeeFundReports) { ?><a href="capital_check.php" class="small">Check against real stock &amp; assets &rarr;</a><?php } ?>
                <?php } else { ?>
                <div class="rm-fund-stat"><span>This period</span><span><?= number_format((float) $fc['period_contrib'], 2); ?></span></div>
                <div class="rm-fund-stat"><span>Contributed</span><span><?= number_format((float) $fc['total_contrib'], 2); ?></span></div>
                <div class="rm-fund-stat"><span>Used</span><span><?= number_format((float) $fc['total_used'], 2); ?></span></div>
                <div class="rm-fund-stat"><span>Last activity</span><span><?= $fc['last_date'] ? date('d M Y', strtotime($fc['last_date'])) : '—'; ?></span></div>
                <?php } ?>
            </div>
        </div>
    </div>
    <?php } ?>
</div>

<div class="row mb-4">
    <div class="col-md-4">
        <div class="card border-success">
            <div class="card-body">
                <small class="text-muted">Total Income</small>
                <h4 class="text-success mb-0">RWF <?= number_format((float) $totals['income'], 2); ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-danger">
            <div class="card-body">
                <small class="text-muted">Total Expenses</small>
                <h4 class="text-danger mb-0">RWF <?= number_format((float) $totals['expense'], 2); ?></h4>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-primary">
            <div class="card-body">
                <small class="text-muted">Balance</small>
                <h4 class="text-primary mb-0">RWF <?= number_format((float) $totals['income'] - (float) $totals['expense'], 2); ?></h4>
            </div>
        </div>
    </div>
</div>

<h5 class="mb-3">Profit Overview</h5>
<div class="row mb-4">
    <div class="col-md-4">
        <div class="card border-info">
            <div class="card-body">
                <small class="text-muted">Product Profit</small>
                <h4 class="text-info mb-0">RWF <?= number_format($productProfit, 2); ?></h4>
                <small class="text-muted">Selling Price − Buying Price</small>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-warning">
            <div class="card-body">
                <small class="text-muted">Service Profit</small>
                <h4 class="text-warning mb-0">RWF <?= number_format($serviceProfit, 2); ?></h4>
                <small class="text-muted"><?= (int) round(SALES_SERVICE_PROFIT_RATE * 100); ?>% of the service amount (after discount)</small>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-primary">
            <div class="card-body">
                <small class="text-muted">Total Profit</small>
                <h4 class="text-primary mb-0">RWF <?= number_format($totalProfit, 2); ?></h4>
            </div>
        </div>
    </div>
</div>
<?php } ?>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <!-- Live-search wires up against this container: it caches this exact
             markup on page load and swaps it out for filtered results as you
             type in the topbar search box, restoring it when the box is
             cleared. The income/expense/balance summary cards above stay
             outside since they aren't search results. -->
        <div id="pageResultsContainer">
        <div class="table-responsive">
            <table class="table table-bordered table-hover bg-white mb-0">
    <tr>
        <th>Date</th>
        <th>Category</th>
        <th>Type</th>
        <th>Fund</th>
        <th>Amount</th>
        <th>Description</th>
        <th>Recorded By</th>
        <th>Status</th>
        <th>Action</th>
    </tr><?php if (mysqli_num_rows($transactions) === 0) { ?>
    <tr><td colspan="9" class="text-center text-muted py-4">No transactions found. Click "Add Transaction" to record one.</td></tr><?php } ?>
    <?php while ($transaction = mysqli_fetch_assoc($transactions)) {
        // NEW (spec section 3): only MANUAL transactions can be edited or deleted here.
        // Automatic ones (sale income, purchase orders, re-stock, asset gain/loss) belong to their
        // own module; editing them here would leave the sale, stock or fund out of step.
        $isManual = (int) $transaction['is_automatic'] === 0 && empty($transaction['linked_sale_id']);
        $isDeleted = $transaction['status'] === 'deleted';
    ?>
    <tr<?= $isDeleted ? ' class="text-muted" style="text-decoration:line-through;"' : ''; ?>><td><?= date('d M Y', strtotime($transaction['transaction_date'])); ?>
</td><td><?= htmlspecialchars($transaction['category'], ENT_QUOTES, 'UTF-8'); ?>
</td><td><span class="badge bg-<?= $transaction['transaction_type'] === 'Income' ? 'success' : 'danger'; ?>">
    <?= htmlspecialchars($transaction['transaction_type'], ENT_QUOTES, 'UTF-8'); ?></span></td>
    <td><?= htmlspecialchars($transaction['fund_name'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
    <td>RWF <?= number_format((float) $transaction['amount'], 2); ?></td>
    <td><?= htmlspecialchars($transaction['description'] ?? '', ENT_QUOTES, 'UTF-8'); ?><?php if (!empty($transaction['ref_no'])) { ?><div class="text-muted" style="font-size:11px"><?= htmlspecialchars($transaction['ref_no'], ENT_QUOTES, 'UTF-8'); ?></div><?php } // NEW (Task 8) ?></td>
    <td><?= htmlspecialchars($transaction['recorder_name'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
    <td>
        <span class="badge bg-<?= $statusBadge[$transaction['status']] ?? 'secondary'; ?>">
            <?= htmlspecialchars(ucfirst($transaction['status']), ENT_QUOTES, 'UTF-8'); ?>
        </span>
        <?php if ($transaction['status'] === 'rejected' && !empty($transaction['rejection_reason'])) { ?>
            <i class="bi bi-info-circle" title="<?= htmlspecialchars($transaction['rejection_reason'], ENT_QUOTES, 'UTF-8'); ?>"></i>
        <?php } ?>
        <?php if (!$isManual) { ?>
            <span class="badge bg-light text-muted border" title="Created automatically. Correct it at its source (the Source button shows where).">Auto</span>
        <?php } ?>
    </td>
    <td class="text-nowrap">
        <a href="view.php?id=<?= (int) $transaction['id']; ?>" class="rm-btn rm-btn-info rm-btn-sm">View</a>
        <?php if (!empty($transaction['linked_sale_id'])) { ?>
            <a href="../sales/invoice.php?id=<?= (int) $transaction['linked_sale_id']; ?>" class="rm-btn rm-btn-light rm-btn-sm">Sale</a>
        <?php } ?>
        <?php if ($isAdmin && $transaction['status'] === 'pending') { ?>
            <!-- CHANGED: Approve is a POST button (approve.php no longer accepts a plain link). -->
            <form method="POST" action="approve.php" class="d-inline" onsubmit="return confirm('Approve this transaction?')">
                <input type="hidden" name="id" value="<?= (int) $transaction['id']; ?>">
                <button type="submit" class="rm-btn rm-btn-success rm-btn-sm">Approve</button>
            </form>
            <button type="button" class="rm-btn rm-btn-danger rm-btn-sm" data-bs-toggle="modal" data-bs-target="#rejectModal<?= (int) $transaction['id']; ?>">Reject</button>

            <div class="modal fade" id="rejectModal<?= (int) $transaction['id']; ?>" tabindex="-1">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form method="POST" action="reject.php">
                            <div class="modal-header">
                                <h5 class="modal-title">Reject Transaction #<?= (int) $transaction['id']; ?></h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <input type="hidden" name="id" value="<?= (int) $transaction['id']; ?>">
                                <label class="form-label small fw-semibold text-muted">Reason (optional)</label>
                                <textarea name="reason" class="form-control" rows="3"></textarea>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="rm-btn rm-btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="rm-btn rm-btn-danger">Reject</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php } ?>
        <?php if ($isAdmin && $isManual && !$isDeleted) { ?>
         <a href="edit.php?id=<?= (int) $transaction['id']; ?>" class="rm-btn rm-btn-warning rm-btn-sm">Edit</a>
         <!-- CHANGED (Task 1): Delete opens the warning page (consequences + required reason). -->
         <a href="delete_confirm.php?id=<?= (int) $transaction['id']; ?>" class="rm-btn rm-btn-danger rm-btn-sm">Delete</a>
        <?php } elseif ($isAdmin && !$isDeleted) { ?>
         <!-- NEW (Task 1): an automatic transaction is corrected at its source; this explains where and links to it. -->
         <a href="delete_confirm.php?id=<?= (int) $transaction['id']; ?>" class="rm-btn rm-btn-light rm-btn-sm" title="Where to cancel or correct it">Source</a>
        <?php } ?>
        </td></tr><?php } ?></table></div>
        </div>
        <div id="pageResultsPagination">
        <?php render_pagination($currentPage, $totalPages); ?>
        </div>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>