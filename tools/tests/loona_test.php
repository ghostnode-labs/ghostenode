<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Persönliche Seite der Besitzerin (loona.php): unter der Hauptadresse nur für die Besitzerin (sonst wie eine fehlende Adresse, go.php),
 * Rechte, CSRF, Maskierung, alle Unterseiten, Dateien, Grenzen der Eingaben, eigene Domain.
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
if ($f === "__fehlt") { $u = (string)$_GET["u"]; $_SERVER["REQUEST_URI"] = $u; $_SERVER["REDIRECT_URL"] = parse_url($u, PHP_URL_PATH); $_SERVER["REDIRECT_STATUS"] = "404"; $_SERVER["REDIRECT_QUERY_STRING"] = (string)parse_url($u, PHP_URL_QUERY); $_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = "/go.php"; $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["QUERY_STRING"] = ""; $_GET = $_POST = $_REQUEST = []; require "go.php"; exit; }   // wie Apache bei „ErrorDocument 404 /go.php“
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

// ---------- unter der Hauptadresse: für alle anderen wie eine fehlende Adresse ----------
// Token sind je Aufruf egal; der „Vorschau beenden“-Balken (nur die Person selbst in „Ansicht als Rolle“) verrät nichts über die Seite
$norm = static fn(string $x) => preg_replace(['/value="[A-Za-z0-9_-]{40,}"/', '/content="[A-Za-z0-9_-]{40,}"/', '#\s*<div class="sb-preview vo-bar".*?</style>\s*#s'], ['TOKEN', 'TOKEN', ''], $x);
$koepfe = static function (string $h): array {
    $out = [];
    foreach (['cache-control', 'expires', 'pragma', 'content-type', 'x-robots-tag', 'location', 'set-cookie'] as $k)
        $out[$k] = preg_match_all('/^' . $k . ':\s*(.*?)\r?$/mi', $h, $m) ? ($k === 'set-cookie' ? count($m[1]) : implode('|', $m[1])) : '';
    return $out;
};
$gleich = static function (string $pfad, string $jar, ?array $post = null) use ($http, $norm, $koepfe): bool {
    $a = $http($pfad, $jar, $post); $b = $http('__fehlt?u=' . rawurlencode('/' . $pfad), $jar, $post);
    $ok = $a[0] === 404 && $b[0] === 404 && $norm($a[1]) === $norm($b[1]) && $koepfe($a[2]) === $koepfe($b[2]);
    if (!$ok) echo "     {$jar} {$pfad}: {$a[0]}/{$b[0]} " . json_encode([array_diff_assoc($koepfe($a[2]), $koepfe($b[2])), array_diff_assoc($koepfe($b[2]), $koepfe($a[2]))]) . (($norm($a[1]) === $norm($b[1])) ? '' : ' Inhalt anders') . "\n";
    return $ok;
};
$andere = ['gast', 'mitglied', 'admin', 'vorschau'];
$pfade = ['loona.php', 'loona.php?seite=grenzen', 'loona.php?seite=nichts', 'loona.php?seite[]=x', 'loona.php?api=1', 'loona.php?datei=stil', 'loona.php?datei=skript', 'loona.php?datei=b-ref', 'loona.php?datei=b-nichts', 'loona.php?datei[]=x'];
$ueberall = static function (string $lage) use ($andere, $pfade, $gleich, $http, $setting, $db): void {
    foreach ($andere as $jar) t(!array_filter($pfade, fn($p) => !$gleich($p, $jar)), "{$lage}: {$jar} sieht überall genau die Antwort einer fehlenden Adresse (Status, Inhalt, Kopfzeilen)");
    $vor = [$setting('loona_public'), $setting('loona_termine'), $setting('loona_links')];
    foreach ($andere as $jar) t($gleich('loona.php', $jar, ['aktion' => 'sichtbar', 'wert' => '1']) && $gleich('loona.php?seite=kontakt', $jar, ['aktion' => 'links', 'telegram' => 'https://boese.example/x']), "{$lage}: POST von {$jar} wie bei fehlender Adresse");
    t([$setting('loona_public'), $setting('loona_termine'), $setting('loona_links')] === $vor, "{$lage}: POST ändert nichts");
};
t($setting('loona_public') === '', 'Standard: Schalter „öffentlich“ ist aus');
$ueberall('versteckt');
$spur = [];
foreach ($seiten as $s) { [$c, $b] = $http("loona.php?seite=$s"); if ($c !== 404 || preg_match('/Sylvie|Loona|loona\.css/i', preg_replace('/loona\.php[^"<]*/', '', $b))) $spur[] = "$s($c)"; }
t(!$spur, 'versteckt: keine Unterseite verrät etwas ' . implode(' ', $spur));

// ---------- Besitzerin ----------
$alle = [];
foreach ($seiten as $s) $alle[$s] = $http($s === 'start' ? 'loona.php' : "loona.php?seite=$s", 'chefin');
$kaputt = array_keys(array_filter($alle, fn($r) => $r[0] !== 200 || preg_match('/<b>(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>/', $r[1]) || !str_contains($r[1], '</html>')));
t(!$kaputt, 'Besitzerin: alle Unterseiten laden ohne Fehler ' . implode(' ', $kaputt));
// Ohne gespeicherte Texte zeigt jede Seite genau das bisherige HTML (Leerraum egal). Die Prüfsummen stammen aus dem Stand vor den
// änderbaren Texten; wer eine Vorgabe absichtlich ändert, trägt hier die neue Summe ein (sie steht in der Fehlermeldung).
function vorgabe_hash(string $b): string {
    preg_match('#<title>.*?</title>\s*<meta name="description" content="[^"]*">#s', $b, $k); preg_match('#<main\b.*</main>#s', $b, $m);
    $h = ($k[0] ?? '') . ($m[0] ?? '');
    $h = preg_replace(['/<input type="hidden" name="_csrf" value="[^"]*">/', '/CSRF/', '#<p class="lo-naechstes">.*?</p>#s', '#<ol class="lo-zeit">.*?</ol>#s', '/\?v=(\d+|V)/', '/&amp;v=(\d+|V)/', '/\d\d:\d\d Uhr\. [^<]+|UHR/', '/&#0?39;/'], ['', '', '', '', '', '', '', "'"], $h);
    return substr(hash('sha256', preg_replace(['/\s+/', '/> </'], [' ', '><'], $h)), 0, 16);
}
$SUMMEN = ['start' => 'f55d93b7acde9236', 'ueber' => 'a6347a09eb77e5bc', 'furry' => '787733ba758d7c09', 'vrchat' => 'd3e56d3e2b75c9c2', 'gaming' => '9818b38bb1c949e8', 'technik' => 'd0af149950e077c8', 'musik' => '3eaa91aeca2cd776', 'conventions' => '7fd5445e6f7da2f6', 'fursona' => 'ff3a16e2eeb11fad', 'fursuit' => 'fd93986c2c7fa03f', 'sylvanclub' => 'e2e25ef83551df00', 'grenzen' => 'a528e532ef360729', 'kontakt' => '3613523cb08543ac', 'privatsphaere' => 'c4af1039a695a16a'];
$anders = [];
foreach ($seiten as $s) if (($h = vorgabe_hash($alle[$s][1])) !== $SUMMEN[$s]) $anders[] = "$s=$h";
t(!$anders, 'Vorgaben: alle Seiten unverändert ' . implode(' ', $anders));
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
t(!array_filter(array_keys(LOONA_BILDER), fn($b) => substr_count($bilder, "loona.php?datei=b-$b&amp;v=") !== 1), 'jedes Bild genau einmal auf der Seite');
// Dateien: nur für die Besitzerin, nur feste Namen, nichts mehr unter assets/
foreach (['stil' => 'text/css', 'skript' => 'text/javascript'] as $f => $typ) {
    [$c, $b, $h] = $http("loona.php?datei=$f", 'chefin');
    t($c === 200 && str_contains($h, $typ) && preg_match('/^Cache-Control: private,/mi', $h) && !preg_match('/^(Pragma|Expires):/mi', $h) && $b === file_get_contents(LOONA_DATEI_ORDNER . '/' . LOONA_HAUPT_DATEIEN[$f][0]), "Besitzerin: ?datei=$f kommt privat an");
}
$kaputt = array_filter(array_keys(LOONA_BILDER), function (string $f) use ($http): bool { [$c, $b, $h] = $http("loona.php?datei=b-$f", 'chefin'); return $c !== 200 || !str_contains($h, 'image/webp') || !preg_match('/^Cache-Control: private,/mi', $h) || $b !== file_get_contents(LOONA_DATEI_ORDNER . "/$f.webp"); });
t(!$kaputt, 'Besitzerin: alle Bilder kommen privat an ' . implode(' ', $kaputt));
foreach (['loona.php?datei=b-nichts', 'loona.php?datei=ref', 'loona.php?datei=../seite.php', 'loona.php?datei=b-../ref', 'loona.php?datei=LIZENZ.txt', 'loona.php?datei=', 'loona.php?datei[]=stil'] as $p) t($http($p, 'chefin')[0] === 404, "falscher Dateiname → 404: $p");
t(str_contains($alle['start'][1], 'href="loona.php?datei=stil&amp;v=') && str_contains($alle['start'][1], 'src="loona.php?datei=skript&amp;v=') && !preg_match('#assets/(css|js|img)/loona[./]#', $bilder), 'Seite verweist nur noch auf ?datei=');
t(!glob("$root/assets/img/loona/*") && !is_file("$root/assets/css/loona.css") && !is_file("$root/assets/js/loona.js") && is_file("$root/assets/img/pages/loona.svg"), 'keine Bilder, kein Stil, kein Skript mehr öffentlich unter assets/');
t(str_contains((string)file_get_contents("$root/.htaccess"), 'RedirectMatch 404 ^.*/inc/.*$'), 'inc/ ist per .htaccess gesperrt');
preg_match_all("/'loona\.php\?seite=([a-z]+)'/", (string)file_get_contents(__DIR__ . '/emoji_test.php'), $m);
t($m[1] && !array_diff($m[1], $seiten), 'emoji_test ruft nur vorhandene Unterseiten auf ' . implode(' ', array_diff($m[1], $seiten)));
t(loona_noch('2027-08-18', '2027-08-22', '2027-08-17') === 'morgen' && loona_noch('2027-08-18', '2027-08-22', '2027-08-20') === 'läuft gerade' && loona_noch('2027-08-18', '', '2027-08-18') === 'heute'
    && loona_noch('2027-08-18', '2027-08-22', '2026-12-30') === 'noch 231 Tage' && loona_noch('2027-08-18', '2027-08-22', '2027-08-23') === '' && loona_noch('') === '', 'Tage bis zum Termin');
t(loona_blaettern('start') === [null, 'ueber'] && loona_blaettern('kontakt') === ['privatsphaere', null], 'Blättern in Menüreihenfolge');

$kekse = array_filter(['loona.php', 'loona.php?seite=kontakt', 'loona.php?datei=stil'], fn($p) => preg_match('/^Set-Cookie:/mi', $http($p, 'chefin')[2]));
t(!$kekse, 'Besitzerin: Sitzungs-Cookie wird nicht ohne Ablaufdatum neu gesetzt („angemeldet bleiben“ bleibt) ' . implode(' ', $kekse));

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

// ---------- Texte selbst ändern ----------
require_once $root . '/inc/data/loona/editor.php';
$felder = []; $schlecht = [];
foreach ($seiten as $s) {
    $felder[$s] = loona_felder($s);
    foreach ($felder[$s] as $k => [$art, $v]) {
        if (!str_starts_with($k, "$s.") || !isset(LOONA_TEXT_NAMEN[$k]) || !isset(LOONA_TEXT_ARTEN[$art])) $schlecht[] = $k;
        if (loona_text_sauber($v, $art !== 'text') !== $v || mb_strlen($v) > LOONA_TEXT_FELD) $schlecht[] = "$k:vorgabe";
    }
    if (!isset($felder[$s]["$s.titel"])) $schlecht[] = "$s:ohne Titel";
}
$schluessel = array_merge(...array_values(array_map('array_keys', $felder)));
t(!$schlecht && !array_diff(array_keys(LOONA_TEXT_NAMEN), $schluessel) && count($schluessel) === count(array_unique($schluessel)),
    count($schluessel) . ' Textfelder: fester Schlüssel „seite.name“, Beschriftung, saubere Vorgabe ' . implode(' ', $schlecht));
$seitenUrl = static fn(string $s) => "loona.php?seite=$s";
$texte = static fn(): array => (array)json_decode($setting('loona_texte') ?: '{}', true);
$standJetzt = static fn(string $s) => loona_texte_stand($s, $texte());
$senden = static fn(string $s, array $t, string $knopf = 'speichern', array $mehr = []) => $http("loona.php?seite=$s", 'chefin', $mehr + ['aktion' => 'texte', 'knopf' => $knopf, 'stand' => $standJetzt($s), 't' => $t]);
$zurueck = static fn(string $s) => $http("loona.php?seite=$s", 'chefin', ['aktion' => 'texte_zurueck', 'stand' => $standJetzt($s)]);
$dom = static function (string $html): DOMXPath { $d = new DOMDocument(); libxml_use_internal_errors(true); $d->loadHTML('<?xml encoding="utf-8">' . $html); libxml_clear_errors(); return new DOMXPath($d); };
$main = static fn(string $html): string => preg_match('#<main\b.*</main>#s', $html, $m) ? $m[0] : '';

// Rechte
foreach ($andere as $jar) t(!array_filter(['loona.php?bearbeiten=1', 'loona.php?seite=grenzen&bearbeiten=1', 'loona.php?datei=editor', 'loona.php?datei=editorstil'], fn($p) => !$gleich($p, $jar))
    && $gleich('loona.php?seite=ueber', $jar, ['aktion' => 'texte', 'knopf' => 'speichern', 't' => ['ueber.titel' => 'Fremd']])
    && $gleich('loona.php?seite=ueber', $jar, ['aktion' => 'texte', 'knopf' => 'vorschau', 't' => ['ueber.titel' => 'Fremd']])
    && $gleich('loona.php?seite=ueber', $jar, ['aktion' => 'texte_zurueck']), "Texte: {$jar} bekommt bei Editor, Speichern, Vorschau und Zurücknehmen die normale 404");
t($setting('loona_texte') === '', 'Texte: andere speichern nichts');
foreach (['editor' => 'text/javascript', 'editorstil' => 'text/css'] as $f => $typ) { [$c, , $h] = $http("loona.php?datei=$f", 'chefin'); t($c === 200 && str_contains($h, $typ) && preg_match('/^Cache-Control: private,/mi', $h), "Besitzerin: ?datei=$f kommt privat an"); }

// Editor
$schlecht = [];
foreach ($seiten as $s) {
    [$c, $b, $h] = $http("loona.php?seite=$s&bearbeiten=1", 'chefin'); $x = $dom($b);
    if ($c !== 200 || !str_contains($h, 'no-store') || !str_contains($b, 'noindex') || $x->query('//h1')->length !== 1) $schlecht[] = "$s:aufbau";
    if ($x->query('//textarea')->length !== count($felder[$s])) $schlecht[] = "$s:felder";
    foreach ($x->query('//textarea') as $el) if ($x->query('//label[@for="' . $el->getAttribute('id') . '"]')->length !== 1) $schlecht[] = "$s:label";
    if (preg_match('/<script(?![^>]*src=)[^>]*>\s*\S| style=/', $b) || str_contains($b, 'lo-chefin') || str_contains($b, 'value="vorschau"') === false) $schlecht[] = "$s:inline/kasten";
    if ($x->query('//span[@class="lo-marke-neu" and not(@hidden)]')->length) $schlecht[] = "$s:geändert ohne Änderung";
}
t(!$schlecht, 'Editor: jede Unterseite, alle Felder beschriftet ' . implode(' ', array_unique($schlecht)));
t(str_contains($http('loona.php?seite=ueber', 'chefin')[1], 'href="loona.php?seite=ueber&amp;bearbeiten=1">Texte bearbeiten</a>'), 'Kasten „nur für dich“: Knopf „Texte bearbeiten“');

// Unverändert speichern = nichts gespeichert, auch mit Windows-Zeilenumbrüchen
$vorgaben = static fn(string $s) => array_map(static fn($f) => str_replace("\n", "\r\n", $f[1]), $felder[$s]);
$r = $senden('ueber', $vorgaben('ueber'));
t($r[0] === 303 && str_contains($r[2], 'm=texte_gleich') && $setting('loona_texte') === '', 'Vorgabe = Text: wird nicht gespeichert');

// CSRF und Herkunft
foreach (['ohne Token' => [false, ''], 'fremde Herkunft' => [true, 'https://boese.example']] as $name => [$csrf, $origin]) {
    foreach (['texte', 'texte_zurueck'] as $a) {
        $c = $http('loona.php?seite=ueber', 'chefin', ['aktion' => $a, 'knopf' => 'speichern', 't' => ['ueber.titel' => 'X']], $csrf, $origin)[0];
        t($c === 403 && $setting('loona_texte') === '', "CSRF: $a $name abgewiesen ($c)");
    }
}

// Speichern, Meldung, Audit
$r = $senden('ueber', ['ueber.titel' => 'Ganz ich', 'ueber.haupt' => "Erster Absatz.\r\n\r\n\r\nZweiter **fett** mit [Link](musik)\r\nund Zeile 🦊", 'ueber.kurz' => "Name: Sylvie\n\nOhne Doppelpunkt"]);
t($r[0] === 303 && str_contains($r[2], 'loona.php?seite=ueber&m=texte'), 'Speichern → 303');
t(array_keys($texte()) === ['ueber.haupt', 'ueber.kurz', 'ueber.titel'], 'nur Abweichungen gespeichert');
$b = $http('loona.php?seite=ueber&m=texte', 'chefin')[1];
t(str_contains($b, '<h1>Ganz ich</h1>') && str_contains($b, '<title>Ganz ich · Sylvie / Loona</title>') && str_contains($b, '<p class="lo-gross">Erster Absatz.</p>')
    && str_contains($b, '<p>Zweiter <strong>fett</strong> mit <a href="loona.php?seite=musik">Link</a><br>und Zeile <span class="user-content" aria-hidden="true">🦊</span></p>')
    && str_contains($b, '<dt>Name</dt><dd>Sylvie</dd><dd>Ohne Doppelpunkt</dd>') && str_contains($b, 'Texte gespeichert.') && !str_contains($b, 'Beides bin ich'), 'neuer Text steht auf der Seite');
$a = $db->query("SELECT action, detail FROM audit_log WHERE action = 'Persönliche Seite' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM);
t($a && $a[1] === 'Texte geändert', 'Audit ohne Inhalt');
$b = $http('loona.php?seite=ueber&bearbeiten=1', 'chefin')[1];
t($dom($b)->query('//span[@class="lo-marke-neu" and not(@hidden)]')->length === 3 && str_contains($b, 'name="vorgabe" value="ueber.haupt"') && str_contains($b, 'Letzte Änderung zurücknehmen'), 'Editor: „geändert“, Vorgabe-Knopf, Zurücknehmen');
$r = $senden('ueber', ['ueber.titel' => 'Ungespeichert'], 'speichern', ['vorgabe' => 'ueber.haupt']);
t($r[0] === 200 && str_contains($r[1], 'Beides bin ich') && str_contains($r[1], '>' . "\n" . 'Ungespeichert</textarea>') && str_contains($r[1], 'Noch nicht gespeichert') && $texte()['ueber.titel'] === 'Ganz ich', 'Vorgabe wiederherstellen: nur im Formular, andere Eingaben bleiben');

// Vorschau speichert nichts
$vor = [$setting('loona_texte'), $setting('loona_texte_alt')];
$r = $senden('ueber', ['ueber.titel' => 'Nur Vorschau', 'ueber.haupt' => "Probe \"eins\"\r\n\r\nzwei"], 'vorschau');
t($r[0] === 200 && str_contains($r[2], 'no-store') && str_contains($r[1], '<h1>Nur Vorschau</h1>') && str_contains($r[1], '<p>zwei</p>') && str_contains($r[1], 'Zurück zum Bearbeiten')
    && str_contains($r[1], 'name="t[ueber.titel]" value="Nur Vorschau"') && str_contains($r[1], "value=\"Probe &quot;eins&quot;\n\nzwei\"") && !str_contains($r[1], 'lo-chefin'), 'Vorschau zeigt die Eingaben');
t([$setting('loona_texte'), $setting('loona_texte_alt')] === $vor, 'Vorschau speichert nichts');
$r = $senden('ueber', ['ueber.titel' => 'Nur Vorschau'], 'zurueck');
t($r[0] === 200 && str_contains($r[1], "\nNur Vorschau</textarea>") && str_contains($r[1], 'data-ungespeichert') && $setting('loona_texte') === $vor[0], 'Zurück zum Bearbeiten: Eingaben bleiben');

// Zurücknehmen
$senden('ueber', ['ueber.titel' => 'Fassung B']);
$r = $zurueck('ueber');
t(str_contains($r[2], 'm=texte_zurueck') && $texte()['ueber.titel'] === 'Ganz ich', 'Letzte Änderung zurücknehmen');
$zurueck('ueber');
t($texte()['ueber.titel'] === 'Fassung B', 'nochmal: wieder da');
t(str_contains($zurueck('furry')[2], 'm=texte_nichts'), 'ohne vorige Fassung nichts zu tun');
$senden('ueber', array_merge($vorgaben('ueber'), ['ueber.titel' => '']));
t($texte() === [] && $setting('loona_texte') === '{}', 'alles auf Vorgabe (leerer Titel = Vorgabe): nichts gespeichert');
$zurueck('ueber');
t(($texte()['ueber.titel'] ?? '') === 'Fassung B', 'auch das lässt sich zurücknehmen');
set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');

// zwei Tabs: wer auf altem Stand speichert, bekommt erst eine Rückfrage
set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');
$standVon = static function (string $html) use ($dom): string { $n = $dom($html)->query('//form//input[@name="stand"]')->item(0); return $n ? $n->getAttribute('value') : ''; };
$tabA = $standVon($http('loona.php?seite=ueber&bearbeiten=1', 'chefin')[1]);
$senden('ueber', ['ueber.titel' => 'Aus Tab B']);
$vor = [$setting('loona_texte'), $setting('loona_texte_alt')];
$a = ['aktion' => 'texte', 'stand' => $tabA, 't' => ['ueber.titel' => 'Aus Tab A']];
$r = $http('loona.php?seite=ueber', 'chefin', $a + ['knopf' => 'speichern']);
t($tabA !== '' && $r[0] === 200 && str_contains($r[1], 'Diese Seite wurde inzwischen woanders geändert.') && str_contains($r[1], 'value="trotzdem"') && str_contains($r[1], 'Neu laden')
    && str_contains($r[1], "\nAus Tab A</textarea>") && $standVon($r[1]) === $tabA && [$setting('loona_texte'), $setting('loona_texte_alt')] === $vor, 'zwei Tabs: nichts geschrieben, Eingaben bleiben, Rückfrage');
$ohne = $http('loona.php?seite=ueber', 'chefin', ['aktion' => 'texte', 'knopf' => 'speichern', 't' => ['ueber.titel' => 'Ohne Stand']]);
t($ohne[0] === 200 && [$setting('loona_texte'), $setting('loona_texte_alt')] === $vor, 'ohne Prüfsumme wird nichts überschrieben');
$v = $http('loona.php?seite=ueber', 'chefin', $a + ['knopf' => 'vorschau']);
$z = $http('loona.php?seite=ueber', 'chefin', $a + ['knopf' => 'zurueck']);
t($standVon($v[1]) === $tabA && $standVon($z[1]) === $tabA && str_contains($z[1], 'value="trotzdem"'), 'Vorschau und Zurück reichen die alte Prüfsumme weiter');
$r = $http('loona.php?seite=ueber', 'chefin', $a + ['vorgabe' => 'ueber.haupt']);
t(str_contains($r[1], 'woanders geändert') && $standVon($r[1]) === $tabA && $setting('loona_texte') === $vor[0], 'Vorgabe wiederherstellen auf altem Stand: Hinweis, nichts geschrieben');
$r = $http('loona.php?seite=ueber', 'chefin', ['aktion' => 'texte_zurueck', 'stand' => $tabA]);
t($r[0] === 200 && str_contains($r[1], 'woanders geändert') && str_contains($r[1], 'Trotzdem zurücknehmen') && [$setting('loona_texte'), $setting('loona_texte_alt')] === $vor, 'Zurücknehmen auf altem Stand: erst Rückfrage');
$r = $http('loona.php?seite=ueber', 'chefin', $a + ['knopf' => 'trotzdem']);
t($r[0] === 303 && $texte()['ueber.titel'] === 'Aus Tab A', '„Trotzdem speichern“');
$r = $http('loona.php?seite=ueber', 'chefin', $a + ['knopf' => 'speichern']);
t($r[0] === 303 && str_contains($r[2], 'm=texte_gleich'), 'doppelt abgeschickt: keine Rückfrage, nichts zu tun');
$r = $http('loona.php?seite=ueber', 'chefin', ['aktion' => 'texte_zurueck', 'stand' => $tabA, 'trotzdem' => '1']);
t($r[0] === 303 && $texte()['ueber.titel'] === 'Aus Tab B', '„Trotzdem zurücknehmen“');
$b = $http('loona.php?seite=ueber&m=texte', 'chefin')[1];
t(str_contains($b, 'data-entwurf-weg="ueber"') && str_contains($b, '?datei=editor&amp;') && !str_contains($http('loona.php?seite=ueber', 'chefin')[1], '?datei=editor'), 'nach dem Speichern räumt das Skript den Entwurf weg, sonst lädt es nicht');
set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');

// keine Links in Links (Kacheln und Wegweiser stehen selbst in einem Link) – am rohen HTML geprüft
$verschachtelt = static function (string $html): bool {
    preg_match_all('#<(/?)a\b#i', $html, $m);
    $tiefe = 0;
    foreach ($m[1] as $zu) { $tiefe += $zu === '' ? 1 : -1; if ($tiefe > 1) return true; }
    return false;
};
foreach ($seiten as $s) $senden($s, array_map(fn($f) => $f[0] === 'paare' ? '[L](ueber): [W](musik)' : '**[L](ueber)** [W](musik)', $felder[$s]));
$schlecht = array_filter($seiten, fn($s) => ($r = $http($seitenUrl($s), 'chefin'))[0] !== 200 || $verschachtelt($r[1]));
$b = $http('loona.php', 'chefin')[1];
t($verschachtelt('<a><a></a></a>') && !$schlecht && str_contains($b, '<h3><strong>L</strong> W</h3>') && str_contains($b, '<span><strong>L</strong> W</span>'), 'nirgends ein Link in einem Link ' . implode(' ', $schlecht));
$x = $dom($http('loona.php?bearbeiten=1&seite=start', 'chefin')[1]);
$ohneHinweis = 0; foreach ($x->query('//textarea') as $el) if (str_contains($x->query('//*[@id="' . $el->getAttribute('aria-describedby') . '"]')->item(0)->textContent, 'ohne Links')) $ohneHinweis++;
t($ohneHinweis === 19, "Editor: Hinweis „ohne Links“ bei Kacheln und Wegweiser ($ohneHinweis)");
set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');

$senden('ueber', ['ueber.titel' => 'Bleibt']); $vor = $setting('loona_texte');
foreach ([['unbekannt.feld' => 'x'], ['ueber.nix' => 'x'], ['gaming.titel' => 'x'], ['ueber.titel' => ['a']], ['ueber.titel' => "\xff\xfe"], ['ueber.haupt' => str_repeat('ä', LOONA_TEXT_FELD + 1)]] as $f) {
    $r = $senden('ueber', $f + ['ueber.kurz_titel' => 'Meine Eingabe']);
    t($r[0] === 200 && str_contains($r[1], 'Gespeichert wurde nichts') && str_contains($r[1], "\nMeine Eingabe</textarea>") && $setting('loona_texte') === $vor, 'abgelehnt: ' . substr((string)json_encode($f, JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 50));
}
$r = $senden('ueber', ['ueber.haupt' => str_repeat('ä', LOONA_TEXT_FELD)]);
t($r[0] === 303 && mb_strlen($texte()['ueber.haupt']) === LOONA_TEXT_FELD, 'genau 4000 Zeichen passen');
$senden('ueber', ['ueber.titel' => "a\u{202E}b\nc\x00d", 'ueber.haupt' => "a\u{2066}b\x07c\u{2028}d"]);
t($texte()['ueber.titel'] === 'ab c d' && $texte()['ueber.haupt'] === "abc\nd", 'keine Steuer- oder Richtungszeichen, Zeilenumbrüche nur mehrzeilig');
set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');
$voll = null;
foreach ($seiten as $s) {
    $mehr = array_keys(array_filter($felder[$s], fn($f) => $f[0] !== 'text'));
    $r = $senden($s, array_fill_keys($mehr, str_repeat('x', LOONA_TEXT_FELD)));
    if ($r[0] === 200) { $voll = $r; break; }
}
t($voll !== null && str_contains($voll[1], 'mehr als 60.000 Zeichen') && str_contains($voll[1], str_repeat('x', LOONA_TEXT_FELD)) && loona_texte_summe($texte()) <= LOONA_TEXT_GESAMT && loona_texte_summe($texte()) > 40000, 'Gesamtgrenze: verständliche Meldung, nichts abgeschnitten');
set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');

// Auszeichnung und XSS
$_SERVER['GN_LOONA_DOMAIN'] = '';
t(loona_zeile('[x](javascript:alert(1))') === '[x](javascript:alert(1))' && loona_zeile('[x](https://boese.example)') === '[x](https://boese.example)' && loona_zeile('[x](admin)') === '[x](admin)'
    && loona_zeile('**[x](musik)**') === '<strong><a href="loona.php?seite=musik">x</a></strong>' && loona_zeile('[**x**](musik)') === '<a href="loona.php?seite=musik"><strong>x</strong></a>'
    && loona_zeile('[[x](musik)](musik)') === '[<a href="loona.php?seite=musik">x</a>](musik)' && loona_zeile('**a [b** c](musik)') === '**a <a href="loona.php?seite=musik">b** c</a>'
    && loona_zeile('a ** b') === 'a ** b' && loona_zeile('<b>&"') === '&lt;b&gt;&amp;&quot;' && loona_zeile("\x000\x00") === '0', 'Auszeichnung: nur fett und eigene Unterseiten, immer wohlgeformt');
$langsam = [];
foreach (['[', '[a](', '**a', '[**', '](', '*', '🐾', '[x](musik)', "\n"] as $m) {
    $start = microtime(true); loona_zeile(str_repeat($m, (int)(60000 / strlen($m))));
    if (microtime(true) - $start > 0.5) $langsam[] = $m;
}
t(!$langsam && preg_last_error() === PREG_NO_ERROR, 'keine langsamen Muster ' . json_encode($langsam));
$gift = '"><script>alert(1)</script></textarea><img src=x onerror=alert(2)> [x](javascript:alert(3)) **[<b onclick=1>](musik)** [a](musik" onmouseover="4) \' onfocus=\'5';
$pruefe = static function (string $b) use ($dom): bool {
    $x = $dom($b);
    return !str_contains($b, '<script>alert') && !str_contains($b, '<img src=x') && !str_contains($b, '<b onclick')
        && !$x->query('//@*[starts-with(name(), "on")] | //a[starts-with(@href, "javascript")] | //script[not(@src)]')->length;
};
$schlecht = [];
foreach ($seiten as $s) {
    $t = array_map(fn($f) => $f[0] === 'paare' ? "$gift: $gift" : $gift, $felder[$s]);
    foreach (['vorschau', 'zurueck', 'speichern'] as $knopf) { $r = $senden($s, $t, $knopf); if ($knopf !== 'speichern' && !$pruefe($r[1])) $schlecht[] = "$s:$knopf"; }
    foreach ([$seitenUrl($s), $seitenUrl($s) . '&bearbeiten=1'] as $p) { $r = $http($p, 'chefin'); if ($r[0] !== 200 || !$pruefe($r[1])) $schlecht[] = "$s:$p"; }
    set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');
}
t(!$schlecht, 'XSS: nichts Ausführbares in jedem Feld, auf Seite, Vorschau und Editor ' . implode(' ', $schlecht));

// Leeren: keine leeren Hüllen, Überschrift der Seite bleibt
$schlecht = [];
foreach ($seiten as $s) {
    $senden($s, array_fill_keys(array_keys($felder[$s]), ''));
    $r = $http($seitenUrl($s), 'chefin'); $m = $main($r[1]);
    $anzahl = preg_match_all('#<(p|h2|h3|ul|ol|dl|dt|dd|article|aside|section|li|figcaption|span|strong|div)\b[^>]*>\s*</\1>#', preg_replace(['#<(p|span)( [^>]*)?(class="lo-blase"|aria-hidden="true")[^>]*></\1>#', '#<(ul|div) class="lo-raster[^"]*">\s*</\1>#'], '', $m), $leer);   // ein leeres Raster ist unsichtbar
    if ($anzahl) $schlecht[] = "$s:" . implode('|', array_slice($leer[0], 0, 3));
    if ($r[0] !== 200 || $dom($r[1])->query('//h1')->length !== 1 || ($s !== 'start' && !str_contains($m, '<h1>' . htmlspecialchars(LOONA_SEITEN[$s][1], ENT_QUOTES) . '</h1>'))) $schlecht[] = "$s:h1";
    foreach ($dom($r[1])->query('//*[@aria-labelledby]') as $el) if (!$dom($r[1])->query('//*[@id="' . $el->getAttribute('aria-labelledby') . '"]')->length) $schlecht[] = "$s:aria";
    set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');
}
t(!$schlecht, 'Leeren blendet aus, ohne leere Hüllen ' . implode(' ', $schlecht));

// kaputte Daten
foreach (['{kaputt', '"text"', '[1,2]', '{"ueber.haupt":["a"],"ueber.titel":5}'] as $kaputt) {
    set_setting('loona_texte', $kaputt); set_setting('loona_texte_alt', $kaputt);
    $r = $http($seitenUrl('ueber'), 'chefin');
    t($r[0] === 200 && vorgabe_hash($r[1]) === $SUMMEN['ueber'] && $http($seitenUrl('ueber') . '&bearbeiten=1', 'chefin')[0] === 200, "kaputte Daten → Vorgaben: $kaputt");
}
set_setting('loona_texte', ''); set_setting('loona_texte_alt', '');

// ---------- „öffentlich“ gilt nur für die eigene Domain ----------
$r = $post('start', ['aktion' => 'sichtbar', 'wert' => '1']);
t($r[0] === 303 && $setting('loona_public') === '1', 'Besitzerin schaltet öffentlich');
$ueberall('öffentlich ohne Domain');
$b = $http('loona.php', 'chefin')[1];
t(str_contains($b, 'Freigegeben, aber noch ohne eigene Domain:') && str_contains($b, 'Außer dir sieht sie niemand.') && str_contains($b, 'noindex') && !str_contains($b, 'rel="canonical"'), 'Kasten: freigegeben ohne Domain, weiter noindex');
t(str_contains($http('loona.php', 'chefin')[2], 'no-store'), 'Besitzerin: auch öffentlich ohne Zwischenspeicher');
$wort = array_filter($seiten, fn($s) => preg_match('/flauschbande|community-regeln|seite=regeln/i', $http($s === 'start' ? 'loona.php' : "loona.php?seite=$s", 'chefin')[1] . $alle[$s][1]));
t(!$wort && !array_filter(['flauschbande', 'regeln'], fn($s) => $http("loona.php?seite=$s", 'chefin')[0] !== 404),
    'entfernte Unterseiten: nirgends mehr genannt, alte Adressen 404 ' . implode(' ', $wort));
// Wartung, Passwortwechsel fällig, gesperrte Adresse: eine fehlende Adresse kennt das alles nicht, also auch hier nicht
set_setting('maintenance', '1');
$ueberall('Wartung');
set_setting('maintenance', '0');
$db->prepare('UPDATE users SET must_change_pw = 1 WHERE id = ?')->execute([$member]);
t($gleich('loona.php', 'mitglied') && $gleich('loona.php?datei=stil', 'mitglied'), 'Passwortwechsel fällig: wie bei fehlender Adresse');
$db->prepare('UPDATE users SET must_change_pw = 0 WHERE id = ?')->execute([$member]);
set_setting('ip_block', json_encode([['ip' => '127.0.0.1']]));
t($gleich('loona.php', 'gast') && $gleich('loona.php?seite=ueber', 'mitglied'), 'gesperrte Adresse: wie bei fehlender Adresse');
set_setting('ip_block', '[]');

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
foreach (['loona.php', 'loona.php?seite=ueber', 'loona.php?seite=nichts', 'loona.php?datei=b-hii'] as $p) foreach (['gast', 'mitglied', 'admin', 'vorschau'] as $jar) {
    $r = $http($p, $jar);
    if (str_contains($r[1] . $r[2], $D) || !$gleich($p, $jar)) t(false, "Domain an: $jar sieht $p ($r[0])");
}
t($gleich('loona.php', 'gast', ['aktion' => 'sichtbar', 'wert' => '0']) && $setting('loona_public') === '1', 'Domain an: Hauptseite zeigt allen anderen die normale 404, ohne Weiterleitung oder Hinweis auf die Domain');
$c = $http('loona.php?seite=kontakt', 'chefin');
t($c[0] === 200 && str_contains($c[1], 'lo-bearbeiten') && str_contains($c[1], 'Öffentlich unter <a') && str_contains($c[1], "href=\"https://$D/kontakt\"") && !str_contains($c[1], 'noch ohne eigene Domain') && str_contains($c[1], 'noindex'), 'Besitzerin: Bearbeitungsansicht mit Hinweis auf die Domain');
$bald = date('Y-m-d', time() + 30 * 86400);
$termine = json_decode($setting('loona_termine'), true);
array_splice($termine, -1, 1, [['id' => 'bald', 'kat' => 'con', 'titel' => 'Baldiges Treffen', 'von' => $bald, 'status' => 'geplant']]);
set_setting('loona_termine', json_encode($termine));
$b = $dm('conventions')[1];
t(!str_contains($b, 'Altes Treffen') && str_contains($b, 'Baldiges Treffen'), 'vergangene Termine sehen Gäste nicht, kommende schon');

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
// gespeicherte Texte gelten sofort auch hier, ohne Editor, Hinweise oder Formulare
set_setting('loona_texte', json_encode(['ueber.haupt' => "Frisch geändert.\n\nMit [Grenzen](grenzen).", 'start.untertitel' => 'Neuer **Kurztext**']));
[$c, $b] = $dm('ueber');
t($c === 200 && str_contains($b, '<p class="lo-gross">Frisch geändert.</p>') && str_contains($b, '<a href="/grenzen">Grenzen</a>') && !preg_match('/<form|<textarea|bearbeiten|editor|Vorschau|geändert<\/span>/i', $b), 'eigene Domain zeigt den neuen Text ohne Editor');
t(str_contains($dm('start')[1], '<meta name="description" content="Neuer Kurztext">'), 'Kurzbeschreibung ohne Auszeichnung');
[$c, $b] = $http('loona.php?bearbeiten=1&seite=ueber', 'chefin', null, true, '', ["X-Test-Domain: $D", 'X-Test-Seite: ueber']);
t($c === 200 && !str_contains($b, '<textarea') && $neutral($dm('', 'editor'), 404) && $neutral($dm('', 'editorstil'), 404), 'eigene Domain: kein Editor, keine Editor-Dateien');
set_setting('loona_texte', '');
t($neutral($dm('start', '', 'chefin', ['aktion' => 'sichtbar', 'wert' => '0']), 405) && $setting('loona_public') === '1', 'Domain-Modus: POST abgewiesen, nichts geändert');
t($neutral($dm('gibtsnicht'), 404) && $neutral($dm('', 'gibtsnicht'), 404) && $neutral($dm(''), 404), 'Unbekanntes → neutrale 404');
set_setting('maintenance', '1');
t($neutral($dm('ueber'), 503), 'Wartung: neutrale 503');
set_setting('maintenance', '0');
file_put_contents($domFile, "Kaputt Domain/..\n");
t($gleich('loona.php', 'gast') && str_contains($http('loona.php', 'chefin')[1], 'noch ohne eigene Domain'), 'ungültige Datei: zählt wie keine Domain');
unlink($domFile);
t($gleich('loona.php', 'gast') && !str_contains($http('loona.php', 'chefin')[1], 'Öffentlich unter'), 'Datei mit der Domain fehlt: es öffnet sich nichts');
set_setting('loona_public', '0');

t(!str_contains(file_get_contents("$tmp/srv.log"), 'PHP Fatal'), 'kein PHP-Fehler im Serverprotokoll');

echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
