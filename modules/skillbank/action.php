<?php
/** NEW FILE: modules/skillbank/action.php — every RM SkillBank change (POST, CSRF-protected, permission-checked, logged). */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/evidence_store.php';
sb_require($conn, 'view');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }
$do = (string) ($_POST['do'] ?? '');
$back = (string) ($_SERVER['HTTP_REFERER'] ?? '') !== '' && preg_match('#/skillbank/([a-z_]+\.php(\?[^\#]*)?)$#', (string) $_SERVER['HTTP_REFERER'], $m) ? $m[1] : 'index.php';
$back = preg_replace('/[?&](success|error)=[^&]*/', '', $back);
if (!sb_csrf_ok()) { sb_go($back, 'error', 'Your session expired. Please try again.'); }
$me = $SB_ME;
$txt = function (string $k, int $max = 1000): string { return mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $max); };
$file = function () use ($conn, $me): ?string { return evidence_save($conn, $_FILES['evidence'] ?? null, $me); };
$psOr = function () use ($conn, $back): array { $ps = sb_person_skill($conn, (int) ($_POST['ps'] ?? 0)); if (!$ps) { sb_go($back, 'error', 'Skill record not found.'); } return $ps; };
$isOwn = function (array $ps) use ($me): bool { return $ps['person_type'] === 'employee' && (int) $ps['person_id'] === $me; };
$isStaff = function () use ($conn): bool { return sbc($conn, 'profiles') || sbc($conn, 'audit') || sbc($conn, 'assess') || sbc($conn, 'verify'); };

try {
    switch ($do) {
    case 'cat_save': {
        sb_require($conn, 'taxonomy');
        $id = (int) ($_POST['id'] ?? 0);
        $name = $txt('name', 100);
        $parent = (int) ($_POST['parent_id'] ?? 0) ?: null;
        $vb = array_key_exists((string) ($_POST['verify_by'] ?? ''), SB_VERIFY_BY) ? (string) $_POST['verify_by'] : 'any';
        $vids = implode(',', array_unique(array_filter(array_map('intval', (array) ($_POST['verifier_ids'] ?? [])))));
        $order = (int) ($_POST['sort_order'] ?? 100);
        $active = $id ? (int) !empty($_POST['is_active']) : 1;
        if ($name === '') { sb_go($back, 'error', 'Write the category name.'); }
        if ($vb === 'listed' && $vids === '') { sb_go($back, 'error', 'Choose at least one verifier for a "listed verifiers" category.'); }
        if ($parent) {
            $p = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, parent_id FROM sb_categories WHERE id = ' . $parent));
            if (!$p || (int) $p['parent_id'] || $parent === $id) { sb_go($back, 'error', 'A sub-category must belong to a top-level category.'); }
            if ($id && (int) mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM sb_categories WHERE parent_id = ' . $id))[0] > 0) { sb_go($back, 'error', 'This category has sub-categories, so it must stay top-level.'); }
        }
        $dup = mysqli_prepare($conn, 'SELECT id FROM sb_categories WHERE name = ? AND COALESCE(parent_id, 0) = ? AND id <> ?');
        $pp = (int) $parent; mysqli_stmt_bind_param($dup, 'sii', $name, $pp, $id); mysqli_stmt_execute($dup);
        if (mysqli_fetch_row(mysqli_stmt_get_result($dup))) { sb_go($back, 'error', 'A category with this name already exists there.'); }
        if ($id) {
            $s = mysqli_prepare($conn, 'UPDATE sb_categories SET name = ?, parent_id = ?, verify_by = ?, verifier_ids = ?, sort_order = ?, is_active = ? WHERE id = ?');
            mysqli_stmt_bind_param($s, 'sissiii', $name, $parent, $vb, $vids, $order, $active, $id);
        } else {
            $s = mysqli_prepare($conn, 'INSERT INTO sb_categories (name, parent_id, verify_by, verifier_ids, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($s, 'sissii', $name, $parent, $vb, $vids, $order, $active);
        }
        mysqli_stmt_execute($s);
        sb_log($conn, $me, null, null, null, $id ? 'Category edited' : 'Category added', $name . ' · verify: ' . $vb . ($active ? '' : ' · inactive'));
        sb_go('skills.php', 'success', 'Category "' . $name . '" saved.');
    }
    case 'skill_save': {
        sb_require($conn, 'taxonomy');
        $id = (int) ($_POST['id'] ?? 0);
        $name = $txt('name', 120);
        $cat = (int) ($_POST['category_id'] ?? 0);
        $lvl = (int) ($_POST['required_level'] ?? 2);
        $methods = array_values(array_intersect((array) ($_POST['methods'] ?? []), array_keys(SB_METHODS)));
        if ($name === '' || !$cat || !mysqli_fetch_row(mysqli_query($conn, 'SELECT id FROM sb_categories WHERE id = ' . $cat))) { sb_go($back, 'error', 'Write the skill name and choose its category.'); }
        if (!isset(SB_LEVELS[$lvl])) { sb_go($back, 'error', 'Choose the required level.'); }
        if (!$methods) { sb_go($back, 'error', 'Choose at least one assessment method.'); }
        $cert = (int) !empty($_POST['cert_required']);
        if ($cert && !in_array('certificate', $methods, true)) { $methods[] = 'certificate'; }
        $dup = mysqli_prepare($conn, 'SELECT id FROM sb_skills WHERE name = ? AND category_id = ? AND id <> ?');
        mysqli_stmt_bind_param($dup, 'sii', $name, $cat, $id); mysqli_stmt_execute($dup);
        if (mysqli_fetch_row(mysqli_stmt_get_result($dup))) { sb_go($back, 'error', 'This category already has a skill with this name.'); }
        $ids = function (string $k): string { return implode(',', array_unique(array_filter(array_map('intval', (array) ($_POST[$k] ?? []))))); };
        $v = [$cat, $name, $txt('description', 3000), $lvl, implode(',', $methods), $txt('verification_req', 3000), $ids('product_ids'), $txt('applicable_tasks', 300), $cert,
              max(0, min(120, (int) ($_POST['reassess_months'] ?? 0))), max(0, min(240, (int) ($_POST['expiry_months'] ?? 0))), $ids('course_ids'), $ids('library_ids'), (int) !empty($_POST['is_active']), date('Y-m-d H:i:s')];
        if ($id) {
            $s = mysqli_prepare($conn, 'UPDATE sb_skills SET category_id = ?, name = ?, description = ?, required_level = ?, methods = ?, verification_req = ?, product_ids = ?, applicable_tasks = ?,
                cert_required = ?, reassess_months = ?, expiry_months = ?, course_ids = ?, library_ids = ?, is_active = ?, updated_at = ? WHERE id = ?');
            $v[] = $id; mysqli_stmt_bind_param($s, 'ississssiiissisi', ...$v);
        } else {
            $s = mysqli_prepare($conn, 'INSERT INTO sb_skills (category_id, name, description, required_level, methods, verification_req, product_ids, applicable_tasks, cert_required,
                reassess_months, expiry_months, course_ids, library_ids, is_active, updated_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $v[] = $me; mysqli_stmt_bind_param($s, 'ississssiiissisi', ...$v);
        }
        mysqli_stmt_execute($s);
        $sid = $id ?: (int) mysqli_insert_id($conn);
        sb_log($conn, $me, null, null, $sid, $id ? 'Skill edited' : 'Skill added', $name . ' · required ' . SB_LEVELS[$lvl] . ' · ' . implode(', ', $methods));
        sb_go('skills.php', 'success', 'Skill "' . $name . '" saved.');
    }
    case 'declare': {
        $uid = (int) ($_POST['user'] ?? $me) ?: $me;
        if ($uid !== $me) { sb_require($conn, 'audit'); }
        $source = $uid === $me ? 'self' : 'audit';
        $ref = $file();
        [$ok, $msg, $psid] = sb_declare($conn, 'employee', $uid, (int) ($_POST['skill_id'] ?? 0), (int) ($_POST['level'] ?? 0), $txt('note', 500), $source, $me);
        if ($ok && $ref) { sb_add_evidence($conn, sb_person_skill($conn, $psid), $me, 'document', $ref, null, 'Attached when declaring'); }
        if ($ok && $source === 'audit') {
            mysqli_query($conn, "INSERT IGNORE INTO sb_audits (user_id, status, started_by, started_at) VALUES ($uid, 'In progress', $me, '" . date('Y-m-d H:i:s') . "')");
        }
        sb_go('profile.php' . ($uid !== $me ? '?user=' . $uid : ''), $ok ? 'success' : 'error', $msg);
    }
    case 'audit_bulk': {
        sb_require($conn, 'audit');
        $uid = (int) ($_POST['user'] ?? 0);
        if (!$uid || $uid === $me) { sb_go('audit.php', 'error', $uid === $me ? 'Your own profile is audited by someone else; declare your skills from My skills profile.' : 'Choose the employee.'); }
        $n = 0; $errs = [];
        foreach ((array) ($_POST['lvl'] ?? []) as $sid => $lvl) {
            $lvl = (int) $lvl; if (!$lvl) { continue; }
            [$ok, $msg] = sb_declare($conn, 'employee', $uid, (int) $sid, $lvl, mb_substr(trim((string) ($_POST['note'][$sid] ?? '')), 0, 500), 'audit', $me);
            if ($ok) { $n++; } else { $errs[] = $msg; }
        }
        mysqli_query($conn, "INSERT IGNORE INTO sb_audits (user_id, status, started_by, started_at) VALUES ($uid, 'In progress', $me, '" . date('Y-m-d H:i:s') . "')");
        sb_log($conn, $me, 'employee', $uid, null, 'Skills audit: skills recorded', $n . ' skill(s)');
        sb_go('audit.php?user=' . $uid, $errs && !$n ? 'error' : 'success', $n . ' skill(s) recorded as Declared.' . ($errs ? ' Skipped: ' . implode(' ', array_slice($errs, 0, 3)) : ''));
    }
    case 'audit_status': {
        sb_require($conn, 'audit');
        $uid = (int) ($_POST['user'] ?? 0);
        $st = (string) ($_POST['status'] ?? '');
        if (!$uid || !in_array($st, ['In progress', 'Completed'], true)) { sb_go('audit.php', 'error', 'Choose the employee and status.'); }
        $now = date('Y-m-d H:i:s'); $note = $txt('notes', 1000);
        mysqli_query($conn, "INSERT IGNORE INTO sb_audits (user_id, status, started_by, started_at) VALUES ($uid, 'In progress', $me, '$now')");
        $s = mysqli_prepare($conn, 'UPDATE sb_audits SET status = ?, completed_by = ?, completed_at = ?, notes = ? WHERE user_id = ?');
        $cb = $st === 'Completed' ? $me : null; $ca = $st === 'Completed' ? $now : null;
        mysqli_stmt_bind_param($s, 'sissi', $st, $cb, $ca, $note, $uid); mysqli_stmt_execute($s);
        sb_log($conn, $me, 'employee', $uid, null, 'Skills audit ' . strtolower($st), $note);
        if ($st === 'Completed') { @notifyUser($conn, $uid, 'Skills audit completed', 'Your initial skills audit is complete. Open RM SkillBank → My skills profile to review it and request corrections if needed.'); }
        sb_go('audit.php?user=' . $uid, 'success', 'Skills audit marked ' . $st . '.');
    }
    case 'training': {
        $uid = (int) ($_POST['user'] ?? $me) ?: $me;
        if ($uid !== $me) { sb_require($conn, 'audit'); }
        $title = $txt('title', 200);
        if ($title === '') { sb_go($back, 'error', 'Write the training title.'); }
        $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['completed_on'] ?? '')) ? $_POST['completed_on'] : null;
        if ($on && $on > date('Y-m-d')) { sb_go($back, 'error', 'The completion date cannot be in the future.'); }
        $ref = $file();
        $skill = (int) ($_POST['skill_id'] ?? 0) ?: null; $course = (int) ($_POST['lc_course_id'] ?? 0) ?: null; $prov = $txt('provider', 150);
        $s = mysqli_prepare($conn, 'INSERT INTO sb_training (user_id, skill_id, title, provider, lc_course_id, completed_on, evidence_ref, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'iississi', $uid, $skill, $title, $prov, $course, $on, $ref, $me); mysqli_stmt_execute($s);
        sb_log($conn, $me, 'employee', $uid, $skill, 'Training recorded', $title . ($on ? ' · ' . $on : ''));
        sb_go('profile.php' . ($uid !== $me ? '?user=' . $uid : ''), 'success', 'Training recorded. It does not verify a skill by itself; an assessment does.');
    }
    case 'lc_import': { // NEW (integration): add an RM Learning Centre certificate to the employee's training record
        $uid = (int) ($_POST['user'] ?? $me) ?: $me;
        if ($uid !== $me) { sb_require($conn, 'audit'); }
        require_once __DIR__ . '/../../includes/rm_insights.php';
        $cid = (int) ($_POST['cert'] ?? 0); $c = null;
        foreach (ri_lc_certs($conn, $uid, true) as $x) { if ((int) $x['id'] === $cid) { $c = $x; } }
        $dest = 'profile.php' . ($uid !== $me ? '?user=' . $uid : '');
        if (!$c) { sb_go($dest, 'error', 'That certificate is not available for this employee (already added, revoked or not theirs).'); }
        $title = mb_substr($c['course_title'], 0, 200); $prov = mb_substr('RM Learning Centre · certificate ' . $c['number'], 0, 150); $course = (int) $c['course_id'] ?: null;
        $on = $c['completed_on'] ?: substr((string) $c['issued_at'], 0, 10); $skill = null; $ref = null;
        $s = mysqli_prepare($conn, 'INSERT INTO sb_training (user_id, skill_id, title, provider, lc_course_id, completed_on, evidence_ref, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'iississi', $uid, $skill, $title, $prov, $course, $on, $ref, $me); mysqli_stmt_execute($s);
        sb_log($conn, $me, 'employee', $uid, null, 'Training recorded', $title . ' (Learning Centre certificate ' . $c['number'] . ')');
        sb_go($dest, 'success', 'Learning Centre training added. It does not verify a skill by itself; an assessment does.');
    }
    case 'request': {
        $kind = (string) ($_POST['kind'] ?? '') === 'assessment' ? 'assessment' : 'correction';
        $ps = (int) ($_POST['ps'] ?? 0) ? sb_person_skill($conn, (int) $_POST['ps']) : null;
        if ($ps && !$isOwn($ps)) { sb_go($back, 'error', 'You can only make requests about your own profile.'); }
        if ($kind === 'assessment' && !$ps) { sb_go($back, 'error', 'Choose the skill.'); }
        $body = $txt('body', 1500);
        if ($body === '') { sb_go($back, 'error', 'Write your request.'); }
        $pid = $ps ? (int) $ps['id'] : null;
        $s = mysqli_prepare($conn, 'INSERT INTO sb_requests (user_id, person_skill_id, kind, body) VALUES (?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'iiss', $me, $pid, $kind, $body); mysqli_stmt_execute($s);
        sb_log($conn, $me, 'employee', $me, $ps ? (int) $ps['skill_id'] : null, $kind === 'assessment' ? 'Assessment requested' : 'Correction requested', $body);
        @notify_admins_and_managers($conn, 'SkillBank: ' . ($kind === 'assessment' ? 'assessment requested' : 'profile correction requested'), sb_person_name($conn, 'employee', $me) . ($ps ? ' — ' . $ps['skill'] : '') . '. Open RM SkillBank → Verification Centre.');
        sb_go($ps ? 'ps.php?id=' . (int) $ps['id'] : 'profile.php', 'success', 'Request sent. You will be notified of the answer.');
    }
    case 'request_answer': {
        if (!(sbc($conn, 'audit') || sbc($conn, 'assess') || sbc($conn, 'verify'))) { sb_require($conn, 'verify'); }
        $id = (int) ($_POST['id'] ?? 0);
        $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sb_requests WHERE id = $id AND status = 'Open'"));
        if (!$r) { sb_go('verify.php', 'error', 'This request was already answered.'); }
        if ((int) $r['user_id'] === $me) { sb_go('verify.php', 'error', 'Someone else must answer your own request.'); }
        $st = (string) ($_POST['status'] ?? '') === 'Rejected' ? 'Rejected' : 'Resolved';
        $resp = $txt('response', 1500);
        if ($resp === '') { sb_go('verify.php', 'error', 'Write the answer.'); }
        $now = date('Y-m-d H:i:s');
        $s = mysqli_prepare($conn, "UPDATE sb_requests SET status = ?, response = ?, decided_by = ?, decided_at = ? WHERE id = ? AND status = 'Open'");
        mysqli_stmt_bind_param($s, 'ssisi', $st, $resp, $me, $now, $id); mysqli_stmt_execute($s);
        $tkPs = (int) $r['user_id'] === 0 && $r['person_skill_id'] ? sb_person_skill($conn, (int) $r['person_skill_id']) : null; // NEW: a request from an RM Tasker (portal)
        if ($tkPs && $tkPs['person_type'] === 'tasker') { sb_log($conn, $me, 'tasker', (int) $tkPs['person_id'], (int) $tkPs['skill_id'], 'Request ' . strtolower($st), $resp); }
        else { sb_log($conn, $me, 'employee', (int) $r['user_id'], null, 'Request ' . strtolower($st), $resp);
        @notifyUser($conn, (int) $r['user_id'], 'SkillBank request ' . strtolower($st), $resp); }
        sb_go('verify.php', 'success', 'Answer sent.');
    }
    case 'open': {
        $ps = $psOr();
        [$ok, $why] = sb_can_assess($conn, $me, $ps);
        if (!$ok) { sb_go($back, 'error', $why); }
        [$ok, $msg] = sb_start_assessment($conn, $ps, $me, (int) ($_POST['assessor'] ?? 0) ?: null, $txt('note', 500));
        if ($ok) { mysqli_query($conn, "UPDATE sb_requests SET status = 'Resolved', response = 'Assessment opened', decided_by = $me, decided_at = '" . date('Y-m-d H:i:s') . "' WHERE person_skill_id = " . (int) $ps['id'] . " AND kind = 'assessment' AND status = 'Open'"); }
        sb_go('ps.php?id=' . (int) $ps['id'], $ok ? 'success' : 'error', $msg);
    }
    case 'assess': {
        $ps = $psOr();
        $ref = $file();
        [$ok, $msg] = sb_record_assessment($conn, $ps, $me, $_POST, $ref, !empty($_POST['approve_now']));
        if ($ok) { mysqli_query($conn, "UPDATE sb_requests SET status = 'Resolved', response = 'Assessed', decided_by = $me, decided_at = '" . date('Y-m-d H:i:s') . "' WHERE person_skill_id = " . (int) $ps['id'] . " AND kind = 'assessment' AND status = 'Open'"); }
        sb_go('ps.php?id=' . (int) $ps['id'], $ok ? 'success' : 'error', $msg);
    }
    case 'decide': {
        $aid = (int) ($_POST['assessment'] ?? 0);
        [$ok, $msg] = sb_decide($conn, $aid, $me, (string) ($_POST['decision'] ?? '') === 'approve', $txt('note', 1000));
        $psid = (int) (mysqli_fetch_row(mysqli_query($conn, 'SELECT person_skill_id FROM sb_assessments WHERE id = ' . $aid))[0] ?? 0);
        sb_go($psid ? 'ps.php?id=' . $psid : 'verify.php', $ok ? 'success' : 'error', $msg);
    }
    case 'proven': {
        $ps = $psOr();
        [$ok, $msg] = sb_mark_proven($conn, $ps, $me, $txt('note', 500), $file());
        sb_go('ps.php?id=' . (int) $ps['id'], $ok ? 'success' : 'error', $msg);
    }
    case 'opp_save': {
        sb_require($conn, 'recruit');
        require_once __DIR__ . '/../../includes/sb_recruit.php'; sbr_ensure($conn);
        $id = (int) ($_POST['id'] ?? 0);
        $cur = $id ? sbr_opp($conn, $id) : null;
        if ($id && !$cur) { sb_go('opportunities.php', 'error', 'Opportunity not found.'); }
        $title = $txt('title', 150); $summary = $txt('summary', 300);
        $type = in_array((string) ($_POST['type'] ?? ''), SBR_TYPES, true) ? $_POST['type'] : 'Other';
        $date = function (string $k): ?string { $d = (string) ($_POST[$k] ?? ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null; };
        $close = $date('apply_close'); $start = $date('start_date');
        $publish = !empty($_POST['publish']);
        if ($title === '' || $summary === '') { sb_go($back, 'error', 'Write the position title and the short description.'); }
        if ($close && $close < date('Y-m-d') && ($publish || ($cur && in_array($cur['status'], ['Published', 'Paused'], true)))) { sb_go($back, 'error', 'The application deadline is in the past.'); }
        $show_p = (int) !empty($_POST['show_portal']); $show_l = (int) !empty($_POST['show_learning']);
        if ($publish && !$show_p && !$show_l) { sb_go($back, 'error', 'Choose where to show it (Customer Portal and/or Learning Centre).'); }
        $dep = (int) ($_POST['department_id'] ?? 0) ?: null; $br = (int) ($_POST['branch_id'] ?? 0) ?: null; $places = (int) ($_POST['places'] ?? 0) ?: null;
        $skills = implode(',', array_unique(array_filter(array_map('intval', (array) ($_POST['skill_ids'] ?? [])))));
        $now = date('Y-m-d H:i:s');
        $v = [$title, $type, $dep, $br, $summary, $txt('description', 8000), $txt('requirements', 3000), $txt('how_to_apply', 3000), $txt('questions', 3000), $skills, $places, $close, $start, $show_p, $show_l, $now];
        if ($cur) {
            $s = mysqli_prepare($conn, 'UPDATE sb_opportunities SET title = ?, type = ?, department_id = ?, branch_id = ?, summary = ?, description = ?, requirements = ?, how_to_apply = ?, questions = ?,
                skill_ids = ?, places = ?, apply_close = ?, start_date = ?, show_portal = ?, show_learning = ?, updated_at = ? WHERE id = ?');
            $v[] = $id; mysqli_stmt_bind_param($s, 'ssiissssssissiisi', ...$v);
        } else {
            $s = mysqli_prepare($conn, 'INSERT INTO sb_opportunities (title, type, department_id, branch_id, summary, description, requirements, how_to_apply, questions, skill_ids, places, apply_close,
                start_date, show_portal, show_learning, updated_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $v[] = $me; mysqli_stmt_bind_param($s, 'ssiissssssissiisi', ...$v);
        }
        mysqli_stmt_execute($s);
        $id = $id ?: (int) mysqli_insert_id($conn);
        sb_log($conn, $me, null, null, null, $cur ? 'Opportunity edited' : 'Opportunity created', $title . ' (' . $type . ')');
        if ($publish && (!$cur || $cur['status'] === 'Draft')) {
            mysqli_query($conn, "UPDATE sb_opportunities SET status = 'Published', published_at = '$now' WHERE id = $id");
            sb_log($conn, $me, null, null, null, 'Opportunity published', $title);
            sb_go('opportunities.php', 'success', '"' . $title . '" is published' . ($show_p ? ' on the Customer Portal' : '') . ($show_p && $show_l ? ' and' : '') . ($show_l ? ' on the Learning Centre website' : '') . '.');
        }
        sb_go('opportunity_edit.php?id=' . $id, 'success', 'Saved.');
    }
    case 'opp_status': {
        sb_require($conn, 'recruit');
        require_once __DIR__ . '/../../includes/sb_recruit.php'; sbr_ensure($conn);
        $o = sbr_opp($conn, (int) ($_POST['id'] ?? 0));
        $to = (string) ($_POST['to'] ?? '');
        if (!$o || !in_array($to, SBR_OPP_MOVES[$o['status']] ?? [], true)) { sb_go('opportunities.php', 'error', 'This change is not possible.'); }
        if ($to === 'Published') {
            if ($o['apply_close'] && $o['apply_close'] < date('Y-m-d')) { sb_go('opportunity_edit.php?id=' . (int) $o['id'], 'error', 'Set a new "apply by" date first: the deadline has passed.'); }
            if (!(int) $o['show_portal'] && !(int) $o['show_learning']) { sb_go('opportunity_edit.php?id=' . (int) $o['id'], 'error', 'Choose where to show it first.'); }
        }
        $now = date('Y-m-d H:i:s');
        mysqli_query($conn, "UPDATE sb_opportunities SET status = '$to', updated_at = '$now'" . ($to === 'Published' && !$o['published_at'] ? ", published_at = '$now'" : '') . ' WHERE id = ' . (int) $o['id']);
        sb_log($conn, $me, null, null, null, 'Opportunity ' . strtolower($to), $o['title'] . ' (was ' . $o['status'] . ')');
        sb_go('opportunities.php', 'success', '"' . $o['title'] . '" is now ' . $to . '.');
    }
    case 'app_status': {
        sb_require($conn, 'recruit');
        require_once __DIR__ . '/../../includes/sb_recruit.php'; sbr_ensure($conn);
        $a = sbr_app($conn, (int) ($_POST['id'] ?? 0));
        if (!$a) { sb_go('applications.php', 'error', 'Application not found.'); }
        [$ok, $msg] = sbr_set_status($conn, $a, (string) ($_POST['to'] ?? ''), $me, $txt('note', 1500), !empty($_POST['public']));
        sb_go('application.php?id=' . (int) $a['id'], $ok ? 'success' : 'error', $msg);
    }
    case 'app_hire': {
        sb_require($conn, 'recruit');
        require_once __DIR__ . '/../../includes/sb_recruit.php'; sbr_ensure($conn);
        $a = sbr_app($conn, (int) ($_POST['id'] ?? 0));
        if (!$a) { sb_go('applications.php', 'error', 'Application not found.'); }
        [$ok, $msg] = sbr_hire($conn, $a, (int) ($_POST['user'] ?? 0), $me, $txt('note', 500));
        sb_go('application.php?id=' . (int) $a['id'], $ok ? 'success' : 'error', $msg);
    }
    case 'route_request': {
        if (!access_can('portal.edit', $conn)) { sb_go($back, 'error', 'You may not handle customer requests.'); }
        require_once __DIR__ . '/../../includes/sb_match.php';
        $rid = (int) ($_POST['request'] ?? 0); $pid = (int) ($_POST['product_id'] ?? 0);
        if (!$rid || !$pid) { header('Location: ../portal/request.php?id=' . $rid . '&error=' . urlencode('Choose the requested service.')); exit; }
        $p = sbm_route_request($conn, $rid, $pid, $me);
        header('Location: ../portal/request.php?id=' . $rid . '&success=' . urlencode($p ? 'Primary Recommended Assignee: ' . $p['name'] . ' (notified).' : 'Matched. No employee is verified for this service yet.')); exit;
    }
    case 'ref_record': {
        require_once __DIR__ . '/../../includes/sb_match.php'; sbm_ensure($conn);
        $pid = (int) ($_POST['product_id'] ?? 0);
        $p = $pid ? mysqli_fetch_assoc(mysqli_query($conn, 'SELECT id, product_name FROM products WHERE id = ' . $pid)) : null;
        if (!$p) { sb_go('referrals.php', 'error', 'Choose the service.'); }
        $cap = sbm_internal_capable($conn, $pid);
        $err = sbm_referral_error($cap ?: [['x' => 1]], $_POST); // the reason is required for every external referral recorded here
        if ($err) { sb_go('referrals.php?product=' . $pid, 'error', str_replace('Potential Missed Internal Opportunity: ', '', $err)); }
        $cid = (int) ($_POST['customer_id'] ?? 0) ?: null; $cn = $txt('customer_name', 150) ?: null;
        $rv = trim((string) ($_POST['revenue'] ?? '')) === '' ? null : max(0, (float) str_replace(',', '', (string) $_POST['revenue']));
        if ($cap) {
            $id = sbm_referral_record($conn, 'manual', null, $pid, $p['product_name'], $cid, $cn, $rv, $me, $cap, $_POST);
            sb_go('referral.php?id=' . $id, 'success', 'Recorded as a Potential Missed Internal Opportunity; your supervisor will review it.');
        }
        $id = sbm_referral_record($conn, 'manual', null, $pid, $p['product_name'], $cid, $cn, $rv, $me, [], $_POST);
        mysqli_query($conn, "UPDATE sb_referrals SET status = 'Reviewed', outcome = 'Valid External Referral', review_note = 'No employee had verified skills for this service at the time (automatic).' WHERE id = $id");
        sb_go('referrals.php', 'success', 'External referral recorded. No employee had verified skills for it, so no review is needed.');
    }
    case 'ref_review': {
        sb_require($conn, 'review');
        require_once __DIR__ . '/../../includes/sb_match.php'; sbm_ensure($conn);
        $id = (int) ($_POST['id'] ?? 0);
        $r = mysqli_fetch_assoc(mysqli_query($conn, "SELECT * FROM sb_referrals WHERE id = $id"));
        if (!$r || !in_array($r['status'], ['Awaiting review', 'Pending Further Investigation'], true)) { sb_go('referrals.php', 'error', 'This case is already concluded.'); }
        if ((int) $r['user_id'] === $me) { sb_go('referral.php?id=' . $id, 'error', 'Another supervisor reviews the cases you recorded.'); }
        $out = (string) ($_POST['outcome'] ?? ''); $note = $txt('note', 2000);
        if (!in_array($out, SBM_REFERRAL_OUTCOMES, true) || $note === '') { sb_go('referral.php?id=' . $id, 'error', 'Choose the conclusion and write the review note.'); }
        $ref = $file();
        $st = $out === 'Pending Further Investigation' ? 'Pending Further Investigation' : 'Reviewed';
        $now = date('Y-m-d H:i:s');
        $s = mysqli_prepare($conn, 'UPDATE sb_referrals SET status = ?, outcome = ?, review_note = ?, evidence_ref = COALESCE(?, evidence_ref), reviewed_by = ?, reviewed_at = ? WHERE id = ?');
        mysqli_stmt_bind_param($s, 'ssssisi', $st, $out, $note, $ref, $me, $now, $id); mysqli_stmt_execute($s);
        sb_log($conn, $me, 'employee', (int) $r['user_id'], null, 'Referral review #' . $id . ': ' . $out, $note);
        @notifyUser($conn, (int) $r['user_id'], 'Referral reviewed', 'Case #' . $id . ': ' . $out . '. RM SkillBank → External referrals.');
        sb_go('referral.php?id=' . $id, 'success', 'Review recorded: ' . $out . '.');
    }
    case 'perf_generate':
    case 'perf_generate_all': {
        sb_require($conn, 'reports');
        require_once __DIR__ . '/../../includes/sb_perf.php'; sbp_ensure($conn);
        $type = ($_POST['type'] ?? '') === 'monthly' ? 'monthly' : 'weekly';
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['start'] ?? '')) ? $_POST['start'] : date('Y-m-d');
        [$ps] = sbp_period($type, $start);
        if ($ps > date('Y-m-d')) { sb_go('performance.php?type=' . $type, 'error', 'That period has not started yet.'); }
        $ids = $do === 'perf_generate' ? [(int) ($_POST['user'] ?? 0)] : array_map('intval', array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT id FROM users WHERE is_active = 1'), MYSQLI_ASSOC), 'id'));
        $n = 0; foreach ($ids as $uid) { if ($uid && sbp_generate($conn, $uid, $type, $ps, $me)) { $n++; } }
        sb_go('performance.php?type=' . $type . '&p=' . $ps, 'success', $n . ' report(s) generated for ' . sbp_period_label($type, ...sbp_period($type, $ps)) . ($ps >= sbp_period($type, date('Y-m-d'))[0] ? ' (period still running: figures so far)' : '') . '.');
    }
    case 'perf_context': {
        sb_require($conn, 'reports');
        require_once __DIR__ . '/../../includes/sb_perf.php'; sbp_ensure($conn);
        $r = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM sb_perf_reports WHERE id = ' . (int) ($_POST['id'] ?? 0)));
        if (!$r) { sb_go('performance.php', 'error', 'Report not found.'); }
        if ((int) $r['user_id'] === $me) { sb_go('report.php?id=' . (int) $r['id'], 'error', 'Context on your own report is added by your supervisor.'); }
        $note = $txt('note', 1500); $dim = (string) ($_POST['dimension'] ?? '');
        if ($note === '') { sb_go('report.php?id=' . (int) $r['id'], 'error', 'Write the context.'); }
        $dim = isset(SBP_DIMS[$dim]) ? $dim : null; $ex = $dim ? 1 : 0; $rid = (int) $r['id'];
        $s = mysqli_prepare($conn, 'INSERT INTO sb_perf_context (report_id, user_id, dimension, exclude, note) VALUES (?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'iisis', $rid, $me, $dim, $ex, $note); mysqli_stmt_execute($s);
        sb_log($conn, $me, 'employee', (int) $r['user_id'], null, 'Supervisor context on performance report', ($dim ? 'excluded ' . SBP_DIMS[$dim] . ' — ' : '') . $note);
        $old = $r['score'];
        sbp_generate($conn, (int) $r['user_id'], $r['period_type'], $r['period_start'], $me);
        @notifyUser($conn, (int) $r['user_id'], 'Supervisor note on your performance report', sbp_period_label($r['period_type'], $r['period_start'], $r['period_end']) . ': ' . mb_strimwidth($note, 0, 120, '…'));
        sb_go('report.php?id=' . $rid, 'success', 'Context saved' . ($dim ? ' and the report recalculated (was ' . ($old ?? '—') . ').' : '.'));
    }
    case 'perf_settings': {
        sb_require($conn, 'settings');
        require_once __DIR__ . '/../../includes/sb_perf.php'; sbp_ensure($conn);
        $out = [];
        foreach ((array) ($_POST['p'] ?? []) as $p) {
            $name = mb_substr(trim((string) ($p['name'] ?? '')), 0, 40);
            if ($name === '') { continue; }
            $w = []; foreach (array_keys(SBP_DIMS) as $k) { $w[$k] = max(0, min(100, (int) ($p['w'][$k] ?? 0))); }
            if (array_sum($w) <= 0) { sb_go('perf_settings.php', 'error', 'Profile "' . $name . '" needs at least one weight above 0.'); }
            $out[$name] = ['weights' => $w, 'sales_week' => max(0, (float) ($p['sales_week'] ?? 0)), 'customers_week' => max(0, (float) ($p['customers_week'] ?? 0))];
        }
        if (!isset($out['General'])) { $out = ['General' => sbp_profiles($conn)['General'] ?? SBP_DEFAULT_PROFILES['General']] + $out; }
        $map = []; foreach ((array) ($_POST['dep'] ?? []) as $did => $pn) { if (isset($out[(string) $pn]) && $pn !== 'General') { $map[(int) $did] = (string) $pn; } }
        sb_setting_set($conn, 'perf_profiles', json_encode($out)); sb_setting_set($conn, 'perf_dept_profiles', json_encode($map));
        sb_log($conn, $me, null, null, null, 'Performance scoring settings changed', implode(', ', array_keys($out)));
        sb_go('perf_settings.php', 'success', 'Settings saved.');
    }
    case 'comp_decide': {
        sb_require($conn, 'compensation');
        require_once __DIR__ . '/../../includes/sb_perf.php'; sbp_ensure($conn);
        $uid = (int) ($_POST['user'] ?? 0);
        if ($uid === $me) { sb_go('compensation.php?user=' . $uid, 'error', 'Decisions about yourself are recorded by another manager.'); }
        $kind = $txt('kind', 30); $dec = (string) ($_POST['decision'] ?? ''); $note = $txt('note', 2000);
        if ($kind === '' || !in_array($dec, ['Approved', 'Declined', 'Deferred'], true) || $note === '') { sb_go('compensation.php?user=' . $uid, 'error', 'Choose what it is about and the decision, and write the note.'); }
        $amt = trim((string) ($_POST['amount'] ?? '')) === '' ? null : max(0, (float) str_replace(',', '', (string) $_POST['amount']));
        $eff = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['effective'] ?? '')) ? $_POST['effective'] : null;
        $e = sbp_comp_evidence($conn, $uid, max(3, (int) ($_POST['months'] ?? 6)));
        $rec = implode(' · ', $e['recommendations']); $evj = json_encode($e['evidence']);
        $s = mysqli_prepare($conn, 'INSERT INTO sb_comp_decisions (user_id, kind, recommendation, evidence, decision, amount, effective, note, decided_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        mysqli_stmt_bind_param($s, 'issssdssi', $uid, $kind, $rec, $evj, $dec, $amt, $eff, $note, $me); mysqli_stmt_execute($s);
        sb_log($conn, $me, 'employee', $uid, null, 'Management decision: ' . $kind . ' ' . strtolower($dec), ($amt !== null ? 'RWF ' . number_format($amt, 0) . ' · ' : '') . $note);
        sb_go('compensation.php?user=' . $uid, 'success', 'Decision recorded.' . ($dec === 'Approved' && $amt !== null ? ' Apply the new salary in Employees.' : ''));
    }
    case 'cert_request':
    case 'cert_recognition':
    case 'cert_competency':
    case 'cert_recommendation':
    case 'cert_edit':
    case 'cert_approve':
    case 'cert_reject':
    case 'cert_revoke':
    case 'cert_category':
    case 'cert_settings': {
        require_once __DIR__ . '/../../includes/sb_certs.php'; sbc_ensure($conn);
        if ($do === 'cert_request') {
            if (mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM doc_issues WHERE doc_type = 'recommendation' AND subject_id = $me AND status = 'Pending approval'"))) { sb_go('certificates.php', 'error', 'Your request is already being prepared.'); }
            sbc_recommendation($conn, $me, '', null, $me, 'Requested by the employee' . ($txt('note', 300) !== '' ? ': ' . $txt('note', 300) : ''));
            sb_go('certificates.php', 'success', 'Request sent. Management completes the statement and approves it; you will be notified.');
        }
        if ($do === 'cert_settings') {
            sb_require($conn, 'certificates');
            sb_setting_set($conn, 'cert_competency_auto', !empty($_POST['competency_auto']) ? '1' : '0');
            sb_setting_set($conn, 'cert_competency_approval', !empty($_POST['competency_approval']) ? '1' : '0');
            if ($txt('signatory', 120) !== '') { sb_setting_set($conn, 'cert_signatory', $txt('signatory', 120)); }
            foreach (['competency', 'recommendation', 'skill_verification', 'assessment_form'] as $tt) { if (isset($_POST['tpl_' . $tt])) { $tv = (int) $_POST['tpl_' . $tt]; if ($tv === 0 || array_key_exists($tv, sbc_templates($conn, $tt))) { sb_setting_set($conn, 'tpl_' . $tt, (string) $tv); } } } // NEW (Task 9): default template per purpose
            sb_log($conn, $me, null, null, null, 'Certificate settings changed', '');
            sb_go('cert_categories.php', 'success', 'Saved.');
        }
        if ($do === 'cert_category') {
            sb_require($conn, 'certificates');
            $id = (int) ($_POST['id'] ?? 0); $name = $txt('name', 120);
            $freq = in_array($_POST['frequency'] ?? '', ['none', 'monthly', 'yearly'], true) ? $_POST['frequency'] : 'none';
            $rule = array_key_exists((string) ($_POST['rule'] ?? ''), SBC_RULES) ? $_POST['rule'] : 'manual';
            if ($name === '') { sb_go('cert_categories.php', 'error', 'Write the category name.'); }
            if ($freq === 'none') { $rule = 'manual'; }
            if ($freq !== 'none' && $rule === 'manual') { sb_go('cert_categories.php', 'error', 'An automatic category needs a selection rule.'); }
            if ($freq === 'monthly' && $rule === 'top_year_average') { sb_go('cert_categories.php', 'error', 'The yearly-average rule is for a yearly category.'); }
            if ($freq === 'yearly' && in_array($rule, ['best_employee', 'top_month_score'], true)) { sb_go('cert_categories.php', 'error', 'Use the yearly-average rule for a yearly category.'); }
            $min = max(0, min(120, (float) ($_POST['min_score'] ?? 0))); $ap = (int) !empty($_POST['requires_approval']); $tp = (int) ($_POST['template_id'] ?? 0) ?: null; $desc = $txt('description', 300);
            $act = $id ? (int) !empty($_POST['is_active']) : 1;
            if ($id) { $st = mysqli_prepare($conn, 'UPDATE sb_award_categories SET name = ?, description = ?, frequency = ?, rule = ?, min_score = ?, requires_approval = ?, template_id = ?, is_active = ? WHERE id = ?'); mysqli_stmt_bind_param($st, 'ssssdiiii', $name, $desc, $freq, $rule, $min, $ap, $tp, $act, $id); }
            else { $st = mysqli_prepare($conn, 'INSERT INTO sb_award_categories (name, description, frequency, rule, min_score, requires_approval, template_id) VALUES (?, ?, ?, ?, ?, ?, ?)'); mysqli_stmt_bind_param($st, 'ssssdii', $name, $desc, $freq, $rule, $min, $ap, $tp); }
            mysqli_stmt_execute($st);
            sb_log($conn, $me, null, null, null, 'Award category ' . ($id ? 'edited' : 'added'), $name . ' · ' . $freq . ' · ' . $rule . ($ap ? ' · approval' : ''));
            sb_go('cert_categories.php', 'success', 'Category "' . $name . '" saved.');
        }
        if (in_array($do, ['cert_recognition', 'cert_competency', 'cert_recommendation'], true)) {
            sb_require($conn, 'certificates');
            $uid = (int) ($_POST['user'] ?? 0);
            if (!$uid || !mysqli_fetch_row(mysqli_query($conn, "SELECT 1 FROM users WHERE id = $uid AND is_active = 1"))) { sb_go('certificates.php', 'error', 'Choose the employee.'); }
            if ($do === 'cert_recognition') {
                $cat = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM sb_award_categories WHERE is_active = 1 AND id = ' . (int) ($_POST['category'] ?? 0)));
                $period = $txt('period', 40); $ach = $txt('achievement', 500);
                if (!$cat || $period === '' || $ach === '') { sb_go('certificates.php', 'error', 'Choose the award and write the period and the achievement.'); }
                $id = sbc_recognition($conn, $cat, $uid, $period, mb_substr($period, 0, 10), $ach, $txt('custom_text', 300), $me, 'manual');
                $d = de_get($conn, $id);
                sb_go('certificate.php?id=' . $id, 'success', $d['status'] === 'Issued' ? 'Issued as ' . $d['number'] . ' and delivered.' : 'Prepared; it waits for approval.');
            }
            if ($do === 'cert_competency') {
                $m = preg_match('/^\d{4}-\d{2}$/', (string) ($_POST['month'] ?? '')) ? $_POST['month'] . '-01' : date('Y-m-01', strtotime('first day of last month'));
                $id = sbc_competency($conn, $uid, $m, $me, 'manual', (int) ($_POST['tpl_competency'] ?? 0) ?: null); // CHANGED (Task 9): template chosen
                if (!$id) { sb_go('certificates.php', 'error', 'Not prepared: the employee has no verified skill (as the template selects them), or this month\'s certificate already exists.'); }
                sb_go('certificate.php?id=' . $id, 'success', 'Competency certificate prepared.');
            }
            $id = sbc_recommendation($conn, $uid, $txt('statement', 1500), (string) ($_POST['end'] ?? '') ?: null, $me, '', (int) ($_POST['tpl_recommendation'] ?? 0) ?: null); // CHANGED (Task 9)
            sb_go('certificate.php?id=' . $id, 'success', 'Recommendation prepared; complete the statement if needed, then it is approved.');
        }
        $d = de_get($conn, (int) ($_POST['id'] ?? 0));
        if (!$d || $d['subject_type'] !== 'employee') { sb_go('certificates.php', 'error', 'Document not found.'); }
        $id = (int) $d['id']; $subj = (int) $d['subject_id'];
        if ($subj === $me) { sb_go('certificate.php?id=' . $id, 'error', 'Documents about yourself are handled by someone else.'); }
        if ($do === 'cert_edit') {
            sb_require($conn, 'certificates');
            if ($d['status'] !== 'Pending approval') { sb_go('certificate.php?id=' . $id, 'error', 'An issued document cannot be changed.'); }
            $data = $d['d'];
            foreach (['achievement' => 500, 'statement' => 1500, 'custom_text' => 300] as $k => $max) { if (array_key_exists($k, $data['values']) && isset($_POST[$k])) { $data['values'][$k] = $txt($k, $max); } }
            $js = json_encode($data, JSON_UNESCAPED_UNICODE);
            $st = mysqli_prepare($conn, "UPDATE doc_issues SET data = ? WHERE id = ? AND status = 'Pending approval'"); mysqli_stmt_bind_param($st, 'si', $js, $id); mysqli_stmt_execute($st);
            de_log($conn, $id, null, $me, 'text edited', '');
            sb_go('certificate.php?id=' . $id, 'success', 'Saved.');
        }
        sb_require($conn, 'cert_approve');
        $note = $txt('note', 500);
        if ($do === 'cert_approve') {
            if ($d['doc_type'] === 'recommendation' && trim((string) ($d['d']['values']['statement'] ?? '')) === '') { sb_go('certificate.php?id=' . $id, 'error', 'Write the recommendation statement before approving.'); }
            [$ok, $msg] = de_issue($conn, $id, $me, $note);
            if ($ok) { sbc_deliver($conn, $id); sb_log($conn, $me, 'employee', $subj, null, 'Certificate approved & issued', $d['title'] . ' · ' . $msg); }
            sb_go('certificate.php?id=' . $id, $ok ? 'success' : 'error', $ok ? 'Issued as ' . $msg . ' and delivered to the employee.' : $msg);
        }
        if ($note === '') { sb_go('certificate.php?id=' . $id, 'error', 'Write the reason.'); }
        $to = $do === 'cert_reject' ? 'Rejected' : 'Revoked'; $from = $do === 'cert_reject' ? 'Pending approval' : 'Issued';
        $st = mysqli_prepare($conn, 'UPDATE doc_issues SET status = ?, note = ? WHERE id = ? AND status = ?'); mysqli_stmt_bind_param($st, 'ssis', $to, $note, $id, $from); mysqli_stmt_execute($st);
        if (mysqli_affected_rows($conn) !== 1) { sb_go('certificate.php?id=' . $id, 'error', 'This document was already decided.'); }
        de_log($conn, $id, null, $me, strtolower($to), $note);
        sb_log($conn, $me, 'employee', $subj, null, 'Certificate ' . strtolower($to), $d['title'] . ' — ' . $note);
        if ($do === 'cert_revoke' || $d['doc_type'] === 'recommendation') { @notifyUser($conn, $subj, 'Certificate ' . strtolower($to), $d['title'] . ': ' . $note); }
        sb_go('certificate.php?id=' . $id, 'success', 'Document ' . strtolower($to) . '.');
    }
    case 'evidence': {
        $ps = $psOr();
        if (!$isOwn($ps) && !$isStaff()) { sb_go($back, 'error', 'You cannot add evidence to this profile.'); }
        $kind = in_array((string) ($_POST['kind'] ?? ''), ['document', 'certificate', 'portfolio', 'reference'], true) ? $_POST['kind'] : 'document';
        $note = $txt('note', 500); $link = $txt('link', 300);
        if ($link !== '' && !preg_match('#^https?://#i', $link)) { sb_go($back, 'error', 'The link must start with http:// or https://'); }
        $ref = $file();
        if ($note === '' || (!$ref && $link === '')) { sb_go($back, 'error', 'Describe the evidence and attach a file or a link.'); }
        sb_add_evidence($conn, $ps, $me, $kind, $ref, $link ?: null, $note);
        sb_go('ps.php?id=' . (int) $ps['id'], 'success', 'Evidence added. It does not change the status; a verifier reviews it.');
    }
    }
} catch (RuntimeException $e) {
    sb_go($back, 'error', $e->getMessage());
}
sb_go($back, 'error', 'Unknown action.');