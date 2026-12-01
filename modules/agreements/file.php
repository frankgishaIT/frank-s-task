<?php
/**
 * NEW FILE: modules/agreements/file.php — a version of an agreement (PDF; ?html=1 for the on-screen view; ?dl=1 to download)
 * or the scanned copy of a physical signature (?scan=<signature id>). Only for people who may see the agreement; every
 * download of a signed document is logged.
 */
require __DIR__ . '/common.php';
sa_require($conn, 'view');
$id = (int) ($_GET['id'] ?? 0);
$a = sa_get($conn, $id);
if (!$a || !sa_may_see($conn, $a, $SA_ME)) { http_response_code(404); exit('Not found.'); }
if (!empty($_GET['scan'])) {
    $s = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM sa_signatures WHERE id = ' . (int) $_GET['scan'] . ' AND agreement_id = ' . $id));
    if (!$s || !$s['file_ref']) { http_response_code(404); exit('Not found.'); }
    sa_log($conn, $id, $SA_ME, null, 'signed copy opened', 'v' . (int) $s['version']);
    evidence_output($conn, $s['file_ref'], $a['number'] . '-v' . (int) $s['version'] . '-signed-copy');
}
$v = sa_version($conn, $id, (int) ($_GET['v'] ?? $a['version']));
if (!$v) { http_response_code(404); exit('Not generated yet.'); }
if (!empty($_GET['html'])) {
    header('Content-Type: text/html; charset=utf-8');
    $ev = sa_evidence_html($conn, $a, $v);
    echo $ev !== '' ? str_replace('</body>', '<hr style="margin:30px 0">' . $ev . '</body>', $v['html']) : $v['html'];
    exit;
}
if (in_array($v['state'], SA_SIGNED, true)) { sa_log($conn, $id, $SA_ME, null, 'signed document downloaded', 'v' . (int) $v['version']); }
sa_pdf($conn, $a, $v, !empty($_GET['dl']));