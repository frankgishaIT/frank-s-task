<?php
/**
 * NEW FILE: modules/agreements/index.php — SERVICE AGREEMENTS: all agreements with status, customer, service, sale / invoice,
 * version and signature, filters and a count per status.
 */
require __DIR__ . '/common.php';
sa_require($conn, 'view');
$scope = sa_scope($conn, $SA_ME);
$fs = isset(SA_STATUSES[$_GET['st'] ?? '']) ? $_GET['st'] : (($_GET['st'] ?? '') === 'waiting' ? 'waiting' : '');
$q = trim((string) ($_GET['q'] ?? ''));
$w = [$scope];
if ($fs === 'waiting') { $w[] = "a.status IN ('" . implode("','", SA_AWAITING) . "')"; } elseif ($fs) { $w[] = "a.status = '" . mysqli_real_escape_string($conn, $fs) . "'"; }
if ($q !== '') { $e = mysqli_real_escape_string($conn, $q); $w[] = "(a.number LIKE '%$e%' OR c.name LIKE '%$e%' OR p.product_name LIKE '%$e%' OR c.phone LIKE '%$e%')"; }
$where = implode(' AND ', $w);
$from = "FROM sa_agreements a LEFT JOIN customers c ON c.id = a.customer_id LEFT JOIN products p ON p.id = a.product_id WHERE $where";
$total = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) $from"))[0];
[$page, $per, $off] = tk_paging($total);
[$col, $dir] = tk_sort(['date' => 'a.id', 'number' => 'a.number', 'customer' => 'c.name', 'status' => 'a.status'], 'date', 'desc');
$rows = sa_rows($conn, "SELECT a.*, c.name customer, p.product_name $from ORDER BY $col $dir LIMIT $per OFFSET $off");
$counts = array_column(sa_rows($conn, "SELECT a.status, COUNT(*) n FROM sa_agreements a WHERE $scope GROUP BY a.status"), 'n', 'status');
$noTpl = !de_pick($conn, 'service_agreement');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sa_head($conn, 'index.php', 'Service Agreements');
?>
<?php if ($noTpl) { ?><div class="alert alert-warning py-2 small">No service agreement template is active yet. Agreements are created as drafts but cannot be generated until a template has been reviewed by qualified legal personnel and activated in <a href="../doc_templates/index.php">Document Templates</a>.</div><?php } ?>
<div class="d-flex flex-wrap gap-1 mb-2">
  <a class="btn btn-sm <?= $fs === '' ? 'btn-primary' : 'btn-light border'; ?>" href="?">All (<?= array_sum($counts); ?>)</a>
  <a class="btn btn-sm <?= $fs === 'waiting' ? 'btn-primary' : 'btn-light border'; ?>" href="?st=waiting">Waiting for signature (<?= array_sum(array_intersect_key($counts, array_flip(SA_AWAITING))); ?>)</a>
  <?php foreach (array_keys(SA_STATUSES) as $s) { if (empty($counts[$s])) { continue; } ?><a class="btn btn-sm <?= $fs === $s ? 'btn-primary' : 'btn-light border'; ?>" href="?st=<?= urlencode($s); ?>"><?= sa_e($s); ?> (<?= (int) $counts[$s]; ?>)</a><?php } ?>
</div>
<form class="d-flex gap-2 mb-2" method="get"><input type="hidden" name="st" value="<?= sa_e($fs); ?>"><input name="q" value="<?= sa_e($q); ?>" class="form-control form-control-sm" style="max-width:320px" placeholder="Number, customer, phone or service"><button class="btn btn-outline-primary btn-sm">Search</button></form>
<div class="sa-card p-0"><div class="table-responsive"><table class="table sa-tbl mb-0" data-no-pager>
<thead><tr><?= tk_th('Number', 'number'); ?><?= tk_th('Customer', 'customer'); ?><th>Service</th><th>Sale / invoice</th><th>Version</th><?= tk_th('Status', 'status'); ?><?= tk_th('Created', 'date'); ?></tr></thead><tbody>
<?php if (!$rows) { ?><tr><td colspan="7" class="sa-muted">No agreement.</td></tr><?php } ?>
<?php foreach ($rows as $r) { ?><tr>
  <td><a href="view.php?id=<?= (int) $r['id']; ?>" class="fw-semibold"><?= sa_e($r['number']); ?></a><?= $r['source'] === 'auto' ? ' <span class="sa-muted">auto</span>' : ''; ?></td>
  <td><?= sa_e($r['customer']); ?></td><td><?= sa_e($r['product_name']); ?></td>
  <td><?= $r['sale_id'] ? '<a href="../sales/invoice.php?id=' . (int) $r['sale_id'] . '">RM' . str_pad((string) $r['sale_id'], 6, '0', STR_PAD_LEFT) . '</a>' : '—'; ?></td>
  <td><?= (int) $r['version'] ? 'v' . (int) $r['version'] : '—'; ?><?= $r['signed_version'] && (int) $r['signed_version'] !== (int) $r['version'] ? ' <span class="sa-muted">(v' . (int) $r['signed_version'] . ' signed)</span>' : ''; ?></td>
  <td><?= sa_pill($r['status']); ?><?= $r['expires_at'] && in_array($r['status'], SA_AWAITING, true) ? ' <span class="sa-muted">until ' . date('d M', strtotime($r['expires_at'])) . '</span>' : ''; ?></td>
  <td class="sa-muted"><?= date('d M Y', strtotime($r['created_at'])); ?></td></tr><?php } ?>
</tbody></table></div></div>
<?= tk_nav($total, $page, $per, 'agreements'); ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>