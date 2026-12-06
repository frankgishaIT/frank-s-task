<?php
/** NEW FILE: queue/sq_public.php — start and frame of the PUBLIC RM Service Queue pages (no login, nothing confidential). */
if (!defined('RM_OS_ALLOW_GUEST')) { define('RM_OS_ALLOW_GUEST', true); }
date_default_timezone_set('Africa/Kigali');
require __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/service_queue.php';
/** @var mysqli $conn */
sq_ensure($conn);
header('X-Frame-Options: DENY'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store');

/** Signed form time: the form must be at least 3 seconds old and less than 2 hours (simple protection against robots). */
function sqp_key(mysqli $conn): string
{
    $k = sq_setting($conn, 'form_key');
    if ($k === '') { $k = bin2hex(random_bytes(16)); sq_setting_set($conn, 'form_key', $k); }
    return $k;
}
function sqp_stamp(mysqli $conn): string { $t = (string) time(); return $t . '.' . substr(hash_hmac('sha256', $t, sqp_key($conn)), 0, 20); }
function sqp_stamp_ok(mysqli $conn, string $v): bool
{
    [$t, $h] = array_pad(explode('.', $v, 2), 2, '');
    return ctype_digit($t) && hash_equals(substr(hash_hmac('sha256', $t, sqp_key($conn)), 0, 20), $h) && time() - (int) $t >= 3 && time() - (int) $t <= 7200;
}
function sqp_page(string $title, string $body, bool $refresh = false): void
{
    $logo = '';
    try { require_once __DIR__ . '/../includes/doc_engine.php'; $logo = de_company_logo_uri(); } catch (Throwable $e) { $logo = ''; }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . ($refresh ? '<meta http-equiv="refresh" content="60">' : '')
        . '<meta name="robots" content="noindex"><title>' . sq_e($title) . ' · RISE MOTIVE</title><style>'
        . 'body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#F4F6FB;margin:0;color:#1E2333}.w{max-width:480px;margin:20px auto;padding:0 12px}.c{background:#fff;border-radius:14px;box-shadow:0 2px 10px rgba(16,24,64,.08);overflow:hidden}'
        . '.h{background:#0B1A8C;color:#fff;padding:14px 16px;display:flex;align-items:center;gap:10px}.h img{height:38px;border-radius:6px;background:#fff}.b{padding:16px}label{display:block;font-size:13px;color:#4A5168;margin:10px 0 3px}'
        . 'input,select,textarea{width:100%;box-sizing:border-box;padding:10px;border:1px solid #D5DAE6;border-radius:9px;font-size:15px;font-family:inherit;background:#fff}button,.btn{display:inline-block;background:#1E2FE0;color:#fff;border:0;border-radius:9px;padding:11px 16px;font-size:15px;font-weight:600;text-decoration:none;cursor:pointer}'
        . '.btn2{background:#fff;color:#B42318;border:1px solid #F0C4C0}.err{background:#FDECEC;color:#B42318;padding:9px 11px;border-radius:9px;font-size:14px;margin-bottom:8px}.muted{color:#6B7287;font-size:13px}.big{font-size:26px;font-weight:800;letter-spacing:.02em}'
        . 'table{width:100%;border-collapse:collapse;font-size:14px}td{padding:7px 4px;border-bottom:1px solid #EEF0F5;vertical-align:top}td:first-child{color:#5B6275;width:44%}.hp{position:absolute;left:-5000px}'
        . '.st{display:inline-block;padding:3px 10px;border-radius:12px;font-weight:700;font-size:13px;background:#E8EDFD;color:#1E2FE0}.steps{display:flex;gap:4px;margin:12px 0}.steps div{flex:1;height:6px;border-radius:3px;background:#E3E7F2}.steps .on{background:#1E2FE0}'
        . '</style></head><body><div class="w"><div class="c"><div class="h">' . ($logo ? '<img src="' . $logo . '" alt="">' : '') . '<div><b>RISE MOTIVE Ltd</b><div style="font-size:12px;opacity:.85">' . sq_e($title) . '</div></div></div><div class="b">'
        . $body . '</div></div><p class="muted" style="text-align:center">RM Service Queue · RISE MOTIVE Ltd</p></div></body></html>';
    exit;
}