<?php
/**
 * NEW FILE: portal/learn_course.php — ONE ONLINE COURSE for a learner (spec 24, batch 63): what it is, the curriculum
 * it follows (with an honest claim), who made and checked it (qualifications only when verified), what can be
 * bought and what each option includes, then the units and lessons (open / locked) with the learner's progress.
 * POST do=buy creates the RM invoice (or opens free access at once).
 */
require __DIR__ . '/learn_common.php';
require_once __DIR__ . '/../includes/lc_journey.php'; // NEW (batch 72): certificate, course library, SkillBank skills
lc9_ensure($conn);
if (isset($_GET['cert'])) {
    // the learner's own online certificate (PDF with QR code, from the approved template)
    $ct = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM lc_certificates WHERE id = ' . (int) $_GET['cert'] . " AND customer_id = $cid AND learner_id = $LID AND source = 'online' AND status = 'Valid'"));
    if (!$ct) { http_response_code(404); exit('This certificate is not available.'); }
    lc_audit($conn, 'certificate_download', 'certificate', (int) $ct['id'], ['portal' => true, 'online' => true], $cid);
    require_once __DIR__ . '/../includes/lc_docs.php'; lc_doc_certificate_output($conn, $ct, 'portal', isset($_GET['download'])); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = 'learn_course.php?id=' . (int) ($_POST['course'] ?? 0);
    if (!portal_csrf_ok()) { lc3p_go((int) ($_POST['course'] ?? 0) ? $back : 'learn.php', 'error', 'The page expired. Please try again.'); }
    if (($_POST['do'] ?? '') === 'buy') {
        if ($LC_CHILD_MODE) { lc3p_go('learn.php', 'error', 'Ask your parent or guardian to get this course for you.'); }
        if (!$LID && !lc4_adult_confirmed($conn, $cid)) {
            if (empty($_POST['adult'])) { lc3p_go((int) ($_POST['course'] ?? 0) ? $back : 'learn.php', 'error', 'Confirm that you are 18 or older. For a child, add a child profile in My children and buy for the child.'); }
            lc4_adult_confirm($conn, $cid);
        }
        try { $r = lc3_buy($conn, $cid, (int) ($_POST['product_id'] ?? 0), 'purchase', null, null, $LID); }
        catch (RuntimeException $e) { lc3p_go((int) ($_POST['course'] ?? 0) ? $back : 'learn.php', 'error', $e->getMessage()); }
        portal_log($conn, $cid, 'learning_order', 'Product ' . (int) $_POST['product_id']);
        if ($r['free']) { lc3p_go((int) ($_POST['course'] ?? 0) ? $back : 'learn.php', 'success', 'Your access is open. Enjoy learning!'); }
        lc3p_go('invoice.php?id=' . $r['sale_id'], 'success', ($r['existing'] ? 'You already ordered this: here is the invoice.' : 'Invoice created.') . ' Your access opens as soon as it is fully paid.');
    }
    if (($_POST['do'] ?? '') === 'certificate') {
        try { $ct = lc9_issue($conn, $cid, $LID, (int) ($_POST['course'] ?? 0)); } catch (RuntimeException $e) { lc3p_go($back, 'error', $e->getMessage()); }
        portal_log($conn, $cid, 'certificate_issued', $ct['number']);
        lc3p_go($back, 'success', 'Congratulations! Certificate ' . $ct['number'] . ' is ready.');
    }
}
$id = (int) ($_GET['id'] ?? 0);
$c = null; foreach (lc3_catalogue($conn) as $x) { if ((int) $x['id'] === $id) { $c = $x; } }
if (!$c) { portal_header('Online courses', $me); echo '<div class="card"><div class="card-body text-center text-muted py-5">This course is not available. <a href="learn.php">All online courses</a></div></div>'; portal_footer(); exit; }
$snap = json_decode((string) mysqli_fetch_row(mysqli_query($conn, "SELECT snapshot FROM lc_content_versions WHERE item_type = 'course' AND item_id = $id AND at <= '" . mysqli_real_escape_string($conn, (string) $c['content_published_at']) . "' ORDER BY version DESC LIMIT 1"))[0] ?? '', true) ?: $c;
$cur = $c['curriculum_id'] ? lc2_curriculum($conn, (int) $c['curriculum_id']) : null;
$people = lc2_people($conn, $id);
$units = lc3_outline($conn, $id);
$pg = lc3_progress($conn, $cid, $id, $LID);
$products = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_products WHERE is_active = 1 AND course_id = $id ORDER BY FIELD(kind, 'course', 'unit', 'lesson', 'activity'), price"), MYSQLI_ASSOC);
$full = false; foreach (lc3_active($conn, $cid, $LID) as $e) { if (lc3_covers_course($conn, $e, $id)) { $full = true; } }
$any = $full; foreach ($units as $u) { foreach ($u['lessons'] as $l) { if (lc3_can_lesson($conn, $cid, $l, $LID)) { $any = true; } } }
$cls = lc2_course_class($conn, $id); $cats = lc2_categories($conn);
portal_header($c['title'], $me);
portal_alerts();
lc3p_who();
?>
<a href="learn.php" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Online courses</a>
<h1 class="h5 fw-bold mt-2 mb-1"><?= portal_e($c['title']); ?></h1>
<div class="small text-muted mb-2"><?= portal_e($cats[$cls['primary']]['path'] ?? ''); ?><?= $c['difficulty'] ? ' · ' . portal_e($c['difficulty']) : ''; ?><?= $c['learning_hours'] ? ' · about ' . (float) $c['learning_hours'] . ' hours' : ''; ?></div>
<div class="row g-3">
<div class="col-lg-8">
    <?php if ($any) { ?><div class="card mb-3"><div class="card-body py-2 small"><div class="d-flex justify-content-between"><b>Your progress</b><span><?= $pg['done']; ?> / <?= $pg['lessons']; ?> lessons · <?= $pg['pct']; ?>%</span></div><?= lc3p_bar($pg['pct']); ?>
        <?php if ($pg['resume']) { ?><a href="learn_lesson.php?id=<?= $pg['resume']; ?>" class="btn btn-sm btn-primary py-0 mt-2"><?= $pg['last'] ? 'Continue where you stopped' : 'Start the first lesson'; ?></a><?php } ?></div></div><?php } ?>
    <div class="card mb-3"><div class="card-body small">
        <?php if (!empty($snap['summary'])) { ?><p class="mb-2"><?= portal_e($snap['summary']); ?></p><?php } ?>
        <?php if (!empty($snap['description'])) { ?><div class="mb-2"><?= rc_render((string) $snap['description']); ?></div><?php } ?>
        <?php foreach (['objectives' => 'What you will learn', 'outcomes' => 'At the end you will be able to', 'prerequisites' => 'Before you start', 'competency_outcomes' => 'Competencies'] as $k => $l) { if (!empty($snap[$k])) { ?><div class="mb-2"><b><?= $l; ?></b><div style="white-space:pre-line"><?= portal_e($snap[$k]); ?></div></div><?php } } ?>
        <?php if ($cur) { ?><div class="mb-1"><i class="bi bi-diagram-3"></i> <?= portal_e(lc2_curriculum_claim($cur)); ?></div><?php } ?>
        <?php if ($people) { ?><div class="mt-2"><b>Made and checked by</b><?php foreach ($people as $p) { ?><div><?= portal_e(lc2_person_line($p)); ?></div><?php } ?></div><?php } ?>
        <?php if (empty($LC_CHILD_MODE) && is_file(__DIR__ . '/learn_tutor.php')) { ?><div class="mt-2"><i class="bi bi-person-video3"></i> Need a person to help you with this course? <a href="learn_tutor.php?new=1&amp;course=<?= (int) $c['id']; ?>">Request a tutor</a></div><?php } /* NEW (batch 71) */ ?>
    </div></div>
    <h2 class="h6 fw-bold">Units and lessons</h2>
    <?php foreach ($units as $u) { ?><div class="card mb-2"><div class="card-body py-2 small"><div class="fw-bold"><?= portal_e(trim($u['code'] . ' ' . $u['name'])); ?></div>
        <?php foreach ($u['lessons'] as $l) { $open = lc3_can_lesson($conn, $cid, $l, $LID); $st = $pg['by_lesson'][(int) $l['id']]['status'] ?? ''; ?>
        <div class="d-flex justify-content-between align-items-center border-top py-1"><span><i class="bi bi-<?= $st === 'completed' ? 'check-circle-fill text-success' : ($open ? 'play-circle text-primary' : 'lock text-muted'); ?>"></i>
            <?= $open ? '<a href="learn_lesson.php?id=' . (int) $l['id'] . '">' . portal_e($l['title']) . '</a>' : portal_e($l['title']); ?><?= $l['minutes'] ? ' <span class="text-muted">· ' . (int) $l['minutes'] . ' min</span>' : ''; ?></span>
            <?= $st === 'started' ? '<span class="text-muted">started</span>' : ''; ?></div><?php } ?>
        <?php if (!$u['lessons']) { ?><div class="text-muted">Lessons are coming soon.</div><?php } ?></div></div><?php } ?>
</div>
<div class="col-lg-4">
    <?php if ($full) { ?><div class="card mb-3"><div class="card-body small"><span class="badge bg-success">You have access to the full course</span>
        <?php foreach (lc3_active($conn, $cid, $LID) as $e) { if (lc3_covers_course($conn, $e, $id)) { ?><div class="text-muted mt-1"><?= $e['ends_at'] ? 'Until ' . date('d M Y', strtotime($e['ends_at'])) : 'No end date'; ?></div><?php break; } } ?></div></div><?php } ?>
    <?php /* NEW (batch 72) */ $cc = lc9_cert_check($conn, $cid, $LID, $id); if ($cc['offered'] || $cc['have']) { ?><div class="card mb-3"><div class="card-body small"><b><i class="bi bi-award"></i> Certificate</b>
        <?php if ($cc['have']) { ?><div class="mt-1">Certificate <b><?= portal_e($cc['have']['number']); ?></b> · <?= date('d M Y', strtotime($cc['have']['issued_at'])); ?></div><div class="d-flex gap-1 mt-1"><a href="?id=<?= $id; ?>&amp;cert=<?= (int) $cc['have']['id']; ?>" target="_blank" rel="noopener" class="btn btn-sm btn-primary py-0">Open</a><a href="?id=<?= $id; ?>&amp;cert=<?= (int) $cc['have']['id']; ?>&amp;download=1" class="btn btn-sm btn-outline-primary py-0">Download</a></div><div class="text-muted mt-1">Anyone can check it with its number on the RM Learning Centre verification page.</div>
        <?php } else { foreach ($cc['steps'] as [$l, $ok]) { ?><div><i class="bi bi-<?= $ok ? 'check-circle-fill text-success' : 'circle text-muted'; ?>"></i> <?= portal_e($l); ?></div><?php } ?>
            <?php if ($cc['revoked']) { ?><div class="mt-1" style="color:#8A3305">Your certificate for this course was revoked. Please contact RISE MOTIVE.</div><?php } ?>
            <?php if ($cc['eligible']) { ?><form method="post" class="mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="certificate"><input type="hidden" name="course" value="<?= $id; ?>"><button class="btn btn-sm btn-primary py-0">Get my certificate</button></form><?php } ?><?php } ?></div></div><?php } ?>
    <?php if ($any) { $libDocs = lc9_course_library($conn, $cid, $id); if ($libDocs) { ?><div class="card mb-3"><div class="card-body small"><b><i class="bi bi-journal-bookmark"></i> Course library</b>
        <?php foreach (array_slice($libDocs, 0, 12) as $d) { ?><div class="border-top py-1"><a href="library_doc.php?id=<?= (int) $d['id']; ?>"><?= portal_e($d['title']); ?></a><?= $d['due_date'] ? ' <span class="text-muted">· due ' . date('d M', strtotime($d['due_date'])) . '</span>' : ''; ?></div><?php } ?>
        <?php if (count($libDocs) > 12 && !$LC_CHILD_MODE) { ?><a href="library.php?course=<?= $id; ?>">All <?= count($libDocs); ?> resources</a><?php } ?></div></div><?php } } ?>
    <?php $skl = lc9_skills($conn, $id); if ($skl) { ?><div class="card mb-3"><div class="card-body small"><b><i class="bi bi-patch-check"></i> Skills this course builds</b><div class="mt-1"><?php foreach ($skl as $s) { ?><span class="badge bg-light text-dark border me-1"><?= portal_e($s['name']); ?></span><?php } ?></div><div class="text-muted mt-1">Recorded in RM SkillBank (verified by RISE MOTIVE) when you earn the certificate.</div></div></div><?php } ?>
    <?php if (!$full && !$LC_CHILD_MODE) { foreach ($products as $p) { $has = lc3_has($conn, $cid, $p, $LID); ?><div class="card mb-2"><div class="card-body small py-2">
        <div class="d-flex justify-content-between gap-2"><b><?= portal_e($p['name']); ?></b><b class="text-nowrap"><?= (float) $p['price'] > 0 ? lc3_money($p['price']) : 'Free'; ?></b></div>
        <div class="text-muted"><?= portal_e(LC3_KINDS[$p['kind']]); ?></div>
        <ul class="mb-1 ps-3"><?php foreach (lc3_includes($conn, $p) as $l) { ?><li><?= portal_e($l); ?></li><?php } ?></ul>
        <?php foreach (['refund_terms' => 'Refund', 'renewal_terms' => 'Renewal', 'restrictions' => 'Conditions'] as $k => $l) { if ($p[$k]) { ?><div class="text-muted"><?= $l; ?>: <?= portal_e($p[$k]); ?></div><?php } } ?>
        <?php if ($has) { ?><span class="badge bg-success mt-1">You have access</span><?php } else { ?><form method="post" class="mt-1"><?= portal_csrf_field(); ?><input type="hidden" name="do" value="buy"><input type="hidden" name="course" value="<?= $id; ?>"><input type="hidden" name="product_id" value="<?= (int) $p['id']; ?>"><?= lc3p_adult_box(); ?>
            <button class="btn btn-sm btn-primary py-0"><?= (float) $p['price'] > 0 ? 'Get it' . ($LC_CHILD ? ' for ' . portal_e($LC_CHILD['first_name']) : '') . ' — invoice' : 'Get it free' . ($LC_CHILD ? ' for ' . portal_e($LC_CHILD['first_name']) : ''); ?></button></form><?php } ?></div></div><?php } ?>
    <?php if ($products) { ?><div class="small text-muted">Paying: you receive a normal RISE MOTIVE invoice with the ways to pay. Your access opens by itself when it is fully paid.</div><?php } else { ?><div class="small text-muted">This course is not on sale yet.</div><?php } } ?>
</div>
</div>
<?php portal_footer();