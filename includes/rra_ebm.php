<?php
/**
 * NEW FILE: includes/rra_ebm.php — RRA ELECTRONIC INVOICING (EIS / EBM) GROUNDWORK (Task 1.6).
 *
 * What it does now
 *  - Keeps a register of every sale that must be declared to RRA (rra_invoices) with its status: Pending → Sent →
 *    Accepted / Rejected, or Failed (network) and retried. Cancelled sales that were accepted get a refund (credit note)
 *    queued against the original receipt. Every request and answer is logged (rra_log).
 *  - Builds the invoice in the shape of RRA's EBM VSDC interface (field names tin, bhfId, invcNo, rcptTyCd, taxTyCd A–D,
 *    itemList …): seller TIN and branch, buyer TIN, items with their RRA item and classification codes, quantities,
 *    prices, discounts, tax type, taxable amounts and tax per line and per tax type, and totals that match the sale.
 *  - Checks before sending that the required information is there and that the totals agree with the sale.
 *  - Shows on the invoice the RRA receipt details once accepted (receipt number, SDC ID, MRC, signature, internal data, QR).
 *
 * Modes (Tax Intelligence → RRA EBM → Settings)
 *  - off         default: nothing is queued or sent.
 *  - simulation  everything runs except the call to RRA; the answer is invented and marked TEST — never a fiscal receipt.
 *  - vsdc        sends to the VSDC address configured (RRA-certified device / virtual SDC). The field names follow the VSDC
 *                specification as we know it; they MUST be confirmed against the specification RRA gives with the
 *                credentials, and tested in RRA's test environment, before this mode is used for real sales.
 * No password or key is stored here: the VSDC authenticates the device by TIN, branch and device serial number.
 */
require_once __DIR__ . '/tax_helpers.php';
require_once __DIR__ . '/sale_charges.php';

const RRA_MODES = ['off' => 'Off — nothing is sent', 'simulation' => 'Simulation — test everything, nothing goes to RRA', 'vsdc' => 'Live — send to the RRA VSDC'];
const RRA_STATUSES = ['Pending', 'Sent', 'Accepted', 'Rejected', 'Failed', 'Cancelled'];
const RRA_TAX_TYPES = ['A' => ['Exempt', 0.0], 'B' => ['VAT 18%', 18.0], 'C' => ['Zero-rated', 0.0], 'D' => ['Not subject to VAT', 0.0]];
const RRA_PAYMENT_CODES = ['Cash' => '01', 'Credit' => '02', 'Cash/Credit' => '03', 'Bank' => '04', 'Debit & credit card' => '05', 'Mobile Money' => '06', 'Other' => '07'];
const RRA_MAX_ATTEMPTS = 6;

function rra_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function rra_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM rra_log LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if (!$ok) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS rra_settings (k VARCHAR(40) NOT NULL, v VARCHAR(500) NULL, updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS rra_invoices (id INT(11) NOT NULL AUTO_INCREMENT, sale_id INT(11) NOT NULL, receipt_type CHAR(1) NOT NULL DEFAULT 'S', invoice_no INT(11) NOT NULL,
                original_id INT(11) NULL, mode VARCHAR(12) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'Pending', buyer_tin VARCHAR(20) NULL, total DECIMAL(14,2) NOT NULL DEFAULT 0, tax DECIMAL(14,2) NOT NULL DEFAULT 0,
                attempts INT NOT NULL DEFAULT 0, next_try_at DATETIME NULL, last_error VARCHAR(500) NULL, payload MEDIUMTEXT NULL, response MEDIUMTEXT NULL,
                rcpt_no VARCHAR(40) NULL, tot_rcpt_no VARCHAR(40) NULL, sdc_id VARCHAR(40) NULL, mrc_no VARCHAR(40) NULL, rcpt_sign VARCHAR(120) NULL, intrl_data VARCHAR(200) NULL, rcpt_date VARCHAR(20) NULL,
                created_by INT(11) NULL, created_at DATETIME NOT NULL, sent_at DATETIME NULL, answered_at DATETIME NULL, PRIMARY KEY (id), KEY sale (sale_id), KEY st (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS rra_log (id INT(11) NOT NULL AUTO_INCREMENT, invoice_id INT(11) NULL, action VARCHAR(30) NOT NULL, details VARCHAR(1000) NULL, http_code INT NULL, user_id INT(11) NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY inv (invoice_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ] as $q) { try { mysqli_query($conn, $q); } catch (Throwable $e) { error_log('rra_ensure: ' . $e->getMessage()); } }
    }
    foreach (['rra_item_code' => 'VARCHAR(40) NULL', 'rra_class_code' => 'VARCHAR(20) NULL', 'rra_qty_unit' => 'VARCHAR(10) NULL', 'rra_pkg_unit' => 'VARCHAR(10) NULL'] as $c => $def) {
        try { $has = (bool) @mysqli_query($conn, "SELECT `$c` FROM products LIMIT 0"); } catch (Throwable $e) { $has = false; }
        if (!$has) { try { mysqli_query($conn, "ALTER TABLE products ADD COLUMN `$c` $def"); } catch (Throwable $e) { error_log('rra_ensure products.' . $c . ': ' . $e->getMessage()); } }
    }
}

function rra_settings(mysqli $conn): array
{
    rra_ensure($conn);
    $d = ['mode' => 'off', 'tin' => '', 'bhf_id' => '00', 'device_serial' => '', 'vsdc_url' => '', 'company_name' => 'RISE MOTIVE Ltd', 'start_date' => '', 'auto_send' => '1',
          'charge_item_code' => '', 'charge_class_code' => '', 'default_qty_unit' => 'U', 'default_pkg_unit' => 'NT', 'timeout' => '20'];
    $r = @mysqli_query($conn, 'SELECT k, v FROM rra_settings');
    if ($r) { foreach (mysqli_fetch_all($r, MYSQLI_ASSOC) as $x) { if (array_key_exists($x['k'], $d)) { $d[$x['k']] = (string) $x['v']; } } }
    return $d;
}

function rra_save_settings(mysqli $conn, array $new, int $uid): array
{
    $old = rra_settings($conn); $now = date('Y-m-d H:i:s'); $changes = [];
    foreach ($new as $k => $v) {
        if (!array_key_exists($k, $old) || (string) $old[$k] === (string) $v) { continue; }
        mysqli_query($conn, "DELETE FROM rra_settings WHERE k = '" . mysqli_real_escape_string($conn, $k) . "'");
        $s = mysqli_prepare($conn, 'INSERT INTO rra_settings (k, v, updated_by, updated_at) VALUES (?, ?, ?, ?)'); $vv = (string) $v;
        mysqli_stmt_bind_param($s, 'ssis', $k, $vv, $uid, $now); mysqli_stmt_execute($s);
        $changes[] = $k . ': ' . ($old[$k] === '' ? '—' : $old[$k]) . ' → ' . ($vv === '' ? '—' : $vv);
    }
    if ($changes) { rra_log($conn, null, 'settings', implode('; ', $changes), null, $uid); }
    return $changes;
}

function rra_log(mysqli $conn, ?int $invId, string $action, string $details, ?int $http, ?int $uid): void
{
    $now = date('Y-m-d H:i:s'); $d = mb_substr($details, 0, 1000);
    $s = mysqli_prepare($conn, 'INSERT INTO rra_log (invoice_id, action, details, http_code, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'issiis', $invId, $action, $d, $http, $uid, $now); mysqli_stmt_execute($s);
}

/** RRA tax type of a sale, from the VAT recorded on it (batch 21). */
function rra_tax_type(?string $vatMode): string
{
    return ['inclusive' => 'B', 'exclusive' => 'B', 'zero' => 'C', 'exempt' => 'A'][(string) $vatMode] ?? 'D';
}

/** Next invoice number (RRA requires a continuous sequence per branch). */
function rra_next_no(mysqli $conn): int
{
    $r = mysqli_fetch_row(mysqli_query($conn, 'SELECT MAX(invoice_no) FROM rra_invoices'));
    return (int) ($r[0] ?? 0) + 1;
}

/** Queues a sale (S) or the refund of an accepted receipt (R). Returns the register id (existing one if already queued). */
function rra_queue(mysqli $conn, int $saleId, string $type = 'S', ?int $uid = null, ?string $buyerTin = null): ?int
{
    rra_ensure($conn);
    $set = rra_settings($conn);
    if ($set['mode'] === 'off') { return null; }
    $s = mysqli_prepare($conn, "SELECT id FROM rra_invoices WHERE sale_id = ? AND receipt_type = ? AND status <> 'Cancelled' LIMIT 1");
    mysqli_stmt_bind_param($s, 'is', $saleId, $type); mysqli_stmt_execute($s);
    if ($x = mysqli_fetch_assoc(mysqli_stmt_get_result($s))) { return (int) $x['id']; }
    $orig = null;
    if ($type === 'R') {
        $o = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, buyer_tin FROM rra_invoices WHERE sale_id = " . (int) $saleId . " AND receipt_type = 'S' AND status = 'Accepted' ORDER BY id DESC LIMIT 1"));
        if (!$o) { return null; }
        $orig = (int) $o['id']; $buyerTin = $buyerTin ?? $o['buyer_tin'];
    }
    $no = rra_next_no($conn); $now = date('Y-m-d H:i:s'); $mode = $set['mode'];
    $i = mysqli_prepare($conn, "INSERT INTO rra_invoices (sale_id, receipt_type, invoice_no, original_id, mode, status, buyer_tin, created_by, created_at) VALUES (?, ?, ?, ?, ?, 'Pending', ?, ?, ?)");
    mysqli_stmt_bind_param($i, 'isiissis', $saleId, $type, $no, $orig, $mode, $buyerTin, $uid, $now); mysqli_stmt_execute($i);
    $id = (int) mysqli_insert_id($conn);
    rra_log($conn, $id, 'queued', ($type === 'R' ? 'Refund (credit note) of sale #' : 'Sale #') . $saleId . ' queued as invoice ' . $no . ' (' . $mode . ')', null, $uid);
    return $id;
}

/** The sale and its lines, charges and VAT, as one array. */
function rra_sale(mysqli $conn, int $saleId): ?array
{
    $s = mysqli_prepare($conn, 'SELECT s.*, c.name AS customer_name, u.names AS recorded_by_name FROM sales s LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN users u ON u.id = s.recorded_by WHERE s.id = ?');
    mysqli_stmt_bind_param($s, 'i', $saleId); mysqli_stmt_execute($s);
    $sale = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
    if (!$sale) { return null; }
    $s = mysqli_prepare($conn, 'SELECT si.*, p.product_name, p.rra_item_code, p.rra_class_code, p.rra_qty_unit, p.rra_pkg_unit FROM sale_items si LEFT JOIN products p ON p.id = si.product_id WHERE si.sale_id = ? ORDER BY si.id');
    mysqli_stmt_bind_param($s, 'i', $saleId); mysqli_stmt_execute($s);
    $sale['items'] = mysqli_fetch_all(mysqli_stmt_get_result($s), MYSQLI_ASSOC);
    $sale['sc'] = sc_for_sale($conn, $saleId);
    return $sale;
}

/**
 * Builds the VSDC request for a register entry. Returns [payload, problems[]]. Amounts are VAT-inclusive (as RRA expects);
 * the discount is shared over the lines; taxable charges become lines of their own.
 */
function rra_build(mysqli $conn, array $inv): array
{
    $set = rra_settings($conn); $p = [];
    $sale = rra_sale($conn, (int) $inv['sale_id']);
    if (!$sale) { return [null, ['The sale no longer exists.']]; }
    if ($set['tin'] === '' || !preg_match('/^\d{9}$/', $set['tin'])) { $p[] = 'RISE MOTIVE\'s TIN (9 digits) is not set.'; }
    if ($set['bhf_id'] === '') { $p[] = 'The RRA branch code is not set.'; }
    if ($set['mode'] === 'vsdc' && $set['device_serial'] === '') { $p[] = 'The device serial number is not set.'; }
    if ($set['mode'] === 'vsdc' && !preg_match('#^https?://#', $set['vsdc_url'])) { $p[] = 'The VSDC address is not set.'; }
    if ($inv['buyer_tin'] && !preg_match('/^\d{9}$/', (string) $inv['buyer_tin'])) { $p[] = 'The buyer TIN must have 9 digits.'; }
    $tt = rra_tax_type($sale['sc']['vat_mode'] ?? null);
    $rate = RRA_TAX_TYPES[$tt][1];
    $exclusive = ($sale['sc']['vat_mode'] ?? '') === 'exclusive';
    $subtotal = (float) $sale['subtotal']; $disc = (float) $sale['discount_amount'];
    $share = $subtotal > 0 ? max(0, $subtotal - $disc) / $subtotal : 1;
    $items = []; $seq = 0; $byType = [];
    $add = function (array $l) use (&$items, &$seq, &$byType, $exclusive) {
        $tt = $l['tt']; $rate = RRA_TAX_TYPES[$tt][1];   // a charge that is not taxable is exempt (A) on a VAT sale
        $net = round($l['net'], 2);
        $tot = $tt === 'B' && $exclusive ? round($net * (1 + $rate / 100), 2) : $net;   // RRA prices are VAT-inclusive
        $tax = $tt === 'B' ? round($tot * $rate / (100 + $rate), 2) : 0.0;
        $f = $net > 0 ? $tot / $net : 1; $qty = max(0.001, (float) $l['qty']); $gross = round(($net + $l['dc']) * $f, 2); $prc = round($gross / $qty, 2);
        $items[] = ['itemSeq' => ++$seq, 'itemCd' => $l['code'], 'itemClsCd' => $l['cls'], 'itemNm' => mb_substr($l['name'], 0, 200), 'bcd' => null,
            'pkgUnitCd' => $l['pkg'], 'pkg' => $qty, 'qtyUnitCd' => $l['unit'], 'qty' => $qty, 'prc' => $prc, 'splyAmt' => $gross,
            'dcRt' => $l['dcRt'], 'dcAmt' => round($gross - $tot, 2), 'isrccCd' => null, 'isrccNm' => null, 'isrcRt' => null, 'isrcAmt' => null,
            'taxTyCd' => $tt, 'taxblAmt' => $tot, 'taxAmt' => $tax, 'totAmt' => $tot];
        $byType[$tt]['taxbl'] = ($byType[$tt]['taxbl'] ?? 0) + $tot; $byType[$tt]['tax'] = ($byType[$tt]['tax'] ?? 0) + $tax;
    };
    foreach ($sale['items'] as $it) {
        $lt = (float) $it['line_total'];
        $code = (string) ($it['rra_item_code'] ?? ''); $cls = (string) ($it['rra_class_code'] ?? '');
        $nm = (string) ($it['product_name'] ?: ($it['service_name'] ?? 'Item'));
        if ($code === '' || $cls === '') { $p[] = '"' . $nm . '" has no RRA item code / classification code (RRA EBM → Item codes).'; }
        $add(['net' => $lt * $share, 'qty' => (float) ($it['quantity'] ?? 1), 'code' => $code, 'cls' => $cls, 'name' => $nm,
            'unit' => $it['rra_qty_unit'] ?: $set['default_qty_unit'], 'pkg' => $it['rra_pkg_unit'] ?: $set['default_pkg_unit'],
            'dc' => $lt - $lt * $share, 'dcRt' => $subtotal > 0 ? round($disc / $subtotal * 100, 2) : 0, 'tt' => $tt]);
    }
    foreach ($sale['sc']['charges'] ?? [] as $c) {
        if ($set['charge_item_code'] === '' || $set['charge_class_code'] === '') { $p[] = 'Charges are on this sale but the RRA item code for charges is not set (Settings).'; }
        $add(['net' => (float) $c['amount'], 'qty' => 1, 'code' => $set['charge_item_code'], 'cls' => $set['charge_class_code'], 'name' => $c['name'],
            'unit' => $set['default_qty_unit'], 'pkg' => $set['default_pkg_unit'], 'dc' => 0, 'dcRt' => 0, 'tt' => $tt === 'B' && !(int) $c['taxable'] ? 'A' : $tt]);
    }
    $p = array_values(array_unique($p));
    $tot = round(array_sum(array_column($items, 'totAmt')), 2); $taxTot = round(array_sum(array_column($items, 'taxAmt')), 2);
    if (abs($tot - (float) $sale['total_amount']) > 1.0) { $p[] = 'The RRA total (' . number_format($tot, 2) . ') does not agree with the sale total (' . number_format((float) $sale['total_amount'], 2) . ').'; }
    if ($inv['receipt_type'] === 'S' && !in_array($sale['status'], ['Paid', 'Credit', 'Partially Paid'], true)) { $p[] = 'The sale is "' . $sale['status'] . '": only confirmed sales are declared.'; }
    $orig = null;
    if ($inv['receipt_type'] === 'R') { $orig = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT invoice_no, rcpt_no FROM rra_invoices WHERE id = ' . (int) $inv['original_id'])); }
    $dt = strtotime((string) ($sale['created_at'] ?? $sale['sale_date'])) ?: time();
    $payload = ['tin' => $set['tin'], 'bhfId' => $set['bhf_id'], 'invcNo' => (int) $inv['invoice_no'], 'orgInvcNo' => $orig ? (int) $orig['invoice_no'] : 0,
        'custTin' => $inv['buyer_tin'] ?: null, 'custNm' => mb_substr((string) ($sale['customer_name'] ?? ''), 0, 60) ?: null,
        'salesTyCd' => 'N', 'rcptTyCd' => $inv['receipt_type'], 'pmtTyCd' => RRA_PAYMENT_CODES[$sale['payment_method']] ?? '07', 'salesSttsCd' => '02',
        'cfmDt' => date('YmdHis', $dt), 'salesDt' => date('Ymd', strtotime((string) $sale['sale_date'])), 'stockRlsDt' => null, 'cnclReqDt' => null, 'cnclDt' => null, 'rfdDt' => $inv['receipt_type'] === 'R' ? date('YmdHis') : null, 'rfdRsnCd' => $inv['receipt_type'] === 'R' ? '06' : null,
        'totItemCnt' => count($items), 'totTaxblAmt' => $tot, 'totTaxAmt' => $taxTot, 'totAmt' => $tot, 'prchrAcptcYn' => 'N', 'remark' => 'Sale #' . $sale['id'],
        'regrId' => (string) $sale['recorded_by'], 'regrNm' => mb_substr((string) $sale['recorded_by_name'], 0, 60), 'modrId' => (string) $sale['recorded_by'], 'modrNm' => mb_substr((string) $sale['recorded_by_name'], 0, 60),
        'receipt' => ['custTin' => $inv['buyer_tin'] ?: null, 'custMblNo' => null, 'rptNo' => 1, 'trdeNm' => $set['company_name'], 'adrs' => null, 'topMsg' => $set['company_name'], 'btmMsg' => 'Thank you', 'prchrAcptcYn' => 'N'],
        'itemList' => $items];
    foreach (RRA_TAX_TYPES as $k => [$lbl, $r]) {
        $payload['taxblAmt' . $k] = round($byType[$k]['taxbl'] ?? 0, 2); $payload['taxRt' . $k] = $r; $payload['taxAmt' . $k] = round($byType[$k]['tax'] ?? 0, 2);
    }
    return [$payload, $p];
}

/** Sends one entry (or simulates). Returns [ok, message]. */
function rra_send(mysqli $conn, int $id, ?int $uid = null): array
{
    rra_ensure($conn);
    $inv = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM rra_invoices WHERE id = ' . (int) $id));
    if (!$inv) { return [false, 'Not found.']; }
    if (in_array($inv['status'], ['Accepted', 'Cancelled'], true)) { return [false, 'Already ' . strtolower($inv['status']) . '.']; }
    $set = rra_settings($conn);
    if ($set['mode'] === 'off') { return [false, 'The RRA integration is off.']; }
    [$payload, $problems] = rra_build($conn, $inv);
    $now = date('Y-m-d H:i:s'); $json = $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) : null;
    $tot = (float) ($payload['totAmt'] ?? 0); $tax = (float) ($payload['totTaxAmt'] ?? 0);
    if ($problems) {
        $err = implode(' ', $problems);
        $u = mysqli_prepare($conn, "UPDATE rra_invoices SET status = 'Pending', payload = ?, total = ?, tax = ?, last_error = ?, next_try_at = NULL WHERE id = ?");
        mysqli_stmt_bind_param($u, 'sddsi', $json, $tot, $tax, $err, $id); mysqli_stmt_execute($u);
        rra_log($conn, $id, 'check_failed', $err, null, $uid);
        return [false, 'Not sent — information missing: ' . $err];
    }
    $mode = $set['mode']; $http = null;
    if ($inv['mode'] !== $mode) { mysqli_query($conn, "UPDATE rra_invoices SET mode = '" . mysqli_real_escape_string($conn, $mode) . "' WHERE id = " . (int) $id); }
    if ($mode === 'simulation') {
        $n = (int) $inv['invoice_no'];
        $resp = ['resultCd' => '000', 'resultMsg' => 'SIMULATION — not sent to RRA', 'resultDt' => date('YmdHis'),
            'data' => ['rcptNo' => $n, 'intrlData' => 'TEST' . strtoupper(substr(sha1($json), 0, 22)), 'rcptSign' => 'TEST' . strtoupper(substr(sha1('s' . $json), 0, 12)),
                'totRcptNo' => $n, 'vsdcRcptPbctDate' => date('YmdHis'), 'sdcId' => 'SDC-TEST', 'mrcNo' => 'MRC-TEST']];
    } else {
        [$http, $body, $curlErr] = rra_http($set['vsdc_url'], '/trnsSales/saveSales', $json, (int) $set['timeout'], $set);
        $resp = $body !== null ? json_decode($body, true) : null;
        if ($resp === null) {
            $att = (int) $inv['attempts'] + 1; $next = date('Y-m-d H:i:s', time() + min(3600, 60 * (2 ** min(6, $att))));
            $err = 'No valid answer from the VSDC' . ($curlErr ? ': ' . $curlErr : '') . ($http ? ' (HTTP ' . $http . ')' : '') . '. Retried automatically' . ($att >= RRA_MAX_ATTEMPTS ? ' — maximum reached, send it again by hand.' : ' from ' . $next . '.');
            $st = 'Failed'; $nx = $att >= RRA_MAX_ATTEMPTS ? null : $next;
            $u = mysqli_prepare($conn, 'UPDATE rra_invoices SET status = ?, attempts = ?, next_try_at = ?, last_error = ?, payload = ?, total = ?, tax = ?, sent_at = ? WHERE id = ?');
            mysqli_stmt_bind_param($u, 'sisssddsi', $st, $att, $nx, $err, $json, $tot, $tax, $now, $id); mysqli_stmt_execute($u);
            rra_log($conn, $id, 'send_failed', $err, $http, $uid);
            return [false, $err];
        }
    }
    $ok = ($resp['resultCd'] ?? '') === '000'; $d = $resp['data'] ?? [];
    $st = $ok ? 'Accepted' : 'Rejected'; $err = $ok ? null : 'RRA answered ' . ($resp['resultCd'] ?? '?') . ': ' . ($resp['resultMsg'] ?? 'no message');
    $att = (int) $inv['attempts'] + 1; $respJson = json_encode($resp, JSON_UNESCAPED_UNICODE);
    $rn = isset($d['rcptNo']) ? (string) $d['rcptNo'] : null; $trn = isset($d['totRcptNo']) ? (string) $d['totRcptNo'] : null; $sdc = $d['sdcId'] ?? null; $mrc = $d['mrcNo'] ?? null;
    $sig = $d['rcptSign'] ?? null; $intr = $d['intrlData'] ?? null; $rdt = $d['vsdcRcptPbctDate'] ?? null;
    $u = mysqli_prepare($conn, 'UPDATE rra_invoices SET status = ?, attempts = ?, next_try_at = NULL, last_error = ?, payload = ?, response = ?, total = ?, tax = ?, rcpt_no = ?, tot_rcpt_no = ?, sdc_id = ?, mrc_no = ?, rcpt_sign = ?, intrl_data = ?, rcpt_date = ?, sent_at = ?, answered_at = ? WHERE id = ?');
    mysqli_stmt_bind_param($u, 'sisssddsssssssssi', $st, $att, $err, $json, $respJson, $tot, $tax, $rn, $trn, $sdc, $mrc, $sig, $intr, $rdt, $now, $now, $id); mysqli_stmt_execute($u);
    rra_log($conn, $id, $ok ? 'accepted' : 'rejected', $ok ? 'Receipt ' . $rn . ' (' . $mode . ')' : $err, $http, $uid);
    return [$ok, $ok ? ($mode === 'simulation' ? 'Simulated: accepted as TEST receipt ' . $rn . ' (nothing was sent to RRA).' : 'Accepted by RRA: receipt ' . $rn . '.') : $err];
}

/** POST JSON to the VSDC. [http code, body or null, error]. */
function rra_http(string $base, string $path, string $json, int $timeout, array $set): array
{
    if (!function_exists('curl_init')) {   // servers without cURL: PHP's own HTTP client
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'content' => $json, 'timeout' => max(5, $timeout), 'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\ntin: " . $set['tin'] . "\r\nbhfId: " . $set['bhf_id'] . "\r\ndvcSrlNo: " . $set['device_serial'] . "\r\n"]]);
        $body = @file_get_contents(rtrim($base, '/') . $path, false, $ctx);
        $code = null; foreach ($http_response_header ?? [] as $h) { if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) { $code = (int) $m[1]; } }
        return [$code, $body === false ? null : (string) $body, $body === false ? (error_get_last()['message'] ?? 'connection failed') : null];
    }
    $ch = curl_init(rtrim($base, '/') . $path);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => max(5, $timeout), CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'tin: ' . $set['tin'], 'bhfId: ' . $set['bhf_id'], 'dvcSrlNo: ' . $set['device_serial']]]);
    $body = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    return [$code ?: null, $body === false ? null : (string) $body, $err ?: null];
}

/** Queues new confirmed sales since the start date, refunds for cancelled accepted sales, and sends what is due. */
function rra_sweep(mysqli $conn, bool $force = false, int $limit = 15): array
{
    rra_ensure($conn);
    $set = rra_settings($conn);
    if ($set['mode'] === 'off') { return ['queued' => 0, 'sent' => 0]; }
    $flag = sys_get_temp_dir() . '/rm_rra_sweep_' . md5(__DIR__);
    if (!$force && is_file($flag) && filemtime($flag) > time() - 300) { return ['queued' => 0, 'sent' => 0]; }
    @touch($flag);
    $start = $set['start_date'] !== '' ? $set['start_date'] : date('Y-m-d');
    $q = 0; $sent = 0;
    $s = mysqli_prepare($conn, "SELECT s.id FROM sales s WHERE s.sale_date >= ? AND s.status IN ('Paid', 'Credit', 'Partially Paid') AND NOT EXISTS (SELECT 1 FROM rra_invoices r WHERE r.sale_id = s.id AND r.receipt_type = 'S') ORDER BY s.id LIMIT 200");
    mysqli_stmt_bind_param($s, 's', $start); mysqli_stmt_execute($s);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($s), MYSQLI_ASSOC) as $x) { if (rra_queue($conn, (int) $x['id'])) { $q++; } }
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT r.sale_id FROM rra_invoices r JOIN sales s ON s.id = r.sale_id WHERE r.receipt_type = 'S' AND r.status = 'Accepted' AND s.status = 'Cancelled' AND NOT EXISTS (SELECT 1 FROM rra_invoices x WHERE x.sale_id = r.sale_id AND x.receipt_type = 'R')"), MYSQLI_ASSOC) as $x) {
        if (rra_queue($conn, (int) $x['sale_id'], 'R')) { $q++; }
    }
    // a pending sale cancelled before it was declared is simply not declared
    mysqli_query($conn, "UPDATE rra_invoices SET status = 'Cancelled', last_error = 'Sale cancelled before it was declared' WHERE receipt_type = 'S' AND status IN ('Pending', 'Failed') AND sale_id IN (SELECT id FROM sales WHERE status = 'Cancelled')");
    if ($set['auto_send'] === '1') {
        $now = date('Y-m-d H:i:s');
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id FROM rra_invoices WHERE status = 'Pending' OR (status = 'Failed' AND next_try_at IS NOT NULL AND next_try_at <= '" . $now . "') ORDER BY invoice_no LIMIT " . (int) $limit), MYSQLI_ASSOC) as $x) {
            [$ok] = rra_send($conn, (int) $x['id']); if ($ok) { $sent++; }
        }
    }
    return ['queued' => $q, 'sent' => $sent];
}

/** For the invoice: the accepted receipt of a sale (or the reason there is none). */
function rra_for_sale(mysqli $conn, int $saleId): ?array
{
    rra_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM rra_invoices WHERE sale_id = " . (int) $saleId . " AND receipt_type = 'S' AND status <> 'Cancelled' ORDER BY id DESC LIMIT 1"));
    return $r ?: null;
}

/** QR text of an accepted receipt (date, time, SDC ID, receipt numbers, internal data, signature). */
function rra_qr_text(array $r): string
{
    $dt = (string) $r['rcpt_date'];
    return substr($dt, 6, 2) . substr($dt, 4, 2) . substr($dt, 0, 4) . '#' . substr($dt, 8, 6) . '#' . $r['sdc_id'] . '#' . $r['rcpt_no'] . '/' . $r['tot_rcpt_no'] . '#' . $r['intrl_data'] . '#' . $r['rcpt_sign'];
}

function rra_pill(string $st): string
{
    $c = ['Pending' => '#B54708', 'Sent' => '#0B5CAD', 'Accepted' => '#0A7A4B', 'Rejected' => '#B42318', 'Failed' => '#B42318', 'Cancelled' => '#6B7280'][$st] ?? '#6B7280';
    return '<span class="tx-pill" style="background:' . $c . '1A;color:' . $c . '">' . rra_e($st) . '</span>';
}