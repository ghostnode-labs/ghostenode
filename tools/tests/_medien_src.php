<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Testhilfe (Quelltext-Prüfung) seit „Medien“ (Besitzerin 2026-12-07): die frühere nsfw.php ist medien.php (Tore, CSRF, Weiche)
 * + inc/modules/medien_nsfw.php (Aktionen/Seite im NSFW-Modus) + inc/modules/medien.php (Tore). nsfw.php leitet nur noch weiter.
 */
function medien_src(): string {
    $r = __DIR__ . '/../..';
    return (string)file_get_contents($r . '/medien.php') . "\n" . (string)file_get_contents($r . '/inc/modules/medien_nsfw.php') . "\n" . (string)file_get_contents($r . '/inc/modules/medien.php');
}
/**
 * Liegt die NSFW-Aktion $case hinter allen Toren? medien.php: angemeldet + CSRF (guard_post) → Weiche nur bei Modus „nsfw“ → medien_nsfw_api,
 * das selbst noch einmal den Modus prüft; der Modus „nsfw“ entsteht nur mit Recht nsfw.browse + Verified 18+ + Panik aus + Alter + Wahl.
 */
function medien_src_gated(string $case): bool {
    $r = __DIR__ . '/../..';
    $page = (string)file_get_contents($r . '/medien.php');
    $api = (string)file_get_contents($r . '/inc/modules/medien_nsfw.php');
    $mod = (string)file_get_contents($r . '/inc/modules/medien.php');
    $g = strpos($page, '} else guard_post();'); $w = strpos($page, "if (\$G['mode'] === 'nsfw') {"); $c = strpos($page, 'medien_nsfw_api($G, $act, $in)');
    $gate = str_contains($mod, "if (!in_array('nsfw.browse', (array)(\$u['permissions'] ?? []), true)) return false;") && str_contains($mod, 'return botsso_verified18($u);')
        && str_contains($mod, 'if (nx_panic_on()) return false;') && str_contains($mod, "'mode' => \$ok && \$age && medien_mode_stored(\$uid) === 'nsfw' ? 'nsfw' : 'sfw'");
    $m = strpos($api, "if (\$G['mode'] !== 'nsfw') throw"); $k = strpos($api, "case '" . $case . "':");
    return $gate && $g !== false && $w !== false && $c !== false && $g < $w && $w < $c && $m !== false && $k !== false && $m < $k && $k < strpos($api, "default:\n");
}
