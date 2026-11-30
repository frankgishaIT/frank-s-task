<?php
/** NEW FILE: modules/products/image_file.php — serves a product's image to signed-in staff (?pending=1: the image waiting for review, editors only). */
require '../../config/db.php';
require_once __DIR__ . '/../../includes/access_control.php';
require_once __DIR__ . '/../../includes/product_images.php';
require_role(['Admin', 'Manager', 'Employee']);
$pid = (int) ($_GET['id'] ?? 0);
$row = $pid ? pi_row($conn, $pid) : null;
$pending = !empty($_GET['pending']);
if ($pending && !access_can('products.edit', $conn)) { http_response_code(403); exit; }
$ref = $row ? ($pending ? $row['pending_ref'] : $row['image_ref']) : null;
if (!$ref) { http_response_code(404); exit; }
header('Cache-Control: private, max-age=' . ($pending ? 0 : 604800));
evidence_output($conn, $ref, 'product-' . $pid);