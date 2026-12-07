<?php
require '../../config/db.php';
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT); if (!$id) { header('Location: index.php?success=Invalid task selected.'); exit; }
require_once __DIR__ . '/../../includes/branch_helpers.php'; br_guard_record($conn, 'tasks', $id); // NEW (Multi-branch): records of other branches are refused (and logged)
$statement = mysqli_prepare($conn, 'SELECT tasks.*, projects.project_name, users.names AS assignee_name, reviewer.names AS reviewer_name FROM tasks INNER JOIN projects ON tasks.project_id = projects.id LEFT JOIN users ON tasks.assigned_to = users.id LEFT JOIN users reviewer ON tasks.reviewed_by = reviewer.id WHERE tasks.id = ?');
mysqli_stmt_bind_param($statement, 'i', $id); mysqli_stmt_execute($statement); $task = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)); if (!$task) { header('Location: index.php?success=Task not found.'); exit; }
// NEW: Employees open only their own tasks (or one they missed before it was reassigned); actions and missed-deadline handling below.
require_once __DIR__ . '/../../includes/task_overdue.php'; require_once __DIR__ . '/../../includes/owner_helpers.php';
$me = (int) current_user_id(); $role = current_user_role();
try { to_sweep($conn); } catch (Throwable $e) { error_log('to_sweep: ' . $e->getMessage()); }
$od = to_for_task($conn, (int) $id);
if ($role === 'Employee' && (int) $task['assigned_to'] !== $me && !($od && (int) $od['user_id'] === $me)) { header('Location: index.php?error=' . urlencode('This task is not assigned to you.')); exit; }
$isAssignee = (int) $task['assigned_to'] === $me;
$canReviewTask = in_array($role, ['Admin', 'Manager'], true) && $task['status'] === 'Completed' && (!$isAssignee || is_owner($conn));
$canDecide = $od && !$od['decision'] && to_can_review($conn, $od, $me, $role);
include '../../includes/header.php'; include '../../includes/sidebar.php';
include __DIR__ . '/../../includes/tasks_theme.php'; // NEW (UI): RISE MOTIVE green and white in Tasks
?>
<div class="card shadow border-0">
    <div class="card-header bg-white"><h3 class="mb-0">Task Details</h3></div>
    <div class="card-body">
        <table class="table table-bordered mb-4">
            <tr><th width="220">Title</th><td><?= htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Description</th><td><?php require_once '../../includes/rich_content.php'; echo rc_render($task['description'] ?? ''); // CHANGED (Task 7): formatted descriptions shown as written; older plain text as before ?></td></tr>
            <tr><th>Project</th><td><?= htmlspecialchars($task['project_name'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Assigned To</th><td><?= htmlspecialchars($task['assignee_name'] ?? 'Unassigned', ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Priority</th><td><?= htmlspecialchars($task['priority'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Status</th><td><?= htmlspecialchars($task['status'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Due Date</th><td><?= $task['due_date'] ? date('d M Y', strtotime($task['due_date'])) : '—'; ?></td></tr>
            <tr><th>Accepted At</th><td><?= $task['accepted_at'] ? date('d M Y H:i', strtotime($task['accepted_at'])) : '—'; ?></td></tr>
            <tr><th>Submitted At</th><td><?= $task['submitted_at'] ? date('d M Y H:i', strtotime($task['submitted_at'])) : '—'; ?></td></tr>
            <tr><th>Completion Note</th><td><?= nl2br(htmlspecialchars($task['completion_note'] ?? '—', ENT_QUOTES, 'UTF-8')); ?></td></tr>
            <tr><th>Reviewed By</th><td><?= htmlspecialchars($task['reviewer_name'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Review Note</th><td><?= nl2br(htmlspecialchars($task['review_note'] ?? '—', ENT_QUOTES, 'UTF-8')); ?></td></tr>
            <tr><th>Performance Score</th><td><?= $task['performance_score'] !== null ? (int) $task['performance_score'] . ' / 100' : '—'; ?></td></tr>
            <?php /* NEW (RM SkillBank): required skills, assignment check and workplace evidence */
            try { require_once __DIR__ . '/../../includes/sb_match.php'; $sbI = sbm_task_info($conn, (int) $id); } catch (Throwable $e) { $sbI = ['skills' => [], 'assign' => null, 'eval' => null]; }
            if ($sbI['skills']) { ?><tr><th>Required skills</th><td><?= htmlspecialchars(implode(', ', array_column($sbI['skills'], 'name')), ENT_QUOTES, 'UTF-8'); ?></td></tr><?php }
            if ($sbI['assign']) { ?><tr><th>Assignment</th><td><?= (int) $sbI['assign']['verified'] ? '<span class="badge bg-success">Verified skills</span>' : '<span class="badge bg-warning text-dark">Unverified Assignment</span> <span class="small">gap: ' . htmlspecialchars((string) $sbI['assign']['gap'], ENT_QUOTES, 'UTF-8') . ' · reason: ' . htmlspecialchars((string) $sbI['assign']['reason'], ENT_QUOTES, 'UTF-8') . ((int) $sbI['assign']['supervised'] ? ' · supervised execution' : '') . '</span>'; ?></td></tr><?php }
            if ($sbI['eval']) { $e = $sbI['eval']; ?><tr><th>Workplace evidence</th><td class="small"><?= htmlspecialchars(trim(($e['quality'] ? 'Quality ' . $e['quality'] . '/5 · ' : '') . ($e['timeliness'] ? 'Timeliness ' . $e['timeliness'] . '/5 · ' : '') . ($e['accuracy'] ? 'Accuracy ' . $e['accuracy'] . '/5 · ' : '') . ($e['corrections'] !== null ? $e['corrections'] . ' correction(s) · ' : '') . ($e['customer_feedback'] ? 'Customer: ' . $e['customer_feedback'] . ' · ' : '') . ($e['notes'] ?: ''), ' ·'), ENT_QUOTES, 'UTF-8'); ?></td></tr><?php } ?>
            <?php // NEW (Smart tasks): where the task comes from and its target (separate from completion)
            require_once __DIR__ . '/../../includes/task_links.php'; $tlL = tl_get($conn, (int) $id);
            if ($tlL) { $tlP = tl_progress($conn, $tlL, $task); ?><tr><th>Linked record &amp; target</th><td><?= tl_badge($conn, $tlL, $task, true); ?>
                <?php if ($tlP) { ?><div class="small mt-1">Task status: <b><?= htmlspecialchars($task['status'], ENT_QUOTES, 'UTF-8'); ?></b> · Target achievement: <b><?= $tlP[2]; ?>%</b> — completing the task and reaching its target are assessed separately.</div><?php } ?>
                <?php if ($tlL['kpi_id']) { $kn = mysqli_fetch_row(mysqli_query($conn, 'SELECT name FROM kpis WHERE id = ' . (int) $tlL['kpi_id'])); ?><div class="small">Contributes to KPI: <?= htmlspecialchars((string) ($kn[0] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div><?php } ?></td></tr><?php } ?>
        </table>
        <?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { ?><div class="alert alert-<?= $c; ?> py-2 small"><?= htmlspecialchars($_GET[$k], ENT_QUOTES, 'UTF-8'); ?></div><?php } } ?>
        <?php if ($od) { $odUser = mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . (int) $od['user_id']))[0] ?? ''; ?>
        <!-- NEW: missed deadline (overdue accountability) -->
        <div class="border rounded p-3 mb-3" style="background:#FFF8F6">
            <div class="fw-semibold text-danger mb-1">Missed deadline · due <?= date('d M Y', strtotime($od['due_date'])); ?> · <?= htmlspecialchars($odUser, ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="small mb-2">Recommended: <b><?= htmlspecialchars(TO_ACTIONS[$od['recommendation']] ?? '—', ENT_QUOTES, 'UTF-8'); ?></b> — <?= htmlspecialchars((string) $od['recommendation_text'], ENT_QUOTES, 'UTF-8'); ?></div>
            <?php if ($od['explained_at']) { ?><div class="small mb-2"><b>Employee's explanation</b> (<?= date('d M Y H:i', strtotime($od['explained_at'])); ?>): <?= htmlspecialchars(TO_REASONS[$od['reason']] ?? '', ENT_QUOTES, 'UTF-8'); ?> — <?= nl2br(htmlspecialchars((string) $od['explanation'], ENT_QUOTES, 'UTF-8')); ?><?= $od['evidence_ref'] ? ' · <a href="overdue_action.php?evidence=' . (int) $od['id'] . '" target="_blank">evidence</a>' : ''; ?></div><?php } ?>
            <?php if ($od['decision']) { ?><div class="small"><span class="badge <?= $od['decision'] === 'Justified' ? 'bg-success' : 'bg-danger'; ?>"><?= $od['decision']; ?></span> <?= htmlspecialchars(TO_REASONS[$od['decided_reason']] ?? '', ENT_QUOTES, 'UTF-8'); ?> · <?= htmlspecialchars(TO_ACTIONS[$od['action']] ?? '', ENT_QUOTES, 'UTF-8'); ?><?= $od['new_due'] ? ' (new deadline ' . date('d M Y', strtotime($od['new_due'])) . ')' : ''; ?> · by <?= htmlspecialchars((string) $od['decided_name'], ENT_QUOTES, 'UTF-8'); ?>, <?= date('d M Y', strtotime($od['decided_at'])); ?><?= $od['review_note'] ? ' — ' . htmlspecialchars($od['review_note'], ENT_QUOTES, 'UTF-8') : ''; ?>
                <div class="text-muted"><?= $od['decision'] === 'Justified' ? 'Not counted against the employee in the performance report.' : 'Counted as a missed deadline in the performance report (KPI, recognition and pay recommendations read it).'; ?></div></div><?php } ?>
            <?php if (!$od['decision'] && (int) $od['user_id'] === $me) { ?>
            <form method="post" action="overdue_action.php" enctype="multipart/form-data" class="row g-2 mt-1 small"><input type="hidden" name="do" value="explain"><input type="hidden" name="rec" value="<?= (int) $od['id']; ?>"><input type="hidden" name="csrf" value="<?= htmlspecialchars(to_csrf(), ENT_QUOTES, 'UTF-8'); ?>">
                <div class="col-md-4"><label class="form-label mb-0">Reason</label><select name="reason" class="form-select form-select-sm" required><option value="">Choose…</option><?php foreach (TO_REASONS as $k => $l) { ?><option value="<?= $k; ?>"<?= $od['reason'] === $k ? ' selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
                <div class="col-md-5"><label class="form-label mb-0">Evidence (optional: PDF, image, document)</label><input type="file" name="evidence" class="form-control form-control-sm"></div>
                <div class="col-12"><label class="form-label mb-0">What happened?</label><textarea name="explanation" class="form-control form-control-sm" rows="2" maxlength="3000" required><?= htmlspecialchars((string) $od['explanation'], ENT_QUOTES, 'UTF-8'); ?></textarea></div>
                <div class="col-12"><button class="btn btn-sm btn-outline-primary"><?= $od['explained_at'] ? 'Update my explanation' : 'Send my explanation'; ?></button> <span class="text-muted">Your supervisor decides whether the delay is justified; justified delays do not lower your performance score.</span></div></form>
            <?php } ?>
            <?php if ($canDecide) { $staff = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names FROM users WHERE is_active = 1 AND id <> ' . (int) $od['user_id'] . ' ORDER BY names'), MYSQLI_ASSOC); ?>
            <form method="post" action="overdue_action.php" class="row g-2 mt-2 small border-top pt-2"><input type="hidden" name="do" value="review"><input type="hidden" name="rec" value="<?= (int) $od['id']; ?>"><input type="hidden" name="csrf" value="<?= htmlspecialchars(to_csrf(), ENT_QUOTES, 'UTF-8'); ?>">
                <div class="col-12 fw-semibold">Supervisor decision<?= !$od['explained_at'] ? ' <span class="text-muted fw-normal">(no explanation yet — you may wait for it)</span>' : ''; ?></div>
                <div class="col-md-4"><label class="form-label mb-0">Classification</label><select name="reason" class="form-select form-select-sm" required><option value="">Choose…</option><?php foreach (TO_REASONS as $k => $l) { ?><option value="<?= $k; ?>"<?= $od['reason'] === $k ? ' selected' : ''; ?>><?= $l; ?> (<?= in_array($k, TO_JUSTIFIED, true) ? 'justified' : 'not justified'; ?>)</option><?php } ?></select></div>
                <div class="col-md-4"><label class="form-label mb-0">Action</label><select name="action" class="form-select form-select-sm"><?php foreach (TO_ACTIONS as $k => $l) { ?><option value="<?= $k; ?>"<?= $od['recommendation'] === $k ? ' selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
                <div class="col-md-2"><label class="form-label mb-0">New deadline</label><input type="date" name="new_due" class="form-control form-control-sm" min="<?= date('Y-m-d'); ?>"></div>
                <div class="col-md-2"><label class="form-label mb-0">Reassign to</label><select name="new_user" class="form-select form-select-sm"><option value="">—</option><?php foreach ($staff as $u) { ?><option value="<?= (int) $u['id']; ?>"><?= htmlspecialchars($u['names'], ENT_QUOTES, 'UTF-8'); ?></option><?php } ?></select></div>
                <div class="col-12"><textarea name="note" class="form-control form-control-sm" rows="2" maxlength="2000" placeholder="Note (required when not justified)"></textarea></div>
                <div class="col-12"><button class="btn btn-sm btn-primary">Record the decision</button></div></form>
            <?php } ?>
            <?php foreach ($od['history'] as $h) { ?><div class="small text-muted mt-1">Earlier missed deadline: <?= date('d M Y', strtotime($h['due_date'])); ?> · <?= htmlspecialchars($h['decision'] ?: 'not decided', ENT_QUOTES, 'UTF-8'); ?></div><?php } ?>
        </div>
        <?php } ?>
        <div class="d-flex flex-wrap gap-2">
        <a href="index.php" class="btn btn-secondary">Back</a>
        <?php if ($isAssignee && $task['status'] === 'Pending') { ?><form method="POST" action="accept.php" class="d-inline"><input type="hidden" name="id" value="<?= (int) $task['id']; ?>"><button class="btn btn-success">Accept</button></form>
        <?php } elseif ($isAssignee && $task['status'] === 'Accepted') { ?><form method="POST" action="start.php" class="d-inline"><input type="hidden" name="id" value="<?= (int) $task['id']; ?>"><button class="btn btn-primary">Start Work</button></form>
        <?php } elseif ($isAssignee && $task['status'] === 'In Progress') { ?><a href="submit.php?id=<?= (int) $task['id']; ?>" class="btn btn-success">Submit as completed</a><?php } ?>
        <?php if ($canReviewTask) { ?><a href="review.php?id=<?= (int) $task['id']; ?>" class="btn btn-success">Review<?= $isAssignee ? ' (business owner)' : ''; ?></a><?php } ?>
        </div>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>