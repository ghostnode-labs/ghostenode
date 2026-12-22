<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für ⌚ Fluffogotchi auf der Uhr (inc/modules/watchpet.php, furhub.php?api=watch_*, Zentrale → Mein Konto → Uhr verbinden, me.php):
 * Anmeldung per Geräte-Code (Start, falscher Code, Ablauf, Einmaligkeit, Ratenlimits, CSRF), Token nur für die Haustier-Endpunkte,
 * Trennen, gesperrtes/deaktiviertes Konto, Panik und Wartung, Abgleich „was neuer ist, gewinnt“ (gemeinsame Testfälle mit JS und Java:
 * tools/tests/fixtures/watchpet_merge.json), Sicherung überschriebener Stände, Größen-/Formatgrenzen, nie Klartext-Token in der DB.
 * Nur Testdaten (Wegwerf-Ordner, Mock-Server php -S) – keine echten Konten.
 *   php tools/tests/watchpet_test.php            (SQLite)
 *   php my.php tools/tests/watchpet_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnwp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/furhub.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/watchpet.php';
require_once $root . '/inc/modules/me.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
/** Vergleichsform: Schlüssel sortiert, leere Listen = leere Objekte, Zahlen als float */
function canon($v) {
    if (is_array($v)) { if ($v === []) return '{}'; if (!array_is_list($v)) ksort($v); return array_map('canon', $v); }
    if (is_int($v) || is_float($v)) return round((float)$v, 6);
    return $v;
}
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = fh_db();
$q1 = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$tag = bin2hex(random_bytes(3));
if (!auth_account()) auth_create('own' . $tag, 'Test-Passwort-123!', 1, 'Besitzerin');
site_db()->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['WP' . $tag]); $role = (int)site_db()->lastInsertId();
$A = auth_create('wpa' . $tag, 'Test-Passwort-123!', $role, 'Anna');
$B = auth_create('wpb' . $tag, 'Test-Passwort-123!', $role, 'Ben');
$C = auth_create('wpc' . $tag, 'Test-Passwort-123!', $role, 'Cleo');

// ---------- Tabellen ----------
$tables = db_tables($db);
t(!array_diff(['watch_pairs', 'watch_devices', 'watch_rate', 'pet_backup', 'pets'], $tables), 'Tabellen angelegt (' . $engine . ')');
t(!array_diff(['poll_hash', 'code_hash', 'name', 'expires', 'user_id', 'last_poll'], db_columns($db, 'watch_pairs')) && !array_diff(['token_hash', 'scope', 'expires', 'last_used'], db_columns($db, 'watch_devices')), 'Spalten: nur Hashes für Code/poll_id/Token');

// ---------- Abgleich: gemeinsame Testfälle (PHP = JS = Java) ----------
$fx = json_decode((string)file_get_contents(__DIR__ . '/fixtures/watchpet_merge.json'), true);
t(is_array($fx) && count($fx['merge']) >= 12 && count($fx['shift']) === 2, 'Testfälle geladen');
foreach ($fx['merge'] as $c) {
    $m = wp_merge($c['a'], $c['b']);
    $conf = array_map(fn($x) => ['id' => $x['id'], 'side' => $x['side'], 'name' => $x['slot']['name'] ?? ''], $m['conflicts']);
    t(canon($m['state']) === canon($c['state']) && canon($conf) === canon($c['conflicts']), 'Merge (PHP): ' . $c['name']);
}
foreach ($fx['shift'] as $c) t(canon(wp_shift($c['in'], $c['delta'])) === canon($c['out']), 'Uhrzeit-Versatz (PHP): ' . $c['delta'] . ' ms');
$byName = []; foreach ($fx['merge'] as $c) $byName[$c['name']] = $c;
// Lesbare Einzelprüfungen der Regel
$g = $byName['B neuer gewinnt (abgeglichen, kein Konflikt)']; t($g['state']['slots']['s1']['name'] === 'Neu' && !$g['conflicts'], 'Regel: neuer gewinnt, ohne Sicherung');
$g = $byName['A neuer gewinnt (B nur veraltet)']; t($g['state']['slots']['s1']['name'] === 'Server' && !$g['conflicts'], 'Regel: älterer, unveränderter Stand verliert ohne Sicherung');
$g = $byName['Konflikt: B gewinnt, A hatte eigene Änderung']; t($g['conflicts'] === [['id' => 's1', 'side' => 'a', 'name' => 'Web']], 'Regel: überschriebener eigener Stand wird gesichert');
$g = $byName['Konflikt: A gewinnt, B hatte eigene Änderung']; t($g['state']['slots']['s1']['name'] === 'Web' && $g['conflicts'][0]['side'] === 'b', 'Regel: verlorene Uhr-Änderung wird gesichert');
$g = $byName['Slots nur auf einer Seite werden übernommen']; t(array_keys($g['state']['slots']) === ['a1', 'b1'] && $g['state']['active'] === 'b1', 'Regel: Slots nur einer Seite übernommen, active vom neueren Stand');
$g = $byName['ohne upd: savedAt des Stands zählt']; t($g['state']['slots']['s1']['name'] === 'B', 'Regel: ohne upd gilt savedAt');
$g = $byName['Grabstein löscht, spätere Änderung überlebt']; t(array_keys($g['state']['slots']) === ['s2'], 'Regel: gelöschte Slots bleiben gelöscht, später geänderte bleiben');
$g = $byName['mehr als 6: neueste bleiben, Rest gesichert']; t(count($g['state']['slots']) === 6 && count($g['conflicts']) === 2, 'Regel: höchstens 6 Slots, der Rest wird gesichert');
$g = $byName['unbekannte Felder bleiben erhalten']; t(($g['state']['foo'] ?? '') === 'neu' && ($g['state']['bar'] ?? null) === [1, 2] && $g['state']['slots']['s1']['shop']['hat'] === 'bow', 'Regel: unbekannte Felder bleiben erhalten');
// JS (assets/js/fluffo-merge.js) mit denselben Fällen
if (trim((string)shell_exec('command -v node')) !== '') {
    $js = 'const M=require(' . json_encode($root . '/assets/js/fluffo-merge.js') . ');const fx=require(' . json_encode(__DIR__ . '/fixtures/watchpet_merge.json') . ');'
        . 'const canon=v=>Array.isArray(v)?(v.length?v.map(canon):"{}"):v&&typeof v==="object"?(Object.keys(v).length?Object.fromEntries(Object.keys(v).sort().map(k=>[k,canon(v[k])])):"{}"):typeof v==="number"?Math.round(v*1e6)/1e6:v;'
        . 'const eq=(a,b)=>JSON.stringify(canon(a))===JSON.stringify(canon(b));let bad=[];'
        . 'fx.merge.forEach(c=>{const m=M.merge(c.a,c.b);const cf=m.conflicts.map(x=>({id:x.id,side:x.side,name:(x.slot&&x.slot.name)||""}));if(!eq(m.state,c.state)||!eq(cf,c.conflicts))bad.push(c.name);});'
        . 'fx.shift.forEach(c=>{if(!eq(M.shift(c.in,c.delta),c.out))bad.push("shift "+c.delta);});'
        . 'const before=JSON.stringify(fx.merge[0].a);M.merge(fx.merge[0].a,fx.merge[0].b);if(JSON.stringify(fx.merge[0].a)!==before)bad.push("Eingabe verändert");'
        . 'console.log(bad.length?"BAD "+bad.join(" | "):"OK "+fx.merge.length);';
    $o = trim((string)shell_exec('node -e ' . escapeshellarg($js) . ' 2>&1'));
    t($o === 'OK ' . count($fx['merge']), 'Merge (JS, fluffo-merge.js) = PHP für alle Fälle: ' . $o);
    $o = (string)shell_exec('cd ' . escapeshellarg($root) . ' && TZ=UTC node tools/tests/fluffo_rules.js 2>&1');
    t(str_contains($o, '✔') && !str_contains($o, 'FAIL'), 'Spielregeln (Web-Spiel furhub-tama.js) = feste Testfälle für die Uhr (fixtures/fluffo_rules.json)');
} else echo "     (node fehlt – JS-Vergleich übersprungen)\n";
$tama = (string)file_get_contents($root . '/assets/js/furhub-tama.js');
t(str_contains($tama, 'FM.merge(srv, W)') && str_contains($tama, 'if (mark !== false && s) s.upd = W.savedAt') && str_contains($tama, "(W.del = W.del || {})[del.dataset.slotDel] = Date.now()"), 'Web-Spiel: Abgleich über FluffoMerge, upd bei Änderung, Grabstein beim Löschen');
t(str_contains((string)file_get_contents($root . '/games/fluffogotchi/fluffo-game.js'), 's.upd = W.savedAt'), 'Offline-Spiel (games/fluffogotchi) neu gebaut');

// ---------- Anmeldung (ohne HTTP, wp_handle) ----------
$now0 = time(); $GLOBALS['__wp_now'] = $now0;
$h = fn(string $api, array $body = [], string $tok = '', string $ip = '198.51.100.7', string $m = 'POST') => wp_handle(['api' => $api, 'method' => $m, 'ip' => $ip, 'token' => $tok, 'body' => $body ? json_encode($body) : '']);
[$c, $r] = $h('watch_pair_start', ['name' => 'Galaxy Watch <b>6</b>']);
t($c === 200 && preg_match('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{8}$/', $r['code']) && preg_match('/^[A-Za-z0-9_-]{43}$/', $r['poll_id']) && $r['expires'] === $now0 + 600 && is_int($r['now']), 'Start: Code (8 Zeichen, ohne 0/O/1/I), poll_id 32 Byte, 10 Minuten, Server-Zeit');
$code = $r['code']; $poll = $r['poll_id'];
t((int)$q1('SELECT COUNT(*) FROM watch_pairs WHERE code_hash = ? OR poll_hash = ? OR code_hash = ? OR poll_hash = ?', [$code, $poll, wp_hash('code', $code), wp_hash('poll', $poll)]) === 1
    && (string)$q1('SELECT name FROM watch_pairs WHERE poll_hash = ?', [wp_hash('poll', $poll)]) === 'Galaxy Watch  b 6 /b', 'nur Hashes gespeichert, Gerätename bereinigt');
[$c, $r] = $h('watch_pair_poll', ['poll_id' => $poll]);
t($c === 200 && $r['status'] === 'wait', 'Poll vor Bestätigung: warten');
[$c] = $h('watch_pair_poll', ['poll_id' => $poll]);
t($c === 429, 'Poll schneller als alle 3 s → 429');
t(throws(fn() => wp_pair_lookup($B, 'ZZZZ-ZZZZ'), '/unbekannt oder abgelaufen/'), 'falscher Code abgelehnt');
t(wp_pair_lookup($A, strtolower(substr($code, 0, 4)) . ' - ' . strtolower(substr($code, 4)))['name'] === 'Galaxy Watch  b 6 /b', 'Code-Eingabe: Kleinbuchstaben/Bindestrich egal, Gerätename sichtbar');
$info = wp_pair_confirm(user_load($A), $code);
t($info['name'] !== '' && (int)$q1('SELECT user_id FROM watch_pairs WHERE poll_hash = ?', [wp_hash('poll', $poll)]) === $A, 'bestätigt → an Konto A gebunden');
t(throws(fn() => wp_pair_confirm(user_load($B), $code), '/unbekannt oder abgelaufen/'), 'Code einmalig: zweite Bestätigung (anderes Konto) abgelehnt');
$GLOBALS['__wp_now'] = $now0 + 4;
[$c, $r] = $h('watch_pair_poll', ['poll_id' => $poll]);
$tokA = (string)($r['token'] ?? '');
t($c === 200 && $r['status'] === 'ok' && preg_match('/^gnp_[A-Za-z0-9_-]{43}$/', $tokA) && $r['user'] === 'Anna', 'Poll nach Bestätigung: Token einmalig (gnp_ + 32 Byte base64url)');
$GLOBALS['__wp_now'] = $now0 + 8;
[$c] = $h('watch_pair_poll', ['poll_id' => $poll]);
t($c === 404, 'Token nur einmal: zweiter Poll → 404');
$dev = $db->query('SELECT * FROM watch_devices WHERE user_id = ' . $A)->fetch(PDO::FETCH_ASSOC);
t($dev && $dev['token_hash'] === hash('sha256', $tokA) && $dev['scope'] === 'pet' && (int)$dev['expires'] === $now0 + 4 + 180 * 86400, 'Gerät: SHA-256 des Tokens, scope pet, 180 Tage');
// Klartext nirgends
$dump = json_encode([$db->query('SELECT * FROM watch_devices')->fetchAll(PDO::FETCH_ASSOC), $db->query('SELECT * FROM watch_pairs')->fetchAll(PDO::FETCH_ASSOC), $db->query('SELECT * FROM pets')->fetchAll(PDO::FETCH_ASSOC)]);
t(!str_contains($dump, $tokA) && !str_contains($dump, substr($tokA, 4)) && !str_contains($dump, $code) && !str_contains($dump, $poll), 'Token, Code und poll_id nie im Klartext in der Datenbank');
// Ablauf
[, $r2] = $h('watch_pair_start', ['name' => 'Alte Uhr'], '', '198.51.100.8');
$GLOBALS['__wp_now'] = $now0 + 700;
t(throws(fn() => wp_pair_lookup($A, $r2['code']), '/abgelaufen/'), 'Code nach 10 Minuten ungültig');
[$c] = $h('watch_pair_poll', ['poll_id' => $r2['poll_id']], '', '198.51.100.8');
t($c === 410, 'Poll nach Ablauf → 410');
[$c] = $h('watch_pair_poll', ['poll_id' => 'kurz']);
t($c === 400, 'ungültige poll_id → 400');
// Ratenlimit Start: 5 je 10 Minuten und IP
$codes = []; for ($i = 0; $i < 5; $i++) { [$c, $r] = $h('watch_pair_start', ['name' => 'U' . $i], '', '203.0.113.99'); $codes[] = $c; }
[$c6] = $h('watch_pair_start', [], '', '203.0.113.99');
[$cOther] = $h('watch_pair_start', [], '', '203.0.113.100');
t($codes === [200, 200, 200, 200, 200] && $c6 === 429 && $cOther === 200, 'Start: 5 je 10 min und IP, danach 429 (andere IP unberührt)');
// Ratenlimit Code-Eingabe: 10 Fehlversuche je Stunde und Konto
for ($i = 0; $i < 10; $i++) { try { wp_pair_lookup($C, 'AAAA-AAA' . $i); } catch (Throwable $e) { /* erwartet */ } }
[, $rc] = $h('watch_pair_start', ['name' => 'Cleos Uhr'], '', '203.0.113.101');
t(throws(fn() => wp_pair_lookup($C, $rc['code']), '/Zu viele falsche Codes/'), 'Code-Eingabe: nach 10 Fehlversuchen/Stunde gesperrt – auch mit richtigem Code');
$GLOBALS['__wp_now'] = $now0 + 700 + 3600;
[, $rc] = $h('watch_pair_start', ['name' => 'Cleos Uhr'], '', '203.0.113.102');
t(wp_pair_lookup($C, $rc['code'])['name'] === 'Cleos Uhr', 'nach einer Stunde wieder möglich (Fenster)');
$GLOBALS['__wp_now'] = $now0 + 30;

// ---------- Token nur für Haustier-Endpunkte ----------
[$c, $r] = $h('watch_pet', [], $tokA, '198.51.100.7', 'GET');
t($c === 200 && $r['state'] === null && is_int($r['now']), 'watch_pet mit Token: leerer Stand + Server-Zeit');
[$c, $r] = $h('watch_pet', [], 'gnp_' . str_repeat('A', 43), '198.51.100.7', 'GET');
t($c === 401, 'falsches Token → 401');
[$c] = $h('watch_pet', [], 'gnx_' . str_repeat('a', 40), '198.51.100.7', 'GET');
t($c === 401, 'VRC-Nexus-Client-Token gilt hier nicht → 401');
[$c] = $h('watch_pet_save', ['state' => ['v' => 3, 'slots' => []]], '', '198.51.100.7');
t($c === 401, 'ohne Token → 401');
[$c] = $h('watch_pet_save', [], $tokA, '198.51.100.7', 'GET');
t($c === 405, 'Speichern nur per POST');
[$c] = $h('watch_irgendwas', [], $tokA);
t($c === 404, 'unbekannte watch_-Aktion → 404');
require_once $root . '/inc/modules/nexus_client.php';
t(nc_auth($tokA) === null, 'Uhr-Token öffnet die VRC-Nexus-Client-Schnittstelle nicht (nc_auth)');

// ---------- Abgleich über die Schnittstelle ----------
$t0 = $now0 * 1000;
$slot = fn(string $name, int $upd, array $x = []) => array_merge(['name' => $name, 'food' => 50.5, 'fun' => 40, 'level' => 1, 'xp' => 0, 'coins' => 20, 'upd' => $upd, 'images' => ['happy' => 'data:image/png;base64,AAAA']], $x);
$w1 = ['v' => 3, 'active' => 's1', 'savedAt' => $t0, 'slots' => ['s1' => $slot('Flausch', $t0), 's2' => $slot('Zweiter', $t0 - 5000)], 'x_unknown' => ['keep' => true]];
[$c, $r] = $h('watch_pet_save', ['state' => $w1], $tokA);
$st = $r['state'] ?? null;
t($c === 200 && is_object($st) && $st->slots->s1->name === 'Flausch' && $st->slots->s1->upd === $t0 && $st->slots->s1->bas === $t0, 'Speichern: Stand übernommen, upd = bas („so ist der Server-Stand“)');
t(empty((array)$st->slots->s1->images) && is_object($st->slots->s1->images) && $st->x_unknown->keep === true, 'data:-Bilder entfernt (Objekt bleibt Objekt), unbekannte Felder bleiben');
// Web ändert s1 (neuer), Uhr schickt älteren s1 mit eigener Änderung (bas alt) → Server behält Web, sichert Uhr-Stand
$web = wp_stored($A); $web['slots']['s1']['name'] = 'Web-Name'; $web['slots']['s1']['upd'] = $t0 + 20000; $web['savedAt'] = $t0 + 20000;
wp_sync($A, $web, 'Browser');
[$c, $r] = $h('watch_pet_save', ['state' => ['v' => 3, 'active' => 's1', 'savedAt' => $t0 + 10000, 'slots' => ['s1' => $slot('Uhr-Name', $t0 + 10000, ['bas' => $t0])]]], $tokA);
$bk = wp_backups($A);
t($c === 200 && $r['state']->slots->s1->name === 'Web-Name' && isset($r['state']->slots->s2), 'nicht blind überschrieben: neuerer Web-Stand bleibt, nur auf dem Server vorhandener Slot bleibt');
t(count($bk) === 1 && $bk[0]['slot'] === 's1' && $bk[0]['name'] === 'Uhr-Name' && str_contains($bk[0]['why'], 'Uhr'), 'Konflikt: verlorener Uhr-Stand als Sicherung (pet_backup)');
// Uhr gewinnt mit neuerem Stand, Server-Stand enthielt eigene Änderung (bas alt) → Server-Stand gesichert
[$c, $r] = $h('watch_pet_save', ['state' => ['v' => 3, 'active' => 's2', 'savedAt' => $t0 + 30000, 'slots' => ['s1' => $slot('Uhr-Neu', $t0 + 30000, ['bas' => $t0])]]], $tokA);
$bk = wp_backups($A);
t($r['state']->slots->s1->name === 'Uhr-Neu' && $r['state']->active === 's2', 'neuerer Uhr-Stand gewinnt; active vom neueren Stand');
t(count($bk) === 1 && $bk[0]['name'] === 'Web-Name' && str_contains($bk[0]['why'], 'Server-Stand'), 'Konflikt: überschriebener Web-Stand gesichert (eine Kopie je Slot)');
// normaler Abgleich ohne Konflikt: keine neue Sicherung
$before = (int)$q1('SELECT saved FROM pet_backup WHERE user_id = ? AND slot = ?', [$A, 's1']);
$GLOBALS['__wp_now'] = $now0 + 40;
[$c, $r] = $h('watch_pet_save', ['state' => ['v' => 3, 'active' => 's1', 'savedAt' => $t0 + 40000, 'slots' => ['s1' => $slot('Uhr-Weiter', $t0 + 40000, ['bas' => $t0 + 30000])]]], $tokA);
t($r['state']->slots->s1->name === 'Uhr-Weiter' && (int)$q1('SELECT saved FROM pet_backup WHERE user_id = ? AND slot = ?', [$A, 's1']) === $before, 'Vorspulen ohne Konflikt: keine neue Sicherung');
// Uhrzeit aus der Zukunft wird begrenzt
[, $r] = $h('watch_pet_save', ['state' => ['v' => 3, 'active' => 's1', 'savedAt' => $t0 + 999999999, 'slots' => ['s3' => $slot('Zukunft', $t0 + 999999999)]]], $tokA);
t($r['state']->slots->s3->upd <= wp_now_ms() + 1 && $r['state']->savedAt <= wp_now_ms() + 1, 'Zeitstempel weit in der Zukunft (falsche Uhrzeit) → auf Server-Zeit gezogen');
// Verschiebung (Uhr geht 2 h nach): wp_shift macht daraus Server-Zeit
$late = wp_shift(['v' => 3, 'savedAt' => $t0 - 7200000, 'slots' => ['s1' => ['name' => 'x', 'upd' => $t0 - 7200000, 'level' => 3]]], 7200000);
t($late['slots']['s1']['upd'] === $t0 && $late['savedAt'] === $t0 && $late['slots']['s1']['level'] === 3, 'Uhrzeit-Versatz: Zeitfelder verschoben, Spielwerte nicht');
// Grenzen und Format
$big = ['v' => 3, 'slots' => ['s1' => ['name' => 'Gross', 'log' => array_fill(0, 3000, [1, str_repeat('x', 100)])]]];
[$c, $r] = $h('watch_pet_save', ['state' => $big], $tokA);
t($c === 413 || ($c === 400 && str_contains($r['error'], 'Zu viele')), 'Größenlimit 256 KB: ' . $c);
[$c] = wp_handle(['api' => 'watch_pet_save', 'method' => 'POST', 'ip' => '198.51.100.7', 'token' => $tokA, 'body' => '{"state": {"v":3, "slots": {"s1": {"name": "a"}}']);
t($c === 400, 'kaputtes JSON → 400');
[$c] = $h('watch_pet_save', ['state' => ['v' => 3, 'slots' => array_fill_keys(['a', 'b', 'c', 'd', 'e', 'f', 'g'], ['name' => 'x'])]], $tokA);
t($c === 400, 'mehr als 6 Slots → 400');
[$c] = $h('watch_pet_save', ['state' => ['v' => 3, 'slots' => ['../x' => ['name' => 'x']]]], $tokA);
t($c === 400, 'ungültige Slot-Kennung → 400');
[$c] = $h('watch_pet_save', ['state' => ['v' => 3, 'slots' => ['s1' => ['name' => 'x', 'upd' => 'morgen']]]], $tokA);
t($c === 400, 'upd keine Zahl → 400');
[$c] = $h('watch_pet_save', ['state' => [1, 2, 3]], $tokA);
t($c === 400, 'Liste statt Spielstand → 400');
[$c] = $h('watch_pet_save', ['nichts' => 1], $tokA);
t($c === 400, 'ohne state → 400');
// Wiederherstellen (Webseite)
$cur = wp_stored($A)['slots']['s1']['name'];
$res = wp_restore($A, 's1');
t($res['slots']['s1']['name'] === 'Web-Name' && wp_backups($A)[0]['name'] === $cur && wp_backups($A)[0]['why'] === 'vor Wiederherstellen', 'Älteren Stand wiederherstellen: zurück, aktueller Stand selbst gesichert');
t(throws(fn() => wp_restore($A, 'gibtsnicht'), '/Keine Sicherung/'), 'ohne Sicherung nichts wiederherzustellen');
t(wp_backups($B) === [], 'Sicherungen nur je Konto');

// ---------- Konto, Panik, Wartung ----------
$s = &setting_cache();
set_setting('discord_nsfw_off', '1'); $s['discord_nsfw_off'] = '1';
[$c, $r] = $h('watch_pet', [], $tokA, '198.51.100.7', 'GET');
[$cs] = $h('watch_pair_start', [], '', '198.51.100.50');
[$cp] = $h('watch_pair_poll', ['poll_id' => str_repeat('A', 43)], '', '198.51.100.50');
t($c === 503 && $cs === 503 && $cp === 503, 'Panik-Schalter: Token abgelehnt (503), keine neuen Anmeldungen/Tokens');
set_setting('discord_nsfw_off', '0'); $s['discord_nsfw_off'] = '0';
set_setting('maintenance', '1'); $s['maintenance'] = '1';
[$c] = $h('watch_pet', [], $tokA, '198.51.100.7', 'GET');
t($c === 503, 'Wartungsmodus: Token abgelehnt (503)');
set_setting('maintenance', '0'); $s['maintenance'] = '0';
site_db()->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]);
[$c] = $h('watch_pet', [], $tokA, '198.51.100.7', 'GET');
t($c === 403, 'deaktiviertes Konto → 403');
site_db()->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);
$bn = time();
site_db()->prepare('INSERT INTO bans (user_id, label, category, reason, note, kind, start_at, end_at, perm_since, state, created_by, created_name, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$A, 'Test', 'other', 'Test', '', 'temp', $bn, $bn + 3600, 0, 'active', 0, 'Test', $bn, $bn]);
$banId = (int)site_db()->lastInsertId();
site_db()->prepare('INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, ?, ?, ?)')->execute([$banId, 'user', (string)$A, $bn]);
[$c] = $h('watch_pet', [], $tokA, '198.51.100.7', 'GET');
t($c === 403, 'gesperrtes Konto (Bann) → 403');
site_db()->prepare("UPDATE bans SET state = 'ended' WHERE id = ?")->execute([$banId]);
[$c] = $h('watch_pet', [], $tokA, '198.51.100.7', 'GET');
t($c === 200, 'nach Bann-Ende wieder erlaubt');
// rollierender Ablauf
$GLOBALS['__wp_now'] = $now0 + 86400;
$h('watch_pet', [], $tokA, '198.51.100.7', 'GET');
t((int)$q1('SELECT expires FROM watch_devices WHERE user_id = ?', [$A]) === $now0 + 86400 + 180 * 86400, 'Ablauf rollierend: 180 Tage ab letzter Benutzung');
$GLOBALS['__wp_now'] = $now0 + 86400 + 181 * 86400;
[$c] = $h('watch_pet', [], $tokA, '198.51.100.7', 'GET');
t($c === 401 && (int)$q1('SELECT COUNT(*) FROM watch_devices WHERE user_id = ?', [$A]) === 0, 'nach 180 Tagen ohne Benutzung abgelaufen und gelöscht');
$GLOBALS['__wp_now'] = $now0 + 60;
// Fehlversuche je IP
for ($i = 0; $i < 30; $i++) $h('watch_pet', [], 'gnp_' . str_repeat('B', 43), '192.0.2.200', 'GET');
[$c] = $h('watch_pet', [], 'gnp_' . str_repeat('B', 43), '192.0.2.200', 'GET');
t($c === 429, 'falsche Tokens: 30 je 10 min und IP, danach 429');

// ---------- neue Uhr für HTTP-Teil + Trennen ----------
$pair = function (int $uid, string $ip) use ($h) {
    [, $r] = $h('watch_pair_start', ['name' => 'HTTP-Uhr'], '', $ip);
    wp_pair_confirm(user_load($uid), $r['code']);
    $GLOBALS['__wp_now'] += 5;
    [, $p] = $h('watch_pair_poll', ['poll_id' => $r['poll_id']], '', $ip);
    return (string)$p['token'];
};
$tokB = $pair($B, '198.51.100.20');
t(count(wp_devices($B)) === 1 && wp_devices($B)[0]['name'] === 'HTTP-Uhr', 'Liste „Verbundene Uhren“');
$tokB2 = $pair($B, '198.51.100.21');
$id2 = wp_devices($B)[1]['id'];
t(wp_revoke($B, $id2) === 1 && $h('watch_pet', [], $tokB2, '198.51.100.21', 'GET')[0] === 401, 'Trennen (Webseite): Token sofort ungültig');
t(wp_revoke($A, (int)wp_devices($B)[0]['id']) === 0, 'Trennen nur eigene Uhren');
$pv = me_privacy($B);
t(count($pv['watches']) === 1, 'me.php Datenschutz-Übersicht zählt Uhren mit');
$tokB3 = $pair($B, '198.51.100.22');
[$c] = $h('watch_unpair', [], $tokB3, '198.51.100.22');
t($c === 200 && $h('watch_pet', [], $tokB3, '198.51.100.22', 'GET')[0] === 401, 'Trennen auf der Uhr (watch_unpair) löscht das Token');
// ---------- Sicherungen: Obergrenze, Ratenlimit Speichern ----------
$Dx = auth_create('wpd' . $tag, 'Test-Passwort-123!', $role, 'Dora');
$tm = $t0 + 100000;
for ($i = 0; $i < 30; $i++) {   // 30 Speicherungen mit wechselnden Slot-IDs: je 6 neue, neuere Slots → die alten fliegen über die 6er-Grenze in die Sicherung
    $GLOBALS['__wp_now'] = $now0 + 90000 + $i;
    $sl = []; for ($k = 0; $k < 6; $k++) $sl['r' . $i . 'x' . $k] = ['name' => 'R' . $i . '-' . $k, 'upd' => $tm + $i * 1000 + $k];
    wp_sync($Dx, ['v' => 3, 'active' => 'r' . $i . 'x0', 'savedAt' => $tm + $i * 1000 + 10, 'slots' => $sl], 'Test');
}
$nb = (int)$q1('SELECT COUNT(*) FROM pet_backup WHERE user_id = ?', [$Dx]);
t($nb === WP_MAX_BACKUPS && wp_backup_count($Dx) === $nb, 'Sicherungen: nach 30 Speicherungen mit wechselnden Slot-IDs höchstens ' . WP_MAX_BACKUPS . ' Zeilen (' . $nb . ')');
t(str_starts_with((string)$q1('SELECT slot FROM pet_backup WHERE user_id = ? ORDER BY saved DESC LIMIT 1', [$Dx]), 'r28') && !(int)$q1("SELECT COUNT(*) FROM pet_backup WHERE user_id = ? AND slot LIKE 'r1x%'", [$Dx]), 'Sicherungen: die neuesten bleiben, die ältesten sind gelöscht');
$tokD = $pair($Dx, '198.51.100.30');
for ($i = 0; $i < WP_RATE_SAVE[0]; $i++) wp_save_allowed($Dx);
[$c, $r] = $h('watch_pet_save', ['state' => ['v' => 3, 'slots' => ['z1' => ['name' => 'Z', 'upd' => $tm]]]], $tokD, '198.51.100.30');
t($c === 429, 'Speichern: Ratenlimit je Konto (' . WP_RATE_SAVE[0] . ' je 10 min) → 429');
$fsrc = (string)file_get_contents($root . '/furhub.php');
t(str_contains($fsrc, "if (!wp_save_allowed((int)\$me['id'])) throw") && str_contains($fsrc, 'wp_backup_count((int)$me') && !str_contains($fsrc, 'count(wp_backups('), 'Web pet_save: gleiches Ratenlimit, Anzahl per COUNT(*)');

// ---------- Prototyp-Namen ----------
[$c] = $h('watch_pet_save', ['state' => ['v' => 3, 'slots' => ['__proto__' => ['name' => 'x']]]], $tokB, '198.51.100.20');
[$c2] = $h('watch_pet_save', ['state' => ['v' => 3, 'slots' => ['s1' => ['name' => 'x']], 'del' => ['constructor' => 5]]], $tokB, '198.51.100.20');
t($c === 400 && $c2 === 400 && !wp_id_ok('prototype') && wp_id_ok('s1'), 'Slot-IDs __proto__/constructor/prototype abgelehnt');

// ---------- Konto deaktiviert, gebannt, gelöscht: Uhren weg ----------
$E = auth_create('wpe' . $tag, 'Test-Passwort-123!', $role, 'Emil');
$tokE = $pair($E, '198.51.100.40');
wp_sync($E, ['v' => 3, 'active' => 'e1', 'savedAt' => $tm, 'slots' => ['e1' => ['name' => 'Emils', 'upd' => $tm]]], 'Test');
wp_backup($E, 'e0', ['name' => 'alt'], 'Test');
t(wp_revoke_user($E) === 1 && $h('watch_pet', [], $tokE, '198.51.100.40', 'GET')[0] === 401 && wp_stored($E) !== null, 'Deaktivieren/Bann (wp_revoke_user): Uhr-Token sofort weg, Haustier bleibt');
$tokE = $pair($E, '198.51.100.41');
require_once $root . '/inc/modules/bans.php';
$bE = time();
site_db()->prepare('INSERT INTO bans (user_id, label, category, reason, note, kind, start_at, end_at, perm_since, state, created_by, created_name, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$E, 'Test', 'other', 'Test', '', 'temp', $bE, $bE + 3600, 0, 'active', 0, 'Test', $bE, $bE]);
$banE = (int)site_db()->lastInsertId();
try { ban_apply_link(ban_get($banE), ['id' => 0, 'kind' => 'user', 'value' => (string)$E, 'prev' => '']); } catch (Throwable $e) { echo "     (ban_apply_link: " . $e->getMessage() . ")\n"; }
t((int)$q1('SELECT COUNT(*) FROM watch_devices WHERE user_id = ?', [$E]) === 0, 'Bann (ban_apply_link): Uhr-Tokens widerrufen');
site_db()->prepare("UPDATE bans SET state = 'ended' WHERE id = ?")->execute([$banE]);
site_db()->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$E]);
$tokE = $pair($E, '198.51.100.42');
me_delete(user_load($E), 'wpe' . $tag, 'Test-Passwort-123!');
t((int)$q1('SELECT COUNT(*) FROM watch_devices WHERE user_id = ?', [$E]) === 0 && (int)$q1('SELECT COUNT(*) FROM pets WHERE user_id = ?', [$E]) === 0 && (int)$q1('SELECT COUNT(*) FROM pet_backup WHERE user_id = ?', [$E]) === 0, 'Konto löschen (me_delete): Uhren, Haustier-Stand und Sicherungen weg');
$asrc = (string)file_get_contents($root . '/admin.php');
t(substr_count($asrc, 'wp_revoke_user($uid)') === 2 && substr_count($asrc, 'konto_loeschen($u)') === 2 && str_contains((string)file_get_contents($root . '/inc/modules/konto_loeschen.php'), "'wp_delete_user'") && substr_count($asrc, 'vrc_nexus_revoke_gn($uid)') === 2, 'admin.php: Deaktivieren (2×) widerruft Uhren, Löschen (2×) löscht Uhren + Haustier');
t(str_contains((string)file_get_contents($root . '/inc/modules/bans.php'), 'wp_revoke_user($uid)'), 'bans.php: Bann widerruft Uhren');
t(str_contains((string)file_get_contents($root . '/inc/modules/webapi.php'), 'wp_revoke_user($id)'), 'webapi.php: Sperren über die App widerruft Uhren');
t(str_contains($asrc, "wp_revoke((int)\$me['id'], max(1, (int)(\$_POST['id'] ?? 0)))"), 'Trennen in Mein Konto: nie „alle“ über id 0');
t(wp_ip_coarse('203.0.113.77') === '203.0.113.0/24' && wp_ip_coarse('2001:db8:abcd:12::1') === '2001:db8:abcd::/48' && wp_ip_coarse('x') === 'unbekannt', 'Herkunft grob: IPv4 /24, IPv6 /48');
unset($GLOBALS['__wp_now']);

// ---------- HTTP (Mock-Server) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["furhub.php", "admin.php", "me.php", "client.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true): array {
    global $port;
    if ($post !== null && $csrf && is_array($post)) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (int $u) use ($tmp) { $jar = $tmp . '/jar_' . $u; req('/__testlogin/' . $u, $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
$J = ['Content-Type: application/json'];
try {
    // Uhr: Start/Poll per HTTP ohne Cookies/Origin
    $r = req('/furhub.php?api=watch_pair_start', '', json_encode(['name' => 'Pixel Watch']), $J);
    $j = json_decode($r['body'], true);
    t($r['code'] === 200 && isset($j['code'], $j['poll_id'], $j['now']) && !preg_match('/^Set-Cookie:/mi', $r['head']), 'HTTP: watch_pair_start ohne Sitzung/Cookie');
    $r = req('/furhub.php?api=watch_pair_poll', '', json_encode(['poll_id' => $j['poll_id']]), $J);
    t($r['code'] === 200 && json_decode($r['body'], true)['status'] === 'wait', 'HTTP: watch_pair_poll wartet');
    // Konto-Seite: Karte „⌚ Uhr verbinden“ in Mein Konto
    $jb = $login($B);
    $r = req('/admin.php?tab=account&k=verknuepfungen', $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'id="uhr"') && preg_match('#<img class="gn-pi" src="assets/img/pages/uhr\.svg[^>]*> Uhr verbinden#', $r['body']), 'Mein Konto → Verknüpfungen: Karte „Uhr verbinden“');
    $rg = req('/admin.php?tab=account&k=geraete', $jb);
    t($rg['code'] === 200 && str_contains($rg['body'], 'HTTP-Uhr') && str_contains($rg['body'], 'watch_revoke') && !str_contains($rg['body'], 'id="uhr"'), 'Mein Konto → Geräte & Aktivität: verbundene Uhr in „Meine Geräte“ mit Trennen');
    $r = req('/admin.php', $jb, ['tab' => 'account', 'action' => 'watch_check', 'code' => $j['code']], [], false);
    t($r['code'] === 403 || !str_contains($r['head'] . $r['body'], 'gefunden'), 'Code prüfen ohne CSRF-Token abgelehnt');
    $r = req('/admin.php', $jb, ['tab' => 'account', 'action' => 'watch_check', 'code' => $j['code']], $same);
    t(in_array($r['code'], [302, 303], true) && str_contains(urldecode($r['head']), 'Pixel Watch'), 'Code prüfen (CSRF): Gerätename „Pixel Watch“ sichtbar');
    $r = req('/admin.php?tab=account&k=verknuepfungen', $jb);
    t(str_contains($r['body'], 'Diese Uhr verbinden') && str_contains($r['body'], 'Pixel Watch'), 'Bestätigen-Knopf mit Gerätename');
    t(str_contains($r['body'], 'Gib nur Codes ein, die deine eigene Uhr gerade anzeigt.') && str_contains($r['body'], '127.0.0.0/24') && str_contains($r['body'], 'Angefordert'), 'Bestätigung zeigt Startzeit, grobe Herkunft (/24) und Warnsatz');
    $r = req('/admin.php', $jb, ['tab' => 'account', 'action' => 'watch_confirm'], [], false);
    t((int)$q1('SELECT user_id FROM watch_pairs WHERE code_hash = ?', [wp_hash('code', $j['code'])]) === 0, 'Bestätigen ohne CSRF-Token: nichts verbunden');
    $r = req('/admin.php', $jb, ['tab' => 'account', 'action' => 'watch_confirm'], $same);
    t(str_contains(urldecode($r['head']), 'ist verbunden') && (int)$q1('SELECT user_id FROM watch_pairs WHERE code_hash = ?', [wp_hash('code', $j['code'])]) === $B, 'Bestätigen (CSRF): Uhr an Konto gebunden');
    sleep(WP_POLL_MIN);
    $r = req('/furhub.php?api=watch_pair_poll', '', json_encode(['poll_id' => $j['poll_id']]), $J);
    $tokH = (string)(json_decode($r['body'], true)['token'] ?? '');
    t($r['code'] === 200 && str_starts_with($tokH, 'gnp_'), 'HTTP: Token abgeholt');
    // Token über Authorization: Bearer und den Ausweich-Kopf
    $r = req('/furhub.php?api=watch_pet', '', null, ['Authorization: Bearer ' . $tokH]);
    t($r['code'] === 200 && array_key_exists('state', json_decode($r['body'], true)), 'HTTP: watch_pet mit Authorization: Bearer');
    $r = req('/furhub.php?api=watch_pet', '', null, ['X-Watch-Token: ' . $tokH]);
    t($r['code'] === 200, 'HTTP: watch_pet mit X-Watch-Token (falls der Hoster Authorization filtert)');
    $r = req('/furhub.php?api=watch_pet_save', '', json_encode(['state' => ['v' => 3, 'active' => 'h1', 'savedAt' => (int)(microtime(true) * 1000), 'slots' => ['h1' => ['name' => 'HTTP', 'upd' => (int)(microtime(true) * 1000)]]]]), array_merge($J, ['Authorization: Bearer ' . $tokH]));
    t($r['code'] === 200 && isset(json_decode($r['body'], true)['state']['slots']['h1']), 'HTTP: watch_pet_save mit Token');
    // Token gilt nicht anderswo
    $r = req('/furhub.php?api=pet', '', null, ['Authorization: Bearer ' . $tokH]);
    t($r['code'] === 400 && str_contains($r['body'], 'angemeldet'), 'Token gilt nicht für furhub.php?api=pet (Web-Endpunkt braucht Sitzung)');
    $r = req('/furhub.php?api=pet_save', '', ['state' => '{}'], ['Authorization: Bearer ' . $tokH], false);
    t($r['code'] === 403 || $r['code'] === 400, 'Token gilt nicht für pet_save: ' . $r['code']);
    $r = req('/furhub.php?api=sona_save', '', ['data' => '{}'], ['Authorization: Bearer ' . $tokH, 'Origin: http://127.0.0.1:' . $port], false);
    t($r['code'] === 400 && str_contains($r['body'], 'angemeldet'), 'Token gilt nicht für andere Furry-Hub-Aktionen');
    $r = req('/client.php?a=hello', '', null, ['Authorization: Bearer ' . $tokH]);
    t($r['code'] === 401 || $r['code'] === 403, 'Token gilt nicht für client.php: ' . $r['code']);
    $r = req('/admin.php?tab=account', '', null, ['Authorization: Bearer ' . $tokH]);
    t(!str_contains($r['body'], 'id="uhr"'), 'Token ist keine Login-Sitzung (admin.php zeigt kein Konto)');
    // Web-Spiel: pet_save führt zusammen und gibt den Stand zurück
    $r = req('/furhub.php?api=pet_save', $jb, ['state' => json_encode(['v' => 3, 'active' => 'h1', 'savedAt' => 1000, 'slots' => ['h1' => ['name' => 'Alt-Web', 'upd' => 1000]]])], $same);
    $j2 = json_decode($r['body'], true);
    t($r['code'] === 200 && ($j2['pet']['state']['slots']['h1']['name'] ?? '') === 'HTTP', 'Web pet_save: älterer Browser-Stand überschreibt nicht blind, Antwort = Server-Stand');
    // me.php zeigt Uhren
    $r = req('/me.php?tab=privacy', $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'VRC Nexus &amp; Uhren') && str_contains($r['body'], 'nur Fluffogotchi'), 'me.php: Datenschutz-Übersicht zählt und listet Uhren');
    // Trennen über Mein Konto (CSRF)
    $wid = (int)wp_devices($B)[0]['id'];
    $r = req('/admin.php', $jb, ['tab' => 'account', 'action' => 'watch_revoke', 'id' => $wid], [], false);
    t(count(wp_devices($B)) === 2, 'Trennen ohne CSRF-Token abgelehnt');
    $r = req('/admin.php', $jb, ['tab' => 'account', 'action' => 'watch_revoke', 'id' => $wid], $same);
    t(count(wp_devices($B)) === 1 && str_contains(urldecode($r['head']), 'getrennt'), 'Trennen über Mein Konto (CSRF)');
    // Furry Hub: nur Hinweis-Link
    $r = req('/furhub.php', $jb);
    t(str_contains($r['body'], 'admin.php?tab=account#uhr') && str_contains($r['body'], 'fluffo-merge.js'), 'Furry Hub: Hinweis-Link auf Mein Konto, Abgleich-Skript geladen');
} finally {
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
}
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
