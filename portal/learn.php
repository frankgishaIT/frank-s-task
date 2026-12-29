<?php
/**
 * NEW FILE: portal/learn.php — ONLINE COURSES in the Customer Portal (spec 24, batch 63).
 * My courses (progress, continue where I stopped), orders waiting for payment, and the published online courses
 * with their prices, filtered by category or level.
 */
require __DIR__ . '/learn_common.php';
$mineE = mysqli_fetch_all(mysqli_query($conn, "SELECT e.*, p.name pname FROM lc_entitlements e JOIN lc_products p ON p.id = e.product_id WHERE e.customer_id = $cid AND e.learner_id = $LID ORDER BY e.id DESC"), MYSQLI_ASSOC);
$cat = lc3_catalogue($conn);
$have = []; foreach ($cat as $c) { foreach (lc3_active($conn, $cid, $LID) as $e) { if (lc3_covers_course($conn, $e, (int) $c['id']) || (in_array($e['kind'], ['unit', 'lesson', 'activity'], true) && (int) $e['course_id'] === (int) $c['id'])) { $have[(int) $c['id']] = $c; } } }
$pending = $LC_CHILD_MODE ? [] : array_filter($mineE, function ($e) { return $e['status'] === 'pending'; });
$f = (int) ($_GET['cat'] ?? 0); $lv = (int) ($_GET['level'] ?? 0); $qq = trim((string) ($_GET['q'] ?? ''));
$cats = lc2_categories($conn, true);
$levels = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM lc_levels WHERE is_active = 1 ORDER BY sort, id'), MYSQLI_ASSOC);
$list = array_filter($cat, function ($c) use ($conn, $f, $lv, $qq, $cats) {
    if ($qq !== '' && mb_stripos($c['title'] . ' ' . $c['summary'], $qq) === false) { return false; }
    if ($f) { $sub = lc2_category_descendants($cats, $f); if (!mysqli_fetch_row(mysqli_query($conn, 'SELECT 1 FROM lc_course_categories WHERE course_id = ' . (int) $c['id'] . ' AND category_id IN (' . implode(',', $sub) . ')'))) { return false; } }
    if ($lv && !mysqli_fetch_row(mysqli_query($conn, 'SELECT 1 FROM lc_course_levels WHERE course_id = ' . (int) $c['id'] . " AND level_id = $lv"))) { return false; }
    return true;
});
$subs = $LC_CHILD_MODE ? [] : mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_products WHERE is_active = 1 AND course_id IS NULL ORDER BY price'), MYSQLI_ASSOC);
if ($LC_CHILD_MODE) { $list = []; } // a child sees only their own courses
// NEW (batch 72): the learner's journey at a glance — examinations, results, activities to improve, certificates, tutoring
require_once __DIR__ . '/../includes/lc_journey.php';
$rec = $have ? lc9_record($conn, $cid, $LID) : null; $upcoming = [];
if ($have) { try { require_once __DIR__ . '/../includes/lc_exam.php'; lc7_ensure($conn); foreach (lc7_papers_for($conn, $cid, $LID) as $P) { if ($P['why'] === '' && !lc7_attempts($conn, (int) $P['id'], $cid, $LID)) { $upcoming[] = $P; } } } catch (Throwable $e) { } }
portal_header('Online courses', $me);
portal_alerts();
?>
<h1 class="h4 fw-bold mb-2">RM Learning Centre</h1>
<?php lc3p_tabs('learn.php'); lc3p_who(); ?>
<?php if ($LC_CHILD && $LC_CHILD['status'] === 'paused') { ?><div class="alert alert-secondary small">Learning for <?= portal_e($LC_CHILD['first_name']); ?> is paused by the parent / guardian.</div><?php } ?>
<?php if ($LC_CHILD_MODE && !$have) { ?><div class="card mb-3"><div class="card-body small text-muted">No course yet. Ask your parent to choose one for you.</div></div><?php } ?>
<?php if ($pending) { ?><div class="card mb-3" style="border-left:4px solid #E8590C"><div class="card-body small py-2"><b>Waiting for payment</b>
    <?php foreach ($pending as $e) { ?><div class="d-flex flex-wrap justify-content-between gap-2 mt-1"><span><?= portal_e($e['pname']); ?> · <?= lc3_money($e['price']); ?></span><a href="invoice.php?id=<?= (int) $e['sale_id']; ?>" class="btn btn-sm btn-outline-primary py-0">Invoice RM<?= str_pad((string) $e['sale_id'], 6, '0', STR_PAD_LEFT); ?> — how to pay</a></div><?php } ?>
    <div class="text-muted mt-1">Your access opens by itself as soon as the invoice is fully paid.</div></div></div><?php } ?>
<?php if ($rec) { $sess = array_values(array_filter($rec['tutoring'], function ($r) { return in_array($r['status'], ['payment', 'scheduled', 'delivered'], true); })); $done = array_values(array_filter($rec['exams'], function ($a) { return $a['status'] === 'marked'; })); ?>
<div class="row g-2 mb-3 small"><?php
    $box = function ($icon, $title, $body) { echo '<div class="col-md-6 col-xl-3"><div class="card h-100"><div class="card-body py-2"><div class="fw-bold mb-1"><i class="bi bi-' . $icon . '"></i> ' . $title . '</div>' . $body . '</div></div></div>'; };
    $box('pencil-square', 'Examinations', $upcoming ? implode('', array_map(function ($P) { return '<div><a href="learn_exam.php?id=' . (int) $P['id'] . '">' . portal_e($P['title']) . '</a>' . ($P['closes_at'] ? ' <span class="text-muted">· until ' . date('d M', strtotime($P['closes_at'])) . '</span>' : '') . '</div>'; }, array_slice($upcoming, 0, 3))) : '<div class="text-muted">Nothing to sit now.</div>');
    $box('graph-up', 'My results', $done ? implode('', array_map(function ($a) { return '<div>' . portal_e($a['ptitle']) . ': <b>' . rtrim(rtrim(number_format((float) $a['pct'], 1), '0'), '.') . '%</b> ' . ((int) $a['passed'] ? '<span style="color:#0A7A4B">passed</span>' : '<span style="color:#B42318">not passed</span>') . '</div>'; }, array_slice($done, 0, 3))) : '<div class="text-muted">No examination result yet.</div>');
    $box('arrow-repeat', 'To improve', $rec['weak'] ? implode('', array_map(function ($t) use ($conn) { $l = mysqli_fetch_row(mysqli_query($conn, 'SELECT lesson_id FROM lc_activities WHERE id = ' . (int) $t['activity_id'])); return '<div>' . ($l && $l[0] ? '<a href="learn_lesson.php?id=' . (int) $l[0] . '">' . portal_e($t['atitle']) . '</a>' : portal_e($t['atitle'])) . ' <span class="text-muted">· ' . rtrim(rtrim(number_format((float) $t['score'], 1), '0'), '.') . '/' . rtrim(rtrim(number_format((float) $t['max_score'], 1), '0'), '.') . '</span></div>'; }, array_slice($rec['weak'], 0, 3))) : '<div class="text-muted">No activity to redo. Well done!</div>');
    $valid = array_values(array_filter($rec['certificates'], function ($c) { return $c['status'] === 'Valid' && $c['source'] === 'online'; }));
    $box('award', 'Certificates &amp; tutoring', ($valid ? implode('', array_map(function ($c) { return '<div><a href="learn_course.php?id=' . (int) $c['course_id'] . '&amp;cert=' . (int) $c['id'] . '" target="_blank" rel="noopener">' . portal_e($c['number']) . '</a> · ' . portal_e($c['course_title']) . '</div>'; }, array_slice($valid, 0, 2))) : '<div class="text-muted">No certificate yet.</div>')
        . ($sess ? implode('', array_map(function ($r) { return '<div><a href="learn_tutor.php?id=' . (int) $r['id'] . '">Tutoring: ' . portal_e($r['subject']) . '</a>' . ($r['scheduled_at'] ? ' <span class="text-muted">· ' . date('d M H:i', strtotime($r['scheduled_at'])) . '</span>' : '') . '</div>'; }, array_slice($sess, 0, 2))) : ($LC_CHILD_MODE ? '' : '<div><a href="learn_tutor.php">Need help? Ask for a tutor</a></div>'))
        . ($rec['owed'] > 0.5 && !$LC_CHILD_MODE ? '<div class="mt-1" style="color:#8A3305">To pay: ' . lc3_money($rec['owed']) . '</div>' : ''));
?></div><?php } ?>
<?php if ($have) { ?><h2 class="h6 fw-bold"><?= $LC_CHILD && !$LC_CHILD_MODE ? portal_e($LC_CHILD['first_name']) . '\'s online courses' : 'My online courses'; ?></h2><div class="row g-2 mb-3">
    <?php foreach ($have as $c) { $pg = lc3_progress($conn, $cid, (int) $c['id'], $LID); ?><div class="col-md-6 col-xl-4"><div class="card h-100"><div class="card-body py-2 small">
        <div class="fw-bold"><?= portal_e($c['title']); ?></div><div class="text-muted mb-1"><?= $pg['done']; ?> of <?= $pg['lessons']; ?> lessons · <?= $pg['pct']; ?>%<?= $pg['seconds'] ? ' · ' . max(1, (int) round($pg['seconds'] / 60)) . ' min' : ''; ?></div>
        <?= lc3p_bar($pg['pct']); ?>
        <div class="d-flex gap-2 mt-2"><?php if ($pg['resume']) { ?><a href="learn_lesson.php?id=<?= $pg['resume']; ?>" class="btn btn-sm btn-primary py-0"><?= $pg['last'] ? 'Continue' : 'Start'; ?></a><?php } ?><a href="learn_course.php?id=<?= (int) $c['id']; ?>" class="btn btn-sm btn-outline-secondary py-0">Course page</a></div></div></div></div><?php } ?></div><?php } ?>
<?php if (!$LC_CHILD_MODE) { ?><h2 class="h6 fw-bold">Online courses<?= $LC_CHILD ? ' for ' . portal_e($LC_CHILD['first_name']) : ''; ?></h2>
<form class="row g-1 mb-2 small" method="get">
    <div class="col-md-4"><input name="q" value="<?= portal_e($qq); ?>" class="form-control form-control-sm" placeholder="Search a course"></div>
    <div class="col-md-4"><select name="cat" class="form-select form-select-sm"><option value="0">All categories</option><?php foreach ($cats as $k => $x) { ?><option value="<?= $k; ?>" <?= $f === $k ? 'selected' : ''; ?>><?= str_repeat('— ', (int) $x['depth']) . portal_e($x['name']); ?></option><?php } ?></select></div>
    <div class="col-md-3"><select name="level" class="form-select form-select-sm"><option value="0">All levels</option><?php foreach ($levels as $x) { ?><option value="<?= (int) $x['id']; ?>" <?= $lv === (int) $x['id'] ? 'selected' : ''; ?>><?= portal_e($x['name']); ?></option><?php } ?></select></div>
    <div class="col-md-1"><button class="btn btn-sm btn-outline-primary w-100">Find</button></div></form>
<div class="row g-2 mb-3"><?php foreach ($list as $c) { $from = lc3p_from($conn, (int) $c['id']); ?><div class="col-md-6 col-xl-4"><a href="learn_course.php?id=<?= (int) $c['id']; ?>" class="card h-100 text-decoration-none text-reset"><div class="card-body py-2 small">
    <div class="fw-bold"><?= portal_e($c['title']); ?></div><div class="text-muted"><?= portal_e(mb_strimwidth((string) $c['summary'], 0, 110, '…')); ?></div>
    <div class="mt-1"><?= $c['difficulty'] ? '<span class="badge bg-light text-dark border">' . portal_e($c['difficulty']) . '</span> ' : ''; ?><?= $c['learning_hours'] ? '<span class="text-muted">' . (float) $c['learning_hours'] . ' h</span> ' : ''; ?>
    <?php if (isset($have[(int) $c['id']])) { ?><span class="badge bg-success">You have access</span><?php } elseif ($from) { ?><b><?= (float) $from['p'] > 0 ? 'from ' . lc3_money($from['p']) : 'Free'; ?></b><?php } else { ?><span class="text-muted">Not on sale yet</span><?php } ?></div></div></a></div><?php } ?>
    <?php if (!$list) { ?><div class="col-12 small text-muted">No online course matches.</div><?php } ?></div><?php } ?>
<?php if ($subs) { ?><h2 class="h6 fw-bold">Subscriptions and subject packages</h2><div class="row g-2 mb-3"><?php foreach ($subs as $p) { $has = lc3_has($conn, $cid, $p, $LID); ?><div class="col-md-6"><div class="card h-100"><div class="card-body py-2 small">
    <div class="d-flex justify-content-between gap-2"><b><?= portal_e($p['name']); ?></b><b><?= (float) $p['price'] > 0 ? lc3_money($p['price']) : 'Free'; ?></b></div>
    <ul class="mb-1 ps-3"><?php foreach (lc3_includes($conn, $p) as $l) { ?><li><?= portal_e($l); ?></li><?php } ?></ul>
    <?php foreach (['refund_terms' => 'Refund', 'renewal_terms' => 'Renewal', 'restrictions' => 'Conditions'] as $k => $l) { if ($p[$k]) { ?><div class="text-muted"><?= $l; ?>: <?= portal_e($p[$k]); ?></div><?php } } ?>
    <?php if ($has) { ?><span class="badge bg-success mt-1">You have access</span><?php } else { ?><form method="post" action="learn_course.php" class="mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="buy"><input type="hidden" name="product_id" value="<?= (int) $p['id']; ?>"><?= lc3p_adult_box(); ?><button class="btn btn-sm btn-primary py-0"><?= (float) $p['price'] > 0 ? 'Get it — invoice' : 'Get it free'; ?></button></form><?php } ?></div></div></div><?php } ?></div><?php } ?>
<?php portal_footer();