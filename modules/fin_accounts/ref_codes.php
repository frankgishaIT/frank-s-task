<?php
/**
 * NEW FILE: modules/fin_accounts/ref_codes.php — REFERENCE CODES of the financial accounts (Task 8).
 * Each account has a short code used in the automatic references (EQUI in RCV-EQUI-20261203-091500-JHP-0001).
 * By default it comes from the account name; an Administrator (fin_accounts.manage) can set a clearer one.
 * Changing a code affects only references created afterwards: existing references never change.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/ref_gen.php';
fa_require($conn, 'view');
ref_ensure($conn);
$canManage = fac($conn, 'manage');
$accounts = fa_rows($conn, 'SELECT id, name, type, status FROM fa_accounts ORDER BY status, name');
$codes = []; foreach (fa_rows($conn, 'SELECT account_id, code FROM ref_account_codes') as $r) { $codes[(int) $r['account_id']] = $r['code']; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fa_csrf_ok()) { fa_go('ref_codes.php', 'error', 'The page had expired.'); }
    if (!$canManage) { fa_go('ref_codes.php', 'error', 'Only Administrators set reference codes.'); }
    $id = (int) ($_POST['id'] ?? 0); $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
    $acc = null; foreach ($accounts as $a) { if ((int) $a['id'] === $id) { $acc = $a; } }
    if (!$acc) { fa_go('ref_codes.php', 'error', 'Account not found.'); }
    if (!preg_match('/^[A-Z0-9]{2,6}$/', $code)) { fa_go('ref_codes.php', 'error', 'A code has 2 to 6 capital letters or digits, for example EQUI or BK.'); }
    foreach ($accounts as $a) { if ((int) $a['id'] !== $id && (($codes[(int) $a['id']] ?? ref_code_from_name((string) $a['name'])) === $code)) { fa_go('ref_codes.php', 'error', $code . ' is already the code of ' . $a['name'] . '.'); } }
    $now = date('Y-m-d H:i:s'); $u = fa_uid();
    mysqli_query($conn, 'DELETE FROM ref_account_codes WHERE account_id = ' . $id);
    $s = mysqli_prepare($conn, 'INSERT INTO ref_account_codes (account_id, code, set_by, set_at) VALUES (?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'isis', $id, $code, $u, $now); mysqli_stmt_execute($s);
    fa_audit($conn, 'account', $id, 'reference code', 'Reference code set to ' . $code . ' (was ' . ($codes[$id] ?? ref_code_from_name((string) $acc['name'])) . ')');
    fa_go('ref_codes.php', 'success', $acc['name'] . ': new references use ' . $code . '.');
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fa_tabs($conn, 'ref_codes.php', 'Reference codes');
?>
<div class="small text-muted mb-2">Every payment, receipt and transfer gets its reference automatically: <code>TYPE-ACCOUNT-DATE-TIME-INITIALS-NUMBER</code>, for example <code>RCV-EQUI-20261203-091500-JHP-0001</code>. The account part is the code below. Changing a code affects new references only.</div>
<div class="row g-3"><div class="col-lg-7"><div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm mb-0 fa-tbl" data-no-export>
<tr class="table-light"><th class="ps-3">Account</th><th>Code</th><th><?= $canManage ? 'Change' : ''; ?></th></tr>
<?php foreach ($accounts as $a) { $id = (int) $a['id']; $cur = $codes[$id] ?? ref_code_from_name((string) $a['name']); ?>
<tr><td class="ps-3"><?= fa_e($a['name']); ?> <span class="text-muted small"><?= fa_e($a['type']); ?><?= $a['status'] !== 'Active' ? ' · ' . fa_e($a['status']) : ''; ?></span></td>
    <td><code><?= fa_e($cur); ?></code> <span class="text-muted small"><?= isset($codes[$id]) ? 'set' : 'automatic'; ?></span></td>
    <td><?php if ($canManage) { ?><form method="POST" class="d-flex gap-1"><?= fa_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input name="code" maxlength="6" class="form-control form-control-sm" style="max-width:90px;text-transform:uppercase" value="<?= fa_e($cur); ?>"><button class="btn btn-outline-primary btn-sm py-0">Save</button></form><?php } ?></td></tr>
<?php } ?>
</table></div></div></div></div>
<div class="col-lg-5"><div class="card border-0 shadow-sm"><div class="card-body small"><div class="fw-semibold mb-1">Record types</div>
<?php foreach (REF_TYPES as $k => $l) { ?><div><code><?= $k; ?></code> <?= fa_e($l); ?></div><?php } ?>
<div class="text-muted mt-2">Without an account, the payment method is used: CASH, MOMO, BANK, CARD, or GEN. Automatic records carry SYS instead of initials.</div></div></div></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>