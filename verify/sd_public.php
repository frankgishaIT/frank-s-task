<?php
/** NEW FILE: verify/sd_public.php — start and frame of the PUBLIC verification pages (no login, no session, nothing confidential). */
if (!defined('RM_OS_ALLOW_GUEST')) { define('RM_OS_ALLOW_GUEST', true); }
date_default_timezone_set('Africa/Kigali');
require __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/staff_docs.php';
/** @var mysqli $conn */
sd_ensure($conn);
header('X-Robots-Tag: noindex, nofollow'); header('X-Frame-Options: DENY'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store');
/** Simple rate limit per IP (verification lookups), to discourage guessing. */
function sdp_limit(mysqli $conn): void
{
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); $since = date('Y-m-d H:i:s', time() - 600);
    $s = mysqli_prepare($conn, "SELECT COUNT(*) FROM sd_log WHERE action = 'verified' AND ip = ? AND created_at > ?"); mysqli_stmt_bind_param($s, 'ss', $ip, $since); mysqli_stmt_execute($s);
    if ((int) mysqli_fetch_row(mysqli_stmt_get_result($s))[0] > 60) { http_response_code(429); sdp_page('Too many checks', '<p>Please try again in a few minutes.</p>'); }
}
function sdp_page(string $title, string $body): void
{
    $logo = de_company_logo_uri();
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . sd_e($title) . ' · RISE MOTIVE</title>'
        . '<style>body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#F4F6FB;margin:0;color:#1E2333}.w{max-width:460px;margin:24px auto;padding:0 12px}.c{background:#fff;border-radius:16px;box-shadow:0 4px 18px rgba(15,20,50,.08);overflow:hidden}'
        . '.h{background:#0B1A8C;color:#fff;padding:14px 16px;display:flex;align-items:center;gap:10px}.h img{height:38px;border-radius:6px}.b{padding:16px}.ok{background:#E7F6EE;color:#0A7A4B}.no{background:#FDECEC;color:#B42318}.st{font-weight:700;padding:10px 12px;border-radius:10px;margin-bottom:12px;font-size:15px}'
        . 'table{width:100%;border-collapse:collapse;font-size:14px}td{padding:6px 4px;border-bottom:1px solid #EEF0F5;vertical-align:top}td:first-child{color:#5B6275;width:42%}.ph{width:110px;height:132px;object-fit:cover;border-radius:10px;border:1px solid #DDE2F0;display:block;margin:0 auto 12px}.f{font-size:12px;color:#8A90A2;text-align:center;margin:12px 0}</style></head><body><div class="w"><div class="c"><div class="h">'
        . ($logo ? '<img src="' . $logo . '" alt="">' : '') . '<div><b>RISE MOTIVE Ltd</b><div style="font-size:12px;opacity:.85">' . sd_e($title) . '</div></div></div><div class="b">' . $body . '</div></div><div class="f">Official verification page of RISE MOTIVE Ltd · checked ' . date('d M Y H:i') . '</div></div></body></html>';
    exit;
}