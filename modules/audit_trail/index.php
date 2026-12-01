<?php
/**
 * NEW FILE: modules/audit_trail/index.php — ONE AUDIT TRAIL across the four tasks (cross-task section 5.3).
 * Reads the audit records each module already keeps (nothing is copied):
 *   RM Market Insights (mi_audit; opportunity decisions with their reason from mi_decisions), Financial Accounts
 *   (fa_audit: transfers, reversals, adjustments, reconciliation, account links), Transactions (transaction_audit:
 *   edits and deletions), RM Customer First (cf_log: escalations, outcomes), below-set-price decisions (sales),
 *   Staff Dashboard Cards (sdc_audit: publication, approval, deactivation), Roles & Permissions (acl_audit) and
 *   Delegations & RM Taskers (dl_audit: Taskers, rates, settings, payments, disputes, issues, incentives, decisions;
 *   dl_events: each delegation's creation, assignment, responses, completion, verification, payments, cancellation,
 *   reconciliation — including what staff recorded on a Tasker's behalf and what the Tasker did in the portal).
 * Permission audit_trail.view opens the page; each line is ALSO limited to people who may see its module.
 */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_role(['Admin', 'Manager', 'Employee']);
if (!access_can('audit_trail.view', $conn)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }

function at_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function at_rows(mysqli $conn, string $sql): array { try { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { return []; } }

$isAdmin = (($_SESSION['user_role'] ?? '') === 'Admin');
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
$a = "'$from 00:00:00'"; $b = "'$to 23:59:59'";
$L = 1500;

// Which modules this person may see in the trail.
$src = [
    'market'    => ['RM Market Insights', access_can('market.reports', $conn) || access_can('market.approve', $conn)],
    'finance'   => ['Financial Accounts', access_can('fin_accounts.view', $conn)],
    'tx'        => ['Transactions', $isAdmin || access_can('fin_accounts.reconcile', $conn)],
    'cf'        => ['RM Customer First', access_can('customer_first.manage', $conn)],
    'price'     => ['Below-set-price approvals', in_array($_SESSION['user_role'] ?? '', ['Admin', 'Manager'], true)],
    'cards'     => ['Staff Dashboard Cards', access_can('staff_cards.manage', $conn) || access_can('staff_cards.approve', $conn) || access_can('staff_cards.settings', $conn)],
    'access'    => ['Roles & Permissions', access_can('access.manage', $conn)],
    'proforma'  => ['Proformas (quotations)', access_can('sales.view', $conn) || access_can('sales.proforma_convert', $conn)], // NEW
    'skillbank' => ['RM SkillBank', access_can('skillbank.profiles', $conn) || access_can('skillbank.verify', $conn)], // NEW: declarations, assessments, verifications, status changes
    'agreements' => ['Service Agreements', access_can('agreements.all', $conn)], // NEW (Phase 5): generation, sending, customer decisions, signatures, versions, downloads
    'insights'  => ['Business Insights', $isAdmin && access_can('insights.view', $conn)], // NEW: acknowledged / actioned / dismissed insights (Admins: titles can name employees)
    'deleg'     => ['Delegations & RM Taskers', access_can('delegations.approve', $conn) || access_can('delegations.finance', $conn) || access_can('delegations.quality', $conn) || access_can('delegations.reports', $conn)], // NEW
];
$only = isset($src[$_GET['m'] ?? '']) ? $_GET['m'] : '';
$want = function ($k) use ($src, $only) { return $src[$k][1] && ($only === '' || $only === $k); };
$L1 = function ($s) { return mb_substr((string) $s, 0, 600); };
$rows = [];
$add = function (string $m, $at, $action, $record, $details, $reason, $uid, $link = '') use (&$rows, $L1) {
    $rows[] = ['at' => (string) $at, 'm' => $m, 'action' => (string) $action, 'record' => (string) $record, 'details' => $L1($details), 'reason' => (string) ($reason ?? ''), 'uid' => (int) $uid, 'link' => $link];
};

if ($want('market')) {
    foreach (at_rows($conn, "SELECT * FROM mi_audit WHERE action <> 'decision' AND created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $add('market', $r['created_at'], str_replace('_', ' ', $r['action']), $r['opportunity_id'] ? 'Opportunity #' . $r['opportunity_id'] : '—', $r['details'], '', $r['user_id'], $r['opportunity_id'] ? '../market/opportunity.php?id=' . (int) $r['opportunity_id'] : '');
    }
    foreach (at_rows($conn, "SELECT d.*, o.name FROM mi_decisions d LEFT JOIN mi_opportunities o ON o.id = d.opportunity_id WHERE d.created_at BETWEEN $a AND $b ORDER BY d.id DESC LIMIT $L") as $r) {
        $add('market', $r['created_at'], 'decision: ' . $r['action'], 'Opportunity #' . $r['opportunity_id'] . ' ' . $r['name'], trim(($r['recommendation'] ? 'Recommendation: ' . $r['recommendation'] . '. ' : '') . ($r['next_action'] ? 'Next: ' . $r['next_action'] . '. ' : '') . ($r['budget'] !== null ? 'Budget RWF ' . number_format((float) $r['budget']) . '.' : '')), trim($r['reason'] . ($r['comments'] ? ' — ' . $r['comments'] : ''), ' —'), $r['user_id'], '../market/opportunity.php?id=' . (int) $r['opportunity_id']);
    }
}
if ($want('finance')) {
    $lk = ['transfer' => '../fin_accounts/transfers.php', 'adjustment' => '../fin_accounts/adjustments.php', 'statement' => '../fin_accounts/reconcile.php', 'account' => '../fin_accounts/accounts.php'];
    foreach (at_rows($conn, "SELECT * FROM fa_audit WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $add('finance', $r['created_at'], $r['entity'] . ' ' . str_replace('_', ' ', $r['action']), ucfirst(str_replace('_', ' ', $r['entity'])) . ($r['entity_id'] ? ' #' . $r['entity_id'] : ''), $r['details'], preg_match('/(?:reason|because)[:\s]+(.+)$/i', (string) $r['details'], $m) ? $m[1] : '', $r['user_id'], $lk[$r['entity']] ?? '');
    }
}
if ($want('tx')) {
    try { require_once __DIR__ . '/../../includes/transaction_audit_helpers.php'; tx_audit_ensure($conn); } catch (Throwable $e) {}
    foreach (at_rows($conn, "SELECT * FROM transaction_audit WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $add('tx', $r['created_at'], strtolower($r['action']), $r['reference'] . ' · ' . $r['transaction_type'] . ' · RWF ' . number_format((float) $r['amount']), $r['details'], $r['reason'], $r['user_id'], '../transactions/audit.php');
    }
}
if ($want('cf')) {
    foreach (at_rows($conn, "SELECT * FROM cf_log WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $add('cf', $r['created_at'], str_replace('_', ' ', $r['action']), 'Case CF-' . str_pad((string) $r['case_id'], 5, '0', STR_PAD_LEFT), $r['details'], $r['action'] === 'escalated' && preg_match('/ — (.+?) \(/', (string) $r['details'], $m) ? $m[1] : '', $r['user_id'], '../customer_first/case.php?id=' . (int) $r['case_id']);
    }
}
if ($want('price')) {
    foreach (at_rows($conn, "SELECT id, total_amount, discount_reason, price_decision, price_decided_by, price_decided_at, price_decision_reason, COALESCE(discount_requested_by, recorded_by) requested_by, created_at FROM sales WHERE discount_reason IS NOT NULL AND ((created_at BETWEEN $a AND $b) OR (price_decided_at BETWEEN $a AND $b)) ORDER BY id DESC LIMIT $L") as $r) {
        if ($r['created_at'] >= "$from 00:00:00" && $r['created_at'] <= "$to 23:59:59") { $add('price', $r['created_at'], 'requested below set price', 'Sale #' . $r['id'] . ' · RWF ' . number_format((float) $r['total_amount']), 'Sold below the set price: sent for approval.', $r['discount_reason'], $r['requested_by'], '../sales/approve_discount.php?id=' . (int) $r['id']); }
        if ($r['price_decided_at'] && $r['price_decided_at'] >= "$from 00:00:00" && $r['price_decided_at'] <= "$to 23:59:59") { $add('price', $r['price_decided_at'], strtolower((string) $r['price_decision']), 'Sale #' . $r['id'] . ' · RWF ' . number_format((float) $r['total_amount']), 'Below-set-price request ' . strtolower((string) $r['price_decision']) . '.', $r['price_decision_reason'], $r['price_decided_by'], '../sales/approve_discount.php?id=' . (int) $r['id']); }
    }
}
if ($want('cards')) {
    foreach (at_rows($conn, "SELECT * FROM sdc_audit WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $add('cards', $r['created_at'], $r['action'], $r['card_id'] ? 'Card #' . $r['card_id'] : 'Settings', $r['detail'], $r['reason'], $r['user_id'], $r['card_id'] ? '../staff_cards/edit.php?id=' . (int) $r['card_id'] : '../staff_cards/settings.php');
    }
}
if ($want('access')) {
    foreach (at_rows($conn, "SELECT * FROM acl_audit WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $add('access', $r['created_at'], str_replace('_', ' ', $r['action']), $r['target_user_id'] ? 'Employee #' . $r['target_user_id'] : ($r['role_id'] ? 'Role #' . $r['role_id'] : '—'), $r['details'], '', $r['actor_id']);
    }
}

if ($want('skillbank') && (function () use ($conn) { try { return (bool) mysqli_query($conn, 'SELECT 1 FROM sb_log LIMIT 1'); } catch (Throwable $e) { return false; } })()) { // NEW: RM SkillBank
    foreach (at_rows($conn, "SELECT * FROM sb_log WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $sk = $r['skill_id'] ? (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT name FROM sb_skills WHERE id = ' . (int) $r['skill_id']))[0] ?? '') : '';
        $who = $r['person_type'] === 'employee' && $r['person_id'] ? (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . (int) $r['person_id']))[0] ?? '') : '';
        $add('skillbank', $r['created_at'], $r['action'], trim($who . ($sk !== '' ? ' — ' . $sk : '')), $r['details'], null, $r['user_id'], $r['person_type'] === 'employee' && $r['person_id'] ? '../skillbank/profile.php?user=' . (int) $r['person_id'] : '../skillbank/skills.php');
    }
}
if ($want('proforma') && (function () use ($conn) { try { return (bool) mysqli_query($conn, 'SELECT 1 FROM proforma_events LIMIT 1'); } catch (Throwable $e) { return false; } })()) { // NEW: proformas — issued, SMS, converted (exactly once), cancelled
    foreach (at_rows($conn, "SELECT * FROM proforma_events WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $add('proforma', $r['created_at'], str_replace('_', ' ', $r['event']), 'PF' . str_pad((string) $r['proforma_id'], 6, '0', STR_PAD_LEFT), $r['details'], null, $r['user_id'], '../sales/proformas.php?id=' . (int) $r['proforma_id']);
    }
}
if ($want('agreements')) { // NEW (Phase 5)
    foreach (at_rows($conn, "SELECT l.*, a.number FROM sa_log l LEFT JOIN sa_agreements a ON a.id = l.agreement_id WHERE l.created_at BETWEEN $a AND $b ORDER BY l.id DESC LIMIT $L") as $r) {
        $add('agreements', $r['created_at'], $r['action'] . ($r['user_id'] ? '' : ($r['customer_id'] ? ' (customer, portal)' : '')), $r['number'] ? (string) $r['number'] : 'Settings', trim($r['details'] . ($r['ip'] ? ' · IP ' . $r['ip'] : '')), '', (int) $r['user_id'], $r['agreement_id'] ? '../agreements/view.php?id=' . (int) $r['agreement_id'] : '../agreements/services.php');
    }
}
if ($want('insights')) { // NEW: Business Insights decisions
    foreach (at_rows($conn, "SELECT * FROM ri_log WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $add('insights', $r['created_at'], strtolower($r['action']), (string) $r['title'], '', $r['note'], $r['user_id'], '../insights/index.php?all=1');
    }
}
if ($want('deleg')) { // NEW: Delegations & RM Taskers
    $dlRef = function ($p, $id, $n) { return $p . str_pad((string) $id, $n, '0', STR_PAD_LEFT); };
    $lk = ['tasker' => ['tasker.php?id=', 'RM Tasker #'], 'offering' => ['offering.php?id=', 'Offering #'], 'issue' => ['issue.php?id=', 'QI', 5], 'dispute' => ['dispute.php?id=', 'PD', 5],
        'payment' => ['', 'TP', 6], 'incentive' => ['performance.php?x=', 'Incentive #'], 'internal' => ['internal.php?id=', 'Service #'], 'staff' => ['staff.php?u=', 'Employee #'], 'settings' => ['settings.php?x=', 'Delegation settings']];
    foreach (at_rows($conn, "SELECT * FROM dl_audit WHERE created_at BETWEEN $a AND $b ORDER BY id DESC LIMIT $L") as $r) {
        $m = $lk[$r['entity']] ?? ['', ucfirst($r['entity']) . ' #'];
        $rec = isset($m[2]) && $r['entity_id'] ? $dlRef($m[1], (int) $r['entity_id'], $m[2]) : ($r['entity'] === 'settings' ? $m[1] : $m[1] . ($r['entity_id'] ?? ''));
        $link = $m[0] !== '' && ($r['entity_id'] || $r['entity'] === 'settings') ? '../delegations/' . $m[0] . (int) $r['entity_id'] : '';
        if ($r['entity'] === 'rate' && $r['party_id']) { $rec = 'Tasker rate #' . (int) $r['entity_id']; $link = '../delegations/tasker.php?id=' . (int) $r['party_id']; }
        if ($r['entity'] === 'lost') { $rec = 'Unavailable request #' . (int) $r['entity_id']; $link = '../delegations/lost.php'; }
        $add('deleg', $r['created_at'], $r['entity'] . ' ' . str_replace('_', ' ', $r['action']), $rec, ($r['actor'] === 'tasker' ? '[by the RM Tasker] ' : ($r['actor'] === 'system' ? '[system] ' : '')) . $r['details'], $r['reason'], $r['user_id'], $link);
    }
    foreach (at_rows($conn, "SELECT * FROM dl_events WHERE created_at BETWEEN $a AND $b AND event NOT IN ('issue_notice') ORDER BY id DESC LIMIT $L") as $r) {
        $add('deleg', $r['created_at'], str_replace('_', ' ', $r['event']), $dlRef('DL', (int) $r['delegation_id'], 6), ($r['actor'] === 'tasker' ? '[by the RM Tasker in the portal] ' : ((int) $r['on_behalf'] ? '[recorded by staff on the Tasker\'s behalf] ' : ($r['actor'] === 'system' ? '[system] ' : ''))) . $r['details'], $r['reason'], $r['user_id'], '../delegations/view.php?id=' . (int) $r['delegation_id']);
    }
}
$names = array_column(at_rows($conn, 'SELECT id, names FROM users'), 'names', 'id');
$who = (int) ($_GET['u'] ?? 0);
$q = mb_strtolower(trim((string) ($_GET['q'] ?? '')));
$rows = array_values(array_filter($rows, function ($r) use ($who, $q, $names) {
    if ($who && $r['uid'] !== $who) { return false; }
    if ($q !== '' && mb_strpos(mb_strtolower($r['action'] . ' ' . $r['record'] . ' ' . $r['details'] . ' ' . $r['reason'] . ' ' . ($names[$r['uid']] ?? '')), $q) === false) { return false; }
    return true;
}));
usort($rows, function ($x, $y) { return strcmp($y['at'], $x['at']); });

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit_trail_' . $from . '_' . $to . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Date / time', 'Module', 'Action', 'Record', 'Details', 'Reason', 'Responsible user']);
    foreach ($rows as $r) { fputcsv($o, [$r['at'], $src[$r['m']][0], $r['action'], $r['record'], $r['details'], $r['reason'], $r['uid'] ? ($names[$r['uid']] ?? '#' . $r['uid']) : (strpos($r['details'], '[by the RM Tasker') === 0 ? 'RM Tasker' : 'System')]); }
    exit;
}
$per = 100;
$page = max(1, (int) ($_GET['p'] ?? 1));
$total = count($rows);
$show = array_slice($rows, ($page - 1) * $per, $per);
$qs = function (array $x) { return http_build_query(array_filter(array_merge(['from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'm' => $_GET['m'] ?? '', 'u' => $_GET['u'] ?? '', 'q' => $_GET['q'] ?? ''], $x), 'strlen')); };

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<style>.at td,.at th{font-size:12.5px;vertical-align:top}.at-m{font-size:11px;font-weight:600;padding:1px 8px;border-radius:20px;background:#EEF1FD;color:#1E2FE0;white-space:nowrap}</style>
<div class="mb-2"><h3 class="mb-0">Audit Trail</h3><div class="small text-muted">Who did what, when and why: RM Market Insights, Financial Accounts, Transactions, RM Customer First, price approvals, Staff Dashboard Cards, Roles &amp; Permissions and Delegations &amp; RM Taskers.</div></div>
<form class="d-flex flex-wrap gap-2 align-items-end mb-2">
    <div><label class="form-label small mb-0">From</label><input type="date" name="from" value="<?= at_e($from); ?>" class="form-control form-control-sm"></div>
    <div><label class="form-label small mb-0">To</label><input type="date" name="to" value="<?= at_e($to); ?>" class="form-control form-control-sm"></div>
    <div><label class="form-label small mb-0">Module</label><select name="m" class="form-select form-select-sm"><option value="">All I may see</option><?php foreach ($src as $k => [$n, $ok]) { if ($ok) { ?><option value="<?= $k; ?>" <?= $only === $k ? 'selected' : ''; ?>><?= at_e($n); ?></option><?php } } ?></select></div>
    <div><label class="form-label small mb-0">User</label><select name="u" class="form-select form-select-sm"><option value="">Anyone</option><?php foreach ($names as $id => $n) { ?><option value="<?= (int) $id; ?>" <?= $who === (int) $id ? 'selected' : ''; ?>><?= at_e($n); ?></option><?php } ?></select></div>
    <div><label class="form-label small mb-0">Search</label><input name="q" value="<?= at_e($_GET['q'] ?? ''); ?>" class="form-control form-control-sm" placeholder="transfer, escalated…"></div>
    <button class="btn btn-outline-primary btn-sm">Show</button>
    <a class="btn btn-outline-secondary btn-sm" href="?<?= at_e($qs(['export' => 'csv'])); ?>"><i class="bi bi-download"></i> Excel (CSV)</a>
</form>
<div class="small text-muted mb-1"><?= number_format($total); ?> record<?= $total === 1 ? '' : 's'; ?><?= !array_filter(array_column($src, 1)) ? '' : ''; ?></div>
<div class="card"><div class="table-responsive"><table class="table table-sm at mb-0">
<thead><tr><th>Date / time</th><th>Module</th><th>Action</th><th>Record</th><th>Details</th><th>Reason</th><th>User</th></tr></thead><tbody>
<?php foreach ($show as $r) { ?>
<tr><td class="text-nowrap"><?= at_e(date('d M Y H:i', strtotime($r['at']))); ?></td><td><span class="at-m"><?= at_e($src[$r['m']][0]); ?></span></td><td><?= at_e($r['action']); ?></td>
    <td class="text-nowrap"><?= $r['link'] ? '<a href="' . at_e($r['link']) . '">' . at_e($r['record']) . '</a>' : at_e($r['record']); ?></td><td><?= at_e($r['details']); ?></td><td><?= at_e($r['reason']); ?></td>
    <td class="text-nowrap"><?= at_e($r['uid'] ? ($names[$r['uid']] ?? '#' . $r['uid']) : (strpos($r['details'], '[by the RM Tasker') === 0 ? 'RM Tasker' : 'System')); ?></td></tr>
<?php } ?>
<?php if (!$show) { ?><tr><td colspan="7" class="text-center text-muted py-5">Nothing recorded in this period.</td></tr><?php } ?>
</tbody></table></div></div>
<?php if ($total > $per) { ?><div class="d-flex gap-2 mt-2 small"><?php if ($page > 1) { ?><a href="?<?= at_e($qs(['p' => $page - 1])); ?>">← Newer</a><?php } ?><span class="text-muted">Page <?= $page; ?> of <?= (int) ceil($total / $per); ?></span><?php if ($page * $per < $total) { ?><a href="?<?= at_e($qs(['p' => $page + 1])); ?>">Older →</a><?php } ?></div><?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>