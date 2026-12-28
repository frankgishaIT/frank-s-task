<?php
/**
 * NEW FILE: includes/lc_content.php — RM LEARNING CENTRE, ONLINE CONTENT FOUNDATION (spec 24, batch 62).
 *
 *  - Catalogue: a category tree with unlimited levels (seeded once with the 18 proposed categories of the spec),
 *    education / professional levels, target learner groups, and programmes (pathways, collections) that cut across
 *    categories. A course has ONE primary category and any number of secondary ones.
 *  - Curriculum: curricula (country, education system, version, approval status) and one configurable tree per
 *    curriculum (default: level → year/grade → subject → unit/term → topic → lesson → objective). Courses, units and
 *    lessons are mapped to it; coverage shows what has published content and what is missing. A curriculum is shown
 *    as "aligned with" unless an approval with its reference is recorded.
 *  - Content: the course's modules (existing lc_modules) are its units; units hold lessons; lessons hold blocks
 *    (text, image, video, Digital Library document, practical activity) and learning objectives.
 *  - Approval: every course outline, lesson and activity goes Draft → Submitted → Academic Review → Quality Review →
 *    (Revision Requested) → Approved → Published; each step keeps who, when and why, and each submission keeps a
 *    version. Learners only ever see the last PUBLISHED version (a snapshot), so edits never change live content.
 *    A unit is published only when it has at least one approved practical activity.
 *  - Attribution: developer, subject expert, reviewer, instructor and tutor of a course; a qualification or an
 *    affiliation is shown as verified only after a staff member has checked it.
 */
require_once __DIR__ . '/lc_helpers.php';

const LC2_STATES = ['Draft', 'Submitted', 'Academic Review', 'Quality Review', 'Revision Requested', 'Approved', 'Published', 'Unpublished', 'Archived'];
const LC2_EDITABLE = ['Draft', 'Revision Requested', 'Unpublished'];
const LC2_NODE_KINDS = ['level' => 'Education level', 'year' => 'Academic year / grade', 'subject' => 'Subject', 'unit' => 'Unit / term', 'topic' => 'Topic', 'lesson' => 'Lesson', 'objective' => 'Learning objective'];
const LC2_DIFFICULTY = ['Introductory', 'Beginner', 'Intermediate', 'Advanced', 'Expert'];
const LC2_DELIVERY = ['Online self-paced', 'Online with tutor', 'Face-to-face', 'Blended', 'Practical / workshop'];
const LC2_ASSESS = ['Quizzes', 'Timed examination', 'Practical activities', 'Projects / portfolio', 'Oral assessment', 'Supervised practical'];
const LC2_ROLES = ['developer' => 'Course developer', 'expert' => 'Subject expert', 'reviewer' => 'Academic reviewer', 'instructor' => 'Course instructor', 'tutor' => 'Tutor'];
const LC2_BLOCKS = ['text' => 'Text', 'image' => 'Image', 'video' => 'Video', 'library' => 'Digital Library document', 'activity' => 'Practical activity'];
const LC2_ACTIVITY_TYPES = ['assignment' => 'Practical assignment (text or file submitted, marked by a teacher)'];

function lc2_e($v): string { return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function lc2_now(): string { return date('Y-m-d H:i:s'); }

function lc2_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    lc_ensure($conn);
    $q = function (string $sql) use ($conn) { try { mysqli_query($conn, $sql); } catch (Throwable $e) { error_log('lc2_ensure: ' . $e->getMessage()); } };
    $T = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $r = null; try { $r = mysqli_fetch_row(mysqli_query($conn, "SELECT value FROM lc_settings WHERE name = 'content_schema'")); } catch (Throwable $e) { }
    if ($r && $r[0] === '1') { return; }
    $q("CREATE TABLE IF NOT EXISTS lc_categories (id INT(11) NOT NULL AUTO_INCREMENT, parent_id INT(11) NULL, name VARCHAR(150) NOT NULL, description VARCHAR(400) NULL, sort INT(11) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1, created_by INT(11) NULL, created_at DATETIME NULL, PRIMARY KEY (id), KEY parent (parent_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_course_categories (course_id INT(11) NOT NULL, category_id INT(11) NOT NULL, is_primary TINYINT(1) NOT NULL DEFAULT 0, PRIMARY KEY (course_id, category_id), KEY cat (category_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_levels (id INT(11) NOT NULL AUTO_INCREMENT, name VARCHAR(80) NOT NULL, sort INT(11) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_audiences (id INT(11) NOT NULL AUTO_INCREMENT, name VARCHAR(120) NOT NULL, sort INT(11) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_course_levels (course_id INT(11) NOT NULL, level_id INT(11) NOT NULL, PRIMARY KEY (course_id, level_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_course_audiences (course_id INT(11) NOT NULL, audience_id INT(11) NOT NULL, PRIMARY KEY (course_id, audience_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_programmes (id INT(11) NOT NULL AUTO_INCREMENT, name VARCHAR(150) NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'programme', description TEXT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1, created_by INT(11) NULL, created_at DATETIME NULL, PRIMARY KEY (id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_programme_courses (programme_id INT(11) NOT NULL, course_id INT(11) NOT NULL, sort INT(11) NOT NULL DEFAULT 0, required TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (programme_id, course_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_curricula (id INT(11) NOT NULL AUTO_INCREMENT, country VARCHAR(80) NOT NULL, education_system VARCHAR(120) NULL, name VARCHAR(160) NOT NULL, version VARCHAR(40) NULL,
        kinds VARCHAR(300) NULL, approval_status VARCHAR(10) NOT NULL DEFAULT 'aligned', approval_ref VARCHAR(200) NULL, approved_on DATE NULL, notes TEXT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT(11) NULL, created_at DATETIME NULL, PRIMARY KEY (id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_curriculum_nodes (id INT(11) NOT NULL AUTO_INCREMENT, curriculum_id INT(11) NOT NULL, parent_id INT(11) NULL, kind VARCHAR(12) NOT NULL, code VARCHAR(40) NULL,
        name VARCHAR(200) NOT NULL, hours DECIMAL(7,2) NULL, sort INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (id), KEY cur (curriculum_id, parent_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_lessons (id INT(11) NOT NULL AUTO_INCREMENT, course_id INT(11) NOT NULL, module_id INT(11) NOT NULL, title VARCHAR(200) NOT NULL, summary VARCHAR(400) NULL,
        minutes INT(11) NULL, sort INT(11) NOT NULL DEFAULT 0, curriculum_node_id INT(11) NULL, status VARCHAR(20) NOT NULL DEFAULT 'Draft', version INT(11) NOT NULL DEFAULT 0,
        published_json MEDIUMTEXT NULL, published_at DATETIME NULL, author_id INT(11) NULL, created_at DATETIME NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY m (module_id), KEY c (course_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_lesson_blocks (id INT(11) NOT NULL AUTO_INCREMENT, lesson_id INT(11) NOT NULL, kind VARCHAR(10) NOT NULL, title VARCHAR(200) NULL, body MEDIUMTEXT NULL,
        file_ref VARCHAR(40) NULL, url VARCHAR(500) NULL, ref_id INT(11) NULL, sort INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (id), KEY l (lesson_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_objectives (id INT(11) NOT NULL AUTO_INCREMENT, lesson_id INT(11) NOT NULL, text VARCHAR(400) NOT NULL, curriculum_node_id INT(11) NULL, sort INT(11) NOT NULL DEFAULT 0, PRIMARY KEY (id), KEY l (lesson_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_activities (id INT(11) NOT NULL AUTO_INCREMENT, course_id INT(11) NOT NULL, module_id INT(11) NULL, lesson_id INT(11) NULL, type VARCHAR(30) NOT NULL, title VARCHAR(200) NOT NULL,
        instructions MEDIUMTEXT NULL, definition MEDIUMTEXT NULL, marks DECIMAL(7,2) NOT NULL DEFAULT 10, status VARCHAR(20) NOT NULL DEFAULT 'Draft', version INT(11) NOT NULL DEFAULT 0, published_json MEDIUMTEXT NULL,
        author_id INT(11) NULL, created_at DATETIME NULL, updated_at DATETIME NULL, PRIMARY KEY (id), KEY l (lesson_id), KEY m (module_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_content_reviews (id INT(11) NOT NULL AUTO_INCREMENT, item_type VARCHAR(10) NOT NULL, item_id INT(11) NOT NULL, from_status VARCHAR(20) NULL, to_status VARCHAR(20) NOT NULL,
        note VARCHAR(1000) NULL, actor_id INT(11) NULL, version INT(11) NULL, at DATETIME NOT NULL, PRIMARY KEY (id), KEY item (item_type, item_id)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_content_versions (id INT(11) NOT NULL AUTO_INCREMENT, item_type VARCHAR(10) NOT NULL, item_id INT(11) NOT NULL, version INT(11) NOT NULL, snapshot MEDIUMTEXT NOT NULL,
        by_id INT(11) NULL, at DATETIME NOT NULL, PRIMARY KEY (id), KEY item (item_type, item_id, version)) $T");
    $q("CREATE TABLE IF NOT EXISTS lc_course_people (id INT(11) NOT NULL AUTO_INCREMENT, course_id INT(11) NOT NULL, role VARCHAR(12) NOT NULL, user_id INT(11) NULL, name VARCHAR(150) NOT NULL,
        qualification VARCHAR(250) NULL, background VARCHAR(250) NULL, affiliation VARCHAR(200) NULL, experience VARCHAR(400) NULL, verified_by INT(11) NULL, verified_at DATETIME NULL, verify_note VARCHAR(300) NULL,
        sort INT(11) NOT NULL DEFAULT 0, created_at DATETIME NULL, PRIMARY KEY (id), KEY c (course_id)) $T");
    // course classification and the online outline: new columns on the existing course and module tables
    $cols = function (string $t) use ($conn): array { $o = []; try { $r = mysqli_query($conn, "SHOW COLUMNS FROM `$t`"); while ($r && ($x = mysqli_fetch_assoc($r))) { $o[] = strtolower($x['Field']); } } catch (Throwable $e) { } return $o; };
    $have = $cols('lc_courses');
    foreach (['difficulty' => 'VARCHAR(20) NULL', 'prerequisites' => 'TEXT NULL', 'delivery_methods' => 'VARCHAR(300) NULL', 'assessment_methods' => 'VARCHAR(300) NULL', 'competency_outcomes' => 'TEXT NULL',
              'curriculum_id' => 'INT(11) NULL', 'curriculum_node_id' => 'INT(11) NULL', 'is_online' => 'TINYINT(1) NOT NULL DEFAULT 0', 'content_status' => "VARCHAR(20) NOT NULL DEFAULT 'Draft'",
              'content_version' => 'INT(11) NOT NULL DEFAULT 0', 'content_published_at' => 'DATETIME NULL', 'content_author_id' => 'INT(11) NULL', 'learning_hours' => 'DECIMAL(7,2) NULL'] as $c => $d) {
        if ($have && !in_array($c, $have, true)) { $q("ALTER TABLE lc_courses ADD COLUMN $c $d"); }
    }
    $have = $cols('lc_modules');
    foreach (['content_status' => "VARCHAR(20) NOT NULL DEFAULT 'Draft'", 'curriculum_node_id' => 'INT(11) NULL', 'content_published_at' => 'DATETIME NULL'] as $c => $d) {
        if ($have && !in_array($c, $have, true)) { $q("ALTER TABLE lc_modules ADD COLUMN $c $d"); }
    }
    lc2_seed($conn);
    $q("DELETE FROM lc_settings WHERE name = 'content_schema'");
    $q("INSERT INTO lc_settings (name, value) VALUES ('content_schema', '1')");
}

/** The starting classification of the spec (created once, then managed in Catalogue). */
function lc2_seed(mysqli $conn): void
{
    if ((int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM lc_categories'))[0] === 0) {
        $now = lc2_now();
        foreach (lc2_seed_categories() as $i => [$name, $subs]) {
            $s = mysqli_prepare($conn, 'INSERT INTO lc_categories (parent_id, name, sort, is_active, created_at) VALUES (NULL, ?, ?, 1, ?)'); $sort = $i + 1; mysqli_stmt_bind_param($s, 'sis', $name, $sort, $now); mysqli_stmt_execute($s);
            $pid = (int) mysqli_insert_id($conn);
            foreach ($subs as $j => $sub) { $s = mysqli_prepare($conn, 'INSERT INTO lc_categories (parent_id, name, sort, is_active, created_at) VALUES (?, ?, ?, 1, ?)'); $so = $j + 1; mysqli_stmt_bind_param($s, 'isis', $pid, $sub, $so, $now); mysqli_stmt_execute($s); }
        }
    }
    if ((int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM lc_levels'))[0] === 0) {
        foreach (['Early Childhood Learning', 'Primary Level', 'Lower Secondary Level', 'Upper Secondary Level', 'TVET and Vocational Level', 'Foundation Level', 'Beginner', 'Intermediate', 'Advanced', 'Undergraduate', 'Postgraduate', 'Professional', 'Executive', 'Specialized Competency Level'] as $i => $n) {
            $s = mysqli_prepare($conn, 'INSERT INTO lc_levels (name, sort) VALUES (?, ?)'); $so = $i + 1; mysqli_stmt_bind_param($s, 'si', $n, $so); mysqli_stmt_execute($s);
        }
    }
    if ((int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM lc_audiences'))[0] === 0) {
        foreach (['Primary school learners', 'Lower and upper secondary school learners', 'TVET and vocational training learners', 'University and higher education students', 'Graduates and job seekers', 'Employees and working professionals', 'Entrepreneurs and business owners', 'Government and private-sector professionals', 'Lifelong learners (personal development)'] as $i => $n) {
            $s = mysqli_prepare($conn, 'INSERT INTO lc_audiences (name, sort) VALUES (?, ?)'); $so = $i + 1; mysqli_stmt_bind_param($s, 'si', $n, $so); mysqli_stmt_execute($s);
        }
    }
}

function lc2_seed_categories(): array
{
    return [
        ['General Education and School Academic Studies', ['Primary Education', 'Lower Secondary Education', 'Upper Secondary Education', 'Mathematics', 'English Language', 'French Language', 'Kinyarwanda', 'Other Foreign Languages', 'Physics', 'Chemistry', 'Biology', 'Geography', 'History', 'Literature', 'Entrepreneurship Education', 'Computer Studies', 'Economics', 'Religious and Moral Education', 'Civic Education', 'Social Studies', 'Other curriculum-based subjects']],
        ['Science, Technology, Engineering and Mathematics (STEM)', ['Mathematics and Applied Mathematics', 'Physics and Applied Physics', 'Chemistry', 'Biology and Life Sciences', 'Environmental Science', 'Astronomy and Space Science', 'Engineering Fundamentals', 'Electrical Engineering', 'Electronics', 'Mechanical Engineering', 'Civil Engineering', 'Renewable Energy', 'Robotics', 'Artificial Intelligence', 'Scientific Research', 'Data Science', 'Statistics', 'Laboratory Science', 'Innovation and Technology Development']],
        ['Digital Skills and Information Technology', ['Basic Computer Literacy', 'Microsoft Word', 'Microsoft Excel', 'Microsoft PowerPoint', 'Microsoft Access', 'Microsoft Outlook', 'Office Productivity Tools', 'Internet and Digital Literacy', 'Graphic Design', 'Web Design', 'Web Development', 'Front-End Development', 'Back-End Development', 'Mobile Application Development', 'Programming and Software Development', 'Python', 'JavaScript', 'Java and Other Programming Languages', 'Database Management', 'SQL', 'Networking', 'Cybersecurity', 'Cloud Computing', 'Artificial Intelligence Tools', 'Data Analytics', 'Digital Transformation', 'Computer Hardware and Maintenance', 'Information Systems', 'Software Testing and Quality Assurance']],
        ['Business, Entrepreneurship and Management', ['Entrepreneurship', 'Business Administration', 'Strategic Management', 'Business Planning', 'Business Development', 'Project Management', 'Operations Management', 'Human Resource Management', 'Marketing Management', 'Digital Marketing', 'Sales Management', 'Customer Relationship Management', 'Business Communication', 'Leadership and Governance', 'Corporate Management', 'Business Innovation', 'Small and Medium Enterprise Management', 'Business Analysis', 'Procurement and Purchasing', 'Supply Chain Management', 'Logistics Management', 'Inventory Management', 'Retail Management', 'International Business', 'Business Risk Management', 'Quality Management']],
        ['Finance, Accounting, Banking and Economics', ['Financial Accounting', 'Management Accounting', 'Cost Accounting', 'Auditing', 'Taxation', 'Customs and Tax Management', 'Financial Management', 'Corporate Finance', 'Banking', 'Insurance', 'Investment Fundamentals', 'Personal Finance', 'Financial Planning', 'Budgeting', 'Bookkeeping', 'Financial Reporting', 'Economics', 'Microeconomics', 'Macroeconomics', 'Public Finance', 'Risk Management', 'Financial Analysis', 'Digital Finance', 'Financial Technology']],
        ['Humanities, Social Sciences and Public Knowledge', ['History', 'Geography', 'Sociology', 'Psychology', 'Philosophy', 'Political Science', 'International Relations', 'Public Administration', 'Governance', 'Development Studies', 'Anthropology', 'Cultural Studies', 'Human Rights', 'Social Development', 'Ethics', 'Conflict Resolution', 'Public Policy', 'Community Development', 'Environmental and Social Studies']],
        ['Languages and Communication', ['English', 'French', 'Kinyarwanda', 'Kiswahili', 'German', 'Spanish', 'Chinese', 'Other Languages', 'Grammar', 'Vocabulary', 'Reading and Comprehension', 'Writing Skills', 'Listening Skills', 'Speaking and Pronunciation', 'Translation', 'Interpretation', 'Academic Writing', 'Business Communication', 'Public Speaking', 'Professional Communication', 'Presentation Skills', 'Report Writing', 'Creative Writing']],
        ['Law, Governance and Public Administration', ['Introduction to Law', 'Constitutional Law', 'Business Law', 'Commercial Law', 'Labour Law', 'Tax Law', 'Civil Law', 'Criminal Law', 'Contract Management', 'Corporate Governance', 'Public Administration', 'Public Policy', 'Regulatory Compliance', 'Legal Research', 'Legal Drafting', 'Human Rights and Administrative Justice', 'International Law']],
        ['Education, Teaching and Professional Pedagogy', ['Teaching Methodology', 'Curriculum Development', 'Lesson Planning', 'Educational Psychology', 'Classroom Management', 'Educational Assessment', 'Examination Development', 'Inclusive Education', 'Early Childhood Education', 'Primary Education Teaching', 'Secondary Education Teaching', 'Digital Learning', 'Instructional Design', 'Educational Technology', 'Teacher Professional Development', 'Educational Leadership', 'Research in Education']],
        ['Engineering, Technical and Vocational Skills', ['Electrical Installation', 'Electronics and Repair', 'Plumbing', 'Masonry and Construction', 'Carpentry and Woodwork', 'Welding and Metal Fabrication', 'Automotive Mechanics', 'Motorcycle Mechanics', 'Solar Energy Installation', 'Refrigeration and Air Conditioning', 'Building Maintenance', 'Industrial Maintenance', 'Mechanical Systems', 'Technical Drawing', 'Computer Repair', 'Equipment Operation', 'Manufacturing', 'Production Technology', 'Occupational Safety', 'Other Technical and Vocational Skills']],
        ['Health, Wellness and Health Education', ['General Health Education', 'Nutrition', 'Public Health Awareness', 'First Aid Awareness', 'Hygiene and Sanitation', 'Mental Wellness Education', 'Physical Fitness', 'Health and Safety', 'Community Health Education', 'Maternal and Child Health Education', 'Health Administration']],
        ['Agriculture, Animal Husbandry and Environment', ['Crop Production', 'Horticulture', 'Soil Management', 'Irrigation', 'Agricultural Technology', 'Livestock Management', 'Poultry Farming', 'Dairy Farming', 'Aquaculture', 'Fisheries', 'Agribusiness', 'Agricultural Economics', 'Food Production', 'Food Processing', 'Food Safety', 'Environmental Conservation', 'Climate Change', 'Waste Management', 'Sustainable Agriculture', 'Forestry']],
        ['Hospitality, Tourism and Customer Services', ['Hospitality Management', 'Hotel Management', 'Restaurant Management', 'Food and Beverage Services', 'Food Preparation', 'Catering', 'Tourism Management', 'Travel Operations', 'Front Office Operations', 'Housekeeping', 'Event Management', 'Customer Service', 'Guest Relations', 'Professional Etiquette', 'Tourism Entrepreneurship']],
        ['Career Development and Employment Preparation', ['Career Guidance', 'Job Search Skills', 'CV and Resume Writing', 'Cover Letter Writing', 'Interview Preparation', 'Aptitude Test Preparation', 'Recruitment Examination Preparation', 'Professional Communication', 'Workplace Ethics', 'Workplace Productivity', 'Employment Readiness', 'Professional Development', 'Workplace Digital Skills', 'Career Planning', 'Entrepreneurship as a Career', 'Freelancing', 'Remote Work Skills']],
        ['Personal Development and Life Skills', ['Personal Effectiveness', 'Critical Thinking', 'Problem Solving', 'Decision Making', 'Time Management', 'Financial Literacy', 'Emotional Intelligence', 'Interpersonal Skills', 'Leadership Development', 'Teamwork', 'Negotiation', 'Conflict Resolution', 'Self-Confidence', 'Personal Organization', 'Digital Citizenship', 'Responsible Technology Use', 'Road Safety Education', 'Consumer Education', 'Family and Community Life Skills']],
        ['Creative Arts, Media and Design', ['Graphic Design', 'Photography', 'Videography', 'Video Editing', 'Audio Production', 'Music Education', 'Drawing and Illustration', 'Painting', 'Creative Writing', 'Animation', 'Digital Media', 'Content Creation', 'Fashion and Textile Design', 'Interior Design', 'Product Design', 'Branding', 'User Interface Design', 'User Experience Design', 'Performing Arts']],
        ['Research, Academic and Professional Development', ['Research Methodology', 'Academic Research', 'Data Collection', 'Data Analysis', 'Scientific Writing', 'Academic Writing', 'Report Writing', 'Monitoring and Evaluation', 'Project Research', 'Professional Certification Preparation', 'Continuous Professional Development', 'Evidence-Based Decision Making', 'Research Ethics', 'Presentation and Publication Skills']],
        ['Examination Preparation and Competency Development', ['Primary School Examination Preparation', 'Secondary School Examination Preparation', 'National Examination Preparation', 'University Entrance Preparation', 'University Academic Assessment Preparation', 'Professional Examination Preparation', 'Language Proficiency Examination Preparation', 'Digital Skills Assessment', 'Aptitude Tests', 'Recruitment Tests', 'Technical Skills Assessments', 'Competency-Based Assessment', 'Certification Preparation', 'Mock Examinations', 'Revision Programmes']],
    ];
}

/* ------------------------------------------------------------------ catalogue */

function lc2_categories(mysqli $conn, bool $activeOnly = false): array
{
    lc2_ensure($conn);
    $rows = mysqli_fetch_all(mysqli_query($conn, 'SELECT * FROM lc_categories' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort, name'), MYSQLI_ASSOC);
    $by = []; foreach ($rows as $r) { $by[(int) ($r['parent_id'] ?? 0)][] = $r; }
    $out = [];
    $walk = function (int $pid, int $depth, string $path) use (&$walk, &$out, $by) { foreach ($by[$pid] ?? [] as $r) { $p = $path === '' ? $r['name'] : $path . ' › ' . $r['name']; $out[(int) $r['id']] = $r + ['depth' => $depth, 'path' => $p]; $walk((int) $r['id'], $depth + 1, $p); } };
    $walk(0, 0, '');
    return $out;
}

/** Ids of a category and everything under it (to forbid moving a category under its own child). */
function lc2_category_descendants(array $cats, int $id): array
{
    $ids = [$id]; $grew = true;
    while ($grew) { $grew = false; foreach ($cats as $c) { if (in_array((int) $c['parent_id'], $ids, true) && !in_array((int) $c['id'], $ids, true)) { $ids[] = (int) $c['id']; $grew = true; } } }
    return $ids;
}

/** Ids of the categories above a category (its parent, grandparent …). */
function lc2_category_ancestors(array $cats, int $id): array
{
    $out = []; $cur = (int) ($cats[$id]['parent_id'] ?? 0); $guard = 0;
    while ($cur && isset($cats[$cur]) && $guard++ < 50) { $out[] = $cur; $cur = (int) ($cats[$cur]['parent_id'] ?? 0); }
    return $out;
}

function lc2_course_class(mysqli $conn, int $courseId): array
{
    lc2_ensure($conn);
    $cats = mysqli_fetch_all(mysqli_query($conn, "SELECT category_id, is_primary FROM lc_course_categories WHERE course_id = $courseId"), MYSQLI_ASSOC);
    return ['primary' => (int) (array_values(array_filter($cats, function ($c) { return (int) $c['is_primary'] === 1; }))[0]['category_id'] ?? 0),
            'secondary' => array_map('intval', array_column(array_filter($cats, function ($c) { return (int) $c['is_primary'] !== 1; }), 'category_id')),
            'levels' => array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT level_id FROM lc_course_levels WHERE course_id = $courseId")), 0)),
            'audiences' => array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, "SELECT audience_id FROM lc_course_audiences WHERE course_id = $courseId")), 0))];
}

/** Saves the classification of a course (one primary category; secondary ones, levels, groups). */
function lc2_course_class_save(mysqli $conn, int $courseId, int $primary, array $secondary, array $levels, array $audiences): void
{
    mysqli_query($conn, "DELETE FROM lc_course_categories WHERE course_id = $courseId");
    if ($primary) { mysqli_query($conn, "INSERT INTO lc_course_categories (course_id, category_id, is_primary) VALUES ($courseId, $primary, 1)"); }
    foreach (array_unique(array_map('intval', $secondary)) as $c) { if ($c && $c !== $primary) { mysqli_query($conn, "INSERT INTO lc_course_categories (course_id, category_id, is_primary) VALUES ($courseId, $c, 0)"); } }
    mysqli_query($conn, "DELETE FROM lc_course_levels WHERE course_id = $courseId");
    foreach (array_unique(array_map('intval', $levels)) as $l) { if ($l) { mysqli_query($conn, "INSERT INTO lc_course_levels (course_id, level_id) VALUES ($courseId, $l)"); } }
    mysqli_query($conn, "DELETE FROM lc_course_audiences WHERE course_id = $courseId");
    foreach (array_unique(array_map('intval', $audiences)) as $a) { if ($a) { mysqli_query($conn, "INSERT INTO lc_course_audiences (course_id, audience_id) VALUES ($courseId, $a)"); } }
}

/* ------------------------------------------------------------------ curriculum */

function lc2_curriculum(mysqli $conn, int $id): ?array
{
    lc2_ensure($conn);
    $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM lc_curricula WHERE id = $id"));
    if (!$r) { return null; }
    $r['kind_list'] = array_values(array_filter(explode(',', (string) ($r['kinds'] ?: implode(',', array_keys(LC2_NODE_KINDS)))), function ($k) { return isset(LC2_NODE_KINDS[$k]); }));
    return $r;
}

/** The curriculum tree, in reading order, with depth and path. */
function lc2_nodes(mysqli $conn, int $curriculumId): array
{
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT * FROM lc_curriculum_nodes WHERE curriculum_id = $curriculumId ORDER BY sort, id"), MYSQLI_ASSOC);
    $by = []; foreach ($rows as $r) { $by[(int) ($r['parent_id'] ?? 0)][] = $r; }
    $out = [];
    $walk = function (int $pid, int $depth, string $path) use (&$walk, &$out, $by) { foreach ($by[$pid] ?? [] as $r) { $p = $path === '' ? $r['name'] : $path . ' › ' . $r['name']; $out[(int) $r['id']] = $r + ['depth' => $depth, 'path' => $p]; $walk((int) $r['id'], $depth + 1, $p); } };
    $walk(0, 0, '');
    return $out;
}

/** "Aligned with …" or "Approved by … (ref)": never claims an approval that is not recorded. */
function lc2_curriculum_claim(array $c): string
{
    $name = trim($c['country'] . ' · ' . $c['name'] . ($c['version'] ? ' (' . $c['version'] . ')' : ''));
    return $c['approval_status'] === 'approved' && trim((string) $c['approval_ref']) !== ''
        ? 'Approved for ' . $name . ' — ref. ' . $c['approval_ref'] . ($c['approved_on'] ? ', ' . date('d M Y', strtotime($c['approved_on'])) : '')
        : 'Aligned with ' . $name . ' (not an official approval)';
}

/**
 * Coverage of a curriculum: its topic / lesson / objective nodes (the leaves the content must reach), which have
 * published lessons mapped to them, and which are missing.
 */
function lc2_coverage(mysqli $conn, int $curriculumId): array
{
    $nodes = lc2_nodes($conn, $curriculumId);
    $children = []; foreach ($nodes as $n) { $children[(int) ($n['parent_id'] ?? 0)] = true; }
    $leaves = array_filter($nodes, function ($n) use ($children) { return empty($children[(int) $n['id']]); });
    $pub = []; $any = [];
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT l.curriculum_node_id n, l.status FROM lc_lessons l JOIN lc_curriculum_nodes cn ON cn.id = l.curriculum_node_id WHERE cn.curriculum_id = $curriculumId"), MYSQLI_ASSOC) as $r) {
        $any[(int) $r['n']] = true;
    }
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT l.curriculum_node_id n FROM lc_lessons l JOIN lc_curriculum_nodes cn ON cn.id = l.curriculum_node_id WHERE cn.curriculum_id = $curriculumId AND l.published_json IS NOT NULL"), MYSQLI_ASSOC) as $r) { $pub[(int) $r['n']] = true; }
    foreach (mysqli_fetch_all(mysqli_query($conn, "SELECT o.curriculum_node_id n FROM lc_objectives o JOIN lc_lessons l ON l.id = o.lesson_id JOIN lc_curriculum_nodes cn ON cn.id = o.curriculum_node_id WHERE cn.curriculum_id = $curriculumId AND l.published_json IS NOT NULL"), MYSQLI_ASSOC) as $r) { $pub[(int) $r['n']] = true; }
    $covered = array_filter($leaves, function ($n) use ($pub) { return isset($pub[(int) $n['id']]); });
    $drafted = array_filter($leaves, function ($n) use ($pub, $any) { return !isset($pub[(int) $n['id']]) && isset($any[(int) $n['id']]); });
    $hours = 0.0; foreach ($nodes as $n) { $hours += (float) $n['hours']; }
    return ['nodes' => count($nodes), 'leaves' => count($leaves), 'covered' => count($covered), 'in_progress' => count($drafted), 'pct' => $leaves ? round(100 * count($covered) / count($leaves), 1) : null,
            'missing' => array_values(array_filter($leaves, function ($n) use ($pub, $any) { return !isset($pub[(int) $n['id']]) && !isset($any[(int) $n['id']]); })), 'drafted' => array_values($drafted), 'hours' => $hours];
}

/* ------------------------------------------------------------------ workflow */

/**
 * Allowed moves of the approval workflow. $perm(action) answers the user's rights: 'content' (author), 'review', 'publish'.
 * Returns [to-state => label] for the item's current state.
 */
function lc2_moves(string $state, callable $perm): array
{
    $m = [];
    if (in_array($state, LC2_EDITABLE, true) && $perm('content')) { $m['Submitted'] = 'Submit for review'; }
    if ($state === 'Submitted' && $perm('review')) { $m['Academic Review'] = 'Start academic review'; $m['Revision Requested'] = 'Request revision'; }
    if ($state === 'Academic Review' && $perm('review')) { $m['Quality Review'] = 'Academic review passed'; $m['Revision Requested'] = 'Request revision'; }
    if ($state === 'Quality Review' && $perm('review')) { $m['Approved'] = 'Quality review passed — approve'; $m['Revision Requested'] = 'Request revision'; }
    if ($state === 'Approved' && $perm('publish')) { $m['Published'] = 'Publish'; }
    if ($state === 'Approved' && $perm('content')) { $m['Draft'] = 'Reopen for editing'; }
    if ($state === 'Published' && $perm('publish')) { $m['Unpublished'] = 'Unpublish'; $m['Archived'] = 'Archive'; }
    if ($state === 'Published' && $perm('content')) { $m['Draft'] = 'Start a new version (learners keep the published one)'; }
    if (in_array($state, ['Unpublished', 'Archived'], true) && $perm('publish')) { $m['Published'] = 'Publish again (last approved version)'; }
    return $m;
}

function lc2_review_log(mysqli $conn, string $type, int $id, ?string $from, string $to, ?string $note, ?int $actor, ?int $version = null): void
{
    $now = lc2_now(); $n = $note === null ? null : mb_substr($note, 0, 1000);
    $s = mysqli_prepare($conn, 'INSERT INTO lc_content_reviews (item_type, item_id, from_status, to_status, note, actor_id, version, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($s, 'sisssiis', $type, $id, $from, $to, $n, $actor, $version, $now); mysqli_stmt_execute($s);
}

function lc2_history(mysqli $conn, string $type, int $id): array
{
    $t = mysqli_real_escape_string($conn, $type);
    return mysqli_fetch_all(mysqli_query($conn, "SELECT r.*, u.names who FROM lc_content_reviews r LEFT JOIN users u ON u.id = r.actor_id WHERE r.item_type = '$t' AND r.item_id = $id ORDER BY r.id DESC"), MYSQLI_ASSOC);
}

/** Who submitted the version being reviewed (to keep a reviewer from approving their own work). */
function lc2_submitter(mysqli $conn, string $type, int $id): ?int
{
    $t = mysqli_real_escape_string($conn, $type);
    $r = mysqli_fetch_row(mysqli_query($conn, "SELECT actor_id FROM lc_content_reviews WHERE item_type = '$t' AND item_id = $id AND to_status = 'Submitted' ORDER BY id DESC LIMIT 1"));
    return $r && $r[0] !== null ? (int) $r[0] : null;
}

/** The full content of a lesson, as stored in a version or a published snapshot. */
function lc2_lesson_snapshot(mysqli $conn, int $lessonId): array
{
    $l = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, title, summary, minutes, curriculum_node_id FROM lc_lessons WHERE id = $lessonId")) ?: [];
    $l['blocks'] = mysqli_fetch_all(mysqli_query($conn, "SELECT kind, title, body, file_ref, url, ref_id, sort FROM lc_lesson_blocks WHERE lesson_id = $lessonId ORDER BY sort, id"), MYSQLI_ASSOC);
    $l['objectives'] = mysqli_fetch_all(mysqli_query($conn, "SELECT text, curriculum_node_id FROM lc_objectives WHERE lesson_id = $lessonId ORDER BY sort, id"), MYSQLI_ASSOC);
    return $l;
}

function lc2_activity_snapshot(mysqli $conn, int $id): array
{
    return mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, type, title, instructions, definition, marks, lesson_id, module_id FROM lc_activities WHERE id = $id")) ?: [];
}

function lc2_course_snapshot(mysqli $conn, int $courseId): array
{
    $c = mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, code, title, summary, description, objectives, outcomes, prerequisites, difficulty, delivery_methods, assessment_methods, competency_outcomes, learning_hours, curriculum_id, curriculum_node_id, certificate_type FROM lc_courses WHERE id = $courseId")) ?: [];
    $c['class'] = lc2_course_class($conn, $courseId);
    $c['units'] = mysqli_fetch_all(mysqli_query($conn, "SELECT id, code, name, description, outcomes, hours, curriculum_node_id, sort FROM lc_modules WHERE course_id = $courseId ORDER BY sort, id"), MYSQLI_ASSOC);
    return $c;
}

/**
 * Moves an item (course outline, lesson, activity) in the workflow. Returns an error or null.
 * $perm: callable(action) → bool. Rules: a reviewer does not approve their own submission (except an Administrator,
 * recorded); a revision request needs a reason; a unit is published only with an approved practical activity.
 */
function lc2_move(mysqli $conn, string $type, int $id, string $to, ?string $note, int $actor, callable $perm, bool $isAdmin = false): ?string
{
    lc2_ensure($conn);
    $map = ['course' => ['lc_courses', 'content_status', 'content_version'], 'lesson' => ['lc_lessons', 'status', 'version'], 'activity' => ['lc_activities', 'status', 'version']];
    if (!isset($map[$type])) { return 'Unknown item.'; }
    [$tbl, $sc, $vc] = $map[$type];
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM $tbl WHERE id = $id"));
    if (!$row) { return 'Not found.'; }
    $from = (string) $row[$sc];
    $moves = lc2_moves($from, $perm);
    if (!isset($moves[$to])) { return 'This step is not possible now (status: ' . $from . ').'; }
    $note = trim((string) $note);
    if ($to === 'Revision Requested' && mb_strlen($note) < 5) { return 'Explain what must be revised (kept in the history).'; }
    if (in_array($to, ['Quality Review', 'Approved', 'Academic Review'], true)) {
        $sub = lc2_submitter($conn, $type, $id);
        if ($sub === $actor && !$isAdmin) { return 'You submitted this version: another reviewer must review it.'; }
        if ($sub === $actor) { $note = trim('[Reviewed by the submitter — Administrator] ' . $note); }
    }
    $now = lc2_now(); $ver = (int) $row[$vc];
    if ($to === 'Submitted') {
        // completeness checks before review
        if ($type === 'lesson' && !(int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_lesson_blocks WHERE lesson_id = $id"))[0]) { return 'Add the lesson content (at least one block) before submitting.'; }
        if ($type === 'course') {
            $cl = lc2_course_class($conn, $id);
            if (!$cl['primary']) { return 'Choose the primary category before submitting.'; }
            if (!$cl['levels']) { return 'Choose at least one level before submitting.'; }
            if (trim((string) $row['outcomes']) === '' && trim((string) $row['objectives']) === '') { return 'Write the learning outcomes before submitting.'; }
        }
        if ($type === 'activity' && trim(strip_tags((string) $row['instructions'])) === '') { return 'Write the instructions of the activity before submitting.'; }
        if ($type === 'activity' && function_exists('lc5_is_auto') && lc5_is_auto((string) $row['type']) && !lc5_count((string) $row['type'], json_decode((string) $row['definition'], true) ?: [])) { return 'The activity has no content yet (for a picture: draw the places to find).'; } // NEW (batch 65)
        $ver++;
        $snap = $type === 'lesson' ? lc2_lesson_snapshot($conn, $id) : ($type === 'activity' ? lc2_activity_snapshot($conn, $id) : lc2_course_snapshot($conn, $id));
        $sj = json_encode($snap, JSON_UNESCAPED_UNICODE);
        $s = mysqli_prepare($conn, 'INSERT INTO lc_content_versions (item_type, item_id, version, snapshot, by_id, at) VALUES (?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'siisis', $type, $id, $ver, $sj, $actor, $now); mysqli_stmt_execute($s);
        mysqli_query($conn, "UPDATE $tbl SET $vc = $ver WHERE id = $id");
    }
    if ($to === 'Published') {
        // the version learners see = the last submitted (approved) version
        $t = mysqli_real_escape_string($conn, $type);
        $v = mysqli_fetch_row(mysqli_query($conn, "SELECT snapshot FROM lc_content_versions WHERE item_type = '$t' AND item_id = $id ORDER BY version DESC LIMIT 1"));
        if (!$v) { return 'There is no approved version to publish.'; }
        if ($type === 'lesson') { $s = mysqli_prepare($conn, 'UPDATE lc_lessons SET published_json = ?, published_at = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'ssi', $v[0], $now, $id); mysqli_stmt_execute($s); }
        if ($type === 'activity') { $s = mysqli_prepare($conn, 'UPDATE lc_activities SET published_json = ? WHERE id = ?'); mysqli_stmt_bind_param($s, 'si', $v[0], $id); mysqli_stmt_execute($s); }
        if ($type === 'course') { mysqli_query($conn, "UPDATE lc_courses SET content_published_at = '$now', is_online = 1 WHERE id = $id"); }
    }
    if ($to === 'Unpublished' || $to === 'Archived') {
        if ($type === 'lesson') { mysqli_query($conn, "UPDATE lc_lessons SET published_json = NULL WHERE id = $id"); }
        if ($type === 'activity') { mysqli_query($conn, "UPDATE lc_activities SET published_json = NULL WHERE id = $id"); }
    }
    $state = $to === 'Draft' && $from === 'Published' ? 'Draft' : $to;
    $s = mysqli_prepare($conn, "UPDATE $tbl SET $sc = ? WHERE id = ?"); mysqli_stmt_bind_param($s, 'si', $state, $id); mysqli_stmt_execute($s);
    lc2_review_log($conn, $type, $id, $from, $to, $note !== '' ? $note : null, $actor, $ver);
    if ($type !== 'course') { lc2_unit_refresh($conn, (int) ($row['module_id'] ?? 0)); }
    try { lc_audit($conn, 'content_' . strtolower(str_replace(' ', '_', $to)), $type, $id, $from . ' → ' . $to . ($note !== '' ? ': ' . $note : '')); } catch (Throwable $e) { }
    return null;
}

/** Published lessons of a unit, approved activities, and whether the unit can be shown to learners. */
function lc2_unit_state(mysqli $conn, int $moduleId): array
{
    $pubL = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_lessons WHERE module_id = $moduleId AND published_json IS NOT NULL"))[0];
    $allL = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_lessons WHERE module_id = $moduleId AND status <> 'Archived'"))[0];
    $act = (int) mysqli_fetch_row(mysqli_query($conn, "SELECT COUNT(*) FROM lc_activities WHERE module_id = $moduleId AND status IN ('Approved', 'Published')"))[0];
    $why = !$pubL ? 'No published lesson yet' : (!$act ? 'Needs at least one approved practical activity' : '');
    return ['lessons' => $allL, 'published' => $pubL, 'activities' => $act, 'live' => $why === '', 'why' => $why];
}

/** Keeps lc_modules.content_status in step: Published only when the unit has a published lesson and an approved activity. */
function lc2_unit_refresh(mysqli $conn, int $moduleId): void
{
    if ($moduleId <= 0) { return; }
    $st = lc2_unit_state($conn, $moduleId);
    $new = $st['live'] ? 'Published' : ($st['lessons'] ? 'In progress' : 'Draft');
    $now = lc2_now();
    mysqli_query($conn, "UPDATE lc_modules SET content_status = '$new'" . ($new === 'Published' ? ", content_published_at = COALESCE(content_published_at, '$now')" : '') . " WHERE id = $moduleId");
}

/* ------------------------------------------------------------------ attribution */

function lc2_people(mysqli $conn, int $courseId): array
{
    return mysqli_fetch_all(mysqli_query($conn, "SELECT p.*, v.names verifier FROM lc_course_people p LEFT JOIN users v ON v.id = p.verified_by WHERE p.course_id = $courseId ORDER BY FIELD(p.role, 'developer', 'expert', 'reviewer', 'instructor', 'tutor'), p.sort, p.id"), MYSQLI_ASSOC);
}

/** One line for a learner: the role, the name, and qualification / affiliation ONLY when verified. */
function lc2_person_line(array $p): string
{
    $bits = [LC2_ROLES[$p['role']] ?? $p['role'], $p['name']];
    if ($p['verified_at']) {
        if ($p['qualification']) { $bits[] = $p['qualification']; }
        if ($p['affiliation']) { $bits[] = $p['affiliation'] . ' (verified)'; }
    }
    if ($p['background']) { $bits[] = $p['background']; }
    return implode(' · ', array_filter($bits));
}

function lc2_badge(string $s): string
{
    $c = ['Draft' => '#EEF0F5;color:#5B6275', 'Submitted' => '#E6F0FF;color:#1E2FE0', 'Academic Review' => '#E6F0FF;color:#0B1A8C', 'Quality Review' => '#E6F0FF;color:#0B1A8C', 'Revision Requested' => '#FFF0E6;color:#8A3305',
          'Approved' => '#E7F6EE;color:#0A7A4B', 'Published' => '#1E2FE0;color:#fff', 'Unpublished' => '#F1F2F6;color:#5B6275', 'Archived' => '#F1F2F6;color:#8A90A3', 'In progress' => '#E6F0FF;color:#1E2FE0'][$s] ?? '#EEF0F5;color:#5B6275';
    return '<span class="badge" style="background:' . $c . ';font-weight:600">' . lc2_e($s) . '</span>';
}

/** A video address that may be shown in a frame (YouTube, Vimeo), or null. */
function lc2_video_embed(?string $url): ?string
{
    $u = trim((string) $url);
    if (preg_match('~(?:youtube\.com/watch\?v=|youtu\.be/|youtube\.com/embed/)([A-Za-z0-9_-]{6,20})~', $u, $m)) { return 'https://www.youtube-nocookie.com/embed/' . $m[1]; }
    if (preg_match('~vimeo\.com/(?:video/)?(\d{5,12})~', $u, $m)) { return 'https://player.vimeo.com/video/' . $m[1]; }
    return null;
}