<?php
/**
 * NEW FILE: includes/doc_engine.php — the REUSABLE DOCUMENT TEMPLATE ENGINE of MY MOTIVE.
 *
 * One engine for every generated document (recognition and competency certificates, employment recommendations now;
 * admission letters and service agreements next): document TYPES declare their fields ({placeholders} with descriptions and
 * sample values); TEMPLATES (Document Templates module) set the layout — page size and orientation, border, accent colour,
 * font, logo, title, body with {placeholders}, custom text, up to two signature areas, numbering prefix — and are previewed
 * with sample data before they are activated. Activating saves an immutable version.
 *
 * ISSUED documents keep their number, issue date, template version, the values used and the rendered page itself (snapshot),
 * so a later template change never alters an issued document. PDF is produced with mPDF from that snapshot.
 * Images (logo, signatures) are stored in the database (evidence store) — no writable folder needed.
 */
require_once __DIR__ . '/evidence_store.php';
require_once __DIR__ . '/rich_text.php'; // NEW: rich editor (formatted body, header, footer, positioned elements)

const DE_SCHEMA = '7'; // 7: template assignments by context (doc_template_assign, Task 4 spec 19); 2: admission letter type; 3: service agreement type (Phase 5); 4: RM Tasker partnership agreement and task completion declaration (Task 3); 5: employee ID card and field authorization letter (Task 5); 6: SkillBank skill verification statement and assessment record (Task 9)
const DE_PAGES = ['A4' => 'A4', 'A5' => 'A5', 'Letter' => 'Letter', 'CR80' => 'ID card (85.6 × 54 mm)']; // NEW (Task 5): CR80 = standard ID card size
const DE_PAGE_MM = ['CR80' => [85.6, 54.0]];
const DE_BORDERS = ['none' => 'None', 'classic' => 'Classic line', 'double' => 'Double frame', 'gold' => 'Gold frame'];
const DE_FONTS = RT_FONTS; // CHANGED: seven fonts available in the PDF (serif, sans, Times-like, Arial-like, condensed, typewriter)
const DE_COLORS = ['#0B1A8C' => 'RISE MOTIVE dark blue', '#1E2FE0' => 'RISE MOTIVE blue', '#0FA968' => 'Green', '#B8860B' => 'Gold', '#1E2333' => 'Ink'];
const DE_STATUSES = ['Pending approval' => '#FFF4D6;color:#6B4E00', 'Issued' => '#E7F7EF;color:#0A6B43', 'Rejected' => '#FDECEC;color:#9B1C1C', 'Revoked' => '#E9EAEE;color:#5B6275', 'Superseded' => '#E9EAEE;color:#5B6275', 'Draft' => '#F1F2F6;color:#5B6275'];

function de_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

/** Document types: label, number prefix, whether templates need approval to activate (legal documents), fields and blocks. */
function de_types(): array
{
    $org = ['organization' => ['Issuing organisation', 'RISE MOTIVE Ltd'], 'issue_date' => ['Issue date', date('d F Y')], 'document_number' => ['Document number', 'RM-XXX-' . date('Y') . '-0001'],
            'signatory' => ['Authorised signatory (first signature name)', 'Joe H. Patrick'], 'custom_text' => ['Text added when issuing', 'In recognition of an outstanding contribution.']];
    $emp = ['employee_name' => ['Employee name', 'Aline Uwase'], 'department' => ['Department', 'Operations'], 'position' => ['Position / role', 'Customer Service Officer']];
    return [
        'recognition' => ['label' => 'Employee recognition certificate', 'prefix' => 'RM-REC', 'legal' => false,
            'fields' => $emp + ['award' => ['Award / category', 'Best Employee of the Month'], 'period' => ['Month or year', date('F Y')], 'achievement' => ['Achievement information', 'Highest KPI achievement (112%) and every task on time.']] + $org,
            'blocks' => []],
        'competency' => ['label' => 'Monthly competency certificate (RM SkillBank)', 'prefix' => 'RM-CMP', 'legal' => false,
            'fields' => $emp + ['period' => ['Reporting period', date('F Y')], 'proven_skills' => ['Skills demonstrated through actual work', 'Tax declarations'], 'work_summary' => ['Work completed in the period', '18 tasks approved; skills used 9 times'],
                'achievements' => ['Achievements in the period', 'Best Employee of the Month']] + $org,
            'blocks' => ['skills_table' => 'Table of VERIFIED skills with proficiency and status']],
        'admission_letter' => ['label' => 'RM Learning Centre admission letter', 'prefix' => 'LC-ADM', 'legal' => false,
            'fields' => ['student_name' => ['Applicant / student name', 'Aline Uwase'], 'student_id' => ['Student ID (= Customer ID)', 'RMC000121'], 'application_ref' => ['Application reference', 'RMLC2026-0042'],
                'centre_name' => ['Learning Centre name', 'RM Learning Centre'], 'course_name' => ['Course title', 'Web Development Fundamentals'], 'course_code' => ['Course code', 'WDF-001'],
                'intake' => ['Intake', 'January 2027'], 'branch' => ['Branch / training centre', 'RISE MOTIVE – Main Branch'], 'admission_date' => ['Admission date', date('d F Y')],
                'duration' => ['Training duration', '8 weeks'], 'start_date' => ['Starting date', 'Monday 11 January 2027'], 'end_date' => ['End date', '05 March 2027'], 'training_mode' => ['Training mode', 'In-person'],
                'schedule' => ['Training schedule', 'Monday – Friday, 08:30 – 12:30'], 'fees_summary' => ['Applicable fees (summary)', 'Tuition RWF 250,000 · registration RWF 10,000'],
                'payment_terms' => ['Payment terms', 'Two instalments: 60% before the start, 40% at mid-course.'], 'instructions' => ['Instructions given with the offer', 'Bring a copy of your ID on the first day.'],
                'admission_text' => ['Admission text (Learning Centre settings)', 'We are pleased to offer you a place.'], 'accept_link' => ['Where to accept the offer', 'learn.risemotive.rw/track.php'],
                'accreditation' => ['Accreditation statement (only when verified)', '']] + $org,
            'blocks' => ['fees_table' => 'Fees: the applicant\'s invoices with payment plan, or the course fees']],
        'recommendation' => ['label' => 'Employment-period competency recommendation', 'prefix' => 'RM-REF', 'legal' => false,
            'fields' => $emp + ['employment_period' => ['Employment period', 'March 2024 – ' . date('F Y')], 'proven_skills' => ['Workplace-proven competencies', 'Tax declarations, Customer care'],
                'work_summary' => ['Relevant work completed', '214 tasks approved, 37 high-priority'], 'achievements' => ['Notable achievements', 'Best Employee of the Month (3 times)'],
                'statement' => ['Recommendation statement (written by RISE MOTIVE when issuing)', 'We recommend her without reservation.']] + $org,
            'blocks' => ['skills_table' => 'Table of VERIFIED skills with proficiency and status']],
        // NEW (Phase 5): service agreements. A LEGAL type: a template is only used after an approver records the legal review and activates it.
        'service_agreement' => ['label' => 'Service agreement (RM Offerings)', 'prefix' => 'SA', 'legal' => true,
            'fields' => ['customer_name' => ['Customer (contracting party)', 'Aline Uwase'], 'customer_code' => ['Customer ID', 'RMC000121'], 'customer_phone' => ['Customer phone', '0788 000 121'],
                'customer_email' => ['Customer e-mail', 'aline@example.rw'], 'customer_address' => ['Customer address', 'Kigali, Gasabo, Kimironko'], 'customer_id_number' => ['Customer national ID / registration no.', '1199080012345678'],
                'service_name' => ['Service', 'Website development'], 'service_description' => ['Service description (RM Offerings)', 'Design and development of a company website.'],
                'scope' => ['Scope of the service', 'A five-page responsive website with a contact form.'], 'deliverables' => ['Deliverables', 'Website source code; deployed website; administrator guide'],
                'milestones' => ['Project milestones', '1. Design approved · 2. Development complete · 3. Launch'], 'start_date' => ['Start date', date('d F Y')], 'end_date' => ['Expected completion date', date('d F Y', strtotime('+6 weeks'))],
                'total_fee' => ['Total fee', 'RWF 1,200,000'], 'payment_terms' => ['Payment conditions', '50% on signature, 50% on launch.'], 'support_terms' => ['Maintenance and support', '3 months of corrective support after launch.'],
                'hosting_terms' => ['Hosting and third-party dependencies', 'Hosting and domain are paid by the customer to the provider chosen.'], 'special_terms' => ['Other service-specific provisions', ''],
                'sale_ref' => ['Sales record / invoice', 'RM000123'], 'version' => ['Agreement version', '1'], 'governing_law' => ['Applicable law', 'the laws of the Republic of Rwanda']] + $org,
            'blocks' => ['fees_table' => 'Fees: the lines of the sale / invoice', 'schedule_table' => 'Payment schedule (installments), when there is one']],
        // NEW (Task 9): more SkillBank documents, each with its own template(s)
        'skill_verification' => ['label' => 'Skill verification statement (RM SkillBank)', 'prefix' => 'RM-SKV', 'legal' => false,
            'fields' => $emp + ['skill' => ['Skill', 'Tax declarations'], 'skill_category' => ['Skill category', 'Finance and Accounting'], 'level' => ['Verified level', 'Advanced'],
                'skill_status' => ['SkillBank status', 'Verified'], 'verified_on' => ['Verified on', date('d F Y')], 'verified_by' => ['Verified by', 'Mary Manager'],
                'method' => ['Assessment method', 'Practical test'], 'assessed_by' => ['Assessed by', 'Joe H. Patrick'], 'times_used' => ['Services delivered with this skill', '12'], 'next_review' => ['Next reassessment', date('d F Y', strtotime('+1 year'))]] + $org,
            'blocks' => []],
        'assessment_form' => ['label' => 'Skill assessment record (RM SkillBank)', 'prefix' => 'RM-SKA', 'legal' => false,
            'fields' => $emp + ['skill' => ['Skill', 'Tax declarations'], 'skill_category' => ['Skill category', 'Finance and Accounting'], 'required_level' => ['Level required', 'Intermediate'],
                'declared_level' => ['Level declared', 'Advanced'], 'method' => ['Assessment method', 'Practical test'], 'result' => ['Result', 'Passed'], 'level' => ['Level awarded', 'Advanced'],
                'assessed_on' => ['Assessed on', date('d F Y')], 'assessed_by' => ['Assessor', 'Joe H. Patrick'], 'assessment_notes' => ['Assessor notes', 'Prepared and filed three VAT declarations without error.'],
                'verification' => ['Second-person verification', 'Approved by Mary Manager'], 'evidence' => ['Evidence on file', '2 document(s)']] + $org,
            'blocks' => []],
        // NEW (Task 5): employee identification card and field assignment authorization letter (layouts editable here, nothing hard-coded)
        'employee_id_card' => ['label' => 'Employee identification card', 'prefix' => 'RM-IDC', 'legal' => false,
            'fields' => ['employee_name' => ['Full name', 'Aline Uwase'], 'employee_id' => ['Employee ID', 'RME0007'], 'position' => ['Position / title', 'Customer Service Officer'],
                'department' => ['Department', 'Operations'], 'branch' => ['Branch', 'Huye Branch'], 'card_number' => ['Card number', 'RM-IDC-' . date('Y') . '-0007'],
                'valid_from' => ['Valid from', date('d M Y')], 'valid_until' => ['Valid until', date('d M Y', strtotime('+1 year'))], 'verify_url' => ['Verification page', 'https://myspace.risemotive.rw/verify/employee.php?t=…'],
                'organization' => ['Organisation', 'RISE MOTIVE Ltd'], 'org_phone' => ['Organisation phone', '+250 788 000 000']],
            'blocks' => ['photo' => 'Employee photograph', 'qr' => 'QR code to the verification page', 'logo' => 'RISE MOTIVE logo']],
        'field_authorization' => ['label' => 'Field assignment authorization letter', 'prefix' => 'RM-AUTH', 'legal' => false,
            'fields' => ['employee_name' => ['Employee', 'Aline Uwase'], 'employee_id' => ['Employee ID', 'RME0007'], 'position' => ['Position / title', 'Customer Service Officer'],
                'department' => ['Department', 'Operations'], 'id_card_number' => ['ID card number', 'RM-IDC-' . date('Y') . '-0007'], 'purpose' => ['Purpose of the visit', 'Collect documents for a company registration'],
                'visited' => ['Organisation / person visited', 'Huye District Office'], 'location' => ['Location', 'Huye, Ngoma sector'], 'assignment_date' => ['Assignment date', date('d F Y')],
                'duration' => ['Expected duration', '1 day'], 'valid_from' => ['Valid from', date('d F Y')], 'valid_until' => ['Valid until', date('d F Y', strtotime('+1 day'))],
                'instructions' => ['Additional instructions', 'Present your RISE MOTIVE ID card on arrival.'], 'reference' => ['Authorization reference', 'RM-AUTH-' . date('Y') . '-0001'],
                'manager_name' => ['Approving manager', 'Joe H. Patrick'], 'manager_title' => ['Manager title', 'Managing Director'], 'approved_at' => ['Approved on', date('d F Y H:i')],
                'verify_url' => ['Verification page', 'https://myspace.risemotive.rw/verify/authorization.php?t=…']] + $org,
            'blocks' => ['qr' => 'QR code to the verification page', 'photo' => 'Employee photograph']],
        // NEW (Task 3): RM Tasker documents. LEGAL types: used only after an approver records the legal review and activates the template.
        'tasker_agreement' => ['label' => 'RM Tasker partnership agreement', 'prefix' => 'RMT-PA', 'legal' => true,
            'fields' => ['tasker_name' => ['RM Tasker (legal / business name)', 'Aline Studio'], 'tasker_representative' => ['Representative', 'Aline Design'], 'tasker_code' => ['RM Tasker code', 'RMT0002'],
                'tasker_tin' => ['TIN / ID or registration number', '123456789'], 'tasker_phone' => ['Phone', '0788 000 001'], 'tasker_email' => ['E-mail', 'aline@example.rw'],
                'tasker_address' => ['Address', 'Kigali City, Gasabo, Remera'], 'tasker_services' => ['Services the RM Tasker may receive', 'Logo design; Large format printing'],
                'payment_terms' => ['Payment of the RM Tasker', 'The share agreed for each task, paid after RISE MOTIVE verifies the work.'], 'start_date' => ['Start date', date('d F Y')],
                'valid_until' => ['Valid until', date('d F Y', strtotime('+1 year'))], 'version' => ['Agreement version', '1'], 'governing_law' => ['Applicable law', 'the laws of the Republic of Rwanda']] + $org,
            'blocks' => []],
        'completion_declaration' => ['label' => 'RM Tasker task completion declaration', 'prefix' => 'RMT-TCD', 'legal' => true,
            'fields' => ['tasker_name' => ['RM Tasker', 'Aline Studio'], 'tasker_code' => ['RM Tasker code', 'RMT0002'], 'tasker_phone' => ['RM Tasker phone', '0788 000 001'],
                'task_ref' => ['Task reference', 'DL000012'], 'customer_ref' => ['Customer reference', 'RMC000121 · sale RM000123'], 'service_name' => ['Service performed', 'Logo design'],
                'completion_date' => ['Completion date', date('d F Y H:i')], 'completion_note' => ['What was delivered (RM Tasker)', 'Logo delivered in PNG and PDF.'],
                'documents_list' => ['Supporting documents submitted', 'logo_final.pdf; logo.png'], 'agreement_ref' => ['Partnership agreement in force', 'RMT-PA-' . date('Y') . '-0001'],
                'confirmed_by' => ['Confirmed by (typed name)', 'Aline Design'], 'confirmed_at' => ['Confirmed on', date('d F Y H:i')]] + $org,
            'blocks' => []],
    ];
}

function de_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('de_ensure: ' . $e->getMessage()); } };
    $q('CREATE TABLE IF NOT EXISTS doc_settings (k VARCHAR(40) NOT NULL, v TEXT NULL, PRIMARY KEY (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $r = null; try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT v FROM doc_settings WHERE k = 'schema'")); } catch (Throwable $e) { }
    if ($r && $r[0] === DE_SCHEMA) { return; }
    $q('CREATE TABLE IF NOT EXISTS doc_templates (id INT(11) NOT NULL AUTO_INCREMENT, doc_type VARCHAR(30) NOT NULL, name VARCHAR(120) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT \'Draft\',
        settings MEDIUMTEXT NOT NULL, version INT(11) NOT NULL DEFAULT 0, is_default TINYINT(1) NOT NULL DEFAULT 0, approved_by INT(11) NULL, approved_at DATETIME NULL,
        created_by INT(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL, PRIMARY KEY (id), KEY t (doc_type)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS doc_template_versions (template_id INT(11) NOT NULL, version INT(11) NOT NULL, settings MEDIUMTEXT NOT NULL, activated_by INT(11) NULL,
        activated_at DATETIME NULL, PRIMARY KEY (template_id, version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS doc_issues (id INT(11) NOT NULL AUTO_INCREMENT, doc_type VARCHAR(30) NOT NULL, number VARCHAR(40) NULL, template_id INT(11) NULL, template_version INT(11) NULL,
        subject_type VARCHAR(12) NOT NULL, subject_id INT(11) NOT NULL, title VARCHAR(200) NOT NULL, period_label VARCHAR(60) NULL, ref_type VARCHAR(20) NULL, ref_id INT(11) NULL, ref_period VARCHAR(10) NULL,
        data MEDIUMTEXT NULL, html MEDIUMTEXT NULL, status VARCHAR(20) NOT NULL DEFAULT \'Pending approval\', source VARCHAR(10) NOT NULL DEFAULT \'manual\', requested_by INT(11) NULL,
        approved_by INT(11) NULL, approved_at DATETIME NULL, issued_at DATETIME NULL, note TEXT NULL, branch_id INT(11) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY num (number), KEY subj (subject_type, subject_id), KEY ref (ref_type, ref_id, ref_period)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $q('CREATE TABLE IF NOT EXISTS doc_log (id INT(11) NOT NULL AUTO_INCREMENT, issue_id INT(11) NULL, template_id INT(11) NULL, user_id INT(11) NULL, action VARCHAR(40) NOT NULL, details TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY i (issue_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // NEW (Task 4, spec 19): which template a document uses in a given context (a course, a branch), when it is not the default
    $q('CREATE TABLE IF NOT EXISTS doc_template_assign (doc_type VARCHAR(30) NOT NULL, ctx VARCHAR(12) NOT NULL, ctx_id INT(11) NOT NULL, template_id INT(11) NOT NULL,
        updated_by INT(11) NULL, updated_at DATETIME NULL, PRIMARY KEY (doc_type, ctx, ctx_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // One active default template per type, so documents work at once (they can be edited and previewed).
    foreach (array_keys(de_types()) as $type) {
        if (!mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM doc_templates WHERE doc_type = '$type' LIMIT 1"))) {
            $s = json_encode(de_default_settings($type), JSON_UNESCAPED_UNICODE);
            $legal = !empty(de_types()[$type]['legal']); // CHANGED (Phase 5): a legal template starts as a Draft, waiting for legal review and activation
            $st = mysqli_prepare($conn, "INSERT INTO doc_templates (doc_type, name, status, settings, version, is_default) VALUES (?, ?, ?, ?, ?, 1)");
            $name = 'Standard — ' . de_types()[$type]['label']; $stt = $legal ? 'Draft' : 'Active'; $ver = $legal ? 0 : 1; mysqli_stmt_bind_param($st, 'ssssi', $type, $name, $stt, $s, $ver); mysqli_stmt_execute($st);
            $id = (int) mysqli_insert_id($conn); $now = date('Y-m-d H:i:s');
            if ($legal) { continue; }
            $v = mysqli_prepare($conn, 'INSERT INTO doc_template_versions (template_id, version, settings, activated_at) VALUES (?, 1, ?, ?)'); mysqli_stmt_bind_param($v, 'iss', $id, $s, $now); mysqli_stmt_execute($v);
        }
    }
    $q("INSERT INTO doc_settings (k, v) VALUES ('schema', '" . DE_SCHEMA . "') ON DUPLICATE KEY UPDATE v = VALUES(v)");
}

function de_default_settings(string $type): array
{
    $base = ['page' => 'A4', 'orientation' => $type === 'recommendation' ? 'P' : 'L', 'border' => $type === 'recommendation' ? 'classic' : 'gold', 'accent' => '#0B1A8C', 'font' => 'dejavuserif',
             'show_logo' => 1, 'logo_ref' => null, 'number_prefix' => de_types()[$type]['prefix'], 'footer' => '{organization} · {document_number} · issued {issue_date}',
             'signatures' => [['name' => '{signatory}', 'title' => 'Managing Director', 'image_ref' => null], ['name' => '', 'title' => '', 'image_ref' => null]],
             'skills_mode' => 'confirmed', 'show_achievements' => 1, 'min_level' => 1];
    if ($type === 'recognition') {
        return $base + ['title' => 'Certificate of Recognition', 'subtitle' => '{award}',
            'body' => "This certificate is proudly presented to\n\n**{employee_name}**\n\n{department} · {position}\n\nas {award} — {period}.\n\n{achievement}\n\n{custom_text}"];
    }
    if ($type === 'competency') {
        return $base + ['title' => 'Certificate of Competency', 'subtitle' => '{period}',
            'body' => "RISE MOTIVE Ltd certifies that **{employee_name}** ({position}, {department}) holds the following competencies, assessed and verified by authorised RISE MOTIVE verifiers:\n\n{skills_table}\n\nDemonstrated through actual work: {proven_skills}.\nWork completed in {period}: {work_summary}.\n{achievements}\n\nOnly verified skills are listed. {custom_text}"];
    }
    if ($type === 'admission_letter') {
        return ['page' => 'A4', 'orientation' => 'P', 'border' => 'none', 'accent' => '#0B1A8C', 'font' => 'dejavusans', 'show_logo' => 1, 'logo_ref' => null, 'number_prefix' => 'LC-ADM',
            'footer' => '{centre_name} · RISE MOTIVE Ltd · {document_number} · {issue_date}', 'signatures' => [['name' => '{signatory}', 'title' => '{centre_name}', 'image_ref' => null], ['name' => '', 'title' => '', 'image_ref' => null]],
            'skills_mode' => 'confirmed', 'show_achievements' => 1, 'min_level' => 1, 'title' => 'Letter of Admission', 'subtitle' => '{centre_name}',
            'body' => "Ref. {application_ref} · {admission_date}\n\nDear **{student_name}**,\n\n{admission_text}\n\n**Course:** {course_name} ({course_code})\n**Intake:** {intake} · **Branch:** {branch}\n**Starting date:** {start_date} · **End:** {end_date}\n**Duration:** {duration} · **Mode:** {training_mode}\n**Schedule:** {schedule}\n**Student ID:** {student_id}\n\n**Fees**\n{fees_table}\n{payment_terms}\n\n{instructions}\n\n{custom_text}\n\nPlease accept your offer at {accept_link} or in the RISE MOTIVE Customer Portal.\n\nWelcome to {centre_name}.\n\n{accreditation}"];
    }
    if ($type === 'service_agreement') {
        return ['page' => 'A4', 'orientation' => 'P', 'border' => 'none', 'accent' => '#0B1A8C', 'font' => 'dejavusans', 'show_logo' => 1, 'logo_ref' => null, 'number_prefix' => 'SA', 'flow' => 1,
            'footer' => '{organization} · Service agreement {document_number} · version {version}', 'skills_mode' => 'confirmed', 'show_achievements' => 1, 'min_level' => 1,
            'signatures' => [['name' => '{signatory}', 'title' => 'For RISE MOTIVE Ltd', 'image_ref' => null], ['name' => '{customer_name}', 'title' => 'The Customer', 'image_ref' => null]],
            'title' => 'Service Agreement', 'subtitle' => '{service_name} · {document_number}',
            'body' => "## 1. The parties\n\nThis agreement is made on {issue_date} between **RISE MOTIVE Ltd** (RISE MOTIVE) and **{customer_name}** (the Customer), Customer ID {customer_code}, ID / registration no. {customer_id_number}, of {customer_address}, phone {customer_phone}, e-mail {customer_email}.\n\n"
                . "## 2. Service and scope\n\nRISE MOTIVE will provide **{service_name}**: {service_description}\n\nScope: {scope}\n\n## 3. Deliverables\n\n{deliverables}\n\n## 4. Milestones and timeline\n\n{milestones}\n\nStart: {start_date} · expected completion: {end_date}. Dates depend on the Customer providing the information and approvals in clause 7 on time.\n\n"
                . "## 5. Fees and payment\n\n{fees_table}\n\nTotal fee: **{total_fee}** (sales record / invoice {sale_ref}).\n\n{payment_terms}\n\n{schedule_table}\n\n"
                . "## 6. Responsibilities of RISE MOTIVE\n\nRISE MOTIVE will carry out the service with reasonable skill and care, using qualified personnel, keep the Customer informed of progress and deliver the deliverables described above.\n\n"
                . "## 7. Responsibilities of the Customer\n\nThe Customer will provide accurate information, content, materials, access and approvals in good time, pay the fees when due, and appoint a contact person who can take decisions. The Customer is responsible for the lawfulness of the content and materials it provides.\n\n"
                . "## 8. Change requests\n\nAny change to the scope, deliverables or timeline must be requested in writing. RISE MOTIVE will state the effect on fees and dates; the change applies only once both parties accept it, and additional work is charged separately.\n\n"
                . "## 9. Maintenance and support\n\n{support_terms}\n\n## 10. Hosting and third-party services\n\n{hosting_terms} RISE MOTIVE is not responsible for interruptions or changes caused by third-party providers outside its control.\n\n"
                . "## 11. Intellectual property\n\nOn full payment, the Customer owns the deliverables made specifically for it. RISE MOTIVE keeps ownership of its pre-existing tools, code libraries and know-how, and grants the Customer a licence to use them as part of the deliverables. Third-party components remain under their own licences.\n\n"
                . "## 12. Confidentiality and data protection\n\nEach party keeps the other's confidential information confidential and uses it only for this agreement. Personal data is processed only to provide the service and in accordance with applicable data-protection law.\n\n"
                . "## 13. Limitations\n\nRISE MOTIVE's total liability under this agreement is limited to the fees paid for the service, except where the law does not allow such a limitation. Neither party is liable for indirect losses.\n\n"
                . "## 14. Termination\n\nEither party may terminate this agreement by written notice if the other party seriously breaches it and does not remedy the breach within 14 days. The Customer pays for work completed up to termination.\n\n"
                . "## 15. Disputes and applicable law\n\nThe parties will first try to settle any dispute amicably. This agreement is governed by {governing_law}, and unresolved disputes go to the competent courts.\n\n"
                . "## 16. Other provisions\n\n{special_terms}\n\n{custom_text}\n\nThis agreement, version {version}, is the whole agreement between the parties for this service. Any amendment creates a new version that must be accepted again."];
    }
    if ($type === 'skill_verification') { // NEW (Task 9)
        return $base + ['title' => 'Skill Verification Statement', 'subtitle' => '{skill} · {level}',
            'body' => "RISE MOTIVE Ltd confirms that **{employee_name}**, {position} ({department}), holds the skill **{skill}** ({skill_category}) at the level **{level}**, as verified through the RM SkillBank assessment procedure.\n\n**Status:** {skill_status} · verified on {verified_on} by {verified_by}\n**Assessment:** {method}, by {assessed_by}\n**Services delivered with this skill:** {times_used}\n**Next reassessment:** {next_review}\n\n{custom_text}"];
    }
    if ($type === 'assessment_form') { // NEW (Task 9)
        return array_merge($base, ['orientation' => 'P', 'border' => 'classic']) + ['title' => 'Skill Assessment Record', 'subtitle' => '{skill}',
            'body' => "**Employee:** {employee_name} · {position} · {department}\n**Skill:** {skill} ({skill_category}) · level required: {required_level} · level declared: {declared_level}\n\n**Method:** {method}\n**Result:** {result} · level awarded: {level}\n**Assessed on:** {assessed_on} by {assessed_by}\n**Assessor notes:** {assessment_notes}\n**Verification:** {verification}\n**Evidence on file:** {evidence}\n\n{custom_text}"];
    }
    if ($type === 'employee_id_card') { // NEW (Task 5): CR80 card, landscape; front only. Everything is editable in Document Templates.
        return ['page' => 'CR80', 'orientation' => 'L', 'border' => 'none', 'accent' => '#0B1A8C', 'font' => 'dejavusans', 'show_logo' => 0, 'logo_ref' => null, 'number_prefix' => 'RM-IDC', 'flow' => 1,
            'show_title' => 0, 'base_size' => 7, 'line_height' => 1.25, 'para_space' => 0, 'margins' => [3, 3, 3, 3], 'footer' => '', 'skills_mode' => 'confirmed', 'show_achievements' => 0, 'min_level' => 1,
            'signatures' => [], 'title' => 'Employee Identification Card', 'subtitle' => '', 'body' => "{employee_name}\n{employee_id}",
            'body_html' => '<table style="width:100%;border-collapse:collapse"><tr><td style="background:#0B1A8C;color:#ffffff;padding:1.2mm 2.5mm" colspan="3"><table style="width:100%"><tr><td style="width:11mm">{logo}</td><td style="color:#ffffff;font-weight:bold;font-size:9pt">{organization}<br><span style="font-size:6pt;font-weight:normal">EMPLOYEE IDENTIFICATION CARD</span></td></tr></table></td></tr>'
                . '<tr><td style="width:22mm;padding:1.5mm 2mm 0 0;vertical-align:top">{photo}</td><td style="vertical-align:top;padding-top:1.5mm;font-size:7pt;line-height:1.3"><span style="font-size:9.5pt;font-weight:bold;color:#0B1A8C">{employee_name}</span><br>{position}<br>{department}<br><b>ID:</b> {employee_id}<br><b>Valid until:</b> {valid_until}</td>'
                . '<td style="width:19mm;vertical-align:bottom;text-align:center;padding-top:1.5mm">{qr}<br><span style="font-size:5pt;color:#5B6275">Scan to verify</span></td></tr>'
                . '<tr><td colspan="3" style="font-size:5pt;color:#5B6275;padding-top:0.8mm">Card {card_number} · If found, please return to {organization}, {org_phone}</td></tr></table>'];
    }
    if ($type === 'field_authorization') { // NEW (Task 5): official letter on letterhead
        return ['page' => 'A4', 'orientation' => 'P', 'border' => 'none', 'accent' => '#0B1A8C', 'font' => 'dejavusans', 'show_logo' => 1, 'logo_ref' => null, 'number_prefix' => 'RM-AUTH', 'flow' => 1,
            'footer' => '{organization} · Authorization {reference} · verify at {verify_url}', 'skills_mode' => 'confirmed', 'show_achievements' => 0, 'min_level' => 1,
            'signatures' => [['name' => '{manager_name}', 'title' => '{manager_title} · approved digitally on {approved_at}', 'image_ref' => null], ['name' => '', 'title' => '', 'image_ref' => null]],
            'title' => 'Official Field Assignment Authorization', 'subtitle' => 'Reference {reference}',
            'body' => "**To whom it may concern**\n\nRISE MOTIVE Ltd hereby confirms that **{employee_name}**, {position} in the {department} department (employee ID {employee_id}, ID card {id_card_number}), is authorized to carry out the following official assignment on behalf of RISE MOTIVE:\n\n"
                . "**Purpose:** {purpose}\n**Organisation / person visited:** {visited}\n**Location:** {location}\n**Assignment date:** {assignment_date} · expected duration: {duration}\n**Valid from {valid_from} to {valid_until}**\n\n"
                . "**Instructions:** {instructions}\n\n{qr}\n\nThis authorization is valid only for the assignment and period above and must be presented with the employee's RISE MOTIVE identification card. Its authenticity can be checked by scanning the QR code or at {verify_url}. We thank you for the assistance you may give to our employee.\n\n{custom_text}"];
    }
    if ($type === 'tasker_agreement') { // NEW (Task 3): to be reviewed by legal personnel before activation
        return ['page' => 'A4', 'orientation' => 'P', 'border' => 'none', 'accent' => '#0B1A8C', 'font' => 'dejavusans', 'show_logo' => 1, 'logo_ref' => null, 'number_prefix' => 'RMT-PA', 'flow' => 1,
            'footer' => '{organization} · RM Tasker partnership agreement {document_number} · version {version}', 'skills_mode' => 'confirmed', 'show_achievements' => 1, 'min_level' => 1,
            'signatures' => [['name' => '{signatory}', 'title' => 'For RISE MOTIVE Ltd', 'image_ref' => null], ['name' => '{tasker_representative}', 'title' => 'For the RM Tasker ({tasker_name})', 'image_ref' => null]],
            'title' => 'RM Tasker Partnership Agreement', 'subtitle' => '{tasker_name} · {document_number}',
            'body' => "## 1. The parties\n\nThis agreement is made on {issue_date} between **RISE MOTIVE Ltd** (RISE MOTIVE) and **{tasker_name}**, represented by {tasker_representative} (the RM Tasker), RM Tasker code {tasker_code}, TIN / ID {tasker_tin}, of {tasker_address}, phone {tasker_phone}, e-mail {tasker_email}.\n\n"
                . "## 2. Nature of the partnership\n\nThe RM Tasker is an independent service provider, not an employee, agent or legal representative of RISE MOTIVE. RISE MOTIVE may offer the RM Tasker tasks for its customers; the RM Tasker is free to accept or decline each task. Services covered: {tasker_services}.\n\n"
                . "## 3. Service delivery obligations\n\nFor each task accepted, the RM Tasker will: follow the instructions and quality requirements given; deliver by the agreed deadline or report any delay at once; keep RISE MOTIVE informed; deliver the work and its evidence through the RM Tasker Portal; and not subcontract the task without RISE MOTIVE's written consent.\n\n"
                . "## 4. Payment\n\n{payment_terms} The RM Tasker is responsible for its own taxes and statutory obligations as an independent provider.\n\n"
                . "## 5. Confidentiality\n\nThe RM Tasker keeps confidential all information received from RISE MOTIVE or its customers, uses it only to perform the task, and does not keep it longer than needed. This obligation continues after the agreement ends.\n\n"
                . "## 6. Data protection and customer information security\n\nPersonal data of customers is processed only for the task and in accordance with Law N° 058/2021 of 13/10/2021 relating to the protection of personal data and privacy and other applicable law. The RM Tasker protects documents and data against loss, unauthorised access and disclosure, does not copy them to unsecured places, and deletes or returns them when the task is finished, unless the law requires otherwise. Any loss or unauthorised access must be reported to RISE MOTIVE without delay.\n\n"
                . "## 7. Prohibition of unauthorised disclosure or misuse\n\nThe RM Tasker must not disclose, sell, share or use customer information or documents for any purpose other than the task, contact RISE MOTIVE customers to offer services outside RISE MOTIVE in breach of this agreement, or present itself as acting for RISE MOTIVE beyond the task.\n\n"
                . "## 8. Responsibility for submitted work\n\nThe RM Tasker is responsible for the accuracy, quality and lawfulness of the work it submits and will correct, without additional charge, work that does not meet the agreed instructions.\n\n"
                . "## 9. Liability\n\nThe RM Tasker is liable, in accordance with the law, for loss or damage caused by its negligence, misconduct, unauthorised actions or breach of this agreement. Nothing in this agreement limits or excludes RISE MOTIVE's own responsibilities towards its customers, the RM Tasker or third parties under the applicable law, nor any liability that cannot be limited by law.\n\n"
                . "## 10. Dispute resolution\n\nThe parties will first try to settle any dispute amicably, including through the dispute procedure of the RM Tasker Portal. Unresolved disputes may be referred to mediation and then to the competent courts. This agreement is governed by {governing_law}.\n\n"
                . "## 11. Duration and termination\n\nThis agreement starts on {start_date} and is valid until {valid_until}, unless renewed. Either party may end it by written notice of 14 days. RISE MOTIVE may suspend or end it at once in case of serious breach, in particular of sections 5 to 7. Tasks already accepted are completed or handed back as RISE MOTIVE reasonably directs, and work done is paid for.\n\n"
                . "## 12. Acceptance\n\nBy accepting this agreement electronically (typed full name and a one-time code sent to the RM Tasker's phone) or by signing it, the RM Tasker confirms that it has read and understood it and agrees to it. Version {version}.\n\n{custom_text}"];
    }
    if ($type === 'completion_declaration') { // NEW (Task 3)
        return ['page' => 'A4', 'orientation' => 'P', 'border' => 'none', 'accent' => '#0B1A8C', 'font' => 'dejavusans', 'show_logo' => 1, 'logo_ref' => null, 'number_prefix' => 'RMT-TCD', 'flow' => 1,
            'footer' => '{organization} · Task completion declaration {document_number} · task {task_ref}', 'skills_mode' => 'confirmed', 'show_achievements' => 1, 'min_level' => 1,
            'signatures' => [['name' => '{confirmed_by}', 'title' => 'RM Tasker ({tasker_name}) · {confirmed_at}', 'image_ref' => null], ['name' => '', 'title' => '', 'image_ref' => null]],
            'title' => 'Task Completion Declaration', 'subtitle' => '{task_ref} · {document_number}',
            'body' => "**RM Tasker:** {tasker_name} ({tasker_code}), phone {tasker_phone}\n**Task reference:** {task_ref}\n**Customer reference:** {customer_ref}\n**Service performed:** {service_name}\n**Completion date:** {completion_date}\n**Partnership agreement:** {agreement_ref}\n\n"
                . "## Work delivered\n\n{completion_note}\n\n**Supporting documents:** {documents_list}\n\n"
                . "## Declaration\n\nI, the undersigned, for the RM Tasker named above, declare that:\n\n1. the work and the information I submitted for this task are, to the best of my knowledge, accurate and complete;\n2. the customer's information and documents were used only for this task and handled securely, and I have not disclosed or kept them beyond what the task and the law require;\n3. I remain responsible, in accordance with the partnership agreement and the law, for any issue arising from negligence, misconduct or breach of the agreement on my part.\n\n"
                . "This declaration does not limit RISE MOTIVE's own responsibilities towards its customers. It was confirmed by {confirmed_by} on {confirmed_at}.\n\n{custom_text}"];
    }
    return $base + ['title' => 'Competency Recommendation', 'subtitle' => '{employment_period}',
        'body' => "To whom it may concern,\n\n**{employee_name}** worked at RISE MOTIVE Ltd as {position} ({department}) during {employment_period}.\n\nDuring this period the following competencies were assessed and verified by RISE MOTIVE:\n\n{skills_table}\n\nCompetencies proven through actual work: {proven_skills}.\nRelevant work: {work_summary}.\nNotable achievements: {achievements}.\n\n{statement}\n\nThis recommendation is based on RISE MOTIVE's records and does not describe skills that were not verified. {custom_text}"];
}

function de_template(mysqli $conn, int $id): ?array
{
    $t = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM doc_templates WHERE id = ' . $id));
    if (!$t) { return null; }
    $t['w'] = (json_decode($t['settings'], true) ?: []) + de_default_settings($t['doc_type']);   // working copy (being edited)
    $v = (int) $t['version'] ? mysqli_fetch_row(mysqli_query($conn, 'SELECT settings FROM doc_template_versions WHERE template_id = ' . $id . ' AND version = ' . (int) $t['version'])) : null;
    $t['s'] = $v ? (json_decode($v[0], true) ?: []) + de_default_settings($t['doc_type']) : $t['w'];  // what documents are issued with: the last ACTIVATED version
    $t['changed'] = $v ? json_encode($t['w']) !== json_encode($t['s']) : true;
    return $t;
}

/** NEW (Task 4): contexts a template can be assigned to, per document type (besides the per-service and per-award choices
 *  made in Agreements and RM SkillBank). 'branch' applies to every type. */
const DE_CTX = ['course' => 'Course (RM Learning Centre)', 'branch' => 'Branch'];
function de_ctx_types(string $type): array { return $type === 'admission_letter' ? ['course', 'branch'] : ['branch']; }

/**
 * The template to use for a type: the given one if Active; else the one assigned to the most specific context given
 * ($ctx = ['course' => id, 'branch' => id], in that order) if Active; else the default Active one. An assignment to a
 * template that is no longer active is skipped (and shown as a problem in Document Templates → Template register).
 */
function de_pick(mysqli $conn, string $type, ?int $templateId = null, array $ctx = []): ?array
{
    if ($templateId) { $t = de_template($conn, $templateId); if ($t && $t['status'] === 'Active' && $t['doc_type'] === $type) { return $t; } }
    foreach (['course', 'branch'] as $c) {
        if (empty($ctx[$c]) || !in_array($c, de_ctx_types($type), true)) { continue; }
        try {
            $a = mysqli_fetch_row(mysqli_query($conn, "SELECT template_id FROM doc_template_assign WHERE doc_type = '" . mysqli_real_escape_string($conn, $type) . "' AND ctx = '$c' AND ctx_id = " . (int) $ctx[$c]));
            if ($a) { $t = de_template($conn, (int) $a[0]); if ($t && $t['status'] === 'Active' && $t['doc_type'] === $type) { return $t; } }
        } catch (Throwable $e) { error_log('de_pick assign: ' . $e->getMessage()); }
    }
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT id FROM doc_templates WHERE doc_type = '" . mysqli_real_escape_string($conn, $type) . "' AND status = 'Active' ORDER BY is_default DESC, id LIMIT 1"));
    return $r ? de_template($conn, (int) $r[0]) : null;
}

function de_log(mysqli $conn, ?int $issueId, ?int $templateId, ?int $actor, string $action, string $details = ''): void
{
    try { $s = mysqli_prepare($conn, 'INSERT INTO doc_log (issue_id, template_id, user_id, action, details) VALUES (?, ?, ?, ?, ?)');
          mysqli_stmt_bind_param($s, 'iiiss', $issueId, $templateId, $actor, $action, $details); mysqli_stmt_execute($s); } catch (Throwable $e) { error_log('de_log: ' . $e->getMessage()); }
}

/** Bytes of an image in the evidence store as a data: URI (for logo / signatures). */
function de_image_uri(mysqli $conn, ?string $ref): ?string
{
    if (!$ref || strpos($ref, 'db:') !== 0) { return null; }
    $id = (int) substr($ref, 3);
    $f = mysqli_fetch_assoc(mysqli_query($conn, "SELECT ext, content FROM evidence_files WHERE id = $id"));
    if (!$f) { return null; }
    $pieces = mysqli_fetch_all(mysqli_query($conn, "SELECT data FROM evidence_file_chunks WHERE file_id = $id ORDER BY seq"), MYSQLI_NUM);
    $bytes = $pieces ? implode('', array_column($pieces, 0)) : (string) $f['content'];
    if ($bytes === '' || !in_array($f['ext'], ['png', 'jpg'], true)) { return null; }
    return de_small_uri($bytes, $f['ext'], 500);
}

/** An image as a small data: URI (resized to $maxW pixels wide when GD is available), so documents stay light. */
function de_small_uri(string $bytes, string $ext, int $maxW): string
{
    static $cache = [];
    $k = md5($bytes) . $maxW;
    if (isset($cache[$k])) { return $cache[$k]; }
    $mime = $ext === 'png' ? 'png' : 'jpeg';
    if (function_exists('imagecreatefromstring') && strlen($bytes) > 60000) {
        $im = @imagecreatefromstring($bytes);
        if ($im) {
            $w = imagesx($im); $h = imagesy($im);
            if ($w > $maxW) {
                $nh = (int) round($h * $maxW / $w); $dst = imagecreatetruecolor($maxW, $nh);
                if ($mime === 'png') { imagealphablending($dst, false); imagesavealpha($dst, true); }
                imagecopyresampled($dst, $im, 0, 0, 0, 0, $maxW, $nh, $w, $h);
                ob_start(); $mime === 'png' ? imagepng($dst, null, 9) : imagejpeg($dst, null, 85); $bytes = (string) ob_get_clean();
                imagedestroy($dst);
            }
            imagedestroy($im);
        }
    }
    return $cache[$k] = 'data:image/' . $mime . ';base64,' . base64_encode($bytes);
}

function de_company_logo_uri(): ?string
{
    $p = __DIR__ . '/../assets/images/rise.jpg';
    return is_file($p) ? de_small_uri((string) file_get_contents($p), 'jpg', 400) : null;
}

/** Replace {placeholders}: values are escaped; blocks (HTML) are inserted as they are. **bold** and line breaks are supported. */
function de_fill(string $text, array $values, array $blocks = [], bool $paragraphs = false): string
{
    $h = de_e($text);
    $h = preg_replace('/\*\*(.+?)\*\*/s', '<b>$1</b>', $h);
    $h = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($values, $blocks) {
        if (isset($blocks[$m[1]])) { return "\x01" . $m[1] . "\x01"; }
        return array_key_exists($m[1], $values) ? de_e($values[$m[1]]) : $m[0];
    }, $h);
    if (!$paragraphs) { return nl2br($h, false); }
    // Body: an empty line starts a new paragraph, a single line break stays a line break; empty paragraphs (e.g. no {custom_text}) disappear.
    $out = '';
    foreach (preg_split('/\R[ \t]*\R/', $h) as $p) {
        $p = trim($p);
        if ($p === '') { continue; }
        if (strpos($p, '## ') === 0 && strpos($p, "\n") === false) { $out .= '<h4 class="sec">' . substr($p, 3) . '</h4>'; continue; } // NEW: "## Heading" (agreements)
        $p = preg_replace_callback("/\x01([a-z_]+)\x01/", function ($m) use ($blocks) { return '</p>' . $blocks[$m[1]] . '<p>'; }, nl2br($p, false));
        $out .= '<p>' . $p . '</p>';
    }
    return str_replace('<p></p>', '', $out);
}

/** The full document page (HTML for mPDF and for the on-screen preview). */
function de_render(mysqli $conn, array $s, array $values, array $blocks = []): string
{
    $font = DE_FONTS[$s['font']][1] ?? DE_FONTS['dejavuserif'][1];
    // NEW (rich editor): base size, line and paragraph spacing, text colour, page header / footer, positioned elements
    $land0 = ($s['orientation'] ?? 'P') === 'L';
    $base = max(7, min(20, (float) ($s['base_size'] ?? ($land0 ? 12 : 11))));
    $lh = max(1, min(3, (float) ($s['line_height'] ?? 1.55)));
    $psp = max(0, min(30, (float) ($s['para_space'] ?? 7)));
    $tcol = preg_match('/^#[0-9a-f]{6}$/i', (string) ($s['text_color'] ?? '')) ? $s['text_color'] : '#1E2333';
    $vals = $values + ['custom_text' => ''];
    $hf = '';
    if (trim(strip_tags((string) ($s['header_html'] ?? ''))) !== '') {
        $hh = rt_fill((string) $s['header_html'], $vals, []);
        $hf .= '<htmlpageheader name="rmh"><div style="font-size:' . ($base - 2) . 'pt;color:' . $tcol . '">' . $hh . '</div></htmlpageheader><sethtmlpageheader name="rmh" value="on" show-this-page="1" />';
    }
    $pvFoot = '';
    if (trim(strip_tags((string) ($s['pfooter_html'] ?? ''))) !== '') {
        $fh = rt_fill((string) $s['pfooter_html'], $vals, []);
        $hf .= '<htmlpagefooter name="rmf"><div style="font-size:' . ($base - 2) . 'pt;color:' . $tcol . '">' . $fh . '</div></htmlpagefooter><sethtmlpagefooter name="rmf" value="on" />';
        $pvFoot = '<div class="pv-foot">' . str_replace(['{PAGENO}', '{nbpg}'], '1', $fh) . '</div>';
    }
    $boxes = '';
    foreach (array_slice((array) ($s['boxes'] ?? []), 0, 12) as $bx) {
        if (trim((string) ($bx['text'] ?? '')) === '') { continue; }
        $boxes .= '<div style="position:absolute;left:' . (float) $bx['x'] . 'mm;top:' . (float) $bx['y'] . 'mm;width:' . max(10, (float) $bx['w']) . 'mm;font-size:' . max(6, min(60, (float) $bx['size'])) . 'pt;text-align:' . (in_array($bx['align'] ?? '', ['left', 'center', 'right'], true) ? $bx['align'] : 'left')
            . ';color:' . (preg_match('/^#[0-9a-f]{6}$/i', (string) ($bx['color'] ?? '')) ? $bx['color'] : $tcol) . (!empty($bx['bold']) ? ';font-weight:bold' : '') . '">' . de_fill((string) $bx['text'], $vals) . '</div>';
    }
    $acc = isset(DE_COLORS[$s['accent']]) ? $s['accent'] : '#0B1A8C';
    $border = ['none' => 'none', 'classic' => '1.5px solid ' . $acc, 'double' => '5px double ' . $acc, 'gold' => '6px double #B8860B'][$s['border']] ?? 'none';
    $logo = !empty($s['show_logo']) ? (de_image_uri($conn, $s['logo_ref'] ?? null) ?: de_company_logo_uri()) : null;
    $land = ($s['orientation'] ?? 'P') === 'L';
    $sig = '';
    foreach (array_slice($s['signatures'] ?? [], 0, 2) as $g) {
        if (trim((string) ($g['name'] ?? '')) === '' && trim((string) ($g['title'] ?? '')) === '') { continue; }
        $img = de_image_uri($conn, $g['image_ref'] ?? null);
        $sig .= '<td style="width:50%;text-align:center;vertical-align:bottom;padding:0 20px">' . ($img ? '<img src="' . $img . '" style="height:48px">' : '<div style="height:48px"></div>')
            . '<div style="border-top:1px solid #1E2333;padding-top:4px;font-weight:bold">' . de_fill((string) $g['name'], $values) . '</div><div style="font-size:10pt;color:#5B6275">' . de_fill((string) $g['title'], $values) . '</div></td>';
    }
    $css = 'body{font-family:' . $font . ';color:' . $tcol . ';font-size:' . $base . 'pt}.pv-foot{display:none}@media screen{htmlpageheader{display:block;border-bottom:1px dashed #D9DEEA;margin-bottom:6px}htmlpagefooter{display:none}.pv-foot{display:block;border-top:1px dashed #D9DEEA;margin-top:8px;color:#5B6275}}.b table{border-collapse:collapse}.b td,.b th{padding:3pt 5pt;vertical-align:top}.b h1{font-size:' . ($base + 9) . 'pt;margin:6pt 0}.b h2{font-size:' . ($base + 5) . 'pt;margin:6pt 0}.b h3{font-size:' . ($base + 2) . 'pt;color:' . $acc . ';margin:8pt 0 3pt}.b blockquote{margin:0 0 6pt 10mm}.b ul,.b ol{margin:0 0 ' . $psp . 'pt}.frame{border:' . $border . ';padding:' . (isset(DE_PAGE_MM[$s['page'] ?? '']) ? '0' : ($land ? '22px 40px' : '26px 34px')) . (empty($s['flow']) ? ';height:' . de_frame_height($s) . 'mm' : '') . '}h4.sec{font-size:11.5pt;color:' . $acc . ';margin:12px 0 4px}'
        . '.t{font-size:' . ($land ? '30pt' : '22pt') . ';color:' . $acc . ';text-align:center;font-weight:bold;margin:6px 0 2px}.st{text-align:center;font-size:13pt;color:#5B6275;margin-bottom:14px}'
        . '.b{' . ($land && empty($s['body_html']) ? 'text-align:center;' : '') . 'line-height:' . $lh . '}.b p{margin:0 0 ' . $psp . 'pt}table.sk{width:100%;border-collapse:collapse;margin:8px 0;font-size:10pt}table.sk th{background:#EEF3FF;color:' . $acc . ';text-align:left;padding:4px 6px}table.sk td{border-bottom:1px solid #E4E7EF;padding:4px 6px;text-align:left}'
        . '.f{text-align:center;font-size:8.5pt;color:#8A90A2;margin-top:16px}';
    $showTitle = (int) ($s['show_title'] ?? 1) === 1;
    $bodyHtml = trim((string) ($s['body_html'] ?? '')) !== '' ? rt_fill((string) $s['body_html'], $vals, $blocks) : de_fill((string) $s['body'], $values, $blocks, true);
    return '<html><head><meta charset="utf-8"><style>' . $css . '</style></head><body>' . $hf . $boxes . '<div class="frame">'
        . ($logo ? '<div style="text-align:center"><img src="' . $logo . '" style="height:' . ($land ? '60' : '54') . 'px"></div>' : '')
        . ($showTitle ? '<div class="t">' . de_fill((string) $s['title'], $values) . '</div>' . (trim((string) $s['subtitle']) !== '' ? '<div class="st">' . de_fill((string) $s['subtitle'], $values) . '</div>' : '') : '')
        . '<div class="b">' . $bodyHtml . '</div>'
        . ($sig ? '<table style="width:100%;margin-top:28px"><tr>' . $sig . '</tr></table>' : '')
        . (trim((string) $s['footer']) !== '' ? '<div class="f">' . de_fill((string) $s['footer'], $values) . '</div>' : '') . '</div>' . $pvFoot . '</body></html>';
}

/** Inner frame height in mm, so the border always closes around the page (page height minus margins and border / padding allowance). */
function de_frame_height(array $s): int
{
    $dims = ['A4' => [210, 297], 'A5' => [148, 210], 'Letter' => [216, 279], 'CR80' => [54, 85.6]][$s['page'] ?? 'A4'] ?? [210, 297]; // CHANGED (Task 5): + ID card
    if (isset(DE_PAGE_MM[$s['page'] ?? ''])) { $h = ($s['orientation'] ?? 'L') === 'P' ? $dims[1] : $dims[0]; $m = de_margins($s); return max(20, (int) ($h - $m[0] - $m[2])); }
    $h = ($s['orientation'] ?? 'P') === 'L' ? $dims[0] : $dims[1];
    $m = de_margins($s); // CHANGED: follows the page margins and the page header / footer
    $extra = (trim(strip_tags((string) ($s['header_html'] ?? ''))) !== '' ? 12 : 0) + (trim(strip_tags((string) ($s['pfooter_html'] ?? ''))) !== '' ? 12 : 0);
    return max(60, (int) ($h - $m[0] - $m[2] - 22 - $extra));
}

/** NEW: page margins in mm [top, right, bottom, left] (default 10). */
function de_margins(array $s): array
{
    $m = (array) ($s['margins'] ?? []);
    return array_map(function ($i) use ($m) { return max(0, min(60, (float) ($m[$i] ?? 10))); }, [0, 1, 2, 3]);
}

/** Sample values / blocks for previews. */
function de_sample(string $type): array
{
    $v = []; foreach (de_types()[$type]['fields'] as $k => [, $sample]) { $v[$k] = $sample; }
    $blocks = [];
    if (isset(de_types()[$type]['blocks']['fees_table'])) { $blocks['fees_table'] = de_table(['Invoice', 'Amount', 'Paid', 'Balance', 'Payment plan'], [['LC-INV-0042', 'RWF 260,000', 'RWF 0', 'RWF 260,000', '15 Dec 2026: RWF 156,000; 15 Feb 2027: RWF 104,000']]); }
    if (isset(de_types()[$type]['blocks']['schedule_table'])) { $blocks['fees_table'] = de_table(['Service / item', 'Qty', 'Unit price', 'Amount'], [['Website development', '1', 'RWF 1,200,000', 'RWF 1,200,000']]); $blocks['schedule_table'] = de_table(['Installment', 'Due date', 'Amount'], [['1', date('d M Y'), 'RWF 600,000'], ['2', date('d M Y', strtotime('+6 weeks')), 'RWF 600,000']]); }
    if (isset(de_types()[$type]['blocks']['qr'])) { require_once __DIR__ . '/lc_qr.php'; $blocks['qr'] = '<img src="' . lc_qr_data_uri('https://myspace.risemotive.rw/verify/', 4) . '" style="width:' . ($type === 'employee_id_card' ? '17mm' : '28mm') . '">'; } // NEW (Task 5)
    if (isset(de_types()[$type]['blocks']['photo'])) { $blocks['photo'] = '<div style="width:' . ($type === 'employee_id_card' ? '22mm;height:27mm' : '25mm;height:30mm') . ';background:#E8ECFF;border:0.3mm solid #C9D1F5;text-align:center;color:#8A90A2;font-size:6pt;padding-top:10mm">PHOTO</div>'; }
    if (isset(de_types()[$type]['blocks']['logo'])) { $lu = de_company_logo_uri(); $blocks['logo'] = $lu ? '<img src="' . $lu . '" style="height:9mm">' : ''; }
    if (isset(de_types()[$type]['blocks']['skills_table'])) { $blocks['skills_table'] = de_skills_table([['name' => 'Tax declarations', 'category' => 'Finance and Accounting', 'level' => 'Advanced', 'status' => 'Workplace Proven'], ['name' => 'Customer care', 'category' => 'Customer Service', 'level' => 'Intermediate', 'status' => 'Verified']]); }
    return [$v, $blocks];
}

/** A simple table block: $head = column titles, $rows = arrays of cell texts. */
function de_table(array $head, array $rows, string $empty = ''): string
{
    if (!$rows) { return $empty !== '' ? '<p><i>' . de_e($empty) . '</i></p>' : ''; }
    $h = '<table class="sk"><tr>'; foreach ($head as $c) { $h .= '<th>' . de_e($c) . '</th>'; } $h .= '</tr>';
    foreach ($rows as $r) { $h .= '<tr>'; foreach ($r as $c) { $h .= '<td>' . de_e($c) . '</td>'; } $h .= '</tr>'; }
    return $h . '</table>';
}

function de_skills_table(array $rows): string
{
    if (!$rows) { return '<p><i>No verified skill in this period.</i></p>'; }
    $h = '<table class="sk"><tr><th>Competency</th><th>Area</th><th>Proficiency</th><th>Status</th></tr>';
    foreach ($rows as $r) { $h .= '<tr><td>' . de_e($r['name']) . '</td><td>' . de_e($r['category']) . '</td><td>' . de_e($r['level']) . '</td><td>' . de_e($r['status']) . '</td></tr>'; }
    return $h . '</table>';
}

/** NEW (Task 5): the configured mPDF of a template (page, card size, margins, font) — shared by de_pdf and de_pdf_bytes. */
function de_mpdf(array $settings): \Mpdf\Mpdf
{
    require_once __DIR__ . '/../vendor/autoload.php';
    @set_time_limit(120);
    @ini_set('pcre.backtrack_limit', '20000000');
    $fmt = (DE_PAGES[$settings['page'] ?? 'A4'] ?? 'A4') . (($settings['orientation'] ?? 'P') === 'L' ? '-L' : '');
    if (isset(DE_PAGE_MM[$settings['page'] ?? ''])) { [$cw, $ch] = DE_PAGE_MM[$settings['page']]; $fmt = ($settings['orientation'] ?? 'L') === 'P' ? [$ch, $cw] : [$cw, $ch]; } // NEW (Task 5): card size
    $mg = de_margins($settings); // CHANGED: margins, header and footer from the template
    $hasH = trim(strip_tags((string) ($settings['header_html'] ?? ''))) !== ''; $hasF = trim(strip_tags((string) ($settings['pfooter_html'] ?? ''))) !== '';
    $m = new \Mpdf\Mpdf(['format' => $fmt, 'margin_left' => $mg[3], 'margin_right' => $mg[1], 'margin_top' => $mg[0] + ($hasH ? 12 : 0), 'margin_bottom' => $mg[2] + ($hasF ? 12 : 0),
        'margin_header' => max(3, $mg[0] - 2), 'margin_footer' => max(3, $mg[2] - 2), 'default_font' => isset(DE_FONTS[$settings['font'] ?? '']) ? $settings['font'] : 'dejavuserif', 'tempDir' => sys_get_temp_dir() . '/mpdf']);
    return $m;
}

/** NEW (Task 5): the PDF as a string (e.g. to convert an ID card to JPG). */
function de_pdf_bytes(array $settings, string $html, string $title): string
{
    $m = de_mpdf($settings);
    $m->SetTitle($title);
    $m->WriteHTML($html);
    return $m->Output('', \Mpdf\Output\Destination::STRING_RETURN);
}

function de_pdf(array $settings, string $html, string $filename, bool $download = true): void
{
    $m = de_mpdf($settings);
    $m->SetTitle($filename);
    $m->WriteHTML($html);
    while (ob_get_level()) { ob_end_clean(); }
    $m->Output($filename . '.pdf', $download ? \Mpdf\Output\Destination::DOWNLOAD : \Mpdf\Output\Destination::INLINE);
    exit;
}

/** Next document number: PREFIX-YYYY-NNNN (per prefix and year, never reused). */
function de_next_number(mysqli $conn, string $prefix): string
{
    $prefix = preg_replace('/[^A-Z0-9-]/', '', strtoupper($prefix)) ?: 'RM-DOC';
    $y = date('Y');
    $n = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM doc_issues WHERE number LIKE '$prefix-$y-%'"))[0];
    do { $n++; $num = $prefix . '-' . $y . '-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT); } while (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM doc_issues WHERE number = '$num'")));
    return $num;
}

/**
 * Create a document. $status 'Issued' gives it a number and snapshot now; 'Pending approval' waits for de_approve().
 * $values: field values (without number / date, which are set when issued); $blocks: HTML blocks.
 */
function de_create(mysqli $conn, string $type, string $subjectType, int $subjectId, string $title, ?string $periodLabel, array $values, array $blocks, string $status, string $source, ?int $actor,
                   ?array $ref = null, ?int $templateId = null, array $ctx = []): int
{
    de_ensure($conn);
    $t = de_pick($conn, $type, $templateId, $ctx);
    if (!$t) { throw new RuntimeException('No active template for "' . (de_types()[$type]['label'] ?? $type) . '". Activate one in Document Templates.'); }
    // CHANGED (Task 4): the context is kept, so a document waiting for approval is issued with the template that applies then
    $data = json_encode(['values' => $values, 'blocks' => $blocks, 'settings' => $t['s'], 'ctx' => $ctx], JSON_UNESCAPED_UNICODE);
    $tid = (int) $t['id']; $tv = (int) $t['version'];
    [$rt, $ri, $rp] = $ref ? [$ref[0], $ref[1], $ref[2]] : [null, null, null];
    $s = mysqli_prepare($conn, 'INSERT INTO doc_issues (doc_type, template_id, template_version, subject_type, subject_id, title, period_label, ref_type, ref_id, ref_period, data, status, source, requested_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $pend = 'Pending approval';
    mysqli_stmt_bind_param($s, 'siisisssissssi', $type, $tid, $tv, $subjectType, $subjectId, $title, $periodLabel, $rt, $ri, $rp, $data, $pend, $source, $actor); mysqli_stmt_execute($s);
    $id = (int) mysqli_insert_id($conn);
    de_log($conn, $id, $tid, $actor, 'created', $title . ' (' . $source . ')');
    if ($status === 'Issued') { de_issue($conn, $id, $actor, $source === 'auto' ? 'Issued automatically' : 'Issued when created'); }
    return $id;
}

function de_get(mysqli $conn, int $id): ?array
{
    $r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM doc_issues WHERE id = ' . $id));
    if ($r) { $r['d'] = json_decode((string) $r['data'], true) ?: ['values' => [], 'blocks' => [], 'settings' => de_default_settings($r['doc_type'])]; }
    // CHANGED (Task 4, spec 19): a document still WAITING for approval follows the current approved template: the last
    // activated version of its template, or the template that replaces it if it was deactivated. Before, it was issued
    // with the version in force when it was prepared, so a corrected or replaced template was not used.
    if ($r && $r['status'] === 'Pending approval') {
        $t = de_pick($conn, (string) $r['doc_type'], $r['template_id'] ? (int) $r['template_id'] : null, (array) ($r['d']['ctx'] ?? []));
        if ($t) { $r['d']['settings'] = $t['s']; $r['template_id'] = (int) $t['id']; $r['template_version'] = (int) $t['version']; }
    }
    return $r ?: null;
}

/** Give the number and issue date, render and freeze the page (snapshot). */
function de_issue(mysqli $conn, int $id, ?int $actor, string $note = ''): array
{
    $r = de_get($conn, $id);
    if (!$r || $r['status'] !== 'Pending approval') { return [false, 'This document is not waiting.']; }
    $s = $r['d']['settings'];
    $num = de_next_number($conn, (string) ($s['number_prefix'] ?? de_types()[$r['doc_type']]['prefix']));
    $values = $r['d']['values'] + ['document_number' => $num, 'issue_date' => date('d F Y'), 'organization' => 'RISE MOTIVE Ltd'];
    $values['document_number'] = $num; $values['issue_date'] = date('d F Y');
    $html = de_render($conn, $s, $values, $r['d']['blocks'] ?? []);
    $now = date('Y-m-d H:i:s');
    $data = json_encode(['values' => $values, 'blocks' => $r['d']['blocks'] ?? [], 'settings' => $s, 'ctx' => $r['d']['ctx'] ?? []], JSON_UNESCAPED_UNICODE);
    $tid = (int) $r['template_id']; $tv = (int) $r['template_version'];   // CHANGED (Task 4): the template and version it was really issued with
    $u = mysqli_prepare($conn, "UPDATE doc_issues SET status = 'Issued', number = ?, html = ?, data = ?, issued_at = ?, approved_by = ?, approved_at = ?, note = COALESCE(NULLIF(?, ''), note), template_id = ?, template_version = ? WHERE id = ? AND status = 'Pending approval'");
    mysqli_stmt_bind_param($u, 'ssssissiii', $num, $html, $data, $now, $actor, $now, $note, $tid, $tv, $id); mysqli_stmt_execute($u);
    if (mysqli_affected_rows($conn) !== 1) { return [false, 'This document was already decided.']; }
    de_log($conn, $id, (int) $r['template_id'], $actor, 'issued', $num . ($note !== '' ? ' — ' . $note : ''));
    return [true, $num];
}

function de_pill(string $s): string { return '<span class="sb-pill" style="display:inline-block;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;background:' . (DE_STATUSES[$s] ?? '#F1F2F6;color:#5B6275') . '">' . de_e($s) . '</span>'; }