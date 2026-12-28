<?php
/**
 * NEW FILE: modules/learning/content_file.php — shows an image or video of a lesson to staff who work on content
 * (spec 24). Only files used by a lesson block are served.
 */
require __DIR__ . '/content_common.php';
lcs_require($conn, 'content');
require_once __DIR__ . '/../../includes/evidence_store.php';
$ref = (string) ($_GET['ref'] ?? '');
$s = mysqli_prepare($conn, 'SELECT id FROM lc_lesson_blocks WHERE file_ref = ? LIMIT 1'); mysqli_stmt_bind_param($s, 's', $ref); mysqli_stmt_execute($s);
if (!preg_match('/^db:\d+$/', $ref) || !mysqli_fetch_row(mysqli_stmt_get_result($s))) { http_response_code(404); exit('Not found'); }
evidence_output($conn, $ref, 'lesson-media');