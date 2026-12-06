<?php
/**
 * NEW FILE: modules/dashboard/nav_counts.php — the sidebar's pending-item counters as JSON (spec 18, Task 3).
 * Called by the sidebar every 60 seconds and when the employee returns to the tab. Read-only: nothing is marked.
 */
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start();
}
require '../../config/db.php';
require_role(['Admin', 'Manager', 'Employee']);
require_once '../../includes/access_control.php';
require_once '../../includes/nav_badges.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$counts = [];
try { $counts = nb_counts($conn, (int) current_user_id(), (string) current_user_role()); } catch (Throwable $e) { error_log('nav counts: ' . $e->getMessage()); }
echo json_encode(['counts' => (object) $counts, 'at' => date('c')]);