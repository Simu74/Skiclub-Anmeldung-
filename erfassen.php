<?php
// Erfassungsformular für neue Familien. Der Admin schickt einen Link (?t=…) per WhatsApp oder E-Mail,
// die Eltern tragen Familie, Elternteile, Kinder und die vom Admin festgelegten Angaben selber ein.

declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';

$pdo = db();
$token = (string)($_GET['t'] ?? '');
$signup = null;
if (preg_match('/^[a-f0-9]{24}$/', $token)) {
    $st = $pdo->prepare('SELECT * FROM signups WHERE token = ? AND closed = 0');
    $st->execute([$token]);
    $signup = $st->fetch() ?: null;
}
if (!$signup) {
    layout_head('Erfassung');
    echo '<div><p class="eyebrow">' . e($config['site_name']) . '</p><h1>Erfassung</h1></div>'
        . '<div class="card"><p>Dieser Link ist nicht mehr gültig oder wurde schon verwendet. Bitte bei der Leitung einen neuen Link verlangen.</p></div>';
    layout_foot();
    exit;
}

const MAX_SIGNUP_KIDS = 5;
$famFields = form_fields('family');
$kidFields = form_fields('kid');
$errors = [];
$in = $_POST;

if (is_post()) {
    csrf_check();
    $fam = trim(mb_substr((string)($in['family'] ?? ''), 0, 60));
    $p1 = ['name' => trim((string)($in['p1_name'] ?? '')), 'phone' => trim((string)($in['p1_phone'] ?? '')), 'email' => trim((string)($in['p1_email'] ?? ''))];
    $p2 = ['name' => trim((string)($in['p2_name'] ?? '')), 'phone' => trim((string)($in['p2_phone'] ?? '')), 'email' => trim((string)($in['p2_email'] ?? ''))];
    if ($fam === '') $errors[] = 'Bitte den Familiennamen eintragen.';
    if ($p1['name'] === '' || $p1['phone'] === '') $errors[] = 'Bitte Name und Handy des ersten Elternteils eintragen.';
    foreach ([$p1, $p2] as $p) {
        if ($p['email'] !== '' && clean_email($p['email']) === '') $errors[] = 'Die E-Mail-Adresse ' . $p['email'] . ' ist ungültig.';
    }
    $kids = [];
    for ($i = 0; $i < MAX_SIGNUP_KIDS; $i++) {
        $k = (array)($in['kids'][$i] ?? []);
        $first = trim(mb_substr((string)($k['first_name'] ?? ''), 0, 40));
        if ($first === '') continue;
        $year = (int)($k['birth_year'] ?? 0);
        if ($year < (int)date('Y') - 25 || $year > (int)date('Y')) $errors[] = "Bitte den Jahrgang von $first prüfen (z.B. 2016).";
        $extra = read_fields($kidFields, (array)($in['kidextra'][$i] ?? []));
        foreach (missing_fields($kidFields, $extra) as $m) $errors[] = "Bitte bei $first «{$m}» ausfüllen.";
        $kids[] = ['first_name' => $first, 'birth_year' => $year, 'emergency_phone' => trim(mb_substr((string)($k['emergency_phone'] ?? ''), 0, 40)),
            'health' => trim(mb_substr((string)($k['health'] ?? ''), 0, 300)), 'extra' => $extra];
    }
    if (!$kids) $errors[] = 'Bitte mindestens ein Kind eintragen.';
    $famExtra = read_fields($famFields, (array)($in['extra'] ?? []));
    foreach (missing_fields($famFields, $famExtra) as $m) $errors[] = "Bitte «{$m}» ausfüllen.";
    if (empty($in['consent'])) $errors[] = 'Bitte bestätigen, dass die Angaben für den Klub verwendet werden dürfen.';

    if (!$errors) {
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO families (name, phone, token, extra, signup_at, signup_id) VALUES (?, ?, ?, ?, datetime('now', 'localtime'), ?)")
            ->execute([$fam, $p1['phone'], bin2hex(random_bytes(16)), json_encode($famExtra, JSON_UNESCAPED_UNICODE), $signup['id']]);
        $fid = (int)$pdo->lastInsertId();
        $first = add_parent($fid, $p1['name'], $p1['phone'], $p1['email']);
        if ($p2['name'] !== '') add_parent($fid, $p2['name'], $p2['phone'], $p2['email']);
        $ins = $pdo->prepare('INSERT INTO kids (family_id, first_name, birth_year, emergency_phone, health, extra) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($kids as $k) {
            $ins->execute([$fid, $k['first_name'], $k['birth_year'], $k['emergency_phone'] ?: $p1['phone'], $k['health'], json_encode($k['extra'], JSON_UNESCAPED_UNICODE)]);
        }
        $pdo->prepare('UPDATE signups SET uses = uses + 1, closed = CASE WHEN multi = 1 THEN 0 ELSE 1 END WHERE id = ?')->execute([$signup['id']]);
        $pdo->commit();
        flash('Danke! Ihre Familie ist erfasst. Speichern Sie diese Seite: das ist Ihr persönlicher Link für die Anmeldungen.');
        redirect('index.php?f=' . $first['token']);
    }
}

$v = fn(string $k) => e((string)($in[$k] ?? ''));
layout_head('Erfassung');
?>
<div><p class="eyebrow"><?= e($config['site_name']) ?></p><h1>Neue Familie erfassen</h1>
  <p class="note">Bitte füllen Sie das Formular einmal aus. Danach erhalten Sie Ihren persönlichen Link für die Anmeldung zu Training und Rennen.</p></div>

<?php if ($errors): ?><div class="card"><?php foreach (array_unique($errors) as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach ?></div><?php endif ?>

<form method="post" class="stack"><?= csrf_field() ?>
  <div class="card stack">
    <h2>Familie</h2>
    <label for="family">Familienname</label><input type="text" id="family" name="family" maxlength="60" required value="<?= $v('family') ?>" autocomplete="family-name">
    <?php render_fields($famFields, read_fields($famFields, (array)($in['extra'] ?? [])), 'extra', 'fx'); ?>
  </div>

  <div class="card stack">
    <h2>Elternteil</h2>
    <label for="p1n">Vorname und Name</label><input type="text" id="p1n" name="p1_name" maxlength="60" required value="<?= $v('p1_name') ?>" autocomplete="name">
    <label for="p1p">Handy (für WhatsApp)</label><input type="tel" id="p1p" name="p1_phone" maxlength="40" required value="<?= $v('p1_phone') ?>" placeholder="079 123 45 67" autocomplete="tel">
    <label for="p1e">E-Mail <span class="note">(freiwillig)</span></label><input type="email" id="p1e" name="p1_email" maxlength="120" value="<?= $v('p1_email') ?>" autocomplete="email">
    <details class="sheet" <?= ($in['p2_name'] ?? '') !== '' ? 'open' : '' ?>><summary class="btn ghost small">+ zweiter Elternteil</summary>
      <div class="stack">
        <p class="note">Bekommt einen eigenen Link für dieselben Kinder, z.B. wenn sich beide abwechselnd um die Anmeldungen kümmern.</p>
        <label for="p2n">Vorname und Name</label><input type="text" id="p2n" name="p2_name" maxlength="60" value="<?= $v('p2_name') ?>">
        <label for="p2p">Handy</label><input type="tel" id="p2p" name="p2_phone" maxlength="40" value="<?= $v('p2_phone') ?>">
        <label for="p2e">E-Mail <span class="note">(freiwillig)</span></label><input type="email" id="p2e" name="p2_email" maxlength="120" value="<?= $v('p2_email') ?>">
      </div></details>
  </div>

  <?php for ($i = 0; $i < MAX_SIGNUP_KIDS; $i++): $k = (array)($in['kids'][$i] ?? []); $filled = ($k['first_name'] ?? '') !== ''; ?>
  <details class="card stack" <?= $i === 0 || $filled ? 'open' : '' ?>>
    <summary><h2 class="inline"><?= $i === 0 ? 'Kind' : '+ weiteres Kind' ?></h2></summary>
    <div class="stack">
      <label for="k<?= $i ?>n">Vorname</label><input type="text" id="k<?= $i ?>n" name="kids[<?= $i ?>][first_name]" maxlength="40" value="<?= e((string)($k['first_name'] ?? '')) ?>" <?= $i === 0 ? 'required' : '' ?>>
      <label for="k<?= $i ?>y">Jahrgang</label><input type="number" id="k<?= $i ?>y" name="kids[<?= $i ?>][birth_year]" min="<?= date('Y') - 25 ?>" max="<?= date('Y') ?>" value="<?= e((string)($k['birth_year'] ?? '')) ?>" placeholder="z.B. 2016" class="year" <?= $i === 0 ? 'required' : '' ?>>
      <label for="k<?= $i ?>e">Notfallnummer <span class="note">(leer = Handy oben)</span></label><input type="tel" id="k<?= $i ?>e" name="kids[<?= $i ?>][emergency_phone]" maxlength="40" value="<?= e((string)($k['emergency_phone'] ?? '')) ?>">
      <label for="k<?= $i ?>h">Allergien, Medikamente, Hinweise <span class="note">(freiwillig)</span></label><textarea id="k<?= $i ?>h" name="kids[<?= $i ?>][health]" rows="2" maxlength="300"><?= e((string)($k['health'] ?? '')) ?></textarea>
      <?php render_fields($i === 0 || $filled ? $kidFields : array_map(fn($f) => ['required' => 0] + $f, $kidFields), read_fields($kidFields, (array)($in['kidextra'][$i] ?? [])), "kidextra[$i]", "kx$i"); ?>
    </div>
  </details>
  <?php endfor ?>

  <div class="card stack">
    <label class="row nowrap"><input type="checkbox" name="consent" value="1" required <?= !empty($in['consent']) ? 'checked' : '' ?>>
      <span>Die Angaben dürfen vom Skiclub für Training, Rennanmeldungen und die Meldung an J+S verwendet werden. Gesundheitsangaben sehen nur die Leiter.</span></label>
    <button class="btn">Familie erfassen</button>
  </div>
</form>
<?php layout_foot();
