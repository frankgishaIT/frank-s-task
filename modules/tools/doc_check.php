<?php
/**
 * NEW FILE (spec 20, Task 2): modules/tools/doc_check.php — DOCUMENT CHECK (Admin).
 * One page to find out why a document does not open, on the live system, without server access:
 *   1. Document layouts: every generated document type (admission letter, transcript, certificate, payslip…) needs an
 *      ACTIVE template, or it cannot be produced. Types without one are shown in red, with a link to Document Templates.
 *   2. Failed documents: every time a document failed to open (customer portal or staff), with the real cause, the page,
 *      the customer and a reference number (the customer is shown "Reference DOC-n").
 *   3. Stored files: every uploaded file the system points to (customer photos and passports, portal documents, library,
 *      loan and investment files, tasker files, agreements, EBM receipts…) is checked: is it there, and is it complete?
 * Read-only: nothing is changed here.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/doc_guard.php';
require_once '../../includes/doc_engine.php';
require_role(['Admin']);
dg_ensure($conn);
de_ensure($conn);
$e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
$q1 = function (string $sql) use ($conn) { try { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $x) { return null; } };

// 1. layouts
$layouts = [];
foreach (de_types() as $type => $info) {
    $rows = $q1("SELECT id, name, status, is_default FROM doc_templates WHERE doc_type = '" . mysqli_real_escape_string($conn, $type) . "'") ?: [];
    $active = array_values(array_filter($rows, function ($r) { return $r['status'] === 'Active'; }));
    $layouts[] = ['type' => $type, 'label' => $info['label'] ?? $type, 'legal' => !empty($info['legal']), 'count' => count($rows), 'active' => $active];
}
$noLayout = array_filter($layouts, function ($l) { return !$l['active']; });

// 2. failures
$days = max(1, min(365, (int) ($_GET['days'] ?? 30)));
$since = date('Y-m-d H:i:s', strtotime("-$days days"));
$errors = $q1("SELECT d.*, c.name AS customer_name FROM doc_errors d LEFT JOIN customers c ON c.id = d.customer_id WHERE d.created_at >= '$since' ORDER BY d.id DESC LIMIT 100") ?: [];
$byKind = [];
foreach ($errors as $r) { $k = $r['kind']; $byKind[$k] = ($byKind[$k] ?? 0) + 1; }
arsort($byKind);

// 3. stored files: table, column, what it is, seen by customers in the portal
$SOURCES = [
    ['customers', 'photo', 'Customer photos', true], ['customers', 'passport_file', 'Customer passport copies', false],
    ['portal_documents', 'file_ref', 'Documents shared in the Customer Portal', true], ['lib_versions', 'file_ref', 'Library documents', true],
    ['lc_application_docs', 'file_ref', 'Learning Centre application files', true], ['lc_int_apps', 'cv_ref', 'Internship CVs', false],
    ['cl_documents', 'file_ref', 'Customer loan documents', true], ['inv_project_files', 'file_ref', 'Investment project files', true],
    ['ebm_requests', 'receipt_ref', 'EBM receipts', true], ['dl_files', 'ref', 'Delegation (tasker) files', true],
    ['dl_agreements', 'file_ref', 'Tasker agreements', true], ['dl_payments', 'proof_ref', 'Tasker payment proofs', true],
    ['dl_suggestion_events', 'file_ref', 'Tasker suggestion files', true], ['dl_taskers', 'photo_ref', 'Tasker photos', false],
    ['sa_signatures', 'file_ref', 'Signed agreements', true], ['comm_attachments', 'file_ref', 'Message attachments', false],
    ['product_images', 'image_ref', 'Product pictures', true], ['lc_courses', 'image_ref', 'Course pictures', true],
    ['mi_opportunities', 'image_ref', 'Opportunity pictures', true], ['sdc_cards', 'image_ref', 'Display card pictures', true],
    ['sb_applications', 'cv_ref', 'Job application CVs', false], ['sb_applications', 'cert_ref', 'Job application certificates', false],
    ['task_overdue', 'evidence_ref', 'Overdue task evidence', false], ['sb_assessments', 'evidence_ref', 'Assessment evidence', false],
];
// every stored file once: its declared size and the bytes really there (whole, or in pieces)
$sizes = [];
foreach ($q1('SELECT f.id, f.size_bytes, LENGTH(f.content) AS inline_len FROM evidence_files f') ?: [] as $r) { $sizes[(int) $r['id']] = ['size' => (int) $r['size_bytes'], 'have' => (int) $r['inline_len']]; }
foreach ($q1('SELECT file_id, SUM(LENGTH(data)) AS n FROM evidence_file_chunks GROUP BY file_id') ?: [] as $r) { if (isset($sizes[(int) $r['file_id']])) { $sizes[(int) $r['file_id']]['have'] = max($sizes[(int) $r['file_id']]['have'], (int) $r['n']); } }
$files = []; $totBad = 0; $totAll = 0;
foreach ($SOURCES as [$t, $col, $label, $portal]) {
    $rows = $q1("SELECT id, `$col` AS ref FROM `$t` WHERE `$col` IS NOT NULL AND `$col` <> ''");
    if ($rows === null) { continue; } // table not used on this system
    $n = count($rows); $bad = []; $outside = 0;
    foreach ($rows as $r) {
        $ref = (string) $r['ref'];
        if (strpos($ref, 'db:') === 0) {
            $fid = (int) substr($ref, 3); $f = $sizes[$fid] ?? null;
            if (!$f) { $bad[] = [$r['id'], $ref, 'missing: the file is not in the database']; }
            elseif ($f['have'] <= 0) { $bad[] = [$r['id'], $ref, 'empty: no content saved']; }
            elseif ($f['size'] > 0 && $f['have'] < $f['size']) { $bad[] = [$r['id'], $ref, 'incomplete: ' . number_format($f['have']) . ' of ' . number_format($f['size']) . ' bytes']; }
        } elseif ($t === 'users' || ($t === 'customers' && $col === 'photo' && !preg_match('#[/\\\\]#', $ref))) {
            $outside++;
        } else {
            $outside++;
            $p = realpath(__DIR__ . '/../../' . ltrim($ref, '/'));
            if ($p === false && preg_match('/\.(pdf|jpe?g|png|webp|docx?|xlsx?|pptx?|txt|csv)$/i', $ref)) { $bad[] = [$r['id'], $ref, 'missing on the server']; }
        }
    }
    $files[] = ['table' => $t, 'col' => $col, 'label' => $label, 'portal' => $portal, 'n' => $n, 'bad' => $bad, 'outside' => $outside];
    $totAll += $n; $totBad += count($bad);
}
// staff photos are kept as files in assets/uploads/users
$up = $q1("SELECT id, photo AS ref FROM users WHERE photo IS NOT NULL AND photo <> ''");
if ($up !== null) {
    $bad = [];
    foreach ($up as $r) { if (!is_file(__DIR__ . '/../../assets/uploads/users/' . basename((string) $r['ref']))) { $bad[] = [$r['id'], $r['ref'], 'missing in assets/uploads/users']; } }
    $files[] = ['table' => 'users', 'col' => 'photo', 'label' => 'Staff photos', 'portal' => false, 'n' => count($up), 'bad' => $bad, 'outside' => count($up)];
    $totAll += count($up); $totBad += count($bad);
}

include '../../includes/header.php';
include '../../includes/sidebar.php';
?>
<div class="container-fluid py-3" style="max-width: 1100px;">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h2 class="mb-0">Document Check</h2>
        <form class="d-flex align-items-center gap-2 small" method="get"><label for="dcDays" class="text-muted">Failures of the last</label>
            <select id="dcDays" name="days" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()"><?php foreach ([7, 30, 90, 365] as $d) { ?><option value="<?= $d; ?>" <?= $d === $days ? 'selected' : ''; ?>><?= $d; ?> days</option><?php } ?></select></form>
    </div>
    <p class="text-muted small mb-3">Why a document does not open: layouts that are not active, documents that failed (with the real cause), and stored files that are missing or incomplete. Nothing is changed on this page.</p>

    <div class="row g-2 mb-3">
        <div class="col-6 col-md-3"><div class="border rounded p-2 bg-white"><div class="small text-muted">Layouts not active</div><div class="fs-5 fw-bold <?= $noLayout ? 'text-danger' : 'text-success'; ?>"><?= count($noLayout); ?></div></div></div>
        <div class="col-6 col-md-3"><div class="border rounded p-2 bg-white"><div class="small text-muted">Failed documents (<?= $days; ?> days)</div><div class="fs-5 fw-bold <?= $errors ? 'text-danger' : 'text-success'; ?>"><?= count($errors); ?></div></div></div>
        <div class="col-6 col-md-3"><div class="border rounded p-2 bg-white"><div class="small text-muted">Stored files checked</div><div class="fs-5 fw-bold"><?= number_format($totAll); ?></div></div></div>
        <div class="col-6 col-md-3"><div class="border rounded p-2 bg-white"><div class="small text-muted">Missing or incomplete</div><div class="fs-5 fw-bold <?= $totBad ? 'text-danger' : 'text-success'; ?>"><?= number_format($totBad); ?></div></div></div>
    </div>

    <h5 class="mt-3">1. Document layouts</h5>
    <p class="small text-muted mb-1">A document can only be produced when its layout is <strong>Active</strong>. Activate or approve it in <a href="../doc_templates/index.php">Document Templates</a>.</p>
    <div class="table-responsive mb-3"><table class="table table-sm align-middle bg-white border mb-0">
        <thead class="table-light"><tr><th>Document</th><th>Layouts</th><th>Active layout</th><th>State</th></tr></thead><tbody>
        <?php foreach ($layouts as $l) { ?><tr>
            <td><?= $e($l['label']); ?><?= $l['legal'] ? ' <span class="badge bg-light text-dark border">legal review</span>' : ''; ?></td>
            <td><?= (int) $l['count']; ?></td>
            <td class="small"><?= $l['active'] ? $e(implode(', ', array_column($l['active'], 'name'))) : '—'; ?></td>
            <td><?= $l['active'] ? '<span class="badge bg-success">Ready</span>' : '<span class="badge bg-danger">Cannot be produced</span>'; ?></td>
        </tr><?php } ?></tbody></table></div>

    <h5 class="mt-3">2. Failed documents</h5>
    <?php if (!$errors) { ?><div class="alert alert-success py-2 small">No document failed in the last <?= $days; ?> days.</div><?php } else { ?>
    <div class="small mb-1"><?php foreach ($byKind as $k => $n) { ?><span class="badge bg-light text-dark border me-1"><?= $e(str_replace('_', ' ', $k)); ?>: <?= (int) $n; ?></span><?php } ?></div>
    <div class="table-responsive mb-3"><table class="table table-sm align-middle bg-white border mb-0 small">
        <thead class="table-light"><tr><th>Ref.</th><th>When</th><th>Document</th><th>Who</th><th>Cause</th></tr></thead><tbody>
        <?php foreach ($errors as $r) { ?><tr>
            <td class="text-nowrap">DOC-<?= (int) $r['id']; ?></td>
            <td class="text-nowrap"><?= $e(date('d M H:i', strtotime($r['created_at']))); ?></td>
            <td><?= $e(str_replace('_', ' ', $r['kind'])); ?><?= $r['ref'] !== '' ? ' · ' . $e($r['ref']) : ''; ?><div class="text-muted"><?= $e($r['side'] === 'portal' ? 'Customer Portal' : 'Staff'); ?></div></td>
            <td><?= $r['customer_id'] ? '<a href="../customers/view.php?id=' . (int) $r['customer_id'] . '">' . $e($r['customer_name'] ?: 'Customer #' . $r['customer_id']) . '</a>' : ($r['user_id'] ? 'Staff #' . (int) $r['user_id'] : '—'); ?></td>
            <td style="min-width:260px"><?= $e($r['message']); ?><div class="text-muted"><?= $e($r['place']); ?></div></td>
        </tr><?php } ?></tbody></table></div>
    <?php } ?>

    <h5 class="mt-3">3. Stored files</h5>
    <p class="small text-muted mb-1">Each file the system points to is looked up: it must be there and complete. Files seen by customers in the portal are marked.</p>
    <div class="table-responsive mb-4"><table class="table table-sm align-middle bg-white border mb-0 small">
        <thead class="table-light"><tr><th>Files</th><th class="text-end">Count</th><th class="text-end">Problems</th><th>Details</th></tr></thead><tbody>
        <?php foreach ($files as $f) { ?><tr>
            <td><?= $e($f['label']); ?><?= $f['portal'] ? ' <span class="badge bg-light text-dark border">portal</span>' : ''; ?><div class="text-muted"><?= $e($f['table'] . '.' . $f['col']); ?></div></td>
            <td class="text-end"><?= number_format($f['n']); ?></td>
            <td class="text-end"><?= $f['bad'] ? '<span class="text-danger fw-bold">' . count($f['bad']) . '</span>' : '<span class="text-success">0</span>'; ?></td>
            <td><?php if ($f['bad']) { foreach (array_slice($f['bad'], 0, 5) as [$rid, $ref, $why]) { ?><div>Record #<?= (int) $rid; ?> (<?= $e($ref); ?>): <?= $e($why); ?></div><?php } if (count($f['bad']) > 5) { ?><div class="text-muted">… and <?= count($f['bad']) - 5; ?> more</div><?php } } else { echo '<span class="text-muted">All present</span>'; } ?></td>
        </tr><?php } ?></tbody></table></div>
</div>
<?php include '../../includes/footer.php'; ?>