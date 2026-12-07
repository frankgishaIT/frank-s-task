<?php
// NEW FILE: portal/invoice.php — one invoice / receipt of the signed-in customer (printable).
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/portal_pdf_viewer.php'; // NEW (Task 6, spec 19)
$sale = portal_own_sale($conn, $cid, (string) ($_GET['id'] ?? ''));
if (!$sale) { header('Location: lookup.php'); exit; }
$sid = (int) $sale['id'];
portal_log($conn, $cid, 'invoice_viewed', portal_sale_number($sid));
$items = mysqli_fetch_all(mysqli_query($conn, "SELECT si.*, COALESCE(NULLIF(si.service_name, ''), p.product_name) AS product_name, p.unit FROM sale_items si LEFT JOIN products p ON p.id = si.product_id WHERE si.sale_id = $sid ORDER BY si.id"), MYSQLI_ASSOC);
$bal = portal_sale_balance($sale);
$charges = round((float) ($sale['charges_accrued'] ?? 0) - (float) ($sale['charges_paid'] ?? 0), 2);
$isReceipt = $bal <= 0.009;
portal_header(($isReceipt ? 'Receipt ' : 'Invoice ') . portal_sale_number($sid), $me);
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><a href="history.php" class="small">&larr; My invoices</a>
    <div class="d-flex flex-wrap gap-2">
        <a href="ebm.php?invoice=<?= urlencode(portal_sale_number($sid)); ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-receipt-cutoff me-1"></i>Request EBM receipt</a>
    </div></div>
<h1 class="p-title mb-2"><?= $isReceipt ? 'Receipt' : 'Invoice'; ?> <?= portal_sale_number($sid); ?></h1>
<div class="text-center small text-muted mb-3">A copy of your original RISE MOTIVE <?= $isReceipt ? 'receipt' : 'invoice'; ?>, marked "COPY". <?= $bal > 0.009 ? 'Balance due: <strong class="text-danger">' . portal_money($bal) . '</strong>.' : 'Paid in full.'; ?></div>
<!-- CHANGED (Task 6, spec 19): the copy itself (same layout as the original, with the COPY watermark), drawn at the width of the
     screen on every device (phones could not show it in a frame). Open (full screen / print) and Download are on its bar. -->
<?= portal_pdf_viewer('invoice_pdf.php?id=' . $sid, ($isReceipt ? 'Receipt ' : 'Invoice ') . portal_sale_number($sid) . ' (copy)', 'invoice_pdf.php?id=' . $sid, 'invoice_pdf.php?id=' . $sid . '&download=1'); ?>
<div class="small text-muted mt-2">This copy is not an RRA/EBM tax invoice. Need the official EBM receipt? <a href="ebm.php?invoice=<?= urlencode(portal_sale_number($sid)); ?>">Request it here</a>.</div>
<?php portal_footer();