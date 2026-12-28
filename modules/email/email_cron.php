<?php
/**
 * NEW FILE: modules/email/email_cron.php — sends the queued emails that are due (spec 23, Task 4E).
 * Same access as the SMS daily task: an Administrator in the browser, the command line, or an online scheduler
 * with ?key= the SMS daily task key (config/sms.php). Safe to run every few minutes.
 */
$isCli = PHP_SAPI === 'cli';
require __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/sms_helpers.php'; // the daily task key
require_once __DIR__ . '/../../includes/email_center.php';
$keyOk = !$isCli && defined('SMS_CRON_KEY') && strlen((string) SMS_CRON_KEY) >= 20 && isset($_GET['key']) && hash_equals((string) SMS_CRON_KEY, (string) $_GET['key']);
if (!$isCli && !$keyOk) { require_role(['Admin']); }
em_ensure($conn);
$n = em_queue_run($conn, 200);
header('Content-Type: text/plain; charset=utf-8');
echo 'Email queue: ' . $n . ' sent or attempted at ' . date('Y-m-d H:i:s') . "\n";