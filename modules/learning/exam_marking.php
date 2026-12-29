<?php
/**
 * NEW FILE: modules/learning/exam_marking.php — EXAMINATION MARKING AND RESULTS (spec 24 §4.3–4.4, batch 70).
 *   (default)       attempts waiting for a teacher (essays, files, recordings, working, "teacher confirms")
 *   ?paper=ID       all attempts of a paper: scores, status, time, how often the candidate left the page
 *   ?attempt=ID     one attempt: every answer with its automatic result; pending answers get a mark and feedback
 *   ?file=ID&k=KEY  the file / recording a candidate sent
 * learning.mark to mark; voiding an attempt needs learning.review (with a reason).
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_exam.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
lcs_require($conn, 'mark');
lc7_ensure($conn);
$num = function ($v) { return rtrim(rtrim(number_format((float) $v, 2), '0'), '.'); };
if (isset($_GET['file'])) {
    $r = lc7_answers($conn, (int) $_GET['file'])[(string) ($_GET['k'] ?? '')] ?? null; $x = $r ? (json_decode((string) $r['response'], true) ?: []) : [];
    if (empty($x['file_ref']) || !preg_match('/^db:\d+$/', $x['file_ref'])) { http_response_code(404); exit('Not found'); }
    evidence_output($conn, $x['file_ref'], pathinfo((string) ($x['file_name'] ?? 'answer'), PATHINFO_FILENAME), null, isset($_GET['download'])); exit;
}
$aid = (int) ($_GET['attempt'] ?? $_POST['attempt'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = 'exam_marking.php?attempt=' . $aid;
    if (!lcs_csrf_ok()) { lcs_go($back, 'error', 'The form expired.'); }
    try {
        if (($_POST['do'] ?? '') === 'mark') {
            $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_exam_attempts WHERE id = $aid")); if (!$a || !in_array($a['status'], ['marking', 'marked'], true)) { throw new RuntimeException('This attempt cannot be marked.'); }
            $fb = mb_substr(trim((string) ($_POST['feedback'] ?? '')), 0, 3000); if (mb_strlen($fb) < 3) { throw new RuntimeException('Write feedback for the candidate.'); }
            lc7_mark($conn, $aid, (string) $_POST['k'], (float) $_POST['score'], $fb, (int) current_user_id());
            $left = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT pending FROM lc_exam_attempts WHERE id = $aid"))[0];
            lcs_go($back, 'success', $left ? 'Saved. ' . $left . ' answer(s) still to mark.' : 'All answers are marked: the result is final and the candidate is told.');
        }
        if (($_POST['do'] ?? '') === 'void') {
            if (!lcs_can($conn, 'review')) { throw new RuntimeException('Only reviewers can cancel an attempt.'); }
            $why = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 300); if (mb_strlen($why) < 5) { throw new RuntimeException('Give the reason.'); }
            mysqli_query($conn, "UPDATE lc_exam_attempts SET status = 'void' WHERE id = $aid"); lc_audit($conn, 'exam_attempt_void', 'lc_exam_attempt', $aid, $why);
            lcs_go($back, 'success', 'Attempt cancelled: it no longer counts (the candidate gets the attempt back).');
        }
    } catch (RuntimeException $e) { lcs_go($back, 'error', $e->getMessage()); }
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'exam_marking.php');
$who = function ($r) { return $r['child'] ? lc2_e($r['child']) . ' <span class="text-muted">(child of ' . lc2_e($r['cname']) . ')</span>' : lc2_e($r['cname']); };
$sel = "SELECT a.*, p.title ptitle, p.pass_pct, c.name cname, l.first_name child FROM lc_exam_attempts a JOIN lc_papers p ON p.id = a.paper_id JOIN customers c ON c.id = a.customer_id LEFT JOIN lc_learners l ON l.id = a.learner_id AND a.learner_id > 0";
if ($aid) {
    $a = mysqli_fetch_assoc(mysqli_query($conn, "$sel WHERE a.id = $aid")); if (!$a) { echo '<div class="alert alert-light">Not found.</div>'; include __DIR__ . '/../../includes/footer.php'; exit; }
    lc7_expire($conn, $a);
    $paper = json_decode($a['paper_json'], true); $ans = lc7_answers($conn, $aid);
    $dur = $a['submitted_at'] ? strtotime($a['submitted_at']) - strtotime($a['started_at']) : null; ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h5 class="mb-0"><?= lc2_e($a['ptitle']); ?> — <?= $who($a); ?></h5><div class="d-flex gap-1"><a href="exam_marking.php?paper=<?= (int) $a['paper_id']; ?>" class="btn btn-outline-secondary btn-sm">All attempts</a><a href="exam_marking.php" class="btn btn-outline-secondary btn-sm">To mark</a></div></div>
<div class="small text-muted mb-2">Started <?= date('d M Y H:i', strtotime($a['started_at'])); ?><?= $a['submitted_at'] ? ' · submitted ' . date('H:i', strtotime($a['submitted_at'])) . ($a['submit_reason'] === 'time' ? ' (time over)' : '') . ' · ' . round($dur / 60) . ' min' : ''; ?> · left the page <?= (int) $a['focus_lost']; ?> time(s) · <b><?= lc2_e($a['status']); ?></b><?= $a['score'] !== null ? ' · ' . $num($a['score']) . ' / ' . $num($a['max_score']) . ' (' . $num($a['pct']) . '%)' . ($a['status'] === 'marking' ? ' provisional' : '') : ''; ?></div>
<?php foreach ($paper['sections'] as $sec) { ?><h6 class="mt-2"><?= lc2_e($sec['title']); ?><?= $sec['choose'] ? ' <span class="text-muted small">· best ' . (int) $sec['choose'] . ' count</span>' : ''; ?></h6>
    <?php foreach ($sec['items'] as $it) { $r = $ans[$it['key']] ?? null; $g = $r && $r['grade_json'] ? json_decode($r['grade_json'], true) : null; $resp = $r && $r['response'] ? (json_decode($r['response'], true) ?: []) : []; $pend = $r && (int) $r['review'] && $r['score'] === null; ?>
    <div class="card border-0 shadow-sm mb-2" id="k<?= lc2_e($it['key']); ?>" style="<?= $pend ? 'border-left:4px solid #E8590C !important' : ''; ?>"><div class="card-body small">
        <div class="d-flex justify-content-between gap-2"><b><?= lc2_e($it['q']['title']); ?></b><span><?= $r && (int) $r['skipped'] ? 'not shown (condition)' : ($pend ? 'suggested ' . $num($r['suggested']) . ' / ' . $num($it['marks']) : $num($r['score'] ?? 0) . ' / ' . $num($it['marks'])); ?></span></div>
        <div class="text-muted"><?= lc2_e(lc5_label($it['q']['type'])); ?> · v<?= (int) $it['q']['version']; ?></div>
        <?php if ($g) { echo lc5_result_html($g, true); } elseif (!$r || !(int) $r['skipped']) { ?><div class="text-muted">Not answered.</div><?php } ?>
        <?php if (!empty($resp['file_ref'])) { $u = 'exam_marking.php?file=' . $aid . '&k=' . rawurlencode($it['key']); ?><div class="mt-1"><?php if (in_array($it['q']['type'], ['audio', 'video'], true)) { ?><video controls preload="metadata" src="<?= lc2_e($u); ?>" style="max-width:100%;max-height:300px"></video><?php } ?><div><a href="<?= lc2_e($u); ?>&download=1"><i class="bi bi-paperclip"></i> <?= lc2_e($resp['file_name'] ?? 'answer'); ?></a></div></div><?php } ?>
        <?php if ($r && $r['feedback']) { ?><div class="mt-1 p-1 rounded" style="background:#F3F5FF"><b>Feedback:</b> <?= lc2_e($r['feedback']); ?></div><?php } ?>
        <?php if ($r && (int) $r['review'] && in_array($a['status'], ['marking', 'marked'], true)) { ?><form method="post" class="row g-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="mark"><input type="hidden" name="attempt" value="<?= $aid; ?>"><input type="hidden" name="k" value="<?= lc2_e($it['key']); ?>">
            <div class="col-3"><input type="number" step="0.25" min="0" max="<?= (float) $it['marks']; ?>" name="score" class="form-control form-control-sm" value="<?= lc2_e($r['score'] ?? $r['suggested']); ?>" aria-label="Mark" required></div><div class="col-7"><input name="feedback" class="form-control form-control-sm" value="<?= lc2_e($r['feedback'] ?? ''); ?>" placeholder="Feedback for the candidate" aria-label="Feedback" required></div><div class="col-2"><button class="btn btn-primary btn-sm w-100"><?= $pend ? 'Mark' : 'Change'; ?></button></div></form><?php } ?>
    </div></div>
<?php } } ?>
<?php if ($a['status'] !== 'void' && lcs_can($conn, 'review')) { ?><details class="mt-2 small"><summary class="text-muted">Cancel this attempt</summary><form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="void"><input type="hidden" name="attempt" value="<?= $aid; ?>"><input name="reason" class="form-control form-control-sm" placeholder="Reason (technical problem, misconduct …)" required><button class="btn btn-outline-danger btn-sm" onclick="return confirm('Cancel this attempt?')">Cancel attempt</button></form></details><?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }
$pid = (int) ($_GET['paper'] ?? 0);
$rows = mysqli_fetch_all(mysqli_query($conn, $sel . ($pid ? " WHERE a.paper_id = $pid" : " WHERE a.status = 'marking'") . ' ORDER BY a.id DESC LIMIT 500'), MYSQLI_ASSOC);
foreach ($rows as $r) { if ($r['status'] === 'in_progress') { lc7_expire($conn, $r); } }
$P = $pid ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_papers WHERE id = $pid")) : null;
$done = array_filter($rows, function ($r) { return $r['status'] === 'marked'; });
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h5 class="mb-0"><?= $P ? 'Results — ' . lc2_e($P['title']) : 'Examinations to mark'; ?></h5><div class="d-flex gap-1"><a href="exam_marking.php" class="btn btn-outline-secondary btn-sm">To mark</a><a href="submissions.php" class="btn btn-outline-secondary btn-sm">Activities to mark</a></div></div>
<?php if ($P && $done) { $pcts = array_map(function ($r) { return (float) $r['pct']; }, $done); ?><div class="small text-muted mb-2"><?= count($done); ?> marked · average <?= $num(array_sum($pcts) / count($pcts)); ?>% · passed <?= count(array_filter($done, function ($r) { return (int) $r['passed']; })); ?> · highest <?= $num(max($pcts)); ?>% · lowest <?= $num(min($pcts)); ?>%</div><?php } ?>
<div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table table-sm small mb-0 align-middle"><thead><tr><th class="ps-3">Candidate</th><?= $P ? '' : '<th>Examination</th>'; ?><th>Started</th><th>Status</th><th class="text-center">To mark</th><th class="text-end">Score</th><th class="text-center">Left page</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r) { ?><tr><td class="ps-3"><?= $who($r); ?></td><?= $P ? '' : '<td>' . lc2_e($r['ptitle']) . '</td>'; ?><td><?= date('d M Y H:i', strtotime($r['started_at'])); ?></td><td><?= lc2_e($r['status']); ?><?= $r['submit_reason'] === 'time' ? ' <span class="text-muted">(time)</span>' : ''; ?></td><td class="text-center"><?= (int) $r['pending'] ?: ''; ?></td>
    <td class="text-end"><?= $r['score'] !== null ? $num($r['score']) . ' / ' . $num($r['max_score']) . ' · ' . $num($r['pct']) . '%' . ($r['status'] === 'marked' ? ((int) $r['passed'] ? ' ✓' : ' ✗') : '') : '—'; ?></td><td class="text-center"><?= (int) $r['focus_lost']; ?></td><td class="text-end pe-3"><a href="?attempt=<?= (int) $r['id']; ?>">open</a></td></tr><?php } ?>
<?php if (!$rows) { ?><tr><td colspan="8" class="text-center text-muted py-3"><?= $P ? 'No attempt yet.' : 'Nothing to mark.'; ?></td></tr><?php } ?></tbody></table></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>