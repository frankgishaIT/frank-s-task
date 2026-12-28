<?php
/**
 * NEW FILE: modules/email/template.php — one automatic email: subject, message, format, on / off, recipient
 * categories, copies, timing, repeat rule; live preview with sample values; test send; versions (restore).
 */
require __DIR__ . '/common.php';
$ev = (string) ($_GET['event'] ?? $_POST['event'] ?? '');
$cat = em_catalog()[$ev] ?? null;
if (!$cat) { emm_go('index.php', 'error', 'Unknown email.'); }
$canEdit = emm_can('templates', $conn); $canTest = emm_can('test', $conn) || $canEdit;
$self = 'template.php?event=' . urlencode($ev);
$me = (int) current_user_id();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!emm_csrf_ok()) { emm_go($self, 'error', 'The page had expired. Please try again.'); }
    $do = (string) ($_POST['do'] ?? '');
    if ($do === 'save' || $do === 'standard') {
        if (!$canEdit) { emm_go($self, 'error', 'Only people allowed to manage email templates can change it.'); }
        if ($do === 'standard') { $subject = $cat['subject']; $body = $cat['body']; $format = $cat['format'] ?? 'branded'; $active = 1; $rules = em_default_rules($cat); $note = 'Back to the standard wording'; }
        else {
            $subject = (string) ($_POST['subject'] ?? ''); $body = str_replace("\r\n", "\n", (string) ($_POST['body'] ?? '')); $format = (string) ($_POST['format'] ?? 'branded'); $active = !empty($_POST['active']) ? 1 : 0;
            $rules = ['audience' => (array) ($_POST['audience'] ?? []), 'copy_admins' => !empty($_POST['copy_admins']), 'cc' => (string) ($_POST['cc'] ?? ''), 'schedule' => (string) ($_POST['schedule'] ?? 'immediate'),
                      'delay' => (int) ($_POST['delay'] ?? 0), 'dedupe' => (string) ($_POST['dedupe'] ?? 'none'), 'interval' => (int) ($_POST['interval'] ?? 0)];
            $note = (string) ($_POST['note'] ?? '');
        }
        $err = em_tpl_save($conn, $ev, $subject, $body, $format, $active, $rules, $me, $note);
        emm_go($self, $err ? 'error' : 'success', $err ?: 'Saved. The next emails use this version.');
    }
    if ($do === 'restore') {
        if (!$canEdit) { emm_go($self, 'error', 'Not allowed.'); }
        $vid = (int) ($_POST['version_id'] ?? 0);
        $v = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM em_template_versions WHERE id = ' . $vid . " AND event = '" . mysqli_real_escape_string($conn, $ev) . "'"));
        if (!$v) { emm_go($self, 'error', 'Version not found.'); }
        $err = em_tpl_save($conn, $ev, $v['subject'], $v['body'], $v['format'], (int) $v['active'], json_decode((string) $v['rules'], true) ?: em_default_rules($cat), $me, 'Restored version ' . (int) $v['version']);
        emm_go($self, $err ? 'error' : 'success', $err ?: 'Version ' . (int) $v['version'] . ' restored.');
    }
    if ($do === 'test') {
        if (!$canTest) { emm_go($self, 'error', 'Not allowed to send tests.'); }
        $to = trim((string) ($_POST['to'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { emm_go($self, 'error', 'Give a valid email address for the test.'); }
        $t = em_tpl($conn, $ev); [$subj, $html] = em_render($conn, $t, emm_samples($cat));
        $ok = em_transport($to, '', '[TEST] ' . $subj, $html);
        em_log($conn, $ev, $to, '', '[TEST] ' . $subj, $html, $ok ? 'sent' : 'failed', 'Test from Email Management', ['to' => 'test', 'user' => $me], $t);
        em_audit($conn, $ev, 'test_sent', 'Test to ' . $to . ($ok ? '' : ' (failed)'));
        emm_go($self, $ok ? 'success' : 'error', $ok ? 'Test sent to ' . $to . ' (with sample values).' : 'The test could not be sent: the mail server refused or could not be reached.');
    }
    emm_go($self, 'error', 'Unknown action.');
}
$t = em_tpl($conn, $ev); $r = $t['rules']; $sec = $cat['kind'] === 'security';
[$pSubj, $pHtml] = em_render($conn, $t, emm_samples($cat));
$versions = mysqli_fetch_all(mysqli_query($conn, "SELECT v.*, u.names who FROM em_template_versions v LEFT JOIN users u ON u.id = v.changed_by WHERE v.event = '" . mysqli_real_escape_string($conn, $ev) . "' ORDER BY v.id DESC LIMIT 20"), MYSQLI_ASSOC);
$recent = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM em_log WHERE event = '" . mysqli_real_escape_string($conn, $ev) . "' ORDER BY id DESC LIMIT 8"), MYSQLI_ASSOC);
$vars = $cat['vars'] + em_common_vars();
$dis = $canEdit ? '' : 'disabled';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
emm_tabs($conn, 'index.php', 'Email Management');
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
    <div><h5 class="mb-0"><?= em_e($cat['name']); ?> <?= $sec ? '<span class="badge bg-primary">Security · always sent</span>' : ''; ?></h5>
        <div class="small text-muted"><?= em_e($cat['module']); ?> · sent when: <?= em_e($cat['trigger']); ?></div></div>
    <a href="index.php" class="btn btn-outline-secondary btn-sm">All emails</a>
</div>
<div class="row g-3">
<div class="col-xl-7">
<form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body small"><?= emm_csrf(); ?><input type="hidden" name="event" value="<?= em_e($ev); ?>">
    <div class="row g-2">
        <div class="col-md-8"><label class="form-label mb-0 fw-semibold">Subject</label><input name="subject" class="form-control form-control-sm" maxlength="250" value="<?= em_e($t['subject']); ?>" <?= $dis; ?> required></div>
        <div class="col-md-4"><label class="form-label mb-0 fw-semibold">Format</label><select name="format" class="form-select form-select-sm" <?= $dis; ?>><option value="branded" <?= $t['format'] === 'branded' ? 'selected' : ''; ?>>RISE MOTIVE layout (header and footer)</option><option value="simple" <?= $t['format'] === 'simple' ? 'selected' : ''; ?>>Simple (text and footer)</option></select></div>
        <div class="col-12"><label class="form-label mb-0 fw-semibold">Message</label><textarea name="body" class="form-control form-control-sm font-monospace" rows="9" <?= $dis; ?> required><?= em_e($t['body']); ?></textarea>
            <div class="form-text">Plain text: an empty line starts a new paragraph. A code alone on its line is shown large.<?= !empty($cat['html']) ? ' {' . implode('}, {', $cat['html']) . '} is the text written by the module (with its own layout).' : ''; ?><?= $cat['required'] ? ' Must contain {' . implode('}, {', $cat['required']) . '}.' : ''; ?></div></div>
        <div class="col-12"><div class="d-flex flex-wrap gap-1"><?php foreach ($vars as $k => [$lbl, $smp]) { ?><button type="button" class="btn btn-light btn-sm py-0 border em-var" data-v="{<?= em_e($k); ?>}" title="<?= em_e($lbl); ?>" <?= $dis; ?>>{<?= em_e($k); ?>}</button><?php } ?></div></div>
    </div>
    <hr class="my-2">
    <div class="row g-2">
        <div class="col-md-6"><div class="fw-semibold mb-1">Who receives it</div>
            <?php foreach ($cat['to'] as $k) { ?><div class="form-check"><input class="form-check-input" type="checkbox" name="audience[]" value="<?= $k; ?>" id="a<?= $k; ?>" <?= in_array($k, (array) $r['audience'], true) ? 'checked' : ''; ?> <?= $sec || !$canEdit ? 'disabled' : ''; ?>><label class="form-check-label" for="a<?= $k; ?>"><?= em_e(EM_RECIPIENTS[$k] ?? $k); ?></label></div><?php } ?>
            <?php if ($sec) { foreach ($cat['to'] as $k) { ?><input type="hidden" name="audience[]" value="<?= $k; ?>"><?php } } ?>
            <?php if (!$sec) { ?>
            <div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="copy_admins" value="1" id="ca" <?= !empty($r['copy_admins']) ? 'checked' : ''; ?> <?= $dis; ?>><label class="form-check-label" for="ca">Send a copy to the Administrators</label></div>
            <label class="form-label mb-0 mt-1">Copy to these addresses (up to 5)</label><input name="cc" class="form-control form-control-sm" value="<?= em_e($r['cc']); ?>" placeholder="accounts@risemotive.rw" <?= $dis; ?>><?php } ?>
        </div>
        <div class="col-md-6"><div class="fw-semibold mb-1">When it is sent</div>
            <?php if ($sec) { ?><div class="text-muted">Always at once, every time (security).</div><?php } else { ?>
            <select name="schedule" class="form-select form-select-sm mb-1" id="emSch" <?= $dis; ?>><option value="immediate" <?= $r['schedule'] === 'immediate' ? 'selected' : ''; ?>>At once</option><option value="window" <?= $r['schedule'] === 'window' ? 'selected' : ''; ?>>Only within the sending hours (<?= em_e(em_setting($conn, 'window_start') . '–' . em_setting($conn, 'window_end')); ?>)</option><option value="delay" <?= $r['schedule'] === 'delay' ? 'selected' : ''; ?>>A number of minutes after the event</option></select>
            <div class="input-group input-group-sm mb-2" id="emDelay"><input type="number" name="delay" min="0" max="10080" class="form-control" value="<?= (int) $r['delay']; ?>" <?= $dis; ?>><span class="input-group-text">minutes after</span></div>
            <div class="fw-semibold mb-1">Repeats</div>
            <select name="dedupe" class="form-select form-select-sm mb-1" id="emDup" <?= $dis; ?>><option value="none" <?= $r['dedupe'] === 'none' ? 'selected' : ''; ?>>Every time the event happens</option><option value="once" <?= $r['dedupe'] === 'once' ? 'selected' : ''; ?>>Only once per record and address</option><option value="interval" <?= $r['dedupe'] === 'interval' ? 'selected' : ''; ?>>At most once every N hours per record and address</option></select>
            <div class="input-group input-group-sm" id="emInt"><input type="number" name="interval" min="0" max="720" class="form-control" value="<?= (int) $r['interval']; ?>" <?= $dis; ?>><span class="input-group-text">hours</span></div><?php } ?>
        </div>
    </div>
    <hr class="my-2">
    <div class="d-flex flex-wrap align-items-center gap-2">
        <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" name="active" value="1" id="act" <?= (int) $t['active'] || $sec ? 'checked' : ''; ?> <?= $sec || !$canEdit ? 'disabled' : ''; ?>><label class="form-check-label fw-semibold" for="act">Send this email</label></div>
        <?php if ($sec) { ?><input type="hidden" name="active" value="1"><?php } ?>
        <?php if ($canEdit) { ?><input name="note" class="form-control form-control-sm" style="max-width:260px" placeholder="Note for the history (optional)">
        <button name="do" value="save" class="btn btn-primary btn-sm">Save</button>
        <?php if ($t['custom']) { ?><button name="do" value="standard" class="btn btn-outline-secondary btn-sm" onclick="return confirm('Go back to the standard wording and rules?')" formnovalidate>Standard wording</button><?php } } ?>
    </div>
</div></form>
<?php if ($canTest) { ?>
<form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body small d-flex flex-wrap gap-2 align-items-center"><?= emm_csrf(); ?><input type="hidden" name="event" value="<?= em_e($ev); ?>">
    <span class="fw-semibold">Send a test</span><input type="email" name="to" class="form-control form-control-sm" style="max-width:260px" placeholder="your@email" required value="<?= em_e((string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT email FROM users WHERE id = ' . $me))[0] ?? '')); ?>"><button name="do" value="test" class="btn btn-outline-primary btn-sm">Send the saved version with sample values</button>
</div></form><?php } ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">Latest emails of this kind</h6>
    <?php foreach ($recent as $l) { ?><div class="d-flex justify-content-between border-bottom py-1 gap-2"><span><?= date('d M H:i', strtotime($l['created_at'])); ?> · <?= em_e($l['to_email'] ?: '—'); ?><?= $l['detail'] ? ' <span class="text-muted">· ' . em_e($l['detail']) . '</span>' : ''; ?></span><?= emm_badge($l['status']); ?></div><?php } ?>
    <?php if (!$recent) { ?><div class="text-muted">None yet.</div><?php } ?>
    <a href="log.php?event=<?= urlencode($ev); ?>" class="d-inline-block mt-1">Full delivery log</a></div></div>
</div>
<div class="col-xl-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><h6 class="mb-1">Preview <span class="text-muted fw-normal">(saved version, sample values)</span></h6>
        <div class="mb-1"><span class="text-muted">Subject:</span> <b><?= em_e($pSubj); ?></b></div>
        <iframe title="Preview" sandbox="" style="width:100%;height:380px;border:1px solid #E4E7EF;border-radius:8px;background:#fff" srcdoc="<?= em_e($pHtml); ?>"></iframe></div></div>
    <div class="card border-0 shadow-sm"><div class="card-body small"><h6 class="mb-1">Versions</h6>
        <?php foreach ($versions as $v) { ?><div class="border-bottom py-1 d-flex justify-content-between gap-2"><span><b>v<?= (int) $v['version']; ?></b> · <?= date('d M Y H:i', strtotime($v['changed_at'])); ?> · <?= em_e($v['who'] ?: '—'); ?><?= $v['note'] ? '<div class="text-muted">' . em_e($v['note']) . '</div>' : ''; ?></span>
            <?php if ($canEdit && (int) $v['version'] !== (int) $t['version']) { ?><form method="post"><?= emm_csrf(); ?><input type="hidden" name="event" value="<?= em_e($ev); ?>"><input type="hidden" name="version_id" value="<?= (int) $v['id']; ?>"><button name="do" value="restore" class="btn btn-link btn-sm p-0">Restore</button></form><?php } ?></div><?php } ?>
        <?php if (!$versions) { ?><div class="text-muted">The standard wording is used (never changed).</div><?php } ?></div></div>
</div>
</div>
<script>
(function () {
    var ta = document.querySelector('textarea[name=body]'), last = ta;
    document.querySelectorAll('input[name=subject], textarea[name=body]').forEach(function (f) { f.addEventListener('focus', function () { last = f; }); });
    document.querySelectorAll('.em-var').forEach(function (b) { b.addEventListener('click', function () { var f = last || ta, p = f.selectionStart || f.value.length; f.value = f.value.slice(0, p) + b.dataset.v + f.value.slice(f.selectionEnd || p); f.focus(); f.selectionStart = f.selectionEnd = p + b.dataset.v.length; }); });
    var sch = document.getElementById('emSch'), dl = document.getElementById('emDelay'), dup = document.getElementById('emDup'), it = document.getElementById('emInt');
    function upd() { if (sch) { dl.style.display = sch.value === 'delay' ? '' : 'none'; } if (dup) { it.style.display = dup.value === 'interval' ? '' : 'none'; } }
    if (sch) { sch.addEventListener('change', upd); } if (dup) { dup.addEventListener('change', upd); } upd();
})();
</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>