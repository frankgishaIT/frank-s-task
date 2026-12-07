<?php
$currentPath = $_SERVER['REQUEST_URI'] ?? '';
function navActive($segment, $currentPath) {
    return str_contains($currentPath, $segment) ? 'active' : '';
}
$userName = $_SESSION['user_name'] ?? 'Admin';
$initials = strtoupper(substr($userName, 0, 1) . (strpos($userName, ' ') !== false ? substr($userName, strpos($userName, ' ') + 1, 1) : ''));
// Profile photo (optional). Falls back to the icon when none is set.
$userPhotoUrl = null;
try {
    $photoUserId = current_user_id();
    $photoStmt = mysqli_prepare($conn, 'SELECT photo FROM users WHERE id = ?');
    mysqli_stmt_bind_param($photoStmt, 'i', $photoUserId);
    mysqli_stmt_execute($photoStmt);
    $photoRow = mysqli_fetch_assoc(mysqli_stmt_get_result($photoStmt));
    if (!empty($photoRow['photo'])) {
        $userPhotoUrl = BASE_URL . '/assets/uploads/users/' . rawurlencode(basename($photoRow['photo']));
    }
} catch (Throwable $photoError) { // FIXED: not $e (pages use $e)
    $userPhotoUrl = null; // photo column not added yet
}
?>

<!-- CHANGED (Task 5): NO yellow anywhere in MY MOTIVE. Every Bootstrap "warning" style (buttons, outline buttons,
     badges, alerts, text, backgrounds, borders, table rows) uses the approved colours only: blue, with white or
     black text. It applies to every page that has the sidebar, including pages not edited one by one. -->
<style>
    :root { --rm-warning-badge: #1E2FE0; --rm-blue: #1E2FE0; --rm-blue-light: #EEF3FF; --rm-black: #1E2333; }
    .badge.bg-warning, .badge.bg-warning.text-dark { background-color: var(--rm-warning-badge) !important; color: #FFFFFF !important; }
    .btn-warning, .rm-btn-warning, .btn-warning:focus, .rm-btn-warning:focus {
        background-color: var(--rm-blue) !important; border-color: var(--rm-blue) !important; color: #FFFFFF !important; }
    .btn-warning:hover, .rm-btn-warning:hover { background-color: #1726B8 !important; border-color: #1726B8 !important; color: #FFFFFF !important; }
    .btn-outline-warning { color: var(--rm-blue) !important; border-color: var(--rm-blue) !important; background-color: #FFFFFF !important; }
    .btn-outline-warning:hover { color: #FFFFFF !important; background-color: var(--rm-blue) !important; }
    .alert-warning { background-color: var(--rm-blue-light) !important; border-color: #C7D2FE !important; color: var(--rm-black) !important; }
    .text-warning { color: var(--rm-blue) !important; }
    .bg-warning:not(.badge) { background-color: var(--rm-blue-light) !important; color: var(--rm-black) !important; }
    .border-warning { border-color: var(--rm-blue) !important; }
    .table-warning, .table-warning > td, .table-warning > th { --bs-table-bg: var(--rm-blue-light); background-color: var(--rm-blue-light) !important; }
</style>
<?php
require_once __DIR__ . '/rm_org.php';
$rmCompactUi = rm_is_rise_motive(); // Task 5: RISE MOTIVE only (other organizations keep their interface)
if ($rmCompactUi) { ?>
<!-- NEW (Task 5): compact, consistent action buttons and a responsive layout on every page (RISE MOTIVE only). -->
<style>
    td .rm-btn, td .btn, .rm-btn-sm, .btn-sm {
        padding: .28rem .6rem !important; font-size: .8125rem !important; line-height: 1.25 !important;
        min-height: 32px; border-radius: 8px !important; display: inline-flex; align-items: center; gap: .25rem; }
    td .rm-btn i, td .btn i { font-size: .85rem; }
    td.text-nowrap > * + *, td > form.d-inline + *, td > a + a { margin-left: 4px; }
    td form.d-inline { display: inline-flex !important; }
    .rm-btn { padding: .5rem 1rem; font-size: .9rem; }
    .rm-actions-menu .dropdown-item { cursor: pointer; font-size: .875rem; padding: .45rem 1rem; }
    .rm-actions-menu form { margin: 0; }
    .rm-kebab { min-width: 36px; min-height: 34px; }
    @media (max-width: 767.98px) {
        .content h2 { font-size: 1.35rem; }
        .content .d-flex.justify-content-between { flex-wrap: wrap; gap: .5rem; }
        .content .d-flex.justify-content-between > .d-flex { flex-wrap: wrap; }
        .rm-modal { width: calc(100% - 16px) !important; max-width: none !important; }
        .rm-modal-body { padding: 14px !important; }
        .card-body.p-4 { padding: 1rem !important; }
        .table { font-size: .85rem; }
    }
</style>
<?php } ?>

<div class="sidebar">

    <h3>
        <img src="<?= BASE_URL ?>/assets/images/logo.jpg"
             alt="Rise Motive Logo"
             style="width:36px; height:36px; object-fit:contain; vertical-align:middle; margin-right:8px; border-radius:8px;">
        MY MOTIVE
    </h3>

    <?php
    // CHANGED (spec 18, Tasks 2 and 3): the modules are grouped in 11 collapsible categories, with pending-item badges.
    // Same links, routes and permissions as before; see includes/nav_menu.php and includes/nav_badges.php.
    try { require_once __DIR__ . '/nav_menu.php'; echo nm_render($conn, $currentPath); }
    catch (Throwable $navError) { error_log('sidebar menu: ' . $navError->getMessage()); echo '<a href="../dashboard/index.php"><i class="bi bi-house-door-fill"></i> Dashboard</a>'; }
    ?>
    <style>
        .rm-nav { padding: 0 0 6px; }
        .rm-nav-cat { margin: 1px 0; }
        .rm-nav-head { all: unset; box-sizing: border-box; display: flex; align-items: center; gap: 10px; width: calc(100% - 20px); margin: 2px 10px;
            padding: 9px 14px 9px 16px; border-radius: 10px; cursor: pointer; color: rgba(255,255,255,.85); font-size: 13px; font-weight: 600; letter-spacing: .01em; }
        .rm-nav-head:hover, .rm-nav-head:focus-visible { background: rgba(255,255,255,.06); color: #fff; }
        .rm-nav-head:focus-visible { outline: 2px solid rgba(255,255,255,.5); }
        .rm-nav-cat.has-active > .rm-nav-head { color: #fff; }
        .rm-nav-label { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .rm-nav-chev { font-size: 11px; opacity: .6; transition: transform .2s; }
        .rm-nav-cat.open > .rm-nav-head .rm-nav-chev { transform: rotate(180deg); }
        .rm-nav-items { display: none; padding: 0 0 4px; }
        .rm-nav-cat.open > .rm-nav-items { display: block; }
        .sidebar .rm-nav-items a { padding: 8px 14px 8px 30px; font-size: 13.5px; margin: 1px 10px; }
        .rm-nb { display: inline-flex; align-items: center; justify-content: center; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 9px;
            background: #DC2626; color: #fff; font-size: 10.5px; font-weight: 700; line-height: 1; flex: 0 0 auto; }
        .rm-nb[hidden] { display: none; }
        .rm-nb-new { box-shadow: 0 0 0 2px rgba(255,255,255,.85); }
        .rm-nav-cat.open > .rm-nav-head .rm-nb-cat { opacity: .85; }
    </style>
    <script>
    (function () {
        var nav = document.currentScript.previousElementSibling.previousElementSibling;
        if (!nav || !nav.classList.contains('rm-nav')) { nav = document.querySelector('.rm-nav'); }
        if (!nav) { return; }
        // one category open at a time
        nav.addEventListener('click', function (ev) {
            var head = ev.target.closest('.rm-nav-head'); if (!head) { return; }
            var cat = head.parentElement, wasOpen = cat.classList.contains('open');
            nav.querySelectorAll('.rm-nav-cat.open').forEach(function (c) { c.classList.remove('open'); c.firstElementChild.setAttribute('aria-expanded', 'false'); });
            if (!wasOpen) { cat.classList.add('open'); head.setAttribute('aria-expanded', 'true'); }
        });
        // counters refresh by themselves (every 60 s, and when the employee comes back to the tab)
        function paint(counts) {
            nav.querySelectorAll('.rm-nav-cat').forEach(function (cat) {
                var tot = 0, totNew = 0;
                cat.querySelectorAll('.rm-nav-items .rm-nb').forEach(function (b) {
                    var c = counts[b.getAttribute('data-nb')] || {n: 0, new: 0};
                    set(b, c.n, c.new); tot += c.n; totNew += c.new;
                });
                set(cat.querySelector('.rm-nb-cat'), tot, totNew);
            });
        }
        function set(b, n, nw) {
            if (!b) { return; }
            b.textContent = n > 99 ? '99+' : n; b.hidden = n <= 0; b.classList.toggle('rm-nb-new', nw > 0);
            b.title = n + ' pending' + (nw > 0 ? ', ' + nw + ' new since you last opened it' : '');
        }
        var busy = false;
        function refresh() {
            if (busy || document.hidden) { return; } busy = true;
            fetch('../dashboard/nav_counts.php', {credentials: 'same-origin', headers: {'Accept': 'application/json'}})
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (j) { if (j && j.counts) { paint(j.counts); } })
                .catch(function () {}).then(function () { busy = false; });
        }
        setInterval(refresh, 60000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });
        var act = nav.querySelector('a.active'); if (act && act.scrollIntoView) { try { act.scrollIntoView({block: 'nearest'}); } catch (e) {} }
    })();
    </script>

    <div style="border-top:1px solid rgba(255,255,255,.08); margin:14px 10px 10px; padding-top:14px;">

        <div style="display:flex; align-items:center; gap:10px; padding:0 22px 12px;">
            <div style="width:34px; height:34px; border-radius:50%; background:var(--accent-blue); color:#fff; display:flex; align-items:center; justify-content:center; font-size:13px; font-weight:600; flex-shrink:0; overflow:hidden;">
            <?php if ($userPhotoUrl) { ?>
            <img src="<?= htmlspecialchars($userPhotoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" style="width:100%; height:100%; object-fit:cover; display:block;">
            <?php } else { ?>
           <?= htmlspecialchars($initials ?: 'A', ENT_QUOTES, 'UTF-8'); ?>
          <?php } ?>
               </div>
            <div style="min-width:0;">
                <div style="color:#fff; font-size:13px; font-weight:500; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                    <?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div style="color:rgba(255,255,255,.5); font-size:11px;">Signed in</div>
            </div>
        </div>

        <a href="../../logout.php" style="color:rgba(255,255,255,.6);">
            <i class="bi bi-box-arrow-right"></i> Logout
        </a>

    </div>

</div>

<div class="content">

    <div class="topbar">
        <button class="menu-toggle-btn" onclick="toggleSidebar()" aria-label="Toggle menu">
            <i class="bi bi-list"></i>
        </button>
        <?php $searchScope = $pageSearchScope ?? 'all'; ?>
        <form class="topbar-search" method="GET" action="../search/index.php" id="topbarSearchForm" autocomplete="off">
            <i class="bi bi-search"></i>
            <input type="hidden" name="scope" id="topbarSearchScope" value="<?= htmlspecialchars($searchScope, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="search" enterkeyhint="search" name="q" id="topbarSearchInput" aria-label="Search" placeholder="Search anything..." value="<?= htmlspecialchars($_GET['q'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" autocomplete="off">
        </form>
        <div class="topbar-icons">
            <?php
            $notifUserId = current_user_id();

            $unreadStatement = mysqli_prepare($conn, 'SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0');
            mysqli_stmt_bind_param($unreadStatement, 'i', $notifUserId);
            mysqli_stmt_execute($unreadStatement);
            $unreadCount = (int) mysqli_fetch_assoc(mysqli_stmt_get_result($unreadStatement))['c'];

            $recentStatement = mysqli_prepare($conn, 'SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 6');
            mysqli_stmt_bind_param($recentStatement, 'i', $notifUserId);
            mysqli_stmt_execute($recentStatement);
            $recentNotifications = mysqli_stmt_get_result($recentStatement);
            ?>
            <!-- NEW (Multi-branch): the branch you are working in (Company View or one branch). Checked on the server. -->
            <?php if (isset($conn) && $conn instanceof mysqli) { try { require_once __DIR__ . '/branch_helpers.php'; echo br_switcher_html($conn); } catch (Throwable $brSwitchError) { error_log('branch switcher: ' . $brSwitchError->getMessage()); } } ?>
            <!-- NEW (Work Timetable): the OFFICIAL MY MOTIVE time, from the server (Africa/Kigali), on every page -->
            <a href="../timetable/my.php" class="rm-official-clock" title="Official MY MOTIVE time (server, Africa/Kigali, UTC+2). Your device clock is not used.">
                <i class="bi bi-clock"></i>
                <span class="rm-official-clock-time" data-rm-clock><?= date('H:i:s'); ?></span>
                <span class="rm-official-clock-date" data-rm-clock="date"><?= date('D, d M Y'); ?></span>
            </a>
            <div class="dropdown">
                <a href="#" class="topbar-icon-btn" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-bell"></i>
                    <?php if ($unreadCount > 0) { ?>
                        <span class="topbar-badge"><?= $unreadCount > 9 ? '9+' : $unreadCount; ?></span>
                    <?php } ?>
                </a>
                <div class="dropdown-menu dropdown-menu-end p-0 shadow" style="width:320px; max-height:400px; overflow-y:auto;">
                    <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom gap-2">
                        <strong class="small">Notifications<?= $unreadCount > 0 ? ' <span class="badge bg-danger">' . $unreadCount . ' new</span>' : ''; ?></strong>
                        <span class="d-flex align-items-center gap-2">
                            <?php if ($unreadCount > 0) { ?>
                            <!-- NEW: mark all as read, from the bell menu -->
                            <form method="POST" action="../notifications/action.php" class="d-inline m-0">
                                <input type="hidden" name="action" value="mark_all">
                                <button type="submit" class="btn btn-link btn-sm p-0 small text-decoration-none">Mark all as read</button>
                            </form>
                            <?php } ?>
                            <a href="../notifications/index.php" class="small">View all</a>
                        </span>
                    </div>
                    <?php if (mysqli_num_rows($recentNotifications) === 0) { ?>
                        <div class="text-muted small text-center py-3">No notifications yet.</div>
                    <?php } ?>
                    <?php while ($n = mysqli_fetch_assoc($recentNotifications)) { ?>
                        <a href="../notifications/open.php?id=<?= (int) $n['id']; ?>"
                           class="dropdown-item py-2" style="white-space:normal; <?= $n['is_read'] ? '' : 'background:#EEF3FF; border-left:3px solid #1E2FE0;'; ?>">
                            <!-- CHANGED: unread notifications stand out (blue background, bar and dot) -->
                            <div class="<?= $n['is_read'] ? 'fw-normal' : 'fw-bold'; ?> small">
                                <?php if (!$n['is_read']) { ?><span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#1E2FE0;margin-right:6px;"></span><?php } ?><?= htmlspecialchars($n['title'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="text-muted small"><?= htmlspecialchars(mb_strimwidth($n['message'], 0, 80, '…'), ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="text-muted" style="font-size:11px;"><?= date('d M, H:i', strtotime($n['created_at'])); ?></div>
                        </a>
                    <?php } ?>
                </div>
            </div>
            <div class="dropdown">
        <div class="topbar-org dropdown-toggle" role="button" data-bs-toggle="dropdown" aria-expanded="false" style="cursor:pointer;">
        <div class="topbar-org-avatar">
       <?php if ($userPhotoUrl) { ?>
       <img src="<?= htmlspecialchars($userPhotoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="" style="width:100%; height:100%; object-fit:cover; display:block;">
        <?php } else { ?>
        <i class="bi bi-building"></i>
        <?php } ?>
        </div>
        <span class="d-none d-md-inline"><?= htmlspecialchars($_SESSION['user_name'] ?? 'Account', ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
    <ul class="dropdown-menu dropdown-menu-end">
        <li><a class="dropdown-item" href="../users/profile.php"><i class="bi bi-person-circle me-2"></i>Profile</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item text-danger" href="../../logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
    </ul>
</div>
        </div>
    </div>

<!-- NEW: every long dropdown (8+ choices) becomes a type-to-search box, on every page -->
<script src="<?= BASE_URL ?>/includes/searchable_select.js?v=1"></script>
<script src="<?= BASE_URL ?>/includes/rm_clock.js?v=1" data-base="<?= htmlspecialchars(rtrim((string) BASE_URL, '/'), ENT_QUOTES, 'UTF-8'); ?>" data-server-ms="<?= (int) round(microtime(true) * 1000); ?>"></script><!-- NEW: official server clock (Work Timetable) -->
<script src="<?= BASE_URL ?>/includes/rm_session.js?v=1" data-base="<?= htmlspecialchars(rtrim((string) BASE_URL, '/'), ENT_QUOTES, 'UTF-8'); ?>"></script><!-- NEW: 30-minute inactivity timeout -->
<?php if (!empty($rmCompactUi)) { ?><script src="<?= BASE_URL ?>/includes/rm_ui.js?v=1"></script><?php } // Task 5: three-dot menus on small screens ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Live-search: types into the topbar box, filters the CURRENT page's own
    // table in place. No dropdown, no popup — just the table you're already
    // looking at, narrowed down to matches as you type.
    //
    // A module page opts in by wrapping its listing table in
    // <div id="pageResultsContainer"> ... </div>, and (optionally) wrapping
    // its pagination in <div id="pageResultsPagination"> ... </div>.
    // Pages that haven't been wired up yet simply don't have this element,
    // so typing does nothing live there — Enter still runs the full search.
    //
    // This has to wait for DOMContentLoaded: this script sits in sidebar.php,
    // which is included near the TOP of every page, before the module's own
    // table markup (output further down by e.g. departments/index.php) has
    // even reached the browser yet. Without waiting, getElementById would
    // always return null.

    const input = document.getElementById('topbarSearchInput');
    const scopeField = document.getElementById('topbarSearchScope');
    const resultsContainer = document.getElementById('pageResultsContainer');
    const paginationContainer = document.getElementById('pageResultsPagination');

    if (!input || !resultsContainer) return;

    resultsContainer.style.transition = 'opacity 0.1s ease';

    const originalHTML = resultsContainer.innerHTML;
    let debounceTimer = null;
    let currentRequest = null;

    function restoreOriginal() {
        resultsContainer.innerHTML = originalHTML;
        if (paginationContainer) {
            paginationContainer.style.display = '';
        }
    }

    function runSearch(query) {
        if (currentRequest) currentRequest.abort();
        const controller = new AbortController();
        currentRequest = controller;

        if (paginationContainer) {
            paginationContainer.style.display = 'none';
        }

        resultsContainer.style.opacity = '0.5';

        fetch('../search/live.php?q=' + encodeURIComponent(query) + '&scope=' + encodeURIComponent(scopeField.value), {
            signal: controller.signal
        })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                resultsContainer.style.opacity = '1';
                if (data.empty) {
                    // CHANGED: the typed text is inserted as plain text, never as HTML. Before, typing
                    // something like <img src=x onerror=...> in the search box ran it as code.
                    const msg = document.createElement('div');
                    msg.className = 'text-center text-muted py-5';
                    msg.textContent = 'No matches found for "' + query + '".';
                    resultsContainer.innerHTML = '';
                    resultsContainer.appendChild(msg);
                } else {
                    resultsContainer.innerHTML = data.html;
                }
            })
            .catch(function (err) {
                if (err.name !== 'AbortError') {
                    resultsContainer.style.opacity = '1';
                    resultsContainer.innerHTML = '<div class="text-center text-muted py-5">Search failed. Please try again.</div>';
                }
            });
    }

    input.addEventListener('input', function () {
        const query = input.value.trim();
        clearTimeout(debounceTimer);

        if (query.length === 0) {
            resultsContainer.style.opacity = '1';
            restoreOriginal();
            return;
        }

        // Fire almost immediately — just enough delay to avoid firing twice
        // for the same keystroke, not enough to feel like a wait.
        debounceTimer = setTimeout(function () {
            runSearch(query);
        }, 120);
    });

    // Live search already updates this table as you type, so there's no
    // reason to send Enter off to the old separate "search everything" page
    // (which isn't scoped to this module and can show unrelated matches).
    const form = document.getElementById('topbarSearchForm');
    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
        });
    }
});
</script>