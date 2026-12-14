<?php
/**
 * NEW FILE (spec 22): modules/skillbank/analytics.php — RM SKILLBANK ANALYTICS (permission skillbank.profiles).
 *
 * From the skills catalogue, the skills each person registered, the assessments and the verification requests:
 *   skills in the catalogue and registered, verified / partly verified / workplace proven against declared or not yet
 *   verified, staff with registered skills, verification requests (pending, approved, rejected), skills by category,
 *   most registered skills, each employee's verification progress, skills registered and verified by month, and the
 *   gaps: skills nobody has verified, skills only one person has, reassessments due or expired.
 * Every figure is read from the records when the page opens; tables open the person or the skill.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/analytics_pages.php';
sb_require($conn, 'profiles');

$per = ap_period('12m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$who = in_array($_GET['who'] ?? '', ['employee', 'tasker', 'all'], true) ? $_GET['who'] : 'employee';
$catF = (int) ($_GET['cat'] ?? 0);
$cats = sb_categories($conn); if (!isset($cats[$catF])) { $catF = 0; }
$months = an_months($from, $to);
$today = date('Y-m-d');

$skills = []; foreach (an_rows($conn, 'SELECT id, name, category_id, is_active FROM sb_skills') as $s) { $skills[(int) $s['id']] = $s; }
$pw = $who === 'all' ? "ps.person_type IN ('employee', 'tasker')" : "ps.person_type = '" . $who . "'";
$rows = an_rows($conn, "SELECT ps.*, s.name sname, s.category_id, u.names uname, u.is_active uactive FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id
    LEFT JOIN users u ON u.id = ps.person_id AND ps.person_type = 'employee' WHERE $pw" . ($catF ? ' AND s.category_id = ' . $catF : ''));
$rows = array_values(array_filter($rows, function ($r) { return $r['person_type'] !== 'employee' || (int) $r['uactive'] === 1; }));   // people who left are not counted
$conf = SB_CONFIRMED;
$st = []; $people = []; $peopleConf = []; $bySkill = []; $byCat = []; $regM = array_fill_keys(array_keys($months), 0); $verM = $regM; $due = []; $regP = 0; $regPrev = 0;
foreach ($rows as $r) {
    $st[$r['status']] = ($st[$r['status']] ?? 0) + 1;
    $pk = $r['person_type'] . ':' . $r['person_id'];
    if (!isset($people[$pk])) { $people[$pk] = ['name' => $r['person_type'] === 'employee' ? ($r['uname'] ?: 'Employee #' . $r['person_id']) : ucfirst($r['person_type']) . ' #' . $r['person_id'], 'type' => $r['person_type'], 'id' => (int) $r['person_id'], 'n' => 0, 'ok' => 0, 'pending' => 0]; }
    $people[$pk]['n']++;
    $ok = in_array($r['status'], $conf, true);
    if ($ok) { $people[$pk]['ok']++; } elseif (in_array($r['status'], ['Declared', 'Under Assessment'], true)) { $people[$pk]['pending']++; }
    $sid = (int) $r['skill_id'];
    if (!isset($bySkill[$sid])) { $bySkill[$sid] = ['name' => $r['sname'], 'cat' => (int) $r['category_id'], 'n' => 0, 'ok' => 0]; }
    $bySkill[$sid]['n']++; if ($ok) { $bySkill[$sid]['ok']++; }
    $ck = $cats[(int) $r['category_id']]['name'] ?? 'No category';
    if (!isset($byCat[$ck])) { $byCat[$ck] = ['n' => 0, 'ok' => 0]; }
    $byCat[$ck]['n']++; if ($ok) { $byCat[$ck]['ok']++; }
    $dd = substr((string) $r['declared_at'], 0, 10); $vd = substr((string) $r['verified_at'], 0, 10);
    if ($dd >= $from && $dd <= $to) { $regP++; $ym = substr($dd, 0, 7); if (isset($regM[$ym])) { $regM[$ym]++; } }
    if ($dd >= $pf && $dd <= $pt) { $regPrev++; }
    if ($vd && $vd >= $from && $vd <= $to) { $ym = substr($vd, 0, 7); if (isset($verM[$ym])) { $verM[$ym]++; } }
    if ($r['status'] === 'Needs Reassessment' || $r['status'] === 'Expired' || ($r['next_reassess'] && $r['next_reassess'] <= date('Y-m-d', strtotime('+30 days')) && $ok) || ($r['expires_at'] && $r['expires_at'] <= date('Y-m-d', strtotime('+30 days')))) { $due[] = $r; }
}
uasort($bySkill, function ($a, $b) { return [$b['n'], $b['ok']] <=> [$a['n'], $a['ok']]; });
uasort($people, function ($a, $b) { return [$b['n'] ? $b['ok'] / $b['n'] : 0, $b['n']] <=> [$a['n'] ? $a['ok'] / $a['n'] : 0, $a['n']]; });
ksort($byCat);
$nConf = 0; foreach ($conf as $c) { $nConf += $st[$c] ?? 0; }
$total = count($rows);
// verification requests: every assessment sent for verification + every open request to be assessed
$ver = ['Pending' => 0, 'Approved' => 0, 'Rejected' => 0]; $verP = ['Pending' => 0, 'Approved' => 0, 'Rejected' => 0];
foreach (an_rows($conn, "SELECT a.verification, a.created_at, a.verified_at FROM sb_assessments a JOIN sb_person_skills ps ON ps.id = a.person_skill_id WHERE $pw") as $a) {
    $v = in_array($a['verification'], ['Approved', 'Rejected'], true) ? $a['verification'] : 'Pending';
    $ver[$v]++; $d = substr((string) ($v === 'Pending' ? $a['created_at'] : ($a['verified_at'] ?: $a['created_at'])), 0, 10); if ($d >= $from && $d <= $to) { $verP[$v]++; }
}
$openReq = (int) (an_rows($conn, "SELECT COUNT(*) n FROM sb_requests WHERE status = 'Open'")[0]['n'] ?? 0);
// gaps (employees)
$cap = sb_capability($conn);
$missing = array_values(array_filter($cap, function ($r) use ($catF) { return (int) $r['confirmed'] === 0 && (!$catF || (int) $r['category_id'] === $catF); }));
$single = array_values(array_filter($cap, function ($r) use ($catF) { return (int) $r['confirmed'] === 1 && (!$catF || (int) $r['category_id'] === $catF); }));
$catalogue = count(array_filter($skills, function ($s) use ($catF) { return (int) $s['is_active'] === 1 && (!$catF || (int) $s['category_id'] === $catF); }));

$tiles = [
    ['Skills in the catalogue', number_format($catalogue), count($bySkill) . ' registered by at least one person', 'skills.php'],
    ['Registered skills', number_format($total), 'skills declared by ' . count($people) . ' people'],
    ['Verified', number_format($nConf), $total ? round($nConf / $total * 100) . '% verified, partly verified or proven at work' : ''],
    ['Not yet verified', number_format($total - $nConf), ($st['Declared'] ?? 0) . ' declared · ' . ($st['Under Assessment'] ?? 0) . ' under assessment'],
    [$who === 'tasker' ? 'RM Taskers with skills' : 'Staff with registered skills', number_format(count($people)), count(array_filter($people, function ($p) { return $p['ok'] > 0; })) . ' with at least one verified', 'profiles.php'],
    ['Verification requests pending', number_format($ver['Pending'] + $openReq), $ver['Pending'] . ' assessments · ' . $openReq . ' requests', 'verify.php'],
    ['Approved / rejected', number_format($ver['Approved']) . ' / ' . number_format($ver['Rejected']), 'all time · ' . $verP['Approved'] . ' / ' . $verP['Rejected'] . ' in the period'],
    ['Registered in the period', number_format($regP), ap_change($regP, $regPrev)],
    ['Skills nobody has verified', number_format(count($missing)), 'skill gaps (employees)'],
    ['Reassessment due or expired', number_format(count($due)), 'within 30 days or past'],
];
$tPeople = ['title' => 'Verification progress by person', 'columns' => ['Person', 'Registered', 'Verified', 'Waiting', 'Progress'], 'num' => [false, true, true, true, true],
    'rows' => array_map(function ($p) { return [$p['type'] === 'employee' ? [$p['name'], 'profile.php?user=' . $p['id']] : $p['name'], $p['n'], $p['ok'], $p['pending'], $p['n'] ? round($p['ok'] / $p['n'] * 100) . '%' : '—']; }, array_values($people))];
$tTop = ['title' => 'Most registered skills', 'columns' => ['Skill', 'Category', 'People', 'Verified', 'Share verified'], 'num' => [false, false, true, true, true],
    'rows' => array_map(function ($sid, $s) use ($cats) { return [[$s['name'], 'skill.php?id=' . $sid], $cats[$s['cat']]['name'] ?? '—', $s['n'], $s['ok'], $s['n'] ? round($s['ok'] / $s['n'] * 100) . '%' : '—']; }, array_keys(array_slice($bySkill, 0, 20, true)), array_slice($bySkill, 0, 20, true))];
$tGap = ['title' => 'Skill gaps: nobody verified, or only one person', 'columns' => ['Skill', 'Category', 'Verified people', 'Declared, not verified'], 'num' => [false, false, true, true],
    'rows' => array_map(function ($r) use ($cats) { return [[$r['name'], 'skill.php?id=' . (int) $r['id']], $cats[(int) $r['category_id']]['name'] ?? '—', (int) $r['confirmed'], (int) $r['unconfirmed']]; }, array_merge($missing, $single))];
$tDue = ['title' => 'Reassessment due or expired', 'columns' => ['Person', 'Skill', 'Status', 'Reassess by', 'Expires'], 'num' => [false, false, false, false, false],
    'rows' => array_map(function ($r) { return [$r['person_type'] === 'employee' ? ($r['uname'] ?: '#' . $r['person_id']) : ucfirst($r['person_type']) . ' #' . $r['person_id'], $r['sname'], $r['status'], $r['next_reassess'] ? date('d M Y', strtotime($r['next_reassess'])) : '—', $r['expires_at'] ? date('d M Y', strtotime($r['expires_at'])) : '—']; }, array_slice($due, 0, 30))];

$order = ['Workplace Proven', 'Verified', 'Partially Verified', 'Under Assessment', 'Declared', 'Needs Reassessment', 'Not Verified', 'Expired'];
$stK = array_values(array_filter($order, function ($k) use ($st) { return !empty($st[$k]); }));
$D = ['months' => array_values($months), 'reg' => array_values($regM), 'ver' => array_values($verM),
    'st' => [$stK, array_map(function ($k) use ($st) { return $st[$k]; }, $stK)],
    'cat' => [array_keys($byCat), array_map(function ($c) { return $c['ok']; }, array_values($byCat)), array_map(function ($c) { return $c['n'] - $c['ok']; }, array_values($byCat))],
    'top' => [array_map(function ($s) { return $s['name']; }, array_slice(array_values($bySkill), 0, 10)), array_map(function ($s) { return $s['n']; }, array_slice(array_values($bySkill), 0, 10))],
    'vr' => [array_keys($ver), array_values($ver)]];

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'analytics.php', 'SkillBank analytics', 'What our people can do, what is verified, and where the gaps are');
ap_filters($per, ap_select('who', 'People', ['employee' => 'Employees', 'tasker' => 'RM Taskers', 'all' => 'Employees and RM Taskers'], $who === 'employee' ? '' : $who, 'Employees')
    . ap_select('cat', 'Category', array_map(function ($c) { return $c['path']; }, $cats), $catF ? (string) $catF : '', 'All categories'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('sbTrend', 'Skills registered and verified', 'by month', 280); ?></div>
    <div class="col-lg-4"><?php an_chart_card('sbSt', 'Verified and not yet verified', 'all registered skills', 280); ?></div>
    <div class="col-lg-7"><?php an_chart_card('sbCat', 'Skills by category', 'verified and not yet verified', 300); ?></div>
    <div class="col-lg-5"><?php an_chart_card('sbVr', 'Verification requests', 'pending, approved, rejected (all time)', 300); ?></div>
    <div class="col-12"><?php an_chart_card('sbTop', 'Most registered skills', 'number of people, top 10', 260); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-lg-6"><?php ap_table($tPeople); ?></div>
    <div class="col-lg-6"><?php ap_table($tTop); ?></div>
    <div class="col-lg-6"><?php ap_table($tGap); ?></div>
    <div class="col-lg-6"><?php ap_table($tDue); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apBar('sbTrend', D.months, [['Registered', D.reg, '#1E2FE0'], ['Verified', D.ver, '#0FA968']], 'n');
    apDonut('sbSt', D.st[0], D.st[1], 'n');
    apBar('sbCat', D.cat[0], [['Verified', D.cat[1], '#0FA968'], ['Not yet verified', D.cat[2], '#E8590C']], 'n', true);
    apDonut('sbVr', D.vr[0], D.vr[1], 'n');
    apHBar('sbTop', D.top[0], D.top[1], 'n', '#7C5CE0');
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>