<?php
/**
 * NEW FILE (spec 20, Task 2): includes/doc_guard.php — documents that open safely.
 * A page that sends a document (PDF letter, invoice, uploaded file…) calls dg_guard() first. If anything then goes wrong
 * (a template not active, a missing file, a PHP error), the person no longer gets a blank "This page isn't working" (HTTP 500):
 *   - they see a short, clear message with a reference number (DOC-123);
 *   - the real cause (message, file and line, address) is saved in doc_errors, where Admins read it under
 *     RM Administration › Document Check (modules/tools/doc_check.php), together with a check of every stored file.
 * dg_message() is used for an expected refusal (not this customer's document, fees overdue…): a readable page with the reason.
 */

function dg_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        mysqli_query($conn, "CREATE TABLE IF NOT EXISTS doc_errors (
            id INT(11) NOT NULL AUTO_INCREMENT, side VARCHAR(10) NOT NULL DEFAULT 'portal', kind VARCHAR(30) NOT NULL, ref VARCHAR(80) NOT NULL DEFAULT '',
            customer_id INT(11) NULL, user_id INT(11) NULL, message VARCHAR(500) NOT NULL, place VARCHAR(255) NULL, url VARCHAR(300) NULL,
            created_at DATETIME NOT NULL, PRIMARY KEY (id), KEY c (created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { error_log('dg_ensure: ' . $e->getMessage()); }
}

/** Call once, right after the page has checked who is signed in, before the document is produced. */
function dg_guard(?mysqli $conn, string $kind, string $ref = '', ?int $customerId = null, string $side = 'portal'): void
{
    $GLOBALS['DG_CTX'] = ['conn' => $conn, 'kind' => $kind, 'ref' => $ref, 'customer' => $customerId, 'side' => $side, 'done' => false];
    set_exception_handler(function (Throwable $e) { dg_fail($e->getMessage(), basename($e->getFile()) . ':' . $e->getLine(), $e instanceof RuntimeException); });
    register_shutdown_function(function () {
        $e = error_get_last();
        if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
            dg_fail((string) $e['message'], basename((string) $e['file']) . ':' . $e['line'], false);
        }
    });
}

/** Records the failure and shows the person a clear page instead of an empty error. */
function dg_fail(string $message, string $place, bool $expected = false): void
{
    $ctx = $GLOBALS['DG_CTX'] ?? ['conn' => null, 'kind' => 'document', 'ref' => '', 'customer' => null, 'side' => 'portal', 'done' => false];
    if (!empty($ctx['done'])) { return; }
    $GLOBALS['DG_CTX']['done'] = true;
    $id = 0;
    $conn = ($ctx['conn'] ?? null) instanceof mysqli ? $ctx['conn'] : null;
    $msg = mb_substr(preg_replace('/\s+/', ' ', $message), 0, 500);
    error_log('Document failed [' . $ctx['side'] . ' ' . $ctx['kind'] . ' ' . $ctx['ref'] . ']: ' . $msg . ' at ' . $place);
    if ($conn) {
        try {
            dg_ensure($conn);
            $uid = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
            $url = mb_substr((string) ($_SERVER['REQUEST_URI'] ?? ''), 0, 300); $now = date('Y-m-d H:i:s');
            $kind = mb_substr((string) $ctx['kind'], 0, 30); $ref = mb_substr((string) $ctx['ref'], 0, 80); $cid = $ctx['customer'] !== null ? (int) $ctx['customer'] : null; $side = (string) $ctx['side'];
            $s = mysqli_prepare($conn, 'INSERT INTO doc_errors (side, kind, ref, customer_id, user_id, message, place, url, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'sssiissss', $side, $kind, $ref, $cid, $uid, $msg, $place, $url, $now);
            mysqli_stmt_execute($s);
            $id = (int) mysqli_insert_id($conn);
        } catch (Throwable $e) { error_log('dg_fail could not record: ' . $e->getMessage()); }
    }
    $notReady = $expected && stripos($message, 'No active template') !== false;
    $text = $notReady
        ? 'This document is not ready yet: its layout is waiting for approval. Our team has been told and will make it available.'
        : 'This document cannot be opened right now. Our team has been told and will fix it.';
    if (($ctx['side'] ?? 'portal') === 'staff') { $text .= ' Cause: ' . $msg; }
    dg_message($text . ($id ? ' Reference: DOC-' . $id . '.' : ''), 503, 'Document not available');
}

/** A short readable page (also shown inside the portal's document viewer). Ends the request. */
function dg_message(string $text, int $status = 404, string $title = 'Document not available'): void
{
    while (ob_get_level()) { @ob_end_clean(); }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header_remove('Content-Disposition');
    }
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e($title) . '</title></head>'
        . '<body style="margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#F5F6FB;color:#1F2340">'
        . '<div style="max-width:520px;margin:48px auto;padding:22px 24px;background:#fff;border:1px solid #DDE1F0;border-radius:12px">'
        . '<div style="font-weight:700;font-size:17px;margin-bottom:6px;color:#1A23B8">' . $e($title) . '</div>'
        . '<div style="font-size:15px;line-height:1.5">' . $e($text) . '</div></div></body></html>';
    exit;
}