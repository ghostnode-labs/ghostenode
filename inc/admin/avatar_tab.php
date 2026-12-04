<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale 9.6 – „🖼 Profilbilder“ (Recht avatars.moderate): gemeldete Profilbilder prüfen, entfernen (zurück auf den Geistling,
 * Grund Pflicht – die Person sieht ihn in „Mein Bereich“) oder Meldungen abweisen; Bild eines Kontos auch ohne Meldung entfernen.
 * Logik: inc/modules/avatar.php (prüft das Recht selbst noch einmal). Alles steht im Protokoll.
 */
require_once __DIR__ . '/../modules/avatar.php';

const AV_ADMIN_TABS = ['avatars' => ['🖼', 'Profilbilder', 'avatars.moderate']];
const AV_ADMIN_ACTIONS = ['avm_remove' => 'avatars.moderate', 'avm_dismiss' => 'avatars.moderate'];

function admin_av_post(string $act, array $in): string {
    $me = current_user() ?? [];
    try {
        $uid = (int)($in['uid'] ?? 0);
        if ($uid <= 0 && ($name = trim((string)($in['who'] ?? ''))) !== '') {
            $st = site_db()->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?) OR id = ?');
            $st->execute([ltrim($name, '@#'), ctype_digit(ltrim($name, '#')) ? (int)ltrim($name, '#') : 0]);
            $uid = (int)$st->fetchColumn();
        }
        if ($uid <= 0 || !user_load($uid)) throw new AvError('Konto nicht gefunden.');
        if ($act === 'avm_remove') return av_mod_remove($uid, $me, (string)($in['reason'] ?? ''));
        if ($act === 'avm_dismiss') return av_mod_dismiss($uid, $me);
    } catch (AvError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_av_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $open = av_reports_open(200);
    $form = fn(string $act, int $uid) => '<form method="POST" action="admin.php?tab=avatars" class="avm-f"><input type="hidden" name="tab" value="avatars"><input type="hidden" name="action" value="' . $act . '"><input type="hidden" name="uid" value="' . $uid . '">';
    echo '<style>.avm-row{display:grid;grid-template-columns:72px minmax(0,1fr);gap:12px;padding:12px 0;border-bottom:1px solid var(--border-color)}.avm-row img{width:72px;height:72px;border-radius:50%;object-fit:cover;background:#0b121b}'
        . '.avm-row ul{margin:4px 0 8px;padding-left:18px;font-size:.85rem}.avm-acts{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.avm-f{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0}'
        . '.avm-f input[type=text]{min-height:32px;min-width:200px;flex:1}.avm-f .btn{min-height:32px}@media (pointer:coarse){.avm-f .btn,.avm-f input[type=text]{min-height:44px}}</style>';
    echo '<div class="grid"><div class="panel sz-xl"><div class="panel-title"><span>// Gemeldete Profilbilder (' . count($open) . ')</span></div>';
    if (!$open) echo '<p class="muted">Keine offenen Meldungen. 🎉</p>';
    foreach ($open as $r) {
        echo '<div class="avm-row"><img src="' . $h(user_avatar_url($r['user_id'], 128)) . '" width="72" height="72" alt="Gemeldetes Profilbild von ' . $h($r['name']) . '"><div>'
            . '<b>' . $h($r['name']) . '</b> <small class="muted">#' . (int)$r['user_id'] . ' · ' . count($r['reports']) . ' Meldung(en)</small><ul>';
        foreach (array_slice($r['reports'], 0, 8) as $rp) echo '<li>' . $h($rp['reason']) . ($rp['note'] !== '' ? ' – „' . $h($rp['note']) . '“' : '') . ' <small class="muted">' . $h(date('d.m.Y H:i', $rp['created'])) . '</small></li>';
        echo '</ul><div class="avm-acts">' . $form('avm_remove', (int)$r['user_id']) . '<input type="text" name="reason" maxlength="200" required placeholder="Grund (sieht die Person)" aria-label="Grund für ' . $h($r['name']) . '">'
            . '<button class="btn btn-danger">🗑 Entfernen</button></form>' . $form('avm_dismiss', (int)$r['user_id']) . '<button class="btn">✓ Bild bleibt</button></form></div></div></div>';
    }
    echo '</div><div class="panel sz-xl"><div class="panel-title"><span>// Bild eines Kontos entfernen</span></div>'
        . '<form method="POST" action="admin.php?tab=avatars" class="avm-f"><input type="hidden" name="tab" value="avatars"><input type="hidden" name="action" value="avm_remove">'
        . '<input type="text" name="who" required placeholder="Benutzername oder #Nummer" aria-label="Benutzername oder Konto-Nummer">'
        . '<input type="text" name="reason" maxlength="200" required placeholder="Grund (sieht die Person)" aria-label="Grund"><button class="btn btn-danger">🗑 Entfernen</button></form>'
        . '<p class="muted small">Das Konto bekommt den Geistling in seiner Rollenfarbe. Die Person kann danach ein neues Bild wählen (Grenze: ' . AV_DAY_LIMIT . ' Wechsel in 24 Stunden). '
        . 'Profilbilder sind öffentlich – nie 18+. Mastodon und das Gameserver-Panel übernehmen die Änderung beim nächsten Abgleich (spätestens nach ein paar Minuten).</p></div></div>';
}
