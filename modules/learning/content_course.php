<?php
/**
 * NEW FILE: modules/learning/content_course.php — ONE ONLINE COURSE (spec 24, batch 62):
 *   classification (primary + secondary categories, levels, target groups, difficulty, prerequisites, duration,
 *   outcomes, delivery and assessment methods, curriculum alignment, certificate and competency outcomes),
 *   its units (the course modules) and their lessons, the people who develop / review / teach it (shown to learners;
 *   qualifications and affiliations only once verified), and the approval workflow of the course outline.
 */
require __DIR__ . '/content_common.php';
lcs_require($conn, 'content');
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$c = $id ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_courses WHERE id = $id")) : null;
if (!$c) { lcs_go('content.php', 'error', 'Course not found.'); }
$self = 'content_course.php?id=' . $id;
lc2_handle_move($conn, $self, $LC2_ME, $lc2perm, $LC2_ADMIN);
$editable = in_array($c['content_status'], LC2_EDITABLE, true);
$t = function (string $k, int $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go($self, 'error', 'The form expired. Please try again.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = lc2_now();
    if (in_array($do, ['save_class', 'add_unit', 'edit_unit'], true) && !$editable) { lcs_go($self, 'error', 'The outline is ' . $c['content_status'] . ': reopen it (or start a new version) to change it.'); }
    if ($do === 'save_class') {
        $title = $t('title', 160); if (mb_strlen($title) < 3) { lcs_go($self, 'error', 'Give the course a title.'); }
        require_once __DIR__ . '/../../includes/rich_content.php';
        $desc = rc_clean((string) ($_POST['description'] ?? ''));
        $diff = in_array($_POST['difficulty'] ?? '', LC2_DIFFICULTY, true) ? $_POST['difficulty'] : null;
        $del = implode(', ', array_intersect(LC2_DELIVERY, (array) ($_POST['delivery'] ?? []))); $ass = implode(', ', array_intersect(LC2_ASSESS, (array) ($_POST['assess'] ?? [])));
        $cur = (int) ($_POST['curriculum_id'] ?? 0) ?: null; $node = (int) ($_POST['curriculum_node_id'] ?? 0) ?: null;
        if ($node && (!$cur || !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_curriculum_nodes WHERE id = $node AND curriculum_id = $cur")))) { $node = null; }
        $hours = ($_POST['learning_hours'] ?? '') === '' ? null : max(0, (float) $_POST['learning_hours']);
        $sum = $t('summary', 300); $out = $t('outcomes', 4000); $obj = $t('objectives', 4000); $pre = $t('prerequisites', 2000); $comp = $t('competency_outcomes', 2000); $cert = $t('certificate_type', 120);
        $s = mysqli_prepare($conn, 'UPDATE lc_courses SET title = ?, summary = ?, description = ?, objectives = ?, outcomes = ?, prerequisites = ?, difficulty = ?, delivery_methods = ?, assessment_methods = ?, competency_outcomes = ?, curriculum_id = ?, curriculum_node_id = ?, learning_hours = ?, certificate_type = ?, is_online = 1, updated_at = ? WHERE id = ?');
        mysqli_stmt_bind_param($s, 'ssssssssssiidssi', $title, $sum, $desc, $obj, $out, $pre, $diff, $del, $ass, $comp, $cur, $node, $hours, $cert, $now, $id); mysqli_stmt_execute($s);
        lc2_course_class_save($conn, $id, (int) ($_POST['primary'] ?? 0), (array) ($_POST['secondary'] ?? []), (array) ($_POST['levels'] ?? []), (array) ($_POST['audiences'] ?? []));
        lc2_review_log($conn, 'course', $id, $c['content_status'], $c['content_status'], 'Outline and classification edited', $LC2_ME, (int) $c['content_version']);
        lcs_go($self, 'success', 'Saved.');
    }
    if ($do === 'add_unit' || $do === 'edit_unit') {
        $name = $t('name', 160); if (mb_strlen($name) < 2) { lcs_go($self, 'error', 'Give the unit a name.'); }
        $code = $t('code', 30) ?: ('U' . ((int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_modules WHERE course_id = $id"))[0] + 1));
        $hrs = ($_POST['hours'] ?? '') === '' ? null : max(0, (float) $_POST['hours']); $node = (int) ($_POST['curriculum_node_id'] ?? 0) ?: null; $desc = $t('description', 2000); $sort = (int) ($_POST['sort'] ?? 0);
        if ($do === 'add_unit') {
            $s = mysqli_prepare($conn, "INSERT INTO lc_modules (course_id, code, name, description, hours, curriculum_node_id, sort, status, content_status) VALUES (?, ?, ?, ?, ?, ?, ?, 'Planned', 'Draft')");
            mysqli_stmt_bind_param($s, 'isssdii', $id, $code, $name, $desc, $hrs, $node, $sort); mysqli_stmt_execute($s);
            lc2_review_log($conn, 'course', $id, $c['content_status'], $c['content_status'], 'Unit added: ' . $name, $LC2_ME, (int) $c['content_version']);
        } else {
            $mid = (int) ($_POST['module_id'] ?? 0);
            $s = mysqli_prepare($conn, 'UPDATE lc_modules SET code = ?, name = ?, description = ?, hours = ?, curriculum_node_id = ?, sort = ? WHERE id = ? AND course_id = ?');
            mysqli_stmt_bind_param($s, 'sssdiiii', $code, $name, $desc, $hrs, $node, $sort, $mid, $id); mysqli_stmt_execute($s);
        }
        lcs_go($self, 'success', 'Unit saved.');
    }
    if ($do === 'add_lesson') {
        $mid = (int) ($_POST['module_id'] ?? 0); $title = $t('title', 200);
        if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_modules WHERE id = $mid AND course_id = $id"))) { lcs_go($self, 'error', 'Choose the unit.'); }
        if (mb_strlen($title) < 3) { lcs_go($self, 'error', 'Give the lesson a title.'); }
        $sort = 1 + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(MAX(sort), 0) FROM lc_lessons WHERE module_id = $mid"))[0];
        $s = mysqli_prepare($conn, "INSERT INTO lc_lessons (course_id, module_id, title, sort, status, author_id, created_at, updated_at) VALUES (?, ?, ?, ?, 'Draft', ?, ?, ?)");
        mysqli_stmt_bind_param($s, 'iisiiss', $id, $mid, $title, $sort, $LC2_ME, $now, $now); mysqli_stmt_execute($s); $lid = (int) mysqli_insert_id($conn);
        lc2_review_log($conn, 'lesson', $lid, null, 'Draft', 'Lesson created', $LC2_ME, 0); lc2_unit_refresh($conn, $mid);
        lcs_go('lesson.php?id=' . $lid, 'success', 'Lesson created. Add its content.');
    }
    if ($do === 'add_person') {
        $role = isset(LC2_ROLES[$_POST['role'] ?? '']) ? $_POST['role'] : ''; $uid = (int) ($_POST['user_id'] ?? 0) ?: null; $name = $t('name', 150);
        if ($uid && $name === '') { $name = (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT names FROM users WHERE id = $uid"))[0] ?? ''); }
        if (!$role || $name === '') { lcs_go($self, 'error', 'Choose the role and the person.'); }
        $q = $t('qualification', 250); $b = $t('background', 250); $a = $t('affiliation', 200); $x = $t('experience', 400);
        $s = mysqli_prepare($conn, 'INSERT INTO lc_course_people (course_id, role, user_id, name, qualification, background, affiliation, experience, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'isissssss', $id, $role, $uid, $name, $q, $b, $a, $x, $now); mysqli_stmt_execute($s);
        lcs_go($self, 'success', 'Added. Qualifications and affiliation are shown to learners only after they are verified.');
    }
    if ($do === 'verify_person' || $do === 'unverify_person' || $do === 'del_person') {
        $pid = (int) ($_POST['person_id'] ?? 0);
        if ($do === 'del_person') { mysqli_query($conn, "DELETE FROM lc_course_people WHERE id = $pid AND course_id = $id"); lcs_go($self, 'success', 'Removed.'); }
        if (!lcs_can($conn, 'review') && !lcs_can($conn, 'courses')) { lcs_go($self, 'error', 'Only reviewers or course managers verify qualifications.'); }
        $note = $t('verify_note', 300);
        if ($do === 'verify_person') { if (mb_strlen($note) < 3) { lcs_go($self, 'error', 'Say how it was verified (document seen, call to the institution …).'); } $s = mysqli_prepare($conn, 'UPDATE lc_course_people SET verified_by = ?, verified_at = ?, verify_note = ? WHERE id = ? AND course_id = ?'); mysqli_stmt_bind_param($s, 'issii', $LC2_ME, $now, $note, $pid, $id); }
        else { $s = mysqli_prepare($conn, 'UPDATE lc_course_people SET verified_by = NULL, verified_at = NULL, verify_note = NULL WHERE id = ? AND course_id = ?'); mysqli_stmt_bind_param($s, 'ii', $pid, $id); }
        mysqli_stmt_execute($s);
        try { lc_audit($conn, $do, 'course_person', $pid, $note); } catch (Throwable $e) { }
        lcs_go($self, 'success', $do === 'verify_person' ? 'Marked as verified.' : 'Verification removed.');
    }
}
$cl = lc2_course_class($conn, $id);
$cats = lc2_categories($conn, true); $levels = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_levels WHERE is_active = 1 ORDER BY sort'), MYSQLI_ASSOC); $auds = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_audiences WHERE is_active = 1 ORDER BY sort'), MYSQLI_ASSOC);
$curricula = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_curricula WHERE is_active = 1 ORDER BY country, name'), MYSQLI_ASSOC);
$nodes = $c['curriculum_id'] ? lc2_nodes($conn, (int) $c['curriculum_id']) : [];
$units = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_modules WHERE course_id = $id ORDER BY sort, id"), MYSQLI_ASSOC);
$lessons = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT l.*, (SELECT COUNT(*) FROM lc_activities a WHERE a.lesson_id = l.id AND a.status IN ('Approved', 'Published')) acts FROM lc_lessons l WHERE l.course_id = $id ORDER BY l.sort, l.id"), MYSQLI_ASSOC) as $l) { $lessons[(int) $l['module_id']][] = $l; }
$people = lc2_people($conn, $id);
$users = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names FROM users WHERE is_active = 1 ORDER BY names'), MYSQLI_ASSOC), 'names', 'id');
$hist = lc2_history($conn, 'course', $id);
$curRow = $c['curriculum_id'] ? lc2_curriculum($conn, (int) $c['curriculum_id']) : null;
$dis = $editable ? '' : 'disabled';
$chk = function (string $list, string $v) { return in_array($v, array_map('trim', explode(',', $list)), true) ? 'checked' : ''; };
require_once __DIR__ . '/../../includes/rich_content.php';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'content.php');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
    <div><h4 class="mb-0"><?= lc2_e($c['title']); ?> <?= lc2_badge((string) $c['content_status']); ?></h4><div class="small text-muted"><?= lc2_e($c['code']); ?> · outline v<?= (int) $c['content_version']; ?><?= $c['content_published_at'] ? ' · first published ' . date('d M Y', strtotime($c['content_published_at'])) : ' · not yet visible to learners'; ?><?= $curRow ? ' · ' . lc2_e(lc2_curriculum_claim($curRow)) : ''; ?></div></div>
    <div class="d-flex gap-1"><?php if (lcs_can($conn, 'courses')) { ?><a href="course_edit.php?id=<?= $id; ?>" class="btn btn-outline-secondary btn-sm">Website page, fees, intakes</a><?php } ?><?php if (lcs_can($conn, 'courses') || lcs_can($conn, 'finance')) { ?><a href="products.php?course=<?= $id; ?>" class="btn btn-outline-primary btn-sm">Prices &amp; access</a><?php } /* NEW (batch 63) */ ?><a href="content.php" class="btn btn-outline-secondary btn-sm">All courses</a></div>
</div>
<div class="card border-0 shadow-sm mb-3"><div class="card-body py-2"><?= lc2_moves_form('course', $id, (string) $c['content_status'], $lc2perm, $self) ?: '<span class="small text-muted">No step available for you at this stage.</span>'; ?></div></div>
<div class="row g-3">
<div class="col-xl-7">
<form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="save_class"><input type="hidden" name="id" value="<?= $id; ?>">
    <h6 class="mb-2">Outline and classification<?= $editable ? '' : ' <span class="text-muted fw-normal">— locked while ' . lc2_e($c['content_status']) . '</span>'; ?></h6>
    <div class="row g-2">
        <div class="col-md-8"><label class="form-label mb-0">Title</label><input name="title" class="form-control form-control-sm" maxlength="160" value="<?= lc2_e($c['title']); ?>" <?= $dis; ?>></div>
        <div class="col-md-4"><label class="form-label mb-0">Difficulty</label><select name="difficulty" class="form-select form-select-sm" <?= $dis; ?>><option value="">—</option><?php foreach (LC2_DIFFICULTY as $d) { ?><option <?= $c['difficulty'] === $d ? 'selected' : ''; ?>><?= $d; ?></option><?php } ?></select></div>
        <div class="col-12"><label class="form-label mb-0">Summary (one line)</label><input name="summary" class="form-control form-control-sm" maxlength="300" value="<?= lc2_e($c['summary']); ?>" <?= $dis; ?>></div>
        <div class="col-md-6"><label class="form-label mb-0">Primary category *</label><select name="primary" class="form-select form-select-sm" <?= $dis; ?>><option value="">Choose…</option><?php foreach ($cats as $k => $x) { ?><option value="<?= $k; ?>" <?= $cl['primary'] === $k ? 'selected' : ''; ?>><?= str_repeat('— ', (int) $x['depth']) . lc2_e($x['name']); ?></option><?php } ?></select></div>
        <div class="col-md-6"><label class="form-label mb-0">Other categories (Ctrl/Cmd + click)</label><select name="secondary[]" multiple size="4" class="form-select form-select-sm" <?= $dis; ?>><?php foreach ($cats as $k => $x) { ?><option value="<?= $k; ?>" <?= in_array($k, $cl['secondary'], true) ? 'selected' : ''; ?>><?= str_repeat('— ', (int) $x['depth']) . lc2_e($x['name']); ?></option><?php } ?></select></div>
        <div class="col-md-6"><label class="form-label mb-0">Levels *</label><div class="border rounded p-1" style="max-height:130px;overflow:auto"><?php foreach ($levels as $l) { ?><label class="d-block"><input type="checkbox" name="levels[]" value="<?= (int) $l['id']; ?>" <?= in_array((int) $l['id'], $cl['levels'], true) ? 'checked' : ''; ?> <?= $dis; ?>> <?= lc2_e($l['name']); ?></label><?php } ?></div></div>
        <div class="col-md-6"><label class="form-label mb-0">Target learners</label><div class="border rounded p-1" style="max-height:130px;overflow:auto"><?php foreach ($auds as $a) { ?><label class="d-block"><input type="checkbox" name="audiences[]" value="<?= (int) $a['id']; ?>" <?= in_array((int) $a['id'], $cl['audiences'], true) ? 'checked' : ''; ?> <?= $dis; ?>> <?= lc2_e($a['name']); ?></label><?php } ?></div></div>
        <div class="col-12"><label class="form-label mb-0">Description</label><?= $editable ? rc_editor('description', (string) $c['description'], 110) : '<div class="border rounded p-2">' . rc_render((string) $c['description']) . '</div>'; ?></div>
        <div class="col-md-6"><label class="form-label mb-0">Learning outcomes * (one per line)</label><textarea name="outcomes" rows="4" class="form-control form-control-sm" <?= $dis; ?>><?= lc2_e($c['outcomes']); ?></textarea></div>
        <div class="col-md-6"><label class="form-label mb-0">Objectives</label><textarea name="objectives" rows="4" class="form-control form-control-sm" <?= $dis; ?>><?= lc2_e($c['objectives']); ?></textarea></div>
        <div class="col-md-6"><label class="form-label mb-0">Prerequisites</label><textarea name="prerequisites" rows="2" class="form-control form-control-sm" <?= $dis; ?>><?= lc2_e($c['prerequisites']); ?></textarea></div>
        <div class="col-md-6"><label class="form-label mb-0">Competency outcomes (what the learner can do)</label><textarea name="competency_outcomes" rows="2" class="form-control form-control-sm" <?= $dis; ?>><?= lc2_e($c['competency_outcomes']); ?></textarea></div>
        <div class="col-md-6"><label class="form-label mb-0">Delivery</label><div><?php foreach (LC2_DELIVERY as $d) { ?><label class="me-2"><input type="checkbox" name="delivery[]" value="<?= lc2_e($d); ?>" <?= $chk((string) $c['delivery_methods'], $d); ?> <?= $dis; ?>> <?= lc2_e($d); ?></label><?php } ?></div></div>
        <div class="col-md-6"><label class="form-label mb-0">Assessment</label><div><?php foreach (LC2_ASSESS as $d) { ?><label class="me-2"><input type="checkbox" name="assess[]" value="<?= lc2_e($d); ?>" <?= $chk((string) $c['assessment_methods'], $d); ?> <?= $dis; ?>> <?= lc2_e($d); ?></label><?php } ?></div></div>
        <div class="col-6 col-md-3"><label class="form-label mb-0">Learning hours</label><input type="number" step="0.5" min="0" name="learning_hours" class="form-control form-control-sm" value="<?= lc2_e($c['learning_hours']); ?>" <?= $dis; ?>></div>
        <div class="col-6 col-md-3"><label class="form-label mb-0">Certificate</label><input name="certificate_type" class="form-control form-control-sm" maxlength="120" value="<?= lc2_e($c['certificate_type']); ?>" placeholder="e.g. Certificate of competence" <?= $dis; ?>></div>
        <div class="col-md-3"><label class="form-label mb-0">Curriculum</label><select name="curriculum_id" class="form-select form-select-sm" <?= $dis; ?>><option value="">Not curriculum-based</option><?php foreach ($curricula as $cu) { ?><option value="<?= (int) $cu['id']; ?>" <?= (int) $c['curriculum_id'] === (int) $cu['id'] ? 'selected' : ''; ?>><?= lc2_e($cu['country'] . ' · ' . $cu['name']); ?></option><?php } ?></select></div>
        <div class="col-md-3"><label class="form-label mb-0">Year / subject in it</label><select name="curriculum_node_id" class="form-select form-select-sm" <?= $dis; ?>><option value="">—</option><?php foreach ($nodes as $k => $n) { if (!in_array($n['kind'], ['level', 'year', 'subject'], true)) { continue; } ?><option value="<?= $k; ?>" <?= (int) $c['curriculum_node_id'] === $k ? 'selected' : ''; ?>><?= lc2_e($n['path']); ?></option><?php } ?></select><?php if (!$nodes && $c['curriculum_id']) { ?><div class="form-text">Add the curriculum's years and subjects first.</div><?php } elseif (!$c['curriculum_id']) { ?><div class="form-text">Choose a curriculum and save to see its years.</div><?php } ?></div>
    </div>
    <?php if ($editable) { ?><button class="btn btn-primary btn-sm mt-2">Save outline</button><?php } ?>
</div></form>
<div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">Units and lessons</h6><div class="text-muted mb-2">A unit is shown to learners only when it has a published lesson and at least one approved practical activity.</div>
    <?php foreach ($units as $u) { $st = lc2_unit_state($conn, (int) $u['id']); ?>
    <div class="border rounded p-2 mb-2">
        <div class="d-flex flex-wrap justify-content-between gap-1"><div><b><?= lc2_e($u['code'] . ' · ' . $u['name']); ?></b> <?= lc2_badge((string) $u['content_status']); ?><?= $u['hours'] ? ' <span class="text-muted">' . (float) $u['hours'] . ' h</span>' : ''; ?><?= $u['curriculum_node_id'] && isset($nodes[(int) $u['curriculum_node_id']]) ? '<div class="text-muted">' . lc2_e($nodes[(int) $u['curriculum_node_id']]['path']) . '</div>' : ''; ?></div>
            <div class="text-muted"><?= $st['published']; ?>/<?= $st['lessons']; ?> lessons published · <?= $st['activities']; ?> approved activit<?= $st['activities'] === 1 ? 'y' : 'ies'; ?><?= $st['why'] ? ' · <span class="text-danger">' . lc2_e($st['why']) . '</span>' : ''; ?></div></div>
        <?php foreach ($lessons[(int) $u['id']] ?? [] as $l) { ?><div class="d-flex justify-content-between border-top py-1"><a href="lesson.php?id=<?= (int) $l['id']; ?>"><?= lc2_e($l['title']); ?></a><span><?= (int) $l['acts'] ? '<span class="text-muted me-1">' . (int) $l['acts'] . ' activity</span>' : ''; ?><?= lc2_badge((string) $l['status']); ?><?= $l['published_json'] && $l['status'] !== 'Published' ? ' <span class="badge bg-light text-dark border">published version live</span>' : ''; ?></span></div><?php } ?>
        <form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="add_lesson"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="module_id" value="<?= (int) $u['id']; ?>"><input name="title" class="form-control form-control-sm" placeholder="New lesson title" required><button class="btn btn-outline-primary btn-sm text-nowrap">+ Lesson</button></form>
        <?php if ($editable) { ?><details class="mt-1"><summary class="text-muted">Edit unit</summary><form method="post" class="row g-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="edit_unit"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="module_id" value="<?= (int) $u['id']; ?>">
            <div class="col-3"><input name="code" class="form-control form-control-sm" value="<?= lc2_e($u['code']); ?>"></div><div class="col-9"><input name="name" class="form-control form-control-sm" value="<?= lc2_e($u['name']); ?>"></div>
            <div class="col-12"><textarea name="description" rows="2" class="form-control form-control-sm" placeholder="Description"><?= lc2_e($u['description']); ?></textarea></div>
            <div class="col-3"><input type="number" step="0.5" name="hours" class="form-control form-control-sm" value="<?= lc2_e($u['hours']); ?>" placeholder="Hours"></div><div class="col-2"><input type="number" name="sort" class="form-control form-control-sm" value="<?= (int) $u['sort']; ?>" title="Order"></div>
            <div class="col-5"><select name="curriculum_node_id" class="form-select form-select-sm"><option value="">Curriculum unit / term</option><?php foreach ($nodes as $k => $n) { ?><option value="<?= $k; ?>" <?= (int) $u['curriculum_node_id'] === $k ? 'selected' : ''; ?>><?= lc2_e($n['path']); ?></option><?php } ?></select></div><div class="col-2"><button class="btn btn-outline-primary btn-sm w-100">Save</button></div></form></details><?php } ?>
    </div>
    <?php } if (!$units) { ?><div class="text-muted mb-2">No unit yet.</div><?php } ?>
    <?php if ($editable) { ?><form method="post" class="row g-1 border-top pt-2"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="add_unit"><input type="hidden" name="id" value="<?= $id; ?>">
        <div class="col-3"><input name="code" class="form-control form-control-sm" placeholder="Code (U1)"></div><div class="col-6"><input name="name" class="form-control form-control-sm" placeholder="New unit, e.g. Formulas and functions" required></div>
        <div class="col-3"><button class="btn btn-primary btn-sm w-100">+ Unit</button></div></form><?php } ?>
</div></div>
</div>
<div class="col-xl-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">People shown to learners</h6><div class="text-muted mb-2">Who developed, reviewed and teaches this course. A qualification or an affiliation is shown only after it is verified.</div>
        <?php foreach ($people as $p) { ?><div class="border-bottom py-1"><div class="d-flex justify-content-between gap-1"><span><b><?= lc2_e(LC2_ROLES[$p['role']] ?? $p['role']); ?>:</b> <?= lc2_e($p['name']); ?></span><?= $p['verified_at'] ? '<span class="badge bg-success">verified</span>' : '<span class="badge bg-secondary">not verified</span>'; ?></div>
            <div class="text-muted"><?= lc2_e(implode(' · ', array_filter([$p['qualification'], $p['background'], $p['affiliation'], $p['experience']]))); ?><?= $p['verified_at'] ? '<br>Verified ' . date('d M Y', strtotime($p['verified_at'])) . ' by ' . lc2_e($p['verifier']) . ': ' . lc2_e($p['verify_note']) : ''; ?></div>
            <div class="text-muted">Learners see: <i><?= lc2_e(lc2_person_line($p)); ?></i></div>
            <form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="person_id" value="<?= (int) $p['id']; ?>">
                <?php if (!$p['verified_at'] && (lcs_can($conn, 'review') || lcs_can($conn, 'courses'))) { ?><input name="verify_note" class="form-control form-control-sm" placeholder="How it was verified"><button name="do" value="verify_person" class="btn btn-outline-success btn-sm py-0">Verify</button><?php } elseif ($p['verified_at'] && (lcs_can($conn, 'review') || lcs_can($conn, 'courses'))) { ?><button name="do" value="unverify_person" class="btn btn-link btn-sm p-0">Remove verification</button><?php } ?>
                <button name="do" value="del_person" class="btn btn-link btn-sm p-0 text-danger ms-auto" onclick="return confirm('Remove this person from the course?')">Remove</button></form></div><?php } ?>
        <?php if (!$people) { ?><div class="text-muted">Nobody yet.</div><?php } ?>
        <form method="post" class="row g-1 mt-2"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="add_person"><input type="hidden" name="id" value="<?= $id; ?>">
            <div class="col-5"><select name="role" class="form-select form-select-sm"><?php foreach (LC2_ROLES as $k => $l) { ?><option value="<?= $k; ?>"><?= $l; ?></option><?php } ?></select></div>
            <div class="col-7"><select name="user_id" class="form-select form-select-sm"><option value="">Outside person (type the name)</option><?php foreach ($users as $k => $n) { ?><option value="<?= (int) $k; ?>"><?= lc2_e($n); ?></option><?php } ?></select></div>
            <div class="col-12"><input name="name" class="form-control form-control-sm" maxlength="150" placeholder="Name (for an outside person)"></div>
            <div class="col-6"><input name="qualification" class="form-control form-control-sm" maxlength="250" placeholder="Qualification (e.g. BSc Accounting)"></div><div class="col-6"><input name="background" class="form-control form-control-sm" maxlength="250" placeholder="Professional background"></div>
            <div class="col-6"><input name="affiliation" class="form-control form-control-sm" maxlength="200" placeholder="Institution / organisation"></div><div class="col-6"><input name="experience" class="form-control form-control-sm" maxlength="400" placeholder="Relevant experience"></div>
            <div class="col-12"><button class="btn btn-outline-primary btn-sm">Add</button></div></form>
    </div></div>
    <div class="card border-0 shadow-sm"><div class="card-body"><h6 class="mb-1">Outline history</h6><div style="max-height:360px;overflow:auto"><?= lc2_history_html($hist); ?></div></div></div>
</div>
</div>
<?= rc_editor_assets(); ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>