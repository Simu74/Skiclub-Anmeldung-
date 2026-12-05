<?php
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

$me = require_leader();
$isHead = has_role($me, 'hauptleiter');
$pdo = db();
$id = (int)($_GET['id'] ?? 0);

function get_event(int $id): array
{
    $st = db()->prepare('SELECT * FROM events WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: redirect('index.php');
}
$ev = get_event($id);
if (!$isHead && $ev['status'] === 'draft') {
    redirect('index.php');
}
// Verletzte Kinder gelten automatisch als abgemeldet
apply_injuries(null, $id);
$self = 'event.php?id=' . $id;

// Reiter in der Reihenfolge, wie sie gebraucht werden
$tabs = $isHead
    ? ['anmeldungen' => 'Anmeldungen', 'gruppen' => 'Gruppen', 'whatsapp' => 'Kommunikation', 'praesenz' => 'Präsenz', 'abschluss' => 'Abschluss', 'rueckmeldung' => 'Rückmeldungen']
    : ['praesenz' => 'Präsenz', 'rueckmeldung' => 'Rückmeldungen', 'gruppen' => 'Gruppen'];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : array_key_first($tabs);

// Rennmeldung als Excel: Formular des Veranstalters füllen (oder einfache Meldeliste)
if (isset($_GET['form']) && $isHead && is_race($ev)) {
    $pdo->prepare('UPDATE events SET race_form_id = ? WHERE id = ?')->execute([(int)$_GET['form'], $id]);
    if (!isset($_GET['meldung'])) redirect($self . '&tab=anmeldungen#meldung');
    $ev['race_form_id'] = (int)$_GET['form'];
}
$raceForm = fn() => $ev['race_form_id'] === null ? (int)(race_forms()[0]['id'] ?? 0) : (int)$ev['race_form_id'];
if (isset($_GET['meldung']) && $isHead && is_race($ev)) {
    try {
        [$tmp, $fname] = race_meldung_file($ev, $raceForm());
    } catch (Throwable $e) {
        flash('Die Meldung konnte nicht erstellt werden: ' . $e->getMessage());
        redirect($self . '&tab=anmeldungen#meldung');
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($fname));
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: private, no-store');
    readfile($tmp);
    unlink($tmp);
    exit;
}

// Aktionen und wer sie ausführen darf
$headOnly = ['send_meldung', 'send_email', 'remind_mail', 'status', 'info', 'regroup', 'move', 'leader', 'add_kid', 'remove_kid', 'upload', 'delete_file', 'feedback_done', 'delete', 'send_report', 'presence_push', 'close', 'reopen'];

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    $back = $self . '&tab=' . (isset($tabs[$_POST['tab'] ?? '']) ? $_POST['tab'] : array_key_first($tabs));
    if (in_array($a, $headOnly, true) && !$isHead) {
        http_response_code(403);
        exit('Dafür fehlt die Berechtigung.');
    }
    switch ($a) {
        case 'send_meldung':
            $to = clean_email((string)($_POST['to'] ?? ''));
            $subject = trim(mb_substr((string)($_POST['subject'] ?? ''), 0, 200));
            $body = trim(mb_substr((string)($_POST['body'] ?? ''), 0, 5000));
            $cc = !empty($_POST['cc_me']) && ($me['email'] ?? '') !== '' ? [$me['email']] : [];
            if (!is_race($ev) || $to === '' || $subject === '') {
                flash('Bitte die E-Mail-Adresse des Veranstalters und einen Betreff angeben.');
            } elseif (!race_entries($id)) {
                flash('Es ist noch niemand angemeldet.');
            } else {
                try {
                    [$tmp, $fname] = race_meldung_file($ev, $raceForm());
                    $ok = send_mail($to, $subject, $body, [[$fname, (string)file_get_contents($tmp), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']], $cc, (string)($me['email'] ?? ''));
                    unlink($tmp);
                } catch (Throwable $e) {
                    $ok = false;
                }
                if ($ok) {
                    $pdo->prepare('UPDATE events SET race_sent = ? WHERE id = ?')->execute([date('Y-m-d H:i') . '|' . $to . '|' . count(race_entries($id)) . '|' . $me['name'], $id]);
                    flash('Meldung an ' . $to . ' gesendet' . ($cc ? ', Kopie an dich.' : '.'));
                } else {
                    flash('Die E-Mail konnte nicht gesendet werden. Bitte die Datei herunterladen und selbst senden.');
                }
            }
            redirect($self . '&tab=anmeldungen#meldung');
        case 'remind_mail':
            // E-Mail-Erinnerung an Familien ohne Antwort: an den zuständigen Elternteil, sonst an alle mit E-Mail
            [$sent, $noMail] = send_reminder_mails($ev);
            flash("$sent Erinnerungen per E-Mail gesendet." . ($noMail ? " $noMail Familien ohne E-Mail: bitte per WhatsApp erinnern." : ''));
            break;
        case 'send_email':
            $to = email_list((string)($_POST['to'] ?? ''));
            foreach (msg_groups() as $mg) {
                if ((int)$mg['id'] === (int)($_POST['group_id'] ?? 0)) $to = array_merge($to, group_emails($mg));
            }
            $to = array_values(array_unique($to));
            $subject = trim(mb_substr((string)($_POST['subject'] ?? ''), 0, 200));
            $body = trim(mb_substr((string)($_POST['body'] ?? ''), 0, 20000));
            if (!$to || $subject === '' || $body === '') {
                flash('Bitte Empfänger, Betreff und Text angeben.');
                break;
            }
            $n = 0;
            foreach ($to as $m) if (send_mail($m, $subject, $body)) $n++;
            flash($n === count($to) ? "E-Mail an $n Empfänger gesendet." : "Gesendet: $n von " . count($to) . '. Die anderen E-Mails konnten nicht gesendet werden.');
            break;
        case 'presence_push':
            $only = (int)($_POST['leader_id'] ?? 0);
            $n = send_presence_push($ev, $only ?: null);
            flash($n ? "Erinnerung an $n " . ($n === 1 ? 'Gerät' : 'Geräte') . ' gesendet.' : 'Keine Mitteilung gesendet: Die Leiter haben auf dem Handy keine Mitteilungen eingeschaltet. Bitte per WhatsApp erinnern.');
            break;
        case 'send_report':
            if (!email_list(workflow_settings()['report_emails'])) {
                flash('Zuerst unter «Einstellungen» die E-Mail-Adresse für die Präsenzliste eintragen.');
                break;
            }
            $n = send_presence_report($ev);
            flash($n ? "Präsenzliste an $n Empfänger gesendet." : 'Die E-Mail konnte nicht gesendet werden.');
            break;
        case 'close':
            $pdo->prepare("UPDATE events SET closed_at = datetime('now', 'localtime') WHERE id = ?")->execute([$id]);
            flash('Event abgeschlossen.');
            break;
        case 'reopen':
            $pdo->prepare('UPDATE events SET closed_at = NULL WHERE id = ?')->execute([$id]);
            flash('Abschluss aufgehoben.');
            break;
        case 'status':
            $s = $_POST['status'] ?? '';
            if (isset(EVENT_STATUS[$s])) {
                $info = $s === 'cancelled' && $ev['info'] === '' ? 'Abgesagt.' : $ev['info'];
                $pdo->prepare('UPDATE events SET status = ?, info = ? WHERE id = ?')->execute([$s, $info, $id]);
                if ($s === 'open') publish_event($id);
                flash(['open' => 'Freigegeben. Eltern und Leiter sehen das Event jetzt. Die Einladung für WhatsApp ist bereit.', 'cancelled' => 'Abgesagt. Die Vorlage «Absage» ist bereit.',
                    'draft' => 'Zurückgezogen. Eltern sehen das Event nicht mehr, Sie können es jetzt bearbeiten.'][$s]);
                if ($s === 'draft') $back = 'event_edit.php?id=' . $id;
                if ($s === 'cancelled') $back = $self . '&tab=whatsapp&vorlage=absage';
                if ($s === 'open') $back = $self . '&tab=whatsapp&vorlage=einladung';
            }
            break;
        case 'info':
            $pdo->prepare('UPDATE events SET info = ? WHERE id = ?')->execute([trim((string)$_POST['info']), $id]);
            flash('Info gespeichert.');
            break;
        case 'regroup':
            regroup_event($id, max(1, min(10, (int)($_POST['n'] ?? 1))));
            flash('Gruppen neu eingeteilt.');
            break;
        case 'move':
            $g = max(1, min((int)$ev['group_count'], (int)$_POST['group_no']));
            $pdo->prepare('INSERT OR REPLACE INTO assignments (event_id, kid_id, group_no) VALUES (?, ?, ?)')
                ->execute([$id, (int)$_POST['kid_id'], $g]);
            flash('Verschoben.');
            break;
        case 'leader':
            $lid = (int)$_POST['leader_id'] ?: null;
            if ($lid && ($other = leader_busy($id, $lid))) {
                flash('Geht nicht: zur selben Zeit schon eingeteilt für «' . $other['title'] . '».');
                break;
            }
            $prev = $pdo->prepare('SELECT leader_id FROM group_leaders WHERE event_id = ? AND group_no = ?');
            $prev->execute([$id, (int)$_POST['group_no']]);
            $prevLid = (int)$prev->fetchColumn();
            $pdo->prepare('INSERT OR REPLACE INTO group_leaders (event_id, group_no, leader_id) VALUES (?, ?, ?)')
                ->execute([$id, (int)$_POST['group_no'], $lid]);
            // Push an den Leiter, sobald er für eine Gruppe eingeplant ist (nur bei freigegebenen Events)
            if ($lid && $lid !== $prevLid && $ev['status'] === 'open') push_leader_group($id, $lid);
            flash('Leiter zugewiesen.');
            break;
        case 'add_kid':
            $add = $pdo->prepare("INSERT INTO registrations (event_id, kid_id, status, note, by_at) VALUES (?, ?, 'in', 'durch Leitung', datetime('now', 'localtime'))
                ON CONFLICT(event_id, kid_id) DO UPDATE SET status = 'in', reason = '', updated_at = datetime('now'),
                  by_parent_id = NULL, by_at = datetime('now', 'localtime')");
            $ids = array_unique(array_filter(array_map('intval', (array)($_POST['kid_ids'] ?? []))));
            foreach ($ids as $kid) {
                $add->execute([$id, $kid]);
            }
            flash($ids ? (count($ids) === 1 ? 'Kind angemeldet.' : count($ids) . ' Kinder angemeldet.') : 'Bitte mindestens ein Kind wählen.');
            break;
        case 'remove_kid':
            $pdo->prepare("UPDATE registrations SET status = 'out', reason = 'durch Leitung', updated_at = datetime('now'), by_parent_id = NULL, by_at = datetime('now', 'localtime') WHERE event_id = ? AND kid_id = ?")
                ->execute([$id, (int)$_POST['kid_id']]);
            flash('Kind abgemeldet.');
            break;
        case 'presence':
            $here = array_map('intval', (array)($_POST['here'] ?? []));
            // Nur die Kinder speichern, die auf dem Formular standen (Leiter sehen nur ihre Gruppe)
            $shown = array_map('intval', (array)($_POST['shown'] ?? []));
            $pdo->beginTransaction();
            $set = $pdo->prepare('UPDATE registrations SET attended = ? WHERE event_id = ? AND kid_id = ?');
            foreach (registered_kids($id) as $k) {
                if (!in_array((int)$k['id'], $shown, true)) continue;
                $set->execute([in_array((int)$k['id'], $here, true) ? 1 : 0, $id, $k['id']]);
            }
            $pdo->prepare('UPDATE events SET attendance_taken = 1 WHERE id = ?')->execute([$id]);
            $pdo->commit();
            flash('Präsenz gespeichert: ' . count($here) . ' Kinder da.');
            break;
        case 'feedback':
            $kind = array_key_exists($_POST['kind'] ?? '', FEEDBACK_KINDS) ? $_POST['kind'] : 'note';
            $skill = $kind === 'skill' ? skill_clamp((int)($_POST['skill'] ?? 1)) : null;
            $text = trim(mb_substr((string)($_POST['text'] ?? ''), 0, 1000));
            if ($kind !== 'skill' && $text === '') {
                flash('Bitte einen Text eingeben.');
                break;
            }
            $pdo->prepare('INSERT INTO kid_feedback (kid_id, event_id, leader_id, kind, skill, text) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([(int)$_POST['kid_id'], $id, $me['id'], $kind, $skill, $text]);
            flash('Rückmeldung gespeichert. Die Hauptleiter sehen sie bei der Familie.');
            break;
        case 'feedback_done':
            $pdo->prepare('UPDATE kid_feedback SET done = 1 WHERE id = ?')->execute([(int)$_POST['feedback_id']]);
            flash('Als erledigt markiert.');
            break;
        case 'upload':
            flash(store_upload($id, $_FILES['file'] ?? null));
            break;
        case 'delete_file':
            $st = $pdo->prepare('SELECT * FROM event_files WHERE id = ? AND event_id = ?');
            $st->execute([(int)$_POST['file_id'], $id]);
            if ($f = $st->fetch()) {
                @unlink(upload_dir() . '/' . $f['stored_name']);
                $pdo->prepare('DELETE FROM event_files WHERE id = ?')->execute([$f['id']]);
                flash('Anhang gelöscht.');
            }
            break;
        case 'delete':
            if (!empty($_POST['confirm'])) {
                foreach (event_files($id) as $f) {
                    @unlink(upload_dir() . '/' . $f['stored_name']);
                }
                $pdo->prepare('DELETE FROM events WHERE id = ?')->execute([$id]);
                flash('Event gelöscht.');
                redirect('index.php');
            }
            flash('Zum Löschen bitte das Häkchen setzen.');
            break;
    }
    redirect($back);
}

$kidsIn = registered_kids($id);
$st = $pdo->prepare("SELECT k.*, f.name AS family_name, r.reason FROM registrations r JOIN kids k ON k.id = r.kid_id
    JOIN families f ON f.id = k.family_id WHERE r.event_id = ? AND r.status = 'out' ORDER BY f.name");
$st->execute([$id]);
$kidsOut = $st->fetchAll();
$st = $pdo->prepare("SELECT d.seats, d.note, f.name, COALESCE(p.name, '') AS parent_name FROM drivers d JOIN families f ON f.id = d.family_id
    LEFT JOIN parents p ON p.id = d.parent_id WHERE d.event_id = ?");
$st->execute([$id]);
$drivers = $st->fetchAll();
$silent = silent_families($id);
$parentsBy = parents_by_family();
$leaders = $pdo->query("SELECT id, name, phone FROM leaders WHERE role = 'leiter' ORDER BY name")->fetchAll();
$leaderById = array_column($leaders, null, 'id');
$st = $pdo->prepare('SELECT note, k.first_name FROM registrations r JOIN kids k ON k.id = r.kid_id WHERE r.event_id = ? AND r.status = \'in\' AND note <> \'\'');
$st->execute([$id]);
$notes = $st->fetchAll();
$st = $pdo->prepare("SELECT a.*, l.name FROM leader_availability a JOIN leaders l ON l.id = a.leader_id WHERE a.event_id = ? AND l.role = 'leiter' ORDER BY a.status DESC, l.name");
$st->execute([$id]);
$availability = $st->fetchAll();
$avail = array_column($availability, null, 'leader_id');
// Bei der Gruppeneinteilung nur Leiter zeigen, die verfügbar sind (Kalender oder Leiterplan); ?alle_leiter=1 zeigt alle
calendar_sync_once();
$calAvail = available_leaders($ev['date']);
$allLeaders = !empty($_GET['alle_leiter']);
$files = event_files($id);
$groups = event_groups($ev);
$myGroups = array_keys(array_filter($groups, fn($g) => (int)$g['leader_id'] === (int)$me['id']));

// Hauptleiter: Entwürfe gehören zu «Events», freigegebene/abgesagte Events zu «Plan»
$home = $isHead && $ev['status'] !== 'draft' ? ['plan.php#e' . $id, 'Plan', 'plan.php'] : ['index.php', $isHead ? 'Events' : 'Einsätze', 'index.php'];
layout_head($ev['title'], admin_nav(), $home[2]);
?>
<div><p class="eyebrow"><a href="<?= e($home[0]) ?>"><?= $home[1] ?></a> · <?= e(category_name($ev)) ?></p>
  <h1><?= e($ev['title']) ?></h1>
  <p class="date"><?= fmt_date($ev['date']) ?><?= $ev['time_text'] !== '' ? ' · ' . e($ev['time_text']) : '' ?> · Anmeldeschluss <?= fmt_deadline($ev['deadline']) ?></p></div>

<?php if ($isHead): ?>
<div class="card">
  <div class="row between"><span class="pill <?= e($ev['status']) ?>"><?= EVENT_STATUS[$ev['status']] ?></span><a class="note" href="event_edit.php?id=<?= $id ?>">Bearbeiten</a></div>
  <form method="post" class="btnrow"><?= csrf_field() ?><input type="hidden" name="action" value="status">
    <?php if ($ev['status'] !== 'open'): ?><button class="btn small" name="status" value="open">Freigeben</button><?php endif ?>
    <?php if ($ev['status'] === 'open'): ?><button class="btn small red" name="status" value="cancelled">Absagen</button><?php endif ?>
    <?php if ($ev['status'] !== 'draft'): ?><button class="btn ghost small" name="status" value="draft">Zurückziehen &amp; bearbeiten</button><?php endif ?>
  </form>
  <?php if ($ev['info'] !== ''): ?><p class="note">💬 Kurzinfo für Eltern: <b><?= e($ev['info']) ?></b></p><?php endif ?>
</div>
<?php endif ?>

<?php $hasInfos = $ev['place'] !== '' || $ev['meeting'] !== '' || $ev['material'] !== '' || $ev['details'] !== '' || $files;
if ($hasInfos || $isHead): ?>
<details class="card"<?= $isHead ? '' : ' open' ?>><summary><b><?= $isHead ? 'Kurzinfo, Infos &amp; Anhänge' : 'Infos &amp; Anhänge' ?></b><?= $isHead && $files ? ' <span class="note">(📎 ' . count($files) . ')</span>' : '' ?></summary>
  <div class="stack">
    <?php if ($isHead): ?>
    <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="info">
      <label for="info">Kurzinfo für Eltern <span class="note">(oben auf der Eltern-Seite)</span></label>
      <div class="row nowrap"><input type="text" id="info" name="info" value="<?= e($ev['info']) ?>" placeholder="z.B. Findet statt. Indoor wegen Regen."><button class="btn ghost small">Speichern</button></div>
    </form>
    <?php endif ?>
    <?php if ($hasInfos): ?>
    <dl class="meta">
      <?php if ($ev['place'] !== ''): ?><dt>Ort</dt><dd><?= e($ev['place']) ?></dd><?php endif ?>
      <?php if ($ev['meeting'] !== ''): ?><dt>Treffpunkt</dt><dd><?= e($ev['meeting']) ?></dd><?php endif ?>
      <?php if ($ev['pickup'] !== ''): ?><dt>Ende</dt><dd><?= e($ev['pickup']) ?></dd><?php endif ?>
      <?php if ($ev['material'] !== ''): ?><dt>Mitnehmen</dt><dd><?= e($ev['material']) ?></dd><?php endif ?>
    </dl>
    <?php if ($ev['details'] !== ''): ?><?= format_text($ev['details']) ?><?php endif ?>
    <?php endif ?>
    <?php foreach ($files as $f): ?>
      <div class="row between nowrap"><a class="file" href="../download.php?id=<?= (int)$f['id'] ?>" target="_blank" rel="noopener">📎 <?= e($f['orig_name']) ?></a>
        <span class="note"><?= fmt_size((int)$f['size']) ?></span>
        <?php if ($isHead): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_file"><input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>"><button class="linkbtn" aria-label="<?= e($f['orig_name']) ?> löschen">löschen</button></form><?php endif ?></div>
    <?php endforeach ?>
    <?php if ($isHead): ?>
      <form method="post" enctype="multipart/form-data" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="upload">
        <label for="file" class="sr">Anhang</label>
        <input type="file" id="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx" required class="grow">
        <button class="btn ghost small">Hochladen</button></form>
      <p class="note">Anhang z.B. Ausschreibung als PDF, Bilder, Word oder Excel, max. 10 MB. Eltern sehen Anhänge, sobald das Event freigegeben ist.</p>
    <?php endif ?>
  </div>
</details>
<?php endif ?>

<?php if (!$isHead && $myGroups): ?><div class="card"><p>Du leitest <b>Gruppe <?= implode(", ", $myGroups) ?></b>.</p></div><?php endif ?>

<div class="seg" role="tablist">
  <?php foreach ($tabs as $k => $v): ?><a class="segbtn" href="<?= $self ?>&tab=<?= $k ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= e($v) ?><?= $k === 'anmeldungen' ? ' (' . count($kidsIn) . ')' : '' ?></a><?php endforeach ?>
</div>

<?php if ($tab === 'anmeldungen'): ?>
  <?php if ($isHead && is_race($ev)):
      $forms = race_forms();
      $entries = race_entries($id);
      $missing = array_filter($entries, fn($k) => trim($k['swiss_ski_nr']) === '' || $k['gender'] === '');
      $selForm = $ev['race_form_id'] === null ? (int)($forms[0]['id'] ?? 0) : (int)$ev['race_form_id'];
      $finfo = $selForm && is_file(race_form_file($selForm)) ? race_form_analyze(race_form_file($selForm)) : null; ?>
  <div class="card stack" id="meldung">
    <h3>📋 Meldung an den Veranstalter</h3>
    <p class="note">Excel-Datei mit allen <?= count($entries) ?> angemeldeten Kindern (Swiss-Ski-Nummer, Name, Vorname, Jahrgang, Geschlecht, Klub)<?= $forms ? ', im Formular des Veranstalters' : '' ?>.</p>
    <?php if ($missing): ?>
      <p class="warnline">Bei <?= count($missing) ?> <?= count($missing) === 1 ? 'Kind fehlt' : 'Kindern fehlen' ?> Swiss-Ski-Nummer oder Geschlecht: <?= e(implode(', ', array_map(fn($k) => $k['first_name'] . ' ' . $k['family_name'], $missing))) ?>.
        <?php if (has_role($me, 'admin')): ?><a href="families.php">Bei den Familien ergänzen</a><?php else: ?>Der Admin ergänzt sie bei den Familien.<?php endif ?></p>
    <?php endif ?>
    <?php if ($forms): ?>
    <form method="get" class="stack"><input type="hidden" name="id" value="<?= $id ?>">
      <label for="rf">Meldeformular</label>
      <select id="rf" name="form" data-autosubmit><?php foreach ($forms as $f): ?><option value="<?= (int)$f['id'] ?>" <?= $selForm === (int)$f['id'] ? 'selected' : '' ?>><?= e($f['name']) ?></option><?php endforeach ?><option value="0" <?= $selForm === 0 ? 'selected' : '' ?>>Einfache Meldeliste (ohne Formular)</option></select>
      <noscript><button class="btn ghost small">Wählen</button></noscript>
    </form>
    <?php endif ?>
    <?php if ($finfo && $finfo['ok'] && count($entries) > count($finfo['rows'])): ?><p class="warnline">Im Formular hat es nur <?= count($finfo['rows']) ?> Zeilen. Die restlichen Kinder bitte von Hand nachtragen.</p><?php endif ?>
    <?php if ($ev['race_sent'] !== ''): [$sAt, $sTo, $sN, $sBy] = array_pad(explode('|', $ev['race_sent']), 4, ''); ?>
      <p class="okline">✓ Gesendet am <?= e(date('d.m.Y, H:i', strtotime($sAt))) ?> an <?= e($sTo) ?> (<?= (int)$sN ?> Kinder, von <?= e($sBy) ?>)</p>
    <?php endif ?>
    <?php if ($entries):
        $dl = $self . '&meldung=1';
        [$mSubj, $mBody] = race_meldung_text($ev, $me, count($entries));
        $to = $finfo && $finfo['ok'] ? $finfo['email'] : ''; ?>
    <details class="sheet meldmail"<?= $ev['race_sent'] === '' ? ' open' : '' ?>><summary class="btn">✉️ Per E-Mail senden</summary>
      <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="send_meldung">
        <p class="eyebrow">✉️ E-Mail mit der Meldung als Anhang</p>
        <label for="mto">An</label><input type="email" id="mto" name="to" value="<?= e($to) ?>" placeholder="E-Mail des Veranstalters" required>
        <?php if (($me['email'] ?? '') !== ''): ?>
          <label class="switch"><span>Kopie an mich <span class="note">(<?= e($me['email']) ?>, Antworten kommen auch zu dir)</span></span><input type="checkbox" name="cc_me" value="1" checked></label>
        <?php else: ?><p class="note">Tipp: Trag unter <a href="settings.php#konto">Einstellungen › Mein Konto</a> deine E-Mail ein, dann bekommst du eine Kopie.</p><?php endif ?>
        <label for="msub">Betreff</label><input type="text" id="msub" name="subject" value="<?= e($mSubj) ?>" required>
        <label for="mbody">Text</label><textarea id="mbody" name="body" rows="8"><?= e($mBody) ?></textarea>
        <p class="note">📎 Anhang: <a href="<?= e($dl) ?>"><?= e(race_form_filename($ev)) ?></a> (<?= count($entries) ?> Kinder)</p>
        <button class="btn">Meldung jetzt senden</button>
      </form>
    </details>
    <div class="btnrow">
      <button type="button" class="btn ghost" hidden data-share-file="<?= e($dl) ?>" data-share-name="<?= e(race_form_filename($ev)) ?>" data-share-title="<?= e($mSubj) ?>" data-share-text="<?= e($mBody) ?>">📤 Mit Mail-App teilen</button>
      <a class="btn ghost" href="<?= e($dl) ?>">📥 Excel herunterladen</a>
    </div>
    <?php else: ?><p class="note">Sobald Kinder angemeldet sind, kannst du die Meldung hier senden.</p><?php endif ?>
    <?php if (!$forms): ?><p class="note"><?= has_role($me, 'admin') ? 'Tipp: Unter <a href="meldeformulare.php">Meldeformulare</a> kannst du das Excel-Formular des Veranstalters hochladen. Dann wird es direkt ausgefüllt.' : 'Hat der Veranstalter ein eigenes Excel-Formular? Der Admin kann es unter «Saisonplanung» hochladen, dann wird es direkt ausgefüllt.' ?></p><?php endif ?>
  </div>
  <?php endif ?>
  <div class="card">
    <h3>Angemeldet: <?= count($kidsIn) ?> Kinder</h3>
    <?php foreach ($kidsIn as $k): ?>
      <div class="gkid"><span class="piste p-<?= piste((int)$k['skill']) ?>"></span>
        <span class="nm"><b><?= e($k['first_name']) ?> <?= e($k['family_name']) ?></b> <span class="note"><?= (int)$k['birth_year'] ?><?= is_race($ev) ? ' · ' . e(race_category((int)$k['birth_year'])) . ($k['swiss_ski_nr'] !== '' ? ' · Swiss-Ski ' . e($k['swiss_ski_nr']) : '') : '' ?></span>
          <?php if ($k['health'] !== ''): ?><br><span class="health">⚕︎ <?= e($k['health']) ?></span><?php endif ?>
          <?php if ($k['emergency_phone'] !== ''): ?><br><span class="note">Notfall: <?= e($k['emergency_phone']) ?></span><?php endif ?></span>
        <?php if ($isHead): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remove_kid"><input type="hidden" name="kid_id" value="<?= (int)$k['id'] ?>">
          <button class="linkbtn" aria-label="<?= e($k['first_name']) ?> abmelden">abmelden</button></form>
        <?php endif ?>
      </div>
    <?php endforeach ?>
    <?php
    if ($isHead):
        $allKids = $pdo->prepare("SELECT k.id, k.first_name, k.skill, k.injured, k.injured_until, f.name FROM kids k JOIN families f ON f.id = k.family_id WHERE k.active = 1
            AND k.id NOT IN (SELECT kid_id FROM registrations WHERE event_id = ? AND status = 'in') ORDER BY k.first_name");
        $allKids->execute([$id]);
        $others = $allKids->fetchAll();
        if ($others): ?>
    <details class="sheet"><summary class="btn ghost small">+ Kinder anmelden</summary>
    <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="add_kid">
      <p class="note">Mehrere Kinder antippen, dann unten «Anmelden».</p>
      <input type="search" placeholder="Kind oder Familie suchen …" aria-label="Kind suchen" data-filter=".addkid">
      <div class="kidpick">
      <?php foreach ($others as $o): ?>
        <label class="kid addkid" data-search="<?= e(mb_strtolower($o['first_name'] . ' ' . $o['name'])) ?>"><input type="checkbox" name="kid_ids[]" value="<?= (int)$o['id'] ?>">
          <span class="piste p-<?= piste((int)$o['skill']) ?>"></span><span class="nm"><?= e($o['first_name'] . ' ' . $o['name']) ?><?php if (kid_injured($o, $ev['date'])): ?> <span class="pill injured"><?= e(injured_label($o)) ?></span><?php endif ?></span></label>
      <?php endforeach ?>
      </div>
      <button class="btn" data-count-label="Anmelden" data-count-name="kid_ids[]" data-count-empty="Kinder antippen">Anmelden</button></form>
    </details>
    <?php endif; endif ?>
  </div>
  <?php if ($notes): ?><div class="card"><h3>Bemerkungen der Eltern</h3>
    <?php foreach ($notes as $n): ?><p><b><?= e($n['first_name']) ?>:</b> <?= e($n['note']) ?></p><?php endforeach ?></div><?php endif ?>
  <div class="card"><h3>Abgemeldet: <?= count($kidsOut) ?></h3>
    <?php foreach ($kidsOut as $k): ?><p><?= e($k['first_name'] . ' ' . $k['family_name']) ?> <span class="note">· <?= e($k['reason']) ?></span></p><?php endforeach ?></div>
  <div class="card"><h3>Fahrgelegenheiten: <?= array_sum(array_column($drivers, 'seats')) ?> Plätze</h3>
    <?php foreach ($drivers as $d): ?><p>Familie <?= e($d['name']) ?><?= $d['parent_name'] !== '' ? ' (' . e($d['parent_name']) . ')' : '' ?> · <?= (int)$d['seats'] ?> Plätze<?= $d['note'] !== '' ? '<br><span class="note">' . e($d['note']) . '</span>' : '' ?></p><?php endforeach ?></div>
  <?php if ($isHead): ?>
  <div class="card"><h3>Noch keine Antwort: <?= count($silent) ?> Familien</h3>
    <?php foreach ($silent as $f):
        // Erinnerung an den Elternteil, der diese Woche zuständig ist, sonst an den ersten mit Handy
        $fp = $parentsBy[$f['id']] ?? [];
        $duty = duty_parent((int)$f['id'], $ev['date']);
        $p = first_phone($fp, $duty); ?><p class="row between"><span>Familie <?= e($f['name']) ?><?php if ($duty && isset(array_column($fp, null, 'id')[$duty])): ?><br><span class="note">zuständig: <?= e(parent_name(array_column($fp, null, 'id')[$duty], $f['name'])) ?></span><?php endif ?></span>
      <?php if ($p): ?><a class="linkbtn" target="_blank" rel="noopener" href="<?= e(wa_link('Hallo ' . parent_name($p, $f['name']) . ", denkt ihr an die Anmeldung für «{$ev['title']}» am " . fmt_date($ev['date']) . "? Bis " . fmt_deadline($ev['deadline']) . ":\n" . parent_link($p), $p['phone'])) ?>">per WhatsApp erinnern</a><?php endif ?></p>
    <?php endforeach ?>
    <?php if ($silent): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remind_mail"><input type="hidden" name="tab" value="anmeldungen">
      <button class="btn ghost small">Alle per E-Mail erinnern</button>
      <p class="note">Geht an den Elternteil, der in dieser Woche zuständig ist, sonst an alle Elternteile mit E-Mail.</p></form>
    <?php endif ?></div>
  <?php endif ?>

<?php elseif ($tab === 'praesenz'):
    // Leiter mit eigener Gruppe sehen nur ihre Kinder
    $presGroups = $groups ?: [0 => ['kids' => $kidsIn, 'leader_id' => null]];
    $ownOnly = !$isHead && $myGroups;
    if ($ownOnly) $presGroups = array_intersect_key($groups, array_flip($myGroups));
    $presKids = [];
    foreach ($presGroups as $pg) $presKids = array_merge($presKids, $pg['kids']); ?>
  <form method="post" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="presence"><input type="hidden" name="tab" value="praesenz">
    <h3><?= $ownOnly ? 'Wer war da? Meine Gruppe' : 'Wer war da?' ?></h3>
    <p class="note"><?= $ev['attendance_taken'] ? 'Präsenz ist erfasst und zählt für die Statistik.' : 'Noch nicht erfasst. Alle Angemeldeten sind vorgewählt, bitte fehlende Kinder abwählen.' ?>
      <?= $isHead ? 'Kam ein Kind ohne Anmeldung, zuerst unter «Anmeldungen» hinzufügen.' : 'Kam ein Kind ohne Anmeldung, bitte einem Hauptleiter melden.' ?></p>
    <?php if (!$isHead && !$myGroups && $groups): ?><p class="note">Du bist noch keiner Gruppe zugeteilt, darum siehst du alle Kinder.</p><?php endif ?>
    <?php foreach ($presGroups as $g => $grp): ?>
      <?php if ($g): ?><p class="eyebrow">Gruppe <?= $g ?><?= isset($leaderById[$grp['leader_id']]) ? ' · ' . e($leaderById[$grp['leader_id']]['name']) : '' ?></p><?php endif ?>
      <?php foreach ($grp['kids'] as $k): $here = $k['attended'] === null ? true : (bool)$k['attended']; ?>
        <input type="hidden" name="shown[]" value="<?= (int)$k['id'] ?>">
        <label class="kid"><input type="checkbox" name="here[]" value="<?= (int)$k['id'] ?>" <?= $here ? 'checked' : '' ?>>
          <span class="piste p-<?= piste((int)$k['skill']) ?>"></span>
          <span class="nm"><?= e($k['first_name'] . ' ' . $k['family_name']) ?></span></label>
      <?php endforeach ?>
    <?php endforeach ?>
    <?php if ($presKids): ?><button class="btn">Präsenz speichern</button><?php else: ?><p>Keine Anmeldungen.</p><?php endif ?>
  </form>

<?php elseif ($tab === 'gruppen'):
    $n = (int)$ev['group_count'] ?: suggested_group_count(count($kidsIn)); ?>
  <?php if ($isHead): ?>
  <form method="post" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="regroup"><input type="hidden" name="tab" value="gruppen">
    <p><b><?= count($kidsIn) ?> Kinder</b><?= $groups ? ' in <b>' . count($groups) . '</b> Gruppen' : '' ?>.
      <span class="note">Die Einteilung sortiert nach Stufe und macht die Gruppen gleich gross. Danach können Sie Kinder verschieben.</span></p>
    <div class="row nowrap"><label for="n">Anzahl Gruppen</label>
      <select id="n" name="n"><?php for ($i = 1; $i <= 10; $i++): ?><option <?= $i === $n ? 'selected' : '' ?>><?= $i ?></option><?php endfor ?></select>
      <button class="btn small"><?= $groups ? 'Neu einteilen' : 'Automatisch einteilen' ?></button></div>
    <?php if ($groups): ?><p class="note">Achtung: «Neu einteilen» überschreibt Ihre Verschiebungen.</p><?php endif ?>
  </form>
  <div class="card"><div class="row between"><h3>Leiterplanung</h3><a class="note" href="plan.php#e<?= (int)$ev['id'] ?>">ergänzen</a></div>
    <?php foreach ($availability as $av): ?><p><?= $av['status'] === 'yes' ? '✓' : '✗' ?> <b><?= e($av['name']) ?></b> <span class="note"><?= $av['status'] === 'yes' ? 'eingetragen' : 'kann nicht' ?><?= $av['note'] !== '' ? ' · ' . e($av['note']) : '' ?></span></p><?php endforeach ?>
    <?php if (!$availability): ?><p class="note">Noch niemand im Leiterplan eingetragen.</p><?php endif ?>
  </div>
  <?php elseif (!$groups): ?>
  <div class="card"><p>Die Gruppen sind noch nicht eingeteilt.</p></div>
  <?php endif ?>
  <?php if ($isHead && $groups): ?><p class="note"><?= $allLeaders ? 'Alle Leiter werden angezeigt. <a href="' . $self . '&amp;tab=gruppen">Nur verfügbare</a>' : 'Zur Auswahl stehen die Leiter, die eingetragen oder laut Kalender verfügbar sind. <a href="' . $self . '&amp;tab=gruppen&amp;alle_leiter=1">Alle Leiter zeigen</a>' ?></p><?php endif ?>
  <?php foreach ($groups as $g => $grp): $p = piste((int)round(group_avg_skill($grp))); ?>
  <article class="card group g-<?= $p ?>">
    <div class="row between"><h3>Gruppe <?= $g ?></h3><span class="pill"><?= count($grp['kids']) ?> Kinder</span></div>
    <?php if ($isHead): ?>
    <form method="post" class="row nowrap"><?= csrf_field() ?><input type="hidden" name="action" value="leader"><input type="hidden" name="tab" value="gruppen"><input type="hidden" name="group_no" value="<?= $g ?>">
      <label for="ld-<?= $g ?>" class="note">Leiter</label>
      <select id="ld-<?= $g ?>" name="leader_id" data-autosubmit><option value="0">– wählen –</option>
        <?php foreach ($leaders as $l): $s = $avail[$l['id']]['status'] ?? '';
            if (!$allLeaders && $s !== 'yes' && !isset($calAvail[$l['id']]) && (int)$grp['leader_id'] !== (int)$l['id']) continue; ?><option value="<?= (int)$l['id'] ?>" <?= (int)$grp['leader_id'] === (int)$l['id'] ? 'selected' : '' ?>><?= $s === 'yes' ? '✓ ' : ($s === 'no' ? '✗ ' : '') ?><?= e($l['name']) ?></option><?php endforeach ?></select>
      <noscript><button class="btn ghost small">OK</button></noscript></form>
    <?php else: ?>
      <p class="note">Leiter: <b><?= e($leaderById[$grp['leader_id']]['name'] ?? 'noch offen') ?></b></p>
    <?php endif ?>
    <?php foreach ($grp['kids'] as $k): ?>
      <form method="post" class="gkid"><?= csrf_field() ?><input type="hidden" name="action" value="move"><input type="hidden" name="tab" value="gruppen"><input type="hidden" name="kid_id" value="<?= (int)$k['id'] ?>">
        <span class="piste p-<?= piste((int)$k['skill']) ?>" title="<?= e(skill_name($k['skill'])) ?>"></span>
        <span class="nm"><?= e(initial_name($k)) ?> <span class="note"><?= (int)$k['birth_year'] ?></span><?php if ($k['health'] !== ''): ?> <span class="health">⚕︎ <?= e($k['health']) ?></span><?php endif ?></span>
        <?php if ($isHead): ?>
        <select name="group_no" data-autosubmit aria-label="<?= e($k['first_name']) ?> verschieben">
          <?php for ($j = 1; $j <= count($groups); $j++): ?><option value="<?= $j ?>" <?= $j === $g ? 'selected' : '' ?>>Gr. <?= $j ?></option><?php endfor ?></select>
        <noscript><button class="btn ghost small">OK</button></noscript>
        <?php endif ?>
      </form>
    <?php endforeach ?>
  </article>
  <?php endforeach ?>
  <?php if ($groups && $isHead): ?><a class="btn" href="<?= $self ?>&tab=whatsapp&vorlage=gruppen">Gruppenliste per WhatsApp senden</a><?php endif ?>

<?php elseif ($tab === 'abschluss'):
    $rep = presence_report($ev);
    $ws = workflow_settings();
    $over = time() >= event_end_ts($ev);
    $mailTo = email_list($ws['report_emails']); ?>
  <div class="card stack">
    <div class="row between"><h3>Abschluss</h3>
      <?php if ($ev['closed_at']): ?><span class="pill open">abgeschlossen <?= date('d.m.', strtotime($ev['closed_at'])) ?></span>
      <?php elseif ($rep['complete']): ?><span class="pill open">Präsenz komplett</span>
      <?php else: ?><span class="pill draft"><?= $over ? 'Präsenz fehlt' : 'Training noch nicht vorbei' ?></span><?php endif ?></div>
    <p class="note">
      <?php if ($ev['report_sent_at']): ?>Präsenzliste gesendet am <?= date('d.m. H:i', strtotime($ev['report_sent_at'])) ?>.
      <?php elseif ($mailTo): ?>Die Präsenzliste geht automatisch <?= $ws['report_hours'] ?> h nach Trainingsende (<?= date('d.m. H:i', event_end_ts($ev)) ?>) an <?= e(implode(', ', $mailTo)) ?>.
      <?php else: ?>Für den automatischen Versand unter <a href="settings.php#abschluss">Einstellungen</a> eine E-Mail-Adresse eintragen.<?php endif ?></p>
  </div>

  <?php if ($rep['missing']): ?>
  <div class="card stack">
    <h3>Präsenz noch nicht gemeldet</h3>
    <?php $ml = presence_missing_leaders($ev, $rep); $dev = leader_push_devices(array_keys($ml));
    foreach ($rep['missing'] as $g => $l):
        $msg = "Hallo " . ($l['name'] ?? '') . ", bitte noch die Präsenz für «{$ev['title']}» vom " . fmt_date($ev['date']) . ($g ? " (Gruppe $g)" : '') . " erfassen. Danke!\n" . base_url() . "/admin/event.php?id=$id&tab=praesenz"; ?>
      <div class="row between"><span><?= $g ? "Gruppe $g" : 'Alle Kinder' ?> · <b><?= e($l['name'] ?? ($ml ? implode(', ', array_column($ml, 'name')) : 'kein Leiter zugeteilt')) ?></b></span>
        <span class="row">
        <?php if ($l && !empty($dev[(int)$l['id']])): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="tab" value="abschluss"><input type="hidden" name="action" value="presence_push"><input type="hidden" name="leader_id" value="<?= (int)$l['id'] ?>"><button class="linkbtn">🔔 Push</button></form><?php endif ?>
        <?php if ($l && $l['phone'] !== ''): ?><a class="linkbtn" target="_blank" rel="noopener" href="<?= e(wa_link($msg, $l['phone'])) ?>">WhatsApp</a><?php endif ?></span></div>
    <?php endforeach ?>
    <?php $withPush = count(array_filter($dev)); ?>
    <?php if ($ml): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="tab" value="abschluss"><input type="hidden" name="action" value="presence_push">
      <button class="btn small"<?= $withPush ? '' : ' disabled' ?>>🔔 <?= count($ml) === 1 ? 'Leiter' : 'Alle ' . count($ml) . ' Leiter' ?> per Push erinnern</button></form>
    <p class="note"><?php if (!$withPush): ?>Keiner dieser Leiter hat Mitteilungen eingeschaltet, bitte per WhatsApp erinnern.
      <?php elseif ($withPush < count($ml)): ?>Nur <?= $withPush ?> von <?= count($ml) ?> Leitern haben Mitteilungen eingeschaltet, die anderen bitte per WhatsApp.
      <?php endif ?><?php if ($ev['presence_push_at']): ?> Zuletzt erinnert: <?= date('d.m. H:i', strtotime($ev['presence_push_at'])) ?>.
      <?php elseif ($ws['presence_push'] >= 0): ?> Automatisch: <?= date('d.m. H:i', event_end_ts($ev) + $ws['presence_push'] * 3600) ?>.<?php endif ?></p>
    <?php endif ?>
    <p class="note">Sie können die Präsenz auch selber unter «Präsenz» erfassen.</p>
  </div>
  <?php endif ?>

  <div class="card stack">
    <h3>Anwesend: <?= count($rep['present']) ?></h3>
    <?php foreach ($rep['present'] as $k): ?><p><?= e($k['first_name'] . ' ' . $k['family_name']) ?> <span class="note">· <?= (int)$k['birth_year'] ?><?= $k['group_no'] ? ' · Gruppe ' . (int)$k['group_no'] : '' ?></span></p><?php endforeach ?>
    <?php if ($rep['absent']): ?><h3>Angemeldet, nicht da: <?= count($rep['absent']) ?></h3>
      <?php foreach ($rep['absent'] as $k): ?><p><?= e($k['first_name'] . ' ' . $k['family_name']) ?></p><?php endforeach ?><?php endif ?>
    <?php if ($rep['sick']): ?><h3>Krank oder verletzt: <?= count($rep['sick']) ?></h3>
      <?php foreach ($rep['sick'] as $k): ?><p><?= e($k['first_name'] . ' ' . $k['family_name']) ?> <span class="note">· <?= e($k['reason']) ?></span></p><?php endforeach ?><?php endif ?>
    <h3>Leiter: <?= count($rep['leaders']) ?></h3>
    <?php foreach ($rep['leaders'] as $n): ?><p><?= e($n) ?></p><?php endforeach ?>
    <?php if (!$rep['leaders']): ?><p class="note">Keine Leiter eingeteilt.</p><?php endif ?>
  </div>

  <div class="card stack">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="tab" value="abschluss">
      <button class="btn" name="action" value="send_report"><?= $ev['report_sent_at'] ? 'Präsenzliste nochmals senden' : 'Präsenzliste jetzt senden' ?></button></form>
    <?php if (!$ev['closed_at']): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="tab" value="abschluss">
      <button class="btn ghost" name="action" value="close">Event abschliessen</button></form>
    <p class="note">Abgeschlossene Events verschwinden aus den Aufgaben auf der Übersicht.</p>
    <?php else: ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="tab" value="abschluss"><button class="linkbtn" name="action" value="reopen">Abschluss aufheben</button></form>
    <?php endif ?>
  </div>

<?php elseif ($tab === 'rueckmeldung'):
    $st = $pdo->prepare('SELECT fb.*, k.first_name, f.name AS family_name, l.name AS leader_name FROM kid_feedback fb
        JOIN kids k ON k.id = fb.kid_id JOIN families f ON f.id = k.family_id LEFT JOIN leaders l ON l.id = fb.leader_id
        WHERE fb.event_id = ? ORDER BY fb.id DESC');
    $st->execute([$id]);
    $feedback = $st->fetchAll();
    // Kinder der eigenen Gruppe zuerst
    $pool = [];
    foreach ($myGroups as $g) {
        $pool = array_merge($pool, $groups[$g]['kids']);
    }
    $ownIds = array_column($pool, 'id');
    foreach ($kidsIn as $k) {
        if (!in_array($k['id'], $ownIds, true)) $pool[] = $k;
    } ?>
  <form method="post" class="card stack"><?= csrf_field() ?><input type="hidden" name="action" value="feedback"><input type="hidden" name="tab" value="rueckmeldung">
    <h3>Rückmeldung zu einem Kind</h3>
    <p class="note">Z.B. Stufe passt nicht mehr, kleine Verletzung, Material fehlt. Die Hauptleiter sehen die Rückmeldung bei der Familie.</p>
    <?php if ($kidsIn): ?>
    <label for="fbkid">Kind</label>
    <select id="fbkid" name="kid_id" required><?php foreach ($pool as $k): ?><option value="<?= (int)$k['id'] ?>"><?= e($k['first_name'] . ' ' . $k['family_name']) ?> (<?= e(skill_name($k['skill'])) ?>)</option><?php endforeach ?></select>
    <label for="fbkind">Art</label>
    <select id="fbkind" name="kind" data-show-skill="fbskill"><?php foreach (FEEDBACK_KINDS as $kk => $kv): ?><option value="<?= $kk ?>"><?= $kv ?><?= $kk === 'skill' ? ' (neue Stufe vorschlagen)' : '' ?></option><?php endforeach ?></select>
    <div id="fbskill" class="stack"><label for="fbskillsel">Vorgeschlagene Stufe</label>
      <select id="fbskillsel" name="skill"><?php foreach (skills() as $sv => $sl): ?><option value="<?= $sv ?>"><?= e($sl) ?></option><?php endforeach ?></select></div>
    <label for="fbtext">Bemerkung</label>
    <textarea id="fbtext" name="text" rows="3" maxlength="1000" placeholder="z.B. fährt sicher Rot, kann in die nächste Gruppe"></textarea>
    <button class="btn">Rückmeldung speichern</button>
    <?php else: ?><p>Keine angemeldeten Kinder.</p><?php endif ?>
  </form>
  <div class="card"><h3>Rückmeldungen zu diesem Event</h3>
    <?php foreach ($feedback as $fb): ?>
      <div class="gkid"><span class="nm"><b><?= e($fb['first_name'] . ' ' . $fb['family_name']) ?></b> · <span class="pill <?= $fb['kind'] === 'injury' ? 'cancelled' : '' ?>"><?= FEEDBACK_KINDS[$fb['kind']] ?><?= $fb['skill'] ? ': ' . e(skill_name($fb['skill'])) : '' ?></span><br>
        <?= e($fb['text']) ?> <span class="note">– <?= e($fb['leader_name'] ?? '?') ?><?= $fb['done'] ? ' · erledigt' : '' ?></span></span>
        <?php if ($isHead && !$fb['done']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="feedback_done"><input type="hidden" name="tab" value="rueckmeldung"><input type="hidden" name="feedback_id" value="<?= (int)$fb['id'] ?>"><button class="linkbtn">erledigt</button></form><?php endif ?>
      </div>
    <?php endforeach ?>
    <?php if (!$feedback): ?><p class="note">Noch keine Rückmeldungen.</p><?php endif ?>
  </div>

<?php else:
    $tpls = whatsapp_templates($ev, $kidsIn, $groups, $drivers, $leaderById, count($silent));
    $cur = isset($tpls[$_GET['vorlage'] ?? '']) ? $_GET['vorlage'] : (isset($tpls['einladung']) ? 'einladung' : (string)array_key_first($tpls));
    $text = $tpls[$cur]['text'] ?? '';
    $msgGroups = msg_groups();
    $mailTpls = msg_templates('email');
    $mailCur = null;
    foreach ($mailTpls as $mt) if ((string)$mt['id'] === (string)($_GET['mail'] ?? '')) $mailCur = $mt;
    $mailVars = $mailCur ? event_vars($ev, $kidsIn, $groups, $drivers, $leaderById, count($silent)) : []; ?>
  <p class="eyebrow">WhatsApp</p>
  <div class="seg"><?php foreach ($tpls as $k => $t): ?><a class="segbtn" href="<?= $self ?>&tab=whatsapp&vorlage=<?= $k ?>" <?= $cur === $k ? 'aria-current="page"' : '' ?>><?= e($t['label']) ?></a><?php endforeach ?></div>
  <div class="card stack">
    <label for="waTxt" class="note">Text (kann angepasst werden)</label>
    <textarea id="waTxt" rows="12" data-wa-source><?= e($text) ?></textarea>
    <a class="btn" id="waOpen" target="_blank" rel="noopener" href="<?= e(wa_link($text)) ?>">In WhatsApp öffnen</a>
    <button type="button" class="btn ghost" data-copy="waTxt">Text kopieren</button>
    <?php foreach (array_filter($msgGroups, fn($mg) => $mg['wa_link'] !== '') as $mg): ?>
      <a class="btn ghost" href="<?= e($mg['wa_link']) ?>" target="_blank" rel="noopener" data-copy-open="waTxt">Text kopieren &amp; Gruppe «<?= e($mg['name']) ?>» öffnen</a>
    <?php endforeach ?>
    <p class="note">WhatsApp öffnet sich, dann die Gruppe oder Person wählen<?= array_filter($msgGroups, fn($mg) => $mg['wa_link'] !== '') ? ', oder direkt eine Gruppe öffnen und den kopierten Text einfügen' : '' ?>. In Gruppenlisten stehen nur Vorname und Initial, keine Gesundheitsangaben.
      <?php if (has_role($me, 'admin')): ?><a href="comms.php">Vorlagen bearbeiten</a><?php endif ?></p>
  </div>
  <?php if ($cur === 'gruppen' && $groups): ?>
  <div class="card"><h3>Direkt an die Gruppenleiter</h3>
    <?php foreach ($groups as $g => $grp): $l = $leaderById[$grp['leader_id']] ?? null; if (!$l || $l['phone'] === '') continue; ?>
      <p class="row between"><span>Gruppe <?= $g ?> · <?= e($l['name']) ?></span>
        <a class="linkbtn" target="_blank" rel="noopener" href="<?= e(wa_link(whatsapp_group_text($ev, $g, $grp, true), $l['phone'])) ?>">senden</a></p>
    <?php endforeach ?>
    <p class="note">Leiter bekommen ihre Gruppe mit Notfallnummern und Gesundheitshinweisen. Leiter ohne Handynummer fehlen hier.</p>
  </div>
  <?php endif ?>

  <p class="eyebrow" id="mail">E-Mail</p>
  <div class="card stack">
    <div class="seg"><?php foreach ($mailTpls as $mt): ?><a class="segbtn" href="<?= $self ?>&tab=whatsapp&vorlage=<?= e($cur) ?>&mail=<?= (int)$mt['id'] ?>#mail" <?= $mailCur && (int)$mailCur['id'] === (int)$mt['id'] ? 'aria-current="page"' : '' ?>><?= e($mt['name']) ?></a><?php endforeach ?></div>
    <?php if ($mailCur): ?>
    <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="send_email"><input type="hidden" name="tab" value="whatsapp">
      <label for="mg">An</label>
      <select id="mg" name="group_id"><option value="0">– nur Adressen unten –</option>
        <?php foreach ($msgGroups as $mg): $n = count(group_emails($mg)); ?><option value="<?= (int)$mg['id'] ?>" <?= $n ? '' : 'disabled' ?>><?= e($mg['name']) ?> (<?= $n ?> E-Mail-Adressen)</option><?php endforeach ?></select>
      <label for="mto">Weitere Adressen <span class="note">(z.B. Veranstalter, durch Komma getrennt)</span></label>
      <input type="text" id="mto" name="to" inputmode="email" placeholder="rennen@skiclub-beispiel.ch">
      <label for="msu">Betreff</label><input type="text" id="msu" name="subject" value="<?= e(fill_template($mailCur['subject'], $mailVars)) ?>" required>
      <label for="mbo">Text</label><textarea id="mbo" name="body" rows="12" required><?= e(fill_template($mailCur['body'], $mailVars)) ?></textarea>
      <button class="btn">E-Mail senden</button>
      <p class="note">Jede Person bekommt eine eigene E-Mail, die Adressen der anderen sieht sie nicht.</p>
    </form>
    <?php else: ?><p class="note">Vorlage wählen, z.B. «Rennanmeldung» mit der Liste der angemeldeten Kinder an den Veranstalter.</p><?php endif ?>
  </div>
<?php endif ?>

<?php if ($isHead): ?>
<details class="card danger"><summary>Event löschen</summary>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="delete">
    <label class="row nowrap"><input type="checkbox" name="confirm" value="1"> Ja, Event mit allen Anmeldungen und Anhängen löschen</label>
    <button class="btn red small">Löschen</button></form>
</details>
<?php endif ?>
<?php layout_foot();
