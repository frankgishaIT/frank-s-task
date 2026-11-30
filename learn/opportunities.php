<?php
/**
 * NEW FILE: learn/opportunities.php — WORK WITH RISE MOTIVE (public, no account): open job opportunities and internships,
 * details, the application form (skills declared go to RM SkillBank as "Declared"), and checking an application with its
 * reference + telephone. Customers with a portal account can also apply in the RM Customer Portal.
 */
require __DIR__ . '/lc_public.php';
require_once __DIR__ . '/../includes/sb_recruit.php';
sbr_ensure($conn);
lcp_track_source();
$opp = !empty($_GET['id']) ? sbr_opp($conn, (int) $_GET['id']) : null;
if ($opp && !((int) $opp['show_learning'] && in_array($opp['status'], ['Published', 'Paused', 'Closed'], true))) { $opp = null; }
$msg = ''; $err = ''; $found = null; $old = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    try {
        if (!lcp_csrf_ok()) { throw new RuntimeException('Your session expired. Please try again.'); }
        if ($do === 'apply') {
            $old = $_POST;
            $opp = sbr_opp($conn, (int) ($_POST['opp'] ?? 0));
            if (!$opp || !(int) $opp['show_learning']) { throw new RuntimeException('This opportunity is not available.'); }
            if (!empty($_POST['website'])) { throw new RuntimeException('Your application could not be sent.'); }
            if (!lc_rate_ok($conn, 'jobapply', 5, 60)) { throw new RuntimeException('Too many applications from this connection. Please try again later.'); }
            lc_rate_hit($conn, 'jobapply');
            $r = sbr_submit($conn, $opp, $_POST, $_FILES, null, 'learning');
            $msg = ($r['duplicate'] ? 'You already applied for this opportunity. ' : 'Application received. ') . 'Your reference is ' . $r['ref'] . '. Keep it with your telephone number to check your application on this page.';
            $opp = null; $old = [];
        } elseif ($do === 'check') {
            if (!lc_rate_ok($conn, 'jobcheck', 10, 15)) { throw new RuntimeException('Too many attempts. Please wait 15 minutes.'); }
            lc_rate_hit($conn, 'jobcheck');
            $ref = strtoupper(trim((string) ($_POST['ref'] ?? ''))); $key = sbr_phone_key((string) ($_POST['phone'] ?? ''));
            $s = mysqli_prepare($conn, 'SELECT id FROM sb_applications WHERE ref = ? AND phone_key = ?'); mysqli_stmt_bind_param($s, 'ss', $ref, $key); mysqli_stmt_execute($s);
            $id = (int) (mysqli_fetch_row(mysqli_stmt_get_result($s))[0] ?? 0);
            if (!$id || strlen($key) !== 9) { throw new RuntimeException('No application matches this reference and telephone number.'); }
            $found = sbr_app($conn, $id);
        }
    } catch (RuntimeException $e) { $err = $e->getMessage(); }
}
$list = sbr_open_list($conn, 'learning', 'opportunities.php?id=%d', 'internships.php?post=%d');
lcp_header($conn, ['title' => $opp ? $opp['title'] : 'Work with RISE MOTIVE', 'description' => $opp ? $opp['summary'] : 'Job opportunities and internships at RISE MOTIVE Ltd.', 'url' => lc_public_base($conn) . '/opportunities.php' . ($opp ? '?id=' . (int) $opp['id'] : '')]);
?>
<div class="container py-4" style="max-width:1000px;">
    <h1 class="h3 fw-bold" style="color:var(--d)">Work with RISE MOTIVE</h1>
    <p class="text-muted">Jobs, temporary assignments and internships. Apply online — no account needed.</p>
    <?php if ($msg) { ?><div class="alert alert-success"><?= lc_e($msg); ?></div><?php } ?>
    <?php if ($err) { ?><div class="alert alert-danger"><?= lc_e($err); ?></div><?php } ?>
    <?php if ($found) { $log = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sb_app_log WHERE app_id = ' . (int) $found['id'] . ' AND public = 1 ORDER BY id DESC'), MYSQLI_ASSOC); ?>
    <div class="card mb-3"><div class="card-body"><div class="small text-muted">Application <?= lc_e($found['ref']); ?></div><div class="h5 fw-bold"><?= lc_e($found['opp_title']); ?></div>
        <span class="badge bg-primary fs-6"><?= lc_e($found['status']); ?></span><?php if (isset(SBR_PUBLIC_NOTE[$found['status']])) { ?><div class="small mt-1"><?= lc_e(SBR_PUBLIC_NOTE[$found['status']]); ?></div><?php } ?>
        <?php foreach ($log as $l) { ?><div class="small border-top py-1 mt-1"><span class="text-muted"><?= date('d M Y', strtotime($l['created_at'])); ?></span> <strong><?= lc_e($l['to_status']); ?></strong> <?= lc_e($l['note']); ?></div><?php } ?>
    </div></div>
    <?php } ?>
    <?php if ($opp) { [$isOpen, $why] = sbr_is_open($opp); ?>
    <div class="card mb-3"><div class="card-body p-4">
        <div class="small"><a href="opportunities.php"><?= lcp_i('arrow-left'); ?> All opportunities</a></div>
        <span class="badge rounded-pill mt-2" style="background:#EEF3FF;color:#1E2FE0"><?= lc_e($opp['type']); ?></span>
        <h2 class="h4 fw-bold mt-1"><?= lc_e($opp['title']); ?></h2>
        <div class="small text-muted mb-2"><?= lc_e(trim(($opp['department'] ?? '') . ($opp['places'] ? ' · ' . (int) $opp['places'] . ' place(s)' : '') . ($opp['start_date'] ? ' · starts ' . date('d M Y', strtotime($opp['start_date'])) : ''), ' ·')); ?>
            <?= $opp['apply_close'] ? ' · <b>apply by ' . date('d M Y', strtotime($opp['apply_close'])) . '</b>' : ''; ?></div>
        <p class="fw-semibold"><?= lc_e($opp['summary']); ?></p>
        <?php if ($opp['description']) { ?><div style="white-space:pre-line;" class="mb-2"><?= lc_e($opp['description']); ?></div><?php } ?>
        <?php if (sbr_lines($opp['requirements'])) { ?><div class="fw-semibold mt-2">Key requirements</div><ul><?php foreach (sbr_lines($opp['requirements']) as $r) { ?><li><?= lc_e($r); ?></li><?php } ?></ul><?php } ?>
        <?php if ($opp['how_to_apply']) { ?><div class="fw-semibold">How to apply</div><div style="white-space:pre-line;" class="mb-2"><?= lc_e($opp['how_to_apply']); ?></div><?php } ?>
        <?php if (!$isOpen) { ?><div class="alert alert-secondary mb-0"><?= lc_e($why); ?></div>
        <?php } else { ?><hr><?= sbr_form($conn, $opp, $old, [], '<input type="hidden" name="csrf" value="' . lc_e(lcp_csrf()) . '">'); ?>
            <div class="small text-muted mt-2">Already a RISE MOTIVE customer? You can also apply from the <a href="<?= lc_e(lcp_portal_url($conn)); ?>">RM Customer Portal</a>.</div><?php } ?>
    </div></div>
    <?php } else { ?>
    <div class="row g-3 mb-3"><?php foreach ($list as $o) { ?><div class="col-md-6 col-lg-4"><?= sbr_card($o, $o['kind'] === 'internship' ? 'See internship' : 'View & apply'); ?></div><?php } ?>
        <?php if (!$list) { ?><div class="col-12"><div class="card"><div class="card-body text-center text-muted py-4">No opportunity is open at the moment. Please check again later.</div></div></div><?php } ?></div>
    <?php } ?>
    <div class="card"><div class="card-body"><div class="fw-semibold mb-2">Check my job application</div>
        <form method="POST" class="row g-2"><input type="hidden" name="csrf" value="<?= lc_e(lcp_csrf()); ?>"><input type="hidden" name="do" value="check">
            <div class="col-md-5"><input name="ref" class="form-control font-monospace text-uppercase" placeholder="RMJ<?= date('Y'); ?>-0001" required></div>
            <div class="col-md-5"><input name="phone" class="form-control" placeholder="Telephone used" required></div>
            <div class="col-md-2"><button class="btn btn-outline-primary w-100">Check</button></div></form>
        <div class="small text-muted mt-1">Internship applications are checked on the <a href="internships.php">Internships</a> page.</div></div></div>
</div>
<?php lcp_footer($conn); ?>