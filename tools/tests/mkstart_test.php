<?php
/**
 * Tests für die Marktplatz-Startseite „⭐ Hauptdownloads“ (inc/modules/mkstart.php, market.php) – nur Fixtures und Testkonten, kein Netz.
 *   php tools/tests/mkstart_test.php              (SQLite)
 *   php my.php tools/tests/mkstart_test.php       (MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmks-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/mkstart.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$db = site_db();
$sfx = bin2hex(random_bytes(3));
$fx = json_decode((string)file_get_contents(__DIR__ . '/fixtures/mkstart_releases.json'), true);

// Release-Daten aus dem Fixture über die echten Parser/Zwischenspeicher (rel_fetch mit Ersatz-Abruf schreibt den Cache)
$mkFetch = function (array $fx) {
    return function (string $url) use ($fx) { foreach (['vrc_nexus' => 'vrc', 'd2_nexus' => 'd2', 'node_discord' => 'bot'] as $repo => $id) if (str_contains($url, '/' . $repo . '/')) return [200, json_encode($fx[$id])]; return [404, '']; };
};
$status = rel_status(['vrc', 'd2', 'bot'], $mkFetch($fx));
$cards = mks_auto_cards($status);
$by = []; foreach ($cards as $c) $by[$c['key']] = $c;
t(isset($by['vrc'], $by['watch'], $by['deck'], $by['twitch'], $by['pet'], $by['d2'], $by['bot']), 'Karten: VRC Nexus, Watch, Stream Deck, Twitch, Pet, D2 Nexus, Discord-Bot');
t($by['vrc']['version'] === '9.4.0', 'Version stammt vom neuesten stabilen Release (Vorabversion 9.5.0 ignoriert)');
$labels = array_column($by['vrc']['files'], 'label');
t(count($by['vrc']['files']) === 7 && in_array('🍎 macOS – Apple Silicon', $labels, true) && in_array('🍎 macOS – Intel', $labels, true) && in_array('🐧 Linux – AppImage', $labels, true) && in_array('📱 Android', $labels, true), 'VRC Nexus: Setup, portable, AppImage, tar.gz, 2x dmg, apk erkannt');
$all = []; foreach ($cards as $c) foreach ($c['files'] as $f) $all[] = $f['name'];
t(!array_filter($all, fn($x) => preg_match('/\.(sig|blockmap|yml)$/', $x)), 'Meta-Dateien (.sig, .blockmap, .yml) werden nicht als Download gelistet');
$setup = array_values(array_filter($by['vrc']['files'], fn($f) => str_ends_with($f['name'], '-Setup.exe')))[0];
$port = array_values(array_filter($by['vrc']['files'], fn($f) => str_ends_with($f['name'], '-portable.exe')))[0];
t($setup['sig'] && str_ends_with($setup['sig_url'], '-Setup.exe.sig') && !$port['sig'], '.sig-Abzeichen nur, wenn eine passende .sig existiert');
t($by['deck']['files'][0]['sig'] && $by['d2']['files'][0]['sig'] && !$by['bot']['files'][0]['sig'], '.sig-Abzeichen auch bei Stream Deck und D2 Nexus, nicht beim Bot ohne .sig');
t(count($by['watch']['files']) === 2 && count($by['pet']['files']) === 1 && count($by['twitch']['files']) === 1, 'Watch (App + Zifferblatt), Pet, Twitch-ZIP');
t(isset($by['unity:GhostNode-VIP-Board'], $by['unity:GhostNode-Dance-Station']) && $by['unity:GhostNode-Dance-Station']['title'] === 'Dance Station', 'jedes *.unitypackage bekommt automatisch eine Karte');
t(isset($by['other']) && $by['other']['files'][0]['name'] === 'mystery.bin', 'unbekannte Dateien landen unter „Weitere Dateien“');
t(str_starts_with($by['vrc']['files'][0]['url'], 'https://github.com/ghostnode-labs/') && $by['vrc']['files'][0]['size'] > 0 && $by['vrc']['date'] > 0, 'Link, Größe und Datum vorhanden');
$fxw = $fx; foreach (['GhostNode-WoltLab-VRC-Nexus.tar', 'GhostNode-WoltLab-Style-SylvanClub.tar'] as $wn) $fxw['vrc'][1]['assets'][] = ['name' => $wn, 'browser_download_url' => 'https://github.com/ghostnode-labs/vrc_nexus/releases/download/vrc-nexus-v9.4.0/' . $wn, 'size' => 4000, 'download_count' => 0, 'digest' => ''];
$byw = []; foreach (mks_auto_cards(rel_status(['vrc', 'd2', 'bot'], $mkFetch($fxw))) as $c) $byw[$c['key']] = $c;
t(isset($byw['woltlab']) && array_column($byw['woltlab']['files'], 'label') === ['🧩 Plugin VRC Nexus', '🎨 Style Sylvan Club'] && !in_array('GhostNode-WoltLab-VRC-Nexus.tar', array_column($byw['other']['files'] ?? [], 'name'), true),
    'WoltLab-Pakete (Plugin + Style) bekommen eine eigene Karte, nicht „Weitere Dateien“');
// „immer“: ein neues Paket am Release erscheint ohne Codeänderung
$fx2 = $fx; $fx2['vrc'][1]['assets'][] = ['name' => 'GhostNode-Station-Tool.unitypackage', 'browser_download_url' => 'https://github.com/ghostnode-labs/vrc_nexus/releases/download/vrc-nexus-v9.4.0/GhostNode-Station-Tool.unitypackage', 'size' => 5000, 'download_count' => 0, 'digest' => ''];
$cards2 = mks_auto_cards(rel_status(['vrc', 'd2', 'bot'], $mkFetch($fx2)));
t(in_array('unity:GhostNode-Station-Tool', array_column($cards2, 'key'), true), 'neues Unity-Paket erscheint von selbst');
t(!mks_auto_cards(['vrc' => ['v' => '', 'assets' => [], 'date' => 0, 'url' => ''], 'd2' => ['v' => '', 'assets' => []], 'bot' => ['v' => '', 'assets' => []]]), 'GitHub nicht erreichbar → keine Karten, kein Fehler');
$rel_fetch_ok = rel_fetch('vrc', $mkFetch($fx)) && is_file(data_path('cache/releases_vrc.json'));   // Cache für den HTTP-Teil
rel_fetch('d2', $mkFetch($fx)); rel_fetch('bot', $mkFetch($fx));
t($rel_fetch_ok, 'Zwischenspeicher der Releases vorhanden (keine neuen Abrufe)');

// ---------- URL-Prüfung ----------
$good = ['https://github.com/ghostnode-labs/vrc_nexus/releases/download/v1/x.zip', 'https://github.com/ghostnode-labs/d2_nexus', 'https://ghostnode-labs.dev/uploads/tool.zip'];
$bad = ['http://github.com/ghostnode-labs/x', 'https://github.com/other/x', 'https://github.com/ghostnode-labs', 'https://github.com.evil.com/ghostnode-labs/x', 'https://evil.com/ghostnode-labs/x', 'https://user@github.com/ghostnode-labs/x',
    'https://github.com:444/ghostnode-labs/x', 'https://github.com/ghostnode-labs/../x', 'https://github.com/ghostnode-labs/%2e%2e/x', 'javascript:alert(1)', 'https://ghostnode-labs.dev/admin.php', 'https://ghostnode-labs.dev/uploads/../data/x',
    'https://github.com/ghostnode-labs/x y', "https://github.com/ghostnode-labs/x\n", 'https://github.com/ghostnode-labs/x"onclick="', 'https://evil.com/uploads/x', 'ftp://github.com/ghostnode-labs/x', '', 'https://github.com/ghostnode-labs//x'];
t(!array_filter($good, fn($u) => !mks_url_ok($u)), 'erlaubte Adressen (github.com/ghostnode-labs/*, eigene Uploads)');
$leak = array_filter($bad, 'mks_url_ok');
t(!$leak, 'unerlaubte Adressen abgelehnt' . ($leak ? ' – durchgelassen: ' . implode(' | ', $leak) : ''));

// ---------- Konten ----------
$mkRole = function (array $perms) use ($db) {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Mks' . bin2hex(random_bytes(3))]);
    $rid = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $p]);
    return $rid;
};
$rUser = $mkRole(['vrcx.access']); $rMod = $mkRole(['vrcx.access', 'market.manage', 'admin.access']);
$U = ['user' => auth_create('mksu' . $sfx, 'Test-Passwort-123!', $rUser, 'Mks U'), 'mod' => auth_create('mksm' . $sfx, 'Test-Passwort-123!', $rMod, 'Mks M')];
mks_schema();
t(in_array('mkt_start', db_tables($db), true), 'Tabelle mkt_start angelegt (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');
$db->exec('DELETE FROM mkt_start');
$mod = user_load($U['mod']); $usr = user_load($U['user']);
foreach ([fn() => mks_flag('pin', 'vrc', true, $usr), fn() => mks_add('T', 'D', $good[0], $usr), fn() => mks_del(1, $usr)] as $i => $f) {
    $err = ''; try { $f(); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
    t($err === 'Keine Berechtigung.', 'ohne market.manage abgelehnt (' . ['pin', 'add', 'del'][$i] . ')');
}

// ---------- HTTP ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = basename(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)); if (!in_array($f, ["market.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', array|string|null $post = null, array $headers = [], bool $csrf = true): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; if ($csrf) $headers = array_merge($headers, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
$startVisible = fn(string $html) => (bool)preg_match('/<section class="mk-start" id="mkStart"[^>]*aria-label="[^"]*"\s*>/', $html);
try {
    $jm = $login('mod'); $ju = $login('user');
    $r = req('/market.php');
    t($r['code'] === 200 && $startVisible($r['body']) && str_contains($r['body'], 'Hauptdownloads') && str_contains($r['body'], 'VRC-Nexus-9.4.0-Setup.exe') && str_contains($r['body'], '🔏 .sig vorhanden ✓'), 'Startseite ist die erste Ansicht (anonym) mit Downloads und .sig-Abzeichen');
    t(str_contains($r['body'], 'GhostNode-Dance-Station.unitypackage') && str_contains($r['body'], 'ghostnode-bot-2.9.0.zip') && str_contains($r['body'], 'D2-Nexus-1.4.0-Setup.exe'), 'Unity-Pakete, Discord-Bot und D2 Nexus auf der Startseite');
    t(!str_contains($r['body'], 'data-start-flag="pin"') && !str_contains($r['body'], 'id="mkStartAdd"'), 'Verwaltung nur für market.manage sichtbar');
    $r2 = req('/market.php?type=plugin');
    t($r2['code'] === 200 && !$startVisible($r2['body']) && str_contains($r2['body'], 'id="mkStart" aria-label="Start und Hauptdownloads" hidden'), 'mit ?type=plugin bleibt die Startseite verborgen');
    $r3 = req('/market.php?type=alle');
    t(!$startVisible($r3['body']), '?type=alle zeigt den bisherigen Marktplatz');
    $rm = req('/market.php', $jm);
    t(str_contains($rm['body'], 'data-start-flag="pin"') && str_contains($rm['body'], 'id="mkStartAdd"'), 'Admin sieht Anpinnen/Ausblenden und das Formular');

    // Rechte, CSRF, Validierung
    $post = fn(string $act, array $f, string $jar, bool $csrf = true) => req('/market.php?api=' . $act, $jar, $f, [], $csrf);
    t($post('start_flag', ['kind' => 'pin', 'ref' => 'bot', 'on' => '1'], $ju)['code'] === 400, 'normaler Nutzer: Anpinnen abgelehnt');
    t($post('start_flag', ['kind' => 'pin', 'ref' => 'bot', 'on' => '1'], '')['code'] >= 400, 'ohne Anmeldung abgelehnt');
    $nc = $post('start_flag', ['kind' => 'pin', 'ref' => 'bot', 'on' => '1'], $jm, false);
    t($nc['code'] >= 400 && !array_filter(mks_rows('pin')), 'Admin ohne CSRF-Token abgelehnt, nichts gespeichert');
    t($post('start_flag', ['kind' => 'pin', 'ref' => 'bot', 'on' => '1'], $jm)['code'] === 200 && count(mks_rows('pin')) === 1, 'Admin: Karte anpinnen');
    $pos = function (string $html, string $key) { return strpos($html, 'data-card="' . $key . '"'); };
    $rp = req('/market.php');
    t($pos($rp['body'], 'bot') !== false && $pos($rp['body'], 'bot') < $pos($rp['body'], 'vrc'), 'angepinnte Karte steht vor den anderen');
    t($post('start_flag', ['kind' => 'hide', 'ref' => 'unity:GhostNode-Dance-Station', 'on' => '1'], $jm)['code'] === 200, 'Admin: Karte ausblenden');
    $rh = req('/market.php'); $rha = req('/market.php', $jm);
    t(!str_contains($rh['body'], 'data-card="unity:GhostNode-Dance-Station"') && str_contains($rha['body'], 'data-card="unity:GhostNode-Dance-Station"') && str_contains($rha['body'], '🙈 ausgeblendet'), 'ausgeblendet: für Besucher weg, für Admin markiert sichtbar');
    t($post('start_flag', ['kind' => 'hide', 'ref' => 'unity:GhostNode-Dance-Station', 'on' => '0'], $jm)['code'] === 200 && !mks_rows('hide'), 'Admin: wieder einblenden');
    t($post('start_flag', ['kind' => 'bogus', 'ref' => 'x', 'on' => '1'], $jm)['code'] === 400 && $post('start_flag', ['kind' => 'pin', 'ref' => '<script>', 'on' => '1'], $jm)['code'] === 400, 'ungültige Art/Referenz abgelehnt');
    t($post('start_add', ['title' => 'Mein Tool', 'description' => 'Kurz', 'url' => 'https://evil.com/x.zip'], $jm)['code'] === 400, 'manueller Eintrag mit fremder Adresse abgelehnt');
    t($post('start_add', ['title' => 'Mein Tool', 'description' => 'Kurz', 'url' => 'http://github.com/ghostnode-labs/x'], $jm)['code'] === 400, 'manueller Eintrag ohne https abgelehnt');
    t($post('start_add', ['title' => 'Mein Tool', 'description' => 'Kurz', 'url' => $good[0]], $ju)['code'] === 400, 'manueller Eintrag ohne Recht abgelehnt');
    t($post('start_add', ['title' => 'NSFW Toy Pack', 'description' => '', 'url' => $good[0]], $jm)['code'] === 400 && $post('start_add', ['title' => 'Tool', 'description' => '18+ lovense', 'url' => $good[0]], $jm)['code'] === 400, '18+-Titel/-Texte abgelehnt');
    t($post('start_add', ['title' => '<b>x</b>', 'description' => '', 'url' => $good[0]], $jm)['code'] === 200, 'Titel mit HTML wird bereinigt gespeichert');
    $db->exec("DELETE FROM mkt_start WHERE kind = 'manual'");
    $ra = $post('start_add', ['title' => 'Mein Tool', 'description' => 'Hilfswerkzeug', 'url' => $good[0]], $jm);
    t($ra['code'] === 200 && count(mks_rows('manual')) === 1, 'manueller Eintrag gespeichert');
    $rv = req('/market.php');
    t(str_contains($rv['body'], 'Mein Tool') && str_contains($rv['body'], $good[0]), 'manueller Eintrag erscheint auf der Startseite');
    $mid = (int)mks_rows('manual')[0]['id'];
    t($post('start_del', ['id' => $mid], $ju)['code'] === 400 && count(mks_rows('manual')) === 1, 'Löschen ohne Recht abgelehnt');
    t($post('start_del', ['id' => $mid], $jm)['code'] === 200 && !mks_rows('manual'), 'Admin löscht manuellen Eintrag');
    t($post('start_del', ['id' => 999999], $jm)['code'] === 400, 'unbekannte ID abgelehnt');
} finally { proc_terminate($proc); }

// ---------- Highlights: kein 18+ ----------
$item = fn(string $type, string $name, string $desc, int $upd, int $dl, array $tags = []) => ['type' => $type, 'ref' => strtolower($name), 'name' => $name, 'description' => $desc, 'category' => '', 'tags' => $tags, 'updated' => $upd, 'downloads' => $dl];
$hl = mks_highlights(null, [$item('plugin', 'Hübsches Plugin', 'normal', 100, 5), $item('theme', 'Lewd Theme', 'x', 300, 99), $item('scene', 'Tanz', 'NSFW Szene', 200, 50), $item('automation', 'Toy Control', 'x', 250, 40), $item('widget', 'Uhr', 'x', 50, 0, ['18+']), $item('widget', 'Wetter', 'x', 10, 0)],
    [['title' => 'Shader Pack', 'description' => 'ok', 'category' => 'shader', 'tags' => [], 'updated' => 5], ['title' => 'Hentai Avatar', 'description' => '', 'category' => '', 'tags' => [], 'updated' => 9]]);
$names = array_column($hl['new'], 'name');
t($names === ['Hübsches Plugin', 'Wetter'] && array_column($hl['popular'], 'name') === ['Hübsches Plugin'] && array_column($hl['assets'], 'title') === ['Shader Pack'], 'Highlights: 18+-Treffer (Name, Beschreibung, Tags) herausgefiltert, Sortierung neu/beliebt');
t(($hl['counts']['theme'] ?? 0) === 0 && $hl['counts']['plugin'] === 1, 'Zähler je Typ ohne 18+');
$mkAdult = mks_cards(false, $status);
t(!array_filter($mkAdult, fn($c) => mkt_adult_hit($c['title'], $c['desc'])), 'keine 18+-Karte in den Hauptdownloads');

// aufräumen
foreach (glob($tmp . '/data/cache/*') ?: [] as $f) @unlink($f);
echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
