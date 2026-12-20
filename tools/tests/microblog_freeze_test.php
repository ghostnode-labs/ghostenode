<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests (R6b): Mikroblog der Webseite einfrieren (inc/modules/nexuscomm.php nc_microblog_frozen) – GhostSocials ist der Ort für kurze Beiträge.
 * Offen (Standard) = unverändert; eingefroren = keine neuen Hauptfeed-Beiträge, Antworten, Bearbeitungen, Reaktionen; alte Beiträge bleiben lesbar, Löschen und
 * Melden gehen weiter; Chaträume und der getrennte 18+-Feed sind nicht betroffen. Dazu: Hinweis auf GhostSocials in community.php (nur wenn die Adresse bekannt ist).
 *   php tools/tests/microblog_freeze_test.php < /dev/null        (SQLite)      php tools/ci/my.php tools/tests/microblog_freeze_test.php < /dev/null   (MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmbfz-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/nexuscomm.php';
require_once __DIR__ . '/../../inc/modules/spaces.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/automod.php';
require_once __DIR__ . '/../../inc/modules/apmove.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (NcError | NxError $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = nc_db();
set_setting('comm_microblog_frozen', '0');
$A = 'usr_aaaaaaaa-1111-2222-3333-444444444444'; $B = 'usr_bbbbbbbb-1111-2222-3333-444444444444';
foreach ([$A => 'Anna', $B => 'Ben'] as $id => $nm)
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$id, $nm, time(), time()]);
$who = fn(string $id) => ['vrc_id' => $id, '_mod' => false, '_nsfw' => false];
$wA = $who($A); $wB = $who($B);
rm_seed();
$room = (int)$db->query("SELECT id FROM comm_rooms WHERE slug = 'hilfe' AND space_id = 0")->fetchColumn();

// ---------- offen: wie bisher ----------
$p1 = nc_create($wA, ['text' => 'Vorher'])['post'];
t(!nc_microblog_frozen() && !apm_microblog_frozen() && (int)$p1['id'] > 0, 'offen (Standard): Beiträge wie bisher');
$r1 = nc_create($wB, ['text' => 'Antwort vorher', 'parent' => (int)$p1['id']])['post'];
t((int)$r1['id'] > 0 && nc_react($wB, (int)$p1['id'], NC_REACTIONS[0])['post'] !== null, 'offen: Antwort und Reaktion gehen');
nc_react($wB, (int)$p1['id'], NC_REACTIONS[0]);   // Reaktion wieder weg (Umschalten)

// ---------- eingefroren ----------
set_setting('comm_microblog_frozen', '1');
t(nc_microblog_frozen() && apm_microblog_frozen(), 'eingefroren: Schalter an (Zentrale und Befehl lesen dieselbe Einstellung)');
t(err(fn() => nc_create($wA, ['text' => 'Neu']), 'GhostSocials'), 'neuer Hauptfeed-Beitrag → Hinweis auf GhostSocials');
t(err(fn() => nc_create($wB, ['text' => 'Antwort', 'parent' => (int)$p1['id']]), 'GhostSocials'), 'Antwort auf einen alten Beitrag → gesperrt');
t(err(fn() => nc_edit($wA, (int)$p1['id'], 'Geändert'), 'GhostSocials') && (string)nc_post_row((int)$p1['id'])['text'] === 'Vorher', 'Bearbeiten alter Beiträge → gesperrt, Text unverändert');
t(err(fn() => nc_react($wB, (int)$p1['id'], NC_REACTIONS[0]), 'GhostSocials'), 'Reaktion auf alte Beiträge → gesperrt');
$th = nc_thread($wB, (int)$p1['id']);
t((string)$th['post']['text'] === 'Vorher' && count($th['replies']) === 1, 'alte Beiträge und Antworten bleiben lesbar (nichts gelöscht)');
t(count(nc_feed($wB, 'sfw', 0, '')) >= 1, 'Feed bleibt lesbar');
t(!err(fn() => nc_report($wB, (int)$p1['id'], 'Test')), 'Melden bleibt möglich');
$pr = nc_create($wA, ['text' => 'im Raum', 'room' => $room])['post'];
t((int)$pr['id'] > 0, 'Chaträume (Raum > 0) sind nicht betroffen');
t(!err(fn() => nc_react($wB, (int)$pr['id'], NC_REACTIONS[0])) && !err(fn() => nc_edit($wA, (int)$pr['id'], 'Raum geändert')), 'Raum-Beiträge: Reaktion und Bearbeiten gehen weiter');
t(nc_delete($wB, (int)$r1['id'])['ok'] === true && nc_post_row((int)$r1['id'])['status'] === 'deleted', 'Löschen eigener alter Beiträge bleibt möglich (Recht der Person)');
t(!err(fn() => nc_create($wA, ['text' => 'x', 'rating' => 'nsfw']), 'GhostSocials'), '18+-Feed: eigener Weg, vom Einfrieren nicht berührt (keine GhostSocials-Meldung)');
set_setting('comm_microblog_frozen', '0');
t((int)nc_create($wA, ['text' => 'wieder offen'])['post']['id'] > 0, 'wieder offen: Beiträge gehen wieder');

// ---------- Zentrale / Befehl ----------
set_setting('ap_enabled', '1'); set_setting('ap_base', 'https://gn.test');
t(str_contains(ap_admin_action(['do' => 'microblog_freeze']), 'eingefroren') && nc_microblog_frozen(), 'Zentrale: „einfrieren“ schaltet um');
t(str_contains(ap_admin_action(['do' => 'microblog_freeze']), 'wieder offen') && !nc_microblog_frozen(), 'Zentrale: nochmal → wieder offen');
$msg = nc_microblog_msg();
t(str_contains($msg, 'GhostSocials') && !str_contains($msg, 'http'), 'Hinweistext ohne Adresse, solange keine GhostSocials-Adresse bekannt ist');

// ---------- community.php: Hinweis nur mit bekannter Adresse, nie ein Fremd-Embed ----------
$src = (string)file_get_contents(__DIR__ . '/../../community.php');
t(str_contains($src, "sitenav_service_urls()['social']") && !preg_match('#<iframe|<script[^>]+src="https?://#i', $src), 'community.php: Link auf den eigenen Dienst, kein iframe, kein Fremd-Skript');

function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
if (!$fails) rmrf($tmp);
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
