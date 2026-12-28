<?php
/**
 * NEW FILE: modules/projects/analytics.php — RM Targets analytics (spec 18, Task 4.7, 4.8, 4.9, 4.11).
 *
 *   Management answers   the 8 questions of 4.11, answered from the figures below
 *   Target overview      active, achieved, on track, at risk, behind schedule, expired
 *   Progress             achievement % vs expected %, remaining work, deadline performance, historical trend
 *   Project performance  progress, milestone completion, task completion rate, delayed activities, comparison
 *   Employees and teams  individual and team contributions (verified), best performer per target, trends,
 *                        verified achievements
 * Filters: dates (targets running in the period; the trend covers the period), targets, employee, team (department),
 * category, status. Exports: PDF (formal report with charts), Excel (one sheet per table), JPG (charts and summary).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/analytics_ui.php';
if (!in_array(current_user_role(), ['Admin', 'Manager'], true) || !tgc('view')) { tg_go('index.php', 'error', 'Targets analytics are for management.'); }
$users = tg_users($conn);
$depts = []; try { foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name'), MYSQLI_ASSOC) as $d) { $depts[(int) $d['id']] = $d['name']; } } catch (Throwable $e) {}
$udept = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, department_id FROM users'), MYSQLI_ASSOC) as $x) { $udept[(int) $x['id']] = (int) $x['department_id']; }
$dt = function ($k, $def) { $v = (string) ($_GET[$k] ?? ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def; };
$from = $dt('from', date('Y-m-d', strtotime('-90 days'))); $to = $dt('to', date('Y-m-d', strtotime('+90 days')));
if ($to < $from) { [$from, $to] = [$to, $from]; }
$F = ['ids' => array_values(array_filter(array_map('intval', (array) ($_GET['t'] ?? [])))), 'emp' => (int) ($_GET['emp'] ?? 0), 'dept' => (int) ($_GET['dept'] ?? 0),
      'cat' => in_array($_GET['cat'] ?? '', TG_CATEGORIES, true) ? $_GET['cat'] : '', 'status' => in_array($_GET['status'] ?? '', TG_STATUSES, true) ? $_GET['status'] : ''];

/* ------------------------------------------------------------------ the targets in scope */
$all = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, project_name FROM projects ORDER BY project_name'), MYSQLI_ASSOC) as $x) { $all[(int) $x['id']] = $x['project_name']; }
$T = [];
foreach (array_keys($all) as $pid) {
    $t = tg_get($conn, $pid); if (!$t || !$t['defined']) { continue; } // only targets with a measurement
    $c = tg_compute($conn, $t);
    if ($c['start'] > $to || ($c['end'] && $c['end'] < $from)) { continue; }
    if ($F['ids'] && !in_array($pid, $F['ids'], true)) { continue; }
    if ($F['cat'] && $t['category'] !== $F['cat']) { continue; }
    if ($F['status'] && $c['status'] !== $F['status']) { continue; }
    $people = tg_people($conn, $t, $c);
    if ($F['emp'] && !isset($people[$F['emp']])) { continue; }
    if ($F['dept'] && (int) ($t['department_id'] ?? 0) !== $F['dept'] && !array_filter(array_keys($people), function ($u) use ($udept, $F) { return ($udept[$u] ?? 0) === $F['dept']; })) { continue; }
    $ms = tg_milestones($conn, $pid);
    $tk = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) n, SUM(status = 'Approved') ok, SUM(status <> 'Approved' AND due_date IS NOT NULL AND due_date < '" . date('Y-m-d') . "') late FROM tasks WHERE project_id = $pid AND status <> 'Cancelled'"));
    $achAt = mysqli_fetch_row(mysqli_query($conn, "SELECT MIN(at) FROM tg_history WHERE project_id = $pid AND kind = 'status' AND new_value = 'Achieved'"))[0] ?? null;
    $T[$pid] = ['t' => $t, 'c' => $c, 'people' => $people, 'best' => tg_best($people), 'rec' => tg_recognition($conn, $pid), 'ms' => $ms,
        'ms_done' => count(array_filter($ms, function ($m) { return $m['done']; })), 'ms_late' => count(array_filter($ms, function ($m) { return $m['late']; })),
        'tasks' => (int) $tk['n'], 'tasks_ok' => (int) $tk['ok'], 'tasks_late' => (int) $tk['late'], 'achieved_at' => $achAt];
}
$count = array_fill_keys(TG_STATUSES, 0); foreach ($T as $x) { $count[$x['c']['status']]++; }
$active = count(array_filter($T, function ($x) { return !in_array($x['c']['status'], ['Achieved', 'Cancelled', 'Expired'], true); }));
$open = array_filter($T, function ($x) { return $x['c']['status'] !== 'Cancelled'; });
$avg = function (array $a) { $a = array_filter($a, function ($v) { return $v !== null; }); return $a ? round(array_sum($a) / count($a), 1) : null; };
$avgPct = $avg(array_map(function ($x) { return $x['c']['pct'] !== null ? min(100, $x['c']['pct']) : null; }, $open));
$avgExp = $avg(array_map(function ($x) { return $x['c']['kind'] === 'rate' ? null : $x['c']['expected_pct']; }, $open));
$fast = []; $slow = [];
foreach ($open as $pid => $x) { $c = $x['c']; if (in_array($c['status'], ['Achieved'], true)) { continue; } if ($c['kind'] !== 'sum' || $c['forecast'] === null) { continue; } ($c['forecast'] >= $c['target'] ? $fast[] = $pid : $slow[] = $pid); }
$risk = array_filter($T, function ($x) { return in_array($x['c']['status'], ['At Risk', 'Behind Schedule', 'Expired'], true); });
uasort($risk, function ($a, $b) { $o = ['Expired' => 0, 'Behind Schedule' => 1, 'At Risk' => 2]; return [$o[$a['c']['status']], $a['c']['days_left'] ?? 999] <=> [$o[$b['c']['status']], $b['c']['days_left'] ?? 999]; });

/* ------------------------------------------------------------------ causes (what prevents achievement) */
$causes = ['Pace too low for the deadline' => 0, 'Late milestones' => 0, 'Overdue tasks' => 0, 'Tasks waiting for review' => 0, 'No recent result (14+ days)' => 0, 'Deadline passed' => 0, 'Nothing recorded in the source module' => 0];
foreach ($risk as $x) { $c = $x['c'];
    if ($c['kind'] === 'sum' && $c['need_per_day'] !== null && $c['pace_per_day'] !== null && $c['need_per_day'] > 1.05 * $c['pace_per_day']) { $causes['Pace too low for the deadline']++; }
    if ($x['ms_late']) { $causes['Late milestones']++; }
    if ($x['tasks_late']) { $causes['Overdue tasks']++; }
    if ((int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM tasks WHERE project_id = ' . (int) $x['t']['project_id'] . " AND status = 'Completed'"))[0]) { $causes['Tasks waiting for review']++; }
    if ($c['quiet_days'] !== null && $c['quiet_days'] >= TG_QUIET_DAYS) { $causes['No recent result (14+ days)']++; }
    if ($c['status'] === 'Expired') { $causes['Deadline passed']++; }
    if (!$c['records']) { $causes['Nothing recorded in the source module']++; }
}
arsort($causes); $causes = array_filter($causes);

/* ------------------------------------------------------------------ people and teams across the targets */
$E = [];
foreach ($T as $pid => $x) { foreach ($x['people'] as $u => $p) {
    $e = &$E[$u]; $e = ($e ?? []) + ['name' => $p['name'], 'targets' => 0, 'verified_on' => 0, 'shares' => [], 'tasks' => 0, 'approved' => 0, 'rejected' => 0, 'dated' => 0, 'on_time' => 0, 'reviews' => [], 'ms_owned' => 0, 'ms_done' => 0, 'scores' => [], 'best' => 0, 'confirmed' => 0, 'results' => []];
    $e['targets']++; if ($p['result'] > 0) { $e['verified_on']++; $e['results'][] = [$x['t']['project_name'], tg_fmt($p['result'], $x['t']['unit']), $p['share']]; } if ($p['share'] !== null) { $e['shares'][] = $p['share']; }
    foreach (['tasks', 'approved', 'rejected', 'dated', 'on_time', 'ms_owned', 'ms_done'] as $k) { $e[$k] += $p[$k]; }
    if ($p['avg_review'] !== null) { $e['reviews'][] = $p['avg_review']; } $e['scores'][] = $p['score'];
    if ($x['best'] && $x['best']['id'] === $u) { $e['best']++; } if ($x['rec'] && $x['rec']['status'] === 'Confirmed' && (int) $x['rec']['user_id'] === $u) { $e['confirmed']++; }
    unset($e);
} }
if ($F['emp']) { $E = array_intersect_key($E, [$F['emp'] => 1]); }
if ($F['dept']) { $E = array_filter($E, function ($u) use ($udept, $F) { return ($udept[$u] ?? 0) === $F['dept']; }, ARRAY_FILTER_USE_KEY); }
uasort($E, function ($a, $b) use ($avg) { return [$avg($b['scores']), $b['verified_on']] <=> [$avg($a['scores']), $a['verified_on']]; });
$D = [];
foreach ($E as $u => $e) { $k = $depts[$udept[$u] ?? 0] ?? 'No department'; $d = &$D[$k]; $d = ($d ?? []) + ['people' => 0, 'approved' => 0, 'tasks' => 0, 'dated' => 0, 'on_time' => 0, 'scores' => [], 'verified' => 0, 'best' => 0];
    $d['people']++; $d['approved'] += $e['approved']; $d['tasks'] += $e['tasks']; $d['dated'] += $e['dated']; $d['on_time'] += $e['on_time']; $d['scores'] = array_merge($d['scores'], $e['scores']); $d['verified'] += $e['verified_on']; $d['best'] += $e['best']; unset($d); }
uasort($D, function ($a, $b) use ($avg) { return $avg($b['scores']) <=> $avg($a['scores']); });

/* ------------------------------------------------------------------ trend (snapshots) and employee trend (approved tasks per week) */
$ids = array_keys($T); $trend = [];
if ($ids) { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT day, AVG(CASE WHEN pct > 100 THEN 100 ELSE pct END) a, AVG(expected_pct) e FROM tg_snapshots WHERE project_id IN (" . implode(',', $ids) . ") AND day BETWEEN '$from' AND '$to' GROUP BY day ORDER BY day"), MYSQLI_ASSOC) as $x) { $trend[$x['day']] = [round((float) $x['a'], 1), $x['e'] !== null ? round((float) $x['e'], 1) : null]; } }
$weeks = []; $empTrend = [];
if ($ids) {
    $r = mysqli_query($conn, "SELECT assigned_to u, COALESCE(reviewed_at, submitted_at) d FROM tasks WHERE project_id IN (" . implode(',', $ids) . ") AND status = 'Approved' AND COALESCE(reviewed_at, submitted_at) BETWEEN '$from' AND '$to 23:59:59'");
    while ($r && ($x = mysqli_fetch_assoc($r))) { $w = date('o-\WW', strtotime($x['d'])); $weeks[$w] = true; $empTrend[(int) $x['u']][$w] = ($empTrend[(int) $x['u']][$w] ?? 0) + 1; }
    ksort($weeks); uasort($empTrend, function ($a, $b) { return array_sum($b) <=> array_sum($a); }); $empTrend = array_slice($empTrend, 0, 5, true);
}

/* ------------------------------------------------------------------ management answers (4.11) */
$name = function ($pid) use ($T) { return $T[$pid]['t']['project_name']; };
$top3 = array_slice($E, 0, 3, true); $topD = array_key_first($D);
$prior = [];
foreach ($risk as $pid => $x) { foreach (array_slice($x['c']['recommendations'], 0, 1) as $r) { $prior[] = $x['t']['project_name'] . ' (' . $x['c']['status'] . '): ' . $r; } }
$Q = [
    ['Are we achieving our targets?', count($T) ? $count['Achieved'] . ' of ' . count($T) . ' target(s) achieved; ' . $count['On Track'] . ' on track; ' . count($risk) . ' need attention (' . $count['At Risk'] . ' at risk, ' . $count['Behind Schedule'] . ' behind, ' . $count['Expired'] . ' expired).' : 'No target with a measurement in this selection.'],
    ['How far have we progressed?', $avgPct !== null ? 'On average ' . $avgPct . '% achieved' . ($avgExp !== null ? ', against ' . $avgExp . '% expected by now (time elapsed).' : '.') : '—'],
    ['Are we progressing fast enough to meet the deadlines?', ($fast || $slow) ? count($fast) . ' target(s) will reach their value by the deadline at the current pace; ' . count($slow) . ' will not' . ($slow ? ': ' . implode(', ', array_map($name, array_slice($slow, 0, 5))) . '.' : '.') : 'Not enough history to forecast yet.'],
    ['Which targets are at risk?', $risk ? implode('; ', array_map(function ($x) { return $x['t']['project_name'] . ' — ' . $x['c']['status'] . ' (' . ($x['c']['pct'] ?? 0) . '%)'; }, array_slice($risk, 0, 6, true))) . '.' : 'None.'],
    ['What is preventing us from achieving them?', $causes ? implode('; ', array_map(function ($k, $v) { return $k . ' (' . $v . ' target' . ($v > 1 ? 's' : '') . ')'; }, array_keys($causes), $causes)) . '.' : 'No blocking cause found.'],
    ['Which employees and teams are contributing most?', $top3 ? implode(', ', array_map(function ($e) use ($avg) { return $e['name'] . ' (score ' . $avg($e['scores']) . ', verified results on ' . $e['verified_on'] . ' target' . ($e['verified_on'] === 1 ? '' : 's') . ')'; }, $top3)) . ($topD ? '. Team: ' . $topD . ' (average score ' . $avg($D[$topD]['scores']) . ').' : '.') : '—'],
    ['Who is the best performer on each project?', implode('; ', array_filter(array_map(function ($x) { return $x['best'] ? $x['t']['project_name'] . ': ' . ($x['rec'] && $x['rec']['status'] === 'Confirmed' ? $x['rec']['who'] . ' (confirmed)' : $x['best']['name'] . ' (suggested, ' . $x['best']['score'] . ')') : null; }, $open))) ?: 'No verified contribution yet.'],
    ['What should management prioritize?', $prior ? implode(' ', array_map(function ($p, $i) { return ($i + 1) . '. ' . $p; }, array_slice($prior, 0, 5), array_keys(array_slice($prior, 0, 5)))) : 'Keep the current pace; no target needs intervention.'],
];

/* ------------------------------------------------------------------ tables */
$tb = [];
$tb['answers'] = ['Management answers', ['Question', 'Answer'], array_map(function ($q) { return [$q[0], $q[1]]; }, $Q)];
$tb['progress'] = ['Progress by target', ['Target', 'Status', 'Actual', 'Target value', 'Achieved', 'Expected now', 'Remaining', 'Days left', 'Needed / week', 'Forecast', 'Deadline performance'],
    array_map(function ($x) { $t = $x['t']; $c = $x['c']; $u = $t['unit'];
        $dp = $c['status'] === 'Achieved' ? ($x['achieved_at'] && $c['end'] ? (substr($x['achieved_at'], 0, 10) <= $c['end'] ? 'achieved ' . max(0, (int) round((strtotime($c['end']) - strtotime(substr($x['achieved_at'], 0, 10))) / 86400)) . ' day(s) early' : 'achieved late') : 'achieved')
            : ($c['status'] === 'Expired' ? 'expired ' . (int) round((strtotime(date('Y-m-d')) - strtotime($c['end'])) / 86400) . ' day(s) ago' : ($c['forecast_date'] && $c['end'] ? ($c['forecast_date'] <= $c['end'] ? 'on course' : 'forecast ' . (int) round((strtotime($c['forecast_date']) - strtotime($c['end'])) / 86400) . ' day(s) late') : '—'));
        return [$t['project_name'], $c['status'], tg_fmt($c['actual'], $u), tg_fmt($c['target'], $u), ($c['pct'] ?? 0) . '%', $c['kind'] === 'rate' ? '—' : ($c['expected_pct'] ?? '—') . '%', $c['kind'] === 'rate' ? '—' : tg_fmt($c['remaining'], $u), $c['days_left'] ?? '—',
            $c['need_per_day'] !== null ? tg_fmt($c['need_per_day'] * 7, $u) : '—', tg_fmt($c['forecast'], $u), $dp]; }, array_values($T))];
$tb['projects'] = ['Project performance', ['Target', 'Category', 'Owner', 'Progress', 'Milestones done', 'Late milestones', 'Task completion', 'Overdue tasks', 'Status'],
    array_map(function ($x) use ($users) { $t = $x['t']; return [$t['project_name'], $t['category'], $users[(int) $t['owner_id']] ?? '—', ($x['c']['pct'] ?? 0) . '%', $x['ms_done'] . ' / ' . count($x['ms']), $x['ms_late'], $x['tasks'] ? round(100 * $x['tasks_ok'] / $x['tasks']) . '% (' . $x['tasks_ok'] . '/' . $x['tasks'] . ')' : '—', $x['tasks_late'], $x['c']['status']]; }, array_values($T))];
$tb['delayed'] = ['Delayed activities', ['Target', 'Activity', 'Due', 'Responsible', 'Progress'], []];
foreach ($T as $x) { foreach ($x['ms'] as $m) { if ($m['late']) { $tb['delayed'][2][] = [$x['t']['project_name'], 'Milestone: ' . $m['title'], date('d M Y', strtotime($m['due_date'])), implode(', ', array_map(function ($i) use ($users) { return $users[(int) $i] ?? ''; }, array_filter(explode(',', (string) $m['owner_ids'])))) ?: '—', $m['progress'] . '%']; }
    foreach ($m['late_tasks'] as $lt) { $tb['delayed'][2][] = [$x['t']['project_name'], 'Task #' . $lt['id'] . ': ' . $lt['title'], date('d M Y', strtotime($lt['due_date'])), $lt['names'] ?: '—', $lt['status']]; } } }
$tb['employees'] = ['Individual contributions', ['Employee', 'Targets', 'Verified results on', 'Avg share of result', 'Tasks approved / assigned', 'Rejected', 'On time', 'Avg review', 'Milestones done', 'Avg score /100', 'Best performer (suggested / confirmed)'],
    array_map(function ($e) use ($avg) { return [$e['name'], $e['targets'], $e['verified_on'] . ' target(s)', $e['shares'] ? $avg($e['shares']) . '%' : '—', $e['approved'] . ' / ' . $e['tasks'], $e['rejected'], $e['dated'] ? round(100 * $e['on_time'] / $e['dated']) . '%' : '—',
        $e['reviews'] ? $avg($e['reviews']) : '—', $e['ms_done'] . ' / ' . $e['ms_owned'], $avg($e['scores']), $e['best'] . ' / ' . $e['confirmed']]; }, array_values($E))];
$tb['teams'] = ['Team contributions', ['Team (department)', 'People', 'Verified results', 'Tasks approved / assigned', 'On time', 'Avg score', 'Best performers'],
    array_map(function ($k, $d) use ($avg) { return [$k, $d['people'], $d['verified'], $d['approved'] . ' / ' . $d['tasks'], $d['dated'] ? round(100 * $d['on_time'] / $d['dated']) . '%' : '—', $avg($d['scores']), $d['best']]; }, array_keys($D), $D)];
$tb['best'] = ['Best performers by target', ['Target', 'Suggested', 'Score', 'Evidence', 'Management decision'],
    array_map(function ($x) { $b = $x['best']; return [$x['t']['project_name'], $b['name'] ?? '—', $b['score'] ?? '—', $b ? tg_fmt($b['result'], $x['t']['unit']) . ($b['share'] !== null ? ' (' . $b['share'] . '% of the result)' : '') . '; ' . $b['approved'] . ' task(s) approved' . ($b['dated'] ? ', ' . $b['on_time'] . '/' . $b['dated'] . ' on time' : '') : '—',
        $x['rec'] ? $x['rec']['status'] . ': ' . $x['rec']['who'] . ' (' . date('d M Y', strtotime($x['rec']['decided_at'])) . ')' : 'Waiting for review']; }, array_values($T))];
$tb['achievements'] = ['Verified achievements', ['Employee', 'Target', 'Verified result', 'Share'], []];
foreach ($E as $e) { foreach ($e['results'] as [$tn, $v, $sh]) { $tb['achievements'][2][] = [$e['name'], $tn, $v, $sh !== null ? $sh . '%' : '—']; } }

/* ------------------------------------------------------------------ exports */
$flt = [['Period', date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to))]];
if ($F['ids']) { $flt[] = ['Targets', implode(', ', array_map(function ($i) use ($all) { return $all[$i] ?? $i; }, $F['ids']))]; }
if ($F['emp']) { $flt[] = ['Employee', $users[$F['emp']] ?? '#' . $F['emp']]; }
if ($F['dept']) { $flt[] = ['Team', $depts[$F['dept']] ?? '#' . $F['dept']]; }
if ($F['cat']) { $flt[] = ['Category', $F['cat']]; }
if ($F['status']) { $flt[] = ['Status', $F['status']]; }
$flt[] = ['Prepared by', (string) ($_SESSION['user_name'] ?? '')];
$summary = [['Targets', count($T)], ['Active', $active], ['Achieved', $count['Achieved']], ['On track', $count['On Track']], ['At risk', $count['At Risk']], ['Behind schedule', $count['Behind Schedule']], ['Expired', $count['Expired']],
    ['Average achieved', $avgPct !== null ? $avgPct . '%' : '—'], ['Average expected', $avgExp !== null ? $avgExp . '%' : '—']];
if (($_GET['export'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/../../includes/xlsx_writer.php';
    $sh = [xw_table_sheet('Summary', $flt, ['Figure', 'Value'], $summary)];
    foreach ($tb as $x) { $sh[] = xw_table_sheet(mb_substr($x[0], 0, 31), $flt, $x[1], $x[2]); }
    $sh[] = xw_table_sheet('Progress trend', $flt, ['Day', 'Average achieved %', 'Average expected %'], array_map(function ($d, $v) { return [$d, $v[0], $v[1]]; }, array_keys($trend), $trend));
    xw_send('rm-targets-analytics-' . date('Y-m-d') . '.xlsx', $sh);
}
if (($_GET['export'] ?? '') === 'pdf' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    an_render_pdf('RM Targets — Performance report', $flt, $summary, an_posted_charts(), array_map(function ($x) { return ['title' => $x[0], 'columns' => $x[1], 'rows' => $x[2]]; }, array_values($tb)), 'rm-targets-report-' . date('Y-m-d') . '.pdf');
}

/* ------------------------------------------------------------------ screen */
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
$qs = $_GET; unset($qs['export']);
$tbl = function (string $k) use ($tb) {
    [$t, $h, $r] = $tb[$k];
    echo '<div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-2">' . an_e($t) . '</h6><div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr>';
    foreach ($h as $c) { echo '<th class="text-nowrap">' . an_e($c) . '</th>'; } echo '</tr></thead><tbody>';
    foreach ($r as $row) { echo '<tr>'; foreach ($row as $c) { echo '<td>' . an_e($c) . '</td>'; } echo '</tr>'; }
    if (!$r) { echo '<tr><td colspan="' . count($h) . '" class="text-muted">Nothing for these filters.</td></tr>'; }
    echo '</tbody></table></div></div></div>';
};
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
    <div><h3 class="mb-0">RM Targets — Analytics</h3><div class="small text-muted">Targets with a measurement, calculated from verified records. Best performers are suggestions until management confirms them on the target page.</div></div>
    <a href="index.php" class="btn btn-outline-secondary btn-sm">All targets</a>
</div>
<form class="row g-1 align-items-end small mb-2">
    <div class="col-6 col-md-2"><label>From</label><input type="date" name="from" value="<?= an_e($from); ?>" class="form-control form-control-sm"></div>
    <div class="col-6 col-md-2"><label>To</label><input type="date" name="to" value="<?= an_e($to); ?>" class="form-control form-control-sm"></div>
    <div class="col-md-3"><label>Targets</label><select name="t[]" multiple size="1" class="form-select form-select-sm" title="Ctrl/Cmd + click for several"><?php foreach ($all as $i => $n) { ?><option value="<?= $i; ?>" <?= in_array($i, $F['ids'], true) ? 'selected' : ''; ?>><?= an_e($n); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Employee</label><select name="emp" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($users as $i => $n) { ?><option value="<?= $i; ?>" <?= $F['emp'] === $i ? 'selected' : ''; ?>><?= an_e($n); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Team</label><select name="dept" class="form-select form-select-sm"><option value="0">All</option><?php foreach ($depts as $i => $n) { ?><option value="<?= $i; ?>" <?= $F['dept'] === $i ? 'selected' : ''; ?>><?= an_e($n); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Category</label><select name="cat" class="form-select form-select-sm"><option value="">All</option><?php foreach (TG_CATEGORIES as $s) { ?><option <?= $F['cat'] === $s ? 'selected' : ''; ?>><?= an_e($s); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-2"><label>Status</label><select name="status" class="form-select form-select-sm"><option value="">All</option><?php foreach (TG_STATUSES as $s) { ?><option <?= $F['status'] === $s ? 'selected' : ''; ?>><?= $s; ?></option><?php } ?></select></div>
    <div class="col-6 col-md-1"><button class="btn btn-primary btn-sm w-100">Show</button></div>
    <div class="col-6 col-md-1"><a href="analytics.php" class="btn btn-outline-secondary btn-sm w-100">Reset</a></div>
</form>
<div class="d-flex flex-wrap gap-1 mb-3"><?php an_pdf_buttons(); ?><a class="btn btn-sm btn-outline-success" href="?<?= an_e(http_build_query($qs + ['export' => 'xlsx'])); ?>"><i class="bi bi-file-earmark-excel"></i> Excel workbook</a>
    <span class="small text-muted align-self-center">Each chart has a JPG button; “Summary image” saves the figures and charts as one picture.</span></div>

<div class="row g-2 mb-3 ek-figs">
<?php foreach ([['Active targets', $active], ['Achieved', $count['Achieved']], ['On track', $count['On Track']], ['At risk', $count['At Risk']], ['Behind schedule', $count['Behind Schedule']], ['Expired', $count['Expired']], ['Average achieved', $avgPct !== null ? $avgPct . '%' : '—'], ['Average expected', $avgExp !== null ? $avgExp . '%' : '—']] as [$l, $v]) { ?>
    <div class="col-6 col-md-3 col-xl"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-muted"><?= an_e($l); ?></div><div class="fs-5 fw-bold"><?= an_e($v); ?></div></div></div></div>
<?php } ?>
</div>
<div class="card border-0 shadow-sm mb-3" style="border-left:4px solid #1E2FE0 !important"><div class="card-body"><h6 class="mb-2">Management answers</h6>
<?php foreach ($Q as $i => [$q, $a]) { ?><div class="small py-1 border-bottom"><b><?= $i + 1; ?>. <?= an_e($q); ?></b><div><?= an_e($a); ?></div></div><?php } ?>
</div></div>

<h5>Progress</h5>
<div class="row g-3 mb-3">
    <div class="col-xl-7"><?php an_chart_card('tgPct', 'Achieved vs expected by target', '% of the target value', 300); ?></div>
    <div class="col-xl-5"><?php an_chart_card('tgStatus', 'Targets by status', '', 300); ?></div>
    <div class="col-xl-12"><?php an_chart_card('tgTrend', 'Historical progress', 'average achieved % vs average expected %, per day', 260); ?></div>
</div>
<?php $tbl('progress'); ?>
<h5>Project performance</h5>
<div class="row g-3 mb-3"><div class="col-12"><?php an_chart_card('tgDone', 'Milestone and task completion by target', '%', 280); ?></div></div>
<?php $tbl('projects'); $tbl('delayed'); ?>
<h5>Employees and teams</h5>
<div class="row g-3 mb-3">
    <div class="col-xl-6"><?php an_chart_card('tgEmp', 'Average performance score by employee', 'out of 100 (verified results, quality, timeliness, responsibility)', 300); ?></div>
    <div class="col-xl-6"><?php an_chart_card('tgEmpTrend', 'Employee trend', 'approved target tasks per week (top 5)', 300); ?></div>
</div>
<?php $tbl('best'); $tbl('employees'); $tbl('teams'); $tbl('achievements');
$js = ['names' => array_map(function ($x) { return mb_strimwidth($x['t']['project_name'], 0, 28, '…'); }, array_values($T)),
    'pct' => array_map(function ($x) { return $x['c']['pct'] !== null ? min(150, $x['c']['pct']) : 0; }, array_values($T)),
    'exp' => array_map(function ($x) { return $x['c']['kind'] === 'rate' ? null : $x['c']['expected_pct']; }, array_values($T)),
    'msPct' => array_map(function ($x) { return count($x['ms']) ? round(100 * $x['ms_done'] / count($x['ms'])) : null; }, array_values($T)),
    'tkPct' => array_map(function ($x) { return $x['tasks'] ? round(100 * $x['tasks_ok'] / $x['tasks']) : null; }, array_values($T)),
    'status' => [array_keys(array_filter($count)), array_values(array_filter($count))],
    'trend' => [array_keys($trend), array_column(array_values($trend), 0), array_column(array_values($trend), 1)],
    'emp' => [array_column(array_slice($E, 0, 12), 'name'), array_map(function ($e) use ($avg) { return $avg($e['scores']); }, array_values(array_slice($E, 0, 12)))],
    'weeks' => array_keys($weeks), 'empTrend' => array_map(function ($u, $w) use ($users, $weeks) { return ['label' => $users[$u] ?? '#' . $u, 'data' => array_map(function ($k) use ($w) { return $w[$k] ?? 0; }, array_keys($weeks))]; }, array_keys($empTrend), $empTrend)];
an_js(); ?>
<script>
(function () { if (typeof Chart === 'undefined') { return; } var D = <?= json_encode($js); ?>, pal = ['#1E2FE0', '#0FA968', '#E68A1C', '#7C5CE0', '#159AA8'];
    var bar = function (id, labels, sets, opt) { new Chart(document.getElementById(id), { type: 'bar', data: { labels: labels, datasets: sets }, options: Object.assign({ maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }, opt || {}) }); };
    bar('tgPct', D.names, [{ label: 'Achieved %', data: D.pct, backgroundColor: '#1E2FE0' }, { label: 'Expected by now %', data: D.exp, backgroundColor: '#C9CDD8' }]);
    var sc = { 'Not Started': '#8A90A3', 'On Track': '#0FA968', 'At Risk': '#E8590C', 'Behind Schedule': '#E24B4A', 'Achieved': '#1E2FE0', 'Expired': '#6B7287', 'Cancelled': '#C9CDD8' };
    new Chart(document.getElementById('tgStatus'), { type: 'doughnut', data: { labels: D.status[0], datasets: [{ data: D.status[1], backgroundColor: D.status[0].map(function (s) { return sc[s]; }) }] }, options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } } });
    new Chart(document.getElementById('tgTrend'), { type: 'line', data: { labels: D.trend[0], datasets: [{ label: 'Average achieved %', data: D.trend[1], borderColor: '#1E2FE0', backgroundColor: '#1E2FE0', tension: .2 }, { label: 'Average expected %', data: D.trend[2], borderColor: '#8A90A3', borderDash: [5, 4], pointRadius: 0 }] }, options: { maintainAspectRatio: false, scales: { y: { beginAtZero: true, suggestedMax: 100 } } } });
    bar('tgDone', D.names, [{ label: 'Milestones completed %', data: D.msPct, backgroundColor: '#7C5CE0' }, { label: 'Tasks approved %', data: D.tkPct, backgroundColor: '#0FA968' }], { scales: { y: { beginAtZero: true, max: 100 } } });
    bar('tgEmp', D.emp[0], [{ label: 'Average score', data: D.emp[1], backgroundColor: '#1E2FE0' }], { indexAxis: 'y', plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, max: 100 } } });
    new Chart(document.getElementById('tgEmpTrend'), { type: 'line', data: { labels: D.weeks, datasets: D.empTrend.map(function (s, i) { return { label: s.label, data: s.data, borderColor: pal[i % 5], backgroundColor: pal[i % 5], tension: .2 }; }) }, options: { maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } } });
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>