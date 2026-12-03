<?php
/**
 * NEW FILE: includes/dl_delivery.php — SERVICE DELIVERY STATUS OF A SALE LINE (Sales ↔ Delegations).
 * A delegatable service sold can be delivered by RISE MOTIVE staff OR by an RM Tasker. Once it is delivered either way, it
 * is no longer offered for delegation (no Delegate button), while the whole delegation history stays readable.
 * Internal delivery comes from: a "Delivered internally" record (who, when, note), or an approved Smart task of purpose
 * "Deliver" linked to the sale. A line with an open delegation issue keeps its follow-up workflow (it is not "closed").
 * States: 'open' (may be delegated) · 'internal' · 'delegated' (in progress) · 'tasker_done' · 'issue' (follow-up open).
 */

const DLD_DONE = ['Completed – Awaiting Verification', 'Verified', 'Awaiting Payment', 'Partially Paid', 'Paid', 'Closed – Financially Reconciled'];

function dld_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS dl_internal_delivery (sale_item_id INT(11) NOT NULL, sale_id INT(11) NOT NULL, delivered_by INT(11) NULL, delivered_on DATE NOT NULL,
        note VARCHAR(500) NULL, recorded_by INT(11) NULL, recorded_at DATETIME NOT NULL, PRIMARY KEY (sale_item_id), KEY s (sale_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

/** Sale line ids (of these sales) delivered internally: item id => [how, by name, date, note]. */
function dld_internal(mysqli $conn, array $saleIds): array
{
    dld_ensure($conn);
    $ids = implode(',', array_map('intval', $saleIds)) ?: '0'; $out = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT d.*, u.names FROM dl_internal_delivery d LEFT JOIN users u ON u.id = d.delivered_by WHERE d.sale_id IN ($ids)"), MYSQLI_ASSOC) as $r) {
        $out[(int) $r['sale_item_id']] = ['recorded', (string) $r['names'], $r['delivered_on'], (string) $r['note']];
    }
    try { // an approved "Deliver" task linked to the sale delivers its services
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT l.source_id sale_id, t.id, t.reviewed_at, t.submitted_at, u.names FROM task_links l JOIN tasks t ON t.id = l.task_id LEFT JOIN users u ON u.id = t.assigned_to
            WHERE l.source_type = 'sale' AND l.kind = 'deliver' AND l.source_id IN ($ids) AND t.status = 'Approved'"), MYSQLI_ASSOC) as $r) {
            foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id FROM sale_items WHERE sale_id = ' . (int) $r['sale_id']), MYSQLI_ASSOC) as $i) {
                $out[(int) $i['id']] = $out[(int) $i['id']] ?? ['task', (string) $r['names'], substr((string) ($r['submitted_at'] ?: $r['reviewed_at']), 0, 10), 'Task #' . (int) $r['id'] . ' approved'];
            }
        }
    } catch (Throwable $e) { }
    return $out;
}

/** State of each delegatable line of these sales: item id => ['state', 'label', delegation row or null, internal info or null]. */
function dld_states(mysqli $conn, array $saleIds): array
{
    $ids = implode(',', array_map('intval', $saleIds)) ?: '0';
    $int = dld_internal($conn, $saleIds);
    $dl = []; $hasDisp = false; try { $hasDisp = (bool) mysqli_query($conn, 'SELECT 1 FROM dl_disputes LIMIT 1'); } catch (Throwable $e) { }
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT d.*, (SELECT COUNT(*) FROM dl_issues i WHERE i.delegation_id = d.id AND i.status NOT IN ('Resolved', 'Closed'))"
        . ($hasDisp ? " + (SELECT COUNT(*) FROM dl_disputes x WHERE x.delegation_id = d.id AND x.status NOT IN ('Resolved', 'Closed', 'Rejected'))" : '') . " open_issues
        FROM dl_delegations d WHERE d.sale_id IN ($ids) AND d.status NOT IN ('Cancelled', 'Reassigned', 'Rejected') ORDER BY d.id"), MYSQLI_ASSOC) as $d) { $dl[(int) $d['sale_item_id']] = $d; }
    $out = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT si.id, si.sale_id, si.product_id, p.product_name FROM sale_items si JOIN products p ON p.id = si.product_id JOIN dl_offering_settings o ON o.product_id = si.product_id
        WHERE si.sale_id IN ($ids) AND (o.fulfilment = 'External Only' OR (o.fulfilment = 'Delegatable' AND o.delegation_allowed = 1))"), MYSQLI_ASSOC) as $l) {
        $id = (int) $l['id']; $d = $dl[$id] ?? null; $i = $int[$id] ?? null;
        if ($d && (int) $d['open_issues'] > 0) { $st = ['issue', 'Delegated · issue open (follow-up)']; }
        elseif ($d && in_array($d['status'], DLD_DONE, true)) { $st = ['tasker_done', 'Delivered by RM Tasker']; }
        elseif ($d) { $st = ['delegated', 'Delegated · ' . $d['status']]; }
        elseif ($i) { $st = ['internal', 'Delivered by RISE MOTIVE']; }
        else { $st = ['open', 'Not delivered yet']; }
        $out[$id] = ['state' => $st[0], 'label' => $st[1], 'delegation' => $d, 'internal' => $i, 'sale_id' => (int) $l['sale_id'], 'product' => $l['product_name']];
    }
    return $out;
}

/** Record that RISE MOTIVE delivered a line itself. Refused when a delegation is active on the line. */
function dld_record(mysqli $conn, int $itemId, int $by, string $on, string $note, int $actor): array
{
    dld_ensure($conn);
    $l = mysqli_fetch_assoc(mysqli_query($conn, "SELECT si.id, si.sale_id, s.status, s.sale_date FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.id = $itemId"));
    if (!$l || $l['status'] === 'Cancelled') { return [false, 'Sale line not found (or the sale was cancelled).']; }
    $d = mysqli_fetch_row(mysqli_query($conn, "SELECT id, status FROM dl_delegations WHERE sale_item_id = $itemId AND status NOT IN ('Cancelled', 'Reassigned', 'Rejected') LIMIT 1"));
    if (!isset(dld_states($conn, [(int) $l['sale_id']])[$itemId])) { return [false, 'This line is not a service that may be delegated, so it has no delivery status to record.']; } // Task 0 review fix
    if ($d) { return [false, 'This service is delegated (DL' . str_pad((string) $d[0], 6, '0', STR_PAD_LEFT) . ', ' . $d[1] . '): complete or cancel the delegation instead.']; }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || $on > date('Y-m-d') || $on < substr((string) $l['sale_date'], 0, 10)) { return [false, 'The delivery date must be between the sale date and today.']; }
    if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM users WHERE id = $by"))) { return [false, 'Choose who delivered the service.']; }
    $sid = (int) $l['sale_id']; $now = date('Y-m-d H:i:s'); $note = mb_substr(trim($note), 0, 500);
    $s = mysqli_prepare($conn, 'REPLACE INTO dl_internal_delivery (sale_item_id, sale_id, delivered_by, delivered_on, note, recorded_by, recorded_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iiissis', $itemId, $sid, $by, $on, $note, $actor, $now); mysqli_stmt_execute($s);
    try { require_once __DIR__ . '/access_control.php'; access_log($conn, $actor, null, null, 'Sales', 'Service line #' . $itemId . ' of sale RM' . str_pad((string) $sid, 6, '0', STR_PAD_LEFT) . ' recorded as delivered internally on ' . $on . ($note !== '' ? ' — ' . $note : '')); } catch (Throwable $e) { }
    return [true, 'Recorded as delivered by RISE MOTIVE: it is no longer offered for delegation.'];
}

/** Undo a mistaken internal-delivery record (reason required; logged). */
function dld_undo(mysqli $conn, int $itemId, string $reason, int $actor): array
{
    dld_ensure($conn);
    if (mb_strlen(trim($reason)) < 5) { return [false, 'Give the reason.']; }
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM dl_internal_delivery WHERE sale_item_id = $itemId"));
    if (!$r) { return [false, 'Nothing to undo.']; }
    mysqli_query($conn, "DELETE FROM dl_internal_delivery WHERE sale_item_id = $itemId");
    try { require_once __DIR__ . '/access_control.php'; access_log($conn, $actor, null, null, 'Sales', 'Internal delivery of service line #' . $itemId . ' (recorded ' . $r['delivered_on'] . ') removed: ' . mb_substr(trim($reason), 0, 300)); } catch (Throwable $e) { }
    return [true, 'Removed. The service can be delegated again.'];
}