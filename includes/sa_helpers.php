<?php
/**
 * NEW FILE: includes/sa_helpers.php — SERVICE AGREEMENTS (spec Part G, Phase 5).
 * A service in RM Offerings can be set to need an agreement (sa_services). When it is sold, an agreement is created from the
 * approved "Service agreement" template (Document Templates, legal type), filled from the customer, the service and the sale /
 * invoice, and generated as version 1. Staff complete the project details and send it:
 *   · electronically: the customer reviews it in the RM Customer Portal, accepts the terms, then signs with their full name and a
 *     one-time code sent by SMS to the phone on their customer record (identity, time, IP, browser, version and document hash kept);
 *   · physically: staff print it, then record the signatory, the date and the scanned signed copy.
 * Every change after generation makes a NEW version (the old one is kept, with its hash); a signed version is never changed.
 * Electronically and physically signed agreements stay distinct (status, signature record, documents).
 */
require_once __DIR__ . '/doc_engine.php';
require_once __DIR__ . '/evidence_store.php';

const SA_STATUSES = ['Draft' => '#F1F2F6;color:#5B6275', 'Generated' => '#EEF4FF;color:#2F4BB5', 'Awaiting Customer Review' => '#FFF4D6;color:#6B4E00',
    'Awaiting Electronic Signature' => '#FFF4D6;color:#6B4E00', 'Awaiting Physical Signature' => '#FFF4D6;color:#6B4E00', 'Signed Electronically' => '#E7F7EF;color:#0A6B43',
    'Signed Physically' => '#E7F7EF;color:#0A6B43', 'Rejected' => '#FDECEC;color:#9B1C1C', 'Expired' => '#E9EAEE;color:#5B6275', 'Cancelled' => '#E9EAEE;color:#5B6275'];
const SA_AWAITING = ['Awaiting Customer Review', 'Awaiting Electronic Signature', 'Awaiting Physical Signature'];
const SA_SIGNED = ['Signed Electronically', 'Signed Physically'];
const SA_PORTAL = ['Awaiting Customer Review', 'Awaiting Electronic Signature', 'Signed Electronically', 'Signed Physically', 'Rejected', 'Expired'];
// Project details staff complete (defaults per service in sa_services); keys are template fields.
const SA_DETAILS = ['scope' => 'Scope of the service', 'deliverables' => 'Deliverables', 'milestones' => 'Project milestones', 'start_date' => 'Start date', 'end_date' => 'Expected completion date',
    'payment_terms' => 'Payment conditions', 'support_terms' => 'Maintenance and support', 'hosting_terms' => 'Hosting and third-party dependencies', 'special_terms' => 'Other service-specific provisions'];
const SA_REQUIRED_DETAILS = ['scope', 'deliverables', 'start_date'];
const SA_CONSENT = 'I have read the whole agreement and I sign it electronically. I agree that this electronic signature, confirmed with the code sent to my phone, records my consent to be bound by this version of the agreement.';

function sa_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function sa_pill(string $s): string { return '<span style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;background:' . (SA_STATUSES[$s] ?? '#F1F2F6;color:#5B6275') . '">' . sa_e($s) . '</span>'; }
function sa_rows(mysqli $conn, string $sql): array { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; }

function sa_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    de_ensure($conn);
    $r = null; try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT v FROM doc_settings WHERE k = 'sa_schema'")); } catch (Throwable $e) { }
    if ($r && $r[0] === '1') { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('sa_ensure: ' . $e->getMessage()); } };
    $q('CREATE TABLE IF NOT EXISTS sa_services (product_id INT(11) NOT NULL, template_id INT(11) NULL, required TINYINT(1) NOT NULL DEFAULT 1, defaults MEDIUMTEXT NULL,
        updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (product_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sa_agreements (id INT(11) NOT NULL AUTO_INCREMENT, number VARCHAR(40) NOT NULL, customer_id INT(11) NOT NULL, product_id INT(11) NOT NULL, sale_id INT(11) NULL,
        sale_item_id INT(11) NULL, template_id INT(11) NULL, title VARCHAR(200) NOT NULL, status VARCHAR(30) NOT NULL DEFAULT \'Draft\', version INT(11) NOT NULL DEFAULT 0,
        signed_version INT(11) NULL, details MEDIUMTEXT NULL, sent_at DATETIME NULL, expires_at DATE NULL, signed_at DATETIME NULL, cancel_reason VARCHAR(500) NULL,
        branch_id INT(11) NULL, created_by INT(11) NULL, source VARCHAR(10) NOT NULL DEFAULT \'manual\', created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL,
        PRIMARY KEY (id), UNIQUE KEY num (number), KEY c (customer_id), KEY s (sale_id), KEY st (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sa_versions (id INT(11) NOT NULL AUTO_INCREMENT, agreement_id INT(11) NOT NULL, version INT(11) NOT NULL, vals MEDIUMTEXT NOT NULL, html MEDIUMTEXT NOT NULL,
        sha256 CHAR(64) NOT NULL, template_id INT(11) NULL, template_version INT(11) NULL, change_note VARCHAR(1000) NULL, changes MEDIUMTEXT NULL, state VARCHAR(30) NOT NULL DEFAULT \'Generated\',
        created_by INT(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY av (agreement_id, version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sa_signatures (id INT(11) NOT NULL AUTO_INCREMENT, agreement_id INT(11) NOT NULL, version INT(11) NOT NULL, method VARCHAR(10) NOT NULL, decision VARCHAR(20) NOT NULL,
        signatory_name VARCHAR(150) NULL, signatory_role VARCHAR(150) NULL, customer_id INT(11) NULL, phone VARCHAR(30) NULL, otp_verified_at DATETIME NULL, ip VARCHAR(45) NULL, user_agent VARCHAR(255) NULL,
        doc_sha256 CHAR(64) NULL, signed_on DATETIME NULL, file_ref VARCHAR(40) NULL, file_sha256 CHAR(64) NULL, recorded_by INT(11) NULL, note VARCHAR(1000) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY a (agreement_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sa_log (id INT(11) NOT NULL AUTO_INCREMENT, agreement_id INT(11) NULL, user_id INT(11) NULL, customer_id INT(11) NULL, action VARCHAR(40) NOT NULL, details TEXT NULL,
        ip VARCHAR(45) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY a (agreement_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q("INSERT INTO doc_settings (k, v) VALUES ('sa_schema', '1') ON DUPLICATE KEY UPDATE v = VALUES(v)");
}

function sa_setting(mysqli $conn, string $k, string $default): string
{
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT v FROM doc_settings WHERE k = '" . mysqli_real_escape_string($conn, 'sa_' . $k) . "'"));
    return $r && $r[0] !== null ? (string) $r[0] : $default;
}
function sa_set_setting(mysqli $conn, string $k, string $v): void
{
    $s = mysqli_prepare($conn, 'INSERT INTO doc_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)'); $kk = 'sa_' . $k; mysqli_stmt_bind_param($s, 'ss', $kk, $v); mysqli_stmt_execute($s);
}

function sa_log(mysqli $conn, ?int $agreementId, ?int $userId, ?int $customerId, string $action, string $details = ''): void
{
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $s = mysqli_prepare($conn, 'INSERT INTO sa_log (agreement_id, user_id, customer_id, action, details, ip) VALUES (?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iiisss', $agreementId, $userId, $customerId, $action, $details, $ip); mysqli_stmt_execute($s);
}

function sa_get(mysqli $conn, int $id): ?array
{
    $a = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT a.*, c.name customer_name, c.phone customer_phone, p.product_name FROM sa_agreements a LEFT JOIN customers c ON c.id = a.customer_id
        LEFT JOIN products p ON p.id = a.product_id WHERE a.id = ' . $id));
    if ($a) { $a['d'] = json_decode((string) $a['details'], true) ?: []; }
    return $a ?: null;
}
function sa_version(mysqli $conn, int $id, int $v): ?array { return mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sa_versions WHERE agreement_id = $id AND version = $v")) ?: null; }

/** The service's agreement configuration, or null when the service does not need one. */
function sa_service(mysqli $conn, int $productId): ?array
{
    $r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM sa_services WHERE product_id = ' . $productId . ' AND required = 1'));
    if ($r) { $r['d'] = json_decode((string) $r['defaults'], true) ?: []; }
    return $r ?: null;
}

function sa_next_number(mysqli $conn): string
{
    $y = date('Y');
    $n = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sa_agreements WHERE number LIKE 'SA-$y-%'"))[0];
    do { $n++; $num = 'SA-' . $y . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT); } while (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM sa_agreements WHERE number = '$num'")));
    return $num;
}

/** Field values from the shared records: the customer, the service (RM Offerings) and the sale / invoice. Project details come from $a['d']. */
function sa_values(mysqli $conn, array $a): array
{
    $c = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM customers WHERE id = ' . (int) $a['customer_id'])) ?: [];
    $p = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM products WHERE id = ' . (int) $a['product_id'])) ?: [];
    $addr = implode(', ', array_filter([$c['address'] ?? '', $c['sector'] ?? '', $c['district'] ?? '', $c['province'] ?? ''], function ($x) { return trim((string) $x) !== ''; }));
    $v = ['customer_name' => $c['name'] ?? '', 'customer_code' => 'RMC' . str_pad((string) (int) $a['customer_id'], 6, '0', STR_PAD_LEFT), 'customer_phone' => $c['phone'] ?? '',
          'customer_email' => ($c['email'] ?? '') ?: '—', 'customer_address' => $addr ?: '—', 'customer_id_number' => ($c['national_id'] ?? '') ?: '—',
          'service_name' => $p['product_name'] ?? '', 'service_description' => trim((string) ($p['description'] ?? '')) ?: ($p['product_name'] ?? ''),
          'governing_law' => 'the laws of the Republic of Rwanda', 'organization' => 'RISE MOTIVE Ltd', 'custom_text' => '', 'document_number' => $a['number'], 'sale_ref' => '—', 'total_fee' => '—'];
    $blocks = ['fees_table' => '', 'schedule_table' => ''];
    if ($a['sale_id']) {
        $sid = (int) $a['sale_id']; $sale = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sales WHERE id = $sid"));
        if ($sale) {
            $v['sale_ref'] = 'RM' . str_pad((string) $sid, 6, '0', STR_PAD_LEFT) . ' of ' . date('d M Y', strtotime($sale['sale_date']));
            $v['total_fee'] = 'RWF ' . number_format((float) $sale['total_amount'], 0);
            $rows = [];
            foreach (sa_rows($conn, "SELECT si.*, p.product_name FROM sale_items si LEFT JOIN products p ON p.id = si.product_id WHERE si.sale_id = $sid ORDER BY si.id") as $i) {
                $rows[] = [$i['service_name'] ?: $i['product_name'], rtrim(rtrim(number_format((float) $i['quantity'], 2), '0'), '.'), 'RWF ' . number_format((float) $i['unit_price'], 0), 'RWF ' . number_format((float) $i['line_total'], 0)];
            }
            if ((float) $sale['discount_amount'] > 0) { $rows[] = ['Discount', '', '', '− RWF ' . number_format((float) $sale['discount_amount'], 0)]; }
            $blocks['fees_table'] = de_table(['Service / item', 'Qty', 'Unit price', 'Amount'], $rows);
            $inst = [];
            try { $inst = sa_rows($conn, "SELECT inst_no, due_date, amount FROM sale_installments WHERE sale_id = $sid ORDER BY inst_no"); } catch (Throwable $e) { }
            if ($inst) { $blocks['schedule_table'] = de_table(['Installment', 'Due date', 'Amount'], array_map(function ($r) { return [(string) $r['inst_no'], date('d M Y', strtotime($r['due_date'])), 'RWF ' . number_format((float) $r['amount'], 0)]; }, $inst)); }
            $paid = (float) $sale['amount_paid'];
            $v['payment_terms'] = $inst ? 'Payable in ' . count($inst) . ' installments as scheduled below.' : ($paid + 0.01 >= (float) $sale['total_amount'] ? 'Paid in full on ' . date('d M Y', strtotime($sale['sale_date'])) . '.' : 'RWF ' . number_format($paid, 0) . ' paid; the balance of RWF ' . number_format((float) $sale['total_amount'] - $paid, 0) . ' is payable as stated on invoice RM' . str_pad((string) $sid, 6, '0', STR_PAD_LEFT) . '.');
        }
    }
    $fallback = ['milestones' => 'As set out in the scope above.', 'end_date' => 'the date agreed between the parties', 'payment_terms' => 'As stated on the invoice.',
                 'support_terms' => 'Support after delivery is not included unless it is stated in the scope.', 'hosting_terms' => 'No hosting, domain or other third-party service is included unless it is stated in the scope.', 'special_terms' => 'None.'];
    foreach (SA_DETAILS as $k => $label) { if (isset($a['d'][$k]) && trim((string) $a['d'][$k]) !== '') { $v[$k] = (string) $a['d'][$k]; } elseif (!isset($v[$k])) { $v[$k] = $fallback[$k] ?? '—'; } }
    foreach (['start_date', 'end_date'] as $k) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v[$k])) { $v[$k] = date('d F Y', strtotime($v[$k])); } }
    $v['signatory'] = sa_setting($conn, 'signatory', 'Managing Director');
    return [$v, $blocks];
}

/** Create an agreement (status Draft) for a customer and a service, optionally linked to a sale line. */
function sa_create(mysqli $conn, int $customerId, int $productId, ?int $saleId, ?int $saleItemId, ?int $actor, string $source = 'manual'): int
{
    sa_ensure($conn);
    $svc = sa_service($conn, $productId);
    $p = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT product_name FROM products WHERE id = ' . $productId));
    if (!$p) { throw new RuntimeException('Choose the service.'); }
    if (!mysqli_fetch_row(mysqli_query($conn, 'SELECT 1 FROM customers WHERE id = ' . $customerId))) { throw new RuntimeException('Choose the customer.'); }
    $num = sa_next_number($conn); $title = 'Service agreement — ' . $p['product_name'];
    $d = $svc['d'] ?? [];
    if ($saleId && empty($d['start_date'])) { $d['start_date'] = substr((string) (mysqli_fetch_row(mysqli_query($conn, "SELECT sale_date FROM sales WHERE id = $saleId"))[0] ?? ''), 0, 10); } // the sale date, until staff change it
    $details = json_encode($d, JSON_UNESCAPED_UNICODE); $tpl = $svc && $svc['template_id'] ? (int) $svc['template_id'] : null;
    $branch = null; if ($saleId) { $b = mysqli_fetch_row(mysqli_query($conn, "SELECT branch_id FROM sales WHERE id = $saleId")); $branch = $b && $b[0] !== null ? (int) $b[0] : null; }
    $s = mysqli_prepare($conn, 'INSERT INTO sa_agreements (number, customer_id, product_id, sale_id, sale_item_id, template_id, title, details, branch_id, created_by, source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'siiiiissiis', $num, $customerId, $productId, $saleId, $saleItemId, $tpl, $title, $details, $branch, $actor, $source); mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    sa_log($conn, $id, $actor, $customerId, 'created', $num . ' · ' . $p['product_name'] . ($saleId ? ' · sale RM' . str_pad((string) $saleId, 6, '0', STR_PAD_LEFT) : '') . ' (' . $source . ')');
    return $id;
}

/** Missing project details that the template needs before generation. */
function sa_missing(array $a): array
{
    $m = []; foreach (SA_REQUIRED_DETAILS as $k) { if (trim((string) ($a['d'][$k] ?? '')) === '') { $m[] = SA_DETAILS[$k]; } }
    return $m;
}

/**
 * Generate a new version from the current details (version 1, or a revision). Earlier versions are kept unchanged.
 * Returns [ok, message]. After a revision any pending signature is void: the new version must be sent and signed again.
 */
function sa_generate(mysqli $conn, int $id, ?int $actor, string $note = ''): array
{
    $a = sa_get($conn, $id);
    if (!$a) { return [false, 'Agreement not found.']; }
    if (in_array($a['status'], ['Cancelled'], true)) { return [false, 'This agreement was cancelled.']; }
    if ($miss = sa_missing($a)) { return [false, 'Complete first: ' . implode(', ', $miss) . '.']; }
    $t = de_pick($conn, 'service_agreement', $a['template_id'] ? (int) $a['template_id'] : null, ['branch' => (int) ($a['branch_id'] ?? 0)]); // CHANGED (Task 4): service template, else branch template, else default
    if (!$t) { return [false, 'No service agreement template is active yet. It must be reviewed by legal personnel and activated in Document Templates first.']; }
    if ((int) $a['version'] > 0 && mb_strlen(trim($note)) < 5) { return [false, 'Describe what changed in this new version.']; }
    [$v, $blocks] = sa_values($conn, $a);
    $ver = (int) $a['version'] + 1;
    $v['version'] = (string) $ver; $v['issue_date'] = date('d F Y');
    $prev = $ver > 1 ? sa_version($conn, $id, $ver - 1) : null;
    $changes = [];
    if ($prev) { $old = json_decode($prev['vals'], true) ?: []; foreach ($v as $k => $x) { if (!in_array($k, ['version', 'issue_date'], true) && (string) ($old[$k] ?? '') !== (string) $x) { $changes[$k] = [(string) ($old[$k] ?? ''), (string) $x]; } } }
    $html = de_render($conn, $t['s'], $v, $blocks);
    $hash = hash('sha256', $html);
    $vals = json_encode($v, JSON_UNESCAPED_UNICODE); $ch = json_encode($changes, JSON_UNESCAPED_UNICODE); $tid = (int) $t['id']; $tv = (int) $t['version'];
    $s = mysqli_prepare($conn, 'INSERT INTO sa_versions (agreement_id, version, vals, html, sha256, template_id, template_version, change_note, changes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'iisssiissi', $id, $ver, $vals, $html, $hash, $tid, $tv, $note, $ch, $actor); mysqli_stmt_execute($s);
    if ($prev && !in_array($prev['state'], SA_SIGNED, true)) { mysqli_query($conn, "UPDATE sa_versions SET state = 'Superseded' WHERE agreement_id = $id AND version = " . ($ver - 1)); }
    $now = date('Y-m-d H:i:s');
    $u = mysqli_prepare($conn, "UPDATE sa_agreements SET version = ?, template_id = ?, status = 'Generated', sent_at = NULL, expires_at = NULL, updated_at = ? WHERE id = ?");
    mysqli_stmt_bind_param($u, 'iisi', $ver, $tid, $now, $id); mysqli_stmt_execute($u);
    sa_log($conn, $id, $actor, (int) $a['customer_id'], 'generated', 'Version ' . $ver . ' (template v' . $tv . ', SHA-256 ' . substr($hash, 0, 16) . '…)' . ($note !== '' ? ' — ' . $note : '') . ($changes ? ' · changed: ' . implode(', ', array_keys($changes)) : ''));
    return [true, 'Version ' . $ver . ' generated.' . ($a['signed_version'] ? ' Signed version ' . (int) $a['signed_version'] . ' stays unchanged and in force until this one is signed.' : '')];
}

/** Send the current version: 'electronic' (Customer Portal) or 'physical' (print and record). */
function sa_send(mysqli $conn, int $id, string $method, ?int $actor): array
{
    $a = sa_get($conn, $id);
    if (!$a || !in_array($a['status'], array_merge(['Generated', 'Rejected', 'Expired'], SA_AWAITING), true) || (int) $a['version'] < 1) { return [false, 'Generate the agreement first.']; }
    if ($a['status'] === 'Rejected' || $a['status'] === 'Expired') { return [false, 'The customer rejected or let this version expire: change it (new version) before sending again.']; }
    $days = max(3, (int) sa_setting($conn, 'expiry_days', '30'));
    $exp = date('Y-m-d', strtotime('+' . $days . ' days')); $now = date('Y-m-d H:i:s');
    $st = $method === 'physical' ? 'Awaiting Physical Signature' : 'Awaiting Customer Review';
    if ($method !== 'physical' && !mysqli_fetch_row(mysqli_query($conn, 'SELECT 1 FROM portal_accounts WHERE customer_id = ' . (int) $a['customer_id'] . " AND status = 'active'"))) {
        return [false, 'This customer has no active RM Customer Portal account: activate it first, or use a physical signature.'];
    }
    $u = mysqli_prepare($conn, 'UPDATE sa_agreements SET status = ?, sent_at = ?, expires_at = ?, updated_at = ? WHERE id = ?'); mysqli_stmt_bind_param($u, 'ssssi', $st, $now, $exp, $now, $id); mysqli_stmt_execute($u);
    sa_log($conn, $id, $actor, (int) $a['customer_id'], $method === 'physical' ? 'prepared for physical signature' : 'sent for electronic signature', 'Version ' . (int) $a['version'] . ' · valid until ' . $exp);
    if ($method !== 'physical') {
        try {
            require_once __DIR__ . '/cl_helpers.php';
            if (function_exists('portal_notify_customer')) { portal_notify_customer($conn, (int) $a['customer_id'], 'Service agreement ' . $a['number'] . ' to review', 'Your agreement for ' . $a['product_name'] . ' is ready. Please read it and sign it in the RM Customer Portal before ' . date('d M Y', strtotime($exp)) . '.', 'agreements.php?id=' . $id); }
        } catch (Throwable $e) { error_log('sa_send notify: ' . $e->getMessage()); }
    }
    return [true, $method === 'physical' ? 'Ready for a physical signature: print it, have it signed, then record the signed copy.' : 'Sent to the customer\'s portal for review and electronic signature.'];
}

/** Customer step 1: accepts the terms of the current version (or rejects it with a reason). */
function sa_customer_decide(mysqli $conn, int $id, int $customerId, string $decision, string $reason = ''): array
{
    $a = sa_get($conn, $id);
    if (!$a || (int) $a['customer_id'] !== $customerId) { return [false, 'Agreement not found.']; }
    if (!in_array($a['status'], ['Awaiting Customer Review', 'Awaiting Electronic Signature'], true)) { return [false, 'This agreement is not waiting for your decision.']; }
    $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255); $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); $ver = (int) $a['version'];
    if ($decision === 'reject') {
        if (mb_strlen(trim($reason)) < 5) { return [false, 'Tell RISE MOTIVE why you reject the agreement.']; }
        $s = mysqli_prepare($conn, "INSERT INTO sa_signatures (agreement_id, version, method, decision, customer_id, ip, user_agent, note) VALUES (?, ?, 'electronic', 'Rejected', ?, ?, ?, ?)");
        $r = mb_substr(trim($reason), 0, 1000); mysqli_stmt_bind_param($s, 'iiisss', $id, $ver, $customerId, $ip, $ua, $r); mysqli_stmt_execute($s);
        mysqli_query($conn, "UPDATE sa_agreements SET status = 'Rejected', updated_at = NOW() WHERE id = $id");
        mysqli_query($conn, "UPDATE sa_versions SET state = 'Rejected' WHERE agreement_id = $id AND version = $ver");
        sa_log($conn, $id, null, $customerId, 'rejected by customer', 'Version ' . $ver . ' — ' . $r);
        sa_notify_staff($conn, $a, 'Agreement ' . $a['number'] . ' rejected', $a['customer_name'] . ' rejected version ' . $ver . ': ' . $r);
        return [true, 'You rejected the agreement. RISE MOTIVE has been informed and will contact you.'];
    }
    if ($a['status'] !== 'Awaiting Customer Review') { return [true, 'Terms already accepted.']; }
    mysqli_query($conn, "UPDATE sa_agreements SET status = 'Awaiting Electronic Signature', updated_at = NOW() WHERE id = $id");
    sa_log($conn, $id, null, $customerId, 'terms accepted by customer', 'Version ' . $ver . ' · IP ' . $ip);
    return [true, 'Terms accepted. Now sign the agreement with your full name and the code we send to your phone.'];
}

/**
 * Customer step 2: electronic signature. Requires: signed-in customer of this agreement, terms accepted, the exact current version
 * (hash unchanged), full name typed, consent ticked, and a valid one-time code sent by SMS to the customer's phone (checked by the caller).
 */
function sa_sign_electronic(mysqli $conn, int $id, int $customerId, string $name, string $role, int $version, string $phone): array
{
    $a = sa_get($conn, $id);
    if (!$a || (int) $a['customer_id'] !== $customerId) { return [false, 'Agreement not found.']; }
    if ($a['status'] !== 'Awaiting Electronic Signature') { return [false, 'This agreement is not waiting for your signature.']; }
    if ($version !== (int) $a['version']) { return [false, 'The agreement was changed since you opened it. Please read the new version.']; }
    $v = sa_version($conn, $id, $version);
    if (!$v || !hash_equals($v['sha256'], hash('sha256', $v['html']))) { return [false, 'The document could not be verified. Please contact RISE MOTIVE.']; }
    $name = mb_substr(trim(preg_replace('/\s+/', ' ', $name)), 0, 150);
    if (mb_strlen($name) < 4 || strpos($name, ' ') === false) { return [false, 'Type your full name (first and last name) as your signature.']; }
    $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255); $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); $now = date('Y-m-d H:i:s');
    $role = mb_substr(trim($role), 0, 150); $note = SA_CONSENT;
    $s = mysqli_prepare($conn, "INSERT INTO sa_signatures (agreement_id, version, method, decision, signatory_name, signatory_role, customer_id, phone, otp_verified_at, ip, user_agent, doc_sha256, signed_on, note)
        VALUES (?, ?, 'electronic', 'Signed', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($s, 'iississsssss', $id, $version, $name, $role, $customerId, $phone, $now, $ip, $ua, $v['sha256'], $now, $note); mysqli_stmt_execute($s);
    mysqli_query($conn, "UPDATE sa_agreements SET status = 'Signed Electronically', signed_version = $version, signed_at = '$now', updated_at = '$now' WHERE id = $id AND status = 'Awaiting Electronic Signature'");
    mysqli_query($conn, "UPDATE sa_versions SET state = 'Signed Electronically' WHERE agreement_id = $id AND version = $version");
    sa_log($conn, $id, null, $customerId, 'signed electronically', 'Version ' . $version . ' by ' . $name . ($role !== '' ? ' (' . $role . ')' : '') . ' · SMS code to ' . $phone . ' · IP ' . $ip . ' · SHA-256 ' . substr($v['sha256'], 0, 16) . '…');
    sa_notify_staff($conn, $a, 'Agreement ' . $a['number'] . ' signed', $a['customer_name'] . ' signed version ' . $version . ' electronically.');
    try { require_once __DIR__ . '/cl_helpers.php'; if (function_exists('portal_notify_customer')) { portal_notify_customer($conn, $customerId, 'Agreement ' . $a['number'] . ' signed', 'Thank you. Your signed agreement for ' . $a['product_name'] . ' is available in the RM Customer Portal.', 'agreements.php?id=' . $id); } } catch (Throwable $e) { error_log('sa sign notify: ' . $e->getMessage()); }
    return [true, 'Signed. A copy of the signed agreement is available below and in your documents.'];
}

/** Staff: record a physical signature with the scanned signed copy (never replaces an earlier signature). */
function sa_record_physical(mysqli $conn, int $id, array $in, ?array $file, int $actor): array
{
    $a = sa_get($conn, $id);
    if (!$a || (int) $a['version'] < 1 || !in_array($a['status'], array_merge(['Generated'], SA_AWAITING), true)) { return [false, 'This agreement cannot be recorded as signed now (status: ' . ($a['status'] ?? '?') . ').']; }
    $name = mb_substr(trim((string) ($in['signatory'] ?? '')), 0, 150); $role = mb_substr(trim((string) ($in['role'] ?? '')), 0, 150);
    $on = (string) ($in['signed_on'] ?? '');
    if (mb_strlen($name) < 4) { return [false, 'Write the name of the person who signed.']; }
    $gen = mysqli_fetch_row(mysqli_query($conn, 'SELECT created_at FROM sa_versions WHERE agreement_id = ' . $id . ' AND version = ' . (int) $a['version']))[0] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || $on > date('Y-m-d') || $on < substr((string) $gen, 0, 10)) { return [false, 'The signing date must be between the generation of version ' . (int) $a['version'] . ' and today.']; }
    if (empty($in['verified'])) { return [false, 'Confirm that the signed copy is version ' . (int) $a['version'] . ' and is complete.']; }
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { return [false, 'Upload the scanned copy or photograph of the signed agreement.']; }
    $fh = is_file((string) ($file['tmp_name'] ?? '')) ? hash_file('sha256', $file['tmp_name']) : null;
    try { $ref = evidence_save($conn, $file, $actor, EVIDENCE_TYPES, 10 * 1024 * 1024); } catch (RuntimeException $e) { return [false, $e->getMessage()]; }
    $ver = (int) $a['version']; $v = sa_version($conn, $id, $ver); $now = date('Y-m-d H:i:s'); $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 1000); $cid = (int) $a['customer_id'];
    $signedOn = $on . ' 12:00:00';
    $s = mysqli_prepare($conn, "INSERT INTO sa_signatures (agreement_id, version, method, decision, signatory_name, signatory_role, customer_id, doc_sha256, signed_on, file_ref, file_sha256, recorded_by, note)
        VALUES (?, ?, 'physical', 'Signed', ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($s, 'iississssis', $id, $ver, $name, $role, $cid, $v['sha256'], $signedOn, $ref, $fh, $actor, $note); mysqli_stmt_execute($s);
    mysqli_query($conn, "UPDATE sa_agreements SET status = 'Signed Physically', signed_version = $ver, signed_at = '$signedOn', updated_at = '$now' WHERE id = $id");
    mysqli_query($conn, "UPDATE sa_versions SET state = 'Signed Physically' WHERE agreement_id = $id AND version = $ver");
    sa_log($conn, $id, $actor, $cid, 'signed physically (recorded)', 'Version ' . $ver . ' signed on ' . $on . ' by ' . $name . ($role !== '' ? ' (' . $role . ')' : '') . ' · scan ' . $ref . ($fh ? ' SHA-256 ' . substr($fh, 0, 16) . '…' : ''));
    return [true, 'Physical signature recorded with the signed copy.'];
}

function sa_cancel(mysqli $conn, int $id, string $reason, int $actor): array
{
    $a = sa_get($conn, $id);
    if (!$a || in_array($a['status'], array_merge(SA_SIGNED, ['Cancelled']), true)) { return [false, 'A signed or cancelled agreement cannot be cancelled here.']; }
    if (mb_strlen(trim($reason)) < 5) { return [false, 'Give the reason.']; }
    $r = mb_substr(trim($reason), 0, 500);
    $s = mysqli_prepare($conn, "UPDATE sa_agreements SET status = 'Cancelled', cancel_reason = ?, updated_at = NOW() WHERE id = ?"); mysqli_stmt_bind_param($s, 'si', $r, $id); mysqli_stmt_execute($s);
    sa_log($conn, $id, $actor, (int) $a['customer_id'], 'cancelled', $r);
    return [true, 'Agreement cancelled.'];
}

/** Waiting agreements past their date become Expired (run on page loads). */
function sa_sweep(mysqli $conn): void
{
    $today = date('Y-m-d');
    foreach (sa_rows($conn, "SELECT id, customer_id, version FROM sa_agreements WHERE status IN ('" . implode("','", SA_AWAITING) . "') AND expires_at IS NOT NULL AND expires_at < '$today'") as $r) {
        mysqli_query($conn, "UPDATE sa_agreements SET status = 'Expired', updated_at = NOW() WHERE id = " . (int) $r['id']);
        sa_log($conn, (int) $r['id'], null, (int) $r['customer_id'], 'expired', 'Version ' . (int) $r['version'] . ' was not signed in time');
    }
}

function sa_notify_staff(mysqli $conn, array $a, string $title, string $msg): void
{
    try {
        require_once __DIR__ . '/notification_helper.php';
        $ids = array_unique(array_filter(array_merge([(int) $a['created_by']], array_map('intval', array_column(sa_rows($conn, "SELECT id FROM users WHERE is_active = 1 AND role IN ('Admin', 'Manager')"), 'id')))));
        foreach ($ids as $u) { notifyUser($conn, $u, $title, $msg); }
    } catch (Throwable $e) { error_log('sa_notify_staff: ' . $e->getMessage()); }
}

/** The signature record page added after a signed version (evidence of who signed, how and when). */
function sa_evidence_html(mysqli $conn, array $a, array $v): string
{
    $sigs = sa_rows($conn, 'SELECT s.*, u.names staff FROM sa_signatures s LEFT JOIN users u ON u.id = s.recorded_by WHERE s.agreement_id = ' . (int) $a['id'] . ' AND s.version = ' . (int) $v['version'] . " AND s.decision = 'Signed' ORDER BY s.id");
    if (!$sigs) { return ''; }
    $rows = '';
    foreach ($sigs as $s) {
        $info = $s['method'] === 'electronic'
            ? [['Method', 'Electronic signature in the RM Customer Portal (signed-in customer, typed full name, one-time code sent by SMS)'], ['Signed by', $s['signatory_name'] . ($s['signatory_role'] ? ' — ' . $s['signatory_role'] : '')],
               ['Customer', $a['customer_name'] . ' (RMC' . str_pad((string) (int) $a['customer_id'], 6, '0', STR_PAD_LEFT) . ')'], ['Code sent to', (string) $s['phone']], ['Signed on', date('d M Y H:i:s', strtotime($s['signed_on']))],
               ['IP address', (string) $s['ip']], ['Browser', (string) $s['user_agent']], ['Consent', (string) $s['note']]]
            : [['Method', 'Physical (handwritten) signature; signed copy scanned and recorded by RISE MOTIVE'], ['Signed by', $s['signatory_name'] . ($s['signatory_role'] ? ' — ' . $s['signatory_role'] : '')],
               ['Signed on', date('d M Y', strtotime($s['signed_on']))], ['Recorded by', (string) $s['staff'] . ' on ' . date('d M Y H:i', strtotime($s['created_at']))], ['Scanned copy SHA-256', (string) $s['file_sha256']]];
        $info[] = ['Document SHA-256 (version ' . (int) $v['version'] . ')', (string) $s['doc_sha256']];
        foreach ($info as $i) { $rows .= '<tr><td style="width:32%;color:#5B6275;padding:4px 6px;border-bottom:1px solid #E4E7EF;vertical-align:top">' . sa_e($i[0]) . '</td><td style="padding:4px 6px;border-bottom:1px solid #E4E7EF;word-break:break-all">' . sa_e($i[1]) . '</td></tr>'; }
    }
    return '<div style="font-family:\'DejaVu Sans\',sans-serif;font-size:10pt;color:#1E2333"><h3 style="color:#0B1A8C;margin:0 0 6px">Signature record — ' . sa_e($a['number']) . ', version ' . (int) $v['version'] . '</h3>'
        . '<p style="color:#5B6275;margin:0 0 10px">Kept by RISE MOTIVE with the agreement. The SHA-256 fingerprint identifies the exact text that was signed: any change to the document would change it.</p><table style="width:100%;border-collapse:collapse">' . $rows . '</table></div>';
}

/** PDF of a version (with its signature record when signed). */
function sa_pdf(mysqli $conn, array $a, array $v, bool $download = true): void
{
    $t = $v['template_id'] ? de_template($conn, (int) $v['template_id']) : null;
    $settings = $t['s'] ?? de_default_settings('service_agreement');
    $ev = sa_evidence_html($conn, $a, $v);
    $html = $v['html'];
    if ($ev !== '') { $html = str_replace('</body>', '<pagebreak />' . $ev . '</body>', $html); }
    de_pdf($settings, $html, $a['number'] . '-v' . (int) $v['version'] . ($ev !== '' ? '-signed' : ''), $download);
}

/** Called after a sale is saved: one agreement per sold service that needs one (generated at once when a template is active). Returns the numbers. */
function sa_on_sale(mysqli $conn, int $saleId, ?int $actor): array
{
    sa_ensure($conn);
    $sale = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, customer_id FROM sales WHERE id = $saleId"));
    if (!$sale || !(int) $sale['customer_id']) { return []; }
    $out = [];
    foreach (sa_rows($conn, "SELECT si.id, si.product_id FROM sale_items si JOIN sa_services s ON s.product_id = si.product_id AND s.required = 1 WHERE si.sale_id = $saleId") as $i) {
        if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM sa_agreements WHERE sale_id = $saleId AND product_id = " . (int) $i['product_id'] . " AND status <> 'Cancelled'"))) { continue; }
        $id = sa_create($conn, (int) $sale['customer_id'], (int) $i['product_id'], $saleId, (int) $i['id'], $actor, 'auto');
        [$ok] = sa_generate($conn, $id, $actor);
        $num = sa_get($conn, $id)['number'];
        if ($ok && sa_setting($conn, 'auto_send', '0') === '1') { sa_send($conn, $id, 'electronic', $actor); }
        $out[] = $num;
    }
    return $out;
}