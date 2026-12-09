<?php
/**
 * NEW FILE: includes/lc_admission.php — RM LEARNING CENTRE ADMISSION LETTER on the reusable document template engine.
 *
 * Replaces the hard-coded letter: the layout is the active "Admission letter" template (Document Templates), the content is filled
 * automatically from the application, course, intake, branch, invoices / fees and Learning Centre settings, and staff may add
 * information before issuing. Issuing gives a number (LC-ADM-YYYY-NNNN) and freezes the letter; every later download (staff,
 * Customer Portal, tracking page) serves that same letter. Re-issuing (e.g. after a change of intake) supersedes the previous one.
 * The first download of an admitted applicant's letter issues it automatically when staff have not issued one yet.
 */
require_once __DIR__ . '/doc_engine.php';
require_once __DIR__ . '/lc_finance.php';

/** The values and blocks of an admission letter, from the records. */
function lc_adm_data(mysqli $conn, array $app): array
{
    $course = lc_course($conn, (int) $app['course_id']) ?: [];
    $intake = $app['intake_id'] ? (lc_intakes($conn, (int) $app['course_id'])[(int) $app['intake_id']] ?? null) : null;
    $dur = !empty($course['duration_value']) ? (int) $course['duration_value'] . ' ' . ($course['duration_unit'] ?? 'weeks') : '—';
    $inv = array_values(array_filter(lc_invoices_for($conn, (int) $app['id']), function ($i) { return !$i['cancelled']; }));
    $rows = []; $sum = [];
    foreach ($inv as $i) {
        $rows[] = [$i['number'], lc_money($i['total']), lc_money($i['paid']), lc_money($i['balance']), implode('; ', array_map(function ($t) { return date('d M Y', strtotime($t['due_date'])) . ': ' . lc_money($t['amount']); }, $i['installments'] ?? []))];
    }
    if ($inv) {
        $fees = de_table(['Invoice', 'Amount', 'Paid', 'Balance', 'Payment plan'], $rows);
        $sum[] = 'Invoiced ' . lc_money(array_sum(array_column($inv, 'total'))) . ', balance ' . lc_money(array_sum(array_column($inv, 'balance')));
    } else {
        $f = lc_intake_fees($course, $intake);
        $fr = [['Tuition', lc_money($f['course'])]];
        if ($f['registration'] > 0) { $fr[] = ['Registration fee', lc_money($f['registration'])]; }
        if ($f['exam'] > 0) { $fr[] = ['Examination fee', lc_money($f['exam'])]; }
        $fees = de_table(['Fee', 'Amount'], $fr) . '<p><i>Your invoice will follow.</i></p>';
        $sum[] = implode(' · ', array_map(function ($r) { return $r[0] . ' ' . $r[1]; }, $fr));
    }
    $modes = $app['mode'] ?: ($intake['modes'] ?? ($course['modes'] ?? ''));
    $v = [
        'student_name' => (string) $app['full_name'], 'student_id' => $app['customer_id'] ? lc_customer_id_label($conn, (int) $app['customer_id']) : 'given at registration',
        'application_ref' => (string) $app['ref'], 'centre_name' => (string) lc_setting($conn, 'title'), 'course_name' => (string) ($course['title'] ?? ''), 'course_code' => (string) ($course['code'] ?? ''),
        'intake' => (string) ($intake['name'] ?? '—'), 'branch' => lc_branch_name($conn, $app['branch_id'] ? (int) $app['branch_id'] : null),
        'admission_date' => date('d F Y', strtotime($app['decided_at'] ?: 'now')), 'duration' => $dur,
        'start_date' => $intake ? date('l d F Y', strtotime($intake['start_date'])) : '—', 'end_date' => $intake && $intake['end_date'] ? date('d F Y', strtotime($intake['end_date'])) : '—',
        'training_mode' => $modes !== '' ? str_replace(',', ', ', $modes) : '—', 'schedule' => (string) ($intake['notes'] ?? '') !== '' ? (string) $intake['notes'] : 'communicated before the start',
        'fees_summary' => implode('; ', $sum), 'payment_terms' => (string) ($course['payment_terms'] ?? ''), 'instructions' => $app['offer_note'] ? 'Instructions: ' . $app['offer_note'] : '',
        'admission_text' => (string) lc_setting($conn, 'admission_letter'), 'accept_link' => lc_track_url($conn, $app['ref']),
        'accreditation' => lc_setting($conn, 'accreditation_verified') === '1' ? (string) lc_setting($conn, 'accreditation_note') : '',
        'organization' => 'RISE MOTIVE Ltd', 'signatory' => (string) lc_setting($conn, 'cert_signatory'), 'custom_text' => '',
    ];
    return [$v, ['fees_table' => $fees]];
}

/** The current (issued) admission letter of an application, or null. */
function lc_adm_current(mysqli $conn, int $appId): ?array
{
    de_ensure($conn);
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM doc_issues WHERE doc_type = 'admission_letter' AND subject_type = 'lc_application' AND subject_id = $appId AND status = 'Issued' ORDER BY id DESC LIMIT 1"));
    return $r ? de_get($conn, (int) $r[0]) : null;
}

/** Issue (or re-issue) the letter with the information added by staff. The previous one becomes "Superseded". */
function lc_adm_issue(mysqli $conn, array $app, ?int $actor, string $customText = '', string $source = 'manual'): array
{
    if ($app['status'] !== 'Accepted') { throw new RuntimeException('The admission letter exists only for admitted applicants (status Accepted).'); }
    de_ensure($conn);
    [$v, $blocks] = lc_adm_data($conn, $app);
    $v['custom_text'] = mb_substr(trim($customText), 0, 1500);
    $prev = lc_adm_current($conn, (int) $app['id']);
    $id = de_create($conn, 'admission_letter', 'lc_application', (int) $app['id'], 'Admission letter — ' . $app['ref'], $v['intake'], $v, $blocks, 'Issued', $source, $actor,
        ['lc_application', (int) $app['id'], substr((string) $app['ref'], 0, 10)], null,
        ['course' => (int) ($app['course_id'] ?? 0), 'branch' => (int) ($app['branch_id'] ?? 0)]); // NEW (Task 4): the template assigned to the course / branch, if any
    $d = de_get($conn, $id);
    if ($prev) {
        mysqli_query($conn, "UPDATE doc_issues SET status = 'Superseded', note = '" . mysqli_real_escape_string($conn, 'Replaced by ' . $d['number']) . "' WHERE id = " . (int) $prev['id']);
        de_log($conn, (int) $prev['id'], null, $actor, 'superseded', 'by ' . $d['number']);
    }
    if (function_exists('lc_audit')) { lc_audit($conn, 'admission_letter_issued', 'application', (int) $app['id'], ['number' => $d['number'], 'replaces' => $prev['number'] ?? null]); }
    return $d;
}

/** Download / open the letter (issues it automatically the first time). */
function lc_adm_output(mysqli $conn, array $app, ?int $actor, bool $download = false): void
{
    $d = lc_adm_current($conn, (int) $app['id']) ?: lc_adm_issue($conn, $app, $actor, '', 'auto');
    de_log($conn, (int) $d['id'], null, $actor, 'downloaded', '');
    de_pdf($d['d']['settings'], (string) $d['html'], 'admission-' . preg_replace('/[^A-Za-z0-9-]/', '', (string) $app['ref']), $download);
}