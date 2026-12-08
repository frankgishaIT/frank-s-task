<?php
/**
 * NEW (Task 2 fix): serves the Rwanda District -> Sector -> Cell -> Village list to the customer form as a script.
 * The form used to load includes/rwanda_locations_full.js straight from the web server; on the live server that request
 * failed, so the list now comes through PHP. Read from the same file the server uses to check the choices.
 * Public administrative divisions only: no login, no database.
 */
require_once __DIR__ . '/../../includes/customer_profile.php';
header('Content-Type: application/javascript; charset=utf-8');
header('X-Content-Type-Options: nosniff');
$file = __DIR__ . '/../../includes/rwanda_locations_full.js';
if (!is_file($file)) {
    header('Cache-Control: no-store');
    echo "var RW_LOC = {}; var RW_LOC_PROBLEM = 'missing';\n";
    exit;
}
$tree = cp_rw_tree();
if (!$tree) {
    header('Cache-Control: no-store');
    echo "var RW_LOC = {}; var RW_LOC_PROBLEM = 'unreadable';\n";
    exit;
}
$etag = '"rw-' . md5_file($file) . '"';
header('Cache-Control: public, max-age=604800');
header('ETag: ' . $etag);
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
echo 'var RW_LOC = ' . json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ";\n";