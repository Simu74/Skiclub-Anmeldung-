<?php
// Symbol für den Home-Bildschirm (iPhone/Android) und den Browser-Tab.
// Hat der Admin ein Klub-Logo hochgeladen (data/logo.png), wird dieses verwendet, sonst assets/icon.png.

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$size = (int)($_GET['s'] ?? 192);
$size = in_array($size, [32, 180, 192, 512], true) ? $size : 192;
$src = is_file($config['data_dir'] . '/logo.png') ? $config['data_dir'] . '/logo.png' : __DIR__ . '/assets/icon.png';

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
$pad = $src === __DIR__ . '/assets/icon.png' ? 0 : (int)round($size * 0.08);
$box = $size - 2 * $pad;
$scale = min($box / $w, $box / $h);
$dw = (int)round($w * $scale);
$dh = (int)round($h * $scale);
imagecopyresampled($out, $img, (int)(($size - $dw) / 2), (int)(($size - $dh) / 2), 0, 0, $dw, $dh, $w, $h);
imagepng($out);
