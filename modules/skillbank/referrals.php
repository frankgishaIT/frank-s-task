<?php
/**
 * NEW FILE: modules/skillbank/referrals.php — EXTERNAL REFERRALS & INTERNAL COMPETENCY ACCOUNTABILITY.
 * Everyone may record an external referral they made; supervisors (skillbank.review) see all cases and the reports:
 * potential missed internal opportunities, valid external referrals, recovered opportunities, referral reasons, skills involved,
 * internal service delivery capacity and the revenue potential of unused skills (from the Sales / Delegations records themselves).
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/sb_match.php';
sb_require($conn, 'view');
sbm_ensure($conn);
$rev = sbc($conn, 'review');
$me = $SB_ME;
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-01', strtotime('-2 months'));
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
$fs = (string) ($_GET['st'] ?? '');
$where = "r.created_at BETWEEN '$from 00:00:00' AND '$to 23:59:59'" . ($rev ? '' : " AND r.user_id = $me");
if ($fs === 'open') { $where .= " AND r.status IN ('Awaiting review', 'Pending Further Investigation')"; } elseif (in_array($fs, SBM_REFERRAL_OUTCOMES, true)) { $where .= " AND r.outcome = '" . mysqli_real_escape_string($conn, $fs) . "'"; }
$total = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_referrals r WHERE $where"))[0];
[$page, $per, $off] = tk_paging($total);
[$col, $dir] = tk_sort(['date' => 'r.id', 'revenue' => 'r.revenue', 'status' => 'r.status'], 'date', 'desc');
$rows = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, u.names recorder, p.product_name FROM sb_referrals r LEFT JOIN users u ON u.id = r.user_id LEFT JOIN products p ON p.id = r.product_id
    WHERE $where ORDER BY $col $dir LIMIT $per OFFSET $off"), MYSQLI_ASSOC);
$services = mysqli_fetch_all(mysqli_query($conn, "SELECT id, product_name FROM products WHERE is_active = 1 ORDER BY (item_type = 'Service') DESC, product_name"), MYSQLI_ASSOC);
$customers = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM customers WHERE is_active = 1 ORDER BY name LIMIT 3000'), MYSQLI_ASSOC);
$pre = (int) ($_GET['product'] ?? 0);
$capPre = $pre ? sbm_internal_capable($conn, $pre) : [];

if ($rev) {
    $all = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, p.product_name FROM sb_referrals r LEFT JOIN products p ON p.id = r.product_id WHERE r.created_at BETWEEN '$from 00:00:00' AND '$to 23:59:59'"), MYSQLI_ASSOC);
    $byOut = []; $byReason = []; $bySkill = []; $potential = 0; $recovered = 0;
    foreach ($all as $r) {
        $o = $r['outcome'] ?: 'Awaiting review'; $byOut[$o] = ($byOut[$o] ?? 0) + 1; $byReason[$r['category']] = ($byReason[$r['category']] ?? 0) + 1;
        if (in_array($o, ['Internal Service Could Have Been Delivered', 'Awaiting review', 'Pending Further Investigation'], true)) { $potential += (float) $r['revenue']; }
        if ($o === 'Opportunity Recovered') { $recovered += (float) $r['revenue']; }
        if ($r['product_id']) { foreach (sbm_product_skills($conn, (int) $r['product_id']) as $sid) { $bySkill[$sid] = ($bySkill[$sid] ?? 0) + 1; } }
    }
    $missed = count(array_filter($all, function ($r) { $x = json_decode((string) $r['snapshot'], true); return !empty($x['employees']); })); // only cases where an employee had matching verified skills
    arsort($byReason); arsort($bySkill);
    $skillNames = $bySkill ? array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name FROM sb_skills WHERE id IN (' . implode(',', array_keys($bySkill)) . ')'), MYSQLI_ASSOC), 'name', 'id') : [];
    // Internal service delivery capacity + revenue potential of unused skills: services with verified employees, and what went outside (Delegations / unavailable) in the period.
    $cap = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, product_name FROM products WHERE is_active = 1 AND item_type = 'Service' ORDER BY product_name"), MYSQLI_ASSOC) as $p) {
        $skills = sbm_product_skills($conn, (int) $p['id']);
        if (!$skills) { continue; }
        $n = count(sbm_internal_capable($conn, (int) $p['id']));
        $out = 0.0; $outN = 0;
        try { $x = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*), COALESCE(SUM(revenue), 0) FROM dl_delegations WHERE product_id = " . (int) $p['id'] . " AND status NOT IN ('Cancelled', 'Rejected') AND created_at BETWEEN '$from 00:00:00' AND '$to 23:59:59'")); $outN += (int) $x[0]; $out += (float) $x[1]; } catch (Throwable $e) { }
        try { $x = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*), COALESCE(SUM(potential_revenue), 0) FROM dl_lost WHERE product_id = " . (int) $p['id'] . " AND created_at BETWEEN '$from 00:00:00' AND '$to 23:59:59'")); $outN += (int) $x[0]; $out += (float) $x[1]; } catch (Throwable $e) { }
        $cap[] = ['name' => $p['product_name'], 'verified' => $n, 'out_n' => $outN, 'out' => $out];
    }
    usort($cap, function ($a, $b) { return [$b['verified'] > 0 ? $b['out'] : -1] <=> [$a['verified'] > 0 ? $a['out'] : -1]; });
}
if ($rev && ($_GET['export'] ?? '') === 'pdf') { // NEW: PDF of all cases in the period (shared report PDF)
    require_once __DIR__ . '/../../includes/report_kit.php';
    $pr = mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, u.names recorder, p.product_name FROM sb_referrals r LEFT JOIN users u ON u.id = r.user_id LEFT JOIN products p ON p.id = r.product_id WHERE $where ORDER BY r.id"), MYSQLI_ASSOC);
    $kind = ['delegation' => 'Delegation to Tasker', 'unavailable' => 'Unavailable request', 'manual' => 'External referral'];
    $prow = array_map(function ($r) use ($kind) { return [date('Y-m-d', strtotime($r['created_at'])), $r['product_name'] ?: $r['service_text'], $kind[$r['kind']] ?? $r['kind'], $r['recorder'], $r['category'], $r['revenue'] !== null ? (float) $r['revenue'] : '', $r['outcome'] ?: $r['status']]; }, $pr);
    rk_pdf('RM SkillBank — External Referrals', [['Period', date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to))], ['Cases', $fs !== '' ? $fs : 'All']],
        ['Date', 'Service', 'Source', 'Recorded by', 'Reason given', 'Value (RWF)', 'Status / conclusion'], $prow, ['Total', '', '', '', '', array_sum(array_map(function ($x) { return (float) $x[5]; }, $prow)), ''],
        ['A matching verified skill is never by itself proof of misconduct: each case is concluded by a supervisor.'], 'skillbank-referrals-' . $from . '-' . $to);
}
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
sb_tabs($conn, 'referrals.php', 'External referrals', 'When a service goes outside although an employee has verified skills for it, the reason is explained and a supervisor reviews it');
$money = function ($v) { return 'RWF ' . number_format((float) $v, 0); };
?>
<form class="d-flex flex-wrap gap-2 align-items-end mb-2" method="get">
    <div><label class="small text-muted d-block">From</label><input type="date" name="from" value="<?= sb_e($from); ?>" class="form-control form-control-sm"></div>
    <div><label class="small text-muted d-block">To</label><input type="date" name="to" value="<?= sb_e($to); ?>" class="form-control form-control-sm"></div>
    <select name="st" class="form-select form-select-sm" style="max-width:240px"><option value="">All cases</option><option value="open"<?= $fs === 'open' ? ' selected' : ''; ?>>Awaiting review / investigation</option>
        <?php foreach (SBM_REFERRAL_OUTCOMES as $o) { ?><option<?= $fs === $o ? ' selected' : ''; ?>><?= sb_e($o); ?></option><?php } ?></select>
    <button class="btn btn-outline-primary btn-sm">Show</button>
    <?php if ($rev) { ?><a class="btn btn-outline-primary btn-sm" target="_blank" href="?<?= sb_e(http_build_query(array_merge($_GET, ['export' => 'pdf']))); ?>"><i class="bi bi-file-earmark-pdf"></i> PDF</a><a class="btn btn-outline-primary btn-sm" href="?<?= sb_e(http_build_query(array_merge($_GET, ['export' => 'pdf', 'format' => 'xlsx']))); ?>"><i class="bi bi-file-earmark-excel"></i> Excel</a><?php } ?>
    <button class="btn btn-primary btn-sm ms-auto" type="button" data-bs-toggle="collapse" data-bs-target="#recNew">+ Record an external referral</button></form>

<div id="recNew" class="collapse<?= $pre ? ' show' : ''; ?>"><div class="sb-card"><h6>Record an external referral</h6>
<div class="sb-legend mb-2">Use this when you sent a customer elsewhere or could not provide a service outside the Delegations flow (delegations and unavailable requests are checked automatically).</div>
<form method="get" class="d-flex gap-2 mb-2"><select name="product" class="form-select form-select-sm" style="max-width:360px" onchange="this.form.submit()"><option value="">1. Choose the requested service…</option>
    <?php foreach ($services as $s) { ?><option value="<?= (int) $s['id']; ?>"<?= $pre === (int) $s['id'] ? ' selected' : ''; ?>><?= sb_e($s['product_name']); ?></option><?php } ?></select></form>
<?php if ($pre) { ?>
<form method="post" action="action.php" class="sb-form row g-2"><?= sb_csrf_field(); ?><input type="hidden" name="do" value="ref_record"><input type="hidden" name="product_id" value="<?= $pre; ?>">
    <div class="col-md-4"><label>Customer</label><select name="customer_id" class="form-select"><option value="">Walk-in / not registered</option><?php foreach ($customers as $c) { ?><option value="<?= (int) $c['id']; ?>"><?= sb_e($c['name']); ?></option><?php } ?></select></div>
    <div class="col-md-4"><label>…or name</label><input name="customer_name" class="form-control" maxlength="150"></div>
    <div class="col-md-4"><label>Estimated value (RWF)</label><input name="revenue" inputmode="numeric" class="form-control"></div>
    <div class="col-12"><?= $capPre ? sbm_referral_block($capPre) : '<div class="small text-muted">No employee has verified skills for this service, so it is a normal external referral.</div>'
        . '<div class="row g-2 mt-1"><div class="col-md-5"><select name="sbm_ref_category" class="form-select form-select-sm" required><option value="">Reason *</option>' . implode('', array_map(function ($r) { return '<option>' . sb_e($r) . '</option>'; }, SBM_REFERRAL_REASONS)) . '</select></div><div class="col-md-7"><input name="sbm_ref_explanation" class="form-control form-control-sm" required placeholder="Explanation *"></div></div>'; ?></div>
    <div class="col-12"><button class="btn btn-primary btn-sm">Record</button></div></form>
<?php } ?>
</div></div>

<?php if ($rev) { ?>
<div class="row g-2 mb-3">
    <div class="col-6 col-md-2"><div class="sb-k"><div class="l">Potential missed internal</div><div class="v"><?= $missed; ?></div><div class="s">of <?= count($all); ?> referrals in the period</div></div></div>
    <div class="col-6 col-md-2"><div class="sb-k"><div class="l">Awaiting review</div><div class="v"><a class="text-reset text-decoration-none" href="?st=open&from=<?= $from; ?>&to=<?= $to; ?>"><?= ($byOut['Awaiting review'] ?? 0) + ($byOut['Pending Further Investigation'] ?? 0); ?></a></div><div class="s">incl. investigation</div></div></div>
    <div class="col-6 col-md-2"><div class="sb-k"><div class="l">Valid external referrals</div><div class="v"><?= $byOut['Valid External Referral'] ?? 0; ?></div></div></div>
    <div class="col-6 col-md-2"><div class="sb-k"><div class="l">Could have been internal</div><div class="v"><?= $byOut['Internal Service Could Have Been Delivered'] ?? 0; ?></div></div></div>
    <div class="col-6 col-md-2"><div class="sb-k"><div class="l">Recovered</div><div class="v"><?= $byOut['Opportunity Recovered'] ?? 0; ?></div><div class="s"><?= $money($recovered); ?></div></div></div>
    <div class="col-6 col-md-2"><div class="sb-k"><div class="l">Value at stake</div><div class="v" style="font-size:1rem"><?= $money($potential); ?></div><div class="s">not reviewed / could be internal</div></div></div>
</div>
<?php } ?>

<div class="sb-card"><h6><?= $rev ? 'Cases' : 'My recorded referrals'; ?></h6>
<?php if (!$rows) { ?><div class="sb-muted text-center py-3">No case in this period.</div><?php } else { ?>
<div class="table-responsive"><table class="table sb-tbl mb-0"<?= $rev ? ' data-no-export' : ''; ?>><tr><?= tk_th('Date', 'date'); ?><th>Service</th><th>Source</th><th>Recorded by</th><th>Reason given</th><?= tk_th('Value', 'revenue', 'text-end'); ?><?= tk_th('Status', 'status'); ?></tr>
<?php foreach ($rows as $r) { ?><tr><td class="small text-nowrap"><a href="referral.php?id=<?= (int) $r['id']; ?>"><?= date('d M Y', strtotime($r['created_at'])); ?></a></td><td><?= sb_e($r['product_name'] ?: $r['service_text']); ?></td>
    <td class="small"><?= sb_e(['delegation' => 'Delegation to Tasker', 'unavailable' => 'Unavailable request', 'manual' => 'External referral'][$r['kind']] ?? $r['kind']); ?></td><td class="small"><?= sb_e($r['recorder']); ?></td>
    <td class="small"><?= sb_e($r['category']); ?></td><td class="text-end small"><?= $r['revenue'] !== null ? $money($r['revenue']) : '—'; ?></td>
    <td><?= sbm_status_pill($r['outcome'] ?: $r['status']); ?></td></tr><?php } ?>
</table></div><?= tk_nav($total, $page, $per, 'cases'); ?><?php } ?>
</div>

<?php if ($rev) { ?>
<div class="row g-3">
<div class="col-lg-4"><div class="sb-card h-100"><h6>External referral reasons</h6>
    <?php if (!$byReason) { ?><div class="sb-muted">No data.</div><?php } foreach ($byReason as $k => $n) { ?><div class="d-flex justify-content-between small border-bottom py-1"><span><?= sb_e($k); ?></span><b><?= $n; ?></b></div><?php } ?></div></div>
<div class="col-lg-4"><div class="sb-card h-100"><h6>Skills associated with lost opportunities</h6>
    <?php if (!$bySkill) { ?><div class="sb-muted">No data.</div><?php } foreach (array_slice($bySkill, 0, 10, true) as $k => $n) { ?><div class="d-flex justify-content-between small border-bottom py-1"><a href="skill.php?id=<?= $k; ?>"><?= sb_e($skillNames[$k] ?? '#' . $k); ?></a><b><?= $n; ?></b></div><?php } ?></div></div>
<div class="col-lg-4"><div class="sb-card h-100"><h6>Internal delivery capacity &amp; unused skills</h6>
    <div class="sb-legend mb-1">Services with SkillBank skills: employees verified now, and what went outside in the period (Delegations + unavailable requests, from their own records).</div>
    <?php if (!$cap) { ?><div class="sb-muted">Link skills to RM Offerings in the Skills taxonomy to see this.</div><?php } ?>
    <?php foreach (array_slice($cap, 0, 12) as $c) { ?><div class="small border-bottom py-1"><div class="d-flex justify-content-between"><span><?= sb_e($c['name']); ?></span><span class="<?= $c['verified'] ? 'text-success' : 'text-danger'; ?>"><?= $c['verified']; ?> verified</span></div>
        <div class="sb-muted"><?= $c['out_n']; ?> sent outside / unavailable · <?= $money($c['out']); ?><?= $c['verified'] && $c['out'] > 0 ? ' — <b>revenue potential of unused skills</b>' : ''; ?></div></div><?php } ?></div></div>
</div>
<?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>