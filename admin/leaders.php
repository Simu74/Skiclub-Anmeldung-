<?php
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

$me = require_leader();
$isAdmin = has_role($me, 'admin');
$isHead = has_role($me, 'hauptleiter');
if (!$isHead) {
    // Leiter haben keine Team-Seite, nur ihre Einstellungen
    redirect('settings.php');
}
$pdo = db();

function admin_count(): int
{
    return (int)db()->query("SELECT COUNT(*) FROM leaders WHERE role = 'admin'")->fetchColumn();
}

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    $role = array_key_exists($_POST['role'] ?? '', ROLES) ? $_POST['role'] : 'leiter';
    $lid = (int)($_POST['leader_id'] ?? 0);
    if ($isAdmin && $a === 'add') {
        $user = trim((string)$_POST['username']);
        $pass = (string)$_POST['password'];
        $exists = $pdo->prepare('SELECT 1 FROM leaders WHERE username = ?');
        $exists->execute([$user]);
        if (trim((string)$_POST['name']) === '' || $user === '' || strlen($pass) < 10) {
            flash('Bitte Name, Benutzername und ein Passwort mit mind. 10 Zeichen angeben.');
        } elseif ($exists->fetchColumn()) {
            flash('Diesen Benutzernamen gibt es schon.');
        } else {
            $pdo->prepare('INSERT INTO leaders (name, phone, email, username, pass_hash, is_admin, role) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
                trim((string)$_POST['name']), trim((string)$_POST['phone']), clean_email((string)($_POST['email'] ?? '')), $user, password_hash($pass, PASSWORD_DEFAULT), $role === 'admin' ? 1 : 0, $role,
            ]);
            flash(ROLES[$role] . ' hinzugefügt.');
        }
    } elseif ($isAdmin && $a === 'edit') {
        $name = trim((string)($_POST['name'] ?? ''));
        $user = trim((string)($_POST['username'] ?? ''));
        $exists = $pdo->prepare('SELECT 1 FROM leaders WHERE username = ? AND id <> ?');
        $exists->execute([$user, $lid]);
        if ($name === '' || $user === '') {
            flash('Name und Benutzername dürfen nicht leer sein.');
        } elseif ($exists->fetchColumn()) {
            flash('Diesen Benutzernamen gibt es schon.');
        } elseif ($lid === (int)$me['id'] && $role !== 'admin' && admin_count() <= 1) {
            flash('Es braucht mindestens einen Admin.');
        } else {
            $pdo->prepare('UPDATE leaders SET name = ?, phone = ?, email = ?, username = ?, role = ?, is_admin = ? WHERE id = ?')
                ->execute([$name, trim((string)($_POST['phone'] ?? '')), clean_email((string)($_POST['email'] ?? '')), $user, $role, $role === 'admin' ? 1 : 0, $lid]);
            flash('Gespeichert.');
        }
    } elseif ($isAdmin && $a === 'role') {
        if ($lid === (int)$me['id'] && $role !== 'admin' && admin_count() <= 1) {
            flash('Es braucht mindestens einen Admin.');
        } else {
            $pdo->prepare('UPDATE leaders SET role = ?, is_admin = ? WHERE id = ?')->execute([$role, $role === 'admin' ? 1 : 0, $lid]);
            flash('Rolle geändert.');
        }
    } elseif ($isAdmin && $a === 'reset') {
        $pass = (string)($_POST['password'] ?? '');
        if (strlen($pass) < 10) {
            flash('Das neue Passwort braucht mindestens 10 Zeichen.');
        } else {
            $pdo->prepare('UPDATE leaders SET pass_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $lid]);
            flash('Passwort zurückgesetzt. Bitte persönlich mitteilen.');
        }
    } elseif ($isAdmin && $a === 'access' && $lid !== (int)$me['id']) {
        // Zugang senden: neues Initialpasswort setzen und den fertigen Text in WhatsApp oder im E-Mail öffnen.
        // Abschicken macht der Admin von Hand (keine API).
        $st = $pdo->prepare('SELECT * FROM leaders WHERE id = ?');
        $st->execute([$lid]);
        $l = $st->fetch();
        $via = ($_POST['via'] ?? '') === 'mail' ? 'mail' : 'wa';
        if (!$l || ($via === 'wa' && trim($l['phone']) === '') || ($via === 'mail' && trim($l['email']) === '')) {
            flash($via === 'wa' ? 'Für WhatsApp fehlt die Handynummer.' : 'Es ist keine E-Mail-Adresse erfasst.');
            redirect('leaders.php');
        }
        $pass = initial_password();
        $pdo->prepare('UPDATE leaders SET pass_hash = ?, access_sent_at = ? WHERE id = ?')
            ->execute([password_hash($pass, PASSWORD_DEFAULT), date('Y-m-d H:i:s'), $lid]);
        $msg = access_message($l, $pass);
        redirect($via === 'wa'
            ? wa_link($msg, $l['phone'])
            : 'mailto:' . rawurlencode($l['email']) . '?subject=' . rawurlencode('Dein Zugang zur JO-App') . '&body=' . rawurlencode($msg));
    } elseif ($isAdmin && $a === 'delete' && $lid !== (int)$me['id']) {
        $pdo->prepare('DELETE FROM leaders WHERE id = ?')->execute([$lid]);
        flash('Person entfernt.');
    }
    redirect('leaders.php');
}

// Team nach Rolle unterteilt (Admins, Hauptleiter, Leiter), innerhalb alphabetisch A–Z
$byRole = ['admin' => [], 'hauptleiter' => [], 'leiter' => []];
foreach ($pdo->query('SELECT * FROM leaders ORDER BY name COLLATE NOCASE') as $l) $byRole[$l['role']][] = $l;
$roleTitles = ['leiter' => 'Leiter', 'hauptleiter' => 'Hauptleiter', 'admin' => 'Admins'];
layout_head('Team', admin_nav(), settings_home()[0]);
?>
<div><p class="eyebrow"><a href="<?= settings_home()[0] ?>">← <?= settings_home()[1] ?></a></p><h1>Team: Leiter &amp; Rollen</h1></div>

<?php foreach ($byRole as $rk => $people): if (!$people) continue; ?>
<div class="card">
  <div class="row between"><h3><?= $roleTitles[$rk] ?></h3><span class="pill"><?= count($people) ?></span></div>
  <?php foreach ($people as $l): ?>
    <?php if ($isAdmin): ?>
    <details class="person"><summary class="gkid"><span class="nm"><b><?= e($l['name']) ?></b> <span class="note"><?= e($l['username']) ?><?= $l['phone'] !== '' ? ' · ' . e($l['phone']) : '' ?></span></span><span class="note">bearbeiten</span></summary>
      <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="leader_id" value="<?= (int)$l['id'] ?>">
        <label for="en<?= (int)$l['id'] ?>">Name</label><input type="text" id="en<?= (int)$l['id'] ?>" name="name" value="<?= e($l['name']) ?>" required>
        <label for="ep<?= (int)$l['id'] ?>">Handy (für WhatsApp)</label><input type="tel" id="ep<?= (int)$l['id'] ?>" name="phone" value="<?= e($l['phone']) ?>">
        <label for="em<?= (int)$l['id'] ?>">E-Mail</label><input type="email" id="em<?= (int)$l['id'] ?>" name="email" value="<?= e($l['email']) ?>">
        <label for="eu<?= (int)$l['id'] ?>">Benutzername</label><input type="text" id="eu<?= (int)$l['id'] ?>" name="username" value="<?= e($l['username']) ?>" required>
        <label for="er<?= (int)$l['id'] ?>">Rolle</label>
        <select id="er<?= (int)$l['id'] ?>" name="role"><?php foreach (ROLES as $rk2 => $rv): ?><option value="<?= $rk2 ?>" <?= $l['role'] === $rk2 ? 'selected' : '' ?>><?= $rv ?></option><?php endforeach ?></select>
        <button class="btn small">Speichern</button>
      </form>
      <?php if ((int)$l['id'] !== (int)$me['id']): ?>
        <form method="post" class="row nowrap"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="leader_id" value="<?= (int)$l['id'] ?>">
          <input type="text" name="password" minlength="10" placeholder="Neues Passwort (mind. 10 Zeichen)" aria-label="Neues Passwort" required>
          <button class="btn ghost small">Passwort setzen</button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="leader_id" value="<?= (int)$l['id'] ?>"><button class="linkbtn"><?= e($l['name']) ?> entfernen</button></form>
      <?php endif ?>
    </details>
    <?php else: ?>
    <div class="gkid"><span class="nm"><b><?= e($l['name']) ?></b> <span class="note"><?= e($l['username']) ?><?= $l['phone'] !== '' ? ' · ' . e($l['phone']) : '' ?></span></span></div>
    <?php endif ?>
  <?php endforeach ?>
</div>
<?php endforeach ?>

<?php if ($isAdmin):
    $others = array_filter(array_merge($byRole['leiter'], $byRole['hauptleiter'], $byRole['admin']), fn($l) => (int)$l['id'] !== (int)$me['id']);
    if ($others): ?>
<div class="card stack" id="zugang">
  <h3>Zugang senden</h3>
  <p class="note">Schickt Link, Benutzername, ein <b>neues Initialpasswort</b>, die Schritte zum Installieren der App und die passende Anleitung (PDF). Der Text öffnet sich fertig in WhatsApp (oder im E-Mail), du musst nur noch auf Senden tippen. Achtung: Das bisherige Passwort gilt danach nicht mehr, die Person muss sich neu anmelden.</p>
  <?php foreach ($others as $l): ?>
    <div class="row between"><span><b><?= e($l['name']) ?></b> <span class="note">· <?= e(ROLES[$l['role']] ?? $l['role']) ?> · <?= $l['access_sent_at'] ? 'gesendet ' . e(date('d.m.Y', strtotime($l['access_sent_at']))) : 'noch nicht gesendet' ?></span></span>
      <span class="row tight">
        <?php if (trim($l['phone']) !== ''): ?><form method="post" target="_blank" data-access-form><?= csrf_field() ?><input type="hidden" name="action" value="access"><input type="hidden" name="via" value="wa"><input type="hidden" name="leader_id" value="<?= (int)$l['id'] ?>"><button class="linkbtn">per WhatsApp</button></form><?php endif ?>
        <?php if (trim($l['email']) !== ''): ?><form method="post" data-access-form><?= csrf_field() ?><input type="hidden" name="action" value="access"><input type="hidden" name="via" value="mail"><input type="hidden" name="leader_id" value="<?= (int)$l['id'] ?>"><button class="linkbtn">per E-Mail</button></form><?php endif ?>
        <?php if (trim($l['phone']) === '' && trim($l['email']) === ''): ?><span class="note">Handy oder E-Mail fehlt</span><?php endif ?>
      </span></div>
  <?php endforeach ?>
</div>
<script>
// Nach dem Öffnen von WhatsApp die Liste neu laden, damit «gesendet …» erscheint
document.querySelectorAll('[data-access-form]').forEach(f => f.addEventListener('submit', () => setTimeout(() => location.reload(), 1500)));
</script>
<?php endif; endif ?>

<?php if ($byRole['leiter']):
    $cnt = array_column($pdo->query("SELECT leader_id, COUNT(*) AS n FROM leader_dates WHERE date >= date('now', 'localtime') GROUP BY leader_id")->fetchAll(), 'n', 'leader_id'); ?>
<div class="card stack">
  <h3>Verfügbarkeits-Kalender</h3>
  <p class="note">Jeder Leiter markiert in der App unter <b>Plan › Mein Kalender</b> die Tage, an denen er leiten kann. Bei der Planung stehen dann zuerst die verfügbaren Leiter zur Auswahl. Den persönlichen Link (ohne Login) braucht es nur noch als Erinnerung oder für Leiter ohne Login.</p>
  <?php foreach ($byRole['leiter'] as $l): $link = leader_cal_link($l);
      $msg = "Hallo {$l['name']}! Bitte trag in der App unter Plan › Mein Kalender ein, an welchen Tagen du in dieser Saison leiten kannst. Oder direkt hier:\n$link"; ?>
    <p class="row between"><span><b><?= e($l['name']) ?></b> <span class="note">· <?= (int)($cnt[$l['id']] ?? 0) ?> Tage verfügbar</span></span>
      <span class="row tight">
        <?php if ($l['phone'] !== ''): ?><a class="linkbtn" target="_blank" rel="noopener" href="<?= e(wa_link($msg, $l['phone'])) ?>">per WhatsApp</a><?php endif ?>
        <a class="linkbtn" href="mailto:?subject=<?= rawurlencode('Verfügbarkeit JO') ?>&amp;body=<?= rawurlencode($msg) ?>">per E-Mail</a>
      </span></p>
  <?php endforeach ?>
</div>
<?php endif ?>

<div class="card">
  <h3>Was darf welche Rolle?</h3>
  <p><b>Leiter:</b> trägt sich in «Meine Planung» ein, leitet Gruppen, erfasst Präsenz und Rückmeldungen zu Kindern. Nur Leiter erscheinen in der Leiterplanung und in den Gruppen.</p>
  <p><b>Hauptleiter:</b> plant: Events erstellen, freigeben, zurückziehen, absagen und löschen, Leiterplanung führen, Gruppen einteilen, Familien, Vorlagen, WhatsApp-Nachrichten. Leitet selber keine Gruppe.</p>
  <p><b>Admin:</b> Saisonplanung (Familien, Leiter, Vorlagen, Kommunikation), Team und Rollen, Statistik, Logo. Erstellt und plant keine Events (keine Reiter «Events» und «Plan»).</p>
  <p class="note">Wer plant und selber leitet, braucht zwei Logins: eines als Hauptleiter und eines als Leiter.</p>
</div>

<?php if ($isAdmin): ?>
<details class="card"><summary class="btn small">+ Person hinzufügen</summary>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label for="ln">Name</label><input type="text" id="ln" name="name" required>
    <label for="lp">Handy (für WhatsApp)</label><input type="tel" id="lp" name="phone">
    <label for="lm">E-Mail</label><input type="email" id="lm" name="email">
    <label for="lr">Rolle</label>
    <select id="lr" name="role"><?php foreach (ROLES as $rk => $rv): ?><option value="<?= $rk ?>"><?= $rv ?></option><?php endforeach ?></select>
    <label for="lu">Benutzername</label><input type="text" id="lu" name="username" required>
    <label for="lpw">Startpasswort (mind. 10 Zeichen, bitte persönlich mitteilen)</label><input type="text" id="lpw" name="password" minlength="10" required>
    <button class="btn">Hinzufügen</button>
  </form>
</details>
<?php endif ?>
<?php layout_foot();
