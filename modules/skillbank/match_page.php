<?php
/**
 * NEW FILE: modules/skillbank/match_page.php — "Match employees" as a page (loaded by match.php when opened in the browser).
 * For the chosen skill(s): who holds them and how well they fit (same ranking as the Tasks form); when nobody holds them,
 * the employees best placed to learn them (workload, performance, leave) and the RM Taskers who have them; and the next steps.
 * Same access as match.php (Admins / Managers, or skillbank.profiles).
 */
if (!isset($skills, $priority)) { header('Location: match.php?view=page&skills=' . urlencode((string) ($_GET['skills'] ?? ''))); exit; } // opened directly
$skillIds = array_slice($skills, 0, 10);
$sk = $skillIds ? mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name, required_level FROM sb_skills WHERE id IN (' . implode(',', $skillIds) . ') ORDER BY name'), MYSQLI_ASSOC) : [];
$skillIds = array_map('intval', array_column($sk, 'id'));
$holders = $skillIds ? sbm_rank($conn, $skillIds, $priority) : [];
$learners = [];
if ($skillIds && !$holders) {
    $ids = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1 AND role IN ('Employee', 'Manager')"), MYSQLI_ASSOC), 'id'));
    $learners = $ids ? array_slice(sbm_rank($conn, $skillIds, $priority, $ids), 0, 8) : [];
}
$taskers = $skillIds ? mysqli_fetch_all(mysqli_query($conn, "SELECT ps.person_id party, ps.status, s.name skill, COALESCE(NULLIF(b.business_name, ''), b.name) pname
    FROM sb_person_skills ps JOIN sb_skills s ON s.id = ps.skill_id JOIN business_parties b ON b.id = ps.person_id
    WHERE ps.person_type = 'tasker' AND ps.skill_id IN (" . implode(',', $skillIds) . ") ORDER BY CASE WHEN ps.status IN ('" . implode("','", SB_CONFIRMED) . "') THEN 0 ELSE 1 END, pname"), MYSQLI_ASSOC) : [];
$names = implode(', ', array_column($sk, 'name'));
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, '', 'Match employees' . ($names !== '' ? ': ' . $names : ''), 'Who can do this work — ranked by verified skill, proven experience, performance, workload and leave');
?>
<div class="mb-2 small"><a href="javascript:history.back()" class="text-decoration-none">← Back</a><?php foreach ($sk as $s) { ?> · <a href="skill.php?id=<?= (int) $s['id']; ?>">Skill: <?= sb_e($s['name']); ?></a> <span class="sb-muted">(required <?= sb_e(SB_LEVELS[(int) $s['required_level']] ?? '—'); ?>)</span><?php } ?></div>
<?php if (!$sk) { ?>
<div class="sb-card"><div class="sb-muted">Skill not found. Choose one in the <a href="skills.php">Taxonomy</a>.</div></div>
<?php } else { ?>
<div class="row g-3">
<div class="col-lg-7">
<div class="sb-card"><h6>Employees with <?= count($sk) > 1 ? 'these skills' : 'this skill'; ?> <span class="sb-muted">(<?= count($holders); ?>)</span></h6>
<?php if ($holders) { echo sbm_rank_html($holders, '', 20); } else { ?>
    <div class="small mb-2" style="color:#8A4B00"><i class="bi bi-exclamation-triangle"></i> No employee has <?= count($sk) > 1 ? 'these skills' : 'this skill'; ?> on their SkillBank profile yet — not even declared.</div>
<?php } ?>
</div>
<?php if ($learners) { ?>
<div class="sb-card"><h6>Best placed to learn it</h6>
    <div class="sb-muted mb-1">Nobody holds it, so these employees are ranked on what can be known today: open workload, overdue work, task scores and leave. Train one or two, then assess and verify them.</div>
    <?= sbm_rank_html($learners, '', 8); ?>
</div>
<?php } ?>
</div>
<div class="col-lg-5">
<div class="sb-card"><h6>RM Taskers with <?= count($sk) > 1 ? 'these skills' : 'this skill'; ?> <span class="sb-muted">(<?= count($taskers); ?>)</span></h6>
<?php if (!$taskers) { ?><div class="sb-muted">No RM Tasker has it on their profile.</div><?php } ?>
<?php foreach ($taskers as $t) { ?><div class="d-flex justify-content-between small border-bottom py-1"><a href="taskers.php?party=<?= (int) $t['party']; ?>" class="text-decoration-none"><?= sb_e($t['pname']); ?></a><span><?= count($sk) > 1 ? '<span class="sb-muted">' . sb_e($t['skill']) . '</span> ' : ''; ?><?= sb_pill($t['status']); ?></span></div><?php } ?>
<?php if ($taskers) { ?><div class="sb-muted mt-1">Work can be delegated to a verified Tasker while employees are trained.</div><?php } ?>
</div>
<div class="sb-card"><h6>Next steps</h6>
<ul class="small mb-0 ps-3">
    <li>If someone already has the skill, record it on their profile: <?= sbc($conn, 'audit') ? '<a href="audit.php">Skills audit</a>' : 'ask them to declare it under <a href="profile.php">My skills</a>'; ?>, then assess and verify it.</li>
    <li>Link training to the skill on the <a href="skill.php?id=<?= (int) $sk[0]['id']; ?>">skill page</a> (courses, library documents) and assign it to the employees above.</li>
    <li>For urgent work, delegate to a verified RM Tasker or record an Unverified Assignment with supervision in Tasks.</li>
    <?php if (sbc($conn, 'recruit')) { ?><li>If the need keeps coming back, open a <a href="opportunities.php">recruitment opportunity</a> for it.</li><?php } ?>
</ul>
</div>
</div>
</div>
<?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>