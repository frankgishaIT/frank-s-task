<?php
/**
 * NEW FILE: includes/product_images.php — RM OFFERINGS PRODUCT IMAGES (one main image per product or service), reusable everywhere.
 *
 * Upload with the MY MOTIVE image kit (guideline 1:1, 1000×1000 px recommended, JPG / PNG / WebP, 2 MB; the browser shows the crop
 * preview and the server crops / resizes again), then a REVIEW step: the new image waits as "pending" and is shown in the real
 * interface frames (main view, product card, Dashboard rotating card, small thumbnail) until the person confirms or discards it.
 * Images are stored in the database (evidence store). History of changes is kept.
 *
 * Display rules: product images appear in presentation views (product page, Dashboard rotating cards). They are NOT added to
 * invoices, receipts or ordinary business documents, nor to administrative tables.
 */
require_once __DIR__ . '/evidence_store.php';

function pi_ensure(mysqli $conn): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS product_images (product_id INT(11) NOT NULL, image_ref VARCHAR(40) NULL, pending_ref VARCHAR(40) NULL, updated_by INT(11) NULL, updated_at DATETIME NULL,
            pending_by INT(11) NULL, pending_at DATETIME NULL, PRIMARY KEY (product_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        mysqli_query($conn, 'CREATE TABLE IF NOT EXISTS product_image_log (id INT(11) NOT NULL AUTO_INCREMENT, product_id INT(11) NOT NULL, action VARCHAR(20) NOT NULL, ref VARCHAR(40) NULL, user_id INT(11) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY p (product_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (Throwable $e) { error_log('pi_ensure: ' . $e->getMessage()); }
}

/** Current image references of all products (cached for the request). */
function pi_all(mysqli $conn): array
{
    static $all = null;
    if ($all !== null) { return $all; }
    pi_ensure($conn);
    $all = [];
    try { foreach (mysqli_fetch_all(mysqli_query($conn, 'SELECT product_id, image_ref FROM product_images WHERE image_ref IS NOT NULL'), MYSQLI_ASSOC) as $r) { $all[(int) $r['product_id']] = $r['image_ref']; } } catch (Throwable $e) { }
    return $all;
}

function pi_row(mysqli $conn, int $pid): ?array { pi_ensure($conn); return mysqli_fetch_assoc(mysqli_query($conn, 'SELECT * FROM product_images WHERE product_id = ' . $pid)) ?: null; }

/** URL of a product's image ('' when it has none). $base = the application's base URL path (e.g. "/rm_os" or ""). */
function pi_url(mysqli $conn, int $pid, string $base, bool $pending = false): string
{
    $ref = $pending ? (pi_row($conn, $pid)['pending_ref'] ?? null) : (pi_all($conn)[$pid] ?? null);
    return $ref ? $base . '/modules/products/image_file.php?id=' . $pid . ($pending ? '&pending=1' : '') . '&v=' . substr(md5($ref), 0, 8) : '';
}

function pi_log(mysqli $conn, int $pid, string $action, ?string $ref, ?int $actor): void
{
    try { $s = mysqli_prepare($conn, 'INSERT INTO product_image_log (product_id, action, ref, user_id) VALUES (?, ?, ?, ?)'); mysqli_stmt_bind_param($s, 'issi', $pid, $action, $ref, $actor); mysqli_stmt_execute($s); } catch (Throwable $e) { }
}