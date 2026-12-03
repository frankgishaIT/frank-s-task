<?php
/**
 * NEW FILE: modules/tax/index.php — TAX INTELLIGENCE OVERVIEW (Task 1).
 * For management at a glance: which taxes apply and why, what is estimated and what is officially assessed,
 * what has been paid, what is outstanding, the next deadlines, and how much should be set aside.
 */
require __DIR__ . '/common.php';
tx_require($conn, 'view');
tax_sweep($conn, isset($_GET['refresh']));
$types = tax_types($conn);
$obls = tax_rows($conn, 'SELECT o.*, t.name, t.code FROM tax_obligations o JOIN tax_types t ON t.id = o.tax_type_id WHERE o.period_start <= CURDATE() ORDER BY o.due_date');
$byTax = []; $upcoming = []; $tot = ['est' => 0.0, 'ass' => 0.0, 'paid' => 0.0, 'out' => 0.0, 'overdue' => 0.0];
foreach ($obls as $o) {
    $f = tax_figures($conn, $o);
    $k = (int) $o['tax_type_id'];
    $byTax[$k] = $byTax[$k] ?? ['out' => 0.0, 'paid' => 0.0, 'next' => null];
    $byTax[$k]['out'] += $f['outstanding']; $byTax[$k]['paid'] += $f['paid'];
    if ($f['outstanding'] > 0 && ($byTax[$k]['next'] === null)) { $byTax[$k]['next'] = $o + ['f' => $f]; }
    if (substr($o['period_start'], 0, 4) === date('Y')) { $tot[$f['assessed'] ? 'ass' : 'est'] += $f['liability']; $tot['paid'] += $f['paid']; }
    $tot['out'] += $f['outstanding']; if ($f['state'] === 'Overdue') { $tot['overdue'] += $f['outstanding']; }
    if (($f['days'] >= 0 && $f['days'] <= 45 && ($f['outstanding'] > 0 || !$o['filed_on'])) || ($f['days'] < 0 && $f['outstanding'] > 0)) { $upcoming[] = $o + ['f' => $f]; } // overdue with money owed, or due within 45 days
}
$res = tax_reserve_status($conn);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
tx_tabs($conn, 'index.php', 'Tax Intelligence', '<a href="?refresh=1" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-repeat"></i> Recalculate</a>');
$pend = (int) (tax_one($conn, "SELECT COUNT(*) n FROM tax_rules WHERE status = 'Pending Approval'")['n'] ?? 0);
if ($pend) { echo '<div class="alert alert-warning py-2 small"><i class="bi bi-exclamation-triangle"></i> ' . $pend . ' tax rule(s) wait for approval. Nothing is calculated with a rule until it is approved. <a href="rules.php?status=Pending+Approval">Review the rules</a></div>'; }
?>
<div class="row g-2 mb-3">
    <?php foreach ([['Estimated this year', $tot['est'], 'calculated by MY MOTIVE (not yet assessed)'], ['Assessed this year', $tot['ass'], 'declared / assessed with RRA'], ['Paid this year', $tot['paid'], 'tax payments recorded'],
        ['Outstanding', $tot['out'], $tot['overdue'] > 0 ? 'of which RWF ' . tx_m($tot['overdue']) . ' overdue' : 'nothing overdue'], ['Set aside', $res['held'], $res['gap'] > 0 ? 'short by RWF ' . tx_m($res['gap']) : 'covers what is outstanding']] as [$l, $v, $sub]) { ?>
    <div class="col-6 col-lg"><div class="card border-0 shadow-sm h-100"><div class="card-body tx-k p-2 px-3"><div class="lbl"><?= tax_e($l); ?></div><div class="val">RWF <?= tx_m($v); ?></div><div class="sub"><?= tax_e($sub); ?></div></div></div></div>
    <?php } ?>
</div>
<div class="row g-3">
<div class="col-lg-7">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body p-0"><div class="p-3 pb-1 fw-semibold">Taxes and why they apply</div>
    <div class="table-responsive"><table class="table tx-tbl mb-0" data-no-export><tr class="table-light"><th class="ps-3">Tax</th><th>Status</th><th class="text-end">Outstanding</th><th>Next deadline</th></tr>
    <?php foreach ($types as $t) { $b = $byTax[(int) $t['id']] ?? null; $n = $b['next'] ?? null; ?>
        <tr><td class="ps-3"><a href="taxes.php?id=<?= (int) $t['id']; ?>" class="fw-semibold text-decoration-none"><?= tax_e($t['name']); ?></a><div class="tx-note"><?= tax_e(mb_strimwidth((string) $t['status_reason'], 0, 150, '…')); ?></div></td>
            <td><?= tx_pill($t['status']); ?></td>
            <td class="text-end"><?= $b ? 'RWF ' . tx_m($b['out']) : '<span class="text-muted">—</span>'; ?></td>
            <td><?= $n ? tx_d($n['due_date']) . '<div class="tx-note">' . tax_e(tx_period($n)) . ' · ' . ($n['f']['days'] < 0 ? '<span class="text-danger">' . -$n['f']['days'] . ' days late</span>' : 'in ' . $n['f']['days'] . ' days') . '</div>' : '<span class="text-muted">—</span>'; ?></td></tr>
    <?php } ?>
    </table></div></div></div>
</div>
<div class="col-lg-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body"><div class="fw-semibold mb-2">Overdue and due in the next 45 days</div>
    <?php if (!$upcoming) { ?><div class="text-muted small">No deadline in the next 45 days.</div><?php } ?>
    <?php foreach (array_slice($upcoming, 0, 10) as $o) { $f = $o['f']; ?>
        <div class="d-flex justify-content-between border-bottom py-1 small"><div><a href="obligations.php?id=<?= (int) $o['id']; ?>" class="text-decoration-none"><?= tax_e($o['name']); ?></a> · <?= tax_e(tx_period($o)); ?><div class="tx-note">due <?= tx_d($o['due_date']); ?> · <?= $f['assessed'] ? 'assessed' : 'estimated'; ?> RWF <?= tx_m($f['liability']); ?></div></div>
            <div class="text-end"><?= tx_pill($f['state']); ?><div class="fw-semibold">RWF <?= tx_m($f['outstanding']); ?></div></div></div>
    <?php } ?>
    </div></div>
    <div class="card border-0 shadow-sm"><div class="card-body small"><div class="fw-semibold mb-1">Tax reserve</div>
        Outstanding on all periods: <strong>RWF <?= tx_m($res['need']); ?></strong>, of which RWF <?= tx_m($res['next90']); ?> falls due within 90 days.<br>
        Set aside: <strong>RWF <?= tx_m($res['held']); ?></strong><?= $res['gap'] > 0 ? ' — <span class="text-danger">set aside RWF ' . tx_m($res['gap']) . ' more</span>' : ''; ?>. <a href="planning.php#reserve">Reserve</a>
        <div class="tx-note mt-2">Estimates come from MY MOTIVE's records with the approved rules; they are planning figures, not declarations. Once a return is filed or RRA assesses a period, its official amount replaces the estimate.</div>
    </div></div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>