<?php
/**
 * NEW FILE: modules/finance_recon/common.php — shared by the FINANCIAL RECONCILIATION pages.
 * Permissions (Roles & Permissions → Financial Reconciliation & Data Integrity):
 *   finance_recon.view     see the reconciliation, the records behind each difference, legacy review, corrections log
 *   finance_recon.correct  mark reviews and make controlled corrections (reverse, exclude, reclassify, post missing entries)
 * Excluding a LOAN additionally needs loans.executive_delete (the existing loan deletion, which reverses everything and
 * keeps a full snapshot in Record Deletions).
 */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/recon_helpers.php';
require_role(['Admin', 'Manager', 'Employee']);
fr_ensure($conn);

function frc(mysqli $conn, string $a): bool { return access_can('finance_recon.' . $a, $conn); }
function fr_require(mysqli $conn, string $a): void { if (!frc($conn, $a)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; } }
function fr_csrf_field(): string { if (empty($_SESSION['fr_csrf'])) { $_SESSION['fr_csrf'] = bin2hex(random_bytes(16)); } return '<input type="hidden" name="csrf" value="' . $_SESSION['fr_csrf'] . '">'; }
function fr_csrf_ok(): bool { return isset($_POST['csrf'], $_SESSION['fr_csrf']) && hash_equals($_SESSION['fr_csrf'], (string) $_POST['csrf']); }
function fr_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
function fr_amt(float $v): string { return '<span class="' . ($v < 0 ? 'fr-out' : ($v > 0 ? 'fr-in' : '')) . '">' . ($v < 0 ? '−' : ($v > 0 ? '+' : '')) . number_format(abs($v), 0) . '</span>'; }
function fr_pill(string $s): string
{
    $c = ['Not reviewed' => '#F1F2F6;color:#5B6275', 'Valid – keep' => '#E7F7EF;color:#0A6B43', 'Investigating' => '#FFF4D6;color:#6B4E00', 'Invalid – test / migration record' => '#FDECEC;color:#9B1C1C',
          'Valid – wrong classification' => '#E6F0FF;color:#1E2FE0', 'error' => '#FDECEC;color:#9B1C1C', 'timing' => '#E6F0FF;color:#1E2FE0', 'structural' => '#FFF4D6;color:#6B4E00'][$s] ?? '#F1F2F6;color:#5B6275';
    $l = ['error' => 'To correct', 'timing' => 'Timing (real money)', 'structural' => 'Rule (real money)'][$s] ?? $s;
    return '<span class="fr-pill" style="background:' . $c . '">' . fr_e($l) . '</span>';
}

function fr_tabs(mysqli $conn, string $active, string $title, string $right = ''): void
{
    $tabs = [['index.php', 'Overview'], ['records.php', 'Records behind the difference'], ['legacy.php', 'Legacy & test review'], ['integration.php', 'Integration fixes'], ['cleanup.php', 'Test data cleanup'], ['corrections.php', 'Corrections log']]; // NEW (Task 5, spec 19): Test data cleanup
    echo '<style>.fr-tabs{display:flex;flex-wrap:wrap;gap:2px;border-bottom:1px solid #E4E7EF;margin-bottom:14px;scrollbar-width:none}.fr-tabs::-webkit-scrollbar{display:none}
        .fr-tabs a{padding:7px 12px;font-size:13.5px;color:#5B6275;text-decoration:none;border-bottom:2px solid transparent;white-space:nowrap}.fr-tabs a.on{color:#1E2FE0;border-bottom-color:#1E2FE0;font-weight:600}
        .fr-k{background:#fff;border:1px solid #E4E7EF;border-radius:10px;padding:10px 12px;height:100%}.fr-k .l{font-size:12px;color:#6B7280}.fr-k .v{font-weight:700;font-size:1.1rem;color:#0B1A8C}.fr-k .s{font-size:11.5px;color:#8A90A2}
        .fr-tbl td,.fr-tbl th{font-size:12.5px;vertical-align:top}.fr-pill{display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;white-space:nowrap}.fr-in{color:#0A7A4B}.fr-out{color:#B42318}
        .fr-bridge td{font-size:13px;padding:5px 8px}.fr-bridge tr.t td{font-weight:700;border-top:2px solid #0B1A8C;color:#0B1A8C}</style>';
    echo '<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2"><div><h3 class="mb-0">' . fr_e($title) . '</h3><div class="small text-muted">Financial Reconciliation · Balance Sheet, funds and accounts compared record by record</div></div>' . $right . '</div>';
    echo '<div class="fr-tabs">'; foreach ($tabs as [$f, $l]) { echo '<a href="' . $f . '" class="' . ($f === $active ? 'on' : '') . '">' . $l . '</a>'; } echo '</div>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . fr_e($_GET[$k]) . '</div>'; } }
}