<?php
// NEW FILE: portal/opportunities.php — JOB OPPORTUNITIES at RISE MOTIVE for signed-in customers: open opportunities (cards), details,
// apply (details pre-filled from the customer record), and the customer's own applications with their progress.
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/sb_recruit.php';
sbr_ensure($conn);
$err = ''; $msg = ''; $old = [];
$opp = !empty($_GET['id']) ? sbr_opp($conn, (int) $_GET['id']) : null;
if ($opp && !((int) $opp['show_portal'] && in_array($opp['status'], ['Published', 'Paused', 'Closed'], true))) { $opp = null; }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'apply') {
    $old = $_POST;
    try {
        if (!portal_csrf_ok()) { throw new RuntimeException('Your session expired. Please try again.'); }
        if (!empty($_POST['website'])) { throw new RuntimeException('Your application could not be sent.'); }
        $opp = sbr_opp($conn, (int) ($_POST['opp'] ?? 0));
        if (!$opp || !(int) $opp['show_portal']) { throw new RuntimeException('This opportunity is not available.'); }
        $r = sbr_submit($conn, $opp, $_POST, $_FILES, $me, 'portal');
        portal_log($conn, $cid, 'job_application', $r['ref']);
        header('Location: opportunities.php?sent=' . urlencode($r['ref']) . ($r['duplicate'] ? '&dup=1' : '')); exit;
    } catch (RuntimeException $e) { $err = $e->getMessage(); }
}
$list = sbr_open_list($conn, 'portal', 'opportunities.php?id=%d', 'learning.php?tab=internships&post=%d');
$mine = mysqli_fetch_all(mysqli_query($conn, "SELECT a.*, o.title, o.type FROM sb_applications a JOIN sb_opportunities o ON o.id = a.opp_id WHERE a.customer_id = $cid ORDER BY a.id DESC"), MYSQLI_ASSOC);
portal_header('Job Opportunities', $me);
portal_alerts();
?>
<h1 class="p-title">Work with RISE MOTIVE</h1>
<?php if (!empty($_GET['sent'])) { ?><div class="alert alert-success"><?= !empty($_GET['dup']) ? 'You already applied for this opportunity.' : 'Thank you! Your application was received.'; ?> Reference <b><?= portal_e($_GET['sent']); ?></b>. You will be notified here as it progresses.</div><?php } ?>
<?php if ($err) { ?><div class="alert alert-danger"><?= portal_e($err); ?></div><?php } ?>

<?php if ($opp) { [$isOpen, $why] = sbr_is_open($opp); ?>
<div class="mb-2"><a href="opportunities.php" class="text-decoration-none"><i class="bi bi-arrow-left"></i> All opportunities</a></div>
<div class="card mb-3"><div class="card-body p-4">
    <span class="badge rounded-pill" style="background:#EEF3FF;color:#1E2FE0"><?= portal_e($opp['type']); ?></span>
    <h2 class="h4 fw-bold mt-2 mb-1" style="color:#0B1A8C"><?= portal_e($opp['title']); ?></h2>
    <div class="small text-muted mb-3"><?= portal_e(trim(($opp['department'] ?? '') . ($opp['places'] ? ' · ' . (int) $opp['places'] . ' place(s)' : '') . ($opp['start_date'] ? ' · starts ' . date('d M Y', strtotime($opp['start_date'])) : ''), ' ·')); ?>
        <?= $opp['apply_close'] ? ' · <b>apply by ' . date('d M Y', strtotime($opp['apply_close'])) . '</b>' : ''; ?></div>
    <p class="fw-semibold"><?= portal_e($opp['summary']); ?></p>
    <?php if ($opp['description']) { ?><div style="white-space:pre-line" class="mb-2"><?= portal_e($opp['description']); ?></div><?php } ?>
    <?php if (sbr_lines($opp['requirements'])) { ?><div class="fw-bold mt-2">Key requirements</div><ul><?php foreach (sbr_lines($opp['requirements']) as $r) { ?><li><?= portal_e($r); ?></li><?php } ?></ul><?php } ?>
    <?php if ($opp['how_to_apply']) { ?><div class="fw-bold">How to apply</div><div style="white-space:pre-line" class="mb-2"><?= portal_e($opp['how_to_apply']); ?></div><?php } ?>
    <?php if (!$isOpen) { ?><div class="alert alert-secondary mb-0"><?= portal_e($why); ?></div>
    <?php } else { ?><hr><?= sbr_form($conn, $opp, $old, ['full_name' => $me['name'] ?? '', 'phone' => $me['phone'] ?? '', 'email' => $me['email'] ?? ''], portal_csrf_field()); ?><?php } ?>
</div></div>
<?php } else { ?>
<p class="text-center text-muted mb-3">Our customers often have exactly the skills we need. When RISE MOTIVE is recruiting, the opportunities appear here.</p>
<?php if (!$list) { ?><div class="card mb-3"><div class="card-body text-center text-muted py-4"><i class="bi bi-briefcase fs-2 d-block mb-1"></i>No opportunity is open at the moment. Please check again later.</div></div>
<?php } else { ?><div class="row g-3 mb-4"><?php foreach ($list as $o) { ?><div class="col-md-6 col-xl-4"><?= sbr_card($o, $o['kind'] === 'internship' ? 'See internship' : 'View & apply'); ?></div><?php } ?></div><?php } ?>
<?php } ?>

<?php if ($mine) { ?>
<div class="card overflow-hidden mb-3"><div class="p-bar px-4 py-3 text-white fw-bold" style="background:linear-gradient(90deg, #0B1A8C, #1E2FE0);"><i class="bi bi-briefcase me-2"></i>My applications</div>
<div class="table-responsive"><table class="table mb-0 align-middle"><tr class="fw-bold"><th class="ps-4">Reference</th><th>Opportunity</th><th>Sent</th><th>Status</th></tr>
<?php foreach ($mine as $a) { $log = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sb_app_log WHERE app_id = ' . (int) $a['id'] . ' AND public = 1 ORDER BY id DESC LIMIT 1'), MYSQLI_ASSOC); ?>
    <tr><td class="ps-4 font-monospace"><?= portal_e($a['ref']); ?></td><td><?= portal_e($a['title']); ?><div class="small text-muted"><?= portal_e($a['type']); ?></div></td><td class="text-nowrap"><?= date('d M Y', strtotime($a['created_at'])); ?></td>
        <td><span class="fw-semibold"><?= portal_e($a['status']); ?></span><?php if ($log && $log[0]['note'] && $log[0]['to_status'] === $a['status']) { ?><div class="small text-muted"><?= portal_e($log[0]['note']); ?></div><?php } elseif (isset(SBR_PUBLIC_NOTE[$a['status']])) { ?><div class="small text-muted"><?= portal_e(SBR_PUBLIC_NOTE[$a['status']]); ?></div><?php } ?></td></tr>
<?php } ?></table></div></div>
<?php } ?>
<?php portal_footer();