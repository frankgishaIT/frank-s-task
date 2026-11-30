<?php
/** NEW FILE: modules/skillbank/perf_settings.php — performance scoring profiles (weights per dimension, weekly targets) and which department uses which profile (skillbank.settings). */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_perf.php';
sb_require($conn, 'settings');
sbp_ensure($conn);
$profiles = sbp_profiles($conn);
$map = sbp_dept_map($conn);
$deps = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments ORDER BY name'), MYSQLI_ASSOC);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'performance.php', 'Performance scoring settings', 'Weights per role profile; a weight of 0 means "not applicable" for that profile');
?>
<div class="mb-2"><a href="performance.php" class="small text-decoration-none">← Performance reports</a></div>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="perf_settings">
<div class="sb-card"><h6>Scoring profiles</h6>
<div class="table-responsive"><table class="table sb-tbl mb-1"><tr><th>Profile</th><?php foreach (SBP_DIMS as $k => $l) { ?><th class="text-center" style="max-width:110px"><?= sb_e($l); ?> %</th><?php } ?><th>Sales target / week (RWF)</th><th>New customers / week</th><th>Total</th></tr>
<?php $i = 0; foreach ($profiles + ['' => ['weights' => [], 'sales_week' => '', 'customers_week' => '']] as $name => $p) { ?>
    <tr><td><input name="p[<?= $i; ?>][name]" class="form-control form-control-sm" style="min-width:120px" value="<?= sb_e($name); ?>" placeholder="<?= $name === '' ? 'New profile…' : ''; ?>"></td>
    <?php foreach (SBP_DIMS as $k => $l) { ?><td><input type="number" min="0" max="100" name="p[<?= $i; ?>][w][<?= $k; ?>]" class="form-control form-control-sm text-end wt" data-row="<?= $i; ?>" value="<?= sb_e($p['weights'][$k] ?? ($name === '' ? '' : 0)); ?>"></td><?php } ?>
    <td><input type="number" min="0" name="p[<?= $i; ?>][sales_week]" class="form-control form-control-sm" value="<?= sb_e($p['sales_week'] ?? 0); ?>"></td>
    <td><input type="number" min="0" step="0.5" name="p[<?= $i; ?>][customers_week]" class="form-control form-control-sm" value="<?= sb_e($p['customers_week'] ?? 0); ?>"></td>
    <td class="fw-bold" id="tot<?= $i; ?>"></td></tr>
<?php $i++; } ?></table></div>
<div class="sb-legend">Weights need not add up to 100: the overall score divides by the weights actually measured. Monthly targets = weekly × 4.33. Clear a profile's name to delete it ("General" is kept).</div>
</div>
<div class="sb-card"><h6>Department → profile</h6><div class="row g-2">
<?php foreach ($deps as $dp) { ?><div class="col-md-4 d-flex align-items-center gap-2"><span class="small flex-grow-1"><?= sb_e($dp['name']); ?></span><select name="dep[<?= (int) $dp['id']; ?>]" class="form-select form-select-sm" style="max-width:150px">
    <?php foreach (array_keys($profiles) as $n) { ?><option<?= ($map[(int) $dp['id']] ?? 'General') === $n ? ' selected' : ''; ?>><?= sb_e($n); ?></option><?php } ?></select></div><?php } ?>
</div></div>
<button class="btn btn-primary btn-sm mb-4">Save settings</button> <span class="sb-muted">Reports already generated keep their numbers; regenerate a period to apply new weights.</span>
</form>
<script>document.querySelectorAll('.wt').forEach(function(x){x.addEventListener('input',t);});function t(){var s={};document.querySelectorAll('.wt').forEach(function(x){s[x.dataset.row]=(s[x.dataset.row]||0)+(+x.value||0);});for(var r in s){var e=document.getElementById('tot'+r);if(e)e.textContent=s[r];}}t();</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>