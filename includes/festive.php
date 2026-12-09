<?php
/**
 * NEW FILE: includes/festive.php — FESTIVE SEASON LOOK (Christmas and New Year).
 * Between two dates an Admin sets (month and day, repeated every year; default 8 December to 2 January):
 *   - a string of coloured lights along the top of every page, and light falling snow (optional);
 *   - a greeting banner on the staff Dashboard and on the customer portal home page, with the person's name;
 *     it can be closed, and stays closed for that person on that device until the next day.
 * Staff pages and the customer portal can be switched on separately. Settings: modules/tools/festive.php (Admin).
 * The decorations never block a click (pointer-events: none) and the snow stops when the person's device asks
 * for reduced motion. Colours: RISE MOTIVE blue, white, Christmas red and green (no yellow).
 */

const FS_DEFAULTS = [
    'enabled' => 1, 'start_md' => '12-08', 'end_md' => '01-02',
    'title' => 'Merry Christmas & Happy New Year {year}',
    'staff_message' => "Thank you for your hard work this year. We wish you and your family a joyful Christmas and a happy New Year.\nMurakoze ku murava mwagize uyu mwaka. Tubifurije Noheli nziza n'Umwaka Mushya Muhire, mwe n'imiryango yanyu.",
    'portal_message' => "Thank you for choosing RISE MOTIVE this year. We wish you and your family a joyful Christmas and a happy New Year.\nMurakoze guhitamo RISE MOTIVE uyu mwaka. Tubifurije Noheli nziza n'Umwaka Mushya Muhire, mwe n'imiryango yanyu.",
    'snow' => 1, 'on_staff' => 1, 'on_portal' => 1,
];

function fs_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    @mysqli_query($conn, "CREATE TABLE IF NOT EXISTS festive_settings (
        id INT NOT NULL PRIMARY KEY, enabled TINYINT NOT NULL DEFAULT 1, start_md CHAR(5) NOT NULL DEFAULT '12-08', end_md CHAR(5) NOT NULL DEFAULT '01-02',
        title VARCHAR(120) NOT NULL DEFAULT '', staff_message VARCHAR(600) NOT NULL DEFAULT '', portal_message VARCHAR(600) NOT NULL DEFAULT '',
        snow TINYINT NOT NULL DEFAULT 1, on_staff TINYINT NOT NULL DEFAULT 1, on_portal TINYINT NOT NULL DEFAULT 1,
        updated_by INT NULL, updated_at DATETIME NULL)");
}

/** The settings (defaults when none are saved yet, or when the table cannot be read). */
function fs_get(?mysqli $conn): array
{
    static $cache = null;
    if ($cache !== null) { return $cache; }
    $row = null;
    if ($conn) {
        try { fs_ensure($conn); $r = @mysqli_query($conn, 'SELECT * FROM festive_settings WHERE id = 1'); $row = $r ? mysqli_fetch_assoc($r) : null; }
        catch (Throwable $e) { $row = null; }
    }
    return $cache = array_merge(FS_DEFAULTS, array_intersect_key((array) $row, FS_DEFAULTS));
}

function fs_valid_md(string $md): bool
{
    return (bool) preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $md) && checkdate((int) substr($md, 0, 2), (int) substr($md, 3, 2), 2028);
}

/** Is the season on for this date? The range may run over the new year (15 Dec to 2 Jan). */
function fs_in_season(array $s, ?string $date = null): bool
{
    if (empty($s['enabled']) || !fs_valid_md((string) $s['start_md']) || !fs_valid_md((string) $s['end_md'])) { return false; }
    $md = substr($date ?? date('Y-m-d'), 5, 5);
    $a = (string) $s['start_md']; $b = (string) $s['end_md'];
    return $a <= $b ? ($md >= $a && $md <= $b) : ($md >= $a || $md <= $b);
}

/** The New Year the greeting looks forward to: next year in December, this year in January. */
function fs_title(array $s, ?string $date = null): string
{
    $d = $date ?? date('Y-m-d');
    $year = (int) substr($d, 0, 4) + ((int) substr($d, 5, 2) >= 7 ? 1 : 0);
    return str_replace('{year}', (string) $year, (string) $s['title']);
}

/** Saves the settings from the form (Admin). Returns an error message, or null. */
function fs_save(mysqli $conn, array $p, int $uid): ?string
{
    fs_ensure($conn);
    $d = [
        'enabled' => !empty($p['enabled']) ? 1 : 0, 'snow' => !empty($p['snow']) ? 1 : 0,
        'on_staff' => !empty($p['on_staff']) ? 1 : 0, 'on_portal' => !empty($p['on_portal']) ? 1 : 0,
        'start_md' => substr(trim((string) ($p['start'] ?? '')), 5, 5), 'end_md' => substr(trim((string) ($p['end'] ?? '')), 5, 5),
        'title' => mb_substr(trim((string) ($p['title'] ?? '')), 0, 120),
        'staff_message' => mb_substr(str_replace("\r", '', trim((string) ($p['staff_message'] ?? ''))), 0, 600),
        'portal_message' => mb_substr(str_replace("\r", '', trim((string) ($p['portal_message'] ?? ''))), 0, 600),
    ];
    if (!fs_valid_md($d['start_md']) || !fs_valid_md($d['end_md'])) { return 'Choose the first and the last day of the season.'; }
    if ($d['start_md'] === $d['end_md']) { return 'The first and the last day cannot be the same.'; }
    if ($d['title'] === '') { return 'Write the greeting title.'; }
    @mysqli_query($conn, 'DELETE FROM festive_settings WHERE id = 1');
    $s = mysqli_prepare($conn, 'INSERT INTO festive_settings (id, enabled, start_md, end_md, title, staff_message, portal_message, snow, on_staff, on_portal, updated_by, updated_at)
        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())');
    mysqli_stmt_bind_param($s, 'isssssiiii', $d['enabled'], $d['start_md'], $d['end_md'], $d['title'], $d['staff_message'], $d['portal_message'], $d['snow'], $d['on_staff'], $d['on_portal'], $uid);
    mysqli_stmt_execute($s);
    return null;
}

/** The greeting banner (also used for the preview on the settings page). */
function fs_banner(array $s, string $audience, string $name, ?string $date = null, bool $closable = true): string
{
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $msg = (string) ($audience === 'portal' ? $s['portal_message'] : $s['staff_message']);
    $first = trim(explode(' ', trim($name))[0] ?? '');
    $tree = '<svg class="fs-tree" viewBox="0 0 64 72" aria-hidden="true"><path d="M32 4 L50 30 H42 L56 50 H40 V60 H24 V50 H8 L22 30 H14 Z" fill="#0B7A4B"/><rect x="28" y="60" width="8" height="10" rx="1" fill="#FFFFFF"/>'
        . '<circle cx="26" cy="28" r="3" fill="#C8102E"/><circle cx="38" cy="40" r="3" fill="#FFFFFF"/><circle cx="22" cy="46" r="3" fill="#C8102E"/><circle cx="44" cy="48" r="2.6" fill="#FFFFFF"/><circle cx="33" cy="17" r="2.6" fill="#FFFFFF"/></svg>';
    return '<section class="fs-banner" role="region" aria-label="Season\'s greetings">' . $tree
        . '<div class="fs-text"><div class="fs-title">' . $e(fs_title($s, $date)) . '</div>'
        . ($first !== '' ? '<div class="fs-hello">Dear ' . $e($first) . ',</div>' : '')
        . ($msg !== '' ? '<p class="fs-msg">' . nl2br($e($msg)) . '</p>' : '') . '</div>'
        . ($closable ? '<button type="button" class="fs-close" aria-label="Close the greeting" onclick="rmFestClose(this)">&times;</button>' : '')
        . '</section>';
}

/** Styles for the banner and the decorations (printed once). */
function fs_css(): string
{
    return '<style>
.fs-banner{position:relative;display:flex;gap:16px;align-items:center;background:#1A23B8;color:#fff;border-radius:14px;padding:14px 44px 14px 16px;margin:0 0 16px;overflow:hidden}
.fs-banner::after{content:"";position:absolute;right:-30px;top:-30px;width:120px;height:120px;border-radius:50%;background:rgba(255,255,255,.07);pointer-events:none}
.fs-tree{width:46px;height:52px;flex:0 0 auto}
.fs-text{min-width:0}
.fs-title{font-weight:700;font-size:1.05rem;line-height:1.3}
.fs-hello{font-size:.85rem;opacity:.9;margin-top:2px}
.fs-msg{margin:4px 0 0;font-size:.85rem;line-height:1.45;color:#E4E7FF}
.fs-close{position:absolute;top:6px;right:8px;width:32px;height:32px;border:0;border-radius:8px;background:transparent;color:#fff;font-size:22px;line-height:1;cursor:pointer}
.fs-close:hover,.fs-close:focus{background:rgba(255,255,255,.15)}
.fs-lights{position:fixed;left:0;right:0;top:0;height:10px;z-index:1060;pointer-events:none;
 background:radial-gradient(circle at 10px 5px,#C8102E 3px,transparent 3.5px) 0 0/80px 10px repeat-x,radial-gradient(circle at 30px 5px,#0B7A4B 3px,transparent 3.5px) 0 0/80px 10px repeat-x,
 radial-gradient(circle at 50px 5px,#FFFFFF 3px,transparent 3.5px) 0 0/80px 10px repeat-x,radial-gradient(circle at 70px 5px,#1E2FE0 3px,transparent 3.5px) 0 0/80px 10px repeat-x;
 filter:drop-shadow(0 0 2px rgba(0,0,0,.25));animation:fsTwinkle 2.4s ease-in-out infinite}
@keyframes fsTwinkle{50%{opacity:.55}}
.fs-snow{position:fixed;inset:0;z-index:1059;pointer-events:none;overflow:hidden}
.fs-snow i{position:absolute;top:-12px;width:6px;height:6px;border-radius:50%;background:#fff;box-shadow:0 0 2px rgba(30,47,224,.45);opacity:.85;animation:fsFall linear infinite}
@keyframes fsFall{to{transform:translate3d(30px,105vh,0)}}
@media (prefers-reduced-motion:reduce){.fs-snow{display:none}.fs-lights{animation:none}}
@media print{.fs-lights,.fs-snow,.fs-banner{display:none!important}}
@media (max-width:575.98px){.fs-tree{width:36px;height:40px}.fs-banner{padding:12px 40px 12px 12px;gap:10px}}
</style>';
}

/**
 * Everything the season adds to a page: printed right after <body> by includes/header.php (staff) and
 * includes/portal_layout.php (customers). Empty out of season, or when switched off for that side.
 */
function fs_render(?mysqli $conn, string $audience, string $name = '', bool $withBanner = false): string
{
    try {
        $s = fs_get($conn);
        if (!fs_in_season($s) || empty($s[$audience === 'portal' ? 'on_portal' : 'on_staff'])) { return ''; }
        $h = fs_css() . '<div class="fs-lights" aria-hidden="true"></div>';
        if (!empty($s['snow'])) {
            $h .= '<div class="fs-snow" aria-hidden="true">';
            for ($i = 0; $i < 18; $i++) {
                $left = ($i * 37 + 11) % 100; $dur = 9 + ($i * 7) % 8; $delay = -(($i * 13) % 17); $size = 4 + ($i % 3) * 2;
                $h .= '<i style="left:' . $left . '%;width:' . $size . 'px;height:' . $size . 'px;animation-duration:' . $dur . 's;animation-delay:' . $delay . 's"></i>';
            }
            $h .= '</div>';
        }
        if ($withBanner) {
            $key = 'rmFestClosed' . date('Ymd');
            $h .= '<template id="fsBannerTpl">' . fs_banner($s, $audience, $name) . '</template>'
                . '<script>(function(){var K=' . json_encode($key) . ';function closed(){try{return localStorage.getItem(K)==="1";}catch(e){return false;}}'
                . 'window.rmFestClose=function(b){try{localStorage.setItem(K,"1");}catch(e){}var s=b.closest(".fs-banner");if(s){s.remove();}};'
                . 'document.addEventListener("DOMContentLoaded",function(){if(closed()){return;}var t=document.getElementById("fsBannerTpl");if(!t){return;}'
                . 'var host=document.querySelector(".p-main")||document.querySelector(".content")||document.body;var n=t.content.firstElementChild.cloneNode(true);'
                . 'var anchor=host.querySelector(":scope > .topbar, :scope > .rm-topbar, :scope > header");if(anchor){anchor.after(n);}else{host.prepend(n);}});})();</script>';
        }
        return $h;
    } catch (Throwable $e) {
        return ''; // decorations are never worth breaking a page for
    }
}