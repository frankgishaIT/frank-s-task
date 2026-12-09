<?php
/**
 * NEW FILE: modules/skillbank/service_skills.php — SERVICE-TO-SKILL MAPPING from the service side (Task 7.1).
 * Any service (new or old) can be linked to one or more SkillBank skills at any time; a skill created later can be linked to
 * existing services; requirements can change. Same data as the skill editor (no duplicate list). Change: skillbank.taxonomy.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_utilization.php';
sb_require($conn, 'view');
sku_ensure($conn);
$can = sbc($conn, 'taxonomy');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$can) { sb_go('service_skills.php', 'error', 'Only people who manage the skills taxonomy can change the mapping.'); }
    if (!sb_csrf_ok()) { sb_go('service_skills.php', 'error', 'The form expired.'); }
    $pid = (int) ($_POST['product'] ?? 0);
    if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM products WHERE id = $pid AND item_type = 'Service'"))) { sb_go('service_skills.php', 'error', 'Service not found.'); }
    [$a, $r] = sku_set_service_skills($conn, $pid, (array) ($_POST['skills'] ?? []), $SB_ME);
    try { sku_sync($conn); } catch (Throwable $e) { error_log('sku_sync: ' . $e->getMessage()); }
    sb_go('service_skills.php?product=' . $pid, 'success', ($a || $r) ? 'Saved' . ($a ? ' · added: ' . implode(', ', $a) : '') . ($r ? ' · removed: ' . implode(', ', $r) : '') . '. Skill-use records were updated.' : 'Nothing changed.');
}
$q = trim((string) ($_GET['q'] ?? '')); $only = $_GET['only'] ?? '';
$services = mysqli_fetch_all(mysqli_query($conn, "SELECT id, product_name, category, is_active FROM products WHERE item_type = 'Service'" . ($q !== '' ? " AND product_name LIKE '%" . mysqli_real_escape_string($conn, $q) . "%'" : '') . ' ORDER BY is_active DESC, product_name'), MYSQLI_ASSOC);
$skills = mysqli_fetch_all(mysqli_query($conn, 'SELECT s.id, s.name, s.product_ids, c.name category FROM sb_skills s LEFT JOIN sb_categories c ON c.id = s.category_id WHERE s.is_active = 1 ORDER BY c.name, s.name'), MYSQLI_ASSOC);
$bySvc = []; foreach ($skills as $s) { foreach (sb_ids($s['product_ids']) as $p) { $bySvc[$p][] = $s; } }
$use = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT product_id, COUNT(*) n FROM sb_skill_use WHERE status = 'Active' GROUP BY product_id"), MYSQLI_ASSOC) as $r) { $use[(int) $r['product_id']] = (int) $r['n']; }
if ($only === 'unmapped') { $services = array_values(array_filter($services, function ($s) use ($bySvc) { return empty($bySvc[(int) $s['id']]); })); }
$sel = (int) ($_GET['product'] ?? 0); $cur = null; foreach ($services as $s) { if ((int) $s['id'] === $sel) { $cur = $s; } }
if ($sel && !$cur) { $cur = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, product_name, category, is_active FROM products WHERE id = $sel AND item_type = 'Service'")); }
$cats = []; foreach ($skills as $s) { $cats[$s['category'] ?? 'Other'][] = $s; }
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'service_skills.php', 'Service skills', 'Which SkillBank skills each service needs. Used to recognise skills used at work and to check who may deliver a service.');
?>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . sb_e($_GET[$k]) . '</div>'; } } ?>
<div class="row g-3">
<div class="col-lg-7">
<form class="d-flex gap-1 mb-2 small"><input name="q" value="<?= sb_e($q); ?>" class="form-control form-control-sm" placeholder="Search a service" style="max-width:240px"><select name="only" class="form-select form-select-sm" style="max-width:200px"><option value="">All services</option><option value="unmapped" <?= $only === 'unmapped' ? 'selected' : ''; ?>>Without any skill</option></select><button class="btn btn-outline-secondary btn-sm">Filter</button></form>
<div class="sb-card p-0"><table class="table sb-tbl mb-0"><thead><tr><th>Service</th><th>Skills needed</th><th class="text-end">Skill-use records</th></tr></thead><tbody>
<?php foreach ($services as $s) { $m = $bySvc[(int) $s['id']] ?? []; ?>
<tr class="<?= $sel === (int) $s['id'] ? 'table-active' : ''; ?>"><td><a href="?product=<?= (int) $s['id']; ?><?= $q !== '' ? '&q=' . urlencode($q) : ''; ?>"><?= sb_e($s['product_name']); ?></a><?= (int) $s['is_active'] ? '' : ' <span class="sb-muted">(inactive)</span>'; ?><div class="sb-muted"><?= sb_e($s['category'] ?: ''); ?></div></td>
<td><?= $m ? implode(' ', array_map(function ($x) { return '<span class="sb-pill" style="background:#EEF1FF;color:#1E2FE0">' . sb_e($x['name']) . '</span>'; }, $m)) : '<span class="sb-muted">none yet</span>'; ?></td><td class="text-end"><?= $use[(int) $s['id']] ?? 0; ?></td></tr>
<?php } ?>
<?php if (!$services) { ?><tr><td colspan="3" class="sb-muted text-center py-3">No service.</td></tr><?php } ?>
</tbody></table></div>
</div>
<div class="col-lg-5">
<?php if ($cur) { $m = array_map(function ($x) { return (int) $x['id']; }, $bySvc[(int) $cur['id']] ?? []); ?>
<form method="post" class="sb-card sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="product" value="<?= (int) $cur['id']; ?>">
    <h6><?= sb_e($cur['product_name']); ?></h6>
    <div class="sb-muted mb-2">Tick the skills this service needs. A skill added later can be linked here at any time.</div>
    <div style="max-height:55vh;overflow:auto">
    <?php foreach ($cats as $cn => $list) { ?><div class="fw-semibold small mt-2"><?= sb_e($cn); ?></div><?php foreach ($list as $s) { ?><label class="d-block small"><input type="checkbox" name="skills[]" value="<?= (int) $s['id']; ?>" <?= in_array((int) $s['id'], $m, true) ? 'checked' : ''; ?> <?= $can ? '' : 'disabled'; ?>> <?= sb_e($s['name']); ?></label><?php } } ?>
    <?php if (!$skills) { ?><div class="sb-muted">No skill in the taxonomy yet (Taxonomy tab).</div><?php } ?>
    </div>
    <?php if ($can) { ?><button class="btn btn-primary btn-sm mt-2">Save the skills of this service</button><?php } else { ?><div class="sb-muted mt-2">Only people who manage the taxonomy can change this.</div><?php } ?>
</form>
<?php } else { ?><div class="sb-card small">Choose a service to see or change its skills. The same links appear on each skill in the Taxonomy.</div><?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>