<?php
// Web-App-Manifest: Name und Logo, wenn der Link auf dem Home-Bildschirm abgelegt wird.

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$role = (string)($_GET['app'] ?? 'eltern');
$role = isset(APP_ROLES[$role]) ? $role : 'eltern';
$leiter = $role !== 'eltern';
$tok = (string)($_GET['f'] ?? '');
$tok = preg_match('/^[a-f0-9]{32}$/', $tok) ? $tok : '';
header('Content-Type: application/manifest+json; charset=utf-8');
$v = rawurlencode(icon_version($role));
$m = [
    'name'             => $config['site_name'] . ($leiter ? ' – ' . APP_ROLES[$role]['label'] : ''),
    'short_name'       => app_short_name($role),
    // Eltern: persönlicher Link als Start, weil die Home-Bildschirm-App auf dem iPhone eigene Cookies hat
    'start_url'        => $leiter ? 'admin/' : './' . ($tok !== '' ? '?f=' . $tok : ''),
    'scope'            => './',
    'display'          => 'standalone',
    'background_color' => '#EEF3F7',
    'theme_color'      => '#1A5E92',
    'icons'            => [
        ['src' => "icon.php?s=192&r=$role&v=$v", 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => "icon.php?s=512&r=$role&v=$v", 'sizes' => '512x512', 'type' => 'image/png'],
    ],
];
// Hauptleiter/Admin: eigene App-Kennung (Android), Eltern und Leiter behalten die bisherige
if (in_array($role, ['hauptleiter', 'admin'], true)) $m['id'] = './?app=' . $role;
echo json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
