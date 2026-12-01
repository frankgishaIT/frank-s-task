<?php
/**
 * NEW FILE: modules/insights/index.php — BUSINESS INSIGHTS (spec 12.3: intelligent cross-module recommendations).
 * Combines records that already exist in Sales, Delegations, RM SkillBank, Tasks, Attendance, KPIs, RM Offerings,
 * Market Intelligence, Transactions, Customers and the Learning Centre (includes/rm_insights.php).
 * insights.view  see the insights (Admins: all; others: company-wide ones and those of their own department)
 * insights.manage  acknowledge, mark as actioned or dismiss (with a reason); every decision is logged.
 * Insights never change a record and are never decisions about an employee.
 */
if (session_status() === PHP_SESSION_NONE) { require_once __DIR__ . '/../../includes/session_boot.php'; rm_session_start(); }
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_role(['Admin', 'Manager', 'Employee']);
if (!access_can('insights.view', $conn)) { http_response_code(403); include __DIR__ . '/../../includes/access_denied.php'; exit; }
require_once __DIR__ . '/../../includes/rm_insights.php';
ri_ensure($conn);

function ri_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
$uid = (int) ($_SESSION['user_id'] ?? 0);
$me = ri_rows($conn, "SELECT id, names, role, department_id FROM users WHERE id = $uid")[0] ?? ['id' => $uid, 'names' => '', 'role' => (string) ($_SESSION['user_role'] ?? ''), 'department_id' => null];
$canManage = access_can('insights.manage', $conn);
if (empty($_SESSION['ri_csrf'])) { $_SESSION['ri_csrf'] = bin2hex(random_bytes(16)); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = 'index.php?' . http_build_query(array_intersect_key($_GET, array_flip(['area', 'sev', 'all'])));
    $go = function (string $t, string $m) use ($back) { header('Location: ' . $back . '&' . $t . '=' . urlencode($m)); exit; };
    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['ri_csrf'], (string) $_POST['csrf'])) { $go('error', 'The page had expired. Please try again.'); }
    if (!$canManage) { $go('error', 'You may view insights but not change their status.'); }
    $key = substr((string) ($_POST['key'] ?? ''), 0, 120); $do = (string) ($_POST['do'] ?? '');
    $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 500);
    [$list] = ri_get($conn);
    $ins = null; foreach ($list as $i) { if ($i['key'] === $key) { $ins = $i; } }
    if (!$ins || !ri_visible($ins, $me)) { $go('error', 'That insight is no longer current.'); }
    $map = ['ack' => ['Acknowledged', null], 'done' => ['Actioned', date('Y-m-d', strtotime('+30 days'))], 'dismiss' => ['Dismissed', date('Y-m-d', strtotime('+30 days'))], 'reopen' => ['Open', null]];
    if (!isset($map[$do])) { $go('error', 'Unknown action.'); }
    if ($do === 'dismiss' && mb_strlen($note) < 5) { $go('error', 'Give the reason for dismissing this insight.'); }
    [$st, $until] = $map[$do]; $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'UPDATE ri_state SET status = ?, note = ?, decided_by = ?, decided_at = ?, until_date = ? WHERE ikey = ?');
    mysqli_stmt_bind_param($s, 'ssisss', $st, $note, $uid, $now, $until, $key); mysqli_stmt_execute($s);
    $s = mysqli_prepare($conn, 'INSERT INTO ri_log (ikey, action, title, note, user_id) VALUES (?, ?, ?, ?, ?)');
    $t = mb_substr($ins['title'], 0, 200); mysqli_stmt_bind_param($s, 'ssssi', $key, $st, $t, $note, $uid); mysqli_stmt_execute($s);
    $go('success', ['Acknowledged' => 'Marked as acknowledged.', 'Actioned' => 'Marked as actioned. It will be checked again in 30 days.', 'Dismissed' => 'Dismissed for 30 days. The reason was recorded.', 'Open' => 'Reopened.'][$st]);
}

[$list, $at] = ri_get($conn, RI_CACHE_MIN, !empty($_GET['refresh']));
$states = ri_states($conn);
$list = array_values(array_filter($list, function ($i) use ($me) { return ri_visible($i, $me); }));
$showAll = !empty($_GET['all']);
$fa = isset(RI_AREAS[$_GET['area'] ?? '']) ? $_GET['area'] : '';
$fs = isset(RI_SEV[$_GET['sev'] ?? '']) ? $_GET['sev'] : '';
$open = array_values(array_filter($list, function ($i) use ($states) { return ri_is_open($states[$i['key']] ?? null); }));
$base = $showAll ? $list : $open;
$cnt = ['area' => [], 'sev' => ['high' => 0, 'medium' => 0, 'low' => 0]];
foreach ($base as $i) { $cnt['area'][$i['area']] = ($cnt['area'][$i['area']] ?? 0) + 1; $cnt['sev'][$i['severity']]++; }
$shown = array_values(array_filter($base, function ($i) use ($fa, $fs) { return (!$fa || $i['area'] === $fa) && (!$fs || $i['severity'] === $fs); }));
$names = array_column(ri_rows($conn, 'SELECT id, names FROM users'), 'names', 'id');
$visKeys = array_flip(array_column($list, 'key'));
$log = array_slice(array_values(array_filter(ri_rows($conn, 'SELECT * FROM ri_log ORDER BY id DESC LIMIT 200'), function ($l) use ($me, $visKeys) { return $me['role'] === 'Admin' || isset($visKeys[$l['ikey']]); })), 0, 15);
$q = function (array $p) { return 'index.php?' . http_build_query(array_filter(array_merge(array_intersect_key($_GET, array_flip(['area', 'sev', 'all'])), $p), function ($v) { return $v !== '' && $v !== null; })); };

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<style>
.ri-card{background:#fff;border:1px solid #E6E8F0;border-radius:10px;padding:12px 14px;margin-bottom:10px}
.ri-pill{display:inline-block;font-size:11px;font-weight:600;border-radius:20px;padding:1px 8px}
.ri-area{font-size:11.5px;color:#6B7280;text-transform:uppercase;letter-spacing:.03em}
.ri-title{font-weight:600;font-size:14px;margin:2px 0 4px}
.ri-small{font-size:12.5px}.ri-muted{color:#6B7280;font-size:12px}
.ri-ev td{padding:2px 8px 2px 0;font-size:12px;vertical-align:top}.ri-ev td:first-child{color:#6B7280;white-space:nowrap}
.ri-chip{font-size:12px;border:1px solid #E1E4EE;border-radius:16px;padding:2px 10px;text-decoration:none;color:#374151;display:inline-block;margin:0 4px 4px 0}
.ri-card .btn{font-size:12px}
.ri-card .form-control-sm{font-size:12px;padding:1px 8px}
.ri-chip.on{background:#4F46E5;border-color:#4F46E5;color:#fff}
.ri-stat{background:#F6F7FB;border-radius:8px;padding:6px 12px;font-size:12px}.ri-stat b{font-size:16px;display:block}
</style>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
  <div><h5 class="mb-0">Business Insights</h5>
    <div class="ri-muted">Recommendations drawn from connected MY MOTIVE records. They support management decisions; they never change records or decide anything about an employee.</div></div>
  <div class="text-end ri-muted">Updated <?= ri_e(date('d M Y H:i', strtotime($at))); ?> · <a href="<?= ri_e($q(['refresh' => 1])); ?>">Refresh</a></div>
</div>
<?php foreach (['success' => 'success', 'error' => 'danger'] as $k => $c) { if (!empty($_GET[$k])) { ?><div class="alert alert-<?= $c; ?> py-2 ri-small"><?= ri_e($_GET[$k]); ?></div><?php } } ?>

<div class="d-flex flex-wrap gap-2 mb-2">
  <?php foreach (RI_SEV as $k => $v) { ?><a class="ri-stat text-decoration-none text-reset" href="<?= ri_e($q(['sev' => $fs === $k ? '' : $k])); ?>"><b style="color:<?= ['high' => '#B42318', 'medium' => '#9A5B00', 'low' => '#2F4BB5'][$k]; ?>"><?= $cnt['sev'][$k]; ?></b><?= $v[0]; ?> priority</a><?php } ?>
  <div class="ri-stat"><b><?= count($list) - count($open); ?></b>reviewed (hidden)</div>
</div>
<div class="mb-2">
  <a class="ri-chip<?= $fa === '' ? ' on' : ''; ?>" href="<?= ri_e($q(['area' => ''])); ?>">All areas (<?= count($base); ?>)</a>
  <?php foreach (RI_AREAS as $k => $v) { ?><a class="ri-chip<?= $fa === $k ? ' on' : ''; ?>" href="<?= ri_e($q(['area' => $k])); ?>"><?= ri_e($v); ?> (<?= (int) ($cnt['area'][$k] ?? 0); ?>)</a><?php } ?>
  <a class="ri-chip" href="<?= ri_e($q(['all' => $showAll ? '' : 1])); ?>"><?= $showAll ? 'Hide reviewed' : 'Show reviewed too'; ?></a>
</div>

<?php if (!$shown) { ?><div class="ri-card ri-muted">No insight to review<?= $fa || $fs ? ' for this filter' : ''; ?>. The connected records show nothing that needs attention now.</div><?php } ?>
<?php foreach ($shown as $n => $i) { $st = $states[$i['key']] ?? null; $sv = RI_SEV[$i['severity']]; $hidden = !ri_is_open($st); ?>
<div class="ri-card"<?= $hidden ? ' style="opacity:.7"' : ''; ?>>
  <div class="d-flex flex-wrap justify-content-between gap-2">
    <div class="ri-area"><span class="ri-pill" style="background:<?= $sv[1]; ?>"><?= $sv[0]; ?></span> &nbsp;<?= ri_e(RI_AREAS[$i['area']]); ?></div>
    <?php if ($st && $st['status'] !== 'Open') { ?><div class="ri-muted"><?= ri_e($st['status']); ?> by <?= ri_e($names[$st['decided_by']] ?? '—'); ?>, <?= ri_e(date('d M Y', strtotime($st['decided_at']))); ?><?= $st['until_date'] ? ' · check again ' . ri_e(date('d M', strtotime($st['until_date']))) : ''; ?><?= $st['note'] ? ': “' . ri_e($st['note']) . '”' : ''; ?></div><?php } ?>
  </div>
  <div class="ri-title"><?= ri_e($i['title']); ?></div>
  <div class="ri-small mb-1"><?= ri_e($i['finding']); ?></div>
  <a class="ri-muted" data-bs-toggle="collapse" href="#ev<?= $n; ?>">Supporting information ▾</a>
  <div class="collapse" id="ev<?= $n; ?>"><table class="ri-ev mt-1" data-no-pager><?php foreach ($i['evidence'] as $e) { ?><tr><td><?= ri_e($e[0]); ?></td><td><?= ri_e($e[1]); ?></td></tr><?php } ?></table></div>
  <div class="ri-small mt-1"><b>Recommended:</b> <?= ri_e($i['action']); ?></div>
  <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
    <?php foreach ($i['links'] as $l) { ?><a class="btn btn-light border btn-sm py-0" href="<?= ri_e($l[1]); ?>"><?= ri_e($l[0]); ?></a><?php } ?>
    <?php if ($canManage) { ?>
    <form method="post" class="d-flex flex-wrap gap-1 ms-auto align-items-center">
      <input type="hidden" name="csrf" value="<?= ri_e($_SESSION['ri_csrf']); ?>"><input type="hidden" name="key" value="<?= ri_e($i['key']); ?>">
      <input name="note" class="form-control form-control-sm" style="width:210px" maxlength="500" placeholder="Note (required to dismiss)">
      <?php if (!$st || $st['status'] === 'Open') { ?><button class="btn btn-outline-secondary btn-sm py-0" name="do" value="ack">Acknowledge</button><?php } ?>
      <?php if (!$hidden) { ?><button class="btn btn-outline-success btn-sm py-0" name="do" value="done">Actioned</button><button class="btn btn-outline-danger btn-sm py-0" name="do" value="dismiss">Dismiss</button>
      <?php } else { ?><button class="btn btn-outline-primary btn-sm py-0" name="do" value="reopen">Reopen</button><?php } ?>
    </form>
    <?php } ?>
  </div>
</div>
<?php } ?>

<?php if ($log) { ?>
<details class="mt-3"><summary class="ri-muted">Recent decisions</summary>
<table class="table table-sm ri-small mt-1" data-no-pager><thead><tr><th>When</th><th>By</th><th>Decision</th><th>Insight</th><th>Note</th></tr></thead><tbody>
<?php foreach ($log as $l) { ?><tr><td><?= ri_e(date('d M Y H:i', strtotime($l['created_at']))); ?></td><td><?= ri_e($names[$l['user_id']] ?? '—'); ?></td><td><?= ri_e($l['action']); ?></td><td><?= ri_e($l['title']); ?></td><td><?= ri_e($l['note']); ?></td></tr><?php } ?>
</tbody></table></details>
<?php } ?>
<div class="ri-muted mt-2">How the insights are found: services handled outside while employees hold verified skills (90 days); good attendance with mostly late tasks (60 days, same rules as the performance reports); rising sales with low stock or out-of-stock requests (30/60/90 days); skills needed often but held by one employee or none (180 days); department expenses up 15%+ while revenue fell 10%+ (last 3 full months vs the 3 before); and records that disagree between modules.</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>