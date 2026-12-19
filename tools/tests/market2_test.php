<?php
/**
 * Tests für den Marktplatz 2.0 (market.php, assets.php, themes.php, client.php?a=scene_submit, inc/modules/market2.php, Admin → 🧩 Marktplatz)
 * – nur Testdaten und Wegwerf-Schlüssel, keine echten Konten.
 *   php tools/tests/market2_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/market2_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port); die Anmeldung läuft über einen Haken im Wegwerf-Router.
 * Prüft u. a. dass die bestehenden App-Schnittstellen (market.php?api=index, ?dl=, themes.php?api=index|got) unverändert antworten.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmkt-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/market_tab.php';
require_once __DIR__ . '/../../inc/modules/nexus_client.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $needle = ''): string { try { $f(); return ''; } catch (Throwable $e) { return $needle === '' || stripos($e->getMessage(), $needle) !== false ? $e->getMessage() : '!' . $e->getMessage(); } }
function unrate(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$sfx = bin2hex(random_bytes(3));
$db = site_db();

// ---------- Schema ----------
mkt_schema();
t(count(array_intersect(['mkt_packages', 'mkt_ratings', 'mkt_reports', 'mkt_assets', 'mkt_scene_keys'], db_tables($db))) === 5 && setting('mkt_schema') === MKT_SCHEMA, 'Migration 1: Tabellen mkt_* (' . $engine . ')');
t(in_array('category', db_columns($db, 'mkt_packages'), true) && in_array('signer_fp', db_columns($db, 'mkt_packages'), true), 'Spalten category + signer_fp');
t(isset(MKT_ADMIN_TABS['market']) && MKT_ADMIN_TABS['market'][2] === 'market.manage' && isset(PERMISSIONS['market.manage']), 'Admin-Reiter „Marktplatz“ mit Recht market.manage');
t(str_contains((string)file_get_contents(APP_ROOT . '/inc/core/pages.php'), "'assets.php'"), 'assets.php im Seiten-Register');
foreach (['mkt_daily_max' => '100', 'mkt_report_hide' => '2', 'mkt_pkg_on' => '1', 'mkt_assets_on' => '1', 'mkt_assets_review' => '1'] as $k => $v) set_setting($k, $v);
foreach (['mkt_packages', 'mkt_ratings', 'mkt_reports', 'mkt_assets', 'mkt_scene_keys'] as $tb) $db->exec('DELETE FROM ' . $tb);   // gemeinsame Test-DB (MySQL)

// ---------- Testkonten ----------
$mkRole = function (array $perms) use ($db, $sfx) {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Mkt' . bin2hex(random_bytes(3))]);
    $rid = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $p]);
    return $rid;
};
$rUser = $mkRole(['vrcx.access']); $rMod = $mkRole(['vrcx.access', 'market.manage', 'admin.access']);
$U = [];
foreach (['a' => $rUser, 'b' => $rUser, 'c' => $rUser, 'mod' => $rMod] as $k => $r) $U[$k] = auth_create('mkt' . $k . $sfx, 'Test-Passwort-123!', $r, 'Mkt ' . strtoupper($k));
$u = fn(string $k) => user_load($U[$k]);

// ---------- Szenen: Format der App (NXSCENE1) ----------
$b64u = fn(string $b) => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
$kpA = sodium_crypto_sign_keypair(); $kpB = sodium_crypto_sign_keypair(); $kpM = sodium_crypto_sign_keypair(); $kpW = sodium_crypto_sign_keypair();
$scene = function (array $over = [], $kp = null, bool $sign = true, ?callable $mut = null) use ($b64u, $kpA) {
    $kp = $kp ?? $kpA;
    $d = array_merge(['format' => 'nexus-osc-scene', 'v' => 1, 'kind' => 'motion', 'name' => 'Ohren wackeln', 'note' => 'Dreimal wackeln', 'created' => 1764417600000, 'adult' => false,
        'params' => [['n' => 'Ears/Wiggle', 't' => 'bool'], ['n' => 'Tail', 't' => 'float'], ['n' => 'Outfit', 't' => 'int']],
        'steps' => [[0, 0, true], [0, 1, 0.5], [0, 2, 3], [600, 0, false], [1200, 0, true], [1800, 1, -0.25]]], $over);
    if ($sign) $d['signer'] = ['name' => 'Fuchs', 'key' => base64_encode(sodium_crypto_sign_publickey($kp))];
    $body = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if ($mut) $body = $mut($body);
    $sig = $sign ? sodium_crypto_sign_detached("NXSCENE1\n" . $body, sodium_crypto_sign_secretkey($kp)) : '';
    return 'NXSCENE1.' . $b64u($body) . '.' . ($sign ? $b64u($sig) : '');
};
$ok = mkt_scene_decode($scene());
t($ok['signed'] && $ok['data']['kind'] === 'motion' && count($ok['data']['steps']) === 6 && preg_match('/^[0-9A-F]{4}(-[0-9A-F]{4}){3}$/', $ok['fp']), 'gültige signierte Szene wird gelesen (Fingerabdruck ' . $ok['fp'] . ')');
$t0 = $scene();
$parts = explode('.', $t0);
$tampered = $parts[0] . '.' . $b64u(str_replace('Dreimal', 'Viermal', base64_decode(strtr($parts[1], '-_', '+/')))) . '.' . $parts[2];
t(throws(fn() => mkt_scene_decode($tampered), 'Signatur stimmt nicht') !== '', 'veränderte Datei: Signatur stimmt nicht');
t(!mkt_scene_decode($scene([], null, false))['signed'], 'unsignierte Szene ist lesbar (aber nicht einreichbar, s. u.)');
$bad = [
    'adult: true' => [fn() => $scene(['adult' => true]), 'nicht erlaubt'],
    '🔞-Parameter' => [fn() => $scene(['params' => [['n' => 'OGB/Pen/x/Depth', 't' => 'float']], 'steps' => [[0, 0, 0.5]]]), 'nicht erlaubt'],
    'unbekanntes Feld oben' => [fn() => $scene(['script' => 'x']), 'unbekanntes Feld'],
    'unbekanntes Feld im Parameter' => [fn() => $scene(['params' => [['n' => 'A', 't' => 'bool', 'x' => 1]], 'steps' => [[0, 0, true]]]), 'unbekanntes Feld'],
    '__proto__ als Schlüssel' => [fn() => $scene([], null, true, fn($b) => substr($b, 0, -1) . ',"__proto__":{}}'), 'unbekanntes Feld'],
    '__proto__ als Name' => [fn() => $scene(['params' => [['n' => 'a/__proto__', 't' => 'bool']], 'steps' => [[0, 0, true]]]), 'ungültiger Name'],
    'VRChat-eigener Parameter' => [fn() => $scene(['params' => [['n' => 'GestureLeft', 't' => 'int']], 'steps' => [[0, 0, 1]]]), 'VRChat-eigener'],
    'Name mit Sonderzeichen' => [fn() => $scene(['params' => [['n' => 'Ohr<b>', 't' => 'bool']], 'steps' => [[0, 0, true]]]), 'ungültiger Name'],
    'Richtungs-Umschalter im Namen' => [fn() => $scene(['name' => "Ohren\u{202E}"]), 'Steuerzeichen'],
    'Name zu lang (41)' => [fn() => $scene(['name' => str_repeat('x', 41)]), 'zu lang'],
    '129 Parameter' => [fn() => $scene(['params' => array_map(fn($i) => ['n' => 'P' . $i, 't' => 'bool'], range(1, 129)), 'steps' => array_map(fn($i) => [0, $i, true], range(0, 128))]), 'zu viele Parameter'],
    '2001 Schritte' => [fn() => $scene(['params' => [['n' => 'A', 't' => 'int']], 'steps' => array_map(fn($i) => [$i, 0, $i % 256], range(0, 2000))]), 'zu viele Schritte'],
    'Zeit über 300 s' => [fn() => $scene(['steps' => [[0, 0, true], [0, 1, 0.1], [0, 2, 1], [300001, 0, false]]]), 'Zeit außerhalb'],
    'nicht sortiert' => [fn() => $scene(['steps' => [[500, 0, true], [0, 1, 0.1], [0, 2, 1]]]), 'nicht nach Zeit'],
    'Wert passt nicht (int 256)' => [fn() => $scene(['steps' => [[0, 0, true], [0, 1, 0.1], [0, 2, 256]]]), 'Wert passt nicht'],
    'Wert passt nicht (float 1.5)' => [fn() => $scene(['steps' => [[0, 0, true], [0, 1, 1.5], [0, 2, 1]]]), 'Wert passt nicht'],
    'bool als 1' => [fn() => $scene(['steps' => [[0, 0, 1], [0, 1, 0.1], [0, 2, 1]]]), 'Wert passt nicht'],
    'unbenutzter Parameter' => [fn() => $scene(['steps' => [[0, 0, true], [0, 1, 0.1]]]), 'nicht benutzte'],
    'doppelter Parameter' => [fn() => $scene(['params' => [['n' => 'A', 't' => 'bool'], ['n' => 'A', 't' => 'bool']], 'steps' => [[0, 0, true], [0, 1, true]]]), 'doppelt'],
    'Szene mit Zeit ≠ 0' => [fn() => $scene(['kind' => 'scene']), 'auf einmal'],
    'falsche Hülle' => [fn() => 'NXSCENE2.abcd.', 'kein VRC-Nexus-Szenen-Text'],
    'neuere Formatversion' => [fn() => $scene(['v' => 2]), 'neueren'],
    'Signatur ohne Absender' => [fn() => explode('.', $scene([], null, false))[0] . '.' . explode('.', $scene([], null, false))[1] . '.' . $b64u(str_repeat('x', 64)), 'ohne Absender'],
    'zu groß' => [fn() => 'NXSCENE1.' . str_repeat('A', 270000) . '.', 'zu groß'],
];
foreach ($bad as $name => [$mk, $needle]) { $m = throws(fn() => mkt_scene_decode($mk()), $needle); t($m !== '' && $m[0] !== '!', 'abgelehnt: ' . $name . ' → ' . $m); }
// Texte, die die echte App (VRC Nexus 9.3, oscshare.js encode() mit Node-Ed25519, Wegwerf-Schlüssel) erzeugt hat
$APP = ['ok' => 'NXSCENE1.eyJmb3JtYXQiOiJuZXh1cy1vc2Mtc2NlbmUiLCJ2IjoxLCJraW5kIjoibW90aW9uIiwibmFtZSI6Ik9ocmVuIiwiY3JlYXRlZCI6MTc2NDQxNzYwMDAwMCwiYWR1bHQiOmZhbHNlLCJwYXJhbXMiOlt7Im4iOiJFYXJzIiwidCI6ImJvb2wifSx7Im4iOiJUYWlsIiwidCI6ImZsb2F0In1dLCJzdGVwcyI6W1swLDAsdHJ1ZV0sWzEwMCwxLDAuNV1dLCJzaWduZXIiOnsibmFtZSI6IkZ1Y2hzIiwia2V5IjoiTjZlU2ZIb3cwd3VJNGVXK0FnVTlFbitGcy90SjVVdzFaWmk2dkpLMEhvTT0ifX0.bY0dD8GZFNkLwrWtvOoQw08u_jUB403FFJfm4pWs4OKxUk8E-0PUV3D-_LcHxLt_JVwKxmNlPs1atdtq5ga3Bw',
    'nbsp' => 'NXSCENE1.eyJmb3JtYXQiOiJuZXh1cy1vc2Mtc2NlbmUiLCJ2IjoxLCJraW5kIjoibW90aW9uIiwibmFtZSI6IsKgT2hyZW7CoCIsImNyZWF0ZWQiOjE3NjQ0MTc2MDAwMDAsImFkdWx0IjpmYWxzZSwicGFyYW1zIjpbeyJuIjoiRWFycyIsInQiOiJib29sIn0seyJuIjoiVGFpbCIsInQiOiJmbG9hdCJ9XSwic3RlcHMiOltbMCwwLHRydWVdLFsxMDAsMSwwLjVdXSwic2lnbmVyIjp7Im5hbWUiOiJGdWNocyIsImtleSI6Ik42ZVNmSG93MHd1STRlVytBZ1U5RW4rRnMvdEo1VXcxWlppNnZKSzBIb009In19.UVAQvYi9R1-4ayiHGc7V36w2p3qatlOCLPS2U7b_4A61-mZGfJqLMSND4QZyXfg0DPkU2GM6-9dqB7BRKLrOCg',
    'nl' => 'NXSCENE1.eyJmb3JtYXQiOiJuZXh1cy1vc2Mtc2NlbmUiLCJ2IjoxLCJraW5kIjoibW90aW9uIiwibmFtZSI6Ik9ocmVuIiwiY3JlYXRlZCI6MTc2NDQxNzYwMDAwMCwiYWR1bHQiOmZhbHNlLCJwYXJhbXMiOlt7Im4iOiJFYXJzXG4iLCJ0IjoiYm9vbCJ9LHsibiI6IlRhaWwiLCJ0IjoiZmxvYXQifV0sInN0ZXBzIjpbWzAsMCx0cnVlXSxbMTAwLDEsMC41XV0sInNpZ25lciI6eyJuYW1lIjoiRnVjaHMiLCJrZXkiOiJONmVTZkhvdzB3dUk0ZVcrQWdVOUVuK0ZzL3RKNVV3MVpaaTZ2SkswSG9NPSJ9fQ.IvUyl_Y-vnGKmuU6Ltb7pmN6Q40KWTBPWGpM4wtIuVvo2A7sLLksX9YVKz5_DkkXrn2NbMoYuxRDigAjLFEcAw',
    'tampered' => 'NXSCENE1.eyJmb3JtYXQiOiJuZXh1cy1vc2Mtc2NlbmUiLCJ2IjoxLCJraW5kIjoibW90aW9uIiwibmFtZSI6IlgiLCJjcmVhdGVkIjoxNzY0NDE3NjAwMDAwLCJhZHVsdCI6ZmFsc2UsInBhcmFtcyI6W3sibiI6IkVhcnMiLCJ0IjoiYm9vbCJ9LHsibiI6IlRhaWwiLCJ0IjoiZmxvYXQifV0sInN0ZXBzIjpbWzAsMCx0cnVlXSxbMTAwLDEsMC41XV0sInNpZ25lciI6eyJuYW1lIjoiRnVjaHMiLCJrZXkiOiJONmVTZkhvdzB3dUk0ZVcrQWdVOUVuK0ZzL3RKNVV3MVpaaTZ2SkswSG9NPSJ9fQ.bY0dD8GZFNkLwrWtvOoQw08u_jUB403FFJfm4pWs4OKxUk8E-0PUV3D-_LcHxLt_JVwKxmNlPs1atdtq5ga3Bw'];
$x = mkt_scene_decode($APP['ok']);
t($x['signed'] && $x['data']['name'] === 'Ohren' && $x['text'] === $APP['ok'], 'App-Text (Node-Signatur) wird angenommen');
t(mkt_scene_decode($APP['nbsp'])['data']['name'] === 'Ohren', 'Leerraum wie JavaScript-trim() (geschütztes Leerzeichen)');
t(throws(fn() => mkt_scene_decode($APP['nl']), 'ungültiger Name') !== '', 'Parametername mit Zeilenumbruch am Ende abgelehnt (wie die App)');
t(throws(fn() => mkt_scene_decode($APP['tampered']), 'Signatur stimmt nicht') !== '', 'veränderter App-Text abgelehnt');
t(mkt_scene_decode($APP['ok'] . "\u{00A0}\n")['text'] === $APP['ok'], 'Leerraum am Ende des Textes wird wie in der App entfernt');
$fl = mkt_scene_decode($scene(['steps' => [[0.0, 0, true], [0, 1, 0], [0, 2, 1.0], [600.0, 0, false]]]));
t($fl['data']['steps'][3][0] === 600, 'ganze Zahlen auch als 600.0 / 1.0 (wie Number.isInteger in der App)');
$desc = mkt_describe('scene', $ok['data']);
t(str_contains(implode("\n", $desc), 'Ears/Wiggle = an') && str_contains(implode("\n", $desc), 'Fingerabdruck ' . $ok['fp']), 'lesbare Vorschau: ' . $desc[0]);

// ---------- Szenen einreichen, Schlüssel pinnen ----------
unrate();
t(throws(fn() => mkt_pkg_submit($u('a'), 'scene', $scene([], null, false)), 'Nur signierte') !== '', 'unsignierte Szene wird nicht angenommen');
$r1 = mkt_pkg_submit($u('a'), 'scene', $scene(), ['category' => 'motion', 'tags' => ['ohren', 'tanz']]);
t($r1['status'] === 'pending' && mkt_pkg('scene', $r1['slug'])['category'] === 'motion', 'Szene eingereicht → wartet auf Prüfung (Kategorie gespeichert)');
$st = $db->prepare('SELECT pubkey FROM mkt_scene_keys WHERE user_id = ?'); $st->execute([$U['a']]); $pinnedA = $st->fetchColumn(); $st->closeCursor(); unset($st);   // offene Abfrage hielte sonst den SQLite-Lesestand fest
t($pinnedA === base64_encode(sodium_crypto_sign_publickey($kpA)), 'Schlüssel beim ersten Upload an das Konto gebunden');
t(throws(fn() => mkt_pkg_submit($u('a'), 'scene', $scene(['name' => 'Andere'], $kpB)), 'anderen Schlüssel') !== '', 'anderer Schlüssel für dasselbe Konto: abgelehnt');
$r2 = mkt_pkg_submit($u('a'), 'scene', $scene(['note' => 'neu']));
t($r2['slug'] === $r1['slug'] && mkt_pkg('scene', $r1['slug'])['rev'] === 2, 'gleicher Name = neue Fassung (Rev. 2)');
t(mkt_scene_key_reset($U['a'], $u('mod')) && mkt_pkg_submit($u('a'), 'scene', $scene(['name' => 'Neuer Schlüssel'], $kpB))['status'] === 'pending', 'Admin setzt Schlüssel zurück → neuer Schlüssel geht');
t(throws(fn() => mkt_scene_key_reset($U['a'], $u('b')), 'Berechtigung') !== '', 'Zurücksetzen nur mit market.manage');
t(throws(fn() => mkt_pkg_submit($u('c'), 'scene', $scene(['name' => 'Geklaut'], $kpB)), 'anderen Konto') !== '', 'Schlüssel eines anderen Kontos: abgelehnt (keine fremden Szenen einstellen)');
$mod = mkt_pkg_submit($u('mod'), 'scene', $scene(['name' => 'Prüfer-Szene', 'kind' => 'scene', 'steps' => [[0, 0, true], [0, 1, 0.5], [0, 2, 3]]], $kpM));
t($mod['status'] === 'approved', 'Prüfer veröffentlichen sofort');

// ---------- Automationen ----------
$auto = fn(array $rules, array $over = []) => json_encode(array_merge(['format' => 'nexus-automation', 'v' => 1, 'name' => 'Begrüßung', 'rules' => $rules], $over), JSON_UNESCAPED_UNICODE);
$rule = ['name' => 'Hallo', 'trigger' => 'player_join', 'arg' => 'friends', 'script' => "chatbox Hallo {spieler_name}!\nwait 2\nparam Ears = 1", 'cooldown' => 30, 'window' => '18:00-23:00', 'only_game' => true];
$pa = mkt_validate_package('automation', $auto([$rule]));
t($pa['data']['rules'][0]['trigger'] === 'player_join' && hash('sha256', $pa['json']) === $pa['sha256'], 'gültige Automation, SHA-256 über die gespeicherte Fassung');
t(str_contains(implode("\n", mkt_describe('automation', $pa['data'])), 'Wenn 👋 Spieler kommt'), 'lesbare Vorschau der Automation');
foreach (['webhook' => [$auto([['script' => 'webhook https://example.invalid'] + $rule]), 'webhook'], 'unbekannter Auslöser' => [$auto([['trigger' => 'exec'] + $rule]), 'Auslöser'],
    'unbekannter Schritt' => [$auto([['script' => 'shell rm -rf'] + $rule]), 'unbekannter Schritt'], 'HTML/JS im Text' => [$auto([['script' => 'chatbox <script>alert(1)</script>'] + $rule]), 'Code'],
    'unbekanntes Feld' => [$auto([$rule + ['eval' => 'x']]), 'unbekannter Schlüssel'], '18+' => [$auto([['script' => 'chatbox nsfw time'] + $rule]), 'nicht erlaubt'],
    'Uhrzeit falsch' => [$auto([['trigger' => 'time', 'arg' => '25:00'] + $rule]), 'HH:MM'], 'zu viele Regeln' => [$auto(array_fill(0, 51, $rule)), 'höchstens']] as $name => [$raw, $needle]) {
    $m = throws(fn() => mkt_validate_package('automation', $raw), $needle); t($m !== '' && $m[0] !== '!', 'Automation abgelehnt: ' . $name . ' → ' . $m);
}
$exp = json_encode(['app' => 'VRC Nexus', 'kind' => 'automation', 'version' => '9.3.0', 'rules' => [$rule + ['on' => true]]]);
t(mkt_validate_package('automation', $exp, ['name' => 'Aus der App'])['data']['name'] === 'Aus der App', 'App-Export wird übernommen');
unrate();
$ar = mkt_pkg_submit($u('b'), 'automation', $auto([$rule]), ['tags' => 'begrüßung']);
t($ar['status'] === 'pending', 'Automation eingereicht');

// ---------- Bewertungen ----------
$mp = mkt_pkg('scene', $mod['slug']);
t(throws(fn() => mkt_rate($u('mod'), 'scene', $mod['slug'], 5), 'Eigene') !== '', 'eigene Einträge nicht bewertbar');
t(throws(fn() => mkt_rate($u('a'), 'scene', $r1['slug'], 5), 'nicht gefunden') !== '', 'wartende Einträge nicht bewertbar');
mkt_rate($u('a'), 'scene', $mod['slug'], 5); mkt_rate($u('b'), 'scene', $mod['slug'], 2); mkt_rate($u('b'), 'scene', $mod['slug'], 4);
t(mkt_rating('scene', $mod['slug']) === [4.5, 2], 'Bewertung: Durchschnitt 4,5 aus 2 (Änderung ersetzt)');
mkt_rate($u('b'), 'scene', $mod['slug'], 0);
t(mkt_rating('scene', $mod['slug']) === [5.0, 1], '0 Sterne = Bewertung zurücknehmen');

// ---------- Meldungen ----------
$rp = mkt_report($u('a'), 'scene', $mod['slug'], 'broken', 'geht nicht');
t($rp > 0 && mkt_report($u('a'), 'scene', $mod['slug'], 'spam', '') === $rp, 'Meldung angelegt, doppelte Meldung zählt nicht doppelt');
t(throws(fn() => mkt_report($u('a'), 'scene', $mod['slug'], 'quatsch', ''), 'Grund') !== '', 'Grund muss aus der Liste kommen');
mkt_report($u('b'), 'scene', $mod['slug'], 'malicious', '');
t(mkt_pkg('scene', $mod['slug'])['status'] === 'hidden', 'ab 2 Meldungen verschiedener Konten automatisch gesperrt');
foreach (mkt_reports('open') as $x) mkt_report_handle((int)$x['id'], 'dismiss', 'unbegründet', $u('mod'));
t(mkt_pkg('scene', $mod['slug'])['status'] === 'approved' && mkt_report_count() === 0, 'alle Meldungen unbegründet → wieder freigegeben');
mkt_report($u('c'), 'scene', $mod['slug'], 'adult', '');
mkt_report_handle((int)mkt_reports('open')[0]['id'], 'block', 'Test-Sperre', $u('mod'));
t(mkt_pkg('scene', $mod['slug'])['status'] === 'rejected' && mkt_report_count() === 0, '„Eintrag sperren“ lehnt ab und erledigt die Meldungen');
t(throws(fn() => mkt_report_handle(1, 'done', '', $u('a')), 'Berechtigung') !== '', 'Meldungen bearbeiten nur mit market.manage');
mkt_pkg_review($mp['id'], 'approved', '', $u('mod'));

// ---------- Assets ----------
unrate();
$asset = ['title' => 'Lowpoly Baum', 'description' => 'Ein Baum', 'category' => 'prop', 'licence' => 'cc-by-4.0', 'url' => 'https://example.com/baum', 'author' => 'Fuchs', 'tags' => 'baum, lowpoly'];
t(throws(fn() => mkt_asset_save($u('a'), ['licence' => ''] + $asset), 'Lizenz') !== '', 'Asset ohne Lizenz abgelehnt');
t(throws(fn() => mkt_asset_save($u('a'), ['licence' => 'own'] + $asset), 'Lizenztext') !== '', '„Eigene Bedingungen“ brauchen einen Text');
t(throws(fn() => mkt_asset_save($u('a'), ['url' => 'http://example.com/x'] + $asset), 'https') !== '', 'nur https-Links');
t(throws(fn() => mkt_asset_save($u('a'), ['url' => 'https://127.0.0.1/x'] + $asset), 'öffentliche') !== '' || throws(fn() => mkt_asset_save($u('a'), ['url' => 'https://127.0.0.1/x'] + $asset)) !== '', 'keine lokalen Adressen');
t(throws(fn() => mkt_asset_save($u('a'), ['title' => 'NSFW Paket'] + $asset), 'nicht erlaubt') !== '', '18+-Assets abgelehnt');
$im = imagecreatetruecolor(800, 500); imagefill($im, 0, 0, imagecolorallocate($im, 30, 120, 200)); ob_start(); imagejpeg($im, null, 90); $jpg = ob_get_clean();
$a1 = mkt_asset_save($u('a'), $asset, $jpg);
$a2 = mkt_asset_save($u('b'), ['title' => 'Nur zum Ansehen', 'licence' => 'view-only', 'category' => 'texture'] + $asset);
$a3 = mkt_asset_save($u('b'), ['title' => 'Eigene Lizenz', 'licence' => 'own', 'licence_text' => 'Nutzung nur in eigenen Welten, keine Weitergabe.', 'category' => 'shader'] + $asset);
t($a1['status'] === 'pending' && !mkt_assets(), 'Assets warten auf Prüfung (Einstellung „prüfen“)');
foreach ([$a1, $a2, $a3] as $x) mkt_asset_review($x['id'], 'approved', '', $u('mod'));
$img = mkt_asset($a1['id']);
$sz = @getimagesize(mkt_asset_dir() . '/' . $img['preview']);
t($sz && $sz[0] === 640 && $sz[1] === 400, 'Vorschaubild neu kodiert und auf 640 px verkleinert');
t(throws(fn() => mkt_asset_save($u('a'), $asset, 'kein bild')) !== '', 'kaputtes Bild abgelehnt');
t(count(mkt_assets(['licence' => 'view-only'])) === 1 && count(mkt_assets(['category' => 'shader'])) === 1 && count(mkt_assets(['q' => 'ansehen'])) === 1 && count(mkt_assets()) === 3, 'Filter nach Lizenz, Kategorie und Suche');
t(mkt_assets(['category' => 'shader'])[0]['licence_text'] !== '' && mkt_assets(['licence' => 'cc-by-4.0'])[0]['licence_text'] === '', 'Lizenztext nur bei „Eigene Bedingungen“');
t(throws(fn() => mkt_asset_save($u('b'), ['id' => $a1['id']] + $asset), 'jemand anderem') !== '', 'fremde Assets nicht änderbar');

// ---------- HTTP: Seiten und Schnittstellen ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = basename(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)); if (!in_array($f, ["market.php", "assets.php", "themes.php", "client.php", "admin.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', array|string|null $post = null, array $headers = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $headers = array_merge($headers, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
$verify = fn(array $j) => isset($j['index'], $j['sig'], $j['key']) && sodium_crypto_sign_verify_detached(base64_decode($j['sig']), $j['index'], base64_decode($j['key']));

try {
    // bestehende App-Schnittstellen: Plugin und Theme anlegen wie bisher (Katalog-Dateien), dann Antworten prüfen
    $z = new ZipArchive(); $nxp = $tmp . '/p.nxp'; $z->open($nxp, ZipArchive::CREATE);
    $z->addFromString('plugin.json', json_encode(['format' => 1, 'id' => 'test-plugin', 'version' => '1.0.0', 'name' => 'Test-Plugin', 'author' => 'T', 'description' => 'Ein Test', 'permissions' => ['chatbox'], 'apps' => ['vrc', 'd2'], 'tags' => ['test']]));
    $z->addFromString('main.js', 'module.exports = {};'); $z->close();
    $m = mk_inspect($nxp); $sha = hash_file('sha256', $nxp); copy($nxp, mk_dir() . '/pkg/test-plugin-1.0.0.nxp');
    mk_update(function (array &$all) use ($m, $sha, $nxp, $U) { $all['test-plugin'] = ['id' => 'test-plugin', 'owner' => $U['b'], 'created' => time(), 'downloads' => 0, 'category' => 'tools',
        'versions' => [$m + ['sha256' => $sha, 'size' => filesize($nxp), 'uploaded' => time(), 'by' => $U['b'], 'status' => 'approved', 'changelog' => '', 'note' => '']]]; });
    tm_update(function (array &$all) use ($U) { $all['test-theme'] = tm_validate(['id' => 'test-theme', 'name' => 'Test Theme', 'scheme' => 'dark', 'colors' => ['bg' => '#000000', 'panel' => '#111111', 'accent' => '#38d5e6', 'text' => '#ffffff', 'muted' => '#999999']])
        + ['owner' => $U['c'], 'status' => 'approved', 'note' => '', 'uploaded' => time(), 'installs' => 0]; });

    $r = req('/market.php?api=index');
    $idx = json_decode($r['json']['index'] ?? '', true);
    t($r['code'] === 200 && array_keys($r['json']) === ['index', 'sig', 'key'] && $verify($r['json']), 'api=index: {index, sig, key}, Signatur gültig');
    t(array_keys($idx) === ['format', 'generated', 'apps', 'plugins'] && $idx['format'] === 1, 'api=index: Katalog-Kopf unverändert');
    t(array_keys($idx['plugins'][0]) === ['id', 'name', 'version', 'author', 'description', 'icon', 'category', 'apps', 'tags', 'permissions', 'groups', 'nexus', 'd2nexus', 'homepage', 'size', 'sha256', 'updated', 'downloads', 'changelog', 'url'],
        'api=index: Plugin-Felder unverändert (VRC Nexus / D2 Nexus)');
    t(str_contains($idx['plugins'][0]['url'], '/market.php?dl=test-plugin&v=1.0.0'), 'api=index: Paket-URL wie bisher (market.php?dl=)');
    // 9.9: Bewertung (Durchschnitt + Anzahl) im signierten Katalog – erst ab der ersten Stimme, sonst bleibt der Eintrag wie bisher
    mkt_rate($u('a'), 'plugin', 'test-plugin', 4); mkt_rate($u('c'), 'plugin', 'test-plugin', 5);
    $r9 = req('/market.php?api=index'); $i9 = json_decode($r9['json']['index'] ?? '', true);
    t($verify($r9['json']) && ($i9['plugins'][0]['rating'] ?? null) === 4.5 && ($i9['plugins'][0]['votes'] ?? null) === 2, 'api=index: rating + votes aus den Bewertungen, Signatur gültig');
    t(array_slice(array_keys($i9['plugins'][0]), 0, 20) === array_keys($idx['plugins'][0]), 'api=index: bisherige Felder in gleicher Reihenfolge, rating/votes nur angehängt');
    mkt_rate($u('a'), 'plugin', 'test-plugin', 0); mkt_rate($u('c'), 'plugin', 'test-plugin', 0);
    $i9 = json_decode(mk_index()['index'], true);
    t(!isset($i9['plugins'][0]['rating']) && !isset($i9['plugins'][0]['votes']), 'api=index: ohne Stimmen keine rating-Felder');
    $d = req('/market.php?dl=test-plugin&v=1.0.0');
    t($d['code'] === 200 && hash('sha256', $d['body']) === $sha, '?dl= liefert das Paket mit passender SHA-256');
    $th = req('/themes.php?api=index');
    $ti = json_decode($th['json']['index'] ?? '', true);
    t($th['code'] === 200 && $verify($th['json']) && ($ti['kind'] ?? '') === 'themes' && array_keys($ti['themes'][0]) === ['id', 'name', 'author', 'scheme', 'colors', 'updated', 'installs'], 'themes.php?api=index unverändert');
    t(req('/themes.php?api=got&id=test-theme')['json'] === ['ok' => true] && tm_load()['test-theme']['installs'] === 1, 'themes.php?api=got zählt weiter');
    $tr = req('/themes.php');
    t($tr['code'] === 302 && preg_match('/Location: market\.php\?type=themes/i', $tr['head']), 'themes.php (Seite) leitet in den gemeinsamen Marktplatz');

    // Szenen-Katalog + Download
    $sc = req('/market.php?api=scenes');
    $si = json_decode($sc['json']['index'] ?? '', true);
    t($sc['code'] === 200 && $verify($sc['json']) && $sc['json']['key'] === $r['json']['key'] && ($si['kind'] ?? '') === 'scenes', 'api=scenes: signiert mit dem Marktplatz-Schlüssel');
    $ids = array_column($si['scenes'], 'id');
    t($ids === [$mod['slug']], 'api=scenes: nur freigegebene Szenen (wartende fehlen)');
    $e0 = $si['scenes'][0];
    t($e0['sender']['name'] === 'Fuchs' && $e0['sender']['key'] === base64_encode(sodium_crypto_sign_publickey($kpM)) && $e0['params'] === 3 && $e0['kind'] === 'scene', 'api=scenes: Absender, Schlüssel, Anzahl Parameter');
    $dl = req('/market.php?scene=' . rawurlencode($mod['slug']));
    t($dl['code'] === 200 && $dl['body'] === mkt_pkg('scene', $mod['slug'])['data'] && hash('sha256', $dl['body']) === $e0['sha256'] && stripos($dl['head'], '.nxscene') !== false, '?scene= liefert den Text unverändert (SHA-256 wie im Katalog)');
    t(req('/market.php?scene=' . rawurlencode($r1['slug']))['code'] === 404, '?scene= für wartende Szene: 404');
    t(req('/market.php?api=pkg&kind=scene&id=' . rawurlencode($r1['slug']), $login('a'))['code'] === 200, 'Eigentümer kann die eigene wartende Szene laden');

    // App-Upload über client.php mit Geräte-Token
    unrate();
    $tok = nc_token_create($U['c'], 'Test-PC');
    $H = ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'];
    $kpC = sodium_crypto_sign_keypair();
    $cs = req('/client.php?a=scene_submit', '', json_encode(['text' => $scene(['name' => 'Vom PC'], $kpC), 'category' => 'emote', 'tags' => ['pc', 'test']]), $H);

    t($cs['code'] === 200 && ($cs['json']['status'] ?? '') === 'pending' && mkt_pkg('scene', $cs['json']['id'])['category'] === 'emote', 'client.php?a=scene_submit: eingereicht (wartet auf Prüfung)');
    $ca = req('/client.php?act=scene_submit', '', json_encode(['text' => $scene(['name' => 'Adult', 'adult' => true], $kpC)]), $H);
    t($ca['code'] === 400 && str_contains((string)($ca['json']['error'] ?? ''), 'nicht erlaubt'), '18+-Szene aus der App: 400 „nicht erlaubt“ (auch über ?act=)');
    $cu = req('/client.php?a=scene_submit', '', json_encode(['text' => $scene(['name' => 'Unsigniert'], null, false)]), $H);
    t($cu['code'] === 400 && str_contains((string)$cu['json']['error'], 'signiert'), 'unsignierte Szene aus der App: 400');
    $ck = req('/client.php?a=scene_submit', '', json_encode(['text' => $scene(['name' => 'Fremd'], $kpA)]), $H);
    t($ck['code'] === 400 && str_contains((string)$ck['json']['error'], 'anderen Schlüssel'), 'App-Upload mit anderem Schlüssel: 400');
    t(req('/client.php?a=scene_submit', '', json_encode(['text' => 'x']), ['Content-Type: application/json'])['code'] === 401, 'ohne Token: 401');
    $lim = 0; for ($i = 0; $i < 8; $i++) { $x = req('/client.php?a=scene_submit', '', json_encode(['text' => $scene(['name' => 'Flut ' . $i], $kpC)]), $H); if ($x['code'] === 400 && str_contains((string)$x['json']['error'], 'Zu viele')) $lim++; }
    t($lim > 0, 'Bremse je Konto greift (' . $lim . ' von 8 abgelehnt)');

    // Webseite: Einreichen, Prüfen, Bewerten, Melden über HTTP
    unrate();
    $jb = $login('b');
    $w = req('/market.php?api=pkg_check', $jb, ['kind' => 'scene', 'json' => $scene(['name' => 'Web-Szene'], $kpW)]);
    t($w['code'] === 200 && $w['json']['signed'] === true && $w['json']['summary'], 'pkg_check: Vorschau vor dem Einreichen');
    $w = req('/market.php?api=pkg_submit', $jb, ['kind' => 'scene', 'json' => $scene(['name' => 'Web-Szene'], $kpW), 'category' => 'fx', 'tags' => 'web']);
    t($w['code'] === 200 && $w['json']['status'] === 'pending', 'pkg_submit über die Webseite');
    t(req('/market.php?api=pkg_submit', '', ['kind' => 'scene', 'json' => 'x'])['code'] === 400, 'pkg_submit ohne Anmeldung abgelehnt');
    t(req('/market.php?api=pkg_submit', $jb, ['kind' => 'scene', 'json' => 'x'], ['Origin: https://evil.example'])['json']['error'] === 'Anfrage abgelehnt (fremde Herkunft).', 'fremde Herkunft abgelehnt');
    $rt = req('/market.php?api=rate', $jb, ['kind' => 'theme', 'ref' => 'test-theme', 'stars' => '4']);
    t($rt['code'] === 200 && $rt['json']['rating'] === [4, 1], 'Theme bewerten über die Webseite');
    t(req('/market.php?api=rate', $jb, ['kind' => 'plugin', 'ref' => 'test-plugin', 'stars' => '5'])['code'] === 400, 'eigenes Plugin bewerten: abgelehnt');
    t(req('/market.php?api=report', $jb, ['kind' => 'widget', 'ref' => 'clock', 'reason' => 'broken'])['code'] === 200, 'Widget melden (landet in der Warteschlange)');
    $th = req('/market.php?api=theme&id=test-theme');
    t($th['code'] === 200 && $th['json']['colors']['bg'] === '#000000', 'Theme als Datei herunterladen');

    $pg = req('/market.php');
    t($pg['code'] === 200 && str_contains($pg['body'], 'data-type="scene"') && str_contains($pg['body'], 'data-type="plugin"') && str_contains($pg['body'], 'data-type="theme"') && str_contains($pg['body'], 'data-type="widget"'), 'market.php zeigt alle Typen');
    t(str_contains($pg['body'], 'Vorschau: Was macht das Paket?') && str_contains($pg['body'], 'Fingerabdruck'), 'Szenen-Karte mit lesbarer Vorschau');
    t(!str_contains($pg['body'], 'Vom PC'), 'wartende Szenen sind öffentlich unsichtbar');
    $pa = req('/market.php?author=' . $U['mod']);
    t($pa['code'] === 200 && str_contains($pa['body'], 'Einträge von') && str_contains($pa['body'], 'Prüfer-Szene') && !str_contains($pa['body'], 'Test-Plugin'), 'Autorenseite market.php?author=');
    $as = req('/assets.php?licence=view-only');
    t($as['code'] === 200 && str_contains($as['body'], 'Nur zum Ansehen') && !str_contains($as['body'], 'Lowpoly Baum') && str_contains($as['body'], 'Lizenz: Nur ansehen'), 'assets.php filtert nach Lizenz und zeigt den Lizenz-Hinweis');
    $ai = req('/assets.php?img=' . $a1['id']);
    t($ai['code'] === 200 && stripos($ai['head'], 'image/jpeg') !== false && strlen($ai['body']) > 100, 'Vorschaubild ausgeliefert');
    $go = req('/assets.php?go=' . $a1['id']);
    t($go['code'] === 302 && str_contains($go['head'], 'Location: https://example.com/baum') && mkt_asset($a1['id'])['clicks'] === 1, '?go= leitet zum Shop und zählt');
    $sv = req('/assets.php?api=save', $login('c'), ['title' => 'Web-Asset', 'category' => 'audio', 'licence' => 'cc0', 'url' => 'https://example.org/a']);
    t($sv['code'] === 200 && mkt_asset($sv['json']['id'])['status'] === 'pending', 'Asset über die Webseite eintragen');

    $ad = req('/admin.php?tab=market', $login('mod'));
    t($ad['code'] === 200 && str_contains($ad['body'], 'Meldungen') && str_contains($ad['body'], 'Vom PC') && str_contains($ad['body'], 'Web-Asset') && str_contains($ad['body'], 'Szenen-Schlüssel'), 'Admin → Marktplatz: Warteschlange, Meldungen, Schlüssel');
    $ap = req('/admin.php', $login('mod'), ['tab' => 'market', 'action' => 'mkt_review', 'type' => 'scene', 'id' => (string)mkt_pkg('scene', $cs['json']['id'])['id'], 'decision' => 'approved']);
    t(in_array($ap['code'], [200, 302, 303], true) && mkt_pkg('scene', $cs['json']['id'])['status'] === 'approved', 'Admin gibt die App-Szene frei');
    $an = req('/admin.php', $login('a'), ['tab' => 'market', 'action' => 'mkt_review', 'type' => 'scene', 'id' => (string)mkt_pkg('scene', $r1['slug'])['id'], 'decision' => 'approved']);
    t(mkt_pkg('scene', $r1['slug'])['status'] === 'pending', 'ohne market.manage: Freigabe verweigert');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
    exec('rm -rf ' . escapeshellarg($tmp));
}
echo "\n" . ($n - $fails) . "/$n ok ($engine)\n";
exit($fails ? 1 : 0);
