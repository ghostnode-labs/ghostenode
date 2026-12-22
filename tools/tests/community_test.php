<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für GhostCommunity Etappe 1 (community.php, inc/modules/community.php, assets/js/community.js) – nur Testkonten.
 * Menü-Vollständigkeit, kein 18+-Link, Direkt-Zugriff-Daten, Seite abgemeldet / angemeldet / mit Moderationsrecht, Registrierung, i18n.
 *   php tools/tests/community_test.php    (SQLite im Wegwerf-Ordner; MySQL über tools/ci/my.php)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gncom1-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/community.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));

// ---------- Menü ----------
$menu = gc_menu_base();
t(array_keys($menu) === ['ich', 'freunde', 'gruppen', 'communities', 'austausch'], 'Menü: fünf Gruppen in der Reihenfolge der App (+ Communities)');
$labels = array_column(gc_items(), 'label');
$must = ['GhostProfile (Mein Profil)', 'Folge ich', 'Gemerkt', 'Freundesliste', 'Freundes-Log', 'Gemeinsames Netzwerk', 'Blockiert & stumm', 'Clubs', 'Event-Kalender', 'Gemeinsam', 'Furry', 'LGBTQIA+', 'Chat', 'Chaträume', 'Sprachräume', 'Foto-Alben'];
t(!array_diff($must, $labels) && count($labels) === count($must), 'Menü: alle 16 Punkte vorhanden, keine zusätzlichen (keine VRChat-Gruppen)');
t(!preg_match('~vrchat|nexus-konto~i', json_encode(gc_menu_base(), JSON_UNESCAPED_UNICODE)), 'Menü: keine VRChat-Texte, kein „Nexus-Konto“');
$app = array_column(array_filter(gc_items(), fn($i) => $i['kind'] === 'app'), 'id');
t($app === ['profile', 'following', 'saved', 'friends', 'friendlog', 'network', 'blocked', 'clubs', 'calendar', 'rooms', 'voice'] && !array_filter(gc_items(), fn($i) => $i['kind'] === 'app' && $i['perm'] !== 'community.use'), 'Bereiche über die GhostID (Recht community.use): Profil, Folge ich, Gemerkt, Freunde, Freundes-Log, Netzwerk, Blockiert, Clubs, Kalender, Sprachräume');
$cols = []; foreach (gc_menu_base() as [$gi, $gl, $items]) { $w = 0; foreach ($items as $it) $w += ['s' => 1, 'm' => 2, 'l' => 3, 'xl' => 4][$it[7]] + ($it[0] === 'lgbtq' ? 4 : 0); $cols[] = $w % 4; }
t(!array_filter($cols), 'Raster: jede Gruppe füllt volle Zeilen (4 Spalten, keine Lücken)');
$ids = array_column(gc_items(), 'id');
t(count($ids) === count(array_unique($ids)), 'Menü: Kennungen eindeutig');
t(GC_NAME === 'GhostCommunity' && GC_PROFILE === 'GhostProfile', 'Name als Konstante (ein Ort)');
$soon = array_column(array_filter(gc_items(), fn($i) => $i['kind'] === 'soon'), 'id');
t($soon === ['together', 'chat', 'albums'], 'Platzhalter: Gemeinsam, Chat, Alben (Chaträume seit Etappe 2, Sprachräume seit V3 ein Bereich)');
$bad = 0;
foreach (gc_items() as $i) if (preg_match('~nsfw|18|erp|darkroom|strip|adult|chat18~i', $i['to'] . ' ' . $i['href'])) $bad++;
t($bad === 0, 'Menü: kein Ziel verweist auf 18+ (nsfw, erp, darkroom, strip …)');
$reuse = array_filter(gc_items(), fn($i) => $i['kind'] === 'reuse');
$okTargets = true;
foreach ($reuse as $i) { $f = preg_replace('~[#?].*$~', '', $i['to']); if (!is_file($root . '/' . $f)) $okTargets = false; }
t($okTargets, 'wiederverwendete Ziele existieren (furhub.php)');
// nexus.php-Reiter, auf die verwiesen wird, gibt es dort wirklich
$nx = (string)file_get_contents($root . '/nexus.php'); $hit = true;
foreach ($reuse as $i) if (preg_match('~^nexus\.php#t=([a-z0-9_-]+)(?::([a-z0-9_-]+))?$~', $i['to'], $m)) {
    if (!str_contains($nx, 'data-tab="' . $m[1] . '"') || (!empty($m[2]) && !str_contains($nx, 'data-msub="' . $m[2] . '"'))) { $hit = false; echo "     fehlt: {$i['to']}\n"; }
}
t($hit, 'nexus.php: alle verlinkten Reiter/Unterpunkte (data-tab, data-msub) vorhanden');
$js = (string)file_get_contents($root . '/assets/js/nexus.js');
t(str_contains($js, 'const jump = /^#t=') && str_contains($js, 'TABS.includes(jump[1])'), 'nexus.js: Sprung #t=Reiter:Unterpunkt nur auf bekannte Reiter');

// ---------- Direkt-Zugriff-Daten ----------
$d = gc_direct_data();
t(count($d) === 16 && !array_diff(['id', 'g', 'i', 'l', 'h'], array_keys($d[0])), 'Direkt-Zugriff: 16 Einträge mit Gruppe, Symbol, Name, Ziel');
t(count(array_filter($d, fn($x) => $x['h'] === '' || $x['l'] === '')) === 0, 'Direkt-Zugriff: kein leeres Ziel / Name');
t(in_array('community.php?v=chat', array_column($d, 'h'), true) && in_array('community.php?v=lgbtq', array_column($d, 'h'), true) && in_array('community.php?v=furry', array_column($d, 'h'), true) && !array_filter($d, fn($x) => !preg_match('~^community\.php\?v=[a-z0-9]+$~', $x['h'])), 'Direkt-Zugriff: jeder Punkt zeigt auf eine eigene Ansicht community.php?v=<id> (kein Anker mehr)');
t(gc_view_id('profile') === 'profile' && gc_view_id('lgbtq') === 'lgbtq' && gc_view_id('') === '' && gc_view_id('nope') === '' && gc_view_id('../x') === '' && gc_view_id('modq') === '' && gc_view_id("profile\n") === '', 'gc_view_id: nur feste Kennungen, sonst Übersicht (modq ohne Recht ungültig)');
$ts = true; foreach (range(1, 9) as $k) if (array_sum(array_map(fn($z) => ['s' => 1, 'm' => 2, 'l' => 3, 'xl' => 4][$z], gc_tile_sizes($k))) % 4 !== 0 || count(gc_tile_sizes($k)) !== $k) $ts = false;
t($ts, 'Übersicht: Kachelgrößen füllen je Gruppe volle Zeilen (1–9 Kacheln)');
$cj = (string)file_get_contents($root . '/assets/js/community.js');
t(str_contains($cj, "e.key === 'd'") && str_contains($cj, 'preventDefault') && str_contains($cj, 'ArrowDown') && str_contains($cj, "'Enter'") && str_contains($cj, "'Escape'"), 'community.js: Strg+D, Pfeile, Enter, Escape');
t(!preg_match('~\b(fetch|XMLHttpRequest|eval|innerHTML)\b~', $cj), 'community.js: keine Netzwerkaufrufe, kein eval/innerHTML');

// ---------- Hilfelinks ----------
$ok = true; foreach (gc_help_links() as [$nm, $ds, $url, $reg]) if (!preg_match('~^https://[a-z0-9.-]+/$~', $url) || !in_array($reg, ['DE', 'EU'], true)) $ok = false;
t($ok && count(gc_help_links()) >= 5, 'Hilfelinks: nur https-Startseiten, DE/EU, mindestens 5');

// ---------- Registrierung, i18n ----------
t(isset(PAGE_DEFAULTS['community.php']) && PAGE_DEFAULTS['community.php'][3] === 'Community', 'Seitenregister: community.php (Community)');
$tsv = (string)file_get_contents($root . '/assets/i18n/site-community.tsv'); $cols = true;
foreach (explode("\n", trim($tsv)) as $l) if ($l !== '' && !str_starts_with($l, '//') && count(explode("\t", $l)) !== 4) $cols = false;
t($cols && str_contains((string)file_get_contents($root . '/assets/js/site-dict.js'), 'Direkt-Zugriff'), 'i18n: site-community.tsv 4-spaltig und im Wörterbuch gebaut');
$src = (string)file_get_contents($root . '/community.php');
t(!preg_match('~<script(?![^>]*\bsrc=)[^>]*>~i', $src) && !preg_match('~\son[a-z]+\s*=~i', $src), 'community.php: keine Inline-Skripte, keine on…-Attribute');

// ---------- Testkonten ----------
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$U = [
    'plain' => auth_create('gcplain' . $tag, 'Test-Passwort-123!', $role('GCPlain', []), 'GC Plain'),
    'nx'    => auth_create('gcnx' . $tag, 'Test-Passwort-123!', $role('GCNexus', ['community.use']), 'GC Nexus'),
    'mod'   => auth_create('gcmod' . $tag, 'Test-Passwort-123!', $role('GCMod', ['community.use', 'vrcx.access', 'nexus.community']), 'GC Mod'),
];

// ---------- HTTP über Mock-Server ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo "ok"; exit; }'
    . ' if ($f === "community.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '3']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path, string $jar = '') use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true];
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $tmp . '/' . $jar; $o[CURLOPT_COOKIEFILE] = $tmp . '/' . $jar; }
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$code, substr($r, 0, $hs), substr($r, $hs)];
};
$labelsHtml = array_map(fn($l) => htmlspecialchars($l, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $must);
$menuCheck = function (string $b) use ($labelsHtml): bool { foreach ($labelsHtml as $l) if (!str_contains($b, '<b>' . $l . '</b>')) return false; return true; };

[$c, , $b] = $http('/community.php');
t($c === 200 && str_contains($b, 'class="hs-side"') && str_contains($b, 'id="hsTabs"') && str_contains($b, 'id="gcQ"') && str_contains($b, 'data-gc-items='), 'abgemeldet: Seite 200 mit Seitenleiste und Direkt-Zugriff');
t($menuCheck($b), 'abgemeldet: alle 16 Menüpunkte in der Leiste');
t(str_contains($b, 'Du bist nicht angemeldet.') && str_contains($b, 'admin.php?next=community.php'), 'abgemeldet: Hinweis + Login-Link');
t(!str_contains($b, 'id="lgbtqia"') && !str_contains($b, 'regenbogenportal.de') && !str_contains($b, 'id="s-chat"') && str_contains($b, 'href="community.php?v=chat"') && str_contains($b, 'kommt in Etappe 5') && str_contains($b, 'aria-current="page"'), 'Übersicht: nur Kacheln, keine langen Inhalte (kein LGBTQIA+-Text), Platzhalter mit Etappe, Übersicht markiert');
foreach (['profile', 'following', 'saved', 'friends', 'friendlog', 'network', 'blocked', 'clubs', 'together', 'calendar', 'furry', 'lgbtq', 'rooms', 'chat', 'voice', 'albums'] as $vid) {
    [$cv, , $bv] = $http('/community.php?v=' . $vid);
    $own = preg_match_all('~<section class="gc-sec gc-view"~', $bv);
    t($cv === 200 && $own === 1 && str_contains($bv, 'data-gc-id="' . $vid . '" aria-current="page"') && substr_count($bv, 'aria-current="page"') === 1 && str_contains($bv, 'class="hs-side"') && !str_contains($bv, 'id="g-ich"'), 'Ansicht ?v=' . $vid . ': genau ein Bereich, Menüpunkt markiert, Seitenleiste da');
}
[$cv, , $bv] = $http('/community.php?v=lgbtq');
t(str_contains($bv, 'id="lgbtqia"') && str_contains($bv, 'https://www.regenbogenportal.de/') && !str_contains($bv, 'id="s-chat"'), 'Ansicht LGBTQIA+: Safe-Space-Regeln und Hilfelinks (nur dort)');
t(str_contains($bv, 'Hass gegen queere oder Furry-Menschen') && str_contains($bv, 'v=clubs&amp;safe=1') && str_contains($bv, 'v=calendar&amp;pride=1') && !str_contains($bv, 'kommen in späteren Etappen') && !str_contains($bv, 'data-pane="queer"') && str_contains($bv, 'Art. 9 DSGVO'), 'Ansicht LGBTQIA+ (abgemeldet): aktuelle Hinweise, Filter-Links, kein Formular, keine Angaben');
[$cv, , $bv] = $http('/community.php?v=chat');
t(str_contains($bv, 'id="s-chat"') && str_contains($bv, 'kommt in Etappe 5') && !str_contains($bv, 'regenbogenportal'), 'Ansicht Platzhalter: kurze „kommt in …“-Ansicht');
[$cv, , $bv] = $http('/community.php?v=furry');
t(str_contains($bv, 'href="furhub.php"') && !str_contains($bv, 'id="lgbtqia"'), 'Ansicht Furry: eigene Ansicht mit Einstieg in den Furry Hub');
foreach (['nope', '../admin', 'modq', 'profile%0A', 'PROFILE', 'a-profile'] as $bad) {
    [$cv, , $bv] = $http('/community.php?v=' . $bad);
    t($cv === 200 && !str_contains($bv, 'gc-sec gc-view') && str_contains($bv, 'id="g-ich"'), 'ungültige Ansicht „' . $bad . '“ → Übersicht');
}
t(!preg_match('~href="[^"]*(nsfw|erp|darkroom|strip|chat18|daten18|regeln18)[^"]*"~i', $b), 'abgemeldet: kein 18+-Link im HTML');
t(!str_contains($b, 'Community-Moderation'), 'abgemeldet: keine Moderation');
t(substr_count($b, 'class="gc-card') === 16 && !str_contains($b, 'data-pane=') && str_contains($b, '🔒 Anmeldung nötig') && str_contains($b, 'sz-m') && str_contains($b, 'nx-masonry'), 'Raster: 16 Kacheln mit sz-Klassen im Mauerwerk, abgemeldet mit Schloss-Hinweis');
[$cv, , $bv] = $http('/community.php?v=profile');
t(str_contains($bv, '🔒 Anmeldung mit GhostID nötig') && str_contains($bv, 'id="webprofile"') && str_contains($bv, '🔒 Anmeldung nötig') && !str_contains($bv, 'name="gcweb"'), 'abgemeldet: Profil-Ansicht zeigt nur Hinweise, kein Formular');

$logged = function (string $key, string $jar) use ($http, $U): array { $http('/__login?uid=' . $U[$key], $jar); return $http('/community.php', $jar); };
[$c, , $b] = $logged('plain', 'j1');
t($c === 200 && $menuCheck($b) && !str_contains($b, 'Du bist nicht angemeldet.') && str_contains($b, 'fehlt dir noch das Recht.') && !str_contains($b, 'data-pane='), 'angemeldet ohne community.use: Seite + Hinweis zum fehlenden Recht, keine Bereiche');
[$c, , $bv] = $http('/community.php?v=profile', 'j1');
t(!str_contains($bv, 'data-pane=') && str_contains($bv, 'name="gcweb"') && !str_contains($bv, 'assets/js/community-app.js'), 'ohne community.use: Profil-Ansicht – Webseiten-Profil bearbeitbar, kein Community-Bereich/Skript');
[$c, , $b] = $logged('nx', 'j2');
t($c === 200 && $menuCheck($b) && !str_contains($b, 'Du bist nicht angemeldet.') && !str_contains($b, 'fehlt dir noch das Recht') && !str_contains($b, 'data-pane=') && !str_contains($b, 'href="nexus.php') && !str_contains($b, 'assets/js/community-app.js'), 'angemeldet mit community.use: Übersicht ohne Bereiche/Skripte (die laden in ihrer Ansicht), keine Links nach nexus.php');
foreach (['profile', 'following', 'saved', 'friends', 'blocked', 'clubs', 'calendar'] as $vid) {
    [$cv, , $bv] = $http('/community.php?v=' . $vid, 'j2');
    t(substr_count($bv, 'data-pane="') === 1 && str_contains($bv, 'data-pane="' . $vid . '"') && str_contains($bv, 'assets/js/community-app.js') && !str_contains($bv, 'community-rooms.js'), 'Ansicht ?v=' . $vid . ' (mit Recht): nur dieser Bereich + Skript');
}
[$cv, , $bv] = $http('/community.php?v=friendlog', 'j2');
t(str_contains($bv, 'id="flList"') && str_contains($bv, 'assets/js/community-app.js') && str_contains($bv, 'assets/js/gc-friendlog.js') && str_contains($bv, 'assets/css/gc-friendlog.css') && !str_contains($bv, 'data-pane=') && !preg_match('~data-fl="[a-z_]+" checked~', $bv), 'Ansicht Freundes-Log: eigene Ansicht, Skripte, nichts vorausgewählt');
[$cv, , $bv] = $http('/community.php?v=rooms', 'j2');
t(str_contains($bv, 'data-pane="rooms"') && str_contains($bv, 'assets/js/community-rooms.js') && str_contains($bv, 'assets/js/community-app.js') && substr_count($bv, 'data-pane="') === 1, 'Ansicht Chaträume: Bereich + beide Skripte');
[$cv, , $bv] = $http('/community.php?v=network', 'j2');
t(str_contains($bv, 'id="gnList"') && str_contains($bv, 'assets/js/community-app.js') && str_contains($bv, 'assets/js/gc-net.js') && str_contains($bv, 'assets/css/gc-network.css') && !str_contains($bv, 'data-pane=') && !preg_match('~id="gnOn"[^>]*checked~', $bv) && str_contains($bv, 'aria-hidden="true"></div>'), 'Ansicht Netzwerk: eigene Ansicht, Skripte, nichts vorausgewählt, Netzbild aria-hidden');
[$cv, , $bv] = $http('/community.php?v=voice', 'j2');
t(str_contains($bv, 'id="voiceweb"') && str_contains($bv, 'id="a-voice"') && str_contains($bv, 'id="gvShow"') && str_contains($bv, 'assets/js/gc-voice.js') && !str_contains($bv, 'data-pane='), 'Ansicht Sprachräume: „Wer ist da?“, Wahl des Namens + Sprachraum (Test)');
[$cv, , $bv] = $http('/community.php?v=profile', 'j2');
t(str_contains($bv, 'data-pane="profile"') && str_contains($bv, 'id="webprofile"') && str_contains($bv, 'name="gcweb"') && str_contains($bv, 'Community-Profil') && str_contains($bv, 'Profilseite der Webseite') && !preg_match('~VRChat|Nexus-Konto~', (string)strstr($bv, '<main')), 'Profil-Ansicht: Community-Profil und Webseiten-Profil getrennt, ohne VRChat-Felder');
t(!str_contains($b, 'Community-Moderation') && !str_contains($b, '🔒 Anmeldung nötig'), 'angemeldet: ohne nexus.community keine Moderation, kein Schloss-Hinweis');
[$c, , $b] = $logged('mod', 'j3');
t($c === 200 && str_contains($b, 'href="community.php?v=modq"') && str_contains($b, 'Community-Moderation'), 'mit nexus.community: Moderations-Eintrag in der Leiste (vorhandenes Recht, unverändert)');
[$cv, , $bv] = $http('/community.php?v=modq', 'j3');
t(str_contains($bv, 'href="nexus.php#t=community:mod"') && substr_count($bv, 'aria-current="page"') === 1, 'mit nexus.community: eigene Ansicht Moderation mit Einstieg');
t(!preg_match('~href="[^"]*(nsfw|erp|darkroom|strip|chat18|daten18|regeln18)[^"]*"~i', $b), 'angemeldet: kein 18+-Link im HTML');
t(isset(PERMISSIONS['community.use']), 'Recht community.use (GhostID-Zugang, docs/ghostid-zugang.md)');
$aj = (string)file_get_contents($root . '/assets/js/community-app.js');
t(!preg_match('~\\b(innerHTML|outerHTML|eval|insertAdjacentHTML|document\\.write)\\b~', $aj) && str_contains($aj, "fetch('community.php'"), 'community-app.js: nur DOM/textContent, Aufrufe nur an community.php');

if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
