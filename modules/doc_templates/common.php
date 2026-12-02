<?php
/**
 * NEW FILE: modules/doc_templates/common.php — DOCUMENT TEMPLATES (the reusable template engine, includes/doc_engine.php).
 * Permissions: doc_templates.view (see templates and previews) · manage (create, edit, upload logo / signatures, activate)
 * · approve (activate templates of legal document types, e.g. service agreements, after legal review).
 */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/doc_engine.php';
require_role(['Admin', 'Manager', 'Employee']);
de_ensure($conn);
$DT_ME = (int) ($_SESSION['user_id'] ?? 0);
function dtc(mysqli $conn, string $a): bool { return access_can('doc_templates.' . $a, $conn); }
function dt_require(mysqli $conn, string $a): void { if (!dtc($conn, $a)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; } }
function dt_csrf_field(): string { if (empty($_SESSION['dt_csrf'])) { $_SESSION['dt_csrf'] = bin2hex(random_bytes(16)); } return '<input type="hidden" name="csrf" value="' . $_SESSION['dt_csrf'] . '">'; }
function dt_csrf_ok(): bool { return isset($_POST['csrf'], $_SESSION['dt_csrf']) && hash_equals($_SESSION['dt_csrf'], (string) $_POST['csrf']); }
function dt_go(string $url, string $type, string $msg): void { header('Location: ' . $url . (strpos($url, '?') === false ? '?' : '&') . $type . '=' . urlencode($msg)); exit; }
function dt_head(string $title, string $sub = ''): void
{
    echo '<style>.dt-card{background:#fff;border:1px solid #E4E7EF;border-radius:10px;padding:12px 14px;margin-bottom:12px}.dt-card h6{font-weight:700;color:#0B1A8C;font-size:14px;margin-bottom:8px}
        .dt-tbl td,.dt-tbl th{font-size:12.5px;vertical-align:middle;padding:5px 8px}.dt-tbl th{color:#5B6275;background:#F7F8FB;font-weight:600}.dt-muted{font-size:12px;color:#8A90A2}
        .dt-form label{font-size:12px;color:#5B6275;margin-bottom:2px}.dt-form .form-control,.dt-form .form-select{font-size:13px;padding:4px 8px}.dt-ph{display:inline-block;font-size:11px;background:#EEF3FF;color:#1E2FE0;border-radius:6px;padding:1px 6px;margin:2px;cursor:pointer;border:0}</style>';
    echo '<div class="mb-2"><h3 class="mb-0">' . de_e($title) . '</h3><div class="small text-muted">' . de_e($sub !== '' ? $sub : 'Document Templates · one template engine for certificates, letters and agreements') . '</div></div>';
    foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { echo '<div class="alert alert-' . $c . ' py-2 small">' . de_e($_GET[$k]) . '</div>'; } }
}
/** Read the settings from the edit form (shared by save and preview). */
function dt_settings_from_post(mysqli $conn, array $base, string $type, ?int $actor): array
{
    $s = $base;
    $str = function (string $k, int $max) { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $max); };
    $s['page'] = isset(DE_PAGES[$_POST['page'] ?? '']) ? $_POST['page'] : 'A4';
    $s['orientation'] = ($_POST['orientation'] ?? 'P') === 'L' ? 'L' : 'P';
    $s['border'] = isset(DE_BORDERS[$_POST['border'] ?? '']) ? $_POST['border'] : 'none';
    $s['accent'] = isset(DE_COLORS[$_POST['accent'] ?? '']) ? $_POST['accent'] : '#0B1A8C';
    $s['font'] = isset(DE_FONTS[$_POST['font'] ?? '']) ? $_POST['font'] : 'dejavuserif';
    $s['show_logo'] = !empty($_POST['show_logo']) ? 1 : 0;
    foreach (['title' => 200, 'subtitle' => 200, 'body' => 30000, 'footer' => 300] as $k => $m) { $s[$k] = $str($k, $m); }
    $s['number_prefix'] = preg_replace('/[^A-Z0-9-]/', '', strtoupper($str('number_prefix', 20))) ?: (de_types()[$type]['prefix'] ?? 'RM-DOC');
    $s['skills_mode'] = ($_POST['skills_mode'] ?? '') === 'proven' ? 'proven' : 'confirmed';
    $s['min_level'] = max(1, min(4, (int) ($_POST['min_level'] ?? 1)));
    $s['show_achievements'] = !empty($_POST['show_achievements']) ? 1 : 0;
    // Images: only when a file is uploaded with a real image (PNG / JPG); "remove" clears it. Previews never store files.
    if ($actor !== null) {
        $img = ['image/png' => 'png', 'image/jpeg' => 'jpg'];
        if (!empty($_POST['logo_remove'])) { $s['logo_ref'] = null; }
        if (!empty($_FILES['logo']['name'])) { $s['logo_ref'] = evidence_save($conn, $_FILES['logo'], $actor, $img, 2 * 1024 * 1024); }
    }
    $sig = [];
    for ($i = 0; $i < 2; $i++) {
        $g = ['name' => mb_substr(trim((string) ($_POST['sig_name'][$i] ?? '')), 0, 120), 'title' => mb_substr(trim((string) ($_POST['sig_title'][$i] ?? '')), 0, 120), 'image_ref' => $base['signatures'][$i]['image_ref'] ?? null];
        if ($actor !== null) {
            if (!empty($_POST['sig_remove'][$i])) { $g['image_ref'] = null; }
            $f = isset($_FILES['sig_img']['name'][$i]) && $_FILES['sig_img']['name'][$i] !== '' ? ['name' => $_FILES['sig_img']['name'][$i], 'type' => $_FILES['sig_img']['type'][$i], 'tmp_name' => $_FILES['sig_img']['tmp_name'][$i], 'error' => $_FILES['sig_img']['error'][$i], 'size' => $_FILES['sig_img']['size'][$i]] : null;
            if ($f) { $g['image_ref'] = evidence_save($conn, $f, $actor, ['image/png' => 'png', 'image/jpeg' => 'jpg'], 2 * 1024 * 1024); }
        }
        $sig[] = $g;
    }
    $s['signatures'] = $sig;
    // NEW (rich editor): formatted body, page header / footer, margins, base text style, positioned elements
    if (isset($_POST['body_html'])) { $s['body_html'] = rt_clean((string) $_POST['body_html']); }
    foreach (['header_html', 'pfooter_html'] as $k) { if (isset($_POST[$k])) { $s[$k] = rt_clean((string) $_POST[$k]); } }
    if (isset($_POST['margins'])) { $s['margins'] = array_map(function ($i) { return max(0, min(60, round((float) ($_POST['margins'][$i] ?? 10), 1))); }, [0, 1, 2, 3]); }
    if (isset($_POST['base_size'])) { $s['base_size'] = max(7, min(20, round((float) $_POST['base_size'], 1))); }
    if (isset($_POST['line_height'])) { $s['line_height'] = max(1, min(3, round((float) $_POST['line_height'], 2))); }
    if (isset($_POST['para_space'])) { $s['para_space'] = max(0, min(30, round((float) $_POST['para_space'], 1))); }
    if (isset($_POST['text_color'])) { $s['text_color'] = preg_match('/^#[0-9a-f]{6}$/i', (string) $_POST['text_color']) ? $_POST['text_color'] : '#1E2333'; }
    if (isset($_POST['margins'])) { $s['show_title'] = !empty($_POST['show_title']) ? 1 : 0; }
    if (isset($_POST['box'])) {
        $bx = [];
        foreach ((array) $_POST['box'] as $b) {
            $txt = mb_substr(trim((string) ($b['text'] ?? '')), 0, 600); if ($txt === '') { continue; }
            $bx[] = ['text' => $txt, 'x' => max(0, min(400, (float) ($b['x'] ?? 0))), 'y' => max(0, min(400, (float) ($b['y'] ?? 0))), 'w' => max(10, min(400, (float) ($b['w'] ?? 60))),
                     'size' => max(6, min(60, (float) ($b['size'] ?? 11))), 'align' => in_array($b['align'] ?? '', ['left', 'center', 'right'], true) ? $b['align'] : 'left',
                     'color' => preg_match('/^#[0-9a-f]{6}$/i', (string) ($b['color'] ?? '')) ? $b['color'] : '#1E2333', 'bold' => !empty($b['bold']) ? 1 : 0];
        }
        $s['boxes'] = array_slice($bx, 0, 12);
    }
    return $s;
}