<?php
/** NEW FILE: modules/doc_templates/action.php — template changes (POST, CSRF, permission-checked, logged). */
require __DIR__ . '/common.php';
dt_require($conn, 'manage');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !dt_csrf_ok()) { dt_go('index.php', 'error', 'Your session expired. Please try again.'); }
$do = (string) ($_POST['do'] ?? '');
$me = $DT_ME;
try {
    if ($do === 'new') {
        $type = (string) ($_POST['type'] ?? '');
        if (!isset(de_types()[$type])) { dt_go('index.php', 'error', 'Unknown document type.'); }
        $s = json_encode(de_default_settings($type), JSON_UNESCAPED_UNICODE); $name = 'New ' . de_types()[$type]['label'];
        $st = mysqli_prepare($conn, "INSERT INTO doc_templates (doc_type, name, status, settings, created_by) VALUES (?, ?, 'Draft', ?, ?)"); mysqli_stmt_bind_param($st, 'sssi', $type, $name, $s, $me); mysqli_stmt_execute($st);
        $id = (int) mysqli_insert_id($conn); de_log($conn, null, $id, $me, 'template created', $name);
        dt_go('edit.php?id=' . $id, 'success', 'Template created as a draft. Edit, preview, then activate it.');
    }
    $t = de_template($conn, (int) ($_POST['id'] ?? 0));
    if (!$t) { dt_go('index.php', 'error', 'Template not found.'); }
    $id = (int) $t['id']; $now = date('Y-m-d H:i:s');
    switch ($do) {
    case 'save':
        $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 120) ?: $t['name'];
        $s = dt_settings_from_post($conn, $t['w'], $t['doc_type'], $me);
        // CHANGED: the formatted body (rich editor) counts as the body
        if ((trim($s['title']) === '' && (int) ($s['show_title'] ?? 1)) || (trim($s['body']) === '' && trim(strip_tags((string) ($s['body_html'] ?? ''))) === '')) { dt_go('edit.php?id=' . $id, 'error', 'Write the title and the body.'); }
        $js = json_encode($s, JSON_UNESCAPED_UNICODE);
        $u = mysqli_prepare($conn, 'UPDATE doc_templates SET name = ?, settings = ?, updated_at = ? WHERE id = ?'); mysqli_stmt_bind_param($u, 'sssi', $name, $js, $now, $id); mysqli_stmt_execute($u);
        de_log($conn, null, $id, $me, 'template edited', $name);
        dt_go('edit.php?id=' . $id, 'success', 'Working copy saved.' . ($t['status'] === 'Active' ? ' Documents still use v' . (int) $t['version'] . ' until you activate the changes.' : ''));
    case 'activate':
        if (de_types()[$t['doc_type']]['legal'] && !dtc($conn, 'approve')) { dt_go('edit.php?id=' . $id, 'error', 'This is a legal document type: only an authorised approver may activate it after legal review.'); }
        $legalNote = mb_substr(trim((string) ($_POST['legal_review'] ?? '')), 0, 200); // NEW (Phase 5): who reviewed the legal text is recorded with the version
        if (de_types()[$t['doc_type']]['legal'] && mb_strlen($legalNote) < 5) { dt_go('edit.php?id=' . $id, 'error', 'Record who carried out the legal review (name, qualification, date) before activating.'); }
        $v = (int) $t['version'] + 1; $js = json_encode($t['w'], JSON_UNESCAPED_UNICODE);
        $s = mysqli_prepare($conn, 'INSERT INTO doc_template_versions (template_id, version, settings, activated_by, activated_at) VALUES (?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'iisis', $id, $v, $js, $me, $now); mysqli_stmt_execute($s);
        $u = mysqli_prepare($conn, "UPDATE doc_templates SET status = 'Active', version = ?, approved_by = ?, approved_at = ? WHERE id = ?"); mysqli_stmt_bind_param($u, 'iisi', $v, $me, $now, $id); mysqli_stmt_execute($u);
        if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM doc_templates WHERE doc_type = '" . mysqli_real_escape_string($conn, $t['doc_type']) . "' AND status = 'Active' AND is_default = 1 AND id <> $id"))) { mysqli_query($conn, "UPDATE doc_templates SET is_default = 1 WHERE id = $id"); }
        de_log($conn, null, $id, $me, 'template activated', 'v' . $v . ($legalNote !== '' ? ' · legal review: ' . $legalNote : ''));
        dt_go('edit.php?id=' . $id, 'success', 'Activated as version ' . $v . '. New documents use it.');
    case 'deactivate':
        $others = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM doc_templates WHERE doc_type = '" . mysqli_real_escape_string($conn, $t['doc_type']) . "' AND status = 'Active' AND id <> $id"))[0];
        if (!$others) { dt_go('edit.php?id=' . $id, 'error', 'This is the only active template of its type: activate another one first.'); }
        mysqli_query($conn, "UPDATE doc_templates SET status = 'Inactive', is_default = 0 WHERE id = $id");
        $te = mysqli_real_escape_string($conn, $t['doc_type']);
        if (!mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM doc_templates WHERE doc_type = '$te' AND status = 'Active' AND is_default = 1"))) {
            $first = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM doc_templates WHERE doc_type = '$te' AND status = 'Active' ORDER BY id LIMIT 1"))[0];
            mysqli_query($conn, "UPDATE doc_templates SET is_default = 1 WHERE id = $first");
        }
        de_log($conn, null, $id, $me, 'template deactivated', '');
        dt_go('edit.php?id=' . $id, 'success', 'Deactivated.');
    case 'default':
        if ($t['status'] !== 'Active') { dt_go('edit.php?id=' . $id, 'error', 'Activate it first.'); }
        mysqli_query($conn, "UPDATE doc_templates SET is_default = 0 WHERE doc_type = '" . mysqli_real_escape_string($conn, $t['doc_type']) . "'");
        mysqli_query($conn, "UPDATE doc_templates SET is_default = 1 WHERE id = $id");
        de_log($conn, null, $id, $me, 'template made default', '');
        dt_go('index.php', 'success', '"' . $t['name'] . '" is now the default.');
    case 'duplicate':
        $js = json_encode($t['w'], JSON_UNESCAPED_UNICODE); $name = mb_substr('Copy of ' . $t['name'], 0, 120); $type = $t['doc_type'];
        $st = mysqli_prepare($conn, "INSERT INTO doc_templates (doc_type, name, status, settings, created_by) VALUES (?, ?, 'Draft', ?, ?)"); mysqli_stmt_bind_param($st, 'sssi', $type, $name, $js, $me); mysqli_stmt_execute($st);
        $nid = (int) mysqli_insert_id($conn); de_log($conn, null, $nid, $me, 'template duplicated', 'from #' . $id);
        dt_go('edit.php?id=' . $nid, 'success', 'Copy created as a draft.');
    }
} catch (RuntimeException $e) {
    dt_go('edit.php?id=' . (int) ($_POST['id'] ?? 0), 'error', $e->getMessage());
}
dt_go('index.php', 'error', 'Unknown action.');