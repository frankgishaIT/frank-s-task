<?php
/** NEW FILE: modules/learning/document.php — PDF: certificate (?type=certificate&id=) or transcript (?type=transcript&enrollment=), provisional until results are published. */
require __DIR__ . '/common.php';
$type = (string) ($_GET['type'] ?? '');
if ($type === 'certificate') {
    $c = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_certificates WHERE id = ' . (int) ($_GET['id'] ?? 0)));
    $k = $c ? lc_class($conn, (int) $c['class_id']) : null;
    if (!$c || !$k || !in_array(lcs_class_role($conn, $k), ['manage', 'view'], true)) { lcs_deny(); }
    lc_audit($conn, 'certificate_open', 'certificate', (int) $c['id'], null, (int) $c['customer_id']);
    require_once __DIR__ . '/../../includes/lc_docs.php';
    lc_doc_certificate_output($conn, $c, 'staff', !empty($_GET['dl'])); // CHANGED: the certificate's own approved template version
    exit;
}
if ($type === 'transcript') {
    $eid = (int) ($_GET['enrollment'] ?? 0);
    $e = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_enrollments WHERE id = $eid"));
    if (!$e) { lcs_deny(); }
    $k = $e['class_id'] ? lc_class($conn, (int) $e['class_id']) : null;
    $ok = $k ? lcs_class_role($conn, $k) !== null : (lcs_can($conn, 'view') && lcs_branch_ok($conn, $e['branch_id'] ? (int) $e['branch_id'] : null));
    if (!$ok) { lcs_deny(); }
    lc_audit($conn, 'transcript_open', 'enrollment', $eid, null, (int) $e['customer_id']);
    require_once __DIR__ . '/../../includes/lc_docs.php';
    lc_doc_transcript_output($conn, $eid, 'staff', !empty($_GET['dl'])); // CHANGED: active transcript template
    exit;
}
if ($type === 'admission') {
    // NEW (stage 3): admission letter (admitted applicants only)
    lcs_require($conn, 'admissions');
    $a = lc_application($conn, (int) ($_GET['application'] ?? 0));
    if (!$a || !lcs_branch_ok($conn, (int) $a['branch_id'] ?: null)) { lcs_deny(); }
    if ($a['status'] !== 'Accepted') { lcs_go('application.php?id=' . (int) $a['id'], 'error', 'The admission letter exists only for admitted applicants.'); }
    lc_audit($conn, 'admission_letter', 'application', (int) $a['id']);
    require_once __DIR__ . '/../../includes/lc_admission.php'; // CHANGED: the issued letter from the Admission letter template (numbered, frozen)
    try { lc_adm_output($conn, $a, (int) ($_SESSION['user_id'] ?? 0) ?: null, !empty($_GET['dl'])); }
    catch (Throwable $e) { lc_adm_problem($conn, (int) $a['id'], $e->getMessage()); lcs_go('application.php?id=' . (int) $a['id'], 'error', 'The admission letter could not be produced: ' . $e->getMessage()); } // NEW (batch 74)
    exit;
}
lcs_go('index.php', 'error', 'Unknown document.');