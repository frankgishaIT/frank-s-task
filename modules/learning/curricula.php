<?php
/**
 * NEW FILE: modules/learning/curricula.php — CURRICULA & COVERAGE (spec 24, batch 62).
 * A curriculum = country, education system, name, version, its own hierarchy (which levels it uses, default
 * level → year → subject → unit → topic → lesson → objective) and its approval status: "aligned" (default) or
 * "approved" ONLY with the reference of the approval. Its tree is built here; coverage shows the topics / lessons /
 * objectives that already have published RM content, those in progress and those still missing.
 */
require __DIR__ . '/content_common.php';
if (!lcs_can($conn, 'courses') && !lcs_can($conn, 'content')) { lcs_deny(); }
$can = lcs_can($conn, 'courses') || lcs_can($conn, 'content');
$cid = (int) ($_GET['id'] ?? $_POST['curriculum_id'] ?? 0);
$self = 'curricula.php' . ($cid ? '?id=' . $cid : '');
$t = function (string $k, int $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go($self, 'error', 'The form expired.'); }
    if (!$can) { lcs_go($self, 'error', 'Not allowed.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = lc2_now();
    if ($do === 'cur_save') {
        $country = $t('country', 80); $name = $t('name', 160); if (mb_strlen($country) < 2 || mb_strlen($name) < 3) { lcs_go($self, 'error', 'Give the country and the curriculum name.'); }
        $sys = $t('education_system', 120); $ver = $t('version', 40); $notes = $t('notes', 2000);
        $kinds = implode(',', array_values(array_intersect(array_keys(LC2_NODE_KINDS), (array) ($_POST['kinds'] ?? [])))) ?: implode(',', array_keys(LC2_NODE_KINDS));
        $appr = ($_POST['approval_status'] ?? '') === 'approved' ? 'approved' : 'aligned'; $ref = $t('approval_ref', 200); $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['approved_on'] ?? '') ? $_POST['approved_on'] : null;
        if ($appr === 'approved' && mb_strlen($ref) < 3) { lcs_go($self, 'error', 'An approved curriculum needs the reference of the approval (document number, letter …). Otherwise keep "aligned".'); }
        if ($appr === 'aligned') { $ref = null; $on = null; }
        if ($cid) { $s = mysqli_prepare($conn, 'UPDATE lc_curricula SET country = ?, education_system = ?, name = ?, version = ?, kinds = ?, approval_status = ?, approval_ref = ?, approved_on = ?, notes = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'sssssssssi', $country, $sys, $name, $ver, $kinds, $appr, $ref, $on, $notes, $cid); mysqli_stmt_execute($s); }
        else { $s = mysqli_prepare($conn, 'INSERT INTO lc_curricula (country, education_system, name, version, kinds, approval_status, approval_ref, approved_on, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'sssssssssis', $country, $sys, $name, $ver, $kinds, $appr, $ref, $on, $notes, $LC2_ME, $now); mysqli_stmt_execute($s); $cid = (int) mysqli_insert_id($conn); }
        try { lc_audit($conn, 'curriculum_saved', 'curriculum', $cid, $name . ' · ' . $appr . ($ref ? ' ' . $ref : '')); } catch (Throwable $e) { }
        lcs_go('curricula.php?id=' . $cid, 'success', 'Curriculum saved.');
    }
    $cur = $cid ? lc2_curriculum($conn, $cid) : null;
    if (!$cur) { lcs_go('curricula.php', 'error', 'Curriculum not found.'); }
    if ($do === 'node_add' || $do === 'node_edit') {
        $name = $t('name', 200); if (mb_strlen($name) < 1) { lcs_go($self, 'error', 'Give the name.'); }
        $kind = in_array($_POST['kind'] ?? '', $cur['kind_list'], true) ? $_POST['kind'] : $cur['kind_list'][0];
        $pid = (int) ($_POST['parent_id'] ?? 0) ?: null; $code = $t('code', 40); $hrs = ($_POST['hours'] ?? '') === '' ? null : max(0, (float) $_POST['hours']); $sort = (int) ($_POST['sort'] ?? 0);
        if ($pid && !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_curriculum_nodes WHERE id = $pid AND curriculum_id = $cid"))) { lcs_go($self, 'error', 'Parent not found.'); }
        if ($do === 'node_add') { $s = mysqli_prepare($conn, 'INSERT INTO lc_curriculum_nodes (curriculum_id, parent_id, kind, code, name, hours, sort) VALUES (?, ?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'iisssdi', $cid, $pid, $kind, $code, $name, $hrs, $sort); }
        else { $nid = (int) $_POST['node_id']; $s = mysqli_prepare($conn, 'UPDATE lc_curriculum_nodes SET kind = ?, code = ?, name = ?, hours = ?, sort = ? WHERE id = ? AND curriculum_id = ?'); mysqli_stmt_bind_param($s, 'sssdiii', $kind, $code, $name, $hrs, $sort, $nid, $cid); }
        mysqli_stmt_execute($s); lcs_go($self . '#tree', 'success', 'Saved.');
    }
    if ($do === 'node_del') {
        $nid = (int) $_POST['node_id'];
        $used = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_curriculum_nodes WHERE parent_id = $nid"))[0] + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_lessons WHERE curriculum_node_id = $nid"))[0]
              + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_modules WHERE curriculum_node_id = $nid"))[0] + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_objectives WHERE curriculum_node_id = $nid"))[0];
        if ($used) { lcs_go($self . '#tree', 'error', 'This item has items under it or content mapped to it.'); }
        mysqli_query($conn, "DELETE FROM lc_curriculum_nodes WHERE id = $nid AND curriculum_id = $cid"); lcs_go($self . '#tree', 'success', 'Removed.');
    }
}
$list = mysqli_fetch_all(mysqli_query($conn, 'SELECT c.*, (SELECT COUNT(*) FROM lc_curriculum_nodes n WHERE n.curriculum_id = c.id) nodes, (SELECT COUNT(*) FROM lc_courses x WHERE x.curriculum_id = c.id) courses FROM lc_curricula c ORDER BY c.country, c.name'), MYSQLI_ASSOC);
$cur = $cid ? lc2_curriculum($conn, $cid) : null;
$nodes = $cur ? lc2_nodes($conn, $cid) : [];
$cov = $cur ? lc2_coverage($conn, $cid) : null;
$mapped = [];
if ($cur) { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT l.curriculum_node_id n, COUNT(*) c, SUM(l.published_json IS NOT NULL) p FROM lc_lessons l JOIN lc_curriculum_nodes cn ON cn.id = l.curriculum_node_id WHERE cn.curriculum_id = $cid GROUP BY l.curriculum_node_id"), MYSQLI_ASSOC) as $r) { $mapped[(int) $r['n']] = [(int) $r['c'], (int) $r['p']]; } }
$childKind = function (?array $n) use ($cur): string { $ks = $cur['kind_list']; if (!$n) { return $ks[0]; } $i = array_search($n['kind'], $ks, true); return $ks[min(count($ks) - 1, ($i === false ? 0 : $i + 1))]; };
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'curricula.php');
?>
<div class="row g-3">
<div class="col-xl-4">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">Curricula</h6>
        <?php foreach ($list as $l) { ?><a href="?id=<?= (int) $l['id']; ?>" class="d-block border-bottom py-1 text-decoration-none <?= (int) $l['id'] === $cid ? 'fw-semibold' : ''; ?>"><?= lc2_e($l['country'] . ' · ' . $l['name']); ?><div class="text-muted"><?= $l['approval_status'] === 'approved' ? 'Approved (ref. ' . lc2_e($l['approval_ref']) . ')' : 'Aligned (not an official approval)'; ?> · <?= (int) $l['nodes']; ?> items · <?= (int) $l['courses']; ?> course(s)</div></a><?php } ?>
        <?php if (!$list) { ?><div class="text-muted">None yet. For Rwanda, start with the Rwanda Basic Education Curriculum (CBC).</div><?php } ?>
        <a href="curricula.php" class="btn btn-outline-primary btn-sm mt-2">+ New curriculum</a></div></div>
    <form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="cur_save"><input type="hidden" name="curriculum_id" value="<?= $cid; ?>">
        <h6 class="mb-1"><?= $cur ? 'Edit curriculum' : 'New curriculum'; ?></h6>
        <div class="row g-1"><div class="col-6"><input name="country" class="form-control form-control-sm" placeholder="Country" value="<?= lc2_e($cur['country'] ?? 'Rwanda'); ?>" required></div><div class="col-6"><input name="education_system" class="form-control form-control-sm" placeholder="Education system" value="<?= lc2_e($cur['education_system'] ?? ''); ?>"></div>
            <div class="col-8"><input name="name" class="form-control form-control-sm" placeholder="e.g. Rwanda Basic Education Curriculum (CBC)" value="<?= lc2_e($cur['name'] ?? ''); ?>" required></div><div class="col-4"><input name="version" class="form-control form-control-sm" placeholder="Version / year" value="<?= lc2_e($cur['version'] ?? ''); ?>"></div>
            <div class="col-12"><div class="fw-semibold mt-1">Its levels (top to bottom)</div><?php foreach (LC2_NODE_KINDS as $k => $l) { ?><label class="me-2"><input type="checkbox" name="kinds[]" value="<?= $k; ?>" <?= !$cur || in_array($k, $cur['kind_list'], true) ? 'checked' : ''; ?>> <?= lc2_e($l); ?></label><?php } ?></div>
            <div class="col-12 mt-1"><label class="fw-semibold">Approval</label><select name="approval_status" class="form-select form-select-sm"><option value="aligned">Aligned with this curriculum (no official approval)</option><option value="approved" <?= ($cur['approval_status'] ?? '') === 'approved' ? 'selected' : ''; ?>>Officially approved — reference required</option></select></div>
            <div class="col-8"><input name="approval_ref" class="form-control form-control-sm" placeholder="Approval reference" value="<?= lc2_e($cur['approval_ref'] ?? ''); ?>"></div><div class="col-4"><input type="date" name="approved_on" class="form-control form-control-sm" value="<?= lc2_e($cur['approved_on'] ?? ''); ?>"></div>
            <div class="col-12"><textarea name="notes" rows="2" class="form-control form-control-sm" placeholder="Notes (documents used, link to the official curriculum …)"><?= lc2_e($cur['notes'] ?? ''); ?></textarea></div></div>
        <?php if ($can) { ?><button class="btn btn-primary btn-sm mt-2">Save</button><?php } ?>
        <?php if ($cur) { ?><div class="text-muted mt-2">Learners see: <i><?= lc2_e(lc2_curriculum_claim($cur)); ?></i></div><?php } ?></div></form>
</div>
<div class="col-xl-8">
<?php if ($cur) { ?>
    <div class="row g-2 mb-3"><?php foreach ([['Items in the curriculum', $cov['nodes']], ['Topics / lessons / objectives to cover', $cov['leaves']], ['With published RM content', $cov['covered'] . ($cov['pct'] !== null ? ' (' . $cov['pct'] . '%)' : '')], ['In progress (not yet published)', $cov['in_progress']], ['Missing', count($cov['missing'])], ['Recommended hours', $cov['hours'] ?: '—']] as [$l, $v]) { ?>
        <div class="col-6 col-md-4"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-muted"><?= lc2_e($l); ?></div><div class="fs-6 fw-bold"><?= lc2_e($v); ?></div></div></div></div><?php } ?></div>
    <div class="card border-0 shadow-sm mb-3" id="tree"><div class="card-body small"><h6 class="mb-1">Structure</h6><div class="text-muted mb-2"><?= lc2_e(implode(' → ', array_map(function ($k) { return LC2_NODE_KINDS[$k]; }, $cur['kind_list']))); ?>. Green = published RM content mapped, blue = content in progress.</div>
        <?php foreach ($nodes as $k => $n) { $m = $mapped[$k] ?? null; ?>
        <div class="d-flex justify-content-between align-items-start border-top py-1" style="padding-left:<?= 16 * (int) $n['depth']; ?>px"><span><span class="badge bg-light text-dark border"><?= lc2_e(LC2_NODE_KINDS[$n['kind']] ?? $n['kind']); ?></span> <?= lc2_e(($n['code'] ? $n['code'] . ' · ' : '') . $n['name']); ?><?= $n['hours'] ? ' <span class="text-muted">' . (float) $n['hours'] . ' h</span>' : ''; ?>
            <?= $m ? ($m[1] ? ' <span class="badge bg-success">' . $m[1] . ' published</span>' : ' <span class="badge bg-primary">' . $m[0] . ' in progress</span>') : ''; ?></span>
            <?php if ($can) { ?><span class="d-flex gap-2"><details><summary class="text-primary">+ under it</summary><form method="post" class="row g-1 mt-1" style="min-width:300px"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="node_add"><input type="hidden" name="curriculum_id" value="<?= $cid; ?>"><input type="hidden" name="parent_id" value="<?= $k; ?>">
                <div class="col-5"><select name="kind" class="form-select form-select-sm"><?php foreach ($cur['kind_list'] as $kk) { ?><option value="<?= $kk; ?>" <?= $kk === $childKind($n) ? 'selected' : ''; ?>><?= lc2_e(LC2_NODE_KINDS[$kk]); ?></option><?php } ?></select></div><div class="col-7"><input name="name" class="form-control form-control-sm" placeholder="Name" required></div>
                <div class="col-4"><input name="code" class="form-control form-control-sm" placeholder="Code"></div><div class="col-4"><input type="number" step="0.5" name="hours" class="form-control form-control-sm" placeholder="Hours"></div><div class="col-4"><button class="btn btn-outline-primary btn-sm w-100">Add</button></div></form></details>
                <details><summary class="text-muted">edit</summary><form method="post" class="row g-1 mt-1" style="min-width:300px"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="node_edit"><input type="hidden" name="curriculum_id" value="<?= $cid; ?>"><input type="hidden" name="node_id" value="<?= $k; ?>">
                <div class="col-5"><select name="kind" class="form-select form-select-sm"><?php foreach ($cur['kind_list'] as $kk) { ?><option value="<?= $kk; ?>" <?= $kk === $n['kind'] ? 'selected' : ''; ?>><?= lc2_e(LC2_NODE_KINDS[$kk]); ?></option><?php } ?></select></div><div class="col-7"><input name="name" class="form-control form-control-sm" value="<?= lc2_e($n['name']); ?>"></div>
                <div class="col-3"><input name="code" class="form-control form-control-sm" value="<?= lc2_e($n['code']); ?>"></div><div class="col-3"><input type="number" step="0.5" name="hours" class="form-control form-control-sm" value="<?= lc2_e($n['hours']); ?>"></div><div class="col-2"><input type="number" name="sort" class="form-control form-control-sm" value="<?= (int) $n['sort']; ?>"></div><div class="col-4"><button class="btn btn-outline-primary btn-sm w-100">Save</button></div></form>
                <form method="post" class="mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="curriculum_id" value="<?= $cid; ?>"><input type="hidden" name="node_id" value="<?= $k; ?>"><button name="do" value="node_del" class="btn btn-link btn-sm p-0 text-danger" onclick="return confirm('Remove?')">Remove</button></form></details></span><?php } ?>
        </div><?php } ?>
        <?php if (!$nodes) { ?><div class="text-muted">Empty. Start with the first <?= lc2_e(strtolower(LC2_NODE_KINDS[$cur['kind_list'][0]])); ?> (e.g. Primary).</div><?php } ?>
        <?php if ($can) { ?><form method="post" class="d-flex gap-1 mt-2"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="node_add"><input type="hidden" name="curriculum_id" value="<?= $cid; ?>"><input type="hidden" name="kind" value="<?= lc2_e($cur['kind_list'][0]); ?>"><input name="name" class="form-control form-control-sm" placeholder="New <?= lc2_e(strtolower(LC2_NODE_KINDS[$cur['kind_list'][0]])); ?> at the top" required><button class="btn btn-primary btn-sm text-nowrap">+ Add</button></form><?php } ?>
    </div></div>
    <?php if ($cov['missing']) { ?><div class="card border-0 shadow-sm"><div class="card-body small"><h6 class="mb-1">Missing content (<?= count($cov['missing']); ?>)</h6><div class="text-muted mb-1">Curriculum items no RM lesson is mapped to yet.</div>
        <?php foreach (array_slice($cov['missing'], 0, 200) as $n) { ?><div class="border-top py-1"><?= lc2_e($n['path']); ?></div><?php } ?></div></div><?php } ?>
<?php } else { ?><div class="card border-0 shadow-sm"><div class="card-body small text-muted">Choose a curriculum on the left, or create one. Its tree (years, subjects, units, topics, lessons, objectives) is built here, and lessons are then mapped to it from the lesson page.</div></div><?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>