<?php
// Web-Push-Mitteilungen (Meldung auf dem Sperrbildschirm, Zahl auf dem App-Icon) ohne Zusatzpakete:
// VAPID-Schlüssel (RFC 8292) und verschlüsselte Nachricht (RFC 8291, aes128gcm) nur mit openssl und curl.
// Der Schlüssel wird beim ersten Gebrauch erzeugt und in data/vapid.json gespeichert (nie ins Repo, nie überschreiben).

declare(strict_types=1);

const PUSH_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

function b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
}

function push_available(): bool
{
    return function_exists('openssl_pkey_derive') && function_exists('curl_init') && function_exists('hash_hkdf');
}

/** Öffentlicher Punkt (65 Byte, unkomprimiert) eines EC-Schlüssels */
function ec_public_raw($key): string
{
    $d = openssl_pkey_get_details($key);
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}

function ec_new_key()
{
    return openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
}

/** VAPID-Schlüssel: ['private' => PEM, 'public' => base64url] */
function vapid_keys(): array
{
    static $keys = null;
    if ($keys) return $keys;
    global $config;
    $file = $config['data_dir'] . '/vapid.json';
    if (is_file($file) && ($k = json_decode((string)file_get_contents($file), true)) && !empty($k['private'])) {
        return $keys = $k;
    }
    $key = ec_new_key();
    openssl_pkey_export($key, $pem);
    $keys = ['private' => $pem, 'public' => b64url(ec_public_raw($key))];
    file_put_contents($file, json_encode($keys), LOCK_EX);
    @chmod($file, 0600);
    return $keys;
}

/** DER-Signatur (ECDSA) → r||s mit je 32 Byte, wie JWT ES256 es verlangt */
function der_to_jose(string $der): string
{
    $pos = 2;
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$pos + 1]);
        $int = substr($der, $pos + 2, $len);
        $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $out;
}

function vapid_header(string $endpoint): string
{
    $k = vapid_keys();
    $u = parse_url($endpoint);
    $claims = ['aud' => $u['scheme'] . '://' . $u['host'], 'exp' => time() + 12 * 3600, 'sub' => base_url() ?: 'https://localhost'];
    if (!str_starts_with($claims['sub'], 'https://') && !str_starts_with($claims['sub'], 'mailto:')) $claims['sub'] = 'https://localhost';
    $data = b64url('{"typ":"JWT","alg":"ES256"}') . '.' . b64url(json_encode($claims, JSON_UNESCAPED_SLASHES));
    openssl_sign($data, $sig, $k['private'], OPENSSL_ALGO_SHA256);
    return 'vapid t=' . $data . '.' . b64url(der_to_jose($sig)) . ', k=' . $k['public'];
}

/** Nachricht für ein Abo verschlüsseln (RFC 8291). Gibt den Body zurück. */
function push_encrypt(string $payload, string $p256dh, string $auth, $asKey = null, ?string $salt = null): string
{
    $uaPublic = b64url_decode($p256dh);
    $authSecret = b64url_decode($auth);
    $uaKey = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode(hex2bin(PUSH_SPKI_PREFIX) . $uaPublic), 64, "\n") . "-----END PUBLIC KEY-----\n");
    if (!$uaKey || strlen($uaPublic) !== 65) throw new RuntimeException('Ungültiger Schlüssel');
    $as = $asKey ?: ec_new_key();
    $asPublic = ec_public_raw($as);
    $shared = openssl_pkey_derive($uaKey, $as, 32);
    if ($shared === false) throw new RuntimeException('ECDH fehlgeschlagen');
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
    $salt = $salt ?? random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;
}

/** Abo speichern (Eltern oder Leiter) */
function push_subscribe(array $sub, ?int $parentId, ?int $leaderId): bool
{
    $ep = (string)($sub['endpoint'] ?? '');
    $p = (string)($sub['keys']['p256dh'] ?? '');
    $a = (string)($sub['keys']['auth'] ?? '');
    if (!preg_match('~^https://~', $ep) || strlen($ep) > 1000 || $p === '' || $a === '') return false;
    db()->prepare("INSERT INTO push_subs (endpoint, p256dh, auth, parent_id, leader_id, created_at) VALUES (?, ?, ?, ?, ?, datetime('now', 'localtime'))
        ON CONFLICT (endpoint) DO UPDATE SET p256dh = excluded.p256dh, auth = excluded.auth, parent_id = excluded.parent_id, leader_id = excluded.leader_id")
        ->execute([$ep, $p, $a, $parentId, $leaderId]);
    return true;
}

function push_unsubscribe(string $endpoint): void
{
    db()->prepare('DELETE FROM push_subs WHERE endpoint = ?')->execute([$endpoint]);
}

/**
 * Nachricht im Format «Declarative Web Push» (Apple, ab iOS 18.4): das iPhone zeigt die Meldung und setzt die
 * Zahl auf dem Logo selbst (app_badge), auch wenn der Service Worker schläft. Andere Browser geben das JSON an sw.js.
 */
function push_declarative(array $p): array
{
    $n = ['title' => (string)$p['title'], 'body' => (string)($p['body'] ?? ''), 'navigate' => (string)($p['url'] ?? base_url() . '/')];
    if (!empty($p['tag'])) $n['tag'] = (string)$p['tag'];
    if (isset($p['badge'])) $n['app_badge'] = (string)max(0, (int)$p['badge']);
    return ['web_push' => 8030, 'notification' => $n];
}

/**
 * Nachrichten senden. $messages = [[sub-row, payload-array], …]. Parallel mit curl_multi.
 * Abgelaufene Abos (404/410) werden gelöscht. Gibt die Anzahl erfolgreicher Zustellungen zurück.
 */
function push_send(array $messages): int
{
    if (!$messages || !push_available()) return 0;
    $mh = curl_multi_init();
    $handles = [];
    foreach ($messages as $i => [$sub, $payload]) {
        try {
            $body = push_encrypt(json_encode(push_declarative($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $sub['p256dh'], $sub['auth']);
        } catch (Throwable $e) {
            continue;
        }
        $ch = curl_init($sub['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . vapid_header($sub['endpoint']),
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: 172800',
                'Urgency: normal',
            ],
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = [$ch, $sub];
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $status === CURLM_OK);
    $ok = 0;
    $pdo = db();
    foreach ($handles as [$ch, $sub]) {
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code >= 200 && $code < 300) {
            $ok++;
            $pdo->prepare("UPDATE push_subs SET last_ok = datetime('now', 'localtime') WHERE id = ?")->execute([$sub['id']]);
        } elseif ($code === 404 || $code === 410) {
            push_unsubscribe($sub['endpoint']);
        }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $ok;
}

/** Offene, noch nicht beantwortete Events einer Familie (Zahl auf dem App-Icon) */
function family_open_count(int $familyId): int
{
    // nur Events, für die mindestens ein Kind der Familie zugelassen ist und noch niemand geantwortet hat
    $st = db()->prepare("SELECT COUNT(*) FROM events e WHERE e.status = 'open' AND e.deadline > datetime('now', 'localtime')
        AND EXISTS (SELECT 1 FROM kids k WHERE k.family_id = :f AND k.active = 1 AND k.skill >= e.min_skill)
        AND NOT EXISTS (SELECT 1 FROM registrations r JOIN kids k ON k.id = r.kid_id WHERE r.event_id = e.id AND k.family_id = :f)");
    $st->execute(['f' => $familyId]);
    return (int)$st->fetchColumn();
}

/** Mitteilung «neues Event» an alle Eltern (und Leiter) mit Abo; läuft nach der Seite, damit es nicht bremst. */
function push_new_event(int $eventId): void
{
    if (!push_available()) return;
    register_shutdown_function(function () use ($eventId): void {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try {
            $pdo = db();
            $st = $pdo->prepare('SELECT * FROM events WHERE id = ?');
            $st->execute([$eventId]);
            $ev = $st->fetch();
            if (!$ev || $ev['status'] !== 'open') return;
            $when = fmt_date($ev['date']) . ($ev['time_text'] !== '' ? ', ' . $ev['time_text'] : '');
            $dl = 'Anmelden bis ' . date('d.m. H:i', strtotime($ev['deadline']));
            $msgs = [];
            foreach ($pdo->query('SELECT s.*, p.token, p.family_id FROM push_subs s JOIN parents p ON p.id = s.parent_id') as $s) {
                $msgs[] = [$s, [
                    'title' => 'Neu: ' . $ev['title'],
                    'body'  => $when . ($ev['place'] !== '' ? ' · ' . $ev['place'] : '') . "\n" . $dl,
                    'url'   => base_url() . '/?f=' . $s['token'] . '#e' . $eventId,
                    'badge' => family_open_count((int)$s['family_id']),
                    'tag'   => 'event-' . $eventId,
                ]];
            }
            $groups = push_leader_groups($eventId);
            foreach ($pdo->query("SELECT s.* FROM push_subs s JOIN leaders l ON l.id = s.leader_id WHERE l.role = 'leiter'") as $s) {
                $g = $groups[(int)$s['leader_id']] ?? [];
                $msgs[] = [$s, [
                    'title' => ($g ? 'Du leitest Gruppe ' . implode(', ', $g) . ': ' : 'Neu freigegeben: ') . $ev['title'],
                    'body'  => $when . ($ev['place'] !== '' ? ' · ' . $ev['place'] : ''),
                    'url'   => base_url() . '/admin/plan.php#e' . $eventId,
                    'tag'   => 'event-' . $eventId,
                ]];
            }
            push_send($msgs);
        } catch (Throwable $e) {
            error_log('Push: ' . $e->getMessage());
        }
    });
}

/** Mitteilung an einzelne Leiter-Abos (nach der Seite gesendet) */
function push_leader_subs(string $where, array $params, string $title, string $body, string $path, string $tag): void
{
    if (!push_available()) return;
    register_shutdown_function(function () use ($where, $params, $title, $body, $path, $tag): void {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try {
            $st = db()->prepare("SELECT s.* FROM push_subs s JOIN leaders l ON l.id = s.leader_id WHERE $where");
            $st->execute($params);
            $msgs = [];
            foreach ($st as $s) $msgs[] = [$s, ['title' => $title, 'body' => $body, 'url' => base_url() . $path, 'tag' => $tag]];
            push_send($msgs);
        } catch (Throwable $e) {
            error_log('Push: ' . $e->getMessage());
        }
    });
}

function push_to_leader(int $leaderId, string $title, string $body, string $path, string $tag): void
{
    push_leader_subs('l.id = ?', [$leaderId], $title, $body, $path, $tag);
}

/** [leader_id => [Gruppennummern]] eines Events */
function push_leader_groups(int $eventId): array
{
    $st = db()->prepare('SELECT leader_id, group_no FROM group_leaders WHERE event_id = ? AND leader_id IS NOT NULL ORDER BY group_no');
    $st->execute([$eventId]);
    $out = [];
    foreach ($st as $r) $out[(int)$r['leader_id']][] = (int)$r['group_no'];
    return $out;
}

/** Mitteilung an einen Leiter: «Du leitest Gruppe …» (nach der Seite gesendet) */
function push_leader_group(int $eventId, int $leaderId): void
{
    if (!push_available()) return;
    register_shutdown_function(function () use ($eventId, $leaderId): void {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try {
            $pdo = db();
            $st = $pdo->prepare('SELECT * FROM events WHERE id = ?');
            $st->execute([$eventId]);
            $ev = $st->fetch();
            $subs = $pdo->prepare('SELECT * FROM push_subs WHERE leader_id = ?');
            $subs->execute([$leaderId]);
            $subs = $subs->fetchAll();
            if (!$ev || !$subs) return;
            $g = push_leader_groups($eventId)[$leaderId] ?? [];
            if (!$g) return;
            $when = fmt_date($ev['date']) . ($ev['time_text'] !== '' ? ', ' . $ev['time_text'] : '');
            $where = $ev['meeting'] !== '' ? 'Treffpunkt ' . $ev['meeting'] : $ev['place'];
            $msgs = [];
            foreach ($subs as $s) {
                $msgs[] = [$s, [
                    'title' => 'Du leitest Gruppe ' . implode(', ', $g) . ': ' . $ev['title'],
                    'body'  => $when . ($where !== '' ? ' · ' . $where : ''),
                    'url'   => base_url() . '/admin/event.php?id=' . $eventId . '&tab=gruppen',
                    'tag'   => 'group-' . $eventId,
                ]];
            }
            push_send($msgs);
        } catch (Throwable $e) {
            error_log('Push: ' . $e->getMessage());
        }
    });
}

/**
 * Karte «Mitteilungen» mit allen Zuständen; assets/app.js zeigt den passenden an.
 * $auth = ['f' => Eltern-Schlüssel] oder ['csrf' => …] für Leiter. $prompt = kurze Einladung oben auf der Startseite.
 */
function push_card(array $auth, bool $prompt = false): void
{
    if (!push_available()) return;
    $attrs = isset($auth['f']) ? 'data-f="' . e($auth['f']) . '"' : 'data-csrf="' . e($auth['csrf']) . '"';
    $who = isset($auth['f']) ? 'neue Trainings und Rennen freigegeben sind' : 'Events freigegeben sind oder du für eine Gruppe eingeplant wirst';
    ?>
<div class="card stack pushcard" data-push="<?= $prompt ? 'prompt' : 'settings' ?>" <?= $attrs ?> hidden>
  <div class="row between nowrap"><h3>🔔 Mitteilungen</h3><?php if ($prompt): ?><button type="button" class="linkbtn note" data-push-dismiss>Später</button><?php endif ?></div>
  <div data-state="off" hidden>
    <p><?= isset($auth['f']) ? 'Erhalten Sie' : 'Erhalte' ?> eine Meldung auf dem Handy, sobald <?= $who ?>.<?= isset($auth['f']) ? ' Das Logo zeigt dann eine Zahl.' : '' ?></p>
    <button type="button" class="btn" data-push-on>Mitteilungen erlauben</button>
  </div>
  <div data-state="on" hidden>
    <p>✓ Mitteilungen sind auf diesem Gerät eingeschaltet.</p>
    <div class="row"><button type="button" class="btn ghost small" data-push-test>Testmitteilung senden</button>
      <button type="button" class="btn ghost small" data-push-off>Ausschalten</button></div>
  </div>
  <div data-state="home" hidden>
    <p>Auf dem iPhone gehen Mitteilungen nur, wenn die Seite auf dem <b>Home-Bildschirm</b> liegt:</p>
    <ol class="note"><li>Unten auf <b>Teilen</b> tippen (Quadrat mit Pfeil)</li><li><b>Zum Home-Bildschirm</b> wählen</li><li>Die App über das neue Logo öffnen und hier «Mitteilungen erlauben» tippen</li></ol>
  </div>
  <div data-state="denied" hidden>
    <p>Mitteilungen sind für diese Seite blockiert. Sie können sie in den Einstellungen des Handys wieder erlauben (iPhone: Einstellungen → Mitteilungen → <?= e(app_short_name()) ?>).</p>
  </div>
  <div data-state="unsupported" hidden>
    <p class="note">Dieser Browser kann keine Mitteilungen empfangen. Sie erhalten die Infos weiterhin per E-Mail und WhatsApp.</p>
  </div>
  <p class="note" data-push-msg hidden></p>
  <?php if (!$prompt): ?>
  <details class="more"><summary>Diagnose (bei Problemen)</summary>
    <div class="stack">
      <pre class="diag" data-push-diag>…</pre>
      <button type="button" class="btn ghost small" data-badge-test>Zahl 3 aufs Logo setzen (Test)</button>
      <p class="note">Danach die App schliessen und aufs Logo schauen. Erscheint keine 3, unterstützt das Gerät die Zahl nicht oder «Kennzeichen» ist ausgeschaltet (Einstellungen › Mitteilungen › <?= e(app_short_name()) ?>).</p>
    </div>
  </details>
  <?php endif ?>
</div>
<?php
}
