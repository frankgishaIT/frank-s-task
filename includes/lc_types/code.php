<?php
/**
 * NEW FILE: includes/lc_types/code.php — RM CODE, the coding workspace (spec 24 §3.3, batch 68).
 * An activity type plugged into the practical learning engine (includes/lc_engine.php → lc5_register).
 *
 * Languages: HTML & CSS, JavaScript, Python, SQL. Code editor with syntax colours and line numbers, Run (with an
 * input box), output and error display, automated test cases, required / forbidden constructs, maximum length,
 * starting code (also for debugging exercises), attempt history (engine), and optional confirmation by a teacher.
 *
 * SECURITY (spec: never execute learner code on the application server):
 *  - JavaScript, Python and SQL run ONLY in the learner's browser, inside a sandboxed iframe (no access to the
 *    page, the cookies or the session) and a Web Worker that is stopped after a time limit.
 *  - The browser sends back only what the code printed / returned for each test INPUT; the EXPECTED results never
 *    leave the server, which compares them. HTML & CSS are not run at all: the server reads the page and checks it.
 *  - The author's own SQL solution (staff, trusted) is run once on the server in a private in-memory SQLite database
 *    when the activity is saved, to store the expected rows.
 *  - For high-stakes coding examinations a separate execution server (sandbox) is planned; this workspace is for
 *    learning and practice. Choose "teacher checks" to have a teacher confirm each mark.
 */

const LCC_LANGS = ['html' => 'HTML & CSS', 'javascript' => 'JavaScript', 'python' => 'Python', 'sql' => 'SQL'];
const LCC_PYODIDE = 'https://cdn.jsdelivr.net/pyodide/v0.26.4/full/';
const LCC_SQLJS = 'https://cdn.jsdelivr.net/npm/sql.js@1.10.3/dist/';

lc5_register('code', [
    'label' => 'Coding task (RM Code)', 'icon' => 'code-slash', 'auto' => true,
    'help' => "The learner writes code in an editor and runs it in the browser (never on the server). The first line chooses the language: language python / javascript / sql / html. Then one requirement per line (each one is marked). Expected results stay on the server.\n\n"
        . "PYTHON or JAVASCRIPT\nlanguage python\ntest \"2 + 3\": input \"2\\n3\" output \"5\"\ntest \"negative\": input \"-4\\n1\" output \"-3\"\ncall add(2, 3) = 5\nuses \"input(\"\nnot uses \"eval\"\nmax lines 15\nteacher checks\n=== start ===\n# Read two numbers and print their sum\n\n"
        . "SQL\nlanguage sql\nresult\nuses \"GROUP BY\"\n=== setup ===\nCREATE TABLE sales (product TEXT, amount INTEGER);\nINSERT INTO sales VALUES ('Rice', 1200), ('Beans', 800), ('Rice', 300);\n=== solution ===\nSELECT product, SUM(amount) AS total FROM sales GROUP BY product ORDER BY product;\n=== start ===\nSELECT\n\n"
        . "HTML & CSS\nlanguage html\ntitle \"My shop\"\ntag h1 \"Welcome\"\nelement img[alt]\nelement a[href=\"about.html\"]\ncount li 3\ncss h1 color blue\n=== start ===\n<!DOCTYPE html>\n\n"
        . "Notes: input lines are separated by \\n; prompts of input() are not part of the output; “call” checks the value a function returns; “result” compares the query's rows with the solution's rows (in order when the solution has ORDER BY); “teacher checks” sends each attempt to a teacher with the suggested mark.",
    'parse' => 'lcc_parse', 'form' => 'lcc_form', 'grade' => 'lcc_grade',
]);

/* ------------------------------------------------------------------ the author's requirements */

function lcc_unq(string $s): string { return str_replace(['\\n', '\\t', '\\"'], ["\n", "\t", '"'], $s); }

function lcc_parse(string $src, array $extra): array
{
    $sec = ['checks' => '', 'start' => '', 'setup' => '', 'solution' => '', 'expected' => '']; $cur = 'checks';
    foreach (preg_split('/\R/u', $src) as $line) { if (preg_match('/^\s*===\s*(start|setup|solution|expected)\s*===\s*$/i', $line, $m)) { $cur = strtolower($m[1]); continue; } $sec[$cur] .= $line . "\n"; }
    $lang = null; $checks = []; $review = false; $q = '"((?:[^"\\\\]|\\\\.)*)"';
    foreach (lc5_lines($sec['checks']) as $n => $l) {
        $no = $n + 1;
        if (preg_match('/^language\s+(html|css|javascript|js|python|py|sql)$/i', $l, $m)) { $lang = ['css' => 'html', 'js' => 'javascript', 'py' => 'python'][strtolower($m[1])] ?? strtolower($m[1]); continue; }
        if (preg_match('/^teacher checks?$/i', $l)) { $review = true; continue; }
        if (preg_match('/^test(?:\s+' . $q . ')?\s*:\s*(?:input\s+' . $q . '\s+)?output\s+' . $q . '$/iu', $l, $m)) { $checks[] = ['k' => 'test', 'name' => $m[1] !== '' ? lcc_unq($m[1]) : 'Test ' . (count($checks) + 1), 'in' => lcc_unq($m[2] ?? ''), 'out' => lcc_unq($m[3])]; continue; }
        if (preg_match('/^call\s+(.+?)\s*=\s*(.+)$/u', $l, $m)) { if (!preg_match('/^[A-Za-z_]\w*\s*\(.*\)$/s', trim($m[1]))) { lc5_fail("Line $no: write call name(arguments) = expected value."); } $checks[] = ['k' => 'call', 'name' => trim($m[1]), 'call' => trim($m[1]), 'want' => trim($m[2], " \t\"")]; continue; }
        if (preg_match('/^(not\s+)?uses\s+' . $q . '$/iu', $l, $m)) { $checks[] = ['k' => $m[1] ? 'notuses' : 'uses', 't' => lcc_unq($m[2])]; continue; }
        if (preg_match('/^max\s+lines\s+(\d+)$/i', $l, $m)) { $checks[] = ['k' => 'maxlines', 'n' => (int) $m[1]]; continue; }
        if (preg_match('/^result$/i', $l)) { $checks[] = ['k' => 'result']; continue; }
        if (preg_match('/^title\s+' . $q . '$/iu', $l, $m)) { $checks[] = ['k' => 'title', 't' => lcc_unq($m[1])]; continue; }
        if (preg_match('/^tag\s+([a-z][a-z0-9]*)(?:\s+' . $q . ')?$/iu', $l, $m)) { $checks[] = ['k' => 'tag', 'tag' => strtolower($m[1]), 't' => lcc_unq($m[2] ?? '')]; continue; }
        if (preg_match('/^element\s+([a-z][a-z0-9]*)\[([a-z-]+)(?:="([^"]*)")?\]$/iu', $l, $m)) { $checks[] = ['k' => 'element', 'tag' => strtolower($m[1]), 'attr' => strtolower($m[2]), 'val' => $m[3] ?? null]; continue; }
        if (preg_match('/^count\s+([a-z][a-z0-9]*)\s+(\d+)$/iu', $l, $m)) { $checks[] = ['k' => 'count', 'tag' => strtolower($m[1]), 'n' => (int) $m[2]]; continue; }
        if (preg_match('/^css\s+(.+?)\s+([a-z-]+)\s+(.+)$/iu', $l, $m)) { $checks[] = ['k' => 'css', 'sel' => lcc_selnorm($m[1]), 'prop' => strtolower($m[2]), 'val' => mb_strtolower(trim($m[3]))]; continue; }
        lc5_fail("Line $no: I do not understand “" . mb_strimwidth($l, 0, 50, '…') . '” (see the example).');
    }
    if (!$lang) { lc5_fail('Start with the language: language python, language javascript, language sql or language html.'); }
    $allowed = ['html' => ['title', 'tag', 'element', 'count', 'css', 'uses', 'notuses', 'maxlines'], 'javascript' => ['test', 'call', 'uses', 'notuses', 'maxlines'], 'python' => ['test', 'call', 'uses', 'notuses', 'maxlines'], 'sql' => ['result', 'uses', 'notuses', 'maxlines']];
    foreach ($checks as $c) { if (!in_array($c['k'], $allowed[$lang], true)) { lc5_fail('“' . $c['k'] . '” cannot be used with ' . LCC_LANGS[$lang] . '.'); } }
    if (!$checks || count($checks) > 40) { lc5_fail('Write 1 to 40 requirements.'); }
    $d = ['lang' => $lang, 'items' => $checks, 'start' => mb_substr(rtrim($sec['start']), 0, 20000), 'review' => $review];
    if ($lang === 'sql') {
        $d['setup'] = trim($sec['setup']);
        if (array_filter($checks, function ($c) { return $c['k'] === 'result'; })) { $d['expect'] = lcc_sql_expected($d['setup'], trim($sec['solution']), trim($sec['expected'])); }
    }
    return $d;
}

/**
 * The expected rows of an SQL task: the author's solution run once in a private in-memory SQLite database
 * (author code, trusted; learner SQL is never run on the server), or the rows typed under === expected ===.
 */
function lcc_sql_expected(string $setup, string $solution, string $typed): array
{
    if ($typed !== '') {
        $rows = array_map(function ($l) { return array_map('trim', explode('|', $l)); }, lc5_lines($typed));
        return ['cols' => count($rows[0] ?? []), 'rows' => array_map(function ($r) { return array_map('lcc_cell', $r); }, $rows), 'ordered' => true];
    }
    if ($solution === '') { lc5_fail('Write the solution query under === solution === (or the expected rows under === expected ===).'); }
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) { lc5_fail('This server cannot compute the expected rows: type them under === expected === (one row per line, cells separated by |).'); }
    try {
        $db = new PDO('sqlite::memory:'); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($setup !== '') { $db->exec($setup); }
        $st = $db->query($solution); $rows = $st->fetchAll(PDO::FETCH_NUM);
    } catch (Throwable $e) { lc5_fail('The setup or the solution has an SQL error: ' . mb_strimwidth($e->getMessage(), 0, 160, '…')); }
    if (count($rows) > 500) { lc5_fail('The solution returns more than 500 rows.'); }
    return ['cols' => $st->columnCount(), 'rows' => array_map(function ($r) { return array_map('lcc_cell', $r); }, $rows), 'ordered' => (bool) preg_match('/\border\s+by\b/i', $solution)];
}
function lcc_cell($v): string { if ($v === null) { return 'NULL'; } $n = lc5_num((string) $v); return $n !== null ? rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.') : trim((string) $v); }
function lcc_selnorm(string $s): string { return implode(',', array_map(function ($x) { return preg_replace('/\s+/', ' ', strtolower(trim($x))); }, explode(',', $s))); }

/* ------------------------------------------------------------------ marking (the server judges) */

/** Output in one form: line ends trimmed, no empty lines at the end. */
function lcc_out(string $s): string { $l = array_map('rtrim', preg_split('/\R/u', str_replace("\r", '', $s))); while ($l && end($l) === '') { array_pop($l); } return implode("\n", $l); }
function lcc_val(string $s): string { $s = trim($s); if (preg_match('/^"(.*)"$|^\'(.*)\'$/s', $s, $m)) { $s = $m[1] !== '' ? $m[1] : ($m[2] ?? ''); } $n = lc5_num($s); if ($n !== null) { return rtrim(rtrim(number_format($n, 9, '.', ''), '0'), '.'); } if (in_array(strtolower($s), ['true', 'false'], true)) { return strtolower($s); } return preg_match('/^[\[{(]/', $s) ? preg_replace('/\s+/', '', str_replace("'", '"', $s)) : $s; }
/** Code without comments and strings (for "uses" / "not uses" checks on real code). */
function lcc_strip(string $code, string $lang): string
{
    if ($lang === 'python') { return preg_replace(['/"""[\s\S]*?"""|\'\'\'[\s\S]*?\'\'\'/', '/#[^\n]*/'], ['""', ''], $code); }
    if ($lang === 'javascript') { return preg_replace(['/\/\*[\s\S]*?\*\//', '/(^|[^:\\\\])\/\/[^\n]*/'], ['', '$1'], $code); }
    if ($lang === 'sql') { return preg_replace(['/\/\*[\s\S]*?\*\//', '/--[^\n]*/'], ['', ''], $code); }
    return preg_replace('/<!--[\s\S]*?-->/', '', $code);
}

function lcc_describe(array $c, string $lang): string
{
    switch ($c['k']) {
        case 'test': return 'Test “' . $c['name'] . '”' . ($c['in'] !== '' ? ' (input ' . str_replace("\n", ' / ', $c['in']) . ')' : '');
        case 'call': return $c['call'] . ' gives ' . $c['want'];
        case 'uses': return 'The code uses “' . $c['t'] . '”';
        case 'notuses': return 'The code does not use “' . $c['t'] . '”';
        case 'maxlines': return 'At most ' . $c['n'] . ' lines of code';
        case 'result': return 'The query returns the right rows';
        case 'title': return 'Page title “' . $c['t'] . '”';
        case 'tag': return 'A <' . $c['tag'] . '>' . ($c['t'] !== '' ? ' with “' . $c['t'] . '”' : '');
        case 'element': return 'A <' . $c['tag'] . '> with ' . $c['attr'] . ($c['val'] !== null ? '="' . $c['val'] . '"' : '');
        case 'count': return 'At least ' . $c['n'] . ' <' . $c['tag'] . '>';
        case 'css': return 'CSS: ' . $c['sel'] . ' { ' . $c['prop'] . ': ' . $c['val'] . ' }';
    }
    return '?';
}

/** CSS rules of a page: <style> blocks and style="" attributes → [selector => [prop => value]]. */
function lcc_css(DOMDocument $dom): array
{
    $rules = [];
    foreach ($dom->getElementsByTagName('style') as $st) {
        $css = preg_replace('/\/\*[\s\S]*?\*\//', '', $st->textContent);
        if (preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $css, $m, PREG_SET_ORDER)) {
            foreach ($m as $r) { foreach (explode(',', $r[1]) as $sel) { $sel = lcc_selnorm($sel); foreach (explode(';', $r[2]) as $decl) { $p = explode(':', $decl, 2); if (count($p) === 2) { $rules[$sel][strtolower(trim($p[0]))] = mb_strtolower(trim(str_ireplace('!important', '', $p[1]))); } } } }
        }
    }
    $xp = new DOMXPath($dom);
    foreach ($xp->query('//*[@style]') as $el) { foreach (explode(';', $el->getAttribute('style')) as $decl) { $p = explode(':', $decl, 2); if (count($p) === 2) { $rules[strtolower($el->tagName) . '[style]'][strtolower(trim($p[0]))] = mb_strtolower(trim($p[1])); $rules[strtolower($el->tagName)][strtolower(trim($p[0]))] = $rules[strtolower($el->tagName)][strtolower(trim($p[0]))] ?? mb_strtolower(trim($p[1])); } } }
    return $rules;
}

function lcc_grade(array $d, string $seed, $response): array
{
    $r = is_array($response) ? $response : [];
    $code = mb_substr(str_replace("\r", '', (string) ($r['code'] ?? '')), 0, 20000); $lang = $d['lang'];
    $runs = json_decode((string) ($r['runs'] ?? ''), true); $runs = is_array($runs) ? $runs : [];
    $plain = lcc_strip($code, $lang); $items = [];
    $dom = null;
    if ($lang === 'html') { $dom = new DOMDocument(); $prev = libxml_use_internal_errors(true); $dom->loadHTML('<?xml encoding="UTF-8">' . ($code !== '' ? $code : '<html></html>'), LIBXML_NONET); libxml_clear_errors(); libxml_use_internal_errors($prev); }
    foreach ($d['items'] as $i => $c) {
        $ok = false; $given = ''; $run = is_array($runs[$i] ?? null) ? $runs[$i] : null;
        switch ($c['k']) {
            case 'test':
                if (!$run) { $given = 'not run'; break; }
                $out = lcc_out(mb_substr((string) ($run['out'] ?? ''), 0, 5000)); $err = mb_substr((string) ($run['err'] ?? ''), 0, 300);
                $ok = $err === '' && $out === lcc_out($c['out']); $given = $err !== '' ? 'error: ' . $err : ($out === '' ? 'nothing printed' : 'printed “' . mb_strimwidth(str_replace("\n", ' / ', $out), 0, 80, '…') . '”'); break;
            case 'call':
                if (!$run) { $given = 'not run'; break; }
                $err = mb_substr((string) ($run['err'] ?? ''), 0, 300); $got = mb_substr((string) ($run['ret'] ?? ''), 0, 500);
                $ok = $err === '' && lcc_val($got) === lcc_val($c['want']); $given = $err !== '' ? 'error: ' . $err : 'gave ' . mb_strimwidth($got, 0, 60, '…'); break;
            case 'result':
                if (!$run) { $given = 'not run'; break; }
                if (($run['err'] ?? '') !== '') { $given = 'error: ' . mb_substr((string) $run['err'], 0, 200); break; }
                $rows = array_map(function ($row) { return array_map('lcc_cell', is_array($row) ? $row : []); }, array_slice(is_array($run['rows'] ?? null) ? $run['rows'] : [], 0, 1000));
                $want = $d['expect']['rows']; $a = array_map('json_encode', $rows); $b = array_map('json_encode', $want);
                if (empty($d['expect']['ordered'])) { sort($a); sort($b); }
                $ok = $a === $b && (!$rows || count($rows[0]) === (int) $d['expect']['cols']);
                $given = $ok ? 'right' : count($rows) . ' row(s)' . ($rows ? ', ' . count($rows[0]) . ' column(s)' : '') . (count($rows) === count($want) && $a !== $b ? ', other values' . (!empty($d['expect']['ordered']) ? ' or order' : '') : ''); break;
            case 'uses': $ok = mb_stripos($lang === 'html' ? $code : $plain, $c['t']) !== false; $given = $ok ? 'found' : 'not found'; break;
            case 'notuses': $ok = mb_stripos($lang === 'html' ? $code : $plain, $c['t']) === false; $given = $ok ? 'not used' : 'used'; break;
            case 'maxlines': $n = count(array_filter(preg_split('/\R/u', $plain), function ($l) { return trim($l) !== ''; })); $ok = $n <= $c['n']; $given = $n . ' lines'; break;
            case 'title': $t = $dom->getElementsByTagName('title')->item(0); $tt = $t ? trim($t->textContent) : ''; $ok = $t && lc5_norm($tt) === lc5_norm($c['t']); $given = $t ? '“' . $tt . '”' : 'no <title>'; break;
            case 'tag': $n = 0; foreach ($dom->getElementsByTagName($c['tag']) as $el) { if ($c['t'] === '' || mb_stripos($el->textContent, $c['t']) !== false) { $n++; } } $ok = $n > 0; $given = $ok ? 'found' : ($dom->getElementsByTagName($c['tag'])->length ? 'found, other text' : 'no <' . $c['tag'] . '>'); break;
            case 'element': foreach ($dom->getElementsByTagName($c['tag']) as $el) { if ($el->hasAttribute($c['attr']) && trim($el->getAttribute($c['attr'])) !== '' && ($c['val'] === null || trim($el->getAttribute($c['attr'])) === $c['val'])) { $ok = true; } } $given = $ok ? 'found' : 'not found'; break;
            case 'count': $n = $dom->getElementsByTagName($c['tag'])->length; $ok = $n >= $c['n']; $given = $n . ' found'; break;
            case 'css': $rules = lcc_css($dom); $v = $rules[$c['sel']][$c['prop']] ?? null; $ok = $v !== null && ($v === $c['val'] || lcc_color_eq($v, $c['val'])); $given = $v !== null ? $c['prop'] . ': ' . $v : 'no ' . $c['prop'] . ' for ' . $c['sel']; break;
        }
        $items[] = ['label' => lcc_describe($c, $lang), 'ok' => $ok, 'given' => $given, 'answer' => $c['k'] === 'test' ? 'output “' . str_replace("\n", ' / ', $c['out']) . '”' : lcc_describe($c, $lang), 'why' => ''];
    }
    $right = count(array_filter($items, function ($x) { return $x['ok']; }));
    $prev = '<div class="small text-muted mb-1">' . LCC_LANGS[$lang] . ($lang !== 'html' ? ' · tests run in the learner\'s browser, results judged by the server' : ' · checked by the server') . '</div><pre class="border rounded p-2 bg-light small mb-1" style="max-height:360px;overflow:auto;white-space:pre-wrap">' . lc5_e($code) . '</pre>';
    if ($lang === 'html') { $prev .= '<iframe sandbox="" srcdoc="' . lc5_e($code) . '" title="Page preview" style="width:100%;height:260px;border:1px solid #E1E4F0;border-radius:6px;background:#fff"></iframe>'; }
    $g = ['right' => $right, 'total' => count($items), 'items' => $items, 'preview' => $prev];
    if (!empty($d['review'])) { $g['review'] = true; }
    return $g;
}
/** Colours written differently (blue / #00f / #0000ff / rgb(0, 0, 255)) are the same. */
function lcc_color_eq(string $a, string $b): bool
{
    $n = ['blue' => '#0000ff', 'red' => '#ff0000', 'green' => '#008000', 'black' => '#000000', 'white' => '#ffffff', 'yellow' => '#ffff00', 'orange' => '#ffa500', 'purple' => '#800080', 'grey' => '#808080', 'gray' => '#808080', 'navy' => '#000080'];
    $f = function ($v) use ($n) { $v = strtolower(trim($v)); if (isset($n[$v])) { return $n[$v]; } if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $v, $m)) { return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3]; } if (preg_match('/^rgb\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*\)$/', $v, $m)) { return sprintf('#%02x%02x%02x', $m[1], $m[2], $m[3]); } return $v; };
    return $f($a) === $f($b);
}

/* ------------------------------------------------------------------ the workspace */

function lcc_form(array $d, string $seed, array $state, string $fileUrl): string
{
    $k = 'c' . substr($seed, 0, 10);
    // only what is needed to RUN the tests goes to the browser: inputs and calls, never the expected results
    $tests = array_map(function ($c) { return $c['k'] === 'test' ? ['k' => 'test', 'in' => $c['in'], 'name' => $c['name']] : ($c['k'] === 'call' ? ['k' => 'call', 'call' => $c['call'], 'name' => $c['call']] : ($c['k'] === 'result' ? ['k' => 'result', 'name' => 'query'] : null)); }, $d['items']);
    $cfg = ['lang' => $d['lang'], 'start' => $d['start'], 'tests' => $tests, 'setup' => $d['setup'] ?? '', 'py' => LCC_PYODIDE, 'sql' => LCC_SQLJS];
    $lang = $d['lang'];
    $h = '<div class="lcc" data-no-search data-lcc="' . $k . '" data-cfg="' . lc5_e(json_encode($cfg, JSON_UNESCAPED_UNICODE)) . '"><input type="hidden" name="r[code]"><input type="hidden" name="r[runs]">';
    $h .= '<div class="lcc-title"><i class="bi bi-code-slash"></i> ' . ['html' => 'index.html', 'javascript' => 'main.js', 'python' => 'main.py', 'sql' => 'query.sql'][$lang] . ' — RM Code · ' . LCC_LANGS[$lang] . '<span class="lcc-state small ms-2"></span></div>';
    $h .= '<div class="lcc-ed"><pre class="lcc-gut" aria-hidden="true"></pre><div class="lcc-wrap"><pre class="lcc-hl" aria-hidden="true"><code></code></pre><textarea class="lcc-ta" spellcheck="false" autocapitalize="off" autocomplete="off" wrap="off" aria-label="Code editor"></textarea></div></div>';
    $h .= '<div class="lcc-bar">' . ($lang === 'python' || $lang === 'javascript' ? '<label class="small">Input (one value per line) <textarea class="form-control form-control-sm lcc-in font-monospace" rows="2" style="width:220px" aria-label="Input for the program"></textarea></label>' : '') . '<button type="button" class="btn btn-sm btn-success lcc-run"><i class="bi bi-play-fill"></i> Run</button><button type="button" class="btn btn-sm btn-light lcc-reset">Start again</button><span class="small text-muted">Tab = indent · your code is kept on this device until you check it</span></div>';
    $h .= '<div class="lcc-outbox"><div class="small text-muted px-2 pt-1">' . ($lang === 'html' ? 'Preview' : ($lang === 'sql' ? 'Result' : 'Output')) . '</div>' . ($lang === 'html' ? '<iframe class="lcc-prev" sandbox="" title="Page preview"></iframe>' : '<div class="lcc-out"></div>') . '</div>';
    $h .= '<iframe class="lcc-runner" sandbox="allow-scripts" title="Code runner" style="display:none"></iframe></div>';
    return $h . lcc_assets();
}

function lcc_assets(): string
{
    static $done = false; if ($done) { return ''; } $done = true;
    return <<<'HTML'
<style>
.lcc{border:1px solid #C9CFEA;border-radius:10px;overflow:hidden;background:#fff;font-size:13px}.lcc-title{background:#1B1F3B;color:#fff;padding:4px 10px}.lcc-state{color:#BFE3CF}
.lcc-ed{display:flex;background:#FBFCFE;border-bottom:1px solid #E1E4F0;height:300px;resize:vertical;overflow:hidden;min-height:140px}
.lcc-gut{margin:0;padding:8px 6px;text-align:right;color:#9AA0BD;background:#F1F3F9;user-select:none;overflow:hidden;min-width:38px;font:13px/1.5 Consolas,Menlo,monospace}
.lcc-wrap{position:relative;flex:1;overflow:hidden}.lcc-hl,.lcc-ta{position:absolute;inset:0;margin:0;padding:8px;border:0;font:13px/1.5 Consolas,Menlo,monospace;white-space:pre;tab-size:4;overflow:auto}
.lcc-hl{pointer-events:none;color:#1B1F3B}.lcc-ta{background:transparent;color:transparent;caret-color:#1B1F3B;resize:none;outline:none}.lcc-ta::selection{background:rgba(30,47,224,.25);color:transparent}
.lcc-hl .k{color:#1E2FE0;font-weight:600}.lcc-hl .s{color:#0A7A4B}.lcc-hl .c{color:#8A8FA8;font-style:italic}.lcc-hl .n{color:#B54708}.lcc-hl .t{color:#7030A0}.lcc-hl .a{color:#B54708}
.lcc-bar{display:flex;flex-wrap:wrap;gap:6px;align-items:flex-end;padding:6px;border-bottom:1px solid #E1E4F0}
.lcc-out{font:12px/1.45 Consolas,Menlo,monospace;white-space:pre-wrap;padding:6px 8px;min-height:60px;max-height:240px;overflow:auto}.lcc-out .err{color:#B42318}.lcc-out table{border-collapse:collapse}.lcc-out td,.lcc-out th{border:1px solid #D7DBE7;padding:1px 6px}
.lcc-prev{width:100%;height:240px;border:0;background:#fff}
</style>
<script>
(function () {
  var KW = {
    python: 'False None True and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield print input range len int float str list dict set tuple',
    javascript: 'break case catch class const continue default delete do else export extends finally for function if import in instanceof let new of return switch this throw try typeof var void while null undefined true false console',
    sql: 'select from where group by order having insert into values update set delete create table join left right inner outer on as and or not null is in like between distinct count sum avg min max limit primary key integer text real asc desc case when then else end'
  };
  function esc(s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
  function highlight(code, lang) {
    if (lang === 'html') {
      return esc(code).replace(/(&lt;!--[\s\S]*?--&gt;)|(&lt;\/?[a-zA-Z][\w-]*)|([a-zA-Z-]+)(=)("[^"]*"|'[^']*')|("[^"]*")/g, function (m, c, t, a, eq, v, s) { if (c) { return '<span class="c">' + c + '</span>'; } if (t) { return '<span class="t">' + t + '</span>'; } if (a) { return '<span class="a">' + a + '</span>' + eq + '<span class="s">' + v + '</span>'; } return '<span class="s">' + s + '</span>'; });
    }
    var words = KW[lang].split(' '), set = {}; words.forEach(function (w) { set[lang === 'sql' ? w.toLowerCase() : w] = 1; });
    var com = lang === 'python' ? '#[^\\n]*' : lang === 'sql' ? '--[^\\n]*|\\/\\*[\\s\\S]*?\\*\\/' : '\\/\\/[^\\n]*|\\/\\*[\\s\\S]*?\\*\\/';
    var re = new RegExp('(' + com + ')|("(?:[^"\\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\\n]|\\\\.)*\'|`(?:[^`\\\\]|\\\\.)*`)|(\\b\\d+(?:\\.\\d+)?\\b)|([A-Za-z_]\\w*)', 'g'), out = '', last = 0, m;
    while ((m = re.exec(code))) { out += esc(code.slice(last, m.index)); var x = esc(m[0]); if (m[1]) { out += '<span class="c">' + x + '</span>'; } else if (m[2]) { out += '<span class="s">' + x + '</span>'; } else if (m[3]) { out += '<span class="n">' + x + '</span>'; } else { out += set[lang === 'sql' ? m[4].toLowerCase() : m[4]] ? '<span class="k">' + x + '</span>' : x; } last = re.lastIndex; }
    return out + esc(code.slice(last));
  }
  /* the runner: a sandboxed iframe (opaque origin: no cookies, no page, no session) that runs each program in a Web Worker stopped after a time limit */
  var RUNNER = [
    '<!DOCTYPE html><script>',
    'var W = {}, SRC = {}, BORN = {};',
    'SRC.javascript = ' + JSON.stringify([
      'try { self.fetch = undefined; self.XMLHttpRequest = undefined; self.WebSocket = undefined; self.importScripts = undefined; self.indexedDB = undefined; } catch (x) { }',
      'self.onmessage = function (e) { var m = e.data, out = [], lines = String(m.input || "").split("\\n"), i = 0;',
      ' function show(v) { if (typeof v === "string") { return v; } try { var j = JSON.stringify(v); return j === undefined ? String(v) : j; } catch (x) { return String(v); } }',
      ' var con = { log: function () { out.push([].map.call(arguments, show).join(" ")); } }; con.info = con.warn = con.error = con.log;',
      ' function input() { return i < lines.length ? lines[i++] : ""; }',
      ' try { var f = new Function("console", "input", "prompt", m.code + (m.call ? "\\n;return (" + m.call + ");" : "")); var r = f(con, input, input); postMessage({ out: out.join("\\n").slice(0, 20000), ret: m.call ? show(r) : "" }); }',
      ' catch (x) { postMessage({ out: out.join("\\n").slice(0, 20000), err: (x && x.name ? x.name + ": " : "") + (x && x.message ? x.message : String(x)) }); } };'
    ].join('\n')) + ';',
    'SRC.python = function (base) { return ' + JSON.stringify([
      'var ready; try { importScripts(BASE + "pyodide.js"); ready = loadPyodide({ indexURL: BASE }); } catch (x) { ready = Promise.reject(x); } ready.catch(function () { });',
      'var PY = ' + JSON.stringify([
        'import sys, io, traceback',
        '__o = io.StringIO(); __i = io.StringIO(__stdin)',
        'def __inp(p=""):',
        '    l = __i.readline()',
        '    if l == "": raise EOFError("EOF when reading a line (the test gives no more input)")',
        '    return l.rstrip("\\n")',
        '__ns = {"__name__": "__main__", "input": __inp}',
        '__err = ""; __ret = ""; __so, __se = sys.stdout, sys.stderr; sys.stdout = __o; sys.stderr = __o',
        'try:',
        '    exec(compile(__src, "main.py", "exec"), __ns)',
        '    if __call: __ret = str(eval(__call, __ns))',
        'except SystemExit:',
        '    pass',
        'except BaseException as ex:',
        '    ln = [f.lineno for f in traceback.extract_tb(ex.__traceback__) if f.filename == "main.py"]',
        '    __err = "".join(traceback.format_exception_only(type(ex), ex)).strip() + (" (line %d)" % ln[-1] if ln and not isinstance(ex, SyntaxError) else "")',
        'finally:',
        '    sys.stdout, sys.stderr = __so, __se',
        '[__o.getvalue()[:20000], __err, __ret]'
      ].join('\n')) + ';',
      'self.onmessage = async function (e) { var m = e.data, py; try { py = await ready; } catch (x) { postMessage({ err: "Python could not be loaded (check the internet connection)." }); return; }',
      ' py.globals.set("__src", m.code); py.globals.set("__stdin", m.input || ""); py.globals.set("__call", m.call || "");',
      ' try { var res = await py.runPythonAsync(PY), a = res.toJs(); res.destroy(); postMessage({ out: a[0], err: a[1], ret: a[2] }); } catch (x) { postMessage({ out: "", err: String(x.message || x).split("\\n").filter(Boolean).slice(-1)[0] || "error" }); } };'
    ].join('\n'))+ '.split("BASE").join(JSON.stringify(base)); };',
    'SRC.sql = function (base) { return ' + JSON.stringify([
      'var ready; try { importScripts(BASE + "sql-wasm.js"); ready = initSqlJs({ locateFile: function (f) { return BASE + f; } }); } catch (x) { ready = Promise.reject(x); } ready.catch(function () { });',
      'self.onmessage = async function (e) { var m = e.data, SQL; try { SQL = await ready; } catch (x) { postMessage({ err: "SQL could not be loaded (check the internet connection)." }); return; } var db = new SQL.Database();',
      ' try { if (m.setup) { db.exec(m.setup); } var r = db.exec(m.code), last = r.length ? r[r.length - 1] : { columns: [], values: [] }; postMessage({ cols: last.columns, rows: last.values.slice(0, 1000) }); }',
      ' catch (x) { postMessage({ err: String(x.message || x) }); } finally { db.close(); } };'
    ].join('\n')) + '.split("BASE").join(JSON.stringify(base)); };',
    'function get(m) { if (!W[m.lang]) { var s = m.lang === "javascript" ? SRC.javascript : SRC[m.lang](m.base); W[m.lang] = new Worker(URL.createObjectURL(new Blob([s], { type: "text/javascript" }))); BORN[m.lang] = 1; } return W[m.lang]; }',
    'onmessage = function (e) { var m = e.data, w = get(m), done = false, first = BORN[m.lang]; BORN[m.lang] = 0;',
    ' var lim = m.lang === "python" ? (first ? 90000 : 10000) : m.lang === "sql" ? (first ? 45000 : 5000) : 3000;',
    ' function back(r) { if (done) { return; } done = true; clearTimeout(t); r.id = m.id; parent.postMessage(r, "*"); }',
    ' var t = setTimeout(function () { if (done) { return; } w.terminate(); delete W[m.lang]; back({ err: "Time limit reached: the program ran too long (an endless loop?)." }); }, lim);',
    ' w.onmessage = function (r) { back(r.data || {}); }; w.onerror = function (er) { er.preventDefault(); back({ err: er.message || "error" }); };',
    ' w.postMessage({ code: m.code, input: m.input, call: m.call, setup: m.setup }); };',
    '<\/script>'
  ].join('\n');
  function ready(f) { if (document.readyState !== 'loading') { f(); } else { document.addEventListener('DOMContentLoaded', f); } }
  ready(function () {
    document.querySelectorAll('[data-lcc]').forEach(function (w) {
      var cfg = JSON.parse(w.dataset.cfg), key = 'lcc:' + w.dataset.lcc, ta = w.querySelector('.lcc-ta'), hl = w.querySelector('.lcc-hl code'), hlp = w.querySelector('.lcc-hl'), gut = w.querySelector('.lcc-gut'), out = w.querySelector('.lcc-out'), prev = w.querySelector('.lcc-prev'), state = w.querySelector('.lcc-state');
      var runner = w.querySelector('.lcc-runner'), seq = 0, waiting = {}, base = cfg.lang === 'python' ? cfg.py : cfg.sql;
      var loaded = new Promise(function (res) { runner.addEventListener('load', res); }); runner.srcdoc = RUNNER;
      window.addEventListener('message', function (e) { if (e.source !== runner.contentWindow || !e.data || !waiting[e.data.id]) { return; } var f = waiting[e.data.id]; delete waiting[e.data.id]; f(e.data); });
      function run(code, input, call) { return loaded.then(function () { return new Promise(function (res) { var id = ++seq; waiting[id] = res; runner.contentWindow.postMessage({ id: id, lang: cfg.lang, base: base, code: code, input: input || '', call: call || '', setup: cfg.setup }, '*'); }); }); }
      try { var saved = localStorage.getItem(key); ta.value = saved !== null ? saved : cfg.start; } catch (e) { ta.value = cfg.start; }
      var hC = w.querySelector('input[type=hidden][name$="[code]"]'); if (hC.value) { ta.value = hC.value; } // an answer saved on the server wins (examinations)
      function paint() { hl.innerHTML = highlight(ta.value, cfg.lang) + '\n'; var n = ta.value.split('\n').length, g = ''; for (var i = 1; i <= n; i++) { g += i + '\n'; } gut.textContent = g; sync(); }
      function sync() { hlp.scrollTop = ta.scrollTop; hlp.scrollLeft = ta.scrollLeft; gut.scrollTop = ta.scrollTop; }
      function store() { try { localStorage.setItem(key, ta.value); } catch (e) { } }
      ta.addEventListener('input', function () { paint(); store(); if (prev) { clearTimeout(ta._t); ta._t = setTimeout(function () { prev.srcdoc = ta.value; }, 500); } });
      ta.addEventListener('scroll', sync);
      ta.addEventListener('keydown', function (e) {
        var s = ta.selectionStart, en = ta.selectionEnd, v = ta.value;
        if (e.key === 'Tab') { e.preventDefault(); ta.setRangeText('    ', s, en, 'end'); paint(); store(); }
        else if (e.key === 'Enter') { var ls = v.lastIndexOf('\n', s - 1) + 1, ind = /^[ \t]*/.exec(v.slice(ls, s))[0], before = v.slice(ls, s).trimEnd(); if ((cfg.lang === 'python' && /:$/.test(before)) || (/[{(\[]$/.test(before) && cfg.lang !== 'sql')) { ind += '    '; } e.preventDefault(); ta.setRangeText('\n' + ind, s, en, 'end'); paint(); store(); }
      });
      function show(r) {
        if (!out) { return; } var h = '';
        if (r.err) { h += '<span class="err">' + esc(r.err) + '</span>'; }
        if (cfg.lang === 'sql' && r.cols) { h += '<table><tr>' + r.cols.map(function (c) { return '<th>' + esc(String(c)) + '</th>'; }).join('') + '</tr>' + r.rows.slice(0, 200).map(function (row) { return '<tr>' + row.map(function (c) { return '<td>' + esc(c === null ? 'NULL' : String(c)) + '</td>'; }).join('') + '</tr>'; }).join('') + '</table>' + (r.rows.length ? '' : '<div class="text-muted">No rows.</div>'); }
        else if (r.out !== undefined) { h = esc(r.out || '') + (h ? (r.out ? '\n' : '') + h : ''); if (!h) { h = '<span class="text-muted">(nothing printed)</span>'; } }
        out.innerHTML = h;
      }
      var busy = false;
      w.querySelector('.lcc-run').addEventListener('click', function () {
        if (cfg.lang === 'html') { prev.srcdoc = ta.value; return; } if (busy) { return; } busy = true;
        state.textContent = cfg.lang === 'javascript' ? 'running…' : 'running… (the first run loads ' + (cfg.lang === 'python' ? 'Python' : 'SQL') + ', it can take a while)';
        var inp = w.querySelector('.lcc-in'); run(ta.value, inp ? inp.value : '', '').then(function (r) { busy = false; state.textContent = ''; show(r); });
      });
      w.querySelector('.lcc-reset').addEventListener('click', function () { if (confirm('Start again with the original code? Your changes are lost.')) { ta.value = cfg.start; paint(); store(); if (prev) { prev.srcdoc = ta.value; } } });
      // before the form is sent, every code question of the form runs its tests (one after the other), then the form goes
      var form = w.closest('form');
      if (form) {
        (form._lcc = form._lcc || []).push(function () {
          w.querySelector('input[type=hidden][name$="[code]"]').value = ta.value;
          if (cfg.lang === 'html') { return Promise.resolve(true); }
          state.textContent = 'running the tests…'; var runs = [], i = 0;
          return new Promise(function (done) {
            (function next() {
              if (i >= cfg.tests.length) { w.querySelector('input[type=hidden][name$="[runs]"]').value = JSON.stringify(runs); state.textContent = 'checking…'; done(true); return; }
              var t = cfg.tests[i]; if (!t) { runs.push(null); i++; next(); return; }
              run(ta.value, t.k === 'test' ? t.in : '', t.k === 'call' ? t.call : '').then(function (r) { if (/could not be loaded/.test(r.err || '')) { state.textContent = ''; show(r); done(false); return; } runs.push(t.k === 'result' ? { cols: r.cols || [], rows: r.rows || [], err: r.err || '' } : { out: r.out || '', ret: r.ret || '', err: r.err || '' }); i++; next(); });
            })();
          });
        });
        form.addEventListener('lc5collect', function () { hC.value = ta.value; }); // autosave: the code only (tests run when the answer is sent)
        if (!form._lccBound) {
          form._lccBound = true;
          form.addEventListener('submit', function (e) {
            if (form._lccSent) { return; } e.preventDefault(); if (form._lccBusy) { return; } form._lccBusy = true;
            if (e.submitter && e.submitter.name) { var keep = document.createElement('input'); keep.type = 'hidden'; keep.name = e.submitter.name; keep.value = e.submitter.value; form.appendChild(keep); }
            var btns = form.querySelectorAll('button:not([type=button])'); btns.forEach(function (b) { b.disabled = true; });
            var list = form._lcc.slice(), ok = true;
            (function step() { if (!list.length) { form._lccBusy = false; if (ok) { form._lccSent = true; HTMLFormElement.prototype.submit.call(form); } else { btns.forEach(function (b) { b.disabled = false; }); } return; } list.shift()().then(function (r) { ok = ok && r; if (!r) { list = []; } step(); }); })();
          });
        }
      }
      paint(); if (prev) { prev.srcdoc = ta.value; }
    });
  });
})();
</script>
HTML;
}