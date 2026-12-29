<?php
/**
 * NEW FILE: modules/learning/content_common.php — shared start of the ONLINE CONTENT pages (spec 24, batch 62).
 * learning.content: create and edit courses' online outline, lessons and activities · learning.review: academic and
 * quality review · learning.publish: publish, unpublish, archive · learning.courses / settings: catalogue and curricula.
 */
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/lc_content.php';
lc2_ensure($conn);
$LC2_ME = (int) current_user_id();
$LC2_ADMIN = current_user_role() === 'Admin';
$lc2perm = function (string $a) use ($conn): bool { return lcs_can($conn, $a); };

/** Second line of navigation inside Online content. */
function lc2_nav(mysqli $conn, string $active): void
{
    $items = [['content.php', 'Courses & review queue', 'content'], ['catalogue.php', 'Catalogue', 'courses'], ['curricula.php', 'Curricula & coverage', 'courses'], ['products.php', 'Prices & access', 'finance'] /* NEW (batch 63) */, ['submissions.php', 'Marking', 'mark'] /* NEW (batch 63) */, ['questions.php', 'Question bank', 'questions'] /* NEW (batch 69) */, ['assessments.php', 'Assessments', 'questions'] /* NEW (batch 69) */, ['exam_marking.php', 'Exam marking', 'mark'] /* NEW (batch 70) */, ['contributors.php', 'Contributors & tutors', 'contributors'] /* NEW (batch 71) */, ['learners.php', 'Learner records', 'view'] /* NEW (batch 72) */, ['online_analytics.php', 'Online analytics', 'view'] /* NEW (batch 73) */];
    echo '<div class="d-flex flex-wrap gap-1 mb-3">';
    foreach ($items as [$f, $l, $p]) { if ($p === 'finance' ? (lcs_can($conn, 'finance') || lcs_can($conn, 'courses')) : (lcs_can($conn, $p) || (!in_array($p, ['mark', 'questions'], true) && lcs_can($conn, 'content')))) { echo '<a href="' . $f . '" class="btn btn-sm ' . ($f === $active ? 'btn-primary' : 'btn-outline-primary') . '">' . lc2_e($l) . '</a>'; } }
    echo '</div>';
}

/** The workflow buttons of an item, with a note field (revision requests need a reason). */
function lc2_moves_form(string $type, int $id, string $state, callable $perm, string $action): string
{
    $moves = lc2_moves($state, $perm);
    if (!$moves) { return ''; }
    $h = '<form method="post" action="' . lc2_e($action) . '" class="d-flex flex-wrap gap-1 align-items-center">' . lcs_csrf_field() . '<input type="hidden" name="do" value="move"><input type="hidden" name="item_type" value="' . lc2_e($type) . '"><input type="hidden" name="item_id" value="' . $id . '">'
       . '<input name="note" class="form-control form-control-sm" style="max-width:260px" placeholder="Note (needed to request a revision)">';
    foreach ($moves as $to => $label) {
        $cls = $to === 'Revision Requested' ? 'btn-outline-danger' : (in_array($to, ['Unpublished', 'Archived', 'Draft'], true) ? 'btn-outline-secondary' : 'btn-primary');
        $h .= '<button name="to" value="' . lc2_e($to) . '" class="btn btn-sm ' . $cls . '"' . (in_array($to, ['Archived', 'Unpublished'], true) ? ' onclick="return confirm(\'' . lc2_e($label) . '?\')"' : '') . '>' . lc2_e($label) . '</button>';
    }
    return $h . '</form>';
}

/** Workflow history list. */
function lc2_history_html(array $hist): string
{
    if (!$hist) { return '<div class="small text-muted">No step yet.</div>'; }
    $h = '';
    foreach ($hist as $r) { $h .= '<div class="small border-bottom py-1">' . lc2_badge($r['to_status']) . ' <span class="text-muted">from ' . lc2_e($r['from_status'] ?: '—') . ' · v' . (int) $r['version'] . ' · ' . date('d M Y H:i', strtotime($r['at'])) . ' · ' . lc2_e($r['who'] ?: '—') . '</span>' . ($r['note'] ? '<div>' . lc2_e($r['note']) . '</div>' : '') . '</div>'; }
    return $h;
}

/** Handles a workflow step posted from any content page; redirects back. */
function lc2_handle_move(mysqli $conn, string $back, int $me, callable $perm, bool $isAdmin): void
{
    if (($_POST['do'] ?? '') !== 'move') { return; }
    if (!lcs_csrf_ok()) { lcs_go($back, 'error', 'The form expired. Please try again.'); }
    $err = lc2_move($conn, (string) ($_POST['item_type'] ?? ''), (int) ($_POST['item_id'] ?? 0), (string) ($_POST['to'] ?? ''), (string) ($_POST['note'] ?? ''), $me, $perm, $isAdmin);
    lcs_go($back, $err ? 'error' : 'success', $err ?: 'Done: ' . (string) ($_POST['to'] ?? '') . '.');
}