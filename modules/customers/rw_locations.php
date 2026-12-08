<?php
/**
 * NEW (Task 2 fix): serves the Rwanda District -> Sector -> Cell -> Village list to the customer form as a script.
 * The list is read on the server (includes/rwanda_locations_data.php, or the older .json / .js copies) by cp_rw_tree(),
 * the same function that checks the choices when the form is saved. Public divisions only: no login, no database.
 */
require_once __DIR__ . '/../../includes/customer_profile.php';
header('Content-Type: application/javascript; charset=utf-8');
header('X-Content-Type-Options: nosniff');
$tree = cp_rw_tree();
if (!$tree) {
    header('Cache-Control: no-store');
    $inc = realpath(__DIR__ . '/../../includes') ?: '';
    $has = is_file($inc . '/rwanda_locations_data.php') ? 'unreadable' : 'missing';
    // the folder checked is shown only as a comment, to help find a file put in the wrong place
    echo '/* checked folder: ' . str_replace('*/', '', $inc) . " */\nvar RW_LOC = {}; var RW_LOC_PROBLEM = '" . $has . "';\n";
    exit;
}
$etag = '"rw-' . md5(json_encode(array_keys($tree)) . count($tree, COUNT_RECURSIVE)) . '"';
header('Cache-Control: public, max-age=604800');
header('ETag: ' . $etag);
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
echo 'var RW_LOC = ' . json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ";\n";