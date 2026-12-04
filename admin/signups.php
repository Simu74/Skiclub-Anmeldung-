<?php
// Erfassungslinks für neue Familien: Link erstellen, per WhatsApp oder E-Mail senden.

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('admin');
$pdo = db();

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    if ($a === 'new') {
        $pdo->prepare('INSERT INTO signups (token, label, multi) VALUES (?, ?, ?)')
            ->execute([bin2hex(random_bytes(12)), trim(mb_substr((string)($_POST['label'] ?? ''), 0, 60)), empty($_POST['multi']) ? 0 : 1]);
        $_SESSION['new_signup'] = (int)$pdo->lastInsertId();
        flash('Link erstellt. Jetzt senden.');
    } elseif ($a === 'close') {
        $pdo->prepare('UPDATE signups SET closed = 1 WHERE id = ?')->execute([(int)$_POST['id']]);
        flash('Link geschlossen.');
    }
    redirect('signups.php');
}

$newId = (int)($_SESSION['new_signup'] ?? 0);
unset($_SESSION['new_signup']);
$open = $pdo->query('SELECT * FROM signups WHERE closed = 0 ORDER BY id DESC')->fetchAll();
$recent = $pdo->query("SELECT f.id, f.name, f.signup_at, (SELECT GROUP_CONCAT(first_name, ', ') FROM kids k WHERE k.family_id = f.id) AS kids
    FROM families f WHERE f.signup_at IS NOT NULL ORDER BY f.signup_at DESC LIMIT 20")->fetchAll();
$msg = fn(array $s) => "Hallo" . ($s['label'] !== '' && !$s['multi'] ? ' ' . $s['label'] : '') . "! Willkommen in der JO. Bitte erfasst eure Familie und eure Kinder über diesen Link:\n"
    . signup_link($s) . "\n\nDanach erhaltet ihr euren persönlichen Link für die Anmeldung zu Training und Rennen.";

layout_head('Erfassungslinks', admin_nav(), 'saison.php');
?>
<div><p class="eyebrow"><a href="saison.php">← Saisonplanung</a></p><h1>Neue Familien erfassen</h1>
  <p class="note">Senden Sie neuen Familien einen Link. Die Eltern tragen Familie, Kinder und die <a href="fields.php">Angaben</a> selber ein und erhalten danach ihren persönlichen Link.</p></div>

<details class="card" <?= $open ? '' : 'open' ?>><summary class="btn small">+ Erfassungslink erstellen</summary>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="new">
    <label for="sl">Für wen? <span class="note">(freiwillig, nur für Sie)</span></label><input type="text" id="sl" name="label" maxlength="60" placeholder="z.B. Familie Meier">
    <label class="row nowrap"><input type="checkbox" name="multi" value="1"> Mehrfach verwendbar (z.B. für eine WhatsApp-Gruppe)</label>
    <p class="note">Ein normaler Link funktioniert nur einmal. Einen mehrfach verwendbaren Link bitte schliessen, wenn alle erfasst sind.</p>
    <button class="btn">Link erstellen</button>
  </form>
</details>

<?php foreach ($open as $s): $link = signup_link($s); ?>
<div class="card stack<?= (int)$s['id'] === $newId ? ' highlight' : '' ?>">
  <div class="row between"><b><?= e($s['label'] !== '' ? $s['label'] : 'Erfassungslink') ?></b>
    <span class="pill"><?= $s['multi'] ? 'mehrfach · ' . (int)$s['uses'] . '× verwendet' : 'einmalig' ?></span></div>
  <div class="row"><input type="text" id="sg<?= (int)$s['id'] ?>" value="<?= e($link) ?>" readonly class="linkfield" aria-label="Erfassungslink">
    <button type="button" class="btn ghost small" data-copy="sg<?= (int)$s['id'] ?>">Kopieren</button></div>
  <div class="row">
    <a class="btn small" target="_blank" rel="noopener" href="<?= e(wa_link($msg($s))) ?>">Per WhatsApp senden</a>
    <a class="btn ghost small" href="mailto:?subject=<?= rawurlencode('Erfassung JO ' . $config['site_name']) ?>&amp;body=<?= rawurlencode($msg($s)) ?>">Per E-Mail senden</a>
  </div>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="close"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><button class="linkbtn">Link schliessen</button></form>
  <p class="note">Erstellt <?= e(date('d.m.Y', strtotime($s['created_at']))) ?></p>
</div>
<?php endforeach ?>

<?php if ($recent): ?>
<div class="card stack">
  <h3>Zuletzt erfasst</h3>
  <?php foreach ($recent as $r): ?>
    <p class="row between"><a href="families.php#f<?= (int)$r['id'] ?>"><b><?= e($r['name']) ?></b></a><span class="note"><?= e((string)$r['kids']) ?> · <?= e(date('d.m.', strtotime($r['signup_at']))) ?></span></p>
  <?php endforeach ?>
  <p class="note">Neu erfasste Kinder haben die tiefste Stufe. Bitte unter Familien einstufen.</p>
</div>
<?php endif ?>
<?php layout_foot();
