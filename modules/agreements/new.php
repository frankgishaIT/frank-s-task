<?php
/**
 * NEW FILE: modules/agreements/new.php — create an agreement by hand: for a sale (its customer and sold services) or for a customer
 * and a service (e.g. before the sale). Agreements for services set to need one are also created automatically when they are sold.
 */
require __DIR__ . '/common.php';
sa_require($conn, 'create');
$saleId = (int) ($_GET['sale'] ?? 0);
$sale = $saleId ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT s.*, c.name customer FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.id = $saleId AND s.status <> 'Cancelled'")) : null;
$cfg = array_column(sa_rows($conn, 'SELECT product_id FROM sa_services WHERE required = 1'), 'product_id');
$services = sa_rows($conn, "SELECT id, product_name FROM products WHERE is_active = 1 AND item_type = 'Service' ORDER BY product_name");
$customers = $sale ? [] : sa_rows($conn, 'SELECT id, name, phone FROM customers WHERE is_active = 1 ORDER BY name LIMIT 5000');
$lines = $sale ? sa_rows($conn, "SELECT si.id, si.product_id, p.product_name FROM sale_items si JOIN products p ON p.id = si.product_id WHERE si.sale_id = $saleId") : [];
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sa_head($conn, 'new.php', 'New service agreement');
?>
<div class="sa-card sa-form" style="max-width:640px">
<form method="post" action="action.php"><?= sa_csrf_field(); ?><input type="hidden" name="do" value="create">
<?php if ($sale) { ?>
  <input type="hidden" name="sale" value="<?= $saleId; ?>">
  <div class="small mb-2">Sale <b>RM<?= str_pad((string) $saleId, 6, '0', STR_PAD_LEFT); ?></b> · <?= sa_e($sale['customer'] ?: 'walk-in customer'); ?> · RWF <?= number_format((float) $sale['total_amount'], 0); ?></div>
  <?php if (!(int) $sale['customer_id']) { ?><div class="alert alert-warning py-2 small">An agreement needs a registered customer: this sale has none.</div><?php } ?>
  <label>Service sold</label><select name="item" class="form-select mb-2" required><?php foreach ($lines as $l) { ?><option value="<?= (int) $l['id']; ?>"><?= sa_e($l['product_name']); ?><?= in_array($l['product_id'], $cfg) ? ' (needs an agreement)' : ''; ?></option><?php } ?></select>
<?php } else { ?>
  <label>Customer</label><select name="customer" class="form-select mb-2" required><option value="">Choose…</option><?php foreach ($customers as $c) { ?><option value="<?= (int) $c['id']; ?>"><?= sa_e($c['name'] . ($c['phone'] ? ' · ' . $c['phone'] : '')); ?></option><?php } ?></select>
  <label>Service (RM Offerings)</label><select name="product" class="form-select mb-2" required><option value="">Choose…</option><?php foreach ($services as $p) { ?><option value="<?= (int) $p['id']; ?>"><?= sa_e($p['product_name']); ?><?= in_array($p['id'], $cfg) ? ' (needs an agreement)' : ''; ?></option><?php } ?></select>
  <div class="sa-muted mb-2">To link the agreement to a sale and its invoice, open it from the sale (invoice page → Service agreement) or enter the sale number:</div>
  <label>Sale / invoice number (optional)</label><input name="sale_no" class="form-control mb-2" placeholder="RM000123">
<?php } ?>
  <button class="btn btn-primary btn-sm">Create draft</button>
</form></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>