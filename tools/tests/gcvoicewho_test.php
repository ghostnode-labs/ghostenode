<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostVoice „Wer ist da?“ (V3, inc/modules/gcvoice.php voice_who / voice_line, Ansicht „Sprachräume“): jede voice_show-Stufe, Freunde,
 * Blockieren, Sperren, fremde und 18+-Kanäle, veraltete Anwesenheit, Widerruf, „Ansicht als Rolle“, „Hier beitreten“, Mengenbremse.
 * Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, eingebauter PHP-Server auf 127.0.0.1. Kein Mumble, keine Brücke.
 *   php tools/tests/gcvoicewho_test.php      (SQLite)      php tools/ci/my.php tools/tests/gcvoicewho_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngvw-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
foreach (['GN_VOICE_HOST' => 'voice.test.invalid', 'GN_VOICE_KEYS_FILE' => $tmp . '/none.json', 'GN_VOICEWEB_KEYS_FILE' => $tmp . '/none.json',
    'GN_VOICEWEB_URL' => '', 'GN_VOICEWEB_TOKEN_SECRET' => '', 'GN_VOICEWEB_REDEEM_SECRET' => ''] as $k => $v) putenv("$k=$v");
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/gcprivacy.php';
require_once $root . '/inc/modules/gcvoice.php';
require_once $root . '/inc/modules/voiceweb.php';
ob_end_flush();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: get_class($e); } }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db();
$tag = bin2hex(random_bytes(3));
auth_create('chefin' . $tag, 'Test-Passwort-123!', 1, 'Chefin');
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $role('GvwUse', ['community.use']); $rOther = $role('GvwOther', ['community.use']); $rClub = $role('GvwClub', ['community.use']);
$mk = function (string $k, int $r, bool $vrc = false) use ($tag): array {
    $uid = auth_create('gvw' . $k . $tag, 'Test-Passwort-123!', $r, 'Name-' . $k);
    $vid = 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5($k . $tag), 8, 12);
    if ($vrc) vrc_save_account($uid, ['id' => $vid, 'displayName' => 'Name-' . $k], ['auth' => 'x']);
    return ['uid' => $uid, 'vid' => $vid, 'id' => $vrc ? $vid : 'gn_' . $uid, 'name' => 'Name-' . $k, 'k' => $k];
};
$user = fn(array $p): array => user_load($p['uid']);
$act = fn(array $p, string $a, array $in = [], array $extra = []) => gid_action($extra + $user($p), $a, $in);

// ---------- Personen ----------
$me = $mk('ich', $rUse, true);   // verknüpft und Verified 18+ mit NSFW: sähe 18+-Kanäle – „Wer ist da?“ trotzdem nie
$P = [];
foreach (['still', 'freund', 'fremd', 'einseitig', 'kanal', 'vrckanal', 'ichblock', 'blocktmich', 'bann', 'gnbann', 'aus', 'alt'] as $k) $P[$k] = $mk($k, $rUse, $k === 'vrckanal');
foreach (array_merge([$me], array_values($P)) as $p) gid_who($user($p));
nx_db()->prepare("UPDATE nexus_accounts SET age_status = '18+', age_checked = ?, age_until = ?, nsfw_on = 1, age_src = 'web' WHERE vrc_id = ?")->execute([time(), time() + 86400, $me['id']]);
$follow = fn(array $a, array $b) => $act($a, 'follow', ['id' => $b['id'], 'on' => '1']);
foreach (['freund', 'fremd', 'einseitig'] as $k) $act($P[$k], 'priv_set', ['k' => 'voice_show', 'v' => 'friends']);
foreach (['kanal', 'vrckanal', 'ichblock', 'blocktmich', 'bann', 'gnbann', 'aus', 'alt'] as $k) $act($P[$k], 'priv_set', ['k' => 'voice_show', 'v' => 'channel']);
$follow($me, $P['freund']); $follow($P['freund'], $me);
$follow($me, $P['einseitig']);
$follow($P['fremd'], $me);

// ---------- Kanäle ----------
vo_auto_sync();
$mid = 100;
$chan = function (string $name, array $o = []) use ($db, &$mid): int {
    $o += ['kind' => 'manual', 'ref' => '', 'see' => [], 'adult' => 0, 'parent' => 0, 'mumble' => ++$mid];
    $db->prepare('INSERT INTO voice_channels (name, kind, ref, auto, custom, see, speak, moderate, adult, parent, mumble_id, position, created, updated) VALUES (?, ?, ?, 0, 0, ?, \'[]\', \'[]\', ?, ?, ?, 0, ?, ?)')
        ->execute([$name, $o['kind'], $o['ref'], json_encode($o['see']), $o['adult'], $o['parent'], $o['mumble'], time(), time()]);
    return (int)$db->lastInsertId();
};
$lobby = (int)$db->query("SELECT id FROM voice_channels WHERE kind = 'public' AND ref = 'lobby'")->fetchColumn();
$db->prepare('UPDATE voice_channels SET mumble_id = 42 WHERE id = ?')->execute([$lobby]);
$open = $chan('Offen'); $foreign = $chan('Fremder Raum', ['see' => ['gn_role_' . $rOther]]);
$club = $chan('Club Neon', ['kind' => 'club', 'ref' => '7', 'see' => ['gn_role_' . $rUse]]);
$sub = $chan('Neon Hinterraum', ['kind' => 'club', 'ref' => '7:1', 'see' => ['gn_role_' . $rUse], 'parent' => $club]);
$other70 = $chan('Club Siebzig', ['kind' => 'club', 'ref' => '70', 'see' => ['gn_role_' . $rUse]]);
$event = $chan('Abendrunde', ['kind' => 'event', 'ref' => '3', 'see' => ['gn_role_' . $rUse], 'mumble' => -1]);
$adult = $chan('Geheim18', ['kind' => 'adult', 'adult' => 1]); $adultSub = $chan('Geheim18Unter', ['parent' => $adult]);

// ---------- Anwesenheit ----------
$live = fn(int $ts) => $db->prepare("INSERT INTO voice_settings (k, v) VALUES ('live_at', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v")->execute([sprintf('%012d', $ts)]);
$put = function (array $p, int $ch, ?int $seen = null) use ($db) {
    $db->prepare('DELETE FROM voice_presence WHERE user_id = ?')->execute([$p['uid']]);
    $db->prepare("INSERT INTO voice_presence (user_id, session, channel_id, client, muted, deaf, since, seen) VALUES (?, ?, ?, 'app', 0, 0, ?, ?)")->execute([$p['uid'], $p['uid'], $ch, time(), $seen ?? time()]);
};
foreach (array_merge([$me], array_values($P)) as $p) $put($p, $open);
$x = $mk('x1', $rOther); $y = $mk('x2', $rOther); gid_who($user($x)); $act($x, 'priv_set', ['k' => 'voice_show', 'v' => 'channel']);
$put($x, $foreign); $put($y, $adult);
$z = $mk('x3', $rUse); gid_who($user($z)); $act($z, 'priv_set', ['k' => 'voice_show', 'v' => 'channel']); $put($z, $adultSub);
$live(time());

// Blockieren, Sperren, Deaktivierung, alte Fassung
$act($me, 'block', ['id' => $P['ichblock']['id'], 'on' => '1']);
$act($P['blocktmich'], 'block', ['id' => $me['id'], 'on' => '1']);
nc_db()->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, 0, 1, \'\', \'\', ?)')->execute([$P['bann']['id'], time()]);
$db->prepare("INSERT INTO bans (user_id, label, kind, state, created) VALUES (?, 'Test', 'perm', 'active', ?)")->execute([$P['gnbann']['uid'], time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$P['gnbann']['uid'], time()]);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$P['aus']['uid']]);
gp_db()->prepare("UPDATE gc_privacy SET ver = 'alt' WHERE vrc_id = ? AND k = 'voice_show'")->execute([$P['alt']['id']]);

$who = function (array $p, array $extra = []) use ($act): array { $r = $act($p, 'voice_who', [], $extra); $r['by'] = array_column($r['channels'], null, 'id'); return $r; };
$line = fn(array $p, string $k, string $r) => $act($p, 'voice_line', ['kind' => $k, 'ref' => $r])['line'];
$d = $who($me);
$o = $d['by'][$open];
$COUNT = 1 + count($P);
t($d['state'] === 'ok' && $d['preview'] === false && $d['show'] === 'none', 'Stand „ok“, eigene Wahl Standard „none“');
t($o['n'] === $COUNT && $o['me'] === true, 'Zahl zählt alle Anwesenden (auch blockiert, gesperrt, verborgen), ich bin markiert');
$seen = $o['names'];
t($seen === [$P['freund']['name'], $P['kanal']['name'], $P['vrckanal']['name']], 'Namen nur: Freund („friends“, gegenseitig) und „channel“ (mit und ohne VRChat), sortiert: ' . implode(', ', $seen));
$json = json_encode($d, JSON_UNESCAPED_UNICODE);
foreach (['still' => 'none', 'fremd' => 'friends ohne Folgen von mir', 'einseitig' => 'friends, nur ich folge', 'ichblock' => 'von mir blockiert', 'blocktmich' => 'blockiert mich',
    'bann' => 'Community-Sperre', 'gnbann' => 'GhostNode-Bann', 'aus' => 'deaktiviert', 'alt' => 'veraltete Fassung'] as $k => $why)
    t(!str_contains($json, $P[$k]['name']), "kein Name: $why");
t(!preg_match('/gn_\d|usr_|gp_/', $json) && !array_diff(array_keys($o), ['id', 'parent', 'name', 'n', 'me', 'names', 'join']), 'keine Kennungen, keine weiteren Felder je Kanal');
t(isset($d['by'][$lobby], $d['by'][$club], $d['by'][$sub], $d['by'][$event]) && $d['by'][$sub]['parent'] === $club && $d['by'][$club]['n'] === 0, 'Kanalbaum mit Unterraum, leere Kanäle mit 0');
t(!isset($d['by'][$foreign]) && !str_contains($json, 'Fremder Raum') && !str_contains($json, $x['name']), 'fremder Kanal: weder Name noch Zahl');
$raw = array_column(vo_channels_for($user($me), 'self')['channels'], 'id');
t(in_array($adult, $raw, true) && in_array($adultSub, $raw, true), 'Vorbedingung: Verified 18+ mit NSFW sieht die 18+-Kanäle in der Kanalliste');
t(!isset($d['by'][$adult]) && !isset($d['by'][$adultSub]) && !str_contains($json, 'Geheim18') && !str_contains($json, $z['name']), '18+-Kanäle (auch geerbt): keine Spur, auch keine Zahl');
t(array_sum(array_column($d['channels'], 'n')) === $COUNT, 'Gesamtzahl ohne fremde und 18+-Kanäle');
$dk = $who($P['kanal']); $ds = $who($P['still']);
t($dk['by'][$open]['n'] === $COUNT && $ds['by'][$open]['n'] === $COUNT, 'Zahl ist für jeden gleich (verrät nicht, wer wen blockiert)');
t(!in_array($P['freund']['name'], $ds['by'][$open]['names'], true) && in_array($P['ichblock']['name'], $ds['by'][$open]['names'], true), '„friends“ nur für Freunde; Blockierung gilt nur zwischen den beiden');
t(!in_array($me['name'], $ds['by'][$open]['names'], true) && $ds['by'][$open]['me'] === true && !in_array($P['still']['name'], $ds['by'][$open]['names'], true), 'mich selbst sehe ich immer (als „du“), andere mich bei „none“ nicht');
t($dk['show'] === 'channel' && $dk['by'][$open]['me'] === true && !in_array($P['kanal']['name'], $dk['by'][$open]['names'], true), 'eigener Name steht nicht doppelt in der Liste');

// ---------- Widerruf sofort, Freundschaft endet, Stufe gewechselt ----------
$act($P['kanal'], 'priv_set', ['k' => 'voice_show', 'v' => 'none']);
$d2 = $who($me);
t(!in_array($P['kanal']['name'], $d2['by'][$open]['names'], true) && $d2['by'][$open]['n'] === $COUNT, 'Widerruf wirkt sofort, Zahl bleibt');
$act($P['freund'], 'follow', ['id' => $me['id'], 'on' => '0']);
t(!in_array($P['freund']['name'], $who($me)['by'][$open]['names'], true), 'entfolgt → „friends“ zeigt den Namen nicht mehr');
$act($P['freund'], 'priv_set', ['k' => 'voice_show', 'v' => 'channel']);
t(in_array($P['freund']['name'], $who($me)['by'][$open]['names'], true), 'Stufe „channel“ zeigt ihn auch ohne Freundschaft');
$act($me, 'priv_set', ['k' => 'voice_show', 'v' => 'friends']);
t($who($me)['show'] === 'friends', 'eigene Wahl wird mitgeliefert');
// Zustimmung hängt an Konto UND Kennung
vrc_save_account($P['freund']['uid'], ['id' => $P['freund']['vid'], 'displayName' => $P['freund']['name']], ['auth' => 'x']); gid_who($user($P['freund']));
t(!in_array($P['freund']['name'], $who($me)['by'][$open]['names'], true), 'VRChat verbunden (neue Kennung) → Wahl gilt nicht mehr');

// ---------- Veraltet, ausgeschaltet ----------
$put($P['still'], $lobby, time() - GV_STALE - 5);
t($who($me)['by'][$lobby]['n'] === 0, 'Zeile älter als 90 s zählt nicht');
$live(time() - GV_STALE - 5);
$s = $who($me);
t($s['state'] === 'stale' && !array_filter($s['channels'], fn($c) => $c['n'] || $c['names'] || $c['me']) && count($s['channels']) > 3, 'Meldung älter als 90 s: leer, „keine Angabe“, Kanäle bleiben');
$db->exec("DELETE FROM voice_settings WHERE k = 'live_at'");
t($who($me)['state'] === 'stale', 'noch nie eine Meldung → keine Angabe');
$live(time() + 4000); t($who($me)['state'] === 'stale', 'Empfangszeit weit in der Zukunft (Uhr zurückgestellt) → keine Angabe');
// Uhr des Dienstes geht 200 s nach: seine Meldungen gelten trotzdem; verspätete ändern weder Stand noch Frische
require_once $root . '/inc/modules/gcvoicelive.php';
$rows = $db->query('SELECT * FROM voice_presence')->fetchAll(PDO::FETCH_ASSOC);
$db->exec("DELETE FROM voice_settings WHERE k IN ('live_ts', 'live_at')");
$msg = fn(int $ts, int $ch) => gv_live(['ts' => $ts, 'users' => [['session' => 1, 'uid' => $me['uid'], 'ch' => $ch, 'client' => 'app', 'mute' => false, 'deaf' => false]]])['ok'];
$openMid = (int)$db->query('SELECT mumble_id FROM voice_channels WHERE id = ' . $open)->fetchColumn();
t($msg(time() - 200, $openMid) && ($s = $who($me))['state'] === 'ok' && $s['by'][$open]['me'], 'Uhr des Sprachdienstes geht nach: Stand gilt ab Empfang');
$live(time() - GV_STALE - 5);
t(!$msg(time() - 201, 42) && !$msg(time() - 230, 42) && ($s = $who($me))['state'] === 'stale' && (int)$db->query('SELECT channel_id FROM voice_presence')->fetchColumn() === $open, 'verspätete Meldung: Anwesenheit bleibt, gilt nicht als frisch');
$db->exec('DELETE FROM voice_presence');
foreach ($rows as $w) $db->prepare('INSERT INTO voice_presence (' . implode(', ', array_keys($w)) . ') VALUES (' . implode(', ', array_fill(0, count($w), '?')) . ')')->execute(array_values($w));
$live(time());
vo_set(['enabled' => '0']); $s = $who($me);
t($s['state'] === 'off' && $s['channels'] === [], 'Sprachräume aus: keine Kanäle'); vo_set(['enabled' => '1']);

// ---------- „Hier beitreten“ ----------
t(!array_filter($who($me)['channels'], fn($c) => $c['join']), 'Browser-Sprachraum nicht eingerichtet: kein „beitreten“');
putenv('GN_VOICEWEB_URL=wss://voiceweb.test.invalid/ws'); putenv('GN_VOICEWEB_TOKEN_SECRET=' . str_repeat('t', 40)); putenv('GN_VOICEWEB_REDEEM_SECRET=' . str_repeat('r', 40));
$d = $who($me);
t($d['by'][$open]['join'] === true && $d['by'][$event]['join'] === false, 'eingerichtet: beitreten nur, wo der Kanal am Sprachserver steht');
$browser = array_column(vw_channels($user($me))['channels'], 'id');
t(!array_diff(array_column(array_filter($d['channels'], fn($c) => $c['join']), 'id'), $browser), 'jeder „beitreten“-Kanal steht auch in der Kanalwahl des Sprachraums');
set_setting('voiceweb_enabled', '0'); t(!array_filter($who($me)['channels'], fn($c) => $c['join']), 'Sprachraum im Browser aus: kein „beitreten“'); set_setting('voiceweb_enabled', '1');

// ---------- Sammelkanal „Events“ mit nur einem geschützten Raum ----------
$rootEv = $chan('Events', ['kind' => 'event', 'ref' => 'root']);
$evAdult = $chan('Geheimtreff', ['kind' => 'event', 'ref' => '8', 'adult' => 1, 'parent' => $rootEv]);
$d = $who($me);
t(!isset($d['by'][$rootEv]) && !str_contains(json_encode($d), 'Geheimtreff') && $line($me, 'event', '8') === null, 'Sammelkanal ohne jugendfreien Raum darunter erscheint nicht (kein Hinweis auf 18+)');
t(!in_array($rootEv, array_column(vw_channels($user($me))['channels'], 'id'), true), '… auch nicht in der Kanalwahl des Browser-Sprachraums');
$evOk = $chan('Spieleabend', ['kind' => 'event', 'ref' => '9', 'parent' => $rootEv]);
t(isset($who($me)['by'][$rootEv], $who($me)['by'][$evOk]), '… mit sichtbarem Raum schon');
t(!array_diff([$rootEv, $evOk], array_column(vw_channels($user($me))['channels'], 'id')), '… in der Kanalwahl ebenso');
$db->exec('DELETE FROM voice_channels WHERE id IN (' . "$rootEv, $evAdult, $evOk)");

// ---------- Sperren über alle Kennungen, gebündelt ----------
$pub = nx_cid_out($P['kanal']['id']);
$gone = 'gn_' . (900000 + random_int(1, 9999)); $goneV = 'usr_dddddddd-1111-2222-3333-' . substr(md5('weg' . $tag), 0, 12); $reuse = 'usr_eeeeeeee-1111-2222-3333-' . substr(md5('neu' . $tag), 0, 12);
nc_gid_merges_schema();
foreach ([[0, $gone, $goneV], [0, $P['still']['id'], $reuse], [$P['fremd']['uid'], $P['fremd']['id'], 'USR_FFFFFFFF-1111-2222-3333-' . substr(md5('alt' . $tag), 0, 12)]] as [$u, $g, $v])
    nc_db()->prepare("INSERT INTO gid_merges (user_id, gn_id, vrc_id, snapshot, at) VALUES (?, ?, ?, '', 1)")->execute([$u, $g, $v]);
set_setting('vrc_last_' . $P['still']['uid'], 'usr_abababab-1111-2222-3333-' . substr(md5('zuletzt' . $tag), 0, 12));
$ids = array_merge([$me['id'], 'gn_' . $me['uid'], $pub, strtoupper($P['vrckanal']['id']), 'gn_' . $P['vrckanal']['uid'], $P['freund']['vid'], $gone, $goneV, $reuse, strtolower('usr_ffffffff-1111-2222-3333-' . substr(md5('alt' . $tag), 0, 12)),
    (string)setting('vrc_last_' . $P['still']['uid']), 'gn_999999999', 'usr_00000000-0000-0000-0000-000000000000', 'quatsch', ''], array_column($P, 'id'), array_column($P, 'vid'));
$many = nc_person_ids_many($ids); $diff = [];
foreach ($ids as $id) { $a = nc_person_ids($id); $b = $many[strtolower($id)] ?? null; sort($a); if ($b !== null) sort($b); if ($a !== $b) $diff[] = $id; }
t(!$diff, 'nc_person_ids_many = nc_person_ids für jede Kennung (' . count($ids) . ')' . ($diff ? ': ' . implode(', ', $diff) : ''));
$names = fn(array $p) => $who($p)['by'][$open]['names'];
$vk = $P['vrckanal'];
t(in_array($vk['name'], $names($P['still']), true), 'Vorbedingung: Name sichtbar');
$bl = fn(string $a, string $b, bool $on) => $on ? nx_db()->prepare('INSERT INTO chat_blocks (owner, blocked, created) VALUES (?, ?, ?)')->execute([$a, $b, time()]) : nx_db()->prepare('DELETE FROM chat_blocks WHERE owner = ? AND blocked = ?')->execute([$a, $b]);
$bl($P['still']['id'], 'gn_' . $vk['uid'], true);
t(!in_array($vk['name'], $names($P['still']), true) && $who($P['still'])['by'][$open]['n'] === $who($me)['by'][$open]['n'], 'unter früherer Kennung blockiert → kein Name, Zahl gleich'); $bl($P['still']['id'], 'gn_' . $vk['uid'], false);
$bl($vk['id'], (string)setting('vrc_last_' . $P['still']['uid']), true);
t(!in_array($vk['name'], $names($P['still']), true), 'hat eine frühere Kennung von mir blockiert → kein Name'); $bl($vk['id'], (string)setting('vrc_last_' . $P['still']['uid']), false);
$db->prepare("INSERT INTO bans (user_id, label, kind, state, created) VALUES (0, 'Test', 'perm', 'active', ?)")->execute([time()]); $ban = (int)$db->lastInsertId();
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'vrc', ?, ?)")->execute([$ban, $vk['id'], time()]);
t(!in_array($vk['name'], $names($P['still']), true), 'GhostNode-Bann über die VRChat-ID → kein Name'); $db->exec("UPDATE bans SET state = 'lifted' WHERE id = $ban");
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 86400), $vk['uid']]);
t(!in_array($vk['name'], $names($P['still']), true), 'abgelaufenes Konto → kein Name'); $db->prepare('UPDATE users SET expires_at = NULL WHERE id = ?')->execute([$vk['uid']]);
t(in_array($vk['name'], $names($P['still']), true), 'danach wieder sichtbar');

// ---------- „Ansicht als Rolle“ ----------
$prev = ['preview' => ['role' => 'x', 'real_role' => 'y'], 'role_id' => $rOther, 'permissions' => ['community.use']];
$d = $who($me, $prev);
t($d['preview'] === true && isset($d['by'][$open], $d['by'][$foreign]) && !isset($d['by'][$club]) && !isset($d['by'][$adult]), 'Vorschau: nur Kanäle der simulierten Rolle, nie 18+');
t(!array_filter($d['channels'], fn($c) => $c['names'] !== [] || $c['join']), 'Vorschau: keine Namen, kein Beitreten');
t(err(fn() => $act($me, 'priv_set', ['k' => 'voice_show', 'v' => 'channel'], $prev)) !== '' && gp_value($me['id'], 'voice_show') === 'friends', 'Vorschau: Wahl nicht änderbar');

// ---------- Zeile für Clubs und Events ----------
$put($P['kanal'], $club); $put($P['fremd'], $sub); $put($P['alt'], $other70);
$l = $line($me, 'club', '7');
t($l !== null && $l['n'] === 2 && $l['ch'] === $club && $l['join'] === true && $l['url'] === 'community.php?v=voice&join=' . $club . '#voiceweb', 'Club-Zeile: Unterräume zählen mit, Club 70 nicht, Link wählt den Hauptkanal vor');
$put($P['still'], $event); $l = $line($me, 'event', '3');
t($l['n'] === 1 && $l['join'] === false && $l['url'] === 'community.php?v=voice', 'Event-Zeile ohne Kanal am Server: Zahl, Link ohne Vorwahl');
t($line($x, 'club', '7') === null && $line($me, 'club', '999') === null && $line($me, 'club', '7:1') === null && $line($me, 'public', '7') === null && $line($me, 'club', "7\n") === null, 'ohne Zugang/unbekannt/ungültig: keine Zeile');
t(gv_room_line(gid_who($user($me)), $user($me), 'club', '7')['n'] === 2, 'PHP-Schnittstelle gv_room_line');
$cl = gv_club_lines(gid_who($user($me)), $user($me), 'list', ['items' => [['id' => 7, 'my_role' => 'member'], ['id' => 7, 'my_role' => ''], ['id' => 999, 'my_role' => 'owner'], ['id' => 7, 'my_role' => 'banned']]]);
t($cl['items'][0]['voice_line']['n'] === 2 && $cl['items'][0]['voice_line']['ch'] === $club && !isset($cl['items'][1]['voice_line']) && !isset($cl['items'][2]['voice_line']) && !isset($cl['items'][3]['voice_line']), 'Club-Liste: Zeile nur bei eigenem Club mit Raum, vom Server');
$ca = gv_club_lines(gid_who($user($me)), $user($me), 'calendar', ['items' => [['id' => 3, 'voice' => true, 'voice_until' => time() + 100], ['id' => 3, 'voice' => false, 'voice_until' => time() + 100], ['id' => 3, 'voice' => true, 'voice_until' => time() - 1]]]);
t($ca['items'][0]['voice_line']['n'] === 1 && !isset($ca['items'][1]['voice_line']) && !isset($ca['items'][2]['voice_line']), 'Kalender: Zeile nur beim Event mit (noch) Sprachraum');
t(gv_club_lines(gid_who($user($x)), $user($x), 'list', ['items' => [['id' => 7, 'my_role' => 'member']]])['items'][0] === ['id' => 7, 'my_role' => 'member'], 'ohne Zugang zum Kanal: keine Zeile');
$live(time() - GV_STALE - 5); t($line($me, 'club', '7')['n'] === null, 'veraltet: Zeile ohne Zahl'); $live(time());
t(err(fn() => $act($me, 'voice_nix')) === 'Unbekannte Aktion.', 'unbekannte voice_-Aktion');
$no = $mk('ohne', $role('GvwNo', []));
t(str_contains(err(fn() => $act($no, 'voice_who')), 'Recht'), 'ohne community.use nichts');

// ---------- Seite, CSRF, Mengenbremse ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); ' . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); require_once "inc/core/websec.php"; echo csrf_token(); exit; }'
    . ' if ($f === "community.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path, ?array $post = null, array $head = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_COOKIEJAR => $tmp . '/jar', CURLOPT_COOKIEFILE => $tmp . '/jar', CURLOPT_HTTPHEADER => $head]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, $r];
};
[, $csrf] = $http('/__login?uid=' . $me['uid']);
$head = ['X-CSRF-Token: ' . trim($csrf), 'Origin: http://127.0.0.1:' . $port, 'Accept: application/json'];
[$c, $b] = $http('/community.php?v=voice');
$js = (string)file_get_contents($root . '/assets/js/gc-voice.js');
t(!preg_match('/vwConnect|vwPtt|getUserMedia|\.click\(|innerHTML/', $js), 'Skript berührt weder „Verbinden“ noch Mikrofon');
t($c === 200 && str_contains($b, 'id="a-voice"') && str_contains($b, 'id="gvShow"') && str_contains($b, 'assets/css/gc-voice.css') && str_contains($b, 'assets/js/gc-voice.js') && str_contains($b, 'id="voiceweb"')
    && strpos($b, 'gc-voice.js') < strpos($b, 'assets/js/voiceweb.js') && str_contains($b, 'das ist in Mumble so eingebaut') && !str_contains($b, $P['vrckanal']['name']), 'Seite: Ansicht + Sprachraum, Hinweis neben dem Schalter, keine Namen im HTML');
[$c] = $http('/community.php', ['act' => 'voice_who']);
t($c === 403, 'ohne CSRF-Token abgelehnt');
// die Bremse zählt je angefangener Kalenderminute: nicht kurz vor dem Wechsel beginnen (langsamer Rechner → sonst zwei Fenster)
if (time() % 60 > 25) sleep(61 - time() % 60);
$codes = []; $first = '';
for ($i = 0; $i < 62; $i++) { [$c, $b] = $http('/community.php', ['act' => 'voice_who'], $head); $codes[] = $c; if ($i === 0) $first = $b; }
t(($j = json_decode($first, true)) && ($j['state'] ?? '') === 'ok' && array_column($j['channels'], 'n', 'id')[$open] > 0, 'HTTP: voice_who liefert den Stand');
$ok = count(array_filter($codes, fn($c) => $c === 200));
t($ok >= 59 && $ok <= 61 && end($codes) === 429, "eigene Mengenbremse ($ok × 200, dann 429)");
[$c] = $http('/community.php', ['act' => 'priv_get'], $head);
t($c === 200, 'Bremse trifft nur voice_ (Schalter bleibt erreichbar)');
proc_terminate($proc);

echo "\n$n Prüfungen, $fails Fehler\n";
if (!$fails) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($tmp); }
exit($fails ? 1 : 0);
