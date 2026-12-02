<?php
/**
 * NEW FILE: modules/tasks/overdue_action.php — missed deadlines: the employee's explanation (reason + evidence) and the
 * supervisor's decision (classification + action). GET ?evidence=<record id> opens the evidence file for those allowed.
 */
require '../../config/db.php';
require_role(['Admin', 'Manager', 'Employee']);
require_once '../../includes/task_overdue.php';
to_ensure($conn);
$me = (int) current_user_id(); $role = current_user_role();
if (isset($_GET['evidence'])) {
    $r = to_rows($conn, 'SELECT * FROM task_overdue WHERE id = ' . (int) $_GET['evidence'])[0] ?? null;
    if (!$r || !$r['evidence_ref'] || ((int) $r['user_id'] !== $me && !to_can_review($conn, $r, $me, $role) && $role !== 'Admin')) { http_response_code(404); exit('Not found.'); }
    require_once '../../includes/evidence_store.php';
    evidence_output($conn, $r['evidence_ref'], 'delay-evidence-' . (int) $r['task_id']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }
$rec = (int) ($_POST['rec'] ?? 0);
$r = to_rows($conn, "SELECT task_id FROM task_overdue WHERE id = $rec")[0] ?? null;
$back = $r ? 'view.php?id=' . (int) $r['task_id'] : 'overdue.php';
if (!hash_equals(to_csrf(), (string) ($_POST['csrf'] ?? ''))) { header('Location: ' . $back . (strpos($back, '?') ? '&' : '?') . 'error=' . urlencode('The page had expired. Please try again.')); exit; }
if (($_POST['do'] ?? '') === 'explain') {
    [$ok, $m] = to_explain($conn, $rec, $me, (string) ($_POST['reason'] ?? ''), (string) ($_POST['explanation'] ?? ''), $_FILES['evidence'] ?? null);
} else {
    [$ok, $m] = to_review($conn, $rec, $me, $role, (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? ''), (string) ($_POST['action'] ?? ''), ($_POST['new_due'] ?? '') ?: null, (int) ($_POST['new_user'] ?? 0) ?: null);
}
header('Location: ' . $back . (strpos($back, '?') ? '&' : '?') . ($ok ? 'success' : 'error') . '=' . urlencode($m));
exit;