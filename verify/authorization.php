<?php
/**
 * NEW FILE: verify/authorization.php — PUBLIC verification of a field assignment authorization letter (QR on the letter) (Task 5.2).
 * Shows the reference, the employee (name, photograph, position), the visit (organisation, location, dates), the approving
 * manager and whether the authorization is valid NOW (expired / revoked = NOT VALID).
 */
require __DIR__ . '/sd_public.php';
sdp_limit($conn);
$t = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_GET['t'] ?? '')));
$a = strlen($t) === 32 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sd_authorizations WHERE token = '$t' AND status IN ('Approved', 'Revoked')")) : null;
sd_log($conn, 'letter', $a ? (int) $a['id'] : 0, 'verified', $a ? null : 'unknown code', null);
if (!$a) { sdp_page('Authorization letter verification', '<div class="st no">NOT FOUND — this is not a valid RISE MOTIVE authorization.</div>'); }
$u = sd_employee($conn, (int) $a['user_id']); $m = sd_employee($conn, (int) $a['decided_by']);
[$ok, $label] = sd_letter_state($a);
if ($ok && !(int) $u['is_active']) { $ok = false; $label = 'NOT VALID — this person is no longer employed by RISE MOTIVE'; }
$ph = $ok ? sd_photo_uri($u['photo'] ?? null) : null;
sdp_page('Authorization letter verification', '<div class="st ' . ($ok ? 'ok' : 'no') . '">' . ($ok ? '✔ ' : '✖ ') . sd_e($label) . '</div>'
    . ($ph ? '<img class="ph" src="' . $ph . '" alt="">' : '')
    . '<table><tr><td>Reference</td><td><b>' . sd_e($a['ref']) . '</b></td></tr><tr><td>Employee</td><td>' . sd_e($u['names']) . ' (' . sd_e($u['code']) . ')</td></tr><tr><td>Position</td><td>' . sd_e($u['position']) . '</td></tr>'
    . '<tr><td>Visit to</td><td>' . sd_e($a['visited']) . '</td></tr><tr><td>Location</td><td>' . sd_e($a['location']) . '</td></tr><tr><td>Period</td><td>' . sd_e(date('d M Y', strtotime($a['assignment_date']))) . ' – ' . sd_e(date('d M Y', strtotime($a['valid_until']))) . '</td></tr>'
    . '<tr><td>Approved by</td><td>' . sd_e($m['names'] ?? '—') . ' · ' . sd_e(date('d M Y', strtotime((string) $a['decided_at']))) . '</td></tr></table>');