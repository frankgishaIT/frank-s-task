<?php
/**
 * NEW FILE: modules/sales/proforma_terms.php — PROFORMA TERMS & CONDITIONS (Admin).
 * The company-wide standard terms printed on every proforma (one per line; {valid_until} and {ref} are filled in), and
 * extra terms per product / service, added only to proformas that contain it. Terms for one transaction are typed on the
 * proforma itself ("Specific terms or notes"). Changes apply to proformas printed from now on; every change is logged.
 */
require '../../config/db.php';
require_role(['Admin']);
require_once '../../includes/access_control.php';
require_once '../../includes/proforma_helpers.php';
pf_ensure($conn);
$e = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); };
$me = (int) current_user_id();
if (empty($_SESSION['pf_csrf'])) { $_SESSION['pf_csrf'] = bin2hex(random_bytes(16)); }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($_SESSION['pf_csrf'], (string) ($_POST['csrf'] ?? ''))) {
    $std = trim(str_replace("\r", '', mb_substr((string) ($_POST['standard'] ?? ''), 0, 5000)));
    if ($std === '') { header('Location: proforma_terms.php?error=' . urlencode('Keep at least one standard term (or press "Restore the defaults").')); exit; }
    if (!empty($_POST['restore'])) { $std = PF_DEFAULT_TERMS; }
    if ($std !== (pf_terms_get($conn, 'standard') ?? PF_DEFAULT_TERMS)) { pf_terms_set($conn, 'standard', $std, $me); access_log($conn, $me, null, null, 'Proforma terms', 'Standard proforma terms changed'); }
    foreach ((array) ($_POST['svc'] ?? []) as $pid => $txt) {
        $pid = (int) $pid; $txt = trim(str_replace("\r", '', mb_substr((string) $txt, 0, 2000)));
        if ($pid > 0 && $txt !== (string) pf_terms_get($conn, 'product:' . $pid)) { pf_terms_set($conn, 'product:' . $pid, $txt, $me); access_log($conn, $me, null, null, 'Proforma terms', 'Proforma terms for product #' . $pid . ' changed'); }
    }
    header('Location: proforma_terms.php?success=' . urlencode('Saved. New proforma documents use these terms.')); exit;
}
$std = pf_terms_get($conn, 'standard') ?? PF_DEFAULT_TERMS;
$products = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, product_name, item_type FROM products WHERE is_active = 1 ORDER BY item_type DESC, product_name'), MYSQLI_ASSOC);
include '../../includes/header.php'; include '../../includes/sidebar.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2">
  <div><h3 class="mb-0">Proforma terms &amp; conditions</h3><div class="small text-muted">Printed on every proforma invoice, after the payment methods and the issuer.</div></div>
  <a href="proformas.php" class="btn btn-light border btn-sm">Proformas</a>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { ?><div class="alert alert-<?= $c; ?> py-2 small"><?= $e($_GET[$k]); ?></div><?php } } ?>
<form method="post"><input type="hidden" name="csrf" value="<?= $e($_SESSION['pf_csrf']); ?>">
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
  <h6>Standard terms (company-wide) <span class="small text-muted fw-normal">— one per line; {valid_until} = validity date, {ref} = proforma number</span></h6>
  <textarea name="standard" rows="7" class="form-control form-control-sm"><?= $e($std); ?></textarea>
  <label class="small mt-1"><input type="checkbox" name="restore" value="1"> Restore the defaults</label>
</div></div>
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
  <h6>Extra terms per product / service <span class="small text-muted fw-normal">— added only when the proforma contains it (e.g. "Hosting is renewed yearly", "Delivery within 5 working days")</span></h6>
  <div style="max-height:520px;overflow:auto"><table class="table table-sm mb-0" data-no-pager>
  <?php foreach ($products as $p) { $v = (string) pf_terms_get($conn, 'product:' . (int) $p['id']); ?><tr><td style="width:32%" class="small"><?= $e($p['product_name']); ?> <span class="text-muted">(<?= $e($p['item_type']); ?>)</span></td>
    <td><textarea name="svc[<?= (int) $p['id']; ?>]" rows="<?= $v !== '' ? 2 : 1; ?>" class="form-control form-control-sm" placeholder="No extra term"><?= $e($v); ?></textarea></td></tr><?php } ?>
  </table></div>
</div></div>
<button class="btn btn-primary btn-sm">Save</button>
</form>
<?php include '../../includes/footer.php'; ?>