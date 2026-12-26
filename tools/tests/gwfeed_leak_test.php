<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 interne Ansicht – Leck-Gesamttest über alle Wege nach außen (L1…L20), echte HTTP-Aufrufe (php -S) und Datenbank-Stände.
 * Nur Attrappen und rein technische Testdaten. Mit Playwright im System läuft zusätzlich ein Browser-Durchgang (gwfeed_leak_browser.js).
 *   php tools/tests/gwfeed_leak_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/gwfeed_leak_test.php    (Test-MySQL/MariaDB)
 */
require __DIR__ . '/lib/gwfeed_welt.php';
require_once $root . '/inc/modules/ghost18feed.php';
require_once $root . '/inc/admin/meld18_tab.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/inbox.php';
require_once $root . '/inc/modules/webapi.php';
require_once $root . '/inc/modules/nexus_client.php';

const LEAK_WORDS = ['LeckKompassComm', 'LeckKompassStrip', 'LeckKompassSocial'];
[$wc, $ws, $wo] = LEAK_WORDS;
$cnt = function (string $table, string $where = '') use ($db): int {
    try { $st = $db->query('SELECT COUNT(*) FROM ' . $table . ($where !== '' ? ' WHERE ' . $where : '')); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; }
    catch (Throwable $e) { return 0; }
};

set_setting(GWF_ON_SETTING, '1'); set_setting('community_on', '1');
foreach ([$A, $B, $C, $SU, $owner] as $x) $enter($x);
$K1 = $post($vB, "Beitrag $wc", $now - 50, [$m1 = $media($vB)]);
$ix([$sp(1, $B, $now - 40, "Beitrag $ws")]); file_put_contents("$SD/m/$f1", $gif);   // echtes Bild, damit der Browser es anzeigen kann
gwf_fork_set(['posts' => [['id' => '5001', 'sub' => (string)$B, 'at' => $now - 30, 'user' => 'konto' . $B, 'name' => 'Name B', 'text' => "Beitrag $wo", 'video' => false,
    'media' => [['w' => 4, 'h' => 4, 'alt' => 'Bild', 'path' => gwf_fork_path(9, $A)]]]]]);
strip_optin_set($as($B), true);

// ---------- L10/L9/L11/L19 – Stände vor dem Freigeben ----------
const LEAK_QUEUES = ['sozapi_outbox', 'ap_queue', 'am_queue', 'dcs_queue', 'gp_queue', 'news_queue', 'inbox_mail', 'notif_log'];   // Server-Schnittstelle, Föderation, Discord, Mail, Meldungen
$snap = fn(): array => array_combine(LEAK_QUEUES, array_map(fn($q) => $cnt($q), LEAK_QUEUES));
inbox_list($owner, 1); sozapi_schema();
// was in Protokollen weder Person noch Inhalt nennen darf – auch in der Spalte „wer“
$logLeak = function (int $auditFrom, int $eventFrom) use ($db, $tag): string {
    $rows = array_merge($db->query("SELECT username, action, detail FROM audit_log WHERE id > $auditFrom")->fetchAll(PDO::FETCH_ASSOC),
        $db->query("SELECT actor, action, target, detail FROM event_log WHERE nsfw = 1 AND id > $eventFrom")->fetchAll(PDO::FETCH_ASSOC),
        in_array('log_outbox', db_tables($db), true) ? $db->query('SELECT * FROM log_outbox')->fetchAll(PDO::FETCH_ASSOC) : []);
    $all = (string)json_encode($rows, JSON_UNESCAPED_UNICODE);
    return preg_match('/LeckKompass|gwf[a-z]{1,3}' . $tag . '/i', $all, $m) ? $m[0] : '';
};
$eventFrom = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM event_log')->fetchColumn();
$before = $snap(); $auditFrom = $cnt('audit_log') ? (int)$db->query('SELECT MAX(id) FROM audit_log')->fetchColumn() : 0;
gwf_share_set($as($B), 'comm', true, true); gwf_share_set($as($B), 'social', true, true);
$u = $as($A);
t(count(gwf_page($u)['items']) === 3, "Ausgangslage: alle drei Quellen sichtbar ($engine)");
gwf_report($as($A), 'comm', $K1, 'other'); gwf_report($as($A), 'social', '5001', 'violence');
gwf_own_hide($as($B), 'comm', $K1, true); gwf_own_hide($as($B), 'comm', $K1, false);
$after = $snap();
t($after === $before, 'L9/L10: Freigeben, Ausblenden und nicht dringende Meldungen erzeugen nichts – keine Warteschlange, Föderation, Mail, Push, Meldung: ' . json_encode([$before, $after]));
$all = json_encode($db->query("SELECT action, detail FROM audit_log WHERE id > $auditFrom")->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
t($logLeak($auditFrom, $eventFrom) === '' && !preg_match('/Beitr(a|ä)ge?|GhostSocials|Meldung|freigegeben/u', $all), 'L19: Protokolle ohne Personen (auch Spalte „wer“) und Inhalt: ' . mb_substr($all, 0, 200));
$db->prepare("INSERT INTO event_log (ts, area, action, actor_id, actor, target, result, level, detail, nsfw, ip_part) VALUES (?, 'nsfw', 'Gegenprobe', NULL, ?, '', '', 'info', '', 1, '')")->execute([time(), 'gwfb' . $tag]);
t($logLeak($auditFrom, $eventFrom) !== '', 'Gegenprobe: ein Name in der Spalte „wer“ fällt auf');
$db->exec("DELETE FROM event_log WHERE action = 'Gegenprobe'");
t(array_keys(strip_stats()) === ['web', 'bot'], 'L11: GhostStrip-Zähler nur je Verbraucher, ohne Personen');
t(array_keys(STRIP_CONSUMERS) === ['web', 'bot'], 'L8: kein neuer GhostStrip-Verbraucher');
$botFiles = array_merge(glob($root . '/server/socialapi/{,lib/,lib/*/}*.js', GLOB_BRACE) ?: [], [$root . '/inc/modules/socialbot.php', $root . '/botapi.php', $root . '/inc/modules/mcpconn.php', $root . '/mcpconn.php']);
t(!array_filter($botFiles, fn($f) => is_file($f) && preg_match('/gwf_|gwfeed|peer\.list/', (string)file_get_contents($f))), 'L7/L8: Bots, GhostSocial-API und Konnektoren kennen die Ansicht nicht');

// ---------- L3/L5 – öffentliche Dateien ----------
$pub = array_merge(glob($root . '/assets/{js,css,i18n}/*', GLOB_BRACE) ?: [], array_map(fn($f) => "$root/$f", ['community.php', 'search.php', 'api.php', 'client.php', 'botapi.php', 'feed.php', 'sitemap.php', 'calendar.php', 'ap.php', 'sw.js', 'nexus-sw.js', 'stripapi.php', 'index.php']),
    glob($root . '/widgets/{,*/}*.php', GLOB_BRACE) ?: [], glob($root . '/inc/modules/{activitypub,feeds,search,widgets,ical}*.php', GLOB_BRACE) ?: []);
$hit = array_filter($pub, fn($f) => is_file($f) && preg_match('/gwf_(page|list|find|share|sources|social|peer|report)|gwfeed\.php|s=beitraege|Beiträge freigeben|GhostSocials ansehen|Video – in GhostSocials/u', (string)file_get_contents($f)));
t($hit === [], 'L3/L5: keine öffentliche Datei (Wörterbuch, Feeds, Kalender, Widgets, Sitemap, APIs) verweist auf die Ansicht' . ($hit ? ': ' . implode(', ', array_map('basename', $hit)) : ''));

// ---------- L7 – Web-API, App-API, Server-Schnittstelle ----------
t(!in_array('peer.list', SOZAPI_ACTS_IN, true) && !preg_grep('/gwf|beitr/i', SOZAPI_ACTS_IN) && throws(fn() => sozapi_dispatch('peer.list', [], time()), '/unknown_act/'), 'L7: die Schnittstelle nimmt nichts davon entgegen');
t(!sozapi_enqueue('peer.list', ['viewer' => '1', 'subs' => ['1'], 'before' => '', 'limit' => 1]), 'L7: peer.list geht nie über die Warteschlange');

// ---------- L18 – Export und Löschen ----------
$ex = me_export(user_load($B));
t(!str_contains(json_encode(array_keys($ex)), 'gwf') && !str_contains(json_encode($ex['gwf'] ?? null), 'social'), 'L18: der allgemeine Kontoexport enthält nichts davon');
t(isset(gwf_export($as($B))['freigaben']) && str_contains((string)file_get_contents($root . '/daten18.php'), 'gwf_export'), 'L18: Auskunft nur im Export hinter dem Tor');

// ---------- L20 – Team ohne 18+-Recht ----------
$Radm = $mkrole(['admin.access', 'nexus.community']);
$adm = auth_create('gwfadm' . $tag, $PW, $Radm, 'Adm'); test_2fa_account($adm);
$ua = $as($adm);
t(admin_gwf_html($ua) === '' && gwf_open_count($ua) === 0 && gwf_mod_media($ua, 1, str_repeat('a', 24)) === null && throws(fn() => gwf_mod_data($ua)), 'L20: Admin ohne 18+-Recht sieht nichts (auch keine Zahl)');

// ---------- L17 – „Ansicht als Rolle“ ----------
$pv = ['preview' => true] + $as($A);
t(gwf_reason($pv) !== '' && gwf_page($pv)['items'] === [] && gwf_media($pv, $m1) === null && gwf_export($pv) === null, 'L17: Ansicht als Rolle sieht nichts');

// ---------- echte Aufrufe über HTTP ----------
$router = $tmp . '/router.php';
$cfg = var_export($GLOBALS['__db_cfg'] ?? null, true);
file_put_contents($router, '<?php
$c = ' . $cfg . '; if ($c) $GLOBALS["__db_cfg"] = $c;
define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');
chdir(' . var_export($root, true) . ');
require ' . var_export(__DIR__ . '/lib/gwfeed_fork.php', true) . ';
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (strpos($p, "/assets/") === 0 && strpos($p, "..") === false && is_file("." . $p)) { header("Content-Type: " . (substr($p, -4) === ".css" ? "text/css" : "application/javascript")); readfile("." . $p); exit; }
if ($p === "/_login") { require_once ' . var_export($root . '/inc/core/pages.php', true) . '; require_once ' . var_export($root . '/tools/tests/_2fa.php', true) . '; auth_session(); test_2fa_login((int)$_GET["u"]); echo "ok"; exit; }
$f = ltrim($p, "/") ?: "index.php";
if (@file_get_contents(' . var_export($tmp . '/plant', true) . ') === $f) echo "LeckKompassGegenprobe";   // Gegenprobe: ein eingebautes Leck muss auffallen
if (!preg_match("/^[A-Za-z0-9_]+\\.php$/", $f) || !is_file($f)) { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require ' . var_export($root . '/', true) . ' . $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
session_write_close();
$proc = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $tmp, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 100 && !($s = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
$req = function (string $path, string $jar, $post = null, $extra = null) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $hdr = array_merge(['User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'], is_array($extra) ? $extra : []);
    if ($post !== null) $hdr[] = 'Origin: http://127.0.0.1:' . $port;
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $hdr, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($post) ? $post : http_build_query($post));
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch); unset($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
};
$norm = fn(string $h): string => (string)preg_replace(['/name="_csrf" value="[^"]*"/', '/data-csrf="[^"]*"/', '/content="[A-Za-z0-9_\/+=-]{20,}"/', '/\?v=\d+/', '/&amp;v=\d+/', '/data-(left|since|now)="\d+"/', '/nonce="[^"]*"/'], '', $h);
$has18 = fn(string $b): bool => (bool)preg_match('/LeckKompass|s=beitraege|g18f-|gwm=|\/gn\/m\/|>\s*(🔞\s*)?Beiträge\s*</u', $b);

$jars = [];
$jar = function (int $uid) use (&$jars, $tmp, $req): string {
    if (!isset($jars[$uid])) { $jars[$uid] = $tmp . '/jar' . $uid; $req('/_login?u=' . $uid, $jars[$uid]); }
    return $jars[$uid];
};
$guest = $tmp . '/jar-guest';
// Personen ohne Tor: Gast, Mitglied ohne Recht, ohne eigenes Einschalten (kein Opt-in)
$NO = $mk('no', $R);   // nie eingeschaltet
t(!is_file($root . '/sitemap.php') && !is_file($root . '/sitemap.xml'), 'L5: es gibt keine Sitemap (kommt eine dazu, gehört sie in diesen Test)');
$pages = ['/community.php', '/community.php?v=chat', '/search.php?q=' . $wc, '/index.php', '/feed.php'];
$view = function () use ($pages, $req, $jar, $guest, $NG, $NO, $norm): array {
    $out = [];
    foreach (['gast' => $guest, 'ohne Recht' => $jar($NG), 'ohne Einschalten' => $jar($NO)] as $who => $j)
        foreach ($pages as $p) { $r = $req($p, $j); $out["$who $p"] = $r['code'] . "\n" . $norm($r['body']); }
    return $out;
};
$view();   // erster Durchgang legt Zähler/Sprachskripte an
$on = $view();
set_setting(GWF_ON_SETTING, '0'); $off = $view(); set_setting(GWF_ON_SETTING, '1');
$diff = array_keys(array_filter($on, fn($v, $k) => $v !== $off[$k], ARRAY_FILTER_USE_BOTH));
t($diff === [], 'L1/L4/L5: Community, Suche, Startseite und Feed sind für Personen ohne Tor byte-gleich mit und ohne die Ansicht' . ($diff ? ': ' . implode('; ', $diff) : ''));
t(!array_filter($on, fn($v, $k) => !str_contains($k, 'search.php') && $has18($v), ARRAY_FILTER_USE_BOTH), 'L1: nichts davon im HTML');
foreach (LEAK_WORDS as $w) {
    $r = $req('/search.php?q=' . $w . '&format=json', $jar($A)); $r2 = $req('/search.php?q=' . $w, $jar($A));
    $n = substr_count($r['body'] . $r2['body'], "Beitrag $w");
    t($n === 0, "L4: Suche findet $w nicht");
}
$who = ['vrc_id' => $vidOf($A), '_nsfw' => false];
$f = nc_feed($who, 'sfw', 0, '', ['q' => $wc]);
t(($f['items'] ?? []) === [], 'L4: Community-Suche im normalen Strom findet nichts');
set_setting('discord_nsfw_off', '1');
$pan = $req('/community.php', $jar($A));
t(!$has18($pan['body']), 'L1: beim Not-Aus auch für Berechtigte nichts in der Community');
set_setting('discord_nsfw_off', '');

// L4/L5/L7 – Schnittstellen wirklich abrufen: ohne Anmeldung und mit Schlüssel/Token einer Person, die die Ansicht sehen darf
$key = wa_create($A, 'leck', ['read', 'community', 'presence']); $ct = nc_token_create($A, 'leck');
$dev = bin2hex(random_bytes(32)); nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')->execute([hash('sha256', $dev), $vidOf($A), 'leck', time(), time(), $A]);
$slugB = 'gwfb' . $tag;
$calls = [];
foreach (['status', 'versions', 'versions/latest', 'news', 'market', 'me', 'presence', 'pages', 'calendar', 'bot/feed', 'community/feed', 'community/trends'] as $r) {
    $calls[] = ['api.php', "/api.php?r=$r", null, []]; $calls[] = ['api.php', "/api.php?r=$r&q=$wc", null, ["X-Api-Key: $key"]];
}
foreach (['webfinger&resource=' . rawurlencode("acct:$slugB@site.test"), 'actor&u=' . $slugB, 'outbox&u=' . $slugB . '&page=1', 'nodeinfo', 'nodeinfo-links', 'note&id=' . $K1] as $r) $calls[] = ['ap.php', "/ap.php?r=$r", null, ['Accept: application/activity+json']];
$calls[] = ['index.php', '/index.php', null, []]; $calls[] = ['index.php', '/', null, []];
foreach (['hello', 'events', 'state', 'notes', 'sync_get', 'backup_list', 'ap_status', 'poster_list'] as $a) { $calls[] = ['client.php', "/client.php?a=$a", null, ["X-Nexus-Token: $ct"]]; $calls[] = ['client.php', "/client.php?a=$a", null, []]; }
foreach ([['me', []], ['feed', ['rating' => 'sfw', 'q' => $wc]], ['feed', ['rating' => 'sfw']], ['trends', ['rating' => 'sfw']], ['mod_queue', []], ['notifications', []], ['profile', ['id' => $vB]]] as [$a, $in]) {
    $calls[] = ['nexuscomm.php', "/nexuscomm.php?a=$a", json_encode(['token' => $dev] + $in), ['Content-Type: application/json']];
    $calls[] = ['nexuscomm.php', "/nexuscomm.php?a=$a", json_encode($in ?: (object)[]), ['Content-Type: application/json']];
}
$leaks = fn(string $b): bool => (bool)preg_match('/LeckKompass(?!' . '(?:&|%|\b)$)|gwfeed|s=beitraege|\/gn\/m\/|GhostSocials-Beiträge/u', str_replace(['"q":"' . $wc . '"', 'q=' . $wc], '', $b));
$scan = function (string $file) use ($calls, $req, $guest, $leaks): array {
    $hit = []; $ok = 0;
    foreach ($calls as [$f, $path, $post, $hdr]) {
        if ($file !== '' && $f !== $file) continue;
        $r = $req($path, $guest, $post, $hdr);
        if ($r['code'] === 200) $ok++;
        // Dokumentierte Antwort, wenn GitHub gerade nicht erreichbar ist (webapi.php „versions/latest“): kein Fehler, der Inhalt wird trotzdem auf Lecks geprüft
        $quelleWeg = $r['code'] === 503 && str_starts_with($path, '/api.php?r=versions/latest') && str_contains($r['body'], 'Versionsliste');
        if ($leaks($r['body']) || $leaks($r['head']) || ($r['code'] >= 500 && !$quelleWeg)) $hit[] = $f . ' ' . $path . ' (' . $r['code'] . ')';
        if (is_file($guest)) @unlink($guest);
    }
    return [$hit, $ok];
};
[$hit, $ok] = $scan('');
t($hit === [] && $ok >= 20, 'L4/L5/L7: api.php, ap.php, index.php, client.php, nexuscomm.php liefern nichts davon (' . count($calls) . ' Aufrufe, ' . $ok . ' mit Inhalt)' . ($hit ? ': ' . implode('; ', array_slice($hit, 0, 5)) : ''));
foreach (['api.php', 'client.php', 'index.php'] as $plant) {   // Gegenproben: ein eingebautes Leck an dieser Stelle wird gefunden
    file_put_contents($tmp . '/plant', $plant); [$h2] = $scan($plant); @unlink($tmp . '/plant');
    t($h2 !== [], "Gegenprobe: ein Leck in $plant fällt auf");
}

// L2 – direkte Adresse
foreach (['gast' => $guest, 'ohne Recht' => $jar($NG), 'ohne Einschalten' => $jar($NO)] as $label => $j) {
    $a1 = $req('/g18.php?s=beitraege', $j); $a2 = $req('/g18.php?s=gibtsnicht', $j);
    t($a1['code'] === $a2['code'] && $norm($a1['body']) === $norm($a2['body']) && !$has18($a1['body']), "L2: $label – g18.php?s=beitraege wie jeder unbekannte Wert");
}
$d = $req('/g18.php?dict=1', $guest); $d2 = $req('/g18.php?dict=1', $jar($NG));
t($d['code'] === 403 && $d2['code'] === 403 && !str_contains($d['body'] . $d2['body'], 'GhostSocials'), 'L3: Wörterbuch ohne Tor leer und 403');
// L6/L12/L15 – Kopfzeilen
$p = $req('/g18.php?s=beitraege', $jar($A)); $hd = strtolower($p['head']);
t(str_contains($p['body'], 'g18f-bar') && str_contains($hd, 'cache-control: no-store') && str_contains($hd, 'x-robots-tag: noindex') && str_contains($hd, 'referrer-policy: same-origin'), 'L6/L12/L15: no-store, noindex, Referrer nur eigene Herkunft');
t(!preg_match('/property="og:|name="twitter:/', $p['body']) && preg_match('~<title>[^<]*</title>~', $p['body'], $tt) && !preg_match('/Kompass|Konto/', $tt[0]), 'L6: keine OG-/Vorschau-Angaben, neutraler Titel');
t(preg_match("/img-src 'self' data: https:\\/\\/social\\.site\\.test;/", $p['head']) === 1 && preg_match("/img-src 'self' data:;/", $req('/g18.php?s=zentrale', $jar($A))['head']) === 1, 'L12: Bildquelle GhostSocials nur auf dieser Seite');
$sw = (string)file_get_contents($root . '/sw.js');
t(str_contains($sw, 'if (/\\/g18[^/]*$/.test(u.pathname)) return;') && strpos($sw, 'g18') < strpos($sw, "r.mode === 'navigate'") && str_contains((string)file_get_contents($root . '/assets/js/g18-feed.js'), 'pageshow'), 'L12: der Service Worker fasst g18* nie an, Zurück-Taste lädt neu');
set_setting('discord_nsfw_off', '1');
$p2 = $req('/g18.php?s=beitraege', $jar($A));
t(!str_contains($p2['body'], 'LeckKompass') && !str_contains($p2['body'], '/gn/m/'), 'L12: nach Not-Aus zeigt ein neuer Aufruf nichts mehr');
set_setting('discord_nsfw_off', '');
preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $mc); $csrf = $mc[1] ?? '';
$r = $req('/g18.php', $jar($A), ['act' => 'g18f_filter', 'src' => 'comm', '_csrf' => $csrf]);
t($r['code'] === 303 && preg_match('/^Location: g18\.php\?s=beitraege\r?$/mi', $r['head']) === 1, 'L15: Filter per Formular, nichts davon in der Adresse');
$req('/g18.php', $jar($A), ['act' => 'g18f_filter', 'src' => '', '_csrf' => $csrf]);
$req('/g18.php', $jar($A), ['act' => 'g18f_images', 'on' => '1', '_csrf' => $csrf]);
$shown = $req('/g18.php?s=beitraege', $jar($A))['body'];
preg_match_all('/(?:href|src)="([^"]*(?:beitraege|gwm=|gn\/m)[^"]*)"/', $shown, $links);
t($links[1] !== [] && !array_filter($links[1], fn($l) => preg_match('/Kompass|konto' . $GLOBALS['B'] . '&|[?&](q|name|user)=/', $l)), 'L15: Adressen ohne Namen oder Suchworte');

// L13/L14 – Bilder
$img = '/g18.php?gwm=' . $m1;
t($req($img, $jar($A))['code'] === 200, 'L13: Bild mit Tor');
t($req($img, $guest)['code'] === 404 && $req($img, $jar($NG))['code'] === 404 && $req($img, $jar($NO))['code'] === 404, 'L13: ohne Tor bzw. fremde Sitzung 404');
set_setting('discord_nsfw_off', '1');
t($req($img, $jar($A))['code'] === 404, 'L13: nach Not-Aus 404');
set_setting('discord_nsfw_off', '');
$sImg = '/strip.php?m=' . $f1 . '&p=' . $sid(1);
t($req($sImg, $jar($A))['code'] === 200 && in_array($req($sImg, $guest)['code'], [403, 404], true), 'L13: GhostStrip-Bild nur mit Tor');
gwf_share_set($as($B), 'comm', false); gwf_share_set($as($B), 'social', false); session_write_close();
t($req($img, $jar($A))['code'] === 404, 'L14: nach dem Zurücknehmen sofort 404');
t(!str_contains($req('/g18.php?s=beitraege', $jar($A))['body'], '/gn/m/'), 'L14: keine neue GhostSocials-Bildadresse (eine schon ausgegebene gilt höchstens 300 s, nur für diese Person)');

// L16 – gleiche Antwort für vier verschiedene Gründe; vorher und nachher ist das Bild da (die Antwort kommt also wirklich vom jeweiligen Grund)
$K2 = $post($vC, 'Beitrag ohne Freigabe', $now - 5, [$m2 = $media($vC)]);
$sig = fn(array $r): string => $r['code'] . '|' . strlen($r['body']) . '|' . md5($r['body']);
gwf_share_set($as($B), 'comm', true, true); session_write_close();
t($req($img, $jar($A))['code'] === 200, 'L16: Ausgangslage – freigegebenes Bild wird geliefert');
$cases = ['gibt es nicht' => $sig($req('/g18.php?gwm=' . str_repeat('0', 24), $jar($A))), 'Urheber:in hat nicht freigegeben' => $sig($req('/g18.php?gwm=' . $m2, $jar($A)))];
$cdb->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute(['gn_' . $B, 'gn_' . $A, time()]);
$cases['Urheber:in hat die betrachtende Person blockiert'] = $sig($req($img, $jar($A)));
$cdb->exec('DELETE FROM chat_blocks');
$cdb->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute(['gn_' . $A, 'gn_' . $B, time()]);
$cases['betrachtende Person hat die Urheber:in blockiert'] = $sig($req($img, $jar($A)));
$cdb->exec('DELETE FROM chat_blocks');
gwf_hide('comm', $K1, 'mod'); $cases['von der Moderation ausgeblendet'] = $sig($req($img, $jar($A))); gwf_unhide('comm', $K1);
t(count(array_unique($cases)) === 1 && str_starts_with(reset($cases), '404|0|') && $req($img, $jar($A))['code'] === 200, 'L16: ' . implode(' / ', array_keys($cases)) . ' – dieselbe leere 404');
$rm = fn(string $ref, string $src = 'comm') => gwf_report($as($A), $src, $ref, 'other');
t($rm('999999') === $rm($K2) && $rm('5001', 'social') === GWF_REPORT_THANKS, 'L16: Melden – gleiche Antwort ob vorhanden oder nicht');

// L15 – Zugriffsprotokoll des Test-Servers enthält keine Inhalte
$log = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/LeckKompass(Comm|Strip|Social)(?![^\n]*search\.php)/', preg_replace('/^.*search\.php.*$/m', '', $log)) && !preg_match('/PHP (Fatal|Warning|Parse)/', $log), 'L15: Server-Protokoll ohne Inhalte, ohne PHP-Fehler' . (preg_match('/PHP (Fatal|Warning)[^\n]*/', $log, $mm) ? ': ' . $mm[0] : ''));

// ---------- Browser-Durchgang ----------
$pw = getenv('GN_PLAYWRIGHT') ?: (is_dir('/opt/node-tools/node_modules/playwright') ? '/opt/node-tools/node_modules/playwright' : '');
if ($pw !== '' && trim((string)shell_exec('command -v node')) !== '') {
    gwf_share_set($as($B), 'social', true, true); session_write_close();
    // die echte Kopfzeile, die nginx auf GhostSocials vor die Bilder setzt (server/module/37-mastodon.sh, Block /gn-private/)
    preg_match('~location \^\~ /gn-private/.*?add_header Cross-Origin-Resource-Policy \\\\"([a-z-]+)\\\\"~s', (string)file_get_contents($root . '/server/module/37-mastodon.sh'), $mc2);
    t(($mc2[1] ?? '') === 'same-site', 'L13: nginx liefert die Bilder nur an die eigene Site (' . ($mc2[1] ?? '?') . ')');
    $cmd = 'node ' . escapeshellarg(__DIR__ . '/gwfeed_leak_browser.js') . ' ' . escapeshellarg($pw) . ' ' . $port . ' ' . $A . ' ' . $NG . ' ' . escapeshellarg($mc2[1] ?? '') . ' 2>&1';
    exec($cmd, $lines, $rc);
    echo implode("\n", $lines), "\n";
    foreach ($lines as $l) if (str_starts_with($l, 'ok ') || str_starts_with($l, 'FAIL ')) { $n++; if (str_starts_with($l, 'FAIL ')) $fails++; }
    t($rc === 0, 'Browser-Durchgang ohne Fehler');
} else echo "(Browser-Durchgang übersprungen: kein Playwright)\n";

proc_terminate($proc); proc_close($proc);
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
rmrf($tmp);
exit($fails ? 1 : 0);
