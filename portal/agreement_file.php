<?php
/**
 * NEW FILE: portal/agreement_file.php — the customer's own agreement: a version sent to them (on screen with ?html=1, or PDF;
 * ?dl=1 downloads). Drafts and versions never sent are not available. Signed versions include the signature record.
 */
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/doc_guard.php'; // NEW (spec 20, Task 2): a failure shows a clear message and is recorded for staff
dg_guard($conn, 'agreement', (string) ($_GET['id'] ?? ''), isset($cid) ? (int) $cid : null);
require_once __DIR__ . '/../includes/sa_helpers.php';
sa_ensure($conn);
$id = (int) ($_GET['id'] ?? 0);
$a = sa_get($conn, $id);
if (!$a || (int) $a['customer_id'] !== $cid) { http_response_code(404); exit('Not found.'); }
$ver = (int) ($_GET['v'] ?? $a['version']);
$sentCurrent = in_array($a['status'], SA_PORTAL, true) && $ver === (int) $a['version'];
$signedOne = (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM sa_versions WHERE agreement_id = $id AND version = $ver AND state IN ('Signed Electronically', 'Signed Physically')"));
if (!$sentCurrent && !$signedOne) { http_response_code(404); exit('Not available.'); }
$v = sa_version($conn, $id, $ver);
if (!$v) { http_response_code(404); exit('Not found.'); }
if (!empty($_GET['html'])) {
    header('Content-Type: text/html; charset=utf-8');
    $ev = sa_evidence_html($conn, $a, $v);
    echo $ev !== '' ? str_replace('</body>', '<hr style="margin:30px 0">' . $ev . '</body>', $v['html']) : $v['html'];
    exit;
}
sa_log($conn, $id, null, $cid, 'downloaded by customer', 'v' . $ver);
sa_pdf($conn, $a, $v, !empty($_GET['dl']));