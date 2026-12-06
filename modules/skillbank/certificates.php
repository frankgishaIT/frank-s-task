<?php
/**
 * NEW FILE: modules/skillbank/certificates.php — CERTIFICATES & RECOMMENDATIONS.
 * Every employee: their own issued certificates (PDF) and a request for an employment-period recommendation.
 * skillbank.certificates: all documents, pending approvals, issue a recognition certificate, prepare competency certificates and
 * recommendations, award categories. Approval: skillbank.cert_approve (never for a document about oneself).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_certs.php';
sb_require($conn, 'view');
sbc_ensure($conn);
try { sbc_auto($conn); } catch (Throwable $e) { error_log('sbc_auto: ' . $e->getMessage()); }
$me = $SB_ME;
$mgr = sbc($conn, 'certificates');
$types = de_types();
$mine = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM doc_issues WHERE subject_type = 'employee' AND subject_id = $me AND doc_type IN ('recognition', 'competency', 'recommendation') AND status IN ('Issued', 'Pending approval') ORDER BY COALESCE(issued_at, created_at) DESC"), MYSQLI_ASSOC);
if ($mgr) {
    $where = "d.subject_type = 'employee' AND d.doc_type IN ('recognition', 'competency', 'recommendation')"; $bt = ''; $bv = [];
    $ft = (string) ($_GET['type'] ?? ''); if (isset($types[$ft])) { $where .= " AND d.doc_type = '$ft'"; }
    $fs = (string) ($_GET['st'] ?? ''); if (isset(DE_STATUSES[$fs])) { $where .= " AND d.status = '" . mysqli_real_escape_string($conn, $fs) . "'"; }
    $fe = (int) ($_GET['emp'] ?? 0); if ($fe) { $where .= ' AND d.subject_id = ' . $fe; }
    $q = trim((string) ($_GET['q'] ?? '')); if ($q !== '') { $where .= ' AND (d.number LIKE ? OR d.title LIKE ? OR d.period_label LIKE ?)'; $bt = 'sss'; $bv = ["%$q%", "%$q%", "%$q%"]; }
    $run = function (string $sql) use ($conn, $bt, $bv) { $s = mysqli_prepare($conn, $sql); if ($bt) { mysqli_stmt_bind_param($s, $bt, ...$bv); } mysqli_stmt_execute($s); return mysqli_stmt_get_result($s); };
    $from = "FROM doc_issues d LEFT JOIN users u ON u.id = d.subject_id WHERE $where";
    $total = (int) mysqli_fetch_row($run("SELECT COUNT(*) $from"))[0];
    [$page, $per, $off] = tk_paging($total);
    [$col, $dir] = tk_sort(['date' => 'COALESCE(d.issued_at, d.created_at)', 'employee' => 'u.names', 'number' => 'd.number'], 'date', 'desc');
    $rows = mysqli_fetch_all($run("SELECT d.*, u.names $from ORDER BY $col $dir LIMIT $per OFFSET $off"), MYSQLI_ASSOC);
    $pending = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM doc_issues WHERE status = 'Pending approval' AND subject_type = 'employee' AND doc_type IN ('recognition', 'competency', 'recommendation')"))[0];
    $cats = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM sb_award_categories WHERE is_active = 1 ORDER BY name'), MYSQLI_ASSOC);
    $users = sb_users($conn, true);
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'certificates.php', 'Certificates & recommendations', 'Recognition certificates, monthly competency certificates and employment-period recommendations — verified evidence only');
?>
<div class="row g-3">
<div class="<?= $mgr ? 'col-xl-4' : 'col-lg-8'; ?>">
<div class="sb-card"><h6>My certificates</h6>
<?php if (!$mine) { ?><div class="sb-muted mb-1">None yet. Monthly competency certificates are issued automatically when you have verified skills.</div><?php } ?>
<?php foreach ($mine as $d) { ?><div class="d-flex justify-content-between align-items-center border-bottom py-1 gap-2"><a href="certificate.php?id=<?= (int) $d['id']; ?>" class="small text-decoration-none"><?= sb_e($d['title']); ?><div class="sb-muted"><?= sb_e($d['number'] ?: 'number given when issued'); ?></div></a>
    <span class="text-nowrap"><?= de_pill($d['status']); ?><?php if ($d['status'] === 'Issued') { ?> <a href="certificate.php?id=<?= (int) $d['id']; ?>&pdf=1" class="btn btn-outline-primary btn-sm py-0"><i class="bi bi-download"></i></a><?php } ?></span></div><?php } ?>
<?php $openReq = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM doc_issues WHERE doc_type = 'recommendation' AND subject_id = $me AND status = 'Pending approval'"))[0]; ?>
<?php if (!$openReq) { ?><form method="post" action="action.php" class="sb-form mt-2"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cert_request">
    <label>Need a formal recommendation (e.g. when leaving)? It is prepared from your verified record and approved by management.</label>
    <input name="note" class="form-control mb-1" maxlength="300" placeholder="Purpose (optional)"><button class="btn btn-outline-primary btn-sm">Request an employment recommendation</button></form>
<?php } else { ?><div class="sb-muted mt-2">Your recommendation request is being prepared.</div><?php } ?>
</div>
<?php if ($mgr) { ?>
<div class="sb-card"><h6>Issue a recognition certificate</h6>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="cert_recognition">
    <div class="mb-1"><label>Award *</label><select name="category" class="form-select" required><option value="">Choose…</option><?php foreach ($cats as $c) { ?><option value="<?= (int) $c['id']; ?>"><?= sb_e($c['name']); ?></option><?php } ?></select></div>
    <div class="mb-1"><label>Employee *</label><select name="user" class="form-select" required><option value="">Choose…</option><?php foreach ($users as $id => $n) { ?><option value="<?= $id; ?>"><?= sb_e($n); ?></option><?php } ?></select></div>
    <div class="mb-1"><label>Month or year *</label><input name="period" class="form-control" maxlength="40" value="<?= date('F Y', strtotime('first day of last month')); ?>" required></div>
    <div class="mb-1"><label>Achievement (from the records) *</label><textarea name="achievement" class="form-control" rows="2" maxlength="500" required></textarea></div>
    <div class="mb-1"><label>Additional text (optional)</label><input name="custom_text" class="form-control" maxlength="300"></div>
    <button class="btn btn-primary btn-sm">Prepare</button></form>
<div class="sb-muted mt-1"><a href="cert_categories.php">Award categories &amp; automatic rules</a> · <?php if (access_can('doc_templates.view', $conn)) { ?><a href="../doc_templates/index.php">Templates</a><?php } ?></div></div>
<div class="sb-card"><h6>Prepare a competency document</h6>
<form method="post" action="action.php" class="sb-form"><?= sb_csrf_field(); ?>
    <div class="mb-1"><label>Employee *</label><select name="user" class="form-select" required><option value="">Choose…</option><?php foreach ($users as $id => $n) { ?><option value="<?= $id; ?>"><?= sb_e($n); ?></option><?php } ?></select></div>
    <div class="row g-1 mb-1"><div class="col-6"><label>Month (competency certificate)</label><input type="month" name="month" class="form-control" value="<?= date('Y-m', strtotime('first day of last month')); ?>"></div>
        <div class="col-6"><label>Employment end (recommendation)</label><input type="date" name="end" class="form-control"></div></div>
    <div class="mb-1"><label>Recommendation statement (for a recommendation)</label><textarea name="statement" class="form-control" rows="2" maxlength="1500"></textarea></div>
    <?php // NEW (Task 9): choose among the existing templates (Document Templates); the default is the one set in Award categories
    $tc = sbc_templates($conn, 'competency'); $tr = sbc_templates($conn, 'recommendation'); $dc = (int) (sb_setting($conn, 'tpl_competency') ?? 0); $dr = (int) (sb_setting($conn, 'tpl_recommendation') ?? 0); ?>
    <div class="row g-1 mb-1"><div class="col-6"><label>Template (certificate)</label><select name="tpl_competency" class="form-select"><?php foreach ($tc as $k => $n) { ?><option value="<?= $k; ?>" <?= $k === $dc ? 'selected' : ''; ?>><?= sb_e($n); ?></option><?php } ?></select></div>
        <div class="col-6"><label>Template (recommendation)</label><select name="tpl_recommendation" class="form-select"><?php foreach ($tr as $k => $n) { ?><option value="<?= $k; ?>" <?= $k === $dr ? 'selected' : ''; ?>><?= sb_e($n); ?></option><?php } ?></select></div></div>
    <button name="do" value="cert_competency" class="btn btn-outline-primary btn-sm">Competency certificate</button> <button name="do" value="cert_recommendation" class="btn btn-outline-primary btn-sm">Employment recommendation</button></form></div>
<?php } ?>
</div>
<?php if ($mgr) { ?>
<div class="col-xl-8"><div class="sb-card">
<form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
    <select name="type" class="form-select form-select-sm" style="max-width:230px"><option value="">All document types</option><?php foreach (['recognition', 'competency', 'recommendation'] as $t) { ?><option value="<?= $t; ?>"<?= $ft === $t ? ' selected' : ''; ?>><?= sb_e($types[$t]['label']); ?></option><?php } ?></select>
    <select name="st" class="form-select form-select-sm" style="max-width:170px"><option value="">All statuses</option><?php foreach (['Pending approval', 'Issued', 'Rejected', 'Revoked'] as $s) { ?><option<?= $fs === $s ? ' selected' : ''; ?>><?= $s; ?></option><?php } ?></select>
    <select name="emp" class="form-select form-select-sm" style="max-width:180px"><option value="">All employees</option><?php foreach ($users as $id => $n) { ?><option value="<?= $id; ?>"<?= $fe === $id ? ' selected' : ''; ?>><?= sb_e($n); ?></option><?php } ?></select>
    <input name="q" value="<?= sb_e($q); ?>" class="form-control form-control-sm" style="max-width:170px" placeholder="Number, title, period">
    <button class="btn btn-outline-primary btn-sm">Filter</button>
    <?php if ($pending) { ?><a href="?st=Pending+approval" class="btn btn-warning btn-sm ms-auto"><?= $pending; ?> waiting for approval</a><?php } ?></form>
<?php if (!$rows) { ?><div class="sb-muted text-center py-3">No document matches.</div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"><tr><?= tk_th('Date', 'date'); ?><?= tk_th('Employee', 'employee'); ?><th>Document</th><?= tk_th('Number', 'number'); ?><th>Status</th><th></th></tr>
<?php foreach ($rows as $d) { ?><tr><td class="small text-nowrap"><?= date('d M Y', strtotime($d['issued_at'] ?: $d['created_at'])); ?></td><td><?= sb_e($d['names']); ?></td>
    <td><a href="certificate.php?id=<?= (int) $d['id']; ?>" class="text-decoration-none"><?= sb_e($d['title']); ?></a><div class="sb-muted"><?= sb_e($types[$d['doc_type']]['label'] ?? $d['doc_type']); ?> · <?= sb_e($d['source']); ?></div></td>
    <td class="small font-monospace"><?= sb_e($d['number'] ?: '—'); ?></td><td><?= de_pill($d['status']); ?></td>
    <td class="text-end"><?php if ($d['status'] === 'Issued') { ?><a href="certificate.php?id=<?= (int) $d['id']; ?>&pdf=1" class="btn btn-link btn-sm p-0">PDF</a><?php } ?></td></tr><?php } ?>
</table></div><?= tk_nav($total, $page, $per, 'documents'); ?><?php } ?>
</div></div>
<?php } ?>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>