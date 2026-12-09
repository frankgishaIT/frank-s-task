<?php
// NEW FILE: portal/tasker_declaration.php — a Task Completion Declaration of one of MY tasks (RM Tasker). Never another Tasker's.
require_once __DIR__ . '/../includes/portal_helpers.php';
$conn = portal_boot();
require_once __DIR__ . '/../includes/dl_portal.php';
require_once __DIR__ . '/../includes/dl_agreements.php';
$t = dlp_require($conn);
$d = dlp_own($conn, $t, (string) ($_GET['ref'] ?? ''));
$x = $d ? mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_declarations WHERE id = ' . (int) ($_GET['id'] ?? 0) . ' AND delegation_id = ' . (int) $d['id'] . ' AND party_id = ' . (int) $t['id'])) : null;
if (!$x) { http_response_code(404); exit('Declaration not found.'); }
dla_decl_pdf($conn, $x, false);