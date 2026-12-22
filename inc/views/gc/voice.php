<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity: Ansicht „Sprachräume“ (gchooks.php). „Wer ist da?“ füllt assets/js/gc-voice.js über voice_who (inc/modules/gcvoice.php),
// die Wahl des Namens läuft über priv_set (voice_show). Der Sprachraum im Browser folgt darunter aus community.php.
$gvPrev = !empty($me['preview']);
// „Code für Mumble-Programm“: nur, wenn die Regel der Sprachräume es diesem Konto erlaubt – sonst steht nichts davon in der Seite
require_once __DIR__ . '/../../modules/voiceext.php';
$gvExt = false;
try { $gvExt = vx_visible($me); } catch (Throwable $e) { error_log('voiceext: ' . get_class($e)); }
?>
<?php if ($gvPrev): ?><div class="gc-card sz-xl"><div class="bd"><p role="status">„Ansicht als Rolle“: Du siehst nur die Zahlen für diese Rolle, keine Namen.</p></div></div><?php endif; ?>
<div class="gc-card sz-m" id="a-voice" tabindex="-1" aria-labelledby="gv-h1"><div class="bd">
  <h3 id="gv-h1"><span aria-hidden="true"><?= gn_emoji_img('👥', 22) ?></span> Wer ist da?</h3>
  <p class="muted">Deine Sprachräume, Stand von jetzt. Namen siehst du nur, wenn die Person das so gewählt hat – alle anderen zählen nur mit.</p>
  <p id="gvState" role="status" aria-live="polite"></p>
  <div id="gvList" aria-busy="true"><p class="muted">Lädt …</p></div>
</div></div>
<div class="gc-card sz-s" aria-labelledby="gv-h2"><div class="bd">
  <h3 id="gv-h2"><span aria-hidden="true"><?= gn_emoji_img('👁', 22) ?></span> Mein Name</h3>
  <fieldset class="gv-show" id="gvShow"<?= $gvPrev ? ' data-preview' : '' ?> aria-describedby="gvHint" disabled>
    <legend>Wer sieht meinen Namen in „Wer ist da?“</legend>
    <label><input type="radio" name="gvShow" value="none"> <span>Niemand – ich zähle nur mit (Standard)</span></label>
    <label><input type="radio" name="gvShow" value="friends"> <span>Freunde (ihr folgt euch gegenseitig)</span></label>
    <label><input type="radio" name="gvShow" value="channel"> <span>Alle, die den Kanal betreten dürfen</span></label>
  </fieldset>
  <p id="gvSaved" role="status" aria-live="polite"></p>
  <p class="gv-hint" id="gvHint">Wer selbst mit App oder Mumble verbunden ist, sieht dort alle Verbundenen – das ist in Mumble so eingebaut. Auch der Sprachraum im Browser zeigt nach dem Verbinden alle im Kanal.</p>
  <p class="muted">Gezählt wirst du immer. Hat eine Person die andere blockiert, seht ihr eure Namen hier gegenseitig nicht. Eine Änderung gilt sofort.</p>
  <p class="muted">Wenn du VRChat verbindest, trennst oder wechselst, steht die Wahl wieder auf „Niemand“.</p>
</div></div>
<div class="gc-card sz-s" aria-labelledby="gv-h3"><div class="bd">
  <h3 id="gv-h3"><span aria-hidden="true"><?= gn_emoji_img('ℹ️', 22) ?></span> Gut zu wissen</h3>
  <ul class="gc-list">
    <li>„Hier beitreten“ wählt den Kanal im Sprachraum unten nur vor. Verbunden wirst du erst mit „Verbinden“.</li>
    <li>Das Mikrofon wird erst beim ersten Sprechen angefragt.</li>
    <li>Es gibt keinen Verlauf: Wer gegangen ist, verschwindet aus der Liste.</li>
    <li>Die Liste erneuert sich alle 15 Sekunden, solange die Seite sichtbar ist.</li>
  </ul>
</div></div>
<?php if ($gvExt): ?>
<div class="gc-card sz-xl gv-ext" id="gvExt" aria-labelledby="gv-h4"><div class="bd">
  <h3 id="gv-h4"><span aria-hidden="true"><?= gn_emoji_img('🔑', 22) ?></span> Code für Mumble-Programm</h3>
  <p class="muted">Für ein gewöhnliches Mumble-Programm, z. B. unter Linux oder auf dem iPhone. Der Code gilt 5 Minuten und für eine Anmeldung.</p>
  <ul class="gc-list">
    <li>Nach jeder Trennung brauchst du einen neuen Code.</li>
    <li>Pro Konto geht nur eine Verbindung: Verbindest du dich mit Mumble, wird deine Verbindung in VRC Nexus oder im Browser getrennt – und umgekehrt.</li>
    <li>In Mumble fragt das Programm nach dem Passwort: Dort fügst du den Code ein. Ist Mumble schon mit dem Server verbunden, trenne zuerst.</li>
    <li>Aufnehmen nur mit Zustimmung aller.</li>
    <li>Gib den Code niemandem: Wer ihn hat, ist unter deinem Namen im Sprachraum.</li>
    <li>Du findest dort nur Räume, die es auch im Browser gibt.</li>
  </ul>
  <p><button type="button" class="btn" id="gvxGet">Code holen</button></p>
  <p id="gvxState" role="status" aria-live="polite"></p>
  <div id="gvxOut" hidden>
    <dl class="gv-dl">
      <dt id="gvxL1">Server</dt><dd><input type="text" id="gvxHost" readonly aria-labelledby="gvxL1" data-no-i18n><button type="button" class="btn" data-copy="gvxHost" aria-describedby="gvxL1">Kopieren</button></dd>
      <dt id="gvxL2">Port</dt><dd><input type="text" id="gvxPort" readonly aria-labelledby="gvxL2" data-no-i18n><button type="button" class="btn" data-copy="gvxPort" aria-describedby="gvxL2">Kopieren</button></dd>
      <dt id="gvxL3">Benutzername</dt><dd><input type="text" id="gvxUser" readonly aria-labelledby="gvxL3" data-no-i18n><button type="button" class="btn" data-copy="gvxUser" aria-describedby="gvxL3">Kopieren</button></dd>
      <dt id="gvxL4">Code (Passwort)</dt><dd><input type="text" id="gvxPass" readonly aria-labelledby="gvxL4" autocomplete="off" spellcheck="false" data-no-i18n><button type="button" class="btn btn-gold" data-copy="gvxPass" aria-describedby="gvxL4">Kopieren</button></dd>
    </dl>
    <p class="muted" id="gvxLeft"></p>
    <p><button type="button" class="btn" id="gvxOpen">In Mumble öffnen</button></p>
    <p class="muted">Klappt „In Mumble öffnen“ nicht, kopiere die Angaben von Hand.</p>
  </div>
</div></div>
<?php endif; ?>
