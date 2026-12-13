<?php
/**
 * NEW FILE (spec 21, Task 3): modules/payroll/analytics.php — PAYROLL ANALYTICS (Admin).
 *
 * Payslips of the months in the period (pay period), from the payroll records:
 *   earnings (basic, overtime, performance bonus, commission, extra bonus), deductions (absence and other) and net
 *   salary by month; paid (from the RM Business Operating Fund) and still draft; by department; employees by net pay;
 *   statutory amounts where recorded (PAYE, RSSB employee and employer, CBHI); attendance and performance behind the pay.
 *   Net = Basic + Overtime + Performance bonus + Commission + Extra bonus − Absence deduction − Other deductions,
 *   the same rule as Payroll › Reports. Compared with the previous period of the same length.
 * Exports: Report PDF / PNG / JPG, PNG / JPG of each chart, Excel of each table (includes/export_kit.php).
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/analytics_pages.php';
require_role(['Admin']);

$per = ap_period('6m'); [$from, $to] = $per;
[$pf, $pt] = ap_previous($from, $to);
$dep = (int) ($_GET['dept'] ?? 0);
$depts = []; foreach (an_rows($conn, 'SELECT id, name FROM departments ORDER BY name') as $d) { $depts[(int) $d['id']] = $d['name']; }
if (!isset($depts[$dep])) { $dep = 0; }
$st = in_array($_GET['status'] ?? '', ['Paid', 'Draft'], true) ? $_GET['status'] : '';
$mFrom = substr($from, 0, 7) . '-01'; $mTo = substr($to, 0, 7) . '-01';
$q = function ($f, $t) use ($conn, $dep, $st) {
    $w = 'p.pay_period BETWEEN ? AND ?'; $ty = 'ss'; $a = [$f, $t];
    if ($dep) { $w .= ' AND u.department_id = ?'; $ty .= 'i'; $a[] = $dep; }
    if ($st !== '') { $w .= ' AND p.status = ?'; $ty .= 's'; $a[] = $st; }
    return an_rows($conn, "SELECT p.*, u.names, u.department_id, SUBSTR(p.pay_period, 1, 7) AS ym FROM payroll p LEFT JOIN users u ON u.id = p.user_id WHERE $w ORDER BY p.pay_period", $ty, $a);
};
$rows = $q($mFrom, $mTo);
$prev = $q(substr($pf, 0, 7) . '-01', substr($pt, 0, 7) . '-01');
$n = function ($r, $k) { return (float) ($r[$k] ?? 0); };
$earn = function ($r) use ($n) { return $n($r, 'basic_salary') + $n($r, 'overtime_pay') + $n($r, 'performance_bonus') + $n($r, 'sales_commission') + $n($r, 'bonus'); };

$months = an_months($mFrom, $to);
$parts = ['Basic' => 'basic_salary', 'Overtime' => 'overtime_pay', 'Performance bonus' => 'performance_bonus', 'Commission' => 'sales_commission', 'Extra bonus' => 'bonus'];
$byM = []; foreach (array_merge(array_keys($parts), ['Deductions', 'Net', 'Paid', 'Draft']) as $k) { $byM[$k] = array_fill_keys(array_keys($months), 0.0); }
$heads = array_fill_keys(array_keys($months), []);
$byDep = []; $byEmp = []; $tot = ['earn' => 0.0, 'ded' => 0.0, 'net' => 0.0, 'paid' => 0.0, 'draft' => 0.0, 'paye' => 0.0, 'rssb_e' => 0.0, 'rssb_r' => 0.0, 'cbhi' => 0.0, 'present' => 0, 'absent' => 0, 'ot' => 0];
$partTot = array_fill_keys(array_keys($parts), 0.0); $scores = [];
foreach ($rows as $r) {
    $m = $r['ym']; $e = $earn($r); $d = $n($r, 'attendance_deduction') + $n($r, 'deductions'); $net = $n($r, 'net_salary');
    $tot['earn'] += $e; $tot['ded'] += $d; $tot['net'] += $net; $tot[$r['status'] === 'Paid' ? 'paid' : 'draft'] += $net;
    $tot['paye'] += $n($r, 'paye'); $tot['rssb_e'] += $n($r, 'rssb_employee'); $tot['rssb_r'] += $n($r, 'rssb_employer'); $tot['cbhi'] += $n($r, 'cbhi');
    $tot['present'] += (int) $r['present_days']; $tot['absent'] += (int) $r['absent_days']; $tot['ot'] += (int) $r['overtime_minutes'];
    if ($r['avg_performance_score'] !== null) { $scores[] = (float) $r['avg_performance_score']; }
    if (isset($byM['Net'][$m])) {
        foreach ($parts as $l => $k) { $byM[$l][$m] += $n($r, $k); }
        $byM['Deductions'][$m] += $d; $byM['Net'][$m] += $net; $byM[$r['status'] === 'Paid' ? 'Paid' : 'Draft'][$m] += $net; $heads[$m][(int) $r['user_id']] = true;
    }
    foreach ($parts as $l => $k) { $partTot[$l] += $n($r, $k); }
    $dk = $depts[(int) $r['department_id']] ?? 'No department';
    if (!isset($byDep[$dk])) { $byDep[$dk] = ['net' => 0.0, 'earn' => 0.0, 'n' => [], 'slips' => 0]; }
    $byDep[$dk]['net'] += $net; $byDep[$dk]['earn'] += $e; $byDep[$dk]['n'][(int) $r['user_id']] = true; $byDep[$dk]['slips']++;
    $ek = $r['names'] ?: 'Employee #' . (int) $r['user_id'];
    if (!isset($byEmp[$ek])) { $byEmp[$ek] = ['dep' => $dk, 'slips' => 0, 'basic' => 0.0, 'extra' => 0.0, 'ded' => 0.0, 'net' => 0.0, 'abs' => 0, 'score' => []]; }
    $x = &$byEmp[$ek]; $x['slips']++; $x['basic'] += $n($r, 'basic_salary'); $x['extra'] += $e - $n($r, 'basic_salary'); $x['ded'] += $d; $x['net'] += $net; $x['abs'] += (int) $r['absent_days'];
    if ($r['avg_performance_score'] !== null) { $x['score'][] = (float) $r['avg_performance_score']; } unset($x);
}
uasort($byDep, function ($a, $b) { return $b['net'] <=> $a['net']; });
uasort($byEmp, function ($a, $b) { return $b['net'] <=> $a['net']; });
$prevNet = array_sum(array_map(function ($r) use ($n) { return $n($r, 'net_salary'); }, $prev));
$employees = count(array_unique(array_map(function ($r) { return (int) $r['user_id']; }, $rows)));
$nMonths = count(array_filter($heads, function ($h) { return $h; }));
$statutory = $tot['paye'] + $tot['rssb_e'] + $tot['rssb_r'] + $tot['cbhi'];

$tiles = [
    ['Net salaries', ap_money($tot['net']), ap_change($tot['net'], $prevNet)],
    ['Paid', ap_money($tot['paid']), 'from the RM Business Operating Fund'],
    ['Not paid yet (draft)', ap_money($tot['draft']), ''],
    ['Earnings (gross)', ap_money($tot['earn']), 'basic + overtime + bonuses + commission'],
    ['Deductions', ap_money($tot['ded']), 'absence and other'],
    ['Employees paid', number_format($employees), count($rows) . ' payslip(s) in ' . $nMonths . ' month(s)'],
    ['Average net per payslip', count($rows) ? ap_money($tot['net'] / count($rows)) : '—', ''],
    ['Bonuses and commission', ap_money($tot['earn'] - $partTot['Basic']), $tot['earn'] > 0 ? round(($tot['earn'] - $partTot['Basic']) / $tot['earn'] * 100, 1) . '% of earnings' : ''],
];
if ($statutory > 0) { $tiles[] = ['Statutory (PAYE, RSSB, CBHI)', ap_money($statutory), 'employer RSSB ' . ap_money($tot['rssb_r'])]; }
$tiles[] = ['Attendance', ($tot['present'] + $tot['absent']) ? round($tot['present'] / ($tot['present'] + $tot['absent']) * 100, 1) . '%' : '—', $tot['absent'] . ' day(s) absent, ' . round($tot['ot'] / 60) . ' h overtime'];

$tMonth = ['title' => 'Payroll by month', 'columns' => ['Month', 'Employees', 'Basic', 'Overtime', 'Bonuses & commission', 'Deductions', 'Net', 'Paid', 'Draft'], 'num' => [false, true, true, true, true, true, true, true, true],
    'rows' => array_map(function ($m, $label) use ($byM, $heads) { return [$label, count($heads[$m]), number_format($byM['Basic'][$m], 0), number_format($byM['Overtime'][$m], 0), number_format($byM['Performance bonus'][$m] + $byM['Commission'][$m] + $byM['Extra bonus'][$m], 0), number_format($byM['Deductions'][$m], 0), number_format($byM['Net'][$m], 0), number_format($byM['Paid'][$m], 0), number_format($byM['Draft'][$m], 0)]; }, array_keys($months), array_values($months)),
    'foot' => ['Total', $employees, number_format($partTot['Basic'], 0), number_format($partTot['Overtime'], 0), number_format($partTot['Performance bonus'] + $partTot['Commission'] + $partTot['Extra bonus'], 0), number_format($tot['ded'], 0), number_format($tot['net'], 0), number_format($tot['paid'], 0), number_format($tot['draft'], 0)]];
$tDep = ['title' => 'By department', 'columns' => ['Department', 'Employees', 'Payslips', 'Earnings', 'Net', 'Share'], 'num' => [false, true, true, true, true, true],
    'rows' => array_map(function ($k, $d) use ($tot) { return [$k, count($d['n']), $d['slips'], number_format($d['earn'], 0), number_format($d['net'], 0), $tot['net'] > 0 ? round($d['net'] / $tot['net'] * 100, 1) . '%' : '—']; }, array_keys($byDep), $byDep)];
$tEmp = ['title' => 'By employee', 'columns' => ['Employee', 'Department', 'Payslips', 'Basic', 'Bonuses & overtime', 'Deductions', 'Net', 'Days absent', 'Avg score'], 'num' => [false, false, true, true, true, true, true, true, true],
    'rows' => array_map(function ($k, $e) { return [$k, $e['dep'], $e['slips'], number_format($e['basic'], 0), number_format($e['extra'], 0), number_format($e['ded'], 0), number_format($e['net'], 0), $e['abs'], $e['score'] ? round(array_sum($e['score']) / count($e['score']), 1) : '—']; }, array_keys($byEmp), $byEmp)];

$D = ['months' => array_values($months), 'parts' => array_map(function ($l) use ($byM) { return [$l, array_map('round', array_values($byM[$l]))]; }, array_keys($parts)),
    'net' => array_map('round', array_values($byM['Net'])), 'ded' => array_map('round', array_values($byM['Deductions'])), 'paid' => array_map('round', array_values($byM['Paid'])), 'draft' => array_map('round', array_values($byM['Draft'])),
    'dep' => [array_keys($byDep), array_map(function ($d) { return round($d['net']); }, array_values($byDep))],
    'emp' => [array_slice(array_keys($byEmp), 0, 12), array_map(function ($e) { return round($e['net']); }, array_slice(array_values($byEmp), 0, 12))],
    'mix' => [array_keys($partTot), array_map('round', array_values($partTot))]];

include '../../includes/header.php';
include '../../includes/sidebar.php';
ap_head('Payroll Analytics', 'Salary cost by month, department and employee, from the payslips.', [['index.php', 'Payroll'], ['reports.php', 'Reports']]);
ap_filters($per, ap_select('dept', 'Department', $depts, $dep ? (string) $dep : '', 'All departments') . ap_select('status', 'Payslips', ['Paid' => 'Paid', 'Draft' => 'Draft (not paid)'], $st, 'Paid and draft'));
ap_tiles($tiles);
?>
<div class="row g-3 mb-3">
    <div class="col-lg-8"><?php an_chart_card('pyMonth', 'Earnings by month', 'what makes up the pay', 290); ?></div>
    <div class="col-lg-4"><?php an_chart_card('pyMix', 'Earnings mix', 'whole period', 290); ?></div>
    <div class="col-lg-6"><?php an_chart_card('pyNet', 'Net salaries and deductions', 'by month', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('pyPaid', 'Paid and not paid yet', 'net salaries by month', 280); ?></div>
    <div class="col-lg-6"><?php an_chart_card('pyDep', 'Net salaries by department', 'whole period', 300); ?></div>
    <div class="col-lg-6"><?php an_chart_card('pyEmp', 'Employees by net pay', 'top 12, whole period', 300); ?></div>
</div>
<div class="row g-3 mb-4">
    <div class="col-12"><?php ap_table($tMonth); ?></div>
    <div class="col-lg-5"><?php ap_table($tDep); ?></div>
    <div class="col-lg-7"><?php ap_table($tEmp); ?></div>
</div>
<?php ap_js(); ?>
<script>
(function () {
    var D = <?= json_encode($D, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    apBar('pyMonth', D.months, D.parts, 'rwf', true);
    apDonut('pyMix', D.mix[0], D.mix[1], 'rwf');
    apLine('pyNet', D.months, [['Net salaries', D.net, '#1E2FE0'], ['Deductions', D.ded, '#E24B4A']], 'rwf');
    apBar('pyPaid', D.months, [['Paid', D.paid, '#0FA968'], ['Not paid yet', D.draft, '#E8590C']], 'rwf', true);
    apHBar('pyDep', D.dep[0], D.dep[1], 'rwf', '#7C5CE0');
    apHBar('pyEmp', D.emp[0], D.emp[1], 'rwf', '#159AA8');
})();
</script>
<?php include '../../includes/footer.php'; ?>