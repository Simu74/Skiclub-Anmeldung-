<?php
// Version 2.0: Ablauf eines Events für den Hauptleiter.
// Freigeben → Hinweis an Eltern und Leiter, Erinnerung an Familien ohne Antwort,
// nach dem Training Präsenzliste (J+S) per E-Mail, Prüfung ob alle Gruppen die Präsenz gemeldet haben.
// WhatsApp wird nicht automatisch versendet (Entscheid Simon): die App bereitet Texte vor, versendet wird per Knopf.

declare(strict_types=1);

/** Einstellungen für Erinnerung und Abschluss, mit Standardwerten. */
function workflow_settings(): array
{
    return [
        'reminder_hours' => max(1, (int)setting('reminder_hours', '24')),   // so viele Stunden vor Anmeldeschluss erinnern
        'reminder_mail'  => setting('reminder_mail', '1') === '1',          // E-Mail-Erinnerung automatisch senden
        'reminder_push'  => setting('reminder_push', '1') === '1',          // Push-Erinnerung an Eltern ohne Antwort
        'report_hours'   => max(0, (int)setting('report_hours', '2')),      // so viele Stunden nach Trainingsende Präsenzliste senden
        'report_emails'  => setting('report_emails', ''),                    // Empfänger, durch Komma getrennt
        'lock_days'      => max(0, (int)setting('lock_days', '7')),
        'presence_push'  => (int)setting('presence_push', '1'),             // Push an Leiter ohne Präsenz: Stunden nach Trainingsende, -1 = aus          // so viele Tage vor dem Event können Leiter sich nicht mehr selbst austragen
    ];
}

/** Gültige E-Mail-Adressen aus einer Liste «a@x.ch, b@y.ch». */
function email_list(string $list): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', $list) as $m) {
        if (($m = clean_email($m)) !== '') $out[] = $m;
    }
    return array_values(array_unique($out));
}

/** Familien mit aktiven Kindern, die für das Event noch nicht geantwortet haben (Verletzt zählt nicht als Antwort). */
function silent_families(int $eventId): array
{
    $st = db()->prepare("SELECT * FROM families f WHERE NOT EXISTS (SELECT 1 FROM registrations r JOIN kids k ON k.id = r.kid_id
        WHERE r.event_id = :e AND k.family_id = f.id AND r.reason <> 'Verletzt')
        AND EXISTS (SELECT 1 FROM kids k WHERE k.family_id = f.id AND k.active = 1
            AND NOT EXISTS (SELECT 1 FROM registrations r WHERE r.event_id = :e AND r.kid_id = k.id AND r.reason = 'Verletzt')) ORDER BY name");
    $st->execute(['e' => $eventId]);
    return $st->fetchAll();
}

/**
 * Offene Anmeldungen einer Familie: freigegeben, Anmeldeschluss nicht vorbei, mindestens ein Kind zugelassen
 * und nicht verletzt, und noch keine Antwort (automatische Abmeldung wegen Verletzung zählt nicht).
 */
function family_open_events(int $familyId): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM kids WHERE family_id = ? AND active = 1');
    $st->execute([$familyId]);
    $kids = $st->fetchAll();
    if (!$kids) return [];
    $st = $pdo->prepare("SELECT e.* FROM events e WHERE e.status = 'open' AND e.deadline > datetime('now', 'localtime')
        AND NOT EXISTS (SELECT 1 FROM registrations r JOIN kids k ON k.id = r.kid_id WHERE r.event_id = e.id AND k.family_id = ? AND r.reason <> 'Verletzt')
        ORDER BY e.deadline, e.date");
    $st->execute([$familyId]);
    return array_values(array_filter($st->fetchAll(), function ($ev) use ($kids) {
        foreach ($kids as $k) {
            if ((int)$k['skill'] >= (int)$ev['min_skill'] && !kid_injured($k, $ev['date'])) return true;
        }
        return false;
    }));
}

/** Push-Erinnerung an Eltern, die für dieses Event noch nicht geantwortet haben. Gibt die Anzahl Zustellungen zurück. */
function send_reminder_push(array $ev): int
{
    $pdo = db();
    $pdo->prepare("UPDATE events SET push_reminder_at = datetime('now', 'localtime') WHERE id = ?")->execute([(int)$ev['id']]);
    $msgs = [];
    $open = [];
    foreach ($pdo->query('SELECT s.*, p.token, p.family_id FROM push_subs s JOIN parents p ON p.id = s.parent_id') as $s) {
        $fid = (int)$s['family_id'];
        $open[$fid] ??= family_open_events($fid);
        if (!in_array((int)$ev['id'], array_map('intval', array_column($open[$fid], 'id')), true)) continue;
        $msgs[] = [$s, [
            'title' => '⏰ Anmeldung nicht vergessen: ' . $ev['title'],
            'body'  => fmt_date($ev['date']) . ' · Anmeldeschluss ' . fmt_deadline($ev['deadline']),
            'url'   => base_url() . '/?f=' . $s['token'] . '#e' . (int)$ev['id'],
            'badge' => count($open[$fid]),
            'tag'   => 'event-' . (int)$ev['id'],
        ]];
    }
    return push_send($msgs);
}

/** Zeitpunkt (Unix) des Trainingsendes: Endzeit aus «13:00–16:00», sonst Start + 3 h, sonst 18:00. */
function event_end_ts(array $ev): int
{
    $day = strtotime($ev['date']);
    $r = time_range((string)$ev['time_text']);
    if ($r && $r[1] !== null) return $day + $r[1] * 60;
    if ($r) return $day + ($r[0] + 180) * 60;
    return $day + 18 * 3600;
}

/** Event als freigegeben markieren (für den Hinweis «Neu» bei Eltern und Leitern). */
function publish_event(int $id): void
{
    // Push-Mitteilung nur beim ersten Freigeben (nicht nach Zurückziehen und erneutem Freigeben)
    $st = db()->prepare('SELECT published_at FROM events WHERE id = ?');
    $st->execute([$id]);
    if (!$st->fetchColumn()) push_new_event($id);
    db()->prepare("UPDATE events SET status = 'open', published_at = COALESCE(published_at, datetime('now', 'localtime')) WHERE id = ?")->execute([$id]);
    apply_injuries(null, $id);
}

/**
 * Neu freigegebene Events seit dem letzten Besuch (für das Hinweis-Fenster) und Besuch merken.
 * $who = 'parents' oder 'leaders'. Leiter (Rolle «leiter») und Eltern sehen nur freigegebene, kommende Events.
 */
function new_events_since_last_visit(string $who, int $id): array
{
    $table = $who === 'parents' ? 'parents' : 'leaders';
    $st = db()->prepare("SELECT seen_at FROM $table WHERE id = ?");
    $st->execute([$id]);
    $seen = $st->fetchColumn();
    $new = [];
    if ($seen) {
        $q = db()->prepare("SELECT * FROM events WHERE status = 'open' AND published_at > ? AND date >= date('now', 'localtime') ORDER BY date");
        $q->execute([$seen]);
        $new = $q->fetchAll();
    }
    db()->prepare("UPDATE $table SET seen_at = datetime('now', 'localtime') WHERE id = ?")->execute([$id]);
    return $new;
}

/**
 * Präsenz eines Events: wer war da, wer war krank/verletzt, welche Leiter haben geleitet,
 * und welche Gruppen haben die Präsenz noch nicht gemeldet.
 */
function presence_report(array $ev): array
{
    $pdo = db();
    $id = (int)$ev['id'];
    $groups = event_groups($ev);
    $leaders = array_column($pdo->query('SELECT id, name, phone FROM leaders')->fetchAll(), null, 'id');

    $present = [];
    $absent = [];        // angemeldet, aber nicht da
    $missing = [];       // Gruppen ohne Präsenzmeldung: [group_no => leader|null]
    $led = [];
    $list = $groups ?: [0 => ['leader_id' => null, 'kids' => registered_kids($id)]];
    foreach ($list as $g => $grp) {
        $reported = false;
        foreach ($grp['kids'] as $k) {
            if ($k['attended'] !== null) $reported = true;
        }
        $leader = $leaders[$grp['leader_id']] ?? null;
        if ($leader) $led[$leader['id']]['groups'][] = $g;
        if ($leader) $led[$leader['id']]['name'] = $leader['name'];
        if (!$reported && $grp['kids']) {
            $missing[$g] = $leader;
            continue;
        }
        foreach ($grp['kids'] as $k) {
            $row = $k + ['group_no' => $g];
            if ((int)$k['attended'] === 1) $present[] = $row; else $absent[] = $row;
        }
    }
    if (!$groups) {
        // Ohne Gruppen: die Leiter aus dem Leiterplan
        $st = $pdo->prepare("SELECT l.id, l.name FROM leader_availability a JOIN leaders l ON l.id = a.leader_id WHERE a.event_id = ? AND a.status = 'yes' AND l.role = 'leiter' ORDER BY l.name");
        $st->execute([$id]);
        foreach ($st as $l) $led[$l['id']] = ['name' => $l['name'], 'groups' => []];
    }
    $st = $pdo->prepare("SELECT k.first_name, k.birth_year, f.name AS family_name, r.reason, k.injured_note FROM registrations r
        JOIN kids k ON k.id = r.kid_id JOIN families f ON f.id = k.family_id
        WHERE r.event_id = ? AND r.status = 'out' AND r.reason IN ('Krank', 'Verletzt') ORDER BY r.reason, f.name, k.first_name");
    $st->execute([$id]);
    $sick = $st->fetchAll();
    $sortName = fn($a, $b) => [$a['family_name'], $a['first_name']] <=> [$b['family_name'], $b['first_name']];
    usort($present, $sortName);
    usort($absent, $sortName);
    $leaderNames = array_map(fn($x) => $x['name'] . (array_filter($x['groups']) ? ' (Gruppe ' . implode(', ', array_filter($x['groups'])) . ')' : ''), array_values($led));
    return ['present' => $present, 'absent' => $absent, 'sick' => $sick, 'leaders' => $leaderNames,
        'missing' => $missing, 'groups' => count($list), 'complete' => !$missing && ($present || $absent)];
}

/** Präsenzliste als Text (E-Mail). */
function presence_report_text(array $ev, array $rep): string
{
    global $config;
    $l = [];
    $l[] = 'Präsenzliste ' . $ev['title'] . ', ' . fmt_date($ev['date']) . ' ' . date('Y', strtotime($ev['date'])) . ($ev['time_text'] !== '' ? ', ' . $ev['time_text'] : '');
    if ($ev['place'] !== '') $l[] = 'Ort: ' . $ev['place'];
    $l[] = '';
    if ($rep['missing']) {
        $l[] = 'ACHTUNG: Präsenz noch nicht gemeldet von ' . implode(', ', array_map(
            fn($g, $ld) => ($g ? "Gruppe $g" : 'allen Kindern') . ($ld ? ' (' . $ld['name'] . ')' : ''), array_keys($rep['missing']), $rep['missing'])) . '.';
        $l[] = '';
    }
    $l[] = 'Anwesend (' . count($rep['present']) . '):';
    foreach ($rep['present'] as $k) $l[] = '- ' . $k['first_name'] . ' ' . $k['family_name'] . ', ' . $k['birth_year'];
    if ($rep['absent']) {
        $l[] = '';
        $l[] = 'Angemeldet, aber nicht da (' . count($rep['absent']) . '):';
        foreach ($rep['absent'] as $k) $l[] = '- ' . $k['first_name'] . ' ' . $k['family_name'];
    }
    if ($rep['sick']) {
        $l[] = '';
        $l[] = 'Krank oder verletzt (' . count($rep['sick']) . '):';
        foreach ($rep['sick'] as $k) $l[] = '- ' . $k['first_name'] . ' ' . $k['family_name'] . ': ' . $k['reason'] . ($k['reason'] === 'Verletzt' && $k['injured_note'] !== '' ? ' (' . $k['injured_note'] . ')' : '');
    }
    $l[] = '';
    $l[] = 'Leiter (' . count($rep['leaders']) . '):';
    foreach ($rep['leaders'] as $n) $l[] = '- ' . $n;
    $l[] = '';
    $l[] = 'Event in der App: ' . base_url() . '/admin/event.php?id=' . (int)$ev['id'] . '&tab=abschluss';
    $l[] = $config['site_name'] . ' · Version ' . APP_VERSION;
    return implode("\n", $l);
}

/** Präsenzliste an die eingestellten Empfänger senden. Gibt die Anzahl erfolgreicher E-Mails zurück. */
function send_presence_report(array $ev): int
{
    global $config;
    $to = email_list(workflow_settings()['report_emails']);
    $rep = presence_report($ev);
    // Vorlage «Präsenzliste» aus der Kommunikation (Betreff und Text änderbar)
    $tpl = msg_template_by_key('praesenz') ?? ['subject' => 'Präsenzliste {titel} {datum}', 'body' => '{liste_praesenz}'];
    $vars = ['titel' => $ev['title'], 'datum' => fmt_date($ev['date']), 'zeit' => $ev['time_text'], 'ort' => $ev['place'],
        'liste_praesenz' => presence_report_text($ev, $rep), 'klub' => $config['site_name']];
    $subject = fill_template($tpl['subject'], $vars) . ($rep['missing'] ? ' (unvollständig)' : '');
    $body = fill_template($tpl['body'], $vars);
    $n = 0;
    foreach ($to as $m) {
        if (send_mail($m, $subject, $body)) $n++;
    }
    db()->prepare("UPDATE events SET report_sent_at = datetime('now', 'localtime') WHERE id = ?")->execute([(int)$ev['id']]);
    return $n;
}

/** E-Mail-Erinnerung an Familien ohne Antwort (zuständiger Elternteil, sonst alle mit E-Mail). [gesendet, ohne E-Mail] */
function send_reminder_mails(array $ev): array
{
    global $config;
    $sent = 0;
    $noMail = 0;
    foreach (silent_families((int)$ev['id']) as $f) {
        $to = [];
        $duty = duty_parent((int)$f['id'], $ev['date']);
        foreach (family_parents((int)$f['id']) as $p) {
            if ($p['email'] !== '' && (!$duty || (int)$p['id'] === $duty)) $to[] = $p;
        }
        if (!$to) { $noMail++; continue; }
        foreach ($to as $p) {
            $body = 'Hallo ' . parent_name($p, $f['name']) . "\n\nDenkt ihr an die Anmeldung für «{$ev['title']}» am " . fmt_date($ev['date'])
                . '? Anmeldeschluss: ' . fmt_deadline($ev['deadline']) . "\n\n" . parent_link($p) . "\n\n" . $config['site_name'];
            if (send_mail($p['email'], 'Erinnerung: ' . $ev['title'] . ' ' . fmt_date($ev['date']), $body)) $sent++;
        }
    }
    db()->prepare("UPDATE events SET reminder_sent_at = datetime('now', 'localtime') WHERE id = ?")->execute([(int)$ev['id']]);
    return [$sent, $noMail];
}

/**
 * Leiter, deren Gruppe die Präsenz noch nicht gemeldet hat: [leader_id => ['name' => …, 'groups' => [..]]].
 * Ohne Gruppen: alle eingeplanten Leiter (Rolle «leiter»), solange niemand die Präsenz gemeldet hat.
 */
function presence_missing_leaders(array $ev, ?array $rep = null): array
{
    $rep ??= presence_report($ev);
    $out = [];
    foreach ($rep['missing'] as $g => $l) {
        if ($l) {
            $out[(int)$l['id']]['name'] = $l['name'];
            $out[(int)$l['id']]['groups'][] = (int)$g;
        } elseif ((int)$g === 0) {
            $st = db()->prepare("SELECT l.id, l.name FROM leader_availability a JOIN leaders l ON l.id = a.leader_id WHERE a.event_id = ? AND a.status = 'yes' AND l.role = 'leiter'");
            $st->execute([(int)$ev['id']]);
            foreach ($st as $x) $out[(int)$x['id']] = ['name' => $x['name'], 'groups' => []];
        }
    }
    return $out;
}

/** Leiter mit eingeschalteten Mitteilungen (Anzahl Geräte pro Leiter) */
function leader_push_devices(array $leaderIds): array
{
    if (!$leaderIds) return [];
    $st = db()->query('SELECT leader_id, COUNT(*) AS n FROM push_subs WHERE leader_id IN (' . implode(',', array_map('intval', $leaderIds)) . ') GROUP BY leader_id');
    return array_map('intval', array_column($st->fetchAll(), 'n', 'leader_id'));
}

/**
 * Push-Erinnerung an Leiter, die die Präsenz ihrer Gruppe noch nicht erfasst haben.
 * $onlyLeader: nur diesen Leiter erinnern (Knopf beim Hauptleiter). Gibt die Anzahl Zustellungen zurück.
 */
function send_presence_push(array $ev, ?int $onlyLeader = null): int
{
    $pdo = db();
    $id = (int)$ev['id'];
    if ($onlyLeader === null) {
        $pdo->prepare("UPDATE events SET presence_push_at = datetime('now', 'localtime') WHERE id = ?")->execute([$id]);
    }
    if (!push_available()) return 0;
    $missing = presence_missing_leaders($ev);
    if ($onlyLeader !== null) $missing = array_intersect_key($missing, [$onlyLeader => 1]);
    if (!$missing) return 0;
    $st = $pdo->query('SELECT * FROM push_subs WHERE leader_id IN (' . implode(',', array_keys($missing)) . ')');
    $msgs = [];
    foreach ($st as $s) {
        $grp = array_filter($missing[(int)$s['leader_id']]['groups'] ?? []);
        $msgs[] = [$s, [
            'title' => '✅ Präsenz erfassen: ' . $ev['title'],
            'body'  => fmt_date($ev['date']) . ($grp ? ' · Gruppe ' . implode(', ', $grp) : '') . '. Bitte noch kurz eintragen, wer da war. Danke!',
            'url'   => base_url() . '/admin/event.php?id=' . $id . '&tab=praesenz',
            'tag'   => 'praesenz-' . $id,
        ]];
    }
    return push_send($msgs);
}

/** Ist die Push-Erinnerung an Leiter ohne Präsenz fällig? */
function presence_push_due(array $ev, ?int $now = null): bool
{
    $h = workflow_settings()['presence_push'];
    return $h >= 0 && $ev['status'] === 'open' && ($now ?? time()) >= event_end_ts($ev) + $h * 3600;
}

/** Ist die Erinnerung für dieses Event fällig (Zeitfenster vor Anmeldeschluss)? */
function reminder_due(array $ev, ?int $now = null): bool
{
    $now ??= time();
    $dl = strtotime($ev['deadline']);
    return $ev['status'] === 'open' && $now < $dl && $now >= $dl - workflow_settings()['reminder_hours'] * 3600;
}

/** Ist die Präsenzliste fällig? */
function report_due(array $ev, ?int $now = null): bool
{
    return $ev['status'] === 'open' && ($now ?? time()) >= event_end_ts($ev) + workflow_settings()['report_hours'] * 3600;
}

/**
 * Zeitgesteuerte Aufgaben: E-Mail-Erinnerungen und Präsenzlisten.
 * Läuft über cron.php (geplante Aufgabe bei alwaysdata) und zur Sicherheit auch beim Öffnen der App (höchstens alle 10 Minuten).
 * @return string[] Protokoll
 */
function run_due_tasks(bool $force = false): array
{
    $log = [];
    if (!$force && time() - (int)setting('tasks_last_run', '0') < 600) {
        return $log;
    }
    set_setting('tasks_last_run', (string)time());
    $ws = workflow_settings();
    $pdo = db();
    if ($ws['reminder_mail']) {
        foreach ($pdo->query("SELECT * FROM events WHERE status = 'open' AND reminder_sent_at IS NULL AND deadline > datetime('now', 'localtime')")->fetchAll() as $ev) {
            if (!reminder_due($ev)) continue;
            [$sent, $noMail] = send_reminder_mails($ev);
            $log[] = "Erinnerung {$ev['title']} {$ev['date']}: $sent E-Mails, $noMail Familien ohne E-Mail";
        }
    }
    if ($ws['reminder_push']) {
        foreach ($pdo->query("SELECT * FROM events WHERE status = 'open' AND push_reminder_at IS NULL AND deadline > datetime('now', 'localtime')")->fetchAll() as $ev) {
            if (!reminder_due($ev)) continue;
            $n = send_reminder_push($ev);
            $log[] = "Push-Erinnerung {$ev['title']} {$ev['date']}: $n Mitteilungen";
        }
    }
    if ($ws['presence_push'] >= 0) {
        foreach ($pdo->query("SELECT * FROM events WHERE status = 'open' AND presence_push_at IS NULL AND closed_at IS NULL AND date <= date('now', 'localtime') AND date >= date('now', 'localtime', '-3 days')")->fetchAll() as $ev) {
            if (!presence_push_due($ev)) continue;
            $n = send_presence_push($ev);
            $log[] = "Präsenz-Erinnerung Leiter {$ev['title']} {$ev['date']}: $n Mitteilungen";
        }
    }
    if ($ws['report_emails'] !== '') {
        foreach ($pdo->query("SELECT * FROM events WHERE status = 'open' AND report_sent_at IS NULL AND date <= date('now', 'localtime') AND date >= date('now', 'localtime', '-14 days')")->fetchAll() as $ev) {
            if (!report_due($ev)) continue;
            $n = send_presence_report($ev);
            $log[] = "Präsenzliste {$ev['title']} {$ev['date']}: an $n Empfänger";
        }
    }
    return $log;
}

/**
 * Aufgaben für den Hauptleiter auf der Event-Übersicht: Erinnerung fällig, Präsenz fehlt, Event abschliessen.
 * @return array<array{event:array, kind:string, text:string, href:string}>
 */
function head_todos(): array
{
    $todos = [];
    $pdo = db();
    foreach ($pdo->query("SELECT * FROM events WHERE status = 'open' AND closed_at IS NULL AND date >= date('now', 'localtime', '-14 days') ORDER BY date")->fetchAll() as $ev) {
        $id = (int)$ev['id'];
        if (reminder_due($ev) && ($n = count(silent_families($id)))) {
            $todos[] = ['event' => $ev, 'kind' => 'reminder', 'text' => "$n Familien ohne Antwort: jetzt erinnern", 'href' => "event.php?id=$id&tab=anmeldungen"];
        }
        if (time() >= event_end_ts($ev)) {
            $rep = presence_report($ev);
            if ($rep['missing']) {
                $todos[] = ['event' => $ev, 'kind' => 'presence', 'text' => 'Präsenz fehlt von ' . count($rep['missing']) . ' ' . (count($rep['missing']) === 1 ? 'Gruppe' : 'Gruppen') . ': Leiter erinnern', 'href' => "event.php?id=$id&tab=abschluss"];
            } else {
                $todos[] = ['event' => $ev, 'kind' => 'close', 'text' => 'Präsenz komplett: Liste prüfen und Event abschliessen', 'href' => "event.php?id=$id&tab=abschluss"];
            }
        }
    }
    // Abmelde-Anfragen der Leiter zuoberst
    $req = [];
    foreach (open_leave_requests() as $eid => $rows) {
        $st = $pdo->prepare('SELECT * FROM events WHERE id = ?');
        $st->execute([$eid]);
        if (!($ev = $st->fetch())) continue;
        foreach ($rows as $r) {
            $req[] = ['event' => $ev, 'kind' => 'request', 'text' => $r['name'] . ' möchte sich abmelden: ' . $r['reason'], 'href' => "plan.php#e$eid"];
        }
    }
    return array_merge($req, $todos);
}

// ---------- Änderungssperre für Leiter (Simon 05.12.2026)
// Bis X Tage vor dem Event ändern Leiter frei. Danach: zusätzlich eintragen geht immer,
// austragen nur per «Abmeldung anfragen» mit Grund; der Hauptleiter nimmt an oder lehnt ab.

/** Liegt das Event innerhalb der Sperrfrist? */
function plan_locked(array $ev): bool
{
    $days = workflow_settings()['lock_days'];
    return $days > 0 && $ev['date'] <= date('Y-m-d', strtotime("+$days days"));
}

/** Tage, an denen der Leiter in der Sperrfrist fest eingeplant ist: [date => true] */
function locked_days(int $leaderId): array
{
    $days = workflow_settings()['lock_days'];
    if ($days <= 0) return [];
    $st = db()->prepare("SELECT DISTINCT e.date FROM leader_availability a JOIN events e ON e.id = a.event_id
        WHERE a.leader_id = ? AND a.status = 'yes' AND e.status <> 'cancelled' AND e.date >= date('now', 'localtime') AND e.date <= ?");
    $st->execute([$leaderId, date('Y-m-d', strtotime("+$days days"))]);
    return array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
}

/** Letzte Abmelde-Anfrage eines Leiters für ein Event (oder null) */
function leave_request(int $eventId, int $leaderId): ?array
{
    $st = db()->prepare('SELECT * FROM leader_requests WHERE event_id = ? AND leader_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$eventId, $leaderId]);
    return $st->fetch() ?: null;
}

/** Offene Anfragen [event_id => [rows mit name]] */
function open_leave_requests(?int $eventId = null): array
{
    $sql = "SELECT r.*, l.name FROM leader_requests r JOIN leaders l ON l.id = r.leader_id WHERE r.status = 'open'" . ($eventId ? ' AND r.event_id = ?' : '') . ' ORDER BY r.id';
    $st = db()->prepare($sql);
    $st->execute($eventId ? [$eventId] : []);
    $out = [];
    foreach ($st as $r) $out[(int)$r['event_id']][] = $r;
    return $out;
}

function create_leave_request(array $ev, array $leader, string $reason): void
{
    db()->prepare("INSERT INTO leader_requests (event_id, leader_id, reason, status, created_at) VALUES (?, ?, ?, 'open', datetime('now', 'localtime'))")
        ->execute([$ev['id'], $leader['id'], $reason]);
}

/** Hauptleiter entscheidet. Angenommen: Leiter ist ausgetragen («kann nicht» mit Grund), Gruppe wieder offen. */
function decide_leave_request(int $reqId, bool $accept, array $head): ?array
{
    $pdo = db();
    $st = $pdo->prepare("SELECT r.*, e.title, e.date FROM leader_requests r JOIN events e ON e.id = r.event_id WHERE r.id = ? AND r.status = 'open'");
    $st->execute([$reqId]);
    $r = $st->fetch();
    if (!$r) return null;
    $pdo->prepare("UPDATE leader_requests SET status = ?, decided_by = ?, decided_at = datetime('now', 'localtime') WHERE id = ?")
        ->execute([$accept ? 'accepted' : 'declined', $head['id'], $reqId]);
    if ($accept) {
        $pdo->prepare("INSERT INTO leader_availability (event_id, leader_id, status, note) VALUES (?, ?, 'no', ?)
            ON CONFLICT (event_id, leader_id) DO UPDATE SET status = 'no', note = excluded.note")->execute([$r['event_id'], $r['leader_id'], mb_substr($r['reason'], 0, 200)]);
        $pdo->prepare('UPDATE group_leaders SET leader_id = NULL WHERE event_id = ? AND leader_id = ?')->execute([$r['event_id'], $r['leader_id']]);
        sync_plan_to_calendar((int)$r['event_id'], (int)$r['leader_id']);
    }
    push_to_leader((int)$r['leader_id'], $accept ? 'Abmeldung angenommen' : 'Abmeldung abgelehnt',
        fmt_date($r['date']) . ' ' . $r['title'] . ($accept ? ': du bist ausgetragen.' : ': bitte melde dich bei ' . $head['name'] . '.'), '/admin/plan.php#e' . (int)$r['event_id'], 'req-' . (int)$r['event_id']);
    return $r;
}

/**
 * Termine eines Leiters (eingetragen oder einer Gruppe zugeteilt), mit Gruppennummern unter 'groups'.
 * $from/$to im Format Y-m-d; $limit 0 = alle.
 */
function leader_termine(int $leaderId, string $from, string $to, int $limit = 0): array
{
    $st = db()->prepare("SELECT e.*, (SELECT GROUP_CONCAT(g.group_no) FROM group_leaders g WHERE g.event_id = e.id AND g.leader_id = :l) AS groups
        FROM events e WHERE e.status <> 'cancelled' AND e.status <> 'draft' AND e.date BETWEEN :f AND :t AND (
            EXISTS (SELECT 1 FROM leader_availability a WHERE a.event_id = e.id AND a.leader_id = :l AND a.status = 'yes')
            OR EXISTS (SELECT 1 FROM group_leaders g WHERE g.event_id = e.id AND g.leader_id = :l))
        ORDER BY e.date, e.time_text" . ($limit ? ' LIMIT ' . (int)$limit : ''));
    $st->execute(['l' => $leaderId, 'f' => $from, 't' => $to]);
    return $st->fetchAll();
}

/** Ein Termin als Zeile mit Datums-Kachel (Einstellungen und «Meine Termine») */
function render_termin(array $ev, bool $link = true): void
{
    $ts = strtotime($ev['date']);
    $wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int)date('w', $ts)];
    $sub = array_filter([$ev['time_text'], $ev['place']]);
    ?>
  <<?= $link ? 'a href="event.php?id=' . (int)$ev['id'] . '"' : 'div' ?> class="termin<?= $ev['date'] < date('Y-m-d') ? ' past' : '' ?>">
    <span class="tdate"><span class="twd"><?= $wd ?></span><span class="tday"><?= date('j', $ts) ?></span><span class="tmon"><?= e(mb_substr(MONTHS[(int)date('n', $ts)], 0, 3)) ?></span></span>
    <span class="tbody"><b><?= e($ev['title']) ?></b>
      <?php if ($sub): ?><span class="note"><?= e(implode(' · ', $sub)) ?></span><?php endif ?>
      <?php if ($ev['meeting'] !== ''): ?><span class="note">Treffpunkt: <?= e($ev['meeting']) ?></span><?php endif ?></span>
    <?php if (!empty($ev['groups'])): ?><span class="pill">Gruppe <?= e(str_replace(',', ', ', $ev['groups'])) ?></span><?php endif ?>
  </<?= $link ? 'a' : 'div' ?>>
<?php
}

/** Geheimer Schlüssel für cron.php (wird beim ersten Mal erzeugt). */
function cron_key(): string
{
    $k = setting('cron_key');
    if ($k === '') {
        $k = bin2hex(random_bytes(12));
        set_setting('cron_key', $k);
    }
    return $k;
}

/** Persönlicher Kalender-Link eines Leiters (wird beim ersten Mal erzeugt). */
function leader_cal_link(array $leader): string
{
    $t = (string)($leader['cal_token'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $t)) {
        $t = bin2hex(random_bytes(16));
        db()->prepare('UPDATE leaders SET cal_token = ? WHERE id = ?')->execute([$t, $leader['id']]);
    }
    return base_url() . '/verfuegbar.php?t=' . $t;
}

/** Leiter, die am Datum im Kalender als verfügbar eingetragen sind: [leader_id => true] */
function available_leaders(string $date): array
{
    $st = db()->prepare('SELECT leader_id FROM leader_dates WHERE date = ?');
    $st->execute([$date]);
    return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
}

/** Verfügbarkeiten für mehrere Daten: [date => [leader_id => true]] */
function available_by_date(array $dates): array
{
    $out = [];
    if (!$dates) return $out;
    $in = implode(',', array_fill(0, count($dates), '?'));
    $st = db()->prepare("SELECT leader_id, date FROM leader_dates WHERE date IN ($in)");
    $st->execute(array_values($dates));
    foreach ($st as $r) $out[$r['date']][(int)$r['leader_id']] = true;
    return $out;
}

// ---------- Kalender und Leiterplan abgleichen
// Der Verfügbarkeits-Kalender (leader_dates) und der Leiterplan pro Event (leader_availability) sind eine Sache:
// Wer einen Tag im Kalender markiert, ist für die Events an diesem Tag eingetragen (sofern noch keine Antwort
// vorliegt und der Anmeldeschluss nicht vorbei ist). Wer sich im Leiterplan einträgt, ist an dem Tag verfügbar.

/** Events eines Tages, deren Leiterplan noch offen ist (nicht abgesagt, Anmeldeschluss nicht vorbei) */
function plan_open_events(string $date): array
{
    $st = db()->prepare("SELECT * FROM events WHERE date = ? AND status <> 'cancelled' ORDER BY time_text, id");
    $st->execute([$date]);
    return array_values(array_filter($st->fetchAll(), fn($e) => !deadline_passed($e)));
}

/** Kalender → Leiterplan für einen Leiter und Tag */
function sync_leader_day(int $leaderId, string $date, bool $available): void
{
    $pdo = db();
    $role = $pdo->prepare('SELECT role FROM leaders WHERE id = ?');
    $role->execute([$leaderId]);
    if ($role->fetchColumn() !== 'leiter') return;
    $get = $pdo->prepare('SELECT status FROM leader_availability WHERE event_id = ? AND leader_id = ?');
    foreach (plan_open_events($date) as $ev) {
        $get->execute([$ev['id'], $leaderId]);
        $cur = $get->fetchColumn();
        if ($available && $cur === false && !leader_busy((int)$ev['id'], $leaderId)) {
            $pdo->prepare("INSERT INTO leader_availability (event_id, leader_id, status) VALUES (?, ?, 'yes')")->execute([$ev['id'], $leaderId]);
        } elseif (!$available && $cur === 'yes' && !plan_locked($ev)) {
            // In der Sperrfrist bleibt der Eintrag (austragen nur per Anfrage)
            // Nicht mehr verfügbar: Eintrag entfernen, aber nicht, wenn er schon eine Gruppe leitet
            $g = $pdo->prepare('SELECT 1 FROM group_leaders WHERE event_id = ? AND leader_id = ?');
            $g->execute([$ev['id'], $leaderId]);
            if (!$g->fetchColumn()) {
                $pdo->prepare('DELETE FROM leader_availability WHERE event_id = ? AND leader_id = ?')->execute([$ev['id'], $leaderId]);
            }
        }
    }
}

/** Leiterplan → Kalender: nach «Ich leite» / «Kann nicht» / Streichen */
function sync_plan_to_calendar(int $eventId, int $leaderId): void
{
    $pdo = db();
    $st = $pdo->prepare('SELECT date FROM events WHERE id = ?');
    $st->execute([$eventId]);
    $date = $st->fetchColumn();
    if (!$date) return;
    $st = $pdo->prepare("SELECT COUNT(*) FROM leader_availability a JOIN events e ON e.id = a.event_id
        WHERE a.leader_id = ? AND e.date = ? AND a.status = 'yes' AND e.status <> 'cancelled'");
    $st->execute([$leaderId, $date]);
    if ((int)$st->fetchColumn() > 0) {
        $pdo->prepare('INSERT OR IGNORE INTO leader_dates (leader_id, date) VALUES (?, ?)')->execute([$leaderId, $date]);
    } else {
        $st = $pdo->prepare("SELECT COUNT(*) FROM leader_availability a JOIN events e ON e.id = a.event_id
            WHERE a.leader_id = ? AND e.date = ? AND a.status = 'no'");
        $st->execute([$leaderId, $date]);
        if ((int)$st->fetchColumn() > 0) {
            $pdo->prepare('DELETE FROM leader_dates WHERE leader_id = ? AND date = ?')->execute([$leaderId, $date]);
        }
    }
}

/** Neues oder verschobenes Event: Leiter, die an dem Tag im Kalender verfügbar sind, eintragen */
function sync_event_from_calendar(int $eventId): void
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM events WHERE id = ?');
    $st->execute([$eventId]);
    $ev = $st->fetch();
    if (!$ev || $ev['status'] === 'cancelled' || deadline_passed($ev)) return;
    $st = $pdo->prepare("SELECT d.leader_id FROM leader_dates d JOIN leaders l ON l.id = d.leader_id
        WHERE d.date = ? AND l.role = 'leiter'
        AND NOT EXISTS (SELECT 1 FROM leader_availability a WHERE a.event_id = ? AND a.leader_id = d.leader_id)");
    $st->execute([$ev['date'], $eventId]);
    $ins = $pdo->prepare("INSERT INTO leader_availability (event_id, leader_id, status) VALUES (?, ?, 'yes')");
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $lid) {
        if (!leader_busy($eventId, (int)$lid)) $ins->execute([$eventId, (int)$lid]);
    }
}

/** Einmalig: bisherige Einträge aus Kalender und Leiterplan zusammenführen (Update auf 2.0.0-rc.3) */
function calendar_sync_once(): void
{
    if (setting('cal_sync') !== '') return;
    $pdo = db();
    set_setting('cal_sync', date('Y-m-d H:i'));
    // Leiterplan → Kalender (kommende Events)
    $pdo->exec("INSERT OR IGNORE INTO leader_dates (leader_id, date)
        SELECT a.leader_id, e.date FROM leader_availability a JOIN events e ON e.id = a.event_id JOIN leaders l ON l.id = a.leader_id
        WHERE a.status = 'yes' AND l.role = 'leiter' AND e.status <> 'cancelled' AND e.date >= date('now', 'localtime')");
    // Kalender → Leiterplan (kommende Events mit offenem Anmeldeschluss)
    foreach ($pdo->query("SELECT id FROM events WHERE status <> 'cancelled' AND date >= date('now', 'localtime') ORDER BY date, time_text, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        sync_event_from_calendar((int)$id);
    }
}
