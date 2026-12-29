<?php
/**
 * NEW FILE: includes/lc_exam.php — EXAMINATION ENGINE (spec 24 §4.4, batch 70).
 *
 *  - Who: a learner (an adult account holder or a child profile) whose access covers the paper's course or unit, or
 *    who bought the examination itself; the paper must be PUBLISHED and open (self-paced, or scheduled between its
 *    opening and closing dates); attempts are limited.
 *  - Starting freezes the paper for this candidate (random draws, mixed questions and mixed answer options are
 *    decided once, by a per-attempt seed) and fixes the deadline = start + duration (never after the closing date).
 *  - THE SERVER'S CLOCK DECIDES. Every answer is saved on the server (on each move and automatically every few
 *    seconds). Answers arriving after the deadline (+ a few seconds of grace) are not accepted; at the deadline the
 *    attempt is submitted by itself — by the browser, and by the server at the next request or check.
 *    A question with its own time limit locks when its time is over and the candidate moves on.
 *  - Marking: automatic parts at once; parts a teacher confirms (essays, files, recordings, working, …) wait with a
 *    suggested mark. Results are shown according to the paper (at once / after marking / only the final score).
 */
require_once __DIR__ . '/lc_bank.php';
require_once __DIR__ . '/lc_people.php';

const LC7_GRACE = 10;           // seconds accepted after a deadline (network delay)
const LC7_Q_GRACE = 5;          // seconds after a question's own time limit

function lc7_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    lc6_ensure($conn); lc4_ensure($conn);
    $r = null; try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM lc_settings WHERE name = 'exam_schema'")); } catch (Throwable $e) { }
    if ($r && $r[0] === '1') { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('lc7_ensure: ' . $e->getMessage()); } };
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $q("CREATE TABLE IF NOT EXISTS lc_exam_attempts (id INT(11) NOT NULL AUTO_INCREMENT, paper_id INT(11) NOT NULL, customer_id INT(11) NOT NULL, learner_id INT(11) NOT NULL DEFAULT 0, status VARCHAR(12) NOT NULL DEFAULT 'in_progress',
        seed VARCHAR(64) NOT NULL, paper_json MEDIUMTEXT NOT NULL, started_at DATETIME NOT NULL, deadline_at DATETIME NULL, submitted_at DATETIME NULL, submit_reason VARCHAR(12) NULL, current_key VARCHAR(20) NULL,
        score DECIMAL(9,2) NULL, max_score DECIMAL(9,2) NULL, pct DECIMAL(5,1) NULL, passed TINYINT(1) NULL, pending INT(11) NOT NULL DEFAULT 0, focus_lost INT(11) NOT NULL DEFAULT 0, marked_at DATETIME NULL, released TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY (id), KEY p (paper_id, status), KEY c (customer_id, learner_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_exam_answers (attempt_id INT(11) NOT NULL, item_key VARCHAR(20) NOT NULL, response MEDIUMTEXT NULL, opened_at DATETIME NULL, saved_at DATETIME NULL, locked TINYINT(1) NOT NULL DEFAULT 0,
        flagged TINYINT(1) NOT NULL DEFAULT 0, score DECIMAL(7,2) NULL, suggested DECIMAL(7,2) NULL, max_score DECIMAL(7,2) NULL, review TINYINT(1) NOT NULL DEFAULT 0, skipped TINYINT(1) NOT NULL DEFAULT 0, grade_json MEDIUMTEXT NULL,
        feedback TEXT NULL, marked_by INT(11) NULL, marked_at DATETIME NULL, PRIMARY KEY (attempt_id, item_key)) $T");
    $has = function (string $t, string $c) use ($conn): bool { try { return (bool) mysqli_fetch_row(mysqli_query($conn, "SHOW COLUMNS FROM $t LIKE '$c'")); } catch (Throwable $e) { return false; } };
    if (!$has('lc_papers', 'published_at')) { $q('ALTER TABLE lc_papers ADD COLUMN published_at DATETIME NULL'); }
    $q("DELETE FROM lc_settings WHERE name = 'exam_schema'");
    $q("INSERT INTO lc_settings (name, value) VALUES ('exam_schema', '1')");
}

/** Items of a frozen paper in order: key → [section, item]. */
function lc7_items(array $paper): array { $o = []; foreach ($paper['sections'] as $si => $s) { foreach ($s['items'] as $it) { $o[$it['key']] = ['si' => $si, 'it' => $it]; } } return $o; }

/** May this learner see / take this paper? Returns '' when yes, or the reason in words. */
function lc7_can(mysqli $conn, int $cid, int $lid, array $P): string
{
    if ($P['status'] !== 'published') { return 'This examination is not available.'; }
    $now = lc2_now();
    if ($P['opens_at'] && $now < $P['opens_at']) { return 'It opens on ' . date('d M Y \a\t H:i', strtotime($P['opens_at'])) . '.'; }
    if ($P['closes_at'] && $now > $P['closes_at']) { return 'It closed on ' . date('d M Y \a\t H:i', strtotime($P['closes_at'])) . '.'; }
    $ok = false;
    foreach (lc3_active($conn, $cid, $lid) as $e) {
        if ($e['kind'] === 'exam' && (int) $e['ref_id'] === (int) $P['id']) { $ok = true; }
        elseif ($P['course_id'] && lc3_covers_course($conn, $e, (int) $P['course_id'])) { $ok = true; }
        elseif ($P['module_id'] && $e['kind'] === 'unit' && (int) $e['ref_id'] === (int) $P['module_id']) { $ok = true; }
    }
    return $ok ? '' : 'Your access does not include this examination.';
}

/** Papers a learner can see in the portal (published; access checked per paper). */
function lc7_papers_for(mysqli $conn, int $cid, int $lid): array
{
    $o = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT p.*, c.title ctitle FROM lc_papers p LEFT JOIN lc_courses c ON c.id = p.course_id WHERE p.status = 'published' ORDER BY COALESCE(p.closes_at, '9999-12-31'), p.title"), MYSQLI_ASSOC) as $P) {
        $why = lc7_can($conn, $cid, $lid, $P);
        if ($why === '' || strpos($why, 'opens') === 0 || strpos($why, 'closed') === 0 || lc7_attempts($conn, (int) $P['id'], $cid, $lid)) { $P['why'] = $why; $o[] = $P; }
    }
    return $o;
}

function lc7_attempts(mysqli $conn, int $pid, int $cid, int $lid): array
{
    return mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_exam_attempts WHERE paper_id = $pid AND customer_id = $cid AND learner_id = $lid AND status <> 'void' ORDER BY id DESC"), MYSQLI_ASSOC);
}

/** Starts (or resumes) an attempt. */
function lc7_start(mysqli $conn, int $cid, int $lid, int $pid): int
{
    $P = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_papers WHERE id = $pid")); if (!$P) { throw new RuntimeException('Not found.'); }
    $why = lc7_can($conn, $cid, $lid, $P); if ($why !== '') { throw new RuntimeException($why); }
    foreach (lc7_attempts($conn, $pid, $cid, $lid) as $a) { if ($a['status'] === 'in_progress') { lc7_expire($conn, $a); if (mysqli_fetch_row(mysqli_query($conn, 'SELECT 1 FROM lc_exam_attempts WHERE id = ' . (int) $a['id'] . " AND status = 'in_progress'"))) { return (int) $a['id']; } } }
    $used = count(lc7_attempts($conn, $pid, $cid, $lid));
    if ((int) $P['attempts'] && $used >= (int) $P['attempts']) { throw new RuntimeException('You have used all ' . (int) $P['attempts'] . ' attempt(s).'); }
    $seed = bin2hex(random_bytes(16));
    $paper = lc6_paper($conn, $pid, $seed);
    if ($paper['problems'] || !lc7_items($paper)) { throw new RuntimeException('This examination cannot start now. Please tell RISE MOTIVE.'); }
    unset($paper['assessment']['instructions']);
    $now = lc2_now(); $dl = null;
    if ($P['duration_minutes']) { $dl = date('Y-m-d H:i:s', time() + 60 * (int) $P['duration_minutes']); }
    if ($P['closes_at'] && (!$dl || $dl > $P['closes_at'])) { $dl = $P['closes_at']; }
    $js = json_encode($paper, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $first = array_key_first(lc7_items($paper)); $mx = (float) $paper['max'];
    $s = mysqli_prepare($conn, "INSERT INTO lc_exam_attempts (paper_id, customer_id, learner_id, status, seed, paper_json, started_at, deadline_at, current_key, max_score) VALUES (?, ?, ?, 'in_progress', ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($s, 'iiisssssd', $pid, $cid, $lid, $seed, $js, $now, $dl, $first, $mx); mysqli_stmt_execute($s);
    $aid = (int) mysqli_insert_id($conn);
    try { lc_audit($conn, 'exam_started', 'lc_exam_attempt', $aid, ['paper' => $pid, 'learner' => $lid, 'deadline' => $dl], $cid); } catch (Throwable $e) { }
    return $aid;
}

/** Seconds left (null = no limit). */
function lc7_left(array $a): ?int { return $a['deadline_at'] ? strtotime($a['deadline_at']) - time() : null; }

/** Submits an attempt whose time is over (server side; the browser does it too). */
function lc7_expire(mysqli $conn, array $a): bool
{
    if ($a['status'] !== 'in_progress' || $a['deadline_at'] === null || lc7_left($a) > -LC7_GRACE) { return false; }
    lc7_finish($conn, (int) $a['id'], 'time'); return true;
}

/** Answers of an attempt: key → row. */
function lc7_answers(mysqli $conn, int $aid): array { $o = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_exam_answers WHERE attempt_id = $aid"), MYSQLI_ASSOC) as $r) { $o[$r['item_key']] = $r; } return $o; }

/** Opens a question (records when, for its own time limit). Returns the answer row. */
function lc7_open(mysqli $conn, int $aid, string $key): array
{
    $k = mysqli_real_escape_string($conn, $key); $now = lc2_now();
    if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_exam_answers WHERE attempt_id = $aid AND item_key = '$k'"))) { mysqli_query($conn, "INSERT INTO lc_exam_answers (attempt_id, item_key, opened_at) VALUES ($aid, '$k', '$now')"); }
    elseif (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_exam_answers WHERE attempt_id = $aid AND item_key = '$k' AND opened_at IS NOT NULL"))) { mysqli_query($conn, "UPDATE lc_exam_answers SET opened_at = '$now' WHERE attempt_id = $aid AND item_key = '$k'"); }
    mysqli_query($conn, "UPDATE lc_exam_attempts SET current_key = '$k' WHERE id = $aid");
    return mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_exam_answers WHERE attempt_id = $aid AND item_key = '$k'"));
}

/** Seconds left on a question with its own time limit (null = none). */
function lc7_q_left(array $it, ?array $ans): ?int { $t = $it['q']['time_seconds'] ?? null; if (!$t || !$ans || !$ans['opened_at']) { return $t ?: null; } return strtotime($ans['opened_at']) + (int) $t - time(); }

/** Saves one answer when the attempt and the question are still open. Returns '' or the reason it was not saved. */
function lc7_save(mysqli $conn, array $a, string $key, $response, bool $flag = false): string
{
    if ($a['status'] !== 'in_progress') { return 'The examination is already submitted.'; }
    if ($a['deadline_at'] !== null && lc7_left($a) < -LC7_GRACE) { return 'The time is over: this answer arrived too late.'; }
    $paper = json_decode($a['paper_json'], true); $items = lc7_items($paper); if (!isset($items[$key])) { return 'Unknown question.'; }
    $ans = lc7_open($conn, (int) $a['id'], $key);
    if ((int) $ans['locked']) { return 'This question is closed (its time is over).'; }
    $ql = lc7_q_left($items[$key]['it'], $ans);
    if ($ql !== null && $ql < -LC7_Q_GRACE) { mysqli_query($conn, 'UPDATE lc_exam_answers SET locked = 1 WHERE attempt_id = ' . (int) $a['id'] . " AND item_key = '" . mysqli_real_escape_string($conn, $key) . "'"); return 'The time for this question is over: the answer was not saved.'; }
    $js = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); if (strlen($js) > 1500000) { return 'The answer is too large.'; }
    $now = lc2_now(); $aid = (int) $a['id']; $fl = $flag ? 1 : 0;
    $s = mysqli_prepare($conn, 'UPDATE lc_exam_answers SET response = ?, saved_at = ?, flagged = ? WHERE attempt_id = ? AND item_key = ?'); mysqli_stmt_bind_param($s, 'ssiis', $js, $now, $fl, $aid, $key); mysqli_stmt_execute($s);
    return '';
}

/** Locks a question whose own time is over (called when the candidate moves on). */
function lc7_lock_if_due(mysqli $conn, array $a, string $key): void
{
    $paper = json_decode($a['paper_json'], true); $items = lc7_items($paper); if (!isset($items[$key])) { return; }
    $ans = lc7_answers($conn, (int) $a['id'])[$key] ?? null; $ql = lc7_q_left($items[$key]['it'], $ans);
    if ($ql !== null && $ql <= 0) { mysqli_query($conn, 'UPDATE lc_exam_answers SET locked = 1 WHERE attempt_id = ' . (int) $a['id'] . " AND item_key = '" . mysqli_real_escape_string($conn, $key) . "'"); }
}

/** Is a conditional question needed now (its condition met by the saved answer of the earlier question)? */
function lc7_needed(array $it, array $items, array $answers, string $seed): bool
{
    if (empty($it['cond_item_id'])) { return true; }
    foreach ($items as $k => $x) {
        if ((int) $x['it']['item_id'] !== (int) $it['cond_item_id'] || !empty($x['it']['cond_item_id'])) { continue; }
        $r = isset($answers[$k]) && $answers[$k]['response'] !== null ? json_decode($answers[$k]['response'], true) : null;
        $g = lc5_grade($x['it']['q']['type'], $x['it']['q']['definition'], $seed . $k, is_array($r) ? $r : []);
        $att = $r !== null && ($g['attempted'] ?? true); $right = $g['total'] && $g['right'] >= $g['total'];
        return $it['cond_on'] === 'answered' ? $att : ($it['cond_on'] === 'right' ? $right : $att && !$right);
    }
    return true;
}

/** Submits and marks an attempt: automatic parts now, teacher parts pending (with a suggested mark). */
function lc7_finish(mysqli $conn, int $aid, string $reason): void
{
    $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_exam_attempts WHERE id = $aid")); if (!$a || $a['status'] !== 'in_progress') { return; }
    $paper = json_decode($a['paper_json'], true); $answers = lc7_answers($conn, $aid);
    $resp = []; foreach ($answers as $k => $r) { $resp[$k] = $r['response'] !== null ? (json_decode($r['response'], true) ?: []) : []; }
    $g = lc6_grade_paper($paper, $resp, $a['seed']);
    $now = lc2_now();
    foreach ($g['items'] as $k => $x) {
        $ke = mysqli_real_escape_string($conn, $k);
        if (!isset($answers[$k])) { mysqli_query($conn, "INSERT INTO lc_exam_answers (attempt_id, item_key) VALUES ($aid, '$ke')"); }
        if (!empty($x['skipped'])) { mysqli_query($conn, "UPDATE lc_exam_answers SET skipped = 1, score = NULL, review = 0 WHERE attempt_id = $aid AND item_key = '$ke'"); continue; }
        $gj = json_encode($x['grade'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $sc = $x['score']; $sg = $x['suggested']; $mx = $x['max']; $rv = $x['review'] ? 1 : 0;
        $s = mysqli_prepare($conn, 'UPDATE lc_exam_answers SET score = ?, suggested = ?, max_score = ?, review = ?, grade_json = ?, skipped = 0 WHERE attempt_id = ? AND item_key = ?'); mysqli_stmt_bind_param($s, 'dddisis', $sc, $sg, $mx, $rv, $gj, $aid, $k); mysqli_stmt_execute($s);
    }
    $st = $g['pending'] ? 'marking' : 'marked';
    $s = mysqli_prepare($conn, 'UPDATE lc_exam_attempts SET status = ?, submitted_at = ?, submit_reason = ?, pending = ? WHERE id = ?'); $pd = (int) $g['pending']; mysqli_stmt_bind_param($s, 'sssii', $st, $now, $reason, $pd, $aid); mysqli_stmt_execute($s);
    lc7_total($conn, $aid);
    try { lc_audit($conn, 'exam_submitted', 'lc_exam_attempt', $aid, ['reason' => $reason, 'pending' => $pd], (int) $a['customer_id']); } catch (Throwable $e) { }
}

/** Adds up the marks (keeping the best N where a section says "answer any N"); final once nothing is pending. */
function lc7_total(mysqli $conn, int $aid): void
{
    $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_exam_attempts WHERE id = $aid")); $paper = json_decode($a['paper_json'], true); $answers = lc7_answers($conn, $aid);
    $P = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT pass_pct, title FROM lc_papers WHERE id = ' . (int) $a['paper_id']));
    $total = 0.0; $pending = 0;
    foreach ($paper['sections'] as $sec) {
        $sc = [];
        foreach ($sec['items'] as $it) { $r = $answers[$it['key']] ?? null; if (!$r || (int) $r['skipped']) { continue; } if ((int) $r['review'] && $r['score'] === null) { $pending++; $sc[] = (float) $r['suggested']; } else { $sc[] = (float) $r['score']; } }
        if ($sec['choose']) { rsort($sc); $sc = array_slice($sc, 0, (int) $sec['choose']); }
        $total += array_sum($sc);
    }
    $max = (float) $a['max_score']; $pct = $max > 0 ? round(100 * max(0, $total) / $max, 1) : 0.0;
    if ($pending) { $s = mysqli_prepare($conn, "UPDATE lc_exam_attempts SET score = ?, pct = ?, pending = ?, status = 'marking' WHERE id = ?"); $t = round($total, 2); mysqli_stmt_bind_param($s, 'ddii', $t, $pct, $pending, $aid); mysqli_stmt_execute($s); return; }
    $pass = $pct >= (int) $P['pass_pct'] ? 1 : 0; $now = lc2_now(); $t = round($total, 2); $was = $a['status'];
    $s = mysqli_prepare($conn, "UPDATE lc_exam_attempts SET score = ?, pct = ?, passed = ?, pending = 0, status = 'marked', marked_at = COALESCE(marked_at, ?) WHERE id = ?"); mysqli_stmt_bind_param($s, 'ddisi', $t, $pct, $pass, $now, $aid); mysqli_stmt_execute($s);
    if ($was === 'marking') { lc3_notify($conn, (int) $a['customer_id'], 'Examination result ready', ($a['learner_id'] ? lc3_learner_name($conn, (int) $a['customer_id'], (int) $a['learner_id']) . ': ' : '') . $P['title'] . ' — ' . $pct . '%', 'learn_exam.php?id=' . (int) $a['paper_id']); }
}

/** A teacher marks a pending answer. */
function lc7_mark(mysqli $conn, int $aid, string $key, float $score, string $feedback, int $by): void
{
    $r = lc7_answers($conn, $aid)[$key] ?? null;
    if (!$r || (int) $r['skipped']) { throw new RuntimeException('Answer not found.'); }
    if ($score < 0 || $score > (float) $r['max_score']) { throw new RuntimeException('The mark must be between 0 and ' . (float) $r['max_score'] . '.'); }
    $now = lc2_now(); $fb = mb_substr($feedback, 0, 3000);
    $s = mysqli_prepare($conn, 'UPDATE lc_exam_answers SET score = ?, feedback = ?, marked_by = ?, marked_at = ? WHERE attempt_id = ? AND item_key = ?'); mysqli_stmt_bind_param($s, 'dsisis', $score, $fb, $by, $now, $aid, $key); mysqli_stmt_execute($s);
    try { lc_audit($conn, 'exam_answer_marked', 'lc_exam_attempt', $aid, ['item' => $key, 'score' => $score]); } catch (Throwable $e) { }
    lc7_total($conn, $aid);
}

/** What the candidate may see of the result: 'full' (per question), 'score' (final score only) or 'wait'. */
function lc7_visibility(array $P, array $a): string
{
    if (in_array($a['status'], ['in_progress', 'void'], true)) { return 'wait'; }
    if ($P['show_results'] === 'never') { return $a['status'] === 'marked' ? 'score' : 'wait'; }
    if ($P['show_results'] === 'after') { return $a['status'] === 'marked' ? 'full' : 'wait'; }
    return 'full'; // at once (pending parts are shown as waiting)
}
/** Right answers are shown only when the candidate can no longer try again (and the paper has closed, if scheduled). */
function lc7_reveal(array $P, int $used): bool { return ((int) $P['attempts'] && $used >= (int) $P['attempts']) && (!$P['closes_at'] || lc2_now() > $P['closes_at']); }

/** A file answer (upload / audio / video) sent with the form: $_FILES['q']['…'][key]['file']. */
function lc7_file(string $key): ?array
{
    $f = $_FILES['q'] ?? null; if (!$f || !isset($f['tmp_name'][$key]['file'])) { return null; }
    $one = ['name' => $f['name'][$key]['file'], 'type' => $f['type'][$key]['file'], 'tmp_name' => $f['tmp_name'][$key]['file'], 'error' => $f['error'][$key]['file'], 'size' => $f['size'][$key]['file']];
    return $one['error'] === UPLOAD_ERR_NO_FILE ? null : $one;
}