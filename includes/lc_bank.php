<?php
/**
 * NEW FILE: includes/lc_bank.php — QUESTION BANK and ASSESSMENT BUILDER (spec 24 §4.1–4.2, batch 69).
 *
 * Questions: any activity type of the engine (choice, true/false, blanks, short answer, maths, matching, ordering,
 * drag and drop, picture, scenario, essay, Word, Excel, code, file / audio / video / oral responses) with subject,
 * topic, difficulty, marks, negative marking, partial marking, feedback, time allowed, attachment (image, audio,
 * video) and "a teacher confirms". Draft → approved (by a reviewer, not the author unless Administrator) → retired;
 * each approval stores a version: papers always use the last APPROVED version, so editing never changes a paper.
 *
 * Assessments: sections (with an introduction — a case study or scenario), fixed questions or random draws from the
 * bank (by subject, topic, difficulty, type), mandatory / optional ("answer any N") / conditional questions, marks,
 * duration, pass mark, attempts, shuffling, opening and closing dates. Taking them (timer, saving, submission)
 * comes with the examination engine (batch 70); here a paper is built, checked and previewed.
 */
require_once __DIR__ . '/lc_engine.php';

const LC6_KINDS = ['practice' => 'Practice', 'quiz' => 'Quiz', 'test' => 'Test', 'exam' => 'Examination'];
const LC6_STATUS = ['draft' => 'Draft', 'approved' => 'Approved', 'retired' => 'Retired'];

function lc6_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    lc5_ensure($conn);
    $r = null; try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM lc_settings WHERE name = 'bank_schema'")); } catch (Throwable $e) { }
    if ($r && $r[0] === '1') { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('lc6_ensure: ' . $e->getMessage()); } };
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $q("CREATE TABLE IF NOT EXISTS lc_questions (id INT(11) NOT NULL AUTO_INCREMENT, subject_id INT(11) NULL, course_id INT(11) NULL, topic VARCHAR(150) NULL, difficulty VARCHAR(20) NULL, type VARCHAR(20) NOT NULL,
        title VARCHAR(200) NOT NULL, prompt MEDIUMTEXT NULL, definition MEDIUMTEXT NULL, marks DECIMAL(7,2) NOT NULL DEFAULT 1, negative DECIMAL(7,2) NOT NULL DEFAULT 0, partial TINYINT(1) NOT NULL DEFAULT 1,
        force_review TINYINT(1) NOT NULL DEFAULT 0, feedback TEXT NULL, time_seconds INT(11) NULL, media_ref VARCHAR(40) NULL, media_kind VARCHAR(10) NULL, tags VARCHAR(255) NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
        version INT(11) NOT NULL DEFAULT 0, author_id INT(11) NULL, reviewed_by INT(11) NULL, reviewed_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY s (subject_id, status), KEY c (course_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_question_versions (id INT(11) NOT NULL AUTO_INCREMENT, question_id INT(11) NOT NULL, version INT(11) NOT NULL, snapshot MEDIUMTEXT NOT NULL, approved_by INT(11) NULL, at DATETIME NOT NULL, PRIMARY KEY (id), KEY q (question_id, version)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_papers (id INT(11) NOT NULL AUTO_INCREMENT, course_id INT(11) NULL, module_id INT(11) NULL, title VARCHAR(200) NOT NULL, instructions MEDIUMTEXT NULL, kind VARCHAR(10) NOT NULL DEFAULT 'quiz',
        duration_minutes INT(11) NULL, pass_pct INT(11) NOT NULL DEFAULT 50, attempts INT(11) NOT NULL DEFAULT 1, shuffle TINYINT(1) NOT NULL DEFAULT 0, show_results VARCHAR(10) NOT NULL DEFAULT 'after', opens_at DATETIME NULL, closes_at DATETIME NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'draft', author_id INT(11) NULL, approved_by INT(11) NULL, approved_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY c (course_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_paper_sections (id INT(11) NOT NULL AUTO_INCREMENT, assessment_id INT(11) NOT NULL, title VARCHAR(200) NOT NULL, intro MEDIUMTEXT NULL, choose INT(11) NULL, time_minutes INT(11) NULL, sort INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (id), KEY a (assessment_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_paper_items (id INT(11) NOT NULL AUTO_INCREMENT, section_id INT(11) NOT NULL, kind VARCHAR(6) NOT NULL DEFAULT 'fixed', question_id INT(11) NULL, draw_n INT(11) NULL, draw_subject INT(11) NULL,
        draw_topic VARCHAR(150) NULL, draw_difficulty VARCHAR(20) NULL, draw_type VARCHAR(20) NULL, required TINYINT(1) NOT NULL DEFAULT 1, cond_item_id INT(11) NULL, cond_on VARCHAR(10) NULL, marks DECIMAL(7,2) NULL, sort INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (id), KEY s (section_id)) $T");
    $q("DELETE FROM lc_settings WHERE name = 'bank_schema'");
    $q("INSERT INTO lc_settings (name, value) VALUES ('bank_schema', '1')");
}

/* ------------------------------------------------------------------ questions */

/** The last approved version of a question (what papers use), or null. */
function lc6_approved(mysqli $conn, int $qid): ?array
{
    static $c = [];
    if (array_key_exists($qid, $c)) { return $c[$qid]; }
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT snapshot FROM lc_question_versions WHERE question_id = $qid ORDER BY version DESC LIMIT 1"));
    $q = mysqli_fetch_row(mysqli_query($conn, "SELECT status FROM lc_questions WHERE id = $qid"));
    return $c[$qid] = $r && $q && $q[0] !== 'retired' ? (json_decode($r[0], true) ?: null) : null;
}

function lc6_snapshot(array $q): array
{
    return ['id' => (int) $q['id'], 'version' => (int) $q['version'], 'type' => $q['type'], 'title' => $q['title'], 'prompt' => $q['prompt'], 'definition' => json_decode((string) $q['definition'], true) ?: [],
            'marks' => (float) $q['marks'], 'negative' => (float) $q['negative'], 'partial' => (int) $q['partial'], 'force_review' => (int) $q['force_review'], 'feedback' => $q['feedback'], 'time_seconds' => $q['time_seconds'] !== null ? (int) $q['time_seconds'] : null,
            'media_ref' => $q['media_ref'], 'media_kind' => $q['media_kind'], 'difficulty' => $q['difficulty'], 'topic' => $q['topic'], 'subject_id' => $q['subject_id']];
}

/** Approves a question: stores a new version (the reviewer must not be the author, unless Administrator). */
function lc6_approve(mysqli $conn, int $qid, int $by, bool $isAdmin): void
{
    $q = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_questions WHERE id = $qid"));
    if (!$q || $q['status'] !== 'draft') { throw new RuntimeException('Only a draft question can be approved.'); }
    if ((int) $q['author_id'] === $by && !$isAdmin) { throw new RuntimeException('Another reviewer must approve your own question.'); }
    $ver = (int) $q['version'] + 1; $q['version'] = $ver; $snap = json_encode(lc6_snapshot($q), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $now = lc2_now();
    $s = mysqli_prepare($conn, 'INSERT INTO lc_question_versions (question_id, version, snapshot, approved_by, at) VALUES (?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'iisis', $qid, $ver, $snap, $by, $now); mysqli_stmt_execute($s);
    $s = mysqli_prepare($conn, "UPDATE lc_questions SET status = 'approved', version = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?"); mysqli_stmt_bind_param($s, 'iisi', $ver, $by, $now, $qid); mysqli_stmt_execute($s);
    try { lc_audit($conn, 'question_approved', 'lc_question', $qid, ['version' => $ver, 'self' => (int) $q['author_id'] === $by]); } catch (Throwable $e) { }
}

/**
 * Score of one answered question with its rules: partial marks (or all-or-nothing), negative marks for a wrong
 * answer that was given, and "a teacher confirms" (then the suggested score waits).
 * Returns ['score' => float|null, 'suggested' => float, 'max' => float, 'review' => bool, 'grade' => array].
 */
function lc6_qscore(array $q, array $g, ?float $marks = null): array
{
    $max = $marks ?? (float) $q['marks']; $ratio = $g['total'] ? $g['right'] / $g['total'] : 0.0;
    $s = $q['partial'] ? round($max * $ratio, 2) : ($ratio >= 0.9999 ? $max : 0.0);
    $attempted = $g['attempted'] ?? true;
    if ($s <= 0 && $attempted && (float) $q['negative'] > 0 && empty($g['review'])) { $s = -(float) $q['negative']; }
    $review = !empty($g['review']) || !empty($q['force_review']);
    return ['score' => $review ? null : $s, 'suggested' => $s, 'max' => $max, 'review' => $review, 'grade' => $g];
}

/* ------------------------------------------------------------------ papers */

/**
 * The paper of an assessment for one candidate: sections with their questions (fixed ones, and random draws from
 * approved questions in a stable order for this candidate). Questions already in the paper are never drawn twice.
 */
function lc6_paper(mysqli $conn, int $aid, string $seed): array
{
    $A = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_papers WHERE id = $aid")); if (!$A) { return []; }
    $secs = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_paper_sections WHERE assessment_id = $aid ORDER BY sort, id"), MYSQLI_ASSOC);
    $used = []; $out = ['assessment' => $A, 'sections' => [], 'max' => 0.0, 'problems' => []];
    $all = []; foreach ($secs as $s) { $all[(int) $s['id']] = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_paper_items WHERE section_id = ' . (int) $s['id'] . ' ORDER BY sort, id'), MYSQLI_ASSOC); foreach ($all[(int) $s['id']] as $it) { if ($it['kind'] === 'fixed' && $it['question_id']) { $used[(int) $it['question_id']] = true; } } }
    foreach ($secs as $s) {
        $sec = ['id' => (int) $s['id'], 'title' => $s['title'], 'intro' => $s['intro'], 'choose' => $s['choose'] !== null ? (int) $s['choose'] : null, 'time_minutes' => $s['time_minutes'] !== null ? (int) $s['time_minutes'] : null, 'items' => []];
        foreach ($all[(int) $s['id']] as $it) {
            $base = ['item_id' => (int) $it['id'], 'required' => (int) $it['required'], 'cond_item_id' => $it['cond_item_id'] !== null ? (int) $it['cond_item_id'] : null, 'cond_on' => $it['cond_on']];
            if ($it['kind'] === 'fixed') {
                $q = $it['question_id'] ? lc6_approved($conn, (int) $it['question_id']) : null;
                if (!$q) { $out['problems'][] = 'Section “' . $s['title'] . '”: question #' . (int) $it['question_id'] . ' has no approved version (or is retired).'; continue; }
                $sec['items'][] = $base + ['key' => 'i' . $it['id'], 'q' => $q, 'marks' => $it['marks'] !== null ? (float) $it['marks'] : (float) $q['marks']];
                continue;
            }
            $w = ["q.status = 'approved'"];
            if ($it['draw_subject']) { $sub = lc2_category_descendants(lc2_categories($conn), (int) $it['draw_subject']); $w[] = 'q.subject_id IN (' . implode(',', array_map('intval', $sub)) . ')'; }
            if ($it['draw_topic'] !== null && $it['draw_topic'] !== '') { $w[] = "q.topic = '" . mysqli_real_escape_string($conn, $it['draw_topic']) . "'"; }
            if ($it['draw_difficulty']) { $w[] = "q.difficulty = '" . mysqli_real_escape_string($conn, $it['draw_difficulty']) . "'"; }
            if ($it['draw_type']) { $w[] = "q.type = '" . mysqli_real_escape_string($conn, $it['draw_type']) . "'"; }
            $ids = array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT q.id FROM lc_questions q WHERE ' . implode(' AND ', $w)), MYSQLI_ASSOC), 'id'));
            $ids = array_values(array_filter($ids, function ($x) use ($used) { return !isset($used[$x]); }));
            $ids = lc5_mix($ids, $seed, 'draw' . $it['id']);
            $n = max(1, (int) $it['draw_n']);
            if (count($ids) < $n) { $out['problems'][] = 'Section “' . $s['title'] . '”: the draw needs ' . $n . ' approved question(s) but only ' . count($ids) . ' match.'; }
            foreach (array_slice($ids, 0, $n) as $k => $qid) { $q = lc6_approved($conn, $qid); if (!$q) { continue; } $used[$qid] = true; $sec['items'][] = $base + ['key' => 'i' . $it['id'] . 'd' . $k, 'q' => $q, 'marks' => $it['marks'] !== null ? (float) $it['marks'] : (float) $q['marks'], 'cond_item_id' => null]; }
        }
        if ((int) $A['shuffle']) { $keys = array_keys($sec['items']); $keys = lc5_mix($keys, $seed, 'sec' . $s['id']); $sec['items'] = array_map(function ($k) use ($sec) { return $sec['items'][$k]; }, $keys); }
        $marks = array_column($sec['items'], 'marks'); rsort($marks);
        $sec['max'] = array_sum($sec['choose'] ? array_slice($marks, 0, $sec['choose']) : $marks);
        $out['max'] += $sec['max']; $out['sections'][] = $sec;
    }
    return $out;
}

/** One question's HTML in a paper: its fields are named q[<key>][…] so many questions share one form. */
function lc6_question_html(array $it, string $seed, string $mediaUrl, string $fileUrl = ''): string
{
    $q = $it['q']; $k = $it['key'];
    $h = lc5_form($q['type'], $q['definition'], $seed . $k, [], $fileUrl);
    $h = preg_replace('/name="r(\[|")/', 'name="q[' . $k . ']$1', $h);
    $h = str_replace('name="q[' . $k . ']"', 'name="q[' . $k . '][0]"', $h); // a step-by-step scenario sends one value
    $media = '';
    if ($q['media_ref'] && $q['type'] !== 'hotspot') {
        $u = lc5_e($mediaUrl . (strpos($mediaUrl, '?') === false ? '?' : '&') . 'qmedia=' . (int) $q['id'] . '&v=' . (int) $q['version']);
        $media = $q['media_kind'] === 'audio' ? '<audio controls preload="none" src="' . $u . '" class="mb-1"></audio>' : ($q['media_kind'] === 'video' ? '<video controls preload="none" src="' . $u . '" style="max-width:100%;max-height:320px" class="mb-1"></video>' : '<img src="' . $u . '" alt="Picture of the question" style="max-width:100%;max-height:360px" class="d-block mb-1">');
    }
    return '<div class="lc6-q border rounded p-2 mb-2" data-item="' . (int) $it['item_id'] . '"' . ($it['cond_item_id'] ? ' data-cond="' . (int) $it['cond_item_id'] . '" data-cond-on="' . lc5_e($it['cond_on']) . '"' : '') . '>'
        . '<div class="d-flex justify-content-between gap-2 small mb-1"><b>' . lc5_e($q['title']) . '</b><span class="text-muted text-nowrap">' . rtrim(rtrim(number_format($it['marks'], 2), '0'), '.') . ' mark(s)' . ($q['negative'] > 0 ? ' · −' . rtrim(rtrim(number_format($q['negative'], 2), '0'), '.') . ' if wrong' : '') . (!$it['required'] ? ' · optional' : '') . ($q['time_seconds'] ? ' · ' . ($q['time_seconds'] >= 60 ? round($q['time_seconds'] / 60, 1) . ' min' : $q['time_seconds'] . ' s') : '') . '</span></div>'
        . ($it['cond_item_id'] ? '<div class="small text-muted mb-1"><i class="bi bi-signpost"></i> Shown only when the earlier question is ' . ['answered' => 'answered', 'right' => 'answered right', 'wrong' => 'answered wrong'][$it['cond_on']] . '.</div>' : '')
        . $media . '<div class="small mb-1">' . rc_render((string) $q['prompt']) . '</div>' . $h . '</div>';
}

/**
 * Marks a whole paper (all automatic parts; parts a teacher confirms are left pending with a suggestion).
 * Conditional questions count only when their condition is met; "answer any N" keeps the best N.
 */
function lc6_grade_paper(array $paper, array $resp, string $seed): array
{
    $res = []; $byItem = []; $total = 0.0; $pending = 0; $max = 0.0;
    foreach ($paper['sections'] as $sec) {
        $scores = [];
        foreach ($sec['items'] as $it) {
            $q = $it['q']; $r = $resp[$it['key']] ?? [];
            $cond = true;
            if ($it['cond_item_id']) { $prev = $byItem[$it['cond_item_id']] ?? null; $cond = $prev && ($it['cond_on'] === 'answered' ? $prev['attempted'] : ($it['cond_on'] === 'right' ? $prev['right'] : !$prev['right'] && $prev['attempted'])); }
            if (!$cond) { $res[$it['key']] = ['skipped' => true]; continue; }
            $g = lc5_grade($q['type'], $q['definition'], $seed . $it['key'], $r);
            $sc = lc6_qscore($q, $g, $it['marks']);
            $byItem[$it['item_id']] = ['attempted' => $g['attempted'] ?? true, 'right' => $g['total'] && $g['right'] >= $g['total']];
            $res[$it['key']] = $sc; $scores[] = ['s' => $sc['score'] ?? $sc['suggested'], 'max' => $it['marks'], 'review' => $sc['review']];
            if ($sc['review']) { $pending++; }
        }
        if ($sec['choose']) { usort($scores, function ($a, $b) { return $b['s'] <=> $a['s']; }); $scores = array_slice($scores, 0, $sec['choose']); }
        foreach ($scores as $x) { $total += $x['s']; } $max += $sec['max'];
    }
    return ['items' => $res, 'score' => round($total, 2), 'max' => round($max, 2), 'pending' => $pending];
}