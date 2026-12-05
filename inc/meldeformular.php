<?php
// Rennmeldung: Meldeformular des Veranstalters (Excel) mit den angemeldeten Kindern füllen.
// Der Admin lädt das leere Formular einmal hoch (data/meldeformulare/ID.xlsx). Die App sucht darin die
// Kopfzeile (Name, Vorname, Jahrgang, Swiss-Ski-Nummer, Geschlecht, Klub …) und füllt die Zeilen darunter.
// Logos, Farben und Layout des Formulars bleiben erhalten. Ohne Formular gibt es eine einfache Meldeliste.

declare(strict_types=1);

const RACE_FIELDS = [
    'nr'     => 'Swiss-Ski-Nummer',
    'last'   => 'Name',
    'first'  => 'Vorname',
    'year'   => 'Jahrgang',
    'gender' => 'Geschlecht',
    'club'   => 'Klub',
    'cat'    => 'Kategorie',
];

function race_forms_dir(): string
{
    global $config;
    return $config['data_dir'] . '/meldeformulare';
}

function race_forms(): array
{
    return db()->query('SELECT * FROM race_forms ORDER BY name')->fetchAll();
}

function race_form_file(int $id): string
{
    return race_forms_dir() . '/' . $id . '.xlsx';
}

/** Ist das Event ein Rennen? (Kategorie mit Art «Rennen» oder alter Typ) */
function is_race(array $ev): bool
{
    $kind = categories()[$ev['category_id'] ?? 0]['kind'] ?? null;
    return $kind !== null ? $kind === 'race' : ($ev['type'] ?? '') === 'race';
}

/** «m», «w» oder «» aus Eingaben wie «M», «weiblich», «Mädchen», «f» */
function gender_norm(string $v): string
{
    $v = mb_strtolower(trim($v));
    if ($v === '') return '';
    if (in_array($v, ['m', 'männlich', 'maennlich', 'knabe', 'junge', 'h', 'herren', 'male'], true)) return 'm';
    if (in_array($v, ['w', 'f', 'weiblich', 'mädchen', 'maedchen', 'd', 'damen', 'female'], true)) return 'w';
    return '';
}

function club_name(): string
{
    return setting('club_name', 'Skiclub Gehrihorn-Kiental');
}

/** Kopfzeilen-Text → Feld (oder null) */
function race_field_for(string $head): ?string
{
    $h = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $head)));
    if ($h === '') return null;
    if (str_contains($h, 'vorname') || str_contains($h, 'first')) return 'first';
    if (preg_match('/swiss|pers\.?\s*n|lizenz|fis|code|nummer|^nr\.?$/u', $h)) return 'nr';
    if (preg_match('/^(nach)?name|^last|familienname/u', $h)) return 'last';
    if (preg_match('/jhg|jahrgang|geburtsjahr|^jg\.?$|^year/u', $h)) return 'year';
    if (preg_match('/geschlecht|^sex|^m\/w|^w\/m/u', $h)) return 'gender';
    if (preg_match('/klub|club|verein|ski ?club/u', $h)) return 'club';
    if (preg_match('/kategorie|^kat\.?$|category/u', $h)) return 'cat';
    return null;
}

/** Geschlecht im Format, das die Kopfzeile vorgibt (z.B. «m/w» → m/w, «M/F» → M/F) */
function race_gender_value(string $gender, string $head): string
{
    if ($gender === '') return '';
    $upper = (bool)preg_match('/\bM\s*\/\s*[WF]\b/', $head);
    $f = preg_match('/m\s*\/\s*f\b|f\s*\/\s*m\b/i', $head) ? 'f' : 'w';
    $v = $gender === 'm' ? 'm' : $f;
    return $upper ? strtoupper($v) : $v;
}

/** «AB12» → [Spalte «AB», Zeile 12] */
function xlsx_ref(string $ref): array
{
    preg_match('/^([A-Z]+)(\d+)$/', $ref, $m);
    return [$m[1] ?? 'A', (int)($m[2] ?? 0)];
}

function xlsx_col_index(string $col): int
{
    $n = 0;
    foreach (str_split($col) as $ch) $n = $n * 26 + (ord($ch) - 64);
    return $n - 1;
}

/** Pfad der ersten Tabelle in der Mappe, z.B. xl/worksheets/sheet1.xml */
function xlsx_first_sheet(ZipArchive $z): ?string
{
    $wb = $z->getFromName('xl/workbook.xml');
    $rels = $z->getFromName('xl/_rels/workbook.xml.rels');
    if ($wb === false || $rels === false) return null;
    if (!preg_match('/<sheet\b[^>]*r:id="([^"]+)"/', $wb, $m)) return null;
    if (!preg_match('/<Relationship\b[^>]*Id="' . preg_quote($m[1], '/') . '"[^>]*Target="([^"]+)"/', $rels, $t)
        && !preg_match('/<Relationship\b[^>]*Target="([^"]+)"[^>]*Id="' . preg_quote($m[1], '/') . '"/', $rels, $t)) return null;
    $target = ltrim($t[1], '/');
    return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
}

/** Texte der Tabelle: [Zeile => [Spalte => Text]] */
function xlsx_sheet_texts(DOMDocument $doc, array $shared): array
{
    $out = [];
    $xp = new DOMXPath($doc);
    $xp->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    foreach ($xp->query('//s:sheetData/s:row/s:c') as $c) {
        [$col, $row] = xlsx_ref($c->getAttribute('r'));
        $t = $c->getAttribute('t');
        $v = $xp->query('s:v', $c)->item(0)?->textContent ?? '';
        if ($t === 's') $v = $shared[(int)$v] ?? '';
        elseif ($t === 'inlineStr') $v = $xp->query('s:is', $c)->item(0)?->textContent ?? '';
        if ($v !== '') $out[$row][$col] = $v;
    }
    return $out;
}

function xlsx_shared_strings(ZipArchive $z): array
{
    $xml = $z->getFromName('xl/sharedStrings.xml');
    if ($xml === false) return [];
    $doc = new DOMDocument();
    $doc->loadXML($xml, LIBXML_NONET);
    $out = [];
    foreach ($doc->getElementsByTagNameNS('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'si') as $si) {
        $txt = '';
        foreach ($si->getElementsByTagNameNS('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 't') as $t) {
            // Phonetische Hilfen (rPh) nicht mitlesen
            if ($t->parentNode->localName !== 'rPh') $txt .= $t->textContent;
        }
        $out[] = $txt;
    }
    return $out;
}

/**
 * Formular untersuchen: Kopfzeile, Spalten, freie Zeilen, Empfänger-Adresse.
 * Gibt ['ok' => bool, 'error' => …, 'head' => Zeile, 'cols' => [Spalte => Feld], 'heads' => [Spalte => Text],
 * 'rows' => [freie Zeilennummern], 'email' => …] zurück.
 */
function race_form_analyze(string $file): array
{
    if (!class_exists('ZipArchive')) return ['ok' => false, 'error' => 'Auf dem Server fehlt die PHP-Erweiterung «zip».'];
    $z = new ZipArchive();
    if ($z->open($file) !== true) return ['ok' => false, 'error' => 'Die Datei ist keine gültige Excel-Datei (.xlsx).'];
    $path = xlsx_first_sheet($z);
    $xml = $path ? $z->getFromName($path) : false;
    if ($xml === false) {
        $z->close();
        return ['ok' => false, 'error' => 'Keine Tabelle in der Datei gefunden.'];
    }
    $doc = new DOMDocument();
    $doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE);
    $texts = xlsx_sheet_texts($doc, xlsx_shared_strings($z));
    $z->close();

    // Kopfzeile = Zeile mit den meisten erkannten Spalten (mind. 3, darunter Name oder Vorname)
    $best = null;
    foreach ($texts as $row => $cells) {
        $cols = [];
        foreach ($cells as $col => $txt) {
            $f = race_field_for((string)$txt);
            if ($f !== null && !in_array($f, $cols, true)) $cols[$col] = $f;
        }
        if (count($cols) >= 3 && array_intersect($cols, ['last', 'first']) && (!$best || count($cols) > count($best['cols']))) {
            $best = ['head' => $row, 'cols' => $cols, 'heads' => array_intersect_key($cells, $cols)];
        }
        if ($row > 40) break;
    }
    if (!$best) return ['ok' => false, 'error' => 'Keine Kopfzeile gefunden. Erwartet werden Spalten wie «Name», «Vorname», «Jahrgang».'];

    // Freie Zeilen: unter der Kopfzeile, solange die erkannten Spalten leer sind. Musterzeilen («Muster», «Beispiel») überspringen.
    $rows = [];
    $last = max(array_keys($texts));
    for ($r = $best['head'] + 1; $r <= max($last, $best['head'] + 1) + 0; $r++) {
        $cells = $texts[$r] ?? [];
        $joined = mb_strtolower(implode(' ', $cells));
        if (preg_match('/muster|beispiel|example/u', $joined)) continue;
        $used = array_intersect_key($cells, $best['cols']);
        $other = array_diff_key($cells, $best['cols']);
        // Zeile mit Text ausserhalb der Spalten (z.B. Sponsoren-Fusszeile) beendet die Liste, Nummern 1, 2, 3 … nicht
        if ($used || array_filter($other, fn($v) => !is_numeric($v))) break;
        $rows[] = $r;
    }
    if (count($rows) < 1) {
        // Formular ohne vorbereitete Zeilen: direkt unter der Kopfzeile weiterschreiben
        $rows = range($best['head'] + 1, $best['head'] + 60);
    }
    $all = implode(' ', array_merge(...array_values(array_map('array_values', $texts))));
    preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $all, $em);
    return ['ok' => true, 'sheet' => $path] + $best + ['rows' => $rows, 'email' => $em[0] ?? ''];
}

/** Werte eines Kindes für die Meldung */
function race_kid_values(array $k): array
{
    return [
        'nr'     => trim((string)($k['swiss_ski_nr'] ?? '')),
        'last'   => trim((string)($k['last_name'] ?? '')) !== '' ? trim($k['last_name']) : (string)$k['family_name'],
        'first'  => (string)$k['first_name'],
        'year'   => (int)$k['birth_year'],
        'gender' => (string)($k['gender'] ?? ''),
        'club'   => club_name(),
        'cat'    => race_category((int)$k['birth_year']),
    ];
}

/** Angemeldete Kinder fürs Rennen, sortiert nach Geschlecht, Jahrgang, Name */
function race_entries(int $eventId): array
{
    $kids = registered_kids($eventId);
    usort($kids, fn($a, $b) => [$a['gender'], -$a['birth_year'], race_kid_values($a)['last'], $a['first_name']]
        <=> [$b['gender'], -$b['birth_year'], race_kid_values($b)['last'], $b['first_name']]);
    return $kids;
}

/** Zelle setzen (Stil bleibt). Zahl als Zahl, sonst Text. */
function xlsx_set_cell(DOMDocument $doc, DOMXPath $xp, string $ref, string|int $value): void
{
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    [$col, $row] = xlsx_ref($ref);
    $rowEl = $xp->query('//s:sheetData/s:row[@r="' . $row . '"]')->item(0);
    if (!$rowEl) {
        $sd = $xp->query('//s:sheetData')->item(0);
        $rowEl = $doc->createElementNS($ns, 'row');
        $rowEl->setAttribute('r', (string)$row);
        $before = null;
        foreach ($xp->query('s:row', $sd) as $r) if ((int)$r->getAttribute('r') > $row) { $before = $r; break; }
        $sd->insertBefore($rowEl, $before);
    }
    $c = $xp->query('s:c[@r="' . $ref . '"]', $rowEl)->item(0);
    if (!$c) {
        $c = $doc->createElementNS($ns, 'c');
        $c->setAttribute('r', $ref);
        $before = null;
        foreach ($xp->query('s:c', $rowEl) as $o) if (xlsx_col_index(xlsx_ref($o->getAttribute('r'))[0]) > xlsx_col_index($col)) { $before = $o; break; }
        $rowEl->insertBefore($c, $before);
    }
    while ($c->firstChild) $c->removeChild($c->firstChild);
    if (is_int($value) || (preg_match('/^\d{1,15}$/', (string)$value) && !str_starts_with((string)$value, '0'))) {
        $c->removeAttribute('t');
        $c->appendChild($doc->createElementNS($ns, 'v', (string)$value));
    } else {
        $c->setAttribute('t', 'inlineStr');
        $is = $doc->createElementNS($ns, 'is');
        $t = $doc->createElementNS($ns, 't');
        $t->setAttribute('xml:space', 'preserve');
        $t->appendChild($doc->createTextNode((string)$value));
        $is->appendChild($t);
        $c->appendChild($is);
    }
}

/**
 * Formular mit den Kindern füllen. Gibt [Pfad der temporären Datei, Anzahl gemeldet, Anzahl ohne Platz] zurück.
 */
function race_form_fill(string $file, array $kids): array
{
    $info = race_form_analyze($file);
    if (!$info['ok']) throw new RuntimeException($info['error']);
    $tmp = tempnam(sys_get_temp_dir(), 'meld');
    copy($file, $tmp);
    $z = new ZipArchive();
    $z->open($tmp);
    $doc = new DOMDocument();
    $doc->preserveWhiteSpace = true;
    $doc->loadXML($z->getFromName($info['sheet']), LIBXML_NONET | LIBXML_PARSEHUGE);
    $xp = new DOMXPath($doc);
    $xp->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $n = 0;
    foreach ($kids as $i => $k) {
        $row = $info['rows'][$i] ?? null;
        if ($row === null) break;
        $v = race_kid_values($k);
        foreach ($info['cols'] as $col => $field) {
            $val = $field === 'gender' ? race_gender_value($v['gender'], (string)$info['heads'][$col]) : $v[$field];
            if ($val === '' || $val === 0) continue;
            xlsx_set_cell($doc, $xp, $col . $row, $val);
        }
        $n++;
    }
    $z->addFromString($info['sheet'], $doc->saveXML());
    // Excel soll Formeln beim Öffnen neu rechnen
    $wb = $z->getFromName('xl/workbook.xml');
    if ($wb !== false && !str_contains($wb, 'fullCalcOnLoad')) {
        $wb = preg_match('/<calcPr\b/', $wb) ? preg_replace('/<calcPr\b/', '<calcPr fullCalcOnLoad="1"', $wb, 1) : $wb;
        $z->addFromString('xl/workbook.xml', $wb);
    }
    $z->deleteName('xl/calcChain.xml');
    $z->close();
    return [$tmp, $n, count($kids) - $n];
}

/** Dateiname für die Meldung, z.B. «Meldung LWA Slalom 2027-02-27.xlsx» */
function race_form_filename(array $ev): string
{
    $t = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $ev['title']);
    return 'Meldung ' . trim((string)$t) . ' ' . $ev['date'] . '.xlsx';
}

/** Meldedatei bauen: [temporärer Pfad, Dateiname]. $formId 0 = einfache Meldeliste. */
function race_meldung_file(array $ev, int $formId): array
{
    $kids = race_entries((int)$ev['id']);
    if ($formId && is_file(race_form_file($formId))) {
        [$tmp] = race_form_fill(race_form_file($formId), $kids);
        return [$tmp, race_form_filename($ev)];
    }
    require_once __DIR__ . '/xlsx.php';
    $rows = [['Nr.', 'Swiss-Ski-Nummer', 'Name', 'Vorname', 'Jahrgang', 'Geschlecht', 'Kategorie', 'Klub']];
    foreach ($kids as $i => $k) {
        $v = race_kid_values($k);
        $rows[] = [$i + 1, $v['nr'], $v['last'], $v['first'], $v['year'], $v['gender'], $v['cat'], $v['club']];
    }
    $tmp = tempnam(sys_get_temp_dir(), 'meld');
    xlsx_write($tmp, 'Meldung', $rows, [5, 16, 18, 16, 9, 11, 10, 26]);
    return [$tmp, race_form_filename($ev)];
}

/** Vorschlag für Betreff und Text der Meldung */
function race_meldung_text(array $ev, array $leader, int $n): array
{
    $subject = 'Meldung ' . club_name() . ': ' . $ev['title'] . ' ' . date('d.m.Y', strtotime($ev['date']));
    $body = "Guten Tag\n\nIm Anhang finden Sie die Meldung vom " . club_name() . ' für «' . $ev['title'] . '» am ' . fmt_date($ev['date'])
        . ' (' . $n . ($n === 1 ? ' Athlet/in' : ' Athletinnen und Athleten') . ").\n\nFreundliche Grüsse\n" . $leader['name'] . "\n" . club_name()
        . ($leader['phone'] !== '' ? "\n" . $leader['phone'] : '');
    return [$subject, $body];
}
