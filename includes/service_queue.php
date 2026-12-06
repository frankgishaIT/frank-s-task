<?php
/**
 * NEW FILE: includes/service_queue.php — RM SERVICE QUEUE (spec 18, Task 1): customer service tickets.
 *
 * Channels: the existing Customer Portal (signed-in customers), a public link / QR code (no account), and staff who
 * register a ticket on behalf of a customer (phone, walk-in, WhatsApp …). Every ticket records where the request
 * came from (source), gets a number that runs per day and never repeats (SQ-YYYYMMDD-001, across all branches and
 * channels), and has a status: Pending (waiting for an employee) → Assigned → In Progress → Completed, or Cancelled /
 * No Show.
 *
 * Assignment (automatic, overridable by staff with service_queue.assign):
 *   candidates  active employees in the serving roles, of the ticket's branch, not on approved leave today, and —
 *               when "only checked-in staff" is on — checked in today and not checked out;
 *   occupied    an employee serving a customer (In Progress), or with as many customers lined up as allowed
 *               (default 1, i.e. only idle employees), is never given a new customer: the ticket waits as Pending
 *               and is given to the first employee who becomes free;
 *   skills      when the service is known and linked to skills (SkillBank → Service skills), employees with a VERIFIED
 *               skill come first; others are never presented as verified specialists (skill_verified = 0);
 *   balance     then the employee who handled the fewest tickets today.
 * Times: registration, assignment, start, completion and delays are recorded; the expected assistance time is set
 * on registration, sent to the customer and re-estimated when it changes. A ticket not started by its expected time,
 * or served much longer than the service's usual time, is flagged as delayed (once) and the supervisors are told.
 */

require_once __DIR__ . '/sms_center.php';
require_once __DIR__ . '/notification_helper.php'; // notifyUser(): employees and supervisors are told in MY MOTIVE

const SQ_STATUSES = ['Pending', 'Assigned', 'In Progress', 'Completed', 'Cancelled', 'No Show'];
const SQ_OPEN = ['Pending', 'Assigned', 'In Progress'];
const SQ_SOURCES = ['Phone Call', 'Walk-in', 'WhatsApp', 'X (Twitter)', 'TikTok', 'Facebook', 'Instagram', 'Website', 'Customer Portal', 'QR Code', 'Referral', 'Other'];
/** Public link ?src= codes (each channel gets its own link, so the source is captured automatically). */
const SQ_SRC_CODES = ['qr' => 'QR Code', 'whatsapp' => 'WhatsApp', 'x' => 'X (Twitter)', 'tiktok' => 'TikTok', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'web' => 'Website', 'referral' => 'Referral'];
const SQ_CANCEL_REASONS = ['Customer left / did not come', 'Customer cancelled', 'Duplicate ticket', 'Request handled elsewhere', 'Wrong branch or service', 'Other'];
const SQ_DEFAULTS = ['service_minutes' => '15', 'assist_minutes' => '5', 'per_employee' => '1', 'require_checkin' => '1', 'serving_roles' => 'Employee,Manager',
    'public_enabled' => '1', 'overrun_factor' => '1.5', 'public_per_hour' => '5'];

function sq_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function sq_now(): string { return date('Y-m-d H:i:s'); }

function sq_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS sq_settings (k VARCHAR(40) NOT NULL, v TEXT NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS sq_service_times (product_id INT(11) NOT NULL, minutes INT(11) NOT NULL, updated_by INT(11) NULL, updated_at DATETIME NULL,
        PRIMARY KEY (product_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS sq_tickets (id INT(11) NOT NULL AUTO_INCREMENT, number VARCHAR(24) NOT NULL, day DATE NOT NULL, seq INT(11) NOT NULL,
        token CHAR(32) NOT NULL, channel VARCHAR(10) NOT NULL, source VARCHAR(30) NOT NULL, source_other VARCHAR(80) NULL, branch_id INT(11) NULL,
        customer_id INT(11) NULL, name VARCHAR(120) NOT NULL, phone VARCHAR(20) NULL, product_id INT(11) NULL, request_text VARCHAR(600) NULL,
        status VARCHAR(12) NOT NULL DEFAULT \'Pending\', assigned_to INT(11) NULL, assigned_by INT(11) NULL, assign_mode VARCHAR(10) NULL, assign_note VARCHAR(255) NULL,
        skill_verified TINYINT(1) NOT NULL DEFAULT 0, service_minutes INT(11) NOT NULL DEFAULT 15, expected_at DATETIME NULL, first_expected_at DATETIME NULL,
        registered_at DATETIME NOT NULL, assigned_at DATETIME NULL, started_at DATETIME NULL, completed_at DATETIME NULL, closed_at DATETIME NULL,
        delay_flagged_at DATETIME NULL, overrun_flagged_at DATETIME NULL, delay_reason VARCHAR(255) NULL, outcome VARCHAR(600) NULL, cancel_reason VARCHAR(255) NULL,
        created_by INT(11) NULL, ip VARCHAR(45) NULL,
        PRIMARY KEY (id), UNIQUE KEY number (number), UNIQUE KEY dayseq (day, seq), UNIQUE KEY token (token), KEY st (status), KEY ass (assigned_to, status), KEY br (branch_id, day), KEY cust (customer_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS sq_events (id INT(11) NOT NULL AUTO_INCREMENT, ticket_id INT(11) NOT NULL, at DATETIME NOT NULL, actor_type VARCHAR(10) NOT NULL,
        actor_id INT(11) NULL, action VARCHAR(40) NOT NULL, note VARCHAR(500) NULL, PRIMARY KEY (id), KEY t (ticket_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function sq_setting(mysqli $conn, string $k): string
{
    sq_ensure($conn);
    static $c = null;
    if ($c === null) { $c = []; $r = mysqli_query($conn, 'SELECT k, v FROM sq_settings'); while ($r && ($x = mysqli_fetch_assoc($r))) { $c[$x['k']] = (string) $x['v']; } }
    return $c[$k] ?? (SQ_DEFAULTS[$k] ?? '');
}

function sq_setting_set(mysqli $conn, string $k, string $v): void
{
    sq_ensure($conn);
    $s = mysqli_prepare($conn, 'REPLACE INTO sq_settings (k, v) VALUES (?, ?)'); mysqli_stmt_bind_param($s, 'ss', $k, $v); mysqli_stmt_execute($s);
}

function sq_event(mysqli $conn, int $tid, string $actorType, ?int $actor, string $action, ?string $note = null): void
{
    $now = sq_now(); $n = $note !== null ? mb_substr($note, 0, 500) : null;
    $s = mysqli_prepare($conn, 'INSERT INTO sq_events (ticket_id, at, actor_type, actor_id, action, note) VALUES (?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'ississ', $tid, $now, $actorType, $actor, $action, $n); mysqli_stmt_execute($s);
}

function sq_get(mysqli $conn, int $id): ?array
{
    sq_ensure($conn);
    $r = mysqli_query($conn, 'SELECT t.*, p.product_name, u.names employee, b.name branch_name FROM sq_tickets t LEFT JOIN products p ON p.id = t.product_id
        LEFT JOIN users u ON u.id = t.assigned_to LEFT JOIN branches b ON b.id = t.branch_id WHERE t.id = ' . $id);
    return ($r ? mysqli_fetch_assoc($r) : null) ?: null;
}

function sq_by_token(mysqli $conn, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) { return null; }
    sq_ensure($conn);
    $r = mysqli_query($conn, "SELECT id FROM sq_tickets WHERE token = '$token'");
    $x = $r ? mysqli_fetch_row($r) : null;
    return $x ? sq_get($conn, (int) $x[0]) : null;
}

function sq_events(mysqli $conn, int $id): array
{
    return mysqli_fetch_all(mysqli_query($conn, 'SELECT e.*, u.names FROM sq_events e LEFT JOIN users u ON u.id = e.actor_id AND e.actor_type = \'staff\' WHERE e.ticket_id = ' . $id . ' ORDER BY e.id'), MYSQLI_ASSOC);
}

/** Usual service time (minutes) of a service; the general time when the service is not known or not set. */
function sq_service_minutes(mysqli $conn, ?int $productId): int
{
    if ($productId) { $r = mysqli_query($conn, 'SELECT minutes FROM sq_service_times WHERE product_id = ' . $productId); $x = $r ? mysqli_fetch_row($r) : null; if ($x) { return max(1, (int) $x[0]); } }
    return max(1, (int) sq_setting($conn, 'service_minutes'));
}

/** Public base URL (tracking links in SMS). */
function sq_base(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || !in_array($_SERVER['HTTP_HOST'] ?? '', ['localhost', '127.0.0.1', ''], true);
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'myspace.risemotive.rw') . (defined('BASE_URL') ? BASE_URL : '');
}
function sq_track_url(array $t): string { return sq_base() . '/queue/track.php?t=' . $t['token']; }
function sq_public_url(string $src = '', int $branch = 0): string
{
    $q = array_filter(['src' => $src, 'b' => $branch ?: null]);
    return sq_base() . '/queue/' . ($q ? '?' . http_build_query($q) : '');
}

/** Source from a public link: ?src= code, else the website the visitor came from, else Website. */
function sq_detect_source(?string $code, ?string $referer): string
{
    if ($code && isset(SQ_SRC_CODES[$code])) { return SQ_SRC_CODES[$code]; }
    $h = strtolower((string) parse_url((string) $referer, PHP_URL_HOST));
    foreach (['whatsapp' => 'WhatsApp', 'wa.me' => 'WhatsApp', 'facebook' => 'Facebook', 'fb.' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 't.co' => 'X (Twitter)', 'twitter' => 'X (Twitter)', 'x.com' => 'X (Twitter)'] as $k => $v) {
        if ($h !== '' && strpos($h, $k) !== false) { return $v; }
    }
    return 'Website';
}

/* ------------------------------------------------------------------ employees and assignment */

/** Employees who may serve customers at this branch now: id => [names, available, why]. */
function sq_candidates(mysqli $conn, ?int $branchId): array
{
    $roles = array_values(array_filter(array_map('trim', explode(',', sq_setting($conn, 'serving_roles')))));
    if (!$roles) { $roles = ['Employee', 'Manager']; }
    $in = implode(',', array_map(function ($r) use ($conn) { return "'" . mysqli_real_escape_string($conn, $r) . "'"; }, $roles));
    $today = date('Y-m-d');
    $users = mysqli_fetch_all(mysqli_query($conn, "SELECT id, names, branch_id FROM users WHERE is_active = 1 AND role IN ($in) ORDER BY id"), MYSQLI_ASSOC);
    $branchOn = false;
    if ($branchId && is_file(__DIR__ . '/branch_helpers.php')) { require_once __DIR__ . '/branch_helpers.php'; try { $branchOn = br_enabled($conn) && count(br_all($conn, false)) > 1; } catch (Throwable $e) { $branchOn = false; } }
    $leave = []; $r = mysqli_query($conn, "SELECT user_id FROM leave_requests WHERE status = 'Approved' AND start_date <= '$today' AND end_date >= '$today'");
    while ($r && ($x = mysqli_fetch_row($r))) { $leave[(int) $x[0]] = true; }
    $att = []; $r = mysqli_query($conn, "SELECT user_id, check_in, check_out FROM attendance WHERE attendance_date = '$today'");
    while ($r && ($x = mysqli_fetch_assoc($r))) { $att[(int) $x['user_id']] = $x; }
    $needIn = sq_setting($conn, 'require_checkin') === '1';
    $out = [];
    foreach ($users as $u) {
        $id = (int) $u['id'];
        if ($branchOn) {
            $ids = []; try { $ids = br_assigned_ids($conn, $id); } catch (Throwable $e) {}
            if (!$ids && $u['branch_id']) { $ids = [(int) $u['branch_id']]; }
            if ($ids && !in_array((int) $branchId, $ids, true)) { continue; }
        }
        $why = null;
        if (isset($leave[$id])) { $why = 'on leave today'; }
        elseif (isset($att[$id]) && !empty($att[$id]['check_out'])) { $why = 'checked out'; }
        elseif ($needIn && (!isset($att[$id]) || empty($att[$id]['check_in']))) { $why = 'not checked in today'; }
        $out[$id] = ['id' => $id, 'names' => $u['names'], 'available' => $why === null, 'why' => $why];
    }
    return $out;
}

/** Workload now: id => ['serving' => ticket row|null, 'waiting' => n, 'waiting_minutes' => n, 'today' => n handled/assigned today]. */
function sq_load(mysqli $conn, array $ids): array
{
    $o = [];
    foreach ($ids as $i) { $o[(int) $i] = ['serving' => null, 'waiting' => 0, 'waiting_minutes' => 0, 'today' => 0]; }
    if (!$ids) { return $o; }
    $list = implode(',', array_map('intval', $ids)); $today = date('Y-m-d');
    $r = mysqli_query($conn, "SELECT id, assigned_to, status, started_at, service_minutes, day FROM sq_tickets WHERE assigned_to IN ($list) AND (status IN ('Assigned', 'In Progress') OR day = '$today')");
    while ($r && ($t = mysqli_fetch_assoc($r))) {
        $u = (int) $t['assigned_to'];
        if ($t['day'] === $today) { $o[$u]['today']++; }
        if ($t['status'] === 'In Progress') { $o[$u]['serving'] = $t; }
        elseif ($t['status'] === 'Assigned') { $o[$u]['waiting']++; $o[$u]['waiting_minutes'] += (int) $t['service_minutes']; }
    }
    return $o;
}

/** Minutes until an employee can start a NEW customer (what they are serving + who already waits for them). */
function sq_minutes_until_free(array $load): int
{
    $m = $load['waiting_minutes'];
    if ($load['serving']) { $end = strtotime($load['serving']['started_at']) + 60 * (int) $load['serving']['service_minutes']; $m += max(2, (int) ceil(($end - time()) / 60)); }
    return $m;
}

/** Employee ids with a verified skill used by this service (SkillBank). [] when the service is general or not linked. */
function sq_verified(mysqli $conn, ?int $productId, array $ids): array
{
    if (!$productId || !$ids || !is_file(__DIR__ . '/sb_utilization.php')) { return []; }
    try {
        require_once __DIR__ . '/sb_utilization.php';
        $skills = array_keys(sku_service_skills($conn, $productId));
        if (!$skills) { return []; }
        $st = "'" . implode("','", SB_CONFIRMED) . "'";
        $r = mysqli_query($conn, "SELECT DISTINCT person_id FROM sb_person_skills WHERE person_type = 'employee' AND status IN ($st) AND skill_id IN (" . implode(',', array_map('intval', $skills)) . ') AND person_id IN (' . implode(',', array_map('intval', $ids)) . ')');
        $o = []; while ($r && ($x = mysqli_fetch_row($r))) { $o[(int) $x[0]] = true; }
        return $o;
    } catch (Throwable $e) { return []; }
}

/** Does this service need a skill at all (so a "verified" mark means something)? */
function sq_service_has_skills(mysqli $conn, ?int $productId): bool
{
    if (!$productId || !is_file(__DIR__ . '/sb_utilization.php')) { return false; }
    try { require_once __DIR__ . '/sb_utilization.php'; return (bool) sku_service_skills($conn, $productId); } catch (Throwable $e) { return false; }
}

/**
 * The best employee for a ticket now, or null (everyone occupied / unavailable).
 * Returns ['id', 'names', 'verified' => bool, 'reason' => text].
 */
function sq_pick(mysqli $conn, array $t, array $exclude = []): ?array
{
    $cands = array_filter(sq_candidates($conn, $t['branch_id'] !== null ? (int) $t['branch_id'] : null), function ($c) use ($exclude) { return $c['available'] && !in_array($c['id'], $exclude, true); });
    if (!$cands) { return null; }
    // free = not serving anyone now, and fewer customers lined up than allowed per employee (default 1: only idle employees)
    $load = sq_load($conn, array_keys($cands)); $max = max(1, (int) sq_setting($conn, 'per_employee'));
    $free = array_filter($cands, function ($c) use ($load, $max) { $l = $load[$c['id']]; return !$l['serving'] && $l['waiting'] < $max; });
    if (!$free) { return null; }
    $ver = sq_verified($conn, $t['product_id'] !== null ? (int) $t['product_id'] : null, array_keys($free));
    usort($free, function ($a, $b) use ($ver, $load) {
        $va = isset($ver[$a['id']]) ? 0 : 1; $vb = isset($ver[$b['id']]) ? 0 : 1;
        if ($va !== $vb) { return $va <=> $vb; }
        if ($load[$a['id']]['waiting'] !== $load[$b['id']]['waiting']) { return $load[$a['id']]['waiting'] <=> $load[$b['id']]['waiting']; }
        if ($load[$a['id']]['today'] !== $load[$b['id']]['today']) { return $load[$a['id']]['today'] <=> $load[$b['id']]['today']; }
        return $a['id'] <=> $b['id'];
    });
    $p = $free[0]; $isV = isset($ver[$p['id']]);
    $why = $isV ? 'Verified skill for this service (RM SkillBank); free now' : ($ver === [] && sq_service_has_skills($conn, $t['product_id'] !== null ? (int) $t['product_id'] : null)
        ? 'No free employee with a verified skill for this service: normal assignment (not a verified specialist)' : 'Free now; fewest customers today');
    return ['id' => $p['id'], 'names' => $p['names'], 'verified' => $isV, 'reason' => $why];
}

/** Expected assistance time for a ticket that waits for a free employee (rough: next employee to be free + queue before it). */
function sq_estimate_pending(mysqli $conn, array $t): string
{
    $cands = array_filter(sq_candidates($conn, $t['branch_id'] !== null ? (int) $t['branch_id'] : null), function ($c) { return $c['available']; });
    $svc = (int) $t['service_minutes'];
    if (!$cands) { return date('Y-m-d H:i:s', time() + 60 * max(30, 2 * $svc)); } // nobody on duty: a cautious estimate, re-estimated when staff check in
    $load = sq_load($conn, array_keys($cands));
    $frees = array_map('sq_minutes_until_free', $load); sort($frees);
    $ahead = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sq_tickets WHERE status = 'Pending' AND id < " . (int) $t['id'] . ($t['branch_id'] !== null ? ' AND branch_id = ' . (int) $t['branch_id'] : '')))[0];
    $n = count($frees); $slot = $frees[$ahead % $n] + intdiv($ahead, $n) * $svc;
    return date('Y-m-d H:i:s', time() + 60 * max((int) sq_setting($conn, 'assist_minutes'), $slot));
}

/** Gives the ticket to an employee (automatic or by a supervisor), records it, tells the employee and the customer. */
function sq_assign(mysqli $conn, int $tid, int $uid, ?int $actor, string $mode, string $note, bool $verified): void
{
    $t = sq_get($conn, $tid);
    if (!$t || !in_array($t['status'], ['Pending', 'Assigned'], true)) { return; }
    $load = sq_load($conn, [$uid]);
    $mins = max((int) sq_setting($conn, 'assist_minutes'), sq_minutes_until_free($load[$uid]));
    $exp = date('Y-m-d H:i:s', time() + 60 * $mins); $now = sq_now(); $v = $verified ? 1 : 0; $n = mb_substr($note, 0, 255);
    $s = mysqli_prepare($conn, "UPDATE sq_tickets SET status = 'Assigned', assigned_to = ?, assigned_by = ?, assign_mode = ?, assign_note = ?, skill_verified = ?, assigned_at = ?, expected_at = ?, delay_flagged_at = NULL WHERE id = ?");
    mysqli_stmt_bind_param($s, 'iississi', $uid, $actor, $mode, $n, $v, $now, $exp, $tid); mysqli_stmt_execute($s);
    $name = (string) mysqli_fetch_row(mysqli_query($conn, 'SELECT names FROM users WHERE id = ' . $uid))[0];
    sq_event($conn, $tid, $actor ? 'staff' : 'system', $actor, $t['assigned_to'] ? 'reassigned' : 'assigned', $name . ($verified ? ' (verified skill)' : '') . ' · ' . $note);
    if (function_exists('notifyUser')) {
        try { notifyUser($conn, $uid, 'Customer ticket ' . $t['number'], $t['name'] . ' — ' . ($t['product_name'] ?: 'general request') . '. Expected to be assisted by ' . date('H:i', strtotime($exp)) . '. Open RM Service Queue.'); } catch (Throwable $e) {}
    }
    $t2 = sq_get($conn, $tid);
    sq_notify_customer($conn, $t2, 'assigned');
}

/** Gives waiting (Pending) tickets to employees who are free, oldest first. Returns how many were assigned. */
function sq_dispatch(mysqli $conn, int $limit = 50): int
{
    sq_ensure($conn);
    $n = 0;
    $r = mysqli_query($conn, "SELECT id FROM sq_tickets WHERE status = 'Pending' ORDER BY registered_at, id LIMIT " . (int) $limit);
    $ids = []; while ($r && ($x = mysqli_fetch_row($r))) { $ids[] = (int) $x[0]; }
    foreach ($ids as $id) {
        $t = sq_get($conn, $id); if (!$t || $t['status'] !== 'Pending') { continue; }
        $p = sq_pick($conn, $t);
        if ($p) { sq_assign($conn, $id, $p['id'], null, 'auto', $p['reason'], $p['verified']); $n++; }
    }
    return $n;
}

/**
 * Registers a ticket. $d: channel (portal / public / staff), source, source_other, branch_id, customer_id, name, phone,
 * product_id, request_text, created_by, ip, assign_to (staff choice, optional), assign_note.
 * Returns [ticket id, error].
 */
function sq_create(mysqli $conn, array $d): array
{
    sq_ensure($conn);
    $name = mb_substr(trim((string) ($d['name'] ?? '')), 0, 120);
    $phone = preg_replace('/[^\d+]/', '', (string) ($d['phone'] ?? ''));
    $source = (string) ($d['source'] ?? '');
    $other = $source === 'Other' ? mb_substr(trim((string) ($d['source_other'] ?? '')), 0, 80) : null;
    $text = mb_substr(trim((string) ($d['request_text'] ?? '')), 0, 600);
    $pid = (int) ($d['product_id'] ?? 0) ?: null;
    $cid = (int) ($d['customer_id'] ?? 0) ?: null;
    $branch = (int) ($d['branch_id'] ?? 0) ?: null;
    if (!in_array($source, SQ_SOURCES, true)) { return [0, 'Choose where the request came from.']; }
    if ($source === 'Other' && mb_strlen((string) $other) < 3) { return [0, 'Say where the request came from ("Other").']; }
    if ($name === '' && $cid) { $name = (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT name FROM customers WHERE id = ' . $cid))[0] ?? ''); }
    if ($phone === '' && $cid) { $phone = (string) (mysqli_fetch_row(mysqli_query($conn, 'SELECT phone FROM customers WHERE id = ' . $cid))[0] ?? ''); }
    if (mb_strlen($name) < 2) { return [0, 'Give the customer\'s name.']; }
    if ($phone !== '' && !preg_match('/^\+?\d{9,15}$/', $phone)) { return [0, 'The phone number has 9 to 15 digits.']; }
    if (!$pid && mb_strlen($text) < 3) { return [0, 'Choose the service, or describe what the customer needs.']; }
    if ($pid && !mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM products WHERE is_active = 1 AND id = ' . $pid))) { return [0, 'This service is not available.']; }
    if (!$cid && $phone !== '') { // link the ticket to the customer record when the phone number matches (no new customer is created here)
        $r = mysqli_query($conn, "SELECT id FROM customers WHERE phone = '" . mysqli_real_escape_string($conn, $phone) . "' LIMIT 1"); $x = $r ? mysqli_fetch_row($r) : null; if ($x) { $cid = (int) $x[0]; }
    }
    $mins = sq_service_minutes($conn, $pid); $now = sq_now(); $day = date('Y-m-d');
    $channel = in_array($d['channel'] ?? '', ['portal', 'public', 'staff'], true) ? $d['channel'] : 'staff';
    $by = (int) ($d['created_by'] ?? 0) ?: null; $ip = mb_substr((string) ($d['ip'] ?? ''), 0, 45) ?: null;
    $tid = 0;
    for ($try = 0; $try < 6 && !$tid; $try++) { // the number runs per day; two tickets at the same moment simply take the next one
        $seq = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(MAX(seq), 0) FROM sq_tickets WHERE day = '$day'"))[0] + 1 + $try;
        $num = 'SQ-' . date('Ymd') . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT); $tok = bin2hex(random_bytes(16));
        try {
            $s = mysqli_prepare($conn, 'INSERT INTO sq_tickets (number, day, seq, token, channel, source, source_other, branch_id, customer_id, name, phone, product_id, request_text, service_minutes, registered_at, created_by, ip)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $ph = $phone !== '' ? $phone : null;
            mysqli_stmt_bind_param($s, 'ssissssiississsis', $num, $day, $seq, $tok, $channel, $source, $other, $branch, $cid, $name, $ph, $pid, $text, $mins, $now, $by, $ip);
            if (mysqli_stmt_execute($s)) { $tid = (int) mysqli_insert_id($conn); }
        } catch (Throwable $e) { $tid = 0; }
    }
    if (!$tid) { return [0, 'The ticket could not be registered. Please try again.']; }
    sq_event($conn, $tid, $channel === 'staff' ? 'staff' : 'customer', $by, 'registered', 'Source: ' . $source . ($other ? ' (' . $other . ')' : '') . ' · channel: ' . $channel);
    $t = sq_get($conn, $tid);
    $choose = (int) ($d['assign_to'] ?? 0);
    if ($choose) { // a staff member chose the employee (override)
        $ver = sq_verified($conn, $pid, [$choose]);
        sq_assign($conn, $tid, $choose, $by, 'manual', 'Chosen by staff' . (!empty($d['assign_note']) ? ': ' . $d['assign_note'] : ''), isset($ver[$choose]));
    } else {
        $p = sq_pick($conn, $t);
        if ($p) { sq_assign($conn, $tid, $p['id'], null, 'auto', $p['reason'], $p['verified']); }
        else {
            $exp = sq_estimate_pending($conn, $t);
            mysqli_query($conn, "UPDATE sq_tickets SET expected_at = '$exp' WHERE id = $tid");
            sq_event($conn, $tid, 'system', null, 'waiting', 'Every available employee is occupied: the ticket waits for the first one free.');
        }
    }
    mysqli_query($conn, "UPDATE sq_tickets SET first_expected_at = expected_at WHERE id = $tid");
    sq_notify_customer($conn, sq_get($conn, $tid), 'registered');
    return [$tid, null];
}

/* ------------------------------------------------------------------ handling */

/** Employee or supervisor action. Returns [ok, message]. */
function sq_act(mysqli $conn, int $tid, string $act, int $uid, bool $isSupervisor, array $p = []): array
{
    $t = sq_get($conn, $tid);
    if (!$t) { return [false, 'Ticket not found.']; }
    $mine = (int) $t['assigned_to'] === $uid; $now = sq_now();
    if (!$mine && !$isSupervisor) { return [false, 'This ticket is not assigned to you.']; }
    if ($act === 'start') {
        if ($t['status'] !== 'Assigned') { return [false, 'Only an assigned ticket can be started.']; }
        if (!$mine) { return [false, 'Only the assigned employee starts serving the customer.']; }
        $busy = mysqli_fetch_row(mysqli_query($conn, "SELECT number FROM sq_tickets WHERE assigned_to = $uid AND status = 'In Progress' LIMIT 1"));
        if ($busy) { return [false, 'Finish ticket ' . $busy[0] . ' first (one customer at a time).']; }
        mysqli_query($conn, "UPDATE sq_tickets SET status = 'In Progress', started_at = '$now' WHERE id = $tid");
        $late = $t['expected_at'] && strtotime($now) > strtotime($t['expected_at']) + 60 ? (int) round((strtotime($now) - strtotime($t['expected_at'])) / 60) : 0;
        sq_event($conn, $tid, 'staff', $uid, 'started', $late ? 'Started ' . $late . ' min after the expected time' : 'Started on time');
        sq_notify_customer($conn, sq_get($conn, $tid), 'serving');
        return [true, 'You are now serving ' . $t['name'] . '.'];
    }
    if ($act === 'complete') {
        if ($t['status'] !== 'In Progress') { return [false, 'Start serving the customer first.']; }
        $o = mb_substr(trim((string) ($p['outcome'] ?? '')), 0, 600);
        if (mb_strlen($o) < 3) { return [false, 'Write what was done for the customer.']; }
        $s = mysqli_prepare($conn, "UPDATE sq_tickets SET status = 'Completed', completed_at = ?, closed_at = ?, outcome = ? WHERE id = ?"); mysqli_stmt_bind_param($s, 'sssi', $now, $now, $o, $tid); mysqli_stmt_execute($s);
        sq_event($conn, $tid, 'staff', $uid, 'completed', $o);
        sq_notify_customer($conn, sq_get($conn, $tid), 'completed');
        sq_dispatch($conn);
        return [true, 'Ticket completed.'];
    }
    if ($act === 'cancel' || $act === 'noshow') {
        if (!in_array($t['status'], SQ_OPEN, true)) { return [false, 'This ticket is already closed.']; }
        $why = (string) ($p['reason'] ?? ''); $other = mb_substr(trim((string) ($p['reason_other'] ?? '')), 0, 200);
        if ($act === 'cancel' && !in_array($why, SQ_CANCEL_REASONS, true)) { return [false, 'Choose the reason.']; }
        if ($act === 'cancel' && $why === 'Other' && mb_strlen($other) < 3) { return [false, 'Explain the reason.']; }
        $reason = $act === 'noshow' ? 'Customer did not come' : ($why === 'Other' ? 'Other: ' . $other : $why);
        $st = $act === 'noshow' ? 'No Show' : 'Cancelled';
        $s = mysqli_prepare($conn, 'UPDATE sq_tickets SET status = ?, closed_at = ?, cancel_reason = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'sssi', $st, $now, $reason, $tid); mysqli_stmt_execute($s);
        sq_event($conn, $tid, 'staff', $uid, strtolower($st), $reason);
        sq_notify_customer($conn, sq_get($conn, $tid), 'cancelled');
        sq_dispatch($conn);
        return [true, 'Ticket ' . strtolower($st) . '.'];
    }
    if ($act === 'handback') { // the employee cannot serve this customer: another one takes it
        if ($t['status'] !== 'Assigned' || !$mine) { return [false, 'Only a ticket assigned to you and not started can be handed back.']; }
        $why = mb_substr(trim((string) ($p['reason'] ?? '')), 0, 200);
        if (mb_strlen($why) < 3) { return [false, 'Say why you cannot serve this customer.']; }
        mysqli_query($conn, "UPDATE sq_tickets SET status = 'Pending', assigned_to = NULL, assigned_at = NULL WHERE id = $tid");
        sq_event($conn, $tid, 'staff', $uid, 'handed back', $why);
        $t2 = sq_get($conn, $tid); $pk = sq_pick($conn, $t2, [$uid]);
        if ($pk) { sq_assign($conn, $tid, $pk['id'], null, 'auto', $pk['reason'], $pk['verified']); }
        else { $exp = sq_estimate_pending($conn, $t2); mysqli_query($conn, "UPDATE sq_tickets SET expected_at = '$exp' WHERE id = $tid"); sq_notify_customer($conn, sq_get($conn, $tid), 'eta'); }
        return [true, 'Handed back; the ticket goes to the next free employee.'];
    }
    if (!$isSupervisor) { return [false, 'Only supervisors can do this.']; }
    if ($act === 'reassign') {
        if (!in_array($t['status'], ['Pending', 'Assigned'], true)) { return [false, 'Only a waiting ticket can be reassigned.']; }
        $to = (int) ($p['to'] ?? 0); $why = mb_substr(trim((string) ($p['note'] ?? '')), 0, 200);
        $c = sq_candidates($conn, $t['branch_id'] !== null ? (int) $t['branch_id'] : null);
        if (!isset($c[$to])) { return [false, 'Choose an employee who serves customers at this branch.']; }
        if (mb_strlen($why) < 3) { return [false, 'Give the reason for the assignment.']; }
        $ver = sq_verified($conn, $t['product_id'] !== null ? (int) $t['product_id'] : null, [$to]);
        sq_assign($conn, $tid, $to, $uid, 'manual', 'Override: ' . $why . ($c[$to]['available'] ? '' : ' (employee ' . $c[$to]['why'] . ')'), isset($ver[$to]));
        return [true, 'Ticket assigned to ' . $c[$to]['names'] . '.'];
    }
    if ($act === 'eta') {
        if (!in_array($t['status'], ['Pending', 'Assigned'], true)) { return [false, 'The expected time only changes while the customer waits.']; }
        $m = (int) ($p['minutes'] ?? 0); $why = mb_substr(trim((string) ($p['note'] ?? '')), 0, 200);
        if ($m < 1 || $m > 600) { return [false, 'Give the new waiting time in minutes (1–600).']; }
        if (mb_strlen($why) < 3) { return [false, 'Give the reason (the customer is told the new time).']; }
        $exp = date('Y-m-d H:i:s', time() + 60 * $m);
        $s = mysqli_prepare($conn, 'UPDATE sq_tickets SET expected_at = ?, delay_reason = ?, delay_flagged_at = NULL WHERE id = ?'); mysqli_stmt_bind_param($s, 'ssi', $exp, $why, $tid); mysqli_stmt_execute($s);
        sq_event($conn, $tid, 'staff', $uid, 'time changed', 'New expected time ' . date('H:i', strtotime($exp)) . ' · ' . $why);
        sq_notify_customer($conn, sq_get($conn, $tid), 'eta');
        return [true, 'New expected time sent to the customer.'];
    }
    return [false, 'Unknown action.'];
}

/** Customer cancels from the tracking link or portal (while still waiting). */
function sq_customer_cancel(mysqli $conn, array $t): bool
{
    if (!in_array($t['status'], ['Pending', 'Assigned'], true)) { return false; }
    $now = sq_now(); $tid = (int) $t['id'];
    mysqli_query($conn, "UPDATE sq_tickets SET status = 'Cancelled', closed_at = '$now', cancel_reason = 'Customer cancelled' WHERE id = $tid");
    sq_event($conn, $tid, 'customer', null, 'cancelled', 'Cancelled by the customer');
    if ($t['assigned_to'] && function_exists('notifyUser')) { try { notifyUser($conn, (int) $t['assigned_to'], 'Ticket ' . $t['number'] . ' cancelled', $t['name'] . ' cancelled the request.'); } catch (Throwable $e) {} }
    sq_dispatch($conn);
    return true;
}

/* ------------------------------------------------------------------ delays */

/** Supervisors: who manages the queue (service_queue.assign), else Admins and Managers. */
function sq_supervisors(mysqli $conn): array
{
    $o = [];
    $r = mysqli_query($conn, "SELECT id, role FROM users WHERE is_active = 1 AND role IN ('Admin', 'Manager')");
    while ($r && ($x = mysqli_fetch_assoc($r))) { $o[] = (int) $x['id']; }
    return $o;
}

/** Flags late tickets (once each), tells the employee and supervisors, and gives waiting tickets to free employees. */
function sq_sweep(mysqli $conn): void
{
    sq_ensure($conn);
    $last = (int) sq_setting($conn, 'last_sweep');
    if ($last > time() - 60) { return; }
    sq_setting_set($conn, 'last_sweep', (string) time());
    sq_dispatch($conn);
    $now = sq_now(); $sup = sq_supervisors($conn);
    $r = mysqli_query($conn, "SELECT id FROM sq_tickets WHERE status IN ('Pending', 'Assigned') AND delay_flagged_at IS NULL AND expected_at IS NOT NULL AND expected_at < '$now'");
    $late = []; while ($r && ($x = mysqli_fetch_row($r))) { $late[] = (int) $x[0]; }
    foreach ($late as $id) {
        $t = sq_get($conn, $id); if (!$t) { continue; }
        mysqli_query($conn, "UPDATE sq_tickets SET delay_flagged_at = '$now' WHERE id = $id");
        $who = $t['employee'] ?: 'no employee yet';
        sq_event($conn, $id, 'system', null, 'delayed', 'Not assisted by the expected time (' . date('H:i', strtotime($t['expected_at'])) . '); ' . $who);
        if (function_exists('notifyUser')) {
            foreach (array_unique(array_merge($sup, $t['assigned_to'] ? [(int) $t['assigned_to']] : [])) as $u) {
                try { notifyUser($conn, $u, 'Customer waiting too long: ' . $t['number'], $t['name'] . ' was expected to be assisted by ' . date('H:i', strtotime($t['expected_at'])) . ' (' . $who . ').'); } catch (Throwable $e) {}
            }
        }
    }
    $f = max(1.0, (float) sq_setting($conn, 'overrun_factor'));
    $r = mysqli_query($conn, "SELECT id, started_at, service_minutes FROM sq_tickets WHERE status = 'In Progress' AND overrun_flagged_at IS NULL");
    while ($r && ($x = mysqli_fetch_assoc($r))) {
        if (strtotime($x['started_at']) + 60 * $f * (int) $x['service_minutes'] < time()) {
            $id = (int) $x['id']; mysqli_query($conn, "UPDATE sq_tickets SET overrun_flagged_at = '$now' WHERE id = $id");
            sq_event($conn, $id, 'system', null, 'long service', 'Served longer than ' . round($f * (int) $x['service_minutes']) . ' minutes (usual time ' . (int) $x['service_minutes'] . ').');
        }
    }
}

/* ------------------------------------------------------------------ customer notices */

/** SMS (SMS Management wording) and, for portal customers, a portal notification. */
function sq_notify_customer(mysqli $conn, ?array $t, string $what): void
{
    if (!$t) { return; }
    $svc = $t['product_name'] ?: 'your request';
    $time = $t['expected_at'] ? date('H:i', strtotime($t['expected_at'])) . (date('Y-m-d', strtotime($t['expected_at'])) !== date('Y-m-d') ? ' on ' . date('d M', strtotime($t['expected_at'])) : '') : '—';
    $first = mb_convert_case((string) strtok((string) $t['name'], ' '), MB_CASE_TITLE, 'UTF-8');
    $emp = $t['employee'] ? (string) strtok((string) $t['employee'], ' ') : '';
    $vars = ['customer_name' => $first, 'ticket_number' => $t['number'], 'service' => $svc, 'expected_time' => $time, 'employee_name' => $emp, 'track_link' => sq_track_url($t)];
    $map = ['registered' => ['SQ_REGISTERED', 'Ticket ' . $t['number'] . ' registered', 'Expected assistance time: ' . $time . '.'],
            'assigned' => ['SQ_ASSIGNED', $emp . ' will assist you (' . $t['number'] . ')', 'Expected assistance time: ' . $time . '.'],
            'eta' => ['SQ_TIME_CHANGED', 'New expected time for ' . $t['number'], 'You will be assisted around ' . $time . '.'],
            'serving' => ['SQ_SERVING', 'Your request ' . $t['number'] . ' is being handled', $emp ? $emp . ' is assisting you now.' : ''],
            'completed' => ['SQ_COMPLETED', 'Ticket ' . $t['number'] . ' completed', 'Thank you for choosing RISE MOTIVE.'],
            'cancelled' => ['SQ_CANCELLED', 'Ticket ' . $t['number'] . ' closed', (string) $t['cancel_reason']]];
    if (!isset($map[$what])) { return; }
    [$event, $title, $body] = $map[$what];
    if ($what === 'registered' && $t['assigned_to']) { $event = 'SQ_ASSIGNED'; $title = 'Ticket ' . $t['number'] . ': ' . $emp . ' will assist you'; } // one SMS with the number, the employee and the time
    if ($what === 'assigned' && $t['assigned_at'] && $t['registered_at'] === $t['assigned_at']) { /* assigned at registration: one SMS (registered) is enough */ }
    elseif ($t['phone']) {
        try { sms_notify($conn, $event, (string) $t['phone'], $vars, ['to' => 'customer', 'ref_type' => 'sq_ticket', 'ref_id' => (int) $t['id'], 'customer_id' => $t['customer_id'] !== null ? (int) $t['customer_id'] : null, 'branch_id' => $t['branch_id'] !== null ? (int) $t['branch_id'] : null, 'log_event' => $event]); } catch (Throwable $e) { error_log('sq sms: ' . $e->getMessage()); }
    }
    if ($t['customer_id'] && $t['channel'] === 'portal') {
        try { $s = mysqli_prepare($conn, 'INSERT INTO portal_notifications (customer_id, title, body, link) VALUES (?, ?, ?, ?)'); $cid = (int) $t['customer_id']; $l = 'queue.php';
              mysqli_stmt_bind_param($s, 'isss', $cid, $title, $body, $l); mysqli_stmt_execute($s); } catch (Throwable $e) {}
    }
}

/** Waiting position among Pending tickets of the same branch (1 = next). */
function sq_position(mysqli $conn, array $t): int
{
    if ($t['status'] !== 'Pending') { return 0; }
    return 1 + (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sq_tickets WHERE status = 'Pending' AND id < " . (int) $t['id'] . ($t['branch_id'] !== null ? ' AND branch_id = ' . (int) $t['branch_id'] : '')))[0];
}

/** Minutes between two times (null when one is missing). */
function sq_mins(?string $a, ?string $b): ?int { return ($a && $b) ? (int) round((strtotime($b) - strtotime($a)) / 60) : null; }

function sq_pill(string $st): string
{
    $c = ['Pending' => '#5B6275;background:#EEF0F5', 'Assigned' => '#1E2FE0;background:#E8EDFD', 'In Progress' => '#8A5A00;background:#FFF4D6', 'Completed' => '#0A7A4B;background:#E7F6EE', 'Cancelled' => '#8A90A3;background:#F1F2F6', 'No Show' => '#B42318;background:#FDECEC'][$st] ?? '#333;background:#eee';
    return '<span style="color:' . $c . ';padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600;white-space:nowrap">' . sq_e($st) . '</span>';
}

/** Active services / products a customer may ask for. id => name. */
function sq_services(mysqli $conn): array
{
    $o = [];
    $r = mysqli_query($conn, "SELECT id, product_name FROM products WHERE is_active = 1 ORDER BY CASE WHEN item_type = 'Service' THEN 0 ELSE 1 END, product_name");
    while ($r && ($x = mysqli_fetch_assoc($r))) { $o[(int) $x['id']] = $x['product_name']; }
    return $o;
}

/** Open branches. id => name. */
function sq_branches(mysqli $conn): array
{
    $o = [];
    try { $r = mysqli_query($conn, "SELECT id, name FROM branches WHERE status IS NULL OR status IN ('Active', 'active', 'Open') ORDER BY is_main DESC, name"); while ($r && ($x = mysqli_fetch_assoc($r))) { $o[(int) $x['id']] = $x['name']; } } catch (Throwable $e) {}
    return $o;
}