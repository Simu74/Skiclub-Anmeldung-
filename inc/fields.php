<?php
// Frei definierbare Angaben für Familien und Kinder (z.B. AHV-Nummer, Krankenkasse).
// Der Admin legt die Felder fest, Eltern füllen sie im Erfassungsformular oder auf ihrer Seite aus.

declare(strict_types=1);

const FIELD_TYPES = [
    'text' => 'Text', 'textarea' => 'Mehrzeiliger Text', 'number' => 'Zahl', 'date' => 'Datum',
    'email' => 'E-Mail', 'tel' => 'Telefon', 'select' => 'Auswahl', 'checkbox' => 'Ja/Nein',
];
const FIELD_SCOPES = ['kid' => 'pro Kind', 'family' => 'pro Familie'];

/** Felder eines Bereichs ('kid' oder 'family'). */
function form_fields(string $scope, bool $activeOnly = true): array
{
    $st = db()->prepare('SELECT * FROM form_fields WHERE scope = ?' . ($activeOnly ? ' AND active = 1' : '') . ' ORDER BY sort, id');
    $st->execute([$scope]);
    return $st->fetchAll();
}

/** JSON aus families.extra / kids.extra lesen. */
function extra_values(?string $json): array
{
    $v = json_decode((string)$json, true);
    return is_array($v) ? $v : [];
}

/** Auswahl-Optionen: eine pro Zeile oder durch Komma getrennt. */
function field_options(array $f): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\R|,/', (string)$f['options'])), fn($o) => $o !== ''));
}

/**
 * Eingabefelder ausgeben. $name z.B. "extra" → extra[<id>], oder "kidextra[0]" → kidextra[0][<id>].
 */
function render_fields(array $fields, array $values, string $name, string $idPrefix): void
{
    foreach ($fields as $f) {
        $id = $idPrefix . '-' . (int)$f['id'];
        $n = $name . '[' . (int)$f['id'] . ']';
        $v = (string)($values[$f['id']] ?? '');
        $req = $f['required'] ? ' required' : '';
        $label = e($f['label']) . ($f['required'] ? '' : ' <span class="note">(freiwillig)</span>');
        if ($f['type'] === 'checkbox') {
            echo '<label class="switch"><span><b>' . e($f['label']) . '</b>' . ($f['help'] !== '' ? '<br><span class="note">' . e($f['help']) . '</span>' : '') . '</span>'
                . '<input type="hidden" name="' . e($n) . '" value=""><input type="checkbox" id="' . e($id) . '" name="' . e($n) . '" value="ja"' . ($v === 'ja' ? ' checked' : '') . $req . '></label>';
            continue;
        }
        echo '<label for="' . e($id) . '">' . $label . '</label>';
        if ($f['type'] === 'textarea') {
            echo '<textarea id="' . e($id) . '" name="' . e($n) . '" rows="2" maxlength="1000"' . $req . '>' . e($v) . '</textarea>';
        } elseif ($f['type'] === 'select') {
            echo '<select id="' . e($id) . '" name="' . e($n) . '"' . $req . '><option value="">– bitte wählen –</option>';
            foreach (field_options($f) as $o) echo '<option' . ($o === $v ? ' selected' : '') . '>' . e($o) . '</option>';
            echo '</select>';
        } else {
            echo '<input type="' . e($f['type']) . '" id="' . e($id) . '" name="' . e($n) . '" value="' . e($v) . '" maxlength="200"' . $req . '>';
        }
        if ($f['help'] !== '') echo '<p class="note">' . e($f['help']) . '</p>';
    }
}

/** Eingaben aus dem Formular übernehmen (nur bekannte Felder, gekürzt). Bestehende Werte anderer Felder bleiben. */
function read_fields(array $fields, array $input, array $old = []): array
{
    foreach ($fields as $f) {
        if (!array_key_exists($f['id'], $input) && !array_key_exists((string)$f['id'], $input)) continue;
        $v = trim(mb_substr((string)($input[$f['id']] ?? ''), 0, 1000));
        if ($f['type'] === 'select' && $v !== '' && !in_array($v, field_options($f), true)) $v = '';
        if ($f['type'] === 'checkbox') $v = $v === 'ja' ? 'ja' : '';
        $old[(int)$f['id']] = $v;
    }
    return $old;
}

/** Fehlende Pflichtfelder (Namen). */
function missing_fields(array $fields, array $values): array
{
    $miss = [];
    foreach ($fields as $f) {
        if ($f['required'] && trim((string)($values[$f['id']] ?? '')) === '') $miss[] = $f['label'];
    }
    return $miss;
}

/** Werte als Liste «Label: Wert» zur Anzeige. */
function field_summary(array $fields, array $values): array
{
    $out = [];
    foreach ($fields as $f) {
        $v = (string)($values[$f['id']] ?? '');
        if ($v !== '') $out[$f['label']] = $v;
    }
    return $out;
}

function signup_link(array $s): string
{
    return base_url() . '/erfassen.php?t=' . $s['token'];
}
