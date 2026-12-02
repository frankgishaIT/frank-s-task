<?php
/**
 * NEW FILE: includes/xlsx_writer.php — real Excel (.xlsx) files for every report, with no extra library.
 * Builds the Office Open XML workbook and its zip container in PHP (works without the zip extension).
 *
 *   xw_report_sheet($report)           → a sheet from a shared report array (report_pdf.php shape): company line, title,
 *                                         filters, key figures, header row, data rows, totals row, notes
 *   xw_table_sheet($title, $filters, $head, $rows, $foot)  → a sheet from plain text rows (on-screen tables)
 *   xw_build([$sheet, ...])            → the .xlsx bytes
 *   xw_send($filename, [$sheet, ...])  → clears any output and downloads the file
 *
 * Numbers stay numbers (sum / sort / filter in Excel); amounts get 2 decimals with thousands separators, percentages a % format.
 * Phone numbers, references and codes with leading zeros stay text. The header row is frozen and has an auto-filter.
 */

const XW_S_TEXT = 0, XW_S_HEAD = 1, XW_S_MONEY = 2, XW_S_INT = 3, XW_S_BOLD = 4, XW_S_TMONEY = 5, XW_S_TITLE = 6, XW_S_MUTED = 7, XW_S_PCT = 8, XW_S_TINT = 9, XW_S_TPCT = 10, XW_S_TTEXT = 11, XW_S_PLAIN = 12;

/** Reads an on-screen value as a number: [value, style] or null when it must stay text. */
function xw_number($v, bool $total = false): ?array
{
    if (is_int($v)) { return [$v, $total ? XW_S_TINT : XW_S_INT]; }
    if (is_float($v)) { return [$v, $total ? XW_S_TMONEY : XW_S_MONEY]; }
    $s = trim(str_replace(["\xC2\xA0", '−'], [' ', '-'], (string) $v));
    if ($s === '' || strlen($s) > 30) { return null; }
    $pct = false;
    if (substr($s, -1) === '%') { $pct = true; $s = rtrim(substr($s, 0, -1)); }
    $s = preg_replace('/^(RWF|FRW|Rwf|USD|\$)\s*/', '', $s);
    $s = preg_replace('/\s*(RWF|FRW)$/', '', $s);
    if (preg_match('/^\((.+)\)$/', $s, $m)) { $s = '-' . $m[1]; }              // (1,200) = -1,200
    if (!preg_match('/^[-+]?(\d{1,3}(,\d{3})+|\d+)(\.\d+)?$/', $s)) { return null; }
    $plain = str_replace([',', '+'], '', $s);
    $digits = ltrim($plain, '-');
    if (strpos($s, ',') === false && strpos($digits, '.') === false && (strlen($digits) > 11 || ($digits[0] === '0' && strlen($digits) > 1))) {
        return null;                                                             // phone, account or code: keep as typed
    }
    $n = (float) $plain;
    if ($pct) { return [$n / 100, $total ? XW_S_TPCT : XW_S_PCT]; }
    $isInt = strpos($plain, '.') === false;
    if ($isInt && abs($n) < 9.0e15) { $n = (int) $n; }
    return [$n, $isInt ? ($total ? XW_S_TINT : XW_S_INT) : ($total ? XW_S_TMONEY : XW_S_MONEY)];
}

function xw_x(string $s): string
{
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function xw_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) { $s = chr(65 + ($i - 1) % 26) . $s; }
    return $s;
}

/** One sheet = ['name', 'rows' => [[cell...]...], 'head' => row index of the header row|null, 'widths' => [...], 'merge' => ['A1:F1']]
 *  A cell is a scalar (detected) or ['v' => value, 's' => style, 'text' => true to force text]. */
function xw_sheet_xml(array $sh): string
{
    $rowsXml = '';
    $cols = 0;
    foreach ($sh['rows'] as $ri => $row) {
        $r = $ri + 1;
        $cells = '';
        foreach (array_values($row) as $ci => $cell) {
            $cols = max($cols, $ci + 1);
            $style = XW_S_TEXT; $forceText = false; $v = $cell;
            if (is_array($cell)) { $v = $cell['v'] ?? ''; $style = $cell['s'] ?? XW_S_TEXT; $forceText = !empty($cell['text']); }
            if ($v === null || $v === '') { if ($style !== XW_S_TEXT) { $cells .= '<c r="' . xw_col($ci) . $r . '" s="' . $style . '"/>'; } continue; }
            $ref = xw_col($ci) . $r;
            $num = $forceText ? null : xw_number($v, in_array($style, [XW_S_BOLD, XW_S_TTEXT], true));
            if ($num !== null) {
                $s = ($style === XW_S_TEXT || $style === XW_S_BOLD || $style === XW_S_TTEXT) ? $num[1] : $style;
                $cells .= '<c r="' . $ref . '" s="' . $s . '"><v>' . (is_float($num[0]) ? rtrim(rtrim(sprintf('%.10F', $num[0]), '0'), '.') : $num[0]) . '</v></c>';
            } else {
                $cells .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . xw_x((string) $v) . '</t></is></c>';
            }
        }
        $rowsXml .= '<row r="' . $r . '">' . $cells . '</row>';
    }
    $cols = max($cols, 1);
    $widths = $sh['widths'] ?? [];
    $colXml = '';
    for ($i = 0; $i < $cols; $i++) {
        $w = $widths[$i] ?? 14;
        $colXml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . max(6, min(60, $w)) . '" customWidth="1"/>';
    }
    $head = $sh['head'] ?? null;
    $pane = $head !== null ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . ($head + 1) . '" topLeftCell="A' . ($head + 2) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
                           : '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';
    $filter = ($head !== null && !empty($sh['filter_to'])) ? '<autoFilter ref="A' . ($head + 1) . ':' . xw_col($cols - 1) . ($sh['filter_to'] + 1) . '"/>' : '';
    $merge = '';
    if (!empty($sh['merge'])) {
        $merge = '<mergeCells count="' . count($sh['merge']) . '">' . implode('', array_map(function ($m) { return '<mergeCell ref="' . $m . '"/>'; }, $sh['merge'])) . '</mergeCells>';
    }
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . $pane . '<sheetFormatPr defaultRowHeight="15"/><cols>' . $colXml . '</cols><sheetData>' . $rowsXml . '</sheetData>' . $filter . $merge
        . '<pageMargins left="0.5" right="0.5" top="0.6" bottom="0.6" header="0.3" footer="0.3"/><pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';
}

function xw_styles_xml(): string
{
    // fonts: 0 normal, 1 bold, 2 bold white, 3 title, 4 muted italic
    // fills: 0 none, 1 gray125 (required), 2 header blue, 3 totals grey
    // cellXfs index = XW_S_* constants
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
        . '<fonts count="5"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="10"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="14"/><color rgb="FF1E2333"/><name val="Calibri"/></font>'
        . '<font><i/><sz val="9"/><color rgb="FF6B7280"/><name val="Calibri"/></font></fonts>'
        . '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A5F"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE4E9F1"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border><left style="thin"><color rgb="FFD5DAE5"/></left><right style="thin"><color rgb="FFD5DAE5"/></right><top style="thin"><color rgb="FFD5DAE5"/></top><bottom style="thin"><color rgb="FFD5DAE5"/></bottom><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="13">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'                       // 0 text
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>' // 1 header
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                                              // 2 money
        . '<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                                                // 3 integer
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                                       // 4 bold
        . '<xf numFmtId="164" fontId="1" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'                 // 5 total money
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                                       // 6 title
        . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                                       // 7 muted
        . '<xf numFmtId="10" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                                               // 8 percent
        . '<xf numFmtId="3" fontId="1" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'                   // 9 total int
        . '<xf numFmtId="10" fontId="1" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'                  // 10 total pct
        . '<xf numFmtId="0" fontId="1" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'                                         // 11 total text
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                                     // 12 plain (no wrap)
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
}

function xw_sheet_name(string $n, array &$used): string
{
    $n = trim(preg_replace('/[\[\]\*\?\/\\\\:]+/', ' ', $n));
    $n = mb_substr($n !== '' ? $n : 'Sheet', 0, 31);
    $base = $n; $k = 2;
    while (in_array(mb_strtolower($n), $used, true)) { $n = mb_substr($base, 0, 27) . ' (' . $k++ . ')'; }
    $used[] = mb_strtolower($n);
    return $n;
}

/** Minimal zip (deflate) writer: [path => bytes] → zip bytes. */
function xw_zip(array $files): string
{
    $out = ''; $central = ''; $n = 0;
    $t = getdate();
    $dosTime = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
    $dosDate = (max(0, $t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    foreach ($files as $name => $data) {
        $crc = crc32($data);
        $method = function_exists('gzdeflate') ? 8 : 0;                    // deflate, or stored when zlib is missing
        $z = $method ? gzdeflate($data, 6) : $data;
        $offset = strlen($out);
        $out .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0x0800, $method, $dosTime, $dosDate, $crc & 0xFFFFFFFF, strlen($z), strlen($data), strlen($name), 0) . $name . $z;
        $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0x0800, $method, $dosTime, $dosDate, $crc & 0xFFFFFFFF, strlen($z), strlen($data), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        $n++;
    }
    return $out . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($central), strlen($out), 0);
}

/** The .xlsx bytes for one or more sheets. */
function xw_build(array $sheets): string
{
    $used = []; $wbSheets = ''; $rels = ''; $types = ''; $files = [];
    foreach (array_values($sheets) as $i => $sh) {
        $k = $i + 1;
        $name = xw_sheet_name((string) ($sh['name'] ?? 'Sheet' . $k), $used);
        $wbSheets .= '<sheet name="' . xw_x($name) . '" sheetId="' . $k . '" r:id="rId' . $k . '"/>';
        $rels .= '<Relationship Id="rId' . $k . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $k . '.xml"/>';
        $types .= '<Override PartName="/xl/worksheets/sheet' . $k . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $files['xl/worksheets/sheet' . $k . '.xml'] = xw_sheet_xml($sh);
    }
    $n = count($sheets);
    $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    return xw_zip([
        '[Content_Types].xml' => $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>' . $types . '</Types>',
        '_rels/.rels' => $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>',
        'docProps/core.xml' => $xml . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . xw_x((string) ($sheets[0]['name'] ?? 'Report')) . '</dc:title><dc:creator>MY MOTIVE</dc:creator>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>',
        'xl/workbook.xml' => $xml . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wbSheets . '</sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>',
        'xl/styles.xml' => xw_styles_xml(),
    ] + $files);
}

/** A "label … value" line: the label spans the first columns (so it is never cut), the value sits in the next one. */
function xw_pair(array &$rows, array &$merge, string $label, $value, int $cols, bool $bold): void
{
    $span = max(1, min(3, $cols - 1));
    $r = count($rows) + 1;
    $line = [['v' => $label, 's' => $bold ? XW_S_BOLD : XW_S_PLAIN]];
    for ($i = 1; $i < $span; $i++) { $line[] = ''; }
    $line[] = $bold ? ['v' => $value, 's' => XW_S_BOLD] : $value;
    $rows[] = $line;
    if ($span > 1) { $merge[] = 'A' . $r . ':' . xw_col($span - 1) . $r; }
}

/** Lines above the table: company, title, filters, who generated it and when, key figures. */
function xw_preamble(string $title, array $filters, array $figures, int $cols): array
{
    $rows = []; $merge = [];
    $company = 'RISE MOTIVE Ltd';
    if (function_exists('report_company')) { $co = report_company(); $company = (string) ($co['name'] ?? $company); }
    $rows[] = [['v' => $company, 's' => XW_S_BOLD]];
    $rows[] = [['v' => $title, 's' => XW_S_TITLE]];
    $brRow = function_exists('br_report_filter_row') ? br_report_filter_row() : null;
    foreach (array_merge($brRow ? [$brRow] : [], $filters) as $f) {
        $rows[] = [['v' => rtrim((string) $f[0], ':') . ': ' . $f[1], 's' => XW_S_PLAIN, 'text' => true]];
    }
    $by = '';
    if (function_exists('report_generated_by')) { $g = report_generated_by(); $by = trim((string) ($g['name'] ?? '')); }
    $rows[] = [['v' => 'Generated ' . date('d M Y, H:i') . ($by !== '' ? ' by ' . $by : '') . ' · MY MOTIVE', 's' => XW_S_MUTED]];
    if ($figures) {
        $rows[] = [];
        $rows[] = [['v' => 'Key figures', 's' => XW_S_BOLD]];
        foreach ($figures as $f) { xw_pair($rows, $merge, (string) $f[0], is_array($f[1]) ? '' : $f[1], $cols, false); }
    }
    $rows[] = [];
    foreach ([0, 1] as $i) { if ($cols > 1) { $merge[] = 'A' . ($i + 1) . ':' . xw_col(min($cols, 8) - 1) . ($i + 1); } }
    return [$rows, $merge];
}

/** Column widths from the header and the first rows. */
function xw_widths(array $head, array $rows): array
{
    $w = [];
    foreach ($head as $i => $h) { $w[$i] = mb_strlen((string) $h) + 2; }
    foreach (array_slice($rows, 0, 200) as $r) {
        foreach (array_values($r) as $i => $v) { $l = mb_strlen(is_array($v) ? (string) ($v['v'] ?? '') : (string) $v); $w[$i] = max($w[$i] ?? 8, min(50, $l + 2)); }
    }
    return array_map(function ($x) { return max(8, $x); }, $w);
}

/** A sheet from a shared report array (the same array report_render_pdf() prints). */
function xw_report_sheet(array $report): array
{
    $cols = $report['columns'] ?? [];
    $head = array_map(function ($c) { return (string) $c['label']; }, $cols);
    [$rows, $merge] = xw_preamble((string) ($report['title'] ?? 'Report'), $report['filters'] ?? [], $report['summary'] ?? [], count($cols));
    $headIdx = count($rows);
    $rows[] = array_map(function ($h) { return ['v' => $h, 's' => XW_S_HEAD]; }, $head);
    $data = [];
    foreach ($report['rows'] ?? [] as $r) {
        $line = [];
        foreach ($cols as $c) {
            $v = $r[$c['key']] ?? '';
            $t = $c['type'] ?? 'text';
            if ($v === null || $v === '') { $line[] = ''; continue; }
            if ($t === 'money' && is_numeric($v)) { $line[] = ['v' => round((float) $v, 2), 's' => XW_S_MONEY]; }
            elseif ($t === 'int' && is_numeric($v)) { $line[] = ['v' => (int) $v, 's' => XW_S_INT]; }
            elseif ($t === 'date' || $t === 'datetime') { $line[] = ['v' => report_format_cell($v, $t), 'text' => true]; }
            else { $line[] = (is_string($v) && strlen($v) > 32000) ? mb_substr($v, 0, 32000) : $v; }
        }
        $data[] = $line;
    }
    if (!$data) { $data[] = [['v' => 'No records found for the selected filters.', 's' => XW_S_MUTED]]; }
    $rows = array_merge($rows, $data);
    $last = count($rows) - 1;
    if (!empty($report['totals'])) {
        $line = [];
        foreach ($cols as $i => $c) {
            if (array_key_exists($c['key'], $report['totals'])) {
                $v = $report['totals'][$c['key']];
                $t = $c['type'] ?? 'text';
                $line[] = is_numeric($v) ? ['v' => $t === 'int' ? (int) $v : round((float) $v, 2), 's' => $t === 'int' ? XW_S_TINT : XW_S_TMONEY] : ['v' => (string) $v, 's' => XW_S_TTEXT];
            } else {
                $line[] = ['v' => $i === 0 ? (string) ($report['totals_label'] ?? 'TOTAL') : '', 's' => XW_S_TTEXT];
            }
        }
        $rows[] = $line;
    }
    if (!empty($report['footer_summary'])) { $rows[] = []; }
    foreach ($report['footer_summary'] ?? [] as $f) { xw_pair($rows, $merge, (string) $f[0], $f[1], count($cols), true); }
    foreach ($report['notes'] ?? [] as $n) { $rows[] = [['v' => (string) $n, 's' => XW_S_MUTED]]; }
    $widths = xw_widths($head, $data);
    if (!empty($report['summary']) || !empty($report['footer_summary'])) { $v = max(1, min(3, count($cols) - 1)); $widths[$v] = max($widths[$v] ?? 8, 18); }
    return ['name' => (string) ($report['title'] ?? 'Report'), 'rows' => $rows, 'head' => $headIdx, 'filter_to' => $last, 'merge' => $merge, 'widths' => $widths];
}

/** A sheet from plain text rows (an on-screen table). $foot = totals rows. */
function xw_table_sheet(string $title, array $filters, array $head, array $data, array $foot = []): array
{
    $cols = max(count($head), $data ? max(array_map('count', $data)) : 0);
    [$rows, $merge] = xw_preamble($title, $filters, [], $cols);
    $headIdx = $head ? count($rows) : null;
    if ($head) { $rows[] = array_map(function ($h) { return ['v' => (string) $h, 's' => XW_S_HEAD]; }, $head); }
    foreach ($data as $r) { $rows[] = array_map(function ($v) { return (string) $v; }, array_values($r)); }
    $last = count($rows) - 1;
    foreach ($foot as $r) { $rows[] = array_map(function ($v) { return ['v' => (string) $v, 's' => XW_S_TTEXT]; }, array_values($r)); }
    return ['name' => $title, 'rows' => $rows, 'head' => $headIdx, 'filter_to' => $head && $data ? $last : null, 'merge' => $merge, 'widths' => xw_widths($head, $data)];
}

/** Download an .xlsx made of $sheets and stop. */
function xw_send(string $filename, array $sheets): void
{
    $bytes = xw_build($sheets);
    while (ob_get_level()) { ob_end_clean(); }
    $filename = trim(preg_replace('/[^A-Za-z0-9_.-]+/', '-', $filename), '-');
    if (substr(strtolower($filename), -5) !== '.xlsx') { $filename .= '.xlsx'; }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}

/** File name for a report: "sales-by-employee-20261202.xlsx". */
function xw_filename(string $title): string
{
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $title), '-'));
    return ($s !== '' ? mb_substr($s, 0, 60) : 'report') . '-' . date('Ymd') . '.xlsx';
}