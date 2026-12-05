<?php
// Eltern-Seite. Jeder Elternteil hat einen persönlichen Link (?f=...), kein Passwort.
// Mehrere Elternteile einer Familie sehen dieselben Kinder und Anmeldungen.

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$pdo = db();
$token = (string)($_GET['f'] ?? $_COOKIE['familie'] ?? '');
$family = null;
$parent = $token !== '' ? parent_by_token($token) : null;
if ($parent) {
    $st = $pdo->prepare('SELECT * FROM families WHERE id = ?');
    $st->execute([$parent['family_id']]);
    $family = $st->fetch() ?: null;
}

// Familie abmelden (z.B. geteiltes Gerät oder Wechsel zum Leiter-Login)
if ($family && ($_GET['abmelden'] ?? '') === '1') {
    if (is_post()) {
        csrf_check();
        setcookie('familie', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
        flash('Sie sind abgemeldet.');
        redirect('index.php');
    }
    layout_head('Abmelden');
    ?>
    <div><p class="eyebrow"><?= e($config['site_name']) ?></p><h1>Abmelden</h1></div>
    <form method="post" class="card stack"><?= csrf_field() ?>
      <p>Möchten Sie <b><?= e(parent_name($parent)) ?></b> (Familie <?= e($family['name']) ?>) auf diesem Gerät abmelden?</p>
      <p class="note">Danach brauchen Sie wieder Ihren persönlichen Link aus WhatsApp, um sich anzumelden.</p>
      <button class="btn">Ja, abmelden</button>
      <a class="note" href="index.php?f=<?= e($parent['token']) ?>">Nein, zurück</a>
    </form>
    <?php
    layout_foot();
    exit;
}

if (!$family) {
    layout_head('Anmeldung');
    ?>
    <div><p class="eyebrow"><?= e($config['site_name']) ?></p><h1>Anmeldung Training &amp; Rennen</h1></div>
    <div class="card">
      <p>Bitte öffnen Sie die Seite über Ihren <b>persönlichen Link</b>, den Sie von den Leitern per WhatsApp erhalten haben.</p>
      <p class="note">Kein Link? Melden Sie sich bei der Leitung.</p>
    </div>
    <p class="note"><a href="admin/">Login für Leiter</a></p>
    <?php
    layout_foot();
    exit;
}

// Link merken, damit die Seite auch ohne Link (z.B. vom Startbildschirm) wieder aufgeht.
setcookie('familie', $parent['token'], [
    'expires' => time() + 400 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);

$st = $pdo->prepare('SELECT * FROM kids WHERE family_id = ? AND active = 1 ORDER BY birth_year');
$st->execute([$family['id']]);
$kids = $st->fetchAll();
$kidIds = array_map('intval', array_column($kids, 'id'));
// Verletzte Kinder bei neuen Events automatisch abmelden
foreach ($kids as $k) {
    if ($k['injured']) apply_injuries((int)$k['id']);
}
$self = '?f=' . $parent['token'];
$parents = family_parents((int)$family['id']);
$parentById = array_column($parents, null, 'id');
$multi = count($parents) > 1;

function load_event(int $id): ?array
{
    $st = db()->prepare("SELECT * FROM events WHERE id = ? AND status <> 'draft'");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** «Angemeldet von Papa, Sa 28.11.» – nur, wenn die Familie mehrere Elternteile hat. */
function who_answered(array $r, array $kids, array $parentById, string $familyName, int $meId): string
{
    if (count($parentById) < 2) {
        return '';
    }
    $parts = [];
    foreach ($kids as $k) {
        $reg = $r[$k['id']] ?? null;
        if (!$reg || !$reg['by_at']) continue;
        if (!$reg['by_parent_id']) $who = 'der Leitung';
        elseif (!isset($parentById[$reg['by_parent_id']])) continue;
        else $who = (int)$reg['by_parent_id'] === $meId ? 'Ihnen' : parent_name($parentById[$reg['by_parent_id']], $familyName);
        $what = $reg['status'] === 'in' ? 'angemeldet' : 'abgemeldet';
        $parts["$what von $who, " . fmt_date(substr((string)$reg['by_at'], 0, 10))][] = $k['first_name'];
    }
    if (count($parts) === 1) {
        return ucfirst(array_key_first($parts));
    }
    $out = [];
    foreach ($parts as $txt => $names) $out[] = implode(', ', $names) . ': ' . $txt;
    return implode(' · ', $out);
}

if (is_post()) {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $chosen = array_values(array_intersect($kidIds, array_map('intval', (array)($_POST['kids'] ?? []))));

    if ($action === 'register' || $action === 'signoff') {
        $event = load_event((int)$_POST['event_id']);
        if (!$event || $event['status'] !== 'open') {
            flash('Dieses Event ist nicht mehr offen.');
            redirect($self);
        }
        // by_parent_id/by_at nur nachführen, wenn sich der Status ändert («angemeldet von …»)
        $up = $pdo->prepare(
            "INSERT INTO registrations (event_id, kid_id, status, reason, note, updated_at, by_parent_id, by_at)
             VALUES (?, ?, ?, ?, ?, datetime('now'), " . (int)$parent['id'] . ", datetime('now', 'localtime'))
             ON CONFLICT(event_id, kid_id) DO UPDATE SET status = excluded.status,
               reason = excluded.reason, note = excluded.note, updated_at = excluded.updated_at,
               by_parent_id = CASE WHEN registrations.status <> excluded.status OR registrations.reason <> excluded.reason THEN excluded.by_parent_id ELSE registrations.by_parent_id END,
               by_at = CASE WHEN registrations.status <> excluded.status OR registrations.reason <> excluded.reason THEN excluded.by_at ELSE registrations.by_at END"
        );
        $st = $pdo->prepare('SELECT kid_id, status, reason FROM registrations WHERE event_id = ?');
        $st->execute([$event['id']]);
        $before = array_column($st->fetchAll(), null, 'kid_id');
        $changes = [];
        $kidName = array_column($kids, 'first_name', 'id');
        if ($action === 'register') {
            if (deadline_passed($event)) {
                flash('Der Anmeldeschluss ist vorbei. Bitte direkt bei der Leitung melden.');
                redirect($self);
            }
            $note = trim(mb_substr((string)($_POST['note'] ?? ''), 0, 300));
            foreach ($kids as $k) {
                $id = (int)$k['id'];
                $was = $before[$id]['status'] ?? '';
                if (kid_injured($k, $event['date'])) {
                    continue;   // bleibt «abgemeldet: verletzt»
                }
                if (in_array($id, $chosen, true) && $k['skill'] >= $event['min_skill']) {
                    $up->execute([$event['id'], $id, 'in', '', $note]);
                    if ($was !== 'in') $changes[$kidName[$id]] = 'angemeldet';
                } elseif ($was === 'in' || (!$chosen && $was === '')) {
                    // abgemeldet, oder «niemand kommt» als Antwort festhalten
                    $up->execute([$event['id'], $id, 'out', 'Verhindert', '']);
                    $changes[$kidName[$id]] = 'kommt nicht';
                }
            }
            if (!empty($_POST['driver'])) {
                $seats = max(1, min(8, (int)($_POST['seats'] ?? 1)));
                $pdo->prepare('INSERT OR REPLACE INTO drivers (event_id, family_id, seats, note, parent_id) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$event['id'], $family['id'], $seats, trim(mb_substr((string)($_POST['driver_note'] ?? ''), 0, 200)), $parent['id']]);
            } else {
                $pdo->prepare('DELETE FROM drivers WHERE event_id = ? AND family_id = ?')->execute([$event['id'], $family['id']]);
            }
            flash($chosen ? 'Anmeldung gespeichert. Danke!' : 'Gespeichert: niemand angemeldet.');
        } else {
            $reason = in_array($_POST['reason'] ?? '', ['Krank', 'Verhindert', 'Anderes'], true) ? $_POST['reason'] : 'Verhindert';
            foreach ($chosen as $id) {
                $up->execute([$event['id'], $id, 'out', $reason, '']);
                if (($before[$id]['status'] ?? '') !== 'out' || $before[$id]['reason'] !== $reason) {
                    $changes[$kidName[$id]] = 'abgemeldet (' . $reason . ')';
                }
            }
            flash($chosen ? 'Abgemeldet. Die Leiter sehen es sofort.' : 'Bitte ein Kind auswählen.');
        }
        notify_other_parents($parent, $event, $changes);
        redirect($self);
    }

    // «Zuständig in dieser Woche» setzen oder aufheben
    if ($action === 'duty') {
        $date = (string)($_POST['date'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $week = week_of($date)[0];
            $pid = (int)($_POST['parent_id'] ?? 0);
            if (isset($parentById[$pid])) {
                $pdo->prepare('INSERT OR REPLACE INTO parent_duty (family_id, week, parent_id) VALUES (?, ?, ?)')->execute([$family['id'], $week, $pid]);
                flash(parent_name($parentById[$pid], $family['name']) . ' ist in dieser Woche zuständig.');
            } else {
                $pdo->prepare('DELETE FROM parent_duty WHERE family_id = ? AND week = ?')->execute([$family['id'], $week]);
                flash('Zuständigkeit aufgehoben.');
            }
        }
        redirect($self . (($_POST['back'] ?? '') === 'eltern' ? '&view=eltern' : ''));
    }

    // Angaben zur Familie (vom Admin festgelegte Felder)
    if ($action === 'family_extra') {
        $pdo->prepare('UPDATE families SET extra = ? WHERE id = ?')->execute([
            json_encode(read_fields(form_fields('family'), (array)($_POST['extra'] ?? []), extra_values($family['extra'])), JSON_UNESCAPED_UNICODE), $family['id']]);
        flash('Angaben gespeichert.');
        redirect($self . '&view=kinder');
    }

    // Eigene Angaben (Name, Handy, E-Mail, Info per E-Mail)
    if ($action === 'me') {
        $pdo->prepare('UPDATE parents SET name = ?, phone = ?, email = ?, notify = ? WHERE id = ?')->execute([
            trim(mb_substr((string)($_POST['name'] ?? ''), 0, 60)),
            trim(mb_substr((string)($_POST['phone'] ?? ''), 0, 40)),
            clean_email((string)($_POST['email'] ?? '')),
            empty($_POST['notify']) ? 0 : 1,
            $parent['id'],
        ]);
        flash(trim((string)($_POST['email'] ?? '')) !== '' && clean_email((string)$_POST['email']) === ''
            ? 'Gespeichert, aber die E-Mail-Adresse ist ungültig.' : 'Angaben gespeichert.');
        redirect($self . '&view=eltern');
    }

    // Weiteren Elternteil einladen: bekommt einen eigenen Link für dieselben Kinder
    if ($action === 'invite') {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            flash('Bitte einen Namen eingeben.');
        } elseif (count($parents) >= MAX_PARENTS) {
            flash('Es sind schon ' . MAX_PARENTS . ' Elternteile erfasst. Bitte bei der Leitung melden.');
        } else {
            $new = add_parent((int)$family['id'], $name);
            $_SESSION['invited'] = $new['id'];
            flash("Link für $name erstellt. Jetzt per WhatsApp senden.");
        }
        redirect($self . '&view=eltern');
    }

    // Kind verletzt melden oder wieder gesund melden
    if ($action === 'injury') {
        $id = (int)($_POST['kid_id'] ?? 0);
        if (in_array($id, $kidIds, true)) {
            $on = ($_POST['injured'] ?? '') === '1';
            set_injured($id, $on, (string)($_POST['until'] ?? ''), (string)($_POST['injured_note'] ?? ''));
            $name = array_column($kids, 'first_name', 'id')[$id];
            flash($on ? "$name ist als verletzt gemeldet und gilt bei allen Trainings als abgemeldet." : "Gute Besserung gehabt! $name kann wieder angemeldet werden.");
        }
        redirect($self . '&view=kinder#kind-' . $id);
    }

    if ($action === 'kid') {
        $id = (int)($_POST['kid_id'] ?? 0);
        if (in_array($id, $kidIds, true)) {
            $old = extra_values(array_column($kids, 'extra', 'id')[$id] ?? '{}');
            $pdo->prepare('UPDATE kids SET emergency_phone = ?, health = ?, extra = ? WHERE id = ?')->execute([
                trim(mb_substr((string)$_POST['emergency_phone'], 0, 40)),
                trim(mb_substr((string)$_POST['health'], 0, 300)),
                json_encode(read_fields(form_fields('kid'), (array)($_POST['extra'] ?? []), $old), JSON_UNESCAPED_UNICODE),
                $id,
            ]);
            flash('Angaben gespeichert.');
        }
        redirect($self . '&view=kinder#kind-' . $id);
    }
}

$view = in_array($_GET['view'] ?? '', ['kinder', 'eltern', 'rennen'], true) ? $_GET['view'] : 'events';
$nav = [$self => 'Trainings', $self . '&view=kinder' => 'Meine Kinder', $self . '&view=eltern' => 'Eltern'];
$me = $parentById[$parent['id']];
$myLabel = 'Familie ' . $family['name'] . (trim($me['name']) !== '' ? ' · ' . $me['name'] : '');
layout_head($view === 'rennen' ? 'Rennkalender' : 'Anmeldung', $nav, in_array($view, ['events', 'rennen'], true) ? $self : $self . '&view=' . $view, ['label' => $myLabel, 'href' => $self . '&abmelden=1']);
// Zahl auf dem App-Icon (wird von assets/app.js gesetzt)
echo '<span hidden data-open-count="' . family_open_count((int)$family['id']) . '"></span>';

if ($view === 'eltern'):
    $invited = isset($_SESSION['invited'], $parentById[$_SESSION['invited']]) ? $parentById[$_SESSION['invited']] : null;
    unset($_SESSION['invited']);
    $duties = [];
    $st = $pdo->prepare("SELECT week, parent_id FROM parent_duty WHERE family_id = ? AND week >= ?");
    $st->execute([$family['id'], week_of(date('Y-m-d'))[0]]);
    $duties = array_column($st->fetchAll(), 'parent_id', 'week');
    $st = $pdo->prepare("SELECT date FROM events WHERE status = 'open' AND date >= date('now', 'localtime') ORDER BY date");
    $st->execute();
    $weeks = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) $weeks[week_of($d)[0]][] = $d;
?>
  <div><p class="eyebrow">Familie <?= e($family['name']) ?></p><h1>Eltern</h1>
    <p class="note">Jeder Elternteil hat einen eigenen Link. Alle sehen dieselben Kinder und Anmeldungen, und bei jeder Anmeldung steht, wer sie gemacht hat.</p></div>
  <?php install_card(parent_link($parent)); ?>
  <?php push_card(['f' => $parent['token']]); ?>

  <form method="post" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="me">
    <h2>Meine Angaben</h2>
    <label for="pname">Mein Name</label>
    <input type="text" id="pname" name="name" maxlength="60" value="<?= e($me['name']) ?>" placeholder="z.B. Anna oder Papa">
    <label for="pphone">Handy</label>
    <input type="tel" id="pphone" name="phone" maxlength="40" value="<?= e($me['phone']) ?>" placeholder="079 123 45 67">
    <label for="pmail">E-Mail (freiwillig)</label>
    <input type="email" id="pmail" name="email" maxlength="120" value="<?= e($me['email']) ?>" placeholder="name@beispiel.ch">
    <label class="switch"><span><b>Info per E-Mail</b><br><span class="note">wenn ein anderer Elternteil an- oder abmeldet</span></span>
      <input type="checkbox" name="notify" value="1" <?= $me['notify'] ? 'checked' : '' ?>></label>
    <p class="note">Ihr Name ist für die anderen Elternteile sichtbar. Ihr Handy sehen andere Familien nur, wenn Sie eine Fahrgelegenheit anbieten.</p>
    <button class="btn ghost">Speichern</button>
  </form>

  <div class="card stack">
    <h2>Elternteile</h2>
    <?php foreach ($parents as $p): ?>
      <p><b><?= e(parent_name($p, $family['name'])) ?></b><?= (int)$p['id'] === (int)$parent['id'] ? ' <span class="note">(Sie)</span>' : '' ?>
        <?php if ($p['email'] !== '' && $p['notify']): ?><br><span class="note">bekommt Info per E-Mail</span><?php endif ?></p>
    <?php endforeach ?>
    <?php if ($invited): $msg = "Hallo {$invited['name']}! Hier ist dein persönlicher Link für die Anmeldung von " . implode(', ', array_column($kids, 'first_name')) . " im {$config['site_name']}:\n" . parent_link($invited) . "\n\nTipp: Link speichern oder zum Startbildschirm hinzufügen. Bitte nicht weitergeben."; ?>
      <div class="banner ok"><span class="dot"></span><div><b>Link für <?= e($invited['name']) ?></b>
        <p>Senden Sie diesen Link an <?= e($invited['name']) ?>. Er funktioniert nur für Ihre Familie.</p></div></div>
      <a class="btn" target="_blank" rel="noopener" href="<?= e(wa_link($msg)) ?>">Link per WhatsApp senden</a>
      <div class="row"><input type="text" id="invlink" value="<?= e(parent_link($invited)) ?>" readonly class="linkfield" aria-label="Link">
        <button type="button" class="btn ghost small" data-copy="invlink">Link kopieren</button></div>
    <?php endif ?>
    <?php if (count($parents) < MAX_PARENTS): ?>
    <details class="sheet"><summary class="btn ghost small">+ Elternteil einladen</summary>
      <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="invite">
        <p class="note">Zum Beispiel der andere Elternteil, wenn sich beide abwechselnd um die Anmeldungen kümmern. Er bekommt einen eigenen Link.</p>
        <label for="iname">Name</label><input type="text" id="iname" name="name" maxlength="60" required placeholder="z.B. Marco oder Mama">
        <button class="btn">Link erstellen</button>
      </form>
    </details>
    <?php endif ?>
    <p class="note">Einen Elternteil entfernen kann nur die Leitung.</p>
  </div>

  <?php if ($multi): ?>
  <div class="card stack">
    <h2>Wer ist wann zuständig?</h2>
    <p class="note">Freiwillig. Wer zuständig ist, bekommt die Erinnerung vor dem Anmeldeschluss. Die anderen sehen, wer sich darum kümmert.</p>
    <?php foreach ($weeks as $week => $dates): $cur = $duties[$week] ?? 0; ?>
      <form method="post" class="row between"><?= csrf_field() ?><input type="hidden" name="action" value="duty"><input type="hidden" name="back" value="eltern">
        <input type="hidden" name="date" value="<?= e($week) ?>">
        <span>Woche <?= date('d.m.', strtotime($week)) ?><br><span class="note"><?= e(implode(', ', array_map('fmt_date', array_unique($dates)))) ?></span></span>
        <select name="parent_id" data-autosubmit aria-label="Zuständig Woche <?= date('d.m.', strtotime($week)) ?>">
          <option value="0">niemand bestimmt</option>
          <?php foreach ($parents as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$cur === (int)$p['id'] ? 'selected' : '' ?>><?= e(parent_name($p, $family['name'])) ?></option><?php endforeach ?>
        </select>
        <noscript><button class="btn ghost small">OK</button></noscript>
      </form>
    <?php endforeach ?>
    <?php if (!$weeks): ?><p>Im Moment sind keine Trainings ausgeschrieben.</p><?php endif ?>
  </div>
  <?php endif ?>
<?php
    layout_foot();
    exit;
endif;

if ($view === 'rennen'):
    $races = race_calendar();
    $raceStatus = [];
    if ($races && $kidIds) {
        $st = $pdo->query('SELECT event_id, kid_id, status FROM registrations WHERE event_id IN (' . implode(',', array_map('intval', array_column($races, 'id'))) . ')
            AND kid_id IN (' . implode(',', $kidIds) . ')');
        foreach ($st as $r) $raceStatus[$r['event_id']][$r['kid_id']] = $r['status'];
    }
    $coming = array_values(array_filter($races, fn($r) => $r['status'] !== 'cancelled' && $r['date'] >= date('Y-m-d')));
    $file = 'rennkalender.php?f=' . rawurlencode($parent['token']);
    ?>
  <div class="racehead">
    <img src="icon.php?s=192&amp;v=<?= e(icon_version()) ?>" alt="" width="64" height="64">
    <div><p class="eyebrow">Saison <?= e(season_label()) ?></p><h1>Rennkalender</h1></div>
  </div>
  <div class="row stats termstats">
    <div><div class="count"><?= count(array_filter($races, fn($r) => $r['status'] !== 'cancelled')) ?></div><div class="note">Rennen in der Saison</div></div>
    <div><div class="count"><?= count($coming) ?></div><div class="note">noch kommend</div></div>
    <?php if ($coming): ?><div><div class="count"><?= fmt_date($coming[0]['date']) ?></div><div class="note">nächstes Rennen</div></div><?php endif ?>
  </div>
  <?php if ($kids): ?>
  <div class="card racecats"><b>Kategorien</b>
    <span class="chips"><?php foreach ($kids as $k): ?><span class="chip"><?= e($k['first_name']) ?> · <b><?= e(race_category((int)$k['birth_year'])) ?></b></span><?php endforeach ?></span>
  </div>
  <?php endif ?>
  <div class="btnrow">
    <a class="btn" href="<?= e($file) ?>&amp;pdf=1" target="_blank" rel="noopener">📄 Als PDF (zum Drucken)</a>
    <a class="btn ghost" href="<?= e($file) ?>&amp;ics=1">📅 In meinen Kalender</a>
  </div>
  <?php if (!$races): ?><div class="card"><p>Für diese Saison sind noch keine Rennen erfasst.</p></div><?php endif ?>
  <?php render_race_list($races, $kids, $raceStatus, $self); ?>
  <p class="note">Anmelden geht wie immer unter <a href="<?= e($self) ?>">Trainings</a>, sobald ein Rennen freigegeben ist. «Anmeldung folgt» heisst: Das Rennen ist geplant, die Anmeldung ist noch nicht offen.</p>
<?php
    layout_foot();
    exit;
endif;

if ($view === 'kinder'): ?>
  <div><p class="eyebrow">Einmal erfasst, immer vorgewählt</p><h1>Meine Kinder</h1></div>
  <?php $kidFields = form_fields('kid');
  foreach ($kids as $k):
      $kx = extra_values($k['extra']);
      $miss = missing_fields($kidFields, $kx);
      $filled = array_filter([
          $k['emergency_phone'] !== '' ? 'Notfall ' . $k['emergency_phone'] : '',
          $k['health'] !== '' ? 'Hinweise erfasst' : '',
      ]);
      $openKid = (int)($_GET['kind'] ?? 0) === (int)$k['id']; ?>
  <div class="card stack kidcard" id="kind-<?= (int)$k['id'] ?>">
    <div class="row between"><h2><?= e($k['first_name']) ?> <?= e($family['name']) ?></h2>
      <span class="row tight"><span class="piste p-<?= piste((int)$k['skill']) ?>"></span><span class="note"><?= e(skill_name($k['skill'])) ?></span></span></div>
    <p class="note">Jahrgang <?= (int)$k['birth_year'] ?> · Rennkategorie <?= e(race_category((int)$k['birth_year'])) ?><?= $k['injured'] ? ' · <span class="pill injured">' . e(injured_label($k)) . '</span>' : '' ?></p>
    <details class="fam fold" <?= $openKid ? 'open' : '' ?>>
      <summary><span class="famname"><b>Angaben</b><span class="note"><?= $miss
          ? '<span class="warnline">Bitte ergänzen: ' . e(implode(', ', $miss)) . '</span>'
          : ($filled ? e(implode(' · ', $filled)) : 'Notfallnummer, Allergien, Hinweise') ?></span></span></summary>
      <form method="post" class="fambody stack"><?= csrf_field() ?>
        <input type="hidden" name="action" value="kid"><input type="hidden" name="kid_id" value="<?= (int)$k['id'] ?>">
        <label for="em-<?= (int)$k['id'] ?>">Notfallnummer</label>
        <input type="tel" id="em-<?= (int)$k['id'] ?>" name="emergency_phone" value="<?= e($k['emergency_phone']) ?>" placeholder="079 123 45 67">
        <label for="he-<?= (int)$k['id'] ?>">Allergien, Medikamente, Hinweise</label>
        <textarea id="he-<?= (int)$k['id'] ?>" name="health" rows="2" placeholder="z.B. Nussallergie"><?= e($k['health']) ?></textarea>
        <?php render_fields($kidFields, $kx, 'extra', 'kx' . (int)$k['id']); ?>
        <p class="note">Diese Angaben sehen nur die Leiter. Die Stufe setzt die Leitung.</p>
        <button class="btn ghost">Speichern</button>
      </form>
    </details>
    <form method="post" class="stack"><?= csrf_field() ?>
      <input type="hidden" name="action" value="injury"><input type="hidden" name="kid_id" value="<?= (int)$k['id'] ?>">
      <?php if ($k['injured']): ?>
        <?php if ($k['injured_note'] !== ''): ?><p class="note"><?= e($k['injured_note']) ?></p><?php endif ?>
        <p class="note"><?= e($k['first_name']) ?> gilt bei allen Trainings als abgemeldet<?= $k['injured_until'] !== '' ? ' bis ' . e(date('d.m.Y', strtotime($k['injured_until']))) . ', danach automatisch wieder anmeldbar' : '' ?>.</p>
        <button class="btn" name="injured" value="0">Wieder gesund</button>
        <details class="sheet"><summary class="btn ghost small">Datum ändern</summary>
          <div class="stack">
            <label for="iu-<?= (int)$k['id'] ?>">Voraussichtlich verletzt bis (freiwillig)</label>
            <input type="date" id="iu-<?= (int)$k['id'] ?>" name="until" value="<?= e($k['injured_until']) ?>" min="<?= date('Y-m-d') ?>">
            <input type="hidden" name="injured_note" value="<?= e($k['injured_note']) ?>">
            <button class="btn ghost small" name="injured" value="1">Speichern</button>
          </div></details>
      <?php else: ?>
        <details class="sheet"><summary class="btn ghost small"><?= e($k['first_name']) ?> ist verletzt</summary>
          <div class="stack">
            <p class="note">Ihr Kind gilt dann bei allen Trainings und Rennen als abgemeldet, Sie müssen nicht jedes Mal abmelden.</p>
            <label for="iu-<?= (int)$k['id'] ?>">Voraussichtlich bis (freiwillig)</label>
            <input type="date" id="iu-<?= (int)$k['id'] ?>" name="until" min="<?= date('Y-m-d') ?>">
            <label for="in-<?= (int)$k['id'] ?>">Was ist passiert? (freiwillig, sehen nur die Leiter)</label>
            <input type="text" id="in-<?= (int)$k['id'] ?>" name="injured_note" maxlength="200" placeholder="z.B. Handgelenk gebrochen">
            <button class="btn red" name="injured" value="1">Als verletzt melden</button>
          </div></details>
      <?php endif ?>
    </form>
  </div>
  <?php endforeach ?>
  <?php if (!$kids): ?><div class="card"><p>Noch keine Kinder erfasst. Bitte bei der Leitung melden.</p></div><?php endif ?>
  <?php if ($famFields = form_fields('family')): ?>
    <?php $fmiss = missing_fields($famFields, extra_values($family['extra'])); ?>
    <details class="fam fold card-like" <?= isset($_GET['familie']) ? 'open' : '' ?>>
      <summary><span class="famname"><b>Angaben zur Familie</b><span class="note"><?= $fmiss ? '<span class="warnline">Bitte ergänzen: ' . e(implode(', ', $fmiss)) . '</span>' : 'antippen zum Ansehen oder Ändern' ?></span></span></summary>
      <form method="post" class="fambody stack"><?= csrf_field() ?><input type="hidden" name="action" value="family_extra">
        <?php render_fields($famFields, extra_values($family['extra']), 'extra', 'fx'); ?>
        <button class="btn ghost">Speichern</button>
      </form>
    </details>
  <?php endif ?>
  <p class="note">Ein Kind fehlt oder ist neu? Bitte der Leitung melden. Die Daten werden nur für das Training verwendet.</p>
<?php
    layout_foot();
    exit;
endif;

/** Formular «Anmelden / Anmeldung ändern» für ein Event. */
function render_register_form(array $ev, array $kids, array $r, bool $answered, array $drivers): void
{
?>
        <form method="post" class="stack"><?= csrf_field() ?>
          <input type="hidden" name="action" value="register"><input type="hidden" name="event_id" value="<?= (int)$ev['id'] ?>">
          <p class="note">Ihre Kinder sind vorgewählt. Häkchen entfernen, wer nicht kommt.</p>
          <?php foreach ($kids as $k):
              $hurt = kid_injured($k, $ev['date']);
              $ok = $k['skill'] >= $ev['min_skill'] && !$hurt;
              $checked = $ok && ($answered ? ($r[$k['id']]['status'] ?? '') === 'in' : true); ?>
            <label class="kid<?= $ok ? '' : ' disabled' ?>">
              <input type="checkbox" name="kids[]" value="<?= (int)$k['id'] ?>" <?= $checked ? 'checked' : '' ?> <?= $ok ? '' : 'disabled' ?>>
              <span class="piste p-<?= piste((int)$k['skill']) ?>"></span>
              <span><span class="nm"><?= e($k['first_name']) ?></span><br>
              <span class="sub">Jahrgang <?= (int)$k['birth_year'] ?><?= $ev['type'] === 'race' ? ' · Kategorie ' . e(race_category((int)$k['birth_year'])) : '' ?><?= $hurt ? ' · ' . e(injured_label($k)) : ($ok ? '' : ' · für dieses Training noch nicht freigegeben') ?></span></span>
            </label>
          <?php endforeach ?>
          <label class="switch"><span><b>Ich kann fahren</b><br><span class="note">für Fahrgemeinschaften</span></span>
            <input type="checkbox" name="driver" value="1" data-toggle="seats-<?= (int)$ev['id'] ?>" <?= isset($drivers[$ev['id']]) ? 'checked' : '' ?>></label>
          <div class="stack" id="seats-<?= (int)$ev['id'] ?>" <?= isset($drivers[$ev['id']]) ? '' : 'hidden' ?>>
            <label class="switch"><b>Freie Plätze</b>
              <select name="seats"><?php for ($i = 1; $i <= 8; $i++): ?><option <?= ($drivers[$ev['id']]['seats'] ?? 3) == $i ? 'selected' : '' ?>><?= $i ?></option><?php endfor ?></select></label>
            <label for="dn-<?= (int)$ev['id'] ?>" class="note">Abfahrt / Treffpunkt (freiwillig)</label>
            <input type="text" id="dn-<?= (int)$ev['id'] ?>" name="driver_note" maxlength="200" value="<?= e($drivers[$ev['id']]['note'] ?? '') ?>" placeholder="z.B. 8:45 ab Dorfplatz, Hin- und Rückfahrt">
          </div>
          <label for="note-<?= (int)$ev['id'] ?>" class="note">Bemerkung an die Leiter (freiwillig)</label>
          <input type="text" id="note-<?= (int)$ev['id'] ?>" name="note" maxlength="300" placeholder="z.B. wird um 15:30 abgeholt">
          <button class="btn" data-count-label="Anmeldung senden">Anmeldung senden</button>
        </form>
<?php
}

$st = $pdo->prepare("SELECT * FROM events WHERE status <> 'draft' AND date >= date('now', 'localtime') ORDER BY date, id");
$st->execute();
$events = $st->fetchAll();

$regs = [];
$drivers = [];
if ($events && $kidIds) {
    $in = implode(',', $kidIds);
    foreach ($pdo->query("SELECT event_id, kid_id, status, reason, by_parent_id, by_at FROM registrations WHERE kid_id IN ($in)") as $r) {
        $regs[$r['event_id']][$r['kid_id']] = $r;
    }
}
$st = $pdo->prepare('SELECT week, parent_id FROM parent_duty WHERE family_id = ?');
$st->execute([$family['id']]);
$dutyMap = array_column($st->fetchAll(), 'parent_id', 'week');
$st = $pdo->prepare('SELECT event_id, seats, note FROM drivers WHERE family_id = ?');
$st->execute([$family['id']]);
$drivers = array_column($st->fetchAll(), null, 'event_id');

// Fahrgelegenheiten anderer Familien und (nach Anmeldeschluss) die Leiter pro Event
$rides = [];
$eventLeaders = [];
if ($events) {
    $ids = implode(',', array_map('intval', array_column($events, 'id')));
    // Kontakt: der Elternteil, der die Fahrgelegenheit eingetragen hat (sonst der erste mit Handy)
    $st = $pdo->prepare("SELECT d.event_id, d.seats, d.note, f.name, COALESCE(p.name, '') AS parent_name,
            COALESCE(NULLIF(p.phone, ''), (SELECT q.phone FROM parents q WHERE q.family_id = f.id AND q.phone <> '' ORDER BY q.id LIMIT 1), '') AS phone
        FROM drivers d JOIN families f ON f.id = d.family_id LEFT JOIN parents p ON p.id = d.parent_id
        WHERE d.event_id IN ($ids) AND d.family_id <> ? ORDER BY f.name");
    $st->execute([$family['id']]);
    foreach ($st as $d) $rides[$d['event_id']][] = $d;
    foreach ($pdo->query("SELECT DISTINCT x.event_id, l.name FROM (
            SELECT event_id, leader_id FROM leader_availability WHERE status = 'yes' AND event_id IN ($ids)
            UNION SELECT event_id, leader_id FROM group_leaders WHERE event_id IN ($ids)) x
        JOIN leaders l ON l.id = x.leader_id WHERE l.role = 'leiter' ORDER BY l.name") as $r) {
        $eventLeaders[$r['event_id']][] = $r['name'];
    }
}
?>
  <?php new_events_popup(new_events_since_last_visit('parents', (int)$parent['id']), ''); ?>
  <div><p class="eyebrow"><?= e($config['site_name']) ?></p><h1>Hallo <?= trim($me['name']) !== '' ? e($me['name']) : 'Familie ' . e($family['name']) ?></h1>
    <?php if (!$multi): ?><p class="note">Kümmert sich ein anderer Elternteil manchmal um die Anmeldung? Unter <a href="<?= e($self) ?>&amp;view=eltern">Eltern</a> einen eigenen Link für ihn erstellen.</p><?php endif ?></div>
  <?php $todo = family_open_events((int)$family['id']);
  if ($todo): $rh = workflow_settings()['reminder_hours']; ?>
  <div class="card stack todo parenttodo">
    <h2>📝 Zu erledigen<?= count($todo) > 1 ? ' (' . count($todo) . ')' : '' ?></h2>
    <?php foreach ($todo as $ti => $t): $left = strtotime($t['deadline']) - time(); $urgent = $left <= $rh * 3600;
      if ($ti === 3): ?><details class="moretodo"><summary class="linkbtn">+ <?= count($todo) - 3 ?> weitere anzeigen</summary><div class="stack"><?php endif ?>
      <a class="todoitem<?= $urgent ? ' urgent' : '' ?>" href="#e<?= (int)$t['id'] ?>"><span><b><?= e($t['title']) ?></b> <span class="note"><?= fmt_date($t['date']) ?></span><br>
        <?= $urgent ? '⏰ ' : '' ?>Bitte an- oder abmelden bis <b><?= fmt_deadline($t['deadline']) ?></b><?= $left < 86400 ? ' (noch ' . max(1, (int)ceil($left / 3600)) . ' Std.)' : '' ?></span><span aria-hidden="true">›</span></a>
    <?php endforeach ?>
    <?php if (count($todo) > 3): ?></div></details><?php endif ?>
  </div>
  <?php endif ?>
  <?php install_card(parent_link($parent), true); ?>
  <?php push_card(['f' => $parent['token']], true); ?>

  <?php if ($events): $next = $events[0]; ?>
    <div class="banner <?= $next['status'] === 'cancelled' ? 'cancel' : 'ok' ?>">
      <span class="dot"></span>
      <div><b><?= $next['status'] === 'cancelled' ? 'Abgesagt' : 'Als Nächstes' ?>: <?= fmt_date($next['date']) ?></b>
      <p><?= e($next['info'] !== '' ? $next['info'] : $next['title'] . ($next['place'] !== '' ? ', ' . $next['place'] : '')) ?></p>
      <?php if ($next['meeting'] !== '' && $next['status'] !== 'cancelled'): ?><p>Treffpunkt: <?= e($next['meeting']) ?></p><?php endif ?></div>
    </div>
  <?php else: ?>
    <div class="card"><p>Im Moment sind keine Trainings ausgeschrieben.</p></div>
  <?php endif ?>

  <?php $nShow = 3; foreach ($events as $evIdx => $ev):
      if ($evIdx === $nShow): ?>
  <details class="moreevents" id="weitere"><summary class="btn ghost">Weitere Events (<?= count($events) - $nShow ?>)</summary><div class="stack">
  <?php endif;
      $r = $regs[$ev['id']] ?? [];
      $mineIn = array_filter($kids, fn($k) => ($r[$k['id']]['status'] ?? '') === 'in');
      $mineOut = array_filter($kids, fn($k) => ($r[$k['id']]['status'] ?? '') === 'out');
      // Automatische Abmeldung wegen Verletzung zählt nicht als Antwort der Familie
      $answered = (bool)array_filter($r, fn($x) => $x['reason'] !== 'Verletzt');
      $allHurt = $kids && !array_filter($kids, fn($k) => !kid_injured($k, $ev['date']));
      $closed = deadline_passed($ev);
      $cancelled = $ev['status'] === 'cancelled';
      // Hat die Familie geantwortet, aber niemand kommt: Event eingeklappt, nur «Anmeldung ändern»
      $compact = ($answered || $allHurt) && !$mineIn && !$cancelled;
  ?>
  <?php if ($compact): ?>
  <article class="card compact" id="e<?= (int)$ev['id'] ?>">
    <div class="row between"><span class="date"><?= fmt_date($ev['date']) ?><?= $ev['time_text'] !== '' ? ' · ' . e($ev['time_text']) : '' ?></span>
      <span class="pill <?= e($ev['type']) ?>"><?= e(category_name($ev)) ?></span></div>
    <h3><?= e($ev['title']) ?></h3>
    <p class="note"><?= $allHurt ? 'Verletzt gemeldet: ' . e(implode(', ', array_column($kids, 'first_name'))) : 'Niemand angemeldet' ?><?= isset($drivers[$ev['id']]) ? ' · Sie fahren mit ' . (int)$drivers[$ev['id']]['seats'] . ' Plätzen' : '' ?>
      <?php if ($by = who_answered($r, $kids, $parentById, $family['name'], (int)$parent['id'])): ?><br><?= e($by) ?><?php endif ?></p>
    <?php if (!$closed && !$allHurt): ?>
    <details class="sheet">
      <summary class="btn ghost small">Anmeldung ändern</summary>
      <?php render_register_form($ev, $kids, $r, $answered, $drivers); ?>
    </details>
    <?php endif ?>
  </article>
  <?php continue; endif ?>
  <article class="card" id="e<?= (int)$ev['id'] ?>">
    <div class="row between"><span class="date"><?= fmt_date($ev['date']) ?><?= $ev['time_text'] !== '' ? ' · ' . e($ev['time_text']) : '' ?></span>
      <span class="pill <?= e($ev['type']) ?>"><?= e(category_name($ev)) ?></span></div>
    <h2><?= e($ev['title']) ?></h2>
    <dl class="meta">
      <?php if ($ev['place'] !== ''): ?><dt>Ort</dt><dd><?= e($ev['place']) ?></dd><?php endif ?>
      <?php if ($ev['meeting'] !== ''): ?><dt>Treffpunkt</dt><dd><b><?= e($ev['meeting']) ?></b></dd><?php endif ?>
      <?php if ($ev['pickup'] !== ''): ?><dt>Ende</dt><dd><?= e($ev['pickup']) ?></dd><?php endif ?>
      <?php if ($ev['material'] !== ''): ?><dt>Mitnehmen</dt><dd><?= e($ev['material']) ?></dd><?php endif ?>
      <?php if ($ev['info'] !== ''): ?><dt>Info</dt><dd><?= e($ev['info']) ?></dd><?php endif ?>
      <dt>Anmelden bis</dt><dd><?= fmt_deadline($ev['deadline']) ?></dd>
      <?php if ($multi && !$cancelled): $duty = $dutyMap[week_of($ev['date'])[0]] ?? 0; ?><dt>Zuständig</dt><dd>
        <form method="post" class="row tight"><?= csrf_field() ?><input type="hidden" name="action" value="duty"><input type="hidden" name="date" value="<?= e($ev['date']) ?>">
          <select name="parent_id" data-autosubmit aria-label="Zuständig in dieser Woche">
            <option value="0">niemand bestimmt</option>
            <?php foreach ($parents as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$duty === (int)$p['id'] ? 'selected' : '' ?>><?= e(parent_name($p, $family['name'])) ?><?= (int)$p['id'] === (int)$parent['id'] ? ' (ich)' : '' ?></option><?php endforeach ?>
          </select><noscript><button class="btn ghost small">OK</button></noscript></form></dd><?php endif ?>
      <?php if ($closed && !empty($eventLeaders[$ev['id']])): ?><dt>Leiter</dt><dd><?= e(implode(', ', $eventLeaders[$ev['id']])) ?></dd><?php endif ?>
    </dl>
    <?php if ($ev['details'] !== ''): ?>
      <details class="more" <?= mb_strlen($ev['details']) < 280 ? 'open' : '' ?>><summary>Infos</summary><?= format_text($ev['details']) ?></details>
    <?php endif ?>
    <?php foreach (event_files((int)$ev['id']) as $f): ?>
      <a class="file" href="download.php?id=<?= (int)$f['id'] ?>&amp;f=<?= e($parent['token']) ?>" target="_blank" rel="noopener">📎 <?= e($f['orig_name']) ?> <span class="note">(<?= fmt_size((int)$f['size']) ?>)</span></a>
    <?php endforeach ?>

    <?php if ($cancelled): ?>
      <span class="pill cancelled">Abgesagt</span>
    <?php else: ?>
      <?php if ($answered || $mineOut): ?>
        <div class="chips">
          <?php foreach ($mineIn as $k): ?><span class="chip yes">✓ <?= e($k['first_name']) ?></span><?php endforeach ?>
          <?php foreach ($mineOut as $k): $hurt = ($r[$k['id']]['reason'] ?? '') === 'Verletzt'; ?><span class="chip<?= $hurt ? ' injured' : '' ?>"><?= e($k['first_name']) ?>: <?= $hurt ? 'verletzt' : 'abgemeldet' ?></span><?php endforeach ?>
          <?php if (isset($drivers[$ev['id']])): ?><span class="chip yes">Sie fahren · <?= (int)$drivers[$ev['id']]['seats'] ?> Plätze</span><?php endif ?>
        </div>
        <?php if ($by = who_answered($r, $kids, $parentById, $family['name'], (int)$parent['id'])): ?><p class="note"><?= e($by) ?></p><?php endif ?>
      <?php endif ?>

      <?php if ($mineIn && !isset($drivers[$ev['id']])): $evRides = $rides[$ev['id']] ?? []; ?>
        <div class="drivers">
          <b>Fahrgelegenheiten</b>
          <?php foreach ($evRides as $d):
              $msg = 'Hallo ' . ($d['parent_name'] !== '' ? $d['parent_name'] : 'Familie ' . $d['name']) . ', hätten Sie für «' . $ev['title'] . '» am ' . fmt_date($ev['date']) . ' noch Platz für ' . implode(' und ', array_column($mineIn, 'first_name')) . '? ' . (trim($me['name']) !== '' ? $me['name'] . ', ' : '') . 'Familie ' . $family['name']; ?>
            <p>🚗 <b>Familie <?= e($d['name']) ?><?= $d['parent_name'] !== '' ? ' (' . e($d['parent_name']) . ')' : '' ?></b> · <?= (int)$d['seats'] ?> <?= (int)$d['seats'] === 1 ? 'Platz' : 'Plätze' ?><?= $d['note'] !== '' ? '<br><span class="note">' . e($d['note']) . '</span>' : '' ?>
              <?php if ($d['phone'] !== ''): ?><br><a href="<?= e(wa_link($msg, $d['phone'])) ?>" target="_blank" rel="noopener">WhatsApp</a> · <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $d['phone'])) ?>">Anrufen</a><?php endif ?></p>
          <?php endforeach ?>
          <?php if (!$evRides): ?><p class="note">Noch keine Familie bietet Plätze an.</p><?php endif ?>
        </div>
      <?php endif ?>

      <?php if (!$closed): ?>
      <details class="sheet" <?= $answered ? '' : 'open' ?>>
        <summary class="btn<?= $answered ? ' ghost' : '' ?>"><?= $answered ? 'Anmeldung ändern' : 'Anmelden' ?></summary>
        <?php render_register_form($ev, $kids, $r, $answered, $drivers); ?>
      </details>
      <?php else: ?>
        <p class="note">Anmeldeschluss vorbei. Änderungen bitte direkt der Leitung melden.</p>
      <?php endif ?>

      <?php if ($mineIn): ?>
      <details class="sheet">
        <summary class="btn ghost">Abmelden / krank</summary>
        <form method="post" class="stack"><?= csrf_field() ?>
          <input type="hidden" name="action" value="signoff"><input type="hidden" name="event_id" value="<?= (int)$ev['id'] ?>">
          <?php foreach ($mineIn as $k): ?>
            <label class="kid"><input type="checkbox" name="kids[]" value="<?= (int)$k['id'] ?>"><span class="nm"><?= e($k['first_name']) ?></span></label>
          <?php endforeach ?>
          <label for="reason-<?= (int)$ev['id'] ?>" class="note">Grund</label>
          <select id="reason-<?= (int)$ev['id'] ?>" name="reason"><option>Krank</option><option>Verhindert</option><option>Anderes</option></select>
          <button class="btn red">Abmelden</button>
        </form>
      </details>
      <?php endif ?>
    <?php endif ?>
  </article>
  <?php endforeach ?>
  <?php if (count($events) > $nShow): ?></div></details><?php endif ?>
  <?php $nr = array_values(array_filter(race_calendar(), fn($r) => $r['status'] !== 'cancelled' && $r['date'] >= date('Y-m-d')));
  if ($nr): ?>
  <a class="card racelink" href="<?= e($self) ?>&amp;view=rennen"><span class="racelinkicon" aria-hidden="true">🏁</span>
    <span><b>Rennkalender <?= e(season_label()) ?></b><br><span class="note"><?= count($nr) ?> <?= count($nr) === 1 ? 'Rennen' : 'Rennen' ?> geplant · nächstes <?= fmt_date($nr[0]['date']) ?> · auch als PDF</span></span><span class="go" aria-hidden="true">›</span></a>
  <?php endif ?>
<?php layout_foot();
