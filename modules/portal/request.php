<?php
// NEW FILE: modules/portal/request.php — one customer request: the conversation, answer, status.
require __DIR__ . '/portal_common.php';
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
$req = $id ? mysqli_fetch_assoc(mysqli_query($conn, 'SELECT r.*, c.name, c.phone FROM portal_requests r JOIN customers c ON c.id = r.customer_id WHERE r.id = ' . (int) $id)) : null;
if (!$req) { header('Location: index.php?error=' . urlencode('Request not found.')); exit; }
$rid = (int) $req['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!access_can('portal.edit', $conn)) { header('Location: request.php?id=' . $rid . '&error=' . urlencode('You may read requests but not answer them.')); exit; }
    $body = trim((string) ($_POST['body'] ?? ''));
    $status = in_array($_POST['status'] ?? '', ['Open', 'In progress', 'Resolved', 'Closed'], true) ? $_POST['status'] : $req['status'];
    if ($body !== '') {
        $uid = (int) current_user_id();
        $m = mysqli_prepare($conn, 'INSERT INTO portal_request_messages (request_id, from_customer, user_id, body) VALUES (?, 0, ?, ?)');
        mysqli_stmt_bind_param($m, 'iis', $rid, $uid, $body);
        mysqli_stmt_execute($m);
        if (portal_setting($conn, 'sms_on_reply', '1') === '1' && is_file(__DIR__ . '/../../includes/sms_center.php')) {
            require_once __DIR__ . '/../../includes/sms_center.php'; // CHANGED (Task 10): notification PORTAL_REPLY in SMS Management
            try { sms_notify($conn, 'PORTAL_REPLY', (string) $req['phone'], ['request_number' => portal_request_number($rid), 'customer_name' => mb_convert_case(strtok((string) $req['name'], ' ') ?: '', MB_CASE_TITLE, 'UTF-8')],
                ['to' => 'customer', 'ref_type' => 'portal_request', 'ref_id' => $rid, 'user' => $uid, 'customer_id' => (int) $req['customer_id']]); } catch (Throwable $x) {}
        }
    }
    $s = mysqli_prepare($conn, 'UPDATE portal_requests SET status = ?, updated_at = NOW() WHERE id = ?');
    mysqli_stmt_bind_param($s, 'si', $status, $rid);
    mysqli_stmt_execute($s);
    portal_log($conn, (int) $req['customer_id'], 'staff_answer', portal_request_number($rid) . ' → ' . $status . ' by ' . ($_SESSION['user_name'] ?? 'staff'));
    header('Location: request.php?id=' . $rid . '&success=' . urlencode($body !== '' ? 'Answer sent.' : 'Status saved.')); exit;
}
$msgs = mysqli_fetch_all(mysqli_query($conn, "SELECT m.*, u.names FROM portal_request_messages m LEFT JOIN users u ON u.id = m.user_id WHERE m.request_id = $rid ORDER BY m.id"), MYSQLI_ASSOC);
include '../../includes/header.php'; include '../../includes/sidebar.php';
portal_staff_tabs('index.php'); portal_staff_alerts();
?>
<h5 class="mb-1"><?= portal_request_number($rid); ?> · <?= $e($req['subject']); ?></h5>
<div class="small text-muted mb-3"><?= $e($req['type']); ?> · <?= $e($req['name']); ?> (<?= portal_customer_code((int) $req['customer_id']); ?>, <?= $e($req['phone']); ?>) · status <strong><?= $e($req['status']); ?></strong>
    · <a href="../customers/reports.php?report=statement&period=this_year&customer_id=<?= (int) $req['customer_id']; ?>">Customer statement</a>
    <?php if (in_array((string) ($_SESSION['user_role'] ?? ''), ['Admin', 'Manager'], true)) { ?>· <a href="../tasks/create.php?from=request:<?= (int) $rid; ?>">Create follow-up task</a><?php } ?>
    <?php if (function_exists('access_can') && access_can('customer_first.record', $conn)) { $cfCase = null; try { $cfCase = mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM cf_cases WHERE portal_request_id = ' . (int) $rid . ' LIMIT 1')); } catch (Throwable $ex) { } ?>
    · <?= $cfCase ? '<a href="../customer_first/case.php?id=' . (int) $cfCase[0] . '">RM Customer First case</a>' : '<a href="../customer_first/new.php?portal_request=' . (int) $rid . '">Open an RM Customer First case</a>'; ?><?php } // NEW (Customer First) ?></div>
<?php /* NEW (RM SkillBank): requested service → Primary Recommended Assignee (internal) */ try { require_once __DIR__ . '/../../includes/sb_match.php'; if (empty($_SESSION['sb_csrf'])) { $_SESSION['sb_csrf'] = bin2hex(random_bytes(16)); }
    echo sbm_request_panel($conn, $req, '<input type="hidden" name="csrf" value="' . $_SESSION['sb_csrf'] . '">'); } catch (Throwable $x) { error_log('sbm_request_panel: ' . $x->getMessage()); } ?>
<?php foreach ($msgs as $m) { ?>
<div class="card border-0 shadow-sm mb-2" style="<?= $m['from_customer'] ? 'margin-right:10%;' : 'margin-left:10%; border-left:3px solid #1E2FE0 !important;'; ?>"><div class="card-body py-2 small">
    <div class="text-muted mb-1"><?= $m['from_customer'] ? $e($req['name']) : 'RISE MOTIVE · ' . $e($m['names']); ?> · <?= date('d M Y, H:i', strtotime($m['created_at'])); ?></div>
    <div style="white-space:pre-wrap;"><?= $e($m['body']); ?></div></div></div>
<?php } ?>
<?php if (access_can('portal.edit', $conn)) { ?>
<form method="POST" class="card border-0 shadow-sm mt-3"><div class="card-body"><input type="hidden" name="id" value="<?= $rid; ?>">
    <textarea name="body" class="form-control mb-2" rows="3" maxlength="3000" placeholder="Your answer to the customer (they get an SMS that an answer is waiting)"></textarea>
    <div class="d-flex gap-2 align-items-center"><select name="status" class="form-select form-select-sm" style="max-width:200px;" data-no-search>
        <?php foreach (['Open', 'In progress', 'Resolved', 'Closed'] as $st) { ?><option <?= $req['status'] === $st ? 'selected' : ''; ?>><?= $st; ?></option><?php } ?></select>
        <button class="btn btn-primary btn-sm">Send / save</button></div>
</div></form>
<?php } ?>
<?php include '../../includes/footer.php'; ?>