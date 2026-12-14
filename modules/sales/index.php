<?php
$pageSearchScope = 'sales'; // tells the topbar search what module we're in
require '../../config/db.php';
require_role(['Admin', 'Manager', 'Employee']);
require_once __DIR__ . '/../../includes/access_control.php'; // NEW (Delegations): Delegate / DL buttons follow the permissions
require '../../includes/pagination.php';
include '../../includes/header.php'; include '../../includes/sidebar.php';

define('PER_PAGE', pagination_per_page(10)); // CHANGED: rows per page chosen in the list (10 / 20 / 50 / 100)
$role = current_user_role();
$userId = current_user_id();
$canSendSms = in_array($role, ['Admin', 'Manager'], true); // NEW: same roles as the Send SMS page

// --- Credit view filter -------------------------------------------------
$viewFilter = ($_GET['view'] ?? 'all') === 'credit' ? 'credit' : 'all';

require_once __DIR__ . '/../../includes/branch_helpers.php'; // NEW (Multi-branch): lists follow the branch selected in the top bar
$conditions = [br_scope_sql($conn, 'sales.branch_id')];
if ($role === 'Employee') {
    $conditions[] = 'sales.recorded_by = ' . (int) $userId;
}
if ($viewFilter === 'credit') {
    $conditions[] = "sales.status IN ('Credit', 'Partially Paid')";
}
$whereClause = $conditions ? (' WHERE ' . implode(' AND ', $conditions)) : '';

$currentPage = get_current_page();
$totalRows = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT COUNT(*) AS c FROM sales' . $whereClause))['c'];
$totalPages = max(1, (int) ceil($totalRows / PER_PAGE));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * PER_PAGE;

$sql = "SELECT sales.*, customers.name AS customer_name, users.names AS recorded_by_name
        FROM sales LEFT JOIN customers ON sales.customer_id = customers.id
        LEFT JOIN users ON sales.recorded_by = users.id" . $whereClause . "
        ORDER BY sales.created_at DESC LIMIT " . PER_PAGE . " OFFSET " . $offset;
$sales = mysqli_query($conn, $sql);

// --- Outstanding credit summary (always scoped by role, independent of the
// current filter, so it's visible whichever tab the user is on) ---------
$creditScopeWhere = ($role === 'Employee' ? ' AND sales.recorded_by = ' . (int) $userId : '') . br_and($conn, 'sales.branch_id');
$creditSummary = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount - amount_paid + charges_accrued - charges_paid), 0) AS balance
    FROM sales
    WHERE status IN ('Credit', 'Partially Paid')" . $creditScopeWhere));

// NEW (Customer First 3.5): the below-set-price requests with their status, approver, date and decision reason.
require_once __DIR__ . '/../../includes/price_approval.php';
pa_ensure($conn);
$priceReqs = mysqli_query($conn, "SELECT sales.id, sales.sale_date, sales.status, sales.total_amount, sales.discount_amount, sales.discount_reason, sales.discount_approved_by, sales.price_decision, sales.price_decided_at, sales.discount_approved_at, sales.price_decision_reason,
    customers.name AS customer_name, r.names AS requested_by_name, d.names AS decided_by_name FROM sales LEFT JOIN customers ON customers.id = sales.customer_id LEFT JOIN users r ON r.id = sales.discount_requested_by
    LEFT JOIN users d ON d.id = COALESCE(sales.price_decided_by, sales.discount_approved_by) WHERE sales.discount_requested_by IS NOT NULL AND sales.sale_date >= '" . date('Y-m-d', strtotime('-60 days')) . "'"
    . ($role === 'Employee' ? ' AND sales.discount_requested_by = ' . (int) $userId : '') . br_and($conn, 'sales.branch_id') . ' ORDER BY sales.id DESC LIMIT 15');
$pending = null;
$cancelRequests = null;
if (in_array($role, ['Manager', 'Admin'], true)) {
    $pending = mysqli_query($conn, "SELECT sales.*, customers.name AS customer_name, users.names AS requested_by_name FROM sales LEFT JOIN customers ON sales.customer_id = customers.id LEFT JOIN users ON sales.discount_requested_by = users.id WHERE sales.status = 'Pending Discount Approval'" . br_and($conn, 'sales.branch_id') . " ORDER BY sales.created_at");
    // CHANGED: loaded here, on its own. It used to be inside the "Awaiting Approval" card, so
    // cancellation requests were only visible when a discount/credit approval was also waiting.
    $cancelRequests = mysqli_query($conn, "SELECT sales.*, customers.name AS customer_name, users.names AS requested_by_name
        FROM sales LEFT JOIN customers ON sales.customer_id = customers.id
        LEFT JOIN users ON sales.cancel_requested_by = users.id
        WHERE sales.cancel_requested_by IS NOT NULL" . br_and($conn, 'sales.branch_id') . " ORDER BY sales.cancel_requested_at");
}

function sale_status_badge($status) {
    $map = ['Pending Discount Approval' => 'secondary', 'Paid' => 'success', 'Partially Paid' => 'warning text-dark', 'Credit' => 'danger', 'Cancelled' => 'dark'];
    $class = $map[$status] ?? 'secondary';
    return '<span class="badge bg-' . $class . '">' . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . '</span>';
}

function sale_pending_reason_badges($row) {
    $badges = [];
    if ((float) $row['discount_amount'] > 0) {
        $badges[] = '<span class="badge bg-info text-dark me-1">Discount</span>';
    }
    if ((float) $row['discount_amount'] <= 0 && empty($row['needs_credit_approval'])) { // NEW (3.5): a unit price below the set price
        $badges[] = '<span class="badge bg-warning text-dark me-1">Below set price</span>';
    }
    if (!empty($row['discount_reason'])) { $badges[] = '<div class="small text-muted">' . htmlspecialchars($row['discount_reason'], ENT_QUOTES, 'UTF-8') . '</div>'; }
    if (!empty($row['needs_credit_approval'])) {
        $badges[] = '<span class="badge bg-danger me-1">Credit &lt; 500 pts</span>';
    }
    return $badges ? implode('', $badges) : '<span class="text-muted">—</span>';
}
?>
<?php if (isset($_GET['success'])) { ?>
<div class="alert alert-success alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php } ?>
<?php if (isset($_GET['info'])) { /* NEW (spec 22) */ ?>
<div class="alert alert-info alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['info'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php } ?>
<?php if (isset($_GET['error'])) { ?>
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    <?= htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php } ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>Sales</h2>
    <div class="d-flex gap-2">
        <?php if (in_array($role, ['Admin', 'Manager'], true)) { ?>
            <a href="reports.php" class="btn btn-outline-primary">Reports</a>
            <!-- NEW (Task 6B) --><a href="category_profit.php" class="btn btn-outline-primary">Profit by Category</a>
            <?php if ($role === 'Admin') { ?><!-- NEW (Task 11) --><a href="charges.php" class="btn btn-outline-primary">Charges</a><?php } ?>
        <?php } ?>
        <a href="proformas.php" class="btn btn-outline-primary">Proformas</a><!-- NEW (Proforma) -->
        <a href="create.php" class="btn btn-primary">+ New Sale</a>
    </div>
</div>

<?php if ($pending && mysqli_num_rows($pending) > 0) { ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white"><h5 class="mb-0">Awaiting Approval</h5></div>
    <div class="card-body p-0">
        <table class="table table-bordered table-hover bg-white mb-0">
            <tr><th>Date</th><th>Customer</th><th>Requested By</th><th>Reason</th><th>Discount</th><th>Total</th><th>Action</th></tr>
            <?php while ($row = mysqli_fetch_assoc($pending)) { ?>
            <tr>
                <td><?= date('d M Y', strtotime($row['sale_date'])); ?></td>
                <td><?= htmlspecialchars($row['customer_name'] ?? 'Walk-in', ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= htmlspecialchars($row['requested_by_name'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= sale_pending_reason_badges($row); ?></td>
                <td>RWF <?= number_format($row['discount_amount'], 2); ?></td>
                <td>RWF <?= number_format($row['total_amount'], 2); ?></td>
                <td><a href="approve_discount.php?id=<?= (int) $row['id']; ?>" class="btn btn-primary btn-sm">Review</a></td>
            </tr>
            <?php } ?>
        </table>
    </div>
</div>
<?php } ?>

<?php if ($priceReqs && mysqli_num_rows($priceReqs) > 0) { ?>
<!-- NEW (Customer First 3.5): price approvals (selling below the set price) -->
<details class="card border-0 shadow-sm mb-4" <?= $role === 'Employee' ? 'open' : ''; ?>><summary class="card-header bg-white"><h5 class="mb-0 d-inline">Price approvals <span class="small text-muted fw-normal">(below the set price, last 60 days)</span></h5></summary>
    <div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-hover bg-white mb-0 small">
        <tr><th>Sale</th><th>Customer</th><th>Requested by</th><th>Reason</th><th class="text-end">Total</th><th>Status</th><th>Decision</th></tr>
        <?php while ($row = mysqli_fetch_assoc($priceReqs)) { [$pl, $pc] = pa_status($row); ?>
        <tr><td><a href="<?= $row['status'] === 'Pending Discount Approval' && $role !== 'Employee' ? 'approve_discount.php' : 'invoice.php'; ?>?id=<?= (int) $row['id']; ?>">#<?= (int) $row['id']; ?></a> <span class="text-muted"><?= date('d M', strtotime($row['sale_date'])); ?></span></td>
            <td><?= htmlspecialchars($row['customer_name'] ?? 'Walk-in', ENT_QUOTES, 'UTF-8'); ?></td><td><?= htmlspecialchars($row['requested_by_name'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
            <td><?= htmlspecialchars($row['discount_reason'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td><td class="text-end"><?= number_format($row['total_amount'], 0); ?></td>
            <td><?php if ($pl) { ?><span class="badge bg-<?= $pc; ?><?= $pc === 'warning' ? ' text-dark' : ''; ?>"><?= $pl; ?></span><?php } ?></td>
            <td><?= $row['status'] !== 'Pending Discount Approval' && $row['decided_by_name'] ? htmlspecialchars($row['decided_by_name'], ENT_QUOTES, 'UTF-8') . ' · ' . date('d M Y', strtotime((string) ($row['price_decided_at'] ?: $row['discount_approved_at']))) . ($row['price_decision_reason'] ? '<div class="text-muted">' . htmlspecialchars($row['price_decision_reason'], ENT_QUOTES, 'UTF-8') . '</div>' : '') : '—'; ?></td></tr>
        <?php } ?>
    </table></div></div></details>
<?php } ?>

<?php if ($cancelRequests && mysqli_num_rows($cancelRequests) > 0) { ?>
<!-- CHANGED: its own card, shown whenever there are cancellation requests. -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white"><h5 class="mb-0">Pending Cancellation Requests</h5></div>
    <div class="card-body p-0">
        <table class="table table-bordered table-hover bg-white mb-0">
            <tr><th>Date</th><th>Customer</th><th>Requested By</th><th>Reason</th><th>Total</th><th>Action</th></tr>
            <?php while ($row = mysqli_fetch_assoc($cancelRequests)) { ?>
            <tr>
                <td><?= date('d M Y', strtotime($row['sale_date'])); ?></td>
                <td><?= htmlspecialchars($row['customer_name'] ?? 'Walk-in', ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= htmlspecialchars($row['requested_by_name'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= htmlspecialchars($row['cancel_request_reason'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                <td>RWF <?= number_format($row['total_amount'], 2); ?></td>
                <td><a href="review_cancel_request.php?id=<?= (int) $row['id']; ?>" class="btn btn-primary btn-sm">Review</a></td>
            </tr>
            <?php } ?>
        </table>
    </div>
</div>
<?php } ?>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div class="btn-group" role="group" aria-label="Sales view filter">
                <a href="?view=all" class="btn btn-sm <?= $viewFilter === 'all' ? 'btn-primary' : 'btn-outline-primary'; ?>">All Sales</a>
                <a href="?view=credit" class="btn btn-sm <?= $viewFilter === 'credit' ? 'btn-danger' : 'btn-outline-danger'; ?>">
                    Credit Only<?= $creditSummary['cnt'] > 0 ? ' (' . (int) $creditSummary['cnt'] . ')' : ''; ?>
                </a>
            </div>
            <div class="text-end">
                <span class="text-muted">Outstanding credit:</span>
                <strong class="<?= $creditSummary['balance'] > 0 ? 'text-danger' : 'text-success'; ?>">
                    RWF <?= number_format($creditSummary['balance'], 2); ?>
                </strong>
                <?php if ($canSendSms && $creditSummary['cnt'] > 0) { ?>
                <!-- NEW: one click to remind every customer who owes money (each gets their own amount). -->
                <a href="../sms/sms_compose.php?group=credit&template=credit" class="btn btn-sm btn-outline-primary ms-2"><i class="bi bi-chat-dots me-1"></i>SMS all who owe</a>
                <?php } ?>
            </div>
        </div>
    </div>
    <div class="card-body p-0">
        <!-- Live-search wires up against this container: it caches this exact
             markup on page load and swaps it out for filtered results as you
             type in the topbar search box, restoring it when the box is
             cleared. The discount/cancel-approval panels above are separate
             management widgets, not search results, so they stay outside. -->
        <div id="pageResultsContainer">
        <div class="table-responsive">
        <table class="table table-bordered table-hover bg-white mb-0">
            <tr>
                <th>Date</th>
                <th>Customer</th>
                <th>Recorded By</th>
                <th>Payment</th>
                <th>Total</th>
                <th>Paid</th>
                <th>Balance</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
            <?php if (mysqli_num_rows($sales) === 0) { ?>
                <tr><td colspan="9" class="text-center text-muted py-4">
                    <?= $viewFilter === 'credit' ? 'No outstanding credit sales.' : 'No sales recorded yet.'; ?>
                </td></tr>
            <?php } ?>
            <?php
            // NEW (Delegations): delegations of the sales on this page, and lines that still need (or may use) an RM Tasker.
            $dlBySale = []; $dlNeed = [];
            try {
                $dlSaleRows = mysqli_fetch_all(mysqli_query($conn, $sql), MYSQLI_ASSOC); // the same page of sales
                $dlIds = implode(',', array_map(function ($r) { return (int) $r['id']; }, $dlSaleRows)) ?: '0';
                if (access_can('delegations.view', $conn) && ($dlT = mysqli_query($conn, "SHOW TABLES LIKE 'dl_delegations'")) && mysqli_num_rows($dlT)) {
                    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, sale_id, status FROM dl_delegations WHERE sale_id IN ($dlIds) AND status NOT IN ('Cancelled', 'Reassigned')"), MYSQLI_ASSOC) as $dlR) { $dlBySale[(int) $dlR['sale_id']][] = $dlR; }
                    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT si.sale_id FROM sale_items si JOIN dl_offering_settings o ON o.product_id = si.product_id
                        WHERE si.sale_id IN ($dlIds) AND (o.fulfilment = 'External Only' OR (o.fulfilment = 'Delegatable' AND o.delegation_allowed = 1))
                        AND NOT EXISTS (SELECT 1 FROM dl_delegations d WHERE d.sale_item_id = si.id AND d.status NOT IN ('Cancelled', 'Reassigned', 'Rejected'))"), MYSQLI_NUM) as [$dlS]) { $dlNeed[(int) $dlS] = true; }
                    // NEW (delivery status): a service RISE MOTIVE already delivered itself is no longer offered for delegation
                    require_once __DIR__ . '/../../includes/dl_delivery.php';
                    $dlState = dld_states($conn, array_map(function ($r) { return (int) $r['id']; }, $dlSaleRows)); $dlHasSvc = [];
                    $dlNeed = [];
                    foreach ($dlState as $st) { $dlHasSvc[$st['sale_id']] = true; if ($st['state'] === 'open') { $dlNeed[$st['sale_id']] = true; } }
                }
            } catch (Throwable $e) { error_log('sales delegations: ' . $e->getMessage()); $dlBySale = []; $dlNeed = []; }
            ?>
            <?php while ($sale = mysqli_fetch_assoc($sales)) {
                // CHANGED: the balance includes unpaid overdue charges.
                $balance = (float) $sale['total_amount'] - (float) $sale['amount_paid'] + (float) ($sale['charges_accrued'] ?? 0) - (float) ($sale['charges_paid'] ?? 0);
                $owes = in_array($sale['status'], ['Credit', 'Partially Paid'], true);
            ?>
            <tr>
                <td><?= date('d M Y', strtotime($sale['sale_date'])); ?></td>
                <td><?= htmlspecialchars($sale['customer_name'] ?? 'Walk-in', ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= htmlspecialchars($sale['recorded_by_name'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
                <td><?= htmlspecialchars($sale['payment_method'], ENT_QUOTES, 'UTF-8'); ?></td>
                <td>RWF <?= number_format($sale['total_amount'], 2); ?></td>
                <td>RWF <?= number_format($sale['amount_paid'], 2); ?></td>
                <td><?php if ($balance > 0) { ?>
                        <span class="text-danger fw-semibold">RWF <?= number_format($balance, 2); ?></span>
                    <?php } else { ?>
                        <span class="text-muted">—</span>
                    <?php } ?>
                </td>
                <td><?= sale_status_badge($sale['status']); ?></td>
                <td class="text-nowrap sl-actions"><?php /* CHANGED (spec 22): Invoice, Pay and SMS stay in view; every other action is in the ⋮ menu */
                    $sid = (int) $sale['id']; $more = [];
                    foreach ($dlBySale[$sid] ?? [] as $dlR) { $more[] = ['../delegations/view.php?id=' . (int) $dlR['id'], 'bi-people', 'Delegation DL' . str_pad((string) (int) $dlR['id'], 6, '0', STR_PAD_LEFT) . ' (' . $dlR['status'] . ')', '']; }
                    if (!empty($dlNeed[$sid]) && $sale['status'] !== 'Cancelled' && access_can('delegations.create', $conn)) { $more[] = ['../delegations/new.php?sale=' . $sid, 'bi-person-plus', 'Delegate to an RM Tasker', 'text-primary fw-semibold']; }
                    if (!empty($dlHasSvc[$sid])) { $more[] = ['delivery.php?sale=' . $sid, 'bi-truck', 'Delivery of the services', '']; }
                    if ($canSendSms && !empty($sale['payment_deadline'])) { $more[] = ['ledger.php?id=' . $sid, 'bi-journal-text', 'Credit ledger', '']; }
                    $cancelNote = '';
                    if (in_array($sale['status'], ['Credit', 'Partially Paid', 'Paid'], true)) {
                        if (in_array($role, ['Admin', 'Manager'], true)) {
                            if (!empty($sale['cancel_requested_by'])) { $more[] = ['review_cancel_request.php?id=' . $sid, 'bi-exclamation-circle', 'Review cancel request', 'text-danger fw-semibold']; $cancelNote = 'Cancel requested'; }
                            else { $more[] = ['cancel.php?id=' . $sid, 'bi-x-circle', 'Cancel sale', 'text-danger']; }
                        } elseif (!empty($sale['cancel_requested_by'])) { $cancelNote = 'Cancel requested'; }
                        else { $more[] = ['request_cancel.php?id=' . $sid, 'bi-x-circle', 'Request cancel', 'text-danger']; }
                    } ?>
                    <a href="invoice.php?id=<?= $sid; ?>" target="_blank" class="btn btn-outline-primary btn-sm">Invoice</a>
                    <?php if ($owes) { ?><a href="pay_credit.php?id=<?= $sid; ?>" class="btn btn-outline-success btn-sm">Pay</a><?php } ?>
                    <?php if ($owes && $canSendSms && !empty($sale['customer_id'])) { ?><a href="../sms/sms_compose.php?group=customer&id=<?= (int) $sale['customer_id']; ?>&template=credit" class="btn btn-outline-primary btn-sm" title="Send an SMS reminder to this customer"><i class="bi bi-chat-dots"></i> SMS</a><?php } ?>
                    <?php if ($more || $cancelNote) { $needs = !empty($dlNeed[$sid]) && $sale['status'] !== 'Cancelled' || $cancelNote !== ''; ?>
                    <div class="dropdown d-inline-block">
                        <button type="button" class="btn btn-sm btn-light border sl-more<?= $needs ? ' sl-more-flag' : ''; ?>" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" title="More actions" aria-label="More actions for sale RM<?= str_pad((string) $sid, 6, '0', STR_PAD_LEFT); ?>"><span aria-hidden="true" style="font-weight:700;letter-spacing:0">⋮</span></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm" style="font-size:.85rem">
                            <?php if ($cancelNote) { ?><li><span class="dropdown-item-text text-muted small"><i class="bi bi-hourglass-split"></i> <?= htmlspecialchars($cancelNote, ENT_QUOTES, 'UTF-8'); ?></span></li><?php } ?>
                            <?php foreach ($more as [$href, $icon, $label, $cls]) { ?><li><a class="dropdown-item <?= $cls; ?>" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>"><i class="bi <?= $icon; ?> me-2"></i><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></a></li><?php } ?>
                        </ul>
                    </div>
                    <?php } ?>
                </td>
            </tr>
            <?php } ?>
        </table>
        </div>
        </div>
        <div id="pageResultsPagination">
        <?php render_pagination($currentPage, $totalPages, $viewFilter === 'credit' ? ['view' => 'credit'] : []); ?>
        </div>
    </div>
</div>

<style>.sl-actions .btn{margin:1px 0}.sl-more{padding:.15rem .45rem;line-height:1.2}.sl-more-flag{position:relative}.sl-more-flag::after{content:'';position:absolute;top:2px;right:2px;width:7px;height:7px;border-radius:50%;background:#E8590C}</style>
<?php include '../../includes/footer.php'; ?>