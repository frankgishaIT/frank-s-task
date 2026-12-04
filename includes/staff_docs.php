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
    $tpl = de_pick($conn, 'employee_id_card');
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
    $tpl = de_pick($conn, 'field_authorization');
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