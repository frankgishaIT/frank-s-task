<?php
/**
 * NEW FILE: includes/csv_xlsx.php — every existing "CSV" export can also be downloaded as a real Excel (.xlsx) file.
 * Loaded by includes/auth.php (so by every staff page). Only active when the link carries as=xlsx: the page runs
 * exactly as for its CSV export (same permissions, same query, same rows) and the CSV it writes is turned into an
 * Excel workbook just before it is sent (numbers as numbers, header row frozen and filterable, title and date on top).
 * The "Excel" buttons next to the CSV links are added by includes/export_kit.php.
 * If the page sends no CSV (or has already sent its output), nothing is changed.
 */
if (($_GET['as'] ?? '') === 'xlsx' && PHP_SAPI !== 'cli' && !defined('RM_CSV_XLSX')) {
    define('RM_CSV_XLSX', 1);
    ob_start();
    register_shutdown_function(function () {
        if (headers_sent()) { return; }
        $isCsv = false; $name = 'export';
        foreach (headers_list() as $h) {
            if (stripos($h, 'Content-Type:') === 0 && preg_match('#text/csv|application/csv|vnd\.ms-excel#i', $h)) { $isCsv = true; }
            if (stripos($h, 'Content-Disposition:') === 0 && preg_match('/filename="?([^";]+)/i', $h, $m)) { $name = preg_replace('/\.(csv|xls)$/i', '', trim($m[1])); }
        }
        if (!$isCsv) { return; }
        $csv = '';
        while (ob_get_level()) { $csv = ob_get_clean() . $csv; }
        if (strncmp($csv, "\xEF\xBB\xBF", 3) === 0) { $csv = substr($csv, 3); }
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $csv); rewind($fh);
        $sep = substr_count(strtok($csv, "\n") ?: '', ';') > substr_count(strtok($csv, "\n") ?: '', ',') ? ';' : ',';
        $rows = [];
        while (($r = fgetcsv($fh, 0, $sep, '"', '\\')) !== false) { if ($r !== [null]) { $rows[] = $r; } }
        fclose($fh);
        if (!$rows) { echo $csv; return; }
        // The header is the first line with the full number of columns; shorter lines above it are titles / filters.
        $max = max(array_map('count', $rows)); $hi = 0;
        foreach ($rows as $i => $r) { if (count($r) === $max) { $hi = $i; break; } }
        $filters = [];
        foreach (array_slice($rows, 0, $hi) as $r) { $r = array_values(array_filter($r, function ($v) { return trim((string) $v) !== ''; })); if ($r) { $filters[] = [(string) $r[0], implode(' ', array_slice($r, 1))]; } }
        $data = array_slice($rows, $hi + 1); $foot = [];
        while ($data && preg_match('/^(total|totals|grand total|overall)\b/i', trim((string) ($data[count($data) - 1][0] ?? '')))) { array_unshift($foot, array_pop($data)); }
        $title = ucwords(trim(preg_replace('/[-_]+/', ' ', preg_replace('/[-_]?\d{4}-?\d{2}-?\d{2}.*$/', '', $name)))) ?: 'Export';
        require_once __DIR__ . '/report_pdf.php';
        require_once __DIR__ . '/xlsx_writer.php';
        header_remove('Content-Length');
        xw_send($name . '.xlsx', [xw_table_sheet($title, array_map(function ($f) { return [rtrim($f[0], ':'), $f[1]]; }, $filters), $rows[$hi], $data, $foot)]);
    });
}