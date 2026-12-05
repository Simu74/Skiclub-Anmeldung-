<?php
// Rennkategorien (z.B. U11, U12 …) nach Alter, wie in der Kategorien-Tabelle von Swiss-Ski.
// Alter = Startjahr der Saison minus Jahrgang. Die Jahrgänge rechnet die App jede Saison selbst.

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('admin');
$pdo = db();

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 40));
    $from = max(0, min(120, (int)($_POST['age_from'] ?? 0)));
    $to = max($from, min(120, (int)($_POST['age_to'] ?? $from)));
    if ($a === 'add' || $a === 'edit') {
        if ($name === '') {
            flash('Bitte einen Namen eingeben.');
        } elseif ($a === 'add') {
            $pdo->prepare('INSERT INTO race_categories (name, age_from, age_to, sort) VALUES (?, ?, ?, (SELECT COALESCE(MAX(sort), 0) + 1 FROM race_categories))')
                ->execute([$name, $from, $to]);
            flash("Kategorie «{$name}» erstellt.");
        } else {
            $pdo->prepare('UPDATE race_categories SET name = ?, age_from = ?, age_to = ? WHERE id = ?')->execute([$name, $from, $to, (int)$_POST['id']]);
            flash('Gespeichert.');
        }
    } elseif ($a === 'delete') {
        $pdo->prepare('DELETE FROM race_categories WHERE id = ?')->execute([(int)$_POST['id']]);
        flash('Kategorie gelöscht.');
    }
    // nach Alter sortieren
    $i = 0;
    foreach ($pdo->query('SELECT id FROM race_categories ORDER BY age_from, age_to')->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        $pdo->prepare('UPDATE race_categories SET sort = ? WHERE id = ?')->execute([++$i, $cid]);
    }
    redirect('racecats.php');
}

$cats = race_categories();
$base = season_year() - 1;   // Saison 26/27 → 2026
$years = fn(array $c) => ($base - (int)$c['age_to']) . '–' . ($base - (int)$c['age_from']);

layout_head('Rennkategorien', admin_nav(), 'saison.php');
?>
<div><p class="eyebrow"><a href="saison.php">← Saisonplanung</a></p><h1>Rennkategorien</h1>
  <p class="note">Saison <?= $base ?>/<?= substr((string)($base + 1), 2) ?>. Alter = <?= $base ?> minus Jahrgang. Die Jahrgänge passen sich jede Saison automatisch an.</p></div>

<div class="card stack">
  <?php foreach ($cats as $c): ?>
  <form method="post" class="row nowrap racerow"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
    <input type="text" name="name" value="<?= e($c['name']) ?>" aria-label="Name" class="grow" required>
    <input type="number" name="age_from" value="<?= (int)$c['age_from'] ?>" min="0" max="120" aria-label="Alter von" class="num">
    <span>–</span>
    <input type="number" name="age_to" value="<?= (int)$c['age_to'] ?>" min="0" max="120" aria-label="Alter bis" class="num">
    <span class="note" title="Jahrgänge"><?= $years($c) ?></span>
    <button class="btn ghost small" name="action" value="edit">OK</button>
    <button class="linkbtn" name="action" value="delete" aria-label="<?= e($c['name']) ?> löschen">✕</button>
  </form>
  <?php endforeach ?>
  <?php if (!$cats): ?><p class="note">Noch keine Kategorien.</p><?php endif ?>
  <form method="post" class="row nowrap racerow"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <input type="text" name="name" placeholder="Neue Kategorie, z.B. U18" aria-label="Neue Kategorie" class="grow" required>
    <input type="number" name="age_from" min="0" max="120" placeholder="von" aria-label="Alter von" class="num" required>
    <span>–</span>
    <input type="number" name="age_to" min="0" max="120" placeholder="bis" aria-label="Alter bis" class="num" required>
    <button class="btn small">+</button>
  </form>
  <p class="note">Bei Rennen sehen Eltern und Leiter die Kategorie jedes Kindes. Kinder ohne passende Kategorie erscheinen mit «–».</p>
</div>
<?php layout_foot();
