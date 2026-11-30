<?php
/**
 * NEW FILE: modules/skillbank/skills.php — SKILLS TAXONOMY & COMPETENCY FRAMEWORK.
 * Everyone with SkillBank access can read it (so they know what to declare); skillbank.taxonomy edits it:
 * categories and sub-categories (order, active, who verifies), skills (required level, assessment method,
 * verification requirements, services, certification, reassessment, training material / SOPs).
 */
require __DIR__ . '/common.php';
sb_require($conn, 'view');
$edit = sbc($conn, 'taxonomy');
$cats = sb_categories($conn);
$users = sb_users($conn, true);

$where = ['1 = 1']; $types = ''; $vals = [];
$fc = (int) ($_GET['cat'] ?? 0);
if ($fc && isset($cats[$fc])) {
    $ids = [$fc]; foreach ($cats as $id => $c) { if ((int) $c['parent_id'] === $fc) { $ids[] = $id; } }
    $where[] = 's.category_id IN (' . implode(',', $ids) . ')';
}
$q = trim((string) ($_GET['q'] ?? ''));
if ($q !== '') { $where[] = '(s.name LIKE ? OR s.description LIKE ?)'; $types .= 'ss'; $vals[] = "%$q%"; $vals[] = "%$q%"; }
$fa = (string) ($_GET['active'] ?? '1');
if ($fa === '1') { $where[] = 's.is_active = 1'; } elseif ($fa === '0') { $where[] = 's.is_active = 0'; }
$W = implode(' AND ', $where);
$run = function (string $sql) use ($conn, $types, $vals) { $s = mysqli_prepare($conn, $sql); if ($types) { mysqli_stmt_bind_param($s, $types, ...$vals); } mysqli_stmt_execute($s); return mysqli_stmt_get_result($s); };
$total = (int) mysqli_fetch_row($run("SELECT COUNT(*) FROM sb_skills s WHERE $W"))[0];
[$page, $per, $off] = tk_paging($total);
[$col, $dir] = tk_sort(['name' => 's.name', 'level' => 's.required_level', 'holders' => 'confirmed'], 'name');
$rows = mysqli_fetch_all($run("SELECT s.*, (SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.skill_id = s.id AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven')) confirmed,
    (SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.skill_id = s.id) holders FROM sb_skills s WHERE $W ORDER BY $col $dir, s.name LIMIT $per OFFSET $off"), MYSQLI_ASSOC);

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'skills.php', 'Skills taxonomy', 'The competencies RISE MOTIVE needs, how each is assessed and who verifies it');
?>
<div class="row g-3">
<div class="col-lg-4">
    <div class="sb-card"><div class="d-flex justify-content-between align-items-center"><h6 class="mb-2">Categories</h6>
        <?php if ($edit) { ?><button class="btn btn-sm btn-outline-primary py-0" type="button" data-bs-toggle="collapse" data-bs-target="#catNew">+ Category</button><?php } ?></div>
    <?php if ($edit) { ?>
    <form id="catNew" class="collapse sb-form border rounded p-2 mb-2" method="post" action="action.php"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cat_save">
        <div class="mb-1"><label>Name</label><input name="name" class="form-control" maxlength="100" required></div>
        <div class="mb-1"><label>Sub-category of</label><select name="parent_id" class="form-select"><option value="">— (top-level category)</option>
            <?php foreach ($cats as $id => $c) { if (!(int) $c['parent_id']) { ?><option value="<?= $id; ?>"><?= sb_e($c['name']); ?></option><?php } } ?></select></div>
        <div class="mb-1"><label>Who verifies skills in it</label><select name="verify_by" class="form-select"><?php foreach (SB_VERIFY_BY as $k => $l) { ?><option value="<?= $k; ?>"<?= $k === 'supervisor' ? ' selected' : ''; ?>><?= sb_e($l); ?></option><?php } ?></select></div>
        <div class="mb-1"><label>Listed verifiers (for "listed"; also allowed under "supervisor")</label><select name="verifier_ids[]" class="form-select" multiple size="4"><?php foreach ($users as $id => $n) { ?><option value="<?= $id; ?>"><?= sb_e($n); ?></option><?php } ?></select></div>
        <div class="row g-1"><div class="col-6"><label>Order</label><input type="number" name="sort_order" class="form-control" value="100"></div></div>
        <button class="btn btn-primary btn-sm mt-2">Add category</button></form>
    <?php } ?>
    <div class="list-group list-group-flush">
    <?php foreach ($cats as $id => $c) { $sub = (int) $c['parent_id'] > 0; ?>
        <div class="list-group-item px-1 py-1 <?= $c['effective_active'] ? '' : 'opacity-50'; ?>">
            <div class="d-flex justify-content-between align-items-center gap-2">
                <a href="?cat=<?= $id; ?>" class="text-decoration-none small <?= $sub ? 'ps-3' : 'fw-semibold'; ?> <?= $fc === $id ? 'text-primary' : 'text-dark'; ?>"><?= $sub ? '↳ ' : ''; ?><?= sb_e($c['name']); ?></a>
                <span class="d-flex gap-1 align-items-center"><?php if (!(int) $c['is_active']) { ?><span class="sb-pill" style="background:#F1F2F6;color:#5B6275">inactive</span><?php } ?>
                <?php if ($edit) { ?><button class="btn btn-link btn-sm p-0 small" type="button" data-bs-toggle="collapse" data-bs-target="#cat<?= $id; ?>">edit</button><?php } ?></span>
            </div>
            <?php if ($edit) { ?>
            <form id="cat<?= $id; ?>" class="collapse sb-form border rounded p-2 mt-1" method="post" action="action.php"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cat_save"><input type="hidden" name="id" value="<?= $id; ?>">
                <div class="mb-1"><label>Name</label><input name="name" class="form-control" maxlength="100" value="<?= sb_e($c['name']); ?>" required></div>
                <div class="mb-1"><label>Sub-category of</label><select name="parent_id" class="form-select"><option value="">— (top-level category)</option>
                    <?php foreach ($cats as $pid => $p) { if (!(int) $p['parent_id'] && $pid !== $id) { ?><option value="<?= $pid; ?>"<?= (int) $c['parent_id'] === $pid ? ' selected' : ''; ?>><?= sb_e($p['name']); ?></option><?php } } ?></select></div>
                <div class="mb-1"><label>Who verifies skills in it</label><select name="verify_by" class="form-select"><?php foreach (SB_VERIFY_BY as $k => $l) { ?><option value="<?= $k; ?>"<?= $c['verify_by'] === $k ? ' selected' : ''; ?>><?= sb_e($l); ?></option><?php } ?></select></div>
                <div class="mb-1"><label>Listed verifiers</label><select name="verifier_ids[]" class="form-select" multiple size="4"><?php $vs = sb_ids($c['verifier_ids']); foreach ($users as $uid => $n) { ?><option value="<?= $uid; ?>"<?= in_array($uid, $vs, true) ? ' selected' : ''; ?>><?= sb_e($n); ?></option><?php } ?></select></div>
                <div class="row g-1 align-items-end"><div class="col-5"><label>Order</label><input type="number" name="sort_order" class="form-control" value="<?= (int) $c['sort_order']; ?>"></div>
                    <div class="col-7"><div class="form-check small"><input class="form-check-input" type="checkbox" name="is_active" value="1" id="ca<?= $id; ?>"<?= (int) $c['is_active'] ? ' checked' : ''; ?>><label class="form-check-label" for="ca<?= $id; ?>">Active</label></div></div></div>
                <button class="btn btn-primary btn-sm mt-2">Save</button></form>
            <?php } ?>
        </div>
    <?php } ?>
    </div>
    <div class="sb-legend mt-2">A deactivated category hides its skills from new declarations; existing profile records are kept.</div></div>
</div>
<div class="col-lg-8">
    <div class="sb-card">
    <form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
        <?php if ($fc) { ?><input type="hidden" name="cat" value="<?= $fc; ?>"><?php } ?>
        <input name="q" value="<?= sb_e($q); ?>" class="form-control form-control-sm" style="max-width:220px" placeholder="Search skills">
        <select name="active" class="form-select form-select-sm" style="max-width:140px"><option value="1"<?= $fa === '1' ? ' selected' : ''; ?>>Active</option><option value="0"<?= $fa === '0' ? ' selected' : ''; ?>>Inactive</option><option value="all"<?= $fa === 'all' ? ' selected' : ''; ?>>All</option></select>
        <button class="btn btn-outline-primary btn-sm">Filter</button>
        <?php if ($fc) { ?><a href="skills.php" class="btn btn-link btn-sm">All categories</a><?php } ?>
        <?php if ($edit) { ?><a href="skill_edit.php<?= $fc ? '?cat=' . $fc : ''; ?>" class="btn btn-primary btn-sm ms-auto">+ Add skill</a><?php } ?>
    </form>
    <?php if (!$rows) { ?><div class="text-center text-muted small py-4"><?= $total === 0 && $q === '' && !$fc ? 'No skills defined yet.' . ($edit ? ' Start with "+ Add skill".' : ' Management adds them here.') : 'No skill matches these filters.'; ?></div>
    <?php } else { ?>
    <div class="table-responsive"><table class="table sb-tbl mb-0"><tr><?= tk_th('Skill', 'name'); ?><th>Category</th><?= tk_th('Required level', 'level'); ?><th>Assessed by</th><?= tk_th('Verified holders', 'holders', 'text-end'); ?><th></th></tr>
    <?php foreach ($rows as $s) { $m = array_filter(explode(',', (string) $s['methods'])); ?>
        <tr class="<?= (int) $s['is_active'] ? '' : 'opacity-50'; ?>"><td><a href="skill.php?id=<?= (int) $s['id']; ?>" class="fw-semibold text-decoration-none"><?= sb_e($s['name']); ?></a>
            <?php if ((int) $s['cert_required']) { ?> <span class="sb-pill" style="background:#FFF4D6;color:#6B4E00">certificate</span><?php } ?>
            <?php if ((int) $s['reassess_months']) { ?> <span class="sb-muted">↻ <?= (int) $s['reassess_months']; ?> mo</span><?php } ?></td>
            <td class="small"><?= sb_e($cats[(int) $s['category_id']]['path'] ?? '—'); ?></td><td><?= sb_level((int) $s['required_level']); ?></td>
            <td class="small"><?= sb_e(implode(', ', array_map(function ($k) { return SB_METHODS[$k] ?? $k; }, $m)) ?: '—'); ?></td>
            <td class="text-end"><?= (int) $s['confirmed']; ?> <span class="sb-muted">/ <?= (int) $s['holders']; ?> on profiles</span></td>
            <td class="text-end"><?php if ($edit) { ?><a href="skill_edit.php?id=<?= (int) $s['id']; ?>" class="btn btn-link btn-sm p-0">edit</a><?php } ?></td></tr>
    <?php } ?></table></div>
    <?= tk_nav($total, $page, $per, 'skills'); ?>
    <?php } ?>
    </div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>