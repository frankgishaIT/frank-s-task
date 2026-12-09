<?php
/**
 * NEW FILE: includes/payslip_pdf.php — THE OFFICIAL PAYSLIP AS A PDF (Task 8, spec 19).
 *
 * Same official header as Sales Receipts (RISE MOTIVE logo, company name, TIN, website, address; document title, number
 * and status on the right), then:
 *   1. Employee details   name, Staff ID, position, department, branch, phone, pay period, payment date, days present / absent
 *   2. Earnings           basic salary, overtime, performance bonus, sales commission, other bonus  -> GROSS PAY
 *   3. Deductions         attendance, other deductions, and PAYE / RSSB / CBHI employee shares when the payroll setting
 *                         deducts them                                                              -> TOTAL DEDUCTIONS
 *   4. Net pay            Gross - Deductions, in figures and in words (the stored net salary is the reference)
 *   5. Statutory contributions  employee and employer shares (employer shares are never taken from the employee)
 *   6. Signatures, confidentiality note, footer with page numbers. A payslip not yet paid carries a "DRAFT" watermark.
 * Used by modules/payroll/payslip.php (?pdf=1 opens the PDF, &dl=1 downloads it). The amounts are the ones stored on the
 * payroll line; nothing is recalculated except the PAYE / RSSB detail of payslips made before it was recorded.
 */
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/payroll_statutory.php';
require_once __DIR__ . '/staff_docs.php';
require_once __DIR__ . '/report_pdf.php';

function psl_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function psl_money($v): string { return number_format((float) $v, 2); }
function psl_number(int $id): string { return 'PS-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT); }

/** Whole number in English words ("one million two hundred thousand"). */
function psl_words(int $n): string
{
    if ($n === 0) { return 'zero'; }
    $ones = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
    $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
    $three = function (int $x) use ($ones, $tens): string {
        $w = [];
        if ($x >= 100) { $w[] = $ones[intdiv($x, 100)] . ' hundred'; $x %= 100; }
        if ($x >= 20) { $w[] = $tens[intdiv($x, 10)] . ($x % 10 ? '-' . $ones[$x % 10] : ''); } elseif ($x > 0) { $w[] = $ones[$x]; }
        return implode(' ', $w);
    };
    $out = [];
    foreach ([1000000000 => 'billion', 1000000 => 'million', 1000 => 'thousand', 1 => ''] as $unit => $name) {
        if ($n >= $unit) { $out[] = trim($three(intdiv($n, $unit)) . ' ' . $name); $n %= $unit; }
    }
    return implode(' ', $out);
}

/** "Four hundred sixteen thousand one hundred nine Rwandan francs" (+ "and 50 cents"). */
function psl_amount_words(float $v): string
{
    $v = round(max(0, $v), 2); $whole = (int) floor($v); $cents = (int) round(($v - $whole) * 100);
    return ucfirst(psl_words($whole)) . ' Rwandan franc' . ($whole === 1 ? '' : 's') . ($cents ? ' and ' . $cents . ' cent' . ($cents === 1 ? '' : 's') : '');
}

/** Everything the payslip shows, from one payroll line (with employee_name, department_name joined). */
function psl_data(mysqli $conn, array $p): array
{
    $emp = sd_employee($conn, (int) $p['user_id']) ?: ['names' => $p['employee_name'] ?? '', 'position' => '—', 'department' => '—', 'branch' => '', 'code' => sd_emp_code((int) $p['user_id']), 'phone' => ''];
    $ps = ps_for_payslip($conn, $p);
    $earn = [
        ['Basic Salary', '', (float) $p['basic_salary']],
        ['Overtime Pay', round((int) $p['overtime_minutes'] / 60, 1) . ' hrs', (float) $p['overtime_pay']],
        ['Performance Bonus', $p['avg_performance_score'] !== null ? $p['avg_performance_score'] . '/100 average task score' : 'no scored tasks', (float) $p['performance_bonus']],
        ['Sales Commission', '', (float) $p['sales_commission']],
        ['Other Bonus', '', (float) $p['bonus']],
    ];
    $ded = [
        ['Attendance Deduction', (int) $p['absent_days'] . ' absent day' . ((int) $p['absent_days'] === 1 ? '' : 's'), (float) $p['attendance_deduction']],
        ['Other Deductions', '', (float) $p['deductions']],
    ];
    if ($ps['deduct']) {
        foreach ($ps['lines'] as $l) {
            if ($l[1] === 'employer') { continue; }
            $ded[] = [$l[0], (strpos((string) $l[4], '·') === false ? $l[4] . ' of ' : 'bands on ') . 'RWF ' . psl_money($l[2]), (float) $l[3]];
        }
    }
    $gross = round(array_sum(array_column($earn, 2)), 2);
    $totalDed = round(array_sum(array_column($ded, 2)), 2);
    return ['p' => $p, 'emp' => $emp, 'ps' => $ps, 'earn' => $earn, 'ded' => $ded, 'gross' => $gross, 'total_ded' => $totalDed,
        'net' => round((float) $p['net_salary'], 2), 'calc_net' => round($gross - $totalDed, 2)];
}

/** The PDF (inline, or a download when $download). */
function psl_output(mysqli $conn, array $p, bool $download = false): void
{
    $d = psl_data($conn, $p);
    $emp = $d['emp']; $ps = $d['ps'];
    $co = report_company();
    $month = date('F Y', strtotime((string) $p['pay_period']));
    $paid = $p['status'] === 'Paid';
    $num = psl_number((int) $p['id']);
    $stColor = $paid ? '#0FA968' : '#B8860B'; $stBg = $paid ? '#E1F7EE' : '#FDF3E3';

    // ---- official header, as on Sales Receipts ----
    $header = '<table width="100%" style="border-bottom:2px solid #1E2333; padding-bottom:6px;"><tr>
        <td style="width:60%; vertical-align:top;"><table cellpadding="0" cellspacing="0" width="100%">
            <tr><td><img src="' . $co['logo'] . '" style="height:70px; width:auto;"></td></tr>
            <tr><td style="padding-top:8px;"><span style="font-size:24px; font-weight:900; color:#000000; letter-spacing:0.5px;">' . psl_e($co['name']) . '</span><br>
                <span style="font-size:10px; font-weight:700; color:#1E2333;">TIN Number:' . psl_e($co['tin']) . '</span><br>
                <span style="font-size:10px; font-weight:700; color:#1E2333;">Website: ' . psl_e($co['website']) . '</span><br>
                <span style="font-size:10px; font-weight:700; color:#1E2333;">' . psl_e($co['address']) . '</span></td></tr></table></td>
        <td style="width:40%; text-align:right; vertical-align:top;">
            <span style="font-size:16px; font-weight:800; color:#1E2333; letter-spacing:1px;">PAYSLIP</span><br>
            <span style="font-size:10px; color:#1E2333; font-weight:700;">' . psl_e($month) . '</span><br>
            <span style="font-size:9px; color:#6B7280;">No. ' . psl_e($num) . '</span><br>
            <span style="font-size:8px; font-weight:700; color:' . $stColor . '; background:' . $stBg . '; padding:2px 8px;">' . psl_e($paid ? 'PAID' : 'DRAFT – NOT YET PAID') . '</span>
        </td></tr></table>';
    $footer = '<table width="100%" style="border-top:1px solid #E4E8F2; padding-top:4px;"><tr>
        <td style="width:40%; font-size:8px; color:#1E2333;">Generated by MY MOTIVE &middot; ' . date('d M Y, H:i') . '</td>
        <td style="width:30%; font-size:8px; color:#6B7280; text-align:center;">Confidential &middot; ' . psl_e($num) . '</td>
        <td style="width:30%; text-align:right; font-size:8px; color:#1E2333;">Page {PAGENO} of {nbpg}</td></tr></table>';

    $row = function (string $l, string $v) { return '<td class="l">' . psl_e($l) . '</td><td class="v">' . $v . '</td>'; };
    $from = date('01 M Y', strtotime((string) $p['pay_period'])); $to = date('t M Y', strtotime((string) $p['pay_period']));
    $h = '<style>
        body { font-family: sans-serif; color:#1E2333; font-size:10.5px; }
        .sec { font-size:10px; font-weight:800; text-transform:uppercase; letter-spacing:.5px; color:#1E2FE0; margin:10px 0 4px; }
        table.info { width:100%; border:1px solid #E4E8F2; border-collapse:collapse; font-size:10px; }
        table.info td { padding:4px 8px; border-bottom:1px solid #F0F2F7; }
        table.info td.l { color:#6B7280; width:17%; } table.info td.v { font-weight:700; width:33%; }
        table.amt { width:100%; border-collapse:collapse; font-size:10.5px; }
        table.amt th { text-align:left; font-size:9px; text-transform:uppercase; color:#000; border-bottom:1.5px solid #1E2333; padding:4px 6px; font-weight:800; background:#F5F7FC; }
        table.amt td { padding:4px 6px; border-bottom:1px solid #E4E8F2; }
        table.amt td.d { color:#6B7280; font-size:9.5px; }
        table.amt .r { text-align:right; white-space:nowrap; }
        table.amt tr.tot td { font-weight:800; border-top:1.5px solid #1E2333; border-bottom:none; background:#F5F7FC; }
        table.sum { width:100%; border-collapse:collapse; margin-top:10px; }
        table.sum td { padding:6px 10px; font-size:11px; border:1px solid #D8E0FA; }
        table.sum td.k { color:#6B7280; background:#F7F9FE; width:25%; } table.sum td.n { text-align:right; font-weight:800; width:25%; }
        .net { margin-top:8px; padding:7px 12px; background:#1E2FE0; color:#fff; }
        .net .a { font-size:20px; font-weight:900; }
        .words { font-size:9.5px; color:#1E2333; margin-top:4px; font-style:italic; }
        .note { font-size:8.5px; color:#6B7280; margin-top:4px; }
        table.sig { width:100%; margin-top:24px; border-collapse:separate; border-spacing:18px 0; } table.sig td { width:50%; font-size:9.5px; vertical-align:top; border-top:1px solid #1E2333; padding-top:4px; color:#6B7280; }
    </style>';

    // 1. employee details
    $h .= '<div class="sec">Employee details</div><table class="info">'
        . '<tr>' . $row('Employee', psl_e($emp['names'])) . $row('Staff ID', psl_e($emp['code'])) . '</tr>'
        . '<tr>' . $row('Position', psl_e($emp['position'] ?: '—')) . $row('Department', psl_e(($emp['department'] ?? '') ?: '—')) . '</tr>'
        . '<tr>' . $row('Branch', psl_e(($emp['branch'] ?? '') ?: '—')) . $row('Attendance', (int) $p['present_days'] . ' days present · ' . (int) $p['absent_days'] . ' absent') . '</tr>'
        . '<tr>' . $row('Pay period', psl_e($from . ' – ' . $to)) . $row('Payment date', $p['paid_at'] ? psl_e(date('d M Y', strtotime((string) $p['paid_at']))) : '<span style="color:#B8860B">Not yet paid</span>') . '</tr>'
        . '</table>';

    // 2. earnings, 3. deductions
    $table = function (string $title, array $lines, string $totalLabel, float $total) {
        $t = '<div class="sec">' . psl_e($title) . '</div><table class="amt"><tr><th style="width:42%">Description</th><th>Details</th><th class="r" style="width:24%">Amount (RWF)</th></tr>';
        foreach ($lines as [$l, $det, $v]) { $t .= '<tr><td>' . psl_e($l) . '</td><td class="d">' . psl_e($det) . '</td><td class="r">' . psl_money($v) . '</td></tr>'; }
        return $t . '<tr class="tot"><td>' . psl_e($totalLabel) . '</td><td></td><td class="r">' . psl_money($total) . '</td></tr></table>';
    };
    $h .= $table('Earnings', $d['earn'], 'Gross pay', $d['gross']);
    $h .= $table('Deductions', $d['ded'], 'Total deductions', $d['total_ded']);

    // 4. net pay
    $h .= '<table class="sum"><tr><td class="k">Gross pay</td><td class="n">RWF ' . psl_money($d['gross']) . '</td><td class="k">Total deductions</td><td class="n">RWF ' . psl_money($d['total_ded']) . '</td></tr></table>';
    $h .= '<div class="net"><table width="100%"><tr><td style="color:#fff; font-size:12px; font-weight:800;">NET PAY</td><td style="text-align:right; color:#fff;" class="a">RWF ' . psl_money($d['net']) . '</td></tr></table></div>';
    $h .= '<div class="words">In words: ' . psl_e(psl_amount_words($d['net'])) . '.</div>';
    if (abs($d['net'] - $d['calc_net']) > 0.01) {
        $h .= '<div class="note">The net pay is the amount recorded on the payroll (RWF ' . psl_money($d['net']) . '); the lines above add up to RWF ' . psl_money($d['calc_net']) . '. Please ask Payroll about the difference.</div>';
    }

    // 5. statutory contributions
    if ($ps['lines']) {
        // when the employee shares are deducted they are already listed under Deductions: only the employer's are listed here
        $shown = $ps['deduct'] ? array_filter($ps['lines'], function ($l) { return $l[1] === 'employer'; }) : $ps['lines'];
        $h .= '<div class="sec">' . ($ps['deduct'] ? 'Employer contributions (paid by RISE MOTIVE)' : 'Statutory contributions (PAYE and RSSB)') . '</div><table class="amt"><tr><th style="width:34%">Contribution</th><th>Rate · base (RWF)</th><th class="r" style="width:18%">Employee</th><th class="r" style="width:18%">Employer</th></tr>';
        foreach ($shown as $l) {
            $rate = strpos((string) $l[4], '·') === false ? (string) $l[4] : 'progressive bands';   // PAYE: the bands are long; the rule is in Tax Intelligence
            $h .= '<tr><td>' . psl_e($l[0]) . '</td><td class="d">' . psl_e($rate) . ' · ' . psl_money($l[2]) . '</td><td class="r">' . ($l[1] === 'employer' ? '—' : psl_money($l[3])) . '</td><td class="r">' . ($l[1] === 'employer' ? psl_money($l[3]) : '—') . '</td></tr>';
        }
        $h .= '<tr class="tot"><td>Total</td><td></td><td class="r">' . psl_money($ps['employee']) . '</td><td class="r">' . psl_money($ps['employer']) . '</td></tr></table>';   // the employee total is shown in both cases
        $h .= '<div class="note">' . ($ps['deduct'] ? 'The employee shares are included in the deductions above.' : 'For information: the employee shares are <b>not deducted</b> on this payslip.')
            . ' Employer contributions are paid by RISE MOTIVE and are never taken from the employee\'s pay.'
            . ($ps['stored'] ? '' : ' Calculated from the tax rules in force for this month (this payslip was made before PAYE / RSSB were recorded).')
            . ($ps['missing'] ? ' No approved rule yet for: ' . psl_e(implode(', ', $ps['missing'])) . '.' : '') . '</div>';
    }

    // 6. signatures and note
    $h .= '<div style="page-break-inside:avoid;"><table class="sig"><tr><td>Employee signature<br><b style="color:#1E2333">' . psl_e($emp['names']) . '</b></td><td>Authorized signature<br><b style="color:#1E2333">For ' . psl_e($co['name']) . '</b></td></tr></table>';
    $h .= '<div class="note" style="margin-top:16px;">This payslip was generated by MY MOTIVE from confirmed attendance, approved task performance and the payroll recorded for '
        . psl_e($month) . '. It is confidential and intended only for the employee named above. Questions: contact HR / Payroll.</div></div>';

    $tmp = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tmp)) { @mkdir($tmp, 0775, true); }
    $m = new \Mpdf\Mpdf(['format' => 'A4', 'margin_top' => 52, 'margin_bottom' => 16, 'margin_header' => 10, 'margin_footer' => 6, 'margin_left' => 15, 'margin_right' => 15, 'tempDir' => $tmp]);
    $m->SetTitle('Payslip ' . $num . ' - ' . $emp['names'] . ' - ' . $month);
    $m->SetAuthor($co['name']);
    if (!$paid) { $m->SetWatermarkText('DRAFT'); $m->showWatermarkText = true; $m->watermark_font = 'DejaVuSansCondensed'; $m->watermarkTextAlpha = 0.10; }
    $m->SetHTMLHeader($header);
    $m->SetHTMLFooter($footer);
    $m->WriteHTML($h);
    $file = 'Payslip-' . $num . '-' . preg_replace('/[^A-Za-z0-9]+/', '-', (string) $emp['names']) . '-' . date('Y-m', strtotime((string) $p['pay_period'])) . '.pdf';
    while (ob_get_level() > 0) { ob_end_clean(); }
    $m->Output($file, $download ? \Mpdf\Output\Destination::DOWNLOAD : \Mpdf\Output\Destination::INLINE);
    exit;
}