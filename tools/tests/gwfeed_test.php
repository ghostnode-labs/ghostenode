<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 interne Ansicht, Kern (inc/modules/gwfeed.php): alle Tor-Kombinationen, Freigaben, Quellen strip + comm, harte Grenzen, Sperren,
 * Ausblenden, Mischen und Blättern, Bilder, Konto-Löschen, Export, Fristen. Nur Attrappen und rein technische Testdaten.
 *   php tools/tests/gwfeed_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/gwfeed_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngwf-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.61'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/ghost18.php';
require_once $root . '/inc/modules/strip.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/adult94.php';
require_once $root . '/inc/modules/gwfeed.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); gwf_schema(); strip_schema(); $cdb = nc_db();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('adult_stage', ''); set_setting('darkroom_sperre', ''); set_setting('nsfw_cfg', '{}');
set_setting(STRIP_ON_SETTING, '1'); set_setting(GWF_ON_SETTING, '');
if (db_is_mysql()) {   // gleiche Testdatenbank: frühere Läufe zählen nicht
    foreach (['gwf_share', 'gwf_share_log', 'gwf_hidden', 'gwf_reports', 'strip_optin', 'g18_optin', 'g18_consent'] as $tb) $db->exec('DELETE FROM ' . $tb);
    foreach (['comm_posts', 'comm_media', 'chat_blocks', 'comm_sanctions'] as $tb) $cdb->exec('DELETE FROM ' . $tb);
}

// ---------- Darkroom- und GhostStrip-Attrappe ----------
$drc = $tmp . '/darkroom-tor.env';
file_put_contents($drc, "DR_HOST='darkroom.site.test'\nDR_SITE='https://site.test'\nDR_KEY='" . str_repeat('Ab3', 22) . "'\n"); chmod($drc, 0640);
putenv('GN_DARKROOM_CONF=' . $drc); dr_conf(true);
$sc = $tmp . '/strip.env'; file_put_contents($sc, "STRIP_WEB_KEY='" . str_repeat('Wk7', 22) . "'\nSTRIP_BOT_KEY='" . str_repeat('Bk9', 24) . "'\n"); chmod($sc, 0640);
putenv('GN_STRIP_CONF=' . $sc); strip_conf(true);
$SD = $tmp . '/strip'; mkdir($SD . '/m', 0750, true); putenv('GN_STRIP_DIR=' . $SD);

// ---------- Konten ----------
$PW = 'Test-Passwort-123!';
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GwT' . bin2hex(random_bytes(4))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('gwfown' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$base = ['darkroom.access', 'nsfw.browse', 'media.browse', 'community.use'];
$R = $mkrole(array_merge(['ghost18.use'], $base)); $RnoG = $mkrole($base); $RnoD = $mkrole(['ghost18.use', 'community.use']);
$vidOf = fn(int $uid) => 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
$mkv = function (int $uid, bool $on = true) use ($vidOf) {
    $va = $vidOf($uid);
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, ?, 0)")
        ->execute([$va, 'Anzeige ' . $uid, time(), time(), time(), time() + 86400, $on ? 1 : 0]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$mk = function (string $k, int $role) use ($tag, $PW, $mkv): int {
    $id = auth_create('gwf' . $k . $tag, $PW, $role, ucfirst($k));
    $mkv($id); test_2fa_account($id);
    set_setting('nsfw_age_' . $id, date('c')); set_setting('media_mode_' . $id, 'nsfw');
    return $id;
};
$A = $mk('a', $R);        // betrachtet, alle Tore offen
$B = $mk('b', $R);        // veröffentlicht in beiden Quellen
$C = $mk('c', $R);        // zweite Urheber:in
$NG = $mk('ng', $RnoG);   // ohne ghost18.use
$ND = $mk('nd', $RnoD);   // ohne Darkroom-Recht → nur comm
$SU = $mk('su', $RnoG);   // RootAdmin
// GhostStrip verlangt das Recht darkroom.access auch von der Besitzerin, wenn ihre Rolle es nicht mitbringt (bestehendes Tor)
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$owner, $mkrole(['darkroom.access'])]);
$mkv($owner); test_2fa_account($owner); set_setting('nsfw_age_' . $owner, date('c')); set_setting('media_mode_' . $owner, 'nsfw');
file_put_contents(SV_SUPERUSERS_FILE, "# Test\ngwfsu$tag\n");
$as = function (int $uid): array { unset($_SESSION['auth'], $_SESSION['az18']); test_2fa_session($uid); current_user(true); return user_load($uid); };
$consent = function (int $uid, bool $on = true) use ($db) {
    $db->prepare('DELETE FROM g18_consent WHERE user_id = ? AND feature = ?')->execute([$uid, GWF_SECTION]);
    if ($on) $db->prepare('INSERT INTO g18_consent (user_id, feature, device, at) VALUES (?, ?, ?, ?)')->execute([$uid, GWF_SECTION, G18_DEVICE_WEB, time()]);
};
$enter = function (int $uid) use ($as, $consent) { g18_optin_set($as($uid), true, true); $consent($uid); };

// ---------- Schalter ----------
foreach ([$A, $B, $C, $ND, $SU, $owner] as $x) $enter($x);
$u = $as($A);
t(gwf_reason($u) === 'aus' && gwf_sources($u) === [] && gwf_page($u)['items'] === [], 'Schalter gwf_on ist standardmäßig aus (' . $engine . ')');
set_setting(GWF_ON_SETTING, '1');
t(gwf_reason($u) === '' && gwf_sources($u) === ['strip', 'comm'], 'alle Tore offen → beide Quellen');

// ---------- Freigaben ----------
t(gwf_share_state($as($B)) === ['strip' => false, 'comm' => false, 'social' => false], 'Freigaben sind standardmäßig aus');
t(throws(fn() => gwf_share_set($as($B), 'comm', true), '/bestätige/') && !gwf_share_on($B, 'comm'), 'ohne ausdrücklichen Haken keine Freigabe');
t(throws(fn() => gwf_share_set($as($NG), 'comm', true, true), '/Kein Zugang/') && !gwf_share_on($NG, 'comm'), 'ohne Tor keine Freigabe');
$uB = $as($B); $as($A);
t(throws(fn() => gwf_share_set($uB, 'comm', true, true), '/Kein Zugang/') && !gwf_share_on($B, 'comm'), 'nur aus der eigenen Sitzung');
$uB = $as($B); test_2fa_off();
t(throws(fn() => gwf_share_set($uB, 'comm', true, true), '/Kein Zugang/'), 'Anmeldung ohne 2FA: keine Freigabe');
foreach ([$B, $C] as $x) { gwf_share_set($as($x), 'comm', true, true); strip_optin_set($as($x), true); }
t(gwf_share_on($B, 'comm') && gwf_share_on($C, 'comm') && !gwf_share_set($as($B), 'comm', true, true), 'Freigabe erteilt (einmal)');
t(throws(fn() => gwf_share_set($as($B), 'strip', true, true)) && throws(fn() => gwf_share_set($as($B), 'social', true, true)) && throws(fn() => gwf_share_set($as($B), 'x', false)), 'strip wird nur in GhostStrip erteilt, social nur mit offener Quelle, unbekannt nie');
t(str_contains(gwf_share_text('comm'), 'aus der Community') && str_contains(gwf_share_text('comm'), 'volljährig und einverstanden') && str_contains(gwf_share_text('social'), 'aus GhostSocials') && gwf_share_text('x') === '', 'Einwilligungstext fest im Code');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE '%gwf%' OR detail LIKE '%gemeinsamen 18+-Ansicht%'")->fetchColumn() === 0, 'nichts davon im Audit-Log');

// ---------- Testbeiträge ----------
$now = time(); $vB = $vidOf($B); $vC = $vidOf($C);
$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
$media = function (string $owner, string $status = 'ok') use ($cdb, $gif): string {
    $id = bin2hex(random_bytes(12)); file_put_contents(nc_dir() . '/' . $id . '.bin', $gif);
    $cdb->prepare("INSERT INTO comm_media (id, owner, mime, size, rating, status, created) VALUES (?, ?, 'image/gif', ?, 'nsfw', ?, ?)")->execute([$id, $owner, strlen($gif), $status, time()]);
    return $id;
};
$post = function (string $author, string $text, int $at, array $m = [], string $rating = 'nsfw', string $status = 'visible', int $parent = 0, int $room = 0) use ($cdb): string {
    $cdb->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, ?, ?, ?, ?, ?, 0, ?, '', ?, '')")
        ->execute([$author, $rating, $text, json_encode($m), $parent, $at, $status, $room]);
    return (string)$cdb->lastInsertId();
};
$f1 = str_repeat('a', 32) . '.jpg'; file_put_contents("$SD/m/$f1", "\xff\xd8\xff\xe0JFIFtest");
$sid = fn(int $i) => sprintf('%024x', $i);
$sp = fn(int $i, int $uid, int $at, string $cap, string $name = 'Testkonto', string $alt = '') =>
    ['id' => $sid($i), 'sub' => (string)$uid, 'user' => 'testkonto' . $uid, 'name' => $name, 'caption' => $cap, 'at' => $at, 'media' => [['f' => $f1, 'mime' => 'image/jpeg', 'w' => 1, 'h' => 1, 'alt' => $alt]]];
$SP = [];
$ix = function (array $posts) use ($SD) { $f = "$SD/index.json"; file_put_contents($f, json_encode(['v' => 1, 't' => time(), 'posts' => array_values($posts)])); chmod($f, 0640); };
$SP[1] = $sp(1, $B, $now - 100, 'Testbeitrag S1'); $ix($SP);
$m1 = $media($vB); $mPend = $media($vB, 'pending'); $mRej = $media($vB, 'rejected'); $mFremd = $media($vC);
$K1 = $post($vB, 'Testbeitrag K1', $now - 50, [$m1, $mPend, $mRej, $mFremd]);
$keys = fn(array $r) => array_map(fn($i) => $i['src'] . ':' . $i['ref'], $r['items']);

$r = gwf_page($as($A));
t($keys($r) === ['comm:' . $K1, 'strip:' . $sid(1)] && $r['next'] === '' && $r['why'] === '', 'beide Quellen, nach Zeit gemischt');
t(array_column($r['items'][0]['media'], 'id') === [$m1] && $r['items'][0]['name'] === 'Anzeige ' . $B && $r['items'][0]['uid'] === $B && !$r['items'][0]['own'], 'nur freigegebene, eigene Bilder; Anzeigename aus der Community');
t(gwf_media($as($A), $m1) === ['image/gif', $gif], 'Community-Bild mit Tor und Freigabe');
t(gwf_media($as($A), $mPend) === null && gwf_media($as($A), $mRej) === null && gwf_media($as($A), $mFremd) === null && gwf_media($as($A), 'x') === null && gwf_media($as($A), str_repeat('0', 24)) === null, 'wartend, abgelehnt, fremd, unbekannt → nichts');
t($keys(gwf_page($as($A), 'comm')) === ['comm:' . $K1] && $keys(gwf_page($as($A), 'strip')) === ['strip:' . $sid(1)] && gwf_page($as($A), 'social')['items'] === [], 'Filter je Quelle');

// ---------- nur lokale, sichtbare Hauptbeiträge ----------
$no = [$post($vB, 'Testbeitrag jugendfrei', $now, [], 'sfw'), $post($vB, 'Testbeitrag Antwort', $now, [], 'nsfw', 'visible', (int)$K1), $post($vB, 'Testbeitrag Raum', $now, [], 'nsfw', 'visible', 0, 7),
    $post($vB, 'Testbeitrag ausgeblendet', $now, [], 'nsfw', 'hidden'), $post($vB, 'Testbeitrag wartend', $now, [], 'nsfw', 'pending'), $post($vB, 'Testbeitrag gelöscht', $now, [], 'nsfw', 'deleted'),
    $post('https://fremd.test/users/x', 'Testbeitrag fremd', $now), $post($vidOf($A), 'Testbeitrag ohne Freigabe', $now), $post($vB, '', $now, [$mPend])];
t($keys(gwf_page($as($A), 'comm')) === ['comm:' . $K1], 'jugendfrei, Antwort, Raum, ausgeblendet, wartend, gelöscht, fremder Server, ohne Freigabe, leer → fehlt alles');
$cdb->prepare('DELETE FROM comm_posts WHERE id IN (' . implode(',', array_fill(0, count($no), '?')) . ')')->execute($no);

// ---------- von der Moderation auf 18+ umgestuft: nie in der gemeinsamen Ansicht ----------
$mod = ['vrc_id' => 'usr_00000000-9999-9999-9999-000000000000', '_mod' => true, '_nsfw' => true, '_mod18' => true];
$Z = $post($vB, 'Testbeitrag umgestuft', $now, [], 'sfw'); nc_mod($mod, 'nsfw', ['id' => (int)$Z]);
$col = fn(string $id) => (int)$cdb->query('SELECT rated_by_mod FROM comm_posts WHERE id = ' . (int)$id)->fetchColumn();
t($cdb->query('SELECT rating FROM comm_posts WHERE id = ' . (int)$Z)->fetchColumn() === 'nsfw' && $col($Z) === 1 && $keys(gwf_page($as($A), 'comm')) === ['comm:' . $K1] && gwf_find($as($A), 'comm', $Z) === null, 'umgestufter Beitrag: Merkmal gesetzt, nicht in der Ansicht');
nc_mod($mod, 'nsfw', ['id' => (int)$K1]);
t($col($K1) === 0 && $keys(gwf_page($as($A), 'comm')) === ['comm:' . $K1], 'selbst als 18+ eingestufter Beitrag bleibt trotz erneutem Umstufen sichtbar');
$whoB = nx_account($vB) + ['_mod' => false, '_nsfw' => true];
$db->prepare("UPDATE users SET active = 1 WHERE id = ?")->execute([$B]);
try { nc_edit($whoB, (int)$Z, 'Testbeitrag geändert'); $x = ''; } catch (Throwable $e) { $x = $e->getMessage(); }
t($x === '' && $col($Z) === 1 && gwf_find($as($A), 'comm', $Z) === null, 'Bearbeiten durch die Verfasser:in hebt das Merkmal nicht auf' . $x);
$cdb->prepare("UPDATE comm_posts SET rating = 'sfw' WHERE id = ?")->execute([(int)$Z]); $x = gwf_find($as($A), 'comm', $Z) === null; nc_mod($mod, 'nsfw', ['id' => (int)$Z]);
t($x && $col($Z) === 1 && gwf_find($as($A), 'comm', $Z) === null, 'Rückstufung und erneutes Umstufen: weiter nicht in der Ansicht');
// Bestand: Migration 28 trägt aus dem Protokoll nach; älter als die Protokoll-Frist = unklar
$Y = $post($vB, 'Testbeitrag alt', $now - 500 * 86400);
$cdb->exec('UPDATE comm_posts SET rated_by_mod = 0'); $cdb->exec('PRAGMA user_version = 27'); vrc_migrate($cdb);
$x = [$col($Z), $col($K1), $col($Y)]; $cdb->exec('PRAGMA user_version = 27'); vrc_migrate($cdb);
t($x === [1, 1, 2] && [$col($Z), $col($K1), $col($Y)] === $x, 'Migration (zweimal): Protokollzeilen nachgetragen, Altbestand ohne sichere Herkunft ausgeschlossen');
$cdb->exec("DELETE FROM warn_log WHERE action = 'Mod: als NSFW umgestuft' AND detail = '#" . (int)$K1 . "'"); $cdb->exec('UPDATE comm_posts SET rated_by_mod = 0 WHERE id = ' . (int)$K1);
$cdb->prepare('DELETE FROM comm_posts WHERE id IN (?, ?)')->execute([$Y, $Z]);
t($keys(gwf_page($as($A), 'comm')) === ['comm:' . $K1], '… danach wie vorher');

// ---------- Tor-Kombinationen ----------
$closed = function (array $u) use ($K1, $sid, $m1): bool {
    $p = gwf_page($u);
    return gwf_sources($u) === [] && $p['items'] === [] && $p['sources'] === [] && $p['next'] === '' && gwf_media($u, $m1) === null && gwf_find($u, 'comm', $K1) === null && gwf_find($u, 'strip', $sid(1)) === null;
};
$gate = function (string $name, callable $on, callable $off, array $who) use ($as, $closed) {
    foreach ($who as $label => $uid) {
        $u = $as($uid);
        $before = gwf_reason($u) === '';
        $u = $on($uid, $u) ?: user_load($uid);
        $why = gwf_reason($u);
        t($before && $why !== '' && $closed($u), "Tor $name ($label) → zu ($why)");
        $off($uid);
        t(gwf_reason($as($uid)) === '', "Tor $name ($label) wieder offen");
    }
};
$who3 = ['Mitglied' => $A, 'RootAdmin' => $SU, 'Besitzerin' => $owner];
$nothing = fn() => null;
// Recht (RootAdmin/Besitzerin haben es immer)
$gate('Recht', function (int $id) use ($db, $RnoG) { $db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$RnoG, $id]); $db->prepare('UPDATE user_roles SET role_id = ? WHERE user_id = ?')->execute([$RnoG, $id]); current_user(true); },
    function (int $id) use ($db, $R) { $db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$R, $id]); $db->prepare('UPDATE user_roles SET role_id = ? WHERE user_id = ?')->execute([$R, $id]); }, ['Mitglied' => $A]);
$age = function (int $id, int $until) use ($vidOf) { nx_db()->prepare('UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?')->execute([$until, $vidOf($id)]); };
$gate('Verified 18+', fn(int $id) => $age($id, time() - 10), fn(int $id) => $age($id, time() + 86400), ['Mitglied' => $A, 'RootAdmin' => $SU]);
$nsw = function (int $id, int $v) use ($vidOf) { nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = ? WHERE vrc_id = ?')->execute([$v, $vidOf($id)]); };
$gate('NSFW-Schalter', fn(int $id) => $nsw($id, 0), fn(int $id) => $nsw($id, 1), ['Mitglied' => $A, 'RootAdmin' => $SU]);
$priv = fn(int $id, bool $on) => set_setting('nx_priv_' . strtolower($vidOf($id)), $on ? json_encode(['on' => true]) : '');
$gate('Ein-Klick-Privat', fn(int $id) => $priv($id, true), fn(int $id) => $priv($id, false), $who3);
$gate('zweiter Faktor', function (int $id) { test_2fa_off(); }, $nothing, $who3);
$gate('Opt-in', function (int $id) use ($db) { $db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$id]); }, fn(int $id) => $enter($id), $who3);
$gate('Einwilligung', fn(int $id) => $consent($id, false), fn(int $id) => $consent($id, true), $who3);
$gate('Not-Aus', fn() => set_setting('discord_nsfw_off', '1'), fn() => set_setting('discord_nsfw_off', ''), $who3);
$gate('Hebel „nur Team“', fn() => set_setting('adult_stage', '1'), fn() => set_setting('adult_stage', ''), ['Mitglied' => $A]);
$gate('Auszeit', function (int $id, array $u) { az18_set($u, '45', false); $GLOBALS['__az18_now'] = time() + 3 * 3600; az18_blocked($id); },
    function (int $id) { unset($GLOBALS['__az18_now'], $_SESSION['az18']); set_setting(az18_key($id), ''); }, ['Mitglied' => $A]);
$gate('Wartung', fn() => set_setting('maintenance', '1'), fn() => set_setting('maintenance', '0'), $who3);
$gate('Vorschau', function (int $id, array $u) { $u['preview'] = 1; return $u; }, $nothing, $who3);
$gate('Bann', function (int $id) use ($db) { $db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$id, time(), time()]);
        $db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$id, time()]); },
    function (int $id) use ($db) { $db->prepare("UPDATE bans SET state = 'lifted' WHERE user_id = ?")->execute([$id]); $db->prepare("DELETE FROM ban_links WHERE kind = 'user' AND value = ?")->execute([(string)$id]); }, ['Mitglied' => $A]);
t($closed(['id' => 0]) && gwf_reason(null) !== '' && gwf_page(null)['items'] === [], 'nicht angemeldet → zu');

// ---------- Tor je Quelle: fehlt es, fehlt nur diese Quelle ----------
$u = $as($ND);
t(gwf_sources($u) === ['comm'] && $keys(gwf_page($u)) === ['comm:' . $K1] && gwf_find($u, 'strip', $sid(1)) === null && gwf_page($u, 'strip')['items'] === [], 'ohne Darkroom-Recht: nur comm');
set_setting('media_mode_' . $A, 'sfw');
t(gwf_sources($as($A)) === ['comm'], 'Medien im SFW-Modus: GhostStrip fehlt'); set_setting('media_mode_' . $A, 'nsfw');
set_setting(STRIP_ON_SETTING, '0'); t(gwf_sources($as($A)) === ['comm'], 'GhostStrip aus: Quelle fehlt'); set_setting(STRIP_ON_SETTING, '1');
$cdb->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, 0, 1, ?, ?, ?)')->execute([$vidOf($A), '', 'test', time()]);
t(gwf_sources($as($A)) === ['strip'] && gwf_media($as($A), $m1) === null, 'eigene Community-Sperre: comm fehlt');
$cdb->exec('DELETE FROM comm_sanctions');
foreach (['Besitzerin' => $owner, 'RootAdmin' => $SU] as $l => $x) t(gwf_sources($as($x)) === ['strip', 'comm'], "$l: dieselben Tore, beide Quellen offen");
rename($sc, $sc . '.weg'); strip_conf(true);
t(gwf_sources($as($A)) === ['comm'] && $keys(gwf_page($as($A))) === ['comm:' . $K1], 'GhostStrip nicht erreichbar: die andere Quelle bleibt');
rename($sc . '.weg', $sc); strip_conf(true);

// ---------- Live-Filter der Urheber:innen ----------
$both = ['comm:' . $K1, 'strip:' . $sid(1)];
$src = function () use ($as, $A, $keys) { return $keys(gwf_page($as($A))); };
$chk = function (string $name, callable $on, callable $off) use ($src, $both, $as, $A, $m1) {
    $on(); $x = $src(); $img = gwf_media($as($A), $m1); $off();
    t($x === [] && $img === null && $src() === $both, "Urheber:in $name → beide Quellen leer, Bild weg");
};
$chk('gesperrt', fn() => $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$B]), fn() => $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$B]));
$chk('abgelaufen', fn() => $db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60), $B]), fn() => $db->prepare('UPDATE users SET expires_at = NULL WHERE id = ?')->execute([$B]));
$chk('ohne NSFW-Schalter', fn() => $nsw($B, 0), fn() => $nsw($B, 1));
$chk('ohne Verified 18+', fn() => $age($B, time() - 10), fn() => $age($B, time() + 86400));
$chk('mit Ein-Klick-Privat', fn() => $priv($B, true), fn() => $priv($B, false));
$chk('Community-Sperre', fn() => $cdb->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, 0, 1, ?, ?, ?)')->execute([$vB, '', 'test', time()]), fn() => $cdb->exec('DELETE FROM comm_sanctions'));
$uname = user_load($B)['username'];
$chk('umbenannt', fn() => $db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['neu' . $tag, $B]), fn() => $db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute([$uname, $B]));
// VRChat-ID nur über die App verbunden (18+ dann über die Konto-Freigabe): Ein-Klick-Privat dort gilt für beide Quellen
$ids = gwf_author_ids($B);
t($ids === [gid_cid($B), $vB], 'Kennungen der Urheber:in: GhostID und eindeutige VRChat-ID');
$acc = vrc_db()->query("SELECT * FROM accounts WHERE user_id = $B")->fetch(PDO::FETCH_ASSOC);
vrc_db()->exec("DELETE FROM accounts WHERE user_id = $B");
nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')->execute(['gwf' . $tag, $vB, 'Test', time(), time(), $B]);
$db->prepare("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, nsfw_on) VALUES (?, 'aktiv', ?, ?, 'Test', 1)")->execute([$B, time() + 86400, time()]);
$x = $src(); $priv($B, true); $y = $src(); $img = gwf_media($as($A), $m1); $priv($B, false);
t($x === $both && $y === [] && $img === null, 'Ein-Klick-Privat an einer nur über die App verbundenen VRChat-ID → beide Quellen leer');
$x = gwf_reason($as($B)) . strip_viewer_reason($as($B)); $priv($B, true); $y = $closed($as($B)) && gwf_reason($as($B)) !== '' && strip_viewer_reason($as($B)) !== ''; $priv($B, false);
t($x === '' && $y, '… und für die betrachtende Person: zu (auch GhostStrip und seine Bilder)');
// zentral (age18acc.php): JEDES 18+-Tor, nicht nur diese Ansicht; Ausschalten öffnet wieder
$probe = function () use ($as, $B): array { $u = $as($B); return [v18_allowed($u), botsso_verified18($u), g18_gate($u), strip_viewer_reason($u)]; };
$x = $probe(); $priv($B, true); $y = $probe(); $priv($B, false); $z = $probe();
t($x === [true, true, '', ''] && $y[0] === false && $y[1] === false && $y[2] === 'alter' && $y[3] !== '' && $z === $x, 'App-Kennung privat → v18_allowed, g18_gate, strip_viewer_reason zu; danach wieder offen');
// mehrdeutig (zweites Konto über die App an derselben VRChat-ID) → im Zweifel privat
nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')->execute(['gwf2' . $tag, $vB, 'Test', time(), time(), $ND]);
$priv($B, true); $y = [acc18_private($B), acc18_private($ND)]; $priv($B, false);
t($y === [true, true] && !acc18_private($B) && !acc18_private($ND), 'geteilte App-Kennung: beide privat, beide danach wieder frei');
// tote Geräte-Zeile (VRChat-ID gehört inzwischen nur einem anderen Konto) sperrt nicht aus
nx_db()->prepare('UPDATE nexus_devices SET vrc_id = ? WHERE token_hash = ?')->execute([$vidOf($C), 'gwf2' . $tag]);
$priv($C, true); $y = [acc18_private($ND), acc18_private($C)]; $priv($C, false);
t($y === [false, true], 'veraltete Geräte-Zeile an fremder VRChat-ID zählt nicht');
// eigener Eintrag an gn_<Konto>: bleibt, wenn ein anderes Konto mit derselben VRChat-ID seinen Privat-Modus beendet oder die Verbindung wegfällt
nx_db()->prepare('UPDATE nexus_devices SET vrc_id = ? WHERE token_hash = ?')->execute([$vB, 'gwf2' . $tag]);
require_once __DIR__ . '/../../inc/modules/adult94.php';
a94_private_person($B, true, 'test'); $x = [acc18_private($B), acc18_private($ND), nx_private_on(gid_cid($B)), nx_private_on($vB)];
a94_private_person($ND, false, 'test'); $y = [acc18_private($B), acc18_private($ND), nx_private_on($vB)];
t($x === [true, true, true, true] && $y === [true, false, false] && v18_allowed($as($B)) === false, 'fremdes Beenden an der geteilten Kennung hebt den eigenen Privat-Modus nicht auf; niemand bleibt fremd gesperrt');
nx_db()->prepare('UPDATE nexus_devices SET gn_uid = 0 WHERE token_hash = ?')->execute(['gwf' . $tag]);
$y = acc18_private($B) && !v18_allowed($as($B)); nx_db()->prepare('UPDATE nexus_devices SET gn_uid = ? WHERE token_hash = ?')->execute([$B, 'gwf' . $tag]);
a94_private_person($B, false, 'test');
t($y && !acc18_private($B) && v18_allowed($as($B)), 'Verbindung weg → bleibt privat; selbst beenden öffnet wieder');
nx_db()->prepare('DELETE FROM nexus_devices WHERE token_hash = ?')->execute(['gwf2' . $tag]);
$db->exec("DELETE FROM age_manual_acc WHERE user_id = $B"); nx_db()->prepare('DELETE FROM nexus_devices WHERE token_hash = ?')->execute(['gwf' . $tag]);
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$B, $vB, $acc['display_name'], '', $acc['connected_at']]);
t($src() === $both, '… danach wie vorher');
$cdb->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, ?, 0, ?, ?, ?)')->execute([$vB, time() + 3600, '', 'test', time()]);
t($src() === $both, 'stummgeschaltet ist keine Sperre'); $cdb->exec('DELETE FROM comm_sanctions');
$db->prepare("UPDATE gwf_share SET ver = '0' WHERE user_id = ?")->execute([$B]);
t($src() === ['strip:' . $sid(1)], 'alter Stand des Einwilligungstexts → Freigabe gilt nicht');
$db->prepare('UPDATE gwf_share SET ver = ? WHERE user_id = ?')->execute([GWF_SHARE_VER, $B]);
// dieselbe VRChat-ID an zwei Konten → nicht zuordenbar
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$vB, $ND]);
t($src() === ['strip:' . $sid(1)], 'VRChat-ID an mehreren Konten → Community-Beiträge fehlen');
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$vidOf($ND), $ND]);

// ---------- Blockieren in beide Richtungen ----------
foreach ([[$vidOf($A), $vB, 'ich blockiere'], [$vB, $vidOf($A), 'werde blockiert'], [gid_cid($A), gid_cid($B), 'über die GhostID']] as [$o, $bl, $l]) {
    $cdb->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$o, $bl, time()]);
    t($src() === [] && gwf_media($as($A), $m1) === null && gwf_find($as($A), 'comm', $K1) === null, "$l → beide Quellen weg");
    $cdb->exec('DELETE FROM chat_blocks');
}

// ---------- harte Grenzen und Sperrliste (für alle, auch Besitzerin und RootAdmin) ----------
$terms = array_merge(array_slice(NSFW_FORCED_BLACKLIST, 0, 3), ['female child', '#female_child', '#x' . STRIP_BLOCK_INFIX[0] . 'x', mb_strtoupper(NSFW_FORCED_BLACKLIST[1])]);
$bad = []; $i = 100;
foreach ($terms as $w) { $bad[] = $post($vB, 'Testbeitrag ' . $w, $now - 10); $SP[$i] = $sp($i, $B, $now - 10, 'Testbeitrag ' . $w); $i++; }
$SP[$i] = $sp($i, $B, $now - 10, 'Testbeitrag', 'Name ' . NSFW_FORCED_BLACKLIST[2]); $i++;
$SP[$i] = $sp($i, $B, $now - 10, 'Testbeitrag', 'Testkonto', 'Bild ' . NSFW_FORCED_BLACKLIST[2]);
$ix($SP);
foreach (['Mitglied' => $A, 'RootAdmin' => $SU, 'Besitzerin' => $owner] as $l => $x) t($keys(gwf_page($as($x))) === $both && gwf_find($as($x), 'comm', $bad[0]) === null, "harte Grenzen: $l sieht nichts davon (Text, Hashtag, Name, Bildbeschreibung, Schreibweisen)");
// Schreibvarianten der festen Liste (nur Begriffe aus der Liste, technisch abgewandelt)
$W = STRIP_BLOCK_INFIX[0]; $K = 'kid'; $L = str_split($W);
$var = ['unsichtbares Zeichen' => $L[0] . "\u{200b}" . substr($W, 1), 'weicher Trennstrich' => $K[0] . "\u{ad}" . substr($K, 1), 'Ziffern' => strtr($W, 'o', '0'), 'einzelne Buchstaben' => implode(' ', $L), 'Punkte' => implode('.', str_split($K)),
    'Satzzeichen im Wort' => substr($W, 0, 2) . '-' . substr($W, 2), 'Akzente' => $L[0] . "o\u{301}" . substr($W, 2), 'Unterstriche als Zusatzzeichen' => implode("\u{332}", $L), 'fremde Schrift' => $L[0] . "\u{43e}" . substr($W, 2),
    'Vollbreite' => implode('', array_map(fn($c) => mb_chr(ord($c) + 0xfee0), $L)), 'gedehnt' => $L[0] . 'oooo' . substr($W, 2), 'Mehrzahl' => 'cubs', 'Flaggen-Buchstaben' => implode('', array_map(fn($c) => mb_chr(ord($c) - 97 + 0x1f1e6), $L)), 'japanisch' => NSFW_PIXIV_BLOCK_JA[0], 'ungültiges UTF-8' => "a\xffb"];
$open = array_keys(array_filter($var, fn($v) => !strip_text_blocked('Testbeitrag ' . $v . ' x')));
if (!strip_text_blocked($var['Flaggen-Buchstaben'])) $open[] = 'nur Flaggen-Buchstaben';
t($open === [], 'Sperrliste gegen Schreibvarianten' . ($open ? ' – offen: ' . implode(', ', $open) : ''));
$okText = ['LOL! Test', 'No minors, 18+ only', 'Screenshot-Album', 'Snapshot-Album', 'eighteen', 'Lollipop', 'z. B. so, d. h. gut', '5 cps', 'info@site.test', '4K 60 fps', 'cubic', 'canteen', 'a b c d e f g', 'Привет, как дела'];
$shut = array_filter($okText, 'strip_text_blocked');
t($shut === [], '… übliche Texte bleiben' . ($shut ? ' – gesperrt: ' . implode(', ', $shut) : ''));
$x1 = $post($vB, 'Testbeitrag ' . $var['unsichtbares Zeichen'], $now - 5); $x2 = $post($vB, 'Testbeitrag ' . $var['Ziffern'], $now - 5);
foreach (['Mitglied' => $A, 'Besitzerin' => $owner] as $l => $x) t($keys(gwf_page($as($x))) === $both && gwf_find($as($x), 'comm', $x1) === null, "Schreibvarianten in Community-Beiträgen: $l sieht nichts davon");
nx_db()->prepare('UPDATE nexus_accounts SET display_name = ? WHERE vrc_id = ?')->execute(['Name ' . $var['Ziffern'], $vB]);
t($src() === ['strip:' . $sid(1)] && gwf_media($as($A), $m1) === null, 'Anzeigename der Community läuft durch die Sperrliste (auch fürs Bild)');
nx_db()->prepare('UPDATE nexus_accounts SET display_name = ? WHERE vrc_id = ?')->execute(['Anzeige ' . $B, $vB]);
$cdb->prepare('DELETE FROM comm_posts WHERE id IN (?, ?)')->execute([$x1, $x2]);
set_setting('nsfw_cfg', json_encode(['blacklist' => ['testwort']]));
$bl = $post($vB, 'Testbeitrag #Testwort', $now - 10);
t($src() === $both, 'Sperrliste der Galerie wirkt auch hier'); set_setting('nsfw_cfg', '{}');
t(count($src()) === 3, '… ohne Sperrliste wieder da');
$cdb->prepare('DELETE FROM comm_posts WHERE id <> ?')->execute([(int)$K1]); $SP = [1 => $SP[1]]; $ix($SP);

// ---------- Ausblenden ----------
t(throws(fn() => gwf_own_hide($as($A), 'comm', $K1, true), '/nicht gefunden/') && throws(fn() => gwf_own_hide($as($A), 'strip', $sid(1), true), '/nicht gefunden/') && throws(fn() => gwf_own_hide($as($A), 'comm', '999999', true), '/nicht gefunden/'), 'fremde und unbekannte Beiträge: dieselbe Meldung');
gwf_own_hide($as($B), 'comm', $K1, true); gwf_own_hide($as($B), 'strip', $sid(1), true); gwf_own_hide($as($B), 'strip', $sid(1), true);
t($src() === [] && gwf_media($as($A), $m1) === null, '„Hier nicht zeigen“ wirkt in der Ansicht (auch das Bild)');
t(count(strip_visible_posts()) === 1, '… aber nicht in GhostStrip selbst');
gwf_hide('strip', $sid(1), 'minor', $B, $A);
t(strip_visible_posts() === [] && strip_web_posts() === [], 'Ausblenden der Moderation wirkt auch in GhostStrip (alle Wege)');
gwf_own_hide($as($B), 'strip', $sid(1), false);
t($src() === [], 'Urheber:in hebt die Moderation nie auf');
t(strip_visible_posts() === [], '… GhostStrip bleibt ohne den Beitrag');
gwf_own_hide($as($B), 'strip', $sid(1), true);
t(gwf_unhide('strip', $sid(1)) === 1 && count(strip_visible_posts()) === 1 && count(gwf_hidden_rows('strip', $sid(1))) === 1, '„wieder zeigen“ der Moderation lässt „selbst“ stehen');
gwf_own_hide($as($B), 'strip', $sid(1), false); gwf_own_hide($as($B), 'comm', $K1, false);
t($src() === $both, 'wieder sichtbar');
t(throws(fn() => gwf_hide('comm', '1 OR 1', 'mod')) && throws(fn() => gwf_hide('comm', $K1, 'egal')) && throws(fn() => gwf_hide('x', '1', 'mod')), 'ungültige Angaben abgelehnt');

// dasselbe Bild in einem zweiten Beitrag: von der Moderation ausgeblendet gilt für das Bild, „selbst“ nur für den Beitrag
$K2 = $post($vB, 'Testbeitrag K2', $now - 60, [$m1]);
gwf_own_hide($as($B), 'comm', $K1, true);
t(gwf_media($as($A), $m1) !== null, '„Hier nicht zeigen“ gilt nur für den einen Beitrag');
gwf_hide('comm', $K1, 'minor', $B, $A);
$i2 = gwf_find($as($A), 'comm', $K2);
t(gwf_media($as($A), $m1) === null && $i2 !== null && $i2['media'] === [], 'ausgeblendetes Bild erscheint auch nicht über einen anderen Beitrag');
$cdb->prepare("UPDATE comm_posts SET text = '' WHERE id = ?")->execute([$K2]);
t(gwf_find($as($A), 'comm', $K2) === null, '… Beitrag ohne Rest fehlt ganz');
gwf_unhide('comm', $K1); gwf_own_hide($as($B), 'comm', $K1, false); $cdb->prepare('DELETE FROM comm_posts WHERE id = ?')->execute([$K2]);

// ---------- Mischen und Blättern ----------
$want = [];
for ($i = 1; $i <= 30; $i++) { $SP[1000 + $i] = $sp(1000 + $i, $i % 2 ? $B : $C, $now - 1000 - intdiv($i, 4), 'Testbeitrag S' . $i); $want[] = 'strip:' . $sid(1000 + $i); }
for ($i = 1; $i <= 130; $i++) $want[] = 'comm:' . $post($i % 2 ? $vB : $vC, 'Testbeitrag K' . $i, $now - 1000 - intdiv($i, 7));
$ix($SP); $want[] = 'comm:' . $K1; $want[] = 'strip:' . $sid(1);
$seen = []; $cur = ''; $pages = 0; $times = []; $sizes = [];
$u = $as($A);
do { $p = gwf_page($u, '', $cur); $seen = array_merge($seen, $keys($p)); $times = array_merge($times, array_column($p['items'], 'at')); $sizes[] = count($p['items']); $cur = $p['next']; $pages++; } while ($cur !== '' && $pages < 30);
$sorted = $times; rsort($sorted);
$a = $seen; $b = $want; sort($a); sort($b);
t($a === $b && count($seen) === count(array_unique($seen)), 'Blättern bei gleichen Zeitstempeln: nichts doppelt, nichts verloren (' . count($seen) . ' von ' . count($want) . ')');
t($times === $sorted && max($sizes) === GWF_PAGE && $pages === (int)ceil(count($want) / GWF_PAGE), 'nach Zeit gemischt, 24 je Seite');
$p1 = gwf_page($u); $p2 = gwf_page($u, '', $p1['next']);
foreach (['x', 's1.zz', 'c1.0', $p1['next'] . '!', "c1.1\n", 's1.' . $sid(1) . 'c1.1', '_c1.1'] as $junk) if ($keys(gwf_page($u, '', $junk)) !== $keys($p1)) { $junk = false; break; }
t($junk !== false && gwf_cursor_parse($p1['next']) !== [], 'ungültige Blättermarke → erste Seite');
$gone = $p1['items'][GWF_PAGE - 1];
gwf_hide($gone['src'], $gone['ref'], 'mod');
t($keys(gwf_page($u, '', $p1['next'])) === $keys($p2), 'letzter Eintrag inzwischen weg → Blättern bleibt richtig');
gwf_unhide($gone['src'], $gone['ref']);
$cdb->prepare('DELETE FROM comm_posts WHERE id <> ?')->execute([(int)$K1]); $SP = [1 => $SP[1]]; $ix($SP);

// ---------- GhostStrip-Freigabe: einmaliger Hinweis, Zurücknehmen ----------
$uB = $as($B);
t(gwf_strip_hint_needed($uB) && !gwf_strip_hint_needed($as($A)), 'Hinweis offen nur bei bestehender GhostStrip-Freigabe');
gwf_strip_hint_seen($as($B)); gwf_strip_hint_seen($as($B));
t(!gwf_strip_hint_needed($as($B)) && (int)$db->query("SELECT COUNT(*) FROM gwf_share_log WHERE action = 'hinweis' AND user_id = $B")->fetchColumn() === 1, 'Hinweis nur einmal');
// Zurücknehmen geht immer: Not-Aus, Schalter aus, ohne 2FA
set_setting('discord_nsfw_off', '1'); set_setting(GWF_ON_SETTING, '0'); $uB = $as($B); test_2fa_off();
t(gwf_share_set($uB, 'comm', false) && !gwf_share_on($B, 'comm'), 'Zurücknehmen bei Not-Aus, ohne 2FA, Schalter aus');
t(gwf_share_set($uB, 'strip', false) && !strip_optin_on($B), '… auch GhostStrip');
set_setting('discord_nsfw_off', ''); set_setting(GWF_ON_SETTING, '1');
t($src() === [] && strip_visible_posts() === [], 'wirkt beim nächsten Abruf');
$pv = user_load($C); $pv['preview'] = 1;
t(throws(fn() => gwf_share_set($pv, 'comm', true, true)) && throws(fn() => gwf_share_revoke_all(null)) && gwf_share_on($C, 'comm'), '„Ansicht als Rolle“: nicht freigeben; ohne Anmeldung: nichts');
t(gwf_share_revoke_all($pv) === 2 && gwf_share_revoke_all($as($C)) === 0, 'alle Freigaben auf einmal zurücknehmen (auch in „Ansicht als Rolle“)');

// ---------- Export (hinter dem Tor) ----------
foreach ([$B, $C] as $x) { gwf_share_set($as($x), 'comm', true, true); strip_optin_set($as($x), true); }
gwf_own_hide($as($B), 'comm', $K1, true);
$db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, note, created) VALUES ('comm', ?, ?, ?, 'other', 'Notiz Test', ?)")->execute([$K1, $C, $B, time()]);
$x = gwf_export($as($B));
t($x !== null && array_keys($x) === ['freigaben', 'ghoststrip_freigabe', 'nachweise', 'ausgeblendet', 'meldungen'] && !isset($x['meldungen'][0]['author_uid']), 'Export: eigene Freigaben, Nachweise, Ausblendungen, Meldungen – nichts über andere');
t(gwf_export($as($NG)) === null && gwf_export(null) === null, 'ohne Tor kein Export');
require_once $root . '/inc/modules/me.php';
$me = json_encode(me_export($as($B)));
t(!str_contains($me, 'gwf_') && !str_contains($me, 'gemeinsamen') && !str_contains($me, 'Notiz Test'), 'nichts davon in me_export()');
t(str_contains((string)file_get_contents($root . '/daten18.php'), 'gwf_export($me)'), 'daten18.php exportiert hinter dem Tor');

// ---------- „alle 18+-Daten löschen“ und Konto löschen ----------
$n94 = a94_delete($C, $vidOf($C), 'test');
t(!isset($n94['gwf']), '18+-Daten löschen: Ergebnis (Protokoll) nennt keine Freigabe');
t(!strip_optin_on($C) && (int)$db->query("SELECT COUNT(*) FROM strip_optin WHERE user_id = $C")->fetchColumn() === 0, '18+-Daten löschen: auch die GhostStrip-Freigabe weg');
t(!gwf_share_on($C, 'comm') && (int)$db->query("SELECT COUNT(*) FROM gwf_share_log WHERE user_id = $C")->fetchColumn() === 0, '18+-Daten löschen: Freigaben dieser Ansicht weg');
gwf_hide('comm', $K1, 'consent', $B, $A);
gwf_hide('strip', $sid(1), 'mod', $C, $B);
$db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, created, resolver) VALUES ('strip', ?, ?, ?, 'minor', ?, ?)")->execute([$sid(1), $B, $A, time(), $B]);
g18_delete_user($B);
$cnt = fn(string $w) => (int)$db->query('SELECT COUNT(*) FROM ' . $w)->fetchColumn();
t($cnt("gwf_share WHERE user_id = $B") + $cnt("gwf_share_log WHERE user_id = $B") + $cnt("strip_optin WHERE user_id = $B") === 0, 'Konto löschen: Freigaben, Nachweise, GhostStrip-Freigabe weg');
t($cnt("gwf_hidden WHERE reason = 'selbst' AND author_uid = $B") === 0 && $cnt("gwf_hidden WHERE reason = 'selbst'") === 0 && $cnt("gwf_hidden WHERE author_uid = $B OR by_id = $B") === 0 && $cnt("gwf_hidden WHERE reason IN ('consent','mod')") === 2, '… eigene Ausblendungen weg, Moderation bleibt ohne Konto-Nummer');
t($cnt("gwf_reports WHERE reporter_uid = $B OR author_uid = $B OR resolver = $B") === 0 && $cnt('gwf_reports') === 2, '… Meldungen bleiben ohne Konto-Nummer');
$db->exec('DELETE FROM gwf_hidden'); $db->exec('DELETE FROM gwf_reports');

// ---------- Fristen ----------
$old = time() - GWF_KEEP_SECONDS - 100;
$db->prepare("INSERT INTO gwf_reports (src, ref, reason, created, status, resolved) VALUES ('comm', '1', 'other', ?, 'done', ?)")->execute([$old, $old]);
$db->prepare("INSERT INTO gwf_reports (src, ref, reason, created) VALUES ('comm', '2', 'other', ?)")->execute([$old]);
$lg = fn(int $uid, string $a, int $at) => $db->prepare("INSERT INTO gwf_share_log (user_id, src, action, ver, at) VALUES (?, 'comm', ?, '1', ?)")->execute([$uid, $a, $at]);
$db->exec('DELETE FROM gwf_share_log');
$lg(900001, 'an', $old); $lg(900001, 'aus', $old);                             // widerrufen, abgelaufen → weg
$lg(900002, 'an', $old); $lg(900002, 'aus', $old); $lg(900002, 'an', time());   // wieder erteilt → bleibt
$lg(900003, 'an', $old);                                                       // noch gültig → bleibt
gwf_cleanup();
t($cnt('gwf_reports') === 1 && $cnt('gwf_share_log WHERE user_id = 900001') === 0 && $cnt('gwf_share_log WHERE user_id = 900002') === 3 && $cnt('gwf_share_log WHERE user_id = 900003') === 1, 'Fristen: erledigte Meldungen und alte Nachweise nach einem Jahr');

// ---------- nichts Öffentliches ----------
t(array_keys(STRIP_CONSUMERS) === ['web', 'bot'], 'kein neuer GhostStrip-Verbraucher');
$pub = array_merge(glob($root . '/assets/{js,css,i18n}/*', GLOB_BRACE) ?: [], [$root . '/community.php', $root . '/g18.php', $root . '/api.php', $root . '/search.php', $root . '/stripapi.php', $root . '/sitemap.php', $root . '/sw.js']);
$hit = array_filter($pub, fn($f) => is_file($f) && preg_match('/gwf_|gwfeed/', (string)file_get_contents($f)));
t($hit === [], 'kein Verweis in öffentlichen Dateien, Oberfläche, API oder Suche' . ($hit ? ': ' . implode(', ', $hit) : ''));

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
rmrf($tmp);
exit($fails ? 1 : 0);
