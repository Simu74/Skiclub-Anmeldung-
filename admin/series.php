<?php
// Mehrere Events auf einmal: für jede Woche im Zeitraum einen Entwurf aus einer Vorlage.

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('hauptleiter');
$pdo = db();

if (is_post()) {
    csrf_check();
    $st = $pdo->prepare('SELECT * FROM event_templates WHERE id = ?');
    $st->execute([(int)($_POST['template_id'] ?? 0)]);
    $t = $st->fetch();
    $from = strtotime((string)($_POST['from'] ?? ''));
    $to = strtotime((string)($_POST['to'] ?? ''));
    if (!$t || !$from || !$to || $to < $from || $to - $from > 366 * 86400) {
        flash('Bitte Vorlage und einen Zeitraum (höchstens ein Jahr) wählen.');
        redirect('series.php');
    }
    $cats = categories();
    $exists = $pdo->prepare('SELECT 1 FROM events WHERE date = ? AND category_id IS ? AND title = ?');
    $n = 0;
    for ($d = $from; $d <= $to; $d = strtotime('+1 day', $d)) {
        if ((int)date('w', $d) !== (int)$t['weekday']) continue;
        $date = date('Y-m-d', $d);
        $exists->execute([$date, $t['category_id'], $t['title']]);
        if ($exists->fetchColumn()) continue;
        $ev = event_from_template($t, $date);
        unset($ev['id']);
        $ev['type'] = $cats[$t['category_id']]['kind'] ?? 'off';
        $cols = array_keys($ev);
        $pdo->prepare('INSERT INTO events (' . implode(',', $cols) . ') VALUES (:' . implode(', :', $cols) . ')')->execute($ev);
        sync_event_from_calendar((int)$pdo->lastInsertId());
        $n++;
    }
    flash($n ? "$n Entwürfe erstellt. Die Leiter können sich jetzt eintragen." : 'Keine neuen Daten, diese Events gibt es schon.');
    redirect($n ? 'index.php?alle=kommend' : 'series.php');
}

$templates = $pdo->query('SELECT id, name FROM event_templates ORDER BY sort, name')->fetchAll();
layout_head('Mehrere Events', admin_nav(), 'index.php');
?>
<div><p class="eyebrow"><a href="index.php">← Events</a></p><h1>Mehrere Events erstellen</h1></div>

<form method="post" class="card stack"><?= csrf_field() ?>
  <p class="note">Erstellt für jede Woche im Zeitraum einen Entwurf aus der Vorlage (am Wochentag der Vorlage). So können sich die Leiter früh eintragen.
    Eltern sehen die Termine erst, wenn du sie freigibst.</p>
  <?php if ($templates): ?>
  <label for="sv">Vorlage</label>
  <select id="sv" name="template_id"><?php foreach ($templates as $t): ?><option value="<?= (int)$t['id'] ?>" <?= (int)($_GET['vorlage'] ?? 0) === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach ?></select>
  <div class="row">
    <span class="stack grow"><label for="sf">Von</label><input type="date" id="sf" name="from" required></span>
    <span class="stack grow"><label for="st">Bis</label><input type="date" id="st" name="to" required></span>
  </div>
  <button class="btn">Entwürfe erstellen</button>
  <?php else: ?>
  <p>Zuerst eine <a href="templates.php">Vorlage erstellen</a>.</p>
  <?php endif ?>
</form>
<?php layout_foot();
