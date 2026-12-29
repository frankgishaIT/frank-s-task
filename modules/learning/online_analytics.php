<?php
/**
 * NEW FILE: modules/learning/online_analytics.php — ONLINE LEARNING ANALYTICS (spec 24 §14, batch 73).
 *   ?view=exec (default)  executive dashboard: learners, enrolments, completion, examination success, certificates,
 *                         verified skills, revenue, expenses, net — with the previous period for comparison
 *   ?view=learners        progress, completion and dropout by course, activity performance by type, attempts and
 *                         improvement, learning time, most difficult activities
 *   ?view=content         content states, approvals and revisions, pending review, curriculum coverage, question bank,
 *                         most difficult examination topics
 *   ?view=people          contributors (assigned, submitted, approval rate, revisions, earnings, owed) and tutors
 *                         (sessions, ratings, owed)
 *   ?view=money           (learning.finance) sales of learning from RM Sales, refunds, discounts, outstanding, revenue by
 *                         course / subject / kind / institution, tutoring split, contributor and tutor payments from
 *                         Transactions, net revenue and gross profit — every sale and payment listed (reconciliation)
 * Date filters (and a course filter), Report PDF / PNG / JPG, every table to Excel (export kit); cells open the records.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';
require_once __DIR__ . '/../../includes/lc_analytics.php';
require_once __DIR__ . '/../../includes/lc_engine.php';
lcs_require($conn, 'view');
$oaView = (string) ($_GET['view'] ?? 'exec');
$oaViews = ['exec' => 'Executive', 'learners' => 'Learners', 'content' => 'Content', 'people' => 'Contributors & tutors', 'money' => 'Sales & finance'];
if (!lcs_can($conn, 'finance')) { unset($oaViews['money']); }
if (!isset($oaViews[$oaView])) { $oaView = 'exec'; }
$oaPer = ap_period('12m'); [$from, $to] = $oaPer; [$pf, $pt] = ap_previous($from, $to);
$oaCourses = []; foreach (lc10_rows($conn, 'SELECT id, title FROM lc_courses WHERE is_online = 1 ORDER BY title') as $c) { $oaCourses[(int) $c['id']] = $c['title']; }
$oaCourse = (int) ($_GET['course'] ?? 0); if (!isset($oaCourses[$oaCourse])) { $oaCourse = 0; }
$oaN = function ($v) { return number_format((float) $v, 0); }; $oaP = function ($v) { return $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 1), '0'), '.') . '%'; };
$oaH = function ($s) { return rtrim(rtrim(number_format($s / 3600, 1), '0'), '.') . ' h'; };
$oaQ = function (array $x = []) use ($oaView, $oaPer, $oaCourse) { return '?' . http_build_query(array_filter($x + ['view' => $oaView, 'from' => $oaPer[0], 'to' => $oaPer[1], 'course' => $oaCourse ?: null])); };

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online learning analytics', '<a href="analytics.php" class="btn btn-sm btn-outline-secondary">Classroom analytics</a>');
lc2_nav($conn, 'online_analytics.php');
echo '<div class="d-flex flex-wrap gap-1 mb-2">'; foreach ($oaViews as $k => $l) { echo '<a href="' . htmlspecialchars($oaQ(['view' => $k])) . '" class="btn btn-sm ' . ($oaView === $k ? 'btn-primary' : 'btn-outline-primary') . '">' . $l . '</a>'; } echo '</div>';
ap_filters($oaPer, '<input type="hidden" name="view" value="' . ap_e($oaView) . '">' . ($oaView !== 'people' ? ap_select('course', 'Course', $oaCourses, $oaCourse ? (string) $oaCourse : '', 'All online courses') : ''));
$oaCharts = [];

if ($oaView === 'exec') {
    $x = lc10_exec($conn, $from, $to, $oaCourse); $y = lc10_exec($conn, $pf, $pt, $oaCourse);
    $tiles = [['Registered learners', $oaN($x['registered']), 'have had online access (adults and children)', 'learners.php'], ['Active learners', $oaN($x['active']), ap_change($x['active'], $y['active'])],
        ['Paying learners', $oaN($x['paying']), 'with a fully paid invoice'], ['New course access', $oaN($x['enrolments']), ap_change($x['enrolments'], $y['enrolments'])],
        ['Completion rate', $oaP($x['completion']), $x['completed'] . ' of ' . $x['with_access'] . ' learners with access finished every lesson'], ['Examination success', $oaP($x['exam_pass']), $x['exams'] . ' examination(s) marked', 'exam_marking.php'],
        ['Certificates', $oaN($x['certificates']), 'online certificates issued'], ['Verified competencies', $oaN($x['verified_skills']), 'SkillBank skills built by the courses, verified']];
    if (lcs_can($conn, 'finance')) { $tiles = array_merge($tiles, [['Learning revenue', ap_money($x['revenue']), ap_change($x['revenue'], $y['revenue']), $oaQ(['view' => 'money'])], ['Contributor & tutor costs', ap_money($x['expenses']), 'paid in the period'], ['Net', ap_money($x['net']), 'revenue − refunds − those costs']]); }
    ap_tiles($tiles);
    $l = lc10_learners($conn, $from, $to, $oaCourse);
    $months = an_months($from, $to); $hm = array_map(function ($ym) use ($l) { return round(($l['hours_by_month'][$ym] ?? 0) / 3600, 1); }, array_keys($months));
    $rv = array_fill_keys(array_keys($months), 0); if (lcs_can($conn, 'finance')) { foreach ($x['money']['sales'] as $s) { $ym = substr($s['date'], 0, 7); if (isset($rv[$ym]) && !in_array($s['status'], ['Cancelled', 'Reversed'], true)) { $rv[$ym] += $s['paid']; } } }
    $oaCharts = ['months' => array_values($months), 'hours' => $hm, 'rev' => array_values($rv), 'course' => [array_column(array_values($l['courses']), 'title'), array_column(array_values($l['courses']), 'learners'), array_column(array_values($l['courses']), 'completed')]]; ?>
<div class="row g-3 mb-3"><div class="col-lg-6"><?php an_chart_card('oaHours', 'Learning time', 'hours studied by month', 260); ?></div>
<?php if (lcs_can($conn, 'finance')) { ?><div class="col-lg-6"><?php an_chart_card('oaRev', 'Learning revenue received', 'by month (RM Sales)', 260); ?></div><?php } ?>
<div class="col-12"><?php an_chart_card('oaCourse', 'Growth by course', 'learners with access and learners who completed', 280); ?></div></div>
<?php if (lcs_can($conn, 'finance') && $x['money']['by_institution']) { ap_table(['title' => 'Revenue by institution', 'columns' => ['Institution', 'Received'], 'num' => [false, true], 'rows' => array_map(function ($k, $v) { return [[$k, 'institutions.php'], number_format($v)]; }, array_keys($x['money']['by_institution']), $x['money']['by_institution'])]); } ?>
<?php }

if ($oaView === 'learners') {
    $l = lc10_learners($conn, $from, $to, $oaCourse); $i = $l['improvement'];
    ap_tiles([['Activity attempts', $oaN($l['attempts']), 'marked in the period'], ['Improved on retry', $i['pairs'] ? $oaP(lc10_pct($i['improved'], $i['pairs'])) : '—', $i['pairs'] . ' learner–activity pairs with 2+ attempts'],
        ['First → best score', $i['pairs'] ? $oaP($i['first'] / $i['pairs']) . ' → ' . $oaP($i['best'] / $i['pairs']) : '—', 'average'], ['Learning time', $oaH(array_sum($l['hours_by_month'])), 'in the period']]);
    $rows = []; foreach ($l['courses'] as $cid => $b) { $rows[] = [[$b['title'], 'content_course.php?id=' . $cid], $b['learners'], $b['started'], $b['completed'], $oaP($b['completion']), $b['avg_pct'] . '%', $oaH($b['seconds']), $b['dropped'], $oaP($b['dropout'])]; }
    echo '<div class="row g-3 mb-3"><div class="col-12">'; ap_table(['title' => 'Progress by course', 'columns' => ['Course', 'Learners', 'Started', 'Completed', 'Completion', 'Average progress', 'Time', 'Stopped (30 days)', 'Dropout'], 'num' => [false, true, true, true, true, true, true, true, true], 'rows' => $rows, 'note' => 'Stopped: started, not finished, no learning for 30 days. Dropout = stopped ÷ started.']); echo '</div>';
    $tr = []; foreach ($l['types'] as $t => $v) { $tr[] = [lc5_label_safe($t), $v['n'], $oaP($v['sum'] / max(1, $v['n'])), $oaP(lc10_pct($v['passed'], $v['n']))]; }
    echo '<div class="col-lg-6">'; ap_table(['title' => 'Strengths and weaknesses by kind of activity', 'columns' => ['Kind', 'Attempts', 'Average score', 'Passed'], 'num' => [false, true, true, true], 'rows' => $tr]); echo '</div>';
    $dr = []; foreach ($l['difficult'] as $aid => $v) { $dr[] = [$v['lesson'] ? [$v['title'], 'lesson.php?id=' . $v['lesson']] : $v['title'], lc5_label_safe($v['type']), $v['n'], $oaP($v['sum'] / max(1, $v['n']))]; }
    echo '<div class="col-lg-6">'; ap_table(['title' => 'Most difficult activities', 'columns' => ['Activity', 'Kind', 'Attempts', 'Average score'], 'num' => [false, false, true, true], 'rows' => $dr, 'note' => 'At least 3 marked attempts in the period.']); echo '</div></div>';
}

if ($oaView === 'content') {
    $c = lc10_content($conn, $from, $to, $oaCourse); $sum = function ($a, $k) { return (int) ($a[$k] ?? 0); };
    $d = $c['decisions'];
    ap_tiles([['Online courses', $oaN(array_sum($c['courses'])), $sum($c['courses'], 'Published') . ' published', 'content.php'], ['Subjects', $oaN($c['subjects']), $c['units'] . ' units'],
        ['Lessons', $oaN(array_sum($c['lessons'])), $sum($c['lessons'], 'Published') . ' published'], ['Activities', $oaN(array_sum($c['activities'])), $sum($c['activities'], 'Published') . ' published · ' . $sum($c['activities'], 'Approved') . ' approved'],
        ['Pending review', $oaN(count($c['pending'])), 'submitted, academic or quality review', 'content.php'], ['Approved / revisions', $d['Approved'] . ' / ' . $d['Revision Requested'], 'decisions in the period · first-time quality ' . $oaP(lc10_pct($d['Approved'], $d['Approved'] + $d['Revision Requested']))],
        ['Question bank', $oaN(array_sum($c['questions'])), ($c['questions']['approved'] ?? 0) . ' approved', 'questions.php']]);
    $st = []; foreach (LC2_STATES as $s) { if ($sum($c['lessons'], $s) || $sum($c['activities'], $s) || $sum($c['courses'], $s)) { $st[] = [$s, $sum($c['courses'], $s), $sum($c['lessons'], $s), $sum($c['activities'], $s)]; } }
    echo '<div class="row g-3 mb-3"><div class="col-lg-6">'; ap_table(['title' => 'Content by state', 'columns' => ['State', 'Courses', 'Lessons', 'Activities'], 'num' => [false, true, true, true], 'rows' => $st]); echo '</div>';
    echo '<div class="col-lg-6">'; ap_table(['title' => 'Waiting for review', 'columns' => ['Item', 'Kind', 'State'], 'num' => [false, false, false], 'rows' => array_map(function ($p) { return [[$p['title'], 'content_course.php?id=' . $p['course']], $p['kind'], $p['status']]; }, $c['pending'])]); echo '</div>';
    echo '<div class="col-lg-6">'; ap_table(['title' => 'Curriculum coverage', 'columns' => ['Curriculum', 'Topics / objectives', 'Covered', 'In progress', 'Coverage'], 'num' => [false, true, true, true, true], 'rows' => array_map(function ($x) use ($oaP) { return [[$x['name'], 'curricula.php?id=' . $x['id']], $x['leaves'], $x['covered'], $x['in_progress'], $oaP($x['pct'])]; }, $c['coverage']), 'note' => 'Covered = a published lesson teaches it.']); echo '</div>';
    $tp = []; foreach (array_slice($c['topics'], 0, 12, true) as $k => $v) { $tp[] = [$k, $v['n'], $oaP(lc10_pct($v['score'], $v['max']))]; }
    echo '<div class="col-lg-6">'; ap_table(['title' => 'Difficult topics (examinations)', 'columns' => ['Topic', 'Answers', 'Average score'], 'num' => [false, true, true], 'rows' => $tp, 'note' => 'From marked examination answers, by the question\'s topic in the question bank.']); echo '</div></div>';
}

if ($oaView === 'people') {
    $p = lc10_people($conn, $from, $to); $con = array_values(array_filter($p, function ($x) { return $x['assigned'] || $x['submitted'] || $x['approved'] || $x['open']; })); $tut = array_values(array_filter($p, function ($x) { return strpos($x['roles'], 'Tutor') !== false; }));
    ap_tiles([['Contributors & tutors', $oaN(count($p)), 'RM Taskers with learning roles', 'contributors.php?view=people'], ['Work approved', $oaN(array_sum(array_column($p, 'approved'))), 'in the period'], ['Revision requests', $oaN(array_sum(array_column($p, 'revisions'))), 'in the period'],
        ['Tutoring sessions', $oaN(array_sum(array_column($p, 'sessions'))), 'completed in the period', 'tutoring.php'], ['Still owed to them', ap_money(array_sum(array_column($p, 'outstanding'))), 'approved work and completed sessions not yet paid']]);
    echo '<div class="row g-3 mb-3"><div class="col-12">'; ap_table(['title' => 'Contributors', 'columns' => ['Person', 'Assigned', 'Submitted', 'Approved', 'Revisions', 'Approval rate', 'Open', 'Earned', 'Paid', 'Owed'], 'num' => [false, true, true, true, true, true, true, true, true, true],
        'rows' => array_map(function ($x) use ($oaP) { return [[$x['name'], 'contributors.php?party=' . $x['party']], $x['assigned'], $x['submitted'], $x['approved'], $x['revisions'], $oaP($x['approval_rate']), $x['open'], number_format($x['earned']), number_format($x['paid']), number_format($x['outstanding'])]; }, $con), 'note' => 'Assigned, submitted, approved and revisions: in the period. Money: all time.']); echo '</div>';
    echo '<div class="col-12">'; ap_table(['title' => 'Tutors', 'columns' => ['Tutor', 'Sessions', 'Upcoming', 'Cancelled', 'Rating', 'Earned', 'Paid', 'Owed'], 'num' => [false, true, true, true, true, true, true, true],
        'rows' => array_map(function ($x) { return [[$x['name'], 'contributors.php?party=' . $x['party']], $x['sessions'], $x['upcoming'], $x['cancel_tutor'], $x['rating'] !== null ? '★ ' . $x['rating'] . ' (' . $x['ratings'] . ')' : '—', number_format($x['earned']), number_format($x['paid']), number_format($x['outstanding'])]; }, $tut)]); echo '</div></div>';
}

if ($oaView === 'money') {
    $m = lc10_money($conn, $from, $to, $oaCourse); $mp = lc10_money($conn, $pf, $pt, $oaCourse);
    ap_tiles([['Invoiced', ap_money($m['invoiced']), 'learning sales dated in the period'], ['Received', ap_money($m['received']), ap_change($m['received'], $mp['received'])], ['Discounts', ap_money($m['discounts']), 'on those sales'],
        ['Refunds', ap_money($m['refunds']), 'refunded sales'], ['Outstanding', ap_money($m['outstanding']), 'still owed on learning invoices (all time)'], ['Tutoring', ap_money($m['tutoring']['received']), 'RM ' . ap_money($m['tutoring']['rm']) . ' · tutors ' . ap_money($m['tutoring']['tutors'])],
        ['Contributor payments', ap_money($m['contributors']), 'posted to Transactions'], ['Tutor payments', ap_money($m['tutors_paid']), 'posted to Transactions'], ['Net revenue', ap_money($m['net_revenue']), 'received − refunds'],
        ['Gross profit', ap_money($m['gross_profit']), 'net revenue − contributor and tutor payments'], ['Owed to contributors / tutors', ap_money($m['owed_people']), 'approved, not yet paid']]);
    $t2 = function ($title, $arr, $link = null) { return ['title' => $title, 'columns' => ['', 'Received'], 'num' => [false, true], 'rows' => array_map(function ($k, $v) { return [$k, number_format($v)]; }, array_keys($arr), $arr), 'foot' => ['Total', number_format(array_sum($arr))]]; };
    echo '<div class="row g-3 mb-3"><div class="col-lg-4">'; ap_table($t2('Revenue by kind', $m['by_kind'])); echo '</div><div class="col-lg-4">'; ap_table($t2('Revenue by course', $m['by_course'])); echo '</div><div class="col-lg-4">'; ap_table($t2('Revenue by subject', $m['by_subject'])); echo '</div>';
    echo '<div class="col-12">'; ap_table(['title' => 'Learning sales (from RM Sales)', 'columns' => ['Invoice', 'Date', 'Kind', 'What', 'Total', 'Paid', 'Status'], 'num' => [false, false, false, false, true, true, false],
        'rows' => array_map(function ($s) { return [['RM' . str_pad((string) $s['id'], 6, '0', STR_PAD_LEFT), '../sales/invoice.php?id=' . $s['id']], date('d M Y', strtotime($s['date'])), $s['kind'], $s['what'] . ($s['institution'] ? ' — ' . $s['institution'] : ''), number_format($s['total']), number_format($s['paid']), $s['status']]; }, $m['sales']),
        'note' => 'The same sales as in RM Sales: the totals above are their sums (cancelled and reversed sales are listed but not counted).']); echo '</div>';
    echo '<div class="col-12">'; ap_table(['title' => 'Contributor and tutor payments (from Transactions)', 'columns' => ['Date', 'Reference', 'For', 'Amount', 'Transaction'], 'num' => [false, false, false, true, false],
        'rows' => array_map(function ($p) { return [date('d M Y', strtotime($p['paid_on'])), $p['reference'], $p['assignment_id'] ? 'Content work LW' . str_pad((string) $p['assignment_id'], 5, '0', STR_PAD_LEFT) : 'Tutoring TU' . str_pad((string) $p['request_id'], 5, '0', STR_PAD_LEFT), number_format((float) $p['amount']), $p['tx'] ? ($p['deleted_at'] ? ['#' . $p['tx'] . ' (deleted: not counted)', '../transactions/view.php?id=' . $p['tx']] : ['#' . $p['tx'], '../transactions/view.php?id=' . $p['tx']]) : '—']; }, $m['payments'])]); echo '</div></div>';
}
?>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($oaCharts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    if (D.months) { apBar('oaHours', D.months, [['Hours', D.hours, '#1E2FE0']], 'n'); apBar('oaRev', D.months, [['Received', D.rev, '#0FA968']], 'rwf'); apBar('oaCourse', D.course[0], [['With access', D.course[1], '#1E2FE0'], ['Completed', D.course[2], '#0FA968']], 'n'); }
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php';
function lc5_label_safe(string $t): string { return function_exists('lc5_label') ? lc5_label($t) : $t; }