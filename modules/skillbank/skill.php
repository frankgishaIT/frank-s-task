<?php
/** NEW FILE: modules/skillbank/skill.php — one skill of the taxonomy: definition, verification rule, services, training, and (skillbank.profiles) who has it. */
require __DIR__ . '/common.php';
sb_require($conn, 'view');
$sk = sb_skill($conn, (int) ($_GET['id'] ?? 0));
if (!$sk) { sb_go('skills.php', 'error', 'Skill not found.'); }
$sid = (int) $sk['id'];
$cats = sb_categories($conn);
$methods = array_filter(explode(',', (string) $sk['methods']));
$prods = sb_ids($sk['product_ids']) ? mysqli_fetch_all(mysqli_query($conn, 'SELECT id, product_name FROM products WHERE id IN (' . implode(',', sb_ids($sk['product_ids'])) . ') ORDER BY product_name'), MYSQLI_ASSOC) : [];
$courses = sb_courses($conn, sb_ids($sk['course_ids']));
$docs = sb_library_docs($conn, sb_ids($sk['library_ids']));
$holders = sbc($conn, 'profiles') ? mysqli_fetch_all(mysqli_query($conn, "SELECT ps.*, u.names FROM sb_person_skills ps JOIN users u ON u.id = ps.person_id
    WHERE ps.skill_id = $sid AND ps.person_type = 'employee' AND u.is_active = 1 ORDER BY CASE ps.status WHEN 'Workplace Proven' THEN 1 WHEN 'Verified' THEN 2 WHEN 'Partially Verified' THEN 3 WHEN 'Under Assessment' THEN 4 WHEN 'Declared' THEN 5 ELSE 6 END, u.names"), MYSQLI_ASSOC) : [];
$mine = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sb_person_skills WHERE person_type = 'employee' AND person_id = $SB_ME AND skill_id = $sid"));
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'skills.php', $sk['name'], ($cats[(int) $sk['category_id']]['path'] ?? '') . ((int) $sk['is_active'] ? '' : ' · inactive'));
?>
<div class="mb-2"><a href="skills.php" class="small text-decoration-none">← Skills taxonomy</a><?php if (sbc($conn, 'taxonomy')) { ?> · <a href="skill_edit.php?id=<?= $sid; ?>" class="small">Edit</a><?php } ?></div>
<div class="row g-3">
<div class="col-lg-7">
<div class="sb-card"><h6>Definition</h6>
    <div class="small mb-2"><?= $sk['description'] ? nl2br(sb_e($sk['description'])) : '<span class="sb-muted">No description.</span>'; ?></div>
    <table class="table sb-tbl mb-0">
        <tr><th style="width:38%">Required level</th><td><?= sb_level((int) $sk['required_level']); ?></td></tr>
        <tr><th>Assessment methods</th><td><?= sb_e(implode(', ', array_map(function ($k) { return SB_METHODS[$k] ?? $k; }, $methods)) ?: '—'); ?></td></tr>
        <tr><th>Verification requirements</th><td><?= $sk['verification_req'] ? nl2br(sb_e($sk['verification_req'])) : '—'; ?></td></tr>
        <tr><th>Who verifies</th><td><?= sb_e(SB_VERIFY_BY[$sk['verify_by']] ?? ''); ?></td></tr>
        <tr><th>Certification</th><td><?= (int) $sk['cert_required'] ? 'Required' : 'Not required'; ?></td></tr>
        <tr><th>Reassessment / expiry</th><td><?= (int) $sk['reassess_months'] ? 'every ' . (int) $sk['reassess_months'] . ' months' : 'no reassessment'; ?> · <?= (int) $sk['expiry_months'] ? 'valid ' . (int) $sk['expiry_months'] . ' months' : 'does not expire'; ?></td></tr>
        <tr><th>Applicable tasks</th><td><?= sb_e($sk['applicable_tasks'] ?: '—'); ?></td></tr>
        <tr><th>RM Offerings</th><td><?= $prods ? sb_e(implode(', ', array_column($prods, 'product_name'))) : '—'; ?></td></tr>
    </table>
</div>
<?php if (sbc($conn, 'profiles')) { ?>
<div class="sb-card"><h6>Employees with this skill <span class="sb-muted">(<?= count($holders); ?>)</span></h6>
<?php if (!$holders) { ?><div class="sb-muted">Nobody yet.</div><?php } ?>
<?php foreach ($holders as $h) { ?><div class="d-flex justify-content-between small border-bottom py-1"><a href="ps.php?id=<?= (int) $h['id']; ?>" class="text-decoration-none"><?= sb_e($h['names']); ?></a>
    <span><?= sb_pill($h['status']); ?> <span class="sb-muted"><?= sb_level($h['verified_level'] !== null ? (int) $h['verified_level'] : ($h['declared_level'] !== null ? (int) $h['declared_level'] : null)); ?></span></span></div><?php } ?>
</div><?php } ?>
</div>
<div class="col-lg-5">
<div class="sb-card"><h6>Training material &amp; SOPs</h6>
    <?php foreach ($courses as $co) { ?><div class="small"><i class="bi bi-mortarboard"></i> <a href="../learning/course.php?id=<?= (int) $co['id']; ?>"><?= sb_e($co['code'] . ' · ' . $co['title']); ?></a></div><?php } ?>
    <?php foreach ($docs as $d) { ?><div class="small"><i class="bi bi-journal-text"></i> <a href="../library/document.php?id=<?= (int) $d['id']; ?>"><?= sb_e($d['title']); ?></a></div><?php } ?>
    <?php if (!$courses && !$docs) { ?><div class="sb-muted">None linked yet.</div><?php } ?>
</div>
<div class="sb-card"><h6>Me</h6>
    <?php if ($mine) { ?><div class="small"><?= sb_pill($mine['status']); ?> <a href="ps.php?id=<?= (int) $mine['id']; ?>">open</a></div>
    <?php } elseif ((int) $sk['is_active']) { ?><div class="small">Not on your profile. <a href="profile.php">Declare it</a> if you have it.</div><?php } ?>
</div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>