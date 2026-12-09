<?php
/**
 * NEW FILE: includes/dl_forms.php — DELEGATION REQUIREMENTS / CUSTOMER INFORMATION FORMS (Task 2).
 *
 * Builder   Per service (RM Offering), management builds the form an employee fills when delegating it to an RM Tasker:
 *           short / long text, number, date, dropdown, multiple selection, radio, checkbox, phone (country-aware), email,
 *           location (Rwanda province / district / sector / cell / village), file upload (JPG, JPEG, PNG, PDF),
 *           ID / document upload (type, number, file), and section headings. Each field: name, instructions, mandatory,
 *           default value, min/max characters, min/max value, options, allowed file types, maximum size, validation rule,
 *           display order — and an optional condition: "show only when <earlier question> is <one of these answers>".
 *           Conditions can chain (a field under a hidden field is hidden too). Nothing is specific to one service.
 * Answers   Saved with the delegation (dl_form_answers), with a copy of each question's wording, so later changes to the
 *           form never change what was given. Files go to the delegation's files (kind "info"). Hidden fields are not
 *           required and their answers are not kept. Every save is in the delegation history.
 * Access    The assigned RM Tasker (portal), the employee who delegated, and every employee allowed to see delegations
 *           (including whoever takes the task over) see the same information and documents. On reassignment the
 *           answers and documents are copied to the new delegation; the previous Tasker no longer sees them.
 */
require_once __DIR__ . '/dl_helpers.php';
require_once __DIR__ . '/customer_profile.php';

const DLF_TYPES = ['text' => 'Short text', 'textarea' => 'Long text', 'number' => 'Number', 'date' => 'Date', 'select' => 'Dropdown (one option)',
    'multiselect' => 'Multiple selection', 'radio' => 'Radio buttons', 'checkbox' => 'Checkbox (Yes / No, confirmation)', 'phone' => 'Phone number',
    'email' => 'Email', 'location' => 'Location (province → village)', 'file' => 'File upload', 'id_document' => 'ID / document upload', 'heading' => 'Section heading (no answer)'];
const DLF_CHOICE_TYPES = ['select', 'multiselect', 'radio', 'checkbox'];
const DLF_VALIDATIONS = ['none' => 'None', 'letters' => 'Letters, spaces, hyphens only', 'digits' => 'Digits only', 'national_id' => 'Rwandan National ID (16 digits)',
    'tin' => 'TIN (9 digits)', 'passport' => 'Passport number (6–12 letters / digits)', 'plate' => 'Rwandan vehicle plate (e.g. RAB 123 C)', 'regex' => 'Custom pattern (advanced)'];
const DLF_DOC_TYPES = ['National ID', 'Passport', 'Driving licence', 'Birth certificate', 'Refugee ID', 'Residence permit', 'Company registration (RDB) certificate',
    'Cooperative certificate', 'Land title', 'Vehicle registration (yellow card)', 'Power of attorney', 'Other document'];
const DLF_FILE_EXT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];
const DLF_DEFAULT_TOKENS = ['{customer_name}' => 'customer name', '{customer_phone}' => 'customer phone', '{customer_email}' => 'customer email', '{today}' => "today's date"];
const DLF_CLOSED = ['Completed', 'Verified', 'Closed', 'Cancelled', 'Reassigned', 'Rejected'];

function dlf_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function dlf_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM dl_form_answers LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if ($ok) { return; }
    foreach ([
        "CREATE TABLE IF NOT EXISTS dl_form_fields (id INT(11) NOT NULL AUTO_INCREMENT, product_id INT(11) NOT NULL, fkey VARCHAR(40) NOT NULL, label VARCHAR(200) NOT NULL,
            type VARCHAR(16) NOT NULL, help VARCHAR(500) NULL, required TINYINT(1) NOT NULL DEFAULT 0, default_value VARCHAR(255) NULL, min_len INT NULL, max_len INT NULL,
            min_num DECIMAL(15,3) NULL, max_num DECIMAL(15,3) NULL, options TEXT NULL, file_types VARCHAR(60) NULL, max_mb DECIMAL(5,1) NULL, validation VARCHAR(16) NOT NULL DEFAULT 'none',
            pattern VARCHAR(200) NULL, show_if_key VARCHAR(40) NULL, show_if_values TEXT NULL, sort_order INT NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'Active',
            created_by INT(11) NULL, created_at DATETIME NOT NULL, updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY prod (product_id, status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS dl_form_answers (id INT(11) NOT NULL AUTO_INCREMENT, delegation_id INT(11) NOT NULL, field_id INT(11) NULL, fkey VARCHAR(40) NOT NULL, label VARCHAR(200) NOT NULL,
            type VARCHAR(16) NOT NULL, sort_order INT NOT NULL DEFAULT 0, value TEXT NULL, file_id INT(11) NULL, doc_type VARCHAR(60) NULL, doc_number VARCHAR(60) NULL,
            created_by INT(11) NULL, created_at DATETIME NOT NULL, updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY d (delegation_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ] as $q) { try { mysqli_query($conn, $q); } catch (Throwable $e) { error_log('dlf_ensure: ' . $e->getMessage()); } }
}

/** The fields of a service's form, in display order. */
function dlf_fields(mysqli $conn, int $productId, bool $activeOnly = true): array
{
    dlf_ensure($conn);
    $rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM dl_form_fields WHERE product_id = ' . $productId . ($activeOnly ? " AND status = 'Active'" : '') . ' ORDER BY sort_order, id'), MYSQLI_ASSOC);
    foreach ($rows as &$r) { $r['opts'] = dlf_lines($r['options']); $r['show_vals'] = dlf_lines($r['show_if_values']); }
    return $rows;
}

function dlf_lines(?string $s): array { return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $s)), 'strlen')); }

function dlf_options(array $f): array { return $f['type'] === 'checkbox' ? ['Yes', 'No'] : $f['opts']; }

/** Which fields are shown, given the answers (conditions are checked in display order; a hidden parent hides its children). */
function dlf_visible(array $fields, array $values): array
{
    $vis = []; $byKey = [];
    foreach ($fields as $f) { $byKey[$f['fkey']] = $f; }
    foreach ($fields as $f) {
        $k = $f['fkey'];
        if (!$f['show_if_key']) { $vis[$k] = true; continue; }
        $pk = $f['show_if_key'];
        if (empty($vis[$pk])) { $vis[$k] = false; continue; }
        $pv = $values[$pk] ?? null;
        $pv = is_array($pv) ? $pv : ($pv === null || $pv === '' ? [] : [(string) $pv]);
        $vis[$k] = (bool) array_intersect($pv, $f['show_vals']);
    }
    return $vis;
}

/** Default values, with {customer_name}, {customer_phone}, {customer_email}, {today}. */
function dlf_defaults(array $fields, ?array $customer): array
{
    $tok = ['{customer_name}' => (string) ($customer['name'] ?? ''), '{customer_phone}' => (string) ($customer['phone'] ?? ''), '{customer_email}' => (string) ($customer['email'] ?? ''), '{today}' => date('Y-m-d')];
    $out = [];
    foreach ($fields as $f) {
        if ($f['default_value'] === null || $f['default_value'] === '') { continue; }
        $v = strtr((string) $f['default_value'], $tok);
        $out[$f['fkey']] = $f['type'] === 'multiselect' ? dlf_lines(str_replace(',', "\n", $v)) : $v;
    }
    return $out;
}

/** Answers already given for a delegation: [fkey => row]. */
function dlf_answers(mysqli $conn, int $did): array
{
    dlf_ensure($conn);
    $out = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT a.*, f.name AS file_name FROM dl_form_answers a LEFT JOIN dl_files f ON f.id = a.file_id WHERE a.delegation_id = ' . $did . ' ORDER BY a.sort_order, a.id'), MYSQLI_ASSOC) as $a) {
        $a['val'] = $a['type'] === 'multiselect' ? (json_decode((string) $a['value'], true) ?: []) : $a['value'];
        $out[$a['fkey']] = $a;
    }
    return $out;
}

function dlf_answer_values(array $answers): array { $v = []; foreach ($answers as $k => $a) { $v[$k] = $a['val']; } return $v; }

/** Checks one text value against the field's rule. */
function dlf_rule_error(array $f, string $v): ?string
{
    $lbl = '"' . $f['label'] . '"';
    $len = mb_strlen($v);
    if ($f['min_len'] !== null && $f['min_len'] !== '' && $len < (int) $f['min_len']) { return $lbl . ' needs at least ' . (int) $f['min_len'] . ' characters.'; }
    if ($f['max_len'] !== null && $f['max_len'] !== '' && $len > (int) $f['max_len']) { return $lbl . ' allows at most ' . (int) $f['max_len'] . ' characters.'; }
    switch ($f['validation']) {
        case 'letters': return preg_match("/^[\\p{L} '\\-.]+$/u", $v) ? null : $lbl . ' may contain letters, spaces and hyphens only.';
        case 'digits': return preg_match('/^\d+$/', $v) ? null : $lbl . ' may contain digits only.';
        case 'national_id': return preg_match('/^\d{16}$/', preg_replace('/\s+/', '', $v)) ? null : $lbl . ' must be a 16-digit Rwandan National ID number.';
        case 'tin': return preg_match('/^\d{9}$/', preg_replace('/\s+/', '', $v)) ? null : $lbl . ' must be a 9-digit TIN.';
        case 'passport': return preg_match('/^[A-Za-z0-9]{6,12}$/', $v) ? null : $lbl . ' must be a passport number of 6 to 12 letters or digits.';
        case 'plate': return preg_match('/^R[A-Z]{2}\s?\d{3}\s?[A-Z]$/i', trim($v)) ? null : $lbl . ' must be a Rwandan plate such as RAB 123 C.';
        case 'regex':
            $p = (string) $f['pattern'];
            if ($p === '') { return null; }
            $ok = @preg_match('~^(?:' . str_replace('~', '\~', $p) . ')$~u', $v);
            return $ok === 1 ? null : ($ok === false ? null : $lbl . ' is not in the expected format.');
    }
    return null;
}

/**
 * Reads and checks the answers posted as dlf[<fkey>] (+ dlf_phone_cc, dlf_doc_type, dlf_doc_no, dlf_loc_*, files dlf_file_<fkey>).
 * $existing: answers already saved (a file need not be uploaded again). Returns [values, errors, pendingFiles, docMeta].
 */
function dlf_collect(array $fields, array $post, array $files, array $existing = []): array
{
    $raw = (array) ($post['dlf'] ?? []);
    $values = []; $errors = []; $pending = []; $doc = [];
    // first pass: the raw values (needed for conditions)
    foreach ($fields as $f) {
        $k = $f['fkey'];
        switch ($f['type']) {
            case 'heading': break;
            case 'multiselect': $values[$k] = array_values(array_intersect(array_map('strval', (array) ($raw[$k] ?? [])), $f['opts'])); break;
            case 'location':
                $parts = [];
                foreach (['p', 'd', 's', 'c', 'v'] as $lv) { $x = mb_substr(trim((string) ($post['dlf_loc_' . $lv][$k] ?? '')), 0, 80); if ($x !== '') { $parts[] = $x; } }
                $extra = mb_substr(trim((string) ($post['dlf_loc_x'][$k] ?? '')), 0, 200);
                $values[$k] = $parts ? implode(' / ', $parts) . ($extra !== '' ? ' — ' . $extra : '') : ($extra !== '' ? $extra : '');
                break;
            default: $values[$k] = mb_substr(trim((string) ($raw[$k] ?? '')), 0, 5000);
        }
    }
    $vis = dlf_visible($fields, $values);
    foreach ($fields as $f) {
        $k = $f['fkey']; $lbl = '"' . $f['label'] . '"';
        if ($f['type'] === 'heading') { continue; }
        if (empty($vis[$k])) { unset($values[$k]); continue; }
        $v = $values[$k] ?? '';
        $req = (int) $f['required'] === 1;
        if (in_array($f['type'], ['file', 'id_document'], true)) {
            $up = $files['dlf_file_' . $k] ?? null;
            $has = $up && ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if ($f['type'] === 'id_document') {
                $dt = (string) ($post['dlf_doc_type'][$k] ?? ''); $dn = mb_substr(trim((string) ($post['dlf_doc_no'][$k] ?? '')), 0, 60);
                $allowedDocs = $f['opts'] ?: DLF_DOC_TYPES;
                if ($dt !== '' && !in_array($dt, $allowedDocs, true)) { $dt = ''; }
                if ($req && $dt === '') { $errors[] = $lbl . ': choose the type of document.'; }
                if ($dn !== '' && $f['validation'] !== 'none' && ($e = dlf_rule_error($f, $dn))) { $errors[] = $e; }
                $doc[$k] = [$dt ?: null, $dn ?: null];
                $values[$k] = trim($dt . ($dn !== '' ? ' ' . $dn : ''));
            }
            if ($has) {
                $ext = strtolower(pathinfo((string) $up['name'], PATHINFO_EXTENSION));
                $allowed = array_filter(array_map('trim', explode(',', strtolower((string) ($f['file_types'] ?: 'jpg,jpeg,png,pdf')))));
                $maxMb = (float) ($f['max_mb'] ?: 5);
                if (!in_array($ext, $allowed, true) || !isset(DLF_FILE_EXT[$ext])) { $errors[] = $lbl . ': only ' . strtoupper(implode(', ', $allowed)) . ' files are accepted.'; }
                elseif ((int) $up['size'] > $maxMb * 1048576) { $errors[] = $lbl . ': the file is larger than ' . rtrim(rtrim(number_format($maxMb, 1), '0'), '.') . ' MB.'; }
                elseif (($up['error'] ?? 0) !== UPLOAD_ERR_OK) { $errors[] = $lbl . ': the file could not be uploaded.'; }
                else { $pending[$k] = $up; }
            } elseif ($req && empty($existing[$k]['file_id'])) { $errors[] = $lbl . ': attach the file.'; }
            continue;
        }
        if ($f['type'] === 'multiselect') {
            if ($req && !$v) { $errors[] = $lbl . ': choose at least one option.'; }
            continue;
        }
        if ($v === '' || $v === null) { if ($req) { $errors[] = $lbl . ' is required.'; } continue; }
        switch ($f['type']) {
            case 'number':
                if (!is_numeric(str_replace(',', '', $v))) { $errors[] = $lbl . ' must be a number.'; break; }
                $n = (float) str_replace(',', '', $v); $values[$k] = (string) $n;
                if ($f['min_num'] !== null && $f['min_num'] !== '' && $n < (float) $f['min_num']) { $errors[] = $lbl . ' must be at least ' . rtrim(rtrim(number_format((float) $f['min_num'], 3, '.', ''), '0'), '.') . '.'; }
                if ($f['max_num'] !== null && $f['max_num'] !== '' && $n > (float) $f['max_num']) { $errors[] = $lbl . ' must be at most ' . rtrim(rtrim(number_format((float) $f['max_num'], 3, '.', ''), '0'), '.') . '.'; }
                break;
            case 'date':
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) { $errors[] = $lbl . ' must be a date.'; break; }
                if ($f['min_num'] !== null && $f['min_num'] !== '' && $v < date('Y-m-d', strtotime(((int) $f['min_num'] >= 0 ? '+' : '') . (int) $f['min_num'] . ' days'))) { $errors[] = $lbl . ' is too early.'; }
                if ($f['max_num'] !== null && $f['max_num'] !== '' && $v > date('Y-m-d', strtotime(((int) $f['max_num'] >= 0 ? '+' : '') . (int) $f['max_num'] . ' days'))) { $errors[] = $lbl . ' is too late.'; }
                break;
            case 'select': case 'radio': case 'checkbox':
                if (!in_array($v, dlf_options($f), true)) { $errors[] = $lbl . ': choose one of the options.'; }
                if ($f['type'] === 'checkbox' && $req && $v !== 'Yes') { $errors[] = $lbl . ' must be confirmed.'; }
                break;
            case 'email':
                if (!filter_var($v, FILTER_VALIDATE_EMAIL)) { $errors[] = $lbl . ' is not a valid email address.'; }
                break;
            case 'phone':
                $cc = strtoupper((string) ($post['dlf_phone_cc'][$k] ?? 'RW')); if (!isset(CP_COUNTRIES[$cc])) { $cc = 'RW'; }
                [$pv, $pe] = cp_phone($cc, $v, (string) ($post['dlf_phone_other'][$k] ?? ''));
                if ($pe) { $errors[] = $lbl . ': ' . $pe; } else { $values[$k] = $pv; }
                break;
            default:
                if ($e = dlf_rule_error($f, $v)) { $errors[] = $e; }
        }
    }
    return [$values, $errors, $pending, $doc];
}

/** Saves the answers of a delegation (replacing the previous ones). Returns the labels that changed. */
function dlf_save(mysqli $conn, int $did, array $fields, array $values, array $pending, array $doc, int $uid, ?int $partyId = null): array
{
    dlf_ensure($conn);
    require_once __DIR__ . '/evidence_store.php';
    $old = dlf_answers($conn, $did); $now = date('Y-m-d H:i:s'); $changed = [];
    $types = []; foreach (DLF_FILE_EXT as $ext => $mime) { $types[$mime] = $ext === 'jpeg' ? 'jpg' : $ext; }
    $keep = [];
    foreach ($fields as $f) {
        $k = $f['fkey'];
        if ($f['type'] === 'heading' || !array_key_exists($k, $values)) { continue; }
        $keep[] = $k;
        $fileId = $old[$k]['file_id'] ?? null;
        if (isset($pending[$k])) {
            $ref = evidence_save($conn, $pending[$k], $uid ?: null, $types, (int) round(((float) ($f['max_mb'] ?: 5)) * 1048576));
            if ($ref) {
                $nm = mb_substr($f['label'] . ' - ' . basename((string) $pending[$k]['name']), 0, 200); $kind = 'info'; $u = $uid ?: null;
                $s = mysqli_prepare($conn, 'INSERT INTO dl_files (delegation_id, kind, ref, name, user_id, party_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
                mysqli_stmt_bind_param($s, 'isssiis', $did, $kind, $ref, $nm, $u, $partyId, $now); mysqli_stmt_execute($s);
                $fileId = (int) mysqli_insert_id($conn);
            }
        }
        $val = is_array($values[$k]) ? json_encode(array_values($values[$k]), JSON_UNESCAPED_UNICODE) : (string) $values[$k];
        [$dt, $dn] = $doc[$k] ?? [null, null];
        $o = $old[$k] ?? null;
        if (($val === '' || $val === '[]') && !$fileId) {   // nothing given for an optional question: nothing kept
            if ($o) { mysqli_query($conn, 'DELETE FROM dl_form_answers WHERE id = ' . (int) $o['id']); $changed[] = $f['label'] . ' (cleared)'; }
            continue;
        }
        if (!$o || (string) $o['value'] !== $val || (int) ($o['file_id'] ?? 0) !== (int) $fileId) { $changed[] = $f['label']; }
        if ($o) {
            $s = mysqli_prepare($conn, 'UPDATE dl_form_answers SET field_id = ?, label = ?, type = ?, sort_order = ?, value = ?, file_id = ?, doc_type = ?, doc_number = ?, updated_by = ?, updated_at = ? WHERE id = ?');
            $fid = (int) $f['id']; $so = (int) $f['sort_order']; $oid = (int) $o['id'];
            mysqli_stmt_bind_param($s, 'issisissisi', $fid, $f['label'], $f['type'], $so, $val, $fileId, $dt, $dn, $uid, $now, $oid);
        } else {
            $s = mysqli_prepare($conn, 'INSERT INTO dl_form_answers (delegation_id, field_id, fkey, label, type, sort_order, value, file_id, doc_type, doc_number, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $fid = (int) $f['id']; $so = (int) $f['sort_order'];
            mysqli_stmt_bind_param($s, 'iisssisissis', $did, $fid, $k, $f['label'], $f['type'], $so, $val, $fileId, $dt, $dn, $uid, $now);
        }
        mysqli_stmt_execute($s);
    }
    // answers to questions now hidden (the condition changed) are removed; questions no longer on the form are kept as given
    $fieldKeys = array_column($fields, 'fkey');
    foreach ($old as $k => $o) {
        if (in_array($k, $fieldKeys, true) && !in_array($k, $keep, true)) { mysqli_query($conn, 'DELETE FROM dl_form_answers WHERE id = ' . (int) $o['id']); $changed[] = $o['label'] . ' (removed: no longer applies)'; }
    }
    return $changed;
}

/** Required questions still unanswered for a delegation (shown + required + empty). */
function dlf_missing(mysqli $conn, int $did, int $productId): array
{
    $fields = dlf_fields($conn, $productId);
    if (!$fields) { return []; }
    $ans = dlf_answers($conn, $did); $vals = dlf_answer_values($ans); $vis = dlf_visible($fields, $vals); $miss = [];
    foreach ($fields as $f) {
        if ($f['type'] === 'heading' || !(int) $f['required'] || empty($vis[$f['fkey']])) { continue; }
        $a = $ans[$f['fkey']] ?? null;
        $empty = !$a || (in_array($f['type'], ['file', 'id_document'], true) ? empty($a['file_id']) : ($a['val'] === '' || $a['val'] === [] || $a['val'] === null));
        if ($empty) { $miss[] = $f['label']; }
    }
    return $miss;
}

/** On reassignment: the new delegation gets the same answers and documents. */
function dlf_copy(mysqli $conn, int $from, int $to): void
{
    dlf_ensure($conn);
    $map = []; $have = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, ref FROM dl_files WHERE delegation_id = $to AND kind = 'info'"), MYSQLI_ASSOC) as $f) { $have[$f['ref']] = (int) $f['id']; }
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM dl_files WHERE delegation_id = $from AND kind = 'info'"), MYSQLI_ASSOC) as $f) {
        if (isset($have[$f['ref']])) { $map[(int) $f['id']] = $have[$f['ref']]; continue; }   // the reassignment already copied the file
        $s = mysqli_prepare($conn, 'INSERT INTO dl_files (delegation_id, kind, ref, name, user_id, party_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'isssiis', $to, $f['kind'], $f['ref'], $f['name'], $f['user_id'], $f['party_id'], $f['created_at']); mysqli_stmt_execute($s);
        $map[(int) $f['id']] = (int) mysqli_insert_id($conn);
    }
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM dl_form_answers WHERE delegation_id = $from"), MYSQLI_ASSOC) as $a) {
        $fid = $a['file_id'] ? ($map[(int) $a['file_id']] ?? null) : null;
        $s = mysqli_prepare($conn, 'INSERT INTO dl_form_answers (delegation_id, field_id, fkey, label, type, sort_order, value, file_id, doc_type, doc_number, created_by, created_at, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'iisssisissisis', $to, $a['field_id'], $a['fkey'], $a['label'], $a['type'], $a['sort_order'], $a['value'], $fid, $a['doc_type'], $a['doc_number'], $a['created_by'], $a['created_at'], $a['updated_by'], $a['updated_at']);
        mysqli_stmt_execute($s);
    }
}

/** Read-only view of the answers. $fileUrl: fn(fileId) => URL. */
function dlf_render_answers(array $answers, callable $fileUrl, array $fields = []): string
{
    if (!$answers) { return '<div class="small text-muted">No customer information has been given yet.</div>'; }
    $heads = []; foreach ($fields as $f) { if ($f['type'] === 'heading') { $heads[(int) $f['sort_order']][] = $f['label']; } }
    $h = '<table class="table table-sm small mb-0" data-no-export>'; $shown = [];
    foreach ($answers as $a) {
        foreach ($heads as $so => $labels) { if ($so <= (int) $a['sort_order'] && !isset($shown[$so])) { $shown[$so] = 1; foreach ($labels as $l) { $h .= '<tr><td colspan="2" class="fw-semibold pt-2" style="color:#1E2FE0">' . dlf_e($l) . '</td></tr>'; } } }
        $v = $a['val'];
        $txt = is_array($v) ? implode(', ', $v) : (string) $v;
        if ($a['type'] === 'phone' && $txt !== '') { $txt = '<a href="tel:' . dlf_e($txt) . '">' . dlf_e($txt) . '</a>'; }
        elseif ($a['type'] === 'email' && $txt !== '') { $txt = '<a href="mailto:' . dlf_e($txt) . '">' . dlf_e($txt) . '</a>'; }
        elseif ($a['type'] === 'textarea') { $txt = nl2br(dlf_e($txt)); }
        else { $txt = dlf_e($txt); }
        if ($a['file_id']) { $txt .= ($txt !== '' ? '<br>' : '') . '<a href="' . dlf_e($fileUrl((int) $a['file_id'])) . '" target="_blank"><i class="bi bi-paperclip"></i> ' . dlf_e($a['file_name'] ?: 'document') . '</a>'; }
        $h .= '<tr><td class="text-muted" style="width:38%">' . dlf_e($a['label']) . '</td><td>' . ($txt !== '' ? $txt : '—') . '</td></tr>';
    }
    return $h . '</table>';
}

/**
 * The form (inputs named dlf[...]; the page's <form> must have enctype multipart). $values: current answers;
 * $existing: saved answers (to show attached files). Conditions are applied live; the server checks them again.
 */
function dlf_render_form(array $fields, array $values, array $existing = [], ?callable $fileUrl = null): string
{
    if (!$fields) { return ''; }
    $fx = []; foreach ($fields as $f) { $fx[] = ['k' => $f['fkey'], 'p' => $f['show_if_key'], 'v' => $f['show_vals']]; }
    $h = '<div class="dlf-form row g-2" data-fields="' . dlf_e(json_encode($fx)) . '">';
    foreach ($fields as $f) {
        $k = $f['fkey']; $n = 'dlf[' . dlf_e($k) . ']'; $v = $values[$k] ?? ''; $req = (int) $f['required'] ? ' <span class="text-danger">*</span>' : '';
        $help = $f['help'] ? '<div class="form-text mt-0">' . dlf_e($f['help']) . '</div>' : '';
        $wide = in_array($f['type'], ['textarea', 'location', 'id_document', 'heading', 'multiselect', 'radio'], true);
        $h .= '<div class="dlf-f ' . ($wide ? 'col-12' : 'col-md-6') . '" data-k="' . dlf_e($k) . '">';
        if ($f['type'] === 'heading') { $h .= '<div class="fw-semibold small pt-1 border-bottom" style="color:#1E2FE0">' . dlf_e($f['label']) . '</div>' . $help . '</div>'; continue; }
        $lbl = '<label class="form-label small mb-0">' . dlf_e($f['label']) . $req . '</label>';
        $ml = $f['max_len'] ? ' maxlength="' . (int) $f['max_len'] . '"' : '';
        switch ($f['type']) {
            case 'textarea': $h .= $lbl . '<textarea name="' . $n . '" rows="2" class="form-control form-control-sm"' . $ml . '>' . dlf_e($v) . '</textarea>'; break;
            case 'number': $h .= $lbl . '<input type="number" step="any" name="' . $n . '" value="' . dlf_e($v) . '" class="form-control form-control-sm"' . ($f['min_num'] !== null && $f['min_num'] !== '' ? ' min="' . (float) $f['min_num'] . '"' : '') . ($f['max_num'] !== null && $f['max_num'] !== '' ? ' max="' . (float) $f['max_num'] . '"' : '') . '>'; break;
            case 'date': $h .= $lbl . '<input type="date" name="' . $n . '" value="' . dlf_e($v) . '" class="form-control form-control-sm">'; break;
            case 'email': $h .= $lbl . '<input type="email" name="' . $n . '" value="' . dlf_e($v) . '" class="form-control form-control-sm"' . $ml . '>'; break;
            case 'select':
                $h .= $lbl . '<select name="' . $n . '" class="form-select form-select-sm dlf-trigger"><option value="">Choose…</option>';
                foreach ($f['opts'] as $o) { $h .= '<option' . ((string) $v === $o ? ' selected' : '') . '>' . dlf_e($o) . '</option>'; }
                $h .= '</select>'; break;
            case 'radio':
                $h .= $lbl . '<div>';
                foreach ($f['opts'] as $i => $o) { $h .= '<label class="me-3 small"><input type="radio" class="form-check-input dlf-trigger me-1" name="' . $n . '" value="' . dlf_e($o) . '"' . ((string) $v === $o ? ' checked' : '') . '>' . dlf_e($o) . '</label>'; }
                $h .= '</div>'; break;
            case 'checkbox':
                $h .= '<input type="hidden" name="' . $n . '" value="No"><label class="small mt-3"><input type="checkbox" class="form-check-input dlf-trigger me-1" name="' . $n . '" value="Yes"' . ($v === 'Yes' ? ' checked' : '') . '>' . dlf_e($f['label']) . $req . '</label>'; break;
            case 'multiselect':
                $vv = is_array($v) ? $v : dlf_lines((string) $v);
                $h .= $lbl . '<div>';
                foreach ($f['opts'] as $o) { $h .= '<label class="me-3 small"><input type="checkbox" class="form-check-input dlf-trigger me-1" name="' . $n . '[]" value="' . dlf_e($o) . '"' . (in_array($o, $vv, true) ? ' checked' : '') . '>' . dlf_e($o) . '</label>'; }
                $h .= '</div>'; break;
            case 'phone':
                $cc = 'RW'; $num = (string) $v;
                if (preg_match('/^\+(\d{1,4})(\d+)$/', $num, $m)) { foreach (CP_COUNTRIES as $iso => $c) { if ($c[1] === $m[1] && $iso !== 'XX') { $cc = $iso; $num = $m[2]; break; } } }
                $h .= $lbl . '<div class="d-flex gap-1"><select name="dlf_phone_cc[' . dlf_e($k) . ']" class="form-select form-select-sm" style="max-width:150px">';
                foreach (CP_COUNTRIES as $iso => $c) { if ($iso === 'XX') { continue; } $h .= '<option value="' . $iso . '"' . ($iso === $cc ? ' selected' : '') . '>' . dlf_e($c[0]) . ' +' . $c[1] . '</option>'; }
                $h .= '</select><input name="' . $n . '" value="' . dlf_e($num) . '" inputmode="tel" class="form-control form-control-sm" placeholder="' . ($cc === 'RW' ? '07XXXXXXXX' : 'number') . '"></div>'; break;
            case 'location':
                $parts = array_map('trim', explode(' / ', explode(' — ', (string) $v)[0])); $extra = strpos((string) $v, ' — ') !== false ? explode(' — ', (string) $v, 2)[1] : '';
                $h .= $lbl . '<div class="row g-1 dlf-loc" data-sel="' . dlf_e(json_encode($parts)) . '">';
                foreach (['p' => 'Province', 'd' => 'District', 's' => 'Sector'] as $lv => $ln) { $h .= '<div class="col-md-4 col-6"><select name="dlf_loc_' . $lv . '[' . dlf_e($k) . ']" class="form-select form-select-sm dlf-l' . $lv . '"><option value="">' . $ln . '…</option></select></div>'; }
                $h .= '<div class="col-md-3 col-6"><input name="dlf_loc_c[' . dlf_e($k) . ']" value="' . dlf_e($parts[3] ?? '') . '" class="form-control form-control-sm" placeholder="Cell"></div><div class="col-md-3 col-6"><input name="dlf_loc_v[' . dlf_e($k) . ']" value="' . dlf_e($parts[4] ?? '') . '" class="form-control form-control-sm" placeholder="Village"></div>';
                $h .= '<div class="col-md-6"><input name="dlf_loc_x[' . dlf_e($k) . ']" value="' . dlf_e($extra) . '" class="form-control form-control-sm" placeholder="Landmark / street / plot (optional)"></div></div>'; break;
            case 'file': case 'id_document':
                $accept = implode(',', array_map(function ($x) { return '.' . trim($x); }, explode(',', (string) ($f['file_types'] ?: 'jpg,jpeg,png,pdf'))));
                $h .= $lbl;
                if ($f['type'] === 'id_document') {
                    $ex = $existing[$k] ?? [];
                    $h .= '<div class="d-flex gap-1 mb-1"><select name="dlf_doc_type[' . dlf_e($k) . ']" class="form-select form-select-sm" style="max-width:220px"><option value="">Type of document…</option>';
                    foreach (($f['opts'] ?: DLF_DOC_TYPES) as $o) { $h .= '<option' . (($ex['doc_type'] ?? '') === $o ? ' selected' : '') . '>' . dlf_e($o) . '</option>'; }
                    $h .= '</select><input name="dlf_doc_no[' . dlf_e($k) . ']" value="' . dlf_e($ex['doc_number'] ?? '') . '" class="form-control form-control-sm" placeholder="Document number"></div>';
                }
                $h .= '<input type="file" name="dlf_file_' . dlf_e($k) . '" accept="' . dlf_e($accept) . '" class="form-control form-control-sm">';
                $h .= '<div class="form-text mt-0">' . dlf_e(strtoupper((string) ($f['file_types'] ?: 'jpg, jpeg, png, pdf'))) . ' · up to ' . dlf_e(rtrim(rtrim(number_format((float) ($f['max_mb'] ?: 5), 1), '0'), '.')) . ' MB';
                if (!empty($existing[$k]['file_id']) && $fileUrl) { $h .= ' · attached: <a href="' . dlf_e($fileUrl((int) $existing[$k]['file_id'])) . '" target="_blank">' . dlf_e($existing[$k]['file_name'] ?: 'document') . '</a> (choose a file only to replace it)'; }
                $h .= '</div>'; break;
            default: $h .= $lbl . '<input name="' . $n . '" value="' . dlf_e($v) . '" class="form-control form-control-sm"' . $ml . '>';
        }
        $h .= $help . '</div>';
    }
    $h .= '</div>';
    return $h . dlf_script();
}

/** Live conditions and the location lists (once per page). */
function dlf_script(): string
{
    static $done = false;
    if ($done) { return ''; }
    $done = true;
    return <<<'JS'
<script src="../../includes/rwanda_locations.js"></script>
<script>
(function () {
  function val(box, k) {
    var els = box.querySelectorAll('[name="dlf[' + k + ']"],[name="dlf[' + k + '][]"]'), out = [];
    els.forEach(function (e) { if ((e.type === 'radio' || e.type === 'checkbox') ? e.checked : true) { if (e.value !== '' && !(e.type === 'hidden' && box.querySelector('input[type=checkbox][name="dlf[' + k + ']"]:checked'))) out.push(e.value); } });
    return out;
  }
  function apply(box) {
    var fx = JSON.parse(box.dataset.fields || '[]'), vis = {};
    fx.forEach(function (f) {
      var show = !f.p || (vis[f.p] && val(box, f.p).some(function (x) { return f.v.indexOf(x) >= 0; }));
      vis[f.k] = show;
      var el = box.querySelector('.dlf-f[data-k="' + f.k + '"]'); if (el) { el.style.display = show ? '' : 'none'; el.querySelectorAll('input,select,textarea').forEach(function (i) { i.disabled = !show; }); }
    });
  }
  function fill(sel, list, cur, ph) { sel.innerHTML = '<option value="">' + ph + '</option>'; list.forEach(function (x) { var o = document.createElement('option'); o.textContent = x; if (x === cur) o.selected = true; sel.appendChild(o); }); }
  document.querySelectorAll('.dlf-form').forEach(function (box) {
    box.addEventListener('change', function () { apply(box); }); apply(box);
    box.querySelectorAll('.dlf-loc').forEach(function (l) {
      var RL = typeof RWANDA_LOCATIONS === 'object' ? RWANDA_LOCATIONS : {}, s = JSON.parse(l.dataset.sel || '[]'), P = l.querySelector('.dlf-lp'), D = l.querySelector('.dlf-ld'), S = l.querySelector('.dlf-ls');
      function prov() { fill(P, Object.keys(RL), s[0] || P.value, 'Province…'); }
      function dist() { fill(D, P.value && RL[P.value] ? Object.keys(RL[P.value]) : [], s[1] || D.value, 'District…'); }
      function sect() { fill(S, P.value && D.value && RL[P.value] && RL[P.value][D.value] ? RL[P.value][D.value] : [], s[2] || S.value, 'Sector…'); }
      prov(); dist(); sect(); s = [];
      P.addEventListener('change', function () { dist(); sect(); }); D.addEventListener('change', sect);
    });
  });
})();
</script>
JS;
}