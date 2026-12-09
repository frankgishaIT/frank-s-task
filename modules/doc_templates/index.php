<?php
/** NEW FILE: modules/doc_templates/index.php — all document templates by type, with status, version and the default per type. */
require __DIR__ . '/common.php';
dt_require($conn, 'view');
$rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT t.*, u.names approver FROM doc_templates t LEFT JOIN users u ON u.id = t.approved_by ORDER BY t.doc_type, t.is_default DESC, t.name'), MYSQLI_ASSOC);
$by = []; foreach ($rows as $r) { $by[$r['doc_type']][] = $r; }
$issued = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT template_id, COUNT(*) n FROM doc_issues WHERE status = 'Issued' GROUP BY template_id"), MYSQLI_ASSOC) as $x) { $issued[(int) $x['template_id']] = (int) $x['n']; }
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
dt_head('Document Templates');
?>
<div class="mb-2"><a href="register.php" class="btn btn-sm btn-primary"><i class="bi bi-clipboard2-check"></i> Template register and health check</a> <span class="dt-muted">which template every document uses, assignments per course / branch, automatic checks</span></div>
<?php foreach (de_types() as $type => $info) { ?>
<div class="dt-card"><div class="d-flex justify-content-between align-items-center"><h6 class="mb-1"><?= de_e($info['label']); ?><?= $info['legal'] ? ' <span class="badge bg-warning text-dark">legal review before activation</span>' : ''; ?></h6>
    <?php if (dtc($conn, 'manage')) { ?><form method="post" action="action.php" class="m-0"><?= dt_csrf_field(); ?><input type="hidden" name="do" value="new"><input type="hidden" name="type" value="<?= $type; ?>"><button class="btn btn-outline-primary btn-sm py-0">+ New template</button></form><?php } ?></div>
<table class="table dt-tbl mb-0"><tr><th>Template</th><th>Status</th><th>Active version</th><th class="text-end">Issued with it</th><th></th></tr>
<?php foreach ($by[$type] ?? [] as $t) { $tt = de_template($conn, (int) $t['id']); ?>
    <tr><td><a href="edit.php?id=<?= (int) $t['id']; ?>" class="fw-semibold text-decoration-none"><?= de_e($t['name']); ?></a><?= (int) $t['is_default'] ? ' <span class="badge" style="background:#EEF3FF;color:#1E2FE0">default</span>' : ''; ?></td>
        <td><?= de_pill($t['status'] === 'Active' ? 'Issued' : 'Draft'); ?> <span class="dt-muted"><?= de_e($t['status']); ?></span><?= $t['status'] === 'Active' && $tt['changed'] ? ' <span class="dt-muted">· unpublished changes</span>' : ''; ?></td>
        <td class="small"><?= (int) $t['version'] ? 'v' . (int) $t['version'] : '—'; ?><?= $t['approver'] ? ' · approved by ' . de_e($t['approver']) : ''; ?></td><td class="text-end"><?= $issued[(int) $t['id']] ?? 0; ?></td>
        <td class="text-end text-nowrap"><a href="preview.php?id=<?= (int) $t['id']; ?>&pdf=1" target="_blank" class="btn btn-link btn-sm p-0 me-2">PDF preview</a><a href="edit.php?id=<?= (int) $t['id']; ?>" class="btn btn-link btn-sm p-0"><?= dtc($conn, 'manage') ? 'Edit' : 'Open'; ?></a></td></tr>
<?php } ?></table></div>
<?php } ?>
<div class="dt-card dt-muted">Editing a template changes only its working copy; documents keep being issued with the last <b>activated</b> version until you activate the changes. Every issued document keeps the version, number and date it was issued with.</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>