<?php
/**
 * NEW FILE: includes/lc_admission.php — RM LEARNING CENTRE ADMISSION LETTER on the reusable document template engine.
 *
 * Replaces the hard-coded letter: the layout is the active "Admission letter" template (Document Templates), the content is filled
 * automatically from the application, course, intake, branch, invoices / fees and Learning Centre settings, and staff may add
 * information before issuing. Issuing gives a number (LC-ADM-YYYY-NNNN) and freezes the letter; every later download (staff,
 * Customer Portal, tracking page) serves that same letter. Re-issuing (e.g. after a change of intake) supersedes the previous one.
 * The first download of an admitted applicant's letter issues it automatically when staff have not issued one yet.
 * CHANGED (batch 74, urgent): letters were only created at the first download, so an admitted applicant had nothing in
 * the Admin Portal, the generated-documents archive or "My documents", and the download failed when no Admission letter
 * template was active. Now: the letter is ISSUED at admission (and by the daily task for any admitted applicant still
 * without one); a missing active template is restored from the standard layout (logged); an application made with the
 * telephone of a Customer Portal customer is linked to that customer (the same rule as "add my application"), so the
 * letter shows in their portal; every failure is kept with its reason and shown to staff (lc_adm_problems).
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

/** NEW (batch 74): an active Admission letter template must exist; when none is active, the standard layout is restored (logged). */
function lc_adm_template_ensure(mysqli $conn, array $app): void
{
    de_ensure($conn);
    if (de_pick($conn, 'admission_letter', null, ['course' => (int) ($app['course_id'] ?? 0), 'branch' => (int) ($app['branch_id'] ?? 0)])) { return; }
    $s = json_encode(de_default_settings('admission_letter'), JSON_UNESCAPED_UNICODE); $name = 'Standard — RM Learning Centre admission letter (restored ' . date('d M Y') . ')'; $now = date('Y-m-d H:i:s');
    $st = mysqli_prepare($conn, "INSERT INTO doc_templates (doc_type, name, status, settings, version, is_default) VALUES ('admission_letter', ?, 'Active', ?, 1, 1)"); mysqli_stmt_bind_param($st, 'ss', $name, $s); mysqli_stmt_execute($st);
    $id = (int) mysqli_insert_id($conn);
    $v = mysqli_prepare($conn, 'INSERT INTO doc_template_versions (template_id, version, settings, activated_at) VALUES (?, 1, ?, ?)'); mysqli_stmt_bind_param($v, 'iss', $id, $s, $now); mysqli_stmt_execute($v);
    de_log($conn, null, $id, null, 'restored', 'No active Admission letter template: the standard layout was activated so that admitted applicants receive their letter.');
    error_log('Admission letter: no active template — standard template #' . $id . ' activated');
}

/** NEW (batch 74): links the application to the Customer Portal customer with the same telephone (one match only). */
function lc_adm_autolink(mysqli $conn, array $app): ?int
{
    if (!empty($app['customer_id'])) { return (int) $app['customer_id']; }
    $m = lc_customer_matches($conn, $app + ['email' => null]);
    if (count($m) !== 1) { return null; }
    lc_link_customer($conn, (int) $app['id'], (int) $m[0]['id'], 'linked automatically at admission: same telephone number');
    return (int) $m[0]['id'];
}

/** NEW (batch 74): the letter of an admitted applicant, issued now if missing. Returns [letter|null, error message]. */
function lc_adm_ensure(mysqli $conn, array $app, ?int $actor = null): array
{
    if ($app['status'] !== 'Accepted') { return [null, '']; }
    try { $d = lc_adm_current($conn, (int) $app['id']) ?: lc_adm_issue($conn, $app, $actor, '', 'auto'); lc_adm_problem($conn, (int) $app['id'], null); return [$d, '']; }
    catch (Throwable $e) { $m = $e->getMessage(); error_log('Admission letter ' . $app['ref'] . ': ' . $m); lc_adm_problem($conn, (int) $app['id'], $m); return [null, $m]; }
}

/** NEW (batch 74): last failure per application (shown to staff until the letter exists). */
function lc_adm_problem(mysqli $conn, int $appId, ?string $msg): void
{
    try {
        mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS lc_adm_problems (application_id INT(11) NOT NULL, message VARCHAR(500) NOT NULL, at DATETIME NOT NULL, PRIMARY KEY (application_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        if ($msg === null) { mysqli_query($conn, "DELETE FROM lc_adm_problems WHERE application_id = $appId"); return; }
        $m = mb_substr($msg, 0, 500); $now = date('Y-m-d H:i:s');
        $s = mysqli_prepare($conn, 'REPLACE INTO lc_adm_problems (application_id, message, at) VALUES (?, ?, ?)'); mysqli_stmt_bind_param($s, 'iss', $appId, $m, $now); mysqli_stmt_execute($s);
    } catch (Throwable $e) { }
}
function lc_adm_problems(mysqli $conn): array
{
    try { return mysqli_fetch_all(mysqli_query($conn, 'SELECT p.*, a.ref, a.full_name FROM lc_adm_problems p JOIN lc_applications a ON a.id = p.application_id ORDER BY p.at DESC'), MYSQLI_ASSOC); } catch (Throwable $e) { return []; }
}

/** NEW (batch 74): every admitted applicant gets a letter (old records included). Returns ['issued' => n, 'failed' => n]. */
function lc_adm_sweep(mysqli $conn): array
{
    de_ensure($conn); $n = ['issued' => 0, 'failed' => 0, 'linked' => 0];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM lc_applications WHERE status = 'Accepted' AND id NOT IN (SELECT subject_id FROM doc_issues WHERE doc_type = 'admission_letter' AND subject_type = 'lc_application' AND status = 'Issued') ORDER BY id LIMIT 300"), MYSQLI_NUM) as [$id]) {
        $a = lc_application($conn, (int) $id); if (!$a) { continue; }
        if (empty($a['customer_id']) && lc_adm_autolink($conn, $a)) { $n['linked']++; $a = lc_application($conn, (int) $id); }
        [$d] = lc_adm_ensure($conn, $a); $d ? $n['issued']++ : $n['failed']++;
    }
    return $n;
}

/** Issue (or re-issue) the letter with the information added by staff. The previous one becomes "Superseded". */
function lc_adm_issue(mysqli $conn, array $app, ?int $actor, string $customText = '', string $source = 'manual'): array
{
    if ($app['status'] !== 'Accepted') { throw new RuntimeException('The admission letter exists only for admitted applicants (status Accepted).'); }
    de_ensure($conn);
    lc_adm_template_ensure($conn, $app); // NEW (batch 74)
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
    lc_adm_problem($conn, (int) $app['id'], null);
    return $d;
}

/** Download / open the letter (issues it automatically the first time). */
function lc_adm_output(mysqli $conn, array $app, ?int $actor, bool $download = false): void
{
    $d = lc_adm_current($conn, (int) $app['id']) ?: lc_adm_issue($conn, $app, $actor, '', 'auto');
    if (empty($d['html'])) { throw new RuntimeException('The admission letter ' . ($d['number'] ?? '') . ' has no content: re-issue it from the application.'); }
    de_log($conn, (int) $d['id'], null, $actor, 'downloaded', '');
    de_pdf($d['d']['settings'], (string) $d['html'], 'admission-' . preg_replace('/[^A-Za-z0-9-]/', '', (string) $app['ref']), $download);
}