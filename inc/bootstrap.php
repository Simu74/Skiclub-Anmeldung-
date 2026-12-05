<?php
// Gemeinsamer Start für alle Seiten: Konfiguration, Datenbank, Session, Hilfsfunktionen.

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

$config = [
    'site_name' => 'Anmeldungsportal JO SCGK',
    'data_dir'  => APP_ROOT . '/data',
    'base_url'  => '',          // leer = automatisch erkennen
    'timezone'  => 'Europe/Zurich',
];
if (is_file(APP_ROOT . '/config.php')) {
    $config = array_merge($config, require APP_ROOT . '/config.php');
}
// Alter Name aus einer früheren config.php: neuen Namen verwenden
if ($config['site_name'] === 'Skiklub Nachwuchs') {
    $config['site_name'] = 'Anmeldungsportal JO SCGK';
}
date_default_timezone_set($config['timezone']);

require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/groups.php';
require __DIR__ . '/workflow.php';
require __DIR__ . '/fields.php';
require __DIR__ . '/whatsapp.php';
require __DIR__ . '/webpush.php';
require __DIR__ . '/planfilter.php';
require __DIR__ . '/rennkalender.php';
require __DIR__ . '/meldeformular.php';
require __DIR__ . '/install.php';
require __DIR__ . '/qr.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

// Zeitgesteuerte Aufgaben (Erinnerungen, Präsenzliste) auch ohne Cron: nach der Seite, höchstens alle 10 Minuten
if (PHP_SAPI !== 'cli' && !defined('NO_AUTO_TASKS')) {
    register_shutdown_function(function (): void {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            run_due_tasks();
        } catch (Throwable $e) {
            error_log('Aufgaben: ' . $e->getMessage());
        }
    });
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
