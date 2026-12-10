<?php
/**
 * NEW FILE: portal/proforma_pdf.php — the signed-in customer's PROFORMA (quotation) as a PDF.
 * Same document as staff see (modules/sales/proforma.php), only for the customer's OWN proformas.
 */
ob_start();
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/doc_guard.php'; // NEW (spec 20, Task 2): a failure shows a clear message and is recorded for staff
dg_guard($conn, 'proforma', (string) ($_GET['id'] ?? ''), isset($cid) ? (int) $cid : null);
require_once __DIR__ . '/../includes/proforma_helpers.php';
pf_ensure($conn);
$pid = pf_id_from_ref((string) ($_GET['id'] ?? ''));
$own = $pid ? mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM proformas WHERE id = ' . $pid . ' AND customer_id = ' . (int) $cid . " AND status <> 'Cancelled'")) : null;
if (!$own) { ob_end_clean(); http_response_code(404); echo 'Proforma not found in your account.'; exit; }
portal_log($conn, $cid, 'proforma_viewed', pf_ref($pid));
$_GET['id'] = $pid;
define('RM_PROFORMA_COPY', true);
while (ob_get_level()) { ob_end_clean(); }
require __DIR__ . '/../modules/sales/proforma.php';