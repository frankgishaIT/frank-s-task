<?php
/** NEW FILE: modules/service_queue/common.php — shared start of the RM Service Queue pages (spec 18, Task 1). */
require __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php'; // production config/db.php does not load it
require_once __DIR__ . '/../../includes/service_queue.php';
require_role(['Admin', 'Manager', 'Employee']);
sq_ensure($conn);
$SQ_ME = (int) current_user_id();
function sqc(string $a): bool { global $conn; return current_user_role() === 'Admin' || access_can('service_queue.' . $a, $conn); }
if (empty($_SESSION['sq_csrf'])) { $_SESSION['sq_csrf'] = bin2hex(random_bytes(16)); }
function sq_csrf_ok(): bool { return hash_equals((string) $_SESSION['sq_csrf'], (string) ($_POST['csrf'] ?? '')); }
function sq_csrf_field(): string { return '<input type="hidden" name="csrf" value="' . $_SESSION['sq_csrf'] . '">'; }
function sq_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
function sq_tabs(string $here): void
{
    $t = ['index.php' => 'Queue'];
    if (sqc('create')) { $t['new.php'] = 'New ticket'; }
    if (sqc('reports') && is_file(__DIR__ . '/reports.php')) { $t['reports.php'] = 'Reports'; }
    if (sqc('settings') || sqc('assign')) { $t['settings.php'] = 'Public link & settings'; }
    echo '<div class="d-flex flex-wrap justify-content-between align-items-end mb-2"><div><h3 class="mb-0">RM Service Queue</h3><div class="small text-muted">Customer tickets: who is waiting, who serves them, and how long it takes.</div></div></div>';
    echo '<ul class="nav nav-tabs small mb-3">';
    foreach ($t as $f => $l) { echo '<li class="nav-item"><a class="nav-link py-1 ' . ($here === $f ? 'active' : '') . '" href="' . $f . '">' . $l . '</a></li>'; }
    echo '</ul>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . sq_e($_GET[$k]) . '</div>'; } }
}
/** "14:05" today, "05 Dec 14:05" otherwise. */
function sq_t(?string $dt): string { if (!$dt) { return '—'; } $ts = strtotime($dt); return date('Y-m-d', $ts) === date('Y-m-d') ? date('H:i', $ts) : date('d M H:i', $ts); }
try { sq_sweep($conn); } catch (Throwable $e) { error_log('sq_sweep: ' . $e->getMessage()); }