<?php
/**
 * NEW FILE: modules/service_queue/settings.php — the public ticket link and QR code (one link per channel, so the
 * source is recorded automatically), usual time per service, and the assignment rules (spec 18, Task 1.1, 1.3, 1.6).
 * Links: service_queue.assign or settings · changes: service_queue.settings.
 */
require __DIR__ . '/common.php';
if (!sqc('settings') && !sqc('assign')) { sq_go('index.php', 'error', 'You may not open the settings.'); }
$canSet = sqc('settings'); $services = sq_services($conn);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canSet) { sq_go('settings.php', 'error', 'Only people who manage the queue settings can change them.'); }
    if (!sq_csrf_ok()) { sq_go('settings.php', 'error', 'The form expired. Please try again.'); }
    if (($_POST['do'] ?? '') === 'rules') {
        $int = function ($k, $min, $max) { return (string) max($min, min($max, (int) ($_POST[$k] ?? 0))); };
        sq_setting_set($conn, 'service_minutes', $int('service_minutes', 1, 480));
        sq_setting_set($conn, 'assist_minutes', $int('assist_minutes', 0, 120));
        sq_setting_set($conn, 'per_employee', $int('per_employee', 1, 10));
        sq_setting_set($conn, 'public_per_hour', $int('public_per_hour', 1, 50));
        sq_setting_set($conn, 'overrun_factor', (string) max(1, min(5, round((float) ($_POST['overrun_factor'] ?? 1.5), 1))));
        sq_setting_set($conn, 'require_checkin', isset($_POST['require_checkin']) ? '1' : '0');
        sq_setting_set($conn, 'public_enabled', isset($_POST['public_enabled']) ? '1' : '0');
        $roles = array_values(array_intersect((array) ($_POST['roles'] ?? []), ['Employee', 'Manager', 'Admin']));
        if (!$roles) { sq_go('settings.php', 'error', 'Choose at least one role that serves customers.'); }
        sq_setting_set($conn, 'serving_roles', implode(',', $roles));
        sq_go('settings.php', 'success', 'Settings saved.');
    }
    if (($_POST['do'] ?? '') === 'times') {
        $now = sq_now();
        foreach ((array) ($_POST['min'] ?? []) as $pid => $m) {
            $pid = (int) $pid; $m = (int) $m; if (!isset($services[$pid])) { continue; }
            if ($m <= 0) { mysqli_query($conn, 'DELETE FROM sq_service_times WHERE product_id = ' . $pid); continue; }
            $m = min(480, $m); $s = mysqli_prepare($conn, 'REPLACE INTO sq_service_times (product_id, minutes, updated_by, updated_at) VALUES (?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'iiis', $pid, $m, $SQ_ME, $now); mysqli_stmt_execute($s);
        }
        sq_go('settings.php', 'success', 'Service times saved.');
    }
}
$times = []; $r = mysqli_query($conn, 'SELECT product_id, minutes FROM sq_service_times'); while ($r && ($x = mysqli_fetch_row($r))) { $times[(int) $x[0]] = (int) $x[1]; }
$roles = explode(',', sq_setting($conn, 'serving_roles')); $branches = sq_branches($conn);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sq_tabs('settings.php');
$dis = $canSet ? '' : 'disabled';
?>
<div class="row g-3">
<div class="col-xl-7">
<div class="card p-3"><h6 class="mb-1">Public ticket link and QR code</h6>
    <div class="small text-muted mb-2">For customers who do not use the Customer Portal. Share the link of each channel there (WhatsApp status, Facebook page, website …): the ticket records where the customer came from. Print the QR code for the office.
        <?= sq_setting($conn, 'public_enabled') !== '1' ? '<b class="text-danger">The public link is switched off.</b>' : ''; ?></div>
    <table class="table table-sm small mb-0"><thead><tr><th>Channel</th><th>Link</th><th></th></tr></thead><tbody>
    <?php foreach (SQ_SRC_CODES as $code => $label) { $u = sq_public_url($code); ?>
        <tr><td class="text-nowrap"><?= sq_e($label); ?></td><td><input class="form-control form-control-sm" readonly value="<?= sq_e($u); ?>" onclick="this.select()"></td>
            <td class="text-nowrap"><a href="qr.php?src=<?= $code; ?>&download=1" class="btn btn-outline-secondary btn-sm" title="Download the QR code">QR</a>
            <?php if ($code === 'whatsapp') { ?><a class="btn btn-outline-success btn-sm" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode('Request a RISE MOTIVE service ticket: ' . $u); ?>">Share</a><?php } ?></td></tr>
    <?php } ?>
    </tbody></table>
    <div class="d-flex gap-3 align-items-center mt-2"><img src="qr.php?src=qr&scale=5" alt="QR code of the public ticket link" style="width:130px;height:130px;border:1px solid #E3E7F2;border-radius:8px">
        <div class="small text-muted">Office QR code (source: QR Code). <?php if (count($branches) > 1) { ?>Per branch:
        <?php foreach ($branches as $i => $n) { ?><a href="qr.php?src=qr&b=<?= $i; ?>&download=1"><?= sq_e($n); ?></a> · <?php } } ?></div></div>
</div>
<div class="card p-3 mt-3"><h6 class="mb-1">Usual service time</h6><div class="small text-muted mb-2">Used for the expected assistance time and to flag long services. Empty = the general time (<?= (int) sq_setting($conn, 'service_minutes'); ?> min).</div>
<form method="post"><?= sq_csrf_field(); ?><input type="hidden" name="do" value="times">
    <div style="max-height:380px;overflow:auto"><table class="table table-sm small mb-2"><tbody>
    <?php foreach ($services as $i => $n) { ?><tr><td><?= sq_e($n); ?></td><td style="width:120px"><input type="number" min="0" max="480" name="min[<?= $i; ?>]" value="<?= $times[$i] ?? ''; ?>" class="form-control form-control-sm" placeholder="min" <?= $dis; ?>></td></tr><?php } ?>
    </tbody></table></div><?php if ($canSet) { ?><button class="btn btn-primary btn-sm">Save service times</button><?php } ?></form></div>
</div>
<div class="col-xl-5">
<form method="post" class="card p-3"><?= sq_csrf_field(); ?><input type="hidden" name="do" value="rules"><h6>Assignment and timing</h6>
    <div class="small mb-1">Roles that serve customers</div>
    <div class="mb-2"><?php foreach (['Employee', 'Manager', 'Admin'] as $r) { ?><label class="me-3 small"><input type="checkbox" name="roles[]" value="<?= $r; ?>" <?= in_array($r, $roles, true) ? 'checked' : ''; ?> <?= $dis; ?>> <?= $r; ?></label><?php } ?></div>
    <label class="small d-block mb-2"><input type="checkbox" name="require_checkin" <?= sq_setting($conn, 'require_checkin') === '1' ? 'checked' : ''; ?> <?= $dis; ?>> Only employees checked in today (Attendance) receive customers</label>
    <div class="row g-2 small">
        <div class="col-6"><label>General service time (min)</label><input type="number" name="service_minutes" min="1" max="480" class="form-control form-control-sm" value="<?= sq_e(sq_setting($conn, 'service_minutes')); ?>" <?= $dis; ?>></div>
        <div class="col-6"><label>Time to reach a free employee (min)</label><input type="number" name="assist_minutes" min="0" max="120" class="form-control form-control-sm" value="<?= sq_e(sq_setting($conn, 'assist_minutes')); ?>" <?= $dis; ?>></div>
        <div class="col-6"><label>Customers lined up per employee</label><input type="number" name="per_employee" min="1" max="10" class="form-control form-control-sm" value="<?= sq_e(sq_setting($conn, 'per_employee')); ?>" <?= $dis; ?>><div class="form-text">1 = only employees with nobody waiting receive a new customer.</div></div>
        <div class="col-6"><label>"Long service" after × usual time</label><input type="number" step="0.1" name="overrun_factor" min="1" max="5" class="form-control form-control-sm" value="<?= sq_e(sq_setting($conn, 'overrun_factor')); ?>" <?= $dis; ?>></div>
        <div class="col-6"><label>Public tickets per device per hour</label><input type="number" name="public_per_hour" min="1" max="50" class="form-control form-control-sm" value="<?= sq_e(sq_setting($conn, 'public_per_hour')); ?>" <?= $dis; ?>></div>
    </div>
    <label class="small d-block mt-2"><input type="checkbox" name="public_enabled" <?= sq_setting($conn, 'public_enabled') === '1' ? 'checked' : ''; ?> <?= $dis; ?>> Public link open (customers without a portal account)</label>
    <?php if ($canSet) { ?><button class="btn btn-primary btn-sm mt-2">Save</button><?php } ?>
    <div class="small text-muted mt-2">Skills come from RM SkillBank → Service skills. SMS wording: SMS Management (RM Service Queue notifications).</div>
</form>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>