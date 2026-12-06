<?php
/**
 * NEW FILE: modules/skillbank/utilization.php — SKILL UTILIZATION RECORDS (Task 7.2, 7.3).
 * Every completed service with mapped skills gives one record per skill and per person who did the work. The roles are kept
 * apart: who recorded the sale, who delivered it, who delegated it, and the RM Tasker who completed it. The verification status
 * shown is the person's SkillBank status — using a skill does NOT verify it. People with skillbank.profiles see everyone;
 * others see their own records only.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_utilization.php';
sb_require($conn, 'view');
sku_ensure($conn);
$all = sbc($conn, 'profiles');
if (isset($_GET['sync']) && $all) { $r = sku_sync($conn, null, 3650); sb_go('utilization.php', 'success', 'Checked all sales: ' . $r['created'] . ' record(s) created, ' . $r['voided'] . ' voided.'); }
try { sku_sync($conn, null, 120); } catch (Throwable $e) { error_log('sku_sync: ' . $e->getMessage()); }
$f = ['type' => in_array($_GET['type'] ?? '', ['employee', 'tasker'], true) ? $_GET['type'] : '', 'skill' => (int) ($_GET['skill'] ?? 0), 'role' => isset(SKU_ROLES[$_GET['role'] ?? '']) ? $_GET['role'] : '',
    'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-90 days')), 'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d'),
    'voided' => !empty($_GET['voided'])];
$w = ["x.completed_on BETWEEN '" . $f['from'] . "' AND '" . $f['to'] . "'"];
if (!$f['voided']) { $w[] = "x.status = 'Active'"; }
if ($f['type']) { $w[] = "x.person_type = '" . $f['type'] . "'"; }
if ($f['skill']) { $w[] = 'x.skill_id = ' . $f['skill']; }
if ($f['role']) { $w[] = "x.role = '" . $f['role'] . "'"; }
if (!$all) { $w[] = "x.person_type = 'employee' AND x.person_id = " . (int) $SB_ME; }
$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT x.*, s.name skill, p.product_name, ru.names recorder, du.names delegator, eu.names employee, COALESCE(NULLIF(bp.business_name, ''), bp.name) tasker,
    (SELECT ps.status FROM sb_person_skills ps WHERE ps.person_type = x.person_type AND ps.person_id = x.person_id AND ps.skill_id = x.skill_id) status_now
    FROM sb_skill_use x JOIN sb_skills s ON s.id = x.skill_id LEFT JOIN products p ON p.id = x.product_id LEFT JOIN users ru ON ru.id = x.recorded_by LEFT JOIN users du ON du.id = x.delegated_by
    LEFT JOIN users eu ON x.person_type = 'employee' AND eu.id = x.person_id LEFT JOIN business_parties bp ON x.person_type = 'tasker' AND bp.id = x.person_id
    WHERE " . implode(' AND ', $w) . ' ORDER BY x.completed_on DESC, x.id DESC LIMIT 1000'), MYSQLI_ASSOC);
$skills = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM sb_skills WHERE is_active = 1 ORDER BY name'), MYSQLI_ASSOC);
$people = []; foreach ($rows as $r) { if ($r['status'] === 'Active') { $people[$r['person_type'] . $r['person_id']] = 1; } }
$unverified = count(array_filter($rows, function ($r) { return $r['status'] === 'Active' && !in_array($r['status_now'], SB_CONFIRMED, true); }));
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'utilization.php', 'Skill use at work', $all ? 'Skills used when services are delivered — recorded automatically from sales, deliveries and delegations' : 'Skills you used when delivering services');
?>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . sb_e($_GET[$k]) . '</div>'; } } ?>
<div class="row g-2 mb-2">
    <div class="col-6 col-md-3"><div class="sb-k"><div class="l">Records</div><div class="v"><?= count(array_filter($rows, function ($r) { return $r['status'] === 'Active'; })); ?></div><div class="s"><?= sb_e(date('d M Y', strtotime($f['from']))); ?> – <?= sb_e(date('d M Y', strtotime($f['to']))); ?></div></div></div>
    <div class="col-6 col-md-3"><div class="sb-k"><div class="l">People</div><div class="v"><?= count($people); ?></div></div></div>
    <div class="col-6 col-md-3"><div class="sb-k"><div class="l">Used but not verified</div><div class="v"><?= $unverified; ?></div><div class="s">candidates for an assessment</div></div></div>
    <div class="col-6 col-md-3"><div class="sb-k"><div class="l">Mapping</div><div class="s"><a href="service_skills.php">Service skills</a><?= $all ? ' · <a href="?sync=1">check all sales again</a>' : ''; ?></div></div></div>
</div>
<form class="d-flex flex-wrap gap-1 mb-2 small sb-form"><?php if ($all) { ?><select name="type" class="form-select form-select-sm" style="max-width:150px"><option value="">Employees &amp; Taskers</option><option value="employee" <?= $f['type'] === 'employee' ? 'selected' : ''; ?>>Employees</option><option value="tasker" <?= $f['type'] === 'tasker' ? 'selected' : ''; ?>>RM Taskers</option></select><?php } ?>
    <select name="skill" class="form-select form-select-sm" style="max-width:200px"><option value="0">All skills</option><?php foreach ($skills as $s) { ?><option value="<?= (int) $s['id']; ?>" <?= $f['skill'] === (int) $s['id'] ? 'selected' : ''; ?>><?= sb_e($s['name']); ?></option><?php } ?></select>
    <select name="role" class="form-select form-select-sm" style="max-width:240px"><option value="">All delivery roles</option><?php foreach (SKU_ROLES as $k => $l) { ?><option value="<?= $k; ?>" <?= $f['role'] === $k ? 'selected' : ''; ?>><?= sb_e($l); ?></option><?php } ?></select>
    <input type="date" name="from" value="<?= sb_e($f['from']); ?>" class="form-control form-control-sm" style="max-width:150px"><input type="date" name="to" value="<?= sb_e($f['to']); ?>" class="form-control form-control-sm" style="max-width:150px">
    <label class="d-flex align-items-center gap-1"><input type="checkbox" name="voided" value="1" <?= $f['voided'] ? 'checked' : ''; ?>> include voided</label><button class="btn btn-outline-secondary btn-sm">Filter</button></form>
<div class="sb-card p-0"><div class="table-responsive"><table class="table sb-tbl mb-0"><thead><tr><th>Completed</th><th>Performed by</th><th>Delivery role</th><th>Skill used</th><th>Service · reference</th><th>Sale recorded by</th><th>Delegated by</th><th>SkillBank status (then → now)</th></tr></thead><tbody>
<?php foreach ($rows as $r) { $void = $r['status'] !== 'Active'; ?>
<tr style="<?= $void ? 'opacity:.5' : ''; ?>"><td class="text-nowrap"><?= sb_e(date('d M Y', strtotime($r['completed_on']))); ?></td>
<td><?= $r['person_type'] === 'tasker' ? sb_e($r['tasker'] ?: '#' . $r['person_id']) . ' <span class="sb-muted">RM Tasker</span>' : sb_e($r['employee'] ?: '#' . $r['person_id']); ?></td>
<td class="small"><?= sb_e(SKU_ROLES[$r['role']] ?? $r['role']); ?></td><td><?= sb_e($r['skill']); ?></td>
<td><?= sb_e($r['product_name']); ?><div class="sb-muted"><a href="../sales/delivery.php?sale=<?= (int) $r['sale_id']; ?>">RM<?= str_pad((string) $r['sale_id'], 6, '0', STR_PAD_LEFT); ?></a><?= $r['delegation_id'] ? ' · <a href="../delegations/view.php?id=' . (int) $r['delegation_id'] . '">DL' . str_pad((string) $r['delegation_id'], 6, '0', STR_PAD_LEFT) . '</a>' : ''; ?><?= $r['task_id'] ? ' · <a href="../tasks/view.php?id=' . (int) $r['task_id'] . '">task #' . (int) $r['task_id'] . '</a>' : ''; ?></div></td>
<td class="small"><?= sb_e($r['recorder'] ?: '—'); ?></td><td class="small"><?= sb_e($r['delegator'] ?: '—'); ?></td>
<td class="small"><?= sb_e($r['verification_status']); ?><?= ($r['status_now'] ?: 'Not on profile') !== $r['verification_status'] ? ' → ' . sb_e($r['status_now'] ?: 'Not on profile') : ''; ?><?= $void ? '<div class="text-danger">Voided: ' . sb_e($r['void_reason']) . '</div>' : ''; ?></td></tr>
<?php } ?>
<?php if (!$rows) { ?><tr><td colspan="8" class="sb-muted text-center py-3">No record for this selection. Records appear when a service with mapped skills is delivered (Sales → Service delivery) or a delegation is completed.</td></tr><?php } ?>
</tbody></table></div></div>
<div class="sb-legend mt-1">A record shows that the skill was used; it never verifies the skill. Verification follows the SkillBank assessment procedure (Verification tab).</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>