<?php
/**
 * NEW FILE (spec 22): modules/learning/analytics.php — RM LEARNING CENTRE ANALYTICS (permission learning.view).
 *
 * From the students, enrolments, classes, sessions and attendance, assessments and scores, results, certificates and
 * the Learning Centre invoices (their sales): registered and active learners, new enrolments, learners by course,
 * completion and pass rates, attendance rate, learners with pending assessments, certificates issued, training revenue
 * received and still outstanding, and enrolment / completion trends. Branch rules of the Learning Centre apply.
 * Every figure is read from the records when the page opens; tables open the course or the learner's records.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';
lcs_require($conn, 'view');

$per = ap_period('12m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$courseF = (int) ($_GET['course'] ?? 0);
$courses = []; foreach (an_rows($conn, 'SELECT id, code, title FROM lc_courses ORDER BY title') as $c) { $courses[(int) $c['id']] = $c; }
if (!isset($courses[$courseF])) { $courseF = 0; }
$bs = lcs_branch_sql($conn, 'e.branch_id');
$cw = $courseF ? ' AND e.course_id = ' . $courseF : '';
$months = an_months($from, $to);
$today = date('Y-m-d');
$done = ['Completed', 'Failed', 'Withdrawn', 'Dropped', 'Cancelled'];

$enr = an_rows($conn, "SELECT e.*, c.title ctitle, cu.name lname FROM lc_enrollments e LEFT JOIN lc_courses c ON c.id = e.course_id LEFT JOIN customers cu ON cu.id = e.customer_id WHERE $bs$cw");
$studIds = array_map('intval', array_column(an_rows($conn, 'SELECT customer_id FROM lc_students'), 'customer_id'));
$learners = []; $activeL = []; $newP = 0; $newPrev = 0; $byCourse = []; $enM = array_fill_keys(array_keys($months), 0); $coM = $enM; $finished = 0; $completed = 0;
foreach ($enr as $e) {
    $cid = (int) $e['customer_id']; $learners[$cid] = true;
    $isActive = !in_array($e['status'], $done, true); if ($isActive) { $activeL[$cid] = true; }
    $d = substr((string) $e['registered_at'], 0, 10);
    if ($d >= $from && $d <= $to) { $newP++; $ym = substr($d, 0, 7); if (isset($enM[$ym])) { $enM[$ym]++; } }
    if ($d >= $pf && $d <= $pt) { $newPrev++; }
    $ck = $e['ctitle'] ?: 'Course #' . $e['course_id'];
    if (!isset($byCourse[$ck])) { $byCourse[$ck] = ['id' => (int) $e['course_id'], 'n' => 0, 'active' => 0, 'completed' => 0, 'failed' => 0]; }
    $byCourse[$ck]['n']++; if ($isActive) { $byCourse[$ck]['active']++; }
    if ($e['status'] === 'Completed') { $byCourse[$ck]['completed']++; } if ($e['status'] === 'Failed') { $byCourse[$ck]['failed']++; }
    if (in_array($e['status'], $done, true)) { $finished++; if ($e['status'] === 'Completed') { $completed++; } }
}
uasort($byCourse, function ($a, $b) { return $b['n'] <=> $a['n']; });
// completions by month (published results), pass rate
$res = an_rows($conn, "SELECT r.decision, r.published_at, r.final_pct, r.attendance_pct FROM lc_results r JOIN lc_enrollments e ON e.id = r.enrollment_id WHERE r.published_at IS NOT NULL AND $bs$cw");
$pass = 0; $decided = 0;
foreach ($res as $r) { $d = substr((string) $r['published_at'], 0, 10); if ($d >= $from && $d <= $to) { $decided++; if ($r['decision'] === 'Pass') { $pass++; } $ym = substr($d, 0, 7); if (isset($coM[$ym]) && $r['decision'] === 'Pass') { $coM[$ym]++; } } }
// attendance in the period
$att = an_rows($conn, "SELECT a.status, s.session_date FROM lc_attendance a JOIN lc_sessions s ON s.id = a.session_id JOIN lc_classes cl ON cl.id = s.class_id WHERE s.session_date BETWEEN ? AND ?"
    . ($courseF ? ' AND cl.course_id = ' . $courseF : '') . ' AND ' . lcs_branch_sql($conn, 'cl.branch_id'), 'ss', [$from, $to]);
$attN = ['Present' => 0, 'Late' => 0, 'Absent' => 0, 'Excused' => 0]; foreach ($att as $a) { $attN[$a['status']] = ($attN[$a['status']] ?? 0) + 1; }
$counted = $attN['Present'] + $attN['Late'] + $attN['Absent'];
$attRate = $counted ? round(($attN['Present'] + $attN['Late']) / $counted * 100, 1) : null;
// pending assessments: active learners of a class with a required assessment already due and no score yet
$pend = an_rows($conn, "SELECT e.customer_id, cu.name lname, COUNT(*) n, MIN(asm.due_date) oldest FROM lc_enrollments e JOIN lc_assessments asm ON asm.class_id = e.class_id
        LEFT JOIN lc_scores sc ON sc.assessment_id = asm.id AND sc.customer_id = e.customer_id LEFT JOIN customers cu ON cu.id = e.customer_id
    WHERE e.class_id IS NOT NULL AND e.status NOT IN ('" . implode("','", $done) . "') AND asm.required = 1 AND asm.due_date IS NOT NULL AND asm.due_date <= ? AND (sc.assessment_id IS NULL OR (sc.score IS NULL AND sc.absent = 0)) AND $bs$cw
    GROUP BY e.customer_id, cu.name ORDER BY oldest", 's', [$today]);
// certificates
$certs = an_rows($conn, "SELECT status, issued_at, customer_id, course_id FROM lc_certificates WHERE issued_at BETWEEN ? AND ?" . ($courseF ? ' AND course_id = ' . $courseF : ''), 'ss', [$from . ' 00:00:00', $to . ' 23:59:59']);
$certValid = count(array_unique(array_map(function ($c) { return $c['customer_id'] . ':' . $c['course_id']; }, array_filter($certs, function ($c) { return $c['status'] !== 'Revoked'; }))));   // one per learner and course (a re-issued certificate is not counted twice; revoked ones are left out)
$certM = array_fill_keys(array_keys($months), 0); foreach ($certs as $c) { if ($c['status'] === 'Valid') { $ym = substr($c['issued_at'], 0, 7); if (isset($certM[$ym])) { $certM[$ym]++; } } }
// training revenue: Learning Centre invoices (their sales)
$inv = an_rows($conn, "SELECT i.kind, i.course_id, s.sale_date, s.total_amount, s.amount_paid, s.status FROM lc_invoices i JOIN sales s ON s.id = i.sale_id WHERE s.status <> 'Cancelled'" . ($courseF ? ' AND i.course_id = ' . $courseF : ''));
$rev = 0.0; $revAll = 0.0; $outAll = 0.0; $revKind = []; $revM = array_fill_keys(array_keys($months), 0.0);
foreach ($inv as $i) {
    $revAll += (float) $i['amount_paid']; $outAll += max(0, (float) $i['total_amount'] - (float) $i['amount_paid']);
    $d = substr((string) $i['sale_date'], 0, 10);
    if ($d >= $from && $d <= $to) { $rev += (float) $i['amount_paid']; $k = ucfirst((string) $i['kind']); $revKind[$k] = ($revKind[$k] ?? 0) + (float) $i['amount_paid']; $ym = substr($d, 0, 7); if (isset($revM[$ym])) { $revM[$ym] += (float) $i['amount_paid']; } }
}
arsort($revKind);

$tiles = [
    ['Registered learners', number_format(count(array_unique(array_merge($studIds, array_keys($learners))))), count($learners) . ' with an enrolment', 'students.php'],
    ['Active learners', number_format(count($activeL)), 'enrolled, not finished'],
    ['New enrolments', number_format($newP), ap_change($newP, $newPrev)],
    ['Completion rate', $finished ? round($completed / $finished * 100) . '%' : '—', $completed . ' completed of ' . $finished . ' finished'],
    ['Pass rate', $decided ? round($pass / $decided * 100) . '%' : '—', $decided . ' result(s) published in the period'],
    ['Attendance rate', $attRate === null ? '—' : $attRate . '%', $counted . ' attendance records · ' . $attN['Excused'] . ' excused'],
    ['Pending assessments', number_format(count($pend)), 'learners with a required assessment due and no mark'],
    ['Certificates issued', number_format($certValid), 'in the period', 'certificates.php'],
    ['Training revenue', ap_money($rev), 'received in the period · ' . ap_money($revAll) . ' in total', 'fees.php'],
    ['Outstanding payments', ap_money($outAll), 'still owed on Learning Centre invoices', 'fees.php'],
];
$tCourse = ['title' => 'Learners by course', 'columns' => ['Course', 'Enrolments', 'Active', 'Completed', 'Failed', 'Completion rate'], 'num' => [false, true, true, true, true, true],
    'rows' => array_map(function ($k, $c) { $f = $c['completed'] + $c['failed']; return [[$k, 'course.php?id=' . $c['id']], $c['n'], $c['active'], $c['completed'], $c['failed'], $f ? round($c['completed'] / $f * 100) . '%' : '—']; }, array_keys($byCourse), $byCourse)];
$tPend = ['title' => 'Learners with pending assessments', 'columns' => ['Learner', 'Assessments', 'Oldest due'], 'num' => [false, true, false],
    'rows' => array_map(function ($p) { return [[$p['lname'] ?: 'Learner #' . $p['customer_id'], 'students.php?q=' . rawurlencode((string) $p['lname'])], (int) $p['n'], date('d M Y', strtotime($p['oldest']))]; }, $pend)];
$tRev = ['title' => 'Training revenue by kind', 'columns' => ['Kind', 'Received'], 'num' => [false, true], 'rows' => array_map(function ($k, $v) { return [$k, number_format($v, 0)]; }, array_keys($revKind), $revKind),
    'foot' => ['Total', number_format($rev, 0)]];
$D = ['months' => array_values($months), 'en' => array_values($enM), 'co' => array_values($coM), 'cert' => array_values($certM), 'rev' => array_map('round', array_values($revM)),
    'course' => [array_slice(array_keys($byCourse), 0, 10), array_map(function ($c) { return $c['active']; }, array_slice(array_values($byCourse), 0, 10)), array_map(function ($c) { return $c['n'] - $c['active']; }, array_slice(array_values($byCourse), 0, 10))],
    'att' => [array_keys($attN), array_values($attN)]];

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'analytics.php', 'Learning Centre analytics');
ap_filters($per, ap_select('course', 'Course', array_map(function ($c) { return $c['title']; }, $courses), $courseF ? (string) $courseF : '', 'All courses'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('lcTrend', 'Enrolments and completions', 'new enrolments, learners who passed and certificates issued, by month', 290); ?></div>
    <div class="col-lg-4"><?php an_chart_card('lcAtt', 'Attendance', 'sessions in the period', 290); ?></div>
    <div class="col-lg-7"><?php an_chart_card('lcCourse', 'Learners by course', 'active and finished', 290); ?></div>
    <div class="col-lg-5"><?php an_chart_card('lcRev', 'Training revenue received', 'by month', 290); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tCourse); ?></div>
    <div class="col-lg-7"><?php ap_table($tPend); ?></div>
    <div class="col-lg-5"><?php ap_table($tRev); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apBar('lcTrend', D.months, [['New enrolments', D.en, '#1E2FE0'], ['Passed', D.co, '#0FA968'], ['Certificates', D.cert, '#7C5CE0']], 'n');
    apDonut('lcAtt', D.att[0], D.att[1], 'n');
    apBar('lcCourse', D.course[0], [['Active', D.course[1], '#1E2FE0'], ['Finished', D.course[2], '#8A90A2']], 'n', true);
    apBar('lcRev', D.months, [['Received', D.rev, '#0FA968']], 'rwf');
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>