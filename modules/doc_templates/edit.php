<?php
/** NEW FILE: modules/doc_templates/edit.php — edit a template (layout, texts with {placeholders}, logo, signatures, numbering) with a live preview from sample data. */
require __DIR__ . '/common.php';
dt_require($conn, 'view');
$t = de_template($conn, (int) ($_GET['id'] ?? 0));
if (!$t) { dt_go('index.php', 'error', 'Template not found.'); }
$type = $t['doc_type']; $info = de_types()[$type]; $w = $t['w'];
$can = dtc($conn, 'manage');
$hist = mysqli_fetch_all(mysqli_query($conn, 'SELECT v.version, v.activated_at, u.names FROM doc_template_versions v LEFT JOIN users u ON u.id = v.activated_by WHERE v.template_id = ' . (int) $t['id'] . ' ORDER BY v.version DESC'), MYSQLI_ASSOC);
$hasSkills = isset($info['blocks']['skills_table']);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
dt_head($t['name'], $info['label'] . ' · ' . $t['status'] . ((int) $t['version'] ? ' · active version v' . (int) $t['version'] : ''));
$sel = function (string $name, array $opts, $cur) { $o = '<select name="' . $name . '" class="form-select form-select-sm">'; foreach ($opts as $k => $l) { $o .= '<option value="' . de_e($k) . '"' . ((string) $cur === (string) $k ? ' selected' : '') . '>' . de_e(is_array($l) ? $l[0] : $l) . '</option>'; } return $o . '</select>'; };
?>
<div class="mb-2"><a href="index.php" class="small text-decoration-none">← Document Templates</a></div>
<div class="row g-3">
<div class="col-xl-6">
<form method="post" action="action.php" enctype="multipart/form-data" class="dt-form" id="tf"><?= dt_csrf_field(); ?><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int) $t['id']; ?>">
<fieldset <?= $can ? '' : 'disabled'; ?>>
<div class="dt-card"><h6>Template</h6><div class="row g-2">
    <div class="col-md-8"><label>Name</label><input name="name" class="form-control" maxlength="120" value="<?= de_e($t['name']); ?>"></div>
    <div class="col-md-4"><label>Number prefix</label><input name="number_prefix" class="form-control text-uppercase" maxlength="20" value="<?= de_e($w['number_prefix']); ?>"><div class="dt-muted">→ <?= de_e($w['number_prefix']); ?>-<?= date('Y'); ?>-0001</div></div>
    <div class="col-4"><label>Page</label><?= $sel('page', DE_PAGES, $w['page']); ?></div><div class="col-4"><label>Orientation</label><?= $sel('orientation', ['P' => 'Portrait', 'L' => 'Landscape'], $w['orientation']); ?></div>
    <div class="col-4"><label>Border</label><?= $sel('border', DE_BORDERS, $w['border']); ?></div>
    <div class="col-4"><label>Accent colour</label><?= $sel('accent', DE_COLORS, $w['accent']); ?></div><div class="col-4"><label>Font</label><?= $sel('font', DE_FONTS, $w['font']); ?></div>
    <div class="col-4"><label class="d-block">Logo</label><label class="small"><input type="checkbox" name="show_logo" value="1"<?= (int) $w['show_logo'] ? ' checked' : ''; ?>> show</label></div>
    <div class="col-md-8"><label>Own logo (PNG/JPG, 2 MB; otherwise the RISE MOTIVE logo)</label><input type="file" name="logo" class="form-control form-control-sm" accept=".png,.jpg,.jpeg"></div>
    <div class="col-md-4 d-flex align-items-end"><?php if ($w['logo_ref']) { ?><label class="small"><input type="checkbox" name="logo_remove" value="1"> remove own logo</label><?php } ?></div>
</div></div>
<div class="dt-card"><h6>Texts</h6>
    <div class="mb-1"><label>Title</label><input name="title" class="form-control" maxlength="200" value="<?= de_e($w['title']); ?>"></div>
    <div class="mb-1"><label>Subtitle</label><input name="subtitle" class="form-control" maxlength="200" value="<?= de_e($w['subtitle']); ?>"></div>
    <div class="mb-1"><label>Body — use {placeholders}, **bold**, empty lines for paragraphs</label><textarea name="body" id="body" class="form-control" rows="10" style="font-family:monospace;font-size:12px"><?= de_e($w['body']); ?></textarea></div>
    <div class="mb-1"><?php foreach ($info['fields'] as $k => [$d]) { ?><button type="button" class="dt-ph" title="<?= de_e($d); ?>" onclick="ins('{<?= $k; ?>}')">{<?= $k; ?>}</button><?php } ?><?php foreach ($info['blocks'] as $k => $d) { ?><button type="button" class="dt-ph" style="background:#E7F7EF;color:#0A6B43" title="<?= de_e($d); ?>" onclick="ins('{<?= $k; ?>}')">{<?= $k; ?>}</button><?php } ?></div>
    <div class="dt-muted mb-1">Blue: values filled from the records; green: tables. {custom_text} is the text typed by the person issuing the document.</div>
    <div class="mb-1"><label>Footer</label><input name="footer" class="form-control" maxlength="300" value="<?= de_e($w['footer']); ?>"></div>
</div>
<div class="dt-card"><h6>Signature areas</h6><div class="row g-2">
<?php for ($i = 0; $i < 2; $i++) { $g = $w['signatures'][$i] ?? ['name' => '', 'title' => '', 'image_ref' => null]; ?>
    <div class="col-md-6 border-end"><label>Name (or {signatory})</label><input name="sig_name[<?= $i; ?>]" class="form-control mb-1" value="<?= de_e($g['name']); ?>"><label>Title</label><input name="sig_title[<?= $i; ?>]" class="form-control mb-1" value="<?= de_e($g['title']); ?>">
        <label>Signature image (PNG/JPG)</label><input type="file" name="sig_img[<?= $i; ?>]" class="form-control form-control-sm" accept=".png,.jpg,.jpeg"><?php if ($g['image_ref']) { ?><label class="small"><input type="checkbox" name="sig_remove[<?= $i; ?>]" value="1"> remove image</label><?php } ?></div>
<?php } ?></div><div class="dt-muted mt-1">Leave name and title empty to hide the second signature area.</div></div>
<?php if ($hasSkills) { ?>
<div class="dt-card"><h6>Which verified skills appear</h6><div class="row g-2">
    <div class="col-md-6"><label>Skills</label><?= $sel('skills_mode', ['confirmed' => 'All verified skills (verified, partially verified, workplace proven)', 'proven' => 'Workplace-proven skills only'], $w['skills_mode']); ?></div>
    <div class="col-md-3"><label>Minimum level</label><?= $sel('min_level', [1 => 'Basic', 2 => 'Intermediate', 3 => 'Advanced', 4 => 'Expert'], $w['min_level']); ?></div>
    <div class="col-md-3 d-flex align-items-end"><label class="small"><input type="checkbox" name="show_achievements" value="1"<?= (int) $w['show_achievements'] ? ' checked' : ''; ?>> show achievements</label></div>
</div><div class="dt-muted mt-1">Declared skills that are not verified never appear on any document.</div></div>
<?php } ?>
</fieldset>
<?php if ($can) { ?>
<div class="d-flex flex-wrap gap-2 mb-4">
    <button class="btn btn-primary btn-sm">Save working copy</button>
    <button class="btn btn-outline-secondary btn-sm" type="submit" formaction="preview.php?id=<?= (int) $t['id']; ?>" formtarget="pv">Preview these changes</button>
    <button class="btn btn-outline-secondary btn-sm" type="submit" formaction="preview.php?id=<?= (int) $t['id']; ?>&pdf=1" formtarget="_blank">PDF of these changes</button>
</div>
<?php } ?>
</form>
</div>
<div class="col-xl-6">
<div class="dt-card"><h6>Preview (sample data)</h6><iframe name="pv" src="preview.php?id=<?= (int) $t['id']; ?>" style="width:100%;height:<?= $w['orientation'] === 'L' ? '520' : '820'; ?>px;border:1px solid #E4E7EF;border-radius:8px;background:#fff"></iframe>
    <div class="dt-muted mt-1">The PDF is the exact issued layout; the on-screen preview is close to it.</div></div>
<div class="dt-card"><h6>Activation</h6>
    <div class="small mb-2">Status: <b><?= de_e($t['status']); ?></b><?= (int) $t['version'] ? ' · documents are issued with <b>v' . (int) $t['version'] . '</b>' : ' · never activated'; ?><?= $t['changed'] && (int) $t['version'] ? ' · <span class="text-warning">the working copy has changes not yet activated</span>' : ''; ?></div>
    <?php if ($can) { ?><form method="post" action="action.php" class="d-flex flex-wrap gap-2"><?= dt_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $t['id']; ?>">
        <?php if (($t['changed'] || $t['status'] !== 'Active') && $info['legal']) { ?><input name="legal_review" class="form-control form-control-sm" style="max-width:340px" maxlength="200" required placeholder="Legal review by (name, qualification, date)"><?php } ?>
        <?php if ($t['changed'] || $t['status'] !== 'Active') { ?><button name="do" value="activate" class="btn btn-success btn-sm" onclick="return confirm('Activate the working copy as a new version? New documents will use it; issued documents do not change.')"><?= $info['legal'] ? 'Approve (legal review done) & activate' : 'Activate'; ?></button><?php } ?>
        <?php if ($t['status'] === 'Active') { ?><button name="do" value="deactivate" class="btn btn-outline-danger btn-sm">Deactivate</button><?php } ?>
        <?php if ($t['status'] === 'Active' && !(int) $t['is_default']) { ?><button name="do" value="default" class="btn btn-outline-primary btn-sm">Make default for this type</button><?php } ?>
        <button name="do" value="duplicate" class="btn btn-outline-secondary btn-sm">Duplicate</button></form><?php } ?>
    <?php if ($hist) { ?><div class="dt-muted mt-2">Versions: <?php foreach ($hist as $h) { ?>v<?= (int) $h['version']; ?> (<?= $h['activated_at'] ? date('d M Y', strtotime($h['activated_at'])) : ''; ?><?= $h['names'] ? ', ' . de_e($h['names']) : ''; ?>) <?php } ?></div><?php } ?>
</div>
</div>
</div>
<script>function ins(t){var b=document.getElementById('body');var s=b.selectionStart||b.value.length;b.value=b.value.slice(0,s)+t+b.value.slice(b.selectionEnd||s);b.focus();b.selectionStart=b.selectionEnd=s+t.length;}</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>