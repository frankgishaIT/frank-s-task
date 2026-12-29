<?php
/**
 * NEW FILE: modules/learning/assessments.php — ASSESSMENT BUILDER (spec 24 §4, batch 69).
 * An assessment (practice, quiz, test, examination) of a course or unit: instructions, duration, pass mark,
 * attempts, shuffling, when results are shown, opening and closing dates; sections with an introduction (a case
 * study or scenario) and "answer any N"; fixed questions or random draws from the approved bank; mandatory,
 * optional and conditional questions; marks per question. "Check the paper" lists problems; "Preview" shows the
 * paper as a candidate sees it and marks it (nothing saved). Approval by a reviewer makes it ready for the
 * examination engine (batch 70). learning.questions to build; learning.review to approve.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_bank.php';
require_once __DIR__ . '/../../includes/lc_exam.php'; // NEW (batch 70): publication, attempts
if (!lcs_can($conn, 'questions') && !lcs_can($conn, 'review')) { lcs_deny(); }
lc6_ensure($conn);
lc7_ensure($conn);
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$A = $id ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_papers WHERE id = $id")) : null;
$self = 'assessments.php' . ($A ? '?id=' . $id : '');
$canW = lcs_can($conn, 'questions');
$t = function (string $k, int $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
$dt = function (string $k) { $v = trim((string) ($_POST[$k] ?? '')); return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v) ? str_replace('T', ' ', $v) . ':00' : null; };
$own = function (int $secId) use ($conn, $id): bool { return (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_paper_sections WHERE id = $secId AND assessment_id = $id")); };
$graded = null; $previewMode = isset($_GET['preview']) || ($_POST['do'] ?? '') === 'mark';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go($self, 'error', 'The form expired.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = lc2_now();
    try {
        $locked = $A && $A['status'] !== 'draft';
        if (in_array($do, ['save', 'add_section', 'save_section', 'del_section', 'add_item', 'del_item', 'move_item'], true)) { if (!$canW) { throw new RuntimeException('You cannot build assessments.'); } if ($locked) { throw new RuntimeException('Approved: reopen it as a draft to change it.'); } }
        if ($do === 'save') {
            $title = $t('title', 200); if (mb_strlen($title) < 3) { throw new RuntimeException('Give the assessment a title.'); }
            $kind = isset(LC6_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'quiz'; $co = (int) ($_POST['course_id'] ?? 0) ?: null; $mo = (int) ($_POST['module_id'] ?? 0) ?: null;
            $ins = rc_clean((string) ($_POST['instructions'] ?? '')); $dur = (int) ($_POST['duration_minutes'] ?? 0) ?: null; $pass = max(0, min(100, (int) ($_POST['pass_pct'] ?? 50))); $att = max(0, min(20, (int) ($_POST['attempts'] ?? 1)));
            $sh = !empty($_POST['shuffle']) ? 1 : 0; $res = in_array($_POST['show_results'] ?? '', ['now', 'after', 'never'], true) ? $_POST['show_results'] : 'after'; $op = $dt('opens_at'); $cl = $dt('closes_at');
            if ($op && $cl && $cl <= $op) { throw new RuntimeException('The closing date must be after the opening date.'); }
            if ($A) { $s = mysqli_prepare($conn, 'UPDATE lc_papers SET course_id = ?, module_id = ?, title = ?, instructions = ?, kind = ?, duration_minutes = ?, pass_pct = ?, attempts = ?, shuffle = ?, show_results = ?, opens_at = ?, closes_at = ?, updated_at = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'iisssiiiissssi', $co, $mo, $title, $ins, $kind, $dur, $pass, $att, $sh, $res, $op, $cl, $now, $id); }
            else { $s = mysqli_prepare($conn, "INSERT INTO lc_papers (course_id, module_id, title, instructions, kind, duration_minutes, pass_pct, attempts, shuffle, show_results, opens_at, closes_at, status, author_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?, ?)"); mysqli_stmt_bind_param($s, 'iisssiiiisssiss', $co, $mo, $title, $ins, $kind, $dur, $pass, $att, $sh, $res, $op, $cl, $LC2_ME, $now, $now); }
            mysqli_stmt_execute($s); if (!$A) { $id = (int) mysqli_insert_id($conn); mysqli_query($conn, "INSERT INTO lc_paper_sections (assessment_id, title, sort) VALUES ($id, 'Section A', 1)"); }
            lcs_go('assessments.php?id=' . $id, 'success', 'Saved.');
        }
        if (!$A) { throw new RuntimeException('Assessment not found.'); }
        if ($do === 'add_section') { $n = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_paper_sections WHERE assessment_id = $id"))[0]; $ti = 'Section ' . chr(65 + min(25, $n)); $s = mysqli_prepare($conn, 'INSERT INTO lc_paper_sections (assessment_id, title, sort) VALUES (?, ?, ?)'); $so = $n + 1; mysqli_stmt_bind_param($s, 'isi', $id, $ti, $so); mysqli_stmt_execute($s); lcs_go($self, 'success', 'Section added.'); }
        if ($do === 'save_section') {
            $sid = (int) $_POST['section_id']; if (!$own($sid)) { throw new RuntimeException('Not found.'); }
            $ti = $t('stitle', 200) ?: 'Section'; $in = rc_clean((string) ($_POST['intro'] ?? '')); $ch = (int) ($_POST['choose'] ?? 0) ?: null; $tm = (int) ($_POST['time_minutes'] ?? 0) ?: null;
            $s = mysqli_prepare($conn, 'UPDATE lc_paper_sections SET title = ?, intro = ?, choose = ?, time_minutes = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'ssiii', $ti, $in, $ch, $tm, $sid); mysqli_stmt_execute($s); lcs_go($self . '#s' . $sid, 'success', 'Section saved.');
        }
        if ($do === 'del_section') { $sid = (int) $_POST['section_id']; if (!$own($sid)) { throw new RuntimeException('Not found.'); } mysqli_query($conn, "DELETE FROM lc_paper_items WHERE section_id = $sid"); mysqli_query($conn, "DELETE FROM lc_paper_sections WHERE id = $sid"); lcs_go($self, 'success', 'Section removed.'); }
        if ($do === 'add_item') {
            $sid = (int) $_POST['section_id']; if (!$own($sid)) { throw new RuntimeException('Not found.'); }
            $kind = ($_POST['kind'] ?? '') === 'draw' ? 'draw' : 'fixed'; $req = ($_POST['required'] ?? '1') === '0' ? 0 : 1; $mk = (string) ($_POST['marks'] ?? '') !== '' ? max(0, round((float) $_POST['marks'], 2)) : null; $so = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(MAX(sort), 0) + 1 FROM lc_paper_items WHERE section_id = $sid"))[0];
            $ci = (int) ($_POST['cond_item_id'] ?? 0) ?: null; $con = in_array($_POST['cond_on'] ?? '', ['answered', 'right', 'wrong'], true) ? $_POST['cond_on'] : null;
            if ($ci && (!$con || !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_paper_items i JOIN lc_paper_sections s ON s.id = i.section_id WHERE i.id = $ci AND s.assessment_id = $id AND i.kind = 'fixed'")))) { throw new RuntimeException('A condition must point to a fixed question of this assessment.'); }
            if ($kind === 'fixed') {
                $qid = (int) ($_POST['question_id'] ?? 0); $q = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, status FROM lc_questions WHERE id = $qid"));
                if (!$q || $q['status'] === 'retired') { throw new RuntimeException('Choose a question of the bank (not retired).'); }
                if (!lc6_approved($conn, $qid)) { throw new RuntimeException('This question has never been approved: approve it first.'); }
                $s = mysqli_prepare($conn, "INSERT INTO lc_paper_items (section_id, kind, question_id, required, cond_item_id, cond_on, marks, sort) VALUES (?, 'fixed', ?, ?, ?, ?, ?, ?)"); mysqli_stmt_bind_param($s, 'iiiisdi', $sid, $qid, $req, $ci, $con, $mk, $so); mysqli_stmt_execute($s);
            } else {
                $n = max(1, min(100, (int) ($_POST['draw_n'] ?? 1))); $ds = (int) ($_POST['draw_subject'] ?? 0) ?: null; $dtp = $t('draw_topic', 150) ?: null; $dd = in_array($_POST['draw_difficulty'] ?? '', LC2_DIFFICULTY, true) ? $_POST['draw_difficulty'] : null; $dy = isset(lc5_types()[$_POST['draw_type'] ?? '']) ? $_POST['draw_type'] : null;
                $s = mysqli_prepare($conn, "INSERT INTO lc_paper_items (section_id, kind, draw_n, draw_subject, draw_topic, draw_difficulty, draw_type, required, marks, sort) VALUES (?, 'draw', ?, ?, ?, ?, ?, ?, ?, ?)"); mysqli_stmt_bind_param($s, 'iiisssidi', $sid, $n, $ds, $dtp, $dd, $dy, $req, $mk, $so); mysqli_stmt_execute($s);
            }
            lcs_go($self . '#s' . $sid, 'success', 'Added.');
        }
        if ($do === 'del_item' || $do === 'move_item') {
            $iid = (int) $_POST['item_id']; $it = mysqli_fetch_assoc(mysqli_query($conn, "SELECT i.* FROM lc_paper_items i JOIN lc_paper_sections s ON s.id = i.section_id WHERE i.id = $iid AND s.assessment_id = $id")); if (!$it) { throw new RuntimeException('Not found.'); }
            if ($do === 'del_item') { mysqli_query($conn, "UPDATE lc_paper_items SET cond_item_id = NULL, cond_on = NULL WHERE cond_item_id = $iid"); mysqli_query($conn, "DELETE FROM lc_paper_items WHERE id = $iid"); }
            else { $dir = ($_POST['dir'] ?? '') === 'up' ? -1 : 1; $sib = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, sort FROM lc_paper_items WHERE section_id = ' . (int) $it['section_id'] . ' AND sort ' . ($dir < 0 ? '<' : '>') . ' ' . (int) $it['sort'] . ' ORDER BY sort ' . ($dir < 0 ? 'DESC' : 'ASC') . ' LIMIT 1')); if ($sib) { mysqli_query($conn, 'UPDATE lc_paper_items SET sort = ' . (int) $sib['sort'] . " WHERE id = $iid"); mysqli_query($conn, 'UPDATE lc_paper_items SET sort = ' . (int) $it['sort'] . ' WHERE id = ' . (int) $sib['id']); } }
            lcs_go($self . '#s' . (int) $it['section_id'], 'success', 'Done.');
        }
        if ($do === 'approve') {
            if (!lcs_can($conn, 'review')) { throw new RuntimeException('Only reviewers approve assessments.'); }
            if ((int) $A['author_id'] === $LC2_ME && !$LC2_ADMIN) { throw new RuntimeException('Another reviewer must approve your own assessment.'); }
            $p = lc6_paper($conn, $id, 'check'); if ($p['problems']) { throw new RuntimeException('Fix the problems first: ' . $p['problems'][0]); } if ($p['max'] <= 0) { throw new RuntimeException('The paper has no question.'); }
            mysqli_query($conn, "UPDATE lc_papers SET status = 'approved', approved_by = $LC2_ME, approved_at = '$now' WHERE id = $id"); lc_audit($conn, 'assessment_approved', 'lc_assessment', $id, ['max' => $p['max']]); lcs_go($self, 'success', 'Approved.');
        }
        if ($do === 'publish') { if (!lcs_can($conn, 'publish')) { throw new RuntimeException('Only publishers publish assessments.'); } if ($A['status'] !== 'approved') { throw new RuntimeException('Approve it first.'); } mysqli_query($conn, "UPDATE lc_papers SET status = 'published', published_at = '$now' WHERE id = $id"); lc_audit($conn, 'assessment_published', 'lc_assessment', $id, ''); lcs_go($self, 'success', 'Published: candidates with access can take it' . ($A['opens_at'] ? ' from ' . date('d M Y H:i', strtotime($A['opens_at'])) : '') . '.'); }
        if ($do === 'unpublish') { if (!lcs_can($conn, 'publish')) { throw new RuntimeException('Only publishers unpublish assessments.'); } mysqli_query($conn, "UPDATE lc_papers SET status = 'approved' WHERE id = $id"); lcs_go($self, 'success', 'Unpublished: no new attempt can start (running attempts can finish).'); }
        if ($do === 'reopen') { if (!$canW) { throw new RuntimeException('You cannot build assessments.'); } mysqli_query($conn, "UPDATE lc_papers SET status = 'draft', updated_at = '$now' WHERE id = $id"); lcs_go($self, 'success', 'Back to draft.'); }
        if ($do === 'archive') { if (!lcs_can($conn, 'review')) { throw new RuntimeException('Only reviewers archive assessments.'); } mysqli_query($conn, "UPDATE lc_papers SET status = 'archived', updated_at = '$now' WHERE id = $id"); lcs_go($self, 'success', 'Archived.'); }
        if ($do === 'mark') { $paper = lc6_paper($conn, $id, 'preview:' . $LC2_ME); $graded = lc6_grade_paper($paper, is_array($_POST['q'] ?? null) ? $_POST['q'] : [], 'preview:' . $LC2_ME); }
    } catch (RuntimeException $e) { lcs_go($self, 'error', $e->getMessage()); }
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'assessments.php');
$courses = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, title FROM lc_courses ORDER BY title'), MYSQLI_ASSOC);
$cats = lc2_categories($conn, true);
$stB = ['draft' => 'bg-secondary', 'approved' => 'bg-success', 'published' => 'bg-primary', 'archived' => 'bg-light text-dark border'];
$num = function ($v) { return rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); };
if (!$A) {
    $rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT a.*, c.title ctitle, (SELECT COUNT(*) FROM lc_paper_items i JOIN lc_paper_sections s ON s.id = i.section_id WHERE s.assessment_id = a.id) items FROM lc_papers a LEFT JOIN lc_courses c ON c.id = a.course_id ORDER BY a.updated_at DESC'), MYSQLI_ASSOC); ?>
<div class="row g-3"><div class="col-xl-8"><div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table table-sm small mb-0 align-middle"><thead><tr><th class="ps-3">Assessment</th><th>Course</th><th>Kind</th><th class="text-center">Duration</th><th class="text-center">Items</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($rows as $r) { ?><tr><td class="ps-3"><a href="?id=<?= (int) $r['id']; ?>"><b><?= lc2_e($r['title']); ?></b></a></td><td><?= lc2_e($r['ctitle'] ?? '—'); ?></td><td><?= lc2_e(LC6_KINDS[$r['kind']]); ?></td><td class="text-center"><?= $r['duration_minutes'] ? (int) $r['duration_minutes'] . ' min' : 'no limit'; ?></td><td class="text-center"><?= (int) $r['items']; ?></td><td><span class="badge <?= $stB[$r['status']] ?? 'bg-secondary'; ?>"><?= lc2_e(ucfirst($r['status'])); ?></span></td></tr><?php } ?>
    <?php if (!$rows) { ?><tr><td colspan="6" class="text-center text-muted py-3">No assessment yet.</td></tr><?php } ?></tbody></table></div></div></div>
<div class="col-xl-4"><?php if ($canW) { ?><form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="save"><h6 class="mb-1">New assessment</h6>
    <input name="title" class="form-control form-control-sm mb-1" placeholder="Title, e.g. Unit 1 test — Fractions" required aria-label="Title">
    <div class="row g-1"><div class="col-6"><select name="kind" class="form-select form-select-sm" aria-label="Kind"><?php foreach (LC6_KINDS as $k => $l) { ?><option value="<?= $k; ?>"><?= $l; ?></option><?php } ?></select></div><div class="col-6"><select name="course_id" class="form-select form-select-sm" aria-label="Course"><option value="">Course…</option><?php foreach ($courses as $c) { ?><option value="<?= (int) $c['id']; ?>"><?= lc2_e($c['title']); ?></option><?php } ?></select></div>
    <div class="col-6"><input type="number" min="1" name="duration_minutes" class="form-control form-control-sm" placeholder="Minutes (empty = no limit)" aria-label="Duration"></div><div class="col-6"><input type="number" min="0" max="100" name="pass_pct" class="form-control form-control-sm" value="50" aria-label="Pass mark %"></div></div>
    <button class="btn btn-primary btn-sm mt-2">Create</button></div></form><?php } ?></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }
$paper = lc6_paper($conn, $id, 'preview:' . $LC2_ME);
$secs = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_paper_sections WHERE assessment_id = $id ORDER BY sort, id"), MYSQLI_ASSOC);
$fixedAll = mysqli_fetch_all(mysqli_query($conn, "SELECT i.id, q.title, s.title stitle FROM lc_paper_items i JOIN lc_paper_sections s ON s.id = i.section_id JOIN lc_questions q ON q.id = i.question_id WHERE s.assessment_id = $id AND i.kind = 'fixed' ORDER BY s.sort, i.sort"), MYSQLI_ASSOC);
$bank = mysqli_fetch_all(mysqli_query($conn, "SELECT id, title, type, marks, status, topic FROM lc_questions WHERE status <> 'retired' AND version > 0 ORDER BY title LIMIT 1000"), MYSQLI_ASSOC);
$editable = $canW && $A['status'] === 'draft';
$modules = $A['course_id'] ? mysqli_fetch_all(mysqli_query($conn, 'SELECT id, code, name FROM lc_modules WHERE course_id = ' . (int) $A['course_id'] . ' ORDER BY sort, id'), MYSQLI_ASSOC) : [];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h5 class="mb-0"><?= lc2_e($A['title']); ?> <span class="badge <?= $stB[$A['status']] ?? 'bg-secondary'; ?>"><?= lc2_e(ucfirst($A['status'])); ?></span></h5>
    <div class="d-flex gap-1"><a href="?id=<?= $id; ?><?= $previewMode ? '' : '&preview=1'; ?>" class="btn btn-outline-primary btn-sm"><?= $previewMode ? 'Back to the builder' : 'Preview as a candidate'; ?></a><a href="assessments.php" class="btn btn-outline-secondary btn-sm">All assessments</a></div></div>
<div class="small text-muted mb-2"><?= lc2_e(LC6_KINDS[$A['kind']]); ?> · <?= $A['duration_minutes'] ? (int) $A['duration_minutes'] . ' minutes' : 'no time limit'; ?> · pass <?= (int) $A['pass_pct']; ?>% · <?= (int) $A['attempts'] ?: 'unlimited'; ?> attempt(s) · total <b><?= $num($paper['max']); ?> marks</b><?= $A['opens_at'] ? ' · opens ' . date('d M Y H:i', strtotime($A['opens_at'])) : ''; ?><?= $A['closes_at'] ? ' · closes ' . date('d M Y H:i', strtotime($A['closes_at'])) : ''; ?></div>
<?php if ($paper['problems']) { ?><div class="alert alert-light border small py-2" style="border-left:4px solid #E8590C !important"><b>Check the paper:</b><?php foreach ($paper['problems'] as $p) { ?><div><?= lc2_e($p); ?></div><?php } ?></div><?php } ?>
<?php if ($previewMode) { ?>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="small text-muted mb-2">Preview: the paper as a candidate sees it (random questions are drawn for you). Nothing is saved; marks and right answers are shown after “Mark the paper”. The timer and saving come with the examination engine.</div>
    <?php if ($graded) { ?><div class="p-2 rounded mb-3" style="background:#F3F5FF"><b>Score: <?= $num($graded['score']); ?> / <?= $num($graded['max']); ?></b> (<?= $graded['max'] > 0 ? (int) round(100 * max(0, $graded['score']) / $graded['max']) : 0; ?>%)<?= $graded['pending'] ? ' · ' . $graded['pending'] . ' answer(s) wait for a teacher (their suggested marks are counted here)' : ''; ?> · <?= $graded['max'] > 0 && 100 * $graded['score'] / $graded['max'] >= (int) $A['pass_pct'] ? '<b style="color:#0A7A4B">passed</b>' : '<b style="color:#B42318">not passed</b>'; ?></div><?php } ?>
    <div class="mb-2 small"><?= rc_render((string) $A['instructions']); ?></div>
    <form method="post" data-no-search><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="mark"><input type="hidden" name="id" value="<?= $id; ?>">
    <?php foreach ($paper['sections'] as $sec) { ?><div class="mb-3"><h6 class="mb-1"><?= lc2_e($sec['title']); ?> <span class="text-muted small"><?= $num($sec['max']); ?> marks<?= $sec['choose'] ? ' · answer any ' . (int) $sec['choose'] : ''; ?><?= $sec['time_minutes'] ? ' · ' . (int) $sec['time_minutes'] . ' min' : ''; ?></span></h6>
        <?php if (trim(strip_tags((string) $sec['intro'])) !== '') { ?><div class="border-start ps-2 mb-2 small" style="border-color:#1E2FE0 !important"><?= rc_render((string) $sec['intro']); ?></div><?php } ?>
        <?php foreach ($sec['items'] as $it) { echo lc6_question_html($it, 'preview:' . $LC2_ME, 'questions.php', 'questions.php?qmedia=' . (int) $it['q']['id'] . '&v=' . (int) $it['q']['version']);
            if ($graded && isset($graded['items'][$it['key']])) { $gi = $graded['items'][$it['key']]; ?><div class="small p-2 rounded mb-2" style="background:#FAFBFF;margin-top:-6px"><?php if (!empty($gi['skipped'])) { ?><span class="text-muted">Not shown (its condition was not met) — not counted.</span><?php } else { ?><?= lc5_result_html($gi['grade'], true); ?><b><?= $gi['review'] ? 'Suggested ' . $num($gi['suggested']) . ' / ' . $num($gi['max']) . ' — a teacher confirms' : $num($gi['score']) . ' / ' . $num($gi['max']); ?></b><?= $it['q']['feedback'] ? '<div class="text-muted">' . lc2_e($it['q']['feedback']) . '</div>' : ''; ?><?php } ?></div><?php } } ?>
        <?php if (!$sec['items']) { ?><div class="text-muted small">No question in this section.</div><?php } ?></div><?php } ?>
    <button class="btn btn-primary btn-sm">Mark the paper</button></form><?= lc5_assets(); ?>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; exit; } ?>
<div class="row g-3"><div class="col-xl-7">
    <?php foreach ($secs as $s) { $sid = (int) $s['id']; $items = mysqli_fetch_all(mysqli_query($conn, "SELECT i.*, q.title qtitle, q.type qtype, q.marks qmarks, q.status qstatus FROM lc_paper_items i LEFT JOIN lc_questions q ON q.id = i.question_id WHERE i.section_id = $sid ORDER BY i.sort, i.id"), MYSQLI_ASSOC); ?>
    <div class="card border-0 shadow-sm mb-3" id="s<?= $sid; ?>"><div class="card-body small">
        <?php if ($editable) { ?><form method="post" class="mb-2"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="save_section"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="section_id" value="<?= $sid; ?>">
            <div class="row g-1"><div class="col-md-6"><input name="stitle" class="form-control form-control-sm fw-semibold" value="<?= lc2_e($s['title']); ?>" aria-label="Section title"></div><div class="col-md-3"><input type="number" min="1" name="choose" class="form-control form-control-sm" value="<?= lc2_e($s['choose']); ?>" placeholder="Answer any N" title="Leave empty: all questions" aria-label="Answer any N"></div><div class="col-md-3"><input type="number" min="1" name="time_minutes" class="form-control form-control-sm" value="<?= lc2_e($s['time_minutes']); ?>" placeholder="Minutes" aria-label="Section time"></div>
            <div class="col-12"><details <?= trim(strip_tags((string) $s['intro'])) !== '' ? 'open' : ''; ?>><summary class="text-muted">Introduction / case study</summary><?= rc_editor('intro', (string) $s['intro'], 70, 0, 'A case study, scenario or data the questions of this section refer to'); ?></details></div></div>
            <button class="btn btn-outline-primary btn-sm mt-1">Save section</button> <button name="do" value="del_section" class="btn btn-link btn-sm text-danger" onclick="return confirm('Remove this section and its questions?')">remove section</button></form>
        <?php } else { ?><h6 class="mb-1"><?= lc2_e($s['title']); ?><?= $s['choose'] ? ' <span class="text-muted">· answer any ' . (int) $s['choose'] . '</span>' : ''; ?></h6><?php } ?>
        <table class="table table-sm mb-1"><tbody>
        <?php foreach ($items as $n => $it) { ?><tr><td style="width:24px"><?= $n + 1; ?></td>
            <td><?php if ($it['kind'] === 'fixed') { ?><a href="questions.php?id=<?= (int) $it['question_id']; ?>"><?= lc2_e($it['qtitle'] ?? '?'); ?></a> <span class="text-muted"><?= lc2_e(lc5_label((string) $it['qtype'])); ?><?= $it['qstatus'] !== 'approved' ? ' · ' . lc2_e($it['qstatus']) . ' (the last approved version is used)' : ''; ?></span>
                <?php } else { ?><i class="bi bi-shuffle"></i> <?= (int) $it['draw_n']; ?> random question(s)<span class="text-muted"><?= $it['draw_subject'] ? ' · ' . lc2_e($cats[(int) $it['draw_subject']]['name'] ?? '?') : ''; ?><?= $it['draw_topic'] ? ' · ' . lc2_e($it['draw_topic']) : ''; ?><?= $it['draw_difficulty'] ? ' · ' . lc2_e($it['draw_difficulty']) : ''; ?><?= $it['draw_type'] ? ' · ' . lc2_e(lc5_label($it['draw_type'])) : ''; ?></span><?php } ?>
                <div class="text-muted"><?= $it['required'] ? 'mandatory' : 'optional'; ?><?= $it['cond_item_id'] ? ' · conditional (when #' . (int) $it['cond_item_id'] . ' is ' . lc2_e($it['cond_on']) . ')' : ''; ?> · <?= $it['marks'] !== null ? $num($it['marks']) . ' marks (set here)' : ($it['kind'] === 'fixed' ? $num($it['qmarks']) . ' marks' : 'marks of each question'); ?> · item #<?= (int) $it['id']; ?></div></td>
            <td class="text-end text-nowrap"><?php if ($editable) { ?><form method="post" class="d-inline"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="item_id" value="<?= (int) $it['id']; ?>"><input type="hidden" name="do" value="move_item"><button name="dir" value="up" class="btn btn-link btn-sm p-0" aria-label="Move up">↑</button> <button name="dir" value="down" class="btn btn-link btn-sm p-0" aria-label="Move down">↓</button></form> <form method="post" class="d-inline"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="item_id" value="<?= (int) $it['id']; ?>"><button name="do" value="del_item" class="btn btn-link btn-sm p-0 text-danger" aria-label="Remove">×</button></form><?php } ?></td></tr><?php } ?>
        <?php if (!$items) { ?><tr><td class="text-muted">No question yet.</td></tr><?php } ?></tbody></table>
        <?php if ($editable) { ?><details><summary class="text-primary">+ Add a question or a random draw</summary>
            <form method="post" class="row g-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="add_item"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="section_id" value="<?= $sid; ?>">
                <div class="col-12"><label class="me-2"><input type="radio" name="kind" value="fixed" checked onchange="this.form.querySelectorAll('.lc6d').forEach(function(x){x.style.display='none'});this.form.querySelector('.lc6f').style.display=''"> a question of the bank</label><label><input type="radio" name="kind" value="draw" onchange="this.form.querySelectorAll('.lc6d').forEach(function(x){x.style.display=''});this.form.querySelector('.lc6f').style.display='none'"> random questions</label></div>
                <div class="col-12 lc6f"><select name="question_id" class="form-select form-select-sm" data-searchable aria-label="Question"><option value="">Choose an approved question…</option><?php foreach ($bank as $b) { ?><option value="<?= (int) $b['id']; ?>"><?= lc2_e($b['title'] . ($b['topic'] ? ' · ' . $b['topic'] : '') . ' — ' . lc5_label($b['type']) . ' (' . (float) $b['marks'] . ')'); ?></option><?php } ?></select></div>
                <div class="col-3 lc6d" style="display:none"><input type="number" min="1" name="draw_n" value="5" class="form-control form-control-sm" aria-label="How many"></div><div class="col-9 lc6d" style="display:none"><select name="draw_subject" class="form-select form-select-sm" aria-label="Subject"><option value="">Any subject</option><?php foreach ($cats as $k => $x) { ?><option value="<?= $k; ?>"><?= str_repeat('— ', (int) $x['depth']) . lc2_e($x['name']); ?></option><?php } ?></select></div>
                <div class="col-4 lc6d" style="display:none"><input name="draw_topic" class="form-control form-control-sm" placeholder="Topic (exact)" aria-label="Topic"></div><div class="col-4 lc6d" style="display:none"><select name="draw_difficulty" class="form-select form-select-sm" aria-label="Difficulty"><option value="">Any difficulty</option><?php foreach (LC2_DIFFICULTY as $x) { ?><option><?= $x; ?></option><?php } ?></select></div><div class="col-4 lc6d" style="display:none"><select name="draw_type" class="form-select form-select-sm" aria-label="Type"><option value="">Any type</option><?php foreach (lc5_types() as $k => $v) { ?><option value="<?= lc2_e($k); ?>"><?= lc2_e($v['label']); ?></option><?php } ?></select></div>
                <div class="col-4"><select name="required" class="form-select form-select-sm" aria-label="Mandatory"><option value="1">Mandatory</option><option value="0">Optional</option></select></div><div class="col-4"><input type="number" step="0.25" min="0" name="marks" class="form-control form-control-sm" placeholder="Marks (default: question's)" aria-label="Marks"></div>
                <div class="col-4 lc6f"><select name="cond_on" class="form-select form-select-sm" aria-label="Condition"><option value="">Always shown</option><option value="answered">Only if … is answered</option><option value="right">Only if … is right</option><option value="wrong">Only if … is wrong</option></select></div>
                <div class="col-12 lc6f"><select name="cond_item_id" class="form-select form-select-sm" aria-label="Condition question"><option value="">… (the earlier question)</option><?php foreach ($fixedAll as $fx) { ?><option value="<?= (int) $fx['id']; ?>">#<?= (int) $fx['id']; ?> <?= lc2_e($fx['stitle'] . ' · ' . $fx['title']); ?></option><?php } ?></select></div>
                <div class="col-12"><button class="btn btn-primary btn-sm">Add</button></div></form></details><?php } ?>
    </div></div>
    <?php } ?>
    <?php if ($editable) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="add_section"><input type="hidden" name="id" value="<?= $id; ?>"><button class="btn btn-outline-primary btn-sm">+ Add a section</button></form><?php } ?>
</div><div class="col-xl-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small d-flex flex-wrap gap-1">
        <?php if ($A['status'] === 'draft' && lcs_can($conn, 'review')) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="approve" class="btn btn-success btn-sm">Approve</button></form><?php } ?>
        <?php if ($A['status'] === 'approved' && lcs_can($conn, 'publish')) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="publish" class="btn btn-primary btn-sm">Publish</button></form><?php } ?>
        <?php if ($A['status'] === 'published' && lcs_can($conn, 'publish')) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="unpublish" class="btn btn-outline-secondary btn-sm">Unpublish</button></form><?php } ?>
        <?php if (in_array($A['status'], ['approved', 'archived'], true) && $canW) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="reopen" class="btn btn-outline-primary btn-sm">Reopen as draft</button></form><?php } ?>
        <?php $nAtt = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_exam_attempts WHERE paper_id = $id AND status <> 'void'"))[0]; if ($nAtt) { ?><a href="exam_marking.php?paper=<?= $id; ?>" class="btn btn-outline-primary btn-sm"><?= $nAtt; ?> attempt(s) — results</a><?php } ?>
        <?php if ($A['status'] !== 'archived' && lcs_can($conn, 'review')) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><button name="do" value="archive" class="btn btn-outline-secondary btn-sm">Archive</button></form><?php } ?>
        <span class="text-muted align-self-center">Published assessments are offered to learners whose access covers the course or unit, or who bought the examination (Prices &amp; access). Each attempt keeps its own copy of the paper.</span></div></div>
    <form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= $id; ?>"><fieldset <?= $editable ? '' : 'disabled'; ?>>
        <h6 class="mb-1">Settings</h6><div class="row g-1">
        <div class="col-12"><input name="title" class="form-control form-control-sm" value="<?= lc2_e($A['title']); ?>" required aria-label="Title"></div>
        <div class="col-6"><label class="form-label mb-0">Kind</label><select name="kind" class="form-select form-select-sm"><?php foreach (LC6_KINDS as $k => $l) { ?><option value="<?= $k; ?>" <?= $A['kind'] === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
        <div class="col-6"><label class="form-label mb-0">Course</label><select name="course_id" class="form-select form-select-sm"><option value="">—</option><?php foreach ($courses as $c) { ?><option value="<?= (int) $c['id']; ?>" <?= (int) $A['course_id'] === (int) $c['id'] ? 'selected' : ''; ?>><?= lc2_e($c['title']); ?></option><?php } ?></select></div>
        <?php if ($modules) { ?><div class="col-12"><label class="form-label mb-0">Unit (optional)</label><select name="module_id" class="form-select form-select-sm"><option value="">Whole course</option><?php foreach ($modules as $mo) { ?><option value="<?= (int) $mo['id']; ?>" <?= (int) $A['module_id'] === (int) $mo['id'] ? 'selected' : ''; ?>><?= lc2_e($mo['code'] . ' ' . $mo['name']); ?></option><?php } ?></select></div><?php } ?>
        <div class="col-12"><?= rc_editor('instructions', (string) $A['instructions'], 70, 0, 'Instructions to candidates'); ?></div>
        <div class="col-4"><label class="form-label mb-0">Minutes</label><input type="number" min="1" name="duration_minutes" class="form-control form-control-sm" value="<?= lc2_e($A['duration_minutes']); ?>" placeholder="no limit"></div><div class="col-4"><label class="form-label mb-0">Pass %</label><input type="number" min="0" max="100" name="pass_pct" class="form-control form-control-sm" value="<?= (int) $A['pass_pct']; ?>"></div><div class="col-4"><label class="form-label mb-0">Attempts (0 = no limit)</label><input type="number" min="0" max="20" name="attempts" class="form-control form-control-sm" value="<?= (int) $A['attempts']; ?>"></div>
        <div class="col-6"><label class="form-label mb-0">Opens</label><input type="datetime-local" name="opens_at" class="form-control form-control-sm" value="<?= $A['opens_at'] ? date('Y-m-d\TH:i', strtotime($A['opens_at'])) : ''; ?>"></div><div class="col-6"><label class="form-label mb-0">Closes</label><input type="datetime-local" name="closes_at" class="form-control form-control-sm" value="<?= $A['closes_at'] ? date('Y-m-d\TH:i', strtotime($A['closes_at'])) : ''; ?>"></div>
        <div class="col-6"><label class="form-label mb-0">Results shown</label><select name="show_results" class="form-select form-select-sm"><option value="now" <?= $A['show_results'] === 'now' ? 'selected' : ''; ?>>At once</option><option value="after" <?= $A['show_results'] === 'after' ? 'selected' : ''; ?>>After marking is complete</option><option value="never" <?= $A['show_results'] === 'never' ? 'selected' : ''; ?>>Only the final score</option></select></div>
        <div class="col-6 d-flex align-items-end"><label><input type="checkbox" name="shuffle" value="1" <?= (int) $A['shuffle'] ? 'checked' : ''; ?>> mix the questions in each section</label></div></div>
        <button class="btn btn-primary btn-sm mt-2">Save settings</button></fieldset></div></form>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>