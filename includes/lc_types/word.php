<?php
/**
 * NEW FILE: includes/lc_types/word.php — RM WORD, the Word-like learning environment (spec 24 §3.2, batch 66).
 * An activity type plugged into the practical learning engine (includes/lc_engine.php → lc5_register).
 *
 * The learner works in a word processor inside the lesson: Home (font, size, bold, italic, underline, colour,
 * alignment, styles, lists, clear formatting, undo), Insert (table, picture, header, footer, page numbers),
 * Layout (margins, orientation) and File (save with a name). On "Check", the document, its page settings and the
 * list of actions are sent; THE SERVER rebuilds the document from the HTML (nothing from the browser is trusted)
 * and checks each requirement written by the author, e.g.
 *     heading "BUSINESS MANAGEMENT": bold, centre, size 16
 * The final document is checked, and actions when the author asks for them ("used bold on …").
 */

const LCW_FONTS = ['Calibri', 'Arial', 'Times New Roman', 'Cambria', 'Georgia', 'Verdana', 'Courier New'];
const LCW_SIZES = [8, 9, 10, 11, 12, 14, 16, 18, 20, 24, 28, 36, 48, 72];
const LCW_COLOURS = ['black' => '#000000', 'dark blue' => '#1F3864', 'blue' => '#1E2FE0', 'red' => '#C00000', 'green' => '#0A7A4B', 'orange' => '#E8590C', 'purple' => '#7030A0', 'grey' => '#595959'];
const LCW_STYLES = ['normal' => ['p', 'Normal'], 'heading1' => ['h1', 'Heading 1'], 'heading2' => ['h2', 'Heading 2'], 'heading3' => ['h3', 'Heading 3']];

lc5_register('word', [
    'label' => 'Word processing task (RM Word)', 'icon' => 'file-earmark-word', 'auto' => true,
    'help' => "The learner works in a Word-like editor. Write one requirement per line (each one is marked). Then, after a line === start ===, the text the learner starts with (optional; empty line = new paragraph).\n\n"
        . "heading \"BUSINESS MANAGEMENT\": bold, centre, size 16\nparagraph contains \"Our mission\": italic, font Times New Roman, justify\ntext \"Kigali\"\nno text \"DRAFT\"\ntable 3x4 with \"Product\"\npictures 1\nmargins 2.5 cm\n"
        . "orientation landscape\nheader \"RISE MOTIVE Ltd\"\nfooter \"Confidential\"\npage numbers centre\nbulleted list 3\nsaved as \"Business plan\"\nwords 80\nused bold on \"BUSINESS MANAGEMENT\"\n=== start ===\nbusiness management\n\nOur mission is to serve every customer well.\n\n"
        . "Formatting words: bold, italic, underline, not bold, size N, font NAME, colour (black, dark blue, blue, red, green, orange, purple, grey), left / centre / right / justify, style heading 1 / heading 2 / heading 3 / normal.",
    'parse' => 'lcw_parse', 'form' => 'lcw_form', 'grade' => 'lcw_grade',
]);

/* ------------------------------------------------------------------ the author's requirements */

function lcw_props(string $s, int $no): array
{
    $p = [];
    foreach (array_filter(array_map('trim', explode(',', $s)), 'strlen') as $w) {
        $l = mb_strtolower($w);
        if (in_array($l, ['bold', 'italic', 'underline'], true)) { $p[$l] = true; continue; }
        if (preg_match('/^not (bold|italic|underline(?:d)?)$/', $l, $m)) { $p[rtrim($m[1], 'd') === 'underline' ? 'underline' : $m[1]] = false; continue; }
        if (preg_match('/^(?:size|font size)\s*(\d+(?:\.\d+)?)(?:\s*pt)?$/', $l, $m)) { $p['size'] = (float) $m[1]; continue; }
        if (preg_match('/^font\s+(.+)$/', $l, $m)) { $f = null; foreach (LCW_FONTS as $x) { if (mb_strtolower($x) === trim($m[1])) { $f = $x; } } if (!$f) { lc5_fail("Line $no: unknown font “{$m[1]}” (" . implode(', ', LCW_FONTS) . ').'); } $p['font'] = $f; continue; }
        if (preg_match('/^(?:colou?r)\s+(.+)$/', $l, $m)) { if (!isset(LCW_COLOURS[trim($m[1])])) { lc5_fail("Line $no: unknown colour “{$m[1]}”."); } $p['color'] = LCW_COLOURS[trim($m[1])]; continue; }
        if (in_array($l, ['centre', 'center', 'centred', 'centered', 'centre-aligned', 'center-aligned', 'centre aligned'], true)) { $p['align'] = 'center'; continue; }
        if (in_array($l, ['left', 'right', 'justify', 'justified', 'left aligned', 'right aligned'], true)) { $p['align'] = str_replace([' aligned', 'justified'], ['', 'justify'], $l); continue; }
        if (preg_match('/^style\s+(heading\s*[123]|normal)$/', $l, $m)) { $p['style'] = str_replace(' ', '', $m[1]); continue; }
        lc5_fail("Line $no: “{$w}” is not a formatting word I know.");
    }
    if (!$p) { lc5_fail("Line $no: write the formatting after the colon (for example: bold, centre, size 16)."); }
    return $p;
}

function lcw_parse(string $src, array $extra): array
{
    $parts = preg_split('/^\s*===\s*start\s*===\s*$/mi', $src, 2);
    $checks = [];
    foreach (lc5_lines($parts[0]) as $n => $l) {
        $no = $n + 1; $q = '"(.+?)"';
        if (preg_match('/^(heading|paragraph contains|paragraph)\s+' . $q . '\s*(?::\s*(.*))?$/iu', $l, $m)) { $checks[] = ['k' => 'para', 'mode' => mb_strtolower($m[1]) === 'paragraph contains' ? 'contains' : 'equals', 't' => $m[2], 'p' => isset($m[3]) && trim($m[3]) !== '' ? lcw_props($m[3], $no) : []]; continue; }
        if (preg_match('/^(no text|text)\s+' . $q . '$/iu', $l, $m)) { $checks[] = ['k' => mb_strtolower($m[1]) === 'text' ? 'text' : 'notext', 't' => $m[2]]; continue; }
        if (preg_match('/^table\s+(\d+)\s*[x×]\s*(\d+)(?:\s+with\s+' . $q . ')?$/iu', $l, $m)) { $checks[] = ['k' => 'table', 'r' => (int) $m[1], 'c' => (int) $m[2], 't' => $m[3] ?? '']; continue; }
        if (preg_match('/^pictures?(?:\s+(\d+))?$/i', $l, $m)) { $checks[] = ['k' => 'pics', 'n' => max(1, (int) ($m[1] ?? 1))]; continue; }
        if (preg_match('/^margins\s+([\d.]+)\s*cm$/i', $l, $m)) { $v = (float) $m[1]; $checks[] = ['k' => 'margins', 'm' => ['top' => $v, 'bottom' => $v, 'left' => $v, 'right' => $v]]; continue; }
        if (preg_match('/^margins\s+(.+)$/i', $l, $m)) { $mm = []; foreach (explode(',', $m[1]) as $x) { if (!preg_match('/^\s*(top|bottom|left|right)\s+([\d.]+)\s*(?:cm)?\s*$/i', $x, $y)) { lc5_fail("Line $no: write margins 2.5 cm, or margins top 2, bottom 2, left 3, right 2."); } $mm[strtolower($y[1])] = (float) $y[2]; } $checks[] = ['k' => 'margins', 'm' => $mm]; continue; }
        if (preg_match('/^orientation\s+(portrait|landscape)$/i', $l, $m)) { $checks[] = ['k' => 'orient', 'v' => strtolower($m[1])]; continue; }
        if (preg_match('/^(header|footer)\s+' . $q . '$/iu', $l, $m)) { $checks[] = ['k' => strtolower($m[1]), 't' => $m[2]]; continue; }
        if (preg_match('/^page numbers?(?:\s+(centre|center|right))?$/i', $l, $m)) { $checks[] = ['k' => 'pagenum', 'v' => isset($m[1]) ? (strtolower($m[1]) === 'right' ? 'right' : 'center') : '']; continue; }
        if (preg_match('/^(bulleted|numbered)\s+list(?:\s+(\d+))?$/i', $l, $m)) { $checks[] = ['k' => 'list', 'v' => strtolower($m[1]) === 'bulleted' ? 'ul' : 'ol', 'n' => max(1, (int) ($m[2] ?? 2))]; continue; }
        if (preg_match('/^saved as\s+' . $q . '$/iu', $l, $m)) { $checks[] = ['k' => 'saved', 't' => preg_replace('/\.docx?$/i', '', trim($m[1]))]; continue; }
        if (preg_match('/^words\s+(\d+)$/i', $l, $m)) { $checks[] = ['k' => 'words', 'n' => (int) $m[1]]; continue; }
        if (preg_match('/^used\s+(bold|italic|underline|size|font|colour|color|align|style|list|table|picture|header|footer|margins|save|undo)(?:\s+on\s+' . $q . ')?$/iu', $l, $m)) { $checks[] = ['k' => 'used', 'c' => str_replace('color', 'colour', strtolower($m[1])), 't' => $m[2] ?? '']; continue; }
        lc5_fail("Line $no: I do not understand “" . mb_strimwidth($l, 0, 50, '…') . '” (see the example).');
    }
    if (!$checks || count($checks) > 40) { lc5_fail('Write 1 to 40 requirements.'); }
    $start = isset($parts[1]) ? array_map(function ($b) { return implode(' ', $b); }, lc5_blocks($parts[1])) : [];
    return ['items' => $checks, 'start' => array_slice($start, 0, 60)];
}

/* ------------------------------------------------------------------ the learner's document, rebuilt on the server */

function lcw_size(string $v): ?float
{
    $v = strtolower(trim($v));
    if (preg_match('/^([\d.]+)pt$/', $v, $m)) { return (float) $m[1]; }
    if (preg_match('/^([\d.]+)px$/', $v, $m)) { return round((float) $m[1] * 0.75, 2); }
    $k = ['xx-small' => 7, 'x-small' => 7.5, 'small' => 10, 'medium' => 12, 'large' => 13.5, 'x-large' => 18, 'xx-large' => 24, 'xxx-large' => 36];
    return $k[$v] ?? null;
}
function lcw_color(string $v): ?string
{
    $v = strtolower(trim($v));
    if (preg_match('/^#([0-9a-f]{3})$/', $v, $m)) { return '#' . strtoupper($m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2]); }
    if (preg_match('/^#[0-9a-f]{6}$/', $v)) { return strtoupper($v); }
    if (preg_match('/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/', $v, $m)) { return sprintf('#%02X%02X%02X', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3])); }
    $n = ['black' => '#000000', 'red' => '#FF0000', 'blue' => '#0000FF', 'green' => '#008000']; return $n[$v] ?? null;
}
function lcw_style_map(string $s): array { $o = []; foreach (explode(';', $s) as $d) { $p = explode(':', $d, 2); if (count($p) === 2) { $o[strtolower(trim($p[0]))] = trim($p[1]); } } return $o; }

/** HTML of the editor → blocks with runs (text + bold / italic / underline / size / font / colour) and paragraph properties. */
function lcw_model(string $html): array
{
    $blocks = []; $cur = null;
    if (strlen($html) > 600000) { return []; }
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><div id="lcwroot">' . $html . '</div>', LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('lcwroot'); if (!$root) { return []; }
    $base = ['bold' => false, 'italic' => false, 'underline' => false, 'size' => 11.0, 'font' => 'Calibri', 'color' => '#000000'];
    $flush = function () use (&$blocks, &$cur) { if ($cur !== null && ($cur['runs'] || $cur['pics'])) { $blocks[] = $cur; } $cur = null; };
    $open = function (array $ctx) use (&$cur, $flush) { $flush(); $cur = ['type' => 'p', 'style' => $ctx['style'], 'align' => $ctx['align'], 'list' => $ctx['list'], 'runs' => [], 'pics' => 0]; };
    $walk = function (DOMNode $n, array $f, array $ctx) use (&$walk, &$cur, &$blocks, $flush, $open) {
        foreach ($n->childNodes as $c) {
            if ($c instanceof DOMText) {
                $t = preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $c->nodeValue));
                if ($t === '' || ($t === ' ' && $cur === null)) { continue; }
                if ($cur === null) { $open($ctx); }
                $cur['runs'][] = ['t' => $t] + $f; continue;
            }
            if (!$c instanceof DOMElement) { continue; }
            $tag = strtolower($c->tagName);
            if (in_array($tag, ['script', 'style', 'head', 'title', 'meta', 'iframe', 'object'], true)) { continue; }
            $g = $f; $x = $ctx;
            $st = lcw_style_map($c->getAttribute('style'));
            if (in_array($tag, ['b', 'strong'], true)) { $g['bold'] = true; }
            if (in_array($tag, ['i', 'em'], true)) { $g['italic'] = true; }
            if ($tag === 'u') { $g['underline'] = true; }
            if ($tag === 'font') { if ($c->hasAttribute('size')) { $g['size'] = [1 => 8, 2 => 10, 3 => 12, 4 => 14, 5 => 18, 6 => 24, 7 => 36][(int) $c->getAttribute('size')] ?? $g['size']; } if ($c->hasAttribute('face')) { $g['font'] = trim(explode(',', $c->getAttribute('face'))[0], " '\""); } if ($c->hasAttribute('color') && ($cc = lcw_color($c->getAttribute('color')))) { $g['color'] = $cc; } }
            if (isset($st['font-weight'])) { $w = strtolower($st['font-weight']); $g['bold'] = in_array($w, ['bold', 'bolder'], true) || ((int) $w >= 600); }
            if (isset($st['font-style'])) { $g['italic'] = stripos($st['font-style'], 'italic') !== false; }
            $td = ($st['text-decoration'] ?? '') . ' ' . ($st['text-decoration-line'] ?? ''); if (trim($td) !== '') { $g['underline'] = stripos($td, 'underline') !== false; }
            if (isset($st['font-size']) && ($sz = lcw_size($st['font-size'])) !== null) { $g['size'] = $sz; }
            if (isset($st['font-family'])) { $g['font'] = trim(explode(',', $st['font-family'])[0], " '\""); }
            if (isset($st['color']) && ($cc = lcw_color($st['color']))) { $g['color'] = $cc; }
            $al = strtolower($st['text-align'] ?? $c->getAttribute('align'));
            if (in_array($al, ['left', 'center', 'right', 'justify', 'start', 'end'], true)) { $x['align'] = ['start' => 'left', 'end' => 'right'][$al] ?? $al; }
            if ($tag === 'br') { if ($cur !== null) { $cur['runs'][] = ['t' => ' '] + $f; } continue; }
            if ($tag === 'img') { if ($cur === null) { $open($ctx); } $cur['pics']++; continue; }
            if ($tag === 'table') {
                $flush(); $rows = [];
                foreach ($c->getElementsByTagName('tr') as $tr) { $cells = []; foreach ($tr->childNodes as $td) { if ($td instanceof DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], true)) { $cells[] = trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $td->textContent))); } } if ($cells) { $rows[] = $cells; } }
                $blocks[] = ['type' => 'table', 'rows' => $rows, 'pics' => $c->getElementsByTagName('img')->length]; continue;
            }
            if (in_array($tag, ['ul', 'ol'], true)) { $x['list'] = $tag; $flush(); $walk($c, $g, $x); $flush(); continue; }
            if (in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) { $lvl = min(3, (int) $tag[1]); $x['style'] = 'heading' . $lvl; $g['bold'] = isset($st['font-weight']) ? $g['bold'] : true; if (!isset($st['font-size'])) { $g['size'] = [1 => 16.0, 2 => 13.0, 3 => 12.0][$lvl]; } }
            if (in_array($tag, ['p', 'div', 'li', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre'], true)) {
                if ($tag !== 'li' && $tag !== 'div') { $x['list'] = $tag === 'p' ? $ctx['list'] : ''; }
                $flush(); $open($x); $walk($c, $g, $x); $flush(); continue;
            }
            $walk($c, $g, $x);
        }
    };
    $walk($root, $base, ['style' => 'normal', 'align' => 'left', 'list' => '']);
    $flush();
    foreach ($blocks as &$b) { if ($b['type'] === 'p') { $b['text'] = trim(preg_replace('/\s+/u', ' ', implode('', array_column($b['runs'], 't')))); } }
    return array_values(array_filter($blocks, function ($b) { return $b['type'] === 'table' || $b['text'] !== '' || $b['pics']; }));
}

/** The document as safe HTML (only what the model holds) for the teacher and the learner's result. */
function lcw_preview(array $blocks, array $set): string
{
    $h = '';
    foreach ($blocks as $b) {
        if ($b['type'] === 'table') { $h .= '<table class="table table-bordered table-sm" style="width:auto">'; foreach ($b['rows'] as $r) { $h .= '<tr>' . implode('', array_map(function ($c) { return '<td>' . lc5_e($c) . '</td>'; }, $r)) . '</tr>'; } $h .= '</table>'; continue; }
        $tag = ['heading1' => 'h1', 'heading2' => 'h2', 'heading3' => 'h3'][$b['style']] ?? 'p';
        $in = '';
        foreach ($b['runs'] as $r) { $css = 'font-size:' . (float) $r['size'] . 'pt;font-family:' . preg_replace('/[^A-Za-z ]/', '', $r['font']) . ';color:' . (preg_match('/^#[0-9A-F]{6}$/', $r['color']) ? $r['color'] : '#000') . ($r['bold'] ? ';font-weight:bold' : ';font-weight:normal') . ($r['italic'] ? ';font-style:italic' : '') . ($r['underline'] ? ';text-decoration:underline' : ''); $in .= '<span style="' . $css . '">' . lc5_e($r['t']) . '</span>'; }
        $in .= str_repeat(' <span class="badge bg-light text-dark border">picture</span>', (int) $b['pics']);
        $h .= '<' . $tag . ' style="margin:0 0 6px;text-align:' . (in_array($b['align'], ['left', 'center', 'right', 'justify'], true) ? $b['align'] : 'left') . '">' . ($b['list'] ? ($b['list'] === 'ol' ? '1. ' : '• ') : '') . $in . '</' . $tag . '>';
    }
    $hf = function ($t) { return $t !== '' ? '<div class="text-muted small border-bottom mb-2">' . lc5_e($t) . '</div>' : ''; };
    return '<div class="border rounded p-3 bg-white" style="max-height:420px;overflow:auto">' . ($set['header'] !== '' ? $hf($set['header']) : '') . $h . ($set['footer'] !== '' || $set['pagenum'] ? '<div class="text-muted small border-top mt-2 pt-1">' . lc5_e($set['footer']) . ($set['pagenum'] ? ' · page numbers ' . lc5_e($set['pagenum']) : '') . '</div>' : '')
        . '<div class="text-muted small mt-1">Margins (cm) top ' . $set['margins']['top'] . ', bottom ' . $set['margins']['bottom'] . ', left ' . $set['margins']['left'] . ', right ' . $set['margins']['right'] . ' · ' . $set['orient'] . ($set['filename'] !== '' ? ' · saved as “' . lc5_e($set['filename']) . '.docx”' : ' · not saved') . '</div></div>';
}

function lcw_settings($raw): array
{
    $j = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
    $m = []; foreach (['top', 'bottom', 'left', 'right'] as $k) { $m[$k] = round(max(0, min(10, (float) ($j['margins'][$k] ?? 2.54))), 2); }
    $c = function ($v, $n) { return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $v)), 0, $n); };
    return ['margins' => $m, 'orient' => ($j['orient'] ?? '') === 'landscape' ? 'landscape' : 'portrait', 'header' => $c($j['header'] ?? '', 200), 'footer' => $c($j['footer'] ?? '', 200),
            'pagenum' => in_array($j['pagenum'] ?? '', ['center', 'right'], true) ? $j['pagenum'] : '', 'filename' => preg_replace('/\.docx?$/i', '', $c($j['filename'] ?? '', 120))];
}

/* ------------------------------------------------------------------ marking */

function lcw_describe(array $c): string
{
    $pw = function (array $p) { $o = []; foreach ($p as $k => $v) { switch ($k) { case 'bold': case 'italic': case 'underline': $o[] = ($v ? '' : 'not ') . $k; break; case 'size': $o[] = 'size ' . $v; break; case 'font': $o[] = 'font ' . $v; break; case 'color': $o[] = 'colour ' . (array_search($v, LCW_COLOURS, true) ?: $v); break; case 'align': $o[] = ['center' => 'centred', 'left' => 'left-aligned', 'right' => 'right-aligned', 'justify' => 'justified'][$v]; break; case 'style': $o[] = LCW_STYLES[$v][1] ?? $v; break; } } return implode(', ', $o); };
    switch ($c['k']) {
        case 'para': return ($c['mode'] === 'contains' ? 'Paragraph with “' : '“') . $c['t'] . '”' . ($c['p'] ? ': ' . $pw($c['p']) : ' typed');
        case 'text': return 'The text “' . $c['t'] . '” is in the document';
        case 'notext': return 'The text “' . $c['t'] . '” is removed';
        case 'table': return 'A table of ' . $c['r'] . ' rows × ' . $c['c'] . ' columns' . ($c['t'] !== '' ? ' with “' . $c['t'] . '”' : '');
        case 'pics': return $c['n'] . ' picture(s) inserted';
        case 'margins': return 'Margins: ' . implode(', ', array_map(function ($k, $v) { return $k . ' ' . $v . ' cm'; }, array_keys($c['m']), $c['m']));
        case 'orient': return ucfirst($c['v']) . ' orientation';
        case 'header': return 'Header “' . $c['t'] . '”';
        case 'footer': return 'Footer “' . $c['t'] . '”';
        case 'pagenum': return 'Page numbers' . ($c['v'] ? ' (' . ($c['v'] === 'right' ? 'right' : 'centre') . ')' : '');
        case 'list': return ($c['v'] === 'ul' ? 'Bulleted' : 'Numbered') . ' list of at least ' . $c['n'] . ' items';
        case 'saved': return 'Saved as “' . $c['t'] . '”';
        case 'words': return 'At least ' . $c['n'] . ' words';
        case 'used': return 'Used ' . $c['c'] . ($c['t'] !== '' ? ' on “' . $c['t'] . '”' : '');
    }
    return '?';
}

/** What a paragraph does not satisfy (empty = all right). */
function lcw_para_misses(array $b, array $p): array
{
    $miss = []; $runs = array_values(array_filter($b['runs'], function ($r) { return trim($r['t']) !== ''; }));
    foreach (['bold', 'italic', 'underline'] as $k) { if (array_key_exists($k, $p)) { $all = array_reduce($runs, function ($a, $r) use ($k, $p) { return $a && $r[$k] === $p[$k]; }, (bool) $runs); if (!$all) { $miss[] = ($p[$k] ? 'not ' : 'still ') . $k; } } }
    if (isset($p['size'])) { $sizes = array_unique(array_map(function ($r) { return (float) $r['size']; }, $runs)); if (count($sizes) !== 1 || abs(reset($sizes) - $p['size']) > 0.26) { $miss[] = 'size ' . implode('/', $sizes); } }
    if (isset($p['font'])) { $fs = array_unique(array_map(function ($r) { return mb_strtolower($r['font']); }, $runs)); if (count($fs) !== 1 || reset($fs) !== mb_strtolower($p['font'])) { $miss[] = 'font ' . implode('/', $fs); } }
    if (isset($p['color'])) { $cs = array_unique(array_column($runs, 'color')); if (count($cs) !== 1 || reset($cs) !== $p['color']) { $miss[] = 'another colour'; } }
    if (isset($p['align']) && $b['align'] !== $p['align']) { $miss[] = 'aligned ' . $b['align']; }
    if (isset($p['style']) && $b['style'] !== $p['style']) { $miss[] = 'style ' . (LCW_STYLES[$b['style']][1] ?? $b['style']); }
    return $miss;
}

function lcw_grade(array $d, string $seed, $response): array
{
    $r = is_array($response) ? $response : [];
    $blocks = lcw_model((string) ($r['html'] ?? '')); $set = lcw_settings($r['settings'] ?? '');
    $acts = json_decode((string) ($r['actions'] ?? ''), true); $acts = is_array($acts) ? array_slice($acts, 0, 800) : [];
    $paras = array_values(array_filter($blocks, function ($b) { return $b['type'] === 'p'; }));
    $all = lc5_norm(implode(' ', array_map(function ($b) { return $b['type'] === 'p' ? $b['text'] : implode(' ', array_map(function ($row) { return implode(' ', $row); }, $b['rows'])); }, $blocks)));
    $items = [];
    foreach ($d['items'] as $c) {
        $ok = false; $given = '';
        switch ($c['k']) {
            case 'para':
                $want = lc5_norm($c['t']); $best = null;
                foreach ($paras as $b) { $t = lc5_norm($b['text']); if ($c['mode'] === 'equals' ? $t === $want : mb_strpos($t, $want) !== false) { $m = lcw_para_misses($b, $c['p']); if ($best === null || count($m) < count($best)) { $best = $m; } } }
                if ($best === null) { $given = 'not found' . ($c['mode'] === 'equals' && mb_strpos($all, $want) !== false ? ' as its own paragraph' : ''); } else { $ok = !$best; $given = $ok ? 'right' : implode(', ', $best); }
                break;
            case 'text': $ok = mb_strpos($all, lc5_norm($c['t'])) !== false; $given = $ok ? 'found' : 'not found'; break;
            case 'notext': $ok = mb_strpos($all, lc5_norm($c['t'])) === false; $given = $ok ? 'removed' : 'still there'; break;
            case 'table':
                $tb = array_values(array_filter($blocks, function ($b) { return $b['type'] === 'table'; })); $g = [];
                foreach ($tb as $t) { $rc = count($t['rows']); $cc = max(array_map('count', $t['rows']) ?: [0]); $g[] = $rc . '×' . $cc; if ($rc >= $c['r'] && $cc >= $c['c'] && ($c['t'] === '' || mb_strpos(lc5_norm(implode(' ', array_merge(...$t['rows']))), lc5_norm($c['t'])) !== false)) { $ok = true; } }
                $given = $g ? 'table ' . implode(', ', $g) : 'no table'; break;
            case 'pics': $n = array_sum(array_column($blocks, 'pics')); $ok = $n >= $c['n']; $given = $n . ' picture(s)'; break;
            case 'margins': $bad = []; foreach ($c['m'] as $k => $v) { if (abs($set['margins'][$k] - $v) > 0.06) { $bad[] = $k . ' ' . $set['margins'][$k]; } } $ok = !$bad; $given = $ok ? 'right' : implode(', ', $bad) . ' cm'; break;
            case 'orient': $ok = $set['orient'] === $c['v']; $given = $set['orient']; break;
            case 'header': case 'footer': $ok = mb_strpos(lc5_norm($set[$c['k']]), lc5_norm($c['t'])) !== false; $given = $set[$c['k']] !== '' ? '“' . $set[$c['k']] . '”' : 'empty'; break;
            case 'pagenum': $ok = $set['pagenum'] !== '' && ($c['v'] === '' || $set['pagenum'] === $c['v']); $given = $set['pagenum'] ?: 'none'; break;
            case 'list': $n = count(array_filter($paras, function ($b) use ($c) { return $b['list'] === $c['v']; })); $ok = $n >= $c['n']; $given = $n . ' item(s)'; break;
            case 'saved': $ok = $set['filename'] !== '' && lc5_norm($set['filename']) === lc5_norm($c['t']); $given = $set['filename'] !== '' ? '“' . $set['filename'] . '”' : 'not saved'; break;
            case 'words': $n = $all === '' ? 0 : count(preg_split('/\s+/u', $all)); $ok = $n >= $c['n']; $given = $n . ' words'; break;
            case 'used':
                foreach ($acts as $a) { if (!is_array($a)) { continue; } $cmd = str_replace('color', 'colour', (string) ($a['c'] ?? '')); if ($cmd === $c['c'] && ($c['t'] === '' || mb_strpos(lc5_norm((string) ($a['s'] ?? '')), lc5_norm($c['t'])) !== false)) { $ok = true; break; } }
                $given = $ok ? 'done' : 'not done'; break;
        }
        $items[] = ['label' => lcw_describe($c), 'ok' => $ok, 'given' => $given, 'answer' => lcw_describe($c), 'why' => ''];
    }
    $right = count(array_filter($items, function ($x) { return $x['ok']; }));
    return ['right' => $right, 'total' => count($items), 'items' => $items, 'preview' => lcw_preview($blocks, $set)];
}

/* ------------------------------------------------------------------ the editor */

function lcw_form(array $d, string $seed, array $state, string $fileUrl): string
{
    $k = 'w' . substr($seed, 0, 10);
    $start = ''; foreach ($d['start'] ?? [] as $p) { $start .= '<p>' . lc5_e($p) . '</p>'; } if ($start === '') { $start = '<p><br></p>'; }
    $fo = ''; foreach (LCW_FONTS as $f) { $fo .= '<option' . ($f === 'Calibri' ? ' selected' : '') . '>' . $f . '</option>'; }
    $so = ''; foreach (LCW_SIZES as $z) { $so .= '<option' . ($z === 11 ? ' selected' : '') . '>' . $z . '</option>'; }
    $co = ''; foreach (LCW_COLOURS as $n => $hx) { $co .= '<button type="button" class="lcw-sw" data-cmd="colour" data-v="' . $hx . '" title="' . ucfirst($n) . '" aria-label="Colour ' . $n . '" style="background:' . $hx . '"></button>'; }
    $sty = ''; foreach (LCW_STYLES as $sk => [$tag, $lab]) { $sty .= '<option value="' . $tag . '">' . $lab . '</option>'; }
    $b = function ($cmd, $icon, $label, $v = '') { return '<button type="button" class="btn btn-light btn-sm lcw-b" data-cmd="' . $cmd . '"' . ($v !== '' ? ' data-v="' . $v . '"' : '') . ' title="' . $label . '" aria-label="' . $label . '"><i class="bi bi-' . $icon . '"></i></button>'; };
    $pics = ['chart' => "<svg xmlns='http://www.w3.org/2000/svg' width='240' height='150'><rect width='240' height='150' fill='#F3F5FF'/><rect x='30' y='80' width='30' height='50' fill='#1E2FE0'/><rect x='80' y='50' width='30' height='80' fill='#0A7A4B'/><rect x='130' y='30' width='30' height='100' fill='#E8590C'/><rect x='180' y='65' width='30' height='65' fill='#7030A0'/></svg>",
        'landscape' => "<svg xmlns='http://www.w3.org/2000/svg' width='240' height='150'><rect width='240' height='150' fill='#DDEBFF'/><circle cx='190' cy='35' r='18' fill='#E8590C'/><path d='M0 150 L70 60 L130 150 Z' fill='#0A7A4B'/><path d='M80 150 L160 50 L240 150 Z' fill='#1F3864'/></svg>",
        'people' => "<svg xmlns='http://www.w3.org/2000/svg' width='240' height='150'><rect width='240' height='150' fill='#FFF0E6'/><circle cx='80' cy='60' r='22' fill='#1E2FE0'/><rect x='50' y='88' width='60' height='50' rx='20' fill='#1E2FE0'/><circle cx='160' cy='60' r='22' fill='#0A7A4B'/><rect x='130' y='88' width='60' height='50' rx='20' fill='#0A7A4B'/></svg>"];
    $po = ''; foreach ($pics as $pn => $svg) { $src = 'data:image/svg+xml;base64,' . base64_encode($svg); $po .= '<button type="button" class="btn btn-light btn-sm p-1 lcw-b" data-cmd="picture" data-v="' . $src . '" title="Insert picture: ' . $pn . '" aria-label="Insert picture ' . $pn . '"><img src="' . $src . '" alt="" style="width:60px;height:38px"></button>'; }
    $h = '<div class="lcw" data-no-search data-lcw="' . $k . '"><input type="hidden" name="r[html]"><input type="hidden" name="r[settings]"><input type="hidden" name="r[actions]">';
    $h .= '<div class="lcw-title"><i class="bi bi-file-earmark-word"></i> <span class="lcw-name">Document1</span> — RM Word <span class="lcw-saved small ms-2"></span></div>';
    $h .= '<div class="lcw-tabs" role="tablist"><button type="button" class="lcw-tab active" data-tab="home" role="tab">Home</button><button type="button" class="lcw-tab" data-tab="insert" role="tab">Insert</button><button type="button" class="lcw-tab" data-tab="layout" role="tab">Layout</button><button type="button" class="lcw-tab" data-tab="file" role="tab">File</button></div>';
    $h .= '<div class="lcw-ribbon"><div class="lcw-pane" data-pane="home"><select class="form-select form-select-sm lcw-font" data-cmd="font" aria-label="Font" style="width:150px">' . $fo . '</select><select class="form-select form-select-sm lcw-size" data-cmd="size" aria-label="Font size" style="width:70px">' . $so . '</select>'
        . $b('bold', 'type-bold', 'Bold (Ctrl+B)') . $b('italic', 'type-italic', 'Italic (Ctrl+I)') . $b('underline', 'type-underline', 'Underline (Ctrl+U)') . '<span class="lcw-sep"></span>' . $co . '<span class="lcw-sep"></span>'
        . $b('align', 'text-left', 'Align left', 'left') . $b('align', 'text-center', 'Centre', 'center') . $b('align', 'text-right', 'Align right', 'right') . $b('align', 'justify', 'Justify', 'justify') . '<span class="lcw-sep"></span>'
        . '<select class="form-select form-select-sm" data-cmd="style" aria-label="Style" style="width:120px">' . $sty . '</select>' . $b('list', 'list-ul', 'Bullets', 'ul') . $b('list', 'list-ol', 'Numbering', 'ol') . $b('clear', 'eraser', 'Clear formatting') . $b('undo', 'arrow-counterclockwise', 'Undo') . $b('redo', 'arrow-clockwise', 'Redo') . '</div>';
    $h .= '<div class="lcw-pane" data-pane="insert" hidden><span class="small">Table</span><select class="form-select form-select-sm lcw-tr" aria-label="Rows" style="width:64px">' . implode('', array_map(function ($i) { return '<option' . ($i === 3 ? ' selected' : '') . '>' . $i . '</option>'; }, range(1, 12))) . '</select>×<select class="form-select form-select-sm lcw-tc" aria-label="Columns" style="width:64px">' . implode('', array_map(function ($i) { return '<option' . ($i === 3 ? ' selected' : '') . '>' . $i . '</option>'; }, range(1, 8))) . '</select><button type="button" class="btn btn-light btn-sm lcw-b" data-cmd="table"><i class="bi bi-table"></i> Insert table</button><span class="lcw-sep"></span><span class="small">Picture</span>' . $po
        . '<span class="lcw-sep"></span><button type="button" class="btn btn-light btn-sm lcw-b" data-cmd="header"><i class="bi bi-layout-text-window"></i> Header</button><button type="button" class="btn btn-light btn-sm lcw-b" data-cmd="footer"><i class="bi bi-layout-text-window-reverse"></i> Footer</button><select class="form-select form-select-sm lcw-pn" data-cmd="pagenum" aria-label="Page numbers" style="width:150px"><option value="">No page numbers</option><option value="center">Page numbers: centre</option><option value="right">Page numbers: right</option></select></div>';
    $h .= '<div class="lcw-pane" data-pane="layout" hidden><span class="small">Margins (cm)</span><select class="form-select form-select-sm lcw-mp" aria-label="Margin preset" style="width:150px"><option value="">Choose…</option><option value="2.54,2.54,2.54,2.54">Normal (2.54)</option><option value="1.27,1.27,1.27,1.27">Narrow (1.27)</option><option value="2.54,2.54,5.08,5.08">Wide</option></select>'
        . implode('', array_map(function ($s) { return '<label class="small">' . ucfirst($s) . ' <input type="number" step="0.01" min="0" max="10" class="form-control form-control-sm d-inline-block lcw-m" data-m="' . $s . '" value="2.54" style="width:72px"></label>'; }, ['top', 'bottom', 'left', 'right']))
        . '<span class="lcw-sep"></span><select class="form-select form-select-sm lcw-or" data-cmd="orient" aria-label="Orientation" style="width:120px"><option value="portrait">Portrait</option><option value="landscape">Landscape</option></select></div>';
    $h .= '<div class="lcw-pane" data-pane="file" hidden><label class="small">File name <input class="form-control form-control-sm d-inline-block lcw-fn" maxlength="120" style="width:220px" placeholder="Document1"></label><button type="button" class="btn btn-light btn-sm lcw-b" data-cmd="save"><i class="bi bi-save"></i> Save</button><button type="button" class="btn btn-light btn-sm lcw-b" data-cmd="new"><i class="bi bi-file-earmark"></i> Start again</button></div></div>';
    $h .= '<div class="lcw-desk"><div class="lcw-page"><div class="lcw-head" contenteditable="true" data-ph="Header" aria-label="Header"></div><div class="lcw-body" contenteditable="true" spellcheck="true" aria-label="Document" data-start="' . lc5_e($start) . '">' . $start . '</div><div class="lcw-foot"><span class="lcw-foottext" contenteditable="true" data-ph="Footer" aria-label="Footer"></span><span class="lcw-pnum"></span></div></div></div>';
    $h .= '<div class="lcw-status small text-muted"><span class="lcw-words">0 words</span> · your work is kept on this device until you check it</div></div>';
    return $h . lcw_assets();
}

function lcw_assets(): string
{
    static $done = false; if ($done) { return ''; } $done = true;
    return <<<'HTML'
<style>
.lcw{border:1px solid #C9CFEA;border-radius:10px;overflow:hidden;background:#F3F4F8;font-size:13px}
.lcw-title{background:#1E3A8A;color:#fff;padding:4px 10px;font-size:13px}.lcw-saved{color:#BFE3CF}
.lcw-tabs{background:#fff;border-bottom:1px solid #E1E4F0;padding:0 6px}.lcw-tab{border:0;background:none;padding:5px 12px;font-size:13px;color:#33395B}.lcw-tab.active{border-bottom:3px solid #1E2FE0;color:#1E2FE0;font-weight:600}
.lcw-ribbon{background:#fff;border-bottom:1px solid #E1E4F0;padding:5px 6px}.lcw-pane{display:flex;flex-wrap:wrap;gap:4px;align-items:center}.lcw-pane[hidden]{display:none}
.lcw-b{padding:2px 7px}.lcw-b.on{background:#DDE3FF;border-color:#1E2FE0}.lcw-sep{width:1px;height:22px;background:#E1E4F0;margin:0 3px}
.lcw-sw{width:18px;height:18px;border:1px solid #fff;outline:1px solid #C9CFEA;border-radius:3px;padding:0}
.lcw-desk{padding:14px;overflow:auto;max-height:640px}.lcw-page{background:#fff;margin:0 auto;box-shadow:0 1px 4px rgba(0,0,0,.15);position:relative;width:100%;max-width:794px;display:flex;flex-direction:column;font-family:Calibri,Carlito,Arial,sans-serif;font-size:11pt;color:#000}
.lcw-body{flex:1;outline:none;line-height:1.35}.lcw-body p,.lcw-body h1,.lcw-body h2,.lcw-body h3{margin:0 0 6pt}.lcw-body h1{font-size:16pt;font-weight:bold}.lcw-body h2{font-size:13pt;font-weight:bold}.lcw-body h3{font-size:12pt;font-weight:bold}
.lcw-body table{border-collapse:collapse;margin:4pt 0}.lcw-body table td{border:1px solid #888 !important;box-shadow:inset 0 0 0 1px #888;min-width:60px;height:22px;padding:2px 5px;vertical-align:top}.lcw-body img{max-width:100%}
.lcw-head,.lcw-foot{min-height:18px;color:#555;font-size:9pt;outline:none}.lcw-head:empty:before,.lcw-foottext:empty:before{content:attr(data-ph);color:#C2C6D6}.lcw-foot{display:flex;justify-content:space-between;gap:8px;position:relative}.lcw-pnum.c{position:absolute;left:50%;transform:translateX(-50%)}.lcw-foottext{flex:1;outline:none}
.lcw-status{background:#fff;border-top:1px solid #E1E4F0;padding:2px 10px}
</style>
<script>
(function () {
  function ready(f) { if (document.readyState !== 'loading') { f(); } else { document.addEventListener('DOMContentLoaded', f); } }
  ready(function () {
    document.querySelectorAll('[data-lcw]').forEach(function (w) {
      var key = 'lcw:' + w.dataset.lcw, body = w.querySelector('.lcw-body'), page = w.querySelector('.lcw-page'), head = w.querySelector('.lcw-head'), foot = w.querySelector('.lcw-foottext'), pnum = w.querySelector('.lcw-pnum');
      var set = { margins: { top: 2.54, bottom: 2.54, left: 2.54, right: 2.54 }, orient: 'portrait', header: '', footer: '', pagenum: '', filename: '' }, actions = [], range = null;
      try { var saved = JSON.parse(localStorage.getItem(key) || 'null'); if (saved && saved.html) { body.innerHTML = saved.html; set = Object.assign(set, saved.set || {}); actions = saved.actions || []; } } catch (e) { }
      var hH = w.querySelector('input[type=hidden][name$="[html]"]'), hS = w.querySelector('input[type=hidden][name$="[settings]"]'), hA = w.querySelector('input[type=hidden][name$="[actions]"]');
      if (hH.value) { body.innerHTML = hH.value; try { set = Object.assign(set, JSON.parse(hS.value || '{}')); actions = JSON.parse(hA.value || '[]'); } catch (e) { } } // an answer saved on the server wins (examinations)
      function fill() { hH.value = body.innerHTML; hS.value = JSON.stringify(set); hA.value = JSON.stringify(actions); }
      try { document.execCommand('styleWithCSS', false, false); document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { }
      function sel() { var s = window.getSelection(); return s && s.rangeCount ? s.toString().slice(0, 200) : ''; }
      function keep() { var s = window.getSelection(); if (s.rangeCount && body.contains(s.getRangeAt(0).commonAncestorContainer)) { range = s.getRangeAt(0).cloneRange(); } }
      function restore() { body.focus(); if (range) { var s = window.getSelection(); s.removeAllRanges(); s.addRange(range); } }
      function log(c, v) { actions.push({ c: c, v: v === undefined ? '' : String(v).slice(0, 40), s: sel() }); if (actions.length > 800) { actions.shift(); } }
      function layout() {
        var land = set.orient === 'landscape', wcm = land ? 29.7 : 21, hcm = land ? 21 : 29.7; page.style.maxWidth = (land ? 1123 : 794) + 'px';
        var cm = page.clientWidth / wcm; page.style.minHeight = Math.round(hcm * cm) + 'px';
        page.style.padding = (set.margins.top * cm * 0.5) + 'px ' + (set.margins.right * cm) + 'px ' + (set.margins.bottom * cm * 0.5) + 'px ' + (set.margins.left * cm) + 'px';
        head.style.marginBottom = foot.parentNode.style.marginTop = (set.margins.top * cm * 0.4) + 'px';
        head.textContent = head.textContent === set.header ? head.textContent : set.header; foot.textContent = foot.textContent === set.footer ? foot.textContent : set.footer;
        pnum.textContent = set.pagenum ? 'Page 1' : ''; pnum.classList.toggle('c', set.pagenum === 'center');
        w.querySelectorAll('.lcw-m').forEach(function (i) { i.value = set.margins[i.dataset.m]; }); w.querySelector('.lcw-or').value = set.orient; w.querySelector('.lcw-pn').value = set.pagenum;
        w.querySelector('.lcw-name').textContent = set.filename ? set.filename + '.docx' : 'Document1'; w.querySelector('.lcw-fn').value = set.filename;
      }
      function words() { var t = body.innerText.trim(); w.querySelector('.lcw-words').textContent = (t ? t.split(/\s+/).length : 0) + ' words'; }
      function store() { try { localStorage.setItem(key, JSON.stringify({ html: body.innerHTML, set: set, actions: actions })); } catch (e) { } words(); }
      function fixSizes(pt) { body.querySelectorAll('font[size="7"]').forEach(function (f) { var s = document.createElement('span'); s.style.fontSize = pt + 'pt'; while (f.firstChild) { s.appendChild(f.firstChild); } f.parentNode.replaceChild(s, f); }); }
      function state() { ['bold', 'italic', 'underline'].forEach(function (c) { var b = w.querySelector('.lcw-b[data-cmd="' + c + '"]'); try { b.classList.toggle('on', document.queryCommandState(c)); } catch (e) { } }); }
      function run(cmd, v) {
        restore(); log(cmd, v);
        switch (cmd) {
          case 'bold': case 'italic': case 'underline': document.execCommand(cmd); break;
          case 'font': document.execCommand('fontName', false, v); break;
          case 'size': document.execCommand('fontSize', false, '7'); fixSizes(v); break;
          case 'colour': document.execCommand('foreColor', false, v); break;
          case 'align': document.execCommand({ left: 'justifyLeft', center: 'justifyCenter', right: 'justifyRight', justify: 'justifyFull' }[v]); break;
          case 'style': document.execCommand('formatBlock', false, '<' + v + '>'); break;
          case 'list': document.execCommand(v === 'ol' ? 'insertOrderedList' : 'insertUnorderedList'); break;
          case 'clear': document.execCommand('removeFormat'); break;
          case 'undo': case 'redo': document.execCommand(cmd); break;
          case 'table':
            // built as elements and placed after the current paragraph (a table cannot sit inside a paragraph)
            var r = +w.querySelector('.lcw-tr').value, c = +w.querySelector('.lcw-tc').value, t = document.createElement('table'), tb = document.createElement('tbody'); t.appendChild(tb);
            for (var i = 0; i < r; i++) { var tr = document.createElement('tr'); for (var j = 0; j < c; j++) { var td = document.createElement('td'); td.appendChild(document.createElement('br')); tr.appendChild(td); } tb.appendChild(tr); }
            var sl = window.getSelection(), node = sl.rangeCount ? sl.getRangeAt(0).startContainer : null, blk = node && node.nodeType === 3 ? node.parentNode : node;
            while (blk && blk !== body && blk.parentNode !== body) { blk = blk.parentNode; }
            var after = document.createElement('p'); after.appendChild(document.createElement('br'));
            if (!blk || blk === body) { body.appendChild(t); body.appendChild(after); } else if (blk.textContent.trim() === '' && !blk.querySelector('img,table')) { body.replaceChild(t, blk); t.parentNode.insertBefore(after, t.nextSibling); } else { body.insertBefore(t, blk.nextSibling); body.insertBefore(after, t.nextSibling); }
            var rg = document.createRange(); rg.selectNodeContents(t.querySelector('td')); rg.collapse(true); sl.removeAllRanges(); sl.addRange(rg); break;
          case 'picture': document.execCommand('insertHTML', false, '<img src="' + v + '" alt="Picture">'); break;
        }
        keep(); state(); store();
      }
      // a triple click selects the paragraph's text only (not its end), so typing over it does not join two paragraphs
      body.addEventListener('click', function (e) { if (e.detail === 3) { var bl = e.target.closest('p,h1,h2,h3,li,td,div'); if (bl && body.contains(bl) && bl !== body) { var r = document.createRange(); r.selectNodeContents(bl); var s = window.getSelection(); s.removeAllRanges(); s.addRange(r); } } keep(); state(); });
      body.addEventListener('keyup', function () { keep(); state(); }); body.addEventListener('mouseup', function () { keep(); state(); });
      body.addEventListener('input', store);
      body.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && ['b', 'i', 'u'].indexOf(e.key.toLowerCase()) > -1) { e.preventDefault(); run({ b: 'bold', i: 'italic', u: 'underline' }[e.key.toLowerCase()]); } });
      body.addEventListener('paste', function (e) { e.preventDefault(); var t = (e.clipboardData || window.clipboardData).getData('text/plain'); document.execCommand('insertText', false, t); log('paste'); });
      w.querySelectorAll('.lcw-tab').forEach(function (t) { t.addEventListener('click', function () { w.querySelectorAll('.lcw-tab').forEach(function (x) { x.classList.toggle('active', x === t); }); w.querySelectorAll('.lcw-pane').forEach(function (p) { p.hidden = p.dataset.pane !== t.dataset.tab; }); }); });
      w.querySelectorAll('.lcw-b').forEach(function (b) {
        b.addEventListener('mousedown', function (e) { e.preventDefault(); });
        b.addEventListener('click', function () {
          var c = b.dataset.cmd;
          if (c === 'header') { head.focus(); log('header'); return; } if (c === 'footer') { foot.focus(); log('footer'); return; }
          if (c === 'save') { var n = w.querySelector('.lcw-fn').value.trim(); if (!n) { w.querySelector('.lcw-fn').focus(); return; } set.filename = n.replace(/\.docx?$/i, ''); log('save', set.filename); layout(); store(); w.querySelector('.lcw-saved').textContent = 'Saved'; return; }
          if (c === 'new') { if (!confirm('Start again with the original document? Your changes are lost.')) { return; } body.innerHTML = body.dataset.start; actions = []; set = { margins: { top: 2.54, bottom: 2.54, left: 2.54, right: 2.54 }, orient: 'portrait', header: '', footer: '', pagenum: '', filename: '' }; layout(); store(); return; }
          run(c, b.dataset.v);
        });
      });
      w.querySelector('.lcw-font').addEventListener('change', function (e) { run('font', e.target.value); });
      w.querySelector('.lcw-size').addEventListener('change', function (e) { run('size', e.target.value); });
      w.querySelector('[data-cmd="style"]').addEventListener('change', function (e) { run('style', e.target.value); });
      w.querySelector('.lcw-pn').addEventListener('change', function (e) { set.pagenum = e.target.value; log('pagenum', e.target.value); layout(); store(); });
      w.querySelector('.lcw-or').addEventListener('change', function (e) { set.orient = e.target.value; log('orient', e.target.value); layout(); store(); });
      w.querySelector('.lcw-mp').addEventListener('change', function (e) { if (!e.target.value) { return; } var v = e.target.value.split(',').map(Number); set.margins = { top: v[0], bottom: v[1], left: v[2], right: v[3] }; log('margins', e.target.value); layout(); store(); });
      w.querySelectorAll('.lcw-m').forEach(function (i) { i.addEventListener('change', function () { set.margins[i.dataset.m] = Math.max(0, Math.min(10, parseFloat(i.value) || 0)); log('margins', i.dataset.m + ' ' + i.value); layout(); store(); }); });
      head.addEventListener('input', function () { set.header = head.textContent; store(); }); foot.addEventListener('input', function () { set.footer = foot.textContent; store(); });
      window.addEventListener('resize', layout);
      var form = w.closest('form'); if (form) { form.addEventListener('submit', fill); form.addEventListener('lc5collect', fill); }
      layout(); words();
    });
  });
})();
</script>
HTML;
}