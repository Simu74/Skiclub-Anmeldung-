<?php
// Saisonplanung: eigenständiges Modul des Admins.
// 1. Familien  2. Leiterplanung  3. Event-Vorlagen und Kategorien  4. Kommunikation

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('admin');
$pdo = db();

$nFamilies = (int)$pdo->query('SELECT COUNT(*) FROM families')->fetchColumn();
$nKids = (int)$pdo->query('SELECT COUNT(*) FROM kids WHERE active = 1')->fetchColumn();
$nInjured = (int)$pdo->query('SELECT COUNT(*) FROM kids WHERE active = 1 AND injured = 1')->fetchColumn();
$nLeaders = (int)$pdo->query("SELECT COUNT(*) FROM leaders WHERE role = 'leiter'")->fetchColumn();
$nTpl = (int)$pdo->query('SELECT COUNT(*) FROM event_templates')->fetchColumn();
$nRace = count(race_categories());
$nMsg = (int)$pdo->query('SELECT COUNT(*) FROM msg_templates')->fetchColumn();
$nGroups = (int)$pdo->query('SELECT COUNT(*) FROM msg_groups')->fetchColumn();
$nFields = (int)$pdo->query('SELECT COUNT(*) FROM form_fields WHERE active = 1')->fetchColumn();
$season = season_year();
$label = ($season - 1) . '/' . substr((string)$season, 2);

layout_head('Saisonplanung', admin_nav(), 'saison.php');
?>
<div><p class="eyebrow">Saison <?= e($label) ?> · Admin</p><h1>Saisonplanung</h1></div>

<section class="card stack">
  <div class="row between"><h2>Familien</h2><span class="pill"><?= $nFamilies ?> Familien · <?= $nKids ?> Kinder</span></div>
  <p class="note">Familien erstellen, bearbeiten und löschen, Kinder erfassen und einstufen, persönliche Links senden.<?= $nInjured ? " Zurzeit $nInjured Kinder als verletzt gemeldet." : '' ?></p>
  <div class="btnrow">
    <a class="btn small" href="families.php">Familien &amp; Kinder</a>
    <a class="btn ghost small" href="signups.php">Neue Familie: Link senden</a>
    <a class="btn ghost small" href="skills.php">Stufen &amp; Farben</a>
    <a class="btn ghost small" href="fields.php">Angaben (<?= $nFields ?> Felder)</a>
    <a class="btn ghost small" href="import.php?art=familien">Import Excel</a>
    <a class="btn ghost small" href="families.php?export=1">Export Excel</a>
    <a class="btn ghost small" href="qr.php">QR-Codes drucken</a>
  </div>
</section>

<section class="card stack">
  <div class="row between"><h2>Leiterplanung</h2><span class="pill"><?= $nLeaders ?> Leiter</span></div>
  <p class="note">Leiter erfassen, Rollen und Passwörter. Die Verfügbarkeit tragen die Leiter selbst unter «Plan › Mein Kalender» ein. Leiterplan als Excel-Kalender mit Kürzeln (wie der Papier-Kalender) oder pro Event, Gesamtplan.</p>
  <div class="btnrow">
    <a class="btn small" href="leaders.php">Leiter &amp; Team</a>
    <a class="btn ghost small" href="kalender.php">Kalender Excel (Import/Export)</a>
    <a class="btn ghost small" href="plan.php?export=1">Export Excel pro Event</a>
    <a class="btn ghost small" href="import.php?art=plan">Import Excel pro Event</a>
    <a class="btn ghost small" href="plan.php?druck=alle">Gesamtplan drucken</a>
  </div>
</section>

<section class="card stack">
  <div class="row between"><h2>Event-Vorlagen &amp; Kategorien</h2><span class="pill"><?= $nTpl ?> Vorlagen</span></div>
  <p class="note">Vorlagen füllen neue Events vor (Zeit, Ort, Treffpunkt, Material, Anmeldeschluss). Rennkategorien bestimmen die Kategorie der Kinder nach Jahrgang. Meldeformulare der Veranstalter füllt die App bei Rennen mit den angemeldeten Kindern.</p>
  <div class="btnrow">
    <a class="btn small" href="templates.php">Vorlagen &amp; Kategorien</a>
    <a class="btn ghost small" href="racecats.php">Rennkategorien (<?= $nRace ?>)</a>
    <a class="btn ghost small" href="meldeformulare.php">Meldeformulare (<?= count(race_forms()) ?>)</a>
  </div>
</section>

<section class="card stack">
  <div class="row between"><h2>Kommunikation</h2><span class="pill"><?= $nMsg ?> Vorlagen · <?= $nGroups ?> Gruppen</span></div>
  <p class="note">WhatsApp- und E-Mail-Vorlagen mit Platzhaltern (z.B. {titel}, {treffpunkt}) und Empfängergruppen (Eltern, Leiter, eigene Gruppen). Verwendet beim Event unter «Kommunikation».</p>
  <div class="btnrow">
    <a class="btn small" href="comms.php">WhatsApp-Vorlagen</a>
    <a class="btn ghost small" href="comms.php?kanal=email">E-Mail-Vorlagen</a>
    <a class="btn ghost small" href="comms.php?kanal=gruppen">Gruppen</a>
  </div>
</section>
<?php layout_foot();
