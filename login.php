<?php
define('RM_OS_ALLOW_GUEST', true);
require 'config/db.php';   // db.php already loads rate_limit.php and blocks banned IPs
require_once __DIR__ . '/includes/rate_limit.php';
// NEW (spec 23, Task 4): code after the password, blocking after repeated wrong passwords, "Forgot password?"
require_once __DIR__ . '/includes/login_security.php';

const RM_LOGIN_IDLE_LIMIT = 1800; // same rule as includes/auth.php (30 minutes)
require_once __DIR__ . '/includes/session_boot.php';
rm_session_start();
rm_forget_old_cookie();
header('Cache-Control: no-store, no-cache, must-revalidate, private');

const LOGIN_MAX_FAILS = 3;      // per person (IP + email)
const LOGIN_MAX_FAILS_IP = 15;  // per IP, in case the attacker changes the email each time
const LOGIN_WINDOW = 300;       // 5 minutes

$expired = isset($_GET['expired']);
if (!empty($_SESSION['user_id']) && isset($_SESSION['last_activity']) && time() - (int) $_SESSION['last_activity'] > RM_LOGIN_IDLE_LIMIT) {
    $_SESSION = [];
    session_regenerate_id(true);
    $expired = true;
}
if (!empty($_SESSION['user_id'])) {
    header('Location: modules/dashboard/index.php');
    exit;
}
ls_ensure($conn);

/** NEW (spec 23): opens the staff session (after the password and, when on, the code). */
function rm_staff_signin(mysqli $conn, array $user): void
{
    ls_pending_clear();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_name'] = $user['names'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['last_activity'] = time();
    ls_event($conn, 'staff', (int) $user['id'], 'signed_in', '');
    header('Location: modules/dashboard/index.php');
    exit;
}
/** NEW (spec 23): the phone of a staff member, whatever the column is called. */
function rm_staff_phone(array $u): string { foreach (['phone', 'phone_number', 'telephone', 'mobile', 'contact'] as $k) { if (!empty($u[$k])) { return (string) $u[$k]; } } return ''; }
function rm_staff_by_id(mysqli $conn, int $id): ?array { $s = mysqli_prepare($conn, 'SELECT * FROM users WHERE id = ? AND is_active = 1'); mysqli_stmt_bind_param($s, 'i', $id); mysqli_stmt_execute($s); return mysqli_fetch_assoc(mysqli_stmt_get_result($s)) ?: null; }
if (empty($_SESSION['ls_csrf'])) { $_SESSION['ls_csrf'] = bin2hex(random_bytes(16)); }
$lsCsrfOk = isset($_POST['ls_csrf']) && hash_equals($_SESSION['ls_csrf'], (string) $_POST['ls_csrf']);
$step = in_array($_GET['step'] ?? '', ['verify', 'forgot', 'reset'], true) ? $_GET['step'] : '';
$notice = isset($_GET['done']) ? 'Your password was changed. Sign in with your new password.' : '';

if (isset($_POST['login'])) {
    // only text is accepted (email[]=x would crash trim())
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    $ip = rl_client_ip();
    $keyPerson = 'login|' . $ip . '|' . strtolower($email);
    $keyIp = 'loginip|' . $ip;

    $wait = max(
        rl_retry_after($keyPerson, LOGIN_MAX_FAILS, LOGIN_WINDOW),
        rl_retry_after($keyIp, LOGIN_MAX_FAILS_IP, LOGIN_WINDOW)
    );

    if ($wait > 0) {
        http_response_code(429);
        header('Retry-After: ' . $wait);
        $error = 'Too many failed attempts. Please try again in ' . max(1, (int) ceil($wait / 60)) . ' minute(s).';
        $expired = false;
    } else {
        $statement = mysqli_prepare($conn, 'SELECT * FROM users WHERE email = ? AND is_active = 1'); // CHANGED (spec 23): + phone for the SMS fallback
        mysqli_stmt_bind_param($statement, 's', $email);
        mysqli_stmt_execute($statement);
        $user = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));

        if ($user && ls_is_locked($conn, 'staff', (int) $user['id'])) { // NEW (spec 23): blocked until an Administrator restores it
            ls_event($conn, 'staff', (int) $user['id'], 'blocked_attempt', 'Sign-in tried on a blocked account');
            $error = 'This account is blocked after repeated wrong passwords. Ask an Administrator to restore it.';
            $expired = false;
        } elseif ($user && password_verify($password, $user['password_hash'])) {
            rl_clear($keyPerson);
            ls_success($conn, 'staff', (int) $user['id']);
            if (ls_setting($conn, 'otp_staff') === '1') { // NEW (spec 23): second step — the code sent by email
                session_regenerate_id(true);
                ls_pending_start('staff', 'login', ['id' => (int) $user['id'], 'names' => $user['names'], 'email' => $user['email'], 'phone' => rm_staff_phone($user)]);
                ls_send($conn, 'email');
                header('Location: login.php?step=verify');
                exit;
            }
            rm_staff_signin($conn, $user);
        }

        // Wrong login: count it. A lockout is a "strike"; two strikes in 24 hours block the IP for 24 hours.
        rl_fail($keyPerson, LOGIN_WINDOW);
        rl_fail($keyIp, LOGIN_WINDOW);
        if (rl_count($keyPerson, LOGIN_WINDOW) === LOGIN_MAX_FAILS || rl_count($keyIp, LOGIN_WINDOW) === LOGIN_MAX_FAILS_IP) {
            rl_fail('strike|' . $ip, 86400);
            if (rl_count('strike|' . $ip, 86400) >= 2) {
                rl_block_ip($ip, 86400);
            }
        }

        if (!isset($error)) {
            $error = 'Invalid email or password.';
            if ($user) { // NEW (spec 23): wrong passwords in a row block the account
                $lf = ls_fail($conn, 'staff', (int) $user['id'], $user);
                if ($lf['locked']) { $error = 'Too many wrong passwords: this account is now blocked. An Administrator has been told and must restore it.'; }
                elseif ($lf['left'] === 1) { $error = 'Invalid email or password. One more wrong password will block this account.'; }
            }
        }
        $expired = false;
    }
}

/* NEW (spec 23, Task 4A/4D): the code step of the sign-in */
$pend = ls_pending('staff', 'login');
if ($step === 'verify' && !$pend) { $step = ''; $expired = false; if ($_SERVER['REQUEST_METHOD'] === 'POST') { $error = 'The sign-in took too long. Please sign in again.'; } }
if ($pend && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ls_do']) && $step === 'verify') {
    $do = (string) $_POST['ls_do'];
    if (!$lsCsrfOk) { $error = 'The page had expired. Please try again.'; }
    elseif ($do === 'cancel') { ls_pending_clear(); header('Location: login.php'); exit; }
    elseif ($do === 'resend' || $do === 'sms') { [$okSend, $why] = ls_send($conn, $do === 'sms' ? 'sms' : 'email'); $info = $okSend ? 'A new code was sent.' : $why; }
    elseif ($do === 'verify') {
        $res = ls_code_check($conn, 'staff', (int) $pend['id'], 'login', (string) ($_POST['code'] ?? ''));
        if ($res === 'ok') { $u = rm_staff_by_id($conn, (int) $pend['id']); if ($u && !ls_is_locked($conn, 'staff', (int) $u['id'])) { rm_staff_signin($conn, $u); } ls_pending_clear(); $step = ''; $error = 'This account can no longer sign in. Contact an Administrator.'; }
        else {
            ls_event($conn, 'staff', (int) $pend['id'], 'wrong_code', $res);
            $error = ['wrong' => 'This code is not right. Check the latest email and try again.', 'expired' => 'This code has expired. Ask for a new code.', 'locked' => 'Too many wrong codes. Ask for a new code.', 'none' => 'Ask for a new code.'][$res] ?? 'Try again.';
        }
    }
    $pend = ls_pending('staff', 'login');
}

/* NEW (spec 23, Task 4B): "Forgot password?" — a code to the registered email, then a new password */
if ($step === 'forgot' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ls_do'])) {
    $em = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $ip = rl_client_ip();
    if (!$lsCsrfOk) { $error = 'The page had expired. Please try again.'; }
    elseif (!filter_var($em, FILTER_VALIDATE_EMAIL)) { $error = 'Give the email address of your MY MOTIVE account.'; }
    elseif (rl_retry_after('reset|' . $ip, 5, 3600) > 0 || rl_retry_after('reset|' . strtolower($em), 3, 3600) > 0) { $error = 'Too many reset requests. Please try again later or ask an Administrator.'; }
    else {
        rl_fail('reset|' . $ip, 3600); rl_fail('reset|' . strtolower($em), 3600);
        $s = mysqli_prepare($conn, 'SELECT * FROM users WHERE email = ? AND is_active = 1'); mysqli_stmt_bind_param($s, 's', $em); mysqli_stmt_execute($s); $ru = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
        if ($ru && !ls_is_locked($conn, 'staff', (int) $ru['id'])) {
            ls_pending_start('staff', 'reset', ['id' => (int) $ru['id'], 'names' => $ru['names'], 'email' => $ru['email'], 'phone' => rm_staff_phone($ru)]);
            ls_event($conn, 'staff', (int) $ru['id'], 'reset_requested', '');
            ls_send($conn, 'email');
        } else {
            // same answer whether the email exists or not (nobody can find out who has an account); a fake pending step
            ls_pending_start('staff', 'reset', ['id' => 0, 'names' => '', 'email' => $em, 'phone' => '']);
            if ($ru) { ls_event($conn, 'staff', (int) $ru['id'], 'reset_refused', 'Account blocked'); }
        }
        header('Location: login.php?step=reset'); exit;
    }
}
$rpend = ls_pending('staff', 'reset');
if ($step === 'reset' && !$rpend) { $step = 'forgot'; if ($_SERVER['REQUEST_METHOD'] === 'POST') { $error = 'The reset took too long. Please start again.'; } }
if ($step === 'reset' && $rpend && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ls_do'])) {
    $do = (string) $_POST['ls_do'];
    if (!$lsCsrfOk) { $error = 'The page had expired. Please try again.'; }
    elseif ($do === 'cancel') { ls_pending_clear(); header('Location: login.php'); exit; }
    elseif ($do === 'resend' || $do === 'sms') { if ((int) $rpend['id'] > 0) { [$okSend, $why] = ls_send($conn, $do === 'sms' ? 'sms' : 'email'); $info = $okSend ? 'A new code was sent.' : $why; } else { $_SESSION['ls_pending']['emails']++; $_SESSION['ls_pending']['last'] = time(); $info = 'A new code was sent.'; } }
    elseif ($do === 'reset') {
        $pw = (string) ($_POST['new_password'] ?? ''); $pw2 = (string) ($_POST['new_password2'] ?? '');
        $prob = ls_password_problem($pw, $pw2, (string) $rpend['email']); // checked first: a weak password does not use up the code
        $res = $prob ? 'skip' : ((int) $rpend['id'] > 0 ? ls_code_check($conn, 'staff', (int) $rpend['id'], 'reset', (string) ($_POST['code'] ?? '')) : 'wrong');
        if ($prob) { $error = $prob; }
        elseif ($res !== 'ok') { $error = ['wrong' => 'This code is not right. Check the latest email and try again.', 'expired' => 'This code has expired. Ask for a new code.', 'locked' => 'Too many wrong codes. Ask for a new code.', 'none' => 'Ask for a new code.'][$res] ?? 'Try again.'; if ((int) $rpend['id'] > 0) { ls_event($conn, 'staff', (int) $rpend['id'], 'wrong_code', 'reset: ' . $res); } }
        else {
            $hash = password_hash($pw, PASSWORD_DEFAULT); $rid = (int) $rpend['id'];
            $s = mysqli_prepare($conn, 'UPDATE users SET password_hash = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $hash, $rid); mysqli_stmt_execute($s);
            ls_success($conn, 'staff', $rid);
            ls_event($conn, 'staff', $rid, 'password_reset', 'New password chosen with an email / SMS code');
            em_notify($conn, 'PASSWORD_CHANGED', (string) $rpend['email'], (string) $rpend['names'], ['name' => ls_first($rpend['names']), 'when' => date('d M Y H:i')], ['to' => 'employee', 'ref_type' => 'user', 'ref_id' => $rid]);
            ls_pending_clear();
            header('Location: login.php?done=1'); exit;
        }
    }
    $rpend = ls_pending('staff', 'reset');
}
$h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff sign in · RM STAFF PORTAL · RISE MOTIVE</title>
    <meta name="robots" content="noindex">
    <link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --blue: #1430E0; --deep: #0A1A6E; --ink: #1E2333; --muted: #5B6275; --field: #F0F3FC; --line: #C9D2EE; }
        *, *::before, *::after { box-sizing: border-box; }
        html, body { height: 100%; margin: 0; }
        body { font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif; color: var(--ink); background: #fff; -webkit-font-smoothing: antialiased; }
        .page { display: flex; min-height: 100vh; }

        /* Left: photo of Kigali with the RISE MOTIVE blue */
        .photo { flex: 0 0 54%; position: relative; color: #fff; background: #2A43C9;
            display: flex; flex-direction: column; justify-content: space-between; padding: 52px 64px 52px; overflow: hidden; }
        /* soft shade at the top and bottom so the white text stays readable on any photo */
        .photo::before { content: ''; position: absolute; inset: 0; background: linear-gradient(180deg, rgba(4,10,50,.55) 0%, rgba(4,10,50,0) 26%, rgba(4,10,50,0) 72%, rgba(4,10,50,.6) 100%); pointer-events: none; }
        .photo > * { position: relative; z-index: 2; }
        .photo::before { z-index: 1; }
        /* the photo moves slowly (zoom and drift), like a film */
        .photo > .bg { position: absolute; inset: -3%; z-index: 0; background: url('assets/images/login-bg.jpg?v=<?= (int) @filemtime(__DIR__ . '/assets/images/login-bg.jpg'); ?>') center / cover no-repeat; will-change: transform; animation: rmDrift 26s ease-in-out infinite alternate; }
        @keyframes rmDrift { 0% { transform: scale(1) translate(0, 0); } 50% { transform: scale(1.08) translate(-1.5%, -1%); } 100% { transform: scale(1.14) translate(1.2%, -2%); } }
        /* the blue and gold bands sway gently */
        .deco path { will-change: transform; }
        .deco.top path { transform-origin: 0 0; animation: rmSway 9s ease-in-out infinite; }
        .deco.top path:nth-child(2) { animation-duration: 11s; animation-delay: -3s; }
        .deco.top path:nth-child(3) { animation-duration: 13s; animation-delay: -6s; }
        @keyframes rmSway { 0%, 100% { transform: scale(1, 1); } 50% { transform: scale(1.09, 1.05); } } /* grows from the corner: never leaves a gap */
        .deco.bottom path { animation: rmWave 8s ease-in-out infinite; }
        .deco.bottom path:nth-child(2) { animation-duration: 9s; animation-delay: -2s; }
        .deco.bottom path:nth-child(3) { animation-duration: 10s; animation-delay: -4s; }
        @keyframes rmWave { 0%, 100% { transform: translateY(0) skewY(0deg); } 50% { transform: translateY(9px) skewY(-1deg); } }
        /* gentle entrance */
        .photo .eyebrow { animation: rmIn .8s ease-out both .2s; } .photo .foot { animation: rmIn .8s ease-out both .4s; }
        .box { animation: rmUp .7s ease-out both; }
        @keyframes rmIn { from { opacity: 0; transform: translateX(-14px); } to { opacity: 1; transform: none; } }
        @keyframes rmUp { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }
        @keyframes rmGrow { from { width: 0; } }
        .photo .eyebrow::before { animation: rmGrow .9s ease-out both .5s; }
        /* people who ask their device for less motion get a still page */
        @media (prefers-reduced-motion: reduce) { .photo > .bg, .deco path, .photo .eyebrow, .photo .foot, .box, .photo .eyebrow::before { animation: none !important; } }
        /* the curved RISE MOTIVE bands in the top-left and bottom-left corners (drawn over any photo) */
        .photo > .deco { position: absolute; z-index: 1; pointer-events: none; }
        .photo > .deco.top { top: 0; left: 0; width: 46%; height: auto; }
        .photo > .deco.bottom { bottom: 0; left: 0; width: 100%; height: auto; }
        .photo .eyebrow { display: flex; align-items: center; gap: 12px; font-size: 14px; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; text-shadow: 0 1px 2px rgba(0,0,0,.15); }
        .photo .eyebrow::before { content: ''; width: 40px; height: 4px; border-radius: 4px; background: #F2B312; }
        .photo .foot { font-size: 14px; font-weight: 500; opacity: .95; }

        /* Right: sign in */
        .side { flex: 1; display: flex; align-items: center; justify-content: center; padding: 48px 32px; }
        .box { width: 100%; max-width: 400px; }
        .logo { width: 92px; height: 92px; object-fit: contain; display: block; margin: 0 0 18px; }
        .kicker { font-size: 13px; font-weight: 700; letter-spacing: .16em; color: var(--blue); text-transform: uppercase; margin-bottom: 4px; }
        h1 { font-size: 36px; line-height: 1.15; font-weight: 800; color: var(--deep); letter-spacing: -.02em; margin: 0 0 22px; }
        .alert { display: flex; gap: 10px; align-items: center; border-radius: 10px; padding: 12px 14px; font-size: 14px; font-weight: 500; margin-bottom: 22px; line-height: 1.4; }
        .alert.info { background: #FFF0E6; border: 1px solid #FBC9A8; color: #8A3305; } /* CHANGED: no yellow */
        .alert.ok { background: #E7F6EE; border: 1px solid #A8DFC2; color: #0A5C38; }
        .sub { font-size: 14px; color: var(--muted); margin: -12px 0 18px; line-height: 1.45; }
        .field input.code { letter-spacing: .5em; font-size: 22px; font-weight: 700; text-align: center; padding: 0 12px; }
        .links { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; margin-top: 14px; }
        .linkbtn { background: none; border: 0; padding: 0; color: var(--blue); font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; }
        .linkbtn:hover { text-decoration: underline; } .linkbtn.muted { color: var(--muted); font-weight: 500; }
        .smsbox { margin-top: 16px; padding: 12px 14px; border: 1px dashed var(--line); border-radius: 10px; font-size: 14px; color: var(--ink); }
        .alert.error { background: #FDECEC; border: 1px solid #F3B9B9; color: #9B1C1C; }
        .alert svg { width: 20px; height: 20px; flex-shrink: 0; }
        label { display: block; font-size: 14px; font-weight: 600; color: var(--deep); margin: 0 0 8px; }
        .field { position: relative; margin-bottom: 18px; }
        .field > svg { position: absolute; left: 16px; top: 50%; transform: translateY(-50%); width: 19px; height: 19px; color: #3C4560; pointer-events: none; }
        .field input { width: 100%; height: 56px; border: 1px solid var(--line); border-radius: 12px; background: var(--field); padding: 0 50px 0 47px; font: inherit; font-size: 16px; color: var(--ink); transition: border-color .15s, box-shadow .15s, background .15s; }
        .field input::placeholder { color: #6B7287; }
        .field input:focus { outline: none; border-color: var(--blue); background: #fff; box-shadow: 0 0 0 4px rgba(20,48,224,.12); }
        .eye { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); width: 40px; height: 40px; border: 0; background: transparent; border-radius: 8px; color: #3C4560; cursor: pointer; display: flex; align-items: center; justify-content: center; }
        .eye:hover { background: rgba(20,48,224,.08); } .eye svg { width: 21px; height: 21px; }
        svg { fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
        .btn { width: 100%; height: 56px; margin-top: 4px; border: 0; border-radius: 12px; background: var(--blue); color: #fff; font: inherit; font-size: 17px; font-weight: 700;
            display: flex; align-items: center; justify-content: center; gap: 10px; cursor: pointer; box-shadow: 0 12px 26px -8px rgba(20,48,224,.55); transition: background .15s, transform .05s; }
        .btn:hover, .btn:focus-visible { background: #0E25B8; } .btn:active { transform: translateY(1px); } .btn svg { width: 20px; height: 20px; stroke-width: 2.2; }
        .help { text-align: center; font-size: 14px; color: var(--muted); margin: 22px 0 22px; }
        hr { border: 0; border-top: 1px solid #E3E6EF; margin: 0 0 26px; }
        .cust { display: flex; align-items: center; justify-content: center; gap: 8px; font-size: 14px; font-weight: 700; color: var(--deep); text-decoration: none; }
        .sheet-foot { display: none; }
        .cust:hover { color: var(--blue); } .cust svg { width: 18px; height: 18px; stroke-width: 2.2; color: var(--blue); }

        /* Laptops with a short screen (or a zoomed browser): everything fits without scrolling */
        @media (min-width: 901px) and (max-height: 820px) {
            .side { padding: 24px 32px; }
            .logo { width: 70px; height: 70px; margin-bottom: 10px; }
            h1 { font-size: 30px; margin-bottom: 16px; }
            .alert { margin-bottom: 16px; padding: 10px 12px; }
            label { margin-bottom: 6px; } .field { margin-bottom: 14px; }
            .field input, .btn { height: 50px; }
            .help { margin: 16px 0; } hr { margin-bottom: 16px; }
            .photo { padding: 36px 48px; }
        }
        @media (min-width: 901px) and (max-height: 660px) {
            .logo { width: 56px; height: 56px; } h1 { font-size: 26px; margin-bottom: 12px; }
            .field input, .btn { height: 46px; } .kicker { font-size: 12px; }
        }

        /* Tablets and phones: the photo becomes a band at the top */
        @media (max-width: 900px) {
            /* Phones and tablets: the photo is a moving banner and the sign-in is a white sheet that slides over it */
            .page { flex-direction: column; min-height: 100svh; }
            /* the moving photo fills the whole screen behind a white card rounded on all four corners */
            .photo { position: fixed; inset: 0; height: auto; padding: 22px; justify-content: flex-start; }
            .photo::before { background: linear-gradient(180deg, rgba(4,10,50,.6) 0%, rgba(4,10,50,.05) 30%, rgba(4,10,50,.25) 70%, rgba(4,10,50,.6) 100%); }
            .photo .eyebrow { font-size: 11.5px; letter-spacing: .12em; } .photo .eyebrow::before { width: 26px; height: 3px; }
            .photo .foot { display: none; }
            .photo > .deco.bottom { display: none; } .photo > .deco.top { width: 34%; }
            .side { position: relative; z-index: 3; flex: 1 0 auto; margin: max(150px, 25vh) 14px calc(14px + env(safe-area-inset-bottom)); background: #fff; border-radius: 28px;
                box-shadow: 0 18px 44px rgba(4,10,50,.38); padding: 0 20px 18px; align-items: flex-start; }
            .box { max-width: 460px; margin: 0 auto; }
            .logo { width: 88px; height: 88px; padding: 9px; background: #fff; border-radius: 50%; box-shadow: 0 10px 26px rgba(11,26,140,.20); margin: -44px auto 14px; }
            .kicker { text-align: center; font-size: 12px; }
            h1 { font-size: 28px; text-align: center; margin-bottom: 20px; }
            .field input, .btn { height: 54px; }
            .help { margin: 18px 0; } hr { margin-bottom: 18px; }
            .cust { font-size: 13.5px; }
            /* the form sits in the middle of the white sheet, with the company line at the bottom */
            .side { flex-direction: column; align-items: stretch; justify-content: flex-start; }
            .box { flex: 0 0 auto; width: 100%; margin: auto; padding-top: 58px; animation-name: rmFade; } /* centred between the photo and the bottom line */
            .logo { position: absolute; top: 0; left: 50%; margin: 0; transform: translate(-50%, -50%); }
            @keyframes rmFade { from { opacity: 0; } to { opacity: 1; } }
            .sheet-foot { display: block; text-align: center; font-size: 12px; color: #8A90A2; padding-top: 20px; margin-top: auto; }
        }
        @media (max-width: 380px) { .cust { font-size: 12.5px; gap: 6px; } .side { padding: 0 16px 16px; } }
        @media (max-width: 900px) and (max-height: 700px) {
            .side { margin-top: max(118px, 20vh); }
            .logo { width: 72px; height: 72px; } .box { padding-top: 48px; } h1 { font-size: 25px; margin-bottom: 14px; }
            .field input, .btn { height: 50px; } .field { margin-bottom: 12px; }
        }
    </style>
</head>
<body>
<div class="page">
    <section class="photo" aria-label="RM Staff Portal">
        <div class="bg" aria-hidden="true"></div>
        <svg class="deco top" viewBox="0 0 360 640" aria-hidden="true" focusable="false">
            <path d="M0 0H360C200 70 70 260 0 640Z" fill="#2F55F0" fill-opacity=".38" stroke="none"/>
            <path d="M0 0H255C135 80 45 250 0 470Z" fill="#1A3FE6" fill-opacity=".72" stroke="none"/>
            <path d="M0 0H150C80 60 25 160 0 300Z" fill="#0B2BD8" fill-opacity=".85" stroke="none"/>
        </svg>
        <svg class="deco bottom" viewBox="0 0 780 300" overflow="visible" preserveAspectRatio="xMinYMax meet" aria-hidden="true" focusable="false">
            <path d="M0 8C250 55 520 140 780 250V330H735C495 186 235 112 0 66Z" fill="#FFFFFF" fill-opacity=".16" stroke="none"/>
            <path d="M0 66C235 112 495 186 735 300H700C478 208 222 138 0 92Z" fill="#C99A2E" fill-opacity=".85" stroke="none"/>
            <path d="M0 92C222 138 478 208 700 300L760 330H0Z" fill="#0A1A8C" stroke="none"/>
        </svg>
        <div class="eyebrow">Welcome to RM Staff Portal</div>
        <div class="foot">&copy; <?= date('Y'); ?> RISE MOTIVE Ltd</div>
    </section>

    <main class="side">
        <div class="box">
            <img class="logo" src="assets/images/rise.jpg?v=<?= (int) @filemtime(__DIR__ . '/assets/images/rise.jpg'); ?>" alt="RISE MOTIVE">
            <div class="kicker">RM Staff Portal</div>
            <h1><?= $step === 'verify' ? 'Check your email' : ($step === 'forgot' ? 'Forgot password' : ($step === 'reset' ? 'Choose a new password' : 'Staff sign in')); ?></h1>

            <?php if ($expired && !isset($error)) { ?>
            <div class="alert info" role="status"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Session expired. Please sign in again.</span></div>
            <?php } ?>
            <?php if ($notice && !isset($error)) { ?><div class="alert ok" role="status"><span><?= $h($notice); ?></span></div><?php } ?>
            <?php if (!empty($info) && !isset($error)) { ?><div class="alert ok" role="status"><span><?= $h($info); ?></span></div><?php } ?>
            <?php if (isset($error)) { ?>
            <div class="alert error" role="alert"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg><span><?= $h($error); ?></span></div>
            <?php } ?>

            <?php if ($step === 'verify' && $pend) { $lsTok = $_SESSION['ls_csrf']; /* NEW (spec 23): the code step */ ?>
            <p class="sub"><?= $pend['channel'] === 'sms' ? 'We sent a 6-digit code by SMS to ' : 'We sent a 6-digit code to '; ?><b><?= $h($pend['dest'] ?: ls_mask_email($pend['email'])); ?></b>. Enter it to finish signing in.</p>
            <form method="POST" action="login.php?step=verify" autocomplete="off">
                <input type="hidden" name="ls_csrf" value="<?= $h($lsTok); ?>">
                <label for="code">Verification code</label>
                <div class="field"><input class="code" id="code" name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" placeholder="••••••" required autofocus></div>
                <button type="submit" name="ls_do" value="verify" class="btn">Verify and sign in</button>
            </form>
            <form method="POST" action="login.php?step=verify" class="links"><input type="hidden" name="ls_csrf" value="<?= $h($lsTok); ?>">
                <button class="linkbtn" name="ls_do" value="resend" formnovalidate>Send a new code by email</button>
                <button class="linkbtn muted" name="ls_do" value="cancel" formnovalidate>Cancel</button>
                <?php if (ls_sms_allowed($conn, $pend)) { ?><div class="smsbox w-100" style="width:100%">Still no email? <button class="linkbtn" name="ls_do" value="sms" formnovalidate>I did not receive it — send the code by SMS to <?= $h(ls_mask_phone($pend['phone'])); ?></button></div>
                <?php } elseif ($pend['emails'] >= 1) { ?><div class="sub" style="margin:4px 0 0;width:100%">Check your spam folder. After <?= (int) ls_setting($conn, 'sms_after'); ?> emails you can ask for the code by SMS.</div><?php } ?>
            </form>
            <?php } elseif ($step === 'forgot') { ?>
            <p class="sub">Give the email of your MY MOTIVE account. We will send you a code to choose a new password.</p>
            <form method="POST" action="login.php?step=forgot"><input type="hidden" name="ls_csrf" value="<?= $h($_SESSION['ls_csrf']); ?>">
                <label for="email">Email</label>
                <div class="field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
                    <input type="email" id="email" name="email" placeholder="name@risemotive.com" value="<?= $h($_POST['email'] ?? ''); ?>" autocomplete="username" required autofocus></div>
                <button type="submit" name="ls_do" value="forgot" class="btn">Send the code</button>
            </form>
            <div class="links"><a class="linkbtn muted" href="login.php">Back to sign in</a></div>
            <?php } elseif ($step === 'reset' && $rpend) { $lsTok = $_SESSION['ls_csrf']; ?>
            <p class="sub">If <b><?= $h(ls_mask_email($rpend['email'])); ?></b> belongs to an active account, a 6-digit code was sent to it<?= $rpend['channel'] === 'sms' ? ' (and by SMS)' : ''; ?>. A blocked account must first be restored by an Administrator.</p>
            <form method="POST" action="login.php?step=reset" autocomplete="off"><input type="hidden" name="ls_csrf" value="<?= $h($lsTok); ?>">
                <label for="code">Code</label>
                <div class="field"><input class="code" id="code" name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" placeholder="••••••" required autofocus></div>
                <label for="np">New password</label>
                <div class="field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg><input type="password" id="np" name="new_password" minlength="8" autocomplete="new-password" placeholder="8+ characters, with a number" required></div>
                <label for="np2">New password again</label>
                <div class="field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg><input type="password" id="np2" name="new_password2" minlength="8" autocomplete="new-password" required></div>
                <button type="submit" name="ls_do" value="reset" class="btn">Save the new password</button>
            </form>
            <form method="POST" action="login.php?step=reset" class="links"><input type="hidden" name="ls_csrf" value="<?= $h($lsTok); ?>">
                <button class="linkbtn" name="ls_do" value="resend" formnovalidate>Send a new code</button>
                <button class="linkbtn muted" name="ls_do" value="cancel" formnovalidate>Cancel</button>
                <?php if ((int) $rpend['id'] > 0 && ls_sms_allowed($conn, $rpend)) { ?><div class="smsbox" style="width:100%">Still no email? <button class="linkbtn" name="ls_do" value="sms" formnovalidate>I did not receive it — send the code by SMS to <?= $h(ls_mask_phone($rpend['phone'])); ?></button></div><?php } ?>
            </form>
            <?php } else { ?>
            <form method="POST" action="login.php" autocomplete="on">
                <label for="email">Email</label>
                <div class="field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
                    <input type="email" id="email" name="email" placeholder="name@risemotive.com" value="<?= $h($_POST['email'] ?? ''); ?>" autocomplete="username" required autofocus>
                </div>
                <label for="password">Password</label>
                <div class="field"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
                    <input type="password" id="password" name="password" placeholder="Password" autocomplete="current-password" required>
                    <button type="button" class="eye" id="eye" aria-label="Show password"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button>
                </div>
                <button type="submit" name="login" class="btn">Sign in <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </form>

            <div class="help"><a class="linkbtn" href="login.php?step=forgot">Forgot password?</a></div>
            <?php } ?>
            <hr>
            <a class="cust" href="portal/">Customer? Go to the RM Customer Portal <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
        </div>
        <div class="sheet-foot">&copy; <?= date('Y'); ?> RISE MOTIVE Ltd &middot; RM Staff Portal</div>
    </main>
</div>
<script>
    (function () {
        var b = document.getElementById('eye'), p = document.getElementById('password');
        var open = b.innerHTML, shut = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18M10.6 6.1A10 10 0 0 1 12 6c6.4 0 10 6 10 6a17 17 0 0 1-3.2 3.8M6.6 7.6A17 17 0 0 0 2 12s3.6 6 10 6a9.6 9.6 0 0 0 4.2-.9"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';
        b.addEventListener('click', function () { var show = p.type === 'password'; p.type = show ? 'text' : 'password'; b.innerHTML = show ? shut : open; b.setAttribute('aria-label', show ? 'Hide password' : 'Show password'); p.focus(); });
    })();
</script>
</body>
</html>