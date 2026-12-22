<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity: gemeinsame Einhängepunkte. Jeder Eintrag zeigt auf [Datei in inc/modules, Funktion]; fehlt die Datei noch, passiert nichts
 * (Aktion: „Unbekannte Aktion.“). Ein neues Paket legt nur seine Datei an und muss diese Liste nicht ändern.
 *
 *  Aktion      community.php POST act=<Präfix><sub> → ghostid.php gid_action_raw → fn(array $who, string $sub, array $in, array $user): array
 *              $who aus gid_who() (Recht, Sperre schon geprüft) · $in = rohe POST-Felder, Datei-Uploads nur über gch_upload($in, Feld, Höchstgröße)
 *              · $user = current_user() (in „Ansicht als Rolle“ nur lesen: gch_need_real($user) vor jeder Einwilligung, jedem Schlüssel/Code, jeder Moderation).
 *              Rückgabe JSON-fähig (Felder aus NX_OUT_KEYS werden auf öffentliche Kennungen umgesetzt, andere selbst mit nx_cid_out()) oder
 *              ['__bin' => [mime, bytes]] für eine Binärantwort (Arten: GC_BIN_MIME).
 *  Ereignisse  'follow' fn(string $me, string $target, bool $on, bool $changed) · 'block' fn(string $me, string $target, bool $on)
 *              · 'privacy' fn(string $id, string $feld, string $alt, string $neu)   – Fehler dort stören die auslösende Aktion nie
 *              follow kommt nicht, wenn eine der beiden Personen die andere blockiert hat. Module zeigen der anderen Person nie Entfolgen/Blockieren.
 *              privacy kommt auch, wenn Einwilligungen von selbst enden (VRChat verbunden/getrennt/gewechselt) – dann abhängige Daten von $id löschen.
 *  Aufräumen   fn(): int|string     (Aufgabe „gccare“, täglich; muss wiederholbar sein)
 *  Export      fn(array $ids, int $uid): array     ($ids = alle Community-Kennungen der Person, gn_<Konto> eingeschlossen)
 *  Ansichten   inc/views/gc/<Menü-ID>.php ersetzt die Standardkarte (nur mit Recht community.use eingebunden); Variablen: $id, $ic, $l, $d (Menüpunkt),
 *              $me (current_user()); eigener Sichtbereich, ein Fehler zeigt nur einen Hinweis. Skripte aus GC_VIEW_JS (Hilfen: window.GcApp aus
 *              community-app.js: api, bin, el, btn, say, when, empty) · optional assets/css/gc-<Menü-ID>.css · optional inc/views/gc/<Menü-ID>.head.php
 *              läuft VOR jeder Ausgabe (nur header(), z. B. strenge CSP); scheitert sie, erscheint die Ansicht nicht.
 *  Löschen     NICHT hier: neue Tabellen in KL_REGELN (konto_loeschen.php), Dateien in dessen Schritten.
 */

/** Aktions-Präfix => [Datei, Funktion] */
const GC_ACTS = [
    'enc_' => ['community_enc.php', 'gce_action'], 'album_' => ['community_albums.php', 'gca_action'], 'priv_' => ['gcprivacy.php', 'gp_action'],
    'flog_' => ['gcfriendlog.php', 'gf_action'], 'net_' => ['gcnetwork.php', 'gnet_action'], 'voice_' => ['gcvoice.php', 'gv_action'],
];
/** Eigene Anfrage-Bremse je Präfix statt der allgemeinen (240/min): [Zähler-Name, je Minute] */
const GC_RATE = ['album_' => ['gcalb', 600], 'priv_' => ['gcpriv', 60], 'flog_' => ['gcflog', 60], 'net_' => ['gcnet', 10], 'voice_' => ['gcvoice', 60]];
/** Erlaubte Arten einer Binärantwort – nie etwas, das ein Browser als Seite ausführt; alles andere geht als application/octet-stream hinaus */
const GC_BIN_MIME = ['application/octet-stream', 'image/png', 'image/jpeg', 'image/webp', 'image/gif'];
/** Menü-ID => Skripte aus assets/js (in dieser Reihenfolge; noch fehlende werden übergangen) */
const GC_VIEW_JS = [
    'rooms' => ['gc-e2ecore.js', 'gc-e2e-bridge.js', 'gc-roomcrypt.js'],
    'albums' => ['gc-e2ecore.js', 'gc-e2e-bridge.js', 'gc-imgstrip.js', 'gc-albumcrypt.js', 'community-albums.js'],
    'friendlog' => ['gc-friendlog.js'], 'network' => ['gc-net.js'], 'voice' => ['gc-voice.js', 'gc-voice-ext.js'], 'together' => ['gc-together.js'],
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
/** Hat eine der beiden Personen die andere blockiert? Nicht prüfbar → ja */
function gch_blocked(string $a, string $b): bool {
    try { require_once __DIR__ . '/ghostid.php'; return gid_blocked_either($a, $b); } catch (Throwable $e) { error_log('gch_blocked: ' . get_class($e)); return true; }
}
/** Nicht in „Ansicht als Rolle“ */
function gch_need_real(array $user): void { if (!empty($user['preview'])) throw new GidError('Nicht während „Ansicht als Rolle“.'); }
/** Bytes eines hochgeladenen Datei-Felds; nur echte Uploads dieser Anfrage (nie ein Pfad aus den Feldern), nie größer als $max */
function gch_upload(array $in, string $field, int $max): string {
    $f = $in['_files'][$field] ?? null;
    if (!is_array($f) || !is_string($f['tmp_name'] ?? null) || !is_int($f['error'] ?? null)) throw new GidError('Datei fehlt.');
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new GidError('Die Datei ist zu groß.');
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new GidError('Datei fehlt.');
    if ((int)filesize($f['tmp_name']) > $max) throw new GidError('Die Datei ist zu groß.');
    $b = file_get_contents($f['tmp_name']);
    if ($b === false) throw new RuntimeException('Upload nicht lesbar');
    return $b;
}
/** Ereignis an alle eingehängten Module; Fehler werden nur protokolliert */
function gch_fire(string $event, ...$args): void {
    if ($event === 'follow' && !empty($args[2]) && gch_blocked((string)$args[0], (string)$args[1])) return;
    foreach (GC_HOOKS[$event] ?? [] as $ziel) {
        try { if ($fn = gch_fn($ziel)) $fn(...$args); }
        catch (Throwable $e) { error_log('gc hook ' . $event . ' ' . $ziel[1] . ': ' . get_class($e) . ' ' . $e->getMessage()); }
    }
}
/** Binärantwort ['__bin' => [mime, bytes]] – nie anzeigen, nie zwischenspeichern */
function gch_bin_headers(string $mime, int $len): array {
    if (!in_array($mime, GC_BIN_MIME, true)) $mime = 'application/octet-stream';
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
/** Kopfzeilen-Datei einer Ansicht ausführen (vor jeder Ausgabe). false = gescheitert, Ansicht nicht zeigen */
function gch_view_head(string $id): bool {
    $f = gch_view_file($id); $f = $f === '' ? '' : substr($f, 0, -4) . '.head.php';
    if ($f === '' || !is_file($f)) return true;
    $lv = ob_get_level(); ob_start();
    try { (static function (string $__f): void { require $__f; })($f); return true; }
    catch (Throwable $e) { error_log('gc view head ' . $id . ': ' . get_class($e) . ' ' . $e->getMessage()); return false; }
    finally { while (ob_get_level() > $lv) ob_end_clean(); }
}
/** Ansicht eines Pakets als HTML; Fehler darin zeigen nur einen Hinweis, der Rest der Seite bleibt */
function gch_view(string $id, array $vars): string {
    $f = gch_view_file($id);
    if ($f === '') return '';
    $lv = ob_get_level(); ob_start();
    try {
        (static function (string $__f, array $__v): void { extract($__v, EXTR_SKIP); include $__f; })($f, $vars);
        while (ob_get_level() > $lv + 1) ob_end_flush();
        return (string)ob_get_clean();
    } catch (Throwable $e) {
        while (ob_get_level() > $lv) ob_end_clean();
        error_log('gc view ' . $id . ': ' . get_class($e) . ' ' . $e->getMessage());
        return gch_view_error();
    }
}
function gch_view_error(): string {
    return '<div class="gc-card sz-xl"><div class="bd"><p role="alert">Dieser Bereich lässt sich gerade nicht laden. Bitte später erneut versuchen.</p></div></div>';
}
/** Eigenes Stylesheet einer Ansicht: [Pfad => Änderungszeit] */
function gch_styles(string $id): array {
    if (!preg_match('/^[a-z0-9]{1,40}$/D', $id)) return [];
    $f = (string)($GLOBALS['__gc_css'] ?? dirname(__DIR__, 2) . '/assets/css') . '/gc-' . $id . '.css';
    return is_file($f) ? ['assets/css/gc-' . $id . '.css' => (int)filemtime($f)] : [];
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
    $ids = ['gn_' . $uid]; $out = [];
    try { require_once __DIR__ . '/konto_loeschen.php'; $ids = array_merge(kl_vids($uid), $ids); }
    catch (Throwable $e) { error_log('gc export ids: ' . get_class($e)); $out['fehler'] = 'Frühere Kennungen konnten nicht gelesen werden – der Abschnitt ist unvollständig, bitte beim Team melden.'; }
    foreach (GC_EXPORT as $key => $ziel) {
        try { if ($fn = gch_fn($ziel)) $out[$key] = $fn($ids, $uid); }
        catch (Throwable $e) { error_log('gc export ' . $key . ': ' . get_class($e) . ' ' . $e->getMessage()); $out[$key] = ['fehler' => 'Konnte nicht gelesen werden – bitte beim Team melden.']; }
    }
    return $out;
}
