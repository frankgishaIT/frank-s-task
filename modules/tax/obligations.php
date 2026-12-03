<?php
/**
 * NEW FILE: modules/tax/obligations.php — OBLIGATIONS, PAYMENTS AND CREDITS (Task 1.5).
 * One line per tax and period with its deadline. For each: the ESTIMATE MY MOTIVE calculates (and how), the amount
 * OFFICIALLY ASSESSED / declared (entered separately, never mixed with the estimate), filing, payments (automatic TAX-…
 * reference; RRA payment reference kept separately; voiding needs a reason), credits, and what is outstanding.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/ref_gen.php';
tx_require($conn, 'view');
ref_ensure($conn);
$canM = txc($conn, 'manage'); $canP = txc($conn, 'payments'); $u = tx_uid();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0); $back = 'obligations.php?id=' . $id;
    if (!tx_csrf_ok()) { tx_go($back, 'error', 'The page had expired.'); }
    if (($_POST['act'] ?? '') === 'generate' && $canM) { // an earlier year, to record past declarations and payments
        $y = (int) ($_POST['year'] ?? 0); if ($y < 2000 || $y > (int) date('Y')) { tx_go('obligations.php', 'error', 'Choose a year.'); }
        $n = tax_generate($conn, $y . '-01-01', $y . '-12-31'); tax_refresh($conn); tax_log($conn, 'obligation', 0, 'generated', $n . ' obligations created for ' . $y, $u);
        tx_go('obligations.php?year=' . $y, 'success', $n . ' obligation(s) created for ' . $y . '.');
    }
    $o = tax_one($conn, 'SELECT o.*, t.name FROM tax_obligations o JOIN tax_types t ON t.id = o.tax_type_id WHERE o.id = ?', 'i', [$id]);
    if (!$o) { tx_go('obligations.php', 'error', 'Obligation not found.'); }
    $act = (string) ($_POST['act'] ?? ''); $now = tax_now();
    $date = function ($k) { $v = (string) ($_POST[$k] ?? ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && $v <= date('Y-m-d') ? $v : null; };
    $money = function ($k) { return round((float) str_replace(',', '', (string) ($_POST[$k] ?? '')), 2); };
    switch ($act) {
        case 'assess':
            if (!$canM) { tx_go($back, 'error', 'Not allowed.'); }
            $amt = $money('assessed'); $on = $date('assessed_on'); $ref = mb_substr(trim((string) ($_POST['assessed_ref'] ?? '')), 0, 80);
            if ($amt < 0 || !$on) { tx_go($back, 'error', 'Give the declared / assessed amount and its date.'); }
            $s = mysqli_prepare($conn, 'UPDATE tax_obligations SET assessed = ?, assessed_ref = ?, assessed_on = ?, assessed_by = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'dssii', $amt, $ref, $on, $u, $id); mysqli_stmt_execute($s);
            tax_log($conn, 'obligation', $id, 'assessed', 'Official amount RWF ' . tx_m($amt) . ' (' . ($ref ?: 'no reference') . ', ' . $on . '); estimate was RWF ' . tx_m($o['estimated']) . ($o['assessed'] !== null ? '; previous official amount RWF ' . tx_m($o['assessed']) : ''), $u);
            tx_go($back, 'success', 'Official amount recorded. It replaces the estimate for this period.');
        case 'file':
            if (!$canM) { tx_go($back, 'error', 'Not allowed.'); }
            $on = $date('filed_on'); if (!$on) { tx_go($back, 'error', 'Give the date the return was filed.'); }
            $s = mysqli_prepare($conn, 'UPDATE tax_obligations SET filed_on = ?, filed_by = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'sii', $on, $u, $id); mysqli_stmt_execute($s);
            tax_log($conn, 'obligation', $id, 'filed', 'Filed on ' . $on, $u); tx_go($back, 'success', 'Marked as filed.');
        case 'pay':
            if (!$canP) { tx_go($back, 'error', 'Only people allowed to record tax payments can do this.'); }
            $amt = $money('amount'); $on = $date('paid_on');
            if ($amt <= 0 || !$on) { tx_go($back, 'error', 'Give the amount paid and the date.'); }
            $m = mb_substr((string) ($_POST['method'] ?? ''), 0, 40); $ext = mb_substr(trim((string) ($_POST['external_ref'] ?? '')), 0, 80) ?: null; $txr = strtoupper(mb_substr(trim((string) ($_POST['transaction_ref'] ?? '')), 0, 48)) ?: null;
            $s = mysqli_prepare($conn, 'INSERT INTO tax_payments (obligation_id, amount, paid_on, method, external_ref, transaction_ref, recorded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'idssssis', $id, $amt, $on, $m, $ext, $txr, $u, $now); mysqli_stmt_execute($s);
            $pid = (int) mysqli_insert_id($conn); $ref = ref_assign($conn, 'tax_payments', $pid);
            tax_log($conn, 'obligation', $id, 'payment', 'RWF ' . tx_m($amt) . ' paid on ' . $on . ' (' . $ref . ($ext ? ', RRA ref. ' . $ext : '') . ')', $u);
            tx_go($back, 'success', 'Payment recorded — reference ' . $ref . '. Record the money leaving the account in Transactions too, if it is not there yet.');
        case 'void':
            if (!$canP) { tx_go($back, 'error', 'Not allowed.'); }
            $pid = (int) ($_POST['payment_id'] ?? 0); $why = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 300);
            if (mb_strlen($why) < 5) { tx_go($back, 'error', 'Say why the payment is voided.'); }
            $s = mysqli_prepare($conn, "UPDATE tax_payments SET status = 'Void', void_reason = ? WHERE id = ? AND obligation_id = ? AND status = 'Recorded'"); mysqli_stmt_bind_param($s, 'sii', $why, $pid, $id); mysqli_stmt_execute($s);
            tax_log($conn, 'obligation', $id, 'payment voided', 'Payment #' . $pid . ': ' . $why, $u); tx_go($back, 'success', 'Payment voided (kept in the history).');
        case 'credit':
            if (!$canM) { tx_go($back, 'error', 'Not allowed.'); }
            $amt = $money('credit'); $why = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 300); $on = $date('credit_date') ?: date('Y-m-d');
            if ($amt <= 0 || mb_strlen($why) < 5) { tx_go($back, 'error', 'Give the credit amount and where it comes from (e.g. VAT credit carried forward, overpayment of …).'); }
            $tid = (int) $o['tax_type_id'];
            $s = mysqli_prepare($conn, 'INSERT INTO tax_credits (tax_type_id, obligation_id, amount, credit_date, reason, recorded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'iidssis', $tid, $id, $amt, $on, $why, $u, $now); mysqli_stmt_execute($s);
            tax_log($conn, 'obligation', $id, 'credit', 'RWF ' . tx_m($amt) . ': ' . $why, $u); tx_go($back, 'success', 'Credit applied.');
        case 'note':
            if (!$canM) { tx_go($back, 'error', 'Not allowed.'); }
            $n = mb_substr(trim((string) ($_POST['notes'] ?? '')), 0, 500); $s = mysqli_prepare($conn, 'UPDATE tax_obligations SET notes = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $n, $id); mysqli_stmt_execute($s);
            tx_go($back, 'success', 'Note saved.');
    }
    tx_go($back, 'error', 'Nothing was done.');
}
tax_sweep($conn);
$fTax = (int) ($_GET['tax'] ?? 0); $fYear = preg_match('/^\d{4}$/', (string) ($_GET['year'] ?? '')) ? $_GET['year'] : date('Y'); $fState = (string) ($_GET['state'] ?? '');
$w = ['YEAR(o.period_start) = ?']; $tp = 'i'; $pp = [(int) $fYear];
if ($fTax) { $w[] = 'o.tax_type_id = ?'; $tp .= 'i'; $pp[] = $fTax; }
$rows = tax_rows($conn, 'SELECT o.*, t.name, t.code FROM tax_obligations o JOIN tax_types t ON t.id = o.tax_type_id WHERE ' . implode(' AND ', $w) . ' ORDER BY o.due_date, t.sort_order', $tp, $pp);
$sel = (int) ($_GET['id'] ?? 0);
$ob = $sel ? tax_one($conn, 'SELECT o.*, t.name, t.code FROM tax_obligations o JOIN tax_types t ON t.id = o.tax_type_id WHERE o.id = ?', 'i', [$sel]) : null;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
tx_tabs($conn, 'obligations.php', 'Obligations & payments');
?>
<form class="d-flex flex-wrap gap-2 mb-2 small" method="GET">
    <select name="tax" class="form-select form-select-sm" style="max-width:240px" onchange="this.form.submit()"><option value="">All taxes</option><?php foreach (tax_types($conn) as $t) { ?><option value="<?= (int) $t['id']; ?>" <?= $fTax === (int) $t['id'] ? 'selected' : ''; ?>><?= tax_e($t['name']); ?></option><?php } ?></select>
    <select name="year" class="form-select form-select-sm" style="max-width:110px" onchange="this.form.submit()"><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 2; $y--) { ?><option <?= (string) $y === (string) $fYear ? 'selected' : ''; ?>><?= $y; ?></option><?php } ?></select>
    <select name="state" class="form-select form-select-sm" style="max-width:170px" onchange="this.form.submit()"><option value="">Every state</option><?php foreach (['Overdue', 'To file', 'Filed, unpaid', 'Current period', 'Paid', 'Nil (filed)'] as $s) { ?><option <?= $fState === $s ? 'selected' : ''; ?>><?= $s; ?></option><?php } ?></select>
</form>
<div class="row g-3">
<div class="col-xl-7"><div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table tx-tbl mb-0">
<tr class="table-light"><th class="ps-3">Tax · period</th><th>Due</th><th class="text-end">Estimated</th><th class="text-end">Assessed</th><th class="text-end">Paid</th><th class="text-end">Outstanding</th><th>State</th></tr>
<?php $sum = ['e' => 0, 'a' => 0, 'p' => 0, 'o' => 0]; foreach ($rows as $o) { $f = tax_figures($conn, $o); if ($fState && $f['state'] !== $fState) { continue; } $sum['e'] += $o['estimated']; $sum['a'] += (float) $o['assessed']; $sum['p'] += $f['paid']; $sum['o'] += $f['outstanding']; ?>
<tr class="<?= $sel === (int) $o['id'] ? 'table-active' : ''; ?>"><td class="ps-3"><a href="?id=<?= (int) $o['id']; ?>&tax=<?= $fTax; ?>&year=<?= $fYear; ?>&state=<?= urlencode($fState); ?>" class="text-decoration-none"><?= tax_e($o['name']); ?></a><div class="tx-note"><?= tax_e(tx_period($o)); ?></div></td>
    <td><?= tx_d($o['due_date']); ?></td><td class="text-end"><?= tx_m($o['estimated']); ?></td><td class="text-end"><?= $o['assessed'] !== null ? tx_m($o['assessed']) : '<span class="text-muted">—</span>'; ?></td>
    <td class="text-end"><?= tx_m($f['paid']); ?></td><td class="text-end fw-semibold"><?= tx_m($f['outstanding']); ?></td><td><?= tx_pill($f['state']); ?></td></tr>
<?php } if (!$rows) { ?><tr><td colspan="7" class="text-center text-muted py-3">No obligations for this year. Only taxes with status Applicable or Registered have obligations.<?php if ($canM && (int) $fYear < (int) date('Y')) { ?><form method="POST" class="mt-2"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="generate"><input type="hidden" name="year" value="<?= (int) $fYear; ?>"><button class="btn btn-outline-primary btn-sm">Create the obligations of <?= (int) $fYear; ?></button> <span class="tx-note">to record past declarations and payments</span></form><?php } ?></td></tr><?php } ?>
<tr class="table-light fw-semibold"><td class="ps-3" colspan="2">Total (RWF)</td><td class="text-end"><?= tx_m($sum['e']); ?></td><td class="text-end"><?= tx_m($sum['a']); ?></td><td class="text-end"><?= tx_m($sum['p']); ?></td><td class="text-end"><?= tx_m($sum['o']); ?></td><td></td></tr>
</table></div></div></div><div class="tx-note mt-1">Estimated = calculated by MY MOTIVE from its records with the approved rules. Assessed = the amount declared to / assessed by RRA, entered by staff. The outstanding amount uses the assessed amount when there is one.</div></div>
<div class="col-xl-5">
<?php if ($ob) { $f = tax_figures($conn, $ob); $pays = tax_rows($conn, 'SELECT p.*, u.names FROM tax_payments p LEFT JOIN users u ON u.id = p.recorded_by WHERE p.obligation_id = ? ORDER BY p.paid_on', 'i', [$sel]); $creds = tax_rows($conn, "SELECT * FROM tax_credits WHERE obligation_id = ? AND status = 'Active'", 'i', [$sel]); $log = tax_rows($conn, "SELECT l.*, u.names FROM tax_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity = 'obligation' AND l.entity_id = ? ORDER BY l.id DESC LIMIT 15", 'i', [$sel]); ?>
<div class="card border-0 shadow-sm"><div class="card-body small">
    <div class="d-flex justify-content-between"><h6 class="mb-0"><?= tax_e($ob['name']); ?> · <?= tax_e(tx_period($ob)); ?></h6><?= tx_pill($f['state']); ?></div>
    <div class="text-muted mb-2">Period <?= tx_d($ob['period_start']); ?> – <?= tx_d($ob['period_end']); ?> · due <strong><?= tx_d($ob['due_date']); ?></strong><?= $f['days'] < 0 ? ' (' . -$f['days'] . ' days ago)' : ' (in ' . $f['days'] . ' days)'; ?></div>
    <div class="row g-2 mb-2">
        <div class="col-6"><div class="border rounded p-2"><div class="tx-note">Estimated by MY MOTIVE</div><div class="fw-bold">RWF <?= tx_m($ob['estimated']); ?></div><div class="tx-note"><?= $ob['estimated_at'] ? 'as of ' . date('d M H:i', strtotime($ob['estimated_at'])) : ''; ?></div></div></div>
        <div class="col-6"><div class="border rounded p-2" style="background:#F4FBF7"><div class="tx-note">Officially assessed / declared</div><div class="fw-bold"><?= $ob['assessed'] !== null ? 'RWF ' . tx_m($ob['assessed']) : '—'; ?></div><div class="tx-note"><?= $ob['assessed'] !== null ? tax_e(($ob['assessed_ref'] ?: 'no ref.') . ' · ' . tx_d($ob['assessed_on'])) : 'not entered yet'; ?></div></div></div>
    </div>
    <div class="d-flex justify-content-between border-bottom py-1"><span>Paid</span><span>RWF <?= tx_m($f['paid']); ?></span></div>
    <div class="d-flex justify-content-between border-bottom py-1"><span>Credits</span><span>RWF <?= tx_m($f['credits']); ?></span></div>
    <div class="d-flex justify-content-between border-bottom py-1 fw-semibold"><span>Outstanding</span><span>RWF <?= tx_m($f['outstanding']); ?></span></div>
    <div class="d-flex justify-content-between border-bottom py-1"><span>Filed</span><span><?= $ob['filed_on'] ? tx_d($ob['filed_on']) : 'not yet'; ?></span></div>
    <?php if ($ob['estimate_detail']) { ?><div class="mt-2"><div class="fw-semibold">How the estimate was calculated</div><ul class="ps-3 mb-0"><?php foreach (explode("\n", $ob['estimate_detail']) as $l) { ?><li><?= tax_e($l); ?></li><?php } ?></ul></div><?php } ?>
    <?php if ($pays) { ?><div class="mt-2 fw-semibold">Payments</div><?php foreach ($pays as $p) { ?><div class="border-bottom py-1 <?= $p['status'] === 'Void' ? 'text-muted text-decoration-line-through' : ''; ?>">RWF <?= tx_m($p['amount']); ?> · <?= tx_d($p['paid_on']); ?> · <code><?= tax_e($p['ref_no']); ?></code><?= $p['external_ref'] ? ' · RRA ' . tax_e($p['external_ref']) : ''; ?><?= $p['transaction_ref'] ? ' · <a href="../search/index.php?q=' . urlencode($p['transaction_ref']) . '">' . tax_e($p['transaction_ref']) . '</a>' : ''; ?>
        <?php if ($p['status'] === 'Void') { ?><span class="text-danger"> void: <?= tax_e($p['void_reason']); ?></span><?php } elseif ($canP) { ?><form method="POST" class="d-inline-flex gap-1 ms-1"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="void"><input type="hidden" name="id" value="<?= $sel; ?>"><input type="hidden" name="payment_id" value="<?= (int) $p['id']; ?>"><input name="reason" placeholder="reason to void" class="form-control form-control-sm py-0" style="max-width:140px"><button class="btn btn-link btn-sm p-0 text-danger">void</button></form><?php } ?></div><?php } } ?>
    <?php foreach ($creds as $c) { ?><div class="border-bottom py-1">Credit RWF <?= tx_m($c['amount']); ?> · <?= tx_d($c['credit_date']); ?> · <?= tax_e($c['reason']); ?></div><?php } ?>
    <?php if ($canP) { ?>
    <form method="POST" class="row g-1 mt-2 border-top pt-2"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="pay"><input type="hidden" name="id" value="<?= $sel; ?>"><div class="fw-semibold">Record a payment</div>
        <div class="col-4"><input name="amount" class="form-control form-control-sm" placeholder="Amount" value="<?= $f['outstanding'] > 0 ? (int) round($f['outstanding']) : ''; ?>"></div>
        <div class="col-4"><input type="date" name="paid_on" class="form-control form-control-sm" value="<?= date('Y-m-d'); ?>" max="<?= date('Y-m-d'); ?>"></div>
        <div class="col-4"><select name="method" class="form-select form-select-sm"><option>Bank transfer</option><option>Mobile Money</option><option>Cash</option><option>Other</option></select></div>
        <div class="col-6"><input name="external_ref" class="form-control form-control-sm" placeholder="RRA payment reference"></div>
        <div class="col-6"><input name="transaction_ref" class="form-control form-control-sm" placeholder="Our PAY-… ref. in Transactions"></div>
        <div class="col-12"><button class="btn btn-primary btn-sm">Record payment</button> <span class="tx-note">Our reference (TAX-…) is created automatically.</span></div></form>
    <?php } ?>
    <?php if ($canM) { ?>
    <form method="POST" class="row g-1 mt-2 border-top pt-2"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="assess"><input type="hidden" name="id" value="<?= $sel; ?>"><div class="fw-semibold">Official amount (declared / assessed by RRA)</div>
        <div class="col-4"><input name="assessed" class="form-control form-control-sm" placeholder="Amount" value="<?= $ob['assessed'] !== null ? (int) $ob['assessed'] : ''; ?>"></div>
        <div class="col-4"><input type="date" name="assessed_on" class="form-control form-control-sm" value="<?= tax_e($ob['assessed_on'] ?: date('Y-m-d')); ?>" max="<?= date('Y-m-d'); ?>"></div>
        <div class="col-4"><input name="assessed_ref" class="form-control form-control-sm" placeholder="Declaration / notice no." value="<?= tax_e($ob['assessed_ref']); ?>"></div>
        <div class="col-12"><button class="btn btn-outline-primary btn-sm">Save official amount</button></div></form>
    <div class="d-flex flex-wrap gap-2 mt-2 border-top pt-2">
        <form method="POST" class="d-flex gap-1 align-items-end"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="file"><input type="hidden" name="id" value="<?= $sel; ?>"><div><label class="form-label mb-0">Filed on</label><input type="date" name="filed_on" class="form-control form-control-sm" value="<?= tax_e($ob['filed_on'] ?: date('Y-m-d')); ?>" max="<?= date('Y-m-d'); ?>"></div><button class="btn btn-outline-secondary btn-sm">Mark filed</button></form>
        <form method="POST" class="d-flex gap-1 align-items-end"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="credit"><input type="hidden" name="id" value="<?= $sel; ?>"><div><label class="form-label mb-0">Credit</label><input name="credit" class="form-control form-control-sm" style="max-width:100px" placeholder="RWF"></div><input name="reason" class="form-control form-control-sm" placeholder="source (e.g. VAT credit b/f)"><button class="btn btn-outline-secondary btn-sm">Apply</button></form>
    </div>
    <?php } ?>
    <?php if ($log) { ?><div class="mt-2"><div class="fw-semibold">History</div><?php foreach ($log as $l) { ?><div class="border-bottom py-1"><span class="text-muted"><?= tx_d($l['created_at']); ?> · <?= tax_e($l['names'] ?: 'System'); ?>:</span> <?= tax_e($l['details']); ?></div><?php } ?></div><?php } ?>
</div></div>
<?php } else { ?><div class="small text-muted">Choose an obligation to record the official amount, the filing, payments and credits.</div><?php } ?>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>