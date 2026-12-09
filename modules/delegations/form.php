<?php
/**
 * NEW FILE: modules/delegations/form.php — DELEGATION REQUIREMENTS / CUSTOMER INFORMATION FORM of one service (Task 2.1–2.3).
 * Management builds, per service, the information and documents an RM Tasker needs: fields of 14 types, each with its
 * instructions, mandatory flag, default value, limits, options, allowed files and size, validation rule, display order,
 * and an optional condition on an earlier answer (e.g. Applicant: Individual / Company / Partnership → different fields).
 * View: delegations.view. Change: delegations.taskers (who manages services and Taskers). Every change is in the audit.
 * A field that was already answered is retired, not deleted, so past delegations keep what was given.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/dl_forms.php';
dl_require($conn, 'view');
dlf_ensure($conn);
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$p = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, product_name, item_type FROM products WHERE id = ' . $id));
if (!$p) { dl_go('offerings.php', 'error', 'Service not found.'); }
$can = dlc($conn, 'taskers');
$back = 'form.php?id=' . $id;
$all = dlf_fields($conn, $id, false);
$byId = []; foreach ($all as $f) { $byId[(int) $f['id']] = $f; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$can) { dl_go($back, 'error', 'Only people who manage services and RM Taskers can change this form.'); }
    if (!dl_csrf_ok()) { dl_go($back, 'error', 'The form expired. Please try again.'); }
    $act = (string) ($_POST['act'] ?? ''); $now = dl_now(); $u = dl_uid();
    if ($act === 'save') {
        $fid = (int) ($_POST['fid'] ?? 0); $old = $byId[$fid] ?? null;
        $g = function ($k, $n = 255) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
        $num = function ($k) use ($g) { $x = str_replace(',', '', $g($k, 20)); return $x === '' || !is_numeric($x) ? null : (float) $x; };
        $int = function ($k) use ($g) { $x = $g($k, 10); return $x === '' || !ctype_digit($x) ? null : (int) $x; };
        $label = $g('label', 200); $type = isset(DLF_TYPES[$g('type', 16)]) ? $g('type', 16) : 'text';
        $help = $g('help', 500) ?: null; $req = isset($_POST['required']) && $type !== 'heading' ? 1 : 0; $def = $g('default_value') ?: null;
        $minL = $int('min_len'); $maxL = $int('max_len'); $minN = $num('min_num'); $maxN = $num('max_num');
        $opts = implode("\n", array_slice(array_unique(dlf_lines($g('options', 4000))), 0, 60)) ?: null;
        $ft = implode(',', array_values(array_intersect(array_keys(DLF_FILE_EXT), array_map('strval', (array) ($_POST['file_types'] ?? []))))) ?: null;
        $mb = $num('max_mb'); $val = isset(DLF_VALIDATIONS[$g('validation', 16)]) ? $g('validation', 16) : 'none'; $pat = $g('pattern', 200) ?: null;
        $pk = $g('show_if_key', 40) ?: null; $pv = implode("\n", array_map('strval', (array) ($_POST['show_if_values'] ?? []))) ?: null;
        $so = trim((string) ($_POST['sort_order'] ?? '')) === '' ? ($old ? (int) $old['sort_order'] : ($all ? max(array_map('intval', array_column($all, 'sort_order'))) : 0) + 10) : (int) $_POST['sort_order'];
        $err = [];
        if ($label === '') { $err[] = 'Give the field a name.'; }
        if (in_array($type, ['select', 'multiselect', 'radio'], true) && count(dlf_lines((string) $opts)) < 2) { $err[] = 'Give at least two options (one per line).'; }
        if (in_array($type, ['file', 'id_document'], true)) { $ft = $ft ?: 'jpg,jpeg,png,pdf'; if ($mb !== null && ($mb <= 0 || $mb > 20)) { $err[] = 'The maximum file size is between 0.1 and 20 MB.'; } }
        if ($minL !== null && $maxL !== null && $minL > $maxL) { $err[] = 'The minimum number of characters is above the maximum.'; }
        if ($minN !== null && $maxN !== null && $minN > $maxN) { $err[] = 'The minimum value is above the maximum.'; }
        if ($val === 'regex' && $pat !== null && @preg_match('~^(?:' . str_replace('~', '\~', $pat) . ')$~u', '') === false) { $err[] = 'The custom pattern is not valid.'; }
        if ($pk) {
            $parent = null; foreach ($all as $f) { if ($f['fkey'] === $pk) { $parent = $f; } }
            if (!$parent || !in_array($parent['type'], DLF_CHOICE_TYPES, true)) { $err[] = 'A condition can only depend on a dropdown, radio, multiple-selection or checkbox field.'; }
            elseif ($old && $parent['fkey'] === $old['fkey']) { $err[] = 'A field cannot depend on itself.'; }
            elseif ((int) $parent['sort_order'] > $so || ((int) $parent['sort_order'] === $so && $old && (int) $parent['id'] > (int) $old['id'])) { $err[] = 'A field can only depend on a question that comes BEFORE it (give it a higher display order than "' . $parent['label'] . '").'; }
            elseif (!$pv) { $err[] = 'Choose the answer(s) of "' . $parent['label'] . '" that show this field.'; }
            elseif ($old) { // no loop: the parent may not (indirectly) depend on this field
                $chk = $parent; $guard = 0;
                while ($chk && $chk['show_if_key'] && $guard++ < 50) { if ($chk['show_if_key'] === $old['fkey']) { $err[] = 'This condition would make a loop.'; break; } $nx = null; foreach ($all as $f) { if ($f['fkey'] === $chk['show_if_key']) { $nx = $f; } } $chk = $nx; }
            }
        } else { $pv = null; }
        if ($err) { dl_go($back . ($fid ? '&field=' . $fid : '&new=1'), 'error', implode(' ', $err)); }
        if ($old) {
            $s = mysqli_prepare($conn, 'UPDATE dl_form_fields SET label = ?, type = ?, help = ?, required = ?, default_value = ?, min_len = ?, max_len = ?, min_num = ?, max_num = ?, options = ?, file_types = ?, max_mb = ?, validation = ?, pattern = ?, show_if_key = ?, show_if_values = ?, sort_order = ?, updated_by = ?, updated_at = ? WHERE id = ?');
            mysqli_stmt_bind_param($s, 'sssisiiddssdssssiisi', $label, $type, $help, $req, $def, $minL, $maxL, $minN, $maxN, $opts, $ft, $mb, $val, $pat, $pk, $pv, $so, $u, $now, $fid);
            mysqli_stmt_execute($s);
            $ch = []; foreach (['label' => $label, 'type' => $type, 'required' => $req, 'options' => $opts, 'show_if_key' => $pk, 'show_if_values' => $pv, 'sort_order' => $so] as $k => $nv) { if ((string) $old[$k] !== (string) $nv) { $ch[] = $k; } }
            dl_audit($conn, 'form_field', $fid, 'updated', $p['product_name'] . ': "' . $label . '"' . ($ch ? ' (' . implode(', ', $ch) . ')' : ''));
        } else {
            $base = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $label) ?: $label)), '_') ?: 'field';
            $base = substr($base, 0, 32); $key = $base; $i = 2; $keys = array_column($all, 'fkey');
            while (in_array($key, $keys, true)) { $key = $base . '_' . $i++; }
            $s = mysqli_prepare($conn, 'INSERT INTO dl_form_fields (product_id, fkey, label, type, help, required, default_value, min_len, max_len, min_num, max_num, options, file_types, max_mb, validation, pattern, show_if_key, show_if_values, sort_order, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'issssisiiddssdssssiis', $id, $key, $label, $type, $help, $req, $def, $minL, $maxL, $minN, $maxN, $opts, $ft, $mb, $val, $pat, $pk, $pv, $so, $u, $now);
            mysqli_stmt_execute($s); $fid = (int) mysqli_insert_id($conn);
            dl_audit($conn, 'form_field', $fid, 'created', $p['product_name'] . ': "' . $label . '" (' . DLF_TYPES[$type] . ($req ? ', mandatory' : '') . ($pk ? ', shown when ' . $pk . ' = ' . str_replace("\n", ' / ', (string) $pv) : '') . ')');
        }
        dl_go($back . '&field=' . $fid, 'success', 'Field saved.');
    }
    $fid = (int) ($_POST['fid'] ?? 0); $f = $byId[$fid] ?? null;
    if (in_array($act, ['up', 'down', 'retire', 'restore', 'delete'], true) && !$f) { dl_go($back, 'error', 'Field not found.'); }
    if ($act === 'up' || $act === 'down') {
        $act_list = array_values(array_filter($all, function ($x) { return $x['status'] === 'Active'; }));
        foreach ($act_list as $i => $x) { $act_list[$i]['sort_order'] = ($i + 1) * 10; }
        $pos = array_search($fid, array_map('intval', array_column($act_list, 'id')), true);
        $sw = $act === 'up' ? $pos - 1 : $pos + 1;
        if ($pos !== false && isset($act_list[$sw])) { [$act_list[$pos]['sort_order'], $act_list[$sw]['sort_order']] = [$act_list[$sw]['sort_order'], $act_list[$pos]['sort_order']]; }
        // a field never moves above the question it depends on
        $order = []; foreach ($act_list as $x) { $order[$x['fkey']] = (int) $x['sort_order']; }
        foreach ($act_list as $x) { if ($x['show_if_key'] && isset($order[$x['show_if_key']]) && $order[$x['show_if_key']] >= $order[$x['fkey']]) { dl_go($back . '&field=' . $fid, 'error', '"' . $x['label'] . '" depends on an earlier question and must stay below it.'); } }
        foreach ($act_list as $x) { mysqli_query($conn, 'UPDATE dl_form_fields SET sort_order = ' . (int) $x['sort_order'] . ' WHERE id = ' . (int) $x['id']); }
        dl_go($back . '&field=' . $fid, 'success', 'Order changed.');
    }
    if ($act === 'retire' || $act === 'restore') {
        if ($act === 'retire') { foreach ($all as $x) { if ($x['status'] === 'Active' && $x['show_if_key'] === $f['fkey']) { dl_go($back . '&field=' . $fid, 'error', '"' . $x['label'] . '" depends on this field: change or remove that condition first.'); } } }
        mysqli_query($conn, "UPDATE dl_form_fields SET status = '" . ($act === 'retire' ? 'Retired' : 'Active') . "', updated_by = " . (int) $u . ", updated_at = '" . $now . "' WHERE id = " . $fid);
        dl_audit($conn, 'form_field', $fid, $act === 'retire' ? 'retired' : 'restored', $p['product_name'] . ': "' . $f['label'] . '"');
        dl_go($back, 'success', $act === 'retire' ? 'Field removed from the form (answers already given are kept).' : 'Field back on the form.');
    }
    if ($act === 'delete') {
        $used = (int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM dl_form_answers WHERE field_id = ' . $fid))[0];
        if ($used) { dl_go($back . '&field=' . $fid, 'error', 'This field was already answered on ' . $used . ' delegation(s): remove it from the form instead (the answers are kept).'); }
        foreach ($all as $x) { if ($x['show_if_key'] === $f['fkey']) { dl_go($back . '&field=' . $fid, 'error', '"' . $x['label'] . '" depends on this field.'); } }
        mysqli_query($conn, 'DELETE FROM dl_form_fields WHERE id = ' . $fid);
        dl_audit($conn, 'form_field', $fid, 'deleted', $p['product_name'] . ': "' . $f['label'] . '" (never answered)');
        dl_go($back, 'success', 'Field deleted.');
    }
    if ($act === 'copy') {
        $src = (int) ($_POST['from'] ?? 0);
        if (array_filter($all, function ($x) { return $x['status'] === 'Active'; })) { dl_go($back, 'error', 'Copy is only for a service without a form yet.'); }
        $n = 0;
        foreach (dlf_fields($conn, $src) as $x) {
            $s = mysqli_prepare($conn, 'INSERT INTO dl_form_fields (product_id, fkey, label, type, help, required, default_value, min_len, max_len, min_num, max_num, options, file_types, max_mb, validation, pattern, show_if_key, show_if_values, sort_order, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'issssisiiddssdssssiis', $id, $x['fkey'], $x['label'], $x['type'], $x['help'], $x['required'], $x['default_value'], $x['min_len'], $x['max_len'], $x['min_num'], $x['max_num'], $x['options'], $x['file_types'], $x['max_mb'], $x['validation'], $x['pattern'], $x['show_if_key'], $x['show_if_values'], $x['sort_order'], $u, $now);
            mysqli_stmt_execute($s); $n++;
        }
        dl_audit($conn, 'form', $id, 'copied', $p['product_name'] . ': ' . $n . ' field(s) copied from product #' . $src);
        dl_go($back, 'success', $n . ' field(s) copied. Adjust them for this service.');
    }
    dl_go($back, 'error', 'Unknown action.');
}

$active = array_values(array_filter($all, function ($x) { return $x['status'] === 'Active'; }));
$lblOf = array_column($all, 'label', 'fkey');
$sel = (int) ($_GET['field'] ?? 0); $cur = $byId[$sel] ?? null; $new = isset($_GET['new']);
$answered = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT a.field_id, COUNT(*) n FROM dl_form_answers a JOIN dl_form_fields f ON f.id = a.field_id WHERE f.product_id = ' . $id . ' GROUP BY a.field_id'), MYSQLI_ASSOC) as $r) { $answered[(int) $r['field_id']] = (int) $r['n']; }
$others = $can && !$active ? mysqli_fetch_all(mysqli_query($conn, "SELECT p.id, p.product_name, COUNT(*) n FROM dl_form_fields f JOIN products p ON p.id = f.product_id WHERE f.status = 'Active' AND f.product_id <> $id GROUP BY p.id, p.product_name ORDER BY p.product_name"), MYSQLI_ASSOC) : [];
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
dl_tabs($conn, 'offerings.php', 'Customer information form', '<a href="offering.php?id=' . $id . '" class="btn btn-outline-secondary btn-sm">Back to the service</a>');
?>
<div class="small text-muted mb-2"><b><?= dl_e($p['product_name']); ?></b> · what the employee fills when delegating this service, so the RM Tasker has everything without asking again. Fields marked * are mandatory. A field with a condition appears only for the answers chosen.</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . dl_e($_GET[$k]) . '</div>'; } } ?>
<div class="row g-3">
<div class="col-lg-7">
<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0">
    <div class="d-flex align-items-center p-2"><span class="small fw-semibold">Fields (<?= count($active); ?>)</span><?php if ($can) { ?><a href="<?= $back; ?>&new=1" class="btn btn-primary btn-sm py-0 ms-auto"><i class="bi bi-plus"></i> Add a field</a><?php } ?></div>
    <table class="table table-sm dl-tbl mb-0" data-no-export><tr class="table-light"><th class="ps-2">#</th><th>Field</th><th>Type</th><th>Shown</th><th></th></tr>
    <?php foreach ($all as $i => $f) { $ret = $f['status'] !== 'Active'; ?>
    <tr class="<?= $sel === (int) $f['id'] ? 'table-active' : ''; ?>" style="<?= $ret ? 'opacity:.55' : ''; ?>">
        <td class="ps-2 text-muted"><?= (int) $f['sort_order']; ?></td>
        <td><a href="<?= $back; ?>&field=<?= (int) $f['id']; ?>"><?= dl_e($f['label']); ?></a><?= (int) $f['required'] ? ' <span class="text-danger">*</span>' : ''; ?><?= $ret ? ' <span class="dl-st">removed</span>' : ''; ?><?= isset($answered[(int) $f['id']]) ? ' <span class="text-muted" style="font-size:11px">· answered ' . $answered[(int) $f['id']] . '×</span>' : ''; ?></td>
        <td class="small"><?= dl_e(DLF_TYPES[$f['type']] ?? $f['type']); ?></td>
        <td class="small"><?= $f['show_if_key'] ? 'when <b>' . dl_e($lblOf[$f['show_if_key']] ?? $f['show_if_key']) . '</b> = ' . dl_e(implode(' / ', $f['show_vals'])) : 'always'; ?></td>
        <td class="text-end text-nowrap"><?php if ($can && !$ret) { ?><form method="post" class="d-inline"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="fid" value="<?= (int) $f['id']; ?>"><button name="act" value="up" class="btn btn-link btn-sm p-0" title="Move up">▲</button> <button name="act" value="down" class="btn btn-link btn-sm p-0" title="Move down">▼</button></form><?php } ?></td></tr>
    <?php } ?>
    <?php if (!$all) { ?><tr><td colspan="5" class="text-center text-muted py-3">No form yet: the employee only gives the work instructions.<?= $can ? ' Add the first field, or copy the form of another service.' : ''; ?></td></tr><?php } ?>
    </table></div></div>
<?php if ($others) { ?><form method="post" class="d-flex gap-1 mb-3 small" style="max-width:520px"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="act" value="copy"><select name="from" class="form-select form-select-sm"><?php foreach ($others as $o) { ?><option value="<?= (int) $o['id']; ?>"><?= dl_e($o['product_name']); ?> (<?= (int) $o['n']; ?> fields)</option><?php } ?></select><button class="btn btn-outline-secondary btn-sm text-nowrap">Copy this form</button></form><?php } ?>
<?php if ($active) { ?>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="small fw-semibold mb-2">Preview — what the employee sees (try the conditions)</div>
<form onsubmit="return false" enctype="multipart/form-data"><?= dlf_render_form($active, dlf_defaults($active, ['name' => 'Customer name', 'phone' => '0788000000', 'email' => 'customer@example.com'])); ?></form></div></div>
<?php } ?>
</div>
<div class="col-lg-5">
<?php if ($can && ($cur || $new)) {
    $c = $cur ?: ['id' => 0, 'label' => '', 'type' => 'text', 'help' => '', 'required' => 0, 'default_value' => '', 'min_len' => '', 'max_len' => '', 'min_num' => '', 'max_num' => '', 'options' => '', 'opts' => [], 'file_types' => 'jpg,jpeg,png,pdf', 'max_mb' => 5, 'validation' => 'none', 'pattern' => '', 'show_if_key' => '', 'show_vals' => [], 'sort_order' => '', 'fkey' => ''];
    $parents = array_values(array_filter($active, function ($x) use ($c) { return in_array($x['type'], DLF_CHOICE_TYPES, true) && $x['fkey'] !== $c['fkey']; }));
    $pOpts = []; foreach ($parents as $x) { $pOpts[$x['fkey']] = dlf_options($x); }
    $fts = array_filter(array_map('trim', explode(',', (string) $c['file_types']))); ?>
<div class="card border-0 shadow-sm"><div class="card-body">
<h6 class="mb-2"><?= $cur ? 'Field: ' . dl_e($cur['label']) : 'New field'; ?></h6>
<form method="post" class="row g-2 small" id="fb"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="act" value="save"><input type="hidden" name="fid" value="<?= (int) $c['id']; ?>">
    <div class="col-8"><label class="form-label mb-0">Field name (question)</label><input name="label" maxlength="200" required class="form-control form-control-sm" value="<?= dl_e($c['label']); ?>" placeholder="e.g. Type of applicant"></div>
    <div class="col-4"><label class="form-label mb-0">Display order</label><input name="sort_order" type="number" class="form-control form-control-sm" value="<?= dl_e($c['sort_order']); ?>" placeholder="auto"></div>
    <div class="col-8"><label class="form-label mb-0">Type</label><select name="type" id="fbType" class="form-select form-select-sm"><?php foreach (DLF_TYPES as $k => $l) { ?><option value="<?= $k; ?>" <?= $c['type'] === $k ? 'selected' : ''; ?>><?= dl_e($l); ?></option><?php } ?></select></div>
    <div class="col-4 d-flex align-items-end"><label><input type="checkbox" name="required" <?= (int) $c['required'] ? 'checked' : ''; ?>> Mandatory</label></div>
    <div class="col-12"><label class="form-label mb-0">Description / instructions</label><input name="help" maxlength="500" class="form-control form-control-sm" value="<?= dl_e($c['help']); ?>"></div>
    <div class="col-12 fb-t" data-t="select multiselect radio id_document"><label class="form-label mb-0">Options (one per line)<span class="fb-t" data-t="id_document"> — document types accepted (empty = all usual documents)</span></label><textarea name="options" rows="4" class="form-control form-control-sm"><?= dl_e($c['options']); ?></textarea></div>
    <div class="col-12 fb-t" data-t="text textarea number date select radio checkbox phone email multiselect"><label class="form-label mb-0">Default value <span class="text-muted">(may use <?= dl_e(implode(' ', array_keys(DLF_DEFAULT_TOKENS))); ?>)</span></label><input name="default_value" class="form-control form-control-sm" value="<?= dl_e($c['default_value']); ?>"></div>
    <div class="col-6 fb-t" data-t="text textarea id_document"><label class="form-label mb-0">Min. characters</label><input name="min_len" class="form-control form-control-sm" value="<?= dl_e($c['min_len']); ?>"></div>
    <div class="col-6 fb-t" data-t="text textarea id_document"><label class="form-label mb-0">Max. characters</label><input name="max_len" class="form-control form-control-sm" value="<?= dl_e($c['max_len']); ?>"></div>
    <div class="col-6 fb-t" data-t="number date"><label class="form-label mb-0">Minimum <span class="fb-t text-muted" data-t="date">(days from today, e.g. 0)</span></label><input name="min_num" class="form-control form-control-sm" value="<?= dl_e($c['min_num'] !== null && $c['min_num'] !== '' ? rtrim(rtrim((string) $c['min_num'], '0'), '.') : ''); ?>"></div>
    <div class="col-6 fb-t" data-t="number date"><label class="form-label mb-0">Maximum <span class="fb-t text-muted" data-t="date">(days from today)</span></label><input name="max_num" class="form-control form-control-sm" value="<?= dl_e($c['max_num'] !== null && $c['max_num'] !== '' ? rtrim(rtrim((string) $c['max_num'], '0'), '.') : ''); ?>"></div>
    <div class="col-8 fb-t" data-t="file id_document"><label class="form-label mb-0 d-block">Allowed files</label><?php foreach (array_keys(DLF_FILE_EXT) as $x) { ?><label class="me-2"><input type="checkbox" name="file_types[]" value="<?= $x; ?>" <?= in_array($x, $fts, true) ? 'checked' : ''; ?>> <?= strtoupper($x); ?></label><?php } ?></div>
    <div class="col-4 fb-t" data-t="file id_document"><label class="form-label mb-0">Max. size (MB)</label><input name="max_mb" class="form-control form-control-sm" value="<?= dl_e($c['max_mb'] ?: 5); ?>"></div>
    <div class="col-7 fb-t" data-t="text textarea id_document"><label class="form-label mb-0">Validation rule</label><select name="validation" class="form-select form-select-sm"><?php foreach (DLF_VALIDATIONS as $k => $l) { ?><option value="<?= $k; ?>" <?= $c['validation'] === $k ? 'selected' : ''; ?>><?= dl_e($l); ?></option><?php } ?></select></div>
    <div class="col-5 fb-t" data-t="text textarea id_document"><label class="form-label mb-0">Custom pattern</label><input name="pattern" class="form-control form-control-sm" value="<?= dl_e($c['pattern']); ?>" placeholder="e.g. [A-Z]{2}\d{6}"></div>
    <div class="col-12 border rounded p-2" style="background:#F8F9FD"><label class="form-label mb-0">Show this field only when…</label>
        <select name="show_if_key" id="fbParent" class="form-select form-select-sm mb-1"><option value="">— always show —</option><?php foreach ($parents as $x) { ?><option value="<?= dl_e($x['fkey']); ?>" <?= $c['show_if_key'] === $x['fkey'] ? 'selected' : ''; ?>><?= dl_e($x['label']); ?></option><?php } ?></select>
        <div id="fbVals" class="d-flex flex-wrap gap-2"></div>
        <div class="text-muted" style="font-size:11px">…the answer is one of the ticked options. The question must come before this field.</div></div>
    <div class="col-12 d-flex gap-1"><button class="btn btn-primary btn-sm">Save</button><a href="<?= $back; ?>" class="btn btn-outline-secondary btn-sm">Close</a></div>
</form>
<?php if ($cur) { ?><form method="post" class="d-flex gap-1 mt-2"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="fid" value="<?= (int) $cur['id']; ?>">
    <?php if ($cur['status'] === 'Active') { ?><button name="act" value="retire" class="btn btn-outline-warning btn-sm">Remove from the form</button><?php } else { ?><button name="act" value="restore" class="btn btn-outline-success btn-sm">Put back on the form</button><?php } ?>
    <?php if (empty($answered[(int) $cur['id']])) { ?><button name="act" value="delete" class="btn btn-outline-danger btn-sm" onclick="return confirm('Delete this field?')">Delete</button><?php } ?></form><?php } ?>
</div></div>
<script>
(function () {
  var T = document.getElementById('fbType'), P = document.getElementById('fbParent'), V = document.getElementById('fbVals'), opts = <?= json_encode($pOpts); ?>, cur = <?= json_encode(array_values($c['show_vals'])); ?>;
  function types() { document.querySelectorAll('#fb .fb-t').forEach(function (e) { e.style.display = e.dataset.t.split(' ').indexOf(T.value) >= 0 ? '' : 'none'; }); }
  function vals() { V.innerHTML = ''; (opts[P.value] || []).forEach(function (o) { var l = document.createElement('label'); l.innerHTML = '<input type="checkbox" name="show_if_values[]"> '; l.firstChild.value = o; l.firstChild.checked = cur.indexOf(o) >= 0; l.appendChild(document.createTextNode(o)); V.appendChild(l); }); }
  T.addEventListener('change', types); P.addEventListener('change', function () { cur = []; vals(); }); types(); vals();
})();
</script>
<?php } else { ?>
<div class="small text-muted">Field types: <?= dl_e(implode(', ', array_slice(DLF_TYPES, 0, 13))); ?>. Examples: for a business registration, a radio "Type of applicant" (Individual / Company / Partnership), then fields shown only for a Company (RDB certificate, TIN) or for an Individual (National ID). For a minor, a field "Parent's ID" shown when "Applicant category" is Minor.</div>
<?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>