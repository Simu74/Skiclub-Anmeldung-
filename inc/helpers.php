<?php
declare(strict_types=1);

/** Release-Version, wird für alle Rollen unten auf jeder Seite angezeigt (Support). */
const APP_VERSION = '2.0.0-rc.22';

const EVENT_TYPES = ['off' => 'Off Snow', 'on' => 'On Snow', 'race' => 'Rennen'];
const EVENT_STATUS = ['draft' => 'Entwurf', 'open' => 'Freigegeben', 'cancelled' => 'Abgesagt'];
const WEEKDAYS = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
const MONTHS = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
const WEEKDAY_NAMES = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 0 => 'Sonntag'];
const ROLES = ['leiter' => 'Leiter', 'hauptleiter' => 'Hauptleiter', 'admin' => 'Admin'];
const ROLE_RANK = ['leiter' => 1, 'hauptleiter' => 2, 'admin' => 3];
const FEEDBACK_KINDS = ['skill' => 'Stufe', 'injury' => 'Verletzung', 'note' => 'Notiz'];
const UPLOAD_TYPES = [
    'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
    'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
];
const UPLOAD_MAX_BYTES = 10 * 1024 * 1024;

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function base_url(): string
{
    global $config;
    if ($config['base_url'] !== '') {
        return rtrim($config['base_url'], '/');
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    if (str_ends_with($dir, '/admin')) {
        $dir = substr($dir, 0, -6);
    }
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/** Persönlicher Link eines Elternteils (jeder Elternteil hat seinen eigenen). */
function parent_link(array $parent): string
{
    return base_url() . '/?f=' . $parent['token'];
}

const MAX_PARENTS = 4;

/** Elternteil zum Link-Token, mit Familienname als family_name. */
function parent_by_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $st = db()->prepare('SELECT p.*, f.name AS family_name FROM parents p JOIN families f ON f.id = p.family_id WHERE p.token = ?');
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

/** Alle Elternteile einer Familie (der zuerst erfasste zuerst). */
function family_parents(int $familyId): array
{
    $st = db()->prepare('SELECT * FROM parents WHERE family_id = ? ORDER BY id');
    $st->execute([$familyId]);
    return $st->fetchAll();
}

/** Alle Elternteile, nach Familie gruppiert. */
function parents_by_family(): array
{
    $by = [];
    foreach (db()->query('SELECT * FROM parents ORDER BY id') as $p) {
        $by[$p['family_id']][] = $p;
    }
    return $by;
}

function add_parent(int $familyId, string $name = '', string $phone = '', string $email = ''): array
{
    $token = bin2hex(random_bytes(16));
    db()->prepare('INSERT INTO parents (family_id, name, phone, email, token) VALUES (?, ?, ?, ?, ?)')
        ->execute([$familyId, mb_substr(trim($name), 0, 60), mb_substr(trim($phone), 0, 40), clean_email($email), $token]);
    return ['id' => (int)db()->lastInsertId(), 'family_id' => $familyId, 'name' => trim($name), 'phone' => trim($phone), 'email' => clean_email($email), 'token' => $token];
}

/** Neue Familie mit erstem Elternteil. families.token wird nicht mehr gebraucht, ist aber Pflichtfeld. */
function add_family(string $name, string $phone = ''): int
{
    db()->prepare('INSERT INTO families (name, phone, token) VALUES (?, ?, ?)')->execute([trim($name), trim($phone), bin2hex(random_bytes(16))]);
    $fid = (int)db()->lastInsertId();
    add_parent($fid, '', $phone);
    return $fid;
}

function clean_email(string $email): string
{
    $email = trim($email);
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 120) : '';
}

/** Name eines Elternteils für die Anzeige, z.B. «Anna» oder «Familie Imhof», wenn kein Name erfasst ist. */
function parent_name(array $parent, string $familyName = ''): string
{
    if (trim($parent['name'] ?? '') !== '') {
        return $parent['name'];
    }
    return 'Familie ' . ($familyName !== '' ? $familyName : ($parent['family_name'] ?? ''));
}

/** Telefonnummer der Familie für WhatsApp: die des zuständigen, sonst des ersten Elternteils mit Nummer. */
function first_phone(array $parents, ?int $preferId = null): ?array
{
    foreach ($parents as $p) {
        if ($preferId && (int)$p['id'] === $preferId && $p['phone'] !== '') return $p;
    }
    foreach ($parents as $p) {
        if ($p['phone'] !== '') return $p;
    }
    return null;
}

/** Wer ist in der Woche von $date für die Familie zuständig? parent_id oder null. */
function duty_parent(int $familyId, string $date): ?int
{
    $st = db()->prepare('SELECT parent_id FROM parent_duty WHERE family_id = ? AND week = ?');
    $st->execute([$familyId, week_of($date)[0]]);
    $v = $st->fetchColumn();
    return $v ? (int)$v : null;
}

/** Zuständigkeiten aller Familien für die Wochen der Events: [family_id][week] => parent_id */
function duty_map(): array
{
    $map = [];
    foreach (db()->query("SELECT * FROM parent_duty WHERE week >= date('now', '-7 days')") as $d) {
        $map[$d['family_id']][$d['week']] = (int)$d['parent_id'];
    }
    return $map;
}

/**
 * E-Mail senden (PHP mail(), bei alwaysdata und den meisten Hostings vorhanden).
 * Absender: config «mail_from», sonst noreply@<Domain>. Gibt false zurück, wenn es nicht geklappt hat.
 */
function send_mail(string $to, string $subject, string $body, array $attachments = [], array $cc = [], string $replyTo = ''): bool
{
    global $config;
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('mail')) {
        return false;
    }
    $host = preg_replace('/^www\./', '', parse_url(base_url(), PHP_URL_HOST) ?: 'localhost');
    $from = $config['mail_from'] ?? '';
    if ($from === '') {
        $from = 'noreply@' . $host;
    }
    $headers = [
        'From' => '=?UTF-8?B?' . base64_encode($config['site_name']) . '?= <' . $from . '>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
    ];
    $cc = array_values(array_filter($cc, fn($m) => filter_var($m, FILTER_VALIDATE_EMAIL)));
    if ($cc) $headers['Cc'] = implode(', ', $cc);
    if (filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers['Reply-To'] = $replyTo;
    if ($attachments) {
        // Anhänge: [[Dateiname, Inhalt, MIME-Typ], …]
        $b = 'b' . bin2hex(random_bytes(12));
        $headers['Content-Type'] = 'multipart/mixed; boundary="' . $b . '"';
        unset($headers['Content-Transfer-Encoding']);
        $msg = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body));
        foreach ($attachments as [$name, $data, $mime]) {
            $fn = "=?UTF-8?B?" . base64_encode($name) . "?=";
            $msg .= "--$b\r\nContent-Type: $mime; name=\"$fn\"\r\nContent-Transfer-Encoding: base64\r\n"
                . "Content-Disposition: attachment; filename=\"$fn\"; filename*=UTF-8''" . rawurlencode($name) . "\r\n\r\n" . chunk_split(base64_encode($data));
        }
        $body = $msg . "--$b--\r\n";
    }
    if (!empty($config['mail_disabled'])) {
        return false;
    }
    if (!empty($config['mail_log'])) {
        // Nur für Tests: E-Mail in eine Datei schreiben statt senden
        file_put_contents($config['mail_log'], "To: $to\n" . implode("\n", array_map(fn($k, $v) => "$k: $v", array_keys($headers), $headers)) . "\nSubject: $subject\n\n$body\n.\n", FILE_APPEND);
        return true;
    }
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
}

/**
 * Kurze Info an die anderen Elternteile, wenn jemand Kinder an- oder abmeldet.
 * $changes = ['Lena' => 'angemeldet', 'Noah' => 'abgemeldet (Krank)']
 */
function notify_other_parents(array $by, array $event, array $changes): void
{
    global $config;
    if (!$changes) {
        return;
    }
    $who = parent_name($by);
    $lines = [];
    foreach ($changes as $kid => $what) {
        $lines[] = "- $kid: $what";
    }
    foreach (family_parents((int)$by['family_id']) as $p) {
        if ((int)$p['id'] === (int)$by['id'] || !$p['notify'] || $p['email'] === '') {
            continue;
        }
        $body = "Hallo " . parent_name($p, $by['family_name']) . "\n\n"
            . "$who hat für «{$event['title']}» am " . fmt_date($event['date']) . " geändert:\n"
            . implode("\n", $lines) . "\n\n"
            . "Alle Anmeldungen ansehen: " . parent_link($p) . "\n\n"
            . "Diese Info abschalten: Link öffnen › «Meine Kinder» › «Info per E-Mail».\n"
            . $config['site_name'];
        send_mail($p['email'], 'An-/Abmeldung: ' . $event['title'] . ' ' . fmt_date($event['date']), $body);
    }
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function flash(?string $msg = null): ?string
{
    if ($msg !== null) {
        $_SESSION['flash'] = $msg;
        return null;
    }
    $m = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $m;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Die Seite war zu lange offen. Bitte zurück und nochmals versuchen.');
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

function current_leader(): ?array
{
    if (empty($_SESSION['leader_id']) && !remember_login()) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM leaders WHERE id = ?');
    $st->execute([$_SESSION['leader_id']]);
    return $st->fetch() ?: null;
}

const REMEMBER_COOKIE = 'jo_bleiben';
const REMEMBER_DAYS = 180;

/** Signatur für «Angemeldet bleiben»: hängt am Passwort, ein neues Passwort macht alte Cookies ungültig. */
function remember_sig(array $l, int $exp): string
{
    $secret = setting('remember_secret');
    if ($secret === '') {
        $secret = bin2hex(random_bytes(32));
        set_setting('remember_secret', $secret);
    }
    return hash_hmac('sha256', $l['id'] . '|' . $exp . '|' . $l['pass_hash'], $secret);
}

function remember_cookie_set(?array $l): void
{
    $exp = $l ? time() + REMEMBER_DAYS * 86400 : time() - 3600;
    $val = $l ? $l['id'] . '.' . $exp . '.' . remember_sig($l, $exp) : '';
    setcookie(REMEMBER_COOKIE, $val, ['expires' => $exp, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
}

/** Leiter über das «Angemeldet bleiben»-Cookie wieder anmelden. */
function remember_login(): bool
{
    $c = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if (!preg_match('/^(\d+)\.(\d+)\.([0-9a-f]{64})$/', $c, $m) || (int)$m[2] < time()) {
        return false;
    }
    $st = db()->prepare('SELECT * FROM leaders WHERE id = ?');
    $st->execute([(int)$m[1]]);
    $l = $st->fetch();
    if (!$l || !hash_equals(remember_sig($l, (int)$m[2]), $m[3])) {
        remember_cookie_set(null);
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['leader_id'] = (int)$l['id'];
    return true;
}

/** Hat der Leiter mindestens diese Rolle? (leiter < hauptleiter < admin) */
function has_role(?array $leader, string $role): bool
{
    return $leader !== null && (ROLE_RANK[$leader['role']] ?? 0) >= ROLE_RANK[$role];
}

/** Montag und Sonntag der Woche, in der $date liegt (Y-m-d). */
function week_of(string $date): array
{
    $t = strtotime($date);
    $mon = strtotime('-' . ((int)date('N', $t) - 1) . ' days', $t);
    return [date('Y-m-d', $mon), date('Y-m-d', strtotime('+6 days', $mon))];
}

/** Leitet selber Trainings? Nur die Rolle «Leiter». Hauptleiter und Admins planen, erscheinen aber nicht als Leiter. */
function leads(?array $leader): bool
{
    return $leader !== null && ($leader['role'] ?? '') === 'leiter';
}

function require_leader(string $role = 'leiter'): array
{
    $l = current_leader();
    if (!$l) {
        redirect('login.php');
    }
    if (!has_role($l, $role)) {
        http_response_code(403);
        exit('Diese Seite ist nur für ' . ROLES[$role] . ' freigegeben.');
    }
    return $l;
}

/** Kategorien (Off Snow, On Snow, Rennen, eigene), nach id. */
function categories(): array
{
    static $cats = null;
    return $cats ??= array_column(db()->query('SELECT * FROM event_categories ORDER BY sort, name')->fetchAll(), null, 'id');
}

function category_name(array $event): string
{
    return categories()[$event['category_id'] ?? 0]['name'] ?? EVENT_TYPES[$event['type']];
}

/**
 * Freitext wie in WhatsApp formatieren: *fett*, _kursiv_, Zeilen mit «- » als Aufzählung,
 * Links werden klickbar. Alles andere wird escaped.
 */
function format_text(string $text): string
{
    $inline = function (string $line): string {
        $h = e($line);
        $h = preg_replace('/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?![\w*])/u', '<b>$1</b>', $h);
        $h = preg_replace('/(?<![\w_])_(?=\S)(.+?)(?<=\S)_(?![\w_])/u', '<i>$1</i>', $h);
        return preg_replace('~(https?://[^\s<]+[^\s<.,;:!?)])~u', '<a href="$1" target="_blank" rel="noopener">$1</a>', $h);
    };
    $out = [];
    $list = false;
    foreach (preg_split('/\R/u', trim($text)) as $line) {
        if (preg_match('/^\s*[-•]\s+(.*)$/u', $line, $m)) {
            if (!$list) { $out[] = '<ul>'; $list = true; }
            $out[] = '<li>' . $inline($m[1]) . '</li>';
            continue;
        }
        if ($list) { $out[] = '</ul>'; $list = false; }
        $out[] = trim($line) === '' ? '<br>' : $inline($line) . '<br>';
    }
    if ($list) $out[] = '</ul>';
    return '<div class="richtext">' . preg_replace('~(<br>)+$~', '', implode('', $out)) . '</div>';
}

function event_files(int $eventId): array
{
    $st = db()->prepare('SELECT * FROM event_files WHERE event_id = ? ORDER BY id');
    $st->execute([$eventId]);
    return $st->fetchAll();
}

function fmt_size(int $bytes): string
{
    return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int)round($bytes / 1024)) . ' KB';
}

function fmt_date(string $ymd): string
{
    $t = strtotime($ymd);
    return WEEKDAYS[(int)date('w', $t)] . ' ' . date('d.m.', $t);
}

function fmt_deadline(string $dt): string
{
    $t = strtotime($dt);
    return WEEKDAYS[(int)date('w', $t)] . ' ' . date('d.m., H:i', $t);
}

/** Zeitspanne aus «13:30–16:00» oder «9.00 Uhr» als Minuten [von, bis]; bis = null, wenn unbekannt. */
function time_range(string $text): ?array
{
    if (!preg_match_all('/(\d{1,2})[:.](\d{2})/', $text, $m, PREG_SET_ORDER)) {
        return null;
    }
    $min = array_map(fn($x) => (int)$x[1] * 60 + (int)$x[2], $m);
    return [$min[0], isset($min[1]) && $min[1] > $min[0] ? $min[1] : null];
}

/** Überschneiden sich zwei Events am selben Tag zeitlich? */
function events_overlap(array $a, array $b): bool
{
    if ($a['date'] !== $b['date']) {
        return false;
    }
    $ra = time_range($a['time_text']);
    $rb = time_range($b['time_text']);
    if (!$ra || !$rb) {
        return trim($a['time_text']) !== '' && trim($a['time_text']) === trim($b['time_text']);
    }
    if ($ra[1] === null || $rb[1] === null) {
        return $ra[0] === $rb[0];
    }
    return $ra[0] < $rb[1] && $rb[0] < $ra[1];
}

/** Anderes Event zur selben Zeit, für das der Leiter schon eingetragen oder einer Gruppe zugeteilt ist. */
function leader_busy(int $eventId, int $leaderId): ?array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM events WHERE id = ?');
    $st->execute([$eventId]);
    $ev = $st->fetch();
    if (!$ev) {
        return null;
    }
    $st = $pdo->prepare("SELECT e.* FROM events e WHERE e.date = :d AND e.id <> :id AND e.status <> 'cancelled' AND (
        EXISTS (SELECT 1 FROM leader_availability a WHERE a.event_id = e.id AND a.leader_id = :l AND a.status = 'yes')
        OR EXISTS (SELECT 1 FROM group_leaders g WHERE g.event_id = e.id AND g.leader_id = :l))");
    $st->execute(['d' => $ev['date'], 'id' => $eventId, 'l' => $leaderId]);
    foreach ($st->fetchAll() as $other) {
        if (events_overlap($ev, $other)) {
            return $other;
        }
    }
    return null;
}

function deadline_passed(array $event): bool
{
    return time() > strtotime($event['deadline']);
}

/** Saisonjahr: Eine Saison ab Juli zählt zum Folgejahr (Saison 26/27 = 2027). */
function season_year(?int $now = null): int
{
    $now ??= time();
    $y = (int)date('Y', $now);
    return (int)date('n', $now) >= 7 ? $y + 1 : $y;
}

/** Rennkategorien (vom Admin gepflegt), sortiert. */
function race_categories(): array
{
    static $cats = null;
    return $cats ??= db()->query('SELECT * FROM race_categories ORDER BY sort, age_from')->fetchAll();
}

/**
 * Rennkategorie nach Jahrgang. Alter wie bei Swiss-Ski: Startjahr der Saison minus Jahrgang
 * (Saison 26/27: 2026 − 2016 = 10 → U11).
 */
function race_category(int $birthYear, ?int $seasonYear = null): string
{
    $age = ($seasonYear ?? season_year()) - 1 - $birthYear;
    foreach (race_categories() as $c) {
        if ($age >= (int)$c['age_from'] && $age <= (int)$c['age_to']) {
            return $c['name'];
        }
    }
    return '–';
}

/** Ist das Kind am Datum (Y-m-d) als verletzt markiert? */
function kid_injured(array $kid, ?string $date = null): bool
{
    if (empty($kid['injured'])) {
        return false;
    }
    $until = (string)($kid['injured_until'] ?? '');
    return $until === '' || ($date ?? date('Y-m-d')) <= $until;
}

/** «verletzt» oder «verletzt bis 12.01.» */
function injured_label(array $kid): string
{
    $until = (string)($kid['injured_until'] ?? '');
    return 'verletzt' . ($until !== '' ? ' bis ' . date('d.m.', strtotime($until)) : '');
}

/**
 * Verletzte Kinder bei kommenden Events als abgemeldet («Verletzt») eintragen,
 * damit die Eltern nicht jedes Mal abmelden müssen. Ohne $kidId für alle verletzten Kinder.
 * Meldet die Leitung ein verletztes Kind trotzdem an (z.B. kommt zum Zuschauen), bleibt das so.
 */
function apply_injuries(?int $kidId = null, ?int $eventId = null): void
{
    $where = ["k.injured = 1", "e.status <> 'cancelled'", "e.date >= date('now', 'localtime')", "(k.injured_until = '' OR e.date <= k.injured_until)"];
    $args = [];
    if ($kidId) { $where[] = 'k.id = ?'; $args[] = $kidId; }
    if ($eventId) { $where[] = 'e.id = ?'; $args[] = $eventId; }
    $st = db()->prepare("INSERT INTO registrations (event_id, kid_id, status, reason, note, updated_at, by_at)
        SELECT e.id, k.id, 'out', 'Verletzt', '', datetime('now'), datetime('now', 'localtime') FROM kids k, events e
        WHERE " . implode(' AND ', $where) . "
        ON CONFLICT(event_id, kid_id) DO UPDATE SET status = 'out', reason = 'Verletzt', updated_at = excluded.updated_at, by_at = excluded.by_at
          WHERE registrations.reason <> 'Verletzt' AND NOT (registrations.status = 'in' AND registrations.note = 'durch Leitung')");
    $st->execute($args);
}

/** Kind als verletzt markieren ($on = true) oder wieder gesund melden. */
function set_injured(int $kidId, bool $on, string $until = '', string $note = ''): void
{
    $until = preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? $until : '';
    db()->prepare('UPDATE kids SET injured = ?, injured_until = ?, injured_note = ? WHERE id = ?')
        ->execute([$on ? 1 : 0, $on ? $until : '', $on ? mb_substr(trim($note), 0, 200) : '', $kidId]);
    // Zuerst alte «Verletzt»-Abmeldungen bei offenen Events entfernen (z.B. neues Datum oder wieder gesund),
    // damit das Kind wieder angemeldet werden kann.
    db()->prepare("DELETE FROM registrations WHERE kid_id = ? AND reason = 'Verletzt'
        AND event_id IN (SELECT id FROM events WHERE date >= date('now', 'localtime') AND deadline > datetime('now', 'localtime'))")->execute([$kidId]);
    if ($on) {
        apply_injuries($kidId);
    }
}

/** Einstellung aus der Tabelle settings (z.B. Logo). */
function setting(string $key, string $default = ''): string
{
    $st = db()->prepare('SELECT value FROM settings WHERE key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function set_setting(string $key, string $value): void
{
    db()->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute([$key, $value]);
}

/**
 * Einstufungen der Kinder, vom Admin definiert (Tabelle skill_levels).
 * Die Stufe ist eine Zahl ab 1: tiefer = Anfänger, höher = können mehr.
 * @return array<int, array{level:int, name:string, color:string}>
 */
function skill_levels(bool $reload = false): array
{
    static $levels = null;
    if ($levels === null || $reload) {
        $levels = [];
        foreach (db()->query('SELECT level, name, color FROM skill_levels ORDER BY level') as $r) {
            $levels[(int)$r['level']] = ['level' => (int)$r['level'], 'name' => $r['name'], 'color' => $r['color']];
        }
    }
    return $levels;
}

/** @return array<int, string> Stufe => Name */
function skills(): array
{
    return array_map(fn($l) => $l['name'], skill_levels());
}

function skill_max(): int
{
    return max(1, (int)array_key_last(skill_levels()));
}

/** Eingabe auf eine gültige Stufe begrenzen. */
function skill_clamp(int $skill): int
{
    return max(1, min(skill_max(), $skill));
}

function skill_name(int|string|null $skill): string
{
    if ($skill === null || $skill === '') return '';
    return skill_levels()[skill_clamp((int)$skill)]['name'] ?? '';
}

/** CSS-Klassen-Suffix für die Farbe einer Stufe: class="piste p-<?= piste(3) ?>" */
function piste(int $skill): string
{
    return 's' . skill_clamp($skill);
}

/** Farbe als #rrggbb, sonst null. */
function valid_color(string $c): ?string
{
    $c = trim($c);
    return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : null;
}

/** Farbregeln für alle Stufen, wird im Seitenkopf ausgegeben. */
function skill_css(): string
{
    $css = '';
    foreach (skill_levels() as $l) {
        $c = valid_color($l['color']) ?? '#888888';
        $css .= ".p-s{$l['level']}{background:{$c}}.group.g-s{$l['level']}{border-left-color:{$c}}";
    }
    return $css;
}

/** 079 123 45 67 → 41791234567, für wa.me-Links. */
function normalize_phone(string $phone): string
{
    $d = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    elseif (str_starts_with($d, '0')) $d = '41' . substr($d, 1);
    return $d;
}

function wa_link(string $text, string $phone = ''): string
{
    $p = $phone !== '' ? normalize_phone($phone) : '';
    return 'https://wa.me/' . $p . '?text=' . rawurlencode($text);
}

/** Gut lesbares Initialpasswort (12 Zeichen, ohne verwechselbare Zeichen wie l/1/o/0), z. B. «k7mp-4xra-9t». */
function initial_password(): string
{
    $abc = 'abcdefghijkmnpqrstuvwxyz23456789';
    $p = '';
    for ($i = 0; $i < 10; $i++) {
        $p .= $abc[random_int(0, strlen($abc) - 1)];
    }
    return substr($p, 0, 4) . '-' . substr($p, 4, 4) . '-' . substr($p, 8, 2);
}

/** Begleittext mit Link, Login, Initialpasswort, Installationshinweis und Anleitung (für WhatsApp/E-Mail). */
function access_message(array $l, string $pass): string
{
    global $config;
    $first = explode(' ', trim($l['name']))[0];
    $role = $l['role'] ?? 'leiter';
    $guide = isset(GUIDE_FILES[$role]) ? $role : 'leiter';
    $m = "Hallo $first 👋\n"
        . "Die Planung der JO läuft über unsere App «{$config['site_name']}». Hier dein persönlicher Zugang:\n\n"
        . "🔗 Link: " . base_url() . "/admin/\n"
        . "👤 Benutzername: {$l['username']}\n"
        . "🔑 Passwort: $pass\n"
        . "(Das Passwort kannst du danach unter Einstellungen selbst ändern. Bitte nicht weitergeben.)\n\n"
        . "📲 App auf den Home-Bildschirm holen:\n"
        . "• iPhone: Link in Safari öffnen, einloggen («Angemeldet bleiben» eingeschaltet lassen), dann Teilen › «Zum Home-Bildschirm».\n"
        . "• Android: Link in Chrome öffnen, einloggen, dann Menü ⋮ › «App installieren» bzw. «Zum Startbildschirm hinzufügen».\n"
        . "Danach die App immer über das Logo öffnen";
    $m .= $role === 'leiter'
        ? " und einmal «Mitteilungen erlauben» tippen, dann erfährst du, wenn du einer Gruppe zugeteilt wirst.\n\n"
          . "✅ Bitte als Erstes: unter Plan › Mein Kalender die Tage ankreuzen, an denen du diese Saison leiten kannst.\n\n"
        : ".\n\n";
    $m .= "📖 Anleitung (PDF): " . base_url() . "/anleitung.php?r=$guide\n\n"
        . "Bei Fragen melde dich bei mir. Danke!";
    return $m;
}

function initial_name(array $kid): string
{
    return $kid['first_name'] . ' ' . mb_substr($kid['family_name'], 0, 1) . '.';
}

/**
 * Seitenkopf. $bar = ['label' => 'Wer ist angemeldet', 'href' => 'Abmelde-Link'];
 * auf Leiter-Seiten wird die Leiste automatisch gezeigt.
 */
function layout_head(string $title, array $nav = [], string $active = '', ?array $bar = null): void
{
    global $config;
    if ($bar === null && $nav && ($me = current_leader())) {
        $bar = ['label' => $me['name'] . ' · ' . ROLES[$me['role']], 'href' => 'logout.php'];
    }
    $prefix = str_ends_with(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/admin') ? '../' : '';
    ?><!doctype html>
<html lang="de-CH">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> · <?= e($config['site_name']) ?></title>
<?php $role = app_role(); $iv = e(icon_version($role)); ?>
<link rel="manifest" href="<?= $prefix ?>manifest.php?app=<?= $role ?><?= $role === 'eltern' && ($tok = (string)($_GET['f'] ?? $_COOKIE['familie'] ?? '')) && preg_match('/^[a-f0-9]{32}$/', $tok) ? '&amp;f=' . $tok : '' ?>">
<link rel="icon" type="image/png" sizes="192x192" href="<?= $prefix ?>icon.php?s=192&amp;r=<?= $role ?>&amp;v=<?= $iv ?>">
<link rel="apple-touch-icon" href="<?= $prefix ?>icon.php?s=180&amp;r=<?= $role ?>&amp;v=<?= $iv ?>">
<meta name="apple-mobile-web-app-title" content="<?= e(app_short_name($role)) ?>">
<meta name="theme-color" content="#1A5E92">
<link rel="stylesheet" href="<?= $prefix ?>assets/style.css?v=<?= asset_version('style.css') ?>">
<style><?= skill_css() ?></style>
</head>
<body data-base="<?= $prefix ?: './' ?>">
<main class="app">
<?php if ($m = flash()): ?><div class="toast" role="status"><?= e($m) ?></div><?php endif ?>
<?php if ($bar): ?><div class="userbar"><span class="note">Angemeldet: <b><?= e($bar['label']) ?></b></span><a class="btn ghost small" href="<?= e($bar['href']) ?>">Abmelden</a></div><?php endif ?>
<?php
    if ($nav) {
        echo '<nav class="tabs" aria-label="Navigation"><div class="in">';
        foreach ($nav as $href => $label) {
            $cur = $href === $active ? ' aria-current="page"' : '';
            echo '<a href="' . e($href) . '"' . $cur . '>' . e($label) . '</a>';
        }
        echo '</div></nav>';
    }
}

/** Hinweis-Fenster «Neu freigegeben» (Eltern und Leiter), erscheint einmal nach der Freigabe. $href = zusätzlicher Knopf (leer = keiner). */
function new_events_popup(array $events, string $href): void
{
    if (!$events) return;
    ?>
<dialog class="popup" open aria-labelledby="newtitle">
  <h2 id="newtitle"><?= count($events) === 1 ? 'Neues Event' : count($events) . ' neue Events' ?></h2>
  <?php foreach ($events as $ev): ?>
    <p><b><?= e($ev['title']) ?></b><br><span class="note"><?= fmt_date($ev['date']) ?><?= $ev['time_text'] !== '' ? ', ' . e($ev['time_text']) : '' ?><?= $ev['place'] !== '' ? ' · ' . e($ev['place']) : '' ?></span>
      <br><span class="note">Anmelden bis <?= fmt_deadline($ev['deadline']) ?></span></p>
  <?php endforeach ?>
  <form method="dialog" class="row"><button class="btn">OK</button><?php if ($href !== ''): ?><a class="btn ghost" href="<?= e($href) ?>">Eintragen</a><?php endif ?></form>
</dialog>
<?php
}

/** Version für CSS/JS-Dateien: ändert sich bei jedem Upload, damit Handys nicht die alte Datei aus dem Cache nehmen. */
function asset_version(string $file): string
{
    return (string)(@filemtime(APP_ROOT . '/assets/' . $file) ?: 1);
}

/** App-Rollen mit Namen unter dem Symbol auf dem Home-Bildschirm */
const APP_ROLES = [
    'eltern'      => ['label' => 'Eltern', 'short' => 'JO SCGK'],
    'leiter'      => ['label' => 'Leiter', 'short' => 'JO Leiter'],
    'hauptleiter' => ['label' => 'Hauptleiter', 'short' => 'JO HL'],
    'admin'       => ['label' => 'Admin', 'short' => 'JO Admin'],
];

/** Rolle der aktuellen Seite: Eltern-Seiten «eltern», sonst die Rolle des angemeldeten Leiters */
function app_role(): string
{
    if (!str_ends_with(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/admin')) return 'eltern';
    $me = current_leader();
    return $me && isset(APP_ROLES[$me['role']]) ? $me['role'] : 'leiter';
}

/** Welche Anleitung unten auf der Seite verlinkt wird ('' = keine, z.B. auf der Login-Seite) */
function guide_role(): string
{
    if (str_ends_with(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/admin')) {
        $me = current_leader();
        return $me && isset(APP_ROLES[$me['role']]) ? $me['role'] : '';
    }
    // Persönlicher Kalender-Link der Leiter (ohne Login)
    return basename($_SERVER['SCRIPT_NAME'] ?? '') === 'verfuegbar.php' ? 'leiter' : 'eltern';
}

/** PDF-Datei der Anleitung einer Rolle */
const GUIDE_FILES = ['eltern' => 'Anleitung-Eltern.pdf', 'leiter' => 'Anleitung-Leiter.pdf', 'hauptleiter' => 'Anleitung-Hauptleiter.pdf', 'admin' => 'Anleitung-Admin.pdf'];

/** Eigenes, vom Admin hochgeladenes Logo einer Rolle */
function role_logo_file(string $role): string
{
    global $config;
    return $config['data_dir'] . '/logo-' . $role . '.png';
}

/** Kurzer Name unter dem Symbol auf dem Home-Bildschirm. */
function app_short_name(?string $role = null): string
{
    return APP_ROLES[$role ?? 'eltern']['short'] ?? 'JO SCGK';
}

/** Ändert sich, wenn der Admin ein neues Logo hochlädt (damit Handys das neue Symbol holen). */
function icon_version(string $role = ''): string
{
    global $config;
    $v = [];
    foreach ([$config['data_dir'] . '/logo.png', $role !== '' ? role_logo_file($role) : ''] as $f) {
        if ($f !== '' && is_file($f)) $v[] = filemtime($f);
    }
    return ($v ? implode('-', $v) : 'standard') . ($role !== '' ? '-' . $role . setting('role_badges', '1') : '');
}

function layout_foot(): void
{
    $prefix = str_ends_with(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/admin') ? '../' : '';
    $guide = guide_role();
    echo '<footer class="version note">Version ' . e(APP_VERSION)
        . ($guide !== '' ? '<br><a class="guidelink" href="' . $prefix . 'anleitung.php?r=' . $guide . '" target="_blank" rel="noopener" data-file>📖 Anleitung für ' . e(APP_ROLES[$guide]['label']) . ' (PDF)</a>' : '')
        . '</footer>';
    echo '</main><script src="' . $prefix . 'assets/app.js?v=' . asset_version('app.js') . '"></script></body></html>';
}

function admin_nav(): array
{
    $me = current_leader();
    $head = has_role($me, 'hauptleiter');
    if (has_role($me, 'admin')) {
        // Der Admin erstellt und plant keine Events (Simon, 04.12.2026): nur Saisonplanung, Einstellungen, Statistik
        return ['saison.php' => 'Saisonplanung', 'settings.php' => 'Einstellungen', 'stats.php' => 'Statistik'];
    }
    // Leiter: «Plan» öffnet zuerst den eigenen Verfügbarkeits-Kalender (Umschalter zu den Terminen)
    $nav = ['index.php' => $head ? 'Events' : 'Einsätze', ($head ? 'plan.php' : 'verfuegbar.php') => 'Plan'];
    // Alles, was es nicht direkt im Ablauf Erstellen → Planen → Abschliessen braucht
    $nav['settings.php'] = 'Einstellungen';
    return $nav;
}

/** Umschalter im Reiter «Plan» der Leiter: Kalender (Verfügbarkeit) und Termine (Einsätze pro Event) */
function leader_plan_tabs(string $active): void
{
    echo '<div class="seg">';
    foreach (['verfuegbar.php' => '📅 Mein Kalender', 'plan.php' => 'Termine'] as $href => $label) {
        echo '<a class="segbtn" href="' . $href . '"' . ($active === $href ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    }
    echo '</div>';
}

/**
 * Wo liegen Familien, Vorlagen, Team usw.? Beim Admin im Modul «Saisonplanung», beim Hauptleiter unter «Einstellungen».
 * @return array{0:string,1:string} [Seite, Beschriftung]
 */
function settings_home(): array
{
    return has_role(current_leader(), 'admin') ? ['saison.php', 'Saisonplanung'] : ['settings.php', 'Einstellungen'];
}

function upload_dir(): string
{
    global $config;
    $dir = $config['data_dir'] . '/uploads';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    return $dir;
}

/** Speichert einen hochgeladenen Anhang zu einem Event. Gibt eine Meldung für die Leiter zurück. */
function store_upload(int $eventId, ?array $file): string
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return 'Bitte eine Datei auswählen.';
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > UPLOAD_MAX_BYTES) {
        return 'Die Datei ist zu gross (max. 10 MB).';
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return 'Hochladen hat nicht geklappt. Bitte nochmals versuchen.';
    }
    $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    if (!isset(UPLOAD_TYPES[$ext])) {
        return 'Erlaubt sind PDF, JPG, PNG, Word und Excel.';
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], upload_dir() . '/' . $stored)) {
        return 'Die Datei konnte nicht gespeichert werden. Ist der Ordner data/ beschreibbar?';
    }
    $name = preg_replace('/[^\p{L}\p{N} ._()-]+/u', '_', basename((string)$file['name']));
    db()->prepare('INSERT INTO event_files (event_id, orig_name, stored_name, mime, size) VALUES (?, ?, ?, ?, ?)')
        ->execute([$eventId, mb_substr($name, 0, 120), $stored, UPLOAD_TYPES[$ext], (int)$file['size']]);
    return 'Anhang hochgeladen.';
}

/**
 * Standard-Anmeldeschluss (immer 20:00, beim Event änderbar):
 * Rennen am Mittwoch vor dem Termin, Mittwoch-Events am Dienstag, Samstag/Sonntag und alle anderen zwei Tage vorher.
 * $days >= 0 = in der Vorlage fest eingestellte Anzahl Tage vorher, -1 = diese Regel.
 */
function default_deadline(string $date, string $kind = 'off', int $days = -1): string
{
    $t = strtotime($date);
    if ($days >= 0) {
        $d = strtotime("-$days days", $t);
    } elseif ($kind === 'race') {
        $d = strtotime('-1 day', $t);
        while ((int)date('w', $d) !== 3) $d = strtotime('-1 day', $d);
    } elseif ((int)date('w', $t) === 3) {
        $d = strtotime('-1 day', $t);
    } else {
        $d = strtotime('-2 days', $t);
    }
    return date('Y-m-d', $d) . ' 20:00';
}

/** Neues Event (Entwurf) aus einer Vorlage für ein bestimmtes Datum. */
function event_from_template(array $t, string $date): array
{
    return [
        'id' => 0, 'category_id' => $t['category_id'], 'title' => $t['title'], 'date' => $date, 'time_text' => $t['time_text'],
        'place' => $t['place'], 'meeting' => $t['meeting'] ?? '', 'pickup' => $t['pickup'] ?? '', 'material' => $t['material'], 'details' => $t['details'], 'min_skill' => $t['min_skill'],
        'deadline' => default_deadline($date, categories()[$t['category_id'] ?? 0]['kind'] ?? 'off', (int)$t['deadline_days']), 'info' => '', 'status' => 'draft',
    ];
}

/** Wie viele Leiter braucht das Event? Fix gesetzt, sonst Anzahl Gruppen, sonst aus den Anmeldungen. null = noch offen. */
function leaders_needed(array $ev): ?int
{
    if ($ev['leaders_needed'] !== null) {
        return (int)$ev['leaders_needed'];
    }
    if ((int)$ev['group_count'] > 0) {
        return (int)$ev['group_count'];
    }
    return (int)($ev['n_in'] ?? 0) > 0 ? suggested_group_count((int)$ev['n_in']) : null;
}
