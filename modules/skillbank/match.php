<?php
/**
 * NEW FILE: modules/skillbank/match.php — JSON for the Tasks forms: recommended employees for the chosen skills, and whether a
 * chosen employee is verified for them. Only for Admins / Managers (who assign tasks) or people who may see skills profiles.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_match.php';
// CHANGED: opened in the browser (e.g. "Match employees" on an RM Insights card) it shows a page, not raw JSON.
// The Tasks forms call it with fetch() and still get JSON.
$asPage = ($_GET['view'] ?? '') === 'page' || (($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'document' && !isset($_GET['user']));
// The Tasks forms are for Admins / Managers; employees' skill gaps are internal.
if (!(in_array($_SESSION['user_role'] ?? '', ['Admin', 'Manager'], true) || sbc($conn, 'profiles'))) { http_response_code(403); echo json_encode(['error' => 'forbidden']); exit; }
$skills = array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['skills'] ?? '')))));
$priority = in_array($_GET['priority'] ?? '', ['Low', 'Medium', 'High'], true) ? $_GET['priority'] : 'Medium';
$user = (int) ($_GET['user'] ?? 0);
if ($asPage) { require __DIR__ . '/match_page.php'; exit; }
header('Content-Type: application/json; charset=UTF-8');
if ($user) {
    [$ok, $gap] = sbm_check_user($conn, $user, $skills, $priority);
    echo json_encode(['check' => ['ok' => $ok, 'gap' => $gap]]); exit;
}
$rows = sbm_rank($conn, $skills, $priority);
echo json_encode(['html' => '<div class="small fw-semibold mb-1" style="color:#0B1A8C">Suggested employees</div>' . sbm_rank_html($rows, 'sbmPick'),
    'rows' => array_map(function ($r) { return ['user' => $r['user'], 'verified' => $r['verified'], 'gaps' => $r['gaps']]; }, $rows)]);