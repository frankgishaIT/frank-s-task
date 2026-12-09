<?php
/** NEW FILE: modules/skillbank/cert_categories.php — award categories (management-defined), their automatic rule, approval and template; competency-certificate settings. */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_certs.php';
sb_require($conn, 'certificates');
sbc_ensure($conn);
$cats = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sb_award_categories ORDER BY is_active DESC, name'), MYSQLI_ASSOC);
$tpls = mysqli_fetch_all(mysqli_query($conn, "SELECT id, name, status FROM doc_templates WHERE doc_type = 'recognition' ORDER BY name"), MYSQLI_ASSOC);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'certificates.php', 'Award categories', 'Recognition categories, how winners are selected, and whether management approval is required');
$row = function (array $c, array $tpls) {
    $f = function ($n, $opts, $cur) { $o = '<select name="' . $n . '" class="form-select form-select-sm">'; foreach ($opts as $k => $l) { $o .= '<option value="' . sb_e($k) . '"' . ((string) $cur === (string) $k ? ' selected' : '') . '>' . sb_e($l) . '</option>'; } return $o . '</select>'; };
    $tp = ['' => 'Default recognition template']; foreach ($tpls as $t) { $tp[$t['id']] = $t['name'] . ($t['status'] !== 'Active' ? ' (' . $t['status'] . ')' : ''); }
    return '<div class="row g-2 align-items-end"><div class="col-md-3"><label>Name *</label><input name="name" class="form-control" maxlength="120" required value="' . sb_e($c['name'] ?? '') . '"></div>'
        . '<div class="col-md-2"><label>Automatic</label>' . $f('frequency', ['none' => 'No (manual)', 'monthly' => 'Every month', 'yearly' => 'Every year'], $c['frequency'] ?? 'none') . '</div>'
        . '<div class="col-md-3"><label>Selection rule</label>' . $f('rule', SBC_RULES, $c['rule'] ?? 'manual') . '</div>'
        . '<div class="col-md-1"><label>Min. score</label><input type="number" step="0.1" min="0" max="120" name="min_score" class="form-control" value="' . sb_e($c['min_score'] ?? 80) . '"></div>'
        . '<div class="col-md-3"><label>Template</label>' . $f('template_id', $tp, $c['template_id'] ?? '') . '</div>'
        . '<div class="col-md-6"><label>Description</label><input name="description" class="form-control" maxlength="300" value="' . sb_e($c['description'] ?? '') . '"></div>'
        . '<div class="col-md-6 d-flex gap-3 align-items-center"><label class="small"><input type="checkbox" name="requires_approval" value="1"' . (!isset($c['id']) || (int) $c['requires_approval'] ? ' checked' : '') . '> management approval before issuing</label>'
        . (isset($c['id']) ? '<label class="small"><input type="checkbox" name="is_active" value="1"' . ((int) $c['is_active'] ? ' checked' : '') . '> active</label>' : '') . '<button class="btn btn-primary btn-sm ms-auto">Save</button></div></div>';
};
?>
<div class="mb-2"><a href="certificates.php" class="small text-decoration-none">← Certificates</a></div>
<?php foreach ($cats as $c) { ?>
<div class="sb-card <?= (int) $c['is_active'] ? '' : 'opacity-50'; ?>"><form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cert_category"><input type="hidden" name="id" value="<?= (int) $c['id']; ?>"><?= $row($c, $tpls); ?></form></div>
<?php } ?>
<div class="sb-card"><h6>New category</h6><form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cert_category"><?= $row([], $tpls); ?></form></div>
<div class="sb-card"><h6>Monthly competency certificates</h6>
<form method="post" action="action.php" class="sb-form d-flex flex-wrap gap-3 align-items-center"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cert_settings">
    <label class="small"><input type="checkbox" name="competency_auto" value="1"<?= sb_setting($conn, 'cert_competency_auto') === '1' ? ' checked' : ''; ?>> prepare automatically each month for every employee with verified skills</label>
    <label class="small"><input type="checkbox" name="competency_approval" value="1"<?= sb_setting($conn, 'cert_competency_approval') === '1' ? ' checked' : ''; ?>> require management approval</label>
    <label class="small">Signatory name ({signatory}) <input name="signatory" class="form-control form-control-sm d-inline-block" style="width:220px" value="<?= sb_e(sb_setting($conn, 'cert_signatory')); ?>"></label>
    <?php // NEW (Task 9): which existing template each SkillBank document uses by default (any active template; nothing is replaced)
    foreach (['competency' => 'Competency certificate', 'recommendation' => 'Employment recommendation', 'skill_verification' => 'Skill verification statement', 'assessment_form' => 'Skill assessment record'] as $tt => $tl) { $opts = sbc_templates($conn, $tt); $cur = (int) (sb_setting($conn, 'tpl_' . $tt) ?? 0); ?>
    <label class="small"><?= sb_e($tl); ?> template <select name="tpl_<?= $tt; ?>" class="form-select form-select-sm d-inline-block" style="width:230px"><option value="0">Usual active template</option><?php foreach ($opts as $k => $n) { ?><option value="<?= $k; ?>" <?= $k === $cur ? 'selected' : ''; ?>><?= sb_e($n); ?></option><?php } ?></select></label>
    <?php } ?>
    <button class="btn btn-primary btn-sm">Save</button></form></div>
<div class="sb-card sb-legend">Rules are transparent: "Best Employee ranking" is the KPI ranking shown on the Dashboard (approved KPI results; ties share the award);
    "Highest monthly performance score" and "Highest yearly average" use the employees' monthly performance reports. The minimum score must be reached, otherwise nobody is awarded that period.
    Automatic certificates are prepared after the month (yearly: in the first quarter, for the past year).</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>