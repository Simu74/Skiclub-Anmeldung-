<?php
// Hauptleiter-Plan: Ansicht (diese Woche, nächste Woche, ganze Saison) und eigene Filter
// (Kategorie, Monat, nur wo Leiter fehlen). Filter lassen sich pro Hauptleiter speichern.

declare(strict_types=1);

/** Filter aus GET-Parametern lesen (unbekannte Werte werden ignoriert). */
function plan_filter_from(array $q): array
{
    $zeit = (string)($q['zeit'] ?? 'woche');
    $kat = (int)($q['kat'] ?? 0);
    $monat = (string)($q['monat'] ?? '');
    return [
        'zeit'  => in_array($zeit, ['woche', 'naechste', 'saison'], true) ? $zeit : 'woche',
        'kat'   => isset(categories()[$kat]) ? $kat : 0,
        'monat' => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monat) ? $monat : '',
        'fehlt' => !empty($q['fehlt']),
        'alt'   => !empty($q['alt']),
    ];
}

/** Kategorie, Monat oder «Leiter fehlen» gesetzt? Dann gilt die ganze Saison statt einer Woche. */
function plan_filter_active(array $f): bool
{
    return $f['kat'] || $f['monat'] !== '' || $f['fehlt'];
}

/** Query-String («?zeit=…») für einen Filter, leer für die Standardansicht. */
function plan_filter_query(array $f, array $override = []): string
{
    $f = array_merge($f, $override);
    $q = array_filter([
        'zeit'  => $f['zeit'] !== 'woche' && !plan_filter_active($f) ? $f['zeit'] : '',
        'kat'   => $f['kat'] ?: '',
        'monat' => $f['monat'],
        'fehlt' => $f['fehlt'] ? 1 : '',
        'alt'   => $f['alt'] && $f['monat'] === '' ? 1 : '',
    ], fn($v) => $v !== '');
    return $q ? '?' . http_build_query($q) : '';
}

/** Kurzbeschreibung, z.B. «Rennen · Februar 2027 · nur wo Leiter fehlen». */
function plan_filter_label(array $f): string
{
    $parts = [];
    if ($f['kat']) $parts[] = categories()[$f['kat']]['name'];
    if ($f['monat'] !== '') $parts[] = MONTHS[(int)substr($f['monat'], 5)] . ' ' . substr($f['monat'], 0, 4);
    if ($f['fehlt']) $parts[] = 'nur wo Leiter fehlen';
    if ($f['alt'] && $f['monat'] === '') $parts[] = 'auch vergangene';
    return implode(' · ', $parts);
}

/**
 * Events nach Filter auswählen. Gibt [Events, Überschrift] zurück.
 * $plan: event_id => leader_id => leader_availability-Zeile (für «Leiter fehlen»).
 */
function plan_filter_apply(array $f, array $events, array $plan): array
{
    if (plan_filter_active($f)) {
        $out = array_values(array_filter($events, function ($e) use ($f, $plan) {
            if ($f['kat'] && (int)($e['category_id'] ?? 0) !== $f['kat']) return false;
            if ($f['monat'] !== '' && substr($e['date'], 0, 7) !== $f['monat']) return false;
            if ($f['fehlt']) {
                if ($e['status'] === 'cancelled') return false;
                $need = leaders_needed($e);
                $yes = count(array_filter($plan[$e['id']] ?? [], fn($r) => $r['status'] === 'yes'));
                if ($need === null || $yes >= $need) return false;
            }
            return true;
        }));
        return [$out, plan_filter_label($f)];
    }
    if ($f['zeit'] === 'saison') {
        return [$events, ''];
    }
    $base = $f['zeit'] === 'naechste' ? date('Y-m-d', strtotime('+7 days')) : date('Y-m-d');
    [$from, $to] = week_of($base);
    $out = array_values(array_filter($events, fn($e) => $e['date'] >= $from && $e['date'] <= $to));
    $label = ($f['zeit'] === 'naechste' ? 'Nächste Woche' : 'Diese Woche') . ': ' . date('d.m.', strtotime($from)) . '–' . date('d.m.', strtotime($to));
    return [$out, $label];
}

/** Gespeicherte Filter des Hauptleiters: [['name' => …, 'q' => 'kat=3&monat=2027-02'], …] */
function plan_filters_saved(array $leader): array
{
    $st = db()->prepare('SELECT plan_filters FROM leaders WHERE id = ?');
    $st->execute([$leader['id']]);
    $list = json_decode((string)$st->fetchColumn(), true);
    return is_array($list) ? array_values(array_filter($list, fn($x) => is_array($x) && isset($x['name'], $x['q']))) : [];
}

function plan_filters_store(array $leader, array $list): void
{
    db()->prepare('UPDATE leaders SET plan_filters = ? WHERE id = ?')
        ->execute([json_encode(array_values($list), JSON_UNESCAPED_UNICODE), $leader['id']]);
}

/** Umschalter Woche/Saison, gespeicherte Filter und das Filter-Formular. */
function plan_filter_bar(array $f, array $saved, array $months, int $count, string $label): void
{
    $active = plan_filter_active($f);
    $cur = ltrim(plan_filter_query($f), '?');
    $isSaved = in_array($cur, array_column($saved, 'q'), true);
    $open = !empty($_GET['filter']) || ($active && !$isSaved);
    $tab = fn(string $z, string $text) => '<a class="segbtn"' . (!$active && !$open && $f['zeit'] === $z ? ' aria-current="page"' : '') . ' href="plan.php'
        . e(plan_filter_query(['zeit' => $z, 'kat' => 0, 'monat' => '', 'fehlt' => false, 'alt' => false])) . '">' . $text . '</a>';
    ?>
<div class="card stack planfilter">
  <div class="seg">
    <?= $tab('woche', 'Diese Woche') ?><?= $tab('naechste', 'Nächste Woche') ?>
    <?php foreach ($saved as $s): ?><a class="segbtn"<?= $active && $s['q'] === $cur && !$open ? ' aria-current="page"' : '' ?> href="plan.php?<?= e($s['q']) ?>">⭐ <?= e($s['name']) ?></a><?php endforeach ?>
    <a class="segbtn"<?= $open || ($active && !$isSaved) ? ' aria-current="page"' : '' ?> href="plan.php<?= $open ? e(plan_filter_query($f)) : e(plan_filter_query($f) === '' ? '?filter=1' : plan_filter_query($f) . '&filter=1') ?>">🔍 Eigener Filter</a>
  </div>
  <?php if ($open): ?>
  <div class="filterbox stack">
    <form method="get" action="plan.php" class="stack">
      <div class="row filterrow">
        <label class="grow">Kategorie
          <select name="kat"><option value="0">Alle</option>
            <?php foreach (categories() as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $f['kat'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach ?>
          </select></label>
        <label class="grow">Monat
          <select name="monat"><option value="">Alle</option>
            <?php foreach ($months as $m): ?><option value="<?= e($m) ?>" <?= $f['monat'] === $m ? 'selected' : '' ?>><?= MONTHS[(int)substr($m, 5)] . ' ' . substr($m, 0, 4) ?></option><?php endforeach ?>
          </select></label>
      </div>
      <label class="switch"><span>Nur Events, bei denen Leiter fehlen</span><input type="checkbox" name="fehlt" value="1" <?= $f['fehlt'] ? 'checked' : '' ?>></label>
      <label class="switch"><span>Auch vergangene Events</span><input type="checkbox" name="alt" value="1" <?= $f['alt'] ? 'checked' : '' ?>></label>
      <div class="btnrow"><button class="btn">Anzeigen</button><?php if ($active): ?><a class="btn ghost" href="plan.php">Filter aufheben</a><?php endif ?></div>
    </form>
    <?php if ($active && !$isSaved): ?>
    <form method="post" class="stack savefilter"><?= csrf_field() ?><input type="hidden" name="action" value="filter_save">
      <label for="fname">Diesen Filter als Knopf speichern</label>
      <input type="text" id="fname" name="name" maxlength="40" placeholder="Name, z.B. Rennen Februar" value="<?= e(plan_filter_label($f)) ?>">
      <button class="btn ghost">⭐ Filter speichern</button>
    </form>
    <?php endif ?>
    <?php foreach ($saved as $s): ?>
    <form method="post" class="row between nowrap savedrow"><?= csrf_field() ?><input type="hidden" name="action" value="filter_delete"><input type="hidden" name="name" value="<?= e($s['name']) ?>">
      <span>⭐ <?= e($s['name']) ?></span><button class="btn ghost small" aria-label="Filter löschen">Löschen</button>
    </form>
    <?php endforeach ?>
  </div>
  <?php endif ?>
</div>
<?php if ($label !== '' || $active): ?><h2 class="month"><?= e($label) ?> <span class="note">· <?= $count ?> <?= $count === 1 ? 'Event' : 'Events' ?></span></h2><?php endif ?>
    <?php
}
