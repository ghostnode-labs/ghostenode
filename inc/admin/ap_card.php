<?php
/**
 * 9.2 Admin → System → 🐘 Fediverse (ActivityPub): global an/aus, „Authorized fetch“, Domain-Sperrliste,
 * Personen mit eingeschaltetem Fediverse-Profil, Zustell-Warteschlange mit Fehlern. Nur für den Inhaber (admin.php prüft role_is_system).
 * Aktionen: admin.php action=ap_save, do=toggle|authfetch|block|unblock|user_off|queue_clear|run (ap_admin_action()).
 */
require_once __DIR__ . '/../modules/activitypub.php';
require_once __DIR__ . '/konto_pages.php';   // Rücksprung auf die Unterseite „Föderation“ (kp_back)

function ap_admin_card(): void {
    try { $o = ap_admin_overview(); } catch (Throwable $e) { echo '<div class="panel" id="activitypub"><div class="panel-title"><span>// 🐘 Fediverse (ActivityPub)</span></div><p class="muted small">Nicht verfügbar: ' . e($e->getMessage()) . '</p></div>'; return; }
    $f = fn(string $do, string $label, string $cls = '', string $extra = '', string $confirm = '') => '<form method="POST" style="display:inline"' . ($confirm !== '' ? ' onsubmit="return confirm(' . e(json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '><input type="hidden" name="tab" value="system">' . kp_back() . '<input type="hidden" name="action" value="ap_save"><input type="hidden" name="do" value="' . e($do) . '">' . $extra . '<button class="btn btn-sm ' . $cls . '">' . $label . '</button></form>';
    $live = count(array_filter($o['people'], fn($p) => $p['live']));
    echo '<div class="panel" id="activitypub"><div class="panel-title"><span>// 🐘 Fediverse (ActivityPub)</span><span class="muted small">' . ($o['enabled'] ? 'an' : 'aus') . ' · ' . $live . ' Profile · ' . (int)$o['queue']['n'] . ' in der Warteschlange</span></div>';
    echo '<p class="muted small">Personen, die es in „Mein Bereich → Fediverse“ einschalten, bekommen eine Adresse <code>@adresse@' . e(ap_host()) . '</code>. Nur öffentliche Profilfelder und ausdrücklich geteilte SFW-Beiträge – nie 18+, nie VRChat-IDs (außer dem freigegebenen Profil-Link). Fremde Inhalte werden nicht gespeichert (Version 1). Zustellung über die Aufgabe „Fediverse (ActivityPub)“.</p>';
    echo $f('toggle', $o['enabled'] ? 'Ausschalten' : 'Einschalten', $o['enabled'] ? 'btn-danger' : 'btn-gold', '', $o['enabled'] ? 'ActivityPub ausschalten? Profile und Beiträge werden dann nicht mehr ausgeliefert.' : '') . ' ';
    echo $f('authfetch', '🔏 Authorized fetch: ' . ($o['authfetch'] ? 'an' : 'aus'), '', '') . ' ';
    if ($o['enabled']) echo $f('run', '▶ Jetzt zustellen') . ' <small class="muted">Adresse: <code>' . e($o['base']) . '</code></small>';
    // Personen
    echo '<h4 class="small" style="margin:12px 0 4px">Personen mit Fediverse-Profil</h4>';
    if (!$o['people']) echo '<p class="muted small">Noch niemand.</p>';
    foreach ($o['people'] as $p)
        echo '<div class="stor"><span>' . ($p['live'] ? '🟢' : '⚪') . ' <b>@' . e($p['slug']) . '</b> <small class="muted">' . e($p['username']) . '</small></span><span class="small muted">' . (int)$p['followers'] . ' Follower · ' . (int)$p['pending'] . ' Anfragen' . ($p['live'] ? '' : ' · nicht ausgeliefert (privat/gesperrt/aus)') . '</span>'
           . '<span class="tools">' . $f('user_off', 'Ausschalten', 'btn-danger', '<input type="hidden" name="uid" value="' . (int)$p['uid'] . '">', 'Fediverse-Profil von @' . $p['slug'] . ' ausschalten? Alle Follower bekommen ein Delete.') . '</span></div>';
    // Sperren
    echo '<h4 class="small" style="margin:12px 0 4px">Gesperrte Instanzen</h4>';
    foreach ($o['blocks'] as $b)
        echo '<div class="stor"><span>⛔ <b>' . e($b['value']) . '</b> <small class="muted">' . e($b['kind'] === 'actor' ? 'Actor' : 'Domain') . '</small></span><span class="small muted">' . e($b['reason']) . ' · ' . e(date('d.m.Y', (int)$b['at'])) . '</span><span class="tools">'
           . $f('unblock', '×', '', '<input type="hidden" name="kind" value="' . e($b['kind']) . '"><input type="hidden" name="value" value="' . e($b['value']) . '">') . '</span></div>';
    echo '<form method="POST" style="display:flex;gap:6px;margin-top:6px;flex-wrap:wrap"><input type="hidden" name="tab" value="system">' . kp_back() . '<input type="hidden" name="action" value="ap_save"><input type="hidden" name="do" value="block">'
       . '<input name="value" placeholder="spam.example" aria-label="Domain sperren" required style="flex:1;min-width:160px"><input name="reason" placeholder="Grund" aria-label="Grund der Sperre" style="flex:1;min-width:160px"><button class="btn btn-sm btn-danger">⛔ Sperren</button></form>';
    // Warteschlange
    $q = $o['queue'];
    echo '<h4 class="small" style="margin:12px 0 4px">Zustellung</h4><p class="small muted">' . (int)$q['n'] . ' offen · ' . (int)$q['failing'] . ' mit Fehlern' . ($q['oldest'] ? ' · älteste ' . e(date('d.m. H:i', (int)$q['oldest'])) : '') . ' · Wiederholung nach 1 min → 5 min → 30 min → 2 h → 12 h → 24 h, nach 3 Tagen verworfen.</p>';
    foreach ($o['errors'] as $er)
        echo '<div class="stor"><span>⚠ <b>' . e($er['host']) . '</b> <small class="muted">' . e($er['kind']) . '</small></span><span class="small muted">' . (int)$er['tries'] . '× · nächster Versuch ' . e(date('d.m. H:i', (int)$er['next_at'])) . ' · ' . e($er['last_error']) . '</span></div>';
    if ($q['failing']) echo $f('queue_clear', 'Fehlgeschlagene verwerfen', '', '', 'Alle fehlgeschlagenen Zustellungen verwerfen?');
    echo '</div>';
}
