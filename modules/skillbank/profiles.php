<?php
/**
 * NEW FILE: modules/skillbank/profiles.php — EMPLOYEE SKILLS PROFILES (skillbank.profiles).
 * Every active employee with confirmed / declared counts; filter by skill and status to find who can do what.
 */
require __DIR__ . '/common.php';
if (!sbc($conn, 'profiles') && !sbc($conn, 'audit')) { sb_require($conn, 'profiles'); }
$where = 'u.is_active = 1'; $types = ''; $vals = [];
$fd = (int) ($_GET['dep'] ?? 0); if ($fd) { $where .= ' AND u.department_id = ' . $fd; }
$fk = (int) ($_GET['skill'] ?? 0);
$fl = (string) ($_GET['has'] ?? 'confirmed');
if ($fk) {
    $st = $fl === 'any' ? '' : " AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven')";
    $where .= " AND EXISTS (SELECT 1 FROM sb_person_skills ps WHERE ps.person_type = 'employee' AND ps.person_id = u.id AND ps.skill_id = $fk$st)";
}
$q = trim((string) ($_GET['q'] ?? '')); if ($q !== '') { $where .= ' AND u.names LIKE ?'; $types = 's'; $vals = ["%$q%"]; }
$run = function (string $sql) use ($conn, $types, $vals) { $s = mysqli_prepare($conn, $sql); if ($types) { mysqli_stmt_bind_param($s, $types, ...$vals); } mysqli_stmt_execute($s); return mysqli_stmt_get_result($s); };
$from = "FROM users u LEFT JOIN departments d ON d.id = u.department_id LEFT JOIN sb_audits a ON a.user_id = u.id WHERE $where";
$total = (int) mysqli_fetch_row($run("SELECT COUNT(*) $from"))[0];
[$page, $per, $off] = tk_paging($total);
[$col, $dir] = tk_sort(['name' => 'u.names', 'dep' => 'd.name', 'confirmed' => 'confirmed', 'proven' => 'proven'], 'name');
$cnt = function (string $in) { return "(SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.person_type = 'employee' AND ps.person_id = u.id AND ps.status IN ($in))"; };
$rows = mysqli_fetch_all($run("SELECT u.id, u.names, u.role, d.name department, a.status audit_status,
    {$cnt("'Verified', 'Partially Verified', 'Workplace Proven'")} confirmed, {$cnt("'Workplace Proven'")} proven, {$cnt("'Declared', 'Not Verified'")} declared,
    {$cnt("'Under Assessment'")} assessing, {$cnt("'Needs Reassessment', 'Expired'")} attention $from ORDER BY $col $dir, u.names LIMIT $per OFFSET $off"), MYSQLI_ASSOC);
$deps = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments ORDER BY name'), MYSQLI_ASSOC), 'name', 'id');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'profiles.php', 'Employee skills profiles');
?>
<div class="sb-card">
<form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
    <input name="q" value="<?= sb_e($q); ?>" class="form-control form-control-sm" style="max-width:180px" placeholder="Search employee">
    <select name="dep" class="form-select form-select-sm" style="max-width:180px"><option value="">All departments</option><?php foreach ($deps as $id => $d) { ?><option value="<?= $id; ?>"<?= $fd === $id ? ' selected' : ''; ?>><?= sb_e($d); ?></option><?php } ?></select>
    <div style="max-width:240px"><?= str_replace('<option value="' . $fk . '">', '<option value="' . $fk . '" selected>', str_replace('Choose a skill…', 'Any skill', sb_skill_select($conn, 'skill'))); ?></div>
    <select name="has" class="form-select form-select-sm" style="max-width:170px"><option value="confirmed"<?= $fl !== 'any' ? ' selected' : ''; ?>>verified / proven</option><option value="any"<?= $fl === 'any' ? ' selected' : ''; ?>>incl. declared</option></select>
    <button class="btn btn-outline-primary btn-sm">Filter</button></form>
<?php if (!$rows) { ?><div class="sb-muted text-center py-3">No employee matches these filters.</div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"><tr><?= tk_th('Employee', 'name'); ?><?= tk_th('Department', 'dep'); ?><?= tk_th('Verified', 'confirmed', 'text-end'); ?><?= tk_th('Proven at work', 'proven', 'text-end'); ?>
    <th class="text-end">Declared only</th><th class="text-end">Assessing</th><th class="text-end">Attention</th><th>Audit</th></tr>
<?php foreach ($rows as $r) { ?><tr><td><a href="profile.php?user=<?= (int) $r['id']; ?>" class="fw-semibold text-decoration-none"><?= sb_e($r['names']); ?></a> <span class="sb-muted"><?= sb_e($r['role']); ?></span></td>
    <td class="small"><?= sb_e($r['department'] ?? '—'); ?></td><td class="text-end"><?= (int) $r['confirmed']; ?></td><td class="text-end"><?= (int) $r['proven']; ?></td>
    <td class="text-end"><?= (int) $r['declared']; ?></td><td class="text-end"><?= (int) $r['assessing']; ?></td><td class="text-end"><?= (int) $r['attention'] ? '<span class="text-danger">' . (int) $r['attention'] . '</span>' : '0'; ?></td>
    <td class="small"><?= sb_e($r['audit_status'] ?: 'Not started'); ?></td></tr><?php } ?>
</table></div>
<?= tk_nav($total, $page, $per, 'employees'); ?><?php } ?>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>