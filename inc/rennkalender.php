<?php
// Rennkalender: alle erfassten Rennen der Saison, für Eltern als Übersicht, als PDF (mit Klub-Logo)
// und als Kalenderdatei (.ics).

declare(strict_types=1);

/** «2026/27» für das Saisonjahr 2027 */
function season_label(?int $year = null): string
{
    $y = $year ?? season_year();
    return ($y - 1) . '/' . substr((string)$y, -2);
}

/** Alle Rennen der Saison (auch Entwürfe = «Anmeldung folgt»), nach Datum. */
function race_calendar(?int $season = null): array
{
    $y = $season ?? season_year();
    $st = db()->prepare("SELECT e.* FROM events e LEFT JOIN event_categories c ON c.id = e.category_id
        WHERE (c.kind = 'race' OR (c.id IS NULL AND e.type = 'race')) AND e.date BETWEEN ? AND ?
        ORDER BY e.date, e.time_text");
    $st->execute([($y - 1) . '-07-01', $y . '-06-30']);
    return $st->fetchAll();
}

/** Status pro Rennen für die Anzeige: [Text, CSS-Klasse] */
function race_state(array $ev): array
{
    if ($ev['status'] === 'cancelled') return ['Abgesagt', 'cancelled'];
    if ($ev['date'] < date('Y-m-d')) return ['Vorbei', 'past'];
    if ($ev['status'] === 'draft') return ['Anmeldung folgt', 'draft'];
    if (deadline_passed($ev)) return ['Anmeldeschluss vorbei', 'closed'];
    return ['Anmeldung bis ' . fmt_deadline($ev['deadline']), 'open'];
}

/** Kurzform Wochentag und Monat für die Datums-Kachel */
function race_date_parts(string $date): array
{
    $t = strtotime($date);
    return [['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int)date('w', $t)], date('j', $t), mb_substr(MONTHS[(int)date('n', $t)], 0, 3)];
}

/** Klub-Logo als JPEG auf weissem Grund für das PDF: [Daten, Breite, Höhe] oder null */
function race_logo_jpeg(): ?array
{
    global $config;
    $src = is_file($config['data_dir'] . '/logo.png') ? $config['data_dir'] . '/logo.png' : APP_ROOT . '/assets/icon.png';
    if (!function_exists('imagecreatefrompng') || !function_exists('imagejpeg') || !($img = @imagecreatefrompng($src))) {
        return null;
    }
    $w = imagesx($img);
    $h = imagesy($img);
    $scale = min(1, 400 / max($w, $h));
    $dw = max(1, (int)round($w * $scale));
    $dh = max(1, (int)round($h * $scale));
    $out = imagecreatetruecolor($dw, $dh);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
    imagecopyresampled($out, $img, 0, 0, 0, 0, $dw, $dh, $w, $h);
    ob_start();
    imagejpeg($out, null, 90);
    return [(string)ob_get_clean(), $dw, $dh];
}

/**
 * Rennkalender als PDF (A4). $kids: Kinder der Familie (für «Kategorien eurer Kinder»), leer für die allgemeine Version.
 */
function race_calendar_pdf(array $races, array $kids = []): string
{
    global $config;
    require_once __DIR__ . '/pdf.php';
    $accent = [26, 94, 146];
    $accentSoft = [226, 238, 248];
    $flag = [200, 38, 27];
    $flagSoft = [251, 231, 229];
    $ink = [16, 33, 47];
    $muted = [90, 107, 122];
    $line = [213, 223, 232];

    $pdf = new MiniPdf();
    $logo = race_logo_jpeg();
    $pageNo = 0;
    $footer = function () use ($pdf, $muted, &$pageNo) {
        $pdf->stroke([213, 223, 232]);
        $pdf->lineWidth(0.3);
        $pdf->line(15, 282, 195, 282);
        $host = parse_url(base_url(), PHP_URL_HOST) ?: '';
        $pdf->text(15, 288, 'Stand ' . date('d.m.Y') . ($host !== '' ? ' · Anmeldung: ' . $host : '') . ' · Änderungen vorbehalten', 'R', 8, $muted);
        $pdf->text(195, 288, 'Seite ' . $pageNo, 'R', 8, $muted, 'R');
    };
    $newPage = function (bool $first) use ($pdf, $logo, $accent, $muted, $config, $races, &$pageNo): float {
        $pdf->addPage();
        $pageNo++;
        if (!$first) {
            $pdf->text(15, 16, 'Rennkalender ' . season_label() . ' · ' . $config['site_name'], 'B', 9, $muted);
            return 26;
        }
        // Kopf: Farbband mit Logo-Kachel
        $pdf->fill($accent);
        $pdf->rect(0, 0, MiniPdf::PAGE_W, 50);
        $pdf->fill([255, 255, 255]);
        $pdf->rect(15, 10, 30, 30, 'f', 4);
        if ($logo) {
            [$data, $w, $h] = $logo;
            $box = 26;
            $s = min($box / $w, $box / $h);
            $pdf->jpeg($data, $w, $h, 15 + (30 - $w * $s) / 2, 10 + (30 - $h * $s) / 2, $w * $s, $h * $s);
        }
        $pdf->text(52, 19, mb_strtoupper($config['site_name']), 'B', 9, [200, 222, 240]);
        $pdf->text(52, 32, 'Rennkalender', 'B', 28, [255, 255, 255]);
        $pdf->text(52, 41, 'Saison ' . season_label(), 'R', 12, [226, 238, 248]);
        $n = count(array_filter($races, fn($r) => $r['status'] !== 'cancelled'));
        $pdf->text(195, 32, (string)$n, 'B', 28, [255, 255, 255], 'R');
        $pdf->text(195, 41, $n === 1 ? 'Rennen' : 'Rennen', 'R', 12, [226, 238, 248], 'R');
        return 60;
    };

    $y = $newPage(true);
    if ($kids) {
        $parts = array_map(fn($k) => $k['first_name'] . ' ' . race_category((int)$k['birth_year']) . ' (' . $k['birth_year'] . ')', $kids);
        $pdf->fill($accentSoft);
        $pdf->rect(15, $y, 180, 11, 'f', 2.5);
        $pdf->text(20, $y + 7.2, 'Kategorien:', 'B', 10, $accent);
        $pdf->text(42, $y + 7.2, implode('  ·  ', $parts), 'R', 10, $ink, 'L', 150);
        $y += 16;
    }
    if (!$races) {
        $pdf->text(15, $y + 8, 'Für diese Saison sind noch keine Rennen erfasst.', 'R', 12, $muted);
    }
    $month = '';
    $rowH = 19.5;
    foreach ($races as $ev) {
        $m = MONTHS[(int)date('n', strtotime($ev['date']))] . ' ' . date('Y', strtotime($ev['date']));
        $need = $rowH + ($m !== $month ? 10 : 0);
        if ($y + $need > 276) {
            $footer();
            $y = $newPage(false);
            $month = '';
            $need = $rowH + 10;
        }
        if ($m !== $month) {
            $month = $m;
            $pdf->text(15, $y + 6, mb_strtoupper($m), 'B', 11, $accent);
            $pdf->stroke($line);
            $pdf->lineWidth(0.3);
            $pdf->line(15 + $pdf->width(mb_strtoupper($m), 'B', 11) + 4, $y + 4.6, 195, $y + 4.6);
            $y += 10;
        }
        [$wd, $day, $mon] = race_date_parts($ev['date']);
        [$stateText, $state] = race_state($ev);
        $dim = in_array($state, ['cancelled', 'past'], true);
        // Karte
        $pdf->fill([255, 255, 255]);
        $pdf->stroke($line);
        $pdf->lineWidth(0.3);
        $pdf->rect(15, $y, 180, $rowH - 3, 'B', 3);
        // Datums-Kachel
        $pdf->fill($dim ? [238, 241, 244] : $flagSoft);
        $pdf->rect(18, $y + 1.75, 16, 13, 'f', 2);
        $c = $dim ? $muted : $flag;
        $pdf->text(26, $y + 5.25, mb_strtoupper($wd), 'B', 6.5, $c, 'C');
        $pdf->text(26, $y + 10.65, $day, 'B', 14, $c, 'C');
        $pdf->text(26, $y + 13.85, mb_strtoupper($mon), 'B', 6.5, $c, 'C');
        // Text
        $pdf->text(39, $y + 7, $ev['title'], 'B', 11.5, $dim ? $muted : $ink, 'L', 108);
        $sub = implode(' · ', array_filter([$ev['time_text'], $ev['place']]));
        if ($sub !== '') $pdf->text(39, $y + 12.4, $sub, 'R', 9, $muted, 'L', 108);
        // Status rechts als Pille
        $sc = match ($state) {
            'cancelled' => [$flagSoft, $flag],
            'open' => [[225, 242, 232], [35, 120, 74]],
            'draft' => [[251, 240, 217], [154, 98, 0]],
            default => [[238, 241, 244], $muted],
        };
        $label = $state === 'open' ? 'bis ' . fmt_deadline($ev['deadline']) : $stateText;
        $pw = $pdf->width($label, 'B', 8) + 6;
        $pdf->fill($sc[0]);
        $pdf->rect(191 - $pw, $y + 3.6, $pw, 6.4, 'f', 3.2);
        $pdf->text(191 - $pw / 2, $y + 7.9, $label, 'B', 8, $sc[1], 'C');
        if ($state === 'open') $pdf->text(191, $y + 13.4, 'Anmeldeschluss', 'R', 7, $muted, 'R');
        $y += $rowH;
    }
    $footer();
    return $pdf->output('Rennkalender ' . season_label());
}

/** Rennkalender als iCalendar (für Handy-Kalender) */
function race_calendar_ics(array $races): string
{
    global $config;
    $esc = fn(string $s) => str_replace(["\\", ';', ',', "\r", "\n"], ["\\\\", '\;', '\,', '', '\n'], $s);
    $host = parse_url(base_url(), PHP_URL_HOST) ?: 'localhost';
    $out = ["BEGIN:VCALENDAR", "VERSION:2.0", "PRODID:-//Anmeldungsportal//Rennkalender//DE", "CALSCALE:GREGORIAN",
        'X-WR-CALNAME:' . $esc('Rennkalender ' . season_label())];
    foreach ($races as $ev) {
        if ($ev['status'] === 'cancelled') continue;
        $tr = time_range($ev['time_text']);
        $out[] = 'BEGIN:VEVENT';
        $out[] = 'UID:race-' . (int)$ev['id'] . '@' . $host;
        $out[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
        if ($tr) {
            $start = strtotime($ev['date']) + $tr[0] * 60;
            $end = $tr[1] !== null ? strtotime($ev['date']) + $tr[1] * 60 : $start + 4 * 3600;
            $out[] = 'DTSTART;TZID=' . $config['timezone'] . ':' . date('Ymd\THis', $start);
            $out[] = 'DTEND;TZID=' . $config['timezone'] . ':' . date('Ymd\THis', $end);
        } else {
            $out[] = 'DTSTART;VALUE=DATE:' . date('Ymd', strtotime($ev['date']));
            $out[] = 'DTEND;VALUE=DATE:' . date('Ymd', strtotime($ev['date'] . ' +1 day'));
        }
        $out[] = 'SUMMARY:' . $esc('🏁 ' . $ev['title']);
        if ($ev['place'] !== '') $out[] = 'LOCATION:' . $esc($ev['place']);
        $desc = array_filter([$ev['time_text'], $ev['meeting'] !== '' ? 'Treffpunkt: ' . $ev['meeting'] : '',
            $ev['status'] === 'open' ? 'Anmeldung bis ' . fmt_deadline($ev['deadline']) : '', base_url() . '/']);
        $out[] = 'DESCRIPTION:' . $esc(implode("\n", $desc));
        $out[] = 'END:VEVENT';
    }
    $out[] = 'END:VCALENDAR';
    return implode("\r\n", $out) . "\r\n";
}

/** Rennkalender als Karten-Liste (Eltern-Ansicht). $status: event_id => kid_id => 'in'|'out' */
function render_race_list(array $races, array $kids, array $status, string $openHref = ''): void
{
    $month = '';
    foreach ($races as $ev):
        $m = MONTHS[(int)date('n', strtotime($ev['date']))] . ' ' . date('Y', strtotime($ev['date']));
        if ($m !== $month): if ($month !== ''): ?></div><?php endif; $month = $m; ?>
<h2 class="month"><?= e($m) ?></h2><div class="termine card racelist">
        <?php endif;
        [$wd, $day, $mon] = race_date_parts($ev['date']);
        [$stateText, $state] = race_state($ev);
        $sub = array_filter([$ev['time_text'], $ev['place']]);
        $href = $openHref !== '' && $state === 'open' ? $openHref . '#e' . (int)$ev['id'] : '';
        ?>
  <<?= $href ? 'a href="' . e($href) . '"' : 'div' ?> class="termin race <?= e($state) ?>">
    <span class="tdate"><span class="twd"><?= $wd ?></span><span class="tday"><?= $day ?></span><span class="tmon"><?= e($mon) ?></span></span>
    <span class="tbody"><b><?= e($ev['title']) ?></b>
      <?php if ($sub): ?><span class="note"><?= e(implode(' · ', $sub)) ?></span><?php endif ?>
      <span class="racestate <?= e($state) ?>"><?= e($stateText) ?></span>
      <?php if ($kids && in_array($state, ['open', 'closed'], true)): ?><span class="chips">
        <?php foreach ($kids as $k): $s = $status[$ev['id']][$k['id']] ?? ''; ?>
          <span class="chip <?= $s === 'in' ? 'yes' : '' ?>"><?= $s === 'in' ? '✓ ' : ($s === 'out' ? '✗ ' : '') ?><?= e($k['first_name']) ?></span>
        <?php endforeach ?></span><?php endif ?>
    </span>
    <?php if ($href): ?><span class="go" aria-hidden="true">›</span><?php endif ?>
  </<?= $href ? 'a' : 'div' ?>>
    <?php endforeach;
    if ($month !== ''): ?></div><?php endif;
}
