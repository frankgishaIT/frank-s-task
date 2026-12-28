<?php
/**
 * NEW FILE: modules/learning/institutions.php — INSTITUTIONS (spec 24 §10.1 H and §15, batch 64).
 * Schools, universities, companies …: their billing customer, contracts (offer × seats, period, RM invoice or
 * authorised with a reference), groups / classes with a teacher, members (adults with their own portal account, or
 * children added under their parent / guardian), seats, and results. learning.institutions; starting, ending or
 * cancelling a contract needs learning.finance.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/lc_people.php';
lcs_require($conn, 'institutions');
lc4_ensure($conn);
$ME = (int) current_user_id();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$I = $id ? lc4_institution($conn, $id) : null;
$self = 'institutions.php' . ($I ? '?id=' . $id : '');
$t = function (string $k, int $n) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n); };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!lcs_csrf_ok()) { lcs_go($self, 'error', 'The form expired.'); }
    $do = (string) ($_POST['do'] ?? ''); $now = lc2_now();
    try {
        if ($do === 'save_inst') {
            $name = $t('name', 200); $kind = isset(LC4_INST_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'school'; $cust = (int) ($_POST['customer_id'] ?? 0);
            if (mb_strlen($name) < 3) { throw new RuntimeException('Give the institution\'s name.'); }
            if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM customers WHERE id = $cust"))) { throw new RuntimeException('Give the customer number (RMC…) that receives the invoices. Create the customer in RM Customers first.'); }
            $cn = $t('contact_name', 150); $ph = $t('phone', 30); $em = $t('email', 160); $sh = !empty($_POST['share_results']) ? 1 : 0; $st = ($_POST['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active'; $nt = $t('notes', 600);
            if ($I) { $s = mysqli_prepare($conn, 'UPDATE lc_institutions SET name = ?, kind = ?, customer_id = ?, contact_name = ?, phone = ?, email = ?, share_results = ?, status = ?, notes = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'ssisssissi', $name, $kind, $cust, $cn, $ph, $em, $sh, $st, $nt, $id); mysqli_stmt_execute($s); }
            else { $s = mysqli_prepare($conn, 'INSERT INTO lc_institutions (name, kind, customer_id, contact_name, phone, email, share_results, status, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'ssisssissis', $name, $kind, $cust, $cn, $ph, $em, $sh, $st, $nt, $ME, $now); mysqli_stmt_execute($s); $id = (int) mysqli_insert_id($conn); }
            lc_audit($conn, $I ? 'institution_changed' : 'institution_created', 'lc_institution', $id, ['share_results' => $sh], $cust);
            lcs_go('institutions.php?id=' . $id, 'success', 'Saved.');
        }
        if (!$I) { throw new RuntimeException('Open an institution first.'); }
        if ($do === 'add_group') {
            $gn = $t('gname', 120); if (mb_strlen($gn) < 1) { throw new RuntimeException('Name the group / class.'); }
            $tn = $t('teacher_name', 150); $tu = (int) ($_POST['teacher_user_id'] ?? 0) ?: null;
            $s = mysqli_prepare($conn, 'INSERT INTO lc_inst_groups (institution_id, name, teacher_name, teacher_user_id, created_at) VALUES (?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'issis', $id, $gn, $tn, $tu, $now); mysqli_stmt_execute($s);
            lcs_go($self . '#groups', 'success', 'Group added.');
        }
        if ($do === 'add_member') {
            $cust = (int) ($_POST['customer_id'] ?? 0); $gid = (int) ($_POST['group_id'] ?? 0) ?: null; $ref = $t('member_ref', 60) ?: null; $lid = 0;
            if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM customers WHERE id = $cust"))) { throw new RuntimeException('Customer not found (use the RMC number of the learner, or of the parent for a child).'); }
            if ($gid && !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_inst_groups WHERE id = $gid AND institution_id = $id"))) { $gid = null; }
            if (($_POST['who'] ?? 'adult') === 'child') {
                $fn = $t('first_name', 80); $bd = (string) ($_POST['birth_date'] ?? '');
                $s = mysqli_prepare($conn, "SELECT id FROM lc_learners WHERE guardian_customer_id = ? AND first_name = ? AND birth_date = ? AND status <> 'removed' LIMIT 1"); mysqli_stmt_bind_param($s, 'iss', $cust, $fn, $bd); mysqli_stmt_execute($s);
                $lid = (int) (mysqli_fetch_row(mysqli_stmt_get_result($s))[0] ?? 0);
                if (!$lid) {
                    $lid = lc4_child_save($conn, $cust, ['first_name' => $fn, 'last_name' => $t('last_name', 80), 'birth_date' => $bd, 'relationship' => 'parent', 'school' => $I['kind'] === 'school' ? $I['name'] : null]);
                    lc3_notify($conn, $cust, 'A child profile was added to your account', $I['name'] . ' added ' . $fn . ' as a learner in your account. You can follow ' . $fn . '\'s learning in RM Learning Centre → My children.', 'learn_family.php');
                }
            }
            if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_inst_members WHERE institution_id = $id AND customer_id = $cust AND learner_id = $lid AND status = 'active'"))) { throw new RuntimeException('This learner is already a member.'); }
            $s = mysqli_prepare($conn, "INSERT INTO lc_inst_members (institution_id, customer_id, learner_id, group_id, member_ref, status, added_by, added_at) VALUES (?, ?, ?, ?, ?, 'active', ?, ?)"); mysqli_stmt_bind_param($s, 'iiiisis', $id, $cust, $lid, $gid, $ref, $ME, $now); mysqli_stmt_execute($s);
            lc_audit($conn, 'inst_member_added', 'lc_institution', $id, ['learner' => $lid], $cust);
            lcs_go($self . '#members', 'success', 'Member added.');
        }
        if ($do === 'member_group') { $mid = (int) $_POST['member_id']; $gid = (int) ($_POST['group_id'] ?? 0); $gid = $gid && mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_inst_groups WHERE id = $gid AND institution_id = $id")) ? $gid : 'NULL'; mysqli_query($conn, "UPDATE lc_inst_members SET group_id = $gid WHERE id = $mid AND institution_id = $id"); lcs_go($self . '#members', 'success', 'Changed.'); }
        if ($do === 'member_remove') {
            $mid = (int) $_POST['member_id']; $m = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_inst_members WHERE id = $mid AND institution_id = $id"));
            if (!$m) { throw new RuntimeException('Not found.'); }
            foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT e.id FROM lc_entitlements e JOIN lc_inst_contracts k ON k.id = e.contract_id WHERE k.institution_id = ' . $id . ' AND e.customer_id = ' . (int) $m['customer_id'] . ' AND e.learner_id = ' . (int) $m['learner_id'] . " AND e.status IN ('pending', 'active', 'suspended')")) as $r) { lc4_unassign($conn, (int) $r[0], $ME, 'left the institution'); }
            mysqli_query($conn, "UPDATE lc_inst_members SET status = 'left' WHERE id = $mid"); lcs_go($self . '#members', 'success', 'Member removed; their seats are free.');
        }
        if ($do === 'add_contract') {
            $pid = (int) ($_POST['product_id'] ?? 0); $seats = (int) ($_POST['seats'] ?? 0); $up = max(0, round((float) ($_POST['unit_price'] ?? 0), 2)); $from = (string) ($_POST['starts_on'] ?? ''); $to = (string) ($_POST['ends_on'] ?? '');
            $bill = ($_POST['billing'] ?? '') === 'authorized' ? 'authorized' : 'invoice'; $ar = $t('auth_ref', 150) ?: null; $nt = $t('note', 400) ?: null;
            if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_products WHERE id = $pid AND is_active = 1"))) { throw new RuntimeException('Choose the offer.'); }
            if ($seats < 1 || $seats > 5000) { throw new RuntimeException('Give the number of seats (1–5000).'); }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) { throw new RuntimeException('Give the period (start and end, end after start).'); }
            $total = round($up * $seats, 2);
            $s = mysqli_prepare($conn, "INSERT INTO lc_inst_contracts (institution_id, product_id, seats, unit_price, total, starts_on, ends_on, billing, auth_ref, status, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?, ?)");
            mysqli_stmt_bind_param($s, 'iiiddsssssis', $id, $pid, $seats, $up, $total, $from, $to, $bill, $ar, $nt, $ME, $now); mysqli_stmt_execute($s);
            lcs_go($self . '#contracts', 'success', 'Contract drafted. Check it, then start it.');
        }
        if ($do === 'issue') { if (!lcs_can($conn, 'finance')) { throw new RuntimeException('Only Learning Centre finance can start a contract.'); } lc4_contract_issue($conn, (int) $_POST['contract_id'], $ME); lcs_go($self . '#contracts', 'success', 'Contract started. Assign the seats.'); }
        if ($do === 'close') {
            if (!lcs_can($conn, 'finance')) { throw new RuntimeException('Only Learning Centre finance can end a contract.'); }
            $why = $t('reason', 200); if (mb_strlen($why) < 5) { throw new RuntimeException('Give the reason.'); }
            $kid = (int) $_POST['contract_id']; if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_inst_contracts WHERE id = $kid AND institution_id = $id AND status IN ('draft', 'active')"))) { throw new RuntimeException('Not found.'); }
            lc4_contract_close($conn, $kid, ($_POST['to'] ?? '') === 'ended' ? 'ended' : 'cancelled', $ME, $why);
            lcs_go($self . '#contracts', 'success', 'Done. Seats closed. If an invoice was issued, cancel or adjust it in Sales.');
        }
        if ($do === 'assign') {
            $kid = (int) $_POST['contract_id']; if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_inst_contracts WHERE id = $kid AND institution_id = $id"))) { throw new RuntimeException('Not found.'); }
            $n = 0; $err = '';
            foreach (array_map('intval', (array) ($_POST['members'] ?? [])) as $mid) { try { lc4_assign($conn, $kid, $mid, $ME); $n++; } catch (RuntimeException $e) { $err = $e->getMessage(); } }
            lcs_go($self . '#contracts', $n ? 'success' : 'error', $n ? $n . ' seat(s) assigned.' . ($err ? ' Not all: ' . $err : '') : ($err ?: 'Choose the members.'));
        }
        if ($do === 'unassign') { $eid = (int) $_POST['entitlement_id']; if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_entitlements e JOIN lc_inst_contracts k ON k.id = e.contract_id WHERE e.id = $eid AND k.institution_id = $id"))) { throw new RuntimeException('Not found.'); } lc4_unassign($conn, $eid, $ME, $t('reason', 150) ?: 'freed by staff'); lcs_go($self . '#contracts', 'success', 'Seat freed.'); }
    } catch (RuntimeException $e) { lcs_go($self, 'error', $e->getMessage()); }
}
lc3_sync($conn);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
lcs_tabs($conn, 'institutions.php', 'Institutions');
$kindSel = function (string $cur) { $h = ''; foreach (LC4_INST_KINDS as $k => $l) { $h .= '<option value="' . $k . '"' . ($cur === $k ? ' selected' : '') . '>' . lc2_e($l) . '</option>'; } return $h; };
if (!$I) {
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT i.*, c.name cname, (SELECT COUNT(*) FROM lc_inst_members m WHERE m.institution_id = i.id AND m.status = 'active') members,
        (SELECT COUNT(*) FROM lc_inst_contracts k WHERE k.institution_id = i.id AND k.status = 'active') contracts FROM lc_institutions i LEFT JOIN customers c ON c.id = i.customer_id ORDER BY i.status, i.name"), MYSQLI_ASSOC); ?>
<div class="row g-3"><div class="col-xl-8"><div class="card border-0 shadow-sm"><div class="card-body p-0"><table class="table table-sm small mb-0 align-middle"><thead><tr><th class="ps-3">Institution</th><th>Billing customer</th><th class="text-center">Members</th><th class="text-center">Active contracts</th><th>Results shared</th></tr></thead><tbody>
    <?php foreach ($rows as $r) { ?><tr class="<?= $r['status'] === 'active' ? '' : 'text-muted'; ?>"><td class="ps-3"><a href="?id=<?= (int) $r['id']; ?>"><b><?= lc2_e($r['name']); ?></b></a><div class="text-muted"><?= lc2_e(LC4_INST_KINDS[$r['kind']] ?? ''); ?></div></td><td><?= lc2_e($r['cname']); ?> <span class="text-muted">RMC<?= str_pad((string) $r['customer_id'], 6, '0', STR_PAD_LEFT); ?></span></td>
        <td class="text-center"><?= (int) $r['members']; ?></td><td class="text-center"><?= (int) $r['contracts']; ?></td><td><?= (int) $r['share_results'] ? 'Yes' : 'No'; ?></td></tr><?php } ?>
    <?php if (!$rows) { ?><tr><td colspan="5" class="text-center text-muted py-3">No institution yet.</td></tr><?php } ?></tbody></table></div></div></div>
<div class="col-xl-4"><form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="do" value="save_inst"><h6 class="mb-1">New institution</h6>
    <div class="row g-1"><div class="col-12"><input name="name" class="form-control form-control-sm" placeholder="Name" required></div><div class="col-6"><select name="kind" class="form-select form-select-sm"><?= $kindSel('school'); ?></select></div>
    <div class="col-6"><input type="number" name="customer_id" class="form-control form-control-sm" placeholder="Billing customer no." required></div><div class="col-12"><input name="contact_name" class="form-control form-control-sm" placeholder="Contact person"></div>
    <div class="col-6"><input name="phone" class="form-control form-control-sm" placeholder="Phone"></div><div class="col-6"><input type="email" name="email" class="form-control form-control-sm" placeholder="Email"></div>
    <div class="col-12"><label><input type="checkbox" name="share_results" value="1"> the institution may see its learners' progress and marks in its portal</label></div></div>
    <button class="btn btn-primary btn-sm mt-2">Create</button><div class="text-muted mt-1">The billing customer is the RM customer record of the institution: it receives the invoices and sees "Our learners" in its portal.</div></div></form></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; exit; }
$groups = mysqli_fetch_all(mysqli_query($conn, "SELECT g.*, u.names uname, (SELECT COUNT(*) FROM lc_inst_members m WHERE m.group_id = g.id AND m.status = 'active') n FROM lc_inst_groups g LEFT JOIN users u ON u.id = g.teacher_user_id WHERE g.institution_id = $id ORDER BY g.name"), MYSQLI_ASSOC);
$members = lc4_members($conn, $id);
$contracts = mysqli_fetch_all(mysqli_query($conn, "SELECT k.*, p.name pname, s.status s_status, s.amount_paid, s.total_amount FROM lc_inst_contracts k JOIN lc_products p ON p.id = k.product_id LEFT JOIN sales s ON s.id = k.sale_id WHERE k.institution_id = $id ORDER BY FIELD(k.status, 'draft', 'active', 'ended', 'cancelled'), k.id DESC"), MYSQLI_ASSOC);
$products = mysqli_fetch_all(mysqli_query($conn, 'SELECT p.id, p.name, p.price, c.title FROM lc_products p LEFT JOIN lc_courses c ON c.id = p.course_id WHERE p.is_active = 1 ORDER BY c.title, p.price'), MYSQLI_ASSOC);
$staff = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, names FROM users WHERE is_active = 1 ORDER BY names'), MYSQLI_ASSOC);
$g = (int) ($_GET['group'] ?? 0); $res = lc4_results($conn, $id, $g ?: null);
$entSt = ['active' => 'bg-success', 'pending' => 'bg-primary', 'suspended' => 'bg-secondary'];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h5 class="mb-0"><?= lc2_e($I['name']); ?> <span class="text-muted small"><?= lc2_e(LC4_INST_KINDS[$I['kind']] ?? ''); ?> · billed to <?= lc2_e($I['cname']); ?> RMC<?= str_pad((string) $I['customer_id'], 6, '0', STR_PAD_LEFT); ?></span></h5><a href="institutions.php" class="btn btn-outline-secondary btn-sm">All institutions</a></div>
<div class="row g-3">
<div class="col-xl-8">
    <div class="card border-0 shadow-sm mb-3" id="contracts"><div class="card-body small"><h6 class="mb-1">Contracts</h6>
    <?php foreach ($contracts as $k) { $kid = (int) $k['id']; $used = lc4_seats_used($conn, $kid); $seatRows = mysqli_fetch_all(mysqli_query($conn, "SELECT e.id, e.status, e.customer_id, e.learner_id FROM lc_entitlements e WHERE e.contract_id = $kid AND e.status IN ('pending', 'active', 'suspended')"), MYSQLI_ASSOC);
        $seated = []; foreach ($seatRows as $sr) { $seated[$sr['customer_id'] . ':' . $sr['learner_id']] = $sr; } ?>
        <div class="border rounded p-2 mb-2"><div class="d-flex flex-wrap justify-content-between gap-2"><div><b><?= lc2_e($k['pname']); ?></b> · <?= (int) $k['seats']; ?> seats × <?= lc3_money($k['unit_price']); ?> = <b><?= lc3_money($k['total']); ?></b>
            <div class="text-muted"><?= date('d M Y', strtotime($k['starts_on'])); ?> – <?= date('d M Y', strtotime($k['ends_on'])); ?> · <?= $k['billing'] === 'authorized' ? 'Authorised: ' . lc2_e($k['auth_ref']) : ($k['sale_id'] ? '<a href="../sales/invoice.php?id=' . (int) $k['sale_id'] . '" target="_blank">Invoice RM' . str_pad((string) $k['sale_id'], 6, '0', STR_PAD_LEFT) . '</a> (' . lc2_e($k['s_status']) . ', paid ' . lc3_money($k['amount_paid']) . ')' : 'RM invoice when started'); ?></div></div>
            <div class="text-end"><span class="badge bg-light text-dark border"><?= lc2_e(ucfirst($k['status'])); ?></span><div class="text-muted"><?= $used; ?> / <?= (int) $k['seats']; ?> seats used</div></div></div>
            <?php if ($k['status'] === 'draft' && lcs_can($conn, 'finance')) { ?><form method="post" class="d-inline"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="contract_id" value="<?= $kid; ?>"><button name="do" value="issue" class="btn btn-primary btn-sm py-0 mt-1"><?= $k['billing'] === 'authorized' ? 'Start (authorised)' : 'Start and issue the invoice'; ?></button></form><?php } ?>
            <?php if ($k['status'] === 'active') { ?>
            <form method="post" class="mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="assign"><input type="hidden" name="contract_id" value="<?= $kid; ?>">
                <div class="d-flex flex-wrap gap-2" style="max-height:140px;overflow:auto"><?php foreach ($members as $m) { $key = $m['customer_id'] . ':' . $m['learner_id']; if (isset($seated[$key])) { continue; } ?><label><input type="checkbox" name="members[]" value="<?= (int) $m['id']; ?>"> <?= lc2_e($m['display']); ?></label><?php } ?></div>
                <button class="btn btn-outline-primary btn-sm py-0 mt-1">Give a seat to the ticked members</button></form>
            <?php if ($seatRows) { ?><div class="mt-1"><?php foreach ($members as $m) { $key = $m['customer_id'] . ':' . $m['learner_id']; if (!isset($seated[$key])) { continue; } $sr = $seated[$key]; ?>
                <form method="post" class="d-inline-flex align-items-center gap-1 me-2"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="unassign"><input type="hidden" name="entitlement_id" value="<?= (int) $sr['id']; ?>"><span class="badge <?= $entSt[$sr['status']] ?? 'bg-secondary'; ?>"><?= lc2_e($m['display']); ?> · <?= lc2_e($sr['status']); ?></span><button class="btn btn-link btn-sm p-0 text-danger" title="Free the seat">×</button></form><?php } ?></div><?php } ?>
            <?php } ?>
            <?php if (in_array($k['status'], ['draft', 'active'], true) && lcs_can($conn, 'finance')) { ?><details class="mt-1"><summary class="text-muted">End or cancel</summary><form method="post" class="d-flex gap-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="close"><input type="hidden" name="contract_id" value="<?= $kid; ?>">
                <select name="to" class="form-select form-select-sm" style="width:auto"><option value="ended">End</option><option value="cancelled">Cancel</option></select><input name="reason" class="form-control form-control-sm" placeholder="Reason" required><button class="btn btn-outline-danger btn-sm" onclick="return confirm('All seats of this contract close. Continue?')">Confirm</button></form></details><?php } ?>
        </div>
    <?php } ?>
    <?php if (!$contracts) { ?><div class="text-muted">No contract yet.</div><?php } ?>
    <details class="mt-1"><summary class="fw-bold">New contract</summary><form method="post" class="row g-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="add_contract">
        <div class="col-md-6"><select name="product_id" class="form-select form-select-sm" required><option value="">Offer</option><?php foreach ($products as $p) { ?><option value="<?= (int) $p['id']; ?>"><?= lc2_e(($p['title'] ? $p['title'] . ' · ' : '') . $p['name'] . ' (' . lc3_money($p['price']) . ')'); ?></option><?php } ?></select></div>
        <div class="col-md-2"><input type="number" name="seats" min="1" class="form-control form-control-sm" placeholder="Seats" required></div><div class="col-md-4"><input type="number" name="unit_price" min="0" step="100" class="form-control form-control-sm" placeholder="Price per learner (RWF)" required></div>
        <div class="col-md-3"><label class="form-label mb-0">From</label><input type="date" name="starts_on" class="form-control form-control-sm" value="<?= date('Y-m-d'); ?>" required></div><div class="col-md-3"><label class="form-label mb-0">To</label><input type="date" name="ends_on" class="form-control form-control-sm" required></div>
        <div class="col-md-3"><label class="form-label mb-0">Billing</label><select name="billing" class="form-select form-select-sm"><option value="invoice">RM invoice</option><option value="authorized">Authorised (no invoice)</option></select></div><div class="col-md-3"><label class="form-label mb-0">Reference</label><input name="auth_ref" class="form-control form-control-sm" placeholder="Agreement / PO"></div>
        <div class="col-12"><input name="note" class="form-control form-control-sm" placeholder="Note"></div><div class="col-12"><button class="btn btn-primary btn-sm">Save draft</button> <span class="text-muted">Access opens when the invoice is fully paid (or at once when authorised) and ends on the last day.</span></div></form></details>
    </div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body small"><div class="d-flex flex-wrap align-items-center gap-1 mb-1"><h6 class="mb-0 me-2">Results</h6><a href="?id=<?= $id; ?>" class="btn btn-sm py-0 <?= $g ? 'btn-outline-primary' : 'btn-primary'; ?>">All</a><?php foreach ($groups as $x) { ?><a href="?id=<?= $id; ?>&group=<?= (int) $x['id']; ?>" class="btn btn-sm py-0 <?= $g === (int) $x['id'] ? 'btn-primary' : 'btn-outline-primary'; ?>"><?= lc2_e($x['name']); ?></a><?php } ?></div>
        <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Learner</th><th>Course</th><th class="text-center">Progress</th><th class="text-end">Time</th><th class="text-end">Marks</th></tr></thead><tbody>
        <?php foreach ($res as $r) { foreach ($r['courses'] ?: [null] as $i => $c) { ?><tr><td><?= $i ? '' : lc2_e($r['member']['display']) . ($r['member']['is_child'] ? ' <span class="text-muted">(child of ' . lc2_e($r['member']['cname']) . ')</span>' : ''); ?></td>
            <?php if ($c) { ?><td><?= lc2_e($c['title']); ?></td><td class="text-center"><?= $c['pct']; ?>% (<?= $c['done']; ?>/<?= $c['lessons']; ?>)</td><td class="text-end"><?= $c['minutes']; ?> min</td><td class="text-end"><?= $c['score_pct'] !== null ? $c['score_pct'] . '%' : '—'; ?></td><?php } else { ?><td colspan="4" class="text-muted">—</td><?php } ?></tr><?php } } ?>
        <?php if (!$res) { ?><tr><td colspan="5" class="text-muted">No member yet.</td></tr><?php } ?></tbody></table></div></div></div>
</div>
<div class="col-xl-4">
    <div class="card border-0 shadow-sm mb-3" id="members"><div class="card-body small"><h6 class="mb-1">Members (<?= count($members); ?>)</h6>
        <div style="max-height:320px;overflow:auto"><?php foreach ($members as $m) { ?><div class="d-flex justify-content-between align-items-center border-bottom py-1 gap-1"><span><?= lc2_e($m['display']); ?><?= $m['is_child'] ? ' <span class="text-muted">(' . lc4_age($m['birth_date']) . ' y, parent ' . lc2_e($m['cname']) . ')</span>' : ''; ?><?= $m['member_ref'] ? ' <span class="text-muted">' . lc2_e($m['member_ref']) . '</span>' : ''; ?></span>
            <form method="post" class="d-flex gap-1"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="member_id" value="<?= (int) $m['id']; ?>"><select name="group_id" class="form-select form-select-sm py-0" style="width:110px" onchange="this.form.do.value='member_group';this.form.submit()" aria-label="Group"><option value="">No group</option><?php foreach ($groups as $x) { ?><option value="<?= (int) $x['id']; ?>" <?= (int) $m['group_id'] === (int) $x['id'] ? 'selected' : ''; ?>><?= lc2_e($x['name']); ?></option><?php } ?></select>
                <input type="hidden" name="do" value="member_remove"><button class="btn btn-link btn-sm p-0 text-danger" onclick="return confirm('Remove this member? Their seats close.')" title="Remove">×</button></form></div><?php } ?></div>
        <form method="post" class="mt-2"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="add_member">
            <div class="mb-1"><label class="me-2"><input type="radio" name="who" value="adult" checked onchange="document.getElementById('lcChild').style.display='none'"> adult learner</label><label><input type="radio" name="who" value="child" onchange="document.getElementById('lcChild').style.display=''"> child (under 18)</label><div class="text-muted">For a child, give the parent's customer no.</div></div>
            <div class="row g-1"><div class="col-6"><input type="number" name="customer_id" class="form-control form-control-sm" placeholder="Customer no." title="For a child: the parent's customer no." required></div><div class="col-6"><input name="member_ref" class="form-control form-control-sm" placeholder="Student / staff no."></div>
            <div class="col-12" id="lcChild" style="display:none"><div class="row g-1"><div class="col-6"><input name="first_name" class="form-control form-control-sm" placeholder="Child's first name"></div><div class="col-6"><input name="last_name" class="form-control form-control-sm" placeholder="Last name"></div><div class="col-12"><input type="date" name="birth_date" class="form-control form-control-sm" aria-label="Date of birth"></div><div class="col-12 text-muted">The child is added to the parent's account (the parent is told and can follow the learning).</div></div></div>
            <div class="col-12"><select name="group_id" class="form-select form-select-sm"><option value="">Group (optional)</option><?php foreach ($groups as $x) { ?><option value="<?= (int) $x['id']; ?>"><?= lc2_e($x['name']); ?></option><?php } ?></select></div></div>
            <button class="btn btn-outline-primary btn-sm mt-1">Add member</button></form></div></div>
    <div class="card border-0 shadow-sm mb-3" id="groups"><div class="card-body small"><h6 class="mb-1">Groups / classes</h6>
        <?php foreach ($groups as $x) { ?><div class="border-bottom py-1"><b><?= lc2_e($x['name']); ?></b> · <?= (int) $x['n']; ?> members<?= $x['teacher_name'] || $x['uname'] ? ' · teacher ' . lc2_e($x['uname'] ?: $x['teacher_name']) : ''; ?></div><?php } ?>
        <form method="post" class="row g-1 mt-1"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="add_group"><div class="col-12"><input name="gname" class="form-control form-control-sm" placeholder="Group name (e.g. P5 A)" required></div>
            <div class="col-6"><select name="teacher_user_id" class="form-select form-select-sm"><option value="">Teacher (staff)</option><?php foreach ($staff as $u) { ?><option value="<?= (int) $u['id']; ?>"><?= lc2_e($u['names']); ?></option><?php } ?></select></div><div class="col-6"><input name="teacher_name" class="form-control form-control-sm" placeholder="or teacher's name"></div>
            <div class="col-12"><button class="btn btn-outline-primary btn-sm">Add group</button></div></form></div></div>
    <form method="post" class="card border-0 shadow-sm"><div class="card-body small"><?= lcs_csrf_field(); ?><input type="hidden" name="id" value="<?= $id; ?>"><input type="hidden" name="do" value="save_inst"><h6 class="mb-1">Details</h6>
        <div class="row g-1"><div class="col-12"><input name="name" class="form-control form-control-sm" value="<?= lc2_e($I['name']); ?>" required></div><div class="col-6"><select name="kind" class="form-select form-select-sm"><?= $kindSel($I['kind']); ?></select></div><div class="col-6"><input type="number" name="customer_id" class="form-control form-control-sm" value="<?= (int) $I['customer_id']; ?>" required></div>
        <div class="col-12"><input name="contact_name" class="form-control form-control-sm" value="<?= lc2_e($I['contact_name']); ?>" placeholder="Contact person"></div><div class="col-6"><input name="phone" class="form-control form-control-sm" value="<?= lc2_e($I['phone']); ?>" placeholder="Phone"></div><div class="col-6"><input type="email" name="email" class="form-control form-control-sm" value="<?= lc2_e($I['email']); ?>" placeholder="Email"></div>
        <div class="col-12"><label><input type="checkbox" name="share_results" value="1" <?= (int) $I['share_results'] ? 'checked' : ''; ?>> share learners' progress and marks with the institution's portal</label></div>
        <div class="col-6"><select name="status" class="form-select form-select-sm"><option value="active">Active</option><option value="inactive" <?= $I['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option></select></div><div class="col-12"><textarea name="notes" class="form-control form-control-sm" rows="2" placeholder="Notes"><?= lc2_e($I['notes']); ?></textarea></div></div>
        <button class="btn btn-primary btn-sm mt-1">Save</button></div></form>
</div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>