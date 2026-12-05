<?php
// Verfügbarkeits-Kalender für Leiter: an welchen Tagen kann ich leiten?
// Erreichbar über den persönlichen Link (?t=…) ohne Login, oder eingeloggt als Leiter.
// Die Hauptleiter sehen bei der Planung zuerst die Leiter, die an diesem Tag verfügbar sind.

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$pdo = db();
$token = (string)($_GET['t'] ?? '');
$leader = null;
if (preg_match('/^[a-f0-9]{32}$/', $token)) {
    $st = $pdo->prepare('SELECT * FROM leaders WHERE cal_token = ?');
    $st->execute([$token]);
    $leader = $st->fetch() ?: null;
}
$viaLogin = false;
$inAdmin = str_ends_with(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/admin');
if (!$leader && ($me = current_leader())) {
    if (!$inAdmin) {
        redirect('admin/verfuegbar.php');
    }
    $leader = $me;
    $viaLogin = true;
}
if (!$leader) {
    layout_head('Verfügbarkeit');
    echo '<div><p class="eyebrow">' . e($config['site_name']) . '</p><h1>Verfügbarkeit</h1></div><div class="card"><p>Dieser Link ist nicht gültig. Bitte einen Hauptleiter um einen neuen Link bitten oder <a href="admin/">einloggen</a>.</p></div>';
    layout_foot();
    exit;
}
$self = 'verfuegbar.php' . ($viaLogin ? '' : '?t=' . $token);
calendar_sync_once();

// Saison: Oktober bis April
$season = season_year();
$from = ($season - 1) . '-10-01';
$to = $season . '-04-30';

if (is_post()) {
    csrf_check();
    $shown = array_filter((array)($_POST['shown'] ?? []), fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d >= date('Y-m-d'));
    $yes = array_flip(array_filter((array)($_POST['days'] ?? []), 'is_string'));
    $pdo->beginTransaction();
    $del = $pdo->prepare('DELETE FROM leader_dates WHERE leader_id = ? AND date = ?');
    $ins = $pdo->prepare('INSERT OR IGNORE INTO leader_dates (leader_id, date) VALUES (?, ?)');
    $locked = locked_days((int)$leader['id']);
    foreach ($locked as $d => $_) $yes[$d] = 0; // fest eingeplante Tage bleiben (austragen nur per Anfrage)
    $had = $pdo->prepare('SELECT 1 FROM leader_dates WHERE leader_id = ? AND date = ?');
    $changed = [];
    foreach ($shown as $d) {
        $had->execute([$leader['id'], $d]);
        $was = (bool)$had->fetchColumn();
        $now = isset($yes[$d]);
        if ($was === $now) continue;
        $now ? $ins->execute([$leader['id'], $d]) : $del->execute([$leader['id'], $d]);
        $changed[$d] = $now;
    }
    // Leiterplan der Events an diesen Tagen nachführen
    foreach ($changed as $d => $now) sync_leader_day((int)$leader['id'], $d, $now);
    $pdo->commit();
    flash('Verfügbarkeit gespeichert. Danke!');
    redirect($self);
}

$st = $pdo->prepare('SELECT date FROM leader_dates WHERE leader_id = ? AND date BETWEEN ? AND ?');
$st->execute([$leader['id'], $from, $to]);
$mine = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
$st = $pdo->prepare("SELECT date, title, time_text FROM events WHERE status <> 'cancelled' AND date BETWEEN ? AND ? ORDER BY date, time_text");
$st->execute([$from, $to]);
$eventsBy = [];
foreach ($st as $ev) $eventsBy[$ev['date']][] = $ev;

$start = max(strtotime($from), strtotime(date('Y-m-01')));
$locked = locked_days((int)$leader['id']);
layout_head('Verfügbarkeit', $viaLogin ? admin_nav() : [], has_role($leader, 'hauptleiter') ? 'plan.php' : 'verfuegbar.php');
?>
<div><p class="eyebrow"><?= e($config['site_name']) ?> · <?= e($leader['name']) ?></p><h1><?= $viaLogin && leads($leader) ? 'Plan' : 'Wann kann ich leiten?' ?></h1></div>
<?php if ($viaLogin && leads($leader)) leader_plan_tabs('verfuegbar.php'); ?>
<div><?php if ($viaLogin && leads($leader)): ?><h2>Wann kann ich leiten?</h2><?php endif ?>
  <p class="note">Tippe alle Tage an, an denen du verfügbar bist (✕), dann unten speichern. Tage mit Training oder Rennen sind markiert. Du kannst jederzeit nachtragen oder ändern. Deine Tage werden automatisch in den Leiterplan der Events übernommen (bis zum Anmeldeschluss).</p></div>

<form method="post" class="stack"><?= csrf_field() ?>
<?php for ($m = $start; $m <= strtotime($to); $m = strtotime('+1 month', $m)):
    $first = strtotime(date('Y-m-01', $m));
    $days = (int)date('t', $first);
    $lead = ((int)date('N', $first)) - 1; ?>
  <div class="card cal">
    <h3><?= MONTHS[(int)date('n', $first)] ?> <?= date('Y', $first) ?></h3>
    <div class="calgrid">
      <?php foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $wd): ?><span class="calhead"><?= $wd ?></span><?php endforeach ?>
      <?php for ($i = 0; $i < $lead; $i++): ?><span></span><?php endfor ?>
      <?php for ($d = 1; $d <= $days; $d++):
          $date = date('Y-m-', $first) . sprintf('%02d', $d);
          $past = $date < date('Y-m-d');
          $evs = $eventsBy[$date] ?? [];
          $title = implode(', ', array_map(fn($x) => $x['title'] . ($x['time_text'] !== '' ? ' ' . $x['time_text'] : ''), $evs)); ?>
        <?php $lk = isset($locked[$date]); ?>
        <label class="calday<?= $evs ? ' hasev' : '' ?><?= $past ? ' past' : '' ?><?= $lk ? ' locked' : '' ?>" title="<?= e($title . ($lk ? ' · fest eingeplant' : '')) ?>">
          <?php if (!$past): ?><input type="hidden" name="shown[]" value="<?= $date ?>"><?php endif ?>
          <input type="checkbox" name="days[]" value="<?= $date ?>" <?= isset($mine[$date]) || $lk ? 'checked' : '' ?> <?= $past || $lk ? 'disabled' : '' ?> aria-label="<?= e(fmt_date($date) . ($title !== '' ? ': ' . $title : '')) ?>">
          <span class="num"><?= $d ?></span><span class="x" aria-hidden="true">✕</span>
        </label>
      <?php endfor ?>
    </div>
    <?php $monthEvents = array_filter($eventsBy, fn($k) => str_starts_with($k, date('Y-m-', $first)), ARRAY_FILTER_USE_KEY);
    if ($monthEvents): ?><p class="note"><?= implode(' · ', array_map(fn($d, $l) => (int)substr($d, 8) . '. ' . e($l[0]['title']) . (count($l) > 1 ? ' +' . (count($l) - 1) : ''), array_keys($monthEvents), $monthEvents)) ?></p><?php endif ?>
  </div>
<?php endfor ?>
  <?php if ($locked): ?><p class="note"><span class="lockdemo">🔒</span> = fest eingeplant (weniger als <?= workflow_settings()['lock_days'] ?> Tage vorher). Austragen nur unter <?= $viaLogin ? '<a href="plan.php">Termine</a>' : 'Termine' ?> mit «Abmeldung anfragen».</p><?php endif ?>
  <button class="btn sticky">Speichern</button>
</form>
<?php if (!$viaLogin): ?><p class="note">Tipp: Diesen Link speichern oder zum Home-Bildschirm hinzufügen. Er ist nur für dich, bitte nicht weitergeben.</p><?php endif ?>
<?php layout_foot();
