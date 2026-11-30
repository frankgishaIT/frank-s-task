<?php
/**
 * NEW FILE: modules/skillbank/certificate.php — ONE CERTIFICATE / RECOMMENDATION: preview, edit the added text while it waits,
 * approve (skillbank.cert_approve, never about oneself), reject, revoke; ?pdf=1 downloads the PDF (issued: from the frozen snapshot).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_certs.php';
sb_require($conn, 'view');
sbc_ensure($conn);
$d = de_get($conn, (int) ($_GET['id'] ?? 0));
if (!$d || $d['subject_type'] !== 'employee') { sb_go('certificates.php', 'error', 'Document not found.'); }
$own = (int) $d['subject_id'] === $SB_ME;
$mgr = sbc($conn, 'certificates');
if (!$own && !$mgr) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
if ($own && !$mgr && !in_array($d['status'], ['Issued', 'Pending approval'], true)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
$s = $d['d']['settings'];
$html = $d['status'] === 'Issued' || $d['status'] === 'Revoked' ? (string) $d['html'] : de_render($conn, $s, $d['d']['values'] + ['document_number' => '(number given when issued)', 'issue_date' => '(date of issue)'], $d['d']['blocks'] ?? []);
if ($d['status'] === 'Revoked') { $html = str_replace('<div class="frame">', '<div class="frame"><div style="text-align:center;color:#9B1C1C;font-weight:bold;font-size:16pt;border:2px solid #9B1C1C;padding:4px;margin-bottom:6px">REVOKED</div>', $html); }
if (isset($_GET['pdf'])) {
    if ($d['status'] !== 'Issued' && !$mgr) { sb_go('certificate.php?id=' . (int) $d['id'], 'error', 'The PDF is available once the document is issued.'); }
    de_log($conn, (int) $d['id'], null, $SB_ME, 'downloaded', '');
    de_pdf($s, $html, preg_replace('/[^A-Za-z0-9-]/', '', (string) ($d['number'] ?: 'draft-' . $d['id'])), true);
}
if (isset($_GET['html'])) { echo str_replace('<body>', '<body style="margin:0;background:#F1F2F6"><div style="background:#fff;margin:10px auto;max-width:' . ($s['orientation'] === 'L' ? '1000' : '760') . 'px;padding:14px">', $html); exit; }
$canApprove = sbc($conn, 'cert_approve') && !$own;
$log = mysqli_fetch_all(mysqli_query($conn, 'SELECT l.*, u.names FROM doc_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.issue_id = ' . (int) $d['id'] . ' ORDER BY l.id DESC'), MYSQLI_ASSOC);
$v = $d['d']['values'];
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'certificates.php', $d['title'], ($v['employee_name'] ?? '') . ($d['number'] ? ' · ' . $d['number'] : ''));
?>
<div class="mb-2 d-flex gap-2 align-items-center"><a href="certificates.php" class="small text-decoration-none">← Certificates</a> <?= de_pill($d['status']); ?>
    <?php if ($d['status'] === 'Issued' || $mgr) { ?><a href="?id=<?= (int) $d['id']; ?>&pdf=1" class="btn btn-outline-primary btn-sm py-0 ms-auto"><i class="bi bi-file-earmark-pdf"></i> <?= $d['status'] === 'Issued' ? 'Download PDF' : 'Draft PDF'; ?></a><?php } ?></div>
<div class="row g-3">
<div class="col-xl-8"><div class="sb-card p-1"><iframe src="?id=<?= (int) $d['id']; ?>&html=1" style="width:100%;height:<?= $s['orientation'] === 'L' ? '600' : '900'; ?>px;border:0"></iframe></div></div>
<div class="col-xl-4">
<div class="sb-card"><h6>Document</h6><div class="small">
    <div><b>Type:</b> <?= sb_e(de_types()[$d['doc_type']]['label'] ?? $d['doc_type']); ?></div>
    <div><b>Number:</b> <?= sb_e($d['number'] ?: '— (given when issued)'); ?></div>
    <div><b>Issued:</b> <?= $d['issued_at'] ? date('d M Y H:i', strtotime($d['issued_at'])) : '—'; ?></div>
    <div><b>Template:</b> #<?= (int) $d['template_id']; ?> v<?= (int) $d['template_version']; ?> · <b>source:</b> <?= sb_e($d['source']); ?></div>
    <?php if ($d['note']) { ?><div><b>Note:</b> <?= sb_e($d['note']); ?></div><?php } ?></div></div>
<?php if ($d['status'] === 'Pending approval' && $mgr && !$own) { ?>
<div class="sb-card"><h6>Text added when issuing</h6>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cert_edit"><input type="hidden" name="id" value="<?= (int) $d['id']; ?>">
    <?php if (array_key_exists('achievement', $v)) { ?><div class="mb-1"><label>Achievement</label><textarea name="achievement" class="form-control" rows="2" maxlength="500"><?= sb_e($v['achievement']); ?></textarea></div><?php } ?>
    <?php if (array_key_exists('statement', $v)) { ?><div class="mb-1"><label>Recommendation statement *</label><textarea name="statement" class="form-control" rows="4" maxlength="1500"><?= sb_e($v['statement']); ?></textarea>
        <div class="sb-muted">Evidence-based; do not exaggerate. Skills listed come from verified records only.</div></div><?php } ?>
    <div class="mb-1"><label>Additional text</label><input name="custom_text" class="form-control" maxlength="300" value="<?= sb_e($v['custom_text'] ?? ''); ?>"></div>
    <button class="btn btn-outline-primary btn-sm">Save text</button></form></div>
<?php } ?>
<?php if ($d['status'] === 'Pending approval') { ?>
<div class="sb-card"><h6>Approval</h6>
<?php if ($canApprove) { ?>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $d['id']; ?>">
    <div class="mb-1"><label>Note (required to reject)</label><input name="note" class="form-control" maxlength="500"></div>
    <button name="do" value="cert_approve" class="btn btn-success btn-sm">Approve &amp; issue</button> <button name="do" value="cert_reject" class="btn btn-outline-danger btn-sm">Reject</button></form>
<div class="sb-muted mt-1">Issuing gives the number and date, freezes the document and delivers it to the employee.</div>
<?php } else { ?><div class="sb-muted"><?= $own ? 'Waiting for management approval.' : 'Approval needs the "Approve certificates" permission.'; ?></div><?php } ?></div>
<?php } elseif ($d['status'] === 'Issued' && $canApprove) { ?>
<div class="sb-card"><h6>Revoke</h6><form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cert_revoke"><input type="hidden" name="id" value="<?= (int) $d['id']; ?>">
    <input name="note" class="form-control mb-1" maxlength="500" required placeholder="Reason *"><button class="btn btn-outline-danger btn-sm" onclick="return confirm('Revoke this document? It stays in the archive marked REVOKED.')">Revoke</button></form></div>
<?php } ?>
<?php if ($mgr) { ?><div class="sb-card"><h6>History</h6><?php foreach ($log as $l) { ?><div class="small border-bottom py-1"><b><?= sb_e($l['action']); ?></b><?= $l['details'] ? ' — ' . sb_e($l['details']) : ''; ?><div class="sb-muted"><?= sb_e($l['names'] ?: 'System'); ?> · <?= date('d M Y H:i', strtotime($l['created_at'])); ?></div></div><?php } ?></div><?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>