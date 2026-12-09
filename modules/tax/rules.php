<?php
/**
 * NEW FILE: modules/tax/rules.php — TAX RULES & RATES (Task 1.2).
 * Rates live here, not in the code. A rule: tax and component, country and jurisdiction, who bears it, method (percentage,
 * VAT-inclusive, bands, fixed amount), rate or bands, taxable base, effective from / to, registration requirement,
 * transaction types, legal reference and a supporting document, approval status.
 *   Draft → Pending Approval → Approved (or Rejected). An approved rule is never edited: "New version" copies it with a
 *   new start date; when the new version is approved, the previous one ends the day before. Past periods keep the rule
 *   that was in force on their dates. Nobody approves a rule they drafted (the owner excepted). Everything is logged.
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/owner_helpers.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
tx_require($conn, 'view');
$canM = txc($conn, 'manage'); $canA = txc($conn, 'approve');
$u = tx_uid();
$back = function ($id = 0) { return 'rules.php' . ($id ? '?id=' . $id : ''); };

function tx_parse_tiers(string $txt): ?string
{
    $out = [];
    foreach (preg_split('/\r?\n/', trim($txt)) as $line) {
        if (trim($line) === '') { continue; }
        if (!preg_match('/^\s*([\d,]+)\s*[-–]\s*([\d,]*|\+)\s*:\s*([\d.]+)\s*%?\s*$/', $line, $m)) { return null; }
        $out[] = [(float) str_replace(',', '', $m[1]), ($m[2] === '' || $m[2] === '+') ? null : (float) str_replace(',', '', $m[2]), (float) $m[3]];
    }
    return $out ? json_encode($out) : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!tx_csrf_ok()) { tx_go('rules.php', 'error', 'The page had expired.'); }
    $act = (string) ($_POST['act'] ?? ''); $id = (int) ($_POST['id'] ?? 0); $now = tax_now();
    $rule = $id ? tax_one($conn, 'SELECT * FROM tax_rules WHERE id = ?', 'i', [$id]) : null;
    if ($act === 'save') {
        if (!$canM) { tx_go($back($id), 'error', 'Only people allowed to manage taxes can prepare rules.'); }
        if ($rule && !in_array($rule['status'], ['Draft', 'Rejected'], true)) { tx_go($back($id), 'error', 'An approved or submitted rule cannot be edited. Create a new version.'); }
        $g = fn ($k, $n = 255) => mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $n);
        $taxId = (int) $g('tax_type_id'); $tax = tax_type($conn, $taxId);
        $method = isset(TAX_METHODS[$g('method')]) ? $g('method') : 'percent'; $base = isset(TAX_BASES[$g('base')]) ? $g('base') : 'manual'; $payer = isset(TAX_PAYERS[$g('payer')]) ? $g('payer') : 'company';
        $from = $g('effective_from', 10); $to = $g('effective_to', 10) ?: null;
        $rate = $g('rate', 20) !== '' ? (float) $g('rate', 20) : null; $amount = $g('amount', 20) !== '' ? (float) str_replace(',', '', $g('amount', 20)) : null;
        $tiers = $method === 'tiered' ? tx_parse_tiers((string) ($_POST['tiers'] ?? '')) : null;
        $errors = [];
        if (!$tax) { $errors[] = 'Choose the tax.'; }
        if ($g('name') === '') { $errors[] = 'Give the rule a name.'; }
        if (!DateTime::createFromFormat('Y-m-d', $from)) { $errors[] = 'Give the date the rule takes effect.'; }
        if ($to !== null && (!DateTime::createFromFormat('Y-m-d', $to) || $to < $from)) { $errors[] = 'The end date must be after the start date.'; }
        if (in_array($method, ['percent', 'inclusive'], true) && ($rate === null || $rate < 0 || $rate > 100)) { $errors[] = 'Give a rate between 0 and 100%.'; }
        if ($method === 'fixed' && ($amount === null || $amount < 0)) { $errors[] = 'Give the fixed amount.'; }
        if ($method === 'tiered' && !$tiers) { $errors[] = 'Give the bands, one per line, like 0-60000: 0 / 60000-100000: 10 / 200000-: 30.'; }
        if (mb_strlen($g('legal_reference')) < 5) { $errors[] = 'Give the legal reference (law, article, RRA notice).'; }
        if ($errors) { tx_go('rules.php?' . ($id ? 'id=' . $id : 'new=1'), 'error', implode(' ', $errors)); }
        $doc = $rule['document'] ?? null;
        try { $d = evidence_save($conn, $_FILES['document'] ?? null, $u); if ($d) { $doc = $d; } } catch (RuntimeException $e) { tx_go($back($id), 'error', 'Document: ' . $e->getMessage()); }
        $tx = implode(',', array_values(array_intersect(array_keys(TAX_TX_TYPES), (array) ($_POST['tx_types'] ?? []))));
        $comp = preg_replace('/[^a-z0-9_]/', '', strtolower($g('component', 60))) ?: 'main';
        $reg = isset($_POST['registration_required']) ? 1 : 0; $name = $g('name', 120); $country = strtoupper($g('country', 2)) ?: 'RW'; $jur = $g('jurisdiction', 80) ?: 'National (RRA)';
        $bn = $g('base_note') ?: null; $legal = $g('legal_reference'); $prev = (int) ($_POST['previous_id'] ?? 0) ?: null;
        if ($rule) {
            $s = mysqli_prepare($conn, "UPDATE tax_rules SET tax_type_id = ?, name = ?, component = ?, country = ?, jurisdiction = ?, payer = ?, method = ?, rate = ?, amount = ?, tiers = ?, base = ?, base_note = ?, effective_from = ?, effective_to = ?, registration_required = ?, tx_types = ?, legal_reference = ?, document = ?, status = 'Draft' WHERE id = ?");
            mysqli_stmt_bind_param($s, 'issssssddsssssisssi', $taxId, $name, $comp, $country, $jur, $payer, $method, $rate, $amount, $tiers, $base, $bn, $from, $to, $reg, $tx, $legal, $doc, $id); mysqli_stmt_execute($s);
            tax_log($conn, 'rule', $id, 'edited', 'Draft edited', $u);
        } else {
            $s = mysqli_prepare($conn, "INSERT INTO tax_rules (tax_type_id, name, component, country, jurisdiction, payer, method, rate, amount, tiers, base, base_note, effective_from, effective_to, registration_required, tx_types, legal_reference, document, status, previous_id, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Draft', ?, ?, ?)");
            mysqli_stmt_bind_param($s, 'issssssddsssssisssiis', $taxId, $name, $comp, $country, $jur, $payer, $method, $rate, $amount, $tiers, $base, $bn, $from, $to, $reg, $tx, $legal, $doc, $prev, $u, $now); mysqli_stmt_execute($s);
            $id = (int) mysqli_insert_id($conn); tax_log($conn, 'rule', $id, 'created', 'Draft created' . ($prev ? ' as a new version of rule #' . $prev : ''), $u);
        }
        tx_go($back($id), 'success', 'Draft saved. Submit it for approval when it is ready.');
    }
    if (!$rule) { tx_go('rules.php', 'error', 'Rule not found.'); }
    if ($act === 'submit') {
        if (!$canM || !in_array($rule['status'], ['Draft', 'Rejected'], true)) { tx_go($back($id), 'error', 'This rule cannot be submitted.'); }
        mysqli_query($conn, "UPDATE tax_rules SET status = 'Pending Approval' WHERE id = $id"); tax_log($conn, 'rule', $id, 'submitted', 'Submitted for approval', $u);
        tx_go($back($id), 'success', 'Submitted for approval.');
    }
    if ($act === 'approve' || $act === 'reject') {
        if (!$canA || $rule['status'] !== 'Pending Approval') { tx_go($back($id), 'error', 'Only an approver can decide a rule waiting for approval.'); }
        if ((int) $rule['created_by'] === (int) $u && !is_owner($conn, $u)) { tx_go($back($id), 'error', 'Somebody else must approve a rule you prepared.'); }
        $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 500);
        if ($act === 'reject') {
            if (mb_strlen($note) < 5) { tx_go($back($id), 'error', 'Say why the rule is rejected.'); }
            $s = mysqli_prepare($conn, "UPDATE tax_rules SET status = 'Rejected', approved_by = ?, approved_at = ?, decision_note = ? WHERE id = ?"); mysqli_stmt_bind_param($s, 'issi', $u, $now, $note, $id); mysqli_stmt_execute($s);
            tax_log($conn, 'rule', $id, 'rejected', $note, $u); tx_go($back($id), 'success', 'Rule rejected.');
        }
        // the previous version ends the day before; any other approved rule of the same component may not overlap
        $prev = $rule['previous_id'] ? (int) $rule['previous_id'] : 0;
        $end = $rule['effective_to'] ?: '9999-12-31';
        $clash = tax_one($conn, "SELECT id, name, effective_from, effective_to FROM tax_rules WHERE tax_type_id = ? AND component = ? AND status = 'Approved' AND id <> ? AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)" . ($prev ? ' AND id <> ' . $prev : ''), 'isiss', [(int) $rule['tax_type_id'], $rule['component'], $id, $end, $rule['effective_from']]);
        if ($clash) { tx_go($back($id), 'error', 'Rule #' . $clash['id'] . ' (' . $clash['name'] . ', from ' . tx_d($clash['effective_from']) . ') is in force over the same dates. Make this one a new version of it, or change the dates.'); }
        mysqli_begin_transaction($conn);
        if ($prev) {
            $p = tax_one($conn, 'SELECT * FROM tax_rules WHERE id = ?', 'i', [$prev]);
            if ($p && $p['status'] === 'Approved' && $p['effective_from'] >= $rule['effective_from']) { mysqli_rollback($conn); tx_go($back($id), 'error', 'The new version must start after the previous one (' . tx_d($p['effective_from']) . ').'); }
            if ($p && $p['status'] === 'Approved' && ($p['effective_to'] === null || $p['effective_to'] >= $rule['effective_from'])) {
                $dayBefore = date('Y-m-d', strtotime($rule['effective_from'] . ' -1 day'));
                mysqli_query($conn, "UPDATE tax_rules SET effective_to = '$dayBefore' WHERE id = $prev");
                tax_log($conn, 'rule', $prev, 'ended', 'Ends on ' . tx_d($dayBefore) . ': replaced by rule #' . $id, $u);
            }
        }
        $s = mysqli_prepare($conn, "UPDATE tax_rules SET status = 'Approved', approved_by = ?, approved_at = ?, decision_note = ? WHERE id = ?"); mysqli_stmt_bind_param($s, 'issi', $u, $now, $note, $id); mysqli_stmt_execute($s);
        tax_log($conn, 'rule', $id, 'approved', $note ?: 'Approved', $u);
        mysqli_commit($conn);
        access_log($conn, $u, null, null, 'tax_rule', 'Approved tax rule #' . $id . ' ' . $rule['name'] . ' (' . tax_rule_rate($rule) . ' from ' . $rule['effective_from'] . ')' . (is_owner($conn, $u) && (int) $rule['created_by'] === (int) $u ? ' — ' . OWNER_NOTE : ''));
        tax_sweep($conn, true);
        tx_go($back($id), 'success', 'Approved. It applies to periods from ' . tx_d($rule['effective_from']) . '; earlier periods keep their rule.');
    }
    if ($act === 'retire') {
        if (!$canA || $rule['status'] !== 'Approved') { tx_go($back($id), 'error', 'Only an approver can retire an approved rule.'); }
        $endOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['end_on'] ?? '')) ? $_POST['end_on'] : date('Y-m-d');
        if ($endOn < $rule['effective_from']) { tx_go($back($id), 'error', 'The end date is before the rule started.'); }
        $s = mysqli_prepare($conn, 'UPDATE tax_rules SET effective_to = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $endOn, $id); mysqli_stmt_execute($s);
        tax_log($conn, 'rule', $id, 'ended', 'Ends on ' . tx_d($endOn) . ': ' . mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 300), $u);
        tax_sweep($conn, true);
        tx_go($back($id), 'success', 'The rule ends on ' . tx_d($endOn) . '.');
    }
    if ($act === 'delete' && $canM && $rule['status'] === 'Draft') { mysqli_query($conn, "DELETE FROM tax_rules WHERE id = $id"); tax_log($conn, 'rule', $id, 'deleted', 'Draft deleted', $u); tx_go('rules.php', 'success', 'Draft deleted.'); }
    tx_go($back($id), 'error', 'Nothing was done.');
}
if (isset($_GET['doc'])) {
    $r = tax_one($conn, 'SELECT document FROM tax_rules WHERE id = ?', 'i', [(int) $_GET['doc']]);
    if (!$r || !$r['document']) { http_response_code(404); exit('No document.'); }
    evidence_output($conn, $r['document'], 'tax-rule-' . (int) $_GET['doc']);
}
$sel = (int) ($_GET['id'] ?? 0);
$rule = $sel ? tax_one($conn, 'SELECT r.*, t.name tax_name, c.names created_name, a.names approved_name FROM tax_rules r JOIN tax_types t ON t.id = r.tax_type_id LEFT JOIN users c ON c.id = r.created_by LEFT JOIN users a ON a.id = r.approved_by WHERE r.id = ?', 'i', [$sel]) : null;
$editing = ($canM && isset($_GET['new'])) || ($canM && $rule && in_array($rule['status'], ['Draft', 'Rejected'], true) && isset($_GET['edit']));
$version = $canM && isset($_GET['version']) ? tax_one($conn, 'SELECT * FROM tax_rules WHERE id = ?', 'i', [(int) $_GET['version']]) : null;
if ($version) { $editing = true; }
$fTax = (int) ($_GET['tax'] ?? 0); $fStatus = in_array($_GET['status'] ?? '', TAX_RULE_STATUSES, true) ? $_GET['status'] : '';
$w = []; $tp = ''; $pp = [];
if ($fTax) { $w[] = 'r.tax_type_id = ?'; $tp .= 'i'; $pp[] = $fTax; }
if ($fStatus) { $w[] = 'r.status = ?'; $tp .= 's'; $pp[] = $fStatus; }
$list = tax_rows($conn, 'SELECT r.*, t.name tax_name FROM tax_rules r JOIN tax_types t ON t.id = r.tax_type_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY t.sort_order, r.component, r.effective_from DESC', $tp, $pp);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
tx_tabs($conn, 'rules.php', 'Rules & rates', $canM ? '<a href="?new=1" class="btn btn-outline-primary btn-sm"><i class="bi bi-plus"></i> New rule</a>' : '');
$today = date('Y-m-d');
?>
<form class="d-flex gap-2 mb-2 small" method="GET">
    <select name="tax" class="form-select form-select-sm" style="max-width:240px" onchange="this.form.submit()"><option value="">All taxes</option><?php foreach (tax_types($conn) as $t) { ?><option value="<?= (int) $t['id']; ?>" <?= $fTax === (int) $t['id'] ? 'selected' : ''; ?>><?= tax_e($t['name']); ?></option><?php } ?></select>
    <select name="status" class="form-select form-select-sm" style="max-width:180px" onchange="this.form.submit()"><option value="">Every status</option><?php foreach (TAX_RULE_STATUSES as $s) { ?><option <?= $fStatus === $s ? 'selected' : ''; ?>><?= $s; ?></option><?php } ?></select>
</form>
<div class="row g-3">
<div class="col-xl-7"><div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table tx-tbl mb-0">
<tr class="table-light"><th class="ps-3">Rule</th><th>Rate</th><th>From</th><th>To</th><th>Status</th></tr>
<?php foreach ($list as $r) { $inForce = $r['status'] === 'Approved' && $r['effective_from'] <= $today && (!$r['effective_to'] || $r['effective_to'] >= $today); ?>
<tr class="<?= $sel === (int) $r['id'] ? 'table-active' : ''; ?>"><td class="ps-3"><a href="?id=<?= (int) $r['id']; ?>&tax=<?= $fTax; ?>&status=<?= urlencode($fStatus); ?>" class="text-decoration-none"><?= tax_e($r['name']); ?></a><div class="tx-note"><?= tax_e($r['tax_name']); ?> · <?= tax_e(TAX_PAYERS[$r['payer']] ?? $r['payer']); ?></div></td>
    <td><?= tax_e(tax_rule_rate($r)); ?></td><td><?= tx_d($r['effective_from']); ?></td><td><?= $r['effective_to'] ? tx_d($r['effective_to']) : '<span class="text-muted">open</span>'; ?></td>
    <td><?= tx_pill($r['status']); ?><?= $inForce ? ' <span class="tx-note">in force</span>' : ''; ?></td></tr>
<?php } if (!$list) { ?><tr><td colspan="5" class="text-muted text-center py-3">No rules.</td></tr><?php } ?>
</table></div></div></div></div>
<div class="col-xl-5">
<?php if ($editing) { $r = $version ? array_merge($version, ['id' => 0, 'effective_from' => date('Y-m-d', strtotime('first day of next month')), 'effective_to' => null, 'previous_id' => $version['id'], 'document' => null]) : ($rule && !isset($_GET['new']) ? $rule : ['id' => 0, 'tax_type_id' => $fTax, 'name' => '', 'component' => 'main', 'country' => 'RW', 'jurisdiction' => 'National (RRA)', 'payer' => 'company', 'method' => 'percent', 'rate' => '', 'amount' => '', 'tiers' => '', 'base' => 'manual', 'base_note' => '', 'effective_from' => '', 'effective_to' => '', 'registration_required' => 0, 'tx_types' => '', 'legal_reference' => '', 'previous_id' => null]);
    $tiersTxt = implode("\n", array_map(function ($t) { return number_format((float) $t[0], 0, '.', '') . '-' . ($t[1] === null ? '' : number_format((float) $t[1], 0, '.', '')) . ': ' . $t[2]; }, json_decode((string) $r['tiers'], true) ?: [])); ?>
<div class="card border-0 shadow-sm"><div class="card-body"><h6><?= $version ? 'New version of: ' . tax_e($version['name']) : ($r['id'] ? 'Edit draft' : 'New rule'); ?></h6>
<form method="POST" enctype="multipart/form-data" class="row g-2 small"><?= tx_csrf_field(); ?><input type="hidden" name="act" value="save"><input type="hidden" name="id" value="<?= (int) $r['id']; ?>"><input type="hidden" name="previous_id" value="<?= (int) ($r['previous_id'] ?? 0); ?>">
    <div class="col-md-6"><label class="form-label mb-0">Tax</label><select name="tax_type_id" class="form-select form-select-sm" required><option value="">Choose…</option><?php foreach (tax_types($conn) as $t) { ?><option value="<?= (int) $t['id']; ?>" <?= (int) $r['tax_type_id'] === (int) $t['id'] ? 'selected' : ''; ?>><?= tax_e($t['name']); ?></option><?php } ?></select></div>
    <div class="col-md-6"><label class="form-label mb-0">Rule name</label><input name="name" maxlength="120" class="form-control form-control-sm" value="<?= tax_e($r['name']); ?>" required></div>
    <div class="col-md-4"><label class="form-label mb-0">Component</label><input name="component" maxlength="60" class="form-control form-control-sm" value="<?= tax_e($r['component']); ?>" title="main, or a part such as pension_ee / pension_er"></div>
    <div class="col-md-4"><label class="form-label mb-0">Country</label><input name="country" maxlength="2" class="form-control form-control-sm" value="<?= tax_e($r['country']); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">Jurisdiction</label><input name="jurisdiction" maxlength="80" class="form-control form-control-sm" value="<?= tax_e($r['jurisdiction']); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Borne by</label><select name="payer" class="form-select form-select-sm"><?php foreach (TAX_PAYERS as $k => $v) { ?><option value="<?= $k; ?>" <?= $r['payer'] === $k ? 'selected' : ''; ?>><?= tax_e($v); ?></option><?php } ?></select></div>
    <div class="col-md-6"><label class="form-label mb-0">Calculation</label><select name="method" class="form-select form-select-sm"><?php foreach (TAX_METHODS as $k => $v) { ?><option value="<?= $k; ?>" <?= $r['method'] === $k ? 'selected' : ''; ?>><?= tax_e($v); ?></option><?php } ?></select></div>
    <div class="col-md-4"><label class="form-label mb-0">Rate (%)</label><input name="rate" class="form-control form-control-sm" value="<?= tax_e($r['rate']); ?>"></div>
    <div class="col-md-4"><label class="form-label mb-0">Fixed amount (RWF)</label><input name="amount" class="form-control form-control-sm" value="<?= tax_e($r['amount']); ?>"></div>
    <div class="col-12"><label class="form-label mb-0">Bands (one per line: from-to: rate)</label><textarea name="tiers" rows="3" class="form-control form-control-sm" placeholder="0-60000: 0&#10;60000-100000: 10&#10;200000-: 30"><?= tax_e($tiersTxt); ?></textarea></div>
    <div class="col-md-6"><label class="form-label mb-0">Taxable base</label><select name="base" class="form-select form-select-sm"><?php foreach (TAX_BASES as $k => $v) { ?><option value="<?= $k; ?>" <?= $r['base'] === $k ? 'selected' : ''; ?>><?= tax_e($v); ?></option><?php } ?></select></div>
    <div class="col-md-6"><label class="form-label mb-0">Base explained</label><input name="base_note" class="form-control form-control-sm" value="<?= tax_e($r['base_note']); ?>"></div>
    <div class="col-md-6"><label class="form-label mb-0">Effective from</label><input type="date" name="effective_from" class="form-control form-control-sm" value="<?= tax_e($r['effective_from']); ?>" required></div>
    <div class="col-md-6"><label class="form-label mb-0">Effective to (optional)</label><input type="date" name="effective_to" class="form-control form-control-sm" value="<?= tax_e($r['effective_to']); ?>"></div>
    <div class="col-12"><label class="form-label mb-0 d-block">Applies to</label><?php $txs = explode(',', (string) $r['tx_types']); foreach (TAX_TX_TYPES as $k => $v) { ?><label class="me-2"><input type="checkbox" name="tx_types[]" value="<?= $k; ?>" <?= in_array($k, $txs, true) ? 'checked' : ''; ?>> <?= tax_e($v); ?></label><?php } ?>
        <label class="ms-2"><input type="checkbox" name="registration_required" <?= (int) $r['registration_required'] ? 'checked' : ''; ?>> registration required to charge it</label></div>
    <div class="col-12"><label class="form-label mb-0">Legal reference</label><input name="legal_reference" maxlength="255" class="form-control form-control-sm" value="<?= tax_e($r['legal_reference']); ?>" required></div>
    <div class="col-12"><label class="form-label mb-0">Supporting document (PDF, JPG, PNG)</label><input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png" class="form-control form-control-sm"></div>
    <div class="col-12"><button class="btn btn-primary btn-sm">Save draft</button> <a href="rules.php<?= $r['id'] ? '?id=' . (int) $r['id'] : ''; ?>" class="btn btn-outline-secondary btn-sm">Cancel</a></div>
</form></div></div>
<?php } elseif ($rule) { $log = tax_rows($conn, "SELECT l.*, u.names FROM tax_log l LEFT JOIN users u ON u.id = l.user_id WHERE l.entity = 'rule' AND l.entity_id = ? ORDER BY l.id DESC", 'i', [$sel]); ?>
<div class="card border-0 shadow-sm"><div class="card-body small">
    <div class="d-flex justify-content-between"><h6 class="mb-1"><?= tax_e($rule['name']); ?></h6><?= tx_pill($rule['status']); ?></div>
    <div class="text-muted mb-2"><?= tax_e($rule['tax_name']); ?> · component <?= tax_e($rule['component']); ?> · <?= tax_e($rule['country']); ?>, <?= tax_e($rule['jurisdiction']); ?></div>
    <?php foreach ([['Rate', tax_rule_rate($rule)], ['Calculation', TAX_METHODS[$rule['method']] ?? $rule['method']], ['Borne by', TAX_PAYERS[$rule['payer']] ?? $rule['payer']], ['Taxable base', (TAX_BASES[$rule['base']] ?? $rule['base']) . ($rule['base_note'] ? ' — ' . $rule['base_note'] : '')],
        ['In force', tx_d($rule['effective_from']) . ' → ' . ($rule['effective_to'] ? tx_d($rule['effective_to']) : 'open')], ['Applies to', implode(', ', array_map(function ($k) { return TAX_TX_TYPES[$k] ?? $k; }, array_filter(explode(',', (string) $rule['tx_types'])))) ?: '—'],
        ['Registration required', (int) $rule['registration_required'] ? 'Yes' : 'No'], ['Legal reference', $rule['legal_reference'] ?: '—'], ['Prepared by', ($rule['created_name'] ?: 'MY MOTIVE (starting rules)') . ' · ' . tx_d($rule['created_at'])],
        ['Decision', $rule['approved_at'] ? $rule['status'] . ' by ' . $rule['approved_name'] . ' · ' . tx_d($rule['approved_at']) . ($rule['decision_note'] ? ' — ' . $rule['decision_note'] : '') : ($rule['decision_note'] ?: '—')]] as [$l, $v]) { ?>
    <div class="d-flex justify-content-between border-bottom py-1 gap-3"><span class="text-muted"><?= tax_e($l); ?></span><span class="text-end"><?= tax_e($v); ?></span></div>
    <?php } ?>
    <?php if ($rule['document']) { ?><div class="mt-1"><a href="?doc=<?= $sel; ?>" target="_blank"><i class="bi bi-paperclip"></i> Supporting document</a></div><?php } ?>
    <div class="d-flex flex-wrap gap-1 mt-2">
        <?php if ($canM && in_array($rule['status'], ['Draft', 'Rejected'], true)) { ?><a href="?id=<?= $sel; ?>&edit=1" class="btn btn-outline-primary btn-sm">Edit</a>
            <form method="POST"><?= tx_csrf_field(); ?><input type="hidden" name="id" value="<?= $sel; ?>"><button name="act" value="submit" class="btn btn-primary btn-sm">Submit for approval</button></form>
            <?php if ($rule['status'] === 'Draft') { ?><form method="POST" onsubmit="return confirm('Delete this draft?')"><?= tx_csrf_field(); ?><input type="hidden" name="id" value="<?= $sel; ?>"><button name="act" value="delete" class="btn btn-outline-danger btn-sm">Delete draft</button></form><?php } ?>
        <?php } ?>
        <?php if ($canM && $rule['status'] === 'Approved') { ?><a href="?version=<?= $sel; ?>" class="btn btn-outline-primary btn-sm">New version (new rate / date)</a><?php } ?>
    </div>
    <?php if ($canA && $rule['status'] === 'Pending Approval') { ?>
    <form method="POST" class="mt-2 border-top pt-2"><?= tx_csrf_field(); ?><input type="hidden" name="id" value="<?= $sel; ?>"><label class="form-label mb-0">Decision note</label><input name="note" maxlength="500" class="form-control form-control-sm mb-1" placeholder="e.g. checked against RRA public notice of …">
        <button name="act" value="approve" class="btn btn-success btn-sm">Approve</button> <button name="act" value="reject" class="btn btn-outline-danger btn-sm">Reject</button>
        <?php if ((int) $rule['created_by'] === (int) $u) { ?><div class="tx-note"><?= is_owner($conn, $u) ? tax_e(OWNER_NOTE) : 'You prepared this rule: somebody else must approve it.'; ?></div><?php } ?></form>
    <?php } ?>
    <?php if ($canA && $rule['status'] === 'Approved' && !$rule['effective_to']) { ?>
    <form method="POST" class="mt-2 border-top pt-2 d-flex gap-1 align-items-end"><?= tx_csrf_field(); ?><input type="hidden" name="id" value="<?= $sel; ?>"><div><label class="form-label mb-0">End this rule on</label><input type="date" name="end_on" class="form-control form-control-sm"></div><input name="note" class="form-control form-control-sm" placeholder="why"><button name="act" value="retire" class="btn btn-outline-secondary btn-sm">End</button></form>
    <?php } ?>
    <?php if ($log) { ?><div class="mt-2"><div class="fw-semibold">History</div><?php foreach ($log as $l) { ?><div class="border-bottom py-1"><span class="text-muted"><?= tx_d($l['created_at']); ?> · <?= tax_e($l['names'] ?: 'System'); ?>:</span> <?= tax_e($l['action'] . ($l['details'] ? ' — ' . $l['details'] : '')); ?></div><?php } ?></div><?php } ?>
</div></div>
<?php } else { ?><div class="small text-muted">Choose a rule to see it, approve it, or create a new version. Approved rules are never changed: a new rate is a new version with its own start date, so earlier periods keep the rate that applied to them.</div><?php } ?>
</div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>