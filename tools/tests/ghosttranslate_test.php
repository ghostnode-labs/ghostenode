<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostTranslate: Migration 36 und Rechte, Server-Umgebung, Anbieter (LibreTranslate, DeepL zentral, eigener Schlüssel), Kostenbremse
 * (auch mit gleichzeitigen Prozessen), Zwischenspeicher, keine Texte/Schlüssel in DB oder Protokoll, Zentrale, Löschung. Alle Anbieter sind
 * Attrappen (kein Netz).   php tools/tests/ghosttranslate_test.php   ·   php tools/ci/my.php tools/tests/ghosttranslate_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$worker = in_array($argv[1] ?? '', ['worker', 'words'], true);
$tmp = $worker ? $argv[2] : sys_get_temp_dir() . '/gngt-' . bin2hex(random_bytes(4));
if (!$worker) mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/ghosttranslate.php';

if (($argv[1] ?? '') === 'worker') {   // eigener Prozess: versucht oft, je 100 Zeichen aus demselben Topf zu buchen
    while (microtime(true) < (float)$argv[3]) usleep(1000);
    $ok = 0;
    for ($i = 0; $i < 25; $i++) if (gt_take('all', 'rennen', 100, 3000)) $ok++;
    echo $ok;
    exit;
}

if (($argv[1] ?? '') === 'words') {   // eigener Prozess: speichert gleichzeitig Begriffe
    while (microtime(true) < (float)$argv[3]) usleep(1000);
    for ($i = 0; $i < 10; $i++) try { gt_word_save((int)$argv[4], ['term' => 'neu' . getmypid() . 'x' . $i, 'mode' => 'nie']); } catch (GtError $e) {}
    exit;
}

require $root . '/inc/admin/ghosttranslate_tab.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp . '/data'); ob_start();
$log = $tmp . '/php.log'; ini_set('error_log', $log); ini_set('log_errors', '1');
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $d . '/' . $f; is_dir($p) && !is_link($p) ? rmrf($p) : @unlink($p); } @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'Fehler'; } }

// ---- Attrappe für beide Anbieter
$NET = ['log' => [], 'code' => 200, 'down' => false, 'timeout' => false, 'raw' => null, 'only' => '', 'mangle' => null];
$GLOBALS['__tr_http'] = function (string $url, array $headers, string $body) use (&$NET): array {
    $NET['log'][] = [$url, $headers, $body];
    $who = str_contains($url, '127.0.0.1') ? 'libre' : 'deepl';
    if ($NET['only'] !== '' && $NET['only'] !== $who) {   // Störung nur bei einem Anbieter
        $j = json_decode($body, true) ?: [];
        return $who === 'libre' ? [200, json_encode(['translatedText' => $NET['mangle'] ? $NET['mangle']($j['q']) : 'LT(' . $j['q'] . ')'])]
            : [200, json_encode(['translations' => [['text' => $NET['mangle'] ? $NET['mangle']($j['text'][0]) : 'DL(' . $j['text'][0] . ')', 'detected_source_language' => 'DE']]])];
    }
    if ($NET['down']) return [0, false, 'Verbindung abgelehnt', false];
    if ($NET['timeout']) return [0, false, 'keine Antwort', true, $NET['timeout'] === 'reset' ? 56 : 28];
    if ($NET['raw'] !== null) return [200, $NET['raw']];
    if ($NET['code'] !== 200) return [$NET['code'], json_encode(['message' => 'nein', 'error' => 'nein'])];
    $j = json_decode($body, true) ?: [];
    if (str_ends_with($url, '/v2/usage')) return [200, '{"character_count":123,"character_limit":500000}'];
    if ($NET['mangle'] && !str_ends_with($url, '/v2/usage')) {
        $out = $NET['mangle']($j['q'] ?? $j['text'][0]);
        return [200, json_encode(isset($j['q']) ? ['translatedText' => $out] : ['translations' => [['text' => $out]]])];
    }
    if (str_ends_with($url, '/v2/translate')) return [200, json_encode(['translations' => [['text' => 'DL(' . $j['text'][0] . ')', 'detected_source_language' => 'DE']]])];
    return [200, json_encode(['translatedText' => 'LT(' . $j['q'] . ')', 'detectedLanguage' => ['language' => 'de', 'confidence' => 90]])];
};
$DK = 'central-0000-1111-2222-333344445555'; $OK = 'own-aaaa-bbbb-cccc-ddddeeeeffff:fx';
$envBoth = ['GN_LIBRETRANSLATE_URL' => 'http://127.0.0.1:5000', 'GN_DEEPL_KEY' => $DK];
$GLOBALS['__gt_env'] = [];

$db = site_db();
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 36 && !array_diff(['gt_usage', 'gt_cache'], db_tables($db)), 'Migration 36 (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');
$seed = $db->query("SELECT r.name, r.kind FROM role_permissions p JOIN roles r ON r.id = p.role_id WHERE p.permission = 'ghosttranslate.use'")->fetchAll(PDO::FETCH_ASSOC);
t(in_array('Mitglied', array_column($seed, 'name'), true) && !array_filter($seed, fn($r) => $r['kind'] !== 'normal'), 'ghosttranslate.use: Mitglieder an, nur normale Rollen (nie Gast)');
t(!in_array('ghosttranslate.use', roles_guest_permissions(true), true) && isset(PERMISSIONS['ghosttranslate.manage'], ROLE_PERM_TITLES['ghosttranslate.manage']) && !in_array('ghosttranslate.manage', UPERM_PLAIN, true), 'Gäste nie; Verwalten ist ein Verwaltungs-Recht');

$tag = bin2hex(random_bytes(3));
if (auth_owner_id() === 0) auth_create('gto' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$mk = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
    return auth_create(strtolower($name) . $tag, 'Test-Passwort-123!', $r, $name);
};
$M = $mk('Mem', ['ghosttranslate.use']);
$M2 = $mk('Mzw', ['ghosttranslate.use']);
$N = $mk('Non', ['media.browse']);
$A = $mk('Adm', ['admin.access', 'ghosttranslate.manage']);
$u = fn(int $id) => user_load($id);
$tr = function (int $id, array $in) use ($u, $db) { $db->exec("DELETE FROM gt_usage WHERE scope LIKE 'r%'"); return gt_translate($u($id), $in + ['target' => 'EN-US', 'zweck' => 'normal']); };   // Minuten-Bremse wird eigens geprüft

// ---- Server-Umgebung
foreach (['http://evil.test:5000', 'https://127.0.0.1:5000', 'http://127.0.0.1', 'http://127.0.0.1:5000/pfad', 'http://localhost:5000', 'http://127.0.0.1:5000@evil.test', 'http://127.0.0.1:99999', "http://127.0.0.1:5000\nx"] as $bad) {
    $GLOBALS['__gt_env'] = ['GN_LIBRETRANSLATE_URL' => $bad];
    if (gt_env()['libre'] !== '' && $bad !== "http://127.0.0.1:5000\nx") { t(false, 'LibreTranslate-Adresse abgelehnt: ' . $bad); }
}
$GLOBALS['__gt_env'] = ['GN_LIBRETRANSLATE_URL' => 'http://evil.test:5000', 'GN_DEEPL_KEY' => 'kurz'];
t(gt_env() === ['libre' => '', 'libre_langs' => [], 'libre_key' => '', 'deepl' => ''], 'nur http://127.0.0.1:<Port>; unplausibler Schlüssel zählt nicht');
unset($GLOBALS['__gt_env']);
file_put_contents($tmp . '/translate.env', "GN_LIBRETRANSLATE_URL='http://127.0.0.1:5005'\nGN_DEEPL_KEY='$DK'\nGN_LIBRETRANSLATE_KEY='lt-geheim-12345'\nGN_LIBRETRANSLATE_LANGS='de en'\n");
putenv('GN_TRANSLATE_ENV=' . $tmp . '/translate.env');
t(gt_env() === ['libre' => 'http://127.0.0.1:5005', 'libre_langs' => ['de', 'en'], 'libre_key' => 'lt-geheim-12345', 'deepl' => $DK], 'Server-Datei translate.env wird gelesen');
putenv('GN_TRANSLATE_ENV=' . $tmp . '/fehlt.env');

// ---- ohne Anbieter, Rechte
$GLOBALS['__gt_env'] = [];
t(str_contains(err(fn() => $tr($M, ['text' => 'Hallo'])), 'kein Übersetzer'), 'ohne Anbieter: Hinweis');
$GLOBALS['__gt_env'] = $envBoth;
$pv = $u($M); $pv['preview'] = ['role' => 'x'];
t(str_contains(err(fn() => gt_translate(null, ['text' => 'a', 'target' => 'DE'])), 'Recht') && str_contains(err(fn() => $tr($N, ['text' => 'a'])), 'Recht')
  && str_contains(err(fn() => gt_translate($pv, ['text' => 'a', 'target' => 'DE'])), 'Recht') && !$NET['log'], 'Gast, ohne Recht, „Ansicht als Rolle“: kein Aufruf');

// ---- Eingaben
t(str_contains(err(fn() => $tr($M, ['text' => "  \n "])), 'Text eingeben') && str_contains(err(fn() => $tr($M, ['text' => str_repeat('ä', 5001)])), 'zu lang')
  && str_contains(err(fn() => $tr($M, ['text' => 'a', 'target' => 'XX'])), 'Zielsprache') && str_contains(err(fn() => $tr($M, ['text' => 'a', 'source' => 'XX'])), 'Ausgangssprache')
  && str_contains(err(fn() => $tr($M, ['text' => 'a', 'provider' => 'google'])), 'nicht zur Verfügung') && str_contains(err(fn() => $tr($M, ['text' => ['a']])), 'Text eingeben') && !$NET['log'], 'leere/zu lange/fremde Eingaben ohne Aufruf');

// ---- zentrales DeepL: Standard aus, :fx nie
t(!gt_central_on() && array_keys(gt_providers($M)) === ['libre'] && str_contains(err(fn() => $tr($M, ['text' => 'a', 'provider' => 'deepl'])), 'nicht zur Verfügung') && !$NET['log'], 'zentrales DeepL ist trotz Schlüssel standardmäßig aus');
set_setting('ghosttranslate_deepl', '1');
$GLOBALS['__gt_env'] = ['GN_DEEPL_KEY' => 'central-0000-1111-2222-333344445555:fx'];
t(gt_providers($M) === [] && !gt_central_ready() && str_contains(err(fn() => $tr($M, ['text' => 'a', 'provider' => 'deepl'])), 'kein Übersetzer') && gt_central_usage($u($A)) === null && !$NET['log'], 'zentraler Schlüssel aus dem kostenlosen Tarif wird nie benutzt');
ob_start(); test_2fa_session($A); admin_gt_view($u($A)); $html = ob_get_clean();
t(str_contains($html, 'wird nicht benutzt') && str_contains($html, 'Vorher bei DeepL klären, ob eine Übersetzungsseite für Mitglieder mit eurem Vertrag erlaubt ist (DeepL-Bedingungen, Ziffer 8.1.1 f).') && str_contains($html, 'name="deepl"'), 'Zentrale: Meldung zum :fx-Schlüssel, eigener Schalter mit Hinweis');
$GLOBALS['__gt_env'] = $envBoth;

// ---- LibreTranslate (Standard)
t(array_keys(gt_providers($M)) === ['libre', 'deepl'], 'Vorauswahl: eigener Server zuerst, Google nie');
$r = $tr($M, ['text' => 'Guten Morgen', 'formality' => 'more', 'target' => 'ZH-HANS']);
[$url, , $body] = end($NET['log']); $b = json_decode($body, true);
t($r['text'] === 'LT(Guten Morgen)' && $r['provider'] === 'libre' && $r['detected'] === 'DE' && $url === 'http://127.0.0.1:5000/translate'
  && $b === ['q' => 'Guten Morgen', 'source' => 'auto', 'target' => 'zh-Hans', 'format' => 'text'], 'LibreTranslate: Anfrage und Antwort, keine Anrede');
t(gt_libre_code('NB') === 'nb' && gt_libre_code('PT-BR') === 'pt' && gt_libre_code('PT-PT') === 'pt' && gt_libre_code('PT') === 'pt' && gt_libre_code('ZH-HANT') === 'zh-Hant' && gt_libre_code('EN-GB') === 'en' && gt_libre_code('DE') === 'de', 'Sprachkennungen LibreTranslate');
t(gt_used('u' . $M, gt_period('day')) === 12 && gt_used('all', gt_period('month')) === 0 && !isset($b['api_key']), 'eigener Server: nur Tagesgrenze (Zeichen, nicht Bytes), ohne Schlüssel kein api_key');
$GLOBALS['__gt_env'] = $envBoth + ['GN_LIBRETRANSLATE_KEY' => 'lt-geheim-12345'];
$tr($M2, ['text' => 'mit Kennung']); $b = json_decode(end($NET['log'])[2], true);
t($b['api_key'] === 'lt-geheim-12345', 'LibreTranslate-Schlüssel geht als api_key mit');
$GLOBALS['__gt_env'] = $envBoth; $db->exec("DELETE FROM gt_usage WHERE scope = 'u$M2'");

// ---- Sprachliste des eigenen Servers: aus der translate.env, nie ein Abruf
$n0 = count($NET['log']);
t(gt_libre_missing() === [], 'Sprachen unbekannt: alle anbieten');
$GLOBALS['__gt_env'] = $envBoth + ['GN_LIBRETRANSLATE_LANGS' => 'de en fr pt zh'];
t(array_keys(gt_libre_missing()) === array_values(array_filter(array_keys(TR_LANGS), fn($c) => !in_array($c, ['DE', 'EN-US', 'EN-GB', 'FR', 'PT-BR', 'ZH', 'ZH-HANS'], true))), 'nur vorhandene Zielsprachen (pt für PT-BR, zh für ZH-HANS)');
$GLOBALS['__gt_env'] = $envBoth + ['GN_LIBRETRANSLATE_LANGS' => "de '; <x>"];
t(gt_libre_missing() === [], 'unbrauchbare Liste gilt als unbekannt');
$GLOBALS['__gt_env'] = ['GN_DEEPL_KEY' => $DK, 'GN_LIBRETRANSLATE_LANGS' => 'de en'];
t(gt_libre_missing() === [] && count($NET['log']) === $n0, 'ohne eigenen Server nichts ausblenden; nie ein Abruf');
$GLOBALS['__gt_env'] = $envBoth;

// ---- Zeitüberschreitung: eigene Meldung, gebucht wie jeder Fehler nach dem Senden
$NET['timeout'] = true; $db->exec("DELETE FROM gt_usage WHERE scope LIKE 'r%'"); $before = gt_used('u' . $M2, gt_period('day'));
t(str_contains(err(fn() => $tr($M2, ['text' => 'sehr lang'])), 'braucht zu lange') && gt_used('u' . $M2, gt_period('day')) === $before + 9, 'Zeitüberschreitung beim eigenen Server: verständliche Meldung');
$NET['timeout'] = 'reset'; $before = gt_used('u' . $M2, gt_period('day'));
$m = err(fn() => $tr($M2, ['text' => 'abgerissen']));
t($m !== '' && !str_contains($m, 'braucht zu lange') && gt_used('u' . $M2, gt_period('day')) === $before, 'Verbindung reißt ab: andere Meldung, zurückgebucht');
$NET['timeout'] = false; $NET['code'] = 500; $before = gt_used('u' . $M2, gt_period('day'));
t(err(fn() => $tr($M2, ['text' => 'kaputt'])) !== '' && gt_used('u' . $M2, gt_period('day')) === $before, 'Fehler 500 des eigenen Servers: zurückgebucht');
$NET['code'] = 200;
$NET['timeout'] = false; $db->exec("DELETE FROM gt_usage WHERE scope = 'u$M2'");
t(GT_LIBRE_TIMEOUT === 100 && str_contains((string)file_get_contents($root . '/server/module/04-web.sh'), 'max_execution_time] = 120'), 'Zeitgrenze unter der PHP-Grenze');

// ---- DeepL zentral
$r = $tr($M, ['text' => 'Schön, dich zu sehen', 'provider' => 'deepl', 'source' => 'DE', 'formality' => 'less']);
[$url, $hd, $body] = end($NET['log']); $b = json_decode($body, true);
t($r['text'] === 'DL(Schön, dich zu sehen)' && $url === 'https://api.deepl.com/v2/translate' && in_array('Authorization: DeepL-Auth-Key ' . $DK, $hd, true)
  && $b === ['text' => ['Schön, dich zu sehen'], 'target_lang' => 'EN-US', 'source_lang' => 'DE', 'formality' => 'prefer_less'], 'DeepL: Pro-Adresse, Anmeldekopf, source_lang, prefer_less');
t(!gt_free_tier('deepl', $M) && gt_used('u' . $M, gt_period('day')) === 32 && gt_used('all', gt_period('month')) === 20, 'zentral zählt auf Tag und Monat');
t(gt_by_text('deepl') === 'Übersetzt mit DeepL' && gt_by_text('own') === 'Übersetzt mit DeepL' && gt_by_text('libre') === 'Übersetzt auf dem GhostNode-Server', 'Anbieter am Ergebnis');

// ---- eigener Schlüssel
tr_key_save($M, 'deepl', $OK);
t(array_keys(gt_providers($M)) === ['libre', 'deepl', 'own'] && array_keys(gt_providers($M2)) === ['libre', 'deepl'] && gt_free_tier('own', $M), 'eigener Schlüssel nur für die Person, :fx = kostenloser Tarif');
$r = $tr($M, ['text' => 'Eigener Weg', 'provider' => 'own']);
[$url, $hd] = end($NET['log']);
t($r['provider'] === 'own' && $url === 'https://api-free.deepl.com/v2/translate' && in_array('Authorization: DeepL-Auth-Key ' . $OK, $hd, true) && gt_used('u' . $M, gt_period('day')) === 32 && gt_used('all', gt_period('month')) === 20, 'eigener Schlüssel: Free-Adresse, zählt nicht aufs gemeinsame Kontingent');
t(str_contains(err(fn() => $tr($M2, ['text' => 'x', 'provider' => 'own'])), 'nicht zur Verfügung'), 'fremder eigener Schlüssel nicht nutzbar');
t(tr_translate($M, 'alt', 'DE', 'deepl')['text'] === 'DL(alt)', 'bisheriger Weg (tr_translate, VRC Nexus) unverändert nutzbar');

// ---- Zwischenspeicher
$calls = count($NET['log']);
$r = $tr($M, ['text' => 'Guten Morgen', 'target' => 'ZH-HANS']);
t($r['cached'] && $r['text'] === 'LT(Guten Morgen)' && count($NET['log']) === $calls && gt_used('u' . $M, gt_period('day')) === 32, 'zweite gleiche Anfrage: aus dem Zwischenspeicher, ohne Zeichen');
$tr($M2, ['text' => 'Guten Morgen', 'target' => 'ZH-HANS']);
t(count($NET['log']) === $calls + 1, 'andere Person: eigener Eintrag');
$dump = json_encode($db->query('SELECT * FROM gt_cache')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM gt_usage')->fetchAll(PDO::FETCH_ASSOC))
    . json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM settings')->fetchAll(PDO::FETCH_ASSOC));
t(!preg_match('/Guten Morgen|Eigener Weg|dich zu sehen|central-0000|own-aaaa|lt-geheim/', $dump), 'weder Text noch Ergebnis noch Schlüssel im Klartext in Datenbank oder Protokoll');
$GLOBALS['__gt_now'] = time() + 8 * 86400;
$calls = count($NET['log']);
t(!$tr($M, ['text' => 'Guten Morgen', 'target' => 'ZH-HANS'])['cached'] && count($NET['log']) === $calls + 1, 'nach 7 Tagen abgelaufen');
gt_purge();
t((int)$db->query('SELECT COUNT(*) FROM gt_cache')->fetchColumn() === 1, 'Aufräumen entfernt Abgelaufenes');
unset($GLOBALS['__gt_now']);
$db->exec('DELETE FROM gt_cache'); $db->exec('DELETE FROM gt_usage');

// ---- Fehler: zurückgebucht nur, wenn sicher nichts berechnet wurde
$used = fn() => [gt_used('u' . $M, gt_period('day')), gt_used('all', gt_period('month'))];
foreach ([456 => 'aufgebraucht', 429 => 'zu viele', 403 => 'falsch eingerichtet'] as $code => $want) {
    $NET['code'] = $code;
    $m = err(fn() => $tr($M, ['text' => 'Geheimnis-' . $code, 'provider' => 'deepl']));
    t(str_contains($m, $want) && !str_contains($m, 'central') && $used() === [0, 0], 'DeepL ' . $code . ' (klare Ablehnung): zurückgebucht');
}
$NET['code'] = 200; $NET['down'] = true;
t(str_contains(err(fn() => $tr($M, ['text' => 'Geheimnis-weg'])), 'nicht geklappt') && str_contains(err(fn() => $tr($M, ['text' => 'Geheimnis-weg', 'provider' => 'deepl'])), 'nicht geklappt')
  && $used() === [0, 0], 'Verbindung kam nie zustande: zurückgebucht');
$NET['down'] = false;
$booked = function (string $name, string $text, string $provider) use ($tr, $M, $used, $db): void {
    $n = mb_strlen($text);
    $m = err(fn() => $tr($M, ['text' => $text, 'provider' => $provider]));
    t($m !== '' && $used() === [$n, $provider === 'deepl' ? $n : 0], $name . ' (' . $provider . '): bleibt gebucht');
    $db->exec('DELETE FROM gt_usage');
};
foreach (['deepl', 'libre'] as $p) {
    $NET['timeout'] = true; $booked('Zeitüberschreitung nach dem Senden', 'Geheimnis-langsam', $p); $NET['timeout'] = false;
    $NET['code'] = 500; if ($p === 'deepl') $booked('Serverfehler 500', 'Geheimnis-500', $p);   // eigener Server: zurückgebucht (oben)
    $NET['code'] = 200;
    $NET['raw'] = 'kein JSON'; $booked('unbrauchbare 2xx-Antwort', 'Geheimnis-müll', $p);
    $NET['raw'] = '{"translations":[{"text":["x"]}],"translatedText":{"a":1}}'; $booked('falsche Feldtypen', 'Geheimnis-typ', $p);
    $NET['raw'] = json_encode(['translations' => [['text' => str_repeat('a', 1048576)]], 'translatedText' => str_repeat('a', 1048576)]); $booked('Antwort über 1 MB', 'Geheimnis-groß', $p); $NET['raw'] = null;
}
$logged = (string)@file_get_contents($log);
t(str_contains($logged, 'ghosttranslate:') && !str_contains($logged, 'Geheimnis') && !str_contains($logged, $DK), 'Fehlerprotokoll nur mit Anbieter und Status');
t((int)$db->query('SELECT COUNT(*) FROM gt_cache')->fetchColumn() === 0, 'Fehler landen nicht im Zwischenspeicher');

// ---- Minuten-Bremse und gleichzeitige Anfragen
$db->exec('DELETE FROM gt_usage');
$me = $u($M2); $GLOBALS['__gt_now'] = 1900000000;
for ($i = 0, $ok = 0; $i < 20; $i++) if (err(fn() => gt_translate($me, ['text' => 'x', 'target' => 'DE', 'zweck' => 'normal'])) === '') $ok++;
t($ok === 20 && str_contains(err(fn() => gt_translate($me, ['text' => 'x', 'target' => 'DE', 'zweck' => 'normal'])), 'eine Minute warten'), 'höchstens 20 Anfragen je Minute (auch Treffer im Zwischenspeicher)');
$GLOBALS['__gt_now'] += 60;
t(err(fn() => gt_translate($me, ['text' => 'x', 'target' => 'DE', 'zweck' => 'normal'])) === '', 'nach einer Minute geht es weiter');
unset($GLOBALS['__gt_now']);
$s1 = gt_slot($M); $s2 = gt_slot($M); $calls = count($NET['log']);
t($s1 && $s2 && gt_slot($M) === null && str_contains(err(fn() => $tr($M, ['text' => 'dritte'])), 'schon zwei') && count($NET['log']) === $calls && gt_used('u' . $M, gt_period('day')) === 0, 'höchstens 2 gleichzeitige je Person, nichts gebucht');
gt_slot_free($s1);
t($tr($M, ['text' => 'dritte'])['text'] === 'LT(dritte)', 'freier Platz: geht wieder');
$NET['down'] = true; err(fn() => $tr($M, ['text' => 'Abbruch'])); $NET['down'] = false;
$s1 = gt_slot($M); t($s1 !== null, 'nach einem Fehler ist der Platz wieder frei');
gt_slot_free($s1); gt_slot_free($s2);
$db->exec('DELETE FROM gt_cache'); $db->exec('DELETE FROM gt_usage');

// ---- Grenzen
t(gt_limit('month') === 400000 && gt_limit('day') === 10000, 'Vorgaben 400.000 / 10.000');
set_setting('ghosttranslate_day', '10'); set_setting('ghosttranslate_month', '25');
$tr($M, ['text' => '12345678', 'provider' => 'deepl']);
$calls = count($NET['log']);
t(str_contains(err(fn() => $tr($M, ['text' => 'abc'])), 'Tageskontingent') && count($NET['log']) === $calls && gt_used('u' . $M, gt_period('day')) === 8 && gt_used('all', gt_period('month')) === 8, 'Tagesgrenze je Person: kein Aufruf, nichts gebucht');
t(gt_quota($M) === ['day_left' => 2, 'month_left' => 17, 'left' => 2] && gt_quota($M, 'libre')['left'] === 2 && gt_quota($M, 'own')['left'] === null, 'Restanzeige je Anbieter');
$tr($M2, ['text' => '1234567890', 'provider' => 'deepl']);
$db->exec("DELETE FROM gt_usage WHERE scope = 'u$M'");
t(str_contains(err(fn() => $tr($M, ['text' => 'abcdefghi', 'provider' => 'deepl'])), 'Monatskontingent') && gt_used('u' . $M, gt_period('day')) === 0 && gt_used('all', gt_period('month')) === 18, 'Monatsgrenze: Tagesbuchung wird zurückgenommen');
set_setting('ghosttranslate_month', '18');
t($tr($M, ['text' => 'lokal', 'provider' => 'libre'])['text'] === 'LT(lokal)' && gt_used('all', gt_period('month')) === 18, 'eigener Server geht trotz aufgebrauchtem Monat');
set_setting('ghosttranslate_day', '1');
t($tr($M, ['text' => 'abcdefghijklmnopqrstuvwxyz', 'provider' => 'own'])['provider'] === 'own', 'eigener Schlüssel geht trotz leerem Kontingent');
set_setting('ghosttranslate_day', '10000'); set_setting('ghosttranslate_month', '400000');

// ---- gleichzeitige Buchungen in eigenen Prozessen: nie über die Grenze
$start = (string)(microtime(true) + 1.0);
$cmd = db_is_mysql() ? [PHP_BINARY, $root . '/tools/ci/my.php', __FILE__, 'worker', $tmp, $start] : [PHP_BINARY, __FILE__, 'worker', $tmp, $start];
$procs = []; $sum = 0;
for ($i = 0; $i < 4; $i++) { $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); $procs[] = [$p, $pipes]; }
$bad = '';
foreach ($procs as [$p, $pipes]) { $o = stream_get_contents($pipes[1]); $bad .= stream_get_contents($pipes[2]); $rc = proc_close($p); if ($rc !== 0 || !ctype_digit($o)) $bad .= " rc=$rc $o"; $sum += (int)$o; }
t($bad === '' && $sum === 30 && gt_used('all', 'rennen') === 3000, '4 Prozesse × 25 Buchungen: genau 30 × 100 Zeichen' . ($bad !== '' ? ' – ' . $bad : ''));

// ---- aus, Zwischenspeicher aus, Zentrale
test_2fa_session($A); test_2fa_off();
$set = ['on' => '1', 'month' => '1000', 'day' => '500'];
t(str_contains(err(fn() => admin_gt_post('gt_settings', $set, $u($A))), 'Zwei-Faktor'), 'Zentrale: ohne 2FA-Anmeldung keine Änderung');
test_2fa_session($M);
t(str_contains(err(fn() => admin_gt_post('gt_settings', $set, $u($M))), 'Recht') && gt_limit('month') === 400000, 'Zentrale: ohne Recht keine Änderung');
test_2fa_session($A);
t(str_contains(err(fn() => admin_gt_post('gt_settings', ['month' => '-1', 'day' => '5'], $u($A))), 'Monatsgrenze'), 'Zentrale: Zahlen geprüft');
$db->prepare("INSERT OR REPLACE INTO gt_cache (h, data, expires) VALUES ('x', 'y', ?)")->execute([time() + 100]);
admin_gt_post('gt_settings', ['month' => '1000', 'day' => '500'], $u($A));   // ohne on, ohne cache
t(!gt_enabled() && !gt_cache_on() && gt_limit('month') === 1000 && gt_limit('day') === 500 && (int)$db->query('SELECT COUNT(*) FROM gt_cache')->fetchColumn() === 0, 'Zentrale: aus, Zwischenspeicher aus und geleert');
$calls = count($NET['log']);
t(str_contains(err(fn() => $tr($M, ['text' => 'x'])), 'ausgeschaltet') && count($NET['log']) === $calls, 'ausgeschaltet: kein Aufruf');
t(!gt_central_on(), 'Zentrale: ohne Haken ist das zentrale DeepL aus');
admin_gt_post('gt_settings', ['on' => '1', 'deepl' => '1', 'month' => '400000', 'day' => '10000'], $u($A));
$tr($M, ['text' => 'ohne Speicher']); $tr($M, ['text' => 'ohne Speicher']);
t(count($NET['log']) === $calls + 2 && (int)$db->query('SELECT COUNT(*) FROM gt_cache')->fetchColumn() === 0, 'ohne Zwischenspeicher jedes Mal neu');
test_2fa_session($A);
$usageCalls = function () use (&$NET) { return count(array_filter($NET['log'], fn($l) => str_ends_with($l[0], '/v2/usage'))); };
$before = $usageCalls(); $pv = $u($A); $pv['preview'] = ['role' => 'x'];
t(gt_central_usage($pv) === null && $usageCalls() === $before, '„Ansicht als Rolle“: kein Abruf bei DeepL');
ob_start(); admin_gt_view($u($A)); $html = ob_get_clean(); ob_start(); admin_gt_view($u($A)); ob_end_clean();
t(str_contains($html, '123 / 500.000') && str_contains($html, 'Kalendermonat') && !str_contains($html, $DK) && !str_contains($html, '127.0.0.1') && $usageCalls() === $before + 1, 'Zentrale: Verbrauch 10 Minuten gemerkt, nie Schlüssel oder Adresse');
$GLOBALS['__gt_now'] = time() + 601; gt_central_usage($u($A)); unset($GLOBALS['__gt_now']);
t($usageCalls() === $before + 2, 'danach wieder frisch');

// ---- Aufräumen durch den Aufgabenplaner, auch bei ausgeschaltetem Dienst
require_once $root . '/inc/core/tasks.php';
$db->exec('DELETE FROM gt_cache'); $db->exec('DELETE FROM gt_usage');
set_setting('ghosttranslate_on', '0');
$day = fn(int $ago) => (new DateTimeImmutable('now', new DateTimeZone(GT_TZ)))->modify("-$ago days")->format('Y-m-d');
foreach ([39, 40] as $ago) $db->prepare('INSERT INTO gt_usage (scope, period, chars) VALUES (?, ?, 1)')->execute(['u' . $M, $day($ago)]);
$GLOBALS['__gt_now'] = time() - 6 * 86400 - 5; gt_cache_put(str_repeat('a', 64), ['text' => 'alt', 'detected' => '']);
$GLOBALS['__gt_now'] = time() - 6 * 86400 + 60; gt_cache_put(str_repeat('b', 64), ['text' => 'fast alt', 'detected' => '']);
unset($GLOBALS['__gt_now']);
tasks_cleanup();
t($db->query('SELECT h FROM gt_cache')->fetchAll(PDO::FETCH_COLUMN) === [str_repeat('b', 64)], 'Aufgabenplaner: Ergebnis nach 7 Tagen wirklich gelöscht');
t($db->query('SELECT period FROM gt_usage')->fetchAll(PDO::FETCH_COLUMN) === [$day(39)], 'Aufgabenplaner: Tageszähler nach 40 Tagen wirklich gelöscht');
set_setting('ghosttranslate_on', '1');

// ---------------------------------------------------------------- Weiche, Zustimmung, Ausweichen, Wortliste
require __DIR__ . '/_gt_weiche.php';

// ---- Zwischenspeicher kaputt: die Übersetzung kommt trotzdem
$db->exec('DROP TABLE gt_cache');
t($tr($M, ['text' => 'trotzdem'])['text'] === 'LT(trotzdem)', 'ohne beschreibbaren Zwischenspeicher gibt es das Ergebnis trotzdem');
$db->exec('DELETE FROM gt_usage');
$tr($M, ['text' => 'zählt', 'provider' => 'deepl']);

// ---- Export und Löschung
t(count(me_export($u($M))['ghosttranslate'] ?? []) === 1, 'Datenexport: Zeichenzähler');
gt_delete_user($M);
t(gt_export_user($M) === [] && gt_used('all', gt_period('month')) > 0, 'Löschung: Zähler der Person weg, Monatssumme bleibt');

ob_end_flush();
rmrf($tmp);
// Aufstieg vom letzten ausgelieferten Stand (34): GhostPush (35) und GhostTranslate (36) laufen beide, vorhandene Browser-Abos bleiben
(function () use ($A) {
    $db = site_db();
    foreach (['gt_usage', 'gt_cache', 'gp_web'] as $t) $db->exec('DROP TABLE IF EXISTS ' . $t);
    $db->exec('ALTER TABLE gp_devices DROP COLUMN warn');
    foreach (['nexus', 'gp'] as $c) $db->exec('ALTER TABLE push_subs DROP COLUMN ' . $c);
    $db->exec("DELETE FROM role_permissions WHERE permission IN ('push.use', 'ghosttranslate.use')");
    $db->prepare("INSERT INTO push_subs (user_id, endpoint, p256dh, auth, created) VALUES (?, 'https://fcm.googleapis.com/x', 'p', 'a', 1)")->execute([$A]);
    $db->exec('PRAGMA user_version = 34'); site_migrate($db);
    $da = in_array('warn', db_columns($db, 'gp_devices'), true) && db_columns($db, 'gp_web') && db_columns($db, 'gt_usage') && db_columns($db, 'gt_cache');
    $sub = $db->query('SELECT nexus, gp FROM push_subs')->fetch(PDO::FETCH_NUM);
    $r = $db->query("SELECT COUNT(DISTINCT permission) FROM role_permissions WHERE permission IN ('push.use', 'ghosttranslate.use')")->fetchColumn();
    t($da && array_map('intval', $sub ?: []) === [1, 1] && (int)$r === 2, 'Aufstieg von Stand 34: 35 und 36 laufen beide, Abos und Rechte stimmen');
    foreach (['nexus', 'gp'] as $weg) {   // abgebrochener Aufstieg: nur eine der beiden Spalten ist schon da
        $db->exec('ALTER TABLE push_subs DROP COLUMN ' . $weg); $db->exec('PRAGMA user_version = 34'); site_migrate($db);
        $sub = $db->query('SELECT nexus, gp FROM push_subs')->fetch(PDO::FETCH_NUM);
        t(array_map('intval', $sub ?: []) === [1, 1], 'abgebrochener Aufstieg ohne Spalte „' . $weg . '“ wird nachgeholt');
    }
})();
echo "\n$n Prüfungen, " . ($fails ? "$fails FEHLGESCHLAGEN" : 'alle bestanden') . "\n";
exit($fails ? 1 : 0);
