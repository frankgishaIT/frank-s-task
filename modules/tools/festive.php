<?php
/**
 * NEW FILE: modules/tools/festive.php — FESTIVE SEASON (Admin). Switches the Christmas and New Year look on or off,
 * sets the first and last day (repeated every year), the greeting for staff and for customers, the snow, and where it
 * shows (staff pages, customer portal). A preview of both greetings is shown under the form. See includes/festive.php.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/festive.php';
require_role(['Admin']);
fs_ensure($conn);
if (empty($_SESSION['fs_csrf'])) { $_SESSION['fs_csrf'] = bin2hex(random_bytes(16)); }
$err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string) $_SESSION['fs_csrf'], (string) ($_POST['csrf'] ?? ''))) { $err = 'Your session expired. Please try again.'; }
    else {
        $err = fs_save($conn, $_POST, (int) ($_SESSION['user_id'] ?? 0));
        if ($err === null) { header('Location: festive.php?success=' . urlencode('Festive season settings saved.')); exit; }
    }
}
$s = fs_get($conn);
if ($err !== null) { // keep what was typed
    $s = array_merge($s, ['enabled' => !empty($_POST['enabled']), 'snow' => !empty($_POST['snow']), 'on_staff' => !empty($_POST['on_staff']), 'on_portal' => !empty($_POST['on_portal']),
        'title' => (string) ($_POST['title'] ?? ''), 'staff_message' => (string) ($_POST['staff_message'] ?? ''), 'portal_message' => (string) ($_POST['portal_message'] ?? '')]);
}
// The dates are shown for the coming (or current) season: the start this year, the end next year when it runs over the New Year.
$y = (int) date('Y'); if ((int) date('n') <= 6) { $y--; }
$startDate = $y . '-' . $s['start_md']; $endDate = ($s['end_md'] < $s['start_md'] ? $y + 1 : $y) . '-' . $s['end_md'];
$on = fs_in_season($s);
$e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
$me = (string) ($_SESSION['user_name'] ?? 'Admin');
include '../../includes/header.php';
include '../../includes/sidebar.php';
?>
<div class="container-fluid py-3" style="max-width: 980px;">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="mb-0">Festive Season</h2>
        <span class="badge <?= $on ? 'bg-success' : 'bg-secondary'; ?>"><?= $on ? 'Showing now' : 'Not showing today'; ?></span>
    </div>
    <?php if (!empty($_GET['success'])) { ?><div class="alert alert-success py-2"><?= $e($_GET['success']); ?></div><?php } ?>
    <?php if ($err) { ?><div class="alert alert-danger py-2"><?= $e($err); ?></div><?php } ?>
    <p class="text-muted small">Christmas lights along the top of every page, light snow, and a greeting on the staff Dashboard and on the customer portal home page. It shows only between the two days below, every year. Anyone can close the greeting; it comes back the next day.</p>

    <form method="post" class="card card-body mb-4">
        <input type="hidden" name="csrf" value="<?= $e($_SESSION['fs_csrf']); ?>">
        <div class="row g-3">
            <div class="col-12">
                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="fsEnabled" name="enabled" value="1" <?= $s['enabled'] ? 'checked' : ''; ?>><label class="form-check-label fw-semibold" for="fsEnabled">Festive look switched on</label></div>
            </div>
            <div class="col-sm-6"><label class="form-label small" for="fsStart">First day</label><input class="form-control form-control-sm" type="date" id="fsStart" name="start" value="<?= $e($startDate); ?>" required></div>
            <div class="col-sm-6"><label class="form-label small" for="fsEnd">Last day</label><input class="form-control form-control-sm" type="date" id="fsEnd" name="end" value="<?= $e($endDate); ?>" required><div class="form-text">The same days are used every year; only the day and month count.</div></div>
            <div class="col-12"><label class="form-label small" for="fsTitle">Greeting title</label><input class="form-control form-control-sm" id="fsTitle" name="title" maxlength="120" value="<?= $e($s['title']); ?>" required><div class="form-text"><code>{year}</code> becomes the New Year (for example 2027).</div></div>
            <div class="col-md-6"><label class="form-label small" for="fsStaff">Message to staff (Dashboard)</label><textarea class="form-control form-control-sm" id="fsStaff" name="staff_message" rows="4" maxlength="600"><?= $e($s['staff_message']); ?></textarea></div>
            <div class="col-md-6"><label class="form-label small" for="fsPortal">Message to customers (portal)</label><textarea class="form-control form-control-sm" id="fsPortal" name="portal_message" rows="4" maxlength="600"><?= $e($s['portal_message']); ?></textarea></div>
            <div class="col-12 d-flex flex-wrap gap-4">
                <div class="form-check"><input class="form-check-input" type="checkbox" id="fsOnStaff" name="on_staff" value="1" <?= $s['on_staff'] ? 'checked' : ''; ?>><label class="form-check-label small" for="fsOnStaff">Show on staff pages</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" id="fsOnPortal" name="on_portal" value="1" <?= $s['on_portal'] ? 'checked' : ''; ?>><label class="form-check-label small" for="fsOnPortal">Show on the customer portal</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" id="fsSnow" name="snow" value="1" <?= $s['snow'] ? 'checked' : ''; ?>><label class="form-check-label small" for="fsSnow">Falling snow</label></div>
            </div>
            <div class="col-12"><button class="btn btn-primary btn-sm" type="submit">Save</button></div>
        </div>
    </form>

    <h5 class="mb-2">Preview</h5>
    <?= fs_css(); ?>
    <div class="small text-muted mb-1">Staff Dashboard</div>
    <?= fs_banner($s, 'staff', $me, null, false); ?>
    <div class="small text-muted mb-1">Customer portal home page</div>
    <?= fs_banner($s, 'portal', 'Customer', null, false); ?>
</div>
<?php include '../../includes/footer.php'; ?>