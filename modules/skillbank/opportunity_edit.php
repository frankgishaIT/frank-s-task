<?php
/** NEW FILE: modules/skillbank/opportunity_edit.php — create / edit a job opportunity (skillbank.recruit), with a preview of its card. */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_recruit.php';
sb_require($conn, 'recruit');
sbr_ensure($conn);
$id = (int) ($_GET['id'] ?? 0);
$o = $id ? sbr_opp($conn, $id) : null;
if ($id && !$o) { sb_go('opportunities.php', 'error', 'Opportunity not found.'); }
$v = $o ?? ['title' => '', 'type' => 'Full-time', 'department_id' => null, 'branch_id' => null, 'summary' => '', 'description' => '', 'requirements' => '', 'how_to_apply' => "Complete the online form, attach your CV and any certificates.\nShortlisted applicants will be contacted by telephone.",
    'questions' => '', 'skill_ids' => '', 'places' => null, 'apply_close' => '', 'start_date' => '', 'status' => 'Draft', 'show_portal' => 1, 'show_learning' => 1];
$deps = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name'), MYSQLI_ASSOC), 'name', 'id');
$branches = []; try { $branches = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM branches ORDER BY name'), MYSQLI_ASSOC), 'name', 'id'); } catch (Throwable $e) { }
$sel = sb_ids($v['skill_ids']);
$apps = $o ? (int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM sb_applications WHERE opp_id = ' . $id))[0] : 0;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'opportunities.php', $o ? 'Opportunity: ' . $o['title'] : 'New opportunity');
?>
<div class="mb-2"><a href="opportunities.php" class="small text-decoration-none">← Recruitment</a><?php if ($o) { ?> · <a href="applications.php?opp=<?= $id; ?>" class="small"><?= $apps; ?> application(s)</a> · <?= sbr_pill($o['status']); ?><?php } ?></div>
<div class="row g-3">
<div class="col-xl-8">
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="opp_save"><input type="hidden" name="id" value="<?= $id; ?>">
<div class="sb-card"><h6>The opportunity</h6><div class="row g-2">
    <div class="col-md-8"><label>Position / title *</label><input name="title" class="form-control" maxlength="150" required value="<?= sb_e($v['title']); ?>" oninput="pv()"></div>
    <div class="col-md-4"><label>Type *</label><select name="type" class="form-select" onchange="pv()"><?php foreach (SBR_TYPES as $t) { ?><option<?= $v['type'] === $t ? ' selected' : ''; ?>><?= $t; ?></option><?php } ?></select>
        <div class="sb-muted">Internships: RM Learning Centre → Internships.</div></div>
    <div class="col-12"><label>Short description * (shown on the card, 300 characters)</label><input name="summary" class="form-control" maxlength="300" required value="<?= sb_e($v['summary']); ?>" oninput="pv()"></div>
    <div class="col-12"><label>Full description</label><textarea name="description" class="form-control" rows="4"><?= sb_e($v['description']); ?></textarea></div>
    <div class="col-md-6"><label>Key requirements (one per line; the first three show on the card)</label><textarea name="requirements" class="form-control" rows="4" oninput="pv()"><?= sb_e($v['requirements']); ?></textarea></div>
    <div class="col-md-6"><label>Application instructions</label><textarea name="how_to_apply" class="form-control" rows="4"><?= sb_e($v['how_to_apply']); ?></textarea></div>
    <div class="col-md-4"><label>Department</label><select name="department_id" class="form-select" onchange="pv()"><option value="">—</option><?php foreach ($deps as $did => $d) { ?><option value="<?= $did; ?>"<?= (int) $v['department_id'] === $did ? ' selected' : ''; ?>><?= sb_e($d); ?></option><?php } ?></select></div>
    <div class="col-md-4"><label>Branch</label><select name="branch_id" class="form-select"><option value="">—</option><?php foreach ($branches as $bid => $b) { ?><option value="<?= $bid; ?>"<?= (int) $v['branch_id'] === $bid ? ' selected' : ''; ?>><?= sb_e($b); ?></option><?php } ?></select></div>
    <div class="col-md-4"><label>Places</label><input type="number" min="1" max="999" name="places" class="form-control" value="<?= sb_e($v['places']); ?>"></div>
    <div class="col-md-4"><label>Apply by (deadline)</label><input type="date" name="apply_close" class="form-control" value="<?= sb_e($v['apply_close']); ?>" onchange="pv()"><div class="sb-muted">Empty = open until filled. Closes automatically after this date.</div></div>
    <div class="col-md-4"><label>Expected start</label><input type="date" name="start_date" class="form-control" value="<?= sb_e($v['start_date']); ?>"></div>
    <div class="col-md-4"><label>Show on</label>
        <div class="form-check small"><input class="form-check-input" type="checkbox" name="show_portal" value="1" id="sp"<?= (int) $v['show_portal'] ? ' checked' : ''; ?>><label class="form-check-label" for="sp">RM Customer Portal</label></div>
        <div class="form-check small"><input class="form-check-input" type="checkbox" name="show_learning" value="1" id="sl"<?= (int) $v['show_learning'] ? ' checked' : ''; ?>><label class="form-check-label" for="sl">RM Learning Centre website</label></div></div>
</div></div>
<div class="sb-card"><h6>What applicants declare</h6><div class="row g-2">
    <div class="col-md-6"><label>Required skills (from the SkillBank taxonomy — applicants declare their level for each)</label>
        <select name="skill_ids[]" class="form-select" multiple size="8"><?php foreach (sb_skill_options($conn) as $cat => $list) { ?><optgroup label="<?= sb_e($cat); ?>"><?php foreach ($list as $s) { ?><option value="<?= (int) $s['id']; ?>"<?= in_array((int) $s['id'], $sel, true) ? ' selected' : ''; ?>><?= sb_e($s['name']); ?></option><?php } ?></optgroup><?php } ?></select>
        <div class="sb-muted">Ctrl / Cmd to choose several. Applicants can add up to 3 other skills.</div></div>
    <div class="col-md-6"><label>Other information required for this position (one question per line, answers required)</label>
        <textarea name="questions" class="form-control" rows="6" placeholder="e.g. Do you have a valid driving licence?&#10;When could you start?"><?= sb_e($v['questions']); ?></textarea>
        <div class="sb-muted">Personal details, education, experience, languages, certificates, CV and portfolio are always asked.</div></div>
</div></div>
<div class="d-flex gap-2 mb-4 align-items-center"><button class="btn btn-primary btn-sm" name="publish" value="0">Save<?= !$o || $o['status'] === 'Draft' ? ' as draft' : ''; ?></button>
    <?php if (!$o || $o['status'] === 'Draft') { ?><button class="btn btn-success btn-sm" name="publish" value="1">Save &amp; publish</button><?php } ?><a href="opportunities.php" class="btn btn-link btn-sm">Cancel</a></div>
</form>
</div>
<div class="col-xl-4"><div class="sb-card" style="position:sticky;top:80px"><h6>Card preview</h6><div id="pvBox"></div>
    <div class="sb-legend mt-2">This is how the opportunity appears to customers on the portal and the Learning Centre home page.</div></div></div>
</div>
<?= sbr_card_css(); ?>
<script>
function pv() {
    const f = document.querySelector('form.sb-form'), e = s => { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; };
    const dep = f.department_id.options[f.department_id.selectedIndex].value ? f.department_id.options[f.department_id.selectedIndex].text + ' · ' : '';
    const req = f.requirements.value.split(/\r?\n/).map(s => s.trim()).filter(Boolean).slice(0, 3).map(s => '<li>' + e(s.length > 90 ? s.slice(0, 89) + '…' : s) + '</li>').join('');
    const d = f.apply_close.value ? new Date(f.apply_close.value + 'T00:00:00').toLocaleDateString('en-GB', {day: '2-digit', month: 'short', year: 'numeric'}) : '';
    document.getElementById('pvBox').innerHTML = '<a class="sbr-card" href="#" onclick="return false"><div><span class="sbr-type">' + e(f.type.value) + '</span></div><div class="t">' + (e(f.title.value) || 'Position title') + '</div>'
        + '<div class="s">' + e(dep) + (e(f.summary.value) || 'Short description') + '</div>' + (req ? '<ul>' + req + '</ul>' : '') + '<div class="f"><span>' + (d ? 'Apply by ' + d : 'Open until filled') + '</span><span class="go">View &amp; apply →</span></div></a>';
}
pv();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>