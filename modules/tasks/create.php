<?php
require '../../config/db.php';
require '../../includes/notification_helper.php';
require_once '../../includes/sms_messages.php'; // NEW: SMS to the employee (MY MOTIVE SMS, message 7)
require_role(['Admin', 'Manager']);
require_once '../../includes/sb_match.php'; // NEW (RM SkillBank): required skills, suggested employees, Unverified Assignment
try { sbm_ensure($conn); $sbOn = (bool) sb_skill_options($conn); } catch (Throwable $e) { error_log('sbm tasks: ' . $e->getMessage()); $sbOn = false; }
$sbSkills = array_values(array_filter(array_map('intval', (array) ($_POST['skill_ids'] ?? explode(',', (string) ($_GET['skills'] ?? ''))))));
$sbState = null;
// NEW (RM SkillBank): a task prepared from a Customer Portal service request (title, skills, recommended assignee).
if (!isset($_POST['save'])) { $title = mb_substr((string) ($_GET['title'] ?? ''), 0, 200); $description = mb_substr((string) ($_GET['description'] ?? ''), 0, 3000); $assignedTo = (int) ($_GET['assign'] ?? 0) ?: null; }
$sbSource = preg_match('/^portal_request:\d+$/', (string) ($_POST['sbm_source'] ?? $_GET['source'] ?? '')) ? (string) ($_POST['sbm_source'] ?? $_GET['source']) : '';
// NEW (Smart tasks): a task generated from a record (?from=customer:12, product:5, delegation:3, request:8, sale:40) is prefilled from it.
require_once '../../includes/task_links.php'; tl_ensure($conn);
$tlV = ['kind' => 'other'];
if (!isset($_POST['save'])) {
    $fromSrc = (string) ($_GET['from'] ?? ($sbSource !== '' ? str_replace('portal_request', 'request', $sbSource) : ''));
    if (preg_match('/^(customer|product|delegation|request|sale):(\d+)$/', $fromSrc, $fm) && ($src = tl_source($conn, $fm[1], (int) $fm[2]))) {
        $tlV = ['source_type' => $fm[1], 'source_id' => (int) $fm[2], 'customer_id' => $src[2], 'product_id' => $src[3],
                'kind' => ['customer' => 'follow_up', 'product' => 'sell', 'delegation' => 'follow_up', 'request' => 'deliver', 'sale' => 'follow_up'][$fm[1]]];
        if ($title === '') { $title = $src[4]; } if ($description === '') { $description = $src[5]; }
    }
} else { [$tlErr, $tlV] = tl_validate((array) ($_POST['tl'] ?? [])); }
if (isset($_POST['save'])) {
    $projectId = filter_input(INPUT_POST, 'project_id', FILTER_VALIDATE_INT);
    $title = trim($_POST['title'] ?? '');
    require_once '../../includes/rich_content.php'; // NEW (Task 7, spec 19): formatted description (bold, italic, lists, alignment)
    $description = rc_clean(trim((string) ($_POST['description'] ?? '')));
    $assignedTo = filter_input(INPUT_POST, 'assigned_to', FILTER_VALIDATE_INT) ?: null;
    $priority = $_POST['priority'] ?? '';
    $dueDate = trim($_POST['due_date'] ?? '');
    $validDue = $dueDate === '' || (($d = DateTime::createFromFormat('Y-m-d', $dueDate)) && $d->format('Y-m-d') === $dueDate);

    // NEW: the project must exist and be open, and the person must be an active user.
    $projectOk = false;
    if ($projectId) {
        // CHANGED (spec 23): an expired (deadline passed) or cancelled target takes no new task
        require_once __DIR__ . '/../../includes/rm_targets.php';
        $projectOk = tg_is_open($conn, (int) $projectId);
    }
    $assigneeOk = true;
    if ($assignedTo) {
        $u = mysqli_prepare($conn, 'SELECT id FROM users WHERE id = ? AND is_active = 1');
        mysqli_stmt_bind_param($u, 'i', $assignedTo);
        mysqli_stmt_execute($u);
        $assigneeOk = (bool) mysqli_fetch_assoc(mysqli_stmt_get_result($u));
    }

    if ($projectId && !$projectOk && mysqli_num_rows(mysqli_query($conn, 'SELECT 1 FROM projects WHERE id = ' . (int) $projectId))) {
        $error = 'This target has expired (or is closed): choose an open target, or extend its deadline first.'; // NEW (spec 23)
    } elseif (!$projectId || !$projectOk || $title === '' || !in_array($priority, ['Low', 'Medium', 'High'], true)) {
        $error = 'Please provide valid task details.';
    } elseif (mb_strlen(rc_text($description)) > 10000) {
        $error = 'The description is too long (maximum 10,000 characters of text).';
    } elseif (!$validDue) {
        // NEW: an invalid date used to be saved as it was typed.
        $error = 'Please provide a valid due date.';
    } elseif (!$assigneeOk) {
        $error = 'Please assign the task to an active employee.';
    } elseif (!empty($tlErr)) {
        $error = $tlErr; // NEW (Smart tasks)
    } elseif ($sbOn && ([$sbErr, $sbState] = sbm_task_validate($conn, $sbSkills, $assignedTo, $priority)) && $sbErr) {
        $error = $sbErr; // NEW (RM SkillBank): Unverified Assignment needs a reason
    } else {
        $status = 'Pending';
        $statement = mysqli_prepare($conn, "INSERT INTO tasks (project_id, title, description, assigned_to, priority, status, due_date) VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, ''))");
        mysqli_stmt_bind_param($statement, 'ississs', $projectId, $title, $description, $assignedTo, $priority, $status, $dueDate);
        if (mysqli_stmt_execute($statement)) {
            $taskId = (int) mysqli_insert_id($conn);
            require_once __DIR__ . '/../../includes/branch_helpers.php'; br_stamp($conn, 'tasks', $taskId, br_enabled($conn) ? br_write_branch($conn) : null); // NEW (Multi-branch)
            if ($sbOn) { try { sbm_task_saved($conn, $taskId, $sbSkills, $assignedTo, $sbState['reason'] ?? '', !empty($sbState['supervised']), current_user_id() ? (int) current_user_id() : null, $priority, $sbSource ?: null); } catch (Throwable $e) { error_log('sbm_task_saved: ' . $e->getMessage()); } }
            try { tl_save($conn, $taskId, $tlV, current_user_id() ? (int) current_user_id() : null); } catch (Throwable $e) { error_log('tl_save: ' . $e->getMessage()); } // NEW (Smart tasks)
            $bdgLine = (int) ($_POST['bdg_line'] ?? 0); // NEW (batch 75): a task created for a planned budget item is linked to it
            if ($bdgLine) { try { mysqli_query($conn, "UPDATE bdg_lines SET task_id = $taskId WHERE id = $bdgLine AND task_id IS NULL"); } catch (Throwable $e) { error_log('bdg line task: ' . $e->getMessage()); } }
            // CHANGED (batch 74): the employee is told BEFORE anything else — a task created from a target milestone used to
            // return to the target page first, so the assignee was never notified (no notification, no SMS).
            if ($assignedTo) {
                $dueDateText = $dueDate !== '' ? ' (due ' . date('d M Y', strtotime($dueDate)) . ')' : '';
                notifyUser(
                    $conn,
                    $assignedTo,
                    'New task assigned',
                    'You have been assigned a new ' . $priority . '-priority task: "' . $title . '"' . $dueDateText . '.'
                );
                // NEW: the same news by SMS.
                $creator = current_user_id();
                sms_notify_task_assigned($conn, $taskId, $creator ? (int) $creator : null);
            }
            // NEW (spec 18, RM Targets): a task created for a target milestone is linked to it; its approval moves the milestone.
            $tgMs = (int) ($_POST['tg_milestone'] ?? 0);
            if ($tgMs) { try { require_once __DIR__ . '/../../includes/rm_targets.php'; tg_ensure($conn);
                $ms = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, project_id, title FROM tg_milestones WHERE id = ' . $tgMs));
                if ($ms && (int) $ms['project_id'] === (int) $projectId) { $me = (int) current_user_id(); $nw = date('Y-m-d H:i:s');
                    mysqli_query($conn, "REPLACE INTO tg_task_milestone (task_id, milestone_id, linked_by, linked_at) VALUES ($taskId, $tgMs, $me, '$nw')");
                    tg_history($conn, (int) $projectId, $me, 'task_link', $ms['title'], null, 'Task #' . $taskId . ': ' . $title, 'Task created for the milestone');
                    header('Location: ../projects/view.php?id=' . (int) $projectId . '&success=' . urlencode('Task created and linked to the milestone.')); exit; }
            } catch (Throwable $e) { error_log('tg link: ' . $e->getMessage()); } }
            // CHANGED: message is urlencoded.
            header('Location: index.php?success=' . urlencode('Task created successfully.')); exit;
        }
        $error = 'Unable to create the task.';
    }
}
require_once __DIR__ . '/../../includes/rm_targets.php'; tg_ensure($conn); // CHANGED (spec 23): only targets still open (not expired)
$projects = mysqli_query($conn, 'SELECT id, project_name FROM projects WHERE ' . tg_open_sql() . ' ORDER BY project_name'); $employees = mysqli_query($conn, 'SELECT id, names FROM users WHERE is_active = 1 ORDER BY names'); include '../../includes/header.php'; include '../../includes/sidebar.php';
include __DIR__ . '/../../includes/tasks_theme.php'; // NEW (UI): RISE MOTIVE green and white in Tasks

$modal_icon = 'bi-check2-square';
$modal_title = 'Add Task';
$modal_subtitle = 'Create a new task for a project.';
?>

<div class="rm-modal-backdrop">
    <div class="rm-modal">
        <?php include '../../includes/model_header.php'; ?>

        <div class="rm-modal-body">
            <?php if (isset($error)) { ?>
            <div class="alert alert-danger d-flex align-items-center gap-2 mb-3" style="border-radius:10px; border:none; background:var(--accent-red-bg); color:var(--accent-red); font-size:13px; padding:10px 14px;">
                <i class="bi bi-exclamation-circle-fill"></i>
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
            </div>
            <?php } ?>

            <form method="POST">
                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Project</label>
                    <?php $bdgLineGet = (int) ($_POST['bdg_line'] ?? $_GET['bdg_line'] ?? 0); if ($bdgLineGet) { ?><input type="hidden" name="bdg_line" value="<?= $bdgLineGet; ?>"><div class="small text-primary mb-1">For a planned budget item: the task is linked to it.</div><?php } /* NEW (batch 75) */ ?>
                    <?php $tgMsGet = (int) ($_POST['tg_milestone'] ?? $_GET['tg_milestone'] ?? 0); if (!isset($projectId) && !empty($_GET['project_id'])) { $projectId = (int) $_GET['project_id']; }
                    if ($tgMsGet) { $tgMsRow = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT title FROM tg_milestones WHERE id = ' . $tgMsGet)); if ($tgMsRow) { ?>
                    <input type="hidden" name="tg_milestone" value="<?= $tgMsGet; ?>"><div class="small text-primary mb-1">For the target milestone “<?= htmlspecialchars($tgMsRow['title'], ENT_QUOTES, 'UTF-8'); ?>”: approving this task moves the milestone.</div>
                    <?php } } ?>
                    <select name="project_id" class="form-select rm-input" required>
                        <option value="">Select target</option>
                        <?php while ($project = mysqli_fetch_assoc($projects)) { ?>
                            <option value="<?= (int) $project['id']; ?>" <?= isset($projectId) && $projectId === (int) $project['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($project['project_name'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php } ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Task Title</label>
                    <input type="text" name="title" class="form-control rm-input" value="<?= htmlspecialchars($title ?? '', ENT_QUOTES, 'UTF-8'); ?>" required>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Description</label>
                    <?php require_once '../../includes/rich_content.php'; echo rc_editor('description', $description ?? '', 160, 10000, 'Describe the task: what to do, steps, expected result…'); // CHANGED (Task 7): formatted description ?>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold text-muted">Assign To</label>
                    <select name="assigned_to" class="form-select rm-input">
                        <option value="">Unassigned</option>
                        <?php while ($employee = mysqli_fetch_assoc($employees)) { ?>
                            <option value="<?= (int) $employee['id']; ?>" <?= isset($assignedTo) && $assignedTo === (int) $employee['id'] ? 'selected' : ''; ?>><?= htmlspecialchars($employee['names'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php } ?>
                    </select>
                    <div class="form-text">The employee is notified in the system and by SMS (if their phone number is saved).</div>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-4">
                        <label class="form-label small fw-semibold text-muted">Priority</label>
                        <select name="priority" class="form-select rm-input">
                            <?php foreach (['Low', 'Medium', 'High'] as $option) { ?>
                                <option value="<?= $option; ?>" <?= ($priority ?? 'Medium') === $option ? 'selected' : ''; ?>><?= $option; ?></option>
                            <?php } ?>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label small fw-semibold text-muted">Due Date</label>
                        <input type="date" name="due_date" class="form-control rm-input" value="<?= htmlspecialchars($dueDate ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="row mb-3"><?= tl_form_block($conn, $tlV); ?></div><!-- NEW (Smart tasks) -->
                <?php if ($sbOn) { echo sbm_task_form_block($conn, $sbSkills, 'assigned_to', $sbState); ?><input type="hidden" name="sbm_source" value="<?= htmlspecialchars($sbSource, ENT_QUOTES, 'UTF-8'); ?>"><?php } // NEW (RM SkillBank) ?>
                <div class="d-grid gap-2 d-md-flex justify-content-end mt-4">
                    <button type="submit" name="save" class="rm-btn rm-btn-primary">
                        <i class="bi bi-check-circle-fill me-2"></i>Save Task
                    </button>
                    <a href="index.php" class="rm-btn rm-btn-secondary">
                        <i class="bi bi-x-circle-fill me-2"></i>Cancel
                    </a>
                </div>
            </form>
        </div> <!-- rm-modal-body -->
    </div> <!-- rm-modal -->
</div> <!-- rm-modal-backdrop -->

<?php include '../../includes/footer.php'; ?>