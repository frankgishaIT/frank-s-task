<?php
/**
 * NEW FILE: includes/email_center.php — EMAIL MANAGEMENT (spec 23, Task 4E), built like SMS Management.
 *
 * Every automatic email of MY MOTIVE goes through em_notify(). For each email (an "event") an Administrator decides
 * in Communication > Email Management:
 *   - the subject and the message (with {placeholders}), and the format (branded RISE MOTIVE layout or simple);
 *   - whether it is sent at all (security emails — sign-in and reset codes — can never be switched off);
 *   - who receives it (the recipient categories allowed for it), copies to the Administrators and to fixed addresses;
 *   - when it is sent: at once, only within the sending hours, or N minutes after the event;
 *   - repeat rule: every time, once per record, or at most once per N hours per record and address.
 * Every change keeps a version and an audit line; every email (sent, failed, switched off, blocked, queued) is logged.
 * The standard wording is the one used before, so nothing changes until an Administrator edits a template.
 * The functions never throw: a mail problem never stops the action that triggered the email.
 */
require_once __DIR__ . '/mailer.php';
if (date_default_timezone_get() === 'UTC') { date_default_timezone_set('Africa/Kigali'); } // Rwanda time, also for scripts and the sign-in page

const EM_RECIPIENTS = ['employee' => 'Employees', 'admin' => 'Administrators & managers', 'customer' => 'Customers', 'tasker' => 'RM Taskers', 'applicant' => 'Applicants & students (Learning Centre)'];
const EM_KINDS = ['transactional' => 'Transactional', 'reminder' => 'Reminder', 'info' => 'Information', 'security' => 'Security (always sent)'];
const EM_STATUSES = ['sent' => 'Sent', 'failed' => 'Failed', 'queued' => 'Queued', 'disabled' => 'Not sent (switched off)', 'blocked' => 'Not sent (recipient not allowed)', 'duplicate' => 'Duplicate blocked', 'skipped' => 'Not sent (no address)', 'cancelled' => 'Cancelled'];
const EM_SETTING_DEFAULTS = ['enabled' => '1', 'footer' => 'RISE MOTIVE Ltd · Kigali, Rwanda · www.risemotive.rw', 'window_start' => '07:00', 'window_end' => '20:00', 'brand_color' => '#1E2FE0'];

/** Placeholders every email can use. */
function em_common_vars(): array
{
    return ['company' => ['Company name', 'RISE MOTIVE'], 'portal_url' => ['Customer Portal address', 'https://myspace.risemotive.rw/portal'], 'staff_url' => ['Staff portal address', 'https://myspace.risemotive.rw'],
            'website' => ['Website', 'www.risemotive.rw'], 'today' => ['Today\'s date', date('d M Y')]];
}

/**
 * The emails. to: recipient categories allowed (the first is the usual one). vars: placeholder => [meaning, sample];
 * html: placeholders whose value is already HTML (built by the module). kind: see EM_KINDS.
 */
function em_catalog(): array
{
    static $c = null;
    if ($c !== null) { return $c; }
    $code = ['code' => ['One-time code', '482913'], 'minutes' => ['Minutes valid', '10'], 'name' => ['First name of the person', 'Aline']];
    $c = [
        // Security (sign-in, password) — always sent, at once.
        'LOGIN_OTP' => ['name' => 'Sign-in verification code', 'module' => 'Security', 'trigger' => 'A staff member or a customer enters a correct password (second step of the sign-in)', 'to' => ['employee', 'customer'], 'kind' => 'security', 'required' => ['code'],
            'vars' => $code + ['portal' => ['Where they sign in', 'MY MOTIVE staff portal']],
            'subject' => 'Your RISE MOTIVE sign-in code: {code}',
            'body' => "Hello {name},\n\nYour sign-in verification code for the {portal} is:\n\n{code}\n\nIt expires in {minutes} minutes. If you did not try to sign in, change your password and tell RISE MOTIVE.\n\nNever share this code with anyone, even RISE MOTIVE staff."],
        'PASSWORD_RESET_CODE' => ['name' => 'Password reset code', 'module' => 'Security', 'trigger' => 'A staff member asks to reset a forgotten password', 'to' => ['employee'], 'kind' => 'security', 'required' => ['code'],
            'vars' => $code, 'subject' => 'Reset your MY MOTIVE password — code {code}',
            'body' => "Hello {name},\n\nUse this code to choose a new MY MOTIVE password:\n\n{code}\n\nIt expires in {minutes} minutes. If you did not ask for it, ignore this email: your password stays the same."],
        'PASSWORD_CHANGED' => ['name' => 'Password changed', 'module' => 'Security', 'trigger' => 'A staff member has reset their password', 'to' => ['employee'], 'kind' => 'security', 'required' => [],
            'vars' => ['name' => ['First name', 'Aline'], 'when' => ['Date and time', date('d M Y H:i')]], 'subject' => 'Your MY MOTIVE password was changed',
            'body' => "Hello {name},\n\nThe password of your MY MOTIVE account was changed on {when}.\n\nIf you did not do it, contact an Administrator at once."],
        'ACCOUNT_BLOCKED' => ['name' => 'Account blocked (to the Administrators)', 'module' => 'Security', 'trigger' => 'A staff account is blocked after repeated wrong passwords', 'to' => ['admin'], 'kind' => 'security', 'required' => [],
            'vars' => ['person' => ['Blocked employee', 'Aline Uwase'], 'email' => ['Their email', 'aline@risemotive.rw'], 'attempts' => ['Wrong passwords in a row', '3'], 'ip' => ['From the address', '41.186.0.10'], 'when' => ['Date and time', date('d M Y H:i')]],
            'subject' => 'MY MOTIVE: account of {person} blocked', 'body' => "The MY MOTIVE account of {person} ({email}) was blocked on {when} after {attempts} wrong passwords in a row (from {ip}).\n\nReview it and restore access in Employees > Sign-in security when it is safe."],
        'ACCOUNT_RESTORED' => ['name' => 'Account restored', 'module' => 'Security', 'trigger' => 'An Administrator restores a blocked staff account', 'to' => ['employee'], 'kind' => 'security', 'required' => [],
            'vars' => ['name' => ['First name', 'Aline'], 'by' => ['Restored by', 'Alice Admin']], 'subject' => 'Your MY MOTIVE account is active again',
            'body' => "Hello {name},\n\nYour MY MOTIVE account was restored by {by}. You can sign in again. If you forgot your password, use \"Forgot password?\" on the sign-in page."],
        // Everyday emails already sent by the modules (standard wording = what the module wrote before).
        'STAFF_NOTIFICATION' => ['format' => 'simple', 'name' => 'Staff notification copy', 'module' => 'Notifications', 'trigger' => 'Any in-app notification to an employee (approvals, tasks, alerts …) — the same text by email', 'to' => ['employee', 'admin'], 'kind' => 'info', 'required' => [],
            'vars' => ['name' => ['Employee name', 'Eric'], 'title' => ['Notification title', 'New task assigned'], 'message' => ['Notification text', 'You have been assigned "Call the client".']],
            'subject' => '{title}', 'body' => "Hi {name},\n\n{message}"],
        'PURCHASE_RECEIPT' => ['format' => 'simple', 'name' => 'Purchase receipt to the customer', 'module' => 'Sales', 'trigger' => 'A sale is recorded for a customer who has an email', 'to' => ['customer'], 'kind' => 'transactional', 'required' => [],
            'vars' => ['customer_name' => ['Customer name', 'Aline'], 'content' => ['Receipt details (table)', '…']], 'html' => ['content'],
            'subject' => 'Your purchase receipt', 'body' => '{content}'],
        'TASKER_EMAIL' => ['format' => 'simple', 'name' => 'RM Tasker emails (assignments, access, payments)', 'module' => 'Delegations', 'trigger' => 'An RM Tasker gets an assignment, portal access or a payment', 'to' => ['tasker'], 'kind' => 'transactional', 'required' => [],
            'vars' => ['name' => ['Tasker name', 'Jean'], 'subject' => ['Subject written by the module', 'Payment recorded for DL-0012'], 'content' => ['Message written by the module', '…']], 'html' => ['content'],
            'subject' => '{subject}', 'body' => '{content}'],
        'CERTIFICATE_ISSUED' => ['format' => 'simple', 'name' => 'Certificate sent to the employee', 'module' => 'RM SkillBank', 'trigger' => 'An approved certificate is sent', 'to' => ['employee'], 'kind' => 'transactional', 'required' => [],
            'vars' => ['name' => ['Employee name', 'Eric'], 'subject' => ['Subject written by the module', 'Your certificate from RISE MOTIVE'], 'content' => ['Message written by the module', '…']], 'html' => ['content'],
            'subject' => '{subject}', 'body' => '{content}'],
        'TIMETABLE_ALERT' => ['format' => 'simple', 'name' => 'Work Timetable alert', 'module' => 'Work Timetable', 'trigger' => 'A Work Timetable reminder or alert is emailed', 'to' => ['employee', 'admin'], 'kind' => 'reminder', 'required' => [],
            'vars' => ['name' => ['Employee name', 'Eric'], 'subject' => ['Alert title', 'Your schedule for tomorrow'], 'content' => ['Alert text', '…']], 'html' => ['content'],
            'subject' => '{subject}', 'body' => '{content}'],
        'LC_APPLICATION' => ['format' => 'simple', 'name' => 'Learning Centre application update', 'module' => 'Learning Centre', 'trigger' => 'An applicant\'s application changes status', 'to' => ['applicant'], 'kind' => 'transactional', 'required' => [],
            'vars' => ['name' => ['Applicant name', 'Aline'], 'subject' => ['Subject written by the module', 'RM Learning Centre — application LC-0012'], 'content' => ['Message written by the module', '…']], 'html' => ['content'],
            'subject' => '{subject}', 'body' => '{content}'],
        'LC_TRACK_CODE' => ['format' => 'simple', 'name' => 'Learning Centre tracking code', 'module' => 'Learning Centre', 'trigger' => 'An applicant opens their application on the website', 'to' => ['applicant'], 'kind' => 'security', 'required' => ['code'],
            'vars' => ['name' => ['Applicant name', 'Aline'], 'code' => ['One-time code', '482913']], 'subject' => 'Your RM Learning Centre code', 'body' => "Your code is {code} (valid 10 minutes)."],
    ];
    return $c;
}

/* ------------------------------------------------------------------ storage */

function em_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS em_settings (name VARCHAR(60) NOT NULL, value TEXT NULL, PRIMARY KEY (name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $v = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM em_settings WHERE name = 'schema'"));
        if ($v && $v[0] === '1') { return; }
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS em_templates (event VARCHAR(50) NOT NULL, subject VARCHAR(255) NOT NULL, body TEXT NOT NULL, format VARCHAR(10) NOT NULL DEFAULT 'branded',
            active TINYINT(1) NOT NULL DEFAULT 1, rules TEXT NULL, version INT(11) NOT NULL DEFAULT 1, updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (event)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS em_template_versions (id INT(11) NOT NULL AUTO_INCREMENT, event VARCHAR(50) NOT NULL, version INT(11) NOT NULL, subject VARCHAR(255) NOT NULL, body TEXT NOT NULL,
            format VARCHAR(10) NOT NULL, active TINYINT(1) NOT NULL, rules TEXT NULL, note VARCHAR(300) NULL, changed_by INT(11) NULL, changed_at DATETIME NULL, PRIMARY KEY (id), KEY event (event, version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS em_log (id INT(11) NOT NULL AUTO_INCREMENT, event VARCHAR(50) NOT NULL, to_email VARCHAR(190) NULL, to_name VARCHAR(160) NULL, recipient_type VARCHAR(20) NULL,
            subject VARCHAR(255) NULL, body MEDIUMTEXT NULL, status VARCHAR(12) NOT NULL, detail VARCHAR(300) NULL, ref_type VARCHAR(40) NULL, ref_id INT(11) NULL, user_id INT(11) NULL,
            template_version INT(11) NULL, created_at DATETIME NOT NULL, sent_at DATETIME NULL, PRIMARY KEY (id), KEY ev (event, created_at), KEY st (status, created_at), KEY ref (ref_type, ref_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS em_queue (id INT(11) NOT NULL AUTO_INCREMENT, log_id INT(11) NOT NULL, send_after DATETIME NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending',
            PRIMARY KEY (id), KEY due (status, send_after)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS em_audit (id INT(11) NOT NULL AUTO_INCREMENT, event VARCHAR(50) NULL, action VARCHAR(40) NOT NULL, details TEXT NULL, old_value TEXT NULL, new_value TEXT NULL,
            user_id INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY event (event)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        mysqli_query($conn, "DELETE FROM em_settings WHERE name = 'schema'");
        mysqli_query($conn, "INSERT INTO em_settings (name, value) VALUES ('schema', '1')");
    } catch (Throwable $e) { error_log('em_ensure: ' . $e->getMessage()); }
}

function em_ready(mysqli $conn): bool
{
    static $ok = null;
    if ($ok === true) { return true; }
    try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM em_settings WHERE name = 'schema'")); $ok = $r && $r[0] === '1'; } catch (Throwable $e) { $ok = false; }
    return $ok;
}

function em_setting(mysqli $conn, string $k): string
{
    static $cache = [];
    $key = spl_object_id($conn);
    if (!isset($cache[$key])) { $cache[$key] = []; try { foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT name, value FROM em_settings')) as $r) { $cache[$key][$r[0]] = (string) $r[1]; } } catch (Throwable $e) { } }
    return $cache[$key][$k] ?? (EM_SETTING_DEFAULTS[$k] ?? '');
}

function em_setting_set(mysqli $conn, string $k, string $v): void
{
    $s = mysqli_prepare($conn, 'DELETE FROM em_settings WHERE name = ?'); mysqli_stmt_bind_param($s, 's', $k); mysqli_stmt_execute($s);
    $s = mysqli_prepare($conn, 'INSERT INTO em_settings (name, value) VALUES (?, ?)'); mysqli_stmt_bind_param($s, 'ss', $k, $v); mysqli_stmt_execute($s);
}

/** Standard rules of an email (what is stored in em_templates.rules). */
function em_default_rules(array $cat): array
{
    return ['audience' => $cat['to'], 'copy_admins' => 0, 'cc' => '', 'schedule' => 'immediate', 'delay' => 0, 'dedupe' => 'none', 'interval' => 0];
}

/** The template of an email (standard wording until an Administrator edits it). */
function em_tpl(mysqli $conn, string $event): ?array
{
    $cat = em_catalog()[$event] ?? null;
    if (!$cat) { return null; }
    $std = ['event' => $event, 'subject' => $cat['subject'], 'body' => $cat['body'], 'format' => $cat['format'] ?? 'branded', 'active' => 1, 'rules' => em_default_rules($cat), 'version' => 0, 'updated_by' => null, 'updated_at' => null, 'cat' => $cat, 'custom' => false];
    if (!em_ready($conn)) { return $std; }
    try {
        $s = mysqli_prepare($conn, 'SELECT * FROM em_templates WHERE event = ?'); mysqli_stmt_bind_param($s, 's', $event); mysqli_stmt_execute($s);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    } catch (Throwable $e) { return $std; }
    if (!$row) { return $std; }
    $rules = json_decode((string) $row['rules'], true) ?: [];
    $row['rules'] = array_merge(em_default_rules($cat), $rules);
    $row['cat'] = $cat; $row['custom'] = true;
    return $row;
}

/** Saves a template (new version + audit). Returns an error or null. */
function em_tpl_save(mysqli $conn, string $event, string $subject, string $body, string $format, int $active, array $rules, ?int $uid, string $note = ''): ?string
{
    em_ensure($conn);
    $cat = em_catalog()[$event] ?? null;
    if (!$cat) { return 'Unknown email.'; }
    $subject = trim($subject); $body = trim($body);
    if (mb_strlen($subject) < 2) { return 'Give the subject.'; }
    if (mb_strlen($body) < 2) { return 'Write the message.'; }
    $allowed = array_merge(array_keys($cat['vars']), array_keys(em_common_vars()));
    preg_match_all('/\{([a-z0-9_]+)\}/i', $subject . ' ' . $body, $m);
    $unknown = array_diff(array_unique($m[1]), $allowed);
    if ($unknown) { return 'Unknown placeholder(s): {' . implode('}, {', $unknown) . '}. Use only the ones listed.'; }
    foreach ($cat['required'] as $r) { if (strpos($subject . $body, '{' . $r . '}') === false) { return 'The message must contain {' . $r . '}.'; } }
    if ($cat['kind'] === 'security') { $active = 1; $rules['schedule'] = 'immediate'; $rules['dedupe'] = 'none'; $rules['audience'] = $cat['to']; }
    $rules['audience'] = array_values(array_intersect($cat['to'], (array) ($rules['audience'] ?? [])));
    if (!$rules['audience']) { return 'Choose at least one recipient category (or switch the email off).'; }
    $cc = array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) ($rules['cc'] ?? ''))));
    foreach ($cc as $a) { if (!filter_var($a, FILTER_VALIDATE_EMAIL)) { return 'Not a valid copy address: ' . $a; } }
    $rules['cc'] = implode(', ', array_slice($cc, 0, 5));
    $rules['schedule'] = in_array($rules['schedule'] ?? '', ['immediate', 'window', 'delay'], true) ? $rules['schedule'] : 'immediate';
    $rules['delay'] = max(0, min(10080, (int) ($rules['delay'] ?? 0)));
    $rules['dedupe'] = in_array($rules['dedupe'] ?? '', ['none', 'once', 'interval'], true) ? $rules['dedupe'] : 'none';
    $rules['interval'] = max(0, min(720, (int) ($rules['interval'] ?? 0)));
    $rules['copy_admins'] = !empty($rules['copy_admins']) ? 1 : 0;
    $format = $format === 'simple' ? 'simple' : 'branded';
    $old = em_tpl($conn, $event);
    $ver = (int) ($old['version'] ?? 0) + 1; $rj = json_encode($rules); $now = date('Y-m-d H:i:s');
    if ($old && $old['custom']) {
        $s = mysqli_prepare($conn, 'UPDATE em_templates SET subject = ?, body = ?, format = ?, active = ?, rules = ?, version = ?, updated_by = ?, updated_at = ? WHERE event = ?');
        mysqli_stmt_bind_param($s, 'sssisiiss', $subject, $body, $format, $active, $rj, $ver, $uid, $now, $event);
    } else {
        $s = mysqli_prepare($conn, 'INSERT INTO em_templates (event, subject, body, format, active, rules, version, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'ssssisiis', $event, $subject, $body, $format, $active, $rj, $ver, $uid, $now);
    }
    mysqli_stmt_execute($s);
    $s = mysqli_prepare($conn, 'INSERT INTO em_template_versions (event, version, subject, body, format, active, rules, note, changed_by, changed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $n = mb_substr($note, 0, 300); mysqli_stmt_bind_param($s, 'sisssissis', $event, $ver, $subject, $body, $format, $active, $rj, $n, $uid, $now); mysqli_stmt_execute($s);
    $diff = [];
    if ($old['subject'] !== $subject) { $diff[] = 'subject'; } if ($old['body'] !== $body) { $diff[] = 'message'; } if ((string) $old['format'] !== $format) { $diff[] = 'format'; }
    if ((int) $old['active'] !== $active) { $diff[] = $active ? 'switched on' : 'switched off'; } if (json_encode($old['rules']) !== $rj) { $diff[] = 'rules'; }
    em_audit($conn, $event, 'template_saved', 'Version ' . $ver . ($diff ? ': ' . implode(', ', $diff) : '') . ($n !== '' ? ' — ' . $n : ''), json_encode(['subject' => $old['subject'], 'active' => $old['active'], 'rules' => $old['rules']]), json_encode(['subject' => $subject, 'active' => $active, 'rules' => $rules]), $uid);
    return null;
}

function em_audit(mysqli $conn, ?string $event, string $action, string $details, ?string $old = null, ?string $new = null, ?int $uid = null): void
{
    try {
        $now = date('Y-m-d H:i:s'); $uid = $uid ?? (isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null);
        $s = mysqli_prepare($conn, 'INSERT INTO em_audit (event, action, details, old_value, new_value, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'sssssis', $event, $action, $details, $old, $new, $uid, $now); mysqli_stmt_execute($s);
    } catch (Throwable $e) { error_log('em_audit: ' . $e->getMessage()); }
}

/* ------------------------------------------------------------------ text */

function em_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

/** Fills {placeholders}. $html = true: values are escaped except the ones the catalogue marks as HTML. */
function em_fill(string $text, array $vars, array $htmlVars, bool $html): string
{
    $v = [];
    foreach (em_common_vars() as $k => $d) { $v[$k] = $d[1]; }
    foreach ($vars as $k => $x) { $v[trim((string) $k, '{}')] = is_scalar($x) || $x === null ? (string) $x : ''; }
    return (string) preg_replace_callback('/\{([a-z0-9_]+)\}/i', function ($m) use ($v, $htmlVars, $html) {
        $x = $v[$m[1]] ?? '';
        if (!$html) { return in_array($m[1], $htmlVars, true) ? trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $x)), ENT_QUOTES, 'UTF-8')) : $x; }
        return in_array($m[1], $htmlVars, true) ? $x : nl2br(em_e($x));
    }, $text);
}

/** Subject and HTML body of an email, in the chosen format. */
function em_render(mysqli $conn, array $tpl, array $vars): array
{
    $htmlVars = $tpl['cat']['html'] ?? [];
    $subject = mb_substr(trim(preg_replace('/\s+/', ' ', em_fill($tpl['subject'], $vars, $htmlVars, false))), 0, 250);
    $body = $tpl['body'];
    // the message is plain text with paragraphs; a placeholder that carries HTML keeps it
    $isHtml = (bool) preg_match('/^\s*\{(' . implode('|', array_map('preg_quote', $htmlVars ?: ['__none__'])) . ')\}\s*$/', $body);
    $inner = $isHtml ? em_fill($body, $vars, $htmlVars, true)
        : implode('', array_map(function ($p) use ($vars, $htmlVars) { return '<p style="margin:0 0 14px">' . em_fill($p, $vars, $htmlVars, true) . '</p>'; }, preg_split("/\n\s*\n/", trim($body))));
    // a code on its own line is shown large
    $inner = preg_replace('~<p style="margin:0 0 14px">(\d{4,8})</p>~', '<p style="margin:6px 0 18px;font-size:26px;font-weight:800;letter-spacing:6px;color:#0B1A8C">$1</p>', $inner);
    $footer = em_e(em_setting($conn, 'footer'));
    if (($tpl['format'] ?? 'branded') === 'simple') {
        $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1E2333;line-height:1.5">' . $inner . '<p style="color:#8A90A2;font-size:12px;margin-top:20px">' . $footer . '</p></div>';
    } else {
        $col = preg_match('/^#[0-9A-Fa-f]{6}$/', em_setting($conn, 'brand_color')) ? em_setting($conn, 'brand_color') : '#1E2FE0';
        $html = '<div style="background:#F4F6FB;padding:24px 12px;font-family:Arial,Helvetica,sans-serif"><table role="presentation" width="100%" style="max-width:580px;margin:0 auto;background:#fff;border-radius:10px;border-collapse:separate;overflow:hidden">'
            . '<tr><td style="background:' . $col . ';color:#fff;padding:16px 24px;font-weight:800;font-size:16px;letter-spacing:.06em">RISE MOTIVE</td></tr>'
            . '<tr><td style="padding:22px 24px;font-size:14px;color:#1E2333;line-height:1.55">' . $inner . '</td></tr>'
            . '<tr><td style="padding:12px 24px;border-top:1px solid #EEF0F5;color:#8A90A2;font-size:12px">' . $footer . '</td></tr></table></div>';
    }
    return [$subject !== '' ? $subject : 'RISE MOTIVE', $html];
}

/* ------------------------------------------------------------------ sending */

/** The Administrators' and managers' addresses (for "copy to the Administrators" and admin emails). */
function em_admin_addresses(mysqli $conn): array
{
    $o = [];
    try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT names, email FROM users WHERE is_active = 1 AND role = 'Admin' AND email IS NOT NULL AND email <> ''"), MYSQLI_ASSOC) as $u) { $o[strtolower($u['email'])] = $u['names']; } } catch (Throwable $e) { }
    return $o;
}

function em_log(mysqli $conn, string $event, ?string $email, ?string $name, string $subject, string $body, string $status, string $detail, array $ctx, ?array $tpl): int
{
    try {
        $now = date('Y-m-d H:i:s'); $sent = $status === 'sent' ? $now : null;
        $to = (string) ($ctx['to'] ?? ''); $rt = $ctx['ref_type'] ?? null; $ri = isset($ctx['ref_id']) ? (int) $ctx['ref_id'] : null; $u = isset($ctx['user']) ? (int) $ctx['user'] : (isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null);
        $v = $tpl ? (int) $tpl['version'] : null; $d = mb_substr($detail, 0, 300); $sb = mb_substr($subject, 0, 255);
        // security codes are never kept in the log text
        $keep = ($tpl['cat']['kind'] ?? '') === 'security' ? preg_replace('/\b\d{4,8}\b/', '••••••', $body) : $body;
        $sb = ($tpl['cat']['kind'] ?? '') === 'security' ? preg_replace('/\b\d{4,8}\b/', '••••••', $sb) : $sb;
        $s = mysqli_prepare($conn, 'INSERT INTO em_log (event, to_email, to_name, recipient_type, subject, body, status, detail, ref_type, ref_id, user_id, template_version, created_at, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'sssssssssiiiss', $event, $email, $name, $to, $sb, $keep, $status, $d, $rt, $ri, $u, $v, $now, $sent); mysqli_stmt_execute($s);
        return (int) mysqli_insert_id($conn);
    } catch (Throwable $e) { error_log('em_log: ' . $e->getMessage()); return 0; }
}

function em_sent_before(mysqli $conn, string $event, ?string $refType, ?int $refId, ?int $hours, string $email): bool
{
    if ($refType === null || $refId === null) { return false; }
    try {
        $sql = "SELECT 1 FROM em_log WHERE event = ? AND ref_type = ? AND ref_id = ? AND to_email = ? AND status IN ('sent', 'queued')" . ($hours !== null ? " AND created_at >= '" . date('Y-m-d H:i:s', time() - $hours * 3600) . "'" : '') . ' LIMIT 1';
        $s = mysqli_prepare($conn, $sql); mysqli_stmt_bind_param($s, 'ssis', $event, $refType, $refId, $email); mysqli_stmt_execute($s);
        return (bool) mysqli_fetch_row(mysqli_stmt_get_result($s));
    } catch (Throwable $e) { return false; }
}

/** Next opening of the sending hours, or null when it is open now. */
function em_next_window(mysqli $conn): ?string
{
    $a = em_setting($conn, 'window_start'); $b = em_setting($conn, 'window_end');
    if (!preg_match('/^\d{2}:\d{2}$/', $a) || !preg_match('/^\d{2}:\d{2}$/', $b) || $a === $b) { return null; }
    $now = date('H:i');
    if ($now >= $a && $now < $b) { return null; }
    return date('Y-m-d', strtotime($now < $a ? 'today' : 'tomorrow')) . ' ' . $a . ':00';
}

/** Sends one email (the real transport). */
function em_transport(string $email, string $name, string $subject, string $html): bool
{
    try { return send_email($email, $name, $subject, $html); } catch (Throwable $e) { error_log('em_transport: ' . $e->getMessage()); return false; }
}

/**
 * THE way modules send an automatic email. Returns true when it was sent (or queued).
 * $ctx: to (recipient category, required), ref_type, ref_id, user, no_copies (internal).
 */
function em_notify(mysqli $conn, string $event, ?string $email, ?string $name, array $vars, array $ctx = []): bool
{
    try {
        $tpl = em_tpl($conn, $event);
        if (!$tpl) { error_log('em_notify: unknown email ' . $event); return false; }
        $cat = $tpl['cat']; $r = $tpl['rules']; $sec = $cat['kind'] === 'security';
        [$subject, $html] = em_render($conn, $tpl, $vars);
        $email = trim((string) $email); $name = (string) ($name ?? '');
        $ready = em_ready($conn);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) { if ($ready) { em_log($conn, $event, $email ?: null, $name, $subject, $html, 'skipped', 'No valid email address', $ctx, $tpl); } return false; }
        if ($ready) {
            if (!$sec && em_setting($conn, 'enabled') !== '1') { em_log($conn, $event, $email, $name, $subject, $html, 'disabled', 'All automatic emails are switched off in Email Management', $ctx, $tpl); return false; }
            if (!$sec && !(int) $tpl['active']) { em_log($conn, $event, $email, $name, $subject, $html, 'disabled', 'This email is switched off in Email Management', $ctx, $tpl); return false; }
            $to = (string) ($ctx['to'] ?? $cat['to'][0]);
            if (!in_array($to, (array) $r['audience'], true)) { em_log($conn, $event, $email, $name, $subject, $html, 'blocked', 'Recipient category "' . (EM_RECIPIENTS[$to] ?? $to) . '" does not receive this email', $ctx, $tpl); return false; }
            if (!$sec && $r['dedupe'] !== 'none' && em_sent_before($conn, $event, $ctx['ref_type'] ?? null, isset($ctx['ref_id']) ? (int) $ctx['ref_id'] : null, $r['dedupe'] === 'interval' ? max(1, (int) $r['interval']) : null, $email)) {
                em_log($conn, $event, $email, $name, $subject, $html, 'duplicate', $r['dedupe'] === 'once' ? 'Already sent for this record' : 'Already sent in the last ' . (int) $r['interval'] . ' hour(s)', $ctx, $tpl); return false;
            }
        }
        // the recipients: the person, then the copies (Administrators, fixed addresses)
        $list = [[$email, $name, $ctx['to'] ?? $cat['to'][0]]];
        if ($ready && empty($ctx['no_copies']) && !$sec) {
            if (!empty($r['copy_admins'])) { foreach (em_admin_addresses($conn) as $a => $n) { if ($a !== strtolower($email)) { $list[] = [$a, $n, 'admin']; } } }
            foreach (array_filter(array_map('trim', explode(',', (string) $r['cc']))) as $a) { if (strtolower($a) !== strtolower($email)) { $list[] = [$a, '', 'copy']; } }
        }
        $when = null;
        if ($ready && !$sec) {
            if ($r['schedule'] === 'delay' && (int) $r['delay'] > 0) { $when = date('Y-m-d H:i:s', time() + 60 * (int) $r['delay']); }
            elseif ($r['schedule'] === 'window') { $when = em_next_window($conn); }
        }
        $ok = false;
        foreach ($list as $i => [$addr, $nm, $type]) {
            $c2 = ['to' => $type] + $ctx;
            if ($when !== null) {
                $lid = em_log($conn, $event, $addr, $nm, $subject, $html, 'queued', 'Waiting until ' . $when . ($r['schedule'] === 'delay' ? ' (' . (int) $r['delay'] . ' min after the event)' : ' (sending hours)'), $c2, $tpl);
                if ($lid) { mysqli_query($conn, "INSERT INTO em_queue (log_id, send_after) VALUES ($lid, '" . mysqli_real_escape_string($conn, $when) . "')"); }
                if ($i === 0) { $ok = (bool) $lid; }
                continue;
            }
            $sentOk = em_transport($addr, $nm, $i === 0 ? $subject : ($subject . ($type === 'admin' ? ' (copy)' : '')), $html);
            if ($ready) { em_log($conn, $event, $addr, $nm, $subject, $html, $sentOk ? 'sent' : 'failed', $sentOk ? '' : 'The mail server refused or could not be reached', $c2, $tpl); }
            if ($i === 0) { $ok = $sentOk; }
        }
        if ($ready && $when === null) { em_queue_run($conn, 5); } // send what is due, a few at a time
        return $ok;
    } catch (Throwable $e) { error_log('em_notify ' . $event . ': ' . $e->getMessage()); return false; }
}

/** Sends the queued emails that are due (called on each email, by Email Management and by the daily task). */
function em_queue_run(mysqli $conn, int $max = 30): int
{
    static $running = false;
    if ($running || !em_ready($conn)) { return 0; }
    $running = true; $n = 0;
    try {
        $now = date('Y-m-d H:i:s');
        $due = mysqli_fetch_all(mysqli_query($conn, "SELECT q.id qid, l.* FROM em_queue q JOIN em_log l ON l.id = q.log_id WHERE q.status = 'pending' AND q.send_after <= '$now' ORDER BY q.send_after LIMIT " . (int) $max), MYSQLI_ASSOC);
        foreach ($due as $d) {
            mysqli_query($conn, "UPDATE em_queue SET status = 'done' WHERE id = " . (int) $d['qid'] . " AND status = 'pending'");
            if (mysqli_affected_rows($conn) < 1) { continue; }
            $ok = em_transport((string) $d['to_email'], (string) $d['to_name'], (string) $d['subject'], (string) $d['body']);
            $st = $ok ? 'sent' : 'failed'; $det = $ok ? 'Sent from the queue' : 'The mail server refused or could not be reached';
            $s = mysqli_prepare($conn, 'UPDATE em_log SET status = ?, detail = ?, sent_at = ? WHERE id = ?'); $sa = $ok ? date('Y-m-d H:i:s') : null; $id = (int) $d['id'];
            mysqli_stmt_bind_param($s, 'sssi', $st, $det, $sa, $id); mysqli_stmt_execute($s);
            $n++;
        }
    } catch (Throwable $e) { error_log('em_queue_run: ' . $e->getMessage()); }
    $running = false;
    return $n;
}

/**
 * Bridge for the emails the modules already build themselves (subject + HTML): they go through the template of
 * $event ({subject}, {content}, {name}), so Administrators can switch them off, reword them, copy, delay or limit them.
 */
function em_send_built(mysqli $conn, string $event, string $email, string $name, string $subject, string $html, array $ctx = [], array $extraVars = []): bool
{
    return em_notify($conn, $event, $email, $name, ['subject' => $subject, 'content' => $html, 'name' => $name, 'customer_name' => $name] + $extraVars, $ctx);
}