<?php
// Leiterplanung als Excel-Kalender: Kürzel pflegen, Vorlage exportieren, ausgefüllten Kalender importieren.
// Ein Kürzel an einem Tag = der Leiter hat diesen Tag in «Meine Planung» angekreuzt.

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/xlsx.php';
require dirname(__DIR__) . '/inc/kalender.php';

$me = require_leader('hauptleiter');
$pdo = db();
[$home, $homeName] = settings_home();

if (isset($_GET['export'])) {
    kalender_export();
}

$report = null;
$error = '';
$mode = ($_POST['mode'] ?? $_SESSION['kalimport']['mode'] ?? 'add') === 'replace' ? 'replace' : 'add';
if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    if ($a === 'kuerzel') {
        // Alles zuerst prüfen; bei einem Fehler wird nichts gespeichert (sonst entstehen doppelte Kürzel)
        $in = (array)($_POST['k'] ?? []);
        $final = [];
        $bad = [];
        foreach ($pdo->query('SELECT id, name, kuerzel FROM leaders ORDER BY name')->fetchAll() as $l) {
            $k = array_key_exists($l['id'], $in) ? mb_strtoupper(trim((string)$in[$l['id']])) : $l['kuerzel'];
            if ($k !== '' && !preg_match('/^[\p{Lu}\d]{1,4}$/u', $k)) $bad[] = $l['name'] . ': «' . $k . '» (1–4 Buchstaben)';
            $final[$l['id']] = [$l['name'], $k];
        }
        $seen = [];
        foreach ($final as [$name, $k]) {
            if ($k === '') continue;
            if (isset($seen[$k])) $bad[] = "«{$k}» haben {$seen[$k]} und {$name}";
            else $seen[$k] = $name;
        }
        if (!$bad) {
            $upd = $pdo->prepare('UPDATE leaders SET kuerzel = ? WHERE id = ?');
            foreach ($final as $id => [, $k]) $upd->execute([$k, $id]);
        }
        flash($bad ? 'Nichts gespeichert: ' . implode('; ', $bad) . '. Jedes Kürzel nur einmal.' : 'Kürzel gespeichert.');
        redirect('kalender.php');
    } elseif ($a === 'preview') {
        try {
            $rows = table_read($_FILES['file'] ?? []);
            $_SESSION['kalimport'] = ['rows' => $rows, 'mode' => $mode];
            $report = kalender_import($rows, $mode, false);
        } catch (RuntimeException $ex) {
            $error = $ex->getMessage();
        }
    } elseif ($a === 'apply' && !empty($_SESSION['kalimport']['rows'])) {
        $rep = kalender_import($_SESSION['kalimport']['rows'], $_SESSION['kalimport']['mode'], true, $me);
        unset($_SESSION['kalimport']);
        flash('Kalender importiert: ' . count($rep['ld_add']) . ' Tage neu, ' . count($rep['ld_del']) . ' Tage entfernt, '
            . count($rep['av_add']) . ' Event-Einträge gesetzt, ' . count($rep['av_del']) . ' entfernt.');
        redirect('kalender.php');
    } elseif ($a === 'undo') {
        $n = kalender_undo();
        flash($n ? 'Letzter Import rückgängig gemacht.' : 'Es gab nichts zurückzunehmen.');
        redirect('kalender.php');
    }
}

$auto = kuerzel_ensure();
$people = $pdo->query("SELECT id, name, role, kuerzel FROM leaders ORDER BY role = 'leiter' DESC, name")->fetchAll();
$undo = kalender_undo_info();

/** Änderungen für die Vorschau nach Event bzw. Tag gruppieren */
function kal_group(array $rep): array
{
    $pdo = db();
    $k = array_column($pdo->query('SELECT id, kuerzel, name FROM leaders')->fetchAll(), null, 'id');
    $label = fn($lid) => ($k[$lid]['kuerzel'] ?? '') !== '' ? $k[$lid]['kuerzel'] : ($k[$lid]['name'] ?? '?');
    $ev = [];
    foreach ($pdo->query('SELECT id, date, title, time_text FROM events') as $e) $ev[$e['id']] = $e;
    $evDates = [];
    foreach ($ev as $e) $evDates[$e['date']] = true;
    $out = [];   // sortierbarer Schlüssel => [Titel, [+], [-], [x]]
    $add = function (string $key, string $title, string $kind, string $who) use (&$out) {
        $out[$key] ??= ['title' => $title, '+' => [], '-' => [], 'no' => []];
        $out[$key][$kind][] = $who;
    };
    foreach ($rep['av_add'] as $r) {
        $e = $ev[$r['event_id']] ?? null;
        if (!$e) continue;
        $add($e['date'] . ' ' . $e['time_text'] . ' ' . $e['id'], fmt_date($e['date']) . ' · ' . $e['title'], $r['status'] === 'yes' ? '+' : 'no', $label($r['leader_id']));
    }
    foreach ($rep['av_del'] as $r) {
        $e = $ev[$r['event_id']] ?? null;
        if (!$e) continue;
        $add($e['date'] . ' ' . $e['time_text'] . ' ' . $e['id'], fmt_date($e['date']) . ' · ' . $e['title'], '-', $label($r['leader_id']));
    }
    foreach ($rep['ld_add'] as $r) {
        if (!isset($evDates[$r['date']])) $add($r['date'] . ' ~', fmt_date($r['date']) . ' · noch kein Event', '+', $label($r['leader_id']));
    }
    foreach ($rep['ld_del'] as $r) {
        if (!isset($evDates[$r['date']])) $add($r['date'] . ' ~', fmt_date($r['date']) . ' · noch kein Event', '-', $label($r['leader_id']));
    }
    ksort($out);
    return $out;
}

layout_head('Kalender-Import', admin_nav(), $home);
?>
<div><p class="eyebrow"><a href="<?= $home ?>"><?= e($homeName) ?></a> · Leiterplanung</p>
  <h1>Leiterplanung als Kalender</h1></div>

<?php if ($report): $groups = kal_group($report);
    $nChanges = count($report['av_add']) + count($report['av_del']) + count($report['ld_add']) + count($report['ld_del']); ?>
<div class="card stack">
  <h2>Vorschau</h2>
  <p class="note">Noch nichts gespeichert. Modus: <b><?= $mode === 'replace' ? 'Excel ist massgebend' : 'Nur ergänzen' ?></b>.
    <?= count($report['months']) ?> Monate gelesen, <?= $report['days'] ?> Leiter-Tage ab heute erkannt<?= $report['past'] ? ", {$report['past']} vergangene Tage ignoriert" : '' ?>.</p>
  <?php if ($report['errors']): ?>
    <div class="stack"><p class="error">Fehler in der Datei:</p>
      <ul><?php foreach (array_slice($report['errors'], 0, 30) as $er): ?><li><?= e($er) ?></li><?php endforeach ?></ul></div>
  <?php endif ?>
  <ul>
    <li><b><?= count($report['ld_add']) ?></b> Tage neu in den Kalendern der Leiter<?= count($report['ld_del']) ? ', <b class="error">' . count($report['ld_del']) . '</b> Tage entfernt' : '' ?></li>
    <li><b><?= count(array_filter($report['av_add'], fn($r) => $r['status'] === 'yes')) ?></b> Mal bei einem Event eingetragen<?= count($report['av_del']) ? ', <b class="error">' . count($report['av_del']) . '</b> Mal ausgetragen' : '' ?></li>
  </ul>
  <?php if ($groups): ?>
  <h3>Was sich ändert</h3>
  <ul class="kalprev">
    <?php foreach ($groups as $g): ?>
      <li><b><?= e($g['title']) ?></b>:
        <?php if ($g['+']): ?><span class="okline">+ <?= e(implode(', ', $g['+'])) ?></span><?php endif ?>
        <?php if ($g['-']): ?> <span class="error">− <?= e(implode(', ', $g['-'])) ?></span><?php endif ?>
        <?php if ($g['no']): ?> <span class="warnline">kann nicht: <?= e(implode(', ', $g['no'])) ?></span><?php endif ?></li>
    <?php endforeach ?>
  </ul>
  <p class="note">«noch kein Event» = der Tag steht im Kalender des Leiters. Sobald an diesem Tag ein Event erstellt wird, ist er automatisch eingetragen.</p>
  <?php endif ?>
  <?php if ($report['warnings'] || $report['kept']): ?>
    <h3>Hinweise</h3>
    <ul class="warnline"><?php foreach (array_slice(array_merge($report['warnings'], $report['kept']), 0, 60) as $w): ?><li><?= e($w) ?></li><?php endforeach ?></ul>
  <?php endif ?>
  <?php if ($report['notes']): ?>
    <details><summary class="note">Text ohne Kürzel, wird ignoriert (<?= count($report['notes']) ?>)</summary>
      <ul class="note"><?php foreach (array_slice($report['notes'], 0, 40) as $n): ?><li><?= e($n) ?></li><?php endforeach ?></ul></details>
  <?php endif ?>
  <?php if ($nChanges && !$report['errors']): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="apply"><button class="btn">Jetzt übernehmen</button></form>
  <?php elseif ($report['errors']): ?><p>Bitte die Fehler in der Datei korrigieren und nochmals hochladen.</p>
  <?php else: ?><p>Keine Änderungen gefunden. Alles ist schon so eingetragen.</p><?php endif ?>
  <a class="note" href="kalender.php">Abbrechen / andere Datei wählen</a>
</div>
<?php else: ?>

<?php if ($undo): ?>
<form method="post" class="card row between"><?= csrf_field() ?><input type="hidden" name="action" value="undo">
  <span>Letzter Import: <?= e(date('d.m.Y H:i', strtotime($undo['at']))) ?><?= $undo['by'] !== '' ? ' von ' . e($undo['by']) : '' ?></span>
  <button class="btn ghost small">Rückgängig machen</button>
</form>
<?php endif ?>

<div class="card stack">
  <p>So plant ihr die Saison wie bisher auf dem Papier-Kalender:</p>
  <ol>
    <li><a href="kalender.php?export=1"><b>Kalender exportieren</b></a>. Die Datei hat pro Monat die Spalten Tag, Wochentag, Event und Leiter. Samstage und Mittwoche sind grau, Tage mit Event orange. Was die Leiter schon selber eingetragen haben, steht bereits drin.</li>
    <li>In der Spalte <b>Leiter</b> die Kürzel eintragen, mehrere mit / trennen (z. B. <b>RD/DH</b>). Das geht an jedem Tag, auch wenn es dort noch kein Event gibt.</li>
    <li>Datei hier hochladen. Zuerst kommt eine Vorschau, erst mit «Jetzt übernehmen» wird gespeichert.</li>
  </ol>
  <p class="note">Ein Kürzel wirkt genau so, wie wenn der Leiter den Tag in «Meine Planung» selbst ankreuzt: Er ist bei den Events an diesem Tag eingetragen (bis zum Anmeldeschluss, keine Doppelbuchung bei zeitgleichen Events). Sind an einem Tag zwei Events zur gleichen Zeit, mit «RD (Rennen)» das gewünschte Event angeben. Die Leiter bekommen keine Mitteilung.</p>
</div>

<form method="post" enctype="multipart/form-data" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="preview">
  <h2>Kalender importieren</h2>
  <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif ?>
  <label for="file">Excel-Datei (.xlsx) oder CSV</label>
  <input type="file" id="file" name="file" accept=".xlsx,.csv" required>
  <fieldset class="stack">
    <legend>Was passiert mit Einträgen, die im Excel fehlen?</legend>
    <label class="check"><input type="radio" name="mode" value="add" <?= $mode === 'add' ? 'checked' : '' ?>> <span><b>Nur ergänzen</b> (empfohlen): Neue Kürzel werden eingetragen, nichts wird gelöscht.</span></label>
    <label class="check"><input type="radio" name="mode" value="replace" <?= $mode === 'replace' ? 'checked' : '' ?>> <span><b>Excel ist massgebend</b>: Fehlt ein Kürzel im Excel, wird der Leiter an diesem Tag ausgetragen. Ausser: vergangene Tage, Sperrfrist, Leiter mit Gruppe. Die Vorschau zeigt jede Löschung.</span></label>
  </fieldset>
  <button class="btn">Vorschau anzeigen</button>
</form>

<details class="card" <?= $auto ? 'open' : '' ?>>
  <summary><h2 style="display:inline">Kürzel der Leiter</h2></summary>
  <?php if ($auto): ?><p class="note">Neu vorgeschlagen: <?= e(implode(', ', $auto)) ?>. Bitte prüfen und bei Bedarf ändern.</p><?php endif ?>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="kuerzel">
    <p class="note">So erkennt die App die Initialen im Excel. Jedes Kürzel nur einmal, 1–4 Buchstaben. Hauptleiter und Admins brauchen keines (sie leiten nicht).</p>
    <?php foreach ($people as $p): ?>
      <div class="row between"><label for="k<?= (int)$p['id'] ?>"><?= e($p['name']) ?><?= $p['role'] !== 'leiter' ? ' <span class="note">(' . ROLES[$p['role']] . ')</span>' : '' ?></label>
        <input type="text" id="k<?= (int)$p['id'] ?>" name="k[<?= (int)$p['id'] ?>]" value="<?= e($p['kuerzel']) ?>" maxlength="4" style="width:5.5em;text-transform:uppercase" autocomplete="off"></div>
    <?php endforeach ?>
    <button class="btn small">Kürzel speichern</button>
  </form>
</details>
<?php endif ?>
<?php layout_foot();
