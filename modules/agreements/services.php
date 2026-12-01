<?php
/**
 * NEW FILE: modules/agreements/services.php — WHICH SERVICES NEED AN AGREEMENT: per RM Offerings service, whether an agreement
 * is required, which agreement template it uses, and the default project details copied into each new agreement.
 * Services not ticked keep the normal invoice process. Also: signing period, automatic sending, RISE MOTIVE signatory.
 */
require __DIR__ . '/common.php';
sa_require($conn, 'settings');
$cfg = []; foreach (sa_rows($conn, 'SELECT * FROM sa_services') as $r) { $r['d'] = json_decode((string) $r['defaults'], true) ?: []; $cfg[(int) $r['product_id']] = $r; }
$services = sa_rows($conn, "SELECT id, product_name, description FROM products WHERE is_active = 1 AND item_type = 'Service' ORDER BY product_name");
$tpls = sa_rows($conn, "SELECT id, name, status, version FROM doc_templates WHERE doc_type = 'service_agreement' ORDER BY is_default DESC, name");
$active = array_filter($tpls, function ($t) { return $t['status'] === 'Active'; });
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sa_head($conn, 'services.php', 'Services needing an agreement');
?>
<?php if (!$active) { ?><div class="alert alert-warning py-2 small">No agreement template is active. Write it in <a href="../doc_templates/index.php">Document Templates</a> (type "Service agreement"); an approver activates it after the legal review. Until then agreements stay drafts.</div><?php } ?>
<form method="post" action="action.php" class="sa-form"><?= sa_csrf_field(); ?><input type="hidden" name="do" value="services">
<div class="sa-card p-0"><div class="table-responsive"><table class="table sa-tbl mb-0" data-no-pager>
<thead><tr><th style="width:34%">Service (RM Offerings)</th><th>Needs an agreement</th><th>Template</th><th>Default project details</th></tr></thead><tbody>
<?php foreach ($services as $p) { $c = $cfg[(int) $p['id']] ?? null; $pid = (int) $p['id']; ?>
<tr><td class="fw-semibold"><?= sa_e($p['product_name']); ?></td>
  <td><input type="checkbox" class="form-check-input" name="svc[<?= $pid; ?>][required]" value="1"<?= $c && (int) $c['required'] ? ' checked' : ''; ?>></td>
  <td><select name="svc[<?= $pid; ?>][template]" class="form-select form-select-sm"><option value="">Default active template</option><?php foreach ($tpls as $t) { ?><option value="<?= (int) $t['id']; ?>"<?= $c && (int) $c['template_id'] === (int) $t['id'] ? ' selected' : ''; ?>><?= sa_e($t['name'] . ' (' . $t['status'] . ')'); ?></option><?php } ?></select></td>
  <td><a class="small" data-bs-toggle="collapse" href="#d<?= $pid; ?>"><?= $c && $c['d'] ? count($c['d']) . ' set' : 'Set'; ?> ▾</a></td></tr>
<tr class="collapse" id="d<?= $pid; ?>"><td colspan="4"><div class="row g-2">
  <?php foreach (SA_DETAILS as $k => $label) { if (in_array($k, ['start_date', 'end_date'], true)) { continue; } ?>
  <div class="col-md-6"><label><?= sa_e($label); ?></label><textarea name="svc[<?= $pid; ?>][<?= $k; ?>]" rows="2" class="form-control" maxlength="3000"><?= sa_e($c['d'][$k] ?? ''); ?></textarea></div><?php } ?>
</div></td></tr>
<?php } ?>
<?php if (!$services) { ?><tr><td colspan="4" class="sa-muted">No active service in RM Offerings.</td></tr><?php } ?>
</tbody></table></div></div>
<div class="sa-card"><h6>Settings</h6><div class="row g-2" style="max-width:820px">
  <div class="col-md-3"><label>Days to sign</label><input type="number" name="expiry_days" min="3" max="180" class="form-control" value="<?= (int) sa_setting($conn, 'expiry_days', '30'); ?>"></div>
  <div class="col-md-5"><label>Signs for RISE MOTIVE (name)</label><input name="signatory" class="form-control" maxlength="120" value="<?= sa_e(sa_setting($conn, 'signatory', 'Managing Director')); ?>"></div>
  <div class="col-md-4 d-flex align-items-end small"><label class="text-dark"><input type="checkbox" name="auto_send" value="1" class="form-check-input me-1"<?= sa_setting($conn, 'auto_send', '0') === '1' ? ' checked' : ''; ?>>Send to the Customer Portal as soon as generated</label></div>
</div><div class="sa-muted mt-1">Without automatic sending, staff check each generated agreement and send it themselves (recommended while project details vary).</div></div>
<button class="btn btn-primary btn-sm">Save</button></form>
<?php include __DIR__ . '/../../includes/footer.php'; ?>