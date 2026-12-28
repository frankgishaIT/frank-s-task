<?php
/**
 * CHANGED (spec 18, Task 4.3–4.6, 4.10): one target.
 * Figures (actual, remaining, % done / remaining, time elapsed / remaining, pace needed, current pace, forecast),
 * the calculated status, progress history (snapshots) against the expected line, recommendations, milestones with
 * their linked tasks, the verified records counted, contributions per employee, authorized adjustments, and the
 * full history (values, deadlines, statuses, adjustments, links) with who, when and why.
 * CHANGED (spec 23, Task 2): an expired target (deadline passed) is closed — no new milestone, task, link or
 * adjustment; its figures stay. The decision card recommends restarting with a new target, extending the deadline or
 * keeping it closed, and management can extend the deadline here (with a reason) to open it again.
 */
require __DIR__ . '/common.php';
$pid = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$t = tg_get($conn, $pid);
if (!$t) { tg_go('index.php', 'error', 'Target not found.'); }
$isOwner = in_array($TG_ME, tg_team($conn, $t), true);
$canEdit = tgc('edit'); $canMs = $canEdit || $isOwner;
$back = 'view.php?id=' . $pid;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_GET['export'])) {
    if (!tg_csrf_ok()) { tg_go($back, 'error', 'The form expired. Please try again.'); }
    $do = (string) ($_POST['do'] ?? ''); $err = null; $ok = '';
    $closedNow = tg_closed($t);
    if ($do === 'refresh') { tg_refresh($conn, $pid, false); $ok = 'Recalculated.'; }
    elseif ($closedNow && in_array($do, ['ms_add', 'ms_due', 'ms_del', 'link', 'unlink', 'adjust', 'void_adj'], true)) { // NEW (spec 23)
        $err = $t['cancelled_at'] ? 'This target is cancelled: nothing more can be added to it.' : 'This target expired on ' . date('d M Y', strtotime($t['end_date'])) . ': nothing more can be added. Extend its deadline to open it again.';
    } elseif ($do === 'extend') { // NEW (spec 23): reopen an expired target by extending its deadline
        $nd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['new_deadline'] ?? '')) ? $_POST['new_deadline'] : ''; $why = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 500);
        if (!tgc('edit')) { $err = 'Only management can extend a target.'; }
        elseif ($t['cancelled_at']) { $err = 'A cancelled target cannot be extended.'; }
        elseif (!$nd || $nd < date('Y-m-d')) { $err = 'Choose a new deadline from today on.'; }
        elseif ($t['end_date'] && $nd <= $t['end_date']) { $err = 'The new deadline must be after the current one (' . date('d M Y', strtotime($t['end_date'])) . ').'; }
        elseif (mb_strlen($why) < 5) { $err = 'Give the reason for extending the deadline (kept in the history).'; }
        else {
            $s = mysqli_prepare($conn, 'UPDATE projects SET end_date = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $nd, $pid); mysqli_stmt_execute($s);
            tg_history($conn, $pid, $TG_ME, 'deadline', 'deadline', $t['end_date'] ?: '—', $nd, $why);
            $ok = 'Deadline extended to ' . date('d M Y', strtotime($nd)) . ': the target is open again.';
        }
    }
    elseif (in_array($do, ['ms_add', 'ms_due', 'ms_del', 'link', 'unlink'], true) && !$canMs) { $err = 'Only the owner, the team or people who edit targets manage milestones.'; }
    elseif ($do === 'ms_add') {
        $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 160); $res = mb_substr(trim((string) ($_POST['expected_result'] ?? '')), 0, 400);
        $owners = implode(',', array_unique(array_filter(array_map('intval', (array) ($_POST['owners'] ?? [])))));
        $sd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['start_date'] ?? '')) ? $_POST['start_date'] : null; $dd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['due_date'] ?? '')) ? $_POST['due_date'] : null;
        if (mb_strlen($title) < 3) { $err = 'Give the milestone a name.'; } elseif (!$dd) { $err = 'Give the milestone due date.'; } elseif ($sd && $dd < $sd) { $err = 'The due date is before the start.'; }
        else {
            $sort = 1 + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(MAX(sort), 0) FROM tg_milestones WHERE project_id = $pid"))[0]; $now = date('Y-m-d H:i:s');
            $s = mysqli_prepare($conn, 'INSERT INTO tg_milestones (project_id, title, expected_result, owner_ids, start_date, due_date, sort, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'isssssiis', $pid, $title, $res, $owners, $sd, $dd, $sort, $TG_ME, $now); mysqli_stmt_execute($s);
            tg_history($conn, $pid, $TG_ME, 'milestone', $title, null, 'Added, due ' . $dd, $res ?: null); $ok = 'Milestone added. Link or create its tasks.';
        }
    } elseif ($do === 'ms_due') {
        $mid = (int) $_POST['ms']; $m = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM tg_milestones WHERE id = $mid AND project_id = $pid"));
        $dd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['due_date'] ?? '')) ? $_POST['due_date'] : null; $why = trim((string) ($_POST['reason'] ?? ''));
        if (!$m || !$dd) { $err = 'Choose the new due date.'; } elseif (mb_strlen($why) < 5) { $err = 'Give the reason for moving the due date.'; }
        else { mysqli_query($conn, "UPDATE tg_milestones SET due_date = '$dd', alerted_at = NULL WHERE id = $mid"); tg_history($conn, $pid, $TG_ME, 'deadline', 'milestone: ' . $m['title'], $m['due_date'], $dd, $why); $ok = 'Due date changed.'; }
    } elseif ($do === 'ms_del') {
        $mid = (int) $_POST['ms']; $m = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM tg_milestones WHERE id = $mid AND project_id = $pid"));
        if ($m && (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM tg_task_milestone WHERE milestone_id = $mid"))[0] === 0) { mysqli_query($conn, "DELETE FROM tg_milestones WHERE id = $mid"); tg_history($conn, $pid, $TG_ME, 'milestone', $m['title'], 'Planned', 'Removed', null); $ok = 'Milestone removed.'; }
        else { $err = 'A milestone with linked tasks cannot be removed (unlink them first).'; }
    } elseif ($do === 'link' || $do === 'unlink') {
        $tid = (int) ($_POST['task'] ?? 0); $mid = (int) ($_POST['ms'] ?? 0);
        $task = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, title, project_id FROM tasks WHERE id = $tid"));
        $m = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM tg_milestones WHERE id = $mid AND project_id = $pid"));
        if (!$task || (int) $task['project_id'] !== $pid) { $err = 'Choose a task of this target.'; } elseif (!$m) { $err = 'Choose the milestone.'; }
        elseif ($do === 'link') { $now = date('Y-m-d H:i:s'); mysqli_query($conn, "REPLACE INTO tg_task_milestone (task_id, milestone_id, linked_by, linked_at) VALUES ($tid, $mid, $TG_ME, '$now')"); tg_history($conn, $pid, $TG_ME, 'task_link', $m['title'], null, 'Task #' . $tid . ': ' . $task['title'], null); $ok = 'Task linked.'; }
        else { mysqli_query($conn, "DELETE FROM tg_task_milestone WHERE task_id = $tid AND milestone_id = $mid"); tg_history($conn, $pid, $TG_ME, 'task_link', $m['title'], 'Task #' . $tid . ': ' . $task['title'], 'Unlinked', null); $ok = 'Task unlinked.'; }
    } elseif ($do === 'adjust') {
        if (!tgc('adjust')) { $err = 'Only people allowed to adjust targets can record a manual result.'; }
        else { $err = tg_adjust($conn, $pid, (float) ($_POST['amount'] ?? 0), (int) ($_POST['user_id'] ?? 0) ?: null, (string) ($_POST['reason'] ?? ''), (string) ($_POST['evidence'] ?? ''), $TG_ME); $ok = 'Adjustment recorded.'; }
    } elseif ($do === 'void_adj') {
        $aid = (int) $_POST['adj']; $why = trim((string) ($_POST['reason'] ?? ''));
        if (!tgc('adjust')) { $err = 'Not allowed.'; } elseif (mb_strlen($why) < 5) { $err = 'Give the reason for removing the adjustment.'; }
        else { $now = date('Y-m-d H:i:s'); $s = mysqli_prepare($conn, 'UPDATE tg_adjustments SET voided_at = ?, voided_by = ?, void_reason = ? WHERE id = ? AND project_id = ? AND voided_at IS NULL'); mysqli_stmt_bind_param($s, 'sisii', $now, $TG_ME, $why, $aid, $pid); mysqli_stmt_execute($s);
            tg_history($conn, $pid, $TG_ME, 'adjustment', 'actual', 'Adjustment #' . $aid, 'Removed', $why); tg_refresh($conn, $pid, false); $ok = 'Adjustment removed.'; }
    } elseif ($do === 'recognize') { // NEW (Task 4.7): management confirms the best performer after reviewing the evidence
        $err = tgc('edit') ? tg_recognize($conn, $pid, (int) ($_POST['user'] ?? 0), (string) ($_POST['decision'] ?? ''), (string) ($_POST['note'] ?? ''), $TG_ME) : 'Only management confirms recognitions.'; $ok = 'Decision recorded.';
    } elseif ($do === 'cancel') {
        $err = tgc('cancel') ? tg_cancel($conn, $pid, (string) ($_POST['reason'] ?? ''), $TG_ME) : 'Only authorized people can cancel a target.'; $ok = 'Target cancelled.';
    } else { $err = 'Unknown action.'; }
    if (!$err && $do !== 'refresh') { tg_refresh($conn, $pid, false); }
    tg_go($back, $err ? 'error' : 'success', $err ?: $ok);
}
$c = tg_refresh($conn, $pid, false) ?? tg_compute($conn, $t);
$t = tg_get($conn, $pid);
$users = tg_users($conn); $team = tg_team($conn, $t);
$ms = tg_milestones($conn, $pid);
$linked = []; foreach ($ms as $m) { foreach ($m['tasks'] as $x) { $linked[(int) $x['id']] = true; } }
$free = array_values(array_filter(mysqli_fetch_all(mysqli_query($conn, "SELECT id, title, status FROM tasks WHERE project_id = $pid AND status <> 'Cancelled' ORDER BY id DESC"), MYSQLI_ASSOC), function ($x) use ($linked) { return !isset($linked[(int) $x['id']]); }));
$ev = $t['defined'] && $c['start'] <= date('Y-m-d') ? tg_evidence($conn, $t, $c['start'], min($c['end'] ?: date('Y-m-d'), date('Y-m-d'))) : [];
$adj = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, u.names who, e.names emp FROM tg_adjustments a LEFT JOIN users u ON u.id = a.recorded_by LEFT JOIN users e ON e.id = a.user_id WHERE a.project_id = $pid ORDER BY a.id DESC"), MYSQLI_ASSOC);
$hist = mysqli_fetch_all(mysqli_query($conn, "SELECT h.*, u.names who FROM tg_history h LEFT JOIN users u ON u.id = h.actor_id WHERE h.project_id = $pid ORDER BY h.id DESC LIMIT 200"), MYSQLI_ASSOC);
$snap = mysqli_fetch_all(mysqli_query($conn, "SELECT day, pct, expected_pct FROM tg_snapshots WHERE project_id = $pid ORDER BY day"), MYSQLI_ASSOC);
$tot = $c['actual'] ?: 0;
$u = $t['unit']; $M = TG_MEASURES[$t['measure']];
$people = tg_people($conn, $t, $c); $best = tg_best($people); $rec = tg_recognition($conn, $pid);
// NEW (Task 4.9): this target as a formal PDF report or an Excel workbook
$pplRows = array_map(function ($p) use ($u) { return [$p['name'], $p['role'], tg_fmt($p['result'], $u), $p['share'] !== null ? $p['share'] . '%' : '—', $p['approved'] . ' / ' . $p['tasks'], $p['rejected'], $p['dated'] ? $p['on_time'] . ' / ' . $p['dated'] : '—', $p['avg_review'] ?? '—', $p['ms_owned'] ? $p['ms_done'] . ' / ' . $p['ms_owned'] : '—',
    $p['parts']['results'], $p['parts']['quality'], $p['parts']['timeliness'], $p['parts']['responsibility'], $p['score'], $p['eligible'] ? 'yes' : 'no']; }, array_values($people));
$pplCols = ['Employee', 'Role', 'Verified result', 'Share', 'Tasks approved / assigned', 'Rejected', 'On time', 'Avg review /100', 'Milestones done', 'Results /45', 'Quality /20', 'Timeliness /15', 'Responsibility /10', 'Score /100', 'Verified contribution'];
if (in_array($_GET['export'] ?? '', ['pdf', 'xlsx'], true)) {
    $flt = [['Target', $t['project_name']], ['Measured in', $M[2] . ': ' . $M[0]], ['Period', date('d M Y', strtotime($c['start'])) . ' – ' . ($c['end'] ? date('d M Y', strtotime($c['end'])) : '—')], ['Status', $c['status']], ['Prepared by', (string) ($_SESSION['user_name'] ?? '')]];
    $sum = [['Actual', tg_fmt($c['actual'], $u)], ['Target', tg_fmt($c['target'], $u)], ['Achieved', ($c['pct'] ?? 0) . '%'], ['Expected by now', $c['expected_pct'] !== null ? $c['expected_pct'] . '%' : '—'], ['Remaining', tg_fmt($c['remaining'], $u)],
        ['Days left', $c['days_left'] ?? '—'], ['Pace needed / week', $c['need_per_day'] !== null ? tg_fmt($c['need_per_day'] * 7, $u) : '—'], ['Forecast', tg_fmt($c['forecast'], $u)], ['Best performer (suggested)', $best['name'] ?? '—'], ['Recognition', $rec ? $rec['status'] . ': ' . $rec['who'] : 'not decided']];
    $tbls = [
        ['title' => 'Recommended actions', 'columns' => ['Action'], 'rows' => array_map(function ($x) { return [$x]; }, $c['recommendations'] ?: ['None'])],
        ['title' => 'Performance and best performer criteria', 'columns' => $pplCols, 'rows' => $pplRows],
        ['title' => 'Milestones', 'columns' => ['Milestone', 'Status', 'Due', 'Tasks approved', 'Progress'], 'rows' => array_map(function ($m) { return [$m['title'], $m['status'], $m['due_date'] ? date('d M Y', strtotime($m['due_date'])) : '—', $m['approved'] . ' / ' . $m['n'], $m['progress'] . '%']; }, $ms)],
        ['title' => 'Verified records counted (latest)', 'columns' => ['Date', 'Record', 'Value', 'Employee'], 'rows' => array_map(function ($e) { return [$e[0] ? date('d M Y', strtotime($e[0])) : '—', $e[1], $e[2], $e[3] ?: '—']; }, $ev)],
        ['title' => 'Authorized adjustments', 'columns' => ['Date', 'Amount', 'Reason', 'Evidence', 'By', 'Removed'], 'rows' => array_map(function ($a) use ($u) { return [date('d M Y', strtotime($a['recorded_at'])), tg_fmt($a['amount'], $u), $a['reason'], $a['evidence'], $a['who'], $a['voided_at'] ? $a['void_reason'] : '']; }, $adj)],
        ['title' => 'History', 'columns' => ['When', 'What', 'From', 'To', 'Why', 'Who'], 'rows' => array_map(function ($h) { return [date('d M Y H:i', strtotime($h['at'])), $h['kind'] . ($h['field'] ? ' · ' . $h['field'] : ''), $h['old_value'] ?? '', $h['new_value'] ?? '', $h['reason'] ?? '', $h['who'] ?: 'system']; }, $hist)],
    ];
    $fname = 'rm-target-' . $pid . '-' . date('Y-m-d');
    if ($_GET['export'] === 'xlsx') {
        require_once __DIR__ . '/../../includes/xlsx_writer.php';
        $sh = [xw_table_sheet('Summary', $flt, ['Figure', 'Value'], $sum)];
        foreach ($tbls as $x) { $sh[] = xw_table_sheet(mb_substr($x['title'], 0, 31), $flt, $x['columns'], $x['rows']); }
        $sh[] = xw_table_sheet('Progress history', $flt, ['Day', 'Achieved %', 'Expected %'], array_map(function ($x) { return [$x['day'], $x['pct'], $x['expected_pct']]; }, $snap));
        xw_send($fname . '.xlsx', $sh);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' || !empty($_GET['nocharts'])) { require_once __DIR__ . '/../../includes/analytics_ui.php'; an_render_pdf('RM Targets — ' . $t['project_name'], $flt, $sum, an_posted_charts(), $tbls, $fname . '.pdf'); }
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
$fig = function ($l, $v, $sub = '') { echo '<div class="col-6 col-md-4 col-xl-3"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-muted">' . tg_e($l) . '</div><div class="fs-5 fw-bold">' . tg_e($v) . '</div>' . ($sub ? '<div class="small text-muted">' . tg_e($sub) . '</div>' : '') . '</div></div></div>'; };
?>
<?= tg_alerts_html(); ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
    <div><h3 class="mb-0"><?= tg_e($t['project_name']); ?> <?= tg_pill($c['status']); ?></h3>
        <div class="small text-muted"><?= tg_e(($t['category'] ?: 'Not defined') . ' · measured in ' . $M[2] . ': ' . $M[0]); ?><?= $t['p'] ? ' · ' . tg_e(implode(', ', array_map(function ($k, $v) use ($conn) { return $k === 'product_id' || $k === 'service_id' ? 'product: ' . (mysqli_fetch_row(mysqli_query($conn, 'SELECT product_name FROM products WHERE id = ' . (int) $v))[0] ?? $v) : ($k === 'branch_id' ? 'branch #' . $v : str_replace('_', ' ', $k) . ($v === 1 ? '' : ': ' . $v)); }, array_keys($t['p']), $t['p']))) : ''; ?></div>
        <div class="small">Owner: <b><?= tg_e($users[(int) $t['owner_id']] ?? '—'); ?></b><?= count($team) > 1 ? ' · team: ' . tg_e(implode(', ', array_map(function ($i) use ($users) { return $users[$i] ?? '#' . $i; }, array_diff($team, [(int) $t['owner_id']])))) : ''; ?></div></div>
    <div class="d-flex flex-wrap gap-1"><?php require_once __DIR__ . '/../../includes/analytics_ui.php'; an_pdf_buttons(); ?><a href="?id=<?= $pid; ?>&export=xlsx" class="btn btn-outline-success btn-sm">Excel</a><a href="index.php" class="btn btn-outline-secondary btn-sm">All targets</a><?php if ($canEdit) { ?><a href="edit.php?id=<?= $pid; ?>" class="btn btn-outline-primary btn-sm"><?= $t['defined'] ? 'Edit' : 'Define the measurement'; ?></a><?php } ?>
        <form method="post"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><button name="do" value="refresh" class="btn btn-outline-secondary btn-sm" title="Recalculate now">↻</button></form></div>
</div>
<?php if ($t['description']) { ?><p class="small mb-2"><?= nl2br(tg_e($t['description'])); ?></p><?php } ?>
<?php if (!$t['defined']) { ?><div class="alert alert-info py-2 small">No measurement is defined: progress is counted from the approved tasks of this target until someone defines how the result is measured.</div><?php } ?>
<?php if ($t['cancelled_at']) { ?><div class="alert alert-secondary py-2 small">Cancelled on <?= date('d M Y', strtotime($t['cancelled_at'])); ?> by <?= tg_e($users[(int) $t['cancelled_by']] ?? '—'); ?>: <?= tg_e($t['cancel_reason']); ?></div><?php } ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <div class="d-flex justify-content-between small mb-1"><span><b><?= tg_e(tg_fmt($c['actual'], $u)); ?></b> of <?= tg_e(tg_fmt($c['target'], $u)); ?></span><span><?= $c['pct'] !== null ? $c['pct'] . '% achieved' : ''; ?><?= $c['expected_pct'] !== null && $c['kind'] !== 'rate' ? ' · ' . $c['expected_pct'] . '% expected by now' : ''; ?></span></div>
    <?= tg_bar($c['pct'], $c['kind'] === 'rate' ? null : $c['expected_pct'], $c['status']); ?>
</div></div>
<div class="row g-2 mb-3 ek-figs">
<?php
$fig('Actual achievement', tg_fmt($c['actual'], $u), $c['records'] . ' verified record(s)');
$fig('Remaining', $c['kind'] === 'rate' ? '—' : tg_fmt($c['remaining'], $u), $c['pct_remaining'] !== null ? $c['pct_remaining'] . '% remaining' : '');
$fig('Time elapsed', $c['days_total'] ? $c['days_elapsed'] . ' of ' . $c['days_total'] . ' days' : '—', $c['time_pct'] !== null ? $c['time_pct'] . '% of the time' : '');
$fig('Time remaining', $c['days_left'] !== null ? $c['days_left'] . ' days' : '—', $c['end'] ? 'deadline ' . date('d M Y', strtotime($c['end'])) : '');
if ($c['kind'] === 'sum') {
    $fig('Needed to finish on time', $c['need_per_day'] !== null ? tg_fmt($c['need_per_day'] * 7, $u) . ' / week' : '—', $c['need_per_day'] !== null ? tg_fmt($c['need_per_day'], $u) . ' / day' : '');
    $fig('Current pace', $c['pace_per_day'] !== null ? tg_fmt($c['pace_per_day'] * 7, $u) . ' / week' : '—', 'since the start');
    $fig('Forecast at the deadline', tg_fmt($c['forecast'], $u), $c['forecast_date'] ? 'reached around ' . date('d M Y', strtotime($c['forecast_date'])) : '');
}
$fig('Last qualifying result', $c['last_at'] ? date('d M Y', strtotime($c['last_at'])) : '—', $c['quiet_days'] !== null ? $c['quiet_days'] . ' day(s) ago' : '');
?>
</div>
<div class="row g-3">
<div class="col-xl-7">
    <?php if (!empty($c['decision'])) { $dc = $c['decision']; // NEW (spec 23): what to do with the expired target ?>
    <div class="card border-0 shadow-sm mb-3" style="border-left:4px solid #6B7287 !important"><div class="card-body py-2 small">
        <h6 class="mb-1">This target expired on <?= date('d M Y', strtotime($t['end_date'])); ?></h6>
        <div class="text-muted mb-2">It is closed: no new task, milestone or adjustment, and it is no longer offered when tasks are assigned. Its results stay here and in the reports.</div>
        <div class="mb-2"><b>Recommended: <?= tg_e($dc['title']); ?>.</b> <?= tg_e($dc['why']); ?></div>
        <div class="row g-2">
        <?php foreach (['new' => ['Create a new target and restart', 'Same measurement, new dates and value.'], 'extend' => ['Extend the deadline', 'Opens this target again; the reason is kept.'], 'close' => ['Keep it closed', 'Nothing to do: it stays for history and analytics.']] as $k => [$lbl, $hint]) { $on = $dc['choice'] === $k; ?>
            <div class="col-md-4"><div class="border rounded p-2 h-100 <?= $on ? 'border-primary' : ''; ?>" style="<?= $on ? 'background:#F3F6FF' : ''; ?>"><div class="fw-semibold"><?= tg_e($lbl); ?><?= $on ? ' <span class="badge bg-primary">recommended</span>' : ''; ?></div><div class="text-muted mb-1"><?= tg_e($hint); ?></div>
            <?php if ($k === 'new' && tgc('create')) { ?><a class="btn btn-outline-primary btn-sm py-0" href="create.php?copy=<?= $pid; ?><?= $dc['new_value'] ? '&value=' . urlencode((string) $dc['new_value']) : ''; ?>">New target</a><?php } ?>
            <?php if ($k === 'extend' && tgc('edit')) { ?><form method="post" class="d-flex flex-wrap gap-1"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><input type="date" name="new_deadline" class="form-control form-control-sm py-0" style="width:140px" min="<?= date('Y-m-d'); ?>" value="<?= tg_e($dc['new_deadline'] ?? ''); ?>" required><input name="reason" class="form-control form-control-sm py-0" style="width:160px" placeholder="Reason" required><button name="do" value="extend" class="btn btn-outline-primary btn-sm py-0">Extend</button></form><?php } ?>
            </div></div>
        <?php } ?></div>
    </div></div>
    <?php } ?>
    <?php if ($c['recommendations'] && empty($c['decision'])) { ?><div class="card border-0 shadow-sm mb-3" style="border-left:4px solid #E68A1C !important"><div class="card-body py-2"><h6 class="mb-1">Recommended actions</h6><ul class="small mb-0 ps-3"><?php foreach ($c['recommendations'] as $r) { ?><li><?= tg_e($r); ?></li><?php } ?></ul></div></div><?php } ?>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-1">Progress over time</h6><div class="small text-muted mb-1">Achieved (%) against where the target should be (%), one point per day recalculated.</div><div style="height:220px"><canvas id="tgHist" data-an-title="Progress over time"></canvas></div></div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-1">Milestones</h6><div class="small text-muted mb-2">A milestone moves when its linked tasks are approved. It measures the activity only — the result above counts verified <?= tg_e(strtolower($M[2])); ?> records.</div>
    <?php foreach ($ms as $m) { $mo = array_filter(array_map('intval', explode(',', (string) $m['owner_ids']))); ?>
        <div class="border rounded p-2 mb-2 small">
            <div class="d-flex justify-content-between flex-wrap gap-1"><div><b><?= tg_e($m['title']); ?></b> <span class="badge <?= $m['done'] ? 'bg-success' : ($m['late'] ? 'bg-danger' : 'bg-light text-dark'); ?>"><?= tg_e($m['status']); ?></span></div>
                <div class="text-muted"><?= $m['start_date'] ? date('d M', strtotime($m['start_date'])) . ' → ' : ''; ?><?= $m['due_date'] ? date('d M Y', strtotime($m['due_date'])) : ''; ?> · <?= $m['approved']; ?>/<?= $m['n']; ?> tasks approved</div></div>
            <?php if ($m['expected_result']) { ?><div class="text-muted">Expected: <?= tg_e($m['expected_result']); ?></div><?php } ?>
            <?php if ($mo) { ?><div>Responsible: <?= tg_e(implode(', ', array_map(function ($i) use ($users) { return $users[$i] ?? '#' . $i; }, $mo))); ?></div><?php } ?>
            <div class="my-1"><?= tg_bar($m['progress'], null, $m['done'] ? 'Achieved' : ($m['late'] ? 'Behind Schedule' : 'On Track')); ?></div>
            <?php foreach ($m['tasks'] as $x) { ?><div class="d-flex justify-content-between"><span><a href="../tasks/view.php?id=<?= (int) $x['id']; ?>">#<?= (int) $x['id']; ?> <?= tg_e($x['title']); ?></a> · <?= tg_e($x['names'] ?: '—'); ?> · <span class="<?= $x['status'] === 'Approved' ? 'text-success' : ($x['due_date'] && $x['due_date'] < date('Y-m-d') ? 'text-danger' : ''); ?>"><?= tg_e($x['status']); ?></span><?= $x['due_date'] ? ' · due ' . date('d M', strtotime($x['due_date'])) : ''; ?></span>
                <?php if ($canMs && !$c['closed']) { ?><form method="post" class="d-inline"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><input type="hidden" name="ms" value="<?= (int) $m['id']; ?>"><input type="hidden" name="task" value="<?= (int) $x['id']; ?>"><button name="do" value="unlink" class="btn btn-link btn-sm p-0 text-muted">unlink</button></form><?php } ?></div><?php } ?>
            <?php if ($canMs && !$c['closed']) { ?>
            <div class="d-flex flex-wrap gap-1 mt-1">
                <a class="btn btn-outline-primary btn-sm py-0" href="../tasks/create.php?project_id=<?= $pid; ?>&tg_milestone=<?= (int) $m['id']; ?>">+ New task</a>
                <?php if ($free) { ?><form method="post" class="d-flex gap-1"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><input type="hidden" name="ms" value="<?= (int) $m['id']; ?>"><select name="task" class="form-select form-select-sm py-0" style="max-width:220px"><?php foreach ($free as $x) { ?><option value="<?= (int) $x['id']; ?>">#<?= (int) $x['id']; ?> <?= tg_e(mb_strimwidth($x['title'], 0, 40, '…')); ?></option><?php } ?></select><button name="do" value="link" class="btn btn-outline-secondary btn-sm py-0">Link</button></form><?php } ?>
                <form method="post" class="d-flex gap-1"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><input type="hidden" name="ms" value="<?= (int) $m['id']; ?>"><input type="date" name="due_date" class="form-control form-control-sm py-0" style="width:140px"><input name="reason" class="form-control form-control-sm py-0" style="width:150px" placeholder="Reason"><button name="do" value="ms_due" class="btn btn-outline-secondary btn-sm py-0">Move due date</button></form>
                <?php if (!$m['n']) { ?><form method="post"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><input type="hidden" name="ms" value="<?= (int) $m['id']; ?>"><button name="do" value="ms_del" class="btn btn-link btn-sm py-0 text-danger" onclick="return confirm('Remove this milestone?')">Remove</button></form><?php } ?>
            </div><?php } ?>
        </div>
    <?php } if (!$ms) { ?><div class="small text-muted mb-2">No milestone yet.</div><?php } ?>
    <?php if ($canMs && !$c['closed']) { ?>
    <form method="post" class="row g-1 small border-top pt-2"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>">
        <div class="col-md-5"><input name="title" class="form-control form-control-sm" maxlength="160" placeholder="New milestone (e.g. Contact prospects)" required></div>
        <div class="col-md-7"><input name="expected_result" class="form-control form-control-sm" maxlength="400" placeholder="Expected result (e.g. 60 prospects contacted)"></div>
        <div class="col-6 col-md-3"><input type="date" name="start_date" class="form-control form-control-sm" title="Start"></div>
        <div class="col-6 col-md-3"><input type="date" name="due_date" class="form-control form-control-sm" title="Due" required></div>
        <div class="col-md-4"><select name="owners[]" multiple size="2" class="form-select form-select-sm" title="Responsible employees"><?php foreach ($users as $i => $n) { ?><option value="<?= $i; ?>"><?= tg_e($n); ?></option><?php } ?></select></div>
        <div class="col-md-2"><button name="do" value="ms_add" class="btn btn-primary btn-sm w-100">Add</button></div>
    </form><?php } ?>
    </div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-1">Verified records counted</h6><div class="small text-muted mb-1"><?= tg_e($M[4]); ?> · latest 30</div>
        <div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr><th>Date</th><th>Record</th><th>Value</th><th>Employee</th></tr></thead><tbody>
        <?php foreach ($ev as [$d, $l, $val, $e, $link]) { ?><tr><td class="text-nowrap"><?= $d ? date('d M Y', strtotime($d)) : '—'; ?></td><td><a href="<?= tg_e($link); ?>"><?= tg_e($l); ?></a></td><td class="text-nowrap"><?= tg_e($val); ?></td><td><?= tg_e($e ?: '—'); ?></td></tr><?php } ?>
        <?php if (!$ev) { ?><tr><td colspan="4" class="text-muted">No record counted yet.</td></tr><?php } ?></tbody></table></div></div></div>
</div>
<div class="col-xl-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-1">Contributions</h6><div class="small text-muted mb-1">Attributed to <?= tg_e($M[5]); ?>.</div>
    <table class="table table-sm small mb-0"><tbody>
    <?php foreach ($c['by_user'] as $uid => $val) { ?><tr><td><?= tg_e($users[$uid] ?? '#' . $uid); ?><?= in_array($uid, $team, true) ? '' : ' <span class="text-muted">(outside the team)</span>'; ?></td><td class="text-end text-nowrap"><?= tg_e(tg_fmt($val, $u)); ?></td><td class="text-end text-muted"><?= $c['kind'] === 'sum' && $tot > 0 ? round(100 * $val / $tot) . '%' : ''; ?></td></tr><?php } ?>
    <?php if (!$c['by_user']) { ?><tr><td class="text-muted">No attributed result yet.</td></tr><?php } ?></tbody></table></div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-1">Authorized adjustments</h6><div class="small text-muted mb-1">Only for results that no module records; each needs a permission, a reason and evidence.</div>
    <?php foreach ($adj as $a) { ?><div class="small border-bottom py-1 <?= $a['voided_at'] ? 'text-decoration-line-through text-muted' : ''; ?>"><b><?= tg_e(($a['amount'] > 0 ? '+' : '') . tg_fmt($a['amount'], $u)); ?></b> · <?= date('d M Y', strtotime($a['recorded_at'])); ?> by <?= tg_e($a['who']); ?><?= $a['emp'] ? ' · for ' . tg_e($a['emp']) : ''; ?>
        <div><?= tg_e($a['reason']); ?> · evidence: <?= tg_e($a['evidence']); ?></div><?= $a['voided_at'] ? '<div>Removed: ' . tg_e($a['void_reason']) . '</div>' : ''; ?>
        <?php if (!$a['voided_at'] && tgc('adjust') && !$c['closed']) { ?><form method="post" class="d-flex gap-1 mt-1"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><input type="hidden" name="adj" value="<?= (int) $a['id']; ?>"><input name="reason" class="form-control form-control-sm py-0" placeholder="Reason for removing"><button name="do" value="void_adj" class="btn btn-outline-danger btn-sm py-0">Remove</button></form><?php } ?></div><?php } ?>
    <?php if (tgc('adjust') && $t['defined'] && $c['kind'] === 'sum' && !$c['closed']) { ?>
    <form method="post" class="row g-1 small mt-1"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>">
        <div class="col-4"><input type="number" step="any" name="amount" class="form-control form-control-sm" placeholder="± <?= tg_e($u); ?>" required></div>
        <div class="col-8"><select name="user_id" class="form-select form-select-sm"><option value="">Not attributed</option><?php foreach ($users as $i => $n) { ?><option value="<?= $i; ?>"><?= tg_e($n); ?></option><?php } ?></select></div>
        <div class="col-12"><input name="reason" class="form-control form-control-sm" maxlength="400" placeholder="Why (at least 10 characters)" required></div>
        <div class="col-8"><input name="evidence" class="form-control form-control-sm" maxlength="300" placeholder="Evidence: contract no., receipt, file …" required></div>
        <div class="col-4"><button name="do" value="adjust" class="btn btn-outline-primary btn-sm w-100">Record</button></div></form><?php } ?>
    </div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><h6 class="mb-1">History</h6><div style="max-height:420px;overflow:auto">
    <?php foreach ($hist as $h) { ?><div class="small border-bottom py-1"><b><?= tg_e(ucfirst(str_replace('_', ' ', $h['kind']))); ?></b><?= $h['field'] ? ' · ' . tg_e(str_replace('_', ' ', $h['field'])) : ''; ?> · <?= date('d M Y H:i', strtotime($h['at'])); ?> · <?= tg_e($h['who'] ?: 'system'); ?>
        <?php if ($h['old_value'] !== null || $h['new_value'] !== null) { ?><div><?= tg_e($h['old_value'] ?? ''); ?><?= $h['old_value'] !== null ? ' → ' : ''; ?><?= tg_e($h['new_value'] ?? ''); ?></div><?php } ?>
        <?= $h['reason'] ? '<div class="text-muted">' . tg_e($h['reason']) . '</div>' : ''; ?></div><?php } ?>
    <?php if (!$hist) { ?><div class="small text-muted">No change recorded yet.</div><?php } ?></div></div></div>
    <?php if (tgc('cancel') && $t['defined'] && !$t['cancelled_at']) { ?><form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body d-flex gap-1"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><input name="reason" class="form-control form-control-sm" placeholder="Reason for cancelling the target" required><button name="do" value="cancel" class="btn btn-outline-danger btn-sm" onclick="return confirm('Cancel this target?')">Cancel target</button></div></form><?php } ?>
</div>
</div>
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <div class="d-flex flex-wrap justify-content-between gap-2"><div><h6 class="mb-0">Performance and best performer</h6>
        <div class="small text-muted">Score out of 100 from verified evidence — never from the number of tasks: verified results 45 (own result vs the top contributor and vs a fair share of the target), quality 20 (reviewer scores × tasks not rejected), timeliness 15 (approved tasks done by their due date, minus overdue cases), responsibility 10 (milestones owned and completed, role). Only people with a verified contribution can be suggested.</div></div>
        <div class="small text-end"><?php if ($best) { ?>Suggested: <b><?= tg_e($best['name']); ?></b> (<?= $best['score']; ?>/100)<?php } else { ?><span class="text-muted">No verified contribution yet</span><?php } ?>
        <?php if ($rec) { ?><div class="<?= $rec['status'] === 'Confirmed' ? 'text-success' : 'text-muted'; ?>"><?= tg_e($rec['status']); ?>: <?= tg_e($rec['who']); ?> · <?= date('d M Y', strtotime($rec['decided_at'])); ?> by <?= tg_e($rec['decider']); ?><?= $rec['note'] ? ' — ' . tg_e($rec['note']) : ''; ?></div><?php } ?></div></div>
    <div class="table-responsive mt-2"><table class="table table-sm small mb-2 align-middle"><thead><tr><?php foreach ($pplCols as $h) { ?><th class="text-nowrap"><?= tg_e($h); ?></th><?php } ?></tr></thead><tbody>
    <?php foreach (array_values($people) as $i => $p) { ?><tr class="<?= $best && $p['id'] === $best['id'] ? 'table-success' : ''; ?>"><?php foreach ($pplRows[$i] as $j => $v) { ?><td class="<?= $j ? 'text-nowrap' : ''; ?>"><?= $j === 13 ? '<b>' . tg_e($v) . '</b>' : tg_e($v); ?></td><?php } ?></tr><?php } ?>
    <?php if (!$people) { ?><tr><td colspan="15" class="text-muted">Nobody is assigned or has contributed yet.</td></tr><?php } ?></tbody></table></div>
    <?php if ($best) { ?><div class="small text-muted mb-2">Evidence for <?= tg_e($best['name']); ?>: <?= tg_e(tg_fmt($best['result'], $u)); ?> verified<?= $best['share'] !== null ? ' (' . $best['share'] . '% of the result)' : ''; ?>; approved tasks: <?= tg_e(implode('; ', $best['approved_tasks']) ?: 'none'); ?>. The records are listed under “Verified records counted”.</div><?php } ?>
    <?php if (tgc('edit') && $people) { ?>
    <form method="post" class="d-flex flex-wrap gap-1 small"><?= tg_csrf_field(); ?><input type="hidden" name="id" value="<?= $pid; ?>"><input type="hidden" name="do" value="recognize">
        <select name="user" class="form-select form-select-sm" style="max-width:220px"><?php foreach ($people as $p) { if (!$p['eligible']) { continue; } ?><option value="<?= (int) $p['id']; ?>" <?= $best && $p['id'] === $best['id'] ? 'selected' : ''; ?>><?= tg_e($p['name'] . ' — ' . $p['score']); ?></option><?php } ?></select>
        <input name="note" class="form-control form-control-sm" style="max-width:340px" placeholder="Note (required if not the suggested person)">
        <button name="decision" value="Confirmed" class="btn btn-success btn-sm">Confirm recognition</button>
        <?php if ($rec && $rec['status'] === 'Confirmed') { ?><button name="decision" value="Withdrawn" class="btn btn-outline-danger btn-sm">Withdraw</button><?php } ?>
    </form><?php } ?>
</div></div>
<?php an_js(); ?>
<script>
(function () { if (typeof Chart === 'undefined') { return; } var s = <?= json_encode($snap); ?>;
    new Chart(document.getElementById('tgHist'), { type: 'line', data: { labels: s.map(function (x) { return x.day; }), datasets: [
        { label: 'Achieved %', data: s.map(function (x) { return x.pct === null ? null : +x.pct; }), borderColor: '#1E2FE0', backgroundColor: '#1E2FE0', tension: .2, spanGaps: true },
        { label: 'Expected %', data: s.map(function (x) { return x.expected_pct === null ? null : +x.expected_pct; }), borderColor: '#8A90A3', borderDash: [5, 4], pointRadius: 0, spanGaps: true }] },
        options: { maintainAspectRatio: false, scales: { y: { beginAtZero: true, suggestedMax: 100 } } } });
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>