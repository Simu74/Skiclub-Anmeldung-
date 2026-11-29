<?php
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('hauptleiter');
$pdo = db();

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    $fid = (int)($_POST['family_id'] ?? 0);
    switch ($a) {
        case 'add_family':
            $name = trim((string)$_POST['name']);
            if ($name !== '') {
                $pdo->prepare('INSERT INTO families (name, phone, token) VALUES (?, ?, ?)')
                    ->execute([$name, trim((string)$_POST['phone']), bin2hex(random_bytes(16))]);
                $fid = (int)$pdo->lastInsertId();
                // Kinder zeilenweise: "Lena 2018"
                foreach (preg_split('/\R/', (string)($_POST['kids'] ?? '')) as $line) {
                    if (preg_match('/^\s*(.+?)[\s,]+(\d{4})\s*$/u', $line, $m)) {
                        $pdo->prepare('INSERT INTO kids (family_id, first_name, birth_year) VALUES (?, ?, ?)')->execute([$fid, trim($m[1]), (int)$m[2]]);
                    }
                }
                flash("Familie $name erfasst. Jetzt den Link per WhatsApp senden.");
            }
            redirect('families.php#f' . $fid);
        case 'edit_family':
            $pdo->prepare('UPDATE families SET name = ?, phone = ? WHERE id = ?')->execute([trim((string)$_POST['name']), trim((string)$_POST['phone']), $fid]);
            flash('Gespeichert.');
            break;
        case 'add_kid':
            $name = trim((string)$_POST['first_name']);
            if ($name !== '' && (int)$_POST['birth_year'] > 2000) {
                $pdo->prepare('INSERT INTO kids (family_id, first_name, birth_year, skill) VALUES (?, ?, ?, ?)')
                    ->execute([$fid, $name, (int)$_POST['birth_year'], skill_clamp((int)$_POST['skill'])]);
                flash("$name hinzugefügt.");
            }
            break;
        case 'edit_kid':
            $pdo->prepare('UPDATE kids SET first_name = ?, birth_year = ?, skill = ?, active = ? WHERE id = ?')->execute([
                trim((string)$_POST['first_name']), (int)$_POST['birth_year'], skill_clamp((int)$_POST['skill']), empty($_POST['active']) ? 0 : 1, (int)$_POST['kid_id'],
            ]);
            flash('Gespeichert.');
            break;
        case 'skill':
            $pdo->prepare('UPDATE kids SET skill = ? WHERE id = ?')->execute([skill_clamp((int)$_POST['skill']), (int)$_POST['kid_id']]);
            flash('Stufe gespeichert.');
            break;
        case 'apply_skill':
            $st = $pdo->prepare("SELECT * FROM kid_feedback WHERE id = ? AND kind = 'skill'");
            $st->execute([(int)$_POST['feedback_id']]);
            if ($fb = $st->fetch()) {
                $pdo->prepare('UPDATE kids SET skill = ? WHERE id = ?')->execute([$fb['skill'], $fb['kid_id']]);
                $pdo->prepare('UPDATE kid_feedback SET done = 1 WHERE id = ?')->execute([$fb['id']]);
                flash('Stufe übernommen.');
            }
            redirect('families.php');
        case 'feedback_done':
            $pdo->prepare('UPDATE kid_feedback SET done = 1 WHERE id = ?')->execute([(int)$_POST['feedback_id']]);
            flash('Als erledigt markiert.');
            redirect('families.php');
        case 'new_link':
            $pdo->prepare('UPDATE families SET token = ? WHERE id = ?')->execute([bin2hex(random_bytes(16)), $fid]);
            flash('Neuer Link erstellt. Der alte funktioniert nicht mehr.');
            break;
        case 'delete_family':
            if (!empty($_POST['confirm'])) {
                $pdo->prepare('DELETE FROM families WHERE id = ?')->execute([$fid]);
                flash('Familie und ihre Daten gelöscht.');
                redirect('families.php');
            }
            flash('Zum Löschen bitte das Häkchen setzen.');
            break;
    }
    redirect('families.php#f' . $fid);
}

if (isset($_GET['export'])) {
    require dirname(__DIR__) . '/inc/xlsx.php';
    $rows = [['Familie', 'Telefon Eltern', 'Vorname', 'Jahrgang', 'Stufe', 'Notfallnummer', 'Hinweise', 'Aktiv']];
    foreach ($pdo->query('SELECT f.name, f.phone, k.first_name, k.birth_year, k.skill, k.emergency_phone, k.health, k.active
        FROM families f LEFT JOIN kids k ON k.family_id = f.id ORDER BY f.name, k.birth_year') as $r) {
        $rows[] = [$r['name'], $r['phone'], (string)$r['first_name'], $r['birth_year'] !== null ? (int)$r['birth_year'] : '',
            $r['skill'] !== null ? skill_name((int)$r['skill']) : '', (string)$r['emergency_phone'], (string)$r['health'], $r['first_name'] === null ? '' : ($r['active'] ? 'ja' : 'nein')];
    }
    xlsx_download('familien-' . date('Y-m-d') . '.xlsx', 'Familien', $rows, [18, 16, 14, 10, 11, 16, 30, 7]);
}

$families = $pdo->query('SELECT * FROM families ORDER BY name')->fetchAll();
$kidsBy = [];
foreach ($pdo->query('SELECT * FROM kids ORDER BY birth_year') as $k) {
    $kidsBy[$k['family_id']][] = $k;
}
$nKids = (int)$pdo->query('SELECT COUNT(*) FROM kids WHERE active = 1')->fetchColumn();
$openFeedback = $pdo->query('SELECT fb.*, k.first_name, k.skill AS current_skill, f.name AS family_name, f.id AS family_id, l.name AS leader_name, e.title, e.date
    FROM kid_feedback fb JOIN kids k ON k.id = fb.kid_id JOIN families f ON f.id = k.family_id
    LEFT JOIN leaders l ON l.id = fb.leader_id LEFT JOIN events e ON e.id = fb.event_id
    WHERE fb.done = 0 ORDER BY fb.id DESC')->fetchAll();
$recentByKid = [];
foreach ($pdo->query("SELECT fb.kid_id, fb.kind, fb.skill, fb.text, fb.created_at FROM kid_feedback fb ORDER BY fb.id DESC") as $fb) {
    if (count($recentByKid[$fb['kid_id']] ?? []) < 3) $recentByKid[$fb['kid_id']][] = $fb;
}

layout_head('Familien', admin_nav(), 'saison.php');
?>
<div><p class="eyebrow"><a href="saison.php">← Saisonplanung</a></p><h1>Familien &amp; Kinder</h1>
  <p class="note"><?= count($families) ?> Familien, <?= $nKids ?> aktive Kinder. Jede Familie bekommt einen persönlichen Link, kein Passwort.</p></div>

<?php if ($openFeedback): ?>
<div class="card">
  <h3>Offene Rückmeldungen der Leiter (<?= count($openFeedback) ?>)</h3>
  <?php foreach ($openFeedback as $fb): ?>
    <div class="gkid"><span class="nm"><b><?= e($fb['first_name'] . ' ' . $fb['family_name']) ?></b>
      <span class="pill <?= $fb['kind'] === 'injury' ? 'cancelled' : '' ?>"><?= FEEDBACK_KINDS[$fb['kind']] ?><?= $fb['skill'] ? ': ' . e(skill_name($fb['skill'])) . ' (bisher ' . e(skill_name($fb['current_skill'])) . ')' : '' ?></span><br>
      <?= e($fb['text']) ?> <span class="note">– <?= e($fb['leader_name'] ?? '?') ?><?= $fb['title'] ? ', ' . e($fb['title']) . ' ' . fmt_date($fb['date']) : '' ?></span></span>
      <span class="stack">
      <?php if ($fb['kind'] === 'skill' && (int)$fb['skill'] !== (int)$fb['current_skill']): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="apply_skill"><input type="hidden" name="feedback_id" value="<?= (int)$fb['id'] ?>"><button class="btn small">Stufe übernehmen</button></form>
      <?php endif ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="feedback_done"><input type="hidden" name="feedback_id" value="<?= (int)$fb['id'] ?>"><button class="linkbtn">erledigt</button></form>
      </span>
    </div>
  <?php endforeach ?>
</div>
<?php endif ?>

<details class="card" <?= $families ? '' : 'open' ?>><summary class="btn small">+ Familie erfassen</summary>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="add_family">
    <label for="fname">Familienname</label><input type="text" id="fname" name="name" required placeholder="z.B. Imhof">
    <label for="fphone">Handy Eltern (für WhatsApp)</label><input type="tel" id="fphone" name="phone" placeholder="079 123 45 67">
    <label for="fkids">Kinder, eines pro Zeile: Vorname Jahrgang</label>
    <textarea id="fkids" name="kids" rows="3" placeholder="Lena 2018&#10;Noah 2015"></textarea>
    <button class="btn">Speichern</button>
  </form>
</details>

<p class="note">Stufen: <?= implode(' · ', array_map(fn($l) => '<span class="piste p-' . piste($l['level']) . '"></span> ' . e($l['name']), skill_levels())) ?>. Nach Stufe werden die Gruppen eingeteilt.<?php if (has_role(current_leader(), 'admin')): ?> <a href="skills.php">Stufen bearbeiten</a><?php endif ?></p>

<input type="search" id="famfilter" placeholder="Familie oder Kind suchen …" aria-label="Familie oder Kind suchen" data-filter=".fam">

<div class="famlist">
<?php foreach ($families as $f): $link = family_link($f); $kids = $kidsBy[$f['id']] ?? [];
    $hasFeedback = array_filter($kids, fn($k) => !empty($recentByKid[$k['id']])); ?>
<details class="fam" id="f<?= (int)$f['id'] ?>" data-search="<?= e(mb_strtolower($f['name'] . ' ' . implode(' ', array_column($kids, 'first_name')))) ?>">
  <summary>
    <span class="famname"><b><?= e($f['name']) ?></b>
      <span class="note"><?= e(implode(', ', array_map(fn($k) => $k['first_name'] . ($k['active'] ? '' : ' (inaktiv)'), $kids)) ?: 'keine Kinder') ?></span></span>
    <span class="dots"><?php foreach ($kids as $k): if (!$k['active']) continue; ?><span class="piste p-<?= piste((int)$k['skill']) ?>" title="<?= e($k['first_name'] . ': ' . skill_name($k['skill'])) ?>"></span><?php endforeach ?></span>
  </summary>
  <div class="fambody stack">
  <?php if ($f['phone'] !== ''): ?><p class="note">Handy Eltern: <?= e($f['phone']) ?></p><?php endif ?>
  <?php foreach ($kids as $k): ?>
    <form method="post" class="gkid<?= $k['active'] ? '' : ' inactive' ?>"><?= csrf_field() ?><input type="hidden" name="action" value="skill">
      <input type="hidden" name="kid_id" value="<?= (int)$k['id'] ?>"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
      <span class="piste p-<?= piste((int)$k['skill']) ?>"></span>
      <span class="nm"><b><?= e($k['first_name']) ?></b> <span class="note"><?= (int)$k['birth_year'] ?> · <?= race_category((int)$k['birth_year']) ?><?= $k['active'] ? '' : ' · inaktiv' ?></span>
        <?php if ($k['health'] !== ''): ?><br><span class="health">⚕︎ <?= e($k['health']) ?></span><?php endif ?>
        <?php foreach ($recentByKid[$k['id']] ?? [] as $fb): ?><br><span class="note"><?= date('d.m.', strtotime($fb['created_at'])) ?> <?= FEEDBACK_KINDS[$fb['kind']] ?>: <?= $fb['skill'] ? e(skill_name($fb['skill'])) . ' ' : '' ?><?= e($fb['text']) ?></span><?php endforeach ?></span>
      <select name="skill" data-autosubmit aria-label="Stufe <?= e($k['first_name']) ?>">
        <?php foreach (skills() as $sv => $sl): ?><option value="<?= $sv ?>" <?= (int)$k['skill'] === $sv ? 'selected' : '' ?>><?= e($sl) ?></option><?php endforeach ?></select>
      <noscript><button class="btn ghost small">OK</button></noscript>
    </form>
  <?php endforeach ?>

  <div class="row">
    <?php if ($f['phone'] !== ''): ?>
      <a class="btn small" target="_blank" rel="noopener" href="<?= e(wa_link("Hallo Familie {$f['name']}! Hier ist euer persönlicher Link für die Anmeldung zu Training und Rennen im {$config['site_name']}:\n$link\n\nTipp: Link speichern oder zum Startbildschirm hinzufügen. Bitte nicht weitergeben.", $f['phone'])) ?>">Link per WhatsApp senden</a>
    <?php endif ?>
    <input type="text" id="link-<?= (int)$f['id'] ?>" value="<?= e($link) ?>" readonly class="linkfield" aria-label="Persönlicher Link">
    <button type="button" class="btn ghost small" data-copy="link-<?= (int)$f['id'] ?>">Link kopieren</button>
  </div>

  <details><summary class="note">Bearbeiten, Kind hinzufügen, löschen</summary>
    <div class="stack">
      <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="edit_family"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <label for="fn-<?= (int)$f['id'] ?>">Familienname</label><input type="text" id="fn-<?= (int)$f['id'] ?>" name="name" value="<?= e($f['name']) ?>">
        <label for="fp-<?= (int)$f['id'] ?>">Handy</label><input type="tel" id="fp-<?= (int)$f['id'] ?>" name="phone" value="<?= e($f['phone']) ?>">
        <button class="btn ghost small">Speichern</button></form>

      <?php foreach ($kidsBy[$f['id']] ?? [] as $k): $kid = (int)$k['id']; ?>
      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="edit_kid"><input type="hidden" name="kid_id" value="<?= $kid ?>"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <input type="text" name="first_name" value="<?= e($k['first_name']) ?>" aria-label="Vorname" class="grow">
        <input type="number" name="birth_year" value="<?= (int)$k['birth_year'] ?>" aria-label="Jahrgang" class="year">
        <input type="hidden" name="skill" value="<?= (int)$k['skill'] ?>">
        <label class="row tight"><input type="checkbox" name="active" value="1" <?= $k['active'] ? 'checked' : '' ?>> aktiv</label>
        <button class="btn ghost small">Speichern</button></form>
      <?php endforeach ?>

      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="add_kid"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <input type="text" name="first_name" placeholder="Vorname" aria-label="Vorname neues Kind" class="grow" required>
        <input type="number" name="birth_year" placeholder="Jahrgang" aria-label="Jahrgang" class="year" required>
        <select name="skill" aria-label="Stufe"><?php foreach (skills() as $sv => $sl): ?><option value="<?= $sv ?>"><?= e($sl) ?></option><?php endforeach ?></select>
        <button class="btn ghost small">+ Kind</button></form>

      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="new_link"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <button class="linkbtn">Neuen Link erstellen (falls der alte weitergegeben wurde)</button></form>

      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="delete_family"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <label class="row tight"><input type="checkbox" name="confirm" value="1"> Familie mit allen Daten löschen</label>
        <button class="btn red small">Löschen</button></form>
    </div>
  </details>
  </div>
</details>
<?php endforeach ?>
</div>

<details class="card"><summary><b>Excel Import / Export</b></summary>
  <div class="stack">
    <p class="note">Alle Familien und Kinder als Excel herunterladen, in Excel ergänzen und wieder hochladen. Vor dem Übernehmen siehst du eine Vorschau.</p>
    <div class="row">
      <a class="btn ghost small" href="families.php?export=1">Export Excel</a>
      <a class="btn ghost small" href="import.php?art=familien">Import Excel</a>
    </div>
  </div>
</details>
<?php layout_foot();
