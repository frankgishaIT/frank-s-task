<?php
/** NEW FILE: modules/delegations/declaration.php — PDF of a Task Completion Declaration (Task 3.2), for staff allowed to see delegations. */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/dl_agreements.php';
dl_require($conn, 'view');
dla_ensure($conn);
$x = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM dl_declarations WHERE id = ' . (int) ($_GET['id'] ?? 0)));
if (!$x) { http_response_code(404); exit('Declaration not found.'); }
dl_audit($conn, 'declaration', (int) $x['id'], 'opened', $x['number'] . ' (' . dl_ref((int) $x['delegation_id']) . ')');
dla_decl_pdf($conn, $x, !isset($_GET['view']));