<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia-Webhooks, weitere Zielarten (GhostChat, Telegram, eigene https-Adresse) neben Discord – nur Attrappen, nie Netz oder Konten:
 * Erfolg, Teilfehler, 429, Zeitüberschreitung (unklar), Entzug zwischen Einreihen und Senden, Not-Aus, SSRF, Geheimnisse, Signatur, Migration.
 * Der Root-Teil von GhostChat: tools/tests/matrixank_root_test.sh.
 *   php tools/tests/medien_webhook_ziele_test.php   ·   php tools/ci/my.php tools/tests/medien_webhook_ziele_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnwz-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
mkdir($tmp . '/spool', 0700);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('MWH_CHAT_SPOOL', $tmp . '/spool');
define('CA_ROOMS_FILE', $tmp . '/raeume.json');
touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien_webhook.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp);
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (NsfwError | RoleDenied $e) { return $e->getMessage() ?: 'Fehler'; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));

// ---------- Migration: Zeilen aus Stand 46 werden zu Discord-Zielen
foreach ([['mwh_hooks', 'art'], ['mwh_items', 'ref']] as [$tb, $col]) if (in_array($col, db_columns($db, $tb), true)) $db->exec("ALTER TABLE $tb DROP COLUMN $col");
$oid = auth_owner_id() ?: auth_create('who' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$db->prepare("INSERT INTO mwh_hooks (user_id, name, adresse) VALUES (?, 'Altbestand', 'x')")->execute([$oid]);
$db->exec('PRAGMA user_version = 46'); site_migrate($db);
$old = $db->query("SELECT art, name FROM mwh_hooks WHERE name = 'Altbestand'")->fetch(PDO::FETCH_ASSOC);
t(($old['art'] ?? '') === 'discord' && in_array('ref', db_columns($db, 'mwh_items'), true) && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 47, 'Migration 47 (' . $engine . '): alte Zeilen = discord, neue Spalten');
$db->exec("DELETE FROM mwh_hooks");

// ---------- Konten: O Besitzerin, F Freundin mit Einzelrecht
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['WZ' . $tag]); $r18 = (int)$db->lastInsertId();
foreach (['nsfw.browse', 'media.browse'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r18, $p]);
$F = auth_create('wzf' . $tag, 'Test-Passwort-123!', $r18, 'Frieda');
test_2fa_account($oid);
$u = fn(int $id) => user_load($id);
$web = ['via' => 'web'];
uperm_grant($u($oid), $F, MWH_PERM, null, 'Test', $web);
set_setting('discord_nsfw_off', '');
set_setting('matrix_host', 'matrix.ghostnode-labs.dev');
$room = '!' . str_repeat('a', 43);
$rooms = function (array $r) { file_put_contents(CA_ROOMS_FILE, json_encode(['v' => 1, 'zeit' => time(), 'raeume' => $r])); };
$rooms([['id' => $room, 'name' => 'Kunstraum']]);

// ---------- Attrappen
$dns = [];
$GLOBALS['__net_resolve'] = function (string $h) use (&$dns) { return $dns[$h] ?? ($h === 'ghostnode-labs.dev' || $h === 'matrix.ghostnode-labs.dev' ? ['198.41.0.4'] : ['93.184.216.34']); };
$mkimg = function (string $art) { $i = imagecreatetruecolor(40, 30); imagefill($i, 0, 0, imagecolorallocate($i, 10, 200, 30)); ob_start(); $art === 'gif' ? imagegif($i) : imagepng($i); return (string)ob_get_clean(); };
$png = $mkimg('png'); $gif = $mkimg('gif');
$S = 'https://static1.e926.net/data/';
$posts = ['1' => 'png', '2' => 'png', '3' => 'gif', '4' => 'png'];
$sent = []; $antwort = null;
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$sent, &$antwort, $posts, $png, $gif, $S) {
    $host = (string)parse_url($url, PHP_URL_HOST);
    if (str_contains($url, '/posts.json')) {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        preg_match('/id:(\d+)/', (string)($q['tags'] ?? ''), $mm);
        $i = $mm[1] ?? '1'; $ext = $posts[$i] ?? 'png';
        return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode([['id' => (int)$i, 'rating' => 's', 'tags' => ['wolf'], 'flags' => ['deleted' => false], 'stats' => ['score' => ['total' => 1], 'fav_count' => 0], 'sources' => [],
            'files' => ['meta' => ['ext' => $ext], 'original' => ['url' => $S . $i . '.' . $ext, 'width' => 40, 'height' => 30], 'sample' => ['jpg' => $S . 's.png'], 'preview' => ['jpg' => $S . 'p.png'], 'video' => ['has' => false]]]])];
    }
    if ($host === 'static1.e926.net') return ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => str_ends_with($url, '.gif') ? $gif : $png];
    if ($host === 'api.telegram.org' && str_ends_with($url, '/getChat')) return ['code' => 200, 'headers' => [], 'body' => '{"ok":true}'];
    $sent[] = ['url' => $url, 'ip' => $ip, 'headers' => $hd, 'body' => $b, 'host' => $host];
    if ($antwort !== null) return $antwort($url, $b);
    return ['code' => 200, 'headers' => [], 'body' => '{"ok":true,"result":{}}'];
};
$now = time(); $GLOBALS['__mwh_now'] = $now;
$tick = function (int $s = 700) use (&$now) { $now += $s; $GLOBALS['__mwh_now'] = $now; };
$tok = fn(string $id, int $uid) => mwh_issue(mwh_refetch('e926', $id), $uid, true)['wh'];
$send = function (int $uid, array $ids, array $hooks, array $mehr = []) use ($tok, $u, &$tick) {
    $tick();
    return mwh_enqueue($u($uid), $mehr + ['einmal' => bin2hex(random_bytes(16)), 'tokens' => json_encode(array_map(fn($i) => $tok($i, $uid), $ids)), 'hooks' => json_encode($hooks), 'text' => 'Hallo', 'quelle' => 1], false)['job'];
};
$job = fn(int $uid) => mwh_jobs($uid, false)[0];
$save = function (int $uid, array $in) use ($u, $tick) { $tick(); return mwh_save($u($uid), $in + ['bereich' => 'sfw', 'aktiv' => 1], true); };
$id = fn(int $uid, string $name) => (int)array_values(array_filter(mwh_rows($uid), fn($r) => $r['name'] === $name))[0]['id'];

// mehrere Läufe mit etwas Abstand (eigene Bremse je Ziel, z. B. Telegram eine Nachricht je 3 s)
$run = function (?int $uid) use (&$tick) { for ($i = 0; $i < 5; $i++) { mwh_run($uid); $tick(4); } };
// ---------- Anlegen und Grenzen
$TG = '123456:' . str_repeat('Ab1_', 9); $KEY = 'Sehr-geheimer-Schluessel-9876'; $URL = 'https://hooks.example.org/in/PfadGeheimnis42';
$save($F, ['art' => 'telegram', 'name' => 'TG', 'token' => $TG, 'chat' => '-1001234567890']);
$save($F, ['art' => 'web', 'name' => 'Web', 'url' => $URL, 'geheim' => $KEY, 'absender' => 'Frieda']);
$save($oid, ['art' => 'chat', 'name' => 'Raum', 'raum' => $room]);
$ht = $id($F, 'TG'); $hw = $id($F, 'Web'); $hc = $id($oid, 'Raum');
$v = array_column(mwh_list($F, true), null, 'name');
t($v['TG']['art'] === 'telegram' && $v['TG']['maske'] === '…7890' && $v['Web']['art'] === 'web' && mwh_list($oid, true)[0]['maske'] === 'Kunstraum', 'drei Arten angelegt, Anzeige ohne Geheimnis');
t(err(fn() => $save($F, ['art' => 'chat', 'name' => 'x', 'raum' => $room])) !== '', 'GhostChat: nur die Besitzerin');
t(err(fn() => $save($oid, ['art' => 'chat', 'name' => 'x', 'raum' => '!' . str_repeat('z', 43)])) !== '', 'GhostChat: nur Räume aus der Serverliste');
$adult = true; foreach (['telegram' => ['token' => $TG, 'chat' => '@kanal'], 'web' => ['url' => 'https://a.example.org/x'], 'chat' => ['raum' => $room]] as $art => $in)
    $adult = $adult && err(fn() => $save($oid, ['art' => $art, 'name' => '18', 'bereich' => 'nsfw', 'alter_ok' => 1] + $in)) === 'Unbekannter Bereich.';
t($adult, '18+ gibt es bei GhostChat, Telegram und eigener Adresse nicht');
t(err(fn() => $save($F, ['art' => 'mail', 'name' => 'x', 'url' => $URL])) !== '' && err(fn() => $save($F, ['art' => 'telegram', 'name' => 'x', 'token' => 'kurz', 'chat' => '1'])) !== '', 'unbekannte Art und falsche Angaben abgelehnt');

// ---------- SSRF beim Anlegen
$dns = ['intern.example.org' => ['10.0.0.5'], 'halb.example.org' => ['93.184.216.34', '127.0.0.1'], 'selbst.example.org' => ['198.41.0.4'], 'v6.example.org' => ['fd00::1']];
foreach (['http://hooks.example.org/x', 'https://hooks.example.org:8443/x', 'https://93.184.216.34/x', 'https://[2606:4700::1]/x', 'https://2130706433/x', 'https://0x7f.1/x', 'https://localhost/x', 'https://a@hooks.example.org/x',
    'https://intern.example.org/x', 'https://halb.example.org/x', 'https://v6.example.org/x', 'https://ghostnode-labs.dev/x', 'https://matrix.ghostnode-labs.dev/x', 'https://GHOSTNODE-LABS.DEV./x', 'https://selbst.example.org/x'] as $bad)
    t(err(fn() => $save($F, ['art' => 'web', 'name' => 'b', 'url' => $bad])) !== '', 'SSRF abgelehnt: ' . $bad);
$dns = [];

// ---------- Erfolg je Art
$sent = []; $j = $send($F, ['1', '2'], [$ht]); $run($F);
t(count($sent) === 1 && str_ends_with($sent[0]['url'], '/sendMediaGroup') && substr_count($sent[0]['body'], 'filename="') === 2 && str_contains($sent[0]['body'], 'Content-Type: image/jpeg') && str_contains($sent[0]['body'], 'Quelle: https://e926.net/posts/1') && $job($F)['gesendet'] === 2, 'Telegram: Album aus zwei Fotos (JPEG), Text und Quelle');
$sent = []; $j = $send($F, ['1', '3', '2'], [$ht]); $run($F);
$m = array_map(fn($s) => basename($s['url']), $sent);
t($m === ['sendPhoto', 'sendAnimation', 'sendPhoto'] && $job($F)['gesendet'] === 3, 'Telegram: GIF geht einzeln – ' . implode(',', $m));
$sent = []; $j = $send($F, ['1', '2'], [$hw]); $run($F);
$s = $sent[0];
$hdr = []; foreach ($s['headers'] as $h) { [$k, $w] = array_pad(explode(': ', $h, 2), 2, ''); $hdr[$k] = $w; }
$sig = 'v1=' . hash_hmac('sha256', ($hdr['X-GhostNode-Zeit'] ?? '') . '.' . $s['body'], $KEY);
t(($hdr['X-GhostNode-Signatur'] ?? '') === $sig && abs((int)$hdr['X-GhostNode-Zeit'] - $now) < 60 && $s['ip'] === '93.184.216.34', 'eigene Adresse: Signatur nachprüfbar, IP festgenagelt');
preg_match('/name="payload_json".*?\r\n\r\n(\{.*?\})\r\n--/s', $s['body'], $mm); $pj = json_decode($mm[1] ?? '', true);
t(($pj['text'] ?? '') === 'Hallo' && ($pj['absender'] ?? '') === 'Frieda' && count($pj['bilder'] ?? []) === 2 && $pj['quellen'][0] === 'https://e926.net/posts/1' && substr_count($s['body'], 'name="files[') === 2 && !str_contains($s['body'], 'title'), 'eigene Adresse: JSON-Teil + Dateien');
$sent = []; $j = $send($oid, ['1', '2'], [$hc]); mwh_run($oid);
$files = glob(MWH_CHAT_SPOOL . '/*.json');
$doc = json_decode((string)file_get_contents($files[0] ?? '/dev/null'), true);
t($sent === [] && count($files) === 1 && $doc['raum'] === $room && count($doc['bilder']) === 2 && str_starts_with($doc['text'], 'Hallo') && is_file(MWH_CHAT_SPOOL . '/' . $doc['bilder'][1]['datei']) && $job($oid)['status'] === 'offen' && $job($oid)['offen'] === 2, 'GhostChat: Auftrag mit echten Dateien abgelegt, wartet');
$antworte = function (array $bilder) { $f = glob(MWH_CHAT_SPOOL . '/*.json')[0]; rename($f, substr($f, 0, -5) . '.work'); file_put_contents(substr($f, 0, -5) . '.res', json_encode(['v' => 1, 'bilder' => $bilder])); };
$antworte(['ok', 'ok']); mwh_run($oid);
t($job($oid)['gesendet'] === 2 && $job($oid)['status'] === 'fertig' && glob(MWH_CHAT_SPOOL . '/*') === [], 'GhostChat: Ergebnis übernommen, Ablage leer');

// ---------- Teilfehler
$send($oid, ['1', '2', '4'], [$hc]); mwh_run($oid); $antworte(['ok', 'fehler', 'unklar']); mwh_run($oid);
$x = $job($oid);
t($x['gesendet'] === 1 && $x['fehler'] === 1 && $x['unklar'] === 1 && $x['nochmal'] === 1, 'GhostChat: Teilfehler (ok/fehler/unklar)');
$send($oid, ['1'], [$hc]); mwh_run($oid); $antworte(['nicht']); $tick(5); mwh_run($oid);
t($job($oid)['offen'] === 1 && glob(MWH_CHAT_SPOOL . '/*.json') === [], 'GhostChat „nicht gesendet“: wartet auf neuen Versuch');
$tick(120); mwh_run($oid); $antworte(['ok']); mwh_run($oid);
t($job($oid)['gesendet'] === 1, '… und wird dann gesendet');
$antwort = fn(string $url) => str_ends_with($url, '/sendAnimation') ? ['code' => 400, 'headers' => [], 'body' => '{"ok":false,"description":"Bad Request: wrong file"}'] : ['code' => 200, 'headers' => [], 'body' => '{"ok":true}'];
$send($F, ['1', '3'], [$ht]); $run($F);
t($job($F)['gesendet'] === 1 && $job($F)['fehler'] === 1, 'Telegram: Teilfehler');
$antwort = fn(string $url) => str_ends_with($url, '/sendMediaGroup') ? ['code' => 400, 'headers' => [], 'body' => '{"ok":false,"description":"PHOTO_INVALID"}'] : ['code' => 200, 'headers' => [], 'body' => '{"ok":true}'];
$sent = []; $send($F, ['1', '2'], [$ht]); $run($F); $tick(10); $run($F);
t($job($F)['gesendet'] === 2 && array_map(fn($s) => basename($s['url']), $sent) === ['sendMediaGroup', 'sendPhoto', 'sendPhoto'], 'Telegram: abgelehntes Album → einzeln');

// ---------- 429
foreach (['TG' => [$ht, fn() => ['code' => 429, 'headers' => [], 'body' => '{"ok":false,"parameters":{"retry_after":40}}']], 'Web' => [$hw, fn() => ['code' => 429, 'headers' => ['retry-after' => '40'], 'body' => '']]] as $name => [$h, $a]) {
    $antwort = $a; $sent = []; $send($F, ['1'], [$h]); mwh_run($F); mwh_run($F);
    $ok = count($sent) === 1 && $job($F)['offen'] === 1;
    $antwort = null; $tick(41); mwh_run($F);
    t($ok && count($sent) === 2 && $job($F)['gesendet'] === 1, $name . ': 429 → genau nach der Wartezeit erneut');
}

// ---------- Zeitüberschreitung = unklar, nie von selbst wiederholt
foreach (['TG' => $ht, 'Web' => $hw] as $name => $h) {
    $antwort = fn() => ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Operation timed out'];
    $sent = []; $send($F, ['1'], [$h]); $run($F); $antwort = null; $tick(); $run($F);
    t(count($sent) === 1 && $job($F)['unklar'] === 1, $name . ': Zeitüberschreitung → unklar, kein zweiter Versand');
}
$send($oid, ['1'], [$hc]); mwh_run($oid);
$f = glob(MWH_CHAT_SPOOL . '/*.json')[0]; rename($f, substr($f, 0, -5) . '.work');
$tick(MWH_CHAT_BIS + 5); mwh_run($oid);
t($job($oid)['unklar'] === 1 && glob(MWH_CHAT_SPOOL . '/*') === [], 'GhostChat: angenommen, aber ohne Antwort → unklar');
$send($oid, ['1'], [$hc]); mwh_run($oid); $tick(MWH_CHAT_BIS + 5); mwh_run($oid);
t($job($oid)['fehler'] === 1 && glob(MWH_CHAT_SPOOL . '/*') === [], 'GhostChat: nie abgeholt → zurückgenommen, sicher nicht gesendet');

// ---------- SSRF beim Senden: DNS-Wechsel, Weiterleitung
$dns = ['hooks.example.org' => ['10.1.2.3']]; $sent = []; $send($F, ['1'], [$hw]); $run($F);
t($sent === [] && $job($F)['gesendet'] === 0, 'DNS-Wechsel auf interne Adresse: keine Anfrage');
$dns = ['hooks.example.org' => ['198.41.0.4']]; $tick(); $run($F); $send($F, ['1'], [$hw]); $run($F);
t($sent === [], 'DNS-Wechsel auf die eigene Adresse: keine Anfrage');
$dns = []; $tick(); $run($F);
$antwort = fn() => ['code' => 302, 'headers' => ['location' => 'https://intern.example.org/'], 'body' => 'GEHEIME-ANTWORT']; $sent = [];
$send($F, ['2'], [$hw]); $run($F);
t(count($sent) === 1 && str_contains(mwh_row($F, $hw, true)['fehler'], 'umgeleitet'), 'Weiterleitung wird nie verfolgt');
$antwort = fn() => ['code' => 400, 'headers' => [], 'body' => 'GEHEIME-ANTWORT ' . $URL]; $send($F, ['2'], [$hw]); $run($F);
t(!str_contains((string)json_encode([mwh_jobs($F, true), mwh_list($F, true), mwh_log_view($F, true)]), 'GEHEIM'), 'Antworttext wird nie angezeigt');
$antwort = null;

// ---------- Entzug zwischen Einreihen und Senden, Not-Aus
$sent = []; $send($F, ['1'], [$ht, $hw]); uperm_revoke($u($oid), $F, MWH_PERM, $web); mwh_run(null);
t($sent === [] && (int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE user_id = $F AND status IN ('neu','warten')")->fetchColumn() === 0, 'Recht entzogen: Telegram und eigene Adresse senden nichts');
uperm_grant($u($oid), $F, MWH_PERM, null, '', $web);
$send($oid, ['1'], [$hc]); mwh_run($oid);
t(count(glob(MWH_CHAT_SPOOL . '/*.json')) === 1, 'GhostChat abgelegt');
mwh_stop_user($oid);
t(glob(MWH_CHAT_SPOOL . '/*') === [] && $job($oid)['abbruch'] === 1, 'Entzug/Abbruch holt den abgelegten Auftrag zurück');
$send($oid, ['1'], [$hc]); mwh_run($oid); mwh_cancel($oid, $job($oid)['id']);
t(glob(MWH_CHAT_SPOOL . '/*') === [], '„Abbrechen“ ebenso');
$send($oid, ['1'], [$hc]); mwh_run($oid); set_setting('discord_nsfw_off', '1'); mwh_run(null);
t(glob(MWH_CHAT_SPOOL . '/*') === [] && $job($oid)['abbruch'] === 1, 'Not-Aus holt ihn zurück');
$sent = [];
t(err(fn() => $send($F, ['1'], [$ht])) !== '' && err(fn() => mwh_test($u($F), $ht, true)) !== '' && $sent === [], 'Not-Aus: kein Einreihen, keine Testnachricht');
set_setting('discord_nsfw_off', '');
$send($F, ['1'], [$ht]); set_setting('discord_nsfw_off', '1'); mwh_run(null); set_setting('discord_nsfw_off', '');
t($sent === [] && $job($F)['abbruch'] === 1, 'Not-Aus nach dem Einreihen: nichts gesendet');
$send($oid, ['1'], [$hc]); $rooms([]); mwh_run($oid);
t(glob(MWH_CHAT_SPOOL . '/*') === [] && $job($oid)['fehler'] === 1, 'Raum nicht mehr wählbar: nichts abgelegt');
$rooms([['id' => $room, 'name' => 'Kunstraum']]);

// ---------- Grenzen, Regeln
t(err(fn() => $send($oid, ['1'], [$hc], ['spoiler' => 1])) !== '', 'GhostChat: Spoiler wird abgelehnt statt still verschluckt');
t(err(fn() => $send($F, ['1'], [$ht], ['text' => str_repeat('a', 1100)])) !== '', 'Telegram: Text höchstens 1024');
$tick(); $k = mwh_sign(['b' => $F, 'z' => $now, 'q' => 'e926', 'i' => '1', 's' => 0]);
t(err(fn() => mwh_enqueue($u($F), ['einmal' => bin2hex(random_bytes(16)), 'tokens' => json_encode([$k]), 'hooks' => json_encode([$ht])], true)) !== '', 'Bild ohne SFW-Beleg geht an keine der neuen Arten');
$db->prepare("UPDATE mwh_hooks SET bereich = 'nsfw', alter_ok = 1 WHERE id = ?")->execute([$ht]); $sent = []; $tick();
t(err(fn() => mwh_test($u($F), $ht, true)) !== '' && $sent === [], 'manipulierte Zeile (18+ bei Telegram): sendet trotzdem nicht');
$db->prepare("UPDATE mwh_hooks SET bereich = 'sfw', alter_ok = 0 WHERE id = ?")->execute([$ht]);
foreach ([[$F, $ht], [$F, $hw]] as [$uid, $h]) { $sent = []; $tick(); $r = mwh_test($u($uid), $h, true); t(!$r['bad'] && count($sent) === 1 && str_contains($sent[0]['body'], 'Testnachricht'), 'Testnachricht ' . mwh_row($uid, $h, true)['art']); }
$tick(); $r = mwh_test($u($oid), $hc, true);
t(!$r['bad'] && str_contains($r['msg'], 'innerhalb einer Minute') && count(glob(MWH_CHAT_SPOOL . '/*.json')) === 1, 'Testnachricht GhostChat');
$antwort = fn() => ['code' => 401, 'headers' => [], 'body' => '{"ok":false}']; $send($F, ['1'], [$ht]); $run($F); $antwort = null;
t((int)mwh_row($F, $ht, true)['aktiv'] === 0, 'Telegram: Bot weg → Ziel aus');

// ---------- Geheimnisse
$dump = ''; foreach (db_tables($db) as $tb) $dump .= json_encode($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
$html = mwh_card_html('panel', true, true) . mwh_assets_html($u($F), false) . mwh_assets_html($u($oid), true) . json_encode([me_export($u($F)), mwh_list($F, true), mwh_log_view($F, true), mwh_grau(true)], JSON_UNESCAPED_SLASHES);
$leak = []; foreach ([$TG, $KEY, 'PfadGeheimnis42'] as $g) if (str_contains($dump, $g) || str_contains($html, $g)) $leak[] = substr($g, 0, 8);
t($leak === [], 'Token, Schlüssel und Adresse: nirgends in DB-Klartext, HTML, Audit oder Export ' . implode(',', $leak));
t(str_contains(mwh_card_html('p', false, true), 'value="chat"') && !str_contains(mwh_card_html('p', false, false), 'value="chat"') && !str_contains(mwh_card_html('p', false, false), 'Kunstraum'), 'GhostChat samt Raumliste nur im HTML der Besitzerin');

// ---------- Kontolöschung holt Abgelegtes zurück (Konto der Besitzerin lässt sich nicht löschen: Schritt direkt)
t(isset(kl_schritte()['medienziele']) && array_search('medienziele', array_keys(kl_schritte()), true) < array_search('tabellen.site', array_keys(kl_schritte()), true), 'Kontolöschung: Wartendes vor den Tabellen beendet');

rmrf($tmp);
echo "\n" . ($fails ? "$fails von $n FEHLGESCHLAGEN" : "Alle $n bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
