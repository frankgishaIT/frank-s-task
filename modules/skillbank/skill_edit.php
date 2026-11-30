<?php
/** NEW FILE: modules/skillbank/skill_edit.php — add / edit a skill of the taxonomy (skillbank.taxonomy). */
require __DIR__ . '/common.php';
sb_require($conn, 'taxonomy');
$id = (int) ($_GET['id'] ?? 0);
$sk = $id ? sb_skill($conn, $id) : null;
if ($id && !$sk) { sb_go('skills.php', 'error', 'Skill not found.'); }
$cats = sb_categories($conn);
$services = mysqli_fetch_all(mysqli_query($conn, "SELECT id, product_name, item_type FROM products WHERE is_active = 1 ORDER BY (item_type = 'Service') DESC, product_name"), MYSQLI_ASSOC);
$courses = []; try { $courses = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, code, title, status FROM lc_courses ORDER BY title'), MYSQLI_ASSOC); } catch (Throwable $e) { }
$docs = []; try { $docs = mysqli_fetch_all(mysqli_query($conn, "SELECT id, title FROM lib_documents WHERE (deleted_at IS NULL) ORDER BY title"), MYSQLI_ASSOC); }
catch (Throwable $e) { try { $docs = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, title FROM lib_documents ORDER BY title'), MYSQLI_ASSOC); } catch (Throwable $e2) { } }
$v = $sk ?? ['name' => '', 'category_id' => (int) ($_GET['cat'] ?? 0), 'description' => '', 'required_level' => 2, 'methods' => 'practical', 'verification_req' => '', 'product_ids' => '',
    'applicable_tasks' => '', 'cert_required' => 0, 'reassess_months' => 0, 'expiry_months' => 0, 'course_ids' => '', 'library_ids' => '', 'is_active' => 1];
$meth = array_filter(explode(',', (string) $v['methods']));
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'skills.php', $sk ? 'Edit skill: ' . $sk['name'] : 'Add a skill');
?>
<form method="post" action="action.php" class="sb-form" style="max-width:980px"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="skill_save"><input type="hidden" name="id" value="<?= $id; ?>">
<div class="sb-card"><h6>The skill</h6><div class="row g-2">
    <div class="col-md-6"><label>Skill name *</label><input name="name" class="form-control" maxlength="120" required value="<?= sb_e($v['name']); ?>"></div>
    <div class="col-md-6"><label>Category / sub-category *</label><select name="category_id" class="form-select" required><option value="">Choose…</option>
        <?php foreach ($cats as $cid => $c) { ?><option value="<?= $cid; ?>"<?= (int) $v['category_id'] === $cid ? ' selected' : ''; ?>><?= sb_e(((int) $c['parent_id'] ? '   ↳ ' : '') . $c['name'] . ($c['effective_active'] ? '' : ' (inactive)')); ?></option><?php } ?></select></div>
    <div class="col-12"><label>Description (what the skill means at RISE MOTIVE)</label><textarea name="description" class="form-control" rows="2"><?= sb_e($v['description']); ?></textarea></div>
    <div class="col-md-4"><label>Required proficiency level *</label><?= sb_level_select('required_level', (int) $v['required_level'], false); ?>
        <div class="sb-muted">Verified below this level = "Partially Verified".</div></div>
    <div class="col-md-8"><label>Applicable tasks / work (free text)</label><input name="applicable_tasks" class="form-control" maxlength="300" value="<?= sb_e($v['applicable_tasks']); ?>" placeholder="e.g. company registration, tax declarations"></div>
</div></div>
<div class="sb-card"><h6>Assessment &amp; verification</h6><div class="row g-2">
    <div class="col-md-6"><label>Accepted assessment methods *</label><div class="d-flex flex-wrap gap-2">
        <?php foreach (SB_METHODS as $k => $l) { ?><div class="form-check small me-2"><input class="form-check-input" type="checkbox" name="methods[]" value="<?= $k; ?>" id="m<?= $k; ?>"<?= in_array($k, $meth, true) ? ' checked' : ''; ?>><label class="form-check-label" for="m<?= $k; ?>"><?= sb_e($l); ?></label></div><?php } ?></div></div>
    <div class="col-md-6"><label>Verification requirements (what the verifier must see)</label><textarea name="verification_req" class="form-control" rows="3"><?= sb_e($v['verification_req']); ?></textarea>
        <div class="sb-muted">Who may verify follows the category's rule.</div></div>
    <div class="col-md-4"><div class="form-check small mt-3"><input class="form-check-input" type="checkbox" name="cert_required" value="1" id="cr"<?= (int) $v['cert_required'] ? ' checked' : ''; ?>><label class="form-check-label" for="cr">Certification required (a certificate must be attached)</label></div></div>
    <div class="col-md-4"><label>Reassess every (months, 0 = never)</label><input type="number" min="0" max="120" name="reassess_months" class="form-control" value="<?= (int) $v['reassess_months']; ?>"></div>
    <div class="col-md-4"><label>Expires after (months, 0 = never)</label><input type="number" min="0" max="240" name="expiry_months" class="form-control" value="<?= (int) $v['expiry_months']; ?>">
        <div class="sb-muted">For certifications with a validity period.</div></div>
</div></div>
<div class="sb-card"><h6>Services, training material &amp; SOPs</h6><div class="row g-2">
    <div class="col-md-4"><label>RM Offerings that need this skill</label><select name="product_ids[]" class="form-select" multiple size="8"><?php $sel = sb_ids($v['product_ids']); foreach ($services as $p) { ?><option value="<?= (int) $p['id']; ?>"<?= in_array((int) $p['id'], $sel, true) ? ' selected' : ''; ?>><?= sb_e($p['product_name'] . ($p['item_type'] === 'Service' ? '' : ' (' . $p['item_type'] . ')')); ?></option><?php } ?></select>
        <div class="sb-muted">Used later to match tasks and customer requests to verified employees.</div></div>
    <div class="col-md-4"><label>RM Learning Centre courses</label><select name="course_ids[]" class="form-select" multiple size="8"><?php $sel = sb_ids($v['course_ids']); foreach ($courses as $c) { ?><option value="<?= (int) $c['id']; ?>"<?= in_array((int) $c['id'], $sel, true) ? ' selected' : ''; ?>><?= sb_e($c['code'] . ' · ' . $c['title']); ?></option><?php } ?></select>
        <?php if (!$courses) { ?><div class="sb-muted">No courses in the Learning Centre yet.</div><?php } ?></div>
    <div class="col-md-4"><label>Digital Library documents (SOPs, guides)</label><select name="library_ids[]" class="form-select" multiple size="8"><?php $sel = sb_ids($v['library_ids']); foreach ($docs as $d) { ?><option value="<?= (int) $d['id']; ?>"<?= in_array((int) $d['id'], $sel, true) ? ' selected' : ''; ?>><?= sb_e($d['title']); ?></option><?php } ?></select>
        <?php if (!$docs) { ?><div class="sb-muted">No Digital Library documents yet.</div><?php } ?></div>
    <div class="col-12 sb-muted">Hold Ctrl (Cmd on Mac) to choose several.</div>
</div></div>
<div class="d-flex gap-2 align-items-center mb-4">
    <div class="form-check small me-3"><input class="form-check-input" type="checkbox" name="is_active" value="1" id="ia"<?= (int) $v['is_active'] ? ' checked' : ''; ?>><label class="form-check-label" for="ia">Active (can be declared)</label></div>
    <button class="btn btn-primary btn-sm">Save skill</button><a href="skills.php" class="btn btn-link btn-sm">Cancel</a>
</div>
</form>
<?php include __DIR__ . '/../../includes/footer.php'; ?>