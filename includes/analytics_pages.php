<?php
/**
 * NEW FILE (spec 21, Task 3): includes/analytics_pages.php — SHARED PIECES OF THE MODULE ANALYTICS PAGES
 * (Purchase Orders, Payroll, Funds, Financial Accounts, Finance, Market Insights).
 *
 *   ap_period()        the period of the page: ?from / ?to, or a preset (?p=this_month, 3m, 6m, 12m, ytd, last_year).
 *   ap_head()          title, subtitle and links to the module's own pages.
 *   ap_filters()       the filter bar: preset buttons, from / to and the page's own selects.
 *   ap_tiles()         the key figures (read by the Report export as tiles).
 *   ap_table()         a table card (read by the Report export, Excel button added by the export kit).
 *   ap_js()            Chart.js helpers: apBar, apHBar, apLine, apDonut (money or plain numbers, white background).
 * Every page gets "Report: PDF · PNG · JPG" beside its title (includes/export_kit.php), every chart PNG / JPG and every
 * table Excel. Figures are read from the system records each time the page opens.
 */
require_once __DIR__ . '/analytics_ui.php';

function ap_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function ap_money($v): string { return 'RWF ' . number_format((float) $v, 0); }

/** [from, to, preset, label] */
function ap_period(string $default = '6m'): array
{
    $t = date('Y-m-d'); $p = (string) ($_GET['p'] ?? '');
    $d = function ($k) { $v = (string) ($_GET[$k] ?? ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : ''; };
    $f = $d('from'); $to = $d('to');
    if ($p === '' && ($f !== '' || $to !== '')) { $p = 'custom'; }
    if ($p === '') { $p = $default; }
    $presets = ap_presets();
    if ($p === 'custom') { $f = $f ?: date('Y-m-01'); $to = $to ?: $t; if ($to < $f) { [$f, $to] = [$to, $f]; } return [$f, $to, 'custom', date('d M Y', strtotime($f)) . ' – ' . date('d M Y', strtotime($to))]; }
    if (!isset($presets[$p])) { $p = $default; }
    switch ($p) {
        case 'this_month': $f = date('Y-m-01'); break;
        case '3m': $f = date('Y-m-01', strtotime('-2 months', strtotime(date('Y-m-01')))); break;
        case '6m': $f = date('Y-m-01', strtotime('-5 months', strtotime(date('Y-m-01')))); break;
        case '12m': $f = date('Y-m-01', strtotime('-11 months', strtotime(date('Y-m-01')))); break;
        case 'ytd': $f = date('Y-01-01'); break;
        case 'last_year': $f = (date('Y') - 1) . '-01-01'; $t = (date('Y') - 1) . '-12-31'; break;
    }
    return [$f, $t, $p, $presets[$p] . ' (' . date('d M Y', strtotime($f)) . ' – ' . date('d M Y', strtotime($t)) . ')'];
}
function ap_presets(): array { return ['this_month' => 'This month', '3m' => 'Last 3 months', '6m' => 'Last 6 months', '12m' => 'Last 12 months', 'ytd' => 'This year', 'last_year' => 'Last year']; }

/** The same span just before [from, to] (for "compared with the previous period"). */
function ap_previous(string $from, string $to): array
{
    $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
    $pt = date('Y-m-d', strtotime($from . ' -1 day')); $pf = date('Y-m-d', strtotime($pt . ' -' . ($days - 1) . ' days'));
    return [$pf, $pt];
}
/** "+12% vs previous period" */
function ap_change(float $now, float $before): string
{
    if (abs($before) < 0.005) { return $now > 0 ? 'none in the previous period' : 'same as the previous period'; }
    $c = round(($now - $before) / abs($before) * 100, 1);
    return ($c > 0 ? '+' : '') . $c . '% vs previous period';
}

function ap_head(string $title, string $sub, array $links = []): void
{
    echo '<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2"><div><h2 class="mb-0">' . ap_e($title) . '</h2><div class="small text-muted">' . $sub . '</div></div><div class="d-flex flex-wrap gap-1">';
    foreach ($links as [$href, $label]) { echo '<a href="' . ap_e($href) . '" class="btn btn-sm btn-outline-secondary">' . ap_e($label) . '</a>'; }
    echo '</div></div>';
}

/** $extra: HTML of the page's own filter fields (each in a col). */
function ap_filters(array $per, string $extra = ''): void
{
    $keep = $_GET; unset($keep['p'], $keep['from'], $keep['to']);
    echo '<div class="d-flex flex-wrap gap-1 mb-2 small">';
    foreach (ap_presets() as $k => $l) { echo '<a class="btn btn-sm ' . ($per[2] === $k ? 'btn-primary' : 'btn-light border') . '" href="?' . ap_e(http_build_query($keep + ['p' => $k])) . '">' . ap_e($l) . '</a>'; }
    echo '</div><form method="get" class="row g-2 align-items-end mb-2 small">';
    echo '<div class="col-6 col-md-3 col-xl-2"><label class="form-label mb-0" for="apFrom">From</label><input id="apFrom" type="date" name="from" value="' . ap_e($per[0]) . '" class="form-control form-control-sm"></div>';
    echo '<div class="col-6 col-md-3 col-xl-2"><label class="form-label mb-0" for="apTo">To</label><input id="apTo" type="date" name="to" value="' . ap_e($per[1]) . '" class="form-control form-control-sm"></div>';
    echo $extra . '<div class="col-12 col-md-auto d-flex gap-1"><button class="btn btn-sm btn-primary">Show</button><a href="?" class="btn btn-sm btn-outline-secondary">Reset</a></div></form>';
    echo '<div class="small text-muted mb-3">Period: <strong>' . ap_e($per[3]) . '</strong></div>';
}
function ap_select(string $name, string $label, array $options, string $value, string $all = 'All'): string
{
    $h = '<div class="col-6 col-md-3 col-xl-2"><label class="form-label mb-0" for="ap_' . ap_e($name) . '">' . ap_e($label) . '</label><select id="ap_' . ap_e($name) . '" name="' . ap_e($name) . '" class="form-select form-select-sm"><option value="">' . ap_e($all) . '</option>';
    foreach ($options as $k => $l) { $h .= '<option value="' . ap_e($k) . '"' . ((string) $k === $value ? ' selected' : '') . '>' . ap_e($l) . '</option>'; }
    return $h . '</select></div>';
}

/** $tiles: [[label, value, note, link?], …] */
function ap_tiles(array $tiles): void
{
    echo '<div class="row g-2 mb-3 ek-figs">';
    foreach ($tiles as $t) {
        $href = $t[3] ?? '';   // (spec 22) a tile can open the records behind its figure
        echo '<div class="col-6 col-md-4 col-xl-3 col-xxl">' . ($href ? '<a href="' . ap_e($href) . '" class="text-decoration-none text-reset ap-tile-link" title="Open the records behind this figure">' : '') . '<div class="card border-0 shadow-sm h-100 stat-card"><div class="card-body py-2 px-3"><div class="small text-muted stat-label">' . ap_e($t[0]) . '</div><div class="fw-bold stat-value" style="font-size:1.05rem">' . ap_e($t[1]) . '</div>'
            . (!empty($t[2]) ? '<div class="text-muted" style="font-size:11px">' . ap_e($t[2]) . '</div>' : '') . '</div></div>' . ($href ? '</a>' : '') . '</div>';
    }
    echo '</div><style>.ap-tile-link .card{transition:box-shadow .15s}.ap-tile-link:hover .card{box-shadow:0 4px 14px rgba(30,47,224,.14)!important}</style>';
}

/** $t: ['title' => …, 'columns' => […], 'rows' => [[…]], 'note' => '', 'foot' => […] ] */
function ap_table(array $t): void
{
    echo '<div class="card border-0 shadow-sm h-100"><div class="card-body"><h6 class="mb-2">' . ap_e($t['title']) . '</h6>';
    if (!$t['rows']) { echo '<div class="small text-muted">None in this period.</div></div></div>'; return; }
    echo '<div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr>';
    foreach ($t['columns'] as $i => $c) { echo '<th class="text-nowrap' . (!empty($t['num'][$i]) ? ' text-end' : '') . '">' . ap_e($c) . '</th>'; }
    echo '</tr></thead><tbody>';
    foreach ($t['rows'] as $r) { echo '<tr>'; foreach (array_values($r) as $i => $c) { echo '<td' . (!empty($t['num'][$i]) ? ' class="text-end text-nowrap"' : '') . '>' . (is_array($c) ? '<a href="' . ap_e($c[1]) . '">' . ap_e($c[0]) . '</a>' : ap_e($c)) . '</td>'; } echo '</tr>'; }   // (spec 22) a cell [text, link] opens the record
    echo '</tbody>';
    if (!empty($t['foot'])) { echo '<tfoot><tr class="fw-bold">'; foreach (array_values($t['foot']) as $i => $c) { echo '<td' . (!empty($t['num'][$i]) ? ' class="text-end text-nowrap"' : '') . '>' . ap_e($c) . '</td>'; } echo '</tr></tfoot>'; }
    echo '</table></div>' . (!empty($t['note']) ? '<div class="small text-muted mt-1">' . ap_e($t['note']) . '</div>' : '') . '</div></div>';
}

function ap_js(): void
{
    an_js();
    ?>
<script>
(function () {
    var C = ['#1E2FE0', '#0FA968', '#7C5CE0', '#159AA8', '#E8590C', '#E24B4A', '#0B1A8C', '#5B6275', '#2E86DE', '#A0468C'];
    function fmt(v, unit) { return unit === 'rwf' ? Number(v).toLocaleString('en-US') : (unit === 'pct' ? v + '%' : Number(v).toLocaleString('en-US')); }
    function tip(unit) { return { callbacks: { label: function (c) { var v = c.chart.options.indexAxis === 'y' ? c.parsed.x : (c.parsed.y !== undefined ? c.parsed.y : c.parsed); return (c.dataset.label ? c.dataset.label + ': ' : (c.label ? c.label + ': ' : '')) + (String(unit).indexOf('rwf') === 0 ? 'RWF ' : '') + fmt(v, unit); } } }; }
    function el(id) { return document.getElementById(id); }
    function ok() { return typeof Chart !== 'undefined'; }
    /* sets: [[label, values], …] */
    window.apBar = function (id, labels, sets, unit, stacked) {
        if (!ok() || !el(id)) { return; }
        new Chart(el(id), { type: 'bar', data: { labels: labels, datasets: sets.map(function (s, i) { return { label: s[0], data: s[1], backgroundColor: s[2] || C[i % C.length], borderRadius: 4 }; }) },
            options: { maintainAspectRatio: false, plugins: { legend: { display: sets.length > 1, position: 'bottom' }, tooltip: tip(unit) },
                scales: { x: { stacked: !!stacked }, y: { stacked: !!stacked, beginAtZero: true, ticks: { callback: function (v) { return fmt(v, unit); } } } } } });
    };
    window.apHBar = function (id, labels, data, unit, color) {
        if (!ok() || !el(id)) { return; }
        new Chart(el(id), { type: 'bar', data: { labels: labels, datasets: [{ data: data, backgroundColor: color || C[0], borderRadius: 4 }] },
            options: { indexAxis: 'y', maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: tip(unit) },
                scales: { x: { beginAtZero: true, ticks: { callback: function (v) { return fmt(v, unit); } } }, y: { ticks: { autoSkip: false } } } } });
    };
    window.apLine = function (id, labels, sets, unit) {
        if (!ok() || !el(id)) { return; }
        new Chart(el(id), { type: 'line', data: { labels: labels, datasets: sets.map(function (s, i) { return { label: s[0], data: s[1], borderColor: s[2] || C[i % C.length], backgroundColor: s[2] || C[i % C.length], tension: .25, pointRadius: 3, fill: false }; }) },
            options: { maintainAspectRatio: false, plugins: { legend: { display: sets.length > 1, position: 'bottom' }, tooltip: tip(unit) },
                scales: { y: { beginAtZero: unit !== 'rwf-signed', ticks: { callback: function (v) { return fmt(v, unit); } } } } } });
    };
    window.apDonut = function (id, labels, data, unit) {
        if (!ok() || !el(id)) { return; }
        new Chart(el(id), { type: 'doughnut', data: { labels: labels, datasets: [{ data: data, backgroundColor: labels.map(function (l, i) { return C[i % C.length]; }) }] },
            options: { maintainAspectRatio: false, plugins: { legend: { position: 'bottom' }, tooltip: tip(unit) } } });
    };
})();
</script>
    <?php
}