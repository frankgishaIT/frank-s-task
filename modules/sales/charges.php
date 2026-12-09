<?php
/**
 * NEW FILE: modules/sales/charges.php — ADDITIONAL CHARGES CONFIGURATION (Task 11). Admins only.
 * Each charge: name, description, fixed amount or percentage, currency, which services / products it may apply to, what a
 * percentage is calculated on, effective dates, taxable or not, available to employees or not, and — only if management
 * decides so, with the reason — required (added to every concerned sale). Otherwise every charge is optional on the sale.
 * Changing a charge never changes past sales: each sale keeps its own copy of the charges applied. Changes are logged.
 * VAT is not configured here: it comes from Tax Intelligence (rules and the VAT status).
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/sale_charges.php';
require_role(['Admin']);
sc_ensure($conn);
if (empty($_SESSION['sc_csrf'])) { $_SESSION['sc_csrf'] = bin2hex(random_bytes(16)); }
$go = function ($t, $m, $id = 0) { header('Location: charges.php?' . ($id ? 'id=' . $id . '&' : '') . $t . '=' . urlencode($m)); exit; };
$u = (int) current_user_id();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['sc_csrf'], (string) ($_POST['csrf'] ?? ''))) { $go('error', 'The page had expired.'); }
    $id = (int) ($_POST['id'] ?? 0);
    $g = function ($k, $n = 255) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
    $name = $g('name', 80); $desc = $g('description') ?: null; $method = $g('method') === 'percent' ? 'percent' : 'fixed';
    $amount = $method === 'fixed' ? (float) str_replace(',', '', $g('amount', 20)) : null; $rate = $method === 'percent' ? (float) $g('rate', 10) : null;
    $applies = isset(SC_APPLIES[$g('applies_to')]) ? $g('applies_to') : 'all'; $base = isset(SC_BASES[$g('base')]) ? $g('base') : 'net';
    $ids = implode(',', array_map('intval', (array) ($_POST['product_ids'] ?? []))) ?: null;
    $from = $g('effective_from', 10); $to = $g('effective_to', 10) ?: null;
    $taxable = isset($_POST['taxable']) ? 1 : 0; $emp = isset($_POST['employee_available']) ? 1 : 0; $req = isset($_POST['required']) ? 1 : 0; $reqWhy = $g('required_reason') ?: null;
    $status = $g('status') === 'Inactive' ? 'Inactive' : 'Active';
    $err = [];
    if ($name === '') { $err[] = 'Give the charge a name.'; }
    if ($method === 'fixed' && $amount <= 0) { $err[] = 'Give the fixed amount.'; }
    if ($method === 'percent' && ($rate <= 0 || $rate > 100)) { $err[] = 'Give a percentage between 0 and 100.'; }
    if (!DateTime::createFromFormat('Y-m-d', $from)) { $err[] = 'Give the effective date.'; }
    if ($to && $to < $from) { $err[] = 'The end date is before the start date.'; }
    if ($applies === 'selected' && !$ids) { $err[] = 'Choose the services / products it applies to.'; }
    if ($req && mb_strlen((string) $reqWhy) < 5) { $err[] = 'A required charge is added to every concerned sale: give the reason (e.g. the decision or regulation).'; }
    if ($err) { $go('error', implode(' ', $err), $id); }
    $now = date('Y-m-d H:i:s');
    if ($id) {
        $s = mysqli_prepare($conn, 'UPDATE sale_charge_types SET name = ?, description = ?, method = ?, amount = ?, rate = ?, applies_to = ?, product_ids = ?, base = ?, effective_from = ?, effective_to = ?, taxable = ?, employee_available = ?, required = ?, required_reason = ?, status = ?, updated_by = ?, updated_at = ? WHERE id = ?');
        mysqli_stmt_bind_param($s, 'sssddsssssiiissisi', $name, $desc, $method, $amount, $rate, $applies, $ids, $base, $from, $to, $taxable, $emp, $req, $reqWhy, $status, $u, $now, $id);
    } else {
        $s = mysqli_prepare($conn, 'INSERT INTO sale_charge_types (name, description, method, amount, rate, applies_to, product_ids, base, effective_from, effective_to, taxable, employee_available, required, required_reason, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'sssddsssssiiissis', $name, $desc, $method, $amount, $rate, $applies, $ids, $base, $from, $to, $taxable, $emp, $req, $reqWhy, $status, $u, $now);
    }
    mysqli_stmt_execute($s); if (!$id) { $id = (int) mysqli_insert_id($conn); }
    access_log($conn, $u, null, null, 'sale_charge', 'Charge "' . $name . '" saved: ' . ($method === 'fixed' ? 'RWF ' . number_format($amount, 2) : $rate . '%') . ', ' . SC_APPLIES[$applies] . ', from ' . $from . ($to ? ' to ' . $to : '') . ', ' . ($taxable ? 'taxable' : 'not taxable') . ', ' . ($emp ? 'employees may apply it' : 'Admins / Managers only') . ($req ? ', REQUIRED: ' . $reqWhy : ', optional') . ', ' . $status);
    $go('success', 'Charge saved. Past sales keep the charges they were made with.', $id);
}
$rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sale_charge_types ORDER BY status, sort_order, name'), MYSQLI_ASSOC);
$sel = (int) ($_GET['id'] ?? 0); $cur = null; foreach ($rows as $r) { if ((int) $r['id'] === $sel) { $cur = $r; } }
$new = isset($_GET['new']);
$products = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, product_name, item_type FROM products WHERE is_active = 1 ORDER BY item_type DESC, product_name'), MYSQLI_ASSOC);
$used = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT charge_type_id, COUNT(*) n, SUM(amount) a FROM sale_charges GROUP BY charge_type_id'), MYSQLI_ASSOC) as $x) { $used[(int) $x['charge_type_id']] = $x; }
include '../../includes/header.php';
include '../../includes/sidebar.php';
?>
<div class="d-flex justify-content-between align-items-end mb-2"><div><h3 class="mb-0">Additional charges</h3><div class="small text-muted">Fees employees may add to a sale. Every charge is optional on the sale unless you make it required. VAT comes from <a href="../tax/index.php">Tax Intelligence</a>.</div></div>
<div class="d-flex gap-1 flex-shrink-0"><a href="?new=1" class="btn btn-outline-primary btn-sm"><i class="bi bi-plus"></i> New charge</a><a href="index.php" class="btn btn-outline-secondary btn-sm">Sales</a></div></div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . sc_e($_GET[$k]) . '</div>'; } } ?>
<div class="row g-3">
<div class="col-lg-6"><div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table table-sm mb-0 small" data-no-export>
<tr class="table-light"><th class="ps-3">Charge</th><th>Amount</th><th>Applies to</th><th>Used</th><th>Status</th></tr>
<?php foreach ($rows as $r) { ?><tr class="<?= $sel === (int) $r['id'] ? 'table-active' : ''; ?>"><td class="ps-3"><a href="?id=<?= (int) $r['id']; ?>"><?= sc_e($r['name']); ?></a><div class="text-muted"><?= (int) $r['required'] ? '<strong>required</strong>' : 'optional'; ?> · <?= (int) $r['taxable'] ? 'taxable' : 'not taxable'; ?> · <?= (int) $r['employee_available'] ? 'employees' : 'Admins/Managers'; ?></div></td>
<td><?= $r['method'] === 'percent' ? rtrim(rtrim(number_format((float) $r['rate'], 3), '0'), '.') . '%' : 'RWF ' . number_format((float) $r['amount'], 0); ?></td><td><?= sc_e(SC_APPLIES[$r['applies_to']] ?? ''); ?></td>
<td><?= isset($used[(int) $r['id']]) ? (int) $used[(int) $r['id']]['n'] . ' sale(s)' : '—'; ?></td><td><?= sc_e($r['status']); ?><?= $r['effective_to'] && $r['effective_to'] < date('Y-m-d') ? ' (ended)' : ''; ?></td></tr><?php } ?>
<?php if (!$rows) { ?><tr><td colspan="5" class="text-center text-muted py-3">No charge yet. Examples: Communication fee (RWF 500), Payment processing fee (2%), Packaging, Transport.</td></tr><?php } ?>
</table></div></div></div>
<div class="col-lg-6"><?php if ($cur || $new) { $c = $cur ?: ['id' => 0, 'name' => '', 'description' => '', 'method' => 'fixed', 'amount' => '', 'rate' => '', 'currency' => 'RWF', 'applies_to' => 'all', 'product_ids' => '', 'base' => 'net', 'effective_from' => date('Y-m-d'), 'effective_to' => '', 'taxable' => 1, 'employee_available' => 1, 'required' => 0, 'required_reason' => '', 'status' => 'Active']; $pids = array_map('intval', explode(',', (string) $c['product_ids'])); ?>
<div class="card border-0 shadow-sm"><div class="card-body"><h6><?= $cur ? 'Edit: ' . sc_e($cur['name']) : 'New charge'; ?></h6>
<form method="POST" class="row g-2 small"><input type="hidden" name="csrf" value="<?= $_SESSION['sc_csrf']; ?>"><input type="hidden" name="id" value="<?= (int) $c['id']; ?>">
    <div class="col-md-6"><label class="form-label mb-0">Name</label><input name="name" maxlength="80" class="form-control form-control-sm" value="<?= sc_e($c['name']); ?>" required placeholder="e.g. Communication Fee"></div>
    <div class="col-md-6"><label class="form-label mb-0">Description (shown to the employee)</label><input name="description" class="form-control form-control-sm" value="<?= sc_e($c['description']); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">Calculation</label><select name="method" class="form-select form-select-sm"><option value="fixed" <?= $c['method'] === 'fixed' ? 'selected' : ''; ?>>Fixed amount</option><option value="percent" <?= $c['method'] === 'percent' ? 'selected' : ''; ?>>Percentage</option></select></div>
    <div class="col-md-3"><label class="form-label mb-0">Amount</label><input name="amount" class="form-control form-control-sm" value="<?= sc_e($c['amount']); ?>"></div>
    <div class="col-md-3"><label class="form-label mb-0">Percentage</label><input name="rate" class="form-control form-control-sm" value="<?= sc_e($c['rate']); ?>"></div>
    <div class="col-md-2"><label class="form-label mb-0">Currency</label><input class="form-control form-control-sm" value="RWF" disabled title="Sales are recorded in RWF"></div>
    <div class="col-md-6"><label class="form-label mb-0">Applies to</label><select name="applies_to" class="form-select form-select-sm"><?php foreach (SC_APPLIES as $k => $l) { ?><option value="<?= $k; ?>" <?= $c['applies_to'] === $k ? 'selected' : ''; ?>><?= sc_e($l); ?></option><?php } ?></select></div>
    <div class="col-md-6"><label class="form-label mb-0">A percentage is calculated on</label><select name="base" class="form-select form-select-sm"><?php foreach (SC_BASES as $k => $l) { ?><option value="<?= $k; ?>" <?= $c['base'] === $k ? 'selected' : ''; ?>><?= sc_e($l); ?></option><?php } ?></select></div>
    <div class="col-12"><label class="form-label mb-0">Selected services / products (when "Selected" above)</label><select name="product_ids[]" multiple size="5" class="form-select form-select-sm"><?php foreach ($products as $p) { ?><option value="<?= (int) $p['id']; ?>" <?= in_array((int) $p['id'], $pids, true) ? 'selected' : ''; ?>><?= sc_e($p['product_name']); ?> (<?= sc_e($p['item_type']); ?>)</option><?php } ?></select></div>
    <div class="col-md-6"><label class="form-label mb-0">Effective from</label><input type="date" name="effective_from" class="form-control form-control-sm" value="<?= sc_e($c['effective_from']); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Effective to (optional)</label><input type="date" name="effective_to" class="form-control form-control-sm" value="<?= sc_e($c['effective_to']); ?>"></div>
    <div class="col-12"><label class="me-3"><input type="checkbox" name="taxable" <?= (int) $c['taxable'] ? 'checked' : ''; ?>> Taxable (VAT is calculated on it when VAT is charged)</label><label><input type="checkbox" name="employee_available" <?= (int) $c['employee_available'] ? 'checked' : ''; ?>> Employees may apply it</label></div>
    <div class="col-12 border rounded p-2" style="background:#FFF8EC"><label><input type="checkbox" name="required" <?= (int) $c['required'] ? 'checked' : ''; ?>> <strong>Required</strong>: added to every sale it concerns, without the employee choosing</label><input name="required_reason" class="form-control form-control-sm mt-1" placeholder="Why it is required (decision, regulation)" value="<?= sc_e($c['required_reason']); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Status</label><select name="status" class="form-select form-select-sm"><option <?= $c['status'] === 'Active' ? 'selected' : ''; ?>>Active</option><option <?= $c['status'] === 'Inactive' ? 'selected' : ''; ?>>Inactive</option></select></div>
    <div class="col-12"><button class="btn btn-primary btn-sm">Save</button></div>
</form></div></div>
<?php } else { ?><div class="small text-muted">Choose a charge to change it, or add one. On the sale, the employee sees each charge, ticks the ones that apply, and sees the total change before saving. The invoice lists every charge.</div><?php } ?></div>
</div>
<?php include '../../includes/footer.php'; ?>