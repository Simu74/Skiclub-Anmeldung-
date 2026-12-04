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
            flash('Passwort geändert.');
        }
    } elseif ($a === 'phone') {
        $pdo->prepare('UPDATE leaders SET phone = ? WHERE id = ?')->execute([trim(mb_substr((string)($_POST['phone'] ?? ''), 0, 40)), $me['id']]);
        flash('Handynummer gespeichert.');
    } elseif ($isAdmin && $a === 'logo') {
        $f = $_FILES['logo'] ?? null;
        $target = $config['data_dir'] . '/logo.png';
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
            flash('Logo gespeichert. Auf dem Handy den Link neu zum Home-Bildschirm hinzufügen, damit das neue Symbol erscheint.');
        }
    } elseif ($isAdmin && $a === 'logo_reset') {
        @unlink($config['data_dir'] . '/logo.png');
        flash('Standard-Symbol wird wieder verwendet.');
    }
    redirect('settings.php');
}

layout_head('Einstellungen', admin_nav(), 'settings.php');
?>
<div><p class="eyebrow"><?= e($me['name']) ?> · <?= e(ROLES[$me['role']]) ?></p><h1>Einstellungen</h1></div>

<?php if (leads($me)): ?>
<div class="card stack">
  <h3>Mein Plan drucken</h3>
  <p class="note">Für die ganze Saison, zum Ausdrucken oder als PDF.</p>
  <a class="btn" href="plan.php?druck=mein">Meine Einsätze</a>
  <a class="btn ghost" href="plan.php?druck=termine">Alle Termine (Übersicht)</a>
</div>
<?php endif ?>

<?php if ($isHead && !$isAdmin):
    $nFamilies = (int)$pdo->query('SELECT COUNT(*) FROM families')->fetchColumn();
    $nKids = (int)$pdo->query('SELECT COUNT(*) FROM kids WHERE active = 1')->fetchColumn();
    $nTpl = (int)$pdo->query('SELECT COUNT(*) FROM event_templates')->fetchColumn(); ?>
<div class="card stack">
  <div class="row between"><h3>Familien &amp; Kinder</h3><span class="pill"><?= $nFamilies ?> Familien · <?= $nKids ?> Kinder</span></div>
  <p class="note">Kinder einstufen, verletzt melden, Links senden, Rückmeldungen der Leiter übernehmen.</p>
  <div class="row"><a class="btn small" href="families.php">Familien öffnen</a><a class="btn ghost small" href="families.php?export=1">Export Excel</a></div>
</div>
<div class="card stack">
  <div class="row between"><h3>Vorlagen &amp; Kategorien</h3><span class="pill"><?= $nTpl ?> Vorlagen</span></div>
  <div class="row"><a class="btn small" href="templates.php">Vorlagen öffnen</a></div>
</div>
<div class="card stack">
  <h3>Leiterplanung</h3>
  <div class="row"><a class="btn small" href="leaders.php">Team</a><a class="btn ghost small" href="plan.php?export=1">Export Excel</a><a class="btn ghost small" href="import.php?art=plan">Import Excel</a><a class="btn ghost small" href="plan.php?druck=alle">Gesamtplan drucken</a></div>
</div>
<?php endif ?>

<form method="post" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="phone">
  <h3>Meine Handynummer</h3>
  <label for="myphone" class="note">Damit WhatsApp-Nachrichten direkt an dich gesendet werden können</label>
  <input type="tel" id="myphone" name="phone" value="<?= e($me['phone']) ?>"><button class="btn ghost small">Speichern</button>
</form>

<form method="post" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="password">
  <h3>Mein Passwort ändern</h3>
  <label for="cur">Aktuelles Passwort</label><input type="password" id="cur" name="current" autocomplete="current-password" required>
  <label for="np">Neues Passwort (mind. 10 Zeichen)</label><input type="password" id="np" name="password" minlength="10" autocomplete="new-password" required>
  <button class="btn ghost small">Ändern</button>
</form>

<?php if ($isAdmin): $hasLogo = is_file($config['data_dir'] . '/logo.png'); ?>
<form method="post" enctype="multipart/form-data" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="logo">
  <div class="row between"><h3>Logo für den Home-Bildschirm</h3><img src="../icon.php?s=192&amp;v=<?= e(icon_version()) ?>" alt="Aktuelles Symbol" width="56" height="56" class="appicon"></div>
  <p class="note">Erscheint, wenn Eltern oder Leiter den Link auf dem iPhone oder Android-Handy zum Home-Bildschirm hinzufügen. Am besten ein quadratisches PNG, mindestens 512×512 Pixel.</p>
  <label for="logo" class="sr">Logo</label><input type="file" id="logo" name="logo" accept="image/png,image/jpeg" required>
  <button class="btn ghost small">Logo hochladen</button>
</form>
<?php if ($hasLogo): ?><form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="logo_reset"><button class="linkbtn">Eigenes Logo entfernen (Standard-Symbol verwenden)</button></form><?php endif ?>
<?php endif ?>

<div class="card stack">
  <h3>Info für den Support</h3>
  <p>Version <b><?= e(APP_VERSION) ?></b> · PHP <?= e(PHP_VERSION) ?></p>
  <p class="note">Die Versionsnummer steht auch unten auf jeder Seite. Bei Fragen oder Fehlern bitte immer angeben.</p>
</div>
<?php layout_foot();
