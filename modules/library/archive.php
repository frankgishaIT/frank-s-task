<?php
/**
 * NEW FILE: modules/library/archive.php — RM DIGITAL LIBRARY · GENERATED DOCUMENTS ARCHIVE (spec Part H).
 * One place to find every generated document (certificates, performance reports, admission letters, service agreements,
 * signed agreements) by type, person, service, branch, date, period, number and status. Nothing is copied: each entry opens
 * its source record, which keeps the version history, approvals and signatures (includes/doc_archive.php).
 * Each person sees only what they are allowed to: their own documents, or those their role covers.
 */
require '../../config/db.php';
require_once '../../includes/library_helpers.php';
require_once '../../includes/doc_archive.php';
require_once '../../includes/table_kit.php';
lib_ensure($conn);
lib_guard($conn);
$e = function ($v) { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); };
$me = (int) current_user_id();
$R = da_rights($conn, $me);
$f = ['type' => (string) ($_GET['type'] ?? ''), 'kind' => (string) ($_GET['kind'] ?? ''), 'status' => trim((string) ($_GET['status'] ?? '')), 'branch' => (int) ($_GET['branch'] ?? 0),
      'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : '', 'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : '', 'q' => trim((string) ($_GET['q'] ?? ''))];
$all = da_collect($conn, $R);
$count = []; foreach ($all as $r) { $count[$r['type']] = ($count[$r['type']] ?? 0) + 1; }
$rows = da_filter($all, $f);
$total = count($rows);
[$page, $per, $off] = tk_paging($total);
$show = array_slice($rows, $off, $per);
$branches = []; try { $branches = array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM branches ORDER BY name'), MYSQLI_ASSOC), 'name', 'id'); } catch (Throwable $ex) { }
include '../../includes/header.php'; include '../../includes/sidebar.php'; include __DIR__ . '/../../includes/library_theme.php';
?>
<style>.da-tbl td,.da-tbl th{font-size:12.5px;vertical-align:middle;padding:5px 8px}.da-tbl th{color:#5B6275;background:#F7F8FB;font-weight:600}.da-muted{font-size:11.5px;color:#8A90A2}
.da-chip{font-size:12px;border:1px solid #E1E4EE;border-radius:16px;padding:2px 10px;text-decoration:none;color:#374151;display:inline-block;margin:0 4px 4px 0}.da-chip.on{background:#1E2FE0;border-color:#1E2FE0;color:#fff}</style>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
  <div><h2 class="mb-0">Generated documents</h2><div class="small text-muted">RM Digital Library · certificates, performance reports, admission letters and service agreements, each linked to its source record and history</div></div>
  <a href="index.php" class="rm-btn rm-btn-secondary rm-btn-sm"><i class="bi bi-arrow-left me-1"></i>Library</a>
</div>
<div class="mb-2">
  <a class="da-chip<?= $f['type'] === '' ? ' on' : ''; ?>" href="?">All (<?= count($all); ?>)</a>
  <?php foreach (DA_GROUPS as $g => $types) { $n = array_sum(array_intersect_key($count, array_flip($types))); if (!$n) { continue; } ?><a class="da-chip<?= $f['type'] === $g ? ' on' : ''; ?>" href="?type=<?= urlencode($g); ?>"><?= $e($g); ?> (<?= $n; ?>)</a><?php } ?>
  <?php foreach (DA_TYPES as $k => $l) { if (empty($count[$k])) { continue; } ?><a class="da-chip<?= $f['type'] === $k ? ' on' : ''; ?>" href="?type=<?= $k; ?>"><?= $e($l); ?> (<?= (int) $count[$k]; ?>)</a><?php } ?>
</div>
<form class="row g-2 mb-2 align-items-end" method="get"><input type="hidden" name="type" value="<?= $e($f['type']); ?>">
  <div class="col-md-3"><input name="q" value="<?= $e($f['q']); ?>" class="form-control form-control-sm" placeholder="Number, name, title, service or period"></div>
  <div class="col-md-2"><select name="kind" class="form-select form-select-sm"><option value="">Employee, customer or student</option><?php foreach (['employee' => 'Employee', 'customer' => 'Customer', 'student' => 'Student / applicant'] as $k => $l) { ?><option value="<?= $k; ?>"<?= $f['kind'] === $k ? ' selected' : ''; ?>><?= $l; ?></option><?php } ?></select></div>
  <div class="col-md-2"><input name="status" value="<?= $e($f['status']); ?>" class="form-control form-control-sm" placeholder="Status (e.g. Signed)"></div>
  <?php if ($branches) { ?><div class="col-md-2"><select name="branch" class="form-select form-select-sm"><option value="">All branches</option><?php foreach ($branches as $id => $n) { ?><option value="<?= (int) $id; ?>"<?= $f['branch'] === (int) $id ? ' selected' : ''; ?>><?= $e($n); ?></option><?php } ?></select></div><?php } ?>
  <div class="col-md-1"><input type="date" name="from" value="<?= $e($f['from']); ?>" class="form-control form-control-sm" title="From"></div>
  <div class="col-md-1"><input type="date" name="to" value="<?= $e($f['to']); ?>" class="form-control form-control-sm" title="To"></div>
  <div class="col-md-1"><button class="btn btn-primary btn-sm w-100">Search</button></div>
</form>
<div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table da-tbl mb-0" data-no-pager>
<thead><tr><th>Document</th><th>Number</th><th>Employee / customer / student</th><th>Service · period</th><th>Branch</th><th>Date</th><th>Status</th><th>Integrity</th><th></th></tr></thead><tbody>
<?php if (!$show) { ?><tr><td colspan="9" class="da-muted">No document<?= array_filter($f) ? ' matches these filters' : ' you may see yet'; ?>.</td></tr><?php } ?>
<?php foreach ($show as $r) { ?><tr>
  <td><div class="fw-semibold"><?= $e(DA_TYPES[$r['type']]); ?></div><div class="da-muted"><?= $e($r['title']); ?></div></td>
  <td class="text-nowrap"><?= $e($r['number'] ?: '—'); ?></td>
  <td><?= $e($r['person']); ?> <span class="da-muted"><?= $e($r['kind']); ?></span></td>
  <td><?= $e(trim($r['service'] . ($r['service'] && $r['period'] ? ' · ' : '') . $r['period'])); ?></td>
  <td><?= $e($r['branch_id'] ? ($branches[$r['branch_id']] ?? '#' . $r['branch_id']) : '—'); ?></td>
  <td class="text-nowrap"><?= $r['date'] ? date('d M Y', strtotime($r['date'])) : '—'; ?></td>
  <td><?= $e($r['status']); ?></td>
  <td class="da-muted" style="max-width:220px"><?= $e($r['integrity']); ?></td>
  <td class="text-nowrap"><a class="btn btn-light border btn-sm py-0" href="<?= $e($r['open']); ?>">Open</a><?php if ($r['pdf']) { ?> <a class="btn btn-light border btn-sm py-0" href="<?= $e($r['pdf']); ?>" target="_blank">PDF</a><?php } ?></td></tr><?php } ?>
</tbody></table></div></div>
<?= tk_nav($total, $page, $per, 'documents'); ?>
<div class="da-muted mt-2">Documents are kept where they were generated, with their version history, approvals and signatures; signed agreements and issued certificates are never replaced. Uploaded files of the Library stay under <a href="index.php">All documents</a>.</div>
<?php include '../../includes/footer.php'; ?>