<?php
/**
 * NEW FILE: modules/learning/content.php — ONLINE CONTENT: every course with its online outline, units, lessons and
 * activities and their approval state; the REVIEW QUEUE (what waits for academic review, quality review or
 * publication); a new online course can be started here by anyone allowed to create content.
 */
require __DIR__ . '/content_common.php';
lcs_require($conn, 'content');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'new_course') {
    if (!lcs_csrf_ok()) { lcs_go('content.php', 'error', 'The form expired.'); }
    $code = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string) ($_POST['code'] ?? ''))); $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 160);
    if (strlen($code) < 2 || mb_strlen($title) < 3) { lcs_go('content.php', 'error', 'Give the course a code (letters and numbers) and a title.'); }
    $s = mysqli_prepare($conn, 'SELECT 1 FROM lc_courses WHERE code = ?'); mysqli_stmt_bind_param($s, 's', $code); mysqli_stmt_execute($s);
    if (mysqli_fetch_row(mysqli_stmt_get_result($s))) { lcs_go('content.php', 'error', 'This course code is already used.'); }
    $now = lc2_now();
    $s = mysqli_prepare($conn, "INSERT INTO lc_courses (code, title, status, created_by, created_at, is_online, content_status, content_author_id) VALUES (?, ?, 'Draft', ?, ?, 1, 'Draft', ?)");
    mysqli_stmt_bind_param($s, 'ssisi', $code, $title, $LC2_ME, $now, $LC2_ME); mysqli_stmt_execute($s); $cid = (int) mysqli_insert_id($conn);
    lc2_review_log($conn, 'course', $cid, null, 'Draft', 'Online course started', $LC2_ME, 0);
    lcs_go('content_course.php?id=' . $cid, 'success', 'Course created. Classify it, then add its units and lessons.');
}
$courses = mysqli_fetch_all(mysqli_query($conn, "SELECT c.id, c.code, c.title, c.status, c.content_status, c.is_online,
    (SELECT COUNT(*) FROM lc_modules m WHERE m.course_id = c.id) units, (SELECT COUNT(*) FROM lc_modules m WHERE m.course_id = c.id AND m.content_status = 'Published') units_live,
    (SELECT COUNT(*) FROM lc_lessons l WHERE l.course_id = c.id AND l.status <> 'Archived') lessons, (SELECT COUNT(*) FROM lc_lessons l WHERE l.course_id = c.id AND l.published_json IS NOT NULL) lessons_live,
    (SELECT COUNT(*) FROM lc_activities a WHERE a.course_id = c.id AND a.status IN ('Approved', 'Published')) acts
    FROM lc_courses c ORDER BY c.is_online DESC, c.title"), MYSQLI_ASSOC);
$waiting = "('Submitted', 'Academic Review', 'Quality Review', 'Approved')";
$queue = array_merge(
    mysqli_fetch_all(mysqli_query($conn, "SELECT 'course' t, c.id, c.title, c.content_status st, c.id course_id, c.title course FROM lc_courses c WHERE c.content_status IN $waiting"), MYSQLI_ASSOC),
    mysqli_fetch_all(mysqli_query($conn, "SELECT 'lesson' t, l.id, l.title, l.status st, c.id course_id, c.title course FROM lc_lessons l JOIN lc_courses c ON c.id = l.course_id WHERE l.status IN $waiting"), MYSQLI_ASSOC),
    mysqli_fetch_all(mysqli_query($conn, "SELECT 'activity' t, a.id, a.title, a.status st, c.id course_id, c.title course FROM lc_activities a JOIN lc_courses c ON c.id = a.course_id WHERE a.status IN $waiting"), MYSQLI_ASSOC));
$link = function (array $q): string { return $q['t'] === 'course' ? 'content_course.php?id=' . (int) $q['id'] : ($q['t'] === 'lesson' ? 'lesson.php?id=' . (int) $q['id'] : 'lesson.php?activity=' . (int) $q['id']); };
$mine = function (array $q) use ($conn, $LC2_ME): bool { return lc2_submitter($conn, $q['t'], (int) $q['id']) === $LC2_ME; };
$f = (string) ($_GET['show'] ?? 'online');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'content.php');
?>
<div class="row g-3">
<div class="col-xl-8">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><div class="btn-group btn-group-sm"><a href="?show=online" class="btn btn-outline-secondary <?= $f === 'online' ? 'active' : ''; ?>">Online courses</a><a href="?show=all" class="btn btn-outline-secondary <?= $f === 'all' ? 'active' : ''; ?>">All courses</a></div></div>
    <div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-hover small mb-0 align-middle">
        <thead><tr><th class="ps-3">Course</th><th>Outline</th><th class="text-center">Units live</th><th class="text-center">Lessons live</th><th class="text-center">Approved activities</th><th></th></tr></thead><tbody>
        <?php $n = 0; foreach ($courses as $c) { if ($f === 'online' && !(int) $c['is_online'] && !(int) $c['lessons']) { continue; } $n++; ?>
        <tr><td class="ps-3"><a href="content_course.php?id=<?= (int) $c['id']; ?>" class="fw-semibold"><?= lc2_e($c['title']); ?></a><div class="text-muted"><?= lc2_e($c['code']); ?> · website: <?= lc2_e($c['status']); ?></div></td>
            <td><?= lc2_badge((string) $c['content_status']); ?></td><td class="text-center"><?= (int) $c['units_live']; ?> / <?= (int) $c['units']; ?></td><td class="text-center"><?= (int) $c['lessons_live']; ?> / <?= (int) $c['lessons']; ?></td><td class="text-center"><?= (int) $c['acts']; ?></td>
            <td class="text-end pe-3"><a href="content_course.php?id=<?= (int) $c['id']; ?>" class="btn btn-outline-primary btn-sm py-0">Open</a></td></tr>
        <?php } if (!$n) { ?><tr><td colspan="6" class="text-center text-muted py-4">No online course yet. Start one on the right, or open an existing course with “All courses”.</td></tr><?php } ?>
        </tbody></table></div></div></div>
</div>
<div class="col-xl-4">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">Review queue</h6><div class="text-muted mb-2">Waiting for academic review, quality review or publication.</div>
        <?php foreach ($queue as $q) { ?><div class="border-bottom py-1 d-flex justify-content-between gap-2"><span><a href="<?= $link($q); ?>" class="fw-semibold"><?= lc2_e($q['title']); ?></a><div class="text-muted"><?= lc2_e(ucfirst($q['t'])); ?> · <?= lc2_e($q['course']); ?><?= $mine($q) ? ' · submitted by you' : ''; ?></div></span><?= lc2_badge($q['st']); ?></div><?php } ?>
        <?php if (!$queue) { ?><div class="text-muted">Nothing is waiting.</div><?php } ?></div></div>
    <form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="new_course">
        <h6 class="mb-1">Start a new online course</h6>
        <div class="row g-1"><div class="col-4"><input name="code" class="form-control form-control-sm" maxlength="20" placeholder="Code" required></div><div class="col-8"><input name="title" class="form-control form-control-sm" maxlength="160" placeholder="Title, e.g. Microsoft Excel for Business" required></div></div>
        <button class="btn btn-primary btn-sm mt-2">Create</button><div class="text-muted mt-1">The course stays in Draft (not visible to learners) until it is reviewed and published.</div></div></form>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>