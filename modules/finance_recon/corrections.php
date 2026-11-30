<?php
/**
 * NEW FILE: modules/finance_recon/corrections.php — CORRECTIONS LOG (spec 5.5): every financial correction with the
 * original reference, original and corrected amount / classification, reason, what was verified, user, date and time,
 * reports affected, and Balance Sheet / fund cash before and after. Also lists invalid legacy / test records removed
 * from active reporting with their audit references (spec 7.3 item 4). Export to Excel (CSV).
 */
require __DIR__ . '/common.php';
fr_require($conn, 'view');
$rows = fr_rows($conn, 'SELECT c.*, u.names FROM fr_corrections c LEFT JOIN users u ON u.id = c.user_id ORDER BY c.id DESC');
$kinds = ['reverse' => 'Fund entries reversed', 'exclude_tx' => 'Invalid transaction excluded', 'exclude_loan' => 'Invalid loan removed', 'reclassify' => 'Reclassified', 'post_missing' => 'Missing fund entries posted'];
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="financial_corrections_' . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w');
    fputcsv($o, ['Correction', 'Date and time', 'User', 'Correction type', 'Original reference', 'Original', 'Corrected', 'Reason', 'Verified against', 'Reports affected', 'BS cash before', 'BS cash after', 'Funds before', 'Funds after']);
    foreach (array_reverse($rows) as $c) { fputcsv($o, ['FR-' . str_pad((string) $c['id'], 5, '0', STR_PAD_LEFT), $c['created_at'], $c['names'], $kinds[$c['kind']] ?? $c['kind'], $c['record_ref'], $c['original'], $c['corrected'], $c['reason'], $c['verification'], $c['affected'], $c['cash_before'], $c['cash_after'], $c['ledger_before'], $c['ledger_after']]); }
    exit;
}
$fmt = function (string $json): string {
    $d = json_decode($json, true);
    if (!is_array($d)) { return fr_e($json); }
    $out = [];
    foreach ($d as $k => $v) { if (is_array($v)) { $v = count($v) . ' item(s)'; } $out[] = '<span class="text-muted">' . fr_e(str_replace('_', ' ', $k)) . ':</span> ' . fr_e(is_float($v) ? number_format($v, 2) : (string) $v); }
    return implode('<br>', $out);
};
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
fr_tabs($conn, 'corrections.php', 'Corrections log', '<a href="?export=csv" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download"></i> Excel (CSV)</a>');
?>
<div class="small text-muted mb-2">Every correction made from Financial Reconciliation. Removed loans also keep their full snapshot in <a href="../transactions/record_deletions.php">Record Deletions</a>; transactions keep their history in the transactions audit.</div>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm fr-tbl mb-0">
<thead><tr><th>Correction</th><th>When / who</th><th>Record</th><th>Original</th><th>Corrected</th><th style="min-width:220px">Reason · verified against</th><th>Reports affected</th><th class="text-end">BS cash before → after</th></tr></thead><tbody>
<?php foreach ($rows as $c) { ?>
<tr><td class="text-nowrap fw-semibold">FR-<?= str_pad((string) $c['id'], 5, '0', STR_PAD_LEFT); ?><div class="fw-normal"><?= fr_e($kinds[$c['kind']] ?? $c['kind']); ?></div></td>
    <td class="text-nowrap"><?= fr_e(date('d M Y H:i', strtotime($c['created_at']))); ?><div class="text-muted"><?= fr_e($c['names'] ?: '—'); ?></div></td><td class="text-nowrap"><?= fr_e($c['record_ref']); ?></td>
    <td><?= $fmt($c['original']); ?></td><td><?= $fmt($c['corrected']); ?></td><td><?= fr_e($c['reason']); ?><div class="text-muted">Verified: <?= fr_e($c['verification']); ?></div></td><td><?= fr_e($c['affected']); ?></td>
    <td class="text-end text-nowrap"><?= number_format((float) $c['cash_before'], 0); ?> → <b><?= number_format((float) $c['cash_after'], 0); ?></b><div class="text-muted">funds <?= number_format((float) $c['ledger_before'], 0); ?> → <?= number_format((float) $c['ledger_after'], 0); ?></div></td></tr>
<?php } ?>
<?php if (!$rows) { ?><tr><td colspan="8" class="text-center text-muted py-4">No correction yet.</td></tr><?php } ?>
</tbody></table></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>