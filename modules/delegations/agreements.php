<?php
/**
 * NEW FILE: modules/delegations/agreements.php — RM TASKER PARTNERSHIP AGREEMENTS (Task 3.1).
 * Every RM Tasker's agreement: status, validity, how it was accepted. Generate / renew (from the legally reviewed template
 * in Document Templates), record a paper signature with the scan, end an agreement, download the PDF with its acceptance
 * record. Settings: the requirement, the validity period and an optional grace date for existing RM Taskers.
 * View: delegations.view · act: delegations.taskers · settings: delegations.settings. Everything is in the audit trail.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/dl_agreements.php';
dl_require($conn, 'view');
dla_ensure($conn);
dla_sweep($conn);
$can = dlc($conn, 'taskers'); $canSet = dlc($conn, 'settings');
if (isset($_GET['pdf'])) {
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_agreements WHERE id = ' . (int) $_GET['pdf']));
    if (!$a) { http_response_code(404); exit('Agreement not found.'); }
    dl_audit($conn, 'agreement', (int) $a['id'], 'downloaded', $a['number']);
    dla_pdf($conn, $a, !isset($_GET['view']));
}
if (isset($_GET['scan'])) {
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_agreements WHERE id = ' . (int) $_GET['scan']));
    if (!$a || !$a['file_ref']) { http_response_code(404); exit('Scan not found.'); }
    require_once __DIR__ . '/../../includes/evidence_store.php';
    evidence_output($conn, $a['file_ref'], $a['number'] . '-signed');
}
$back = 'agreements.php' . (isset($_GET['party']) ? '?party=' . (int) $_GET['party'] : '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!dl_csrf_ok()) { dl_go($back, 'error', 'The form expired. Please try again.'); }
    $act = (string) ($_POST['act'] ?? ''); $u = dl_uid();
    if ($act === 'settings') {
        if (!$canSet) { dl_go($back, 'error', 'Only people who manage the delegation settings can change this.'); }
        $req = isset($_POST['agr_required']) ? '1' : '0'; $m = (string) max(1, min(60, (int) ($_POST['agr_months'] ?? 12)));
        $g = (string) ($_POST['agr_grace_until'] ?? ''); $g = preg_match('/^\d{4}-\d{2}-\d{2}$/', $g) ? $g : '';
        if ($g !== '' && $g > date('Y-m-d', strtotime('+90 days'))) { dl_go($back, 'error', 'The grace date can be at most 90 days ahead.'); }
        foreach (['agr_required' => $req, 'agr_months' => $m, 'agr_grace_until' => $g] as $k => $v) { dl_set($conn, $k, $v); }
        dl_audit($conn, 'settings', null, 'agreement_settings', 'Partnership agreement required: ' . ($req === '1' ? 'yes' : 'NO') . ' · validity ' . $m . ' months · grace until ' . ($g ?: 'none'));
        dl_go($back, 'success', 'Settings saved.');
    }
    if (!$can) { dl_go($back, 'error', 'Only people who manage RM Taskers can do this.'); }
    if ($act === 'generate') { $r = dla_generate($conn, (int) ($_POST['party'] ?? 0), $u); dl_go('agreements.php?party=' . (int) ($_POST['party'] ?? 0), $r[0] ? 'success' : 'error', $r[1]); }
    if ($act === 'paper') { $r = dla_record_paper($conn, (int) ($_POST['id'] ?? 0), (string) ($_POST['signatory'] ?? ''), (string) ($_POST['signed_on'] ?? ''), $_FILES['scan'] ?? null, $u); dl_go($back, $r[0] ? 'success' : 'error', $r[1]); }
    if ($act === 'end') { $r = dla_terminate($conn, (int) ($_POST['id'] ?? 0), (string) ($_POST['reason'] ?? ''), $u); dl_go($back, $r[0] ? 'success' : 'error', $r[1]); }
    dl_go($back, 'error', 'Unknown action.');
}
$tpl = de_pick($conn, 'tasker_agreement'); $declTpl = de_pick($conn, 'completion_declaration');
$required = dla_setting($conn, 'agr_required', '1') === '1'; $grace = dla_setting($conn, 'agr_grace_until', ''); $months = dla_setting($conn, 'agr_months', '12');
$taskers = mysqli_fetch_all(mysqli_query($conn, "SELECT bp.id FROM business_parties bp JOIN dl_taskers t ON t.party_id = bp.id WHERE bp.type = 'Tasker' ORDER BY t.status = 'Active' DESC, bp.business_name, bp.name"), MYSQLI_ASSOC);
$sel = (int) ($_GET['party'] ?? 0);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
dl_tabs($conn, 'agreements.php', 'RM Tasker partnership agreements');
?>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . dl_e($_GET[$k]) . '</div>'; } } ?>
<div class="row g-2 mb-3">
    <div class="col-md-4"><div class="dl-kpi"><div class="l">Agreement template</div><div class="small fw-semibold"><?= $tpl ? '<span class="text-success">Active (legally reviewed) · v' . (int) $tpl['version'] . '</span>' : '<span class="text-danger">Not active yet</span>'; ?></div><div class="small"><a href="../doc_templates/index.php">Document Templates</a><?= $tpl ? '' : ': review the text with legal personnel, then activate it'; ?></div></div></div>
    <div class="col-md-4"><div class="dl-kpi"><div class="l">Completion declaration template</div><div class="small fw-semibold"><?= $declTpl ? '<span class="text-success">Active · v' . (int) $declTpl['version'] . '</span>' : '<span class="text-warning">Not active: the standard text is used and marked as not reviewed</span>'; ?></div></div></div>
    <div class="col-md-4"><div class="dl-kpi"><div class="l">Requirement</div><div class="small fw-semibold"><?= !$required ? '<span class="text-danger">Off: Taskers receive tasks without an agreement</span>' : (!$tpl ? 'On, starts when the template is active' : ($grace !== '' && $grace >= date('Y-m-d') ? '<span class="text-warning">On · grace until ' . dl_e(date('d M Y', strtotime($grace))) . '</span>' : '<span class="text-success">In force: no valid agreement, no new task</span>')); ?></div></div></div>
</div>
<div class="row g-3">
<div class="col-lg-8"><div class="card border-0 shadow-sm"><div class="card-body p-0">
<table class="table table-sm dl-tbl mb-0"><thead><tr class="table-light"><th class="ps-2">RM Tasker</th><th>Agreement</th><th>Status</th><th>Accepted</th><th></th></tr></thead><tbody>
<?php foreach ($taskers as $row) { $t = dl_tasker($conn, (int) $row['id']); if (!$t) { continue; } [$ok, $label, $a] = dla_state($conn, (int) $t['id']); ?>
<tr class="<?= $sel === (int) $t['id'] ? 'table-active' : ''; ?>"><td class="ps-2"><a href="?party=<?= (int) $t['id']; ?>"><?= dl_e($t['display']); ?></a> <span class="text-muted"><?= dl_e($t['code']); ?></span><?= $t['tasker_status'] !== 'Active' ? ' <span class="dl-st">' . dl_e($t['tasker_status']) . '</span>' : ''; ?></td>
    <td><?= $a ? dl_e($a['number']) . ' v' . (int) $a['version'] : '—'; ?></td>
    <td><span class="dl-st <?= $ok ? 'dl-ok' : ($a && $a['status'] === 'Awaiting Acceptance' ? 'dl-warn' : 'dl-bad'); ?>"><?= dl_e($label); ?></span></td>
    <td class="small"><?= $a && $a['accepted_at'] ? dl_e(date('d M Y', strtotime($a['accepted_at']))) . ' · ' . ($a['method'] === 'electronic' ? 'portal + SMS code' : 'paper') : '—'; ?></td>
    <td class="text-end"><?php if ($can && $tpl && (!$a || !in_array($a['status'], ['Awaiting Acceptance'], true))) { ?><form method="post" class="d-inline"><?= dl_csrf_field(); ?><input type="hidden" name="act" value="generate"><input type="hidden" name="party" value="<?= (int) $t['id']; ?>"><button class="btn btn-outline-primary btn-sm py-0"><?= $a ? 'Renew' : 'Generate'; ?></button></form><?php } ?></td></tr>
<?php } ?>
<?php if (!$taskers) { ?><tr><td colspan="5" class="text-center text-muted py-3">No RM Tasker yet.</td></tr><?php } ?>
</tbody></table></div></div></div>
<div class="col-lg-4">
<?php if ($sel && ($st = dl_tasker($conn, $sel))) { $all = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM dl_agreements WHERE party_id = $sel ORDER BY id DESC"), MYSQLI_ASSOC); ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body small">
    <h6 class="mb-2"><?= dl_e($st['display']); ?></h6>
    <?php foreach ($all as $a) { ?>
    <div class="border rounded p-2 mb-2">
        <div class="d-flex justify-content-between"><b><?= dl_e($a['number']); ?> · v<?= (int) $a['version']; ?></b><span class="dl-st"><?= dl_e($a['status']); ?></span></div>
        <div class="text-muted">Generated <?= dl_e(date('d M Y', strtotime($a['generated_at']))); ?> · valid <?= dl_e(date('d M Y', strtotime((string) $a['valid_from']))); ?> – <?= dl_e(date('d M Y', strtotime((string) $a['valid_until']))); ?></div>
        <?php if ($a['accepted_at']) { ?><div>Accepted by <?= dl_e($a['accepted_name']); ?> on <?= dl_e(date('d M Y H:i', strtotime($a['accepted_at']))); ?> (<?= $a['method'] === 'electronic' ? 'portal, SMS code to ' . dl_e($a['phone']) : 'paper' . ($a['file_ref'] ? ', <a href="?scan=' . (int) $a['id'] . '" target="_blank">scan</a>' : ''); ?>)</div><?php } ?>
        <?php if ($a['end_reason']) { ?><div class="text-muted">Ended: <?= dl_e($a['end_reason']); ?></div><?php } ?>
        <div class="mt-1"><a href="?pdf=<?= (int) $a['id']; ?>&view=1" target="_blank">View PDF</a> · <a href="?pdf=<?= (int) $a['id']; ?>">Download</a></div>
        <?php if ($can && $a['status'] === 'Awaiting Acceptance') { ?>
        <form method="post" enctype="multipart/form-data" class="mt-2 border-top pt-2"><?= dl_csrf_field(); ?><input type="hidden" name="act" value="paper"><input type="hidden" name="id" value="<?= (int) $a['id']; ?>">
            <div class="fw-semibold">Signed on paper instead?</div>
            <input name="signatory" class="form-control form-control-sm mb-1" placeholder="Name of the person who signed"><input type="date" name="signed_on" value="<?= date('Y-m-d'); ?>" class="form-control form-control-sm mb-1">
            <input type="file" name="scan" accept=".pdf,.jpg,.jpeg,.png" class="form-control form-control-sm mb-1"><button class="btn btn-outline-success btn-sm">Record the paper signature</button></form>
        <?php } ?>
        <?php if ($can && in_array($a['status'], ['Active', 'Awaiting Acceptance'], true)) { ?>
        <form method="post" class="d-flex gap-1 mt-2" onsubmit="return confirm('End this agreement?')"><?= dl_csrf_field(); ?><input type="hidden" name="act" value="end"><input type="hidden" name="id" value="<?= (int) $a['id']; ?>"><input name="reason" class="form-control form-control-sm" placeholder="Reason"><button class="btn btn-outline-danger btn-sm text-nowrap"><?= $a['status'] === 'Active' ? 'Terminate' : 'Cancel'; ?></button></form>
        <?php } ?>
    </div>
    <?php } ?>
    <?php if (!$all) { ?><div class="text-muted">No agreement yet.</div><?php } ?>
</div></div>
<?php } ?>
<?php if ($canSet) { ?>
<form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= dl_csrf_field(); ?><input type="hidden" name="act" value="settings">
    <div class="fw-semibold mb-1">Settings</div>
    <label class="d-block mb-1"><input type="checkbox" name="agr_required" <?= $required ? 'checked' : ''; ?>> RM Taskers need a valid agreement to receive tasks</label>
    <label class="form-label mb-0">Validity (months)</label><input name="agr_months" type="number" min="1" max="60" value="<?= dl_e($months); ?>" class="form-control form-control-sm mb-1">
    <label class="form-label mb-0">Grace date for existing RM Taskers (optional, max. 90 days)</label><input type="date" name="agr_grace_until" value="<?= dl_e($grace); ?>" class="form-control form-control-sm mb-2">
    <button class="btn btn-primary btn-sm">Save</button></div></form>
<?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>