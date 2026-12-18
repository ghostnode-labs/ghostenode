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
t($app === ['profile', 'following', 'saved', 'friends', 'blocked', 'clubs', 'calendar', 'rooms'] && !array_filter(gc_items(), fn($i) => $i['kind'] === 'app' && $i['perm'] !== 'community.use'), 'Bereiche über die GhostID (Recht community.use): Profil, Folge ich, Gemerkt, Freunde, Blockiert, Clubs, Kalender');
$cols = []; foreach (gc_menu_base() as [$gi, $gl, $items]) { $w = 0; foreach ($items as $it) $w += ['s' => 1, 'm' => 2, 'l' => 3, 'xl' => 4][$it[7]] + ($it[0] === 'lgbtq' ? 4 : 0); $cols[] = $w % 4; }
t(!array_filter($cols), 'Raster: jede Gruppe füllt volle Zeilen (4 Spalten, keine Lücken)');
$ids = array_column(gc_items(), 'id');
t(count($ids) === count(array_unique($ids)), 'Menü: Kennungen eindeutig');
t(GC_NAME === 'GhostCommunity' && GC_PROFILE === 'GhostProfile', 'Name als Konstante (ein Ort)');
$soon = array_column(array_filter(gc_items(), fn($i) => $i['kind'] === 'soon'), 'id');
t($soon === ['friendlog', 'network', 'together', 'chat', 'voice', 'albums'], 'Platzhalter: Log, Netzwerk, Gemeinsam, Chat, Sprache, Alben (Chaträume seit Etappe 2 ein Bereich)');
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
t(in_array('#s-chat', array_column($d, 'h'), true) && in_array('#lgbtqia', array_column($d, 'h'), true) && in_array('furhub.php', array_column($d, 'h'), true), 'Direkt-Zugriff: Platzhalter/LGBTQIA+ als Anker, Furry → furhub.php');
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
t(str_contains($b, 'id="lgbtqia"') && str_contains($b, 'https://www.regenbogenportal.de/') && str_contains($b, 'id="s-chat"') && str_contains($b, 'kommt in Etappe 5'), 'abgemeldet: LGBTQIA+-Bereich mit Hilfelinks, Platzhalter mit Etappe');
t(!preg_match('~href="[^"]*(nsfw|erp|darkroom|strip|chat18|daten18|regeln18)[^"]*"~i', $b), 'abgemeldet: kein 18+-Link im HTML');
t(!str_contains($b, 'Community-Moderation'), 'abgemeldet: keine Moderation');
t(substr_count($b, 'class="gc-card') >= 17 && !str_contains($b, 'data-pane=') && str_contains($b, '🔒 Anmeldung mit GhostID nötig') && str_contains($b, 'sz-xl') && str_contains($b, 'nx-masonry'), 'Raster: Karten mit sz-Klassen im Mauerwerk');

$logged = function (string $key, string $jar) use ($http, $U): array { $http('/__login?uid=' . $U[$key], $jar); return $http('/community.php', $jar); };
[$c, , $b] = $logged('plain', 'j1');
t($c === 200 && $menuCheck($b) && !str_contains($b, 'Du bist nicht angemeldet.') && str_contains($b, 'fehlt dir noch das Recht.') && !str_contains($b, 'data-pane='), 'angemeldet ohne community.use: Seite + Hinweis zum fehlenden Recht, keine Bereiche');
[$c, , $b] = $logged('nx', 'j2');
t($c === 200 && $menuCheck($b) && !str_contains($b, 'Du bist nicht angemeldet.') && !str_contains($b, 'fehlt dir noch das Recht') && str_contains($b, 'data-pane="profile"') && str_contains($b, 'data-pane="clubs"') && !str_contains($b, 'href="nexus.php') && str_contains($b, 'href="furhub.php"') && str_contains($b, 'assets/js/community-app.js'), 'angemeldet mit community.use (ohne VRChat): Bereiche direkt auf der Seite, keine Links nach nexus.php');
t(!str_contains($b, 'Community-Moderation') && !str_contains($b, '🔒 Anmeldung nötig'), 'angemeldet: ohne nexus.community keine Moderation, kein Schloss-Hinweis');
[$c, , $b] = $logged('mod', 'j3');
t($c === 200 && str_contains($b, 'href="nexus.php#t=community:mod"') && str_contains($b, 'Community-Moderation'), 'mit nexus.community: Moderations-Eintrag (vorhandenes Recht, unverändert)');
t(!preg_match('~href="[^"]*(nsfw|erp|darkroom|strip|chat18|daten18|regeln18)[^"]*"~i', $b), 'angemeldet: kein 18+-Link im HTML');
t(isset(PERMISSIONS['community.use']), 'Recht community.use (GhostID-Zugang, docs/ghostid-zugang.md)');
$aj = (string)file_get_contents($root . '/assets/js/community-app.js');
t(!preg_match('~\\b(innerHTML|outerHTML|eval|insertAdjacentHTML|document\\.write)\\b~', $aj) && str_contains($aj, "fetch('community.php'"), 'community-app.js: nur DOM/textContent, Aufrufe nur an community.php');

if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
