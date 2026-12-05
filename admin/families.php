<?php
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

$me = require_leader('hauptleiter');
$isAdmin = has_role($me, 'admin');
$pdo = db();

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    $fid = (int)($_POST['family_id'] ?? 0);
    // Hauptleiter stufen nur ein und melden verletzt. Familien erfassen und bearbeiten macht der Admin.
    if (!$isAdmin && !in_array($a, ['skill', 'injury', 'apply_skill', 'feedback_done'], true)) {
        http_response_code(403);
        exit('Familien erfasst und bearbeitet der Admin.');
    }
    switch ($a) {
        case 'add_family':
            $name = trim((string)$_POST['name']);
            if ($name !== '') {
                $fid = add_family($name, trim((string)$_POST['phone']));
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
            $pdo->prepare('UPDATE families SET name = ? WHERE id = ?')->execute([trim((string)$_POST['name']), $fid]);
            flash('Gespeichert.');
            break;
        case 'extra':
            // Angaben (frei definierbare Felder) der Familie und ihrer Kinder
            $st = $pdo->prepare('SELECT extra FROM families WHERE id = ?');
            $st->execute([$fid]);
            $pdo->prepare('UPDATE families SET extra = ? WHERE id = ?')->execute([
                json_encode(read_fields(form_fields('family'), (array)($_POST['extra'] ?? []), extra_values($st->fetchColumn() ?: '{}')), JSON_UNESCAPED_UNICODE), $fid]);
            $st = $pdo->prepare('SELECT id, extra FROM kids WHERE family_id = ?');
            $st->execute([$fid]);
            foreach ($st->fetchAll() as $k) {
                $pdo->prepare('UPDATE kids SET extra = ? WHERE id = ?')->execute([
                    json_encode(read_fields(form_fields('kid'), (array)($_POST['kidextra'][$k['id']] ?? []), extra_values($k['extra'])), JSON_UNESCAPED_UNICODE), $k['id']]);
            }
            flash('Angaben gespeichert.');
            break;
        case 'add_parent':
            if (count(family_parents($fid)) >= MAX_PARENTS) {
                flash('Höchstens ' . MAX_PARENTS . ' Elternteile pro Familie.');
            } elseif (trim((string)$_POST['name']) === '') {
                flash('Bitte einen Namen eingeben.');
            } else {
                add_parent($fid, (string)$_POST['name'], (string)$_POST['phone'], (string)($_POST['email'] ?? ''));
                flash('Elternteil hinzugefügt. Jetzt den eigenen Link per WhatsApp senden.');
            }
            break;
        case 'edit_parent':
            $pdo->prepare('UPDATE parents SET name = ?, phone = ?, email = ? WHERE id = ? AND family_id = ?')->execute([
                trim(mb_substr((string)$_POST['name'], 0, 60)), trim(mb_substr((string)$_POST['phone'], 0, 40)),
                clean_email((string)($_POST['email'] ?? '')), (int)$_POST['parent_id'], $fid]);
            flash('Gespeichert.');
            break;
        case 'delete_parent':
            if (count(family_parents($fid)) < 2) {
                flash('Der letzte Elternteil kann nicht entfernt werden. Sonst die ganze Familie löschen.');
            } else {
                $pdo->prepare('DELETE FROM parents WHERE id = ? AND family_id = ?')->execute([(int)$_POST['parent_id'], $fid]);
                flash('Elternteil entfernt. Sein Link funktioniert nicht mehr.');
            }
            break;
        case 'merge_family':
            // Zwei Familien verknüpfen, z.B. wenn getrennte Eltern je eine eigene Familie hatten.
            // Elternteile, Kinder (gleicher Vorname = dasselbe Kind) und Anmeldungen wandern zu $target.
            $target = (int)($_POST['target_id'] ?? 0);
            if ($target === $fid || !$target || empty($_POST['confirm'])) {
                flash('Bitte die andere Familie wählen und das Häkchen setzen.');
                break;
            }
            if (count(family_parents($fid)) + count(family_parents($target)) > MAX_PARENTS) {
                flash('Zusammen wären es mehr als ' . MAX_PARENTS . ' Elternteile.');
                break;
            }
            $pdo->beginTransaction();
            $st = $pdo->prepare('SELECT * FROM kids WHERE family_id = ?');
            $st->execute([$target]);
            $targetKids = [];
            foreach ($st->fetchAll() as $k) $targetKids[mb_strtolower(trim($k['first_name']))] = $k;
            $st->execute([$fid]);
            foreach ($st->fetchAll() as $k) {
                $same = $targetKids[mb_strtolower(trim($k['first_name']))] ?? null;
                if (!$same) {
                    $pdo->prepare('UPDATE kids SET family_id = ? WHERE id = ?')->execute([$target, $k['id']]);
                    continue;
                }
                // Doppelt erfasstes Kind: fehlende Angaben, Anmeldungen und Rückmeldungen übernehmen, dann entfernen
                $pdo->prepare("UPDATE kids SET emergency_phone = CASE WHEN emergency_phone = '' THEN ? ELSE emergency_phone END,
                    health = CASE WHEN health = '' THEN ? ELSE health END WHERE id = ?")->execute([$k['emergency_phone'], $k['health'], $same['id']]);
                foreach (['registrations', 'assignments'] as $t) {
                    $pdo->prepare("UPDATE OR IGNORE $t SET kid_id = ? WHERE kid_id = ?")->execute([$same['id'], $k['id']]);
                }
                $pdo->prepare('UPDATE kid_feedback SET kid_id = ? WHERE kid_id = ?')->execute([$same['id'], $k['id']]);
                $pdo->prepare('DELETE FROM kids WHERE id = ?')->execute([$k['id']]);
            }
            // Elternteile ohne Namen behalten den bisherigen Familiennamen als Namen, damit man sie unterscheiden kann
            $pdo->prepare("UPDATE parents SET name = (SELECT name FROM families WHERE id = ?) WHERE family_id = ? AND name = ''")->execute([$fid, $fid]);
                        $pdo->prepare('UPDATE parents SET family_id = ? WHERE family_id = ?')->execute([$target, $fid]);
            $pdo->prepare('UPDATE OR IGNORE drivers SET family_id = ? WHERE family_id = ?')->execute([$target, $fid]);
            $pdo->prepare('UPDATE OR IGNORE parent_duty SET family_id = ? WHERE family_id = ?')->execute([$target, $fid]);
            $pdo->prepare('DELETE FROM families WHERE id = ?')->execute([$fid]);
            $pdo->commit();
            flash('Familien verknüpft. Alle Elternteile sehen jetzt dieselben Kinder.');
            redirect('families.php#f' . $target);
        case 'add_kid':
            $name = trim((string)$_POST['first_name']);
            if ($name !== '' && (int)$_POST['birth_year'] > 2000) {
                $pdo->prepare('INSERT INTO kids (family_id, first_name, birth_year, skill, gender, swiss_ski_nr) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$fid, $name, (int)$_POST['birth_year'], skill_clamp((int)$_POST['skill']), gender_norm((string)($_POST['gender'] ?? '')),
                        preg_replace('/\s+/', '', mb_substr((string)($_POST['swiss_ski_nr'] ?? ''), 0, 20))]);
                flash("$name hinzugefügt.");
            }
            break;
        case 'edit_kid':
            $pdo->prepare('UPDATE kids SET first_name = ?, birth_year = ?, skill = ?, active = ?, last_name = ?, swiss_ski_nr = ?, gender = ? WHERE id = ?')->execute([
                trim((string)$_POST['first_name']), (int)$_POST['birth_year'], skill_clamp((int)$_POST['skill']), empty($_POST['active']) ? 0 : 1,
                trim(mb_substr((string)($_POST['last_name'] ?? ''), 0, 60)), preg_replace('/\s+/', '', mb_substr((string)($_POST['swiss_ski_nr'] ?? ''), 0, 20)),
                gender_norm((string)($_POST['gender'] ?? '')), (int)$_POST['kid_id'],
            ]);
            flash('Gespeichert.');
            break;
        case 'injury':
            set_injured((int)$_POST['kid_id'], ($_POST['injured'] ?? '') === '1', (string)($_POST['until'] ?? ''), (string)($_POST['injured_note'] ?? ''));
            flash(($_POST['injured'] ?? '') === '1' ? 'Als verletzt gemeldet: gilt bei allen Events als abgemeldet.' : 'Wieder gesund gemeldet.');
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
            $pdo->prepare('UPDATE parents SET token = ? WHERE id = ? AND family_id = ?')->execute([bin2hex(random_bytes(16)), (int)$_POST['parent_id'], $fid]);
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
    $kf = form_fields('kid');
    $ff = form_fields('family');
    $rows = [array_merge(['Familie', 'Telefon Eltern', 'Vorname', 'Jahrgang', 'Stufe', 'Notfallnummer', 'Hinweise', 'Aktiv',
        'Elternteil 1', 'E-Mail', 'Elternteil 2', 'Telefon Elternteil 2', 'E-Mail Elternteil 2', 'Swiss-Ski-Nummer', 'Geschlecht'], array_column($kf, 'label'), array_column($ff, 'label'))];
    $pb = parents_by_family();
    foreach ($pdo->query('SELECT f.id AS fid, f.name, f.extra AS fextra, k.extra AS kextra, k.first_name, k.birth_year, k.skill, k.emergency_phone, k.health, k.active, k.swiss_ski_nr, k.gender
        FROM families f LEFT JOIN kids k ON k.family_id = f.id ORDER BY f.name, k.birth_year') as $r) {
        [$p1, $p2] = array_pad($pb[$r['fid']] ?? [], 2, ['name' => '', 'phone' => '', 'email' => '']);
        $rows[] = [$r['name'], $p1['phone'], (string)$r['first_name'], $r['birth_year'] !== null ? (int)$r['birth_year'] : '',
            $r['skill'] !== null ? skill_name((int)$r['skill']) : '', (string)$r['emergency_phone'], (string)$r['health'], $r['first_name'] === null ? '' : ($r['active'] ? 'ja' : 'nein'),
            $p1['name'], $p1['email'], $p2['name'], $p2['phone'], $p2['email'], (string)$r['swiss_ski_nr'], (string)$r['gender']];
        $kv = extra_values($r['kextra']);
        $fv = extra_values($r['fextra']);
        foreach ($kf as $f) $rows[array_key_last($rows)][] = (string)($kv[$f['id']] ?? '');
        foreach ($ff as $f) $rows[array_key_last($rows)][] = (string)($fv[$f['id']] ?? '');
    }
    xlsx_download('familien-' . date('Y-m-d') . '.xlsx', 'Familien', $rows, array_merge([18, 16, 14, 10, 11, 16, 30, 7, 14, 24, 14, 16, 24, 16, 10], array_fill(0, count($kf) + count($ff), 20)));
}

$families = $pdo->query('SELECT * FROM families ORDER BY name')->fetchAll();
$kidsBy = [];
foreach ($pdo->query('SELECT * FROM kids ORDER BY birth_year') as $k) {
    $kidsBy[$k['family_id']][] = $k;
}
$parentsBy = parents_by_family();
$kidF = form_fields('kid');
$famF = form_fields('family');
$nKids = (int)$pdo->query('SELECT COUNT(*) FROM kids WHERE active = 1')->fetchColumn();
$openFeedback = $pdo->query('SELECT fb.*, k.first_name, k.skill AS current_skill, f.name AS family_name, f.id AS family_id, l.name AS leader_name, e.title, e.date
    FROM kid_feedback fb JOIN kids k ON k.id = fb.kid_id JOIN families f ON f.id = k.family_id
    LEFT JOIN leaders l ON l.id = fb.leader_id LEFT JOIN events e ON e.id = fb.event_id
    WHERE fb.done = 0 ORDER BY fb.id DESC')->fetchAll();
$recentByKid = [];
foreach ($pdo->query("SELECT fb.kid_id, fb.kind, fb.skill, fb.text, fb.created_at FROM kid_feedback fb ORDER BY fb.id DESC") as $fb) {
    if (count($recentByKid[$fb['kid_id']] ?? []) < 3) $recentByKid[$fb['kid_id']][] = $fb;
}

layout_head($isAdmin ? 'Familien' : 'Kinder einstufen', admin_nav(), settings_home()[0]);
?>
<div><p class="eyebrow"><a href="<?= settings_home()[0] ?>">← <?= settings_home()[1] ?></a></p><h1><?= $isAdmin ? 'Familien &amp; Kinder' : 'Kinder einstufen' ?></h1>
  <p class="note"><?= count($families) ?> Familien, <?= $nKids ?> aktive Kinder. <?= $isAdmin ? 'Jeder Elternteil bekommt einen persönlichen Link, kein Passwort. Mehrere Elternteile einer Familie sehen dieselben Kinder.' : 'Hier stufst du die Kinder ein und meldest Verletzungen. Familien erfassen und bearbeiten macht der Admin.' ?></p></div>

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

<?php if ($isAdmin): ?>
<details class="card" <?= $families ? '' : 'open' ?>><summary class="btn small">+ Familie erfassen</summary>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="add_family">
    <label for="fname">Familienname</label><input type="text" id="fname" name="name" required placeholder="z.B. Imhof">
    <label for="fphone">Handy Elternteil (für WhatsApp)</label><input type="tel" id="fphone" name="phone" placeholder="079 123 45 67">
    <label for="fkids">Kinder, eines pro Zeile: Vorname Jahrgang</label>
    <textarea id="fkids" name="kids" rows="3" placeholder="Lena 2018&#10;Noah 2015"></textarea>
    <button class="btn">Speichern</button>
  </form>
</details>
<?php endif ?>

<p class="note">Stufen: <?= implode(' · ', array_map(fn($l) => '<span class="piste p-' . piste($l['level']) . '"></span> ' . e($l['name']), skill_levels())) ?>. Nach Stufe werden die Gruppen eingeteilt.<?php if (has_role(current_leader(), 'admin')): ?> <a href="skills.php">Stufen bearbeiten</a><?php endif ?></p>

<input type="search" id="famfilter" placeholder="Familie oder Kind suchen …" aria-label="Familie oder Kind suchen" data-filter=".fam">

<div class="famlist">
<?php foreach ($families as $f): $kids = $kidsBy[$f['id']] ?? []; $fps = $parentsBy[$f['id']] ?? [];
    $hasFeedback = array_filter($kids, fn($k) => !empty($recentByKid[$k['id']])); ?>
<details class="fam" id="f<?= (int)$f['id'] ?>" data-search="<?= e(mb_strtolower($f['name'] . ' ' . implode(' ', array_column($kids, 'first_name')) . ' ' . implode(' ', array_column($fps, 'name')))) ?>">
  <summary>
    <span class="famname"><b><?= e($f['name']) ?></b>
      <span class="note"><?= e(implode(', ', array_map(fn($k) => $k['first_name'] . ($k['active'] ? '' : ' (inaktiv)'), $kids)) ?: 'keine Kinder') ?><?= count($fps) > 1 ? ' · ' . count($fps) . ' Elternteile' : '' ?></span></span>
    <span class="dots"><?php foreach ($kids as $k): if (!$k['active']) continue; ?><span class="piste p-<?= piste((int)$k['skill']) ?>" title="<?= e($k['first_name'] . ': ' . skill_name($k['skill'])) ?>"></span><?php endforeach ?></span>
  </summary>
  <div class="fambody stack">
  <?php foreach ($kids as $k): ?>
    <form method="post" class="gkid<?= $k['active'] ? '' : ' inactive' ?>"><?= csrf_field() ?><input type="hidden" name="action" value="skill">
      <input type="hidden" name="kid_id" value="<?= (int)$k['id'] ?>"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
      <span class="piste p-<?= piste((int)$k['skill']) ?>"></span>
      <span class="nm"><b><?= e($k['first_name']) ?></b> <span class="note"><?= (int)$k['birth_year'] ?> · <?= e(race_category((int)$k['birth_year'])) ?><?= $k['gender'] !== '' ? ' · ' . ($k['gender'] === 'm' ? 'm' : 'w') : '' ?><?= $k['swiss_ski_nr'] !== '' ? ' · Swiss-Ski ' . e($k['swiss_ski_nr']) : '' ?><?= $k['active'] ? '' : ' · inaktiv' ?></span>
        <?php if ($k['health'] !== ''): ?><br><span class="health">⚕︎ <?= e($k['health']) ?></span><?php endif ?>
        <?php foreach ($recentByKid[$k['id']] ?? [] as $fb): ?><br><span class="note"><?= date('d.m.', strtotime($fb['created_at'])) ?> <?= FEEDBACK_KINDS[$fb['kind']] ?>: <?= $fb['skill'] ? e(skill_name($fb['skill'])) . ' ' : '' ?><?= e($fb['text']) ?></span><?php endforeach ?></span>
      <select name="skill" data-autosubmit aria-label="Stufe <?= e($k['first_name']) ?>">
        <?php foreach (skills() as $sv => $sl): ?><option value="<?= $sv ?>" <?= (int)$k['skill'] === $sv ? 'selected' : '' ?>><?= e($sl) ?></option><?php endforeach ?></select>
      <noscript><button class="btn ghost small">OK</button></noscript>
    </form>
    <?php if ($k['active']): ?>
    <form method="post" class="row tight injury"><?= csrf_field() ?><input type="hidden" name="action" value="injury">
      <input type="hidden" name="kid_id" value="<?= (int)$k['id'] ?>"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
      <?php if ($k['injured']): ?>
        <span class="pill injured"><?= e($k['first_name']) ?>: <?= e(injured_label($k)) ?></span><?php if ($k['injured_note'] !== ''): ?> <span class="note"><?= e($k['injured_note']) ?></span><?php endif ?>
        <button class="linkbtn" name="injured" value="0">wieder gesund</button>
      <?php else: ?>
        <details><summary class="note">verletzt melden</summary>
          <div class="row tight"><input type="date" name="until" min="<?= date('Y-m-d') ?>" aria-label="Verletzt bis (freiwillig)" title="Voraussichtlich bis (freiwillig)">
            <input type="text" name="injured_note" maxlength="200" placeholder="was ist passiert? (freiwillig)" aria-label="Notiz" class="grow">
            <button class="btn ghost small" name="injured" value="1">Verletzt</button></div></details>
      <?php endif ?>
    </form>
    <?php endif ?>
    <?php if ($isAdmin): $kid = (int)$k['id']; $miss = $k['active'] && ($k['swiss_ski_nr'] === '' || $k['gender'] === ''); ?>
    <details class="kidbox">
      <summary><span>✏️ Daten von <?= e($k['first_name']) ?> bearbeiten</span><?php if ($miss): ?><span class="pill draft">Swiss-Ski <?= $k['swiss_ski_nr'] === '' ? 'Nr.' : '' ?><?= $k['swiss_ski_nr'] === '' && $k['gender'] === '' ? ' / ' : '' ?><?= $k['gender'] === '' ? 'Geschlecht' : '' ?> fehlt</span><?php endif ?></summary>
      <form method="post" class="formgrid"><?= csrf_field() ?><input type="hidden" name="action" value="edit_kid"><input type="hidden" name="kid_id" value="<?= $kid ?>"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="skill" value="<?= (int)$k['skill'] ?>">
        <label>Vorname<input type="text" name="first_name" value="<?= e($k['first_name']) ?>" required></label>
        <label>Jahrgang<input type="number" name="birth_year" value="<?= (int)$k['birth_year'] ?>" min="1990" max="<?= date('Y') ?>" required></label>
        <label class="full">Nachname <span class="note">nur falls nicht «<?= e($f['name']) ?>»</span><input type="text" name="last_name" value="<?= e($k['last_name']) ?>"></label>
        <label>Swiss-Ski-Nummer<input type="text" name="swiss_ski_nr" value="<?= e($k['swiss_ski_nr']) ?>" inputmode="numeric" maxlength="20" placeholder="z.B. 512345"></label>
        <label>Geschlecht<select name="gender"><option value="">–</option><option value="m" <?= $k['gender'] === 'm' ? 'selected' : '' ?>>männlich (m)</option><option value="w" <?= $k['gender'] === 'w' ? 'selected' : '' ?>>weiblich (w)</option></select></label>
        <label class="switch full"><span>Aktiv <span class="note">(inaktive Kinder erscheinen nicht mehr bei Anmeldungen)</span></span><input type="checkbox" name="active" value="1" <?= $k['active'] ? 'checked' : '' ?>></label>
        <button class="btn full">Speichern</button>
      </form>
    </details>
    <?php endif ?>
  <?php endforeach ?>
  <?php if ($isAdmin): ?>
  <details class="kidbox">
    <summary><span>➕ Kind hinzufügen</span></summary>
    <form method="post" class="formgrid"><?= csrf_field() ?><input type="hidden" name="action" value="add_kid"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
      <label>Vorname<input type="text" name="first_name" required></label>
      <label>Jahrgang<input type="number" name="birth_year" min="1990" max="<?= date('Y') ?>" required></label>
      <label>Stufe<select name="skill"><?php foreach (skills() as $sv => $sl): ?><option value="<?= $sv ?>"><?= e($sl) ?></option><?php endforeach ?></select></label>
      <label>Geschlecht<select name="gender"><option value="">–</option><option value="m">männlich (m)</option><option value="w">weiblich (w)</option></select></label>
      <label class="full">Swiss-Ski-Nummer<input type="text" name="swiss_ski_nr" inputmode="numeric" maxlength="20"></label>
      <button class="btn full">Kind hinzufügen</button>
    </form>
  </details>
  <?php endif ?>

  <?php foreach ($fps as $p): $link = parent_link($p); $pid = (int)$p['id']; ?>
  <div class="parent stack">
    <p><b><?= e(parent_name($p, $f['name'])) ?></b><?= $p['phone'] !== '' ? ' · ' . e($p['phone']) : '' ?><?= $p['email'] !== '' ? ' · ' . e($p['email']) : '' ?></p>
    <div class="row">
      <?php if ($p['phone'] !== ''): ?>
        <a class="btn small" target="_blank" rel="noopener" href="<?= e(wa_link('Hallo ' . (trim($p['name']) !== '' ? $p['name'] : 'Familie ' . $f['name']) . "! Hier ist dein persönlicher Link für die Anmeldung zu Training und Rennen im {$config['site_name']}:\n$link\n\nTipp: Link speichern oder zum Startbildschirm hinzufügen. Bitte nicht weitergeben.", $p['phone'])) ?>">Link per WhatsApp senden</a>
      <?php endif ?>
      <input type="text" id="link-<?= $pid ?>" value="<?= e($link) ?>" readonly class="linkfield" aria-label="Persönlicher Link <?= e(parent_name($p, $f['name'])) ?>">
      <button type="button" class="btn ghost small" data-copy="link-<?= $pid ?>">Link kopieren</button>
    </div>
  </div>
  <?php endforeach ?>
  <?php if ($isAdmin && $fps): ?><a class="btn ghost small" href="qr.php?family=<?= (int)$f['id'] ?>">▦ QR-Code zum Ausdrucken</a><?php endif ?>

  <?php if ($kidF || $famF):
      $sum = field_summary($famF, extra_values($f['extra']));
      $kidSum = [];
      foreach ($kids as $k) if ($x = field_summary($kidF, extra_values($k['extra']))) $kidSum[$k['first_name']] = $x; ?>
  <details><summary class="note">Angaben<?= $sum || $kidSum ? '' : ' (noch leer)' ?><?= $f['signup_at'] ? ' · selbst erfasst am ' . e(date('d.m.Y', strtotime($f['signup_at']))) : '' ?></summary>
    <div class="stack">
      <?php if ($sum || $kidSum): ?><dl class="meta extra">
        <?php foreach ($sum as $lbl => $val): ?><dt><?= e($lbl) ?></dt><dd><?= e($val) ?></dd><?php endforeach ?>
        <?php foreach ($kidSum as $kn => $vals): foreach ($vals as $lbl => $val): ?><dt><?= e($kn) ?>: <?= e($lbl) ?></dt><dd><?= e($val) ?></dd><?php endforeach; endforeach ?>
      </dl><?php endif ?>
      <?php if ($isAdmin): ?><details class="sheet"><summary class="btn ghost small">Angaben bearbeiten</summary>
        <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="extra"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
          <?php render_fields(array_map(fn($x) => ['required' => 0] + $x, $famF), extra_values($f['extra']), 'extra', 'afx' . (int)$f['id']); ?>
          <?php foreach ($kids as $k): ?><p class="eyebrow"><?= e($k['first_name']) ?></p>
            <?php render_fields(array_map(fn($x) => ['required' => 0] + $x, $kidF), extra_values($k['extra']), 'kidextra[' . (int)$k['id'] . ']', 'akx' . (int)$k['id']); ?>
          <?php endforeach ?>
          <button class="btn ghost small">Speichern</button>
        </form></details><?php endif ?>
    </div>
  </details>
  <?php endif ?>
  <?php if ($isAdmin): ?>
  <details><summary class="note">Familie bearbeiten (Name, Elternteile, verknüpfen, löschen)</summary>
    <div class="stack">
      <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="edit_family"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <label for="fn-<?= (int)$f['id'] ?>">Familienname</label><input type="text" id="fn-<?= (int)$f['id'] ?>" name="name" value="<?= e($f['name']) ?>">
        <button class="btn ghost small">Speichern</button></form>

      <p class="eyebrow">Elternteile</p>
      <?php foreach ($fps as $p): $pid = (int)$p['id']; ?>
      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="edit_parent"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="parent_id" value="<?= $pid ?>">
        <input type="text" name="name" value="<?= e($p['name']) ?>" placeholder="Name" aria-label="Name Elternteil" class="grow">
        <input type="tel" name="phone" value="<?= e($p['phone']) ?>" placeholder="Handy" aria-label="Handy" class="grow">
        <input type="email" name="email" value="<?= e($p['email']) ?>" placeholder="E-Mail" aria-label="E-Mail" class="grow">
        <button class="btn ghost small">Speichern</button></form>
      <div class="row">
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="new_link"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="parent_id" value="<?= $pid ?>">
          <button class="linkbtn">Neuer Link für <?= e(parent_name($p, $f['name'])) ?></button></form>
        <?php if (count($fps) > 1): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_parent"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>"><input type="hidden" name="parent_id" value="<?= $pid ?>">
          <button class="linkbtn">entfernen</button></form>
        <?php endif ?>
      </div>
      <?php endforeach ?>
      <?php if (count($fps) < MAX_PARENTS): ?>
      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="add_parent"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <input type="text" name="name" placeholder="Name" aria-label="Name neuer Elternteil" class="grow" required>
        <input type="tel" name="phone" placeholder="Handy" aria-label="Handy neuer Elternteil" class="grow">
        <input type="email" name="email" placeholder="E-Mail" aria-label="E-Mail neuer Elternteil" class="grow">
        <button class="btn ghost small">+ Elternteil</button></form>
      <?php endif ?>



      <?php if (count($families) > 1): ?>
      <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="merge_family"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <label for="mg-<?= (int)$f['id'] ?>" class="note">Mit einer anderen Familie verknüpfen (z.B. getrennte Eltern, die je eine eigene Familie haben). Gleichnamige Kinder werden zusammengeführt.</label>
        <div class="row"><select id="mg-<?= (int)$f['id'] ?>" name="target_id" class="grow"><option value="0">Familie wählen …</option>
          <?php foreach ($families as $o): if ((int)$o['id'] === (int)$f['id']) continue; ?><option value="<?= (int)$o['id'] ?>"><?= e($o['name']) ?> (<?= e(implode(', ', array_column($kidsBy[$o['id']] ?? [], 'first_name'))) ?>)</option><?php endforeach ?></select>
        <label class="row tight"><input type="checkbox" name="confirm" value="1"> sicher</label>
        <button class="btn ghost small">Verknüpfen</button></div></form>
      <?php endif ?>

      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="delete_family"><input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
        <label class="row tight"><input type="checkbox" name="confirm" value="1"> Familie mit allen Daten löschen</label>
        <button class="btn red small">Löschen</button></form>
    </div>
  </details>
  <?php endif ?>
  </div>
</details>
<?php endforeach ?>
</div>

<details class="card"><summary><b><?= $isAdmin ? 'Excel Import / Export' : 'Excel Export' ?></b></summary>
  <div class="stack">
    <p class="note"><?= $isAdmin ? 'Alle Familien und Kinder als Excel herunterladen, in Excel ergänzen (z.B. Swiss-Ski-Nummern) und wieder hochladen. Vor dem Übernehmen siehst du eine Vorschau.' : 'Alle Familien und Kinder als Excel herunterladen.' ?></p>
    <div class="row">
      <a class="btn ghost small" href="families.php?export=1">Export Excel</a>
      <?php if ($isAdmin): ?><a class="btn ghost small" href="import.php?art=familien">Import Excel</a><?php endif ?>
    </div>
  </div>
</details>
<?php layout_foot();
