<?php
/** NEW FILE: modules/skillbank/applications.php — job applications from the Customer Portal and the Learning Centre website (skillbank.recruit). */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_recruit.php';
sb_require($conn, 'recruit');
sbr_ensure($conn);
$fo = (int) ($_GET['opp'] ?? 0);
$opp = $fo ? sbr_opp($conn, $fo) : null;
$fs = (string) ($_GET['st'] ?? '');
$where = '1 = 1'; $types = ''; $vals = [];
if ($opp) { $where .= ' AND a.opp_id = ' . $fo; }
if ($fs === 'open') { $where .= " AND a.status IN ('" . implode("','", SBR_APP_OPEN) . "')"; } elseif (in_array($fs, SBR_APP_STATUSES, true)) { $where .= " AND a.status = '$fs'"; }
$q = trim((string) ($_GET['q'] ?? '')); if ($q !== '') { $where .= ' AND (a.full_name LIKE ? OR a.ref LIKE ? OR a.phone LIKE ?)'; $types = 'sss'; $vals = ["%$q%", "%$q%", "%$q%"]; }
$run = function (string $sql) use ($conn, $types, $vals) { $s = mysqli_prepare($conn, $sql); if ($types) { mysqli_stmt_bind_param($s, $types, ...$vals); } mysqli_stmt_execute($s); return mysqli_stmt_get_result($s); };
$from = "FROM sb_applications a JOIN sb_opportunities o ON o.id = a.opp_id WHERE $where";
$total = (int) mysqli_fetch_row($run("SELECT COUNT(*) $from"))[0];
[$page, $per, $off] = tk_paging($total);
[$col, $dir] = tk_sort(['date' => 'a.id', 'name' => 'a.full_name', 'status' => 'a.status'], 'date', 'desc');
$rows = mysqli_fetch_all($run("SELECT a.*, o.title, (SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.person_type = 'candidate' AND ps.person_id = a.id) skills,
    (SELECT COUNT(*) FROM sb_person_skills ps WHERE ps.person_type = 'candidate' AND ps.person_id = a.id AND ps.status IN ('Verified', 'Partially Verified', 'Workplace Proven')) verified
    $from ORDER BY $col $dir LIMIT $per OFFSET $off"), MYSQLI_ASSOC);
$opps = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, title FROM sb_opportunities ORDER BY id DESC'), MYSQLI_ASSOC), 'title', 'id');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'opportunities.php', $opp ? 'Applications: ' . $opp['title'] : 'Job applications');
?>
<div class="mb-2"><a href="opportunities.php" class="small text-decoration-none">← Recruitment</a></div>
<div class="sb-card">
<form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
    <select name="opp" class="form-select form-select-sm" style="max-width:240px"><option value="">All opportunities</option><?php foreach ($opps as $oid => $t) { ?><option value="<?= $oid; ?>"<?= $fo === $oid ? ' selected' : ''; ?>><?= sb_e($t); ?></option><?php } ?></select>
    <select name="st" class="form-select form-select-sm" style="max-width:170px"><option value="">All statuses</option><option value="open"<?= $fs === 'open' ? ' selected' : ''; ?>>Open (not decided)</option>
        <?php foreach (SBR_APP_STATUSES as $s) { ?><option<?= $fs === $s ? ' selected' : ''; ?>><?= $s; ?></option><?php } ?></select>
    <input name="q" value="<?= sb_e($q); ?>" class="form-control form-control-sm" style="max-width:200px" placeholder="Name, reference, phone">
    <button class="btn btn-outline-primary btn-sm">Filter</button></form>
<?php if (!$rows) { ?><div class="sb-muted text-center py-4">No application<?= $total === 0 && $fs === '' && $q === '' ? ' yet.' : ' matches these filters.'; ?></div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"><tr><?= tk_th('Applicant', 'name'); ?><th>Opportunity</th><th>Channel</th><th class="text-end">Skills declared</th><?= tk_th('Status', 'status'); ?><?= tk_th('Received', 'date'); ?></tr>
<?php foreach ($rows as $a) { ?><tr><td><a href="application.php?id=<?= (int) $a['id']; ?>" class="fw-semibold text-decoration-none"><?= sb_e($a['full_name']); ?></a><div class="sb-muted font-monospace"><?= sb_e($a['ref']); ?></div></td>
    <td class="small"><?= sb_e($a['title']); ?></td><td class="small"><?= $a['channel'] === 'portal' ? 'Customer Portal' : 'Learning Centre site'; ?><?= $a['customer_id'] ? '<div class="sb-muted">existing customer</div>' : ''; ?></td>
    <td class="text-end"><?= (int) $a['skills']; ?><?= (int) $a['verified'] ? ' <span class="sb-muted">(' . (int) $a['verified'] . ' verified)</span>' : ''; ?></td>
    <td><?= sbr_pill($a['status']); ?></td><td class="small text-nowrap"><?= date('d M Y', strtotime($a['created_at'])); ?></td></tr><?php } ?>
</table></div>
<?= tk_nav($total, $page, $per, 'applications'); ?><?php } ?>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>