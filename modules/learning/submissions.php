<?php
/**
 * NEW FILE: modules/learning/submissions.php — MARKING of learners' practical activities (spec 24, batch 63).
 * Waiting submissions first; the teacher sees the instructions and marking guide of the published activity, the
 * learner's answer / file, gives a score and feedback. The learner sees both in the portal. learning.mark.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_access.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
require_once __DIR__ . '/../../includes/lc_engine.php'; // NEW (batch 65): automatic results, recordings
lcs_require($conn, 'mark');
lc3_ensure($conn);
lc5_ensure($conn);
if (isset($_GET['media'])) { $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT media_ref FROM lc_activity_attempts WHERE id = ' . (int) $_GET['media'])); if (!$a || !$a['media_ref']) { http_response_code(404); exit('Not found'); } evidence_output($conn, $a['media_ref'], 'recording'); exit; }
$st = in_array($_GET['st'] ?? '', ['submitted', 'marked'], true) ? $_GET['st'] : 'submitted';
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
if (isset($_GET['file'])) {
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT file_ref, file_name FROM lc_activity_attempts WHERE id = ' . (int) $_GET['file']));
    if (!$a || !$a['file_ref']) { http_response_code(404); exit('Not found'); }
    evidence_output($conn, $a['file_ref'], pathinfo((string) $a['file_name'], PATHINFO_FILENAME), null, true); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $self = 'submissions.php?id=' . $id;
    if (!lcs_csrf_ok()) { lcs_go($self, 'error', 'The form expired.'); }
    $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_activity_attempts WHERE id = $id"));
    if (!$a) { lcs_go('submissions.php', 'error', 'Not found.'); }
    $score = (float) ($_POST['score'] ?? -1); $fb = mb_substr(trim((string) ($_POST['feedback'] ?? '')), 0, 5000);
    if ($score < 0 || $score > (float) $a['max_score']) { lcs_go($self, 'error', 'The score must be between 0 and ' . (float) $a['max_score'] . '.'); }
    if (mb_strlen($fb) < 3) { lcs_go($self, 'error', 'Write feedback for the learner.'); }
    $now = lc2_now(); $was = $a['status'];
    $s = mysqli_prepare($conn, "UPDATE lc_activity_attempts SET status = 'marked', score = ?, feedback = ?, marked_by = ?, marked_at = ? WHERE id = ?"); mysqli_stmt_bind_param($s, 'dsisi', $score, $fb, $LC2_ME, $now, $id); mysqli_stmt_execute($s);
    $ttl = mysqli_fetch_row(mysqli_query($conn, 'SELECT title FROM lc_activities WHERE id = ' . (int) $a['activity_id']))[0] ?? 'activity';
    $lid = mysqli_fetch_row(mysqli_query($conn, 'SELECT lesson_id FROM lc_activities WHERE id = ' . (int) $a['activity_id']))[0] ?? null;
    lc3_notify($conn, (int) $a['customer_id'], $was === 'marked' ? 'Your mark was updated' : 'Your activity was marked', $ttl . ': ' . (float) $score . ' / ' . (float) $a['max_score'], $lid ? 'learn_lesson.php?id=' . (int) $lid . '#act' . (int) $a['activity_id'] : 'learn_lesson.php?activity=' . (int) $a['activity_id']);
    try { lc_audit($conn, $was === 'marked' ? 'activity_remarked' : 'activity_marked', 'lc_attempt', $id, ['score' => $score], (int) $a['customer_id']); } catch (Throwable $e) { }
    $nx = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM lc_activity_attempts WHERE status = 'submitted' ORDER BY id LIMIT 1"));
    lcs_go($nx ? 'submissions.php?id=' . (int) $nx[0] : 'submissions.php', 'success', 'Marked. The learner sees the score and feedback.');
}
$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, COALESCE(CONCAT(l.first_name, ' (child of ', c.name, ')'), c.name) cname, t.title atitle, k.title ctitle FROM lc_activity_attempts a JOIN customers c ON c.id = a.customer_id LEFT JOIN lc_learners l ON l.id = a.learner_id AND a.learner_id > 0 JOIN lc_activities t ON t.id = a.activity_id JOIN lc_courses k ON k.id = a.course_id
    WHERE a.status = '$st' ORDER BY a.id " . ($st === 'submitted' ? 'ASC' : 'DESC') . ' LIMIT 200'), MYSQLI_ASSOC);
$waitN = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_activity_attempts WHERE status = 'submitted'"))[0];
$cur = $id ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT a.*, COALESCE(CONCAT(l.first_name, ' (child of ', c.name, ')'), c.name) cname, k.title ctitle, t.published_json, t.title atitle FROM lc_activity_attempts a JOIN customers c ON c.id = a.customer_id LEFT JOIN lc_learners l ON l.id = a.learner_id AND a.learner_id > 0 JOIN lc_courses k ON k.id = a.course_id JOIN lc_activities t ON t.id = a.activity_id WHERE a.id = $id")) : null;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'submissions.php');
?>
<div class="row g-3">
<div class="col-xl-5"><div class="card border-0 shadow-sm"><div class="card-body small">
    <div class="d-flex gap-1 mb-2"><a href="?st=submitted" class="btn btn-sm <?= $st === 'submitted' ? 'btn-primary' : 'btn-outline-primary'; ?>">Waiting (<?= $waitN; ?>)</a><a href="?st=marked" class="btn btn-sm <?= $st === 'marked' ? 'btn-primary' : 'btn-outline-primary'; ?>">Marked</a></div>
    <div class="list-group list-group-flush"><?php foreach ($rows as $r) { ?><a href="?st=<?= $st; ?>&id=<?= (int) $r['id']; ?>" class="list-group-item list-group-item-action px-1 py-1 <?= (int) $r['id'] === $id ? 'active' : ''; ?>">
        <div class="d-flex justify-content-between"><b><?= lc2_e($r['cname']); ?></b><span><?= date('d M H:i', strtotime($r['created_at'])); ?></span></div><div><?= lc2_e($r['atitle']); ?> · <?= lc2_e($r['ctitle']); ?><?= $r['status'] === 'marked' ? ' · ' . (float) $r['score'] . '/' . (float) $r['max_score'] . (!empty($r['auto']) ? ' · auto' : '') : ''; ?></div></a><?php } ?>
    <?php if (!$rows) { ?><div class="text-muted">Nothing here.</div><?php } ?></div></div></div></div>
<div class="col-xl-7"><?php if ($cur) { $ps = json_decode((string) $cur['published_json'], true) ?: []; $def = json_decode((string) ($ps['definition'] ?? ''), true) ?: []; ?>
    <div class="card border-0 shadow-sm"><div class="card-body small">
        <h6 class="mb-0"><?= lc2_e($cur['atitle']); ?></h6><div class="text-muted mb-2"><?= lc2_e($cur['ctitle']); ?> · <?= lc2_e($cur['cname']); ?> RMC<?= str_pad((string) $cur['customer_id'], 6, '0', STR_PAD_LEFT); ?> · submitted <?= date('d M Y H:i', strtotime($cur['created_at'])); ?></div>
        <details class="mb-2"><summary>Instructions</summary><?= rc_render((string) ($ps['instructions'] ?? '')); ?></details>
        <?php if (!empty($def['rubric'])) { ?><div class="p-2 rounded mb-2" style="background:#FFF0E6;color:#8A3305"><b>Marking guide:</b> <span style="white-space:pre-line"><?= lc2_e($def['rubric']); ?></span></div><?php } ?>
        <div class="border rounded p-2 mb-2"><b>Answer</b><?php if ($cur['answer'] && empty($cur['auto'])) { ?><div style="white-space:pre-line"><?= lc2_e($cur['answer']); ?></div><?php } elseif (empty($cur['auto'])) { ?><div class="text-muted">No text.</div><?php } ?>
            <?php if ($cur['file_ref']) { ?><a href="?file=<?= (int) $cur['id']; ?>"><i class="bi bi-paperclip"></i> <?= lc2_e($cur['file_name']); ?></a><?php } ?>
            <?php if (!empty($cur['media_ref'])) { ?><div class="mt-1"><video controls preload="metadata" src="?media=<?= (int) $cur['id']; ?>" style="max-width:100%;max-height:320px"></video><div class="text-muted"><i class="bi bi-mic"></i> <?= lc2_e($cur['media_name']); ?></div></div><?php } ?>
            <?php if (!empty($cur['result_json']) && ($g = json_decode((string) $cur['result_json'], true))) { ?><div class="mt-1"><span class="badge bg-light text-dark border">marked automatically</span><?= lc5_result_html($g, true); ?></div><?php } ?></div>
        <form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>">
            <div class="row g-1"><div class="col-4"><label class="form-label mb-0">Score (of <?= (float) $cur['max_score']; ?>)</label><input type="number" name="score" step="0.5" min="0" max="<?= (float) $cur['max_score']; ?>" class="form-control form-control-sm" value="<?= lc2_e($cur['score'] ?? (!empty($cur['result_json']) && ($sg = json_decode((string) $cur['result_json'], true)) ? lc5_score($sg, (float) $cur['max_score']) : '')); ?>" required></div>
            <div class="col-12"><textarea name="feedback" rows="4" class="form-control form-control-sm" maxlength="5000" placeholder="Feedback the learner will read" required><?= lc2_e($cur['feedback']); ?></textarea></div></div>
            <button class="btn btn-primary btn-sm mt-2"><?= $cur['status'] === 'marked' ? 'Update the mark' : 'Save mark and feedback'; ?></button></form>
    </div></div>
<?php } else { ?><div class="card border-0 shadow-sm"><div class="card-body small text-muted">Choose a submission.</div></div><?php } ?></div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>