<?php
$currentPath = $_SERVER['REQUEST_URI'] ?? '';
function navActive($segment, $currentPath) {
    return str_contains($currentPath, $segment) ? 'active' : '';
}
$userName = $_SESSION['user_name'] ?? 'Admin';
$initials = strtoupper(substr($userName, 0, 1) . (strpos($userName, ' ') !== false ? substr($userName, strpos($userName, ' ') + 1, 1) : ''));
// Profile photo (optional). Falls back to the icon when none is set.
$userPhotoUrl = null;
try {
    $photoUserId = current_user_id();
    $photoStmt = mysqli_prepare($conn, 'SELECT photo FROM users WHERE id = ?');
    mysqli_stmt_bind_param($photoStmt, 'i', $photoUserId);
    mysqli_stmt_execute($photoStmt);
    $photoRow = mysqli_fetch_assoc(mysqli_stmt_get_result($photoStmt));
    if (!empty($photoRow['photo'])) {
        $userPhotoUrl = BASE_URL . '/assets/uploads/users/' . rawurlencode(basename($photoRow['photo']));
    }
} catch (Throwable $photoError) { // FIXED: not $e (pages use $e)
    $userPhotoUrl = null; // photo column not added yet
}
?>

<!-- CHANGED (Task 5): NO yellow anywhere in MY MOTIVE. Every Bootstrap "warning" style (buttons, outline buttons,
     badges, alerts, text, backgrounds, borders, table rows) uses the approved colours only: blue, with white or
     black text. It applies to every page that has the sidebar, including pages not edited one by one. -->
<style>
    :root { --rm-warning-badge: #1E2FE0; --rm-blue: #1E2FE0; --rm-blue-light: #EEF3FF; --rm-black: #1E2333; }
    .badge.bg-warning, .badge.bg-warning.text-dark { background-color: var(--rm-warning-badge) !important; color: #FFFFFF !important; }
    .btn-warning, .rm-btn-warning, .btn-warning:focus, .rm-btn-warning:focus {
        background-color: var(--rm-blue) !important; border-color: var(--rm-blue) !important; color: #FFFFFF !important; }
    .btn-warning:hover, .rm-btn-warning:hover { background-color: #1726B8 !important; border-color: #1726B8 !important; color: #FFFFFF !important; }
    .btn-outline-warning { color: var(--rm-blue) !important; border-color: var(--rm-blue) !important; background-color: #FFFFFF !important; }
    .btn-outline-warning:hover { color: #FFFFFF !important; background-color: var(--rm-blue) !important; }
    .alert-warning { background-color: var(--rm-blue-light) !important; border-color: #C7D2FE !important; color: var(--rm-black) !important; }
    .text-warning { color: var(--rm-blue) !important; }
    .bg-warning:not(.badge) { background-color: var(--rm-blue-light) !important; color: var(--rm-black) !important; }
    .border-warning { border-color: var(--rm-blue) !important; }
    .table-warning, .table-warning > td, .table-warning > th { --bs-table-bg: var(--rm-blue-light); background-color: var(--rm-blue-light) !important; }
</style>
<?php
require_once __DIR__ . '/rm_org.php';
$rmCompactUi = rm_is_rise_motive(); // Task 5: RISE MOTIVE only (other organizations keep their interface)
if ($rmCompactUi) { ?>
<!-- NEW (Task 5): compact, consistent action buttons and a responsive layout on every page (RISE MOTIVE only). -->
<style>
    td .rm-btn, td .btn, .rm-btn-sm, .btn-sm {
        padding: .28rem .6rem !important; font-size: .8125rem !important; line-height: 1.25 !important;
        min-height: 32px; border-radius: 8px !important; display: inline-flex; align-items: center; gap: .25rem; }
    td .rm-btn i, td .btn i { font-size: .85rem; }
    td.text-nowrap > * + *, td > form.d-inline + *, td > a + a { margin-left: 4px; }
    td form.d-inline { display: inline-flex !important; }
    .rm-btn { padding: .5rem 1rem; font-size: .9rem; }
    .rm-actions-menu .dropdown-item { cursor: pointer; font-size: .875rem; padding: .45rem 1rem; }
    .rm-actions-menu form { margin: 0; }
    .rm-kebab { min-width: 36px; min-height: 34px; }
    @media (max-width: 767.98px) {
        .content h2 { font-size: 1.35rem; }
        .content .d-flex.justify-content-between { flex-wrap: wrap; gap: .5rem; }
        .content .d-flex.justify-content-between > .d-flex { flex-wrap: wrap; }
        .rm-modal { width: calc(100% - 16px) !important; max-width: none !important; }
        .rm-modal-body { padding: 14px !important; }
        .card-body.p-4 { padding: 1rem !important; }
        .table { font-size: .85rem; }
    }
</style>
<?php } ?>

<div class="sidebar">

    <h3>
        <img src="<?= BASE_URL ?>/assets/images/logo.jpg"
             alt="Rise Motive Logo"
             style="width:36px; height:36px; object-fit:contain; vertical-align:middle; margin-right:8px; border-radius:8px;">
        MY MOTIVE
    </h3>

    <?php ob_start(); // NEW (Task II): links the employee may not open are removed below ?>
    <a href="../dashboard/index.php" class="<?= navActive('dashboard', $currentPath) ?>">
        <i class="bi bi-house-door-fill"></i> Dashboard
    </a>

    <?php
    // NEW (Task 1): Internal Communication, with the number of unread messages.
    $commUnread = 0;
    try { require_once __DIR__ . '/comm_helpers.php'; $commUnread = comm_unread_total($conn, (int) current_user_id(), current_user_role()); }
    catch (Throwable $commError) { $commUnread = 0; }
    ?>
    <?php require_once __DIR__ . '/rm_org.php'; if (rm_feature_enabled('digital_library')) { ?>
    <!-- NEW (Task 1): RM Digital Library (RISE MOTIVE only) -->
    <a href="../library/index.php" class="<?= navActive('/library/', $currentPath) ?>">
        <i class="bi bi-journal-bookmark-fill"></i> RM Digital Library
    </a>
    <?php } ?>
    <!-- NEW (Task 10): SMS Management (templates, rules, delivery log, usage and costs) -->
    <a href="../sms/index.php" class="<?= navActive('/sms/', $currentPath) ?>">
        <i class="bi bi-chat-square-text"></i> SMS Management
    </a>
    <a href="../messages/index.php" class="<?= navActive('/messages/', $currentPath) ?>">
        <i class="bi bi-chat-dots-fill"></i> Messages
        <?php if ($commUnread > 0) { ?><span class="badge rounded-pill ms-1" style="background:#E24B4A;"><?= $commUnread > 99 ? '99+' : $commUnread; ?></span><?php } ?>
    </a>

    <?php if (current_user_role() === 'Admin') { ?>
    <a href="../departments/index.php" class="<?= navActive('departments', $currentPath) ?>">
        <i class="bi bi-building"></i> Departments
    </a>
    <?php } ?>

    <?php if (current_user_role() === 'Admin') { ?>
    <a href="../users/index.php" class="<?= navActive('users', $currentPath) ?>">
        <i class="bi bi-people-fill"></i> Employees
    </a>
    <?php } ?>

    <?php if (current_user_role() === 'Admin') { ?>
    <!-- NEW (Task 3): Admin-managed categories (expense categories, asset types, leave types ...) -->
    <a href="../categories/index.php" class="<?= navActive('/categories/', $currentPath) ?>">
        <i class="bi bi-tags-fill"></i> Categories
    </a>
    <!-- NEW (Task II): centralized employee access management -->
    <a href="../access/index.php" class="<?= navActive('/access/', $currentPath) ?>">
        <i class="bi bi-shield-lock-fill"></i> Roles &amp; Permissions
    </a>
    <?php } ?>

    <a href="../attendance/index.php" class="<?= navActive('attendance', $currentPath) ?>">
        <i class="bi bi-calendar-check"></i> Attendance
    </a>

    <a href="../leave/index.php" class="<?= navActive('leave', $currentPath) ?>">
        <i class="bi bi-calendar-plus"></i> Leave Requests
    </a>

    <!-- NEW (Task 5): every employee's ID card and field authorization letters -->
    <a href="../staffdocs/id_card.php" class="<?= navActive('/staffdocs/', $currentPath) ?>">
        <i class="bi bi-person-vcard"></i> My ID &amp; Authorizations
    </a>

    <!-- NEW: MULTI-BRANCH MANAGEMENT -->
    <a href="../branches/index.php" class="<?= navActive('/branches/', $currentPath) ?>">
        <i class="bi bi-diagram-3"></i> Branch Management
    </a>

    <!-- NEW: WORK TIMETABLE (schedules, breaks, lost time, reminders) -->
    <a href="../timetable/my.php" class="<?= navActive('/timetable/', $currentPath) ?>">
        <i class="bi bi-clock-history"></i> Work Timetable
    </a>

    <a href="../projects/index.php" class="<?= navActive('projects', $currentPath) ?>">
        <i class="bi bi-folder-fill"></i> RM Targets
    </a>

    <a href="../tasks/index.php" class="<?= navActive('tasks', $currentPath) ?>">
        <i class="bi bi-check2-square"></i> Tasks
    </a>

    <a href="../transactions/index.php" class="<?= navActive('transactions', $currentPath) ?>">
        <i class="bi bi-cash-stack"></i> Transactions
    </a>

    <!-- NEW: Financial Accounts (where the money is held: banks, mobile money, cash) -->
    <?php require_once __DIR__ . '/access_control.php'; if (access_can('fin_accounts.view', $conn)) { ?>
    <a href="../fin_accounts/index.php" class="<?= navActive('/fin_accounts/', $currentPath) ?>">
        <i class="bi bi-bank"></i> Financial Accounts
    </a>
    <?php } ?>
    <?php if (access_can('tax.view', $conn)) { // NEW (Task 1) ?>
    <a href="../tax/index.php" class="<?= navActive('/tax/', $currentPath) ?>">
        <i class="bi bi-percent"></i> Tax Intelligence
    </a>
    <?php } ?>

    <a href="../products/index.php" class="<?= navActive('products', $currentPath) ?>">
        <i class="bi bi-box-seam"></i> RM Offerings
    </a>

    <?php if (in_array(current_user_role(), ['Admin', 'Manager'], true)) { ?>
    <a href="../purchase_orders/index.php" class="<?= navActive('purchase_orders', $currentPath) ?>">
        <i class="bi bi-clipboard-check"></i> Purchase Orders
    </a>
    <?php } ?>

    <?php if (in_array(current_user_role(), ['Admin', 'Manager'], true)) { ?>
    <a href="../business_parties/index.php" class="<?= navActive('business_parties', $currentPath) ?>">
        <i class="bi bi-briefcase-fill"></i> Business Parties
    </a>
    <?php } ?>

    <a href="../customers/index.php" class="<?= navActive('customers', $currentPath) ?>">
        <i class="bi bi-person-lines-fill"></i> Customers
    </a>
    <?php if (rm_feature_enabled('customer_loans')) { ?>
    <!-- RM Credit Hub (formerly RM Loan Management; customer loans, RISE MOTIVE only) -->
    <a href="../rm_loans/index.php" class="<?= navActive('/rm_loans/', $currentPath) ?>">
        <i class="bi bi-cash-coin"></i> RMC - Credit Hub
    </a>
    <?php } ?>
    <?php if (rm_feature_enabled('customer_invest')) { ?>
    <!-- RM Investors Hub (formerly RM Investment Management; RISE MOTIVE only) -->
    <a href="../rm_invest/index.php" class="<?= navActive('/rm_invest/', $currentPath) ?>">
        <i class="bi bi-graph-up-arrow"></i> RMC - Investors Hub
    </a>
    <?php } ?>
    <?php if (rm_feature_enabled('customer_portal')) { ?>
    <!-- NEW (Task 2): RM Customer Portal, staff side (RISE MOTIVE only) -->
    <a href="../portal/index.php" class="<?= navActive('/modules/portal/', $currentPath) ?>">
        <i class="bi bi-person-badge"></i> Customer Portal
    </a>
    <?php } ?>

    <a href="../sales/index.php" class="<?= navActive('sales', $currentPath) ?>">
        <i class="bi bi-cart-check-fill"></i> Sales
    </a>
    <!-- NEW: every Digital Payment (MTN MoMo), and the ones that need attention -->
    <a href="../sales/digital_payments.php" class="<?= navActive('digital_payments', $currentPath) ?>">
        <i class="bi bi-phone-fill"></i> Digital Payments
    </a>
    <?php /* CHANGED: Company Loans & Investment Intelligence (corporate borrowing); kept apart from RM Credit Hub (customer lending) */
    // FIXED: own variable names here (pages use $e as their HTML-escape function) and access_control loaded explicitly
    $liShow = current_user_role() === 'Admin'; $liView = $liShow;
    try { require_once __DIR__ . '/access_control.php'; if (isset($conn)) { $liView = $liView || access_can('loan_intel.view', $conn); $liShow = $liView || access_can('loan_intel.propose', $conn); } } catch (Throwable $liMenuError) { error_log('loan menu: ' . $liMenuError->getMessage()); }
    if ($liShow) { ?>
    <a href="<?= $liView ? '../loan_intel/index.php' : '../loan_intel/proposals.php'; ?>" class="<?= (strpos($currentPath, '/modules/loans/') !== false || strpos($currentPath, '/loan_intel/') !== false) ? 'active' : '' ?>">
    <i class="bi bi-bank"></i> RM Loan Intelligence
     </a>
    <?php }
    // NEW: RM Learning Centre (courses, public website, admissions, students)
    $lcView = false; $lcAdm = false; $lcTeach = false;
    try { if (isset($conn)) { $lcView = access_can('learning.view', $conn); $lcAdm = access_can('learning.admissions', $conn) || access_can('learning.courses', $conn) || access_can('learning.academic', $conn); } } catch (Throwable $lcMenuError) { error_log('learning menu: ' . $lcMenuError->getMessage()); }
    // NEW (stage 2): instructors (employees or external with a sign-in) see the menu for their own classes
    if (!$lcView && !$lcAdm && isset($conn) && !empty($_SESSION['user_id'])) { try { $lcTeach = (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM lc_instructors WHERE user_id = " . (int) $_SESSION['user_id'] . " AND status = 'Active'")); } catch (Throwable $lcMenuError) { $lcTeach = false; } }
    // NEW (stage 4): internship officers and supervisors of interns
    $lcIntern = false;
    if (!$lcView && !$lcAdm && !$lcTeach && isset($conn) && !empty($_SESSION['user_id'])) { try { $lcIntern = access_can('learning.internship', $conn) || access_can('learning.accommodation', $conn) || (bool) mysqli_fetch_row(mysqli_query($conn, 'SELECT 1 FROM lc_int_apps WHERE supervisor_user_id = ' . (int) $_SESSION['user_id'] . ' LIMIT 1')); } catch (Throwable $lcMenuError) { $lcIntern = false; } }
    if ($lcView || $lcAdm || $lcTeach || $lcIntern) { ?>
    <a href="<?= $lcView ? '../learning/index.php' : ($lcTeach || access_can('learning.academic', $conn) ? '../learning/classes.php' : ($lcIntern ? (access_can('learning.accommodation', $conn) && !access_can('learning.internship', $conn) ? '../learning/accommodation.php' : '../learning/internships.php') : '../learning/applications.php')); ?>" class="<?= strpos($currentPath, '/modules/learning/') !== false ? 'active' : '' ?>">
    <i class="bi bi-mortarboard"></i> RM Learning Centre
    </a>
    <?php } ?>
     <?php if (current_user_role() === 'Admin') { ?>
      <a href="../asset_management/index.php" class="<?= navActive('asset_management', $currentPath) ?>">
      <i class="bi bi-building-gear"></i> Assets
     </a>
   <?php } ?>
    <!-- NEW: RM Customer First (customer requests: explore every solution, escalate, record the outcome) -->
    <?php require_once __DIR__ . '/access_control.php'; if (access_can('customer_first.record', $conn)) { ?>
    <a href="../customer_first/<?= access_can('customer_first.manage', $conn) ? 'index' : 'new'; ?>.php" class="<?= navActive('/customer_first/', $currentPath) ?>">
        <i class="bi bi-person-heart"></i> RM Customer First
    </a>
    <?php } ?>
    <!-- NEW: Staff Dashboard Cards Management (the rotating area on the Dashboard) -->
    <?php if (access_can('staff_cards.manage', $conn) || access_can('staff_cards.approve', $conn) || access_can('staff_cards.settings', $conn)) { ?>
    <a href="../staff_cards/index.php" class="<?= navActive('/staff_cards/', $currentPath) ?>">
        <i class="bi bi-collection-play"></i> Staff Dashboard Cards
    </a>
    <?php } ?>
    <!-- NEW: Delegations & RM Taskers -->
    <?php if (access_can('delegations.view', $conn)) { ?>
    <a href="../delegations/index.php" class="<?= navActive('/delegations/', $currentPath) ?>">
        <i class="bi bi-people"></i> Delegations
    </a>
    <?php } ?>
    <!-- NEW: RM SkillBank (skills profiles, verification, workforce capability) -->
    <?php if (access_can('skillbank.view', $conn)) { ?>
    <a href="../skillbank/index.php" class="<?= navActive('/skillbank/', $currentPath) ?>">
        <i class="bi bi-patch-check"></i> RM SkillBank
    </a>
    <?php } ?>
    <!-- NEW (Phase 5): Service Agreements -->
    <?php if (access_can('agreements.view', $conn)) { ?>
    <a href="../agreements/index.php" class="<?= navActive('/agreements/', $currentPath) ?>">
        <i class="bi bi-file-earmark-check"></i> Service Agreements
    </a>
    <?php } ?>
    <!-- NEW: Business Insights (cross-module recommendations) -->
    <?php if (access_can('insights.view', $conn)) { ?>
    <a href="../insights/index.php" class="<?= navActive('/insights/', $currentPath) ?>">
        <i class="bi bi-lightbulb"></i> Business Insights
    </a>
    <?php } ?>
    <!-- NEW: Document Templates (certificates, letters, agreements) -->
    <?php if (access_can('doc_templates.view', $conn)) { ?>
    <a href="../doc_templates/index.php" class="<?= navActive('/doc_templates/', $currentPath) ?>">
        <i class="bi bi-file-earmark-richtext"></i> Document Templates
    </a>
    <?php } ?>
    <!-- NEW: one Audit Trail across the four tasks -->
    <?php if (access_can('audit_trail.view', $conn)) { ?>
    <a href="../audit_trail/index.php" class="<?= navActive('/audit_trail/', $currentPath) ?>">
        <i class="bi bi-journal-check"></i> Audit Trail
    </a>
    <?php } ?>
    <!-- NEW: Financial Reconciliation (Balance Sheet, funds and accounts compared record by record) -->
    <?php if (access_can('finance_recon.view', $conn)) { ?>
    <a href="../finance_recon/index.php" class="<?= navActive('/finance_recon/', $currentPath) ?>">
        <i class="bi bi-clipboard2-check"></i> Financial Reconciliation
    </a>
    <?php } ?>
    <!-- NEW: RM Market Insights (customer requests, demand analysis, new product discovery) -->
    <?php require_once __DIR__ . '/access_control.php'; if (access_can('market.view', $conn)) { ?>
    <a href="../market/index.php" class="<?= navActive('/market/', $currentPath) ?>">
        <i class="bi bi-lightbulb"></i> RM Market Insights
    </a>
    <?php } ?>
    <!-- NEW: Marketing & Growth -->
    <a href="../marketing/index.php" class="<?= navActive('/marketing/', $currentPath) ?>">
        <i class="bi bi-megaphone"></i> Marketing &amp; Growth
    </a>
    <!-- NEW: Budget & Fund Control (budgets, reserved funds, transfers, budget vs actual) -->
    <a href="../budget/index.php" class="<?= navActive('/budget/', $currentPath) ?>">
        <i class="bi bi-wallet2"></i> Budget &amp; Fund Control
    </a>
    <?php if (rm_feature_enabled('kpi')) { ?>
    <!-- NEW (Task 4): Performance & KPI Management (RISE MOTIVE only) -->
    <a href="../kpi/index.php" class="<?= navActive('/kpi/index', $currentPath) ?>">
        <i class="bi bi-speedometer2"></i> Performance &amp; KPIs
    </a>
    <a href="../kpi/my.php" class="<?= navActive('/kpi/my', $currentPath) ?>">
        <i class="bi bi-person-check"></i> My Performance
    </a>
    <?php } ?>
    <?php if (rm_feature_enabled('forecasting')) { ?>
    <!-- NEW (Task 3): RM Business Forecasting (RISE MOTIVE only) -->
    <a href="../forecasting/index.php" class="<?= navActive('/forecasting/', $currentPath) ?>">
        <i class="bi bi-graph-up"></i> RM Forecasting
    </a>
    <?php } ?>
    <?php if (in_array(current_user_role(), ['Admin', 'Manager'], true)) { ?>
    <!-- NEW: Financial Reports module (Profit & Loss, Balance Sheet, ...) -->
    <a href="../financial_reports/index.php" class="<?= navActive('financial_reports', $currentPath) ?>">
        <i class="bi bi-graph-up-arrow"></i> Financial Reports
    </a>
    <?php } ?>

    <?php if (current_user_role() === 'Admin') { ?>
    <a href="../payroll/index.php" class="<?= navActive('payroll', $currentPath) ?>">
        <i class="bi bi-wallet2"></i> Payroll
    </a>
    <?php } else { ?>
    <a href="../payroll/my.php" class="<?= navActive('payroll', $currentPath) ?>">
        <i class="bi bi-wallet2"></i> My Payslips
    </a>
    <?php } ?>

    <a href="../notifications/index.php" class="<?= navActive('notifications', $currentPath) ?>">
        <i class="bi bi-bell-fill"></i> Notifications
    </a>

    <?php
    $menuHtml = ob_get_clean();
    try { require_once __DIR__ . '/access_control.php'; echo access_filter_menu($menuHtml); } // works even before config/db.php loads it
    catch (Throwable $accessError) { echo $menuHtml; }
    ?>

    <div style="border-top:1px solid rgba(255,255,255,.08); margin:14px 10px 10px; padding-top:14px;">

        <div style="display:flex; align-items:center; gap:10px; padding:0 22px 12px;">
            <div style="width:34px; height:34px; border-radius:50%; background:var(--accent-blue); color:#fff; display:flex; align-items:center; justify-content:center; font-size:13px; font-weight:600; flex-shrink:0; overflow:hidden;">
            <?php if ($userPhotoUrl) { ?>
            <img src="<?= htmlspecialchars($userPhotoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" style="width:100%; height:100%; object-fit:cover; display:block;">
            <?php } else { ?>
           <?= htmlspecialchars($initials ?: 'A', ENT_QUOTES, 'UTF-8'); ?>
          <?php } ?>
               </div>
            <div style="min-width:0;">
                <div style="color:#fff; font-size:13px; font-weight:500; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                    <?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div style="color:rgba(255,255,255,.5); font-size:11px;">Signed in</div>
            </div>
        </div>

        <a href="../../logout.php" style="color:rgba(255,255,255,.6);">
            <i class="bi bi-box-arrow-right"></i> Logout
        </a>

    </div>

</div>

<div class="content">

    <div class="topbar">
        <button class="menu-toggle-btn" onclick="toggleSidebar()" aria-label="Toggle menu">
            <i class="bi bi-list"></i>
        </button>
        <?php $searchScope = $pageSearchScope ?? 'all'; ?>
        <form class="topbar-search" method="GET" action="../search/index.php" id="topbarSearchForm" autocomplete="off">
            <i class="bi bi-search"></i>
            <input type="hidden" name="scope" id="topbarSearchScope" value="<?= htmlspecialchars($searchScope, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="text" name="q" id="topbarSearchInput" placeholder="Search anything..." value="<?= htmlspecialchars($_GET['q'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" autocomplete="off">
        </form>
        <div class="topbar-icons">
            <?php
            $notifUserId = current_user_id();

            $unreadStatement = mysqli_prepare($conn, 'SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0');
            mysqli_stmt_bind_param($unreadStatement, 'i', $notifUserId);
            mysqli_stmt_execute($unreadStatement);
            $unreadCount = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($unreadStatement))['c'];

            $recentStatement = mysqli_prepare($conn, 'SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 6');
            mysqli_stmt_bind_param($recentStatement, 'i', $notifUserId);
            mysqli_stmt_execute($recentStatement);
            $recentNotifications = mysqli_stmt_get_result($recentStatement);
            ?>
            <!-- NEW (Multi-branch): the branch you are working in (Company View or one branch). Checked on the server. -->
            <?php if (isset($conn) && $conn instanceof mysqli) { try { require_once __DIR__ . '/branch_helpers.php'; echo br_switcher_html($conn); } catch (Throwable $brSwitchError) { error_log('branch switcher: ' . $brSwitchError->getMessage()); } } ?>
            <!-- NEW (Work Timetable): the OFFICIAL MY MOTIVE time, from the server (Africa/Kigali), on every page -->
            <a href="../timetable/my.php" class="rm-official-clock" title="Official MY MOTIVE time (server, Africa/Kigali, UTC+2). Your device clock is not used.">
                <i class="bi bi-clock"></i>
                <span class="rm-official-clock-time" data-rm-clock><?= date('H:i:s'); ?></span>
                <span class="rm-official-clock-date" data-rm-clock="date"><?= date('D, d M Y'); ?></span>
            </a>
            <div class="dropdown">
                <a href="#" class="topbar-icon-btn" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-bell"></i>
                    <?php if ($unreadCount > 0) { ?>
                        <span class="topbar-badge"><?= $unreadCount > 9 ? '9+' : $unreadCount; ?></span>
                    <?php } ?>
                </a>
                <div class="dropdown-menu dropdown-menu-end p-0 shadow" style="width:320px; max-height:400px; overflow-y:auto;">
                    <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom gap-2">
                        <strong class="small">Notifications<?= $unreadCount > 0 ? ' <span class="badge bg-danger">' . $unreadCount . ' new</span>' : ''; ?></strong>
                        <span class="d-flex align-items-center gap-2">
                            <?php if ($unreadCount > 0) { ?>
                            <!-- NEW: mark all as read, from the bell menu -->
                            <form method="POST" action="../notifications/action.php" class="d-inline m-0">
                                <input type="hidden" name="action" value="mark_all">
                                <button type="submit" class="btn btn-link btn-sm p-0 small text-decoration-none">Mark all as read</button>
                            </form>
                            <?php } ?>
                            <a href="../notifications/index.php" class="small">View all</a>
                        </span>
                    </div>
                    <?php if (mysqli_num_rows($recentNotifications) === 0) { ?>
                        <div class="text-muted small text-center py-3">No notifications yet.</div>
                    <?php } ?>
                    <?php while ($n = mysqli_fetch_assoc($recentNotifications)) { ?>
                        <a href="../notifications/open.php?id=<?= (int) $n['id']; ?>"
                           class="dropdown-item py-2" style="white-space:normal; <?= $n['is_read'] ? '' : 'background:#EEF3FF; border-left:3px solid #1E2FE0;'; ?>">
                            <!-- CHANGED: unread notifications stand out (blue background, bar and dot) -->
                            <div class="<?= $n['is_read'] ? 'fw-normal' : 'fw-bold'; ?> small">
                                <?php if (!$n['is_read']) { ?><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#1E2FE0;margin-right:6px;"></span><?php } ?><?= htmlspecialchars($n['title'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="text-muted small"><?= htmlspecialchars(mb_strimwidth($n['message'], 0, 80, '…'), ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="text-muted" style="font-size:11px;"><?= date('d M, H:i', strtotime($n['created_at'])); ?></div>
                        </a>
                    <?php } ?>
                </div>
            </div>
            <div class="dropdown">
        <div class="topbar-org dropdown-toggle" role="button" data-bs-toggle="dropdown" aria-expanded="false" style="cursor:pointer;">
        <div class="topbar-org-avatar">
       <?php if ($userPhotoUrl) { ?>
       <img src="<?= htmlspecialchars($userPhotoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" style="width:100%; height:100%; object-fit:cover; display:block;">
        <?php } else { ?>
        <i class="bi bi-building"></i>
        <?php } ?>
        </div>
        <span class="d-none d-md-inline"><?= htmlspecialchars($_SESSION['user_name'] ?? 'Account', ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
    <ul class="dropdown-menu dropdown-menu-end">
        <li><a class="dropdown-item" href="../users/profile.php"><i class="bi bi-person-circle me-2"></i>Profile</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item text-danger" href="../../logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
    </ul>
</div>
        </div>
    </div>

<!-- NEW: every long dropdown (8+ choices) becomes a type-to-search box, on every page -->
<script src="<?= BASE_URL ?>/includes/searchable_select.js?v=1"></script>
<script src="<?= BASE_URL ?>/includes/rm_clock.js?v=1" data-base="<?= htmlspecialchars(rtrim((string) BASE_URL, '/'), ENT_QUOTES, 'UTF-8'); ?>" data-server-ms="<?= (int) round(microtime(true) * 1000); ?>"></script><!-- NEW: official server clock (Work Timetable) -->
<script src="<?= BASE_URL ?>/includes/rm_session.js?v=1" data-base="<?= htmlspecialchars(rtrim((string) BASE_URL, '/'), ENT_QUOTES, 'UTF-8'); ?>"></script><!-- NEW: 30-minute inactivity timeout -->
<?php if (!empty($rmCompactUi)) { ?><script src="<?= BASE_URL ?>/includes/rm_ui.js?v=1"></script><?php } // Task 5: three-dot menus on small screens ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Live-search: types into the topbar box, filters the CURRENT page's own
    // table in place. No dropdown, no popup — just the table you're already
    // looking at, narrowed down to matches as you type.
    //
    // A module page opts in by wrapping its listing table in
    // <div id="pageResultsContainer"> ... </div>, and (optionally) wrapping
    // its pagination in <div id="pageResultsPagination"> ... </div>.
    // Pages that haven't been wired up yet simply don't have this element,
    // so typing does nothing live there — Enter still runs the full search.
    //
    // This has to wait for DOMContentLoaded: this script sits in sidebar.php,
    // which is included near the TOP of every page, before the module's own
    // table markup (output further down by e.g. departments/index.php) has
    // even reached the browser yet. Without waiting, getElementById would
    // always return null.

    const input = document.getElementById('topbarSearchInput');
    const scopeField = document.getElementById('topbarSearchScope');
    const resultsContainer = document.getElementById('pageResultsContainer');
    const paginationContainer = document.getElementById('pageResultsPagination');

    if (!input || !resultsContainer) return;

    resultsContainer.style.transition = 'opacity 0.1s ease';

    const originalHTML = resultsContainer.innerHTML;
    let debounceTimer = null;
    let currentRequest = null;

    function restoreOriginal() {
        resultsContainer.innerHTML = originalHTML;
        if (paginationContainer) {
            paginationContainer.style.display = '';
        }
    }

    function runSearch(query) {
        if (currentRequest) currentRequest.abort();
        const controller = new AbortController();
        currentRequest = controller;

        if (paginationContainer) {
            paginationContainer.style.display = 'none';
        }

        resultsContainer.style.opacity = '0.5';

        fetch('../search/live.php?q=' + encodeURIComponent(query) + '&scope=' + encodeURIComponent(scopeField.value), {
            signal: controller.signal
        })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                resultsContainer.style.opacity = '1';
                if (data.empty) {
                    // CHANGED: the typed text is inserted as plain text, never as HTML. Before, typing
                    // something like <img src=x onerror=...> in the search box ran it as code.
                    const msg = document.createElement('div');
                    msg.className = 'text-center text-muted py-5';
                    msg.textContent = 'No matches found for "' + query + '".';
                    resultsContainer.innerHTML = '';
                    resultsContainer.appendChild(msg);
                } else {
                    resultsContainer.innerHTML = data.html;
                }
            })
            .catch(function (err) {
                if (err.name !== 'AbortError') {
                    resultsContainer.style.opacity = '1';
                    resultsContainer.innerHTML = '<div class="text-center text-muted py-5">Search failed. Please try again.</div>';
                }
            });
    }

    input.addEventListener('input', function () {
        const query = input.value.trim();
        clearTimeout(debounceTimer);

        if (query.length === 0) {
            resultsContainer.style.opacity = '1';
            restoreOriginal();
            return;
        }

        // Fire almost immediately — just enough delay to avoid firing twice
        // for the same keystroke, not enough to feel like a wait.
        debounceTimer = setTimeout(function () {
            runSearch(query);
        }, 120);
    });

    // Live search already updates this table as you type, so there's no
    // reason to send Enter off to the old separate "search everything" page
    // (which isn't scoped to this module and can show unrelated matches).
    const form = document.getElementById('topbarSearchForm');
    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
        });
    }
});
</script>