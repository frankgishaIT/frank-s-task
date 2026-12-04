<?php
/** NEW FILE: modules/delegations/tasker_photo.php — an RM Tasker's profile photograph (Task 4.2), only for staff allowed to see RM Taskers. */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/dl_suggestions.php';
dl_require($conn, 'view');
$pf = dls_profile($conn, (int) ($_GET['party'] ?? 0));
if (!$pf['photo_ref']) { http_response_code(404); exit; }
require_once __DIR__ . '/../../includes/evidence_store.php';
evidence_output($conn, $pf['photo_ref'], 'tasker-photo');