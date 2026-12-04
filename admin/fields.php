<?php
// Frei definierbare Angaben, die Eltern bei der Erfassung und auf ihrer Seite ausfüllen (z.B. AHV-Nummer).

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('admin');
$pdo = db();

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    if ($a === 'save') {
        $data = [
            'scope'    => array_key_exists($_POST['scope'] ?? '', FIELD_SCOPES) ? $_POST['scope'] : 'kid',
            'label'    => trim(mb_substr((string)($_POST['label'] ?? ''), 0, 80)),
            'type'     => array_key_exists($_POST['type'] ?? '', FIELD_TYPES) ? $_POST['type'] : 'text',
            'options'  => trim(mb_substr((string)($_POST['options'] ?? ''), 0, 1000)),
            'help'     => trim(mb_substr((string)($_POST['help'] ?? ''), 0, 200)),
            'required' => empty($_POST['required']) ? 0 : 1,
            'active'   => empty($_POST['active']) && $id ? 0 : 1,
        ];
        if ($data['label'] === '') {
            flash('Bitte eine Bezeichnung eingeben.');
        } elseif ($id) {
            $pdo->prepare('UPDATE form_fields SET ' . implode(', ', array_map(fn($c) => "$c = :$c", array_keys($data))) . ' WHERE id = :id')->execute($data + ['id' => $id]);
            flash('Feld gespeichert.');
        } else {
            $data['sort'] = (int)$pdo->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM form_fields')->fetchColumn();
            $pdo->prepare('INSERT INTO form_fields (' . implode(',', array_keys($data)) . ') VALUES (:' . implode(', :', array_keys($data)) . ')')->execute($data);
            flash("Feld «{$data['label']}» erstellt.");
        }
    } elseif ($a === 'delete' && !empty($_POST['confirm'])) {
        $pdo->prepare('DELETE FROM form_fields WHERE id = ?')->execute([$id]);
        flash('Feld gelöscht. Bereits erfasste Werte werden nicht mehr angezeigt.');
    } elseif ($a === 'up' || $a === 'down') {
        $ids = $pdo->query('SELECT id FROM form_fields ORDER BY sort, id')->fetchAll(PDO::FETCH_COLUMN);
        $i = array_search($id, array_map('intval', $ids), true);
        $j = $a === 'up' ? $i - 1 : $i + 1;
        if ($i !== false && isset($ids[$j])) {
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            foreach ($ids as $n => $fid) $pdo->prepare('UPDATE form_fields SET sort = ? WHERE id = ?')->execute([$n + 1, $fid]);
        }
    } elseif ($a === 'delete') {
        flash('Zum Löschen bitte das Häkchen setzen.');
    }
    redirect('fields.php');
}

function field_form(array $f): void
{
    $p = 'f' . (int)$f['id'];
    ?>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
    <label for="<?= $p ?>l">Bezeichnung</label><input type="text" id="<?= $p ?>l" name="label" maxlength="80" value="<?= e($f['label']) ?>" required placeholder="z.B. AHV-Nummer">
    <div class="row">
      <span class="stack grow"><label for="<?= $p ?>s">Gilt</label>
        <select id="<?= $p ?>s" name="scope"><?php foreach (FIELD_SCOPES as $k => $v): ?><option value="<?= $k ?>" <?= $f['scope'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach ?></select></span>
      <span class="stack grow"><label for="<?= $p ?>t">Art</label>
        <select id="<?= $p ?>t" name="type"><?php foreach (FIELD_TYPES as $k => $v): ?><option value="<?= $k ?>" <?= $f['type'] === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach ?></select></span>
    </div>
    <label for="<?= $p ?>o">Auswahl-Möglichkeiten <span class="note">(nur bei «Auswahl», eine pro Zeile)</span></label>
    <textarea id="<?= $p ?>o" name="options" rows="2"><?= e($f['options']) ?></textarea>
    <label for="<?= $p ?>h">Hinweis unter dem Feld <span class="note">(freiwillig)</span></label><input type="text" id="<?= $p ?>h" name="help" maxlength="200" value="<?= e($f['help']) ?>">
    <label class="row nowrap"><input type="checkbox" name="required" value="1" <?= $f['required'] ? 'checked' : '' ?>> Pflichtfeld bei der Erfassung</label>
    <?php if ($f['id']): ?><label class="row nowrap"><input type="checkbox" name="active" value="1" <?= $f['active'] ? 'checked' : '' ?>> aktiv (wird abgefragt)</label><?php endif ?>
    <button class="btn small"><?= $f['id'] ? 'Speichern' : 'Feld erstellen' ?></button>
  </form>
    <?php
}

$fields = $pdo->query('SELECT * FROM form_fields ORDER BY sort, id')->fetchAll();
layout_head('Angaben', admin_nav(), 'saison.php');
?>
<div><p class="eyebrow"><a href="saison.php">← Saisonplanung</a></p><h1>Angaben der Familien</h1>
  <p class="note">Diese Felder füllen die Eltern bei der Erfassung aus und können sie später auf ihrer Seite ändern. Die Werte sehen nur Hauptleiter und Admins (Familien, Excel-Export).</p></div>

<?php foreach ($fields as $f): ?>
<details class="card">
  <summary class="row between"><span><b><?= e($f['label']) ?></b> <span class="note"><?= FIELD_SCOPES[$f['scope']] ?> · <?= FIELD_TYPES[$f['type']] ?? $f['type'] ?><?= $f['required'] ? ' · Pflicht' : '' ?><?= $f['active'] ? '' : ' · inaktiv' ?></span></span>
    <span class="row tight">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="linkbtn" name="action" value="up" aria-label="nach oben">↑</button><button class="linkbtn" name="action" value="down" aria-label="nach unten">↓</button></form>
    </span></summary>
  <?php field_form($f) ?>
  <form method="post" class="row nowrap"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
    <label class="row nowrap"><input type="checkbox" name="confirm" value="1"> löschen</label><button class="linkbtn">Feld löschen</button></form>
</details>
<?php endforeach ?>

<details class="card" <?= $fields ? '' : 'open' ?>><summary class="btn small">+ Neues Feld</summary>
  <?php field_form(['id' => 0, 'scope' => 'kid', 'label' => '', 'type' => 'text', 'options' => '', 'help' => '', 'required' => 0, 'active' => 1]) ?>
</details>
<?php layout_foot();
