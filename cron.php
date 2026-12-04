<?php
// Geplante Aufgabe (Cron), z.B. bei alwaysdata alle 15 Minuten aufrufen:
//   https://anmeldung.alwaysdata.net/cron.php?key=<Schlüssel aus «Einstellungen»>
// Sendet fällige E-Mail-Erinnerungen und Präsenzlisten.

declare(strict_types=1);
define('NO_AUTO_TASKS', true);
require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
$key = cron_key();
if (PHP_SAPI !== 'cli' && !hash_equals($key, (string)($_GET['key'] ?? ''))) {
    http_response_code(403);
    exit("Falscher Schlüssel\n");
}
$log = run_due_tasks(true);
set_setting('cron_last_run', date('Y-m-d H:i:s'));
echo date('Y-m-d H:i') . " OK\n" . ($log ? implode("\n", $log) . "\n" : "Nichts fällig.\n");
