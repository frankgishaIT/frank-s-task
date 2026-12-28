<?php
/**
 * NEW FILE: modules/learning/lesson.php — ONE LESSON (spec 24, batch 62): its content blocks (text, image, video,
 * Digital Library document, practical activity), learning objectives mapped to the curriculum, its practical
 * activities, a learner preview, and the approval workflow of the lesson and of each activity.
 * Learners only see the last published version; editing a published lesson starts a new version.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/rich_content.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
require_once __DIR__ . '/../../includes/lc_engine.php'; // NEW (batch 65): activity types
lcs_require($conn, 'content');
lc5_ensure($conn);
if (!empty($_GET['activity'])) { $a = mysqli_fetch_row(mysqli_query($conn, 'SELECT lesson_id FROM lc_activities WHERE id = ' . (int) $_GET['activity'])); if ($a) { header('Location: lesson.php?id=' . (int) $a[0] . '#act' . (int) $_GET['activity']); exit; } }
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$L = $id ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_lessons WHERE id = $id")) : null;
if (!$L) { lcs_go('content.php', 'error', 'Lesson not found.'); }
$course = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_courses WHERE id = ' . (int) $L['course_id']));
$unit = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_modules WHERE id = ' . (int) $L['module_id']));
$self = 'lesson.php?id=' . $id;
lc2_handle_move($conn, $self, $LC2_ME, $lc2perm, $LC2_ADMIN);
$editable = in_array($L['status'], LC2_EDITABLE, true);
$t = function (string $k, int $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
const LC2_IMG = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
const LC2_VID = ['video/mp4' => 'mp4', 'video/webm' => 'webm'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go($self, 'error', 'The form expired. Please try again.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = lc2_now();
    $lessonEdits = ['save_lesson', 'add_block', 'edit_block', 'del_block', 'up_block', 'down_block', 'add_obj', 'del_obj'];
    if (in_array($do, $lessonEdits, true) && !$editable) { lcs_go($self, 'error', 'The lesson is ' . $L['status'] . ': start a new version (or reopen it) to change it.'); }
    try {
        if ($do === 'save_lesson') {
            $title = $t('title', 200); if (mb_strlen($title) < 3) { throw new RuntimeException('Give the lesson a title.'); }
            $sum = $t('summary', 400); $min = ($_POST['minutes'] ?? '') === '' ? null : max(1, (int) $_POST['minutes']); $node = (int) ($_POST['curriculum_node_id'] ?? 0) ?: null; $sort = (int) ($_POST['sort'] ?? 0);
            $s = mysqli_prepare($conn, 'UPDATE lc_lessons SET title = ?, summary = ?, minutes = ?, curriculum_node_id = ?, sort = ?, updated_at = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'ssiiisi', $title, $sum, $min, $node, $sort, $now, $id); mysqli_stmt_execute($s);
            lcs_go($self, 'success', 'Saved.');
        }
        if ($do === 'add_block' || $do === 'edit_block') {
            $kind = isset(LC2_BLOCKS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'text'; $bt = $t('btitle', 200); $body = null; $file = null; $url = null; $ref = null;
            $bid = (int) ($_POST['block_id'] ?? 0); $old = $bid ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_lesson_blocks WHERE id = $bid AND lesson_id = $id")) : null;
            if ($do === 'edit_block' && !$old) { throw new RuntimeException('Block not found.'); }
            if ($old) { $kind = $old['kind']; $file = $old['file_ref']; }
            if ($kind === 'text') { $body = rc_clean((string) ($_POST['body'] ?? '')); if (trim(rc_text($body)) === '') { throw new RuntimeException('Write the text.'); } }
            if ($kind === 'image') { $f = evidence_save($conn, $_FILES['file'] ?? null, $LC2_ME, LC2_IMG); $file = $f ?: $file; $body = $t('caption', 400); if (!$file) { throw new RuntimeException('Choose the image (JPG, PNG, WEBP or GIF, up to 5 MB).'); } }
            if ($kind === 'video') { $url = $t('url', 500); $f = evidence_save($conn, $_FILES['file'] ?? null, $LC2_ME, LC2_VID, 20 * 1024 * 1024); $file = $f ?: ($url !== '' ? null : $file); $body = $t('caption', 400);
                if (!$file && !lc2_video_embed($url)) { throw new RuntimeException('Give a YouTube / Vimeo address or upload an MP4 / WEBM video (up to 20 MB).'); } }
            if ($kind === 'library') { $ref = (int) ($_POST['ref_id'] ?? 0); if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lib_documents WHERE id = $ref AND deleted_at IS NULL"))) { throw new RuntimeException('Choose the Digital Library document.'); } $body = $t('caption', 400); }
            if ($kind === 'activity') { $ref = (int) ($_POST['ref_id'] ?? 0); if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_activities WHERE id = $ref AND lesson_id = $id"))) { throw new RuntimeException('Choose one of this lesson\'s activities (create it below first).'); } }
            if ($do === 'add_block') {
                $sort = 1 + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(MAX(sort), 0) FROM lc_lesson_blocks WHERE lesson_id = $id"))[0];
                $s = mysqli_prepare($conn, 'INSERT INTO lc_lesson_blocks (lesson_id, kind, title, body, file_ref, url, ref_id, sort) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'isssssii', $id, $kind, $bt, $body, $file, $url, $ref, $sort);
            } else {
                $s = mysqli_prepare($conn, 'UPDATE lc_lesson_blocks SET title = ?, body = ?, file_ref = ?, url = ?, ref_id = ? WHERE id = ? AND lesson_id = ?'); mysqli_stmt_bind_param($s, 'ssssiii', $bt, $body, $file, $url, $ref, $bid, $id);
            }
            mysqli_stmt_execute($s); mysqli_query($conn, "UPDATE lc_lessons SET updated_at = '$now' WHERE id = $id");
            lcs_go($self . '#blocks', 'success', 'Content saved.');
        }
        if (in_array($do, ['del_block', 'up_block', 'down_block'], true)) {
            $bid = (int) ($_POST['block_id'] ?? 0);
            if ($do === 'del_block') { mysqli_query($conn, "DELETE FROM lc_lesson_blocks WHERE id = $bid AND lesson_id = $id"); }
            else {
                $all = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM lc_lesson_blocks WHERE lesson_id = $id ORDER BY sort, id")), 0));
                $i = array_search($bid, $all, true); $j = $do === 'up_block' ? $i - 1 : $i + 1;
                if ($i !== false && $j >= 0 && $j < count($all)) { [$all[$i], $all[$j]] = [$all[$j], $all[$i]]; foreach ($all as $k => $b) { mysqli_query($conn, 'UPDATE lc_lesson_blocks SET sort = ' . ($k + 1) . " WHERE id = $b"); } }
            }
            lcs_go($self . '#blocks', 'success', 'Done.');
        }
        if ($do === 'add_obj') { $tx = $t('text', 400); if (mb_strlen($tx) < 3) { throw new RuntimeException('Write the objective.'); } $node = (int) ($_POST['curriculum_node_id'] ?? 0) ?: null; $s = mysqli_prepare($conn, 'INSERT INTO lc_objectives (lesson_id, text, curriculum_node_id) VALUES (?, ?, ?)'); mysqli_stmt_bind_param($s, 'isi', $id, $tx, $node); mysqli_stmt_execute($s); lcs_go($self, 'success', 'Objective added.'); }
        if ($do === 'del_obj') { mysqli_query($conn, 'DELETE FROM lc_objectives WHERE id = ' . (int) $_POST['obj_id'] . " AND lesson_id = $id"); lcs_go($self, 'success', 'Removed.'); }
        if ($do === 'add_activity' || $do === 'edit_activity') {
            $aid = (int) ($_POST['activity_id'] ?? 0); $A = $aid ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_activities WHERE id = $aid AND lesson_id = $id")) : null;
            if ($do === 'edit_activity' && (!$A || !in_array($A['status'], LC2_EDITABLE, true))) { throw new RuntimeException('This activity is ' . ($A['status'] ?? '?') . ': start a new version to change it.'); }
            $title = $t('atitle', 200); if (mb_strlen($title) < 3) { throw new RuntimeException('Give the activity a title.'); }
            $ins = rc_clean((string) ($_POST['instructions'] ?? '')); $marks = max(0, (float) ($_POST['marks'] ?? 10));
            // CHANGED (batch 65): the activity type decides what is stored (see includes/lc_engine.php)
            $type = isset(lc5_types()[$_POST['atype'] ?? '']) ? (string) $_POST['atype'] : 'assignment';
            if ($type === 'assignment') {
                $sub = array_values(array_intersect(['text', 'file', 'audio', 'video'], (array) ($_POST['submit'] ?? []))) ?: ['text'];
                $def = json_encode(['submit' => $sub, 'rubric' => $t('rubric', 3000)], JSON_UNESCAPED_UNICODE);
            } else {
                $old = $A ? (json_decode((string) $A['definition'], true) ?: []) : [];
                $img = $type === 'hotspot' ? (evidence_save($conn, $_FILES['aimage'] ?? null, $LC2_ME, LC2_IMG) ?: ($old['image'] ?? '')) : '';
                $def = json_encode(lc5_parse($type, (string) ($_POST['source'] ?? ''), ['image' => $img, 'pass_pct' => $_POST['pass_pct'] ?? 50, 'attempts' => $_POST['attempts'] ?? 3, 'reveal' => !empty($_POST['reveal']), 'allow_empty' => $type === 'hotspot']), JSON_UNESCAPED_UNICODE);
            }
            $mid = (int) $L['module_id']; $cid = (int) $L['course_id'];
            if ($A) { $s = mysqli_prepare($conn, 'UPDATE lc_activities SET type = ?, title = ?, instructions = ?, definition = ?, marks = ?, updated_at = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'ssssdsi', $type, $title, $ins, $def, $marks, $now, $aid); mysqli_stmt_execute($s); }
            else { $s = mysqli_prepare($conn, "INSERT INTO lc_activities (course_id, module_id, lesson_id, type, title, instructions, definition, marks, status, author_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Draft', ?, ?, ?)");
                   mysqli_stmt_bind_param($s, 'iiissssdiss', $cid, $mid, $id, $type, $title, $ins, $def, $marks, $LC2_ME, $now, $now); mysqli_stmt_execute($s); $aid = (int) mysqli_insert_id($conn); lc2_review_log($conn, 'activity', $aid, null, 'Draft', 'Activity created', $LC2_ME, 0); }
            lcs_go($self . '#act' . $aid, 'success', 'Activity saved.');
        }
    } catch (RuntimeException $e) { lcs_go($self, 'error', $e->getMessage()); }
}
$L = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_lessons WHERE id = $id"));
$blocks = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_lesson_blocks WHERE lesson_id = $id ORDER BY sort, id"), MYSQLI_ASSOC);
/** NEW (batch 65): the activity form (new or edit) — type, the content in the type's short format, marking settings. */
$actForm = function (?array $a) use ($id): string {
    $def = $a ? (json_decode((string) $a['definition'], true) ?: []) : []; $type = $a['type'] ?? 'assignment'; $k = $a ? 'e' . (int) $a['id'] : 'n';
    $opt = ''; foreach (lc5_types() as $tk => $tv) { if (($tv['scope'] ?? '') === 'question') { continue; } $opt .= '<option value="' . lc2_e($tk) . '" data-help="' . lc2_e($tv['help']) . '"' . ($tk === $type ? ' selected' : '') . '>' . lc2_e($tv['label']) . '</option>'; }
    $sub = $def['submit'] ?? ['text']; $chk = function ($v) use ($sub) { return '<label class="me-2"><input type="checkbox" name="submit[]" value="' . $v . '"' . (in_array($v, $sub, true) ? ' checked' : '') . '> ' . ['text' => 'text answer', 'file' => 'file', 'audio' => 'audio recording', 'video' => 'video recording'][$v] . '</label>'; };
    $autoTypes = implode(' ', array_keys(array_filter(lc5_types(), function ($x) { return !empty($x['auto']); })));
    $h = '<form method="post" enctype="multipart/form-data" class="mt-1">' . lcs_csrf_field() . '<input type="hidden" name="do" value="' . ($a ? 'edit_activity' : 'add_activity') . '"><input type="hidden" name="id" value="' . $id . '">' . ($a ? '<input type="hidden" name="activity_id" value="' . (int) $a['id'] . '">' : '');
    $h .= '<div class="row g-1 mb-1"><div class="col-md-7"><select name="atype" class="form-select form-select-sm" data-lc5-type aria-label="Activity type">' . $opt . '</select></div><div class="col-md-5"><input name="atitle" class="form-control form-control-sm" maxlength="200" value="' . lc2_e($a['title'] ?? '') . '" placeholder="Title, e.g. Adding fractions" required aria-label="Title"></div></div>';
    $h .= rc_editor('instructions', (string) ($a['instructions'] ?? ''), 80, 0, 'What the learner must do');
    $h .= '<div class="row g-1 mt-1"><div class="col-3"><label class="form-label mb-0">Marks</label><input type="number" step="0.5" min="0" name="marks" class="form-control form-control-sm" value="' . (float) ($a['marks'] ?? 10) . '"></div>';
    $h .= '<div class="col-9" data-lc5-for="assignment"><label class="form-label mb-0">The learner sends</label><div>' . $chk('text') . $chk('file') . $chk('audio') . $chk('video') . '</div></div>';
    $h .= '<div class="col-3" data-lc5-for="' . $autoTypes . '"><label class="form-label mb-0">Pass mark %</label><input type="number" min="0" max="100" name="pass_pct" class="form-control form-control-sm" value="' . (int) ($def['pass_pct'] ?? 50) . '"></div><div class="col-3" data-lc5-for="' . $autoTypes . '"><label class="form-label mb-0">Attempts (0 = no limit)</label><input type="number" min="0" max="20" name="attempts" class="form-control form-control-sm" value="' . (int) ($def['attempts'] ?? 3) . '"></div>';
    $h .= '<div class="col-3 d-flex align-items-end" data-lc5-for="' . $autoTypes . '"><label><input type="checkbox" name="reveal" value="1"' . (!empty($def['reveal']) ? ' checked' : '') . '> show right answers after the last attempt or a pass</label></div></div>';
    $h .= '<div data-lc5-for="assignment"><textarea name="rubric" rows="2" class="form-control form-control-sm mt-1" placeholder="Marking guide for the teacher">' . lc2_e($def['rubric'] ?? '') . '</textarea></div>';
    $h .= '<div data-lc5-for="' . $autoTypes . '" class="mt-1"><div class="small text-muted p-2 rounded mb-1" style="background:#F3F5FF;white-space:pre-wrap" data-lc5-help></div>';
    $h .= '<div data-lc5-for="hotspot" class="mb-1"><input type="file" name="aimage" accept="image/jpeg,image/png,image/webp,image/gif" class="form-control form-control-sm" aria-label="Picture">' . (!empty($def['image']) ? '<div class="position-relative d-inline-block mt-1" data-lc5-draw="src' . $k . '" style="cursor:crosshair;max-width:100%"><img src="activity_try.php?img=' . (int) $a['id'] . '" alt="Picture of the activity" style="max-width:100%;display:block" draggable="false"></div><div class="text-muted">Draw a box on the picture for each place to find.</div>' : '<div class="text-muted">Upload the picture and save, then draw the boxes on it.</div>') . '</div>';
    $h .= '<textarea name="source" id="src' . $k . '" rows="8" class="form-control form-control-sm font-monospace" placeholder="Content (see the example above)" aria-label="Content">' . lc2_e($def['source'] ?? '') . '</textarea></div>';
    return $h . '<button class="btn btn-' . ($a ? 'outline-' : '') . 'primary btn-sm mt-1">' . ($a ? 'Save' : 'Create activity') . '</button></form>';
};

$objs = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_objectives WHERE lesson_id = $id ORDER BY sort, id"), MYSQLI_ASSOC);
$acts = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_activities WHERE lesson_id = $id ORDER BY id"), MYSQLI_ASSOC);
$nodes = $course['curriculum_id'] ? lc2_nodes($conn, (int) $course['curriculum_id']) : [];
$docs = []; try { $docs = mysqli_fetch_all(mysqli_query($conn, "SELECT id, title FROM lib_documents WHERE deleted_at IS NULL AND status = 'Active' ORDER BY title LIMIT 500"), MYSQLI_ASSOC); } catch (Throwable $e) { }
$docTitle = array_column($docs, 'title', 'id'); $actTitle = array_column($acts, 'title', 'id');
$hist = lc2_history($conn, 'lesson', $id);
$dis = $editable ? '' : 'disabled';
/** A block as the learner sees it (draft preview). */
$render = function (array $b) use ($docTitle, $actTitle): string {
    $cap = $b['body'] ? '<div class="small text-muted">' . lc2_e($b['body']) . '</div>' : '';
    $h = $b['title'] ? '<h6 class="mb-1">' . lc2_e($b['title']) . '</h6>' : '';
    switch ($b['kind']) {
        case 'text': return $h . rc_render((string) $b['body']);
        case 'image': return $h . '<img src="content_file.php?ref=' . urlencode((string) $b['file_ref']) . '" alt="' . lc2_e($b['title'] ?: 'Image') . '" style="max-width:100%;max-height:360px;border-radius:8px">' . $cap;
        case 'video': $e = lc2_video_embed($b['url']); return $h . ($e ? '<div class="ratio ratio-16x9" style="max-width:560px"><iframe src="' . lc2_e($e) . '" title="' . lc2_e($b['title'] ?: 'Video') . '" allowfullscreen loading="lazy"></iframe></div>' : '<video controls preload="metadata" style="max-width:100%;max-height:360px" src="content_file.php?ref=' . urlencode((string) $b['file_ref']) . '"></video>') . $cap;
        case 'library': return $h . '<div class="border rounded p-2"><i class="bi bi-journal-bookmark"></i> Digital Library: <b>' . lc2_e($docTitle[(int) $b['ref_id']] ?? ('document #' . (int) $b['ref_id'])) . '</b></div>' . $cap;
        case 'activity': return $h . '<div class="border rounded p-2" style="border-left:4px solid #1E2FE0 !important"><i class="bi bi-pencil-square"></i> Practical activity: <b>' . lc2_e($actTitle[(int) $b['ref_id']] ?? ('#' . (int) $b['ref_id'])) . '</b></div>';
    }
    return '';
};
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'content.php');
?>
<div class="small text-muted mb-1"><a href="content_course.php?id=<?= (int) $course['id']; ?>"><?= lc2_e($course['title']); ?></a> › <?= lc2_e(($unit['code'] ?? '') . ' ' . ($unit['name'] ?? '')); ?></div>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2"><h4 class="mb-0"><?= lc2_e($L['title']); ?> <?= lc2_badge((string) $L['status']); ?></h4>
    <div class="small text-muted"><?= $L['published_json'] ? 'Learners see the version published on ' . date('d M Y', strtotime((string) $L['published_at'])) : 'Not visible to learners yet'; ?> · v<?= (int) $L['version']; ?></div></div>
<div class="card border-0 shadow-sm mb-3"><div class="card-body py-2"><?= lc2_moves_form('lesson', $id, (string) $L['status'], $lc2perm, $self) ?: '<span class="small text-muted">No step available for you at this stage.</span>'; ?></div></div>
<div class="row g-3">
<div class="col-xl-7">
    <form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="save_lesson"><input type="hidden" name="id" value="<?= $id; ?>">
        <div class="row g-2"><div class="col-md-8"><label class="form-label mb-0">Title</label><input name="title" class="form-control form-control-sm" value="<?= lc2_e($L['title']); ?>" <?= $dis; ?>></div>
            <div class="col-6 col-md-2"><label class="form-label mb-0">Minutes</label><input type="number" min="1" name="minutes" class="form-control form-control-sm" value="<?= lc2_e($L['minutes']); ?>" <?= $dis; ?>></div>
            <div class="col-6 col-md-2"><label class="form-label mb-0">Order</label><input type="number" name="sort" class="form-control form-control-sm" value="<?= (int) $L['sort']; ?>" <?= $dis; ?>></div>
            <div class="col-12"><label class="form-label mb-0">Summary</label><input name="summary" class="form-control form-control-sm" maxlength="400" value="<?= lc2_e($L['summary']); ?>" <?= $dis; ?>></div>
            <div class="col-12"><label class="form-label mb-0">Curriculum topic / lesson</label><select name="curriculum_node_id" class="form-select form-select-sm" <?= $dis; ?>><option value="">—</option><?php foreach ($nodes as $k => $n) { ?><option value="<?= $k; ?>" <?= (int) $L['curriculum_node_id'] === $k ? 'selected' : ''; ?>><?= lc2_e($n['path']); ?></option><?php } ?></select><?php if (!$nodes) { ?><div class="form-text">The course has no curriculum (set it on the course page) — fine for courses that are not curriculum-based.</div><?php } ?></div></div>
        <?php if ($editable) { ?><button class="btn btn-primary btn-sm mt-2">Save</button><?php } ?></div></form>
    <div class="card border-0 shadow-sm mb-3" id="blocks"><div class="card-body small"><h6 class="mb-2">Content</h6>
        <?php foreach ($blocks as $i => $b) { ?>
        <div class="border rounded p-2 mb-2"><div class="d-flex justify-content-between mb-1"><span class="badge bg-light text-dark border"><?= lc2_e(LC2_BLOCKS[$b['kind']]); ?></span>
            <?php if ($editable) { ?><form method="post" class="d-flex gap-1"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="block_id" value="<?= (int) $b['id']; ?>"><button name="do" value="up_block" class="btn btn-link btn-sm p-0" <?= $i ? '' : 'disabled'; ?> title="Up">↑</button><button name="do" value="down_block" class="btn btn-link btn-sm p-0" <?= $i < count($blocks) - 1 ? '' : 'disabled'; ?> title="Down">↓</button><button name="do" value="del_block" class="btn btn-link btn-sm p-0 text-danger" onclick="return confirm('Remove this block?')">Remove</button></form><?php } ?></div>
            <?= $render($b); ?>
            <?php if ($editable && $b['kind'] === 'text') { ?><details class="mt-1"><summary class="text-muted">Edit text</summary><form method="post" class="mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="edit_block"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="block_id" value="<?= (int) $b['id']; ?>"><input name="btitle" class="form-control form-control-sm mb-1" placeholder="Heading (optional)" value="<?= lc2_e($b['title']); ?>"><?= rc_editor('body', (string) $b['body'], 120); ?><button class="btn btn-outline-primary btn-sm mt-1">Save</button></form></details><?php } ?>
        </div>
        <?php } if (!$blocks) { ?><div class="text-muted mb-2">No content yet.</div><?php } ?>
        <?php if ($editable) { ?>
        <form method="post" enctype="multipart/form-data" class="border-top pt-2"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="add_block"><input type="hidden" name="id" value="<?= $id; ?>">
            <div class="row g-1"><div class="col-md-4"><select name="kind" id="lcKind" class="form-select form-select-sm"><?php foreach (LC2_BLOCKS as $k => $l) { ?><option value="<?= $k; ?>"><?= lc2_e($l); ?></option><?php } ?></select></div><div class="col-md-8"><input name="btitle" class="form-control form-control-sm" maxlength="200" placeholder="Heading (optional)"></div></div>
            <div class="lck mt-1" data-k="text"><?= rc_editor('body', '', 120, 0, 'Explain the topic …'); ?></div>
            <div class="lck mt-1" data-k="image video"><input type="file" name="file" class="form-control form-control-sm" accept="image/*,video/mp4,video/webm"></div>
            <div class="lck mt-1" data-k="video"><input name="url" class="form-control form-control-sm" placeholder="or a YouTube / Vimeo address"></div>
            <div class="lck mt-1" data-k="library"><select name="ref_id" class="form-select form-select-sm"><option value="">Choose a Digital Library document</option><?php foreach ($docs as $d) { ?><option value="<?= (int) $d['id']; ?>"><?= lc2_e($d['title']); ?></option><?php } ?></select></div>
            <div class="lck mt-1" data-k="activity"><select name="ref_id" class="form-select form-select-sm"><option value="">Choose an activity of this lesson</option><?php foreach ($acts as $a) { ?><option value="<?= (int) $a['id']; ?>"><?= lc2_e($a['title']); ?></option><?php } ?></select></div>
            <div class="lck mt-1" data-k="image video library"><input name="caption" class="form-control form-control-sm" maxlength="400" placeholder="Caption / note for the learner"></div>
            <button class="btn btn-primary btn-sm mt-1">Add to the lesson</button></form>
        <?php } ?>
    </div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">Practical activities</h6><div class="text-muted mb-2">Each unit needs at least one approved practical activity before it is shown to learners. Automatic types are marked by the system; try each one as a learner before submitting it for review.</div>
        <?php foreach ($acts as $a) { $def = json_decode((string) $a['definition'], true) ?: []; $aEdit = in_array($a['status'], LC2_EDITABLE, true); $auto = lc5_is_auto((string) $a['type']); ?>
        <div class="border rounded p-2 mb-2" id="act<?= (int) $a['id']; ?>"><div class="d-flex justify-content-between gap-1"><b><i class="bi bi-<?= lc2_e(lc5_types()[$a['type']]['icon'] ?? 'puzzle'); ?>"></i> <?= lc2_e($a['title']); ?></b><?= lc2_badge((string) $a['status']); ?></div>
            <div class="text-muted"><?= lc2_e(lc5_label((string) $a['type'])); ?> · <?= (float) $a['marks']; ?> marks · <?= $auto ? lc5_count((string) $a['type'], $def) . ' items, marked automatically · pass ' . (int) ($def['pass_pct'] ?? 50) . '% · ' . ((int) ($def['attempts'] ?? 3) ?: 'unlimited') . ' attempts' : 'submitted as ' . lc2_e(implode(' + ', $def['submit'] ?? ['text'])); ?></div>
            <div class="my-1"><?= rc_render((string) $a['instructions']); ?></div>
            <?php if (!empty($def['rubric'])) { ?><div class="text-muted">Marking guide: <?= nl2br(lc2_e($def['rubric'])); ?></div><?php } ?>
            <?php if ($auto) { ?><a href="activity_try.php?id=<?= (int) $a['id']; ?>" class="btn btn-outline-primary btn-sm py-0" target="_blank"><i class="bi bi-play"></i> Try it as a learner</a><?php } ?>
            <?php if ($aEdit) { ?><details><summary class="text-muted">Edit</summary><?= $actForm($a); ?></details><?php } ?>
            <div class="mt-1"><?= lc2_moves_form('activity', (int) $a['id'], (string) $a['status'], $lc2perm, $self); ?></div>
            <details><summary class="text-muted">History</summary><?= lc2_history_html(lc2_history($conn, 'activity', (int) $a['id'])); ?></details>
        </div>
        <?php } ?>
        <details <?= $acts ? '' : 'open'; ?>><summary class="fw-semibold">+ New practical activity</summary><?= $actForm(null); ?></details><?= lc5_builder_assets(); ?>
    </div></div>
</div>
<div class="col-xl-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">Learning objectives</h6>
        <?php foreach ($objs as $o) { ?><div class="d-flex justify-content-between border-bottom py-1 gap-1"><span><?= lc2_e($o['text']); ?><?= $o['curriculum_node_id'] && isset($nodes[(int) $o['curriculum_node_id']]) ? '<div class="text-muted">' . lc2_e($nodes[(int) $o['curriculum_node_id']]['path']) . '</div>' : ''; ?></span>
            <?php if ($editable) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="obj_id" value="<?= (int) $o['id']; ?>"><button name="do" value="del_obj" class="btn btn-link btn-sm p-0 text-danger">Remove</button></form><?php } ?></div><?php } ?>
        <?php if (!$objs) { ?><div class="text-muted">None yet.</div><?php } ?>
        <?php if ($editable) { ?><form method="post" class="row g-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="add_obj"><input type="hidden" name="id" value="<?= $id; ?>"><div class="col-12"><input name="text" class="form-control form-control-sm" maxlength="400" placeholder="The learner can …" required></div>
            <?php if ($nodes) { ?><div class="col-12"><select name="curriculum_node_id" class="form-select form-select-sm"><option value="">Curriculum objective (optional)</option><?php foreach ($nodes as $k => $n) { if ($n['kind'] !== 'objective') { continue; } ?><option value="<?= $k; ?>"><?= lc2_e($n['path']); ?></option><?php } ?></select></div><?php } ?>
            <div class="col-12"><button class="btn btn-outline-primary btn-sm">Add objective</button></div></form><?php } ?>
    </div></div>
    <div class="card border-0 shadow-sm"><div class="card-body"><h6 class="mb-1">Lesson history</h6><div style="max-height:400px;overflow:auto"><?= lc2_history_html($hist); ?></div></div></div>
</div>
</div>
<?= rc_editor_assets(); ?>
<script>
(function () { var k = document.getElementById('lcKind'); if (!k) { return; }
    function s() { document.querySelectorAll('.lck').forEach(function (d) { var on = (' ' + d.getAttribute('data-k') + ' ').indexOf(' ' + k.value + ' ') >= 0; d.style.display = on ? '' : 'none'; d.querySelectorAll('input,select,textarea').forEach(function (i) { i.disabled = !on; }); }); }
    k.addEventListener('change', s); s(); })();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>