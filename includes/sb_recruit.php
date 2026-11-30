<?php
/**
 * NEW FILE: includes/sb_recruit.php — RECRUITMENT OPPORTUNITIES inside the existing customer channels (no separate applicant portal).
 *
 * Management publishes opportunities (full-time, part-time, temporary assignment, contract, other) in RM SkillBank → Recruitment.
 * Open ones appear as cards on the RM Customer Portal (signed-in customers, details pre-filled from their customer record) and on the
 * RM Learning Centre public home page (no account; reference + telephone to follow the application, like internships).
 * Internships keep their existing Learning Centre workflow and are only LISTED next to these opportunities (never duplicated).
 *
 * The applicant declares skills with a level: they become SkillBank records of type 'candidate' (status Declared — never verified
 * by declaring), so assessment and verification can start during recruitment. When an applicant is hired, HR links the application to
 * the employee's EXISTING user account (created in Employees) and the candidate's skill records move to that employee with their
 * assessments and evidence — one identity, no copies. Deadlines close opportunities automatically.
 */
require_once __DIR__ . '/skillbank_helpers.php';
require_once __DIR__ . '/evidence_store.php';

const SBR_SCHEMA = '1';
const SBR_TYPES = ['Full-time', 'Part-time', 'Temporary assignment', 'Contract / consultancy', 'Other'];
const SBR_OPP_STATUSES = ['Draft' => '#F1F2F6;color:#5B6275', 'Published' => '#E7F7EF;color:#0A6B43', 'Paused' => '#FFF4D6;color:#6B4E00', 'Closed' => '#FDECEC;color:#9B1C1C', 'Archived' => '#E9EAEE;color:#5B6275'];
const SBR_OPP_MOVES = ['Draft' => ['Published', 'Archived'], 'Published' => ['Paused', 'Closed'], 'Paused' => ['Published', 'Closed'], 'Closed' => ['Published', 'Archived'], 'Archived' => ['Closed']];
const SBR_APP_STATUSES = ['Submitted', 'Under review', 'Shortlisted', 'Interview', 'Offered', 'Hired', 'Not selected', 'Withdrawn'];
const SBR_APP_OPEN = ['Submitted', 'Under review', 'Shortlisted', 'Interview', 'Offered'];
const SBR_PUBLIC_NOTE = ['Under review' => 'Your application is being reviewed.', 'Shortlisted' => 'You have been shortlisted.', 'Interview' => 'You are invited to an interview.',
                         'Offered' => 'RISE MOTIVE is making you an offer.', 'Hired' => 'Welcome to RISE MOTIVE!', 'Not selected' => 'Thank you for applying. You were not selected this time.'];

function sbr_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    sb_ensure($conn);
    if (sb_setting($conn, 'recruit_schema') === SBR_SCHEMA) { return; }
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('sbr_ensure: ' . $e->getMessage()); } };
    $q('CREATE TABLE IF NOT EXISTS sb_opportunities (id INT(11) NOT NULL AUTO_INCREMENT, title VARCHAR(150) NOT NULL, type VARCHAR(30) NOT NULL DEFAULT \'Full-time\',
        department_id INT(11) NULL, branch_id INT(11) NULL, summary VARCHAR(300) NOT NULL, description TEXT NULL, requirements TEXT NULL, how_to_apply TEXT NULL, questions TEXT NULL,
        skill_ids VARCHAR(300) NULL, places INT(11) NULL, apply_close DATE NULL, start_date DATE NULL, status VARCHAR(10) NOT NULL DEFAULT \'Draft\',
        show_portal TINYINT(1) NOT NULL DEFAULT 1, show_learning TINYINT(1) NOT NULL DEFAULT 1, created_by INT(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL, published_at DATETIME NULL, PRIMARY KEY (id), KEY st (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_applications (id INT(11) NOT NULL AUTO_INCREMENT, ref VARCHAR(20) NOT NULL, opp_id INT(11) NOT NULL, customer_id INT(11) NULL,
        full_name VARCHAR(150) NOT NULL, phone VARCHAR(30) NOT NULL, phone_key VARCHAR(12) NOT NULL, email VARCHAR(150) NULL, location VARCHAR(150) NULL,
        education TEXT NULL, experience TEXT NULL, languages VARCHAR(300) NULL, certificates TEXT NULL, portfolio_link VARCHAR(300) NULL, answers TEXT NULL,
        cv_ref VARCHAR(40) NULL, cert_ref VARCHAR(40) NULL, sample_ref VARCHAR(40) NULL, channel VARCHAR(10) NOT NULL DEFAULT \'portal\', status VARCHAR(14) NOT NULL DEFAULT \'Submitted\',
        hired_user_id INT(11) NULL, decided_by INT(11) NULL, decided_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY ref (ref), KEY opp (opp_id), KEY phone (phone_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS sb_app_log (id INT(11) NOT NULL AUTO_INCREMENT, app_id INT(11) NOT NULL, user_id INT(11) NULL, from_status VARCHAR(14) NULL, to_status VARCHAR(14) NULL,
        note TEXT NULL, public TINYINT(1) NOT NULL DEFAULT 0, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY app (app_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    sb_setting_set($conn, 'recruit_schema', SBR_SCHEMA);
}

function sbr_pill(string $s): string { return '<span class="sb-pill" style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;background:' . (SBR_OPP_STATUSES[$s] ?? '#EEF3FF;color:#1E2FE0') . '">' . sb_e($s) . '</span>'; }
function sbr_lines(?string $t): array { return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) $t)), 'strlen')); }
function sbr_phone_key(string $p): string { $d = preg_replace('/\D/', '', $p); return strlen($d) >= 9 ? substr($d, -9) : $d; }

/** Published opportunities whose deadline has passed are closed automatically (at most every 10 minutes). */
function sbr_sweep(mysqli $conn): void
{
    $last = (int) sb_setting($conn, 'recruit_sweep');
    if ($last > time() - 600) { return; }
    sb_setting_set($conn, 'recruit_sweep', (string) time());
    $today = date('Y-m-d');
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, title FROM sb_opportunities WHERE status IN ('Published', 'Paused') AND apply_close IS NOT NULL AND apply_close < '$today'"), MYSQLI_ASSOC) as $o) {
        mysqli_query($conn, "UPDATE sb_opportunities SET status = 'Closed', updated_at = '" . date('Y-m-d H:i:s') . "' WHERE id = " . (int) $o['id']);
        sb_log($conn, null, null, null, null, 'Opportunity closed (deadline passed)', $o['title']);
    }
}

function sbr_opp(mysqli $conn, int $id): ?array
{
    $r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT o.*, d.name department FROM sb_opportunities o LEFT JOIN departments d ON d.id = o.department_id WHERE o.id = ' . $id));
    return $r ?: null;
}

/** Is it open for applications now? [bool, reason] */
function sbr_is_open(array $o): array
{
    if ($o['status'] !== 'Published') { return [false, $o['status'] === 'Paused' ? 'Applications are paused for the moment.' : 'This opportunity is closed.']; }
    if ($o['apply_close'] && $o['apply_close'] < date('Y-m-d')) { return [false, 'The application deadline has passed.']; }
    return [true, ''];
}

/**
 * Open opportunities for a channel ('portal' | 'learning'), plus open Learning Centre internships (listed, applied for in their own workflow).
 * Each item: kind, id, title, type, summary, requirements[], apply_close, department, href.
 */
function sbr_open_list(mysqli $conn, string $channel, string $hrefJob, string $hrefInternship, int $limit = 50): array
{
    sbr_ensure($conn);
    sbr_sweep($conn);
    $today = date('Y-m-d');
    $flag = $channel === 'learning' ? 'show_learning' : 'show_portal';
    $out = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT o.*, d.name department FROM sb_opportunities o LEFT JOIN departments d ON d.id = o.department_id
        WHERE o.status = 'Published' AND o.$flag = 1 AND (o.apply_close IS NULL OR o.apply_close >= '$today') ORDER BY (o.apply_close IS NULL), o.apply_close, o.id DESC"), MYSQLI_ASSOC) as $o) {
        $out[] = ['kind' => 'job', 'id' => (int) $o['id'], 'title' => $o['title'], 'type' => $o['type'], 'summary' => $o['summary'], 'requirements' => array_slice(sbr_lines($o['requirements']), 0, 3),
                  'apply_close' => $o['apply_close'], 'department' => $o['department'], 'how' => $o['how_to_apply'], 'href' => sprintf($hrefJob, (int) $o['id'])];
    }
    try {
        foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT p.*, d.name department FROM lc_int_posts p LEFT JOIN departments d ON d.id = p.department_id
            WHERE p.status = 'Open' AND (p.apply_close IS NULL OR p.apply_close >= '$today') ORDER BY p.apply_close"), MYSQLI_ASSOC) as $p) {
            $out[] = ['kind' => 'internship', 'id' => (int) $p['id'], 'title' => $p['title'], 'type' => 'Internship', 'summary' => mb_strimwidth((string) $p['description'], 0, 180, '…'),
                      'requirements' => array_slice(sbr_lines($p['requirements']), 0, 3), 'apply_close' => $p['apply_close'], 'department' => $p['department'], 'how' => '', 'href' => sprintf($hrefInternship, (int) $p['id'])];
        }
    } catch (Throwable $e) { }
    return array_slice($out, 0, $limit);
}

/** The card styles (printed once per page). */
function sbr_card_css(): string
{
    return '<style>.sbr-card{display:flex;flex-direction:column;height:100%;background:#fff;border:1px solid #E4E7EF;border-radius:14px;padding:16px;text-decoration:none;color:#1E2333;transition:transform .15s,box-shadow .15s}
            .sbr-card:hover{transform:translateY(-2px);box-shadow:0 10px 24px rgba(16,24,64,.12);color:#1E2333}.sbr-type{display:inline-block;font-size:11px;font-weight:700;letter-spacing:.02em;text-transform:uppercase;color:#1E2FE0;background:#EEF3FF;border-radius:20px;padding:2px 9px}
            .sbr-card .t{font-weight:800;color:#0B1A8C;font-size:1.02rem;margin:8px 0 4px;line-height:1.25}.sbr-card .s{font-size:.86rem;color:#5B6275}.sbr-card ul{padding-left:18px;margin:8px 0 0;font-size:.82rem;color:#1E2333}
            .sbr-card .f{margin-top:auto;padding-top:10px;display:flex;justify-content:space-between;align-items:center;font-size:.8rem;color:#5B6275;gap:8px}.sbr-card .go{font-weight:700;color:#1E2FE0;white-space:nowrap}
            .sbr-card .dl{color:#9B1C1C;font-weight:600}</style>';
}

/** A professional opportunity card (works on the portal and the Learning Centre site). */
function sbr_card(array $o, string $cta = 'View & apply'): string
{
    static $css = false;
    $h = '';
    if (!$css) { $css = true; $h .= sbr_card_css(); }
    $days = $o['apply_close'] ? (int) floor((strtotime($o['apply_close']) - strtotime(date('Y-m-d'))) / 86400) : null;
    $h .= '<a class="sbr-card" href="' . sb_e($o['href']) . '"><div><span class="sbr-type">' . sb_e($o['type']) . '</span></div><div class="t">' . sb_e($o['title']) . '</div>'
        . '<div class="s">' . sb_e(($o['department'] ? $o['department'] . ' · ' : '') . $o['summary']) . '</div>';
    if ($o['requirements']) { $h .= '<ul>'; foreach ($o['requirements'] as $r) { $h .= '<li>' . sb_e(mb_strimwidth($r, 0, 90, '…')) . '</li>'; } $h .= '</ul>'; }
    $h .= '<div class="f"><span>' . ($o['apply_close'] ? 'Apply by <span class="' . ($days !== null && $days <= 5 ? 'dl' : '') . '">' . date('d M Y', strtotime($o['apply_close'])) . '</span>' : 'Open until filled') . '</span><span class="go">' . sb_e($cta) . ' →</span></div></a>';
    return $h;
}

function sbr_ref(mysqli $conn): string
{
    $y = date('Y');
    $n = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM sb_applications WHERE ref LIKE 'RMJ$y-%'"))[0];
    do { $n++; $ref = 'RMJ' . $y . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT); }
    while (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM sb_applications WHERE ref = '$ref'")));
    return $ref;
}

/**
 * Submit an application. $in = $_POST, $files = $_FILES, $customer = signed-in customer (portal) or null (public).
 * Returns ['ref', 'id', 'duplicate']. Throws RuntimeException with a message for the applicant.
 */
function sbr_submit(mysqli $conn, array $opp, array $in, array $files, ?array $customer, string $channel): array
{
    [$ok, $why] = sbr_is_open($opp);
    if (!$ok) { throw new RuntimeException($why); }
    $t = function (string $k, int $max) use ($in): string { return mb_substr(trim((string) ($in[$k] ?? '')), 0, $max); };
    $name = $t('full_name', 150); $phone = $t('phone', 30); $email = $t('email', 150); $key = sbr_phone_key($phone);
    if ($name === '' || strlen($key) < 9) { throw new RuntimeException('Write your full name and a valid telephone number.'); }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('The email address is not valid.'); }
    if ($t('education', 3000) === '') { throw new RuntimeException('Describe your education and professional background.'); }
    $link = $t('portfolio_link', 300);
    if ($link !== '' && !preg_match('#^https?://#i', $link)) { throw new RuntimeException('The portfolio link must start with http:// or https://'); }
    if (empty($in['consent'])) { throw new RuntimeException('Please confirm that your information is correct.'); }
    $questions = sbr_lines($opp['questions']);
    $answers = [];
    foreach ($questions as $i => $qq) {
        $a = mb_substr(trim((string) ($in['answer'][$i] ?? '')), 0, 1500);
        if ($a === '') { throw new RuntimeException('Please answer: ' . $qq); }
        $answers[] = ['q' => $qq, 'a' => $a];
    }
    // Skills: required skills of the opportunity + up to 5 other skills.
    $skills = [];
    foreach ((array) ($in['skill_level'] ?? []) as $sid => $lvl) { if ((int) $lvl && isset(SB_LEVELS[(int) $lvl])) { $skills[(int) $sid] = (int) $lvl; } }
    foreach ((array) ($in['other_skill'] ?? []) as $i => $sid) { $lvl = (int) ($in['other_level'][$i] ?? 0); if ((int) $sid && isset(SB_LEVELS[$lvl]) && count($skills) < 30) { $skills[(int) $sid] = $lvl; } }
    $s = mysqli_prepare($conn, "SELECT id, ref FROM sb_applications WHERE opp_id = ? AND phone_key = ? AND status NOT IN ('Withdrawn')");
    $oid = (int) $opp['id']; mysqli_stmt_bind_param($s, 'is', $oid, $key); mysqli_stmt_execute($s);
    if ($dup = mysqli_fetch_assoc(mysqli_stmt_get_result($s))) { return ['ref' => $dup['ref'], 'id' => (int) $dup['id'], 'duplicate' => true]; }
    $cv = evidence_save($conn, $files['cv'] ?? null, null);
    $cert = evidence_save($conn, $files['certificate'] ?? null, null);
    $sample = evidence_save($conn, $files['sample'] ?? null, null);
    $ref = sbr_ref($conn);
    $cidv = $customer ? (int) $customer['id'] : null;
    $vals = [$ref, $oid, $cidv, $name, $phone, $key, $email ?: null, $t('location', 150) ?: null, $t('education', 3000), $t('experience', 3000) ?: null, $t('languages', 300) ?: null,
             $t('certificates', 2000) ?: null, $link ?: null, $answers ? json_encode($answers, JSON_UNESCAPED_UNICODE) : null, $cv, $cert, $sample, $channel];
    $i = mysqli_prepare($conn, 'INSERT INTO sb_applications (ref, opp_id, customer_id, full_name, phone, phone_key, email, location, education, experience, languages, certificates, portfolio_link,
        answers, cv_ref, cert_ref, sample_ref, channel) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($i, 'siisssssssssssssss', ...$vals); mysqli_stmt_execute($i);
    $id = (int) mysqli_insert_id($conn);
    foreach ($skills as $sid => $lvl) { sb_declare($conn, 'candidate', $id, $sid, $lvl, 'Declared in application ' . $ref, 'application', null); }
    sbr_log($conn, $id, null, null, 'Submitted', 'Application received (' . ($channel === 'portal' ? 'RM Customer Portal' : 'RM Learning Centre website') . ').', true);
    sb_log($conn, null, 'candidate', $id, null, 'Application submitted', $ref . ' · ' . $opp['title'] . ' · ' . count($skills) . ' skill(s) declared');
    if (is_file(__DIR__ . '/notification_helper.php')) {
        require_once __DIR__ . '/notification_helper.php';
        try { notify_admins_and_managers($conn, 'New job application: ' . $opp['title'], $name . ' (' . $ref . '). RM SkillBank → Recruitment.'); } catch (Throwable $e) { error_log('sbr notify: ' . $e->getMessage()); }
    }
    return ['ref' => $ref, 'id' => $id, 'duplicate' => false];
}

function sbr_log(mysqli $conn, int $appId, ?int $actor, ?string $from, ?string $to, string $note, bool $public): void
{
    $s = mysqli_prepare($conn, 'INSERT INTO sb_app_log (app_id, user_id, from_status, to_status, note, public) VALUES (?, ?, ?, ?, ?, ?)');
    $p = $public ? 1 : 0; mysqli_stmt_bind_param($s, 'iisssi', $appId, $actor, $from, $to, $note, $p); mysqli_stmt_execute($s);
}

function sbr_app(mysqli $conn, int $id): ?array
{
    $r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT a.*, o.title opp_title, o.type opp_type FROM sb_applications a JOIN sb_opportunities o ON o.id = a.opp_id WHERE a.id = ' . $id));
    return $r ?: null;
}

/** Change an application's status (not to Hired: use sbr_hire). The applicant sees the public note. */
function sbr_set_status(mysqli $conn, array $app, string $to, int $actor, string $note, bool $public): array
{
    if (!in_array($to, SBR_APP_STATUSES, true) || $to === 'Hired' || $to === 'Submitted') { return [false, 'Choose a valid status.']; }
    if ($app['status'] === 'Hired') { return [false, 'This applicant was already hired.']; }
    if ($to === $app['status'] && trim($note) === '') { return [false, 'Nothing changed.']; }
    if ($to === 'Not selected' && trim($note) === '') { return [false, 'Write the reason (kept internally; the applicant sees a polite standard message unless you share the note).']; }
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'UPDATE sb_applications SET status = ?, decided_by = ?, decided_at = ? WHERE id = ?');
    $id = (int) $app['id']; mysqli_stmt_bind_param($s, 'sisi', $to, $actor, $now, $id); mysqli_stmt_execute($s);
    sbr_log($conn, $id, $actor, $app['status'], $to, $note, $public);
    sb_log($conn, $actor, 'candidate', $id, null, 'Application ' . $app['ref'] . ': ' . $app['status'] . ' → ' . $to, $note);
    if ($app['customer_id'] && $to !== $app['status']) {
        require_once __DIR__ . '/cl_helpers.php';
        try { portal_notify_customer($conn, (int) $app['customer_id'], 'Job application ' . $app['ref'] . ': ' . $to, $public && $note !== '' ? $note : (SBR_PUBLIC_NOTE[$to] ?? ''), 'opportunities.php', false); }
        catch (Throwable $e) { error_log('sbr portal notify: ' . $e->getMessage()); }
    }
    return [true, 'Application ' . $app['ref'] . ' is now ' . $to . '.'];
}

/**
 * Hire: link the application to the employee's EXISTING user account and move the candidate's skill records to it
 * (with their assessments and evidence). A skill the employee already has stays on the application for reference.
 */
function sbr_hire(mysqli $conn, array $app, int $userId, int $actor, string $note): array
{
    if ($app['status'] === 'Hired') { return [false, 'Already hired.']; }
    $u = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, names, is_active FROM users WHERE id = ' . $userId));
    if (!$u || !(int) $u['is_active']) { return [false, 'Choose the employee account (create it first in Employees, then link it here).']; }
    if ($userId === $actor) { return [false, 'You cannot link an application to your own account.']; }
    $other = mysqli_fetch_row(mysqli_query($conn, "SELECT ref FROM sb_applications WHERE hired_user_id = $userId AND id <> " . (int) $app['id']));
    $now = date('Y-m-d H:i:s');
    $id = (int) $app['id'];
    $moved = 0; $kept = 0;
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT id, skill_id FROM sb_person_skills WHERE person_type = 'candidate' AND person_id = $id"), MYSQLI_ASSOC) as $ps) {
        $has = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM sb_person_skills WHERE person_type = 'employee' AND person_id = $userId AND skill_id = " . (int) $ps['skill_id']));
        if ($has) { $kept++; continue; }
        mysqli_query($conn, "UPDATE sb_person_skills SET person_type = 'employee', person_id = $userId, updated_at = '$now' WHERE id = " . (int) $ps['id']);
        mysqli_query($conn, "UPDATE sb_log SET person_type = 'employee', person_id = $userId WHERE person_type = 'candidate' AND person_id = $id AND skill_id = " . (int) $ps['skill_id']);
        $moved++;
    }
    $s = mysqli_prepare($conn, "UPDATE sb_applications SET status = 'Hired', hired_user_id = ?, decided_by = ?, decided_at = ? WHERE id = ?");
    mysqli_stmt_bind_param($s, 'iisi', $userId, $actor, $now, $id); mysqli_stmt_execute($s);
    sbr_log($conn, $id, $actor, $app['status'], 'Hired', trim('Linked to employee ' . $u['names'] . '. ' . $note), false);
    sb_log($conn, $actor, 'employee', $userId, null, 'Hired from application ' . $app['ref'], $moved . ' skill record(s) moved to the employee profile' . ($kept ? ', ' . $kept . ' already on it' : ''));
    if ($app['customer_id']) {
        require_once __DIR__ . '/cl_helpers.php';
        try { portal_notify_customer($conn, (int) $app['customer_id'], 'Job application ' . $app['ref'] . ': Hired', SBR_PUBLIC_NOTE['Hired'], 'opportunities.php', false); } catch (Throwable $e) { }
    }
    return [true, $app['full_name'] . ' hired and linked to ' . $u['names'] . '. ' . $moved . ' declared/assessed skill(s) moved to the employee profile.' . ($other ? ' Note: application ' . $other[0] . ' is also linked to this account.' : '')];
}

/**
 * The application form (shared by the Customer Portal and the Learning Centre website).
 * $prefill: name / phone / email from the customer record; $csrf: the hidden CSRF input.
 */
function sbr_form(mysqli $conn, array $opp, array $old, array $prefill, string $csrf): string
{
    $v = function ($k) use ($old, $prefill) { return sb_e($old[$k] ?? ($prefill[$k] ?? '')); };
    $req = sb_ids($opp['skill_ids']);
    $reqSkills = $req ? mysqli_fetch_all(mysqli_query($conn, 'SELECT id, name, required_level FROM sb_skills WHERE is_active = 1 AND id IN (' . implode(',', $req) . ') ORDER BY name'), MYSQLI_ASSOC) : [];
    $opts = sb_skill_options($conn);
    $lvl = function (string $name, $sel, string $none = 'Choose level') { $o = '<select name="' . $name . '" class="form-select form-select-sm"><option value="">' . $none . '</option>';
        foreach (SB_LEVELS as $k => $l) { $o .= '<option value="' . $k . '"' . ((string) $sel === (string) $k ? ' selected' : '') . '>' . $l . '</option>'; } return $o . '</select>'; };
    $L = function ($t, $req = false) { return '<label class="form-label small fw-semibold mb-1">' . $t . ($req ? ' *' : '') . '</label>'; };
    $h = '<form method="POST" enctype="multipart/form-data" class="row g-2">' . $csrf . '<input type="hidden" name="do" value="apply"><input type="hidden" name="opp" value="' . (int) $opp['id'] . '">'
       . '<div style="position:absolute;left:-5000px;" aria-hidden="true"><input name="website" tabindex="-1" autocomplete="off"></div>';
    $h .= '<div class="col-12 fw-bold mt-1" style="color:#0B1A8C">1. Personal &amp; contact information</div>';
    $h .= '<div class="col-md-6">' . $L('Full name', true) . '<input name="full_name" class="form-control" required maxlength="150" value="' . $v('full_name') . '"></div>';
    $h .= '<div class="col-md-6">' . $L('Telephone', true) . '<input name="phone" class="form-control" required maxlength="30" inputmode="tel" value="' . $v('phone') . '"></div>';
    $h .= '<div class="col-md-6">' . $L('Email') . '<input type="email" name="email" class="form-control" maxlength="150" value="' . $v('email') . '"></div>';
    $h .= '<div class="col-md-6">' . $L('Where you live (district / city)') . '<input name="location" class="form-control" maxlength="150" value="' . $v('location') . '"></div>';
    $h .= '<div class="col-12 fw-bold mt-2" style="color:#0B1A8C">2. Background</div>';
    $h .= '<div class="col-12">' . $L('Education and professional background', true) . '<textarea name="education" class="form-control" rows="2" maxlength="3000" required>' . $v('education') . '</textarea></div>';
    $h .= '<div class="col-12">' . $L('Work experience (employer, role, period)') . '<textarea name="experience" class="form-control" rows="3" maxlength="3000">' . $v('experience') . '</textarea></div>';
    $h .= '<div class="col-md-6">' . $L('Languages (and how well)') . '<input name="languages" class="form-control" maxlength="300" placeholder="e.g. Kinyarwanda – fluent, English – good" value="' . $v('languages') . '"></div>';
    $h .= '<div class="col-md-6">' . $L('Relevant certificates') . '<input name="certificates" class="form-control" maxlength="2000" value="' . $v('certificates') . '"></div>';
    $h .= '<div class="col-12 fw-bold mt-2" style="color:#0B1A8C">3. Skills &amp; competencies</div>';
    $h .= '<div class="col-12 small text-muted">Declare honestly: RISE MOTIVE assesses declared skills during recruitment. A declared skill is not considered verified.</div>';
    foreach ($reqSkills as $s) {
        $h .= '<div class="col-md-6 d-flex align-items-center gap-2"><span class="small flex-grow-1">' . sb_e($s['name']) . ' <span class="text-muted">(needed: ' . SB_LEVELS[(int) $s['required_level']] . ')</span></span><div style="width:170px">'
            . $lvl('skill_level[' . (int) $s['id'] . ']', $old['skill_level'][(int) $s['id']] ?? '', 'I don\'t have it') . '</div></div>';
    }
    if ($opts) {
        $h .= '<div class="col-12 small fw-semibold mt-1">Other skills you have (optional)</div>';
        for ($i = 0; $i < 3; $i++) {
            $sel = (string) ($old['other_skill'][$i] ?? '');
            $o = '<select name="other_skill[' . $i . ']" class="form-select form-select-sm"><option value="">Choose a skill…</option>';
            foreach ($opts as $cat => $list) { $o .= '<optgroup label="' . sb_e($cat) . '">'; foreach ($list as $s) { if (!in_array((int) $s['id'], $req, true)) { $o .= '<option value="' . (int) $s['id'] . '"' . ($sel === (string) $s['id'] ? ' selected' : '') . '>' . sb_e($s['name']) . '</option>'; } } $o .= '</optgroup>'; }
            $h .= '<div class="col-md-8">' . $o . '</select></div><div class="col-md-4">' . $lvl('other_level[' . $i . ']', $old['other_level'][$i] ?? '') . '</div>';
        }
    }
    $h .= '<div class="col-12 fw-bold mt-2" style="color:#0B1A8C">4. Documents &amp; work samples</div>';
    $h .= '<div class="col-md-4">' . $L('CV (PDF or photo, 5 MB)') . '<input type="file" name="cv" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>';
    $h .= '<div class="col-md-4">' . $L('Certificate(s) (one file)') . '<input type="file" name="certificate" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>';
    $h .= '<div class="col-md-4">' . $L('Work sample (optional)') . '<input type="file" name="sample" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png"></div>';
    $h .= '<div class="col-12">' . $L('Portfolio link (optional)') . '<input type="url" name="portfolio_link" class="form-control" maxlength="300" placeholder="https://" value="' . $v('portfolio_link') . '"></div>';
    $qs = sbr_lines($opp['questions']);
    if ($qs) {
        $h .= '<div class="col-12 fw-bold mt-2" style="color:#0B1A8C">5. Information for this position</div>';
        foreach ($qs as $i => $q) { $h .= '<div class="col-12">' . $L(sb_e($q), true) . '<textarea name="answer[' . $i . ']" class="form-control" rows="2" maxlength="1500" required>' . sb_e($old['answer'][$i] ?? '') . '</textarea></div>'; }
    }
    $h .= '<div class="col-12 form-check ms-2 mt-2"><input class="form-check-input" type="checkbox" name="consent" value="1" id="sbrc" required><label class="form-check-label small" for="sbrc">I confirm the information is correct and agree that RISE MOTIVE Ltd uses it to assess my application.</label></div>';
    $h .= '<div class="col-12"><button class="btn btn-primary">Send my application</button></div></form>';
    return $h;
}