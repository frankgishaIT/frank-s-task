<?php
/**
 * NEW FILE: modules/tax/reports.php — TAX REPORTS AND SUPPORTING SCHEDULES (Task 1.5). PDF and Excel (report_kit).
 *   obligations  every obligation of the year: estimated, assessed, paid, credits, outstanding, deadline, state
 *   payments     tax payments with their references (voided ones shown as such)
 *   payroll      PAYE and RSSB schedule of a month, per employee: employee deductions apart from employer contributions
 *   vat          VAT schedule per month: sales and the VAT recorded or estimated
 *   rules        the rules and rates in force on a date, with their legal references (and their history)
 */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/report_pdf.php';
require_once __DIR__ . '/../../includes/report_kit.php';
tx_require($conn, 'reports');
tax_sweep($conn);
$types = ['obligations' => 'Tax obligations', 'payments' => 'Tax payments', 'payroll' => 'PAYE & RSSB schedule', 'vat' => 'VAT schedule', 'rules' => 'Rules and rates in force'];
$r = isset($types[$_GET['r'] ?? '']) ? $_GET['r'] : 'obligations';
$year = preg_match('/^\d{4}$/', (string) ($_GET['year'] ?? '')) ? (int) $_GET['year'] : (int) date('Y');
$month = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m', strtotime('first day of last month'));
$on = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['on'] ?? '')) ? $_GET['on'] : date('Y-m-d');
$cols = []; $rows = []; $tot = null; $notes = []; $flt = [];
switch ($r) {
    case 'obligations':
        $flt = [['Year', (string) $year]];
        $cols = ['Tax', 'Period', 'Due', 'Estimated', 'Assessed', 'Paid', 'Credits', 'Outstanding', 'State', 'Filed'];
        $t = [0, 0, 0, 0, 0];
        foreach (tax_rows($conn, 'SELECT o.*, t.name FROM tax_obligations o JOIN tax_types t ON t.id = o.tax_type_id WHERE YEAR(o.period_start) = ? ORDER BY o.due_date, t.sort_order', 'i', [$year]) as $o) {
            $f = tax_figures($conn, $o);
            $rows[] = [$o['name'], tx_period($o), tx_d($o['due_date']), (float) $o['estimated'], $o['assessed'] !== null ? (float) $o['assessed'] : '', $f['paid'], $f['credits'], $f['outstanding'], $f['state'], $o['filed_on'] ? tx_d($o['filed_on']) : ''];
            $t[0] += $o['estimated']; $t[1] += (float) $o['assessed']; $t[2] += $f['paid']; $t[3] += $f['credits']; $t[4] += $f['outstanding'];
        }
        $tot = ['TOTAL', '', '', $t[0], $t[1], $t[2], $t[3], $t[4], '', ''];
        $notes = ['Estimated: calculated by MY MOTIVE from its records with the approved rules (a planning figure). Assessed: the amount declared to / assessed by RRA. Outstanding uses the assessed amount when there is one.', 'Amounts in RWF.'];
        break;
    case 'payments':
        $flt = [['Year', (string) $year]];
        $cols = ['Paid on', 'Tax', 'Period', 'Amount', 'Our reference', 'RRA reference', 'Transaction', 'Method', 'Recorded by', 'Status'];
        $sum = 0.0;
        foreach (tax_rows($conn, 'SELECT p.*, t.name, o.period_start, o.period_end, u.names FROM tax_payments p JOIN tax_obligations o ON o.id = p.obligation_id JOIN tax_types t ON t.id = o.tax_type_id LEFT JOIN users u ON u.id = p.recorded_by WHERE YEAR(p.paid_on) = ? ORDER BY p.paid_on', 'i', [$year]) as $p) {
            $rows[] = [tx_d($p['paid_on']), $p['name'], tx_period($p), (float) $p['amount'], (string) $p['ref_no'], (string) $p['external_ref'], (string) $p['transaction_ref'], (string) $p['method'], (string) $p['names'], $p['status'] . ($p['void_reason'] ? ': ' . $p['void_reason'] : '')];
            if ($p['status'] === 'Recorded') { $sum += $p['amount']; }
        }
        $tot = ['TOTAL', '', '', $sum, '', '', '', '', '', '']; $notes = ['The total counts recorded payments only (voided payments are listed but not added).'];
        break;
    case 'payroll':
        $s = $month . '-01'; $e = date('Y-m-t', strtotime($s));
        $flt = [['Month', date('F Y', strtotime($s))]];
        $paye = tax_type_by_code($conn, 'PAYE'); $rssb = tax_type_by_code($conn, 'RSSB');
        $pr = $paye ? tax_rules_on($conn, (int) $paye['id'], $e) : []; $rr = $rssb ? tax_rules_on($conn, (int) $rssb['id'], $e) : [];
        $cols = ['Employee', 'Gross', 'PAYE', 'Pension (employee)', 'Maternity (employee)', 'CBHI (employee)', 'Employee deductions', 'Pension (employer)', 'Maternity (employer)', 'Occupational hazards (employer)', 'Employer contributions'];
        $t = array_fill(1, 10, 0.0);
        foreach (tax_rows($conn, 'SELECT p.*, u.names, p.basic_salary + COALESCE(p.overtime_pay, 0) + COALESCE(p.performance_bonus, 0) + COALESCE(p.sales_commission, 0) + COALESCE(p.bonus, 0) - COALESCE(p.attendance_deduction, 0) AS gross FROM payroll p JOIN users u ON u.id = p.user_id WHERE p.pay_period BETWEEN ? AND ? ORDER BY u.names', 'ss', [$s, $e]) as $p) {
            $g = (float) $p['gross']; $c = function ($k, $b) use ($rr) { return isset($rr[$k]) ? tax_apply_rule($rr[$k], $b) : 0.0; };
            $v = [$g, isset($pr['main']) ? tax_apply_rule($pr['main'], $g) : 0.0, $c('pension_ee', $g), $c('maternity_ee', $g), $c('cbhi_ee', (float) $p['net_salary'])];
            $v[] = $v[1] + $v[2] + $v[3] + $v[4];
            $er = [$c('pension_er', $g), $c('maternity_er', $g), $c('hazards_er', $g)]; $v = array_merge($v, $er, [array_sum($er)]);
            $rows[] = array_merge([$p['names']], $v); foreach ($v as $i => $x) { $t[$i + 1] += $x; }
        }
        $tot = array_merge(['TOTAL'], array_values($t));
        $notes = ['Calculated with the approved PAYE and RSSB rules in force at the end of the month. Gross = basic salary + overtime + bonuses + commission − attendance deductions, as recorded in Payroll. Check against the payroll before declaring.',
            'Employee deductions come out of the employee\'s pay; employer contributions are paid by RISE MOTIVE on top of the salary.'];
        if (!$pr || !$rr) { $notes[] = 'Some PAYE or RSSB rules are not approved yet: their columns show 0.'; }
        break;
    case 'vat':
        $flt = [['Year', (string) $year]];
        $vt = tax_type_by_code($conn, 'VAT');
        $cols = ['Month', 'Sales (RWF)', 'VAT', 'How', 'VAT status'];
        $sumS = 0.0; $sumV = 0.0;
        for ($m = 1; $m <= 12; $m++) {
            $s = sprintf('%04d-%02d-01', $year, $m); $e = date('Y-m-t', strtotime($s)); if ($s > date('Y-m-d')) { break; }
            [$v, $lines] = $vt ? tax_estimate($conn, $vt, $s, $e) : [0, []];
            $sales = (float) (tax_one($conn, "SELECT COALESCE(SUM(total_amount), 0) v FROM sales WHERE status IN ('Paid', 'Partially Paid', 'Credit') AND sale_date BETWEEN ? AND ?", 'ss', [$s, $e])['v'] ?? 0);
            $rows[] = [date('F', strtotime($s)), $sales, $v, implode('; ', $lines), $vt['status'] ?? '—']; $sumS += $sales; $sumV += $v;
        }
        $tot = ['TOTAL', $sumS, $sumV, '', ''];
        $notes = ['While VAT is not Registered, these figures show what VAT would be on the sales (planning only): no VAT is charged to customers.'];
        break;
    case 'rules':
        $flt = [['In force on', tx_d($on)]];
        $cols = ['Tax', 'Rule', 'Borne by', 'Rate', 'Base', 'From', 'To', 'Legal reference', 'Status'];
        foreach (tax_rows($conn, "SELECT r.*, t.name tax FROM tax_rules r JOIN tax_types t ON t.id = r.tax_type_id WHERE r.status IN ('Approved', 'Pending Approval') ORDER BY t.sort_order, r.component, r.effective_from") as $x) {
            $inForce = $x['status'] === 'Approved' && $x['effective_from'] <= $on && (!$x['effective_to'] || $x['effective_to'] >= $on);
            $rows[] = [$x['tax'], $x['name'], TAX_PAYERS[$x['payer']] ?? $x['payer'], tax_rule_rate($x), TAX_BASES[$x['base']] ?? $x['base'], tx_d($x['effective_from']), $x['effective_to'] ? tx_d($x['effective_to']) : 'open', (string) $x['legal_reference'], $x['status'] . ($inForce ? ' · in force' : '')];
        }
        $notes = ['Approved rules are never changed: a new rate is a new version with its own dates, so this list also shows the history.'];
        break;
}
if (($_GET['export'] ?? '') === 'pdf') { rk_pdf('Tax Intelligence — ' . $types[$r], $flt, $cols, $rows, $tot, $notes, 'tax-' . $r . '-' . $year); }
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
tx_tabs($conn, 'reports.php', 'Tax reports');
$q = function (array $x) { return '?' . http_build_query(array_merge($_GET, $x)); };
?>
<form class="d-flex flex-wrap gap-2 mb-2 small align-items-end" method="GET">
    <div><label class="form-label mb-0">Report</label><select name="r" class="form-select form-select-sm" onchange="this.form.submit()"><?php foreach ($types as $k => $l) { ?><option value="<?= $k; ?>" <?= $r === $k ? 'selected' : ''; ?>><?= tax_e($l); ?></option><?php } ?></select></div>
    <?php if ($r === 'payroll') { ?><div><label class="form-label mb-0">Month</label><input type="month" name="month" value="<?= tax_e($month); ?>" class="form-control form-control-sm" onchange="this.form.submit()"></div>
    <?php } elseif ($r === 'rules') { ?><div><label class="form-label mb-0">In force on</label><input type="date" name="on" value="<?= tax_e($on); ?>" class="form-control form-control-sm" onchange="this.form.submit()"></div>
    <?php } else { ?><div><label class="form-label mb-0">Year</label><select name="year" class="form-select form-select-sm" onchange="this.form.submit()"><?php for ($y = (int) date('Y') + 1; $y >= (int) date('Y') - 3; $y--) { ?><option <?= $y === $year ? 'selected' : ''; ?>><?= $y; ?></option><?php } ?></select></div><?php } ?>
    <a href="<?= tax_e($q(['export' => 'pdf'])); ?>" target="_blank" class="btn btn-outline-primary btn-sm"><i class="bi bi-file-earmark-pdf"></i> PDF</a>
    <a href="<?= tax_e($q(['export' => 'pdf', 'format' => 'xlsx'])); ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-file-earmark-excel"></i> Excel</a>
</form>
<div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table tx-tbl mb-0" data-no-export>
<tr class="table-light"><?php foreach ($cols as $c) { ?><th><?= tax_e($c); ?></th><?php } ?></tr>
<?php foreach ($rows as $row) { ?><tr><?php foreach ($row as $v) { ?><td class="<?= is_float($v) ? 'text-end' : ''; ?>"><?= is_float($v) ? tx_m($v) : tax_e($v); ?></td><?php } ?></tr><?php } ?>
<?php if (!$rows) { ?><tr><td colspan="<?= count($cols); ?>" class="text-center text-muted py-3">Nothing for this selection.</td></tr><?php } ?>
<?php if ($tot && $rows) { ?><tr class="table-light fw-semibold"><?php foreach ($tot as $v) { ?><td class="<?= is_float($v) ? 'text-end' : ''; ?>"><?= is_float($v) ? tx_m($v) : tax_e($v); ?></td><?php } ?></tr><?php } ?>
</table></div></div></div>
<?php foreach ($notes as $n) { ?><div class="tx-note mt-1"><?= tax_e($n); ?></div><?php } ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>