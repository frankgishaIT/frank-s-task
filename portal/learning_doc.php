<?php
/**
 * NEW FILE: portal/learning_doc.php — the student's OWN documents in the Customer Portal: transcript (provisional
 * until results are published, then final) and certificate PDF. Only for registered students, only their own records.
 */
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/lc_finance.php'; // CHANGED (stage 3)
lc_fin_ensure($conn);
$type = (string) ($_GET['type'] ?? '');
require_once __DIR__ . '/../includes/doc_guard.php'; // NEW (spec 20, Task 2): a failure shows a clear message and is recorded for staff
dg_guard($conn, 'learning_' . preg_replace('/[^a-z]/', '', $type), (string) ($_GET['app'] ?? $_GET['enrollment'] ?? $_GET['id'] ?? ''), $cid);
if ($type === 'admission') {
    // NEW (stage 3): the applicant's own admission letter (application linked to this customer, status Accepted)
    $s = mysqli_prepare($conn, 'SELECT id FROM lc_applications WHERE ref = ? AND customer_id = ?'); $ref = (string) ($_GET['app'] ?? ''); mysqli_stmt_bind_param($s, 'si', $ref, $cid); mysqli_stmt_execute($s);
    $aid = (int) (mysqli_fetch_row(mysqli_stmt_get_result($s))[0] ?? 0); $a = $aid ? lc_application($conn, $aid) : null;
    if (!$a || $a['status'] !== 'Accepted') { dg_message('This admission letter is not available in your account.'); } // CHANGED (spec 20): a readable page, also inside the viewer
    lc_audit($conn, 'admission_letter_download', 'application', $aid, ['portal' => true], $cid);
    require_once __DIR__ . '/../includes/lc_admission.php'; // CHANGED: the issued letter from the Admission letter template (numbered, frozen)
    lc_adm_output($conn, $a, null);
    exit;
}
if ($type === 'internship') {
    // NEW (stage 4): own internship completion letter (approved by HR)
    require_once __DIR__ . '/../includes/lc_internship.php'; lc_int_ensure($conn);
    $ia = lc_int_app($conn, (int) ($_GET['id'] ?? 0));
    if (!$ia || (int) $ia['customer_id'] !== $cid) { dg_message('This letter is not available in your account.'); }
    try { $html = lc_int_letter_html($conn, $ia); } catch (RuntimeException $e) { dg_message($e->getMessage(), 409, 'Letter not available yet'); }
    lc_audit($conn, 'internship_letter_download', 'internship', (int) $ia['id'], ['portal' => true], $cid);
    lc_pdf_output($html, 'internship-' . $ia['ref'] . '.pdf'); exit;
}
if (!lc_is_student($conn, $cid)) { dg_message('This document is for registered students only.', 403); }
if ($type === 'transcript') {
    $eid = (int) ($_GET['enrollment'] ?? 0);
    $own = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM lc_enrollments WHERE id = $eid AND customer_id = $cid"));
    if (!$own) { dg_message('This transcript is not available in your account.'); }
    // NEW (stage 3): clearance policy may hold back the FINAL transcript while fees are overdue (the provisional one stays available)
    $eRow = mysqli_fetch_assoc(mysqli_query($conn, "SELECT class_id FROM lc_enrollments WHERE id = $eid"));
    $isFinal = $eRow && $eRow['class_id'] && lc_published_result($conn, (int) $eRow['class_id'], $cid);
    if ($isFinal && !lc_clearance_ok($conn, $cid, 'documents')) { dg_message('Your final transcript is available once the overdue fees are paid.', 409, 'Transcript on hold'); }
    lc_audit($conn, 'transcript_download', 'enrollment', $eid, ['portal' => true], $cid);
    require_once __DIR__ . '/../includes/lc_docs.php';
    lc_doc_transcript_output($conn, $eid, 'portal'); // CHANGED: active transcript template
    exit;
}
if ($type === 'certificate') {
    $c = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_certificates WHERE id = ' . (int) ($_GET['id'] ?? 0) . " AND customer_id = $cid AND status = 'Valid'"));
    if (!$c) { dg_message('This certificate is not available in your account.'); }
    if (!lc_clearance_ok($conn, $cid, 'documents')) { dg_message('Your certificate is available once the overdue fees are paid.', 409, 'Certificate on hold'); }
    lc_audit($conn, 'certificate_download', 'certificate', (int) $c['id'], ['portal' => true], $cid);
    require_once __DIR__ . '/../includes/lc_docs.php';
    lc_doc_certificate_output($conn, $c, 'portal'); // CHANGED: the certificate's own approved template version
    exit;
}
header('Location: learning.php?tab=learning');