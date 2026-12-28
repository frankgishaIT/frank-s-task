<?php
/**
 * NEW FILE: includes/nav_menu.php — the sidebar organised into 11 collapsible categories (spec 18, Task 2).
 *
 * Navigation only: every module keeps its route, page and permission. Each link is shown on exactly the same
 * conditions as before (role checks, feature switches, permissions), then also passes the page-permission check that
 * access_filter_menu() applied. A category with no visible link is not shown. Only one category is open at a time;
 * the one holding the current page opens by itself and the current module is highlighted.
 */
require_once __DIR__ . '/rm_org.php';
require_once __DIR__ . '/access_control.php';

/** Same rule as access_filter_menu(): may the employee open this page? */
function nm_page_allowed(string $href): bool
{
    if (!preg_match('~^\.\./([A-Za-z0-9_]+)/([A-Za-z0-9_]+\.php)~', $href, $m)) { return true; }
    try { $perm = access_page_permission('/modules/' . $m[1] . '/' . $m[2]); return $perm === null || $perm === '*' || access_can($perm); }
    catch (Throwable $e) { return true; }
}

/** The categories with their visible links. Each link: key (badge), label, icon, href, active. */
function nm_menu(mysqli $conn, string $path): array
{
    $role = (string) current_user_role(); $adm = $role === 'Admin'; $mgr = in_array($role, ['Admin', 'Manager'], true);
    $can = function (string $p) use ($conn): bool { try { return access_can($p, $conn); } catch (Throwable $e) { return false; } };
    $on = function (string $seg) use ($path): bool { return $seg !== '' && strpos($path, $seg) !== false; };
    $f = function (string $k) { try { return rm_feature_enabled($k); } catch (Throwable $e) { return false; } };

    // RM Loan Intelligence and RM Learning Centre: same entry rules as before
    $liView = $adm || $can('loan_intel.view'); $liShow = $liView || $can('loan_intel.propose');
    $lcView = $can('learning.view'); $lcAdm = $can('learning.admissions') || $can('learning.courses') || $can('learning.academic'); $lcTeach = false; $lcIntern = false;
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if (!$lcView && !$lcAdm && $uid) { try { $lcTeach = (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM lc_instructors WHERE user_id = $uid AND status = 'Active'")); } catch (Throwable $e) {} }
    if (!$lcView && !$lcAdm && !$lcTeach && $uid) { try { $lcIntern = $can('learning.internship') || $can('learning.accommodation') || (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_int_apps WHERE supervisor_user_id = $uid LIMIT 1")); } catch (Throwable $e) {} }
    $lcHref = $lcView ? '../learning/index.php' : ($lcTeach || $can('learning.academic') ? '../learning/classes.php' : ($lcIntern ? ($can('learning.accommodation') && !$can('learning.internship') ? '../learning/accommodation.php' : '../learning/internships.php') : '../learning/applications.php'));

    // [key, label, icon, href, shown, active]
    $cats = [
        ['home', 'RM Home', 'bi-house-door', [
            ['dashboard', 'Dashboard', 'bi-house-door-fill', '../dashboard/index.php', true, $on('/dashboard/')],
            ['staff_cards', 'Staff Dashboard Cards', 'bi-collection-play', '../staff_cards/index.php', $can('staff_cards.manage') || $can('staff_cards.approve') || $can('staff_cards.settings'), $on('/staff_cards/')],
        ]],
        ['taskspot', 'RM TaskSpot', 'bi-lightning-charge', [
            ['sales', 'Sales', 'bi-cart-check-fill', '../sales/index.php', true, $on('/sales/') && !$on('digital_payments')],
            ['delegations', 'Delegations', 'bi-people', '../delegations/index.php', $can('delegations.view'), $on('/delegations/')],
            ['skillbank', 'RM SkillBank', 'bi-patch-check', '../skillbank/index.php', $can('skillbank.view'), $on('/skillbank/')],
            ['projects', 'RM Targets', 'bi-bullseye', '../projects/index.php', true, $on('/projects/')],
            ['tasks', 'Tasks', 'bi-check2-square', '../tasks/index.php', true, $on('/tasks/')],
        ]],
        ['prospot', 'RM ProSpot', 'bi-box-seam', [
            ['products', 'RM Offerings', 'bi-box-seam', '../products/index.php', true, $on('/products/')],
            ['purchase_orders', 'Purchase Orders', 'bi-clipboard-check', '../purchase_orders/index.php', $mgr, $on('/purchase_orders/')],
        ]],
        ['customers', 'RM Customers', 'bi-person-lines-fill', [
            ['customers', 'Customers', 'bi-person-lines-fill', '../customers/index.php', true, $on('/customers/')],
            ['portal', 'Customer Portal', 'bi-person-badge', '../portal/index.php', $f('customer_portal'), $on('/modules/portal/')],
            ['service_queue', 'RM Service Queue', 'bi-ticket-perforated', '../service_queue/index.php', is_file(__DIR__ . '/../modules/service_queue/index.php'), $on('/service_queue/')],
            ['customer_first', 'RM Customer First', 'bi-person-heart', '../customer_first/' . ($can('customer_first.manage') ? 'index' : 'new') . '.php', $can('customer_first.record'), $on('/customer_first/')],
            ['business_parties', 'Business Parties', 'bi-briefcase-fill', '../business_parties/index.php', $mgr, $on('/business_parties/')],
        ]],
        ['infospot', 'RM InfoSpot', 'bi-info-circle', [
            ['marketing', 'Marketing & Growth', 'bi-megaphone', '../marketing/index.php', true, $on('/marketing/')],
            ['market', 'RM Market Insights', 'bi-lightbulb', '../market/index.php', $can('market.view'), $on('/market/')],
            ['agreements', 'Service Agreements', 'bi-file-earmark-check', '../agreements/index.php', $can('agreements.view'), $on('/agreements/')],
            ['doc_templates', 'Document Templates', 'bi-file-earmark-richtext', '../doc_templates/index.php', $can('doc_templates.view'), $on('/doc_templates/')],
        ]],
        ['workforce', 'RM Workforce', 'bi-people-fill', [
            ['departments', 'Departments', 'bi-building', '../departments/index.php', $adm, $on('/departments/')],
            ['users', 'Employees', 'bi-people-fill', '../users/index.php', $adm, $on('/users/')],
            ['timetable', 'Work Timetable', 'bi-clock-history', '../timetable/my.php', true, $on('/timetable/')],
            ['attendance', 'Attendance', 'bi-calendar-check', '../attendance/index.php', true, $on('/attendance/')],
            ['leave', 'Leave Requests', 'bi-calendar-plus', '../leave/index.php', true, $on('/leave/')],
            ['staffdocs', 'My ID & Authorizations', 'bi-person-vcard', '../staffdocs/id_card.php', true, $on('/staffdocs/')],
            ['kpi', 'Performance & KPIs', 'bi-speedometer2', '../kpi/index.php', $f('kpi'), $on('/kpi/') && !$on('/kpi/my')],
            ['kpi_my', 'My Performance', 'bi-person-check', '../kpi/my.php', $f('kpi'), $on('/kpi/my')],
            ['payroll', $adm ? 'Payroll' : 'My Payslips', 'bi-wallet2', $adm ? '../payroll/index.php' : '../payroll/my.php', true, $on('/payroll/')],
        ]],
        ['finance', 'RM Finance', 'bi-cash-stack', [
            ['transactions', 'Transactions', 'bi-cash-stack', '../transactions/index.php', true, $on('/transactions/')],
            ['fin_accounts', 'Financial Accounts', 'bi-bank', '../fin_accounts/index.php', $can('fin_accounts.view'), $on('/fin_accounts/')],
            ['digital_payments', 'Digital Payments', 'bi-phone-fill', '../sales/digital_payments.php', true, $on('digital_payments')],
            ['finance_recon', 'Financial Reconciliation', 'bi-clipboard2-check', '../finance_recon/index.php', $can('finance_recon.view'), $on('/finance_recon/')],
            ['budget', 'Budget & Fund Control', 'bi-wallet2', '../budget/index.php', true, $on('/budget/')],
            ['loan_intel', 'RM Loan Intelligence', 'bi-bank', $liView ? '../loan_intel/index.php' : '../loan_intel/proposals.php', $liShow, $on('/modules/loans/') || $on('/loan_intel/')],
            ['rm_loans', 'RMC - Credit Hub', 'bi-cash-coin', '../rm_loans/index.php', $f('customer_loans'), $on('/rm_loans/')],
            ['rm_invest', 'RMC - Investors Hub', 'bi-graph-up-arrow', '../rm_invest/index.php', $f('customer_invest'), $on('/rm_invest/')],
            ['tax', 'Tax Intelligence', 'bi-percent', '../tax/index.php', $can('tax.view'), $on('/tax/')],
            ['financial_reports', 'Financial Reports', 'bi-graph-up-arrow', '../financial_reports/index.php', $mgr, $on('/financial_reports/')],
        ]],
        ['intelligence', 'RM Intelligence', 'bi-cpu', [
            ['insights', 'Business Insights', 'bi-lightbulb', '../insights/index.php', $can('insights.view'), $on('/insights/')],
            ['forecasting', 'RM Forecasting', 'bi-graph-up', '../forecasting/index.php', $f('forecasting'), $on('/forecasting/')],
        ]],
        ['learning', 'RM Learning', 'bi-mortarboard', [
            ['learning', 'RM Learning Centre', 'bi-mortarboard', $lcHref, $lcView || $lcAdm || $lcTeach || $lcIntern, $on('/modules/learning/')],
            ['library', 'RM Digital Library', 'bi-journal-bookmark-fill', '../library/index.php', $f('digital_library'), $on('/library/')],
        ]],
        ['communication', 'RM Communication', 'bi-chat-dots', [
            ['sms', 'SMS Management', 'bi-chat-square-text', '../sms/index.php', true, $on('/sms/')],
            ['email', 'Email Management', 'bi-envelope-paper', '../email/index.php', $can('email.view'), $on('/email/')], // NEW (spec 23)
            ['messages', 'Messages', 'bi-chat-dots-fill', '../messages/index.php', true, $on('/messages/')],
            ['notifications', 'Notifications', 'bi-bell-fill', '../notifications/index.php', true, $on('/notifications/')],
        ]],
        ['admin', 'RM Administration', 'bi-gear', [
            ['branches', 'Branch Management', 'bi-diagram-3', '../branches/index.php', true, $on('/branches/')],
            ['asset_management', 'Assets Management', 'bi-building-gear', '../asset_management/index.php', $adm, $on('/asset_management/')],
            ['access', 'Roles & Permissions', 'bi-shield-lock-fill', '../access/index.php', $adm, $on('/access/')],
            ['categories', 'Categories', 'bi-tags-fill', '../categories/index.php', $adm, $on('/categories/')],
            ['festive', 'Festive Season', 'bi-snow', '../tools/festive.php', $adm, $on('/tools/festive')], // NEW: Christmas look and greeting
            ['doc_check', 'Document Check', 'bi-file-earmark-check', '../tools/doc_check.php', $adm, $on('/tools/doc_check')], // NEW (spec 20, Task 2): why a document does not open
            ['audit_trail', 'Audit Trail', 'bi-journal-check', '../audit_trail/index.php', $can('audit_trail.view'), $on('/audit_trail/')],
        ]],
    ];
    $out = [];
    foreach ($cats as [$ck, $cl, $ci, $items]) {
        $vis = [];
        foreach ($items as [$k, $l, $i, $h, $show, $act]) {
            if ($show && nm_page_allowed($h)) { $vis[] = ['key' => $k, 'label' => $l, 'icon' => $i, 'href' => $h, 'active' => (bool) $act]; }
        }
        if ($vis) { $out[] = ['key' => $ck, 'label' => $cl, 'icon' => $ci, 'items' => $vis, 'active' => (bool) array_filter(array_column($vis, 'active'))]; }
    }
    return $out;
}

/** Sidebar HTML: categories (one open at a time), links, badges on links and category totals. */
function nm_render(mysqli $conn, string $path): string
{
    require_once __DIR__ . '/nav_badges.php';
    $menu = nm_menu($conn, $path);
    $me = (int) ($_SESSION['user_id'] ?? 0); $role = (string) current_user_role();
    foreach ($menu as $c) { foreach ($c['items'] as $i) { if ($i['active']) { try { nb_mark_seen($conn, $me, $i['key']); } catch (Throwable $e) {} } } }
    try { $counts = nb_counts($conn, $me, $role); } catch (Throwable $e) { $counts = []; }
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $h = '<nav class="rm-nav" aria-label="MY MOTIVE modules">';
    $anyActive = (bool) array_filter(array_column($menu, 'active'));
    foreach ($menu as $n => $c) {
        $open = $c['active'] || (!$anyActive && $n === 0);
        $tot = 0; $totNew = 0;
        foreach ($c['items'] as $i) { $tot += (int) ($counts[$i['key']]['n'] ?? 0); $totNew += (int) ($counts[$i['key']]['new'] ?? 0); }
        $id = 'rmnav-' . $c['key'];
        $h .= '<div class="rm-nav-cat' . ($open ? ' open' : '') . ($c['active'] ? ' has-active' : '') . '" data-cat="' . $e($c['key']) . '">'
            . '<button type="button" class="rm-nav-head" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="' . $id . '">'
            . '<i class="bi ' . $e($c['icon']) . '"></i><span class="rm-nav-label">' . $e($c['label']) . '</span>'
            . nb_badge(['n' => $tot, 'new' => $totNew], 'cat:' . $c['key'], 'rm-nb-cat') . '<i class="bi bi-chevron-down rm-nav-chev"></i></button>'
            . '<div class="rm-nav-items" id="' . $id . '">';
        foreach ($c['items'] as $i) {
            $h .= '<a href="' . $e($i['href']) . '" class="' . ($i['active'] ? 'active' : '') . '"' . ($i['active'] ? ' aria-current="page"' : '') . '>'
                . '<i class="bi ' . $e($i['icon']) . '"></i><span class="rm-nav-label">' . $e($i['label']) . '</span>' . nb_badge($counts[$i['key']] ?? null, $i['key']) . '</a>';
        }
        $h .= '</div></div>';
    }
    return $h . '</nav>';
}