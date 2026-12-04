<?php
/** NEW FILE: modules/staffdocs/common.php — shared start of the Employee ID card and authorization letter pages (Task 5). */
require __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/staff_docs.php';
sd_ensure($conn);
$sdUid = (int) ($_SESSION['user_id'] ?? 0);
if ($sdUid <= 0) { header('Location: ' . BASE_URL . '/login.php'); exit; }
$sdAdmin = (function_exists('is_owner') && is_owner()) || (string) ($_SESSION['role'] ?? '') === 'Admin';
function sdc(string $a): bool { global $conn; return access_can('staffdocs.' . $a, $conn) || ((string) ($_SESSION['role'] ?? '') === 'Admin'); }
if (empty($_SESSION['sd_csrf'])) { $_SESSION['sd_csrf'] = bin2hex(random_bytes(16)); }
function sd_csrf_ok(): bool { return hash_equals((string) $_SESSION['sd_csrf'], (string) ($_POST['csrf'] ?? '')); }
function sd_csrf_field(): string { return '<input type="hidden" name="csrf" value="' . $_SESSION['sd_csrf'] . '">'; }
function sd_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
function sd_tabs(string $here): void
{
    echo '<div class="d-flex flex-wrap justify-content-between align-items-end mb-2"><div><h3 class="mb-0">My ID card &amp; authorizations</h3><div class="small text-muted">Your RISE MOTIVE identification card and official field assignment letters</div></div></div><ul class="nav nav-tabs small mb-3">';
    foreach (['id_card.php' => 'Employee ID card', 'authorizations.php' => 'Field authorization letters'] as $f => $l) { echo '<li class="nav-item"><a class="nav-link py-1 ' . ($here === $f ? 'active' : '') . '" href="' . $f . '">' . $l . '</a></li>'; }
    echo '</ul>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . sd_e($_GET[$k]) . '</div>'; } }
}