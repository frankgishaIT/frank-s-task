<?php
/** NEW FILE: modules/service_queue/qr.php — QR code (PNG) of the public ticket link, one per source, to print or share. */
require __DIR__ . '/common.php';
require_once __DIR__ . '/../../includes/lc_qr.php';
$src = isset(SQ_SRC_CODES[$_GET['src'] ?? '']) ? $_GET['src'] : 'qr';
$url = sq_public_url($src, (int) ($_GET['b'] ?? 0));
header('Content-Type: image/png');
header('Cache-Control: private, max-age=300');
if (!empty($_GET['download'])) { header('Content-Disposition: attachment; filename="rm-service-queue-' . $src . '.png"'); }
echo lc_qr_png($url, max(4, min(16, (int) ($_GET['scale'] ?? 8))), 4);