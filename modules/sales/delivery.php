<?php
/**
 * NEW FILE: modules/sales/delivery.php — SERVICE DELIVERY OF A SALE (Sales ↔ Delegations).
 * For each service of the sale that could be delegated: who delivers it and where it stands — not delivered yet (may be
 * delegated), delivered by RISE MOTIVE staff, delegated / delivered by an RM Tasker, or delegated with an open issue (the
 * follow-up stays open). Staff record an internal delivery here, which removes the Delegate option; the delegation history
 * (who delegated, to whom, when, agreed payment, payment status, completion) always stays visible.
 */
require '../../config/db.php';
require_role(['Admin', 'Manager', 'Employee']);
require_once '../../includes/access_control.php';
require_once '../../includes/dl_delivery.php';
require_once '../../includes/sb_utilization.php'; // NEW (Task 7): who delivered which service → skills used
$e = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); };
$me = (int) current_user_id(); $role = current_user_role();
$saleId = (int) ($_GET['sale'] ?? $_POST['sale'] ?? 0);
$sale = mysqli_fetch_assoc(mysqli_query($conn, "SELECT s.*, c.name customer FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.id = $saleId"));
if (!$sale) { header('Location: index.php?error=' . urlencode('Sale not found.')); exit; }
if ($role === 'Employee' && (int) $sale['recorded_by'] !== $me && !access_can('delegations.view', $conn)) { header('Location: index.php?error=' . urlencode('You may not open this sale.')); exit; }
if (empty($_SESSION['dld_csrf'])) { $_SESSION['dld_csrf'] = bin2hex(random_bytes(16)); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = false; $m = 'The page had expired. Please try again.';
    if (hash_equals($_SESSION['dld_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $item = (int) ($_POST['item'] ?? 0);
        $belongs = (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM sale_items WHERE id = $item AND sale_id = $saleId"));
        if (!$belongs) { $m = 'Line not found.'; }
        elseif (($_POST['do'] ?? '') === 'undo') { if (in_array($role, ['Admin', 'Manager'], true)) { [$ok, $m] = dld_undo($conn, $item, (string) ($_POST['reason'] ?? ''), $me); } else { $m = 'Only a Manager or an Admin removes a delivery record.'; } }
        else { [$ok, $m] = sku_record_delivery($conn, $item, (int) ($_POST['by'] ?? 0), (string) ($_POST['on'] ?? ''), (string) ($_POST['note'] ?? ''), $me); } // CHANGED (Task 7): any service line
        if ($ok) { try { sku_sync($conn, [$saleId]); } catch (Throwable $ex) { error_log('sku_sync: ' . $ex->getMessage()); } }
    }
    header('Location: delivery.php?sale=' . $saleId . '&' . ($ok ? 'success' : 'error') . '=' . urlencode($m)); exit;
}
$states = dld_states($conn, [$saleId]);
// NEW (Task 7): the other services of the sale (not offered for delegation) — who delivered them, and the skills used
try { sku_sync($conn, [$saleId]); } catch (Throwable $ex) { error_log('sku_sync: ' . $ex->getMessage()); }
$intAll = dld_internal($conn, [$saleId]);
$others = array_values(array_filter(mysqli_fetch_all(mysqli_query($conn, "SELECT si.id, p.product_name FROM sale_items si JOIN products p ON p.id = si.product_id WHERE si.sale_id = $saleId AND p.item_type = 'Service' ORDER BY si.id"), MYSQLI_ASSOC), function ($l) use ($states) { return !isset($states[(int) $l['id']]); }));
$skUse = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT x.sale_item_id, x.person_type, s.name skill, x.verification_status FROM sb_skill_use x JOIN sb_skills s ON s.id = x.skill_id WHERE x.sale_id = $saleId AND x.status = 'Active'"), MYSQLI_ASSOC) as $r) { $skUse[(int) $r['sale_item_id']][] = $r; }
$skLine = function (int $item) use ($skUse, $e) { if (empty($skUse[$item])) { return ''; } return '<div class="dv-muted mt-1"><i class="bi bi-patch-check"></i> Skills used: ' . implode(', ', array_map(function ($r) use ($e) { return $e($r['skill']) . ' (' . $e($r['verification_status']) . ')'; }, $skUse[$item])) . '</div>'; };
$staff = mysqli_fetch_all(mysqli_query($conn, "SELECT id, names FROM users WHERE is_active = 1 AND role IN ('Admin', 'Manager', 'Employee') ORDER BY names"), MYSQLI_ASSOC);
$pay = []; try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT p.delegation_id, SUM(p.amount) paid FROM dl_payments p JOIN dl_delegations d ON d.id = p.delegation_id WHERE d.sale_id = $saleId AND p.status <> 'Void' GROUP BY p.delegation_id"), MYSQLI_ASSOC) as $r) { $pay[(int) $r['delegation_id']] = (float) $r['paid']; } } catch (Throwable $ex) { }
$hist = mysqli_fetch_all(mysqli_query($conn, "SELECT d.*, p.product_name, COALESCE(NULLIF(bp.business_name, ''), bp.name) tasker, u.names by_name FROM dl_delegations d LEFT JOIN products p ON p.id = d.product_id
    LEFT JOIN business_parties bp ON bp.id = d.party_id LEFT JOIN users u ON u.id = d.created_by WHERE d.sale_id = $saleId ORDER BY d.id"), MYSQLI_ASSOC);
$canDelegate = access_can('delegations.create', $conn) && $sale['status'] !== 'Cancelled';
$colors = ['open' => 'bg-secondary', 'internal' => 'bg-success', 'tasker_done' => 'bg-success', 'delegated' => 'bg-primary', 'issue' => 'bg-danger'];
include '../../includes/header.php'; include '../../includes/sidebar.php';
?>
<style>.dv-tbl td,.dv-tbl th{font-size:12.5px;vertical-align:middle;padding:5px 8px}.dv-tbl th{color:#5B6275;background:#F7F8FB}.dv-muted{font-size:11.5px;color:#8A90A2}</style>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
  <div><h3 class="mb-0">Service delivery — sale RM<?= str_pad((string) $saleId, 6, '0', STR_PAD_LEFT); ?></h3><div class="small text-muted"><?= $e($sale['customer'] ?: 'Walk-in'); ?> · <?= date('d M Y', strtotime($sale['sale_date'])); ?> · <?= $e($sale['status']); ?></div></div>
  <div class="d-flex gap-2"><a class="btn btn-light border btn-sm" href="index.php">Sales</a><a class="btn btn-outline-primary btn-sm" target="_blank" href="invoice.php?id=<?= $saleId; ?>">Invoice</a></div>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { ?><div class="alert alert-<?= $c; ?> py-2 small"><?= $e($_GET[$k]); ?></div><?php } } ?>
<div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table dv-tbl mb-0" data-no-pager>
<thead><tr><th>Service</th><th>Delivery status</th><th>Details</th><th></th></tr></thead><tbody>
<?php if (!$states) { ?><tr><td colspan="4" class="dv-muted">This sale has no service that RM Taskers may deliver (all delivered by RISE MOTIVE as usual).</td></tr><?php } ?>
<?php foreach ($states as $item => $s) { $d = $s['delegation']; $i = $s['internal']; ?><tr>
  <td class="fw-semibold"><?= $e($s['product']); ?></td>
  <td><span class="badge <?= $colors[$s['state']]; ?>"><?= $e($s['label']); ?></span></td>
  <td class="small"><?= $skLine((int) $item); ?><?php if ($i) { ?>Delivered by <b><?= $e($i[1] ?: '—'); ?></b> on <?= date('d M Y', strtotime($i[2])); ?><?= $i[3] !== '' ? ' — ' . $e($i[3]) : ''; ?>
      <?php } elseif ($d) { ?><a href="../delegations/view.php?id=<?= (int) $d['id']; ?>">DL<?= str_pad((string) $d['id'], 6, '0', STR_PAD_LEFT); ?></a> · <?= $e($d['status']); ?><?= (int) $d['open_issues'] ? ' · <span class="text-danger">' . (int) $d['open_issues'] . ' open issue / dispute — follow-up continues</span>' : ''; ?>
      <?php } else { ?><span class="dv-muted">Delegate it to an RM Tasker, or record that RISE MOTIVE delivered it.</span><?php } ?></td>
  <td class="text-nowrap">
    <?php if ($s['state'] === 'open') { ?>
      <?php if ($canDelegate) { ?><a href="../delegations/new.php?item=<?= (int) $item; ?>" class="btn btn-warning btn-sm py-0"><i class="bi bi-people"></i> Delegate</a><?php } ?>
      <button type="button" class="btn btn-outline-success btn-sm py-0" data-bs-toggle="collapse" data-bs-target="#dv<?= (int) $item; ?>">Delivered by RISE MOTIVE</button>
    <?php } elseif ($s['state'] === 'internal' && $i[0] === 'recorded' && in_array($role, ['Admin', 'Manager'], true)) { ?>
      <form method="post" class="d-flex gap-1" onsubmit="var r=prompt('Why remove this delivery record?');if(!r){return false;}this.reason.value=r;"><input type="hidden" name="csrf" value="<?= $e($_SESSION['dld_csrf']); ?>"><input type="hidden" name="sale" value="<?= $saleId; ?>"><input type="hidden" name="item" value="<?= (int) $item; ?>"><input type="hidden" name="do" value="undo"><input type="hidden" name="reason"><button class="btn btn-link btn-sm p-0 text-danger">remove record</button></form>
    <?php } ?></td></tr>
  <?php if ($s['state'] === 'open') { ?><tr class="collapse" id="dv<?= (int) $item; ?>"><td colspan="4">
    <form method="post" class="row g-2 align-items-end small"><input type="hidden" name="csrf" value="<?= $e($_SESSION['dld_csrf']); ?>"><input type="hidden" name="sale" value="<?= $saleId; ?>"><input type="hidden" name="item" value="<?= (int) $item; ?>">
      <div class="col-md-3"><label class="dv-muted d-block">Delivered by</label><select name="by" class="form-select form-select-sm" required><?php foreach ($staff as $u) { ?><option value="<?= (int) $u['id']; ?>"<?= (int) $u['id'] === $me ? ' selected' : ''; ?>><?= $e($u['names']); ?></option><?php } ?></select></div>
      <div class="col-md-2"><label class="dv-muted d-block">Date</label><input type="date" name="on" value="<?= date('Y-m-d'); ?>" min="<?= $e(substr((string) $sale['sale_date'], 0, 10)); ?>" max="<?= date('Y-m-d'); ?>" class="form-control form-control-sm" required></div>
      <div class="col-md-5"><label class="dv-muted d-block">Note (e.g. customer confirmed it works)</label><input name="note" maxlength="500" class="form-control form-control-sm"></div>
      <div class="col-md-2"><button class="btn btn-success btn-sm w-100">Record delivery</button></div></form></td></tr><?php } ?>
<?php } ?>
</tbody></table></div></div>
<?php if ($others) { // NEW (Task 7) ?>
<h6>Other services of this sale <span class="dv-muted">· delivered by RISE MOTIVE staff (not offered for delegation)</span></h6>
<div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table dv-tbl mb-0" data-no-pager><thead><tr><th>Service</th><th>Delivered by</th><th></th></tr></thead><tbody>
<?php foreach ($others as $o) { $oi = $intAll[(int) $o['id']] ?? null; ?><tr><td class="fw-semibold"><?= $e($o['product_name']); ?><?= $skLine((int) $o['id']); ?></td>
  <td class="small"><?= $oi ? 'Delivered by <b>' . $e($oi[1] ?: '—') . '</b> on ' . date('d M Y', strtotime($oi[2])) . ($oi[3] !== '' ? ' — ' . $e($oi[3]) : '') : '<span class="dv-muted">Not recorded yet — record who delivered it, so the skills used are recognised.</span>'; ?></td>
  <td class="text-nowrap"><?php if (!$oi) { ?><button type="button" class="btn btn-outline-success btn-sm py-0" data-bs-toggle="collapse" data-bs-target="#dvo<?= (int) $o['id']; ?>">Record who delivered it</button><?php } elseif ($oi[0] === 'recorded' && in_array($role, ['Admin', 'Manager'], true)) { ?>
    <form method="post" onsubmit="var r=prompt('Why remove this delivery record?');if(!r){return false;}this.reason.value=r;"><input type="hidden" name="csrf" value="<?= $e($_SESSION['dld_csrf']); ?>"><input type="hidden" name="sale" value="<?= $saleId; ?>"><input type="hidden" name="item" value="<?= (int) $o['id']; ?>"><input type="hidden" name="do" value="undo"><input type="hidden" name="reason"><button class="btn btn-link btn-sm text-danger p-0">Remove the record</button></form><?php } ?></td></tr>
  <?php if (!$oi) { ?><tr class="collapse" id="dvo<?= (int) $o['id']; ?>"><td colspan="3"><form method="post" class="row g-2 align-items-end small"><input type="hidden" name="csrf" value="<?= $e($_SESSION['dld_csrf']); ?>"><input type="hidden" name="sale" value="<?= $saleId; ?>"><input type="hidden" name="item" value="<?= (int) $o['id']; ?>">
    <div class="col-md-3"><label class="dv-muted d-block">Delivered by</label><select name="by" class="form-select form-select-sm" required><?php foreach ($staff as $u) { ?><option value="<?= (int) $u['id']; ?>"<?= (int) $u['id'] === $me ? ' selected' : ''; ?>><?= $e($u['names']); ?></option><?php } ?></select></div>
    <div class="col-md-2"><label class="dv-muted d-block">Date</label><input type="date" name="on" value="<?= date('Y-m-d'); ?>" min="<?= $e(substr((string) $sale['sale_date'], 0, 10)); ?>" max="<?= date('Y-m-d'); ?>" class="form-control form-control-sm" required></div>
    <div class="col-md-5"><label class="dv-muted d-block">Note</label><input name="note" maxlength="500" class="form-control form-control-sm"></div>
    <div class="col-md-2"><button class="btn btn-success btn-sm w-100">Record</button></div></form></td></tr><?php } ?>
<?php } ?>
</tbody></table></div></div>
<?php } ?>
<?php if ($hist) { ?>
<h6>Delegation history of this sale</h6>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table dv-tbl mb-0" data-no-pager>
<thead><tr><th>Delegation</th><th>Service</th><th>Delegated by</th><th>RM Tasker</th><th>Date</th><th class="text-end">Agreed payment</th><th class="text-end">Paid</th><th>Status</th></tr></thead><tbody>
<?php foreach ($hist as $h) { ?><tr><td><a href="../delegations/view.php?id=<?= (int) $h['id']; ?>">DL<?= str_pad((string) $h['id'], 6, '0', STR_PAD_LEFT); ?></a></td><td><?= $e($h['product_name']); ?></td><td><?= $e($h['by_name'] ?: '—'); ?></td><td><?= $e($h['tasker'] ?: '—'); ?></td>
  <td class="text-nowrap"><?= $h['created_at'] ? date('d M Y', strtotime($h['created_at'])) : '—'; ?></td><td class="text-end">RWF <?= number_format((float) ($h['pay_due'] ?? $h['pay_exp']), 0); ?> <span class="dv-muted">(<?= rtrim(rtrim(number_format((float) $h['rate_pct'], 2), '0'), '.'); ?>%)</span></td>
  <td class="text-end">RWF <?= number_format($pay[(int) $h['id']] ?? 0, 0); ?></td><td><?= $e($h['status']); ?><?= $h['completed_at'] ? '<div class="dv-muted">completed ' . date('d M Y', strtotime($h['completed_at'])) . '</div>' : ''; ?></td></tr><?php } ?>
</tbody></table></div></div>
<?php } ?>
<?php include '../../includes/footer.php'; ?>