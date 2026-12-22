<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity: Ansicht „Sprachräume“ (gchooks.php). „Wer ist da?“ füllt assets/js/gc-voice.js über voice_who (inc/modules/gcvoice.php),
// die Wahl des Namens läuft über priv_set (voice_show). Der Sprachraum im Browser folgt darunter aus community.php.
$gvPrev = !empty($me['preview']);
?>
<?php if ($gvPrev): ?><div class="gc-card sz-xl"><div class="bd"><p role="status">„Ansicht als Rolle“: Du siehst nur die Zahlen für diese Rolle, keine Namen.</p></div></div><?php endif; ?>
<div class="gc-card sz-m" id="a-voice" tabindex="-1" aria-labelledby="gv-h1"><div class="bd">
  <h3 id="gv-h1"><span aria-hidden="true">👥</span> Wer ist da?</h3>
  <p class="muted">Deine Sprachräume, Stand von jetzt. Namen siehst du nur, wenn die Person das so gewählt hat – alle anderen zählen nur mit.</p>
  <p id="gvState" role="status" aria-live="polite" hidden></p>
  <div id="gvList" aria-busy="true"><p class="muted">Lädt …</p></div>
</div></div>
<div class="gc-card sz-s" aria-labelledby="gv-h2"><div class="bd">
  <h3 id="gv-h2"><span aria-hidden="true">👁</span> Mein Name</h3>
  <fieldset class="gv-show" id="gvShow"<?= $gvPrev ? ' data-preview' : '' ?> aria-describedby="gvHint" disabled>
    <legend>Wer sieht meinen Namen in „Wer ist da?“</legend>
    <label><input type="radio" name="gvShow" value="none" checked> <span>Niemand – ich zähle nur mit (Standard)</span></label>
    <label><input type="radio" name="gvShow" value="friends"> <span>Freunde (ihr folgt euch gegenseitig)</span></label>
    <label><input type="radio" name="gvShow" value="channel"> <span>Alle, die den Kanal betreten dürfen</span></label>
  </fieldset>
  <p id="gvSaved" role="status" aria-live="polite"></p>
  <p class="gv-hint" id="gvHint">Wer selbst mit App oder Mumble verbunden ist, sieht dort alle Verbundenen – das ist in Mumble so eingebaut. Auch der Sprachraum im Browser zeigt nach dem Verbinden alle im Kanal.</p>
  <p class="muted">Gezählt wirst du immer. Wenn du jemanden blockiert hast oder blockiert wurdest, erscheint dein Name dort nicht. Eine Änderung gilt sofort.</p>
  <p class="muted">Wenn du VRChat verbindest, trennst oder wechselst, steht die Wahl wieder auf „Niemand“.</p>
</div></div>
<div class="gc-card sz-s" aria-labelledby="gv-h3"><div class="bd">
  <h3 id="gv-h3"><span aria-hidden="true">ℹ️</span> Gut zu wissen</h3>
  <ul class="gc-list">
    <li>„Hier beitreten“ wählt den Kanal im Sprachraum unten nur vor. Verbunden wirst du erst mit „Verbinden“.</li>
    <li>Das Mikrofon wird erst beim ersten Sprechen angefragt.</li>
    <li>Es gibt keinen Verlauf: Wer gegangen ist, verschwindet aus der Liste.</li>
    <li>Die Liste erneuert sich alle 15 Sekunden, solange die Seite sichtbar ist.</li>
  </ul>
</div></div>
