<?php
$pageSearchScope = 'business_parties';
require '../../config/db.php';
require '../../includes/business_party_helpers.php';
require_role(['Admin', 'Manager']);
require '../../includes/pagination.php';
include '../../includes/header.php'; include '../../includes/sidebar.php';

define('BP_PER_PAGE', pagination_per_page(10)); // CHANGED: rows per page chosen in the list (10 / 20 / 50 / 100)

$typeFilter = $_GET['type'] ?? '';
$whereClause = in_array($typeFilter, ['Supplier', 'Payee', 'Partner', 'Tasker'], true) ? " WHERE type = '" . mysqli_real_escape_string($conn, $typeFilter) . "'" : '';

$currentPage = get_current_page();
$totalRows = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT COUNT(*) AS c FROM business_parties' . $whereClause))['c'];
$totalPages = max(1, (int) ceil($totalRows / BP_PER_PAGE));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * BP_PER_PAGE;

$sql = "SELECT * FROM business_parties" . $whereClause . " ORDER BY type, COALESCE(business_name, name) LIMIT " . BP_PER_PAGE . " OFFSET " . $offset;
$parties = mysqli_query($conn, $sql);
?>
<?php if (isset($_GET['success'])) { ?>
<div class="alert alert-success alert-dismissible fade show" role="alert"><?= htmlspecialchars($_GET['success'], ENT_QUOTES, 'UTF-8'); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php } ?>
<?php if (isset($_GET['error'])) { ?>
<!-- NEW: error messages were not shown on this page. -->
<div class="alert alert-danger alert-dismissible fade show" role="alert"><?= htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
<?php } ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2>RM Business Parties</h2>
    <div class="d-flex gap-2"><?php /* CHANGED (spec 22): compact buttons; Analytics added */ ?>
        <a href="analytics.php" class="btn btn-sm btn-outline-primary"><i class="bi bi-bar-chart-line"></i> Analytics</a>
        <a href="reports.php" class="btn btn-sm btn-outline-primary">Receivables &amp; Payables</a>
        <a href="create.php" class="btn btn-sm btn-primary">+ Add Business Party</a>
    </div>
</div>
<?php /* NEW (spec 22): key figures of the year at a glance (same figures as Receivables & Payables); details in Analytics */
require_once '../../includes/report_helpers.php'; require_once '../../includes/party_report_queries.php';
$bpY = ['from' => date('Y-01-01'), 'to' => date('Y-m-d')];
$bpPay = party_report_build($conn, 'payables', ['period' => 'custom'] + $bpY); $bpRec = party_report_build($conn, 'receivables', ['period' => 'custom'] + $bpY);
$bpAllP = party_report_build($conn, 'payables', ['period' => 'custom', 'from' => '2000-01-01', 'to' => date('Y-m-d')]); $bpAllR = party_report_build($conn, 'receivables', ['period' => 'custom', 'from' => '2000-01-01', 'to' => date('Y-m-d')]);
$bpS = function ($r, $k) { return empty($r['error']) ? array_sum(array_map(function ($x) use ($k) { return (float) $x[$k]; }, $r['rows'])) : 0.0; };
$bpN = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT COUNT(*) n, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) a FROM business_parties'));
$bpTiles = [['Business parties', number_format((int) $bpN['n']), (int) $bpN['a'] . ' active'], ['Paid this year', 'RWF ' . number_format($bpS($bpPay, 'done'), 0), 'payables'], ['Received this year', 'RWF ' . number_format($bpS($bpRec, 'done'), 0), 'receivables'],
    ['Outstanding payables', 'RWF ' . number_format($bpS($bpAllP, 'outstanding'), 0), 'pending approval'], ['Outstanding receivables', 'RWF ' . number_format($bpS($bpAllR, 'outstanding'), 0), 'expected']]; ?>
<div class="row row-cols-2 row-cols-md-3 row-cols-xl-5 g-2 mb-3">
    <?php foreach ($bpTiles as [$l, $v, $n]) { ?>
    <div class="col"><a href="analytics.php" class="text-decoration-none text-reset"><div class="card border-0 shadow-sm h-100 stat-card"><div class="card-body py-2 px-3">
        <div class="small text-muted text-truncate stat-label"><?= htmlspecialchars($l, ENT_QUOTES, 'UTF-8'); ?></div><div class="fw-bold text-nowrap stat-value" style="font-size:1.05rem"><?= htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); ?></div><div class="text-muted text-truncate" style="font-size:11px"><?= htmlspecialchars($n, ENT_QUOTES, 'UTF-8'); ?></div>
    </div></div></a></div>
    <?php } ?>
</div>

<div class="mb-2 d-flex flex-wrap gap-1 bp-filter"><?php /* CHANGED (spec 22): smaller filter buttons */ ?>
    <a href="index.php" class="rm-btn rm-btn-sm <?= $typeFilter === '' ? 'rm-btn-primary' : 'rm-btn-light'; ?>">All</a>
    <a href="index.php?type=Supplier" class="rm-btn rm-btn-sm <?= $typeFilter === 'Supplier' ? 'rm-btn-primary' : 'rm-btn-light'; ?>">RM Suppliers</a>
    <a href="index.php?type=Payee" class="rm-btn rm-btn-sm <?= $typeFilter === 'Payee' ? 'rm-btn-primary' : 'rm-btn-light'; ?>">RM Payees</a>
    <a href="index.php?type=Partner" class="rm-btn rm-btn-sm <?= $typeFilter === 'Partner' ? 'rm-btn-primary' : 'rm-btn-light'; ?>">RM Partners</a>
    <a href="index.php?type=Tasker" class="rm-btn rm-btn-sm <?= $typeFilter === 'Tasker' ? 'rm-btn-primary' : 'rm-btn-light'; ?>">RM Taskers</a><!-- NEW -->
</div>

<div class="card border-0 shadow-sm">
<div class="card-body p-0">
<div id="pageResultsContainer">
<div class="table-responsive">
<table class="table table-bordered table-hover bg-white mb-0">
<tr><th>Type</th><th>Name</th><th>Phone</th><th>Email</th><th>Location</th><th>Status</th><th>Action</th></tr>
<?php if (mysqli_num_rows($parties) === 0) { ?>
<tr><td colspan="7" class="text-center text-muted py-4">No business parties yet.</td></tr>
<?php } ?>
<?php while ($party = mysqli_fetch_assoc($parties)) { ?>
<tr>
    <td><?= business_party_type_badge($party['type']); ?></td>
    <td><?= htmlspecialchars(business_party_display_name($party), ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?= htmlspecialchars($party['phone'], ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?= htmlspecialchars($party['email'] ?: '—', ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?= htmlspecialchars(implode(', ', array_filter([$party['sector'], $party['district'], $party['province']])), ENT_QUOTES, 'UTF-8'); ?></td>
    <td><?php if ($party['is_active']) { ?><span class="badge bg-success">Active</span><?php } else { ?><span class="badge bg-danger">Inactive</span><?php } ?></td>
    <td class="text-nowrap">
        <?php if ($party['type'] === 'Tasker') { /* NEW: an RM Tasker is managed in its profile (services, rates, status) */ ?>
        <a href="../delegations/tasker.php?id=<?= (int) $party['id']; ?>" class="rm-btn rm-btn-warning rm-btn-sm">RM Tasker profile</a>
        <?php } else { ?>
        <a href="edit.php?id=<?= (int) $party['id']; ?>" class="rm-btn rm-btn-warning rm-btn-sm">Edit</a>
        <!-- NEW: this party's payables and receivables, this year -->
        <a href="reports.php?report=<?= $party['type'] === 'Partner' ? 'receivables' : 'payables'; ?>&period=this_year&party_id=<?= (int) $party['id']; ?>" class="rm-btn rm-btn-light rm-btn-sm">Statement</a>
        <a href="deactivate.php?id=<?= (int) $party['id']; ?>" class="rm-btn <?= $party['is_active'] ? 'rm-btn-danger' : 'rm-btn-success'; ?> rm-btn-sm" onclick="return confirm('<?= $party['is_active'] ? 'Deactivate this?' : 'Reactivate this?'; ?>')"><?= $party['is_active'] ? 'Deactivate' : 'Activate'; ?></a>
        <?php } ?>
    </td>
</tr>
<?php } ?>
</table>
</div>
</div>
<div id="pageResultsPagination">
<?php render_pagination($currentPage, $totalPages); ?>
</div>
</div>
</div>
<style>.bp-filter .rm-btn{min-height:0;padding:.28rem .75rem;font-size:.82rem;border-radius:8px}</style>
<?php include '../../includes/footer.php'; ?>