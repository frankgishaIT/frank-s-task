<?php
/**
 * NEW FILE: portal/learn_common.php — shared start of the "Online courses" pages of the Customer Portal (spec 24, batch 63).
 * Access is brought in line with the learner's invoices on every page (paid → open, cancelled → closed).
 */
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/lc_access.php';
lc3_ensure($conn);
lc3_sync($conn, $cid);

const LC3_SUBMIT_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx', 'application/zip' => 'zip', 'text/plain' => 'txt'];
const LC3_MAX_ATTEMPTS = 3;

function lc3p_go(string $to, string $kind, string $msg): void { header('Location: ' . $to . (strpos($to, '?') === false ? '?' : '&') . $kind . '=' . rawurlencode($msg)); exit; }

function lc3p_tabs(string $active): void
{
    $tabs = ['learning.php?tab=explore' => ['compass', 'Explore courses'], 'learning.php?tab=apps' => ['file-earmark-text', 'My applications'], 'learning.php?tab=learning' => ['mortarboard', 'My learning'], 'learn.php' => ['play-btn', 'Online courses'], 'learning.php?tab=internships' => ['briefcase', 'Internships']];
    echo '<ul class="nav nav-pills mb-3 small">';
    foreach ($tabs as $h => [$i, $l]) { echo '<li class="nav-item"><a class="nav-link' . ($h === $active ? ' active' : '') . '" href="' . $h . '"><i class="bi bi-' . $i . '"></i> ' . $l . '</a></li>'; }
    echo '</ul>';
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