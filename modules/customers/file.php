<?php
/**
 * NEW FILE: modules/customers/file.php — a customer's passport copy (Task 6).
 * Only staff with "Customers: See ID numbers and passport copies" (customers.identity); every opening is logged.
 */
require '../../config/db.php';
require_once '../../includes/access_control.php';
require_once '../../includes/customer_profile.php';
require_role(['Admin', 'Manager', 'Employee']);
cp_ensure($conn);
if (!access_can('customers.identity', $conn)) { http_response_code(403); exit('You are not allowed to see identification documents.'); }
$id = (int) ($_GET['id'] ?? 0);
$r = mysqli_fetch_row(mysqli_query($conn, 'SELECT passport_file FROM customers WHERE id = ' . $id));
if (!$r || !$r[0]) { http_response_code(404); exit('No passport copy on file.'); }
access_log($conn, (int) ($_SESSION['user_id'] ?? 0) ?: null, null, null, 'customer_id_document', 'Opened the passport copy of customer #' . $id);
header('Cache-Control: private, no-store');
evidence_output($conn, $r[0], 'customer-' . $id . '-passport');