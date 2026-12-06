<?php
/**
 * NEW FILE: modules/staffdocs/id_card.php — EMPLOYEE ID CARD (Task 5.1). Every employee sees and downloads their own card
 * (PDF or JPG). With staffdocs.view_all: any employee's card and the list of all cards. With staffdocs.issue: reissue (new
 * photo / position) or revoke (lost card, departure) — the old card at once shows "not valid" on the verification page.
 * CHANGED: by default the card is the RISE MOTIVE blue design drawn as one picture (same on screen, JPG and PDF); the
 * "Employee identification card" template of Document Templates can still be chosen under "Card design".
 */
require __DIR__ . '/common.php';
$uid = isset($_GET['user']) ? (int) $_GET['user'] : $sdUid;
if ($uid !== $sdUid && !sdc('view_all')) { sd_go('id_card.php', 'error', 'You can only see your own card.'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!sd_csrf_ok()) { sd_go('id_card.php?user=' . $uid, 'error', 'The form expired.'); }
    if (!sdc('issue')) { sd_go('id_card.php?user=' . $uid, 'error', 'Only HR / Admins can reissue or revoke cards.'); }
    if (($_POST['do'] ?? '') === 'design') { // NEW: card design (RM blue drawn card, or the Document Templates layout) and tagline
        sd_setting_set($conn, 'card_design', ($_POST['design'] ?? '') === 'template' ? 'template' : 'rm_blue');
        $tg = mb_substr(trim((string) ($_POST['tagline'] ?? '')), 0, 40); sd_setting_set($conn, 'card_tagline', $tg !== '' ? $tg : 'Rise Beyond Limits');
        sd_log($conn, 'card', 0, 'design', sd_card_design($conn), $sdUid);
        sd_go('id_card.php?user=' . $uid, 'success', 'Card design saved.');
    }
    [$ok, $m] = sd_card_end($conn, (int) ($_POST['card'] ?? 0), (string) ($_POST['how'] ?? ''), (string) ($_POST['reason'] ?? ''), $sdUid);
    sd_go('id_card.php?user=' . $uid, $ok ? 'success' : 'error', $m);
}
$card = sd_card($conn, $uid, $sdUid);
if (!$card) { sd_go('id_card.php', 'error', 'No card: this account is inactive.'); }
if (isset($_GET['pdf']) || isset($_GET['jpg'])) {
    [$s, $html, $u] = sd_card_render($conn, $card);
    $fn = $card['card_no'] . '-' . preg_replace('/[^A-Za-z0-9]+/', '-', (string) $u['names']);
    if (!isset($_GET['inline'])) { sd_log($conn, 'card', (int) $card['id'], isset($_GET['jpg']) ? 'jpg' : 'pdf', null, $sdUid); }
    $blue = sd_card_design($conn) === 'rm_blue' ? sd_card_image($conn, $card) : null; // NEW: RM blue design (same picture on screen, JPG and PDF)
    if (isset($_GET['pdf'])) {
        if ($blue) { $pdf = sd_card_image_pdf($blue, $fn); while (ob_get_level()) { ob_end_clean(); } header('Content-Type: application/pdf'); header('Content-Disposition: ' . (isset($_GET['view']) ? 'inline' : 'attachment') . '; filename="' . $fn . '.pdf"'); header('Content-Length: ' . strlen($pdf)); echo $pdf; exit; }
        de_pdf($s, $html, $fn, !isset($_GET['view']));
    }
    $jpg = $blue ?? sd_card_jpg($s, $html, $fn) ?? sd_card_jpg_gd($conn, $card);
    if (!$jpg) { sd_go('id_card.php?user=' . $uid, 'error', 'The JPG could not be produced on this server. Please download the PDF.'); }
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: image/jpeg'); header('Content-Disposition: ' . (isset($_GET['inline']) ? 'inline' : 'attachment') . '; filename="' . $fn . '.jpg"'); header('Cache-Control: private, no-store'); header('Content-Length: ' . strlen($jpg)); echo $jpg; exit;
}
[$s, $html, $u] = sd_card_render($conn, $card);
[$valid, $label] = sd_card_state($card, ['is_active' => 1]);
$hist = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM sd_cards WHERE user_id = $uid ORDER BY id DESC"), MYSQLI_ASSOC);
$all = sdc('view_all') && isset($_GET['all']) ? mysqli_fetch_all(mysqli_query($conn, "SELECT u.id, u.names, d.name department, c.card_no, c.valid_until, c.status FROM users u LEFT JOIN departments d ON d.id = u.department_id LEFT JOIN sd_cards c ON c.id = (SELECT MAX(x.id) FROM sd_cards x WHERE x.user_id = u.id) WHERE u.is_active = 1 ORDER BY u.names"), MYSQLI_ASSOC) : null;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sd_tabs('id_card.php');
?>
<?php if ($all !== null) { ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body p-0"><table class="table table-sm small mb-0"><thead><tr class="table-light"><th class="ps-2">Employee</th><th>Department</th><th>Card</th><th>Valid until</th><th>Status</th></tr></thead><tbody>
<?php foreach ($all as $r) { ?><tr><td class="ps-2"><a href="?user=<?= (int) $r['id']; ?>"><?= sd_e($r['names']); ?></a> <span class="text-muted"><?= sd_emp_code((int) $r['id']); ?></span></td><td><?= sd_e($r['department']); ?></td><td><?= sd_e($r['card_no'] ?? 'created when opened'); ?></td><td><?= $r['valid_until'] ? sd_e(date('d M Y', strtotime($r['valid_until']))) : '—'; ?></td><td><?= sd_e($r['status'] ?? '—'); ?></td></tr><?php } ?>
</tbody></table></div></div>
<?php } ?>
<div class="row g-3">
<div class="col-lg-7">
    <div class="card border-0 shadow-sm"><div class="card-body">
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2"><b><?= sd_e($u['names']); ?></b> <span class="text-muted small"><?= sd_e($u['code']); ?> · <?= sd_e($card['card_no']); ?></span>
            <span class="badge <?= $valid ? 'bg-success' : 'bg-danger'; ?>"><?= sd_e($label); ?></span>
            <?php if (sdc('view_all')) { ?><a href="?all=1" class="small ms-auto">All employees' cards</a><?php } ?></div>
        <img src="?user=<?= $uid; ?>&jpg=1&inline=1&v=<?= (int) $card['id']; ?>" alt="ID card" style="width:100%;max-width:520px;aspect-ratio:85.6/54;border:1px solid #E4E7EF;border-radius:10px;background:#fff;box-shadow:0 4px 14px rgba(15,20,50,.08)">
        <div class="d-flex flex-wrap gap-1 mt-2"><a class="btn btn-primary btn-sm" href="?user=<?= $uid; ?>&pdf=1"><i class="bi bi-file-earmark-pdf"></i> Download PDF</a><a class="btn btn-outline-primary btn-sm" href="?user=<?= $uid; ?>&jpg=1"><i class="bi bi-image"></i> Download JPG</a><a class="btn btn-outline-secondary btn-sm" href="?user=<?= $uid; ?>&pdf=1&view=1" target="_blank">Open PDF</a></div>
        <div class="small text-muted mt-2">Anyone who scans the QR code sees only: your photograph, name, position, department, card number and whether the card is valid. <?= empty($u['photo']) ? '<b>Add your photograph in <a href="../users/profile.php">My Profile</a></b> for it to appear on the card.' : ''; ?></div>
    </div></div>
</div>
<div class="col-lg-5">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><div class="fw-semibold mb-1">Card history</div>
    <?php foreach ($hist as $h) { ?><div class="border-top py-1"><?= sd_e($h['card_no']); ?> · <?= sd_e(date('d M Y', strtotime($h['valid_from']))); ?> – <?= sd_e(date('d M Y', strtotime($h['valid_until']))); ?> · <b><?= sd_e($h['status']); ?></b><?= $h['end_reason'] ? ' · ' . sd_e($h['end_reason']) : ''; ?></div><?php } ?>
    </div></div>
    <?php if (sdc('issue')) { ?>
    <form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= sd_csrf_field(); ?><input type="hidden" name="card" value="<?= (int) $card['id']; ?>">
        <div class="fw-semibold mb-1">Reissue or revoke this card</div>
        <input name="reason" class="form-control form-control-sm mb-1" placeholder="Reason (e.g. new photograph, card lost, left the company)">
        <button name="how" value="reissue" class="btn btn-outline-primary btn-sm">Reissue (new card)</button> <button name="how" value="revoke" class="btn btn-outline-danger btn-sm" onclick="return confirm('Revoke this card?')">Revoke</button>
    </div></form>
    <form method="post" class="card border-0 shadow-sm mt-3"><div class="card-body small"><?= sd_csrf_field(); ?><input type="hidden" name="do" value="design">
        <div class="fw-semibold mb-1">Card design (all cards)</div>
        <label class="d-block"><input type="radio" name="design" value="rm_blue" <?= sd_card_design($conn) === 'rm_blue' ? 'checked' : ''; ?>> RISE MOTIVE blue (logo, tagline, icons, QR “Scan to Verify”)</label>
        <label class="d-block mb-1"><input type="radio" name="design" value="template" <?= sd_card_design($conn) === 'template' ? 'checked' : ''; ?>> Layout from <a href="../doc_templates/index.php">Document Templates</a> (“Employee identification card”)</label>
        <label class="d-block">Tagline <input name="tagline" maxlength="40" class="form-control form-control-sm d-inline-block" style="width:220px" value="<?= sd_e(sd_setting($conn, 'card_tagline', 'Rise Beyond Limits')); ?>"></label>
        <button class="btn btn-outline-primary btn-sm mt-2">Save design</button>
    </div></form>
    <?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>