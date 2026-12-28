<?php
/**
 * NEW FILE: modules/email/settings.php — EMAIL MANAGEMENT settings and audit: master switch for automatic emails
 * (security emails still go), sending hours, footer text and colour of the RISE MOTIVE layout; every change of a
 * template or setting with who, when and what.
 */
require __DIR__ . '/common.php';
if (!emm_can('templates', $conn)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!emm_csrf_ok()) { emm_go('settings.php', 'error', 'The page had expired.'); }
    $new = ['enabled' => !empty($_POST['enabled']) ? '1' : '0', 'window_start' => preg_match('/^\d{2}:\d{2}$/', $_POST['window_start'] ?? '') ? $_POST['window_start'] : '07:00',
            'window_end' => preg_match('/^\d{2}:\d{2}$/', $_POST['window_end'] ?? '') ? $_POST['window_end'] : '20:00', 'footer' => mb_substr(trim((string) ($_POST['footer'] ?? '')), 0, 250),
            'brand_color' => preg_match('/^#[0-9A-Fa-f]{6}$/', $_POST['brand_color'] ?? '') ? $_POST['brand_color'] : '#1E2FE0'];
    if ($new['window_start'] >= $new['window_end']) { emm_go('settings.php', 'error', 'The sending hours must end after they start.'); }
    $chg = [];
    foreach ($new as $k => $v) { $old = em_setting($conn, $k); if ($old !== $v) { em_setting_set($conn, $k, $v); $chg[] = $k . ': ' . $old . ' → ' . $v; } }
    if ($chg) { em_audit($conn, null, 'settings', implode('; ', $chg)); }
    emm_go('settings.php', 'success', $chg ? 'Settings saved.' : 'Nothing changed.');
}
$audit = mysqli_fetch_all(mysqli_query($conn, 'SELECT a.*, u.names who FROM em_audit a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 100'), MYSQLI_ASSOC);
$cat = em_catalog();
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
emm_tabs($conn, 'settings.php', 'Email Management');
?>
<div class="row g-3">
<div class="col-lg-5">
<form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= emm_csrf(); ?>
    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="enabled" value="1" id="en" <?= em_setting($conn, 'enabled') === '1' ? 'checked' : ''; ?>><label class="form-check-label fw-semibold" for="en">Send automatic emails</label>
        <div class="text-muted">Off: no automatic email leaves MY MOTIVE (they are logged as switched off), except the security emails.</div></div>
    <div class="row g-2">
        <div class="col-6"><label class="form-label mb-0">Sending hours from</label><input type="time" name="window_start" class="form-control form-control-sm" value="<?= em_e(em_setting($conn, 'window_start')); ?>"></div>
        <div class="col-6"><label class="form-label mb-0">to</label><input type="time" name="window_end" class="form-control form-control-sm" value="<?= em_e(em_setting($conn, 'window_end')); ?>"></div>
        <div class="col-12 text-muted">Used by the emails set to "Only within the sending hours"; outside them they wait in the queue.</div>
        <div class="col-9"><label class="form-label mb-0">Footer of every email</label><input name="footer" class="form-control form-control-sm" maxlength="250" value="<?= em_e(em_setting($conn, 'footer')); ?>"></div>
        <div class="col-3"><label class="form-label mb-0">Colour</label><input type="color" name="brand_color" class="form-control form-control-sm form-control-color w-100" value="<?= em_e(em_setting($conn, 'brand_color')); ?>"></div>
    </div>
    <div class="text-muted mt-2">The sender address and the mail server stay on the server (config/mail.php), never in the database.</div>
    <button class="btn btn-primary btn-sm mt-2">Save</button>
</div></form>
<div class="card border-0 shadow-sm mt-3"><div class="card-body small"><h6 class="mb-1">Daily task</h6>
    <div class="text-muted">Queued emails are sent whenever MY MOTIVE sends an email or this module is opened. The server's daily task can also call <code>modules/email/email_cron.php?key=…</code> (the same key as the SMS daily task) every few minutes so delayed emails always leave on time.</div></div></div>
</div>
<div class="col-lg-7"><div class="card border-0 shadow-sm"><div class="card-body small"><h6 class="mb-1">Audit</h6>
    <div style="max-height:560px;overflow:auto"><?php foreach ($audit as $a) { ?><div class="border-bottom py-1"><b><?= em_e(str_replace('_', ' ', $a['action'])); ?></b><?= $a['event'] ? ' · ' . em_e($cat[$a['event']]['name'] ?? $a['event']) : ''; ?> · <?= date('d M Y H:i', strtotime($a['created_at'])); ?> · <?= em_e($a['who'] ?: '—'); ?><div class="text-muted"><?= em_e($a['details']); ?></div></div><?php } ?>
    <?php if (!$audit) { ?><div class="text-muted">No change yet.</div><?php } ?></div></div></div></div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>