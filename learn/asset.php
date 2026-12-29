<?php
// NEW FILE: learn/asset.php — the homepage pictures kept in assets/images (works when this folder is a sub-domain). Only the listed files are served.
$files = ['lc-logo-160.png' => 'image/png', 'lc-logo-591.jpg' => 'image/jpeg', 'hero-student-480.webp' => 'image/webp', 'hero-student-760.webp' => 'image/webp'];
$n = (string) ($_GET['f'] ?? '');
$f = __DIR__ . '/../assets/images/' . $n;
if (!isset($files[$n]) || !is_file($f)) { http_response_code(404); exit; }
$etag = '"' . md5($n . filemtime($f) . filesize($f)) . '"';
header('Content-Type: ' . $files[$n]); header('Cache-Control: public, max-age=604800'); header('ETag: ' . $etag); header('X-Content-Type-Options: nosniff');
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
header('Content-Length: ' . filesize($f));
readfile($f);