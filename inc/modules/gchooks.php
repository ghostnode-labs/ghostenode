<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity: gemeinsame Einhängepunkte. Jeder Eintrag zeigt auf [Datei in inc/modules, Funktion]; fehlt die Datei noch, passiert nichts
 * (Aktion: „Unbekannte Aktion.“). Ein neues Paket legt nur seine Datei an und muss diese Liste nicht ändern.
 *
 *  Aktion      community.php POST act=<Präfix><sub> → ghostid.php gid_action_raw → fn(array $who, string $sub, array $in, array $user): array
 *              $who aus gid_who() (Recht, Sperre schon geprüft) · $in = rohe POST-Felder, Datei-Uploads unter $in['_files'] (wie $_FILES)
 *              · $user = current_user() ($user['preview'] = „Ansicht als Rolle“: lesen ja, nichts zustimmen/schreiben, was Schlüssel/Codes/Moderation betrifft).
 *              Rückgabe JSON-fähig (Felder aus NX_OUT_KEYS werden auf öffentliche Kennungen umgesetzt, andere selbst mit nx_cid_out()) oder
 *              ['__bin' => [mime, bytes]] für eine Binärantwort.
 *  Ereignisse  'follow' fn(string $me, string $target, bool $on, bool $changed) · 'block' fn(string $me, string $target, bool $on)
 *              · 'privacy' fn(string $id, string $feld, string $alt, string $neu)   – Fehler dort stören die auslösende Aktion nie
 *  Aufräumen   fn(): int|string     (Aufgabe „gccare“, täglich; muss wiederholbar sein)
 *  Export      fn(array $ids, int $uid): array     ($ids = alle Community-Kennungen der Person, gn_<Konto> eingeschlossen)
 *  Ansichten   inc/views/gc/<Menü-ID>.php ersetzt die leere Standardkarte (nur mit Recht community.use eingebunden); Skripte aus GC_VIEW_JS
 *  Löschen     NICHT hier: neue Tabellen in KL_REGELN (konto_loeschen.php), Dateien in dessen Schritten.
 */

/** Aktions-Präfix => [Datei, Funktion] */
const GC_ACTS = [
    'enc_' => ['community_enc.php', 'gce_action'], 'album_' => ['community_albums.php', 'gca_action'], 'priv_' => ['gcprivacy.php', 'gp_action'],
    'flog_' => ['gcfriendlog.php', 'gf_action'], 'net_' => ['gcnetwork.php', 'gnet_action'], 'voice_' => ['gcvoice.php', 'gv_action'],
];
/** Eigene Anfrage-Bremse je Präfix statt der allgemeinen (240/min): [Zähler-Name, je Minute] */
const GC_RATE = ['album_' => ['gcalb', 600]];
/** Menü-ID => Skripte aus assets/js (in dieser Reihenfolge; noch fehlende werden übergangen) */
const GC_VIEW_JS = [
    'rooms' => ['gc-e2e-bridge.js', 'gc-roomcrypt.js'],
    'albums' => ['gc-e2e-bridge.js', 'gc-imgstrip.js', 'gc-albumcrypt.js', 'community-albums.js'],
    'friendlog' => ['gc-friendlog.js'], 'network' => ['gc-net.js'], 'voice' => ['gc-voice.js'], 'together' => ['gc-together.js'],
];
const GC_HOOKS = [
    'follow' => [['gcfriendlog.php', 'gf_on_follow']],
    'block' => [['gcfriendlog.php', 'gf_on_block']],
    'privacy' => [['gcfriendlog.php', 'gf_on_privacy'], ['gcvoice.php', 'gv_on_privacy']],
];
const GC_CARE = [['gcprivacy.php', 'gp_care'], ['gcfriendlog.php', 'gf_care'], ['community_albums.php', 'gca_care'], ['community_enc.php', 'gce_care'], ['gcvoice.php', 'gv_care']];
/** Abschnitt im Datenexport => [Datei, Funktion] */
const GC_EXPORT = [
    'privacy' => ['gcprivacy.php', 'gp_export'], 'albums' => ['gcprivacy.php', 'gp_export_albums'], 'encrypted_rooms' => ['gcprivacy.php', 'gp_export_enc'],
    'friendlog' => ['gcfriendlog.php', 'gf_export'], 'voice' => ['gcvoice.php', 'gv_export'],
];

/** Modul-Funktion laden; null = (noch) nicht vorhanden. $GLOBALS['__gc_dir'] nur für Tests. */
function gch_fn(array $ziel): ?callable {
    [$file, $fn] = $ziel;
    $path = (string)($GLOBALS['__gc_dir'] ?? __DIR__) . '/' . $file;
    if (!is_file($path)) return null;
    require_once $path;
    return function_exists($fn) ? $fn : null;
}
/** Präfix einer Aktion aus GC_ACTS ('' = keine GhostCommunity-Aktion dieser Liste) */
function gch_prefix(string $act): string {
    foreach (GC_ACTS as $p => $_) if (strncmp($act, $p, strlen($p)) === 0) return $p;
    return '';
}
/** Aktion weiterleiten; null = kein Präfix aus GC_ACTS */
function gch_route(array $who, string $act, array $in, array $user): ?array {
    $p = gch_prefix($act);
    if ($p === '') return null;
    $sub = (string)substr($act, strlen($p));
    $fn = preg_match('/^[a-z][a-z_]{0,39}$/D', $sub) ? gch_fn(GC_ACTS[$p]) : null;
    if (!$fn) throw new GidError('Unbekannte Aktion.');
    return $fn($who, $sub, $in, $user);
}
/** Ereignis an alle eingehängten Module; Fehler werden nur protokolliert */
function gch_fire(string $event, ...$args): void {
    foreach (GC_HOOKS[$event] ?? [] as $ziel) {
        try { if ($fn = gch_fn($ziel)) $fn(...$args); }
        catch (Throwable $e) { error_log('gc hook ' . $event . ' ' . $ziel[1] . ': ' . get_class($e) . ' ' . $e->getMessage()); }
    }
}
/** Binärantwort ['__bin' => [mime, bytes]] – nie anzeigen, nie zwischenspeichern */
function gch_bin_headers(string $mime, int $len): array {
    if (!preg_match('~^[a-z0-9.+-]{1,40}/[a-z0-9.+-]{1,60}$~D', $mime)) $mime = 'application/octet-stream';
    return ['Content-Type: ' . $mime, 'Cache-Control: no-store', 'X-Content-Type-Options: nosniff', 'Content-Disposition: attachment', 'Content-Length: ' . $len];
}
function gch_send_bin(array $bin): void {
    $data = (string)($bin[1] ?? '');
    foreach (gch_bin_headers((string)($bin[0] ?? ''), strlen($data)) as $h) header($h);
    echo $data;
}
/** Ansichtsdatei zu einer Menü-ID ('' = keine, dann Standardkarte) */
function gch_view_file(string $id): string {
    if (!preg_match('/^[a-z0-9]{1,40}$/D', $id)) return '';
    $f = (string)($GLOBALS['__gc_views'] ?? dirname(__DIR__) . '/views/gc') . '/' . $id . '.php';
    return is_file($f) ? $f : '';
}
/** Vorhandene Skripte einer Ansicht als [Pfad relativ zur Seite => Änderungszeit] */
function gch_scripts(string $id): array {
    $dir = (string)($GLOBALS['__gc_js'] ?? dirname(__DIR__, 2) . '/assets/js');
    $out = [];
    foreach (GC_VIEW_JS[$id] ?? [] as $f) if (is_file($dir . '/' . $f)) $out['assets/js/' . $f] = (int)filemtime($dir . '/' . $f);
    return $out;
}
/** Aufgabe „gccare“: alle Aufräum-Funktionen, jede für sich abgesichert; Fehler am Ende als Ausnahme (Aufgabe zeigt „fehlgeschlagen“) */
function gch_care(): string {
    $done = []; $err = [];
    foreach (GC_CARE as $ziel) {
        try { if ($fn = gch_fn($ziel)) { $r = $fn(); if ($r !== 0 && $r !== '') $done[] = $ziel[1] . ': ' . $r; } }
        catch (Throwable $e) { error_log('gccare ' . $ziel[1] . ': ' . get_class($e) . ' ' . $e->getMessage()); $err[] = $ziel[1]; }
    }
    if ($err) throw new RuntimeException('Aufräumen fehlgeschlagen: ' . implode(', ', $err));
    return $done ? implode(' · ', $done) : 'Nichts zu tun';
}
/** Abschnitt „ghostcommunity“ im Datenexport (me_export) – alle Kennungen der Person, wie beim Löschen ermittelt */
function gch_export(int $uid): array {
    $ids = ['gn_' . $uid];
    try { require_once __DIR__ . '/konto_loeschen.php'; $ids = array_merge(kl_vids($uid), $ids); }
    catch (Throwable $e) { error_log('gc export ids: ' . get_class($e)); }
    $out = [];
    foreach (GC_EXPORT as $key => $ziel) {
        try { if ($fn = gch_fn($ziel)) $out[$key] = $fn($ids, $uid); }
        catch (Throwable $e) { error_log('gc export ' . $key . ': ' . get_class($e) . ' ' . $e->getMessage()); $out[$key] = ['fehler' => 'Konnte nicht gelesen werden – bitte beim Team melden.']; }
    }
    return $out;
}
