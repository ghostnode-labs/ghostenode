<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Minderjährigenschutz für die Sicherung WEITERER Konten (inc/modules/sky_sicherung.php): der vorhandene Filter (searchblock.php sb_blocked,
 * nsfwbluesky.php nsfw_bsky_blocked mit der festen Liste) auf alle Texte, Alt-Texte, Tags und das Profil – auf JEDEN Datensatz, mit und ohne
 * Label (strenger als nur bei 18+-Labels, und ohne Abruf bei einem Moderationsdienst). Bilder/Videos eines betroffenen Datensatzes werden nicht
 * geladen; ist das Profil betroffen, wird das Konto abgelehnt. Nicht prüfbar = gesperrt. Läuft ohne Datenbank (auch im Dienst).
 */
require_once __DIR__ . '/searchblock.php';
require_once __DIR__ . '/nsfwbluesky.php';

/** Texte und Tags eines Datensatzes (verschachtelt) einsammeln */
function skys_filter_collect(mixed $v, array &$texts, array &$tags, string $key = '', int $depth = 0): void {
    if ($depth > 64) { $texts[] = "\xff"; return; }   // zu tief = nicht prüfbar
    if (is_string($v)) {
        if (in_array($key, ['tag', 'tags'], true)) $tags[] = $v;
        elseif (in_array($key, ['text', 'alt', 'description', 'title', 'name', 'displayName', 'uri'], true)) {
            $texts[] = $v;
            if (preg_match_all('/[#＃]([\p{L}\p{N}_]+)/u', $v, $m)) foreach ($m[1] as $t) $tags[] = $t;
        }
        return;
    }
    if (is_array($v)) foreach ($v as $k => $x) skys_filter_collect($x, $texts, $tags, is_int($k) ? $key : (string)$k, $depth + 1);
}
/** true = gesperrt */
function skys_filter_blocked(array $record, array $names = []): bool {
    try {
        $texts = []; $tags = [];
        skys_filter_collect($record, $texts, $tags);
        $texts = array_values(array_filter($texts, fn($t) => trim((string)$t) !== '' && !str_starts_with((string)$t, 'at://')));
        $tags = array_values(array_unique(array_filter($tags, 'strlen')));
        // einzeln und zusammen – sonst reicht es, einen Begriff auf zwei Felder aufzuteilen
        foreach (array_merge($texts, $names, $tags, count($tags) > 1 ? [implode(' ', $tags)] : [], count($texts) > 1 ? [mb_substr(implode("\n", $texts), 0, 19000)] : []) as $s)
            if (trim((string)$s) !== '' && sb_blocked((string)$s)) return true;
        return nsfw_bsky_blocked($texts, $names, $tags, [], NSFW_FORCED_BLACKLIST);
    } catch (Throwable $e) { error_log('sicherung (filter): ' . get_class($e)); return true; }
}
/** bittet das Profil darum, nicht ohne Anmeldung gezeigt zu werden? */
function skys_profile_private(array $profile): bool {
    foreach ((array)($profile['labels']['values'] ?? []) as $l) if (is_array($l) && ($l['val'] ?? '') === '!no-unauthenticated') return true;
    return false;
}
