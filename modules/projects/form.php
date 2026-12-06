<?php
/**
 * NEW FILE: modules/projects/form.php — the target definition form (create.php and edit.php).
 * Name, description, category, how it is measured (source module, verified records, filters), expected value and
 * unit, start and deadline, owner, team and department. Changing the expected value, the measurement or the dates of
 * an existing target needs a reason, kept in the history with the old and new values.
 */
require __DIR__ . '/common.php';
$editing = isset($TG_EDIT) && $TG_EDIT;
$pid = $editing ? (int) ($_GET['id'] ?? $_POST['id'] ?? 0) : 0;
if (!tgc($editing ? 'edit' : 'create')) { tg_go('index.php', 'error', 'You may not ' . ($editing ? 'change' : 'create') . ' targets.'); }
$cur = $editing ? tg_get($conn, $pid) : null;
if ($editing && !$cur) { tg_go('index.php', 'error', 'Target not found.'); }
$users = tg_users($conn);
$products = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, product_name FROM products WHERE is_active = 1 ORDER BY product_name'), MYSQLI_ASSOC) as $p) { $products[(int) $p['id']] = $p['product_name']; }
$branches = []; try { foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM branches ORDER BY name'), MYSQLI_ASSOC) as $b) { $branches[(int) $b['id']] = $b['name']; } } catch (Throwable $e) {}
$depts = []; try { foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments ORDER BY name'), MYSQLI_ASSOC) as $b) { $depts[(int) $b['id']] = $b['name']; } } catch (Throwable $e) {}
$v = $_POST ?: ($cur ? ['project_name' => $cur['project_name'], 'description' => $cur['description'] ?? '', 'category' => $cur['category'], 'measure' => $cur['measure'], 'target_value' => $cur['defined'] ? (float) $cur['target_value'] : '',
    'unit' => $cur['defined'] ? $cur['unit'] : '', 'start_date' => $cur['start_date'], 'end_date' => $cur['end_date'], 'owner_id' => $cur['owner_id'], 'team' => array_filter(explode(',', (string) $cur['team_ids'])), 'department_id' => $cur['department_id'] ?? '',
    'scope' => $cur['scope'], 'p_product' => $cur['p']['product_id'] ?? '', 'p_branch' => $cur['p']['branch_id'] ?? '', 'p_service' => $cur['p']['service_id'] ?? '', 'p_new_only' => $cur['p']['new_only'] ?? '', 'p_linked_only' => $cur['p']['linked_only'] ?? '', 'p_category' => $cur['p']['category'] ?? '']
    : ['measure' => 'sales_revenue', 'scope' => 'business', 'start_date' => date('Y-m-d'), 'owner_id' => $TG_ME, 'team' => []]);
$v += ['project_name' => '', 'description' => '', 'category' => '', 'target_value' => '', 'unit' => '', 'end_date' => '', 'department_id' => '', 'p_product' => '', 'p_branch' => '', 'p_service' => '', 'p_new_only' => '', 'p_linked_only' => '', 'p_category' => '', 'change_reason' => '', 'team' => []];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = mb_substr(trim((string) $v['project_name']), 0, 150); $desc = mb_substr(trim((string) $v['description']), 0, 2000);
    $sd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v['start_date']) ? $v['start_date'] : ''; $ed = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v['end_date']) ? $v['end_date'] : '';
    if (!tg_csrf_ok()) { $error = 'The form expired. Please try again.'; }
    elseif (mb_strlen($name) < 3) { $error = 'Give the target a name.'; }
    elseif (!$sd || !$ed) { $error = 'Give the start date and the deadline.'; }
    elseif ($ed < $sd) { $error = 'The deadline is before the start date.'; }
    else {
        $in = $v; $in['start_date'] = $sd; $in['end_date'] = $ed;
        if (!$editing) {
            $s = mysqli_prepare($conn, "INSERT INTO projects (project_name, description, start_date, end_date, status, created_by) VALUES (?, ?, ?, ?, 'Active', ?)");
            mysqli_stmt_bind_param($s, 'ssssi', $name, $desc, $sd, $ed, $TG_ME); mysqli_stmt_execute($s); $pid = (int) mysqli_insert_id($conn);
            $error = tg_save($conn, $pid, $in, $TG_ME);
            if ($error) { mysqli_query($conn, 'DELETE FROM projects WHERE id = ' . $pid); }
        } else {
            $error = tg_save($conn, $pid, $in, $TG_ME);
            if (!$error) {
                if ($name !== $cur['project_name']) { tg_history($conn, $pid, $TG_ME, 'value', 'name', $cur['project_name'], $name, $v['change_reason'] ?: null); }
                $s = mysqli_prepare($conn, 'UPDATE projects SET project_name = ?, description = ?, start_date = ?, end_date = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'ssssi', $name, $desc, $sd, $ed, $pid); mysqli_stmt_execute($s);
            }
        }
        if (!$error) { tg_refresh($conn, $pid, false); tg_go('view.php?id=' . $pid, 'success', $editing ? 'Target updated.' : 'Target created. Its progress is now followed automatically.'); }
    }
}
$sel = function ($a, $b) { return (string) $a === (string) $b ? 'selected' : ''; };
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<h3 class="mb-2"><?= $editing ? 'Edit target' : 'New target'; ?></h3>
<?php if ($editing && !$cur['defined']) { ?><div class="alert alert-info py-2 small">This target was created before automatic tracking: choose how it is measured so its progress and status are calculated.</div><?php } ?>
<?php if ($error) { ?><div class="alert alert-danger py-2 small"><?= tg_e($error); ?></div><?php } ?>
<form method="post" class="card border-0 shadow-sm p-3" style="max-width:900px"><?= tg_csrf_field(); ?><?php if ($editing) { ?><input type="hidden" name="id" value="<?= $pid; ?>"><?php } ?>
<div class="row g-2 small">
    <div class="col-md-8"><label class="form-label mb-0">Target name *</label><input name="project_name" class="form-control form-control-sm" maxlength="150" required value="<?= tg_e($v['project_name']); ?>" placeholder="Acquire 20 new paying organizations"></div>
    <div class="col-md-4"><label class="form-label mb-0">Category *</label><select name="category" class="form-select form-select-sm"><?php foreach (TG_CATEGORIES as $c) { ?><option <?= $sel($v['category'], $c); ?>><?= tg_e($c); ?></option><?php } ?></select></div>
    <div class="col-12"><label class="form-label mb-0">Description</label><textarea name="description" class="form-control form-control-sm" rows="2" maxlength="2000"><?= tg_e($v['description']); ?></textarea></div>
    <div class="col-12 mt-2"><h6 class="mb-0">How the achievement is measured</h6><div class="text-muted">The actual achievement is read from verified records of the module — never typed by hand.</div></div>
    <div class="col-md-8"><label class="form-label mb-0">Measure (source module) *</label><select name="measure" id="tgMeasure" class="form-select form-select-sm">
        <?php foreach (TG_MEASURES as $k => $m) { ?><option value="<?= $k; ?>" data-unit="<?= tg_e($m[1]); ?>" data-rule="<?= tg_e($m[4]); ?>" <?= $sel($v['measure'], $k); ?>><?= tg_e($m[2] . ' — ' . $m[0]); ?></option><?php } ?></select>
        <div class="form-text" id="tgRule"></div></div>
    <div class="col-6 col-md-2"><label class="form-label mb-0">Expected value *</label><input type="number" step="any" min="0" name="target_value" class="form-control form-control-sm" required value="<?= tg_e($v['target_value']); ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label mb-0">Unit</label><input name="unit" id="tgUnit" class="form-control form-control-sm" maxlength="30" value="<?= tg_e($v['unit']); ?>" placeholder="organizations"></div>
    <div class="col-md-4 tgp" data-m="sales_revenue payments_received paying_customers sales_count units_sold leads_converted leads_created delegations_done"><label class="form-label mb-0">Only this product / service</label><select name="p_product" class="form-select form-select-sm"><option value="">Any</option><?php foreach ($products as $i => $n) { ?><option value="<?= $i; ?>" <?= $sel($v['p_product'], $i); ?>><?= tg_e($n); ?></option><?php } ?></select></div>
    <div class="col-md-4 tgp" data-m="sq_completed"><label class="form-label mb-0">Only this service</label><select name="p_service" class="form-select form-select-sm"><option value="">Any</option><?php foreach ($products as $i => $n) { ?><option value="<?= $i; ?>" <?= $sel($v['p_service'], $i); ?>><?= tg_e($n); ?></option><?php } ?></select></div>
    <?php if (count($branches) > 1) { ?><div class="col-md-4 tgp" data-m="sales_revenue payments_received paying_customers sales_count units_sold new_customers income_received sq_completed sq_within_pct"><label class="form-label mb-0">Only this branch</label><select name="p_branch" class="form-select form-select-sm"><option value="">All branches</option><?php foreach ($branches as $i => $n) { ?><option value="<?= $i; ?>" <?= $sel($v['p_branch'], $i); ?>><?= tg_e($n); ?></option><?php } ?></select></div><?php } ?>
    <div class="col-md-4 tgp" data-m="paying_customers"><label class="mt-3"><input type="checkbox" name="p_new_only" value="1" <?= $v['p_new_only'] ? 'checked' : ''; ?>> Only customers paying for the first time</label></div>
    <div class="col-md-4 tgp" data-m="income_received"><label class="mt-3"><input type="checkbox" name="p_linked_only" value="1" <?= $v['p_linked_only'] ? 'checked' : ''; ?>> Only income linked to this target</label></div>
    <div class="col-md-4 tgp" data-m="income_received"><label class="form-label mb-0">Only this income category</label><input name="p_category" class="form-control form-control-sm" maxlength="80" value="<?= tg_e($v['p_category']); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">Count records of</label><select name="scope" class="form-select form-select-sm"><option value="business" <?= $sel($v['scope'], 'business'); ?>>The whole business</option><option value="team" <?= $sel($v['scope'], 'team'); ?>>Only the owner and team</option></select></div>
    <div class="col-12 mt-2"><h6 class="mb-0">Dates and responsibility</h6></div>
    <div class="col-6 col-md-3"><label class="form-label mb-0">Start *</label><input type="date" name="start_date" class="form-control form-control-sm" required value="<?= tg_e($v['start_date']); ?>"></div>
    <div class="col-6 col-md-3"><label class="form-label mb-0">Deadline *</label><input type="date" name="end_date" class="form-control form-control-sm" required value="<?= tg_e($v['end_date']); ?>"></div>
    <div class="col-md-3"><label class="form-label mb-0">Owner (responsible)</label><select name="owner_id" class="form-select form-select-sm"><option value="">—</option><?php foreach ($users as $i => $n) { ?><option value="<?= $i; ?>" <?= $sel($v['owner_id'], $i); ?>><?= tg_e($n); ?></option><?php } ?></select></div>
    <div class="col-md-3"><label class="form-label mb-0">Department (team)</label><select name="department_id" class="form-select form-select-sm"><option value="">—</option><?php foreach ($depts as $i => $n) { ?><option value="<?= $i; ?>" <?= $sel($v['department_id'], $i); ?>><?= tg_e($n); ?></option><?php } ?></select></div>
    <div class="col-12"><label class="form-label mb-0">Team members</label><select name="team[]" multiple size="5" class="form-select form-select-sm"><?php foreach ($users as $i => $n) { ?><option value="<?= $i; ?>" <?= in_array((string) $i, array_map('strval', (array) $v['team']), true) ? 'selected' : ''; ?>><?= tg_e($n); ?></option><?php } ?></select><div class="form-text">Ctrl/Cmd + click to choose several. They receive the warnings and their contributions are shown.</div></div>
    <?php if ($editing && $cur['defined']) { ?><div class="col-12"><label class="form-label mb-0">Reason for the change (needed when the expected value, the measure or the dates change)</label><input name="change_reason" class="form-control form-control-sm" maxlength="300" value="<?= tg_e($v['change_reason']); ?>"></div><?php } ?>
</div>
<div class="mt-3"><button class="btn btn-primary btn-sm"><?= $editing ? 'Save' : 'Create the target'; ?></button> <a href="<?= $editing ? 'view.php?id=' . $pid : 'index.php'; ?>" class="btn btn-outline-secondary btn-sm">Back</a></div>
</form>
<script>
(function () {
    var m = document.getElementById('tgMeasure'), u = document.getElementById('tgUnit'), r = document.getElementById('tgRule');
    function show() { var o = m.options[m.selectedIndex]; r.textContent = 'Counts: ' + o.getAttribute('data-rule') + '.'; if (!u.value || u.dataset.auto === '1') { u.value = o.getAttribute('data-unit'); u.dataset.auto = '1'; }
        document.querySelectorAll('.tgp').forEach(function (x) { var on = (' ' + x.getAttribute('data-m') + ' ').indexOf(' ' + m.value + ' ') >= 0; x.style.display = on ? '' : 'none'; x.querySelectorAll('input,select').forEach(function (i) { i.disabled = !on; }); }); }
    u.addEventListener('input', function () { u.dataset.auto = '0'; }); m.addEventListener('change', show); show();
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>