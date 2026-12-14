<?php
/**
 * NEW FILE: modules/tax/common.php — shared by the TAX INTELLIGENCE pages (Task 1).
 * Permissions (Roles & Permissions → Tax Intelligence):
 *   tax.view      see taxes, rules, obligations, planning (Admins, Managers)
 *   tax.manage    tax statuses and reasons, draft rules, assessed amounts, filing, credits, reserve (Admins)
 *   tax.approve   approve or reject tax rules (Admins); nobody approves a rule they drafted, except the owner
 *   tax.payments  record and void tax payments (Admins)
 *   tax.reports   tax reports and schedules, PDF and Excel (Admins, Managers)
 */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/tax_helpers.php';
require_role(['Admin', 'Manager', 'Employee']);
tax_ensure($conn);

function txc(mysqli $conn, string $a): bool { return access_can('tax.' . $a, $conn); }
function tx_require(mysqli $conn, string $a): void { if (!txc($conn, $a)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; } }
function tx_csrf_field(): string { if (empty($_SESSION['tx_csrf'])) { $_SESSION['tx_csrf'] = bin2hex(random_bytes(16)); } return '<input type="hidden" name="csrf" value="' . $_SESSION['tx_csrf'] . '">'; }
function tx_csrf_ok(): bool { return isset($_POST['csrf'], $_SESSION['tx_csrf']) && hash_equals($_SESSION['tx_csrf'], (string) $_POST['csrf']); }
function tx_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
function tx_uid(): ?int { return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null; }
function tx_d($v): string { return $v ? date('d M Y', strtotime((string) $v)) : '—'; }
function tx_m($v): string { return number_format((float) $v, 0); }
function tx_period(array $o): string
{
    $s = strtotime($o['period_start']); $e = strtotime($o['period_end']);
    if (date('Y-m', $s) === date('Y-m', $e)) { return date('M Y', $s); }
    if (date('m-d', $s) === '01-01' && date('m-d', $e) === '12-31') { return 'Year ' . date('Y', $s); }
    return date('M', $s) . '–' . date('M Y', $e);
}
function tx_pill(string $status): string
{
    $c = ['Applicable' => '#0B5CAD', 'Registered' => '#0A7A4B', 'Not Registered' => '#B42318', 'Not Applicable' => '#6B7280', 'Zero-Rated' => '#5B3FB8', 'Exempt' => '#5B3FB8',
          'Threshold Monitoring' => '#B54708', 'Future Tax' => '#6B7280', 'Approved' => '#0A7A4B', 'Pending Approval' => '#B54708', 'Draft' => '#6B7280', 'Rejected' => '#B42318', 'Retired' => '#6B7280',
          'Paid' => '#0A7A4B', 'Overdue' => '#B42318', 'To file' => '#B54708', 'Filed, unpaid' => '#B54708', 'Current period' => '#0B5CAD', 'Nil (filed)' => '#6B7280'][$status] ?? '#6B7280';
    return '<span class="tx-pill" style="background:' . $c . '1A;color:' . $c . '">' . tax_e($status) . '</span>';
}
function tx_tabs(mysqli $conn, string $active, string $title, string $right = ''): void
{
    $tabs = [['index.php', 'Overview', 'view'], ['taxes.php', 'Taxes & status', 'view'], ['rules.php', 'Rules & rates', 'view'], ['obligations.php', 'Obligations & payments', 'view'],
             ['planning.php', 'Planning & reserve', 'view'], ['analytics.php', 'Analytics', 'view'], ['reports.php', 'Reports', 'reports'], ['rra.php', 'RRA EBM', 'view']]; // CHANGED (spec 22): Analytics // NEW (Task 1.6)
    echo '<style>.tx-tabs{display:flex;flex-wrap:wrap;overflow-x:auto;gap:2px;border-bottom:1px solid #E4E7EF;margin-bottom:14px;scrollbar-width:none}.tx-tabs a{padding:7px 12px;font-size:13.5px;color:#5B6275;text-decoration:none;border-bottom:2px solid transparent;white-space:nowrap}
        .tx-tabs a.on{color:#1E2FE0;border-bottom-color:#1E2FE0;font-weight:600}.tx-pill{display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;white-space:nowrap}
        .tx-k .lbl{font-size:12px;color:#6B7280}.tx-k .val{font-weight:700;font-size:1.2rem;color:#0B1A8C}.tx-k .sub{font-size:11.5px;color:#8A90A2}.tx-tbl td,.tx-tbl th{font-size:13px;vertical-align:middle}.tx-note{font-size:12px;color:#6B7280}</style>';
    echo '<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2"><div><h3 class="mb-0">' . tax_e($title) . '</h3><div class="small text-muted">Tax Intelligence · which taxes apply, what is due, when, and what to set aside</div></div>' . $right . '</div>';
    echo '<div class="tx-tabs">'; foreach ($tabs as [$f, $l, $p]) { if (txc($conn, $p)) { echo '<a href="' . $f . '" class="' . ($f === $active ? 'on' : '') . '">' . $l . '</a>'; } } echo '</div>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . tax_e($_GET[$k]) . '</div>'; } }
}