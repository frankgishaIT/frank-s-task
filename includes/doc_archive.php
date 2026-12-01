<?php
/**
 * NEW FILE: includes/doc_archive.php — CENTRAL DOCUMENT ARCHIVE (spec Part H), shown in the RM Digital Library.
 * Lists every document MY MOTIVE generates, read from where each one is kept (no copies are made, so every entry stays linked
 * to its source record and its own history):
 *   doc_issues     recognition / competency certificates, competency recommendations, admission letters (frozen issued copy)
 *   lc_certificates  RM Learning Centre training certificates
 *   sb_perf_reports  weekly and monthly employee performance reports
 *   sa_agreements / sa_versions / sa_signatures  service agreements, electronically and physically signed versions
 * Each row is shown only to people allowed to see that document; opening it goes through the source page, which checks again.
 */

const DA_TYPES = ['recognition' => 'Recognition certificate', 'competency' => 'Competency certificate (SkillBank)', 'recommendation' => 'Competency recommendation',
    'admission_letter' => 'Admission letter', 'training_certificate' => 'Training certificate', 'perf_weekly' => 'Weekly performance report', 'perf_monthly' => 'Monthly performance report',
    'agreement' => 'Service agreement', 'agreement_e' => 'Electronically signed agreement', 'agreement_p' => 'Physically signed agreement'];
const DA_GROUPS = ['Employees' => ['recognition', 'competency', 'recommendation', 'perf_weekly', 'perf_monthly'], 'Learning Centre' => ['admission_letter', 'training_certificate'],
    'Customers' => ['agreement', 'agreement_e', 'agreement_p']];

function da_rows(mysqli $conn, string $sql): array { try { $r = mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { error_log('doc_archive: ' . $e->getMessage()); return []; } }
function da_table_exists(mysqli $conn, string $t): bool { try { return (bool) mysqli_query($conn, "SELECT 1 FROM $t LIMIT 1"); } catch (Throwable $e) { return false; } }

/** What this user may see in the archive. */
function da_rights(mysqli $conn, int $me): array
{
    return ['me' => $me, 'hr' => access_can('skillbank.certificates', $conn), 'reports' => access_can('skillbank.reports', $conn), 'admissions' => access_can('learning.admissions', $conn),
            'lc' => access_can('learning.view', $conn), 'agr_all' => access_can('agreements.all', $conn), 'agr' => access_can('agreements.view', $conn)];
}

/**
 * All documents this user may see, newest first. Each: type, number, title, person, kind (employee|customer|student), service,
 * branch_id, date, period, status, integrity, open (staff page), pdf (or null).
 */
function da_collect(mysqli $conn, array $R): array
{
    $out = []; $me = (int) $R['me'];
    $branchOfUser = []; foreach (da_rows($conn, 'SELECT id, names, branch_id FROM users') as $u) { $branchOfUser[(int) $u['id']] = [$u['names'], $u['branch_id'] !== null ? (int) $u['branch_id'] : null]; }
    if (da_table_exists($conn, 'doc_issues')) {
        foreach (da_rows($conn, "SELECT d.id, d.doc_type, d.number, d.title, d.subject_type, d.subject_id, d.period_label, d.status, d.issued_at, d.created_at, d.branch_id, d.template_version, a.full_name, a.customer_id app_customer, a.branch_id app_branch
            FROM doc_issues d LEFT JOIN lc_applications a ON d.subject_type = 'lc_application' AND a.id = d.subject_id") as $d) {
            $t = $d['doc_type'];
            if ($t === 'admission_letter') {
                if (!$R['admissions']) { continue; }
                $out[] = ['type' => $t, 'number' => (string) $d['number'], 'title' => $d['title'], 'person' => (string) $d['full_name'], 'kind' => 'student', 'service' => '', 'branch_id' => $d['app_branch'] !== null ? (int) $d['app_branch'] : null,
                    'date' => $d['issued_at'] ?: $d['created_at'], 'period' => (string) $d['period_label'], 'status' => $d['status'], 'integrity' => $d['status'] === 'Issued' || $d['status'] === 'Superseded' ? 'Frozen issued copy · template v' . (int) $d['template_version'] : 'Not issued',
                    'open' => '../learning/document.php?type=admission&application=' . (int) $d['subject_id'], 'pdf' => null, 'customer_id' => $d['app_customer'] ? (int) $d['app_customer'] : null];
                continue;
            }
            if ($d['subject_type'] !== 'employee' || !isset(DA_TYPES[$t])) { continue; }
            $own = (int) $d['subject_id'] === $me;
            if (!$R['hr'] && !($own && in_array($d['status'], ['Issued', 'Revoked'], true))) { continue; }
            $u = $branchOfUser[(int) $d['subject_id']] ?? ['', null];
            $out[] = ['type' => $t, 'number' => (string) $d['number'], 'title' => $d['title'], 'person' => $u[0], 'kind' => 'employee', 'service' => '', 'branch_id' => $d['branch_id'] !== null ? (int) $d['branch_id'] : $u[1],
                'date' => $d['issued_at'] ?: $d['created_at'], 'period' => (string) $d['period_label'], 'status' => $d['status'],
                'integrity' => in_array($d['status'], ['Issued', 'Revoked', 'Superseded'], true) ? 'Frozen issued copy · template v' . (int) $d['template_version'] : 'Not issued yet',
                'open' => '../skillbank/certificate.php?id=' . (int) $d['id'], 'pdf' => $d['status'] === 'Issued' ? '../skillbank/certificate.php?id=' . (int) $d['id'] . '&pdf=1' : null, 'customer_id' => null];
        }
    }
    if ($R['lc'] && da_table_exists($conn, 'lc_certificates')) {
        foreach (da_rows($conn, 'SELECT z.*, k.branch_id FROM lc_certificates z LEFT JOIN lc_classes k ON k.id = z.class_id') as $c) {
            $out[] = ['type' => 'training_certificate', 'number' => $c['number'], 'title' => $c['course_title'], 'person' => $c['student_name'], 'kind' => 'student', 'service' => $c['course_title'],
                'branch_id' => $c['branch_id'] !== null ? (int) $c['branch_id'] : null, 'date' => $c['issued_at'], 'period' => $c['completed_on'] ? 'completed ' . date('M Y', strtotime($c['completed_on'])) : '',
                'status' => $c['status'], 'integrity' => 'Verifiable online (learn/verify.php)' . ($c['template_version'] ? ' · template v' . (int) $c['template_version'] : '') . ($c['replaces_id'] ? ' · replaces an earlier certificate' : ''),
                'open' => '../learning/document.php?type=certificate&id=' . (int) $c['id'], 'pdf' => '../learning/document.php?type=certificate&id=' . (int) $c['id'] . '&dl=1', 'customer_id' => (int) $c['customer_id']];
        }
    }
    if (da_table_exists($conn, 'sb_perf_reports')) {
        $w = $R['reports'] ? '' : " WHERE user_id = $me";
        foreach (da_rows($conn, "SELECT id, user_id, period_type, period_start, period_end, score, status_label, generated_at, version FROM sb_perf_reports$w") as $r) {
            $u = $branchOfUser[(int) $r['user_id']] ?? ['', null];
            $lab = $r['period_type'] === 'weekly' ? date('d M', strtotime($r['period_start'])) . ' – ' . date('d M Y', strtotime($r['period_end'])) : date('F Y', strtotime($r['period_start']));
            $out[] = ['type' => $r['period_type'] === 'weekly' ? 'perf_weekly' : 'perf_monthly', 'number' => 'PR-' . str_pad((string) $r['id'], 6, '0', STR_PAD_LEFT), 'title' => ucfirst($r['period_type']) . ' performance report', 'person' => $u[0], 'kind' => 'employee',
                'service' => '', 'branch_id' => $u[1], 'date' => $r['generated_at'], 'period' => $lab, 'status' => $r['status_label'] ?: ($r['score'] === null ? 'Not enough data' : ''),
                'integrity' => 'Generated from the records · report v' . (int) $r['version'], 'open' => '../skillbank/report.php?id=' . (int) $r['id'], 'pdf' => '../skillbank/report.php?id=' . (int) $r['id'] . '&pdf=1', 'customer_id' => null];
        }
    }
    if ($R['agr'] && da_table_exists($conn, 'sa_agreements')) {
        $w = $R['agr_all'] ? '' : " WHERE a.created_by = $me OR a.sale_id IN (SELECT id FROM sales WHERE recorded_by = $me)";
        $ags = da_rows($conn, "SELECT a.*, c.name customer, p.product_name FROM sa_agreements a LEFT JOIN customers c ON c.id = a.customer_id LEFT JOIN products p ON p.id = a.product_id$w");
        $vers = []; foreach (da_rows($conn, "SELECT agreement_id, version, sha256, state, created_at FROM sa_versions") as $v) { $vers[(int) $v['agreement_id']][(int) $v['version']] = $v; }
        $sig = []; foreach (da_rows($conn, "SELECT agreement_id, version, method, signatory_name, signed_on FROM sa_signatures WHERE decision = 'Signed'") as $s) { $sig[(int) $s['agreement_id']][(int) $s['version']] = $s; }
        foreach ($ags as $a) {
            $id = (int) $a['id']; $cur = $vers[$id][(int) $a['version']] ?? null;
            $out[] = ['type' => 'agreement', 'number' => $a['number'], 'title' => $a['title'], 'person' => (string) $a['customer'], 'kind' => 'customer', 'service' => (string) $a['product_name'],
                'branch_id' => $a['branch_id'] !== null ? (int) $a['branch_id'] : null, 'date' => $a['updated_at'] ?: $a['created_at'], 'period' => $a['sale_id'] ? 'sale RM' . str_pad((string) $a['sale_id'], 6, '0', STR_PAD_LEFT) : '',
                'status' => $a['status'], 'integrity' => $cur ? 'v' . (int) $a['version'] . ' · SHA-256 ' . substr($cur['sha256'], 0, 12) . '… · ' . count($vers[$id]) . ' version(s) kept' : 'Not generated',
                'open' => '../agreements/view.php?id=' . $id, 'pdf' => $cur ? '../agreements/file.php?id=' . $id . '&v=' . (int) $a['version'] : null, 'customer_id' => (int) $a['customer_id']];
            foreach ($sig[$id] ?? [] as $vn => $s) {
                $v = $vers[$id][$vn] ?? null; if (!$v) { continue; }
                $out[] = ['type' => $s['method'] === 'electronic' ? 'agreement_e' : 'agreement_p', 'number' => $a['number'] . ' v' . $vn, 'title' => $a['title'], 'person' => (string) $a['customer'] . ' (signed by ' . $s['signatory_name'] . ')',
                    'kind' => 'customer', 'service' => (string) $a['product_name'], 'branch_id' => $a['branch_id'] !== null ? (int) $a['branch_id'] : null, 'date' => $s['signed_on'], 'period' => '',
                    'status' => $s['method'] === 'electronic' ? 'Signed Electronically' : 'Signed Physically', 'integrity' => 'SHA-256 ' . substr($v['sha256'], 0, 12) . '… · signature record attached · never changed',
                    'open' => '../agreements/view.php?id=' . $id, 'pdf' => '../agreements/file.php?id=' . $id . '&v=' . $vn, 'customer_id' => (int) $a['customer_id']];
            }
        }
    }
    usort($out, function ($x, $y) { return strcmp((string) $y['date'], (string) $x['date']); });
    return $out;
}

/** Filter rows: type, q (number / title / person / service), kind, status, branch, date from / to. */
function da_filter(array $rows, array $f): array
{
    return array_values(array_filter($rows, function ($r) use ($f) {
        if (!empty($f['type']) && $r['type'] !== $f['type'] && !(isset(DA_GROUPS[$f['type']]) && in_array($r['type'], DA_GROUPS[$f['type']], true))) { return false; }
        if (!empty($f['kind']) && $r['kind'] !== $f['kind']) { return false; }
        if (!empty($f['status']) && stripos((string) $r['status'], $f['status']) === false) { return false; }
        if (!empty($f['branch']) && (int) $r['branch_id'] !== (int) $f['branch']) { return false; }
        $d = substr((string) $r['date'], 0, 10);
        if (!empty($f['from']) && $d < $f['from']) { return false; }
        if (!empty($f['to']) && $d > $f['to']) { return false; }
        if (!empty($f['q'])) { $hay = mb_strtolower($r['number'] . ' ' . $r['title'] . ' ' . $r['person'] . ' ' . $r['service'] . ' ' . $r['period']); if (mb_strpos($hay, mb_strtolower($f['q'])) === false) { return false; } }
        return true;
    }));
}