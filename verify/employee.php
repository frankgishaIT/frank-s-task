<?php
/**
 * NEW FILE: verify/employee.php — PUBLIC verification of a RISE MOTIVE employee ID card (QR on the card) (Task 5.1).
 * Shows only: photograph, name, position, department, card number, validity and whether the card is valid NOW
 * (expired, revoked, replaced or the person no longer employed = NOT VALID). No contact, salary or other record.
 */
require __DIR__ . '/sd_public.php';
sdp_limit($conn);
$t = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_GET['t'] ?? '')));
$c = strlen($t) === 32 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sd_cards WHERE token = '$t'")) : null;
sd_log($conn, 'card', $c ? (int) $c['id'] : 0, 'verified', $c ? null : 'unknown code', null);
if (!$c) { sdp_page('Employee ID card verification', '<div class="st no">NOT FOUND — this is not a valid RISE MOTIVE employee card.</div><p style="font-size:14px">If someone presented this card to you, please contact RISE MOTIVE before giving them access.</p>'); }
$u = sd_employee($conn, (int) $c['user_id']);
[$ok, $label] = sd_card_state($c, $u);
$ph = $ok ? sd_photo_uri($u['photo'] ?? null) : null;
sdp_page('Employee ID card verification', '<div class="st ' . ($ok ? 'ok' : 'no') . '">' . ($ok ? '✔ ' : '✖ ') . sd_e($label) . '</div>'
    . ($ph ? '<img class="ph" src="' . $ph . '" alt="">' : '')
    . '<table><tr><td>Name</td><td><b>' . sd_e($u['names']) . '</b></td></tr>' . ($ok ? '<tr><td>Position</td><td>' . sd_e($u['position']) . '</td></tr><tr><td>Department</td><td>' . sd_e($u['department']) . '</td></tr>' : '')
    . '<tr><td>Employee ID</td><td>' . sd_e($u['code']) . '</td></tr><tr><td>Card number</td><td>' . sd_e($c['card_no']) . '</td></tr><tr><td>Validity</td><td>' . sd_e(date('d M Y', strtotime($c['valid_from']))) . ' – ' . sd_e(date('d M Y', strtotime($c['valid_until']))) . '</td></tr></table>'
    . '<p style="font-size:13px;color:#5B6275;margin-top:12px">Compare the photograph with the person presenting the card.</p>');