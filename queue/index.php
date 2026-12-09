<?php
/**
 * NEW FILE: queue/index.php — PUBLIC service ticket request (spec 18, Task 1.1–1.2 A), for customers without access
 * to the Customer Portal. Shared as a link or QR code; ?src= says which channel the link was shared on (QR Code,
 * WhatsApp, Facebook …), otherwise the referring website is used. No account is created and nothing about other
 * customers is shown. Limits: a hidden robot trap, a signed form time, and a number of tickets per device per hour.
 */
require __DIR__ . '/sq_public.php';
if (sq_setting($conn, 'public_enabled') !== '1') { sqp_page('Service ticket', '<p>Online tickets are not available right now. Please call or visit RISE MOTIVE.</p>'); }
$services = sq_services($conn); $branches = sq_branches($conn);
$src = (string) ($_GET['src'] ?? $_POST['src'] ?? '');
$b = (int) ($_GET['b'] ?? $_POST['b'] ?? 0);
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); $since = date('Y-m-d H:i:s', time() - 3600);
    $s = mysqli_prepare($conn, "SELECT COUNT(*) FROM sq_tickets WHERE channel = 'public' AND ip = ? AND registered_at > ?"); mysqli_stmt_bind_param($s, 'ss', $ip, $since); mysqli_stmt_execute($s);
    $recent = (int) mysqli_fetch_row(mysqli_stmt_get_result($s))[0];
    $phone = preg_replace('/[^\d+]/', '', (string) ($_POST['phone'] ?? ''));
    if (preg_match('/^07\d{8}$/', $phone) === 0 && preg_match('/^\+?\d{9,15}$/', $phone) === 0) { $phone = ''; }
    $open = $phone !== '' ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT token FROM sq_tickets WHERE phone = '" . mysqli_real_escape_string($conn, $phone) . "' AND status IN ('Pending', 'Assigned', 'In Progress') ORDER BY id DESC LIMIT 1")) : null;
    if (trim((string) ($_POST['website'] ?? '')) !== '' || !sqp_stamp_ok($conn, (string) ($_POST['ts'] ?? ''))) { $err = 'Please fill in the form again.'; }
    elseif ($recent >= (int) sq_setting($conn, 'public_per_hour')) { $err = 'Too many tickets from this device. Please try again later or call RISE MOTIVE.'; }
    elseif ($phone === '') { $err = 'Give a valid phone number (for example 0788123456): you receive your ticket by SMS.'; }
    elseif ($open) { header('Location: track.php?t=' . $open['token'] . '&existing=1'); exit; }
    else {
        [$tid, $err] = sq_create($conn, ['channel' => 'public', 'source' => sq_detect_source($src, $_POST['ref'] ?? ''), 'branch_id' => isset($branches[(int) ($_POST['branch_id'] ?? 0)]) ? (int) $_POST['branch_id'] : (array_key_first($branches) ?? 0),
            'name' => (string) ($_POST['name'] ?? ''), 'phone' => $phone, 'product_id' => isset($services[(int) ($_POST['product_id'] ?? 0)]) ? (int) $_POST['product_id'] : 0,
            'request_text' => (string) ($_POST['request_text'] ?? ''), 'ip' => $ip]);
        if ($tid) { $t = sq_get($conn, $tid); header('Location: track.php?t=' . $t['token'] . '&new=1'); exit; }
    }
}
$v = function ($k) { return sq_e($_POST[$k] ?? ''); };
$opts = '<option value="">Not sure — I will explain below</option>';
foreach ($services as $i => $n) { $opts .= '<option value="' . $i . '"' . ((int) ($_POST['product_id'] ?? 0) === $i ? ' selected' : '') . '>' . sq_e($n) . '</option>'; }
$bopts = '';
foreach ($branches as $i => $n) { $bopts .= '<option value="' . $i . '"' . (((int) ($_POST['branch_id'] ?? $b)) === $i ? ' selected' : '') . '>' . sq_e($n) . '</option>'; }
sqp_page('Request a service ticket',
    '<p style="margin-top:0">Ask for assistance without an account. You receive a ticket number and the expected time by SMS, and you can follow your ticket online.</p>'
    . ($err ? '<div class="err">' . sq_e($err) . '</div>' : '')
    . '<form method="post" autocomplete="on"><input type="hidden" name="ts" value="' . sqp_stamp($conn) . '"><input type="hidden" name="src" value="' . sq_e($src) . '"><input type="hidden" name="b" value="' . $b . '">'
    . '<input type="hidden" name="ref" value="' . sq_e((string) ($_POST['ref'] ?? ($_SERVER['HTTP_REFERER'] ?? ''))) . '"><div class="hp"><label>Website</label><input name="website" tabindex="-1" autocomplete="off"></div>'
    . '<label>Your name *</label><input name="name" required maxlength="120" value="' . $v('name') . '">'
    . '<label>Phone number *</label><input name="phone" required inputmode="tel" maxlength="20" placeholder="0788123456" value="' . $v('phone') . '">'
    . (count($branches) > 1 ? '<label>Branch</label><select name="branch_id">' . $bopts . '</select>' : '<input type="hidden" name="branch_id" value="' . (int) (array_key_first($branches) ?? 0) . '">')
    . '<label>What do you need?</label><select name="product_id">' . $opts . '</select>'
    . '<label>Details</label><textarea name="request_text" rows="3" maxlength="600" placeholder="Describe your request">' . $v('request_text') . '</textarea>'
    . '<p class="muted">Your name and number are used only to handle this request.</p><button>Get my ticket</button></form>');