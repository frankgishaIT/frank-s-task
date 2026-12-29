<?php
/**
 * NEW FILE: modules/budget/budget.php — ONE BUDGET: its plan and its implementation (batch 75).
 *   What was planned (each activity / item: quantity × unit cost, date, responsible person, target, task),
 *   how much was budgeted for each, what has actually been spent (approved expenses that name the item) and what is
 *   reserved (pending expenses and approved reserved funds), the remaining amount, the activities not yet implemented,
 *   spending of the budget's scope that names no item, and planned vs spent per target.
 *   Draft / rejected: the plan is edited directly. Approved: the plan changes through a revision (approved like an amount
 *   revision, in Budgets). Items are marked Completed or Cancelled with a note. Every change is in the audit trail.
 */
require __DIR__ . '/budget_common.php';
$L = bdg_lists($conn);
$canCreate = access_can('budget.create', $conn); $canApprove = access_can('budget.approve', $conn);
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$b = mysqli_fetch_assoc(mysqli_query($conn, "SELECT b.*, d.name AS department, p." . bdg_project_name_col($conn) . " AS project, f.name AS fund FROM budgets b LEFT JOIN departments d ON d.id = b.department_id LEFT JOIN projects p ON p.id = b.project_id LEFT JOIN funds f ON f.id = b.fund_id WHERE b.id = $id"));
if (!$b) { header('Location: budgets.php?error=' . urlencode('Budget not found.')); exit; }
$ref = bdg_ref('budget', $id); $back = 'budget.php?id=' . $id;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string) ($_POST['action'] ?? ''); $reason = trim((string) ($_POST['reason'] ?? ''));
    try {
        if ($act === 'save_plan') {
            if (!$canCreate || !in_array($b['status'], ['Draft', 'Rejected'], true)) { throw new RuntimeException('The plan of an approved budget changes through a revision.'); }
            $lines = bdg_lines_from_post($conn, $_POST); if (!$lines) { throw new RuntimeException('Add at least one planned item.'); }
            foreach ($lines as $ln) { if ($ln['project_id'] && ($why = bdg_project_refusal($conn, $ln['project_id'])) !== '' && !mysqli_fetch_row(mysqli_query($conn, 'SELECT 1 FROM bdg_lines WHERE budget_id = ' . $id . ' AND project_id = ' . (int) $ln['project_id']))) { throw new RuntimeException('"' . $ln['item'] . '": ' . $why); } }
            mysqli_begin_transaction($conn);
            $old = (float) $b['amount']; bdg_save_lines($conn, $id, $lines); $new = round(array_sum(array_column($lines, 'total')), 2);
            $s = mysqli_prepare($conn, 'UPDATE budgets SET amount = ?, original_amount = ?, updated_at = NOW() WHERE id = ?'); mysqli_stmt_bind_param($s, 'ddi', $new, $new, $id); mysqli_stmt_execute($s);
            bdg_audit($conn, 'Budget plan edited (' . count($lines) . ' items)', $ref, $old, $new, null, $me); mysqli_commit($conn);
            header('Location: ' . $back . '&success=' . urlencode('Plan saved: ' . count($lines) . ' item(s), RWF ' . number_format($new) . '.')); exit;
        }
        if ($act === 'propose_plan') {
            if (!$canCreate || $b['status'] !== 'Approved') { throw new RuntimeException('Only an approved budget is revised.'); }
            if (mb_strlen($reason) < 5) { throw new RuntimeException('Give the reason for changing the plan.'); }
            if ((int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM budget_revisions WHERE budget_id = $id AND status = 'Pending'"))[0]) { throw new RuntimeException('A revision of this budget is already waiting for approval.'); }
            $lines = bdg_lines_from_post($conn, $_POST); if (!$lines) { throw new RuntimeException('The plan needs at least one item.'); }
            foreach (bdg_lines($conn, $id) as $cur) { if (!in_array((int) $cur['id'], array_map('intval', array_column($lines, 'id')), true) && bdg_line_used($conn, (int) $cur['id']) > 0) { throw new RuntimeException('"' . $cur['item'] . '" already has money linked: keep it in the plan (you may lower it or mark it completed).'); } }
            $na = round(array_sum(array_column($lines, 'total')), 2); $old = (float) $b['amount']; $js = json_encode($lines, JSON_UNESCAPED_UNICODE);
            $s = mysqli_prepare($conn, 'INSERT INTO budget_revisions (budget_id, old_amount, new_amount, reason, requested_by, lines_json) VALUES (?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'iddsis', $id, $old, $na, $reason, $me, $js); mysqli_stmt_execute($s);
            $rid = (int) mysqli_insert_id($conn);
            bdg_audit($conn, 'Budget plan revision requested (' . count($lines) . ' items)', bdg_ref('revision', $rid) . ' / ' . $ref, $old, $na, $reason, $me);
            header('Location: ' . $back . '&success=' . urlencode('Plan revision sent for approval (' . $rwf($old) . ' → ' . $rwf($na) . '). The current plan stays until it is approved.')); exit;
        }
        if ($act === 'line_state' || $act === 'line_task') {
            if (!$canCreate && !$canApprove) { throw new RuntimeException('You cannot change this budget.'); }
            $lid = (int) $_POST['line_id']; $l = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM bdg_lines WHERE id = $lid AND budget_id = $id")); if (!$l) { throw new RuntimeException('Item not found.'); }
            if ($act === 'line_task') {
                $tid = (int) ($_POST['task_id'] ?? 0) ?: null; if ($tid && !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM tasks WHERE id = $tid"))) { throw new RuntimeException('Task not found.'); }
                mysqli_query($conn, 'UPDATE bdg_lines SET task_id = ' . ($tid ?: 'NULL') . " WHERE id = $lid"); bdg_audit($conn, 'Planned item linked to a task', $ref, $l['task_id'], $tid, $l['item'], $me);
                header('Location: ' . $back . '&success=' . urlencode($tid ? 'Task linked.' : 'Task unlinked.')); exit;
            }
            $st = isset(BDG_LINE_STATES[$_POST['state'] ?? '']) ? $_POST['state'] : 'planned';
            if ($st !== 'planned' && mb_strlen($reason) < 3) { throw new RuntimeException('Write a short note (what was done, or why it is cancelled).'); }
            if ($st === 'cancelled' && bdg_line_used($conn, $lid) > 0) { throw new RuntimeException('Money is already linked to this item: mark it Completed instead.'); }
            $s = mysqli_prepare($conn, 'UPDATE bdg_lines SET state = ?, state_note = ?, state_by = ?, state_at = NOW() WHERE id = ?'); $rn = $reason ?: null; mysqli_stmt_bind_param($s, 'ssii', $st, $rn, $me, $lid); mysqli_stmt_execute($s);
            bdg_audit($conn, 'Planned item ' . strtolower(BDG_LINE_STATES[$st]) . ': ' . $l['item'], $ref, BDG_LINE_STATES[$l['state']], BDG_LINE_STATES[$st], $reason ?: null, $me);
            header('Location: ' . $back . '&success=' . urlencode('"' . $l['item'] . '" marked ' . strtolower(BDG_LINE_STATES[$st]) . '.')); exit;
        }
        throw new RuntimeException('Unknown action.');
    } catch (RuntimeException $ex) { @mysqli_rollback($conn); $error = $ex->getMessage(); }
}
$P = bdg_plan($conn, $b); $T = $P['totals']; $F = $P['figures'];
$pendRev = mysqli_fetch_assoc(mysqli_query($conn, "SELECT r.*, u.names requester FROM budget_revisions r LEFT JOIN users u ON u.id = r.requested_by WHERE r.budget_id = $id AND r.status = 'Pending' ORDER BY r.id DESC LIMIT 1"));
$txOf = function (int $lid) use ($conn) { return mysqli_fetch_all(mysqli_query($conn, "SELECT id, transaction_date, amount, status, description FROM transactions WHERE budget_line_id = $lid AND transaction_type = 'Expense' AND status IN ('approved', 'pending') ORDER BY transaction_date DESC, id DESC LIMIT 50"), MYSQLI_ASSOC); };
$editable = $canCreate && in_array($b['status'], ['Draft', 'Rejected'], true);
include '../../includes/header.php'; include '../../includes/sidebar.php';
bdg_tabs('budgets.php');
?>
<?php if (isset($error)) { ?><div class="alert alert-danger"><?= $e($error); ?></div><?php } ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2"><div><h4 class="mb-0"><?= $e($b['name']); ?> <?= bdg_badge($b['status']); ?></h4>
    <div class="small text-muted"><?= $ref; ?> · <?= $e(bdg_period_label($b)); ?> · <?= $e(BDG_SCOPES[$b['scope']] ?? ''); ?> <?= $e(bdg_scope_label($b)); ?><?= $b['fund'] ? ' · fund ' . $e($b['fund']) : ''; ?></div></div>
    <a href="budgets.php?year=<?= (int) $b['financial_year']; ?>" class="btn btn-sm btn-outline-secondary">All budgets</a></div>
<div class="row g-2 mb-3 small"><?php foreach ([['Approved budget', $rwf($b['amount']), (float) $b['original_amount'] !== (float) $b['amount'] ? 'originally ' . $rwf($b['original_amount']) : ''], ['Planned in items', $rwf($T['planned']), abs($P['unallocated']) > 0.5 ? ($P['unallocated'] > 0 ? $rwf($P['unallocated']) . ' not yet planned' : $rwf(-$P['unallocated']) . ' above the budget') : 'all allocated'],
    ['Spent', $rwf($F ? $F['actual'] : $T['spent']), $F ? ($F['utilization'] !== null ? $F['utilization'] . '% of the budget' : '') : 'approved expenses'], ['Reserved', $rwf($T['reserved']), 'pending expenses and reserved funds'],
    ['Remaining', $rwf($F ? $F['available'] : $T['remaining']), 'budget − spent − reserved'], ['Not implemented', count($P['not_implemented']), 'planned date passed, nothing spent']] as [$l, $v, $n]) { ?>
    <div class="col-6 col-md-4 col-xl-2"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="text-muted"><?= $l; ?></div><div class="fw-bold fs-6"><?= $v; ?></div><div class="text-muted" style="font-size:11px"><?= $e($n); ?></div></div></div></div><?php } ?></div>
<?php if ($pendRev) { ?><div class="alert alert-light border small"><b>Revision waiting for approval</b> (<?= bdg_ref('revision', (int) $pendRev['id']); ?>): <?= $rwf($pendRev['old_amount']); ?> → <b><?= $rwf($pendRev['new_amount']); ?></b> · <?= $e($pendRev['reason']); ?> · <?= $e($pendRev['requester']); ?><?= $pendRev['lines_json'] ? ' · new plan of ' . count(json_decode($pendRev['lines_json'], true) ?: []) . ' item(s)' : ''; ?>. Approve it in <a href="budgets.php">Budgets</a>.</div><?php } ?>

<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm align-middle mb-0" style="font-size:12.5px">
    <thead><tr class="table-light"><th class="ps-3">Planned item</th><th class="text-end">Qty × unit cost</th><th class="text-end">Budgeted</th><th class="text-end">Spent</th><th class="text-end">Reserved</th><th class="text-end">Remaining</th><th>Date</th><th>Responsible</th><th>Target · task</th><th>Status</th><th class="pe-3"></th></tr></thead><tbody>
    <?php foreach ($P['lines'] as $l) { $lid = (int) $l['id']; $tx = $l['records'] ? $txOf($lid) : []; ?>
    <tr><td class="ps-3"><b><?= $e($l['item']); ?></b><?= $l['description'] ? '<div class="text-muted">' . nl2br($e($l['description'])) . '</div>' : ''; ?><?= $l['notes'] ? '<div class="text-muted fst-italic">' . $e($l['notes']) . '</div>' : ''; ?><?= $l['state_note'] ? '<div style="color:#0A7A4B">' . $e(BDG_LINE_STATES[$l['state']]) . ': ' . $e($l['state_note']) . '</div>' : ''; ?>
        <?php if ($tx) { ?><details><summary class="text-primary"><?= count($tx); ?> expense(s)</summary><?php foreach ($tx as $t) { ?><div><a href="../transactions/view.php?id=<?= (int) $t['id']; ?>">TX-<?= str_pad((string) $t['id'], 6, '0', STR_PAD_LEFT); ?></a> · <?= date('d M Y', strtotime($t['transaction_date'])); ?> · <?= $rwf($t['amount']); ?> · <?= $e($t['status']); ?></div><?php } ?></details><?php } ?></td>
        <td class="text-end text-nowrap"><?= rtrim(rtrim(number_format((float) $l['quantity'], 2), '0'), '.'); ?> × <?= number_format((float) $l['unit_cost']); ?></td><td class="text-end fw-semibold"><?= number_format((float) $l['total']); ?></td>
        <td class="text-end"><?= number_format($l['spent']); ?><?= $l['pct'] !== null && $l['spent'] > 0 ? '<div class="text-muted">' . $l['pct'] . '%</div>' : ''; ?></td><td class="text-end"><?= $l['reserved'] ? number_format($l['reserved']) : ''; ?></td>
        <td class="text-end <?= $l['remaining'] < 0 ? 'text-danger fw-bold' : ''; ?>"><?= number_format($l['remaining']); ?></td><td class="text-nowrap"><?= $l['planned_date'] ? date('d M Y', strtotime($l['planned_date'])) : '—'; ?></td><td><?= $e($l['responsible'] ?: '—'); ?></td>
        <td><?= $e($l['project'] ?: ($b['project'] ?: '—')); ?><?= $l['task_id'] ? '<div><a href="../tasks/view.php?id=' . (int) $l['task_id'] . '">#' . (int) $l['task_id'] . ' ' . $e($l['task_title']) . '</a> <span class="text-muted">' . $e($l['task_status']) . '</span></div>' : ''; ?></td>
        <td><?= bdg_line_badge($l['status']); ?></td>
        <td class="pe-3 text-nowrap"><?php if ($b['status'] === 'Approved' && $l['state'] === 'planned') { ?><a href="../transactions/create.php?line=<?= $lid; ?>" class="btn btn-sm btn-outline-primary py-0">Record expense</a><?php } ?>
            <?php if (($canCreate || $canApprove) && in_array($b['status'], ['Approved', 'Closed'], true)) { ?><details class="d-inline-block"><summary class="btn btn-sm btn-light border py-0">⋯</summary><div class="p-2 border rounded bg-white" style="position:absolute;z-index:5;min-width:260px;right:12px">
                <form method="POST" class="mb-2"><input type="hidden" name="action" value="line_state"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="line_id" value="<?= $lid; ?>"><input name="reason" class="form-control form-control-sm mb-1" placeholder="Note (what was done / why)">
                    <div class="d-flex gap-1"><?php if ($l['state'] !== 'done') { ?><button name="state" value="done" class="btn btn-sm btn-success py-0">Completed</button><?php } ?><?php if ($l['state'] !== 'cancelled') { ?><button name="state" value="cancelled" class="btn btn-sm btn-outline-danger py-0">Cancel</button><?php } ?><?php if ($l['state'] !== 'planned') { ?><button name="state" value="planned" class="btn btn-sm btn-outline-secondary py-0">Back to planned</button><?php } ?></div></form>
                <form method="POST" class="d-flex gap-1 mb-1"><input type="hidden" name="action" value="line_task"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="line_id" value="<?= $lid; ?>"><select name="task_id" class="form-select form-select-sm" data-no-search><option value="">No task</option><?php foreach ($L['tasks_open'] as $tk => $tl) { ?><option value="<?= (int) $tk; ?>" <?= (int) $l['task_id'] === (int) $tk ? 'selected' : ''; ?>><?= $e($tl); ?></option><?php } ?></select><button class="btn btn-sm btn-outline-primary py-0">Link</button></form>
                <?php $tp = (int) ($l['project_id'] ?: $b['project_id']); if ($tp && !$l['task_id']) { ?><a href="../tasks/create.php?project_id=<?= $tp; ?>&amp;bdg_line=<?= $lid; ?>&amp;title=<?= rawurlencode($l['item']); ?>&amp;description=<?= rawurlencode((string) $l['description']); ?>" class="small">+ Create a task for this item</a><?php } ?></div></details><?php } ?></td></tr>
    <?php } if (!$P['lines']) { ?><tr><td colspan="11" class="text-center text-muted py-3">No planned items: this budget was recorded as an amount only<?= $editable ? ' — add the plan below' : ($canCreate && $b['status'] === 'Approved' ? ' — propose a plan below (revision)' : ''); ?>.</td></tr><?php } ?></tbody>
    <tfoot><tr class="fw-bold"><td class="ps-3">Total</td><td></td><td class="text-end"><?= number_format($T['planned']); ?></td><td class="text-end"><?= number_format($T['spent']); ?></td><td class="text-end"><?= number_format($T['reserved']); ?></td><td class="text-end"><?= number_format($T['remaining']); ?></td><td colspan="5"></td></tr></tfoot></table></div></div></div>

<div class="row g-3 mb-3">
<?php if ($b['kind'] !== 'revenue') { ?><div class="col-lg-6"><div class="card border-0 shadow-sm h-100"><div class="card-body small"><h6>Spending not linked to a planned item</h6>
    <div><b><?= $rwf($P['unlinked']); ?></b> of approved expenses in this budget's scope and period name no item of this plan.</div><?php foreach ($P['unlinked_rows'] as $u) { ?><div class="d-flex justify-content-between border-bottom py-1"><a href="../transactions/view.php?id=<?= (int) $u['id']; ?>"><?= $e(date('d M', strtotime($u['transaction_date'])) . ' · ' . mb_strimwidth((string) $u['description'], 0, 50, '…')); ?></a><span><?= $rwf($u['amount']); ?></span></div><?php } ?><div class="text-muted">Choose the planned item when recording an expense so it is compared with the plan.</div></div></div></div><?php } ?>
<div class="col-lg-6"><div class="card border-0 shadow-sm h-100"><div class="card-body small"><h6>Planned vs spent by target</h6><?php foreach ($P['by_target'] as $k => $v) { ?><div class="d-flex justify-content-between border-bottom py-1"><span><?= $e($k); ?></span><span><?= $rwf($v['spent']); ?> of <?= $rwf($v['planned']); ?></span></div><?php } if (!$P['by_target']) { echo '<div class="text-muted">No planned item.</div>'; } ?></div></div></div>
</div>

<?php if ($editable || ($canCreate && $b['status'] === 'Approved' && !$pendRev)) { $edit = array_map(function ($l) { return $l; }, $P['lines']); ?>
<details class="card border-0 shadow-sm" <?= isset($error) || !$P['lines'] ? 'open' : ''; ?>><summary class="card-body py-2 fw-semibold"><?= $editable ? 'Edit the plan' : 'Propose a change of the plan (revision)'; ?></summary>
<form method="POST" class="card-body pt-0"><input type="hidden" name="action" value="<?= $editable ? 'save_plan' : 'propose_plan'; ?>"><input type="hidden" name="id" value="<?= $id; ?>">
    <?= bdg_plan_editor($conn, $edit, $L['users'], array_column($L['projects_open'], 'name', 'id') + array_column(array_filter(array_map(function ($l) { return ['id' => $l['project_id'], 'name' => $l['project']]; }, $P['lines']), function ($x) { return $x['id']; }), 'name', 'id'), $L['tasks_open']); ?>
    <?php if (!$editable) { ?><input name="reason" class="form-control form-control-sm mb-2" placeholder="Why the plan changes (required)" required><div class="small text-muted mb-2">The new total becomes the budget amount once the revision is approved. Items with money linked cannot be removed.</div><?php } ?>
    <button class="btn btn-sm btn-primary"><?= $editable ? 'Save the plan' : 'Send the revision for approval'; ?></button></form></details>
<?php } ?>
<?php include '../../includes/footer.php'; ?>