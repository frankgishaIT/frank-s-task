<?php
/**
 * NEW FILE: includes/dl_agreements.php — RM TASKER PARTNERSHIP AGREEMENT and TASK COMPLETION DECLARATION (Task 3).
 *
 * Partnership agreement
 *  - Generated from the "RM Tasker partnership agreement" template of Document Templates (a LEGAL type: usable only once an
 *    approver has recorded the legal review and activated it). Each agreement keeps its exact text and SHA-256 fingerprint.
 *  - Accepted by the RM Tasker in the RM Tasker Portal (full name typed, consent ticked, one-time code sent by SMS to the
 *    Tasker's phone; date, time, IP address and browser recorded), or signed on paper and recorded by staff with the scan.
 *  - Valid for the period set in Delegations → Partnership agreements (default 12 months); can be terminated with a reason.
 *  - While the requirement is on and a template is active, an RM Tasker without a valid accepted agreement is NOT eligible for
 *    delegations (new tasks and reassignments). An optional grace date lets existing Taskers sign before they are blocked.
 * Completion declaration
 *  - When a task is marked completed, a Task Completion Declaration is generated: Tasker, task, customer reference, service,
 *    completion date, what was delivered, the supporting documents, and the three confirmations. The Tasker confirms it with
 *    the completion (typed name + ticks). When staff record the completion on the Tasker's behalf, the declaration waits for
 *    the Tasker's confirmation in the portal. Stored with the task (text + fingerprint) and available to authorised staff.
 */
require_once __DIR__ . '/dl_helpers.php';
require_once __DIR__ . '/doc_engine.php';

const DLA_STATUSES = ['Awaiting Acceptance', 'Active', 'Expired', 'Terminated', 'Superseded', 'Cancelled'];
const DLA_CONSENT = 'I have read the RM Tasker Partnership Agreement, I agree to it, and I accept that my typed name with the code sent to my phone is my signature.';
const DLA_DECL_CONFIRMS = ['accurate' => 'The work and information I submitted are accurate and complete.', 'secure' => 'The customer\'s information and documents were handled securely and used only for this task.',
    'responsible' => 'I remain responsible for any issue arising from negligence, misconduct or breach of the agreement on my part.'];
const DLA_OTP_MINUTES = 10;

function dla_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function dla_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    de_ensure($conn);
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM dl_declarations LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if ($ok) { return; }
    foreach ([
        "CREATE TABLE IF NOT EXISTS dl_agreements (id INT(11) NOT NULL AUTO_INCREMENT, party_id INT(11) NOT NULL, number VARCHAR(40) NOT NULL, version INT NOT NULL DEFAULT 1,
            template_id INT(11) NULL, template_version INT NULL, vals MEDIUMTEXT NULL, html MEDIUMTEXT NOT NULL, sha256 CHAR(64) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'Awaiting Acceptance',
            valid_from DATE NULL, valid_until DATE NULL, generated_by INT(11) NULL, generated_at DATETIME NOT NULL, accepted_at DATETIME NULL, accepted_name VARCHAR(150) NULL, method VARCHAR(12) NULL,
            phone VARCHAR(30) NULL, ip VARCHAR(45) NULL, user_agent VARCHAR(255) NULL, consent VARCHAR(300) NULL, file_ref VARCHAR(40) NULL, file_sha256 CHAR(64) NULL, recorded_by INT(11) NULL,
            ended_at DATETIME NULL, ended_by INT(11) NULL, end_reason VARCHAR(300) NULL, PRIMARY KEY (id), KEY p (party_id, status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS dl_agr_otps (id INT(11) NOT NULL AUTO_INCREMENT, party_id INT(11) NOT NULL, purpose VARCHAR(20) NOT NULL, code_hash VARCHAR(255) NOT NULL, expires_at DATETIME NOT NULL,
            attempts INT NOT NULL DEFAULT 0, used_at DATETIME NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY p (party_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS dl_declarations (id INT(11) NOT NULL AUTO_INCREMENT, delegation_id INT(11) NOT NULL, party_id INT(11) NULL, number VARCHAR(40) NOT NULL,
            template_id INT(11) NULL, template_version INT NULL, template_reviewed TINYINT(1) NOT NULL DEFAULT 1, vals MEDIUMTEXT NULL, html MEDIUMTEXT NOT NULL, sha256 CHAR(64) NOT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'Confirmed', confirmed_name VARCHAR(150) NULL, confirmed_at DATETIME NULL, ip VARCHAR(45) NULL, user_agent VARCHAR(255) NULL,
            created_by INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY d (delegation_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ] as $q) { try { mysqli_query($conn, $q); } catch (Throwable $e) { error_log('dla_ensure: ' . $e->getMessage()); } }
}

/** Next number PREFIX-YYYY-NNNN within one of our tables (agreements / declarations), never reused. */
function dla_next_number(mysqli $conn, string $table, string $prefix): string
{
    $prefix = preg_replace('/[^A-Z0-9-]/', '', strtoupper($prefix)) ?: 'RMT'; $y = date('Y');
    $n = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM $table WHERE number LIKE '$prefix-$y-%'"))[0];
    do { $n++; $num = $prefix . '-' . $y . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT); } while (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM $table WHERE number = '$num'")));
    return $num;
}

function dla_setting(mysqli $conn, string $k, string $default): string { $v = dl_setting($conn, $k); return $v === null || $v === '' ? $default : (string) $v; }

/** Is the requirement in force (setting on AND an active, legally reviewed template)? */
function dla_required(mysqli $conn): bool
{
    static $r = null;
    if ($r !== null) { return $r; }
    dla_ensure($conn);
    return $r = dla_setting($conn, 'agr_required', '1') === '1' && (bool) de_pick($conn, 'tasker_agreement');
}

/** Expire agreements whose period has ended. */
function dla_sweep(mysqli $conn): void
{
    dla_ensure($conn);
    $today = date('Y-m-d');
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, party_id, number FROM dl_agreements WHERE status = 'Active' AND valid_until IS NOT NULL AND valid_until < '$today'"), MYSQLI_ASSOC) as $a) {
        mysqli_query($conn, "UPDATE dl_agreements SET status = 'Expired', ended_at = '" . date('Y-m-d H:i:s') . "', end_reason = 'Validity period ended' WHERE id = " . (int) $a['id']);
        dl_audit($conn, 'agreement', (int) $a['id'], 'expired', $a['number'] . ' expired (validity period ended)', null, 'system');
    }
}

/** The current agreement of a Tasker: the active one, else the latest. */
function dla_current(mysqli $conn, int $pid): ?array
{
    dla_ensure($conn);
    $a = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM dl_agreements WHERE party_id = $pid ORDER BY (status = 'Active') DESC, (status = 'Awaiting Acceptance') DESC, id DESC LIMIT 1"));
    return $a ?: null;
}

/** [valid, label, agreement]. Valid = Active and not past its end date. */
function dla_state(mysqli $conn, int $pid): array
{
    $a = dla_current($conn, $pid);
    if (!$a) { return [false, 'No partnership agreement', null]; }
    if ($a['status'] === 'Active' && (!$a['valid_until'] || $a['valid_until'] >= date('Y-m-d'))) {
        $days = $a['valid_until'] ? (int) floor((strtotime($a['valid_until']) - strtotime(date('Y-m-d'))) / 86400) : null;
        return [true, 'Agreement valid' . ($a['valid_until'] ? ' until ' . date('d M Y', strtotime($a['valid_until'])) . ($days !== null && $days <= 30 ? ' (renew soon)' : '') : ''), $a];
    }
    return [false, $a['status'] === 'Awaiting Acceptance' ? 'Agreement waiting for the Tasker\'s acceptance' : 'Agreement ' . strtolower($a['status']), $a];
}

/** Why a Tasker may not receive delegations now (null = may). Used by dl_candidates. */
function dla_block_reason(mysqli $conn, int $pid): ?string
{
    if (!dla_required($conn)) { return null; }
    [$ok, $label, $a] = dla_state($conn, $pid);
    if ($ok) { return null; }
    $grace = dla_setting($conn, 'agr_grace_until', '');
    // grace period: only for RM Taskers who have not had an agreement yet (never after a termination or expiry)
    if ($grace !== '' && $grace >= date('Y-m-d') && (!$a || $a['status'] === 'Awaiting Acceptance')) { return null; }
    return 'no valid partnership agreement (' . strtolower($label) . ')';
}

/** Values of the template for a Tasker. */
function dla_values(mysqli $conn, array $t, int $version, string $validUntil): array
{
    $svc = mysqli_fetch_all(mysqli_query($conn, "SELECT p.product_name FROM dl_tasker_offerings o JOIN products p ON p.id = o.product_id WHERE o.party_id = " . (int) $t['id'] . " AND o.status = 'Active' ORDER BY p.product_name"), MYSQLI_ASSOC);
    $addr = implode(', ', array_filter([$t['province'] ?? '', $t['district'] ?? '', $t['sector'] ?? '']));
    $sig = mysqli_fetch_row(mysqli_query($conn, "SELECT names FROM users WHERE id = 1"))[0] ?? 'RISE MOTIVE Ltd';
    return ['tasker_name' => dl_tasker_name($t), 'tasker_representative' => trim((string) ($t['representative_name'] ?? '')) ?: trim((string) ($t['name'] ?? '')) ?: dl_tasker_name($t),
        'tasker_code' => $t['code'], 'tasker_tin' => (string) ($t['tin'] ?? '') ?: '—', 'tasker_phone' => (string) ($t['phone'] ?? ''), 'tasker_email' => (string) ($t['email'] ?? '') ?: '—',
        'tasker_address' => $addr ?: '—', 'tasker_services' => $svc ? implode('; ', array_column($svc, 'product_name')) : 'the services RISE MOTIVE agrees with the RM Tasker from time to time',
        'payment_terms' => 'For each task, the share of the profit agreed when the task is offered, paid after RISE MOTIVE has verified the work, in accordance with the payment rules shown in the RM Tasker Portal.',
        'start_date' => date('d F Y'), 'valid_until' => date('d F Y', strtotime($validUntil)), 'version' => (string) $version, 'governing_law' => 'the laws of the Republic of Rwanda',
        'organization' => 'RISE MOTIVE Ltd', 'issue_date' => date('d F Y'), 'signatory' => $sig, 'custom_text' => ''];
}

/** Generates (or renews) the agreement of a Tasker. Previous pending versions are superseded; an active one stays in force until the new one is accepted. */
function dla_generate(mysqli $conn, int $pid, int $actor): array
{
    dla_ensure($conn);
    $t = dl_tasker($conn, $pid);
    if (!$t) { return [false, 'RM Tasker not found.']; }
    $tpl = de_pick($conn, 'tasker_agreement');
    if (!$tpl) { return [false, 'No partnership agreement template is active yet. It must be reviewed by legal personnel and activated in Document Templates first.']; }
    if (!trim((string) $t['phone'])) { return [false, 'The RM Tasker has no phone number: it is needed to accept the agreement.']; }
    $months = max(1, min(60, (int) dla_setting($conn, 'agr_months', '12')));
    $until = date('Y-m-d', strtotime('+' . $months . ' months -1 day'));
    $ver = 1 + (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT MAX(version) FROM dl_agreements WHERE party_id = $pid"))[0] ?? 0);
    $number = dla_next_number($conn, 'dl_agreements', (string) ($tpl['s']['number_prefix'] ?? 'RMT-PA'));
    $v = dla_values($conn, $t, $ver, $until) + ['document_number' => $number];
    $html = de_render($conn, $tpl['s'], $v, []);
    $hash = hash('sha256', $html); $now = date('Y-m-d H:i:s'); $vals = json_encode($v, JSON_UNESCAPED_UNICODE); $tid = (int) $tpl['id']; $tv = (int) $tpl['version']; $from = date('Y-m-d');
    mysqli_query($conn, "UPDATE dl_agreements SET status = 'Superseded', ended_at = '$now', end_reason = 'Replaced by a new version' WHERE party_id = $pid AND status = 'Awaiting Acceptance'");
    $s = mysqli_prepare($conn, "INSERT INTO dl_agreements (party_id, number, version, template_id, template_version, vals, html, sha256, status, valid_from, valid_until, generated_by, generated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Awaiting Acceptance', ?, ?, ?, ?)");
    mysqli_stmt_bind_param($s, 'isiiisssssis', $pid, $number, $ver, $tid, $tv, $vals, $html, $hash, $from, $until, $actor, $now); mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    dl_audit($conn, 'agreement', $id, 'generated', $number . ' v' . $ver . ' for ' . $t['display'] . ' (template v' . $tv . ', valid until ' . $until . ', SHA-256 ' . substr($hash, 0, 16) . '…)');
    try {
        if (is_file(__DIR__ . '/sms_center.php') && trim((string) $t['phone']) !== '') {
            require_once __DIR__ . '/sms_center.php';
            $link = 'https://' . (defined('SMS_PORTAL_URL_C') ? SMS_PORTAL_URL_C : 'myspace.risemotive.rw/portal') . '/tasker_agreement.php';
            sms_notify($conn, 'DL_TASK_UPDATE', (string) $t['phone'], ['tasker_name' => trim(explode(' ', (string) $t['name'])[0]), 'reference' => $number,
                'message' => 'Your RM Tasker Partnership Agreement ' . $number . ' is ready. Read and accept it to keep receiving tasks.', 'task_link' => $link], ['to' => 'tasker', 'ref_type' => 'tasker', 'ref_id' => $pid, 'user' => $actor]);
        }
    } catch (Throwable $e) { error_log('dla notify: ' . $e->getMessage()); }
    return [true, 'Agreement ' . $number . ' generated. The RM Tasker accepts it in the portal (or record a paper signature).', $id];
}

/** One-time code to the Tasker's phone (rate-limited). */
function dla_send_code(mysqli $conn, array $t, string $purpose): void
{
    dla_ensure($conn);
    $pid = (int) $t['id']; $min = date('Y-m-d H:i:s', time() - 60); $hour = date('Y-m-d H:i:s', time() - 3600);
    if (trim((string) ($t['phone'] ?? '')) === '') { throw new RuntimeException('No phone number is recorded for you. Ask RISE MOTIVE to add it, then request the code.'); }
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT SUM(created_at > '$min'), COUNT(*) FROM dl_agr_otps WHERE party_id = $pid AND created_at > '$hour'"));
    if ((int) $r[0] > 0) { throw new RuntimeException('A code was sent less than a minute ago. Check your SMS, or wait one minute before asking for a new one.'); }
    if ((int) $r[1] >= 5) { throw new RuntimeException('Too many codes were requested in the last hour. Please try again later, or contact RISE MOTIVE.'); }
    $code = (string) random_int(100000, 999999); $hash = password_hash($code, PASSWORD_DEFAULT); $now = date('Y-m-d H:i:s'); $exp = date('Y-m-d H:i:s', time() + 60 * DLA_OTP_MINUTES);
    require_once __DIR__ . '/sms_center.php';
    // CHANGED (spec 19, Task 3): the Tasker's own template (the customer sign-in template blocked every Tasker SMS)
    $sent = sms_notify($conn, 'TASKER_OTP', (string) $t['phone'], ['code' => $code, 'minutes' => (string) DLA_OTP_MINUTES], ['to' => 'tasker', 'ref_type' => 'tasker', 'ref_id' => $pid, 'log_event' => 'TASKER_OTP']);
    if (!$sent) { throw new RuntimeException('The SMS could not be sent right now. Check that your phone number (' . $t['phone'] . ') is correct, try again in a minute, or contact RISE MOTIVE.'); }
    // only a code that really left replaces the previous one
    mysqli_query($conn, "UPDATE dl_agr_otps SET used_at = '$now' WHERE party_id = $pid AND used_at IS NULL");
    $s = mysqli_prepare($conn, 'INSERT INTO dl_agr_otps (party_id, purpose, code_hash, expires_at, created_at) VALUES (?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'issss', $pid, $purpose, $hash, $exp, $now); mysqli_stmt_execute($s);
}

/** NEW (spec 19, Task 3): the code waiting to be typed: [valid code?, expires at, attempts left, seconds before a new code may be asked]. */
function dla_code_state(mysqli $conn, int $pid, string $purpose): array
{
    dla_ensure($conn);
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'SELECT * FROM dl_agr_otps WHERE party_id = ? AND purpose = ? AND used_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1');
    mysqli_stmt_bind_param($s, 'iss', $pid, $purpose, $now); mysqli_stmt_execute($s);
    $o = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    $last = mysqli_fetch_row(mysqli_query($conn, "SELECT MAX(created_at) FROM dl_agr_otps WHERE party_id = $pid"))[0] ?? null;
    $wait = $last ? max(0, 60 - (time() - strtotime((string) $last))) : 0;
    return ['active' => (bool) $o, 'expires_at' => $o['expires_at'] ?? null, 'left' => $o ? max(0, 5 - (int) $o['attempts']) : 0, 'wait' => $wait];
}

/**
 * Checks the code. CHANGED (spec 19, Task 3): says why it failed. Returns 'ok', 'none' (no valid code: expired or
 * never sent), 'locked' (too many wrong tries) or 'wrong:N' (N tries left).
 */
function dla_check_code(mysqli $conn, int $pid, string $purpose, string $code): string
{
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'SELECT * FROM dl_agr_otps WHERE party_id = ? AND purpose = ? AND used_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1');
    mysqli_stmt_bind_param($s, 'iss', $pid, $purpose, $now); mysqli_stmt_execute($s);
    $o = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    if (!$o) { return 'none'; }
    if ((int) $o['attempts'] >= 5) { mysqli_query($conn, "UPDATE dl_agr_otps SET used_at = '$now' WHERE id = " . (int) $o['id']); return 'locked'; }
    $code = preg_replace('/\D/', '', $code);
    if (!password_verify($code, $o['code_hash'])) {
        mysqli_query($conn, 'UPDATE dl_agr_otps SET attempts = attempts + 1 WHERE id = ' . (int) $o['id']);
        $left = 4 - (int) $o['attempts'];
        if ($left <= 0) { mysqli_query($conn, "UPDATE dl_agr_otps SET used_at = '$now' WHERE id = " . (int) $o['id']); return 'locked'; }
        return 'wrong:' . $left;
    }
    mysqli_query($conn, "UPDATE dl_agr_otps SET used_at = '$now' WHERE id = " . (int) $o['id']);
    return 'ok';
}

/** Acceptance in the portal (the caller has checked the code). Activates the agreement; an older active one is superseded. */
function dla_accept(mysqli $conn, int $id, array $t, string $name, string $sha): array
{
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_agreements WHERE id = ' . $id . ' AND party_id = ' . (int) $t['id']));
    if (!$a || $a['status'] !== 'Awaiting Acceptance') { return [false, 'This agreement is not waiting for your acceptance.']; }
    if (!hash_equals($a['sha256'], $sha) || !hash_equals($a['sha256'], hash('sha256', $a['html']))) { return [false, 'The agreement changed since you opened it. Please read it again.']; }
    $name = mb_substr(trim(preg_replace('/\s+/', ' ', $name)), 0, 150);
    if (mb_strlen($name) < 4 || strpos($name, ' ') === false) { return [false, 'Type your full name (first and last name) as your signature.']; }
    return dla_activate($conn, $a, 'electronic', $name, ['phone' => (string) $t['phone'], 'consent' => DLA_CONSENT], null);
}

/** Staff: paper signature with the scanned copy. */
function dla_record_paper(mysqli $conn, int $id, string $name, string $on, ?array $file, int $actor): array
{
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_agreements WHERE id = ' . $id));
    if (!$a || $a['status'] !== 'Awaiting Acceptance') { return [false, 'This agreement is not waiting for a signature.']; }
    $name = mb_substr(trim($name), 0, 150);
    if (mb_strlen($name) < 4) { return [false, 'Write the name of the person who signed.']; }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || $on > date('Y-m-d') || $on < substr((string) $a['generated_at'], 0, 10)) { return [false, 'The signing date must be between the generation of the agreement and today.']; }
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { return [false, 'Upload the scanned copy of the signed agreement.']; }
    $fh = is_file((string) ($file['tmp_name'] ?? '')) ? hash_file('sha256', $file['tmp_name']) : null;
    try { $ref = evidence_save($conn, $file, $actor, EVIDENCE_TYPES, 10 * 1048576); } catch (RuntimeException $e) { return [false, $e->getMessage()]; }
    return dla_activate($conn, $a, 'paper', $name, ['file_ref' => $ref, 'file_sha256' => $fh, 'recorded_by' => $actor, 'at' => $on . ' 12:00:00'], $actor);
}

function dla_activate(mysqli $conn, array $a, string $method, string $name, array $x, ?int $actor): array
{
    $now = date('Y-m-d H:i:s'); $at = $x['at'] ?? $now; $id = (int) $a['id']; $pid = (int) $a['party_id'];
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $phone = $x['phone'] ?? null; $consent = $x['consent'] ?? null; $ref = $x['file_ref'] ?? null; $fh = $x['file_sha256'] ?? null; $rb = $x['recorded_by'] ?? null;
    mysqli_query($conn, "UPDATE dl_agreements SET status = 'Superseded', ended_at = '$now', end_reason = 'Replaced by " . mysqli_real_escape_string($conn, $a['number']) . "' WHERE party_id = $pid AND status = 'Active' AND id <> $id");
    $s = mysqli_prepare($conn, "UPDATE dl_agreements SET status = 'Active', accepted_at = ?, accepted_name = ?, method = ?, phone = ?, ip = ?, user_agent = ?, consent = ?, file_ref = ?, file_sha256 = ?, recorded_by = ? WHERE id = ?");
    $ipv = $method === 'electronic' ? $ip : null; $uav = $method === 'electronic' ? $ua : null;
    mysqli_stmt_bind_param($s, 'sssssssssii', $at, $name, $method, $phone, $ipv, $uav, $consent, $ref, $fh, $rb, $id); mysqli_stmt_execute($s);
    dl_audit($conn, 'agreement', $id, 'accepted', $a['number'] . ' v' . (int) $a['version'] . ' ' . ($method === 'electronic' ? 'accepted electronically by ' . $name . ' (SMS code to ' . $phone . ', IP ' . $ip . ')' : 'signed on paper by ' . $name . ', scan recorded'),
        null, $method === 'electronic' ? 'tasker' : 'staff', $method === 'electronic' ? $pid : null);
    return [true, $method === 'electronic' ? 'Thank you. The agreement is accepted and in force until ' . date('d M Y', strtotime((string) $a['valid_until'])) . '.' : 'Paper signature recorded: the agreement is in force.'];
}

function dla_terminate(mysqli $conn, int $id, string $reason, int $actor): array
{
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_agreements WHERE id = ' . $id));
    if (!$a || !in_array($a['status'], ['Active', 'Awaiting Acceptance'], true)) { return [false, 'Only an active or pending agreement can be ended.']; }
    if (mb_strlen(trim($reason)) < 5) { return [false, 'Give the reason.']; }
    $st = $a['status'] === 'Active' ? 'Terminated' : 'Cancelled'; $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'UPDATE dl_agreements SET status = ?, ended_at = ?, ended_by = ?, end_reason = ? WHERE id = ?'); $r = mb_substr(trim($reason), 0, 300);
    mysqli_stmt_bind_param($s, 'ssisi', $st, $now, $actor, $r, $id); mysqli_stmt_execute($s);
    dl_audit($conn, 'agreement', $id, strtolower($st), $a['number'] . ' ' . strtolower($st), $r);
    return [true, 'Agreement ' . strtolower($st) . '.' . ($st === 'Terminated' && dla_required($conn) ? ' The RM Tasker no longer receives new tasks.' : '')];
}

/** Evidence page appended to the PDF. */
function dla_evidence_html(array $a): string
{
    if (!in_array($a['status'], ['Active', 'Expired', 'Terminated', 'Superseded'], true) || !$a['accepted_at']) { return ''; }
    $rows = $a['method'] === 'electronic'
        ? [['Method', 'Electronic acceptance in the RM Tasker Portal (signed-in RM Tasker, typed full name, one-time code sent by SMS)'], ['Accepted by', $a['accepted_name']], ['Code sent to', $a['phone']],
           ['Accepted on', date('d M Y H:i:s', strtotime($a['accepted_at']))], ['IP address', $a['ip']], ['Browser', $a['user_agent']], ['Consent', $a['consent']]]
        : [['Method', 'Paper signature; signed copy scanned and recorded by RISE MOTIVE'], ['Signed by', $a['accepted_name']], ['Signed on', date('d M Y', strtotime($a['accepted_at']))], ['Scanned copy SHA-256', $a['file_sha256']]];
    $rows[] = ['Document SHA-256', $a['sha256']]; $rows[] = ['Status', $a['status'] . ($a['end_reason'] ? ' — ' . $a['end_reason'] : '')];
    $h = ''; foreach ($rows as $r) { $h .= '<tr><td style="width:30%;color:#5B6275;padding:4px 6px;border-bottom:1px solid #E4E7EF">' . dla_e($r[0]) . '</td><td style="padding:4px 6px;border-bottom:1px solid #E4E7EF;word-break:break-all">' . dla_e($r[1]) . '</td></tr>'; }
    return '<div style="font-family:\'DejaVu Sans\',sans-serif;font-size:10pt"><h3 style="color:#0B1A8C">Acceptance record — ' . dla_e($a['number']) . ', version ' . (int) $a['version'] . '</h3><table style="width:100%;border-collapse:collapse">' . $h . '</table></div>';
}

function dla_pdf(mysqli $conn, array $a, bool $download = true): void
{
    $t = $a['template_id'] ? de_template($conn, (int) $a['template_id']) : null;
    $settings = $t['s'] ?? de_default_settings('tasker_agreement');
    $html = (string) $a['html']; $ev = dla_evidence_html($a);
    if ($ev !== '') { $html = strpos($html, '</body>') !== false ? str_replace('</body>', '<pagebreak />' . $ev . '</body>', $html) : $html . '<pagebreak />' . $ev; }
    de_pdf($settings, $html, $a['number'] . '-v' . (int) $a['version'], $download);
}

/* ---------------------------------------------------------------- completion declaration */

/**
 * Generates the declaration of a delegation just marked completed. $confirm: [name] when the Tasker confirmed it with the
 * completion; null when staff recorded the completion (the declaration then waits for the Tasker).
 */
function dla_declare(mysqli $conn, int $did, ?string $confirmName, ?int $staffActor = null): ?int
{
    dla_ensure($conn);
    $d = dl_get($conn, $did);
    if (!$d) { return null; }
    $t = $d['party_id'] ? dl_tasker($conn, (int) $d['party_id']) : null;
    $tpl = de_pick($conn, 'completion_declaration');
    $settings = $tpl ? $tpl['s'] : de_default_settings('completion_declaration');
    $sale = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT s.id, s.customer_id, c.name FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.id = ' . (int) $d['sale_id']));
    $docs = mysqli_fetch_all(mysqli_query($conn, "SELECT name FROM dl_files WHERE delegation_id = $did AND kind = 'evidence' ORDER BY id"), MYSQLI_ASSOC);
    [$okAgr, , $agr] = $t ? dla_state($conn, (int) $t['id']) : [false, '', null];
    $now = date('Y-m-d H:i:s');
    $number = dla_next_number($conn, 'dl_declarations', (string) ($settings['number_prefix'] ?? 'RMT-TCD'));
    $v = ['tasker_name' => $t ? $t['display'] : '—', 'tasker_code' => $t['code'] ?? '—', 'tasker_phone' => (string) ($t['phone'] ?? ''), 'task_ref' => dl_ref($did),
        'customer_ref' => ($sale && $sale['customer_id'] ? 'RMC' . str_pad((string) (int) $sale['customer_id'], 6, '0', STR_PAD_LEFT) : 'Walk-in customer') . ' · sale RM' . str_pad((string) (int) $d['sale_id'], 6, '0', STR_PAD_LEFT),
        'service_name' => (string) $d['product_name'], 'completion_date' => date('d F Y H:i', strtotime((string) ($d['completed_at'] ?: $now))),
        'completion_note' => trim((string) $d['completion_note']) ?: '—', 'documents_list' => $docs ? implode('; ', array_column($docs, 'name')) : 'none submitted through the portal',
        'agreement_ref' => $agr ? $agr['number'] . ' (' . ($okAgr ? 'in force' : strtolower($agr['status'])) . ')' : 'none recorded',
        'confirmed_by' => $confirmName ?: '(awaiting the RM Tasker\'s confirmation)', 'confirmed_at' => $confirmName ? date('d F Y H:i', strtotime($now)) : '—',
        'organization' => 'RISE MOTIVE Ltd', 'issue_date' => date('d F Y'), 'document_number' => $number, 'signatory' => '', 'custom_text' => ''];
    $html = de_render($conn, $settings, $v, []);
    $hash = hash('sha256', $html); $vals = json_encode($v, JSON_UNESCAPED_UNICODE);
    $tid = $tpl ? (int) $tpl['id'] : null; $tv = $tpl ? (int) $tpl['version'] : null; $rev = $tpl ? 1 : 0;
    $st = $confirmName ? 'Confirmed' : 'Awaiting Tasker Confirmation';
    $ip = $confirmName ? substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) : null; $ua = $confirmName ? mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) : null;
    $ca = $confirmName ? $now : null; $pid = $d['party_id'] ? (int) $d['party_id'] : null;
    // an earlier declaration of the same task (completed again after a correction) is kept but superseded
    mysqli_query($conn, "UPDATE dl_declarations SET status = 'Superseded' WHERE delegation_id = $did AND status IN ('Confirmed', 'Awaiting Tasker Confirmation')");
    $s = mysqli_prepare($conn, 'INSERT INTO dl_declarations (delegation_id, party_id, number, template_id, template_version, template_reviewed, vals, html, sha256, status, confirmed_name, confirmed_at, ip, user_agent, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iisiiissssssssis', $did, $pid, $number, $tid, $tv, $rev, $vals, $html, $hash, $st, $confirmName, $ca, $ip, $ua, $staffActor, $now); mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    dl_event($conn, $did, 'declaration', 'Task completion declaration ' . $number . ($confirmName ? ' confirmed by ' . $confirmName : ' generated; waiting for the RM Tasker\'s confirmation') . ($tpl ? '' : ' (standard text: the template is not yet legally reviewed)'), $confirmName ? 'tasker' : 'staff', $confirmName ? 0 : 1, null, 1, $confirmName ? $pid : null);
    return $id;
}

/** The Tasker confirms a declaration generated when staff recorded the completion: regenerated with the confirmation. */
function dla_confirm(mysqli $conn, int $declId, array $t, string $name): array
{
    $x = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_declarations WHERE id = ' . $declId . ' AND party_id = ' . (int) $t['id']));
    if (!$x || $x['status'] !== 'Awaiting Tasker Confirmation') { return [false, 'This declaration is not waiting for your confirmation.']; }
    $name = mb_substr(trim(preg_replace('/\s+/', ' ', $name)), 0, 150);
    if (mb_strlen($name) < 4 || strpos($name, ' ') === false) { return [false, 'Type your full name (first and last name).']; }
    mysqli_query($conn, "UPDATE dl_declarations SET status = 'Superseded' WHERE id = $declId");
    dla_declare($conn, (int) $x['delegation_id'], $name, null);
    return [true, 'Thank you: the declaration is confirmed.'];
}

function dla_declarations(mysqli $conn, int $did): array
{
    dla_ensure($conn);
    return mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM dl_declarations WHERE delegation_id = $did ORDER BY id DESC"), MYSQLI_ASSOC);
}

function dla_decl_pdf(mysqli $conn, array $x, bool $download = true): void
{
    $t = $x['template_id'] ? de_template($conn, (int) $x['template_id']) : null;
    $settings = $t['s'] ?? de_default_settings('completion_declaration');
    $html = (string) $x['html'];
    if ($x['confirmed_at']) {
        $ev = '<div style="font-family:\'DejaVu Sans\',sans-serif;font-size:9pt;color:#5B6275;margin-top:10px">Confirmed in the RM Tasker Portal by ' . dla_e($x['confirmed_name']) . ' on ' . dla_e(date('d M Y H:i:s', strtotime($x['confirmed_at']))) . ($x['ip'] ? ' · IP ' . dla_e($x['ip']) : '') . ' · document SHA-256 ' . dla_e($x['sha256']) . (!(int) $x['template_reviewed'] ? ' · standard text (template not yet legally reviewed)' : '') . '</div>';
        $html = strpos($html, '</body>') !== false ? str_replace('</body>', $ev . '</body>', $html) : $html . $ev;
    }
    de_pdf($settings, $html, $x['number'], $download);
}