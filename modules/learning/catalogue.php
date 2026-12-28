<?php
/**
 * NEW FILE: modules/learning/catalogue.php — CATALOGUE (spec 24, batch 62): the category tree (unlimited levels;
 * started with the 18 proposed categories), education / professional levels, target learner groups, and programmes
 * (pathways and course collections across categories). Managed by people with learning.courses.
 */
require __DIR__ . '/content_common.php';
if (!lcs_can($conn, 'courses') && !lcs_can($conn, 'content')) { lcs_deny(); }
$can = lcs_can($conn, 'courses');
$t = function (string $k, int $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go('catalogue.php', 'error', 'The form expired.'); }
    if (!$can) { lcs_go('catalogue.php', 'error', 'Only people who manage courses change the catalogue.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = lc2_now(); $cats = lc2_categories($conn);
    if ($do === 'cat_add' || $do === 'cat_edit') {
        $name = $t('name', 150); $pid = (int) ($_POST['parent_id'] ?? 0) ?: null; $desc = $t('description', 400); $sort = (int) ($_POST['sort'] ?? 0);
        if (mb_strlen($name) < 2) { lcs_go('catalogue.php', 'error', 'Give the category a name.'); }
        if ($pid && !isset($cats[$pid])) { lcs_go('catalogue.php', 'error', 'Parent not found.'); }
        if ($do === 'cat_add') { $s = mysqli_prepare($conn, 'INSERT INTO lc_categories (parent_id, name, description, sort, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'issiis', $pid, $name, $desc, $sort, $LC2_ME, $now); }
        else { $cid = (int) $_POST['cat_id']; if ($pid && in_array($pid, lc2_category_descendants($cats, $cid), true)) { lcs_go('catalogue.php', 'error', 'A category cannot be moved under itself or one of its own subcategories.'); }
               $act = !empty($_POST['is_active']) ? 1 : 0; $s = mysqli_prepare($conn, 'UPDATE lc_categories SET parent_id = ?, name = ?, description = ?, sort = ?, is_active = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'issiii', $pid, $name, $desc, $sort, $act, $cid); }
        mysqli_stmt_execute($s); try { lc_audit($conn, $do, 'category', $do === 'cat_add' ? (int) mysqli_insert_id($conn) : (int) $_POST['cat_id'], $name); } catch (Throwable $e) { }
        lcs_go('catalogue.php?open=' . ($pid ?: (int) ($_POST['cat_id'] ?? 0)), 'success', 'Category saved.');
    }
    if ($do === 'cat_del') {
        $cid = (int) $_POST['cat_id'];
        $used = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_course_categories WHERE category_id = $cid"))[0] + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_categories WHERE parent_id = $cid"))[0];
        if ($used) { lcs_go('catalogue.php', 'error', 'This category has courses or subcategories: deactivate it instead.'); }
        mysqli_query($conn, "DELETE FROM lc_categories WHERE id = $cid"); lcs_go('catalogue.php', 'success', 'Deleted.');
    }
    if (in_array($do, ['level_add', 'aud_add'], true)) {
        $name = $t('name', 120); if (mb_strlen($name) < 2) { lcs_go('catalogue.php', 'error', 'Give the name.'); }
        $tbl = $do === 'level_add' ? 'lc_levels' : 'lc_audiences'; $sort = 1 + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(MAX(sort), 0) FROM $tbl"))[0];
        $s = mysqli_prepare($conn, "INSERT INTO $tbl (name, sort) VALUES (?, ?)"); mysqli_stmt_bind_param($s, 'si', $name, $sort); mysqli_stmt_execute($s); lcs_go('catalogue.php#levels', 'success', 'Added.');
    }
    if (in_array($do, ['level_toggle', 'aud_toggle'], true)) { $tbl = $do === 'level_toggle' ? 'lc_levels' : 'lc_audiences'; mysqli_query($conn, "UPDATE $tbl SET is_active = 1 - is_active WHERE id = " . (int) $_POST['row_id']); lcs_go('catalogue.php#levels', 'success', 'Changed.'); }
    if ($do === 'prog_add') {
        $name = $t('name', 150); $kind = in_array($_POST['kind'] ?? '', ['programme', 'pathway', 'collection'], true) ? $_POST['kind'] : 'programme'; $desc = $t('description', 2000);
        if (mb_strlen($name) < 3) { lcs_go('catalogue.php#programmes', 'error', 'Give the programme a name.'); }
        $s = mysqli_prepare($conn, 'INSERT INTO lc_programmes (name, kind, description, created_by, created_at) VALUES (?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'sssis', $name, $kind, $desc, $LC2_ME, $now); mysqli_stmt_execute($s);
        lcs_go('catalogue.php#programmes', 'success', 'Programme created: add its courses.');
    }
    if ($do === 'prog_course' || $do === 'prog_remove') {
        $pg = (int) $_POST['programme_id']; $co = (int) $_POST['course_id'];
        if ($do === 'prog_remove') { mysqli_query($conn, "DELETE FROM lc_programme_courses WHERE programme_id = $pg AND course_id = $co"); }
        elseif ($co) { $req = !empty($_POST['required']) ? 1 : 0; $sort = 1 + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(MAX(sort), 0) FROM lc_programme_courses WHERE programme_id = $pg"))[0]; mysqli_query($conn, "REPLACE INTO lc_programme_courses (programme_id, course_id, sort, required) VALUES ($pg, $co, $sort, $req)"); }
        lcs_go('catalogue.php#programmes', 'success', 'Programme updated.');
    }
    if ($do === 'prog_toggle') { mysqli_query($conn, 'UPDATE lc_programmes SET is_active = 1 - is_active WHERE id = ' . (int) $_POST['programme_id']); lcs_go('catalogue.php#programmes', 'success', 'Changed.'); }
}
$cats = lc2_categories($conn);
$use = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT category_id, COUNT(*) n FROM lc_course_categories GROUP BY category_id')) as $r) { $use[(int) $r[0]] = (int) $r[1]; }
$kids = []; foreach ($cats as $k => $x) { $kids[(int) ($x['parent_id'] ?? 0)][] = $k; }
$levels = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_levels ORDER BY sort'), MYSQLI_ASSOC); $auds = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_audiences ORDER BY sort'), MYSQLI_ASSOC);
$progs = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_programmes ORDER BY is_active DESC, name'), MYSQLI_ASSOC);
$pc = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT pc.*, c.title FROM lc_programme_courses pc JOIN lc_courses c ON c.id = pc.course_id ORDER BY pc.sort'), MYSQLI_ASSOC) as $r) { $pc[(int) $r['programme_id']][] = $r; }
$courses = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, code, title FROM lc_courses ORDER BY title'), MYSQLI_ASSOC);
$open = (int) ($_GET['open'] ?? 0);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'catalogue.php');
?>
<div class="row g-3">
<div class="col-xl-7"><div class="card border-0 shadow-sm"><div class="card-body small">
    <h6 class="mb-1">Categories</h6><div class="text-muted mb-2"><?= count(array_filter($cats, function ($c) { return !$c['parent_id']; })); ?> main categories, <?= count($cats); ?> in all. A course has one primary category and may have others.</div>
    <?php foreach ($kids[0] ?? [] as $k) { $x = $cats[$k]; ?>
    <details class="border rounded p-2 mb-1" <?= $open === $k || in_array($open, $kids[$k] ?? [], true) ? 'open' : ''; ?>><summary><b class="<?= $x['is_active'] ? '' : 'text-muted text-decoration-line-through'; ?>"><?= lc2_e($x['name']); ?></b> <span class="text-muted">· <?= count($kids[$k] ?? []); ?> subcategories<?= !empty($use[$k]) ? ' · ' . $use[$k] . ' course(s)' : ''; ?></span></summary>
        <div class="mt-1 ps-2"><?php $stack = $kids[$k] ?? []; foreach ($cats as $sk => $sx) { if ($sk === $k || !in_array($k, lc2_category_ancestors($cats, $sk), true)) { continue; } ?>
            <div class="d-flex justify-content-between border-top py-1" style="padding-left:<?= 12 * ((int) $sx['depth'] - 1); ?>px"><span class="<?= $sx['is_active'] ? '' : 'text-muted text-decoration-line-through'; ?>"><?= lc2_e($sx['name']); ?><?= !empty($use[$sk]) ? ' <span class="text-muted">· ' . $use[$sk] . '</span>' : ''; ?></span>
                <?php if ($can) { ?><details><summary class="text-muted">edit</summary><?= lc2_cat_form($sk, $sx, $cats); ?></details><?php } ?></div>
        <?php } ?>
        <?php if ($can) { ?><div class="d-flex gap-2 mt-1"><details><summary class="text-primary">+ subcategory</summary><form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="cat_add"><input type="hidden" name="parent_id" value="<?= $k; ?>"><input name="name" class="form-control form-control-sm" placeholder="Name" required><button class="btn btn-outline-primary btn-sm">Add</button></form></details>
            <details><summary class="text-muted">edit this category</summary><?= lc2_cat_form($k, $x, $cats); ?></details></div><?php } ?></div>
    </details>
    <?php } ?>
    <?php if ($can) { ?><form method="post" class="d-flex gap-1 mt-2"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="cat_add"><input name="name" class="form-control form-control-sm" placeholder="New main category" required><button class="btn btn-primary btn-sm text-nowrap">+ Main category</button></form><?php } ?>
</div></div></div>
<div class="col-xl-5">
    <div class="card border-0 shadow-sm mb-3" id="levels"><div class="card-body small"><div class="row">
        <?php foreach ([['Levels', $levels, 'level'], ['Target learners', $auds, 'aud']] as [$lbl, $rows, $k]) { ?><div class="col-md-6"><h6 class="mb-1"><?= $lbl; ?></h6>
            <?php foreach ($rows as $r) { ?><div class="d-flex justify-content-between"><span class="<?= $r['is_active'] ? '' : 'text-muted text-decoration-line-through'; ?>"><?= lc2_e($r['name']); ?></span><?php if ($can) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="row_id" value="<?= (int) $r['id']; ?>"><button name="do" value="<?= $k; ?>_toggle" class="btn btn-link btn-sm p-0"><?= $r['is_active'] ? 'hide' : 'show'; ?></button></form><?php } ?></div><?php } ?>
            <?php if ($can) { ?><form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="<?= $k; ?>_add"><input name="name" class="form-control form-control-sm" placeholder="Add" required><button class="btn btn-outline-primary btn-sm">+</button></form><?php } ?></div><?php } ?>
    </div></div></div>
    <div class="card border-0 shadow-sm" id="programmes"><div class="card-body small"><h6 class="mb-1">Programmes, pathways and collections</h6><div class="text-muted mb-2">Cut across categories: holiday programmes, bootcamps, corporate training, job readiness …</div>
        <?php foreach ($progs as $p) { ?><div class="border rounded p-2 mb-2 <?= $p['is_active'] ? '' : 'opacity-75'; ?>"><div class="d-flex justify-content-between"><b><?= lc2_e($p['name']); ?></b><span class="text-muted"><?= lc2_e($p['kind']); ?><?= $p['is_active'] ? '' : ' · hidden'; ?></span></div>
            <?php if ($p['description']) { ?><div class="text-muted"><?= lc2_e($p['description']); ?></div><?php } ?>
            <?php foreach ($pc[(int) $p['id']] ?? [] as $x) { ?><div class="d-flex justify-content-between border-top py-1"><span><?= lc2_e($x['title']); ?><?= (int) $x['required'] ? '' : ' <span class="text-muted">(optional)</span>'; ?></span><?php if ($can) { ?><form method="post"><?= lcs_csrf_field(); ?><input type="hidden" name="programme_id" value="<?= (int) $p['id']; ?>"><input type="hidden" name="course_id" value="<?= (int) $x['course_id']; ?>"><button name="do" value="prog_remove" class="btn btn-link btn-sm p-0 text-danger">remove</button></form><?php } ?></div><?php } ?>
            <?php if ($can) { ?><form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="prog_course"><input type="hidden" name="programme_id" value="<?= (int) $p['id']; ?>"><select name="course_id" class="form-select form-select-sm"><option value="">Add a course…</option><?php foreach ($courses as $co) { ?><option value="<?= (int) $co['id']; ?>"><?= lc2_e($co['title']); ?></option><?php } ?></select><label class="text-nowrap"><input type="checkbox" name="required" value="1" checked> required</label><button class="btn btn-outline-primary btn-sm">Add</button></form>
            <form method="post" class="mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="programme_id" value="<?= (int) $p['id']; ?>"><button name="do" value="prog_toggle" class="btn btn-link btn-sm p-0"><?= $p['is_active'] ? 'Hide' : 'Show'; ?></button></form><?php } ?></div><?php } ?>
        <?php if ($can) { ?><form method="post" class="row g-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="prog_add"><div class="col-8"><input name="name" class="form-control form-control-sm" placeholder="e.g. Digital Skills Bootcamp" required></div><div class="col-4"><select name="kind" class="form-select form-select-sm"><option value="programme">Programme</option><option value="pathway">Learning pathway</option><option value="collection">Collection</option></select></div>
            <div class="col-12"><input name="description" class="form-control form-control-sm" placeholder="Description"></div><div class="col-12"><button class="btn btn-primary btn-sm">Create</button></div></form><?php } ?>
    </div></div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php';

/** Edit form of one category. */
function lc2_cat_form(int $id, array $x, array $cats): string
{
    $o = '<option value="">— main category —</option>';
    $bad = lc2_category_descendants($cats, $id);
    foreach ($cats as $k => $c) { if (in_array($k, $bad, true)) { continue; } $o .= '<option value="' . $k . '"' . ((int) $x['parent_id'] === $k ? ' selected' : '') . '>' . str_repeat('— ', (int) $c['depth']) . lc2_e($c['name']) . '</option>'; }
    return '<form method="post" class="row g-1 mt-1" style="min-width:280px">' . lcs_csrf_field() . '<input type="hidden" name="do" value="cat_edit"><input type="hidden" name="cat_id" value="' . $id . '">'
        . '<div class="col-12"><input name="name" class="form-control form-control-sm" value="' . lc2_e($x['name']) . '"></div><div class="col-12"><select name="parent_id" class="form-select form-select-sm">' . $o . '</select></div>'
        . '<div class="col-12"><input name="description" class="form-control form-control-sm" value="' . lc2_e($x['description']) . '" placeholder="Description"></div>'
        . '<div class="col-4"><input type="number" name="sort" class="form-control form-control-sm" value="' . (int) $x['sort'] . '" title="Order"></div><div class="col-4"><label><input type="checkbox" name="is_active" value="1"' . ($x['is_active'] ? ' checked' : '') . '> active</label></div>'
        . '<div class="col-4"><button class="btn btn-outline-primary btn-sm w-100">Save</button></div></form>'
        . '<form method="post" class="mt-1">' . lcs_csrf_field() . '<input type="hidden" name="cat_id" value="' . $id . '"><button name="do" value="cat_del" class="btn btn-link btn-sm p-0 text-danger" onclick="return confirm(\'Delete this category?\')">Delete (only if unused)</button></form>';
}