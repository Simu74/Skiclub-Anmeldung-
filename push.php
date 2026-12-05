<?php
// Push-Mitteilungen an- und abmelden (aufgerufen von assets/app.js).
// Eltern weisen sich mit ihrem persönlichen Link-Schlüssel aus, Leiter mit Login und CSRF-Schlüssel.

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = function (array $d, int $code = 200): never {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
if (!push_available()) $out(['ok' => false, 'error' => 'Auf diesem Server nicht verfügbar.'], 501);
if (!is_post()) $out(['key' => vapid_keys()['public']]);

$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$parent = null;
$leader = null;
$tok = (string)($in['f'] ?? '');
if (preg_match('/^[a-f0-9]{32}$/', $tok)) {
    $parent = parent_by_token($tok);
} elseif (($l = current_leader()) && leads($l) && hash_equals(csrf_token(), (string)($in['csrf'] ?? ''))) {
    // Push nur für Leiter und Eltern, nicht für Hauptleiter/Admin
    $leader = $l;
}
if (!$parent && !$leader) $out(['ok' => false, 'error' => 'Nicht erkannt. Bitte den persönlichen Link neu öffnen.'], 403);

$sub = (array)($in['sub'] ?? []);
switch ($in['action'] ?? '') {
    case 'subscribe':
        $ok = push_subscribe($sub, $parent ? (int)$parent['id'] : null, $leader ? (int)$leader['id'] : null);
        $out(['ok' => $ok]);
    case 'unsubscribe':
        push_unsubscribe((string)($sub['endpoint'] ?? ''));
        $out(['ok' => true]);
    case 'test':
        $st = db()->prepare('SELECT * FROM push_subs WHERE endpoint = ? AND ' . ($parent ? 'parent_id = ?' : 'leader_id = ?'));
        $st->execute([(string)($sub['endpoint'] ?? ''), $parent ? $parent['id'] : $leader['id']]);
        $row = $st->fetch();
        if (!$row) $out(['ok' => false, 'error' => 'Mitteilungen sind auf diesem Gerät nicht eingeschaltet.']);
        $open = $parent ? family_open_count((int)$parent['family_id']) : 0;
        $n = push_send([[$row, [
            'title' => 'Mitteilungen funktionieren 👍',
            'body'  => $parent
                ? ($open ? "Offene Anmeldungen: $open. Diese Zahl steht jetzt auf dem Logo." : 'Alles beantwortet, darum zeigt das Logo im Moment keine Zahl.')
                : 'So melden wir neue Events und deine Gruppen.',
            'url'   => $parent ? base_url() . '/?f=' . $parent['token'] : base_url() . '/admin/',
            'badge' => $open,
            'tag'   => 'test',
        ]]]);
        $out(['ok' => $n === 1, 'open' => $open, 'error' => $n === 1 ? null : 'Senden hat nicht geklappt. Bitte später nochmals versuchen.']);
}
$out(['ok' => false, 'error' => 'Unbekannte Aktion'], 400);
