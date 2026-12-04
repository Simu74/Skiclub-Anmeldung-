<?php
// Kommunikation: WhatsApp- und E-Mail-Vorlagen mit Platzhaltern wie {titel}, {datum}.
// Die Vorlagen verwaltet der Admin unter «Saisonplanung › Kommunikation» (Tabelle msg_templates).
// WhatsApp wird nicht automatisch versendet: die App füllt den Text aus, gesendet wird per Knopf.
// *fett* und _kursiv_ sind WhatsApp-Formatierung.

declare(strict_types=1);

/** Platzhalter mit Beschreibung (für die Hilfe beim Bearbeiten). */
const MSG_PLACEHOLDERS = [
    'titel' => 'Titel des Events', 'datum' => 'Datum, z.B. Sa 12.12.', 'zeit' => 'Zeit', 'wann' => 'Datum und Zeit',
    'ort' => 'Ort', 'treffpunkt' => 'Treffpunkt', 'ende' => 'Trainingsende / Abholen', 'material' => 'Mitnehmen',
    'infos' => 'Infos für Eltern (Freitext)', 'kurzinfo' => 'Kurzinfo', 'stufe' => '«Für Kinder ab Stufe …» (nur wenn eingeschränkt)',
    'anhang' => 'Hinweis auf Anhang (nur wenn vorhanden)', 'anmeldeschluss' => 'Anmeldeschluss', 'link' => 'Adresse der App',
    'angemeldet' => 'Anzahl angemeldete Kinder', 'ohne_antwort' => 'Anzahl Familien ohne Antwort', 'gruppen_anzahl' => 'Anzahl Gruppen',
    'gruppenliste' => 'Gruppen mit Kindern und Leitern', 'fahrer' => 'Fahrgelegenheiten', 'absagegrund' => 'Kurzinfo oder «Leider müssen wir …»',
    'leiterplan' => 'Adresse «Meine Planung»', 'liste_anmeldungen' => 'Angemeldete Kinder mit Jahrgang und Kategorie',
    'liste_praesenz' => 'Präsenzliste (anwesend, krank/verletzt, Leiter)', 'klub' => 'Name der App',
];

/** Standard-Vorlagen. key = fester Name, damit die App sie findet (z.B. nach der Freigabe die Einladung). */
function default_msg_templates(): array
{
    return [
        ['whatsapp', 'einladung', 'Einladung', '', "⛷️ *{titel}*\n📅 {wann}\n📍 {ort}\n🤝 Treffpunkt: {treffpunkt}\n🏁 Ende: {ende}\n🎒 {material}\nℹ️ {stufe}\n\n{infos}\n\n📎 {anhang}\n\nBitte bis *{anmeldeschluss}* anmelden, mit eurem persönlichen Link:\n{link}"],
        ['whatsapp', 'erinnerung', 'Erinnerung', '', "⏰ Erinnerung: Anmeldeschluss für *{titel}* am {datum} ist *{anmeldeschluss}*.\nBis jetzt sind {angemeldet} Kinder angemeldet.\n{ohne_antwort} Familien haben sich noch nicht gemeldet.\n\n👉 {link}"],
        ['whatsapp', 'gruppen', 'Gruppenliste', '', "📋 *Gruppen {titel}, {datum}*\n📍 {ort}\n🤝 Treffpunkt: {treffpunkt}\n\n{gruppenliste}\n\n🚗 Fahrer: {fahrer}"],
        ['whatsapp', 'aenderung', 'Änderung Ort/Zeit', '', "⚠️ *Änderung {titel}, {datum}*\n{kurzinfo}\n🕐 {zeit}\n📍 {ort}\n🤝 Treffpunkt: {treffpunkt}\n🏁 Ende: {ende}\n\nAlle Infos in der App:\n{link}"],
        ['whatsapp', 'leiter', 'An Leiter', '', "👋 Hallo Leiter! *{titel}* am {wann}\n📍 {ort}\nBis jetzt {angemeldet} Kinder angemeldet.\nBitte in «Meine Planung» eintragen, ob ihr leiten könnt:\n{leiterplan}"],
        ['whatsapp', 'indoor', 'Indoor statt draussen', '', "🌧️ *Planänderung {datum}*\nWegen des Wetters findet das Training *in der Halle* statt ({zeit}).\nBitte Turnschuhe und Trinkflasche mitnehmen."],
        ['whatsapp', 'findet_statt', 'Findet statt', '', "✅ *{titel}* am {datum} findet statt!\n{kurzinfo}\n📍 {ort}\n🕐 {zeit}\n🤝 Treffpunkt: {treffpunkt}"],
        ['whatsapp', 'absage', 'Absage', '', "❌ *Absage {titel}, {datum}*\n{absagegrund}\nDie nächsten Trainings seht ihr in der App:\n{link}"],
        ['email', 'praesenz', 'Präsenzliste (J+S)', 'Präsenzliste {titel} {datum}', "{liste_praesenz}"],
        ['email', 'rennanmeldung', 'Rennanmeldung', 'Anmeldung {titel} {datum}', "Guten Tag\n\nFür «{titel}» am {datum} melden wir folgende Kinder an ({angemeldet}):\n\n{liste_anmeldungen}\n\nFreundliche Grüsse\n{klub}"],
        ['email', 'info_eltern', 'Info an Eltern', '{titel} {datum}', "Liebe Eltern\n\n{infos}\n\n📅 {wann}\n📍 {ort}\nTreffpunkt: {treffpunkt}\n\nAnmelden bis {anmeldeschluss}: {link}\n\n{klub}"],
    ];
}

/** Vorlagen eines Kanals aus der Datenbank. */
function msg_templates(string $channel, bool $activeOnly = true): array
{
    $st = db()->prepare('SELECT * FROM msg_templates WHERE channel = ?' . ($activeOnly ? ' AND active = 1' : '') . ' ORDER BY sort, id');
    $st->execute([$channel]);
    return $st->fetchAll();
}

function msg_template_by_key(string $key): ?array
{
    $st = db()->prepare('SELECT * FROM msg_templates WHERE key = ?');
    $st->execute([$key]);
    return $st->fetch() ?: null;
}

/**
 * Platzhalter ersetzen. Zeilen, deren Platzhalter alle leer sind, fallen weg
 * (z.B. «📍 {ort}», wenn kein Ort erfasst ist). Unbekannte Platzhalter bleiben stehen.
 */
function fill_template(string $text, array $vars): string
{
    $out = [];
    foreach (preg_split('/\R/u', $text) as $line) {
        if (preg_match_all('/\{([a-z_]+)\}/', $line, $m) && $m[1]) {
            $known = array_filter($m[1], fn($k) => array_key_exists($k, $vars));
            if ($known && !array_filter($known, fn($k) => trim((string)$vars[$k]) !== '')) {
                continue;
            }
        }
        $out[] = preg_replace_callback('/\{([a-z_]+)\}/', fn($x) => array_key_exists($x[1], $vars) ? (string)$vars[$x[1]] : $x[0], $line);
    }
    return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $out)));
}

/** Werte für alle Platzhalter eines Events. */
function event_vars(array $ev, array $kidsIn, array $groups, array $drivers, array $leaderById, int $silentFamilies): array
{
    global $config;
    $grp = [];
    foreach ($groups as $no => $g) {
        $leader = $leaderById[$g['leader_id']]['name'] ?? 'offen';
        $grp[] = "*Gruppe $no* (Leiter: $leader)\n" . implode("\n", array_map(fn($k) => '• ' . initial_name($k), $g['kids']));
    }
    $race = $ev['type'] === 'race';
    $list = array_map(fn($k) => '- ' . $k['family_name'] . ' ' . $k['first_name'] . ', ' . $k['birth_year'] . ($race ? ', ' . race_category((int)$k['birth_year']) : ''), $kidsIn);
    sort($list);
    return [
        'titel' => $ev['title'], 'datum' => fmt_date($ev['date']), 'zeit' => $ev['time_text'],
        'wann' => fmt_date($ev['date']) . ($ev['time_text'] !== '' ? ', ' . $ev['time_text'] : ''),
        'ort' => $ev['place'], 'treffpunkt' => $ev['meeting'] ?? '', 'ende' => $ev['pickup'] ?? '', 'material' => $ev['material'],
        'infos' => $ev['details'], 'kurzinfo' => $ev['info'] === 'Abgesagt.' ? '' : $ev['info'],
        'stufe' => $ev['min_skill'] > 1 ? 'Für Kinder ab Stufe ' . skill_name($ev['min_skill']) : '',
        'anhang' => event_files((int)$ev['id']) ? 'Ausschreibung/Anhang in der App' : '',
        'anmeldeschluss' => fmt_deadline($ev['deadline']), 'link' => base_url() . '/',
        'angemeldet' => (string)count($kidsIn), 'ohne_antwort' => $silentFamilies ? (string)$silentFamilies : '',
        'gruppen_anzahl' => $groups ? (string)count($groups) : '', 'gruppenliste' => implode("\n\n", $grp),
        'fahrer' => implode(', ', array_map(fn($d) => "Fam. {$d['name']} ({$d['seats']})" . ($d['note'] !== '' ? " – {$d['note']}" : ''), $drivers)),
        'absagegrund' => $ev['info'] !== '' && $ev['info'] !== 'Abgesagt.' ? $ev['info'] : 'Leider müssen wir das Training absagen.',
        'leiterplan' => base_url() . '/admin/plan.php', 'liste_anmeldungen' => implode("\n", $list),
        'liste_praesenz' => presence_report_text($ev, presence_report($ev)), 'klub' => $config['site_name'],
    ];
}

/** WhatsApp-Texte für ein Event: [key => ['label' => …, 'text' => …]]. Die Gruppenliste nur, wenn es Gruppen gibt. */
function whatsapp_templates(array $ev, array $kidsIn, array $groups, array $drivers, array $leaderById, int $silentFamilies): array
{
    $vars = event_vars($ev, $kidsIn, $groups, $drivers, $leaderById, $silentFamilies);
    $t = [];
    foreach (msg_templates('whatsapp') as $tpl) {
        if (!$groups && str_contains($tpl['body'], '{gruppenliste}')) continue;
        $t[$tpl['key'] !== '' ? $tpl['key'] : 't' . $tpl['id']] = ['label' => $tpl['name'], 'text' => fill_template($tpl['body'], $vars)];
    }
    return $t;
}

/** Empfängergruppen (für WhatsApp-Gruppen und E-Mail). */
function msg_groups(): array
{
    return db()->query('SELECT * FROM msg_groups ORDER BY sort, name')->fetchAll();
}

/** E-Mail-Adressen einer Empfängergruppe. */
function group_emails(array $g): array
{
    $pdo = db();
    $out = email_list((string)$g['emails']);
    if ($g['kind'] === 'leiter') {
        foreach ($pdo->query("SELECT email FROM leaders WHERE role = 'leiter' AND email <> ''")->fetchAll(PDO::FETCH_COLUMN) as $m) $out[] = $m;
    } elseif ($g['kind'] === 'team') {
        foreach ($pdo->query("SELECT email FROM leaders WHERE email <> ''")->fetchAll(PDO::FETCH_COLUMN) as $m) $out[] = $m;
    } elseif ($g['kind'] === 'eltern') {
        foreach ($pdo->query("SELECT p.email FROM parents p JOIN families f ON f.id = p.family_id WHERE p.email <> ''
            AND EXISTS (SELECT 1 FROM kids k WHERE k.family_id = f.id AND k.active = 1)")->fetchAll(PDO::FETCH_COLUMN) as $m) $out[] = $m;
    }
    return array_values(array_unique(array_filter(array_map('clean_email', $out))));
}

function whatsapp_group_text(array $ev, int $no, array $grp, bool $forLeader = false): string
{
    $lines = ["*Gruppe $no* · " . $ev['title'] . ', ' . fmt_date($ev['date'])];
    foreach ($grp['kids'] as $k) {
        $line = '• ' . ($forLeader ? $k['first_name'] . ' ' . $k['family_name'] : initial_name($k));
        if ($forLeader) {
            if ($k['emergency_phone'] !== '') $line .= ' · Notfall ' . $k['emergency_phone'];
            if ($k['health'] !== '') $line .= ' · ⚕︎ ' . $k['health'];
        }
        $lines[] = $line;
    }
    return implode("\n", $lines);
}
