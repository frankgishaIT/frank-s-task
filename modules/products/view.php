<?php
require '../../config/db.php';
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) { header('Location: index.php?success=Invalid item selected.'); exit; }
$statement = mysqli_prepare($conn, 'SELECT * FROM products WHERE id = ?');
mysqli_stmt_bind_param($statement, 'i', $id);
mysqli_stmt_execute($statement);
$product = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));
if (!$product) { header('Location: index.php?success=Item not found.'); exit; }
$isService = $product['item_type'] === 'Service';
include '../../includes/header.php'; include '../../includes/sidebar.php';
?>
<div class="card shadow border-0">
    <div class="card-header bg-white"><h3 class="mb-0"><?= $isService ? 'Service' : 'Item'; ?> Details</h3></div>
    <div class="card-body">
        <?php /* NEW (RM Offerings images): the product image in its presentation view, with the image page */
        require_once __DIR__ . '/../../includes/access_control.php'; require_once __DIR__ . '/../../includes/product_images.php';
        $piUrl = pi_url($conn, (int) $product['id'], rtrim((string) (defined('BASE_URL') ? BASE_URL : ''), '/')); ?>
        <div class="d-flex gap-3 align-items-center mb-3">
            <div style="width:120px;height:120px;border-radius:12px;overflow:hidden;flex-shrink:0;<?= $piUrl ? 'background:#EEF3FF' : 'background:linear-gradient(135deg,#1E2FE0,#0B1A8C);display:flex;align-items:center;justify-content:center;color:#fff;font-size:2rem'; ?>">
                <?= $piUrl ? '<img src="' . htmlspecialchars($piUrl, ENT_QUOTES, 'UTF-8') . '" alt="" style="width:100%;height:100%;object-fit:cover">' : '<i class="bi bi-image"></i>'; ?></div>
            <div><a href="image.php?id=<?= (int) $product['id']; ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-image"></i> <?= $piUrl ? 'Image (preview, replace)' : 'Add an image'; ?></a><?php if (in_array((string) ($_SESSION['user_role'] ?? ''), ['Admin', 'Manager'], true)) { ?> <a href="../tasks/create.php?from=product:<?= (int) $product['id']; ?>" class="btn btn-outline-success btn-sm"><i class="bi bi-bullseye"></i> Task with a target</a><?php } ?>
                <div class="small text-muted mt-1">Shown here and on the Dashboard rotating cards — never on invoices or in tables.</div></div>
        </div>
        <table class="table table-bordered mb-4">
            <tr><th width="220">Type</th><td><span class="badge bg-<?= $isService ? 'info text-dark' : 'primary'; ?>"><?= htmlspecialchars($product['item_type'], ENT_QUOTES, 'UTF-8'); ?></span></td></tr>
            <tr><th>Name</th><td><?= htmlspecialchars($product['product_name'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Code</th><td><?= htmlspecialchars($product['product_code'], ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <tr><th>Description</th><td><?= nl2br(htmlspecialchars($product['description'] ?? '—', ENT_QUOTES, 'UTF-8')); ?></td></tr>
            <?php if (!$isService) { ?>
            <tr><th>Buying Price</th><td>RWF <?= number_format($product['buying_price'], 2); ?></td></tr>
            <?php } ?>
            <tr><th><?= $isService ? 'Price' : 'Selling Price'; ?></th><td>RWF <?= number_format($product['selling_price'], 2); ?></td></tr>
            <?php if (!$isService) { ?>
            <tr><th>Quantity in Stock</th><td><?= (int) $product['quantity']; ?></td></tr>
            <tr><th>Unit</th><td><?= htmlspecialchars($product['unit'] ?? 'Pieces', ENT_QUOTES, 'UTF-8'); ?></td></tr>
            <?php } ?>
            <tr>
                <th>Status</th>
                <td><?= $product['is_active'] ? 'Active' : 'Inactive'; ?></td></tr>
        </table>
        <a href="index.php" class="rm-btn rm-btn-secondary">Back</a>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>