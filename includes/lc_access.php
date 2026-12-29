<?php
/**
 * NEW FILE: includes/lc_access.php — RM LEARNING CENTRE, SALES & ACCESS (spec 24, batch 63).
 *
 *  - Learning products: what a learner can buy for a course, each with a clear label and what it includes —
 *    full course, one unit, one lesson, one practical activity, a subject (all courses of a category) or a
 *    subscription (all online courses) — price, access duration, certificate and tutor support eligibility, refund,
 *    renewal and access conditions.
 *  - Buying = a normal RM invoice (sales + sale_items on the "RM Learning Centre — Online learning" offering, finalised
 *    like every invoice, so income, receivables and reports stay in the RM books). Access is created PENDING and
 *    switches on by itself only when that invoice is fully paid; it is suspended if the payment is reversed and
 *    revoked if the invoice is cancelled or refunded. A free product opens at once. Staff can grant access with a reason.
 *  - Progress: every lesson opened / completed, time spent, and where the learner stopped.
 *  - Practical activities: the learner's submissions (text and / or file), marked by a teacher with feedback.
 *  - CHANGED (batch 64): everything belongs to a LEARNER = the account holder (learner_id 0) or one of their child
 *    profiles (learner_id = lc_learners.id). Access of a child paused by the guardian is closed.
 */
require_once __DIR__ . '/lc_content.php';
require_once __DIR__ . '/rich_content.php';

const LC3_KINDS = ['course' => 'Full course', 'unit' => 'Unit package', 'lesson' => 'Single lesson', 'activity' => 'Practical activity', 'subject' => 'Subject (all courses of a category)', 'subscription' => 'Subscription (all online courses)', 'exam' => 'Examination (on its own)'];

function lc3_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    lc2_ensure($conn);
    $r = null; try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM lc_settings WHERE name = 'access_schema'")); } catch (Throwable $e) { }
    if ($r && $r[0] === '2') { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('lc3_ensure: ' . $e->getMessage()); } };
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $q("CREATE TABLE IF NOT EXISTS lc_products (id INT(11) NOT NULL AUTO_INCREMENT, course_id INT(11) NULL, kind VARCHAR(12) NOT NULL, ref_id INT(11) NULL, name VARCHAR(200) NOT NULL, price DECIMAL(14,2) NOT NULL DEFAULT 0,
        currency VARCHAR(8) NOT NULL DEFAULT 'RWF', access_days INT(11) NULL, certificate TINYINT(1) NOT NULL DEFAULT 0, tutor_support TINYINT(1) NOT NULL DEFAULT 0, attempts INT(11) NULL, refund_terms VARCHAR(400) NULL,
        renewal_terms VARCHAR(400) NULL, restrictions VARCHAR(400) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_by INT(11) NULL, created_at DATETIME NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY c (course_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_entitlements (id INT(11) NOT NULL AUTO_INCREMENT, customer_id INT(11) NOT NULL, learner_id INT(11) NOT NULL DEFAULT 0, contract_id INT(11) NULL, product_id INT(11) NOT NULL, kind VARCHAR(12) NOT NULL, course_id INT(11) NULL, ref_id INT(11) NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'pending', source VARCHAR(12) NOT NULL DEFAULT 'purchase', sale_id INT(11) NULL, price DECIMAL(14,2) NOT NULL DEFAULT 0, access_days INT(11) NULL, starts_at DATETIME NULL, ends_at DATETIME NULL,
        note VARCHAR(300) NULL, created_by INT(11) NULL, created_at DATETIME NOT NULL, changed_at DATETIME NULL, PRIMARY KEY (id), KEY cust (customer_id, status), KEY sale (sale_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_entitlement_log (id INT(11) NOT NULL AUTO_INCREMENT, entitlement_id INT(11) NOT NULL, from_status VARCHAR(10) NULL, to_status VARCHAR(10) NOT NULL, reason VARCHAR(300) NULL, actor_id INT(11) NULL, at DATETIME NOT NULL, PRIMARY KEY (id), KEY e (entitlement_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_progress (customer_id INT(11) NOT NULL, learner_id INT(11) NOT NULL DEFAULT 0, lesson_id INT(11) NOT NULL, course_id INT(11) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'started', first_at DATETIME NOT NULL, last_at DATETIME NOT NULL,
        completed_at DATETIME NULL, seconds INT(11) NOT NULL DEFAULT 0, opens INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (customer_id, learner_id, lesson_id), KEY c (customer_id, course_id, last_at)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_activity_attempts (id INT(11) NOT NULL AUTO_INCREMENT, activity_id INT(11) NOT NULL, customer_id INT(11) NOT NULL, learner_id INT(11) NOT NULL DEFAULT 0, course_id INT(11) NOT NULL, answer MEDIUMTEXT NULL, file_ref VARCHAR(40) NULL,
        file_name VARCHAR(200) NULL, status VARCHAR(10) NOT NULL DEFAULT 'submitted', score DECIMAL(7,2) NULL, max_score DECIMAL(7,2) NULL, feedback TEXT NULL, marked_by INT(11) NULL, marked_at DATETIME NULL, created_at DATETIME NOT NULL,
        PRIMARY KEY (id), KEY a (activity_id, customer_id), KEY st (status)) $T");
    // NEW (batch 64): the learner (0 = the account holder, otherwise a child profile) and the institution contract that gave the access
    $has = function (string $t, string $c) use ($conn): bool { try { return (bool) mysqli_fetch_row(mysqli_query($conn, "SHOW COLUMNS FROM $t LIKE '$c'")); } catch (Throwable $e) { return false; } };
    foreach (['lc_entitlements', 'lc_activity_attempts'] as $t) { if (!$has($t, 'learner_id')) { $q("ALTER TABLE $t ADD COLUMN learner_id INT(11) NOT NULL DEFAULT 0"); } }
    if (!$has('lc_entitlements', 'contract_id')) { $q('ALTER TABLE lc_entitlements ADD COLUMN contract_id INT(11) NULL'); }
    if (!$has('lc_progress', 'learner_id')) { $q('ALTER TABLE lc_progress ADD COLUMN learner_id INT(11) NOT NULL DEFAULT 0, DROP PRIMARY KEY, ADD PRIMARY KEY (customer_id, learner_id, lesson_id)'); }
    // child profiles of a parent / guardian (no separate account for a minor: they learn inside the guardian's portal account)
    $q("CREATE TABLE IF NOT EXISTS lc_learners (id INT(11) NOT NULL AUTO_INCREMENT, guardian_customer_id INT(11) NOT NULL, first_name VARCHAR(80) NOT NULL, last_name VARCHAR(80) NULL, birth_date DATE NOT NULL,
        relationship VARCHAR(20) NOT NULL DEFAULT 'parent', school VARCHAR(150) NULL, level_id INT(11) NULL, status VARCHAR(10) NOT NULL DEFAULT 'active', may_submit TINYINT(1) NOT NULL DEFAULT 1, daily_minutes INT(11) NULL,
        created_at DATETIME NOT NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY g (guardian_customer_id)) $T");
    $q("DELETE FROM lc_settings WHERE name = 'access_schema'");
    $q("INSERT INTO lc_settings (name, value) VALUES ('access_schema', '2')");
}

/** A notification in the learner's Customer Portal (never stops the action). */
function lc3_notify(mysqli $conn, int $customerId, string $title, string $body, string $link): void
{
    try { $s = mysqli_prepare($conn, 'INSERT INTO portal_notifications (customer_id, title, body, link) VALUES (?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'isss', $customerId, $title, $body, $link); mysqli_stmt_execute($s); } catch (Throwable $e) { error_log('lc3_notify: ' . $e->getMessage()); }
}

function lc3_money($v, string $cur = 'RWF'): string { return $cur . ' ' . number_format((float) $v, 0); }

/** What a product gives, in words the learner sees before paying. */
function lc3_includes(mysqli $conn, array $p): array
{
    $o = [];
    switch ($p['kind']) {
        case 'course': $o[] = 'All lessons, practical activities and resources of the course'; break;
        case 'unit': $u = mysqli_fetch_row(mysqli_query($conn, 'SELECT name FROM lc_modules WHERE id = ' . (int) $p['ref_id'])); $o[] = 'All lessons and practical activities of the unit “' . ($u[0] ?? '?') . '”'; break;
        case 'lesson': $u = mysqli_fetch_row(mysqli_query($conn, 'SELECT title FROM lc_lessons WHERE id = ' . (int) $p['ref_id'])); $o[] = 'The lesson “' . ($u[0] ?? '?') . '” and its activities'; break;
        case 'activity': $u = mysqli_fetch_row(mysqli_query($conn, 'SELECT title FROM lc_activities WHERE id = ' . (int) $p['ref_id'])); $o[] = 'The practical activity “' . ($u[0] ?? '?') . '” only (not the lessons)'; break;
        case 'subject': $u = mysqli_fetch_row(mysqli_query($conn, 'SELECT name FROM lc_categories WHERE id = ' . (int) $p['ref_id'])); $o[] = 'Every online course in “' . ($u[0] ?? '?') . '”'; break;
        case 'subscription': $o[] = 'Every published online course of RM Learning Centre'; break;
        case 'exam': $u = mysqli_fetch_row(mysqli_query($conn, 'SELECT title, attempts FROM lc_papers WHERE id = ' . (int) $p['ref_id'])); $o[] = 'The examination “' . ($u[0] ?? '?') . '” (' . ((int) ($u[1] ?? 1) ?: 'unlimited') . ' attempt(s))'; break;
    }
    $o[] = $p['access_days'] ? 'Access for ' . (int) $p['access_days'] . ' days from the payment' : 'Access with no end date';
    if ($p['attempts']) { $o[] = (int) $p['attempts'] . ' attempt(s)'; }
    $o[] = (int) $p['certificate'] ? 'Certificate when the requirements are met' : 'No certificate included';
    if ((int) $p['tutor_support']) { $o[] = 'Tutor support can be requested'; }
    return $o;
}

/* ------------------------------------------------------------------ buying */

/** The staff account that records online orders (so the invoice goes through the normal sales and income steps). */
function lc3_online_user(mysqli $conn): ?int
{
    $v = (int) lc_setting($conn, 'online_sales_user');
    if ($v && mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM users WHERE id = $v AND is_active = 1"))) { return $v; }
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM users WHERE is_active = 1 AND role = 'Admin' ORDER BY id LIMIT 1"));
    return $r ? (int) $r[0] : null;
}

function lc3_offering(mysqli $conn): int
{
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM products WHERE product_code = 'LC-ONLINE' LIMIT 1"));
    if ($r) { return (int) $r[0]; }
    $name = 'RM Learning Centre — Online learning'; $code = 'LC-ONLINE'; $desc = 'Online courses, units, lessons, activities and subscriptions (created automatically). The price is set by each learning product.';
    $s = mysqli_prepare($conn, "INSERT INTO products (item_type, product_name, product_code, description, buying_price, selling_price, quantity, unit, reorder_level, category) VALUES ('Service', ?, ?, ?, 0, 0, 0, 'Pieces', 0, 'RM Learning Centre')");
    mysqli_stmt_bind_param($s, 'sss', $name, $code, $desc); mysqli_stmt_execute($s);
    return (int) mysqli_insert_id($conn);
}

function lc3_ent_log(mysqli $conn, int $eid, ?string $from, string $to, ?string $why, ?int $actor): void
{
    $now = lc2_now(); $w = $why === null ? null : mb_substr($why, 0, 300);
    $s = mysqli_prepare($conn, 'INSERT INTO lc_entitlement_log (entitlement_id, from_status, to_status, reason, actor_id, at) VALUES (?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'isssis', $eid, $from, $to, $w, $actor, $now); mysqli_stmt_execute($s);
}

/**
 * A learner buys a product. Free → access at once. Otherwise an RM invoice (credit sale) is issued and the access
 * waits for its full payment. Returns ['sale_id' => ?int, 'entitlement_id' => int, 'free' => bool].
 * A pending purchase of the same product is reused (no double invoice).
 */
function lc3_buy(mysqli $conn, int $customerId, int $productId, string $source = 'purchase', ?int $actor = null, ?string $note = null, int $learnerId = 0): array
{
    lc3_ensure($conn);
    $p = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_products WHERE id = $productId AND is_active = 1"));
    if (!$p) { throw new RuntimeException('This offer is not available.'); }
    if ($learnerId && !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_learners WHERE id = $learnerId AND guardian_customer_id = $customerId AND status <> 'removed'"))) { throw new RuntimeException('This child profile is not yours.'); }
    if (lc3_has($conn, $customerId, $p, $learnerId)) { throw new RuntimeException(($learnerId ? 'This learner already has' : 'You already have') . ' access to this.'); }
    $pend = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_entitlements WHERE customer_id = $customerId AND learner_id = $learnerId AND product_id = $productId AND status = 'pending' ORDER BY id DESC LIMIT 1"));
    if ($pend && $pend['sale_id']) { $st = mysqli_fetch_row(mysqli_query($conn, 'SELECT status FROM sales WHERE id = ' . (int) $pend['sale_id'])); if ($st && $st[0] !== 'Cancelled') { return ['sale_id' => (int) $pend['sale_id'], 'entitlement_id' => (int) $pend['id'], 'free' => false, 'existing' => true]; } }
    $now = lc2_now(); $free = $source === 'grant' || (float) $p['price'] <= 0;
    $saleId = null;
    if (!$free) {
        require_once __DIR__ . '/sales_helpers.php';
        $uid = lc3_online_user($conn);
        if (!$uid) { throw new RuntimeException('Online orders are not set up yet. Please contact RISE MOTIVE.'); }
        $total = round((float) $p['price'], 2); $zero = 0.0; $today = date('Y-m-d'); $method = 'Credit'; $status = 'Credit'; $nca = 0; $null = null;
        mysqli_begin_transaction($conn);
        try {
            $s = mysqli_prepare($conn, 'INSERT INTO sales (customer_id, sale_date, subtotal, discount_amount, total_amount, amount_paid, payment_method, status, discount_requested_by, discount_approved_by, discount_approved_at, recorded_by, needs_credit_approval) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'isddddssiisii', $customerId, $today, $total, $zero, $total, $zero, $method, $status, $null, $null, $null, $uid, $nca); mysqli_stmt_execute($s);
            $saleId = (int) mysqli_insert_id($conn);
            require_once __DIR__ . '/branch_helpers.php';
            $br = (int) lc_setting($conn, 'online_sales_branch') ?: null; br_stamp($conn, 'sales', $saleId, $br);
            $pid = lc3_offering($conn); $it = 'Service'; $qty = 1; $unit = null; $pl = 'Piece'; $ps = 1;
            $line = mb_substr(LC3_KINDS[$p['kind']] . ': ' . $p['name'] . ($learnerId ? ' — for ' . lc3_learner_name($conn, $customerId, $learnerId) : ''), 0, 150);
            $i = mysqli_prepare($conn, 'INSERT INTO sale_items (sale_id, item_type, product_id, service_name, quantity, unit, unit_price, line_total, pack_label, pack_size) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($i, 'isisisddsi', $saleId, $it, $pid, $line, $qty, $unit, $total, $total, $pl, $ps); mysqli_stmt_execute($i);
            $s = mysqli_prepare($conn, "INSERT INTO lc_entitlements (customer_id, learner_id, product_id, kind, course_id, ref_id, status, source, sale_id, price, access_days, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, 'pending', 'purchase', ?, ?, ?, ?, ?, ?)");
            $k = $p['kind']; $co = $p['course_id'] ? (int) $p['course_id'] : null; $rf = $p['ref_id'] ? (int) $p['ref_id'] : null; $days = $p['access_days'] ? (int) $p['access_days'] : null;
            mysqli_stmt_bind_param($s, 'iiisiiidisis', $customerId, $learnerId, $productId, $k, $co, $rf, $saleId, $total, $days, $note, $actor, $now); mysqli_stmt_execute($s);
            $eid = (int) mysqli_insert_id($conn);
            sales_finalize($conn, $saleId, $uid);
            mysqli_commit($conn);
        } catch (Throwable $e) { mysqli_rollback($conn); throw $e; }
        try { require_once __DIR__ . '/sms_messages.php'; if (function_exists('sms_notify_sale_created')) { sms_notify_sale_created($conn, $saleId, $uid); } } catch (Throwable $e) { error_log('lc3 invoice sms: ' . $e->getMessage()); }
        lc3_notify($conn, $customerId, 'Invoice for your online learning', 'Invoice RM' . str_pad((string) $saleId, 6, '0', STR_PAD_LEFT) . ' (' . lc3_money($total) . '): your access opens when it is fully paid.', 'invoice.php?id=' . $saleId);
        lc3_ent_log($conn, $eid, null, 'pending', 'Invoice RM' . str_pad((string) $saleId, 6, '0', STR_PAD_LEFT) . ' issued; access opens when it is fully paid', $actor);
        try { lc_audit($conn, 'online_order', 'sale', $saleId, ['product' => $productId, 'total' => $total], $customerId); } catch (Throwable $e) { }
        return ['sale_id' => $saleId, 'entitlement_id' => $eid, 'free' => false, 'existing' => false];
    }
    $ends = $p['access_days'] ? date('Y-m-d H:i:s', strtotime('+' . (int) $p['access_days'] . ' days')) : null;
    $s = mysqli_prepare($conn, "INSERT INTO lc_entitlements (customer_id, learner_id, product_id, kind, course_id, ref_id, status, source, price, access_days, starts_at, ends_at, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, 'active', ?, 0, ?, ?, ?, ?, ?, ?)");
    $k = $p['kind']; $co = $p['course_id'] ? (int) $p['course_id'] : null; $rf = $p['ref_id'] ? (int) $p['ref_id'] : null; $days = $p['access_days'] ? (int) $p['access_days'] : null; $src = $source === 'grant' ? 'grant' : 'free';
    mysqli_stmt_bind_param($s, 'iiisiisisssis', $customerId, $learnerId, $productId, $k, $co, $rf, $src, $days, $now, $ends, $note, $actor, $now); mysqli_stmt_execute($s);
    $eid = (int) mysqli_insert_id($conn);
    lc3_ent_log($conn, $eid, null, 'active', $src === 'grant' ? 'Granted by staff: ' . $note : 'Free access', $actor);
    return ['sale_id' => null, 'entitlement_id' => $eid, 'free' => true, 'existing' => false];
}

/**
 * Keeps access in step with the invoices: fully paid → active (from the payment, for its duration); cancelled or
 * refunded → revoked; paid amount reduced below the total → suspended; end date passed → expired.
 * $customerId null = everyone (staff pages, daily task). Returns the number of changes.
 */
function lc3_sync(mysqli $conn, ?int $customerId = null): int
{
    lc3_ensure($conn);
    $w = $customerId ? ' AND e.customer_id = ' . (int) $customerId : '';
    $n = 0; $now = lc2_now();
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT e.*, s.status s_status, s.total_amount s_total, s.amount_paid s_paid FROM lc_entitlements e LEFT JOIN sales s ON s.id = e.sale_id WHERE e.status IN ('pending', 'active', 'suspended')$w"), MYSQLI_ASSOC);
    foreach ($rows as $e) {
        $to = null; $why = '';
        if ($e['sale_id']) {
            $paid = $e['s_status'] !== null && !in_array($e['s_status'], ['Cancelled', 'Refunded', 'Reversed'], true) && (float) $e['s_paid'] + 0.01 >= (float) $e['s_total'];
            if ($e['s_status'] === null || in_array($e['s_status'], ['Cancelled', 'Refunded', 'Reversed'], true)) { $to = 'revoked'; $why = 'Invoice ' . ($e['s_status'] ?: 'deleted'); }
            elseif ($e['status'] === 'pending' && $paid) { $to = 'active'; $why = 'Invoice fully paid'; }
            elseif ($e['status'] === 'active' && !$paid) { $to = 'suspended'; $why = 'The invoice is no longer fully paid (payment reversed or changed)'; }
            elseif ($e['status'] === 'suspended' && $paid) { $to = 'active'; $why = 'Invoice fully paid again'; }
        }
        if ($to === null && $e['status'] === 'active' && $e['ends_at'] && $e['ends_at'] < $now) { $to = 'expired'; $why = 'Access period ended'; }
        if ($to === null) { continue; }
        if ($to === 'active' && $e['status'] === 'pending') {
            $ends = $e['access_days'] ? date('Y-m-d H:i:s', strtotime('+' . (int) $e['access_days'] . ' days')) : ($e['ends_at'] ?: null); // CHANGED (batch 64): an institution contract keeps its end date
            $s = mysqli_prepare($conn, "UPDATE lc_entitlements SET status = 'active', starts_at = ?, ends_at = ?, changed_at = ? WHERE id = ?"); $eid = (int) $e['id']; mysqli_stmt_bind_param($s, 'sssi', $now, $ends, $now, $eid); mysqli_stmt_execute($s);
            $who = (int) $e['learner_id'] ? lc3_learner_name($conn, (int) $e['customer_id'], (int) $e['learner_id']) : '';
            lc3_notify($conn, (int) $e['customer_id'], 'Learning access is open' . ($who !== '' ? ' for ' . $who : ''), 'Payment received: learning can start in RM Learning Centre → Online courses.', 'learn.php');
        } else {
            $s = mysqli_prepare($conn, 'UPDATE lc_entitlements SET status = ?, changed_at = ? WHERE id = ?'); $eid = (int) $e['id']; mysqli_stmt_bind_param($s, 'ssi', $to, $now, $eid); mysqli_stmt_execute($s);
        }
        lc3_ent_log($conn, (int) $e['id'], $e['status'], $to, $why, null);
        $n++;
    }
    return $n;
}

/** Active access of a learner (after a sync). */
function lc3_active(mysqli $conn, int $customerId, int $learnerId = 0, bool $fresh = false): array
{
    static $cache = [];
    $key = $customerId . ':' . $learnerId;
    if (isset($cache[$key]) && !$fresh) { return $cache[$key]; }
    $now = lc2_now();
    // a child profile paused or removed by the guardian has no open access
    if ($learnerId && !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_learners WHERE id = $learnerId AND guardian_customer_id = $customerId AND status = 'active'"))) { return $cache[$key] = []; }
    return $cache[$key] = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_entitlements WHERE customer_id = $customerId AND learner_id = $learnerId AND status = 'active' AND (ends_at IS NULL OR ends_at >= '$now')"), MYSQLI_ASSOC);
}

/** The first name of a child profile (or the account holder's name for learner 0). */
function lc3_learner_name(mysqli $conn, int $customerId, int $learnerId): string
{
    if (!$learnerId) { return (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT name FROM customers WHERE id = $customerId"))[0] ?? ''); }
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT first_name, last_name FROM lc_learners WHERE id = $learnerId AND guardian_customer_id = $customerId"));
    return $r ? trim($r[0] . ' ' . $r[1]) : '';
}

/** Category ids under a category (itself included). */
function lc3_cat_subtree(mysqli $conn, int $cat): array
{
    static $all = null; if ($all === null) { $all = lc2_categories($conn); }
    return lc2_category_descendants($all, $cat);
}

/** Does an active access cover this course (all of it)? */
function lc3_covers_course(mysqli $conn, array $e, int $courseId): bool
{
    if ($e['kind'] === 'subscription') { return true; }
    if ($e['kind'] === 'course') { return (int) $e['course_id'] === $courseId; }
    if ($e['kind'] === 'subject') {
        $cats = lc3_cat_subtree($conn, (int) $e['ref_id']);
        return (bool) mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_course_categories WHERE course_id = $courseId AND category_id IN (" . implode(',', $cats) . ')'));
    }
    return false;
}

/** May the learner open this lesson? (the course, its unit, the lesson itself, a subject or a subscription). */
function lc3_can_lesson(mysqli $conn, int $customerId, array $lesson, int $learnerId = 0): bool
{
    foreach (lc3_active($conn, $customerId, $learnerId) as $e) {
        if (lc3_covers_course($conn, $e, (int) $lesson['course_id'])) { return true; }
        if ($e['kind'] === 'unit' && (int) $e['ref_id'] === (int) $lesson['module_id']) { return true; }
        if ($e['kind'] === 'lesson' && (int) $e['ref_id'] === (int) $lesson['id']) { return true; }
    }
    return false;
}

function lc3_can_activity(mysqli $conn, int $customerId, array $a, int $learnerId = 0): bool
{
    foreach (lc3_active($conn, $customerId, $learnerId) as $e) { if ($e['kind'] === 'activity' && (int) $e['ref_id'] === (int) $a['id']) { return true; } }
    if ($a['lesson_id']) { $l = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, course_id, module_id FROM lc_lessons WHERE id = ' . (int) $a['lesson_id'])); if ($l && lc3_can_lesson($conn, $customerId, $l, $learnerId)) { return true; } }
    return false;
}

/** The learner already holds what this product gives. */
function lc3_has(mysqli $conn, int $customerId, array $p, int $learnerId = 0): bool
{
    foreach (lc3_active($conn, $customerId, $learnerId) as $e) {
        if ((int) $e['product_id'] === (int) $p['id']) { return true; }
        if ($p['course_id'] && in_array($p['kind'], ['course', 'unit', 'lesson', 'activity', 'exam'], true) && lc3_covers_course($conn, $e, (int) $p['course_id'])) { return true; }
    }
    return false;
}

/* ------------------------------------------------------------------ what learners see */

/** Published units and lessons of a course (what is live for learners). */
function lc3_outline(mysqli $conn, int $courseId): array
{
    $units = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_modules WHERE course_id = $courseId AND content_status = 'Published' ORDER BY sort, id"), MYSQLI_ASSOC);
    foreach ($units as &$u) {
        $u['lessons'] = mysqli_fetch_all(mysqli_query($conn, 'SELECT id, course_id, module_id, title, summary, minutes, sort FROM lc_lessons WHERE module_id = ' . (int) $u['id'] . ' AND published_json IS NOT NULL ORDER BY sort, id'), MYSQLI_ASSOC);
    }
    return $units;
}

/** Published online courses (outline published at least once and at least one live unit). */
function lc3_catalogue(mysqli $conn): array
{
    return mysqli_fetch_all(mysqli_query($conn, "SELECT c.*, (SELECT category_id FROM lc_course_categories cc WHERE cc.course_id = c.id AND cc.is_primary = 1 LIMIT 1) primary_cat FROM lc_courses c
        WHERE c.content_published_at IS NOT NULL AND c.content_status NOT IN ('Archived', 'Unpublished') AND EXISTS (SELECT 1 FROM lc_modules m WHERE m.course_id = c.id AND m.content_status = 'Published') ORDER BY c.title"), MYSQLI_ASSOC);
}

function lc3_progress(mysqli $conn, int $customerId, int $courseId, int $learnerId = 0): array
{
    $live = []; foreach (lc3_outline($conn, $courseId) as $u) { foreach ($u['lessons'] as $l) { $live[] = (int) $l['id']; } }
    $p = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_progress WHERE customer_id = $customerId AND learner_id = $learnerId AND course_id = $courseId"), MYSQLI_ASSOC) as $r) { $p[(int) $r['lesson_id']] = $r; }
    $done = count(array_filter($live, function ($id) use ($p) { return ($p[$id]['status'] ?? '') === 'completed'; }));
    $last = null; foreach ($p as $r) { if (!$last || $r['last_at'] > $last['last_at']) { $last = $r; } }
    $next = null; foreach ($live as $id) { if (($p[$id]['status'] ?? '') !== 'completed') { $next = $id; break; } }
    return ['lessons' => count($live), 'done' => $done, 'pct' => $live ? (int) round(100 * $done / count($live)) : 0, 'by_lesson' => $p, 'last' => $last, 'resume' => $last && ($p[(int) $last['lesson_id']]['status'] ?? '') !== 'completed' ? (int) $last['lesson_id'] : $next,
            'seconds' => array_sum(array_map(function ($r) { return (int) $r['seconds']; }, $p))];
}

function lc3_touch(mysqli $conn, int $customerId, array $lesson, int $seconds = 0, bool $complete = false, int $learnerId = 0): void
{
    $now = lc2_now(); $lid = (int) $lesson['id']; $cid = (int) $lesson['course_id']; $sec = max(0, min(3600, $seconds)); $w = "customer_id = $customerId AND learner_id = $learnerId AND lesson_id = $lid";
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_progress WHERE $w"));
    if (!$r) { mysqli_query($conn, "INSERT INTO lc_progress (customer_id, learner_id, lesson_id, course_id, status, first_at, last_at, seconds, opens) VALUES ($customerId, $learnerId, $lid, $cid, 'started', '$now', '$now', $sec, 1)"); }
    else { mysqli_query($conn, "UPDATE lc_progress SET last_at = '$now', seconds = seconds + $sec" . ($seconds === 0 && !$complete ? ', opens = opens + 1' : '') . " WHERE $w"); }
    if ($complete) { mysqli_query($conn, "UPDATE lc_progress SET status = 'completed', completed_at = COALESCE(completed_at, '$now') WHERE $w"); }
}

/** Every file of a published lesson snapshot (to serve only those to learners). */
function lc3_snapshot_refs(array $snap): array
{
    return array_values(array_filter(array_map(function ($b) { return $b['file_ref'] ?? null; }, $snap['blocks'] ?? [])));
}