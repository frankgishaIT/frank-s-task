<?php
/**
 * NEW FILE: modules/agreements/action.php — every change to a service agreement (POST only, CSRF-checked, logged in sa_log).
 */
require __DIR__ . '/common.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { sa_go('index.php', 'error', 'Nothing to do.'); }
if (!sa_csrf_ok()) { sa_go('index.php', 'error', 'The page had expired. Please try again.'); }
$do = (string) ($_POST['do'] ?? '');
$id = (int) ($_POST['id'] ?? 0);
$back = 'view.php?id=' . $id;
$res = function (array $r) use ($back) { sa_go($back, $r[0] ? 'success' : 'error', $r[1]); };

if ($do === 'create') {
    sa_require($conn, 'create');
    try {
        $saleId = (int) ($_POST['sale'] ?? 0); $itemId = null;
        if ($saleId) {
            $it = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT si.id, si.product_id, s.customer_id FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.id = ' . (int) ($_POST['item'] ?? 0) . " AND si.sale_id = $saleId AND s.status <> 'Cancelled'"));
            if (!$it || !(int) $it['customer_id']) { throw new RuntimeException('Choose a service of a sale to a registered customer.'); }
            [$cid, $pid, $itemId] = [(int) $it['customer_id'], (int) $it['product_id'], (int) $it['id']];
        } else {
            $cid = (int) ($_POST['customer'] ?? 0); $pid = (int) ($_POST['product'] ?? 0);
            if (preg_match('/^(?:RM)?0*(\d{1,9})$/i', trim((string) ($_POST['sale_no'] ?? '')), $m)) {
                $s = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, customer_id FROM sales WHERE id = ' . (int) $m[1] . " AND status <> 'Cancelled'"));
                if (!$s || (int) $s['customer_id'] !== $cid) { throw new RuntimeException('That sale was not found for this customer.'); }
                $saleId = (int) $s['id'];
                $itemId = (int) (mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM sale_items WHERE sale_id = $saleId AND product_id = $pid LIMIT 1"))[0] ?? 0) ?: null;
            }
        }
        $new = sa_create($conn, $cid, $pid, $saleId ?: null, $itemId, $SA_ME);
        sa_go('view.php?id=' . $new, 'success', 'Draft created. Complete the project details, then generate the agreement.');
    } catch (RuntimeException $e) { sa_go('new.php' . (!empty($_POST['sale']) ? '?sale=' . (int) $_POST['sale'] : ''), 'error', $e->getMessage()); }
}

if ($do === 'services') {
    sa_require($conn, 'settings');
    $now = date('Y-m-d H:i:s');
    foreach ((array) ($_POST['svc'] ?? []) as $pid => $row) {
        $pid = (int) $pid; if ($pid <= 0) { continue; }
        $req = !empty($row['required']) ? 1 : 0; $tpl = (int) ($row['template'] ?? 0) ?: null;
        $def = []; foreach (array_keys(SA_DETAILS) as $k) { if (!in_array($k, ['start_date', 'end_date'], true) && isset($row[$k]) && trim((string) $row[$k]) !== '') { $def[$k] = mb_substr(trim((string) $row[$k]), 0, 3000); } }
        $js = json_encode($def, JSON_UNESCAPED_UNICODE);
        $old = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sa_services WHERE product_id = $pid"));
        if (!$old && !$req) { continue; }
        $s = mysqli_prepare($conn, 'REPLACE INTO sa_services (product_id, template_id, required, defaults, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'iiisis', $pid, $tpl, $req, $js, $SA_ME, $now); mysqli_stmt_execute($s);
        if (!$old || (int) $old['required'] !== $req || (int) $old['template_id'] !== (int) $tpl || $old['defaults'] !== $js) { sa_log($conn, null, $SA_ME, null, 'service settings', 'Product #' . $pid . ': ' . ($req ? 'needs an agreement' : 'no agreement') . ($tpl ? ' · template #' . $tpl : '')); }
    }
    sa_set_setting($conn, 'expiry_days', (string) max(3, min(180, (int) ($_POST['expiry_days'] ?? 30))));
    sa_set_setting($conn, 'auto_send', !empty($_POST['auto_send']) ? '1' : '0');
    sa_set_setting($conn, 'signatory', mb_substr(trim((string) ($_POST['signatory'] ?? '')), 0, 120) ?: 'Managing Director');
    sa_go('services.php', 'success', 'Saved.');
}

$a = sa_get($conn, $id);
if (!$a || !sa_may_see($conn, $a, $SA_ME)) { sa_go('index.php', 'error', 'Agreement not found.'); }
switch ($do) {
    case 'details':
        sa_require($conn, 'create');
        if ($a['status'] === 'Cancelled') { sa_go($back, 'error', 'This agreement was cancelled.'); }
        $d = $a['d'];
        foreach (array_keys(SA_DETAILS) as $k) {
            $x = trim((string) ($_POST['d'][$k] ?? ''));
            if (in_array($k, ['start_date', 'end_date'], true) && $x !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $x)) { $x = ''; }
            $d[$k] = mb_substr($x, 0, 3000);
        }
        if ($d['start_date'] && $d['end_date'] && $d['end_date'] < $d['start_date']) { sa_go($back, 'error', 'The completion date is before the start date.'); }
        $js = json_encode($d, JSON_UNESCAPED_UNICODE);
        $s = mysqli_prepare($conn, 'UPDATE sa_agreements SET details = ?, updated_at = NOW() WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $js, $id); mysqli_stmt_execute($s);
        sa_log($conn, $id, $SA_ME, (int) $a['customer_id'], 'details saved', '');
        sa_go($back, 'success', (int) $a['version'] ? 'Details saved. Generate a new version to apply them to the document.' : 'Details saved.');
    case 'generate':
        sa_require($conn, 'create');
        $res(sa_generate($conn, $id, $SA_ME, mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 1000)));
    case 'send_e':
    case 'send_p':
        sa_require($conn, 'create');
        $res(sa_send($conn, $id, $do === 'send_p' ? 'physical' : 'electronic', $SA_ME));
    case 'physical':
        sa_require($conn, 'sign');
        $res(sa_record_physical($conn, $id, $_POST, $_FILES['scan'] ?? null, $SA_ME));
    case 'cancel':
        sa_require($conn, 'sign');
        $res(sa_cancel($conn, $id, (string) ($_POST['reason'] ?? ''), $SA_ME));
}
sa_go($back, 'error', 'Unknown action.');