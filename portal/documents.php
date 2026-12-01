<?php
// NEW FILE: portal/documents.php — documents RISE MOTIVE published to this customer.
require __DIR__ . '/portal_start.php';
$docs = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM portal_documents WHERE customer_id = $cid AND unpublished_at IS NULL ORDER BY published_at DESC"), MYSQLI_ASSOC);
// NEW (Part H): documents MY MOTIVE generated for this customer, each opened through its own page (agreements, admission letters, certificates).
$gen = [];
try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT a.id, a.number, a.status, a.signed_version, a.updated_at, a.created_at, p.product_name FROM sa_agreements a LEFT JOIN products p ON p.id = a.product_id WHERE a.customer_id = $cid AND (a.status IN ('Awaiting Customer Review', 'Awaiting Electronic Signature', 'Signed Electronically', 'Signed Physically', 'Rejected', 'Expired') OR a.signed_version IS NOT NULL)"), MYSQLI_ASSOC) as $g) {
    $gen[] = ['Service agreement ' . $g['number'] . ' · ' . $g['product_name'], $g['signed_version'] ? 'Signed (version ' . (int) $g['signed_version'] . ')' : $g['status'], $g['updated_at'] ?: $g['created_at'], 'agreements.php?id=' . (int) $g['id']]; } } catch (Throwable $e) { }
try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT ref, updated_at, created_at FROM lc_applications WHERE customer_id = $cid AND status = 'Accepted'"), MYSQLI_ASSOC) as $g) {
    $gen[] = ['Admission letter · ' . $g['ref'], 'Admitted', $g['updated_at'] ?? $g['created_at'], 'learning_doc.php?type=admission&app=' . urlencode($g['ref'])]; } } catch (Throwable $e) { }
try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, number, course_title, issued_at FROM lc_certificates WHERE customer_id = $cid AND status = 'Valid'"), MYSQLI_ASSOC) as $g) {
    $gen[] = ['Certificate ' . $g['number'] . ' · ' . $g['course_title'], 'Valid', $g['issued_at'], 'learning_doc.php?type=certificate&id=' . (int) $g['id']]; } } catch (Throwable $e) { }
usort($gen, function ($x, $y) { return strcmp((string) $y[2], (string) $x[2]); });
portal_header('My documents', $me);
?>
<h1 class="h5 mb-3">My documents</h1>
<?php if ($gen) { ?><div class="card mb-3"><div class="card-body"><div class="fw-semibold mb-2">Issued to you by RISE MOTIVE</div><div class="table-responsive"><table class="table mb-0 align-middle">
    <?php foreach ($gen as $g) { ?><tr><td><i class="bi bi-file-earmark-check me-1"></i><?= portal_e($g[0]); ?></td><td class="small text-muted"><?= portal_e($g[1]); ?></td><td class="small"><?= $g[2] ? date('d M Y', strtotime($g[2])) : ''; ?></td>
        <td><a href="<?= portal_e($g[3]); ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-box-arrow-up-right"></i> Open</a></td></tr><?php } ?></table></div></div></div><?php } ?>
<div class="card"><div class="card-body"><div class="table-responsive"><table class="table mb-0 align-middle">
    <tr><th>Document</th><th>Category</th><th>Date</th><th></th></tr>
    <?php if (!$docs) { ?><tr><td colspan="4" class="text-muted">No documents have been shared with you yet. Need one? <a href="requests.php">Send a request</a>.</td></tr><?php } ?>
    <?php foreach ($docs as $d) { ?>
    <tr><td><i class="bi bi-file-earmark-text me-1"></i><?= portal_e($d['title']); ?><?php if ($d['note']) { ?><div class="small text-muted"><?= portal_e($d['note']); ?></div><?php } ?></td>
        <td><?= portal_e($d['category']); ?></td><td><?= date('d M Y', strtotime($d['published_at'])); ?></td>
        <td><a href="document_file.php?id=<?= (int) $d['id']; ?>" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener"><i class="bi bi-download"></i> Open</a></td></tr>
    <?php } ?></table></div></div></div>
<?php portal_footer();