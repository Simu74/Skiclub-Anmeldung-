<?php
// Einstellungen: alles, was es nicht direkt im Ablauf Erstellen → Planen → Durchführen → Abschliessen braucht.
// Leiter: eigener Plan, Handy, Passwort. Hauptleiter zusätzlich Familien, Vorlagen, Team, Excel.
// Admin zusätzlich Logo und App-Infos (die Saisonplanung hat beim Admin einen eigenen Reiter).

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

$me = require_leader();
$isHead = has_role($me, 'hauptleiter');
$isAdmin = has_role($me, 'admin');
$pdo = db();

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    if ($a === 'password') {
        $new = (string)($_POST['password'] ?? '');
        if (!password_verify((string)($_POST['current'] ?? ''), $me['pass_hash'])) {
            flash('Das aktuelle Passwort stimmt nicht.');
        } elseif (strlen($new) < 10) {
            flash('Das neue Passwort braucht mindestens 10 Zeichen.');
        } else {
            $pdo->prepare('UPDATE leaders SET pass_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            if (!empty($_COOKIE[REMEMBER_COOKIE])) {
                $st = $pdo->prepare('SELECT * FROM leaders WHERE id = ?'); $st->execute([$me['id']]);
                remember_cookie_set($st->fetch() ?: null);
            }
            flash('Passwort geändert.');
        }
    } elseif ($a === 'phone') {
        $pdo->prepare('UPDATE leaders SET phone = ?, email = ? WHERE id = ?')->execute([trim(mb_substr((string)($_POST['phone'] ?? ''), 0, 40)), clean_email((string)($_POST['email'] ?? '')), $me['id']]);
        flash('Kontakt gespeichert.');
    } elseif ($isHead && $a === 'workflow') {
        $emails = email_list((string)($_POST['report_emails'] ?? ''));
        set_setting('report_emails', implode(', ', $emails));
        set_setting('report_hours', (string)max(0, min(72, (int)($_POST['report_hours'] ?? 2))));
        set_setting('reminder_hours', (string)max(1, min(168, (int)($_POST['reminder_hours'] ?? 24))));
        set_setting('reminder_mail', empty($_POST['reminder_mail']) ? '0' : '1');
        set_setting('reminder_push', empty($_POST['reminder_push']) ? '0' : '1');
        set_setting('lock_days', (string)max(0, min(30, (int)($_POST['lock_days'] ?? 7))));
        set_setting('presence_push', (string)max(-1, min(24, (int)($_POST['presence_push'] ?? 1))));
        flash(trim((string)($_POST['report_emails'] ?? '')) !== '' && !$emails ? 'Gespeichert, aber die E-Mail-Adresse ist ungültig.' : 'Einstellungen gespeichert.');
    } elseif ($isAdmin && $a === 'cron_new') {
        set_setting('cron_key', '');
        cron_key();
        flash('Neuer Schlüssel erstellt. Bitte die Adresse der geplanten Aufgabe anpassen.');
    } elseif ($isAdmin && $a === 'logo') {
        $f = $_FILES['logo'] ?? null;
        $role = (string)($_POST['role'] ?? '');
        $target = isset(APP_ROLES[$role]) ? role_logo_file($role) : $config['data_dir'] . '/logo.png';
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            flash('Bitte eine Bilddatei auswählen.');
        } elseif ($f['size'] > 5 * 1024 * 1024) {
            flash('Das Bild ist zu gross (max. 5 MB).');
        } elseif (!function_exists('imagecreatefromstring') || !($img = @imagecreatefromstring((string)file_get_contents($f['tmp_name'])))) {
            flash('Das Bild konnte nicht gelesen werden. Bitte PNG oder JPG verwenden.');
        } else {
            // Als PNG speichern, höchstens 1024 Pixel
            $w = imagesx($img);
            $h = imagesy($img);
            $scale = min(1, 1024 / max($w, $h));
            $out = imagecreatetruecolor(max(1, (int)round($w * $scale)), max(1, (int)round($h * $scale)));
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
            imagepng($out, $target);
            flash((isset(APP_ROLES[$role]) ? 'Logo für ' . APP_ROLES[$role]['label'] : 'Klub-Logo') . ' gespeichert. Auf dem Handy die App neu zum Home-Bildschirm hinzufügen, damit das neue Symbol erscheint.');
        }
    } elseif ($isAdmin && $a === 'logo_reset') {
        $role = (string)($_POST['role'] ?? '');
        @unlink(isset(APP_ROLES[$role]) ? role_logo_file($role) : $config['data_dir'] . '/logo.png');
        flash(isset(APP_ROLES[$role]) ? 'Für ' . APP_ROLES[$role]['label'] . ' gilt wieder das Klub-Logo mit Rollen-Band.' : 'Standard-Symbol wird wieder verwendet.');
    } elseif ($isAdmin && $a === 'role_badges') {
        set_setting('role_badges', empty($_POST['role_badges']) ? '0' : '1');
        flash('Gespeichert.');
    }
    redirect('settings.php');
}

layout_head('Einstellungen', admin_nav(), 'settings.php');
?>
<div><p class="eyebrow"><?= e($me['name']) ?> · <?= e(ROLES[$me['role']]) ?></p><h1>Einstellungen</h1></div>

<?php install_card(base_url() . '/admin/', false, false); ?>
<?php if (leads($me)) push_card(['csrf' => csrf_token()]); // Push nur für Leiter und Eltern ?>
<?php if (leads($me)): ?>
<?php $next = leader_termine((int)$me['id'], date('Y-m-d'), '9999-12-31', 3); ?>
<div class="card stack">
  <div class="row between"><h3>Meine Termine</h3><a class="linkbtn" href="plan.php?druck=mein">Alle ›</a></div>
  <?php if ($next): ?><div class="termine"><?php foreach ($next as $ev) render_termin($ev); ?></div>
  <?php else: ?><p class="note">Du bist noch für keine kommenden Termine eingetragen. Trag deine Tage unter <a href="verfuegbar.php">Plan</a> ein.</p><?php endif ?>
  <a class="btn ghost small" href="plan.php?druck=mein">Ganze Saison ansehen oder drucken</a>
</div>
<?php endif ?>

<?php if ($isHead && !$isAdmin):
    $nFamilies = (int)$pdo->query('SELECT COUNT(*) FROM families')->fetchColumn();
    $nKids = (int)$pdo->query('SELECT COUNT(*) FROM kids WHERE active = 1')->fetchColumn();
    $nTpl = (int)$pdo->query('SELECT COUNT(*) FROM event_templates')->fetchColumn(); ?>
<div class="card stack">
  <div class="row between"><h3>Familien &amp; Kinder</h3><span class="pill"><?= $nFamilies ?> Familien · <?= $nKids ?> Kinder</span></div>
  <p class="note">Kinder einstufen, verletzt melden, Links senden, Rückmeldungen der Leiter übernehmen. Familien erfassen und bearbeiten macht der Admin.</p>
  <div class="btnrow"><a class="btn small" href="families.php">Kinder einstufen</a><a class="btn ghost small" href="families.php?export=1">Export Excel</a></div>
</div>
<div class="card stack">
  <div class="row between"><h3>Vorlagen &amp; Kategorien</h3><span class="pill"><?= $nTpl ?> Vorlagen</span></div>
  <div class="btnrow"><a class="btn small" href="templates.php">Vorlagen öffnen</a></div>
</div>
<div class="card stack">
  <h3>Leiterplanung</h3>
  <div class="btnrow"><a class="btn small" href="leaders.php">Team</a><a class="btn ghost small" href="kalender.php">Kalender Excel (Import/Export)</a><a class="btn ghost small" href="plan.php?export=1">Export Excel pro Event</a><a class="btn ghost small" href="import.php?art=plan">Import Excel pro Event</a><a class="btn ghost small" href="plan.php?druck=alle">Gesamtplan drucken</a></div>
</div>
<?php endif ?>

<?php if ($isHead): $ws = workflow_settings(); ?>
<form method="post" class="card stack" id="abschluss"><?= csrf_field() ?><input type="hidden" name="action" value="workflow">
  <h3>Erinnerungen &amp; Abschluss</h3>
  <label for="rh">Familien ohne Antwort erinnern</label>
  <select id="rh" name="reminder_hours"><?php foreach ([6, 12, 24, 36, 48, 72] as $h): ?><option value="<?= $h ?>" <?= $ws['reminder_hours'] === $h ? 'selected' : '' ?>><?= $h ?> Stunden vor Anmeldeschluss</option><?php endforeach ?></select>
  <label class="switch"><span><b>Erinnerung automatisch per E-Mail</b><br><span class="note">an Familien mit E-Mail-Adresse. Für die anderen erscheint unter «Events» eine Aufgabe mit WhatsApp-Knopf.</span></span>
    <input type="checkbox" name="reminder_mail" value="1" <?= $ws['reminder_mail'] ? 'checked' : '' ?>></label>
  <label class="switch"><span><b>Erinnerung als Push-Mitteilung</b><br><span class="note">an Eltern ohne Antwort, die Mitteilungen eingeschaltet haben (gleicher Zeitpunkt).</span></span>
    <input type="checkbox" name="reminder_push" value="1" <?= $ws['reminder_push'] ? 'checked' : '' ?>></label>
  <label for="re">Präsenzliste (J+S) per E-Mail an</label>
  <input type="text" id="re" name="report_emails" value="<?= e($ws['report_emails']) ?>" placeholder="name@beispiel.ch, zweite@beispiel.ch" inputmode="email">
  <label for="rp">Senden</label>
  <select id="rp" name="report_hours"><?php foreach ([0, 1, 2, 3, 4, 6, 12, 24] as $h): ?><option value="<?= $h ?>" <?= $ws['report_hours'] === $h ? 'selected' : '' ?>><?= $h === 0 ? 'direkt nach Trainingsende' : "$h Stunden nach Trainingsende" ?></option><?php endforeach ?></select>
  <p class="note">Die Liste enthält die anwesenden Kinder, kranke und verletzte Kinder und die Leiter. Fehlt die Präsenz einer Gruppe, steht das in der E-Mail und unter «Events» erscheint eine Aufgabe, um den Leiter zu erinnern.</p>
  <label for="pp">Leiter ohne Präsenz per Push erinnern</label>
  <select id="pp" name="presence_push"><?php foreach ([-1, 0, 1, 2, 3, 6] as $h): ?><option value="<?= $h ?>" <?= $ws['presence_push'] === $h ? 'selected' : '' ?>><?= $h === -1 ? 'nicht automatisch' : ($h === 0 ? 'direkt nach Trainingsende' : "$h " . ($h === 1 ? 'Stunde' : 'Stunden') . ' nach Trainingsende') ?></option><?php endforeach ?></select>
  <p class="note">Geht an Leiter, deren Gruppe noch keine Präsenz hat und die Mitteilungen eingeschaltet haben. Am besten vor dem Versand der Präsenzliste. Unter «Abschluss» beim Event geht es auch von Hand.</p>
  <label for="lk">Leiter können sich selbst austragen bis</label>
  <select id="lk" name="lock_days"><?php foreach ([0, 2, 3, 5, 7, 10, 14] as $d): ?><option value="<?= $d ?>" <?= $ws['lock_days'] === $d ? 'selected' : '' ?>><?= $d === 0 ? 'jederzeit (keine Sperre)' : "$d Tage vor dem Event" ?></option><?php endforeach ?></select>
  <p class="note">Danach geht nur noch «Abmeldung anfragen» mit Grund. Die Anfrage erscheint unter «Zu erledigen» und im Plan, dort annehmen oder ablehnen. Zusätzlich eintragen geht immer.</p>
  <button class="btn ghost small">Speichern</button>
</form>
<?php endif ?>

<?php if ($isAdmin): $cronUrl = base_url() . '/cron.php?key=' . cron_key(); $last = setting('cron_last_run'); ?>
<div class="card stack">
  <h3>Geplante Aufgabe (Cron)</h3>
  <p class="note">Damit Erinnerungen und Präsenzlisten pünktlich verschickt werden, auch wenn niemand die App öffnet. Bei alwaysdata: <b>Erweitert › Geplante Aufgaben › Hinzufügen</b>, Typ «URL aufrufen», diese Adresse eintragen, Häufigkeit alle 15 Minuten.</p>
  <div class="row"><input type="text" id="cronurl" value="<?= e($cronUrl) ?>" readonly class="linkfield" aria-label="Adresse für die geplante Aufgabe">
    <button type="button" class="btn ghost small" data-copy="cronurl">Kopieren</button></div>
  <p class="note"><?= $last !== '' ? 'Zuletzt gelaufen: ' . e(date('d.m.Y H:i', strtotime($last))) : 'Noch nie gelaufen. Ohne geplante Aufgabe prüft die App beim Öffnen einer Seite (höchstens alle 10 Minuten).' ?></p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cron_new"><button class="linkbtn">Neuen Schlüssel erstellen</button></form>
</div>
<?php endif ?>

<div class="card stack" id="konto">
  <div class="row between"><h3>Mein Konto</h3><span class="note"><?= e($me['username']) ?></span></div>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="phone">
    <label for="myphone">Handy <span class="note">(für WhatsApp-Nachrichten an dich)</span></label>
    <input type="tel" id="myphone" name="phone" value="<?= e($me['phone']) ?>">
    <label for="mymail">E-Mail <span class="note">(für Infos ans Team)</span></label>
    <input type="email" id="mymail" name="email" value="<?= e($me['email'] ?? '') ?>">
    <button class="btn ghost">Kontakt speichern</button>
  </form>
  <details class="pwbox"><summary class="btn ghost">🔑 Passwort ändern</summary>
    <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="password">
      <label for="cur">Aktuelles Passwort</label><input type="password" id="cur" name="current" autocomplete="current-password" required>
      <label for="np">Neues Passwort (mind. 10 Zeichen)</label><input type="password" id="np" name="password" minlength="10" autocomplete="new-password" required>
      <button class="btn">Passwort ändern</button>
    </form>
  </details>
</div>

<?php if ($isAdmin): $hasLogo = is_file($config['data_dir'] . '/logo.png'); ?>
<section class="card stack" id="logos">
  <h3>Logos für den Home-Bildschirm</h3>
  <p class="note">Jede Rolle hat ihr eigenes Symbol und ihren eigenen Namen auf dem Handy. Standard: Klub-Logo mit farbigem Band (Eltern grün, Leiter blau, Hauptleiter orange, Admin rot). Zum Ändern auf ein Symbol tippen und ein eigenes Bild hochladen.</p>
  <div class="logogrid">
    <?php foreach (APP_ROLES as $rk => $ri): $own = is_file(role_logo_file($rk)); ?>
    <details class="logobox">
      <summary><img src="../icon.php?s=192&amp;r=<?= $rk ?>&amp;v=<?= e(icon_version($rk)) ?>" alt="Symbol <?= e($ri['label']) ?>" width="72" height="72" class="appicon">
        <b><?= e($ri['label']) ?></b><span class="note"><?= e($ri['short']) ?><?= $own ? ' · eigenes Bild' : '' ?></span></summary>
      <form method="post" enctype="multipart/form-data" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="logo"><input type="hidden" name="role" value="<?= $rk ?>">
        <label for="logo-<?= $rk ?>" class="sr">Logo <?= e($ri['label']) ?></label><input type="file" id="logo-<?= $rk ?>" name="logo" accept="image/png,image/jpeg" required>
        <button class="btn ghost small">Hochladen</button></form>
      <?php if ($own): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="logo_reset"><input type="hidden" name="role" value="<?= $rk ?>"><button class="linkbtn">Eigenes Bild entfernen</button></form><?php endif ?>
    </details>
    <?php endforeach ?>
  </div>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="role_badges">
    <label class="switch"><span><b>Farbiges Rollen-Band</b><br><span class="note">auf dem Klub-Logo, wenn für die Rolle kein eigenes Bild hochgeladen ist</span></span>
      <input type="checkbox" name="role_badges" value="1" <?= setting('role_badges', '1') === '1' ? 'checked' : '' ?> data-autosubmit></label>
  </form>
  <details class="logobox">
    <summary><img src="../icon.php?s=192&amp;v=<?= e(icon_version()) ?>" alt="Klub-Logo" width="56" height="56" class="appicon"><span><b>Klub-Logo</b><br><span class="note"><?= $hasLogo ? 'eigenes Bild' : 'Standard' ?> · Grundlage für alle Rollen. Tippen zum Ändern.</span></span></summary>
    <form method="post" enctype="multipart/form-data" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="logo">
      <p class="note">Am besten ein quadratisches PNG, mindestens 512×512 Pixel.</p>
      <label for="logo" class="sr">Klub-Logo</label><input type="file" id="logo" name="logo" accept="image/png,image/jpeg" required>
      <button class="btn ghost small">Klub-Logo hochladen</button></form>
    <?php if ($hasLogo): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="logo_reset"><button class="linkbtn">Eigenes Klub-Logo entfernen</button></form><?php endif ?>
  </details>
  <p class="note">Wer die App schon auf dem Home-Bildschirm hat, sieht ein neues Symbol erst, wenn er sie neu hinzufügt.</p>
</section>
<?php endif ?>

<div class="card stack">
  <h3>Info für den Support</h3>
  <p>Version <b><?= e(APP_VERSION) ?></b> · PHP <?= e(PHP_VERSION) ?></p>
  <p class="note">Die Versionsnummer steht auch unten auf jeder Seite. Bei Fragen oder Fehlern bitte immer angeben.</p>
</div>
<?php layout_foot();
