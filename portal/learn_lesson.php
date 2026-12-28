<?php
/**
 * NEW FILE: portal/learn_lesson.php — A LESSON for the learner (spec 24, batch 63). Shows the PUBLISHED version only
 * (what was approved), records time spent and where the learner stopped, "mark as done", previous / next lesson,
 * and the practical activities with the learner's submissions and the teacher's marks and feedback.
 * ?id=lesson, or ?activity=id for an activity bought on its own.
 */
require __DIR__ . '/learn_common.php';
require_once __DIR__ . '/../includes/evidence_store.php';
$lid = (int) ($_GET['id'] ?? $_POST['id'] ?? 0); $aOnly = (int) ($_GET['activity'] ?? $_POST['activity'] ?? 0);
$L = $lid ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, course_id, module_id, title, published_json FROM lc_lessons WHERE id = $lid AND published_json IS NOT NULL")) : null;
$A1 = $aOnly ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_activities WHERE id = $aOnly AND published_json IS NOT NULL")) : null;
$okL = $L && lc3_can_lesson($conn, $cid, $L, $LID);
$okA = $A1 && lc3_can_activity($conn, $cid, $A1, $LID);
$timeUp = lc3p_time_up();
$self = $L ? 'learn_lesson.php?id=' . $lid : 'learn_lesson.php?activity=' . $aOnly;
if (!$okL && !$okA) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') { http_response_code(403); exit; }
    $cId = $L['course_id'] ?? ($A1['course_id'] ?? 0);
    portal_header('Lesson', $me); echo '<div class="card"><div class="card-body text-center text-muted py-5">This lesson is not open for you.' . ($cId ? ' <a href="learn_course.php?id=' . (int) $cId . '">See the course and how to get access</a>' : ' <a href="learn.php">Online courses</a>') . '</div></div>'; portal_footer(); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    if (!portal_csrf_ok()) { if ($do === 'ping') { http_response_code(400); exit; } lc3p_go($self, 'error', 'The page expired. Please try again.'); }
    if ($do === 'ping' && $L) { $sec = min(60, max(0, (int) ($_POST['seconds'] ?? 0))); lc3_touch($conn, $cid, $L, $sec, false, $LID); lc4_add_seconds($conn, $cid, $LID, $sec); header('Content-Type: application/json'); echo json_encode(['ok' => true, 'time_up' => lc3p_time_up()]); exit; }
    if ($timeUp) { lc3p_go($self, 'error', 'The learning time for today is used up.'); }
    if ($do === 'done' && $L) { lc3_touch($conn, $cid, $L, 0, true, $LID); $nx = (int) ($_POST['next'] ?? 0); lc3p_go($nx ? 'learn_lesson.php?id=' . $nx : 'learn_course.php?id=' . (int) $L['course_id'], 'success', 'Lesson marked as done.'); }
    if ($do === 'submit') {
        $aid = (int) ($_POST['activity_id'] ?? 0);
        $A = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_activities WHERE id = $aid AND published_json IS NOT NULL"));
        if ($LC_CHILD && !(int) $LC_CHILD['may_submit']) { lc3p_go($self, 'error', 'Submitting is switched off by the parent / guardian.'); }
        if (!$A || !lc3_can_activity($conn, $cid, $A, $LID) || ($L && (int) $A['lesson_id'] !== $lid) || (!$L && $aid !== $aOnly)) { lc3p_go($self, 'error', 'This activity is not open for you.'); }
        $def = json_decode((string) (json_decode((string) $A['published_json'], true)['definition'] ?? ''), true) ?: ['submit' => ['text']];
        $att = mysqli_fetch_all(mysqli_query($conn, "SELECT status FROM lc_activity_attempts WHERE activity_id = $aid AND customer_id = $cid AND learner_id = $LID"), MYSQLI_ASSOC);
        if (in_array('submitted', array_column($att, 'status'), true)) { lc3p_go($self . '#act' . $aid, 'error', 'Your last submission is waiting for marking.'); }
        if (count($att) >= LC3_MAX_ATTEMPTS) { lc3p_go($self . '#act' . $aid, 'error', 'You have used all ' . LC3_MAX_ATTEMPTS . ' attempts.'); }
        $ans = in_array('text', $def['submit'] ?? [], true) ? mb_substr(trim((string) ($_POST['answer'] ?? '')), 0, 20000) : '';
        try { $ref = in_array('file', $def['submit'] ?? [], true) ? evidence_save($conn, $_FILES['file'] ?? null, null, LC3_SUBMIT_TYPES, 10 * 1024 * 1024) : null; }
        catch (RuntimeException $e) { lc3p_go($self . '#act' . $aid, 'error', $e->getMessage()); }
        if ($ans === '' && !$ref) { lc3p_go($self . '#act' . $aid, 'error', 'Write your answer or attach your file.'); }
        $fn = $ref ? mb_substr(basename((string) $_FILES['file']['name']), 0, 200) : null; $now = lc2_now(); $max = (float) $A['marks']; $co = (int) $A['course_id'];
        $s = mysqli_prepare($conn, "INSERT INTO lc_activity_attempts (activity_id, customer_id, learner_id, course_id, answer, file_ref, file_name, status, max_score, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'submitted', ?, ?)");
        mysqli_stmt_bind_param($s, 'iiiisssds', $aid, $cid, $LID, $co, $ans, $ref, $fn, $max, $now); mysqli_stmt_execute($s);
        portal_log($conn, $cid, 'learning_submission', 'Activity ' . $aid);
        lc3p_go($self . '#act' . $aid, 'success', 'Submitted. Your teacher will mark it and you will see the feedback here.');
    }
    lc3p_go($self, 'error', 'Unknown action.');
}
$snap = $L ? (json_decode((string) $L['published_json'], true) ?: []) : [];
$acts = $L ? mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_activities WHERE lesson_id = $lid AND published_json IS NOT NULL ORDER BY id"), MYSQLI_ASSOC) : [$A1];
$prev = $next = null; $courseId = (int) ($L['course_id'] ?? $A1['course_id']);
if ($timeUp) { portal_header('Time is up', $me); lc3p_who(); echo '<div class="card"><div class="card-body text-center py-5"><i class="bi bi-moon-stars fs-2 text-primary"></i><div class="fw-bold mt-2">Well done today, ' . portal_e($LC_CHILD['first_name']) . '!</div><div class="small text-muted">The learning time for today (' . (int) $LC_CHILD['daily_minutes'] . ' min) is used up. See you tomorrow.</div></div></div>'; portal_footer(); exit; }
if ($L) {
    lc3_touch($conn, $cid, $L, 0, false, $LID);
    $flat = []; foreach (lc3_outline($conn, $courseId) as $u) { foreach ($u['lessons'] as $x) { if (lc3_can_lesson($conn, $cid, $x, $LID)) { $flat[] = $x; } } }
    foreach ($flat as $i => $x) { if ((int) $x['id'] === $lid) { $prev = $flat[$i - 1] ?? null; $next = $flat[$i + 1] ?? null; } }
}
$prog = $L ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_progress WHERE customer_id = $cid AND learner_id = $LID AND lesson_id = $lid")) : null;
$course = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, title FROM lc_courses WHERE id = $courseId"));
$block = function (array $b) use ($lid): string {
    $h = $b['title'] ? '<h2 class="h6 fw-bold mb-1">' . portal_e($b['title']) . '</h2>' : '';
    $cap = $b['kind'] !== 'text' && $b['body'] ? '<div class="small text-muted">' . portal_e($b['body']) . '</div>' : '';
    $src = 'learn_file.php?lesson=' . $lid . '&amp;ref=' . urlencode((string) $b['file_ref']);
    switch ($b['kind']) {
        case 'text': return $h . rc_render((string) $b['body']);
        case 'image': return $h . '<img src="' . $src . '" alt="' . portal_e($b['title'] ?: 'Lesson image') . '" style="max-width:100%;max-height:480px;border-radius:8px">' . $cap;
        case 'video': $e = lc2_video_embed($b['url']); return $h . ($e ? '<div class="ratio ratio-16x9"><iframe src="' . portal_e($e) . '" title="' . portal_e($b['title'] ?: 'Video') . '" allowfullscreen loading="lazy"></iframe></div>' : '<video controls preload="metadata" style="max-width:100%" src="' . $src . '"></video>') . $cap;
        case 'library': return $h . '<a class="border rounded p-2 d-block text-decoration-none" target="_blank" rel="noopener" href="learn_file.php?lesson=' . $lid . '&amp;doc=' . (int) $b['ref_id'] . '"><i class="bi bi-journal-bookmark"></i> Open the reading</a>' . $cap;
        case 'activity': return '<a class="border rounded p-2 d-block text-decoration-none" href="#act' . (int) $b['ref_id'] . '"><i class="bi bi-pencil-square"></i> Practical activity below' . ($b['title'] ? ': ' . portal_e($b['title']) : '') . '</a>';
    }
    return '';
};
portal_header($L ? $snap['title'] ?? $L['title'] : $A1['title'], $me);
portal_alerts();
lc3p_who();
?>
<a href="learn_course.php?id=<?= $courseId; ?>" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> <?= portal_e($course['title'] ?? 'Course'); ?></a>
<?php if ($L) { ?>
<h1 class="h5 fw-bold mt-2 mb-1"><?= portal_e($snap['title'] ?? $L['title']); ?></h1>
<div class="small text-muted mb-2"><?= !empty($snap['minutes']) ? 'About ' . (int) $snap['minutes'] . ' min' : ''; ?><?= ($prog['status'] ?? '') === 'completed' ? ' · <span class="text-success">done</span>' : ''; ?></div>
<?php if (!empty($snap['objectives'])) { ?><div class="card mb-3"><div class="card-body py-2 small"><b>In this lesson you will</b><ul class="mb-0 ps-3"><?php foreach ($snap['objectives'] as $o) { ?><li><?= portal_e($o['text']); ?></li><?php } ?></ul></div></div><?php } ?>
<div class="card mb-3"><div class="card-body"><?php foreach ($snap['blocks'] ?? [] as $b) { ?><div class="mb-3"><?= $block($b); ?></div><?php } ?><?php if (empty($snap['blocks'])) { ?><div class="text-muted small">This lesson has no content yet.</div><?php } ?></div></div>
<?php } ?>
<?php foreach ($acts as $A) { $ps = json_decode((string) $A['published_json'], true) ?: []; $def = json_decode((string) ($ps['definition'] ?? ''), true) ?: ['submit' => ['text']]; $aid = (int) $A['id'];
    $mine = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_activity_attempts WHERE activity_id = $aid AND customer_id = $cid AND learner_id = $LID ORDER BY id DESC"), MYSQLI_ASSOC);
    $waiting = $mine && $mine[0]['status'] === 'submitted'; ?>
<div class="card mb-3" id="act<?= $aid; ?>" style="border-left:4px solid #1E2FE0"><div class="card-body small">
    <div class="d-flex justify-content-between gap-2"><b><i class="bi bi-pencil-square"></i> <?= portal_e($ps['title'] ?? $A['title']); ?></b><span class="text-muted"><?= (float) ($ps['marks'] ?? $A['marks']); ?> marks</span></div>
    <div class="mt-1"><?= rc_render((string) ($ps['instructions'] ?? '')); ?></div>
    <?php foreach ($mine as $i => $m) { ?><div class="border rounded p-2 mb-1 <?= $i ? 'text-muted' : ''; ?>"><div class="d-flex justify-content-between"><span>Attempt <?= count($mine) - $i; ?> · <?= date('d M Y H:i', strtotime($m['created_at'])); ?></span>
        <?= $m['status'] === 'marked' ? '<b>' . (float) $m['score'] . ' / ' . (float) $m['max_score'] . '</b>' : '<span class="badge bg-primary">waiting for marking</span>'; ?></div>
        <?php if ($m['answer']) { ?><div style="white-space:pre-line"><?= portal_e(mb_strimwidth((string) $m['answer'], 0, 600, '…')); ?></div><?php } ?>
        <?php if ($m['file_ref']) { ?><a href="learn_file.php?attempt=<?= (int) $m['id']; ?>" target="_blank" rel="noopener"><i class="bi bi-paperclip"></i> <?= portal_e($m['file_name']); ?></a><?php } ?>
        <?php if ($m['feedback']) { ?><div class="mt-1 p-1 rounded" style="background:#F3F5FF"><b>Feedback:</b> <span style="white-space:pre-line"><?= portal_e($m['feedback']); ?></span></div><?php } ?></div><?php } ?>
    <?php if ($LC_CHILD && !(int) $LC_CHILD['may_submit']) { ?><div class="text-muted">Submitting is switched off by your parent / guardian.</div><?php } elseif (!$waiting && count($mine) < LC3_MAX_ATTEMPTS) { ?><form method="post" enctype="multipart/form-data" class="mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="submit"><input type="hidden" name="activity_id" value="<?= $aid; ?>"><input type="hidden" name="<?= $L ? 'id' : 'activity'; ?>" value="<?= $L ? $lid : $aid; ?>">
        <?php if (in_array('text', $def['submit'] ?? [], true)) { ?><textarea name="answer" rows="4" class="form-control form-control-sm mb-1" maxlength="20000" placeholder="Your answer"></textarea><?php } ?>
        <?php if (in_array('file', $def['submit'] ?? [], true)) { ?><input type="file" name="file" class="form-control form-control-sm mb-1" accept=".pdf,.jpg,.jpeg,.png,.docx,.xlsx,.pptx,.zip,.txt"><div class="text-muted mb-1">PDF, Word, Excel, PowerPoint, picture, ZIP or text — up to 10 MB.</div><?php } ?>
        <button class="btn btn-sm btn-primary py-0"><?= $mine ? 'Submit again' : 'Submit'; ?></button> <span class="text-muted"><?= LC3_MAX_ATTEMPTS - count($mine); ?> attempt(s) left</span></form><?php } ?>
</div></div>
<?php } ?>
<?php if ($L) { ?>
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
    <div><?php if ($prev) { ?><a href="learn_lesson.php?id=<?= (int) $prev['id']; ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-chevron-left"></i> Previous</a><?php } ?></div>
    <form method="post"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="done"><input type="hidden" name="id" value="<?= $lid; ?>"><input type="hidden" name="next" value="<?= (int) ($next['id'] ?? 0); ?>">
        <button class="btn btn-sm btn-primary"><?= ($prog['status'] ?? '') === 'completed' ? ($next ? 'Next lesson' : 'Back to the course') : ($next ? 'Done — next lesson' : 'Mark as done'); ?> <i class="bi bi-chevron-right"></i></button></form>
</div>
<script>(function () {
    var t = document.querySelector('input[name="_csrf"],input[name="csrf"],input[name="csrf_token"]'); var seen = Date.now();
    ['mousemove', 'keydown', 'scroll', 'touchstart'].forEach(function (e) { document.addEventListener(e, function () { seen = Date.now(); }, { passive: true }); });
    setInterval(function () {
        if (document.hidden || Date.now() - seen > 120000 || !t) { return; }
        var f = new FormData(); f.append('do', 'ping'); f.append('id', '<?= $lid; ?>'); f.append('seconds', '30'); f.append(t.name, t.value);
        fetch('learn_lesson.php', { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) { if (j && j.time_up) { location.reload(); } }).catch(function () { });
    }, 30000);
})();</script>
<?php } ?>
<?php portal_footer();