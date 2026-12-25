<?php
/**
 * Tests für „ein Discord“: botapi.php (Schnittstelle für den Bot), Ticket mit Webseiten-Rechten, discord.php als Einstieg,
 * ein Menüpunkt „Discord“ – nur Testdaten, kein echtes Discord.
 *   php tools/tests/botapi_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/botapi_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnbotapi-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
const T_SECRET = 'test-secret-0123456789-abcdefghijklmnopq';
putenv('GN_BOT_SSO_SECRET=' . T_SECRET);
putenv('GN_BOT_SSO_URL=https://bot.example');
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/botapi.php';
require_once __DIR__ . '/../../inc/modules/calendar.php';
require_once __DIR__ . '/../../inc/modules/discord.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$sdb = site_db();
acc_schema();
$sfx = bin2hex(random_bytes(3));
foreach (['botapi_nonces' => '{}', 'discord_scheduled' => '[]', 'discord_scheduled_moved' => '[]'] as $k => $v) set_setting($k, $v);   // gemeinsame MySQL-Testdatenbank

$mkrole = function (array $perms) use ($sdb, $sfx) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['BotT' . $sfx . bin2hex(random_bytes(2))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$mkuser = function (string $k, array $perms, string $did) use ($mkrole, $sdb, $sfx) { $id = auth_create($k . $sfx, 'Test-Passwort-123!', $mkrole($perms), ucfirst($k)); $sdb->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$did, $id]); return $id; };
$D = ['cal' => '71' . substr(str_pad((string)random_int(0, PHP_INT_MAX), 16, '0'), 0, 16), 'dm' => '72' . substr(str_pad((string)random_int(0, PHP_INT_MAX), 16, '0'), 0, 16),
      'none' => '73' . substr(str_pad((string)random_int(0, PHP_INT_MAX), 16, '0'), 0, 16), 'off' => '74' . substr(str_pad((string)random_int(0, PHP_INT_MAX), 16, '0'), 0, 16)];
$U = ['cal' => $mkuser('cal', ['calendar.edit'], $D['cal']), 'dm' => $mkuser('dm', ['discord.manage', 'calendar.private'], $D['dm']), 'none' => $mkuser('none', [], $D['none']), 'off' => $mkuser('off', ['calendar.edit'], $D['off'])];
$sdb->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['off']]);

/** Anfrage wie der Bot (siteapi.js): JSON + a/ts/n, Signatur base64url(HMAC(HMAC(secret,"botapi-v1"), body)) */
$call = function (string $a, array $d = [], array $o = []) {
    $body = json_encode($d + ['a' => $a, 'ts' => $o['ts'] ?? time(), 'n' => $o['n'] ?? bin2hex(random_bytes(16))]);
    return botapi_handle($body, $o['sig'] ?? botapi_sign($body, T_SECRET));
};

// ---------- GhostBot auf GhostChat / Telegram ----------
require_once APP_ROOT . '/inc/modules/chat18.php';
ch18_schema();
$r18 = '!' . substr(str_repeat(bin2hex(random_bytes(16)), 2), 0, 43); $rok = '!' . substr(str_repeat(bin2hex(random_bytes(16)), 2), 0, 43);
$sdb->prepare("INSERT INTO chat18_rooms (rkey, kind, name, room_id, status, created, updated) VALUES (?, 'room', 'Test', ?, 'aktiv', ?, ?)")->execute(['bt' . bin2hex(random_bytes(3)), $r18, time(), time()]);
t($call('matrix.room_allowed', ['room_id' => $rok])[1] === ['allowed' => true], 'matrix.room_allowed: normaler Raum → true');
t($call('matrix.room_allowed', ['room_id' => $r18])[1] === ['allowed' => false], 'matrix.room_allowed: 🔞-Raum → false');
t($call('matrix.room_allowed', ['room_id' => 'kein-raum'])[1] === ['allowed' => false] && $call('matrix.room_allowed')[1] === ['allowed' => false] && $call('matrix.room_allowed', ['room_id' => ['x']])[1] === ['allowed' => false], 'matrix.room_allowed: ungültig/fehlt → false');
// Ausschluss-Liste des Servers (matrix-ausschluss.json) – nur wenn die Webseite auf dem GhostChat-Server läuft (GhostChat-Admin-Einstellung)
require_once APP_ROOT . '/inc/modules/chatadmin.php';
$mconf = $tmp . '/matrix-admin.env'; $mexcl = $tmp . '/matrix-ausschluss.json'; putenv('GN_MXADMIN_CONF=' . $mconf);
$rex = '!' . substr(str_repeat(bin2hex(random_bytes(16)), 2), 0, 43);
t($call('matrix.room_allowed', ['room_id' => $rok])[1] === ['allowed' => true], 'matrix.room_allowed: ohne GhostChat-Admin-Einstellung → nur Webseiten-Liste');
$mcv = ['MXA_HOST' => 'chat.site.test', 'MXA_HS' => 'matrix.site.test', 'MXA_SN' => 'site.test', 'MXA_SITE' => 'https://site.test', 'MXA_API' => 'http://127.0.0.1:18130',
    'MXA_BOT' => '@gnsystem:site.test', 'MXA_IDP' => 'oidc-ghostnode', 'MXA_EXCLUDE' => $mexcl, 'MXA_GEN' => bin2hex(random_bytes(16)), 'MXA_KEY' => str_repeat('Kq7', 22)];
file_put_contents($mconf, implode("\n", array_map(fn($k, $v) => "$k='$v'", array_keys($mcv), $mcv)) . "\n"); chmod($mconf, 0640); mxa_conf(true);
t($call('matrix.room_allowed', ['room_id' => $rok])[1] === ['allowed' => false], 'matrix.room_allowed: Ausschluss-Liste fehlt → false (fail closed)');
file_put_contents($mexcl, json_encode(['v' => 1, 'rooms' => [$rex]]));
t($call('matrix.room_allowed', ['room_id' => $rex])[1] === ['allowed' => false] && $call('matrix.room_allowed', ['room_id' => $rok])[1] === ['allowed' => true], 'matrix.room_allowed: Raum auf der Ausschluss-Liste des Servers → false, andere → true');
t($call('matrix.room_allowed', ['room_id' => $r18])[1] === ['allowed' => false], 'matrix.room_allowed: 🔞-Raum der Webseite bleibt false');
chmod($mconf, 0644); mxa_conf(true);
t($call('matrix.room_allowed', ['room_id' => $rok])[1] === ['allowed' => false], 'matrix.room_allowed: Einstellung vorhanden, aber ungültig → false');
@unlink($mconf); @unlink($mexcl); putenv('GN_MXADMIN_CONF=' . $tmp . '/fehlt.env'); mxa_conf(true);
set_setting('ghostbot_telegram_chats', '');
t($call('telegram.chat_allowed', ['chat_id' => -1001234567890])[1] === ['allowed' => false], 'telegram.chat_allowed: leere Liste → false (fail closed)');
set_setting('ghostbot_telegram_chats', '-1001234567890, -42');
t($call('telegram.chat_allowed', ['chat_id' => -1001234567890])[1] === ['allowed' => true] && $call('telegram.chat_allowed', ['chat_id' => '-42'])[1] === ['allowed' => true], 'telegram.chat_allowed: Gruppe auf der Liste → true');
t($call('telegram.chat_allowed', ['chat_id' => -7])[1] === ['allowed' => false] && $call('telegram.chat_allowed', ['chat_id' => '-42; x'])[1] === ['allowed' => false], 'telegram.chat_allowed: nicht gelistet/ungültig → false');
set_setting('ghostbot_telegram_chats', '');

// ---------- Ticket ----------
$tk = botsso_ticket($D['dm'], 'Mod', '', null, null, ['discord.manage', 'admin.access', 'calendar.private']);
[$pl] = explode('.', $tk);
$j = json_decode(base64_decode(strtr($pl, '-_', '+/')), true);
t($j['v'] === 1 && $j['p'] === ['discord.manage', 'calendar.private'], 'Ticket: v1 bleibt, nur Discord-bezogene Webseiten-Rechte (kein admin.access)');
t(hash_equals(rtrim(strtr(base64_encode(hash_hmac('sha256', $pl, T_SECRET, true)), '+/', '-_'), '='), explode('.', $tk)[1]), 'Ticket: Signatur unverändert mit dem SSO-Schlüssel');
t(botapi_key(T_SECRET) === hash_hmac('sha256', 'botapi-v1', T_SECRET, true) && botapi_key(T_SECRET) !== T_SECRET, 'API-Schlüssel abgeleitet (Ticket ≠ API)');

// ---------- Sicherheit ----------
[$c, $r] = $call('me', ['uid' => $D['cal']], ['sig' => str_repeat('A', 43)]);
t($c === 403 && $r['error'] === 'Signatur falsch.', 'falsche Signatur → 403');
$body = json_encode(['a' => 'me', 'uid' => $D['cal'], 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
t(botapi_handle($body, botsso_b64(hash_hmac('sha256', $body, T_SECRET, true)))[0] === 403, 'mit dem Ticket-Schlüssel signiert → 403');
t($call('me', ['uid' => $D['cal']], ['ts' => time() - 600])[0] === 403, 'alter Zeitstempel → 403');
$nn = bin2hex(random_bytes(16));
t($call('me', ['uid' => $D['cal']], ['n' => $nn])[0] === 200 && $call('me', ['uid' => $D['cal']], ['n' => $nn])[0] === 403, 'Einmal-Nummer: Wiederholung → 403');
t($call('me', ['uid' => '79999999999999999'])[0] === 403, 'unbekannte Discord-ID → 403');
t($call('me', ['uid' => $D['off']])[0] === 403, 'deaktiviertes Konto → 403');
t($call('gibtsnicht', ['uid' => $D['cal']])[0] === 400, 'unbekannte Aktion → 400');
[$c, $r] = $call('me', ['uid' => $D['dm']]);
t($c === 200 && $r['perms'] === ['discord.manage', 'calendar.private'], 'me: nur Discord-bezogene Rechte');

// ---------- Kalender ----------
$cid = cal_insert(cal_event_from_post(['title' => 'Stammtisch ' . $sfx, 'start_date' => date('Y-m-d', time() + 3 * 86400), 'start_time' => '19:00', 'end_time' => '21:00', 'location' => 'Club']));
$pid = cal_insert(cal_event_from_post(['title' => 'Privat ' . $sfx, 'start_date' => date('Y-m-d', time() + 4 * 86400), 'start_time' => '10:00', 'private' => 1]));
t($call('calendar', ['uid' => $D['none']])[0] === 403, 'Kalender ohne Recht → 403');
[$c, $r] = $call('calendar', ['uid' => $D['cal'], 'days' => 30]);
$titles = array_column($r['items'] ?? [], 'title');
t($c === 200 && $r['edit'] === true && in_array('Stammtisch ' . $sfx, $titles, true) && !in_array('Privat ' . $sfx, $titles, true), 'Kalender mit „bearbeiten“: Termine, aber keine privaten');
[$c, $r] = $call('calendar', ['uid' => $D['dm'], 'days' => 30]);
t($c === 200 && $r['edit'] === false && in_array('Privat ' . $sfx, array_column($r['items'], 'title'), true), 'Kalender mit „private Termine“: private sichtbar, aber nicht bearbeiten');
$ev = ['id' => '530000000000' . random_int(100000, 999999), 'name' => 'Discord-Treffen ' . $sfx, 'start' => strtotime('+10 days 18:00'), 'end' => strtotime('+10 days 20:00'), 'location' => 'VRChat', 'description' => 'Hallo'];
t($call('calendar_add', ['uid' => $D['dm'], 'event' => $ev])[0] === 403, 'Event übernehmen ohne „Kalender bearbeiten“ → 403');
[$c, $r] = $call('calendar_add', ['uid' => $D['cal'], 'event' => $ev]);
$row = cal_db()->prepare('SELECT * FROM events WHERE id = ?'); $row->execute([(int)($r['id'] ?? 0)]); $row = $row->fetch(PDO::FETCH_ASSOC) ?: [];
t($c === 200 && ($row['title'] ?? '') === '💬 Discord-Treffen ' . $sfx && ($row['location'] ?? '') === 'VRChat' && str_contains((string)($row['description'] ?? ''), '(Discord-Event ' . $ev['id'] . ')') && (int)$row['private'] === 0, 'Discord-Event im Kalender (' . $engine . ')');
t(substr((string)$row['start_at'], 0, 16) === date('Y-m-d H:i', $ev['start']), 'Beginn in Ortszeit der Webseite');
[$c, $r] = $call('calendar_add', ['uid' => $D['cal'], 'event' => $ev]);
t($c === 200 && !empty($r['dup']), 'zweites Mal: nicht doppelt');
t($call('calendar_add', ['uid' => $D['cal'], 'event' => ['id' => 'x', 'start' => 1]])[0] === 400, 'ungültiges Event → 400');

// ---------- Countdowns, geplante Nachrichten ----------
t($call('countdowns', ['uid' => $D['cal']])[0] === 403 && $call('countdowns', ['uid' => $D['dm']])[0] === 200, 'Countdowns nur mit discord.manage');
discord_scheduled_save([
    ['id' => 'a1' . $sfx, 'channel' => '500000000000000001', 'channel_name' => 'allgemein', 'payload' => ['content' => 'Eins'], 'at' => time() + 3600, 'repeat' => 'weekly', 'created_by' => 'Admin', 'last_sent' => 0, 'last_error' => ''],
    ['id' => 'b2' . $sfx, 'channel' => '500000000000000099', 'channel_name' => 'woanders', 'payload' => ['content' => 'Zwei'], 'at' => time() + 7200, 'repeat' => 'none', 'created_by' => 'Admin', 'last_sent' => 0, 'last_error' => '']]);
t($call('scheduled_list', ['uid' => $D['cal']])[0] === 403, 'geplante Nachrichten ohne discord.manage → 403');
[$c, $r] = $call('scheduled_list', ['uid' => $D['dm']]);
t($c === 200 && array_column($r['items'], 'id') === ['a1' . $sfx, 'b2' . $sfx] && $r['items'][0]['payload'] === ['content' => 'Eins'], 'Liste mit Inhalt für die Übernahme');
[$c, $r] = $call('scheduled_ack', ['uid' => $D['dm'], 'guild' => '111111111111111111', 'ids' => ['a1' . $sfx, '../x']]);
$left = discord_scheduled(); $moved = json_decode(setting('discord_scheduled_moved'), true);
t($c === 200 && $r['moved'] === 1 && array_column($left, 'id') === ['b2' . $sfx], 'übernommene Nachricht wird hier nicht mehr gesendet, die andere bleibt');
t(count($moved) === 1 && $moved[0]['id'] === 'a1' . $sfx && $moved[0]['moved_to'] === '111111111111111111' && $moved[0]['payload']['content'] === 'Eins', 'Sicherung in discord_scheduled_moved (nichts gelöscht)');

// ---------- Menü: ein Eintrag „Discord“ ----------
t(in_array('botdash.php', PAGE_IGNORE, true) && in_array('botapi.php', PAGE_IGNORE, true) && !isset(PAGE_REQUIRED_PERMISSION['discord.php']) && PAGE_DEFAULTS['discord.php'][0] === 'Discord', 'Register: nur „Discord“ (discord.php), botdash/botapi ausgeblendet, sichtbar für Angemeldete');
$sdb->prepare("DELETE FROM pages WHERE slug IN ('discord.php', 'botdash.php')")->execute();
$sdb->prepare("INSERT INTO pages (slug, kind, title, description, icon, category_id, sort, access) VALUES ('discord.php', 'file', 'Discord-Zentrale', 'alt', '🤖', NULL, 5, 'users')")->execute();
$sdb->prepare("INSERT INTO pages (slug, kind, title, description, icon, category_id, sort, access) VALUES ('botdash.php', 'file', 'Bot-Dashboard', 'alt', '🎛️', NULL, 6, 'users')")->execute();
pages_sync();
$p = page_get('discord.php');
t($p && $p['title'] === 'Discord' && $p['icon'] === '💬' && (int)$p['sort'] === 5 && !page_get('botdash.php'), 'pages_sync: „Discord-Zentrale“ → „Discord“ (Sortierung bleibt), „Bot-Dashboard“ entfällt');
$sdb->prepare("UPDATE pages SET title = 'Mein Discord' WHERE slug = 'discord.php'")->execute(); pages_sync();
t(page_get('discord.php')['title'] === 'Mein Discord', 'eigener Titel des Admins bleibt');

// ---------- HTTP: discord.php als Einstieg, Endpunkte bleiben ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if ($p === "/botapi.php") { require "botapi.php"; exit; } if ($p === "/botdash.php") { require "botdash.php"; exit; } require "discord.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['GN_BOT_SSO_SECRET' => T_SECRET, 'GN_BOT_SSO_URL' => 'https://bot.example']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    $r = req('/discord.php');
    t($r['code'] === 302 && preg_match('/Location: (botdash\.php\?go=1|admin\.php\?next=discord\.php)/i', $r['head']), 'discord.php ohne Anmeldung: zur Anmeldung bzw. ins Dashboard');
    $r = req('/discord.php', $login('cal'));
    t($r['code'] === 302 && preg_match('/Location: botdash\.php\?go=1/i', $r['head']), 'discord.php angemeldet (auch ohne discord.manage) → Discord-Dashboard über botdash.php');
    $r = req('/botdash.php?go=1');
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next=botdash.php'), 'ohne Anmeldung: erst anmelden');
    $jc = $login('cal');
    $r = req('/botdash.php?go=1', $jc);
    t($r['code'] === 302 && preg_match('#Location: https://bot\.example/sso\?t=([A-Za-z0-9_.-]+)#', $r['head'], $m), 'angemeldet + verknüpft: Ticket an den Bot');
    $tj = json_decode(base64_decode(strtr(explode('.', $m[1] ?? 'x.y')[0], '-_', '+/')), true);
    t(($tj['d'] ?? '') === $D['cal'] && ($tj['p'] ?? null) === ['calendar.edit'], 'Ticket: Discord-ID + Webseiten-Rechte des Kontos');
    $r = req('/discord.php?view=website', $jc);
    t($r['code'] === 403 && !str_contains($r['body'], 'data-pane="commands"'), 'Website-Bot-Einstellungen ohne discord.manage → 403');
    $jd = $login('dm');
    $r = req('/discord.php?view=website', $jd);
    t($r['code'] === 200 && str_contains($r['body'], 'Website-Bot zusammengelegt') && str_contains($r['body'], 'Interactions Endpoint URL') && !str_contains($r['body'], 'name="token"') && !str_contains($r['body'], 'data-pane="members"'), 'Website-Bot-Seite: nur Zusammenlegung + Checkliste (kein Token-Feld mehr)' . ($r['code'] === 200 ? '' : ' – HTTP ' . $r['code']));
    foreach (['send', 'member_kick', 'schedule_save', 'event_create', 'overview'] as $act) {
        $r = req('/discord.php', $jd, ['act' => $act, 'channel' => '500000000000000001', 'user' => '700000000000000001', 'content' => 'x'], $same);
        if (!($r['code'] === 400 && str_contains($r['body'], 'Unbekannte Aktion'))) { t(false, 'umgezogene Aktion „' . $act . '“ ist weg'); continue 1; }
    }
    t(true, 'umgezogene Aktionen (senden, kicken, planen, Events, Übersicht) gibt es auf der Webseite nicht mehr');
    $r = req('/discord.php?interactions');
    t($r['code'] === 200 && stripos($r['body'], 'zusammengelegt') !== false, 'Interactions-Endpunkt bleibt erreichbar (Hinweis: zusammengelegt)');
    $r = req('/discord.php?cron=egal');
    t($r['code'] === 200 && str_starts_with($r['body'], 'ok – zusammengelegt'), 'Cron-Adresse antwortet harmlos (tut nichts mehr)');
    $body = json_encode(['a' => 'me', 'uid' => $D['dm'], 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
    $r = req('/botapi.php', '', $body, ['Content-Type: application/json', 'X-GN-Sig: ' . botapi_sign($body, T_SECRET)]);
    t($r['code'] === 200 && json_decode($r['body'], true)['perms'] === ['discord.manage', 'calendar.private'], 'botapi.php über HTTP');
    t(req('/botapi.php')['code'] === 405 && req('/botapi.php', '', $body, ['X-GN-Sig: ' . botapi_sign($body, T_SECRET)])['code'] === 403, 'botapi.php: nur POST, Wiederholung abgelehnt');
} finally {
    proc_terminate($proc);
}
echo "\n" . ($fails ? "$fails von $n FEHLGESCHLAGEN" : "Alle $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
