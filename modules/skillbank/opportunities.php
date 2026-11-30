<?php
/**
 * NEW FILE: modules/skillbank/opportunities.php — RECRUITMENT: job opportunities published on the RM Customer Portal and the
 * RM Learning Centre home page (skillbank.recruit). Publish, edit, pause, close, archive; deadlines close them automatically.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_recruit.php';
sb_require($conn, 'recruit');
sbr_ensure($conn);
sbr_sweep($conn);
$fs = (string) ($_GET['st'] ?? 'active');
$where = $fs === 'active' ? "o.status IN ('Draft', 'Published', 'Paused')" : (isset(SBR_OPP_STATUSES[$fs]) ? "o.status = '$fs'" : '1 = 1');
$types = ''; $vals = [];
$q = trim((string) ($_GET['q'] ?? '')); if ($q !== '') { $where .= ' AND o.title LIKE ?'; $types = 's'; $vals = ["%$q%"]; }
$run = function (string $sql) use ($conn, $types, $vals) { $s = mysqli_prepare($conn, $sql); if ($types) { mysqli_stmt_bind_param($s, $types, ...$vals); } mysqli_stmt_execute($s); return mysqli_stmt_get_result($s); };
$total = (int) mysqli_fetch_row($run("SELECT COUNT(*) FROM sb_opportunities o WHERE $where"))[0];
[$page, $per, $off] = tk_paging($total);
[$col, $dir] = tk_sort(['created' => 'o.id', 'title' => 'o.title', 'deadline' => 'o.apply_close', 'apps' => 'apps'], 'created', 'desc');
$rows = mysqli_fetch_all($run("SELECT o.*, d.name department, (SELECT COUNT(*) FROM sb_applications a WHERE a.opp_id = o.id) apps,
    (SELECT COUNT(*) FROM sb_applications a WHERE a.opp_id = o.id AND a.status = 'Submitted') new_apps FROM sb_opportunities o LEFT JOIN departments d ON d.id = o.department_id
    WHERE $where ORDER BY $col $dir LIMIT $per OFFSET $off"), MYSQLI_ASSOC);
$k = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(CASE WHEN status = 'Published' THEN 1 ELSE 0 END) pub, COUNT(*) n FROM sb_opportunities"));
$ka = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) n, SUM(CASE WHEN status = 'Submitted' THEN 1 ELSE 0 END) new_n, SUM(CASE WHEN status IN ('Under review', 'Shortlisted', 'Interview', 'Offered') THEN 1 ELSE 0 END) prog,
    SUM(CASE WHEN status = 'Hired' THEN 1 ELSE 0 END) hired FROM sb_applications"));
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'opportunities.php', 'Recruitment', 'Opportunities shown to customers on the RM Customer Portal and the RM Learning Centre website — no separate applicant portal');
?>
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3"><div class="sb-k"><div class="l">Published now</div><div class="v"><?= (int) $k['pub']; ?></div><div class="s">of <?= (int) $k['n']; ?> opportunities</div></div></div>
    <div class="col-6 col-md-3"><div class="sb-k"><div class="l">New applications</div><div class="v"><a class="text-reset text-decoration-none" href="applications.php?st=Submitted"><?= (int) $ka['new_n']; ?></a></div><div class="s">waiting for review</div></div></div>
    <div class="col-6 col-md-3"><div class="sb-k"><div class="l">In progress</div><div class="v"><?= (int) $ka['prog']; ?></div><div class="s">review · shortlist · interview · offer</div></div></div>
    <div class="col-6 col-md-3"><div class="sb-k"><div class="l">Hired</div><div class="v"><?= (int) $ka['hired']; ?></div><div class="s">of <?= (int) $ka['n']; ?> applications · <a href="applications.php">all</a></div></div></div>
</div>
<div class="sb-card">
<form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
    <select name="st" class="form-select form-select-sm" style="max-width:180px"><option value="active"<?= $fs === 'active' ? ' selected' : ''; ?>>Draft, published, paused</option>
        <?php foreach (array_keys(SBR_OPP_STATUSES) as $s) { ?><option<?= $fs === $s ? ' selected' : ''; ?>><?= $s; ?></option><?php } ?><option value="all"<?= $fs === 'all' ? ' selected' : ''; ?>>All</option></select>
    <input name="q" value="<?= sb_e($q); ?>" class="form-control form-control-sm" style="max-width:200px" placeholder="Search title">
    <button class="btn btn-outline-primary btn-sm">Filter</button>
    <a href="opportunity_edit.php" class="btn btn-primary btn-sm ms-auto">+ New opportunity</a></form>
<?php if (!$rows) { ?><div class="sb-muted text-center py-4"><?= $total === 0 && $fs === 'active' && $q === '' ? 'No opportunity yet. Create one; it stays a Draft until you publish it.' : 'No opportunity matches these filters.'; ?></div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"><tr><?= tk_th('Opportunity', 'title'); ?><th>Status</th><th>Shown on</th><?= tk_th('Apply by', 'deadline'); ?><?= tk_th('Applications', 'apps', 'text-end'); ?><th></th></tr>
<?php foreach ($rows as $o) { ?>
    <tr><td><a href="opportunity_edit.php?id=<?= (int) $o['id']; ?>" class="fw-semibold text-decoration-none"><?= sb_e($o['title']); ?></a><div class="sb-muted"><?= sb_e($o['type'] . ($o['department'] ? ' · ' . $o['department'] : '')); ?></div></td>
        <td><?= sbr_pill($o['status']); ?></td>
        <td class="small"><?= sb_e(implode(', ', array_filter([(int) $o['show_portal'] ? 'Customer Portal' : '', (int) $o['show_learning'] ? 'Learning Centre' : '']))) ?: '—'; ?></td>
        <td class="small text-nowrap"><?= $o['apply_close'] ? date('d M Y', strtotime($o['apply_close'])) : 'until filled'; ?></td>
        <td class="text-end"><a href="applications.php?opp=<?= (int) $o['id']; ?>"><?= (int) $o['apps']; ?></a><?= (int) $o['new_apps'] ? ' <span class="sb-pill" style="background:#FFF4D6;color:#6B4E00">' . (int) $o['new_apps'] . ' new</span>' : ''; ?></td>
        <td class="text-end text-nowrap"><form method="post" action="action.php" class="d-inline"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="opp_status"><input type="hidden" name="id" value="<?= (int) $o['id']; ?>">
            <?php foreach (SBR_OPP_MOVES[$o['status']] ?? [] as $to) { ?><button name="to" value="<?= $to; ?>" class="btn btn-link btn-sm p-0 ms-2"><?= ['Published' => $o['status'] === 'Draft' ? 'Publish' : ($o['status'] === 'Paused' ? 'Resume' : 'Reopen'), 'Paused' => 'Pause', 'Closed' => $o['status'] === 'Archived' ? 'Restore' : 'Close', 'Archived' => 'Archive'][$to]; ?></button><?php } ?></form></td></tr>
<?php } ?></table></div>
<?= tk_nav($total, $page, $per, 'opportunities'); ?><?php } ?>
</div>
<div class="sb-card sb-legend">Published opportunities appear as cards on the RM Customer Portal home page and menu, and on the RM Learning Centre home page — only while something is open.
    After the "apply by" date they close automatically. Internships keep their own workflow in RM Learning Centre → Internships and are listed next to these opportunities.</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>