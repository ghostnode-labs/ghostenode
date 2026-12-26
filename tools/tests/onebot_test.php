<?php
/**
 * Tests für „ein Bot“ (10.x): Webseite ↔ GhostNode-Bot ohne eigenen Website-Bot – Recht „nsfw18“ im Ticket, Bot-Dienste in botapi.php
 * (18+-Tor, Not-Aus), Gegenrichtung botlink.php (Signatur, Fehler ohne Interna), Übernahme mit Sicherung, harmlose alte Endpunkte.
 * Nur Testdaten, kein echtes Discord, kein echter Bot (Transport nachgebaut).
 *   php tools/tests/onebot_test.php              (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/onebot_test.php       (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnonebot-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
const T_SECRET = 'test-secret-0123456789-abcdefghijklmnopq';
putenv('GN_BOT_SSO_SECRET=' . T_SECRET);
putenv('GN_BOT_SSO_URL=https://bot.example');
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/botapi.php';
require_once __DIR__ . '/../../inc/modules/botlink.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$sdb = site_db();
acc_schema();
nx_db();
$sfx = bin2hex(random_bytes(3));
foreach (['botapi_nonces' => '{}', 'discord_scheduled' => '[]', 'discord_scheduled_moved' => '[]', 'discord_nsfw_off' => '', 'discord_websitebot_backup' => '', 'discord_merged' => '', 'discord_token' => '',
          'discord_panels' => '', 'discord_autoposts' => '', 'discord_cmds' => '', 'discord_welcome' => '', 'discord_guild' => '', 'discord_channel' => '', 'discord_nexus' => '', 'discord_pubkey' => ''] as $k => $v) set_setting($k, $v);   // gemeinsame MySQL-Testdatenbank

$mkrole = function (array $perms) use ($sdb, $sfx) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['One' . $sfx . bin2hex(random_bytes(2))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$did = fn(string $p) => $p . substr(str_pad((string)random_int(0, PHP_INT_MAX), 16, '0'), 0, 16);
/** Konto: Rechte, Discord-ID, VRChat/Nexus: v18 (Verified 18+), on (NSFW-Schalter) */
$mk = function (string $k, array $perms, bool $vrc, bool $v18, bool $on) use ($mkrole, $sdb, $sfx, $did) {
    $id = auth_create($k . $sfx, 'Test-Passwort-123!', $mkrole($perms), ucfirst($k));
    $d = $did('8' . strlen($k));
    $sdb->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$d, $id]);
    if ($vrc) {
        $vid = 'usr_' . bin2hex(random_bytes(4)) . '-1111-2222-3333-444444444444';
        vrc_save_account($id, ['id' => $vid, 'displayName' => 'One ' . $k], ['auth' => 'test']);
        nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)')
            ->execute([$vid, 'One ' . $k, time(), time(), $v18 ? '18+' : '', time(), $v18 ? time() + 86400 : 0, $on ? 1 : 0]);
            nx_db()->exec("UPDATE nexus_accounts SET age_src = 'web' WHERE age_until > 0");   // 9.4: nur über das Profil bestätigte Freigaben zählen
    }
    return ['id' => $id, 'did' => $d];
};
$U = ['adult' => $mk('adult', ['nsfw.browse', 'discord.manage'], true, true, true), 'noperm' => $mk('noperm', ['discord.manage'], true, true, true),
      'noage' => $mk('noage', ['nsfw.browse', 'discord.manage'], true, false, false), 'nsfwoff' => $mk('nsfwoff', ['nsfw.browse'], true, true, false),
      'novrc' => $mk('novrc', ['nsfw.browse'], false, false, false), 'fake' => $mk('fake', ['nsfw.browse', 'nsfw18'], false, false, false)];
$L = fn(string $k) => user_load($U[$k]['id']);

// ---------- Ticket-Recht „nsfw18“ ----------
t(in_array('nsfw18', botsso_ticket_perms($L('adult')), true), 'nsfw18 im Ticket: Verified 18+ + NSFW an + Recht nsfw.browse');
t(!in_array('nsfw18', botsso_ticket_perms($L('noperm')), true), 'ohne NSFW-Recht der Webseite: kein nsfw18');
t(!in_array('nsfw18', botsso_ticket_perms($L('noage')), true) && !in_array('nsfw18', botsso_ticket_perms($L('nsfwoff')), true) && !in_array('nsfw18', botsso_ticket_perms($L('novrc')), true), 'ohne Verified 18+ / ohne NSFW-Schalter / ohne VRChat: kein nsfw18');
t(!in_array('nsfw18', botsso_ticket_perms($L('fake')), true), 'ein gespeichertes „nsfw18“-Recht zählt nie (nur berechnet)');
$tk = botsso_ticket($U['adult']['did'], 'A', '', null, null, botsso_ticket_perms($L('adult')));
$tj = json_decode(base64_decode(strtr(explode('.', $tk)[0], '-_', '+/')), true);
t($tj['p'] === ['discord.manage', 'nsfw18'], 'Ticket: nur Discord-bezogene Rechte + nsfw18');

// ---------- Bot-Dienste in botapi.php ----------
$call = function (string $a, array $d = []) { $body = json_encode($d + ['a' => $a, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]); return botapi_handle($body, botapi_sign($body, T_SECRET)); };
[$c, $r] = $call('nsfw_state'); t($c === 200 && $r['on'] === true, 'nsfw_state: an (ohne Konto abfragbar)');
[$c, $r] = $call('verify18', ['ids' => [$U['adult']['did'], $U['noage']['did'], $U['nsfwoff']['did'], $U['novrc']['did'], '79999999999999999', 'x']]);
t($c === 200 && $r['verified'] === [$U['adult']['did']], 'verify18: nur das verknüpfte Konto mit Verified 18+ und NSFW an');
[$c, $r] = $call('nsfw_check', ['uid' => $U['adult']['did']]); t($c === 200 && $r['ok'] === true, 'nsfw_check: Einstell-Recht live bestätigt');
[$c, $r] = $call('nsfw_check', ['uid' => $U['noperm']['did']]); t($c === 200 && $r['ok'] === false, 'nsfw_check: ohne NSFW-Recht abgelehnt');
t($call('nsfw_check')[0] !== 200, 'nsfw_check braucht ein verknüpftes Konto');
[$c, $r] = $call('svc_online'); t($c === 200 && str_contains((string)($r['notice'] ?? ''), 'nicht verbunden'), 'svc_online: Hinweis statt Fehler, wenn VRC Nexus nicht verbunden ist');
[$c, $r] = $call('svc_countdowns'); t($c === 200 && is_array($r['items']), 'svc_countdowns');
[$c, $r] = $call('svc_calendar', ['count' => 3]); t($c === 200 && is_array($r['items']) && count($r['items']) <= 3, 'svc_calendar: nur öffentliche, begrenzt');
foreach ([['T-abgesagt', 0, 1], ['T-geplant', 0, 0], ['T-privat', 1, 0]] as [$ti, $pr, $ab]) cal_db()->prepare('INSERT INTO events (title, start_at, end_at, private, cancelled) VALUES (?, ?, ?, ?, ?)')->execute([$ti, date('Y-m-d H:i', time() + 3600), date('Y-m-d H:i', time() + 7200), $pr, $ab]);
$ev = array_column($call('svc_calendar', ['count' => 10])[1]['items'], 'cancelled', 'title');
t(($ev['T-abgesagt'] ?? null) === true && ($ev['T-geplant'] ?? null) === false && !isset($ev['T-privat']), 'svc_calendar: abgesagte Termine sind gekennzeichnet, private fehlen');
t($call('img_random', ['provider' => 'gibtsnicht'])[0] === 400, 'img_random: unbekannte Quelle → 400');
t($call('img_random', ['provider' => 'rule34', 'rating' => 'safe'])[0] === 400, 'img_random: Quelle ohne jugendfreie Bilder → 400');
// Not-Aus
set_setting('discord_nsfw_off', '1');
[$c, $r] = $call('nsfw_state'); t($r['on'] === false, 'Not-Aus: nsfw_state aus');
[$c, $r] = $call('verify18', ['ids' => [$U['adult']['did']]]); t($r['verified'] === [], 'Not-Aus: niemand gilt als verifiziert (Bot entzieht 18+-Rollen)');
[$c, $r] = $call('img_random', ['provider' => 'e621', 'rating' => 'explicit']); t($c === 403 && str_contains($r['error'], 'Not-Aus'), 'Not-Aus: keine 18+-Bilder (vor jedem Netzaufruf abgelehnt)');
[$c, $r] = $call('img_tags', ['provider' => 'e621', 'term' => 'fo', 'nsfw' => true]); t($c === 200 && $r['tags'] === [], 'Not-Aus: keine 18+-Tag-Vorschläge');
[$c, $r] = $call('nsfw_check', ['uid' => $U['adult']['did']]); t($r['ok'] === false, 'Not-Aus: niemand darf 18+ einstellen');
set_setting('discord_nsfw_off', '');

// ---------- Gegenrichtung Webseite → Bot ----------
$sent = [];
$GLOBALS['botlink_transport'] = function (string $url, string $body, array $h) use (&$sent) {
    $sent[] = ['url' => $url, 'body' => json_decode($body, true), 'raw' => $body, 'h' => $h];
    $j = json_decode($body, true);
    if ($j['a'] === 'import') return [200, json_encode(['guild' => '111111111111111111', 'panels' => 1, 'autoposts' => 2, 'commands' => 1, 'scheduled' => 1, 'welcome' => true, 'skipped' => ['/umfrage (Name gibt es im Bot schon)'], 'scheduled_ids' => ['s1']])];
    if ($j['a'] === 'send') return [200, json_encode(['ok' => true, 'channel' => 'allgemein'])];
    if ($j['a'] === 'nsfw_off') return [200, json_encode(['ok' => true])];
    return [400, json_encode(['error' => 'Unbekannte Aktion.'])];
};
$r = botlink_send(['content' => 'Hallo', 'embeds' => [['title' => 'x', 'image' => null]]]);
$s = end($sent); $sig = substr((string)array_values(array_filter($s['h'], fn($x) => str_starts_with($x, 'X-GN-Sig: ')))[0], 10);
t($s['url'] === 'https://bot.example/siteapi' && $s['body']['a'] === 'send' && $s['body']['nsfw'] === false && !isset($s['body']['payload']['embeds'][0]['image']), 'botlink: POST /siteapi, leere Felder entfernt');
t(hash_equals(botsso_b64(hash_hmac('sha256', $s['raw'], hash_hmac('sha256', 'siteapi-v1', T_SECRET, true), true)), $sig) && $sig !== botapi_sign($s['raw'], T_SECRET) && $sig !== botsso_b64(hash_hmac('sha256', $s['raw'], T_SECRET, true)), 'botlink: eigener abgeleiteter Schlüssel (≠ botapi, ≠ Ticket)');
t(preg_match('/^[0-9a-f]{32}$/', $s['body']['n']) && abs($s['body']['ts'] - time()) < 5, 'botlink: Zeitstempel + Einmal-Nummer');
t(!str_contains($s['raw'], T_SECRET), 'kein Schlüssel im Text');
$GLOBALS['botlink_transport_saved'] = $GLOBALS['botlink_transport'];
$GLOBALS['botlink_transport'] = fn() => [0, false];
try { botlink_send(['content' => 'x']); t(false, 'Bot weg → Fehler'); } catch (BotLinkError $e) { t(str_contains($e->getMessage(), 'nicht erreichbar') && !str_contains($e->getMessage(), 'bot.example'), 'Bot nicht erreichbar: deutsche Meldung, ohne Interna'); }
$GLOBALS['botlink_transport'] = fn() => [403, json_encode(['error' => 'Signatur falsch.'])];
try { botlink_call('status'); t(false, '403 → Fehler'); } catch (BotLinkError $e) { t(str_contains($e->getMessage(), 'abgelehnt'), 'Bot lehnt ab: Hinweis auf Adresse/Schlüssel'); }
$GLOBALS['botlink_transport'] = fn() => [502, '<html>Bad Gateway</html>'];
try { botlink_call('status'); t(false, '502 → Fehler'); } catch (BotLinkError $e) { t(str_contains($e->getMessage(), 'nicht richtig') && !str_contains($e->getMessage(), '<html>'), 'kaputte Antwort: kein HTML in der Meldung'); }
putenv('GN_BOT_SSO_URL');
try { botlink_call('status'); t(false, 'nicht eingerichtet → Fehler'); } catch (BotLinkError $e) { t(str_contains($e->getMessage(), 'noch nicht'), 'nicht eingerichtet: deutsche Meldung'); }
putenv('GN_BOT_SSO_URL=https://bot.example');
$GLOBALS['botlink_transport'] = $GLOBALS['botlink_transport_saved'];

// ---------- Übernahme (nicht zerstörend, wiederholbar) ----------
set_setting('discord_guild', '111111111111111111'); set_setting('discord_channel', '500000000000000001'); set_setting('discord_bot_id', '900000000000000001');
set_setting('discord_token', 'verschluesselt-alt');
set_setting('discord_panels', json_encode([['id' => 'p1', 'channel' => '500000000000000001', 'title' => 'Rollen', 'mode' => 'toggle', 'buttons' => [['role' => '600000000000000001', 'label' => 'A']], 'message' => '1']]));
set_setting('discord_autoposts', json_encode([['id' => 'a1', 'kind' => 'images', 'provider' => 'e621', 'rating' => 'explicit', 'channel' => '500000000000000002', 'interval' => 60, 'seen' => ['k1']], ['id' => 'a2', 'kind' => 'rss', 'url' => 'https://x.example/rss', 'channel' => '500000000000000001', 'interval' => 60]]));
set_setting('discord_cmds', json_encode(['custom' => [['name' => 'hallo', 'response' => 'Hi']], 'disabled' => ['wetter']]));
set_setting('discord_welcome', json_encode(['on' => true, 'channel' => '500000000000000001', 'text' => 'Hi {user}', 'known' => ['1', '2', '3']]));
discord_scheduled_save([['id' => 's1', 'channel' => '500000000000000001', 'payload' => ['content' => 'Plan'], 'at' => time() + 3600, 'repeat' => 'none'], ['id' => 's2', 'channel' => '500000000000000099', 'payload' => ['content' => 'Fremd'], 'at' => time() + 3600, 'repeat' => 'none']]);
$exp = botlink_export();
t($exp['guild'] === '111111111111111111' && count($exp['panels']) === 1 && count($exp['autoposts']) === 2 && !isset($exp['welcome']['known']) && !str_contains(json_encode($exp), 'verschluesselt'), 'Export: alles Nötige, ohne Token und ohne Mitgliederliste');
$sent = [];
$m = botlink_migrate($L('adult'));
$bk = json_decode(setting('discord_websitebot_backup'), true);
t($m['panels'] === 1 && $m['autoposts'] === 2 && $m['scheduled'] === 1 && $m['skipped'] === ['/umfrage (Name gibt es im Bot schon)'], 'Übernahme: Ergebnis des Bots gemerkt');
t(is_array($bk) && $bk['discord_panels'] === setting('discord_panels') && !isset($bk['discord_token']) && !str_contains(json_encode($bk), 'verschluesselt'), 'Sicherung discord_websitebot_backup (ohne Token)');
t(setting('discord_panels') !== '' && setting('discord_autoposts') !== '' && setting('discord_token') === 'verschluesselt-alt', 'nicht zerstörend: alte Einstellungen bleiben');
t(array_column(discord_scheduled(), 'id') === ['s2'] && json_decode(setting('discord_scheduled_moved'), true)[0]['id'] === 's1', 'übernommene geplante Nachricht wandert in die Sicherung, die andere bleibt');
$first = setting('discord_websitebot_backup');
set_setting('discord_panels', '[]');
$m2 = botlink_migrate($L('adult'));
t(setting('discord_websitebot_backup') === $first && botlink_merged()['first'] === $m['first'], 'zweite Übernahme: Sicherung bleibt die erste');
// Not-Aus → sofort an den Bot
$sent = [];
$r = botlink_nsfw_set(false, $L('adult'));
t(setting('discord_nsfw_off') === '1' && $r['pushed'] && end($sent)['body']['a'] === 'nsfw_off', 'Not-Aus: gesetzt und sofort an den Bot gemeldet');
botlink_nsfw_set(true, $L('adult'));
t(botlink_nsfw_on(), 'wieder erlaubt');

// ---------- HTTP: alte Endpunkte harmlos, Seite, Rechte ----------
$kp = sodium_crypto_sign_keypair(); set_setting('discord_pubkey', bin2hex(sodium_crypto_sign_publickey($kp)));
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if ($p === "/nsfw.php" || $p === "/medien.php") { $_SERVER["SCRIPT_NAME"] = $p; require substr($p, 1); exit; } require "discord.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['GN_BOT_SSO_SECRET' => T_SECRET, 'GN_BOT_SSO_URL' => 'http://127.0.0.1:9']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k]['id'], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
$signed = function (array $it) use ($kp) { $b = json_encode($it); $ts = (string)time(); return [$b, ['Content-Type: application/json', 'X-Signature-Timestamp: ' . $ts, 'X-Signature-Ed25519: ' . bin2hex(sodium_crypto_sign_detached($ts . $b, sodium_crypto_sign_secretkey($kp)))]]; };
try {
    t(req('/discord.php?interactions', '', '{"type":1}', ['Content-Type: application/json'])['code'] === 401, 'Interactions ohne gültige Signatur → 401');
    [$b, $h] = $signed(['type' => 1]); $r = req('/discord.php?interactions', '', $b, $h);
    t($r['code'] === 200 && json_decode($r['body'], true) === ['type' => 1], 'Interactions: PING → PONG');
    [$b, $h] = $signed(['type' => 2, 'data' => ['name' => 'hilfe']]); $j = json_decode(req('/discord.php?interactions', '', $b, $h)['body'], true);
    t(($j['type'] ?? 0) === 4 && ($j['data']['flags'] ?? 0) === 64 && str_contains($j['data']['content'], 'zusammengelegt'), 'Interactions: Befehl → „zusammengelegt“, nur für die Person sichtbar');
    [$b, $h] = $signed(['type' => 4, 'data' => ['name' => 'nsfw']]); t(json_decode(req('/discord.php?interactions', '', $b, $h)['body'], true) === ['type' => 8, 'data' => ['choices' => []]], 'Interactions: Tag-Vorschläge leer');
    t(str_starts_with(req('/discord.php?cron=x')['body'], 'ok – zusammengelegt'), 'Cron: tut nichts');
    $ja = $login('noperm');
    $r = req('/discord.php?view=website', $ja);
    t($r['code'] === 200 && str_contains($r['body'], 'Checkliste') && str_contains($r['body'], 'Interactions Endpoint URL') && str_contains($r['body'], 'Reset Token') && str_contains($r['body'], 'einladen') && !str_contains($r['body'], 'verschluesselt'), 'Seite: deutsche Checkliste, Token nie sichtbar');
    $r = req('/discord.php', $ja, ['act' => 'nsfw_on'], $same);
    t($r['code'] === 400 && str_contains($r['body'], 'Verified 18+'), 'Not-Aus aufheben ohne Verified 18+ abgelehnt');
    $r = req('/discord.php', $ja, ['act' => 'status'], $same);
    t($r['code'] === 400 && str_contains(json_decode($r['body'], true)['error'] ?? '', 'nicht erreichbar'), 'Bot nicht erreichbar: freundliche Meldung');
    $r = req('/discord.php', $ja, ['act' => 'token_forget'], $same);
    $st = site_db()->prepare('SELECT value FROM settings WHERE ' . (db_is_mysql() ? '`key`' : 'key') . ' = ?'); $st->execute(['discord_token']); $tv = (string)$st->fetchColumn(); $st->closeCursor(); $st = null;
    t($r['code'] === 200 && $tv === '', 'alten Token löschen');
    // Galerie → Discord: 18+ nur mit Verified 18+ (der Bot prüft zusätzlich)
    $jn = $login('noage'); set_setting('nsfw_age_' . $U['noage']['id'], date('c'));
    $post = json_encode(['provider' => 'e621', 'id' => '1', 'url' => 'https://static1.e621.net/x.png', 'rating' => 'e']);
    set_setting('media_mode_' . $U['noage']['id'], 'nsfw');   // Medien: selbst mit gewähltem NSFW-Modus …
    $r = req('/medien.php', $jn, ['act' => 'discord_post', 'post' => $post, 'channel' => '500000000000000002'], $same);
    t($r['code'] === 400 && str_contains($r['body'], 'Unbekannte Aktion') && !str_contains($r['body'], 'gepostet'), 'Medien: ohne Verified 18+ nur SFW (9.4: 18+-Galerie ganz gesperrt), also auch kein NSFW-Post');
} finally {
    proc_terminate($proc);
}
echo "\n" . ($fails ? "$fails von $n FEHLGESCHLAGEN" : "Alle $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
