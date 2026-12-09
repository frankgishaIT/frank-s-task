<?php
/**
 * CHANGED (spec 18, Task 4): RM Targets — every target with its automatically calculated progress and status.
 * Progress comes from the verified records of the source module (see includes/rm_targets.php); the marker on each bar
 * is where the target should be today. "Needs attention" lists targets at risk, behind, overdue or without recent
 * activity, and late milestones, with the people responsible.
 */
require __DIR__ . '/common.php';
$pageSearchScope = 'projects';
$users = tg_users($conn);
$rows = [];
foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id FROM projects ORDER BY id DESC'), MYSQLI_ASSOC) as $x) {
    $t = tg_get($conn, (int) $x['id']); if (!$t) { continue; }
    $c = tg_compute($conn, $t);
    $rows[] = ['t' => $t, 'c' => $c];
}
$f = ['status' => in_array($_GET['status'] ?? '', TG_STATUSES, true) ? $_GET['status'] : '', 'cat' => in_array($_GET['cat'] ?? '', TG_CATEGORIES, true) ? $_GET['cat'] : '', 'owner' => (int) ($_GET['owner'] ?? 0)];
$count = array_fill_keys(TG_STATUSES, 0); foreach ($rows as $r) { $count[$r['c']['status']]++; }
$shown = array_values(array_filter($rows, function ($r) use ($f, $conn) {
    return (!$f['status'] || $r['c']['status'] === $f['status']) && (!$f['cat'] || $r['t']['category'] === $f['cat']) && (!$f['owner'] || in_array($f['owner'], tg_team($conn, $r['t']), true));
}));
$attention = [];
foreach ($rows as $r) {
    $t = $r['t']; $c = $r['c'];
    if (in_array($c['status'], ['At Risk', 'Behind Schedule', 'Overdue'], true)) { $attention[] = [$t, $c['status'] . ': ' . tg_status_line($t, $c), $c['recommendations'][0] ?? '']; }
    elseif (!in_array($c['status'], ['Achieved', 'Cancelled', 'Not Started'], true) && $c['quiet_days'] !== null && $c['quiet_days'] >= TG_QUIET_DAYS) { $attention[] = [$t, 'No qualifying result for ' . $c['quiet_days'] . ' days.', '']; }
    if (!in_array($c['status'], ['Achieved', 'Cancelled'], true)) {
        foreach (tg_milestones($conn, (int) $t['project_id']) as $m) { if ($m['late']) {
            $who = array_unique(array_merge(array_map(function ($i) use ($users) { return $users[(int) $i] ?? ''; }, array_filter(explode(',', (string) $m['owner_ids']))), array_column($m['late_tasks'], 'names')));
            $attention[] = [$t, 'Milestone “' . $m['title'] . '” late (due ' . date('d M', strtotime($m['due_date'])) . ', ' . $m['progress'] . '%)', 'Responsible: ' . (implode(', ', array_filter($who)) ?: 'not assigned')];
        } }
    }
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<?= tg_alerts_html(); ?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
    <div><h3 class="mb-0">RM Targets</h3><div class="small text-muted">Progress and status are calculated from verified records in the connected modules — nobody types them in.</div></div>
    <div class="d-flex gap-1"><?php if (is_file(__DIR__ . '/analytics.php') && in_array(current_user_role(), ['Admin', 'Manager'], true)) { ?><a href="analytics.php" class="btn btn-outline-primary btn-sm">Analytics</a><?php } ?><?php if (tgc('create')) { ?><a href="create.php" class="btn btn-primary btn-sm">+ New target</a><?php } ?></div>
</div>
<div class="row g-2 mb-3 ek-figs">
<?php foreach (['On Track', 'At Risk', 'Behind Schedule', 'Overdue', 'Achieved', 'Not Started'] as $s) { ?>
    <div class="col-6 col-md-4 col-xl-2"><a href="?status=<?= urlencode($s); ?>" class="text-decoration-none"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-muted"><?= tg_e($s); ?></div><div class="fs-4 fw-bold text-body"><?= $count[$s]; ?></div></div></div></a></div>
<?php } ?>
</div>
<?php if ($attention) { ?>
<div class="card border-0 shadow-sm mb-3" style="border-left:4px solid #E68A1C !important"><div class="card-body py-2"><h6 class="mb-1">Needs attention</h6>
<?php foreach (array_slice($attention, 0, 12) as [$t, $what, $hint]) { ?><div class="small py-1 border-bottom"><a href="view.php?id=<?= (int) $t['project_id']; ?>" class="fw-semibold"><?= tg_e($t['project_name']); ?></a> — <?= tg_e($what); ?><?= $hint ? '<div class="text-muted">' . tg_e($hint) . '</div>' : ''; ?></div><?php } ?>
</div></div>
<?php } ?>
<form class="row g-1 mb-2 small">
    <div class="col-6 col-md-3"><select name="status" class="form-select form-select-sm"><option value="">All statuses</option><?php foreach (TG_STATUSES as $s) { ?><option <?= $f['status'] === $s ? 'selected' : ''; ?>><?= $s; ?></option><?php } ?></select></div>
    <div class="col-6 col-md-3"><select name="cat" class="form-select form-select-sm"><option value="">All categories</option><?php foreach (TG_CATEGORIES as $s) { ?><option <?= $f['cat'] === $s ? 'selected' : ''; ?>><?= tg_e($s); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-3"><select name="owner" class="form-select form-select-sm"><option value="0">Everyone</option><?php foreach ($users as $i => $n) { ?><option value="<?= $i; ?>" <?= $f['owner'] === $i ? 'selected' : ''; ?>><?= tg_e($n); ?></option><?php } ?></select></div>
    <div class="col-6 col-md-3"><button class="btn btn-outline-primary btn-sm w-100">Filter</button></div>
</form>
<div class="card border-0 shadow-sm"><div class="card-body p-0"><div id="pageResultsContainer"><div class="table-responsive">
<table class="table table-hover mb-0 small align-middle">
    <thead><tr><th>Target</th><th>Owner / team</th><th style="min-width:170px">Progress</th><th>Achieved</th><th>Status</th><th>Deadline</th><th>Last result</th></tr></thead><tbody>
    <?php foreach ($shown as ['t' => $t, 'c' => $c]) { $team = tg_team($conn, $t); ?>
    <tr>
        <td><a href="view.php?id=<?= (int) $t['project_id']; ?>" class="fw-semibold"><?= tg_e($t['project_name']); ?></a><div class="text-muted"><?= tg_e(($t['category'] ?: 'Not defined yet') . ' · ' . TG_MEASURES[$t['measure']][2]); ?></div></td>
        <td><?= $t['owner_id'] ? tg_e($users[(int) $t['owner_id']] ?? '—') : '<span class="text-muted">—</span>'; ?><?= count($team) > 1 ? '<div class="text-muted">+' . (count($team) - 1) . ' in the team</div>' : ''; ?></td>
        <td><?= tg_bar($c['pct'], $c['kind'] === 'rate' ? null : $c['expected_pct'], $c['status']); ?><div class="text-muted mt-1"><?= $c['pct'] !== null ? $c['pct'] . '%' : '—'; ?><?= $c['expected_pct'] !== null && $c['kind'] !== 'rate' ? ' · ' . $c['expected_pct'] . '% expected' : ''; ?></div></td>
        <td class="text-nowrap"><?= tg_e(tg_fmt($c['actual'], $t['unit'])); ?><div class="text-muted">of <?= tg_e(tg_fmt($c['target'], $t['unit'])); ?></div></td>
        <td><?= tg_pill($c['status']); ?></td>
        <td class="text-nowrap"><?= $c['end'] ? date('d M Y', strtotime($c['end'])) : '—'; ?><?= $c['days_left'] !== null && !in_array($c['status'], ['Achieved', 'Cancelled', 'Overdue'], true) ? '<div class="text-muted">' . $c['days_left'] . ' days left</div>' : ''; ?></td>
        <td class="text-nowrap text-muted"><?= $c['last_at'] ? date('d M', strtotime($c['last_at'])) : '—'; ?></td>
    </tr>
    <?php } if (!$shown) { ?><tr><td colspan="7" class="text-center text-muted py-4">No target for these filters.</td></tr><?php } ?>
    </tbody></table></div></div></div></div>
<div class="small text-muted mt-2">The black mark on each bar is where the target should be today (time elapsed). On Track ≥ 90% of that, At Risk 70–90%, Behind Schedule below 70%.</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>