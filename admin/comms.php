<?php
// Kommunikation (Saisonplanung des Admins): WhatsApp-Vorlagen, E-Mail-Vorlagen und Empfängergruppen.

declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';

require_leader('admin');
$pdo = db();
$kanal = in_array($_GET['kanal'] ?? '', ['whatsapp', 'email', 'gruppen'], true) ? $_GET['kanal'] : 'whatsapp';
$self = 'comms.php?kanal=' . $kanal;

// Vorlagen mit diesen Namen braucht die App selbst (z.B. Einladung nach der Freigabe, Präsenzliste): nicht löschbar
const SYSTEM_KEYS = ['einladung', 'erinnerung', 'absage', 'praesenz'];

if (is_post()) {
    csrf_check();
    $a = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    switch ($a) {
        case 'save_tpl':
            $ch = ($_POST['channel'] ?? '') === 'email' ? 'email' : 'whatsapp';
            $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 60));
            $body = trim(mb_substr((string)($_POST['body'] ?? ''), 0, 5000));
            $subject = trim(mb_substr((string)($_POST['subject'] ?? ''), 0, 200));
            $active = empty($_POST['active']) && $id ? 0 : 1;
            if ($name === '' || $body === '') {
                flash('Bitte Name und Text ausfüllen.');
            } elseif ($id) {
                $pdo->prepare('UPDATE msg_templates SET name = ?, subject = ?, body = ?, active = ? WHERE id = ?')->execute([$name, $subject, $body, $active, $id]);
                flash('Vorlage gespeichert.');
            } else {
                $pdo->prepare('INSERT INTO msg_templates (channel, name, subject, body, sort) VALUES (?, ?, ?, ?, (SELECT COALESCE(MAX(sort), 0) + 1 FROM msg_templates))')
                    ->execute([$ch, $name, $subject, $body]);
                flash("Vorlage «{$name}» erstellt.");
            }
            break;
        case 'reset_tpl':
            $st = $pdo->prepare('SELECT key FROM msg_templates WHERE id = ?');
            $st->execute([$id]);
            $key = (string)$st->fetchColumn();
            foreach (default_msg_templates() as [$ch, $k, $name, $subj, $body]) {
                if ($k === $key && $key !== '') {
                    $pdo->prepare('UPDATE msg_templates SET name = ?, subject = ?, body = ?, active = 1 WHERE id = ?')->execute([$name, $subj, $body, $id]);
                    flash('Standardtext wiederhergestellt.');
                }
            }
            break;
        case 'delete_tpl':
            $st = $pdo->prepare('SELECT key FROM msg_templates WHERE id = ?');
            $st->execute([$id]);
            if (in_array((string)$st->fetchColumn(), SYSTEM_KEYS, true)) {
                flash('Diese Vorlage braucht die App. Sie können sie ändern oder ausschalten, aber nicht löschen.');
            } else {
                $pdo->prepare('DELETE FROM msg_templates WHERE id = ?')->execute([$id]);
                flash('Vorlage gelöscht.');
            }
            break;
        case 'save_group':
            $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 60));
            $wa = trim((string)($_POST['wa_link'] ?? ''));
            if ($wa !== '' && !preg_match('~^https://(chat\.whatsapp\.com|wa\.me|whatsapp\.com)/~', $wa)) {
                flash('Der WhatsApp-Link muss mit https://chat.whatsapp.com/ beginnen (Gruppe › Einladen per Link).');
                break;
            }
            $emails = implode(', ', email_list((string)($_POST['emails'] ?? '')));
            if ($name === '') {
                flash('Bitte einen Namen eingeben.');
            } elseif ($id) {
                $pdo->prepare('UPDATE msg_groups SET name = ?, wa_link = ?, emails = ? WHERE id = ?')->execute([$name, $wa, $emails, $id]);
                flash('Gruppe gespeichert.');
            } else {
                $pdo->prepare('INSERT INTO msg_groups (name, wa_link, emails, sort) VALUES (?, ?, ?, (SELECT COALESCE(MAX(sort), 0) + 1 FROM msg_groups))')->execute([$name, $wa, $emails]);
                flash("Gruppe «{$name}» erstellt.");
            }
            break;
        case 'delete_group':
            $pdo->prepare("DELETE FROM msg_groups WHERE id = ? AND kind = ''")->execute([$id]);
            flash('Gruppe gelöscht.');
            break;
    }
    redirect($self);
}

function tpl_form(array $t, string $channel): void
{
    $p = 'm' . (int)$t['id'];
    ?>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="save_tpl"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="channel" value="<?= e($channel) ?>">
    <label for="<?= $p ?>n">Name (Knopf beim Event)</label><input type="text" id="<?= $p ?>n" name="name" maxlength="60" value="<?= e($t['name']) ?>" required>
    <?php if ($channel === 'email'): ?><label for="<?= $p ?>s">Betreff</label><input type="text" id="<?= $p ?>s" name="subject" maxlength="200" value="<?= e($t['subject']) ?>"><?php endif ?>
    <label for="<?= $p ?>b">Text</label><textarea id="<?= $p ?>b" name="body" rows="9" required><?= e($t['body']) ?></textarea>
    <?php if ($t['id']): ?><label class="row nowrap"><input type="checkbox" name="active" value="1" <?= $t['active'] ? 'checked' : '' ?>> aktiv (beim Event sichtbar)</label><?php endif ?>
    <button class="btn small"><?= $t['id'] ? 'Speichern' : 'Vorlage erstellen' ?></button>
  </form>
    <?php
}

function group_form(array $g): void
{
    $p = 'g' . (int)$g['id'];
    ?>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="save_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
    <label for="<?= $p ?>n">Name</label><input type="text" id="<?= $p ?>n" name="name" maxlength="60" value="<?= e($g['name']) ?>" required placeholder="z.B. Renngruppe">
    <label for="<?= $p ?>w">WhatsApp-Gruppe: Einladungslink <span class="note">(freiwillig)</span></label>
    <input type="url" id="<?= $p ?>w" name="wa_link" value="<?= e($g['wa_link']) ?>" placeholder="https://chat.whatsapp.com/…">
    <p class="note">In WhatsApp: Gruppe öffnen › Gruppenname › «Einladen per Link» › Link kopieren. Beim Event öffnet ein Knopf direkt diese Gruppe, der Text ist schon kopiert.</p>
    <label for="<?= $p ?>e"><?= $g['kind'] !== '' ? 'Zusätzliche E-Mail-Adressen' : 'E-Mail-Adressen' ?> <span class="note">(durch Komma getrennt)</span></label>
    <textarea id="<?= $p ?>e" name="emails" rows="2"><?= e($g['emails']) ?></textarea>
    <button class="btn small"><?= $g['id'] ? 'Speichern' : 'Gruppe erstellen' ?></button>
  </form>
    <?php
}

$kindInfo = ['eltern' => 'alle Elternteile mit E-Mail (aktive Kinder)', 'leiter' => 'alle Leiter mit E-Mail', 'team' => 'alle Leiter, Hauptleiter und Admins mit E-Mail'];
layout_head('Kommunikation', admin_nav(), 'saison.php');
?>
<div><p class="eyebrow"><a href="saison.php">← Saisonplanung</a></p><h1>Kommunikation</h1></div>
<div class="seg">
  <a class="segbtn" href="?kanal=whatsapp" <?= $kanal === 'whatsapp' ? 'aria-current="page"' : '' ?>>WhatsApp-Vorlagen</a>
  <a class="segbtn" href="?kanal=email" <?= $kanal === 'email' ? 'aria-current="page"' : '' ?>>E-Mail-Vorlagen</a>
  <a class="segbtn" href="?kanal=gruppen" <?= $kanal === 'gruppen' ? 'aria-current="page"' : '' ?>>Gruppen</a>
</div>

<?php if ($kanal === 'gruppen'): ?>
  <p class="note">Empfänger für WhatsApp und E-Mail. «Eltern», «Leiter» und «Ganzes Team» füllt die App selbst mit den erfassten E-Mail-Adressen.</p>
  <?php foreach (msg_groups() as $g): ?>
  <details class="card">
    <summary class="row between"><b><?= e($g['name']) ?></b><span class="note"><?= count(group_emails($g)) ?> E-Mail<?= $g['wa_link'] !== '' ? ' · WhatsApp-Gruppe' : '' ?></span></summary>
    <?php if ($g['kind'] !== ''): ?><p class="note">Automatisch: <?= e($kindInfo[$g['kind']]) ?>.</p><?php endif ?>
    <?php group_form($g) ?>
    <?php if ($g['kind'] === ''): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="linkbtn">Gruppe löschen</button></form><?php endif ?>
  </details>
  <?php endforeach ?>
  <details class="card"><summary class="btn small">+ Neue Gruppe</summary><?php group_form(['id' => 0, 'name' => '', 'kind' => '', 'wa_link' => '', 'emails' => '']) ?></details>

<?php else: ?>
  <details class="card"><summary><b>Platzhalter</b> <span class="note">(werden beim Event ausgefüllt)</span></summary>
    <dl class="meta"><?php foreach (MSG_PLACEHOLDERS as $k => $v): ?><dt><code>{<?= $k ?>}</code></dt><dd><?= e($v) ?></dd><?php endforeach ?></dl>
    <p class="note">Ist ein Platzhalter leer (z.B. kein Treffpunkt erfasst), fällt die ganze Zeile weg. <?= $kanal === 'whatsapp' ? '*fett* und _kursiv_ wie in WhatsApp.' : '' ?></p>
  </details>
  <?php foreach (msg_templates($kanal, false) as $t): ?>
  <details class="card">
    <summary class="row between"><b><?= e($t['name']) ?></b><span class="note"><?= $t['active'] ? '' : 'inaktiv · ' ?><?= in_array($t['key'], SYSTEM_KEYS, true) ? 'von der App gebraucht' : '' ?></span></summary>
    <?php tpl_form($t, $kanal) ?>
    <div class="row">
      <?php if ($t['key'] !== ''): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reset_tpl"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="linkbtn">Standardtext wiederherstellen</button></form><?php endif ?>
      <?php if (!in_array($t['key'], SYSTEM_KEYS, true)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_tpl"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="linkbtn">Vorlage löschen</button></form><?php endif ?>
    </div>
  </details>
  <?php endforeach ?>
  <details class="card"><summary class="btn small">+ Neue <?= $kanal === 'email' ? 'E-Mail' : 'WhatsApp' ?>-Vorlage</summary>
    <?php tpl_form(['id' => 0, 'name' => '', 'subject' => '', 'body' => '', 'active' => 1], $kanal) ?></details>
<?php endif ?>
<?php layout_foot();
