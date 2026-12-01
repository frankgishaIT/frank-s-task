<?php
/**
 * NEW FILE: modules/agreements/view.php — ONE AGREEMENT: details from the customer / service / sale, project details, versions
 * (each kept with its SHA-256 fingerprint), sending for electronic or physical signature, the signature records and the history.
 */
require __DIR__ . '/common.php';
sa_require($conn, 'view');
$id = (int) ($_GET['id'] ?? 0);
$a = sa_get($conn, $id);
if (!$a || !sa_may_see($conn, $a, $SA_ME)) { sa_go('index.php', 'error', 'Agreement not found.'); }
$canEdit = sac($conn, 'create') && !in_array($a['status'], ['Cancelled'], true);
$canSign = sac($conn, 'sign');
$ver = (int) $a['version'];
$cur = $ver ? sa_version($conn, $id, $ver) : null;
$versions = sa_rows($conn, "SELECT v.id, v.version, v.sha256, v.state, v.change_note, v.changes, v.created_at, v.template_version, u.names FROM sa_versions v LEFT JOIN users u ON u.id = v.created_by WHERE v.agreement_id = $id ORDER BY v.version DESC");
$sigs = sa_rows($conn, "SELECT s.*, u.names staff FROM sa_signatures s LEFT JOIN users u ON u.id = s.recorded_by WHERE s.agreement_id = $id ORDER BY s.id DESC");
$log = sa_rows($conn, "SELECT l.*, u.names FROM sa_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.agreement_id = $id ORDER BY l.id DESC LIMIT 60");
$tpl = $a['template_id'] ? de_template($conn, (int) $a['template_id']) : de_pick($conn, 'service_agreement');
$creator = $a['created_by'] ? (mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . (int) $a['created_by']))[0] ?? '') : '';
$hasPortal = (bool) mysqli_fetch_row(mysqli_query($conn, 'SELECT 1 FROM portal_accounts WHERE customer_id = ' . (int) $a['customer_id'] . " AND status = 'active'"));
// Details changed since the current version?
$pending = false;
if ($cur) { [$nv] = sa_values($conn, $a); $old = json_decode($cur['vals'], true) ?: []; foreach (SA_DETAILS as $k => $l) { if ((string) ($old[$k] ?? '') !== (string) ($nv[$k] ?? '')) { $pending = true; } } }
$missing = sa_missing($a);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sa_head($conn, '', $a['number'], $a['title']);
$f = function ($k) use ($a) { return sa_e($a['d'][$k] ?? ''); };
?>
<div class="row g-3">
<div class="col-xl-5">
<div class="sa-card"><h6>Agreement</h6><table class="sa-kv" data-no-pager>
  <tr><td>Status</td><td><?= sa_pill($a['status']); ?><?= $a['expires_at'] && in_array($a['status'], SA_AWAITING, true) ? ' <span class="sa-muted">to sign by ' . date('d M Y', strtotime($a['expires_at'])) . '</span>' : ''; ?></td></tr>
  <tr><td>Customer</td><td><?= sa_e($a['customer_name']); ?> · RMC<?= str_pad((string) $a['customer_id'], 6, '0', STR_PAD_LEFT); ?> · <?= sa_e($a['customer_phone']); ?><?= $hasPortal ? '' : ' <span class="sa-muted">(no portal account)</span>'; ?></td></tr>
  <tr><td>Service</td><td><?= sa_e($a['product_name']); ?></td></tr>
  <tr><td>Sale / invoice</td><td><?= $a['sale_id'] ? '<a href="../sales/invoice.php?id=' . (int) $a['sale_id'] . '">RM' . str_pad((string) $a['sale_id'], 6, '0', STR_PAD_LEFT) . '</a>' : '— (not linked to a sale)'; ?></td></tr>
  <tr><td>Template</td><td><?= $tpl ? sa_e($tpl['name']) . ($tpl['status'] === 'Active' ? ' · v' . (int) $tpl['version'] : ' · <span class="text-danger">not active</span>') : '<span class="text-danger">none active</span>'; ?></td></tr>
  <tr><td>Version</td><td><?= $ver ? 'v' . $ver : 'not generated yet'; ?><?= $a['signed_version'] ? ' · signed: v' . (int) $a['signed_version'] . ' on ' . date('d M Y', strtotime($a['signed_at'])) : ''; ?></td></tr>
  <tr><td>Created</td><td><?= date('d M Y H:i', strtotime($a['created_at'])); ?><?= $creator ? ' by ' . sa_e($creator) : ''; ?><?= $a['source'] === 'auto' ? ' (automatically, when the service was sold)' : ''; ?></td></tr>
  <?php if ($a['cancel_reason']) { ?><tr><td>Cancelled</td><td><?= sa_e($a['cancel_reason']); ?></td></tr><?php } ?>
</table></div>

<?php if ($canEdit) { ?>
<div class="sa-card sa-form"><h6>Project details</h6>
<?php if (in_array($a['status'], SA_SIGNED, true)) { ?><div class="alert alert-info py-1 small mb-2">Version <?= (int) $a['signed_version']; ?> is signed and will never change. Changing the details and generating a new version creates an <b>amendment</b> that must be signed again.</div><?php } ?>
<form method="post" action="action.php"><?= sa_csrf_field(); ?><input type="hidden" name="do" value="details"><input type="hidden" name="id" value="<?= $id; ?>">
<?php foreach (SA_DETAILS as $k => $label) { $req = in_array($k, SA_REQUIRED_DETAILS, true); ?>
  <div class="mb-1"><label><?= sa_e($label); ?><?= $req ? ' *' : ''; ?></label>
  <?php if (in_array($k, ['start_date', 'end_date'], true)) { ?><input type="date" name="d[<?= $k; ?>]" value="<?= $f($k); ?>" class="form-control">
  <?php } else { ?><textarea name="d[<?= $k; ?>]" rows="<?= in_array($k, ['scope', 'deliverables', 'milestones'], true) ? 3 : 2; ?>" class="form-control" maxlength="3000"<?= $k === 'payment_terms' ? ' placeholder="Empty = taken from the sale (paid in full / balance / installments)"' : ''; ?>><?= $f($k); ?></textarea><?php } ?></div>
<?php } ?>
  <button class="btn btn-outline-primary btn-sm">Save details</button></form>
<hr class="my-2">
<form method="post" action="action.php" class="d-flex flex-wrap gap-2 align-items-center"><?= sa_csrf_field(); ?><input type="hidden" name="do" value="generate"><input type="hidden" name="id" value="<?= $id; ?>">
  <?php if ($ver) { ?><input name="note" class="form-control form-control-sm" style="max-width:300px" maxlength="1000" placeholder="What changed in version <?= $ver + 1; ?>? *" required><?php } ?>
  <button class="btn btn-primary btn-sm"<?= $missing ? ' disabled title="Complete: ' . sa_e(implode(', ', $missing)) . '"' : ''; ?>><?= $ver ? 'Generate version ' . ($ver + 1) : 'Generate the agreement'; ?></button>
  <?php if ($pending) { ?><span class="small text-warning">Details changed since v<?= $ver; ?>: generate a new version to apply them.</span><?php } elseif ($missing) { ?><span class="sa-muted">Complete: <?= sa_e(implode(', ', $missing)); ?></span><?php } ?>
</form>
</div>
<?php } ?>

<div class="sa-card"><h6>Signature</h6>
<?php if ($a['status'] === 'Generated' && sac($conn, 'create')) { ?>
  <div class="small mb-2">Check the document, then choose how the customer signs version <?= $ver; ?>:</div>
  <form method="post" action="action.php" class="d-flex flex-wrap gap-2"><?= sa_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>">
    <button name="do" value="send_e" class="btn btn-primary btn-sm"<?= $hasPortal ? '' : ' disabled title="The customer has no active portal account"'; ?>>Send for electronic signature (Customer Portal)</button>
    <button name="do" value="send_p" class="btn btn-outline-primary btn-sm">Physical signature (print)</button></form>
<?php } elseif (in_array($a['status'], SA_AWAITING, true)) { ?>
  <div class="small mb-2"><?= $a['status'] === 'Awaiting Physical Signature' ? 'Print version ' . $ver . ', have it signed, then record the signed copy below.' : 'The customer reviews and signs version ' . $ver . ' in the RM Customer Portal (full name + code sent by SMS). They may also sign on paper: record it below.'; ?></div>
<?php } elseif (in_array($a['status'], SA_SIGNED, true)) { ?>
  <div class="small mb-2"><?= sa_pill($a['status']); ?> Version <?= (int) $a['signed_version']; ?> — <a href="file.php?id=<?= $id; ?>&v=<?= (int) $a['signed_version']; ?>" target="_blank">signed agreement (PDF with signature record)</a></div>
<?php } elseif (in_array($a['status'], ['Rejected', 'Expired'], true)) { ?>
  <div class="small mb-2">Version <?= $ver; ?> was <?= strtolower($a['status']); ?>. Change the details and generate a new version, or cancel the agreement.</div>
<?php } elseif ($a['status'] === 'Draft') { ?><div class="sa-muted">Complete the project details and generate the agreement first.</div><?php } ?>
<?php if ($ver && $canSign && in_array($a['status'], array_merge(['Generated'], SA_AWAITING), true)) { ?>
  <button class="btn btn-link btn-sm px-0" type="button" data-bs-toggle="collapse" data-bs-target="#phys">Record a physical signature</button>
  <form id="phys" class="collapse sa-form" method="post" action="action.php" enctype="multipart/form-data"><?= sa_csrf_field(); ?><input type="hidden" name="do" value="physical"><input type="hidden" name="id" value="<?= $id; ?>">
    <div class="row g-2"><div class="col-7"><label>Signed by (customer or authorised signatory) *</label><input name="signatory" class="form-control" maxlength="150" required value="<?= sa_e($a['customer_name']); ?>"></div>
    <div class="col-5"><label>Capacity (e.g. Director)</label><input name="role" class="form-control" maxlength="150"></div>
    <div class="col-5"><label>Date signed *</label><input type="date" name="signed_on" class="form-control" max="<?= date('Y-m-d'); ?>" required></div>
    <div class="col-7"><label>Scanned copy / photo (PDF, JPG, PNG; max 10 MB) *</label><input type="file" name="scan" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png" required></div>
    <div class="col-12"><label>Note</label><input name="note" class="form-control" maxlength="1000"></div>
    <div class="col-12 small"><label class="text-dark"><input type="checkbox" name="verified" value="1" required class="form-check-input me-1">I checked that the signed copy is version <?= $ver; ?> (<?= sa_e($a['number']); ?>), complete and signed on every page required.</label></div></div>
    <button class="btn btn-success btn-sm mt-1">Record as signed physically</button></form>
<?php } ?>
<?php if ($canSign && !in_array($a['status'], array_merge(SA_SIGNED, ['Cancelled']), true)) { ?>
  <form method="post" action="action.php" class="d-flex gap-2 mt-2"><?= sa_csrf_field(); ?><input type="hidden" name="do" value="cancel"><input type="hidden" name="id" value="<?= $id; ?>">
    <input name="reason" class="form-control form-control-sm" maxlength="500" placeholder="Reason for cancelling" required><button class="btn btn-outline-danger btn-sm">Cancel</button></form>
<?php } ?>
</div>

<div class="sa-card"><h6>Signatures and customer decisions</h6>
<?php if (!$sigs) { ?><div class="sa-muted">None yet.</div><?php } ?>
<?php foreach ($sigs as $s) { ?><div class="small border-bottom py-1">
  <b><?= sa_e($s['decision']); ?></b> · v<?= (int) $s['version']; ?> · <?= $s['method'] === 'electronic' ? 'electronic' : 'physical'; ?> · <?= sa_e($s['signatory_name'] ?: $a['customer_name']); ?><?= $s['signatory_role'] ? ' (' . sa_e($s['signatory_role']) . ')' : ''; ?>
  <div class="sa-muted"><?= $s['signed_on'] ? ($s['method'] === 'physical' ? 'signed ' . date('d M Y', strtotime($s['signed_on'])) . ' · recorded by ' . sa_e($s['staff']) . ' ' . date('d M Y H:i', strtotime($s['created_at'])) : date('d M Y H:i:s', strtotime($s['signed_on'])) . ' · code to ' . sa_e($s['phone']) . ' · IP ' . sa_e($s['ip'])) : date('d M Y H:i', strtotime($s['created_at'])); ?>
  <?= $s['note'] && $s['decision'] === 'Rejected' ? ' · “' . sa_e($s['note']) . '”' : ''; ?><?= $s['file_ref'] ? ' · <a href="file.php?id=' . $id . '&scan=' . (int) $s['id'] . '" target="_blank">signed copy</a>' : ''; ?></div></div><?php } ?>
</div>

<div class="sa-card"><h6>Versions</h6>
<?php if (!$versions) { ?><div class="sa-muted">Not generated yet.</div><?php } ?>
<?php foreach ($versions as $v) { $ch = json_decode((string) $v['changes'], true) ?: []; ?><div class="small border-bottom py-1">
  <b>v<?= (int) $v['version']; ?></b> · <?= sa_e($v['state']); ?> · <?= date('d M Y H:i', strtotime($v['created_at'])); ?><?= $v['names'] ? ' · ' . sa_e($v['names']) : ''; ?> · <a href="file.php?id=<?= $id; ?>&v=<?= (int) $v['version']; ?>" target="_blank">PDF</a>
  <div class="sa-muted">SHA-256 <?= sa_e(substr($v['sha256'], 0, 24)); ?>… · template v<?= (int) $v['template_version']; ?><?= $v['change_note'] ? ' · ' . sa_e($v['change_note']) : ''; ?><?= $ch ? ' · changed: ' . sa_e(implode(', ', array_map(function ($k) { return SA_DETAILS[$k] ?? str_replace('_', ' ', $k); }, array_keys($ch)))) : ''; ?></div></div><?php } ?>
</div>

<div class="sa-card"><h6>History</h6>
<?php foreach ($log as $l) { ?><div class="small border-bottom py-1"><?= date('d M Y H:i', strtotime($l['created_at'])); ?> · <b><?= sa_e($l['action']); ?></b> · <?= sa_e($l['names'] ?: ($l['customer_id'] ? 'customer (portal)' : 'system')); ?><div class="sa-muted"><?= sa_e($l['details']); ?></div></div><?php } ?>
</div>
</div>

<div class="col-xl-7"><div class="sa-card"><h6>Document<?= $ver ? ' — version ' . $ver : ''; ?></h6>
<?php if ($cur) { ?><iframe src="file.php?id=<?= $id; ?>&v=<?= $ver; ?>&html=1" style="width:100%;height:1100px;border:1px solid #E4E7EF;border-radius:8px;background:#fff"></iframe>
<div class="d-flex gap-2 mt-1"><a class="btn btn-light border btn-sm" href="file.php?id=<?= $id; ?>&v=<?= $ver; ?>" target="_blank">PDF</a><a class="btn btn-light border btn-sm" href="file.php?id=<?= $id; ?>&v=<?= $ver; ?>&dl=1">Download / print</a></div>
<?php } else { ?><div class="sa-muted">The document appears here once it is generated.</div><?php } ?>
</div></div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>