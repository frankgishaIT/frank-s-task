<?php
/**
 * NEW FILE: includes/doc_health.php — TEMPLATE REGISTER AND HEALTH CHECK (Task 4, spec 19).
 *
 * For every document MY MOTIVE generates from Document Templates: the module and moment it is generated, the template
 * used by default, every assignment (per service, per award category, SkillBank defaults, per course, per branch) and
 * whether each assigned template is still active, and an automatic check of the template actually in force:
 *   - placeholders that MY MOTIVE does not fill (they would print as "{xyz}"),
 *   - the name of the person / party and the document number present,
 *   - signature areas (name, title; image or signed by hand),
 *   - legal documents: activated with a recorded legal review,
 *   - changes saved but not activated, other active templates that are not used (outdated: deactivate),
 *   - documents waiting for approval prepared with an older version (they are issued with the current one).
 * Documents with a fixed official layout (receipts, invoices, payslips…) are listed separately with their generator.
 */
require_once __DIR__ . '/doc_engine.php';

/** Where and when each template-based document is generated. */
function dh_usage(): array
{
    return [
        'recognition' => ['RM SkillBank → Certificates', 'When an award is given (automatic monthly / yearly awards or manually)', '../skillbank/certificates.php'],
        'competency' => ['RM SkillBank → Certificates', 'Monthly, for employees with verified skills, or on request', '../skillbank/certificates.php'],
        'recommendation' => ['RM SkillBank → Certificates', 'On request, approved by a manager', '../skillbank/certificates.php'],
        'skill_verification' => ['RM SkillBank → Skills', 'When a skill is verified', '../skillbank/index.php'],
        'assessment_form' => ['RM SkillBank → Skills', 'When a skill assessment is recorded', '../skillbank/index.php'],
        'admission_letter' => ['RM Learning Centre → Applications', 'When an application is Accepted (also in the Customer Portal)', '../learning/index.php'],
        'service_agreement' => ['Agreements (RM Offerings)', 'When a service sold needs an agreement; signed by the customer in the portal', '../agreements/index.php'],
        'employee_id_card' => ['Workforce → Staff ID cards', 'When an ID card is issued or renewed', '../staffdocs/authorizations.php'],
        'field_authorization' => ['Workforce → Field authorizations', 'When a field assignment authorization is approved', '../staffdocs/authorizations.php'],
        'tasker_agreement' => ['Delegations → RM Taskers', 'When an RM Tasker signs the partnership agreement (portal, SMS code)', '../delegations/agreements.php'],
        'completion_declaration' => ['Delegations → Tasks', 'When an RM Tasker declares a delegated task completed', '../delegations/agreements.php'],
    ];
}

/** Official documents with a fixed layout in code (same RISE MOTIVE header), not in Document Templates. */
function dh_fixed(): array
{
    return [
        ['Sales receipt / invoice', 'Sales → every sale; Customer Portal copy with COPY watermark', 'modules/sales/invoice.php'],
        ['Proforma (quotation)', 'Sales → Proformas; Customer Portal', 'modules/sales/proforma.php'],
        ['Payslip', 'Payroll → each payroll line (DRAFT watermark until paid)', 'includes/payslip_pdf.php'],
        ['Purchase order', 'Purchases → purchase orders', 'modules/purchase_orders/invoice.php'],
        ['Loan receipt and repayment schedule', 'RM Loans', 'modules/loans/receipt.php · schedule_pdf.php'],
        ['Reports (PDF)', 'Every report module (company header, filters, figures)', 'includes/report_pdf.php'],
        ['Transcripts and certificates', 'RM Learning Centre (own templates: Learning Centre → Documents)', 'includes/lc_docs.php'],
    ];
}

/** Every {placeholder} used in the template's texts. */
function dh_placeholders(array $s): array
{
    $txt = [];
    foreach (['title', 'subtitle', 'body', 'body_html', 'header_html', 'pfooter_html', 'footer'] as $k) { $txt[] = (string) ($s[$k] ?? ''); }
    foreach ((array) ($s['signatures'] ?? []) as $g) { $txt[] = (string) ($g['name'] ?? ''); $txt[] = (string) ($g['title'] ?? ''); }
    foreach ((array) ($s['boxes'] ?? []) as $b) { $txt[] = (string) ($b['text'] ?? ''); }
    preg_match_all('/\{([a-z_]+)\}/', implode("\n", $txt), $m);
    return array_values(array_unique($m[1]));
}

/** The placeholders MY MOTIVE fills for a type: its fields, its blocks, and those used by its standard template. */
function dh_known(string $type): array
{
    $t = de_types()[$type];
    return array_values(array_unique(array_merge(array_keys($t['fields']), array_keys($t['blocks'] ?? []), dh_placeholders(de_default_settings($type)),
        ['document_number', 'issue_date', 'organization', 'signatory', 'custom_text'])));
}

/** Was this (legal) template activated with a recorded legal review? */
function dh_legal_review(mysqli $conn, int $templateId, int $version): ?string
{
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT details FROM doc_log WHERE template_id = $templateId AND action = 'template activated' AND details LIKE 'v$version%' ORDER BY id DESC LIMIT 1"));
    if (!$r || strpos((string) $r[0], 'legal review:') === false) { return null; }
    return trim(substr((string) $r[0], strpos((string) $r[0], 'legal review:') + 13));
}

/** Checks of one ACTIVE template (its activated version). [[level ok|info|warn|error, message], …] */
function dh_check_template(mysqli $conn, array $t): array
{
    $type = $t['doc_type']; $s = $t['s']; $info = de_types()[$type]; $out = [];
    $used = dh_placeholders($s);
    $unknown = array_values(array_diff($used, dh_known($type)));
    if ($unknown) { $out[] = ['error', 'Not filled automatically, would print as written: {' . implode('}, {', $unknown) . '}. Correct the placeholder or remove it.']; }
    $subject = array_key_first($info['fields']);
    if ($subject && !in_array($subject, $used, true)) { $out[] = ['warn', 'The document does not show {' . $subject . '} (' . $info['fields'][$subject][0] . ').']; }
    if ($type !== 'employee_id_card' && isset($info['fields']['document_number']) && !array_intersect(['document_number', 'reference', 'card_number'], $used)) { $out[] = ['warn', 'The document number {document_number} is not shown (needed to verify the document).']; }
    if ($type !== 'employee_id_card') {
        $sig = array_values(array_filter((array) ($s['signatures'] ?? []), function ($g) { return trim((string) ($g['name'] ?? '')) !== '' || trim((string) ($g['title'] ?? '')) !== ''; }));
        if (!$sig) { $out[] = [$info['legal'] ? 'error' : 'warn', 'No signature area (name and title of the authorised signatory).']; }
        foreach ($sig as $i => $g) {
            if (trim((string) ($g['title'] ?? '')) === '') { $out[] = ['warn', 'Signature ' . ($i + 1) . ' has no title / capacity (e.g. "Managing Director").']; }
        }
        if ($sig && !array_filter($sig, function ($g) { return !empty($g['image_ref']); })) { $out[] = ['info', 'No signature image: the document is signed by hand or digitally (portal / SMS code).']; }
    }
    if ($info['legal']) {
        $rev = dh_legal_review($conn, (int) $t['id'], (int) $t['version']);
        if ($rev === null) { $out[] = ['error', 'Legal document: version v' . (int) $t['version'] . ' was activated without a recorded legal review. Have it reviewed and activate it again (Document Templates → Activate, with the reviewer).']; }
        else { $out[] = ['ok', 'Legal review recorded: ' . $rev . '.']; }
    }
    if ($t['changed']) { $out[] = ['info', 'Changes saved in the working copy are not active yet: documents still use v' . (int) $t['version'] . '.']; }
    if (!$out || !array_filter($out, function ($x) { return in_array($x[0], ['error', 'warn'], true); })) { array_unshift($out, ['ok', 'Placeholders, document number and signatures checked.']); }
    return $out;
}

/** Every assignment of a type: [source label, context label, template id, edit link]. */
function dh_assignments(mysqli $conn, string $type): array
{
    $out = [];
    $q = function (string $sql) use ($conn) { try { $r = @mysqli_query($conn, $sql); return $r ? mysqli_fetch_all($r, MYSQLI_ASSOC) : []; } catch (Throwable $e) { return []; } };
    if ($type === 'service_agreement') {
        foreach ($q('SELECT s.product_id, s.template_id, p.product_name FROM sa_services s LEFT JOIN products p ON p.id = s.product_id WHERE s.template_id IS NOT NULL') as $r) {
            $out[] = ['Service', $r['product_name'] ?: ('Service #' . $r['product_id']), (int) $r['template_id'], '../agreements/services.php', null];
        }
    }
    if ($type === 'recognition') {
        foreach ($q('SELECT id, name, template_id FROM sb_award_categories WHERE template_id IS NOT NULL') as $r) { $out[] = ['Award category', $r['name'], (int) $r['template_id'], '../skillbank/cert_categories.php', null]; }
    }
    if (in_array($type, ['competency', 'recommendation', 'skill_verification', 'assessment_form'], true)) {
        foreach ($q("SELECT v FROM sb_settings WHERE k = 'tpl_$type' AND v <> '' AND v <> '0'") as $r) { $out[] = ['RM SkillBank default', 'All employees', (int) $r['v'], '../skillbank/cert_categories.php', null]; }
    }
    foreach ($q("SELECT a.ctx, a.ctx_id, a.template_id, c.title course, b.name branch FROM doc_template_assign a LEFT JOIN lc_courses c ON a.ctx = 'course' AND c.id = a.ctx_id
        LEFT JOIN branches b ON a.ctx = 'branch' AND b.id = a.ctx_id WHERE a.doc_type = '" . mysqli_real_escape_string($conn, $type) . "' ORDER BY a.ctx, a.ctx_id") as $r) {
        $out[] = [DE_CTX[$r['ctx']] ?? $r['ctx'], ($r['ctx'] === 'course' ? $r['course'] : $r['branch']) ?: ('#' . $r['ctx_id']), (int) $r['template_id'], null, [$r['ctx'], (int) $r['ctx_id']]];
    }
    return $out;
}

/** The whole register: one entry per document type. */
function dh_register(mysqli $conn): array
{
    de_ensure($conn);
    $tpls = []; foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT id FROM doc_templates ORDER BY doc_type, is_default DESC, id'), MYSQLI_ASSOC) as $r) { $t = de_template($conn, (int) $r['id']); if ($t) { $tpls[$t['doc_type']][] = $t; } }
    $since = date('Y-m-d', strtotime('-90 days'));
    $issued = []; foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT doc_type, COUNT(*) n, MAX(issued_at) last FROM doc_issues WHERE status = 'Issued' AND issued_at >= '$since' GROUP BY doc_type"), MYSQLI_ASSOC) as $r) { $issued[$r['doc_type']] = $r; }
    $out = [];
    foreach (de_types() as $type => $info) {
        $list = $tpls[$type] ?? [];
        $def = de_pick($conn, $type);
        $active = array_values(array_filter($list, function ($t) { return $t['status'] === 'Active'; }));
        $assign = dh_assignments($conn, $type);
        $type_issues = [];
        if (!$def) { $type_issues[] = ['error', 'No active template: this document cannot be generated. Activate a template.']; }
        $byId = []; foreach ($list as $t) { $byId[(int) $t['id']] = $t; }
        foreach ($assign as $i => $a) {
            $at = $byId[$a[2]] ?? null;
            $ok = $at && $at['status'] === 'Active';
            $assign[$i][] = $ok;
            if (!$ok) { $type_issues[] = ['error', $a[0] . ' "' . $a[1] . '" is assigned to ' . ($at ? '"' . $at['name'] . '", which is not active' : 'a template that no longer exists') . ': the ' . ($def ? 'default "' . $def['name'] . '"' : 'document') . ' is used instead. Assign an active template.']; }
        }
        $assignedIds = array_column($assign, 2);
        foreach ($active as $t) {
            if ($def && (int) $t['id'] !== (int) $def['id'] && !in_array((int) $t['id'], $assignedIds, true)) {
                $type_issues[] = ['warn', '"' . $t['name'] . '" is active but not used (not the default and not assigned). If it is outdated, deactivate it.', (int) $t['id']];
            }
        }
        $pendOld = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM doc_issues d JOIN doc_templates t ON t.id = d.template_id WHERE d.doc_type = '$type' AND d.status = 'Pending approval'
            AND (d.template_version < t.version OR t.status <> 'Active')"))[0];
        if ($pendOld) { $type_issues[] = ['info', $pendOld . ' document(s) waiting for approval were prepared with an older template: they will be issued with the current approved version.']; }
        if ($type === 'employee_id_card' && function_exists('sd_card_design')) {
            $type_issues[] = sd_card_design($conn) === 'rm_blue' ? ['info', 'ID cards currently use the approved RISE MOTIVE blue card design (Staff ID cards → Card design); this template is used only when "Document template" is chosen there.']
                : ['ok', 'ID cards use this template (Staff ID cards → Card design: Document template).'];
        }
        $checks = []; foreach ($active as $t) { $checks[(int) $t['id']] = dh_check_template($conn, $t); }
        $lvl = 'ok';
        foreach (array_merge($type_issues, ...array_values($checks ?: [[]])) as $x) { if ($x[0] === 'error') { $lvl = 'error'; break; } if ($x[0] === 'warn') { $lvl = 'warn'; } }
        $out[$type] = ['type' => $type, 'info' => $info, 'usage' => dh_usage()[$type] ?? ['—', '—', null], 'default' => $def, 'templates' => $list, 'active' => $active,
            'assign' => $assign, 'issues' => $type_issues, 'checks' => $checks, 'issued' => $issued[$type] ?? null, 'level' => $lvl];
    }
    return $out;
}

/** NEW (Task 4): assign / remove a template for a context (course or branch). */
function dh_assign(mysqli $conn, string $type, string $ctx, int $ctxId, ?int $templateId, int $actor): void
{
    if (!isset(de_types()[$type]) || !in_array($ctx, de_ctx_types($type), true) || $ctxId <= 0) { throw new RuntimeException('Choose what the template is for.'); }
    $te = mysqli_real_escape_string($conn, $type);
    if ($templateId === null) {
        mysqli_query($conn, "DELETE FROM doc_template_assign WHERE doc_type = '$te' AND ctx = '$ctx' AND ctx_id = $ctxId");
        de_log($conn, null, null, $actor, 'assignment removed', $type . ' · ' . $ctx . ' #' . $ctxId);
        return;
    }
    $t = de_template($conn, $templateId);
    if (!$t || $t['doc_type'] !== $type) { throw new RuntimeException('Choose a template of this document type.'); }
    if ($t['status'] !== 'Active') { throw new RuntimeException('Only an active (approved) template can be assigned. Activate it first.'); }
    mysqli_query($conn, "DELETE FROM doc_template_assign WHERE doc_type = '$te' AND ctx = '$ctx' AND ctx_id = $ctxId");
    $now = date('Y-m-d H:i:s');
    $s = mysqli_prepare($conn, 'INSERT INTO doc_template_assign (doc_type, ctx, ctx_id, template_id, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'ssiiis', $type, $ctx, $ctxId, $templateId, $actor, $now); mysqli_stmt_execute($s);
    de_log($conn, null, $templateId, $actor, 'template assigned', $type . ' · ' . $ctx . ' #' . $ctxId);
}