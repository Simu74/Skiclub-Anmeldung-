<?php
// Symbol für den Home-Bildschirm (iPhone/Android) und den Browser-Tab, pro Rolle (?r=eltern|leiter|hauptleiter|admin).
// Reihenfolge: eigenes Logo der Rolle (data/logo-<rolle>.png) → Klub-Logo (data/logo.png) bzw. assets/icon.png
// mit farbigem Rollen-Band unten (assets/badge-<rolle>.png, abschaltbar unter Einstellungen).

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$size = (int)($_GET['s'] ?? 192);
$size = in_array($size, [32, 180, 192, 512], true) ? $size : 192;
$role = (string)($_GET['r'] ?? '');
$role = isset(APP_ROLES[$role]) ? $role : '';
$own = $role !== '' ? role_logo_file($role) : '';
$src = is_file($own) ? $own : (is_file($config['data_dir'] . '/logo.png') ? $config['data_dir'] . '/logo.png' : __DIR__ . '/assets/icon.png');
$badge = $role !== '' && !is_file($own) && setting('role_badges', '1') === '1' ? __DIR__ . '/assets/badge-' . $role . '.png' : '';

header('Content-Type: image/png');
header('Cache-Control: public, max-age=86400');
if (!function_exists('imagecreatefrompng') || !($img = @imagecreatefrompng($src))) {
    readfile($src);
    exit;
}
// Quadratisch auf weissem Grund (iOS zeigt Transparenz schwarz), Logo zentriert mit etwas Rand
$out = imagecreatetruecolor($size, $size);
imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
$w = imagesx($img);
$h = imagesy($img);
$full = $src === __DIR__ . '/assets/icon.png' || ($w === $h && $w >= 512);
$bandH = $badge ? (int)round($size * 124 / 512) : 0;
$pad = $full ? 0 : (int)round($size * 0.08);
$box = $size - 2 * $pad;
$boxH = $full ? $box : $box - $bandH;
$scale = min($box / $w, $boxH / $h);
$dw = (int)round($w * $scale);
$dh = (int)round($h * $scale);
imagecopyresampled($out, $img, (int)(($size - $dw) / 2), (int)(($size - $bandH - $dh) / 2 + ($full ? $bandH / 2 : 0)), 0, 0, $dw, $dh, $w, $h);
if ($badge && ($b = @imagecreatefrompng($badge))) {
    imagecopyresampled($out, $b, 0, $size - $bandH, 0, 0, $size, $bandH, imagesx($b), imagesy($b));
}
imagepng($out);
