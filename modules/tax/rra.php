<?php
/**
 * NEW FILE: modules/tax/rra.php — RRA ELECTRONIC INVOICING (EIS / EBM) (Task 1.6). Part of Tax Intelligence.
 * Register   every sale to declare: invoice number, status (Pending, Accepted, Rejected, Failed, Cancelled), receipt details,
 *            what is missing; check, send, retry, buyer TIN, the exact request sent and RRA's answer.
 * Item codes RRA item code, classification code and units for each service / product (required by EBM).
 * Settings   mode (off / simulation / live VSDC), TIN, branch code, device serial, VSDC address, start date.
 * Log        every queue, check, send, answer and settings change.
 * View: tax.view. Send, codes and buyer TIN: tax.manage. Settings: Admins with tax.manage.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/rra_ebm.php';
tx_require($conn, 'view');
rra_ensure($conn);
$can = txc($conn, 'manage'); $isAdmin = current_user_role() === 'Admin';
$tab = in_array($_GET['tab'] ?? '', ['register', 'items', 'settings', 'log'], true) ? $_GET['tab'] : 'register';
$u = tx_uid();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = 'rra.php?tab=' . urlencode((string) ($_POST['tab'] ?? 'register'));
    if (!tx_csrf_ok()) { tx_go($back, 'error', 'The page had expired.'); }
    if (!$can) { tx_go($back, 'error', 'Only people allowed to manage taxes can do this.'); }
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'settings') {
        if (!$isAdmin) { tx_go($back, 'error', 'Only Admins change the RRA settings.'); }
        $g = fn ($k, $n = 200) => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n);
        $new = ['mode' => isset(RRA_MODES[$g('mode')]) ? $g('mode') : 'off', 'tin' => preg_replace('/\D/', '', $g('tin', 20)), 'bhf_id' => $g('bhf_id', 5), 'device_serial' => $g('device_serial', 60),
            'vsdc_url' => $g('vsdc_url', 300), 'company_name' => $g('company_name', 120), 'start_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $g('start_date', 10)) ? $g('start_date', 10) : '',
            'auto_send' => isset($_POST['auto_send']) ? '1' : '0', 'charge_item_code' => $g('charge_item_code', 40), 'charge_class_code' => $g('charge_class_code', 20),
            'default_qty_unit' => $g('default_qty_unit', 10) ?: 'U', 'default_pkg_unit' => $g('default_pkg_unit', 10) ?: 'NT', 'timeout' => (string) max(5, min(60, (int) $g('timeout', 3)))];
        if ($new['mode'] !== 'off' && !preg_match('/^\d{9}$/', $new['tin'])) { tx_go($back, 'error', 'Give RISE MOTIVE\'s TIN (9 digits) before switching the integration on.'); }
        if ($new['mode'] === 'vsdc') {
            if (!preg_match('#^https?://#', $new['vsdc_url']) || $new['device_serial'] === '') { tx_go($back, 'error', 'Live mode needs the VSDC address and the device serial number given by RRA.'); }
            if (($_POST['confirm_live'] ?? '') !== 'LIVE') { tx_go($back, 'error', 'Type LIVE to confirm: from then on, sales are declared to RRA.'); }
        }
        if ($new['mode'] !== 'off' && $new['start_date'] === '') { $new['start_date'] = date('Y-m-d'); }
        $ch = rra_save_settings($conn, $new, (int) $u);
        tx_go($back, 'success', $ch ? 'Settings saved (' . count($ch) . ' change(s), logged).' : 'Nothing changed.');
    }
    if ($act === 'codes') {
        $n = 0;
        foreach ((array) ($_POST['pid'] ?? []) as $pid => $c) {
            $pid = (int) $pid; $f = fn ($a) => mb_substr(trim((string) ($_POST[$a][$pid] ?? '')), 0, 40) ?: null;
            $ic = $f('code'); $cc = $f('cls'); $qu = $f('qty'); $pu = $f('pkg');
            $s = mysqli_prepare($conn, 'UPDATE products SET rra_item_code = ?, rra_class_code = ?, rra_qty_unit = ?, rra_pkg_unit = ? WHERE id = ? AND (COALESCE(rra_item_code, \'\') <> COALESCE(?, \'\') OR COALESCE(rra_class_code, \'\') <> COALESCE(?, \'\') OR COALESCE(rra_qty_unit, \'\') <> COALESCE(?, \'\') OR COALESCE(rra_pkg_unit, \'\') <> COALESCE(?, \'\'))');
            mysqli_stmt_bind_param($s, 'ssssissss', $ic, $cc, $qu, $pu, $pid, $ic, $cc, $qu, $pu); mysqli_stmt_execute($s);
            if (mysqli_stmt_affected_rows($s) > 0) { $n++; rra_log($conn, null, 'item_code', 'Product #' . $pid . ': item ' . ($ic ?? '—') . ', class ' . ($cc ?? '—') . ', units ' . ($qu ?? '—') . '/' . ($pu ?? '—'), null, $u); }
        }
        tx_go($back, 'success', $n . ' item(s) updated.');
    }
    $id = (int) ($_POST['id'] ?? 0);
    $inv = $id ? mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM rra_invoices WHERE id = ' . $id)) : null;
    if (in_array($act, ['send', 'tin', 'cancel'], true) && !$inv) { tx_go($back, 'error', 'Entry not found.'); }
    if ($act === 'tin') {
        if ($inv['status'] === 'Accepted') { tx_go($back . '&id=' . $id, 'error', 'This receipt is already accepted: the buyer TIN can no longer change.'); }
        $tin = preg_replace('/\D/', '', (string) ($_POST['buyer_tin'] ?? '')) ?: null;
        if ($tin && strlen($tin) !== 9) { tx_go($back . '&id=' . $id, 'error', 'A TIN has 9 digits.'); }
        $s = mysqli_prepare($conn, 'UPDATE rra_invoices SET buyer_tin = ?, last_error = NULL WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $tin, $id); mysqli_stmt_execute($s);
        rra_log($conn, $id, 'buyer_tin', 'Buyer TIN ' . ($tin ?? 'removed'), null, $u);
        tx_go($back . '&id=' . $id, 'success', 'Buyer TIN saved.');
    }
    if ($act === 'send') { [$ok, $msg] = rra_send($conn, $id, $u); tx_go($back . '&id=' . $id, $ok ? 'success' : 'error', $msg); }
    if ($act === 'cancel') {
        if ($inv['status'] === 'Accepted') { tx_go($back . '&id=' . $id, 'error', 'An accepted receipt is corrected with a refund (credit note): cancel the sale, and the refund is queued.'); }
        $why = mb_substr(trim((string) ($_POST['why'] ?? '')), 0, 300);
        if (mb_strlen($why) < 5) { tx_go($back . '&id=' . $id, 'error', 'Say why this sale is not declared.'); }
        $s = mysqli_prepare($conn, "UPDATE rra_invoices SET status = 'Cancelled', last_error = ? WHERE id = ?"); $e = 'Not declared: ' . $why; mysqli_stmt_bind_param($s, 'si', $e, $id); mysqli_stmt_execute($s);
        rra_log($conn, $id, 'cancelled', $why, null, $u);
        tx_go($back, 'success', 'Entry cancelled (logged).');
    }
    if ($act === 'sweep') { $r = rra_sweep($conn, true, 50); tx_go($back, 'success', $r['queued'] . ' sale(s) queued, ' . $r['sent'] . ' accepted.'); }
    tx_go($back, 'error', 'Unknown action.');
}
$set = rra_settings($conn);
if ($set['mode'] !== 'off') { rra_sweep($conn); }
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
tx_tabs($conn, 'rra.php', 'RRA electronic invoicing (EBM)');
$modeColor = ['off' => '#6B7280', 'simulation' => '#B54708', 'vsdc' => '#0A7A4B'][$set['mode']];
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-2 small">
    <span class="tx-pill" style="background:<?= $modeColor; ?>1A;color:<?= $modeColor; ?>"><?= rra_e(RRA_MODES[$set['mode']]); ?></span>
    <?php if ($set['mode'] !== 'off') { ?><span class="text-muted">Sales from <?= tx_d($set['start_date']); ?> · TIN <?= rra_e($set['tin']); ?> · branch <?= rra_e($set['bhf_id']); ?></span><?php } ?>
    <span class="ms-auto d-flex gap-1"><?php foreach (['register' => 'Register', 'items' => 'Item codes', 'settings' => 'Settings', 'log' => 'Log'] as $k => $l) { ?><a href="?tab=<?= $k; ?>" class="btn btn-sm py-0 <?= $tab === $k ? 'btn-primary' : 'btn-outline-secondary'; ?>"><?= $l; ?></a><?php } ?></span>
</div>
<?php if ($set['mode'] === 'off') { ?><div class="alert alert-light border small py-2">The integration is <strong>off</strong>: no sale is sent to RRA. It is ready for the RRA-certified EBM (VSDC): once RRA gives the TIN registration, the branch code, the device serial and the VSDC address, set them in <a href="?tab=settings">Settings</a>, test in <strong>Simulation</strong>, then switch to Live.</div><?php } ?>
<?php if ($set['mode'] === 'simulation') { ?><div class="alert alert-warning small py-2">Simulation: invoices are built, checked and "accepted" with TEST receipts. Nothing is sent to RRA and these are not fiscal receipts.</div><?php } ?>

<?php if ($tab === 'register') {
    $st = in_array($_GET['status'] ?? '', RRA_STATUSES, true) ? $_GET['status'] : '';
    $counts = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT status, COUNT(*) n, SUM(total) t, SUM(tax) x FROM rra_invoices GROUP BY status'), MYSQLI_ASSOC) as $c) { $counts[$c['status']] = $c; }
    $where = $st ? "WHERE r.status = '" . mysqli_real_escape_string($conn, $st) . "'" : '';
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, s.sale_date, s.total_amount, s.status AS sale_status, c.name AS customer FROM rra_invoices r LEFT JOIN sales s ON s.id = r.sale_id LEFT JOIN customers c ON c.id = s.customer_id $where ORDER BY r.invoice_no DESC LIMIT 200"), MYSQLI_ASSOC);
    $sel = (int) ($_GET['id'] ?? 0); $cur = null; if ($sel) { $cur = mysqli_fetch_assoc(mysqli_query($conn, "SELECT r.*, s.sale_date, s.status AS sale_status FROM rra_invoices r LEFT JOIN sales s ON s.id = r.sale_id WHERE r.id = $sel")); }
?>
<div class="row g-2 mb-2">
<?php foreach (['Pending', 'Failed', 'Rejected', 'Accepted', 'Cancelled'] as $k) { $c = $counts[$k] ?? ['n' => 0, 't' => 0, 'x' => 0]; ?>
    <div class="col-6 col-md"><a href="?tab=register&status=<?= $k; ?>" class="text-decoration-none"><div class="card border-0 shadow-sm"><div class="card-body p-2 tx-k"><div class="lbl"><?= $k; ?></div><div class="val"><?= (int) $c['n']; ?></div><div class="sub">RWF <?= tx_m($c['t']); ?> · tax <?= tx_m($c['x']); ?></div></div></div></a></div>
<?php } ?>
</div>
<div class="row g-3">
<div class="<?= $cur ? 'col-lg-7' : 'col-12'; ?>"><div class="card border-0 shadow-sm"><div class="card-body p-0">
    <div class="d-flex align-items-center gap-2 p-2"><span class="small text-muted"><?= $st ? rra_e($st) . ' only · <a href="?tab=register">all</a>' : 'Latest 200'; ?></span>
    <?php if ($can && $set['mode'] !== 'off') { ?><form method="POST" class="ms-auto"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="sweep"><button class="btn btn-outline-primary btn-sm py-0">Queue new sales and send now</button></form><?php } ?></div>
    <table class="table table-sm tx-tbl mb-0"><tr class="table-light"><th class="ps-2">Invoice</th><th>Sale</th><th>Customer</th><th class="text-end">Total</th><th class="text-end">Tax</th><th>Status</th><th>RRA receipt</th></tr>
    <?php foreach ($rows as $r) { ?><tr class="<?= $sel === (int) $r['id'] ? 'table-active' : ''; ?>"><td class="ps-2"><a href="?tab=register&id=<?= (int) $r['id']; ?><?= $st ? '&status=' . urlencode($st) : ''; ?>"><?= $r['receipt_type'] === 'R' ? 'CN ' : ''; ?><?= (int) $r['invoice_no']; ?></a></td>
        <td><a href="../sales/invoice.php?id=<?= (int) $r['sale_id']; ?>" target="_blank">#<?= (int) $r['sale_id']; ?></a> <span class="text-muted"><?= tx_d($r['sale_date']); ?></span></td><td><?= rra_e($r['customer'] ?? '—'); ?></td>
        <td class="text-end"><?= tx_m($r['total'] ?: $r['total_amount']); ?></td><td class="text-end"><?= tx_m($r['tax']); ?></td>
        <td><?= rra_pill($r['status']); ?><?= $r['mode'] === 'simulation' && $r['status'] === 'Accepted' ? ' <span class="text-muted" style="font-size:11px">test</span>' : ''; ?><?php if ($r['last_error'] && $r['status'] !== 'Accepted') { ?><div class="text-danger" style="font-size:11px;max-width:260px"><?= rra_e(mb_strimwidth($r['last_error'], 0, 110, '…')); ?></div><?php } ?></td>
        <td><?= rra_e($r['rcpt_no'] ?? '—'); ?></td></tr><?php } ?>
    <?php if (!$rows) { ?><tr><td colspan="7" class="text-center text-muted py-3">Nothing to declare yet.</td></tr><?php } ?>
    </table></div></div></div>
<?php if ($cur) { $pl = $cur['payload'] ? json_decode($cur['payload'], true) : null; ?>
<div class="col-lg-5"><div class="card border-0 shadow-sm"><div class="card-body small">
    <h6 class="mb-1"><?= $cur['receipt_type'] === 'R' ? 'Credit note' : 'Invoice'; ?> <?= (int) $cur['invoice_no']; ?> · sale #<?= (int) $cur['sale_id']; ?> <?= rra_pill($cur['status']); ?></h6>
    <div class="text-muted mb-2">Sale <?= rra_e($cur['sale_status']); ?> · attempts <?= (int) $cur['attempts']; ?><?= $cur['sent_at'] ? ' · last sent ' . rra_e($cur['sent_at']) : ''; ?><?= $cur['next_try_at'] ? ' · next try ' . rra_e($cur['next_try_at']) : ''; ?></div>
    <?php if ($cur['last_error']) { ?><div class="alert alert-<?= $cur['status'] === 'Cancelled' ? 'light' : 'danger'; ?> py-1 px-2 mb-2"><?= rra_e($cur['last_error']); ?></div><?php } ?>
    <?php if ($cur['status'] === 'Accepted') { ?><table class="table table-sm mb-2" data-no-export><?php foreach (['Receipt number' => $cur['rcpt_no'] . ' / ' . $cur['tot_rcpt_no'], 'SDC ID' => $cur['sdc_id'], 'MRC' => $cur['mrc_no'], 'Receipt signature' => $cur['rcpt_sign'], 'Internal data' => $cur['intrl_data'], 'RRA date' => $cur['rcpt_date']] as $k => $v) { ?><tr><td class="text-muted"><?= $k; ?></td><td style="word-break:break-all"><?= rra_e($v); ?></td></tr><?php } ?></table><?php } ?>
    <?php if ($pl) { ?><table class="table table-sm mb-2" data-no-export><tr class="text-muted"><td>Tax type</td><td class="text-end">Taxable</td><td class="text-end">Tax</td></tr><?php foreach (RRA_TAX_TYPES as $k => [$lbl]) { if ((float) $pl['taxblAmt' . $k] == 0.0) { continue; } ?><tr><td><?= $k; ?> · <?= rra_e($lbl); ?></td><td class="text-end"><?= number_format((float) $pl['taxblAmt' . $k], 2); ?></td><td class="text-end"><?= number_format((float) $pl['taxAmt' . $k], 2); ?></td></tr><?php } ?><tr><td><strong>Total</strong> (<?= (int) $pl['totItemCnt']; ?> line(s))</td><td class="text-end"><strong><?= number_format((float) $pl['totAmt'], 2); ?></strong></td><td class="text-end"><strong><?= number_format((float) $pl['totTaxAmt'], 2); ?></strong></td></tr></table><?php } ?>
    <?php if ($can && !in_array($cur['status'], ['Accepted', 'Cancelled'], true)) { ?>
    <form method="POST" class="d-flex gap-1 mb-2"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="tin"><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input name="buyer_tin" class="form-control form-control-sm" placeholder="Buyer TIN (optional, 9 digits)" value="<?= rra_e($cur['buyer_tin']); ?>"><button class="btn btn-outline-secondary btn-sm">Save</button></form>
    <div class="d-flex gap-1 flex-wrap mb-2">
        <?php if ($set['mode'] !== 'off') { ?><form method="POST"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="send"><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><button class="btn btn-primary btn-sm"><?= $cur['attempts'] ? 'Send again' : 'Check and send'; ?></button></form><?php } ?>
        <form method="POST" class="d-flex gap-1" onsubmit="return confirm('This sale will not be declared to RRA. Continue?')"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input name="why" class="form-control form-control-sm" placeholder="Why not declared" style="width:150px"><button class="btn btn-outline-danger btn-sm">Do not declare</button></form>
    </div><?php } ?>
    <?php if ($cur['payload']) { ?><details><summary class="text-muted">Request sent / prepared</summary><pre class="small bg-light p-2 mb-1" style="max-height:260px;overflow:auto"><?= rra_e(json_encode(json_decode($cur['payload']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); ?></pre></details><?php } ?>
    <?php if ($cur['response']) { ?><details><summary class="text-muted">Answer</summary><pre class="small bg-light p-2" style="max-height:200px;overflow:auto"><?= rra_e(json_encode(json_decode($cur['response']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); ?></pre></details><?php } ?>
</div></div></div>
<?php } ?>
</div>

<?php } elseif ($tab === 'items') {
    $q = trim((string) ($_GET['q'] ?? '')); $miss = isset($_GET['missing']);
    $sql = 'SELECT id, product_name, item_type, unit, rra_item_code, rra_class_code, rra_qty_unit, rra_pkg_unit FROM products WHERE is_active = 1';
    if ($q !== '') { $sql .= " AND product_name LIKE '%" . mysqli_real_escape_string($conn, $q) . "%'"; }
    if ($miss) { $sql .= " AND (rra_item_code IS NULL OR rra_item_code = '' OR rra_class_code IS NULL OR rra_class_code = '')"; }
    $items = mysqli_fetch_all(mysqli_query($conn, $sql . ' ORDER BY item_type DESC, product_name LIMIT 300'), MYSQLI_ASSOC);
    $missing = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM products WHERE is_active = 1 AND (rra_item_code IS NULL OR rra_item_code = '' OR rra_class_code IS NULL OR rra_class_code = '')"))[0];
?>
<div class="small text-muted mb-2">RRA EBM needs, for each service and product, the item code registered with RRA, its classification code (from RRA's list), and the quantity and packaging unit codes. <strong><?= $missing; ?></strong> active item(s) still miss a code.</div>
<form class="d-flex gap-1 mb-2"><input type="hidden" name="tab" value="items"><input name="q" value="<?= rra_e($q); ?>" class="form-control form-control-sm" style="max-width:220px" placeholder="Search"><label class="small d-flex align-items-center gap-1"><input type="checkbox" name="missing" <?= $miss ? 'checked' : ''; ?>> missing only</label><button class="btn btn-outline-secondary btn-sm">Filter</button></form>
<form method="POST"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="codes"><input type="hidden" name="tab" value="items">
<div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table table-sm tx-tbl mb-0"><tr class="table-light"><th class="ps-2">Service / product</th><th>RRA item code</th><th>Classification code</th><th>Qty unit</th><th>Pkg unit</th></tr>
<?php foreach ($items as $p) { $id = (int) $p['id']; ?><tr><td class="ps-2"><?= rra_e($p['product_name']); ?> <span class="text-muted">(<?= rra_e($p['item_type']); ?><?= $p['unit'] ? ', ' . rra_e($p['unit']) : ''; ?>)</span><input type="hidden" name="pid[<?= $id; ?>]" value="1"></td>
<?php foreach (['code' => 'rra_item_code', 'cls' => 'rra_class_code', 'qty' => 'rra_qty_unit', 'pkg' => 'rra_pkg_unit'] as $f => $col) { ?><td><input name="<?= $f; ?>[<?= $id; ?>]" value="<?= rra_e($p[$col]); ?>" class="form-control form-control-sm py-0" style="min-width:<?= in_array($f, ['qty', 'pkg'], true) ? '60' : '120'; ?>px" <?= $can ? '' : 'disabled'; ?> placeholder="<?= $f === 'qty' ? rra_e($set['default_qty_unit']) : ($f === 'pkg' ? rra_e($set['default_pkg_unit']) : ''); ?>"></td><?php } ?></tr><?php } ?>
<?php if (!$items) { ?><tr><td colspan="5" class="text-center text-muted py-3">No item.</td></tr><?php } ?>
</table></div></div><?php if ($can) { ?><button class="btn btn-primary btn-sm mt-2">Save codes</button><?php } ?></form>

<?php } elseif ($tab === 'settings') { $dis = $isAdmin && $can ? '' : 'disabled'; ?>
<div class="card border-0 shadow-sm" style="max-width:820px"><div class="card-body">
<form method="POST" class="row g-2 small"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="settings"><input type="hidden" name="tab" value="settings">
    <div class="col-md-6"><label class="form-label mb-0">Mode</label><select name="mode" class="form-select form-select-sm" <?= $dis; ?>><?php foreach (RRA_MODES as $k => $l) { ?><option value="<?= $k; ?>" <?= $set['mode'] === $k ? 'selected' : ''; ?>><?= rra_e($l); ?></option><?php } ?></select></div>
    <div class="col-md-6"><label class="form-label mb-0">Declare sales from</label><input type="date" name="start_date" value="<?= rra_e($set['start_date']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-md-4"><label class="form-label mb-0">RISE MOTIVE TIN</label><input name="tin" value="<?= rra_e($set['tin']); ?>" class="form-control form-control-sm" maxlength="9" <?= $dis; ?>></div>
    <div class="col-md-2"><label class="form-label mb-0">Branch code</label><input name="bhf_id" value="<?= rra_e($set['bhf_id']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-md-6"><label class="form-label mb-0">Trade name on receipts</label><input name="company_name" value="<?= rra_e($set['company_name']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-md-4"><label class="form-label mb-0">Device serial number (from RRA)</label><input name="device_serial" value="<?= rra_e($set['device_serial']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-md-6"><label class="form-label mb-0">VSDC address</label><input name="vsdc_url" value="<?= rra_e($set['vsdc_url']); ?>" class="form-control form-control-sm" placeholder="https://…" <?= $dis; ?>></div>
    <div class="col-md-2"><label class="form-label mb-0">Timeout (s)</label><input name="timeout" value="<?= rra_e($set['timeout']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-md-3"><label class="form-label mb-0">Item code for charges</label><input name="charge_item_code" value="<?= rra_e($set['charge_item_code']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-md-3"><label class="form-label mb-0">Its classification code</label><input name="charge_class_code" value="<?= rra_e($set['charge_class_code']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-md-3"><label class="form-label mb-0">Default qty unit</label><input name="default_qty_unit" value="<?= rra_e($set['default_qty_unit']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-md-3"><label class="form-label mb-0">Default pkg unit</label><input name="default_pkg_unit" value="<?= rra_e($set['default_pkg_unit']); ?>" class="form-control form-control-sm" <?= $dis; ?>></div>
    <div class="col-12"><label><input type="checkbox" name="auto_send" <?= $set['auto_send'] === '1' ? 'checked' : ''; ?> <?= $dis; ?>> Send automatically (new sales are queued and sent every few minutes; failed sends are retried)</label></div>
    <div class="col-md-6"><label class="form-label mb-0">To switch to Live, type LIVE</label><input name="confirm_live" class="form-control form-control-sm" autocomplete="off" <?= $dis; ?>></div>
    <?php if (!$dis) { ?><div class="col-12"><button class="btn btn-primary btn-sm">Save settings</button></div><?php } else { ?><div class="col-12 text-muted">Only Admins with tax management can change these settings.</div><?php } ?>
</form>
<div class="tx-note mt-3">Before Live: RRA must have approved the integration (EBM certification) and given the device serial and VSDC address. The field names follow RRA's VSDC interface; they are confirmed against the specification RRA provides and tested in Simulation and in RRA's test environment first. VAT on sales comes from <a href="taxes.php">Taxes &amp; status</a> and the approved <a href="rules.php">rules</a>: tax type B (18%) when VAT is charged, C zero-rated, A exempt, D when RISE MOTIVE does not charge VAT.</div>
</div></div>

<?php } else { $logs = mysqli_fetch_all(mysqli_query($conn, 'SELECT l.*, u.names, r.invoice_no FROM rra_log l LEFT JOIN users u ON u.id = l.user_id LEFT JOIN rra_invoices r ON r.id = l.invoice_id ORDER BY l.id DESC LIMIT 300'), MYSQLI_ASSOC); ?>
<div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table table-sm tx-tbl mb-0"><tr class="table-light"><th class="ps-2">When</th><th>Invoice</th><th>Action</th><th>Details</th><th>By</th></tr>
<?php foreach ($logs as $l) { ?><tr><td class="ps-2 text-nowrap"><?= rra_e($l['created_at']); ?></td><td><?= $l['invoice_id'] ? '<a href="?tab=register&id=' . (int) $l['invoice_id'] . '">' . (int) $l['invoice_no'] . '</a>' : '—'; ?></td><td><?= rra_e($l['action']); ?><?= $l['http_code'] ? ' <span class="text-muted">HTTP ' . (int) $l['http_code'] . '</span>' : ''; ?></td><td style="max-width:520px"><?= rra_e($l['details']); ?></td><td><?= rra_e($l['names'] ?? 'System'); ?></td></tr><?php } ?>
<?php if (!$logs) { ?><tr><td colspan="5" class="text-center text-muted py-3">Nothing yet.</td></tr><?php } ?>
</table></div></div>
<?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>