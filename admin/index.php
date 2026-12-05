<?php
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

$me = require_leader();
if (has_role($me, 'admin')) {
    // Der Admin hat keinen Reiter «Events»: Start ist die Saisonplanung
    redirect('saison.php');
}
$isHead = has_role($me, 'hauptleiter');
$pdo = db();

// Ansicht: Hauptleiter sehen hier nur Entwürfe (freigegebene Events liegen unter «Plan»),
// Leiter ihre eigenen Einsätze. ?alle=1 zeigt auch vergangene.
$mode = (string)($_GET['alle'] ?? '');
$showPast = $mode === '1';
$where = [];
if (!$showPast) $where[] = "e.date >= date('now', 'localtime')";
if ($isHead) {
    $where[] = "e.status = 'draft'";
} else {
    $where[] = "e.status <> 'draft'";
    // Leiter sehen nur Events, für die sie im Leiterplan eingetragen oder einer Gruppe zugeteilt sind
    $where[] = "(EXISTS (SELECT 1 FROM leader_availability a WHERE a.event_id = e.id AND a.leader_id = :me AND a.status = 'yes')
        OR EXISTS (SELECT 1 FROM group_leaders g WHERE g.event_id = e.id AND g.leader_id = :me))";
}
$sql = 'SELECT e.*,
    (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND r.status = \'in\') AS n_in,
    (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND r.status = \'out\') AS n_out,
    (SELECT COALESCE(SUM(seats), 0) FROM drivers d WHERE d.event_id = e.id) AS seats,
    (SELECT COUNT(*) FROM leader_availability a JOIN leaders l ON l.id = a.leader_id WHERE a.event_id = e.id AND a.status = \'yes\' AND l.role = \'leiter\') AS n_leaders,
    (SELECT GROUP_CONCAT(group_no) FROM group_leaders g WHERE g.event_id = e.id AND g.leader_id = :me) AS my_groups
  FROM events e ' . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY e.date' . ($showPast ? ' DESC' : '') . ', e.time_text';
$st = $pdo->prepare($sql);
$st->execute(['me' => $me['id']]);
$events = $st->fetchAll();
$templates = $isHead ? $pdo->query('SELECT id, name, category_id FROM event_templates ORDER BY sort, name')->fetchAll() : [];
// Vorlagen nach Kategorie gruppiert (Reihenfolge der Kategorien)
$tplByCat = [];
foreach ($templates as $t) $tplByCat[(int)$t['category_id']][] = $t;
$tplGroups = [];
foreach (categories() as $cid => $c) if (isset($tplByCat[$cid])) $tplGroups[$c['name']] = $tplByCat[$cid];
foreach ($tplByCat as $cid => $list) if (!isset(categories()[$cid])) $tplGroups['Ohne Kategorie'] = $list;

// Hauptleiter: nur die aktuelle Woche (Montag bis Sonntag). Ist sie leer, die Woche des nächsten Events.
$weekLabel = '';
$more = 0;
if (false) { // Hauptleiter: Wochenansicht ist jetzt unter «Plan»
    [$from, $to] = week_of(date('Y-m-d'));
    $inWeek = array_values(array_filter($events, fn($e) => $e['date'] <= $to));
    if (!$inWeek) {
        [$from, $to] = week_of($events[0]['date']);
        $inWeek = array_values(array_filter($events, fn($e) => $e['date'] <= $to));
    }
    $weekLabel = ($from <= date('Y-m-d') ? 'Diese Woche' : 'Nächste Woche mit Events') . ': ' . date('d.m.', strtotime($from)) . '–' . date('d.m.', strtotime($to));
    $more = count($events) - count($inWeek);
    $events = $inWeek;
}

$todos = $isHead ? head_todos() : [];
// Leiter: Hinweis auf neu freigegebene Events
$newEvents = leads($me) ? new_events_since_last_visit('leaders', (int)$me['id']) : [];
$openFeedback = $isHead ? (int)$pdo->query('SELECT COUNT(*) FROM kid_feedback WHERE done = 0')->fetchColumn() : 0;
layout_head($isHead ? 'Events' : 'Einsätze', admin_nav(), 'index.php');
?>
<div><p class="eyebrow"><?= e($config['site_name']) ?></p><h1><?= $isHead ? 'Events' : 'Meine Einsätze' ?></h1></div>

<?php new_events_popup($newEvents, 'plan.php'); ?>
<?php install_card(base_url() . '/admin/', true, false); ?>
<?php if (leads($me)) push_card(['csrf' => csrf_token()], true); // Push nur für Leiter und Eltern (Simon 05.12.) ?>
<?php if ($todos): ?>
<div class="card stack todo">
  <h3>Zu erledigen</h3>
  <?php foreach ($todos as $t): ?>
    <a class="todoitem <?= e($t['kind']) ?>" href="<?= e($t['href']) ?>"><span><b><?= e($t['event']['title']) ?></b> <span class="note"><?= fmt_date($t['event']['date']) ?></span><br><?= e($t['text']) ?></span><span aria-hidden="true">›</span></a>
  <?php endforeach ?>
</div>
<?php endif ?>
<?php if ($isHead): ?>
<details class="card" id="neu" <?= !$events || isset($_GET['neu']) ? 'open' : '' ?>>
  <summary class="row between"><h3>+ Neues Event</h3><span class="note">aus Vorlage oder leer</span></summary>
  <div class="stack">
    <?php foreach ($tplGroups as $cname => $list): ?>
    <div class="tplgroup"><p class="eyebrow"><?= e($cname) ?></p>
      <div class="seg"><?php foreach ($list as $t): ?><a class="segbtn" href="event_edit.php?vorlage=<?= (int)$t['id'] ?>"><?= e($t['name']) ?></a><?php endforeach ?></div></div>
    <?php endforeach ?>
    <div class="tplgroup"><p class="eyebrow">Ohne Vorgaben</p><div class="seg"><a class="segbtn" href="event_edit.php">Leer</a></div></div>
    <a class="btn ghost small" href="series.php">Mehrere Events auf einmal (Serie)</a>
    <p class="note">Neue Events sind zuerst ein Entwurf. Eltern und Leiter sehen sie erst nach dem Freigeben.</p>
  </div>
</details>
<?php if ($openFeedback): ?><p class="note"><a href="families.php"><?= $openFeedback ?> offene Rückmeldungen der Leiter</a> zu Kindern</p><?php endif ?>
<h2 class="month">Entwürfe<?= $events ? ' (' . count($events) . ')' : '' ?></h2>
<p class="note">Entwürfe sehen nur die Hauptleiter. Nach dem Freigeben findest du das Event unter <a href="plan.php">Plan</a>, dort sind auch Anmeldungen, Gruppen, Kommunikation und Abschluss. Wird es zurückgezogen, ist es wieder hier.</p>
<?php else: ?>
<p class="note">Hier siehst du die Events, für die du in <a href="plan.php">Meine Planung</a> eingetragen bist oder eine Gruppe leitest.</p>
<?php endif ?>

<?php foreach ($events as $ev): ?>
<article class="card">
  <div class="row between"><span class="date"><?= fmt_date($ev['date']) ?><?= $ev['time_text'] !== '' ? ' · ' . e($ev['time_text']) : '' ?></span>
    <span class="pill <?= e($ev['status']) ?>"><?= $ev['closed_at'] ? 'Abgeschlossen' : EVENT_STATUS[$ev['status']] ?></span></div>
  <div class="row between"><h2><a href="event.php?id=<?= (int)$ev['id'] ?>"><?= e($ev['title']) ?></a></h2>
    <span class="pill <?= e($ev['type']) ?>"><?= e(category_name($ev)) ?></span></div>
  <div class="row stats">
    <div><div class="count"><?= (int)$ev['n_in'] ?></div><div class="note">angemeldet</div></div>
    <div><div class="count"><?= (int)$ev['n_out'] ?></div><div class="note">abgemeldet</div></div>
    <div><div class="count"><?= (int)$ev['n_leaders'] ?></div><div class="note">Leiter dabei</div></div>
  </div>
  <?php if ($ev['my_groups']): ?><p>Du leitest <b>Gruppe <?= e(str_replace(',', ', ', $ev['my_groups'])) ?></b>.</p><?php endif ?>
  <?php if ($isHead && $ev['status'] === 'draft'): ?>
  <div class="row">
    <a class="btn ghost small" href="event_edit.php?id=<?= (int)$ev['id'] ?>">Bearbeiten</a>
    <form method="post" action="event.php?id=<?= (int)$ev['id'] ?>"><?= csrf_field() ?><input type="hidden" name="action" value="status"><button class="btn small" name="status" value="open">Freigeben</button></form>
    <a class="btn ghost small" href="event.php?id=<?= (int)$ev['id'] ?>">Öffnen</a>
  </div>
  <?php else: ?>
  <a class="btn ghost small" href="event.php?id=<?= (int)$ev['id'] ?>">Öffnen</a>
  <?php endif ?>
</article>
<?php endforeach ?>
<?php if (!$events): ?><div class="card"><p><?= $isHead
    ? 'Keine Entwürfe. Erstelle oben ein Event aus einer Vorlage oder mehrere Termine als <a href="series.php">Serie</a>.'
    : ($showPast ? 'Keine Einsätze gefunden.' : 'Im Moment bist du für keine kommenden Events eingetragen. Trag dich in <a href="plan.php">Meine Planung</a> ein.') ?></p></div><?php endif ?>

<?php if ($more): ?><a class="btn ghost" href="?alle=kommend">Alle kommenden Events zeigen (<?= $more ?> weitere)</a><?php endif ?>

<p class="note">
  <?php if ($mode !== ''): ?><a href="index.php"><?= $isHead ? 'Nur aktuelle Woche zeigen' : 'Nur kommende Einsätze zeigen' ?></a><?php endif ?>
  <?php if (!$showPast): ?><?= $mode !== '' ? ' · ' : '' ?><a href="?alle=1">Auch vergangene Events zeigen</a><?php endif ?>
</p>
<?php layout_foot();
