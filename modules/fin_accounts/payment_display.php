<?php
/**
 * NEW FILE: modules/fin_accounts/payment_display.php — INVOICE & SMS PAYMENT DETAILS (spec 23, Task 3).
 * Administrators (fin_accounts.manage) choose which payment methods customers see on invoices, proformas and
 * receipts, and which are used in SMS ({momo_code}, {bank_account}, {payment_details}). A line can be linked to a
 * Financial Account so its number and bank follow that account. Every change is kept in the history.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/payment_display.php';
fa_require($conn, 'view');
$canManage = fac($conn, 'manage');
pd_ensure($conn);
$me = (int) current_user_id();
$accounts = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, name, type, provider, identifier, status FROM fa_accounts ORDER BY status, name"), MYSQLI_ASSOC) as $a) { $accounts[(int) $a['id']] = $a; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fa_csrf_ok()) { fa_go('payment_display.php', 'error', 'The page had expired. Please try again.'); }
    if (!$canManage) { fa_go('payment_display.php', 'error', 'Only Administrators change the payment details shown to customers.'); }
    $do = (string) ($_POST['do'] ?? ''); $id = (int) ($_POST['id'] ?? 0); $now = date('Y-m-d H:i:s');
    $cur = $id ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM fa_payment_display WHERE id = $id")) : null;
    if ($do === 'delete' && $cur) {
        mysqli_query($conn, "DELETE FROM fa_payment_display WHERE id = $id");
        pd_log($conn, $me, 'removed', pd_describe($cur), null);
        fa_go('payment_display.php', 'success', 'Payment line removed. New invoices and SMS no longer show it.');
    }
    if ($do === 'save') {
        $t = function ($k, $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
        $kind = isset(PD_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'bank';
        $acc = (int) ($_POST['account_id'] ?? 0); $acc = isset($accounts[$acc]) ? $acc : null;
        $row = ['kind' => $kind, 'account_id' => $acc, 'method' => $t('method', 100), 'detail_label' => $t('detail_label', 40), 'detail_value' => $t('detail_value', 80), 'holder' => $t('holder', 120),
                'sort' => (int) ($_POST['sort'] ?? 0), 'on_invoice' => !empty($_POST['on_invoice']) ? 1 : 0, 'on_sms' => !empty($_POST['on_sms']) ? 1 : 0, 'is_active' => !empty($_POST['is_active']) ? 1 : 0];
        if (!$acc && $row['detail_value'] === '') { fa_go('payment_display.php' . ($id ? '?edit=' . $id : '?new=1'), 'error', 'Give the account number / MoMo code, or link the line to a financial account.'); }
        if (!$acc && $row['method'] === '') { fa_go('payment_display.php' . ($id ? '?edit=' . $id : '?new=1'), 'error', 'Give the title shown to customers (e.g. Bank Transfer – EQUITY BANK).'); }
        if ($acc && $accounts[$acc]['status'] !== 'Active') { fa_go('payment_display.php' . ($id ? '?edit=' . $id : '?new=1'), 'error', 'This financial account is inactive: choose an active one.'); }
        if ($cur) {
            $s = mysqli_prepare($conn, 'UPDATE fa_payment_display SET kind = ?, account_id = ?, method = ?, detail_label = ?, detail_value = ?, holder = ?, sort = ?, on_invoice = ?, on_sms = ?, is_active = ?, updated_by = ?, updated_at = ? WHERE id = ?');
            mysqli_stmt_bind_param($s, 'sissssiiiiisi', $row['kind'], $row['account_id'], $row['method'], $row['detail_label'], $row['detail_value'], $row['holder'], $row['sort'], $row['on_invoice'], $row['on_sms'], $row['is_active'], $me, $now, $id);
            mysqli_stmt_execute($s);
            pd_log($conn, $me, 'changed', pd_describe($cur), pd_describe($row));
        } else {
            $s = mysqli_prepare($conn, 'INSERT INTO fa_payment_display (kind, account_id, method, detail_label, detail_value, holder, sort, on_invoice, on_sms, is_active, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'sissssiiiiis', $row['kind'], $row['account_id'], $row['method'], $row['detail_label'], $row['detail_value'], $row['holder'], $row['sort'], $row['on_invoice'], $row['on_sms'], $row['is_active'], $me, $now);
            mysqli_stmt_execute($s);
            pd_log($conn, $me, 'added', null, pd_describe($row));
        }
        try { fa_audit($conn, 'payment_display', $id ?: (int) mysqli_insert_id($conn), $cur ? 'changed' : 'added', pd_describe($row)); } catch (Throwable $e) { }
        fa_go('payment_display.php', 'success', 'Saved. New invoices, proformas and SMS use these details now.');
    }
    fa_go('payment_display.php', 'error', 'Unknown action.');
}
$all = pd_lines($conn, 'all');
$raw = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM fa_payment_display ORDER BY sort, id'), MYSQLI_ASSOC);
$editId = (int) ($_GET['edit'] ?? 0); $E = null;
foreach ($raw as $r) { if ((int) $r['id'] === $editId) { $E = $r; } }
if (!empty($_GET['new'])) { $E = ['id' => 0, 'kind' => 'bank', 'account_id' => null, 'method' => '', 'detail_label' => '', 'detail_value' => '', 'holder' => 'RISE MOTIVE Ltd', 'sort' => count($raw) + 1, 'on_invoice' => 1, 'on_sms' => 1, 'is_active' => 1]; }
$log = mysqli_fetch_all(mysqli_query($conn, 'SELECT l.*, u.names who FROM fa_payment_display_log l LEFT JOIN users u ON u.id = l.user_id ORDER BY l.id DESC LIMIT 30'), MYSQLI_ASSOC);
$smsVars = pd_sms_vars($conn);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fa_tabs($conn, 'payment_display.php', 'Invoice & SMS payment details', $canManage ? '<a href="?new=1" class="btn btn-primary btn-sm">+ Add payment method</a>' : '');
?>
<div class="small text-muted mb-2">Choose the bank accounts and MoMo codes customers see. Changes apply at once to every new invoice, proforma and receipt, and to SMS that use <code>{momo_code}</code>, <code>{bank_account}</code> or <code>{payment_details}</code>. A line linked to a financial account takes its number and bank from that account.</div>
<div class="row g-3">
<div class="col-lg-7">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm fa-tbl mb-0 align-middle">
        <thead><tr><th class="ps-3">Order</th><th>Shown as</th><th>Detail</th><th>Linked account</th><th class="text-center">Invoice</th><th class="text-center">SMS</th><th></th></tr></thead><tbody>
        <?php $shown = []; foreach ($all as $r) { $shown[(int) $r['id']] = $r; }
        foreach ($raw as $r) { $v = $shown[(int) $r['id']] ?? null; $acc = $r['account_id'] ? ($accounts[(int) $r['account_id']] ?? null) : null; ?>
        <tr class="<?= $r['is_active'] ? '' : 'text-muted'; ?>">
            <td class="ps-3"><?= (int) $r['sort']; ?></td>
            <td><div class="fw-semibold"><?= fa_e($v['show_method'] ?? ($r['method'] ?: '—')); ?></div><div class="small text-muted"><?= fa_e(PD_KINDS[$r['kind']] ?? $r['kind']); ?><?= $r['is_active'] ? '' : ' · hidden'; ?></div></td>
            <td class="text-nowrap"><?= fa_e(($v['show_label'] ?? $r['detail_label']) . ': ' . ($v['show_value'] ?? $r['detail_value'])); ?><?= $r['holder'] ? '<div class="small text-muted">' . fa_e($r['holder']) . '</div>' : ''; ?></td>
            <td><?= $acc ? fa_e($acc['name']) . ($acc['status'] !== 'Active' ? ' <span class="badge bg-secondary">inactive — not shown</span>' : '') : '<span class="text-muted">—</span>'; ?></td>
            <td class="text-center"><?= $r['on_invoice'] ? '✓' : '—'; ?></td><td class="text-center"><?= $r['on_sms'] ? '✓' : '—'; ?></td>
            <td class="text-end text-nowrap pe-3"><?php if ($canManage) { ?><a href="?edit=<?= (int) $r['id']; ?>" class="btn btn-outline-primary btn-sm py-0">Edit</a>
                <form method="post" class="d-inline" onsubmit="return confirm('Remove this payment method from invoices and SMS?');"><?= fa_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><button name="do" value="delete" class="btn btn-outline-danger btn-sm py-0">Remove</button></form><?php } ?></td>
        </tr>
        <?php } if (!$raw) { ?><tr><td colspan="7" class="text-center text-muted py-4">No payment method: invoices will ask the customer to contact RISE MOTIVE.</td></tr><?php } ?>
        </tbody></table></div></div></div>
    <?php if ($E && $canManage) { ?>
    <form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body small"><?= fa_csrf_field(); ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int) $E['id']; ?>">
        <h6 class="mb-2"><?= $E['id'] ? 'Edit payment method' : 'New payment method'; ?></h6>
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label mb-0">Type</label><select name="kind" id="pdKind" class="form-select form-select-sm"><?php foreach (PD_KINDS as $k => $l) { ?><option value="<?= $k; ?>" <?= $E['kind'] === $k ? 'selected' : ''; ?>><?= fa_e($l); ?></option><?php } ?></select></div>
            <div class="col-md-8"><label class="form-label mb-0">Linked financial account (optional)</label><select name="account_id" id="pdAcc" class="form-select form-select-sm"><option value="">Not linked — type the details below</option>
                <?php foreach ($accounts as $i => $a) { ?><option value="<?= $i; ?>" data-type="<?= fa_e($a['type']); ?>" <?= (int) $E['account_id'] === $i ? 'selected' : ''; ?> <?= $a['status'] !== 'Active' ? 'disabled' : ''; ?>><?= fa_e($a['name'] . ' (' . $a['type'] . ($a['provider'] ? ', ' . $a['provider'] : '') . ')' . ($a['status'] !== 'Active' ? ' — inactive' : '')); ?></option><?php } ?></select>
                <div class="form-text">When linked, the account number and the bank come from the account (leave the title and number empty to use them).</div></div>
            <div class="col-md-6"><label class="form-label mb-0">Title shown to customers</label><input name="method" class="form-control form-control-sm" maxlength="100" value="<?= fa_e($E['method']); ?>" placeholder="Bank Transfer – EQUITY BANK"></div>
            <div class="col-6 col-md-3"><label class="form-label mb-0">Detail label</label><input name="detail_label" class="form-control form-control-sm" maxlength="40" value="<?= fa_e($E['detail_label']); ?>" placeholder="Account No / MoMo Code"></div>
            <div class="col-6 col-md-3"><label class="form-label mb-0">Number / code</label><input name="detail_value" class="form-control form-control-sm" maxlength="80" value="<?= fa_e($E['detail_value']); ?>" placeholder="from the account"></div>
            <div class="col-md-6"><label class="form-label mb-0">Account names (optional)</label><input name="holder" class="form-control form-control-sm" maxlength="120" value="<?= fa_e($E['holder']); ?>" placeholder="RISE MOTIVE Ltd"></div>
            <div class="col-6 col-md-2"><label class="form-label mb-0">Order</label><input type="number" name="sort" class="form-control form-control-sm" value="<?= (int) $E['sort']; ?>"></div>
            <div class="col-12 d-flex flex-wrap gap-3 mt-1">
                <label><input type="checkbox" name="on_invoice" value="1" <?= $E['on_invoice'] ? 'checked' : ''; ?>> Show on invoices, proformas and receipts</label>
                <label><input type="checkbox" name="on_sms" value="1" <?= $E['on_sms'] ? 'checked' : ''; ?>> Use in SMS</label>
                <label><input type="checkbox" name="is_active" value="1" <?= $E['is_active'] ? 'checked' : ''; ?>> Active</label></div>
        </div>
        <div class="mt-2 d-flex gap-1"><button class="btn btn-primary btn-sm">Save</button><a href="payment_display.php" class="btn btn-outline-secondary btn-sm">Cancel</a></div>
    </div></form>
    <?php } ?>
</div>
<div class="col-lg-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">Preview — invoice</h6>
        <style>.pd-prev .pm-option{font-weight:700;margin:6px 0 2px}.pd-prev .pm-detail{margin-left:10px}</style>
        <div class="pd-prev border rounded p-2"><div class="fw-bold" style="font-size:11px">ACCEPTED PAYMENT METHODS</div><?= pd_invoice_html($conn); ?></div>
        <h6 class="mt-3 mb-1">Preview — SMS placeholders</h6>
        <table class="table table-sm mb-0"><tr><td><code>{momo_code}</code></td><td><?= fa_e($smsVars['momo_code'] ?: '— (no MoMo line in SMS)'); ?></td></tr>
            <tr><td><code>{bank_account}</code></td><td><?= fa_e($smsVars['bank_account'] ?: '—'); ?></td></tr><tr><td><code>{payment_details}</code></td><td><?= fa_e($smsVars['payment_details'] ?: '—'); ?></td></tr></table>
        <div class="text-muted mt-1">The SMS wording is edited in Communication &gt; SMS Management.</div>
    </div></div>
    <div class="card border-0 shadow-sm"><div class="card-body small"><h6 class="mb-1">History</h6>
        <?php foreach ($log as $l) { ?><div class="border-bottom py-1"><b><?= fa_e(ucfirst($l['action'])); ?></b> · <?= date('d M Y H:i', strtotime($l['at'])); ?> · <?= fa_e($l['who'] ?: '—'); ?>
            <?= $l['before_text'] ? '<div class="text-muted">Before: ' . fa_e($l['before_text']) . '</div>' : ''; ?><?= $l['after_text'] ? '<div>After: ' . fa_e($l['after_text']) . '</div>' : ''; ?></div><?php } ?>
        <?php if (!$log) { ?><div class="text-muted">No change yet. The details shown are the ones used until now.</div><?php } ?>
    </div></div>
</div>
</div>
<script>
(function () { var k = document.getElementById('pdKind'), a = document.getElementById('pdAcc'); if (!k || !a) { return; }
    a.addEventListener('change', function () { var o = a.options[a.selectedIndex], t = o.getAttribute('data-type'); if (t === 'Mobile Money') { k.value = 'momo'; } else if (t === 'Bank') { k.value = 'bank'; } });
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>