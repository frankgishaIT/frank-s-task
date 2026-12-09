<?php
/** NEW FILE: modules/customers/photo.php — a customer's photograph (Task 6), for signed-in staff (customers.view). */
require '../../config/db.php';
require_once '../../includes/customer_profile.php';
require_role(['Admin', 'Manager', 'Employee']);
cp_ensure($conn);
$id = (int) ($_GET['id'] ?? 0);
$r = mysqli_fetch_row(mysqli_query($conn, 'SELECT photo FROM customers WHERE id = ' . $id));
if (!$r || !$r[0]) { http_response_code(404); exit; }
header('Cache-Control: private, max-age=3600');
evidence_output($conn, $r[0], 'customer-' . $id . '-photo');