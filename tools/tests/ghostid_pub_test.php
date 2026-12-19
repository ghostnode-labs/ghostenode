<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: öffentliche GhostID-Kennung (gn_ + 12 Zeichen Base32, Tabelle gid_public, Migration 21; nexusacct.php: gid_pub_of / gid_uid_of_pub /
 * nx_cid_norm / nx_cid_out). Erzeugung eindeutig + zufällig, Abbildung in beide Richtungen, alte Kennung gn_<zahl> bleibt als Eingabe gültig,
 * Mitgliederliste (rm_members) zeigt die neue Kennung, Sperren über die neue Kennung greifen. Nur Attrappen, kein Netz.
 *   php tools/tests/ghostid_pub_test.php        (SQLite)      php tools/ci/my.php tools/tests/ghostid_pub_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngidpub-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/community_rooms.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (Throwable $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nc = nc_db();
set_setting('discord_nsfw_off', '');
$GLOBALS['__rm_live_log'] = [];
$tag = bin2hex(random_bytes(3));

t(SITE_SCHEMA_VERSION >= 21 && in_array('gid_public', db_tables($db), true), 'Migration 21: Tabelle gid_public (' . $engine . ')');

$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PubUse' . $tag]); $rUse = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rUse, 'community.use']);
$U = [];
foreach (['a', 'b', 'mod'] as $k) $U[$k] = auth_create('pb' . $k . $tag, 'Test-Passwort-123!', $rUse, 'Pub ' . $k);
$user = fn(string $k) => user_load($U[$k]);
$A = fn(string $k, string $act, array $in = []) => gid_action($user($k), $act, $in);
$gn = fn(string $k) => 'gn_' . $U[$k];

// ---------- Erzeugung ----------
$pa = gid_pub_of($U['a']); $pb = gid_pub_of($U['b']);
t(preg_match('/^gn_[a-z2-7]{12}$/', $pa) === 1 && gid_pub_ok($pa), 'Format gn_ + 12 Zeichen Base32');
t($pa !== $pb && gid_pub_of($U['a']) === $pa, 'je Konto eindeutig und stabil (zweiter Aufruf = gleiche Kennung)');
t(!str_contains($pa, (string)$U['a']) || strlen($pa) === 15, 'enthält keine erkennbare Konto-Nummer (keine Ziffernform)');
$set = []; for ($i = 0; $i < 200; $i++) $set[gid_pub_new()] = 1;
t(count($set) === 200, 'zufällig: 200 neue Kennungen ohne Doppelte');
t(gid_pub_of(0) === '' && gid_pub_of(2000000000) === '', 'unbekanntes Konto → keine Kennung angelegt');
t(!nx_gn_ok($pa) && !nx_uid_ok($pa) && nx_gn_ok($gn('a')), 'alte Form bleibt nx_gn_ok, neue Form nie mit VRChat-ID oder alter Form verwechselbar');

// ---------- Abbildung beide Richtungen ----------
t(gid_uid_of_pub($pa) === $U['a'] && gid_uid_of_pub(strtoupper($pa)) === $U['a'] && gid_uid_of_pub('gn_aaaaaaaaaaaa') === 0 && gid_uid_of_pub($gn('a')) === 0, 'gid_uid_of_pub: neu → Konto, Altform/unbekannt → 0');
t(nx_cid_norm($pa) === $gn('a') && nx_cid_norm($gn('a')) === $gn('a') && nx_cid_norm('USR_X') === 'usr_x' && nx_cid_norm('gn_aaaaaaaaaaaa') === 'gn_aaaaaaaaaaaa', 'Eingabe: beide Formen → gn_<Konto>; unbekannte neue Form bleibt unverändert (wird abgelehnt)');
t(nx_cid_out($gn('a')) === $pa && nx_cid_out('usr_abc') === 'usr_abc' && nx_cid_out('gn_2000000000') === NX_GN_GONE && !nx_cid_ok(NX_GN_GONE) && !gid_pub_ok(NX_GN_GONE), 'Ausgabe: gn_<Konto> → öffentliche Kennung, VRChat-ID unverändert, unbekanntes Konto → Platzhalter (nie die Nummer)');
t(!nx_cid_ok('gn_aaaaaaaaaaaa'), 'erfundene neue Kennung ist keine gültige Kennung');

// ---------- Sperre über die neue Kennung ----------
gid_who($user('a')); gid_who($user('b')); gid_who($user('mod'));
t(gid_who($user('a'))['vrc_id'] === $gn('a'), 'gespeichert/intern bleibt gn_<Konto-Nummer> (App und Altdaten unberührt)');
t(in_array($gn('a'), nc_person_ids($pa), true) && in_array($gn('a'), nc_person_ids($gn('a')), true), 'nc_person_ids kennt die neue Kennung');
$M = ['vrc_id' => 'usr_' . str_repeat('7', 8) . '-1111-2222-3333-' . substr(str_repeat('7', 12) . $tag, 0, 12), '_mod' => true, '_nsfw' => false];
nc_mod($M, 'ban', ['vrc_id' => $pa, 'note' => 'Test']);
t((int)nc_sanction($gn('a'))['banned'] === 1 && err(fn() => $A('a', 'post', ['text' => 'x']), 'gesperrt'), 'globale Sperre über die neue Kennung greift auf gn_<Konto>');
nc_mod($M, 'unban', ['vrc_id' => $gn('a')]);
t((int)nc_sanction($gn('a'))['banned'] === 0, 'Aufheben über die alte Form');

// ---------- Mitgliederliste, Raum-Moderation ----------
$nc->prepare('INSERT INTO comm_roles (server_id, name, color, position, perms, everyone, created) VALUES (0, ?, \'\', 60, ?, 0, ?)')->execute(['PubMod' . $tag, rm_bits(['view', 'send', 'react', 'manage_messages', 'timeout', 'ban', 'audit']), time()]);
$rMod = (int)$nc->lastInsertId();
$nc->prepare('INSERT INTO comm_role_members (server_id, role_id, vrc_id) VALUES (0, ?, ?)')->execute([$rMod, $gn('mod')]);
$g0 = array_values(array_filter($A('mod', 'room_list')['servers'], fn($s) => $s['id'] === 0))[0];
$CH = (int)array_values(array_filter($g0['channels'], fn($c) => $c['legacy']))[0]['id'];
$A('a', 'room_feed', ['room' => $CH]);   // „anwesend“ im GhostNode-Server (comm_room_seen)
$mem = function () use ($A, $CH): array { $o = []; foreach ($A('mod', 'room_members', ['room' => $CH])['groups'] as $g) foreach ($g['members'] as $m) $o[] = $m['vrc_id']; return $o; };
$ids = $mem();
t(in_array($pa, $ids, true) && !in_array($gn('a'), $ids, true), 'rm_members: Konto erscheint mit der öffentlichen Kennung, nicht mit gn_<Nummer>');
$A('mod', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $pa]);
t((int)rm_sanction(0, $gn('a'))['banned'] === 1 && (int)$nc->query("SELECT COUNT(*) FROM comm_srv_sanctions WHERE vrc_id = '" . $pa . "'")->fetchColumn() === 0, 'Raum-Sperre über die neue Kennung: gespeichert unter gn_<Konto>, nicht unter der neuen Form');
t(err(fn() => $A('a', 'room_feed', ['room' => $CH]), 'gesperrt'), 'gesperrt: Konto kommt nicht mehr in den Raum');
$A('mod', 'room_mod', ['room' => $CH, 'do' => 'unban', 'vrc_id' => $gn('a')]);
t(is_array($A('a', 'room_feed', ['room' => $CH])['items']), 'Aufheben über die alte Form funktioniert weiter');
t(err(fn() => $A('mod', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => gid_pub_of($U['mod'])]), 'selbst'), 'Selbstschutz gilt auch über die neue Kennung');

// ---------- Folgen/Blockieren/Profil über die neue Kennung ----------
$A('b', 'follow', ['id' => $pa, 'on' => 1]);
t((int)$nc->query("SELECT COUNT(*) FROM comm_follows WHERE target = '" . $gn('a') . "'")->fetchColumn() === 1, 'Folgen über die neue Kennung: gespeichert unter gn_<Konto>');


// ---------- Ausgabe zentral (nx_out_public) und weitere Eingaben ----------
$post = $A('a', 'post', ['text' => 'Hallo #pub']); $pid = (int)$post['post']['id'];
t($post['post']['author'] === $pa, 'Beitrag: author in der Antwort = öffentliche Kennung');
$it = null; foreach ($A('b', 'feed', ['mode' => 'following'])['items'] as $x) if ((int)$x['id'] === $pid) $it = $x;
t($it && $it['author'] === $pa, 'Feed „Folge ich“: author öffentlich');
t(array_column($A('b', 'follows')['items'], 'vrc_id') === [$pa], 'Folge-ich-Liste: öffentliche Kennung');
t($A('b', 'profile', ['id' => $pa])['profile']['vrc_id'] === $pa, 'Profil über die neue Kennung: vrc_id öffentlich');
t($A('b', 'block', ['id' => $pa, 'on' => 1]) && array_column($A('b', 'blocks')['items'] ?? [], 'vrc_id') !== [$gn('a')], 'Blockieren über die neue Kennung, Liste zeigt nie gn_<Nummer>');
$A('b', 'block', ['id' => $gn('a'), 'on' => '']);
$o = nx_out_public(['vrc_id' => $gn('a'), 'name' => $gn('a'), 'x' => [['author' => $gn('b'), 'id' => 5, 'target' => 7, 'by' => 'usr_x']]]);
t($o['vrc_id'] === $pa && $o['name'] === $gn('a') && $o['x'][0]['author'] === $pb && $o['x'][0]['target'] === 7 && $o['x'][0]['by'] === 'usr_x', 'nx_out_public: nur Kennungs-Felder, Namen/Zahlen/VRChat-IDs unverändert');
[$rt, $rv] = nc_resolve_target($pa);
t($rt === $gn('a') && $rv === '', 'nc_resolve_target erkennt die neue Kennung');
// Club-Ziele (cl_action normalisiert target)
$c = $A('a', 'club_create', ['data' => json_encode(['name' => 'Pub-Club ' . $tag, 'slug' => 'pc' . $tag, 'descr' => 'Test', 'join_mode' => 'open', 'listed' => 1, 'rules' => str_repeat('Regel ', 5)])]);
$slug = (string)($c['slug'] ?? ('pc' . $tag));
$A('b', 'club_join', ['data' => json_encode(['club' => $slug])]);
$A('a', 'club_manage', ['data' => json_encode(['club' => $slug, 'do' => 'promote', 'target' => $pb])]);
t((string)$nc->query("SELECT role FROM club_members WHERE vrc_id = '" . $gn('b') . "'")->fetchColumn() === 'mod', 'Club: Ziel über die neue Kennung wirkt auf gn_<Konto>');
$mem = $A('a', 'club_view', ['data' => json_encode(['club' => $slug])]);
$vs = array_column($mem['members'] ?? $mem['items'] ?? [], 'vrc_id');
t($vs && in_array($pb, $vs, true) && !in_array($gn('b'), $vs, true), 'Club-Mitglieder: nie gn_<Nummer> in der Ausgabe');

// ---------- Rundum-Prüfung: keine Antwort an andere enthält eine gn_<Konto-Nummer> (auch nicht als Schlüssel oder in Protokoll-Texten) ----------
$leak = function ($o): string { $j = json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); return preg_match('/gn_[1-9][0-9]{0,9}(?![0-9a-z])/i', (string)$j, $m) ? $m[0] : ''; };
$A('b', 'block', ['id' => $pa, 'on' => '']);
$A('b', 'follow', ['id' => $pa, 'on' => 1]); $A('a', 'follow', ['id' => $pb, 'on' => 1]);
$A('b', 'post', ['text' => 'Antwort', 'parent' => $pid]); $A('b', 'react', ['id' => $pid, 'emoji' => NC_REACTIONS[0]]);
$A('a', 'club_post', ['data' => json_encode(['club' => $slug, 'text' => 'Club-Beitrag'])]);
$A('a', 'club_manage', ['data' => json_encode(['club' => $slug, 'do' => 'ban', 'target' => $pb])]);
$A('mod', 'room_mod', ['room' => $CH, 'do' => 'timeout', 'vrc_id' => '@pbb' . $tag, 'minutes' => 5]);
$calls = [['a', 'me', []], ['b', 'profile', ['id' => $pa]], ['b', 'feed', []], ['b', 'feed', ['author' => $pa]], ['b', 'thread', ['id' => $pid]], ['a', 'inbox', []],
    ['b', 'trends', []], ['a', 'friends', []], ['b', 'friends', []], ['b', 'follows', []], ['a', 'blocks', []],
    ['mod', 'room_members', ['room' => $CH]], ['mod', 'room_feed', ['room' => $CH]], ['mod', 'room_audit', ['server' => 0]], ['mod', 'room_list', []],
    ['a', 'club_view', ['data' => json_encode(['club' => $slug])]], ['a', 'club_list', ['data' => '{}']], ['a', 'club_moddash', ['data' => json_encode(['club' => $slug])]],
    ['a', 'club_stats', ['data' => json_encode(['club' => $slug])]], ['a', 'club_calendar', ['data' => '{}']]];
rm_audit(0, $gn('mod'), 'Altbestand', $gn('a'), 'Eingabe „x“ → ' . $gn('a') . ' (alt)');   // Protokollzeile von vor der Umstellung
$au = $A('mod', 'room_audit', ['server' => 0])['items'] ?? [];
t(count(array_filter($au, fn($x) => str_starts_with((string)$x['action'], 'Auszeit') && $x['target'] === $pb && str_contains((string)$x['detail'], $pb))) === 1
    && count(array_filter($au, fn($x) => $x['action'] === 'Altbestand' && $x['target'] === $pa && $x['detail'] === 'Eingabe „x“ → ' . $pa . ' (alt)')) === 1, 'Raum-Protokoll: Ziel und Freitext („Eingabe → …“, auch Altbestand) mit öffentlicher Kennung');
foreach ($calls as [$k, $act, $in]) {
    try { $o = $A($k, $act, $in); } catch (Throwable $e) { $o = ['error' => $e->getMessage()]; }
    t(($l = $leak($o)) === '', 'keine Konto-Nummer in „' . $act . '“' . ($l !== '' ? ' (gefunden: ' . $l . ')' : ''));
}
t($leak(nx_out_public(['detail' => 'x ' . $gn('a')])) !== '' && nx_text_out('Eingabe → ' . $gn('a') . ', ' . $gn('a') . 'x') === 'Eingabe → ' . $pa . ', ' . $gn('a') . 'x', 'Freitext bleibt in nx_out_public unberührt; nx_text_out ersetzt nur ganze Kennungen');
t(nx_out_public(['text' => $gn('a'), 'name' => $gn('a'), 'to' => $gn('a')]) === ['text' => $gn('a'), 'name' => $gn('a'), 'to' => $pa], 'Text-/Namensfelder nie verändert (keine Abfrage der Kennung über einen Text „gn_<Nummer>“)');
t(nw_is_owner(gid_pub_of((int)auth_owner_id() ?: $U['a'])) === nw_is_owner('gn_' . ((int)auth_owner_id() ?: $U['a'])), 'Besitzerin-Schutz erkennt auch die öffentliche Kennung');
$deep = ['vrc_id' => $gn('a')]; for ($i = 0; $i < 100; $i++) $deep = ['x' => $deep];
t(is_array(nx_out_public($deep)), 'nx_out_public: tiefe Strukturen ohne Fehler (Tiefe begrenzt)');

// ---------- Konto löschen ----------
$uDel = auth_create('pbdel' . $tag, 'Test-Passwort-123!', $rUse, 'Pub Del'); $pd = gid_pub_of($uDel);
t($pd !== '' && gid_uid_of_pub($pd) === $uDel, 'weiteres Konto hat eine Kennung');
gid_forget_user($uDel);
t(gid_uid_of_pub($pd) === 0 && !(int)$db->query('SELECT COUNT(*) FROM gid_public WHERE user_id = ' . $uDel)->fetchColumn(), 'gid_forget_user: gid_public-Zeile gelöscht');
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$uDel]);
t(nx_cid_out('gn_' . $uDel) === NX_GN_GONE && gid_pub_of($uDel) === '' && nx_cid_norm($pd) === $pd && !nx_cid_ok(nx_cid_norm($pd)), 'gelöschtes Konto: Ausgabe nur Platzhalter, alte öffentliche Kennung zeigt auf niemanden');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
exit($fails ? 1 : 0);
