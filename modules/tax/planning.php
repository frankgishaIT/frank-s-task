<?php
/**
 * NEW FILE: modules/tax/planning.php — TAX PLANNING AND RESERVE (Task 1.5).
 *   Forecast  monthly, quarterly or annual view of the year: periods already passed use the official amount when there is
 *             one, else MY MOTIVE's estimate; future periods are projected (monthly taxes: average of the last three
 *             months; yearly taxes on profit: the year so far scaled to twelve months). Projections are marked.
 *   Reserve   money set aside for taxes (and released after payment), against what is outstanding and what is projected.
 */
require __DIR__ . '/common.php';
tx_require($conn, 'view');
$canM = txc($conn, 'manage'); $u = tx_uid();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!tx_csrf_ok() || !$canM) { tx_go('planning.php#reserve', 'error', 'Not allowed or the page had expired.'); }
    $amt = round((float) str_replace(',', '', (string) ($_POST['amount'] ?? '')), 2); $dir = ($_POST['dir'] ?? '') === 'release' ? -1 : 1;
    $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 300); $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['moved_on'] ?? '')) ? $_POST['moved_on'] : date('Y-m-d');
    $tid = (int) ($_POST['tax_type_id'] ?? 0) ?: null;
    if ($amt <= 0 || mb_strlen($note) < 3) { tx_go('planning.php#reserve', 'error', 'Give the amount and a note (where the money is kept, or why it is released).'); }
    $held = tax_reserve_status($conn)['held'];
    if ($dir < 0 && $amt > $held + 0.004) { tx_go('planning.php#reserve', 'error', 'Only RWF ' . tx_m($held) . ' is set aside.'); }
    $v = $dir * $amt; $now = tax_now();
    $s = mysqli_prepare($conn, 'INSERT INTO tax_reserve (tax_type_id, amount, moved_on, note, recorded_by, created_at) VALUES (?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'idssis', $tid, $v, $on, $note, $u, $now); mysqli_stmt_execute($s);
    tax_log($conn, 'reserve', (int) mysqli_insert_id($conn), $dir > 0 ? 'set aside' : 'released', 'RWF ' . tx_m($amt) . ': ' . $note, $u);
    tx_go('planning.php#reserve', 'success', $dir > 0 ? 'Amount set aside.' : 'Amount released from the reserve.');
}
tax_sweep($conn);
$year = preg_match('/^\d{4}$/', (string) ($_GET['year'] ?? '')) ? (int) $_GET['year'] : (int) date('Y');
$view = in_array($_GET['view'] ?? '', ['monthly', 'quarterly', 'annual'], true) ? $_GET['view'] : 'monthly';
$today = date('Y-m-d'); $curM = $year < (int) date('Y') ? 12 : ($year > (int) date('Y') ? 0 : (int) date('n'));

// per tax: 12 months of [amount, kind] where kind = actual (official), estimate, projected
$grid = []; $hasProj = false;
foreach (tax_types($conn) as $t) {
    if (!in_array($t['status'], TAX_PLANNED, true)) { continue; }
    $m = array_fill(1, 12, [0.0, '']);
    $obs = tax_rows($conn, 'SELECT * FROM tax_obligations WHERE tax_type_id = ? AND YEAR(period_end) = ? ORDER BY period_start', 'ii', [(int) $t['id'], $year]);
    $done = []; $current = [];
    foreach ($obs as $o) {
        $mon = (int) date('n', strtotime($o['period_end']));
        if ($o['period_start'] > $today) { continue; }
        $amt = $o['assessed'] !== null ? (float) $o['assessed'] : (float) $o['estimated'];
        $kind = $o['assessed'] !== null ? 'actual' : 'estimate';
        if ($t['frequency'] === 'annual' && $o['period_end'] > $today) {      // year not finished: scale the year so far
            $el = max(1, (int) date('n')); $amt = round($amt * 12 / $el, 2); $kind = 'projected'; $hasProj = true;
        }
        $m[$mon] = [$amt, $kind];
        if ($o['period_end'] < $today) { $done[] = $amt; } else { $current[$mon] = $amt; }
    }
    if (in_array($t['frequency'], ['monthly', 'quarterly'], true)) {
        $avg = $done ? array_sum(array_slice($done, -3)) / count(array_slice($done, -3)) : 0;
        $step = $t['frequency'] === 'monthly' ? 1 : 3;
        for ($mon = $step; $mon <= 12; $mon += $step) {
            $start = sprintf('%04d-%02d-01', $year, $mon - $step + 1);
            if ($start > $today || (isset($current[$mon]) && $m[$mon][1] !== 'actual' && $current[$mon] < $avg)) { $m[$mon] = [round($avg, 2), 'projected']; $hasProj = true; } // not started, or the current period so far is below the usual
        }
    }
    $grid[] = ['t' => $t, 'm' => $m];
}
$cols = $view === 'monthly' ? array_map(function ($i) use ($year) { return [date('M', mktime(0, 0, 0, $i, 1, $year)), [$i]]; }, range(1, 12))
      : ($view === 'quarterly' ? [['Q1', [1, 2, 3]], ['Q2', [4, 5, 6]], ['Q3', [7, 8, 9]], ['Q4', [10, 11, 12]]] : [[(string) $year, range(1, 12)]]);
$res = tax_reserve_status($conn);
$proj3 = 0.0; foreach ($grid as $g) { for ($i = $curM + 1; $i <= min(12, $curM + 3); $i++) { if ($g['m'][$i][1] === 'projected') { $proj3 += $g['m'][$i][0]; } } }
$moves = tax_rows($conn, 'SELECT r.*, t.name, u.names FROM tax_reserve r LEFT JOIN tax_types t ON t.id = r.tax_type_id LEFT JOIN users u ON u.id = r.recorded_by ORDER BY r.moved_on DESC, r.id DESC LIMIT 20');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
tx_tabs($conn, 'planning.php', 'Planning & reserve');
?>
<form class="d-flex gap-2 mb-2 small" method="GET">
    <select name="year" class="form-select form-select-sm" style="max-width:110px" onchange="this.form.submit()"><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 2; $y--) { ?><option <?= $y === $year ? 'selected' : ''; ?>><?= $y; ?></option><?php } ?></select>
    <div class="btn-group btn-group-sm"><?php foreach (['monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'annual' => 'Annual'] as $k => $l) { ?><a href="?year=<?= $year; ?>&view=<?= $k; ?>" class="btn btn<?= $view === $k ? '' : '-outline'; ?>-primary"><?= $l; ?></a><?php } ?></div>
</form>
<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0"><div class="table-responsive"><table class="table tx-tbl mb-0">
<tr class="table-light"><th class="ps-3">Tax (RWF)</th><?php foreach ($cols as [$l]) { ?><th class="text-end"><?= $l; ?></th><?php } ?><th class="text-end">Year</th></tr>
<?php $colTot = array_fill(0, count($cols), 0.0); $yearTot = 0.0; foreach ($grid as $g) { $rowTot = 0.0; ?>
<tr><td class="ps-3"><?= tax_e($g['t']['name']); ?></td>
<?php foreach ($cols as $ci => [$l, $months]) { $v = 0.0; $kinds = []; foreach ($months as $mo) { $v += $g['m'][$mo][0]; if ($g['m'][$mo][1]) { $kinds[] = $g['m'][$mo][1]; } } $rowTot += $v; $colTot[$ci] += $v;
    $proj = in_array('projected', $kinds, true); $act = $kinds && !array_diff($kinds, ['actual']); ?>
    <td class="text-end" style="<?= $proj ? 'font-style:italic;color:#8A90A2' : ($act ? 'color:#0A7A4B;font-weight:600' : ''); ?>" title="<?= $proj ? 'projected' : ($act ? 'officially assessed' : 'estimated by MY MOTIVE'); ?>"><?= $kinds ? tx_m($v) : '—'; ?></td>
<?php } $yearTot += $rowTot; ?><td class="text-end fw-semibold"><?= tx_m($rowTot); ?></td></tr>
<?php } if (!$grid) { ?><tr><td colspan="<?= count($cols) + 2; ?>" class="text-center text-muted py-3">No tax is Applicable or Registered.</td></tr><?php } ?>
<tr class="table-light fw-semibold"><td class="ps-3">Total</td><?php foreach ($colTot as $v) { ?><td class="text-end"><?= tx_m($v); ?></td><?php } ?><td class="text-end"><?= tx_m($yearTot); ?></td></tr>
</table></div></div></div>
<div class="tx-note mb-3"><span style="color:#0A7A4B;font-weight:600">Green</span>: officially assessed · plain: estimated by MY MOTIVE · <span style="font-style:italic">grey italic</span>: projected. Projections only help planning; they are not tax due.</div>
<div class="row g-3" id="reserve">
<div class="col-lg-5"><div class="card border-0 shadow-sm"><div class="card-body small"><div class="fw-semibold mb-2">How much to set aside</div>
    <?php foreach ([['Outstanding on periods already started', $res['need']], ['of which due within 90 days', $res['next90']], ['Projected for the next 3 months', $proj3], ['Recommended reserve', $res['need'] + $proj3], ['Set aside now', $res['held']]] as [$l, $v]) { ?>
    <div class="d-flex justify-content-between border-bottom py-1"><span><?= tax_e($l); ?></span><span class="<?= $l === 'Recommended reserve' ? 'fw-bold' : ''; ?>">RWF <?= tx_m($v); ?></span></div><?php } ?>
    <?php $gap = $res['need'] + $proj3 - $res['held']; ?><div class="mt-2 <?= $gap > 0 ? 'text-danger' : 'text-success'; ?> fw-semibold"><?= $gap > 0 ? 'Set aside RWF ' . tx_m($gap) . ' more.' : 'The reserve covers what is outstanding and projected.'; ?></div>
    <?php if ($canM) { ?>
    <form method="POST" class="row g-1 mt-2 border-top pt-2"><?= tx_csrf_field(); ?>
        <div class="col-6"><select name="dir" class="form-select form-select-sm"><option value="add">Set aside</option><option value="release">Release (after payment)</option></select></div>
        <div class="col-6"><input name="amount" class="form-control form-control-sm" placeholder="Amount (RWF)"></div>
        <div class="col-6"><select name="tax_type_id" class="form-select form-select-sm"><option value="">All taxes</option><?php foreach (tax_types($conn) as $t) { ?><option value="<?= (int) $t['id']; ?>"><?= tax_e($t['name']); ?></option><?php } ?></select></div>
        <div class="col-6"><input type="date" name="moved_on" class="form-control form-control-sm" value="<?= date('Y-m-d'); ?>"></div>
        <div class="col-12"><input name="note" class="form-control form-control-sm" placeholder="Where it is kept (e.g. Equity savings account) or why released"></div>
        <div class="col-12"><button class="btn btn-primary btn-sm">Save</button></div></form>
    <?php } ?>
</div></div></div>
<div class="col-lg-7"><div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="p-3 pb-1 fw-semibold small">Reserve movements</div><table class="table tx-tbl mb-0" data-no-export>
    <?php foreach ($moves as $mv) { ?><tr><td class="ps-3"><?= tx_d($mv['moved_on']); ?></td><td><?= tax_e($mv['note']); ?><div class="tx-note"><?= tax_e(($mv['name'] ?: 'All taxes') . ' · ' . ($mv['names'] ?: '')); ?></div></td><td class="text-end pe-3 <?= $mv['amount'] < 0 ? 'text-danger' : 'text-success'; ?>"><?= ($mv['amount'] < 0 ? '−' : '+') . tx_m(abs($mv['amount'])); ?></td></tr><?php } ?>
    <?php if (!$moves) { ?><tr><td class="text-muted text-center py-3">Nothing set aside yet.</td></tr><?php } ?>
</table></div></div></div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>