<?php
/**
 * NEW FILE: portal/learn_progress.php — MY PROGRESS (learner analytics, spec 24 §14.1, batch 73).
 * For the account holder or the child being followed (also in child mode): progress and learning time per course,
 * activity performance by kind (strengths and weaknesses), attempts and improvement, examinations, certificates and
 * the competencies of finished courses. Only this learner's own records are read.
 */
require __DIR__ . '/learn_common.php';
require_once __DIR__ . '/../includes/lc_journey.php';
require_once __DIR__ . '/../includes/lc_engine.php';
$rec = lc9_record($conn, $cid, $LID);
$pc = function ($v) { return rtrim(rtrim(number_format((float) $v, 1), '0'), '.') . '%'; };
$hm = function (int $s) { return $s >= 3600 ? floor($s / 3600) . ' h ' . str_pad((string) floor(($s % 3600) / 60), 2, '0', STR_PAD_LEFT) : max($s ? 1 : 0, (int) round($s / 60)) . ' min'; };
$days = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT day, seconds FROM lc_learn_days WHERE customer_id = $cid AND learner_id = $LID AND day >= '" . date('Y-m-d', strtotime('-13 days')) . "'"), MYSQLI_ASSOC) as $d) { $days[$d['day']] = (int) $d['seconds']; }
$total = 0; foreach ($rec['courses'] as $c) { $total += (int) $c['pg']['seconds']; }
// activity performance: by kind, and first → best per activity
$marked = array_reverse(array_values(array_filter($rec['attempts'], function ($t) { return $t['status'] === 'marked' && (float) $t['max_score'] > 0; })));
$kinds = []; $per = [];
foreach ($marked as $t) {
    $p = 100 * (float) $t['score'] / (float) $t['max_score']; $ty = (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT type FROM lc_activities WHERE id = ' . (int) $t['activity_id']))[0] ?? '');
    $kinds[$ty][] = $p; $per[(int) $t['activity_id']]['title'] = $t['atitle']; $per[(int) $t['activity_id']]['s'][] = $p;
}
$improve = array_filter($per, function ($a) { return count($a['s']) >= 2; });
$passedActs = count(array_filter($rec['attempts'], function ($t) { return (int) $t['passed'] === 1; }));
$exams = array_values(array_filter($rec['exams'], function ($a) { return $a['status'] === 'marked'; }));
$certs = array_values(array_filter($rec['certificates'], function ($c) { return $c['status'] === 'Valid'; }));
$comp = [];
foreach ($rec['courses'] as $id => $c) { if ($c['pg']['lessons'] && $c['pg']['done'] >= $c['pg']['lessons']) { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT competency_outcomes FROM lc_courses WHERE id = $id")); foreach (array_filter(array_map('trim', preg_split('/\r?\n/', (string) ($r[0] ?? '')))) as $x) { $comp[] = [$x, $c['title']]; } } }
$skills = []; foreach ($certs as $c) { foreach (lc9_skills($conn, (int) $c['course_id']) as $s) { $skills[$s['name']] = $c['course_title']; } }
portal_header('My progress', $me); portal_alerts(); lc3p_tabs('learn_progress.php'); lc3p_who(); ?>
<h1 class="h5 fw-bold mb-2">My progress<?= $LC_CHILD ? ' — ' . portal_e($LC_CHILD['first_name']) : ''; ?></h1>
<div class="row g-2 mb-3 small"><?php foreach ([['Courses', count($rec['courses'])], ['Lessons done', array_sum(array_map(function ($c) { return $c['pg']['done']; }, $rec['courses']))], ['Learning time', $hm($total)], ['Activities passed', $passedActs], ['Examinations passed', count(array_filter($exams, function ($a) { return (int) $a['passed']; })) . ' / ' . count($exams)], ['Certificates', count($certs)]] as [$l, $v]) { ?>
    <div class="col-6 col-md-4 col-xl-2"><div class="card h-100"><div class="card-body py-2"><div class="text-muted"><?= $l; ?></div><div class="fw-bold fs-6"><?= portal_e($v); ?></div></div></div></div><?php } ?></div>
<div class="card mb-3"><div class="card-body small"><b>Last 14 days</b><div class="d-flex align-items-end gap-1 mt-2" style="height:90px" role="img" aria-label="Minutes studied per day">
    <?php $mx = max(60, max($days ?: [0])); for ($i = 13; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $s = $days[$d] ?? 0; ?><div class="flex-fill text-center" title="<?= date('D d M', strtotime($d)) . ': ' . $hm($s); ?>"><div style="height:<?= max(2, (int) round(70 * $s / $mx)); ?>px;background:<?= $s ? '#1E2FE0' : '#E4E7EF'; ?>;border-radius:3px"></div><div class="text-muted" style="font-size:10px"><?= date('d', strtotime($d)); ?></div></div><?php } ?></div></div></div>
<div class="row g-3">
<div class="col-lg-7">
    <div class="card mb-3"><div class="card-body small"><b>My courses</b><?php foreach ($rec['courses'] as $id => $c) { $ct = lc9_cert($conn, $cid, $LID, $id); ?><div class="border-top py-2"><div class="d-flex justify-content-between"><a href="learn_course.php?id=<?= $id; ?>"><?= portal_e($c['title']); ?></a><span><?= $c['pg']['done']; ?>/<?= $c['pg']['lessons']; ?> · <?= $c['pg']['pct']; ?>%</span></div><?= lc3p_bar($c['pg']['pct']); ?>
        <div class="text-muted mt-1"><?= $hm((int) $c['pg']['seconds']); ?><?= $c['pg']['last'] ? ' · last studied ' . date('d M Y', strtotime($c['pg']['last']['last_at'])) : ' · not started'; ?><?= $ct ? ' · certificate ' . portal_e($ct['number']) : ''; ?></div></div><?php } if (!$rec['courses']) { echo '<div class="text-muted">No course yet.</div>'; } ?></div></div>
    <div class="card mb-3"><div class="card-body small"><b>Strengths and what to practise</b><?php foreach ($kinds as $k => $v) { $avg = array_sum($v) / count($v); ?><div class="d-flex justify-content-between border-top py-1"><span><?= portal_e(lc5_label($k)); ?> <span class="text-muted">· <?= count($v); ?> attempt(s)</span></span><span style="color:<?= $avg >= 80 ? '#0A7A4B' : ($avg < 60 ? '#B42318' : '#5B6275'); ?>"><b><?= $pc($avg); ?></b> <?= $avg >= 80 ? 'strength' : ($avg < 60 ? 'practise more' : ''); ?></span></div><?php } if (!$kinds) { echo '<div class="text-muted">Results appear after your first marked activities.</div>'; } ?></div></div>
    <?php if ($improve) { ?><div class="card mb-3"><div class="card-body small"><b>Attempts and improvement</b><?php foreach ($improve as $a) { $f = $a['s'][0]; $b = max($a['s']); ?><div class="d-flex justify-content-between border-top py-1"><span><?= portal_e($a['title']); ?> <span class="text-muted">· <?= count($a['s']); ?> attempts</span></span><span><?= $pc($f); ?> → <b><?= $pc($b); ?></b><?= $b > $f + 0.01 ? ' <span style="color:#0A7A4B">+' . $pc($b - $f) . '</span>' : ''; ?></span></div><?php } ?></div></div><?php } ?>
</div>
<div class="col-lg-5">
    <div class="card mb-3"><div class="card-body small"><b>Examinations</b><?php foreach ($exams as $a) { ?><div class="d-flex justify-content-between border-top py-1"><a href="learn_exam.php?attempt=<?= (int) $a['id']; ?>&amp;result=1"><?= portal_e($a['ptitle']); ?></a><span><?= $pc($a['pct']); ?> <?= (int) $a['passed'] ? '<span style="color:#0A7A4B">passed</span>' : '<span style="color:#B42318">not passed</span>'; ?></span></div><?php } if (!$exams) { echo '<div class="text-muted">No examination result yet.</div>'; } ?></div></div>
    <div class="card mb-3"><div class="card-body small"><b>Competencies</b><?php foreach ($comp as [$x, $t]) { ?><div class="border-top py-1"><i class="bi bi-check2-circle text-success"></i> <?= portal_e($x); ?> <span class="text-muted">· <?= portal_e($t); ?></span></div><?php } foreach ($skills as $s => $t) { ?><div class="border-top py-1"><i class="bi bi-patch-check"></i> <?= portal_e($s); ?> <span class="text-muted">· RM SkillBank · <?= portal_e($t); ?></span></div><?php } if (!$comp && !$skills) { echo '<div class="text-muted">Competencies of a course appear here when you finish it.</div>'; } ?></div></div>
</div></div>
<?php portal_footer();