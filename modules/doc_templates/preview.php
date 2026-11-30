<?php
/** NEW FILE: modules/doc_templates/preview.php — a template rendered with SAMPLE data: the saved working copy (GET) or unsaved form changes (POST); ?pdf=1 for the PDF. */
require __DIR__ . '/common.php';
dt_require($conn, 'view');
$t = de_template($conn, (int) ($_GET['id'] ?? 0));
if (!$t) { http_response_code(404); exit('Template not found.'); }
$s = $t['w'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!dt_csrf_ok() || !dtc($conn, 'manage')) { http_response_code(403); exit('Not allowed.'); }
    $s = dt_settings_from_post($conn, $t['w'], $t['doc_type'], null); // preview only: uploaded files are not stored
}
[$v, $blocks] = de_sample($t['doc_type']);
$v['document_number'] = $s['number_prefix'] . '-' . date('Y') . '-0001';
$html = de_render($conn, $s, $v, $blocks);
if (isset($_GET['pdf'])) { de_pdf($s, $html, 'preview-' . $t['doc_type'], false); }
// On-screen: scale the page into the frame.
echo str_replace('<body>', '<body style="margin:0;background:#F1F2F6"><div style="background:#fff;margin:10px auto;max-width:' . ($s['orientation'] === 'L' ? '1000' : '760') . 'px;padding:14px;box-shadow:0 2px 10px rgba(0,0,0,.08)">', str_replace('</body>', '</div></body>', $html));