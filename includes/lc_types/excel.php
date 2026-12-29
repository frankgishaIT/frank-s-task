<?php
/**
 * NEW FILE: includes/lc_types/excel.php — RM SHEETS, the Excel-like learning environment (spec 24 §3.2, batch 67).
 * An activity type plugged into the practical learning engine (includes/lc_engine.php → lc5_register).
 *
 * The learner works in a spreadsheet inside the lesson: worksheets (add, rename), typing data and formulas in the
 * formula bar, functions (SUM, AVERAGE, MIN, MAX, COUNT, COUNTA, IF, ROUND, ABS, SUMIF, COUNTIF, AND, OR, NOT,
 * PRODUCT, CONCAT), relative and absolute references ($B$1) kept right when copying or filling down, cell formats
 * (bold, italic, number, currency, percent, fill colour, alignment), "format as table", sort, filter,
 * conditional formatting and charts (bar, line, pie).
 *
 * MARKING IS DONE ON THE SERVER: the workbook's typed contents are sent, and every value is CALCULATED AGAIN HERE
 * by lcx_eval (the values shown in the browser are never trusted). The author writes one requirement per line, e.g.
 *     value B6 = 4500
 *     formula B6 uses SUM
 *     chart bar A1:B5
 */

const LCX_FILLS = ['blue' => '#DDE3FF', 'green' => '#D7F2E3', 'orange' => '#FFE3CC', 'red' => '#FAD4D4', 'grey' => '#E6E8EF', 'purple' => '#E9DDF7'];
const LCX_FORMATS = ['general' => 'General', 'number' => 'Number (1,234.50)', 'currency' => 'Currency (RWF 1,235)', 'percent' => 'Percent (15%)'];
const LCX_FUNCS = ['SUM', 'AVERAGE', 'MIN', 'MAX', 'COUNT', 'COUNTA', 'IF', 'ROUND', 'ABS', 'SUMIF', 'COUNTIF', 'AND', 'OR', 'NOT', 'PRODUCT', 'CONCAT', 'CONCATENATE'];

lc5_register('excel', [
    'label' => 'Spreadsheet task (RM Sheets)', 'icon' => 'file-earmark-spreadsheet', 'auto' => true,
    'help' => "The learner works in an Excel-like spreadsheet. Write one requirement per line (each one is marked). Values are calculated again by the server from what the learner typed. Then, after a line === start ===, the data the learner starts with: one row per line, cells separated by | (a line \"sheet Name\" starts another worksheet).\n\n"
        . "value B6 = 4500\nformula B6 uses SUM\nformula B7 = AVERAGE(B2:B5)\nformulas C2:C5\nformula C2:C5 uses \$B\$8\nvalue A1 \"Product\"\nbold A1:C1\nformat B2:B6 currency\nfill A1:C1 blue\nalign A1:C1 centre\ntable A1:C5\nsorted A2:C5 by B descending\nfilter B\nconditional B2:B5 > 1000\nchart bar A1:B5\nsheet \"Budget\"\nused fill down\n=== start ===\nProduct | Sales | Share\nRice | 1200\nBeans | 800\nSugar | 1500\nOil | 1000\n\n"
        . "Cells can name their sheet: value Budget!B4 = 100. Formats: general, number, currency, percent. Fill colours: blue, green, orange, red, grey, purple. Conditions: > < >= <= = <>. Charts: bar, line, pie. Actions: used fill down, sort, filter, copy.",
    'parse' => 'lcx_parse', 'form' => 'lcx_form', 'grade' => 'lcx_grade',
]);

/* ------------------------------------------------------------------ references */

function lcx_col(string $l): int { $n = 0; foreach (str_split(strtoupper($l)) as $ch) { $n = $n * 26 + (ord($ch) - 64); } return $n; }
function lcx_letters(int $n): string { $s = ''; while ($n > 0) { $m = ($n - 1) % 26; $s = chr(65 + $m) . $s; $n = intdiv($n - 1, 26); } return $s; }
/** "B6" → [6, 2]; null when not a cell. */
function lcx_rc(string $ref): ?array { return preg_match('/^\$?([A-Z]{1,2})\$?(\d{1,4})$/i', trim($ref), $m) ? [(int) $m[2], lcx_col($m[1])] : null; }
function lcx_ref(int $r, int $c): string { return lcx_letters($c) . $r; }
/** "A1:C5" → [r1, c1, r2, c2] (ordered); a single cell is a range of one. */
function lcx_range(string $s): ?array
{
    $p = explode(':', strtoupper(str_replace('$', '', trim($s))));
    $a = lcx_rc($p[0]); $b = isset($p[1]) ? lcx_rc($p[1]) : $a;
    if (!$a || !$b || count($p) > 2) { return null; }
    return [min($a[0], $b[0]), min($a[1], $b[1]), max($a[0], $b[0]), max($a[1], $b[1])];
}
function lcx_cells(array $rg): array { $o = []; for ($r = $rg[0]; $r <= $rg[2]; $r++) { for ($c = $rg[1]; $c <= $rg[3]; $c++) { $o[] = lcx_ref($r, $c); } } return $o; }
/** "Budget!B4" → ['Budget', 'B4']; no sheet → [null, 'B4']. */
function lcx_split(string $s): array { if (preg_match("/^(?:'([^']+)'|([^!'\s]+))!(.+)$/u", trim($s), $m)) { return [$m[1] !== '' ? $m[1] : $m[2], $m[3]]; } return [null, trim($s)]; }

/* ------------------------------------------------------------------ the formula engine (server side) */

/** Tokens of a formula (without the leading =). */
function lcx_tokens(string $f): array
{
    $t = []; $i = 0; $n = strlen($f);
    while ($i < $n) {
        $ch = $f[$i];
        if (ctype_space($ch)) { $i++; continue; }
        if ($ch === '"') { $j = $i + 1; $s = ''; while ($j < $n) { if ($f[$j] === '"') { if (($f[$j + 1] ?? '') === '"') { $s .= '"'; $j += 2; continue; } break; } $s .= $f[$j++]; } if ($j >= $n) { throw new RuntimeException('#VALUE!'); } $t[] = ['s', $s]; $i = $j + 1; continue; }
        if (preg_match("/\G(?:'[^']+'|[A-Za-z_][A-Za-z0-9_.]*)!\\$?[A-Za-z]{1,2}\\$?\d{1,4}(?::\\$?[A-Za-z]{1,2}\\$?\d{1,4})?/A", $f, $m, 0, $i)) { $t[] = ['r', $m[0]]; $i += strlen($m[0]); continue; }
        if (preg_match('/\G\$?[A-Za-z]{1,2}\$?\d{1,4}(?::\$?[A-Za-z]{1,2}\$?\d{1,4})?(?![A-Za-z0-9_(])/A', $f, $m, 0, $i)) { $t[] = ['r', $m[0]]; $i += strlen($m[0]); continue; }
        if (preg_match('/\G\d+(?:\.\d+)?(?:[eE][-+]?\d+)?%?|\G\.\d+%?/A', $f, $m, 0, $i)) { $v = (float) rtrim($m[0], '%'); if (substr($m[0], -1) === '%') { $v /= 100; } $t[] = ['n', $v]; $i += strlen($m[0]); continue; }
        if (preg_match('/\G[A-Za-z_][A-Za-z0-9_.]*/A', $f, $m, 0, $i)) { $w = strtoupper($m[0]); $t[] = in_array($w, ['TRUE', 'FALSE'], true) ? ['b', $w === 'TRUE'] : ['f', $w]; $i += strlen($m[0]); continue; }
        if (preg_match('/\G(<=|>=|<>|[-+*\/^&=<>(),;:])/A', $f, $m, 0, $i)) { $t[] = ['o', $m[0] === ';' ? ',' : $m[0]]; $i += strlen($m[0]); continue; }
        throw new RuntimeException('#NAME?');
    }
    return $t;
}

/** A workbook ready to calculate: sheets → cells → typed contents. */
final class LcxBook
{
    public $sheets = []; private $memo = []; private $stack = [];
    public function __construct(array $sheets) { $this->sheets = $sheets; }
    public function sheetIndex(?string $name, int $cur): ?int
    {
        if ($name === null) { return $cur; }
        foreach ($this->sheets as $i => $s) { if (mb_strtolower($s['name']) === mb_strtolower($name)) { return $i; } }
        return null;
    }
    public function raw(int $si, string $ref): string { return (string) ($this->sheets[$si]['cells'][strtoupper($ref)]['v'] ?? ''); }
    /** The calculated value of a cell: float, string, bool, '' (empty) or an error '#…!'. */
    public function value(int $si, string $ref)
    {
        $ref = strtoupper(str_replace('$', '', $ref)); $k = $si . '!' . $ref;
        if (array_key_exists($k, $this->memo)) { return $this->memo[$k]; }
        if (isset($this->stack[$k])) { return '#CIRC!'; }
        $raw = $this->raw($si, $ref);
        if ($raw === '') { return $this->memo[$k] = ''; }
        if ($raw[0] === '=') {
            $this->stack[$k] = true;
            try { $v = $this->calc(substr($raw, 1), $si); if (is_array($v)) { $v = $v[0][0] ?? ''; } } catch (RuntimeException $e) { $v = $e->getMessage()[0] === '#' ? $e->getMessage() : '#VALUE!'; }
            unset($this->stack[$k]);
            return $this->memo[$k] = $v;
        }
        return $this->memo[$k] = lcx_literal($raw);
    }
    public function calc(string $f, int $si)
    {
        $tok = lcx_tokens($f); $pos = 0;
        if (count($tok) > 400) { throw new RuntimeException('#VALUE!'); }
        $v = $this->expr($tok, $pos, $si, 0);
        if ($pos !== count($tok)) { throw new RuntimeException('#VALUE!'); }
        return $v;
    }
    private function peek(array $t, int $p) { return $t[$p] ?? null; }
    private function isOp(array $t, int $p, array $ops): bool { $x = $t[$p] ?? null; return $x && $x[0] === 'o' && in_array($x[1], $ops, true); }
    private function expr(array $t, int &$p, int $si, int $lvl)
    {
        $levels = [['=', '<>', '<', '>', '<=', '>='], ['&'], ['+', '-'], ['*', '/'], ['^']];
        if ($lvl >= count($levels)) { return $this->unary($t, $p, $si); }
        $l = $this->expr($t, $p, $si, $lvl + 1);
        while ($this->isOp($t, $p, $levels[$lvl])) {
            $op = $t[$p][1]; $p++; $r = $this->expr($t, $p, $si, $lvl + 1);
            $l = $this->binary($op, $this->scalar($l), $this->scalar($r));
        }
        return $l;
    }
    private function unary(array $t, int &$p, int $si)
    {
        if ($this->isOp($t, $p, ['-', '+'])) { $neg = $t[$p][1] === '-'; $p++; $v = $this->num($this->scalar($this->unary($t, $p, $si))); return $neg ? -$v : $v; }
        $v = $this->primary($t, $p, $si);
        while ($this->isOp($t, $p, ['%'])) { $p++; $v = $this->num($this->scalar($v)) / 100; }
        return $v;
    }
    private function primary(array $t, int &$p, int $si)
    {
        $x = $this->peek($t, $p); if (!$x) { throw new RuntimeException('#VALUE!'); }
        if ($x[0] === 'n' || $x[0] === 's' || $x[0] === 'b') { $p++; return $x[1]; }
        if ($x[0] === 'o' && $x[1] === '(') { $p++; $v = $this->expr($t, $p, $si, 0); if (!$this->isOp($t, $p, [')'])) { throw new RuntimeException('#VALUE!'); } $p++; return $v; }
        if ($x[0] === 'r') { $p++; return $this->refValue($x[1], $si); }
        if ($x[0] === 'f') {
            $p++; if (!$this->isOp($t, $p, ['('])) { throw new RuntimeException('#NAME?'); } $p++;
            $args = [];
            if (!$this->isOp($t, $p, [')'])) { while (true) { $args[] = $this->expr($t, $p, $si, 0); if ($this->isOp($t, $p, [','])) { $p++; continue; } break; } }
            if (!$this->isOp($t, $p, [')'])) { throw new RuntimeException('#VALUE!'); } $p++;
            return $this->func($x[1], $args);
        }
        throw new RuntimeException('#VALUE!');
    }
    /** A reference → a 2-D array of values (one cell = [[v]]). */
    private function refValue(string $ref, int $si): array
    {
        [$sh, $r] = lcx_split($ref); $s2 = $this->sheetIndex($sh, $si); if ($s2 === null) { throw new RuntimeException('#REF!'); }
        $rg = lcx_range($r); if (!$rg || ($rg[2] - $rg[0] + 1) * ($rg[3] - $rg[1] + 1) > 5000) { throw new RuntimeException('#REF!'); }
        $o = []; for ($a = $rg[0]; $a <= $rg[2]; $a++) { $row = []; for ($b = $rg[1]; $b <= $rg[3]; $b++) { $row[] = $this->value($s2, lcx_ref($a, $b)); } $o[] = $row; }
        return $o;
    }
    private function scalar($v) { if (is_array($v)) { $v = $v[0][0] ?? ''; } if (is_string($v) && $v !== '' && $v[0] === '#') { throw new RuntimeException($v); } return $v; }
    private function num($v): float
    {
        if (is_bool($v)) { return $v ? 1.0 : 0.0; } if ($v === '' || $v === null) { return 0.0; } if (is_float($v) || is_int($v)) { return (float) $v; }
        $n = lcx_literal((string) $v); if (is_float($n)) { return $n; } throw new RuntimeException('#VALUE!');
    }
    private function binary(string $op, $a, $b)
    {
        switch ($op) {
            case '+': return $this->num($a) + $this->num($b);
            case '-': return $this->num($a) - $this->num($b);
            case '*': return $this->num($a) * $this->num($b);
            case '/': $d = $this->num($b); if ($d == 0) { throw new RuntimeException('#DIV/0!'); } return $this->num($a) / $d;
            case '^': return pow($this->num($a), $this->num($b));
            case '&': return lcx_text($a) . lcx_text($b);
        }
        $cmp = (is_string($a) && !is_numeric($a) && $a !== '') || (is_string($b) && !is_numeric($b) && $b !== '') ? strcmp(mb_strtolower(lcx_text($a)), mb_strtolower(lcx_text($b))) : ($this->num($a) <=> $this->num($b));
        return ['=' => $cmp === 0, '<>' => $cmp !== 0, '<' => $cmp < 0, '>' => $cmp > 0, '<=' => $cmp <= 0, '>=' => $cmp >= 0][$op];
    }
    private function flat(array $args, bool $fromRefOnly = false): array
    {
        $o = [];
        foreach ($args as $a) { if (is_array($a)) { foreach ($a as $row) { foreach ($row as $v) { if (is_string($v) && $v !== '' && $v[0] === '#') { throw new RuntimeException($v); } $o[] = ['v' => $v, 'ref' => true]; } } } else { $o[] = ['v' => $a, 'ref' => false]; } }
        return $o;
    }
    private function nums(array $args): array { $o = []; foreach ($this->flat($args) as $x) { $v = $x['v']; if (is_float($v) || is_int($v)) { $o[] = (float) $v; } elseif (!$x['ref'] && !is_array($v)) { $o[] = $this->num($v); } } return $o; }
    private function func(string $f, array $a)
    {
        switch ($f) {
            case 'SUM': return array_sum($this->nums($a));
            case 'PRODUCT': $n = $this->nums($a); return $n ? array_product($n) : 0.0;
            case 'AVERAGE': $n = $this->nums($a); if (!$n) { throw new RuntimeException('#DIV/0!'); } return array_sum($n) / count($n);
            case 'MIN': $n = $this->nums($a); return $n ? min($n) : 0.0;
            case 'MAX': $n = $this->nums($a); return $n ? max($n) : 0.0;
            case 'COUNT': return (float) count($this->nums($a));
            case 'COUNTA': return (float) count(array_filter($this->flat($a), function ($x) { return $x['v'] !== ''; }));
            case 'IF': if (count($a) < 2) { throw new RuntimeException('#VALUE!'); } $c = $this->scalar($a[0]); return $this->truthy($c) ? $this->scalar($a[1]) : (isset($a[2]) ? $this->scalar($a[2]) : false);
            case 'ROUND': $d = isset($a[1]) ? (int) $this->num($this->scalar($a[1])) : 0; return round($this->num($this->scalar($a[0] ?? 0.0)), $d);
            case 'ABS': return abs($this->num($this->scalar($a[0] ?? 0.0)));
            case 'AND': foreach ($this->flat($a) as $x) { if (!$this->truthy($x['v'])) { return false; } } return true;
            case 'OR': foreach ($this->flat($a) as $x) { if ($this->truthy($x['v'])) { return true; } } return false;
            case 'NOT': return !$this->truthy($this->scalar($a[0] ?? false));
            case 'CONCAT': case 'CONCATENATE': return implode('', array_map(function ($x) { return lcx_text($x['v']); }, $this->flat($a)));
            case 'SUMIF': case 'COUNTIF':
                if (!is_array($a[0] ?? null) || !isset($a[1])) { throw new RuntimeException('#VALUE!'); }
                $crit = $this->scalar($a[1]); $vals = array_merge(...$a[0]); $sum = $f === 'SUMIF' && isset($a[2]) && is_array($a[2]) ? array_merge(...$a[2]) : $vals; $tot = 0.0; $cnt = 0;
                foreach ($vals as $i => $v) { if (lcx_match($v, $crit)) { $cnt++; $s = $sum[$i] ?? ''; if (is_float($s) || is_int($s)) { $tot += $s; } } }
                return $f === 'SUMIF' ? $tot : (float) $cnt;
        }
        throw new RuntimeException('#NAME?');
    }
    private function truthy($v): bool { if (is_bool($v)) { return $v; } if (is_float($v) || is_int($v)) { return $v != 0; } $s = mb_strtolower((string) $v); if ($s === 'true') { return true; } if ($s === 'false' || $s === '') { return false; } throw new RuntimeException('#VALUE!'); }
}

/** A typed value: number (1,200 / 15% / -3.5) or text. */
function lcx_literal(string $raw)
{
    $t = trim($raw); if ($t === '') { return ''; }
    $pct = substr($t, -1) === '%'; $n = lc5_num($pct ? substr($t, 0, -1) : $t);
    if ($n !== null) { return $pct ? $n / 100 : $n; }
    if (in_array(strtoupper($t), ['TRUE', 'FALSE'], true)) { return strtoupper($t) === 'TRUE'; }
    return $raw;
}
function lcx_text($v): string { if (is_bool($v)) { return $v ? 'TRUE' : 'FALSE'; } if (is_float($v) || is_int($v)) { return rtrim(rtrim(number_format((float) $v, 10, '.', ''), '0'), '.'); } return (string) $v; }
/** SUMIF / COUNTIF criteria: ">1000", "<=5", "<>x", "=x", "x". */
function lcx_match($v, $crit): bool
{
    $c = lcx_text($crit); $op = '=';
    if (preg_match('/^(<=|>=|<>|<|>|=)(.*)$/s', $c, $m)) { $op = $m[1]; $c = $m[2]; }
    $cn = lcx_literal($c); $vn = $v;
    if (is_float($cn) && !(is_float($vn) || is_int($vn))) { return $op === '<>'; } // a number rule skips text (as Excel)
    if (is_float($cn)) { $d = $vn <=> $cn; } else { $d = strcmp(mb_strtolower(lcx_text($vn)), mb_strtolower($c)); }
    return ['=' => $d === 0, '<>' => $d !== 0, '<' => $d < 0, '>' => $d > 0, '<=' => $d <= 0, '>=' => $d >= 0][$op];
}
/** Formula text in one form for comparison: upper case, no spaces, no $. */
function lcx_fnorm(string $f, bool $keepDollar = false): string { $f = strtoupper(preg_replace('/\s+/', '', ltrim(trim($f), '='))); return $keepDollar ? $f : str_replace('$', '', $f); }

/* ------------------------------------------------------------------ the author's requirements */

function lcx_parse(string $src, array $extra): array
{
    $parts = preg_split('/^\s*===\s*start\s*===\s*$/mi', $src, 2);
    $checks = []; $cell = "((?:'[^']+'|[A-Za-z_][\\w.]*)!)?(\\$?[A-Za-z]{1,2}\\$?\\d{1,4}(?::\\$?[A-Za-z]{1,2}\\$?\\d{1,4})?)"; $q = '"(.*?)"';
    $sheetOf = function ($s) { return $s === '' || $s === null ? null : trim(rtrim($s, '!'), "'"); };
    $rg = function ($r, $no) { $x = lcx_range($r); if (!$x) { lc5_fail("Line $no: “{$r}” is not a cell or a range."); } return $x; };
    foreach (lc5_lines($parts[0]) as $n => $l) {
        $no = $n + 1;
        if (preg_match('/^value\s+' . $cell . '\s*=\s*(.+)$/iu', $l, $m) && lc5_num(str_replace('%', '', $m[3])) !== null) { $raw = trim($m[3]); $v = lcx_literal($raw); $checks[] = ['k' => 'value', 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no), 'num' => (float) $v, 'tol' => 0.005]; continue; }
        if (preg_match('/^value\s+' . $cell . '\s+' . $q . '$/iu', $l, $m)) { $checks[] = ['k' => 'text', 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no), 't' => $m[3]]; continue; }
        if (preg_match('/^formula\s+' . $cell . '\s+uses\s+(.+)$/iu', $l, $m)) { $u = strtoupper(trim($m[3])); if (!in_array($u, LCX_FUNCS, true) && !preg_match('/^\$?[A-Z]{1,2}\$?\d{1,4}$/', $u)) { lc5_fail("Line $no: after “uses” write a function (SUM, AVERAGE …) or a reference like \$B\$8."); } $checks[] = ['k' => 'uses', 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no), 'u' => $u]; continue; }
        if (preg_match('/^formula\s+' . $cell . '\s*=\s*(.+)$/iu', $l, $m)) { $checks[] = ['k' => 'fexact', 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no), 'f' => lcx_fnorm($m[3], true)]; continue; }
        if (preg_match('/^formulas?\s+' . $cell . '$/iu', $l, $m)) { $checks[] = ['k' => 'hasf', 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no)]; continue; }
        if (preg_match('/^(bold|italic)\s+' . $cell . '$/iu', $l, $m)) { $checks[] = ['k' => 'fmt', 'p' => strtolower($m[1]) === 'bold' ? 'b' : 'i', 'v' => true, 'sh' => $sheetOf($m[2]), 'rg' => $rg($m[3], $no)]; continue; }
        if (preg_match('/^format\s+' . $cell . '\s+(general|number|currency|percent)$/iu', $l, $m)) { $checks[] = ['k' => 'fmt', 'p' => 'nf', 'v' => strtolower($m[3]), 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no)]; continue; }
        if (preg_match('/^fill\s+' . $cell . '\s+(\w+)$/iu', $l, $m)) { $c = strtolower($m[3]); if (!isset(LCX_FILLS[$c])) { lc5_fail("Line $no: fill colours are " . implode(', ', array_keys(LCX_FILLS)) . '.'); } $checks[] = ['k' => 'fmt', 'p' => 'fill', 'v' => $c, 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no)]; continue; }
        if (preg_match('/^align\s+' . $cell . '\s+(left|centre|center|right)$/iu', $l, $m)) { $checks[] = ['k' => 'fmt', 'p' => 'al', 'v' => strtolower($m[3]) === 'centre' ? 'center' : strtolower($m[3]), 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no)]; continue; }
        if (preg_match('/^table\s+' . $cell . '$/iu', $l, $m)) { $checks[] = ['k' => 'table', 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no)]; continue; }
        if (preg_match('/^sorted\s+' . $cell . '\s+by\s+([A-Za-z]{1,2})(?:\s+(ascending|descending))?$/iu', $l, $m)) { $checks[] = ['k' => 'sorted', 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no), 'col' => lcx_col($m[3]), 'dir' => strtolower($m[4] ?? 'ascending') === 'descending' ? -1 : 1]; continue; }
        if (preg_match('/^filter\s+(?:on\s+)?([A-Za-z]{1,2})(?:\s+' . $q . ')?$/iu', $l, $m)) { $checks[] = ['k' => 'filter', 'col' => lcx_col($m[1]), 'c' => isset($m[2]) ? preg_replace('/\s+/', '', $m[2]) : '']; continue; }
        if (preg_match('/^conditional\s+' . $cell . '\s*(>=|<=|<>|>|<|=)\s*(-?[\d.,]+)$/iu', $l, $m)) { $checks[] = ['k' => 'cf', 'sh' => $sheetOf($m[1]), 'rg' => $rg($m[2], $no), 'op' => $m[3], 'val' => (float) lc5_num($m[4])]; continue; }
        if (preg_match('/^chart(?:\s+(bar|line|pie))?\s+' . $cell . '$/iu', $l, $m)) { $checks[] = ['k' => 'chart', 'type' => strtolower($m[1] ?? ''), 'sh' => $sheetOf($m[2]), 'rg' => $rg($m[3], $no)]; continue; }
        if (preg_match('/^sheet\s+' . $q . '$/iu', $l, $m)) { $checks[] = ['k' => 'sheet', 't' => $m[1]]; continue; }
        if (preg_match('/^used\s+(fill down|sort|filter|copy|chart|conditional)$/iu', $l, $m)) { $checks[] = ['k' => 'used', 'c' => str_replace(' ', '', strtolower($m[1]))]; continue; }
        lc5_fail("Line $no: I do not understand “" . mb_strimwidth($l, 0, 50, '…') . '” (see the example).');
    }
    if (!$checks || count($checks) > 40) { lc5_fail('Write 1 to 40 requirements.'); }
    $size = ['rows' => 20, 'cols' => 8];
    if (preg_match('/^\s*size\s+(\d+)\s*x\s*(\d+)\s*$/mi', $parts[1] ?? '', $m)) { $size = ['rows' => max(5, min(60, (int) $m[1])), 'cols' => max(3, min(15, (int) $m[2]))]; }
    $sheets = []; $cur = null; $r = 0;
    foreach (preg_split('/\R/u', (string) ($parts[1] ?? '')) as $line) {
        if (preg_match('/^\s*size\s+\d+\s*x\s*\d+\s*$/i', $line)) { continue; }
        if (preg_match('/^\s*sheet\s+(.+?)\s*$/i', $line, $m)) { $sheets[] = ['name' => mb_substr(trim($m[1], " \"'"), 0, 30), 'cells' => []]; $cur = count($sheets) - 1; $r = 0; continue; }
        if (trim($line) === '') { continue; }
        if ($cur === null) { $sheets[] = ['name' => 'Sheet1', 'cells' => []]; $cur = 0; }
        $r++; if ($r > $size['rows']) { continue; }
        foreach (explode('|', $line) as $c => $v) { $v = trim($v); if ($v !== '' && $c < $size['cols']) { $sheets[$cur]['cells'][lcx_ref($r, $c + 1)] = ['v' => mb_substr($v, 0, 500)]; } }
    }
    if (!$sheets) { $sheets[] = ['name' => 'Sheet1', 'cells' => []]; }
    return ['items' => $checks, 'start' => $sheets, 'size' => $size];
}

/* ------------------------------------------------------------------ the learner's workbook, checked on the server */

/** Cleans what the browser sent: only known keys, sizes and values. */
function lcx_book($raw, array $d): array
{
    $j = is_string($raw) && strlen($raw) < 400000 ? json_decode($raw, true) : null;
    $rows = (int) $d['size']['rows']; $cols = (int) $d['size']['cols']; $sheets = [];
    foreach (array_slice(is_array($j['sheets'] ?? null) ? $j['sheets'] : [], 0, 8) as $s) {
        if (!is_array($s)) { continue; }
        $cells = [];
        foreach ((is_array($s['cells'] ?? null) ? $s['cells'] : []) as $ref => $c) {
            $rc = lcx_rc((string) $ref); if (!$rc || $rc[0] > $rows || $rc[1] > $cols || !is_array($c)) { continue; }
            $x = ['v' => mb_substr((string) ($c['v'] ?? ''), 0, 500)];
            if (!empty($c['b'])) { $x['b'] = 1; } if (!empty($c['i'])) { $x['i'] = 1; }
            if (isset(LCX_FORMATS[$c['nf'] ?? ''])) { $x['nf'] = $c['nf']; } if (isset(LCX_FILLS[$c['fill'] ?? ''])) { $x['fill'] = $c['fill']; } if (in_array($c['al'] ?? '', ['left', 'center', 'right'], true)) { $x['al'] = $c['al']; }
            $cells[lcx_ref($rc[0], $rc[1])] = $x;
        }
        $rgs = function ($list, $keys) { $o = []; foreach (array_slice(is_array($list) ? $list : [], 0, 20) as $x) { if (!is_array($x) || !lcx_range((string) ($x['range'] ?? ''))) { continue; } $y = ['range' => strtoupper(str_replace('$', '', (string) $x['range']))]; foreach ($keys as $k) { $y[$k] = mb_substr((string) ($x[$k] ?? ''), 0, 40); } $o[] = $y; } return $o; };
        $f = is_array($s['filter'] ?? null) && lcx_range((string) ($s['filter']['range'] ?? '')) ? ['range' => strtoupper((string) $s['filter']['range']), 'col' => (int) ($s['filter']['col'] ?? 0), 'op' => mb_substr((string) ($s['filter']['op'] ?? ''), 0, 2), 'val' => mb_substr((string) ($s['filter']['val'] ?? ''), 0, 40)] : null;
        $sheets[] = ['name' => mb_substr(trim((string) ($s['name'] ?? 'Sheet')), 0, 30) ?: 'Sheet', 'cells' => $cells, 'cf' => $rgs($s['cf'] ?? [], ['op', 'val', 'fill']), 'charts' => $rgs($s['charts'] ?? [], ['type', 'title']), 'tables' => $rgs($s['tables'] ?? [], []), 'filter' => $f];
    }
    return $sheets ?: [['name' => 'Sheet1', 'cells' => [], 'cf' => [], 'charts' => [], 'tables' => [], 'filter' => null]];
}

function lcx_describe(array $c): string
{
    $where = function ($c) { $r = lcx_ref($c['rg'][0], $c['rg'][1]) . ($c['rg'][0] !== $c['rg'][2] || $c['rg'][1] !== $c['rg'][3] ? ':' . lcx_ref($c['rg'][2], $c['rg'][3]) : ''); return ($c['sh'] ? $c['sh'] . '!' : '') . $r; };
    switch ($c['k']) {
        case 'value': return $where($c) . ' shows ' . lcx_text($c['num']);
        case 'text': return $where($c) . ' contains “' . $c['t'] . '”';
        case 'uses': return $where($c) . ' is a formula using ' . $c['u'];
        case 'fexact': return $where($c) . ' = ' . $c['f'];
        case 'hasf': return $where($c) . ' calculated with formulas (not typed)';
        case 'fmt': return $where($c) . ' ' . ['b' => 'bold', 'i' => 'italic', 'nf' => 'format ' . ($c['v']), 'fill' => 'filled ' . $c['v'], 'al' => 'aligned ' . ($c['v'] === 'center' ? 'centre' : $c['v'])][$c['p']];
        case 'table': return $where($c) . ' formatted as a table';
        case 'sorted': return $where($c) . ' sorted by column ' . lcx_letters($c['col']) . ($c['dir'] < 0 ? ' (largest first)' : ' (smallest first)');
        case 'filter': return 'A filter on column ' . lcx_letters($c['col']) . ($c['c'] !== '' ? ' (' . $c['c'] . ')' : '');
        case 'cf': return 'Conditional formatting on ' . $where($c) . ' when ' . $c['op'] . ' ' . lcx_text($c['val']);
        case 'chart': return 'A ' . ($c['type'] ?: '') . ' chart of ' . $where($c);
        case 'sheet': return 'A worksheet named “' . $c['t'] . '”';
        case 'used': return 'Used ' . ['filldown' => 'fill down', 'sort' => 'sort', 'filter' => 'filter', 'copy' => 'copy and paste', 'chart' => 'a chart', 'conditional' => 'conditional formatting'][$c['c']];
    }
    return '?';
}

function lcx_shown($v): string { if (is_float($v) || is_int($v)) { return rtrim(rtrim(number_format((float) $v, 4, '.', ','), '0'), '.'); } if (is_bool($v)) { return $v ? 'TRUE' : 'FALSE'; } return $v === '' ? 'empty' : '“' . mb_strimwidth((string) $v, 0, 40, '…') . '”'; }
/** Range a contains range b (same sheet assumed). */
function lcx_covers(array $a, array $b): bool { return $a[0] <= $b[0] && $a[1] <= $b[1] && $a[2] >= $b[2] && $a[3] >= $b[3]; }

function lcx_grade(array $d, string $seed, $response): array
{
    $r = is_array($response) ? $response : [];
    $sheets = lcx_book($r['book'] ?? '', $d); $book = new LcxBook($sheets);
    $acts = json_decode((string) ($r['actions'] ?? ''), true); $acts = is_array($acts) ? array_slice($acts, 0, 800) : [];
    $items = [];
    foreach ($d['items'] as $c) {
        $ok = false; $given = '';
        $si = isset($c['sh']) ? $book->sheetIndex($c['sh'], 0) : 0;
        if (isset($c['sh']) && $si === null) { $items[] = ['label' => lcx_describe($c), 'ok' => false, 'given' => 'no sheet “' . $c['sh'] . '”', 'answer' => lcx_describe($c), 'why' => '']; continue; }
        $cells = isset($c['rg']) ? lcx_cells($c['rg']) : [];
        switch ($c['k']) {
            case 'value': $bad = []; foreach ($cells as $x) { $v = $book->value($si, $x); if (!(is_float($v) || is_int($v)) || abs($v - $c['num']) > max($c['tol'], abs($c['num']) * 1e-9)) { $bad[] = $x . ' ' . lcx_shown($v); } } $ok = !$bad; $given = $ok ? 'right' : implode('; ', array_slice($bad, 0, 3)); break;
            case 'text': $bad = []; foreach ($cells as $x) { $v = $book->value($si, $x); if (lc5_norm(lcx_text($v)) !== lc5_norm($c['t'])) { $bad[] = $x . ' ' . lcx_shown($v); } } $ok = !$bad; $given = $ok ? 'right' : implode('; ', array_slice($bad, 0, 3)); break;
            case 'uses': case 'fexact': case 'hasf':
                $bad = [];
                foreach ($cells as $x) {
                    $raw = $book->raw($si, $x); $isF = $raw !== '' && $raw[0] === '=';
                    if ($c['k'] === 'hasf') { $good = $isF; }
                    elseif ($c['k'] === 'fexact') { $keep = strpos($c['f'], '$') !== false; $good = $isF && lcx_fnorm($raw, $keep) === ($keep ? $c['f'] : str_replace('$', '', $c['f'])); } // $ counts only when the author wrote it
                    elseif (in_array($c['u'], LCX_FUNCS, true)) { $good = $isF && preg_match('/\b' . preg_quote($c['u'], '/') . '\s*\(/i', $raw); }
                    else { $good = $isF && strpos(lcx_fnorm($raw, true), $c['u']) !== false; }
                    if (!$good) { $bad[] = $x . ' ' . ($isF ? $raw : ($raw === '' ? 'empty' : 'typed “' . mb_strimwidth($raw, 0, 20, '…') . '”')); }
                }
                $ok = !$bad; $given = $ok ? 'right' : implode('; ', array_slice($bad, 0, 3)); break;
            case 'fmt': $bad = []; foreach ($cells as $x) { $have = $sheets[$si]['cells'][$x][$c['p']] ?? ($c['p'] === 'nf' ? 'general' : null); if ($c['p'] === 'al') { $have = $have ?? 'left'; } if ($have != $c['v']) { $bad[] = $x; } } $ok = !$bad; $given = $ok ? 'right' : 'not on ' . implode(', ', array_slice($bad, 0, 4)) . (count($bad) > 4 ? '…' : ''); break;
            case 'table': foreach ($sheets[$si]['tables'] as $t) { if (lcx_covers(lcx_range($t['range']), $c['rg'])) { $ok = true; } } $given = $ok ? 'right' : ($sheets[$si]['tables'] ? 'table on ' . $sheets[$si]['tables'][0]['range'] : 'no table'); break;
            case 'sorted':
                $vals = []; for ($rr = $c['rg'][0]; $rr <= $c['rg'][2]; $rr++) { $vals[] = $book->value($si, lcx_ref($rr, $c['col'])); }
                $okS = count(array_filter($vals, function ($v) { return $v !== ''; })) > 1;
                for ($i = 1; $i < count($vals); $i++) { $a = $vals[$i - 1]; $b = $vals[$i]; $cmp = (is_float($a) || is_int($a)) && (is_float($b) || is_int($b)) ? $a <=> $b : strcmp(mb_strtolower(lcx_text($a)), mb_strtolower(lcx_text($b))); if ($cmp * $c['dir'] > 0) { $okS = false; } }
                // each row must keep its own data (compared with the starting data, on the columns that had data)
                $intact = true; $st0 = $d['start'][$si]['cells'] ?? []; $cols = [];
                for ($cc = $c['rg'][1]; $cc <= $c['rg'][3]; $cc++) { for ($rr = $c['rg'][0]; $rr <= $c['rg'][2]; $rr++) { if ((string) ($st0[lcx_ref($rr, $cc)]['v'] ?? '') !== '') { $cols[$cc] = true; break; } } }
                if (count($cols) > 1) {
                    $tuple = function ($cells, $r) use ($cols) { $t = []; foreach (array_keys($cols) as $cc) { $t[] = lc5_norm((string) ($cells[lcx_ref($r, $cc)]['v'] ?? '')); } return implode('|', $t); };
                    $before = []; $after = []; for ($rr = $c['rg'][0]; $rr <= $c['rg'][2]; $rr++) { $before[] = $tuple($st0, $rr); $after[] = $tuple($sheets[$si]['cells'], $rr); }
                    foreach ($before as $t) { if (trim($t, '|') === '') { continue; } $k = array_search($t, $after, true); if ($k === false) { $intact = false; break; } unset($after[$k]); } // every starting row is still whole
                }
                $ok = $okS && $intact; $given = $ok ? 'right' : ($okS ? 'the rows were mixed up (sort the whole table)' : 'not in that order'); break;
            case 'filter': foreach ($sheets as $s) { $f = $s['filter']; if ($f && $f['col'] === $c['col'] && ($c['c'] === '' || preg_replace('/\s+/', '', $f['op'] . $f['val']) === $c['c'])) { $ok = true; } } $given = $ok ? 'right' : 'no such filter'; break;
            case 'cf': foreach ($sheets[$si]['cf'] as $x) { if (lcx_covers(lcx_range($x['range']), $c['rg']) && $x['op'] === $c['op'] && lc5_num($x['val']) !== null && abs((float) lc5_num($x['val']) - $c['val']) < 1e-9) { $ok = true; } } $given = $ok ? 'right' : ($sheets[$si]['cf'] ? 'rule on ' . $sheets[$si]['cf'][0]['range'] . ' ' . $sheets[$si]['cf'][0]['op'] . ' ' . $sheets[$si]['cf'][0]['val'] : 'no rule'); break;
            case 'chart': foreach ($sheets[$si]['charts'] as $x) { if (lcx_covers(lcx_range($x['range']), $c['rg']) && ($c['type'] === '' || $x['type'] === $c['type'])) { $ok = true; } } $given = $ok ? 'right' : ($sheets[$si]['charts'] ? $sheets[$si]['charts'][0]['type'] . ' chart of ' . $sheets[$si]['charts'][0]['range'] : 'no chart'); break;
            case 'sheet': foreach ($sheets as $s) { if (lc5_norm($s['name']) === lc5_norm($c['t'])) { $ok = true; } } $given = $ok ? 'right' : 'sheets: ' . implode(', ', array_column($sheets, 'name')); break;
            case 'used': foreach ($acts as $a) { if (is_array($a) && ($a['c'] ?? '') === $c['c']) { $ok = true; break; } } $given = $ok ? 'done' : 'not done'; break;
        }
        $items[] = ['label' => lcx_describe($c), 'ok' => $ok, 'given' => $given, 'answer' => lcx_describe($c), 'why' => ''];
    }
    $right = count(array_filter($items, function ($x) { return $x['ok']; }));
    return ['right' => $right, 'total' => count($items), 'items' => $items, 'preview' => lcx_preview($book, $d)];
}

/** The workbook as safe HTML: calculated values, the formula of each cell on hover. */
function lcx_preview(LcxBook $book, array $d): string
{
    $h = '';
    foreach ($book->sheets as $si => $s) {
        $maxR = 0; $maxC = 0; foreach (array_keys($s['cells']) as $ref) { $rc = lcx_rc($ref); if ($s['cells'][$ref]['v'] !== '') { $maxR = max($maxR, $rc[0]); $maxC = max($maxC, $rc[1]); } }
        $h .= '<div class="small fw-semibold mt-1">' . lc5_e($s['name']) . '</div>';
        if (!$maxR) { $h .= '<div class="text-muted small">empty</div>'; continue; }
        $h .= '<table class="table table-bordered table-sm small mb-1" style="width:auto"><tr><th></th>'; for ($c = 1; $c <= $maxC; $c++) { $h .= '<th class="text-center">' . lcx_letters($c) . '</th>'; } $h .= '</tr>';
        for ($r = 1; $r <= $maxR; $r++) {
            $h .= '<tr><th>' . $r . '</th>';
            for ($c = 1; $c <= $maxC; $c++) { $ref = lcx_ref($r, $c); $x = $s['cells'][$ref] ?? ['v' => '']; $v = $book->value($si, $ref); $isF = $x['v'] !== '' && $x['v'][0] === '=';
                $h .= '<td' . ($isF ? ' title="' . lc5_e($x['v']) . '"' : '') . ' style="' . (!empty($x['b']) ? 'font-weight:bold;' : '') . (!empty($x['fill']) ? 'background:' . LCX_FILLS[$x['fill']] . ';' : '') . ((is_float($v) || is_int($v)) ? 'text-align:right;' : '') . '">' . lc5_e($v === '' ? '' : (is_float($v) || is_int($v) ? lcx_shown($v) : lcx_text($v))) . ($isF ? ' <sup class="text-muted">ƒ</sup>' : '') . '</td>'; }
            $h .= '</tr>';
        }
        $h .= '</table>';
        foreach ($s['charts'] as $ch) { $h .= '<div class="text-muted small">Chart: ' . lc5_e($ch['type'] . ' of ' . $ch['range']) . '</div>'; }
    }
    return '<div class="border rounded p-2 bg-white" style="max-height:420px;overflow:auto">' . $h . '</div>';
}

/* ------------------------------------------------------------------ the spreadsheet */

function lcx_form(array $d, string $seed, array $state, string $fileUrl): string
{
    $k = 'x' . substr($seed, 0, 10);
    $cfg = ['rows' => (int) $d['size']['rows'], 'cols' => (int) $d['size']['cols'], 'start' => array_map(function ($s) { return ['name' => $s['name'], 'cells' => (object) $s['cells'], 'cf' => [], 'charts' => [], 'tables' => [], 'filter' => null]; }, $d['start']), 'fills' => LCX_FILLS];
    $fills = ''; foreach (LCX_FILLS as $n => $hx) { $fills .= '<button type="button" class="lcx-sw" data-act="fill" data-v="' . $n . '" title="Fill ' . $n . '" aria-label="Fill ' . $n . '" style="background:' . $hx . '"></button>'; }
    $fills .= '<button type="button" class="lcx-sw" data-act="fill" data-v="" title="No fill" aria-label="No fill" style="background:#fff">∅</button>';
    $nf = ''; foreach (LCX_FORMATS as $v => $l) { $nf .= '<option value="' . $v . '">' . $l . '</option>'; }
    $b = function ($act, $label, $icon, $v = '') { return '<button type="button" class="btn btn-light btn-sm lcx-b" data-act="' . $act . '"' . ($v !== '' ? ' data-v="' . $v . '"' : '') . ' title="' . $label . '" aria-label="' . $label . '"><i class="bi bi-' . $icon . '"></i></button>'; };
    $h = '<div class="lcx" data-no-search data-lcx="' . $k . '" data-cfg="' . lc5_e(json_encode($cfg, JSON_UNESCAPED_UNICODE)) . '"><input type="hidden" name="r[book]"><input type="hidden" name="r[actions]">';
    $h .= '<div class="lcx-title"><i class="bi bi-file-earmark-spreadsheet"></i> Book1 — RM Sheets</div>';
    $h .= '<div class="lcx-ribbon">' . $b('b', 'Bold (Ctrl+B)', 'type-bold') . $b('i', 'Italic (Ctrl+I)', 'type-italic') . '<select class="form-select form-select-sm lcx-nf" aria-label="Number format" style="width:170px">' . $nf . '</select><span class="lcx-sep"></span>' . $fills . '<span class="lcx-sep"></span>'
        . $b('al', 'Align left', 'text-left', 'left') . $b('al', 'Centre', 'text-center', 'center') . $b('al', 'Align right', 'text-right', 'right') . '<span class="lcx-sep"></span>'
        . $b('sum', 'AutoSum below the selection', 'calculator') . $b('filldown', 'Fill down (Ctrl+D)', 'arrow-down-square') . $b('sortasc', 'Sort smallest to largest (by the active column)', 'sort-down-alt') . $b('sortdesc', 'Sort largest to smallest (by the active column)', 'sort-down')
        . $b('table', 'Format as table', 'table') . $b('clear', 'Clear the selection', 'eraser') . $b('undo', 'Undo (Ctrl+Z)', 'arrow-counterclockwise') . '</div>';
    $h .= '<div class="lcx-ribbon lcx-ribbon2"><span class="small">Filter</span><select class="form-select form-select-sm lcx-fop" aria-label="Filter condition" style="width:66px"><option>&gt;</option><option>&lt;</option><option>&gt;=</option><option>&lt;=</option><option>=</option><option>&lt;&gt;</option></select><input class="form-control form-control-sm lcx-fval" style="width:80px" aria-label="Filter value"><button type="button" class="btn btn-light btn-sm lcx-b" data-act="filter"><i class="bi bi-funnel"></i> Filter</button><button type="button" class="btn btn-light btn-sm lcx-b" data-act="unfilter">Clear filter</button><span class="lcx-sep"></span>'
        . '<span class="small">Highlight cells</span><select class="form-select form-select-sm lcx-cop" aria-label="Rule" style="width:66px"><option>&gt;</option><option>&lt;</option><option>&gt;=</option><option>&lt;=</option><option>=</option><option>&lt;&gt;</option></select><input class="form-control form-control-sm lcx-cval" style="width:80px" aria-label="Rule value"><select class="form-select form-select-sm lcx-cfill" aria-label="Highlight colour" style="width:96px">' . implode('', array_map(function ($n) { return '<option>' . $n . '</option>'; }, array_keys(LCX_FILLS))) . '</select><button type="button" class="btn btn-light btn-sm lcx-b" data-act="cf"><i class="bi bi-palette"></i> Apply</button><span class="lcx-sep"></span>'
        . '<select class="form-select form-select-sm lcx-ct" aria-label="Chart type" style="width:90px"><option value="bar">Bar</option><option value="line">Line</option><option value="pie">Pie</option></select><button type="button" class="btn btn-light btn-sm lcx-b" data-act="chart"><i class="bi bi-bar-chart"></i> Insert chart</button></div>';
    $h .= '<div class="lcx-fbar"><input class="form-control form-control-sm lcx-name" aria-label="Cell" readonly style="width:70px"><span class="lcx-fx">ƒx</span><input class="form-control form-control-sm lcx-input" aria-label="Contents of the cell (type a value or a formula starting with =)" autocomplete="off" spellcheck="false"></div>';
    $h .= '<div class="lcx-grid" tabindex="0" aria-label="Spreadsheet"></div><div class="lcx-charts"></div>';
    $h .= '<div class="lcx-tabsbar"><span class="lcx-sheets"></span><button type="button" class="btn btn-light btn-sm lcx-b" data-act="addsheet" title="New worksheet" aria-label="New worksheet">+</button><button type="button" class="btn btn-light btn-sm lcx-rename" title="Rename this worksheet">Rename</button><span class="small text-muted ms-2">or double-click a tab · your work is kept on this device until you check it</span></div></div>';
    return $h . lcx_assets();
}

function lcx_assets(): string
{
    static $done = false; if ($done) { return ''; } $done = true;
    return <<<'HTML'
<style>
.lcx{border:1px solid #C9CFEA;border-radius:10px;overflow:hidden;background:#fff;font-size:13px}
.lcx-title{background:#0A6B3D;color:#fff;padding:4px 10px}.lcx-ribbon{display:flex;flex-wrap:wrap;gap:4px;align-items:center;padding:5px 6px;border-bottom:1px solid #E1E4F0}.lcx-ribbon2{background:#FAFBFF}
.lcx-b{padding:2px 7px}.lcx-sep{width:1px;height:22px;background:#E1E4F0;margin:0 3px}.lcx-sw{width:18px;height:18px;border:1px solid #fff;outline:1px solid #C9CFEA;border-radius:3px;padding:0;font-size:10px;line-height:1}
.lcx-fbar{display:flex;gap:4px;align-items:center;padding:4px 6px;border-bottom:1px solid #E1E4F0}.lcx-fx{color:#6B7194;font-style:italic;padding:0 4px}.lcx-input{flex:1;font-family:Consolas,monospace}
.lcx-grid{overflow:auto;max height:460px;max-height:460px;outline:none}.lcx-grid table{border-collapse:collapse;font-family:Calibri,Carlito,Arial,sans-serif;font-size:12px}
.lcx-grid th{background:#F0F2F7;color:#555;font-weight:normal;border:1px solid #D7DBE7;min-width:34px;padding:1px 4px;position:sticky;top:0;z-index:1}.lcx-grid th.rh{position:sticky;left:0;z-index:1}
.lcx-grid td{border:1px solid #E2E5EE;min-width:84px;max-width:160px;height:21px;padding:1px 4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:cell}
.lcx-grid td.sel{background:#E7EBFF !important;outline:1px solid #1E2FE0}.lcx-grid td.act{outline:2px solid #1E2FE0;outline-offset:-2px}.lcx-grid td.num{text-align:right}.lcx-grid td.err{color:#B42318}.lcx-grid tr.hid{display:none}.lcx-grid td.tb{border:1px solid #9AA3C7}.lcx-grid td.th{background:#1E3A8A;color:#fff;font-weight:bold}
.lcx-charts{display:flex;flex-wrap:wrap;gap:8px;padding:6px}.lcx-chart{border:1px solid #E1E4F0;border-radius:8px;padding:4px;position:relative}.lcx-chart button{position:absolute;right:2px;top:2px}
.lcx-tabsbar{border-top:1px solid #E1E4F0;padding:3px 6px;background:#F7F8FB;display:flex;align-items:center;gap:4px;flex-wrap:wrap}.lcx-tab{border:1px solid #D7DBE7;background:#fff;border-radius:0 0 6px 6px;padding:1px 10px;font-size:12px}.lcx-tab.on{border-color:#0A6B3D;color:#0A6B3D;font-weight:600}
</style>
<script>
(function () {
  /* ---- the same formula language as the server (the server calculates again when marking) ---- */
  function col(l) { var n = 0; l = l.toUpperCase(); for (var i = 0; i < l.length; i++) { n = n * 26 + l.charCodeAt(i) - 64; } return n; }
  function letters(n) { var s = ''; while (n > 0) { var m = (n - 1) % 26; s = String.fromCharCode(65 + m) + s; n = Math.floor((n - 1) / 26); } return s; }
  function rc(ref) { var m = /^\$?([A-Z]{1,2})\$?(\d{1,4})$/i.exec(ref.trim()); return m ? [+m[2], col(m[1])] : null; }
  function refOf(r, c) { return letters(c) + r; }
  function range(s) { var p = s.replace(/\$/g, '').toUpperCase().split(':'), a = rc(p[0]), b = p[1] ? rc(p[1]) : a; if (!a || !b) { return null; } return [Math.min(a[0], b[0]), Math.min(a[1], b[1]), Math.max(a[0], b[0]), Math.max(a[1], b[1])]; }
  function num(s) { var t = String(s).replace(/[\s\u00A0]/g, ''); if (/^-?\d{1,3}(,\d{3})+(\.\d+)?$/.test(t)) { t = t.replace(/,/g, ''); } else if (/^-?\d+,\d+$/.test(t)) { t = t.replace(',', '.'); } return /^-?\d+(\.\d+)?$/.test(t) ? parseFloat(t) : null; }
  function literal(raw) { var t = String(raw).trim(); if (t === '') { return ''; } var pct = t.slice(-1) === '%', n = num(pct ? t.slice(0, -1) : t); if (n !== null) { return pct ? n / 100 : n; } if (/^(true|false)$/i.test(t)) { return t.toUpperCase() === 'TRUE'; } return raw; }
  function text(v) { if (v === true) { return 'TRUE'; } if (v === false) { return 'FALSE'; } if (typeof v === 'number') { return String(+v.toFixed(10)); } return String(v); }
  function E(code) { var e = new Error(code); e.xl = code; return e; }
  function tokens(f) {
    var t = [], i = 0, m, re;
    while (i < f.length) {
      var ch = f[i]; if (/\s/.test(ch)) { i++; continue; }
      if (ch === '"') { var j = i + 1, s = ''; while (j < f.length) { if (f[j] === '"') { if (f[j + 1] === '"') { s += '"'; j += 2; continue; } break; } s += f[j++]; } if (j >= f.length) { throw E('#VALUE!'); } t.push(['s', s]); i = j + 1; continue; }
      var rest = f.slice(i);
      if ((m = /^(?:'[^']+'|[A-Za-z_][A-Za-z0-9_.]*)!\$?[A-Za-z]{1,2}\$?\d{1,4}(?::\$?[A-Za-z]{1,2}\$?\d{1,4})?/.exec(rest))) { t.push(['r', m[0]]); i += m[0].length; continue; }
      if ((m = /^\$?[A-Za-z]{1,2}\$?\d{1,4}(?::\$?[A-Za-z]{1,2}\$?\d{1,4})?(?![A-Za-z0-9_(])/.exec(rest))) { t.push(['r', m[0]]); i += m[0].length; continue; }
      if ((m = /^(\d+(?:\.\d+)?(?:[eE][-+]?\d+)?|\.\d+)%?/.exec(rest))) { var v = parseFloat(m[1]); if (m[0].slice(-1) === '%') { v /= 100; } t.push(['n', v]); i += m[0].length; continue; }
      if ((m = /^[A-Za-z_][A-Za-z0-9_.]*/.exec(rest))) { var w = m[0].toUpperCase(); t.push(w === 'TRUE' || w === 'FALSE' ? ['b', w === 'TRUE'] : ['f', w]); i += m[0].length; continue; }
      if ((m = /^(<=|>=|<>|[-+*\/^&=<>(),;:])/.exec(rest))) { t.push(['o', m[0] === ';' ? ',' : m[0]]); i += m[0].length; continue; }
      throw E('#NAME?');
    }
    return t;
  }
  function Book(sheets) { this.sheets = sheets; this.memo = {}; this.stack = {}; }
  Book.prototype.idx = function (name, cur) { if (name === null) { return cur; } for (var i = 0; i < this.sheets.length; i++) { if (this.sheets[i].name.toLowerCase() === name.toLowerCase()) { return i; } } return null; };
  Book.prototype.raw = function (si, ref) { var c = this.sheets[si].cells[ref.toUpperCase()]; return c ? String(c.v || '') : ''; };
  Book.prototype.value = function (si, ref) {
    ref = ref.replace(/\$/g, '').toUpperCase(); var k = si + '!' + ref; if (k in this.memo) { return this.memo[k]; } if (this.stack[k]) { return '#CIRC!'; }
    var raw = this.raw(si, ref), v; if (raw === '') { return (this.memo[k] = ''); }
    if (raw[0] === '=') { this.stack[k] = 1; try { v = this.calc(raw.slice(1), si); if (Array.isArray(v)) { v = v[0][0]; } } catch (e) { v = e.xl || '#VALUE!'; } delete this.stack[k]; return (this.memo[k] = v); }
    return (this.memo[k] = literal(raw));
  };
  Book.prototype.calc = function (f, si) { var t = tokens(f), p = { i: 0 }, self = this; var v = this.expr(t, p, si, 0); if (p.i !== t.length) { throw E('#VALUE!'); } return v; };
  var LV = [['=', '<>', '<', '>', '<=', '>='], ['&'], ['+', '-'], ['*', '/'], ['^']];
  function isOp(t, p, ops) { var x = t[p.i]; return x && x[0] === 'o' && ops.indexOf(x[1]) > -1; }
  Book.prototype.expr = function (t, p, si, lv) {
    if (lv >= LV.length) { return this.unary(t, p, si); }
    var l = this.expr(t, p, si, lv + 1);
    while (isOp(t, p, LV[lv])) { var op = t[p.i][1]; p.i++; var r = this.expr(t, p, si, lv + 1); l = this.bin(op, this.sc(l), this.sc(r)); }
    return l;
  };
  Book.prototype.unary = function (t, p, si) { if (isOp(t, p, ['-', '+'])) { var neg = t[p.i][1] === '-'; p.i++; var v = this.n(this.sc(this.unary(t, p, si))); return neg ? -v : v; } return this.prim(t, p, si); };
  Book.prototype.prim = function (t, p, si) {
    var x = t[p.i]; if (!x) { throw E('#VALUE!'); }
    if (x[0] === 'n' || x[0] === 's' || x[0] === 'b') { p.i++; return x[1]; }
    if (x[0] === 'o' && x[1] === '(') { p.i++; var v = this.expr(t, p, si, 0); if (!isOp(t, p, [')'])) { throw E('#VALUE!'); } p.i++; return v; }
    if (x[0] === 'r') { p.i++; return this.ref(x[1], si); }
    if (x[0] === 'f') { p.i++; if (!isOp(t, p, ['('])) { throw E('#NAME?'); } p.i++; var a = []; if (!isOp(t, p, [')'])) { for (;;) { a.push(this.expr(t, p, si, 0)); if (isOp(t, p, [','])) { p.i++; continue; } break; } } if (!isOp(t, p, [')'])) { throw E('#VALUE!'); } p.i++; return this.fn(x[1], a); }
    throw E('#VALUE!');
  };
  Book.prototype.ref = function (s, si) {
    var sh = null, r = s, m = /^(?:'([^']+)'|([^!']+))!(.+)$/.exec(s); if (m) { sh = m[1] || m[2]; r = m[3]; }
    var s2 = this.idx(sh, si); if (s2 === null) { throw E('#REF!'); } var g = range(r); if (!g) { throw E('#REF!'); }
    var o = []; for (var a = g[0]; a <= g[2]; a++) { var row = []; for (var b = g[1]; b <= g[3]; b++) { row.push(this.value(s2, refOf(a, b))); } o.push(row); } return o;
  };
  Book.prototype.sc = function (v) { if (Array.isArray(v)) { v = v[0][0]; } if (typeof v === 'string' && v[0] === '#') { throw E(v); } return v; };
  Book.prototype.n = function (v) { if (v === true) { return 1; } if (v === false || v === '' || v === undefined) { return 0; } if (typeof v === 'number') { return v; } var x = literal(String(v)); if (typeof x === 'number') { return x; } throw E('#VALUE!'); };
  Book.prototype.bin = function (op, a, b) {
    switch (op) { case '+': return this.n(a) + this.n(b); case '-': return this.n(a) - this.n(b); case '*': return this.n(a) * this.n(b); case '/': var d = this.n(b); if (d === 0) { throw E('#DIV/0!'); } return this.n(a) / d; case '^': return Math.pow(this.n(a), this.n(b)); case '&': return text(a) + text(b); }
    var str = (typeof a === 'string' && a !== '' && isNaN(a)) || (typeof b === 'string' && b !== '' && isNaN(b)), c = str ? (text(a).toLowerCase() < text(b).toLowerCase() ? -1 : text(a).toLowerCase() > text(b).toLowerCase() ? 1 : 0) : (this.n(a) < this.n(b) ? -1 : this.n(a) > this.n(b) ? 1 : 0);
    return { '=': c === 0, '<>': c !== 0, '<': c < 0, '>': c > 0, '<=': c <= 0, '>=': c >= 0 }[op];
  };
  Book.prototype.flat = function (a) { var o = []; a.forEach(function (x) { if (Array.isArray(x)) { x.forEach(function (row) { row.forEach(function (v) { if (typeof v === 'string' && v[0] === '#') { throw E(v); } o.push({ v: v, ref: 1 }); }); }); } else { o.push({ v: x, ref: 0 }); } }); return o; };
  Book.prototype.nums = function (a) { var self = this; return this.flat(a).filter(function (x) { return typeof x.v === 'number' || !x.ref; }).map(function (x) { return self.n(x.v); }); };
  function truthy(v) { if (typeof v === 'boolean') { return v; } if (typeof v === 'number') { return v !== 0; } var s = String(v).toLowerCase(); if (s === 'true') { return true; } if (s === 'false' || s === '') { return false; } throw E('#VALUE!'); }
  function match(v, crit) { var c = text(crit), op = '=', m = /^(<=|>=|<>|<|>|=)([\s\S]*)$/.exec(c); if (m) { op = m[1]; c = m[2]; } var cn = literal(c), d; if (typeof cn === 'number' && typeof v !== 'number') { return op === '<>'; } if (typeof cn === 'number') { d = v < cn ? -1 : v > cn ? 1 : 0; } else { var x = text(v).toLowerCase(), y = c.toLowerCase(); d = x < y ? -1 : x > y ? 1 : 0; } return { '=': d === 0, '<>': d !== 0, '<': d < 0, '>': d > 0, '<=': d <= 0, '>=': d >= 0 }[op]; }
  Book.prototype.fn = function (f, a) {
    var n, self = this;
    switch (f) {
      case 'SUM': return this.nums(a).reduce(function (s, x) { return s + x; }, 0);
      case 'PRODUCT': n = this.nums(a); return n.length ? n.reduce(function (s, x) { return s * x; }, 1) : 0;
      case 'AVERAGE': n = this.nums(a); if (!n.length) { throw E('#DIV/0!'); } return n.reduce(function (s, x) { return s + x; }, 0) / n.length;
      case 'MIN': n = this.nums(a); return n.length ? Math.min.apply(null, n) : 0;
      case 'MAX': n = this.nums(a); return n.length ? Math.max.apply(null, n) : 0;
      case 'COUNT': return this.nums(a).length;
      case 'COUNTA': return this.flat(a).filter(function (x) { return x.v !== ''; }).length;
      case 'IF': if (a.length < 2) { throw E('#VALUE!'); } return truthy(this.sc(a[0])) ? this.sc(a[1]) : (a.length > 2 ? this.sc(a[2]) : false);
      case 'ROUND': var dd = a.length > 1 ? Math.trunc(this.n(this.sc(a[1]))) : 0, x = this.n(this.sc(a[0])), k = Math.pow(10, dd); return Math.round(x * k + (x >= 0 ? 1e-9 : -1e-9)) / k;
      case 'ABS': return Math.abs(this.n(this.sc(a[0])));
      case 'AND': return this.flat(a).every(function (x) { return truthy(x.v); });
      case 'OR': return this.flat(a).some(function (x) { return truthy(x.v); });
      case 'NOT': return !truthy(this.sc(a[0]));
      case 'CONCAT': case 'CONCATENATE': return this.flat(a).map(function (x) { return text(x.v); }).join('');
      case 'SUMIF': case 'COUNTIF':
        if (!Array.isArray(a[0]) || a.length < 2) { throw E('#VALUE!'); } var crit = this.sc(a[1]), vals = [].concat.apply([], a[0]), sum = f === 'SUMIF' && Array.isArray(a[2]) ? [].concat.apply([], a[2]) : vals, tot = 0, cnt = 0;
        vals.forEach(function (v, i) { if (match(v, crit)) { cnt++; if (typeof sum[i] === 'number') { tot += sum[i]; } } }); return f === 'SUMIF' ? tot : cnt;
    }
    throw E('#NAME?');
  };
  /** moves the relative parts of a formula by dr rows and dc columns ($ parts stay) */
  function shift(f, dr, dc) {
    return f.replace(/("[^"]*")|((?:'[^']+'|[A-Za-z_][A-Za-z0-9_.]*)!)?(\$?)([A-Za-z]{1,2})(\$?)(\d{1,4})(?![A-Za-z0-9_(])/g, function (all, str, sh, d1, c, d2, r) { if (str) { return str; } var cc = d1 ? col(c) : Math.max(1, col(c) + dc), rr = d2 ? +r : Math.max(1, +r + dr); return (sh || '') + d1 + letters(cc) + d2 + rr; });
  }
  function fmt(v, nf) {
    if (typeof v !== 'number') { return v === '' ? '' : text(v); }
    if (nf === 'number') { return v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    if (nf === 'currency') { return 'RWF ' + Math.round(v).toLocaleString('en-US'); }
    if (nf === 'percent') { return +(v * 100).toFixed(2) + '%'; }
    return String(+v.toFixed(8));
  }
  function ready(f) { if (document.readyState !== 'loading') { f(); } else { document.addEventListener('DOMContentLoaded', f); } }
  ready(function () {
    document.querySelectorAll('[data-lcx]').forEach(function (w) {
      var cfg = JSON.parse(w.dataset.cfg), key = 'lcx:' + w.dataset.lcx, grid = w.querySelector('.lcx-grid'), input = w.querySelector('.lcx-input'), nameBox = w.querySelector('.lcx-name');
      var st = { sheets: JSON.parse(JSON.stringify(cfg.start)), active: 0 }, actions = [], undo = [], sel = { r: 1, c: 1, r2: 1, c2: 1 }, clip = null, drag = false;
      try { var saved = JSON.parse(localStorage.getItem(key) || 'null'); if (saved && saved.sheets) { st = saved.st || st; st.sheets = saved.sheets; actions = saved.actions || []; } } catch (e) { }
      var hB = w.querySelector('input[type=hidden][name$="[book]"]'), hX = w.querySelector('input[type=hidden][name$="[actions]"]');
      if (hB.value) { try { st.sheets = JSON.parse(hB.value).sheets || st.sheets; actions = JSON.parse(hX.value || '[]'); } catch (e) { } } // an answer saved on the server wins (examinations)
      function fill() { if (document.activeElement === input) { commit(input.value); } hB.value = JSON.stringify({ sheets: st.sheets }); hX.value = JSON.stringify(actions); }
      function sheet() { return st.sheets[st.active]; }
      function cell(r, c) { var k = refOf(r, c); return sheet().cells[k] || (sheet().cells[k] = { v: '' }); }
      function log(c, v) { actions.push({ c: c, v: v || '' }); if (actions.length > 800) { actions.shift(); } }
      function snap() { undo.push(JSON.stringify(st.sheets)); if (undo.length > 40) { undo.shift(); } }
      function store() { try { localStorage.setItem(key, JSON.stringify({ sheets: st.sheets, st: { active: st.active }, actions: actions })); } catch (e) { } }
      function selRange() { return [Math.min(sel.r, sel.r2), Math.min(sel.c, sel.c2), Math.max(sel.r, sel.r2), Math.max(sel.c, sel.c2)]; }
      function rangeText(g) { return refOf(g[0], g[1]) + (g[0] !== g[2] || g[1] !== g[3] ? ':' + refOf(g[2], g[3]) : ''); }
      function inR(g, r, c) { return r >= g[0] && r <= g[2] && c >= g[1] && c <= g[3]; }
      function cfHit(v, op, x) { if (typeof v !== 'number') { return false; } x = parseFloat(x); return { '>': v > x, '<': v < x, '>=': v >= x, '<=': v <= x, '=': v === x, '<>': v !== x }[op]; }
      function render() {
        var bk = new Book(st.sheets), s = sheet(), g = selRange(), h = '<table><tr><th class="rh"></th>';
        for (var c = 1; c <= cfg.cols; c++) { h += '<th>' + letters(c) + '</th>'; } h += '</tr>';
        var hid = {}; if (s.filter) { var fg = range(s.filter.range); for (var r0 = fg[0] + 1; r0 <= fg[2]; r0++) { var fv = bk.value(st.active, refOf(r0, s.filter.col)); var keep = s.filter.op === '=' || s.filter.op === '<>' ? (typeof fv === 'number' && num(s.filter.val) !== null ? cfHit(fv, s.filter.op, s.filter.val) : (s.filter.op === '=') === (text(fv).toLowerCase() === s.filter.val.toLowerCase())) : cfHit(fv, s.filter.op, s.filter.val); if (!keep) { hid[r0] = 1; } } }
        for (var r = 1; r <= cfg.rows; r++) {
          h += '<tr' + (hid[r] ? ' class="hid"' : '') + '><th class="rh">' + r + '</th>';
          for (c = 1; c <= cfg.cols; c++) {
            var k = refOf(r, c), x = s.cells[k] || {}, v = bk.value(st.active, k), cls = [], sty = '';
            if (typeof v === 'number') { cls.push('num'); } if (typeof v === 'string' && v[0] === '#') { cls.push('err'); }
            if (inR(g, r, c)) { cls.push('sel'); } if (r === sel.r && c === sel.c) { cls.push('act'); }
            s.tables.forEach(function (t) { var tg = range(t.range); if (inR(tg, r, c)) { cls.push(r === tg[0] ? 'th' : 'tb'); } });
            if (x.b) { sty += 'font-weight:bold;'; } if (x.i) { sty += 'font-style:italic;'; } if (x.fill) { sty += 'background:' + cfg.fills[x.fill] + ';color:#111;'; } if (x.al) { sty += 'text-align:' + x.al + ';'; }
            s.cf.forEach(function (rule) { if (inR(range(rule.range), r, c) && cfHit(v, rule.op, rule.val)) { sty += 'background:' + cfg.fills[rule.fill] + ';'; } });
            h += '<td data-r="' + r + '" data-c="' + c + '" class="' + cls.join(' ') + '" style="' + sty + '">' + String(fmt(v, x.nf)).replace(/&/g, '&amp;').replace(/</g, '&lt;') + '</td>';
          }
          h += '</tr>';
        }
        grid.innerHTML = h + '</table>';
        var cur = s.cells[refOf(sel.r, sel.c)] || {}; nameBox.value = rangeText(g); if (document.activeElement !== input) { input.value = cur.v || ''; }
        w.querySelector('.lcx-nf').value = cur.nf || 'general';
        var tabs = ''; st.sheets.forEach(function (x, i) { tabs += '<button type="button" class="lcx-tab' + (i === st.active ? ' on' : '') + '" data-sheet="' + i + '">' + x.name.replace(/</g, '&lt;') + '</button>'; }); w.querySelector('.lcx-sheets').innerHTML = tabs;
        charts(bk);
      }
      function charts(bk) {
        var box = w.querySelector('.lcx-charts'), s = sheet(), out = '', pal = ['#1E2FE0', '#0A7A4B', '#E8590C', '#7030A0', '#1F3864', '#C00000', '#595959'];
        s.charts.forEach(function (ch, ci) {
          var g = range(ch.range), labels = [], vals = []; if (!g) { return; }
          for (var r = g[0]; r <= g[2]; r++) { var lab = g[3] > g[1] ? text(bk.value(st.active, refOf(r, g[1]))) : String(r), v = bk.value(st.active, refOf(r, g[3])); if (typeof v === 'number') { labels.push(lab); vals.push(v); } }
          var W = 300, H = 170, mx = Math.max.apply(null, vals.concat([1])), svg = '<svg width="' + W + '" height="' + H + '" role="img" aria-label="' + ch.type + ' chart of ' + ch.range + '">';
          if (ch.type === 'pie') { var tot = vals.reduce(function (a, b) { return a + Math.max(0, b); }, 0) || 1, ang = -Math.PI / 2; vals.forEach(function (v, i) { var a2 = ang + 2 * Math.PI * Math.max(0, v) / tot, x1 = 85 + 70 * Math.cos(ang), y1 = 85 + 70 * Math.sin(ang), x2 = 85 + 70 * Math.cos(a2), y2 = 85 + 70 * Math.sin(a2); svg += '<path d="M85 85 L' + x1 + ' ' + y1 + ' A70 70 0 ' + (a2 - ang > Math.PI ? 1 : 0) + ' 1 ' + x2 + ' ' + y2 + ' Z" fill="' + pal[i % pal.length] + '"/><rect x="180" y="' + (12 + i * 16) + '" width="10" height="10" fill="' + pal[i % pal.length] + '"/><text x="194" y="' + (21 + i * 16) + '" font-size="11">' + String(labels[i]).replace(/</g, '&lt;').slice(0, 14) + '</text>'; ang = a2; }); }
          else { var bw = (W - 40) / Math.max(1, vals.length), pts = []; vals.forEach(function (v, i) { var bh = (H - 40) * Math.max(0, v) / mx, x = 30 + i * bw; if (ch.type === 'bar') { svg += '<rect x="' + (x + 4) + '" y="' + (H - 22 - bh) + '" width="' + Math.max(4, bw - 8) + '" height="' + bh + '" fill="#1E2FE0"/>'; } else { pts.push((x + bw / 2) + ',' + (H - 22 - bh)); } svg += '<text x="' + (x + bw / 2) + '" y="' + (H - 8) + '" font-size="10" text-anchor="middle">' + String(labels[i]).replace(/</g, '&lt;').slice(0, 8) + '</text>'; }); if (pts.length) { svg += '<polyline points="' + pts.join(' ') + '" fill="none" stroke="#1E2FE0" stroke-width="2"/>'; } svg += '<line x1="28" y1="' + (H - 22) + '" x2="' + (W - 6) + '" y2="' + (H - 22) + '" stroke="#999"/>'; }
          out += '<div class="lcx-chart">' + svg + '</svg><button type="button" class="btn btn-sm btn-link p-0 text-danger" data-delchart="' + ci + '" aria-label="Remove chart">×</button><div class="small text-muted">' + ch.type + ' · ' + ch.range + '</div></div>';
        });
        box.innerHTML = out;
      }
      function commit(v) { var x = cell(sel.r, sel.c); if ((x.v || '') === v) { return; } snap(); x.v = v.slice(0, 500); log('edit', refOf(sel.r, sel.c)); store(); }
      function move(dr, dc, extend) { var r = (extend ? sel.r2 : sel.r) + dr, c = (extend ? sel.c2 : sel.c) + dc; r = Math.max(1, Math.min(cfg.rows, r)); c = Math.max(1, Math.min(cfg.cols, c)); if (extend) { sel.r2 = r; sel.c2 = c; } else { sel.r = sel.r2 = r; sel.c = sel.c2 = c; } render(); }
      function each(fn) { var g = selRange(); for (var r = g[0]; r <= g[2]; r++) { for (var c = g[1]; c <= g[3]; c++) { fn(cell(r, c), r, c); } } }
      function sortSel(dir) {
        var g = selRange(); if (g[2] - g[0] < 1) { alert('Select the rows to sort (several rows).'); return; }
        // as Excel's "expand the selection": the neighbouring filled columns move with their rows
        function filled(c) { for (var r = g[0]; r <= g[2]; r++) { var x = sheet().cells[refOf(r, c)]; if (x && String(x.v || '') !== '') { return true; } } return false; }
        while (g[1] > 1 && filled(g[1] - 1)) { g[1]--; } while (g[3] < cfg.cols && filled(g[3] + 1)) { g[3]++; }
        snap();
        var bk = new Book(st.sheets), rows = []; for (var r = g[0]; r <= g[2]; r++) { var row = []; for (var c = g[1]; c <= g[3]; c++) { row.push(JSON.parse(JSON.stringify(sheet().cells[refOf(r, c)] || { v: '' }))); } rows.push({ key: bk.value(st.active, refOf(r, sel.c)), row: row, from: r }); }
        rows.sort(function (a, b) { var x = a.key, y = b.key, d; if (typeof x === 'number' && typeof y === 'number') { d = x - y; } else { d = text(x).toLowerCase() < text(y).toLowerCase() ? -1 : text(x).toLowerCase() > text(y).toLowerCase() ? 1 : 0; } return d * dir; });
        // a formula moving with its row keeps pointing at its own row (relative references move, $ ones stay)
        rows.forEach(function (o, i) { o.row.forEach(function (x, j) { if (String(x.v || '')[0] === '=') { x.v = shift(x.v, g[0] + i - o.from, 0); } sheet().cells[refOf(g[0] + i, g[1] + j)] = x; }); }); log('sort', letters(sel.c)); store(); render();
      }
      function act(a, v) {
        var g = selRange(), s = sheet();
        switch (a) {
          case 'b': case 'i': snap(); var on = !cell(sel.r, sel.c)[a]; each(function (x) { x[a] = on ? 1 : 0; }); log(a); break;
          case 'fill': snap(); each(function (x) { x.fill = v; }); log('fill', v); break;
          case 'al': snap(); each(function (x) { x.al = v; }); log('align', v); break;
          case 'clear': snap(); each(function (x, r, c) { delete s.cells[refOf(r, c)]; }); log('clear'); break;
          case 'filldown': if (g[2] === g[0]) { alert('Select the cell with the formula and the cells below it.'); return; } snap(); for (var c = g[1]; c <= g[3]; c++) { var top = cell(g[0], c); for (var r = g[0] + 1; r <= g[2]; r++) { var x = JSON.parse(JSON.stringify(top)); if (String(x.v)[0] === '=') { x.v = shift(x.v, r - g[0], 0); } s.cells[refOf(r, c)] = x; } } log('filldown'); break;
          case 'sum': if (g[2] <= g[0] && g[3] === g[1] && g[0] === g[2]) { alert('Select the numbers to add up (the total goes just below).'); return; } snap(); for (c = g[1]; c <= g[3]; c++) { var below = cell(g[2] + 1 > cfg.rows ? g[2] : g[2] + 1, c); below.v = '=SUM(' + refOf(g[0], c) + ':' + refOf(g[2], c) + ')'; } log('sum'); break;
          case 'sortasc': sortSel(1); return; case 'sortdesc': sortSel(-1); return;
          case 'table': if (g[2] - g[0] < 1) { alert('Select the table with its header row.'); return; } snap(); s.tables = s.tables.filter(function (t) { var tg = range(t.range); return tg[2] < g[0] || tg[0] > g[2] || tg[3] < g[1] || tg[1] > g[3]; }); s.tables.push({ range: rangeText(g) }); log('table'); break;
          case 'filter': var fv = w.querySelector('.lcx-fval').value.trim(); if (fv === '') { w.querySelector('.lcx-fval').focus(); return; } var fr = g[2] > g[0] ? g : [g[0], g[1], cfg.rows, g[3]]; s.filter = { range: rangeText(fr), col: sel.c, op: w.querySelector('.lcx-fop').value, val: fv }; log('filter', letters(sel.c)); break;
          case 'unfilter': s.filter = null; break;
          case 'cf': var cv = w.querySelector('.lcx-cval').value.trim(); if (num(cv) === null) { w.querySelector('.lcx-cval').focus(); return; } snap(); s.cf.push({ range: rangeText(g), op: w.querySelector('.lcx-cop').value, val: String(num(cv)), fill: w.querySelector('.lcx-cfill').value }); log('conditional'); break;
          case 'chart': if (g[2] === g[0] && g[3] === g[1]) { alert('Select the labels and the numbers for the chart.'); return; } snap(); s.charts.push({ range: rangeText(g), type: w.querySelector('.lcx-ct').value, title: '' }); log('chart', w.querySelector('.lcx-ct').value); break;
          case 'addsheet': var nm = 'Sheet' + (st.sheets.length + 1); st.sheets.push({ name: nm, cells: {}, cf: [], charts: [], tables: [], filter: null }); st.active = st.sheets.length - 1; log('addsheet'); break;
          case 'undo': if (!undo.length) { return; } st.sheets = JSON.parse(undo.pop()); if (st.active >= st.sheets.length) { st.active = 0; } break;
        }
        store(); render();
      }
      grid.addEventListener('mousedown', function (e) { var td = e.target.closest('td'); if (!td) { return; } e.preventDefault(); grid.focus(); var r = +td.dataset.r, c = +td.dataset.c; if (e.shiftKey) { sel.r2 = r; sel.c2 = c; } else { sel = { r: r, c: c, r2: r, c2: c }; } drag = true; render(); });
      grid.addEventListener('mouseover', function (e) { if (!drag) { return; } var td = e.target.closest('td'); if (td) { sel.r2 = +td.dataset.r; sel.c2 = +td.dataset.c; render(); } });
      document.addEventListener('mouseup', function () { drag = false; });
      grid.addEventListener('dblclick', function () { input.focus(); input.setSelectionRange(input.value.length, input.value.length); });
      grid.addEventListener('keydown', function (e) {
        var k = e.key, ctrl = e.ctrlKey || e.metaKey;
        if (k === 'ArrowDown' || k === 'Enter') { e.preventDefault(); move(1, 0, e.shiftKey && k !== 'Enter'); return; } if (k === 'ArrowUp') { e.preventDefault(); move(-1, 0, e.shiftKey); return; }
        if (k === 'ArrowRight' || k === 'Tab') { e.preventDefault(); move(0, 1, e.shiftKey && k !== 'Tab'); return; } if (k === 'ArrowLeft') { e.preventDefault(); move(0, -1, e.shiftKey); return; }
        if (k === 'Delete' || k === 'Backspace') { e.preventDefault(); snap(); each(function (x) { x.v = ''; }); store(); render(); return; }
        if (ctrl && k.toLowerCase() === 'c') { e.preventDefault(); var g = selRange(), rows = []; for (var r = g[0]; r <= g[2]; r++) { var row = []; for (var c = g[1]; c <= g[3]; c++) { row.push(JSON.parse(JSON.stringify(sheet().cells[refOf(r, c)] || { v: '' }))); } rows.push(row); } clip = { r: g[0], c: g[1], rows: rows }; log('copy'); return; }
        if (ctrl && k.toLowerCase() === 'v' && clip) { e.preventDefault(); snap(); clip.rows.forEach(function (row, i) { row.forEach(function (x, j) { var r = sel.r + i, c = sel.c + j; if (r > cfg.rows || c > cfg.cols) { return; } var y = JSON.parse(JSON.stringify(x)); if (String(y.v)[0] === '=') { y.v = shift(y.v, sel.r - clip.r, sel.c - clip.c); } sheet().cells[refOf(r, c)] = y; }); }); log('paste'); store(); render(); return; }
        if (ctrl && k.toLowerCase() === 'd') { e.preventDefault(); act('filldown'); return; } if (ctrl && k.toLowerCase() === 'z') { e.preventDefault(); act('undo'); return; }
        if (ctrl && (k.toLowerCase() === 'b' || k.toLowerCase() === 'i')) { e.preventDefault(); act(k.toLowerCase()); return; }
        if (k === 'F2') { e.preventDefault(); input.focus(); return; }
        if (k.length === 1 && !ctrl && !e.altKey) { e.preventDefault(); input.value = k; input.focus(); }
      });
      input.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); commit(input.value); input.blur(); grid.focus(); move(e.key === 'Enter' ? 1 : 0, e.key === 'Tab' ? 1 : 0); } if (e.key === 'Escape') { e.preventDefault(); input.blur(); grid.focus(); render(); } });
      input.addEventListener('blur', function () { if (input.dataset.skip) { delete input.dataset.skip; return; } });
      w.querySelectorAll('.lcx-b, .lcx-sw').forEach(function (b) { b.addEventListener('mousedown', function (e) { e.preventDefault(); }); b.addEventListener('click', function () { if (document.activeElement === input) { commit(input.value); } act(b.dataset.act, b.dataset.v); grid.focus(); }); });
      w.querySelector('.lcx-nf').addEventListener('change', function (e) { snap(); each(function (x) { x.nf = e.target.value; }); log('format', e.target.value); store(); render(); grid.focus(); });
      w.querySelector('.lcx-sheets').addEventListener('click', function (e) { var b = e.target.closest('[data-sheet]'); if (b && +b.dataset.sheet !== st.active) { st.active = +b.dataset.sheet; sel = { r: 1, c: 1, r2: 1, c2: 1 }; render(); } });
      function rename(i) { var s = st.sheets[i], n = prompt('Name of the worksheet', s.name); if (n && n.trim()) { snap(); s.name = n.trim().slice(0, 30).replace(/[!']/g, ''); log('rename'); store(); render(); } }
      w.querySelector('.lcx-sheets').addEventListener('dblclick', function (e) { var b = e.target.closest('[data-sheet]'); if (b) { rename(+b.dataset.sheet); } });
      w.querySelector('.lcx-rename').addEventListener('click', function () { rename(st.active); });
      w.querySelector('.lcx-charts').addEventListener('click', function (e) { var b = e.target.closest('[data-delchart]'); if (b) { snap(); sheet().charts.splice(+b.dataset.delchart, 1); store(); render(); } });
      var form = w.closest('form'); if (form) { form.addEventListener('submit', fill); form.addEventListener('lc5collect', fill); }
      render();
    });
  });
})();
</script>
HTML;
}