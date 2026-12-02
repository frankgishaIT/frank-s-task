<?php
/**
 * NEW FILE: includes/task_links.php — SMART TASKS.
 * A task can be linked to the record it comes from (a customer, an RM Offerings product or service, an RM Taskers
 * delegation, a Customer Portal request or a sale) instead of retyping its details, and can carry a measurable target
 * (units sold, sales value, customers served, or a count reported by the employee). Progress is measured from Sales
 * where possible. TASK COMPLETION (status, review score) and TARGET ACHIEVEMENT (actual / target) stay two separate
 * things; the KPI source "Task targets achieved" (Performance & KPIs) reads the achievement.
 * Stored beside the task (task_links), so the existing task workflow is unchanged.
 */

const TL_SOURCES = ['customer' => 'Customer', 'product' => 'RM Offerings (product / service)', 'delegation' => 'RM Taskers delegation', 'request' => 'Customer Portal request', 'sale' => 'Sale / invoice'];
const TL_KINDS = ['follow_up' => 'Follow up', 'promote' => 'Promote', 'sell' => 'Sell', 'deliver' => 'Deliver', 'target' => 'Reach a target', 'other' => 'Other'];
const TL_METRICS = ['' => 'No measurable target', 'units' => 'Units sold of this product / service', 'amount' => 'Sales value of this product / service (RWF)',
    'customers' => 'Customers who bought this product / service', 'manual' => 'Number reported by the employee (e.g. calls, visits)'];

function tl_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS task_links (task_id INT(11) NOT NULL, source_type VARCHAR(12) NULL, source_id INT(11) NULL, customer_id INT(11) NULL, product_id INT(11) NULL,
        kind VARCHAR(12) NOT NULL DEFAULT \'other\', metric VARCHAR(12) NULL, target DECIMAL(16,2) NULL, unit_label VARCHAR(40) NULL, period_start DATE NULL, achieved_manual DECIMAL(16,2) NULL,
        kpi_id INT(11) NULL, created_by INT(11) NULL, batch VARCHAR(20) NULL, created_at DATETIME NULL,
        PRIMARY KEY (task_id), KEY c (customer_id), KEY p (product_id), KEY s (source_type, source_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}
function tl_rows(mysqli $conn, string $sql): array { try { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { error_log('task_links: ' . $e->getMessage()); return []; } }
function tl_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }

function tl_get(mysqli $conn, int $taskId): ?array { tl_ensure($conn); return tl_rows($conn, "SELECT * FROM task_links WHERE task_id = $taskId")[0] ?? null; }

/**
 * The source record: [label, url, customer_id, product_id, prefill title, prefill description] or null.
 * Used to prefill a new task and to show where a task comes from.
 */
function tl_source(mysqli $conn, string $type, int $id): ?array
{
    if ($id <= 0) { return null; }
    switch ($type) {
        case 'customer':
            $c = tl_rows($conn, "SELECT id, name, phone FROM customers WHERE id = $id")[0] ?? null; if (!$c) { return null; }
            $req = tl_rows($conn, "SELECT subject FROM portal_requests WHERE customer_id = $id AND status NOT IN ('Resolved', 'Closed', 'Completed') ORDER BY id DESC LIMIT 1")[0]['subject'] ?? '';
            return [$c['name'] . ' (' . $c['phone'] . ')', '../customers/index.php?search=' . urlencode((string) $c['phone']), $id, null, 'Follow up with ' . $c['name'],
                'Contact ' . $c['name'] . ' (' . $c['phone'] . ')' . ($req !== '' ? ' about their request: ' . $req : '') . ' and record the outcome.'];
        case 'product':
            $p = tl_rows($conn, "SELECT id, product_name, item_type FROM products WHERE id = $id")[0] ?? null; if (!$p) { return null; }
            return [$p['product_name'] . ' (' . $p['item_type'] . ')', '../products/view.php?id=' . $id, null, $id, 'Sell ' . $p['product_name'], 'Promote and sell ' . $p['product_name'] . ' and reach the target below.'];
        case 'delegation':
            $d = tl_rows($conn, "SELECT d.id, d.status, d.customer_id, d.product_id, p.product_name, c.name customer, COALESCE(t.business_name, t.name) tasker FROM dl_delegations d LEFT JOIN products p ON p.id = d.product_id
                LEFT JOIN customers c ON c.id = d.customer_id LEFT JOIN business_parties t ON t.id = d.party_id WHERE d.id = $id")[0] ?? null;
            if (!$d) { return null; }
            return ['Delegation DL' . str_pad((string) $id, 6, '0', STR_PAD_LEFT) . ' · ' . $d['product_name'] . ' · ' . $d['status'], '../delegations/view.php?id=' . $id, $d['customer_id'] ? (int) $d['customer_id'] : null, (int) $d['product_id'],
                'Follow up delegation DL' . str_pad((string) $id, 6, '0', STR_PAD_LEFT), 'Check delivery of ' . $d['product_name'] . ($d['customer'] ? ' for ' . $d['customer'] : '') . ($d['tasker'] ? ' by RM Tasker ' . $d['tasker'] : '') . ', confirm the customer is satisfied and update the delegation.'];
        case 'request':
            $r = tl_rows($conn, "SELECT r.id, r.subject, r.type, r.status, r.customer_id, c.name, c.phone FROM portal_requests r LEFT JOIN customers c ON c.id = r.customer_id WHERE r.id = $id")[0] ?? null;
            if (!$r) { return null; }
            return ['Portal request #' . $id . ' · ' . $r['subject'] . ' · ' . $r['status'], '../portal/request.php?id=' . $id, (int) $r['customer_id'], null, 'Handle request: ' . $r['subject'],
                'Customer ' . $r['name'] . ' (' . $r['phone'] . ') asked: ' . $r['subject'] . ' (' . $r['type'] . '). Deliver or follow up, then answer the request in the portal.'];
        case 'sale':
            $s = tl_rows($conn, "SELECT s.id, s.customer_id, s.total_amount, s.amount_paid, c.name FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE s.id = $id")[0] ?? null;
            if (!$s) { return null; }
            $bal = (float) $s['total_amount'] - (float) $s['amount_paid'];
            return ['Sale RM' . str_pad((string) $id, 6, '0', STR_PAD_LEFT) . ' · ' . ($s['name'] ?: 'walk-in'), '../sales/invoice.php?id=' . $id, $s['customer_id'] ? (int) $s['customer_id'] : null, null,
                ($bal > 0.01 ? 'Collect balance of RM' : 'Deliver sale RM') . str_pad((string) $id, 6, '0', STR_PAD_LEFT), $bal > 0.01 ? 'Follow up ' . ($s['name'] ?: 'the customer') . ' for the balance of RWF ' . number_format($bal, 0) . '.' : 'Deliver what was sold to ' . ($s['name'] ?: 'the customer') . ' and confirm delivery.'];
    }
    return null;
}

/** Save (or replace) a task's link. $in: source_type, source_id, kind, metric, target, unit_label, kpi_id, customer_id, product_id. */
function tl_save(mysqli $conn, int $taskId, array $in, ?int $actor, ?string $batch = null): void
{
    tl_ensure($conn);
    $type = isset(TL_SOURCES[$in['source_type'] ?? '']) ? $in['source_type'] : null; $sid = (int) ($in['source_id'] ?? 0) ?: null;
    $src = $type && $sid ? tl_source($conn, $type, $sid) : null;
    $cid = (int) ($in['customer_id'] ?? 0) ?: ($src[2] ?? null); $pid = (int) ($in['product_id'] ?? 0) ?: ($src[3] ?? null);
    $kind = isset(TL_KINDS[$in['kind'] ?? '']) ? $in['kind'] : 'other';
    $metric = isset(TL_METRICS[$in['metric'] ?? '']) && ($in['metric'] ?? '') !== '' ? $in['metric'] : null;
    if ($metric && $metric !== 'manual' && !$pid) { $metric = null; } // sales-based targets need the product / service
    $target = $metric && (float) ($in['target'] ?? 0) > 0 ? round((float) $in['target'], 2) : null; if (!$target) { $metric = null; }
    $unit = mb_substr(trim((string) ($in['unit_label'] ?? '')), 0, 40) ?: null; $kpi = (int) ($in['kpi_id'] ?? 0) ?: null;
    if (!$type && !$cid && !$pid && !$metric && !$kpi) { mysqli_query($conn, "DELETE FROM task_links WHERE task_id = $taskId"); return; }
    $start = date('Y-m-d'); $now = date('Y-m-d H:i:s');
    $old = tl_get($conn, $taskId); if ($old && $old['period_start']) { $start = $old['period_start']; }
    $s = mysqli_prepare($conn, 'REPLACE INTO task_links (task_id, source_type, source_id, customer_id, product_id, kind, metric, target, unit_label, period_start, achieved_manual, kpi_id, created_by, batch, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $man = $old['achieved_manual'] ?? null; $by = $old['created_by'] ?? $actor; $at = $old['created_at'] ?? $now; $batch = $old['batch'] ?? $batch;
    mysqli_stmt_bind_param($s, 'isiiissdssdiiss', $taskId, $type, $sid, $cid, $pid, $kind, $metric, $target, $unit, $start, $man, $kpi, $by, $batch, $at); mysqli_stmt_execute($s);
}

/** Target progress of a linked task: [actual, target, percent] or null when the task has no measurable target. */
function tl_progress(mysqli $conn, array $link, array $task): ?array
{
    if (!$link['metric'] || !$link['target']) { return null; }
    $target = (float) $link['target'];
    if ($link['metric'] === 'manual') { $act = (float) ($link['achieved_manual'] ?? 0); return [$act, $target, round(100 * $act / $target, 1)]; }
    $uid = (int) $task['assigned_to']; $pid = (int) $link['product_id'];
    if (!$uid || !$pid) { return [0.0, $target, 0.0]; }
    $from = $link['period_start'] ?: substr((string) $task['created_at'], 0, 10);
    $to = $task['due_date'] ? min(substr((string) $task['due_date'], 0, 10), date('Y-m-d')) : date('Y-m-d');
    if (in_array($task['status'], ['Completed', 'Approved'], true) && $task['submitted_at']) { $to = min($to, substr((string) $task['submitted_at'], 0, 10)); $to = max($to, $from); }
    $col = ['units' => 'SUM(si.quantity)', 'amount' => 'SUM(si.line_total)', 'customers' => 'COUNT(DISTINCT s.customer_id)'][$link['metric']] ?? null;
    if (!$col) { return null; }
    $act = (float) (tl_rows($conn, "SELECT $col v FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.product_id = $pid AND s.recorded_by = $uid AND s.status <> 'Cancelled'
        AND s.sale_date BETWEEN '$from' AND '$to'" . ($link['metric'] === 'customers' ? ' AND s.customer_id IS NOT NULL AND s.customer_id > 0' : ''))[0]['v'] ?? 0);
    return [$act, $target, round(100 * $act / $target, 1)];
}

function tl_metric_unit(array $link): string
{
    return $link['unit_label'] ?: ['units' => 'units', 'amount' => 'RWF', 'customers' => 'customers', 'manual' => ''][$link['metric']] ?? '';
}

/** Small HTML summary (source + progress) for lists and the task page. */
function tl_badge(mysqli $conn, ?array $link, array $task, bool $long = false): string
{
    if (!$link) { return ''; }
    $o = [];
    if ($link['source_type'] && ($src = tl_source($conn, $link['source_type'], (int) $link['source_id']))) {
        $o[] = '<a href="' . tl_e($src[1]) . '">' . tl_e(TL_KINDS[$link['kind']] ?? '') . ' · ' . tl_e($long ? $src[0] : mb_strimwidth($src[0], 0, 40, '…')) . '</a>';
    } elseif ($link['product_id'] || $link['customer_id']) {
        $n = $link['product_id'] ? (tl_rows($conn, 'SELECT product_name n FROM products WHERE id = ' . (int) $link['product_id'])[0]['n'] ?? '') : (tl_rows($conn, 'SELECT name n FROM customers WHERE id = ' . (int) $link['customer_id'])[0]['n'] ?? '');
        $o[] = tl_e(TL_KINDS[$link['kind']] ?? '') . ' · ' . tl_e($n);
    }
    if ($p = tl_progress($conn, $link, $task)) {
        $pct = min(100, $p[2]); $col = $p[2] >= 100 ? '#0A6B43' : ($p[2] >= 50 ? '#9A5B00' : '#B42318');
        $u = tl_metric_unit($link);
        $o[] = '<span title="Target achievement (separate from task completion)">Target: ' . number_format($p[0], $link['metric'] === 'amount' ? 0 : 0) . ' / ' . number_format($p[1], 0) . ($u !== '' ? ' ' . tl_e($u) : '') . ' <b style="color:' . $col . '">' . $p[2] . '%</b></span>'
            . ($long ? '<div style="height:6px;background:#EEF0F5;border-radius:4px;margin-top:3px;max-width:320px"><div style="height:6px;width:' . $pct . '%;background:' . $col . ';border-radius:4px"></div></div>' : '');
    }
    return $o ? '<div class="small text-muted">' . implode(' · ', $o) . '</div>' : '';
}

/** The form block for create / edit: links, purpose, target, KPI. $v: current values. */
function tl_form_block(mysqli $conn, array $v): string
{
    $sel = function ($name, $opts, $cur) { $h = '<select name="' . $name . '" class="form-select rm-input">'; foreach ($opts as $k => $l) { $h .= '<option value="' . tl_e($k) . '"' . ((string) $cur === (string) $k ? ' selected' : '') . '>' . tl_e($l) . '</option>'; } return $h . '</select>'; };
    $customers = ['' => '— none —']; foreach (tl_rows($conn, 'SELECT id, name, phone FROM customers WHERE is_active = 1 ORDER BY name LIMIT 5000') as $c) { $customers[$c['id']] = $c['name'] . ' · ' . $c['phone']; }
    $products = ['' => '— none —']; foreach (tl_rows($conn, 'SELECT id, product_name, item_type FROM products WHERE is_active = 1 ORDER BY product_name') as $p) { $products[$p['id']] = $p['product_name'] . ' (' . $p['item_type'] . ')'; }
    $kpis = ['' => '— none —']; foreach (tl_rows($conn, "SELECT k.id, k.name, u.names FROM kpis k LEFT JOIN users u ON u.id = k.user_id WHERE k.status = 'Active' ORDER BY k.name") as $k) { $kpis[$k['id']] = $k['name'] . ($k['names'] ? ' · ' . $k['names'] : ''); }
    $src = !empty($v['source_type']) ? tl_source($conn, (string) $v['source_type'], (int) ($v['source_id'] ?? 0)) : null;
    $h = '<div class="col-12"><div class="border rounded p-3" style="background:#F7F9FC"><div class="fw-semibold mb-1">Smart task: link and target <span class="text-muted fw-normal small">(optional)</span></div>';
    if ($src) { $h .= '<div class="small mb-2">From: <a href="' . tl_e($src[1]) . '" target="_blank">' . tl_e(TL_SOURCES[$v['source_type']] . ' — ' . $src[0]) . '</a><input type="hidden" name="tl[source_type]" value="' . tl_e($v['source_type']) . '"><input type="hidden" name="tl[source_id]" value="' . (int) $v['source_id'] . '"></div>'; }
    $h .= '<div class="row g-2"><div class="col-md-3"><label class="form-label small mb-0">Purpose</label>' . $sel('tl[kind]', TL_KINDS, $v['kind'] ?? 'other') . '</div>'
        . '<div class="col-md-4"><label class="form-label small mb-0">Customer</label>' . $sel('tl[customer_id]', $customers, $v['customer_id'] ?? '') . '</div>'
        . '<div class="col-md-5"><label class="form-label small mb-0">Product / service (RM Offerings)</label>' . $sel('tl[product_id]', $products, $v['product_id'] ?? '') . '</div>'
        . '<div class="col-md-5"><label class="form-label small mb-0">Measurable target</label>' . $sel('tl[metric]', TL_METRICS, $v['metric'] ?? '') . '</div>'
        . '<div class="col-md-2"><label class="form-label small mb-0">Target</label><input type="number" step="0.01" min="0" name="tl[target]" value="' . tl_e($v['target'] ?? '') . '" class="form-control rm-input"></div>'
        . '<div class="col-md-2"><label class="form-label small mb-0">Unit (reported)</label><input name="tl[unit_label]" value="' . tl_e($v['unit_label'] ?? '') . '" maxlength="40" class="form-control rm-input" placeholder="e.g. visits"></div>'
        . '<div class="col-md-3"><label class="form-label small mb-0">Contributes to KPI</label>' . $sel('tl[kpi_id]', $kpis, $v['kpi_id'] ?? '') . '</div></div>'
        . '<div class="small text-muted mt-1">Sales-based targets are measured from the assignee\'s sales of the product / service between the task\'s creation and its due date. Completing the task and reaching the target are shown separately.</div></div></div>';
    return $h;
}

/** Validate the posted link: [error or '', values]. */
function tl_validate(array $in): array
{
    $v = ['source_type' => $in['source_type'] ?? '', 'source_id' => (int) ($in['source_id'] ?? 0), 'kind' => $in['kind'] ?? 'other', 'customer_id' => (int) ($in['customer_id'] ?? 0), 'product_id' => (int) ($in['product_id'] ?? 0),
          'metric' => $in['metric'] ?? '', 'target' => $in['target'] ?? '', 'unit_label' => $in['unit_label'] ?? '', 'kpi_id' => (int) ($in['kpi_id'] ?? 0)];
    if ($v['metric'] !== '' && (float) $v['target'] <= 0) { return ['Give the target value (more than 0).', $v]; }
    if (in_array($v['metric'], ['units', 'amount', 'customers'], true) && !$v['product_id']) { return ['Choose the product / service whose sales measure the target.', $v]; }
    return ['', $v];
}

/** KPI source "Task targets achieved, %": average achievement (capped at 120%) of target tasks due in the period. */
function tl_kpi_actual(mysqli $conn, ?array $users, string $start, string $end): ?float
{
    tl_ensure($conn);
    $w = $users === null ? '' : ' AND t.assigned_to IN (' . (implode(',', array_map('intval', $users)) ?: '0') . ')';
    $rows = tl_rows($conn, "SELECT t.*, l.* FROM task_links l JOIN tasks t ON t.id = l.task_id WHERE l.metric IS NOT NULL AND t.due_date BETWEEN '$start' AND '$end'$w");
    if (!$rows) { return null; }
    $p = []; foreach ($rows as $r) { $x = tl_progress($conn, $r, $r); if ($x) { $p[] = min(120, $x[2]); } }
    return $p ? round(array_sum($p) / count($p), 1) : null;
}

/** Customers each employee is responsible for following up (open follow-up tasks) and has followed up (completed), in a period. */
function tl_followup_load(mysqli $conn, string $from, string $to): array
{
    tl_ensure($conn);
    $o = [];
    foreach (tl_rows($conn, "SELECT t.assigned_to uid, u.names, COUNT(DISTINCT CASE WHEN t.status IN ('Pending', 'Accepted', 'In Progress', 'Rejected') THEN l.customer_id END) open_c,
        COUNT(DISTINCT CASE WHEN t.status IN ('Completed', 'Approved') THEN l.customer_id END) done_c, SUM(CASE WHEN t.status IN ('Pending', 'Accepted', 'In Progress') AND t.due_date < '" . date('Y-m-d') . "' THEN 1 ELSE 0 END) late
        FROM task_links l JOIN tasks t ON t.id = l.task_id JOIN users u ON u.id = t.assigned_to WHERE l.customer_id IS NOT NULL AND l.kind = 'follow_up' AND SUBSTR(COALESCE(l.created_at, t.created_at), 1, 10) BETWEEN '$from' AND '$to'
        GROUP BY t.assigned_to, u.names ORDER BY open_c DESC") as $r) { $o[(int) $r['uid']] = $r; }
    return $o;
}