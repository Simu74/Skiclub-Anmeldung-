<?php
// Kleiner PDF-Schreiber ohne Bibliothek (für den Rennkalender): A4, Helvetica, Flächen, Linien und ein JPEG-Logo.
// Koordinaten in Millimetern, Ursprung oben links.

declare(strict_types=1);

final class MiniPdf
{
    /** Zeichenbreiten (1/1000 em) für Windows-1252, Zeichen 32–255 */
    private const W = ['R' => [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 761, 556, 556, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 556, 611, 556, 556, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 556, 500, 667, 278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611, 667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278, 556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500], 'B' => [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 761, 556, 611, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 611, 611, 611, 611, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 611, 500, 667, 278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611, 722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278, 611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556]];
    private const K = 72 / 25.4;
    public const PAGE_W = 210.0;
    public const PAGE_H = 297.0;

    private array $pages = [];
    private string $cur = '';
    private ?array $img = null;

    public function addPage(): void
    {
        if ($this->cur !== '' || $this->pages) $this->pages[] = $this->cur;
        $this->cur = ' ';
    }

    private function n(float $v): string
    {
        return rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');
    }

    private function col(array $rgb): string
    {
        return implode(' ', array_map(fn($c) => $this->n($c / 255), $rgb));
    }

    public function fill(array $rgb): void { $this->cur .= $this->col($rgb) . " rg\n"; }
    public function stroke(array $rgb): void { $this->cur .= $this->col($rgb) . " RG\n"; }
    public function lineWidth(float $mm): void { $this->cur .= $this->n($mm * self::K) . " w\n"; }

    public function rect(float $x, float $y, float $w, float $h, string $op = 'f', float $r = 0): void
    {
        $k = self::K;
        $X = $x * $k; $Y = (self::PAGE_H - $y - $h) * $k; $W = $w * $k; $H = $h * $k;
        if ($r <= 0) {
            $this->cur .= sprintf("%s %s %s %s re %s\n", $this->n($X), $this->n($Y), $this->n($W), $this->n($H), $op);
            return;
        }
        $R = min($r * $k, $W / 2, $H / 2);
        $c = $R * 0.5523;
        $p = fn(...$v) => implode(' ', array_map(fn($z) => $this->n($z), $v));
        $s = $p($X + $R, $Y) . " m\n" . $p($X + $W - $R, $Y) . " l\n"
            . $p($X + $W - $R + $c, $Y, $X + $W, $Y + $R - $c, $X + $W, $Y + $R) . " c\n"
            . $p($X + $W, $Y + $H - $R) . " l\n"
            . $p($X + $W, $Y + $H - $R + $c, $X + $W - $R + $c, $Y + $H, $X + $W - $R, $Y + $H) . " c\n"
            . $p($X + $R, $Y + $H) . " l\n"
            . $p($X + $R - $c, $Y + $H, $X, $Y + $H - $R + $c, $X, $Y + $H - $R) . " c\n"
            . $p($X, $Y + $R) . " l\n"
            . $p($X, $Y + $R - $c, $X + $R - $c, $Y, $X + $R, $Y) . " c\n";
        $this->cur .= $s . $op . "\n";
    }

    public function line(float $x1, float $y1, float $x2, float $y2): void
    {
        $k = self::K;
        $this->cur .= sprintf("%s %s m %s %s l S\n", $this->n($x1 * $k), $this->n((self::PAGE_H - $y1) * $k), $this->n($x2 * $k), $this->n((self::PAGE_H - $y2) * $k));
    }

    private static function enc(string $s): string
    {
        $s = strtr($s, ['›' => '>', '–' => '-', '—' => '-', '…' => '...', '’' => "'", '«' => '"', '»' => '"']);
        $s = preg_replace('/[^\x{0000}-\x{00FF}€]/u', '', $s) ?? '';
        $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s);
        return $out === false ? preg_replace('/[^\x20-\x7E]/', '', $s) : $out;
    }

    /** Textbreite in mm */
    public function width(string $s, string $font, float $size): float
    {
        $sum = 0;
        foreach (str_split(self::enc($s)) as $ch) {
            $o = ord($ch);
            $sum += $o >= 32 ? self::W[$font][$o - 32] : 0;
        }
        return $sum * $size / 1000 / self::K;
    }

    /** Text ab Grundlinie $y. $align: L, C (um $x zentriert) oder R (endet bei $x). $max kürzt mit «...». */
    public function text(float $x, float $y, string $s, string $font = 'R', float $size = 10, array $rgb = [16, 33, 47], string $align = 'L', float $max = 0): void
    {
        if ($max > 0 && $this->width($s, $font, $size) > $max) {
            while ($s !== '' && $this->width($s . '...', $font, $size) > $max) $s = mb_substr($s, 0, -1);
            $s = rtrim($s) . '...';
        }
        $w = $this->width($s, $font, $size);
        if ($align === 'C') $x -= $w / 2;
        if ($align === 'R') $x -= $w;
        $t = strtr(self::enc($s), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
        $this->cur .= sprintf("BT /F%d %s Tf %s rg %s %s Td (%s) Tj ET\n", $font === 'B' ? 2 : 1, $this->n($size), $this->col($rgb),
            $this->n($x * self::K), $this->n((self::PAGE_H - $y) * self::K), $t);
    }

    /** JPEG (einmal pro Dokument) an Position zeichnen */
    public function jpeg(string $data, int $pw, int $ph, float $x, float $y, float $w, float $h): void
    {
        $this->img ??= ['data' => $data, 'w' => $pw, 'h' => $ph];
        $k = self::K;
        $this->cur .= sprintf("q %s 0 0 %s %s %s cm /Im1 Do Q\n", $this->n($w * $k), $this->n($h * $k), $this->n($x * $k), $this->n((self::PAGE_H - $y - $h) * $k));
    }

    public function output(string $title = ''): string
    {
        $pages = $this->pages;
        if ($this->cur !== '') $pages[] = $this->cur;
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $res = '/Font << /F1 3 0 R /F2 4 0 R >>';
        $next = 5;
        if ($this->img) {
            $objs[5] = "<< /Type /XObject /Subtype /Image /Width {$this->img['w']} /Height {$this->img['h']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($this->img['data']) . " >>\nstream\n" . $this->img['data'] . "\nendstream";
            $res .= ' /XObject << /Im1 5 0 R >>';
            $next = 6;
        }
        $kids = [];
        foreach ($pages as $content) {
            $c = function_exists('gzcompress') ? gzcompress($content) : $content;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';
            $objs[$next + 1] = '<< /Length ' . strlen($c) . $filter . " >>\nstream\n" . $c . "\nendstream";
            $objs[$next] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << ' . $res . ' >> /Contents ' . ($next + 1) . ' 0 R >>';
            $kids[] = $next . ' 0 R';
            $next += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objs[$next] = '<< /Title (' . strtr(self::enc($title), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ') /Producer (Anmeldungsportal) >>';
        ksort($objs);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $off = [];
        foreach ($objs as $i => $o) {
            $off[$i] = strlen($out);
            $out .= "$i 0 obj\n$o\nendobj\n";
        }
        $x = strlen($out);
        $out .= "xref\n0 " . ($next + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $next; $i++) $out .= sprintf("%010d 00000 n \n", $off[$i]);
        $out .= "trailer\n<< /Size " . ($next + 1) . " /Root 1 0 R /Info $next 0 R >>\nstartxref\n$x\n%%EOF\n";
        return $out;
    }
}
