<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostTranslate: Migration 36 und Rechte, Server-Umgebung, Anbieter (LibreTranslate, DeepL zentral, eigener Schlüssel), Kostenbremse
 * (auch mit gleichzeitigen Prozessen), Zwischenspeicher, keine Texte/Schlüssel in DB oder Protokoll, Zentrale, Löschung. Alle Anbieter sind
 * Attrappen (kein Netz).   php tools/tests/ghosttranslate_test.php   ·   php tools/ci/my.php tools/tests/ghosttranslate_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$worker = ($argv[1] ?? '') === 'worker';
$tmp = $worker ? $argv[2] : sys_get_temp_dir() . '/gngt-' . bin2hex(random_bytes(4));
if (!$worker) mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/ghosttranslate.php';

if ($worker) {   // eigener Prozess: versucht oft, je 100 Zeichen aus demselben Topf zu buchen
    while (microtime(true) < (float)$argv[3]) usleep(1000);
    $ok = 0;
    for ($i = 0; $i < 25; $i++) if (gt_take('all', 'rennen', 100, 3000)) $ok++;
    echo $ok;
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
$NET = ['log' => [], 'code' => 200, 'down' => false];
$GLOBALS['__tr_http'] = function (string $url, array $headers, string $body) use (&$NET): array {
    $NET['log'][] = [$url, $headers, $body];
    if ($NET['down']) return [0, false, 'Verbindung abgelehnt'];
    if ($NET['code'] !== 200) return [$NET['code'], json_encode(['message' => 'nein', 'error' => 'nein'])];
    $j = json_decode($body, true) ?: [];
    if (str_ends_with($url, '/v2/usage')) return [200, '{"character_count":123,"character_limit":500000}'];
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
$tr = fn(int $id, array $in) => gt_translate($u($id), $in + ['target' => 'EN-US']);

// ---- Server-Umgebung
foreach (['http://evil.test:5000', 'https://127.0.0.1:5000', 'http://127.0.0.1', 'http://127.0.0.1:5000/pfad', 'http://localhost:5000', 'http://127.0.0.1:5000@evil.test', 'http://127.0.0.1:99999', "http://127.0.0.1:5000\nx"] as $bad) {
    $GLOBALS['__gt_env'] = ['GN_LIBRETRANSLATE_URL' => $bad];
    if (gt_env()['libre'] !== '' && $bad !== "http://127.0.0.1:5000\nx") { t(false, 'LibreTranslate-Adresse abgelehnt: ' . $bad); }
}
$GLOBALS['__gt_env'] = ['GN_LIBRETRANSLATE_URL' => 'http://evil.test:5000', 'GN_DEEPL_KEY' => 'kurz'];
t(gt_env() === ['libre' => '', 'deepl' => ''], 'nur http://127.0.0.1:<Port>; unplausibler Schlüssel zählt nicht');
unset($GLOBALS['__gt_env']);
file_put_contents($tmp . '/translate.env', "GN_LIBRETRANSLATE_URL='http://127.0.0.1:5005'\nGN_DEEPL_KEY='$DK'\n");
putenv('GN_TRANSLATE_ENV=' . $tmp . '/translate.env');
t(gt_env() === ['libre' => 'http://127.0.0.1:5005', 'deepl' => $DK], 'Server-Datei translate.env wird gelesen');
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

// ---- LibreTranslate (Standard)
t(array_keys(gt_providers($M)) === ['libre', 'deepl'], 'Vorauswahl: eigener Server zuerst, Google nie');
$r = $tr($M, ['text' => 'Guten Morgen', 'formality' => 'more', 'target' => 'ZH-HANS']);
[$url, , $body] = end($NET['log']); $b = json_decode($body, true);
t($r['text'] === 'LT(Guten Morgen)' && $r['provider'] === 'libre' && $r['detected'] === 'DE' && $url === 'http://127.0.0.1:5000/translate'
  && $b === ['q' => 'Guten Morgen', 'source' => 'auto', 'target' => 'zh-Hans', 'format' => 'text'], 'LibreTranslate: Anfrage und Antwort, keine Anrede');
t(gt_libre_code('NB') === 'nb' && gt_libre_code('PT-BR') === 'pt-BR' && gt_libre_code('ZH-HANT') === 'zh-Hant' && gt_libre_code('EN-GB') === 'en' && gt_libre_code('DE') === 'de', 'Sprachkennungen LibreTranslate');
t(gt_used('u' . $M, gt_period('day')) === 12 && gt_used('all', gt_period('month')) === 12, 'Zeichen gebucht (Zeichen, nicht Bytes)');

// ---- DeepL zentral
$r = $tr($M, ['text' => 'Schön, dich zu sehen', 'provider' => 'deepl', 'source' => 'DE', 'formality' => 'less']);
[$url, $hd, $body] = end($NET['log']); $b = json_decode($body, true);
t($r['text'] === 'DL(Schön, dich zu sehen)' && $url === 'https://api.deepl.com/v2/translate' && in_array('Authorization: DeepL-Auth-Key ' . $DK, $hd, true)
  && $b === ['text' => ['Schön, dich zu sehen'], 'target_lang' => 'EN-US', 'source_lang' => 'DE', 'formality' => 'prefer_less'], 'DeepL: Pro-Adresse, Anmeldekopf, source_lang, prefer_less');
t(!gt_free_tier('deepl', $M) && gt_used('u' . $M, gt_period('day')) === 32, 'zentral zählt mit');

// ---- eigener Schlüssel
tr_key_save($M, 'deepl', $OK);
t(array_keys(gt_providers($M)) === ['libre', 'deepl', 'own'] && array_keys(gt_providers($M2)) === ['libre', 'deepl'] && gt_free_tier('own', $M), 'eigener Schlüssel nur für die Person, :fx = kostenloser Tarif');
$r = $tr($M, ['text' => 'Eigener Weg', 'provider' => 'own']);
[$url, $hd] = end($NET['log']);
t($r['provider'] === 'own' && $url === 'https://api-free.deepl.com/v2/translate' && in_array('Authorization: DeepL-Auth-Key ' . $OK, $hd, true) && gt_used('u' . $M, gt_period('day')) === 32 && gt_used('all', gt_period('month')) === 32, 'eigener Schlüssel: Free-Adresse, zählt nicht aufs gemeinsame Kontingent');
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
t(!preg_match('/Guten Morgen|Eigener Weg|dich zu sehen|central-0000|own-aaaa/', $dump), 'weder Text noch Ergebnis noch Schlüssel im Klartext in Datenbank oder Protokoll');
$GLOBALS['__gt_now'] = time() + 8 * 86400;
$calls = count($NET['log']);
t(!$tr($M, ['text' => 'Guten Morgen', 'target' => 'ZH-HANS'])['cached'] && count($NET['log']) === $calls + 1, 'nach 7 Tagen abgelaufen');
gt_purge();
t((int)$db->query('SELECT COUNT(*) FROM gt_cache')->fetchColumn() === 1, 'Aufräumen entfernt Abgelaufenes');
unset($GLOBALS['__gt_now']);
$db->exec('DELETE FROM gt_cache'); $db->exec('DELETE FROM gt_usage');

// ---- Fehler: zurückbuchen, neutrale Meldung, nichts im Protokoll
foreach ([456 => 'aufgebraucht', 429 => 'zu viele', 403 => 'falsch eingerichtet', 500 => 'nicht geklappt'] as $code => $want) {
    $NET['code'] = $code;
    $m = err(fn() => $tr($M, ['text' => 'Geheimnis-' . $code, 'provider' => 'deepl']));
    t(str_contains($m, $want) && !str_contains($m, 'central') && gt_used('u' . $M, gt_period('day')) === 0 && gt_used('all', gt_period('month')) === 0, 'DeepL ' . $code . ': zurückgebucht, verständliche Meldung');
}
$NET['code'] = 200; $NET['down'] = true;
t(str_contains(err(fn() => $tr($M, ['text' => 'Geheimnis-weg'])), 'nicht geklappt') && str_contains(err(fn() => $tr($M, ['text' => 'Geheimnis-weg', 'provider' => 'deepl'])), 'nicht geklappt')
  && gt_used('all', gt_period('month')) === 0, 'Anbieter nicht erreichbar: zurückgebucht');
$NET['down'] = false;
$logged = (string)@file_get_contents($log);
t(str_contains($logged, 'ghosttranslate:') && !str_contains($logged, 'Geheimnis') && !str_contains($logged, $DK), 'Fehlerprotokoll nur mit Anbieter und Status');
t((int)$db->query('SELECT COUNT(*) FROM gt_cache')->fetchColumn() === 0, 'Fehler landen nicht im Zwischenspeicher');

// ---- Grenzen
t(gt_limit('month') === 400000 && gt_limit('day') === 10000, 'Vorgaben 400.000 / 10.000');
set_setting('ghosttranslate_day', '10'); set_setting('ghosttranslate_month', '25');
$tr($M, ['text' => '12345678']);
$calls = count($NET['log']);
t(str_contains(err(fn() => $tr($M, ['text' => 'abc'])), 'Tageskontingent') && count($NET['log']) === $calls && gt_used('u' . $M, gt_period('day')) === 8 && gt_used('all', gt_period('month')) === 8, 'Tagesgrenze je Person: kein Aufruf, nichts gebucht');
t(gt_quota($M) === ['day_left' => 2, 'month_left' => 17, 'left' => 2], 'Restanzeige');
$tr($M2, ['text' => '1234567890']);
$db->exec("DELETE FROM gt_usage WHERE scope = 'u$M'");
t(str_contains(err(fn() => $tr($M, ['text' => 'abcdefghi'])), 'Monatskontingent') && gt_used('u' . $M, gt_period('day')) === 0 && gt_used('all', gt_period('month')) === 18, 'Monatsgrenze: Tagesbuchung wird zurückgenommen');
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
admin_gt_post('gt_settings', ['on' => '1', 'month' => '400000', 'day' => '10000'], $u($A));
$tr($M, ['text' => 'ohne Speicher']); $tr($M, ['text' => 'ohne Speicher']);
t(count($NET['log']) === $calls + 2 && (int)$db->query('SELECT COUNT(*) FROM gt_cache')->fetchColumn() === 0, 'ohne Zwischenspeicher jedes Mal neu');
ob_start(); admin_gt_view(); $html = ob_get_clean();
t(str_contains($html, '123 / 500.000') && str_contains($html, 'Monat') && !str_contains($html, $DK) && !str_contains($html, '127.0.0.1'), 'Zentrale: Verbrauch, nie Schlüssel oder Adresse');

// ---- Export und Löschung
t(count(me_export($u($M))['ghosttranslate'] ?? []) === 1, 'Datenexport: Zeichenzähler');
gt_delete_user($M);
t(gt_export_user($M) === [] && gt_used('all', gt_period('month')) > 0, 'Löschung: Zähler der Person weg, Monatssumme bleibt');

ob_end_flush();
rmrf($tmp);
echo "\n$n Prüfungen, " . ($fails ? "$fails FEHLGESCHLAGEN" : 'alle bestanden') . "\n";
exit($fails ? 1 : 0);
