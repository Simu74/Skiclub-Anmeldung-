<?php
// QR-Codes mit den persönlichen Eltern-Links zum Ausdrucken (z. B. Elternabend).
// ?family=ID = eine Familie, sonst alle Familien. Nur Admin.

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

$me = require_leader('admin');
$fid = (int)($_GET['family'] ?? 0);
$sql = 'SELECT p.*, f.name AS family_name FROM parents p JOIN families f ON f.id = p.family_id'
    . ($fid ? ' WHERE f.id = ?' : '') . ' ORDER BY f.name COLLATE NOCASE, p.id';
$st = db()->prepare($sql);
$st->execute($fid ? [$fid] : []);
$parents = $st->fetchAll();

layout_head('QR-Codes drucken', admin_nav(), $fid ? 'families.php' : 'saison.php');
?>
<div class="noprint"><p class="eyebrow"><?= e($config['site_name']) ?></p><h1>QR-Codes für die Eltern</h1>
  <p class="note">Pro Elternteil eine Karte mit dem persönlichen Link. Ausschneiden und am Elternabend verteilen: Mit der Handy-Kamera scannen, schon ist man drin. Bitte nur der richtigen Person geben, der Code ist wie ein Schlüssel.</p></div>
<?php if (!$parents): ?><div class="card"><p>Noch keine Familien erfasst.</p></div><?php endif ?>
<div class="qrgrid">
<?php foreach ($parents as $p): $link = parent_link($p); ?>
  <div class="qrcard">
    <div class="qrhead"><img src="../icon.php?s=192&amp;v=<?= e(icon_version()) ?>" alt="" width="36" height="36"><b><?= e($config['site_name']) ?></b></div>
    <?php $pn = parent_name($p, $p['family_name']); ?>
    <p class="qrname"><?= e($pn) ?><?php if (!str_contains($pn, $p['family_name'])): ?><br><span class="note">Familie <?= e($p['family_name']) ?></span><?php endif ?></p>
    <?= qr_svg($link, 'QR-Code für ' . parent_name($p, $p['family_name'])) ?>
    <p class="note">1. Handy-Kamera auf den Code richten und den Link öffnen.<br>2. Der Anleitung «📲 App auf dem Handy» folgen, dann liegt die App auf dem Home-Bildschirm.</p>
  </div>
<?php endforeach ?>
</div>
<div class="noprint stack">
  <button type="button" class="btn" data-print>Drucken / als PDF speichern</button>
  <div class="card stack" data-print-info hidden>
    <p><b>Drucken geht hier nicht.</b> In der App vom Home-Bildschirm und im Browser von WhatsApp gibt es kein Druckfenster.</p>
    <p class="note">Diese Seite in Safari oder Chrome öffnen und dort <b>Teilen → Drucken</b> wählen.</p>
  </div>
  <a class="note" href="<?= $fid ? 'families.php#f' . $fid : 'saison.php' ?>">← Zurück</a>
</div>
<?php layout_foot();
