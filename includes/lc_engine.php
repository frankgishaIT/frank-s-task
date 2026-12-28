<?php
/**
 * NEW FILE: includes/lc_engine.php — RM PRACTICAL LEARNING ENGINE, activity types (spec 24 §3.1, batch 65).
 *
 * Built-in types: assignment (text / file / audio / video, marked by a teacher), questions, fill in the blanks,
 * matching, put in order, sort into groups (drag and drop), calculations, find on the picture, step-by-step scenario.
 * Every automatic type is marked ON THE SERVER: the learner's page never contains the answers (choices are sent as
 * per-learner tokens in a per-learner order), so they cannot be read from the page source.
 *
 * EXTENDING: a new type is one file in includes/lc_types/<type>.php that calls lc5_register('<type>', [...]) with
 * label, help, auto, parse(source, extra), form(def, seed, state, name), grade(def, seed, response). Nothing else
 * in the platform needs to change (builder, learner page, try-it page and marking all go through this registry).
 *
 * Authors write the content in short plain-text formats (see each type's help); the parser explains mistakes in words.
 */
require_once __DIR__ . '/lc_access.php'; // (lc_content + the attempts table)

$GLOBALS['LC5_TYPES'] = [
    'assignment' => ['label' => 'Practical assignment (marked by a teacher)', 'icon' => 'pencil-square', 'auto' => false, 'help' => 'The learner writes an answer and / or sends a file, an audio or a video recording. A teacher marks it with feedback.'],
    'quiz' => ['label' => 'Questions (choose the answers)', 'icon' => 'ui-checks', 'auto' => true, 'help' => "One question per paragraph (leave an empty line between questions). Start the right answer(s) with * and the wrong ones with -. Several * = choose all that apply. A line starting with ? explains the answer.\n\nWhat is 1/2 + 1/4?\n* 3/4\n- 2/6\n- 1/8\n? Make the denominators the same: 2/4 + 1/4.\n\nWhich are assets?\n* Cash\n* Stock\n- Loan from the bank"],
    'blanks' => ['label' => 'Fill in the blanks', 'icon' => 'input-cursor-text', 'auto' => true, 'help' => "Write the text and put each missing word in [brackets]. Other accepted answers go after a | sign. Numbers are compared as numbers (1,000 = 1000).\n\nThe capital of Rwanda is [Kigali]. A year has [12|twelve] months."],
    'matching' => ['label' => 'Matching', 'icon' => 'arrow-left-right', 'auto' => true, 'help' => "One pair per line: left = right. Extra wrong choices: a line starting with =\n\nDebit = Left side of an account\nCredit = Right side of an account\n= Middle of an account"],
    'ordering' => ['label' => 'Put in the right order', 'icon' => 'sort-numeric-down', 'auto' => true, 'help' => "One item per line, in the RIGHT order (the learner sees them mixed).\n\nOpen Excel\nType the figures\nSelect the cells\nInsert the chart"],
    'categorize' => ['label' => 'Sort into groups (drag and drop)', 'icon' => 'grid-3x2-gap', 'auto' => true, 'help' => "One group per line: Group: item; item; item\n\nAssets: Cash; Stock; Equipment\nLiabilities: Bank loan; Supplier owed"],
    'numeric' => ['label' => 'Calculations', 'icon' => 'calculator', 'auto' => true, 'help' => "One calculation per line: question = answer, optionally ± tolerance and a unit.\n\nA shirt costs 8,000 and the price goes up 15%. New price? = 9200 RWF\nArea of a circle with radius 3 cm? = 28.27 ± 0.05 cm²"],
    'hotspot' => ['label' => 'Find on the picture', 'icon' => 'bullseye', 'auto' => true, 'help' => "Upload the picture, then draw a box on each place to find and name it (or type: name @ left, top, width, height in % of the picture).\n\nNucleus @ 40, 35, 20, 20"],
    'steps' => ['label' => 'Step-by-step scenario', 'icon' => 'signpost-split', 'auto' => true, 'help' => "One step per paragraph: the situation, then the choices. * = right choice, - = wrong choice. After >> write the feedback the learner sees after choosing.\n\nA customer pays 10,000 for goods of 8,500. What do you do first?\n* Count the change: 1,500 >> Correct, always check the change.\n- Give the goods >> Not yet: first settle the payment.\n\nThe customer asks for a receipt.\n* Issue the EBM receipt >> Right.\n- Write it by hand >> A handwritten note is not a valid receipt."],
];

/** Registers an extra activity type (from includes/lc_types/*.php). */
function lc5_register(string $type, array $spec): void
{
    if (!preg_match('/^[a-z][a-z0-9_]{1,30}$/', $type) || isset($GLOBALS['LC5_TYPES'][$type])) { return; }
    foreach (['label', 'parse', 'form', 'grade'] as $k) { if (!isset($spec[$k])) { return; } }
    $GLOBALS['LC5_TYPES'][$type] = $spec + ['icon' => 'puzzle', 'auto' => true, 'help' => ''];
}
foreach (glob(__DIR__ . '/lc_types/*.php') ?: [] as $f) { require_once $f; }

/** Audio and video a learner may send for an assignment (recorded in the browser or attached). */
const LC5_MEDIA_TYPES = ['audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/webm' => 'webm', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
    'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/ogg' => 'ogv'];
const LC5_MEDIA_MAX = 25 * 1024 * 1024;

function lc5_types(): array { return $GLOBALS['LC5_TYPES']; }
function lc5_label(string $type): string { return $GLOBALS['LC5_TYPES'][$type]['label'] ?? $type; }
function lc5_is_auto(string $type): bool { return !empty($GLOBALS['LC5_TYPES'][$type]['auto']); }

function lc5_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    lc2_ensure($conn);
    $r = null; try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM lc_settings WHERE name = 'engine_schema'")); } catch (Throwable $e) { }
    if ($r && $r[0] === '1') { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('lc5_ensure: ' . $e->getMessage()); } };
    lc3_ensure($conn);
    $has = function (string $t, string $c) use ($conn): bool { try { return (bool) mysqli_fetch_row(mysqli_query($conn, "SHOW COLUMNS FROM $t LIKE '$c'")); } catch (Throwable $e) { return false; } };
    if (!$has('lc_activity_attempts', 'result_json')) { $q('ALTER TABLE lc_activity_attempts ADD COLUMN result_json MEDIUMTEXT NULL'); }
    if (!$has('lc_activity_attempts', 'auto')) { $q('ALTER TABLE lc_activity_attempts ADD COLUMN auto TINYINT(1) NOT NULL DEFAULT 0'); }
    if (!$has('lc_activity_attempts', 'passed')) { $q('ALTER TABLE lc_activity_attempts ADD COLUMN passed TINYINT(1) NULL'); }
    if (!$has('lc_activity_attempts', 'media_ref')) { $q('ALTER TABLE lc_activity_attempts ADD COLUMN media_ref VARCHAR(40) NULL'); }
    if (!$has('lc_activity_attempts', 'media_name')) { $q('ALTER TABLE lc_activity_attempts ADD COLUMN media_name VARCHAR(200) NULL'); }
    $q("DELETE FROM lc_settings WHERE name = 'engine_secret'");
    $q("INSERT INTO lc_settings (name, value) VALUES ('engine_secret', '" . bin2hex(random_bytes(24)) . "')");
    $q("DELETE FROM lc_settings WHERE name = 'engine_schema'");
    $q("INSERT INTO lc_settings (name, value) VALUES ('engine_schema', '1')");
}

/* ------------------------------------------------------------------ tokens: per learner, never the answer */

function lc5_seed(mysqli $conn, int $activityId, string $viewer): string
{
    static $secret = null;
    if ($secret === null) { lc5_ensure($conn); $secret = (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM lc_settings WHERE name = 'engine_secret'"))[0] ?? 'rm'); }
    return hash_hmac('sha256', $activityId . '|' . $viewer, $secret);
}
function lc5_tok(string $seed, string $kind, $i): string { return substr(hash_hmac('sha256', $kind . ':' . $i, $seed), 0, 12); }
/** The keys of $list in a stable per-learner mixed order. */
function lc5_mix(array $keys, string $seed, string $kind): array { usort($keys, function ($a, $b) use ($seed, $kind) { return strcmp(lc5_tok($seed, $kind . 'o', $a), lc5_tok($seed, $kind . 'o', $b)); }); return $keys; }
/** Token → original index. */
function lc5_untok(string $seed, string $kind, int $n, $tok): ?int { for ($i = 0; $i < $n; $i++) { if (hash_equals(lc5_tok($seed, $kind, $i), (string) $tok)) { return $i; } } return null; }

/* ------------------------------------------------------------------ helpers */

function lc5_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function lc5_lines(string $s): array { return array_values(array_filter(array_map('trim', preg_split('/\R/u', $s)), function ($l) { return $l !== ''; })); }
function lc5_blocks(string $s): array
{
    $out = [];
    foreach (preg_split('/\R\s*\R/u', trim($s)) as $b) { $l = lc5_lines($b); if ($l) { $out[] = $l; } }
    return $out;
}
/** Text answer comparison: case, accents of spacing and final dot ignored; numbers compared as numbers. */
function lc5_norm(string $s): string { return rtrim(preg_replace('/\s+/u', ' ', mb_strtolower(trim($s))), '.'); }
function lc5_num(string $s): ?float
{
    $t = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim($s));
    if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $t)) { $t = str_replace(',', '', $t); }
    elseif (preg_match('/^-?\d+,\d+$/', $t)) { $t = str_replace(',', '.', $t); }
    return preg_match('/^-?\d+(\.\d+)?$/', $t) ? (float) $t : null;
}
function lc5_same(string $given, string $want): bool
{
    $a = lc5_num($given); $b = lc5_num($want);
    if ($a !== null && $b !== null) { return abs($a - $b) < 1e-9; }
    return lc5_norm($given) === lc5_norm($want);
}
function lc5_fail(string $m): void { throw new RuntimeException($m); }

/* ------------------------------------------------------------------ parse: author text → definition */

/**
 * Checks and turns the author's text into the stored definition. $extra: image (db:N) for hotspot, settings.
 * Throws RuntimeException with a message the author understands.
 */
function lc5_parse(string $type, string $src, array $extra = []): array
{
    $T = lc5_types(); if (!isset($T[$type])) { lc5_fail('Unknown activity type.'); }
    $src = trim(str_replace("\r", '', $src));
    $set = ['pass_pct' => max(0, min(100, (int) ($extra['pass_pct'] ?? 50))), 'attempts' => max(0, min(20, (int) ($extra['attempts'] ?? 3))), 'reveal' => !empty($extra['reveal']) ? 1 : 0];
    if (isset($T[$type]['parse'])) { $d = ($T[$type]['parse'])($src, $extra); return $d + $set + ['source' => $src]; }
    if ($src === '' && $type !== 'assignment' && empty($extra['allow_empty'])) { lc5_fail('Write the content of the activity (see the example).'); }
    switch ($type) {
        case 'quiz':
            $qs = [];
            foreach (lc5_blocks($src) as $n => $b) {
                $q = array_shift($b); $o = []; $why = ''; $no = $n + 1;
                foreach ($b as $l) {
                    $c = mb_substr($l, 0, 1); $t = trim(mb_substr($l, 1));
                    if ($c === '*' || $c === '-') { if ($t === '') { lc5_fail("Question $no: an answer is empty."); } $o[] = ['t' => $t, 'ok' => $c === '*']; }
                    elseif ($c === '?') { $why = $t; }
                    else { lc5_fail("Question $no: start each answer with * (right) or - (wrong): “" . mb_strimwidth($l, 0, 40, '…') . '”.'); }
                }
                $right = count(array_filter($o, function ($x) { return $x['ok']; }));
                if (count($o) < 2) { lc5_fail("Question $no needs at least 2 answers."); }
                if (!$right) { lc5_fail("Question $no has no right answer (start it with *)."); }
                $qs[] = ['q' => $q, 'o' => $o, 'multi' => $right > 1, 'why' => $why];
            }
            if (!$qs || count($qs) > 100) { lc5_fail('Write 1 to 100 questions.'); }
            return ['items' => $qs] + $set + ['source' => $src];
        case 'blanks':
            if (!preg_match_all('/\[([^\[\]]+)\]/u', $src, $m)) { lc5_fail('Put at least one missing word in [brackets].'); }
            $ans = array_map(function ($x) { return array_values(array_filter(array_map('trim', explode('|', $x)), 'strlen')); }, $m[1]);
            foreach ($ans as $i => $a) { if (!$a) { lc5_fail('Blank ' . ($i + 1) . ' is empty.'); } }
            if (count($ans) > 100) { lc5_fail('At most 100 blanks.'); }
            return ['parts' => preg_split('/\[[^\[\]]+\]/u', $src), 'items' => $ans] + $set + ['source' => $src];
        case 'matching':
            $pairs = []; $extraR = [];
            foreach (lc5_lines($src) as $l) {
                if (mb_substr($l, 0, 1) === '=') { $r = trim(mb_substr($l, 1)); if ($r !== '') { $extraR[] = $r; } continue; }
                $p = explode('=', $l, 2); if (count($p) < 2 || trim($p[0]) === '' || trim($p[1]) === '') { lc5_fail('Write each pair as: left = right (“' . mb_strimwidth($l, 0, 40, '…') . '”).'); }
                $pairs[] = [trim($p[0]), trim($p[1])];
            }
            if (count($pairs) < 2 || count($pairs) > 40) { lc5_fail('Write 2 to 40 pairs.'); }
            return ['items' => $pairs, 'extra' => $extraR] + $set + ['source' => $src];
        case 'ordering':
            $it = lc5_lines($src); if (count($it) < 3 || count($it) > 30) { lc5_fail('Write 3 to 30 items, one per line, in the right order.'); }
            if (count(array_unique(array_map('lc5_norm', $it))) !== count($it)) { lc5_fail('Two items are the same: make each line different.'); }
            return ['items' => $it] + $set + ['source' => $src];
        case 'categorize':
            $groups = []; $seen = [];
            foreach (lc5_lines($src) as $l) {
                $p = explode(':', $l, 2); if (count($p) < 2 || trim($p[0]) === '') { lc5_fail('Write each group as: Group: item; item (“' . mb_strimwidth($l, 0, 40, '…') . '”).'); }
                $items = array_values(array_filter(array_map('trim', explode(';', $p[1])), 'strlen'));
                if (!$items) { lc5_fail('The group “' . trim($p[0]) . '” has no item.'); }
                foreach ($items as $x) { if (isset($seen[lc5_norm($x)])) { lc5_fail('“' . $x . '” is in two groups.'); } $seen[lc5_norm($x)] = 1; }
                $groups[] = ['name' => trim($p[0]), 'items' => $items];
            }
            if (count($groups) < 2 || count($groups) > 8 || count($seen) > 60) { lc5_fail('Write 2 to 8 groups (at most 60 items).'); }
            return ['groups' => $groups] + $set + ['source' => $src];
        case 'numeric':
            $qs = [];
            foreach (lc5_lines($src) as $n => $l) {
                if (!preg_match('/^(.+)=\s*(-?[\d.,\s]+?)\s*(?:(?:±|\+\/-|\+-)\s*([\d.,]+))?\s*([^\d\s.,±+\-][^=]*)?$/u', $l, $m)) { lc5_fail('Line ' . ($n + 1) . ': write question = answer (for example: 15% of 2,000? = 300).'); }
                $ans = lc5_num($m[2]); $tol = isset($m[3]) && $m[3] !== '' ? lc5_num($m[3]) : 0.0;
                if ($ans === null || $tol === null) { lc5_fail('Line ' . ($n + 1) . ': the answer must be a number.'); }
                $qs[] = ['q' => trim($m[1]), 'a' => $ans, 'tol' => abs($tol), 'unit' => trim($m[4] ?? '')];
            }
            if (!$qs || count($qs) > 50) { lc5_fail('Write 1 to 50 calculations.'); }
            return ['items' => $qs] + $set + ['source' => $src];
        case 'hotspot':
            $img = (string) ($extra['image'] ?? ''); if (!preg_match('/^db:\d+$/', $img)) { lc5_fail('Upload the picture.'); }
            $t = [];
            foreach (lc5_lines($src) as $n => $l) {
                if (!preg_match('/^(.+?)\s*@\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)$/u', $l, $m)) { lc5_fail('Line ' . ($n + 1) . ': write name @ left, top, width, height (draw the box on the picture).'); }
                $b = array_map('floatval', array_slice($m, 2, 4));
                if ($b[2] < 1 || $b[3] < 1 || $b[0] + $b[2] > 100.5 || $b[1] + $b[3] > 100.5) { lc5_fail('The box of “' . $m[1] . '” is outside the picture.'); }
                $t[] = ['label' => trim($m[1]), 'box' => $b];
            }
            if ((!$t && empty($extra['allow_empty'])) || count($t) > 20) { lc5_fail('Mark 1 to 20 places on the picture.'); }
            return ['image' => $img, 'items' => $t] + $set + ['source' => $src];
        case 'steps':
            $st = [];
            foreach (lc5_blocks($src) as $n => $b) {
                $q = array_shift($b); $o = []; $no = $n + 1;
                foreach ($b as $l) {
                    $c = mb_substr($l, 0, 1); if ($c !== '*' && $c !== '-') { lc5_fail("Step $no: start each choice with * (right) or - (wrong)."); }
                    $p = explode('>>', mb_substr($l, 1), 2); $o[] = ['t' => trim($p[0]), 'ok' => $c === '*', 'fb' => trim($p[1] ?? '')];
                }
                if (count($o) < 2 || !array_filter($o, function ($x) { return $x['ok']; })) { lc5_fail("Step $no needs at least 2 choices and one right choice (*)."); }
                $st[] = ['q' => $q, 'o' => $o];
            }
            if (!$st || count($st) > 30) { lc5_fail('Write 1 to 30 steps.'); }
            return ['items' => $st] + $set + ['source' => $src];
    }
    return $set + ['source' => $src];
}

/** Number of things marked (for the builder list). */
function lc5_count(string $type, array $d): int
{
    if ($type === 'categorize') { return array_sum(array_map(function ($g) { return count($g['items']); }, $d['groups'] ?? [])); }
    return count($d['items'] ?? []);
}

/* ------------------------------------------------------------------ the learner's form (no answers inside) */

/**
 * The fields of an automatic activity, named r[...]. $state is the running state of a step-by-step scenario.
 * Works without JavaScript (selects / inputs); lc5_assets() adds drag and drop and picture clicking.
 */
function lc5_form(string $type, array $d, string $seed, array $state = [], string $fileUrl = ''): string
{
    $T = lc5_types(); if (isset($T[$type]['form'])) { return ($T[$type]['form'])($d, $seed, $state, $fileUrl); }
    $h = '';
    switch ($type) {
        case 'quiz':
            foreach ($d['items'] as $qi => $q) {
                $h .= '<fieldset class="mb-2"><legend class="fs-6 fw-semibold mb-1">' . ($qi + 1) . '. ' . lc5_e($q['q']) . ($q['multi'] ? ' <span class="text-muted small">(choose all that apply)</span>' : '') . '</legend>';
                foreach (lc5_mix(array_keys($q['o']), $seed, 'q' . $qi) as $oi) { $tk = lc5_tok($seed, 'q' . $qi, $oi); $h .= '<label class="d-block"><input type="' . ($q['multi'] ? 'checkbox' : 'radio') . '" name="r[' . $qi . '][]" value="' . $tk . '"> ' . lc5_e($q['o'][$oi]['t']) . '</label>'; }
                $h .= '</fieldset>';
            }
            return $h;
        case 'blanks':
            $h = '<div style="line-height:2.2">';
            foreach ($d['parts'] as $i => $p) { $h .= nl2br(lc5_e($p)); if ($i < count($d['items'])) { $w = max(4, min(18, mb_strlen($d['items'][$i][0]) + 2)); $h .= ' <input name="r[' . $i . ']" class="form-control form-control-sm d-inline-block" style="width:' . $w . 'ch" aria-label="Blank ' . ($i + 1) . '" autocomplete="off"> '; } }
            return $h . '</div>';
        case 'matching':
            $rights = array_merge(array_column($d['items'], 1), $d['extra'] ?? []);
            $opts = ''; foreach (lc5_mix(array_keys($rights), $seed, 'm') as $ri) { $opts .= '<option value="' . lc5_tok($seed, 'm', $ri) . '">' . lc5_e($rights[$ri]) . '</option>'; }
            $h = '<table class="table table-sm align-middle mb-0">';
            foreach ($d['items'] as $li => $p) { $h .= '<tr><td style="width:45%">' . lc5_e($p[0]) . '</td><td><select name="r[' . $li . ']" class="form-select form-select-sm" aria-label="Match for ' . lc5_e($p[0]) . '"><option value="">— choose —</option>' . $opts . '</select></td></tr>'; }
            return $h . '</table>';
        case 'ordering':
            $n = count($d['items']); $h = '<ol class="list-unstyled lc5-order mb-0" data-lc5="order">';
            foreach (lc5_mix(array_keys($d['items']), $seed, 'o') as $pos => $i) {
                $tk = lc5_tok($seed, 'o', $i); $sel = ''; for ($k = 1; $k <= $n; $k++) { $sel .= '<option value="' . $k . '"' . ($k === $pos + 1 ? ' selected' : '') . '>' . $k . '</option>'; }
                $h .= '<li class="lc5-chip d-flex align-items-center gap-2" draggable="true"><select name="r[' . $tk . ']" class="form-select form-select-sm" style="width:70px" aria-label="Position of ' . lc5_e($d['items'][$i]) . '">' . $sel . '</select><span class="flex-grow-1">' . lc5_e($d['items'][$i]) . '</span><span class="lc5-move"><button type="button" class="btn btn-sm btn-light py-0" data-mv="-1" aria-label="Move up">↑</button><button type="button" class="btn btn-sm btn-light py-0" data-mv="1" aria-label="Move down">↓</button></span></li>';
            }
            return $h . '</ol>';
        case 'categorize':
            $all = []; foreach ($d['groups'] as $gi => $g) { foreach ($g['items'] as $ii => $x) { $all[] = [$gi, $ii, $x]; } }
            $gopt = ''; foreach ($d['groups'] as $gi => $g) { $gopt .= '<option value="' . $gi . '">' . lc5_e($g['name']) . '</option>'; }
            $h = '<div data-lc5="sort"><div class="d-flex flex-wrap gap-2 mb-2 lc5-buckets">';
            foreach ($d['groups'] as $gi => $g) { $h .= '<div class="lc5-bucket border rounded p-1" data-g="' . $gi . '"><div class="fw-semibold small">' . lc5_e($g['name']) . '</div></div>'; }
            $h .= '</div><div class="lc5-pool d-flex flex-wrap gap-1">';
            foreach (lc5_mix(array_keys($all), $seed, 'c') as $k) { $tk = lc5_tok($seed, 'c', $k); $h .= '<span class="lc5-chip d-inline-flex align-items-center gap-1" draggable="true"><span>' . lc5_e($all[$k][2]) . '</span><select name="r[' . $tk . ']" class="form-select form-select-sm py-0" style="width:auto" aria-label="Group of ' . lc5_e($all[$k][2]) . '"><option value="">group?</option>' . $gopt . '</select></span>'; }
            return $h . '</div></div>';
        case 'numeric':
            foreach ($d['items'] as $qi => $q) { $h .= '<div class="mb-2"><label class="form-label mb-0" for="lc5n' . $qi . '">' . ($qi + 1) . '. ' . lc5_e($q['q']) . '</label><div class="input-group input-group-sm" style="max-width:260px"><input id="lc5n' . $qi . '" name="r[' . $qi . ']" class="form-control" inputmode="decimal" autocomplete="off">' . ($q['unit'] !== '' ? '<span class="input-group-text">' . lc5_e($q['unit']) . '</span>' : '') . '</div></div>'; }
            return $h;
        case 'hotspot':
            $h = '<div data-lc5="spot"><div class="d-flex flex-wrap gap-1 mb-1">';
            foreach (lc5_mix(array_keys($d['items']), $seed, 'h') as $n => $i) { $h .= '<button type="button" class="btn btn-sm btn-outline-primary py-0 lc5-target' . ($n ? '' : ' active') . '" data-i="' . $i . '">' . lc5_e($d['items'][$i]['label']) . ' <span class="lc5-done"></span></button><input type="hidden" name="r[' . $i . ']" value="">'; }
            $h .= '</div><div class="small text-muted mb-1">Choose a name, then click its place on the picture.</div><div class="lc5-pic position-relative d-inline-block" style="max-width:100%;cursor:crosshair"><img src="' . lc5_e($fileUrl) . '" alt="Picture of the activity" style="max-width:100%;display:block" draggable="false"></div>';
            return $h . '<noscript><div class="text-danger small">This activity needs JavaScript (click on the picture).</div></noscript></div>';
        case 'steps':
            $pos = (int) ($state['pos'] ?? 0); $picks = (array) ($state['picks'] ?? []);
            foreach ($picks as $si => $pk) { $s = $d['items'][$si] ?? null; if (!$s) { continue; } $o = $s['o'][$pk] ?? null; $h .= '<div class="border-start ps-2 mb-2 small"><div class="text-muted">' . lc5_e($s['q']) . '</div><b>' . lc5_e($o['t'] ?? '') . '</b>' . (!empty($o['fb']) ? '<div style="color:' . (!empty($o['ok']) ? '#0A7A4B' : '#B42318') . '">' . lc5_e($o['fb']) . '</div>' : '') . '</div>'; }
            if ($pos >= count($d['items'])) { return $h; }
            $s = $d['items'][$pos];
            $h .= '<fieldset><legend class="fs-6 fw-semibold mb-1">Step ' . ($pos + 1) . ' of ' . count($d['items']) . '</legend><div class="mb-1">' . nl2br(lc5_e($s['q'])) . '</div>';
            foreach (lc5_mix(array_keys($s['o']), $seed, 's' . $pos) as $oi) { $h .= '<label class="d-block"><input type="radio" name="r" value="' . lc5_tok($seed, 's' . $pos, $oi) . '" required> ' . lc5_e($s['o'][$oi]['t']) . '</label>'; }
            return $h . '</fieldset>';
    }
    return '';
}

/* ------------------------------------------------------------------ marking (server side) */

/**
 * Marks a response. Returns ['right' => n, 'total' => n, 'items' => [['label', 'ok', 'given', 'answer', 'why']]].
 * For steps, $response = the picks of the whole scenario.
 */
function lc5_grade(string $type, array $d, string $seed, $response): array
{
    $T = lc5_types(); if (isset($T[$type]['grade'])) { return ($T[$type]['grade'])($d, $seed, $response); }
    $r = is_array($response) ? $response : []; $items = [];
    switch ($type) {
        case 'quiz':
            foreach ($d['items'] as $qi => $q) {
                $picked = []; foreach ((array) ($r[$qi] ?? []) as $tk) { $i = lc5_untok($seed, 'q' . $qi, count($q['o']), $tk); if ($i !== null) { $picked[$i] = true; } }
                $want = []; foreach ($q['o'] as $oi => $o) { if ($o['ok']) { $want[$oi] = true; } }
                ksort($picked); ksort($want);
                $items[] = ['label' => $q['q'], 'ok' => $picked && array_keys($picked) === array_keys($want), 'given' => implode('; ', array_map(function ($i) use ($q) { return $q['o'][$i]['t']; }, array_keys($picked))) ?: '—',
                            'answer' => implode('; ', array_map(function ($i) use ($q) { return $q['o'][$i]['t']; }, array_keys($want))), 'why' => $q['why']];
            }
            break;
        case 'blanks':
            foreach ($d['items'] as $i => $acc) { $g = mb_substr(trim((string) ($r[$i] ?? '')), 0, 200); $ok = $g !== '' && (bool) array_filter($acc, function ($a) use ($g) { return lc5_same($g, $a); }); $items[] = ['label' => 'Blank ' . ($i + 1), 'ok' => $ok, 'given' => $g !== '' ? $g : '—', 'answer' => implode(' / ', $acc), 'why' => '']; }
            break;
        case 'matching':
            $rights = array_merge(array_column($d['items'], 1), $d['extra'] ?? []);
            foreach ($d['items'] as $li => $p) { $ri = lc5_untok($seed, 'm', count($rights), $r[$li] ?? ''); $items[] = ['label' => $p[0], 'ok' => $ri !== null && lc5_norm($rights[$ri]) === lc5_norm($p[1]), 'given' => $ri !== null ? $rights[$ri] : '—', 'answer' => $p[1], 'why' => '']; }
            break;
        case 'ordering':
            $n = count($d['items']); $pos = [];
            foreach ($d['items'] as $i => $x) { $pos[$i] = (int) ($r[lc5_tok($seed, 'o', $i)] ?? 0); }
            $counts = array_count_values($pos);
            foreach ($d['items'] as $i => $x) { $p = $pos[$i]; $items[] = ['label' => $x, 'ok' => $p === $i + 1 && ($counts[$p] ?? 0) === 1, 'given' => $p ? 'position ' . $p : '—', 'answer' => 'position ' . ($i + 1), 'why' => '']; }
            break;
        case 'categorize':
            $k = 0;
            foreach ($d['groups'] as $gi => $g) { foreach ($g['items'] as $x) { $v = $r[lc5_tok($seed, 'c', $k)] ?? ''; $gv = $v === '' ? null : (int) $v; $items[] = ['label' => $x, 'ok' => $gv === $gi, 'given' => $gv !== null && isset($d['groups'][$gv]) ? $d['groups'][$gv]['name'] : '—', 'answer' => $g['name'], 'why' => '']; $k++; } }
            break;
        case 'numeric':
            foreach ($d['items'] as $qi => $q) { $g = trim((string) ($r[$qi] ?? '')); $v = lc5_num($g); $tol = max((float) $q['tol'], 1e-9); $items[] = ['label' => $q['q'], 'ok' => $v !== null && abs($v - (float) $q['a']) <= $tol + 1e-9, 'given' => $g !== '' ? $g : '—', 'answer' => rtrim(rtrim(number_format((float) $q['a'], 6, '.', ''), '0'), '.') . ((float) $q['tol'] ? ' ± ' . $q['tol'] : '') . ($q['unit'] !== '' ? ' ' . $q['unit'] : ''), 'why' => '']; }
            break;
        case 'hotspot':
            foreach ($d['items'] as $i => $t) {
                $ok = false; $g = (string) ($r[$i] ?? '');
                if (preg_match('/^([\d.]+),([\d.]+)$/', $g, $m)) { [$x, $y] = [(float) $m[1], (float) $m[2]]; [$bx, $by, $bw, $bh] = $t['box']; $pad = 1.5; $ok = $x >= $bx - $pad && $x <= $bx + $bw + $pad && $y >= $by - $pad && $y <= $by + $bh + $pad; }
                $items[] = ['label' => $t['label'], 'ok' => $ok, 'given' => $g !== '' ? 'clicked' : 'not placed', 'answer' => 'the marked place', 'why' => ''];
            }
            break;
        case 'steps':
            foreach ($d['items'] as $si => $s) { $pk = $r[$si] ?? null; $o = $pk !== null ? ($s['o'][$pk] ?? null) : null; $right = array_values(array_filter($s['o'], function ($x) { return $x['ok']; })); $items[] = ['label' => $s['q'], 'ok' => (bool) ($o['ok'] ?? false), 'given' => $o['t'] ?? '—', 'answer' => implode('; ', array_column($right, 't')), 'why' => $o['fb'] ?? '']; }
            break;
    }
    $right = count(array_filter($items, function ($x) { return $x['ok']; }));
    return ['right' => $right, 'total' => count($items), 'items' => $items];
}

/** A step-by-step scenario: the learner's token for the current step → the choice index (or null). */
function lc5_step_pick(array $d, string $seed, int $pos, string $tok): ?int
{
    $s = $d['items'][$pos] ?? null; return $s ? lc5_untok($seed, 's' . $pos, count($s['o']), $tok) : null;
}

/** Score in marks from a grade. */
function lc5_score(array $g, float $marks): float { return $g['total'] ? round($marks * $g['right'] / $g['total'], 2) : 0.0; }

/** The result shown to a learner: per item right / wrong, the right answer only when allowed. */
function lc5_result_html(array $g, bool $showAnswers, bool $showItems = true): string
{
    $pct = $g['total'] ? (int) round(100 * $g['right'] / $g['total']) : 0;
    $h = '<div class="fw-semibold">' . $g['right'] . ' / ' . $g['total'] . ' right (' . $pct . '%)</div>';
    if (!$showItems) { return $h; }
    $h .= '<ul class="list-unstyled mb-0 mt-1">';
    foreach ($g['items'] as $it) {
        $h .= '<li class="mb-1"><span style="color:' . ($it['ok'] ? '#0A7A4B' : '#B42318') . '"><i class="bi bi-' . ($it['ok'] ? 'check-circle-fill' : 'x-circle-fill') . '" aria-hidden="true"></i> ' . ($it['ok'] ? 'Right' : 'Not right') . '</span> — ' . lc5_e(mb_strimwidth($it['label'], 0, 120, '…'))
            . ' <span class="text-muted">· your answer: ' . lc5_e($it['given']) . '</span>'
            . (!$it['ok'] && $showAnswers ? ' <span class="text-muted">· right answer: <b>' . lc5_e($it['answer']) . '</b></span>' : '')
            . ($it['why'] !== '' && ($it['ok'] || $showAnswers) ? '<div class="text-muted small">' . lc5_e($it['why']) . '</div>' : '') . '</li>';
    }
    $h .= '</ul>';
    if (!empty($g['preview'])) { $h .= '<details class="mt-1"><summary>The work as it was checked</summary>' . $g['preview'] . '</details>'; } // built on the server from the checked work (safe HTML)
    return $h;
}

/* ------------------------------------------------------------------ drag and drop, picture clicking, recording */

function lc5_assets(): string
{
    static $done = false; if ($done) { return ''; } $done = true;
    return <<<'HTML'
<style>
.lc5-chip{background:#F3F5FF;border:1px solid #D5DBFF;border-radius:8px;padding:4px 8px;margin-bottom:4px;cursor:grab}
.lc5-chip.lc5-drag{opacity:.5}.lc5-bucket{min-width:150px;min-height:70px;background:#FAFBFF}.lc5-bucket.lc5-over,.lc5-pool.lc5-over{outline:2px dashed #1E2FE0}
.lc5-pool{min-height:44px;padding:4px;border:1px dashed #C9CFEA;border-radius:8px}
.lc5-mark{position:absolute;transform:translate(-50%,-50%);background:#1E2FE0;color:#fff;border-radius:12px;font-size:11px;padding:1px 6px;white-space:nowrap;pointer-events:none}
.lc5-box{position:absolute;border:2px solid #E8590C;background:rgba(232,89,12,.12);font-size:11px;color:#8A3305}
</style>
<script>
(function () {
  function ready(f) { if (document.readyState !== 'loading') { f(); } else { document.addEventListener('DOMContentLoaded', f); } }
  ready(function () {
    // put in order: drag or arrows; the position selects are what is sent
    document.querySelectorAll('[data-lc5="order"]').forEach(function (ol) {
      function renumber() { ol.querySelectorAll('li').forEach(function (li, i) { li.querySelector('select').value = String(i + 1); }); }
      var drag = null;
      ol.addEventListener('dragstart', function (e) { drag = e.target.closest('li'); if (drag) { drag.classList.add('lc5-drag'); } });
      ol.addEventListener('dragend', function () { if (drag) { drag.classList.remove('lc5-drag'); } drag = null; renumber(); });
      ol.addEventListener('dragover', function (e) { e.preventDefault(); var t = e.target.closest('li'); if (!drag || !t || t === drag) { return; } var r = t.getBoundingClientRect(); ol.insertBefore(drag, e.clientY > r.top + r.height / 2 ? t.nextSibling : t); });
      ol.addEventListener('click', function (e) { var b = e.target.closest('[data-mv]'); if (!b) { return; } var li = b.closest('li'); if (b.dataset.mv === '-1' && li.previousElementSibling) { ol.insertBefore(li, li.previousElementSibling); } else if (b.dataset.mv === '1' && li.nextElementSibling) { ol.insertBefore(li.nextElementSibling, li); } renumber(); b.focus(); });
      ol.addEventListener('change', function (e) { if (e.target.tagName !== 'SELECT') { return; } var li = e.target.closest('li'), want = parseInt(e.target.value, 10) - 1, items = Array.prototype.slice.call(ol.children); items.splice(items.indexOf(li), 1); items.splice(want, 0, li); items.forEach(function (x) { ol.appendChild(x); }); renumber(); e.target.focus(); });
    });
    // sort into groups: drag chips into a group (the select of each chip is what is sent)
    document.querySelectorAll('[data-lc5="sort"]').forEach(function (box) {
      var drag = null, pool = box.querySelector('.lc5-pool');
      box.addEventListener('dragstart', function (e) { drag = e.target.closest('.lc5-chip'); if (drag) { drag.classList.add('lc5-drag'); } });
      box.addEventListener('dragend', function () { if (drag) { drag.classList.remove('lc5-drag'); } drag = null; box.querySelectorAll('.lc5-over').forEach(function (z) { z.classList.remove('lc5-over'); }); });
      box.querySelectorAll('.lc5-bucket, .lc5-pool').forEach(function (z) {
        z.addEventListener('dragover', function (e) { e.preventDefault(); z.classList.add('lc5-over'); });
        z.addEventListener('dragleave', function () { z.classList.remove('lc5-over'); });
        z.addEventListener('drop', function (e) { e.preventDefault(); z.classList.remove('lc5-over'); if (!drag) { return; } z.appendChild(drag); drag.querySelector('select').value = z.dataset.g !== undefined ? z.dataset.g : ''; });
      });
      box.addEventListener('change', function (e) { if (e.target.tagName !== 'SELECT') { return; } var chip = e.target.closest('.lc5-chip'), v = e.target.value; var z = v === '' ? pool : box.querySelector('.lc5-bucket[data-g="' + v + '"]'); if (z) { z.appendChild(chip); e.target.focus(); } });
    });
    // find on the picture
    document.querySelectorAll('[data-lc5="spot"]').forEach(function (box) {
      var pic = box.querySelector('.lc5-pic'), cur = box.querySelector('.lc5-target.active');
      box.addEventListener('click', function (e) { var b = e.target.closest('.lc5-target'); if (!b) { return; } box.querySelectorAll('.lc5-target').forEach(function (x) { x.classList.remove('active'); }); b.classList.add('active'); cur = b; });
      pic.addEventListener('click', function (e) {
        if (!cur) { return; } var r = pic.getBoundingClientRect(), x = (100 * (e.clientX - r.left) / r.width).toFixed(1), y = (100 * (e.clientY - r.top) / r.height).toFixed(1), i = cur.dataset.i;
        box.querySelector('input[name="r[' + i + ']"]').value = x + ',' + y;
        var m = pic.querySelector('.lc5-mark[data-i="' + i + '"]'); if (!m) { m = document.createElement('span'); m.className = 'lc5-mark'; m.dataset.i = i; pic.appendChild(m); }
        m.textContent = cur.textContent.trim(); m.style.left = x + '%'; m.style.top = y + '%'; cur.querySelector('.lc5-done').textContent = '✓';
        var next = cur.nextElementSibling; while (next && !next.classList.contains('lc5-target')) { next = next.nextElementSibling; }
        if (next && !next.querySelector('.lc5-done').textContent) { next.click(); }
      });
    });
    // record audio / video straight into the file field of an assignment
    document.querySelectorAll('[data-lc5-rec]').forEach(function (b) {
      if (!window.MediaRecorder || !navigator.mediaDevices) { b.style.display = 'none'; return; }
      var rec = null, chunks = [], kind = b.dataset.lc5Rec, input = document.getElementById(b.dataset.target), out = document.getElementById(b.dataset.out);
      b.addEventListener('click', function () {
        if (rec) { rec.stop(); return; }
        navigator.mediaDevices.getUserMedia(kind === 'video' ? { audio: true, video: true } : { audio: true }).then(function (st) {
          chunks = []; rec = new MediaRecorder(st); rec.ondataavailable = function (e) { chunks.push(e.data); };
          rec.onstop = function () { st.getTracks().forEach(function (t) { t.stop(); }); var type = rec.mimeType.split(';')[0] || (kind === 'video' ? 'video/webm' : 'audio/webm'); var f = new File(chunks, 'recording.' + (type.indexOf('mp4') > -1 ? (kind === 'video' ? 'mp4' : 'm4a') : 'webm'), { type: type });
            try { var dt = new DataTransfer(); dt.items.add(f); input.files = dt.files; } catch (x) { }
            out.innerHTML = ''; var el = document.createElement(kind === 'video' ? 'video' : 'audio'); el.controls = true; el.src = URL.createObjectURL(f); el.style.maxWidth = '100%'; out.appendChild(el); rec = null; b.textContent = b.dataset.label; };
          rec.start(); b.textContent = 'Stop recording';
        }).catch(function () { out.textContent = 'The microphone / camera could not be used. Attach a file instead.'; });
      });
    });
  });
})();
</script>
HTML;
}

/** The builder's picture helper: draw boxes on the uploaded picture and fill the text box (staff page). */
function lc5_builder_assets(): string
{
    static $done = false; if ($done) { return ''; } $done = true;
    return <<<'HTML'
<script>
(function () {
  function ready(f) { if (document.readyState !== 'loading') { f(); } else { document.addEventListener('DOMContentLoaded', f); } }
  ready(function () {
    document.querySelectorAll('[data-lc5-type]').forEach(function (sel) {
      var form = sel.closest('form'); function show() { form.querySelectorAll('[data-lc5-for]').forEach(function (d) { var on = d.dataset.lc5For.split(' ').indexOf(sel.value) > -1; d.style.display = on ? '' : 'none'; }); var h = form.querySelector('[data-lc5-help]'); if (h) { var o = sel.options[sel.selectedIndex]; h.textContent = o.dataset.help || ''; } }
      sel.addEventListener('change', show); show();
    });
    document.querySelectorAll('[data-lc5-draw]').forEach(function (pic) {
      var ta = document.getElementById(pic.dataset.lc5Draw), start = null, box = null;
      function pct(e) { var r = pic.getBoundingClientRect(); return [Math.max(0, Math.min(100, 100 * (e.clientX - r.left) / r.width)), Math.max(0, Math.min(100, 100 * (e.clientY - r.top) / r.height))]; }
      function draw() { pic.querySelectorAll('.lc5-box').forEach(function (b) { b.remove(); }); ta.value.split('\n').forEach(function (l) { var m = l.match(/^(.+?)\s*@\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)$/); if (!m) { return; } var b = document.createElement('div'); b.className = 'lc5-box'; b.style.left = m[2] + '%'; b.style.top = m[3] + '%'; b.style.width = m[4] + '%'; b.style.height = m[5] + '%'; b.textContent = m[1]; pic.appendChild(b); }); }
      pic.addEventListener('mousedown', function (e) { e.preventDefault(); start = pct(e); box = document.createElement('div'); box.className = 'lc5-box'; pic.appendChild(box); });
      pic.addEventListener('mousemove', function (e) { if (!start) { return; } var p = pct(e); box.style.left = Math.min(p[0], start[0]) + '%'; box.style.top = Math.min(p[1], start[1]) + '%'; box.style.width = Math.abs(p[0] - start[0]) + '%'; box.style.height = Math.abs(p[1] - start[1]) + '%'; });
      document.addEventListener('mouseup', function (e) { if (!start) { return; } var p = pct(e), x = Math.min(p[0], start[0]), y = Math.min(p[1], start[1]), w = Math.abs(p[0] - start[0]), h = Math.abs(p[1] - start[1]); start = null; if (w < 1 || h < 1) { draw(); return; } var name = prompt('Name of this place'); if (name) { ta.value = (ta.value.trim() ? ta.value.trim() + '\n' : '') + name.replace(/@/g, '') + ' @ ' + x.toFixed(1) + ', ' + y.toFixed(1) + ', ' + w.toFixed(1) + ', ' + h.toFixed(1); } draw(); });
      ta.addEventListener('input', draw); draw();
    });
  });
})();
</script>
HTML;
}