<?php
/**
 * NEW FILE: modules/email/common.php — shared start of the EMAIL MANAGEMENT pages (spec 23, Task 4E).
 * Permissions (Roles & Permissions > Email Management): email.view (see emails, log), email.templates (change
 * wording, switches, recipients, timing, settings), email.test (send a test). Administrators by default.
 */
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/email_center.php';
require_role(['Admin', 'Manager', 'Employee']);
if (!access_can('email.view', $conn)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
em_ensure($conn);
try { em_queue_run($conn, 20); } catch (Throwable $e) { }

function emm_can(string $p, mysqli $conn): bool { return access_can('email.' . $p, $conn); }
function emm_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
function emm_csrf(): string { if (empty($_SESSION['emm_csrf'])) { $_SESSION['emm_csrf'] = bin2hex(random_bytes(16)); } return '<input type="hidden" name="csrf" value="' . $_SESSION['emm_csrf'] . '">'; }
function emm_csrf_ok(): bool { return !empty($_SESSION['emm_csrf']) && hash_equals($_SESSION['emm_csrf'], (string) ($_POST['csrf'] ?? '')); }

function emm_tabs(mysqli $conn, string $active, string $title): void
{
    $tabs = [['index.php', 'Emails'], ['log.php', 'Delivery log']];
    if (emm_can('templates', $conn)) { $tabs[] = ['settings.php', 'Settings & audit']; }
    echo '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><div><h4 class="mb-0">' . em_e($title) . '</h4><div class="small text-muted">Communication · the automatic emails of MY MOTIVE: wording, format, who receives them, when, and on / off</div></div>'
        . (em_setting($conn, 'enabled') === '1' ? '' : '<span class="badge bg-danger">All automatic emails are switched off (security emails still go)</span>') . '</div>';
    echo '<ul class="nav nav-tabs mb-3 small">';
    foreach ($tabs as [$h, $l]) { echo '<li class="nav-item"><a class="nav-link py-1' . ($h === $active ? ' active' : '') . '" href="' . $h . '">' . $l . '</a></li>'; }
    echo '</ul>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . em_e($_GET[$k]) . '</div>'; } }
}

function emm_badge(string $st): string
{
    $c = ['sent' => 'bg-success', 'failed' => 'bg-danger', 'queued' => 'bg-primary', 'disabled' => 'bg-secondary', 'blocked' => 'bg-secondary', 'duplicate' => 'bg-secondary', 'skipped' => 'bg-secondary', 'cancelled' => 'bg-secondary'][$st] ?? 'bg-secondary';
    return '<span class="badge ' . $c . '">' . em_e(EM_STATUSES[$st] ?? $st) . '</span>';
}

/** Sample values of an email's placeholders (for the preview and the test). */
function emm_samples(array $cat): array
{
    $v = []; foreach ($cat['vars'] as $k => $d) { $v[$k] = $d[1]; }
    if (isset($v['content']) && $v['content'] === '…') { $v['content'] = '<p>Dear ' . em_e($v['name'] ?? $v['customer_name'] ?? 'Aline') . ',</p><p>This is where the module writes its message (for example the details of a payment or a receipt).</p><p>RISE MOTIVE</p>'; }
    return $v;
}