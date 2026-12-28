<?php
/**
 * NEW FILE: modules/email/index.php — EMAIL MANAGEMENT: every automatic email, what triggers it, who receives it,
 * whether it is on, when it is sent, and how it went in the last 30 days.
 */
require __DIR__ . '/common.php';
$cat = em_catalog();
$since = date('Y-m-d H:i:s', strtotime('-30 days'));
$stats = [];
foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT event, status, COUNT(*) n, MAX(created_at) last FROM em_log WHERE created_at >= '$since' GROUP BY event, status"), MYSQLI_ASSOC) as $r) {
    $stats[$r['event']][$r['status']] = (int) $r['n']; $stats[$r['event']]['last'] = max($stats[$r['event']]['last'] ?? '', (string) $r['last']);
}
$mods = array_values(array_unique(array_column($cat, 'module')));
$fm = in_array($_GET['module'] ?? '', $mods, true) ? $_GET['module'] : '';
$tot = ['sent' => 0, 'failed' => 0, 'queued' => 0, 'off' => 0];
foreach ($stats as $s) { foreach (['sent', 'failed', 'queued'] as $k) { $tot[$k] += $s[$k] ?? 0; } $tot['off'] += ($s['disabled'] ?? 0) + ($s['blocked'] ?? 0); }
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
emm_tabs($conn, 'index.php', 'Email Management');
?>
<div class="row g-2 mb-3">
<?php foreach ([['Sent (30 days)', $tot['sent']], ['Failed (30 days)', $tot['failed']], ['Waiting in the queue', (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM em_queue WHERE status = 'pending'"))[0]], ['Not sent: switched off / not allowed', $tot['off']]] as [$l, $v]) { ?>
    <div class="col-6 col-md-3"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-muted"><?= em_e($l); ?></div><div class="fs-5 fw-bold <?= $l === 'Failed (30 days)' && $v ? 'text-danger' : ''; ?>"><?= number_format($v); ?></div></div></div></div>
<?php } ?>
</div>
<form class="d-flex gap-1 mb-2 small"><select name="module" class="form-select form-select-sm" style="max-width:240px" onchange="this.form.submit()"><option value="">All modules</option><?php foreach ($mods as $m) { ?><option <?= $fm === $m ? 'selected' : ''; ?>><?= em_e($m); ?></option><?php } ?></select></form>
<div class="card border-0 shadow-sm"><div class="card-body p-0"><div class="table-responsive"><table class="table table-sm table-hover small mb-0 align-middle">
    <thead><tr><th class="ps-3">Email</th><th>Module</th><th>Sent when</th><th>Recipients</th><th>Timing</th><th>Status</th><th class="text-end">30 days</th><th></th></tr></thead><tbody>
    <?php foreach ($cat as $ev => $c) { if ($fm && $c['module'] !== $fm) { continue; } $t = em_tpl($conn, $ev); $r = $t['rules']; $st = $stats[$ev] ?? []; ?>
    <tr>
        <td class="ps-3"><a href="template.php?event=<?= urlencode($ev); ?>" class="fw-semibold"><?= em_e($c['name']); ?></a><div class="text-muted text-truncate" style="max-width:280px" title="<?= em_e($t['subject']); ?>">Subject: <?= em_e($t['subject']); ?></div></td>
        <td><?= em_e($c['module']); ?><div class="text-muted"><?= em_e(EM_KINDS[$c['kind']]); ?></div></td>
        <td style="max-width:260px"><?= em_e($c['trigger']); ?></td>
        <td><?= em_e(implode(', ', array_map(function ($x) { return EM_RECIPIENTS[$x] ?? $x; }, (array) $r['audience']))); ?><?= !empty($r['copy_admins']) ? '<div class="text-muted">+ copy to Administrators</div>' : ''; ?><?= !empty($r['cc']) ? '<div class="text-muted">+ ' . em_e($r['cc']) . '</div>' : ''; ?></td>
        <td class="text-nowrap"><?= $r['schedule'] === 'delay' ? (int) $r['delay'] . ' min after' : ($r['schedule'] === 'window' ? 'Sending hours' : 'At once'); ?><?= $r['dedupe'] === 'once' ? '<div class="text-muted">once per record</div>' : ($r['dedupe'] === 'interval' ? '<div class="text-muted">max every ' . (int) $r['interval'] . ' h</div>' : ''); ?></td>
        <td><?= $c['kind'] === 'security' ? '<span class="badge bg-primary">Always on</span>' : ((int) $t['active'] ? '<span class="badge bg-success">On</span>' : '<span class="badge bg-secondary">Off</span>'); ?><?= $t['custom'] ? '<div class="text-muted">v' . (int) $t['version'] . '</div>' : '<div class="text-muted">standard</div>'; ?></td>
        <td class="text-end text-nowrap"><?= (int) ($st['sent'] ?? 0); ?> sent<?= !empty($st['failed']) ? '<div class="text-danger">' . (int) $st['failed'] . ' failed</div>' : ''; ?><?= !empty($st['last']) ? '<div class="text-muted">last ' . date('d M', strtotime($st['last'])) . '</div>' : ''; ?></td>
        <td class="text-end pe-3"><a href="template.php?event=<?= urlencode($ev); ?>" class="btn btn-outline-primary btn-sm py-0"><?= emm_can('templates', $conn) ? 'Edit' : 'Open'; ?></a></td>
    </tr>
    <?php } ?>
    </tbody></table></div></div></div>
<div class="small text-muted mt-2">Security emails (sign-in and reset codes, blocked accounts) can be reworded but never switched off or delayed. The sender address and the mail server are set on the server (config/mail.php).</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>