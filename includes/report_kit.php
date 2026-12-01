<?php
/**
 * NEW FILE: includes/report_kit.php — PDF EXPORT and ANALYTICAL SUMMARY for any tabular report, on the shared report PDF
 * (report_pdf.php: RISE MOTIVE header, report title, selected period / filters / branch, generation date and the person who
 * generated it, page numbers, automatic pagination, totals).
 *
 *   rk_pdf($title, $filters, $cols, $rows, $totals, $notes, $file)  → PDF download / preview of the same rows as the screen
 *   rk_insights($cols, $rows, $opts)                                → HTML: key figures + a bar chart of the largest values
 *                                                                     (top 10) + a share-of-total line; a clear notice when there
 *                                                                     are too few records to read anything into the chart.
 * Figures come only from the rows already computed by the report (actual records); nothing is estimated.
 */
require_once __DIR__ . '/report_pdf.php';

/** Is a column a number column (by its values)? */
function rk_numeric_col(array $rows, int $c): bool
{
    $n = 0; $num = 0;
    foreach ($rows as $r) { $v = $r[$c] ?? null; if ($v === null || $v === '') { continue; } $n++; if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', $v))) { $num++; } }
    return $n > 0 && $num / $n >= 0.9;
}

/** A column of record numbers / references (DL000001, RM-REC-2026-0001…): not a useful grouping. */
function rk_ref_col(array $rows, int $c): bool
{
    $n = 0; $ref = 0;
    foreach (array_slice($rows, 0, 50) as $r) { $v = (string) ($r[$c] ?? ''); if ($v === '') { continue; } $n++; if (preg_match('/^[A-Z]{1,6}[-\/]?(\d{4}-)?\d{3,}$/', $v)) { $ref++; } }
    return $n > 0 && $ref / $n >= 0.8;
}

function rk_pdf(string $title, array $filters, array $cols, array $rows, ?array $totRow, array $notes, string $file): void
{
    $columns = []; $out = []; $totals = [];
    foreach ($cols as $i => $c) {
        $num = rk_numeric_col($rows, $i);
        $w = $num ? 9 : max(8, min(22, (int) round(array_sum(array_map(function ($r) use ($i) { return mb_strlen((string) ($r[$i] ?? '')); }, array_slice($rows, 0, 50))) / max(1, min(50, count($rows))) * 0.9 + 6)));
        $columns[] = ['key' => 'c' . $i, 'label' => $c, 'w' => $w, 'align' => $num ? 'R' : 'L', 'type' => $num ? (preg_match('/rate|%|score|rating|count|number|lines|delegations|days|qty|quantity/i', $c) ? 'text' : 'money') : 'text'];
    }
    foreach ($rows as $r) { $x = []; foreach ($cols as $i => $c) { $v = $r[$i] ?? ''; $x['c' . $i] = is_float($v) ? round($v, 2) : $v; } $out[] = $x; }
    if ($totRow) { foreach ($totRow as $i => $v) { if ($i > 0 && $v !== '' && $v !== null) { $totals['c' . $i] = $v; } } }
    $summary = [['Lines', number_format(count($rows))]];
    foreach ($totals as $k => $v) { $i = (int) substr($k, 1); if (count($summary) < 4 && is_numeric($v)) { $summary[] = [$cols[$i], number_format((float) $v, 0)]; } }
    $pdf = report_render_pdf(['title' => $title, 'filters' => $filters, 'summary' => $summary, 'columns' => $columns, 'rows' => $out, 'totals' => $totals, 'totals_label' => 'TOTAL', 'notes' => $notes]);
    while (ob_get_level()) { ob_end_clean(); }
    $pdf->Output(preg_replace('/[^A-Za-z0-9_-]+/', '-', strtolower($file)) . '.pdf', !empty($_GET['dl']) ? \Mpdf\Output\Destination::DOWNLOAD : \Mpdf\Output\Destination::INLINE);
    exit;
}

/**
 * Key figures and a chart from the report's own rows. $opts: label (column index of the names; default first text column),
 * value (column index; default the first money-like numeric column), title.
 */
function rk_insights(array $cols, array $rows, array $opts = []): string
{
    static $n = 0; $n++;
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $label = $opts['label'] ?? null; $value = $opts['value'] ?? null;
    // Group by a meaningful dimension (service, Tasker, employee, customer, category…) rather than a record number; measure money first.
    foreach (['/service|tasker|employee|staff|customer|category|product|branch|department|reason|source|type/i', '/./'] as $re) {
        foreach ($cols as $i => $c) { if ($label === null && preg_match($re, $c) && !rk_numeric_col($rows, $i) && !rk_ref_col($rows, $i)) { $label = $i; } }
    }
    foreach ($cols as $i => $c) { if ($label === null && !rk_numeric_col($rows, $i)) { $label = $i; } }
    foreach (['/revenue|amount|profit|paid|value|total|cost|balance|sales/i', '/./'] as $re) {
        foreach ($cols as $i => $c) { if ($value === null && preg_match($re, $c) && rk_numeric_col($rows, $i) && !preg_match('/^(id|no\.?|#)$/i', $c)) { $value = $i; } }
    }
    if (!$rows || $label === null || $value === null) { return ''; }
    $agg = [];
    foreach ($rows as $r) { $k = (string) ($r[$label] ?? '—'); $agg[$k] = ($agg[$k] ?? 0) + (float) ($r[$value] ?? 0); }
    arsort($agg);
    $total = array_sum($agg); $top = array_slice($agg, 0, 10, true);
    $first = array_key_first($agg);
    $share = $total != 0 && $first !== null ? round(100 * $agg[$first] / $total, 1) : null;
    $avg = count($rows) ? $total / count($rows) : 0;
    $h = '<div class="card border-0 shadow-sm mb-3"><div class="card-body py-2"><div class="d-flex flex-wrap gap-4 align-items-start">';
    $h .= '<div style="min-width:220px"><div class="fw-semibold small mb-1" style="color:#0B1A8C">Analytical summary</div>'
        . '<div class="small">Records: <b>' . number_format(count($rows)) . '</b> · groups: <b>' . number_format(count($agg)) . '</b></div>'
        . '<div class="small">Total ' . $e(mb_strtolower($cols[$value])) . ': <b>' . number_format($total, 0) . '</b> · average per record: <b>' . number_format($avg, 0) . '</b></div>'
        . ($share !== null ? '<div class="small">Largest: <b>' . $e($first) . '</b> (' . $share . '% of the total)</div>' : '');
    if (count($rows) < 3) { $h .= '<div class="small mt-1" style="color:#8A4B00">Few records for these filters: the chart shows them, but no trend can be read from so little data.</div>'; }
    $h .= '</div><div style="flex:1;min-width:280px;height:' . max(140, min(320, 26 * count($top) + 40)) . 'px;position:relative"><canvas id="rk' . $n . '" data-an-title="' . $e(($opts['title'] ?? 'Report') . ' — ' . $cols[$value]) . '"></canvas></div></div></div></div>';
    $h .= '<script>(function(){function go(){if(typeof Chart==="undefined"){return setTimeout(go,200);}new Chart(document.getElementById("rk' . $n . '"),{type:"bar",data:{labels:' . json_encode(array_map(function ($k) { return mb_strimwidth((string) $k, 0, 28, '…'); }, array_keys($top))) . ',datasets:[{label:' . json_encode($cols[$value]) . ',data:' . json_encode(array_values(array_map(function ($v) { return round($v, 2); }, $top))) . ',backgroundColor:"#1E2FE0"}]},options:{indexAxis:"y",maintainAspectRatio:false,plugins:{legend:{display:false},title:{display:true,text:' . json_encode('Largest ' . mb_strtolower($cols[$value]) . ' by ' . mb_strtolower($cols[$label]) . (count($agg) > 10 ? ' (top 10)' : '')) . '}},scales:{x:{beginAtZero:true}}}});}go();})();</script>';
    return $h;
}