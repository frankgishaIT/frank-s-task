<?php
ob_start();
/**
 * NEW FILE: portal/learn_file.php — files of the online lessons, ONLY for a learner who may open the lesson (spec 24, batch 63):
 *  ?lesson=&ref=  an image or video of the PUBLISHED lesson
 *  ?lesson=&doc=  a Digital Library reading used by the published lesson (view only, unless the Library allows downloads)
 *  ?attempt=      the learner's own submitted file
 */
require __DIR__ . '/learn_common.php';
require_once __DIR__ . '/../includes/evidence_store.php';
$nf = function () { http_response_code(404); echo 'Not found.'; exit; };
if (isset($_GET['attempt'])) {
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT file_ref, file_name FROM lc_activity_attempts WHERE id = ' . (int) $_GET['attempt'] . " AND customer_id = $cid"));
    if (!$a || !$a['file_ref']) { $nf(); }
    evidence_output($conn, $a['file_ref'], pathinfo((string) $a['file_name'], PATHINFO_FILENAME), null, true);
    exit;
}
if (isset($_GET['activity'])) { // NEW (batch 65): the picture of a "find on the picture" activity
    $A = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, lesson_id, course_id, published_json FROM lc_activities WHERE id = ' . (int) $_GET['activity'] . ' AND published_json IS NOT NULL'));
    if (!$A || !lc3_can_activity($conn, $cid, $A, $LID)) { $nf(); }
    $ref = (string) ((json_decode((string) ((json_decode((string) $A['published_json'], true) ?: [])['definition'] ?? ''), true) ?: [])['image'] ?? '');
    if (!preg_match('/^db:\d+$/', $ref)) { $nf(); }
    evidence_output($conn, $ref, 'activity-picture'); exit;
}
$lid = (int) ($_GET['lesson'] ?? 0);
$L = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, course_id, module_id, published_json FROM lc_lessons WHERE id = $lid AND published_json IS NOT NULL"));
if (!$L || !lc3_can_lesson($conn, $cid, $L, $LID)) { $nf(); }
$snap = json_decode((string) $L['published_json'], true) ?: [];
if (isset($_GET['doc'])) {
    $doc = (int) $_GET['doc'];
    $used = false; foreach ($snap['blocks'] ?? [] as $b) { if ($b['kind'] === 'library' && (int) $b['ref_id'] === $doc) { $used = true; } }
    if (!$used) { $nf(); }
    $d = mysqli_fetch_assoc(mysqli_query($conn, "SELECT d.id, d.title, d.allow_download, v.file_ref, v.original_name FROM lib_documents d JOIN lib_versions v ON v.document_id = d.id AND v.version_no = d.current_version WHERE d.id = $doc AND d.deleted_at IS NULL"));
    if (!$d || !$d['file_ref']) { $nf(); }
    portal_log($conn, $cid, 'learning_reading', $d['title']);
    evidence_output($conn, $d['file_ref'], pathinfo((string) $d['original_name'], PATHINFO_FILENAME), null, false);
    exit;
}
$ref = (string) ($_GET['ref'] ?? '');
if (!preg_match('/^db:\d+$/', $ref) || !in_array($ref, lc3_snapshot_refs($snap), true)) { $nf(); }
evidence_output($conn, $ref, 'lesson-media');