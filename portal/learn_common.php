<?php
/**
 * NEW FILE: portal/learn_common.php — shared start of the "Online courses" pages of the Customer Portal (spec 24, batch 63).
 * Access is brought in line with the learner's invoices on every page (paid → open, cancelled → closed).
 * CHANGED (batch 64): WHO is learning — the account holder ($LID = 0) or one of their child profiles ($LID = child id,
 * chosen in "My children"). In child mode ($LC_CHILD_MODE) only the child's learning is shown and nothing can be bought.
 */
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/lc_people.php';
lc4_ensure($conn);
lc3_sync($conn, $cid);

const LC3_SUBMIT_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx', 'application/zip' => 'zip', 'text/plain' => 'txt'];
const LC3_MAX_ATTEMPTS = 3;

$LID = (int) ($_SESSION['lc_learner'] ?? 0);
$LC_CHILD = $LID ? lc4_child($conn, $cid, $LID) : null;
if ($LID && !$LC_CHILD) { $LID = 0; unset($_SESSION['lc_learner'], $_SESSION['lc_child_mode']); }
$LC_CHILD_MODE = $LC_CHILD && !empty($_SESSION['lc_child_mode']);
$LC_WHO = $LC_CHILD ? $LC_CHILD['first_name'] : 'you';

function lc3p_go(string $to, string $kind, string $msg): void { header('Location: ' . $to . (strpos($to, '?') === false ? '?' : '&') . $kind . '=' . rawurlencode($msg)); exit; }

function lc3p_tabs(string $active): void
{
    global $conn, $cid, $LC_CHILD_MODE;
    if ($LC_CHILD_MODE) {
        $tabs = ['learn.php' => ['play-btn', 'My online courses'], 'learn_exam.php' => ['pencil-square', 'Examinations'], 'learn_progress.php' => ['graph-up', 'My progress']];
    } else {
        $tabs = ['learning.php?tab=explore' => ['compass', 'Explore courses'], 'learning.php?tab=apps' => ['file-earmark-text', 'My applications'], 'learning.php?tab=learning' => ['mortarboard', 'My learning'], 'learn.php' => ['play-btn', 'Online courses'], 'learn_exam.php' => ['pencil-square', 'Examinations'] /* NEW (batch 70) */, 'learn_tutor.php' => ['person-video3', 'Tutors'] /* NEW (batch 71) */, 'learn_progress.php' => ['graph-up', 'My progress'] /* NEW (batch 73) */, 'learn_family.php' => ['people', 'My children']];
        if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM lc_institutions WHERE customer_id = $cid AND status = 'active' LIMIT 1"))) { $tabs['learn_institution.php'] = ['building', 'Our learners']; }
        $tabs['learning.php?tab=internships'] = ['briefcase', 'Internships'];
    }
    echo '<ul class="nav nav-pills mb-3 small">';
    foreach ($tabs as $h => [$i, $l]) { echo '<li class="nav-item"><a class="nav-link' . ($h === $active ? ' active' : '') . '" href="' . $h . '"><i class="bi bi-' . $i . '"></i> ' . $l . '</a></li>'; }
    echo '</ul>';
}

/** "Learning as …" line with the switch (guardians) or the way back (child mode). */
function lc3p_who(): void
{
    global $conn, $cid, $LID, $LC_CHILD, $LC_CHILD_MODE;
    if ($LC_CHILD_MODE) {
        echo '<div class="card mb-3" style="border-left:4px solid #0A7A4B"><div class="card-body py-2 small d-flex flex-wrap justify-content-between align-items-center gap-2"><span><i class="bi bi-person-hearts"></i> Hello <b>' . portal_e($LC_CHILD['first_name']) . '</b>! These are your lessons.</span><a href="learn_family.php?exit=1" class="btn btn-sm btn-outline-secondary py-0">Back to the parent account</a></div></div>';
        return;
    }
    $kids = lc4_children($conn, $cid);
    if (!$kids) { return; }
    echo '<div class="d-flex flex-wrap align-items-center gap-1 mb-2 small"><span class="text-muted me-1">Learning as:</span>';
    echo '<a href="learn_family.php?as=0" class="btn btn-sm py-0 ' . ($LID === 0 ? 'btn-primary' : 'btn-outline-primary') . '">Me</a>';
    foreach ($kids as $k) { echo '<a href="learn_family.php?as=' . (int) $k['id'] . '" class="btn btn-sm py-0 ' . ($LID === (int) $k['id'] ? 'btn-primary' : 'btn-outline-primary') . '">' . portal_e($k['first_name']) . ($k['status'] === 'paused' ? ' (paused)' : '') . '</a>'; }
    echo '</div>';
}

function lc3p_bar(int $pct): string
{
    return '<div class="progress" style="height:6px" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100" aria-label="Progress"><div class="progress-bar" style="width:' . $pct . '%"></div></div>';
}

/** The lowest price shown on a course card. */
function lc3p_from(mysqli $conn, int $courseId): ?array
{
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT MIN(price) p, COUNT(*) n FROM lc_products WHERE is_active = 1 AND course_id = $courseId"));
    return $r && (int) $r['n'] ? $r : null;
}

/** For a purchase for the account holder: the one-time "I am 18 or older" confirmation (minors learn in a child profile). */
function lc3p_adult_box(): string
{
    global $conn, $cid, $LID;
    if ($LID || lc4_adult_confirmed($conn, $cid)) { return ''; }
    return '<label class="d-block small my-1"><input type="checkbox" name="adult" value="1" required> I am 18 or older (for a child, use <a href="learn_family.php">My children</a>)</label>';
}

/** Daily time limit set by the guardian is used up. */
function lc3p_time_up(): bool
{
    global $conn, $cid, $LID, $LC_CHILD;
    return $LC_CHILD && (int) $LC_CHILD['daily_minutes'] > 0 && lc4_today_seconds($conn, $cid, $LID) >= 60 * (int) $LC_CHILD['daily_minutes'];
}