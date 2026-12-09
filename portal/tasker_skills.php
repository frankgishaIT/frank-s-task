<?php
/**
 * NEW FILE: portal/tasker_skills.php — RM Tasker: MY SKILLS (RM SkillBank), inside the existing Tasker portal.
 * The Tasker sees the skills RISE MOTIVE works with, declares theirs (also new ones learned later), adds evidence,
 * asks for verification and follows the result. Only RISE MOTIVE verifies: a declared skill is never "verified" by itself.
 * Only this Tasker's own records are read.
 */
require_once __DIR__ . '/../includes/portal_helpers.php';
require_once __DIR__ . '/../includes/portal_layout.php';
$conn = portal_boot();
require_once __DIR__ . '/../includes/dl_portal.php';
require_once __DIR__ . '/../includes/sb_tasker.php';
$t = dlp_require($conn);
$pid = (int) $t['id'];
sb_ensure($conn);
$go = function ($type, $msg) { header('Location: tasker_skills.php?' . $type . '=' . urlencode($msg)); exit; };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!portal_csrf_ok()) { $go('error', 'Your session expired. Please try again.'); }
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'declare') { [$ok, $m] = sbt_declare($conn, $pid, (int) ($_POST['skill'] ?? 0), (int) ($_POST['level'] ?? 0), (string) ($_POST['note'] ?? ''), $_FILES['evidence'] ?? null, !empty($_POST['verify'])); }
    elseif ($act === 'request') { [$ok, $m] = sbt_request($conn, $pid, (int) ($_POST['ps'] ?? 0), (string) ($_POST['body'] ?? '')); }
    elseif ($act === 'evidence') { [$ok, $m] = sbt_evidence($conn, $pid, (int) ($_POST['ps'] ?? 0), $_FILES['evidence'] ?? null, (string) ($_POST['note'] ?? '')); }
    else { [$ok, $m] = [false, 'Unknown action.']; }
    $go($ok ? 'success' : 'error', $m);
}
$mine = sbt_skills($conn, $pid);
$have = array_map('intval', array_column($mine, 'skill_id'));
$cats = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT s.id, s.name, s.description, s.required_level, c.name category FROM sb_skills s JOIN sb_categories c ON c.id = s.category_id WHERE s.is_active = 1 ORDER BY c.name, s.name'), MYSQLI_ASSOC) as $s) { $cats[$s['category']][] = $s; }
$hist = []; if ($mine) { $ids = implode(',', array_map('intval', array_column($mine, 'skill_id'))); $hist = mysqli_fetch_all(mysqli_query($conn, "SELECT l.action, l.details, l.created_at, s.name skill FROM sb_log l LEFT JOIN sb_skills s ON s.id = l.skill_id WHERE l.person_type = 'tasker' AND l.person_id = $pid ORDER BY l.id DESC LIMIT 25"), MYSQLI_ASSOC); }
$pill = function (string $st) { $c = in_array($st, SB_CONFIRMED, true) ? 'success' : ($st === 'Under Assessment' ? 'info' : (in_array($st, ['Not Verified', 'Expired'], true) ? 'secondary' : 'warning text-dark')); return '<span class="badge bg-' . $c . '">' . portal_e($st) . '</span>'; };
dlp_header('My Skills', $t);
portal_alerts();
?>
<h1 class="mb-1">My skills</h1>
<p class="text-muted mb-3">Your skills in RM SkillBank. RISE MOTIVE gives work that needs a skill to Taskers whose skill is <b>verified</b>. Add the skills you have — also new ones you learn — with evidence, and ask for verification.</p>
<div class="card mb-3"><div class="card-body">
  <h2 class="h6 fw-bold">My skills (<?= count($mine); ?>)</h2>
  <?php if (!$mine) { ?><div class="text-muted small">No skill yet. Add your first one below.</div><?php } ?>
  <div class="table-responsive"><table class="table align-middle mb-0">
  <?php foreach ($mine as $s) { ?><tr>
    <td><div class="fw-semibold"><?= portal_e($s['skill']); ?></div><div class="small text-muted"><?= portal_e($s['category']); ?> · you declared <?= portal_e(SB_LEVELS[(int) $s['declared_level']] ?? '—'); ?><?= $s['verified_level'] ? ' · verified level <b>' . portal_e(SB_LEVELS[(int) $s['verified_level']]) . '</b>' : ''; ?> · <?= (int) $s['evidence_n']; ?> evidence file(s)</div></td>
    <td><?= $pill($s['status']); ?><?= (int) $s['open_req'] ? '<div class="small text-muted">verification requested</div>' : ''; ?></td>
    <td class="text-end">
      <?php if (!(int) $s['open_req'] && !in_array($s['status'], ['Verified', 'Workplace Proven', 'Under Assessment'], true)) { ?>
      <form method="post" class="d-inline"><?= portal_csrf_field(); ?><input type="hidden" name="act" value="request"><input type="hidden" name="ps" value="<?= (int) $s['id']; ?>"><button class="btn btn-sm btn-outline-primary">Ask for verification</button></form><?php } ?>
      <details class="d-inline-block text-start"><summary class="small text-primary" style="cursor:pointer">Add evidence</summary>
        <form method="post" enctype="multipart/form-data" class="mt-1" style="max-width:300px"><?= portal_csrf_field(); ?><input type="hidden" name="act" value="evidence"><input type="hidden" name="ps" value="<?= (int) $s['id']; ?>">
          <input type="file" name="evidence" class="form-control form-control-sm mb-1" required><input name="note" class="form-control form-control-sm mb-1" maxlength="300" placeholder="What is it? (e.g. certificate, photo of a job)"><button class="btn btn-sm btn-primary">Upload</button></form></details>
    </td></tr><?php } ?>
  </table></div>
</div></div>
<div class="card mb-3"><div class="card-body">
  <h2 class="h6 fw-bold">Add a skill</h2>
  <form method="post" enctype="multipart/form-data" class="row g-2" style="max-width:760px"><?= portal_csrf_field(); ?><input type="hidden" name="act" value="declare">
    <div class="col-md-6"><label class="small">Skill</label><select name="skill" class="form-select form-select-sm" required><option value="">Choose…</option>
      <?php foreach ($cats as $c => $list) { ?><optgroup label="<?= portal_e($c); ?>"><?php foreach ($list as $s) { if (in_array((int) $s['id'], $have, true)) { continue; } ?><option value="<?= (int) $s['id']; ?>"><?= portal_e($s['name']); ?></option><?php } ?></optgroup><?php } ?></select></div>
    <div class="col-md-3"><label class="small">Your level</label><select name="level" class="form-select form-select-sm" required><?php foreach (SB_LEVELS as $k => $l) { ?><option value="<?= $k; ?>"><?= $l; ?></option><?php } ?></select></div>
    <div class="col-md-3"><label class="small">Evidence (optional)</label><input type="file" name="evidence" class="form-control form-control-sm"></div>
    <div class="col-12"><label class="small">Where and how did you learn or use it?</label><input name="note" class="form-control form-control-sm" maxlength="500"></div>
    <div class="col-12 small"><label><input type="checkbox" name="verify" value="1" checked class="form-check-input me-1">Ask RISE MOTIVE to verify it</label></div>
    <div class="col-12"><button class="btn btn-primary btn-sm">Add the skill</button> <span class="small text-muted">A skill you need is not in the list? Tell RISE MOTIVE through your task or by phone.</span></div>
  </form>
</div></div>
<div class="card mb-3"><div class="card-body">
  <h2 class="h6 fw-bold">Skills RISE MOTIVE works with</h2>
  <?php foreach ($cats as $c => $list) { ?><div class="small mb-1"><b><?= portal_e($c); ?>:</b> <?= portal_e(implode(', ', array_column($list, 'name'))); ?></div><?php } ?>
</div></div>
<?php if ($hist) { ?><div class="card mb-3"><div class="card-body"><h2 class="h6 fw-bold">History</h2>
  <?php foreach ($hist as $h) { ?><div class="small border-bottom py-1"><?= date('d M Y', strtotime($h['created_at'])); ?> · <b><?= portal_e($h['skill']); ?></b> · <?= portal_e($h['action']); ?><?= strpos((string) $h['action'], 'Request ') === 0 && $h['details'] ? ' — ' . portal_e($h['details']) : ''; ?></div><?php } ?>
</div></div><?php } ?>
<?php portal_footer();