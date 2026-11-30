<?php
require '../../config/db.php';
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT); if (!$id) { header('Location: index.php?success=Invalid task selected.'); exit; }
require_once __DIR__ . '/../../includes/branch_helpers.php'; br_guard_record($conn, 'tasks', $id); // NEW (Multi-branch): records of other branches are refused (and logged)
$statement = mysqli_prepare($conn, 'SELECT tasks.*, projects.project_name, users.names AS assignee_name, reviewer.names AS reviewer_name FROM tasks INNER JOIN projects ON tasks.project_id = projects.id LEFT JOIN users ON tasks.assigned_to = users.id LEFT JOIN users reviewer ON tasks.reviewed_by = reviewer.id WHERE tasks.id = ?');
mysqli_stmt_bind_param($statement, 'i', $id); mysqli_stmt_execute($statement); $task = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)); if (!$task) { header('Location: index.php?success=Task not found.'); exit; }
include '../../includes/header.php'; include '../../includes/sidebar.php';
include __DIR__ . '/../../includes/tasks_theme.php'; // NEW (UI): RISE MOTIVE green and white in Tasks
?>
<div class="card shadow border-0">
    <div class="card-header bg-white"><h3 class="mb-0">Task Details</h3></div>
    <div class="card-body">
        <table class="table table-bordered mb-4">
            <tr><th width="220">Title</th><td><?= htmlspecialchars($task['title'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Description</th><td><?= nl2br(htmlspecialchars($task['description'] ?? '', ENT_QUOTES, 'UTF-8')); ?></td></tr>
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
        </table>
        <a href="index.php" class="btn btn-secondary">Back</a>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>