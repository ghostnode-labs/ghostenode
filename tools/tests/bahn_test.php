<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPlaner – Bahn: Migration 41 und Recht planer.use, Abruf (fester Host, User-Agent, keine Weiterleitung), Grenzen, Pause bei 429/5xx,
 * Zwischenspeicher ohne Personenbezug, Prüfen der Antworten, Reise-Format, Sommerzeit und Nachtfahrten, ICS, Signatur, Zentrale, Seite.
 * Transitous ist eine Attrappe (tools/tests/_bahn_fake.php, kein Netz).
 *   php tools/tests/bahn_test.php   ·   php tools/ci/my.php tools/tests/bahn_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnbahn-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
putenv('GN_SITE_URL=');
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/bahn.php';
require $root . '/inc/admin/bahn_tab.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once __DIR__ . '/_2fa.php';
require __DIR__ . '/_bahn_fake.php';
test_2fa_boot($tmp . '/data'); ob_start();
$log = $tmp . '/php.log'; ini_set('error_log', $log); ini_set('log_errors', '1');
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $d . '/' . $f; is_dir($p) && !is_link($p) ? rmrf($p) : @unlink($p); } @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'Fehler'; } }
$calls = fn() => count($GLOBALS['BAHN_FAKE']['log']);
$NOW = (new DateTimeImmutable('2026-12-25 15:00', new DateTimeZone('Europe/Berlin')))->getTimestamp();
$GLOBALS['__bahn_now'] = $NOW;
$GLOBALS['__bahn_mono'] = 1000.0;   // Zeitbudget je Seitenaufruf: steht im Test still
foreach (['GN_BAHN_URL', 'GN_BAHN_HINWEIS', 'GN_BAHN_HINWEIS_URL'] as $v) putenv($v . '=');

// ---- Migration und Rechte
$db = site_db();
t((int)$db->query('PRAGMA user_version')->fetchColumn() === SITE_SCHEMA_VERSION && SITE_SCHEMA_VERSION >= 41 && !array_diff(['bahn_cache', 'bahn_rate'], db_tables($db)), 'Migration 41 (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');
$seed = $db->query("SELECT r.name, r.kind FROM role_permissions p JOIN roles r ON r.id = p.role_id WHERE p.permission = 'planer.use'")->fetchAll(PDO::FETCH_ASSOC);
t(in_array('Mitglied', array_column($seed, 'name'), true) && !array_filter($seed, fn($r) => $r['kind'] !== 'normal'), 'planer.use: Mitglieder an, nur normale Rollen');
t(!in_array('planer.use', roles_guest_permissions(true), true) && isset(PERMISSIONS['planer.use'], ROLE_PERM_TITLES['planer.use'], PERMISSION_META['planer.use']) && in_array('planer.use', UPERM_PLAIN, true), 'Recht registriert, nie für Gäste, einzeln vergebbar');
t(in_array('bahn.php', PAGE_IGNORE, true), 'noch nicht im Menü');
$db->exec("DELETE FROM role_permissions WHERE permission = 'planer.use'");
site_planer_seed($db); site_planer_seed($db);
t((int)$db->query("SELECT COUNT(*) FROM role_permissions WHERE permission = 'planer.use'")->fetchColumn() >= 1, 'Seed wiederholbar');

$tag = bin2hex(random_bytes(3));
if (auth_owner_id() === 0) auth_create('bo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$mk = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
    return auth_create(strtolower($name) . $tag, 'Test-Passwort-123!', $r, $name);
};
$M = $mk('Mem', ['planer.use']); $M2 = $mk('Mzw', ['planer.use']); $X = $mk('Non', ['media.browse']); $A = $mk('Adm', ['admin.access', 'system.manage']);
$u = fn(int $id) => user_load($id);
t(bahn_may($u($M)) && !bahn_may($u($X)) && !bahn_may(null) && !bahn_may(['preview' => true] + $u($M)), 'nur eigenes Konto mit planer.use, nie Ansicht als Rolle');

// ---- ausgeliefert aus
t(!bahn_enabled() && err(fn() => bahn_halte($M, 'Köln Hbf')) !== '' && $calls() === 0, 'ohne Einstellung aus: kein Abruf');
set_setting('bahn_on', '1');

// ---- Kennung und Abruf
set_setting('site_url', '');
unset($_SERVER['HTTP_HOST']);
t(err(fn() => bahn_halte($M, 'Köln Hbf')) !== '' && $calls() === 0, 'ohne Webseiten-Adresse kein Abruf');
foreach (['mailto:x@example.org', 'https://a@example.org', 'kontakt@example.org', "https://example.org\nx", 'ftp://example.org'] as $bad) {
    set_setting('site_url', $bad);
    if (bahn_site_url() !== '') t(false, 'unbrauchbare Adresse abgelehnt: ' . $bad);
}
set_setting('site_url', 'https://example.org');
t(bahn_agent() === 'GhostPlaner-Bahn/' . BAHN_VERSION . ' (+https://example.org)' && !str_contains(bahn_agent(), '@'), 'User-Agent mit Name, Version, Webseite, ohne E-Mail');
$h = bahn_halte($M, 'Köln Hbf');
[$method, $url] = $GLOBALS['BAHN_FAKE']['log'][0];
t($calls() === 1 && $method === 'GET' && str_starts_with($url, 'https://api.transitous.org/api/v1/geocode?') && str_contains($url, 'type=STOP'), 'Haltestellensuche an den festen Host');
t(count($h) === 3 && $h[0]['name'] === 'Köln Hbf' && $h[0]['zone'] === 'Europe/Berlin' && $h[0]['id'] !== '' && $h[0]['art'] === array_slice(['Hochgeschwindigkeitszug', 'Fernzug', 'Fernbus', 'Nachtzug', 'Regionalzug', 'S-Bahn', 'Straßenbahn', 'Bus'], 0, 4), 'Treffer geprüft und übersetzt');
bahn_halte($M2, 'köln hbf');
t($calls() === 1, 'zweite Person, gleicher Begriff: aus dem Zwischenspeicher');
$row = $db->query('SELECT h, data, expires FROM bahn_cache')->fetch(PDO::FETCH_ASSOC);
t(preg_match('/^[0-9a-f]{64}$/', $row['h']) && (int)$row['expires'] === $NOW + BAHN_TTL['halte'] && !str_contains($row['data'], (string)$u($M)['username']), 'Speicher: Prüfsumme als Schlüssel, läuft ab, keine Person');
$cols = fn(string $t) => db_columns($db, $t);
$scopes = fn() => $db->query('SELECT scope FROM bahn_rate')->fetchAll(PDO::FETCH_COLUMN);
t(!array_filter($scopes(), fn($x) => !preg_match('/^([upv][0-9a-f]{24}|all|plan|vor)$/', $x)) && is_file(DATA_DIR . '/cache/bahn_salz') && bahn_wer($M) !== bahn_wer($M2), 'Zähler ohne Konto-Nummer (Tagesschlüssel in data/cache)');
t($cols('bahn_cache') === ['h', 'data', 'expires'] && $cols('bahn_rate') === ['scope', 'period', 'n'], 'Tabellen ohne Zuordnung Person ↔ Strecke');
t(bahn_halte($M, 'a') === [] && $calls() === 1, 'unter 2 Zeichen kein Abruf');

// Weiterleitung, Größe, unbrauchbar, fremder Host
$GLOBALS['BAHN_FAKE']['code'] = 302; $GLOBALS['BAHN_FAKE']['headers'] = ['location' => 'http://127.0.0.1/x']; $c = $calls();
t(err(fn() => bahn_halte($M, 'Weiterleitung')) !== '' && $calls() === $c + 1, 'Weiterleitung wird nicht verfolgt');
bahn_pause_reset();
$GLOBALS['BAHN_FAKE']['code'] = 200; $GLOBALS['BAHN_FAKE']['headers'] = []; $GLOBALS['BAHN_FAKE']['raw'] = str_repeat('a', BAHN_MAX_BYTES + 1);
t(err(fn() => bahn_halte($M, 'riesig')) !== '' && !bahn_paused_until(), 'zu große Antwort verworfen, keine Pause für alle');
$GLOBALS['BAHN_FAKE']['raw'] = ''; $GLOBALS['BAHN_FAKE']['code'] = 0; err(fn() => bahn_halte($M, 'stumm'));
$p = bahn_paused_until() - $NOW; t($p >= 60 && $p <= 120, 'keine brauchbare Antwort (Code 0): Pause 60–120 s');
bahn_pause_reset(); $GLOBALS['BAHN_FAKE']['code'] = 200;
$GLOBALS['BAHN_FAKE']['raw'] = '<html>';
t(err(fn() => bahn_halte($M, 'kaputt')) !== '' && !bahn_paused_until(), 'kein JSON → Fehler');
$GLOBALS['BAHN_FAKE']['raw'] = null;
$GLOBALS['__net_resolve'] = fn(string $h) => ['10.0.0.5']; $c = $calls();
t(err(fn() => bahn_halte($M, 'intern')) !== '' && $calls() === $c, 'Host auf interner Adresse → kein Abruf');
bahn_pause_reset();
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];

// Pause
$GLOBALS['BAHN_FAKE']['code'] = 429; $GLOBALS['BAHN_FAKE']['headers'] = ['retry-after' => '900'];
t(err(fn() => bahn_halte($M, 'voll')) !== '' && bahn_paused_until() === $NOW + 900, '429: Pause nach Retry-After');
$GLOBALS['BAHN_FAKE']['code'] = 200; $GLOBALS['BAHN_FAKE']['headers'] = []; $c = $calls();
t(err(fn() => bahn_halte($M, 'neu in der Pause')) !== '' && $calls() === $c, 'in der Pause kein Abruf');
t(count(bahn_halte($M, 'Köln Hbf')) === 3, 'Zwischenspeicher geht auch in der Pause');
$GLOBALS['__bahn_now'] = $NOW + 901;
t(count(bahn_halte($M, 'nach der Pause')) === 3 && $calls() === $c + 1, 'nach der Pause wieder');
$GLOBALS['BAHN_FAKE']['code'] = 503;
err(fn() => bahn_halte($M, 'kaputt 503'));
t(bahn_paused_until() === $NOW + 901 + 120, '5xx: Pause 2 Minuten');
bahn_pause(429, '1000'); bahn_pause(503); t(bahn_paused_until() === $NOW + 901 + 1000, 'eine längere Pause wird nicht verkürzt');
// Pause aus einem parallelen Seitenaufruf (setting() dieses Aufrufs kennt sie nicht) wird gesehen und nie verkürzt
bahn_pause_reset(); site_db()->prepare('UPDATE settings SET value = ? WHERE key = ?')->execute([(string)($NOW + 901 + 3000), 'bahn_pause_until']);
bahn_pause(503); t(bahn_paused_until() === $NOW + 901 + 3000, 'parallel gesetzte längere Pause bleibt');
// überlange Kennung: Fehler nur für diese Person, kein Zähler, keine Pause für alle
bahn_pause_reset(); $vor = bahn_used('all', bahn_period('day'));
t(err(fn() => bahn_http($M, '/api/v1/plan', ['a' => str_repeat('ä', 190), 'b' => str_repeat('ä', 190)])) !== '' && !bahn_paused_until() && bahn_used('all', bahn_period('day')) === $vor, 'zu lange Suche hält die Bahn-Suche nicht für alle an');
bahn_pause_reset(); bahn_pause(503, gmdate('D, d M Y H:i:s', $NOW + 901 + 700) . ' GMT');
t(bahn_paused_until() === $NOW + 901 + 700, 'Retry-After als Datum');
bahn_pause_reset();
foreach ([401, 403] as $code) {
    $GLOBALS['BAHN_FAKE']['code'] = $code; err(fn() => bahn_halte($M, 'abgewiesen ' . $code));
    t(bahn_paused_until() === $NOW + 901 + 86400 && bahn_rejected_until() === bahn_paused_until(), $code . ': 24 Stunden Pause, gemerkt');
    bahn_pause_reset();
}
bahn_pause(429, '999999');
t(bahn_paused_until() === $NOW + 901 + BAHN_SPERRE_MAX, 'Pause höchstens eine Stunde');
set_setting('bahn_pause_until', '0'); $GLOBALS['BAHN_FAKE']['code'] = 200; $GLOBALS['__bahn_now'] = $NOW;

// Grenzen
$db->exec('DELETE FROM bahn_rate');
t(BAHN_LIMITS['all_plan_day'] <= 360 && BAHN_LIMITS['all_day'] + BAHN_LIMITS['vor_all_day'] <= 2000, 'Tagesgrenzen deutlich unter „hoher Verbrauch“ (720 /plan je 24 h)');
for ($i = 0; $i < BAHN_LIMITS['u_min']; $i++) bahn_reserve($M);
t(str_contains(err(fn() => bahn_reserve($M)), 'Minute') && bahn_used('all', bahn_period('min')) === BAHN_LIMITS['u_min'], 'je Konto je Minute, abgelehnte Buchung zählt nirgends');
$O = auth_owner_id(); $db->exec('DELETE FROM bahn_rate');
t(err(function () use ($O) { for ($i = 0; $i <= BAHN_LIMITS['u_min']; $i++) bahn_reserve($O); }) === '' && bahn_used('u' . bahn_wer($O), bahn_period('min')) === 0
    && bahn_used('all', bahn_period('min')) === BAHN_LIMITS['u_min'] + 1, 'Besitzerin ohne Konto-Grenze, zählt aber gemeinsam');
t(str_contains(err(function () use ($O) { for ($i = 0; $i < 40; $i++) bahn_reserve($O); }), 'sehr viele'), 'gemeinsame Grenze gilt auch für die Besitzerin');
file_put_contents(SV_SUPERUSERS_FILE, $u($M2)['username'] . "\n");
t(bahn_ist_root($u($M2)) && !bahn_ist_root($u($M)) && !bahn_ist_root(['preview' => true] + $u($M2)), 'RootAdmin erkannt, nie in Ansicht als Rolle');
$db->exec('DELETE FROM bahn_rate');
bahn_take('plan', bahn_period('day'), 9999); $db->exec("UPDATE bahn_rate SET n = " . BAHN_LIMITS['all_plan_day'] . " WHERE scope = 'plan'");
t(str_contains(err(fn() => bahn_reserve($M, 'plan')), 'gemeinsame') && bahn_used('u' . bahn_wer($M), bahn_period('day')) === 0 && err(fn() => bahn_reserve($M)) === '', 'gemeinsame Grenze für Verbindungssuchen, andere Abrufe weiter');

// Vorschläge: eigener Topf, ab 3 Zeichen
$db->exec('DELETE FROM bahn_rate'); $c = $calls();
t(bahn_halte($M, 'Ko', true) === [] && $calls() === $c, 'Vorschläge erst ab 3 Zeichen');
bahn_halte($M, 'vorschlag eins', true);
t(bahn_used('vor', bahn_period('day')) === 1 && bahn_used('all', bahn_period('day')) === 0 && bahn_used('u' . bahn_wer($M), bahn_period('day')) === 0, 'Vorschläge zählen nur im eigenen Topf');
$db->exec("UPDATE bahn_rate SET n = 9999 WHERE scope = 'vor'");
t(err(fn() => bahn_halte($M, 'vorschlag zwei', true)) !== '' && err(fn() => bahn_halte($M, 'normale suche')) === '', 'voller Vorschlags-Topf bremst die Suche nicht');

// Plätze und Zeitbudget
$db->exec('DELETE FROM bahn_rate'); $c = $calls();
$held = [bahn_slot(), bahn_slot(), bahn_slot()];
t(count(array_filter($held)) === 3 && bahn_slot() === null && str_contains(err(fn() => bahn_halte($M, 'kein platz')), 'mehrere') && $calls() === $c && bahn_used('all', bahn_period('day')) === 0, 'höchstens 3 gleichzeitig, ohne Warten und ohne Buchung');
foreach ($held as $sl) { flock($sl, LOCK_UN); fclose($sl); }
unset($GLOBALS['__bahn_budget']); $GLOBALS['__bahn_mono'] = 5000.0;
bahn_halte($M, 'budget eins'); $GLOBALS['__bahn_mono'] = 5011.5; $c = $calls();
t(str_contains(err(fn() => bahn_halte($M, 'budget zwei')), 'zu lange') && $calls() === $c && !bahn_paused_until(), 'Zeitbudget je Seitenaufruf (' . BAHN_BUDGET . ' s)');
unset($GLOBALS['__bahn_budget']); $GLOBALS['__bahn_mono'] = 1000.0;
$r = net_fetch('https://api.transitous.org/x', ['deadline' => microtime(true) - 1]);
t($r['code'] === 0 && $calls() === $c, 'Frist abgelaufen (auch durch Namensauflösung): kein Abruf');
t(BAHN_TIMEOUT === 8 && BAHN_PARALLEL === 3, 'Zeitgrenze und Plätze');

// Aufräumen bei jedem echten Abruf, Tagesschlüssel wechselt
$db->exec('DELETE FROM bahn_rate'); $db->exec('DELETE FROM bahn_cache');
$db->exec("INSERT INTO bahn_cache (h, data, expires) VALUES ('alt', '[]', 1)");
$db->exec("INSERT INTO bahn_rate (scope, period, n) VALUES ('ualt', '2026-12-25 13:00', 1), ('ualt', '2026-12-24', 1), ('all', '2026-12-25', 1)");
bahn_halte($M, 'aufräumen');
t((int)$db->query("SELECT COUNT(*) FROM bahn_cache WHERE h = 'alt'")->fetchColumn() === 0 && (int)$db->query("SELECT COUNT(*) FROM bahn_rate WHERE scope = 'ualt'")->fetchColumn() === 0
    && bahn_used('all', '2026-12-25') === 2, 'Abgelaufenes, alte Minuten- und gestrige Tageszähler weg');
$alt = bahn_wer($M); $GLOBALS['__bahn_now'] = $NOW + 86400;
t(bahn_wer($M) !== $alt, 'Tagesschlüssel wechselt');
$GLOBALS['__bahn_now'] = $NOW; $db->exec('DELETE FROM bahn_rate');

// ---- Verbindungen
$von = ['id' => 'de:1', 'name' => 'Köln Hbf', 'zone' => 'Europe/Berlin']; $nach = ['id' => 'de:2', 'name' => 'Aachen Hbf', 'zone' => 'Europe/Berlin'];
$o = bahn_optionen(['richtung' => 'an', 'umstiege' => '0', 'verkehr' => 'nah', 'umsteigezeit' => '10', 'fahrrad' => '1', 'barrierearm' => '1']);
$q = bahn_plan_query($von, $nach, $NOW, $o);
t($q['arriveBy'] === 'true' && $q['maxTransfers'] === 0 && $q['minTransferTime'] === 10 && $q['requireBikeTransport'] === 'true' && $q['pedestrianProfile'] === 'WHEELCHAIR'
    && !str_contains($q['transitModes'], 'LONG_DISTANCE') && $q['time'] === '2026-12-25T14:00:00Z', 'Suchoptionen an die Schnittstelle (Zeit in UTC)');
$o = bahn_optionen(['umstiege' => '9', 'umsteigezeit' => '999', 'verkehr' => 'x', 'richtung' => ['a']]);
$q = bahn_plan_query($von, $nach, $NOW, $o);
t($q['arriveBy'] === 'false' && !isset($q['maxTransfers'], $q['minTransferTime'], $q['transitModes'], $q['requireBikeTransport']), 'unbrauchbare Optionen verworfen');
t(bahn_cursor('LATER|1798238820') !== '' && bahn_cursor('LATER|1&x=2') === '' && bahn_cursor(['x']) === '', 'Seitenzeiger geprüft');
t(err(fn() => bahn_verbindungen($M, $von, $von, $NOW, $o)) !== '', 'Start = Ziel abgelehnt');
$c = $calls();
$s = bahn_verbindungen($M, $von, $nach, $NOW, $o);
$r = $s['reisen'][0] ?? [];
t(count($s['reisen']) === 2 && $r['format'] === 'ghostnode.reise' && $r['version'] === 1 && $r['abschnitte'][0]['art'] === 'fahrt' && $s['spaeter'] !== '', 'Reise-Format');
t($r['echtzeit'] === 'keine' && $r['abschnitte'][0]['ab']['ist'] === null && str_ends_with($r['abfahrt']['soll'], '+01:00') && $r['abschnitte'][0]['zugnummer'] === '10934', 'ohne Echtzeit: nur Fahrplan, Zeiten in Zone des Halts');
bahn_verbindungen($M2, $von, $nach, $NOW + 20, $o);
t($calls() === $c + 1, 'gleiche Suche (gleiche Minute) aus dem Zwischenspeicher');
$GLOBALS['__bahn_now'] = $NOW + BAHN_TTL['plan'] + 1;
bahn_verbindungen($M, $von, $nach, $NOW, $o);
t($calls() === $c + 2, 'nach Ablauf neu gefragt');
$GLOBALS['__bahn_now'] = $NOW;

// ---- Prüfen feindlicher Antworten
$leg = ['mode' => 'BUS', 'realTime' => true, 'startTime' => '2026-12-25T20:00:00Z', 'scheduledStartTime' => '2026-12-25T19:55:00Z',
    'endTime' => '2026-12-25T20:30:00Z', 'scheduledEndTime' => '2026-12-25T20:30:00Z', 'displayName' => "<script>\n\u{202e}x", 'agencyUrl' => 'javascript:alert(1)', 'routeUrl' => 'http://unsicher.example',
    'from' => ['name' => str_repeat('A', 500), 'stopId' => "a\x00b", 'tz' => 'Mars/Base', 'lat' => 900, 'scheduledTrack' => '3', 'track' => '5'], 'to' => ['name' => 'B', 'tz' => 'Europe/London'],
    'alerts' => [['headerText' => 'Bau', 'descriptionText' => 'x', 'url' => 'https://user:pw@example.org']], 'intermediateStops' => ['x', ['name' => 'Z']]];
$p = bahn_leg($leg);
t($p && strlen($p['ab']['halt']['name']) === 120 && $p['ab']['halt']['id'] === '' && $p['ab']['halt']['zone'] === 'Europe/Berlin' && $p['ab']['halt']['lat'] === null, 'Halt begrenzt und geprüft');
t($p['linie'] === '<script> x' && $p['anbieter_url'] === '' && $p['hinweise'][0]['url'] === '', 'Steuerzeichen weg, nur https ohne Zugangsdaten');
t($p['ab']['gleis_soll'] === '3' && $p['ab']['gleis_ist'] === '5' && bahn_delay_min($p['ab']) === 5 && str_ends_with($p['an']['soll'], '+00:00'), 'Gleiswechsel, Verspätung, fremde Zone');
t(bahn_leg(['mode' => 'RENTAL'] + $leg) === null && bahn_leg(['from' => 'x'] + $leg) === null && bahn_leg(['startTime' => 'gestern', 'scheduledStartTime' => ''] + $leg) === null, 'Unbekanntes wird verworfen');
t(bahn_itinerary(['legs' => [$leg, ['mode' => 'UNBEKANNT'] + $leg]]) === null, 'keine Verbindung mit Lücke');
t(err(fn() => bahn_verbindungen($M, ['id' => 'q1'] + $von, $nach, $NOW, $o)) === '', 'normale Anfrage geht');
$GLOBALS['BAHN_FAKE']['raw'] = '{"itineraries":"x"}';
t(err(fn() => bahn_verbindungen($M, ['id' => 'q2'] + $von, $nach, $NOW, $o)) !== '', 'falsche Form → Fehler');
$GLOBALS['BAHN_FAKE']['raw'] = null;

// ---- Umstiege
$mkleg = function (string $ab, string $an, int $verspAb = 0, int $verspAn = 0, bool $rt = true) {
    $z = fn(string $t, int $m = 0) => gmdate('Y-m-d\TH:i:00\Z', strtotime($t . ' UTC') + $m * 60);
    return bahn_leg(['mode' => 'REGIONAL_RAIL', 'realTime' => $rt, 'displayName' => 'RE', 'startTime' => $z($ab, $verspAb), 'scheduledStartTime' => $z($ab), 'endTime' => $z($an, $verspAn), 'scheduledEndTime' => $z($an),
        'from' => ['name' => 'V', 'stopId' => 'v'], 'to' => ['name' => 'N', 'stopId' => 'n']]);
};
$walk = bahn_leg(['mode' => 'WALK', 'startTime' => '2026-12-25T11:00:00Z', 'scheduledStartTime' => '2026-12-25T11:00:00Z', 'endTime' => '2026-12-25T11:03:00Z', 'scheduledEndTime' => '2026-12-25T11:03:00Z', 'distance' => 200.0, 'from' => ['name' => 'N'], 'to' => ['name' => 'V']]);
$r = bahn_reise([$mkleg('2026-12-25 10:00', '2026-12-25 11:00'), $walk, $mkleg('2026-12-25 11:10', '2026-12-25 12:00')]);
t($r['umstiege'] === 1 && $r['abschnitte'][2]['umstieg']['zeit_soll_min'] === 10 && $r['abschnitte'][2]['umstieg']['fussweg_min'] === 3 && $r['abschnitte'][2]['umstieg']['status'] === 'ok' && $r['echtzeit'] === 'voll', 'Umstieg mit Fußweg');
$st = fn(int $late) => bahn_reise([$mkleg('2026-12-25 10:00', '2026-12-25 11:00', 0, $late), $walk, $mkleg('2026-12-25 11:10', '2026-12-25 12:00')])['abschnitte'][2]['umstieg']['status'];
t($st(5) === 'knapp' && $st(9) === 'verpasst', 'knapper und verpasster Anschluss');
t(bahn_reise([$walk]) === null, 'nur Fußweg ist keine Reise');

// ---- Sommerzeit und Nacht
$Z = 'Europe/Berlin';
$GLOBALS['__bahn_now'] = strtotime('2027-03-27 12:00 UTC');
t(gmdate('H:i', bahn_zeit('2027-03-28', '02:30', $Z)) === '01:30' && gmdate('H:i', bahn_zeit('2027-03-28', '01:30', $Z)) === '00:30', 'Frühjahr: fehlende Stunde rückt vor');
$GLOBALS['__bahn_now'] = strtotime('2026-10-24 12:00 UTC');
t(gmdate('H:i', bahn_zeit('2026-10-25', '01:30', $Z)) === '23:30' && gmdate('H:i', bahn_zeit('2026-10-25', '03:30', $Z)) === '02:30', 'Herbst: Versatz wechselt richtig');
$GLOBALS['__bahn_now'] = $NOW;
t(gmdate('H:i', bahn_zeit('2026-12-26', '10:00', 'Europe/London')) === '10:00' && bahn_zeit('', '', $Z) === $NOW, 'Zone des Halts; leer = jetzt');
t(err(fn() => bahn_zeit('2026-02-30', '10:00', $Z)) !== '' && err(fn() => bahn_zeit('2026-12-26', '25:00', $Z)) !== '' && err(fn() => bahn_zeit('2030-01-01', '10:00', $Z)) !== '', 'ungültiges Datum abgelehnt');
$nacht = bahn_reise([$mkleg('2027-03-27 22:30', '2027-03-28 03:15')]);
t(str_starts_with($nacht['abfahrt']['soll'], '2027-03-27T23:30') && str_starts_with($nacht['ankunft']['soll'], '2027-03-28T05:15') && $nacht['dauer_min'] === 285, 'Nachtfahrt über Mitternacht und Zeitumstellung: Dauer stimmt');

// ---- ICS und Signatur
$ics = bahn_ics($r);
t(str_starts_with($ics, "BEGIN:VCALENDAR\r\n") && substr_count($ics, 'BEGIN:VEVENT') === 2 && str_contains($ics, 'DTSTART:20261225T100000Z') && str_contains($ics, 'DTEND:20261225T120000Z'), 'ICS: je Fahrt ein Termin in UTC');
t(!array_filter(explode("\r\n", $ics), fn($l) => strlen($l) > 75) && !preg_match('/[^\r]\n/', $ics) && str_contains(str_replace("\r\n ", '', $ics), BAHN_SOURCES_URL), 'ICS: Zeilen gefaltet, Quelle genannt');
$boese = $r; $boese['abschnitte'][0]['linie'] = "x\r\nBEGIN:VEVENT;y,z"; $ics = bahn_ics($boese);
t(substr_count($ics, "\r\nBEGIN:VEVENT") === 2, 'ICS: keine Zeileneinschleusung');
$pack = bahn_pack($r);
t(bahn_unpack($pack, bahn_sign($pack)) == $r, 'Reise aus dem Formular zurück');
t(err(fn() => bahn_unpack($pack, str_repeat('0', 64))) !== '' && err(fn() => bahn_unpack($pack . 'x', bahn_sign($pack))) !== '' && err(fn() => bahn_unpack(['x'], null)) !== '', 'verändert oder fremd → abgelehnt');

// ---- Halt-Token
$tok = bahn_token(['id' => 'a:1', 'name' => 'Köln Hbf', 'zone' => 'Europe/Berlin']);
t(bahn_untoken($tok)['id'] === 'a:1' && bahn_untoken('!!') === null && bahn_untoken(rtrim(base64_encode('{"i":"","n":"x"}'), '=')) === null, 'Halt-Token geprüft');
$db->exec('DELETE FROM bahn_rate'); $c = $calls();
$w = bahn_wahl($M, ['von' => 'Köln Hbf', 'von_token' => $tok], 'von', 'einen Start');
t($w['halt']['id'] === 'a:1' && $calls() === $c, 'Token gilt ohne neue Suche');
$tok2 = bahn_token(['id' => 'b:2', 'name' => 'Bonn', 'zone' => 'Europe/Berlin']);
$w = bahn_wahl($M, ['von' => 'Köln Hbf', 'von_token' => $tok, 'von_liste' => [$tok, $tok2], 'von_wahl' => $tok2], 'von', 'einen Start');
t($w['halt']['id'] === 'b:2' && count($w['weitere']) === 2, 'Auswahl aus der Trefferliste');
$w = bahn_wahl($M, ['von' => 'Köln Hbf', 'von_token' => $tok, 'von_liste' => [$tok2], 'von_wahl' => $tok2], 'von', 'einen Start');
t($w['halt']['id'] === 'a:1' && $w['weitere'] === [], 'Liste ohne den gewählten Halt wird verworfen');
$w = bahn_wahl($M, ['von' => 'Bonn', 'von_token' => $tok], 'von', 'einen Start');
t($w['halt']['id'] !== 'a:1' && count($w['weitere']) === 3, 'geänderter Text: neu gesucht, andere Treffer angeboten');
t(err(fn() => bahn_wahl($M, ['von' => ''], 'von', 'einen Start')) !== '', 'leerer Start');

// ---- Tafel und Fahrt
$tf = bahn_tafel($M, $von, $NOW);
t(count($tf['zeilen']) === 3 && $tf['zeilen'][0]['echtzeit'] && bahn_delay_min($tf['zeilen'][0]['punkt']) === 1 && $tf['halt']['name'] === 'Köln Hbf', 'Abfahrtstafel mit Echtzeit');
$boese = ['id' => 'de:9', 'name' => 'FREMDER-TEXT', 'zone' => 'Pacific/Auckland'];
bahn_tafel($M, $boese, $NOW);
t(!array_filter($db->query('SELECT data FROM bahn_cache')->fetchAll(PDO::FETCH_COLUMN), fn($d) => str_contains($d, 'FREMDER-TEXT') || str_contains($d, '"de:9"')), 'Angaben aus dem Formular stehen nicht im gemeinsamen Speicher');
t(bahn_tafel($M2, ['name' => 'Ehrlich', 'zone' => 'Europe/Berlin'] + $boese, $NOW)['halt']['zone'] === 'Europe/Berlin', 'Halt-Angaben kommen aus der eigenen Anfrage');
$f = bahn_fahrt($M, '20261225_22:34_de-DELFI_1');
t($f['art'] === 'fahrt' && $f['zwischenhalte'] && str_contains(end($GLOBALS['BAHN_FAKE']['log'])[1], 'tripId=20261225_22%3A34_de-DELFI_1'), 'einzelne Fahrt, Kennung kodiert');
bahn_fahrt($M, 'x&tripId=y#z');
t(substr_count(end($GLOBALS['BAHN_FAKE']['log'])[1], 'tripId=') === 1 && err(fn() => bahn_fahrt($M, "a\nb")) !== '', 'keine Parameter-Einschleusung');

// ---- Quelle: eigener Server
foreach (['http://example.org', 'http://10.0.0.1:8080', 'https://127.0.0.2/x y', 'http://localhost:8080', 'http://127.0.0.1', 'https://a:b@example.org', 'https://example.org/?x=1', 'ftp://127.0.0.1:1', "https://example.org\n.evil"] as $bad)
    if (bahn_basis($bad) !== null) t(false, 'Server-Adresse abgelehnt: ' . $bad);
t(bahn_basis('http://127.0.0.1:8080/motis/')['lokal'] === true && bahn_basis('https://motis.example.org:8443')['port'] === 8443, 'https oder 127.0.0.1');
set_setting('bahn_quelle', 'eigen');
$c = $calls();
t(!bahn_quelle()['bereit'] && err(fn() => bahn_halte($M, 'ohne adresse')) !== '' && $calls() === $c, 'eigener Server ohne Adresse: nichts');
set_setting('bahn_url', 'http://127.0.0.1:8080');
t(!bahn_quelle()['bereit'], 'ohne Lizenzhinweis nicht bereit');
set_setting('bahn_hinweis', 'Daten: gtfs.de (Testhinweis)'); set_setting('bahn_hinweis_url', 'https://example.org/lizenz');
$x = bahn_halte($M, 'Köln Hbf');
t($calls() === $c + 1 && str_starts_with(end($GLOBALS['BAHN_FAKE']['log'])[1], 'http://127.0.0.1:8080/api/v1/geocode?'), 'eigener Server, eigener Zwischenspeicher');
$r = bahn_verbindungen($M, $von, $nach, $NOW, bahn_optionen([]))['reisen'][0];
t($r['quelle']['name'] === 'Eigener Fahrplanserver' && $r['quelle']['hinweis'] === 'Daten: gtfs.de (Testhinweis)' && str_contains(str_replace("\r\n ", '', bahn_ics($r)), 'gtfs.de') && !str_contains(bahn_ics($r), 'transitous'), 'Quellenhinweis je Quelle in Reise und ICS');
$GLOBALS['BAHN_FAKE']['code'] = 302; $GLOBALS['BAHN_FAKE']['headers'] = ['location' => 'https://api.transitous.org/']; $c = $calls();
err(fn() => bahn_halte($M, 'eigene weiterleitung'));
t($calls() === $c + 1, 'auch beim eigenen Server keine Weiterleitung');
$GLOBALS['BAHN_FAKE']['code'] = 200; $GLOBALS['BAHN_FAKE']['headers'] = [];
putenv('GN_BAHN_URL=https://motis.example.org');
t(bahn_quelle()['host'] === 'motis.example.org', 'Server-Umgebung geht vor');
putenv('GN_BAHN_URL=');
set_setting('bahn_quelle', 'x'); t(bahn_quelle()['id'] === 'transitous', 'nur die feste Liste');
bahn_pause_reset();

// Zentrale: Adresse nur RootAdmin
test_2fa_session($A);
bahn_pause(403);
admin_bahn_post('bahn_settings', ['on' => '1', 'quelle' => 'eigen', 'url' => 'https://boese.example.org', 'hinweis' => 'x'], current_user(true));
t(setting('bahn_url') === 'http://127.0.0.1:8080' && setting('bahn_quelle') === 'eigen' && !bahn_paused_until(), 'system.manage wählt die Quelle, ändert aber keine Adresse; Quellwechsel hebt die Pause auf');
ob_start(); admin_bahn_view(current_user()); $html = (string)ob_get_clean();
t(!str_contains($html, 'name="url"') && str_contains($html, 'Erst nach Zusage von Transitous einschalten'), 'Zentrale ohne Adressfeld, mit Hinweis');
test_2fa_session($M2);
$root2 = current_user(true); $root2['permissions'][] = 'system.manage';
t(err(fn() => admin_bahn_post('bahn_settings', ['quelle' => 'eigen', 'url' => 'http://evil.example.org', 'hinweis' => 'x'], $root2)) !== '', 'unsichere Adresse abgelehnt');
admin_bahn_post('bahn_settings', ['quelle' => 'transitous', 'url' => 'https://motis.example.org/', 'hinweis' => 'CC BY', 'hinweis_url' => ''], $root2);
t(setting('bahn_url') === 'https://motis.example.org' && !bahn_enabled(), 'RootAdmin trägt die Adresse ein');
bahn_pause(403); ob_start(); admin_bahn_view(current_user(true)); $html2 = (string)ob_get_clean();
bahn_pause_reset();
t(str_contains($html2, 'abgewiesen (401/403)'), 'Zentrale zeigt die Abweisung');
set_setting('bahn_on', '1');

// ---- Schalter, Zentrale, Aufräumen, Löschung, Protokoll
set_setting('bahn_on', '0'); $c = $calls();
t(err(fn() => bahn_halte($M, 'aus')) !== '' && err(fn() => bahn_halte($M, 'Köln Hbf')) !== '' && $calls() === $c, 'ausgeschaltet: nichts');
set_setting('bahn_on', '1');
test_2fa_session($A);
t(err(fn() => admin_bahn_post('bahn_settings', [], $u($M))) !== '', 'Schalter ohne system.manage abgelehnt');
admin_bahn_post('bahn_settings', [], current_user(true));
t(!bahn_enabled(), 'Zentrale schaltet aus');
admin_bahn_post('bahn_settings', ['on' => '1'], current_user(true));
ob_start(); admin_bahn_view(current_user()); $html = (string)ob_get_clean();
t(bahn_enabled() && str_contains($html, 'name="on" value="1" checked') && str_contains($html, 'GhostPlaner-Bahn/1.0 (+https://example.org)'), 'Zentrale zeigt Stand und Kennung');
$db->exec('DELETE FROM bahn_rate'); bahn_reserve($M, 'plan'); bahn_reserve($M, 'vor'); bahn_reserve($A);
bahn_delete_user($M);
t(!array_filter($scopes(), fn($x) => str_contains($x, bahn_wer($M))) && bahn_used('u' . bahn_wer($A), bahn_period('day')) === 1 && isset(kl_schritte()['bahn']), 'Kontolöschung entfernt die Zähler');
$GLOBALS['__bahn_now'] = $NOW + 3 * 86400 + 7 * 86400;
bahn_purge();
t((int)$db->query('SELECT COUNT(*) FROM bahn_cache')->fetchColumn() === 0 && (int)$db->query('SELECT COUNT(*) FROM bahn_rate')->fetchColumn() === 0, 'Aufräumen leert Speicher und Zähler');
$GLOBALS['__bahn_now'] = $NOW;
$logs = (string)@file_get_contents($log);
foreach (['Köln', 'Aachen', 'de:1', 'tripId', 'eiterleitung', 'motis.example', '127.0.0.1:8080'] as $w) if (str_contains($logs, $w)) t(false, 'Protokoll enthält: ' . $w);
t(!str_contains($logs, 'Warning') && !str_contains($logs, 'Fatal') && !str_contains($logs, 'Deprecated'), 'keine PHP-Meldungen; Protokoll ohne Strecken');

ob_end_flush();
rmrf($tmp);
echo "\n" . ($n - $fails) . ' / ' . $n . " bestanden\n";
exit($fails ? 1 : 0);
