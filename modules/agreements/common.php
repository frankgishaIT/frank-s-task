<?php
/**
 * NEW FILE: modules/agreements/common.php — SERVICE AGREEMENTS (staff side). Logic in includes/sa_helpers.php.
 * Permissions (Roles & Permissions → Service Agreements):
 *   view      open agreements (Employees: those they created or whose sale they recorded)
 *   all       see every agreement
 *   create    create agreements, complete project details, generate versions, send for signature
 *   sign      record a physical signature (with the scanned signed copy) and cancel agreements
 *   settings  choose which services need an agreement, their template and default project details
 * Templates are written in Document Templates (type "Service agreement") and only used once legally reviewed and activated.
 */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/sa_helpers.php';
require_once __DIR__ . '/../../includes/table_kit.php';
require_role(['Admin', 'Manager', 'Employee']);
sa_ensure($conn);
try { sa_sweep($conn); } catch (Throwable $e) { error_log('sa_sweep: ' . $e->getMessage()); }
$SA_ME = (int) ($_SESSION['user_id'] ?? 0);

function sac(mysqli $conn, string $a): bool { return access_can('agreements.' . $a, $conn); }
function sa_require(mysqli $conn, string $a): void { if (!sac($conn, $a)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; } }
function sa_csrf_field(): string { if (empty($_SESSION['sa_csrf'])) { $_SESSION['sa_csrf'] = bin2hex(random_bytes(16)); } return '<input type="hidden" name="csrf" value="' . $_SESSION['sa_csrf'] . '">'; }
function sa_csrf_ok(): bool { return isset($_POST['csrf'], $_SESSION['sa_csrf']) && hash_equals($_SESSION['sa_csrf'], (string) $_POST['csrf']); }
function sa_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
/** SQL condition limiting the list to what this person may see. */
function sa_scope(mysqli $conn, int $me): string { return sac($conn, 'all') ? '1 = 1' : "(a.created_by = $me OR a.sale_id IN (SELECT id FROM sales WHERE recorded_by = $me))"; }
function sa_may_see(mysqli $conn, array $a, int $me): bool
{
    if (sac($conn, 'all') || (int) $a['created_by'] === $me) { return true; }
    return $a['sale_id'] && (int) (mysqli_fetch_row(mysqli_query($conn, 'SELECT recorded_by FROM sales WHERE id = ' . (int) $a['sale_id']))[0] ?? 0) === $me;
}
function sa_head(mysqli $conn, string $active, string $title, string $sub = ''): void
{
    echo '<style>.sa-card{background:#fff;border:1px solid #E4E7EF;border-radius:10px;padding:12px 14px;margin-bottom:12px}.sa-card h6{font-weight:700;color:#0B1A8C;font-size:14px;margin-bottom:8px}
        .sa-tbl td,.sa-tbl th{font-size:12.5px;vertical-align:middle;padding:5px 8px}.sa-tbl th{color:#5B6275;background:#F7F8FB;font-weight:600}.sa-muted{font-size:12px;color:#8A90A2}
        .sa-form label{font-size:12px;color:#5B6275;margin-bottom:2px}.sa-form .form-control,.sa-form .form-select{font-size:13px;padding:4px 8px}.sa-kv td{font-size:12.5px;padding:2px 8px 2px 0;vertical-align:top}.sa-kv td:first-child{color:#5B6275;white-space:nowrap}</style>';
    $tabs = [['index.php', 'Agreements', 'view'], ['new.php', 'New agreement', 'create'], ['services.php', 'Services & settings', 'settings']];
    echo '<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2"><div><h3 class="mb-0">' . sa_e($title) . '</h3><div class="small text-muted">' . sa_e($sub !== '' ? $sub : 'Service agreements · generated from RM Offerings, Sales and invoices; signed in the Customer Portal or on paper') . '</div></div><div class="d-flex flex-wrap gap-1">';
    foreach ($tabs as [$f, $l, $p]) { if (sac($conn, $p)) { echo '<a class="btn btn-sm ' . ($active === $f ? 'btn-primary' : 'btn-light border') . '" href="' . $f . '">' . sa_e($l) . '</a>'; } }
    if (access_can('doc_templates.view', $conn)) { echo '<a class="btn btn-sm btn-light border" href="../doc_templates/index.php">Templates</a>'; }
    echo '</div></div>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . sa_e($_GET[$k]) . '</div>'; } }
}