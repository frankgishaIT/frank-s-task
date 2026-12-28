<?php
/**
 * NEW FILE: portal/learn_institution.php — OUR LEARNERS, for an institution's account in the Customer Portal (spec 24 §15, batch 64).
 * Contracts (seats used, period, invoice) and — only when RISE MOTIVE switched "share results" on for the institution —
 * each member's progress and marks per course, by group. Never answers, files or contact details.
 */
require __DIR__ . '/learn_common.php';
$insts = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_institutions WHERE customer_id = $cid AND status = 'active' ORDER BY name"), MYSQLI_ASSOC);
if (!$insts) { header('Location: learn.php'); exit; }
$I = $insts[0]; foreach ($insts as $x) { if ((int) $x['id'] === (int) ($_GET['inst'] ?? 0)) { $I = $x; } }
$iid = (int) $I['id'];
$groups = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_inst_groups WHERE institution_id = $iid ORDER BY name"), MYSQLI_ASSOC);
$g = (int) ($_GET['group'] ?? 0);
$contracts = mysqli_fetch_all(mysqli_query($conn, "SELECT k.*, p.name pname FROM lc_inst_contracts k JOIN lc_products p ON p.id = k.product_id WHERE k.institution_id = $iid AND k.status <> 'draft' ORDER BY k.ends_on DESC"), MYSQLI_ASSOC);
$res = (int) $I['share_results'] ? lc4_results($conn, $iid, $g ?: null) : [];
portal_log($conn, $cid, 'institution_results_view', $I['name']);
portal_header('Our learners', $me);
portal_alerts();
?>
<h1 class="h4 fw-bold mb-2">RM Learning Centre</h1>
<?php lc3p_tabs('learn_institution.php'); ?>
<?php if (count($insts) > 1) { ?><div class="mb-2 small"><?php foreach ($insts as $x) { ?><a href="?inst=<?= (int) $x['id']; ?>" class="btn btn-sm py-0 <?= (int) $x['id'] === $iid ? 'btn-primary' : 'btn-outline-primary'; ?>"><?= portal_e($x['name']); ?></a> <?php } ?></div><?php } ?>
<h2 class="h6 fw-bold"><?= portal_e($I['name']); ?> — contracts</h2>
<div class="card mb-3"><div class="card-body p-0"><table class="table table-sm small mb-0"><thead><tr><th class="ps-3">Offer</th><th>Period</th><th class="text-center">Seats used</th><th>Invoice</th><th>Status</th></tr></thead><tbody>
<?php foreach ($contracts as $k) { ?><tr><td class="ps-3"><?= portal_e($k['pname']); ?></td><td><?= date('d M Y', strtotime($k['starts_on'])); ?> – <?= date('d M Y', strtotime($k['ends_on'])); ?></td><td class="text-center"><?= lc4_seats_used($conn, (int) $k['id']); ?> / <?= (int) $k['seats']; ?></td>
    <td><?= $k['sale_id'] ? '<a href="invoice.php?id=' . (int) $k['sale_id'] . '">RM' . str_pad((string) $k['sale_id'], 6, '0', STR_PAD_LEFT) . '</a>' : 'Authorised'; ?></td><td><?= portal_e(ucfirst($k['status'])); ?></td></tr><?php } ?>
<?php if (!$contracts) { ?><tr><td colspan="5" class="text-muted ps-3">No contract yet.</td></tr><?php } ?></tbody></table></div></div>
<?php if (!(int) $I['share_results']) { ?><div class="alert alert-light border small">Learner results are not shared with this account. Contact RISE MOTIVE to agree on sharing results.</div>
<?php } else { ?>
<div class="d-flex flex-wrap align-items-center gap-1 mb-2 small"><b class="me-1">Results</b><a href="?inst=<?= $iid; ?>" class="btn btn-sm py-0 <?= $g ? 'btn-outline-primary' : 'btn-primary'; ?>">All</a><?php foreach ($groups as $x) { ?><a href="?inst=<?= $iid; ?>&group=<?= (int) $x['id']; ?>" class="btn btn-sm py-0 <?= $g === (int) $x['id'] ? 'btn-primary' : 'btn-outline-primary'; ?>"><?= portal_e($x['name']); ?></a><?php } ?></div>
<div class="card"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm small mb-0 align-middle"><thead><tr><th class="ps-3">Learner</th><th>Group</th><th>Course</th><th style="width:22%">Progress</th><th class="text-end">Time</th><th class="text-end pe-3">Marks</th></tr></thead><tbody>
<?php foreach ($res as $r) { $m = $r['member']; $cs = $r['courses'] ?: [null]; foreach ($cs as $i => $c) { ?><tr>
    <td class="ps-3"><?= $i ? '' : portal_e($m['display']) . ($m['member_ref'] ? ' <span class="text-muted">' . portal_e($m['member_ref']) . '</span>' : ''); ?></td><td><?= $i ? '' : portal_e($m['gname'] ?? '—'); ?></td>
    <?php if ($c) { ?><td><?= portal_e($c['title']); ?></td><td><?= lc3p_bar($c['pct']); ?><span class="text-muted"><?= $c['done']; ?>/<?= $c['lessons']; ?></span></td><td class="text-end"><?= $c['minutes']; ?> min</td><td class="text-end pe-3"><?= $c['score_pct'] !== null ? $c['score_pct'] . '%' : '—'; ?></td>
    <?php } else { ?><td colspan="4" class="text-muted">No course yet</td><?php } ?></tr><?php } } ?>
<?php if (!$res) { ?><tr><td colspan="6" class="text-muted ps-3">No learner yet.</td></tr><?php } ?></tbody></table></div></div></div>
<?php } ?>
<?php portal_footer();