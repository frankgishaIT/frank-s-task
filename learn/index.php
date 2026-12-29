<?php
/** NEW FILE: learn/index.php — RM Learning Centre public HOME page (no login). */
require __DIR__ . '/lc_public.php';
lcp_track_source();
$courses = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_courses WHERE status IN ('" . implode("','", LC_PUBLIC_VISIBLE) . "') ORDER BY (status = 'Applications Open') DESC, published_at DESC LIMIT 6"), MYSQLI_ASSOC);
$intakes = mysqli_fetch_all(mysqli_query($conn, "SELECT i.*, c.title, c.code FROM lc_intakes i JOIN lc_courses c ON c.id = i.course_id WHERE i.status = 'Open' AND c.status IN ('Published', 'Applications Open')
    AND i.start_date >= '" . date('Y-m-d') . "' AND (i.apply_close IS NULL OR i.apply_close >= '" . date('Y-m-d') . "') ORDER BY i.start_date LIMIT 8"), MYSQLI_ASSOC);
$branches = array_filter(lc_training_branches($conn), function ($b) { return $b['enabled']; });
$modes = [];
foreach ($courses as $c) { foreach (array_filter(explode(',', (string) $c['modes'])) as $m) { $modes[$m] = true; } }
$ben = lc_lines(lc_setting($conn, 'benefits'));
// NEW (batch 77): the second cycle of the slider — online learning and examination preparation
$online = [
    ['Prepare for Your Provisional Driving Test Online', 'Practise and assess your readiness for the provisional driving examination online.'],
    ['Prepare for Job Recruitment Tests Online', 'Practise online employment examinations and improve your readiness for recruitment assessments.'],
    ['Learn Digital Skills Online', 'Develop practical digital skills through structured online learning.'],
    ['Practise and Test Your Knowledge Online', 'Complete exercises, assessments and practical activities to measure your progress.'],
    ['Build Practical Competencies', 'Learn, practise and demonstrate what you can actually do.'],
];
$h1 = lc_e(lc_setting($conn, 'tagline'));
$h1 = preg_replace('/\b(Verified\.?|Skilled\.?)/', '<span class="hl">$1</span>', $h1, 1); // the highlighted word of the approved design
lcp_header($conn, ['url' => lc_public_base($conn) . '/', 'image' => lc_public_base($conn) . '/asset.php?f=lc-logo-591.jpg']);
?>
<style>
/* ---- NEW (batch 77): homepage hero with the student photo and the animated "Why learn with us" slider ---- */
.lc-hero.home { padding: 22px 0 0; overflow: hidden; position: relative; }
.lc-hero.home h1 { font-size: 1.75rem; line-height: 1.15; margin-bottom: .6rem; } .lc-hero.home h1 .hl { color: #8FE3FF; }
.lc-hero.home .lead { max-width: 34rem; }
.lc-hero.home .cta .btn { padding: .6rem 1.1rem; }
.lc-hero.home .cta .btn-light { color: var(--d); } .lc-hero.home .cta .btn-light:hover { background: #E8EDFF; }
.lc-hero.home .cta .btn-outline-light:hover { color: var(--d); }
.lc-hero .ticks { display: flex; flex-wrap: wrap; gap: 6px 14px; margin-top: 14px; font-size: var(--fs-sm); color: rgba(255,255,255,.9); } .lc-hero .ticks span { display: inline-flex; align-items: center; gap: 5px; } .lc-hero .ticks .lci { color: #8FE3FF; }
.lc-photo { position: relative; display: flex; justify-content: center; align-items: flex-end; margin-top: 18px; }
.lc-photo::before { content: ''; position: absolute; width: 78%; aspect-ratio: 1; border-radius: 50%; left: 11%; bottom: 14%; background: radial-gradient(circle at 50% 45%, rgba(255,255,255,.22), rgba(255,255,255,.06) 62%, transparent 70%); }
.lc-photo img { position: relative; display: block; width: 100%; max-width: 280px; height: auto; -webkit-mask-image: linear-gradient(to right, transparent 0, #000 8%); mask-image: linear-gradient(to right, transparent 0, #000 8%); }
.lc-why { color: var(--ink); margin: 18px 0 22px; }
.lc-why .hd { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; } .lc-why .hd .ic { width: 30px; height: 30px; border-radius: 8px; background: var(--b); color: #fff; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
.lc-why .hd .ttl { font-weight: 700; color: var(--d); font-size: var(--fs-base); line-height: 1.2; flex: 1; min-width: 0; }
.lc-why .ctl { display: none; gap: 4px; } .lc-why.js .ctl { display: flex; } .lc-why .ctl button { width: 30px; height: 30px; border: 1px solid var(--line); background: #fff; border-radius: 8px; color: var(--d); display: inline-flex; align-items: center; justify-content: center; padding: 0; }
.lc-why .ctl button:hover { background: var(--soft); } .lc-why .ctl button:focus-visible { outline: 2px solid var(--b); outline-offset: 1px; } .lc-why .ctl .lci { width: 16px; height: 16px; }
.lc-why .slides { position: relative; } .lc-why.js .slides { display: flex; align-items: center; } .lc-why .sl { display: flex; gap: 10px; align-items: flex-start; padding: 6px 0; }
.lc-why .sl .lci { color: var(--g); width: 1.35em; height: 1.35em; margin-top: .05em; } .lc-why .sl .t { font-weight: 700; color: var(--ink); line-height: 1.35; } .lc-why .sl .d { color: var(--muted); font-size: var(--fs-sm); margin-top: 2px; }
.lc-why .sl .t { font-size: 1.02rem; } .lc-why.js .sl { position: absolute; left: 0; right: 0; top: 50%; opacity: 0; transform: translateY(calc(-50% + 10px)); visibility: hidden; transition: opacity .45s ease, transform .45s ease, visibility 0s .45s; }
.lc-why.js .sl.on { position: relative; top: auto; width: 100%; opacity: 1; transform: none; visibility: visible; transition: opacity .45s ease, transform .45s ease; }
.lc-why .cyc { display: none; } .lc-why.js .cyc { display: block; }
.lc-why .dots { display: flex; gap: 5px; align-items: center; margin-top: 10px; } .lc-why .dots button { width: 8px; height: 8px; border-radius: 4px; border: 0; padding: 0; background: #CBD3EE; transition: width .3s, background .3s; }
.lc-why .dots button.on { width: 22px; background: var(--b); } .lc-why .dots .lbl { margin-left: auto; font-size: var(--fs-xs); color: var(--muted); }
.lc-why .grp + .grp { margin-top: 10px; } .lc-why.js .grp + .grp { margin-top: 0; }
@media (prefers-reduced-motion: reduce) { .lc-why.js .sl, .lc-why.js .sl.on, .lc-why .dots button { transition: none; transform: none; } }
@media (min-width: 576px) { .lc-photo img { max-width: 360px; } }
@media (min-width: 768px) { .lc-hero.home { padding-top: 36px; } .lc-hero.home h1 { font-size: 2.25rem; } .lc-photo { margin-top: 0; } .lc-why { margin: 0 0 28px; } }
@media (min-width: 768px) and (max-width: 1199px) { .lc-hero.home .txt { padding-bottom: 8px; } .lc-hero.home .lead { max-width: 44rem; } }
@media (min-width: 1200px) { .lc-hero.home { padding-top: 0; } .lc-hero.home .txt { padding: 48px 0 56px; } .lc-hero.home h1 { font-size: 2.9rem; } .lc-photo img { max-width: 100%; }
    .lc-why { margin: 0; } .lc-hero.home .row { min-height: 430px; } }
@media (min-width: 1400px) { .lc-hero.home h1 { font-size: 3.1rem; } }
/* ---- NEW (batch 77): "Learn online" ---- */
.lc-learn .tile { display: flex; gap: 10px; align-items: flex-start; padding: 12px; border: 1px solid var(--line); border-radius: 12px; background: #fff; text-decoration: none; color: var(--ink); height: 100%; transition: border-color .15s, box-shadow .15s; }
.lc-learn .tile:hover, .lc-learn .tile:focus-visible { border-color: var(--b); box-shadow: 0 4px 14px rgba(30,47,224,.1); }
.lc-learn .tile .ic { width: 38px; height: 38px; border-radius: 10px; background: var(--soft); color: var(--b); display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; } .lc-learn .tile .ic .lci { width: 20px; height: 20px; }
.lc-learn .tile .t { font-weight: 700; color: var(--d); line-height: 1.25; } .lc-learn .tile .d { font-size: var(--fs-sm); color: var(--muted); margin-top: 2px; }
.lc-learn .path { display: flex; flex-wrap: wrap; gap: 8px 18px; font-size: var(--fs-sm); } .lc-learn .path span { display: inline-flex; align-items: center; gap: 6px; }
.lc-learn .path b { width: 22px; height: 22px; border-radius: 50%; background: var(--b); color: #fff; font-size: var(--fs-xs); display: inline-flex; align-items: center; justify-content: center; }
</style>
<section class="lc-hero home"><div class="container"><div class="row align-items-lg-end g-0 g-md-4">
    <div class="col-12 col-xl-5 txt align-self-center"><div class="eyebrow">RISE MOTIVE · <?= lc_e(lc_setting($conn, 'title')); ?></div>
        <h1><?= $h1; ?></h1><p class="lead lc-clamp-3 mb-3"><?= lc_e(lc_setting($conn, 'intro')); ?></p>
        <div class="d-flex gap-2 cta"><a href="courses.php" class="btn btn-light flex-fill flex-sm-grow-0">Explore courses <?= lcp_i('arrow-right'); ?></a><a href="courses.php?open=1" class="btn btn-outline-light flex-fill flex-sm-grow-0">Apply now <?= lcp_i('arrow-right'); ?></a></div>
        <div class="ticks"><span><?= lcp_i('check-circle'); ?>Study online</span><span><?= lcp_i('check-circle'); ?>Practise and take assessments</span><span><?= lcp_i('check-circle'); ?>Get verified</span></div></div>
    <div class="col-12 col-md-6 col-xl-4 order-md-1"><div class="lc-photo"><img src="asset.php?f=hero-student-760.webp" srcset="asset.php?f=hero-student-480.webp 480w, asset.php?f=hero-student-760.webp 760w" sizes="(min-width: 1200px) 33vw, (min-width: 576px) 360px, 280px" width="760" height="832" alt="A RISE MOTIVE learner studying online on a laptop" fetchpriority="high" decoding="async"></div></div>
    <div class="col-12 col-md-6 col-xl-3 order-md-2 align-self-center"><div class="card lc-why" id="lcWhy" role="region" aria-roledescription="carousel" aria-label="Why learn with us">
        <div class="card-body">
            <div class="hd"><span class="ic"><?= lcp_i('cap'); ?></span><span class="ttl" aria-live="off" id="lcWhyTtl">Why learn with us</span>
                <span class="ctl"><button type="button" class="pp" aria-label="Pause the animation" title="Pause"><svg class="lci" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14M16 5v14"/></svg></button><button type="button" class="nx" aria-label="Next message" title="Next"><?= lcp_i('arrow-right'); ?></button></span></div>
            <div class="slides" aria-live="off">
                <?php $cycles = []; if ($ben) { $cycles[] = ['Why learn with us', array_map(function ($b) { return [$b, '']; }, $ben)]; } $cycles[] = ['Learn and practise online', $online];
                foreach ($cycles as $ci => [$ct, $items]) { ?><div class="grp" data-title="<?= lc_e($ct); ?>"><div class="small fw-bold text-muted mb-1 cyc-nojs <?= $ci ? '' : 'd-none'; ?>"><?= lc_e($ct); ?></div>
                    <?php foreach ($items as $k => [$t, $d]) { ?><div class="sl" role="group" aria-roledescription="slide" aria-label="<?= ($k + 1) . ' of ' . count($items); ?>"><?= lcp_i('check-circle'); ?><div><div class="t"><?= lc_e($t); ?></div><?php if ($d !== '') { ?><div class="d"><?= lc_e($d); ?></div><?php } ?></div></div><?php } ?></div><?php } ?>
            </div>
            <div class="dots cyc" aria-hidden="true"></div>
        </div></div></div>
</div></div></section>
<script>
/* NEW (batch 77): one message at a time; both cycles alternate on their own. Pauses on hover, on keyboard focus, when the tab is hidden,
   and with the pause button; starts paused for visitors who ask their device for reduced motion. Without JavaScript every message is listed. */
(function () {
    var box = document.getElementById('lcWhy'); if (!box) { return; }
    var groups = [].slice.call(box.querySelectorAll('.grp')), slides = [], ttl = document.getElementById('lcWhyTtl'), dots = box.querySelector('.dots'), wrap = box.querySelector('.slides');
    groups.forEach(function (g, gi) { [].slice.call(g.querySelectorAll('.sl')).forEach(function (s, si) { slides.push({ el: s, g: gi, i: si, n: g.querySelectorAll('.sl').length, title: g.getAttribute('data-title') }); }); });
    if (!slides.length) { return; }
    box.classList.add('js'); [].forEach.call(box.querySelectorAll('.cyc-nojs'), function (e) { e.remove(); });
    var cur = -1, timer = null, hold = false, user = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches, pp = box.querySelector('.pp');
    var ICON_PAUSE = pp.innerHTML, ICON_PLAY = '<svg class="lci" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5l12 7-12 7z"/></svg>';
    function fit() { var h = 0; slides.forEach(function (s) { s.el.style.position = 'relative'; s.el.style.visibility = 'hidden'; }); wrap.style.minHeight = '';
        slides.forEach(function (s) { h = Math.max(h, s.el.offsetHeight); s.el.style.position = ''; s.el.style.visibility = ''; }); wrap.style.minHeight = h + 'px'; }
    function show(k) {
        k = (k + slides.length) % slides.length; var s = slides[k], prev = cur >= 0 ? slides[cur] : null;
        if (prev) { prev.el.classList.remove('on'); } s.el.classList.add('on'); cur = k;
        if (!prev || prev.g !== s.g) { ttl.textContent = s.title; box.setAttribute('aria-label', s.title); dots.innerHTML = '';
            for (var d = 0; d < s.n; d++) { var b = document.createElement('button'); b.type = 'button'; b.tabIndex = -1; b.dataset.k = k - s.i + d; dots.appendChild(b); }
            var l = document.createElement('span'); l.className = 'lbl'; dots.appendChild(l); }
        [].forEach.call(dots.querySelectorAll('button'), function (b, d) { b.classList.toggle('on', d === s.i); });
        dots.querySelector('.lbl').textContent = (s.i + 1) + ' / ' + s.n;
    }
    function run() { clearInterval(timer); timer = null; if (!user && !hold && !document.hidden) { timer = setInterval(function () { show(cur + 1); }, 4800); } }
    function setPaused(p) { user = p; pp.innerHTML = p ? ICON_PLAY : ICON_PAUSE; pp.setAttribute('aria-label', p ? 'Play the animation' : 'Pause the animation'); pp.title = p ? 'Play' : 'Pause'; wrap.setAttribute('aria-live', p ? 'polite' : 'off'); run(); }
    pp.addEventListener('click', function () { setPaused(!user); });
    box.querySelector('.nx').addEventListener('click', function () { show(cur + 1); run(); });
    dots.addEventListener('click', function (e) { if (e.target.dataset && e.target.dataset.k) { show(+e.target.dataset.k); run(); } });
    box.addEventListener('mouseenter', function () { hold = true; run(); }); box.addEventListener('mouseleave', function () { hold = false; run(); });
    box.addEventListener('focusin', function () { hold = true; run(); }); box.addEventListener('focusout', function () { hold = false; run(); });
    document.addEventListener('visibilitychange', run);
    var rt; window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(fit, 150); });
    fit(); show(0); setPaused(user);
})();
</script>
<?php // NEW (batch 77): online learning is the first thing a visitor understands ?>
<div class="container pt-3 pt-md-4">
    <section class="card mb-4 lc-learn" aria-labelledby="lcLearnH"><div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2"><h2 class="sec mb-1" id="lcLearnH">Learn online with RM Learning Centre</h2><a href="courses.php?delivery=online" class="small">Online courses <?= lcp_i('arrow-right'); ?></a></div>
        <p class="text-muted small mb-2">Choose a course, pay, and start learning: lessons, learning materials, practical exercises and assessments are online. Paid lessons open as soon as your payment is confirmed.</p>
        <div class="path mb-3"><span><b>1</b>Choose a course</span><span><b>2</b>Apply or enrol</span><span><b>3</b>Pay securely</span><span><b>4</b>Start learning online</span></div>
        <div class="row g-2">
            <?php foreach ([['courses.php?delivery=online', 'search', 'Explore Online Courses', 'Courses you can follow fully online or blended.'],
                            [lcp_portal_url($conn), 'cap', 'Learn Online', 'Study lessons and continue where you stopped.'],
                            ['courses.php?delivery=online', 'edit', 'Practise Your Skills', 'Practical exercises and activities in every unit.'],
                            [lcp_portal_url($conn), 'clock', 'Take Online Assessments', 'Quizzes and timed examinations online.'],
                            ['verify.php', 'shield', 'Get Verified', 'Certificates anyone can check online.']] as [$href, $ic, $t, $d]) { ?>
            <div class="col-12 col-sm-6 col-lg"><a class="tile" href="<?= lc_e($href); ?>"><span class="ic"><?= lcp_i($ic); ?></span><span><span class="t d-block"><?= $t; ?></span><span class="d d-block"><?= $d; ?></span></span></a></div><?php } ?>
        </div>
        <div class="small text-muted mt-2 d-flex flex-wrap gap-2 align-items-center">Every course shows how it is delivered: <span class="lc-dv online"><?= lcp_i('layers'); ?>Fully online</span><span class="lc-dv blended"><?= lcp_i('layers'); ?>Blended: online + class</span><span class="lc-dv physical"><?= lcp_i('pin'); ?>In class</span></div>
    </div></section>
</div>
<div class="container">
    <?php if ($intakes) { ?><div class="card mb-4"><div class="card-body"><div class="d-flex justify-content-between align-items-baseline"><h2 class="sec">Upcoming intakes</h2><a href="courses.php?open=1" class="small">See all</a></div>
        <div class="d-none d-md-block"><table class="table align-middle mb-0">
        <tr><th>Course</th><th>Intake</th><th>Branch</th><th>Starts</th><th>Apply by</th><th></th></tr>
        <?php foreach ($intakes as $i) { ?><tr><td><a href="<?= lc_e(lcp_course_href($conn, $i['code'])); ?>" class="fw-semibold text-decoration-none"><?= lc_e($i['title']); ?></a></td><td><?= lc_e($i['name']); ?></td><td><?= lc_e(lc_branch_name($conn, (int) $i['branch_id'] ?: null)); ?></td>
            <td class="text-nowrap"><?= date('d M Y', strtotime($i['start_date'])); ?></td><td class="text-nowrap"><?= $i['apply_close'] ? date('d M Y', strtotime($i['apply_close'])) : '—'; ?></td><td class="text-end"><a href="apply.php?course=<?= lc_e(strtolower($i['code'])); ?>&amp;intake=<?= (int) $i['id']; ?>" class="btn btn-sm btn-primary">Apply</a></td></tr><?php } ?>
        </table></div>
        <div class="d-md-none"><?php foreach (array_slice($intakes, 0, 4) as $i) { ?><div class="lc-intake"><div style="min-width:0"><a href="<?= lc_e(lcp_course_href($conn, $i['code'])); ?>" class="fw-semibold text-decoration-none d-block text-truncate"><?= lc_e($i['title']); ?></a>
            <div class="lc-meta"><?= lcp_i('calendar'); ?><?= date('d M Y', strtotime($i['start_date'])); ?></div><div class="lc-meta"><?= lcp_i('pin'); ?><span class="text-truncate"><?= lc_e(lc_branch_name($conn, (int) $i['branch_id'] ?: null)); ?></span></div></div>
            <a href="apply.php?course=<?= lc_e(strtolower($i['code'])); ?>&amp;intake=<?= (int) $i['id']; ?>" class="btn btn-sm btn-primary flex-shrink-0">Apply</a></div><?php } ?></div>
    </div></div><?php } ?>
    <div class="d-flex justify-content-between align-items-baseline mb-2 <?= $intakes ? '' : 'pt-3'; ?>"><h2 class="sec mb-0">Courses</h2><a href="courses.php" class="small">All courses <?= lcp_i('arrow-right'); ?></a></div>
    <div class="row g-3 mb-4"><?php foreach ($courses as $c) { lcp_course_card($conn, $c); } ?><?php if (!$courses) { ?><div class="col-12 text-muted">New courses are coming soon.</div><?php } ?></div>
    <?php /* NEW (RM SkillBank): work opportunities at RISE MOTIVE — shown only while something is open, at most three cards */
    $jobs = []; try { require_once __DIR__ . '/../includes/sb_recruit.php'; $jobs = sbr_open_list($conn, 'learning', 'opportunities.php?id=%d', 'internships.php?post=%d'); } catch (Throwable $e) { error_log('learn jobs: ' . $e->getMessage()); }
    if ($jobs) { ?>
    <div class="d-flex justify-content-between align-items-baseline mb-2"><h2 class="sec mb-0">Work with RISE MOTIVE</h2><a href="opportunities.php" class="small">All opportunities (<?= count($jobs); ?>) <?= lcp_i('arrow-right'); ?></a></div>
    <div class="row g-3 mb-4"><?php foreach (array_slice($jobs, 0, 3) as $o) { ?><div class="col-md-6 col-lg-4"><?= sbr_card($o, $o['kind'] === 'internship' ? 'See internship' : 'View & apply'); ?></div><?php } ?></div>
    <?php } ?>
    <div class="row g-3">
        <div class="col-md-6"><div class="card h-100"><div class="card-body"><h2 class="sec">How to join</h2>
            <ol class="lc-steps mb-2"><li>Choose a course and how you want to study: online, blended or in class.</li><li>Apply or enrol online — no account needed.</li><li>Pay the fees: online lessons open once your payment is confirmed.</li><li>Keep your reference to track your application and admission.</li></ol>
            <a href="track.php" class="btn btn-outline-primary btn-sm mt-1">Track my application</a></div></div></div>
        <div class="col-md-6"><div class="card h-100"><div class="card-body"><h2 class="sec">Where we train</h2>
            <?php foreach ($branches as $b) { ?><div class="d-flex gap-2 py-1"><span class="text-primary"><?= lcp_i('pin'); ?></span><div><div class="fw-semibold"><?= lc_e($b['name']); ?></div><div class="small text-muted"><?= lc_e($b['district']); ?><?= !empty($b['settings']['accommodation']) ? ' · accommodation available' : ''; ?></div></div></div><?php } ?>
            <?php if (!$branches) { ?><div class="text-muted">Training locations will be announced with the next intake.</div><?php } ?>
            <?php if ($modes) { ?><div class="small text-muted mt-2">Training modes: <?= lc_e(implode(', ', array_keys($modes))); ?></div><?php } ?></div></div></div>
    </div>
</div>
<?php lcp_footer($conn); ?>