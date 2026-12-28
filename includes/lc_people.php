<?php
/**
 * NEW FILE: includes/lc_people.php — RM LEARNING CENTRE, FAMILIES & INSTITUTIONS (spec 24 §9.1, §10.1 H, §15; batch 64).
 *
 *  Families: a learner under 18 has NO account of their own. The parent / guardian adds child profiles in their
 *  Customer Portal account, buys for each child, follows progress and marks, can pause a child, limit daily time and
 *  switch submissions off, and hands the device over in "child mode" (only the child's learning is shown; leaving it
 *  needs the guardian's portal password).
 *
 *  Institutions (schools, universities, companies …): a billing customer record, contracts (an offer × a number of
 *  seats, from / to, billed by a normal RM invoice or authorised with a reference), groups / classes with a teacher,
 *  members (adults with their own portal account, or children of a guardian), seat assignment (access follows the
 *  contract's invoice like any purchase), and results the institution may see in its portal when it is allowed
 *  (progress and marks only — never answers, contact details or files).
 */
require_once __DIR__ . '/lc_access.php';

const LC4_INST_KINDS = ['school' => 'School', 'university' => 'University / college', 'company' => 'Company', 'government' => 'Government institution', 'ngo' => 'NGO / association', 'other' => 'Other'];
const LC4_RELATIONS = ['parent' => 'Parent', 'guardian' => 'Legal guardian', 'relative' => 'Relative with parental consent'];

function lc4_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    lc3_ensure($conn);
    $r = null; try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM lc_settings WHERE name = 'people_schema'")); } catch (Throwable $e) { }
    if ($r && $r[0] === '1') { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('lc4_ensure: ' . $e->getMessage()); } };
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $q("CREATE TABLE IF NOT EXISTS lc_learn_days (customer_id INT(11) NOT NULL, learner_id INT(11) NOT NULL DEFAULT 0, day DATE NOT NULL, seconds INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (customer_id, learner_id, day)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_adult_confirm (customer_id INT(11) NOT NULL, confirmed_at DATETIME NOT NULL, ip VARCHAR(45) NULL, PRIMARY KEY (customer_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_institutions (id INT(11) NOT NULL AUTO_INCREMENT, name VARCHAR(200) NOT NULL, kind VARCHAR(12) NOT NULL DEFAULT 'school', customer_id INT(11) NOT NULL, contact_name VARCHAR(150) NULL,
        phone VARCHAR(30) NULL, email VARCHAR(160) NULL, share_results TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'active', notes VARCHAR(600) NULL, created_by INT(11) NULL, created_at DATETIME NOT NULL,
        PRIMARY KEY (id), KEY c (customer_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_inst_contracts (id INT(11) NOT NULL AUTO_INCREMENT, institution_id INT(11) NOT NULL, product_id INT(11) NOT NULL, seats INT(11) NOT NULL, unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
        total DECIMAL(14,2) NOT NULL DEFAULT 0, starts_on DATE NOT NULL, ends_on DATE NOT NULL, billing VARCHAR(10) NOT NULL DEFAULT 'invoice', auth_ref VARCHAR(150) NULL, sale_id INT(11) NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
        note VARCHAR(400) NULL, created_by INT(11) NULL, created_at DATETIME NOT NULL, issued_by INT(11) NULL, issued_at DATETIME NULL, PRIMARY KEY (id), KEY i (institution_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_inst_groups (id INT(11) NOT NULL AUTO_INCREMENT, institution_id INT(11) NOT NULL, name VARCHAR(120) NOT NULL, teacher_name VARCHAR(150) NULL, teacher_user_id INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY i (institution_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_inst_members (id INT(11) NOT NULL AUTO_INCREMENT, institution_id INT(11) NOT NULL, customer_id INT(11) NOT NULL, learner_id INT(11) NOT NULL DEFAULT 0, group_id INT(11) NULL, member_ref VARCHAR(60) NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'active', added_by INT(11) NULL, added_at DATETIME NOT NULL, PRIMARY KEY (id), KEY i (institution_id), KEY c (customer_id, learner_id)) $T");
    $q("DELETE FROM lc_settings WHERE name = 'people_schema'");
    $q("INSERT INTO lc_settings (name, value) VALUES ('people_schema', '1')");
}

/* ------------------------------------------------------------------ families */

function lc4_age(string $birthDate): int
{
    $b = new DateTime($birthDate); return (int) $b->diff(new DateTime('today'))->y;
}

/** Child profiles of a guardian (removed ones are hidden). */
function lc4_children(mysqli $conn, int $guardianId): array
{
    lc4_ensure($conn);
    return mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_learners WHERE guardian_customer_id = $guardianId AND status <> 'removed' ORDER BY birth_date DESC, id"), MYSQLI_ASSOC);
}

function lc4_child(mysqli $conn, int $guardianId, int $id): ?array
{
    if ($id <= 0) { return null; }
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_learners WHERE id = $id AND guardian_customer_id = $guardianId AND status <> 'removed'"));
    return $r ?: null;
}

/**
 * Validates and saves a child profile. Returns the id. A child must be under 18 (an adult learns with their own account).
 * $actor: staff user when an institution adds the child for a guardian (null = the guardian in the portal).
 */
function lc4_child_save(mysqli $conn, int $guardianId, array $in, ?int $id = null): int
{
    lc4_ensure($conn);
    $fn = mb_substr(trim((string) ($in['first_name'] ?? '')), 0, 80); $ln = mb_substr(trim((string) ($in['last_name'] ?? '')), 0, 80);
    $bd = (string) ($in['birth_date'] ?? ''); $rel = isset(LC4_RELATIONS[$in['relationship'] ?? '']) ? $in['relationship'] : 'parent';
    $school = mb_substr(trim((string) ($in['school'] ?? '')), 0, 150) ?: null; $lvl = (int) ($in['level_id'] ?? 0) ?: null;
    if (mb_strlen($fn) < 2) { throw new RuntimeException('Write the child\'s first name.'); }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd) || $bd > date('Y-m-d')) { throw new RuntimeException('Give a correct date of birth.'); }
    if (lc4_age($bd) >= 18) { throw new RuntimeException('This learner is 18 or older: an adult learns with their own Customer Portal account.'); }
    if (lc4_age($bd) < 3) { throw new RuntimeException('Online learning starts from 3 years old.'); }
    $now = lc2_now();
    if ($id) {
        $s = mysqli_prepare($conn, 'UPDATE lc_learners SET first_name = ?, last_name = ?, birth_date = ?, relationship = ?, school = ?, level_id = ?, updated_at = ? WHERE id = ? AND guardian_customer_id = ?');
        mysqli_stmt_bind_param($s, 'sssssisii', $fn, $ln, $bd, $rel, $school, $lvl, $now, $id, $guardianId); mysqli_stmt_execute($s); return $id;
    }
    if ((int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_learners WHERE guardian_customer_id = $guardianId AND status <> 'removed'"))[0] >= 10) { throw new RuntimeException('A family account can have up to 10 child profiles.'); }
    $s = mysqli_prepare($conn, "INSERT INTO lc_learners (guardian_customer_id, first_name, last_name, birth_date, relationship, school, level_id, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?)");
    mysqli_stmt_bind_param($s, 'isssssis', $guardianId, $fn, $ln, $bd, $rel, $school, $lvl, $now); mysqli_stmt_execute($s);
    return (int) mysqli_insert_id($conn);
}

function lc4_adult_confirmed(mysqli $conn, int $customerId): bool
{
    lc4_ensure($conn);
    return (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_adult_confirm WHERE customer_id = $customerId"));
}

function lc4_adult_confirm(mysqli $conn, int $customerId): void
{
    $now = lc2_now(); $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $s = mysqli_prepare($conn, 'INSERT INTO lc_adult_confirm (customer_id, confirmed_at, ip) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE confirmed_at = VALUES(confirmed_at)'); mysqli_stmt_bind_param($s, 'iss', $customerId, $now, $ip); mysqli_stmt_execute($s);
}

/** Seconds learnt today by a learner (for the guardian's daily limit). */
function lc4_today_seconds(mysqli $conn, int $customerId, int $learnerId): int
{
    $d = date('Y-m-d');
    return (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT seconds FROM lc_learn_days WHERE customer_id = $customerId AND learner_id = $learnerId AND day = '$d'"))[0] ?? 0);
}

function lc4_add_seconds(mysqli $conn, int $customerId, int $learnerId, int $sec): void
{
    if ($sec <= 0) { return; }
    $d = date('Y-m-d');
    mysqli_query($conn, "INSERT INTO lc_learn_days (customer_id, learner_id, day, seconds) VALUES ($customerId, $learnerId, '$d', $sec) ON DUPLICATE KEY UPDATE seconds = seconds + VALUES(seconds)");
}

/** What a learner is doing: courses with progress, time and marks (for the guardian and the institution). */
function lc4_learner_report(mysqli $conn, int $customerId, int $learnerId, ?array $onlyCourses = null): array
{
    $courses = [];
    foreach (lc3_catalogue($conn) as $c) {
        $id = (int) $c['id'];
        if ($onlyCourses !== null && !in_array($id, $onlyCourses, true)) { continue; }
        $pg = lc3_progress($conn, $customerId, $id, $learnerId);
        $open = false; foreach (lc3_active($conn, $customerId, $learnerId) as $e) { if (lc3_covers_course($conn, $e, $id) || (int) $e['course_id'] === $id) { $open = true; } }
        if (!$open && !$pg['by_lesson'] && $onlyCourses === null) { continue; }
        $m = mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*), SUM(best), SUM(mx) FROM (SELECT activity_id, MAX(score) best, MAX(max_score) mx FROM lc_activity_attempts WHERE customer_id = $customerId AND learner_id = $learnerId AND course_id = $id AND status = 'marked' GROUP BY activity_id) b")); // CHANGED (batch 65): best attempt of each activity
        $courses[] = ['id' => $id, 'title' => $c['title'], 'open' => $open, 'pct' => $pg['pct'], 'done' => $pg['done'], 'lessons' => $pg['lessons'], 'minutes' => (int) round($pg['seconds'] / 60),
                      'last' => $pg['last']['last_at'] ?? null, 'marked' => (int) $m[0], 'score_pct' => (float) $m[2] > 0 ? (int) round(100 * (float) $m[1] / (float) $m[2]) : null];
    }
    return $courses;
}

/* ------------------------------------------------------------------ institutions */

function lc4_institution(mysqli $conn, int $id): ?array
{
    lc4_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT i.*, c.name cname, c.phone cphone FROM lc_institutions i LEFT JOIN customers c ON c.id = i.customer_id WHERE i.id = $id"));
    return $r ?: null;
}

/** Seats used by a contract (access given and not removed). */
function lc4_seats_used(mysqli $conn, int $contractId): int
{
    return (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_entitlements WHERE contract_id = $contractId AND status IN ('pending', 'active', 'suspended')"))[0];
}

/**
 * Starts a contract: billing 'invoice' → a normal RM credit invoice to the institution's customer record (seats × price);
 * 'authorized' → no invoice, a reference is required (agreement, purchase order …). Seats can then be assigned.
 */
function lc4_contract_issue(mysqli $conn, int $contractId, int $actor): void
{
    lc4_ensure($conn);
    $k = mysqli_fetch_assoc(mysqli_query($conn, "SELECT k.*, i.customer_id, i.name iname, p.name pname, p.kind pkind FROM lc_inst_contracts k JOIN lc_institutions i ON i.id = k.institution_id JOIN lc_products p ON p.id = k.product_id WHERE k.id = $contractId"));
    if (!$k || $k['status'] !== 'draft') { throw new RuntimeException('Only a draft contract can be started.'); }
    $now = lc2_now(); $saleId = null;
    if ($k['billing'] === 'authorized') {
        if (mb_strlen(trim((string) $k['auth_ref'])) < 3) { throw new RuntimeException('An authorised contract needs its reference (agreement, purchase order, letter).'); }
    } else {
        if ((float) $k['total'] <= 0) { throw new RuntimeException('The contract total must be more than zero (or choose "authorised").'); }
        require_once __DIR__ . '/sales_helpers.php';
        require_once __DIR__ . '/branch_helpers.php';
        $uid = $actor; $cust = (int) $k['customer_id']; $total = round((float) $k['total'], 2); $zero = 0.0; $today = date('Y-m-d'); $method = 'Credit'; $status = 'Credit'; $nca = 0; $null = null;
        mysqli_begin_transaction($conn);
        try {
            $s = mysqli_prepare($conn, 'INSERT INTO sales (customer_id, sale_date, subtotal, discount_amount, total_amount, amount_paid, payment_method, status, discount_requested_by, discount_approved_by, discount_approved_at, recorded_by, needs_credit_approval) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'isddddssiisii', $cust, $today, $total, $zero, $total, $zero, $method, $status, $null, $null, $null, $uid, $nca); mysqli_stmt_execute($s);
            $saleId = (int) mysqli_insert_id($conn);
            br_stamp($conn, 'sales', $saleId, null);
            $pid = lc3_offering($conn); $it = 'Service'; $qty = (int) $k['seats']; $unit = null; $pl = 'Piece'; $ps = 1; $up = round((float) $k['unit_price'], 2);
            $line = mb_substr('Institution access (' . $qty . ' learners, ' . date('d M Y', strtotime($k['starts_on'])) . ' – ' . date('d M Y', strtotime($k['ends_on'])) . '): ' . $k['pname'], 0, 150);
            $i = mysqli_prepare($conn, 'INSERT INTO sale_items (sale_id, item_type, product_id, service_name, quantity, unit, unit_price, line_total, pack_label, pack_size) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($i, 'isisisddsi', $saleId, $it, $pid, $line, $qty, $unit, $up, $total, $pl, $ps); mysqli_stmt_execute($i);
            mysqli_query($conn, "UPDATE lc_inst_contracts SET sale_id = $saleId WHERE id = $contractId");
            sales_finalize($conn, $saleId, $uid);
            mysqli_commit($conn);
        } catch (Throwable $e) { mysqli_rollback($conn); throw $e; }
        try { require_once __DIR__ . '/sms_messages.php'; if (function_exists('sms_notify_sale_created')) { sms_notify_sale_created($conn, $saleId, $uid); } } catch (Throwable $e) { error_log('lc4 invoice sms: ' . $e->getMessage()); }
    }
    $s = mysqli_prepare($conn, "UPDATE lc_inst_contracts SET status = 'active', issued_by = ?, issued_at = ? WHERE id = ?"); mysqli_stmt_bind_param($s, 'isi', $actor, $now, $contractId); mysqli_stmt_execute($s);
    try { lc_audit($conn, 'inst_contract_started', 'lc_inst_contract', $contractId, ['billing' => $k['billing'], 'sale' => $saleId, 'seats' => (int) $k['seats']], (int) $k['customer_id']); } catch (Throwable $e) { }
}

/** Gives a member a seat of a contract. Access is pending until the contract invoice is paid (or at once when authorised). */
function lc4_assign(mysqli $conn, int $contractId, int $memberId, int $actor): void
{
    $k = mysqli_fetch_assoc(mysqli_query($conn, "SELECT k.*, p.kind, p.course_id, p.ref_id FROM lc_inst_contracts k JOIN lc_products p ON p.id = k.product_id WHERE k.id = $contractId"));
    $m = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_inst_members WHERE id = $memberId AND status = 'active'"));
    if (!$k || !$m || (int) $m['institution_id'] !== (int) $k['institution_id']) { throw new RuntimeException('Member or contract not found.'); }
    if ($k['status'] !== 'active') { throw new RuntimeException('Start the contract first.'); }
    if ($k['ends_on'] < date('Y-m-d')) { throw new RuntimeException('This contract has ended.'); }
    if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_entitlements WHERE contract_id = $contractId AND customer_id = " . (int) $m['customer_id'] . ' AND learner_id = ' . (int) $m['learner_id'] . " AND status IN ('pending', 'active', 'suspended')"))) { throw new RuntimeException('This member already has a seat on this contract.'); }
    if (lc4_seats_used($conn, $contractId) >= (int) $k['seats']) { throw new RuntimeException('All ' . (int) $k['seats'] . ' seats are used. Free a seat or extend the contract.'); }
    $now = lc2_now(); $st = $k['billing'] === 'authorized' ? 'active' : 'pending'; $start = $st === 'active' ? $now : null; $ends = $k['ends_on'] . ' 23:59:59';
    $cust = (int) $m['customer_id']; $lid = (int) $m['learner_id']; $pid = (int) $k['product_id']; $kind = $k['kind']; $co = $k['course_id'] ? (int) $k['course_id'] : null; $rf = $k['ref_id'] ? (int) $k['ref_id'] : null; $sale = $k['sale_id'] ? (int) $k['sale_id'] : null;
    $src = 'institution'; $zero = 0.0; $note = 'Institution contract #' . $contractId;
    $s = mysqli_prepare($conn, 'INSERT INTO lc_entitlements (customer_id, learner_id, contract_id, product_id, kind, course_id, ref_id, status, source, sale_id, price, starts_at, ends_at, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iiiisiissidsssis', $cust, $lid, $contractId, $pid, $kind, $co, $rf, $st, $src, $sale, $zero, $start, $ends, $note, $actor, $now); mysqli_stmt_execute($s);
    $eid = (int) mysqli_insert_id($conn);
    lc3_ent_log($conn, $eid, null, $st, $note . ($st === 'pending' ? ' — opens when the institution\'s invoice is fully paid' : ' (authorised)'), $actor);
    $who = $lid ? lc3_learner_name($conn, $cust, $lid) : '';
    lc3_notify($conn, $cust, 'Learning access from your institution', ($who !== '' ? $who . ' was' : 'You were') . ' given access by ' . lc4_inst_name($conn, (int) $k['institution_id']) . ($st === 'pending' ? ' (opens when the institution has paid).' : '.'), 'learn.php');
}

function lc4_unassign(mysqli $conn, int $entitlementId, int $actor, string $why): void
{
    $e = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_entitlements WHERE id = $entitlementId AND contract_id IS NOT NULL"));
    if (!$e || !in_array($e['status'], ['pending', 'active', 'suspended'], true)) { throw new RuntimeException('Seat not found.'); }
    $now = lc2_now(); mysqli_query($conn, "UPDATE lc_entitlements SET status = 'revoked', changed_at = '$now' WHERE id = $entitlementId");
    lc3_ent_log($conn, $entitlementId, $e['status'], 'revoked', 'Seat freed: ' . $why, $actor);
}

/** Ends or cancels a contract: every seat closes. An invoice is cancelled in Sales (the seats then close by themselves too). */
function lc4_contract_close(mysqli $conn, int $contractId, string $to, int $actor, string $why): void
{
    if (!in_array($to, ['ended', 'cancelled'], true)) { return; }
    $now = lc2_now();
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, status FROM lc_entitlements WHERE contract_id = $contractId AND status IN ('pending', 'active', 'suspended')"), MYSQLI_ASSOC) as $e) {
        mysqli_query($conn, "UPDATE lc_entitlements SET status = 'revoked', changed_at = '$now' WHERE id = " . (int) $e['id']); lc3_ent_log($conn, (int) $e['id'], $e['status'], 'revoked', 'Contract ' . $to . ': ' . $why, $actor);
    }
    $s = mysqli_prepare($conn, 'UPDATE lc_inst_contracts SET status = ?, note = CONCAT(COALESCE(note, \'\'), ?) WHERE id = ?'); $n = ' [' . $to . ' ' . date('d M Y') . ': ' . mb_substr($why, 0, 200) . ']'; mysqli_stmt_bind_param($s, 'ssi', $to, $n, $contractId); mysqli_stmt_execute($s);
    try { lc_audit($conn, 'inst_contract_' . $to, 'lc_inst_contract', $contractId, $why); } catch (Throwable $e) { }
}

function lc4_inst_name(mysqli $conn, int $id): string { return (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT name FROM lc_institutions WHERE id = $id"))[0] ?? 'your institution'); }

/** Members of an institution with their name, group and seats. */
function lc4_members(mysqli $conn, int $instId, ?int $groupId = null): array
{
    $w = $groupId ? " AND m.group_id = $groupId" : '';
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT m.*, c.name cname, l.first_name, l.last_name, l.birth_date, g.name gname FROM lc_inst_members m JOIN customers c ON c.id = m.customer_id
        LEFT JOIN lc_learners l ON l.id = m.learner_id AND m.learner_id > 0 LEFT JOIN lc_inst_groups g ON g.id = m.group_id WHERE m.institution_id = $instId AND m.status = 'active'$w ORDER BY g.name, COALESCE(l.first_name, c.name)"), MYSQLI_ASSOC);
    foreach ($rows as &$r) { $r['display'] = (int) $r['learner_id'] ? trim($r['first_name'] . ' ' . $r['last_name']) : $r['cname']; $r['is_child'] = (int) $r['learner_id'] > 0; }
    return $rows;
}

/** Courses covered by an institution's contracts (what results are shown for). */
function lc4_inst_courses(mysqli $conn, int $instId): array
{
    $ids = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT p.kind, p.course_id, p.ref_id FROM lc_inst_contracts k JOIN lc_products p ON p.id = k.product_id WHERE k.institution_id = $instId AND k.status IN ('active', 'ended')"), MYSQLI_ASSOC) as $p) {
        if ($p['course_id']) { $ids[(int) $p['course_id']] = true; continue; }
        foreach (lc3_catalogue($conn) as $c) { if ($p['kind'] === 'subscription' || lc3_covers_course($conn, ['kind' => $p['kind'], 'ref_id' => $p['ref_id'], 'course_id' => null], (int) $c['id'])) { $ids[(int) $c['id']] = true; } }
    }
    return array_keys($ids);
}

/** Results of an institution's members: progress and marks per course (never answers or files). */
function lc4_results(mysqli $conn, int $instId, ?int $groupId = null): array
{
    $courses = lc4_inst_courses($conn, $instId); $out = [];
    foreach (lc4_members($conn, $instId, $groupId) as $m) { $out[] = ['member' => $m, 'courses' => $courses ? lc4_learner_report($conn, (int) $m['customer_id'], (int) $m['learner_id'], $courses) : []]; }
    return $out;
}