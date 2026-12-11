<?php
// NEW FILE: portal/tasker_file.php — a file of one of MY tasks (RM Tasker). Never another Tasker's.
require_once __DIR__ . '/../includes/portal_helpers.php';
$conn = portal_boot();
require_once __DIR__ . '/../includes/dl_portal.php';
$t = dlp_require($conn);
require_once __DIR__ . '/../includes/doc_guard.php'; // NEW (spec 20, Task 2)
dg_guard($conn, 'tasker_file', (string) ($_GET['f'] ?? ''), null);
$d = dlp_own($conn, $t, (string) ($_GET['ref'] ?? ''));
$f = $d ? mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_files WHERE id = ' . (int) ($_GET['f'] ?? 0) . ' AND delegation_id = ' . (int) $d['id'])) : null;
if (!$f) { http_response_code(404); exit('File not found.'); }
// NEW (Task 2): customer documents only while the task is this Tasker's (not after it was reassigned or cancelled)
if ($f['kind'] === 'info' && in_array($d['status'], ['Reassigned', 'Cancelled', 'Rejected'], true)) { http_response_code(403); exit('This document is no longer available to you.'); }
require_once __DIR__ . '/../includes/evidence_store.php';
evidence_output($conn, $f['ref'], pathinfo((string) $f['name'], PATHINFO_FILENAME) ?: 'task_file');