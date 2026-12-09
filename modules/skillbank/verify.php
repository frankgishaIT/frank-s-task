<?php
/**
 * NEW FILE: modules/skillbank/verify.php — ASSESSMENT & VERIFICATION CENTRE.
 * Assessments waiting for an authorised verifier, assessments assigned to me, the queue of skills to assess
 * (declared, needing reassessment, expired, not verified) and employees' requests. One's own skills never appear as actionable.
 */
require __DIR__ . '/common.php';
if (!sbc($conn, 'assess') && !sbc($conn, 'verify') && !sbc($conn, 'audit')) { sb_require($conn, 'verify'); }
$names = sb_users($conn);
$cats = sb_categories($conn);
$me = $SB_ME;
$pend = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, ps.person_type, ps.person_id, ps.skill_id, ps.status, s.name skill, s.required_level, s.category_id, c.name category, c.verify_by, c.verifier_ids, ps.id psid
    FROM sb_assessments a JOIN sb_person_skills ps ON ps.id = a.person_skill_id JOIN sb_skills s ON s.id = ps.skill_id JOIN sb_categories c ON c.id = s.category_id
    WHERE a.verification = 'Pending' ORDER BY a.id"), MYSQLI_ASSOC);
$mine = mysqli_fetch_all(mysqli_query($conn, "SELECT ps.*, s.name skill FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id
    WHERE ps.status = 'Under Assessment' AND ps.assessor_id = $me AND NOT EXISTS (SELECT 1 FROM sb_assessments a WHERE a.person_skill_id = ps.id AND a.verification = 'Pending') ORDER BY ps.updated_at"), MYSQLI_ASSOC);
$reqs = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, s.name skill, ps.status ps_status, ps.person_type, ps.person_id FROM sb_requests r LEFT JOIN sb_person_skills ps ON ps.id = r.person_skill_id LEFT JOIN sb_skills s ON s.id = ps.skill_id
    WHERE r.status = 'Open' ORDER BY r.id"), MYSQLI_ASSOC);

// Queue of skills to assess (filterable, paginated)
$fs = (string) ($_GET['st'] ?? 'todo');
$stMap = ['todo' => "('Declared', 'Needs Reassessment', 'Expired', 'Not Verified')", 'Declared' => "('Declared')", 'Needs Reassessment' => "('Needs Reassessment')", 'Expired' => "('Expired')",
          'Not Verified' => "('Not Verified')", 'Under Assessment' => "('Under Assessment')"];
if (!isset($stMap[$fs])) { $fs = 'todo'; }
$where = "ps.status IN {$stMap[$fs]} AND ps.person_type = 'employee' AND u.is_active = 1";
$types = ''; $vals = [];
$fe = (int) ($_GET['emp'] ?? 0); if ($fe) { $where .= ' AND ps.person_id = ' . $fe; }
$fc = (int) ($_GET['cat'] ?? 0); if ($fc) { $where .= ' AND (s.category_id = ' . $fc . ' OR s.category_id IN (SELECT id FROM sb_categories WHERE parent_id = ' . $fc . '))'; }
$q = trim((string) ($_GET['q'] ?? '')); if ($q !== '') { $where .= ' AND (s.name LIKE ? OR u.names LIKE ?)'; $types = 'ss'; $vals = ["%$q%", "%$q%"]; }
$run = function (string $sql) use ($conn, $types, $vals) { $s = mysqli_prepare($conn, $sql); if ($types) { mysqli_stmt_bind_param($s, $types, ...$vals); } mysqli_stmt_execute($s); return mysqli_stmt_get_result($s); };
$from = "FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id JOIN users u ON u.id = ps.person_id WHERE $where";
$total = (int) mysqli_fetch_row($run("SELECT COUNT(*) $from"))[0];
[$page, $per, $off] = tk_paging($total);
[$col, $dir] = tk_sort(['since' => 'ps.updated_at', 'employee' => 'u.names', 'skill' => 's.name', 'status' => 'ps.status'], 'since');
$queue = mysqli_fetch_all($run("SELECT ps.*, s.name skill, s.category_id, u.names employee $from ORDER BY $col $dir LIMIT $per OFFSET $off"), MYSQLI_ASSOC);

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'verify.php', 'Verification Centre', 'Assess declared skills and approve verifications — never your own');
?>
<div class="row g-3">
<div class="col-xl-7">
<div class="sb-card"><h6>Waiting for verification <span class="sb-muted">(<?= count($pend); ?>)</span></h6>
<?php if (!$pend) { ?><div class="sb-muted">Nothing is waiting.</div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"><tr><th>Person</th><th>Skill</th><th>Assessment</th><th>Assessor</th><th></th></tr>
<?php foreach ($pend as $a) { $ps = $a + ['id' => $a['psid']]; [$can, $why] = sb_can_verify($conn, $me, $ps); ?>
    <tr><td><?= sb_e(sb_person_name($conn, $a['person_type'], (int) $a['person_id'])); ?></td><td><?= sb_e($a['skill']); ?><div class="sb-muted"><?= sb_e($a['category']); ?></div></td>
        <td class="small"><?= sb_e(SB_METHODS[$a['method']] ?? $a['method']); ?> · <b><?= sb_e($a['result']); ?></b><?= $a['level_awarded'] ? ' · ' . sb_level((int) $a['level_awarded']) : ''; ?><div class="sb-muted"><?= date('d M Y', strtotime($a['assessed_on'])); ?></div></td>
        <td class="small"><?= sb_e($names[(int) $a['assessed_by']] ?? '—'); ?></td>
        <td class="text-end"><?php if ($can) { ?><a href="ps.php?id=<?= (int) $a['psid']; ?>" class="btn btn-success btn-sm py-0">Review</a><?php } else { ?><span class="sb-muted" title="<?= sb_e($why); ?>">not yours to verify</span><?php } ?></td></tr>
<?php } ?></table></div><?php } ?>
</div>

<?php if ($mine) { ?>
<div class="sb-card"><h6>Assessments assigned to me <span class="sb-muted">(<?= count($mine); ?>)</span></h6>
<?php foreach ($mine as $r) { ?><div class="d-flex justify-content-between small border-bottom py-1"><span><?= sb_e(sb_person_name($conn, $r['person_type'], (int) $r['person_id'])); ?> — <b><?= sb_e($r['skill']); ?></b></span>
    <a href="ps.php?id=<?= (int) $r['id']; ?>" class="btn btn-primary btn-sm py-0">Record result</a></div><?php } ?>
</div><?php } ?>

<div class="sb-card"><h6>Skills to assess</h6>
<form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
    <select name="st" class="form-select form-select-sm" style="max-width:210px"><option value="todo"<?= $fs === 'todo' ? ' selected' : ''; ?>>All to assess</option>
        <?php foreach (['Declared', 'Needs Reassessment', 'Expired', 'Not Verified', 'Under Assessment'] as $s) { ?><option<?= $fs === $s ? ' selected' : ''; ?>><?= $s; ?></option><?php } ?></select>
    <select name="cat" class="form-select form-select-sm" style="max-width:200px"><option value="">All categories</option><?php foreach ($cats as $id => $c) { if (!(int) $c['parent_id']) { ?><option value="<?= $id; ?>"<?= $fc === $id ? ' selected' : ''; ?>><?= sb_e($c['name']); ?></option><?php } } ?></select>
    <select name="emp" class="form-select form-select-sm" style="max-width:190px"><option value="">All employees</option><?php foreach (sb_users($conn, true) as $id => $n) { ?><option value="<?= $id; ?>"<?= $fe === $id ? ' selected' : ''; ?>><?= sb_e($n); ?></option><?php } ?></select>
    <input name="q" value="<?= sb_e($q); ?>" class="form-control form-control-sm" style="max-width:160px" placeholder="Search">
    <button class="btn btn-outline-primary btn-sm">Filter</button></form>
<?php if (!$queue) { ?><div class="sb-muted text-center py-3">Nothing to assess with these filters.</div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"><tr><?= tk_th('Employee', 'employee'); ?><?= tk_th('Skill', 'skill'); ?><?= tk_th('Status', 'status'); ?><th>Declared</th><?= tk_th('Since', 'since'); ?><th></th></tr>
<?php foreach ($queue as $r) { $self = (int) $r['person_id'] === $me; ?>
    <tr><td><a href="profile.php?user=<?= (int) $r['person_id']; ?>" class="text-decoration-none"><?= sb_e($r['employee']); ?></a></td><td><?= sb_e($r['skill']); ?><div class="sb-muted"><?= sb_e($cats[(int) $r['category_id']]['path'] ?? ''); ?></div></td>
        <td><?= sb_pill($r['status']); ?></td><td class="small"><?= sb_level($r['declared_level'] !== null ? (int) $r['declared_level'] : null); ?></td>
        <td class="small text-nowrap"><?= $r['updated_at'] ? date('d M Y', strtotime($r['updated_at'])) : '—'; ?></td>
        <td class="text-end"><?= $self ? '<span class="sb-muted">your own</span>' : '<a href="ps.php?id=' . (int) $r['id'] . '" class="btn btn-outline-primary btn-sm py-0">Assess</a>'; ?></td></tr>
<?php } ?></table></div>
<?= tk_nav($total, $page, $per, 'skills'); ?><?php } ?>
</div>
</div>

<div class="col-xl-5">
<div class="sb-card"><h6>Requests (employees and RM Taskers) <span class="sb-muted">(<?= count($reqs); ?>)</span></h6>
<?php if (!$reqs) { ?><div class="sb-muted">No open requests.</div><?php } ?>
<?php foreach ($reqs as $r) { $self = (int) $r['user_id'] === $me; ?><div class="border-bottom py-2 small">
    <?php $isTk = ($r['person_type'] ?? '') === 'tasker'; // NEW: requests from RM Taskers (portal) ?>
    <div><b><?= sb_e($isTk ? sb_person_name($conn, 'tasker', (int) $r['person_id']) : ($names[(int) $r['user_id']] ?? '')); ?></b> · <?= $r['kind'] === 'assessment' ? 'asks for an assessment' : 'asks for a correction'; ?><?= $r['skill'] ? ' · ' . sb_e($r['skill']) : ''; ?>
        <span class="sb-muted">· <?= date('d M Y', strtotime($r['created_at'])); ?></span></div>
    <div><?= sb_e($r['body']); ?></div>
    <div class="mt-1"><?php if ($r['person_skill_id']) { ?><a href="ps.php?id=<?= (int) $r['person_skill_id']; ?>" class="me-2">open the skill</a><?php } ?><a href="<?= $isTk ? 'taskers.php?party=' . (int) $r['person_id'] : 'profile.php?user=' . (int) $r['user_id']; ?>">profile</a></div>
    <?php if (!$self) { ?>
    <form method="post" action="action.php" class="sb-form d-flex gap-1 mt-1"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="request_answer"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>">
        <input name="response" class="form-control" placeholder="Answer to the employee" required maxlength="1500">
        <select name="status" class="form-select" style="max-width:110px"><option>Resolved</option><option>Rejected</option></select><button class="btn btn-outline-primary btn-sm">Send</button></form>
    <?php } else { ?><div class="sb-muted">Your own request — someone else answers it.</div><?php } ?>
</div><?php } ?>
</div>
<div class="sb-card sb-legend"><b>How verification works.</b> An assessor records the assessment (method, result, level, evidence). An authorised verifier — according to the
    category's rule — approves it: Passed at or above the required level → <b>Verified</b>; partially passed or below the required level → <b>Partially Verified</b>;
    not passed → <b>Not Verified</b>. A verified skill demonstrated through actual work can become <b>Workplace Proven</b>. Reassessment and expiry dates move skills to
    <b>Needs Reassessment</b> / <b>Expired</b> automatically.</div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>