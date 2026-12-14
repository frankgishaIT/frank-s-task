<?php
/**
 * NEW FILE: modules/skillbank/common.php — shared by the RM SKILLBANK pages.
 * Permissions (Roles & Permissions → RM SkillBank):
 *   view      open SkillBank, see and update one's OWN skills profile (declare, add evidence, request corrections / assessment)
 *   profiles  see every employee's skills profile and the company capability overview
 *   audit     conduct the initial skills audit: record skills on behalf of existing employees (as Declared)
 *   assess    record assessments (practical, written, oral, certificate, portfolio, completed work, references)
 *   verify    approve assessments → Verified / Partially Verified / Workplace Proven (also limited by each category's rule)
 *   taxonomy  add, edit, deactivate and reorganise categories and skills
 *   recruit   publish job opportunities (Customer Portal / Learning Centre), review applications, hire (links to the existing employee)
 *   review    review external referrals / delegations made while an employee had matching verified skills, and their reports
 *   reports   see every employee's weekly / monthly performance report, add supervisor context, generate reports
 *   settings  performance scoring profiles (weights per department, targets)
 *   certificates  issue recognition certificates, prepare competency certificates and recommendations, award categories
 *   cert_approve  approve / reject / revoke certificates and recommendations (never about oneself)
 *   compensation  salary review & promotion recommendations and management decisions (HR / management)
 * Nobody may assess or verify their own skills, whatever their permissions.
 */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/notification_helper.php';
require_once __DIR__ . '/../../includes/skillbank_helpers.php';
require_once __DIR__ . '/../../includes/table_kit.php';
require_role(['Admin', 'Manager', 'Employee']);
sb_ensure($conn);
try { sb_sweep($conn); } catch (Throwable $e) { error_log('sb_sweep: ' . $e->getMessage()); }
$SB_ME = (int) ($_SESSION['user_id'] ?? 0);

function sbc(mysqli $conn, string $a): bool { return access_can('skillbank.' . $a, $conn); }
function sb_require(mysqli $conn, string $a): void { if (!sbc($conn, $a)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; } }
function sb_csrf_field(): string { if (empty($_SESSION['sb_csrf'])) { $_SESSION['sb_csrf'] = bin2hex(random_bytes(16)); } return '<input type="hidden" name="csrf" value="' . $_SESSION['sb_csrf'] . '">'; }
function sb_csrf_ok(): bool { return isset($_POST['csrf'], $_SESSION['sb_csrf']) && hash_equals($_SESSION['sb_csrf'], (string) $_POST['csrf']); }
function sb_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }

function sb_tabs(mysqli $conn, string $active, string $title, string $sub = ''): void
{
    $tabs = [['index.php', 'Overview', 'view'], ['analytics.php', 'Analytics', 'profiles'], ['profile.php', 'My skills', 'view'], ['profiles.php', 'Profiles', 'profiles'], ['audit.php', 'Skills audit', 'audit'],
             ['verify.php', 'Verification', 'assess|verify'], ['taskers.php', 'RM Taskers', 'profiles|assess|verify'], ['opportunities.php', 'Recruitment', 'recruit'], ['referrals.php', 'Referrals', 'view'], ['performance.php', 'Performance', 'view'], ['certificates.php', 'Certificates', 'view'], ['service_skills.php', 'Service skills', 'view'], ['utilization.php', 'Skill use', 'view'], ['compensation.php', 'Salary & promotion', 'compensation'], ['skills.php', 'Taxonomy', 'view']];
    echo '<style>.sb-tabs{display:flex;flex-wrap:wrap;overflow-x:auto;gap:2px;border-bottom:1px solid #E4E7EF;margin-bottom:14px;scrollbar-width:none}.sb-tabs::-webkit-scrollbar{display:none}
        .sb-tabs a{padding:6px 9px;font-size:12.5px;color:#5B6275;text-decoration:none;border-bottom:2px solid transparent;white-space:nowrap}.sb-tabs a.on{color:#1E2FE0;border-bottom-color:#1E2FE0;font-weight:600}
        .sb-pill{display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;white-space:nowrap}
        .sb-k{background:#fff;border:1px solid #E4E7EF;border-radius:10px;padding:10px 12px;height:100%}.sb-k .l{font-size:12px;color:#6B7280}.sb-k .v{font-weight:700;font-size:1.15rem;color:#0B1A8C}.sb-k .s{font-size:11.5px;color:#8A90A2}
        .sb-card{background:#fff;border:1px solid #E4E7EF;border-radius:10px;padding:12px 14px;margin-bottom:12px}.sb-card h6{font-weight:700;color:#0B1A8C;margin-bottom:8px;font-size:14px}
        .sb-tbl td,.sb-tbl th{font-size:12.5px;vertical-align:middle;padding:5px 8px}.sb-tbl th{color:#5B6275;font-weight:600;background:#F7F8FB}
        .sb-muted{font-size:12px;color:#8A90A2}.sb-legend{font-size:11.5px;color:#5B6275}.sb-form label{font-size:12px;color:#5B6275;margin-bottom:2px}
        .sb-form .form-control,.sb-form .form-select{font-size:13px;padding:4px 8px}</style>';
    echo '<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-2"><div><h3 class="mb-0">' . sb_e($title) . '</h3><div class="small text-muted">'
        . ($sub !== '' ? sb_e($sub) : 'RM SkillBank · what our people can actually do — declared, verified and proven at work') . '</div></div></div>';
    echo '<div class="sb-tabs">';
    foreach ($tabs as [$f, $l, $perm]) {
        $ok = false; foreach (explode('|', $perm) as $p) { $ok = $ok || sbc($conn, $p); }
        if ($ok) { echo '<a href="' . $f . '" class="' . ($f === $active ? 'on' : '') . '">' . $l . '</a>'; }
    }
    echo '</div>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . sb_e($_GET[$k]) . '</div>'; } }
}

/** Level <select>. */
function sb_level_select(string $name, ?int $sel, bool $blank = true, string $attrs = ''): string
{
    $o = '<select name="' . sb_e($name) . '" class="form-select form-select-sm" ' . $attrs . '>' . ($blank ? '<option value="">—</option>' : '');
    foreach (SB_LEVELS as $k => $l) { $o .= '<option value="' . $k . '"' . ($sel === $k ? ' selected' : '') . '>' . $k . ' · ' . $l . '</option>'; }
    return $o . '</select>';
}

/** Skill <select> grouped by category. */
function sb_skill_select(mysqli $conn, string $name, array $exclude = [], string $attrs = ''): string
{
    $o = '<select name="' . sb_e($name) . '" class="form-select form-select-sm" ' . $attrs . '><option value="">Choose a skill…</option>';
    foreach (sb_skill_options($conn) as $cat => $skills) {
        $o .= '<optgroup label="' . sb_e($cat) . '">';
        foreach ($skills as $s) { if (!in_array((int) $s['id'], $exclude, true)) { $o .= '<option value="' . (int) $s['id'] . '">' . sb_e($s['name']) . '</option>'; } }
        $o .= '</optgroup>';
    }
    return $o . '</select>';
}

function sb_evidence_link(?string $ref): string
{
    return $ref ? '<a href="file.php?ref=' . urlencode($ref) . '" target="_blank" class="small"><i class="bi bi-paperclip"></i> file</a>' : '';
}