<?php
/**
 * NEW FILE: portal/tasker_suggest.php — "Suggest a Service" (Task 4.1). The RM Tasker tells RISE MOTIVE about a service it
 * can provide, with its price range. Management reviews it; nothing becomes an official RISE MOTIVE service without approval.
 * The Tasker sees each suggestion's status and messages, answers requests for information, and may withdraw a suggestion.
 * Only this Tasker's own suggestions are shown. (Separate from My Skills = RM SkillBank, which RISE MOTIVE verifies.)
 */
require_once __DIR__ . '/../includes/portal_helpers.php';
require_once __DIR__ . '/../includes/portal_layout.php';
$conn = portal_boot();
require_once __DIR__ . '/../includes/dl_portal.php';
require_once __DIR__ . '/../includes/dl_suggestions.php';
require_once __DIR__ . '/../includes/category_helpers.php';
$t = dlp_require($conn);
$pid = (int) $t['id'];
dls_ensure($conn);
$e = 'portal_e';
$go = function ($type, $msg, $id = 0) { header('Location: tasker_suggest.php?' . ($id ? 'id=' . (int) $id . '&' : '') . $type . '=' . urlencode($msg)); exit; };
$mine = function ($id) use ($conn, $pid) { $s = dls_get($conn, (int) $id); return $s && (int) $s['party_id'] === $pid ? $s : null; };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!portal_csrf_ok()) { $go('error', 'Your session expired. Please try again.'); }
    $act = (string) ($_POST['act'] ?? '');
    if ($act === 'save') {
        $id = (int) ($_POST['id'] ?? 0); $sg = $id ? $mine($id) : null;
        if ($id && (!$sg || !in_array($sg['status'], ['Submitted', 'Needs Information'], true))) { $go('error', 'This suggestion can no longer be changed.', $id); }
        if (!$id) {
            $recent = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM dl_suggestions WHERE party_id = $pid AND created_at > '" . date('Y-m-d H:i:s', time() - 86400) . "'"))[0];
            if ($recent >= 10) { $go('error', 'You sent 10 suggestions today. Please continue tomorrow.'); }
        }
        [$v, $err] = dls_from_post($_POST);
        if ($err) { $_SESSION['dls_form'] = $_POST; $go('error', implode(' ', $err), $id); }
        $sid = dls_save($conn, $t, $v, $id ?: null);
        if (!empty($_POST['message']) && $id) { dls_event($conn, $sid, 'tasker', null, 'message', mb_substr(trim((string) $_POST['message']), 0, 1000)); }
        [$nf, $ferr] = dls_files($conn, $sid, 'files', 'tasker', null);
        unset($_SESSION['dls_form']);
        $go('success', ($id ? 'Suggestion updated and sent again for review.' : 'Thank you! Your suggestion was sent to RISE MOTIVE for review.') . ($ferr ? ' ' . $ferr : ''), $sid);
    }
    if ($act === 'message' && ($sg = $mine($_POST['id'] ?? 0))) {
        $m = mb_substr(trim((string) ($_POST['message'] ?? '')), 0, 1000);
        if ($m === '' && empty($_FILES['files']['name'][0])) { $go('error', 'Write a message or attach a file.', $sg['id']); }
        if ($m !== '') { dls_event($conn, (int) $sg['id'], 'tasker', null, 'message', $m); }
        [, $ferr] = dls_files($conn, (int) $sg['id'], 'files', 'tasker', null);
        $go($ferr ? 'error' : 'success', $ferr ?: 'Message sent to RISE MOTIVE.', $sg['id']);
    }
    if ($act === 'withdraw' && ($sg = $mine($_POST['id'] ?? 0))) {
        if (!in_array($sg['status'], DLS_OPEN, true)) { $go('error', 'This suggestion was already decided.', $sg['id']); }
        mysqli_query($conn, "UPDATE dl_suggestions SET status = 'Withdrawn', updated_at = '" . date('Y-m-d H:i:s') . "' WHERE id = " . (int) $sg['id']);
        dls_event($conn, (int) $sg['id'], 'tasker', null, 'withdrawn', mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 300) ?: null);
        $go('success', 'Suggestion withdrawn.', $sg['id']);
    }
    $go('error', 'Unknown action.');
}
if (isset($_GET['file'])) { // a file of my own suggestion
    $ev = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT e.file_ref, e.file_name FROM dl_suggestion_events e JOIN dl_suggestions s ON s.id = e.suggestion_id WHERE e.id = ' . (int) $_GET['file'] . " AND s.party_id = $pid AND e.file_ref IS NOT NULL"));
    if (!$ev) { http_response_code(404); exit('File not found.'); }
    require_once __DIR__ . '/../includes/evidence_store.php';
    evidence_output($conn, $ev['file_ref'], $ev['file_name']);
}
$list = mysqli_fetch_all(mysqli_query($conn, "SELECT s.*, p.product_name FROM dl_suggestions s LEFT JOIN products p ON p.id = s.product_id WHERE s.party_id = $pid ORDER BY s.id DESC"), MYSQLI_ASSOC);
$cur = isset($_GET['id']) ? $mine($_GET['id']) : null;
$new = isset($_GET['new']) || (!$list && !$cur);
$cats = []; try { category_ensure($conn); $cats = categories_active($conn, 'service'); } catch (Throwable $ex) { $cats = []; }
$f = $_SESSION['dls_form'] ?? ($cur ?: []); unset($_SESSION['dls_form']);
$editable = $new || ($cur && in_array($cur['status'], ['Submitted', 'Needs Information'], true) && isset($_GET['edit']));
dlp_header('Suggest a Service', $t);
portal_alerts();
?>
<h1 class="mb-1">Suggest a Service</h1>
<p class="small text-muted">Tell RISE MOTIVE about a service you can provide and at what price. Management reviews each suggestion before it becomes a RISE MOTIVE service. (Your verified skills are under <a href="tasker_skills.php">My Skills</a>.)</p>
<div class="row g-3">
<div class="col-lg-5">
    <a href="?new=1" class="btn btn-primary btn-sm mb-2"><i class="bi bi-plus"></i> New suggestion</a>
    <div class="list-group mb-3">
    <?php foreach ($list as $s) { ?>
        <a href="?id=<?= (int) $s['id']; ?>" class="list-group-item list-group-item-action <?= $cur && (int) $cur['id'] === (int) $s['id'] ? 'active' : ''; ?>">
            <div class="d-flex justify-content-between gap-2"><b class="small"><?= $e($s['name']); ?></b><?= dls_pill($s['status']); ?></div>
            <div class="small <?= $cur && (int) $cur['id'] === (int) $s['id'] ? '' : 'text-muted'; ?>"><?= $e($s['ref']); ?> · <?= $e($s['currency']); ?> <?= number_format((float) $s['min_price']); ?>–<?= number_format((float) $s['max_price']); ?><?= $s['product_name'] ? ' · ' . $e($s['product_name']) : ''; ?></div></a>
    <?php } ?>
    <?php if (!$list) { ?><div class="small text-muted">No suggestion yet.</div><?php } ?>
    </div>
</div>
<div class="col-lg-7">
<?php if ($editable) { ?>
<div class="card"><div class="card-body">
<h2><?= $cur ? 'Update ' . $e($cur['ref']) : 'New service suggestion'; ?></h2>
<form method="post" enctype="multipart/form-data" class="row g-2 small"><?= portal_csrf_field(); ?><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?= $cur ? (int) $cur['id'] : 0; ?>">
    <div class="col-md-7"><label class="form-label mb-0">Service name *</label><input name="name" maxlength="150" required class="form-control form-control-sm" value="<?= $e($f['name'] ?? ''); ?>"></div>
    <div class="col-md-5"><label class="form-label mb-0">Category</label><input name="category" list="dlsCats" maxlength="100" class="form-control form-control-sm" value="<?= $e($f['category'] ?? ''); ?>"><datalist id="dlsCats"><?php foreach ($cats as $c) { ?><option value="<?= $e(is_array($c) ? ($c['name'] ?? '') : $c); ?>"><?php } ?></datalist></div>
    <div class="col-12"><label class="form-label mb-0">Description *</label><textarea name="description" rows="3" required class="form-control form-control-sm"><?= $e($f['description'] ?? ''); ?></textarea></div>
    <div class="col-12"><label class="form-label mb-0">Location / geographical coverage *</label><input name="coverage" maxlength="255" required class="form-control form-control-sm" placeholder="e.g. Kigali (all districts), Huye, remote / online" value="<?= $e($f['coverage'] ?? ''); ?>"></div>
    <div class="col-4"><label class="form-label mb-0">Minimum price *</label><input name="min_price" inputmode="decimal" required class="form-control form-control-sm" value="<?= $e(isset($f['min_price']) && $f['min_price'] !== '' ? rtrim(rtrim((string) $f['min_price'], '0'), '.') : ''); ?>"></div>
    <div class="col-4"><label class="form-label mb-0">Maximum price *</label><input name="max_price" inputmode="decimal" required class="form-control form-control-sm" value="<?= $e(isset($f['max_price']) && $f['max_price'] !== '' ? rtrim(rtrim((string) $f['max_price'], '0'), '.') : ''); ?>"></div>
    <div class="col-4"><label class="form-label mb-0">Currency</label><select name="currency" class="form-select form-select-sm"><?php foreach (DLS_CURRENCIES as $c) { ?><option <?= ($f['currency'] ?? 'RWF') === $c ? 'selected' : ''; ?>><?= $c; ?></option><?php } ?></select></div>
    <div class="col-12"><label class="form-label mb-0">Estimated completion time *</label><input name="est_time" maxlength="80" required class="form-control form-control-sm" placeholder="e.g. 2 hours, 3 working days" value="<?= $e($f['est_time'] ?? ''); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Customer information you need</label><textarea name="customer_info" rows="2" class="form-control form-control-sm" placeholder="e.g. full name, ID number, business name"><?= $e($f['customer_info'] ?? ''); ?></textarea></div>
    <div class="col-md-6"><label class="form-label mb-0">Documents you need</label><textarea name="documents" rows="2" class="form-control form-control-sm" placeholder="e.g. copy of ID, RDB certificate"><?= $e($f['documents'] ?? ''); ?></textarea></div>
    <div class="col-12"><label class="form-label mb-0">Relevant experience</label><textarea name="experience" rows="2" class="form-control form-control-sm"><?= $e($f['experience'] ?? ''); ?></textarea></div>
    <div class="col-12"><label class="form-label mb-0">Supporting information</label><textarea name="supporting" rows="2" class="form-control form-control-sm" placeholder="Licences, references, demand you see in the market…"><?= $e($f['supporting'] ?? ''); ?></textarea></div>
    <div class="col-12"><label class="form-label mb-0">Supporting files (PDF, JPG, PNG · up to 3, 5 MB each)</label><input type="file" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png" class="form-control form-control-sm"></div>
    <?php if ($cur) { ?><div class="col-12"><label class="form-label mb-0">Message to RISE MOTIVE (what you changed)</label><input name="message" maxlength="1000" class="form-control form-control-sm"></div><?php } ?>
    <div class="col-12"><button class="btn btn-success btn-sm"><?= $cur ? 'Send again for review' : 'Send for review'; ?></button></div>
</form></div></div>
<?php } elseif ($cur) { $ev = dls_events($conn, (int) $cur['id']); ?>
<div class="card"><div class="card-body small">
    <div class="d-flex justify-content-between gap-2"><h2 class="mb-1"><?= $e($cur['name']); ?></h2><?= dls_pill($cur['status']); ?></div>
    <div class="text-muted mb-2"><?= $e($cur['ref']); ?> · sent <?= $e(date('d M Y', strtotime($cur['created_at']))); ?><?= $cur['category'] ? ' · ' . $e($cur['category']) : ''; ?></div>
    <?php if ($cur['status'] === 'Needs Information') { ?><div class="alert alert-warning py-2">RISE MOTIVE needs more information: <b><?= $e($cur['decision_note']); ?></b><br><a href="?id=<?= (int) $cur['id']; ?>&edit=1">Update the suggestion</a> or reply below.</div><?php } ?>
    <?php if (in_array($cur['status'], ['Approved', 'Linked', 'Declined'], true)) { ?><div class="alert alert-<?= $cur['status'] === 'Declined' ? 'secondary' : 'success'; ?> py-2"><?= $e(DLS_LABELS[$cur['status']] ?? $cur['status']); ?><?= $cur['product_name'] ? ': <b>' . $e($cur['product_name']) . '</b>' : ''; ?><?= $cur['decision_note'] ? '<br>' . $e($cur['decision_note']) : ''; ?><?= $cur['offering_id'] ? '<br>You are registered as a provider of this service.' : ''; ?></div><?php } ?>
    <table class="table table-sm mb-2"><?php foreach (['Description' => $cur['description'], 'Coverage' => $cur['coverage'], 'Price' => $cur['currency'] . ' ' . number_format((float) $cur['min_price']) . ' – ' . number_format((float) $cur['max_price']), 'Completion time' => $cur['est_time'], 'Customer information' => $cur['customer_info'], 'Documents' => $cur['documents'], 'Experience' => $cur['experience'], 'Supporting information' => $cur['supporting']] as $k => $v) { if ($v === null || $v === '') { continue; } ?><tr><td class="text-muted" style="width:32%"><?= $k; ?></td><td><?= nl2br($e($v)); ?></td></tr><?php } ?></table>
    <div class="fw-semibold">History</div>
    <?php foreach ($ev as $x) { ?><div class="border-top py-1"><span class="text-muted"><?= $e(date('d M Y H:i', strtotime($x['created_at']))); ?> · <?= $x['actor'] === 'tasker' ? 'You' : 'RISE MOTIVE'; ?>:</span> <?= $x['file_ref'] ? '<a href="?file=' . (int) $x['id'] . '" target="_blank"><i class="bi bi-paperclip"></i> ' . $e($x['file_name']) . '</a>' : $e(str_replace('_', ' ', $x['action'])) . ($x['note'] ? ' — ' . $e($x['note']) : ''); ?></div><?php } ?>
    <?php if (in_array($cur['status'], DLS_OPEN, true)) { ?>
    <form method="post" enctype="multipart/form-data" class="mt-2 border-top pt-2"><?= portal_csrf_field(); ?><input type="hidden" name="act" value="message"><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>">
        <textarea name="message" rows="2" class="form-control form-control-sm mb-1" placeholder="Message to RISE MOTIVE"></textarea><input type="file" name="files[]" multiple accept=".pdf,.jpg,.jpeg,.png" class="form-control form-control-sm mb-1">
        <button class="btn btn-outline-primary btn-sm">Send</button> <?php if (in_array($cur['status'], ['Submitted', 'Needs Information'], true)) { ?><a href="?id=<?= (int) $cur['id']; ?>&edit=1" class="btn btn-outline-secondary btn-sm">Edit the suggestion</a><?php } ?></form>
    <form method="post" class="mt-2" onsubmit="return confirm('Withdraw this suggestion?')"><?= portal_csrf_field(); ?><input type="hidden" name="act" value="withdraw"><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><button class="btn btn-link btn-sm text-danger p-0">Withdraw the suggestion</button></form>
    <?php } ?>
</div></div>
<?php } ?>
</div>
</div>
<?php portal_footer(); ?>