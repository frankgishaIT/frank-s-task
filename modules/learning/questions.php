<?php
/**
 * NEW FILE: modules/learning/questions.php — QUESTION BANK (spec 24 §4.1–4.3, batch 69).
 * List with filters (subject, topic, type, difficulty, status, search), the question editor (type, wording,
 * content in the type's short format, attachment, subject, topic, difficulty, marks, negative / partial marking,
 * time, feedback, "a teacher confirms"), try it as a candidate, approval by a reviewer, versions, retire, copy.
 * learning.questions to write; learning.review to approve. ?qmedia=ID serves a question's attachment to staff.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_bank.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
if (!lcs_can($conn, 'questions') && !lcs_can($conn, 'review')) { lcs_deny(); }
lc6_ensure($conn);
const LC6_IMG = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
if (isset($_GET['qmedia'])) {
    $q = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT media_ref FROM lc_questions WHERE id = ' . (int) $_GET['qmedia']));
    $ref = (string) ($q['media_ref'] ?? '');
    if (isset($_GET['v'])) { $snap = mysqli_fetch_row(mysqli_query($conn, 'SELECT snapshot FROM lc_question_versions WHERE question_id = ' . (int) $_GET['qmedia'] . ' AND version = ' . (int) $_GET['v'])); if ($snap) { $ref = (string) ((json_decode($snap[0], true) ?: [])['media_ref'] ?? $ref); } }
    if (!preg_match('/^db:\d+$/', $ref)) { http_response_code(404); exit('Not found'); }
    evidence_output($conn, $ref, 'question-media'); exit;
}
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$Q = $id ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_questions WHERE id = $id")) : null;
$self = 'questions.php' . ($Q ? '?id=' . $id : '');
$t = function (string $k, int $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
$canW = lcs_can($conn, 'questions');
$try = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go($self, 'error', 'The form expired.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = lc2_now();
    try {
        if ($do === 'save') {
            if (!$canW) { throw new RuntimeException('You cannot write questions.'); }
            if ($Q && $Q['status'] !== 'draft') { throw new RuntimeException('Approved or retired: make a new draft first.'); }
            $type = isset(lc5_types()[$_POST['type'] ?? '']) ? (string) $_POST['type'] : 'quiz';
            $title = $t('title', 200); if (mb_strlen($title) < 3) { throw new RuntimeException('Give the question a short title.'); }
            $prompt = rc_clean((string) ($_POST['prompt'] ?? ''));
            $media = $Q['media_ref'] ?? null; $kind = $Q['media_kind'] ?? null;
            if (!empty($_FILES['media']['tmp_name']) && is_uploaded_file($_FILES['media']['tmp_name'])) {
                $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($_FILES['media']['tmp_name']);
                $kind = strpos($mime, 'image/') === 0 ? 'image' : (strpos($mime, 'audio/') === 0 ? 'audio' : (strpos($mime, 'video/') === 0 ? 'video' : null));
                if (!$kind) { throw new RuntimeException('The attachment must be a picture, an audio or a video file.'); }
                $media = evidence_save($conn, $_FILES['media'], $LC2_ME, $kind === 'image' ? LC6_IMG : LC5_MEDIA_TYPES, $kind === 'image' ? 5 * 1024 * 1024 : LC5_MEDIA_MAX);
            }
            if (!empty($_POST['remove_media'])) { $media = null; $kind = null; }
            if ($type === 'hotspot' && $kind !== 'image') { throw new RuntimeException('“Find on the picture” needs a picture as the attachment.'); }
            $def = json_encode(lc5_parse($type, (string) ($_POST['source'] ?? ''), ['image' => $kind === 'image' ? $media : '', 'pass_pct' => 50, 'attempts' => 0, 'reveal' => 1, 'allow_empty' => false]), JSON_UNESCAPED_UNICODE);
            $sub = (int) ($_POST['subject_id'] ?? 0) ?: null; $co = (int) ($_POST['course_id'] ?? 0) ?: null; $topic = $t('topic', 150) ?: null; $dif = in_array($_POST['difficulty'] ?? '', LC2_DIFFICULTY, true) ? $_POST['difficulty'] : null;
            $marks = max(0.25, round((float) ($_POST['marks'] ?? 1), 2)); $neg = max(0, round((float) ($_POST['negative'] ?? 0), 2)); $part = !empty($_POST['partial']) ? 1 : 0; $rev = !empty($_POST['force_review']) ? 1 : 0;
            $fb = $t('feedback', 2000) ?: null; $ts = (int) ($_POST['time_seconds'] ?? 0) ?: null; $tags = $t('tags', 255) ?: null;
            if ($Q) {
                $s = mysqli_prepare($conn, 'UPDATE lc_questions SET subject_id = ?, course_id = ?, topic = ?, difficulty = ?, type = ?, title = ?, prompt = ?, definition = ?, marks = ?, negative = ?, partial = ?, force_review = ?, feedback = ?, time_seconds = ?, media_ref = ?, media_kind = ?, tags = ?, updated_at = ? WHERE id = ?');
                mysqli_stmt_bind_param($s, 'iissssssddiisissssi', $sub, $co, $topic, $dif, $type, $title, $prompt, $def, $marks, $neg, $part, $rev, $fb, $ts, $media, $kind, $tags, $now, $id); mysqli_stmt_execute($s);
            } else {
                $s = mysqli_prepare($conn, "INSERT INTO lc_questions (subject_id, course_id, topic, difficulty, type, title, prompt, definition, marks, negative, partial, force_review, feedback, time_seconds, media_ref, media_kind, tags, status, author_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?, ?)");
                mysqli_stmt_bind_param($s, 'iissssssddiisisssiss', $sub, $co, $topic, $dif, $type, $title, $prompt, $def, $marks, $neg, $part, $rev, $fb, $ts, $media, $kind, $tags, $LC2_ME, $now, $now); mysqli_stmt_execute($s); $id = (int) mysqli_insert_id($conn);
            }
            lcs_go('questions.php?id=' . $id, 'success', 'Saved. Try it, then send it to a reviewer.');
        }
        if (!$Q) { throw new RuntimeException('Question not found.'); }
        if ($do === 'approve') { if (!lcs_can($conn, 'review')) { throw new RuntimeException('Only reviewers approve questions.'); } lc6_approve($conn, $id, $LC2_ME, $LC2_ADMIN); lcs_go($self, 'success', 'Approved: version ' . ((int) $Q['version'] + 1) . ' is used in papers.'); }
        if ($do === 'redraft') { if (!$canW) { throw new RuntimeException('You cannot write questions.'); } mysqli_query($conn, "UPDATE lc_questions SET status = 'draft', updated_at = '$now' WHERE id = $id"); lcs_go($self, 'success', 'Editing a new draft. Papers keep using the last approved version until this one is approved.'); }
        if ($do === 'retire') { if (!lcs_can($conn, 'review')) { throw new RuntimeException('Only reviewers retire questions.'); } mysqli_query($conn, "UPDATE lc_questions SET status = 'retired', updated_at = '$now' WHERE id = $id"); lc_audit($conn, 'question_retired', 'lc_question', $id, ''); lcs_go($self, 'success', 'Retired: it is no longer drawn or shown in papers.'); }
        if ($do === 'copy') {
            if (!$canW) { throw new RuntimeException('You cannot write questions.'); }
            mysqli_query($conn, "INSERT INTO lc_questions (subject_id, course_id, topic, difficulty, type, title, prompt, definition, marks, negative, partial, force_review, feedback, time_seconds, media_ref, media_kind, tags, status, author_id, created_at, updated_at) SELECT subject_id, course_id, topic, difficulty, type, CONCAT(title, ' (copy)'), prompt, definition, marks, negative, partial, force_review, feedback, time_seconds, media_ref, media_kind, tags, 'draft', $LC2_ME, '$now', '$now' FROM lc_questions WHERE id = $id");
            lcs_go('questions.php?id=' . (int) mysqli_insert_id($conn), 'success', 'Copied as a new draft.');
        }
        if ($do === 'try') {
            $snap = lc6_snapshot($Q); $seed = lc5_seed($conn, 900000 + $id, 'staff:' . $LC2_ME);
            $g = lc5_grade($Q['type'], $snap['definition'], $seed . 'try', $_POST['q']['try'] ?? []); $try = lc6_qscore($snap, $g);
        }
    } catch (RuntimeException $e) { lcs_go($self, 'error', $e->getMessage()); }
}
$cats = lc2_categories($conn, true);
$courses = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, title FROM lc_courses ORDER BY title'), MYSQLI_ASSOC);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'questions.php');
$stB = ['draft' => 'bg-secondary', 'approved' => 'bg-success', 'retired' => 'bg-light text-dark border'];
$typeOpts = function (string $cur) { $h = ''; foreach (lc5_types() as $k => $v) { $h .= '<option value="' . lc2_e($k) . '" data-help="' . lc2_e($v['help']) . '"' . ($k === $cur ? ' selected' : '') . '>' . lc2_e($v['label']) . '</option>'; } return $h; };
$catOpts = function ($cur) use ($cats) { $h = '<option value="">Subject…</option>'; foreach ($cats as $k => $x) { $h .= '<option value="' . $k . '"' . ((int) $cur === $k ? ' selected' : '') . '>' . str_repeat('— ', (int) $x['depth']) . lc2_e($x['name']) . '</option>'; } return $h; };
$form = function (?array $q) use ($typeOpts, $catOpts, $courses, $id): string {
    $d = $q ? (json_decode((string) $q['definition'], true) ?: []) : []; $v = function ($k, $def = '') use ($q) { return lc2_e($q[$k] ?? $def); };
    $h = '<form method="post" enctype="multipart/form-data" class="card border-0 shadow-sm"><div class="card-body small">' . lcs_csrf_field() . '<input type="hidden" name="do" value="save"><input type="hidden" name="id" value="' . (int) ($q['id'] ?? 0) . '">';
    $h .= '<h6 class="mb-1">' . ($q ? 'Edit question' : 'New question') . '</h6><div class="row g-1">';
    $h .= '<div class="col-md-6"><select name="type" class="form-select form-select-sm" data-lc5-type aria-label="Question type">' . $typeOpts($q['type'] ?? 'quiz') . '</select></div><div class="col-md-6"><input name="title" class="form-control form-control-sm" maxlength="200" value="' . $v('title') . '" placeholder="Short title (for the bank)" required aria-label="Title"></div>';
    $h .= '<div class="col-12">' . rc_editor('prompt', (string) ($q['prompt'] ?? ''), 80, 0, 'The question as the candidate reads it (instructions, case, data …)') . '</div>';
    $h .= '<div class="col-12"><div class="text-muted p-2 rounded mb-1" style="background:#F3F5FF;white-space:pre-wrap" data-lc5-help></div><textarea name="source" rows="7" class="form-control form-control-sm font-monospace" placeholder="Answer and rules (see the example above)" aria-label="Answer and rules">' . lc2_e($d['source'] ?? '') . '</textarea></div>';
    $h .= '<div class="col-md-6"><label class="form-label mb-0">Picture, audio or video (optional)</label><input type="file" name="media" accept="image/*,audio/*,video/*" class="form-control form-control-sm">' . (!empty($q['media_ref']) ? '<label class="text-muted"><input type="checkbox" name="remove_media" value="1"> remove the ' . lc2_e($q['media_kind']) . '</label>' : '') . '</div>';
    $h .= '<div class="col-md-6"><label class="form-label mb-0">Subject</label><select name="subject_id" class="form-select form-select-sm">' . $catOpts($q['subject_id'] ?? null) . '</select></div>';
    $h .= '<div class="col-md-4"><input name="topic" class="form-control form-control-sm" maxlength="150" value="' . $v('topic') . '" placeholder="Topic (e.g. Fractions)" aria-label="Topic"></div><div class="col-md-4"><select name="difficulty" class="form-select form-select-sm" aria-label="Difficulty"><option value="">Difficulty…</option>' . implode('', array_map(function ($x) use ($q) { return '<option' . (($q['difficulty'] ?? '') === $x ? ' selected' : '') . '>' . $x . '</option>'; }, LC2_DIFFICULTY)) . '</select></div>';
    $h .= '<div class="col-md-4"><select name="course_id" class="form-select form-select-sm" aria-label="Course"><option value="">Any course</option>' . implode('', array_map(function ($c) use ($q) { return '<option value="' . (int) $c['id'] . '"' . ((int) ($q['course_id'] ?? 0) === (int) $c['id'] ? ' selected' : '') . '>' . lc2_e($c['title']) . '</option>'; }, $courses)) . '</select></div>';
    $h .= '<div class="col-3"><label class="form-label mb-0">Marks</label><input type="number" step="0.25" min="0.25" name="marks" class="form-control form-control-sm" value="' . $v('marks', '1') . '"></div><div class="col-3"><label class="form-label mb-0">Minus if wrong</label><input type="number" step="0.25" min="0" name="negative" class="form-control form-control-sm" value="' . $v('negative', '0') . '"></div>';
    $h .= '<div class="col-3"><label class="form-label mb-0">Time (seconds)</label><input type="number" min="0" name="time_seconds" class="form-control form-control-sm" value="' . $v('time_seconds') . '" placeholder="none"></div><div class="col-3 d-flex flex-column justify-content-end"><label><input type="checkbox" name="partial" value="1"' . ((int) ($q['partial'] ?? 1) ? ' checked' : '') . '> partial marks</label><label><input type="checkbox" name="force_review" value="1"' . ((int) ($q['force_review'] ?? 0) ? ' checked' : '') . '> a teacher confirms</label></div>';
    $h .= '<div class="col-md-8"><input name="feedback" class="form-control form-control-sm" maxlength="2000" value="' . $v('feedback') . '" placeholder="Feedback / explanation shown after the answer" aria-label="Feedback"></div><div class="col-md-4"><input name="tags" class="form-control form-control-sm" maxlength="255" value="' . $v('tags') . '" placeholder="Keywords (comma separated)" aria-label="Keywords"></div>';
    return $h . '</div><button class="btn btn-primary btn-sm mt-2">' . ($q ? 'Save' : 'Create question') . '</button></div></form>' . lc5_builder_assets();
};
if ($Q) {
    $snapNow = lc6_snapshot($Q); $vers = mysqli_fetch_all(mysqli_query($conn, "SELECT v.version, v.at, u.names FROM lc_question_versions v LEFT JOIN users u ON u.id = v.approved_by WHERE v.question_id = $id ORDER BY v.version DESC"), MYSQLI_ASSOC);
    $usedIn = mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT a.id, a.title FROM lc_paper_items i JOIN lc_paper_sections s ON s.id = i.section_id JOIN lc_papers a ON a.id = s.assessment_id WHERE i.question_id = $id"), MYSQLI_ASSOC);
    $seed = lc5_seed($conn, 900000 + $id, 'staff:' . $LC2_ME); ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h5 class="mb-0"><?= lc2_e($Q['title']); ?> <span class="badge <?= $stB[$Q['status']]; ?>"><?= lc2_e(LC6_STATUS[$Q['status']]); ?></span></h5><a href="questions.php" class="btn btn-outline-secondary btn-sm">Question bank</a></div>
<div class="row g-3"><div class="col-xl-7">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><div class="small text-muted mb-1">Try it as a candidate — <?= lc2_e(lc5_label($Q['type'])); ?> · nothing is saved, right answers are shown</div>
        <?php if ($try) { ?><div class="p-2 rounded mb-2 small" style="background:#F3F5FF"><?= lc5_result_html($try['grade'], true); ?><div class="mt-1"><b><?= $try['review'] ? 'Suggested ' . $try['suggested'] . ' / ' . $try['max'] . ' — a teacher confirms' : 'Score ' . $try['score'] . ' / ' . $try['max']; ?></b><?= $Q['feedback'] ? '<div class="text-muted">' . lc2_e($Q['feedback']) . '</div>' : ''; ?></div></div><?php } ?>
        <form method="post" data-no-search><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="try"><input type="hidden" name="id" value="<?= $id; ?>">
            <?= lc6_question_html(['item_id' => 0, 'key' => 'try', 'q' => $snapNow, 'marks' => (float) $Q['marks'], 'required' => 1, 'cond_item_id' => null, 'cond_on' => null], $seed, 'questions.php', 'questions.php?qmedia=' . $id); ?>
            <button class="btn btn-primary btn-sm">Check</button></form><?= lc5_assets(); ?></div></div>
    <?php if ($Q['status'] === 'draft' && $canW) { echo $form($Q); } ?>
</div><div class="col-xl-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small">
        <div><?= lc2_e($cats[(int) $Q['subject_id']]['path'] ?? 'No subject'); ?><?= $Q['topic'] ? ' · ' . lc2_e($Q['topic']) : ''; ?><?= $Q['difficulty'] ? ' · ' . lc2_e($Q['difficulty']) : ''; ?></div>
        <div class="text-muted"><?= (float) $Q['marks']; ?> mark(s)<?= (float) $Q['negative'] ? ' · −' . (float) $Q['negative'] . ' if wrong' : ''; ?> · <?= (int) $Q['partial'] ? 'partial marks' : 'all or nothing'; ?><?= (int) $Q['force_review'] ? ' · a teacher confirms' : ''; ?><?= $Q['time_seconds'] ? ' · ' . (int) $Q['time_seconds'] . ' s' : ''; ?></div>
        <div class="d-flex flex-wrap gap-1 mt-2">
            <?php if ($Q['status'] === 'draft' && lcs_can($conn, 'review')) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="approve" class="btn btn-success btn-sm">Approve</button></form><?php } ?>
            <?php if ($Q['status'] !== 'draft' && $canW) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="redraft" class="btn btn-outline-primary btn-sm">Edit as a new draft</button></form><?php } ?>
            <?php if ($Q['status'] !== 'retired' && lcs_can($conn, 'review')) { ?><form method="post" onsubmit="return confirm('Retire this question? It stops being used in papers.')"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="retire" class="btn btn-outline-danger btn-sm">Retire</button></form><?php } ?>
            <?php if ($canW) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="copy" class="btn btn-outline-secondary btn-sm">Copy</button></form><?php } ?>
        </div>
        <?php if ($Q['status'] === 'draft' && $vers) { ?><div class="mt-2 p-2 rounded" style="background:#FFF0E6;color:#8A3305">Papers use approved version <?= (int) $vers[0]['version']; ?> until this draft is approved.</div><?php } ?>
        <h6 class="mt-3 mb-1">Versions</h6><?php foreach ($vers as $v) { ?><div>v<?= (int) $v['version']; ?> · approved <?= date('d M Y H:i', strtotime($v['at'])); ?> by <?= lc2_e($v['names'] ?? '?'); ?></div><?php } ?><?php if (!$vers) { ?><div class="text-muted">Never approved yet.</div><?php } ?>
        <h6 class="mt-3 mb-1">Used in</h6><?php foreach ($usedIn as $u) { ?><div><a href="assessments.php?id=<?= (int) $u['id']; ?>"><?= lc2_e($u['title']); ?></a></div><?php } ?><?php if (!$usedIn) { ?><div class="text-muted">No assessment (random draws not counted).</div><?php } ?>
    </div></div>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }
$f = ['sub' => (int) ($_GET['sub'] ?? 0), 'type' => (string) ($_GET['type'] ?? ''), 'dif' => (string) ($_GET['dif'] ?? ''), 'st' => (string) ($_GET['st'] ?? ''), 'topic' => trim((string) ($_GET['topic'] ?? '')), 'q' => trim((string) ($_GET['q'] ?? ''))];
$w = ['1 = 1'];
if ($f['sub']) { $w[] = 'q.subject_id IN (' . implode(',', array_map('intval', lc2_category_descendants($cats, $f['sub']))) . ')'; }
foreach (['type' => 'q.type', 'dif' => 'q.difficulty', 'st' => 'q.status', 'topic' => 'q.topic'] as $k => $col) { if ($f[$k] !== '') { $w[] = $col . " = '" . mysqli_real_escape_string($conn, $f[$k]) . "'"; } }
if ($f['q'] !== '') { $like = mysqli_real_escape_string($conn, '%' . $f['q'] . '%'); $w[] = "(q.title LIKE '$like' OR q.tags LIKE '$like' OR q.prompt LIKE '$like')"; }
$rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT q.*, u.names author FROM lc_questions q LEFT JOIN users u ON u.id = q.author_id WHERE ' . implode(' AND ', $w) . ' ORDER BY q.updated_at DESC, q.id DESC LIMIT 300'), MYSQLI_ASSOC);
$topics = array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT topic FROM lc_questions WHERE topic IS NOT NULL AND topic <> '' ORDER BY topic"), MYSQLI_ASSOC), 'topic');
$counts = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT status, COUNT(*) n FROM lc_questions GROUP BY status'), MYSQLI_ASSOC) as $c) { $counts[$c['status']] = (int) $c['n']; }
?>
<div class="row g-3"><div class="col-xl-7">
    <form class="row g-1 mb-2 small" method="get">
        <div class="col-md-4"><select name="sub" class="form-select form-select-sm" aria-label="Subject"><?= str_replace('Subject…', 'All subjects', $catOpts($f['sub'])); ?></select></div>
        <div class="col-md-4"><select name="type" class="form-select form-select-sm" aria-label="Type"><option value="">All types</option><?php foreach (lc5_types() as $k => $v) { ?><option value="<?= lc2_e($k); ?>" <?= $f['type'] === $k ? 'selected' : ''; ?>><?= lc2_e($v['label']); ?></option><?php } ?></select></div>
        <div class="col-md-4"><select name="topic" class="form-select form-select-sm" aria-label="Topic"><option value="">All topics</option><?php foreach ($topics as $x) { ?><option <?= $f['topic'] === $x ? 'selected' : ''; ?>><?= lc2_e($x); ?></option><?php } ?></select></div>
        <div class="col-md-3"><select name="dif" class="form-select form-select-sm" aria-label="Difficulty"><option value="">Any difficulty</option><?php foreach (LC2_DIFFICULTY as $x) { ?><option <?= $f['dif'] === $x ? 'selected' : ''; ?>><?= $x; ?></option><?php } ?></select></div>
        <div class="col-md-3"><select name="st" class="form-select form-select-sm" aria-label="Status"><option value="">Any status</option><?php foreach (LC6_STATUS as $k => $x) { ?><option value="<?= $k; ?>" <?= $f['st'] === $k ? 'selected' : ''; ?>><?= $x; ?> (<?= (int) ($counts[$k] ?? 0); ?>)</option><?php } ?></select></div>
        <div class="col-md-4"><input name="q" value="<?= lc2_e($f['q']); ?>" class="form-control form-control-sm" placeholder="Search title, keywords, text" aria-label="Search"></div>
        <div class="col-md-2"><button class="btn btn-outline-primary btn-sm w-100">Filter</button></div></form>
    <div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table table-sm small mb-0 align-middle"><thead><tr><th class="ps-3">Question</th><th>Type</th><th>Subject · topic</th><th class="text-end">Marks</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($rows as $r) { ?><tr><td class="ps-3"><a href="?id=<?= (int) $r['id']; ?>"><?= lc2_e($r['title']); ?></a><div class="text-muted"><?= lc2_e($r['difficulty'] ?? ''); ?><?= $r['author'] ? ' · ' . lc2_e($r['author']) : ''; ?></div></td><td><i class="bi bi-<?= lc2_e(lc5_types()[$r['type']]['icon'] ?? 'question'); ?>"></i> <?= lc2_e(lc5_label($r['type'])); ?></td>
            <td><?= lc2_e($cats[(int) $r['subject_id']]['name'] ?? '—'); ?><?= $r['topic'] ? ' · ' . lc2_e($r['topic']) : ''; ?></td><td class="text-end"><?= (float) $r['marks']; ?></td><td><span class="badge <?= $stB[$r['status']]; ?>"><?= lc2_e(LC6_STATUS[$r['status']]); ?></span><?= (int) $r['version'] ? ' <span class="text-muted">v' . (int) $r['version'] . '</span>' : ''; ?></td></tr><?php } ?>
        <?php if (!$rows) { ?><tr><td colspan="5" class="text-center text-muted py-3">No question matches.</td></tr><?php } ?></tbody></table></div></div>
</div><div class="col-xl-5"><?php if ($canW) { echo $form(null); } ?></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>