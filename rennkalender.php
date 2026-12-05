<?php
// Rennkalender als Datei: ?pdf=1 (A4 mit Klub-Logo) oder ?ics=1 (für den Handy-Kalender).
// Zugriff für Eltern (persönlicher Link/Cookie) und angemeldete Leiter.

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$token = (string)($_GET['f'] ?? $_COOKIE['familie'] ?? '');
$parent = $token !== '' ? parent_by_token($token) : null;
if (!$parent && !current_leader()) {
    http_response_code(403);
    exit('Bitte die Seite über Ihren persönlichen Link öffnen.');
}
$kids = [];
if ($parent) {
    $st = db()->prepare('SELECT * FROM kids WHERE family_id = ? AND active = 1 ORDER BY birth_year');
    $st->execute([$parent['family_id']]);
    $kids = $st->fetchAll();
}
$races = race_calendar();
$name = 'Rennkalender-' . str_replace('/', '-', season_label());

if (isset($_GET['ics'])) {
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '.ics"');
    echo race_calendar_ics($races);
    exit;
}
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $name . '.pdf"');
header('Cache-Control: private, no-store');
echo race_calendar_pdf($races, $kids);
