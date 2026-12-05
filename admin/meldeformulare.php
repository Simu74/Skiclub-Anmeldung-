<?php
// Meldeformulare der Rennveranstalter (Excel). Die App füllt sie bei einem Rennen mit den angemeldeten Kindern
// (Event › Anmeldungen › «Meldung an den Veranstalter»). Die Dateien liegen in data/meldeformulare/.

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('admin');
$pdo = db();

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    if ($a === 'upload') {
        $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 60));
        $up = $_FILES['file'] ?? null;
        if (!$up || $up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
            flash('Bitte eine Excel-Datei (.xlsx) wählen.');
        } elseif (!preg_match('/\.xlsx$/i', (string)$up['name']) || $up['size'] > 5 * 1024 * 1024) {
            flash('Nur Excel-Dateien im Format .xlsx (höchstens 5 MB). Alte .xls-Dateien bitte in Excel als .xlsx speichern.');
        } else {
            $info = race_form_analyze($up['tmp_name']);
            if (!$info['ok']) {
                flash($info['error']);
            } else {
                if (!is_dir(race_forms_dir())) mkdir(race_forms_dir(), 0775, true);
                $name = $name !== '' ? $name : preg_replace('/\.xlsx$/i', '', basename((string)$up['name']));
                $pdo->prepare('INSERT INTO race_forms (name, orig_name) VALUES (?, ?)')->execute([$name, basename((string)$up['name'])]);
                $fid = (int)$pdo->lastInsertId();
                move_uploaded_file($up['tmp_name'], race_form_file($fid));
                flash("Meldeformular «{$name}» gespeichert. Erkannte Spalten: " . implode(', ', array_map(fn($f) => RACE_FIELDS[$f], $info['cols'])) . '.');
            }
        }
    } elseif ($a === 'rename') {
        $pdo->prepare('UPDATE race_forms SET name = ? WHERE id = ?')->execute([trim(mb_substr((string)$_POST['name'], 0, 60)), (int)$_POST['id']]);
        flash('Gespeichert.');
    } elseif ($a === 'delete') {
        $fid = (int)$_POST['id'];
        $pdo->prepare('DELETE FROM race_forms WHERE id = ?')->execute([$fid]);
        $pdo->prepare('UPDATE events SET race_form_id = NULL WHERE race_form_id = ?')->execute([$fid]);
        if (is_file(race_form_file($fid))) unlink(race_form_file($fid));
        flash('Meldeformular gelöscht.');
    } elseif ($a === 'club') {
        set_setting('club_name', trim(mb_substr((string)$_POST['club_name'], 0, 80)));
        flash('Klubname gespeichert.');
    }
    redirect('meldeformulare.php');
}

if (isset($_GET['datei'])) {
    $fid = (int)$_GET['datei'];
    $st = $pdo->prepare('SELECT * FROM race_forms WHERE id = ?');
    $st->execute([$fid]);
    if (($f = $st->fetch()) && is_file(race_form_file($fid))) {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($f['orig_name'] ?: $f['name'] . '.xlsx'));
        readfile(race_form_file($fid));
        exit;
    }
    redirect('meldeformulare.php');
}

$forms = race_forms();
$noNr = (int)$pdo->query("SELECT COUNT(*) FROM kids WHERE active = 1 AND (swiss_ski_nr = '' OR gender = '')")->fetchColumn();
layout_head('Meldeformulare', admin_nav(), 'saison.php');
?>
<div><p class="eyebrow"><a href="saison.php">← Saisonplanung</a></p><h1>Meldeformulare</h1>
  <p class="note">Lade das leere Excel-Formular eines Veranstalters einmal hoch. Bei jedem Rennen füllt die App es unter «Anmeldungen › Meldung an den Veranstalter» mit den angemeldeten Kindern aus. Logos und Layout bleiben erhalten.</p></div>

<?php if ($noNr): ?><div class="card"><p class="warnline"><?= $noNr ?> <?= $noNr === 1 ? 'aktives Kind hat' : 'aktive Kinder haben' ?> noch keine Swiss-Ski-Nummer oder kein Geschlecht.</p>
  <p class="note">Unter <a href="families.php">Familien &amp; Kinder</a> bei jedem Kind unter «Bearbeiten» ergänzen.</p></div><?php endif ?>

<?php foreach ($forms as $f): $info = is_file(race_form_file((int)$f['id'])) ? race_form_analyze(race_form_file((int)$f['id'])) : ['ok' => false, 'error' => 'Datei fehlt.']; ?>
<section class="card stack">
  <form method="post" class="row nowrap"><?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
    <input type="text" name="name" value="<?= e($f['name']) ?>" aria-label="Name" class="grow"><button class="btn ghost small">OK</button></form>
  <?php if ($info['ok']): ?>
    <p class="note">Kopfzeile in Zeile <?= (int)$info['head'] ?>, Platz für <?= count($info['rows']) ?> Kinder<?= $info['email'] !== '' ? ', senden an ' . e($info['email']) : '' ?>.</p>
    <div class="chips"><?php foreach ($info['cols'] as $col => $field): ?><span class="chip yes"><?= e($col) ?>: <?= e(RACE_FIELDS[$field]) ?></span><?php endforeach ?></div>
  <?php else: ?><p class="warnline"><?= e($info['error']) ?></p><?php endif ?>
  <div class="row between"><a class="note" href="?datei=<?= (int)$f['id'] ?>">Original herunterladen (<?= e($f['orig_name']) ?>)</a>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="linkbtn">löschen</button></form></div>
</section>
<?php endforeach ?>

<form method="post" enctype="multipart/form-data" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="upload">
  <h2>Neues Meldeformular</h2>
  <label for="mn">Name</label><input type="text" id="mn" name="name" maxlength="60" placeholder="z.B. LWA Cup">
  <label for="mf">Excel-Datei (.xlsx)</label><input type="file" id="mf" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
  <p class="note">Erkannt werden Spalten wie «Swiss Ski Pers. Nummer», «Name», «Vorname», «Jhg», «Geschlecht m/w», «Klub», «Kategorie». Musterzeilen («Muster», «Beispiel») bleiben stehen.</p>
  <button class="btn">Hochladen</button>
</form>

<form method="post" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="club">
  <h2>Klubname für Meldungen</h2>
  <input type="text" name="club_name" value="<?= e(club_name()) ?>" aria-label="Klubname" maxlength="80">
  <button class="btn ghost">Speichern</button>
</form>
<?php layout_foot();
