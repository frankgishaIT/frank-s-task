<?php
/**
 * NEW FILE: modules/skillbank/referral.php — SUPERVISOR REVIEW of a Potential Missed Internal Opportunity.
 * Shows the requested service, the employee's explanation, the matching internal employees with their verification status,
 * workload and availability AT THE TIME (snapshot), system / operational limitations and evidence; the supervisor records the
 * conclusion. A matching verified skill is never by itself proof of misconduct.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_match.php';
sb_require($conn, 'view');
sbm_ensure($conn);
$r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT r.*, p.product_name, u.names recorder, c.name customer FROM sb_referrals r LEFT JOIN products p ON p.id = r.product_id LEFT JOIN users u ON u.id = r.user_id
    LEFT JOIN customers c ON c.id = r.customer_id WHERE r.id = ' . (int) ($_GET['id'] ?? 0)));
if (!$r) { sb_go('referrals.php', 'error', 'Case not found.'); }
$own = (int) $r['user_id'] === $SB_ME;
$rev = sbc($conn, 'review');
if (!$own && !$rev) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
$snap = json_decode((string) $r['snapshot'], true) ?: ['employees' => []];
$names = sb_users($conn);
$open = in_array($r['status'], ['Awaiting review', 'Pending Further Investigation'], true);
$srcLink = $r['kind'] === 'delegation' && $r['ref_id'] ? '../delegations/view.php?id=' . (int) $r['ref_id'] : ($r['kind'] === 'unavailable' ? '../delegations/lost.php' : '');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'referrals.php', 'Referral review #' . (int) $r['id'], ($r['product_name'] ?: $r['service_text']) . ' · ' . date('d M Y H:i', strtotime($r['created_at'])));
?>
<div class="mb-2"><a href="referrals.php" class="small text-decoration-none">← External referrals</a> · <?= sbm_status_pill($r['outcome'] ?: $r['status']); ?></div>
<div class="row g-3">
<div class="col-lg-7">
<div class="sb-card"><h6>The request</h6><table class="table sb-tbl mb-0">
    <tr><th style="width:34%">Service</th><td><?= sb_e($r['product_name'] ?: $r['service_text']); ?></td></tr>
    <tr><th>Source</th><td><?= sb_e(['delegation' => 'Delegated to an RM Tasker', 'unavailable' => 'Recorded as an unavailable request', 'manual' => 'External referral recorded by the employee'][$r['kind']] ?? $r['kind']); ?>
        <?= $srcLink ? ' · <a href="' . sb_e($srcLink) . '">open the record</a>' : ''; ?></td></tr>
    <tr><th>Customer</th><td><?= sb_e($r['customer'] ?: ($r['customer_name'] ?: 'Walk-in')); ?></td></tr>
    <tr><th>Value</th><td><?= $r['revenue'] !== null ? 'RWF ' . number_format((float) $r['revenue'], 0) : '—'; ?></td></tr>
    <tr><th>Recorded by</th><td><?= sb_e($r['recorder']); ?></td></tr>
</table></div>
<div class="sb-card"><h6>Employee's explanation</h6><div class="small"><b><?= sb_e($r['category']); ?></b></div><div class="small" style="white-space:pre-line"><?= sb_e($r['explanation']); ?></div>
    <?php if ($r['limitations']) { ?><div class="small mt-1"><span class="text-muted">System / operational limitations:</span> <?= sb_e($r['limitations']); ?></div><?php } ?></div>
<div class="sb-card"><h6>Internal employees with matching verified skills — at the time of the request</h6>
<?php if (!$snap['employees']) { ?><div class="sb-muted">None recorded.</div><?php } else { ?>
<table class="table sb-tbl mb-0"><tr><th>Employee</th><th>Skills</th><th class="text-end">Open tasks</th><th>Availability</th></tr>
<?php foreach ($snap['employees'] as $e) { ?><tr><td><?= sb_e($e['name']); ?></td><td class="small"><?= sb_e(implode(', ', array_map(function ($s) { return $s['name'] . ': ' . $s['status'] . (!empty($s['level']) ? ' (' . (SB_LEVELS[(int) $s['level']] ?? '') . ')' : ''); }, $e['skills']))); ?></td>
    <td class="text-end"><?= (int) $e['open']; ?><?= (int) $e['late'] ? ' <span class="text-danger small">(' . (int) $e['late'] . ' overdue)</span>' : ''; ?></td><td class="small"><?= $e['on_leave'] ? 'On approved leave' : 'Available'; ?></td></tr><?php } ?>
</table><?php } ?>
<div class="sb-legend mt-1">A matching verified skill alone is not proof of misconduct: authorisation, tools, equipment, workload and the customer's situation can be legitimate reasons.</div>
</div>
</div>
<div class="col-lg-5">
<?php if ($rev && $open && !$own) { ?>
<div class="sb-card"><h6>Supervisor review</h6>
<form method="post" action="action.php" enctype="multipart/form-data" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="ref_review"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>">
    <div class="mb-1"><label>Conclusion *</label><select name="outcome" class="form-select" required><option value="">Choose…</option><?php foreach (SBM_REFERRAL_OUTCOMES as $o) { ?><option<?= $r['outcome'] === $o ? ' selected' : ''; ?>><?= sb_e($o); ?></option><?php } ?></select></div>
    <div class="mb-1"><label>Review note * (what you checked, what was decided)</label><textarea name="note" class="form-control" rows="3" required maxlength="2000"></textarea></div>
    <div class="mb-1"><label>Supporting evidence (optional)</label><input type="file" name="evidence" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>
    <button class="btn btn-primary btn-sm">Record the review</button></form></div>
<?php } elseif ($rev && $own && $open) { ?><div class="sb-card sb-muted">You recorded this case; another supervisor reviews it.</div><?php } ?>
<?php if ($r['outcome']) { ?><div class="sb-card"><h6>Review</h6><div class="small"><?= sbm_status_pill($r['outcome']); ?> by <?= sb_e($names[(int) $r['reviewed_by']] ?? ''); ?> · <?= $r['reviewed_at'] ? date('d M Y H:i', strtotime($r['reviewed_at'])) : ''; ?></div>
    <div class="small mt-1" style="white-space:pre-line"><?= sb_e($r['review_note']); ?></div><?= $r['evidence_ref'] ? '<a class="small" target="_blank" href="file.php?ref=' . urlencode($r['evidence_ref']) . '">evidence</a>' : ''; ?></div><?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>