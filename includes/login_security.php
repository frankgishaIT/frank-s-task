<?php
/**
 * NEW FILE: includes/login_security.php — SIGN-IN SECURITY (spec 23, Task 4 A–D).
 *
 *  A. One-time code after the password, for staff (MY MOTIVE) and customers (Customer Portal): 6 digits, valid
 *     10 minutes, at most 5 tries per code. The person is signed in only after the code is right.
 *  B. Staff "Forgot password?": a code sent to the registered email, then a new password (twice).
 *  C. Wrong passwords in a row are counted per staff account; at the limit (3 by default) the account is BLOCKED
 *     until an Administrator restores it (Employees > Sign-in security). The Administrators are told at once.
 *  D. Codes go by EMAIL. After 3 email codes, if the person says they did not receive them, a code can be sent
 *     by SMS to the phone on file (also offered at once when the email could not be sent, or when a customer has
 *     no email). Customer account activation keeps using SMS, as before.
 * Codes are stored hashed and never written in the logs. Every step is recorded in auth_events.
 */
require_once __DIR__ . '/email_center.php';
if (date_default_timezone_get() === 'UTC') { date_default_timezone_set('Africa/Kigali'); } // Rwanda time, also for scripts and the sign-in page

const LS_DEFAULTS = ['otp_staff' => '1', 'otp_customer' => '1', 'max_fails' => '3', 'otp_minutes' => '10', 'reset_minutes' => '15', 'sms_after' => '3'];
const LS_CODE_TRIES = 5;      // wrong codes allowed per code
const LS_RESEND_SECONDS = 30; // between two codes
const LS_MAX_CODES = 8;       // codes per sign-in attempt
const LS_PENDING_SECONDS = 900;

function ls_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS auth_settings (name VARCHAR(40) NOT NULL, value VARCHAR(255) NULL, PRIMARY KEY (name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS auth_otps (id INT(11) NOT NULL AUTO_INCREMENT, who VARCHAR(10) NOT NULL, subject_id INT(11) NOT NULL, purpose VARCHAR(10) NOT NULL, code_hash VARCHAR(255) NOT NULL,
            channel VARCHAR(6) NOT NULL, expires_at DATETIME NOT NULL, attempts INT(11) NOT NULL DEFAULT 0, used_at DATETIME NULL, ip VARCHAR(45) NULL, created_at DATETIME NOT NULL,
            PRIMARY KEY (id), KEY subj (who, subject_id, purpose, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS auth_lock (who VARCHAR(10) NOT NULL, subject_id INT(11) NOT NULL, fails INT(11) NOT NULL DEFAULT 0, last_fail_at DATETIME NULL, locked_at DATETIME NULL,
            lock_ip VARCHAR(45) NULL, unlocked_at DATETIME NULL, unlocked_by INT(11) NULL, PRIMARY KEY (who, subject_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS auth_events (id INT(11) NOT NULL AUTO_INCREMENT, who VARCHAR(10) NOT NULL, subject_id INT(11) NULL, event VARCHAR(30) NOT NULL, detail VARCHAR(300) NULL,
            ip VARCHAR(45) NULL, actor_id INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY subj (who, subject_id, created_at), KEY ev (event, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        em_ensure($conn);
    } catch (Throwable $e) { error_log('ls_ensure: ' . $e->getMessage()); }
}

function ls_setting(mysqli $conn, string $k): string
{
    static $cache = null;
    if ($cache === null) { $cache = []; try { ls_ensure($conn); foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT name, value FROM auth_settings')) as $r) { $cache[$r[0]] = (string) $r[1]; } } catch (Throwable $e) { } }
    return $cache[$k] ?? (LS_DEFAULTS[$k] ?? '');
}

function ls_setting_set(mysqli $conn, string $k, string $v): void
{
    ls_ensure($conn);
    $s = mysqli_prepare($conn, 'DELETE FROM auth_settings WHERE name = ?'); mysqli_stmt_bind_param($s, 's', $k); mysqli_stmt_execute($s);
    $s = mysqli_prepare($conn, 'INSERT INTO auth_settings (name, value) VALUES (?, ?)'); mysqli_stmt_bind_param($s, 'ss', $k, $v); mysqli_stmt_execute($s);
}

function ls_ip(): string { $ip = $_SERVER['REMOTE_ADDR'] ?? ''; return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : ''; }

function ls_event(mysqli $conn, string $who, ?int $id, string $event, string $detail = '', ?int $actor = null): void
{
    try {
        ls_ensure($conn);
        $now = date('Y-m-d H:i:s'); $ip = ls_ip(); $d = mb_substr($detail, 0, 300);
        $s = mysqli_prepare($conn, 'INSERT INTO auth_events (who, subject_id, event, detail, ip, actor_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'sisssis', $who, $id, $event, $d, $ip, $actor, $now); mysqli_stmt_execute($s);
    } catch (Throwable $e) { error_log('ls_event: ' . $e->getMessage()); }
}

function ls_mask_email(string $e): string
{
    if (!str_contains($e, '@')) { return '••••'; }
    [$u, $d] = explode('@', $e, 2);
    return mb_substr($u, 0, min(2, mb_strlen($u))) . str_repeat('•', max(2, mb_strlen($u) - 2)) . '@' . $d;
}

function ls_mask_phone(string $p): string
{
    $digits = preg_replace('/\D/', '', $p);
    return strlen($digits) >= 6 ? substr($digits, 0, 3) . '•••••' . substr($digits, -3) : '•••';
}

/* ------------------------------------------------------------------ C. blocking */

function ls_lock_row(mysqli $conn, string $who, int $id): ?array
{
    ls_ensure($conn);
    try { $r = mysqli_query($conn, "SELECT * FROM auth_lock WHERE who = '" . mysqli_real_escape_string($conn, $who) . "' AND subject_id = $id"); return $r ? (mysqli_fetch_assoc($r) ?: null) : null; } catch (Throwable $e) { return null; }
}

function ls_is_locked(mysqli $conn, string $who, int $id): bool
{
    $r = ls_lock_row($conn, $who, $id);
    return $r && $r['locked_at'] !== null;
}

/**
 * A wrong password for an existing account. Returns ['locked' => bool (blocked now), 'left' => attempts left].
 * $person: ['names', 'email'] for the warning to the Administrators.
 */
function ls_fail(mysqli $conn, string $who, int $id, array $person = []): array
{
    ls_ensure($conn);
    $max = max(3, min(10, (int) ls_setting($conn, 'max_fails')));
    $now = date('Y-m-d H:i:s'); $w = mysqli_real_escape_string($conn, $who);
    $row = ls_lock_row($conn, $who, $id);
    if (!$row) { mysqli_query($conn, "INSERT INTO auth_lock (who, subject_id, fails, last_fail_at) VALUES ('$w', $id, 1, '$now')"); $fails = 1; }
    else { mysqli_query($conn, "UPDATE auth_lock SET fails = fails + 1, last_fail_at = '$now' WHERE who = '$w' AND subject_id = $id"); $fails = (int) $row['fails'] + 1; }
    ls_event($conn, $who, $id, 'wrong_password', 'Wrong password ' . $fails . ' of ' . $max);
    if ($fails >= $max && (!$row || $row['locked_at'] === null)) {
        $ip = mysqli_real_escape_string($conn, ls_ip());
        mysqli_query($conn, "UPDATE auth_lock SET locked_at = '$now', lock_ip = '$ip', unlocked_at = NULL, unlocked_by = NULL WHERE who = '$w' AND subject_id = $id");
        ls_event($conn, $who, $id, 'blocked', 'Blocked after ' . $fails . ' wrong passwords in a row');
        if ($who === 'staff') { ls_tell_admins_blocked($conn, $id, $person, $fails); }
        return ['locked' => true, 'left' => 0];
    }
    return ['locked' => false, 'left' => max(0, $max - $fails)];
}

/** The password was right: the count starts again. */
function ls_success(mysqli $conn, string $who, int $id): void
{
    ls_ensure($conn);
    $w = mysqli_real_escape_string($conn, $who);
    try { mysqli_query($conn, "UPDATE auth_lock SET fails = 0 WHERE who = '$w' AND subject_id = $id AND locked_at IS NULL"); } catch (Throwable $e) { }
}

/** An Administrator restores a blocked account. */
function ls_unlock(mysqli $conn, string $who, int $id, int $actor): bool
{
    ls_ensure($conn);
    $now = date('Y-m-d H:i:s'); $w = mysqli_real_escape_string($conn, $who);
    mysqli_query($conn, "UPDATE auth_lock SET locked_at = NULL, fails = 0, unlocked_at = '$now', unlocked_by = $actor WHERE who = '$w' AND subject_id = $id AND locked_at IS NOT NULL");
    if (mysqli_affected_rows($conn) < 1) { return false; }
    ls_event($conn, $who, $id, 'restored', 'Access restored by an Administrator', $actor);
    if ($who === 'staff') {
        try {
            $u = mysqli_fetch_assoc(mysqli_query($conn, "SELECT names, email FROM users WHERE id = $id"));
            $by = mysqli_fetch_row(mysqli_query($conn, "SELECT names FROM users WHERE id = $actor"));
            if ($u) { em_notify($conn, 'ACCOUNT_RESTORED', (string) $u['email'], (string) $u['names'], ['name' => ls_first($u['names']), 'by' => $by[0] ?? 'an Administrator'], ['to' => 'employee', 'ref_type' => 'user', 'ref_id' => $id]); }
        } catch (Throwable $e) { error_log('ls_unlock mail: ' . $e->getMessage()); }
    }
    return true;
}

function ls_first(?string $n): string { $n = trim((string) $n); return $n === '' ? '' : explode(' ', $n)[0]; }

/** In-app notification and email to every active Administrator. */
function ls_tell_admins_blocked(mysqli $conn, int $id, array $person, int $fails): void
{
    try {
        $name = (string) ($person['names'] ?? ('#' . $id)); $mail = (string) ($person['email'] ?? '');
        $title = 'Account blocked: ' . $name;
        $msg = 'The MY MOTIVE account of ' . $name . ($mail ? ' (' . $mail . ')' : '') . ' was blocked after ' . $fails . ' wrong passwords in a row. Restore it in Employees > Sign-in security when it is safe.';
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, names, email FROM users WHERE is_active = 1 AND role = 'Admin' AND id <> $id"), MYSQLI_ASSOC) as $a) {
            $s = mysqli_prepare($conn, 'INSERT INTO notifications (user_id, title, message) VALUES (?, ?, ?)'); $aid = (int) $a['id']; mysqli_stmt_bind_param($s, 'iss', $aid, $title, $msg); mysqli_stmt_execute($s);
            em_notify($conn, 'ACCOUNT_BLOCKED', (string) $a['email'], (string) $a['names'], ['person' => $name, 'email' => $mail, 'attempts' => (string) $fails, 'ip' => ls_ip() ?: '—', 'when' => date('d M Y H:i')], ['to' => 'admin', 'ref_type' => 'user', 'ref_id' => $id]);
        }
    } catch (Throwable $e) { error_log('ls_tell_admins_blocked: ' . $e->getMessage()); }
}

/* ------------------------------------------------------------------ A/B/D. codes */

/** Creates a new code (the previous unused ones of the same purpose stop working). */
function ls_code_new(mysqli $conn, string $who, int $id, string $purpose, string $channel): string
{
    ls_ensure($conn);
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $mins = $purpose === 'reset' ? max(5, (int) ls_setting($conn, 'reset_minutes')) : max(3, (int) ls_setting($conn, 'otp_minutes'));
    $now = date('Y-m-d H:i:s'); $exp = date('Y-m-d H:i:s', time() + 60 * $mins); $h = password_hash($code, PASSWORD_DEFAULT); $ip = ls_ip();
    $s = mysqli_prepare($conn, 'UPDATE auth_otps SET used_at = ? WHERE who = ? AND subject_id = ? AND purpose = ? AND used_at IS NULL'); mysqli_stmt_bind_param($s, 'ssis', $now, $who, $id, $purpose); mysqli_stmt_execute($s);
    $s = mysqli_prepare($conn, 'INSERT INTO auth_otps (who, subject_id, purpose, code_hash, channel, expires_at, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sissssss', $who, $id, $purpose, $h, $channel, $exp, $ip, $now); mysqli_stmt_execute($s);
    return $code;
}

/** Checks a code. Returns 'ok' | 'wrong' | 'expired' | 'locked' (too many tries) | 'none'. */
function ls_code_check(mysqli $conn, string $who, int $id, string $purpose, string $code): string
{
    ls_ensure($conn);
    $s = mysqli_prepare($conn, 'SELECT * FROM auth_otps WHERE who = ? AND subject_id = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1');
    mysqli_stmt_bind_param($s, 'sis', $who, $id, $purpose); mysqli_stmt_execute($s);
    $o = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    if (!$o) { return 'none'; }
    if ((int) $o['attempts'] >= LS_CODE_TRIES) { return 'locked'; }
    if ($o['expires_at'] < date('Y-m-d H:i:s')) { return 'expired'; }
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6 || !password_verify($code, $o['code_hash'])) {
        mysqli_query($conn, 'UPDATE auth_otps SET attempts = attempts + 1 WHERE id = ' . (int) $o['id']);
        return (int) $o['attempts'] + 1 >= LS_CODE_TRIES ? 'locked' : 'wrong';
    }
    $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "UPDATE auth_otps SET used_at = '$now' WHERE id = " . (int) $o['id']);
    return 'ok';
}

/**
 * Starts the code step of a sign-in or reset: kept in the session (nobody is signed in yet).
 * $person: id, names, email, phone.
 */
function ls_pending_start(string $who, string $purpose, array $person): void
{
    $_SESSION['ls_pending'] = ['who' => $who, 'purpose' => $purpose, 'id' => (int) $person['id'], 'names' => (string) ($person['names'] ?? ''), 'email' => (string) ($person['email'] ?? ''),
        'phone' => (string) ($person['phone'] ?? ''), 'started' => time(), 'emails' => 0, 'sms' => 0, 'last' => 0, 'mail_failed' => false, 'channel' => '', 'dest' => ''];
}

function ls_pending(string $who, string $purpose): ?array
{
    $p = $_SESSION['ls_pending'] ?? null;
    if (!is_array($p) || $p['who'] !== $who || $p['purpose'] !== $purpose) { return null; }
    if (time() - (int) $p['started'] > LS_PENDING_SECONDS) { unset($_SESSION['ls_pending']); return null; }
    return $p;
}

function ls_pending_clear(): void { unset($_SESSION['ls_pending']); }

/** The SMS option is offered: 3 email codes asked (and the person says none arrived), the email failed, or there is no email. */
function ls_sms_allowed(mysqli $conn, array $p): bool
{
    if (trim($p['phone']) === '' || !preg_match('/\d{9}/', preg_replace('/\D/', '', $p['phone']))) { return false; }
    return $p['mail_failed'] || !filter_var($p['email'], FILTER_VALIDATE_EMAIL) || $p['emails'] >= max(1, (int) ls_setting($conn, 'sms_after'));
}

/**
 * Sends a code of the pending step. $channel: 'email' | 'sms'. Returns [true, ''] or [false, reason].
 * The pending state in the session is updated (counts, where it went).
 */
function ls_send(mysqli $conn, string $channel): array
{
    $p = $_SESSION['ls_pending'] ?? null;
    if (!$p) { return [false, 'Start again.']; }
    if ($p['last'] && time() - (int) $p['last'] < LS_RESEND_SECONDS) { return [false, 'Please wait ' . (LS_RESEND_SECONDS - (time() - (int) $p['last'])) . ' seconds before asking for another code.']; }
    if ($p['emails'] + $p['sms'] >= LS_MAX_CODES) { return [false, 'Too many codes were asked. Please start again in a few minutes.']; }
    if ($channel === 'sms' && !ls_sms_allowed($conn, $p)) { return [false, 'The code is sent by email. After 3 emails that did not arrive you can ask for it by SMS.']; }
    $reset = $p['purpose'] === 'reset';
    $mins = $reset ? max(5, (int) ls_setting($conn, 'reset_minutes')) : max(3, (int) ls_setting($conn, 'otp_minutes'));
    $code = ls_code_new($conn, $p['who'], $p['id'], $p['purpose'], $channel);
    $ctx = ['to' => $p['who'] === 'staff' ? 'employee' : 'customer', 'ref_type' => $p['who'] === 'staff' ? 'user' : 'customer', 'ref_id' => $p['id']];
    $ok = false;
    if ($channel === 'email') {
        $ok = em_notify($conn, $reset ? 'PASSWORD_RESET_CODE' : 'LOGIN_OTP', $p['email'], $p['names'], ['code' => $code, 'minutes' => (string) $mins, 'name' => ls_first($p['names']),
            'portal' => $p['who'] === 'staff' ? 'MY MOTIVE staff portal' : 'RM Customer Portal'], $ctx);
        $p['emails']++; $p['dest'] = ls_mask_email($p['email']);
        if (!$ok) { $p['mail_failed'] = true; }
    } else {
        try { require_once __DIR__ . '/sms_center.php'; $ok = sms_notify($conn, $reset ? 'PASSWORD_RESET_SMS' : 'LOGIN_OTP_SMS', $p['phone'], ['code' => $code, 'minutes' => (string) $mins], $ctx); } catch (Throwable $e) { error_log('ls sms: ' . $e->getMessage()); $ok = false; }
        $p['sms']++; $p['dest'] = ls_mask_phone($p['phone']);
    }
    $p['last'] = time(); $p['channel'] = $channel;
    $_SESSION['ls_pending'] = $p;
    ls_event($conn, $p['who'], $p['id'], $ok ? 'code_sent' : 'code_not_sent', ($reset ? 'Reset' : 'Sign-in') . ' code by ' . $channel . ' to ' . $p['dest'] . ($ok ? '' : ' — sending failed'));
    return $ok ? [true, ''] : [false, $channel === 'email' ? 'The email could not be sent.' : 'The SMS could not be sent.'];
}

/** Password rule for a new staff password. Returns an error or null. */
function ls_password_problem(string $pw, string $again, string $email = ''): ?string
{
    if ($pw !== $again) { return 'The two passwords are not the same.'; }
    if (mb_strlen($pw) < 8) { return 'Use at least 8 characters.'; }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) { return 'Use letters and at least one number.'; }
    if ($email !== '' && stripos($pw, explode('@', $email)[0]) !== false && mb_strlen(explode('@', $email)[0]) >= 4) { return 'Do not use your email name in the password.'; }
    return null;
}