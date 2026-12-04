<?php
// Einstufungen der Kinder verwalten: Namen, Farben, Reihenfolge, Anzahl (nur Admin).

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('admin');
$pdo = db();

/**
 * Stufen in allen Tabellen umschreiben, in denen eine Stufe gespeichert ist.
 * $map ist ein SQL-Ausdruck mit «{c}» als bisherige Stufe.
 */
function remap_skills(PDO $pdo, string $map): void
{
    foreach (['kids' => 'skill', 'events' => 'min_skill', 'event_templates' => 'min_skill', 'kid_feedback' => 'skill'] as $table => $col) {
        $pdo->exec("UPDATE $table SET $col = " . str_replace("{c}", $col, $map) . " WHERE $col IS NOT NULL");
    }
}

function skill_count(int $level): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM kids WHERE skill = ?');
    $st->execute([$level]);
    return (int)$st->fetchColumn();
}

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    $lvl = (int)($_POST['level'] ?? 0);
    $levels = skill_levels();
    $max = skill_max();
    $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 40));
    $color = valid_color((string)($_POST['color'] ?? ''));

    if ($a === 'save' && isset($levels[$lvl])) {
        if ($name === '' || $color === null) {
            flash('Bitte Name und Farbe angeben.');
        } else {
            $pdo->prepare('UPDATE skill_levels SET name = ?, color = ? WHERE level = ?')->execute([$name, $color, $lvl]);
            flash("Stufe «{$name}» gespeichert.");
        }
    } elseif ($a === 'add') {
        if ($name === '' || $color === null) {
            flash('Bitte Name und Farbe angeben.');
        } elseif ($max >= 12) {
            flash('Mehr als 12 Stufen sind nicht möglich.');
        } else {
            $pdo->prepare('INSERT INTO skill_levels (level, name, color) VALUES (?, ?, ?)')->execute([$max + 1, $name, $color]);
            flash("Stufe «{$name}» als oberste Stufe hinzugefügt.");
        }
    } elseif (($a === 'up' || $a === 'down') && isset($levels[$lvl])) {
        // Stufe mit der Nachbarstufe tauschen. Die Kinder wandern mit ihrer Stufe mit.
        $other = $a === 'up' ? $lvl + 1 : $lvl - 1;
        if (isset($levels[$other])) {
            $pdo->beginTransaction();
            remap_skills($pdo, "CASE {c} WHEN $lvl THEN $other WHEN $other THEN $lvl ELSE {c} END");
            $upd = $pdo->prepare('UPDATE skill_levels SET name = ?, color = ? WHERE level = ?');
            $upd->execute([$levels[$other]['name'], $levels[$other]['color'], $lvl]);
            $upd->execute([$levels[$lvl]['name'], $levels[$lvl]['color'], $other]);
            $pdo->commit();
            flash('Reihenfolge geändert.');
        }
    } elseif ($a === 'delete' && isset($levels[$lvl]) && !empty($_POST['confirm'])) {
        if (count($levels) <= 2) {
            flash('Es braucht mindestens zwei Stufen.');
        } else {
            // Kinder dieser Stufe kommen eine Stufe tiefer (bei der untersten eine höher), alle darüber rücken nach.
            $target = $lvl > 1 ? $lvl - 1 : 1;
            $pdo->beginTransaction();
            remap_skills($pdo, "CASE WHEN {c} < $lvl THEN {c} WHEN {c} = $lvl THEN $target ELSE {c} - 1 END");
            $pdo->prepare('DELETE FROM skill_levels WHERE level = ?')->execute([$lvl]);
            $pdo->prepare('UPDATE skill_levels SET level = level - 1 WHERE level > ?')->execute([$lvl]);
            $pdo->commit();
            $into = $lvl > 1 ? $levels[$lvl - 1]['name'] : ($levels[2]['name'] ?? '');
            flash("Stufe «{$levels[$lvl]['name']}» gelöscht. Ihre Kinder sind jetzt bei «{$into}».");
        }
    }
    redirect('skills.php');
}

$levels = array_reverse(skill_levels(), true);   // oberste Stufe zuoberst
$max = skill_max();
$lowest = array_key_first(skill_levels());

layout_head('Einstufungen', admin_nav(), settings_home()[0]);
?>
<div><p class="eyebrow"><a href="<?= settings_home()[0] ?>">← <?= settings_home()[1] ?></a></p><h1>Einstufungen</h1></div>

<div class="card stack">
  <p class="note">Nach diesen Stufen werden die Kinder eingestuft und die Gruppen eingeteilt. Die oberste Stufe können die stärksten Kinder,
    die unterste ist für Anfänger. Bei Events kann man festlegen «ab welcher Stufe» sich Kinder anmelden dürfen. Eltern sehen die Stufen nicht.</p>
  <p class="note">Mit ▲ ▼ verschiebst du eine Stufe samt ihren Kindern. Beim Löschen kommen die Kinder in die Stufe darunter.</p>
</div>

<?php foreach ($levels as $l): $n = skill_count($l['level']); ?>
<div class="card stack">
  <div class="row between"><span class="row tight"><span class="piste p-<?= piste($l['level']) ?>"></span><b><?= e($l['name']) ?></b></span>
    <span class="pill"><?= $n ?> <?= $n === 1 ? 'Kind' : 'Kinder' ?></span></div>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="level" value="<?= $l['level'] ?>">
    <div class="row nowrap">
      <input type="text" name="name" value="<?= e($l['name']) ?>" maxlength="40" aria-label="Name der Stufe" class="grow" required>
      <input type="color" name="color" value="<?= e(valid_color($l['color']) ?? '#888888') ?>" aria-label="Farbe von <?= e($l['name']) ?>">
      <button class="btn ghost small" name="action" value="save">OK</button>
    </div>
    <div class="row">
      <?php if ($l['level'] < $max): ?><button class="linkbtn" name="action" value="up" formnovalidate>▲ höher</button><?php endif ?>
      <?php if ($l['level'] > $lowest): ?><button class="linkbtn" name="action" value="down" formnovalidate>▼ tiefer</button><?php endif ?>
    </div>
  </form>
  <?php if (count($levels) > 2): ?>
  <details class="danger"><summary>Stufe löschen</summary>
    <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="level" value="<?= $l['level'] ?>">
      <?php if ($n): ?><p class="note">Die <?= $n ?> <?= $n === 1 ? 'Kind kommt' : 'Kinder kommen' ?> in die Stufe «<?= e($l['level'] > 1 ? skill_name($l['level'] - 1) : skill_name(2)) ?>».</p><?php endif ?>
      <label class="row tight"><input type="checkbox" name="confirm" value="1" required> Ja, «<?= e($l['name']) ?>» löschen</label>
      <button class="btn red small">Löschen</button>
    </form>
  </details>
  <?php endif ?>
</div>
<?php endforeach ?>

<form method="post" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="add">
  <h3>Neue Stufe (wird die oberste)</h3>
  <div class="row nowrap">
    <input type="text" name="name" maxlength="40" placeholder="z.B. Rennfahrer" aria-label="Name der neuen Stufe" class="grow" required>
    <input type="color" name="color" value="#23784a" aria-label="Farbe der neuen Stufe">
    <button class="btn small">+</button>
  </div>
</form>
<?php layout_foot();
