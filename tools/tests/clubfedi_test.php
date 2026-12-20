<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests R7: Clubs/Events im Fediverse (inc/modules/clubfedi.php, Haken in clubs.php, club.list/club.events in sozapi.php):
 * Schalter nur durch die Besitzerin, nie für 18+-/nicht gelistete Clubs, club.list/club.events geben nur Öffentliches aus (nie Mitglieder, Regeln,
 * „nur Mitglieder“-Events, 18+), Seiten, club.sync in der Warteschlange (upsert/remove, Entdopplung, nichts ohne Einrichtung), signierte + gebundene Antworten.
 * Nur Testdaten – kein GhostSocials, kein Netz.
 *   php tools/tests/clubfedi_test.php < /dev/null                    (SQLite)
 *   php tools/ci/my.php tools/tests/clubfedi_test.php < /dev/null    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnclubfedi-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
const SECRET_A = 'AAAAAAAAAA-test-secret-A-0123456789abcdefghijklmnop';
putenv('GN_SOZAPI_ENV=' . $tmp . '/none.env');
putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_SECRET=' . SECRET_A); putenv('GN_SOZAPI_URL=http://127.0.0.1:18999');
putenv('GN_SOZAPI_KID_PREV'); putenv('GN_SOZAPI_SECRET_PREV');
$_SERVER['REMOTE_ADDR'] = '203.0.113.60';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/sozapi.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/sozapi.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$tag = bin2hex(random_bytes(3));
sozapi_cfg(true);
$db = site_db(); $ndb = nc_db();
$vid = fn(string $k) => 'usr_' . substr(hash('sha256', $k . $tag), 0, 8) . '-1111-2222-3333-' . substr(hash('sha256', 'x' . $k . $tag), 0, 12);
$W = [];
foreach (['owner', 'mod', 'mem', 'own2'] as $k) {
    $W[$k] = ['vrc_id' => $vid($k), '_mod' => false, '_nsfw' => in_array($k, ['owner', 'own2'], true), '_docs' => false];
    nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, \'\', 0, 0, 0, 0)')->execute([$vid($k), 'N-' . $k, time(), time()]);
}
$call = function (string $act, array $d = [], ?int $now = null) {
    $now = $now ?? time();
    $body = ['t' => 'q', 'act' => $act, 'ts' => $now, 'n' => bin2hex(random_bytes(16))] + $d;
    $raw = sozapi_json($body);
    $r = sozapi_handle('POST', $raw, sozapi_sign($raw, sozapi_key(SECRET_A, SOZAPI_CTX_TO_SITE)), 'k1', $now, '203.0.113.60');
    $j = json_decode($r[1], true) ?: [];
    $bound = $r[3] !== '' && sozapi_sig_ok($r[1], $r[3], sozapi_key(SECRET_A, SOZAPI_CTX_TO_SOZ)) && ($j['n'] ?? '') === $body['n'] && ($j['act'] ?? '') === $act;
    return ['code' => $r[0], 'j' => $j, 'raw' => $r[1], 'bound' => $bound];
};
$outbox = function () use ($db) { return $db->query("SELECT act, dedupe, payload, done FROM sozapi_outbox WHERE act = 'club.sync' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC); };
$open = fn() => array_values(array_filter($outbox(), fn($r) => (int)$r['done'] === 0));
$flush = function () use ($db) { $db->exec("UPDATE sozapi_outbox SET done = 1 WHERE act = 'club.sync' AND done = 0"); };
sozapi_schema();

// ---------- Vorbereitung ----------
$slug = 'fd-' . $tag; $slug2 = 'fe-' . $tag; $slug3 = 'ff-' . $tag;
$secretRule = 'GEHEIME-REGEL-' . $tag;
$r = cl_action($W['owner'], 'create', ['name' => 'Fedi Club', 'slug' => $slug, 'descr' => "Offener Club\nmit Zeilenumbruch", 'rules' => $secretRule . ' bitte nett sein', 'join_mode' => 'open', 'banner' => 'https://img.example/banner.png', 'questions' => ['Geheime Frage ' . $tag]]);
$cid = (int)$r['club']['id'];
cl_action($W['mod'], 'join', ['club' => $slug]); cl_action($W['mem'], 'join', ['club' => $slug]);
cl_action($W['owner'], 'mod_role', ['club' => $slug, 'target' => $W['mod']['vrc_id'], 'role' => 'mod']);
t($cid > 0, 'Vorbereitung: Club + Mitglieder (' . $engine . ')');
t(in_array('fediverse', db_columns(nc_db(), 'clubs'), true) && in_array('club_fedi', db_tables(nc_db()), true) && setting('clubs_fedi_schema', '') === '1', 'Schema: Spalte clubs.fediverse + Tabelle club_fedi (additiv, Markierung gesetzt)');
t($r['club']['fediverse'] === false, 'Standard: „im Fediverse“ ist aus');
t(!$open(), 'Standard: nichts in der Warteschlange (Club nicht berechtigt, nie gesendet)');
$x = $call('club.list'); t($x['code'] === 200 && $x['bound'] && $x['j']['clubs'] === [] && $x['j']['next'] === null, 'club.list: ohne eingeschaltete Clubs leer (signiert, gebunden)');

// ---------- Schalter ----------
t(throws(fn() => cl_action($W['mod'], 'update', ['club' => $slug, 'fediverse' => 1]), '/Besitzer/'), 'Schalter: Club-Moderation darf „im Fediverse“ nicht ändern');
t(throws(fn() => cl_action($W['mem'], 'update', ['club' => $slug, 'fediverse' => 1])), 'Schalter: Mitglied darf gar nichts ändern');
cl_action($W['mod'], 'update', ['club' => $slug, 'fediverse' => 0, 'descr' => 'Moderation ändert die Beschreibung']);
t(!$open(), 'Schalter: unverändert gesendet (aus → aus) ist erlaubt und meldet nichts');
t(throws(fn() => cl_action($W['owner'], 'update', ['club' => $slug, 'fediverse' => 1, 'listed' => 0]), '/gelistete/'), 'Schalter: nicht gelisteter Club kann es nicht einschalten');
$r = cl_action($W['owner'], 'update', ['club' => $slug, 'fediverse' => 1, 'descr' => 'Offener Club mit Zeilenumbruch']);
t($r['club']['fediverse'] === true, 'Schalter: Besitzerin schaltet ein');
$q = $open();
t(count($q) === 1 && json_decode($q[0]['payload'], true) === ['club' => $cid, 'op' => 'upsert'], 'club.sync upsert eingereiht (nur club + op, kein Inhalt)');
cl_action($W['owner'], 'update', ['club' => $slug, 'fediverse' => 1, 'color' => '#112233']);
t(count($open()) === 1, 'club.sync: gleicher offener Auftrag wird nicht doppelt eingereiht');

// ---------- club.list ----------
$x = $call('club.list');
$c0 = $x['j']['clubs'][0] ?? [];
t($x['code'] === 200 && $x['bound'] && count($x['j']['clubs']) === 1 && $c0['club'] === $cid && $c0['slug'] === $slug && $c0['name'] === 'Fedi Club', 'club.list: eingeschalteter Club mit Kennung, Adresse, Name');
t($c0['url'] === 'https://site.test/nexus.php?club=' . $slug && $c0['avatar'] === 'https://img.example/banner.png' && strpos($c0['descr'], "\n") === false, 'club.list: Club-Adresse auf der Webseite, Bild-Adresse https, Beschreibung ohne Zeilenumbruch');
$leak = $x['raw'];
t(strpos($leak, $secretRule) === false && strpos($leak, 'Geheime Frage') === false && strpos($leak, 'usr_') === false && !preg_match('/"(rules|questions|members|owner|answers)"/', $leak), 'club.list: nie Regeln, Einlass-Fragen, Mitglieder, Besitzer');
t(array_keys($c0) === ['club', 'slug', 'name', 'descr', 'lang', 'topic', 'url', 'avatar', 'banner', 'created'], 'club.list: feste Feldliste (Whitelist)');
$x1 = $call('club.list', ['club' => $cid]); $x2 = $call('club.list', ['club' => $cid + 999]);
t(count($x1['j']['clubs']) === 1 && $x2['code'] === 200 && $x2['j']['clubs'] === [], 'club.list: Einzelabfrage; unbekannter Club → leer (kein Fehler)');
foreach ([['club' => '5'], ['club' => 0], ['club' => -1], ['after' => -1], ['after' => '1'], ['limit' => 0], ['limit' => 'x']] as $bad)
    $badOk = ($badOk ?? true) && $call('club.list', $bad)['code'] === 400;
t($badOk, 'club.list: ungültige Parameter → 400');
// ein zweiter und dritter Club, Seiten
cl_action($W['owner'], 'create', ['name' => 'Zweiter Club', 'slug' => $slug2, 'fediverse' => 1]);
cl_action($W['owner'], 'create', ['name' => 'Dritter Club', 'slug' => $slug3, 'fediverse' => 1]);
$p1 = $call('club.list', ['limit' => 2]); $p2 = $call('club.list', ['limit' => 2, 'after' => (int)$p1['j']['next']]);
t(count($p1['j']['clubs']) === 2 && $p1['j']['next'] !== null && count($p2['j']['clubs']) === 1 && $p2['j']['next'] === null, 'club.list: Seiten (limit/after/next)');
// nicht gelistet / Club entfernt
cl_action($W['owner'], 'update', ['club' => $slug3, 'listed' => 0]);
t(count($call('club.list')['j']['clubs']) === 2, 'club.list: nicht gelisteter Club verschwindet');
$ops = array_map(fn($r) => json_decode($r['payload'], true)['op'] . ':' . json_decode($r['payload'], true)['club'], $open());
t(in_array('remove:' . (int)$ndb->query("SELECT id FROM clubs WHERE slug = '$slug3'")->fetchColumn(), $ops, true), 'club.sync remove: Club wurde unlisted → GhostSocials wird informiert');
$flush();
cl_action($W['owner'], 'update', ['club' => $slug3, 'fediverse' => 0]);
t(!$open(), 'club.sync: bereits entfernter Club meldet nicht noch einmal remove');
// ---------- 18+ ----------
t(throws(fn() => cl_action($W['own2'], 'create', ['name' => 'Adult Fedi', 'slug' => 'fg-' . $tag, 'adult' => 1, 'rules' => str_repeat('Regel ', 5), 'fediverse' => 1]), '/18\+/'), '18+: Club mit 18+ kann nie ins Fediverse');
$r = cl_action($W['own2'], 'create', ['name' => 'Adult Club', 'slug' => 'fh-' . $tag, 'adult' => 1, 'rules' => str_repeat('Regel ', 5)]);
t(throws(fn() => cl_action($W['own2'], 'update', ['club' => 'fh-' . $tag, 'fediverse' => 1]), '/18\+/'), '18+: bestehender 18+-Club kann es nicht einschalten');
$hid = (int)$r['club']['id'];
$ndb->prepare('UPDATE clubs SET fediverse = 1 WHERE id = ?')->execute([$hid]);   // erzwungen (z. B. alte Daten / Fehlbedienung)
$all = $call('club.list'); $ev18 = $call('club.events', ['club' => $hid]);
t(strpos($all['raw'], 'Adult Club') === false && $ev18['j']['eligible'] === false && $ev18['j']['events'] === [], '18+: selbst mit erzwungenem Schalter nie in club.list / club.events');
$flush();
// ---------- Events ----------
$s = time() + 7200;
$e1 = (int)cl_action($W['owner'], 'event_save', ['club' => $slug, 'title' => 'Offenes Treffen', 'starts' => $s, 'ends' => $s + 3600, 'place' => 'Welt A', 'descr' => 'Alle sind willkommen', 'capacity' => 5])['id'];
$e2 = (int)cl_action($W['owner'], 'event_save', ['club' => $slug, 'title' => 'Nur Mitglieder Abend', 'starts' => $s + 100, 'ends' => $s + 3700, 'members_only' => 1])['id'];
$e3 = (int)cl_action($W['owner'], 'event_save', ['club' => $slug, 'title' => 'Wird abgesagt', 'starts' => $s + 200, 'ends' => $s + 3800])['id'];
t(count($open()) === 1, 'club.sync: Event speichern reiht (entdoppelt) einen upsert ein');
cl_action($W['owner'], 'event_cancel', ['id' => $e3]);
$ndb->prepare('INSERT INTO club_events (club_id, title, starts, ends, created_by, created, status) VALUES (?,?,?,?,?,?,?)')->execute([$cid, 'Alt', time() - 5 * 86400, time() - 5 * 86400 + 3600, 'x', time(), 'active']);
$x = $call('club.events', ['club' => $cid]);
$by = []; foreach ($x['j']['events'] as $e) $by[$e['event']] = $e;
t($x['code'] === 200 && $x['bound'] && $x['j']['eligible'] === true && isset($by[$e1]) && !isset($by[$e2]) && isset($by[$e3]) && count($by) === 2, 'club.events: öffentliches Event + abgesagtes Event; „nur Mitglieder“ und altes fehlen');
t(($by[$e3]['status'] ?? '') === 'cancelled' && ($by[$e1]['status'] ?? '') === 'active', 'club.events: Status active / cancelled');
t(($by[$e1]['title'] ?? '') === 'Offenes Treffen' && $by[$e1]['place'] === 'Welt A' && $by[$e1]['starts'] === $s && $by[$e1]['url'] === 'https://site.test/nexus.php?club=' . $slug . '&event=' . $e1, 'club.events: Titel, Ort, Beginn, Adresse');
t(array_keys($by[$e1]) === ['event', 'title', 'descr', 'starts', 'ends', 'place', 'status', 'url'] && strpos($x['raw'], 'capacity') === false && strpos($x['raw'], 'going') === false && strpos($x['raw'], 'Nur Mitglieder') === false, 'club.events: feste Feldliste, keine Plätze/Anmeldungen, nichts „nur Mitglieder“');
$cancelOps = $open();
t(count($cancelOps) === 1, 'club.sync: Absage reiht (entdoppelt) einen Auftrag ein');
$x = $call('club.events', ['club' => $cid + 999]); t($x['code'] === 200 && $x['j']['eligible'] === false && $x['j']['events'] === [], 'club.events: unbekannter Club → eligible false');
$x = $call('club.events', ['club' => (int)$ndb->query("SELECT id FROM clubs WHERE slug = '$slug3'")->fetchColumn()]); t($x['j']['eligible'] === false, 'club.events: Club ohne Schalter/ungelistet → eligible false');
t($call('club.events')['code'] === 400 && $call('club.events', ['club' => '1'])['code'] === 400, 'club.events: club fehlt/falscher Typ → 400');
// ---------- Ausschalten und Entfernen ----------
$flush();
cl_action($W['owner'], 'update', ['club' => $slug, 'fediverse' => 0]);
$q = $open();
t(count($q) === 1 && json_decode($q[0]['payload'], true) === ['club' => $cid, 'op' => 'remove'], 'Ausschalten: club.sync remove');
t($call('club.list', ['club' => $cid])['j']['clubs'] === [] && $call('club.events', ['club' => $cid])['j']['eligible'] === false, 'Ausschalten: Club und Events sofort nicht mehr abrufbar');
// ---------- ohne Einrichtung ----------
putenv('GN_SOZAPI_URL='); sozapi_cfg(true);
$before = count($outbox());
cl_action($W['owner'], 'update', ['club' => $slug, 'fediverse' => 1]);
t(count($outbox()) === $before && (int)$ndb->query("SELECT sent FROM club_fedi WHERE club_id = $cid")->fetchColumn() === 0, 'Ohne Ziel-Adresse: nichts eingereiht, nichts als „gesendet“ vermerkt');
putenv('GN_SOZAPI_URL=http://127.0.0.1:18999'); sozapi_cfg(true); $flush();
t(cfd_notify($cid) === true && count($open()) === 1, 'Nach Einrichtung: cfd_notify holt es nach');
// Benutzernamen „club“/„club_…“ sind reserviert (Dienstkonten in GhostSocials), ähnliche bleiben frei
t(auth_username_reserved('club_party') && auth_username_reserved('CLUB_x') && auth_username_reserved(' Club ') && !auth_username_reserved('clubber') && !auth_username_reserved('club-x')
    && auth_validate('club_party', 'x', 'x') !== '' && !str_starts_with(acc_free_username('club_party'), 'club_'), 'Benutzernamen: club/club_… reserviert (Anmeldung, Discord-Ableitung), ähnliche Namen frei');
// Adresse: site_url bzw. GN_SITE_URL vor dem Host-Kopf (GhostSocials ruft über 127.0.0.1)
$_SERVER['HTTP_HOST'] = '127.0.0.1:8080'; $_SERVER['HTTPS'] = '';
putenv('GN_SITE_URL=https://www.site.example');
t(cfd_base() === 'https://www.site.example', 'Adresse: GN_SITE_URL statt Host-Kopf');
set_setting('site_url', 'https://site.example/');
t(cfd_base() === 'https://site.example', 'Adresse: Einstellung site_url zuerst');
set_setting('site_url', ''); putenv('GN_SITE_URL');
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on';
// Quelle: keine Mitglieder-/18+-Spalten in der Ausgabe
$src = (string)file_get_contents($root . '/inc/modules/clubfedi.php');
t(strpos($src, 'club_members') === false && strpos($src, 'club_rsvp') === false && strpos($src, "'rules'") === false, 'Quelle clubfedi.php: liest nie club_members / club_rsvp / Regeln');

echo "\n$n Prüfungen, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
