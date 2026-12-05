<?php
// Installations-Assistent: Die Web-App auf iPhone und Android wie eine App auf den Home-Bildschirm legen.
// assets/app.js erkennt Gerät und Browser und zeigt den passenden Teil (oder nichts, wenn schon installiert).

declare(strict_types=1);

/**
 * $link: Adresse, die auf dem Home-Bildschirm landen soll (Eltern: persönlicher Link).
 * $prompt: kurze Einladung oben auf der Startseite (mit «Später»), sonst die Rubrik in den Einstellungen.
 */
function install_card(string $link, bool $prompt = false, bool $formal = true): void
{
    $du = !$formal;
    $share = '<svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12M7.5 7.5 12 3l4.5 4.5M5 11v8.5A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V11" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    $plus = '<svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="3.5" width="17" height="17" rx="4" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 8v8M8 12h8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
    ?>
<div class="card stack installcard" data-install="<?= $prompt ? 'prompt' : 'settings' ?>" hidden>
  <div class="row between nowrap"><h3>📲 App auf dem Handy</h3><?php if ($prompt): ?><button type="button" class="linkbtn note" data-install-dismiss>Später</button><?php else: ?><button type="button" class="btn ghost small" data-install-toggle aria-expanded="false" hidden>Anzeigen</button><?php endif ?></div>
  <div class="stack" data-install-body>
  <p class="note" data-istate="android android-manual ios-safari ios-other inapp desktop"><?= $du ? 'Leg' : 'Legen Sie' ?> <?= e(app_short_name()) ?> mit dem Klub-Logo auf den Home-Bildschirm. Dann <?= $du ? 'öffnest du' : 'öffnen Sie' ?> es wie eine App mit einem Tipp, ohne Link suchen und ohne Login. Mitteilungen gehen auf dem iPhone nur so.</p>

  <div data-istate="android" hidden>
    <button type="button" class="btn" data-install-go>📲 App installieren</button>
  </div>
  <div data-istate="android-manual" hidden>
    <ol class="steps">
      <li>Oben rechts auf <b>⋮</b> (Menü) tippen</li>
      <li><b>«App installieren»</b> oder <b>«Zum Startbildschirm hinzufügen»</b> wählen</li>
      <li>Mit <b>«Installieren»</b> bestätigen. Das Logo erscheint auf dem Startbildschirm.</li>
    </ol>
  </div>
  <div data-istate="ios-safari" hidden>
    <ol class="steps">
      <li>Unten auf <b>⋯</b> und dann auf <b>Teilen</b> <?= $share ?> tippen <span class="note">(bei älteren iPhones direkt auf <?= $share ?>)</span></li>
      <li>Nach unten scrollen und <b>«Zum Home-Bildschirm»</b> <?= $plus ?> wählen</li>
      <li><b>«Als Web-App öffnen»</b> eingeschaltet lassen und oben rechts <b>«Hinzufügen»</b> tippen</li>
    </ol>
  </div>
  <div data-istate="ios-other" hidden>
    <ol class="steps">
      <li>In der Adresszeile auf <b>Teilen</b> <?= $share ?> tippen</li>
      <li><b>«Zum Home-Bildschirm»</b> <?= $plus ?> wählen (evtl. unter «Mehr»)</li>
      <li><b>«Hinzufügen»</b> tippen</li>
    </ol>
    <p class="note">Klappt es nicht? <?= $du ? 'Öffne' : 'Öffnen Sie' ?> den Link in <b>Safari</b>.</p>
  </div>
  <div data-istate="inapp" hidden>
    <p><b>Diese Seite ist in WhatsApp, Instagram oder Facebook geöffnet.</b> Von hier aus geht die Installation nicht.</p>
    <ol class="steps">
      <li>Oben rechts auf <b>⋯</b> oder <?= $share ?> tippen und <b>«In Safari öffnen»</b> bzw. <b>«Im Browser öffnen»</b> wählen</li>
      <li>Oder den Link kopieren und in Safari bzw. Chrome einfügen:</li>
    </ol>
  </div>
  <div data-istate="desktop" hidden>
    <p><?= $du ? 'Scanne' : 'Scannen Sie' ?> den Code mit der Handy-Kamera oder <?= $du ? 'schick dir' : 'schicken Sie sich' ?> den Link aufs Handy. Dort erscheint dann die Anleitung.</p>
    <?= qr_svg($link, 'QR-Code mit dem Link') ?>
  </div>
  <div class="row nowrap" data-istate="inapp desktop" hidden>
    <input type="text" id="instlink" class="grow linkfield" value="<?= e($link) ?>" readonly aria-label="Link">
    <button type="button" class="btn ghost small" data-copy="instlink">Kopieren</button>
  </div>
  </div>
</div>
<?php
}
