<?php
/**
 * NEW FILE: portal/learn_exam.php — EXAMINATIONS in the Customer Portal (spec 24 §4.4, batch 70).
 *   (no id)          the learner's examinations: open, scheduled, closed, with their history
 *   ?id=PAPER        instructions, attempts left, start / resume, history and results
 *   ?attempt=A&k=KEY one question (navigation, timer, autosave, flag)       &review=1  the summary before submitting
 *   ?attempt=A&result=1  the result (as the paper allows)
 * The server's clock decides; see includes/lc_exam.php.
 */
require __DIR__ . '/learn_common.php';
require_once __DIR__ . '/../includes/lc_exam.php';
require_once __DIR__ . '/../includes/evidence_store.php';
lc7_ensure($conn);
$self = 'learn_exam.php';
$num = function ($v) { return rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); };
$fmtLeft = function (int $s) { $s = max(0, $s); return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60); };

/** The attempt of this learner, or a stop. */
$loadAttempt = function (int $aid) use ($conn, $cid, $LID): array {
    $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_exam_attempts WHERE id = $aid AND customer_id = $cid AND learner_id = $LID"));
    if (!$a) { http_response_code(404); exit('Not found.'); }
    if (lc7_expire($conn, $a)) { $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_exam_attempts WHERE id = $aid")); }
    return $a;
};

/* ------------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    $ajax = in_array($do, ['autosave', 'focus'], true);
    if (!portal_csrf_ok()) { if ($ajax) { http_response_code(400); exit('{"ok":false}'); } lc3p_go($self, 'error', 'The page expired. Please try again.'); }
    if ($do === 'start') {
        $pid = (int) ($_POST['id'] ?? 0);
        try { $aid = lc7_start($conn, $cid, $LID, $pid); } catch (RuntimeException $e) { lc3p_go($self . '?id=' . $pid, 'error', $e->getMessage()); }
        portal_log($conn, $cid, 'exam_start', 'Paper ' . $pid . ' attempt ' . $aid);
        header('Location: ' . $self . '?attempt=' . $aid); exit;
    }
    $a = $loadAttempt((int) ($_POST['attempt'] ?? 0)); $aid = (int) $a['id'];
    if ($do === 'focus') { if ($a['status'] === 'in_progress') { mysqli_query($conn, "UPDATE lc_exam_attempts SET focus_lost = focus_lost + 1 WHERE id = $aid"); } header('Content-Type: application/json'); exit('{"ok":true}'); }
    $paper = json_decode($a['paper_json'], true); $items = lc7_items($paper); $keys = array_keys($items);
    $key = (string) ($_POST['k'] ?? ''); $msg = '';
    if ($a['status'] === 'in_progress' && isset($items[$key]) && in_array($do, ['save', 'autosave'], true)) {
        $q = $items[$key]['it']['q']; $resp = $_POST['q'][$key] ?? []; if (!is_array($resp)) { $resp = []; }
        $old = lc7_answers($conn, $aid)[$key] ?? null; $prev = $old && $old['response'] !== null ? (json_decode($old['response'], true) ?: []) : [];
        if (in_array($q['type'], ['upload', 'audio', 'video'], true)) {
            $f = $do === 'save' ? lc7_file($key) : null; $resp = $prev;
            if ($f) { try { $types = $q['type'] === 'upload' ? LC3_SUBMIT_TYPES : LC5_MEDIA_TYPES; $ref = evidence_save($conn, $f, null, $types, $q['type'] === 'upload' ? 10 * 1024 * 1024 : LC5_MEDIA_MAX); $resp = ['file_ref' => $ref, 'file_name' => mb_substr(basename((string) $f['name']), 0, 200)]; } catch (RuntimeException $e) { $msg = $e->getMessage(); } }
        } elseif ($q['type'] === 'steps') {
            // a scenario is answered step by step: each choice is added to the earlier ones
            $resp2 = $prev ?: ['pos' => 0, 'picks' => []]; $tok = (string) ($resp[0] ?? '');
            if ($tok !== '' && $do === 'save') { $pk = lc5_step_pick($q['definition'], $a['seed'] . $key, (int) $resp2['pos'], $tok); if ($pk !== null) { $resp2['picks'][(int) $resp2['pos']] = $pk; $resp2['pos']++; } }
            $resp = $resp2;
        } elseif ($q['type'] === 'code' && $do === 'autosave') {
            // autosave carries the code only: keep the last test runs while the code is unchanged
            if (($prev['code'] ?? null) === ($resp['code'] ?? null) && !empty($prev['runs'])) { $resp['runs'] = $prev['runs']; }
        }
        if ($msg === '') { $msg = lc7_save($conn, $a, $key, $resp, !empty($_POST['flag'])); }
    }
    if ($a['status'] !== 'in_progress' && in_array($do, ['save', 'autosave'], true)) { $msg = 'The time is over: the examination was submitted.'; }
    if ($do === 'autosave') { header('Content-Type: application/json'); $l = lc7_left($a); echo json_encode(['ok' => $msg === '', 'msg' => $msg, 'left' => $l, 'status' => $a['status']]); exit; }
    if ($do === 'submit') {
        if ($a['status'] === 'in_progress') { lc7_finish($conn, $aid, ($_POST['reason'] ?? '') === 'time' ? 'time' : 'candidate'); portal_log($conn, $cid, 'exam_submit', 'Attempt ' . $aid); }
        lc3p_go($self . '?attempt=' . $aid . '&result=1', 'success', 'Your examination was submitted.');
    }
    if ($do === 'save') {
        if ($a['status'] !== 'in_progress') { lc3p_go($self . '?attempt=' . $aid . '&result=1', 'error', 'The time is over: the examination was submitted.'); }
        $nav = (string) ($_POST['nav'] ?? 'stay'); $i = array_search($key, $keys, true); $answers = lc7_answers($conn, $aid);
        $locked = function ($k) use ($answers, $items) { $x = $answers[$k] ?? null; return $x && ((int) $x['locked'] || (($l = lc7_q_left($items[$k]['it'], $x)) !== null && $l <= 0)); };
        if ($nav === 'next' || $nav === 'timeup') { lc7_lock_if_due($conn, $a, $key); }
        $to = $key;
        if ($nav === 'next' || $nav === 'timeup' || $nav === 'prev') {
            $step = $nav === 'prev' ? -1 : 1; $j = $i;
            do { $j += $step; } while ($j >= 0 && $j < count($keys) && (!lc7_needed($items[$keys[$j]]['it'], $items, $answers, $a['seed']) || ($step < 0 && $locked($keys[$j]))));
            if ($j >= count($keys)) { lc3p_go($self . '?attempt=' . $aid . '&review=1', $msg ? 'error' : 'success', $msg ?: 'All questions seen. Check your answers and submit.'); }
            $to = $keys[max(0, $j)] ?? $key;
        } elseif (strpos($nav, 'goto:') === 0 && isset($items[substr($nav, 5)])) { $to = substr($nav, 5); }
        elseif ($nav === 'finish') { lc7_finish($conn, $aid, lc7_left($a) !== null && lc7_left($a) <= LC7_GRACE ? 'time' : 'candidate'); lc3p_go($self . '?attempt=' . $aid . '&result=1', 'success', 'The time is over: your examination was submitted.'); }
        elseif ($nav === 'review') { lc3p_go($self . '?attempt=' . $aid . '&review=1', $msg ? 'error' : 'success', $msg ?: 'Saved.'); }
        $u = $self . '?attempt=' . $aid . '&k=' . rawurlencode($to);
        if ($msg !== '') { lc3p_go($u, 'error', $msg); } header('Location: ' . $u); exit;
    }
    lc3p_go($self, 'error', 'Unknown action.');
}

/* ------------------------------------------------------------------ pages */
if (isset($_GET['attempt'], $_GET['qmedia']) || isset($_GET['attempt'], $_GET['qimg'])) {
    // a question's picture / audio / video (or the picture of a "find on the picture"), only for the candidate of the attempt
    $a = $loadAttempt((int) $_GET['attempt']); $items = lc7_items(json_decode($a['paper_json'], true)); $k = (string) ($_GET['qmedia'] ?? $_GET['qimg']);
    if (!isset($items[$k])) { http_response_code(404); exit('Not found'); } $q = $items[$k]['it']['q'];
    $ref = isset($_GET['qimg']) ? (string) ($q['definition']['image'] ?? '') : (string) $q['media_ref'];
    if (!preg_match('/^db:\d+$/', $ref)) { http_response_code(404); exit('Not found'); }
    evidence_output($conn, $ref, 'question-media'); exit;
}
if (isset($_GET['attempt'])) {
    $a = $loadAttempt((int) $_GET['attempt']); $aid = (int) $a['id'];
    $P = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_papers WHERE id = ' . (int) $a['paper_id']));
    $paper = json_decode($a['paper_json'], true); $items = lc7_items($paper); $keys = array_keys($items); $answers = lc7_answers($conn, $aid);
    if ($a['status'] !== 'in_progress' || isset($_GET['result'])) {
        // ---------------- result
        $vis = lc7_visibility($P, $a); $reveal = lc7_reveal($P, count(lc7_attempts($conn, (int) $P['id'], $cid, $LID)));
        portal_header('Result', $me); portal_alerts(); lc3p_who(); ?>
<a href="<?= $self; ?>?id=<?= (int) $P['id']; ?>" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> <?= portal_e($P['title']); ?></a>
<div class="card my-2"><div class="card-body">
    <h1 class="h5 fw-bold mb-1"><?= portal_e($P['title']); ?> — result</h1>
    <div class="small text-muted mb-2">Submitted <?= $a['submitted_at'] ? date('d M Y H:i', strtotime($a['submitted_at'])) : '—'; ?><?= $a['submit_reason'] === 'time' ? ' (automatically, when the time was over)' : ''; ?></div>
    <?php if ($vis === 'wait') { ?><div class="p-3 rounded" style="background:#F3F5FF"><b>Your answers are being marked.</b> <?= $a['status'] === 'marking' ? 'A teacher is checking ' . (int) $a['pending'] . ' answer(s).' : ''; ?> You will be told when the result is ready.</div>
    <?php } else { ?>
        <div class="p-3 rounded mb-2" style="background:#F3F5FF"><span class="fs-5 fw-bold"><?= $num($a['score']); ?> / <?= $num($a['max_score']); ?></span> · <?= $num($a['pct']); ?>% · <?= $a['status'] === 'marking' ? '<b>provisional</b> — ' . (int) $a['pending'] . ' answer(s) wait for a teacher' : ((int) $a['passed'] ? '<b style="color:#0A7A4B">Passed</b>' : '<b style="color:#B42318">Not passed</b>') . ' (pass mark ' . (int) $P['pass_pct'] . '%)'; ?></div>
        <?php if ($vis === 'full') { foreach ($paper['sections'] as $sec) { ?><h2 class="h6 fw-bold mt-3"><?= portal_e($sec['title']); ?></h2>
            <?php foreach ($sec['items'] as $n => $it) { $r = $answers[$it['key']] ?? null; if ($r && (int) $r['skipped']) { continue; } $g = $r && $r['grade_json'] ? json_decode($r['grade_json'], true) : null; ?>
            <div class="border rounded p-2 mb-2 small"><div class="d-flex justify-content-between"><b><?= portal_e($it['q']['title']); ?></b><span><?= $r && (int) $r['review'] && $r['score'] === null ? 'waiting for a teacher' : $num($r['score'] ?? 0) . ' / ' . $num($it['marks']); ?></span></div>
                <?php if ($g && !((int) $r['review'] && $r['score'] === null)) { echo lc5_result_html($g, $reveal); } elseif (!$g) { ?><div class="text-muted">Not answered.</div><?php } ?>
                <?php if ($r && $r['feedback']) { ?><div class="mt-1 p-1 rounded" style="background:#F3F5FF"><b>Teacher:</b> <?= portal_e($r['feedback']); ?></div><?php } ?>
                <?php if ($it['q']['feedback'] && $reveal) { ?><div class="text-muted"><?= portal_e($it['q']['feedback']); ?></div><?php } ?></div>
        <?php } } } ?>
    <?php } ?>
</div></div>
<?php portal_footer(); exit; }
    if (isset($_GET['review'])) {
        // ---------------- summary before submitting
        $left = lc7_left($a);
        portal_header('Check and submit', $me); portal_alerts(); ?>
<div class="card my-2"><div class="card-body small">
    <div class="d-flex justify-content-between flex-wrap gap-2"><h1 class="h5 fw-bold mb-1"><?= portal_e($P['title']); ?></h1><?php if ($left !== null) { ?><span class="lc7-timer fw-bold" data-left="<?= (int) $left; ?>"><i class="bi bi-clock"></i> <span><?= $fmtLeft($left); ?></span></span><?php } ?></div>
    <table class="table table-sm"><thead><tr><th>#</th><th>Question</th><th>Answer</th><th></th></tr></thead><tbody>
    <?php $n = 0; foreach ($keys as $k) { $it = $items[$k]['it']; if (!lc7_needed($it, $items, $answers, $a['seed'])) { continue; } $n++; $r = $answers[$k] ?? null; $has = $r && $r['response'] !== null && $r['response'] !== '[]' && $r['response'] !== '{}'; ?>
        <tr><td><?= $n; ?></td><td><?= portal_e($it['q']['title']); ?><?= $r && (int) $r['flagged'] ? ' <i class="bi bi-flag-fill" style="color:#E8590C" title="flagged"></i>' : ''; ?><?= !$it['required'] ? ' <span class="text-muted">(optional)</span>' : ''; ?></td><td><?= $has ? '<span style="color:#0A7A4B">saved</span>' : '<span style="color:#B42318">not answered</span>'; ?><?= $r && (int) $r['locked'] ? ' · closed' : ''; ?></td><td><?php if (!($r && (int) $r['locked'])) { ?><a href="<?= $self; ?>?attempt=<?= $aid; ?>&k=<?= rawurlencode($k); ?>">open</a><?php } ?></td></tr><?php } ?>
    </tbody></table>
    <form method="post" onsubmit="return confirm('Submit the examination now? You cannot change your answers after.')"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="submit"><input type="hidden" name="attempt" value="<?= $aid; ?>"><input type="hidden" name="reason" value="">
        <button class="btn btn-primary">Submit the examination</button> <a href="<?= $self; ?>?attempt=<?= $aid; ?>&k=<?= rawurlencode((string) $a['current_key']); ?>" class="btn btn-outline-secondary">Back to the questions</a></form>
</div></div>
<?php lc7_timer_js($aid, null); portal_footer(); exit; }
    // ---------------- one question
    $key = isset($items[$_GET['k'] ?? '']) ? (string) $_GET['k'] : (string) ($a['current_key'] ?: $keys[0]);
    if (!lc7_needed($items[$key]['it'], $items, $answers, $a['seed'])) { $i = array_search($key, $keys, true); foreach (array_slice($keys, $i + 1) as $k2) { if (lc7_needed($items[$k2]['it'], $items, $answers, $a['seed'])) { $key = $k2; break; } } }
    $ans = lc7_open($conn, $aid, $key); $it = $items[$key]['it']; $sec = $paper['sections'][$items[$key]['si']];
    $qLeft = lc7_q_left($it, $ans); $isLocked = (int) $ans['locked'] || ($qLeft !== null && $qLeft <= 0);
    $saved = $ans['response'] !== null ? (json_decode($ans['response'], true) ?: []) : [];
    $left = lc7_left($a);
    $visible = array_values(array_filter($keys, function ($k) use ($items, $answers, $a) { return lc7_needed($items[$k]['it'], $items, $answers, $a['seed']); }));
    $pos = array_search($key, $visible, true);
    portal_header($P['title'], $me); portal_alerts(); ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><div><b><?= portal_e($P['title']); ?></b> <span class="text-muted small">question <?= $pos + 1; ?> of <?= count($visible); ?></span></div>
    <?php if ($left !== null) { ?><span class="lc7-timer fw-bold px-2 py-1 rounded" style="background:#F3F5FF" data-left="<?= (int) $left; ?>" role="timer" aria-live="off"><i class="bi bi-clock"></i> <span><?= $fmtLeft($left); ?></span> left</span><?php } ?></div>
<div class="d-flex flex-wrap gap-1 mb-2" aria-label="Questions"><?php foreach ($visible as $n => $k) { $r = $answers[$k] ?? null; $has = $r && $r['response'] !== null && $r['response'] !== '[]'; $cls = $k === $key ? 'btn-primary' : ($has ? 'btn-outline-success' : 'btn-outline-secondary'); ?>
    <button form="lc7f" name="nav" value="goto:<?= portal_e($k); ?>" class="btn btn-sm <?= $cls; ?> py-0 px-2" <?= $r && (int) $r['locked'] && $k !== $key ? 'disabled' : ''; ?> aria-label="Question <?= $n + 1; ?>"><?= $n + 1; ?><?= $r && (int) $r['flagged'] ? '<i class="bi bi-flag-fill ms-1" style="color:#E8590C"></i>' : ''; ?></button><?php } ?></div>
<?php if (trim(strip_tags((string) $sec['intro'])) !== '') { ?><div class="card mb-2"><div class="card-body small py-2"><b><?= portal_e($sec['title']); ?></b><?= $sec['choose'] ? ' — answer any ' . (int) $sec['choose'] : ''; ?><div class="mt-1"><?= rc_render((string) $sec['intro']); ?></div></div></div><?php } ?>
<form method="post" id="lc7f" enctype="multipart/form-data" data-no-search><?= portal_csrf_field(); ?><input type="hidden" name="do" value="save"><input type="hidden" name="attempt" value="<?= $aid; ?>"><input type="hidden" name="k" value="<?= portal_e($key); ?>">
<div class="card mb-2"><div class="card-body">
    <?php if ($qLeft !== null && !$isLocked) { ?><div class="small mb-1 lc7-qtimer" data-left="<?= (int) $qLeft; ?>"><i class="bi bi-hourglass-split"></i> Time for this question: <b><span><?= $fmtLeft($qLeft); ?></span></b></div><?php } ?>
    <?php if ($isLocked) { ?><div class="alert alert-light border small py-2">The time for this question is over: the saved answer is kept.</div><?php } ?>
    <fieldset <?= $isLocked ? 'disabled' : ''; ?>>
    <?php
    $state = $it['q']['type'] === 'steps' ? $saved : ($saved ? ['saved' => $saved] : []);
    $html = lc5_form($it['q']['type'], $it['q']['definition'], $a['seed'] . $key, $state, $self . '?attempt=' . $aid . '&qimg=' . rawurlencode($key));
    $html = preg_replace('/name="r(\[|")/', 'name="q[' . $key . ']$1', $html); $html = str_replace('name="q[' . $key . ']"', 'name="q[' . $key . '][0]"', $html);
    $media = '';
    if ($it['q']['media_ref'] && $it['q']['type'] !== 'hotspot') { $u = portal_e($self . '?attempt=' . $aid . '&qmedia=' . rawurlencode($key)); $mk = $it['q']['media_kind']; $media = $mk === 'audio' ? '<audio controls preload="none" src="' . $u . '" class="mb-1"></audio>' : ($mk === 'video' ? '<video controls preload="none" src="' . $u . '" style="max-width:100%;max-height:320px"></video>' : '<img src="' . $u . '" alt="Picture of the question" style="max-width:100%;max-height:360px" class="d-block mb-1">'); }
    ?>
    <div class="d-flex justify-content-between gap-2 small mb-1"><b><?= portal_e($it['q']['title']); ?></b><span class="text-muted text-nowrap"><?= $num($it['marks']); ?> mark(s)<?= $it['q']['negative'] > 0 ? ' · −' . $num($it['q']['negative']) . ' if wrong' : ''; ?><?= !$it['required'] ? ' · optional' : ''; ?></span></div>
    <?= $media; ?><div class="small mb-2"><?= rc_render((string) $it['q']['prompt']); ?></div>
    <div class="lc7-answer"><?= $html; ?></div>
    <?php if ($saved && $it['q']['type'] !== 'steps') { ?><script>(function () { var saved = <?= json_encode($saved, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, box = document.currentScript.previousElementSibling, pre = 'q[<?= addslashes($key); ?>]';
        // the saved answer is put back into the fields (and into the editors through their hidden fields)
        function put(name, v) { box.querySelectorAll('[name="' + name + '"],[name="' + name + '[]"]').forEach(function (el) { if (el.type === 'radio' || el.type === 'checkbox') { el.checked = Array.isArray(v) ? v.indexOf(el.value) > -1 : String(v) === el.value; } else if (el.type !== 'file') { el.value = typeof v === 'string' ? v : (Array.isArray(v) ? v[0] : String(v)); } }); }
        (function walk(o, name) { if (o !== null && typeof o === 'object' && !Array.isArray(o)) { Object.keys(o).forEach(function (k) { walk(o[k], name + '[' + k + ']'); }); } else if (Array.isArray(o) && o.length && typeof o[0] === 'object') { o.forEach(function (x, i) { walk(x, name + '[' + i + ']'); }); } else { put(name, o); } })(saved, pre);
    })();</script><?php } ?>
    <label class="small mt-2 d-inline-block"><input type="checkbox" name="flag" value="1" <?= (int) $ans['flagged'] ? 'checked' : ''; ?>> flag this question to look at it again</label>
    </fieldset>
</div></div>
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
    <div><?php if ($pos > 0) { ?><button name="nav" value="prev" class="btn btn-outline-secondary btn-sm"><i class="bi bi-chevron-left"></i> Previous</button><?php } ?></div>
    <div class="d-flex gap-1"><button name="nav" value="review" class="btn btn-outline-primary btn-sm">Save and check all</button><button name="nav" value="next" class="btn btn-primary btn-sm">Save and next <i class="bi bi-chevron-right"></i></button></div>
</div>
<span class="small text-muted lc7-saved"></span>
</form>
<?= lc5_assets(); ?>
<?php lc7_timer_js($aid, $isLocked ? null : $key); portal_footer(); exit; }

if (isset($_GET['id'])) {
    $P = mysqli_fetch_assoc(mysqli_query($conn, "SELECT p.*, c.title ctitle FROM lc_papers p LEFT JOIN lc_courses c ON c.id = p.course_id WHERE p.id = " . (int) $_GET['id'] . " AND p.status = 'published'"));
    if (!$P) { lc3p_go($self, 'error', 'This examination is not available.'); }
    $why = lc7_can($conn, $cid, $LID, $P); $hist = lc7_attempts($conn, (int) $P['id'], $cid, $LID);
    $running = null; foreach ($hist as $h) { if ($h['status'] === 'in_progress') { lc7_expire($conn, $h); $running = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_exam_attempts WHERE id = ' . (int) $h['id'] . " AND status = 'in_progress'")) ?: null; } }
    $hist = lc7_attempts($conn, (int) $P['id'], $cid, $LID); $left = (int) $P['attempts'] ? (int) $P['attempts'] - count($hist) : null;
    $mx = lc6_paper($conn, (int) $P['id'], 'info')['max'] ?? 0;
    portal_header($P['title'], $me); portal_alerts(); lc3p_who(); ?>
<a href="<?= $self; ?>" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Examinations</a>
<div class="card my-2"><div class="card-body small">
    <h1 class="h5 fw-bold mb-1"><?= portal_e($P['title']); ?></h1>
    <div class="text-muted mb-2"><?= portal_e(LC6_KINDS[$P['kind']]); ?><?= $P['ctitle'] ? ' · ' . portal_e($P['ctitle']) : ''; ?> · <?= $P['duration_minutes'] ? (int) $P['duration_minutes'] . ' minutes' : 'no time limit'; ?> · <?= $num($mx); ?> marks · pass <?= (int) $P['pass_pct']; ?>% · <?= $left === null ? 'unlimited attempts' : max(0, $left) . ' attempt(s) left'; ?></div>
    <?php if ($P['opens_at'] || $P['closes_at']) { ?><div class="mb-2"><i class="bi bi-calendar-event"></i> <?= $P['opens_at'] ? 'Opens ' . date('d M Y H:i', strtotime($P['opens_at'])) : ''; ?><?= $P['closes_at'] ? ' · closes ' . date('d M Y H:i', strtotime($P['closes_at'])) : ''; ?></div><?php } ?>
    <div class="mb-2"><?= rc_render((string) $P['instructions']); ?></div>
    <ul class="mb-2"><li>Your answers are saved as you go. If the connection drops, open the examination again: you continue where you stopped.</li><?php if ($P['duration_minutes'] || $P['closes_at']) { ?><li>The clock keeps running once you start; at the end of the time your examination is submitted by itself.</li><?php } ?><li>Some questions may have their own time limit.</li></ul>
    <?php if ($running) { ?><a href="<?= $self; ?>?attempt=<?= (int) $running['id']; ?>" class="btn btn-primary">Continue the examination</a>
    <?php } elseif ($why !== '') { ?><div class="p-2 rounded" style="background:#FFF0E6;color:#8A3305"><?= portal_e($why); ?></div>
    <?php } elseif ($left !== null && $left <= 0) { ?><div class="text-muted">You have used all your attempts.</div>
    <?php } else { ?><form method="post" onsubmit="return confirm('Start now? <?= $P['duration_minutes'] ? 'You will have ' . (int) $P['duration_minutes'] . ' minutes.' : ''; ?>')"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="start"><input type="hidden" name="id" value="<?= (int) $P['id']; ?>"><button class="btn btn-primary">Start the examination</button></form><?php } ?>
</div></div>
<?php if ($hist) { ?><h2 class="h6 fw-bold">Your attempts</h2><div class="card"><div class="card-body p-0"><table class="table table-sm small mb-0"><thead><tr><th class="ps-3">Started</th><th>Status</th><th class="text-end pe-3">Result</th></tr></thead><tbody>
    <?php foreach ($hist as $h) { $vis = lc7_visibility($P, $h); ?><tr><td class="ps-3"><?= date('d M Y H:i', strtotime($h['started_at'])); ?></td><td><?= ['in_progress' => 'in progress', 'marking' => 'being marked', 'marked' => 'marked'][$h['status']] ?? portal_e($h['status']); ?></td>
        <td class="text-end pe-3"><?= $vis === 'wait' ? '—' : $num($h['pct']) . '%' . ($h['status'] === 'marked' ? ((int) $h['passed'] ? ' · passed' : ' · not passed') : ' · provisional'); ?><?= $h['status'] !== 'in_progress' ? ' <a href="' . $self . '?attempt=' . (int) $h['id'] . '&result=1">details</a>' : ''; ?></td></tr><?php } ?></tbody></table></div></div><?php } ?>
<?php portal_footer(); exit; }

// ---------------- the learner's examinations
$list = lc7_papers_for($conn, $cid, $LID);
portal_header('Examinations', $me); portal_alerts(); ?>
<h1 class="h4 fw-bold mb-2">RM Learning Centre</h1>
<?php lc3p_tabs('learn_exam.php'); lc3p_who(); ?>
<div class="row g-2"><?php foreach ($list as $P) { $h = lc7_attempts($conn, (int) $P['id'], $cid, $LID); $best = null; foreach ($h as $x) { if ($x['status'] === 'marked' && ($best === null || $x['pct'] > $best['pct'])) { $best = $x; } } ?>
    <div class="col-md-6"><a href="<?= $self; ?>?id=<?= (int) $P['id']; ?>" class="card h-100 text-decoration-none text-reset"><div class="card-body small py-2">
        <div class="d-flex justify-content-between gap-2"><b><?= portal_e($P['title']); ?></b><span class="text-muted"><?= portal_e(LC6_KINDS[$P['kind']]); ?></span></div>
        <div class="text-muted"><?= $P['ctitle'] ? portal_e($P['ctitle']) . ' · ' : ''; ?><?= $P['duration_minutes'] ? (int) $P['duration_minutes'] . ' min' : 'no time limit'; ?><?= $P['closes_at'] ? ' · closes ' . date('d M H:i', strtotime($P['closes_at'])) : ''; ?></div>
        <div class="mt-1"><?= $P['why'] !== '' ? '<span class="text-muted">' . portal_e($P['why']) . '</span>' : '<span class="badge bg-success">open</span>'; ?><?= $best && lc7_visibility($P, $best) !== 'wait' ? ' · best ' . $num($best['pct']) . '%' : ''; ?><?= $h ? ' · ' . count($h) . ' attempt(s)' : ''; ?></div></div></a></div><?php } ?>
<?php if (!$list) { ?><div class="col-12 small text-muted">No examination for you yet.</div><?php } ?></div>
<?php portal_footer();

/** The countdown, the question timer, automatic saving and submission, and "left the page" counting. */
function lc7_timer_js(int $aid, ?string $key): void
{
    $csrf = portal_csrf_field(); preg_match('/name="([^"]+)" value="([^"]+)"/', $csrf, $m); ?>
<script>(function () {
    var T = document.querySelector('.lc7-timer'), Q = document.querySelector('.lc7-qtimer'), form = document.getElementById('lc7f'), csrfN = <?= json_encode($m[1] ?? 'csrf'); ?>, csrfV = <?= json_encode($m[2] ?? ''); ?>, t0 = Date.now(), sent = false;
    function fmt(s) { s = Math.max(0, Math.floor(s)); var h = Math.floor(s / 3600), mi = Math.floor(s % 3600 / 60), se = s % 60; return (h ? h + ':' + String(mi).padStart(2, '0') : mi) + ':' + String(se).padStart(2, '0'); }
    function post(data) { var f = new FormData(); Object.keys(data).forEach(function (k) { f.append(k, data[k]); }); f.append(csrfN, csrfV); f.append('attempt', '<?= $aid; ?>'); return fetch('learn_exam.php', { method: 'POST', body: f, credentials: 'same-origin' }); }
    function finish(reason) {
        if (sent) { return; } sent = true;
        if (form) { form.dispatchEvent(new Event('lc5collect')); var n = document.createElement('input'); n.type = 'hidden'; n.name = 'nav'; n.value = reason === 'q' ? 'timeup' : 'finish'; form.appendChild(n); HTMLFormElement.prototype.submit.call(form); return; }
        var f = document.createElement('form'); f.method = 'post'; f.action = 'learn_exam.php'; [['do', 'submit'], ['attempt', '<?= $aid; ?>'], ['reason', 'time'], [csrfN, csrfV]].forEach(function (x) { var i = document.createElement('input'); i.type = 'hidden'; i.name = x[0]; i.value = x[1]; f.appendChild(i); }); document.body.appendChild(f); f.submit();
    }
    function tick() {
        var el = (Date.now() - t0) / 1000;
        if (T) { var l = +T.dataset.left - el; T.querySelector('span').textContent = fmt(l); T.style.color = l < 60 ? '#B42318' : (l < 300 ? '#8A3305' : ''); if (l <= 0) { finish('t'); return; } }
        if (Q) { var q = +Q.dataset.left - el; Q.querySelector('span').textContent = fmt(q); if (q <= 0) { finish('q'); return; } }
    }
    setInterval(tick, 1000); tick();
    <?php if ($key !== null) { ?>
    // automatic saving every 20 seconds (the server keeps the time)
    setInterval(function () {
        if (sent || !form) { return; } form.dispatchEvent(new Event('lc5collect'));
        var f = new FormData(form); f.set('do', 'autosave'); f.delete('nav');
        fetch('learn_exam.php', { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) { var s = document.querySelector('.lc7-saved'); if (s) { s.textContent = j.ok ? 'saved ' + new Date().toLocaleTimeString() : (j.msg || ''); } if (j.status && j.status !== 'in_progress') { location.href = 'learn_exam.php?attempt=<?= $aid; ?>&result=1'; } }).catch(function () { var s = document.querySelector('.lc7-saved'); if (s) { s.textContent = 'not saved (no connection) — your answer is kept on this page'; } });
    }, 20000);
    <?php } ?>
    document.addEventListener('visibilitychange', function () { if (document.hidden && !sent) { post({ do: 'focus' }).catch(function () { }); } });
})();</script>
<?php }