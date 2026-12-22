<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.6 „Mein Bereich“ → 🖼 Profilbild (me.php?tab=avatar). Darstellung; Logik in inc/modules/avatar.php.
 * Zuschnitt im Browser: assets/js/avatar-crop.js (eigene Umsetzung, kein Inline-Skript) – ohne Skript wird mittig quadratisch zugeschnitten.
 * Karten im 4er-Raster (sz-m / sz-xl), Bedienelemente ≥ 28 px (Touch 44 px), sichtbarer Fokus.
 */
require_once __DIR__ . '/avatar.php';

function av_me_view(array $me): void {
    $uid = (int)$me['id'];
    $st = av_state($uid);
    $left = av_changes_left($uid);
    $src = av_sources($uid);
    $rem = av_removed_notice($uid);
    $furl = '';
    if ($src['fursona']) { try { $furl = fh_avatar_url($uid); } catch (Throwable $e) { $furl = ''; } }
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $form = fn(string $act, string $extra = '') => '<form method="POST" action="me.php?tab=avatar"' . $extra . '><input type="hidden" name="tab" value="avatar"><input type="hidden" name="action" value="' . $act . '">';
    $dis = $left <= 0 ? ' disabled' : '';
    echo '<style>' . AV_ME_CSS . '</style>';
    echo '<div class="grid av-grid">';

    // 1) aktuelles Bild
    echo '<section class="card sz-m av-card" aria-labelledby="av-now"><h3 id="av-now">' . gn_img('medien', 22) . ' Dein Profilbild</h3><div class="av-now">'
        . '<img class="av-big" src="' . $h(user_avatar_url($uid, 512)) . '" width="128" height="128" alt="Dein aktuelles Profilbild">'
        . '<img class="av-mid" src="' . $h(user_avatar_url($uid, 128)) . '" width="64" height="64" alt="">'
        . '<img class="av-sm" src="' . $h(user_avatar_url($uid, 64)) . '" width="32" height="32" alt="">'
        . '<div class="av-meta"><b>' . $h(AV_SOURCES[$st['source']] ?? $st['source']) . '</b><span class="muted">Noch ' . $left . ' von ' . AV_DAY_LIMIT . ' Wechseln in 24 Stunden.</span></div></div>';
    if ($rem) echo '<p class="av-warn" role="status">' . gn_ui('warnung') . ' Die Moderation hat dein letztes Bild am ' . $h(date('d.m.Y', $rem['at'])) . ' entfernt. Grund: ' . $h($rem['reason']) . '</p>';
    if ($st['file'] !== '') echo $form('av_reset') . '<button class="btn">Zurück zum Geistling</button></form>';
    echo '</section>';

    // 2) eigenes Bild hochladen + zuschneiden
    echo '<section class="card sz-m av-card" aria-labelledby="av-up"><h3 id="av-up">' . gn_img('ghostdrop', 22) . ' Eigenes Bild</h3>'
        . $form('av_upload', ' enctype="multipart/form-data" id="av-form"')
        . '<input type="hidden" name="cx" value="0"><input type="hidden" name="cy" value="0"><input type="hidden" name="cs" value="0"><input type="hidden" name="src" value="upload">'
        . '<label class="av-file"><span>Bild wählen (PNG, JPG, WebP oder GIF, höchstens 5 MB)</span><input type="file" name="avatar" accept="image/png,image/jpeg,image/webp,image/gif" required' . $dis . '></label>'
        . '<div class="av-crop" hidden><div class="av-stage" tabindex="0" role="application" aria-label="Zuschnitt: mit den Pfeiltasten verschieben, mit Plus und Minus zoomen"><img alt="Vorschau des gewählten Bildes"><div class="av-box" aria-hidden="true"></div></div>'
        . '<label class="av-zoom">Zoom <input type="range" min="0" max="100" value="0" aria-label="Zoom"></label>'
        . '<p class="muted small">Ziehen oder Pfeiltasten verschieben den Ausschnitt, Plus/Minus und der Regler zoomen. Gespeichert wird ein Quadrat (512 × 512).</p></div>'
        . '<button class="btn btn-gold"' . $dis . '>Als Profilbild speichern</button></form>'
        . '<p class="muted small">Das Bild wird auf dem Server neu erstellt (WebP + PNG, Metadaten wie Ort und Kamera werden entfernt). Ohne JavaScript wird mittig quadratisch zugeschnitten.</p></section>';

    // 3) andere Quellen
    echo '<section class="card sz-m av-card" aria-labelledby="av-src"><h3 id="av-src">' . gn_img('update', 22) . ' Aus anderen Quellen</h3><div class="av-srcs">';
    echo '<div class="av-src"><span>Fursona (Furry Hub)</span>' . ($furl !== ''
        ? '<button type="button" class="btn" data-act="av-fursona" data-src="' . $h($furl) . '"' . $dis . '>Übernehmen</button>'
        : '<a class="btn" href="furhub.php?tab=avatar">Im Furry Hub zeichnen</a>') . '</div>';
    echo '<div class="av-src"><span>Discord</span>' . ($src['discord']
        ? $form('av_source') . '<input type="hidden" name="src" value="discord"><button class="btn"' . $dis . '>Übernehmen</button></form>'
        : '<a class="btn" href="admin.php?tab=account&amp;k=verknuepfungen#dlink">Discord verbinden</a>') . '</div>';
    echo '<div class="av-src"><span>VRChat</span>' . ($src['vrchat']
        ? $form('av_source') . '<input type="hidden" name="src" value="vrchat"><button class="btn"' . $dis . '>Übernehmen</button></form>'
        : '<a class="btn" href="nexus.php">VRChat verbinden</a>') . '</div>';
    echo '</div><p class="muted small">Übernommen wird eine Kopie – spätere Änderungen bei Discord oder VRChat kommen nicht automatisch nach. Jede Übernahme zählt als Wechsel.</p></section>';

    // 4) wo es erscheint
    echo '<section class="card sz-m av-card" aria-labelledby="av-where"><h3 id="av-where">' . gn_img('domains', 22) . ' Wo erscheint es?</h3><ul class="av-list">'
        . '<li>Menü oben, Zentrale, Postfach, Nexus Web und dein öffentliches Profil</li><li>Mastodon und Gameserver-Panel (wenn du dort mit GhostID angemeldet bist)</li>'
        . '<li>Apps mit „Mit GhostID anmelden“ und die VRC-Nexus-App</li></ul>'
        . '<p class="muted small"><b>GhostNode ist die einzige Quelle:</b> Bilder, die du direkt in Mastodon oder im Panel änderst, werden beim nächsten Abgleich wieder durch dieses Bild ersetzt. '
        . 'Profilbilder sind öffentlich sichtbar – <b>nie 18+</b>. Gemeldete Bilder prüft die Moderation und kann sie entfernen.</p></section>';
    echo '</div><script src="assets/js/avatar-crop.js" defer></script>';
}

const AV_ME_CSS = '.av-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:14px}'
    . '.av-grid>.sz-s{grid-column:span 1}.av-grid>.sz-m{grid-column:span 2}.av-grid>.sz-l{grid-column:span 3}.av-grid>.sz-xl{grid-column:1 / -1}'
    . '@media (max-width:979px){.av-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.av-grid>.sz-l{grid-column:1 / -1}}@media (max-width:519px){.av-grid{grid-template-columns:minmax(0,1fr)}.av-grid>*{grid-column:1 / -1 !important}}'
    . '.av-card{border:1px solid var(--border-color);background:var(--panel-bg);padding:16px 18px;min-width:0;box-sizing:border-box}'
    . '.av-card h3{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:1px}'
    . '.av-now{display:flex;flex-wrap:wrap;align-items:flex-end;gap:14px;margin-bottom:10px}.av-now img{border-radius:50%;border:2px solid var(--border-color);background:#0b121b}'
    . '.av-big{width:128px;height:128px}.av-mid{width:64px;height:64px}.av-sm{width:32px;height:32px}.av-meta{display:flex;flex-direction:column;gap:4px;min-width:160px;flex:1}'
    . '.av-warn{color:var(--accent-gold);font-size:.85rem}.av-file{display:flex;flex-direction:column;gap:6px;margin:4px 0 10px;font-size:.85rem;color:var(--text-muted)}'
    . '.av-file input{min-height:32px}.av-crop{margin:0 0 10px}.av-stage{position:relative;width:min(320px,100%);aspect-ratio:1;overflow:hidden;background:#04060a;border:1px solid var(--border-color);touch-action:none;cursor:move;user-select:none}'
    . '.av-stage:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}.av-stage img{position:absolute;left:0;top:0;transform-origin:0 0;max-width:none;pointer-events:none}'
    . '.av-box{position:absolute;inset:0;border-radius:50%;box-shadow:0 0 0 999px rgba(4,6,9,.55);border:2px solid var(--accent-cyan);pointer-events:none}'
    . '.av-zoom{display:flex;align-items:center;gap:10px;margin:8px 0;font-size:.85rem;color:var(--text-muted)}.av-zoom input{flex:1;min-height:28px}'
    . '.av-srcs{display:flex;flex-direction:column;gap:8px}.av-src{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;padding:6px 0;border-bottom:1px solid var(--border-color)}'
    . '.av-src form{margin:0}.av-card .btn{min-height:32px}.av-list{margin:0 0 8px;padding-left:18px;font-size:.9rem;line-height:1.5}.small{font-size:.8rem}'
    . '@media (pointer:coarse){.av-card .btn,.av-file input,.av-zoom input{min-height:44px}}@media (prefers-reduced-motion:reduce){.av-stage img{transition:none}}';
