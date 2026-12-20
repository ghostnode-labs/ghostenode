<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: NSFW-markierte Links (Link-Hubs, Suche, Dashboard-Index) erscheinen NUR hinter dem 18+-Tor (nsfw_visible → v18_allowed).
 * show_nsfw („NSFW-Links anzeigen (nur für Verified 18+)“) ist nur noch ein globaler AUS-Schalter und öffnet nie etwas für Gäste/Ungeprüfte.
 * Gast / angemeldet ohne Alter / Verified mit NSFW an / Verified mit Not-Aus / show_nsfw aus / Hebel-Stufe 1 (nicht Team) / Besitzerin. Nur Attrappen.
 *   php tools/tests/nsfwlinks_test.php                   (SQLite)
 *   php tools/ci/my.php tools/tests/nsfwlinks_test.php   (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnnl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.65';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/page.php'; $_SERVER['REQUEST_METHOD'] = 'GET';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/modules/hub.php';
require_once __DIR__ . '/../../inc/modules/botsso.php';
require_once __DIR__ . '/../../inc/modules/botapi.php';
require_once __DIR__ . '/../../inc/modules/ghost18.php';
require_once __DIR__ . '/../../inc/modules/hebel18.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$db = site_db();
acc_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting(HB18_KEY, '2'); set_setting('show_nsfw', '1');

$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3));
$owner = auth_account(); if (!$owner) { auth_create('nlown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['NL' . bin2hex(random_bytes(4))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$R_MEM = $mkrole(['media.browse']);
$R_EDIT = $mkrole(['links.edit']);   // Link-Redakteur: sah NSFW früher immer – jetzt nur noch mit Tor
$U = auth_create('nlunv' . $sfx, $PW, $R_MEM, 'Ungeprüft');
$V = auth_create('nlver' . $sfx, $PW, $R_MEM, 'Verifiziert');
$E = auth_create('nledi' . $sfx, $PW, $R_EDIT, 'Redakteur ohne Alter');
$verify = function (int $uid, int $nsfw) use ($db) { acc18_apply($uid, 30, 'Persönlich bekannt, Alter sicher (Test)', 'Besitzerin (Test)'); $db->prepare('UPDATE age_manual_acc SET nsfw_on = ? WHERE user_id = ?')->execute([$nsfw, $uid]); };
$verify($V, 1);
$db->prepare("DELETE FROM age_manual_acc WHERE user_id = ?")->execute([$O]);
$db->prepare("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, note, nsfw_on) VALUES (?, 'abgelaufen', ?, ?, 'x', 'x', 1)")->execute([$O, time() - 10, time() - 100]);

// Link-Hub (eigene Seite, Vorlage „links“) mit einem SFW-Link, einem NSFW-markierten Link und einer „Adult 18+“-Kategorie
$slug = 'nl' . $sfx;
$db->prepare("INSERT INTO pages (slug, kind, title, description, icon, template, sort, access) VALUES (?, 'custom', ?, '', '🔗', 'links', 999, 'public')")->execute([$slug, 'Testhub ' . $sfx]);
save_json(hub_data_file('page_' . $slug), [
    'Normal' => [['title' => 'SFWTREFFERXY', 'url' => 'https://sfw.example/a', 'desc' => 'harmlos', 'icon' => '🔗'], ['title' => 'NSFWTREFFERXY', 'url' => 'https://nsfw.example/b', 'desc' => 'markiert', 'icon' => '🔞', 'nsfw' => true]],
    'Adult 18+' => [['title' => 'KATTREFFERXY', 'url' => 'https://nsfw.example/c', 'desc' => 'Kategorie', 'icon' => '🔞']],
]);
$as = function (?int $id) { if ($id === null) { unset($_SESSION['auth']); current_user(true); return; } test_2fa_session($id); current_user(true); };
$hubHtml = function () use ($slug) { $_GET = ['p' => $slug]; ob_start(); try { include __DIR__ . '/../../page.php'; } catch (Throwable $e) { echo 'EXC ' . $e->getMessage(); } return (string)ob_get_clean(); };
$searchHtml = function (string $q) { $_GET = ['q' => $q]; ob_start(); try { include __DIR__ . '/../../search.php'; } catch (Throwable $e) { echo 'EXC ' . $e->getMessage(); } return (string)ob_get_clean(); };
$leak = fn(string $h) => str_contains($h, 'NSFWTREFFERXY') || str_contains($h, 'KATTREFFERXY') || str_contains($h, 'nsfw.example') || str_contains($h, 'Adult 18+');
$seesNsfw = function (?int $id) use ($as, $hubHtml, $searchHtml, $leak): array {
    $as($id);
    $h = $hubHtml(); $s = $searchHtml('TREFFERXY');
    return ['hub' => str_contains($h, 'NSFWTREFFERXY') && str_contains($h, 'KATTREFFERXY'), 'hubLeak' => $leak($h), 'hubSfw' => str_contains($h, 'SFWTREFFERXY'),
            'search' => str_contains($s, 'NSFWTREFFERXY') || str_contains($s, 'KATTREFFERXY'), 'searchLeak' => $leak($s), 'searchSfw' => str_contains($s, 'SFWTREFFERXY'), 'h' => $h];
};

// 1) Gast, show_nsfw an → nichts (früher sichtbar)
$r = $seesNsfw(null);
t($r['hubSfw'] && $r['searchSfw'], 'Gast: SFW-Link in Hub und Suche sichtbar (Testaufbau trägt)');
t(!$r['hubLeak'] && !$r['searchLeak'], 'Gast mit show_nsfw an: kein NSFW-Link/-Text/-Adresse/-Kategorie in Link-Hub und Suche');
// 2) angemeldet, ohne Alter
$r = $seesNsfw($U); t($r['hubSfw'] && !$r['hubLeak'] && !$r['searchLeak'], 'angemeldet ohne Verified 18+: nichts');
// 2b) Link-Redakteur ohne Alter: früher immer sichtbar, jetzt nichts (kein Hinweis auf Existenz)
$r = $seesNsfw($E); t($r['hubSfw'] && !$r['hubLeak'] && !$r['searchLeak'], 'Redakteur (links.edit) ohne Verified 18+: nichts');
// 3) Verified, NSFW an
$r = $seesNsfw($V); t($r['hub'] && $r['search'] && $r['hubSfw'], 'Verified 18+ mit NSFW an: NSFW-Links in Hub und Suche sichtbar');
// 4) Verified, Not-Aus
set_setting('discord_nsfw_off', '1'); $r = $seesNsfw($V); t(!$r['hubLeak'] && !$r['searchLeak'] && $r['hubSfw'], 'Verified mit Not-Aus (Panik): nichts'); set_setting('discord_nsfw_off', '');
// 4b) Verified, eigener NSFW-Schalter aus
$db->prepare('UPDATE age_manual_acc SET nsfw_on = 0 WHERE user_id = ?')->execute([$V]); $r = $seesNsfw($V); t(!$r['hubLeak'] && !$r['searchLeak'], 'Verified mit eigenem NSFW-Schalter aus: nichts'); $db->prepare('UPDATE age_manual_acc SET nsfw_on = 1 WHERE user_id = ?')->execute([$V]);
// 5) show_nsfw aus → nicht einmal Verified
set_setting('show_nsfw', '0'); $r = $seesNsfw($V); t(!$r['hubLeak'] && !$r['searchLeak'] && $r['hubSfw'], 'show_nsfw aus (globaler AUS-Schalter): nichts, auch nicht für Verified'); set_setting('show_nsfw', '1');
// 6) Hebel Stufe 1: Verified Nicht-Team → nichts
set_setting(HB18_KEY, '1'); $r = $seesNsfw($V); t(!$r['hubLeak'] && !$r['searchLeak'], 'Hebel Stufe 1 (nur Team): Verified Nicht-Team → nichts');
// 7) Besitzerin zählt als Verified (Stufe 1 und 2); Stufe 3 ändert nichts für Gäste
$db->prepare("UPDATE age_manual_acc SET status = 'aktiv', valid_until = ? WHERE user_id = ?")->execute([time() + 86400, $O]);
$r = $seesNsfw($O); t($r['hub'] && $r['search'], 'Stufe 1: Besitzerin (Verified, NSFW an) sieht NSFW-Links');
set_setting(HB18_KEY, '3'); $r = $seesNsfw(null); t(!$r['hubLeak'] && !$r['searchLeak'], 'Stufe 3 (offen mit Warnung): Gast sieht weiterhin keine NSFW-Links');
set_setting(HB18_KEY, '2');
// 8) Fail closed: Fehler im Tor → nein
$as(null); t(nsfw_visible(['nsfw' => true]) === false && nsfw_visible(['url' => 'x']) === true && nsfw_visible([], 'Adult 18+') === false, 'nsfw_visible: Gast nein, SFW ja, Kategorie „Adult 18+“ nein');
// 9) kein statischer Zwischenspeicher: Gast direkt nach Verified → wieder nichts
$r1 = $seesNsfw($V); $r2 = $seesNsfw(null); t($r1['hub'] && !$r2['hubLeak'] && !$r2['searchLeak'], 'kein Zwischenspeicher über Betrachter hinweg (Verified, dann Gast)');
// 10) JSON-Suche für Gäste
$_GET = ['q' => 'TREFFERXY']; $as(null);
$src = file_get_contents(__DIR__ . '/../../search.php'); t(str_contains($src, 'nsfw_visible($l'), 'Suche prüft jeden Hub-Link mit nsfw_visible');

// 11) 🔞-Kategorie per Emoji gilt als NSFW (fail closed)
t(is_nsfw_link([], '🔞 Nachtleben') && !is_nsfw_link([], 'Normal'), 'Kategorie mit 🔞 gilt als NSFW');

// 12) Bearbeiten ohne Tor: Redakteur kann versteckte NSFW-Links/-Kategorien weder löschen, umbenennen, verschieben noch über Meldungen erraten.
//     hub_handle_post endet mit exit → im Kindprozess (pcntl_fork); das Kind beendet sich hart, damit die geteilte DB-Verbindung offen bleibt.
$hubFile = 'page_' . $slug;
$hubPost = function (int $uid, array $post) use ($as, $hubFile, $slug, $db): string {
    $as($uid);
    $max = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
    $pid = pcntl_fork();
    if ($pid === 0) {
        register_shutdown_function(function () { posix_kill(posix_getpid(), SIGKILL); });
        $_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['HTTP_ORIGIN'] = 'https://site.test'; $_POST = $post + ['_csrf' => csrf_token()];
        ob_start();
        hub_handle_post($hubFile, hub_load($hubFile, []), 'page.php?p=' . $slug);
        exit;
    }
    pcntl_waitpid($pid, $st);
    $q = $db->prepare('SELECT action, detail FROM audit_log WHERE id > ? ORDER BY id');
    $q->execute([$max]);
    return implode("\n", array_map(fn($r) => $r['action'] . ' ' . $r['detail'], $q->fetchAll(PDO::FETCH_ASSOC)));
};
if (function_exists('pcntl_fork') && function_exists('posix_kill')) {
    $before = hub_load($hubFile, []);
    $log = $hubPost($E, ['hub_action' => 'delete_link', 'orig_category' => 'Normal', 'orig_index' => '1']);
    t(str_contains($log, 'Link-Hub geändert') && !str_contains($log, 'NSFWTREFFERXY') && hub_load($hubFile, []) === $before, 'Redakteur ohne Tor: versteckten NSFW-Link nicht löschbar, Titel nicht in Meldung/Protokoll');
    $log = $hubPost($E, ['hub_action' => 'delete_category', 'name' => 'Adult 18+']);
    t(hub_load($hubFile, []) === $before && !str_contains($log, 'Adult 18+'), 'Redakteur ohne Tor: NSFW-Kategorie nicht löschbar');
    $hubPost($E, ['hub_action' => 'rename_category', 'old_name' => 'Adult 18+', 'name' => 'Harmlos']);
    $hubPost($E, ['hub_action' => 'rename_category', 'old_name' => 'Normal', 'name' => 'Adult 18+']);
    $hubPost($E, ['hub_action' => 'move_category', 'name' => 'Normal', 'direction' => 'down']);
    t(hub_load($hubFile, []) === $before, 'Redakteur ohne Tor: NSFW-Kategorie weder umbenennen noch als Ziel nutzen; Verschieben überspringt sie');
    $hubPost($E, ['hub_action' => 'edit_link', 'orig_category' => 'Normal', 'orig_index' => '1', 'title' => 'Überschrieben', 'url' => 'https://neu.example/x', 'category' => 'Normal']);
    t(hub_load($hubFile, []) === $before, 'Redakteur ohne Tor: versteckten NSFW-Link nicht bearbeitbar');
    $hubPost($E, ['hub_action' => 'add_link', 'title' => 'Doppelt', 'url' => 'https://nsfw.example/c', 'category' => 'Normal']);
    $hubPost($E, ['hub_action' => 'add_link', 'title' => 'Neu', 'url' => 'https://neu.example/y', 'category' => 'Adult 18+']);
    t(hub_load($hubFile, []) === $before, 'Redakteur ohne Tor: Doppel-Adresse eines versteckten Links und NSFW-Kategorie als Ziel abgelehnt');
    $log = $hubPost($E, ['hub_action' => 'delete_link', 'orig_category' => 'Normal', 'orig_index' => '0']);
    t(str_contains($log, 'SFWTREFFERXY') && count(hub_load($hubFile, [])['Normal']) === 1, 'Gegenprobe: sichtbaren Link löschen geht (Kindprozess-Aufbau trägt)');
    save_json(hub_data_file($hubFile), $before);
} else t(false, 'pcntl/posix fehlen – Bearbeiten-Tests nicht ausführbar');
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/hub.php');
t(str_contains($src, "\$hidden(\$dupe) ? 'Diesen Link gibt es schon.'"), 'Doppel-Meldung nennt versteckte Kategorie nicht');

// 13) Link-Check-Zahlen ohne versteckte NSFW-Links
require_once __DIR__ . '/../../inc/modules/linkcheck.php';
$rep = ['checked_at' => time(), 'results' => ['https://nsfw.example/b' => ['status' => 'dead', 'code' => 0], 'https://sfw.example/a' => ['status' => 'broken', 'code' => 404]]];
$as(null); $g = linkcheck_bad_count($rep); $as($V); $v = linkcheck_bad_count($rep);
t($g === 1 && $v === 2, 'Link-Check: kaputte NSFW-Links zählen nur hinter dem Tor (Gast 1, Verified 2)');

echo "\n$n Tests, $fails Fehler (" . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
exit($fails ? 1 : 0);
