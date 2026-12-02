<?php
/**
 * NEW FILE: modules/sales/proformas.php — PROFORMA INVOICES: list and follow-up (?id= one proforma with its history).
 * Proformas are quotations kept apart from sales: they never touch cash, receivables, income, stock or funds.
 * Actions: re-send the proforma SMS, cancel (customer declined; reason required), convert into a credit or paid
 * invoice (authorized users: sales.proforma_convert) — conversion opens New Sale filled with the proforma.
 */
require '../../config/db.php';
require_role(['Admin', 'Manager', 'Employee']);
require_once __DIR__ . '/../../includes/proforma_helpers.php';
require_once __DIR__ . '/../../includes/branch_helpers.php';
if (!access_can('sales.view', $conn) && !access_can('sales.create', $conn)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
pf_ensure($conn);
$uid = (int) current_user_id();
$role = current_user_role();
$canConvert = access_can('sales.proforma_convert', $conn);
$canCreate = access_can('sales.create', $conn);
if (empty($_SESSION['pf_csrf'])) { $_SESSION['pf_csrf'] = bin2hex(random_bytes(16)); }
$go = function (string $url, string $t, string $m) { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $t . '=' . urlencode($m)); exit; };

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    $back = 'proformas.php?id=' . $id;
    if (!hash_equals($_SESSION['pf_csrf'], (string) ($_POST['csrf'] ?? ''))) { $go($back, 'error', 'The page had expired. Please try again.'); }
    $p = pf_get($conn, $id);
    if (!$p) { $go('proformas.php', 'error', 'Proforma not found.'); }
    if ($role === 'Employee' && (int) $p['created_by'] !== $uid && !$canConvert) { $go('proformas.php', 'error', 'You can only follow up your own proformas.'); }
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'sms') {
        if (!$canCreate || !in_array($p['status'], ['Open', 'Expired'], true)) { $go($back, 'error', 'Not possible now.'); }
        $ok = pf_sms($conn, $id, $uid);
        $go($back, $ok ? 'success' : 'error', $ok ? 'Proforma SMS sent.' : 'The SMS was not sent (no phone number, switched off or failed).');
    }
    if ($act === 'cancel') {
        $reason = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 500);
        if (!$canCreate || !in_array($p['status'], ['Open', 'Expired'], true)) { $go($back, 'error', 'Not possible now.'); }
        if (mb_strlen($reason) < 5) { $go($back, 'error', 'Give the reason (customer declined, prices changed…).'); }
        $now = date('Y-m-d H:i:s');
        $s = mysqli_prepare($conn, "UPDATE proformas SET status = 'Cancelled', cancelled_by = ?, cancelled_at = ?, cancel_reason = ? WHERE id = ? AND status IN ('Open', 'Expired')");
        mysqli_stmt_bind_param($s, 'issi', $uid, $now, $reason, $id);
        mysqli_stmt_execute($s);
        pf_event($conn, $id, 'cancelled', 'Proforma cancelled: ' . $reason . ' (it never created any financial entry, so there is nothing to reverse).', $uid);
        $go($back, 'success', 'Proforma cancelled. No invoice was ever created, so no financial record changes.');
    }
    $go($back, 'error', 'Unknown action.');
}

$id = (int) ($_GET['id'] ?? 0);
$one = $id ? pf_get($conn, $id) : null;
$status = in_array($_GET['status'] ?? '', PF_STATUSES, true) ? $_GET['status'] : '';
$q = trim((string) ($_GET['q'] ?? ''));
$w = ['1 = 1'];
$w[] = br_scope_sql($conn, 'p.branch_id');
if ($role === 'Employee' && !$canConvert) { $w[] = 'p.created_by = ' . $uid; }
if ($status) { $w[] = "p.status = '" . mysqli_real_escape_string($conn, $status) . "'"; }
if ($q !== '') { $qe = mysqli_real_escape_string($conn, $q); $pid = pf_id_from_ref($q); $w[] = "(c.name LIKE '%$qe%' OR p.prospect_name LIKE '%$qe%'" . ($pid ? ' OR p.id = ' . $pid : '') . ')'; }
$rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT p.*, c.name customer_name, u.names created_by_name FROM proformas p LEFT JOIN customers c ON c.id = p.customer_id LEFT JOIN users u ON u.id = p.created_by WHERE ' . implode(' AND ', $w) . ' ORDER BY p.id DESC LIMIT 200'), MYSQLI_ASSOC);
$k = ['Open' => [0, 0], 'Expired' => [0, 0], 'Converted' => [0, 0], 'Cancelled' => [0, 0]];
foreach ($rows as $r) { $k[$r['status']][0]++; $k[$r['status']][1] += (float) $r['total_amount']; }
$conv = $k['Converted'][0] + $k['Cancelled'][0] + $k['Expired'][0] ? round($k['Converted'][0] / ($k['Converted'][0] + $k['Cancelled'][0] + $k['Expired'][0]) * 100) : null;

include '../../includes/header.php'; include '../../includes/sidebar.php';
$e = 'pf_e';
?>
<style>.pf-k{background:#fff;border:1px solid #E4E7EF;border-radius:10px;padding:10px 12px}.pf-k .v{font-weight:700;font-size:1.05rem;color:#0B1A8C}.pf-k .l{font-size:12px;color:#6B7280}.pf-t td,.pf-t th{font-size:13px;vertical-align:middle}</style>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div><h2 class="mb-0">Proformas</h2><div class="small text-muted">Quotations for customers to decide. Not sales: no cash, income, receivable or stock until converted into an invoice.</div></div>
    <div class="d-flex gap-2"><a href="index.php" class="btn btn-outline-secondary btn-sm">Sales</a><?php if (current_user_role() === 'Admin') { ?><a href="proforma_terms.php" class="btn btn-outline-secondary btn-sm">Terms &amp; conditions</a><?php } ?><?php if ($canCreate) { ?><a href="create.php" class="btn btn-primary btn-sm">+ New sale or proforma</a><?php } ?></div>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $kk => $c) { if (!empty($_GET[$kk])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . $e($_GET[$kk]) . '</div>'; } } ?>

<?php if ($one) { $items = pf_items($conn, $id); $ev = mysqli_fetch_all(mysqli_query($conn, 'SELECT e.*, u.names FROM proforma_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.proforma_id = ' . $id . ' ORDER BY e.id'), MYSQLI_ASSOC); $live = in_array($one['status'], ['Open', 'Expired'], true); ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div><div class="fs-5 fw-bold"><?= $e($one['ref']); ?> <?= pf_badge($one['status']); ?></div>
            <div class="small text-muted"><?= $e($one['display_name']); ?><?= $one['display_phone'] ? ' · ' . $e($one['display_phone']) : ''; ?> · issued <?= $e(date('d M Y', strtotime($one['issue_date']))); ?> by <?= $e($one['created_by_name'] ?: '—'); ?> · valid until <b><?= $e(date('d M Y', strtotime($one['valid_until']))); ?></b></div></div>
        <div class="d-flex flex-wrap gap-1">
            <a href="proforma.php?id=<?= $id; ?>" target="_blank" class="btn btn-outline-primary btn-sm"><i class="bi bi-printer"></i> Proforma document</a>
            <?php if ($live && $canCreate) { ?><form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= $_SESSION['pf_csrf']; ?>"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="act" value="sms"><button class="btn btn-outline-secondary btn-sm"><i class="bi bi-chat-dots"></i> Send SMS</button></form><?php } ?>
            <?php if ($live && $canConvert) { ?><a href="create.php?from_proforma=<?= $id; ?>" class="btn btn-success btn-sm"><i class="bi bi-arrow-right-circle"></i> Convert into invoice</a><?php } ?>
            <?php if ($one['status'] === 'Converted') { ?><a href="invoice.php?id=<?= (int) $one['converted_sale_id']; ?>" class="btn btn-outline-success btn-sm">Invoice RM<?= str_pad((string) $one['converted_sale_id'], 6, '0', STR_PAD_LEFT); ?></a><?php } ?>
        </div>
    </div>
    <div class="table-responsive mt-2"><table class="table table-sm pf-t mb-1"><thead><tr><th>Item / service</th><th>Unit</th><th class="text-end">Qty</th><th class="text-end">Price</th><th class="text-end">Total</th></tr></thead><tbody>
    <?php foreach ($items as $i) { ?><tr><td><?= $e($i['name']); ?></td><td><?= $e($i['item_type'] === 'Service' ? '—' : $i['pack_label']); ?></td><td class="text-end"><?= rtrim(rtrim(number_format((float) $i['quantity'], 2), '0'), '.'); ?></td><td class="text-end"><?= number_format((float) $i['unit_price'], 2); ?></td><td class="text-end"><?= number_format((float) $i['line_total'], 2); ?></td></tr><?php } ?>
    <?php if ((float) $one['discount_amount'] > 0) { ?><tr><td colspan="4" class="text-end">Discount</td><td class="text-end">− <?= number_format((float) $one['discount_amount'], 2); ?></td></tr><?php } ?>
    <tr class="fw-bold"><td colspan="4" class="text-end">Proforma total</td><td class="text-end">RWF <?= number_format((float) $one['total_amount'], 2); ?></td></tr></tbody></table></div>
    <?php if ($one['notes']) { ?><div class="small mb-2"><b>Notes:</b> <?= $e($one['notes']); ?></div><?php } ?>
    <?php if ($one['status'] === 'Cancelled') { ?><div class="small text-muted mb-2">Cancelled: <?= $e($one['cancel_reason']); ?></div><?php } ?>
    <?php if ($live && $canCreate) { ?><form method="post" class="d-flex flex-wrap gap-1 mb-2" onsubmit="return confirm('Cancel this proforma?')"><input type="hidden" name="csrf" value="<?= $_SESSION['pf_csrf']; ?>"><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="act" value="cancel">
        <input name="reason" class="form-control form-control-sm" style="max-width:320px" placeholder="Reason (customer declined, prices changed…)"><button class="btn btn-outline-danger btn-sm">Cancel the proforma</button></form><?php } ?>
    <div class="small fw-semibold mt-2">History</div>
    <?php foreach ($ev as $x) { ?><div class="small border-top py-1"><span class="text-muted"><?= $e(date('d M Y H:i', strtotime($x['created_at']))); ?> · <?= $e($x['names'] ?: 'System'); ?></span> — <?= $e($x['details']); ?></div><?php } ?>
</div></div>
<?php } ?>

<div class="row g-2 mb-2">
    <?php foreach (['Open' => 'Open (waiting for the customer)', 'Expired' => 'Validity passed', 'Converted' => 'Converted into invoices', 'Cancelled' => 'Cancelled'] as $s => $l) { ?>
    <div class="col-6 col-md"><div class="pf-k"><div class="v"><?= $k[$s][0]; ?> <span class="small fw-normal text-muted">· RWF <?= number_format($k[$s][1]); ?></span></div><div class="l"><?= $l; ?></div></div></div><?php } ?>
    <div class="col-6 col-md"><div class="pf-k"><div class="v"><?= $conv !== null ? $conv . '%' : '—'; ?></div><div class="l">Conversion rate (decided)</div></div></div>
</div>
<form class="d-flex flex-wrap gap-2 align-items-end mb-2">
    <div><select name="status" class="form-select form-select-sm"><option value="">All statuses</option><?php foreach (PF_STATUSES as $s) { ?><option <?= $status === $s ? 'selected' : ''; ?>><?= $s; ?></option><?php } ?></select></div>
    <div><input name="q" value="<?= $e($q); ?>" class="form-control form-control-sm" placeholder="Customer or PF number"></div><button class="btn btn-outline-primary btn-sm">Show</button>
</form>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm pf-t mb-0">
<thead><tr><th>Proforma</th><th>Customer</th><th>Issued</th><th>Valid until</th><th class="text-end">Total</th><th>Status</th><th>By</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r) { ?>
<tr><td><a href="?id=<?= (int) $r['id']; ?>"><?= pf_ref((int) $r['id']); ?></a></td><td><?= $e($r['customer_name'] ?: ($r['prospect_name'] . ' (prospect)')); ?></td><td><?= $e(date('d M Y', strtotime($r['issue_date']))); ?></td>
    <td class="<?= $r['status'] === 'Expired' ? 'text-warning' : ''; ?>"><?= $e(date('d M Y', strtotime($r['valid_until']))); ?></td><td class="text-end">RWF <?= number_format((float) $r['total_amount'], 2); ?></td><td><?= pf_badge($r['status']); ?></td><td class="small"><?= $e($r['created_by_name'] ?: '—'); ?></td>
    <td class="text-end text-nowrap"><a href="proforma.php?id=<?= (int) $r['id']; ?>" target="_blank" class="btn btn-light border btn-sm py-0">Document</a>
        <?php if ($canConvert && in_array($r['status'], ['Open', 'Expired'], true)) { ?><a href="create.php?from_proforma=<?= (int) $r['id']; ?>" class="btn btn-success btn-sm py-0">Convert</a><?php } ?>
        <?php if ($r['status'] === 'Converted') { ?><a href="invoice.php?id=<?= (int) $r['converted_sale_id']; ?>" class="small">RM<?= str_pad((string) $r['converted_sale_id'], 6, '0', STR_PAD_LEFT); ?></a><?php } ?></td></tr>
<?php } ?>
<?php if (!$rows) { ?><tr><td colspan="8" class="text-center text-muted py-4">No proforma yet. Choose "Proforma" as the payment type on New Sale.</td></tr><?php } ?>
</tbody></table></div></div>
<?php include '../../includes/footer.php'; ?>