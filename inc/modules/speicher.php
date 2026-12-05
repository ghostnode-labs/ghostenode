<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🗄 Zusatzspeicher (ghostnode speicher, Block „gn-speicher“ im Root-Script): ausgelagerte Bereiche liegen auf einer Storage Box.
 * Öffentliche Seiten (z. B. fdroid.php) fragen hier nur, ob ein Bereich gerade nicht erreichbar ist, und zeigen dann einen ruhigen Hinweis
 * statt einer leeren Seite. Quelle: status.json des Root-Agents (Feld „speicher“, ohne Geheimnisse). Kein Agent → nie „nicht erreichbar“.
 */

/** Stand des Zusatzspeichers aus status.json (nur „speicher“) oder null */
function speicher_status(): ?array {
    static $cache = null, $done = false;
    if ($done) return $cache;
    $done = true;
    $f = (defined('SV_DIR') ? (string)SV_DIR : '/var/lib/ghostnode') . '/status.json';
    if (!@is_readable($f)) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    $cache = is_array($j) && is_array($j['speicher'] ?? null) ? $j['speicher'] : null;
    return $cache;
}
/** ist der Bereich ausgelagert, aber gerade nicht eingehängt? (dann sind seine Dateien nicht lesbar) */
function speicher_bereich_down(string $name, ?array $sp = null): bool {
    $sp = $sp ?? speicher_status();
    if (!$sp || empty($sp['configured'])) return false;
    foreach ((array)($sp['bereiche'] ?? []) as $b) {
        if (is_array($b) && ($b['name'] ?? '') === $name) return !empty($b['active']) && empty($b['mounted']);
    }
    return false;
}
