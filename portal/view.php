<?php
/**
 * NEW FILE: portal/view.php — shows one of the customer's PDF documents INSIDE the portal, readable on any device
 * (Task 6, spec 19), with Open and Download buttons. Used for proformas and Learning Centre transcripts / certificates.
 * Only fixed document kinds are accepted and the address of the PDF is built here; the PDF file itself still checks that
 * the document belongs to the signed-in customer (proforma_pdf.php, learning_doc.php), so nothing else can be opened.
 */
require __DIR__ . '/portal_start.php';
require_once __DIR__ . '/../includes/portal_pdf_viewer.php';
$kind = (string) ($_GET['doc'] ?? '');
$src = null; $dl = null; $title = ''; $back = ['index.php', 'Home'];
if ($kind === 'proforma' && preg_match('/^PF-?\d{1,9}$/i', (string) ($_GET['id'] ?? ''))) {
    $ref = strtoupper((string) $_GET['id']);
    $src = 'proforma_pdf.php?id=' . rawurlencode($ref); $dl = $src . '&download=1';
    $title = 'Proforma ' . $ref; $back = ['history.php', 'My invoices'];
} elseif ($kind === 'transcript' && ctype_digit((string) ($_GET['enrollment'] ?? ''))) {
    $src = 'learning_doc.php?type=transcript&enrollment=' . (int) $_GET['enrollment'];
    $title = 'Transcript'; $back = ['learning.php?tab=learning', 'My learning'];
} elseif ($kind === 'admission' && preg_match('/^[A-Za-z0-9-]{3,30}$/', (string) ($_GET['app'] ?? ''))) {
    // NEW (spec 20, Task 2): the admission letter opens in the viewer, like the other Learning Centre documents
    $src = 'learning_doc.php?type=admission&app=' . rawurlencode((string) $_GET['app']);
    $title = 'Admission letter'; $back = ['learning.php', 'My applications'];
} elseif ($kind === 'certificate' && ctype_digit((string) ($_GET['id'] ?? ''))) {
    $src = 'learning_doc.php?type=certificate&id=' . (int) $_GET['id'];
    $title = 'Certificate'; $back = ['learning.php?tab=learning', 'My learning'];
}
if ($src === null) { header('Location: index.php'); exit; }
portal_header($title, $me);
?>
<a href="<?= portal_e($back[0]); ?>" class="small text-decoration-none">&larr; <?= portal_e($back[1]); ?></a>
<h1 class="p-title mb-2 mt-1"><?= portal_e($title); ?></h1>
<?= portal_pdf_viewer($src, $title, $src, $dl); // Learning Centre documents: Open (the browser saves it from there) ?>
<?php portal_footer();