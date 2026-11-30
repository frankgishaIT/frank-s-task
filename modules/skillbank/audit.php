<?php
/**
 * NEW FILE: modules/skillbank/audit.php — INITIAL SKILLS AUDIT of existing employees.
 * Without ?user: every active employee with their audit status and skill counts. With ?user=ID: record their skills
 * in one go (all as Declared — the audit establishes the profile; verification follows in the Verification Centre),
 * then mark the audit completed. Nobody audits themselves.
 */
require __DIR__ . '/common.php';
sb_require($conn, 'audit');
$uid = (int) ($_GET['user'] ?? 0);
$me = $SB_ME;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';

if (!$uid) {
    $k = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) n, SUM(CASE WHEN a.status = 'Completed' THEN 1 ELSE 0 END) done, SUM(CASE WHEN a.status = 'In progress' THEN 1 ELSE 0 END) prog
        FROM users u LEFT JOIN sb_audits a ON a.user_id = u.id WHERE u.is_active = 1"));
    $where = 'u.is_active = 1'; $types = ''; $vals = [];
    $fs = (string) ($_GET['st'] ?? '');
    if ($fs === 'none') { $where .= ' AND a.user_id IS NULL'; } elseif (in_array($fs, ['In progress', 'Completed'], true)) { $where .= " AND a.status = '$fs'"; }
    $fd = (int) ($_GET['dep'] ?? 0); if ($fd) { $where .= ' AND u.department_id = ' . $fd; }
    $q = trim((string) ($_GET['q'] ?? '')); if ($q !== '') { $where .= ' AND u.names LIKE ?'; $types = 's'; $vals = ["%$q%"]; }
    $run = function (string $sql) use ($conn, $types, $vals) { $s = mysqli_prepare($conn, $sql); if ($types) { mysqli_stmt_bind_param($s, $types, ...$vals); } mysqli_stmt_execute($s); return mysqli_stmt_get_result($s); };
    $from = "FROM users u LEFT JOIN sb_audits a ON a.user_id = u.id LEFT JOIN departments d ON d.id = u.department_id WHERE $where";
    $total = (int) mysqli_fetch_row($run("SELECT COUNT(*) $from"))[0];
    [$page, $per, $off] = tk_paging($total);
    [$col, $dir] = tk_sort(['name' => 'u.names', 'dep' => 'd.name', 'status' => 'a.status'], 'name');
    $rows = mysqli_fetch_all($run("SELECT u.id, u.names, u.role, d.name department, a.status audit_status, a.completed_at,
        (SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.person_type = 'employee' AND ps.person_id = u.id) skills,
        (SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.person_type = 'employee' AND ps.person_id = u.id AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven')) confirmed
        $from ORDER BY $col $dir, u.names LIMIT $per OFFSET $off"), MYSQLI_ASSOC);
    $deps = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments ORDER BY name'), MYSQLI_ASSOC), 'name', 'id');
    sb_tabs($conn, 'audit.php', 'Initial skills audit', 'Every employee, including existing ones, gets a skills profile');
    $n = (int) $k['n']; $done = (int) $k['done']; $prog = (int) $k['prog'];
    ?>
    <div class="row g-2 mb-3">
        <div class="col-6 col-md-3"><div class="sb-k"><div class="l">Active employees</div><div class="v"><?= $n; ?></div></div></div>
        <div class="col-6 col-md-3"><div class="sb-k"><div class="l">Audit completed</div><div class="v"><?= $done; ?></div><div class="s"><?= $n ? round($done / $n * 100) : 0; ?>%</div></div></div>
        <div class="col-6 col-md-3"><div class="sb-k"><div class="l">In progress</div><div class="v"><?= $prog; ?></div></div></div>
        <div class="col-6 col-md-3"><div class="sb-k"><div class="l">Not started</div><div class="v"><?= $n - $done - $prog; ?></div></div></div>
    </div>
    <div class="sb-card">
    <form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
        <select name="st" class="form-select form-select-sm" style="max-width:170px"><option value="">All statuses</option><option value="none"<?= $fs === 'none' ? ' selected' : ''; ?>>Not started</option>
            <option<?= $fs === 'In progress' ? ' selected' : ''; ?>>In progress</option><option<?= $fs === 'Completed' ? ' selected' : ''; ?>>Completed</option></select>
        <select name="dep" class="form-select form-select-sm" style="max-width:190px"><option value="">All departments</option><?php foreach ($deps as $id => $d) { ?><option value="<?= $id; ?>"<?= $fd === $id ? ' selected' : ''; ?>><?= sb_e($d); ?></option><?php } ?></select>
        <input name="q" value="<?= sb_e($q); ?>" class="form-control form-control-sm" style="max-width:180px" placeholder="Search employee">
        <button class="btn btn-outline-primary btn-sm">Filter</button></form>
    <?php if (!$rows) { ?><div class="sb-muted text-center py-3">No employee matches these filters.</div><?php } else { ?>
    <div class="table-responsive"><table class="table sb-tbl mb-0"><tr><?= tk_th('Employee', 'name'); ?><?= tk_th('Department', 'dep'); ?><?= tk_th('Audit', 'status'); ?><th class="text-end">Skills on profile</th><th class="text-end">Verified</th><th></th></tr>
    <?php foreach ($rows as $r) { ?><tr><td><a href="profile.php?user=<?= (int) $r['id']; ?>" class="text-decoration-none fw-semibold"><?= sb_e($r['names']); ?></a> <span class="sb-muted"><?= sb_e($r['role']); ?></span></td>
        <td class="small"><?= sb_e($r['department'] ?? '—'); ?></td>
        <td><?= $r['audit_status'] ? '<span class="sb-pill" style="background:' . ($r['audit_status'] === 'Completed' ? '#E7F7EF;color:#0A6B43' : '#FFF4D6;color:#6B4E00') . '">' . sb_e($r['audit_status']) . '</span>' : '<span class="sb-pill" style="background:#F1F2F6;color:#5B6275">Not started</span>'; ?>
            <?= $r['completed_at'] ? '<span class="sb-muted"> ' . date('d M Y', strtotime($r['completed_at'])) . '</span>' : ''; ?></td>
        <td class="text-end"><?= (int) $r['skills']; ?></td><td class="text-end"><?= (int) $r['confirmed']; ?></td>
        <td class="text-end"><?= (int) $r['id'] === $me ? '<span class="sb-muted">your own</span>' : '<a href="audit.php?user=' . (int) $r['id'] . '" class="btn btn-outline-primary btn-sm py-0">' . ($r['audit_status'] ? 'Continue' : 'Start audit') . '</a>'; ?></td></tr><?php } ?>
    </table></div>
    <?= tk_nav($total, $page, $per, 'employees'); ?><?php } ?>
    </div>
    <?php
    include __DIR__ . '/../../includes/footer.php';
    exit;
}

$u = mysqli_fetch_assoc(mysqli_query($conn, "SELECT u.*, d.name department FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = $uid"));
if (!$u) { sb_go('audit.php', 'error', 'Employee not found.'); }
sb_tabs($conn, 'audit.php', 'Skills audit: ' . $u['names'], trim(($u['department'] ?? '') . ' · ' . $u['role'], ' ·'));
if ($uid === $me) { echo '<div class="alert alert-warning small">You cannot audit your own skills. Declare them from <a href="profile.php">My skills profile</a>; another auditor records the audit.</div>'; include __DIR__ . '/../../includes/footer.php'; exit; }
$audit = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sb_audits WHERE user_id = $uid"));
$existing = [];
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sb_person_skills WHERE person_type = 'employee' AND person_id = $uid"), MYSQLI_ASSOC) as $r) { $existing[(int) $r['skill_id']] = $r; }
$opts = sb_skill_options($conn);
$names = sb_users($conn);
?>
<div class="mb-2"><a href="audit.php" class="small text-decoration-none">← All employees</a> · <a href="profile.php?user=<?= $uid; ?>" class="small text-decoration-none">Skills profile</a></div>
<div class="row g-3">
<div class="col-xl-8">
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="audit_bulk"><input type="hidden" name="user" value="<?= $uid; ?>">
<div class="sb-card"><div class="d-flex justify-content-between align-items-center"><h6 class="mb-1">Record skills</h6><button class="btn btn-primary btn-sm">Save as Declared</button></div>
<div class="sb-legend mb-2">Choose a level for each skill the employee has (from interview, CV, supervisor knowledge). Everything recorded here is <b>Declared</b>; assessment and verification follow.</div>
<?php if (!$opts) { ?><div class="sb-muted">No skills are defined yet. <?= sbc($conn, 'taxonomy') ? '<a href="skill_edit.php">Add skills</a> first.' : 'Ask an administrator to add skills to the taxonomy.'; ?></div><?php } ?>
<?php foreach ($opts as $cat => $skills) { ?>
    <div class="fw-semibold small mt-2" style="color:#0B1A8C"><?= sb_e($cat); ?></div>
    <table class="table sb-tbl mb-1">
    <?php foreach ($skills as $s) { $sid = (int) $s['id']; $ex = $existing[$sid] ?? null; $locked = $ex && !in_array($ex['status'], ['Declared', 'Not Verified'], true); ?>
        <tr><td style="width:40%"><?= sb_e($s['name']); ?> <span class="sb-muted">· required <?= sb_level((int) $s['required_level']); ?></span></td>
        <?php if ($locked) { ?><td colspan="2"><?= sb_pill($ex['status']); ?> <span class="sb-muted"><?= sb_level($ex['verified_level'] !== null ? (int) $ex['verified_level'] : null); ?> — managed in the Verification Centre</span></td>
        <?php } else { ?><td style="width:22%"><?= sb_level_select('lvl[' . $sid . ']', $ex ? (int) $ex['declared_level'] : null); ?></td>
            <td><input name="note[<?= $sid; ?>]" class="form-control form-control-sm" maxlength="500" value="<?= sb_e($ex['declared_note'] ?? ''); ?>" placeholder="Basis (interview, CV, observed work)"></td><?php } ?></tr>
    <?php } ?></table>
<?php } ?>
<?php if ($opts) { ?><button class="btn btn-primary btn-sm mt-2">Save as Declared</button><?php } ?>
</div>
</form>
</div>
<div class="col-xl-4">
<div class="sb-card"><h6>Audit status</h6>
    <div class="small mb-2"><?= $audit ? '<b>' . sb_e($audit['status']) . '</b> · started ' . date('d M Y', strtotime($audit['started_at'])) . ' by ' . sb_e($names[(int) $audit['started_by']] ?? '') : 'Not started'; ?>
        <?= $audit && $audit['completed_at'] ? '<br>Completed ' . date('d M Y', strtotime($audit['completed_at'])) . ' by ' . sb_e($names[(int) $audit['completed_by']] ?? '') : ''; ?>
        <?= $audit && $audit['notes'] ? '<div class="sb-muted">' . sb_e($audit['notes']) . '</div>' : ''; ?></div>
    <form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="audit_status"><input type="hidden" name="user" value="<?= $uid; ?>">
        <div class="mb-1"><label>Notes (sources used, follow-up)</label><textarea name="notes" class="form-control" rows="2"><?= sb_e($audit['notes'] ?? ''); ?></textarea></div>
        <button name="status" value="Completed" class="btn btn-success btn-sm"><?= $audit && $audit['status'] === 'Completed' ? 'Save notes (completed)' : 'Mark audit completed'; ?></button>
        <?php if ($audit && $audit['status'] === 'Completed') { ?><button name="status" value="In progress" class="btn btn-outline-secondary btn-sm">Reopen</button><?php } ?></form>
    <div class="sb-muted mt-2">The employee is notified when the audit is completed and can request corrections.</div>
</div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>