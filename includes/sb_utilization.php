<?php
/**
 * NEW FILE: includes/sb_utilization.php — SERVICE-TO-SKILL MAPPING and AUTOMATIC SKILL UTILIZATION (Task 7).
 *
 * Mapping (7.1)  One source of truth: each SkillBank skill lists the services it is needed for (sb_skills.product_ids, as in the
 *                skill editor). This file adds the view FROM THE SERVICE side: any service, new or old, can be linked to any
 *                active skills at any time (and unlinked), without developer work; every change is in the SkillBank log.
 * Roles (7.2)    For each sale line of a service, MY MOTIVE knows, and never mixes up:
 *                  1. who RECORDED the sale (sales.recorded_by)                 — context only, not skill use
 *                  2. who DELIVERED the service (internal delivery record, or the approved "Deliver" task)
 *                  3. who DELEGATED it (dl_delegations.created_by)              — context only, not skill use
 *                  4. the RM TASKER who completed the delegation (completed / verified delegation)
 * Records (7.3)  For every completed service whose service has mapped skills, one record per skill and per person who did the
 *                work (2 or 4): person, skill, service, sale / task reference, completion date, delivery role, and the person's
 *                SkillBank status for that skill AT THAT TIME (Verified, Declared, Not on profile…). Using a skill NEVER
 *                verifies it: verification stays the SkillBank assessment procedure. When the source disappears (delivery record
 *                removed, delegation reopened or cancelled), the record is voided with the reason — never deleted.
 * Delegation (7.4) Already enforced by Sales → Service delivery (dl_delivery.php): a delivered line is no longer offered for
 *                delegation; reopening needs a Manager / Admin with a reason (logged). The voiding above follows it.
 */
require_once __DIR__ . '/skillbank_helpers.php';
require_once __DIR__ . '/dl_delivery.php';

const SKU_ROLES = ['delivered' => 'Delivered the service (employee)', 'task' => 'Delivered the service (approved Deliver task)', 'tasker' => 'Completed the delegation (RM Tasker)'];

function sku_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM sb_skill_use LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if ($ok) { return; }
    try {
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS sb_skill_use (id INT(11) NOT NULL AUTO_INCREMENT, ukey VARCHAR(80) NOT NULL, person_type VARCHAR(10) NOT NULL, person_id INT(11) NOT NULL,
            skill_id INT(11) NOT NULL, product_id INT(11) NOT NULL, sale_id INT(11) NOT NULL, sale_item_id INT(11) NOT NULL, delegation_id INT(11) NULL, task_id INT(11) NULL,
            role VARCHAR(10) NOT NULL, recorded_by INT(11) NULL, delegated_by INT(11) NULL, completed_on DATE NOT NULL, verification_status VARCHAR(25) NOT NULL,
            status VARCHAR(8) NOT NULL DEFAULT 'Active', void_reason VARCHAR(255) NULL, voided_at DATETIME NULL, created_at DATETIME NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY uk (ukey), KEY p (person_type, person_id), KEY s (skill_id), KEY sl (sale_item_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { error_log('sku_ensure: ' . $e->getMessage()); }
}

/* ---------------------------------------------------------------- mapping (7.1) */

/** Skills mapped to a service: id => row. */
function sku_service_skills(mysqli $conn, int $productId): array
{
    $out = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT s.id, s.name, s.required_level, s.product_ids, c.name category FROM sb_skills s LEFT JOIN sb_categories c ON c.id = s.category_id WHERE s.is_active = 1 AND s.product_ids IS NOT NULL AND s.product_ids <> ''"), MYSQLI_ASSOC) as $s) {
        if (in_array($productId, sb_ids($s['product_ids']), true)) { $out[(int) $s['id']] = $s; }
    }
    return $out;
}

/** Sets the skills of a service (adds / removes the service on each skill). Returns [added names, removed names]. */
function sku_set_service_skills(mysqli $conn, int $productId, array $skillIds, int $actor): array
{
    $want = array_values(array_unique(array_filter(array_map('intval', $skillIds))));
    $have = array_keys(sku_service_skills($conn, $productId));
    $added = []; $removed = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name, product_ids FROM sb_skills WHERE is_active = 1'), MYSQLI_ASSOC) as $s) {
        $sid = (int) $s['id']; $ids = sb_ids($s['product_ids']); $in = in_array($productId, $ids, true);
        if (in_array($sid, $want, true) && !$in) { $ids[] = $productId; $added[] = $s['name']; }
        elseif (!in_array($sid, $want, true) && in_array($sid, $have, true) && $in) { $ids = array_values(array_diff($ids, [$productId])); $removed[] = $s['name']; }
        else { continue; }
        $csv = $ids ? implode(',', $ids) : null;
        $st = mysqli_prepare($conn, 'UPDATE sb_skills SET product_ids = ? WHERE id = ?'); mysqli_stmt_bind_param($st, 'si', $csv, $sid); mysqli_stmt_execute($st);
    }
    if ($added || $removed) {
        $pn = (string) (mysqli_fetch_row(mysqli_query($conn, "SELECT product_name FROM products WHERE id = $productId"))[0] ?? '#' . $productId);
        sb_log($conn, $actor, null, null, null, 'Service skills changed', $pn . ($added ? ' · added: ' . implode(', ', $added) : '') . ($removed ? ' · removed: ' . implode(', ', $removed) : ''));
    }
    return [$added, $removed];
}

/* ---------------------------------------------------------------- utilization (7.2, 7.3) */

/** The person's SkillBank status for a skill now (stored with each record as "verification status at that time"). */
function sku_status(mysqli $conn, string $ptype, int $pid, int $skillId): string
{
    static $c = [];
    $k = "$ptype:$pid:$skillId";
    if (!isset($c[$k])) {
        $r = mysqli_fetch_row(mysqli_query($conn, "SELECT status FROM sb_person_skills WHERE person_type = '" . mysqli_real_escape_string($conn, $ptype) . "' AND person_id = $pid AND skill_id = $skillId"));
        $c[$k] = $r ? (string) $r[0] : 'Not on profile';
    }
    return $c[$k];
}

/**
 * Brings the records in line with the facts for these sales (null = sales of the last $days days). Creates missing records,
 * voids those whose source no longer holds. Returns ['created' => n, 'voided' => n].
 */
function sku_sync(mysqli $conn, ?array $saleIds = null, int $days = 400): array
{
    sku_ensure($conn); dld_ensure($conn);
    $where = $saleIds !== null ? 'si.sale_id IN (' . (implode(',', array_map('intval', $saleIds)) ?: '0') . ')' : "s.sale_date >= '" . date('Y-m-d', strtotime("-$days days")) . "'";
    $map = []; // product id => skill ids
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, product_ids FROM sb_skills WHERE is_active = 1 AND product_ids IS NOT NULL AND product_ids <> ''"), MYSQLI_ASSOC) as $s) { foreach (sb_ids($s['product_ids']) as $p) { $map[$p][] = (int) $s['id']; } }
    $lines = mysqli_fetch_all(mysqli_query($conn, "SELECT si.id, si.sale_id, si.product_id, s.recorded_by, s.status sale_status, s.sale_date FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products p ON p.id = si.product_id WHERE p.item_type = 'Service' AND $where"), MYSQLI_ASSOC);
    if (!$lines) { return ['created' => 0, 'voided' => 0]; }
    $saleSet = array_values(array_unique(array_map(function ($l) { return (int) $l['sale_id']; }, $lines)));
    $internal = dld_internal($conn, $saleSet); // item id => [how, name, date, note]
    $ids = implode(',', $saleSet);
    $who = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT sale_item_id, delivered_by, delivered_on FROM dl_internal_delivery WHERE sale_id IN ($ids)"), MYSQLI_ASSOC) as $r) { $who[(int) $r['sale_item_id']] = $r; }
    $tasks = []; // sale id => [user, date, task id]
    try { foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT l.source_id sale_id, t.id, t.assigned_to, COALESCE(t.submitted_at, t.reviewed_at) d FROM task_links l JOIN tasks t ON t.id = l.task_id WHERE l.source_type = 'sale' AND l.kind = 'deliver' AND t.status = 'Approved' AND l.source_id IN ($ids)"), MYSQLI_ASSOC) as $r) { $tasks[(int) $r['sale_id']] = $r; } } catch (Throwable $e) { }
    $dl = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, sale_item_id, party_id, created_by, status, completed_at FROM dl_delegations WHERE sale_id IN ($ids) AND status NOT IN ('Cancelled', 'Reassigned', 'Rejected') ORDER BY id"), MYSQLI_ASSOC) as $d) { $dl[(int) $d['sale_item_id']] = $d; }
    $expected = []; // ukey => row
    foreach ($lines as $l) {
        $item = (int) $l['id']; $pid = (int) $l['product_id'];
        if ($l['sale_status'] === 'Cancelled' || empty($map[$pid])) { continue; }
        $base = ['product_id' => $pid, 'sale_id' => (int) $l['sale_id'], 'sale_item_id' => $item, 'recorded_by' => $l['recorded_by'] ? (int) $l['recorded_by'] : null];
        $d = $dl[$item] ?? null;
        if ($d && in_array($d['status'], DLD_DONE, true) && $d['party_id']) {
            foreach ($map[$pid] as $sk) { $expected["tasker:{$d['party_id']}:$sk:$item"] = $base + ['person_type' => 'tasker', 'person_id' => (int) $d['party_id'], 'skill_id' => $sk, 'role' => 'tasker', 'delegation_id' => (int) $d['id'], 'task_id' => null, 'delegated_by' => (int) $d['created_by'], 'completed_on' => substr((string) ($d['completed_at'] ?: $l['sale_date']), 0, 10)]; }
        } elseif (!$d && isset($who[$item]) && $who[$item]['delivered_by']) {
            $u = (int) $who[$item]['delivered_by'];
            foreach ($map[$pid] as $sk) { $expected["employee:$u:$sk:$item"] = $base + ['person_type' => 'employee', 'person_id' => $u, 'skill_id' => $sk, 'role' => 'delivered', 'delegation_id' => null, 'task_id' => null, 'delegated_by' => null, 'completed_on' => (string) $who[$item]['delivered_on']]; }
        } elseif (!$d && isset($tasks[(int) $l['sale_id']]) && $tasks[(int) $l['sale_id']]['assigned_to']) {
            $t = $tasks[(int) $l['sale_id']]; $u = (int) $t['assigned_to'];
            foreach ($map[$pid] as $sk) { $expected["employee:$u:$sk:$item"] = $base + ['person_type' => 'employee', 'person_id' => $u, 'skill_id' => $sk, 'role' => 'task', 'delegation_id' => null, 'task_id' => (int) $t['id'], 'delegated_by' => null, 'completed_on' => substr((string) ($t['d'] ?: $l['sale_date']), 0, 10)]; }
        }
    }
    $existing = []; $itemIds = implode(',', array_map(function ($l) { return (int) $l['id']; }, $lines));
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, ukey, status FROM sb_skill_use WHERE sale_item_id IN ($itemIds)"), MYSQLI_ASSOC) as $r) { $existing[$r['ukey']] = $r; }
    $now = date('Y-m-d H:i:s'); $created = 0; $voided = 0;
    foreach ($expected as $k => $r) {
        if (isset($existing[$k])) {
            if ($existing[$k]['status'] !== 'Active') { mysqli_query($conn, "UPDATE sb_skill_use SET status = 'Active', void_reason = NULL, voided_at = NULL WHERE id = " . (int) $existing[$k]['id']); $created++; }
            continue;
        }
        $vs = sku_status($conn, $r['person_type'], $r['person_id'], $r['skill_id']);
        $s = mysqli_prepare($conn, 'INSERT INTO sb_skill_use (ukey, person_type, person_id, skill_id, product_id, sale_id, sale_item_id, delegation_id, task_id, role, recorded_by, delegated_by, completed_on, verification_status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'ssiiiiiiisiisss', $k, $r['person_type'], $r['person_id'], $r['skill_id'], $r['product_id'], $r['sale_id'], $r['sale_item_id'], $r['delegation_id'], $r['task_id'], $r['role'], $r['recorded_by'], $r['delegated_by'], $r['completed_on'], $vs, $now);
        try { mysqli_stmt_execute($s); $created++; } catch (Throwable $e) { error_log('sku insert: ' . $e->getMessage()); }
    }
    foreach ($existing as $k => $r) {
        if ($r['status'] === 'Active' && !isset($expected[$k])) {
            $why = 'The service is no longer recorded as completed by this person (delivery removed, delegation reopened / cancelled, sale cancelled or skill unmapped).';
            $s = mysqli_prepare($conn, "UPDATE sb_skill_use SET status = 'Voided', void_reason = ?, voided_at = ? WHERE id = ?"); $rid = (int) $r['id'];
            mysqli_stmt_bind_param($s, 'ssi', $why, $now, $rid); mysqli_stmt_execute($s); $voided++;
        }
    }
    return ['created' => $created, 'voided' => $voided];
}

/** Throttled sync of recent sales (dashboard). */
function sku_sweep(mysqli $conn): void
{
    $flag = sys_get_temp_dir() . '/rm_sku_sweep_' . md5(__DIR__);
    if (is_file($flag) && filemtime($flag) > time() - 900) { return; }
    @touch($flag);
    try { sku_sync($conn, null, 60); } catch (Throwable $e) { error_log('sku_sweep: ' . $e->getMessage()); }
}

/** Records of a person (for the SkillBank profile). */
function sku_for_person(mysqli $conn, string $ptype, int $pid, int $limit = 50): array
{
    sku_ensure($conn);
    return mysqli_fetch_all(mysqli_query($conn, "SELECT x.*, s.name skill, p.product_name FROM sb_skill_use x JOIN sb_skills s ON s.id = x.skill_id LEFT JOIN products p ON p.id = x.product_id
        WHERE x.person_type = '" . mysqli_real_escape_string($conn, $ptype) . "' AND x.person_id = $pid AND x.status = 'Active' ORDER BY x.completed_on DESC, x.id DESC LIMIT " . (int) $limit), MYSQLI_ASSOC);
}

/** "Delivered by" for any service line, also those not offered for delegation (needed to know who used the skill). */
function sku_record_delivery(mysqli $conn, int $itemId, int $by, string $on, string $note, int $actor): array
{
    $l = mysqli_fetch_assoc(mysqli_query($conn, "SELECT si.id, si.sale_id, s.status, s.sale_date, p.item_type FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN products p ON p.id = si.product_id WHERE si.id = $itemId"));
    if (!$l || $l['status'] === 'Cancelled' || $l['item_type'] !== 'Service') { return [false, 'Service line not found (or the sale was cancelled).']; }
    if (isset(dld_states($conn, [(int) $l['sale_id']])[$itemId])) { return dld_record($conn, $itemId, $by, $on, $note, $actor); } // delegatable: the usual rules
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || $on > date('Y-m-d') || $on < substr((string) $l['sale_date'], 0, 10)) { return [false, 'The delivery date must be between the sale date and today.']; }
    if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM users WHERE id = $by AND is_active = 1"))) { return [false, 'Choose who delivered the service.']; }
    dld_ensure($conn);
    $sid = (int) $l['sale_id']; $now = date('Y-m-d H:i:s'); $note = mb_substr(trim($note), 0, 500);
    $s = mysqli_prepare($conn, 'REPLACE INTO dl_internal_delivery (sale_item_id, sale_id, delivered_by, delivered_on, note, recorded_by, recorded_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iiissis', $itemId, $sid, $by, $on, $note, $actor, $now); mysqli_stmt_execute($s);
    try { require_once __DIR__ . '/access_control.php'; access_log($conn, $actor, null, null, 'Sales', 'Service line #' . $itemId . ' of sale RM' . str_pad((string) $sid, 6, '0', STR_PAD_LEFT) . ' delivered by user #' . $by . ' on ' . $on); } catch (Throwable $e) { }
    return [true, 'Delivery recorded.'];
}