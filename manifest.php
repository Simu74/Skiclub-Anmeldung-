<?php
// Web-App-Manifest: Name und Logo, wenn der Link auf dem Home-Bildschirm abgelegt wird.

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$leiter = ($_GET['app'] ?? '') === 'leiter';
$tok = (string)($_GET['f'] ?? '');
$tok = preg_match('/^[a-f0-9]{32}$/', $tok) ? $tok : '';
header('Content-Type: application/manifest+json; charset=utf-8');
$v = rawurlencode(icon_version());
echo json_encode([
    'name'             => $config['site_name'] . ($leiter ? ' – Leiter' : ''),
    'short_name'       => app_short_name(),
    // Eltern: persönlicher Link als Start, weil die Home-Bildschirm-App auf dem iPhone eigene Cookies hat
    'start_url'        => $leiter ? 'admin/' : './' . ($tok !== '' ? '?f=' . $tok : ''),
    'scope'            => './',
    'display'          => 'standalone',
    'background_color' => '#EEF3F7',
    'theme_color'      => '#1A5E92',
    'icons'            => [
        ['src' => "icon.php?s=192&v=$v", 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => "icon.php?s=512&v=$v", 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => "icon.php?s=512&v=$v", 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
