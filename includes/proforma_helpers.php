<?php
/**
 * NEW FILE: includes/proforma_helpers.php — PROFORMA INVOICES (quotations).
 *
 * A proforma is kept in its OWN tables (proformas, proforma_items), never in `sales`: it is therefore financially
 * neutral by construction — no cash, bank, Mobile Money or digital payment, no sale, no income, no receivable, no
 * stock movement and no fund allocation can come from it, and no report can count it by mistake.
 *
 * Converting it (credit invoice or paid invoice) creates the real sale through the normal New Sale code
 * (stock, approvals, payment details, income, receivable, funds), and marks the proforma Converted in the SAME
 * database transaction with a guarded update (status must still be Open / Expired): the financial entries are created
 * exactly once, and the sale keeps the proforma reference (sales.proforma_id). Every step is in proforma_events.
 */
require_once __DIR__ . '/access_control.php';

const PF_STATUSES = ['Open', 'Expired', 'Converted', 'Cancelled'];
const PF_DEFAULT_VALID_DAYS = 14;

function pf_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS proformas (
        id INT(11) NOT NULL AUTO_INCREMENT, customer_id INT(11) NULL, prospect_name VARCHAR(150) NULL, prospect_phone VARCHAR(30) NULL,
        issue_date DATE NOT NULL, valid_until DATE NOT NULL, subtotal DECIMAL(15,2) NOT NULL DEFAULT 0, discount_amount DECIMAL(15,2) NOT NULL DEFAULT 0, total_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
        notes TEXT NULL, status VARCHAR(12) NOT NULL DEFAULT 'Open', branch_id INT(11) NULL, created_by INT(11) NULL, created_at DATETIME NOT NULL,
        converted_sale_id INT(11) NULL, converted_by INT(11) NULL, converted_at DATETIME NULL, converted_as VARCHAR(20) NULL,
        cancelled_by INT(11) NULL, cancelled_at DATETIME NULL, cancel_reason VARCHAR(500) NULL,
        PRIMARY KEY (id), KEY c (customer_id), KEY s (status)) $T");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS proforma_items (
        id INT(11) NOT NULL AUTO_INCREMENT, proforma_id INT(11) NOT NULL, item_type VARCHAR(10) NOT NULL, product_id INT(11) NULL, description VARCHAR(255) NULL,
        quantity DECIMAL(12,2) NOT NULL, unit VARCHAR(40) NULL, pack_label VARCHAR(60) NULL, pack_size INT(11) NOT NULL DEFAULT 1, unit_price DECIMAL(15,2) NOT NULL, line_total DECIMAL(15,2) NOT NULL,
        set_price DECIMAL(15,2) NULL, PRIMARY KEY (id), KEY p (proforma_id)) $T");
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS proforma_events (
        id INT(11) NOT NULL AUTO_INCREMENT, proforma_id INT(11) NOT NULL, event VARCHAR(30) NOT NULL, details TEXT NULL, user_id INT(11) NULL, created_at DATETIME NOT NULL,
        PRIMARY KEY (id), KEY p (proforma_id)) $T");
    // sales.proforma_id: the proforma a sale was converted from (traceability).
    try {
        $r = mysqli_query($conn, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales' AND COLUMN_NAME = 'proforma_id'");
        $row = $r ? mysqli_fetch_row($r) : null;
        if ($row && (int) $row[0] === 0) { mysqli_query($conn, 'ALTER TABLE sales ADD COLUMN proforma_id INT(11) NULL DEFAULT NULL'); }
    } catch (Throwable $e) { error_log('pf_ensure sales.proforma_id: ' . $e->getMessage()); }
    // Validity passed: Open → Expired (still convertible by an authorized user if the customer confirms the prices).
    mysqli_query($conn, "UPDATE proformas SET status = 'Expired' WHERE status = 'Open' AND valid_until < '" . date('Y-m-d') . "'");
}

/** NEW: standard terms printed on every proforma (company-wide, configurable by an Admin) and terms per service. */
const PF_DEFAULT_TERMS = "This is a system-generated document, valid without a handwritten signature.\n"
    . "This proforma invoice is a quotation: it is not a payment request, a receipt or an official RRA/EBM tax invoice.\n"
    . "Prices and availability are valid until {valid_until}; after that date they may change.\n"
    . "Payment, once the purchase is confirmed, must be made only by the payment methods indicated on this document, quoting {ref}.\n"
    . "An invoice is issued when the purchase is confirmed; products are delivered and services start after confirmation (and payment where required).";
function pf_terms_get(mysqli $conn, string $k): ?string
{
    mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS proforma_terms (k VARCHAR(40) NOT NULL, v TEXT NULL, updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT v FROM proforma_terms WHERE k = '" . mysqli_real_escape_string($conn, $k) . "'"));
    return $r ? (string) $r[0] : null;
}
function pf_terms_set(mysqli $conn, string $k, string $v, int $userId): void
{
    pf_terms_get($conn, $k); $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'REPLACE INTO proforma_terms (k, v, updated_by, updated_at) VALUES (?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'ssis', $k, $v, $userId, $now); mysqli_stmt_execute($s);
}
/** The terms of one proforma: standard lines + lines of its services + its own specific terms (notes). */
function pf_terms(mysqli $conn, array $pf, array $items): array
{
    $fill = function ($t) use ($pf) { return str_replace(['{valid_until}', '{ref}'], [date('d M Y', strtotime($pf['valid_until'])), $pf['ref']], $t); };
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', pf_terms_get($conn, 'standard') ?? PF_DEFAULT_TERMS))));
    $svc = [];
    foreach (array_unique(array_filter(array_map(function ($i) { return (int) $i['product_id']; }, $items))) as $pid) {
        $t = trim((string) pf_terms_get($conn, 'product:' . $pid));
        if ($t !== '') { foreach (preg_split('/\R/', $t) as $l) { if (trim($l) !== '') { $svc[] = trim($l); } } }
    }
    return [array_map($fill, $lines), array_map($fill, array_values(array_unique($svc)))];
}

function pf_ref(int $id): string { return 'PF' . str_pad((string) $id, 6, '0', STR_PAD_LEFT); }
function pf_id_from_ref(string $r): int { return preg_match('/^PF-?0*(\d+)$/i', trim($r), $m) ? (int) $m[1] : 0; }
function pf_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function pf_get(mysqli $conn, int $id): ?array
{
    // CHANGED: + the issuer's role, position and phone (issuer section, like the other RISE MOTIVE invoices)
    $r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT p.*, c.name customer_name, c.phone customer_phone, u.names created_by_name, u.role created_by_role, u.phone created_by_phone FROM proformas p
        LEFT JOIN customers c ON c.id = p.customer_id LEFT JOIN users u ON u.id = p.created_by WHERE p.id = ' . $id));
    if ($r) { try { $pos = mysqli_fetch_row(mysqli_query($conn, 'SELECT r.name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ' . (int) $r['created_by'])); $r['created_by_position'] = $pos[0] ?? null; } catch (Throwable $e) { $r['created_by_position'] = null; } }
    if (!$r) { return null; }
    $r['ref'] = pf_ref($id);
    $r['display_name'] = $r['customer_name'] ?: ($r['prospect_name'] ?: 'Prospect');
    $r['display_phone'] = $r['customer_phone'] ?: $r['prospect_phone'];
    return $r;
}

function pf_items(mysqli $conn, int $id): array
{
    return mysqli_fetch_all(mysqli_query($conn, 'SELECT i.*, COALESCE(NULLIF(i.description, \'\'), pr.product_name) name, pr.item_type product_kind FROM proforma_items i
        LEFT JOIN products pr ON pr.id = i.product_id WHERE i.proforma_id = ' . $id . ' ORDER BY i.id'), MYSQLI_ASSOC);
}

function pf_event(mysqli $conn, int $id, string $event, string $details = '', ?int $user = null): void
{
    $u = $user ?? (isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null);
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'INSERT INTO proforma_events (proforma_id, event, details, user_id, created_at) VALUES (?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'issis', $id, $event, $details, $u, $now);
    mysqli_stmt_execute($s);
}

function pf_badge(string $s): string
{
    $c = ['Open' => 'background:#EEF1FD;color:#1E2FE0', 'Expired' => 'background:#FFF4D6;color:#6B4E00', 'Converted' => 'background:#E1F7EE;color:#0A6B43', 'Cancelled' => 'background:#F1F2F6;color:#5B6275'][$s] ?? '';
    return '<span style="' . $c . ';font-size:11px;font-weight:600;padding:2px 9px;border-radius:20px;white-space:nowrap">' . pf_e($s === 'Open' ? 'Proforma – open' : 'Proforma – ' . strtolower($s)) . '</span>';
}

/** Save a proforma from the New Sale form (already validated lines). Returns its id. */
function pf_create(mysqli $conn, ?int $customerId, string $prospectName, string $prospectPhone, string $issueDate, string $validUntil, float $subtotal, float $discount, array $lines, string $notes, ?int $branchId, int $userId): int
{
    pf_ensure($conn);
    $total = round($subtotal - $discount, 2);
    $now = date('Y-m-d H:i:s');
    $pn = $prospectName !== '' ? $prospectName : null; $pp = $prospectPhone !== '' ? $prospectPhone : null; $nt = $notes !== '' ? $notes : null;
    $s = mysqli_prepare($conn, "INSERT INTO proformas (customer_id, prospect_name, prospect_phone, issue_date, valid_until, subtotal, discount_amount, total_amount, notes, status, branch_id, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Open', ?, ?, ?)");
    mysqli_stmt_bind_param($s, 'issssdddsiis', $customerId, $pn, $pp, $issueDate, $validUntil, $subtotal, $discount, $total, $nt, $branchId, $userId, $now);
    mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    foreach ($lines as $l) {
        $q = mysqli_prepare($conn, 'INSERT INTO proforma_items (proforma_id, item_type, product_id, description, quantity, unit, pack_label, pack_size, unit_price, line_total, set_price) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $type = $l['item_type']; $pid = $l['product_id']; $desc = $l['service_name']; $qty = (float) $l['quantity']; $unit = $l['unit']; $pl = $l['pack_label']; $ps = (int) $l['pack_size'];
        $up = (float) $l['unit_price']; $lt = (float) $l['line_total']; $sp = (float) $l['set_price'];
        mysqli_stmt_bind_param($q, 'isisdssiddd', $id, $type, $pid, $desc, $qty, $unit, $pl, $ps, $up, $lt, $sp);
        mysqli_stmt_execute($q);
    }
    pf_event($conn, $id, 'created', 'Proforma ' . pf_ref($id) . ' issued: RWF ' . number_format($total, 2) . ', valid until ' . date('d M Y', strtotime($validUntil)) . '. Not a sale: no stock, cash, income or receivable.', $userId);
    return $id;
}

/**
 * Inside the New Sale database transaction: marks the proforma Converted, linked to the new sale. Throws when it was
 * already converted or cancelled (e.g. two people converting at the same time), so the sale is rolled back: exactly once.
 */
function pf_mark_converted(mysqli $conn, int $pfId, int $saleId, string $as, int $userId): void
{
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, "UPDATE proformas SET status = 'Converted', converted_sale_id = ?, converted_by = ?, converted_at = ?, converted_as = ? WHERE id = ? AND status IN ('Open', 'Expired') AND converted_sale_id IS NULL");
    mysqli_stmt_bind_param($s, 'iissi', $saleId, $userId, $now, $as, $pfId);
    mysqli_stmt_execute($s);
    if (mysqli_stmt_affected_rows($s) !== 1) { throw new RuntimeException('Proforma ' . pf_ref($pfId) . ' was already converted or cancelled.'); }
    $u = mysqli_prepare($conn, 'UPDATE sales SET proforma_id = ? WHERE id = ?');
    mysqli_stmt_bind_param($u, 'ii', $pfId, $saleId);
    mysqli_stmt_execute($u);
    pf_event($conn, $pfId, 'converted', 'Converted to ' . $as . ' invoice RM' . str_pad((string) $saleId, 6, '0', STR_PAD_LEFT) . '. The sale, its payment or receivable and its stock were recorded once, by the sale.', $userId);
}

/** Customer SMS: clearly a proforma, not a payment request nor a debt. */
function pf_sms(mysqli $conn, int $id, ?int $userId = null): bool
{
    try {
        require_once __DIR__ . '/sms_center.php';
        $p = pf_get($conn, $id);
        if (!$p || !$p['display_phone'] || !in_array($p['status'], ['Open', 'Expired'], true)) { return false; }
        $ok = sms_notify($conn, 'PROFORMA_ISSUED', $p['display_phone'], [
            'customer_name' => trim(explode(' ', (string) $p['display_name'])[0]) ?: 'Mukiliya', 'customer_id' => $p['customer_id'] ? 'RMC' . str_pad((string) $p['customer_id'], 6, '0', STR_PAD_LEFT) : '',
            'proforma_number' => $p['ref'], 'amount' => number_format((float) $p['total_amount']), 'valid_until' => date('d M Y', strtotime($p['valid_until'])),
        ], ['to' => 'customer', 'ref_type' => 'PROFORMA', 'ref_id' => $id, 'user' => $userId, 'branch_id' => $p['branch_id'] !== null ? (int) $p['branch_id'] : null, 'customer_id' => $p['customer_id'] ? (int) $p['customer_id'] : null]);
        pf_event($conn, $id, 'sms', $ok ? 'Proforma SMS sent to ' . $p['display_phone'] . '.' : 'Proforma SMS not sent (switched off, no credit, or failed).', $userId);
        return $ok;
    } catch (Throwable $e) { error_log('pf_sms: ' . $e->getMessage()); return false; }
}

/** The proformas of a portal customer. */
function pf_for_customer(mysqli $conn, int $cid): array
{
    pf_ensure($conn);
    return mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM proformas WHERE customer_id = ' . $cid . " AND status <> 'Cancelled' ORDER BY id DESC LIMIT 50"), MYSQLI_ASSOC);
}