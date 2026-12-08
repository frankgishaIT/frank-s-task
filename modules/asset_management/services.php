<?php
/**
 * NEW FILE: modules/asset_management/services.php — ONE ASSET: SERVICES IT SUPPORTS, USAGE, COSTS AND PRODUCTIVITY (Task 10, spec 19).
 *   - the services the asset supports (several), its share of each service's equipment revenue, its intended use there;
 *   - intended uses, productive equipment (printer, machine…), usage unit and daily capacity (for utilization);
 *   - usage log (e.g. pages printed per day, per service) and running costs (ink, repairs, fuel…);
 *   - contribution this month, this year and since acquisition (see includes/asset_productivity.php).
 * Viewing: Admin / Manager with asset_management.view. Changes: asset_management.edit.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/asset_productivity.php';
require_role(['Admin', 'Manager']);
if (!access_can('asset_management.view', $conn)) { http_response_code(403); include '../../includes/access_denied.php'; exit; }
ap_ensure($conn);
$canEdit = access_can('asset_management.edit', $conn);
$me = (int) ($_SESSION['user_id'] ?? 0);
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$asset = ap_assets($conn, $id)[$id] ?? null;
if (!$asset) { header('Location: index.php?error=' . urlencode('Asset not found.')); exit; }
if (empty($_SESSION['ap_csrf'])) { $_SESSION['ap_csrf'] = bin2hex(random_bytes(16)); }
$go = function (string $t, string $m) use ($id) { header('Location: services.php?id=' . $id . '&' . $t . '=' . urlencode($m)); exit; };

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) { http_response_code(403); include '../../includes/access_denied.php'; exit; }
    if (!hash_equals($_SESSION['ap_csrf'], (string) ($_POST['csrf'] ?? ''))) { $go('error', 'Your session expired. Please try again.'); }
    try {
        switch ($_POST['do'] ?? '') {
            case 'profile':
                $unit = in_array($_POST['usage_unit'] ?? '', AP_UNITS, true) ? $_POST['usage_unit'] : null;
                $cap = ($_POST['capacity_per_day'] ?? '') === '' ? null : max(0, (float) $_POST['capacity_per_day']);
                $prod = !empty($_POST['is_productive']) ? 1 : 0; $uses = mb_substr(trim((string) ($_POST['intended_uses'] ?? '')), 0, 2000);
                $s = mysqli_prepare($conn, 'UPDATE assets SET intended_uses = ?, is_productive = ?, usage_unit = ?, capacity_per_day = ? WHERE id = ?');
                mysqli_stmt_bind_param($s, 'sisdi', $uses, $prod, $unit, $cap, $id); mysqli_stmt_execute($s);
                $go('success', 'Saved.');
            case 'link':
                ap_link($conn, $id, (int) ($_POST['product_id'] ?? 0), (float) ($_POST['weight'] ?? 100), (string) ($_POST['intended_use'] ?? ''), $me);
                $go('success', 'Service linked.');
            case 'unlink':
                mysqli_query($conn, 'DELETE FROM asset_services WHERE asset_id = ' . $id . ' AND product_id = ' . (int) ($_POST['product_id'] ?? 0));
                $go('success', 'Service removed from this asset. Revenue already earned is recalculated without it.');
            case 'log':
                $kind = ($_POST['kind'] ?? '') === 'cost' ? 'cost' : 'usage';
                ap_log($conn, $id, $kind, (int) ($_POST['product_id'] ?? 0) ?: null, (string) ($_POST['entry_date'] ?? ''), $kind === 'usage' ? (float) ($_POST['quantity'] ?? 0) : null,
                    $kind === 'cost' ? (float) ($_POST['amount'] ?? 0) : null, (string) ($_POST['note'] ?? ''), $me);
                $go('success', $kind === 'cost' ? 'Cost recorded.' : 'Usage recorded.');
            case 'unlog':
                mysqli_query($conn, 'DELETE FROM asset_usage WHERE asset_id = ' . $id . ' AND id = ' . (int) ($_POST['entry_id'] ?? 0));
                $go('success', 'Entry removed.');
        }
    } catch (RuntimeException $e) { $go('error', $e->getMessage()); }
}

$svc = ap_services($conn);
$links = ap_links($conn, $id);
$linked = array_column($links, 'product_id');
$weights = []; foreach (ap_rows($conn, 'SELECT product_id, SUM(weight) w, COUNT(*) n FROM asset_services GROUP BY product_id') as $r) { $weights[(int) $r['product_id']] = [(float) $r['w'], (int) $r['n']]; }
$log = ap_rows($conn, 'SELECT u.*, p.product_name, us.names by_name FROM asset_usage u LEFT JOIN products p ON p.id = u.product_id LEFT JOIN users us ON us.id = u.recorded_by WHERE u.asset_id = ' . $id . ' ORDER BY u.entry_date DESC, u.id DESC LIMIT 60');
$periods = ['This month' => [date('Y-m-01'), date('Y-m-d')], 'This year' => [date('Y-01-01'), date('Y-m-d')], 'Since acquisition' => [(string) $asset['acquisition_date'], date('Y-m-d')]];
$sum = []; foreach ($periods as $l => [$f, $t]) { $sum[$l] = ap_compute($conn, $f, $t, [$id])['assets'][$id] ?? null; }
$unit = $asset['usage_unit'] ?: 'units';
$m = function ($v) { return number_format((float) $v, 0); };
include '../../includes/header.php';
include '../../includes/sidebar.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h3 class="mb-0"><?= ap_e($asset['asset_name']); ?> <span class="text-muted fs-6"><?= ap_e($asset['asset_code']); ?></span><?= (int) $asset['is_productive'] ? ' <span class="badge" style="background:#E7F7EF;color:#0A6B43">productive equipment</span>' : ''; ?></h3>
        <div class="small text-muted"><?= ap_e($asset['asset_type']); ?> · acquired <?= ap_e($asset['acquisition_date']); ?> for RWF <?= $m($asset['acquisition_value']); ?> · value now RWF <?= $m($asset['current_value']); ?> · <?= ap_e($asset['status']); ?></div></div>
    <div class="d-flex gap-2"><a href="view.php?id=<?= $id; ?>" class="btn btn-sm btn-outline-secondary">Asset</a><a href="productivity_report.php" class="btn btn-sm btn-outline-primary"><i class="bi bi-graph-up"></i> Productivity report</a></div>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . ap_e($_GET[$k]) . '</div>'; } } ?>

<div class="row g-2 mb-3">
<?php foreach ($sum as $l => $x) { ?>
    <div class="col-md-4"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2">
        <div class="small text-muted"><?= ap_e($l); ?></div>
        <?php if ($x) { ?>
        <div class="fw-bold" style="font-size:1.15rem">RWF <?= $m($x['revenue']); ?> <span class="small fw-normal text-muted">revenue attributed</span></div>
        <div class="small">Net contribution <b class="<?= $x['net'] < 0 ? 'text-danger' : 'text-success'; ?>">RWF <?= $m($x['net']); ?></b> (costs <?= $m($x['costs']); ?> · depreciation <?= $m($x['depreciation']); ?>)</div>
        <div class="small text-muted">Usage <?= number_format($x['usage'], 0) . ' ' . ap_e($unit); ?><?= $x['utilization'] !== null ? ' · utilization ' . $x['utilization'] . '%' : ''; ?> · <?= (int) $x['jobs']; ?> sale lines · return <?= $x['roi'] === null ? '—' : $x['roi'] . '%'; ?></div>
        <?php } else { ?><div class="small text-muted">No data.</div><?php } ?>
    </div></div></div>
<?php } ?>
</div>

<div class="row g-3">
<div class="col-lg-7">
<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 fw-semibold">Services this asset supports</div>
    <div class="table-responsive"><table class="table table-sm align-middle mb-0" style="font-size:13px"><thead><tr class="table-light"><th class="ps-2">Service</th><th class="text-end">Share</th><th>Intended use</th><th></th></tr></thead><tbody>
    <?php foreach ($links as $l) { $w = $weights[(int) $l['product_id']] ?? [0, 0]; ?>
        <tr><td class="ps-2"><?= ap_e($l['product_name']); ?><?php if ($w[1] > 1) { ?><div class="small text-muted">shared with <?= $w[1] - 1; ?> other asset(s)</div><?php } ?></td>
            <td class="text-end"><?= $w[0] > 0 ? round((float) $l['weight'] / $w[0] * 100, 1) : 0; ?>%<div class="small text-muted">weight <?= (float) $l['weight']; ?></div></td><td class="small"><?= ap_e($l['intended_use'] ?: '—'); ?></td>
            <td class="text-end pe-2"><?php if ($canEdit) { ?><form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= $_SESSION['ap_csrf']; ?>"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="unlink"><input type="hidden" name="product_id" value="<?= (int) $l['product_id']; ?>"><button class="btn btn-link btn-sm p-0 text-danger" onclick="return confirm('Remove this service from the asset?');">Remove</button></form><?php } ?></td></tr>
    <?php } ?>
    <?php if (!$links) { ?><tr><td colspan="4" class="ps-2 text-muted small py-2">No service linked yet: link the services this asset is used for, so its revenue can be measured.</td></tr><?php } ?>
    </tbody></table></div>
    <?php if ($canEdit) { ?>
    <form method="post" class="row g-2 p-2 border-top"><input type="hidden" name="csrf" value="<?= $_SESSION['ap_csrf']; ?>"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="link">
        <div class="col-md-4"><select name="product_id" class="form-select form-select-sm" required><option value="">Service…</option><?php foreach ($svc as $pid => $n) { ?><option value="<?= $pid; ?>"><?= ap_e($n); ?><?= in_array($pid, array_map('intval', $linked), true) ? ' (linked: update)' : ''; ?></option><?php } ?></select></div>
        <div class="col-md-2"><input name="weight" type="number" min="1" max="1000" step="0.01" value="100" class="form-control form-control-sm" title="Weight among the assets of this service"></div>
        <div class="col-md-4"><input name="intended_use" maxlength="300" class="form-control form-control-sm" placeholder="Intended use (e.g. colour flyers)"></div>
        <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">Link</button></div>
        <div class="col-12 form-text mt-0">When several assets support one service, its equipment revenue is shared by their weights (two printers at 100 = 50% each), only on the days each asset is in service. The equipment share of each service is set in the Productivity report.</div>
    </form>
    <?php } ?>
</div></div>

<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="p-2 fw-semibold">Usage and running costs</div>
    <?php if ($canEdit) { ?>
    <form method="post" class="row g-2 px-2 pb-2"><input type="hidden" name="csrf" value="<?= $_SESSION['ap_csrf']; ?>"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="log">
        <div class="col-6 col-md-2"><select name="kind" class="form-select form-select-sm" id="apKind"><option value="usage">Usage</option><option value="cost">Cost</option></select></div>
        <div class="col-6 col-md-2"><input type="date" name="entry_date" value="<?= date('Y-m-d'); ?>" max="<?= date('Y-m-d'); ?>" class="form-control form-control-sm" required></div>
        <div class="col-6 col-md-3"><select name="product_id" class="form-select form-select-sm"><option value="">Service (optional)</option><?php foreach ($links as $l) { ?><option value="<?= (int) $l['product_id']; ?>"><?= ap_e($l['product_name']); ?></option><?php } ?></select></div>
        <div class="col-6 col-md-2 ap-q"><input name="quantity" type="number" min="0" step="0.01" class="form-control form-control-sm" placeholder="<?= ap_e($unit); ?>"></div>
        <div class="col-6 col-md-2 ap-a" style="display:none"><input name="amount" type="number" min="0" step="0.01" class="form-control form-control-sm" placeholder="RWF"></div>
        <div class="col-6 col-md-2"><input name="note" maxlength="255" class="form-control form-control-sm" placeholder="Note"></div>
        <div class="col-12 col-md-1"><button class="btn btn-sm btn-outline-primary w-100">Add</button></div>
    </form>
    <script>document.getElementById('apKind').addEventListener('change',function(){var c=this.value==='cost';document.querySelector('.ap-q').style.display=c?'none':'';document.querySelector('.ap-a').style.display=c?'':'none';});</script>
    <?php } ?>
    <div class="table-responsive"><table class="table table-sm mb-0" style="font-size:12.5px"><thead><tr class="table-light"><th class="ps-2">Date</th><th>Type</th><th>Service</th><th class="text-end">Quantity / amount</th><th>Note</th><th>By</th><th></th></tr></thead><tbody>
    <?php foreach ($log as $u) { ?><tr><td class="ps-2 text-nowrap"><?= ap_e($u['entry_date']); ?></td><td><?= $u['kind'] === 'cost' ? 'Cost' : 'Usage'; ?></td><td><?= ap_e($u['product_name'] ?: '—'); ?></td>
        <td class="text-end text-nowrap"><?= $u['kind'] === 'cost' ? 'RWF ' . $m($u['amount']) : number_format((float) $u['quantity'], 0) . ' ' . ap_e($unit); ?></td><td><?= ap_e($u['note']); ?></td><td><?= ap_e($u['by_name']); ?></td>
        <td class="text-end pe-2"><?php if ($canEdit) { ?><form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= $_SESSION['ap_csrf']; ?>"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="unlog"><input type="hidden" name="entry_id" value="<?= (int) $u['id']; ?>"><button class="btn btn-link btn-sm p-0 text-danger" onclick="return confirm('Remove this entry?');">×</button></form><?php } ?></td></tr><?php } ?>
    <?php if (!$log) { ?><tr><td colspan="7" class="ps-2 text-muted py-2">Nothing recorded yet.</td></tr><?php } ?>
    </tbody></table></div>
</div></div>
</div>

<div class="col-lg-5">
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <div class="fw-semibold mb-2">Use and capacity</div>
    <form method="post" class="row g-2"><input type="hidden" name="csrf" value="<?= $_SESSION['ap_csrf']; ?>"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="profile">
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_productive" value="1" id="apProd" <?= (int) $asset['is_productive'] ? 'checked' : ''; ?> <?= $canEdit ? '' : 'disabled'; ?>><label class="form-check-label small" for="apProd">Productive equipment: used to deliver services that earn revenue (printer, machine, vehicle…)</label></div></div>
        <div class="col-12"><label class="form-label small mb-0">Intended uses</label><textarea name="intended_uses" rows="3" maxlength="2000" class="form-control form-control-sm" <?= $canEdit ? '' : 'disabled'; ?> placeholder="What the asset is for, e.g. customer printing, flyers, internal documents"><?= ap_e($asset['intended_uses']); ?></textarea></div>
        <div class="col-6"><label class="form-label small mb-0">Usage unit</label><select name="usage_unit" class="form-select form-select-sm" <?= $canEdit ? '' : 'disabled'; ?>><option value="">—</option><?php foreach (AP_UNITS as $u) { ?><option <?= $asset['usage_unit'] === $u ? 'selected' : ''; ?>><?= $u; ?></option><?php } ?></select></div>
        <div class="col-6"><label class="form-label small mb-0">Capacity per day</label><input name="capacity_per_day" type="number" min="0" step="0.01" value="<?= ap_e($asset['capacity_per_day']); ?>" class="form-control form-control-sm" <?= $canEdit ? '' : 'disabled'; ?>></div>
        <div class="col-12 form-text mt-0">Utilization = usage recorded ÷ (capacity per day × days in service).</div>
        <?php if ($canEdit) { ?><div class="col-12"><button class="btn btn-sm btn-primary">Save</button></div><?php } ?>
    </form>
</div></div>
<?php $x = $sum['This year']; if ($x && $x['by_service']) { ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <div class="fw-semibold mb-2">Revenue attributed this year, by service</div>
    <?php $mx = max($x['by_service']); foreach ($x['by_service'] as $pid => $v) { ?>
        <div class="small d-flex justify-content-between"><span><?= ap_e($svc[$pid] ?? '#' . $pid); ?></span><span>RWF <?= $m($v); ?></span></div>
        <div class="progress mb-2" style="height:6px"><div class="progress-bar" style="width:<?= $mx > 0 ? round($v / $mx * 100) : 0; ?>%"></div></div>
    <?php } ?>
</div></div>
<?php } ?>
</div>
</div>
<?php include '../../includes/footer.php'; ?>