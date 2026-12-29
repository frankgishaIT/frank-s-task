<?php
/**
 * NEW FILE: includes/lc_types/questions.php — QUESTION TYPES for the question bank (spec 24 §4.1–4.3, batch 69).
 * Plugged into the practical learning engine (includes/lc_engine.php → lc5_register), so they also work as lesson
 * activities, except the response types marked 'scope' => 'question' (they need the examination engine).
 *
 *  truefalse  True or false.
 *  short      Short answer: main answer, accepted alternatives, required keywords with synonyms, minimum number of
 *             keywords, wrong / misleading expressions. Small typing mistakes are forgiven on longer words.
 *  math       Mathematical answer: exact value (fractions, decimals, percent are equal: 3/4 = 0.75 = 75%), a
 *             tolerance, or an EXPRESSION checked for equivalence (2(x+3) = 2x+6) by evaluating both at many
 *             points; optional working box (then a teacher confirms).
 *  essay      Long answer / essay: teacher's rubric (criteria, marks, keywords). The engine suggests a mark from
 *             the rubric and the minimum length; a teacher always confirms (no unreviewed automatic essay marks).
 *  upload, audio, video, oral   Responses reviewed by a teacher (file, audio recording, video recording, oral).
 */

lc5_register('truefalse', [
    'label' => 'True or false', 'icon' => 'toggle-on', 'auto' => true,
    'help' => "Write the statement in the question, then one line: answer true (or answer false). Optional: a line starting with ? explains the answer.\n\nanswer false\n? The sun is a star.",
    'parse' => function (string $src, array $x): array {
        $ans = null; $why = '';
        foreach (lc5_lines($src) as $l) { if (preg_match('/^answer\s*:?\s*(true|false|yes|no|right|wrong)$/i', $l, $m)) { $ans = in_array(strtolower($m[1]), ['true', 'yes', 'right'], true); } elseif ($l[0] === '?') { $why = trim(substr($l, 1)); } else { lc5_fail('Write answer true or answer false (and ? explanation).'); } }
        if ($ans === null) { lc5_fail('Write the answer: answer true or answer false.'); }
        return ['items' => [['a' => $ans, 'why' => $why]]];
    },
    'form' => function (array $d, string $seed, array $st, string $u): string { return '<div class="d-flex gap-3"><label><input type="radio" name="r[0]" value="' . lc5_tok($seed, 'tf', 1) . '"> True</label><label><input type="radio" name="r[0]" value="' . lc5_tok($seed, 'tf', 0) . '"> False</label></div>'; },
    'grade' => function (array $d, string $seed, $r): array {
        $v = is_array($r) ? (string) ($r[0] ?? '') : ''; $g = $v === lc5_tok($seed, 'tf', 1) ? true : ($v === lc5_tok($seed, 'tf', 0) ? false : null); $a = $d['items'][0]['a'];
        return ['right' => (int) ($g === $a), 'total' => 1, 'attempted' => $g !== null, 'items' => [['label' => 'True or false', 'ok' => $g === $a, 'given' => $g === null ? '—' : ($g ? 'True' : 'False'), 'answer' => $a ? 'True' : 'False', 'why' => $d['items'][0]['why']]]];
    },
]);

/* ------------------------------------------------------------------ short answer */

/** Equal, or one typing mistake on a word of 6 letters or more. */
function lcq_near(string $a, string $b): bool { if ($a === $b) { return true; } return mb_strlen($b) >= 6 && abs(mb_strlen($a) - mb_strlen($b)) <= 1 && levenshtein($a, $b) <= 1; }
function lcq_has(string $text, string $phrase): bool
{
    $t = ' ' . preg_replace('/[^\p{L}\p{N}%.]+/u', ' ', lc5_norm($text)) . ' '; $p = trim(preg_replace('/[^\p{L}\p{N}%.]+/u', ' ', lc5_norm($phrase)));
    if ($p === '') { return false; } if (mb_strpos($t, ' ' . $p . ' ') !== false) { return true; }
    if (mb_strpos($p, ' ') === false) { foreach (explode(' ', trim($t)) as $w) { if (lcq_near($w, $p)) { return true; } } }
    return false;
}

lc5_register('short', [
    'label' => 'Short answer (keywords and synonyms)', 'icon' => 'input-cursor', 'auto' => true,
    'help' => "answer: the main answer (a full match gives all the marks)\naccept: another right answer | another one\nkeywords: word or synonym | synonym, next keyword, … (each found keyword counts)\nmin keywords 2 (how many keywords give all the marks; default all)\nwrong: an expression that makes the answer wrong | another\n? explanation shown after\n\nanswer: photosynthesis\nkeywords: sunlight | light, chlorophyll, carbon dioxide | CO2, glucose | sugar\nmin keywords 3\nwrong: respiration",
    'parse' => function (string $src, array $x): array {
        $d = ['answer' => [], 'keywords' => [], 'min' => 0, 'wrong' => [], 'why' => ''];
        foreach (lc5_lines($src) as $no => $l) {
            if (preg_match('/^(answer|accept)\s*:\s*(.+)$/i', $l, $m)) { foreach (explode('|', $m[2]) as $a) { if (trim($a) !== '') { $d['answer'][] = trim($a); } } continue; }
            if (preg_match('/^keywords?\s*:\s*(.+)$/i', $l, $m)) { foreach (explode(',', $m[1]) as $k) { $syn = array_values(array_filter(array_map('trim', explode('|', $k)), 'strlen')); if ($syn) { $d['keywords'][] = $syn; } } continue; }
            if (preg_match('/^min\s+keywords?\s+(\d+)$/i', $l, $m)) { $d['min'] = (int) $m[1]; continue; }
            if (preg_match('/^wrong\s*:\s*(.+)$/i', $l, $m)) { foreach (explode('|', $m[1]) as $a) { if (trim($a) !== '') { $d['wrong'][] = trim($a); } } continue; }
            if ($l[0] === '?') { $d['why'] = trim(substr($l, 1)); continue; }
            lc5_fail('Line ' . ($no + 1) . ': start the line with answer:, accept:, keywords:, min keywords, wrong: or ?');
        }
        if (!$d['answer'] && !$d['keywords']) { lc5_fail('Write the answer: or the keywords: the answer must contain.'); }
        if ($d['min'] > count($d['keywords'])) { lc5_fail('min keywords is more than the number of keywords.'); }
        return ['items' => $d['keywords'] ?: [['(answer)']], 'spec' => $d];
    },
    'form' => function (array $d, string $seed, array $st, string $u): string { return '<input name="r[0]" class="form-control form-control-sm" maxlength="500" autocomplete="off" aria-label="Your answer">'; },
    'grade' => function (array $d, string $seed, $r): array {
        $s = $d['spec']; $ans = mb_substr(trim((string) (is_array($r) ? ($r[0] ?? '') : '')), 0, 500); $items = [];
        $bad = array_values(array_filter($s['wrong'], function ($w) use ($ans) { return lcq_has($ans, $w); }));
        $full = (bool) array_filter($s['answer'], function ($a) use ($ans) { return lc5_norm($ans) === lc5_norm($a) || lcq_near(lc5_norm($ans), lc5_norm($a)) || (mb_strlen($a) > 3 && lcq_has($ans, $a) && mb_strlen($ans) <= mb_strlen($a) * 3); });
        if ($s['keywords']) {
            foreach ($s['keywords'] as $syn) { $hit = (bool) array_filter($syn, function ($k) use ($ans) { return lcq_has($ans, $k); }); $items[] = ['label' => 'Mentions “' . $syn[0] . '”', 'ok' => ($hit || $full) && !$bad, 'given' => $hit ? 'yes' : 'no', 'answer' => implode(' / ', $syn), 'why' => '']; }
            $need = $s['min'] ?: count($s['keywords']); $found = count(array_filter($items, function ($x) { return $x['ok']; }));
            $right = $bad ? 0 : ($full ? $need : min($need, $found)); $total = $need;
        } else { $items[] = ['label' => 'Answer', 'ok' => $full && !$bad, 'given' => $ans !== '' ? $ans : '—', 'answer' => implode(' / ', $s['answer']), 'why' => '']; $right = (int) ($full && !$bad); $total = 1; }
        if ($bad) { $items[] = ['label' => 'Contains a wrong idea', 'ok' => false, 'given' => '“' . $bad[0] . '”', 'answer' => 'not “' . $bad[0] . '”', 'why' => '']; }
        if ($s['why'] !== '' && $items) { $items[0]['why'] = $s['why']; }
        return ['right' => $right, 'total' => $total, 'attempted' => $ans !== '', 'items' => $items];
    },
]);

/* ------------------------------------------------------------------ mathematics */

/** Evaluates a maths expression safely (numbers, x and other one-letter variables, + - * / ^, brackets, 2x, sqrt …). */
function lcq_math(string $e, array $vars = [])
{
    $e = str_replace(['×', '÷', '−', '²', '³', '√', 'π', ','], ['*', '/', '-', '^2', '^3', 'sqrt', 'pi', '.'], mb_strtolower(trim($e)));
    if ($e === '' || mb_strlen($e) > 200) { return null; }
    if (!preg_match_all('/\s*(\d+(?:\.\d+)?%?|sqrt|abs|sin|cos|tan|ln|log|pi|[a-z]|[-+*\/^()])\s*/A', $e, $m)) { return null; }
    if (implode('', $m[0]) !== $e) { return null; }
    $t = $m[1]; $out = [];
    // implicit multiplication: 2x, 2(…), (…)(…), x(…), )x
    $fn = ['sqrt', 'abs', 'sin', 'cos', 'tan', 'ln', 'log'];
    $ends = function ($x) use ($fn) { return !in_array($x, $fn, true) && (bool) preg_match('/^(\d|[a-z)]|pi)/', $x); };      // a value ends here
    $starts = function ($x) { return (bool) preg_match('/^(\d|[a-z(]|pi)/', $x); };                                          // a value starts here
    foreach ($t as $tok) { $prev = $out ? end($out) : null; if ($prev !== null && $ends($prev) && $starts($tok)) { $out[] = '*'; } $out[] = $tok; } // 2x, 2(x+1), (a)(b), x sqrt(2)
    $p = 0; $n = count($out);
    $expr = function () use (&$expr, &$term, &$p, $out) { $v = $term(); while ($p < count($out) && ($out[$p] === '+' || $out[$p] === '-')) { $op = $out[$p++]; $w = $term(); if ($v === null || $w === null) { return null; } $v = $op === '+' ? $v + $w : $v - $w; } return $v; };
    $pow = null; $unary = null; $atom = null;
    $term = function () use (&$unary, &$p, $out) { $v = $unary(); while ($p < count($out) && ($out[$p] === '*' || $out[$p] === '/')) { $op = $out[$p++]; $w = $unary(); if ($v === null || $w === null) { return null; } if ($op === '/' && abs($w) < 1e-300) { return null; } $v = $op === '*' ? $v * $w : $v / $w; } return $v; };
    $unary = function () use (&$unary, &$pow, &$p, $out) { if ($p < count($out) && ($out[$p] === '-' || $out[$p] === '+')) { $neg = $out[$p++] === '-'; $v = $unary(); return $v === null ? null : ($neg ? -$v : $v); } return $pow(); };
    $pow = function () use (&$atom, &$unary, &$p, $out) { $b = $atom(); if ($p < count($out) && $out[$p] === '^') { $p++; $x = $unary(); if ($b === null || $x === null) { return null; } $r = pow($b, $x); return is_nan($r) || is_infinite($r) ? null : $r; } return $b; };
    $atom = function () use (&$expr, &$atom, &$p, $out, $vars) {
        if ($p >= count($out)) { return null; } $tok = $out[$p++];
        if ($tok === '(') { $v = $expr(); if ($p >= count($out) || $out[$p] !== ')') { return null; } $p++; return $v; }
        if (preg_match('/^(\d+(?:\.\d+)?)(%?)$/', $tok, $mm)) { return (float) $mm[1] / ($mm[2] ? 100 : 1); }
        if ($tok === 'pi') { return M_PI; }
        if (in_array($tok, ['sqrt', 'abs', 'sin', 'cos', 'tan', 'ln', 'log'], true)) { $v = $atom(); if ($v === null) { return null; } switch ($tok) { case 'sqrt': return $v < 0 ? null : sqrt($v); case 'abs': return abs($v); case 'sin': return sin($v); case 'cos': return cos($v); case 'tan': return tan($v); case 'ln': return $v <= 0 ? null : log($v); case 'log': return $v <= 0 ? null : log10($v); } }
        if (preg_match('/^[a-z]$/', $tok)) { return array_key_exists($tok, $vars) ? (float) $vars[$tok] : null; }
        return null;
    };
    $v = $expr(); return $p === $n && $v !== null && is_finite($v) ? $v : null;
}
function lcq_vars(string $e): array { preg_match_all('/(?<![a-z])([a-z])(?![a-z])/', str_replace(['sqrt', 'abs', 'sin', 'cos', 'tan', 'ln', 'log', 'pi'], '', mb_strtolower($e)), $m); return array_values(array_unique($m[1])); }
/** Same value at many points (expressions) or the same number (values). */
function lcq_equiv(string $given, string $want, float $tol): bool
{
    $vars = array_unique(array_merge(lcq_vars($given), lcq_vars($want)));
    if (!$vars) { $a = lcq_math($given); $b = lcq_math($want); return $a !== null && $b !== null && abs($a - $b) <= max($tol, 1e-9 * max(1, abs($b))); }
    $pts = 0;
    for ($i = 0; $i < 12; $i++) {
        $v = []; foreach ($vars as $k => $x) { $v[$x] = 0.37 + 1.3 * $i + 0.71 * $k; }
        $a = lcq_math($given, $v); $b = lcq_math($want, $v); if ($a === null && $b === null) { continue; } if ($a === null || $b === null) { return false; }
        if (abs($a - $b) > max($tol, 1e-7 * max(1, abs($b)))) { return false; } $pts++;
    }
    return $pts >= 6;
}

lc5_register('math', [
    'label' => 'Mathematical answer (value or expression)', 'icon' => 'calculator-fill', 'auto' => true,
    'help' => "answer: 3/4  (accepted as 0.75, 6/8, 75%)\nanswer: 2x + 6  (an expression: 2(x+3) is accepted too)\ntolerance 0.01 (optional)\nunit cm² (optional, shown after the box)\nworking (optional: a box for the steps; a teacher then confirms the mark)\n? explanation shown after\n\nanswer: 2(x + 3)\n? Take 2 out as a common factor.",
    'parse' => function (string $src, array $x): array {
        $d = ['a' => '', 'tol' => 0.0, 'unit' => '', 'working' => false, 'why' => ''];
        foreach (lc5_lines($src) as $no => $l) {
            if (preg_match('/^answer\s*:\s*(.+)$/i', $l, $m)) { $d['a'] = trim($m[1]); continue; }
            if (preg_match('/^tolerance\s+([\d.]+)$/i', $l, $m)) { $d['tol'] = (float) $m[1]; continue; }
            if (preg_match('/^unit\s+(.+)$/i', $l, $m)) { $d['unit'] = trim($m[1]); continue; }
            if (preg_match('/^working$/i', $l)) { $d['working'] = true; continue; }
            if ($l[0] === '?') { $d['why'] = trim(substr($l, 1)); continue; }
            lc5_fail('Line ' . ($no + 1) . ': start the line with answer:, tolerance, unit, working or ?');
        }
        if ($d['a'] === '') { lc5_fail('Write the answer: line.'); }
        $vars = lcq_vars($d['a']); $test = []; foreach ($vars as $k => $v) { $test[$v] = 1.5 + $k; }
        if (lcq_math($d['a'], $test) === null) { lc5_fail('The answer “' . $d['a'] . '” is not a value or expression I can calculate.'); }
        return ['items' => [$d]];
    },
    'form' => function (array $d, string $seed, array $st, string $u): string { $x = $d['items'][0]; return '<div class="input-group input-group-sm" style="max-width:320px"><input name="r[0]" class="form-control font-monospace" autocomplete="off" aria-label="Your answer" placeholder="e.g. 3/4 or 2(x+3)">' . ($x['unit'] !== '' ? '<span class="input-group-text">' . lc5_e($x['unit']) . '</span>' : '') . '</div><div class="small text-muted">Use / for fractions, ^ for powers, sqrt( ) for square roots.</div>' . ($x['working'] ? '<textarea name="r[1]" rows="4" class="form-control form-control-sm mt-1" placeholder="Your working, step by step" aria-label="Working"></textarea>' : ''); },
    'grade' => function (array $d, string $seed, $r): array {
        $x = $d['items'][0]; $g = mb_substr(trim((string) (is_array($r) ? ($r[0] ?? '') : '')), 0, 200);
        $ok = $g !== '' && lcq_equiv($g, $x['a'], (float) $x['tol']);
        $res = ['right' => (int) $ok, 'total' => 1, 'attempted' => $g !== '', 'items' => [['label' => 'Answer', 'ok' => $ok, 'given' => $g !== '' ? $g : '—', 'answer' => $x['a'] . ((float) $x['tol'] ? ' ± ' . $x['tol'] : ''), 'why' => $x['why']]]];
        if ($x['working']) { $w = mb_substr(trim((string) ($r[1] ?? '')), 0, 5000); $res['review'] = true; $res['preview'] = '<div class="small"><b>Working:</b><div class="border rounded p-2" style="white-space:pre-wrap">' . lc5_e($w !== '' ? $w : '(none)') . '</div></div>'; }
        return $res;
    },
]);

/* ------------------------------------------------------------------ essay: rubric-assisted, always confirmed by a teacher */

lc5_register('essay', [
    'label' => 'Long answer / essay (rubric, teacher confirms)', 'icon' => 'journal-text', 'auto' => true,
    'help' => "One rubric criterion per line: criterion | marks | keywords that show it (comma separated; optional). Optional: min words 150. The engine suggests a mark from the keywords; a teacher always reads the essay and confirms.\n\nExplains what a budget is | 2 | income, expenses, plan\nGives a Rwandan example | 2 | RWF, Kigali, cooperative\nClear structure | 1\nmin words 120",
    'parse' => function (string $src, array $x): array {
        $c = []; $min = 0;
        foreach (lc5_lines($src) as $no => $l) {
            if (preg_match('/^min\s+words\s+(\d+)$/i', $l, $m)) { $min = (int) $m[1]; continue; }
            $p = array_map('trim', explode('|', $l)); if (count($p) < 2 || $p[0] === '' || !is_numeric($p[1]) || (float) $p[1] <= 0) { lc5_fail('Line ' . ($no + 1) . ': write criterion | marks | keywords.'); }
            $c[] = ['t' => $p[0], 'm' => (float) $p[1], 'k' => array_values(array_filter(array_map('trim', explode(',', $p[2] ?? '')), 'strlen'))];
        }
        if (!$c) { lc5_fail('Write at least one rubric criterion.'); }
        return ['items' => $c, 'min' => $min];
    },
    'form' => function (array $d, string $seed, array $st, string $u): string { return '<textarea name="r[0]" rows="10" class="form-control form-control-sm" maxlength="30000" aria-label="Your answer" data-lcq-words></textarea><div class="small text-muted"><span class="lcq-wc">0</span> words' . ($d['min'] ? ' · at least ' . (int) $d['min'] : '') . '</div><script>document.querySelectorAll("[data-lcq-words]").forEach(function(t){if(t._w){return;}t._w=1;t.addEventListener("input",function(){var n=t.value.trim()?t.value.trim().split(/\s+/).length:0;t.parentNode.querySelector(".lcq-wc").textContent=n;});});</script>'; },
    'grade' => function (array $d, string $seed, $r): array {
        $t = mb_substr(trim((string) (is_array($r) ? ($r[0] ?? '') : '')), 0, 30000); $words = $t === '' ? 0 : count(preg_split('/\s+/u', $t));
        $items = []; $tot = 0.0; $got = 0.0;
        foreach ($d['items'] as $c) { $tot += $c['m']; $hit = $c['k'] ? count(array_filter($c['k'], function ($k) use ($t) { return lcq_has($t, $k); })) : 0; $share = $c['k'] ? $hit / count($c['k']) : ($words >= max(1, $d['min']) ? 1 : 0); $got += $c['m'] * $share; $items[] = ['label' => $c['t'] . ' (' . $c['m'] . ')', 'ok' => $share >= 0.5, 'given' => $c['k'] ? $hit . ' of ' . count($c['k']) . ' key ideas' : 'teacher judges', 'answer' => $c['k'] ? implode(', ', $c['k']) : 'teacher judges', 'why' => '']; }
        if ($d['min'] && $words < $d['min']) { $got *= $words / $d['min']; $items[] = ['label' => 'At least ' . $d['min'] . ' words', 'ok' => false, 'given' => $words . ' words', 'answer' => $d['min'] . ' words', 'why' => '']; }
        // the suggestion is expressed as right / total for the engine's marks; the teacher confirms it
        return ['right' => round($got, 2), 'total' => $tot, 'attempted' => $t !== '', 'items' => $items, 'review' => true, 'preview' => '<div class="border rounded p-2 small" style="white-space:pre-wrap;max-height:360px;overflow:auto">' . lc5_e($t !== '' ? $t : '(empty)') . '</div><div class="small text-muted">' . $words . ' words · mark suggested from the rubric — the teacher decides</div>'];
    },
]);

/* ------------------------------------------------------------------ responses reviewed by a teacher (examinations) */

foreach (['upload' => ['File upload (teacher marks)', 'cloud-upload', 'The learner uploads a file (PDF, Word, Excel, picture …).'], 'audio' => ['Audio response / speaking (teacher marks)', 'mic', 'The learner records or uploads an audio answer (pronunciation, vocabulary, fluency …).'], 'video' => ['Video response (teacher marks)', 'camera-video', 'The learner records or uploads a video answer.'], 'oral' => ['Oral assessment (teacher records the mark)', 'person-video3', 'Done live with a teacher (in person or by call); the teacher records the mark.']] as $tk => [$lab, $ico, $hlp]) {
    lc5_register($tk, [
        'label' => $lab, 'icon' => $ico, 'auto' => true, 'scope' => 'question',
        'help' => $hlp . " Write the marking criteria, one per line (criterion | marks).\n\nClear pronunciation | 4\nRight vocabulary | 3\nFluency | 3",
        'parse' => function (string $src, array $x): array {
            $c = []; foreach (lc5_lines($src) as $no => $l) { $p = array_map('trim', explode('|', $l)); if (count($p) < 2 || !is_numeric($p[1])) { lc5_fail('Line ' . ($no + 1) . ': write criterion | marks.'); } $c[] = ['t' => $p[0], 'm' => (float) $p[1], 'k' => []]; }
            if (!$c) { lc5_fail('Write at least one marking criterion.'); } return ['items' => $c];
        },
        // CHANGED (batch 70): a real file field (and a recorder for audio / video); the examination saves the file
        'form' => function (array $d, string $seed, array $st, string $u) use ($tk): string {
            if ($tk === 'oral') { return '<div class="small text-muted">Your teacher assesses this part with you and records the mark.</div>'; }
            $id = 'lcqf' . substr(md5($seed), 0, 10); $acc = ['upload' => '.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png,.zip,.txt', 'audio' => 'audio/*', 'video' => 'video/*,audio/*'][$tk];
            $have = is_array($st['saved'] ?? null) && !empty($st['saved']['file_name']) ? '<div class="small mb-1"><i class="bi bi-paperclip"></i> Saved: ' . lc5_e($st['saved']['file_name']) . ' (send another file to replace it)</div>' : '';
            return $have . ($tk !== 'upload' ? '<button type="button" class="btn btn-sm btn-outline-primary py-0 mb-1" data-lc5-rec="' . $tk . '" data-target="' . $id . '" data-out="' . $id . 'o" data-label="' . ($tk === 'video' ? 'Record a video' : 'Record audio') . '">' . ($tk === 'video' ? 'Record a video' : 'Record audio') . '</button>' : '')
                . '<input type="file" name="r[file]" id="' . $id . '" accept="' . $acc . '" class="form-control form-control-sm" aria-label="Answer file"><div id="' . $id . 'o" class="mt-1"></div><div class="small text-muted">' . ($tk === 'upload' ? 'PDF, Word, Excel, PowerPoint, picture, ZIP or text — up to 10 MB.' : 'Record here or attach a recording — up to 25 MB.') . ' A teacher marks it.</div>';
        },
        'grade' => function (array $d, string $seed, $r) use ($tk): array {
            $tot = array_sum(array_column($d['items'], 'm')); $f = is_array($r) && !empty($r['file_name']) ? (string) $r['file_name'] : '';
            return ['right' => 0, 'total' => $tot ?: 1, 'attempted' => $tk === 'oral' || $f !== '', 'review' => true, 'file' => $f,
                    'items' => array_map(function ($c) { return ['label' => $c['t'] . ' (' . $c['m'] . ')', 'ok' => false, 'given' => 'teacher marks', 'answer' => 'teacher marks', 'why' => '']; }, $d['items'])];
        },
    ]);
}