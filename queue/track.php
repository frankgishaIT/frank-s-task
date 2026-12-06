<?php
/**
 * NEW FILE: queue/track.php — PUBLIC ticket tracking by its private link (spec 18, Task 1.8). Shows the ticket's
 * status, place in the queue, assigned employee (first name) and expected time; refreshes every minute. The customer
 * may cancel while waiting. Only the person holding the link (sent by SMS) sees it.
 */
require __DIR__ . '/sq_public.php';
$t = sq_by_token($conn, (string) ($_GET['t'] ?? $_POST['t'] ?? ''));
if (!$t) { http_response_code(404); sqp_page('Ticket', '<p>This ticket link is not valid.</p><a class="btn" href="index.php">Request a ticket</a>'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'cancel') { sq_customer_cancel($conn, $t); header('Location: track.php?t=' . $t['token']); exit; }
$st = $t['status']; $open = in_array($st, SQ_OPEN, true);
$label = ['Pending' => 'Waiting for a free employee', 'Assigned' => 'An employee will assist you', 'In Progress' => 'Being handled now', 'Completed' => 'Completed', 'Cancelled' => 'Cancelled', 'No Show' => 'Closed (you were not there)'][$st] ?? $st;
$step = ['Pending' => 1, 'Assigned' => 2, 'In Progress' => 3, 'Completed' => 4][$st] ?? 0;
$time = $t['expected_at'] ? date(date('Y-m-d', strtotime($t['expected_at'])) === date('Y-m-d') ? 'H:i' : 'd M H:i', strtotime($t['expected_at'])) : '—';
$rows = '<tr><td>Service</td><td>' . sq_e($t['product_name'] ?: 'General request') . '</td></tr>'
    . ($t['branch_name'] ? '<tr><td>Branch</td><td>' . sq_e($t['branch_name']) . '</td></tr>' : '')
    . ($st === 'Pending' ? '<tr><td>Your place in the queue</td><td>' . sq_position($conn, $t) . '</td></tr>' : '')
    . ($t['employee'] && $open ? '<tr><td>Assisted by</td><td>' . sq_e(strtok((string) $t['employee'], ' ')) . '</td></tr>' : '')
    . ($open && $st !== 'In Progress' ? '<tr><td>Expected assistance time</td><td><b>' . sq_e($time) . '</b></td></tr>' : '')
    . '<tr><td>Registered</td><td>' . date('d M Y H:i', strtotime($t['registered_at'])) . '</td></tr>';
$note = !empty($_GET['new']) ? '<p><b>Your ticket is registered.</b> Keep this page: it updates by itself. We also sent it to you by SMS.</p>' : (!empty($_GET['existing']) ? '<p><b>You already have an open ticket.</b> Here it is.</p>' : '');
sqp_page('Ticket ' . $t['number'],
    $note . '<div class="muted">Ticket</div><div class="big">' . sq_e($t['number']) . '</div><div style="margin:6px 0"><span class="st">' . sq_e($label) . '</span></div>'
    . ($step ? '<div class="steps">' . str_repeat('<div class="on"></div>', $step) . str_repeat('<div></div>', 4 - $step) . '</div>' : '')
    . '<table>' . $rows . '</table>'
    . (in_array($st, ['Pending', 'Assigned'], true) ? '<form method="post" style="margin-top:12px" onsubmit="return confirm(\'Cancel your ticket?\')"><input type="hidden" name="t" value="' . sq_e($t['token']) . '"><input type="hidden" name="do" value="cancel"><button class="btn btn2">I no longer need assistance</button></form>' : '')
    . (!$open ? '<p style="margin-top:14px"><a class="btn" href="index.php">Request a new ticket</a></p>' : '<p class="muted" style="margin-top:12px">This page refreshes every minute.</p>'), $open);