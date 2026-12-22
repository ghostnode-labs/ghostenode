<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostVoice-Moderation aus der Zentrale (inc/modules/voicemod.php, inc/admin/voicemod_tab.php) und die Sprach-Sperre
 * (gcvoice.php gv_blocking_lock) – Rechte, Rang, Besitzerin, RootAdmin, 18+ ohne Spur, ganze Person, Löschen + Neuanlegen,
 * Lesefehler, Ablauf, Export, CSRF, „Ansicht als Rolle“.
 * Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten und VRChat-IDs, Test-Schlüssel, eingebauter PHP-Server.
 *   php tools/tests/gcvoicemod_test.php      (SQLite)      php tools/ci/my.php tools/tests/gcvoicemod_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnvm-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
foreach (['GN_VOICE_AUTH_SECRET' => 'test-auth-' . bin2hex(random_bytes(24)), 'GN_VOICE_HOST' => 'voice.test.invalid', 'GN_VOICE_KEYS_FILE' => $tmp . '/none.json'] as $k => $v) putenv("$k=$v");
test_2fa_boot($tmp);
ob_start();
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/webauthn.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/voice.php';
require_once $root . '/inc/modules/voiceweb.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/admin/voicemod_tab.php';
require_once $root . '/inc/admin/nav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); } catch (Throwable $e) { return $e->getMessage() ?: '!'; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db(); acc_schema(); vo_schema(); cl_db(); vrc_gid_merges_schema();
$all = fn(string $sql, array $a = []) => (function () use ($db, $sql, $a) { $st = $db->prepare($sql); $st->execute($a); return $st->fetchAll(PDO::FETCH_ASSOC); })();
$count = fn(string $sql, array $a = []) => (int)current($all($sql, $a)[0]);

// ---------- Konten und Rollen ----------
$PW = 'Test-Passwort-123!'; $tag = bin2hex(random_bytes(3));
$owner = auth_create('vmown' . $tag, $PW, 1, 'Zora Besitzerin');
$role = function (string $name, int $pos, array $perms) use ($db, $tag): int {
    $db->prepare("INSERT INTO roles (name, description, color, kind, position) VALUES (?, '', '#38d5e6', 'normal', ?)")->execute([$name . $tag, $pos]);
    $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rMem = $role('mit', 1, ['community.use']);
$rVip = $role('vip', 2, ['community.use']);
$rMod = $role('mod', 5, ['community.use', 'voice.moderate']);
$rVad = $role('vad', 5, ['community.use', 'voice.admin']);
$rA18 = $role('a18', 5, ['community.use', 'voice.moderate', 'adult.moderate']);
$rHigh = $role('high', 9, ['community.use', 'voice.moderate']);
$mk = function (string $k, int $r, string $display) use ($PW, $tag): int { return auth_create('vm' . $k . $tag, $PW, $r, $display); };
$mem = $mk('mem', $rMem, 'Mia Mitglied'); $web = $mk('web', $rMem, 'Wim Browser'); $sec = $mk('sec', $rVip, 'Sina Geheim'); $ad = $mk('ad', $rMem, 'Ada Achtzehn');
$mod = $mk('mod', $rMod, 'Mona Mod'); $mod2 = $mk('mod2', $rMod, 'Max Mod'); $vad = $mk('vad', $rVad, 'Vera Admin'); $a18 = $mk('a18', $rA18, 'Alex 18');
$high = $mk('high', $rHigh, 'Hanna Hoch'); $su = $mk('su', $rMem, 'Rita Root');
file_put_contents(SV_SUPERUSERS_FILE, user_load($su)['username'] . "\n");
foreach ([$a18, $ad] as $x) { acc18_apply($x, 30, 'Test-Freigabe', 'test'); acc18_set_nsfw(user_load($x), true); }
$vid = fn(string $k) => 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5($k . $tag), 8, 12);
$link = function (int $uid, string $v) { vrc_save_account($uid, ['id' => $v, 'displayName' => 'VR ' . $uid], ['auth' => 'x']); };
$as = function (int $uid): array { test_2fa_session($uid); return current_user(); };

// ---------- Kanäle und Anwesende ----------
$chan = function (string $name, int $mid, array $see = [], int $adult = 0, int $parent = 0) use ($db): int {
    $db->prepare("INSERT INTO voice_channels (name, kind, mumble_id, see, adult, parent) VALUES (?, 'manual', ?, ?, ?, ?)")->execute([$name, $mid, json_encode($see), $adult, $parent]);
    return (int)$db->lastInsertId();
};
$lobby = $chan('Lobby', 3); $side = $chan('Nebenraum', 4); $hidden = $chan('Vip-Lounge', 5, ['gn_role_' . $rVip]); $adult = $chan('Rotlicht', 6, [], 1); $child = $chan('Hinterzimmer', 7, [], 0, $adult);
vo_set(['auto_last' => (string)time()]);
$here = function (array $list) use ($db) {
    $db->exec('DELETE FROM voice_presence');
    foreach ($list as [$uid, $ch, $client]) $db->prepare('INSERT INTO voice_presence (user_id, session, channel_id, client, muted, deaf, since, seen) VALUES (?, ?, ?, ?, 0, 0, ?, ?)')->execute([$uid, 100 + $uid, $ch, $client, time() - 60, time()]);
    $db->prepare("DELETE FROM voice_settings WHERE k = 'live_at'")->execute(); $db->prepare("INSERT INTO voice_settings (k, v) VALUES ('live_at', ?)")->execute([sprintf('%012d', time())]);
};
$std = fn() => $here([[$mem, $lobby, 'app'], [$web, $lobby, 'web'], [$sec, $hidden, 'mumble'], [$ad, $child, 'app'], [$high, $lobby, 'app'], [$owner, $lobby, 'app']]);
$std();
$cmds = fn() => $all('SELECT * FROM voice_commands ORDER BY id');
$last = fn() => $all('SELECT * FROM voice_commands ORDER BY id DESC LIMIT 1')[0] ?? [];
$clear = function () use ($db) { $db->exec('DELETE FROM voice_commands'); $db->exec('DELETE FROM voice_locks'); };
$do = fn(int $by, string $op, int $uid, array $more = []) => vm_act($as($by), $more + ['op' => $op, 'uid' => $uid, 'reason' => 'Zu laut am Abend']);
$view = function (int $by) use ($as): string { $as($by); ob_start(); admin_voicemod_view(); return (string)ob_get_clean(); };

// ---------- 1. Rechte ----------
t(VM_ADMIN_TABS['voicemod'][2] === ['voice.moderate', 'voice.admin'] && in_array('voicemod', ADMIN_NAV_GROUPS['community'][2], true), 'Reiter mit voice.moderate oder voice.admin, Gruppe Moderation');
t(!vm_may(user_load($mem)) && vm_may(user_load($mod)) && vm_may(user_load($vad)), 'Mitglied nein, Moderation und Voice-Admin ja');
t(str_contains(err(fn() => $do($mem, 'kick', $web)), 'Recht') && $cmds() === [], 'Mitglied kann nichts ausführen');
$do($vad, 'mute', $mem);
t($last()['action'] === 'mute' && (int)$last()['by_id'] === $vad, 'nur voice.admin genügt');
$clear();

// ---------- 2. Rang, Besitzerin, RootAdmin, selbst ----------
$can = fn(int $by, int $uid) => vm_can_target($as($by), $uid);
t($can($mod, $mem), 'höherer Rang darf');
t(!$can($mod, $mod2) && !$can($mod, $high), 'gleicher oder höherer Rang der Zielperson: nein');
t(!$can($mod, $mod) && !$can($owner, $owner) && !$can($su, $su), 'nie man selbst');
t(!$can($mod, $owner) && !$can($high, $owner) && !$can($su, $owner), 'nie die Besitzerin (auch nicht RootAdmin)');
t($can($owner, $high) && $can($owner, $su), 'Besitzerin ohne Rangprüfung');
t($can($su, $high) && $can($su, $mod), 'RootAdmin in eigener 2FA-Sitzung ohne Rangprüfung');
$std(); $do($su, 'mute', $high); t((int)($last()['by_id'] ?? 0) === $su && str_contains($view($su), 'Vip-Lounge') && !str_contains($view($su), 'Ada Achtzehn'), 'RootAdmin handelt ohne eigenes Recht und sieht alle Kanäle; 18+ nur mit eigenem Verified 18+'); $clear(); $db->prepare("DELETE FROM voice_audit WHERE user_id = ? AND action LIKE 'mod_%'")->execute([$su]);
t(!$can($high, $su), 'Moderation trifft keine RootAdmins (auch mit niedriger Rolle)');
test_2fa_session($su); test_2fa_off();
t(!vm_can_target(current_user(), $high), 'RootAdmin ohne 2FA-Anmeldung: keine Sonderrechte');
$alt = $mk('alt', $rMem, 'Hanna Zweit'); $vHigh = $vid('high'); $link($high, $vHigh); vrc_link_history_note($alt, $vHigh);
t(!$can($mod, $alt), 'Zweitkonto einer höheren Person (gleiche VRChat-ID) zählt mit deren Rang');
$myAlt = $mk('myalt', $rMem, 'Mona Zweit'); $vMod = $vid('mod'); $link($mod, $vMod); vrc_link_history_note($myAlt, $vMod);
$ownAlt = $mk('ownalt', $rMem, 'Zora Zweit'); $vOwn = $vid('own'); $link($owner, $vOwn); vrc_link_history_note($ownAlt, $vOwn);
t(!$can($mod, $myAlt) && !$can($su, $ownAlt), 'eigenes Zweitkonto und Zweitkonto der Besitzerin: nein');
$std();
t(err(fn() => $do($mod, 'kick', $high)) === VM_REFUSED && err(fn() => $do($mod, 'lock', $owner, ['duration' => '1h'])) === VM_REFUSED && $cmds() === [], 'serverseitig abgelehnt, kein Befehl');

// ---------- 3. Sichtbarkeit, 18+ ohne Spur ----------
$pres = fn(int $by) => array_keys(vm_present(vm_sight($as($by))));
$want = [$owner, $mem, $web, $high]; sort($want);
t($pres($mod) === $want, 'Moderation sieht nur eigene Kanäle (nicht Vip-Lounge, nicht 18+)');
t(in_array($sec, $pres($vad), true) && !in_array($ad, $pres($vad), true), 'Voice-Admin sieht alle Kanäle, 18+ nur mit 18+-Moderator');
t(in_array($ad, $pres($a18), true), 'wirksamer 🔞 18+-Moderator sieht auch geerbte 18+-Kanäle');
$html = $view($mod);
t(str_contains($html, 'Mia Mitglied') && str_contains($html, 'Verbunden (4)'), 'Ansicht zeigt Sichtbare');
$trace = fn(string $h) => array_values(array_filter(['Ada Achtzehn', 'Rotlicht', 'Hinterzimmer', '🔞', 'Sina Geheim', 'Vip-Lounge'], fn($x) => str_contains($h, $x)));
t($trace($html) === [], 'kein Name, Kanal, 18+-Zeichen oder Zähler von Unsichtbaren' . ($trace($html) ? ': ' . implode(', ', $trace($html)) : ''));
$h18 = $view($a18);
t(str_contains($h18, 'Ada Achtzehn') && str_contains($h18, 'Hinterzimmer') && str_contains($h18, 'vm-chip bad">18+</span>') && str_contains($h18, 'Verbunden (5)'), '18+-Moderation sieht es');
foreach (['mute', 'kick', 'lock'] as $op) t(err(fn() => $do($mod, $op, $ad, ['duration' => '1h'])) === VM_GONE && err(fn() => $do($mod, $op, 999999, ['duration' => '1h'])) === VM_GONE, "$op gegen Person im 18+-Kanal: wie „nicht verbunden“");
t($cmds() === [] && $count('SELECT COUNT(*) FROM voice_locks') === 0, 'nichts angelegt');
acc18_set_nsfw(user_load($a18), false);
t(!in_array($ad, $pres($a18), true) && !str_contains($view($a18), 'Ada Achtzehn'), 'Recht ohne eigenen NSFW-Schalter: nichts');
acc18_set_nsfw(user_load($a18), true);

// ---------- 4. Aktionen ----------
$std(); $clear();
t(str_contains(err(fn() => $do($mod, 'kick', $mem, ['reason' => ' a '])), '3 bis 200') && str_contains(err(fn() => $do($mod, 'kick', $mem, ['reason' => str_repeat('ä', 201)])), '3 bis 200') && $cmds() === [], 'Grund Pflicht, 3–200 Zeichen');
t($do($mod, 'mute', $mem) !== '' && $last()['action'] === 'mute' && (int)$last()['user_id'] === $mem && (int)$last()['session'] === 100 + $mem && (int)$last()['channel_id'] === 0 && (int)$last()['src_channel'] === $lobby && $last()['state'] === 'new', 'stumm: Befehl „new“ für genau diese Sitzung');
$do($mod, 'unmute', $mem); $do($mod, 'kick', $mem); $do($mod, 'text', $mem, ['reason' => "Bitte\nleiser\x07sein"]);
t(array_column($cmds(), 'action') === ['mute', 'unmute', 'kick', 'text'] && $last()['reason'] === 'Bitte leiser sein', 'laut, hinauswerfen, Nachricht (Steuerzeichen raus)');
$do($mod, 'move', $mem, ['channel' => $side]);
t($last()['action'] === 'move' && (int)$last()['channel_id'] === $side, 'verschieben in erlaubten Kanal');
$sight = vm_sight($as($mod));
t(array_keys(vm_move_targets($sight, $mem, $lobby)) === [$side], 'Zielkanäle: nur was Moderation sieht und Zielperson betreten darf');
$sva = vm_sight($as($vad));
t(!isset(vm_move_targets($sva, $mem, $lobby)[$hidden]) && isset(vm_move_targets($sva, $sec, $lobby)[$hidden]), 'Vip-Lounge nur für Zielpersonen mit Zugang');
t(!isset(vm_move_targets(vm_sight($as($a18)), $mem, $lobby)[$adult]) && isset(vm_move_targets(vm_sight($as($a18)), $ad, $lobby)[$adult]), '18+-Ziel nur für Zielpersonen mit 18+');
$m = count($cmds());
t(err(fn() => $do($vad, 'move', $mem, ['channel' => $hidden])) !== '' && err(fn() => $do($mod, 'move', $mem, ['channel' => $adult])) !== '' && str_contains(err(fn() => $do($mod, 'move', $web, ['channel' => $side])), 'Browser') && count($cmds()) === $m, 'fremde Ziele und Browser-Sitzungen abgelehnt');
t(!preg_match('/name="channel".*Wim/s', vm_person($as($mod), $sight, user_load($web), gv_presence()[$web])) && str_contains(vm_person($as($mod), $sight, user_load($web), gv_presence()[$web]), 'Verschieben geht im Browser nicht'), 'Browser: kein Verschieben angeboten');
$aud = $all("SELECT user_id, action, detail FROM voice_audit WHERE action LIKE 'mod_%'");
t(count($aud) === 6 && array_unique(array_column($aud, 'user_id')) !== [] && !preg_match('/Mia|Zu laut|leiser|gn_|vm[a-z]+' . $tag . '/', implode(' ', array_column($aud, 'detail'))), 'voice_audit: je Aktion eine Zeile ohne Namen, Nummern Dritter oder Grund');
t($count("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Sprach-Moderation:%' AND detail LIKE ?", ['%gn_' . $mem . '%']) === 6, 'jede Aktion im Protokoll der Webseite');
$live = vo_sync_post(['op' => 'live'], time() + 5);
t($live['ok'] && array_column($live['cmds'], 'action') === ['mute', 'unmute', 'kick', 'text', 'move'] && $live['cmds'][4]['ch'] === 4, 'Sprachdienst holt die Befehle ab (V2-Schnittstelle)');
vo_sync_post(['op' => 'live', 'done' => [['id' => $live['cmds'][0]['id'], 'ok' => true], ['id' => $live['cmds'][2]['id'], 'ok' => false, 'err' => 'gone']]], time() + 6);
$db->prepare("UPDATE voice_commands SET done_at = ? WHERE state = 'sent' AND action = 'text'")->execute([time() - GV_CONFIRM - 5]);
$html = $view($mod);
t(str_contains($html, '<div class="vm-since">ausgeführt</div>') && str_contains($html, 'Person war nicht mehr verbunden') && str_contains($html, 'keine Bestätigung') && str_contains($html, 'wird ausgeführt'), 'Ergebnisse verständlich (abgelaufene werden vor der Anzeige abgeschlossen)');
$clear(); $std();
$do($vad, 'mute', $sec); $do($a18, 'mute', $ad, ['reason' => 'Intern-18']); $do($a18, 'move', $ad, ['channel' => $lobby, 'reason' => 'Raus-18']); $do($mod, 'mute', $mem);
$r = vm_recent(vm_sight($as($mod)));
t(count($r) === 1 && (int)$r[0]['user_id'] === $mem && $trace($view($mod)) === [] && !str_contains($view($mod), '-18'), 'letzte Aktionen: nichts aus unsichtbaren Kanälen');
t(count(vm_recent(vm_sight($as($a18)))) === 3 && count(vm_recent(vm_sight($as($vad)))) === 2, 'je nach Sicht');

// ---------- 4b. Verschieben nur in Kanäle, die die Zielperson betreten darf (der Dienst prüft nur Pflicht-Gruppen, murmur gar nichts) ----------
$clear(); $std(); $cdb = cl_db();
$club = function (string $name, array $set, array $members) use ($cdb, $tag): int {
    $cdb->prepare('INSERT INTO clubs (slug, name, owner, created) VALUES (?, ?, ?, ?)')->execute([strtolower($name) . $tag, $name, 'gn_0', time()]); $id = (int)$cdb->lastInsertId();
    foreach ($set as $k => $v) $cdb->prepare("UPDATE clubs SET $k = ? WHERE id = ?")->execute([$v, $id]);
    foreach ($members as $u) $cdb->prepare("INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, 'member', 'active', 1)")->execute([$id, gid_ident($u)[0]]);
    return $id;
};
foreach ([$mem, $web, $mod, $vad, $ad, $a18] as $u) nx_account_ensure(gid_ident($u)[0], 'x', 'Test');
$cOwn = $club('Eigenclub', [], [$mod, $mem]); $cSec = $club('Geheimclub', ['listed' => 0], [$mod, $web]); $cMem = $club('Fremdclub', ['listed' => 0], [$mem]);
$ev = function (int $c, string $title, array $set = []) use ($cdb): int {
    $cdb->prepare("INSERT INTO club_events (club_id, title, starts, ends, created_by, created) VALUES (?, ?, ?, ?, 'gn_0', 1)")->execute([$c, $title, time() - 60, time() + 3600]); $id = (int)$cdb->lastInsertId();
    foreach ($set + ['voice' => 1] as $k => $v) $cdb->prepare("UPDATE club_events SET $k = ? WHERE id = ?")->execute([$v, $id]);
    return $id;
};
$going = fn(int $e, int $u) => $cdb->prepare("INSERT INTO club_rsvp (event_id, vrc_id, status, created) VALUES (?, ?, 'going', 1)")->execute([$e, gid_ident($u)[0]]);
$eBoth = $ev($cOwn, 'Beide zugesagt'); $eMod = $ev($cOwn, 'Nur Moderation'); $going($eBoth, $mem); $going($eBoth, $mod); $going($eMod, $mod);
vo_auto_sync(); $db->exec('UPDATE voice_channels SET mumble_id = id + 1000 WHERE mumble_id < 0');
$cid = fn(string $kind, string $ref) => (int)$db->query("SELECT id FROM voice_channels WHERE archived = 0 AND kind = '$kind' AND ref = '$ref'")->fetchColumn();
$targets = vm_move_targets(vm_sight($as($mod)), $mem, $lobby);
t(isset($targets[$cid('club', (string)$cOwn)], $targets[$cid('event', (string)$eBoth)]), 'gemeinsamer Club und gemeinsames Event: angeboten');
t(!isset($targets[$cid('club', (string)$cSec)]) && !isset($targets[$cid('event', (string)$eMod)]), 'nicht gelisteter Club bzw. Event ohne Zusage der Zielperson: nicht angeboten');
t(!isset($targets[$cid('club', (string)$cMem)]) && !str_contains($view($mod), 'Fremdclub'), 'Club, den nur die Zielperson sieht: verrät die Auswahl nicht');
$plain = $view($mod); $_GET['move'] = (string)$mem; $open = $view($mod); $_GET['move'] = '999999'; $none = $view($mod); unset($_GET['move']);
t(!str_contains($plain, 'name="channel"') && str_contains($plain, 'tab=voicemod&amp;move=' . $mem . '#vm-' . $mem) && substr_count($open, 'name="channel"') === 1 && str_contains($open, 'value="' . $cid('club', (string)$cOwn) . '"') && !str_contains($open, 'Fremdclub') && !str_contains($none, 'name="channel"'), 'Zielkanäle erst bei „Verschieben …“ und nur für diese Person');
$n0 = count($cmds());
foreach ([['club', $cSec], ['event', $eMod], ['club', $cMem]] as [$k, $r]) t($cid($k, (string)$r) > 0 && str_contains(err(fn() => $do($mod, 'move', $mem, ['channel' => $cid($k, (string)$r)])), 'In diesen Kanal kann die Person nicht') && count($cmds()) === $n0, "von Hand gesendetes Ziel ($k) abgelehnt, gleiche Meldung");
t(err(fn() => $do($mod, 'move', $mem, ['channel' => 999999])) === err(fn() => $do($mod, 'move', $mem, ['channel' => $cid('club', (string)$cMem)])), 'verborgenes Ziel wie ein unbekanntes');
$tv = vm_move_targets(vm_sight($as($vad)), $mem, $lobby);
t(isset($tv[$cid('club', (string)$cMem)]) && !isset($tv[$cid('club', (string)$cSec)]) && !isset($tv[$cid('event', (string)$eMod)]), 'Voice-Admin sieht alles, die Grenze der Zielperson gilt trotzdem');
$cdb->prepare("UPDATE club_members SET status = 'left' WHERE club_id = ? AND vrc_id = ?")->execute([$cOwn, gid_ident($mem)[0]]);
t(!isset(vm_move_targets(vm_sight($as($mod)), $mem, $lobby)[$cid('club', (string)$cOwn)]), 'ausgetreten: sofort kein Ziel mehr');
foreach (['clubs', 'club_members', 'club_events', 'club_rsvp'] as $tb) $cdb->exec("DELETE FROM $tb"); vo_auto_sync(); $db->exec("DELETE FROM voice_channels WHERE archived = 1");

// ---------- 5. Sprach-Sperre ----------
$clear(); $std();
$vMem = $vid('mem'); $link($mem, $vMem); $two = $mk('two', $rMem, 'Mia Zweit'); vrc_link_history_note($two, $vMem);
$tokens = fn(int $u) => $count('SELECT COUNT(*) FROM voice_tokens WHERE user_id = ? AND used = 0', [$u]);
vo_issue(user_load($mem)); vo_issue(user_load($two)); vo_issue(user_load($web));
t($tokens($mem) === 1 && $tokens($two) === 1, 'vor der Sperre: offene Codes');
t(str_contains(err(fn() => $do($mod, 'lock', $mem, ['duration' => 'ewig'])), 'Dauer') && $count('SELECT COUNT(*) FROM voice_locks') === 0, 'unbekannte Dauer abgelehnt');
$msg = $do($mod, 'lock', $mem, ['duration' => '1h']);
$l = $all('SELECT * FROM voice_locks')[0];
t(str_contains($msg, '1 Stunde') && (int)$l['user_id'] === $mem && abs((int)$l['until'] - time() - 3600) < 10 && (int)$l['by_id'] === $mod && (int)$l['adult'] === 0, 'Sperre 1 h gespeichert');
t(count($cmds()) === 1 && $last()['action'] === 'kick' && (int)$last()['session'] === 0 && $last()['reason'] === 'Zu laut am Abend', 'dazu Hinauswurf jeder Sitzung mit Grund');
t($tokens($mem) === 0 && $tokens($two) === 0 && $tokens($web) === 1, 'offene Codes der Person ungültig, andere bleiben');
foreach (['gesperrtes Konto' => $mem, 'Zweitkonto derselben VRChat-ID' => $two] as $k => $u) {
    $e = err(fn() => vo_issue(user_load($u)));
    t(str_starts_with($e, 'Sprach-Sperre · bis ') && str_contains($e, 'Grund · Zu laut am Abend'), "vo_issue lehnt ab, mit Dauer und Grund ($k)");
    t(str_starts_with(vw_blocked(user_load($u)), 'Sprach-Sperre · '), "vw_blocked ($k)");
}
$active = function (int $u): ?bool { foreach (vo_sync_export()['users'] as $x) if ($x['uid'] === $u) return $x['active']; return null; };
t($active($mem) === false && $active($two) === false && $active($web) === true, 'Abgleich: active=false → Trennung, andere bleiben');
t(err(fn() => vo_issue(user_load($web))) === '' && !str_starts_with(vw_blocked(user_load($web)), 'Sprach-Sperre'), 'Unbeteiligte nicht betroffen');
vw_check(['uids' => [$mem]]);
$d = $all("SELECT detail FROM voice_audit WHERE action = 'web_kick' AND user_id = ?", [$mem]);
t($d && $d[0]['detail'] === 'Kein Zugang', 'voice_audit: neutral, weder Grund noch Hinweis auf eine (womöglich verborgene) Sperre');
$db->prepare('UPDATE voice_locks SET until = ?')->execute([time() - 5]);
t(err(fn() => vo_issue(user_load($mem))) === '' && err(fn() => vo_issue(user_load($two))) === '' && $active($mem) === true, 'Ablauf: wieder frei');
$clear(); $std(); $do($mod, 'lock', $mem, ['duration' => 'open']);
t(str_contains(err(fn() => vo_issue(user_load($mem))), 'bis zur Aufhebung') && (int)$all('SELECT until FROM voice_locks')[0]['until'] === 0, 'bis Aufhebung');
foreach (['24h' => 86400, '7d' => 604800] as $k => $secs) { $std(); $db->exec('DELETE FROM voice_locks'); $do($mod, 'lock', $mem, ['duration' => $k]); t(abs((int)$all('SELECT until FROM voice_locks')[0]['until'] - time() - $secs) < 10, "Dauer $k"); }
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, 0, 'x', 1, 1)")->execute([$owner]);
t(gv_blocking_lock($owner) === null && err(fn() => vo_issue(user_load($owner))) === '' && !str_starts_with(vw_blocked(user_load($owner)), 'Sprach-Sperre'), 'Besitzerin ist nie gesperrt');
$db->prepare('DELETE FROM voice_locks WHERE user_id = ?')->execute([$owner]);
t(err(fn() => $do($mod2, 'unlock', $mem, ['reason' => 'x'])) !== '' && $count('SELECT COUNT(*) FROM voice_locks') === 1, 'Aufheben braucht einen Grund');
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, 0, 'Zweit', ?, 1)")->execute([$two, $mod]);
t(str_contains($view($mod), 'Zu laut am Abend'), 'Sperren-Karte');
$do($mod2, 'unlock', $mem);
t($count('SELECT COUNT(*) FROM voice_locks') === 0 && err(fn() => vo_issue(user_load($two))) === '', 'Aufheben gilt für die ganze Person');
t(str_contains(err(fn() => $do($mod, 'unlock', $mem)), 'keine Sprach-Sperre'), 'ohne Sperre nichts aufzuheben');
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, 0, 'Chefsache', ?, 1)")->execute([$high, $owner]);
t(err(fn() => $do($mod, 'unlock', $high)) === VM_REFUSED, 'Sperre gegen höheren Rang hebt die Moderation nicht auf');
$clear();
// Sperre aus einem 18+-Kanal
$std(); $do($a18, 'lock', $ad, ['duration' => '24h', 'reason' => 'Intern-18']);
t((int)$all('SELECT adult FROM voice_locks')[0]['adult'] === 1 && (int)$last()['src_channel'] === $child, '18+-Zusammenhang gemerkt');
$h = $view($mod);
t($trace($h) === [] && !str_contains($h, 'Intern-18') && str_contains($h, 'Keine aktiven Sperren') && vm_locks(vm_sight($as($mod))) === [] && vm_recent(vm_sight($as($mod))) === [], 'ohne 18+-Moderator: keine Spur');
t(str_contains(err(fn() => $do($mod, 'unlock', $ad)), 'keine Sprach-Sperre') && $count('SELECT COUNT(*) FROM voice_locks') === 1, 'und nicht aufhebbar');
$here([[$ad, $lobby, 'app']]);
t(err(fn() => $do($mod, 'lock', $ad, ['duration' => '1h'])) === VM_GONE && $all('SELECT reason FROM voice_locks')[0]['reason'] === 'Intern-18', 'verborgene Sperre wird nicht überschrieben');
t($count("SELECT COUNT(*) FROM audit_log WHERE detail LIKE ?", ['%gn_' . $ad . '%']) === 0 && $count("SELECT COUNT(*) FROM voice_audit WHERE action LIKE 'mod_%' AND user_id = ?", [$a18]) === 0, 'allgemeine Protokolle: gar keine Zeile zur 18+-Aktion');
t($count("SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND target = ? AND detail LIKE '%Intern-18%'", ['gn_' . $ad]) > 0, 'geschütztes 18+-Protokoll: mit Ziel und Grund');
$db->prepare('UPDATE voice_channels SET adult = 0 WHERE id = ?')->execute([$adult]); $db->prepare('UPDATE voice_presence SET channel_id = ?')->execute([$lobby]);
t(!str_contains($view($mod), 'Intern-18') && vm_recent(vm_sight($as($vad))) === [], 'Kanal später nicht mehr 18+: alte Aktionen bleiben verborgen'); $db->prepare('UPDATE voice_channels SET adult = 1 WHERE id = ?')->execute([$adult]);
t($count("SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%Intern-18%'") === 0 && $count("SELECT COUNT(*) FROM voice_audit WHERE detail LIKE '%Intern-18%' OR detail LIKE '%18+%' AND action LIKE 'mod_%'") === 0, 'Protokolle ohne 18+-Grund');
t(str_contains($view($a18), 'Intern-18'), '18+-Moderation sieht sie');
$do($a18, 'unlock', $ad);
t($count('SELECT COUNT(*) FROM voice_locks') === 0, '18+-Moderation hebt auf');

// ---------- 6. Export ----------
$clear(); $std(); $do($mod, 'mute', $mem); $do($mod, 'lock', $mem, ['duration' => '1h']);
$x = gch_export($mem)['voice'];
t(array_column($x['commands'], 'action') === ['mute', 'kick'] && array_keys($x['commands'][0]) === ['action', 'created', 'reason'] && $x['lock']['reason'] === 'Zu laut am Abend', 'Export: eigene Befehle mit Aktion, Zeit, Grund und die Sperre');
t(!str_contains(json_encode($x), 'by_') && !str_contains(json_encode($x), 'Mona') && gch_export($web)['voice']['commands'] === [], 'ohne „von wem“, nichts von anderen');

// ---------- 7. Löschen und neu anlegen ----------
$clear(); $std(); $do($mod, 'lock', $mem, ['duration' => '7d']);
$vDel = $vid('del'); $del = $mk('del', $rMem, 'Dora Weg'); $link($del, $vDel);
$here([[$del, $lobby, 'app']]); $do($mod, 'lock', $del, ['duration' => 'open', 'reason' => 'Bleibt bestehen']);
require_once $root . '/inc/modules/gcqueer.php'; require_once $root . '/inc/modules/furry.php';
t(gid_keep_link(nc_person_ids('gn_' . $del)) && !gid_keep_link(['gn_' . $web]), 'aktive Sprach-Sperre hält die Zuordnung GhostID ↔ VRChat');
t(!gid_person_sanctioned('gn_' . $del) && !gq_sanctioned($vDel) && fy_account_ok($del, $vDel), 'sperrt aber nur die Sprache: keine allgemeine Sanktion (freiwillige Angaben, Fursona bleiben)');
t(konto_loeschen(user_load($del)) === [] && !user_load($del), 'gesperrtes Konto gelöscht');
t($count('SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$del]) === 1 && $count('SELECT COUNT(*) FROM voice_commands WHERE user_id = ?', [$del]) === 0 && $count('SELECT COUNT(*) FROM voice_audit WHERE user_id = ?', [$del]) === 0, 'Sperre bleibt, Befehle und Protokollzeilen weg');
t((int)$all('SELECT gone FROM voice_locks WHERE user_id = ?', [$del])[0]['gone'] === 1, 'Sperre gilt nur noch für die Person, nicht für die Nummer');
$neu = $mk('neu', $rMem, 'Dora Neu');
t(err(fn() => vo_issue(user_load($neu))) === '', 'neues Konto ohne VRChat noch frei');
$link($neu, $vDel);
t(str_contains(err(fn() => vo_issue(user_load($neu))), 'Bleibt bestehen') && str_starts_with(vw_blocked(user_load($neu)), 'Sprach-Sperre · '), 'mit derselben VRChat-ID wieder gesperrt');
gid_orphans_cron();
t(str_contains(err(fn() => vo_issue(user_load($neu))), 'Bleibt bestehen'), 'Aufräumen der Zuordnung lässt aktive Sperren wirken');
t(str_contains($view($mod), 'gelöschtes Konto'), 'Sperre des gelöschten Kontos bleibt sichtbar');
$here([[$neu, $lobby, 'app']]); $do($mod, 'unlock', $del);
t(err(fn() => vo_issue(user_load($neu))) === '' && $count('SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$del]) === 0, 'und aufhebbar');
// ohne VRChat-Verbindung: nicht wiedererkennbar → Zeile samt Grund geht mit; gv_care räumt Reste ohne Zuordnung
$solo = $mk('solo', $rMem, 'Sven Solo'); $here([[$solo, $lobby, 'app']]); $do($mod2, 'lock', $solo, ['duration' => 'open', 'reason' => 'Ohne VRChat']);
t(konto_loeschen(user_load($solo)) === [] && $count('SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$solo]) === 0 && $count("SELECT COUNT(*) FROM voice_locks WHERE reason = 'Ohne VRChat'") === 0, 'ohne VRChat gelöscht: Sperre samt Grund weg');
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, gone) VALUES (888888, 0, 'Rest', 1)")->execute(); gv_care();
t($count('SELECT COUNT(*) FROM voice_locks WHERE user_id = 888888') === 0, 'gv_care: Sperre ohne Zuordnung weg');
// Konto-Nummer neu vergeben: die alte Sperre trifft das fremde neue Konto nicht
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, gone, created) VALUES (?, 0, 'Fremder Grund', 1, 1)")->execute([$web]);
t(gv_blocking_lock($web) === null && !isset(gv_locked_uids()[$web]) && !str_contains($view($mod2), 'Fremder Grund'), 'neu vergebene Konto-Nummer erbt keine Sperre');
gv_care(); t($count("SELECT COUNT(*) FROM voice_locks WHERE reason = 'Fremder Grund'") === 0, '… und gv_care räumt sie weg');
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, ?, 'alt', ?, 1)")->execute([$del, time() - 5, $mod]);
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, ?, 'alt', ?, 1)")->execute([$web, time() - 5, $mod]);
gv_care();
t($count('SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$del]) === 0 && $count('SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$web]) === 1, 'gv_care: abgelaufene Sperren gelöschter Konten sofort, andere erst nach 90 Tagen');
$exp = $mk('exp', $rMem, 'Emil Abgelaufen');
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, ?, 'alt', ?, 1)")->execute([$exp, time() - 5, $mod]);
konto_loeschen(user_load($exp));
t($count('SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$exp]) === 0, 'abgelaufene Sperre geht beim Löschen');
t($count('SELECT COUNT(*) FROM voice_locks WHERE by_id = ?', [$mod]) > 0, 'Vorbereitung: Sperre von der Moderation');
konto_loeschen(user_load($mod));
t($count('SELECT COUNT(*) FROM voice_locks WHERE by_id = ?', [$mod]) === 0 && $count('SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$mem]) === 1 && $count('SELECT COUNT(*) FROM voice_audit WHERE user_id = ?', [$mod]) === 0,
    'gelöschte Moderation: „von wem“ und ihre Protokollzeilen weg, Sperren bleiben');

// ---------- 8. Lesefehler ----------
nc_db()->exec('ALTER TABLE accounts RENAME COLUMN user_id TO user_weg');
t(gv_blocking_lock($web)['unreadable'] === true && str_contains(err(fn() => vo_issue(user_load($web))), 'nicht prüfbar') && str_contains(vw_blocked(user_load($web)), 'nicht prüfbar'), 'Person nicht prüfbar → gesperrt');
t(gv_blocking_lock($mem)['reason'] === 'Zu laut am Abend' && gv_blocking_lock($owner) === null, 'direkte Sperre bleibt lesbar; Besitzerin nie');
$here([[$mem, $lobby, 'app'], [$web, $lobby, 'web'], [$ad, $child, 'app']]);
$exp = array_column(vo_sync_export()['users'], null, 'uid');
t($exp[$mem]['active'] === false && !isset($exp[$mem]['stale']) && $exp[$web]['active'] === true && ($exp[$web]['stale'] ?? null) === true, 'Community-DB gestört: direkt Gesperrte werden getrennt, andere als „stale“ gemeldet (Dienst behält den Stand der Anmeldung)');
t(!isset($exp[$ad]['stale']) && !in_array('gn_v18', $exp[$ad]['groups'], true), '… im 18+-Kanal weiter streng: ohne lesbare Freigabe kein 18+');
$here([]); $db->prepare('DELETE FROM voice_tokens WHERE user_id = ?')->execute([$mem]);
t((array_column(vo_sync_export()['users'], 'active', 'uid')[$mem] ?? null) === false, 'Gesperrte stehen immer im Abgleich (Neustart des Dienstes, „live“ gestört, Token älter als 24 h)');
$here([[$mem, $lobby, 'app'], [$web, $lobby, 'web']]);
$k = array_column(vw_check(['uids' => [$mem, $web]])['kick'], 'reason', 'uid');
t(array_keys($k) === [$mem] && str_contains($k[$mem], 'Zu laut am Abend'), 'Browser: bestehende Verbindungen bleiben, direkt Gesperrte nicht');
$std();
t(!vm_can_target($as($high), $web), 'Rang nicht prüfbar → keine Aktion');
$db->exec('DELETE FROM voice_locks');
t(gv_blocking_lock($web) === null, 'ohne aktive Sperre hängt die Anmeldung nicht an der Community-DB');
nc_db()->exec('ALTER TABLE accounts RENAME COLUMN user_weg TO user_id');
$db->exec('ALTER TABLE voice_locks RENAME COLUMN until TO until_weg');
t(gv_blocking_lock($web)['unreadable'] === true && str_contains(err(fn() => vo_issue(user_load($web))), 'gleich noch einmal') && $active($web) === true && vw_check(['uids' => [$web]])['kick'] === [], 'Sperren nicht lesbar → neu abgelehnt, Verbundene bleiben');
$db->exec('ALTER TABLE voice_locks RENAME COLUMN until_weg TO until');

// ---------- 9. „Ansicht als Rolle“, ohne 2FA, CSRF ----------
$std(); $clear();
test_2fa_session($high); $_SESSION['auth']['preview'] = $rMod; $pv = current_user(true);
t(!empty($pv['preview']) && str_contains(err(fn() => admin_voicemod_post('vm_do', ['op' => 'kick', 'uid' => $mem, 'reason' => 'Vorschau'])), 'Ansicht als Rolle') && str_contains(err(fn() => vm_act($pv, ['op' => 'kick', 'uid' => $mem, 'reason' => 'Vorschau'])), 'Ansicht als Rolle') && !vm_can_target($pv, $mem) && $cmds() === [], 'Vorschau: nichts ausführbar');
ob_start(); admin_voicemod_view(); $h = (string)ob_get_clean();
t(str_contains($h, 'Mia Mitglied') && !str_contains($h, '<form'), 'Vorschau: nur ansehen');
$own = $chan('Hohe Runde', 9, ['gn_role_' . $rHigh]);
t(isset(vm_sight(user_load($high))['seen'][$own]) && !isset(vm_sight($pv)['seen'][$own]), 'Vorschau: nur Kanäle der simulierten Rolle');
$_SESSION['auth']['preview'] = $rMem; $pm = current_user(true); $_SESSION['auth']['preview'] = $rMod; current_user(true);
t(!empty($pm['preview']) && !vm_may($pm), 'Vorschau als Rolle ohne Recht: kein Reiter');
unset($_SESSION['auth']['preview']); test_2fa_session($high); test_2fa_off(); current_user(true);
t(err(fn() => admin_voicemod_post('vm_do', ['op' => 'kick', 'uid' => $mem, 'reason' => 'ohne 2FA'])) !== '' && $cmds() === [], 'ohne 2FA-Anmeldung keine Aktion');
ob_start(); admin_voicemod_view(); $h = (string)ob_get_clean();
t(!str_contains($h, 'Mia Mitglied'), 'ohne 2FA-Anmeldung keine Namen');

$cfg = db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '';
file_put_contents($tmp . '/prepend.php', '<?php if (!defined("DATA_DIR")) { define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); } ' . $cfg);
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $tmp . '/prepend.php', '-S', '127.0.0.1:' . $port, '-t', $root], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$session = function (int $uid): array {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    ini_set('session.use_cookies', '0'); session_id(bin2hex(random_bytes(16)));
    auth_session();   // derselbe Sitzungs-Ordner und Cookie-Name wie im Test-Server
    $_SESSION = []; auth_start_session(user_load($uid)); test_2fa_session($uid);
    $out = [session_name() . '=' . session_id(), csrf_token()]; session_write_close();
    return $out;
};
$http = function (string $path, ?array $post, string $cookie) use ($port): array {
    $ctx = stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120,
        'header' => "Cookie: $cookie\r\n" . ($post === null ? '' : "Content-Type: application/x-www-form-urlencoded\r\nOrigin: http://127.0.0.1:$port\r\n"), 'content' => $post === null ? '' : http_build_query($post)]]);
    $body = (string)@file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    return [(int)substr($http_response_header[0] ?? '000 000', 9, 3), $body, implode("\n", $http_response_header ?? [])];
};
try {
    $std();
    $post = ['tab' => 'voicemod', 'action' => 'vm_do', 'op' => 'kick', 'uid' => $mem, 'reason' => 'Ueber das Formular'];
    [$cookie, $tok] = $session($high);
    [$c, $body] = $http('/admin.php?tab=voicemod', null, $cookie);
    t($c === 200 && str_contains($body, 'Mia Mitglied') && str_contains($body, 'name="_csrf"') && str_contains($body, 'Sprach-Moderation'), 'Seite lädt mit Menüpunkt und CSRF-Feld' . ($c === 200 ? '' : " ($c)"));
    t(!preg_match('/<script(?![^>]*\bsrc=)(?![^>]*application\/)[^>]*>(?!window\.PALETTE)/', (string)substr($body, (int)strpos($body, '<main'), (int)strpos($body, '</main>') - (int)strpos($body, '<main'))), 'keine Inline-Skripte im Reiter');
    [$c] = $http('/admin.php', $post, $cookie);
    t($c === 403 && $cmds() === [], 'ohne CSRF-Token: 403, nichts passiert');
    [$c, , $head] = $http('/admin.php', $post + ['_csrf' => $tok], $cookie);
    t($c === 302 && str_contains($head, 'tab=voicemod&msg=') && count($cmds()) === 1 && (int)$last()['by_id'] === $high, 'mit Token: Befehl angelegt' . ($c === 302 ? '' : " ($c)"));
    [$cookie, $tok] = $session($mem);
    [$c] = $http('/admin.php', $post + ['_csrf' => $tok], $cookie);
    t($c === 403 && count($cmds()) === 1, 'ohne Recht: 403');
    [$c, $body] = $http('/admin.php?tab=voicemod', null, $cookie);
    t(!str_contains($body, 'tab=voicemod'), 'ohne Recht kein Menüpunkt und keine Ansicht');
} finally { proc_terminate($proc); }

ob_end_flush();
echo "\n" . ($fails ? "$fails von $n fehlgeschlagen" : "alle $n bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
