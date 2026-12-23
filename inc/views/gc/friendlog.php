<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GhostCommunity: Ansicht „Freundes-Log“ (gchooks.php). Inhalte füllt assets/js/gc-friendlog.js über flog_* (inc/modules/gcfriendlog.php).
$flPrev = !empty($me['preview']);
?>
<?php if ($flPrev): ?><div class="gc-card sz-xl"><div class="bd"><p role="status">„Ansicht als Rolle“: Du kannst hier nur lesen und Einwilligungen ausschalten.</p></div></div><?php endif; ?>
<div class="gc-card sz-m" id="a-friendlog" tabindex="-1" aria-labelledby="fl-h1"><div class="bd">
  <h3 id="fl-h1"><span aria-hidden="true"><?= gn_emoji_img('📜', 22) ?></span> Freundes-Log</h3>
  <form class="gc-form" id="flMine" novalidate>
    <label class="gc-chk"><input type="checkbox" id="fl-log_on" data-fl="log_on" aria-describedby="fl-d1" disabled> <span>Freundes-Log führen</span></label>
    <p class="muted" id="fl-d1">Aufgeschrieben wird erst ab dem Einschalten, nichts wird nachgetragen. Beim Ausschalten wird dein Log sofort gelöscht.</p>
    <label for="fl-log_days">Aufbewahrung (höchstens 500 Einträge)</label>
    <select id="fl-log_days" data-fl="log_days" disabled>
      <option value="30">30 Tage</option><option value="90">90 Tage</option><option value="365">365 Tage</option>
    </select>
  </form>
  <p class="muted">Wenn du VRChat verbindest, trennst oder wechselst, enden deine Einwilligungen. Das laufende Log wird dann gelöscht und du wirst neu gefragt.</p>
</div></div>
<div class="gc-card sz-m" aria-labelledby="fl-h2"><div class="bd">
  <h3 id="fl-h2"><span aria-hidden="true"><?= gn_emoji_img('👁️', 22) ?></span> Was andere sehen</h3>
  <form class="gc-form" novalidate>
    <label class="gc-chk"><input type="checkbox" id="fl-follow_visible" data-fl="follow_visible" aria-describedby="fl-d2" disabled> <span>Leute sehen, dass ich ihnen neu folge</span></label>
    <p class="muted" id="fl-d2">Dann steht in ihrem Log, dass du ihnen folgst – nur wenn sie selbst eins führen. Folgt ihr euch gegenseitig, steht die Freundschaft auch ohne diesen Schalter im Log von euch beiden.</p>
    <label class="gc-chk"><input type="checkbox" id="fl-meet_on" data-fl="meet_on" aria-describedby="fl-d3" disabled> <span>Gemeinsame Events merken</span></label>
    <p class="muted" id="fl-d3">Nur wenn ihr befreundet seid, beide das eingeschaltet und beide zugesagt habt. Notiert wird die Zusage, nicht ob jemand da war. Pride-Events und Events aus Safe-Space-Clubs werden nie notiert.</p>
  </form>
  <p class="muted">Im Log steht nie, dass dir jemand nicht mehr folgt oder dich blockiert hat. Blockieren löscht die Einträge übereinander auf beiden Seiten.</p>
</div></div>
<div class="gc-card sz-xl" aria-labelledby="fl-h3"><div class="bd">
  <h3 id="fl-h3"><span aria-hidden="true"><?= gn_emoji_img('🕘', 22) ?></span> Verlauf</h3>
  <div class="gc-row fl-tools">
    <label for="flFilter">Anzeigen</label>
    <select id="flFilter" class="fl-select">
      <option value="">Alles</option><option value="friend">Neue Freundschaften</option><option value="follow_out unfollow_out">Ich folge</option>
      <option value="follow_in">Folgt mir</option><option value="meet">Events</option>
    </select>
    <button type="button" class="btn" id="flClear" disabled>Alles löschen</button>
  </div>
  <div id="flList" aria-busy="true"><p class="muted">Lädt …</p></div>
</div></div>
