<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 📜 Quellen & Lizenzen: Datenhaltung der öffentlichen Seite lizenzen.php.
 * Einzige Quelle: inc/data/third-party.json (gleich halten mit docs/third-party.md, Test tools/tests/lizenzseite_test.php).
 * 18+-Regel: Einträge mit `adult` oder 18+-Wörtern im öffentlichen Text erscheinen NIE ohne bestandenes 18+-Tor ($adultOk, wie hilfe.php);
 * `adult_where` (genauerer Ort) kommt nur hinter dem Tor. Fail closed.
 */

/** Reihenfolge und Beschriftung der Gruppen */
const LZ_KINDS = [
    'code'       => ['🧩', 'Übernommener Code', 'Angepasster Quelltext aus Open-Source-Projekten, mit Herkunft und Lizenz. Mit GhostCommunity kommen Teile aus Mastodon und Pixelfed (AGPL-3.0) dazu.'],
    'bibliothek' => ['📦', 'Bibliotheken', 'Unverändert eingebundene Programmbibliotheken.'],
    'programm'   => ['🖥', 'Programme auf dem Server', 'Eigenständige Programme, die wir betreiben – nicht Teil der Webseite, nichts davon als eigene Arbeit.'],
    'daten'      => ['🗂', 'Daten', 'Daten und Listen aus öffentlichen Quellen.'],
    'medien'     => ['🖼', 'Medien', 'Bilder, Töne und Logos von anderen.'],
    'nurgelesen' => ['📖', 'Nur gelesen', 'Hier wurde nur gelesen (Beschreibungen, Quelltext zur Orientierung) – kein Code und keine Daten übernommen.'],
];
/** Wörter, die in einem öffentlichen Eintrag nie vorkommen dürfen (zweite Sicherung neben `adult`) */
const LZ_ADULT_RE = '~nsfw|18\s*\+|ghost18|strip|darkroom|🔞|porn|erotik|\badult\b|redgifs~iu';

function lz_load(?string $file = null): array {
    $raw = @file_get_contents($file ?? dirname(__DIR__) . '/data/third-party.json');
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($j) ? array_values(array_filter($j, 'is_array')) : [];
}
/** Alle öffentlichen Textfelder eines Eintrags (ohne `adult_where`) */
function lz_public_text(array $e): string {
    $t = [];
    foreach (['name', 'version', 'where', 'source_url', 'licence', 'licence_note', 'copyright', 'note', 'date'] as $k) $t[] = (string)($e[$k] ?? '');
    return implode("\n", $t);
}
/** Einträge für die anschauende Person: gesperrte fehlen spurlos; mit Tor kommt `adult_where` an die Stelle von `where` */
function lz_visible(array $entries, bool $adultOk): array {
    $out = [];
    foreach ($entries as $e) {
        $adult = !empty($e['adult']);
        if (!$adultOk && ($adult || preg_match(LZ_ADULT_RE, lz_public_text($e)))) continue;
        if ($adultOk && !empty($e['adult_where'])) $e['where'] = (string)$e['adult_where'];
        unset($e['adult_where']);
        $out[] = $e;
    }
    return $out;
}
/** Nach Gruppen sortiert (feste Reihenfolge, nur nicht leere außer `code`) */
function lz_grouped(array $entries): array {
    $g = [];
    foreach (LZ_KINDS as $k => $_) $g[$k] = [];
    foreach ($entries as $e) { $k = (string)($e['kind'] ?? ''); if (isset($g[$k])) $g[$k][] = $e; }
    foreach ($g as $k => $list) usort($g[$k], fn($a, $b) => strcasecmp((string)$a['name'], (string)$b['name']));
    return $g;
}
/** Nur http(s)-Links ausgeben */
function lz_url(string $u): string { return preg_match('~^https://[^\s"<>]+$~i', $u) ? $u : ''; }
