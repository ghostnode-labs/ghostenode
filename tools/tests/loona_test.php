<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Persönliche Seite der Besitzerin (loona.php): Sichtbarkeit (normale 404), Rechte, CSRF, Maskierung, alle Unterseiten, Grenzen der Eingaben.
 * Nur Testkonten in einem Wegwerf-Ordner, Server nur auf 127.0.0.1.
 *   php tools/tests/loona_test.php   (SQLite)     php tools/ci/my.php tools/tests/loona_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlo-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/index.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/data/loona/seite.php';
require_once __DIR__ . '/_csrf.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }

$db = site_db();
$KLAR = 'Zzklarname Testperson';   // Anzeigename der Konten: darf nirgends auf der Seite auftauchen
$owner = auth_create('besitzerin', 'Test-Passwort-123!', 1, $KLAR);
$admin = auth_create('verwaltung', 'Test-Passwort-123!', 1, 'Zweite Verwaltung');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Testrolle']); $rolle = (int)$db->lastInsertId();
$member = auth_create('mitglied', 'Test-Passwort-123!', $rolle, 'Mitglied');
file_put_contents(SV_SUPERUSERS_FILE, "verwaltung\n");   // RootAdmin ist nicht die Besitzerin
pages_sync();

$dbCfg = isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '';
$router = $tmp . '/router.php';
$domFile = $tmp . '/loona.public';   // schreibt im Betrieb nur das Root-Script
file_put_contents($router, '<?php ' . $dbCfg . 'define("LOONA_DOMAIN_FILE", ' . var_export($domFile, true) . '); foreach (["DOMAIN", "SEITE", "DATEI"] as $k) if (isset($_SERVER["HTTP_X_TEST_$k"])) $_SERVER["GN_LOONA_$k"] = $_SERVER["HTTP_X_TEST_$k"]; define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); chdir(' . var_export($root, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($p, "/");
if ($f === "__login") { require ' . var_export("$root/inc/core/pages.php", true) . '; require ' . var_export("$root/tools/tests/_2fa.php", true) . '; auth_session(); test_2fa_login((int)$_GET["u"]); echo "ok"; exit; }
if ($f === "__preview") { require ' . var_export("$root/inc/core/pages.php", true) . '; auth_session(); $_SESSION["auth"]["preview"] = (int)$_GET["rid"]; echo "ok"; exit; }
if ($f === "__fehlt") { $u = (string)$_GET["u"]; $_SERVER["REQUEST_URI"] = $u; $_SERVER["REDIRECT_URL"] = parse_url($u, PHP_URL_PATH); $_SERVER["REDIRECT_STATUS"] = "404"; $_SERVER["SCRIPT_NAME"] = "/errors.php"; $_GET = []; $_SERVER["QUERY_STRING"] = ""; require "errors.php"; exit; }
if (!preg_match("/^[A-Za-z0-9_-]+\.php$/", $f) || !is_file($f)) return false;
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), array_fill_keys(['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY'], 'http://127.0.0.1:9'), ['no_proxy' => '127.0.0.1,localhost']);
$proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'allow_url_fopen=0', '-S', '127.0.0.1:' . $port, '-t', $root, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
register_shutdown_function(static function () use (&$proc) { if (is_resource($proc)) proc_terminate($proc); });

/** @return array{0:int,1:string,2:string} Status, Inhalt, Kopfzeilen */
$http = static function (string $path, string $jar = 'gast', ?array $post = null, bool $csrf = true, string $origin = '', array $mehr = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . '/' . $path);
    $hdr = ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0', 'Accept-Language: de', ...$mehr];
    if ($post !== null) { $hdr[] = 'Origin: ' . ($origin !== '' ? $origin : 'http://127.0.0.1:' . $port); if ($csrf) $hdr = array_merge($hdr, test_csrf_hdr("$tmp/$jar")); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_COOKIEFILE => "$tmp/$jar", CURLOPT_COOKIEJAR => "$tmp/$jar", CURLOPT_HTTPHEADER => $hdr]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); unset($ch);
    return [$code, substr($r, $hs), substr($r, 0, $hs)];
};
$setting = static function (string $k) use ($db): string { $st = $db->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$k]); $v = $st->fetchColumn(); $st->closeCursor(); return (string)$v; };
foreach (['chefin' => $owner, 'admin' => $admin, 'mitglied' => $member, 'vorschau' => $owner] as $jar => $uid) $http("__login?u=$uid", $jar);
$http("__preview?rid=$rolle", 'vorschau');

$seiten = array_keys(LOONA_SEITEN);
t(!array_diff(['start', 'ueber', 'furry', 'vrchat', 'gaming', 'technik', 'musik', 'conventions', 'fursona', 'fursuit', 'sylvanclub', 'grenzen', 'privatsphaere', 'kontakt'], $seiten)
    && count($seiten) === 14 && !array_filter($seiten, fn($s) => !is_file("$root/inc/data/loona/seiten/$s.php")), 'alle 14 Unterseiten vorhanden');

// ---------- versteckt (Standard) ----------
$gleich = static function (string $pfad, string $jar) use ($http): bool {
    $a = $http($pfad, $jar); $b = $http('__fehlt?u=' . rawurlencode('/' . $pfad), $jar);
    // Token sind je Aufruf egal; der „Vorschau beenden“-Balken (nur die Person selbst in „Ansicht als Rolle“) verrät nichts über die Seite
    $norm = fn(string $x) => preg_replace(['/value="[A-Za-z0-9_-]{40,}"/', '/content="[A-Za-z0-9_-]{40,}"/', '#\s*<div class="sb-preview vo-bar".*?</style>\s*#s'], ['TOKEN', 'TOKEN', ''], $x);
    return $a[0] === 404 && $b[0] === 404 && $norm($a[1]) === $norm($b[1]);
};
t($setting('loona_public') === '', 'Standard: Schalter „öffentlich“ ist aus');
foreach (['gast', 'mitglied', 'admin', 'vorschau'] as $jar) t($gleich('loona.php', $jar) && $gleich('loona.php?seite=grenzen', $jar), "versteckt: $jar sieht genau die normale 404");
$spur = [];
foreach ($seiten as $s) { [$c, $b] = $http("loona.php?seite=$s"); if ($c !== 404 || preg_match('/Sylvie|Loona|loona\.css/i', preg_replace('/loona\.php[^"<]*/', '', $b))) $spur[] = "$s($c)"; }
t(!$spur, 'versteckt: keine Unterseite verrät etwas ' . implode(' ', $spur));
t($http('loona.php', 'gast', ['aktion' => 'sichtbar', 'wert' => '1'])[0] === 404 && $setting('loona_public') === '', 'versteckt: POST von Gästen → 404, nichts geändert');
foreach (['mitglied', 'admin', 'vorschau'] as $jar) { $c = $http('loona.php', $jar, ['aktion' => 'sichtbar', 'wert' => '1'])[0]; t(in_array($c, [403, 404], true) && $setting('loona_public') === '', "versteckt: POST von $jar abgewiesen ($c)"); }

// ---------- Besitzerin ----------
$alle = [];
foreach ($seiten as $s) $alle[$s] = $http($s === 'start' ? 'loona.php' : "loona.php?seite=$s", 'chefin');
$kaputt = array_keys(array_filter($alle, fn($r) => $r[0] !== 200 || preg_match('/<b>(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>/', $r[1]) || !str_contains($r[1], '</html>')));
t(!$kaputt, 'Besitzerin: alle Unterseiten laden ohne Fehler ' . implode(' ', $kaputt));
t(str_contains($alle['start'][2], 'no-store') && str_contains($alle['start'][1], 'noindex') && str_contains($alle['start'][1], 'Öffentlich schalten'), 'Besitzerin: Vorschau ohne Zwischenspeicher, noindex, mit Schalter');
foreach (['loona.php?seite=nichts', 'loona.php?seite=', 'loona.php?seite[]=start', 'loona.php?seite=../seite', 'loona.php?seite=Start'] as $p) t($http($p, 'chefin')[0] === 404, "unbekannte Unterseite → 404: $p");
$leck = []; $form = [];
foreach ($alle as $s => [$c, $b]) {
    if (str_contains($b, $KLAR) || str_contains($b, 'Zzklarname') || str_contains($b, 'besitzerin</')) $leck[] = $s;
    $d = new DOMDocument(); libxml_use_internal_errors(true); $d->loadHTML('<?xml encoding="utf-8">' . $b); libxml_clear_errors(); $x = new DOMXPath($d);
    if ($x->query('//h1')->length !== 1 || !$x->query('//main')->length || !$x->query('//html[@lang="de"]')->length) $form[] = "$s:aufbau";
    if ($x->query('//meta[@property="og:title"]')->length !== 1 || $x->query('//meta[@property="og:description"]')->length !== 1 || $x->query('//meta[@name="author"]')->length) $form[] = "$s:meta";
    if ($x->query('//script[not(@src)]')->length && preg_match('/<script(?![^>]*src=)[^>]*>\s*\S/', $b)) $form[] = "$s:inline-script";
    foreach ($x->query('//input[not(@type="hidden")] | //select | //textarea') as $el) { $p = $el->parentNode; while ($p && $p->nodeName !== 'label') $p = $p->parentNode; if (!$p) $form[] = "$s:feld " . $el->getAttribute('name'); }
    foreach ($x->query('//a[starts-with(@href, "loona.php?seite=")]') as $a) { parse_str((string)parse_url($a->getAttribute('href'), PHP_URL_QUERY), $q); if (!isset(LOONA_SEITEN[$q['seite'] ?? ''])) $form[] = "$s:toter Link " . $a->getAttribute('href'); }
    if ($x->query('//a[@href="#" or @href=""]')->length) $form[] = "$s:leerer Link";
    if (preg_match('#(?:src|href)="https?://(?!ghostnode-labs\.dev/loona)#', $b)) $form[] = "$s:fremder Server";
    if (preg_match('/impressum|18\+|🔞|class="gn-nav"/iu', $b)) $form[] = "$s:fremde Teile";
}
t(!$leck, 'nirgends ein Anzeigename der Konten ' . implode(' ', $leck));
t(!$form, 'Aufbau, Meta, Felder, Links, keine fremden Teile ' . implode(', ', array_unique($form)));
$g = $alle['grenzen'][1];
t(str_contains($g, 'Bitte meine Nase in VRChat nicht boopen, drücken oder anderweitig berühren.') && str_contains($g, 'Niesen auslösen und im schlimmsten Fall Nasenbluten') && str_contains($g, 'Phantom Pain') && str_contains($g, 'klaustrophobisch'), 'Grenzen: Regeln mit ihren Begründungen');
t(str_contains($alle['conventions'][1], '18. August 2027') && str_contains($alle['conventions'][1], 'Midnight at the Lab') && str_contains($alle['conventions'][1], 'CCH Hamburg') && str_contains($alle['conventions'][1], 'geplant'), 'Eurofurence 31 steht als geplant da');
t(substr_count($alle['kontakt'][1], '>folgt</span>') === 5, 'Kontakt: ohne Links fünfmal „folgt“');

t(str_contains($g, 'Nenn mich bitte Sylvie und sprich mich weiblich an.') && str_contains($alle['ueber'][1], 'Trans Girl, pansexuell und glücklich vergeben'), 'Anrede und „Über mich“ wie von ihr gewünscht');
$bilder = implode('', array_column($alle, 1));
t(!array_filter(array_keys(LOONA_BILDER), fn($b) => substr_count($bilder, "assets/img/loona/$b.webp") !== 1), 'jedes Bild genau einmal auf der Seite');
t(loona_noch('2027-08-18', '2027-08-22', '2027-08-17') === 'morgen' && loona_noch('2027-08-18', '2027-08-22', '2027-08-20') === 'läuft gerade' && loona_noch('2027-08-18', '', '2027-08-18') === 'heute'
    && loona_noch('2027-08-18', '2027-08-22', '2026-12-30') === 'noch 231 Tage' && loona_noch('2027-08-18', '2027-08-22', '2027-08-23') === '' && loona_noch('') === '', 'Tage bis zum Termin');
t(loona_blaettern('start') === [null, 'ueber'] && loona_blaettern('kontakt') === ['privatsphaere', null], 'Blättern in Menüreihenfolge');

// ---------- CSRF und Herkunft ----------
foreach (['ohne Token' => [false, ''], 'fremde Herkunft' => [true, 'https://boese.example']] as $name => [$csrf, $origin]) {
    $c = $http('loona.php', 'chefin', ['aktion' => 'sichtbar', 'wert' => '1'], $csrf, $origin)[0];
    t($c === 403 && $setting('loona_public') === '', "CSRF: $name abgewiesen ($c)");
}

// ---------- Termine und Links: maskiert, geprüft, begrenzt ----------
$post = fn(string $seite, array $f) => $http("loona.php?seite=$seite", 'chefin', $f);
$boese = '"><script>alert(1)</script>';
$neu = ['aktion' => 'termin', 'titel' => "Walk $boese", 'kat' => 'furwalk', 'status' => 'vorauss', 'von' => '2099-05-01', 'bis' => '', 'ort' => $boese, 'notiz' => "</textarea>$boese"];
$r = $post('conventions', $neu);
t($r[0] === 303 && str_contains($r[2], 'loona.php?seite=conventions&m=ok'), 'Termin speichern → 303 ok');
$b = $http('loona.php?seite=conventions', 'chefin')[1];
t(!str_contains($b, '<script>alert') && substr_count($b, '&lt;script&gt;alert') >= 3 && str_contains($b, 'Eurofurence 31'), 'Termin maskiert, Vorgabe-Termin bleibt');
foreach ([['titel' => ''], ['von' => '2099-02-30'], ['von' => '', 'bis' => '2099-05-02'], ['bis' => '2098-01-01'], ['id' => 'gibtsnicht']] as $f) {
    $vor = $setting('loona_termine'); $r = $post('conventions', $f + $neu);
    t($r[0] === 303 && !str_contains($r[2], 'm=ok') && $setting('loona_termine') === $vor, 'ungültiger Termin abgelehnt: ' . json_encode($f));
}
$post('conventions', ['titel' => str_repeat('ä', 500), 'kat' => 'x', 'status' => 'sicher', 'ort' => ['a'], 'notiz' => "a\u{202E}b\nc"] + $neu);
$lang = array_values(array_filter(json_decode($setting('loona_termine'), true), fn($x) => str_starts_with($x['titel'], 'ää')))[0] ?? [];
t(mb_strlen($lang['titel'] ?? '') === 100 && $lang['kat'] === 'sonstiges' && $lang['status'] === 'geplant' && $lang['ort'] === '' && $lang['notiz'] === 'a b c', 'Längen, feste Listen, keine Steuerzeichen');
$id = $lang['id'] ?? '';
$post('conventions', ['aktion' => 'termin_weg', 'id' => $id]);
t($id !== '' && !str_contains($setting('loona_termine'), $id), 'Termin löschen');
$post('conventions', ['titel' => 'Altes Treffen', 'von' => '2001-01-01'] + $neu);
for ($i = 0; $i < 45; $i++) $r = $post('conventions', ['titel' => "Nr $i", 'notiz' => str_repeat('🐾', 300)] + $neu);
t(count(json_decode($setting('loona_termine'), true)) === LOONA_MAX_TERMINE && str_contains($r[2], 'm=voll'), 'höchstens ' . LOONA_MAX_TERMINE . ' Termine, auch voll noch lesbares JSON');

foreach (['javascript:alert(1)', 'http://example.org', 'https://user@example.org', 'https://example.org/"onmouseover="x', 'https://example.org/a b', 'https://' . str_repeat('a', 300) . '.de', '//example.org'] as $u) {
    $r = $post('kontakt', ['aktion' => 'links', 'telegram' => $u]);
    t(str_contains($r[2], 'm=link') && $setting('loona_links') === '', 'Link abgelehnt: ' . mb_substr($u, 0, 40));
}
$r = $post('kontakt', ['aktion' => 'links', 'telegram' => 'https://t.me/beispiel', 'bluesky' => "https://bsky.app/profile/x?a=1&b='", 'web' => 'https://example.org/?a=1&b=2']);
t(str_contains($r[2], 'm=link'), 'Link mit Anführungszeichen abgelehnt, nichts halb gespeichert');
$r = $post('kontakt', ['aktion' => 'links', 'telegram' => 'https://t.me/beispiel', 'web' => 'https://example.org/?a=1&b=2']);
$b = $http('loona.php?seite=kontakt', 'chefin')[1];
t(str_contains($r[2], 'm=ok') && str_contains($b, 'href="https://t.me/beispiel"') && str_contains($b, 'href="https://example.org/?a=1&amp;b=2"') && substr_count($b, '>folgt</span>') === 3, 'Links gespeichert und maskiert');

// ---------- öffentlich ----------
$r = $post('start', ['aktion' => 'sichtbar', 'wert' => '1']);
t($r[0] === 303 && $setting('loona_public') === '1', 'Besitzerin schaltet öffentlich');
$pub = [];
foreach ($seiten as $s) { [$c, $b] = $http($s === 'start' ? 'loona.php' : "loona.php?seite=$s"); if ($c !== 200 || str_contains($b, 'lo-chefin') || str_contains($b, 'lo-bearbeiten') || str_contains($b, '<form') || str_contains($b, 'noindex') || str_contains($b, 'Zzklarname')) $pub[] = "$s($c)"; }
t(!$pub, 'öffentlich: Gäste lesen alles, ohne Formulare ' . implode(' ', $pub));
$wort = array_filter($seiten, fn($s) => preg_match('/flauschbande|community-regeln|seite=regeln/i', $http($s === 'start' ? 'loona.php' : "loona.php?seite=$s")[1] . $alle[$s][1]));
t(!$wort && !array_filter(['flauschbande', 'regeln'], fn($s) => $http("loona.php?seite=$s")[0] !== 404 || $http("loona.php?seite=$s", 'chefin')[0] !== 404),
    'entfernte Unterseiten: nirgends mehr genannt, alte Adressen 404 ' . implode(' ', $wort));
$b = $http('loona.php?seite=conventions')[1];
t(!str_contains($b, 'Altes Treffen') && str_contains($b, 'Eurofurence 31'), 'vergangene Termine sehen Gäste nicht');
t($http('loona.php?seite=nichts')[0] === 404, 'öffentlich: unbekannte Unterseite → 404');
foreach (['gast', 'mitglied', 'admin', 'vorschau'] as $jar) {
    $vor = [$setting('loona_termine'), $setting('loona_links')];
    $c = [$http('loona.php', $jar, ['aktion' => 'sichtbar', 'wert' => '0'])[0], $http('loona.php?seite=kontakt', $jar, ['aktion' => 'links', 'telegram' => 'https://boese.example/x'])[0], $http('loona.php?seite=conventions', $jar, $neu)[0]];
    t($c === [403, 403, 403] && $setting('loona_public') === '1' && [$setting('loona_termine'), $setting('loona_links')] === $vor, "öffentlich: $jar kann nichts ändern (" . implode(',', $c) . ')');
    if ($jar !== 'gast') t(!str_contains($http('loona.php?seite=kontakt', $jar)[1], 'lo-bearbeiten'), "öffentlich: $jar ohne Bearbeiten-Formulare");
}

// ---------- nirgends gelistet ----------
pages_sync();
$st = $db->query("SELECT COUNT(*) FROM pages WHERE slug = 'loona.php'");
$anz = (int)$st->fetchColumn(); $st->closeCursor(); unset($st);   // offene Abfrage hielte bei SQLite den alten Stand fest
t($anz === 0 && in_array('loona.php', PAGE_IGNORE, true), 'auch öffentlich nicht im Seitenregister');
foreach (['index.php', 'search.php?q=loona', 'search.php?q=sylvie'] as $p) t(!str_contains($http($p)[1], 'loona.php'), "nicht verlinkt: $p");
$post('start', ['aktion' => 'sichtbar', 'wert' => '0']);
t($setting('loona_public') === '0' && $gleich('loona.php', 'gast'), 'wieder versteckt → normale 404');
// ---------- eigene Domain (im Betrieb setzt nginx die Werte als FastCGI-Parameter, hier der Test-Router) ----------
require_once $root . '/inc/data/loona/domain.php';
$D = 'loona.example';
$dm = static function (string $seite, string $datei = '', string $jar = 'gast', ?array $post = null) use ($http, $D): array {
    return $http('loona.php', $jar, $post, true, '', array_merge(['X-Test-Domain: ' . $D], $seite !== '' ? ['X-Test-Seite: ' . $seite] : [], $datei !== '' ? ['X-Test-Datei: ' . $datei] : []));
};
$neutral = static fn(array $r, int $code) => $r[0] === $code && $r[1] === LOONA_LEER && !preg_match('/^Set-Cookie:/mi', $r[2]);
t($setting('loona_public') === '0', 'Domain-Modus: Ausgangslage versteckt');
$zu = array_filter($seiten, fn($s) => !$neutral($dm($s), 404));
t(!$zu && $neutral($dm('start', '', 'chefin'), 404) && $neutral($dm('', 'stil'), 404) && $neutral($dm('gibtsnicht'), 404), 'versteckt: überall nur die neutrale Seite, auch für die Besitzerin ' . implode(' ', $zu));
t(!preg_match('/Sylvie|Loona|ghost/i', LOONA_LEER) && str_contains(LOONA_LEER, 'noindex') && str_contains(LOONA_LEER, 'Hier ist noch nichts.'), 'neutrale Seite ohne Hinweis');
file_put_contents($domFile, "$D\n");
t($gleich('loona.php', 'gast') && $gleich('loona.php?seite=ueber', 'mitglied'), 'Domain an, Seite versteckt: Hauptseite zeigt die normale 404, keine Weiterleitung');
t(!str_contains($http('loona.php', 'chefin')[1], $D), 'versteckt: auch kein Hinweis auf die Domain');

set_setting('loona_public', '1');
foreach (['loona.php', 'loona.php?seite=ueber', 'loona.php?seite=nichts'] as $p) foreach (['gast', 'mitglied', 'admin', 'vorschau'] as $jar) {
    $r = $http($p, $jar);
    if ($r[0] !== 404 || str_contains($r[1] . $r[2], $D) || !$gleich($p, $jar)) t(false, "Domain an: $jar sieht $p ($r[0])");
}
t($http('loona.php', 'gast', ['aktion' => 'sichtbar', 'wert' => '0'])[0] === 404 && $setting('loona_public') === '1', 'Domain an: Hauptseite zeigt allen anderen die normale 404, ohne Weiterleitung oder Hinweis auf die Domain');
$c = $http('loona.php?seite=kontakt', 'chefin');
t($c[0] === 200 && str_contains($c[1], 'lo-bearbeiten') && str_contains($c[1], 'öffentlich unter') && str_contains($c[1], "href=\"https://$D/kontakt\""), 'Besitzerin: Bearbeitungsansicht mit Hinweis auf die Domain');

$alles = ''; $schlecht = [];
foreach ($seiten as $s) foreach (['gast', 'chefin'] as $jar) {
    [$code, $b, $h] = $dm($s, '', $jar); $alles .= $h . $b;
    if ($code !== 200 || !str_contains($b, '</html>') || preg_match('/<form|<input|lo-chefin|lo-bearbeiten|noindex| style=|data-no-sitenav|loona\.php|<!--|csrf/i', $b) || preg_match('/^(Set-Cookie|X-Powered-By|Content-Security-Policy):/mi', $h)) $schlecht[] = "$s($jar $code)";
}
t(!$schlecht, 'Domain-Modus: reine Leseansicht als Gast, auch für die Besitzerin, ohne Cookie ' . implode(' ', $schlecht));
$u = $dm('ueber')[1];
t(str_contains($u, "<link rel=\"canonical\" href=\"https://$D/ueber\">") && str_contains($u, "property=\"og:url\" content=\"https://$D/ueber\"") && str_contains($u, 'href="/"') && str_contains($u, 'href="/grenzen"') && str_contains($u, 'href="/a/stil.css?v='), 'schöne Adressen, canonical, neutrale Dateipfade');
foreach (array_keys(LOONA_DATEIEN) as $f) {
    [$code, $b, $h] = $dm('', $f); $alles .= $h . $b;
    t($code === 200 && strlen($b) > 100 && !preg_match('#/\*|<!--|SPDX|^\s*//#m', $b), "Datei „{$f}“ ohne Kommentare");
}
foreach (array_keys(LOONA_BILDER) as $f) {
    [$code, $b, $h] = $dm('', "b-$f"); $alles .= $h;
    $masse = @getimagesizefromstring($b) ?: [];
    t($code === 200 && str_contains($h, 'image/webp') && array_slice($masse, 0, 2) === array_slice(LOONA_BILDER[$f], 0, 2) && !preg_match('/EXIF|XMP |ICCP/', $b), "Bild „{$f}“: richtige Maße, ohne Zusatzdaten");
}
t($neutral($dm('', 'b-nichts'), 404) && $neutral($dm('', 'b-../ref'), 404) && $neutral($dm('', 'ref'), 404), 'unbekanntes Bild → neutrale 404');
t(!preg_match('/ghost|gravatar|github|nexus|sitenav|csrf|spdx|agpl|(^|[^a-z])gn[-_]|--gn|zzklarname/i', $alles, $m), 'keine verräterischen Wörter ' . json_encode($m));
t(str_contains($dm('privatsphaere')[1], 'keine Zugriffsprotokolle') && !str_contains($http('loona.php?seite=privatsphaere', 'chefin')[1], 'keine Zugriffsprotokolle'), 'Absatz zum Besuch nur unter der eigenen Domain');
t($neutral($dm('start', '', 'chefin', ['aktion' => 'sichtbar', 'wert' => '0']), 405) && $setting('loona_public') === '1', 'Domain-Modus: POST abgewiesen, nichts geändert');
t($neutral($dm('gibtsnicht'), 404) && $neutral($dm('', 'gibtsnicht'), 404) && $neutral($dm(''), 404), 'Unbekanntes → neutrale 404');
set_setting('maintenance', '1');
t($neutral($dm('ueber'), 503), 'Wartung: neutrale 503');
set_setting('maintenance', '0');
file_put_contents($domFile, "Kaputt Domain/..\n");
t($http('loona.php')[0] === 200, 'ungültige Datei: keine Weiterleitung');
unlink($domFile);
t($http('loona.php')[0] === 200 && !str_contains($http('loona.php', 'chefin')[1], 'öffentlich unter'), 'ohne Domain wie bisher');
set_setting('loona_public', '0');

t(!str_contains(file_get_contents("$tmp/srv.log"), 'PHP Fatal'), 'kein PHP-Fehler im Serverprotokoll');

echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
