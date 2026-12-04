<?php
/**
 * NEW FILE: modules/delegations/suggestions.php — SERVICE SUGGESTIONS FROM RM TASKERS (Task 4.1, 4.4).
 * Management sees new suggestions, services RISE MOTIVE does not offer yet, demand (how many Taskers suggest the same
 * service), proposed minimum / maximum prices, and who could receive future delegations; and decides: start the review,
 * ask for information, decline (reason), link to an existing service, or approve as a new service (added to RM Offerings
 * through the normal "Add product / service" form, then linked). The Tasker can be registered as a provider of the service.
 * SkillBank stays separate: the Tasker's verified skills are only SHOWN here. View: delegations.view · decide: delegations.taskers.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/dl_suggestions.php';
dl_require($conn, 'view');
dls_ensure($conn);
$can = dlc($conn, 'taskers');
$back = 'suggestions.php' . (isset($_GET['id']) ? '?id=' . (int) $_GET['id'] : '');
if (isset($_GET['file'])) {
    $ev = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT file_ref, file_name FROM dl_suggestion_events WHERE id = ' . (int) $_GET['file'] . ' AND file_ref IS NOT NULL'));
    if (!$ev) { http_response_code(404); exit('File not found.'); }
    require_once __DIR__ . '/../../includes/evidence_store.php';
    evidence_output($conn, $ev['file_ref'], $ev['file_name']);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$can) { dl_go($back, 'error', 'Only people who manage RM Taskers and services can decide on suggestions.'); }
    if (!dl_csrf_ok()) { dl_go($back, 'error', 'The form expired. Please try again.'); }
    $sg = dls_get($conn, (int) ($_POST['id'] ?? 0));
    if (!$sg) { dl_go('suggestions.php', 'error', 'Suggestion not found.'); }
    $act = (string) ($_POST['act'] ?? ''); $u = dl_uid(); $note = (string) ($_POST['note'] ?? '');
    $rate = isset($_POST['add_provider']) ? (float) ($_POST['rate_pct'] ?? 0) : null;
    if ($rate !== null && ($rate <= 0 || $rate > 100)) { dl_go($back, 'error', 'Give the RM Tasker\'s share in % (1–100) to register it as provider.'); }
    if ($act === 'message') {
        $m = mb_substr(trim($note), 0, 1000); if ($m === '') { dl_go($back, 'error', 'Write the message.'); }
        dls_event($conn, (int) $sg['id'], 'staff', $u, 'message', $m); dl_go($back, 'success', 'Message added (the RM Tasker sees it in the portal).');
    }
    if ($act === 'provider') {
        if (!in_array($sg['status'], ['Approved', 'Linked'], true) || !$sg['product_id']) { dl_go($back, 'error', 'Only for an approved or linked suggestion.'); }
        if ($rate === null) { dl_go($back, 'error', 'Give the RM Tasker\'s share.'); }
        $oid = dls_add_offering($conn, $sg, (int) $sg['product_id'], $rate, $u);
        mysqli_query($conn, 'UPDATE dl_suggestions SET offering_id = ' . (int) $oid . ' WHERE id = ' . (int) $sg['id']);
        dls_event($conn, (int) $sg['id'], 'staff', $u, 'provider', 'RM Tasker registered as provider of the service (' . $rate . '%)');
        dl_go($back, 'success', 'RM Tasker registered as provider of the service.');
    }
    [$ok, $m] = dls_decide($conn, $sg, $act, $note, $u, isset($_POST['product_id']) ? (int) $_POST['product_id'] : null, $rate);
    dl_go($back, $ok ? 'success' : 'error', $m);
}
$st = in_array($_GET['status'] ?? '', DLS_STATUSES, true) ? $_GET['status'] : ($_GET['status'] ?? 'open');
$q = trim((string) ($_GET['q'] ?? ''));
$where = $st === 'open' ? "s.status IN ('Submitted', 'Under Review', 'Needs Information')" : ($st === 'all' ? '1 = 1' : "s.status = '" . mysqli_real_escape_string($conn, $st) . "'");
if (!empty($_GET['tasker'])) { $where .= ' AND s.party_id = ' . (int) $_GET['tasker']; }
if ($q !== '') { $qq = mysqli_real_escape_string($conn, $q); $where .= " AND (s.name LIKE '%$qq%' OR s.category LIKE '%$qq%' OR s.ref LIKE '%$qq%')"; }
$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT s.*, p.product_name FROM dl_suggestions s LEFT JOIN products p ON p.id = s.product_id WHERE $where ORDER BY s.id DESC LIMIT 300"), MYSQLI_ASSOC);
$k = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(status = 'Submitted') new_n, SUM(status IN ('Submitted', 'Under Review', 'Needs Information')) open_n, COUNT(DISTINCT party_id) taskers, COUNT(*) total FROM dl_suggestions WHERE status <> 'Withdrawn'"));
// market view: the same service suggested by several Taskers (grouped by name), with the price range and whether it is offered
$market = [];
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, party_id, name, category, min_price, max_price, currency, status, product_id FROM dl_suggestions WHERE status NOT IN ('Withdrawn', 'Declined')"), MYSQLI_ASSOC) as $r) {
    $key = mb_strtolower(trim(preg_replace('/\s+/', ' ', $r['name'])));
    $m = &$market[$key];
    $m = $m ?? ['name' => $r['name'], 'category' => $r['category'], 'taskers' => [], 'min' => null, 'max' => null, 'cur' => [], 'offered' => null, 'n' => 0];
    $m['taskers'][(int) $r['party_id']] = 1; $m['n']++; $m['cur'][$r['currency']] = 1;
    if ($r['currency'] === 'RWF') { $m['min'] = $m['min'] === null ? (float) $r['min_price'] : min($m['min'], (float) $r['min_price']); $m['max'] = max((float) $m['max'], (float) $r['max_price']); }
    if ($r['product_id']) { $m['offered'] = true; }
    unset($m);
}
foreach ($market as $key => &$m) { if ($m['offered'] === null) { $m['offered'] = (bool) array_filter(dls_similar($conn, $m['name'], 3), function ($p) { return (int) $p['is_active'] === 1; }); } } unset($m);
uasort($market, function ($a, $b) { return [count($b['taskers']), $b['n']] <=> [count($a['taskers']), $a['n']]; });
$notOffered = count(array_filter($market, function ($m) { return !$m['offered']; }));
$cur = isset($_GET['id']) ? dls_get($conn, (int) $_GET['id']) : null;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
dl_tabs($conn, 'suggestions.php', 'Service suggestions from RM Taskers');
?>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $kk => $c) { if (!empty($_GET[$kk])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . dl_e($_GET[$kk]) . '</div>'; } } ?>
<div class="row g-2 mb-2">
    <div class="col-6 col-md-3"><a class="text-decoration-none" href="?status=Submitted"><div class="dl-kpi"><div class="l">New</div><div class="v"><?= (int) $k['new_n']; ?></div></div></a></div>
    <div class="col-6 col-md-3"><a class="text-decoration-none" href="?status=open"><div class="dl-kpi"><div class="l">Waiting for a decision</div><div class="v"><?= (int) $k['open_n']; ?></div></div></a></div>
    <div class="col-6 col-md-3"><div class="dl-kpi"><div class="l">Services not offered yet</div><div class="v"><?= $notOffered; ?></div></div></div>
    <div class="col-6 col-md-3"><div class="dl-kpi"><div class="l">RM Taskers who suggested</div><div class="v"><?= (int) $k['taskers']; ?></div></div></div>
</div>
<div class="row g-3">
<div class="<?= $cur ? 'col-lg-6' : 'col-lg-7'; ?>">
<form class="d-flex gap-1 mb-2 small"><select name="status" class="form-select form-select-sm" style="max-width:200px"><option value="open" <?= $st === 'open' ? 'selected' : ''; ?>>Waiting for a decision</option><option value="all" <?= $st === 'all' ? 'selected' : ''; ?>>All</option><?php foreach (DLS_STATUSES as $x) { ?><option value="<?= $x; ?>" <?= $st === $x ? 'selected' : ''; ?>><?= dl_e(DLS_LABELS[$x] ?? $x); ?></option><?php } ?></select><input name="q" value="<?= dl_e($q); ?>" class="form-control form-control-sm" placeholder="Service, category, reference" style="max-width:240px"><button class="btn btn-outline-secondary btn-sm">Filter</button></form>
<div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table table-sm dl-tbl mb-0"><thead><tr class="table-light"><th class="ps-2">Suggestion</th><th>RM Tasker</th><th class="text-end">Proposed price</th><th>Status</th></tr></thead><tbody>
<?php foreach ($rows as $r) { $tk = dl_tasker($conn, (int) $r['party_id']); ?>
<tr class="<?= $cur && (int) $cur['id'] === (int) $r['id'] ? 'table-active' : ''; ?>"><td class="ps-2"><a href="?id=<?= (int) $r['id']; ?>&status=<?= urlencode($st); ?>"><?= dl_e($r['name']); ?></a><div class="text-muted"><?= dl_e($r['ref']); ?><?= $r['category'] ? ' · ' . dl_e($r['category']) : ''; ?> · <?= dl_e(date('d M Y', strtotime($r['created_at']))); ?></div></td>
<td><?= $tk ? dl_e($tk['display']) . ' <span class="text-muted">' . dl_e($tk['code']) . '</span>' : '—'; ?></td><td class="text-end text-nowrap"><?= dl_e($r['currency']); ?> <?= number_format((float) $r['min_price']); ?>–<?= number_format((float) $r['max_price']); ?></td><td><?= dls_pill($r['status']); ?></td></tr>
<?php } ?>
<?php if (!$rows) { ?><tr><td colspan="4" class="text-center text-muted py-3">No suggestion here. RM Taskers suggest services from the RM Tasker Portal ("Suggest a Service").</td></tr><?php } ?>
</tbody></table></div></div>
<div class="card border-0 shadow-sm mt-3"><div class="card-body p-0"><div class="p-2 small fw-semibold">Market view — services suggested, by name</div><table class="table table-sm dl-tbl mb-0"><thead><tr class="table-light"><th class="ps-2">Service</th><th class="text-center">RM Taskers</th><th class="text-end">Price range (RWF)</th><th>In RM Offerings?</th></tr></thead><tbody>
<?php foreach (array_slice($market, 0, 30) as $m) { ?><tr><td class="ps-2"><a href="?status=all&q=<?= urlencode($m['name']); ?>"><?= dl_e($m['name']); ?></a><?= $m['category'] ? ' <span class="text-muted">· ' . dl_e($m['category']) . '</span>' : ''; ?></td><td class="text-center"><?= count($m['taskers']); ?></td><td class="text-end"><?= $m['min'] !== null ? number_format($m['min']) . '–' . number_format($m['max']) : '—'; ?><?= count($m['cur']) > 1 || !isset($m['cur']['RWF']) ? ' <span class="text-muted">(+ other currencies)</span>' : ''; ?></td><td><?= $m['offered'] ? '<span class="dl-st dl-ok">offered</span>' : '<span class="dl-st dl-warn">not offered</span>'; ?></td></tr><?php } ?>
<?php if (!$market) { ?><tr><td colspan="4" class="text-center text-muted py-2">—</td></tr><?php } ?>
</tbody></table></div></div>
</div>
<div class="<?= $cur ? 'col-lg-6' : 'col-lg-5'; ?>">
<?php if ($cur) { $tk = dl_tasker($conn, (int) $cur['party_id']); $pf = dls_profile($conn, (int) $cur['party_id']); $ev = dls_events($conn, (int) $cur['id']); $sim = dls_similar($conn, $cur['name']);
    $skills = []; try { require_once __DIR__ . '/../../includes/sb_tasker.php'; $skills = array_values(array_filter(sbt_skills($conn, (int) $cur['party_id']), function ($x) { return in_array($x['status'], ['Verified', 'Partially Verified', 'Workplace Proven'], true); })); } catch (Throwable $ex) { $skills = []; }
    $agr = ''; try { require_once __DIR__ . '/../../includes/dl_agreements.php'; [, $agr] = dla_state($conn, (int) $cur['party_id']); } catch (Throwable $ex) { $agr = ''; }
    $others = mysqli_fetch_all(mysqli_query($conn, "SELECT s.party_id, s.min_price, s.max_price, s.currency, s.ref FROM dl_suggestions s WHERE s.id <> " . (int) $cur['id'] . " AND LOWER(s.name) = '" . mysqli_real_escape_string($conn, mb_strtolower(trim($cur['name']))) . "' AND s.status NOT IN ('Withdrawn', 'Declined')"), MYSQLI_ASSOC);
    $services = mysqli_fetch_all(mysqli_query($conn, "SELECT id, product_name, product_code FROM products WHERE item_type = 'Service' AND is_active = 1 ORDER BY product_name"), MYSQLI_ASSOC); ?>
<div class="card border-0 shadow-sm"><div class="card-body small">
    <div class="d-flex justify-content-between gap-2"><h6 class="mb-0"><?= dl_e($cur['name']); ?></h6><?= dls_pill($cur['status']); ?></div>
    <div class="text-muted mb-2"><?= dl_e($cur['ref']); ?> · <?= dl_e(date('d M Y H:i', strtotime($cur['created_at']))); ?><?= $cur['product_name'] ? ' · service: <b>' . dl_e($cur['product_name']) . '</b>' : ''; ?></div>
    <?php if ($tk) { ?><div class="d-flex align-items-center gap-2 border rounded p-2 mb-2"><?= dls_avatar(['photo_ref' => $pf['photo_ref'], 'display' => $tk['display']], 'tasker_photo.php?party=' . (int) $tk['id'], 40); ?>
        <div><a href="tasker.php?id=<?= (int) $tk['id']; ?>"><?= dl_e($tk['display']); ?></a> · <?= dl_e($tk['code']); ?> · <?= dl_e($tk['tasker_status']); ?><?= $tk['quality_rating'] ? ' · rating ' . number_format((float) $tk['quality_rating'], 1) . '/5' : ''; ?><div class="text-muted"><?= dl_e($agr); ?><?= $skills ? ' · SkillBank: ' . dl_e(implode(', ', array_slice(array_column($skills, 'skill'), 0, 4))) : ' · no verified SkillBank skill'; ?></div></div></div><?php } ?>
    <table class="table table-sm mb-2"><?php foreach (['Category' => $cur['category'], 'Description' => $cur['description'], 'Coverage' => $cur['coverage'], 'Proposed price' => $cur['currency'] . ' ' . number_format((float) $cur['min_price']) . ' – ' . number_format((float) $cur['max_price']), 'Completion time' => $cur['est_time'], 'Customer information needed' => $cur['customer_info'], 'Documents needed' => $cur['documents'], 'Experience' => $cur['experience'], 'Supporting information' => $cur['supporting']] as $kk => $v) { if ($v === null || $v === '') { continue; } ?><tr><td class="text-muted" style="width:34%"><?= $kk; ?></td><td><?= nl2br(dl_e($v)); ?></td></tr><?php } ?></table>
    <div class="mb-2"><b>Already in RM Offerings?</b> <?= $sim ? implode(', ', array_map(function ($p) { return '<a href="offering.php?id=' . (int) $p['id'] . '">' . dl_e($p['product_name']) . '</a>' . ((int) $p['is_active'] ? '' : ' (inactive)'); }, $sim)) : '<span class="text-warning">nothing similar: a service RISE MOTIVE does not offer</span>'; ?></div>
    <?php if ($others) { ?><div class="mb-2"><b>Also suggested by</b> <?= count($others); ?> other RM Tasker(s): <?= dl_e(implode('; ', array_map(function ($o) use ($conn) { $x = dl_tasker($conn, (int) $o['party_id']); return ($x ? $x['display'] : '?') . ' ' . $o['currency'] . ' ' . number_format((float) $o['min_price']) . '–' . number_format((float) $o['max_price']); }, $others))); ?></div><?php } ?>
    <div class="fw-semibold">History</div>
    <?php foreach ($ev as $x) { ?><div class="border-top py-1"><span class="text-muted"><?= dl_e(date('d M Y H:i', strtotime($x['created_at']))); ?> · <?= $x['actor'] === 'tasker' ? 'RM Tasker' : dl_e($x['names'] ?? 'Staff'); ?>:</span> <?= $x['file_ref'] ? '<a href="?file=' . (int) $x['id'] . '" target="_blank"><i class="bi bi-paperclip"></i> ' . dl_e($x['file_name']) . '</a>' : dl_e(str_replace('_', ' ', $x['action'])) . ($x['note'] ? ' — ' . dl_e($x['note']) : ''); ?></div><?php } ?>
    <?php if ($can) { $open = in_array($cur['status'], DLS_OPEN, true); ?>
    <div class="border-top pt-2 mt-2">
    <?php if ($open) { ?>
        <?php if ($cur['status'] === 'Submitted') { ?><form method="post" class="d-inline"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><button name="act" value="review" class="btn btn-outline-primary btn-sm py-0 mb-2">Start the review</button></form><?php } ?>
        <a href="../products/create.php?sug=<?= (int) $cur['id']; ?>" class="btn btn-success btn-sm py-0 mb-2">Approve as a new service…</a>
        <form method="post" class="border rounded p-2 mb-2"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input type="hidden" name="act" value="link">
            <div class="fw-semibold mb-1">Link to an existing service</div><select name="product_id" class="form-select form-select-sm mb-1"><option value="">Choose…</option><?php foreach ($services as $p) { ?><option value="<?= (int) $p['id']; ?>" <?= $sim && (int) $sim[0]['id'] === (int) $p['id'] ? 'selected' : ''; ?>><?= dl_e($p['product_name']); ?></option><?php } ?></select>
            <label class="d-flex align-items-center gap-1 mb-1"><input type="checkbox" name="add_provider" value="1" checked> Register the RM Tasker as provider, share <input name="rate_pct" value="<?= dl_e(dl_setting($conn, 'default_rate') ?: '60'); ?>" class="form-control form-control-sm py-0" style="width:60px">%</label>
            <input name="note" class="form-control form-control-sm mb-1" placeholder="Note to the RM Tasker (optional)"><button class="btn btn-outline-success btn-sm py-0">Link</button></form>
        <form method="post" class="d-flex gap-1 mb-1"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input name="note" class="form-control form-control-sm" placeholder="Information needed"><button name="act" value="info" class="btn btn-outline-warning btn-sm text-nowrap py-0">Ask for information</button></form>
        <form method="post" class="d-flex gap-1 mb-1"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input name="note" class="form-control form-control-sm" placeholder="Reason"><button name="act" value="decline" class="btn btn-outline-danger btn-sm text-nowrap py-0">Decline</button></form>
    <?php } elseif (in_array($cur['status'], ['Approved', 'Linked'], true) && !$cur['offering_id'] && $cur['product_id']) { ?>
        <form method="post" class="d-flex gap-1 align-items-center mb-1"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input type="hidden" name="act" value="provider"><input type="hidden" name="add_provider" value="1">Register the RM Tasker as provider, share <input name="rate_pct" value="<?= dl_e(dl_setting($conn, 'default_rate') ?: '60'); ?>" class="form-control form-control-sm py-0" style="width:60px">% <button class="btn btn-outline-success btn-sm py-0">Register</button></form>
    <?php } ?>
        <form method="post" class="d-flex gap-1"><?= dl_csrf_field(); ?><input type="hidden" name="id" value="<?= (int) $cur['id']; ?>"><input type="hidden" name="act" value="message"><input name="note" class="form-control form-control-sm" placeholder="Message to the RM Tasker"><button class="btn btn-outline-secondary btn-sm py-0">Send</button></form>
    </div>
    <?php } ?>
</div></div>
<?php } else { ?><div class="small text-muted">Choose a suggestion to review it. Suggestions are what RM Taskers declare about their services and prices; RM SkillBank remains RISE MOTIVE's own verification of skills.</div><?php } ?>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>