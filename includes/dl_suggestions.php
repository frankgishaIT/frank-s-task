<?php
/**
 * NEW FILE: includes/dl_suggestions.php — RM TASKER SERVICE SUGGESTIONS and COMMUNICATION PROFILE (Task 4).
 *
 * Service suggestions (4.1, 4.4)
 *   An RM Tasker tells RISE MOTIVE, in the portal, about a service it can provide: name, category, description, coverage,
 *   minimum / maximum price, currency, completion time, customer information and documents needed, experience, supporting
 *   information (and up to 3 files). Nothing becomes an official service without management: Submitted → Under Review →
 *   (Needs Information ↔ resubmitted) → Approved as a new service (added to RM Offerings, linked) / Linked to an existing
 *   service / Declined (reason) — or Withdrawn by the Tasker. On approval or link, management may also register the Tasker
 *   as a provider of that service (a normal RM Tasker offering). Every step is logged and visible to the Tasker.
 * SkillBank (4.3)
 *   Kept separate: SkillBank is RISE MOTIVE's own assessment of skills; suggestions are what the Tasker declares about its
 *   services and prices. Suggestions never create or change SkillBank records; the review only SHOWS the Tasker's verified
 *   skills next to the suggestion, so nothing is typed twice.
 * Communication profile (4.2)
 *   Contact details the Tasker keeps up to date (e-mail, other phone, WhatsApp, preferred channel and hours, languages,
 *   location) and an optional photograph. The photograph is shown only to the Tasker and to staff allowed to see RM Taskers;
 *   never to customers. The sign-in phone number is changed only by RISE MOTIVE.
 */
require_once __DIR__ . '/dl_helpers.php';

const DLS_STATUSES = ['Submitted', 'Under Review', 'Needs Information', 'Approved', 'Linked', 'Declined', 'Withdrawn'];
const DLS_OPEN = ['Submitted', 'Under Review', 'Needs Information'];
const DLS_LABELS = ['Approved' => 'Approved — new service', 'Linked' => 'Linked to an existing service'];
const DLS_CURRENCIES = ['RWF', 'USD', 'EUR', 'KES', 'UGX', 'TZS'];
const DLS_CONTACT = ['phone' => 'Phone call', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp', 'email' => 'E-mail'];

function dls_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function dls_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM dl_suggestion_events LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if (!$ok) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS dl_suggestions (id INT(11) NOT NULL AUTO_INCREMENT, ref VARCHAR(20) NOT NULL, party_id INT(11) NOT NULL, name VARCHAR(150) NOT NULL, category VARCHAR(100) NULL,
                description TEXT NOT NULL, coverage VARCHAR(255) NOT NULL, min_price DECIMAL(15,2) NOT NULL, max_price DECIMAL(15,2) NOT NULL, currency VARCHAR(3) NOT NULL DEFAULT 'RWF',
                est_time VARCHAR(80) NOT NULL, customer_info TEXT NULL, documents TEXT NULL, experience TEXT NULL, supporting TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'Submitted',
                product_id INT(11) NULL, offering_id INT(11) NULL, decision_note VARCHAR(1000) NULL, reviewed_by INT(11) NULL, reviewed_at DATETIME NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL,
                PRIMARY KEY (id), KEY p (party_id), KEY st (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS dl_suggestion_events (id INT(11) NOT NULL AUTO_INCREMENT, suggestion_id INT(11) NOT NULL, actor VARCHAR(10) NOT NULL, user_id INT(11) NULL, action VARCHAR(30) NOT NULL,
                note VARCHAR(1000) NULL, file_ref VARCHAR(40) NULL, file_name VARCHAR(200) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY s (suggestion_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ] as $q) { try { mysqli_query($conn, $q); } catch (Throwable $e) { error_log('dls_ensure: ' . $e->getMessage()); } }
    }
    foreach (['photo_ref' => 'VARCHAR(40) NULL', 'alt_phone' => 'VARCHAR(30) NULL', 'whatsapp' => 'VARCHAR(30) NULL', 'contact_pref' => 'VARCHAR(10) NULL', 'contact_hours' => 'VARCHAR(80) NULL',
        'languages' => 'VARCHAR(120) NULL', 'profile_updated_at' => 'DATETIME NULL'] as $c => $def) {
        try { $has = (bool) @mysqli_query($conn, "SELECT `$c` FROM dl_taskers LIMIT 0"); } catch (Throwable $e) { $has = false; }
        if (!$has) { try { mysqli_query($conn, "ALTER TABLE dl_taskers ADD COLUMN `$c` $def"); } catch (Throwable $e) { error_log('dls_ensure dl_taskers.' . $c . ': ' . $e->getMessage()); } }
    }
}

function dls_event(mysqli $conn, int $sid, string $actor, ?int $uid, string $action, ?string $note, ?string $fileRef = null, ?string $fileName = null): void
{
    $now = date('Y-m-d H:i:s'); $n = $note !== null ? mb_substr($note, 0, 1000) : null;
    $s = mysqli_prepare($conn, 'INSERT INTO dl_suggestion_events (suggestion_id, actor, user_id, action, note, file_ref, file_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'isisssss', $sid, $actor, $uid, $action, $n, $fileRef, $fileName, $now); mysqli_stmt_execute($s);
}

function dls_get(mysqli $conn, int $id): ?array
{
    dls_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT s.*, p.product_name, p.product_code FROM dl_suggestions s LEFT JOIN products p ON p.id = s.product_id WHERE s.id = ' . $id));
    return $r ?: null;
}

function dls_events(mysqli $conn, int $id): array
{
    return mysqli_fetch_all(mysqli_query($conn, 'SELECT e.*, u.names FROM dl_suggestion_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.suggestion_id = ' . $id . ' ORDER BY e.id'), MYSQLI_ASSOC);
}

/** Reads and checks the form of a suggestion. [values, errors]. */
function dls_from_post(array $p): array
{
    $g = function ($k, $n) use ($p) { return mb_substr(trim((string) ($p[$k] ?? '')), 0, $n); };
    $num = function ($k) use ($g) { $x = str_replace([',', ' '], '', $g($k, 20)); return is_numeric($x) ? (float) $x : null; };
    $v = ['name' => $g('name', 150), 'category' => $g('category', 100) ?: null, 'description' => $g('description', 4000), 'coverage' => $g('coverage', 255),
        'min_price' => $num('min_price'), 'max_price' => $num('max_price'), 'currency' => in_array($g('currency', 3), DLS_CURRENCIES, true) ? $g('currency', 3) : 'RWF',
        'est_time' => $g('est_time', 80), 'customer_info' => $g('customer_info', 2000) ?: null, 'documents' => $g('documents', 2000) ?: null,
        'experience' => $g('experience', 3000) ?: null, 'supporting' => $g('supporting', 3000) ?: null];
    $err = [];
    if (mb_strlen($v['name']) < 3) { $err[] = 'Give the name of the service.'; }
    if (mb_strlen($v['description']) < 20) { $err[] = 'Describe the service (at least 20 characters).'; }
    if ($v['coverage'] === '') { $err[] = 'Say where you can provide it (location or coverage).'; }
    if ($v['min_price'] === null || $v['min_price'] <= 0) { $err[] = 'Give the minimum price.'; }
    if ($v['max_price'] === null || $v['max_price'] <= 0) { $err[] = 'Give the maximum price.'; }
    if ($v['min_price'] !== null && $v['max_price'] !== null && $v['min_price'] > $v['max_price']) { $err[] = 'The minimum price is higher than the maximum price.'; }
    if ($v['est_time'] === '') { $err[] = 'Give the estimated completion time (e.g. 3 days).'; }
    return [$v, $err];
}

/** Existing RM Offerings with a similar name (to tell new services from ones already offered). */
function dls_similar(mysqli $conn, string $name, int $limit = 5): array
{
    $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name)), function ($w) { return mb_strlen($w) >= 4 && !in_array($w, ['service', 'services', 'with', 'from', 'and', 'for'], true); }));
    if (!$words) { return []; }
    $conds = []; foreach (array_slice($words, 0, 4) as $w) { $conds[] = "LOWER(product_name) LIKE '%" . mysqli_real_escape_string($conn, $w) . "%'"; }
    return mysqli_fetch_all(mysqli_query($conn, "SELECT id, product_name, product_code, item_type, selling_price, is_active FROM products WHERE (" . implode(' OR ', $conds) . ") ORDER BY is_active DESC, product_name LIMIT " . (int) $limit), MYSQLI_ASSOC);
}

function dls_next_ref(mysqli $conn): string
{
    $y = date('Y'); $n = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM dl_suggestions WHERE ref LIKE 'SS-$y-%'"))[0];
    do { $n++; $ref = 'SS-' . $y . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT); } while (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM dl_suggestions WHERE ref = '$ref'")));
    return $ref;
}

/** Saves (new or resubmitted) a suggestion from the Tasker. */
function dls_save(mysqli $conn, array $t, array $v, ?int $id = null): int
{
    $now = date('Y-m-d H:i:s'); $pid = (int) $t['id'];
    if ($id) {
        $s = mysqli_prepare($conn, "UPDATE dl_suggestions SET name = ?, category = ?, description = ?, coverage = ?, min_price = ?, max_price = ?, currency = ?, est_time = ?, customer_info = ?, documents = ?, experience = ?, supporting = ?, status = 'Submitted', updated_at = ? WHERE id = ? AND party_id = ?");
        mysqli_stmt_bind_param($s, 'ssssddsssssssii', $v['name'], $v['category'], $v['description'], $v['coverage'], $v['min_price'], $v['max_price'], $v['currency'], $v['est_time'], $v['customer_info'], $v['documents'], $v['experience'], $v['supporting'], $now, $id, $pid);
        mysqli_stmt_execute($s);
        dls_event($conn, $id, 'tasker', null, 'resubmitted', 'Updated and sent again for review');
        return $id;
    }
    $ref = dls_next_ref($conn);
    $s = mysqli_prepare($conn, 'INSERT INTO dl_suggestions (ref, party_id, name, category, description, coverage, min_price, max_price, currency, est_time, customer_info, documents, experience, supporting, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sissssddsssssss', $ref, $pid, $v['name'], $v['category'], $v['description'], $v['coverage'], $v['min_price'], $v['max_price'], $v['currency'], $v['est_time'], $v['customer_info'], $v['documents'], $v['experience'], $v['supporting'], $now);
    mysqli_stmt_execute($s); $id = (int) mysqli_insert_id($conn);
    dls_event($conn, $id, 'tasker', null, 'submitted', 'Suggested by ' . $t['display'] . ' (' . $t['code'] . ')');
    return $id;
}

/** Up to 3 supporting files (PDF / JPG / PNG, 5 MB each) attached to a suggestion by the Tasker. */
function dls_files(mysqli $conn, int $sid, string $field, string $actor, ?int $uid): array
{
    if (empty($_FILES[$field]['name']) || !is_array($_FILES[$field]['name'])) { return [0, null]; }
    require_once __DIR__ . '/evidence_store.php';
    $n = 0; $err = null; $have = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM dl_suggestion_events WHERE suggestion_id = $sid AND file_ref IS NOT NULL"))[0];
    foreach ($_FILES[$field]['name'] as $i => $nm) {
        if ($nm === '' || ($_FILES[$field]['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { continue; }
        if ($have + $n >= 3) { $err = 'At most 3 files per suggestion.'; break; }
        $f = ['name' => $nm, 'type' => $_FILES[$field]['type'][$i], 'tmp_name' => $_FILES[$field]['tmp_name'][$i], 'error' => $_FILES[$field]['error'][$i], 'size' => $_FILES[$field]['size'][$i]];
        try { $ref = evidence_save($conn, $f, $uid, ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'], 5 * 1048576); }
        catch (RuntimeException $e) { $err = basename((string) $nm) . ': ' . $e->getMessage(); continue; }
        if ($ref) { dls_event($conn, $sid, $actor, $uid, 'file', null, $ref, mb_substr(basename((string) $nm), 0, 200)); $n++; }
    }
    return [$n, $err];
}

/** Tasker's photo as an <img> or initials (only for the Tasker and authorised staff). */
function dls_avatar(array $t, string $src, int $size = 40): string
{
    if (!empty($t['photo_ref'])) { return '<img src="' . dls_e($src) . '" alt="" style="width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;object-fit:cover">'; }
    $ini = ''; foreach (array_slice(preg_split('/\s+/', trim((string) ($t['display'] ?? $t['name'] ?? '?'))), 0, 2) as $w) { $ini .= mb_strtoupper(mb_substr($w, 0, 1)); }
    return '<span style="display:inline-flex;align-items:center;justify-content:center;width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;background:#E8ECFF;color:#1E2FE0;font-weight:600;font-size:' . max(10, (int) ($size / 2.6)) . 'px">' . dls_e($ini) . '</span>';
}

function dls_pill(string $st): string
{
    $c = ['Submitted' => '#0B5CAD', 'Under Review' => '#6941C6', 'Needs Information' => '#B54708', 'Approved' => '#0A7A4B', 'Linked' => '#0A7A4B', 'Declined' => '#B42318', 'Withdrawn' => '#6B7280'][$st] ?? '#6B7280';
    return '<span style="display:inline-block;padding:1px 8px;border-radius:999px;font-size:11px;font-weight:600;background:' . $c . '1A;color:' . $c . '">' . dls_e(DLS_LABELS[$st] ?? $st) . '</span>';
}

/** Registers the suggesting Tasker as a provider of the service (normal RM Tasker offering). */
function dls_add_offering(mysqli $conn, array $sg, int $productId, float $ratePct, int $uid): ?int
{
    $pid = (int) $sg['party_id'];
    $ex = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM dl_tasker_offerings WHERE party_id = $pid AND product_id = $productId AND status = 'Active' LIMIT 1"));
    if ($ex) { return (int) $ex[0]; }
    $now = date('Y-m-d H:i:s'); $note = mb_substr('From service suggestion ' . $sg['ref'] . ' (proposed ' . $sg['currency'] . ' ' . number_format((float) $sg['min_price']) . '–' . number_format((float) $sg['max_price']) . ', ' . $sg['est_time'] . ')', 0, 255);
    $s = mysqli_prepare($conn, "INSERT INTO dl_tasker_offerings (party_id, product_id, rate_pct, availability, valid_from, status, notes, created_by, created_at) VALUES (?, ?, ?, 'Available', ?, 'Active', ?, ?, ?)");
    $from = date('Y-m-d');
    mysqli_stmt_bind_param($s, 'iidssis', $pid, $productId, $ratePct, $from, $note, $uid, $now); mysqli_stmt_execute($s);
    $oid = (int) mysqli_insert_id($conn);
    dl_audit($conn, 'offering', $oid, 'created', 'RM Tasker registered as provider of product #' . $productId . ' from suggestion ' . $sg['ref'] . ' (' . $ratePct . '%)');
    return $oid;
}

/** Decision by management. $act: review | info | decline | link | approve_link (after the new service was created). */
function dls_decide(mysqli $conn, array $sg, string $act, string $note, int $uid, ?int $productId = null, ?float $ratePct = null): array
{
    $id = (int) $sg['id']; $now = date('Y-m-d H:i:s');
    if (!in_array($sg['status'], DLS_OPEN, true)) { return [false, 'This suggestion is already ' . strtolower(DLS_LABELS[$sg['status']] ?? $sg['status']) . '.']; }
    $map = ['review' => 'Under Review', 'info' => 'Needs Information', 'decline' => 'Declined', 'link' => 'Linked', 'approve_link' => 'Approved'];
    if (!isset($map[$act])) { return [false, 'Unknown decision.']; }
    $note = trim($note);
    if (in_array($act, ['info', 'decline'], true) && mb_strlen($note) < 5) { return [false, $act === 'info' ? 'Say what information is needed.' : 'Give the reason for declining.']; }
    if (in_array($act, ['link', 'approve_link'], true)) {
        $p = $productId ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, product_name, item_type FROM products WHERE id = $productId")) : null;
        if (!$p) { return [false, 'Choose the service in RM Offerings.']; }
    }
    $st = $map[$act]; $final = in_array($st, ['Declined', 'Linked', 'Approved'], true);
    $s = mysqli_prepare($conn, 'UPDATE dl_suggestions SET status = ?, product_id = COALESCE(?, product_id), decision_note = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?');
    $n = $note !== '' ? mb_substr($note, 0, 1000) : null; $ra = $final ? $now : null;
    mysqli_stmt_bind_param($s, 'sisissi', $st, $productId, $n, $uid, $ra, $now, $id); mysqli_stmt_execute($s);
    $oid = null;
    if (in_array($act, ['link', 'approve_link'], true) && $ratePct !== null && $ratePct > 0) {
        $oid = dls_add_offering($conn, $sg, (int) $productId, $ratePct, $uid);
        mysqli_query($conn, 'UPDATE dl_suggestions SET offering_id = ' . (int) $oid . ' WHERE id = ' . $id);
    }
    $what = ['review' => 'review started', 'info' => 'more information requested', 'decline' => 'declined', 'link' => 'linked to existing service #' . $productId, 'approve_link' => 'approved: new service #' . $productId . ' added to RM Offerings'][$act];
    dls_event($conn, $id, 'staff', $uid, $act, $what . ($note !== '' ? ': ' . $note : '') . ($oid ? ' · RM Tasker registered as provider' : ''));
    dl_audit($conn, 'suggestion', $id, $act, $sg['ref'] . ' ' . $what, $note !== '' ? $note : null);
    if (in_array($act, ['info', 'decline', 'link', 'approve_link'], true)) { dls_notify($conn, $sg, $st, $note); }
    return [true, 'Suggestion ' . $sg['ref'] . ': ' . $what . '.'];
}

/** SMS to the Tasker when the suggestion needs something or is decided. */
function dls_notify(mysqli $conn, array $sg, string $st, string $note): void
{
    try {
        $t = dl_tasker($conn, (int) $sg['party_id']);
        if (!$t || !trim((string) $t['phone'])) { return; }
        require_once __DIR__ . '/sms_center.php';
        $msg = ['Needs Information' => 'RISE MOTIVE needs more information about your service suggestion ' . $sg['ref'] . '.', 'Declined' => 'Your service suggestion ' . $sg['ref'] . ' was not retained.',
            'Linked' => 'Your service suggestion ' . $sg['ref'] . ' was linked to an existing RISE MOTIVE service.', 'Approved' => 'Your service suggestion ' . $sg['ref'] . ' was approved as a new RISE MOTIVE service.'][$st] ?? '';
        if ($msg === '') { return; }
        sms_notify($conn, 'DL_TASK_UPDATE', (string) $t['phone'], ['tasker_name' => trim(explode(' ', (string) $t['name'])[0]), 'reference' => $sg['ref'], 'message' => $msg . ' See the RM Tasker Portal.',
            'task_link' => 'https://myspace.risemotive.rw/portal/tasker_suggest.php?id=' . (int) $sg['id']], ['to' => 'tasker', 'ref_type' => 'tasker', 'ref_id' => (int) $sg['party_id']]);
    } catch (Throwable $e) { error_log('dls_notify: ' . $e->getMessage()); }
}

/** The Tasker's communication profile (separate query: the columns are added by dls_ensure). */
function dls_profile(mysqli $conn, int $pid): array
{
    dls_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT photo_ref, alt_phone, whatsapp, contact_pref, contact_hours, languages, profile_updated_at FROM dl_taskers WHERE party_id = $pid"));
    return $r ?: ['photo_ref' => null, 'alt_phone' => null, 'whatsapp' => null, 'contact_pref' => null, 'contact_hours' => null, 'languages' => null, 'profile_updated_at' => null];
}