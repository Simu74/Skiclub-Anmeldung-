<?php
// Leiterplanung als Excel-Kalender (wie der Papier-Kalender des Klubs):
// pro Monat ein Block «Tag · Wt · Event · Leiter», in der Spalte «Leiter» stehen die Kürzel.
// Ein Kürzel an einem Tag wirkt genau wie ein Kreuz des Leiters in «Meine Planung» (Tabelle leader_dates);
// die Events an diesem Tag werden mit denselben Regeln nachgeführt (sync_leader_day).

declare(strict_types=1);

const KAL_MONTHS = ['jan' => 1, 'feb' => 2, 'mär' => 3, 'mae' => 3, 'mar' => 3, 'apr' => 4, 'mai' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7,
    'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'dez' => 12, 'dec' => 12];
const KAL_UNDO = 'kalender_undo';

/** Saison-Monate (Oktober bis April) als ['Y-m', …] */
function kal_months(): array
{
    $season = season_year();
    $out = [];
    for ($t = strtotime(($season - 1) . '-10-01'); $t <= strtotime($season . '-04-01'); $t = strtotime('+1 month', $t)) $out[] = date('Y-m', $t);
    return $out;
}

/** Kürzel-Vorschlag aus dem Namen (Vorname + Nachname, je 1. Buchstabe), eindeutig gegenüber $taken */
function kuerzel_suggest(string $name, array $taken): string
{
    $w = array_values(array_filter(preg_split('/[\s\-]+/u', trim($name)) ?: [], fn($x) => $x !== ''));
    $up = fn($s) => mb_strtoupper($s);
    $first = $w[0] ?? 'X';
    $last = count($w) > 1 ? $w[count($w) - 1] : '';
    $cands = [
        $up(mb_substr($first, 0, 1) . mb_substr($last, 0, 1)),
        $up(mb_substr($first, 0, 1) . mb_substr($last, 0, 2)),
        $up(mb_substr($first, 0, 2) . mb_substr($last, 0, 1)),
        $up(mb_substr($first, 0, 2) . mb_substr($last, 0, 2)),
    ];
    foreach ($cands as $c) {
        if (mb_strlen($c) >= 2 && !isset($taken[$c])) return $c;
    }
    for ($i = 2; ; $i++) {
        if (!isset($taken[$cands[0] . $i])) return $cands[0] . $i;
    }
}

/** Leitern ohne Kürzel eines vorschlagen und speichern. Gibt die Namen zurück, die eines bekommen haben. */
function kuerzel_ensure(): array
{
    $pdo = db();
    $taken = [];
    $all = $pdo->query("SELECT id, name, kuerzel, role FROM leaders ORDER BY name")->fetchAll();
    foreach ($all as $l) if ($l['kuerzel'] !== '') $taken[mb_strtoupper($l['kuerzel'])] = true;
    $done = [];
    $upd = $pdo->prepare('UPDATE leaders SET kuerzel = ? WHERE id = ?');
    foreach ($all as $l) {
        if ($l['kuerzel'] !== '' || $l['role'] !== 'leiter') continue;
        $k = kuerzel_suggest($l['name'], $taken);
        $taken[$k] = true;
        $upd->execute([$k, $l['id']]);
        $done[] = $l['name'] . ' = ' . $k;
    }
    return $done;
}

/** Alle Personen mit Kürzel: [KÜRZEL => leader-row] */
function kuerzel_map(): array
{
    $out = [];
    foreach (db()->query("SELECT id, name, role, kuerzel FROM leaders WHERE kuerzel <> ''") as $l) $out[mb_strtoupper($l['kuerzel'])] = $l;
    return $out;
}

/** Excel-Vorlage der Saison mit dem aktuellen Stand (Kürzel aus den Kalendern der Leiter). */
function kalender_export(): never
{
    require_once __DIR__ . '/xlsx.php';
    kuerzel_ensure();
    $pdo = db();
    $months = kal_months();
    $from = $months[0] . '-01';
    $to = date('Y-m-t', strtotime(end($months) . '-01'));
    $byDate = [];
    $st = $pdo->prepare("SELECT d.date, l.kuerzel FROM leader_dates d JOIN leaders l ON l.id = d.leader_id
        WHERE l.role = 'leiter' AND l.kuerzel <> '' AND d.date BETWEEN ? AND ? ORDER BY l.kuerzel");
    $st->execute([$from, $to]);
    foreach ($st as $r) $byDate[$r['date']][] = $r['kuerzel'];
    $events = [];
    $st = $pdo->prepare("SELECT date, title FROM events WHERE status <> 'cancelled' AND date BETWEEN ? AND ? ORDER BY date, time_text, id");
    $st->execute([$from, $to]);
    foreach ($st as $r) $events[$r['date']][] = $r['title'];

    $season = season_year();
    $rows = [[0 => 'Leiterplanung Saison ' . ($season - 1) . '/' . substr((string)$season, 2) . ' · Kürzel in die Spalte «Leiter» schreiben, mehrere mit / trennen (z. B. RD/DH). Die Spalte «Event» wird beim Import nicht gelesen.'], [], []];
    $styles = [];
    $merges = [];
    $widths = [];
    foreach ($months as $m => $ym) {
        $c = $m * 5;
        $t = strtotime($ym . '-01');
        $rows[1][$c] = MONTHS[(int)date('n', $t)] . ' ' . date('Y', $t);
        $styles[1][$c] = 4;
        $merges[] = xlsx_col($c) . '2:' . xlsx_col($c + 3) . '2';
        foreach (['Tag', 'Wt', 'Event', 'Leiter'] as $k => $h) { $rows[2][$c + $k] = $h; $styles[2][$c + $k] = 1; }
        $widths += [$c => 4.5, $c + 1 => 4, $c + 2 => 22, $c + 3 => 14, $c + 4 => 2];
        $days = (int)date('t', $t);
        for ($d = 1; $d <= 31; $d++) {
            $r = 2 + $d;
            $rows[$r] ??= [];
            if ($d > $days) continue;
            $date = $ym . '-' . sprintf('%02d', $d);
            $wd = (int)date('w', strtotime($date));
            $rows[$r][$c] = $d;
            $rows[$r][$c + 1] = WEEKDAYS[$wd];
            $rows[$r][$c + 2] = implode(' / ', $events[$date] ?? []);
            $rows[$r][$c + 3] = implode('/', $byDate[$date] ?? []);
            $mark = $wd === 6 || $wd === 3;
            foreach ([0, 1, 3] as $k) $styles[$r][$c + $k] = $mark ? 2 : 0;
            $styles[$r][$c + 2] = isset($events[$date]) ? 3 : ($mark ? 2 : 0);
            if ($mark) $styles[$r][$c + 3] = 5;
        }
    }
    foreach ($rows as $i => $r) ksort($rows[$i]);
    $team = [['Kürzel', 'Name', 'Rolle']];
    foreach ($pdo->query("SELECT name, role, kuerzel FROM leaders WHERE kuerzel <> '' ORDER BY role = 'leiter' DESC, kuerzel") as $l) {
        $team[] = [$l['kuerzel'], $l['name'], ROLES[$l['role']] . ($l['role'] === 'leiter' ? '' : ' (wird nicht eingetragen)')];
    }
    $file = 'Leiterkalender-' . ($season - 1) . '-' . $season . '.xlsx';
    if (!xlsx_available()) {
        csv_download(str_replace('.xlsx', '.csv', $file), $rows);
    }
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    xlsx_write_book($tmp, [
        ['name' => 'Kalender', 'rows' => $rows, 'styles' => $styles, 'merges' => $merges, 'widths' => $widths, 'freeze' => 3],
        ['name' => 'Kürzel', 'rows' => $team, 'styles' => [0 => [1, 1, 1]], 'widths' => [8, 28, 34], 'freeze' => 1],
    ]);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
    exit;
}

/** «Nov 26», «November 2026», «Nov. 2026» → 'Y-m' oder null */
function kal_month_header(string $v): ?string
{
    $v = mb_strtolower(trim($v));
    if (!preg_match('/^([a-zäöü]{3})[a-zäöü]*\.?\s*[\'’]?\s*(\d{2}|\d{4})$/u', $v, $m)) return null;
    $mon = KAL_MONTHS[$m[1]] ?? null;
    if (!$mon) return null;
    $y = (int)$m[2];
    if ($y < 100) $y += 2000;
    return sprintf('%04d-%02d', $y, $mon);
}

/**
 * Kalender aus den gelesenen Zeilen herauslesen.
 * Rückgabe: ['cells' => [date => text], 'errors' => [...], 'months' => [...]]
 */
function kalender_parse(array $rows): array
{
    $wdMap = ['so' => 0, 'mo' => 1, 'di' => 2, 'mi' => 3, 'do' => 4, 'fr' => 5, 'sa' => 6];
    $heads = [];   // [row, col, ym]
    foreach ($rows as $r => $row) {
        foreach ($row as $c => $v) {
            if (($ym = kal_month_header((string)$v)) !== null) $heads[] = [$r, $c, $ym];
        }
    }
    $out = ['cells' => [], 'errors' => [], 'months' => []];
    if (!$heads) {
        $out['errors'][] = 'In der Datei wurden keine Monate gefunden (z. B. «November 2026» oder «Nov 26»). Bitte zuerst den Kalender exportieren und diese Datei ausfüllen.';
        return $out;
    }
    foreach ($heads as [$hr, $hc, $ym]) {
        // Block endet vor dem nächsten Monat in derselben Zeile (oder nach 5 Spalten)
        $end = $hc + 4;
        foreach ($heads as [$r2, $c2]) if ($r2 === $hr && $c2 > $hc && $c2 - 1 < $end) $end = $c2 - 1;
        // Spalte «Leiter» in den zwei Zeilen darunter suchen
        $leaderCol = null;
        $firstData = $hr + 1;
        for ($r = $hr + 1; $r <= $hr + 2; $r++) {
            for ($c = $hc; $c <= $end; $c++) {
                if (mb_strtolower(trim((string)($rows[$r][$c] ?? ''))) === 'leiter') { $leaderCol = $c; $firstData = $r + 1; }
            }
        }
        $out['months'][] = $ym;
        [$y, $mo] = array_map('intval', explode('-', $ym));
        $seen = 0;
        for ($r = $firstData; $r < count($rows) && $r <= $firstData + 40; $r++) {
            $dv = trim((string)($rows[$r][$hc] ?? ''));
            if ($dv !== '' && kal_month_header($dv) !== null) break;
            if (!preg_match('/^(\d{1,2})\.?$/', $dv, $dm)) continue;
            $d = (int)$dm[1];
            if (!checkdate($mo, $d, $y)) {
                $out['errors'][] = MONTHS[$mo] . " $y: Den Tag $d gibt es nicht.";
                continue;
            }
            $date = sprintf('%04d-%02d-%02d', $y, $mo, $d);
            $wd = mb_strtolower(mb_substr(trim((string)($rows[$r][$hc + 1] ?? '')), 0, 2));
            if (isset($wdMap[$wd]) && $wdMap[$wd] !== (int)date('w', strtotime($date))) {
                $out['errors'][] = "$d. " . MONTHS[$mo] . " $y ist ein " . WEEKDAY_NAMES[(int)date('w', strtotime($date))] . ', in der Datei steht aber «' . trim((string)$rows[$r][$hc + 1]) . '». Stimmt das Jahr beim Monat?';
                continue;
            }
            if ($leaderCol !== null) {
                $text = trim((string)($rows[$r][$leaderCol] ?? ''));
            } else {
                $parts = [];
                for ($c = $hc + 2; $c <= $end; $c++) if (trim((string)($rows[$r][$c] ?? '')) !== '') $parts[] = trim((string)$rows[$r][$c]);
                $text = implode(' ', $parts);
            }
            $out['cells'][$date] = isset($out['cells'][$date]) && $out['cells'][$date] !== '' ? $out['cells'][$date] . ' ' . $text : $text;
            $seen++;
        }
        if (!$seen) $out['errors'][] = MONTHS[$mo] . " $y: keine Tage gefunden (Spalte mit den Tagen 1–31 direkt unter dem Monat).";
    }
    return $out;
}

/** Text einer Zelle in Kürzel zerlegen: [[KÜRZEL, Hinweis in Klammern], …] */
function kal_tokens(string $text): array
{
    preg_match_all('/([\p{L}\d][\p{L}\d\.]*)\s*(?:\(([^)]*)\))?/u', $text, $m, PREG_SET_ORDER);
    return array_map(fn($x) => [mb_strtoupper(rtrim($x[1], '.')), trim($x[2] ?? ''), rtrim($x[1], '.')], $m);
}

/** Leiterplan (Event, Leiter, Status, Notiz) und Kalender (Leiter, Datum) im Zeitraum */
function kal_snapshot(string $from, string $to): array
{
    $pdo = db();
    $av = [];
    $st = $pdo->prepare('SELECT a.event_id, a.leader_id, a.status, a.note FROM leader_availability a JOIN events e ON e.id = a.event_id WHERE e.date BETWEEN ? AND ?');
    $st->execute([$from, $to]);
    foreach ($st as $r) $av[$r['event_id'] . ':' . $r['leader_id']] = $r;
    $ld = [];
    $st = $pdo->prepare('SELECT leader_id, date FROM leader_dates WHERE date BETWEEN ? AND ?');
    $st->execute([$from, $to]);
    foreach ($st as $r) $ld[$r['leader_id'] . ':' . $r['date']] = ['leader_id' => (int)$r['leader_id'], 'date' => $r['date']];
    return [$av, $ld];
}

/**
 * Kalender importieren. $mode: 'add' = nur ergänzen, 'replace' = Excel ist massgebend.
 * Ohne $apply wird alles in einer Transaktion durchgespielt und zurückgenommen (genaue Vorschau).
 */
function kalender_import(array $rows, string $mode, bool $apply, ?array $by = null): array
{
    $pdo = db();
    $parsed = kalender_parse($rows);
    $rep = ['errors' => $parsed['errors'], 'warnings' => [], 'notes' => [], 'months' => $parsed['months'],
        'av_add' => [], 'av_del' => [], 'ld_add' => [], 'ld_del' => [], 'days' => 0, 'past' => 0, 'kept' => []];
    if (!$parsed['cells']) {
        if (!$rep['errors']) $rep['errors'][] = 'In der Datei wurden keine Tage gefunden.';
        return $rep;
    }
    $today = date('Y-m-d');
    $map = kuerzel_map();
    $want = [];          // [leader_id][date] = Hinweis
    $unknown = [];       // KÜRZEL => [Daten]
    $heads = [];         // Name => Anzahl
    $dates = array_keys($parsed['cells']);
    sort($dates);
    foreach ($parsed['cells'] as $date => $text) {
        if ($text === '') continue;
        if ($date < $today) { $rep['past']++; continue; }
        foreach (kal_tokens($text) as [$k, $hint, $orig]) {
            $l = $map[$k] ?? null;
            if ($l && $l['role'] === 'leiter') {
                $want[(int)$l['id']][$date] = $hint;
            } elseif ($l) {
                $hk = $l['name'] . ' (' . $k . ', ' . ROLES[$l['role']] . ')';
                $heads[$hk] = ($heads[$hk] ?? 0) + 1;
            } elseif (mb_strlen($k) <= 4 && $orig === $k && !preg_match('/^\d+$/', $k)) {
                $unknown[$k][] = $date;
            } else {
                $rep['notes'][] = fmt_date($date) . ': «' . $text . '»';
            }
        }
    }
    foreach ($unknown as $k => $ds) {
        $rep['warnings'][] = "Kürzel «{$k}» kennt die App nicht (" . count($ds) . ' Tag' . (count($ds) > 1 ? 'e' : '') . ', z. B. ' . fmt_date($ds[0]) . '). Wird übersprungen. Kürzel oben unter «Kürzel der Leiter» prüfen.';
    }
    foreach ($heads as $n => $cnt) {
        $rep['warnings'][] = "{$n}: plant, leitet aber nicht selbst. {$cnt} Eintrag/Einträge nicht übernommen.";
    }
    $rep['notes'] = array_values(array_unique($rep['notes']));

    $from = max($today, $dates[0]);
    $to = end($dates);
    if ($from > $to) {
        $rep['errors'][] = 'Alle Tage in der Datei liegen in der Vergangenheit.';
        return $rep;
    }
    [$avBefore, $ldBefore] = kal_snapshot($from, $to);

    $pdo->beginTransaction();
    try {
        $insDay = $pdo->prepare('INSERT OR IGNORE INTO leader_dates (leader_id, date) VALUES (?, ?)');
        $delDay = $pdo->prepare('DELETE FROM leader_dates WHERE leader_id = ? AND date = ?');
        $getAv = $pdo->prepare('SELECT status FROM leader_availability WHERE event_id = ? AND leader_id = ?');
        foreach ($want as $lid => $days) {
            foreach ($days as $date => $hint) {
                $rep['days']++;
                if (isset($ldBefore[$lid . ':' . $date])) continue;
                $insDay->execute([$lid, $date]);
                if ($hint !== '') {
                    // «RD (Rennen)»: passendes Event zuerst eintragen, dann gilt für zeitgleiche Events «keine Doppelbuchung»
                    $hit = null;
                    foreach (plan_open_events($date) as $ev) {
                        if (mb_stripos($ev['title'], $hint) !== false) { $hit = $ev; break; }
                    }
                    if ($hit) {
                        $getAv->execute([$hit['id'], $lid]);
                        if ($getAv->fetchColumn() === false && !leader_busy((int)$hit['id'], $lid)) {
                            $pdo->prepare("INSERT INTO leader_availability (event_id, leader_id, status) VALUES (?, ?, 'yes')")->execute([$hit['id'], $lid]);
                        }
                    } else {
                        $rep['warnings'][] = fmt_date($date) . ": «{$hint}» passt zu keinem offenen Event an diesem Tag, Hinweis ignoriert.";
                    }
                }
                sync_leader_day($lid, $date, true);
            }
        }
        if ($mode === 'replace') {
            $leaders = $pdo->query("SELECT id, name, kuerzel FROM leaders WHERE role = 'leiter' AND kuerzel <> ''")->fetchAll();
            $inFile = array_flip(array_filter($dates, fn($d) => $d >= $today));
            $grp = $pdo->prepare('SELECT 1 FROM group_leaders g JOIN events e ON e.id = g.event_id WHERE g.leader_id = ? AND e.date = ? AND e.status <> \'cancelled\'');
            foreach ($leaders as $l) {
                $lid = (int)$l['id'];
                $locked = locked_days($lid);
                foreach ($ldBefore as $row) {
                    if ($row['leader_id'] !== $lid || !isset($inFile[$row['date']]) || isset($want[$lid][$row['date']])) continue;
                    $d = $row['date'];
                    if (isset($locked[$d])) { $rep['kept'][] = fmt_date($d) . ": {$l['kuerzel']} ist fest eingeplant (Sperrfrist), bleibt. Austragen nur per Abmelde-Anfrage."; continue; }
                    $grp->execute([$lid, $d]);
                    if ($grp->fetchColumn()) { $rep['kept'][] = fmt_date($d) . ": {$l['kuerzel']} leitet schon eine Gruppe, bleibt."; continue; }
                    $delDay->execute([$lid, $d]);
                    sync_leader_day($lid, $d, false);
                }
            }
        }
        [$avAfter, $ldAfter] = kal_snapshot($from, $to);
        foreach ($avAfter as $k => $r) if (!isset($avBefore[$k]) || $avBefore[$k]['status'] !== $r['status']) $rep['av_add'][] = $r + ['old' => $avBefore[$k] ?? null];
        foreach ($avBefore as $k => $r) if (!isset($avAfter[$k])) $rep['av_del'][] = $r;
        foreach ($ldAfter as $k => $r) if (!isset($ldBefore[$k])) $rep['ld_add'][] = $r;
        foreach ($ldBefore as $k => $r) if (!isset($ldAfter[$k])) $rep['ld_del'][] = $r;

        // Hinweise zu gewünschten Tagen, an denen ein Event nicht eingetragen wurde
        $evs = $pdo->prepare("SELECT * FROM events WHERE date = ? AND status <> 'cancelled' ORDER BY time_text, id");
        $names = array_column($pdo->query('SELECT id, kuerzel FROM leaders')->fetchAll(), 'kuerzel', 'id');
        foreach ($want as $lid => $days) {
            foreach ($days as $date => $hint) {
                $evs->execute([$date]);
                foreach ($evs->fetchAll() as $ev) {
                    $getAv->execute([$ev['id'], $lid]);
                    $s = $getAv->fetchColumn();
                    if ($s === 'yes') continue;
                    $what = fmt_date($date) . ' ' . $ev['title'] . ': ' . $names[$lid];
                    if ($s === 'no') $rep['warnings'][] = "$what hat «kann nicht» gemeldet, bleibt so.";
                    elseif (deadline_passed($ev)) $rep['warnings'][] = "$what nicht eingetragen, Anmeldeschluss ist vorbei (bitte im Plan von Hand).";
                    elseif ($o = leader_busy((int)$ev['id'], $lid)) $rep['warnings'][] = "$what nicht eingetragen, zeitgleich mit «{$o['title']}» (keine Doppelbuchung). Für das andere Event: «{$names[$lid]} (" . $ev['title'] . ')» schreiben.';
                }
            }
        }
        if ($apply) {
            $pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute([KAL_UNDO, json_encode([
                'at' => date('Y-m-d H:i'), 'by' => $by['name'] ?? '',
                'av_add' => array_map(fn($r) => [$r['event_id'], $r['leader_id'], $r['status'], $r['old']], $rep['av_add']),
                'av_del' => array_map(fn($r) => [$r['event_id'], $r['leader_id'], $r['status'], $r['note']], $rep['av_del']),
                'ld_add' => array_map(fn($r) => [$r['leader_id'], $r['date']], $rep['ld_add']),
                'ld_del' => array_map(fn($r) => [$r['leader_id'], $r['date']], $rep['ld_del']),
            ], JSON_UNESCAPED_UNICODE)]);
            $pdo->commit();
        } else {
            $pdo->rollBack();
        }
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
    $rep['warnings'] = array_values(array_unique($rep['warnings']));
    return $rep;
}

/** Info zum letzten Import (für «rückgängig») oder null */
function kalender_undo_info(): ?array
{
    $j = json_decode(setting(KAL_UNDO), true);
    return is_array($j) ? $j : null;
}

/** Letzten Import zurücknehmen. Gruppen-Zuteilungen, die seither gemacht wurden, bleiben. */
function kalender_undo(): int
{
    $u = kalender_undo_info();
    if (!$u) return 0;
    $pdo = db();
    $n = 0;
    $pdo->beginTransaction();
    $grp = $pdo->prepare('SELECT 1 FROM group_leaders WHERE event_id = ? AND leader_id = ?');
    foreach ($u['av_add'] as [$eid, $lid, $status, $old]) {
        $grp->execute([$eid, $lid]);
        if ($grp->fetchColumn()) continue;
        if ($old) {
            $n += $pdo->prepare('UPDATE leader_availability SET status = ?, note = ? WHERE event_id = ? AND leader_id = ? AND status = ?')
                ->execute([$old['status'], $old['note'], $eid, $lid, $status]) ? 1 : 0;
        } else {
            $st = $pdo->prepare('DELETE FROM leader_availability WHERE event_id = ? AND leader_id = ? AND status = ?');
            $st->execute([$eid, $lid, $status]);
            $n += $st->rowCount();
        }
    }
    foreach ($u['av_del'] as [$eid, $lid, $status, $note]) {
        $st = $pdo->prepare('INSERT OR IGNORE INTO leader_availability (event_id, leader_id, status, note) SELECT ?, ?, ?, ? WHERE EXISTS (SELECT 1 FROM events WHERE id = ?)');
        $st->execute([$eid, $lid, $status, $note, $eid]);
        $n += $st->rowCount();
    }
    foreach ($u['ld_add'] as [$lid, $date]) {
        $st = $pdo->prepare('DELETE FROM leader_dates WHERE leader_id = ? AND date = ?');
        $st->execute([$lid, $date]);
        $n += $st->rowCount();
    }
    foreach ($u['ld_del'] as [$lid, $date]) {
        $st = $pdo->prepare('INSERT OR IGNORE INTO leader_dates (leader_id, date) SELECT ?, ? WHERE EXISTS (SELECT 1 FROM leaders WHERE id = ?)');
        $st->execute([$lid, $date, $lid]);
        $n += $st->rowCount();
    }
    $pdo->prepare('DELETE FROM settings WHERE key = ?')->execute([KAL_UNDO]);
    $pdo->commit();
    return $n;
}
