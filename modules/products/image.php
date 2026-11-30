<?php
/**
 * NEW FILE: modules/products/image.php — PRODUCT IMAGE of an RM Offering: upload (guideline, crop preview), REVIEW in the real
 * frames (main view, product card, Dashboard rotating card, thumbnail) before it is used, confirm / discard, replace or remove.
 * Seeing it: products.view. Changing it: products.edit. Images never go into invoices, receipts or tables.
 */
require '../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/product_images.php';
require_once __DIR__ . '/../../includes/image_kit.php';
require_role(['Admin', 'Manager', 'Employee']);
if (!access_can('products.view', $conn)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
$pid = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$st = mysqli_prepare($conn, 'SELECT * FROM products WHERE id = ?'); mysqli_stmt_bind_param($st, 'i', $pid); mysqli_stmt_execute($st);
$p = mysqli_fetch_assoc(mysqli_stmt_get_result($st));
if (!$p) { header('Location: index.php?error=' . urlencode('Item not found.')); exit; }
pi_ensure($conn);
$can = access_can('products.edit', $conn);
$me = (int) ($_SESSION['user_id'] ?? 0);
$go = function (string $type, string $msg) use ($pid) { header('Location: image.php?id=' . $pid . '&' . $type . '=' . urlencode($msg)); exit; };
if (empty($_SESSION['pi_csrf'])) { $_SESSION['pi_csrf'] = bin2hex(random_bytes(16)); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$can) { $go('error', 'You may not change product images.'); }
    if (!hash_equals($_SESSION['pi_csrf'], (string) ($_POST['csrf'] ?? ''))) { $go('error', 'The page had expired. Please try again.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "INSERT IGNORE INTO product_images (product_id) VALUES ($pid)");
    try {
        if ($do === 'upload') {
            if (empty($_FILES['image']['name'])) { $go('error', 'Choose an image.'); }
            $err = img_prepare_upload('image', 'product');
            if ($err !== null) { $go('error', $err); }
            $ref = evidence_save($conn, $_FILES['image'], $me, ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'], 3 * 1048576);
            if (!$ref) { $go('error', 'Choose an image.'); }
            $s = mysqli_prepare($conn, 'UPDATE product_images SET pending_ref = ?, pending_by = ?, pending_at = ? WHERE product_id = ?'); mysqli_stmt_bind_param($s, 'sisi', $ref, $me, $now, $pid); mysqli_stmt_execute($s);
            pi_log($conn, $pid, 'uploaded', $ref, $me);
            $go('success', 'Uploaded. Review how it looks below, then confirm it (it is not used until you confirm).');
        }
        $row = pi_row($conn, $pid);
        if ($do === 'confirm' && $row && $row['pending_ref']) {
            $s = mysqli_prepare($conn, 'UPDATE product_images SET image_ref = pending_ref, pending_ref = NULL, updated_by = ?, updated_at = ? WHERE product_id = ?'); mysqli_stmt_bind_param($s, 'isi', $me, $now, $pid); mysqli_stmt_execute($s);
            pi_log($conn, $pid, $row['image_ref'] ? 'replaced' : 'confirmed', $row['pending_ref'], $me);
            $go('success', 'Image confirmed. It now appears on the product page and the Dashboard rotating cards.');
        }
        if ($do === 'discard' && $row && $row['pending_ref']) { mysqli_query($conn, "UPDATE product_images SET pending_ref = NULL WHERE product_id = $pid"); pi_log($conn, $pid, 'discarded', $row['pending_ref'], $me); $go('success', 'The new image was discarded.'); }
        if ($do === 'remove' && $row && $row['image_ref']) { mysqli_query($conn, "UPDATE product_images SET image_ref = NULL, updated_at = '$now', updated_by = $me WHERE product_id = $pid"); pi_log($conn, $pid, 'removed', $row['image_ref'], $me); $go('success', 'Image removed. Cards show the clean branded placeholder.'); }
    } catch (RuntimeException $e) { $go('error', $e->getMessage()); }
    $go('error', 'Nothing to do.');
}
$row = pi_row($conn, $pid);
$base = rtrim((string) (defined('BASE_URL') ? BASE_URL : ''), '/');
$cur = pi_url($conn, $pid, $base);
$pend = $row && $row['pending_ref'] ? pi_url($conn, $pid, $base, true) : '';
$log = mysqli_fetch_all(mysqli_query($conn, "SELECT l.*, u.names FROM product_image_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.product_id = $pid ORDER BY l.id DESC LIMIT 12"), MYSQLI_ASSOC);
$spec = img_spec('product');
$e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
$price = 'RWF ' . number_format((float) $p['selling_price'], 0);
// The Dashboard rotating card, rendered by the real carousel code with the image under review.
$cardHtml = '';
try {
    require_once __DIR__ . '/../../includes/sdc_helpers.php'; sdc_ensure($conn);
    $show = $pend ?: $cur;
    if ($show) { $GLOBALS['PI_PREVIEW'][$pid] = $show; }
    $cardHtml = sdc_css() . '<div class="sdc" style="max-width:640px"><div class="sdc-stage">' . sdc_card_html($conn, ['key' => 'pv', 'cat' => $p['item_type'] === 'Service' ? 'service' : 'product', 'title' => $p['product_name'], 'label' => '', 'flags' => [], 'card' => null,
        'p' => sdc_products($conn)[$pid] ?? $p, 'u' => null], $base) . '</div></div>';
} catch (Throwable $x) { error_log('pi card preview: ' . $x->getMessage()); }
include '../../includes/header.php'; include '../../includes/sidebar.php';
?>
<style><?= img_css(); ?>.pi-card{background:#fff;border:1px solid #E4E7EF;border-radius:10px;padding:12px 14px;margin-bottom:12px}.pi-card h6{font-weight:700;color:#0B1A8C;font-size:14px}
.pi-main{width:320px;max-width:100%}.pi-prod{width:220px;border:1px solid #E4E7EF;border-radius:12px;overflow:hidden;background:#fff}.pi-prod .b{padding:8px 10px;font-size:13px}
.pi-thumb{width:64px;height:64px;border-radius:8px;overflow:hidden}.pi-ph{display:flex;align-items:center;justify-content:center;color:#fff;background:linear-gradient(135deg,#1E2FE0,#0B1A8C);font-size:1.6rem}
.pi-muted{font-size:12px;color:#8A90A2}</style>
<div class="d-flex justify-content-between align-items-end mb-2"><div><h3 class="mb-0">Image — <?= $e($p['product_name']); ?></h3><div class="small text-muted">RM Offerings · <?= $e($p['item_type']); ?> · <?= $e($p['product_code']); ?></div></div>
    <a href="view.php?id=<?= $pid; ?>" class="small">← <?= $e($p['item_type']); ?> details</a></div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . $e($_GET[$k]) . '</div>'; } } ?>
<div class="row g-3">
<div class="col-xl-5">
<div class="pi-card"><h6>Current image</h6>
    <div class="pi-main rm-ratio rm-r1x1 rounded-3 <?= $cur ? '' : 'pi-ph'; ?>"><?= $cur ? '<img src="' . $e($cur) . '" alt="">' : '<i class="bi bi-image"></i>'; ?></div>
    <div class="pi-muted mt-1"><?= $cur ? 'Updated ' . ($row['updated_at'] ? date('d M Y', strtotime($row['updated_at'])) : '') : 'No image: cards show the clean branded placeholder (never a broken image).'; ?></div>
    <?php if ($can && $cur) { ?><form method="post" class="mt-2"><input type="hidden" name="csrf" value="<?= $_SESSION['pi_csrf']; ?>"><input type="hidden" name="do" value="remove"><button class="btn btn-outline-danger btn-sm" onclick="return confirm('Remove the image?')">Remove image</button></form><?php } ?>
</div>
<?php if ($can) { ?>
<div class="pi-card"><h6><?= $cur ? 'Replace the image' : 'Upload an image'; ?></h6>
    <div class="pi-muted mb-2">Recommended: <b><?= (int) $spec['w']; ?> × <?= (int) $spec['h']; ?> px</b>, ratio <b><?= $e(implode(' / ', $spec['ratios'])); ?></b>, at least <?= (int) $spec['min'][0]; ?> × <?= (int) $spec['min'][1]; ?> px, <?= $e(strtoupper(implode(' / ', $spec['types']))); ?>, max <?= (int) $spec['mb']; ?> MB.
        A picture of another shape is cropped to the centre (you can move / zoom it before sending); it is never stretched.</div>
    <form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?= $_SESSION['pi_csrf']; ?>"><input type="hidden" name="do" value="upload"><input type="hidden" name="id" value="<?= $pid; ?>">
        <input type="file" name="image" class="form-control form-control-sm mb-2" accept=".jpg,.jpeg,.png,.webp" required<?= img_input('product'); ?>>
        <button class="btn btn-primary btn-sm">Upload for review</button></form>
    <?= img_kit_js(); ?>
</div>
<?php } ?>
<div class="pi-card"><h6>Where it is used</h6><ul class="small mb-0 ps-3"><li>The <?= $e(strtolower($p['item_type'])); ?> page (presentation view)</li><li>Dashboard rotating cards (Product Showcase / Services)</li>
    <li class="text-muted">Not on invoices, receipts or other business documents, and not in administrative tables (tables stay compact).</li></ul></div>
<?php if ($log) { ?><div class="pi-card"><h6>History</h6><?php foreach ($log as $l) { ?><div class="small border-bottom py-1"><b><?= $e($l['action']); ?></b> · <?= $e($l['names'] ?? ''); ?> · <?= date('d M Y H:i', strtotime($l['created_at'])); ?></div><?php } ?></div><?php } ?>
</div>
<div class="col-xl-7">
<?php if ($pend) { ?>
<div class="pi-card" style="border-color:#F5C451"><h6>Review the new image before it is used</h6>
    <div class="d-flex flex-wrap gap-3 align-items-start mb-2">
        <div><div class="pi-muted mb-1">Main view</div><div class="pi-main rm-ratio rm-r1x1 rounded-3"><img src="<?= $e($pend); ?>" alt=""></div></div>
        <div><div class="pi-muted mb-1">Product card</div><div class="pi-prod"><div class="rm-ratio rm-r1x1"><img src="<?= $e($pend); ?>" alt=""></div><div class="b"><div class="fw-semibold"><?= $e($p['product_name']); ?></div><div class="text-muted"><?= $e($price); ?></div></div></div>
            <div class="pi-muted mt-2 mb-1">Thumbnail</div><div class="pi-thumb rm-ratio rm-r1x1"><img src="<?= $e($pend); ?>" alt=""></div></div>
    </div>
    <div class="pi-muted mb-1">Dashboard rotating card</div><?= $cardHtml; ?>
    <form method="post" class="d-flex gap-2 mt-2"><input type="hidden" name="csrf" value="<?= $_SESSION['pi_csrf']; ?>"><input type="hidden" name="id" value="<?= $pid; ?>">
        <button name="do" value="confirm" class="btn btn-success btn-sm">Confirm this image</button><button name="do" value="discard" class="btn btn-outline-secondary btn-sm">Discard</button></form>
</div>
<?php } elseif ($cardHtml) { ?>
<div class="pi-card"><h6>Dashboard rotating card</h6><?= $cardHtml; ?></div>
<?php } ?>
</div>
</div>
<?php include '../../includes/footer.php'; ?>