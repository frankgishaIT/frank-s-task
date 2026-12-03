<?php
/**
 * NEW FILE: includes/customer_profile.php — CUSTOMER PROFILE (Task 6): country-aware registration, identification,
 * photograph. Used by Customers → Add / Edit / Profile, the analytics and the reports.
 *
 *   Country       mandatory. Existing customers (no country recorded) are Rwandan: nothing about them changes.
 *   Rwanda        Province, District, Sector mandatory (as before); Cell and Village optional.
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
        'national_id' => 'VARCHAR(30) NULL', 'passport_number' => 'VARCHAR(30) NULL', 'passport_file' => 'VARCHAR(255) NULL', 'photo' => 'VARCHAR(255) NULL'];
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

/** Reads and checks the profile part of the Add / Edit form. Returns [fields, error]. Files are saved separately. */
function cp_from_post(array $p): array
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
        $f += ['province' => $t('province'), 'district' => $t('district'), 'sector' => $t('sector'), 'cell' => $t('cell', 60) ?: null, 'village' => $t('village') ?: null, 'region' => null, 'city' => null];
        if ($f['province'] === '' || $f['district'] === '' || $f['sector'] === '') { return [[], 'For a customer in Rwanda, select Province, District and Sector.']; }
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
    $loc = cp_country($c) === 'RW' ? (($c['province'] ?? '') !== '' && ($c['district'] ?? '') !== '' && ($c['sector'] ?? '') !== '') : (($c['region'] ?? '') !== '');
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
    $known = [];
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT cell, village FROM customers WHERE (cell IS NOT NULL AND cell <> '') OR (village IS NOT NULL AND village <> '') LIMIT 2000"), MYSQLI_ASSOC) as $r) {
            if ($r['cell']) { $known['cell'][$r['cell']] = 1; } if ($r['village']) { $known['village'][$r['village']] = 1; }
        }
    } catch (Throwable $e) { }
    $dl = function ($id, $list) { $o = ''; foreach (array_keys($list) as $v) { $o .= '<option value="' . cp_e($v) . '">'; } return '<datalist id="' . $id . '">' . $o . '</datalist>'; };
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
    <label class="form-label small fw-semibold text-muted">Location in Rwanda <span class="text-danger">*</span></label>
    <div class="row g-2 mb-2">
        <div class="col-md-4"><select name="province" id="provinceSelect" class="form-select rm-input"><option value="">Select province</option></select></div>
        <div class="col-md-4"><select name="district" id="districtSelect" class="form-select rm-input" disabled><option value="">Select district</option></select></div>
        <div class="col-md-4"><select name="sector" id="sectorSelect" class="form-select rm-input" disabled><option value="">Select sector</option></select></div>
    </div>
    <div class="row g-2 mb-3">
        <div class="col-md-6"><input name="cell" maxlength="60" list="cpCells" class="form-control rm-input" placeholder="Cell (optional)" value="<?= $v('cell'); ?>"><?= $dl('cpCells', $known['cell'] ?? []); ?></div>
        <div class="col-md-6"><input name="village" maxlength="80" list="cpVillages" class="form-control rm-input" placeholder="Village (optional)" value="<?= $v('village'); ?>"><?= $dl('cpVillages', $known['village'] ?? []); ?></div>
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
<script src="../../includes/rwanda_locations.js"></script>
<script>
(function () {
  var REG = <?= json_encode(CP_REGIONS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
  var LEN = <?= json_encode(array_map(function ($r) { return [$r[2], $r[3]]; }, CP_COUNTRIES), JSON_HEX_TAG); ?>;
  var sel = { p: <?= json_encode((string) ($c['province'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>, d: <?= json_encode((string) ($c['district'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>, s: <?= json_encode((string) ($c['sector'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?> };
  var c = document.getElementById('cpCountry'), dial = document.getElementById('cpDial'), other = document.getElementById('cpOtherCode'), ph = document.getElementById('cpPhone'), hint = document.getElementById('cpPhoneHint');
  var rw = document.getElementById('cpRwanda'), ab = document.getElementById('cpAbroad'), reg = document.getElementById('cpRegion'), regList = document.getElementById('cpRegions');
  var RL = typeof RWANDA_LOCATIONS !== 'undefined' ? RWANDA_LOCATIONS : {};
  var P = document.getElementById('provinceSelect'), D = document.getElementById('districtSelect'), S = document.getElementById('sectorSelect');
  function fill(s, list, v, ph0) { s.innerHTML = '<option value="">' + ph0 + '</option>'; list.forEach(function (o) { var e = document.createElement('option'); e.value = o; e.textContent = o; if (o === v) { e.selected = true; } s.appendChild(e); }); }
  function districts() { var l = P.value ? Object.keys(RL[P.value] || {}) : []; D.disabled = !l.length; fill(D, l, sel.d, 'Select district'); }
  function sectors() { var l = P.value && D.value ? ((RL[P.value] || {})[D.value] || []) : []; S.disabled = !l.length; fill(S, l, sel.s, 'Select sector'); }
  fill(P, Object.keys(RL), sel.p, 'Select province'); districts(); sectors();
  P.addEventListener('change', function () { sel.d = ''; sel.s = ''; districts(); sectors(); });
  D.addEventListener('change', function () { sel.s = ''; sectors(); });
  function apply() {
    var iso = c.value, isRw = iso === 'RW', code = c.options[c.selectedIndex].getAttribute('data-code');
    rw.style.display = isRw ? '' : 'none'; ab.style.display = isRw ? 'none' : '';
    P.required = isRw; D.required = isRw; S.required = isRw; reg.required = !isRw;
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