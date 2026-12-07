<?php
/**
 * NEW FILE: modules/doc_templates/register.php — TEMPLATE REGISTER AND HEALTH CHECK (Task 4, spec 19).
 * Which approved template every generated document uses (module, moment, default, assignments per service / award /
 * course / branch), an automatic check of each template in force, and the fixes: assign a template to a course or a
 * branch, deactivate an outdated template, open a template to correct it. See includes/doc_health.php.
 */
require __DIR__ . '/common.php';
dt_require($conn, 'view');
require_once __DIR__ . '/../../includes/doc_health.php';
require_once __DIR__ . '/../../includes/staff_docs.php';
$reg = dh_register($conn);
$canManage = dtc($conn, 'manage');
$courses = []; try { $r = @mysqli_query($conn, 'SELECT id, code, title FROM lc_courses ORDER BY title'); $courses = $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { }
$branches = []; try { $r = @mysqli_query($conn, "SELECT id, name FROM branches ORDER BY name"); $branches = $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { }
$count = ['error' => 0, 'warn' => 0, 'ok' => 0]; foreach ($reg as $x) { $count[$x['level']]++; }
$pill = function (string $l) { return ['error' => '<span class="badge bg-danger">Needs action</span>', 'warn' => '<span class="badge bg-warning text-dark">Check</span>', 'ok' => '<span class="badge bg-success">OK</span>'][$l]; };
$icon = function (string $l) { return ['error' => '<i class="bi bi-x-circle-fill text-danger"></i>', 'warn' => '<i class="bi bi-exclamation-triangle-fill text-warning"></i>', 'info' => '<i class="bi bi-info-circle text-primary"></i>', 'ok' => '<i class="bi bi-check-circle-fill text-success"></i>'][$l] ?? ''; };
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
dt_head('Template register', 'Which approved template every generated document uses, and an automatic check of each one');
?>
<div class="d-flex flex-wrap gap-2 align-items-center mb-2">
    <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Templates</a>
    <span class="small"><?= $pill('ok'); ?> <?= $count['ok']; ?> · <?= $pill('warn'); ?> <?= $count['warn']; ?> · <?= $pill('error'); ?> <?= $count['error']; ?> document types</span>
</div>
<div class="dt-card p-0"><div class="table-responsive"><table class="table dt-tbl mb-0">
    <thead><tr><th>Document</th><th>Generated in / when</th><th>Template in force</th><th>Other assignments</th><th class="text-end">Issued (90 days)</th><th>Check</th></tr></thead>
    <tbody>
    <?php foreach ($reg as $type => $x) { $d = $x['default']; ?>
    <tr><td><a href="#t-<?= $type; ?>" class="fw-semibold text-decoration-none"><?= de_e($x['info']['label']); ?></a><?= $x['info']['legal'] ? ' <span class="badge bg-light text-dark border">legal</span>' : ''; ?></td>
        <td class="small"><?= de_e($x['usage'][0]); ?><div class="dt-muted"><?= de_e($x['usage'][1]); ?></div></td>
        <td class="small"><?= $d ? '<a href="edit.php?id=' . (int) $d['id'] . '">' . de_e($d['name']) . '</a> · v' . (int) $d['version'] : '<span class="text-danger">none active</span>'; ?></td>
        <td class="small"><?= count($x['assign']) ?: '—'; ?></td>
        <td class="text-end small"><?= $x['issued'] ? (int) $x['issued']['n'] . '<div class="dt-muted">last ' . de_e(substr((string) $x['issued']['last'], 0, 10)) . '</div>' : '0'; ?></td>
        <td><?= $pill($x['level']); ?></td></tr>
    <?php } ?>
    </tbody></table></div></div>

<?php foreach ($reg as $type => $x) { $d = $x['default']; $types = de_ctx_types($type); $activeOpts = $x['active']; ?>
<div class="dt-card" id="t-<?= $type; ?>">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2"><h6 class="mb-1"><?= de_e($x['info']['label']); ?> <?= $pill($x['level']); ?></h6>
        <span class="dt-muted"><?= de_e($x['usage'][0]); ?> · <?= de_e($x['usage'][1]); ?></span></div>
    <?php foreach ($x['issues'] as $is) { ?>
        <div class="small mb-1"><?= $icon($is[0]); ?> <?= de_e($is[1]); ?>
        <?php if (!empty($is[2]) && $canManage) { ?><form method="post" action="action.php" class="d-inline"><?= dt_csrf_field(); ?><input type="hidden" name="do" value="deactivate"><input type="hidden" name="id" value="<?= (int) $is[2]; ?>"><input type="hidden" name="back" value="register"><button class="btn btn-link btn-sm p-0 ms-1" onclick="return confirm('Deactivate this template? Documents already issued keep their version.');">Deactivate</button></form><?php } ?></div>
    <?php } ?>
    <?php foreach ($x['active'] as $t) { ?>
        <div class="mt-2 small fw-semibold"><a href="edit.php?id=<?= (int) $t['id']; ?>"><?= de_e($t['name']); ?></a> · v<?= (int) $t['version']; ?><?= $d && (int) $d['id'] === (int) $t['id'] ? ' <span class="badge" style="background:#EEF3FF;color:#1E2FE0">default</span>' : ''; ?>
            <a class="ms-2 fw-normal" href="preview.php?id=<?= (int) $t['id']; ?>&pdf=1" target="_blank">PDF preview with sample data</a></div>
        <?php foreach ($x['checks'][(int) $t['id']] ?? [] as $c) { ?><div class="small ms-3"><?= $icon($c[0]); ?> <?= de_e($c[1]); ?></div><?php } ?>
    <?php } ?>
    <div class="mt-2"><div class="small fw-semibold mb-1">Assignments</div>
    <table class="table dt-tbl mb-1"><tr><th>For</th><th>Which</th><th>Template</th><th></th></tr>
        <tr><td class="small">Default</td><td class="small">Every other case</td><td class="small"><?= $d ? de_e($d['name']) . ' · v' . (int) $d['version'] : '<span class="text-danger">none</span>'; ?></td><td></td></tr>
        <?php foreach ($x['assign'] as $a) { $tn = ''; foreach ($x['templates'] as $t) { if ((int) $t['id'] === $a[2]) { $tn = $t['name'] . ' (' . $t['status'] . ')'; } } ?>
        <tr><td class="small"><?= de_e($a[0]); ?></td><td class="small"><?= de_e($a[1]); ?></td><td class="small"><?= end($a) ? '' : '<i class="bi bi-x-circle-fill text-danger"></i> '; ?><?= de_e($tn ?: 'Template #' . $a[2] . ' (deleted)'); ?></td>
            <td class="text-end small"><?php if ($a[3]) { ?><a href="<?= de_e($a[3]); ?>">Change</a><?php } elseif ($a[4] && $canManage) { ?><form method="post" action="action.php" class="d-inline"><?= dt_csrf_field(); ?><input type="hidden" name="do" value="unassign"><input type="hidden" name="type" value="<?= $type; ?>"><input type="hidden" name="ctx" value="<?= de_e($a[4][0]); ?>"><input type="hidden" name="ctx_id" value="<?= (int) $a[4][1]; ?>"><button class="btn btn-link btn-sm p-0 text-danger">Remove</button></form><?php } ?></td></tr>
        <?php } ?>
    </table>
    <?php if ($canManage && $activeOpts) { ?>
    <form method="post" action="action.php" class="d-flex flex-wrap gap-2 align-items-center"><?= dt_csrf_field(); ?><input type="hidden" name="do" value="assign"><input type="hidden" name="type" value="<?= $type; ?>">
        <select name="ctx_key" class="form-select form-select-sm" style="max-width:260px" required><option value="">Assign a template to…</option>
            <?php if (in_array('course', $types, true)) { ?><optgroup label="Course"><?php foreach ($courses as $c) { ?><option value="course:<?= (int) $c['id']; ?>"><?= de_e($c['code'] . ' · ' . $c['title']); ?></option><?php } ?></optgroup><?php } ?>
            <?php if ($branches) { ?><optgroup label="Branch"><?php foreach ($branches as $b) { ?><option value="branch:<?= (int) $b['id']; ?>"><?= de_e($b['name']); ?></option><?php } ?></optgroup><?php } ?>
        </select>
        <select name="template_id" class="form-select form-select-sm" style="max-width:260px" required><?php foreach ($activeOpts as $t) { ?><option value="<?= (int) $t['id']; ?>"><?= de_e($t['name']); ?> · v<?= (int) $t['version']; ?></option><?php } ?></select>
        <button class="btn btn-sm btn-outline-primary">Assign</button>
        <span class="dt-muted"><?= $type === 'service_agreement' ? 'Per service: Agreements → Services.' : ($type === 'recognition' ? 'Per award: RM SkillBank → Award categories.' : ''); ?></span>
    </form>
    <?php } ?>
    </div>
</div>
<?php } ?>

<div class="dt-card"><h6>Official documents with a fixed layout</h6>
    <div class="dt-muted mb-1">These use the same RISE MOTIVE header (logo, TIN, website, address) and are made by MY MOTIVE directly, not from Document Templates.</div>
    <table class="table dt-tbl mb-0"><tr><th>Document</th><th>Where</th><th>Made by</th></tr>
    <?php foreach (dh_fixed() as $f) { ?><tr><td class="small fw-semibold"><?= de_e($f[0]); ?></td><td class="small"><?= de_e($f[1]); ?></td><td class="small dt-muted"><?= de_e($f[2]); ?></td></tr><?php } ?></table>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>