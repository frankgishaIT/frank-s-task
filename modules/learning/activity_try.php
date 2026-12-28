<?php
/**
 * NEW FILE: modules/learning/activity_try.php — TRY AN ACTIVITY AS A LEARNER (spec 24 §3.1, batch 65).
 * Shows the CURRENT version (draft included) exactly as learners will see it, marks it and shows every right answer.
 * Nothing is saved. ?img=ID serves the picture of a "find on the picture" activity to content staff.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_engine.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
if (!lcs_can($conn, 'content') && !lcs_can($conn, 'review') && !lcs_can($conn, 'mark')) { lcs_deny(); }
if (isset($_GET['img'])) {
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT definition FROM lc_activities WHERE id = ' . (int) $_GET['img']));
    $ref = (string) ((json_decode((string) ($a['definition'] ?? ''), true) ?: [])['image'] ?? '');
    if (!preg_match('/^db:\d+$/', $ref)) { http_response_code(404); exit('Not found'); }
    evidence_output($conn, $ref, 'activity-picture'); exit;
}
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$A = mysqli_fetch_assoc(mysqli_query($conn, "SELECT a.*, l.title ltitle FROM lc_activities a LEFT JOIN lc_lessons l ON l.id = a.lesson_id WHERE a.id = $id"));
if (!$A || !lc5_is_auto((string) $A['type'])) { lcs_go('content.php', 'error', 'Only automatic activities can be tried here.'); }
$d = json_decode((string) $A['definition'], true) ?: [];
$seed = lc5_seed($conn, $id, 'staff:' . (int) current_user_id());
$key = 'lc5_try_' . $id; $state = $_SESSION[$key] ?? ['pos' => 0, 'picks' => []];
$grade = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go('activity_try.php?id=' . $id, 'error', 'The form expired.'); }
    if (($_POST['do'] ?? '') === 'restart') { unset($_SESSION[$key]); header('Location: activity_try.php?id=' . $id); exit; }
    if ($A['type'] === 'steps') {
        $pk = lc5_step_pick($d, $seed, (int) $state['pos'], (string) ($_POST['r'] ?? ''));
        if ($pk !== null) { $state['picks'][$state['pos']] = $pk; $state['pos']++; $_SESSION[$key] = $state; }
        if ($state['pos'] >= count($d['items'] ?? [])) { $grade = lc5_grade('steps', $d, $seed, $state['picks']); }
    } else {
        $grade = lc5_grade((string) $A['type'], $d, $seed, $_POST['r'] ?? []);
    }
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h5 class="mb-0">Try: <?= lc2_e($A['title']); ?> <span class="text-muted small"><?= lc2_e(lc5_label((string) $A['type'])); ?> · <?= lc2_e($A['status']); ?></span></h5>
    <?php if ($A['lesson_id']) { ?><a href="lesson.php?id=<?= (int) $A['lesson_id']; ?>#act<?= $id; ?>" class="btn btn-outline-secondary btn-sm">Back to the lesson</a><?php } ?></div>
<div class="alert alert-light border small py-2">Preview of the current version. Nothing is saved; right answers are always shown here.</div>
<div class="row g-3"><div class="col-xl-8"><div class="card border-0 shadow-sm"><div class="card-body">
    <div class="mb-2 small"><?= rc_render((string) $A['instructions']); ?></div>
    <?php if ($grade) { ?><div class="p-2 rounded mb-2 small" style="background:#F3F5FF"><?= lc5_result_html($grade, true); ?><div class="mt-1"><?= $grade['total'] && 100 * $grade['right'] / $grade['total'] >= (int) ($d['pass_pct'] ?? 50) ? '<b style="color:#0A7A4B">Passed</b>' : '<b style="color:#B42318">Not passed</b>'; ?> (pass mark <?= (int) ($d['pass_pct'] ?? 50); ?>%) · score <?= lc5_score($grade, (float) $A['marks']); ?> / <?= (float) $A['marks']; ?></div></div><?php } ?>
    <?php if (!$grade || $A['type'] !== 'steps') { ?><form method="post" data-no-search><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>">
        <?= lc5_form((string) $A['type'], $d, $seed, $state, 'activity_try.php?img=' . $id); ?>
        <button class="btn btn-primary btn-sm mt-2"><?= $A['type'] === 'steps' ? 'Choose' : 'Check my answers'; ?></button></form><?php } ?>
    <form method="post" class="mt-2"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="restart" class="btn btn-link btn-sm p-0">Start again</button></form>
</div></div></div></div>
<?= lc5_assets(); ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>