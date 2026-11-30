<?php
/**
 * NEW FILE: modules/finance_recon/records.php — every record whose Balance Sheet figure and fund figure differ,
 * with the reason in plain words, its flags (before Aug 2026, looks like a test, loan before Oct 2026), its review,
 * and the corrections that fit it. Filter by cause, type, flag or review; export to Excel (CSV).
 */
require __DIR__ . '/common.php';
fr_require($conn, 'view');
$R = fr_reconcile($conn);
$cause = (string) ($_GET['cause'] ?? '');
$kind = in_array($_GET['kind'] ?? '', ['error', 'timing', 'structural'], true) ? $_GET['kind'] : '';
$flag = (string) ($_GET['flag'] ?? '');
$rv = (string) ($_GET['review'] ?? '');
$q = trim((string) ($_GET['q'] ?? ''));
$items = array_values(array_filter($R['items'], function ($i) use ($cause, $kind, $flag, $rv, $q) {
    if ($cause !== '' && $i['cause'] !== $cause) { return false; }
    if ($kind !== '' && $i['kind'] !== $kind) { return false; }
    if ($flag !== '' && !in_array($flag, $i['flags'], true)) { return false; }
    if ($rv !== '' && $i['review'] !== $rv) { return false; }
    if ($q !== '' && stripos($i['ref'] . ' ' . $i['what'], $q) === false) { return false; }
    return true;
}));
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="reconciliation_records_' . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Record', 'Date', 'What', 'Counted by the Balance Sheet', 'In the funds', 'Difference', 'Root cause', 'Explanation', 'Type', 'Flags', 'Review', 'Note']);
    foreach ($items as $i) { fputcsv($o, [$i['ref'], $i['date'], $i['what'], $i['bs'], $i['ledger'], $i['diff'], $i['cause_label'], $i['explain'], $i['kind'], implode(', ', $i['flags']), $i['review'], $i['review_note']]); }
    exit;
}
$page = max(1, (int) ($_GET['p'] ?? 1)); $per = 100; $total = count($items);
$show = array_slice($items, ($page - 1) * $per, $per);
$can = frc($conn, 'correct');
$funds = funds_all($conn);
$back = 'records.php?' . http_build_query(array_filter(['cause' => $cause, 'kind' => $kind, 'flag' => $flag, 'review' => $rv, 'q' => $q, 'p' => $page > 1 ? $page : null]));
$causes = []; foreach ($R['groups'] as $g) { $causes[$g['cause']] = $g['label'] . ' (' . $g['n'] . ')'; }
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fr_tabs($conn, 'records.php', 'Records behind the difference', '<a href="' . fr_e($back) . (strpos($back, '?') === strlen($back) - 1 ? '' : '&') . 'export=csv" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download"></i> Excel (CSV)</a>');
$csrf = fr_csrf_field();
// Corrections that fit each cause
$fits = function (array $i): array {
    switch ($i['cause']) {
        case 'sale_not_allocated': return ['post_missing'];
        case 'sale_invalid_in_funds': case 'fund_only_entry': case 'orphan_entries': case 'loan_fund_only': case 'inflow_other_fund': return ['reverse'];
        case 'fund_entry_not_counted': return ['reverse'];
        case 'income_no_fund': case 'expense_no_fund': return ['post_missing', 'exclude_tx', 'reclassify'];
        case 'loan_outside_funds': return ['exclude_tx', 'reclassify'];
        case 'amount_mismatch': return ['exclude_tx'];
        default: return [];
    }
};
$labels = ['post_missing' => 'Post the missing fund entries (valid record)', 'reverse' => 'Reverse these fund entries (no valid source)', 'exclude_tx' => 'Exclude: invalid test / migration record', 'reclassify' => 'Reclassify (valid, wrong category)'];
$recType = function ($t) { return ['tx' => 'transaction', 'mv' => 'movement'][$t] ?? $t; };
?>
<form class="d-flex flex-wrap gap-2 align-items-end mb-2">
    <div><label class="form-label small mb-0">Root cause</label><select name="cause" class="form-select form-select-sm"><option value="">All</option><?php foreach ($causes as $k => $l) { ?><option value="<?= fr_e($k); ?>" <?= $cause === $k ? 'selected' : ''; ?>><?= fr_e($l); ?></option><?php } ?></select></div>
    <div><label class="form-label small mb-0">Type</label><select name="kind" class="form-select form-select-sm"><option value="">All</option><option value="error" <?= $kind === 'error' ? 'selected' : ''; ?>>To correct</option><option value="timing" <?= $kind === 'timing' ? 'selected' : ''; ?>>Timing</option><option value="structural" <?= $kind === 'structural' ? 'selected' : ''; ?>>Rule</option></select></div>
    <div><label class="form-label small mb-0">Flag</label><select name="flag" class="form-select form-select-sm"><option value="">All</option><?php foreach (['before Aug 2026', 'looks like a test', 'loan before Oct 2026'] as $x) { ?><option <?= $flag === $x ? 'selected' : ''; ?>><?= $x; ?></option><?php } ?></select></div>
    <div><label class="form-label small mb-0">Review</label><select name="review" class="form-select form-select-sm"><option value="">All</option><?php foreach (FR_REVIEW as $x) { ?><option <?= $rv === $x ? 'selected' : ''; ?>><?= fr_e($x); ?></option><?php } ?></select></div>
    <div><label class="form-label small mb-0">Search</label><input name="q" value="<?= fr_e($q); ?>" class="form-control form-control-sm" style="width:150px"></div>
    <button class="btn btn-outline-primary btn-sm">Show</button>
    <div class="ms-auto small text-muted"><?= $total; ?> record(s) · difference <?= fr_money(array_sum(array_column($items, 'diff'))); ?></div>
</form>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm fr-tbl mb-0">
<thead><tr><th>Record</th><th>Date</th><th>What</th><th class="text-end">Balance Sheet</th><th class="text-end">Funds</th><th class="text-end">Difference</th><th style="min-width:260px">Why</th><th>Review</th><?php if ($can) { ?><th></th><?php } ?></tr></thead><tbody>
<?php foreach ($show as $n => $i) { $rt = $recType($i['record_type']); $acts = $fits($i); ?>
<tr><td class="text-nowrap"><?= $i['link'] ? '<a href="' . fr_e($i['link']) . '">' . fr_e($i['ref']) . '</a>' : fr_e($i['ref']); ?><div><?= fr_pill($i['kind']); ?></div></td>
    <td class="text-nowrap"><?= $i['date'] ? fr_e(date('d M Y', strtotime($i['date']))) : '—'; ?><?php foreach ($i['flags'] as $f) { ?><div><span class="fr-pill" style="background:#FFF4D6;color:#6B4E00"><?= fr_e($f); ?></span></div><?php } ?></td>
    <td><?= fr_e($i['what']); ?></td><td class="text-end"><?= number_format($i['bs'], 0); ?></td><td class="text-end"><?= number_format($i['ledger'], 0); ?></td><td class="text-end fw-semibold"><?= fr_amt($i['diff']); ?></td>
    <td><div class="fw-semibold"><?= fr_e($i['cause_label']); ?></div><?= fr_e($i['explain']); ?></td>
    <td><?= fr_pill($i['review']); ?><?= $i['review_note'] ? '<div class="text-muted">' . fr_e(mb_substr($i['review_note'], 0, 120)) . '</div>' : ''; ?></td>
    <?php if ($can) { ?><td class="text-nowrap"><button type="button" class="btn btn-sm btn-light border py-0" onclick="var r=document.getElementById('fx<?= $n; ?>');r.style.display=r.style.display==='none'?'':'none'">Review / correct</button></td><?php } ?></tr>
<?php if ($can) { ?><tr id="fx<?= $n; ?>" style="display:none;background:#F8F9FC"><td colspan="9"><div class="row g-3 py-1">
    <div class="col-lg-4"><form method="post" action="action.php"><?= $csrf; ?><input type="hidden" name="do" value="review"><input type="hidden" name="type" value="<?= fr_e($rt); ?>"><input type="hidden" name="id" value="<?= (int) $i['record_id']; ?>"><input type="hidden" name="back" value="<?= fr_e($back); ?>">
        <div class="fw-semibold small mb-1">Review</div><select name="status" class="form-select form-select-sm mb-1"><?php foreach (FR_REVIEW as $x) { ?><option <?= $i['review'] === $x ? 'selected' : ''; ?>><?= fr_e($x); ?></option><?php } ?></select>
        <input name="reason" class="form-control form-control-sm mb-1" placeholder="What you checked (receipt, statement, person asked…)" value="<?= fr_e($i['review_note']); ?>"><button class="btn btn-outline-primary btn-sm">Save review</button></form></div>
    <?php if ($acts) { ?><div class="col-lg-8"><form method="post" action="action.php" onsubmit="return confirm('This changes financial records. Continue?')"><?= $csrf; ?><input type="hidden" name="type" value="<?= fr_e($rt); ?>"><input type="hidden" name="id" value="<?= (int) $i['record_id']; ?>"><input type="hidden" name="back" value="<?= fr_e($back); ?>">
        <div class="fw-semibold small mb-1">Correct</div>
        <div class="d-flex flex-wrap gap-1 mb-1"><select name="do" class="form-select form-select-sm" style="width:auto"><?php foreach ($acts as $a) { ?><option value="<?= $a; ?>"><?= fr_e($labels[$a]); ?></option><?php } ?></select>
            <?php if (in_array('post_missing', $acts, true) && $i['cause'] === 'expense_no_fund') { ?><select name="fund_id" class="form-select form-select-sm" style="width:auto" title="Fund the expense was paid from (post missing only)"><?php foreach ($funds as $f) { ?><option value="<?= (int) $f['id']; ?>"><?= fr_e($f['name']); ?></option><?php } ?></select><?php } ?>
            <?php if (in_array('reclassify', $acts, true)) { ?><input name="category" class="form-control form-control-sm" style="width:150px" placeholder="New category (reclassify)" list="frcats"><?php } ?></div>
        <input name="reason" class="form-control form-control-sm mb-1" placeholder="Reason for the correction (at least 15 characters)">
        <input name="verification" class="form-control form-control-sm mb-1" placeholder="What you verified against (receipt, bank statement, loan contract, person…)">
        <div class="d-flex gap-1"><input name="confirm" class="form-control form-control-sm" style="width:170px" placeholder="Type CORRECT"><button class="btn btn-danger btn-sm">Make the correction</button></div>
        <div class="text-muted small mt-1">Nothing is erased: entries are reversed and the record stays in its history. Logged in the Corrections log.</div></form></div><?php } else { ?>
    <div class="col-lg-8 small text-muted align-self-center"><?= $i['kind'] === 'error' ? 'Investigate this record in its module (link on the left); record your finding in the review.' : 'Real money, correctly counted by the Balance Sheet: nothing to correct. The difference with the funds is explained.'; ?></div><?php } ?>
</div></td></tr><?php } ?>
<?php } ?>
<?php if (!$show) { ?><tr><td colspan="9" class="text-center text-muted py-4">No record: the Balance Sheet and the funds agree<?= $cause || $kind || $flag || $rv || $q ? ' for these filters' : ''; ?>.</td></tr><?php } ?>
</tbody></table></div></div>
<datalist id="frcats"><?php foreach (fr_rows($conn, 'SELECT DISTINCT category FROM transactions ORDER BY category') as $c) { ?><option value="<?= fr_e($c['category']); ?>"><?php } ?><option value="Loan Received"></datalist>
<?php if ($total > $per) { ?><div class="d-flex gap-2 mt-2 small"><?php for ($p = 1; $p <= ceil($total / $per); $p++) { ?><a href="<?= fr_e(preg_replace('/([?&])p=\d+&?/', '$1', $back) . (strpos($back, '?') === false ? '?' : '&') . 'p=' . $p); ?>" class="<?= $p === $page ? 'fw-bold' : ''; ?>"><?= $p; ?></a><?php } ?></div><?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>