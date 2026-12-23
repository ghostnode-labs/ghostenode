<?php
/**
 * Tests für den Marktplatz-Typ „Discord-Layouts“ (inc/modules/mklayout.php, market.php, botapi.php layouts.get / layouts.list) –
 * nur Testdaten, kein echtes Discord, keine echten Konten.
 *   php tools/tests/mkt_layouts_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/mkt_layouts_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1) für die Seitenausgabe von market.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmkl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
const T_SECRET = 'test-secret-0123456789-abcdefghijklmnopq';
putenv('GN_BOT_SSO_SECRET=' . T_SECRET);
putenv('GN_BOT_SSO_URL=https://bot.example');
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/market2.php';
require_once __DIR__ . '/../../inc/modules/botapi.php';
require_once __DIR__ . '/../../inc/modules/mkstart.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
/** Fehlermeldung (leer = kein Fehler) */
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } }
function unrate(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$sfx = bin2hex(random_bytes(3));
$db = site_db();
acc_schema();
mkt_schema();
foreach (['mkt_packages', 'mkt_ratings', 'mkt_reports'] as $tb) $db->exec('DELETE FROM ' . $tb);   // gemeinsame Test-DB (MySQL)
mks_schema();
$db->exec("DELETE FROM mkt_start WHERE kind = 'official'");
foreach (['mkt_daily_max' => '100', 'mkt_pkg_on' => '1', 'botapi_nonces' => '{}', 'discord_nsfw_off' => ''] as $k => $v) set_setting($k, $v);

// ---------- Testkonten ----------
$mkRole = function (array $perms) use ($db) {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Mkl' . bin2hex(random_bytes(3))]);
    $rid = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $p]);
    return $rid;
};
$rUser = $mkRole(['vrcx.access']); $rMod = $mkRole(['vrcx.access', 'market.manage', 'admin.access']); $rAdult = $mkRole(['vrcx.access', 'nsfw.browse']); $rAdultMod = $mkRole(['vrcx.access', 'nsfw.browse', 'market.manage', 'admin.access']);
$U = [];
foreach (['a' => $rUser, 'b' => $rUser, 'mod' => $rMod, 'adult' => $rAdult, 'noverify' => $rAdult, 'amod' => $rAdultMod] as $k => $r) $U[$k] = auth_create('mkl' . $k . $sfx, 'Test-Passwort-123!', $r, 'Mkl ' . strtoupper($k));
$u = fn(string $k) => user_load($U[$k]);
// „adult“: Verified 18+ (Profil-Nachweis) und NSFW an – wie im 18+-Bereich; „noverify“ hat nur das Recht
foreach (['adult', 'amod'] as $who) {
    $vid = 'usr_' . substr(md5('mkl' . $who . $sfx), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$U[$who]]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$U[$who], $vid, 'AdultVR', '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vid]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, 'AdultVR', time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
}

// ---------- Beispiel-Layout ----------
$good = [
    'format' => 'ghostnode-discord-layout', 'version' => 1, 'name' => 'GhostNode Test', 'description' => 'Info, Chat, Sprache.', 'author' => 'Fuchs', 'adult' => false,
    'roles' => [['key' => 'mod', 'name' => 'Moderator', 'color' => '#3AD8FF', 'hoist' => true, 'mentionable' => false, 'permissions' => ['ManageMessages', 'MuteMembers']]],
    'categories' => [
        ['name' => '📢 Info', 'aliases' => ['Info'], 'overwrites' => [['role' => '@everyone', 'allow' => ['ViewChannel'], 'deny' => ['SendMessages']]],
            'channels' => [['name' => '📜・regeln', 'type' => 'text', 'aliases' => ['regeln', 'rules'], 'topic' => 'Bitte lesen', 'slowmode' => 0, 'nsfw' => false, 'sync' => true, 'overwrites' => []]]],
        ['name' => '🔊 Sprache', 'channels' => [['name' => 'Lounge', 'type' => 'voice', 'user_limit' => 10, 'bitrate' => 64000], ['name' => 'Bühne', 'type' => 'stage'], ['name' => 'News', 'type' => 'announcement'], ['name' => 'Ideen', 'type' => 'forum']]],
    ],
    'channels' => [['name' => 'willkommen', 'type' => 'text']],
];
$enc = fn(array $d) => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$with = function (callable $f) use ($good) { $d = $good; $f($d); return $d; };
$bad = fn(array $d) => err(fn() => mkt_validate_package(MKL_KIND, json_encode($d, JSON_UNESCAPED_UNICODE)));

// ---------- Prüfung: gültig ----------
$v = mkt_validate_package(MKL_KIND, $enc($good));
$d = $v['data'];
t($d['name'] === 'GhostNode Test' && $d['adult'] === false && $d['roles'][0]['color'] === '#3ad8ff' && $d['categories'][0]['channels'][0]['sync'] === true, 'gültiges Layout wird normalisiert (' . $engine . ')');
t(array_keys($d) === ['format', 'version', 'name', 'description', 'author', 'adult', 'roles', 'categories', 'channels'] && $d['categories'][1]['channels'][0]['bitrate'] === 64000 && !isset($d['categories'][0]['channels'][0]['user_limit']), 'kanonische Felder, Sprachfelder nur bei Sprachkanälen');
t($v['sha256'] === hash('sha256', $v['json']) && $v['size'] === strlen($v['json']) && json_decode($v['json'], true) === $d, 'gespeicherte Fassung = normalisiertes JSON mit SHA-256');
t(count(MKL_PERMS) === count(array_unique(MKL_PERMS)) && !array_diff(MKL_DANGEROUS, MKL_PERMS), 'Rechte-Whitelist ohne Doppelte, gefährliche Rechte sind Teil davon');
t(mkl_counts($d) === ['categories' => 2, 'channels' => 6, 'roles' => 1], 'Zähler: Kategorien, Kanäle (auch ohne Kategorie), Rollen');
t(mkl_dangerous($d) === ['MuteMembers'], 'gefährlich: MuteMembers als Rollenrecht erkannt');
$tree = mkl_tree_html($d);
t(str_contains($tree, ' 📢 Info') && preg_match('/#chat"><\/use><\/svg><\/span> 📜・regeln/u', $tree) && preg_match('/#ton"><\/use><\/svg><\/span> Lounge/', $tree) && preg_match('/#mikrofon"><\/use><\/svg><\/span> Bühne/u', $tree) && preg_match('/#glocke"><\/use><\/svg><\/span> News/', $tree) && preg_match('/#ordner"><\/use><\/svg><\/span> Ideen/', $tree), 'Vorschau: Kategorie → Kanal mit Typ-Symbolen');
t(str_contains(implode("\n", mkl_describe($d)), '└ Sprache: Lounge'), 'Vorschau-Zeilen (Text) für Prüfung/Admin');
t(!str_contains(mkl_tree_html(['categories' => [['name' => '<b>x</b>', 'channels' => []]], 'channels' => []]), '<b>x'), 'Vorschau: HTML wird maskiert');

// ---------- Prüfung: abgelehnt ----------
t(str_contains($bad($with(fn(&$x) => $x['extra'] = 1)), 'unbekanntes Feld'), 'unbekanntes Feld oben abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['colour'] = 'x')), 'unbekanntes Feld'), 'unbekanntes Feld im Kanal abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['roles'][0]['permissions'][] = 'Hacker')), 'unbekanntes Recht'), 'unbekannter Rechtename abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['overwrites'][0]['deny'][] = 'ViewChanel')), 'unbekanntes Recht'), 'unbekanntes Recht in Überschreibung abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['version'] = 2)), 'version'), 'falsche Version abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['format'] = 'andere')), 'format'), 'falsches Format abgelehnt');
t(str_contains($bad($with(function (&$x) { unset($x['adult']); })), 'adult'), '„adult“ ist Pflicht');
t(str_contains($bad($with(fn(&$x) => $x['categories'][1]['channels'][0]['type'] = 'video')), 'type'), 'unbekannter Kanaltyp abgelehnt');
t($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['user_limit'] = 5)) !== '', 'user_limit nur bei Sprachkanälen');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['overwrites'] = [['role' => 'mod', 'allow' => ['ViewChannel'], 'deny' => []]])), 'sync'), 'sync + eigene overwrites abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['channels'][0]['sync'] = true)), 'Kategorie'), 'sync ohne Kategorie abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['overwrites'][0]['deny'][] = 'ViewChannel')), 'allow'), 'Recht in allow und deny abgelehnt');
t($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['slowmode'] = 21601)) !== '' && $bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['slowmode'] = '5')) !== '', 'slowmode 0–21600, nur Zahl');
t($bad($with(fn(&$x) => $x['categories'][1]['channels'][0]['user_limit'] = 100)) !== '', 'user_limit höchstens 99');
t($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['topic'] = str_repeat('a', 1025))) !== '', 'Thema höchstens 1024 Zeichen');
t($bad($with(fn(&$x) => $x['name'] = str_repeat('a', 61))) !== '' && $bad($with(fn(&$x) => $x['name'] = '')) !== '', 'Name 1–60 Zeichen');
t($bad($with(fn(&$x) => $x['description'] = str_repeat('a', 301))) !== '', 'Beschreibung höchstens 300 Zeichen');
t($bad($with(fn(&$x) => $x['author'] = str_repeat('a', 61))) !== '' && str_contains($bad($with(fn(&$x) => $x['author'] = 'me@example.org')), 'E-Mail'), 'Autor höchstens 60 Zeichen, keine E-Mail');
t($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['name'] = str_repeat('a', 101))) !== '', 'Kanalname höchstens 100 Zeichen');
t(str_contains($bad($with(fn(&$x) => $x['roles'][0]['color'] = 'rot')), 'color'), 'Farbe nur #rrggbb');
t(str_contains($bad($with(fn(&$x) => $x['roles'][] = ['key' => 'mod', 'name' => 'Andere'])), 'einmalig'), 'doppelte Rollen-Keys abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['roles'][0]['name'] = '@everyone')), 'everyone'), '„@everyone“ nicht als neue Rolle');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['topic'] = 'Hallo @everyone')), 'everyone'), '@everyone im Thema abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['topic'] = 'siehe https://example.org/x')), 'Adressen'), 'Adresse im Thema abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['description'] = 'Komm auf discord.gg/abc123')), 'Einladungen'), 'Einladung abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['topic'] = 'Webhook discord.com/api/webhooks/1/x')), 'Adressen'), 'Webhook-Adresse abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['topic'] = 'Kanal 123456789012345678')), 'IDs'), 'Discord-ID abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['overwrites'][0]['role'] = '123456789012345678')), 'IDs'), 'Rollen-ID in Überschreibung abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['description'] = 'token: abc')), 'Geheimnis'), 'Geheimnis-Wort abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['topic'] = '<script>x</script>')), '<'), 'HTML/Code abgelehnt');
t($bad($with(fn(&$x) => $x['categories'][0]['channels'][0]['name'] = "a\x01b")) !== '', 'Steuerzeichen abgelehnt');
t($bad($with(function (&$x) { $x['roles'] = array_fill(0, 51, ['key' => 'r', 'name' => 'R']); })) !== '', 'höchstens 50 Rollen');
$rolesOk = array_map(fn($i) => ['key' => 'r' . $i, 'name' => 'Rolle ' . $i, 'permissions' => ['ViewChannel']], range(1, 50));
t($bad($with(function (&$x) use ($rolesOk) { $x['roles'] = $rolesOk; })) === '', '50 Rollen sind erlaubt');
t(str_contains($bad($with(function (&$x) { $x['categories'] = array_fill(0, 51, ['name' => 'K', 'channels' => []]); })), '50'), 'höchstens 50 Kategorien');
t(str_contains($bad($with(function (&$x) { $x['channels'] = array_fill(0, 51, ['name' => 'k', 'type' => 'text']); })), '50'), 'höchstens 50 Kanäle ohne Kategorie');
$big = ['name' => 'K', 'channels' => array_fill(0, 50, ['name' => 'k', 'type' => 'text'])];
t(str_contains($bad($with(function (&$x) use ($big) { $x['categories'] = array_fill(0, 11, $big); })), '500'), 'höchstens 500 Kanäle insgesamt (551)');
t($bad($with(function (&$x) use ($big) { $x['channels'] = []; $x['categories'] = array_fill(0, 10, $big); })) === '', '500 Kanäle sind erlaubt');
t(str_contains($bad($with(function (&$x) { $x['categories'][0]['channels'] = array_fill(0, 51, ['name' => 'k', 'type' => 'text']); })), '50'), 'höchstens 50 Kanäle je Kategorie');
t(str_contains(err(fn() => mkt_validate_package(MKL_KIND, str_repeat(' ', MKT_MAX_BYTES + 1))), '256 KB'), 'Größenlimit 256 KB (Rohtext)');
$fat = $with(function (&$x) { $x['categories'] = []; $x['channels'] = []; for ($i = 0; $i < 50; $i++) { $c = ['name' => 'K' . $i, 'channels' => []]; for ($k = 0; $k < 10; $k++) $c['channels'][] = ['name' => 'k' . $k, 'type' => 'text', 'topic' => str_repeat('ä', 1000)]; $x['categories'][] = $c; } });
t(str_contains($bad($fat), '256 KB'), 'Größenlimit 256 KB (normalisiert)');
t(str_contains(err(fn() => mkt_validate_package(MKL_KIND, 'kein json')), 'JSON') && str_contains(err(fn() => mkt_validate_package(MKL_KIND, '[1,2]')), 'Objekt'), 'kein JSON / Liste abgelehnt');
t(str_contains($bad(['format' => 'ghostnode-discord-layout', 'version' => 1, 'name' => 'Leer', 'adult' => false]), 'leer'), 'leeres Layout abgelehnt');

// ---------- 18+ (adult ↔ nsfw) ----------
$nsfwCh = ['name' => 'nacht', 'type' => 'text', 'nsfw' => true];
t(str_contains($bad($with(function (&$x) use ($nsfwCh) { $x['channels'][] = $nsfwCh; })), 'adult'), 'nsfw-Kanal ohne adult:true abgelehnt');
t(str_contains($bad($with(fn(&$x) => $x['adult'] = true)), 'adult'), 'adult:true ohne nsfw-Kanal abgelehnt');
$adultLayout = $with(function (&$x) use ($nsfwCh) { $x['name'] = 'Nachtleben'; $x['adult'] = true; $x['channels'][] = $nsfwCh; });
t($bad($adultLayout) === '' && mkt_validate_package(MKL_KIND, $enc($adultLayout))['data']['adult'] === true, 'adult:true mit nsfw-Kanal gültig');
t(str_contains($bad($with(fn(&$x) => $x['channels'][0]['name'] = 'nsfw-bilder')), '18+'), '18+-Wort in jugendfreiem Layout abgelehnt');
t(str_contains($bad($with(function (&$x) use ($nsfwCh) { $x['adult'] = true; $x['channels'][] = $nsfwCh; $x['channels'][] = ['name' => 'porn-talk', 'type' => 'text']; })), 'nicht „nsfw“'), 'in 18+-Layout: 18+-Name in Kanal ohne nsfw abgelehnt');
t(str_contains($bad($with(function (&$x) use ($nsfwCh) { $x['adult'] = true; $x['channels'][] = $nsfwCh; $x['description'] = 'Nur für 18+'; })), '18+'), 'in 18+-Layout: 18+-Beschreibung abgelehnt');

// ---------- Hochladen → prüfen → Liste ----------
unrate();
$dang = $with(function (&$x) { $x['name'] = 'Mit Verwaltung'; $x['roles'][] = ['key' => 'admin', 'name' => 'Team', 'permissions' => ['ManageRoles', 'ViewAuditLog']]; $x['categories'][0]['overwrites'][0]['allow'][] = 'ManageChannels'; });
$r1 = mkt_pkg_submit($u('a'), MKL_KIND, $enc($dang), ['tags' => 'server, vorlage']);
t($r1['status'] === 'pending' && $r1['slug'] === 'mit-verwaltung', 'Upload: wartet auf Prüfung wie andere Community-Pakete');
t(!array_filter(mkt_catalog($u('b')), fn($i) => $i['type'] === MKL_KIND) && !mkt_pkg_fetch(MKL_KIND, $r1['slug'], $u('b'), false) && mkt_pkg_fetch(MKL_KIND, $r1['slug'], $u('a'), false), 'wartend: nicht öffentlich, aber für die Einreichende sichtbar');
t(mkl_for_bot($r1['slug'], false) === ['ok' => false, 'error' => 'not_found'], 'wartend: Bot bekommt nichts');
t(err(fn() => mkt_pkg_review((int)mkt_pkg(MKL_KIND, $r1['slug'])['id'], 'approved', '', $u('a'))) !== '', 'ohne market.manage keine Freigabe');
mkt_pkg_review((int)mkt_pkg(MKL_KIND, $r1['slug'])['id'], 'approved', '', $u('mod'));
$cat = array_values(array_filter(mkt_catalog($u('b')), fn($i) => $i['type'] === MKL_KIND));
t(count($cat) === 1 && $cat[0]['name'] === 'Mit Verwaltung' && $cat[0]['icon'] === '🏗', 'freigegeben: im Katalog');
$lay = $cat[0]['extra']['layout'];
t($lay['categories'] === 2 && $lay['channels'] === 6 && $lay['roles'] === 2 && !$lay['adult'] && $lay['dangerous'] === ['ManageRoles', 'ManageChannels', 'ViewAuditLog', 'MuteMembers'], 'Zähler und Abzeichen „Verwaltungsrechte“ (Rollenrechte + allow in Überschreibungen)');
t(str_contains($cat[0]['extra']['tree'], 'Lounge') && $cat[0]['tags'] === ['server', 'vorlage'] && $cat[0]['extra']['official'] === false, 'Katalog: Baum, Tags, nicht offiziell');
t(!in_array('ManageChannels', mkl_dangerous($with(fn(&$x) => $x['categories'][0]['overwrites'][0]['deny'][] = 'ManageChannels')), true), 'gefährliches Recht in deny zählt nicht');
// Bewertung und Meldung wie bei anderen Typen
unrate();
t(mkt_rate($u('b'), MKL_KIND, $r1['slug'], 5) === [5.0, 1] && err(fn() => mkt_rate($u('a'), MKL_KIND, $r1['slug'], 4)) !== '', 'Bewerten (nicht das eigene)');
t(mkt_report($u('b'), MKL_KIND, $r1['slug'], 'broken', 'geht nicht') > 0 && count(mkt_reports()) === 1, 'Melden landet in der Prüf-Warteschlange');
$db->exec('DELETE FROM mkt_reports');
// Offiziell
t(err(fn() => mkl_set_official($r1['slug'], true, $u('a'))) !== '', 'Offiziell markieren: nur mit market.manage');
mkl_set_official($r1['slug'], true, $u('mod'));
t(array_values(array_filter(mkt_catalog($u('b')), fn($i) => $i['type'] === MKL_KIND))[0]['extra']['official'] === true && mkl_list_for_bot(false)[0]['official'] === true, '„Offiziell“-Markierung im Katalog und in der Bot-Liste');
t(err(fn() => mks_flag('official', 'plugin:x', true, $u('mod'))) !== '', 'Start-Flag „official“ nur für Layouts');
mkl_set_official($r1['slug'], false, $u('mod'));
t(array_values(array_filter(mkt_catalog($u('b')), fn($i) => $i['type'] === MKL_KIND))[0]['extra']['official'] === false, 'Markierung wieder entfernt');
// App-Katalog bleibt frei von Layouts
$pi = json_decode(mkt_pkg_index()['index'], true);
t(!array_filter($pi['packages'], fn($p) => $p['kind'] === MKL_KIND) && count(json_decode(mkt_pkg_index(MKL_KIND)['index'], true)['packages']) === 1, 'signierter Paket-Katalog: Layouts nur mit kind=discord-layout');
// Update (neue Fassung)
unrate();
$r1b = mkt_pkg_submit($u('a'), MKL_KIND, $enc($dang), [], $r1['slug']);
t($r1b['slug'] === $r1['slug'] && mkt_pkg(MKL_KIND, $r1['slug'])['rev'] === 2 && mkt_pkg(MKL_KIND, $r1['slug'])['status'] === 'pending', 'Aktualisieren: neue Revision, wieder in der Prüfung');
mkt_pkg_review((int)mkt_pkg(MKL_KIND, $r1['slug'])['id'], 'approved', '', $u('mod'));
t(err(fn() => mkt_pkg_submit($u('b'), MKL_KIND, $enc($dang), [], $r1['slug'])) !== '', 'fremdes Layout nicht aktualisierbar');
// Moderator veröffentlicht sofort
unrate();
$rm = mkt_pkg_submit($u('mod'), MKL_KIND, $enc($with(fn(&$x) => $x['name'] = 'Mod Layout')));
t($rm['status'] === 'approved', 'Prüfer (market.manage) veröffentlichen sofort');

// ---------- 18+: Sichtbarkeit ----------
t(mkl_viewer_adult($u('adult')) === true && mkl_viewer_adult($u('noverify')) === false && mkl_viewer_adult($u('a')) === false && mkl_viewer_adult(null) === false, '18+-Prüfung: nur Verified 18+ mit NSFW-Recht');
unrate();
t(str_contains(err(fn() => mkt_pkg_submit($u('a'), MKL_KIND, $enc($adultLayout))), 'Verified 18+') && str_contains(err(fn() => mkt_pkg_submit($u('noverify'), MKL_KIND, $enc($adultLayout))), 'Verified 18+'), '18+-Layout einreichen: nur mit Verified 18+');
$names0 = fn(?array $viewer) => array_column(array_filter(mkt_catalog($viewer), fn($i) => $i['type'] === MKL_KIND), 'name');
$ra = mkt_pkg_submit($u('adult'), MKL_KIND, $enc($adultLayout), ['tags' => 'nachtleben']);
t($ra['status'] === 'pending', '18+-Layout von Verified-18+-Konto: wartet auf Prüfung');
$raId = (int)mkt_pkg(MKL_KIND, $ra['slug'])['id'];
// Prüfer ohne Verified 18+: sieht nichts vom wartenden 18+-Layout und kann es weder freigeben noch ablehnen noch löschen
$pend = array_merge(mkt_pkgs('pending'), mkt_pkgs('hidden'));
t(in_array($ra['slug'], array_column($pend, 'slug'), true) && !array_filter($pend, fn($p) => !mkl_hidden_from($p, $u('mod'))  && $p['slug'] === $ra['slug']) && array_filter($pend, fn($p) => !mkl_hidden_from($p, $u('amod')) && $p['slug'] === $ra['slug']), 'Prüf-Warteschlange: 18+-Layout nur für Prüfer mit Verified 18+');
t(err(fn() => mkt_pkg_review($raId, 'approved', '', $u('mod'))) !== '' && err(fn() => mkt_pkg_review($raId, 'rejected', 'x', $u('mod'))) !== '' && err(fn() => mkt_pkg_delete($raId, $u('mod'))) !== '' && mkt_pkg(MKL_KIND, $ra['slug'])['status'] === 'pending', 'Prüfer ohne 18+: weder freigeben noch ablehnen noch löschen');
t(mkt_pkg_fetch(MKL_KIND, $ra['slug'], $u('mod'), false) === null && !in_array('Nachtleben', $names0($u('mod')), true), 'Prüfer ohne 18+: kein JSON, nicht im Katalog');
mkt_pkg_review($raId, 'approved', '', $u('amod'));
t(mkt_pkg(MKL_KIND, $ra['slug'])['status'] === 'approved', 'Prüfer mit Verified 18+ gibt das 18+-Layout frei');
$names = fn(?array $viewer) => array_column(array_filter(mkt_catalog($viewer), fn($i) => $i['type'] === MKL_KIND), 'name');
t(!in_array('Nachtleben', $names($u('b')), true) && !in_array('Nachtleben', $names(null), true) && !in_array('Nachtleben', $names($u('noverify')), true) && !in_array('Nachtleben', $names($u('mod')), true), '18+-Layout im Katalog nur für Verified 18+ (nicht Gäste, nicht Prüfer ohne 18+)');
t(in_array('Nachtleben', $names($u('adult')), true), '… Verified 18+ sieht es');
$ad = array_values(array_filter(mkt_catalog($u('adult')), fn($i) => $i['name'] === 'Nachtleben'))[0];
t($ad['extra']['layout']['adult'] === true && !array_filter(mks_highlights($u('adult'))['new'], fn($i) => $i['name'] === 'Nachtleben'), '🔞-Abzeichen; nicht in den Start-Highlights');
t(mkt_pkg_fetch(MKL_KIND, $ra['slug'], $u('b'), false) === null && mkt_pkg_fetch(MKL_KIND, $ra['slug'], null, false) === null && mkt_pkg_fetch(MKL_KIND, $ra['slug'], $u('adult'), false) !== null, 'Download/API: 18+-Layout nur für Verified 18+');
t(!array_filter(json_decode(mkt_pkg_index(MKL_KIND)['index'], true)['packages'], fn($p) => $p['name'] === 'Nachtleben'), 'signierter Katalog enthält nie 18+-Layouts');

// ---------- Bot-Schnittstelle ----------
$call = function (string $a, array $d = []) {
    $body = json_encode($d + ['a' => $a, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
    return botapi_handle($body, botapi_sign($body, T_SECRET));
};
[$c, $g] = $call('layouts.get', ['id' => $r1['slug']]);
t($c === 200 && $g['ok'] === true && $g['adult'] === false && $g['name'] === 'Mit Verwaltung' && $g['version'] === 1 && $g['layout']['format'] === 'ghostnode-discord-layout', 'layouts.get: { ok, layout, adult, dangerous, name, version }');
t($g['dangerous'] === ['ManageRoles', 'ManageChannels', 'ViewAuditLog', 'MuteMembers'], 'layouts.get: gefährliche Rechte gemeldet');
t($g['layout'] === mkt_pkg_data(mkt_pkg(MKL_KIND, $r1['slug'])), 'layouts.get: Layout = gespeicherte, geprüfte Fassung');
[$c, $g] = $call('layouts.get', ['id' => $ra['slug']]);
t($c === 200 && $g === ['ok' => false, 'error' => 'adult'], 'layouts.get: 18+-Layout ohne adult_ok → {ok:false, error:"adult"}');
[$c, $g] = $call('layouts.get', ['id' => $ra['slug'], 'adult_ok' => 'true']);
t($g['error'] === 'adult', 'layouts.get: adult_ok muss genau true sein (kein Text)');
[$c, $g] = $call('layouts.get', ['id' => $ra['slug'], 'adult_ok' => true]);
t($g['ok'] === true && $g['adult'] === true && $g['layout']['adult'] === true && $g['name'] === 'Nachtleben', 'layouts.get: 18+-Layout mit adult_ok:true');
set_setting('discord_nsfw_off', '1');
t($call('layouts.get', ['id' => $ra['slug'], 'adult_ok' => true])[1]['error'] === 'adult' && !array_filter($call('layouts.list', ['adult_ok' => true])[1]['items'], fn($x) => $x['adult']), 'Not-Aus der Webseite: auch mit adult_ok kein 18+-Layout');
set_setting('discord_nsfw_off', '');
t($call('layouts.get', ['id' => 'gibt-es-nicht'])[1] === ['ok' => false, 'error' => 'not_found'] && $call('layouts.get', ['id' => '../x'])[1]['error'] === 'not_found' && $call('layouts.get')[1]['error'] === 'not_found', 'layouts.get: unbekannt / ungültig → not_found');
$wait = mkt_pkg_submit($u('b'), MKL_KIND, $enc($with(fn(&$x) => $x['name'] = 'Wartet noch'))); // pending
t($call('layouts.get', ['id' => $wait['slug']])[1]['error'] === 'not_found', 'layouts.get: nur freigegebene Pakete');
[$c, $l] = $call('layouts.list');
t($c === 200 && $l['ok'] === true && count($l['items']) === 2 && !array_filter($l['items'], fn($x) => $x['adult']) && array_keys($l['items'][0]) === ['id', 'name', 'description', 'author', 'version', 'updated', 'rev', 'rating', 'votes', 'downloads', 'official', 'categories', 'channels', 'roles', 'adult', 'dangerous'], 'layouts.list: freigegebene, ohne 18+');
t(count($call('layouts.list', ['adult_ok' => true])[1]['items']) === 3, 'layouts.list: mit adult_ok auch 18+');
t($call('layouts.list', ['sort' => 'top'])[1]['items'][0]['id'] === $r1['slug'], 'layouts.list: sort=top (beste Bewertung zuerst)');
// Limit 50
$ins = $db->prepare("INSERT INTO mkt_packages (kind, slug, owner, name, description, author, tags, category, signer_fp, data, sha256, size, rev, status, note, downloads, created, updated) VALUES (?, ?, 1, ?, '', '', '[]', '', '', ?, ?, 10, 1, 'approved', '', 0, ?, ?)");
for ($i = 0; $i < 55; $i++) $ins->execute([MKL_KIND, 'bulk-' . $i, 'Bulk ' . $i, $v['json'], $v['sha256'], time() - $i, time() - $i]);
t(count($call('layouts.list')[1]['items']) === 50 && count($call('layouts.list', ['limit' => 3])[1]['items']) === 3 && count($call('layouts.list', ['limit' => 500])[1]['items']) === 50, 'layouts.list: höchstens 50');
t($call('layouts.get', ['id' => 'x'], )[0] === 200 && botapi_handle(json_encode(['a' => 'layouts.get', 'id' => $r1['slug'], 'ts' => time(), 'n' => bin2hex(random_bytes(16))]), str_repeat('A', 43))[0] === 403, 'ohne gültige Signatur → 403');
$db->exec("DELETE FROM mkt_packages WHERE slug LIKE 'bulk-%'");

// ---------- Seite market.php ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = basename(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)); if (!in_array($f, ["market.php", "botapi.php", "admin.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['GN_BOT_SSO_SECRET' => T_SECRET, 'GN_BOT_SSO_URL' => 'https://bot.example']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', array|string|null $post = null, array $headers = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $headers = array_merge($headers, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
unrate();
$rp = mkt_pkg_submit($u('adult'), MKL_KIND, $enc($adultLayout), [], '');   // gleicher Name = neue Fassung von „Nachtleben“
$rp2 = mkt_pkg_submit($u('adult'), MKL_KIND, $enc(array_replace($adultLayout, ['name' => 'Nachtwache'])));
// Meldung zu einem 🔞-Layout: auch über die Meldungs-ID nur für Prüfer mit Verified 18+
$db->prepare("INSERT INTO mkt_reports (kind, ref, user_id, reason, status, created) VALUES (?, ?, ?, 'other', 'open', ?)")->execute([MKL_KIND, $rp2['slug'], $U['adult'], time()]);
$rid = (int)$db->lastInsertId();
$denied = false; try { mkt_report_handle($rid, 'dismiss', '', $u('mod')); } catch (InvalidArgumentException $e) { $denied = true; }
$st = $db->prepare('SELECT status FROM mkt_reports WHERE id = ?'); $st->execute([$rid]); $still = (string)$st->fetchColumn(); $st->closeCursor();
mkt_report_handle($rid, 'dismiss', '', $u('amod'));
$st = $db->prepare('SELECT status FROM mkt_reports WHERE id = ?'); $st->execute([$rid]); $after = (string)$st->fetchColumn(); $st->closeCursor();
t($denied && $still === 'open' && $after === 'dismissed', 'Meldung zu 18+-Layout: Prüfer ohne 18+ kann sie auch per ID nicht bearbeiten, 18+-Prüfer schon');
try {
    $am = req('/admin.php?tab=market', $login('mod')); $aa = req('/admin.php?tab=market', $login('amod'));
    t($am['code'] === 200 && !str_contains($am['body'], 'Nachtwache') && str_contains($aa['body'], 'Nachtwache'), 'Admin → Marktplatz: wartendes 18+-Layout nur für Prüfer mit Verified 18+');
    t(str_contains($aa['body'], 'Discord-Layout') || str_contains($aa['body'], '🏗'), 'Admin: Typ-Symbol 🏗');
    $pg = req('/market.php?type=layouts');
    t($pg['code'] === 200 && str_contains($pg['body'], 'data-type="discord-layout"') && str_contains($pg['body'], 'Discord-Layouts') && str_contains($pg['body'], 'Mit Verwaltung') && str_contains($pg['body'], 'Verwaltungsrechte'), 'market.php: Reiter „Discord-Layouts“, Karte mit Abzeichen „⚠ Verwaltungsrechte“');
    t(str_contains($pg['body'], 'Aufbau ansehen') && str_contains($pg['body'], 'mk-tree') && str_contains($pg['body'], 'JSON (Layout)') , 'market.php: Baum-Vorschau und JSON-Download');
    t(!str_contains($pg['body'], 'Nachtleben') && !str_contains($pg['body'], 'Wartet noch'), 'market.php: Gäste sehen weder 18+- noch wartende Layouts');
    $pb = req('/market.php', $login('b'));
    t(!str_contains($pb['body'], 'Nachtleben') && str_contains($pb['body'], 'data-kindsel="pkg-discord-layout"') && str_contains($pb['body'], 'data-ex-discord-layout='), 'market.php (angemeldet): kein 18+, Einreichen-Auswahl „Discord-Layout“');
    $pad = req('/market.php', $login('adult'));
    t(str_contains($pad['body'], 'Nachtleben') && str_contains($pad['body'], '>18+</span>'), 'market.php: Verified 18+ sieht das 18+-Layout mit „18+“');
    $dl = req('/market.php?api=pkg&kind=discord-layout&id=' . $r1['slug'] . '&dl=1');
    t($dl['code'] === 200 && str_contains($dl['head'], '.discord-layout.json') && hash('sha256', $dl['body']) === mkt_pkg(MKL_KIND, $r1['slug'])['sha256'] && json_decode($dl['body'], true)['name'] === 'Mit Verwaltung', 'JSON-Download: Dateiname, Inhalt = SHA-256');
    t(req('/market.php?api=pkg&kind=discord-layout&id=' . $ra['slug'])['code'] === 404 && req('/market.php?api=pkg&kind=discord-layout&id=' . $ra['slug'], $login('adult'))['code'] === 200, 'JSON-Download: 18+-Layout nur für Verified 18+');
    $ck = req('/market.php?api=pkg_check', $login('b'), ['kind' => 'discord-layout', 'json' => $enc($good)]);
    t($ck['code'] === 200 && $ck['json']['ok'] === true && $ck['json']['name'] === 'GhostNode Test' && str_contains(implode("\n", $ck['json']['summary']), '6 Kanäle'), 'pkg_check: Vorschau-Zeilen');
    $ck2 = req('/market.php?api=pkg_check', $login('b'), ['kind' => 'discord-layout', 'json' => $enc($with(fn(&$x) => $x['bogus'] = 1))]);
    t($ck2['code'] === 400 && str_contains($ck2['json']['error'], 'unbekanntes Feld'), 'pkg_check: Fehler verständlich');
    unrate();
    $sb = req('/market.php?api=pkg_submit', $login('b'), ['kind' => 'discord-layout', 'json' => $enc($with(fn(&$x) => $x['name'] = 'Per Webseite'))]);
    t($sb['code'] === 200 && $sb['json']['status'] === 'pending' && mkt_pkg(MKL_KIND, $sb['json']['slug'])['owner'] === $U['b'], 'pkg_submit über die Webseite (angemeldet)');
    t(req('/market.php?api=pkg_submit', '', ['kind' => 'discord-layout', 'json' => '{}'])['code'] === 400, 'pkg_submit ohne Anmeldung abgelehnt');
    $fl = req('/market.php?api=start_flag', $login('mod'), ['kind' => 'official', 'ref' => 'discord-layout:' . $r1['slug'], 'on' => '1']);
    t($fl['code'] === 200 && isset(mkl_official_set()['discord-layout:' . $r1['slug']]), 'start_flag official über die Webseite (market.manage)');
    $pm = req('/market.php?type=layouts', $login('mod'));
    t(str_contains($pm['body'], '>Offiziell<') && str_contains($pm['body'], 'Offiziell entfernen'), 'market.php: Abzeichen „Offiziell“ + Schalter für Prüfer');
    t(req('/market.php?api=start_flag', $login('b'), ['kind' => 'official', 'ref' => 'discord-layout:' . $r1['slug'], 'on' => '0'])['code'] === 400 && isset(mkl_official_set()['discord-layout:' . $r1['slug']]), 'start_flag ohne market.manage abgelehnt');
    // botapi.php per HTTP
    $body = json_encode(['a' => 'layouts.get', 'id' => $r1['slug'], 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
    $bh = req('/botapi.php', '', $body, ['Content-Type: application/json', 'X-GN-Sig: ' . botapi_sign($body, T_SECRET)]);
    t($bh['code'] === 200 && $bh['json']['ok'] === true && $bh['json']['name'] === 'Mit Verwaltung', 'botapi.php (HTTP): layouts.get');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
    exec('rm -rf ' . escapeshellarg($tmp));
}
echo "\n" . ($n - $fails) . "/$n ok ($engine)\n";
exit($fails ? 1 : 0);
