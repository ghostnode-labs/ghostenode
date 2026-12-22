<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Bedien-Zeichen (Besitzerin 2026-12-22: keine Emojis als Symbole): kleine einfarbige Zeichen in Textfarbe aus dem Sprite assets/img/ui.svg
 * (Generator tools/build-ui-icons.php, Gegenstück im Browser: assets/js/ui-icons.js). Immer Schmuck neben Text (aria-hidden);
 * steht ein Zeichen allein in einem Knopf, braucht der Knopf title oder aria-label.
 */
function gn_ui(string $name, string $class = ''): string {
    static $v = null;
    $v ??= (int)@filemtime(dirname(__DIR__, 2) . '/assets/img/ui.svg');
    $h = static fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<svg class="gn-ui' . ($class !== '' ? ' ' . $h($class) : '') . '" width="1em" height="1em" aria-hidden="true" focusable="false"><use href="assets/img/ui.svg?v=' . $v . '#' . $h($name) . '"></use></svg>';
}
