<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostCommunity „Gemeinsames Netzwerk“ (inc/modules/gcnetwork.php) – Einwilligungen, Blockieren, Sperren, Clubs, Grenze, Rechte,
 * Mengenbremse, Leistung, Quelltext. Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, kein Netz (außer eingebautem PHP-Server).
 *   php tools/tests/gcnetwork_test.php        (SQLite)      php tools/ci/my.php tools/tests/gcnetwork_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngcnet-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/gcnetwork.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/community.php';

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
$rUse = $role('GnUse', ['community.use']); $rNo = $role('GnNo', []);
$vidOf = fn(string $k) => 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5($k . $tag), 8, 12);
$mk = function (string $k, bool $vrc = false, ?int $r = null, string $name = '') use ($tag, $rUse, $vidOf): array {
    $uid = auth_create('gn' . $k . $tag, 'Test-Passwort-123!', $r ?? $rUse, $name !== '' ? $name : 'Name ' . $k);
    if ($vrc) vrc_save_account($uid, ['id' => $vidOf($k), 'displayName' => $name !== '' ? $name : 'Name ' . $k], ['auth' => 'x']);
    $p = ['uid' => $uid, 'vid' => $vidOf($k), 'id' => $vrc ? $vidOf($k) : 'gn_' . $uid];
    gid_who(user_load($uid));
    return $p;
};
$user = fn(array $p): array => user_load($p['uid']);
$follow = function (array $a, array $b): void { nc_db()->prepare('INSERT OR IGNORE INTO comm_follows (vrc_id, target, created) VALUES (?, ?, 1)')->execute([$a['id'], $b['id']]); };
$unfollow = function (array $a, array $b): void { nc_db()->prepare('DELETE FROM comm_follows WHERE vrc_id = ? AND target = ?')->execute([$a['id'], $b['id']]); };
$friends = function (array $a, array $b) use ($follow): void { $follow($a, $b); $follow($b, $a); };
$net = fn(array $p, bool $on) => gid_action($user($p), 'priv_set', ['k' => 'net_on', 'v' => $on ? '1' : '0']);

$me = $mk('me'); $a = $mk('a', false, null, 'Anna'); $b = $mk('b', false, null, 'Bert'); $c = $mk('c', true, null, 'Cleo'); $stranger = $mk('s');
foreach ([$a, $b, $c] as $p) $friends($me, $p);
$friends($a, $b); $friends($b, $c); $friends($a, $stranger); $friends($b, $stranger);
$get = fn(?array $p = null, array $extra = []) => gid_action($extra + $user($p ?? $me), 'net_get', []);
$pub = fn(array $p) => nx_cid_out($p['id']);
$ids = fn(array $r) => array_column($r['nodes'], 'id');
$pair = function (array $r, array $x, array $y) use ($pub): bool { foreach ($r['edges'] as $e) if (!array_diff([$pub($x), $pub($y)], $e)) return true; return false; };

// ---------- Standard und Einwilligung ----------
$r = $get();
t(array_keys($r) === ['nodes', 'edges', 'clubs', 'capped', 'on', 'preview'] && $r['edges'] === [] && $r['clubs'] === [] && $r['on'] === false && $r['capped'] === false, 'Standard: keine Kante, keine Club-Gruppe, keine Zahl verborgener Einträge');
t(array_column($r['nodes'], 'name') === ['Anna', 'Bert', 'Cleo'] && $ids($r) === [$pub($a), $pub($b), $pub($c)] && array_keys($r['nodes'][0]) === ['id', 'name'], 'Knoten: genau meine Freunde, nach Name, nur Kennung und Name');
t(!preg_match('/gn_[0-9]{1,10}"/', json_encode($r)) && $pub($c) === $c['vid'], 'Kennungen nur öffentlich (gn-Konten) bzw. VRChat-ID');
$net($a, true);
t($get()['edges'] === [], 'nur eine Person (A) eingewilligt → keine Kante');
$net($a, false); $net($b, true);
t($get()['edges'] === [], 'nur die andere (B) → keine Kante');
$net($a, true);
$r = $get();
t($r['edges'] === [[$pub($a), $pub($b)]], 'beide → genau die Kante A–B (B–C nicht: C hat aus)');
t(!$pair($r, $a, $stranger) && !in_array($pub($stranger), $ids($r), true), 'Fremde (nicht meine Freunde) erscheinen nie');
$net($c, true);
$r = $get();
t(count($r['edges']) === 2 && $pair($r, $b, $c) && !$pair($r, $a, $c), 'B und C (VRChat) → Kante; A–C sind nicht befreundet');
t($r['on'] === false, 'mein eigenes net_on ist für die Ansicht egal');
$net($me, true);
t($get()['on'] === true && count($get()['edges']) === 2, 'eigener Schalter wird angezeigt');
$net($me, false);
$net($b, false);
t($get()['edges'] === [], 'Widerruf von B entfernt beide Kanten');
$net($b, true);
$unfollow($b, $a);
t(!$pair($get(), $a, $b) && count($get()['nodes']) === 3, 'B folgt A nicht mehr → keine Kante, keine Meldung');
$follow($b, $a);
$unfollow($me, $c);
t($ids($get()) === [$pub($a), $pub($b)] && count($get()['edges']) === 1, 'Freundschaft mit mir endet still');
$follow($me, $c);
gp_db()->prepare("UPDATE gc_privacy SET ver = 'alt' WHERE uid = ? AND k = 'net_on'")->execute([$b['uid']]);
t($get()['edges'] === [], 'veraltete Fassung der Einwilligung zählt nicht');
$net($b, true);
// Reihenfolge nur nach Name, nie nach interner Konto-Nummer (Zoe hat die kleinere)
$z = $mk('z', false, null, 'Zoe'); $k = $mk('k', false, null, 'Kai'); $friends($me, $z); $friends($me, $k); $friends($z, $k); $friends($z, $a); $net($z, true); $net($k, true);
t($get()['edges'] === [[$pub($a), $pub($b)], [$pub($a), $pub($z)], [$pub($b), $pub($c)], [$pub($k), $pub($z)]], 'Kanten in der Reihenfolge der Namen');
$unfollow($me, $z); $unfollow($me, $k);

// ---------- Blockieren ----------
$block = function (array $x, array $y, bool $on): void {
    if ($on) nx_db()->prepare('INSERT OR IGNORE INTO chat_blocks (owner, blocked, created) VALUES (?, ?, 1)')->execute([$x['id'], $y['id']]);
    else nx_db()->prepare('DELETE FROM chat_blocks WHERE owner = ? AND blocked = ?')->execute([$x['id'], $y['id']]);
};
foreach ([[$me, $a, 'ich blockiere A'], [$a, $me, 'A blockiert mich']] as [$x, $y, $name]) {
    $block($x, $y, true); $r = $get();
    t(!in_array($pub($a), $ids($r), true) && count($r['edges']) === 1, $name . ' → A weg samt Kante');
    $block($x, $y, false);
}
foreach ([[$a, $b, 'A blockiert B'], [$b, $a, 'B blockiert A']] as [$x, $y, $name]) {
    $block($x, $y, true); $r = $get();   // Folgen-Zeilen bleiben hier absichtlich stehen
    t(count($r['nodes']) === 3 && !$pair($r, $a, $b) && $pair($r, $b, $c), $name . ' → keine Kante A–B, beide bleiben meine Freunde');
    $block($x, $y, false);
}

// ---------- Sperren, deaktiviert, gelöscht ----------
// Gesperrte bleiben als Name stehen (wie in der Freundesliste), aber ohne jede Verbindung – nicht zu unterscheiden von net_on aus.
cl_db();
$club = function (string $slug, string $name, array $cols = [], ?array $members = null) use ($me, $a, $b, $c, $tag): int {
    $v = $cols + ['descr' => '', 'listed' => 1, 'adult' => 0, 'safe_space' => 0, 'status' => 'active'];
    cl_db()->prepare('INSERT INTO clubs (slug, name, descr, owner, created, listed, adult, safe_space, status) VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?)')
        ->execute([$slug . $tag, $name, $v['descr'], $me['id'], $v['listed'], $v['adult'], $v['safe_space'], $v['status']]);
    $id = (int)cl_db()->lastInsertId();
    foreach ($members ?? [$me, $a, $b, $c] as $m) cl_db()->prepare("INSERT INTO club_members (club_id, vrc_id, joined) VALUES (?, ?, 1)")->execute([$id, $m['id']]);
    return $id;
};
$club('probe', 'Kartenrunde');
$gone = function (array $p) use ($get, $ids, $pub): bool { $r = $get(); return !str_contains(json_encode([$r['edges'], $r['clubs']]), '"' . $pub($p) . '"'); };
$same = function (array $p, callable $on, callable $off) use ($get, $net, $gone, $me): bool {   // Antwort mit Sperre = Antwort mit net_on aus = Freundesliste vollständig
    if ($gone($p)) return false;
    $on(); $x = $get(); $off(); $ok = !$gone($p);
    $net($p, false); $y = $get(); $net($p, true);
    return $ok && json_encode($x) === json_encode($y);
};
$sql = function (string $q, array $args = [], bool $site = false): void { ($site ? site_db() : nc_db())->prepare($q)->execute($args); };
$sql('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?', [$a['id']]);
t($gone($a) && in_array($pub($a), $ids($get()), true) && $ids($get()) === array_map('nx_cid_out', array_column(gid_friends(gid_who($user($me)))['items'], 'id')), 'Nexus-Sperre → keine Kante, kein Club; Namen genau wie in der Freundesliste (kein Rückschluss auf die Sperre)');
$sql('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?', [$a['id']]);
t($same($a, fn() => $sql('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?', [$a['id']]), fn() => $sql('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?', [$a['id']])), 'gesperrt sieht aus wie net_on aus');
t($same($b, fn() => $sql('UPDATE users SET active = 0 WHERE id = ?', [$b['uid']], true), fn() => $sql('UPDATE users SET active = 1 WHERE id = ?', [$b['uid']], true)), 'deaktiviert sieht aus wie net_on aus');
t($same($b, fn() => $sql("UPDATE users SET expires_at = '2001-01-01 00:00:00' WHERE id = ?", [$b['uid']], true), fn() => $sql('UPDATE users SET expires_at = NULL WHERE id = ?', [$b['uid']], true)), 'abgelaufenes Konto sieht aus wie net_on aus');
$sql('INSERT INTO comm_sanctions (vrc_id, banned) VALUES (?, 1)', ['gn_' . $c['uid']]);
t($gone($c), 'Community-Sperre an der GhostID-Kennung trifft auch die VRChat-ID derselben Person');
$sql('UPDATE comm_sanctions SET banned = 0, mute_until = ? WHERE vrc_id = ?', [time() + 3600, 'gn_' . $c['uid']]);
t(!$gone($c), 'Auszeit (stumm) ist keine Sperre');
$sql('DELETE FROM comm_sanctions WHERE vrc_id = ?', ['gn_' . $c['uid']]);
$ban = function (string $kind, string $value) use ($sql): void {
    $sql("INSERT INTO bans (label, category, state, created) VALUES ('t', 'other', 'active', 1)", [], true); $id = (int)site_db()->lastInsertId();
    $sql('INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, ?, ?, 1)', [$id, $kind, $value], true);
};
foreach ([['user', (string)$a['uid'], $a], ['alt', (string)$b['uid'], $b], ['vrc', $c['vid'], $c], ['user', (string)$c['uid'], $c]] as [$k, $v, $p]) {
    $ban($k, $v); $hid = $gone($p);
    $sql("UPDATE bans SET state = 'lifted'", [], true);
    t($hid && !$gone($p), "GhostNode-Bann ($k) blendet aus, aufgehoben wieder da");
}
foreach ([[$a, 'gn-Konto'], [$c, 'Konto mit VRChat']] as [$p, $name]) {
    $sql('UPDATE users SET active = 0 WHERE id = ?', [$p['uid']], true);
    t($gone($p), "deaktiviert ($name) → weg");
    $sql('UPDATE users SET active = 1 WHERE id = ?', [$p['uid']], true);
}
$d = $mk('weg'); $friends($me, $d); $sql('DELETE FROM users WHERE id = ?', [$d['uid']], true);
t($gone($d) && count($get()['nodes']) === 3 && !str_contains(json_encode($get()), 'gn_geloescht'), 'Konto ohne Benutzer (gelöscht) → ganz weg');
$sql('DELETE FROM comm_follows WHERE vrc_id = ? OR target = ?', [$d['id'], $d['id']]);

// gebündelte Kennungen = nc_person_ids() (auch Geschichte, App-Geräte, zuletzt verbunden, gelöschte Konten)
$h = $mk('h', true); $old = $vidOf('alt'); $dev = $vidOf('dev'); $lastv = $vidOf('last'); $delv = $vidOf('del'); nc_gid_merges_schema();
$sql("INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (?, ?, ?, 1, '{}')", [$h['uid'], 'gn_' . $h['uid'], $old]);
$sql('INSERT INTO nexus_devices (vrc_id, token_hash, created, last_seen, gn_uid) VALUES (?, ?, 1, 1, ?)', [$dev, bin2hex(random_bytes(16)), $h['uid']]);
set_setting('vrc_last_' . $b['uid'], $lastv);
$sql("INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (0, 'gn_999999', ?, 1, '{}')", [$delv]);
$sql("INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (0, 'gn_999999', ?, 1, '{}')", [$vidOf('del2')]);
$sql("INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (0, ?, ?, 1, '{}')", ['gn_' . $a['uid'], $vidOf('reused')]);
$list = [$me['id'], $a['id'], $b['id'], $c['id'], $h['id'], 'gn_' . $h['uid'], 'gn_999999', $old, $dev, $lastv, $delv, $vidOf('del2'), $vidOf('reused'), $vidOf('niemand')];
[$alias] = gnet_aliases($list); $diff = [];
foreach ($list as $x) { $p = nc_person_ids($x); $q = $alias[$x]; sort($p); sort($q); if ($p !== $q) $diff[$x] = [$p, $q]; }
t(!$diff, 'gnet_aliases = nc_person_ids für jede Kennung' . ($diff ? ' ' . json_encode($diff) : ''));
$friends($me, $h); $sql('INSERT INTO comm_sanctions (vrc_id, banned) VALUES (?, 1)', [$old]);
t($gone($h), 'Sperre an einer früheren VRChat-ID wirkt weiter');
$sql('DELETE FROM comm_sanctions WHERE vrc_id = ?', [$old]); $unfollow($me, $h);

// zufällige Verknüpfungen (geteilte VRChat-IDs, App-Geräte, Zusammenführungen, gelöschte Konten): gebündelt = einzeln
mt_srand(7); $pool = []; for ($i = 0; $i < 9; $i++) $pool[] = $i % 4 === 3 ? substr(md5($tag . $i), 0, 10) : $vidOf('zufall' . $i);
$who = array_merge(array_column([$me, $a, $b, $c, $d, $h, $stranger], 'uid'), [999997, 999998]); $diff = []; $cmp = 0;
$keep = []; foreach (['nexus_devices', 'gid_merges', 'accounts'] as $t) $keep[$t] = nc_db()->query("SELECT * FROM $t")->fetchAll(PDO::FETCH_ASSOC);
$pick = fn(array $x) => $x[mt_rand(0, count($x) - 1)];
for ($round = 0; $round < 12; $round++) {
    foreach (array_keys($keep) as $t) $sql("DELETE FROM $t");
    foreach ($who as $u) { set_setting('vrc_last_' . $u, mt_rand(0, 3) ? '' : $pick($pool)); if (mt_rand(0, 1)) $sql("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, 'x', '', '')", [$u, mt_rand(0, 3) ? $pick($pool) : strtoupper($pick($pool))]); }
    for ($i = 0; $i < 6; $i++) $sql('INSERT INTO nexus_devices (vrc_id, token_hash, created, last_seen, gn_uid) VALUES (?, ?, 1, 1, ?)', [$pick($pool), bin2hex(random_bytes(16)), mt_rand(0, 3) ? $pick($who) : 0]);
    for ($i = 0; $i < 8; $i++) { $u = $pick($who); $sql("INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (?, ?, ?, 1, '{}')", [mt_rand(0, 1) ? $u : 0, 'gn_' . $u, $pick($pool)]); }
    $list = array_merge($pool, array_map(fn($u) => 'gn_' . $u, $who)); [$alias] = gnet_aliases($list);
    foreach ($list as $x) { $p = nc_person_ids($x); $q = $alias[$x]; sort($p, SORT_STRING); sort($q, SORT_STRING); $cmp += count($p) > 1 ? 1 : 0; if ($p !== $q) $diff[$x] = [$p, $q]; }
}
foreach ($keep as $t => $rows) { $sql("DELETE FROM $t"); foreach ($rows as $row) $sql("INSERT INTO $t (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row)); }
foreach ($who as $u) set_setting('vrc_last_' . $u, '');
t(!$diff && $cmp > 60, "gnet_aliases = nc_person_ids bei zufälligen Verknüpfungen ($cmp Personen mit mehreren Kennungen)" . ($diff ? ' ' . json_encode($diff) : ''));

// ---------- Clubs ----------
$sql('DELETE FROM club_members'); $sql('DELETE FROM clubs');
$net($c, false);
$good = $club('gut', 'Tanzabend');
$club('versteckt', 'Geheimclub', ['listed' => 0]);
$club('erwachsen', 'Nachtclub', ['adult' => 1]);
$club('safe', 'Ruheraum', ['safe_space' => 1]);
$club('zu', 'Geschlossen', ['status' => 'closed']);
$pride = $club('parade', 'Umzug');
cl_db()->prepare("INSERT INTO club_events (club_id, title, starts, ends, created_by, created, pride, status) VALUES (?, 'x', 1, 2, ?, 1, 1, 'cancelled')")->execute([$pride, $me['id']]);
$club('q1', 'Queere Runde'); $club('q2', 'Stammtisch', ['descr' => 'Für LGBTQIA+ und Freunde']); $club('q3', 'Trans* Treff'); $club('q4', 'Bunte 🏳️‍🌈');
$club('q5', 'Offener Kreis', ['descr' => 'Selbsthilfe bei Depression']); $club('pride-fans', 'Freundeskreis'); $club('q6', 'Junge Christen');
$club('ohnemich', 'Ohne mich', [], [$a, $b]);
$r = $get();
t($r['clubs'] === [['name' => 'Tanzabend', 'members' => [$pub($a), $pub($b)]]], 'nur der gelistete, jugendfreie, unkritische Club mit mir; C ohne net_on fehlt' . ' ' . json_encode($r['clubs'], JSON_UNESCAPED_UNICODE));
foreach (['Transport & Logistik', 'Bike-Freunde', 'Christophs Bude', 'Christmas Party', 'Rainbow Six', 'Club sucht Mitglieder', 'Psytrance Nacht'] as $ok) t(!gq_club_sensitive(['name' => $ok, 'slug' => 'x', 'descr' => 'Keine Politik bitte', 'safe_space' => 0]), 'kein Fehlalarm: ' . $ok);
foreach (['CSD Orga', 'Bi & Friends', 'Trans* Treff', 'Aromantisch', 'Inter* Runde', 'Regenbogen', 'Rainbow Room', 'Mental-Health Talk', 'Psychose-Austausch', 'Neurodivers', 'Bibelkreis', 'Kirchenchor', "kaputt \xff"] as $bad) t(gq_club_sensitive(['name' => $bad, 'slug' => 'x', 'descr' => '', 'safe_space' => 0]), 'sensibel: ' . mb_scrub($bad));
t(gq_club_sensitive(['name' => 'Kreis', 'slug' => 'pride-fans', 'descr' => '', 'safe_space' => 0]) && !gq_loggable(['nolog' => 0, 'pride' => 0, 'safe_space' => 0, 'adult' => 0, 'listed' => 1, 'title' => 'Abend', 'descr' => '', 'club_name' => 'Kreis', 'club_slug' => 'pride-fans', 'club_descr' => '']), 'eine Erkennung für Netz und Log, auch über die Adresse');
cl_db()->prepare("INSERT INTO club_events (club_id, title, starts, ends, created_by, created, nolog) VALUES (?, 'x', 1, 2, ?, 1, 1)")->execute([$good, $me['id']]);
t($get()['clubs'] === [], 'Club mit dauerhaft gesperrtem Event (nolog) bleibt weg');
$sql('DELETE FROM club_events WHERE club_id = ?', [$good]);
cl_db()->prepare("UPDATE club_members SET status = 'pending' WHERE club_id = ? AND vrc_id = ?")->execute([$good, $b['id']]);
t($get()['clubs'] === [['name' => 'Tanzabend', 'members' => [$pub($a)]]], 'nur aktive Mitglieder');
cl_db()->prepare("UPDATE club_members SET status = 'banned' WHERE club_id = ? AND vrc_id = ?")->execute([$good, $me['id']]);
t($get()['clubs'] === [], 'ich bin dort nicht mehr aktiv → keine Gruppe');
cl_db()->prepare("UPDATE club_members SET status = 'active' WHERE club_id = ?")->execute([$good]);
$net($a, false); $net($b, false);
t($get()['clubs'] === [] && $get()['edges'] === [], 'ohne net_on: Club-Gruppe verschwindet ganz');
$net($a, true); $net($b, true); $net($c, true);

// ---------- Nur berechnet ----------
$tables = db_tables(nc_db()); $get();
t(db_tables(nc_db()) === $tables && !array_filter($tables, fn($x) => str_contains((string)$x, 'gc_net')), 'nichts gespeichert, keine Tabelle');

// ---------- Rechte ----------
$no = $mk('norecht', false, $rUse); site_db()->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rNo, $no['uid']]); try { site_db()->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$no['uid']]); } catch (Throwable $e) {}
t(str_contains(err(fn() => $get($no)), 'Recht') && err(fn() => gid_action(null, 'net_get', [])) === 'Bitte anmelden.', 'ohne community.use bzw. nicht angemeldet: nichts');
t(err(fn() => gid_action($user($me), 'net_set', [])) === 'Unbekannte Aktion.' && err(fn() => gid_action($user($me), 'net_', [])) === 'Unbekannte Aktion.', 'nur net_get');
$r = $get($me, ['preview' => 5]);
t($r['preview'] === true && count($r['nodes']) === 3 && err(fn() => gid_action(['preview' => 5] + $user($me), 'priv_set', ['k' => 'net_on', 'v' => '1'])) !== '' && !gp_on($me['id'], 'net_on'), '„Ansicht als Rolle“: lesen ja, Schalter nein');
$r = gid_action(['id' => $me['uid']] + $user($me), 'net_get', ['me' => $a['id'], 'id' => $a['id']]);
t($ids($r) === [$pub($a), $pub($b), $pub($c)], 'Angaben aus der Anfrage ändern nichts an „wer fragt“');
$sql('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?', [$me['id']]);
t(str_contains(err(fn() => $get()), 'gesperrt'), 'selbst gesperrt: kein Netz');
$sql('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?', [$me['id']]);
nc_db()->exec('ALTER TABLE comm_sanctions RENAME COLUMN banned TO banned_weg');
$e = err(fn() => gnet_hidden([$a['id']]));
nc_db()->exec('ALTER TABLE comm_sanctions RENAME COLUMN banned_weg TO banned');
t($e !== '', 'Sperren nicht prüfbar → Fehler statt Netz (fail closed)');

// ---------- Grenze und Leistung (200+ Freunde) ----------
$hub = $mk('viele');
$t0 = microtime(true);
$db->beginTransaction(); $many = [];
$hash = (string)$db->query('SELECT password_hash FROM users WHERE id = ' . (int)$hub['uid'])->fetchColumn();
for ($i = 0; $i < 205; $i++) {
    $db->prepare('INSERT INTO users (username, password_hash, role_id, display_name) VALUES (?, ?, ?, ?)')->execute(["viele{$i}_$tag", $hash, $rUse, sprintf('V%03d', $i)]);
    $many[] = ['uid' => (int)$db->lastInsertId()];
}
$db->commit();
nc_db()->beginTransaction();
foreach ($many as $i => &$p) {
    $p['id'] = 'gn_' . $p['uid'];
    nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen) VALUES (?, ?, 1, 1)')->execute([$p['id'], sprintf('V%03d', $i)]);
    $friends($hub, $p);
    gp_put($p['uid'], $p['id'], 'net_on', '1');
}
unset($p);
foreach ($many as $i => $p) for ($k = 1; $k <= 10; $k++) $friends($p, $many[($i + $k) % 205]);
nc_db()->commit();
$big = $club('gross', 'Große Runde', [], array_merge([$hub], $many));
$get($hub);   // legt einmalig die öffentlichen Kennungen an (je Konto ein INSERT, hängt an der Platte) – gemessen wird der normale Abruf
$t1 = microtime(true); $r = $get($hub); $dt = microtime(true) - $t1;
t(count($r['nodes']) === 200 && $r['capped'] === true && $r['nodes'][0]['name'] === 'V000' && $r['nodes'][199]['name'] === 'V199', 'höchstens 200 Knoten (nach Name)');
t(count($r['edges']) === 1960 && count($r['clubs']) === 1 && count($r['clubs'][0]['members']) === 200, 'Kanten und Club nur unter den angezeigten: ' . count($r['edges']));
t($dt < 3.0, 'Leistung mit 205 Freunden: ' . number_format($dt, 3) . ' s');
$sql('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?', [$many[0]['id']]);
$r = $get($hub);
t(count($r['nodes']) === 200 && $r['nodes'][0]['name'] === 'V000' && $r['nodes'][199]['name'] === 'V199' && !str_contains(json_encode([$r['edges'], $r['clubs']]), '"' . nx_cid_out($many[0]['id']) . '"'), 'eine Sperre verschiebt weder Reihenfolge noch Grenze');

// ---------- Mengenbremse über community.php ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
       . ' chdir(' . var_export($root, true) . '); $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo csrf_token(); exit; }'
    . ' if ($f === "community.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f;'
    . ' require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path, ?array $post = null, array $head = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $tmp . '/jar', CURLOPT_COOKIEFILE => $tmp . '/jar', CURLOPT_HTTPHEADER => $head]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$code, substr($r, 0, $hs), substr($r, $hs)];
};
[, , $csrf] = $http('/__login?uid=' . $me['uid']);
$head = ['X-CSRF-Token: ' . trim($csrf), 'Origin: http://127.0.0.1:' . $port, 'Accept: application/json'];
$codes = []; $body = '';
$sec = time() % 60; if ($sec > 45) sleep(61 - $sec);   // alle Abrufe in derselben Minute
for ($i = 0; $i < 11; $i++) { [$code, $hd, $body] = $http('/community.php', ['act' => 'net_get'], $head); $codes[] = $code; if ($i === 0) $first = [$hd, $body]; }
t(array_slice($codes, 0, 10) === array_fill(0, 10, 200) && $codes[10] === 429 && str_contains($body, 'Zu viele Anfragen'), '10 Abrufe je Minute, der elfte wird abgewiesen ' . json_encode($codes));
t(stripos($first[0], 'Cache-Control: no-store') !== false && count(json_decode($first[1], true)['nodes'] ?? []) === 3, 'HTTP: Antwort nie zwischenspeichern');
[$code] = $http('/community.php', ['act' => 'priv_get'], $head);
t($code === 200, 'die Bremse gilt nur für net_');
[$code, , $body] = $http('/community.php', ['act' => 'net_get'], ['Accept: application/json']);
t($code === 403 && !str_contains($body, 'nodes'), 'ohne CSRF-Token abgelehnt');
proc_terminate($proc);
@unlink($tmp . '/jar');

// ---------- Quelltext: nie in API, Föderation, Suche, Bot ----------
$hits = [];
$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    fn($f) => !$f->isDir() || !in_array($f->getFilename(), ['.git', '.claude', 'node_modules', 'data', 'uploads', 'tools', 'docs', 'vendor'], true)));
foreach ($it as $f) if (preg_match('/\.(php|js|mjs|py|sh)$/', $f->getFilename()) && preg_match('/gcnetwork|gnet_|\bnet_get\b/', (string)file_get_contents($f->getPathname()))) $hits[] = str_replace($root . '/', '', $f->getPathname());
sort($hits);
t($hits === ['assets/js/gc-net.js', 'inc/core/viewonly.php', 'inc/modules/gchooks.php', 'inc/modules/gcnetwork.php', 'inc/views/gc/network.php'], 'Netzwerk nur in eigenem Modul, Ansicht, Skript und Einhängepunkt: ' . implode(', ', $hits));
$js = (string)file_get_contents($root . '/assets/js/gc-net.js');
t((bool)preg_match("~function fail\\(e\\) \\{.*?app\\.api\\('priv_get'~s", $js) && !str_contains($js, 'innerHTML') && substr_count($js, 'data-no-i18n') >= 4, 'Skript: Schalter bleibt auch ohne Netz richtig und bedienbar (Widerruf), Namen werden nie übersetzt oder als HTML gesetzt');
$src = (string)file_get_contents($root . '/inc/modules/gcnetwork.php');
t(!preg_match('/\b(INSERT|UPDATE|DELETE|CREATE|ALTER)\s+(INTO|TABLE|FROM|OR|IGNORE|[a-z_]+\s+SET)\b/', $src), 'Modul schreibt nichts in die Datenbank');

echo "\n$n Prüfungen, $fails Fehler\n";
if (!$fails) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($tmp); }
exit($fails ? 1 : 0);
