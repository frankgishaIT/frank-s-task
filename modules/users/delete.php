<?php
require '../../config/db.php';
require_role(['Admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

if (!$id) {
    header('Location: index.php?success=Invalid employee selected.');
    exit;
}

$statement = mysqli_prepare($conn, 'UPDATE users SET is_active = 0 WHERE id = ?');
mysqli_stmt_bind_param($statement, 'i', $id);
mysqli_stmt_execute($statement);

$message = mysqli_stmt_affected_rows($statement) > 0
    ? 'Employee deactivated successfully.'
    : 'Employee not found or already inactive.';
// NEW (integration): remind about work still assigned to the deactivated employee.
try {
    $open = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM tasks WHERE assigned_to = " . (int) $id . " AND status IN ('Pending', 'Accepted', 'In Progress')"))[0] ?? 0);
    if ($open) { $message .= ' ' . $open . ' open task(s) are still assigned to them: reassign them in Tasks.'; }
} catch (Throwable $e) { }

header('Location: index.php?success=' . urlencode($message));
exit;