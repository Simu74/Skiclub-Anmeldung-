<?php
// Anleitung als PDF für eine Rolle (Link unten auf jeder Seite). Die PDFs zeigen nur Testdaten.
declare(strict_types=1);
define('NO_AUTO_TASKS', true);
require __DIR__ . '/inc/bootstrap.php';

$r = (string)($_GET['r'] ?? '');
$file = isset(GUIDE_FILES[$r]) ? APP_ROOT . '/assets/anleitung/' . GUIDE_FILES[$r] : '';
if ($file === '' || !is_file($file)) {
    http_response_code(404);
    exit('Anleitung nicht gefunden.');
}
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . GUIDE_FILES[$r] . '"');
header('Content-Length: ' . filesize($file));
header('Cache-Control: public, max-age=3600');
readfile($file);
