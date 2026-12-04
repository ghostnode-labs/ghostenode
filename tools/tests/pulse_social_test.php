<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Nexus Pulse wahlweise über die GhostNode Social API – nachgebildeter Dienst, kein Netz, keine echten Konten.  php tools/tests/pulse_social_test.php */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnps-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nexuspulse.php';
require __DIR__ . '/../../inc/modules/socialapi.php';
require __DIR__ . '/../../inc/modules/botlink.php';
require __DIR__ . '/../../inc/modules/nexusacct.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function wipe(): void { foreach (glob(DATA_DIR . '/cache/pulse_*') ?: [] as $f) @unlink($f); }
putenv('REDDIT_CLIENT_ID'); putenv('REDDIT_CLIENT_SECRET'); putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY'); putenv('GN_SOCIALAPI_OWNER_KEY');
$calls = [];
$reply = [200, ['ok' => true, 'items' => []]];
$GLOBALS['__sa_transport'] = function (string $url, array $headers, ?string $body) use (&$calls, &$reply) { $calls[] = [$url, $headers, $body]; return [$reply[0], json_encode($reply[1])]; };

// ---- nicht eingerichtet: nichts wird aufgerufen, alles wie bisher
putenv('GN_SOCIALAPI_ENV=' . $tmp . '/gibtsnicht.env');
t(!sa_ready() && sa_call('/v1/providers') === [0, []] && $calls === [], 'ohne Einrichtung: nicht bereit, kein Aufruf');
t(np_social_feed(['key' => 'vrchat', 'name' => 'VRChat', 'adult' => false, 'enabled' => true], 'new') === null, 'Pulse: ohne Einrichtung → bisheriger Weg');
t(sa_panic(true) === false && $calls === [], 'Not-Aus ohne Einrichtung: kein Aufruf');

// ---- Datei des Root-Scripts lesen (wird gelesen, nie ausgeführt); nur der eigene Server ist als Adresse erlaubt
$W = str_repeat('w', 64); $O = str_repeat('o', 64);
$env = $tmp . '/socialapi-web.env';
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\nBOESE=\$(touch $tmp/evil)\n");
putenv('GN_SOCIALAPI_ENV=' . $env);
$c = sa_cfg(true);
t($c === ['url' => 'http://127.0.0.1:18094', 'key' => $W, 'owner' => $O] && sa_ready() && !file_exists($tmp . '/evil'), 'Einstellungen aus der Datei gelesen, nichts ausgeführt');
file_put_contents($env, "GN_SOCIALAPI_URL='https://boese.example.org'\nGN_SOCIALAPI_KEY='$W'\n");
t(sa_cfg(true)['url'] === '' && !sa_ready() && sa_call('/v1/providers') === [0, []], 'fremde Adresse wird nie benutzt (Schlüssel bleibt auf dem Server)');
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='kurz'\n");
t(!sa_ready(), 'zu kurzer Schlüssel gilt als nicht eingerichtet');
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");
sa_cfg(true);

// ---- Aufruf: normaler Schlüssel; Besitzerin-Schlüssel nur für Superuser
$calls = [];
[$code, $j] = sa_call('/v1/providers');
t($code === 200 && $calls[0][0] === 'http://127.0.0.1:18094/v1/providers' && in_array('Authorization: Bearer ' . $W, $calls[0][1], true), 'Aufruf mit dem Schlüssel der Webseite');
$GLOBALS['__sa_superuser'] = false; $calls = [];
t(sa_call('/v1/reddit/feed/vrchat', [], ['owner' => true]) === [0, []] && $calls === [], 'Besitzerin-Schlüssel: ohne Superuser kein Aufruf');
$GLOBALS['__sa_superuser'] = true;
sa_call('/v1/reddit/feed/vrchat', [], ['owner' => true]);
t(count($calls) === 1 && in_array('Authorization: Bearer ' . $O, $calls[0][1], true), 'Besitzerin-Schlüssel: nur in einer Superuser-Sitzung');
$calls = [];
t(sa_call('/v2/x') === [0, []] && sa_call('/v1/../etc') === [0, []] && sa_call("/v1/a\nb") === [0, []] && $calls === [], 'nur Wege unter /v1/ mit erlaubten Zeichen');

// ---- Pulse über den Dienst: Umsetzung ins Pulse-Format
$post = fn(string $id, array $x = []) => $x + ['provider' => 'reddit', 'id' => $id, 'url' => 'https://www.reddit.com/r/VRChat/comments/' . $id . '/t/', 'author' => ['handle' => 'anna'], 'title' => 'Titel ' . $id,
    'description' => 'Text <b>roh</b>', 'media' => [['type' => 'image', 'url' => 'https://i.redd.it/' . $id . '.png', 'preview' => '']], 'statistics' => ['likes' => 3, 'comments' => 1], 'nsfw' => false, 'created_at' => '2026-12-01T10:00:00.000Z'];
$reply = [200, ['ok' => true, 'items' => [
    $post('abc123'), $post('vid001', ['media' => [['type' => 'video', 'url' => 'https://v.redd.it/x.mp4', 'preview' => 'https://preview.redd.it/v.jpg']]]),
    $post('nsfw01', ['nsfw' => true]), $post('BÖSE'), $post('evil01', ['url' => 'https://evil.example/r/VRChat/comments/evil01/']), $post('http01', ['media' => [['type' => 'image', 'url' => 'http://unsicher.example/x.png', 'preview' => '']]]), 'kein-feld']]];
wipe(); $calls = [];
$E = ['key' => 'vrchat', 'name' => 'VRChat', 'adult' => false, 'enabled' => true];
$o = np_social_feed($E, 'hot');
t(is_array($o) && array_column($o, 'id') === ['reddit:t3_abc123', 'reddit:t3_vid001', 'reddit:t3_http01'], 'gültige Beiträge übernommen; 18+, fremde Links und kaputte Einträge verworfen');
t($calls[0][0] === 'http://127.0.0.1:18094/v1/reddit/feed/VRChat?sort=hot&limit=30' && in_array('Authorization: Bearer ' . $W, $calls[0][1], true), 'Abruf ohne adult, mit dem normalen Schlüssel (nie dem der Besitzerin)');
t($o[0] === ['id' => 'reddit:t3_abc123', 'src' => 'reddit', 'kind' => 'reddit', 'title' => 'Titel abc123', 'url' => 'https://www.reddit.com/r/VRChat/comments/abc123/t/', 'author' => 'anna', 'ts' => strtotime('2026-12-01 10:00:00 UTC'),
    'text' => 'Text <b>roh</b>', 'img' => 'https://i.redd.it/abc123.png', 'comments' => 0, 'nsfw' => false], 'gleiches Format wie bisher (id, src, kind, title, url, author, ts, text, img, comments, nsfw)');
t($o[1]['img'] === 'https://preview.redd.it/v.jpg' && $o[2]['img'] === '', 'Video → Vorschaubild; unsichere Bildadresse verworfen');
np_social_feed($E, 'hot');
t(count($calls) === 1, 'zweiter Abruf aus dem 10-Minuten-Speicher der Webseite');
$f = np_feed('vrchat', 'hot');
t(count($f) === 3 && $f[0]['sub'] === 'VRChat' && count($calls) === 1, 'np_feed nutzt den Dienst und ergänzt das Subreddit');
$rss = np_rss_xml($E, $f, 'https://example.org/nexuspulse.php?rss=vrchat');
t(substr_count($rss, '<item>') === 3 && strpos($rss, 'Text &lt;b&gt;roh&lt;/b&gt;') !== false, 'RSS-Ausgang bleibt escaped');

// ---- 18+-Subreddit: adult=1 nur dort; die Freigabe der Person prüft weiter der Aufrufer
wipe(); $calls = [];
$A = ['key' => 'vrchaterp', 'name' => 'VRchatERP', 'adult' => true, 'enabled' => true];
$o = np_social_feed($A, 'new');
t(strpos($calls[0][0], '/v1/reddit/feed/VRchatERP?sort=new&limit=30&adult=1') !== false && count($o) === 4 && $o[0]['src'] === 'erp', '18+-Subreddit: adult=1, Quelle „erp“');
t(is_file(DATA_DIR . '/cache/pulse_vrchaterp_a_social_new.json') && !is_file(DATA_DIR . '/cache/pulse_vrchaterp_social_new.json'), '18+ und jugendfrei getrennt gespeichert');

// ---- Dienst sagt nein (Grauzone nur Besitzerin, Not-Aus, Fehler) → bisheriger Weg, nichts wird gemerkt
foreach ([[403, ['ok' => false, 'error' => ['code' => 'grauzone_only']]], [403, ['ok' => false, 'error' => ['code' => 'adult_paused']]], [503, ['ok' => false]], [0, []], [200, ['ok' => true]], [200, ['ok' => false, 'items' => []]]] as $i => $rp) {
    wipe(); $reply = $rp; $calls = [];
    $r = np_social_feed($E, 'new');
    t($r === null && !is_file(DATA_DIR . '/cache/pulse_vrchat_social_new.json'), 'Antwort ' . $rp[0] . '/' . ($rp[1]['error']['code'] ?? ($i > 3 ? 'unvollständig' : '-')) . ' → null, nichts gespeichert');
}
t(np_social_feed($E, 'new') === null && count($calls) === 1, 'nach einem Fehlschlag eine Minute lang kein neuer Versuch');
wipe(); $reply = [403, ['ok' => false, 'error' => ['code' => 'grauzone_only']]];
putenv('https_proxy=http://127.0.0.1:9'); putenv('HTTPS_PROXY=http://127.0.0.1:9');   // der bisherige Weg darf im Test das Netz nicht erreichen (Port 9 lokal: sofort abgelehnt)
$err = ''; try { np_feed('vrchat', 'new'); } catch (Throwable $e) { $err = $e->getMessage(); }
t(strpos($err, 'Open RSS') === 0, 'np_feed fällt auf den bisherigen Weg zurück (hier: Open RSS, im Test ohne Netz → dessen Meldung)');

// ---- abschaltbar über die Einstellung
wipe(); $reply = [200, ['ok' => true, 'items' => [$post('abc123')]]]; $calls = [];
set_setting('np_socialapi', '0');
t(np_social_feed($E, 'new') === null && $calls === [], 'Einstellung np_socialapi=0: Dienst wird nicht gefragt');
set_setting('np_socialapi', '1');
t(count((array)np_social_feed($E, 'new')) === 1, 'Einstellung np_socialapi=1: Dienst wird genutzt');

// ---- Not-Aus der Webseite wird an den Dienst gemeldet (zusätzlich zum Bot)
$calls = []; $reply = [200, ['ok' => true, 'adult' => false]];
$GLOBALS['botlink_transport'] = fn($u, $b, $h) => [200, '{"ok":true}'];
botlink_nsfw_set(false, ['id' => 1, 'username' => 'test']);
$pc = array_values(array_filter($calls, fn($c) => strpos($c[0], '/v1/admin/panic') !== false));
t(count($pc) === 1 && $pc[0][2] === '{"on":true}' && setting('discord_nsfw_off', '') === '1', 'Not-Aus: Dienst bekommt {"on":true}');
$calls = []; botlink_nsfw_set(true, ['id' => 1, 'username' => 'test']);
$pc = array_values(array_filter($calls, fn($c) => strpos($c[0], '/v1/admin/panic') !== false));
t(count($pc) === 1 && $pc[0][2] === '{"on":false}' && in_array('Authorization: Bearer ' . $W, $pc[0][1], true), 'Aufheben: {"on":false}, mit dem normalen Schlüssel');
$reply = [0, []]; $ok = true; try { botlink_nsfw_set(false, ['id' => 1, 'username' => 'test']); } catch (Throwable $e) { $ok = false; }
t($ok && setting('discord_nsfw_off', '') === '1', 'Dienst nicht erreichbar: der Not-Aus der Webseite greift trotzdem');
botlink_nsfw_set(true, ['id' => 1, 'username' => 'test']);


// ---- Besitzerin (Grauzone): eigener Schlüssel + eigener Speicher, nie für andere
$GLOBALS['__sa_superuser'] = false;   // Sitzungsprüfung bleibt aus: der Besitzerin-Weg hier läuft nur über das vom Server geprüfte Kennzeichen
wipe(); $calls = []; $reply = [200, ['ok' => true, 'items' => [$post('own001')]]];
$o = np_social_feed($E, 'new', true);
t(is_array($o) && $o[0]['id'] === 'reddit:t3_own001' && in_array('Authorization: Bearer ' . $O, $calls[0][1], true), 'Besitzerin: Besitzerin-Schlüssel (ohne Superuser-Sitzung, da vom Server geprüft)');
t(is_file(DATA_DIR . '/cache/pulse_vrchat_social_new_owner.json') && !is_file(DATA_DIR . '/cache/pulse_vrchat_social_new.json'), 'Besitzerin: eigener Zwischenspeicher (_owner), nichts im gemeinsamen');
$reply = [200, ['ok' => true, 'items' => [$post('pub001')]]]; $calls = [];
$o = np_social_feed($E, 'new');
t($o[0]['id'] === 'reddit:t3_pub001' && in_array('Authorization: Bearer ' . $W, $calls[0][1], true), 'Nicht-Besitzerin: normaler Schlüssel, bekommt nie Besitzerin-Daten aus dem Speicher');
$calls = []; $o = np_feed('vrchat', 'new', true);
t(count($calls) === 0 && $o[0]['id'] === 'reddit:t3_own001', 'np_feed(owner): Besitzerin-Zwischenspeicher');
$calls = []; $o = np_feed('vrchat', 'new', false);
t($o[0]['id'] === 'reddit:t3_pub001', 'np_feed(ohne owner): gemeinsamer Zwischenspeicher');
t(sa_call('/v1/reddit/feed/x', [], ['owner' => true]) === [0, []], 'ohne owner_verified und ohne Superuser: kein Besitzerin-Aufruf');
// Besitzerin-Weg fällt bei Fehler auf den normalen Weg zurück
wipe(); $reply = [403, ['ok' => false]];
$err = ''; try { np_feed('vrchat', 'new', true); } catch (Throwable $e2) { $err = $e2->getMessage(); }
t(strpos($err, 'Reddit gerade nicht erreichbar – für alle braucht es einen offiziellen Reddit-Zugang') === 0, 'Besitzerin: klare deutsche Fehlermeldung statt nur Open-RSS-Hinweis');
$err = ''; try { np_feed('vrchat', 'new', false); } catch (Throwable $e2) { $err = $e2->getMessage(); }
t(strpos($err, 'Open RSS') === 0, 'andere: Meldung wie bisher');
// Besitzerin ↔ Nexus-Konto (App): verbundenes VRChat-Konto gehört dem Webseiten-Benutzer, der die Besitzerin ist
$db = site_db(); $tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PS' . $tag]); $role = (int)$db->lastInsertId();
$other = auth_create('pso' . $tag, 'Test-Passwort-123!', $role, 'Other');
$ownerAcc = auth_account();
if (!$ownerAcc) { $ownerAcc = ['id' => auth_create('psa' . $tag, 'Test-Passwort-123!', 1, 'Owner')]; }
$vO = 'usr_' . substr(md5('o' . $tag), 0, 8) . '-1111-2222-3333-444444444444'; $vX = 'usr_' . substr(md5('x' . $tag), 0, 8) . '-1111-2222-3333-444444444444';
foreach ([[(int)$ownerAcc['id'], $vO], [$other, $vX]] as [$u, $v]) {
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$u]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$u, $v, 'VR', '', time()]);
}
t(np_owner_account(['vrc_id' => $vO]) === true && np_owner_account(['vrc_id' => strtoupper($vO)]) === true, 'App: Nexus-Konto des Besitzerin-VRChat-Kontos → Besitzerin');
t(np_owner_account(['vrc_id' => $vX]) === false && np_owner_account(['vrc_id' => 'usr_unbekannt']) === false && np_owner_account([]) === false && np_owner_account(['owner' => true]) === false, 'App: anderes/unbekanntes Konto und Client-Kennzeichen → keine Besitzerin');
t(np_owner_uid((int)$ownerAcc['id']) === true && np_owner_uid($other) === false && np_owner_uid(0) === false, 'Webseite: nur der Besitzer-Benutzer');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . "\n";
exit($fails ? 1 : 0);
