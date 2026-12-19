<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 🧩 GhostExtensions (inc/modules/ghostext.php, ghostext.php, assets/js/ghostext.js, .well-known m.integrations, tools/matrix-oidc.php
 * erweiterungen). Nur Mocks: Synapse (openid/userinfo) ist eine Funktion ($GLOBALS['gx_http']), Ausschluss-Liste im Wegwerf-Ordner, kein Netz.
 * Prüft: Anmeldung nur mit OpenID-Token des EIGENEN Homeservers (fremder Server wird nie angefragt), falsches/abgelaufenes Token, Manager-Token
 * (Hash, Ablauf, Abmelden, Obergrenze), CORS nur für chat.<domain>, Herkunft der eigenen Endpunkte, 🔞-Räume (Webseite + Server-Liste, fehlende
 * Liste = gesperrt), nur eigene Dienste als Ziel, Schlüssel nie im Audit, Not-Aus/Wartung/aus, Widget-Seite, Einbetten nur aus chat.<domain>.
 *   php tools/tests/ghostext_test.php      ·   php tools/ci/my.php tools/tests/ghostext_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngx-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('GX_EXCLUDE_FILE', $tmp . '/ausschluss.json');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/oauth.php';
require_once $root . '/inc/modules/chat18.php';
require_once $root . '/inc/modules/ghostext.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db();

// ---------- Umgebung: Homeserver, Dienste (GhostPad = docs.site.test, GhostCloud = cloud.site.test), Räume
foreach (['discord_nsfw_off' => '', 'maintenance' => '0', 'matrix_host' => 'matrix.site.test', 'matrix_ext' => '0', 'matrix_server_name' => 'site.test',
    'matrix_local_url' => 'http://127.0.0.1:18130', 'matrix_web' => 'https://chat.site.test', 'matrix_ext_site' => 'https://site.test', 'site_url' => 'https://site.test'] as $k => $v) set_setting($k, $v);
oa_schema();
if (db_is_mysql()) { try { $db->exec('DELETE FROM oauth_apps'); } catch (Throwable $e) {} }
foreach (['docs' => 'docs.site.test', 'nextcloud' => 'cloud.site.test'] as $svc => $host) {
    $cid = 'gnc_' . bin2hex(random_bytes(12));
    $db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created) VALUES (0, ?, ?, ?, ?, ?, ?)')
        ->execute([$svc, $cid, '', json_encode(['https://' . $host . '/cb']), 'https://' . $host . '/', time()]);
    set_setting($svc . '_oidc_client', $cid);
}
sitenav_service_urls(true);
$R = fn(string $c) => '!' . str_repeat($c, 18) . ':site.test';
$ROOM = $R('a'); $ROOM18 = $R('b'); $ROOMX = $R('c'); $FOREIGN = '!abcdef:evil.test';
ch18_schema(); $db->exec('DELETE FROM chat18_rooms');
$db->prepare('INSERT INTO chat18_rooms (rkey, kind, name, room_id, status) VALUES (?, ?, ?, ?, ?)')->execute(['r00000001', 'room', 'x', $ROOM18, 'aktiv']);
file_put_contents(GX_EXCLUDE_FILE, json_encode(['v' => 1, 'rooms' => [$ROOMX]]));
gx_schema(); $db->exec('DELETE FROM ghostext_tokens');
$audit = fn(string $a) => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE " . $db->quote('GhostExtensions: ' . $a . '%'))->fetchColumn();
$auditText = fn() => implode("\n", $db->query("SELECT action || ' ' || detail FROM audit_log WHERE action LIKE 'GhostExtensions:%'")->fetchAll(PDO::FETCH_COLUMN));

// Synapse-Mock: nur lokale userinfo-Adresse; merkt sich jede Anfrage
$calls = [];
$GLOBALS['gx_http'] = function (string $url) use (&$calls) {
    $calls[] = $url;
    if (!str_starts_with($url, 'http://127.0.0.1:18130/_matrix/federation/v1/openid/userinfo?access_token=')) return [404, '{}'];
    $tok = rawurldecode(substr($url, strpos($url, '=') + 1));
    return match ($tok) {
        'gut' => [200, '{"sub":"@alice:site.test"}'],
        'bob' => [200, '{"sub":"@bob:site.test"}'],
        'fremd' => [200, '{"sub":"@eve:evil.test"}'],
        'kaputt' => [200, '{"nix":1}'],
        'weg' => [0, ''],
        default => [401, '{"errcode":"M_UNKNOWN_TOKEN"}'],
    };
};
$oid = fn(string $tok, string $sn = 'site.test') => json_encode(['access_token' => $tok, 'token_type' => 'Bearer', 'matrix_server_name' => $sn, 'expires_in' => 3600]);
$api = fn(string $m, string $p, array $q = [], string $b = '', array $h = []) => gx_api($m, $p, $q, $b, $h, 'https://site.test');

// ---------- aus / Not-Aus / Wartung
t($api('POST', 'register', [], $oid('gut'))[0] === 503 && $calls === [], 'aus (Standard): 503, Synapse wird nicht gefragt');
set_setting('matrix_ext', '1');
t(gx_enabled() && gx_pause_reason() === '', 'an: bereit');
set_setting('matrix_local_url', 'http://evil.test:80'); t(!gx_enabled() && gx_local_url() === '', 'lokale Adresse nur http://127.0.0.1:PORT');
set_setting('matrix_local_url', 'http://127.0.0.1:18130');
set_setting('matrix_ext_site', ''); set_setting('site_url', ''); $_SERVER['HTTP_HOST'] = 'evil.test';
t(gx_site() === '' && !gx_enabled(), 'eigene Adresse nie aus dem Host-Kopf der Anfrage');
set_setting('matrix_ext_site', 'https://site.test'); set_setting('site_url', 'https://site.test'); $_SERVER['HTTP_HOST'] = 'site.test';
set_setting('discord_nsfw_off', '1');
$r = $api('POST', 'register', [], $oid('gut')); t($r[0] === 503 && str_contains($r[2]['error'], 'Not-Aus') && $calls === [], 'Not-Aus: 503 (register)');
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '1');
t($api('GET', 'terms')[0] === 503, 'Wartung: 503');
set_setting('maintenance', '0');

// ---------- Anmeldung
$r = $api('POST', 'register', [], $oid('gut', 'evil.test'));
t($r[0] === 403 && $r[2]['errcode'] === 'M_FORBIDDEN' && $calls === [] && $audit('Anmeldung abgelehnt (fremder Homeserver)') === 1, 'fremder Homeserver: 403, KEINE Anfrage an irgendeinen Server, Audit');
t($api('POST', 'register', [], json_encode(['access_token' => 'gut']))[0] === 403 && $calls === [], 'ohne matrix_server_name: 403');
t($api('POST', 'register', [], '{kaputt')[0] === 400, 'kein JSON: 400');
t($api('POST', 'register', [], $oid("a b\"<"))[0] === 401 && $calls === [], 'Token mit fremden Zeichen: 401 ohne Anfrage');
$r = $api('POST', 'register', [], $oid('abgelaufen')); t($r[0] === 401 && $r[2]['errcode'] === 'M_UNKNOWN_TOKEN' && count($calls) === 1, 'falsches/abgelaufenes Token (Synapse 401): 401 M_UNKNOWN_TOKEN');
t($api('POST', 'register', [], $oid('kaputt'))[0] === 401, 'Antwort ohne sub: 401');
$r = $api('POST', 'register', [], $oid('fremd')); t($r[0] === 403 && $audit('Anmeldung abgelehnt (Konto nicht von diesem Server)') === 1, 'sub von fremdem Server: 403');
t($api('POST', 'register', [], $oid('weg'))[0] === 502, 'Synapse nicht erreichbar: 502');
t(count(array_filter($calls, fn($u) => !str_starts_with($u, 'http://127.0.0.1:18130/'))) === 0, 'nur der lokale Homeserver wurde je gefragt');
$r = $api('POST', '_matrix/integrations/v1/account/register', ['v' => '1.1'], $oid('gut'));
$TOK = $r[2]['scalar_token'] ?? '';
t($r[0] === 200 && preg_match('/^gx1_[0-9a-f]{64}$/', $TOK) === 1 && $r[2]['token'] === $TOK, 'Anmeldung: token + scalar_token (Spezifikationspfad mit doppeltem Präfix)');
t((int)$db->query('SELECT COUNT(*) FROM ghostext_tokens WHERE thash = ' . $db->quote($TOK))->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM ghostext_tokens WHERE thash = ' . $db->quote(hash('sha256', $TOK)))->fetchColumn() === 1, 'Token nur als SHA-256 gespeichert');
t($api('POST', 'register', [], $oid('gut'))[0] === 200, 'Element-Pfad <rest>/register');
// Bremse je IP: viele Fehlversuche → 429, ohne Synapse-Anfrage und ohne weiteren Audit-Eintrag; Website-Login-Sperre unberührt
$db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([gx_fail_key()]);
for ($i = 0; $i < GX_FAIL_MAX; $i++) $api('POST', 'register', [], $oid('falsch'));
$c0 = count($calls); $a0 = $audit('Anmeldung abgelehnt');
$r = $api('POST', 'register', [], $oid('gut', 'evil.test'));
t($r[0] === 429 && $r[2]['errcode'] === 'M_LIMIT_EXCEEDED' && count($calls) === $c0 && $audit('Anmeldung abgelehnt') === $a0, 'Bremse: nach ' . GX_FAIL_MAX . ' Fehlversuchen 429, keine Anfrage, kein Audit');
t($api('POST', 'register', [], $oid('gut'))[0] === 429, 'Bremse gilt auch für gültige Tokens derselben IP (bis das Fenster abläuft)');
t(!gx_throttled(time() + GX_FAIL_WINDOW + 1) && auth_locked_seconds() === 0, 'Bremse endet nach dem Fenster; Login-Sperre der Webseite unberührt');
$db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([gx_fail_key()]);
t($api('POST', 'register', [], $oid('gut'))[0] === 200, 'nach Ablauf wieder frei');

// ---------- account / logout / terms / CORS
$r = $api('GET', 'account', ['scalar_token' => $TOK]); t($r[0] === 200 && $r[2] === ['user_id' => '@alice:site.test'], 'account mit ?scalar_token');
t($api('GET', 'account', [], '', ['authorization' => 'Bearer ' . $TOK])[2]['user_id'] === '@alice:site.test', 'account mit Authorization: Bearer');
t($api('GET', 'account', ['access_token' => 'gx1_' . str_repeat('0', 64)])[0] === 401 && $api('GET', 'account')[0] === 401 && $api('GET', 'account', ['scalar_token' => 'x'])[0] === 401, 'unbekanntes/fehlendes Token: 401');
t(gx_token_user($TOK, time() + GX_TTL + 5) === null && gx_token_user($TOK) !== null, 'Token läuft nach 1 h ab');
$T2 = gx_token_issue('@alice:site.test'); t($api('POST', 'account/logout', [], '', ['authorization' => 'Bearer ' . $T2])[0] === 200 && gx_token_user($T2) === null, 'Abmelden löscht das Token');
$r = $api('GET', 'terms'); t($r[0] === 200 && json_encode($r[2]) === '{"policies":{}}', 'terms: keine zusätzlichen Bedingungen');
t($api('POST', 'terms', [], '{"user_accepts":[]}')[0] === 200, 'terms POST');
$r = $api('GET', 'account', ['scalar_token' => $TOK], '', ['origin' => 'https://chat.site.test']); t(($r[1]['Access-Control-Allow-Origin'] ?? '') === 'https://chat.site.test', 'CORS für chat.<domain>');
$r = $api('GET', 'account', ['scalar_token' => $TOK], '', ['origin' => 'https://evil.test']); t(!isset($r[1]['Access-Control-Allow-Origin']), 'kein CORS für fremde Seiten');
$r = $api('OPTIONS', 'register', [], '', ['origin' => 'https://chat.site.test']); t($r[0] === 204 && str_contains($r[1]['Access-Control-Allow-Headers'] ?? '', 'Authorization'), 'Preflight 204');
t($api('GET', 'irgendwas')[0] === 404 && $api('GET', 'register')[0] === 405, 'unbekannter Pfad 404, falsche Methode 405');
for ($i = 0; $i < GX_TOKENS_MAX + 5; $i++) gx_token_issue('@bob:site.test', time() + $i);
t((int)$db->query("SELECT COUNT(*) FROM ghostext_tokens WHERE mxid = '@bob:site.test'")->fetchColumn() === GX_TOKENS_MAX, 'höchstens ' . GX_TOKENS_MAX . ' Tokens je Konto');
$db->prepare('INSERT INTO ghostext_tokens (thash, mxid, created, expires) VALUES (?, ?, ?, ?)')->execute([hash('sha256', 'gx1_' . str_repeat('a', 64)), '@x:site.test', 1, 2]);
gx_token_issue('@carol:site.test'); t((int)$db->query('SELECT COUNT(*) FROM ghostext_tokens WHERE expires < 100')->fetchColumn() === 0, 'abgelaufene Tokens werden aufgeräumt');

// ---------- Räume: 🔞 + fremd + Liste fehlt
$H = ['authorization' => 'Bearer ' . $TOK];
$r = $api('GET', 'gx/info', ['room_id' => $ROOM], '', $H);
t($r[0] === 200 && $r[2]['room_ok'] === true && count($r[2]['kinds']) === 2 && $r[2]['kinds'][0]['host'] === 'docs.site.test' && $r[2]['widget_base'] === 'https://site.test/ghostext.php?v=w', 'gx/info: normaler Raum, GhostPad + GhostCloud');
t($api('GET', 'gx/info', ['room_id' => $ROOM18], '', $H)[2]['room_ok'] === false, '🔞-Raum der Webseite: keine Erweiterungen');
t($api('GET', 'gx/info', ['room_id' => $ROOMX], '', $H)[2]['room_ok'] === false, '🔞-Raum aus der Ausschluss-Liste des Servers: keine Erweiterungen');
t($api('GET', 'gx/info', ['room_id' => $FOREIGN], '', $H)[2]['room_ok'] === false && $api('GET', 'gx/info', ['room_id' => 'kein'], '', $H)[2]['room_ok'] === false, 'fremder Server / ungültige ID: nein');
t(gx_room_reason('!' . str_repeat('A', 43)) === '', 'Raum-ID ohne Server-Teil (Raumversion 12) erlaubt');
rename(GX_EXCLUDE_FILE, GX_EXCLUDE_FILE . '.x'); t(str_contains($api('GET', 'gx/info', ['room_id' => $ROOM], '', $H)[2]['room_why'], 'Schutzliste'), 'Ausschluss-Liste fehlt → gesperrt (fail closed)');
file_put_contents(GX_EXCLUDE_FILE, '{kaputt'); t(gx_room_reason($ROOM) !== '', 'Ausschluss-Liste kaputt → gesperrt');
rename(GX_EXCLUDE_FILE . '.x', GX_EXCLUDE_FILE);

// ---------- Widgets
$PAD = 'https://docs.site.test/pad/#/2/pad/edit/GEHEIMERSCHLUESSEL123/';
$r = $api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'pad', 'url' => $PAD, 'title' => 'Plan <b>2027</b>']), $H + ['origin' => 'https://site.test']);
$w = $r[2]['widget'] ?? [];
t($r[0] === 200 && preg_match('/^gx_[0-9a-f]{16}$/', $w['widget_id'] ?? '') === 1 && $w['type'] === 'm.custom' && str_starts_with($w['name'], '📝 Plan') && !str_contains($w['name'] . json_encode($w['data']), '<'), 'GhostPad-Widget gebaut, Titel ohne < >');
[$base, $frag] = explode('#', $w['url'] ?? '#', 2); parse_str($frag, $fp);
t(str_starts_with($base, 'https://site.test/ghostext.php?v=w&k=pad&room=$matrix_room_id&theme=$theme') && gx_b64u_dec($fp['u'] ?? '') === $PAD && !str_contains($base, 'GEHEIM'),
    'Link (mit Schlüssel) nur im „#“-Teil der Widget-Adresse; $matrix_room_id/$theme bleiben Vorlagen');
t(!str_contains($auditText(), 'GEHEIM') && !str_contains($auditText(), 'docs.site.test/pad') && $audit('Widget angelegt') === 1, 'Audit ohne Link/Schlüssel');
$r = $api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'cloud', 'url' => 'https://cloud.site.test/s/AbCdEf123456']), $H);
t($r[0] === 200 && $r[2]['widget']['data']['gx'] === 'cloud', 'GhostCloud-Freigabe-Widget');
t($api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'cloud', 'url' => 'https://cloud.site.test/apps/files/?dir=/Team']), $H)[0] === 200, 'GhostCloud-Ordner-Widget');
foreach (['https://evil.test/pad/#/2/pad/edit/x/' => 'fremde Seite', 'https://docs.site.test.evil.test/pad/#/2/x' => 'ähnliche Domain', 'http://docs.site.test/pad/#/2/x' => 'ohne https',
    'https://docs.site.test/pad/' => 'ohne Schlüssel', 'https://docs.site.test/../admin/#/2/x' => 'Pfad mit ..', 'https://u:p@docs.site.test/pad/#/2/x' => 'mit Zugangsdaten',
    'javascript:alert(1)' => 'javascript:', 'https://docs.site.test/pad/#/2/<script>' => 'spitze Klammern'] as $u => $why) {
    t($api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'pad', 'url' => $u]), $H)[0] === 400, 'abgelehnt: ' . $why);
}
t($api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'cloud', 'url' => 'https://cloud.site.test/settings/admin']), $H)[0] === 400, 'GhostCloud: nur Freigabe-/Ordner-Pfade');
t($api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'link', 'url' => 'https://site.test/']), $H)[0] === 400, 'unbekannte Art (Etappe 2) abgelehnt');
$r = $api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM18, 'kind' => 'pad', 'url' => $PAD]), $H);
t($r[0] === 403 && $audit('Widget abgelehnt') === 1 && !str_contains($auditText(), $ROOM18) && str_contains($auditText(), '(geschützter Raum)'), '🔞-Raum: 403, Audit mit maskierter Raum-ID');
t($api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOMX, 'kind' => 'cloud', 'url' => 'https://cloud.site.test/s/AbCdEf123456']), $H)[0] === 403, '🔞-Raum (Server-Liste): 403');
t($api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'pad', 'url' => $PAD]), $H + ['origin' => 'https://evil.test'])[0] === 403, 'eigener Endpunkt mit fremder Herkunft: 403');
t($api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'pad', 'url' => $PAD]))[0] === 401, 'ohne Token: 401');
t($api('POST', 'gx/removed', [], json_encode(['room_id' => $ROOM, 'widget_id' => 'gx_0123456789abcdef']), $H)[0] === 200 && $audit('Widget entfernt') === 1, 'Entfernen wird protokolliert');
t($api('POST', 'gx/removed', [], json_encode(['room_id' => $ROOM, 'widget_id' => '<x>']), $H)[0] === 400, 'Entfernen: ungültige Widget-ID');
set_setting('discord_nsfw_off', '1');
t($api('POST', 'gx/widget', [], json_encode(['room_id' => $ROOM, 'kind' => 'pad', 'url' => $PAD]), $H)[0] === 503 && gx_widget_page_reason('pad', $ROOM) !== '', 'Not-Aus: keine Widgets, Widget-Seite pausiert');
set_setting('discord_nsfw_off', '');
t(gx_widget_page_reason('pad', $ROOM) === '' && gx_widget_page_reason('pad', $ROOM18) !== '' && gx_widget_page_reason('pad', '$matrix_room_id') !== '' && gx_widget_page_reason('x', $ROOM) !== '', 'Widget-Seite: nur normale Räume, bekannte Art');
t(empty(GX_ADULT_ALLOWED), 'Etappe 1: keine Art für 🔞-Räume freigegeben');

// ---------- .well-known, Seite, Skript, Rewrite, Werkzeug
$wk = mx_wellknown('client'); t(($wk['m.integrations']['managers'][0] ?? null) === ['api_url' => 'https://site.test/_matrix/integrations/v1', 'ui_url' => 'https://site.test/ghostext.php'], '.well-known/matrix/client: m.integrations (MSC1957)');
set_setting('matrix_ext', '0'); t(!isset(mx_wellknown('client')['m.integrations']), '.well-known: ohne GhostExtensions kein m.integrations');
set_setting('matrix_ext', '1');
$page = (string)file_get_contents($root . '/ghostext.php'); $js = (string)file_get_contents($root . '/assets/js/ghostext.js');
t(str_contains($page, "header_remove('X-Frame-Options')") && substr_count($page, 'frame-ancestors $fa') === 2 && str_contains($page, "script-src 'self'") && !preg_match('/<script>(?!\s*<\/script>)/', $page) && str_contains($page, 'data-no-sitenav'),
    'ghostext.php: Einbetten nur aus chat.<domain>, strenge CSP, keine Inline-Skripte, ohne Menü');
t(in_array('ghostext.php', PAGE_IGNORE, true) && in_array('ghostext.php', SITENAV_SKIP, true), 'nicht im Seitenregister, ohne Menü/Tip-Leiste');
t(str_contains($js, 'ev.origin !== chat || ev.source !== window.parent') && str_contains($js, 'window.parent.postMessage(m, chat)') && str_contains($js, "credentials: 'omit'") && str_contains($js, 'history.replaceState')
    && str_contains($js, "'can_send_event'") && str_contains($js, "url.hostname !== host"), 'ghostext.js: postMessage nur mit chat.<domain>, Rechte-Vorprüfung, Token aus der Adresszeile, Ziel-Host geprüft');
t(str_contains((string)file_get_contents($root . '/.htaccess'), 'RewriteRule ^_matrix/integrations/v1(?:/(.*))?$ ghostext.php?api=$1 [L,QSA]'), '.htaccess: /_matrix/integrations/v1/* → ghostext.php');
t(str_contains($page, "str_starts_with(\$ru, '/_matrix/integrations/v1')"), 'Pfad kommt aus der echten Adresse (kein Umbiegen über ?api=)');
$tool = (string)file_get_contents($root . '/tools/matrix-oidc.php');
t(str_contains($tool, "\$cmd === 'erweiterungen'") && str_contains($tool, "set_setting('matrix_ext', \$an)") && str_contains($tool, '#^http://127\\.0\\.0\\.1:[1-9][0-9]{1,4}$#'), 'Werkzeug: erweiterungen --an=0|1 (lokale Adresse nur 127.0.0.1)');
t(!preg_match('/nsfw|daten18|regeln18|ghoststrip|darkroom/i', (string)file_get_contents($root . '/docs/ghostextensions-plan.md')), 'Plan (öffentlich): keine 18+-Seiten oder -Dienste genannt');

$db->exec('DELETE FROM ghostext_tokens');
@unlink(GX_EXCLUDE_FILE);
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen\n" : "\n✔ $n Tests bestanden\n");
exit($fails ? 1 : 0);
