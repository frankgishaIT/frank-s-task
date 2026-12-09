<?php
/**
 * NEW FILE: includes/asset_productivity.php — ASSET PRODUCTIVITY, SERVICE CONTRIBUTION & ANALYTICS (Task 10, spec 19).
 *
 * A. Multiple-service use: an asset supports one or more SERVICES (products of type Service) — asset_services — with its
 *    intended use per service; its intended uses, whether it is PRODUCTIVE equipment (printer, machine…), its usage unit
 *    (pages, hours, jobs) and daily capacity are on the asset. Future assets: INVESTMENT PLANS (asset_plans) with the
 *    services they will support and the expected revenue; when bought, the plan is linked to the asset and its services
 *    are copied to it.
 * B. Contribution, without double counting. For each service and each DAY, the revenue of its valid sales lines (Paid,
 *    Partially Paid, Credit) is shared:
 *      pool    = revenue × "equipment share" of the service (asset_service_rules.asset_share, default 100 %: the rest is
 *                labour / materials and stays unattributed),
 *      per asset = pool × the asset's weight ÷ the weights of the assets of that service IN SERVICE THAT DAY (acquired,
 *                not yet disposed). Method "usage": the period pool is shared by each asset's recorded usage for that
 *                service instead (falls back to the weights when no usage is recorded).
 *    So the revenue attributed to assets never exceeds the service's revenue, and an asset earns nothing before it was
 *    acquired or after it was disposed.
 *    Usage (asset_usage, kind 'usage') gives utilization = usage ÷ (capacity per day × days in service).
 *    Running costs (asset_usage, kind 'cost': ink, repairs, fuel…) and depreciation of the period (asset_valuation_history)
 *    give the NET CONTRIBUTION; return on investment = net ÷ acquisition value (period, per year, since acquisition).
 * C. Reports: modules/asset_management/productivity_report.php (comparison, services, allocation, investment plans, PDF /
 *    Excel / JPG).
 */
require_once __DIR__ . '/financial_report_queries.php';

const AP_METHODS = ['fixed' => 'Shares (weights) per asset', 'usage' => 'Recorded usage of each asset'];
const AP_UNITS = ['pages', 'prints', 'copies', 'hours', 'jobs', 'km', 'sessions', 'units'];
const AP_PLAN_STATUS = ['Planned', 'Approved', 'Purchased', 'Dropped'];

function ap_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function ap_rows(mysqli $conn, string $sql): array { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; }

function ap_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('ap_ensure: ' . $e->getMessage()); } };
    $q("CREATE TABLE IF NOT EXISTS asset_services (asset_id INT(11) NOT NULL, product_id INT(11) NOT NULL, weight DECIMAL(6,2) NOT NULL DEFAULT 100,
        intended_use VARCHAR(300) NULL, created_by INT(11) NULL, created_at DATETIME NULL, PRIMARY KEY (asset_id, product_id), KEY p (product_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS asset_service_rules (product_id INT(11) NOT NULL, method VARCHAR(8) NOT NULL DEFAULT 'fixed', asset_share DECIMAL(5,2) NOT NULL DEFAULT 100,
        updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (product_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS asset_usage (id INT(11) NOT NULL AUTO_INCREMENT, asset_id INT(11) NOT NULL, kind VARCHAR(6) NOT NULL DEFAULT 'usage', product_id INT(11) NULL,
        entry_date DATE NOT NULL, quantity DECIMAL(14,2) NULL, amount DECIMAL(14,2) NULL, note VARCHAR(255) NULL, recorded_by INT(11) NULL, created_at DATETIME NULL,
        PRIMARY KEY (id), KEY a (asset_id, entry_date)) $T");
    $q("CREATE TABLE IF NOT EXISTS asset_plans (id INT(11) NOT NULL AUTO_INCREMENT, name VARCHAR(150) NOT NULL, asset_type VARCHAR(100) NULL, est_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
        planned_date DATE NULL, expected_monthly_revenue DECIMAL(14,2) NOT NULL DEFAULT 0, expected_monthly_usage DECIMAL(14,2) NULL, usage_unit VARCHAR(30) NULL,
        intended_uses TEXT NULL, status VARCHAR(10) NOT NULL DEFAULT 'Planned', asset_id INT(11) NULL, created_by INT(11) NULL, created_at DATETIME NULL, updated_at DATETIME NULL,
        PRIMARY KEY (id)) $T");
    $q("CREATE TABLE IF NOT EXISTS asset_plan_services (plan_id INT(11) NOT NULL, product_id INT(11) NOT NULL, PRIMARY KEY (plan_id, product_id)) $T");
    foreach (['intended_uses' => 'TEXT NULL', 'is_productive' => 'TINYINT(1) NOT NULL DEFAULT 0', 'usage_unit' => 'VARCHAR(30) NULL', 'capacity_per_day' => 'DECIMAL(12,2) NULL'] as $c => $d) {
        try { $has = (bool) @mysqli_query($conn, "SELECT `$c` FROM assets LIMIT 0"); } catch (Throwable $e) { $has = false; }
        if (!$has) { $q("ALTER TABLE assets ADD COLUMN `$c` $d"); }
    }
}

/** Services that assets can support (products of type Service). */
function ap_services(mysqli $conn): array
{
    $out = []; foreach (ap_rows($conn, "SELECT id, product_name FROM products WHERE item_type = 'Service' ORDER BY product_name") as $r) { $out[(int) $r['id']] = $r['product_name']; }
    return $out;
}

/** Assets tracked (not deleted), with disposal date. */
function ap_assets(mysqli $conn, ?int $id = null): array
{
    $out = [];
    foreach (ap_rows($conn, "SELECT a.*, (SELECT MIN(d.disposal_date) FROM asset_disposals d WHERE d.asset_id = a.id) disposed_on FROM assets a
        WHERE a.status <> 'Deleted'" . ($id ? ' AND a.id = ' . $id : '') . ' ORDER BY a.is_productive DESC, a.asset_name') as $a) { $out[(int) $a['id']] = $a; }
    return $out;
}

function ap_links(mysqli $conn, ?int $assetId = null): array
{
    return ap_rows($conn, 'SELECT s.*, p.product_name FROM asset_services s JOIN products p ON p.id = s.product_id' . ($assetId ? ' WHERE s.asset_id = ' . $assetId : '') . ' ORDER BY p.product_name');
}

function ap_rules(mysqli $conn): array
{
    $out = []; foreach (ap_rows($conn, 'SELECT * FROM asset_service_rules') as $r) { $out[(int) $r['product_id']] = ['method' => $r['method'] === 'usage' ? 'usage' : 'fixed', 'share' => (float) $r['asset_share']]; }
    return $out;
}

/** Link / update an asset ↔ service. */
function ap_link(mysqli $conn, int $assetId, int $productId, float $weight, string $use, int $uid): void
{
    if (!isset(ap_services($conn)[$productId])) { throw new RuntimeException('Choose a service.'); }
    if ($weight <= 0 || $weight > 1000) { throw new RuntimeException('The share must be between 1 and 1000.'); }
    $use = mb_substr(trim($use), 0, 300); $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "DELETE FROM asset_services WHERE asset_id = $assetId AND product_id = $productId");
    $s = mysqli_prepare($conn, 'INSERT INTO asset_services (asset_id, product_id, weight, intended_use, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iidsis', $assetId, $productId, $weight, $use, $uid, $now); mysqli_stmt_execute($s);
}

function ap_set_rule(mysqli $conn, int $productId, string $method, float $share, int $uid): void
{
    if ($share < 0 || $share > 100) { throw new RuntimeException('The equipment share is a percentage (0 to 100).'); }
    $m = $method === 'usage' ? 'usage' : 'fixed'; $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "DELETE FROM asset_service_rules WHERE product_id = $productId");
    $s = mysqli_prepare($conn, 'INSERT INTO asset_service_rules (product_id, method, asset_share, updated_by, updated_at) VALUES (?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'isdis', $productId, $m, $share, $uid, $now); mysqli_stmt_execute($s);
}

function ap_log(mysqli $conn, int $assetId, string $kind, ?int $productId, string $date, ?float $qty, ?float $amount, string $note, int $uid): void
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d')) { throw new RuntimeException('Give a date (not in the future).'); }
    if ($kind === 'usage' && !($qty > 0)) { throw new RuntimeException('Give the quantity used (e.g. pages printed).'); }
    if ($kind === 'cost' && !($amount > 0)) { throw new RuntimeException('Give the cost amount.'); }
    $kind = $kind === 'cost' ? 'cost' : 'usage'; $note = mb_substr(trim($note), 0, 255); $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'INSERT INTO asset_usage (asset_id, kind, product_id, entry_date, quantity, amount, note, recorded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'isisddsis', $assetId, $kind, $productId, $date, $qty, $amount, $note, $uid, $now); mysqli_stmt_execute($s);
}

/** Days of [$from, $to] during which the asset was in service. */
function ap_days_in_service(array $a, string $from, string $to): int
{
    $s = max($from, (string) $a['acquisition_date']);
    $e = $a['disposed_on'] ? min($to, date('Y-m-d', strtotime($a['disposed_on'] . ' -1 day'))) : $to;
    return $e < $s ? 0 : (int) round((strtotime($e) - strtotime($s)) / 86400) + 1;
}

/**
 * The contribution of every asset (or of $only) over [$from, $to]. Returns ['assets' => [...], 'services' => [...], 'totals' => [...]].
 */
function ap_compute(mysqli $conn, string $from, string $to, ?array $only = null): array
{
    ap_ensure($conn);
    $assets = ap_assets($conn); $rules = ap_rules($conn); $svcNames = ap_services($conn);
    $bySvc = [];
    $linkNames = [];
    foreach (ap_links($conn) as $l) { if (isset($assets[(int) $l['asset_id']])) { $bySvc[(int) $l['product_id']][(int) $l['asset_id']] = (float) $l['weight']; $linkNames[(int) $l['asset_id']][] = $l['product_name']; } }
    $F = mysqli_real_escape_string($conn, $from); $T = mysqli_real_escape_string($conn, $to);
    // usage and costs of the period
    $use = []; $useSvc = []; $cost = [];
    foreach (ap_rows($conn, "SELECT asset_id, kind, product_id, SUM(quantity) q, SUM(amount) a FROM asset_usage WHERE entry_date BETWEEN '$F' AND '$T' GROUP BY asset_id, kind, product_id") as $u) {
        $aid = (int) $u['asset_id'];
        if ($u['kind'] === 'cost') { $cost[$aid] = ($cost[$aid] ?? 0) + (float) $u['a']; continue; }
        $use[$aid] = ($use[$aid] ?? 0) + (float) $u['q'];
        if ($u['product_id']) { $useSvc[(int) $u['product_id']][$aid] = ($useSvc[(int) $u['product_id']][$aid] ?? 0) + (float) $u['q']; }
    }
    $dep = []; foreach (ap_rows($conn, "SELECT asset_id, SUM(daily_depreciation) d FROM asset_valuation_history WHERE valuation_date BETWEEN '$F' AND '$T' GROUP BY asset_id") as $r) { $dep[(int) $r['asset_id']] = (float) $r['d']; }

    $A = [];
    foreach ($assets as $aid => $a) {
        $A[$aid] = ['asset' => $a, 'revenue' => 0.0, 'by_service' => [], 'jobs' => 0, 'usage' => round($use[$aid] ?? 0, 2), 'costs' => round($cost[$aid] ?? 0, 2), 'depreciation' => round($dep[$aid] ?? 0, 2),
            'days' => ap_days_in_service($a, $from, $to)];
    }
    $S = [];
    $svcIds = array_keys($bySvc);
    if ($svcIds) {
        $rows = ap_rows($conn, "SELECT si.product_id, sales.sale_date d, SUM(si.line_total) rev, COUNT(*) n FROM sale_items si JOIN sales ON sales.id = si.sale_id
            WHERE " . FIN_VALID_SALES . " AND sales.sale_date BETWEEN '$F' AND '$T' AND si.product_id IN (" . implode(',', $svcIds) . ') GROUP BY si.product_id, sales.sale_date');
        foreach ($rows as $r) {
            $pid = (int) $r['product_id']; $day = substr((string) $r['d'], 0, 10); $rev = (float) $r['rev'];
            $rule = $rules[$pid] ?? ['method' => 'fixed', 'share' => 100.0];
            if (!isset($S[$pid])) { $S[$pid] = ['name' => $svcNames[$pid] ?? ('#' . $pid), 'revenue' => 0.0, 'lines' => 0, 'pool' => 0.0, 'attributed' => 0.0, 'by_asset' => [], 'method' => $rule['method'], 'share' => $rule['share'], 'pool_days' => []]; }
            $S[$pid]['revenue'] += $rev; $S[$pid]['lines'] += (int) $r['n'];
            $eligible = [];
            foreach ($bySvc[$pid] as $aid => $w) { $a = $assets[$aid]; if ($a['acquisition_date'] <= $day && (!$a['disposed_on'] || $a['disposed_on'] > $day)) { $eligible[$aid] = $w; } }
            if (!$eligible) { continue; }   // no asset in service that day: nothing attributed
            $pool = $rev * $rule['share'] / 100;
            $S[$pid]['pool'] += $pool;
            $S[$pid]['pool_days'][] = [$pool, $eligible, (int) $r['n']];
        }
        // share each service's pool
        foreach ($S as $pid => &$s) {
            $usageSplit = $s['method'] === 'usage' ? array_filter($useSvc[$pid] ?? [], function ($q, $aid) use ($bySvc, $pid) { return $q > 0 && isset($bySvc[$pid][$aid]); }, ARRAY_FILTER_USE_BOTH) : [];
            if ($usageSplit) {
                $tot = array_sum($usageSplit);
                foreach ($usageSplit as $aid => $q) { $s['by_asset'][$aid] = ($s['by_asset'][$aid] ?? 0) + $s['pool'] * $q / $tot; }
                foreach ($s['pool_days'] as [, $el, $n]) { foreach ($el as $aid => $w) { if (isset($usageSplit[$aid])) { $A[$aid]['jobs'] += $n; } } }
                $s['used_usage'] = true;
            } else {
                foreach ($s['pool_days'] as [$pool, $el, $n]) {
                    $sw = array_sum($el);
                    foreach ($el as $aid => $w) { $s['by_asset'][$aid] = ($s['by_asset'][$aid] ?? 0) + $pool * $w / $sw; $A[$aid]['jobs'] += $n; }
                }
                $s['used_usage'] = false;
            }
            foreach ($s['by_asset'] as $aid => $v) { $v = round($v, 2); $s['by_asset'][$aid] = $v; $s['attributed'] += $v; $A[$aid]['revenue'] += $v; $A[$aid]['by_service'][$pid] = ($A[$aid]['by_service'][$pid] ?? 0) + $v; }
            $s['revenue'] = round($s['revenue'], 2); $s['pool'] = round($s['pool'], 2); $s['attributed'] = round($s['attributed'], 2);
            unset($s['pool_days']);
        }
        unset($s);
    }
    $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
    foreach ($A as $aid => &$x) {
        $a = $x['asset'];
        $x['revenue'] = round($x['revenue'], 2);
        $x['net'] = round($x['revenue'] - $x['costs'] - $x['depreciation'], 2);
        $inv = (float) $a['acquisition_value'];
        $x['roi'] = $inv > 0 ? round($x['net'] / $inv * 100, 2) : null;
        $x['roi_year'] = $inv > 0 && $x['days'] > 0 ? round($x['net'] / $inv * 100 * 365 / $x['days'], 1) : null;
        $cap = (float) ($a['capacity_per_day'] ?? 0);
        $x['capacity'] = $cap > 0 ? round($cap * $x['days'], 2) : null;
        $x['utilization'] = $cap > 0 && $x['days'] > 0 ? round($x['usage'] / ($cap * $x['days']) * 100, 1) : null;
        $x['rev_per_unit'] = $x['usage'] > 0 ? round($x['revenue'] / $x['usage'], 2) : null;
        $x['services'] = $linkNames[$aid] ?? [];
    }
    unset($x);
    if ($only !== null) { $A = array_intersect_key($A, array_flip($only)); }
    $tot = ['revenue' => round(array_sum(array_column($A, 'revenue')), 2), 'net' => round(array_sum(array_column($A, 'net')), 2), 'costs' => round(array_sum(array_column($A, 'costs')), 2),
        'depreciation' => round(array_sum(array_column($A, 'depreciation')), 2), 'service_revenue' => round(array_sum(array_column($S, 'revenue')), 2),
        'unattributed' => round(array_sum(array_column($S, 'revenue')) - array_sum(array_column($S, 'attributed')), 2), 'days' => $days];
    $ut = array_filter(array_column($A, 'utilization'), function ($v) { return $v !== null; });
    $tot['avg_utilization'] = $ut ? round(array_sum($ut) / count($ut), 1) : null;
    return ['assets' => $A, 'services' => $S, 'totals' => $tot, 'from' => $from, 'to' => $to];
}

/** Since acquisition: revenue, net and payback of each asset (for investment performance). */
function ap_lifetime(mysqli $conn): array
{
    $first = ap_rows($conn, "SELECT MIN(acquisition_date) d FROM assets WHERE status <> 'Deleted'")[0]['d'] ?? null;
    if (!$first) { return []; }
    $c = ap_compute($conn, (string) $first, date('Y-m-d'));
    $out = [];
    foreach ($c['assets'] as $aid => $x) {
        $inv = (float) $x['asset']['acquisition_value'];
        $months = max(1, $x['days'] / 30.4375);
        $out[$aid] = ['revenue' => $x['revenue'], 'net' => $x['net'], 'payback' => $inv > 0 ? round($x['net'] / $inv * 100, 1) : null, 'monthly_revenue' => round($x['revenue'] / $months, 2), 'days' => $x['days']];
    }
    return $out;
}

/** Investment plans with expected vs actual (once purchased and linked to an asset). */
function ap_plans(mysqli $conn): array
{
    ap_ensure($conn);
    $life = null; $svc = ap_services($conn); $out = [];
    foreach (ap_rows($conn, 'SELECT p.*, a.asset_code, a.asset_name, a.acquisition_value FROM asset_plans p LEFT JOIN assets a ON a.id = p.asset_id ORDER BY FIELD(p.status, \'Approved\', \'Planned\', \'Purchased\', \'Dropped\'), p.planned_date, p.id') as $p) {
        $p['services'] = array_map(function ($r) use ($svc) { return $svc[(int) $r['product_id']] ?? ('#' . $r['product_id']); }, ap_rows($conn, 'SELECT product_id FROM asset_plan_services WHERE plan_id = ' . (int) $p['id']));
        $p['actual'] = null;
        if ($p['asset_id']) {
            if ($life === null) { $life = ap_lifetime($conn); }
            $p['actual'] = $life[(int) $p['asset_id']] ?? null;
        }
        $out[] = $p;
    }
    return $out;
}

/** Monthly attributed revenue per asset over [$from, $to] (for the trend chart). */
function ap_monthly(mysqli $conn, string $from, string $to): array
{
    $out = []; $cur = date('Y-m-01', strtotime($from)); $n = 0;
    while ($cur <= $to && $n < 36) {
        $s = max($from, $cur); $e = min($to, date('Y-m-t', strtotime($cur)));
        $c = ap_compute($conn, $s, $e);
        foreach ($c['assets'] as $aid => $x) { $out[$aid][substr($cur, 0, 7)] = $x['revenue']; }
        $cur = date('Y-m-01', strtotime($cur . ' +1 month')); $n++;
    }
    return $out;
}