<?php
/**
 * NEW FILE: modules/asset_management/investment_plans.php — ASSET INVESTMENT PLANS (Task 10, spec 19).
 * Future assets: what to buy, its estimated cost and date, the services it will support, its intended uses, the expected
 * monthly revenue and usage. Status Planned → Approved → Purchased (linked to the asset registered; its planned services and
 * uses are copied to the asset) or Dropped. Once purchased, the actual monthly revenue and the share of the investment
 * paid back are compared with the plan (here and in the Productivity report).
 * Viewing: asset_management.view; changes: asset_management.create / edit.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/asset_productivity.php';
require_role(['Admin', 'Manager']);
if (!access_can('asset_management.view', $conn)) { http_response_code(403); include '../../includes/access_denied.php'; exit; }
ap_ensure($conn);
$canEdit = access_can('asset_management.create', $conn) || access_can('asset_management.edit', $conn);
$me = (int) ($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['ap_csrf'])) { $_SESSION['ap_csrf'] = bin2hex(random_bytes(16)); }
$go = function (string $t, string $m, string $extra = '') { header('Location: investment_plans.php?' . $t . '=' . urlencode($m) . $extra); exit; };
$svc = ap_services($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) { http_response_code(403); include '../../includes/access_denied.php'; exit; }
    if (!hash_equals($_SESSION['ap_csrf'], (string) ($_POST['csrf'] ?? ''))) { $go('error', 'Your session expired. Please try again.'); }
    $pid = (int) ($_POST['plan_id'] ?? 0);
    try {
        if (($_POST['do'] ?? '') === 'save') {
            $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 150);
            if (mb_strlen($name) < 3) { throw new RuntimeException('Give the plan a name (what will be bought).'); }
            $cost = max(0, (float) ($_POST['est_cost'] ?? 0)); $rev = max(0, (float) ($_POST['expected_monthly_revenue'] ?? 0));
            $use = ($_POST['expected_monthly_usage'] ?? '') === '' ? null : max(0, (float) $_POST['expected_monthly_usage']);
            $unit = in_array($_POST['usage_unit'] ?? '', AP_UNITS, true) ? $_POST['usage_unit'] : null;
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['planned_date'] ?? '')) ? $_POST['planned_date'] : null;
            $type = mb_substr(trim((string) ($_POST['asset_type'] ?? '')), 0, 100); $uses = mb_substr(trim((string) ($_POST['intended_uses'] ?? '')), 0, 2000);
            $status = in_array($_POST['status'] ?? '', ['Planned', 'Approved', 'Dropped'], true) ? $_POST['status'] : 'Planned';
            $services = array_values(array_filter(array_map('intval', (array) ($_POST['services'] ?? [])), function ($i) use ($svc) { return isset($svc[$i]); }));
            if (!$services) { throw new RuntimeException('Choose at least one service the asset will support.'); }
            $now = date('Y-m-d H:i:s');
            if ($pid) {
                $s = mysqli_prepare($conn, "UPDATE asset_plans SET name = ?, asset_type = ?, est_cost = ?, planned_date = ?, expected_monthly_revenue = ?, expected_monthly_usage = ?, usage_unit = ?, intended_uses = ?, status = ?, updated_at = ? WHERE id = ? AND status <> 'Purchased'");
                mysqli_stmt_bind_param($s, 'ssdsddssssi', $name, $type, $cost, $date, $rev, $use, $unit, $uses, $status, $now, $pid); mysqli_stmt_execute($s);
            } else {
                $s = mysqli_prepare($conn, 'INSERT INTO asset_plans (name, asset_type, est_cost, planned_date, expected_monthly_revenue, expected_monthly_usage, usage_unit, intended_uses, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                mysqli_stmt_bind_param($s, 'ssdsddsssis', $name, $type, $cost, $date, $rev, $use, $unit, $uses, $status, $me, $now); mysqli_stmt_execute($s);
                $pid = (int) mysqli_insert_id($conn);
            }
            mysqli_query($conn, "DELETE FROM asset_plan_services WHERE plan_id = $pid");
            foreach ($services as $sid) { mysqli_query($conn, "INSERT INTO asset_plan_services (plan_id, product_id) VALUES ($pid, $sid)"); }
            $go('success', 'Plan saved.');
        }
        if (($_POST['do'] ?? '') === 'purchased') {
            $aid = (int) ($_POST['asset_id'] ?? 0);
            $plan = ap_rows($conn, "SELECT * FROM asset_plans WHERE id = $pid")[0] ?? null;
            $asset = ap_assets($conn, $aid)[$aid] ?? null;
            if (!$plan || !$asset) { throw new RuntimeException('Choose the asset that was bought for this plan.'); }
            if (ap_rows($conn, "SELECT id FROM asset_plans WHERE asset_id = $aid AND id <> $pid")) { throw new RuntimeException('This asset is already linked to another plan.'); }
            mysqli_query($conn, "UPDATE asset_plans SET status = 'Purchased', asset_id = $aid, updated_at = '" . date('Y-m-d H:i:s') . "' WHERE id = $pid");
            // the planned services and uses become the asset's (existing links are kept)
            $have = array_map('intval', array_column(ap_links($conn, $aid), 'product_id'));
            foreach (ap_rows($conn, "SELECT product_id FROM asset_plan_services WHERE plan_id = $pid") as $r) { if (!in_array((int) $r['product_id'], $have, true)) { ap_link($conn, $aid, (int) $r['product_id'], 100, 'Planned use (' . $plan['name'] . ')', $me); } }
            if (trim((string) $asset['intended_uses']) === '' && trim((string) $plan['intended_uses']) !== '') {
                $s = mysqli_prepare($conn, 'UPDATE assets SET intended_uses = ?, usage_unit = COALESCE(usage_unit, ?), is_productive = 1 WHERE id = ?');
                mysqli_stmt_bind_param($s, 'ssi', $plan['intended_uses'], $plan['usage_unit'], $aid); mysqli_stmt_execute($s);
            }
            $go('success', 'Plan marked Purchased and linked to ' . $asset['asset_code'] . '. Its services were added to the asset.');
        }
    } catch (RuntimeException $e) { $go('error', $e->getMessage()); }
}

$plans = ap_plans($conn);
$edit = null; if (!empty($_GET['edit'])) { foreach ($plans as $pl) { if ((int) $pl['id'] === (int) $_GET['edit']) { $edit = $pl; } } }
$editSvc = $edit ? array_map('intval', array_column(ap_rows($conn, 'SELECT product_id FROM asset_plan_services WHERE plan_id = ' . (int) $edit['id']), 'product_id')) : [];
$assets = ap_assets($conn);
$m = function ($v) { return number_format((float) $v, 0); };
include '../../includes/header.php';
include '../../includes/sidebar.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div><h3 class="mb-0">Asset investment plans</h3><div class="small text-muted">Future assets, the services they will support, and their expected vs actual returns</div></div>
    <div class="d-flex gap-2"><a href="index.php" class="btn btn-sm btn-outline-secondary">Assets</a><a href="productivity_report.php" class="btn btn-sm btn-outline-primary">Productivity report</a></div>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . ap_e($_GET[$k]) . '</div>'; } } ?>
<div class="row g-3">
<div class="col-lg-8">
<div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0" style="font-size:12.5px">
    <thead><tr class="table-light"><th class="ps-2">Plan</th><th>Status</th><th>Services</th><th class="text-end">Cost</th><th class="text-end">Expected / month</th><th class="text-end">Actual / month</th><th class="text-end">Paid back</th><th></th></tr></thead><tbody>
    <?php foreach ($plans as $pl) { $exp = (float) $pl['expected_monthly_revenue']; $act = $pl['actual']['monthly_revenue'] ?? null; ?>
    <tr><td class="ps-2"><b><?= ap_e($pl['name']); ?></b><div class="small text-muted"><?= ap_e($pl['asset_type'] ?: ''); ?><?= $pl['planned_date'] ? ' · planned ' . ap_e($pl['planned_date']) : ''; ?><?= $pl['asset_code'] ? ' · → ' . ap_e($pl['asset_code']) : ''; ?></div></td>
        <td><?= ap_e($pl['status']); ?></td><td class="small"><?= ap_e(implode(', ', $pl['services'])); ?></td><td class="text-end"><?= $m($pl['est_cost']); ?></td><td class="text-end"><?= $m($exp); ?></td>
        <td class="text-end"><?php if ($act !== null) { ?><span class="<?= $act < $exp ? 'text-danger' : 'text-success'; ?>"><?= $m($act); ?></span><div class="small text-muted"><?= $exp > 0 ? round($act / $exp * 100) . '% of plan' : ''; ?></div><?php } else { ?>—<?php } ?></td>
        <td class="text-end"><?= isset($pl['actual']['payback']) && $pl['actual']['payback'] !== null ? $pl['actual']['payback'] . '%' : '—'; ?></td>
        <td class="text-end pe-2 text-nowrap"><?php if ($canEdit && $pl['status'] !== 'Purchased') { ?><a href="?edit=<?= (int) $pl['id']; ?>" class="small">Edit</a>
            <form method="post" class="d-flex gap-1 mt-1"><input type="hidden" name="csrf" value="<?= $_SESSION['ap_csrf']; ?>"><input type="hidden" name="do" value="purchased"><input type="hidden" name="plan_id" value="<?= (int) $pl['id']; ?>">
                <select name="asset_id" class="form-select form-select-sm" style="max-width:150px" required><option value="">Bought as…</option><?php foreach ($assets as $aid => $a) { ?><option value="<?= $aid; ?>"><?= ap_e($a['asset_code'] . ' ' . $a['asset_name']); ?></option><?php } ?></select><button class="btn btn-sm btn-outline-success py-0">Purchased</button></form><?php } ?></td></tr>
    <?php } ?>
    <?php if (!$plans) { ?><tr><td colspan="8" class="ps-2 text-muted py-3">No plan yet. Add the assets you intend to buy, with the services they will support.</td></tr><?php } ?>
    </tbody></table></div></div></div>
</div>
<?php if ($canEdit) { ?>
<div class="col-lg-4"><div class="card border-0 shadow-sm"><div class="card-body">
    <div class="fw-semibold mb-2"><?= $edit ? 'Edit plan' : 'New plan'; ?></div>
    <form method="post" class="row g-2"><input type="hidden" name="csrf" value="<?= $_SESSION['ap_csrf']; ?>"><input type="hidden" name="do" value="save"><input type="hidden" name="plan_id" value="<?= (int) ($edit['id'] ?? 0); ?>">
        <div class="col-12"><label class="form-label small mb-0">What will be bought</label><input name="name" maxlength="150" required class="form-control form-control-sm" value="<?= ap_e($edit['name'] ?? ''); ?>" placeholder="e.g. Colour laser printer"></div>
        <div class="col-6"><label class="form-label small mb-0">Type</label><input name="asset_type" maxlength="100" class="form-control form-control-sm" value="<?= ap_e($edit['asset_type'] ?? ''); ?>"></div>
        <div class="col-6"><label class="form-label small mb-0">Planned date</label><input type="date" name="planned_date" class="form-control form-control-sm" value="<?= ap_e($edit['planned_date'] ?? ''); ?>"></div>
        <div class="col-6"><label class="form-label small mb-0">Estimated cost (RWF)</label><input type="number" min="0" step="1" name="est_cost" class="form-control form-control-sm" value="<?= ap_e($edit['est_cost'] ?? ''); ?>"></div>
        <div class="col-6"><label class="form-label small mb-0">Expected revenue / month</label><input type="number" min="0" step="1" name="expected_monthly_revenue" class="form-control form-control-sm" value="<?= ap_e($edit['expected_monthly_revenue'] ?? ''); ?>"></div>
        <div class="col-6"><label class="form-label small mb-0">Expected usage / month</label><input type="number" min="0" step="1" name="expected_monthly_usage" class="form-control form-control-sm" value="<?= ap_e($edit['expected_monthly_usage'] ?? ''); ?>"></div>
        <div class="col-6"><label class="form-label small mb-0">Unit</label><select name="usage_unit" class="form-select form-select-sm"><option value="">—</option><?php foreach (AP_UNITS as $u) { ?><option <?= ($edit['usage_unit'] ?? '') === $u ? 'selected' : ''; ?>><?= $u; ?></option><?php } ?></select></div>
        <div class="col-12"><label class="form-label small mb-0">Services it will support</label><div class="border rounded p-2" style="max-height:150px;overflow:auto"><?php foreach ($svc as $sid => $n) { ?><div class="form-check"><input class="form-check-input" type="checkbox" name="services[]" value="<?= $sid; ?>" id="ps<?= $sid; ?>" <?= in_array($sid, $editSvc, true) ? 'checked' : ''; ?>><label class="form-check-label small" for="ps<?= $sid; ?>"><?= ap_e($n); ?></label></div><?php } ?></div></div>
        <div class="col-12"><label class="form-label small mb-0">Intended uses</label><textarea name="intended_uses" rows="2" maxlength="2000" class="form-control form-control-sm"><?= ap_e($edit['intended_uses'] ?? ''); ?></textarea></div>
        <div class="col-6"><label class="form-label small mb-0">Status</label><select name="status" class="form-select form-select-sm"><?php foreach (['Planned', 'Approved', 'Dropped'] as $s) { ?><option <?= ($edit['status'] ?? 'Planned') === $s ? 'selected' : ''; ?>><?= $s; ?></option><?php } ?></select></div>
        <div class="col-6 d-flex align-items-end"><button class="btn btn-sm btn-primary w-100">Save plan</button></div>
    </form>
</div></div></div>
<?php } ?>
</div>
<?php include '../../includes/footer.php'; ?>