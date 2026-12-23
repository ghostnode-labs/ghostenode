<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity: Ansicht „Gemeinsames Netzwerk“ (gchooks.php). Inhalte füllt assets/js/gc-net.js über net_get (inc/modules/gcnetwork.php).
// Die Liste ist die Bedienung; das Netzbild ist nur Anschauung (aria-hidden).
$gnPrev = !empty($me['preview']);
?>
<?php if ($gnPrev): ?><div class="gc-card sz-xl"><div class="bd"><p role="status">„Ansicht als Rolle“: Du kannst hier nur lesen und Einwilligungen ausschalten.</p></div></div><?php endif; ?>
<div class="gc-card sz-l" id="a-network" tabindex="-1" aria-labelledby="gn-h1"><div class="bd">
  <h3 id="gn-h1"><span aria-hidden="true"><?= gn_emoji_img('🕸️', 22) ?></span> Netz</h3>
  <p class="muted">Jeder Punkt ist eine Person aus deiner Freundesliste. Eine Linie heißt: Die beiden sind befreundet und zeigen ihre Verbindungen. Dieselben Angaben stehen in der Liste.</p>
  <div id="gnGraph" class="gn-graph" aria-hidden="true"></div>
  <p class="muted" id="gnNote" hidden></p>
</div></div>
<div class="gc-card sz-s gn-side" aria-labelledby="gn-h2"><div class="bd">
  <h3 id="gn-h2"><span aria-hidden="true"><?= gn_emoji_img('📋', 22) ?></span> Liste</h3>
  <div id="gnList" aria-busy="true"><p class="muted">Lädt …</p></div>
</div></div>
<div class="gc-card sz-xl" aria-labelledby="gn-h3"><div class="bd">
  <h3 id="gn-h3"><span aria-hidden="true"><?= gn_emoji_img('🔒', 22) ?></span> Deine Einwilligung</h3>
  <form class="gc-form" id="gnForm" novalidate>
    <label class="gc-chk"><input type="checkbox" id="gnOn"<?= $gnPrev ? ' data-preview' : '' ?> aria-describedby="gnState" disabled> <span>Meine Verbindungen im Netz gemeinsamer Freunde zeigen</span></label>
  </form>
  <p id="gnState" role="status"></p>
  <p class="muted">Eine Verbindung zwischen zwei Personen erscheint nur, wenn beide das eingeschaltet haben. Wenn du es einschaltest, sehen gemeinsame Freunde, mit wem aus ihrer Freundesliste du befreundet bist und in welchen gemeinsamen Clubs du bist. Du kannst es jederzeit wieder ausschalten.</p>
  <p class="muted">Wenn du VRChat verbindest, trennst oder wechselst, endet diese Einwilligung und du wirst neu gefragt.</p>
  <p class="muted">Geschützte Clubs, nicht gelistete Clubs, Safe-Space-Clubs und Clubs mit Pride-Events erscheinen hier nie. Andere sensible Clubs erkennen wir an Name und Beschreibung und lassen sie weg – das kann im Einzelfall einen übersehen. Das Netz wird bei jedem Öffnen neu berechnet und nicht gespeichert.</p>
</div></div>
