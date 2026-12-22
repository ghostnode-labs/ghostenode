<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Logo (Besitzerin 2026-12-22): der Wolfskopf ist immer das Logo für GhostCommunity und GhostSocials.
 * Dateien: assets/img/brand/wolf-{32,64,128,256,512}.{webp,png} (aus dem Original erzeugt, nur schwache Alpha-Reste entfernt).
 * Überall, wo sonst ein Emoji als Dienst-Symbol steht: gn_icon_html() – die Emojis in den Daten bleiben für reine Textstellen.
 */

const GN_WOLF_SIZES = [32, 64, 128, 256, 512];
/** Kennungen, unter denen GhostCommunity bzw. GhostSocials in Menüs und Listen geführt werden */
const GN_WOLF_KEYS = ['community.php', '@social', 'GhostCommunity', 'GhostSocials'];

function gn_is_wolf(string $key): bool { return in_array($key, GN_WOLF_KEYS, true); }

/** Kleinste vorhandene Größe, die mindestens $px hat */
function gn_wolf_size(int $px): int {
    foreach (GN_WOLF_SIZES as $s) if ($s >= $px) return $s;
    return 512;
}

/** Logo als <picture> (WebP, PNG als Rückfall, 2x für scharfe Bildschirme). $alt leer = Schmuck neben dem Namen. */
function gn_wolf_img(int $px, string $alt = '', string $class = ''): string {
    $a = gn_wolf_size($px); $b = gn_wolf_size($px * 2);
    $src = static fn(string $ext) => 'assets/img/brand/wolf-' . $a . '.' . $ext . ($b !== $a ? ' 1x, assets/img/brand/wolf-' . $b . '.' . $ext . ' 2x' : '');
    $h = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<picture class="gn-wolf-pic"><source type="image/webp" srcset="' . $src('webp') . '">'
        . '<img class="gn-wolf' . ($class !== '' ? ' ' . $h($class) : '') . '" src="assets/img/brand/wolf-' . $a . '.png"' . ($b !== $a ? ' srcset="' . $src('png') . '"' : '')
        . ' width="' . $px . '" height="' . $px . '" loading="eager" decoding="async" alt="' . $h($alt) . '" style="width:' . $px . 'px;height:' . $px . 'px;vertical-align:middle;object-fit:contain"></picture>';
}

require_once __DIR__ . '/pageicons.php';

/**
 * Symbol eines Menü-/Listeneintrags: Wolfskopf für GhostCommunity/GhostSocials, sonst das Seitenbild zum Schlüssel.
 * Ohne Schlüssel in der Liste bleibt nur ein bewusst gewähltes Emoji (eigene Seiten) stehen, sonst kommt das Standardbild.
 */
function gn_icon_html(string $icon, string $key, int $px = 20): string {
    if (gn_is_wolf($key)) return gn_wolf_img($px);
    $n = gn_img_key($key) ?? ($icon === '' || $icon === '📄' ? 'seite' : null);
    return $n !== null ? gn_img($n, $px) : htmlspecialchars($icon, ENT_QUOTES, 'UTF-8');
}
