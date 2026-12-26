<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 interne Ansicht – Melden (Tore, gleiche Antwort, Bremse, sofortiges Ausblenden in allen Quellen inkl. strip.php und Bot-Weg),
 * Entscheidungen der 18+-Moderation, Abgleich mit der Community, Karte in der Zentrale, neutraler Hinweis mit Bündelung. Nur technische Testdaten.
 *   php tools/tests/gwfeed_report_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/gwfeed_report_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngwr-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.62'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/nexuscomm.php';
require_once $root . '/inc/modules/nexusweb.php';
require_once $root . '/inc/modules/rooms.php';
require_once $root . '/inc/modules/ghost18.php';
require_once $root . '/inc/modules/strip.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/adult.php';
require_once $root . '/inc/modules/adult99.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/gcqueer.php';
require_once $root . '/inc/modules/inbox.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/admin/nav.php';
require_once $root . '/inc/admin/meld18_tab.php';
require_once $root . '/inc/admin/nexus_cadm.php';
require_once $root . '/inc/core/tasks.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); gwf_schema(); strip_schema(); $cdb = nc_db(); gq_schema();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('adult_stage', ''); set_setting('darkroom_sperre', ''); set_setting('nsfw_cfg', '{}');
set_setting(STRIP_ON_SETTING, '1'); set_setting(GWF_ON_SETTING, '1');
if (db_is_mysql()) {   // gleiche Testdatenbank: frühere Läufe zählen nicht
    foreach (['gwf_share', 'gwf_share_log', 'gwf_hidden', 'gwf_reports', 'gwf_report_block', 'gwf_notify', 'gwf_strike', 'strip_optin', 'g18_optin', 'g18_consent'] as $tb) $db->exec('DELETE FROM ' . $tb);
    $db->exec("DELETE FROM role_permissions WHERE permission = 'adult.moderate'");
    foreach (['comm_posts', 'comm_media', 'comm_reports', 'chat_blocks', 'comm_sanctions'] as $tb) $cdb->exec('DELETE FROM ' . $tb);
    foreach ([[$db, 'inbox_mail'], [$cdb, 'adult_tpl_reports'], [$cdb, 'adult_templates']] as [$h, $tb]) { try { $h->exec('DELETE FROM ' . $tb); } catch (Throwable $e) { /* noch nicht angelegt */ } }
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
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GwR' . bin2hex(random_bytes(4))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('gwrown' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$base = ['darkroom.access', 'nsfw.browse', 'media.browse', 'community.use', 'ghost18.use'];
$R = $mkrole($base); $RM = $mkrole(array_merge($base, ['adult.moderate', 'nexus.community', 'admin.access'])); $RC = $mkrole(array_merge($base, ['nexus.community', 'admin.access']));
$vidOf = fn(int $uid) => 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
$mkv = function (int $uid) use ($vidOf) {
    $va = $vidOf($uid);
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")
        ->execute([$va, 'Anzeige ' . $uid, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
};
$mk = function (string $k, int $role) use ($tag, $PW, $mkv): int {
    $id = auth_create('gwr' . $k . $tag, $PW, $role, ucfirst($k));
    $mkv($id); test_2fa_account($id);
    set_setting('nsfw_age_' . $id, date('c')); set_setting('media_mode_' . $id, 'nsfw');
    return $id;
};
$A = $mk('a', $R); $B = $mk('b', $R); $C = $mk('c', $R); $D = $mk('d', $R);   // A, D melden; B, C veröffentlichen
$M = $mk('m', $RM);       // 18+-Moderation
$K = $mk('k', $RC);       // Community-Moderation ohne 18+-Recht
$MN = $mk('mn', $RM);     // Recht, aber Verified 18+ abgelaufen
nx_db()->prepare('UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?')->execute([time() - 10, $vidOf($MN)]);
$SU = $mk('su', $R);      // RootAdmin mit Verified 18+
$mkv($owner); test_2fa_account($owner);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\ngwrsu$tag\n");
$as = function (int $uid): array { unset($_SESSION['auth'], $_SESSION['az18']); test_2fa_session($uid); current_user(true); return user_load($uid); };
$enter = function (int $uid) use ($as, $db) { g18_optin_set($as($uid), true, true); $db->prepare('INSERT INTO g18_consent (user_id, feature, device, at) VALUES (?, ?, ?, ?)')->execute([$uid, GWF_SECTION, G18_DEVICE_WEB, time()]); };
foreach ([$A, $B, $C, $D, $M] as $x) $enter($x);
foreach ([$B, $C] as $x) { gwf_share_set($as($x), 'comm', true, true); strip_optin_set($as($x), true); }

// ---------- Testbeiträge ----------
$now = time(); $vB = $vidOf($B); $vC = $vidOf($C);
$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
$media = function (string $owner) use ($cdb, $gif): string {
    $id = bin2hex(random_bytes(12)); file_put_contents(nc_dir() . '/' . $id . '.bin', $gif);
    $cdb->prepare("INSERT INTO comm_media (id, owner, mime, size, rating, status, created) VALUES (?, ?, 'image/gif', ?, 'nsfw', 'ok', ?)")->execute([$id, $owner, strlen($gif), time()]);
    return $id;
};
$post = function (string $author, string $text, int $at, array $m = [], string $rating = 'nsfw', string $status = 'visible', int $room = 0) use ($cdb): string {
    $cdb->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, ?, ?, ?, 0, ?, 0, ?, '', ?, '')")
        ->execute([$author, $rating, $text, json_encode($m), $at, $status, $room]);
    return (string)$cdb->lastInsertId();
};
$f1 = str_repeat('a', 32) . '.jpg'; file_put_contents("$SD/m/$f1", "\xff\xd8\xff\xe0JFIFtest");
$sid = fn(int $i) => sprintf('%024x', $i);
$SP = [];
$ix = function () use ($SD, &$SP) { $f = "$SD/index.json"; file_put_contents($f, json_encode(['v' => 1, 't' => time(), 'posts' => array_values($SP)])); chmod($f, 0640); clearstatcache(); };
$sp = function (int $i, int $uid, string $cap) use (&$SP, $ix, $sid, $f1, $now): string {
    $SP[$i] = ['id' => $sid($i), 'sub' => (string)$uid, 'user' => 'testkonto' . $uid, 'name' => 'Testkonto', 'caption' => $cap, 'at' => $now - 100 - $i, 'media' => [['f' => $f1, 'mime' => 'image/jpeg', 'w' => 1, 'h' => 1, 'alt' => '']]];
    $ix(); return $sid($i);
};
$cst = function (string $id) use ($cdb): string { $st = $cdb->prepare('SELECT status FROM comm_posts WHERE id = ?'); $st->execute([(int)$id]); $v = (string)$st->fetchColumn(); $st->closeCursor(); return $v; };
$cnt = fn(string $w) => (int)$db->query('SELECT COUNT(*) FROM ' . $w)->fetchColumn();
$seen = function (int $uid, string $src, string $ref) use ($as): bool { return gwf_find($as($uid), $src, $ref) !== null; };
$rep = function (int $uid, string $src, string $ref, string $reason = 'other', string $note = '') use ($as): string { return gwf_report($as($uid), $src, $ref, $reason, $note); };
$rid = function (string $src, string $ref) use ($db): int { $st = $db->prepare('SELECT MAX(id) FROM gwf_reports WHERE src = ? AND ref = ?'); $st->execute([$src, $ref]); $v = (int)$st->fetchColumn(); $st->closeCursor(); return $v; };
$mails = function (int $uid): array { return array_values(array_filter(inbox_list($uid, 100), fn($m) => $m['subject'] === GWF_URGENT_SUBJECT)); };
$gap = function () use ($db) { $db->exec('UPDATE gwf_notify SET at = at - ' . (GWF_URGENT_GAP + 1) . ' WHERE at > 0'); };
$reset = function () use ($db, $cdb) { foreach (['gwf_hidden', 'gwf_reports', 'gwf_report_block', 'gwf_notify', 'gwf_strike'] as $tb) $db->exec('DELETE FROM ' . $tb); $db->exec('DELETE FROM inbox_mail'); $cdb->exec('DELETE FROM comm_reports'); };

// ---------- @Namen ----------
$uC = user_load($C)['username'];
$K0 = $post($vC, "Test @fremd.name und @Jürgen_x, @anders@host.test, selbst @$uC, mail@host.test", $now - 500);
t(gwf_find($as($A), 'comm', $K0)['text'] === "Test @… und @…, @…, selbst @$uC, mail@host.test", 'fremde @Namen in Community-Texten unkenntlich, eigener bleibt');

// ---------- Tore ----------
$S1 = $sp(1, $B, 'Testbeitrag S1'); $m1 = $media($vB); $K1 = $post($vB, 'Testbeitrag K1', $now - 50, [$m1]);
$x = $as($A); test_2fa_off();
t(throws(fn() => gwf_report($x, 'comm', $K1, 'minor'), '/Kein Zugang/'), 'ohne 2FA: kein Melden');
foreach (['discord_nsfw_off' => '1', 'maintenance' => '1', GWF_ON_SETTING => '0'] as $k => $v) {
    $old = setting($k, ''); set_setting($k, $v);
    t(throws(fn() => gwf_report($as($A), 'comm', $K1, 'minor'), '/Kein Zugang/') && throws(fn() => gwf_report($as($A), 'comm', '999999', 'minor'), '/Kein Zugang/'), "Tor zu ($k): kein Melden, mit und ohne Beitrag gleich");
    set_setting($k, $old);
}
$pv = $as($A); $pv['preview'] = 1;
t(throws(fn() => gwf_report(null, 'comm', $K1, 'minor')) && throws(fn() => gwf_report($pv, 'comm', $K1, 'minor')) && throws(fn() => gwf_report($as($A), 'comm', $K1, 'egal'), '/Grund/') && $cnt('gwf_reports') === 0 && $cst($K1) === 'visible', 'ohne Anmeldung, „Ansicht als Rolle“, unbekannter Grund: nichts gespeichert');

// ---------- gleiche Antwort ----------
$hid = $post($vB, 'Testbeitrag verborgen', $now - 60, [], 'nsfw', 'hidden'); $noShare = $post($vidOf($D), 'Testbeitrag ohne Freigabe', $now - 60);
$blk = $post($vC, 'Testbeitrag blockiert', $now - 60);
$cdb->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$vidOf($D), $vC, time()]);
$answers = [$rep($A, 'comm', '999999', 'minor'), $rep($A, 'comm', $hid, 'minor'), $rep($A, 'comm', $noShare, 'minor'), $rep($D, 'comm', $blk, 'minor'),
    $rep($A, 'strip', $sid(999), 'minor'), $rep($A, 'social', '1', 'minor'), $rep($A, 'comm', '1 OR 1', 'minor'), $rep($A, 'x', 'y', 'other')];
t($cnt('gwf_reports') === 0 && $cnt('gwf_hidden') === 0 && $cnt('inbox_mail') === 0, 'nicht vorhanden, verborgen, nicht freigegeben, blockiert, unbekannte Quelle: nichts gespeichert, kein Hinweis');
$answers[] = $rep($A, 'comm', $K1, 'other', 'Notiz Test'); $answers[] = $rep($A, 'comm', $K1, 'other'); $answers[] = $rep($A, 'comm', $K1, 'violence');
t(array_unique($answers) === [GWF_REPORT_THANKS], 'immer dieselbe Antwort (auch beim ersten und wiederholten Melden)');
t($cnt('gwf_reports') === 1 && $cst($K1) === 'visible' && $seen($D, 'comm', $K1), 'je Person und Beitrag eine offene Meldung; „Sonstiges“ blendet nichts aus');
$r = $db->query('SELECT * FROM gwf_reports')->fetch(PDO::FETCH_ASSOC);
t((int)$r['author_uid'] === $B && (int)$r['reporter_uid'] === $A && $r['note'] === 'Notiz Test' && !str_contains(json_encode($r), 'Testbeitrag'), 'Meldung speichert Quelle, Nummer, Konten, Grund, Notiz – keinen Inhalt');
t($cnt('inbox_mail') === 0, 'nicht dringend: kein Hinweis');
$cdb->exec('DELETE FROM chat_blocks');
$reset();

// ---------- sofort ausblenden: alle Quellen und alle Wege ----------
$bot = function (string $a, array $in = []) { $key = str_repeat('Bk9', 24); $raw = json_encode(['a' => $a, 'ts' => time(), 'n' => bin2hex(random_bytes(16)), 'discord' => '100000000000000001'] + $in); return strip_bot_handle($raw, strip_sign($raw, $key)); };
$db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute(['100000000000000001', $A]);
$botIds = fn() => array_column((array)($bot('feed', ['limit' => 5])[1]['posts'] ?? []), 'id');
set_setting(STRIP_PREVIEW_SETTING, '1');
$router = $tmp . '/router.php';
file_put_contents($tmp . '/cfg.json', json_encode($GLOBALS['__db_cfg'] ?? null));
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . '); $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' require ' . var_export($root . '/inc/core/pages.php', true) . '; require_once ' . var_export($root . '/tools/tests/_2fa.php', true) . '; if (isset($_SERVER["HTTP_X_TEST_UID"])) test_2fa_login((int)$_SERVER["HTTP_X_TEST_UID"]);'
    . ' if ($p === "/x-hinweis") { require_once ' . var_export($root . '/inc/modules/gwfmod.php', true) . '; gwf_urgent(); gwf_urgent(); echo "da"; exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = $p; $_SERVER["PHP_SELF"] = $p; require ' . var_export($root, true) . ' . $p;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr((string)strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock);
$srv = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-S', "127.0.0.1:$port", $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, $root);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$get = function (string $path, int $uid) use ($port): array {
    $b = @file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => ['header' => "Host: site.test\r\nX-Test-Uid: $uid\r\n", 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 90]]));
    $h = implode("\n", $http_response_header ?? []);
    return [preg_match('~^HTTP/\S+ (\d+)~', $h, $mm) ? (int)$mm[1] : 0, (string)$b, $h];
};
$S2 = $sp(2, $B, 'Testbeitrag S2'); $img = "/strip.php?m=$f1&p=$S2";
t(in_array($S2, $botIds(), true) && $get($img, $A)[0] === 200 && !empty($bot('media', ['id' => $S2])[1]['b64']), 'vor der Meldung: Bot und strip.php liefern den Beitrag');
$rep($A, 'strip', $S2, 'consent');
t(!$seen($D, 'strip', $S2) && !$seen($B, 'strip', $S2) && !$seen($owner, 'strip', $S2), '„ohne Einverständnis“: sofort für alle aus der Ansicht');
t(!in_array($S2, array_column(strip_visible_posts(), 'id'), true) && !in_array($S2, array_column(strip_web_posts(), 'id'), true), '… aus GhostStrip selbst (Webseite, Medien)');
t(!in_array($S2, $botIds(), true) && empty($bot('media', ['id' => $S2])[1]['b64']) && $get($img, $A)[0] === 404 && $get($img, $D)[0] === 404, '… vom Bot-Weg (Liste und Bild) und von strip.php');
$rep($D, 'comm', $K1, 'minor');
t($cst($K1) === 'hidden' && !$seen($A, 'comm', $K1) && !$seen($owner, 'comm', $K1) && gwf_media($as($A), $m1) === null, '„minderjährig“ in der Community: Beitrag hidden, Ansicht und Bild weg');
t(!str_contains(json_encode(nc_feed(['_nsfw' => true] + nxweb_who($C), 'nsfw')), 'Testbeitrag K1'), '… auch im Community-Feed');
$before = $cnt('gwf_reports'); $rep($A, 'comm', $K1, 'consent');
t($cnt('gwf_reports') === $before, 'schon ausgeblendet: gleiche Antwort, keine weitere Zeile');

// Dringenderer Grund derselben Person ersetzt den ersten
$K2 = $post($vB, 'Testbeitrag K2', $now - 40); $rep($A, 'comm', $K2, 'other'); $rep($A, 'comm', $K2, 'minor');
t($cnt("gwf_reports WHERE ref = '$K2'") === 1 && $cst($K2) === 'hidden', 'dringenderer Grund derselben Person wirkt sofort, bleibt eine Meldung');

// ---------- Hinweis: neutral, gebündelt, nur an Berechtigte ----------
$reset(); $cdb->prepare("UPDATE comm_posts SET status = 'visible', mod_note = ''")->execute();
$S3 = $sp(3, $B, 'Testbeitrag S3');
$rep($A, 'comm', $K1, 'minor', 'Geheime Notiz');
$got = fn() => array_values(array_filter([$owner, $M, $SU, $K, $MN, $A, $B, $D], fn($u) => count($mails($u)) > 0));
$want = [$owner, $M, $SU];
t($got() === $want, 'Hinweis an Besitzerin, 18+-Moderation und RootAdmin mit Verified 18+ – nicht ohne Recht, ohne Verified 18+, nicht an Beteiligte');
$mail = $mails($M)[0]; $full = inbox_get($M, (int)$mail['id']); $blob = json_encode([$full['subject'], $full['body_text'], $full['from_name'], $full['body_html_sanitized']], JSON_UNESCAPED_UNICODE);
$leaks = array_filter(['Testbeitrag', 'Geheime Notiz', 'minder', 'Minder', 'Einverständnis', 'Community', 'GhostStrip', '18', user_load($A)['username'], user_load($B)['username'], 'Anzeige', 'Meldung #', $K1 . ' '], fn($w) => str_contains($blob, $w));
t($full['subject'] === 'Dringende Meldung wartet' && !$leaks, 'Hinweis ohne Inhalt, Quelle, Grund oder Namen' . ($leaks ? ' – ' . implode(',', $leaks) : ''));
$rep($D, 'strip', $S3, 'consent'); gwf_urgent_send();
t(count($mails($M)) === 1 && count($mails($owner)) === 1, 'gebündelt: keine zweite Nachricht innerhalb von 10 Minuten');
$gap(); gwf_urgent_send();
t(count($mails($M)) === 2 && count($mails($owner)) === 2, '… danach wieder');
$gap(); set_setting('discord_nsfw_off', '1'); $db->exec('DELETE FROM inbox_mail'); gwf_urgent_send();
t($got() === [$owner], 'Not-Aus: Hinweis nur an die Besitzerin'); set_setting('discord_nsfw_off', '');
$lg = json_encode($db->query("SELECT action, actor, actor_id, target, detail, ip_part FROM event_log WHERE action = '18+-Meldung: eingegangen'")->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
t(str_contains($lg, 'eingegangen') && !str_contains($lg, user_load($A)['username']) && !str_contains($lg, user_load($B)['username']) && !str_contains($lg, 'Geheime') && !str_contains($lg, '203.0'), '18+-Protokoll: nur Nummer – keine Person, keine IP, kein Inhalt');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE '%Meldung%'")->fetchColumn() === 0, 'normales Protokoll nur „🔞 ***“');

// ---------- Bremse ----------
$reset(); $cdb->exec('DELETE FROM comm_posts');
$ids = []; for ($i = 1; $i <= 7; $i++) $ids[$i] = $post($vB, 'Testbeitrag B' . $i, $now - 200 - $i);
foreach ($ids as $id) $rep($A, 'comm', $id, 'consent');
t(array_map($cst, array_values($ids)) === ['hidden', 'hidden', 'hidden', 'hidden', 'hidden', 'visible', 'visible'] && $cnt('gwf_reports') === 7 && $cnt('gwf_reports WHERE instant = 1') === 5, 'Bremse: 5 sofort wirkende Meldungen je Person in 24 h, danach normale Reihenfolge');
$rep($D, 'comm', $ids[6], 'minor');
t($cst($ids[6]) === 'hidden', '… andere Personen sind nicht betroffen');
$db->exec('UPDATE gwf_reports SET created = created - 90000 WHERE reporter_uid = ' . $A);
$k8 = $post($vB, 'Testbeitrag B8', $now - 220); $rep($A, 'comm', $k8, 'consent');
t($cst($k8) === 'hidden', '… nach 24 h wirkt sie wieder');

// umgestufte ältere Meldungen in derselben Sekunde, neueste zuerst: die Bremse zählt trotzdem alle
$reset(); $cdb->exec('DELETE FROM comm_posts'); $GLOBALS['__g18_now'] = time();
$ids = []; for ($i = 1; $i <= 7; $i++) { $ids[$i] = $post($vB, 'Testbeitrag U' . $i, $now - 200 - $i); $rep($A, 'comm', $ids[$i], 'other'); }
foreach (array_reverse($ids) as $id) $rep($A, 'comm', $id, 'minor');
t(count(array_filter($ids, fn($x) => $cst($x) === 'hidden')) === 5 && $cnt('gwf_reports WHERE instant = 1') === 5, 'Bremse gilt auch für umgestufte Meldungen in derselben Sekunde');
unset($GLOBALS['__g18_now']);
// zweite GhostID derselben Person (gleiches VRChat-Konto) zählt mit
$reset(); $cdb->exec('DELETE FROM comm_posts');
$db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, note, created, status, instant) SELECT 'comm', id, 0, ?, 'minor', '', ?, 'done', 1 FROM users ORDER BY id LIMIT 5")->execute([$D, time()]);
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$vidOf($A), $D]);
$k8 = $post($vB, 'Testbeitrag Z', $now - 220); $it = ['src' => 'comm', 'ref' => $k8, 'uid' => $B];
gwf_report_store($A, $it, 'minor', '');
t($cst($k8) === 'visible' && $cnt("gwf_reports WHERE ref = '$k8' AND instant = 0") === 1, 'Bremse gilt je Person, nicht je GhostID');
$db->exec('DELETE FROM gwf_reports WHERE reporter_uid = ' . $A); gwf_report_store($A, $it, 'minor', '', true);
t($cst($k8) === 'hidden', 'Besitzerin/RootAdmin: ohne Bremse');
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$vidOf($D), $D]);

// ---------- Entscheidungen ----------
$reset(); $cdb->exec('DELETE FROM comm_posts');
$K1 = $post($vB, 'Testbeitrag E1 <b>x</b>', $now - 50, [$m1]); $S4 = $sp(4, $B, 'Testbeitrag E2');
$rep($D, 'comm', $K1, 'other'); $rep($A, 'comm', $K1, 'minor', 'Notiz <i>'); $rep($A, 'strip', $S4, 'consent');
$r1 = $rid('comm', $K1); $r2 = $rid('strip', $S4);
foreach ([$A, $K, $MN] as $x) {
    $u = $as($x);
    t(throws(fn() => gwf_decide($u, $r1, 'show')) && throws(fn() => gwf_mod_data($u)) && throws(fn() => gwf_reporter_block($u, $r1)) && throws(fn() => admin_gwf_post('gwf_mod', ['do' => 'hide', 'id' => $r1], $u))
        && gwf_mod_media($u, $r1, $m1) === null && admin_gwf_html($u) === '' && !gwf_tab_visible($u) && gwf_open_count($u) === 0, 'ohne wirksamen 18+-Moderator: keine Karte, keine Aktion, kein Zähler (Konto ' . user_load($x)['display_name'] . ')');
}
$u = $as($M); test_2fa_off();
t(throws(fn() => gwf_decide($u, $r1, 'show')) && admin_gwf_html($u) === '', '18+-Moderation ohne 2FA-Anmeldung: nichts');
$u = $as($M); $h = admin_gwf_html($u, 0, $r1);   // „minderjährig“: Inhalt erst auf Öffnen
t(str_contains($h, 'Verdacht auf Minderjährige: nichts weitergeben') && str_contains($h, 'Testbeitrag E1 &lt;b&gt;x&lt;/b&gt;') && str_contains($h, 'Notiz &lt;i&gt;') && str_contains($h, 'möglicherweise minderjährig') && str_contains($h, '@' . user_load($B)['username']), 'Karte: Hinweis, Text und Notiz maskiert, Grund, Urheber:in');
t(!str_contains($h, user_load($A)['username']) && !str_contains($h, user_load($D)['username']) && !str_contains($h, '<img') && !str_contains($h, ' download'), '… ohne Meldende, ohne eingebettete Bilder, ohne Download');
t(gwf_open_count($u) === 2 && (admin_open_items(['meld18' => 1])['meld18'][2] ?? 0) === 2 && gwf_mod_data($u)['open'][0]['urgent'], 'Zähler je Beitrag, dringende zuerst');
t(gwf_mod_media($u, $r1, $m1) === ['image/gif', $gif] && gwf_mod_media($u, $r2, $m1) === null && gwf_mod_media($u, $r2, $f1) !== null && gwf_mod_media($u, 999999, $m1) === null, 'Bild nur zum gemeldeten Beitrag');
$resp = $get("/admin.php?tab=meld18&gw=$r1", $M);
t($resp[0] === 200 && str_contains($resp[1], 'Testbeitrag E1') && str_contains($resp[1], 'name="do" value="show"'), 'Zentrale über HTTP: Karte für 18+-Moderation');
$resp2 = $get("/admin.php?tab=meld18", $K);
t($resp2[0] === 200 && !str_contains($resp2[1], 'Testbeitrag E1') && !str_contains($resp2[1], 'meld18') && !str_contains($resp2[1], 'Meldungen warten'), '… ohne Recht keine Spur');
$pic = $get("/admin.php?tab=meld18&r=$r1&gwf_img=$m1", $M); $pic2 = $get("/admin.php?tab=meld18&r=$r1&gwf_img=$m1", $K);
t($pic[1] === $gif && str_contains($pic[2], 'no-store') && $pic2[1] !== $gif, 'Bild-Adresse: nur mit Recht, nicht zwischengespeichert');

// M6: „Behörde verständigt“ und „Jetzt versiegeln“ über admin.php – ohne CSRF-Marke passiert nichts
$post_ = function (array $in, int $uid) use ($port): array {
    $b = @file_get_contents("http://127.0.0.1:$port/admin.php", false, stream_context_create(['http' => ['method' => 'POST', 'header' => "Host: site.test\r\nX-Test-Uid: $uid\r\nContent-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query($in), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 90]]));
    return [preg_match('~^HTTP/\S+ (\d+)~', implode("\n", $http_response_header ?? []), $mm) ? (int)$mm[1] : 0, (string)$b];
};
$seals = fn() => (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = '18+-Meldung: Original versiegelt'")->fetchColumn();
$ev = fn() => gwf_evidence_row('comm', $K1);
foreach (['authority', 'seal'] as $do) {
    $r = $post_(['tab' => 'meld18', 'action' => 'gwf_mod', 'do' => $do, 'id' => $r1, 'case' => 'AZ'], $M);
    t($r[0] >= 300 && (int)$ev()['authority_at'] === 0 && (int)$ev()['sealed_at'] === 0 && $seals() === 0, "M6: „{$do}“ ohne CSRF-Marke abgelehnt (HTTP {$r[0]})");
}
gwf_authority($as($M), $r1, true, 'AZ 1');   // noch ohne Schlüssel: nicht versiegelt
$h2 = admin_gwf_html($as($M));
t(str_contains($h2, 'noch nicht versiegelt') && str_contains($h2, 'name="do" value="seal"'), 'M6: „Jetzt versiegeln“ ist eine eigene Aktion');
$pub = sodium_crypto_box_keypair(); file_put_contents("$tmp/beweis.pub", base64_encode(sodium_crypto_box_publickey($pub)) . "\n"); putenv("GN_BEWEIS_PUB=$tmp/beweis.pub");
$first = $ev(); admin_gwf_post('gwf_mod', ['do' => 'seal', 'id' => $r1], $as($M));
t((int)$ev()['sealed_at'] > 0 && $ev()['authority_at'] === $first['authority_at'] && $ev()['authority_by'] === $first['authority_by'] && $seals() === 1, '… versiegelt mit eigenem Protokolleintrag, „Behörde verständigt“ unverändert');
// G1: „Verdacht bestätigen“ ohne CSRF-Marke
$db->prepare('INSERT OR IGNORE INTO gwf_report_block (user_id, by_id, at) VALUES (?, 0, ?)')->execute([$D, time()]);
$V = $post($vB, 'Testbeitrag CSRF', $now - 30); $rep($D, 'comm', $V, 'minor'); $vr = $rid('comm', $V);
$r = $post_(['tab' => 'meld18', 'action' => 'gwf_mod', 'do' => 'confirm', 'id' => $vr], $M);
t($r[0] >= 300 && !gwf_evidence_row('comm', $V) && $cst($V) === 'visible', "G1: „confirm“ ohne CSRF-Marke abgelehnt (HTTP {$r[0]})");
$db->exec('DELETE FROM gwf_report_block');
// Gegenprobe: dieselbe Anfrage mit Sitzung und CSRF-Marke wirkt (die Ablehnung oben lag also an der Marke)
$g = $get('/admin.php?tab=meld18', $M);
preg_match_all('/^Set-Cookie: ([^;\r\n]+)/mi', $g[2], $ck); preg_match('/name="_csrf" value="([^"]+)"/', $g[1], $tk);
$db->prepare("UPDATE gwf_evidence SET authority_at = 0, sealed_at = 0 WHERE src = 'comm' AND ref = ?")->execute([$K1]);
$r = @file_get_contents("http://127.0.0.1:$port/admin.php", false, stream_context_create(['http' => ['method' => 'POST', 'header' => "Host: site.test\r\nCookie: " . implode('; ', $ck[1]) . "\r\nContent-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query(['_csrf' => $tk[1] ?? '', 'tab' => 'meld18', 'action' => 'gwf_mod', 'do' => 'authority', 'id' => $r1, 'case' => 'AZ 3']), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 90]]));
t((int)$ev()['authority_at'] > 0 && $ev()['case_no'] === 'AZ 3', 'Gegenprobe: mit CSRF-Marke wirkt die Anfrage');
gwf_authority($as($M), $r1, false); putenv('GN_BEWEIS_PUB');
$reset(); $cdb->exec('DELETE FROM comm_posts');
$K1 = $post($vB, 'Testbeitrag E1 <b>x</b>', $now - 50, [$m1 = $media($vB)]); $S4 = $sp(4, $B, 'Testbeitrag E2');
$rep($D, 'comm', $K1, 'other'); $rep($A, 'comm', $K1, 'minor', 'Notiz <i>'); $rep($A, 'strip', $S4, 'consent');
$r1 = $rid('comm', $K1); $r2 = $rid('strip', $S4);
$h = admin_gwf_html($as($M), 0, $r1); $gif = gwf_mod_media($as($M), $r1, $m1)[1] ?? '';

$lgB = fn() => (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = '18+-Meldung: Bild angesehen'")->fetchColumn();
$b0 = $lgB(); $get("/admin.php?tab=meld18&r=$r1&gwf_img=$m1", $M); $get("/admin.php?tab=meld18&r=$r1&gwf_img=$m1", $K);
t($lgB() === $b0 + 1, 'jeder Bild-Aufruf steht im 18+-Protokoll');
t(substr_count($h, 'onclick="return confirm(') >= 1, 'Bild-Knopf bei „minderjährig“ erst nach Hinweis');
t(throws(fn() => gwf_decide($as($M), $r1, 'show', $r1 - 1), '/neue Meldung/') && $cst($K1) === 'hidden', 'neue Meldung seit dem Laden der Karte: nicht ungesehen wieder zeigen');
t(gwf_decide($as($M), $r1, 'show') !== '' && $cst($K1) === 'visible' && $seen($D, 'comm', $K1) && $cnt("gwf_reports WHERE ref = '$K1' AND status = 'done' AND result = 'wieder'") === 2, '„wieder zeigen“: beide Stellen, alle Meldungen zum Beitrag erledigt');
t(throws(fn() => gwf_decide($as($M), $r1, 'hide'), '/schon entschieden/'), 'zweimal entscheiden geht nicht');
t(gwf_mod_media($as($M), $r1, $m1) === null, 'entschieden: kein Bild mehr über die Meldung');
$rep($A, 'comm', $K1, 'minor');
t($cst($K1) === 'visible' && $cnt("gwf_reports WHERE ref = '$K1' AND status = 'open' AND instant = 0") === 1, 'nach „wieder zeigen“ blendet dieselbe Person ihn nicht erneut aus (Meldung geht in die normale Reihenfolge)');
$rep($D, 'comm', $K1, 'consent');
t($cnt("gwf_reports WHERE ref = '$K1' AND reporter_uid = $D AND status = 'open' AND instant = 0") === 1 && $cst($K1) === 'visible', '… auch nicht eine andere schon entschiedene Person');
$r1 = $rid('comm', $K1);
gwf_decide($as($M), $r1, 'hide');
t($cnt("gwf_reports WHERE ref = '$K1' AND status = 'open'") >= 1 && $cst($K1) === 'hidden', 'ausgeblendet, Verdacht unbestätigt: der Fall bleibt offen');
gwf_confirm($as($M), (int)$db->query("SELECT MIN(id) FROM gwf_reports WHERE src = 'comm' AND ref = '$K1' AND status = 'open' AND reason = 'minor'")->fetchColumn());
gwf_decide($as($M), $r1, 'hide');
t($cst($K1) === 'hidden' && !$seen($D, 'comm', $K1) && $cnt("gwf_hidden WHERE ref = '$K1' AND reason = 'mod'") === 1 && gwf_mod_data($as($M))['hidden'][0]['ref'] === $K1, '„dauerhaft ausblenden“: beide Stellen');
gwf_decide($as($M), gwf_mod_data($as($M))['hidden'][0]['id'], 'show');
t($cst($K1) === 'visible' && $seen($D, 'comm', $K1) && gwf_mod_data($as($M))['hidden'] === [], '… und zurück');

t(throws(fn() => gwf_decide($as($M), $r2, 'delete'), '/eigenen Verwaltung/'), 'GhostStrip wird nicht von hier gelöscht');
gwf_decide($as($M), $r2, 'revoke');
t(!strip_optin_on($B) && !in_array($S4, array_column(strip_visible_posts(), 'id'), true) && $cnt("gwf_hidden WHERE ref = '$S4' AND reason = 'mod'") === 1, '„Freigabe entziehen“ (GhostStrip): Freigabe weg, Beitrag bleibt aus');
strip_optin_set($as($B), true);
t(!in_array($S4, array_column(strip_visible_posts(), 'id'), true), '… auch nach erneuter Freigabe');
$K3 = $post($vB, 'Testbeitrag E3', $now - 45); $rep($A, 'comm', $K3, 'violence');
gwf_decide($as($M), $rid('comm', $K3), 'revoke');
t(!gwf_share_on($B, 'comm') && $cst($K3) === 'hidden' && !$seen($A, 'comm', $K1), '„Freigabe entziehen“ (Community)');
gwf_share_set($as($B), 'comm', true, true);

$K4 = $post($vB, 'Testbeitrag E4', $now - 44); $rep($A, 'comm', $K4, 'animal');
$cdb->prepare("INSERT INTO comm_reports (post_id, reporter, reason, created, status, resolver, result, prio) VALUES (?, ?, 'Test', ?, 'open', '', '', 0)")->execute([(int)$K4, $vidOf($C), time()]);
gwf_decide($as($M), $rid('comm', $K4), 'delete');
t($cst($K4) === 'deleted' && $cnt("gwf_reports WHERE ref = '$K4' AND status = 'open'") === 0 && (int)$cdb->query("SELECT COUNT(*) FROM comm_reports WHERE status = 'open'")->fetchColumn() === 0, '„an der Quelle löschen“ (Community), auch deren Meldungen erledigt');

// ---------- Freigabe nach zwei Entzügen gesperrt ----------
$reset(); strip_optin_set($as($B), true);
$L1 = $post($vB, 'Testbeitrag Q1', $now - 43); $S5 = $sp(5, $B, 'Testbeitrag Q2');
$rep($A, 'comm', $L1, 'minor'); $rep($A, 'strip', $S5, 'consent');
gwf_decide($as($M), $rid('comm', $L1), 'revoke');
t(!gwf_share_locked($B) && gwf_share_set($as($B), 'comm', true, true), 'eine entzogene Freigabe: selbst neu freigeben geht noch');
gwf_decide($as($M), $rid('strip', $S5), 'revoke');
gwf_share_set($as($B), 'comm', false);
t(gwf_share_locked($B) && throws(fn() => gwf_share_set($as($B), 'comm', true, true), '/18\+-Moderation/') && throws(fn() => strip_optin_set($as($B), true), '/18\+-Moderation/') && !gwf_share_on($B, 'comm') && !strip_optin_on($B), 'zwei wegen minor/consent entzogen: weder Community noch GhostStrip selbst freigeben');
gwf_share_wipe($B);
t(gwf_share_locked($B) && !gwf_share_locked($C), '… auch „alle 18+-Daten löschen“ hebt das nicht auf; andere nicht betroffen');
t((gwf_export($as($B))['entzogen'][1]['src'] ?? '') !== '', '… steht im eigenen Export');
$h = admin_gwf_html($as($M));
t(str_contains($h, 'Freigeben gesperrt') && str_contains($h, 'name="do" value="unlock"') && throws(fn() => gwf_share_unlock($as($K), $B)) && throws(fn() => gwf_share_unlock($as($B), $B)), 'Karte mit Knopf; aufheben nur mit wirksamem 18+-Moderator');
gwf_cleanup(time() + 2 * GWF_KEEP_SECONDS);
t(gwf_share_locked($B), 'die Sperre verjährt nicht');
admin_gwf_post('gwf_mod', ['do' => 'unlock', 'id' => $B], $as($M));
t(!gwf_share_locked($B) && gwf_share_set($as($B), 'comm', true, true) && strip_optin_set($as($B), true), 'nach „wieder erlauben“ gibt die Person selbst neu frei');
$L2 = $post($vB, 'Testbeitrag Q3', $now - 42); $rep($A, 'comm', $L2, 'violence'); gwf_decide($as($M), $rid('comm', $L2), 'revoke');
t($cnt('gwf_strike') === 0, 'andere Gründe zählen nicht');
gwf_share_set($as($B), 'comm', true, true); $L3 = $post($vB, 'Testbeitrag Q4', $now - 41); $rep($D, 'comm', $L3, 'consent'); $q = $rid('comm', $L3);
gwf_decide($as($M), $q, 'revoke'); $n1 = $cnt('gwf_strike'); gwf_decide($as($M), $q, 'show');
t($n1 === 1 && $cnt('gwf_strike') === 0, 'zurückgenommene Entscheidung zählt nicht');
gwf_share_set($as($B), 'comm', true, true);

// ---------- eigene Beiträge und eigene Meldungen ----------
$reset(); gwf_share_set($as($M), 'comm', true, true); $enter($SU); $vM = $vidOf($M);
$O1 = $post($vM, 'Testbeitrag O1', $now - 40); $O2 = $post($vB, 'Testbeitrag O2', $now - 39);
$rep($A, 'comm', $O1, 'consent', 'Notiz an andere'); $rep($M, 'comm', $O2, 'other'); $o1 = $rid('comm', $O1); $o2 = $rid('comm', $O2);
$u = $as($M); $h = admin_gwf_html($u);
$msg = function (callable $f): string { try { $f(); return ''; } catch (GwfError $e) { return $e->getMessage() . '|' . $e->getCode(); } };
t($msg(fn() => gwf_decide($u, $o1, 'show')) === $msg(fn() => gwf_decide($u, 999999, 'show')) && $msg(fn() => gwf_decide($u, $o2, 'hide')) === $msg(fn() => gwf_decide($u, 999999, 'hide'))
    && $msg(fn() => gwf_reporter_block($u, $o1)) === $msg(fn() => gwf_reporter_block($u, 999999)) && $msg(fn() => gwf_authority($u, $o1, true)) === $msg(fn() => gwf_authority($u, 999999, true))
    && $msg(fn() => gwf_seal_now($u, $o1)) === $msg(fn() => gwf_seal_now($u, 999999)) && $msg(fn() => gwf_confirm($u, $o1)) === $msg(fn() => gwf_confirm($u, 999999))
    && gwf_mod_open($u, $o1) === null && $cst($O1) === 'hidden', 'V1: über die Nummer verhält sich ein eigener Fall wie einer, den es nicht gibt');
$d = gwf_mod_data($u);
t($d['open'] === [] && $d['hidden'] === [] && $d['authority'] === [] && gwf_open_count($u) === 0 && !str_contains($h, 'Notiz an andere') && !str_contains($h, 'Testbeitrag O') && !str_contains($h, 'name="id" value="' . $o1 . '"') && str_contains($h, 'Keine offenen Meldungen'), 'V1: Karte, Listen und Zähler ohne eigene Fälle');
t(gwf_minor_open($u) === false && !str_contains(json_encode(nc_mod_queue(['vrc_id' => $vM, '_mod' => true, '_nsfw' => true, '_mod18' => true])['reports']), 'Testbeitrag O1'), '… auch ohne Erinnerung und nicht in der Community-Warteschlange');
$seen_ = gwf_own_report_ids($u);
$rows = log_query('event', ['hide_reports' => $seen_], 500)['rows']; $all = log_query('event', [], 500)['rows'];
$tg = fn(array $r) => array_column($r, 'target');
t(in_array('Meldung #' . $o1, $tg($all), true) && !in_array('Meldung #' . $o1, $tg($rows), true) && in_array($o2, $seen_, true) && gwf_own_report_ids($as($owner)) === [], '… und nicht im Protokoll (Besitzerin sieht alles)');
t(count(gwf_mod_data($as($owner))['open']) === 2, 'Besitzerin sieht beide Fälle');
$u = $as($M);
$W = function (int $uid) use ($as): array { $as($uid); return nxweb_who($uid); };
foreach (['unhide', 'approve', 'hide'] as $do) t(throws(fn() => nc_mod($W($M), $do, ['id' => (int)$O1]), '/jemand anderes/') && $cst($O1) === 'hidden', "… auch nicht über die Community-Moderation ($do)");
$as($M); $web = ['vrc_id' => 'web', '_mod' => true, '_nsfw' => true, '_mod18' => true];
t(throws(fn() => nc_mod($web, 'unhide', ['id' => (int)$O1]), '/jemand anderes/') && $cst($O1) === 'hidden', '… auch nicht über die Zentrale (nx_cadm)');
nc_mod($W($M), 'delete', ['id' => (int)$O1]);
t($cst($O1) === 'deleted' && $cnt("gwf_reports WHERE ref = '$O1' AND status = 'open'") === 1 && gwf_mod_post('comm', $O1)['text'] === 'Testbeitrag O1', 'eigener Beitrag selbst gelöscht: Meldung bleibt offen, Inhalt für die Prüfung da');
gwf_decide($as($owner), $o2, 'show'); gwf_decide($as($owner), $o1, 'hide');
t($cnt("gwf_reports WHERE status = 'open'") === 0 && gwf_mod_post('comm', $O1)['text'] === '', 'Besitzerin entscheidet; danach ist der Rest weg');

// ---------- Beweise: bearbeiten und selbst löschen ----------
$reset(); $eM = $media($vB); $E1 = $post($vB, 'Testbeitrag V1', $now - 38, [$eM]); $rep($A, 'comm', $E1, 'consent');
t(throws(fn() => nc_edit($W($B), (int)$E1, 'anderer Text')), 'ausgeblendeter Beitrag lässt sich nicht umschreiben');
foreach ([$D, $B] as $x) t(throws(fn() => nc_media_get($W($x), $eM)), 'Bild auch über die Community-Adresse gesperrt');
t(nc_media_get(['_mod18' => true, '_mod' => true, '_nsfw' => true] + $W($M), $eM)[1] === $gif, '… für die 18+-Moderation nicht');
nc_delete($W($B), (int)$E1); $e1 = $rid('comm', $E1);
$own = array_values(array_filter(nc_feed($W($B), 'nsfw')['posts'] ?? [], fn($p) => $p['id'] === (int)$E1));
t($cst($E1) === 'deleted' && !$own && nc_thread($W($B), (int)$E1)['post']['text'] === '' && !str_contains(json_encode(nc_mod_queue($W($K))), 'Testbeitrag V1'), 'selbst gelöscht: für Urheber:in und alle anderen weg');
$h = admin_gwf_html($as($M));
t(str_contains($h, 'Testbeitrag V1') && str_contains($h, 'nur bis zur Entscheidung') && gwf_mod_media($as($M), $e1, $eM) !== null, '… 18+-Moderation kann bis zur Entscheidung prüfen');
nc_delete($W($B), (int)$E1);
t(gwf_mod_post('comm', $E1)['text'] !== '', 'zweites Löschen ändert daran nichts');
gwf_decide($as($M), $e1, 'hide');
t(gwf_mod_post('comm', $E1)['media'] === [] && gwf_mod_post('comm', $E1)['text'] === '' && !is_file(nc_dir() . '/' . $eM . '.bin'), 'entschieden: Text, Bildliste und Datei endgültig weg');
$E2 = $post($vB, 'Testbeitrag V2', $now - 37); $rep($A, 'comm', $E2, 'other'); nc_edit($W($B), (int)$E2, 'Testbeitrag V2 neu'); $cdb->exec('UPDATE comm_posts SET edited = edited + 5 WHERE id = ' . (int)$E2);
t(str_contains(admin_gwf_html($as($M)), 'nach der Meldung bearbeitet'), 'Karte zeigt spätere Bearbeitung');
nc_delete($W($B), (int)$E2); gwf_cleanup(time() + 86400);
t(gwf_mod_post('comm', $E2)['text'] !== '' && gwf_evidence_expire(time() + GWF_EVIDENCE_SECONDS + 60) === 1 && gwf_mod_post('comm', $E2)['text'] === '', 'ohne Entscheidung: Inhalt nach 90 Tagen weg');
// Raum-Moderation des Hauptfeeds (rm_mod)
$E3 = $post($vB, 'Testbeitrag V3', $now - 36, [$media($vB)]); $rep($A, 'comm', $E3, 'consent'); $lid = rm_legacy()['id'];
rm_mod($W($M), $lid, 'approve', ['id' => (int)$E3]);
t($cst($E3) === 'visible' && $seen($D, 'comm', $E3) && $cnt("gwf_reports WHERE ref = '$E3' AND status = 'open'") === 0, 'Raum-Moderation „freigeben“: beide Stellen gleich');
$rep($D, 'comm', $E3, 'consent'); $e3m = gwf_mod_post('comm', $E3)['media'][0]; rm_mod($W($M), $lid, 'delete', ['id' => (int)$E3]);
t($cst($E3) === 'deleted' && $cnt("gwf_reports WHERE ref = '$E3' AND status = 'open'") === 0 && nc_media_row($e3m)['status'] === 'rejected', 'Raum-Moderation „löschen“: Bilder gesperrt, Meldung erledigt');
$E4 = $post($vB, 'Testbeitrag V4', $now - 35); $rep($A, 'comm', $E4, 'minor'); $as($M);
t(throws(fn() => admin_nexus_cadm('web', ['do' => 'sfw', 'id' => (int)$E4]), '/zuerst dort/'), 'ausgeblendeter Beitrag lässt sich nicht als jugendfrei umstufen');

// ---------- Community-Entscheidungen wirken auch hier ----------
$reset(); $K5 = $post($vB, 'Testbeitrag C5', $now - 30); $K6 = $post($vB, 'Testbeitrag C6', $now - 31);
$rep($A, 'comm', $K5, 'consent'); $rep($A, 'comm', $K6, 'consent');
$W = function (int $uid) use ($as): array { $as($uid); return nxweb_who($uid); };
t(throws(fn() => nc_mod($W($K), 'unhide', ['id' => (int)$K5])) && $cst($K5) === 'hidden', 'Community-Moderation ohne 18+: kann nicht aufheben');
rm_msg_state((int)$K5, 'visible');
t($cst($K5) === 'hidden', 'Auto-Moderation hebt eine Meldung nicht auf');
nc_mod($W($M), 'unhide', ['id' => (int)$K5]);
t($cst($K5) === 'visible' && $seen($D, 'comm', $K5) && $cnt("gwf_reports WHERE ref = '$K5' AND status = 'open'") === 0, '18+-Moderation in der Community „wieder sichtbar“ → auch hier');
nc_mod($W($M), 'hide', ['id' => (int)$K6]);
t($cnt("gwf_reports WHERE ref = '$K6' AND status = 'open'") === 0 && $cst($K6) === 'hidden', '18+-Moderation in der Community „ausblenden“ → Meldung hier erledigt');
gwf_comm_restore((int)$K6);
t($cst($K6) === 'hidden', '… und wird von hier nicht wieder aufgehoben');
$K7 = $post($vB, 'Testbeitrag C7', $now - 29); $rep($A, 'comm', $K7, 'consent'); rm_msg_state((int)$K7, 'rejected'); gwf_decide($as($M), $rid('comm', $K7), 'show');
t($cst($K7) === 'hidden', 'von anderer Stelle ausgeblendet: „wieder zeigen“ lässt die Community in Ruhe');

// ---------- dasselbe Bild über einen anderen Beitrag ----------
$reset(); $mX = $media($vB); $mY = $media($vB); $mZ = $media($vB);
$P1 = $post($vB, 'Testbeitrag M1', $now - 28, [$mX]); $P2 = $post($vB, 'Testbeitrag M2', $now - 27, [$mX]);
t(gwf_media($as($D), $mX) !== null, 'Bild vor dem Ausblenden sichtbar');
$rep($A, 'comm', $P1, 'consent');
t(gwf_media($as($D), $mX) === null && gwf_find($as($D), 'comm', $P2)['media'] === [], 'nach der Meldung auch nicht über einen anderen Beitrag');
gwf_decide($as($M), $rid('comm', $P1), 'delete');
$mst = function (string $id) use ($cdb): string { $st = $cdb->prepare('SELECT status FROM comm_media WHERE id = ?'); $st->execute([$id]); $v = (string)$st->fetchColumn(); $st->closeCursor(); return $v; };
t($cst($P1) === 'deleted' && $mst($mX) === 'rejected' && gwf_media($as($D), $mX) === null, 'an der Quelle gelöscht: Bild abgelehnt, bleibt unerreichbar');
$P3 = $post($vB, 'Testbeitrag M3', $now - 26, [$mY]); $post($vB, 'Testbeitrag M4', $now - 25, [$mY]);
nc_mod($W($M), 'hide', ['id' => (int)$P3]);
t(gwf_media($as($D), $mY) === null && count(gwf_hidden_rows('comm', $P3)) === 1, 'in der Community ausgeblendet: auch hier gesperrt, samt Bild');
nc_mod($W($M), 'unhide', ['id' => (int)$P3]);
t(gwf_media($as($D), $mY) !== null, '… „wieder sichtbar“ hebt das auf');
$P5 = $post($vB, 'Testbeitrag M5', $now - 24, [$mZ]); $rep($A, 'comm', $P5, 'other'); $as($B); nc_delete(nxweb_who($B), (int)$P5);
t($mst($mZ) === 'rejected', 'Urheber:in löscht einen gemeldeten Beitrag: Bilder abgelehnt');

// ---------- Melden bremsen ----------
$reset(); $K8 = $post($vB, 'Testbeitrag X1', $now - 20); $K9 = $post($vB, 'Testbeitrag X2', $now - 21);
$rep($A, 'comm', $K8, 'other'); gwf_reporter_block($as($M), $rid('comm', $K8));
$rep($A, 'comm', $K9, 'minor');
t($cst($K9) === 'visible' && $cnt("gwf_reports WHERE ref = '$K9' AND instant = 0") === 1 && $cnt('inbox_mail') === 0 && $rep($A, 'comm', $K9, 'minor') === GWF_REPORT_THANKS, 'gebremste Person: Meldung bleibt, blendet nichts aus, kein Hinweis, gleiche Antwort');
t(count(gwf_mod_data($as($M))['blocked']) === 1 && !str_contains(admin_gwf_html($as($M)), 'value="' . $A . '"') && throws(fn() => gwf_reporter_unblock($as($M), (string)$A)) && gwf_reporter_unblock($as($M), gwf_mod_data($as($M))['blocked'][0]['key']) !== '' && $cnt('gwf_report_block') === 0, 'Bremse aufheben – ohne Konto-Nummer im HTML');

// ---------- Community-Meldungen (nc_report) und 18+-Vorlagen ----------
$reset(); $db->exec('DELETE FROM inbox_mail');
$cB = $post($vB, 'Testbeitrag N18', $now - 10); $cS = $post($vB, 'Testbeitrag NS', $now - 10, [], 'sfw'); $wD = $W($D);
nc_report($wD, (int)$cB, 'Spam oder Werbung'); nc_report($W($A), (int)$cS, 'x', 'hate_queer');
t($cnt('inbox_mail') === 0, 'normale 18+-Meldung und Vorrang zu Jugendfreiem: kein Hinweis');
$ans = nc_report($W($A), (int)$cB, 'möglicherweise minderjährig');
t(count($mails($M)) === 1 && $ans === ['ok' => true, 'msg' => 'Gemeldet – danke! Ein Moderator sieht es sich an.'] && $cst($cB) === 'visible', 'nc_report „minderjährig“ zu 18+: Hinweis, Meldung wie bisher');
t(gwf_open_count($as($M)) === 1 && str_contains(admin_gwf_html($as($M)), 'Community-Moderation: 1'), 'Zähler in der Zentrale nennt die Community');
$gap(); $db->exec('DELETE FROM inbox_mail'); nc_report($wD, (int)$cB, 'Hass', 'hate_queer');
t(count($mails($M)) === 1, 'nc_report mit Vorrang zu 18+: Hinweis');
$gap(); $db->exec('DELETE FROM inbox_mail'); nc_report($wD, (int)$cB, 'Hass', 'hate_queer'); nc_report($W($A), (int)$cB, 'möglicherweise minderjährig');
t($cnt('inbox_mail') === 0, 'dieselbe Meldung noch einmal: kein weiterer Hinweis');
$cB2 = $post($vB, 'Testbeitrag N18b', $now - 9); nc_report($wD, (int)$cB2, 'Spam oder Werbung'); $a2 = nc_report($wD, (int)$cB2, 'möglicherweise minderjährig');
t($a2['msg'] === 'Schon gemeldet.' && count($mails($M)) === 1 && str_contains((string)$cdb->query('SELECT reason FROM comm_reports WHERE post_id = ' . (int)$cB2)->fetchColumn(), 'minderjährig'), 'nachträglicher Verdacht zur eigenen Meldung: Hinweis und Grund für die Moderation sichtbar');
// Kategorie „minor“ ohne Stichwort im Text: der Grund trägt sie, der Hinweis geht nicht verloren; erneutes Melden setzt nichts neu
$gap(); $db->exec('DELETE FROM inbox_mail'); $cB3 = $post($vB, 'Testbeitrag N18c', $now - 8); $a3 = nc_report($wD, (int)$cB3, 'bitte prüfen', 'minor');
$row3 = fn() => $cdb->query('SELECT reason, created FROM comm_reports WHERE post_id = ' . (int)$cB3)->fetch(PDO::FETCH_ASSOC); $r3 = $row3();
t(count($mails($M)) === 1 && str_contains($a3['msg'], 'Gemeldet') && $r3['reason'] === 'Verdacht auf Minderjährige – bitte prüfen', 'nc_report mit Kategorie „minor“ ohne Stichwort: Hinweis und Grund');
$cdb->exec('UPDATE comm_reports SET created = created - 100 WHERE post_id = ' . (int)$cB3); $r3 = $row3(); nc_report($wD, (int)$cB3, 'bitte prüfen', 'minor');
t($row3() === $r3, 'erneut mit „minor“ gemeldet: Zeitpunkt und Grund bleiben');
$gap(); $db->exec('DELETE FROM inbox_mail');
$as($B); $author = nxweb_who($B);
ad_schema(); ad99_schema();
$cdb->prepare("INSERT INTO adult_templates (author, kind, title, descr, body, status, created, updated) VALUES (?, 'scenes', ?, '', '{}', 'ok', ?, ?)")->execute([$author['vrc_id'], 'Vorlage ' . $tag, time(), time()]);
$tid = (int)$cdb->lastInsertId();
ad99_report($W($A), $tid, 'spam', '');
t($cnt('inbox_mail') === 0, '18+-Vorlage, normaler Grund: kein Hinweis');
ad99_report($wD, $tid, 'minor', 'Geheime Notiz');
t(count($mails($M)) === 1 && !str_contains(json_encode(inbox_get($M, (int)$mails($M)[0]['id'])), 'Vorlage'), '18+-Vorlage, Grund „Minderjährige“: neutraler Hinweis');

// ---------- Hinweis im Web: nach der Antwort, mit schon geschlossener Sitzung ----------
$reset(); $w = $get('/x-hinweis', $SU);
for ($i = 0; $i < 50 && !$cnt('inbox_mail'); $i++) usleep(100000);
usleep(300000);
t($w[1] === 'da' && $got() === [$owner, $M, $SU] && count($mails($SU)) === 1, 'Web-Anfrage: Hinweis geht an alle Berechtigten, einmal');

// ---------- Hinweis nachholen ----------
$reset(); $cdb->exec('DELETE FROM adult_tpl_reports');
t(gwf_urgent_retry() === 0, 'nichts offen: nichts nachzuholen');
$N1 = $post($vB, 'Testbeitrag N1', $now - 8); $N2 = $post($vB, 'Testbeitrag N2', $now - 7); $T0 = time();
$rep($A, 'comm', $N1, 'minor'); $GLOBALS['__g18_now'] = $T0 + 60; $rep($A, 'comm', $N2, 'minor');
t(count($mails($M)) === 1 && gwf_urgent_retry() === 0, 'zweite Meldung in der Bündelzeit: noch kein Hinweis');
$GLOBALS['__g18_now'] = $T0 + GWF_URGENT_GAP + 60; $r = task_run('teamhinweis');
t(count($mails($M)) === 2 && count($mails($owner)) === 2, 'Aufgabe holt ihn danach nach');
$GLOBALS['__g18_now'] = $T0 + 5 * GWF_URGENT_GAP;
t(gwf_urgent_retry() === 0, '… genau einmal');
$db->exec("UPDATE gwf_notify SET at = 0 WHERE user_id = $M");
t(gwf_urgent_retry() === 1 && count($mails($M)) === 3, 'fehlgeschlagener Versand wird nachgeholt');
gwf_decide($as($owner), $rid('comm', $N1), 'show'); gwf_decide($as($owner), $rid('comm', $N2), 'show'); $db->exec('UPDATE gwf_notify SET at = 0');
t(gwf_urgent_retry() === 0, 'alles entschieden: kein Hinweis mehr'); unset($GLOBALS['__g18_now']);

// ---------- Hinweise: nie an gemeldete oder meldende Person; normale Meldungen gebündelt ----------
require_once $root . '/inc/modules/nexuschat_core.php';
require_once $root . '/inc/modules/encreport.php';
$reset(); er_db()->exec('DELETE FROM comm_team_reports'); $cdb->exec('DELETE FROM adult_tpl_reports'); unset($_SESSION['auth']); current_user(true);
$dm = function (int $from, int $to, string $reason, string $text = 'x') use ($vidOf) {
    er_dm_report(['vrc_id' => $vidOf($from)], ['uid' => $vidOf($to), 'reason' => $reason, 'note' => '', 'msgs' => [['at' => 1, 'from' => 'them', 'text' => $text . random_int(1, 999999)]]]);
};
$norm = fn(int $uid) => count(array_filter(inbox_list($uid, 100), fn($m) => $m['subject'] === GWF_NORMAL_SUBJECT));
$dm($M, $B, 'minor');
t(count($mails($M)) === 0 && count($mails($owner)) === 1 && count($mails($SU)) === 1, 'meldende Person aus der Moderation: kein Hinweis, die anderen schon');
$GLOBALS['__g18_now'] = time() + GWF_URGENT_GAP + 60; t(gwf_urgent_retry() === 0 && count($mails($M)) === 0, '… auch beim Nachholen nicht'); unset($GLOBALS['__g18_now']);
$reset(); er_db()->exec('DELETE FROM comm_team_reports');
$dm($A, $M, 'minor');
$gap(); gwf_urgent_retry();
t(count($mails($M)) === 0 && count($mails($owner)) >= 1, 'gemeldete Person aus der Moderation: kein Hinweis (Versand und Nachholen)');
$cB2 = $post($vB, 'Testbeitrag Z', $now - 3); $db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM gwf_notify'); er_db()->exec('DELETE FROM comm_team_reports');
nc_report($W($M), (int)$cB2, 'möglicherweise minderjährig');
t(count($mails($M)) === 0 && count($mails($owner)) === 1 && gwf_other_urgent(user_load($M))['community'] === 0 && gwf_other_urgent(user_load($SU))['community'] === 1, 'Community: meldende Person ohne Hinweis, Zähler je Empfänger:in');
$reset(); er_db()->exec('DELETE FROM comm_team_reports'); $cdb->exec('DELETE FROM adult_tpl_reports');
$dm($A, $B, 'scam');
t(count($mails($M)) === 0 && gwf_normal_send() >= 1 && $norm($M) === 1 && $norm($owner) === 1 && $norm($A) === 0, 'normale Meldung: neutraler Hinweis an die Berechtigten');
$body = (string)json_encode(inbox_list($M, 10), JSON_UNESCAPED_UNICODE);
t(!preg_match('/Betrug|Spam|Anzeige |usr_/', $body), '… ohne Inhalt, Grund oder Namen');
$dm($A, $B, 'other'); $db->exec('UPDATE gwf_notify SET norm_at = norm_at - 7200');
t(gwf_normal_send() === 0, 'weitere normale Meldung am selben Tag: kein Hinweis');
$db->exec('UPDATE gwf_notify SET norm_at = norm_at - 90000 WHERE norm_at > 90000');
t(gwf_normal_send() >= 1 && $norm($M) === 2 && gwf_normal_send() === 0, '… nach einem Tag einer');
$GLOBALS['__g18_now'] = time() + 120; $db->exec('UPDATE gwf_notify SET norm_at = ' . (time() - 120));
er_db()->exec('UPDATE comm_team_reports SET created = created - 600');
$dm($A, $B, 'harass');
t(gwf_normal_send() === 0, '„Belästigung oder Drohung“ kurz nach einem Hinweis: gebündelt');
$GLOBALS['__g18_now'] = time() + GWF_NORMAL_SOON_GAP;
t(gwf_normal_send() >= 1 && $norm($M) === 3, '… spätestens nach einer Stunde');
unset($GLOBALS['__g18_now']); $db->exec('UPDATE gwf_notify SET norm_at = 0'); $db->exec('DELETE FROM inbox_mail'); er_db()->exec('DELETE FROM comm_team_reports');
$dm($A, $M, 'harass');
t(gwf_normal_send() >= 1 && $norm($M) === 0 && $norm($owner) === 1, 'normale Meldung: gemeldete Person bekommt nichts');
er_db()->exec('DELETE FROM comm_team_reports');
t(str_contains(task_run('teamhinweis'), 'weitere Hinweise'), 'Aufgabe „teamhinweis“ verschickt beide Arten');

// ---------- Konto löschen ----------
$reset(); $KD = $post($vB, 'Testbeitrag L', $now - 5); $rep($A, 'comm', $KD, 'other'); gwf_reporter_block($as($M), $rid('comm', $KD)); gwf_urgent_send();
gwf_delete_user($A); gwf_delete_user($M);
t($cnt('gwf_report_block') === 0 && $cnt("gwf_notify WHERE user_id IN ($A, $M)") === 0 && $cnt("gwf_reports WHERE reporter_uid = $A") === 0, 'Konto löschen: Sperre, Hinweis-Zeit, Konto-Nummern weg');

proc_terminate($srv);
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
if ($fails && is_file($tmp . '/srv.log')) echo implode('', array_slice(preg_grep('/PHP|error/i', file($tmp . '/srv.log')) ?: [], -10));
rmrf($tmp);
exit($fails ? 1 : 0);
