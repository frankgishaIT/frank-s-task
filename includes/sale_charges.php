<?php
/**
 * NEW FILE: includes/sale_charges.php — OPTIONAL CHARGES AND TAX ON SALES (Task 11, Task 1.3, Task 1.4 for invoices).
 *
 * Charges   Management configures charge types (Sales → Charges): name, description, fixed amount or percentage, currency,
 *           the services / products it may apply to, what a percentage is calculated on, effective dates, whether it is
 *           taxable, whether employees may apply it, and — only by explicit decision — whether it is required.
 *           On a sale every charge is OPTIONAL: the employee ticks it, and sees the amount and the new total before saving.
 *           A charge is never added on its own unless its configuration says "required". The sale keeps a copy of each
 *           charge applied (name, rate, base, amount), so later changes to the configuration do not change past invoices.
 * VAT       Charged only when Tax Intelligence says RISE MOTIVE may charge it (VAT status "Registered" and an approved rule
 *           in force on the sale date): never otherwise. Treatments: VAT included in the prices, VAT added on top,
 *           zero-rated, exempt. Employees use the standard treatment (included); Admins and Managers may choose another.
 *           The taxable base is the price after discount plus the taxable charges.
 * Accounts  The charges and VAT are part of the sale total, so the payment, the balance, the receivable and the income
 *           records include them; the VAT amount is stored on the sale and counted by Tax Intelligence as tax collected.
 */
require_once __DIR__ . '/tax_helpers.php';

const SC_APPLIES = ['all' => 'Every sale', 'services' => 'Sales with services', 'products' => 'Sales with products', 'selected' => 'Selected services / products only'];
const SC_BASES = ['lines' => 'the value of the lines it applies to', 'net' => 'the sale total after discount'];
const SC_VAT_MODES = ['inclusive' => 'VAT included in the prices', 'exclusive' => 'VAT added on top of the prices', 'zero' => 'Zero-rated (0%)', 'exempt' => 'Exempt'];

function sc_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try { $ok = (bool) @mysqli_query($conn, 'SELECT 1 FROM sale_charges LIMIT 0'); } catch (Throwable $e) { $ok = false; }
    if (!$ok) {
        foreach ([
            "CREATE TABLE IF NOT EXISTS sale_charge_types (id INT(11) NOT NULL AUTO_INCREMENT, name VARCHAR(80) NOT NULL, description VARCHAR(255) NULL,
                method VARCHAR(10) NOT NULL DEFAULT 'fixed', amount DECIMAL(14,2) NULL, rate DECIMAL(7,3) NULL, currency VARCHAR(3) NOT NULL DEFAULT 'RWF',
                applies_to VARCHAR(10) NOT NULL DEFAULT 'all', product_ids VARCHAR(500) NULL, base VARCHAR(10) NOT NULL DEFAULT 'net',
                effective_from DATE NOT NULL, effective_to DATE NULL, taxable TINYINT(1) NOT NULL DEFAULT 1, employee_available TINYINT(1) NOT NULL DEFAULT 1,
                required TINYINT(1) NOT NULL DEFAULT 0, required_reason VARCHAR(255) NULL, status VARCHAR(10) NOT NULL DEFAULT 'Active', sort_order INT NOT NULL DEFAULT 0,
                created_by INT(11) NULL, created_at DATETIME NOT NULL, updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS sale_charges (id INT(11) NOT NULL AUTO_INCREMENT, sale_id INT(11) NOT NULL, charge_type_id INT(11) NULL, name VARCHAR(80) NOT NULL,
                method VARCHAR(10) NOT NULL, rate DECIMAL(7,3) NULL, base_amount DECIMAL(14,2) NULL, amount DECIMAL(14,2) NOT NULL, taxable TINYINT(1) NOT NULL DEFAULT 1,
                required TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY sale (sale_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ] as $q) { try { mysqli_query($conn, $q); } catch (Throwable $e) { error_log('sc_ensure: ' . $e->getMessage()); } }
    }
    foreach (['charges_total' => 'DECIMAL(14,2) NOT NULL DEFAULT 0', 'vat_mode' => 'VARCHAR(10) NULL', 'vat_rate' => 'DECIMAL(7,3) NULL', 'vat_amount' => 'DECIMAL(14,2) NULL', 'taxable_base' => 'DECIMAL(14,2) NULL', 'vat_note' => 'VARCHAR(255) NULL'] as $c => $def) {
        try { $has = (bool) @mysqli_query($conn, "SELECT `$c` FROM sales LIMIT 0"); } catch (Throwable $e) { $has = false; }
        if (!$has) { try { mysqli_query($conn, "ALTER TABLE sales ADD COLUMN `$c` $def"); } catch (Throwable $e) { error_log('sc_ensure sales.' . $c . ': ' . $e->getMessage()); } }
    }
}

function sc_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

/** Charge types that can be used on a sale of that date by that role. */
function sc_types(mysqli $conn, string $date, string $role): array
{
    sc_ensure($conn);
    $s = mysqli_prepare($conn, "SELECT * FROM sale_charge_types WHERE status = 'Active' AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?) ORDER BY sort_order, name");
    mysqli_stmt_bind_param($s, 'ss', $date, $date); mysqli_stmt_execute($s);
    $out = [];
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($s), MYSQLI_ASSOC) as $t) {
        if (!(int) $t['employee_available'] && !in_array($role, ['Admin', 'Manager'], true) && !(int) $t['required']) { continue; }
        $out[(int) $t['id']] = $t;
    }
    return $out;
}

/** The value a charge is calculated on, from the sale lines ([item_type, product_id, line_total] each). */
function sc_base(array $t, array $lines, float $discount, float $subtotal): float
{
    if ($t['base'] === 'net' && $t['applies_to'] === 'all') { return max(0, $subtotal - $discount); }
    $ids = array_filter(array_map('intval', explode(',', (string) $t['product_ids'])));
    $sum = 0.0;
    foreach ($lines as $l) {
        $isService = ($l['item_type'] ?? '') === 'Service';
        $ok = $t['applies_to'] === 'all' || ($t['applies_to'] === 'services' && $isService) || ($t['applies_to'] === 'products' && !$isService)
            || ($t['applies_to'] === 'selected' && in_array((int) ($l['product_id'] ?? 0), $ids, true));
        if ($ok) { $sum += (float) $l['line_total']; }
    }
    if ($t['base'] === 'net' && $subtotal > 0) { $sum = $sum * max(0, $subtotal - $discount) / $subtotal; }   // the discount is shared out
    return round($sum, 2);
}

/** Does the charge concern this sale at all (has a matching line)? */
function sc_concerns(array $t, array $lines): bool
{
    if ($t['applies_to'] === 'all') { return true; }
    $ids = array_filter(array_map('intval', explode(',', (string) $t['product_ids'])));
    foreach ($lines as $l) {
        $isService = ($l['item_type'] ?? '') === 'Service';
        if (($t['applies_to'] === 'services' && $isService) || ($t['applies_to'] === 'products' && !$isService) || ($t['applies_to'] === 'selected' && in_array((int) ($l['product_id'] ?? 0), $ids, true))) { return true; }
    }
    return false;
}

function sc_amount(array $t, float $base): float
{
    return $t['method'] === 'percent' ? round($base * (float) $t['rate'] / 100, 2) : round((float) $t['amount'], 2);
}

/** What VAT may be done on a sale of this date: [allowed, why not, rule]. */
function sc_vat_allowed(mysqli $conn, string $date): array
{
    try { return tax_may_charge($conn, 'VAT', $date); } catch (Throwable $e) { return [false, 'Tax Intelligence is not available.', null]; }
}

/**
 * Everything the sale total depends on. $chosen = ids the employee ticked; $vatMode = treatment asked (null = standard).
 * Returns ['charges' => [...], 'charges_total', 'taxable_base', 'vat_mode', 'vat_rate', 'vat_amount', 'vat_note', 'total', 'error'].
 */
function sc_compute(mysqli $conn, array $lines, float $subtotal, float $discount, array $chosen, ?string $vatMode, string $date, string $role): array
{
    $types = sc_types($conn, $date, $role);
    $charges = []; $err = null;
    foreach ($chosen as $cid) { if (!isset($types[(int) $cid])) { $err = 'A charge you selected is not available any more. Check the charges again.'; } }
    foreach ($types as $id => $t) {
        if (!sc_concerns($t, $lines)) { continue; }
        $apply = (int) $t['required'] || in_array($id, array_map('intval', $chosen), true);
        if (!$apply) { continue; }
        $base = sc_base($t, $lines, $discount, $subtotal);
        $charges[] = ['type_id' => $id, 'name' => $t['name'], 'method' => $t['method'], 'rate' => $t['method'] === 'percent' ? (float) $t['rate'] : null, 'base' => $base,
            'amount' => sc_amount($t, $base), 'taxable' => (int) $t['taxable'], 'required' => (int) $t['required']];
    }
    $chargesTotal = round(array_sum(array_column($charges, 'amount')), 2);
    $taxable = round(max(0, $subtotal - $discount) + array_sum(array_map(function ($c) { return $c['taxable'] ? $c['amount'] : 0; }, $charges)), 2);
    [$ok, $why, $rule] = sc_vat_allowed($conn, $date);
    $mode = null; $rate = null; $vat = null; $note = null;
    if ($ok) {
        $mode = isset(SC_VAT_MODES[$vatMode ?? '']) ? $vatMode : 'inclusive';
        if ($mode !== 'inclusive' && !in_array($role, ['Admin', 'Manager'], true)) { $mode = 'inclusive'; $note = 'Standard treatment applied (only Admins and Managers choose another).'; }
        $rate = (float) $rule['rate'];
        $vat = $mode === 'inclusive' ? round($taxable * $rate / (100 + $rate), 2) : ($mode === 'exclusive' ? round($taxable * $rate / 100, 2) : 0.0);
        if (in_array($mode, ['zero', 'exempt'], true)) { $rate = 0.0; }
    } else {
        $note = $why;
    }
    $total = round(max(0, $subtotal - $discount) + $chargesTotal + ($mode === 'exclusive' ? $vat : 0), 2);
    return ['charges' => $charges, 'charges_total' => $chargesTotal, 'taxable_base' => $taxable, 'vat_mode' => $mode, 'vat_rate' => $rate, 'vat_amount' => $vat, 'vat_note' => $note, 'total' => $total, 'error' => $err];
}

/** Saves the charges and the VAT of a sale (inside the sale's transaction). */
function sc_save(mysqli $conn, int $saleId, array $calc): void
{
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'INSERT INTO sale_charges (sale_id, charge_type_id, name, method, rate, base_amount, amount, taxable, required, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($calc['charges'] as $c) {
        mysqli_stmt_bind_param($s, 'iissdddiis', $saleId, $c['type_id'], $c['name'], $c['method'], $c['rate'], $c['base'], $c['amount'], $c['taxable'], $c['required'], $now);
        mysqli_stmt_execute($s);
    }
    $u = mysqli_prepare($conn, 'UPDATE sales SET charges_total = ?, vat_mode = ?, vat_rate = ?, vat_amount = ?, taxable_base = ?, vat_note = ? WHERE id = ?');
    $ct = $calc['charges_total']; $m = $calc['vat_mode']; $r = $calc['vat_rate']; $v = $calc['vat_amount']; $tb = $calc['taxable_base']; $n = $calc['vat_note'];
    mysqli_stmt_bind_param($u, 'dsdddsi', $ct, $m, $r, $v, $tb, $n, $saleId); mysqli_stmt_execute($u);
}

/** Charges and VAT of a saved sale, for invoices and receipts. */
function sc_for_sale(mysqli $conn, int $saleId): array
{
    sc_ensure($conn);
    $s = mysqli_prepare($conn, 'SELECT * FROM sale_charges WHERE sale_id = ? ORDER BY id'); mysqli_stmt_bind_param($s, 'i', $saleId); mysqli_stmt_execute($s);
    $charges = mysqli_fetch_all(mysqli_stmt_get_result($s), MYSQLI_ASSOC);
    $v = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT charges_total, vat_mode, vat_rate, vat_amount, taxable_base, vat_note FROM sales WHERE id = ' . (int) $saleId)) ?: [];
    return ['charges' => $charges] + $v;
}

/** The invoice rows: charges, then VAT. [[label, amount], …] */
function sc_invoice_rows(array $sc): array
{
    $rows = [];
    foreach ($sc['charges'] ?? [] as $c) {
        $rows[] = [$c['name'] . ($c['method'] === 'percent' ? ' (' . rtrim(rtrim(number_format((float) $c['rate'], 3), '0'), '.') . '%)' : ''), (float) $c['amount']];
    }
    if (!empty($sc['vat_mode'])) {
        $r = rtrim(rtrim(number_format((float) $sc['vat_rate'], 3), '0'), '.');
        $label = ['inclusive' => 'VAT ' . $r . '% (included in the prices)', 'exclusive' => 'VAT ' . $r . '%', 'zero' => 'VAT zero-rated (0%)', 'exempt' => 'VAT exempt'][$sc['vat_mode']] ?? 'VAT';
        $rows[] = [$label, (float) $sc['vat_amount'], $sc['vat_mode'] === 'inclusive'];
    }
    return $rows;
}

/** The "Additional charges and tax" block of the sale form (rows filled by the page's script). */
function sc_form(mysqli $conn, string $date, string $role, array $post): string
{
    $types = sc_types($conn, $date, $role);
    [$ok, $why, $rule] = sc_vat_allowed($conn, $date);
    $chosen = array_map('intval', (array) ($post['charge'] ?? []));
    $vm = (string) ($post['vat_mode'] ?? 'inclusive');
    $canChoose = in_array($role, ['Admin', 'Manager'], true);
    ob_start(); ?>
<div class="card border-0 mb-3" style="background:#FAFBFD"><div class="card-body p-2 px-3">
    <div class="small fw-semibold mb-1">Additional charges and tax <span class="text-muted fw-normal">· tick only what applies to this sale; the total updates before you save</span></div>
    <table class="table table-sm mb-1 small" data-no-export id="scTable">
        <tr class="text-muted"><th>Charge</th><th class="text-center" style="width:70px">Apply?</th><th class="text-end" style="width:130px">Amount (RWF)</th></tr>
        <?php foreach ($types as $id => $t) { $req = (int) $t['required']; ?>
        <tr class="sc-row" data-id="<?= $id; ?>" data-method="<?= sc_e($t['method']); ?>" data-amount="<?= (float) $t['amount']; ?>" data-rate="<?= (float) $t['rate']; ?>" data-applies="<?= sc_e($t['applies_to']); ?>" data-ids="<?= sc_e($t['product_ids']); ?>" data-base="<?= sc_e($t['base']); ?>" data-taxable="<?= (int) $t['taxable']; ?>">
            <td><?= sc_e($t['name']); ?> <span class="text-muted"><?= $t['method'] === 'percent' ? rtrim(rtrim(number_format((float) $t['rate'], 3), '0'), '.') . '%' : ''; ?><?= $t['description'] ? ' · ' . sc_e($t['description']) : ''; ?><?= $req ? ' · <strong>required</strong>' . ($t['required_reason'] ? ': ' . sc_e($t['required_reason']) : '') : ''; ?></span><div class="sc-na text-muted" style="display:none;font-size:11px">does not concern the lines of this sale</div></td>
            <td class="text-center"><input type="checkbox" name="charge[]" value="<?= $id; ?>" class="form-check-input sc-chk" <?= $req || in_array($id, $chosen, true) ? 'checked' : ''; ?> <?= $req ? 'disabled' : ''; ?>><?= $req ? '<input type="hidden" name="charge[]" value="' . $id . '">' : ''; ?></td>
            <td class="text-end sc-amt">0.00</td></tr>
        <?php } ?>
        <tr><td>VAT <?php if ($ok) { ?><span class="text-muted"><?= sc_e(rtrim(rtrim(number_format((float) $rule['rate'], 3), '0'), '.')); ?>% · according to the tax rules</span><?php } ?></td>
            <td class="text-center" colspan="1"><?php if ($ok && $canChoose) { ?><select name="vat_mode" id="scVatMode" class="form-select form-select-sm py-0" style="min-width:150px"><?php foreach (SC_VAT_MODES as $k => $l) { ?><option value="<?= $k; ?>" <?= $vm === $k ? 'selected' : ''; ?>><?= sc_e($l); ?></option><?php } ?></select><?php } elseif ($ok) { ?><input type="hidden" name="vat_mode" id="scVatMode" value="inclusive"><span class="text-muted">included</span><?php } else { ?><span class="text-muted">—</span><?php } ?></td>
            <td class="text-end" id="scVat"><?= $ok ? '0.00' : '0.00'; ?></td></tr>
    </table>
    <?php if (!$ok) { ?><div class="text-muted" style="font-size:11.5px"><i class="bi bi-info-circle"></i> No VAT is charged: <?= sc_e($why); ?></div><?php } ?>
    <?php if (!$types) { ?><div class="text-muted" style="font-size:11.5px">No optional charge is configured<?= $canChoose ? ' (Sales → Charges)' : ''; ?>.</div><?php } ?>
</div></div>
<script>window.SC_VAT = <?= json_encode($ok ? ['rate' => (float) $rule['rate']] : null); ?>;</script>
<?php
    return (string) ob_get_clean();
}