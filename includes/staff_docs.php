<?php
/**
 * NEW FILE: includes/staff_docs.php — EMPLOYEE IDENTIFICATION CARDS and FIELD ASSIGNMENT AUTHORIZATION LETTERS (Task 5).
 *
 * ID card (5.1)   Every employee has an automatically generated card (created the first time it is opened, renewed when it
 *                 expires): RISE MOTIVE branding, photograph, full name, employee ID (RME + number), position, department,
 *                 validity, card number and a QR code to a public verification page. Layout = the "Employee identification card"
 *                 template of Document Templates (standard ID-card size, editable). Download as PDF or JPG.
 * Verification    verify/employee.php?t=… shows ONLY: organisation, photograph, name, position, department, card number,
 *                 validity and whether the card is valid now. No phone, e-mail, salary or other record.
 * Letter (5.2)    The employee requests an authorization (purpose, organisation / person visited, location, date, expected
 *                 duration, instructions) from a manager allowed to approve (staffdocs.approve). The manager approves or
 *                 rejects (reason); on approval the letter is generated from the "Field assignment authorization letter"
 *                 template (letterhead, employee identification, purpose, destination, validity, reference, approving manager,
 *                 digital approval, verification QR) and kept as an exact copy with its fingerprint. A letter can be revoked.
 *                 verify/authorization.php?t=… shows the reference, employee, visit, validity, approving manager and status.
 * Templates (5.3) Both layouts come only from Document Templates; nothing here fixes their design.
 */
require_once __DIR__ . '/doc_engine.php';
require_once __DIR__ . '/lc_qr.php';

const SD_LETTER_STATUSES = ['Pending', 'Approved', 'Rejected', 'Cancelled', 'Revoked'];
const SD_DURATION_UNITS = ['hours' => 'hour(s)', 'days' => 'day(s)', 'weeks' => 'week(s)'];

function sd_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function sd_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    de_ensure($conn);
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM sd_authorizations LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if ($ok) { return; }
    foreach ([
        "CREATE TABLE IF NOT EXISTS sd_cards (id INT(11) NOT NULL AUTO_INCREMENT, user_id INT(11) NOT NULL, card_no VARCHAR(30) NOT NULL, token CHAR(32) NOT NULL, valid_from DATE NOT NULL, valid_until DATE NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'Active', issued_by INT(11) NULL, issued_at DATETIME NOT NULL, ended_by INT(11) NULL, ended_at DATETIME NULL, end_reason VARCHAR(255) NULL,
            PRIMARY KEY (id), UNIQUE KEY tk (token), KEY u (user_id, status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sd_authorizations (id INT(11) NOT NULL AUTO_INCREMENT, ref VARCHAR(30) NULL, user_id INT(11) NOT NULL, manager_id INT(11) NOT NULL, purpose VARCHAR(500) NOT NULL,
            visited VARCHAR(200) NOT NULL, location VARCHAR(255) NOT NULL, assignment_date DATE NOT NULL, duration_value INT NOT NULL, duration_unit VARCHAR(6) NOT NULL, valid_until DATE NOT NULL,
            instructions VARCHAR(1000) NULL, status VARCHAR(10) NOT NULL DEFAULT 'Pending', token CHAR(32) NULL, decided_by INT(11) NULL, decided_at DATETIME NULL, decision_note VARCHAR(500) NULL,
            template_id INT(11) NULL, template_version INT NULL, vals MEDIUMTEXT NULL, html MEDIUMTEXT NULL, sha256 CHAR(64) NULL, created_at DATETIME NOT NULL,
            PRIMARY KEY (id), KEY u (user_id), KEY m (manager_id, status), KEY tk (token)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sd_log (id INT(11) NOT NULL AUTO_INCREMENT, kind VARCHAR(10) NOT NULL, ref_id INT(11) NOT NULL, action VARCHAR(30) NOT NULL, details VARCHAR(500) NULL, user_id INT(11) NULL,
            ip VARCHAR(45) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY k (kind, ref_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ] as $q) { try { mysqli_query($conn, $q); } catch (Throwable $e) { error_log('sd_ensure: ' . $e->getMessage()); } }
}

function sd_log(mysqli $conn, string $kind, int $refId, string $action, ?string $details, ?int $uid): void
{
    $now = date('Y-m-d H:i:s'); $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); $d = $details !== null ? mb_substr($details, 0, 500) : null;
    $s = mysqli_prepare($conn, 'INSERT INTO sd_log (kind, ref_id, action, details, user_id, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sississ', $kind, $refId, $action, $d, $uid, $ip, $now); mysqli_stmt_execute($s);
}

/** NEW (Task 4): the employee's branch id (0 = none), for a template assigned to a branch. */
function sd_user_branch(mysqli $conn, int $uid): int
{
    try { $r = @mysqli_query($conn, 'SELECT branch_id FROM users WHERE id = ' . $uid); $x = $r ? mysqli_fetch_row($r) : null; return (int) ($x[0] ?? 0); } catch (Throwable $e) { return 0; }
}

function sd_emp_code(int $uid): string { return 'RME' . str_pad((string) $uid, 4, '0', STR_PAD_LEFT); }

function sd_public_base(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || !in_array($_SERVER['HTTP_HOST'] ?? '', ['localhost', '127.0.0.1'], true);
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'myspace.risemotive.rw') . (defined('BASE_URL') ? BASE_URL : '');
}

/** Employee data used on documents (no confidential field). */
function sd_employee(mysqli $conn, int $uid): ?array
{
    $u = mysqli_fetch_assoc(mysqli_query($conn, "SELECT u.id, u.names, u.role, u.role_id, u.photo, u.is_active, u.phone, d.name department FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = $uid"));
    if (!$u) { return null; }
    $pos = '';
    try { if (!empty($u['role_id'])) { $pos = (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT name FROM roles WHERE id = ' . (int) $u['role_id']))[0] ?? ''); } } catch (Throwable $e) { }
    $branch = '';
    try { $b = @mysqli_query($conn, "SELECT b.name FROM users u JOIN branches b ON b.id = u.branch_id WHERE u.id = $uid"); if ($b && ($r = mysqli_fetch_row($b))) { $branch = (string) $r[0]; } } catch (Throwable $e) { }
    $u['position'] = $pos !== '' ? $pos : ucfirst(strtolower((string) $u['role']));
    $u['department'] = (string) ($u['department'] ?? '—'); $u['branch'] = $branch; $u['code'] = sd_emp_code($uid);
    return $u;
}

/** Employee photograph as a data URI (null if none). */
function sd_photo_uri(?string $photo): ?string
{
    if (!$photo) { return null; }
    $p = __DIR__ . '/../assets/uploads/users/' . basename($photo);
    if (!is_file($p)) { return null; }
    $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
    return 'data:image/' . ($ext === 'png' ? 'png' : ($ext === 'webp' ? 'webp' : 'jpeg')) . ';base64,' . base64_encode((string) file_get_contents($p));
}

function sd_photo_block(?string $uri, string $w, string $h): string
{
    return $uri ? '<img src="' . $uri . '" style="width:' . $w . ';height:' . $h . ';object-fit:cover;border:0.3mm solid #C9D1F5">'
        : '<div style="width:' . $w . ';height:' . $h . ';background:#E8ECFF;border:0.3mm solid #C9D1F5;text-align:center;color:#8A90A2;font-size:6pt;padding-top:9mm">NO PHOTO</div>';
}

function sd_setting(mysqli $conn, string $k, string $default): string
{
    try { $r = @mysqli_query($conn, "SELECT v FROM dl_settings WHERE k = 'sd_" . mysqli_real_escape_string($conn, $k) . "'"); if ($r && ($x = mysqli_fetch_row($r))) { return (string) $x[0]; } } catch (Throwable $e) { }
    return $default;
}

/** NEW: saves a card / letter setting (same table and prefix as sd_setting). */
function sd_setting_set(mysqli $conn, string $k, string $v): void
{
    $key = 'sd_' . $k;
    try { $s = mysqli_prepare($conn, 'REPLACE INTO dl_settings (k, v) VALUES (?, ?)'); mysqli_stmt_bind_param($s, 'ss', $key, $v); mysqli_stmt_execute($s); }
    catch (Throwable $e) { error_log('sd_setting_set: ' . $e->getMessage()); }
}

/* ---------------------------------------------------------------- ID card */

/** The current card of an employee; created (or renewed after expiry) automatically. */
function sd_card(mysqli $conn, int $uid, ?int $actor = null): ?array
{
    sd_ensure($conn);
    $today = date('Y-m-d');
    mysqli_query($conn, "UPDATE sd_cards SET status = 'Expired' WHERE user_id = $uid AND status = 'Active' AND valid_until < '$today'");
    $c = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sd_cards WHERE user_id = $uid AND status = 'Active' ORDER BY id DESC LIMIT 1"));
    if ($c) { return $c; }
    $u = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, is_active FROM users WHERE id = $uid"));
    if (!$u || !(int) $u['is_active']) { return null; }
    $months = max(1, min(60, (int) sd_setting($conn, 'card_months', '12')));
    $no = sd_next_number($conn, 'sd_cards', 'card_no', 'RM-IDC'); $tok = bin2hex(random_bytes(16)); $until = date('Y-m-d', strtotime('+' . $months . ' months -1 day')); $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, "INSERT INTO sd_cards (user_id, card_no, token, valid_from, valid_until, status, issued_by, issued_at) VALUES (?, ?, ?, ?, ?, 'Active', ?, ?)");
    mysqli_stmt_bind_param($s, 'issssis', $uid, $no, $tok, $today, $until, $actor, $now); mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    sd_log($conn, 'card', $id, 'issued', $no . ' for ' . sd_emp_code($uid) . ', valid until ' . $until, $actor);
    return mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sd_cards WHERE id = $id"));
}

function sd_next_number(mysqli $conn, string $table, string $col, string $prefix): string
{
    $y = date('Y'); $n = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM $table WHERE $col LIKE '$prefix-$y-%'"))[0];
    do { $n++; $num = $prefix . '-' . $y . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT); } while (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM $table WHERE $col = '$num'")));
    return $num;
}

/** [settings, html] of a card, from the active template. */
function sd_card_render(mysqli $conn, array $card): array
{
    $tpl = de_pick($conn, 'employee_id_card', null, ['branch' => sd_user_branch($conn, (int) ($card['user_id'] ?? 0))]); // CHANGED (Task 4): branch template, if assigned
    $s = $tpl ? $tpl['s'] : de_default_settings('employee_id_card');
    $u = sd_employee($conn, (int) $card['user_id']);
    $verify = sd_public_base() . '/verify/employee.php?t=' . $card['token'];
    $v = ['employee_name' => (string) $u['names'], 'employee_id' => $u['code'], 'position' => $u['position'], 'department' => $u['department'], 'branch' => $u['branch'] ?: '—',
        'card_number' => $card['card_no'], 'valid_from' => date('d M Y', strtotime($card['valid_from'])), 'valid_until' => date('d M Y', strtotime($card['valid_until'])),
        'verify_url' => $verify, 'organization' => 'RISE MOTIVE Ltd', 'org_phone' => sd_setting($conn, 'org_phone', '+250 788 000 000'), 'issue_date' => date('d M Y', strtotime($card['issued_at'])),
        'document_number' => $card['card_no'], 'custom_text' => '', 'signatory' => ''];
    $logo = de_company_logo_uri();
    $blocks = ['photo' => sd_photo_block(sd_photo_uri($u['photo'] ?? null), '20mm', '24mm'), 'qr' => '<img src="' . lc_qr_data_uri($verify, 4) . '" style="width:16mm">', 'logo' => $logo ? '<img src="' . $logo . '" style="height:8mm">' : ''];
    return [$s, de_render($conn, $s, $v, $blocks), $u];
}

/** JPG of the card: from the PDF (pdftoppm or Ghostscript, exact layout) — else null. */
function sd_card_jpg(array $settings, string $html, string $title): ?string
{
    $pdf = de_pdf_bytes($settings, $html, $title);
    $tmp = tempnam(sys_get_temp_dir(), 'idc'); file_put_contents($tmp . '.pdf', $pdf); $out = $tmp . '-out';
    $jpg = null;
    if (function_exists('exec')) {
        foreach (['pdftoppm -r 300 -jpeg -jpegopt quality=92 -f 1 -l 1 -singlefile ' . escapeshellarg($tmp . '.pdf') . ' ' . escapeshellarg($out) . ' 2>/dev/null',
                  'gs -q -dSAFER -dBATCH -dNOPAUSE -sDEVICE=jpeg -dJPEGQ=92 -r300 -dFirstPage=1 -dLastPage=1 -sOutputFile=' . escapeshellarg($out . '.jpg') . ' ' . escapeshellarg($tmp . '.pdf') . ' 2>/dev/null'] as $cmd) {
            @exec($cmd, $o, $rc);
            if (is_file($out . '.jpg') && filesize($out . '.jpg') > 1000) { $jpg = (string) file_get_contents($out . '.jpg'); break; }
        }
    }
    foreach ([$tmp, $tmp . '.pdf', $out . '.jpg'] as $f) { if (is_file($f)) { @unlink($f); } }
    return $jpg;
}

/** Card holders' status for the public page: [valid, label]. */
function sd_card_state(array $c, ?array $u = null): array
{
    if ($u && !(int) $u['is_active']) { return [false, 'NOT VALID — this person is no longer employed by RISE MOTIVE']; }
    if ($c['status'] === 'Revoked') { return [false, 'NOT VALID — card revoked']; }
    if ($c['status'] === 'Replaced') { return [false, 'NOT VALID — replaced by a newer card']; }
    if ($c['status'] === 'Expired' || $c['valid_until'] < date('Y-m-d')) { return [false, 'EXPIRED on ' . date('d M Y', strtotime($c['valid_until']))]; }
    return [true, 'VALID until ' . date('d M Y', strtotime($c['valid_until']))];
}

/** Revoke (lost, left the company) or reissue (new photo / position): the old card stops being valid at once. */
function sd_card_end(mysqli $conn, int $cardId, string $how, string $reason, int $actor): array
{
    $c = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sd_cards WHERE id = $cardId"));
    if (!$c || $c['status'] !== 'Active') { return [false, 'This card is not active.']; }
    if (mb_strlen(trim($reason)) < 4) { return [false, 'Give the reason.']; }
    $st = $how === 'reissue' ? 'Replaced' : 'Revoked'; $now = date('Y-m-d H:i:s'); $r = mb_substr(trim($reason), 0, 255);
    $s = mysqli_prepare($conn, 'UPDATE sd_cards SET status = ?, ended_by = ?, ended_at = ?, end_reason = ? WHERE id = ?');
    mysqli_stmt_bind_param($s, 'sissi', $st, $actor, $now, $r, $cardId); mysqli_stmt_execute($s);
    sd_log($conn, 'card', $cardId, strtolower($st), $c['card_no'] . ': ' . $r, $actor);
    if ($how === 'reissue') { $n = sd_card($conn, (int) $c['user_id'], $actor); return [true, 'New card ' . ($n['card_no'] ?? '') . ' issued; ' . $c['card_no'] . ' is no longer valid.']; }
    return [true, 'Card ' . $c['card_no'] . ' revoked: the verification page now shows it as not valid.'];
}

/* ---------------------------------------------------------------- authorization letters */

/** Users who may approve authorization letters (staffdocs.approve), excluding $exclude. */
function sd_approvers(mysqli $conn, int $exclude = 0): array
{
    $out = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT u.id, u.names, u.role, d.name department FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.is_active = 1 ORDER BY u.names'), MYSQLI_ASSOC) as $u) {
        if ((int) $u['id'] === $exclude) { continue; }
        $ok = false;
        try { $ok = in_array('staffdocs.approve', access_user_breakdown($conn, (int) $u['id'])['effective'], true); } catch (Throwable $e) { $ok = $u['role'] === 'Admin'; }
        if ($ok) { $out[(int) $u['id']] = $u; }
    }
    return $out;
}

function sd_valid_until(string $date, int $n, string $unit): string
{
    if ($unit === 'hours') { return date('Y-m-d', strtotime($date . ' +' . max(0, (int) ceil($n / 24) - 1) . ' days')); }
    if ($unit === 'weeks') { return date('Y-m-d', strtotime($date . ' +' . ($n * 7 - 1) . ' days')); }
    return date('Y-m-d', strtotime($date . ' +' . max(0, $n - 1) . ' days'));
}

function sd_request(mysqli $conn, int $uid, array $p): array
{
    sd_ensure($conn);
    $g = function ($k, $n) use ($p) { return mb_substr(trim((string) ($p[$k] ?? '')), 0, $n); };
    $purpose = $g('purpose', 500); $visited = $g('visited', 200); $loc = $g('location', 255); $date = $g('assignment_date', 10);
    $n = (int) ($p['duration_value'] ?? 0); $unit = isset(SD_DURATION_UNITS[$p['duration_unit'] ?? '']) ? $p['duration_unit'] : 'days'; $instr = $g('instructions', 1000) ?: null; $mgr = (int) ($p['manager_id'] ?? 0);
    $err = [];
    if (mb_strlen($purpose) < 10) { $err[] = 'Describe the purpose of the visit.'; }
    if (mb_strlen($visited) < 2) { $err[] = 'Name the organisation or person visited.'; }
    if (mb_strlen($loc) < 2) { $err[] = 'Give the location.'; }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < date('Y-m-d')) { $err[] = 'The assignment date must be today or later.'; }
    elseif ($date > date('Y-m-d', strtotime('+180 days'))) { $err[] = 'The assignment date can be at most 6 months ahead.'; }
    $max = ['hours' => 72, 'days' => 30, 'weeks' => 8][$unit];
    if ($n < 1 || $n > $max) { $err[] = 'The expected duration must be between 1 and ' . $max . ' ' . SD_DURATION_UNITS[$unit] . '.'; }
    $apps = sd_approvers($conn, $uid);
    if (!isset($apps[$mgr])) { $err[] = 'Choose the manager who approves the request.'; }
    if ($err) { return [false, implode(' ', $err), null]; }
    $until = sd_valid_until($date, $n, $unit); $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, "INSERT INTO sd_authorizations (user_id, manager_id, purpose, visited, location, assignment_date, duration_value, duration_unit, valid_until, instructions, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?)");
    mysqli_stmt_bind_param($s, 'iissssissss', $uid, $mgr, $purpose, $visited, $loc, $date, $n, $unit, $until, $instr, $now); mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    sd_log($conn, 'letter', $id, 'requested', 'Visit to ' . $visited . ' on ' . $date . ', manager #' . $mgr, $uid);
    try { require_once __DIR__ . '/notification_helper.php'; if (function_exists('notifyUser')) { $who = mysqli_fetch_row(mysqli_query($conn, "SELECT names FROM users WHERE id = $uid"))[0] ?? 'An employee'; notifyUser($conn, $mgr, 'Authorization request', $who . ' asks for a field authorization letter: ' . $visited . ' on ' . date('d M Y', strtotime($date)) . '.'); } } catch (Throwable $e) { }
    return [true, 'Request sent to ' . $apps[$mgr]['names'] . ' for approval.', $id];
}

/** Approve (generates the letter) or reject (reason). Only the chosen manager, or an Admin / the owner; never one's own request. */
function sd_decide(mysqli $conn, int $id, bool $approve, string $note, int $actor, bool $isAdmin): array
{
    sd_ensure($conn);
    $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sd_authorizations WHERE id = $id"));
    if (!$a || $a['status'] !== 'Pending') { return [false, 'This request is not waiting for a decision.']; }
    if ((int) $a['user_id'] === $actor) { return [false, 'You cannot approve your own request.']; }
    if ((int) $a['manager_id'] !== $actor && !$isAdmin) { return [false, 'Only the manager it was sent to can decide.']; }
    $note = mb_substr(trim($note), 0, 500); $now = date('Y-m-d H:i:s');
    if (!$approve) {
        if (mb_strlen($note) < 5) { return [false, 'Give the reason for the rejection.']; }
        $s = mysqli_prepare($conn, "UPDATE sd_authorizations SET status = 'Rejected', decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ?");
        mysqli_stmt_bind_param($s, 'issi', $actor, $now, $note, $id); mysqli_stmt_execute($s);
        sd_log($conn, 'letter', $id, 'rejected', $note, $actor);
        try { require_once __DIR__ . '/notification_helper.php'; if (function_exists('notifyUser')) { notifyUser($conn, (int) $a['user_id'], 'Authorization request rejected', 'Your request for ' . $a['visited'] . ' was rejected: ' . $note); } } catch (Throwable $e) { }
        return [true, 'Request rejected.'];
    }
    if ($a['valid_until'] < date('Y-m-d')) { return [false, 'The assignment period has already passed.']; }
    $ref = sd_next_number($conn, 'sd_authorizations', 'ref', 'RM-AUTH'); $tok = bin2hex(random_bytes(16));
    $tpl = de_pick($conn, 'field_authorization', null, ['branch' => sd_user_branch($conn, (int) $a['user_id'])]); // CHANGED (Task 4): branch template, if assigned
    $s0 = $tpl ? $tpl['s'] : de_default_settings('field_authorization');
    $u = sd_employee($conn, (int) $a['user_id']); $m = sd_employee($conn, $actor); $card = sd_card($conn, (int) $a['user_id']);
    $verify = sd_public_base() . '/verify/authorization.php?t=' . $tok;
    $v = ['employee_name' => (string) $u['names'], 'employee_id' => $u['code'], 'position' => $u['position'], 'department' => $u['department'], 'id_card_number' => $card['card_no'] ?? '—',
        'purpose' => $a['purpose'], 'visited' => $a['visited'], 'location' => $a['location'], 'assignment_date' => date('d F Y', strtotime($a['assignment_date'])),
        'duration' => (int) $a['duration_value'] . ' ' . SD_DURATION_UNITS[$a['duration_unit']], 'valid_from' => date('d F Y', strtotime($a['assignment_date'])), 'valid_until' => date('d F Y', strtotime($a['valid_until'])),
        'instructions' => $a['instructions'] ?: '—', 'reference' => $ref, 'manager_name' => (string) $m['names'], 'manager_title' => $m['position'], 'approved_at' => date('d F Y H:i', strtotime($now)),
        'verify_url' => $verify, 'organization' => 'RISE MOTIVE Ltd', 'issue_date' => date('d F Y'), 'document_number' => $ref, 'signatory' => (string) $m['names'], 'custom_text' => ''];
    $blocks = ['qr' => '<img src="' . lc_qr_data_uri($verify, 4) . '" style="width:28mm">', 'photo' => sd_photo_block(sd_photo_uri($u['photo'] ?? null), '25mm', '30mm')];
    $html = de_render($conn, $s0, $v, $blocks); $hash = hash('sha256', $html); $vals = json_encode($v, JSON_UNESCAPED_UNICODE);
    $tid = $tpl ? (int) $tpl['id'] : null; $tv = $tpl ? (int) $tpl['version'] : null; $nn = $note !== '' ? $note : null;
    $s = mysqli_prepare($conn, "UPDATE sd_authorizations SET status = 'Approved', ref = ?, token = ?, decided_by = ?, decided_at = ?, decision_note = ?, template_id = ?, template_version = ?, vals = ?, html = ?, sha256 = ? WHERE id = ?");
    mysqli_stmt_bind_param($s, 'ssissiisssi', $ref, $tok, $actor, $now, $nn, $tid, $tv, $vals, $html, $hash, $id); mysqli_stmt_execute($s);
    sd_log($conn, 'letter', $id, 'approved', $ref . ' (SHA-256 ' . substr($hash, 0, 16) . '…)', $actor);
    try { require_once __DIR__ . '/notification_helper.php'; if (function_exists('notifyUser')) { notifyUser($conn, (int) $a['user_id'], 'Authorization approved', 'Your field authorization ' . $ref . ' (' . $a['visited'] . ') is approved. Download the letter.'); } } catch (Throwable $e) { }
    return [true, 'Approved: authorization letter ' . $ref . ' generated.'];
}

function sd_letter_state(array $a): array
{
    if ($a['status'] === 'Revoked') { return [false, 'NOT VALID — revoked by RISE MOTIVE']; }
    if ($a['status'] !== 'Approved') { return [false, 'NOT VALID']; }
    if ($a['valid_until'] < date('Y-m-d')) { return [false, 'EXPIRED on ' . date('d M Y', strtotime($a['valid_until']))]; }
    if ($a['assignment_date'] > date('Y-m-d')) { return [true, 'VALID from ' . date('d M Y', strtotime($a['assignment_date'])) . ' to ' . date('d M Y', strtotime($a['valid_until']))]; }
    return [true, 'VALID until ' . date('d M Y', strtotime($a['valid_until']))];
}

function sd_letter_pdf(mysqli $conn, array $a, bool $download): void
{
    $t = $a['template_id'] ? de_template($conn, (int) $a['template_id']) : null;
    $s = $t['s'] ?? de_default_settings('field_authorization');
    de_pdf($s, (string) $a['html'], (string) $a['ref'], $download);
}

/**
 * JPG of the card without a PDF converter on the server: drawn with GD at 300 dpi from the same data and the template's
 * accent colour (used only when pdftoppm / Ghostscript are not installed; the PDF always follows the template exactly).
 */
function sd_card_jpg_gd(mysqli $conn, array $card): ?string
{
    if (!function_exists('imagecreatetruecolor')) { return null; }
    [$s, , $u] = sd_card_render($conn, $card);
    $font = __DIR__ . '/../vendor/mpdf/mpdf/ttfonts/DejaVuSans.ttf'; $bold = __DIR__ . '/../vendor/mpdf/mpdf/ttfonts/DejaVuSans-Bold.ttf';
    if (!is_file($font)) { return null; } if (!is_file($bold)) { $bold = $font; }
    $W = 1011; $H = 638; $im = imagecreatetruecolor($W, $H);
    $hex = preg_match('/^#([0-9a-f]{6})$/i', (string) ($s['accent'] ?? ''), $m) ? $m[1] : '0B1A8C';
    $acc = imagecolorallocate($im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
    $white = imagecolorallocate($im, 255, 255, 255); $ink = imagecolorallocate($im, 30, 35, 51); $muted = imagecolorallocate($im, 91, 98, 117); $line = imagecolorallocate($im, 201, 209, 245);
    imagefilledrectangle($im, 0, 0, $W, $H, $white); imagefilledrectangle($im, 0, 0, $W, 150, $acc);
    $logoP = __DIR__ . '/../assets/images/rise.jpg';
    if (is_file($logoP) && ($lg = @imagecreatefromstring((string) file_get_contents($logoP)))) { $lh = 110; $lw = (int) round(imagesx($lg) * $lh / imagesy($lg)); imagecopyresampled($im, $lg, 30, 20, 0, 0, $lw, $lh, imagesx($lg), imagesy($lg)); $tx = 50 + $lw; } else { $tx = 35; }
    imagettftext($im, 34, 0, $tx, 75, $white, $bold, 'RISE MOTIVE Ltd'); imagettftext($im, 20, 0, $tx, 118, $white, $font, 'EMPLOYEE IDENTIFICATION CARD');
    $px = 35; $py = 180; $pw = 260; $ph = 320;
    $pp = !empty($u['photo']) ? __DIR__ . '/../assets/uploads/users/' . basename((string) $u['photo']) : '';
    if ($pp && is_file($pp) && ($ph0 = @imagecreatefromstring((string) file_get_contents($pp)))) {
        $sw = imagesx($ph0); $sh = imagesy($ph0); $r = max($pw / $sw, $ph / $sh); $cw = (int) ($pw / $r); $ch = (int) ($ph / $r);
        imagecopyresampled($im, $ph0, $px, $py, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), $pw, $ph, $cw, $ch);
    } else { imagefilledrectangle($im, $px, $py, $px + $pw, $py + $ph, imagecolorallocate($im, 232, 236, 255)); imagettftext($im, 20, 0, $px + 70, $py + 170, $muted, $font, 'NO PHOTO'); }
    imagerectangle($im, $px, $py, $px + $pw, $py + $ph, $line);
    $x = 330; $y = 225;
    $name = (string) $u['names']; $size = 30; while ($size > 18) { $b = imagettfbbox($size, 0, $bold, $name); if ($b[2] - $b[0] < 430) { break; } $size -= 2; }
    imagettftext($im, $size, 0, $x, $y, $acc, $bold, $name); $y += 50;
    foreach ([$u['position'], $u['department'], 'ID: ' . $u['code'], 'Valid until: ' . date('d M Y', strtotime($card['valid_until']))] as $l) { imagettftext($im, 20, 0, $x, $y, $ink, $font, mb_strimwidth((string) $l, 0, 34, '…')); $y += 42; }
    $qr = @imagecreatefromstring(lc_qr_png(sd_public_base() . '/verify/employee.php?t=' . $card['token'], 6, 2));
    if ($qr) { $q = 200; imagecopyresampled($im, $qr, $W - $q - 30, 250, 0, 0, $q, $q, imagesx($qr), imagesy($qr)); imagettftext($im, 15, 0, $W - $q - 5, 475, $muted, $font, 'Scan to verify'); }
    imagettftext($im, 15, 0, 35, 600, $muted, $font, 'Card ' . $card['card_no'] . ' · If found, please return to RISE MOTIVE Ltd, ' . sd_setting($conn, 'org_phone', '+250 788 000 000'));
    ob_start(); imagejpeg($im, null, 92); $out = (string) ob_get_clean(); imagedestroy($im);
    return $out;
}

/* ---------------------------------------------------------------- RM blue card design (drawn as one image) */

/**
 * NEW: the RISE MOTIVE blue staff card design (header with logo and tagline, "STAFF IDENTIFICATION CARD" bar, photo,
 * Name / Position / Department / Branch / Staff ID / Validity with icons, QR "Scan to Verify", wave footer).
 * Drawn with GD as one image at 20 px per mm (1712 × 1080 px, CR80 85.6 × 54 mm), so the screen, the JPG and the PDF
 * look exactly the same on every server. Fonts: DejaVu Sans (shipped with mPDF). Returns JPEG bytes, or null.
 * The older layout from Document Templates stays available (setting "Card design").
 */
function sd_card_design(mysqli $conn): string { return sd_setting($conn, 'card_design', 'rm_blue') === 'template' ? 'template' : 'rm_blue'; }

function sd_card_image(mysqli $conn, array $card): ?string
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) { return null; }
    $fd = __DIR__ . '/../vendor/mpdf/mpdf/ttfonts/';
    $F = ['r' => $fd . 'DejaVuSans.ttf', 'b' => $fd . 'DejaVuSans-Bold.ttf', 'bi' => $fd . 'DejaVuSans-BoldOblique.ttf', 'cb' => $fd . 'DejaVuSansCondensed-Bold.ttf', 'c' => $fd . 'DejaVuSansCondensed.ttf'];
    if (!is_file($F['r'])) { return null; }
    foreach ($F as $k => $p) { if (!is_file($p)) { $F[$k] = $F['r']; } }
    require_once __DIR__ . '/lc_qr.php';
    $u = sd_employee($conn, (int) $card['user_id']);
    if (!$u) { return null; }
    $verify = sd_public_base() . '/verify/employee.php?t=' . $card['token'];
    // drawn at 2× (40 px per mm) and reduced at the end, for smooth curves and text
    $W = 3424; $H = 2160; $X = function ($x) use ($W) { return (int) round($x * $W / 1536); }; $Y = function ($y) use ($H) { return (int) round($y * $H / 1024); };
    $im = imagecreatetruecolor($W, $H); imagealphablending($im, true);
    $c = function ($hex, $a = 0) use ($im) { return imagecolorallocatealpha($im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), $a); };
    $white = $c('FFFFFF'); $navy = $c('0B2A9C'); $blue = $c('1440C0'); $label = $c('163AA6'); $ink = $c('111827'); $rule = $c('C9D3EE'); $green = $c('22A63A');
    imagefilledrectangle($im, 0, 0, $W, $H, $c('F7F9FE'));
    $poly = function (array $pts, $col) use ($im, $X, $Y) { $p = []; foreach ($pts as [$x, $y]) { $p[] = $X($x); $p[] = $Y($y); } imagefilledpolygon($im, $p, $col); };
    $bez = function ($a, $b, $cc, $n = 40) { $o = []; for ($i = 0; $i <= $n; $i++) { $t = $i / $n; $o[] = [(1 - $t) ** 2 * $a[0] + 2 * (1 - $t) * $t * $cc[0] + $t * $t * $b[0], (1 - $t) ** 2 * $a[1] + 2 * (1 - $t) * $t * $cc[1] + $t * $t * $b[1]]; } return $o; };
    $rrect = function ($x1, $y1, $x2, $y2, $r, $col, $filled = true, $th = 0) use ($im, $X, $Y) {
        [$x1, $y1, $x2, $y2] = [$X($x1), $Y($y1), $X($x2), $Y($y2)]; $r = (int) round($r * 2.1);
        if ($filled) {
            imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $col); imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $col);
            foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) { imagefilledellipse($im, $cx, $cy, 2 * $r, 2 * $r, $col); }
        } else { for ($i = 0; $i < $th; $i++) { imagesetthickness($im, 1); $rr = max(1, $r - $i);
            imageline($im, $x1 + $r, $y1 + $i, $x2 - $r, $y1 + $i, $col); imageline($im, $x1 + $r, $y2 - $i, $x2 - $r, $y2 - $i, $col); imageline($im, $x1 + $i, $y1 + $r, $x1 + $i, $y2 - $r, $col); imageline($im, $x2 - $i, $y1 + $r, $x2 - $i, $y2 - $r, $col);
            imagearc($im, $x1 + $r, $y1 + $r, 2 * $rr, 2 * $rr, 180, 270, $col); imagearc($im, $x2 - $r, $y1 + $r, 2 * $rr, 2 * $rr, 270, 360, $col); imagearc($im, $x1 + $r, $y2 - $r, 2 * $rr, 2 * $rr, 90, 180, $col); imagearc($im, $x2 - $r, $y2 - $r, 2 * $rr, 2 * $rr, 0, 90, $col); } }
    };
    $line = function ($x1, $y1, $x2, $y2, $col, $th) use ($im, $X, $Y) { imagesetthickness($im, $th); imageline($im, $X($x1), $Y($y1), $X($x2), $Y($y2), $col); imagesetthickness($im, 1); };
    // text: $cap = capital-letter height in design px; align l / c; shrinks to fit $maxW (design px)
    $text = function (string $s, string $font, float $cap, float $x, float $y, $col, string $al = 'l', float $maxW = 0) use ($im, $X, $Y, $F) {
        $size = $Y($cap) / 0.729 * 0.75;
        $w = function ($sz) use ($s, $font, $F) { $b = imagettfbbox($sz, 0, $F[$font], $s); return $b[2] - $b[0]; };
        if ($maxW > 0) { $lim = $X($maxW); $min = $size * 0.68; while ($w($size) > $lim && $size > $min) { $size *= 0.96; }
            if ($w($size) > $lim) { $base = $s; while (mb_strlen($base) > 3 && $w($size) > $lim) { $base = mb_substr($base, 0, -1); $s = rtrim($base) . '…'; } } }
        $px = $X($x) - ($al === 'c' ? (int) ($w($size) / 2) : 0);
        imagettftext($im, $size, 0, $px, $Y($y), $col, $F[$font], $s);
    };
    // ---- header band (gradient), logo block, stripes, faint bars
    for ($i = $X(295); $i < $W; $i++) { $t = ($i - $X(295)) / ($W - $X(295)); imageline($im, $i, 0, $i, $Y(226), $c(sprintf('%02X%02X%02X', 11 + (int) (16 * $t), 42 + (int) (40 * $t), 156 + (int) (60 * $t)))); }
    $poly([[1215, 226], [1262, 226], [1407, 0], [1360, 0]], $white);
    $poly([[1270, 226], [1322, 226], [1467, 0], [1415, 0]], $green);
    $poly([[1322, 226], [1536, 226], [1536, 0], [1467, 0]], $navy);
    foreach ([[1418, 168], [1456, 138], [1494, 98]] as [$bx, $by]) { imagefilledrectangle($im, $X($bx), $Y($by), $X($bx + 24), $Y(214), $c('3C6BE8', 50)); }
    imagefilledrectangle($im, 0, 0, $X(295), $Y(226), $white);
    $logo = __DIR__ . '/../assets/images/rise.jpg';
    if (is_file($logo) && ($lg = @imagecreatefromstring((string) file_get_contents($logo)))) { imagecopyresampled($im, $lg, $X(48), $Y(14), 0, 0, $X(250) - $X(48), $Y(214) - $Y(14), imagesx($lg), imagesy($lg)); imagedestroy($lg); }
    $line(325, 36, 325, 196, $c('FFFFFF', 30), 5);
    $text('RISE MOTIVE Ltd', 'b', 72, 765, 124, $white, 'c', 820);
    $tag = sd_setting($conn, 'card_tagline', 'Rise Beyond Limits');
    $text($tag, 'bi', 34, 775, 186, $white, 'c', 520);
    $line(388, 172, 500, 172, $c('FFFFFF', 40), 4); $line(1045, 172, 1145, 172, $c('FFFFFF', 40), 4);
    // ---- title bar
    $line(25, 284, 1510, 284, $blue, 6);
    $rrect(305, 246, 1230, 320, 18, $blue);
    $text('STAFF IDENTIFICATION CARD', 'b', 44, 768, 303, $white, 'c', 880);
    // ---- bottom: green line, light swoosh, navy footer
    $g1 = $bez([0, 812], [900, 893], [420, 830]); $g2 = array_reverse($bez([0, 832], [900, 900], [420, 850]));
    $poly(array_merge($g1, $g2), $green);
    $poly(array_merge($bez([820, 900], [1536, 760], [1250, 880]), [[1536, 1024], [820, 1024]]), $c('5D8BEE'));
    $poly(array_merge($bez([0, 905], [1536, 838], [800, 925]), [[1536, 1024], [0, 1024]]), $navy);
    $text($tag, 'bi', 32, 778, 975, $white, 'c', 500);
    $line(330, 960, 470, 960, $c('FFFFFF', 30), 4); $line(1086, 960, 1226, 960, $c('FFFFFF', 30), 4);
    // ---- photo
    $rrect(52, 332, 422, 800, 14, $blue); $rrect(57, 337, 417, 795, 12, $white);
    $pp = __DIR__ . '/../assets/uploads/users/' . basename((string) ($u['photo'] ?? ''));
    $ph = (!empty($u['photo']) && is_file($pp)) ? @imagecreatefromstring((string) file_get_contents($pp)) : false;
    [$px1, $py1, $px2, $py2] = [$X(62), $Y(342), $X(412), $Y(790)];
    if ($ph) { // cover: crop to the frame's proportions, keep the face (upper part)
        $sw = imagesx($ph); $sh = imagesy($ph); $tw = $px2 - $px1; $th = $py2 - $py1; $sr = $sw / $sh; $tr = $tw / $th;
        if ($sr > $tr) { $cw = (int) ($sh * $tr); $cx = (int) (($sw - $cw) / 2); $cy = 0; $ch = $sh; } else { $cw = $sw; $ch = (int) ($sw / $tr); $cx = 0; $cy = (int) max(0, ($sh - $ch) * 0.2); }
        imagecopyresampled($im, $ph, $px1, $py1, $cx, $cy, $tw, $th, $cw, $ch); imagedestroy($ph);
    } else {
        $pw = $px2 - $px1; $phh = $py2 - $py1; $pl = imagecreatetruecolor($pw, $phh);
        imagefill($pl, 0, 0, imagecolorallocate($pl, 232, 237, 251)); $sil = imagecolorallocate($pl, 182, 195, 234);
        imagefilledellipse($pl, (int) ($pw / 2), (int) ($phh * .36), (int) ($pw * .42), (int) ($pw * .42), $sil);
        imagefilledellipse($pl, (int) ($pw / 2), (int) ($phh * 1.02), (int) ($pw * .9), (int) ($phh * .62), $sil);
        imagecopy($im, $pl, $px1, $py1, 0, 0, $pw, $phh); imagedestroy($pl);
    }
    // ---- fields with icons
    $ic = function (string $k, float $x, float $y) use ($im, $X, $Y, $blue, $white, $c) { // icon centred on (x, y), about 60 design px
        $cx = $X($x); $cy = $Y($y); $s = $Y(30); $w2 = $white;
        if ($k === 'name') { imagefilledellipse($im, $cx, $cy, 2 * $s, 2 * $s, $blue); imagefilledellipse($im, $cx, $cy - (int) ($s * .32), (int) ($s * .72), (int) ($s * .72), $w2); imagefilledarc($im, $cx, $cy + (int) ($s * .62), (int) ($s * 1.25), (int) ($s * .95), 180, 360, $w2, IMG_ARC_PIE); }
        elseif ($k === 'pos') { imagefilledrectangle($im, $cx - $s, $cy - (int) ($s * .55), $cx + $s, $cy + (int) ($s * .8), $blue); imagesetthickness($im, (int) ($s * .18)); imagerectangle($im, $cx - (int) ($s * .38), $cy - (int) ($s * .95), $cx + (int) ($s * .38), $cy - (int) ($s * .55), $blue); imagesetthickness($im, (int) ($s * .12)); imageline($im, $cx - $s, $cy + (int) ($s * .05), $cx + $s, $cy + (int) ($s * .05), $w2); imagesetthickness($im, 1); }
        elseif ($k === 'dept') {
            $box = function ($x, $y, $h) use ($im, $blue) { imagefilledrectangle($im, (int) ($x - $h), (int) ($y - $h * .8), (int) ($x + $h), (int) ($y + $h * .8), $blue); };
            $box($cx, $cy - (int) ($s * .62), $s * .34); foreach ([-.86, 0, .86] as $j) { $box($cx + (int) ($s * $j), $cy + (int) ($s * .66), $s * .27); }
            imagesetthickness($im, max(2, (int) ($s * .11)));
            imageline($im, $cx, $cy - (int) ($s * .35), $cx, $cy + (int) ($s * .45), $blue); imageline($im, $cx - (int) ($s * .86), $cy + (int) ($s * .08), $cx + (int) ($s * .86), $cy + (int) ($s * .08), $blue);
            foreach ([-.86, .86] as $j) { imageline($im, $cx + (int) ($s * $j), $cy + (int) ($s * .08), $cx + (int) ($s * $j), $cy + (int) ($s * .45), $blue); }
            imagesetthickness($im, 1); }
        elseif ($k === 'branch') { imagefilledellipse($im, $cx, $cy - (int) ($s * .3), (int) ($s * 1.45), (int) ($s * 1.45), $blue); imagefilledpolygon($im, [$cx - (int) ($s * .66), $cy - (int) ($s * .05), $cx + (int) ($s * .66), $cy - (int) ($s * .05), $cx, $cy + $s], $blue); imagefilledellipse($im, $cx, $cy - (int) ($s * .3), (int) ($s * .55), (int) ($s * .55), $w2); }
        elseif ($k === 'id') { imagefilledrectangle($im, $cx - $s, $cy - (int) ($s * .72), $cx + $s, $cy + (int) ($s * .72), $blue); imagefilledellipse($im, $cx - (int) ($s * .45), $cy - (int) ($s * .2), (int) ($s * .45), (int) ($s * .45), $w2); imagefilledarc($im, $cx - (int) ($s * .45), $cy + (int) ($s * .45), (int) ($s * .8), (int) ($s * .6), 180, 360, $w2, IMG_ARC_PIE);
            foreach ([-.3, 0, .3] as $j) { imagefilledrectangle($im, $cx + (int) ($s * .1), $cy + (int) ($s * $j) - (int) ($s * .06), $cx + (int) ($s * .75), $cy + (int) ($s * $j) + (int) ($s * .06), $w2); } }
        else { imagefilledrectangle($im, $cx - (int) ($s * .85), $cy - (int) ($s * .7), $cx + (int) ($s * .85), $cy + $s, $blue); foreach ([-.45, .45] as $j) { imagefilledrectangle($im, $cx + (int) ($s * $j) - (int) ($s * .08), $cy - $s, $cx + (int) ($s * $j) + (int) ($s * .08), $cy - (int) ($s * .55), $blue); }
            for ($r = 0; $r < 2; $r++) { for ($q = 0; $q < 3; $q++) { $gx = $cx - (int) ($s * .55) + $q * (int) ($s * .45); $gy = $cy - (int) ($s * .1) + $r * (int) ($s * .45); imagefilledrectangle($im, $gx, $gy, $gx + (int) ($s * .28), $gy + (int) ($s * .28), $w2); } } }
    };
    $rows = [['name', 'Name:', (string) $u['names'], 735, 'b'], ['pos', 'Position:', (string) $u['position'], 830, 'r'], ['dept', 'Department:', (string) ($u['department'] ?: '—'), 830, 'r'],
        ['branch', 'Branch:', (string) ($u['branch'] ?: '—'), 830, 'r'], ['id', 'Staff ID:', (string) $u['code'], 830, 'r'], ['cal', 'Validity:', date('d M Y', strtotime($card['valid_until'])), 830, 'r']];
    $ys = [390, 477, 556, 637, 716, 794];
    foreach ($rows as $i => [$k, $l, $v, $vx, $vf]) {
        $y = $ys[$i]; $ic($k, 500, $y);
        $text($l, 'b', 29, 565, $y + 15, $label, 'l', $vx - 575);
        $vw = function ($str, $cap) use ($F, $vf, $X, $Y) { $b = imagettfbbox($Y($cap) / 0.729 * 0.75, 0, $F[$vf], $str); return ($b[2] - $b[0]) / ($X(1536) / 1536); };
        if ($vw($v, 29) * 0.68 <= 1185 - $vx) { $text($v, $vf, 29, $vx, $y + 15, $ink, 'l', 1185 - $vx); }
        else { // two lines, split at the space closest to the middle
            $words = preg_split('/\s+/', $v); $best = [$v, '']; $bd = PHP_INT_MAX;
            for ($k2 = 1; $k2 < count($words); $k2++) { $a1 = implode(' ', array_slice($words, 0, $k2)); $a2 = implode(' ', array_slice($words, $k2)); $d = abs($vw($a1, 22) - $vw($a2, 22)); if ($d < $bd) { $bd = $d; $best = [$a1, $a2]; } }
            $text($best[0], $vf, 22, $vx, $y - 2, $ink, 'l', 1185 - $vx); $text($best[1], $vf, 22, $vx, $y + 32, $ink, 'l', 1185 - $vx);
        }
        if ($i < 5) { $line(565, $y + 43, 1185, $y + 43, $rule, 4); }
    }
    $line(1237, 365, 1237, 800, $blue, 5);
    // ---- QR "Scan to Verify"
    $rrect(1265, 398, 1508, 660, 14, $blue); $rrect(1270, 403, 1503, 655, 12, $white);
    $qr = @imagecreatefromstring(lc_qr_png($verify, 10, 2));
    if ($qr) { $q = min($X(1490) - $X(1283), $Y(642) - $Y(416)); imagecopyresized($im, $qr, (int) (($X(1265) + $X(1508) - $q) / 2), (int) (($Y(398) + $Y(660) - $q) / 2), 0, 0, $q, $q, imagesx($qr), imagesy($qr)); imagedestroy($qr); }
    $rrect(1265, 678, 1508, 732, 26, $blue);
    $text('Scan to Verify', 'b', 22, 1386, 717, $white, 'c', 220);
    $text($card['card_no'], 'c', 15, 1386, 768, $c('5B6275'), 'c', 240);
    // reduce to 1712 × 1080 (20 px per mm) and encode
    $out = imagecreatetruecolor(1712, 1080); imagecopyresampled($out, $im, 0, 0, 0, 0, 1712, 1080, $W, $H); imagedestroy($im);
    ob_start(); imagejpeg($out, null, 93); imagedestroy($out);
    return (string) ob_get_clean();
}

/** The PDF of the blue card: the drawn image placed edge to edge on a CR80 page. */
function sd_card_image_pdf(string $jpg, string $title): string
{
    require_once __DIR__ . '/../vendor/autoload.php';
    $m = new \Mpdf\Mpdf(['format' => [85.6, 54.0], 'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0, 'margin_header' => 0, 'margin_footer' => 0, 'tempDir' => sys_get_temp_dir()]);
    $m->SetTitle($title); $m->AddPage();
    $tmp = tempnam(sys_get_temp_dir(), 'idc') . '.jpg'; file_put_contents($tmp, $jpg);
    $m->Image($tmp, 0, 0, 85.6, 54.0, 'jpg', '', true, false);
    $pdf = $m->Output('', \Mpdf\Output\Destination::STRING_RETURN); @unlink($tmp);
    return $pdf;
}