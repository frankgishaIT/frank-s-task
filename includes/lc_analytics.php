<?php
/**
 * NEW FILE: includes/lc_analytics.php — ONLINE LEARNING ANALYTICS (spec 24 §14, batch 73).
 * Every figure is read from the records when asked — nothing is stored twice:
 *   learners   lc_entitlements (access), lc_progress / lc_learn_days (progress, time), lc_activity_attempts, lc_exam_attempts
 *   content    lc_courses / lc_modules / lc_lessons / lc_activities (states), lc_content_reviews (approvals), lc_questions,
 *              curriculum coverage (lc2_coverage), exam answers (difficult topics)
 *   people     lc_assignments / versions / log, lc_tutor_requests, lc_work_payments
 *   money      the RM SALES of the learning entitlements, the institution contracts and the tutoring sessions (the same
 *              rows as Sales), and the learning payments posted to Transactions — so the figures reconcile with them.
 * $from / $to are dates (Y-m-d); $course 0 = all courses.
 */
require_once __DIR__ . '/lc_helpers.php';
require_once __DIR__ . '/lc_access.php';

function lc10_rows(mysqli $conn, string $sql): array { try { return mysqli_fetch_all(mysqli_query($conn, $sql), MYSQLI_ASSOC); } catch (Throwable $e) { error_log('lc10: ' . $e->getMessage()); return []; } }
function lc10_pct($a, $b): ?float { return $b ? round(100 * $a / $b, 1) : null; }
function lc10_in(string $d, string $from, string $to): bool { $d = substr($d, 0, 10); return $d >= $from && $d <= $to; }

/** Courses with learners: per (customer, learner, course) the access, progress and last activity. */
function lc10_access(mysqli $conn, int $course = 0): array
{
    $online = []; foreach (lc10_rows($conn, 'SELECT id, title FROM lc_courses WHERE is_online = 1 ORDER BY title') as $c) { $online[(int) $c['id']] = $c['title']; }
    if ($course) { $online = array_intersect_key($online, [$course => 1]); }
    $o = [];
    foreach (lc10_rows($conn, "SELECT DISTINCT customer_id, learner_id FROM lc_entitlements WHERE status = 'active'") as $h) {
        $c = (int) $h['customer_id']; $l = (int) $h['learner_id']; $act = lc3_active($conn, $c, $l);
        foreach ($online as $id => $t) {
            $cov = false; foreach ($act as $e) { if (lc3_covers_course($conn, $e, $id)) { $cov = true; break; } }
            if ($cov) { $o[] = ['c' => $c, 'l' => $l, 'course' => $id, 'title' => $t, 'pg' => lc3_progress($conn, $c, $id, $l)]; }
        }
    }
    return $o;
}

function lc10_exec(mysqli $conn, string $from, string $to, int $course = 0): array
{
    $cw = $course ? " AND course_id = $course" : '';
    $ents = lc10_rows($conn, "SELECT e.*, s.total_amount s_total, s.amount_paid s_paid, s.status s_status FROM lc_entitlements e LEFT JOIN sales s ON s.id = e.sale_id WHERE 1 = 1" . ($course ? " AND (e.course_id = $course OR e.course_id IS NULL)" : ''));
    $reg = []; $paying = []; $newE = 0;
    foreach ($ents as $e) {
        $k = $e['customer_id'] . ':' . $e['learner_id']; $reg[$k] = true;
        if ($e['sale_id'] && (float) $e['s_total'] > 0 && (float) $e['s_paid'] + 0.01 >= (float) $e['s_total'] && !in_array($e['s_status'], ['Cancelled', 'Refunded', 'Reversed'], true)) { $paying[$k] = true; }
        if (lc10_in((string) $e['created_at'], $from, $to)) { $newE++; }
    }
    $active = lc10_rows($conn, "SELECT DISTINCT customer_id, learner_id FROM lc_progress WHERE last_at >= '$from 00:00:00' AND last_at <= '$to 23:59:59'$cw");
    $acc = lc10_access($conn, $course); $full = count(array_filter($acc, function ($a) { return $a['pg']['lessons'] && $a['pg']['done'] >= $a['pg']['lessons']; }));
    $ex = lc10_rows($conn, "SELECT a.passed FROM lc_exam_attempts a JOIN lc_papers p ON p.id = a.paper_id WHERE a.status = 'marked' AND a.submitted_at >= '$from 00:00:00' AND a.submitted_at <= '$to 23:59:59'" . ($course ? " AND p.course_id = $course" : ''));
    $certs = lc10_rows($conn, "SELECT id FROM lc_certificates WHERE source = 'online' AND status <> 'Revoked' AND issued_at >= '$from 00:00:00' AND issued_at <= '$to 23:59:59'$cw");
    $skills = 0; try { $ids = []; foreach (lc10_rows($conn, "SELECT id, course_ids FROM sb_skills WHERE course_ids IS NOT NULL AND course_ids <> ''") as $s) { if (!$course || in_array($course, array_map('intval', explode(',', $s['course_ids'])), true)) { $ids[] = (int) $s['id']; } }
        if ($ids) { $skills = (int) (lc10_rows($conn, "SELECT COUNT(*) n FROM sb_person_skills WHERE skill_id IN (" . implode(',', $ids) . ") AND status IN ('Verified', 'Workplace Proven')")[0]['n'] ?? 0); } } catch (Throwable $e) { }
    $m = lc10_money($conn, $from, $to, $course);
    return ['registered' => count($reg), 'active' => count($active), 'paying' => count($paying), 'enrolments' => $newE, 'with_access' => count($acc), 'completed' => $full,
        'completion' => lc10_pct($full, count($acc)), 'exams' => count($ex), 'exam_pass' => lc10_pct(count(array_filter($ex, function ($x) { return (int) $x['passed']; })), count($ex)),
        'certificates' => count($certs), 'verified_skills' => $skills, 'revenue' => $m['received'], 'expenses' => $m['expenses'], 'net' => $m['received'] - $m['refunds'] - $m['expenses'], 'money' => $m];
}

/** Learners: per course and per activity type, learning time, attempts and improvement, dropouts. */
function lc10_learners(mysqli $conn, string $from, string $to, int $course = 0): array
{
    $acc = lc10_access($conn, $course); $by = []; $cut = date('Y-m-d H:i:s', time() - 30 * 86400);
    foreach ($acc as $a) {
        $k = $a['course']; if (!isset($by[$k])) { $by[$k] = ['title' => $a['title'], 'learners' => 0, 'started' => 0, 'completed' => 0, 'pct' => 0, 'seconds' => 0, 'dropped' => 0]; }
        $p = $a['pg']; $by[$k]['learners']++; $by[$k]['pct'] += $p['pct']; $by[$k]['seconds'] += $p['seconds'];
        if ($p['last']) { $by[$k]['started']++; }
        if ($p['lessons'] && $p['done'] >= $p['lessons']) { $by[$k]['completed']++; }
        elseif ($p['last'] && $p['last']['last_at'] < $cut) { $by[$k]['dropped']++; }
    }
    foreach ($by as &$b) { $b['avg_pct'] = $b['learners'] ? round($b['pct'] / $b['learners']) : 0; $b['completion'] = lc10_pct($b['completed'], $b['learners']); $b['dropout'] = lc10_pct($b['dropped'], $b['started']); } unset($b);
    $cw = $course ? " AND t.course_id = $course" : '';
    $att = lc10_rows($conn, "SELECT t.activity_id, t.customer_id, t.learner_id, t.score, t.max_score, t.passed, t.created_at, a.type, a.title, a.lesson_id FROM lc_activity_attempts t JOIN lc_activities a ON a.id = t.activity_id WHERE t.status = 'marked' AND t.max_score > 0 AND t.created_at >= '$from 00:00:00' AND t.created_at <= '$to 23:59:59'$cw ORDER BY t.id");
    $types = []; $seq = []; $acts = [];
    foreach ($att as $t) {
        $p = 100 * (float) $t['score'] / (float) $t['max_score'];
        $ty = $t['type']; if (!isset($types[$ty])) { $types[$ty] = ['n' => 0, 'sum' => 0, 'passed' => 0]; } $types[$ty]['n']++; $types[$ty]['sum'] += $p; if ((int) $t['passed']) { $types[$ty]['passed']++; }
        $seq[$t['activity_id'] . ':' . $t['customer_id'] . ':' . $t['learner_id']][] = $p;
        $ai = (int) $t['activity_id']; if (!isset($acts[$ai])) { $acts[$ai] = ['title' => $t['title'], 'type' => $ty, 'lesson' => (int) $t['lesson_id'], 'n' => 0, 'sum' => 0]; } $acts[$ai]['n']++; $acts[$ai]['sum'] += $p;
    }
    $impr = ['pairs' => 0, 'first' => 0, 'best' => 0, 'improved' => 0];
    foreach ($seq as $s) { if (count($s) < 2) { continue; } $impr['pairs']++; $impr['first'] += $s[0]; $impr['best'] += max($s); if (max($s) > $s[0] + 0.01) { $impr['improved']++; } }
    $days = lc10_rows($conn, "SELECT day, SUM(seconds) s FROM lc_learn_days WHERE day >= '$from' AND day <= '$to' GROUP BY day ORDER BY day");
    $months = []; foreach ($days as $d) { $ym = substr($d['day'], 0, 7); $months[$ym] = ($months[$ym] ?? 0) + (int) $d['s']; }
    uasort($acts, function ($a, $b) { return ($a['sum'] / max(1, $a['n'])) <=> ($b['sum'] / max(1, $b['n'])); });
    return ['courses' => $by, 'types' => $types, 'improvement' => $impr, 'hours_by_month' => $months, 'difficult' => array_slice(array_filter($acts, function ($a) { return $a['n'] >= 3; }), 0, 10, true), 'attempts' => count($att)];
}

/** Content: states, approvals, pending review, coverage, question bank, difficult topics. */
function lc10_content(mysqli $conn, string $from, string $to, int $course = 0): array
{
    $cw = $course ? " WHERE course_id = $course" : '';
    $state = function ($t, $col, $w) use ($conn) { $o = []; foreach (lc10_rows($conn, "SELECT $col s, COUNT(*) n FROM $t$w GROUP BY $col") as $r) { $o[$r['s']] = (int) $r['n']; } return $o; };
    $courses = $state('lc_courses', 'content_status', $course ? " WHERE id = $course AND is_online = 1" : ' WHERE is_online = 1');
    $lessons = $state('lc_lessons', 'status', $cw); $acts = $state('lc_activities', 'status', $cw);
    $units = (int) (lc10_rows($conn, 'SELECT COUNT(*) n FROM lc_modules' . ($course ? " WHERE course_id = $course" : ''))[0]['n'] ?? 0);
    $subjects = (int) (lc10_rows($conn, 'SELECT COUNT(DISTINCT category_id) n FROM lc_course_categories' . ($course ? " WHERE course_id = $course" : ''))[0]['n'] ?? 0);
    $rev = lc10_rows($conn, "SELECT item_type, to_status FROM lc_content_reviews WHERE at >= '$from 00:00:00' AND at <= '$to 23:59:59'");
    $dec = ['Approved' => 0, 'Revision Requested' => 0, 'Published' => 0, 'Submitted' => 0];
    foreach ($rev as $r) { if (isset($dec[$r['to_status']])) { $dec[$r['to_status']]++; } }
    $pending = [];
    foreach ([['course', 'lc_courses', 'content_status', 'id', 'title'], ['lesson', 'lc_lessons', 'status', 'course_id', 'title'], ['activity', 'lc_activities', 'status', 'course_id', 'title']] as [$k, $t, $col, $cc, $tt]) {
        foreach (lc10_rows($conn, "SELECT id, $tt title, $col st, " . ($k === 'course' ? 'id' : 'course_id') . " cid FROM $t WHERE $col IN ('Submitted', 'Academic Review', 'Quality Review')" . ($course ? " AND $cc = $course" : '') . ' ORDER BY id LIMIT 100') as $r) { $pending[] = ['kind' => $k, 'title' => $r['title'], 'status' => $r['st'], 'course' => (int) $r['cid']]; }
    }
    $cov = [];
    try { require_once __DIR__ . '/lc_content.php'; foreach (lc10_rows($conn, 'SELECT id, name FROM lc_curricula WHERE is_active = 1 ORDER BY name') as $cu) { $x = lc2_coverage($conn, (int) $cu['id']); $cov[] = ['id' => (int) $cu['id'], 'name' => $cu['name'], 'leaves' => $x['leaves'], 'covered' => $x['covered'], 'in_progress' => $x['in_progress'], 'pct' => $x['pct']]; } } catch (Throwable $e) { }
    $qb = []; foreach (lc10_rows($conn, 'SELECT status, COUNT(*) n FROM lc_questions GROUP BY status') as $r) { $qb[$r['status']] = (int) $r['n']; }
    // difficult topics: exam answers of marked attempts, grouped by the question's topic (from the frozen paper)
    $topics = [];
    foreach (lc10_rows($conn, "SELECT a.id, a.paper_json FROM lc_exam_attempts a JOIN lc_papers p ON p.id = a.paper_id WHERE a.status IN ('marked', 'marking') AND a.submitted_at >= '$from 00:00:00' AND a.submitted_at <= '$to 23:59:59'" . ($course ? " AND p.course_id = $course" : '') . ' ORDER BY a.id DESC LIMIT 500') as $a) {
        $map = []; foreach ((json_decode((string) $a['paper_json'], true)['sections'] ?? []) as $s) { foreach ($s['items'] as $it) { $map[$it['key']] = trim((string) ($it['q']['topic'] ?? '')) ?: 'No topic'; } }
        foreach (lc10_rows($conn, 'SELECT item_key, score, max_score FROM lc_exam_answers WHERE attempt_id = ' . (int) $a['id'] . ' AND skipped = 0 AND score IS NOT NULL AND max_score > 0') as $r) {
            $tp = $map[$r['item_key']] ?? 'No topic'; if (!isset($topics[$tp])) { $topics[$tp] = ['n' => 0, 'score' => 0, 'max' => 0]; }
            $topics[$tp]['n']++; $topics[$tp]['score'] += max(0, (float) $r['score']); $topics[$tp]['max'] += (float) $r['max_score'];
        }
    }
    uasort($topics, function ($a, $b) { return ($a['score'] / max(0.01, $a['max'])) <=> ($b['score'] / max(0.01, $b['max'])); });
    return ['courses' => $courses, 'units' => $units, 'subjects' => $subjects, 'lessons' => $lessons, 'activities' => $acts, 'decisions' => $dec, 'pending' => $pending, 'coverage' => $cov, 'questions' => $qb, 'topics' => $topics];
}

/** Contributors and tutors. */
function lc10_people(mysqli $conn, string $from, string $to): array
{
    $o = [];
    if (!is_file(__DIR__ . '/lc_work.php')) { return $o; }
    require_once __DIR__ . '/lc_work.php'; lc8_ensure($conn);
    foreach (lc10_rows($conn, 'SELECT party_id FROM lc_contributors ORDER BY party_id') as $p) {
        $pid = (int) $p['party_id']; $c = lc8_contributor($conn, $pid); if (!$c) { continue; }
        $as = lc10_rows($conn, "SELECT id, status, created_at, approved_at FROM lc_assignments WHERE party_id = $pid");
        $inP = array_filter($as, function ($a) use ($from, $to) { return lc10_in((string) $a['created_at'], $from, $to); });
        $ids = array_map('intval', array_column($as, 'id')); $log = $ids ? lc10_rows($conn, 'SELECT action, at FROM lc_assignment_log WHERE assignment_id IN (' . implode(',', $ids) . ')') : [];
        $logP = array_filter($log, function ($l) use ($from, $to) { return lc10_in((string) $l['at'], $from, $to); });
        $cnt = function ($acts) use ($logP) { return count(array_filter($logP, function ($l) use ($acts) { return in_array($l['action'], $acts, true); })); };
        $approved = $cnt(['approved']); $revisions = $cnt(['academic_revision', 'quality_revision']);
        $ts = lc10_rows($conn, "SELECT status, rating, review_status, completed_at, cancelled_by FROM lc_tutor_requests WHERE party_id = $pid");
        $done = array_filter($ts, function ($t) use ($from, $to) { return $t['status'] === 'completed' && lc10_in((string) $t['completed_at'], $from, $to); });
        $rated = array_filter($ts, function ($t) { return $t['rating'] !== null && $t['review_status'] === 'approved'; });
        $m = lc8_money_of($conn, $pid);
        $o[] = ['party' => $pid, 'name' => $c['display'], 'roles' => lc8_roles_text($c), 'assigned' => count($inP), 'submitted' => $cnt(['submitted']), 'approved' => $approved, 'revisions' => $revisions,
            'approval_rate' => lc10_pct($approved, $approved + $revisions), 'open' => count(array_filter($as, function ($a) { return in_array($a['status'], ['offered', 'accepted', 'submitted', 'quality', 'revision'], true); })),
            'sessions' => count($done), 'upcoming' => count(array_filter($ts, function ($t) { return in_array($t['status'], ['payment', 'scheduled'], true); })), 'cancel_tutor' => count(array_filter($ts, function ($t) { return $t['status'] === 'cancelled'; })),
            'rating' => $rated ? round(array_sum(array_column($rated, 'rating')) / count($rated), 1) : null, 'ratings' => count($rated), 'earned' => $m['earned'], 'paid' => $m['paid'], 'outstanding' => $m['outstanding']];
    }
    return $o;
}

/**
 * Money from the RM sales of learning (entitlements, institution contracts, tutoring) and the learning payments posted
 * to Transactions. 'sales' lists every sale (drill-down / reconciliation). Received = amount paid on sales dated in the period.
 */
function lc10_money(mysqli $conn, string $from, string $to, int $course = 0): array
{
    $sales = [];
    $add = function (array $r, string $kind, ?int $courseId, string $what, ?string $inst = null, float $rmShare = -1) use (&$sales) {
        $id = (int) $r['sale_id']; if (!$id || isset($sales[$id])) { return; }
        $sales[$id] = ['id' => $id, 'date' => substr((string) $r['sale_date'], 0, 10), 'kind' => $kind, 'course' => $courseId, 'what' => $what, 'institution' => $inst, 'total' => (float) $r['total_amount'], 'paid' => (float) $r['amount_paid'],
            'discount' => (float) $r['discount_amount'], 'status' => (string) $r['status'], 'rm_share' => $rmShare];
    };
    foreach (lc10_rows($conn, "SELECT e.sale_id, e.course_id, e.contract_id, p.kind, p.name, p.course_id pcourse, s.sale_date, s.total_amount, s.amount_paid, s.discount_amount, s.status FROM lc_entitlements e JOIN lc_products p ON p.id = e.product_id JOIN sales s ON s.id = e.sale_id WHERE e.sale_id IS NOT NULL") as $r) {
        $add($r, $r['kind'] === 'exam' ? 'Examination' : (LC3_KINDS[$r['kind']] ?? $r['kind']), $r['course_id'] ? (int) $r['course_id'] : ($r['pcourse'] ? (int) $r['pcourse'] : null), (string) $r['name']);
    }
    foreach (lc10_rows($conn, "SELECT k.sale_id, k.id kid, p.kind, p.name, p.course_id, i.name iname, s.sale_date, s.total_amount, s.amount_paid, s.discount_amount, s.status FROM lc_inst_contracts k JOIN lc_institutions i ON i.id = k.institution_id JOIN lc_products p ON p.id = k.product_id JOIN sales s ON s.id = k.sale_id WHERE k.sale_id IS NOT NULL") as $r) {
        $add($r, 'Institution contract', $r['course_id'] ? (int) $r['course_id'] : null, (string) $r['name'], (string) $r['iname']);
    }
    foreach (lc10_rows($conn, "SELECT t.sale_id, t.course_id, t.subject, t.price, t.tutor_amount, s.sale_date, s.total_amount, s.amount_paid, s.discount_amount, s.status FROM lc_tutor_requests t JOIN sales s ON s.id = t.sale_id WHERE t.sale_id IS NOT NULL") as $r) {
        $add($r, 'Tutoring', $r['course_id'] ? (int) $r['course_id'] : null, 'Tutoring: ' . $r['subject'], null, (float) $r['price'] > 0 ? 1 - (float) $r['tutor_amount'] / (float) $r['price'] : 1);
    }
    if ($course) { $sales = array_filter($sales, function ($s) use ($course) { return $s['course'] === $course; }); }
    $cTitle = []; foreach (lc10_rows($conn, 'SELECT id, title FROM lc_courses') as $c) { $cTitle[(int) $c['id']] = $c['title']; }
    $subj = []; foreach (lc10_rows($conn, 'SELECT x.course_id, c.name FROM lc_course_categories x JOIN lc_categories c ON c.id = x.category_id WHERE x.is_primary = 1') as $r) { $subj[(int) $r['course_id']] = $r['name']; }
    $o = ['invoiced' => 0.0, 'received' => 0.0, 'discounts' => 0.0, 'refunds' => 0.0, 'outstanding' => 0.0, 'by_kind' => [], 'by_course' => [], 'by_subject' => [], 'by_institution' => [], 'tutoring' => ['received' => 0.0, 'rm' => 0.0, 'tutors' => 0.0], 'sales' => []];
    foreach ($sales as $s) {
        $void = in_array($s['status'], ['Cancelled', 'Reversed'], true); $ref = $s['status'] === 'Refunded';
        if (!$void && !$ref) { $o['outstanding'] += max(0, $s['total'] - $s['paid']); }
        if (!lc10_in($s['date'], $from, $to)) { continue; }
        $o['sales'][] = $s; if ($void) { continue; }
        $o['invoiced'] += $s['total']; $o['discounts'] += $s['discount'];
        if ($ref) { $o['refunds'] += $s['paid']; }
        $o['received'] += $s['paid'];
        $k = $s['kind']; $o['by_kind'][$k] = ($o['by_kind'][$k] ?? 0) + $s['paid'];
        $ct = $s['course'] ? ($cTitle[$s['course']] ?? 'Course #' . $s['course']) : ($k === 'Tutoring' ? 'Tutoring (no course)' : 'All courses (subscriptions, subjects)'); $o['by_course'][$ct] = ($o['by_course'][$ct] ?? 0) + $s['paid'];
        $sj = $s['course'] ? ($subj[$s['course']] ?? 'No subject') : ($k === 'Tutoring' ? 'Tutoring (no course)' : 'Several subjects'); $o['by_subject'][$sj] = ($o['by_subject'][$sj] ?? 0) + $s['paid'];
        if ($s['institution']) { $o['by_institution'][$s['institution']] = ($o['by_institution'][$s['institution']] ?? 0) + $s['paid']; }
        if ($k === 'Tutoring') { $o['tutoring']['received'] += $s['paid']; $o['tutoring']['rm'] += $s['paid'] * $s['rm_share']; $o['tutoring']['tutors'] += $s['paid'] * (1 - $s['rm_share']); }
    }
    foreach (['by_kind', 'by_course', 'by_subject', 'by_institution'] as $k) { arsort($o[$k]); }
    usort($o['sales'], function ($a, $b) { return strcmp($b['date'], $a['date']) ?: $b['id'] <=> $a['id']; });
    $pays = lc10_rows($conn, "SELECT w.*, t.id tx, t.deleted_at FROM lc_work_payments w LEFT JOIN transactions t ON t.id = w.transaction_id WHERE w.status = 'recorded' AND w.paid_on >= '$from' AND w.paid_on <= '$to' ORDER BY w.paid_on DESC");
    $o['payments'] = $pays; $o['contributors'] = 0.0; $o['tutors_paid'] = 0.0;
    foreach ($pays as $p) { if ($p['deleted_at']) { continue; } if ($p['assignment_id']) { $o['contributors'] += (float) $p['amount']; } else { $o['tutors_paid'] += (float) $p['amount']; } }
    $o['expenses'] = $o['contributors'] + $o['tutors_paid'];
    $o['net_revenue'] = $o['received'] - $o['refunds'];
    $o['gross_profit'] = $o['net_revenue'] - $o['tutors_paid'] - $o['contributors'];
    $o['owed_people'] = 0.0; try { if (is_file(__DIR__ . '/lc_work.php')) { require_once __DIR__ . '/lc_work.php'; lc8_ensure($conn); } foreach (lc10_rows($conn, 'SELECT party_id FROM lc_contributors') as $p) { $o['owed_people'] += lc8_money_of($conn, (int) $p['party_id'])['outstanding']; } } catch (Throwable $e) { }
    return $o;
}