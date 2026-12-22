<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für ghostbot.php (öffentliche GhostBot-Seite) und den Reiter „GhostBot-Plattformen“ (inc/admin/ghostbot_tab.php, inc/modules/ghostbot.php):
 *   – Seite rendert, Plattform-Karten, keine 18+-Befehle, Menü/Seitenregister
 *   – Telegram-Erlaubt-Liste: Validierung, Speichern, Entfernen, Rechte, CSRF, Audit
 *   – botapi telegram.chat_allowed nutzt die gepflegte Liste
 *   php tools/tests/ghostbot_page_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ghostbot_page_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
const T_SECRET = 'test-secret-0123456789-abcdefghijklmnopq';
putenv('GN_BOT_SSO_SECRET=' . T_SECRET);
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/botapi.php';
require_once $root . '/inc/modules/ghostbot.php';
require_once $root . '/inc/admin/nav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
/** Einstellungs-Zwischenspeicher dieses Prozesses leeren (der Test-Server schreibt in einem anderen Prozess) */
function fresh(): void { $c = &setting_cache(); $c = null; }
$keys = fn() => array_map('strval', array_keys(ghostbot_tg_list()));
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
acc_schema();
$sdb = site_db();
foreach (['ghostbot_telegram_chats', 'ghostbot_telegram_notes', 'ghostbot_telegram_bot', 'ghostbot_discord_invite'] as $k) set_setting($k, '');

// ---------- Befehle ----------
$cmds = ghostbot_commands();
t(count($cmds) >= 30 && isset($cmds['hilfe'], $cmds['rang'], $cmds['play']), 'Befehle: Datei gelesen (' . count($cmds) . ' Befehle)');
t(!isset($cmds['bild']), 'Befehle: „bild“ (hat 🔞-Zweig) wird nicht angezeigt');
$all = json_decode((string)file_get_contents($root . '/assets/data/ghostbot-commands.json'), true);
t(is_array($all) && count($all) > count($cmds), 'Datei vorhanden und größer als die Anzeige');
t(!ghostbot_command_ok(['name' => 'x', 'description' => 'Zeigt 🔞 Bilder']) && !ghostbot_command_ok(['name' => 'x', 'description' => 'nur ab 18+'])
    && !ghostbot_command_ok(['name' => 'x', 'description' => 'NSFW Quelle']) && !ghostbot_command_ok(['name' => 'x', 'description' => 'ok', 'options' => [['name' => 'a', 'description' => 'Adult-Bild']]])
    && !ghostbot_command_ok(['name' => 'Bad Name', 'description' => 'ok']) && ghostbot_command_ok(['name' => 'wuerfel', 'description' => 'Würfeln']), 'Filter: 18+ in Name, Text oder Option → nie; harmloser Befehl → ja');
$bad = 0; foreach ($cmds as $nm => $d) if (preg_match('/🔞|18\s*\+|nsfw|adult/i', $nm . ' ' . $d)) $bad++;
t($bad === 0, 'Befehle: keiner mit 18+-Hinweis');
$g = ghostbot_command_groups(); $inG = 0; foreach ($g as [, , $it]) $inG += count($it);
t($inG === count($cmds) && isset($g['mod'], $g['info']), 'Gruppen: alle Befehle genau einmal');
t(ghostbot_commands($tmp . '/fehlt.json') === [], 'fehlende Datei → leere Liste');

// ---------- Seitenregister / Menü ----------
t(isset(PAGE_DEFAULTS['ghostbot.php']) && PAGE_DEFAULTS['ghostbot.php'][4] === 'public' && is_file($root . '/ghostbot.php'), 'Seitenregister: ghostbot.php öffentlich');
t(in_array('ghostbot.php', SITENAV_GROUPS['community'][3], true) && isset(SITENAV_SHORT['ghostbot.php']), 'Menü: unter „Community“ mit Kurztext');
t(!in_array('ghostbot', ADMIN_NAV_GROUPS['server'][2], true) && (ADMIN_NAV_PARENT['ghostbot'] ?? '') === 'dienste', 'Zentrale: GhostBot im Untermenü von „Dienste“');
t(is_file($root . '/assets/i18n/site-ghostbot.tsv') && str_contains((string)file_get_contents($root . '/assets/js/site-dict.js'), 'GhostBot-Plattformen'), 'i18n: eigene TSV gebaut');

// ---------- Erlaubt-Liste (Modul, mit Recht über HTTP weiter unten; hier ohne angemeldete Person → abgelehnt) ----------
$thrown = function (callable $f): string { try { $f(); return ''; } catch (InvalidArgumentException $e) { return $e->getMessage(); } };
t($thrown(fn() => ghostbot_tg_add('-100123', 'x', '')) !== '' && ghostbot_tg_list() === [], 'ohne Anmeldung/Recht: Hinzufügen abgelehnt, Liste unverändert');
t(ghostbot_tg_id_ok('-1001234567890') && ghostbot_tg_id_ok('42') && !ghostbot_tg_id_ok('') && !ghostbot_tg_id_ok('-') && !ghostbot_tg_id_ok('12a') && !ghostbot_tg_id_ok('1 2') && !ghostbot_tg_id_ok('--5')
    && !ghostbot_tg_id_ok(str_repeat('1', 21)) && ghostbot_tg_id_ok(str_repeat('1', 20)) && !ghostbot_tg_id_ok("12\n") && !ghostbot_tg_id_ok('1,2'), 'ID-Prüfung: ^-?\d{1,20}$ (kein Zeilenumbruch, kein Komma)');
set_setting('ghostbot_telegram_chats', '-100, x1 ,-100,42,');
t($keys() === ['-100', '42'], 'Liste lesen: ungültige/doppelte/leere Einträge fallen weg');
set_setting('ghostbot_telegram_chats', '');

// ---------- botapi nutzt die gepflegte Liste ----------
$call = function (string $a, array $d = []) { $body = json_encode($d + ['a' => $a, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]); return botapi_handle($body, botapi_sign($body, T_SECRET)); };
set_setting('botapi_nonces', '{}');
t($call('telegram.chat_allowed', ['chat_id' => -100])[1] === ['allowed' => false], 'botapi: leere Liste → false');

// ---------- HTTP ----------
$mkrole = function (array $perms) use ($sdb) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GbT' . bin2hex(random_bytes(3))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$sfx = bin2hex(random_bytes(3));
$UA = ['dm' => auth_create('gbdm' . $sfx, 'Test-Passwort-123!', $mkrole(['admin.access', 'discord.manage']), 'Dm'),
       'adm' => auth_create('gbadm' . $sfx, 'Test-Passwort-123!', $mkrole(['admin.access']), 'Adm'),
       'sys' => auth_create('gbsys' . $sfx, 'Test-Passwort-123!', $mkrole(['admin.access', 'system.manage']), 'Sys')];
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $p = basename((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH));'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' if (preg_match("/^[A-Za-z0-9_-]+\\\\.php$/", $p) && is_file($p)) { $_SERVER["SCRIPT_NAME"] = "/" . $p; require $p; exit; } return false;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($UA, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $UA[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    // öffentliche Seite
    $r = req('/ghostbot.php'); $b = $r['body'];
    t($r['code'] === 200 && str_contains($b, '<title>GhostBot · GhostNode</title>') && str_contains($b, 'id="main"'), 'ghostbot.php: Gast sieht die Seite (200)');
    t(str_contains($b, 'id="discord"') && str_contains($b, 'id="matrix"') && str_contains($b, 'id="telegram"') && substr_count($b, 'gb-card sz-') >= 6, 'Seite: Karten für Discord, Matrix, Telegram + Befehle im Raster (sz-*)');
    t(str_contains($b, 'href="' . GHOSTBOT_DISCORD_DEFAULT . '"') && str_contains($b, '@ghostbot') && str_contains($b, 'Nicht in 18+-Räumen') && str_contains($b, 'Nicht in verschlüsselten Räumen') && str_contains($b, 'nur in freigegebenen Gruppen'), 'Seite: Einladungslink, @ghostbot-Hinweise, Telegram „nur in freigegebenen Gruppen“');
    t(str_contains($b, '<code>/hilfe</code>') && str_contains($b, '<code>/rang</code>') && !str_contains($b, '<code>/bild</code>'), 'Seite: Befehle sichtbar, /bild nicht');
    $bodyText = strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $b));
    $bodyText = str_replace('Nicht in 18+-Räumen', '', $bodyText);
    t(!preg_match('/18\s*\+|nsfw|hentai|porn|erotik/i', $bodyText), 'Seite: keine 18+-Befehle/-Begriffe (außer dem Hinweis „nicht in 🔞-Räumen“)');
    t(!preg_match('#<(?:script|img|iframe|embed|object)\b[^>]*\b(?:src|data)\s*=\s*["\']?(?:https?:)?//#i', $b) && str_contains($b, 'noch nicht eingetragen'), 'Seite: keine fremden Skripte/Bilder; ohne Bot-Name der Hinweis „noch nicht eingetragen“');
    set_setting('ghostbot_telegram_bot', 'GhostNode_bot'); set_setting('ghostbot_discord_invite', 'https://discord.gg/abc123'); set_setting('matrix_host', 'matrix.site.test');
    $b = req('/ghostbot.php')['body'];
    t(str_contains($b, 'href="https://t.me/GhostNode_bot"') && str_contains($b, '@GhostNode_bot') && str_contains($b, 'href="https://discord.gg/abc123"') && str_contains($b, '@ghostbot:site.test'), 'Seite: Bot-Name, Einladung und Matrix-Konto aus den Einstellungen');
    set_setting('ghostbot_telegram_bot', '"><script>x</script>'); set_setting('ghostbot_discord_invite', 'javascript:alert(1)');
    $b = req('/ghostbot.php')['body'];
    t(!str_contains($b, '<script>x') && !str_contains($b, 'javascript:') && str_contains($b, GHOSTBOT_DISCORD_DEFAULT), 'Seite: ungültiger Bot-Name/Einladung → ignoriert bzw. Standard, kein HTML eingeschleust');
    set_setting('ghostbot_telegram_bot', ''); set_setting('ghostbot_discord_invite', '');

    // Zentrale: Rechte
    $jDm = $login('dm'); $jAdm = $login('adm'); $jSys = $login('sys');
    $r = req('/admin.php?tab=ghostbot', $jDm); $b = $r['body'];
    t($r['code'] === 200 && str_contains($b, 'Telegram – freigegebene Gruppen') && str_contains($b, 'name="action" value="ghostbot_tg_add"') && str_contains($b, 'name="_csrf"'), 'Zentrale: mit discord.manage sichtbar (Formular mit CSRF)');
    t(str_contains($b, 'Matrix') && str_contains($b, 'nur lesen'), 'Zentrale: Matrix-Karte (nur lesen)');
    foreach (['adm' => $jAdm, 'sys' => $jSys] as $k => $jar) {
        $b = req('/admin.php?tab=ghostbot', $jar)['body'];
        t(!str_contains($b, 'ghostbot_tg_add'), 'Zentrale: ohne discord.manage (' . $k . ') kein Reiter');
    }
    // Hinzufügen
    $add = fn(string $jar, string $id, string $name = 'Stammtisch', string $note = 'Test') => req('/admin.php', $jar, ['action' => 'ghostbot_tg_add', 'tab' => 'ghostbot', 'chat_id' => $id, 'name' => $name, 'note' => $note], $same);
    $add($jAdm, '-1001'); $add($jSys, '-1002');
    fresh(); t(ghostbot_tg_list() === [], 'Hinzufügen ohne Recht (admin.access / system.manage) → nichts gespeichert');
    $r = $add($jDm, '-1001234567890', 'Stammtisch', 'freigegeben von Dm');
    fresh(); t($keys() === ['-1001234567890'] && ghostbot_tg_list()['-1001234567890']['name'] === 'Stammtisch', 'Hinzufügen mit Recht → gespeichert (Name/Notiz)');
    t(setting('ghostbot_telegram_chats') === '-1001234567890', 'Einstellung ghostbot_telegram_chats = reine Komma-Liste der IDs');
    foreach (['abc', '12 34', '1,2', '', '--5', '1e5', str_repeat('9', 21)] as $badId) $add($jDm, $badId);
    fresh();
    t($keys() === ['-1001234567890'], 'Ungültige IDs (Buchstaben, Leerzeichen, Komma, leer, zu lang) → abgelehnt');
    $add($jDm, '42', "Zeile\n<b>x</b>", str_repeat('n', 500));
    fresh(); $l = ghostbot_tg_list();
    t(isset($l['42']) && !str_contains($l['42']['name'], "\n") && mb_strlen($l['42']['note']) === 200, 'Name ohne Zeilenumbruch, Notiz auf 200 Zeichen gekürzt');
    $b = req('/admin.php?tab=ghostbot', $jDm)['body'];
    t(!str_contains($b, '<b>x</b>') && str_contains($b, '&lt;b&gt;x&lt;/b&gt;'), 'Anzeige: Namen maskiert (kein HTML)');
    // botapi nutzt die Liste
    fresh(); set_setting('botapi_nonces', '{}');
    t($call('telegram.chat_allowed', ['chat_id' => -1001234567890])[1] === ['allowed' => true] && $call('telegram.chat_allowed', ['chat_id' => '42'])[1] === ['allowed' => true], 'botapi telegram.chat_allowed: gepflegte Gruppen → true');
    t($call('telegram.chat_allowed', ['chat_id' => -1002])[1] === ['allowed' => false] && $call('telegram.chat_allowed', ['chat_id' => '4'])[1] === ['allowed' => false], 'botapi: nicht freigegeben (auch Teil-ID) → false');
    // CSRF / Herkunft
    $r = req('/admin.php', $jDm, ['action' => 'ghostbot_tg_add', 'tab' => 'ghostbot', 'chat_id' => '777'], ['Origin: http://evil.example']);
    fresh(); t(!isset(ghostbot_tg_list()['777']), 'Fremde Herkunft → nichts gespeichert');
    $jar = $login('dm'); $ch = curl_init('http://127.0.0.1:' . $port . '/admin.php'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['action' => 'ghostbot_tg_add', 'tab' => 'ghostbot', 'chat_id' => '778']), CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => $same]); curl_exec($ch); curl_close($ch);
    fresh(); t(!isset(ghostbot_tg_list()['778']), 'Ohne CSRF-Token → nichts gespeichert');
    // Entfernen
    req('/admin.php', $jAdm, ['action' => 'ghostbot_tg_remove', 'tab' => 'ghostbot', 'chat_id' => '42'], $same);
    fresh(); t(isset(ghostbot_tg_list()['42']), 'Entfernen ohne Recht → bleibt');
    req('/admin.php', $jDm, ['action' => 'ghostbot_tg_remove', 'tab' => 'ghostbot', 'chat_id' => '42'], $same);
    fresh(); t(!isset(ghostbot_tg_list()['42']) && isset(ghostbot_tg_list()['-1001234567890']), 'Entfernen mit Recht → weg, andere bleibt');
    set_setting('botapi_nonces', '{}');
    t($call('telegram.chat_allowed', ['chat_id' => '42'])[1] === ['allowed' => false], 'botapi: entfernte Gruppe → false');
    // Bot-Name
    req('/admin.php', $jDm, ['action' => 'ghostbot_tg_bot', 'tab' => 'ghostbot', 'bot' => '@Mein_Bot'], $same);
    fresh(); t(setting('ghostbot_telegram_bot') === 'Mein_Bot', 'Bot-Name speichern (@ entfernt)');
    req('/admin.php', $jDm, ['action' => 'ghostbot_tg_bot', 'tab' => 'ghostbot', 'bot' => 'a/b'], $same);
    fresh(); t(setting('ghostbot_telegram_bot') === 'Mein_Bot', 'Bot-Name ungültig → unverändert');
    // Audit
    $au = $sdb->query("SELECT action FROM audit_log WHERE action LIKE 'GhostBot:%'")->fetchAll(PDO::FETCH_COLUMN);
    t(in_array('GhostBot: Telegram-Gruppe freigegeben', $au, true) && in_array('GhostBot: Telegram-Gruppe entfernt', $au, true), 'Audit: Freigabe und Entfernen protokolliert');
    // Zentrale lädt weiter
    t(req('/admin.php?tab=overview', $jDm)['code'] === 200, 'Zentrale: Übersicht lädt weiter');
} finally {
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
    rmrf($tmp);
}
echo "\n" . ($fails === 0 ? "GhostBot-Seite ($engine): alle $n Prüfungen bestanden.\n" : "GhostBot-Seite ($engine): $fails von $n Prüfungen FEHLGESCHLAGEN.\n");
exit($fails === 0 ? 0 : 1);
