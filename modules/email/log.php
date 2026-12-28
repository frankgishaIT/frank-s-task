<?php
/**
 * NEW FILE: modules/email/log.php — EMAIL DELIVERY LOG: every automatic email (sent, failed, queued, switched
 * off, not allowed, duplicate), filtered by email, status, address and dates; queued emails can be cancelled or
 * sent now, failed ones sent again. Security codes are never shown (they are hidden in the log).
 */
require __DIR__ . '/common.php';
$canEdit = emm_can('templates', $conn);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!emm_csrf_ok()) { emm_go('log.php', 'error', 'The page had expired.'); }
    if (!$canEdit) { emm_go('log.php', 'error', 'Not allowed.'); }
    $id = (int) ($_POST['id'] ?? 0); $do = (string) ($_POST['do'] ?? '');
    $l = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM em_log WHERE id = $id"));
    if (!$l) { emm_go('log.php', 'error', 'Not found.'); }
    if ($do === 'cancel' && $l['status'] === 'queued') {
        mysqli_query($conn, "UPDATE em_queue SET status = 'cancelled' WHERE log_id = $id AND status = 'pending'");
        mysqli_query($conn, "UPDATE em_log SET status = 'cancelled', detail = 'Cancelled in Email Management' WHERE id = $id");
        em_audit($conn, $l['event'], 'queued_cancelled', 'Email #' . $id . ' to ' . $l['to_email']); emm_go('log.php', 'success', 'Cancelled.');
    }
    if ($do === 'now' && $l['status'] === 'queued') {
        mysqli_query($conn, "UPDATE em_queue SET send_after = '" . date('Y-m-d H:i:s') . "' WHERE log_id = $id AND status = 'pending'"); em_queue_run($conn, 50);
        emm_go('log.php', 'success', 'Sent from the queue (see the status).');
    }
    if ($do === 'resend' && $l['status'] === 'failed' && (em_catalog()[$l['event']]['kind'] ?? '') !== 'security') {
        $ok = em_transport((string) $l['to_email'], (string) $l['to_name'], (string) $l['subject'], (string) $l['body']);
        em_log($conn, $l['event'], $l['to_email'], $l['to_name'], (string) $l['subject'], (string) $l['body'], $ok ? 'sent' : 'failed', 'Sent again from the log (#' . $id . ')', ['to' => $l['recipient_type'], 'ref_type' => $l['ref_type'], 'ref_id' => $l['ref_id']], null);
        emm_go('log.php', $ok ? 'success' : 'error', $ok ? 'Sent again.' : 'Still failing: check the mail server.');
    }
    emm_go('log.php', 'error', 'Not possible for this email.');
}
$cat = em_catalog();
$f = ['event' => isset($cat[$_GET['event'] ?? '']) ? $_GET['event'] : '', 'status' => isset(EM_STATUSES[$_GET['status'] ?? '']) ? $_GET['status'] : '', 'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80),
      'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime('-30 days')), 'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-d')];
$w = ["created_at >= '" . $f['from'] . " 00:00:00'", "created_at <= '" . $f['to'] . " 23:59:59'"];
if ($f['event']) { $w[] = "event = '" . mysqli_real_escape_string($conn, $f['event']) . "'"; }
if ($f['status']) { $w[] = "status = '" . mysqli_real_escape_string($conn, $f['status']) . "'"; }
if ($f['q'] !== '') { $qq = mysqli_real_escape_string($conn, $f['q']); $w[] = "(to_email LIKE '%$qq%' OR to_name LIKE '%$qq%' OR subject LIKE '%$qq%')"; }
$rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM em_log WHERE ' . implode(' AND ', $w) . ' ORDER BY id DESC LIMIT 300'), MYSQLI_ASSOC);
$view = (int) ($_GET['view'] ?? 0); $V = $view ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM em_log WHERE id = $view")) : null;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
emm_tabs($conn, 'log.php', 'Email Management');
?>
<form class="row g-1 mb-2 small">
    <div class="col-md-3"><select name="event" class="form-select form-select-sm"><option value="">All emails</option><?php foreach ($cat as $k => $c) { ?><option value="<?= $k; ?>" <?= $f['event'] === $k ? 'selected' : ''; ?>><?= em_e($c['name']); ?></option><?php } ?></select></div>
    <div class="col-md-2"><select name="status" class="form-select form-select-sm"><option value="">All statuses</option><?php foreach (EM_STATUSES as $k => $l) { ?><option value="<?= $k; ?>" <?= $f['status'] === $k ? 'selected' : ''; ?>><?= em_e($l); ?></option><?php } ?></select></div>
    <div class="col-md-3"><input name="q" class="form-control form-control-sm" placeholder="Address, name or subject" value="<?= em_e($f['q']); ?>"></div>
    <div class="col-6 col-md-1"><input type="date" name="from" class="form-control form-control-sm" value="<?= em_e($f['from']); ?>"></div>
    <div class="col-6 col-md-1"><input type="date" name="to" class="form-control form-control-sm" value="<?= em_e($f['to']); ?>"></div>
    <div class="col-md-2"><button class="btn btn-outline-primary btn-sm w-100">Filter</button></div>
</form>
<?php if ($V) { ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body small"><div class="d-flex justify-content-between"><h6 class="mb-1">Email #<?= (int) $V['id']; ?> · <?= em_e($V['subject']); ?></h6><a href="log.php" class="btn-close" aria-label="Close"></a></div>
    <div class="text-muted mb-1">To <?= em_e($V['to_email']); ?> · <?= em_e($cat[$V['event']]['name'] ?? $V['event']); ?> · <?= date('d M Y H:i', strtotime($V['created_at'])); ?> · <?= emm_badge($V['status']); ?> <?= em_e($V['detail']); ?></div>
    <iframe title="Email" sandbox="" style="width:100%;height:340px;border:1px solid #E4E7EF;border-radius:8px;background:#fff" srcdoc="<?= em_e($V['body']); ?>"></iframe></div></div>
<?php } ?>
<div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-hover small mb-0 align-middle">
    <thead><tr><th class="ps-3">When</th><th>Email</th><th>To</th><th>Subject</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $l) { ?><tr>
        <td class="ps-3 text-nowrap"><?= date('d M H:i', strtotime($l['created_at'])); ?></td>
        <td><?= em_e($cat[$l['event']]['name'] ?? $l['event']); ?></td>
        <td><?= em_e($l['to_email'] ?: '—'); ?><?= $l['recipient_type'] ? '<div class="text-muted">' . em_e(EM_RECIPIENTS[$l['recipient_type']] ?? $l['recipient_type']) . '</div>' : ''; ?></td>
        <td style="max-width:320px"><a href="?view=<?= (int) $l['id']; ?>"><?= em_e($l['subject']); ?></a></td>
        <td><?= emm_badge($l['status']); ?><?= $l['detail'] ? '<div class="text-muted">' . em_e($l['detail']) . '</div>' : ''; ?></td>
        <td class="text-end pe-3 text-nowrap"><?php if ($canEdit && $l['status'] === 'queued') { ?><form method="post" class="d-inline"><?= emm_csrf(); ?><input type="hidden" name="id" value="<?= (int) $l['id']; ?>"><button name="do" value="now" class="btn btn-outline-primary btn-sm py-0">Send now</button> <button name="do" value="cancel" class="btn btn-outline-secondary btn-sm py-0">Cancel</button></form>
            <?php } elseif ($canEdit && $l['status'] === 'failed' && ($cat[$l['event']]['kind'] ?? '') !== 'security') { ?><form method="post" class="d-inline"><?= emm_csrf(); ?><input type="hidden" name="id" value="<?= (int) $l['id']; ?>"><button name="do" value="resend" class="btn btn-outline-primary btn-sm py-0">Send again</button></form><?php } ?></td>
    </tr><?php } if (!$rows) { ?><tr><td colspan="6" class="text-center text-muted py-4">No email for these filters.</td></tr><?php } ?>
    </tbody></table></div></div></div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>