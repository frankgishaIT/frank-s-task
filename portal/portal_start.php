<?php
// portal/_start.php — shared start of every signed-in portal page.
require_once __DIR__ . '/../includes/portal_helpers.php';
require_once __DIR__ . '/../includes/portal_layout.php';
$conn = portal_boot();
$me = portal_require_login($conn);
$cid = (int) $me['id'];
$GLOBALS['PORTAL_RECORDS_ON'] = (int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM portal_record_types WHERE is_enabled = 1'))[0] > 0;
// NEW: unread customer notifications (RM Loans / RM Invest).
// NEW: RM Digital Library in the portal (on when the Library allows customers).
try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM lib_settings WHERE name = 'aud_portal_enabled'")); $GLOBALS['PORTAL_LIBRARY_ON'] = $r ? $r[0] === '1' : true; } catch (Throwable $e) { $GLOBALS['PORTAL_LIBRARY_ON'] = false; }
// NEW (Phase 5): "My Agreements" appears once the customer has an agreement sent to them; the number waiting is shown.
try { $agr = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*), SUM(status IN ('Awaiting Customer Review', 'Awaiting Electronic Signature')) FROM sa_agreements WHERE customer_id = $cid AND (status IN ('Awaiting Customer Review', 'Awaiting Electronic Signature', 'Signed Electronically', 'Signed Physically', 'Rejected', 'Expired') OR signed_version IS NOT NULL)"));
      $GLOBALS['PORTAL_AGR_ON'] = (int) $agr[0] > 0; $GLOBALS['PORTAL_AGR_WAIT'] = (int) $agr[1]; } catch (Throwable $e) { $GLOBALS['PORTAL_AGR_ON'] = false; $GLOBALS['PORTAL_AGR_WAIT'] = 0; }
// NEW (RM SkillBank recruitment): "Job Opportunities" appears in the menu only while something is open or the customer has applied.
try { $GLOBALS['PORTAL_JOBS'] = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_opportunities WHERE status = 'Published' AND show_portal = 1 AND (apply_close IS NULL OR apply_close >= '" . date('Y-m-d') . "')"))[0];
      $GLOBALS['PORTAL_JOBS_ON'] = $GLOBALS['PORTAL_JOBS'] > 0 || (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_applications WHERE customer_id = $cid"))[0] > 0; } catch (Throwable $e) { $GLOBALS['PORTAL_JOBS'] = 0; $GLOBALS['PORTAL_JOBS_ON'] = false; }
try { $GLOBALS['PORTAL_UNREAD'] = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM portal_notifications WHERE customer_id = $cid AND read_at IS NULL"))[0]; } catch (Throwable $e) { $GLOBALS['PORTAL_UNREAD'] = 0; }
// NEW (batch 64): CHILD MODE — a parent handed the device to a child: only the child's online learning can be opened.
if (!empty($_SESSION['lc_child_mode'])) {
    $GLOBALS['LC_CHILD_MODE'] = true; $GLOBALS['PORTAL_UNREAD'] = 0;
    if (!in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['learn.php', 'learn_course.php', 'learn_lesson.php', 'learn_file.php', 'learn_family.php', 'learn_exam.php', 'learn_progress.php', 'library_doc.php', 'library_file.php', 'logout.php'], true)) { header('Location: learn.php'); exit; }
}