<?php
/** NEW FILE: modules/projects/common.php — shared start of the RM Targets pages (spec 18, Task 4). */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php'; // production config/db.php does not load it
require_once __DIR__ . '/../../includes/rm_targets.php';
require_role(['Admin', 'Manager', 'Employee']);
tg_ensure($conn);
$TG_ME = (int) current_user_id();
/** Permission + the page's own role rule on top (as before: only management defines, changes, deletes or cancels targets). */
function tgc(string $a): bool
{
    global $conn; $role = current_user_role();
    if ($role === 'Admin') { return true; }
    if (in_array($a, ['create', 'edit', 'delete', 'cancel'], true) && $role !== 'Manager') { return false; }
    return access_can('projects.' . $a, $conn);
}
if (empty($_SESSION['tg_csrf'])) { $_SESSION['tg_csrf'] = bin2hex(random_bytes(16)); }
function tg_csrf_ok(): bool { return hash_equals((string) $_SESSION['tg_csrf'], (string) ($_POST['csrf'] ?? '')); }
function tg_csrf_field(): string { return '<input type="hidden" name="csrf" value="' . $_SESSION['tg_csrf'] . '">'; }
function tg_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
function tg_alerts_html(): string { $h = ''; foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { $h .= '<div class="alert alert-' . $c . ' py-2 small">' . tg_e($_GET[$k]) . '</div>'; } } return $h; }
function tg_users(mysqli $conn): array { $o = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, names FROM users WHERE is_active = 1 ORDER BY names"), MYSQLI_ASSOC) as $u) { $o[(int) $u['id']] = $u['names']; } return $o; }
try { tg_sweep($conn); } catch (Throwable $e) { error_log('tg_sweep: ' . $e->getMessage()); }