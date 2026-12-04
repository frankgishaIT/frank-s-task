<?php
/**
 * NEW FILE: portal/tasker_profile.php — RM Tasker communication profile (Task 4.2).
 * The Tasker keeps its contact details up to date and may add a profile photograph (JPG / PNG, 3 MB). The photograph is shown
 * only to the Tasker and to RISE MOTIVE staff allowed to see RM Taskers — never to customers. The sign-in phone number is
 * changed only by RISE MOTIVE (it identifies the Tasker). Every change is in the delegation audit trail.
 */
require_once __DIR__ . '/../includes/portal_helpers.php';
require_once __DIR__ . '/../includes/portal_layout.php';
$conn = portal_boot();
require_once __DIR__ . '/../includes/dl_portal.php';
require_once __DIR__ . '/../includes/dl_suggestions.php';
$t = dlp_require($conn);
$pid = (int) $t['id'];
$pf = dls_profile($conn, $pid);
$e = 'portal_e';
$go = function ($type, $msg) { header('Location: tasker_profile.php?' . $type . '=' . urlencode($msg)); exit; };
if (isset($_GET['photo'])) {
    if (!$pf['photo_ref']) { http_response_code(404); exit; }
    require_once __DIR__ . '/../includes/evidence_store.php';
    evidence_output($conn, $pf['photo_ref'], 'photo');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!portal_csrf_ok()) { $go('error', 'Your session expired. Please try again.'); }
    $act = (string) ($_POST['act'] ?? '');
    $now = date('Y-m-d H:i:s');
    if ($act === 'photo_remove') {
        mysqli_query($conn, "UPDATE dl_taskers SET photo_ref = NULL, profile_updated_at = '$now' WHERE party_id = $pid");
        dl_audit($conn, 'tasker', $pid, 'photo_removed', 'Profile photograph removed by the RM Tasker', null, 'tasker', $pid);
        $go('success', 'Photograph removed.');
    }
    $g = function ($k, $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
    $email = $g('email', 150); $alt = preg_replace('/[^\d+ ]/', '', $g('alt_phone', 30)); $wa = preg_replace('/[^\d+ ]/', '', $g('whatsapp', 30));
    $pref = isset(DLS_CONTACT[$g('contact_pref', 10)]) ? $g('contact_pref', 10) : null; $hours = $g('contact_hours', 80) ?: null; $lang = $g('languages', 120) ?: null;
    $prov = $g('province', 60); $dist = $g('district', 60); $sect = $g('sector', 60);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $go('error', 'The e-mail address is not valid.'); }
    foreach (['Other phone' => $alt, 'WhatsApp' => $wa] as $lbl => $ph) { if ($ph !== '' && strlen(preg_replace('/\D/', '', $ph)) < 9) { $go('error', $lbl . ': the number is too short.'); } }
    $photo = null;
    if (!empty($_FILES['photo']['name'])) {
        require_once __DIR__ . '/../includes/evidence_store.php';
        try { $photo = evidence_save($conn, $_FILES['photo'], null, ['image/jpeg' => 'jpg', 'image/png' => 'png'], 3 * 1048576); }
        catch (RuntimeException $ex) { $go('error', 'Photograph: ' . $ex->getMessage()); }
    }
    $old = $t + $pf;
    $s = mysqli_prepare($conn, 'UPDATE business_parties SET email = ?, province = ?, district = ?, sector = ? WHERE id = ?');
    $em = $email ?: null; mysqli_stmt_bind_param($s, 'ssssi', $em, $prov, $dist, $sect, $pid); mysqli_stmt_execute($s);
    $s = mysqli_prepare($conn, 'UPDATE dl_taskers SET alt_phone = ?, whatsapp = ?, contact_pref = ?, contact_hours = ?, languages = ?, photo_ref = COALESCE(?, photo_ref), profile_updated_at = ? WHERE party_id = ?');
    $a2 = $alt ?: null; $w2 = $wa ?: null; mysqli_stmt_bind_param($s, 'sssssssi', $a2, $w2, $pref, $hours, $lang, $photo, $now, $pid); mysqli_stmt_execute($s);
    $ch = [];
    foreach (['email' => $em, 'alt_phone' => $a2, 'whatsapp' => $w2, 'contact_pref' => $pref, 'contact_hours' => $hours, 'languages' => $lang, 'province' => $prov, 'district' => $dist, 'sector' => $sect] as $k => $v) { if ((string) ($old[$k] ?? '') !== (string) $v) { $ch[] = $k; } }
    if ($photo) { $ch[] = 'photograph'; }
    if ($ch) { dl_audit($conn, 'tasker', $pid, 'profile_updated', 'Communication profile updated by the RM Tasker: ' . implode(', ', $ch), null, 'tasker', $pid); }
    $go('success', $ch ? 'Profile saved.' : 'Nothing changed.');
}
dlp_header('My Profile', $t);
portal_alerts();
?>
<h1 class="mb-2">My Profile</h1>
<div class="row g-3"><div class="col-lg-8">
<div class="card"><div class="card-body">
<form method="post" enctype="multipart/form-data" class="row g-2 small"><?= portal_csrf_field(); ?><input type="hidden" name="act" value="save">
    <div class="col-12 d-flex align-items-center gap-3 mb-1"><?= dls_avatar(['photo_ref' => $pf['photo_ref'], 'display' => $t['display']], 'tasker_profile.php?photo=1&v=' . urlencode((string) $pf['profile_updated_at']), 72); ?>
        <div><b><?= $e($t['display']); ?></b> · <?= $e($t['code']); ?><div class="text-muted">Sign-in phone: <?= $e($t['phone']); ?> (to change it, contact RISE MOTIVE)</div></div></div>
    <div class="col-md-8"><label class="form-label mb-0">Profile photograph (optional · JPG or PNG, max 3 MB)</label><input type="file" name="photo" accept=".jpg,.jpeg,.png" class="form-control form-control-sm">
        <div class="text-muted" style="font-size:11px">Seen only by you and by RISE MOTIVE staff who work with RM Taskers. Customers never see it.</div></div>
    <div class="col-md-6"><label class="form-label mb-0">E-mail</label><input type="email" name="email" maxlength="150" class="form-control form-control-sm" value="<?= $e($t['email'] ?? ''); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Other phone</label><input name="alt_phone" maxlength="30" class="form-control form-control-sm" value="<?= $e($pf['alt_phone']); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">WhatsApp number</label><input name="whatsapp" maxlength="30" class="form-control form-control-sm" value="<?= $e($pf['whatsapp']); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Preferred way to contact you</label><select name="contact_pref" class="form-select form-select-sm"><option value="">—</option><?php foreach (DLS_CONTACT as $k => $l) { ?><option value="<?= $k; ?>" <?= $pf['contact_pref'] === $k ? 'selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
    <div class="col-md-6"><label class="form-label mb-0">Best hours to reach you</label><input name="contact_hours" maxlength="80" class="form-control form-control-sm" placeholder="e.g. Mon–Sat, 8:00–18:00" value="<?= $e($pf['contact_hours']); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Languages</label><input name="languages" maxlength="120" class="form-control form-control-sm" placeholder="e.g. Kinyarwanda, English, French" value="<?= $e($pf['languages']); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">Province</label><input name="province" maxlength="60" class="form-control form-control-sm" value="<?= $e($t['province'] ?? ''); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">District</label><input name="district" maxlength="60" class="form-control form-control-sm" value="<?= $e($t['district'] ?? ''); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">Sector</label><input name="sector" maxlength="60" class="form-control form-control-sm" value="<?= $e($t['sector'] ?? ''); ?>"></div>
    <div class="col-12"><button class="btn btn-primary btn-sm">Save my profile</button></div>
</form>
<?php if ($pf['photo_ref']) { ?><form method="post" class="mt-2"><?= portal_csrf_field(); ?><input type="hidden" name="act" value="photo_remove"><button class="btn btn-link btn-sm text-danger p-0">Remove my photograph</button></form><?php } ?>
</div></div></div></div>
<?php portal_footer(); ?>