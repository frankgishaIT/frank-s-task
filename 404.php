<?php
/**
 * NEW FILE: 404.php (project root) — "Page not found" page in the RISE MOTIVE style.
 * Shown by the web server when someone opens an address that does not exist (a mistyped link, an old bookmark,
 * a page that was removed), instead of the plain grey "404 Not Found".
 * Public page: no sign-in, no database, so it always works. It offers the way back: the previous page, the
 * Welcome page, Staff sign in, the Customer Portal and the RM Learning Centre.
 * Switched on in the web server (nginx): error_page 404 /404.php;   (local XAMPP: .htaccess ErrorDocument 404)
 */
http_response_code(404);
header('Cache-Control: no-store');
$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
$local = in_array(explode(':', $host)[0], ['localhost', '127.0.0.1'], true);
$base = $local ? rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/') : '';
$site = $local ? $base : 'https://myspace.risemotive.rw';
$logo = is_file(__DIR__ . '/assets/images/logo.png') ? $base . '/assets/images/logo.png' : (is_file(__DIR__ . '/assets/images/logo.jpg') ? $base . '/assets/images/logo.jpg' : '');
$asked = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Page not found · RISE MOTIVE</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
    :root { --rm-blue: #1E2FE0; --rm-deep: #0B1A8C; --rm-ink: #1E2333; }
    * { box-sizing: border-box; }
    html, body { margin: 0; font-family: 'Nunito Sans', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; }
    body { background: #F6F8FC; color: var(--rm-ink); min-height: 100vh; display: flex; flex-direction: column; }
    .e-head { position: relative; background: linear-gradient(100deg, var(--rm-deep) 0%, var(--rm-blue) 55%, #3D5BFF 100%); color: #fff; text-align: center; padding: 22px 16px 64px; overflow: hidden; }
    .e-head::after { content: ""; position: absolute; left: -10%; right: -10%; bottom: -40px; height: 64px; background: #F6F8FC; border-radius: 50% 50% 0 0 / 100% 100% 0 0; }
    .e-head img { width: 72px; height: 72px; object-fit: contain; filter: grayscale(1) contrast(4); mix-blend-mode: screen; }
    .e-head .n { font-weight: 800; letter-spacing: .06em; font-size: 1.3rem; margin-top: 6px; }
    main { flex: 1; display: flex; justify-content: center; align-items: flex-start; padding: 0 16px 36px; }
    .e-box { width: 100%; max-width: 620px; background: #fff; border-radius: 18px; box-shadow: 0 2px 12px rgba(16,24,64,.07); padding: 30px 28px; text-align: center; }
    .e-code { font-size: 4.2rem; font-weight: 800; line-height: 1; color: var(--rm-blue); letter-spacing: .02em; }
    h1 { font-size: 1.6rem; font-weight: 800; color: var(--rm-deep); margin: 8px 0 6px; }
    .e-box p { color: #5A6275; margin: 0 0 6px; line-height: 1.5; }
    .e-path { display: inline-block; max-width: 100%; overflow-wrap: anywhere; background: #F1F3FA; border-radius: 8px; padding: 3px 10px; font-family: ui-monospace, Consolas, monospace; font-size: .85rem; color: #3E4558; margin: 4px 0 14px; }
    .e-back { display: inline-flex; align-items: center; gap: 8px; border: 0; cursor: pointer; padding: 10px 22px; border-radius: 12px; background: var(--rm-blue); color: #fff; font: inherit; font-weight: 700; text-decoration: none; }
    .e-back:hover, .e-back:focus { background: var(--rm-deep); color: #fff; }
    .e-links { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-top: 22px; text-align: left; }
    .e-links a { display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-radius: 12px; border: 1.5px solid #E3E6F5; text-decoration: none; color: var(--rm-ink); font-weight: 700; }
    .e-links a:hover, .e-links a:focus { border-color: var(--rm-blue); background: #F7F8FF; }
    .e-links i { font-size: 1.2rem; }
    .e-links small { display: block; font-weight: 400; color: #6B7286; }
    footer { background: linear-gradient(90deg, var(--rm-deep), var(--rm-blue)); color: #fff; text-align: center; font-weight: 800; padding: 16px; }
    @media (max-width: 575.98px) { .e-links { grid-template-columns: 1fr; } .e-box { padding: 24px 18px; } .e-code { font-size: 3.4rem; } h1 { font-size: 1.3rem; } footer { font-size: .85rem; } }
</style></head><body>
<header class="e-head">
    <?php if ($logo) { ?><img src="<?= $h($logo); ?>" alt="RISE MOTIVE"><?php } ?>
    <div class="n">RISE MOTIVE</div>
</header>
<main>
    <div class="e-box">
        <div class="e-code" aria-hidden="true">404</div>
        <h1>This page was not found</h1>
        <p>The address may be mistyped, or the page has moved or no longer exists.</p>
        <?php if ($asked !== '' && $asked !== '/' && basename($asked) !== '404.php') { ?><div class="e-path" title="The address you opened"><?= $h(mb_substr($asked, 0, 120)); ?></div><?php } else { ?><div style="height:12px"></div><?php } ?>
        <div><a class="e-back" href="<?= $h($site . '/welcome.php'); ?>" onclick="if (history.length > 1 && document.referrer.indexOf(location.host) !== -1) { history.back(); return false; }"><i class="bi bi-arrow-left" aria-hidden="true"></i> Go back</a></div>
        <nav class="e-links" aria-label="Where to go">
            <a href="<?= $h($site . '/welcome.php'); ?>"><i class="bi bi-house-door-fill" style="color:#1E2FE0" aria-hidden="true"></i><span>Welcome page<small>Start here</small></span></a>
            <a href="<?= $h($site . '/login.php'); ?>"><i class="bi bi-person-badge-fill" style="color:#0B1A8C" aria-hidden="true"></i><span>Staff sign in<small>MY MOTIVE</small></span></a>
            <a href="<?= $h($site . '/portal/'); ?>"><i class="bi bi-person-heart" style="color:#0FA968" aria-hidden="true"></i><span>Customer Portal<small>Invoices, rewards, loans</small></span></a>
            <a href="<?= $h($site . '/learn/'); ?>"><i class="bi bi-mortarboard-fill" style="color:#5B3FD6" aria-hidden="true"></i><span>RM Learning Centre<small>Courses and internships</small></span></a>
        </nav>
    </div>
</main>
<footer>RISE MOTIVE · Rise Beyond Limits</footer>
</body></html>