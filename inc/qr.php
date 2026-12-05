<?php
// Kleiner QR-Code-Erzeuger (Byte-Modus, Fehlerkorrektur M, Version 1–10, bis 213 Zeichen),
// ohne Zusatzbibliothek. Liefert eine Matrix oder direkt ein SVG.

declare(strict_types=1);

/** [Fehlerkorrektur-Bytes pro Block, [Datenbytes je Block …]] für Stufe M */
const QR_BLOCKS_M = [
    1 => [10, [16]], 2 => [16, [28]], 3 => [26, [44]], 4 => [18, [32, 32]], 5 => [24, [43, 43]],
    6 => [16, [27, 27, 27, 27]], 7 => [18, [31, 31, 31, 31]], 8 => [22, [38, 38, 39, 39]],
    9 => [22, [36, 36, 36, 37, 37]], 10 => [26, [43, 43, 43, 43, 44]],
];
const QR_ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
    7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

/** Reed-Solomon-Fehlerkorrektur über GF(256) */
function qr_rs(array $data, int $n): array
{
    static $exp = null, $log = null;
    if ($exp === null) {
        $exp = array_fill(0, 512, 0); $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x; $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) { $x ^= 0x11D; }
        }
        for ($i = 255; $i < 512; $i++) { $exp[$i] = $exp[$i - 255]; }
    }
    $mul = fn(int $a, int $b): int => ($a && $b) ? $exp[$log[$a] + $log[$b]] : 0;
    $gen = [1];
    for ($i = 0; $i < $n; $i++) {
        $next = array_fill(0, count($gen) + 1, 0);
        foreach ($gen as $j => $g) {
            $next[$j] ^= $g;
            $next[$j + 1] ^= $mul($g, $exp[$i]);
        }
        $gen = $next;
    }
    $rem = array_fill(0, $n, 0);
    foreach ($data as $d) {
        $f = $d ^ array_shift($rem);
        $rem[] = 0;
        for ($j = 0; $j < $n; $j++) { $rem[$j] ^= $mul($gen[$j + 1], $f); }
    }
    return $rem;
}

function qr_bch(int $value, int $poly, int $bits): int
{
    $deg = strlen(decbin($poly)) - 1;
    $v = $value << $deg;
    while (strlen(decbin($v)) - 1 >= $deg && $v) {
        $v ^= $poly << (strlen(decbin($v)) - 1 - $deg);
    }
    return ($value << $deg) | $v;
}

/** QR-Matrix (true = dunkel) für den Text, oder null wenn zu lang */
function qr_matrix(string $text): ?array
{
    $len = strlen($text);
    $ver = 0;
    foreach (QR_BLOCKS_M as $v => [$ec, $blocks]) {
        $cap = array_sum($blocks) - ($v < 10 ? 2 : 3);
        if ($len <= $cap) { $ver = $v; break; }
    }
    if (!$ver) { return null; }
    [$ecLen, $blocks] = QR_BLOCKS_M[$ver];
    $total = array_sum($blocks);

    // Bitstrom: Modus 0100, Länge, Daten, Abschluss, Füllbytes
    $bits = '0100' . str_pad(decbin($len), $ver < 10 ? 8 : 16, '0', STR_PAD_LEFT);
    for ($i = 0; $i < $len; $i++) { $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT); }
    $bits .= str_repeat('0', min(4, $total * 8 - strlen($bits)));
    $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
    $data = array_map('bindec', str_split($bits, 8));
    for ($p = 0; count($data) < $total; $p++) { $data[] = $p % 2 ? 0x11 : 0xEC; }

    // Blöcke, Fehlerkorrektur, verschränken
    $dBlocks = []; $eBlocks = []; $o = 0;
    foreach ($blocks as $bl) {
        $d = array_slice($data, $o, $bl); $o += $bl;
        $dBlocks[] = $d; $eBlocks[] = qr_rs($d, $ecLen);
    }
    $cw = [];
    for ($i = 0; $i < max($blocks); $i++) { foreach ($dBlocks as $d) { if (isset($d[$i])) { $cw[] = $d[$i]; } } }
    for ($i = 0; $i < $ecLen; $i++) { foreach ($eBlocks as $e) { $cw[] = $e[$i]; } }

    $size = $ver * 4 + 17;
    $m = array_fill(0, $size, array_fill(0, $size, false));
    $fn = array_fill(0, $size, array_fill(0, $size, false)); // Funktionsmuster
    $set = function (int $r, int $c, bool $dark) use (&$m, &$fn): void { $m[$r][$c] = $dark; $fn[$r][$c] = true; };

    foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$r0, $c0]) {
        for ($r = -1; $r <= 7; $r++) {
            for ($c = -1; $c <= 7; $c++) {
                $rr = $r0 + $r; $cc = $c0 + $c;
                if ($rr < 0 || $cc < 0 || $rr >= $size || $cc >= $size) { continue; }
                $in = $r >= 0 && $r <= 6 && $c >= 0 && $c <= 6;
                $dark = $in && ($r === 0 || $r === 6 || $c === 0 || $c === 6 || ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4));
                $set($rr, $cc, $dark);
            }
        }
    }
    for ($i = 8; $i < $size - 8; $i++) { $set(6, $i, $i % 2 === 0); $set($i, 6, $i % 2 === 0); }
    $al = QR_ALIGN[$ver];
    $last = count($al) - 1;
    foreach ($al as $i => $ar) {
        foreach ($al as $j => $ac) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) { continue; } // Ecken mit Suchmustern
            for ($r = -2; $r <= 2; $r++) {
                for ($c = -2; $c <= 2; $c++) { $set($ar + $r, $ac + $c, max(abs($r), abs($c)) !== 1); }
            }
        }
    }
    $set($size - 8, 8, true); // dunkles Modul
    // Format- und Versionsbereiche reservieren
    for ($i = 0; $i < 9; $i++) {
        if (!$fn[8][$i]) { $set(8, $i, false); }
        if (!$fn[$i][8]) { $set($i, 8, false); }
    }
    for ($i = 0; $i < 8; $i++) { $set(8, $size - 1 - $i, false); $set($size - 1 - $i, 8, false); }
    $set($size - 8, 8, true);
    if ($ver >= 7) {
        $vi = qr_bch($ver, 0x1F25, 12);
        for ($i = 0; $i < 18; $i++) {
            $b = (($vi >> $i) & 1) === 1;
            $set(intdiv($i, 3), $size - 11 + $i % 3, $b);
            $set($size - 11 + $i % 3, intdiv($i, 3), $b);
        }
    }

    // Daten im Zickzack platzieren
    $bitArr = [];
    foreach ($cw as $b) { for ($i = 7; $i >= 0; $i--) { $bitArr[] = (($b >> $i) & 1) === 1; } }
    $k = 0; $up = true;
    for ($c = $size - 1; $c > 0; $c -= 2) {
        if ($c === 6) { $c--; }
        for ($i = 0; $i < $size; $i++) {
            $r = $up ? $size - 1 - $i : $i;
            for ($d = 0; $d < 2; $d++) {
                $cc = $c - $d;
                if ($fn[$r][$cc]) { continue; }
                $m[$r][$cc] = $bitArr[$k] ?? false;
                $k++;
            }
        }
        $up = !$up;
    }

    // Beste Maske wählen
    $masks = [
        fn($r, $c) => ($r + $c) % 2 === 0, fn($r, $c) => $r % 2 === 0, fn($r, $c) => $c % 3 === 0,
        fn($r, $c) => ($r + $c) % 3 === 0, fn($r, $c) => (intdiv($r, 2) + intdiv($c, 3)) % 2 === 0,
        fn($r, $c) => ($r * $c) % 2 + ($r * $c) % 3 === 0, fn($r, $c) => (($r * $c) % 2 + ($r * $c) % 3) % 2 === 0,
        fn($r, $c) => (($r + $c) % 2 + ($r * $c) % 3) % 2 === 0,
    ];
    $best = null; $bestScore = PHP_INT_MAX;
    foreach ($masks as $mi => $mf) {
        $t = $m;
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) { if (!$fn[$r][$c] && $mf($r, $c)) { $t[$r][$c] = !$t[$r][$c]; } }
        }
        $fmt = qr_bch((0 << 3) | $mi, 0x537, 10) ^ 0x5412; // Stufe M = 00
        for ($i = 0; $i < 15; $i++) {
            $b = (($fmt >> $i) & 1) === 1;
            // erste Kopie (oben links)
            if ($i < 6) { $t[$i][8] = $b; } elseif ($i < 8) { $t[$i + 1][8] = $b; } else { $t[8][$i === 8 ? 7 : 14 - $i] = $b; }
            // zweite Kopie
            if ($i < 8) { $t[8][$size - 1 - $i] = $b; } else { $t[$size - 15 + $i][8] = $b; }
        }
        $t[$size - 8][8] = true;
        $score = qr_penalty($t, $size);
        if ($score < $bestScore) { $bestScore = $score; $best = $t; }
    }
    return $best;
}

function qr_penalty(array $t, int $n): int
{
    $s = 0; $dark = 0;
    for ($a = 0; $a < 2; $a++) {
        for ($i = 0; $i < $n; $i++) {
            $run = 1; $line = '';
            for ($j = 0; $j < $n; $j++) {
                $v = $a ? $t[$j][$i] : $t[$i][$j];
                $line .= $v ? '1' : '0';
                if ($j > 0) {
                    $p = $a ? $t[$j - 1][$i] : $t[$i][$j - 1];
                    if ($v === $p) { $run++; } else { if ($run >= 5) { $s += $run - 2; } $run = 1; }
                }
            }
            if ($run >= 5) { $s += $run - 2; }
            $s += 40 * (substr_count($line, '10111010000') + substr_count($line, '00001011101'));
        }
    }
    for ($r = 0; $r < $n; $r++) {
        for ($c = 0; $c < $n; $c++) {
            if ($t[$r][$c]) { $dark++; }
            if ($r < $n - 1 && $c < $n - 1 && $t[$r][$c] === $t[$r + 1][$c] && $t[$r][$c] === $t[$r][$c + 1] && $t[$r][$c] === $t[$r + 1][$c + 1]) { $s += 3; }
        }
    }
    return $s + intdiv(abs($dark * 20 - $n * $n * 10), $n * $n) * 10;
}

/** QR-Code als SVG (skaliert auf 100 % der Breite des Elternelements) */
function qr_svg(string $text, string $label = 'QR-Code'): string
{
    $m = qr_matrix($text);
    if ($m === null) { return ''; }
    $n = count($m); $q = 4; $w = $n + 2 * $q;
    $path = '';
    foreach ($m as $r => $row) {
        foreach ($row as $c => $dark) { if ($dark) { $path .= 'M' . ($c + $q) . ',' . ($r + $q) . 'h1v1h-1z'; } }
    }
    return '<svg class="qr" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $w . '" shape-rendering="crispEdges" role="img" aria-label="' . e($label) . '">'
        . '<rect width="' . $w . '" height="' . $w . '" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
}
