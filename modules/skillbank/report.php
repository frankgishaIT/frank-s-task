<?php
/**
 * NEW FILE: modules/skillbank/report.php — ONE EMPLOYEE PERFORMANCE REPORT (weekly or monthly), with ?pdf=1 for the PDF.
 * Private: the employee and skillbank.reports. Supervisors add context and may exclude a dimension for a documented reason
 * (the report is then recalculated; the earlier version is noted in the history).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_perf.php';
sb_require($conn, 'view');
sbp_ensure($conn);
$r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM sb_perf_reports WHERE id = ' . (int) ($_GET['id'] ?? 0)));
if (!$r) { sb_go('performance.php', 'error', 'Report not found.'); }
$own = (int) $r['user_id'] === $SB_ME;
$mgr = sbc($conn, 'reports');
if (!$own && !$mgr) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
if ($own && !$r['seen_at']) { mysqli_query($conn, "UPDATE sb_perf_reports SET seen_at = '" . date('Y-m-d H:i:s') . "' WHERE id = " . (int) $r['id']); }
$d = json_decode((string) $r['data'], true) ?: [];
$f = $d['facts'] ?? []; $sc = $d['score'] ?? ['dims' => [], 'missing' => []]; $g = $d['guidance'] ?? [];
$type = $r['period_type'];
$label = sbp_period_label($type, $r['period_start'], $r['period_end']);
$ctx = mysqli_fetch_all(mysqli_query($conn, 'SELECT c.*, u.names FROM sb_perf_context c LEFT JOIN users u ON u.id = c.user_id WHERE c.report_id = ' . (int) $r['id'] . ' ORDER BY c.id'), MYSQLI_ASSOC);
$stateTxt = ['scored' => '', 'na' => 'not applicable to this role', 'nodata' => 'no data — not counted', 'excluded' => 'excluded by supervisor'];
$prev = $d['previous'] ?? null;
$trend = $prev && $prev['score'] !== null && $r['score'] !== null ? round((float) $r['score'] - (float) $prev['score'], 1) : null;

if (isset($_GET['pdf'])) {
    require_once __DIR__ . '/../../includes/report_pdf.php';
    $rows = [];
    foreach (SBP_DIMS as $k => $l) { $x = $sc['dims'][$k] ?? null; if (!$x) { continue; } $rows[] = ['dim' => $l, 'score' => $x['state'] === 'scored' ? number_format((float) $x['score'], 0) : '—', 'weight' => $x['weight'] > 0 ? (int) $x['weight'] . '%' : '—', 'basis' => $x['why'] . ($stateTxt[$x['state']] ? ' (' . $stateTxt[$x['state']] . ')' : '')]; }
    $notes = [];
    foreach (['maintain' => 'Strengths — keep doing', 'improve' => 'Areas to improve', 'avoid' => 'What to avoid', 'actions' => 'Recommended actions for the next ' . ($type === 'weekly' ? 'week' : 'month')] as $k => $t) {
        if (!empty($g[$k])) { $notes[] = $t . ': ' . implode(' · ', $g[$k]); }
    }
    if (!empty($sc['missing'])) { $notes[] = 'Missing data (not counted): ' . implode('; ', $sc['missing']); }
    if (!empty($sc['low_confidence'])) { $notes[] = 'Low data confidence: ' . implode('; ', $sc['low_confidence']) . '.'; }
    foreach ($ctx as $c) { $notes[] = 'Supervisor context (' . $c['names'] . '): ' . $c['note']; }
    $notes[] = 'This report is a performance-management tool. It is never by itself a decision about employment, pay or discipline.';
    $report = ['title' => ucfirst($type) . ' Performance Report', 'filters' => [['Employee', $d['employee']['name'] ?? ''], ['Department', $d['employee']['department'] ?? '—'], ['Period', $label], ['Scoring profile', $d['profile'] ?? '']],
        'summary' => [['Overall score', $r['score'] !== null ? number_format((float) $r['score'], 0) . ' / 100' : 'Not enough data'], ['Status', $r['status_label'] ?? 'Not enough data'], ['Previous period', $prev && $prev['score'] !== null ? number_format((float) $prev['score'], 0) : '—']],
        'columns' => [['key' => 'dim', 'label' => 'Dimension', 'w' => 26, 'align' => 'L'], ['key' => 'score', 'label' => 'Score', 'w' => 10, 'align' => 'R'], ['key' => 'weight', 'label' => 'Weight', 'w' => 10, 'align' => 'R'], ['key' => 'basis', 'label' => 'Basis (from the records)', 'w' => 54, 'align' => 'L']],
        'rows' => $rows, 'notes' => $notes];
    $pdf = report_render_pdf($report);
    while (ob_get_level()) { ob_end_clean(); }
    sb_log($conn, $SB_ME, 'employee', (int) $r['user_id'], null, 'Performance report downloaded (PDF)', $label);
    $pdf->Output('performance-' . $type . '-' . $r['period_start'] . '.pdf', \Mpdf\Output\Destination::DOWNLOAD);
    exit;
}

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'performance.php', ucfirst($type) . ' performance report', ($d['employee']['name'] ?? '') . ' · ' . $label);
$list = function (array $items, string $empty) { if (!$items) { return '<div class="sb-muted">' . $empty . '</div>'; } $h = '<ul class="small mb-0 ps-3">'; foreach ($items as $i) { $h .= '<li>' . sb_e($i) . '</li>'; } return $h . '</ul>'; };
?>
<div class="mb-2 d-flex gap-2 align-items-center"><a href="performance.php?type=<?= $type; ?>" class="small text-decoration-none">← Performance reports</a>
    <a href="?id=<?= (int) $r['id']; ?>&pdf=1" class="btn btn-outline-primary btn-sm py-0 ms-auto"><i class="bi bi-file-earmark-pdf"></i> PDF</a></div>
<div class="row g-3">
<div class="col-xl-8">
<div class="sb-card d-flex flex-wrap gap-4 align-items-center">
    <div class="text-center"><div style="font-size:2.6rem;font-weight:800;color:#0B1A8C;line-height:1"><?= $r['score'] !== null ? number_format((float) $r['score'], 0) : '—'; ?></div><div class="sb-muted">overall / 100</div></div>
    <div><div><?= sbp_pill($r['status_label']); ?></div>
        <div class="small mt-1"><?= $trend !== null ? ($trend >= 0 ? '▲ ' : '▼ ') . abs($trend) . ' compared with the previous ' . ($type === 'weekly' ? 'week' : 'month') . ' (' . number_format((float) $prev['score'], 0) . ')' : 'No previous report to compare.'; ?></div>
        <div class="sb-muted">Profile: <?= sb_e($d['profile'] ?? ''); ?> · <?= sb_e($d['employee']['department'] ?? ''); ?> · generated <?= date('d M Y H:i', strtotime($r['generated_at'])); ?><?= (int) $r['version'] > 1 ? ' (version ' . (int) $r['version'] . ')' : ''; ?></div></div>
</div>
<?php if (!empty($d['sustained_risk'])) { ?><div class="alert alert-warning small py-2">Three consecutive reports below 50: <b>management review recommended</b>. This is an indicator for a supportive review with the supervisor and a defined improvement period — not an employment decision.</div><?php } ?>
<?php if (!empty($sc['low_confidence'])) { ?><div class="alert alert-light border small py-2"><b>Low data confidence:</b> <?= sb_e(implode('; ', $sc['low_confidence'])); ?>. Read the score with care; the supervisor can add context.</div><?php } ?>
<?php if (!empty($sc['missing'])) { ?><div class="alert alert-light border small py-2"><b>Missing data — not counted against the employee:</b> <?= sb_e(implode('; ', $sc['missing'])); ?></div><?php } ?>
<div class="sb-card"><h6>How the score was calculated</h6>
<table class="table sb-tbl mb-0"><tr><th>Dimension</th><th class="text-end">Score</th><th class="text-end">Weight</th><th>Basis (from the records)</th></tr>
<?php foreach (SBP_DIMS as $k => $l) { $x = $sc['dims'][$k] ?? null; if (!$x) { continue; } ?>
    <tr class="<?= $x['state'] !== 'scored' ? 'text-muted' : ''; ?>"><td><?= sb_e($l); ?></td><td class="text-end fw-bold"><?= $x['state'] === 'scored' ? number_format((float) $x['score'], 0) : '—'; ?></td>
        <td class="text-end"><?= $x['weight'] > 0 ? (int) $x['weight'] . '%' : '—'; ?></td><td class="small"><?= sb_e($x['why']); ?><?= $stateTxt[$x['state']] ? ' <i>(' . $stateTxt[$x['state']] . ')</i>' : ''; ?></td></tr>
<?php } ?></table>
<div class="sb-legend mt-1">Overall = weighted average of the scored dimensions (weights of the "<?= sb_e($d['profile'] ?? ''); ?>" profile). Thresholds: 80 Performing Well · 65 Meeting Expectations · 50 Needs Improvement.</div>
</div>
<div class="row g-3">
    <div class="col-md-6"><div class="sb-card h-100"><h6 style="color:#0A6B43">Strengths — keep doing</h6><?= $list($g['maintain'] ?? [], 'Nothing specific recorded.'); ?></div></div>
    <div class="col-md-6"><div class="sb-card h-100"><h6 style="color:#8A4B00">Areas to improve</h6><?= $list($g['improve'] ?? [], 'Nothing specific.'); ?></div></div>
    <div class="col-md-6"><div class="sb-card h-100"><h6 style="color:#9B1C1C">What to avoid</h6><?= $list($g['avoid'] ?? [], 'Nothing to flag.'); ?></div></div>
    <div class="col-md-6"><div class="sb-card h-100"><h6>Recommended actions for next <?= $type === 'weekly' ? 'week' : 'month'; ?></h6><?= $list($g['actions'] ?? [], 'Keep the same standard.'); ?></div></div>
</div>
</div>
<div class="col-xl-4">
<div class="sb-card"><h6>Details</h6><div class="small">
    <div><b>Attendance:</b> <?= (int) ($f['attendance']['present'] ?? 0); ?> present · <?= (int) ($f['attendance']['late'] ?? 0); ?> late · <?= (int) ($f['attendance']['absent'] ?? 0); ?> absent · <?= (int) ($f['attendance']['leave_days'] ?? 0); ?> leave day(s)</div>
    <div><b>Tasks:</b> <?= (int) ($f['tasks']['done'] ?? 0); ?>/<?= (int) ($f['tasks']['due'] ?? 0); ?> done · <?= (int) ($f['tasks']['on_time'] ?? 0); ?> on time · <?= (int) ($f['tasks']['overdue_open'] ?? 0); ?> overdue</div>
    <div><b>Sales:</b> RWF <?= number_format((float) ($f['sales']['amount'] ?? 0), 0); ?> (<?= (int) ($f['sales']['count'] ?? 0); ?>) · <b>new customers:</b> <?= (int) ($f['customers'] ?? 0); ?></div>
    <?php foreach (($f['kpi']['items'] ?? []) as $k) { ?><div><b>KPI</b> <?= sb_e($k['name']); ?>: <?= $k['achievement'] !== null ? $k['achievement'] . '%' : 'no result'; ?></div><?php } ?>
    <?php if (!empty($f['skills']['demonstrated'])) { ?><div><b>Skills used:</b> <?= sb_e(implode(', ', array_map(function ($id, $n) use ($f) { return ($f['skills']['demonstrated_names'][$id] ?? '#' . $id) . ' ×' . $n; }, array_keys($f['skills']['demonstrated']), $f['skills']['demonstrated']))); ?></div><?php } ?>
</div></div>
<div class="sb-card"><h6>Supervisor context</h6>
<?php if (!$ctx) { ?><div class="sb-muted mb-1">None.</div><?php } ?>
<?php foreach ($ctx as $c) { ?><div class="small border-bottom py-1"><?= $c['exclude'] ? '<b>Excluded ' . sb_e(SBP_DIMS[$c['dimension']] ?? $c['dimension']) . ':</b> ' : ''; ?><?= sb_e($c['note']); ?><div class="sb-muted"><?= sb_e($c['names']); ?> · <?= date('d M Y', strtotime($c['created_at'])); ?></div></div><?php } ?>
<?php if ($mgr && !$own) { ?>
<form method="post" action="action.php" class="sb-form mt-2"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="perf_context"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>">
    <div class="mb-1"><label>Context or correction *</label><textarea name="note" class="form-control" rows="2" required maxlength="1500" placeholder="e.g. field mission to Huye 3 days; tasks re-planned"></textarea></div>
    <div class="mb-1"><label>Exclude a dimension for this period (optional)</label><select name="dimension" class="form-select"><option value="">— keep all</option><?php foreach (SBP_DIMS as $k => $l) { ?><option value="<?= $k; ?>"><?= sb_e($l); ?></option><?php } ?></select></div>
    <button class="btn btn-outline-primary btn-sm">Save &amp; recalculate</button></form>
<?php } ?>
</div>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>