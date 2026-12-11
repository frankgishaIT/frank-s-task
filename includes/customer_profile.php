<?php
/**
 * NEW FILE: includes/customer_profile.php — CUSTOMER PROFILE (Task 6): country-aware registration, identification,
 * photograph. Used by Customers → Add / Edit / Profile, the analytics and the reports.
 *
 *   Country       mandatory. Existing customers (no country recorded) are Rwandan: nothing about them changes.
 *   Type          CHANGED (Task 2, spec 19): Individual or Corporate. Corporate: Company Name required (it is the name shown
 *                 everywhere), TIN and Company Representative optional. Individuals keep First / Last Name.
 *   Rwanda        CHANGED (Task 2, spec 19): District -> Sector -> Cell -> Village drop-down lists from the official divisions
 *                 (includes/rwanda_locations_data.php). Spec 20: Province, District, Sector required; Cell, Village optional. Every
 *                 value is checked on the server; a value recorded earlier that is not in the list is kept as it was.
 *                 Phone: a 10-digit mobile number starting with 07 (as before, so SMS keeps working).
 *   Other country State / Region mandatory (suggestions for neighbouring countries, any name accepted), City optional;
 *                 phone in that country's format, stored internationally (+254712345678). Cell / Village hidden.
 *   Identification National ID, passport number, passport copy: all optional, for any customer.
 *   Photograph    optional; shown on the profile, in customer cards and in Best Customer displays.
 *   Privacy       ID numbers and the passport copy are never shown in lists or tables. Only staff with
 *                 "Customers: See ID numbers and passport copies" (customers.identity; Admins and Managers by default)
 *                 see them on the profile; every opening of a passport copy is logged.
 * Files are stored in the database (includes/evidence_store.php), like other uploaded documents.
 */
require_once __DIR__ . '/evidence_store.php';

/** iso => [name, dialling code, shortest and longest national number (without the leading 0)] */
const CP_COUNTRIES = [
    'RW' => ['Rwanda', '250', 9, 9],
    'BI' => ['Burundi', '257', 8, 8], 'CD' => ['DR Congo', '243', 9, 9], 'KE' => ['Kenya', '254', 9, 9], 'SS' => ['South Sudan', '211', 9, 9],
    'TZ' => ['Tanzania', '255', 9, 9], 'UG' => ['Uganda', '256', 9, 9],
    'DZ' => ['Algeria', '213', 9, 9], 'AO' => ['Angola', '244', 9, 9], 'BJ' => ['Benin', '229', 8, 10], 'BW' => ['Botswana', '267', 7, 8],
    'BF' => ['Burkina Faso', '226', 8, 8], 'CM' => ['Cameroon', '237', 9, 9], 'CV' => ['Cape Verde', '238', 7, 7], 'CF' => ['Central African Republic', '236', 8, 8],
    'TD' => ['Chad', '235', 8, 8], 'KM' => ['Comoros', '269', 7, 7], 'CG' => ['Congo (Brazzaville)', '242', 9, 9], 'CI' => ["Côte d'Ivoire", '225', 10, 10],
    'DJ' => ['Djibouti', '253', 8, 8], 'EG' => ['Egypt', '20', 10, 10], 'GQ' => ['Equatorial Guinea', '240', 9, 9], 'ER' => ['Eritrea', '291', 7, 7],
    'SZ' => ['Eswatini', '268', 8, 8], 'ET' => ['Ethiopia', '251', 9, 9], 'GA' => ['Gabon', '241', 7, 8], 'GM' => ['Gambia', '220', 7, 7],
    'GH' => ['Ghana', '233', 9, 9], 'GN' => ['Guinea', '224', 9, 9], 'GW' => ['Guinea-Bissau', '245', 7, 9], 'LS' => ['Lesotho', '266', 8, 8],
    'LR' => ['Liberia', '231', 7, 9], 'LY' => ['Libya', '218', 9, 9], 'MG' => ['Madagascar', '261', 9, 9], 'MW' => ['Malawi', '265', 9, 9],
    'ML' => ['Mali', '223', 8, 8], 'MR' => ['Mauritania', '222', 8, 8], 'MU' => ['Mauritius', '230', 7, 8], 'MA' => ['Morocco', '212', 9, 9],
    'MZ' => ['Mozambique', '258', 9, 9], 'NA' => ['Namibia', '264', 9, 9], 'NE' => ['Niger', '227', 8, 8], 'NG' => ['Nigeria', '234', 10, 10],
    'ST' => ['São Tomé and Príncipe', '239', 7, 7], 'SN' => ['Senegal', '221', 9, 9], 'SC' => ['Seychelles', '248', 7, 7], 'SL' => ['Sierra Leone', '232', 8, 8],
    'SO' => ['Somalia', '252', 8, 9], 'ZA' => ['South Africa', '27', 9, 9], 'SD' => ['Sudan', '249', 9, 9], 'TG' => ['Togo', '228', 8, 8],
    'TN' => ['Tunisia', '216', 8, 8], 'ZM' => ['Zambia', '260', 9, 9], 'ZW' => ['Zimbabwe', '263', 9, 9],
    'AU' => ['Australia', '61', 9, 9], 'BE' => ['Belgium', '32', 8, 9], 'BR' => ['Brazil', '55', 10, 11], 'CA' => ['Canada', '1', 10, 10],
    'CN' => ['China', '86', 11, 11], 'DK' => ['Denmark', '45', 8, 8], 'FR' => ['France', '33', 9, 9], 'DE' => ['Germany', '49', 10, 11],
    'IN' => ['India', '91', 10, 10], 'ID' => ['Indonesia', '62', 9, 12], 'IE' => ['Ireland', '353', 9, 9], 'IL' => ['Israel', '972', 9, 9],
    'IT' => ['Italy', '39', 9, 10], 'JP' => ['Japan', '81', 10, 10], 'MY' => ['Malaysia', '60', 9, 10], 'NL' => ['Netherlands', '31', 9, 9],
    'NZ' => ['New Zealand', '64', 8, 10], 'NO' => ['Norway', '47', 8, 8], 'PK' => ['Pakistan', '92', 10, 10], 'PH' => ['Philippines', '63', 10, 10],
    'PL' => ['Poland', '48', 9, 9], 'PT' => ['Portugal', '351', 9, 9], 'QA' => ['Qatar', '974', 8, 8], 'RU' => ['Russia', '7', 10, 10],
    'SA' => ['Saudi Arabia', '966', 9, 9], 'SG' => ['Singapore', '65', 8, 8], 'KR' => ['South Korea', '82', 9, 10], 'ES' => ['Spain', '34', 9, 9],
    'SE' => ['Sweden', '46', 9, 9], 'CH' => ['Switzerland', '41', 9, 9], 'TR' => ['Türkiye', '90', 10, 10], 'AE' => ['United Arab Emirates', '971', 9, 9],
    'GB' => ['United Kingdom', '44', 10, 10], 'US' => ['United States', '1', 10, 10],
    'XX' => ['Other country', '', 6, 14],
];

/** Suggested states / regions (any other name may be typed). */
const CP_REGIONS = [
    'KE' => ['Baringo', 'Bomet', 'Bungoma', 'Busia', 'Elgeyo-Marakwet', 'Embu', 'Garissa', 'Homa Bay', 'Isiolo', 'Kajiado', 'Kakamega', 'Kericho', 'Kiambu', 'Kilifi',
        'Kirinyaga', 'Kisii', 'Kisumu', 'Kitui', 'Kwale', 'Laikipia', 'Lamu', 'Machakos', 'Makueni', 'Mandera', 'Marsabit', 'Meru', 'Migori', 'Mombasa', "Murang'a",
        'Nairobi', 'Nakuru', 'Nandi', 'Narok', 'Nyamira', 'Nyandarua', 'Nyeri', 'Samburu', 'Siaya', 'Taita-Taveta', 'Tana River', 'Tharaka-Nithi', 'Trans Nzoia',
        'Turkana', 'Uasin Gishu', 'Vihiga', 'Wajir', 'West Pokot'],
    'TZ' => ['Arusha', 'Dar es Salaam', 'Dodoma', 'Geita', 'Iringa', 'Kagera', 'Katavi', 'Kigoma', 'Kilimanjaro', 'Lindi', 'Manyara', 'Mara', 'Mbeya', 'Morogoro',
        'Mtwara', 'Mwanza', 'Njombe', 'Pemba North', 'Pemba South', 'Pwani', 'Rukwa', 'Ruvuma', 'Shinyanga', 'Simiyu', 'Singida', 'Songwe', 'Tabora', 'Tanga',
        'Zanzibar North', 'Zanzibar South', 'Zanzibar Urban/West'],
    'UG' => ['Central', 'Eastern', 'Northern', 'Western', 'Kampala'],
    'BI' => ['Buhumuza', 'Bujumbura', 'Burunga', 'Butanyerera', 'Gitega'],
    'CD' => ['Bas-Uele', 'Équateur', 'Haut-Katanga', 'Haut-Lomami', 'Haut-Uele', 'Ituri', 'Kasaï', 'Kasaï-Central', 'Kasaï-Oriental', 'Kinshasa', 'Kongo-Central',
        'Kwango', 'Kwilu', 'Lomami', 'Lualaba', 'Mai-Ndombe', 'Maniema', 'Mongala', 'Nord-Kivu', 'Nord-Ubangi', 'Sankuru', 'Sud-Kivu', 'Sud-Ubangi', 'Tanganyika',
        'Tshopo', 'Tshuapa'],
];

const CP_PHOTO_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png'];

function cp_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $cols = ['country' => 'VARCHAR(2) NULL', 'region' => 'VARCHAR(80) NULL', 'city' => 'VARCHAR(80) NULL', 'cell' => 'VARCHAR(60) NULL', 'village' => 'VARCHAR(80) NULL',
        'national_id' => 'VARCHAR(30) NULL', 'passport_number' => 'VARCHAR(30) NULL', 'passport_file' => 'VARCHAR(255) NULL', 'photo' => 'VARCHAR(255) NULL',
        // NEW (Task 2, spec 19): Individual / Corporate customers
        'customer_type' => "VARCHAR(12) NOT NULL DEFAULT 'Individual'", 'company_name' => 'VARCHAR(150) NULL', 'tin' => 'VARCHAR(20) NULL', 'company_rep' => 'VARCHAR(120) NULL'];
    foreach ($cols as $c => $def) {
        try { $has = (bool) @mysqli_query($conn, "SELECT `$c` FROM customers LIMIT 0"); } catch (Throwable $e) { $has = false; }
        if (!$has) { try { mysqli_query($conn, "ALTER TABLE customers ADD COLUMN `$c` $def"); } catch (Throwable $e) { error_log('cp_ensure ' . $c . ': ' . $e->getMessage()); } }
    }
}

function cp_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

/** A customer's country code: what was recorded, Rwanda when nothing was (every customer before Task 6). */
function cp_country(array $c): string
{
    $k = strtoupper((string) ($c['country'] ?? ''));
    return isset(CP_COUNTRIES[$k]) ? $k : 'RW';
}

function cp_country_name(string $iso): string { return CP_COUNTRIES[$iso][0] ?? $iso; }

/** Phone check and normal form. Rwanda: 07XXXXXXXX (as before). Elsewhere: +<code><number>. [value, error] */
function cp_phone(string $iso, string $raw, string $otherCode = ''): array
{
    $digits = preg_replace('/\D+/', '', $raw);
    if ($iso === 'RW') {
        if (strpos($digits, '250') === 0 && strlen($digits) === 12) { $digits = '0' . substr($digits, 3); }
        if (!preg_match('/^07\d{8}$/', $digits)) { return [null, 'A Rwandan phone number is a 10-digit mobile number starting with 07 (e.g. 0788123456).']; }
        return [$digits, null];
    }
    [$name, $code, $min, $max] = CP_COUNTRIES[$iso] ?? CP_COUNTRIES['XX'];
    if ($iso === 'XX') {
        $code = preg_replace('/\D+/', '', $otherCode);
        if ($code === '' || strlen($code) > 4) { return [null, 'For another country, give its dialling code (for example 44).']; }
    }
    if (strpos($digits, '00' . $code) === 0) { $digits = substr($digits, 2 + strlen($code)); }
    elseif (strpos($raw, '+') !== false && strpos($digits, $code) === 0) { $digits = substr($digits, strlen($code)); }
    $digits = ltrim($digits, '0');
    if (strlen($digits) < $min || strlen($digits) > $max) {
        return [null, 'A phone number in ' . $name . ' has ' . ($min === $max ? $min : $min . ' to ' . $max) . ' digits after +' . $code . ' (without the leading 0).'];
    }
    return ['+' . $code . $digits, null];
}

const CP_TYPES = ['Individual', 'Corporate'];

/** 'Individual' or 'Corporate' (every customer before Task 2 is an Individual). */
function cp_type(array $c): string { return ($c['customer_type'] ?? '') === 'Corporate' ? 'Corporate' : 'Individual'; }

/** Small "Corporate" badge for lists and profiles ('' for individuals). */
function cp_type_badge(array $c): string
{
    return cp_type($c) === 'Corporate' ? ' <span class="badge rounded-pill" style="background:#EEF0FF;color:#1E2FE0;font-weight:600;font-size:10.5px" title="Corporate customer">Corporate</span>' : '';
}

/**
 * NEW (Task 2): Individual / Corporate part of the Add / Edit form. Returns [fields, error].
 * Individual: First Name required, Last Name optional (as before). Corporate: Company Name required (stored as the
 * customer's name, and as First Name so SMS greet the company), TIN and Company Representative optional.
 * $selfId = the customer being edited (a TIN cannot belong to two corporate customers).
 */
function cp_identity_from_post(mysqli $conn, array $p, string $iso, int $selfId = 0): array
{
    $t = function ($k, $n) use ($p) { return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($p[$k] ?? ''))), 0, $n); };
    $type = ($p['customer_type'] ?? '') === 'Corporate' ? 'Corporate' : 'Individual';
    if ($type === 'Individual') {
        $first = $t('first_name', 80); $last = $t('last_name', 80);
        if ($first === '') { return [[], 'The First Name is required.']; }
        $name = function_exists('customer_full_name') ? customer_full_name($first, $last) : trim($first . ' ' . $last);
        return [['customer_type' => 'Individual', 'first_name' => $first, 'last_name' => $last !== '' ? $last : null, 'name' => $name,
            'company_name' => null, 'tin' => null, 'company_rep' => null], null];
    }
    $company = $t('company_name', 150); $rep = $t('company_rep', 120);
    $tin = strtoupper(preg_replace('/[\s\-]+/', '', (string) ($p['tin'] ?? '')));
    if (mb_strlen($company) < 2) { return [[], 'The Company Name is required for a corporate customer.']; }
    if ($tin !== '') {
        if ($iso === 'RW' && !preg_match('/^\d{9}$/', $tin)) { return [[], 'A Rwandan TIN has 9 digits (e.g. 101234567).']; }
        if ($iso !== 'RW' && !preg_match('/^[A-Z0-9\/]{3,20}$/', $tin)) { return [[], 'The TIN has 3 to 20 letters and digits.']; }
        $s = mysqli_prepare($conn, "SELECT id, name FROM customers WHERE customer_type = 'Corporate' AND tin = ? AND id <> ? LIMIT 1");
        mysqli_stmt_bind_param($s, 'si', $tin, $selfId); mysqli_stmt_execute($s);
        $dup = mysqli_fetch_assoc(mysqli_stmt_get_result($s));
        if ($dup) { return [[], 'This TIN already belongs to another corporate customer (' . $dup['name'] . ').']; }
    }
    return [['customer_type' => 'Corporate', 'company_name' => $company, 'tin' => $tin !== '' ? $tin : null, 'company_rep' => $rep !== '' ? $rep : null,
        'first_name' => mb_substr($company, 0, 80), 'last_name' => null, 'name' => $company], null];
}

/** NEW (Task 2): the Individual / Corporate fields of the Add / Edit form. $c = current values. */
function cp_identity_form(array $c): string
{
    $type = cp_type($c);
    $v = function ($k) use ($c) { return cp_e($c[$k] ?? ''); };
    ob_start(); ?>
<div class="mb-3">
    <label class="form-label small fw-semibold text-muted d-block">Customer type <span class="text-danger">*</span></label>
    <div class="btn-group btn-group-sm" role="group" aria-label="Customer type">
        <input type="radio" class="btn-check" name="customer_type" id="cpTypeInd" value="Individual" <?= $type === 'Individual' ? 'checked' : ''; ?>><label class="btn btn-outline-primary" for="cpTypeInd"><i class="bi bi-person me-1"></i>Individual</label>
        <input type="radio" class="btn-check" name="customer_type" id="cpTypeCorp" value="Corporate" <?= $type === 'Corporate' ? 'checked' : ''; ?>><label class="btn btn-outline-primary" for="cpTypeCorp"><i class="bi bi-building me-1"></i>Corporate</label>
    </div>
</div>
<div class="row g-3 mb-3" id="cpIndividual">
    <div class="col-6"><label class="form-label small fw-semibold text-muted">First Name <span class="text-danger">*</span></label><input type="text" name="first_name" id="cpFirst" maxlength="80" class="form-control rm-input" value="<?= $type === 'Individual' ? $v('first_name') : ''; ?>"></div>
    <div class="col-6"><label class="form-label small fw-semibold text-muted">Last Name</label><input type="text" name="last_name" maxlength="80" class="form-control rm-input" value="<?= $type === 'Individual' ? $v('last_name') : ''; ?>"></div>
    <div class="col-12 form-text mt-1">Messages (SMS) greet the customer by First Name.</div>
</div>
<div class="row g-3 mb-3" id="cpCorporate" style="display:none">
    <div class="col-12"><label class="form-label small fw-semibold text-muted">Company Name <span class="text-danger">*</span></label><input type="text" name="company_name" id="cpCompany" maxlength="150" class="form-control rm-input" value="<?= $v('company_name'); ?>"></div>
    <div class="col-md-5"><label class="form-label small fw-semibold text-muted">TIN</label><input type="text" name="tin" maxlength="20" class="form-control rm-input" inputmode="numeric" placeholder="9 digits in Rwanda" value="<?= $v('tin'); ?>"></div>
    <div class="col-md-7"><label class="form-label small fw-semibold text-muted">Company Representative</label><input type="text" name="company_rep" maxlength="120" class="form-control rm-input" placeholder="Name of the contact person" value="<?= $v('company_rep'); ?>"></div>
    <div class="col-12 form-text mt-1">The Company Name is shown on invoices, receipts and in every list. Messages (SMS) greet the company by its name.</div>
</div>
<script>
(function () {
  var ind = document.getElementById('cpIndividual'), corp = document.getElementById('cpCorporate'), first = document.getElementById('cpFirst'), comp = document.getElementById('cpCompany');
  function apply() { var c = document.getElementById('cpTypeCorp').checked; ind.style.display = c ? 'none' : ''; corp.style.display = c ? '' : 'none'; first.required = !c; comp.required = c; }
  document.querySelectorAll('input[name=customer_type]').forEach(function (r) { r.addEventListener('change', apply); }); apply();
})();
</script>
<?php
    return (string) ob_get_clean();
}

/** NEW (Task 2): the official Rwanda divisions (District => [p => Province, s => [Sector => [Cell => [Villages]]]]). */
function cp_rw_tree(): array
{
    static $t = null;
    if ($t === null) {
        // FIX: the list is read from includes/rwanda_locations.json (a .js download is often blocked by browsers or antivirus);
        // the older includes/rwanda_locations_full.js is still read if it is the only one present
        $t = is_file(__DIR__ . '/rwanda_locations_data.php') ? (array) (require __DIR__ . '/rwanda_locations_data.php') : [];
        if (!$t && is_file(__DIR__ . '/rwanda_locations.json')) { $t = json_decode((string) @file_get_contents(__DIR__ . '/rwanda_locations.json'), true) ?: []; }
        if (!$t) {
            $raw = (string) @file_get_contents(__DIR__ . '/rwanda_locations_full.js');
            $i = strpos($raw, '{', (int) strpos($raw, 'RW_LOC =')); $j = strrpos($raw, '}');
            $t = ($i !== false && $j !== false) ? (json_decode(substr($raw, $i, $j - $i + 1), true) ?: []) : [];
        }
    }
    return $t;
}

/** Name comparison key: letters only, lower case (also matches older spellings such as "BWIRA" or "Ririma"). */
function cp_rw_key(string $v): string
{
    $k = preg_replace('/[^a-z]/', '', strtolower($v));
    return ['ririma' => 'rilima'][$k] ?? $k;
}

/** The official spelling of $v among $names, or null. */
function cp_rw_find(string $v, array $names): ?string
{
    $k = cp_rw_key($v);
    foreach ($names as $n) { if (cp_rw_key((string) $n) === $k) { return (string) $n; } }
    return null;
}

/**
 * NEW (Task 2): checks the Rwanda location of the form (each level inside the one above).
 * CHANGED (spec 20, Task 1): Province, District and Sector are required; Cell and Village optional. The Province always
 * follows from the District, whatever was posted.
 * A value recorded before (not in the official list) is kept only while it is unchanged. Returns [fields, error].
 */
function cp_rw_location(array $p, ?array $prev): array
{
    $t = function ($k) use ($p) { return mb_substr(trim((string) ($p[$k] ?? '')), 0, 80); };
    $d = $t('district'); $s = $t('sector'); $c = $t('cell'); $v = $t('village');
    $prev = $prev ?: [];
    $same = function ($k, $val) use ($prev) { return $val !== '' && (string) ($prev[$k] ?? '') === $val; };
    $out = ['province' => '', 'district' => '', 'sector' => '', 'cell' => null, 'village' => null];
    // CHANGED (spec 20, Task 1): Province, District and Sector are required; Cell and Village stay optional
    if ($d === '') { return [[], $t('province') === '' ? 'Choose the Province, the District and the Sector.' : 'Choose the District and the Sector.']; }
    if ($s === '') { return [[], 'Choose the Sector.']; }
    $tree = cp_rw_tree();
    $D = cp_rw_find($d, array_keys($tree));
    if ($D === null) {
        if (!$same('district', $d)) { return [[], 'Choose the District from the list.']; }
        // recorded earlier, not in the official list: kept as it was
        foreach (['sector' => $s, 'cell' => $c, 'village' => $v] as $k => $val) { if ($val !== '' && !$same($k, $val)) { return [[], 'Choose the District from the list first.']; } }
        return [['province' => (string) ($prev['province'] ?? ''), 'district' => $d, 'sector' => $s, 'cell' => $c ?: null, 'village' => $v ?: null], null];
    }
    $out['district'] = $D; $out['province'] = (string) $tree[$D]['p'];
    $S = cp_rw_find($s, array_keys($tree[$D]['s']));
    if ($S === null) {
        if (!($same('sector', $s) && cp_rw_key((string) ($prev['district'] ?? '')) === cp_rw_key($D))) { return [[], 'The Sector "' . $s . '" is not in ' . $D . ' District. Choose it from the list.']; }
        $out['sector'] = $s; $out['cell'] = $c ?: null; $out['village'] = $v ?: null;   // recorded earlier: kept
        return [$out, null];
    }
    $out['sector'] = $S;
    if ($c === '') { return $v !== '' ? [[], 'Choose the Cell before the Village.'] : [$out, null]; }
    $C = cp_rw_find($c, array_keys($tree[$D]['s'][$S]));
    if ($C === null) {
        if (!$same('cell', $c)) { return [[], 'The Cell "' . $c . '" is not in ' . $S . ' Sector. Choose it from the list.']; }
        $out['cell'] = $c; $out['village'] = $v ?: null;
        return [$out, null];
    }
    $out['cell'] = $C;
    if ($v === '') { return [$out, null]; }
    $V = cp_rw_find($v, $tree[$D]['s'][$S][$C]);
    if ($V === null && !$same('village', $v)) { return [[], 'The Village "' . $v . '" is not in ' . $C . ' Cell. Choose it from the list.']; }
    $out['village'] = $V ?? $v;
    return [$out, null];
}

/** Reads and checks the profile part of the Add / Edit form. Returns [fields, error]. Files are saved separately.
 *  $prev = the customer's current record (Edit), so a location recorded before the official lists is kept. */
function cp_from_post(array $p, ?array $prev = null): array
{
    $t = function ($k, $n = 80) use ($p) { return mb_substr(trim((string) ($p[$k] ?? '')), 0, $n); };
    $iso = strtoupper($t('country', 2));
    if (!isset(CP_COUNTRIES[$iso])) { return [[], 'Choose the customer\'s country.']; }
    $f = ['country' => $iso, 'national_id' => $t('national_id', 30) ?: null, 'passport_number' => strtoupper($t('passport_number', 30)) ?: null];
    [$phone, $err] = cp_phone($iso, $t('phone', 30), $t('dial_code', 6));
    if ($err) { return [[], $err]; }
    $f['phone'] = $phone;
    if ($f['national_id'] !== null && !preg_match('/^[A-Za-z0-9 \-\/]{4,30}$/', $f['national_id'])) { return [[], 'The National ID has letters, digits, spaces or dashes only.']; }
    if ($f['passport_number'] !== null && !preg_match('/^[A-Z0-9]{5,20}$/', str_replace(' ', '', $f['passport_number']))) { return [[], 'A passport number has 5 to 20 letters and digits.']; }
    if ($f['passport_number'] !== null) { $f['passport_number'] = str_replace(' ', '', $f['passport_number']); }
    if ($iso === 'RW') {
        // CHANGED (Task 2): District, Sector, Cell, Village from the official lists; Province from the District
        // (spec 20, Task 1: Province, District and Sector required)
        [$loc, $locErr] = cp_rw_location($p, $prev);
        if ($locErr) { return [[], $locErr]; }
        $f += $loc + ['region' => null, 'city' => null];
        if ($f['cell'] !== null) { $f['cell'] = mb_substr($f['cell'], 0, 60); }
    } else {
        $f += ['region' => $t('region'), 'city' => $t('city') ?: null, 'province' => '', 'district' => '', 'sector' => '', 'cell' => null, 'village' => null];
        if ($f['region'] === '') { return [[], 'Give the State / Region in ' . cp_country_name($iso) . '.']; }
    }
    return [$f, null];
}

/** Saves the photo / passport copy sent with the form (each optional). Returns [column => ref]. */
function cp_save_files(mysqli $conn, ?int $uid): array
{
    $out = [];
    if (!empty($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        try { $out['photo'] = evidence_save($conn, $_FILES['photo'], $uid, CP_PHOTO_TYPES, 3 * 1024 * 1024); }
        catch (RuntimeException $e) { throw new RuntimeException('Photograph: ' . str_replace(['evidence file', 'Evidence'], ['photo', 'The photo'], $e->getMessage()) . ' Use a JPG or PNG photo.'); }
    }
    if (!empty($_FILES['passport_file']) && ($_FILES['passport_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        try { $out['passport_file'] = evidence_save($conn, $_FILES['passport_file'], $uid); }
        catch (RuntimeException $e) { throw new RuntimeException('Passport copy: ' . $e->getMessage()); }
    }
    return $out;
}

/** Where the photo is shown from (null = no photo). */
function cp_photo_src(int $customerId, ?string $photo, string $base = '../customers/'): ?string
{
    if (!$photo) { return null; }
    if (strpos($photo, 'db:') === 0) { return $base . 'photo.php?id=' . $customerId; }
    return '../../' . ltrim($photo, '/');                     // older photos kept as a path
}

/** Round photo or initials (for lists, cards, profiles). */
function cp_avatar(array $c, int $size = 32, string $base = '../customers/'): string
{
    $src = cp_photo_src((int) $c['id'], $c['photo'] ?? null, $base);
    $st = 'width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;flex:0 0 auto;';
    if ($src) { return '<img src="' . cp_e($src) . '" alt="" style="' . $st . 'object-fit:cover;border:1px solid #E4E7EF" loading="lazy">'; }
    $parts = preg_split('/\s+/', trim((string) ($c['name'] ?? '?'))) ?: ['?'];
    $ini = strtoupper(mb_substr($parts[0], 0, 1) . (isset($parts[1]) ? mb_substr($parts[1], 0, 1) : ''));
    return '<span style="' . $st . 'display:inline-flex;align-items:center;justify-content:center;background:#E8EDFB;color:#1E2FE0;font-weight:600;font-size:' . max(10, (int) ($size * 0.38)) . 'px">' . cp_e($ini) . '</span>';
}

/** One line for the location: "Kicukiro, Kigali" or "Nairobi, Kenya". */
function cp_location(array $c): string
{
    $iso = cp_country($c);
    if ($iso === 'RW') { return implode(', ', array_filter([$c['sector'] ?? '', $c['district'] ?? '', $c['province'] ?? ''])); }
    return implode(', ', array_filter([$c['city'] ?? '', $c['region'] ?? '', cp_country_name($iso)]));
}

/** How complete the identification is: [score 0–4, missing labels]. Phone, location, an ID document (NID or passport), photo. */
function cp_completeness(array $c): array
{
    $missing = [];
    if (trim((string) ($c['phone'] ?? '')) === '') { $missing[] = 'phone'; }
    $loc = cp_country($c) === 'RW' ? (($c['district'] ?? '') !== '') : (($c['region'] ?? '') !== ''); // CHANGED (Task 2): location is optional; a District is enough
    if (!$loc) { $missing[] = 'location'; }
    if (trim((string) ($c['national_id'] ?? '')) === '' && trim((string) ($c['passport_number'] ?? '')) === '') { $missing[] = 'ID or passport'; }
    if (empty($c['photo'])) { $missing[] = 'photo'; }
    return [4 - count($missing), $missing];
}

/** "1199•••••••••12" for staff without the identity permission. */
function cp_mask(?string $v): string
{
    $v = (string) $v;
    if ($v === '') { return '—'; }
    return strlen($v) <= 4 ? str_repeat('•', strlen($v)) : substr($v, 0, 2) . str_repeat('•', max(3, strlen($v) - 4)) . substr($v, -2);
}

/** The country / location / identification part of the Add and Edit forms. $c = current values. */
function cp_form(mysqli $conn, array $c, bool $canIdentity = true): string
{
    $iso = cp_country($c);
    $phone = (string) ($c['phone'] ?? '');
    $national = $iso !== 'RW' && preg_match('/^\+(\d+)$/', $phone) ? $phone : $phone;
    $opts = '';
    foreach (CP_COUNTRIES as $k => [$n, $code]) { $opts .= '<option value="' . $k . '" data-code="' . $code . '"' . ($k === $iso ? ' selected' : '') . '>' . cp_e($n) . ($code !== '' ? ' (+' . $code . ')' : '') . '</option>'; }
    $v = function ($k) use ($c) { return cp_e($c[$k] ?? ''); };
    ob_start(); ?>
<div class="row g-3 mb-3">
    <div class="col-md-6"><label class="form-label small fw-semibold text-muted">Country <span class="text-danger">*</span></label>
        <select name="country" id="cpCountry" class="form-select rm-input" required><?= $opts; ?></select></div>
    <div class="col-md-6"><label class="form-label small fw-semibold text-muted">Phone <span class="text-danger">*</span></label>
        <div class="input-group"><span class="input-group-text" id="cpDial">+250</span>
            <input type="text" name="dial_code" id="cpOtherCode" class="form-control rm-input" style="max-width:80px;display:none" placeholder="code" value="<?= cp_e($_POST['dial_code'] ?? ''); ?>" inputmode="numeric">
            <input type="text" name="phone" id="cpPhone" class="form-control rm-input" value="<?= cp_e($national); ?>" inputmode="tel" required></div>
        <div class="form-text" id="cpPhoneHint">10-digit mobile number starting with 07. The customer receives a welcome SMS.</div></div>
</div>
<div id="cpRwanda">
    <!-- CHANGED (spec 20, Task 1): Province box restored; Province, District and Sector are required, Cell and Village not -->
    <div class="row g-2 mb-2">
        <div class="col-md-4"><label class="form-label small fw-semibold text-muted mb-1" for="provinceSelect">Province <span class="text-danger">*</span></label>
            <select name="province" id="provinceSelect" class="form-select rm-input"><option value="">Choose province</option></select></div>
        <div class="col-md-4"><label class="form-label small fw-semibold text-muted mb-1" for="districtSelect">District <span class="text-danger">*</span></label>
            <select name="district" id="districtSelect" class="form-select rm-input"><option value="">Choose district</option></select></div>
        <div class="col-md-4"><label class="form-label small fw-semibold text-muted mb-1" for="sectorSelect">Sector <span class="text-danger">*</span></label>
            <select name="sector" id="sectorSelect" class="form-select rm-input" disabled><option value="">Choose sector</option></select></div>
    </div>
    <div class="row g-2 mb-3">
        <div class="col-md-6"><label class="form-label small fw-semibold text-muted mb-1" for="cellSelect">Cell</label>
            <select name="cell" id="cellSelect" class="form-select rm-input" disabled><option value="">Choose cell</option></select></div>
        <div class="col-md-6"><label class="form-label small fw-semibold text-muted mb-1" for="villageSelect">Village</label>
            <select name="village" id="villageSelect" class="form-select rm-input" disabled><option value="">Choose village</option></select></div>
    </div>
</div>
<div id="cpAbroad" style="display:none">
    <div class="row g-2 mb-3">
        <div class="col-md-6"><label class="form-label small fw-semibold text-muted">State / Region <span class="text-danger">*</span></label>
            <input name="region" id="cpRegion" maxlength="80" list="cpRegions" class="form-control rm-input" value="<?= $v('region'); ?>"><datalist id="cpRegions"></datalist></div>
        <div class="col-md-6"><label class="form-label small fw-semibold text-muted">City</label><input name="city" maxlength="80" class="form-control rm-input" value="<?= $v('city'); ?>"></div>
    </div>
</div>
<div class="border rounded p-2 mb-3" style="background:#FAFBFD">
    <div class="small fw-semibold text-muted mb-1">Identification <span class="fw-normal">(optional)</span></div>
    <div class="row g-2">
        <?php if ($canIdentity || empty($c['id'])) { ?>
        <div class="col-md-6"><input name="national_id" maxlength="30" class="form-control form-control-sm" placeholder="National ID number" value="<?= $v('national_id'); ?>" autocomplete="off"></div>
        <div class="col-md-6"><input name="passport_number" maxlength="30" class="form-control form-control-sm" placeholder="Passport number" value="<?= $v('passport_number'); ?>" autocomplete="off"></div>
        <div class="col-md-6"><label class="small text-muted mb-0">Passport copy (PDF, JPG, PNG; max 5 MB)<?= !empty($c['passport_file']) ? ' — one is on file; a new file replaces it' : ''; ?></label><input type="file" name="passport_file" accept=".pdf,.jpg,.jpeg,.png" class="form-control form-control-sm"></div>
        <?php } else { ?>
        <input type="hidden" name="national_id" value="<?= $v('national_id'); ?>"><input type="hidden" name="passport_number" value="<?= $v('passport_number'); ?>">
        <div class="col-md-6 small text-muted">ID numbers and passport copy: only staff allowed to see identification can change them.</div>
        <?php } ?>
        <div class="col-md-6"><label class="small text-muted mb-0">Photograph (JPG, PNG; max 3 MB)<?= !empty($c['photo']) ? ' — a new photo replaces the current one' : ''; ?></label><input type="file" name="photo" accept=".jpg,.jpeg,.png" class="form-control form-control-sm"></div>
    </div>
</div>
<script src="rw_locations.php?v=3"></script><!-- FIX: the list comes through PHP (the direct .js request failed on the live server) -->
<script>
(function () {
  var REG = <?= json_encode(CP_REGIONS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
  var LEN = <?= json_encode(array_map(function ($r) { return [$r[2], $r[3]]; }, CP_COUNTRIES), JSON_HEX_TAG); ?>;
  var sel = { p: <?= json_encode((string) ($c['province'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>, d: <?= json_encode((string) ($c['district'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>, s: <?= json_encode((string) ($c['sector'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
              c: <?= json_encode((string) ($c['cell'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>, v: <?= json_encode((string) ($c['village'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?> };
  var c = document.getElementById('cpCountry'), dial = document.getElementById('cpDial'), other = document.getElementById('cpOtherCode'), ph = document.getElementById('cpPhone'), hint = document.getElementById('cpPhoneHint');
  var rw = document.getElementById('cpRwanda'), ab = document.getElementById('cpAbroad'), reg = document.getElementById('cpRegion'), regList = document.getElementById('cpRegions');
  // NEW (Task 2): District -> Sector -> Cell -> Village from the official divisions; the Province follows from the District
  var T = typeof RW_LOC !== 'undefined' ? RW_LOC : {};
  // FIX: if the location list did not load, say why instead of showing an empty District list
  if (!Object.keys(T).length && document.getElementById('districtSelect')) {
    var why = typeof RW_LOC_PROBLEM === 'undefined' ? 'The list of districts did not load. Refresh the page; if it stays empty, tell the administrator.'
      : RW_LOC_PROBLEM === 'missing' ? 'The list of districts is missing on the server (includes/rwanda_locations_data.php). Tell the administrator.'
      : 'The list of districts on the server could not be read (includes/rwanda_locations_data.php). Tell the administrator.';
    var w = document.createElement('div'); w.className = 'small text-danger mt-1'; w.textContent = why; document.getElementById('districtSelect').closest('.row').appendChild(w);
  }
  var D = document.getElementById('districtSelect'), S = document.getElementById('sectorSelect'), C = document.getElementById('cellSelect'), V = document.getElementById('villageSelect');
  var P = document.getElementById('provinceSelect');
  var PN = { Kigali: 'City of Kigali', East: 'Eastern Province', North: 'Northern Province', South: 'Southern Province', West: 'Western Province' };
  var PORDER = ['Kigali', 'East', 'North', 'South', 'West'];
  function key(x) { var k = String(x || '').toLowerCase().replace(/[^a-z]/g, ''); return k === 'ririma' ? 'rilima' : k; }
  // a Province recorded in full or in another form ("Eastern Province", "Kigali City", "Iburasirazuba") is matched to its code
  function provKey(x) { var k = key(x); if (!k) { return ''; } if (k.indexOf('kigali') === 0 || k.indexOf('umujyi') === 0) { return 'Kigali'; }
    if (k.indexOf('east') === 0 || k === 'iburasirazuba') { return 'East'; } if (k.indexOf('north') === 0 || k === 'amajyaruguru') { return 'North'; }
    if (k.indexOf('south') === 0 || k === 'amajyepfo') { return 'South'; } if (k.indexOf('west') === 0 || k === 'iburengerazuba') { return 'West'; } return null; }
  function match(v, list) { var k = key(v); for (var i = 0; i < list.length; i++) { if (key(list[i]) === k) { return list[i]; } } return null; }
  function opt(s, v, t) { var o = document.createElement('option'); o.value = v; o.textContent = t || v; s.appendChild(o); return o; }
  // fills a list; a value recorded earlier that is not in the official list is kept (marked "as recorded")
  function fill(s, list, want, label) {
    s.innerHTML = ''; opt(s, '', label); var m = want ? match(want, list) : null;
    list.forEach(function (x) { opt(s, x); });
    if (want && !m) { opt(s, want, want + ' (as recorded)'); m = want; }
    s.value = m || ''; s.disabled = !list.length && !m;
  }
  // Province: the five official provinces; choosing a District fills it in by itself
  (function () {
    P.innerHTML = ''; opt(P, '', 'Choose province'); PORDER.forEach(function (p) { opt(P, p, PN[p]); });
    var d0 = sel.d ? match(sel.d, Object.keys(T)) : null, pk = d0 ? T[d0].p : provKey(sel.p);
    if (pk) { P.value = pk; } else if (sel.p) { opt(P, sel.p, sel.p + ' (as recorded)'); P.value = sel.p; }
  })();
  // District: those of the chosen Province (all of them, grouped by Province, while none is chosen)
  function districts() {
    var all = Object.keys(T), want = sel.d ? match(sel.d, all) : null, one = !!PN[P.value];
    D.innerHTML = ''; opt(D, '', 'Choose district');
    PORDER.forEach(function (p) {
      if (one && P.value !== p) { return; }
      var ds = all.filter(function (d) { return T[d].p === p; }); if (!ds.length) { return; }
      var host = D; if (!one) { host = document.createElement('optgroup'); host.label = PN[p]; D.appendChild(host); }
      ds.forEach(function (d) { var o = document.createElement('option'); o.value = d; o.textContent = d; host.appendChild(o); });
    });
    if (want && one && T[want].p !== P.value) { want = null; }
    if (sel.d && !match(sel.d, all)) { opt(D, sel.d, sel.d + ' (as recorded)'); want = sel.d; }
    D.value = want || '';
  }
  districts();
  function sectors() { var t = T[D.value]; fill(S, t ? Object.keys(t.s) : [], sel.s, 'Choose sector'); }
  function cells() { var t = T[D.value], x = t && t.s[S.value]; fill(C, x ? Object.keys(x) : [], sel.c, 'Choose cell'); }
  function villages() { var t = T[D.value], x = t && t.s[S.value], y = x && x[C.value]; fill(V, y || [], sel.v, 'Choose village'); }
  sectors(); cells(); villages();
  P.addEventListener('change', function () {
    if (D.value && T[D.value] && T[D.value].p !== P.value) { sel.d = sel.s = sel.c = sel.v = ''; } else { sel.d = D.value; sel.s = S.value; sel.c = C.value; sel.v = V.value; }
    districts(); sectors(); cells(); villages();
  });
  D.addEventListener('change', function () { sel.s = sel.c = sel.v = ''; var t = T[D.value]; if (t && P.value !== t.p) { P.value = t.p; sel.d = D.value; districts(); } sectors(); cells(); villages(); });
  S.addEventListener('change', function () { sel.c = sel.v = ''; cells(); villages(); });
  C.addEventListener('change', function () { sel.v = ''; villages(); });
  function apply() {
    var iso = c.value, isRw = iso === 'RW', code = c.options[c.selectedIndex].getAttribute('data-code');
    rw.style.display = isRw ? '' : 'none'; ab.style.display = isRw ? 'none' : '';
    reg.required = !isRw;
    P.required = D.required = S.required = isRw; // CHANGED (spec 20, Task 1): Province, District and Sector are required in Rwanda
    other.style.display = iso === 'XX' ? '' : 'none'; other.required = iso === 'XX';
    dial.textContent = iso === 'XX' ? '+' : '+' + code;
    dial.style.display = isRw ? 'none' : ''; // Rwandan numbers are typed as 07…
    var L = LEN[iso] || [6, 14];
    if (isRw) { ph.placeholder = '0788123456'; hint.textContent = '10-digit mobile number starting with 07. The customer receives a welcome SMS.'; }
    else { ph.placeholder = L[0] === L[1] ? L[0] + ' digits' : L[0] + '–' + L[1] + ' digits'; hint.textContent = 'Number in ' + c.options[c.selectedIndex].text.replace(/ \(\+\d+\)$/, '') + ' without the leading 0 (' + ph.placeholder + '). Stored as an international number; no SMS is sent abroad.'; }
    regList.innerHTML = ''; (REG[iso] || []).forEach(function (r) { var o = document.createElement('option'); o.value = r; regList.appendChild(o); });
  }
  c.addEventListener('change', apply); apply();
  if (c.value !== 'RW' && /^\+/.test(ph.value)) { var code = c.options[c.selectedIndex].getAttribute('data-code'); if (code && ph.value.indexOf('+' + code) === 0) { ph.value = ph.value.slice(code.length + 1); } }
})();
</script>
<?php
    return (string) ob_get_clean();
}