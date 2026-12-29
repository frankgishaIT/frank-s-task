<?php
/**
 * NEW FILE: modules/learning/products.php — PRICES & ACCESS of an online course (spec 24, batch 63).
 * What learners can buy (full course, unit, lesson, activity, subject, subscription), each with its price, access
 * duration, certificate and tutor eligibility and conditions; who holds access, pending invoices, and access granted
 * by staff (with a reason). learning.courses or learning.finance; granting access needs learning.finance.
 */
require __DIR__ . '/content_common.php';
require_once __DIR__ . '/../../includes/lc_access.php';
if (!lcs_can($conn, 'courses') && !lcs_can($conn, 'finance')) { lcs_deny(); }
lc3_ensure($conn);
lc3_sync($conn);
$cid = (int) ($_GET['course'] ?? $_POST['course'] ?? 0);
$course = $cid ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_courses WHERE id = $cid")) : null;
$self = 'products.php' . ($cid ? '?course=' . $cid : '');
$t = function (string $k, int $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go($self, 'error', 'The form expired.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = lc2_now();
    if ($do === 'save') {
        $kind = isset(LC3_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'course'; $pid = (int) ($_POST['product_id'] ?? 0);
        $ref = (int) ($_POST['ref_' . $kind] ?? 0) ?: null; $co = in_array($kind, ['subject', 'subscription'], true) ? null : $cid;
        if (in_array($kind, ['course', 'unit', 'lesson', 'activity', 'exam'], true) && !$cid) { lcs_go($self, 'error', 'Open a course first.'); }
        $checks = ['exam' => "SELECT 1 FROM lc_papers WHERE id = %d AND course_id = $cid", 'unit' => "SELECT 1 FROM lc_modules WHERE id = %d AND course_id = $cid", 'lesson' => "SELECT 1 FROM lc_lessons WHERE id = %d AND course_id = $cid", 'activity' => "SELECT 1 FROM lc_activities WHERE id = %d AND course_id = $cid", 'subject' => 'SELECT 1 FROM lc_categories WHERE id = %d'];
        if (isset($checks[$kind]) && (!$ref || !mysqli_fetch_row(mysqli_query($conn, sprintf($checks[$kind], $ref))))) { lcs_go($self, 'error', 'Choose what the ' . strtolower(LC3_KINDS[$kind]) . ' gives access to.'); }
        if (!in_array($kind, array_keys($checks), true)) { $ref = null; }
        $price = max(0, round((float) ($_POST['price'] ?? 0), 2)); $days = (int) ($_POST['access_days'] ?? 0) ?: null;
        if ($kind === 'subscription' && !$days) { lcs_go($self, 'error', 'A subscription needs its duration in days.'); }
        $name = $t('name', 200) ?: (LC3_KINDS[$kind] . ($course && $kind === 'course' ? ' — ' . $course['title'] : ''));
        $cert = !empty($_POST['certificate']) ? 1 : 0; $tut = !empty($_POST['tutor_support']) ? 1 : 0; $att = (int) ($_POST['attempts'] ?? 0) ?: null;
        $rt = $t('refund_terms', 400); $rn = $t('renewal_terms', 400); $rs = $t('restrictions', 400);
        if ($pid) { $s = mysqli_prepare($conn, 'UPDATE lc_products SET kind = ?, ref_id = ?, name = ?, price = ?, access_days = ?, certificate = ?, tutor_support = ?, attempts = ?, refund_terms = ?, renewal_terms = ?, restrictions = ?, updated_at = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'sisdiiiissssi', $kind, $ref, $name, $price, $days, $cert, $tut, $att, $rt, $rn, $rs, $now, $pid); }
        else { $s = mysqli_prepare($conn, 'INSERT INTO lc_products (course_id, kind, ref_id, name, price, access_days, certificate, tutor_support, attempts, refund_terms, renewal_terms, restrictions, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'isisdiiiisssis', $co, $kind, $ref, $name, $price, $days, $cert, $tut, $att, $rt, $rn, $rs, $LC2_ME, $now); }
        mysqli_stmt_execute($s); try { lc_audit($conn, $pid ? 'product_changed' : 'product_created', 'lc_product', $pid ?: (int) mysqli_insert_id($conn), ['kind' => $kind, 'price' => $price, 'days' => $days]); } catch (Throwable $e) { }
        lcs_go($self, 'success', 'Saved. Changes apply to new purchases; access already sold keeps its conditions.');
    }
    if ($do === 'online_user') {
        if (!lcs_can($conn, 'settings')) { lcs_go($self, 'error', 'Only Learning Centre settings can change this.'); }
        $u = (int) ($_POST['user_id'] ?? 0);
        if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM users WHERE id = $u AND is_active = 1"))) { lcs_go($self, 'error', 'Choose an active staff account.'); }
        lc_setting_set($conn, 'online_sales_user', (string) $u); lcs_go($self, 'success', 'Online orders will be recorded under this account.');
    }
    if ($do === 'toggle') { mysqli_query($conn, 'UPDATE lc_products SET is_active = 1 - is_active WHERE id = ' . (int) $_POST['product_id']); lcs_go($self, 'success', 'Changed.'); }
    if ($do === 'grant') {
        if (!lcs_can($conn, 'finance')) { lcs_go($self, 'error', 'Only Learning Centre finance can grant access.'); }
        $cust = (int) ($_POST['customer_id'] ?? 0); $why = $t('reason', 300);
        if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM customers WHERE id = $cust"))) { lcs_go($self, 'error', 'Customer not found (use the RMC number).'); }
        if (mb_strlen($why) < 5) { lcs_go($self, 'error', 'Give the reason (scholarship, partner, correction …).'); }
        try { lc3_buy($conn, $cust, (int) $_POST['product_id'], 'grant', $LC2_ME, $why); } catch (RuntimeException $e) { lcs_go($self, 'error', $e->getMessage()); }
        lcs_go($self, 'success', 'Access granted (no invoice).');
    }
    if ($do === 'revoke') {
        $eid = (int) $_POST['entitlement_id']; $why = $t('reason', 300); $e = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_entitlements WHERE id = $eid"));
        if (!lcs_can($conn, 'finance') || !$e || $e['sale_id'] || $e['contract_id']) { lcs_go($self, 'error', 'Only granted access can be removed here; paid access follows its invoice (cancel or refund it in Sales).'); }
        if (mb_strlen($why) < 5) { lcs_go($self, 'error', 'Give the reason.'); }
        mysqli_query($conn, "UPDATE lc_entitlements SET status = 'revoked', changed_at = '$now' WHERE id = $eid"); lc3_ent_log($conn, $eid, $e['status'], 'revoked', $why, $LC2_ME); lcs_go($self, 'success', 'Access removed.');
    }
}
$where = $cid ? "p.course_id = $cid OR (p.course_id IS NULL)" : '1 = 1';
$products = mysqli_fetch_all(mysqli_query($conn, "SELECT p.*, (SELECT COUNT(*) FROM lc_entitlements e WHERE e.product_id = p.id AND e.status = 'active') active_n, (SELECT COUNT(*) FROM lc_entitlements e WHERE e.product_id = p.id AND e.status = 'pending') pending_n,
    (SELECT COALESCE(SUM(e.price), 0) FROM lc_entitlements e JOIN sales s ON s.id = e.sale_id WHERE e.product_id = p.id AND e.status IN ('active', 'expired')) revenue FROM lc_products p WHERE $where ORDER BY p.course_id IS NULL, p.kind, p.price"), MYSQLI_ASSOC);
$ents = mysqli_fetch_all(mysqli_query($conn, "SELECT e.*, c.name cname, p.name pname, l.first_name child FROM lc_entitlements e JOIN customers c ON c.id = e.customer_id JOIN lc_products p ON p.id = e.product_id LEFT JOIN lc_learners l ON l.id = e.learner_id AND e.learner_id > 0 WHERE " . ($cid ? "e.course_id = $cid OR e.course_id IS NULL" : '1 = 1') . " ORDER BY e.id DESC LIMIT 200"), MYSQLI_ASSOC);
$units = $cid ? mysqli_fetch_all(mysqli_query($conn, "SELECT id, code, name FROM lc_modules WHERE course_id = $cid ORDER BY sort, id"), MYSQLI_ASSOC) : [];
$lessons = $cid ? mysqli_fetch_all(mysqli_query($conn, "SELECT id, title FROM lc_lessons WHERE course_id = $cid ORDER BY sort, id"), MYSQLI_ASSOC) : [];
$papers = []; try { $papers = $cid ? mysqli_fetch_all(mysqli_query($conn, "SELECT id, title FROM lc_papers WHERE course_id = $cid AND status IN ('approved', 'published') ORDER BY title"), MYSQLI_ASSOC) : []; } catch (Throwable $e) { }
$acts = $cid ? mysqli_fetch_all(mysqli_query($conn, "SELECT id, title FROM lc_activities WHERE course_id = $cid ORDER BY id"), MYSQLI_ASSOC) : [];
$cats = lc2_categories($conn, true);
$edit = null; foreach ($products as $p) { if ((int) $p['id'] === (int) ($_GET['edit'] ?? 0)) { $edit = $p; } }
$E = $edit ?: ['id' => 0, 'kind' => 'course', 'ref_id' => null, 'name' => '', 'price' => '', 'access_days' => '', 'certificate' => 1, 'tutor_support' => 0, 'attempts' => '', 'refund_terms' => '', 'renewal_terms' => '', 'restrictions' => ''];
$stCol = ['active' => 'bg-success', 'pending' => 'bg-primary', 'suspended' => 'bg-warning', 'revoked' => 'bg-secondary', 'expired' => 'bg-light text-dark border'];
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'content.php', 'Online content');
lc2_nav($conn, 'products.php');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h5 class="mb-0">Prices &amp; access<?= $course ? ' — ' . lc2_e($course['title']) : ''; ?></h5><?php if ($course) { ?><a href="content_course.php?id=<?= $cid; ?>" class="btn btn-outline-secondary btn-sm">Back to the course</a><?php } ?></div>
<div class="small text-muted mb-2">Buying creates a normal RM invoice. Access opens by itself when the invoice is fully paid, is suspended if the payment is reversed, and ends if the invoice is cancelled or refunded.</div>
<div class="row g-3">
<div class="col-xl-7">
    <div class="card border-0 shadow-sm mb-3"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
        <thead><tr><th class="ps-3">What the learner buys</th><th class="text-end">Price</th><th>Includes</th><th class="text-center">Active / waiting</th><th></th></tr></thead><tbody>
        <?php foreach ($products as $p) { ?><tr class="<?= $p['is_active'] ? '' : 'text-muted'; ?>"><td class="ps-3"><b><?= lc2_e($p['name']); ?></b><div class="text-muted"><?= lc2_e(LC3_KINDS[$p['kind']]); ?><?= $p['is_active'] ? '' : ' · hidden'; ?></div></td>
            <td class="text-end text-nowrap"><?= (float) $p['price'] > 0 ? lc3_money($p['price']) : 'Free'; ?></td><td><?= lc2_e(implode(' · ', lc3_includes($conn, $p))); ?></td>
            <td class="text-center"><?= (int) $p['active_n']; ?> / <?= (int) $p['pending_n']; ?><?= (float) $p['revenue'] > 0 ? '<div class="text-muted">' . lc3_money($p['revenue']) . '</div>' : ''; ?></td>
            <td class="text-end pe-3 text-nowrap"><a href="?course=<?= $cid; ?>&edit=<?= (int) $p['id']; ?>" class="btn btn-outline-primary btn-sm py-0">Edit</a> <form method="post" class="d-inline"><?= lcs_csrf_field(); ?><input type="hidden" name="course" value="<?= $cid; ?>"><input type="hidden" name="product_id" value="<?= (int) $p['id']; ?>"><button name="do" value="toggle" class="btn btn-link btn-sm p-0"><?= $p['is_active'] ? 'hide' : 'show'; ?></button></form></td></tr><?php } ?>
        <?php if (!$products) { ?><tr><td colspan="5" class="text-center text-muted py-3">No price yet: learners cannot buy this course.</td></tr><?php } ?></tbody></table></div></div></div>
    <div class="card border-0 shadow-sm"><div class="card-body small"><h6 class="mb-1">Who has access</h6>
        <div class="table-responsive" style="max-height:420px"><table class="table table-sm mb-0"><thead><tr><th>Learner</th><th>What</th><th>Status</th><th>Invoice</th><th>Until</th><th></th></tr></thead><tbody>
        <?php foreach ($ents as $e) { ?><tr><td><?= $e['child'] ? lc2_e($e['child']) . ' <span class="text-muted">(child of</span> ' : ''; ?><?= lc2_e($e['cname']); ?><?= $e['child'] ? '<span class="text-muted">)</span>' : ''; ?> <span class="text-muted">RMC<?= str_pad((string) $e['customer_id'], 6, '0', STR_PAD_LEFT); ?></span></td><td><?= lc2_e($e['pname']); ?></td><td><span class="badge <?= $stCol[$e['status']] ?? 'bg-secondary'; ?>"><?= lc2_e($e['status']); ?></span><?= $e['source'] === 'grant' ? ' <span class="text-muted">granted</span>' : ($e['source'] === 'institution' ? ' <span class="text-muted">institution</span>' : ''); ?></td>
            <td><?= $e['sale_id'] ? '<a href="../sales/invoice.php?id=' . (int) $e['sale_id'] . '" target="_blank">RM' . str_pad((string) $e['sale_id'], 6, '0', STR_PAD_LEFT) . '</a>' : '—'; ?></td><td class="text-nowrap"><?= $e['ends_at'] ? date('d M Y', strtotime($e['ends_at'])) : ($e['status'] === 'active' ? 'no end' : '—'); ?></td>
            <td><?php if (!$e['sale_id'] && !$e['contract_id'] && $e['status'] === 'active' && lcs_can($conn, 'finance')) { ?><form method="post" class="d-flex gap-1"><?= lcs_csrf_field(); ?><input type="hidden" name="course" value="<?= $cid; ?>"><input type="hidden" name="entitlement_id" value="<?= (int) $e['id']; ?>"><input name="reason" class="form-control form-control-sm py-0" style="width:120px" placeholder="Reason"><button name="do" value="revoke" class="btn btn-link btn-sm p-0 text-danger">remove</button></form><?php } ?></td></tr><?php } ?>
        <?php if (!$ents) { ?><tr><td colspan="6" class="text-muted">Nobody yet.</td></tr><?php } ?></tbody></table></div></div></div>
</div>
<div class="col-xl-5">
    <form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="save"><input type="hidden" name="course" value="<?= $cid; ?>"><input type="hidden" name="product_id" value="<?= (int) $E['id']; ?>">
        <h6 class="mb-1"><?= $E['id'] ? 'Edit offer' : 'New offer'; ?></h6>
        <div class="row g-1">
            <div class="col-12"><select name="kind" id="lcpKind" class="form-select form-select-sm"><?php foreach (LC3_KINDS as $k => $l) { if (!$cid && in_array($k, ['course', 'unit', 'lesson', 'activity', 'exam'], true)) { continue; } ?><option value="<?= $k; ?>" <?= $E['kind'] === $k ? 'selected' : ''; ?>><?= lc2_e($l); ?></option><?php } ?></select></div>
            <div class="col-12 lcp" data-k="unit"><select name="ref_unit" class="form-select form-select-sm"><option value="">Which unit?</option><?php foreach ($units as $u) { ?><option value="<?= (int) $u['id']; ?>" <?= (int) $E['ref_id'] === (int) $u['id'] ? 'selected' : ''; ?>><?= lc2_e($u['code'] . ' · ' . $u['name']); ?></option><?php } ?></select></div>
            <div class="col-12 lcp" data-k="lesson"><select name="ref_lesson" class="form-select form-select-sm"><option value="">Which lesson?</option><?php foreach ($lessons as $u) { ?><option value="<?= (int) $u['id']; ?>" <?= (int) $E['ref_id'] === (int) $u['id'] ? 'selected' : ''; ?>><?= lc2_e($u['title']); ?></option><?php } ?></select></div>
            <div class="col-12 lcp" data-k="activity"><select name="ref_activity" class="form-select form-select-sm"><option value="">Which activity?</option><?php foreach ($acts as $u) { ?><option value="<?= (int) $u['id']; ?>" <?= (int) $E['ref_id'] === (int) $u['id'] ? 'selected' : ''; ?>><?= lc2_e($u['title']); ?></option><?php } ?></select></div>
            <div class="col-12 lcp" data-k="exam"><select name="ref_exam" class="form-select form-select-sm"><option value="">Which examination?</option><?php foreach ($papers as $u) { ?><option value="<?= (int) $u['id']; ?>" <?= (int) $E['ref_id'] === (int) $u['id'] ? 'selected' : ''; ?>><?= lc2_e($u['title']); ?></option><?php } ?></select></div>
            <div class="col-12 lcp" data-k="subject"><select name="ref_subject" class="form-select form-select-sm"><option value="">Which category?</option><?php foreach ($cats as $k => $x) { ?><option value="<?= $k; ?>" <?= (int) $E['ref_id'] === $k ? 'selected' : ''; ?>><?= str_repeat('— ', (int) $x['depth']) . lc2_e($x['name']); ?></option><?php } ?></select></div>
            <div class="col-12"><input name="name" class="form-control form-control-sm" maxlength="200" value="<?= lc2_e($E['name']); ?>" placeholder="Name shown to learners (e.g. Full course — Excel for Business)"></div>
            <div class="col-6"><label class="form-label mb-0">Price (RWF, 0 = free)</label><input type="number" min="0" step="100" name="price" class="form-control form-control-sm" value="<?= lc2_e($E['price']); ?>" required></div>
            <div class="col-6"><label class="form-label mb-0">Access days (empty = no end)</label><input type="number" min="1" name="access_days" class="form-control form-control-sm" value="<?= lc2_e($E['access_days']); ?>"></div>
            <div class="col-12"><label class="me-2"><input type="checkbox" name="certificate" value="1" <?= (int) $E['certificate'] ? 'checked' : ''; ?>> certificate included</label><label class="me-2"><input type="checkbox" name="tutor_support" value="1" <?= (int) $E['tutor_support'] ? 'checked' : ''; ?>> tutor support</label></div>
            <div class="col-12"><input name="refund_terms" class="form-control form-control-sm" maxlength="400" value="<?= lc2_e($E['refund_terms']); ?>" placeholder="Refund conditions (e.g. refund within 7 days if no lesson opened)"></div>
            <div class="col-12"><input name="renewal_terms" class="form-control form-control-sm" maxlength="400" value="<?= lc2_e($E['renewal_terms']); ?>" placeholder="Renewal conditions"></div>
            <div class="col-12"><input name="restrictions" class="form-control form-control-sm" maxlength="400" value="<?= lc2_e($E['restrictions']); ?>" placeholder="Access restrictions (e.g. one learner, not transferable)"></div>
        </div>
        <button class="btn btn-primary btn-sm mt-2">Save offer</button><?php if ($E['id']) { ?> <a href="?course=<?= $cid; ?>" class="btn btn-outline-secondary btn-sm mt-2">New offer instead</a><?php } ?></div></form>
    <?php if (lcs_can($conn, 'settings')) { $ou = lc3_online_user($conn); $staffU = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names FROM users WHERE is_active = 1 ORDER BY names'), MYSQLI_ASSOC); ?><form method="post" class="card border-0 shadow-sm mb-3"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="online_user"><input type="hidden" name="course" value="<?= $cid; ?>">
        <h6 class="mb-1">Account that records online orders</h6><div class="text-muted mb-1">Invoices created by learners in the portal are recorded under this staff account (shown as "recorded by" in Sales and in the income).</div>
        <div class="d-flex gap-1"><select name="user_id" class="form-select form-select-sm"><?php foreach ($staffU as $u) { ?><option value="<?= (int) $u['id']; ?>" <?= (int) $u['id'] === (int) $ou ? 'selected' : ''; ?>><?= lc2_e($u['names']); ?></option><?php } ?></select><button class="btn btn-outline-primary btn-sm">Save</button></div></div></form><?php } ?>
    <?php if (lcs_can($conn, 'finance') && $products) { ?><form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="grant"><input type="hidden" name="course" value="<?= $cid; ?>">
        <h6 class="mb-1">Grant access without an invoice</h6><div class="text-muted mb-1">Scholarships, partners, corrections. Recorded with your name and the reason.</div>
        <div class="row g-1"><div class="col-5"><input type="number" name="customer_id" class="form-control form-control-sm" placeholder="Customer no. (RMC…)" required></div><div class="col-7"><select name="product_id" class="form-select form-select-sm"><?php foreach ($products as $p) { if (!$p['is_active']) { continue; } ?><option value="<?= (int) $p['id']; ?>"><?= lc2_e($p['name']); ?></option><?php } ?></select></div>
            <div class="col-9"><input name="reason" class="form-control form-control-sm" placeholder="Reason" required></div><div class="col-3"><button class="btn btn-outline-primary btn-sm w-100">Grant</button></div></div></div></form><?php } ?>
</div>
</div>
<script>(function () { var k = document.getElementById('lcpKind'); if (!k) { return; } function s() { document.querySelectorAll('.lcp').forEach(function (d) { var on = d.getAttribute('data-k') === k.value; d.style.display = on ? '' : 'none'; }); } k.addEventListener('change', s); s(); })();</script>
<?php include __DIR__ . '/../../includes/footer.php'; ?>