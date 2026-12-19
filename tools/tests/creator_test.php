<?php
/**
 * Tests für 9.3 „Creator“ (creator.php, creatorboard.php, inc/modules/creator.php, Admin → 🎨 Creator) – nur Testdaten, Testbilder aus GD.
 *   php tools/tests/creator_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/creator_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). Kein echtes VRChat, keine echten Shops. NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gncreator-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/creator_tab.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/nexuslic.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); } catch (Throwable $e) { return $e->getMessage() ?: '!'; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
me_schema();

// ---------- Schema & Registrierung ----------
cr_schema();
$tables = ['creator_pages', 'creator_items', 'creator_links', 'creator_wait', 'creator_stats', 'creator_seen', 'creator_requests', 'creator_offers', 'creator_reports'];
t(!array_diff($tables, db_tables($db)) && setting('creator_schema') === CR_SCHEMA, 'Migration 1: alle Creator-Tabellen angelegt (' . $engine . ')');
t(!array_intersect(['ip', 'agent', 'ua', 'user_agent'], array_merge(db_columns($db, 'creator_stats'), db_columns($db, 'creator_seen'), db_columns($db, 'creator_reports'))), 'Statistik/Meldungen: keine Spalte für IP oder Browser-Kennung');
$GLOBALS['__cr_is'] = []; cr_schema();
t(isset(PERMISSIONS['creator.page'], PERMISSIONS['creator.moderate']) && in_array('creator.moderate', role_permissions(1, true), true), 'Rechte creator.page / creator.moderate, Administratoren haben sie');
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adm, "array_fill_keys(CR_ADMIN_ACTIONS, 'creator.moderate')") && str_contains($adm, 'admin_creator_post') && str_contains($adm, 'CR_ADMIN_TABS') && CR_ADMIN_TABS['creator'][2] === ['creator.moderate', 'creator.verify'], 'Admin-Reiter und Aktionen über guard_post mit Recht creator.moderate');
t(isset(PAGE_DEFAULTS['creator.php'], PAGE_DEFAULTS['creatorboard.php']) && PAGE_DEFAULTS['creatorboard.php'][4] === 'users', 'Seitenregister: creator.php öffentlich, Board nur angemeldet');

// ---------- Testkonten ----------
$tag = bin2hex(random_bytes(3));
$mkrole = function (string $name, array $perms) use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rMember = $mkrole('CrMember', []); $rCreator = $mkrole('CrCreator', ['creator.page']); $rMod = $mkrole('CrMod', ['creator.moderate', 'admin.access']);
$U = [];
foreach (['ana' => $rCreator, 'ben' => $rCreator, 'cara' => $rMember, 'dan' => $rMember, 'eva' => $rMember, 'tagged' => $rMember, 'mod' => $rMod] as $k => $r)
    $U[$k] = auth_create('cr' . $k . $tag, 'Test-Passwort-123!', $r, ($k === 'ana' ? 'Ana <script>x</script>' : 'Cr ' . ucfirst($k)));
$u = fn(string $k) => user_load($U[$k]);

// ---------- Wer ist Creator? ----------
t(cr_is_creator($u('ana')) && !cr_is_creator($u('cara')), 'Recht creator.page macht zum Creator, Mitglied ohne Recht nicht');
// Nexus-Tag „creator“ am verbundenen VRChat-Konto (Testdaten)
$vid = 'usr_' . bin2hex(random_bytes(4)) . '-1111-2222-3333-444444444444';
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$U['tagged'], $vid, 'TagVR', '', time()]);
nl_schema();
nl_db()->prepare('INSERT INTO lic_keys (id, uid, name, roles, iat, exp, updated) VALUES (?, ?, ?, ?, ?, 0, ?)')->execute(['k' . $tag . 'aa', $vid, 'Test', 'creator,beta', time(), time()]);
t(cr_has_tag($U['tagged']) && cr_is_creator($u('tagged')), 'Nexus-Tag „creator“ zählt bei Einstellung „Recht oder Tag“ (Standard)');
cr_settings_save(['on' => 1, 'portfolio' => 1, 'wait' => 1, 'links' => 1, 'stats' => 1, 'board' => 1, 'who' => 'perm']);
t(!cr_is_creator($u('tagged')) && cr_is_creator($u('ana')), 'Einstellung „nur Recht“: Tag reicht nicht mehr');
cr_settings_save(['on' => 1, 'portfolio' => 1, 'wait' => 1, 'links' => 1, 'stats' => 1, 'board' => 1, 'who' => 'all']);
t(cr_is_creator($u('cara')), 'Einstellung „alle“: jedes Konto');
cr_settings_save(['on' => 1, 'portfolio' => 1, 'wait' => 1, 'links' => 1, 'stats' => 1, 'board' => 1, 'who' => 'bogus', 'max_items' => 99999, 'req_day' => -5]);
t(cr_cfg('who') === 'perm_tag' && cr_int('max_items') === 500 && cr_int('req_day') === 1, 'Einstellungen: ungültige Werte → Standard bzw. Grenzen');
cr_settings_save(['on' => 1, 'portfolio' => 1, 'wait' => 1, 'links' => 1, 'stats' => 1, 'board' => 1, 'who' => 'perm_tag', 'req_day' => 3]);
cr_ban_set($U['ben'], true);
t(!cr_is_creator($u('ben')) && cr_banned($U['ben']), 'gesperrtes Konto ist kein Creator');
cr_ban_set($U['ben'], false);
t(cr_is_creator($u('ben')), 'entsperrt wieder Creator');
cr_settings_save(['on' => 0, 'portfolio' => 1, 'wait' => 1, 'links' => 1, 'stats' => 1, 'board' => 1, 'who' => 'perm_tag']);
t(!cr_is_creator($u('ana')) && !cr_on('board'), 'Bereich aus: niemand ist Creator, Board aus');
cr_settings_save(['on' => 1, 'portfolio' => 1, 'wait' => 1, 'links' => 1, 'stats' => 1, 'board' => 1, 'who' => 'perm_tag']);

// ---------- Seite & Adresse ----------
t(err(fn() => cr_slug_set($U['ana'], 'admin')) !== '' && err(fn() => cr_slug_set($U['ana'], 'A!')) !== '', 'Adresse: reservierte und ungültige abgelehnt');
cr_slug_set($U['ana'], 'ana-' . $tag);
t(err(fn() => cr_slug_set($U['ben'], 'ana-' . $tag)) !== '', 'Adresse: schon vergeben (auch gegen Profil-Adressen)');
cr_slug_set($U['ben'], 'ben-' . $tag);
t((int)me_get($U['ana'])['public'] === 0, 'Adresse setzen macht das Profil nicht öffentlich');
$p = cr_page_save($U['ana'], ['enabled' => 1, 'headline' => "Avatare\x00 & Welten\x1b", 'about' => "Zeile1\r\n\n\n\n\nZeile2\u{202E}", 'comm_status' => 'open', 'comm_price' => 'ab 40 €',
    'slots_free' => 150, 'slots_total' => 5, 'wait_open' => 1, 'cats' => 'Kleidung, kleidung, Avatar, X, Shader, a1, a2, a3, a4, a5, a6, a7']);
t($p['headline'] === 'Avatare & Welten' && $p['about'] === "Zeile1\n\nZeile2", 'Texte: Steuerzeichen und Richtungszeichen entfernt, Leerzeilen begrenzt');
t($p['slots_free'] === 5 && $p['slots_total'] === 5 && $p['comm_status'] === 'open', 'Plätze begrenzt (frei ≤ gesamt ≤ 99)');
t($p['custom'][0] === 'Kleidung' && !in_array('kleidung', $p['custom'], true) && !in_array('Avatar', $p['custom'], true) && !in_array('X', $p['custom'], true) && count($p['custom']) === 8, 'eigene Kategorien: ohne Dopplung, ohne feste Namen, min. 2 Zeichen, höchstens 8');
t(cr_live($p), 'Seite mit Adresse + veröffentlicht ist öffentlich');
t(cr_public('ana-' . $tag, null)['name'] === 'Ana <script>x</script>' && cr_public('ben-' . $tag, null) === null, 'öffentliche Seite nur, wenn veröffentlicht');
t(cr_public('ben-' . $tag, $u('ben'))['own'] === true && cr_public('ben-' . $tag, $u('mod')) !== null, 'Entwurf: Besitzer und Moderation sehen die Vorschau');
cr_page_save($U['ben'], ['enabled' => 1, 'wait_open' => 0]);

// ---------- Portfolio / Uploads ----------
$img = function (int $w, int $h, string $type = 'png', string $append = '') use ($tmp): string {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 40, 120, 200));
    $f = $tmp . '/t' . bin2hex(random_bytes(4)) . '.' . $type;
    $type === 'jpg' ? imagejpeg($im, $f, 90) : ($type === 'gif' ? imagegif($im, $f) : imagepng($im, $f));
    imagedestroy($im);
    if ($append !== '') file_put_contents($f, $append, FILE_APPEND);
    return $f;
};
$file = fn(string $f) => ['name' => basename($f), 'tmp_name' => $f, 'error' => UPLOAD_ERR_OK, 'size' => filesize($f)];
$it1 = cr_item_add($U['ana'], $file($img(800, 600, 'png', "<?php system('id'); ?>")), ['category' => 'avatar', 'title' => 'Fuchs <b>'], true);
$raw = (string)file_get_contents(cr_img_dir() . '/' . $it1['file'] . '.f');
t($it1 && in_array($it1['mime'], ['image/webp', 'image/png'], true) && !str_contains($raw, '<?php') && is_file(cr_img_dir() . '/' . $it1['file'] . '.t'), 'PNG mit angehängtem PHP: neu kodiert, Code entfernt, Vorschaubild angelegt');
t(str_starts_with(realpath(cr_img_dir()), realpath(DATA_DIR)) && is_file(cr_img_dir() . '/.htaccess'), 'Bilder liegen im gesperrten Datenordner (nicht im Webroot)');
$it2 = cr_item_add($U['ana'], $file($img(3000, 1500, 'jpg')), ['category' => 'x:Kleidung'], true);
t((int)$it2['w'] === CR_IMG_FULL && (int)$it2['h'] === 1000 && $it2['category'] === 'x:Kleidung', 'großes JPG auf 2000 px verkleinert, eigene Kategorie');
$it3 = cr_item_add($U['ana'], $file($img(200, 200, 'gif')), ['category' => 'nsfw'], true);
t($it3['category'] === 'other' && $it3['mime'] !== 'image/gif', 'unbekannte Kategorie → Sonstiges; GIF wird Standbild');
$svgFile = $tmp . "/x.svg"; file_put_contents($svgFile, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="10" height="10"/></svg>');
t(str_contains(err(fn() => cr_item_add($U["ana"], $file($svgFile), [], true)), 'kein SVG'), 'SVG abgelehnt');
$fake = $tmp . '/fake.png'; file_put_contents($fake, "GIF89a<?php echo 1; ?>");
t(err(fn() => cr_item_add($U['ana'], $file($fake), [], true)) !== '', 'falsches Bild (nur Kopfzeile) abgelehnt');
t(err(fn() => cr_item_add($U['ana'], $file($img(10, 10)), [], true)) !== '', 'zu kleines Bild abgelehnt');
t(err(fn() => cr_item_add($U['ana'], ['name' => 'a.png', 'tmp_name' => $img(100, 100), 'error' => UPLOAD_ERR_OK, 'size' => 1])) === 'Upload fehlgeschlagen.', 'ohne echten Upload (is_uploaded_file) abgelehnt');
set_setting('creator_max_mb', '1');
$big = $tmp . '/big.png'; $im = imagecreatetruecolor(1500, 1500); for ($i = 0; $i < 4000; $i++) imagesetpixel($im, random_int(0, 1499), random_int(0, 1499), random_int(0, 0xffffff)); imagepng($im, $big, 0); imagedestroy($im);
t(filesize($big) > 1048576 && str_contains(err(fn() => cr_item_add($U['ana'], $file($big), [], true)), 'zu groß'), 'Größengrenze (MB) aus den Einstellungen');
set_setting('creator_max_mb', '8'); set_setting('creator_max_items', '3');
t(str_contains(err(fn() => cr_item_add($U['ana'], $file($img(100, 100)), [], true)), 'voll'), 'höchstens N Bilder je Creator');
set_setting('creator_max_items', '60'); set_setting('creator_uploads_day', '3');
t(str_contains(err(fn() => cr_item_add($U['ana'], $file($img(100, 100)), [], true)), 'Heute'), 'Uploads je Tag begrenzt');
set_setting('creator_uploads_day', '30');
cr_item_move($U['ana'], $it3['id'], -1);
t(array_column(cr_items($U['ana']), 'id') === [$it1['id'], $it3['id'], $it2['id']], 'Reihenfolge ändern (▲)');
t(err(fn() => cr_item_move($U['ben'], $it1['id'], 1)) !== '' && err(fn() => cr_item_delete($U['ben'], $it1['id'])) !== '' && err(fn() => cr_item_update($U['ben'], $it1['id'], ['title' => 'x'])) !== '', 'fremde Bilder: verschieben/löschen/ändern verboten');
cr_item_update($U['ana'], $it1['id'], ['title' => 'Fuchs', 'category' => 'x:Gibtsnicht', 'descr' => 'Ein Fuchs']);
t(cr_item($it1['id'])['category'] === 'other' && cr_item($it1['id'])['title'] === 'Fuchs', 'Bild ändern: nur bekannte Kategorien');
cr_page_save($U['ana'], ['enabled' => 1, 'comm_status' => 'open', 'slots_free' => 2, 'slots_total' => 5, 'wait_open' => 1, 'cats' => 'Shader']);
t(cr_item($it2['id'])['category'] === 'other', 'entfernte eigene Kategorie → Bilder unter Sonstiges');
t(cr_item_visible(cr_item($it1['id']), null), 'Bild einer öffentlichen Seite ist sichtbar');
cr_mod_set('item', $it3['id'], true);
t(!cr_item_visible(cr_item($it3['id']), null) && cr_item_visible(cr_item($it3['id']), $u('ana')) && cr_item_visible(cr_item($it3['id']), $u('mod')) && count(cr_items($U['ana'])) === 2, 'ausgeblendetes Bild: nur Besitzer und Moderation');

// ---------- Shop-Links ----------
foreach (['http://shop.example.org', 'javascript:alert(1)', 'https://127.0.0.1/x', 'https://localhost/x', 'https://user:pw@booth.pm/', 'https://booth.pm:8443/', 'https://intra.local/x', 'https://[::1]/', 'https://shop.org/"onmouseover=1', 'ftp://booth.pm', 'https://nodot/']
    as $bad) t(!cr_link_ok($bad), 'Link abgelehnt: ' . $bad);
t(cr_link_ok('https://ana.booth.pm/items/1') && cr_link_ok('https://ko-fi.com/ana'), 'gültige https-Links');
$l1 = cr_link_add($U['ana'], ['url' => 'https://ana.booth.pm/items/1', 'kind' => '', 'label' => 'Mein Booth']);
$l2 = cr_link_add($U['ana'], ['url' => 'https://www.patreon.com/ana', 'kind' => 'nope']);
t($l1['kind'] === 'booth' && $l2['kind'] === 'patreon', 'Shop-Art automatisch aus dem Hostnamen');
t(err(fn() => cr_link_add($U['ana'], ['url' => 'http://ana.example.org'])) !== '', 'http-Link beim Speichern abgelehnt');
t(err(fn() => cr_link_delete($U['ben'], $l1['id'])) !== '', 'fremden Link löschen verboten');
set_setting('creator_max_links', '2');
t(err(fn() => cr_link_add($U['ana'], ['url' => 'https://ana.gumroad.com'])) !== '', 'höchstens N Links');
set_setting('creator_max_links', '10');
cr_link_move($U['ana'], $l2['id'], -1);
t(array_column(cr_links($U['ana']), 'id') === [$l2['id'], $l1['id']], 'Links umsortieren');

// ---------- Warteliste ----------
$cid = $U['ana'];
$p1 = cr_wait_join($cid, $u('cara'), 'Bitte einen Fuchs');
$p2 = cr_wait_join($cid, $u('dan'), '');
$p3 = cr_wait_join($cid, $u('eva'), '');
t($p1 === 1 && $p2 === 2 && $p3 === 3 && cr_wait_join($cid, $u('dan'), 'nochmal') === 2, 'Plätze in Reihenfolge, doppelt eintragen ändert nichts');
t(err(fn() => cr_wait_join($cid, $u('ana'), '')) !== '', 'eigene Warteliste geht nicht');
t(err(fn() => cr_wait_join($U['ben'], $u('cara'), '')) !== '', 'geschlossene Warteliste: kein Eintrag');
cr_wait_leave($cid, $U['cara']);
t(cr_wait_position($cid, $U['dan']) === 1 && cr_wait_position($cid, $U['cara']) === 0, 'verlassen: alle rücken auf');
t(cr_wait_join($cid, $u('cara'), '') === 3, 'wieder eintragen: hinten anstellen');
$list = cr_wait_list($cid);
t(count($list) === 3 && $list[0]['user_id'] === $U['dan'], 'Creator sieht die Liste in Reihenfolge');
t(err(fn() => cr_wait_mark($U['ben'], $list[0]['id'], 'done')) !== '', 'fremder Creator kann nichts markieren');
cr_wait_mark($cid, $list[0]['id'], 'done');
t(cr_wait_position($cid, $U['eva']) === 1 && count(cr_wait_list($cid, true)) === 1, 'erledigt: aus der Warteschlange, in „Erledigt“');
t(err(fn() => cr_wait_mark($cid, $list[1]['id'], 'evil')) !== '', 'unbekannter Status abgelehnt');
set_setting('creator_wait_max', '2');
t(str_contains(err(fn() => cr_wait_join($cid, $u('dan'), '')), 'voll'), 'Warteliste voll');
set_setting('creator_wait_max', '100');
cr_ban_set($U['dan'], true);
t(str_contains(err(fn() => cr_wait_join($cid, $u('dan'), '')), 'gesperrt'), 'gesperrtes Konto kann sich nicht eintragen');
cr_ban_set($U['dan'], false);
t(count(cr_my_waits($U['cara'])) === 1 && cr_my_waits($U['cara'])[0]['pos'] === 2, '„Meine Wartelisten“ mit Platz');
// vom Creator entfernt → nicht sofort wieder eintragen (30 Tage)
$pe = cr_wait_join($cid, $u('dan'), '');
$rowDan = array_values(array_filter(cr_wait_list($cid), fn($w) => $w['user_id'] === $U['dan']))[0];
cr_wait_mark($cid, $rowDan['id'], 'removed');
t($pe > 0 && cr_wait_position($cid, $U['dan']) === 0 && str_contains(err(fn() => cr_wait_join($cid, $u('dan'), '')), 'genommen'), 'vom Creator entfernt: kein sofortiges Wieder-Eintragen');
$db->prepare('UPDATE creator_wait SET updated = ? WHERE id = ?')->execute([time() - CR_WAIT_BLOCK - 10, $rowDan['id']]);
t(cr_wait_join($cid, $u('dan'), '') > 0, 'nach der Sperrfrist wieder möglich');
cr_wait_leave($cid, $U['dan']);
t(cr_mem_ok(1024) && !cr_mem_ok(600 * 1048576) || ini_get('memory_limit') === '-1', 'Speicher-Prüfung für GD (kein fataler Fehler bei Riesenbildern)');

// ---------- Statistik ----------
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';
$sb = cr_stats($cid)['view']['sum'];
t(cr_stat_hit($cid, 'view', 0, null) && !cr_stat_hit($cid, 'view', 0, null), 'Gast zählt einmal am Tag');
t(!cr_stat_hit($cid, 'view', 0, $u('ana')), 'eigene Aufrufe zählen nicht');
t(cr_stat_hit($cid, 'view', 0, $u('cara')) && !cr_stat_hit($cid, 'view', 0, $u('cara')), 'angemeldetes Konto zählt einmal am Tag');
$_SERVER['REMOTE_ADDR'] = '127.0.0.2';
t(cr_stat_hit($cid, 'view', 0, null), 'anderer Gast zählt');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
t(!cr_stat_hit($cid, 'view', 0, null), 'Bot zählt nicht');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Firefox/140.0'; $_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
t(!cr_stat_hit($cid, 'view', 0, null), 'Vorab-Laden (prefetch) zählt nicht');
unset($_SERVER['HTTP_SEC_PURPOSE']); $_SERVER['HTTP_USER_AGENT'] = '';
t(!cr_stat_hit($cid, 'view', 0, null), 'ohne Browser-Kennung zählt nicht');
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
t(cr_stat_hit($cid, 'item', $it1['id'], null) && cr_stat_hit($cid, 'click', $l1['id'], null) && !cr_stat_hit($cid, 'click', $l1['id'], null), 'Bild- und Link-Zähler je Ziel, einmal am Tag');
$s = cr_stats($cid);
t($s['view']['sum'] === $sb + 3 && $s['join']['sum'] >= 3 && $s['item']['sum'] === 1 && $s['click']['sum'] === 1 && count($s['view']['days']) === 30 && isset($s['top']['click'][$l1['id']]), 'Auswertung 30 Tage: Summen, Tagesreihe, beliebteste Links');
$dump = json_encode([$db->query('SELECT * FROM creator_seen')->fetchAll(), $db->query('SELECT * FROM creator_stats')->fetchAll()]);
t(!str_contains($dump, '127.0.0') && !str_contains($dump, 'Firefox') && !str_contains($dump, 'u:' . $U['cara']), 'gespeichert wird keine IP, keine Browser-Kennung, kein Klartext');
$db->prepare('INSERT INTO creator_seen (h, day) VALUES (?, ?)')->execute(['altes' . $tag, '2000-01-01']);
set_setting('creator_salt_day', '2000-01-01');
$oldSalt = setting('creator_salt');
cr_stat_hit($cid, 'view', 0, $u('dan'));
$cnt = $db->prepare('SELECT COUNT(*) FROM creator_seen WHERE day = ?'); $cnt->execute(['2000-01-01']);
$old = (int)$cnt->fetchColumn(); $cnt->closeCursor(); unset($cnt);
t(setting('creator_salt') !== $oldSalt && $old === 0 && setting('creator_salt_day') === date('Y-m-d'), 'neuer Tag: neuer Schlüssel, alte Merk-Hashes gelöscht');
cr_settings_save(['on' => 1, 'portfolio' => 1, 'wait' => 1, 'links' => 1, 'stats' => 0, 'board' => 1, 'who' => 'perm_tag']);
t(!cr_stat_hit($cid, 'view', 0, $u('eva')), 'Statistik aus: nichts wird gezählt');
cr_settings_save(['on' => 1, 'portfolio' => 1, 'wait' => 1, 'links' => 1, 'stats' => 1, 'board' => 1, 'who' => 'perm_tag']);
$svg = cr_chart_svg($s['view']['days'], 'Seitenaufrufe je Tag');
t(str_contains($svg, 'role="img"') && str_contains($svg, '<title id=') && str_contains($svg, '<desc id=') && substr_count($svg, '<rect') === 30, 'Diagramm: inline SVG mit Titel/Beschreibung, 30 Säulen');

// ---------- Auftrags-Board ----------
$good = ['category' => 'avatar', 'title' => 'Fuchs-Avatar', 'budget' => 'bis 80 €', 'descr' => 'Ich suche einen Fuchs-Avatar für PC und Quest mit Kleidung.', 'deadline' => date('Y-m-d', strtotime('+30 days'))];
t(err(fn() => cr_req_create($u('cara'), ['category' => 'nsfw'] + $good)) !== '', 'Board: unbekannte Kategorie abgelehnt');
t(err(fn() => cr_req_create($u('cara'), ['descr' => 'kurz'] + $good)) !== '' && err(fn() => cr_req_create($u('cara'), ['title' => 'x'] + $good)) !== '', 'Board: zu kurze Texte abgelehnt');
t(err(fn() => cr_req_create($u('cara'), ['deadline' => '2001-01-01'] + $good)) !== '' && err(fn() => cr_req_create($u('cara'), ['deadline' => '2026-02-31'] + $good)) !== '' && err(fn() => cr_req_create($u('cara'), ['deadline' => 'morgen'] + $good)) !== '', 'Board: Frist in der Vergangenheit/ungültig abgelehnt');
$r1 = cr_req_create($u('cara'), $good);
$r2 = cr_req_create($u('cara'), ['category' => 'world', 'title' => 'Club-Welt <img src=x onerror=alert(1)>', 'deadline' => ''] + $good);
$r3 = cr_req_create($u('cara'), ['category' => 'art'] + $good);
t(str_contains(err(fn() => cr_req_create($u('cara'), $good)), 'Heute'), 'Board: Rate-Limit Aufträge je Tag');
set_setting('creator_req_day', '50'); set_setting('creator_req_open', '3');
t(str_contains(err(fn() => cr_req_create($u('cara'), $good)), 'offene'), 'Board: höchstens N offene Aufträge je Konto');
set_setting('creator_req_open', '5');
t(count(cr_req_list()) >= 3 && count(cr_req_list('world')) === 1, 'Board: Liste und Filter nach Kategorie');
t(err(fn() => cr_offer_save($u('dan'), $r1, 'Ich kann das gern machen!')) !== '', 'Angebot nur von Creatorn');
t(err(fn() => cr_offer_save($u('cara'), $r1, 'Ich kann das gern machen!')) !== '', 'kein Angebot ohne Creator-Recht (auch nicht von der fragenden Person)');
cr_offer_save($u('ana'), $r1, 'Ich kann das gern machen! Ab 60 €.');
cr_offer_save($u('ana'), $r1, 'Geändert: ab 55 €.');
cr_offer_save($u('ben'), $r1, 'Ich auch, in zwei Wochen.');
$req = cr_req($r1);
t((int)$req['offers'] === 2, 'Angebote: je Creator eins (ändern statt doppelt)');
t(count(cr_offers($req, $u('cara'))) === 2 && count(cr_offers($req, $u('ana'))) === 1 && cr_offers($req, $u('ana'))[0]['message'] === 'Geändert: ab 55 €.' && cr_offers($req, $u('dan')) === [] && count(cr_offers($req, $u('mod'))) === 2,
    'Angebote sehen nur Fragende, Moderation und der jeweilige Creator');
t(cr_offers($req, $u('cara'))[0]['page'] === 'ana-' . $tag, 'Angebot verlinkt die öffentliche Creator-Seite');
t(err(fn() => cr_req_close($u('dan'), $r1)) !== '', 'nur die fragende Person schließt');
cr_req_close($u('cara'), $r3);
t(cr_req($r3)['status'] === 'closed' && !in_array($r3, array_column(cr_req_list(), 'id'), true) && in_array($r3, array_column(cr_req_list('', 100, $U['cara']), 'id'), true), 'geschlossen: nicht mehr in der Liste, aber unter „Meine Aufträge“');
t(err(fn() => cr_offer_save($u('ana'), $r3, 'Noch ein Angebot hier')) !== '', 'geschlossener Auftrag nimmt keine Angebote');
$db->prepare("UPDATE creator_requests SET deadline = '2001-01-01' WHERE id = ?")->execute([$r3]);
cr_req_close($u('cara'), $r3, false);
t(!in_array($r3, array_column(cr_req_list(), 'id'), true) && cr_req($r3)['expired'], 'abgelaufene Frist: nicht in der Liste');
cr_offer_withdraw($u('ben'), $r1);
t((int)cr_req($r1)['offers'] === 1, 'Angebot zurückziehen');
cr_ban_set($U['eva'], true);
t(str_contains(err(fn() => cr_req_create($u('eva'), $good)), 'gesperrt'), 'gesperrtes Konto stellt nichts ein');
cr_ban_set($U['eva'], false);

// ---------- Meldungen & Moderation ----------
t(err(fn() => cr_report($u('cara'), 'request', $r1, 'spam', '')) !== '', 'eigene Inhalte melden geht nicht');
cr_report($u('dan'), 'request', $r2, 'scam', 'komisch');
cr_report($u('dan'), 'request', $r2, 'spam', 'doppelt');
cr_report($u('eva'), 'request', $r2, 'nsfw', '');
cr_report($u('dan'), 'item', $it1['id'], 'copy', '');
$open = cr_reports();
t(count(array_filter($open, fn($r) => $r['kind'] === 'request' && (int)$r['ref'] === $r2)) === 2, 'Meldungen: je Person und Inhalt nur einmal');
t(err(fn() => cr_report($u('dan'), 'request', 999999, 'spam', '')) !== '' && err(fn() => cr_report($u('dan'), 'evil', 1, 'spam', '')) !== '', 'unbekannter Inhalt abgelehnt');
set_setting('creator_reports_day', '2');
t(str_contains(err(fn() => cr_report($u('dan'), 'page', $cid, 'spam', '')), 'Heute'), 'Rate-Limit Meldungen');
set_setting('creator_reports_day', '10');
$rid = array_values(array_filter($open, fn($r) => $r['kind'] === 'request'))[0]['id'];
cr_report_resolve($rid, 'remove', 'testmod');
t(cr_req($r2)['status'] === 'removed' && !in_array($r2, array_column(cr_req_list(), 'id'), true) && count(array_filter(cr_reports(), fn($r) => $r['kind'] === 'request')) === 0, 'Meldung umgesetzt: Auftrag entfernt, alle Meldungen dazu erledigt');
t(err(fn() => cr_req_close($u('cara'), $r2, false)) !== '', 'entfernter Auftrag kann nicht wieder geöffnet werden');
$iid = array_values(array_filter(cr_reports(), fn($r) => $r['kind'] === 'item'))[0]['id'];
cr_report_resolve($iid, 'dismiss', 'testmod');
t(cr_item($it1['id'])['hidden'] === 0 && !cr_reports(), 'Meldung verworfen: Inhalt bleibt');
t(str_contains(admin_creator_post('cr_mod', ['kind' => 'page', 'ref' => $U['ben'], 'remove' => 1]), 'ausgeblendet') && cr_page($U['ben'])['hidden'] === 1 && !cr_live(cr_page($U['ben'])), 'Admin: Creator-Seite ausblenden');
admin_creator_post('cr_mod', ['kind' => 'page', 'ref' => $U['ben'], 'remove' => 0]);
t(err(fn() => admin_creator_post('cr_mod', ['kind' => 'evil', 'ref' => 1])) !== '' && err(fn() => admin_creator_post('cr_nope', [])) !== '', 'Admin: unbekannte Aktionen abgelehnt');
admin_creator_post('cr_mod', ['kind' => 'item', 'ref' => $it1['id'], 'remove' => 1]);
ob_start(); admin_creator_view(); $av = ob_get_clean();
t(str_contains($av, 'Ausgeblendet (') && str_contains($av, 'name="ref" value="' . $it1['id'] . '"') && str_contains($av, 'Wieder zeigen'), 'Admin: ausgeblendete Bilder mit „Wieder zeigen“');
admin_creator_post('cr_mod', ['kind' => 'item', 'ref' => $it1['id'], 'remove' => 0]);
t(cr_item($it1['id'])['hidden'] === 0, 'Admin: Bild wiederhergestellt');
t(str_contains($av, 'Offene Meldungen') && str_contains($av, 'Einstellungen') && str_contains($av, 'sz-xl') && !str_contains($av, '<script>x</script>'), 'Admin-Ansicht: Einstellungen, Meldungen, Seiten – Namen escaped');

// ---------- eingebauter PHP-Server (Seiten, Bilder, Weiterleitung, Herkunft) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (strpos($p, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($p, 13)); echo "ok"; exit; }
$f = ltrim($p, "/"); if (!in_array($f, ["creator.php", "creatorboard.php", "u.php", "admin.php"], true)) { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $method, string $path, $post = null, array $hdr = [], string $jar = ''): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge(['User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'], $hdr)];
    if ($post !== null) $o[CURLOPT_POSTFIELDS] = $post;
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $jar; $o[CURLOPT_COOKIEFILE] = $jar; }
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($tmp, $U): string { $jar = $tmp . '/jar-' . $k; @unlink($jar); req('GET', '/__testlogin/' . $U[$k], null, [], $jar); return $jar; };
$token = fn(string $html) => preg_match('/name="cr_t" value="([0-9a-f]{48})"/', $html, $m) ? $m[1] : '';
try {
    $slug = 'ana-' . $tag;
    $r = req('GET', '/creator.php?u=' . $slug);
    t($r['code'] === 200 && str_contains($r['body'], 'Ana &lt;script&gt;x&lt;/script&gt;') && !str_contains($r['body'], '<script>x</script>'), 'öffentliche Seite: 200, Name escaped');
    t(str_contains($r['body'], 'GhostNode nimmt keine Provision') && str_contains($r['body'], 'creator.php?go=' . $l1['id']) && !str_contains($r['body'], 'ana.booth.pm/items/1"'), 'Shop-Links nur über die Zähl-Weiterleitung, Hinweis „keine Provision“');
    t(str_contains($r['body'], 'nx-masonry') && str_contains($r['body'], 'sz-xl') && str_contains($r['body'], 'cr-lb') && str_contains($r['body'], 'aria-labelledby="crLbT"'), '4er-Raster mit Kartengrößen, Großansicht als Dialog');
    t(stripos($r['head'], 'X-Robots-Tag: noindex') !== false && stripos($r['head'], 'Set-Cookie') === false, 'noindex (Standard), Gäste bekommen kein Cookie');
    t(!str_contains($r['body'], 'creator.php?img=' . $it3['id'] . '&'), 'ausgeblendetes Bild nicht auf der Seite');
    t(req('GET', '/creator.php?u=ben-' . $tag)['code'] === 200 && req('GET', '/creator.php?u=nichtda-' . $tag)['code'] === 404, 'Seite ohne Bilder 200, unbekannte Adresse 404');
    cr_page_save($U['ben'], ['enabled' => 0]);
    t(req('GET', '/creator.php?u=ben-' . $tag)['code'] === 404, 'Entwurf für Gäste 404');
    $r = req('GET', '/creator.php?img=' . $it1['id'] . '&s=t');
    t($r['code'] === 200 && preg_match('#Content-Type: image/(webp|png)#i', $r['head']) && stripos($r['head'], 'nosniff') !== false && stripos($r['head'], "default-src 'none'") !== false, 'Bild: fester Bild-Typ, nosniff, CSP');
    t(req('GET', '/creator.php?img=' . $it3['id'])['code'] === 404 && req('GET', '/creator.php?img=999999')['code'] === 404, 'ausgeblendetes / unbekanntes Bild: 404 für Gäste');
    $ja = $login('ana');
    $r = req('GET', '/creator.php?img=' . $it3['id'], null, [], $ja);
    t($r['code'] === 200 && stripos($r['head'], 'Cache-Control: private, no-store') !== false, 'ausgeblendetes Bild: Besitzerin sieht es (nie in geteilten Caches)');
    $c0 = cr_stats($cid)['click']['sum'];
    $r = req('GET', '/creator.php?go=' . $l1['id'], null, ['User-Agent: Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Neu']);
    t($r['code'] === 302 && str_contains($r['head'], 'Location: https://ana.booth.pm/items/1') && cr_stats($cid)['click']['sum'] === $c0 + 1, 'Weiterleitung: 302 zum gespeicherten Ziel, Klick gezählt');
    t(req('GET', '/creator.php?go=999999')['code'] === 404, 'unbekannter Link: 404 (keine offene Weiterleitung)');
    $i0 = cr_stats($cid)['item']['sum'];
    $r = req('POST', '/creator.php', ['action' => 'hit', 'item' => (string)$it2['id']], ['Origin: http://127.0.0.1:' . $port]);
    t($r['code'] === 204 && cr_stats($cid)['item']['sum'] === $i0 + 1, 'Großansicht zählt den Bild-Aufruf (ohne Anmeldung)');
    t(req('POST', '/creator.php', ['action' => 'hit', 'item' => (string)$it1['id']], ['Origin: https://evil.example'])['code'] === 403, 'Zähl-Aufruf von fremder Herkunft: 403');
    req('POST', '/creator.php', ['action' => 'hit', 'item' => (string)$it3['id']]);
    t(!isset(cr_stats($cid)['top']['item'][$it3['id']]), 'ausgeblendetes Bild wird nicht gezählt');
    // Aktionen: nur angemeldet, mit Formular-Schlüssel, nur von hier
    $r = req('POST', '/creator.php', ['action' => 'link_add', 'url' => 'https://x.booth.pm']);
    t(in_array($r['code'], [302, 403], true) && count(cr_links($cid)) === 2, 'ohne Anmeldung keine Änderung');
    $r = req('POST', '/creator.php', ['action' => 'link_add', 'url' => 'https://x.booth.pm', 'tab' => 'links'], [], $ja);
    t($r['code'] === 303 && count(cr_links($cid)) === 2, 'ohne Formular-Schlüssel (CSRF) keine Änderung');
    $tok = $token(req('GET', '/creator.php?studio=1&tab=links', null, [], $ja)['body']);
    $r = req('POST', '/creator.php', ['action' => 'link_add', 'url' => 'https://x.booth.pm', 'tab' => 'links', 'cr_t' => $tok], ['Origin: https://evil.example'], $ja);
    t($r['code'] === 403 && count(cr_links($cid)) === 2, 'fremde Herkunft: 403');
    $r = req('POST', '/creator.php', ['action' => 'link_add', 'url' => 'https://x.booth.pm', 'tab' => 'links', 'cr_t' => $tok], [], $ja);
    t($tok !== '' && $r['code'] === 303 && count(cr_links($cid)) === 3, 'mit Anmeldung + Schlüssel: Link gespeichert');
    // Upload über HTTP (echter Upload-Weg)
    $r = req('POST', '/creator.php', ['action' => 'item_add', 'tab' => 'portfolio', 'cr_t' => $tok, 'category' => 'world', 'files[0]' => new CURLFile($img(640, 480), 'image/png', 'welt.png'),
        'files[1]' => new CURLFile($svgFile, 'image/svg+xml', 'x.svg')], [], $ja);
    $st = req('GET', '/creator.php?studio=1&tab=portfolio', null, [], $ja);
    t($r['code'] === 303 && count(cr_items($cid, 'world', true)) === 1 && str_contains($st['body'], '1 Bild(er) hinzugefügt') && str_contains($st['body'], 'kein SVG'), 'Upload über das Formular: Bild angenommen, SVG abgelehnt (mit Meldung)');
    $r = req('GET', '/creator.php?u=' . $slug . '&cat=world');
    t($r['code'] === 200 && str_contains($r['body'], 'aria-current="true">🌍 Welt (1)') && substr_count($r['body'], 'class="cr-th"') === 1, 'Filter nach Kategorie');
    $jc = $login('cara');
    $st = req('GET', '/creator.php?studio=1', null, [], $jc);
    t($st['code'] === 200 && str_contains($st['body'], 'Noch keine Creator-Rechte') && !str_contains($st['body'], 'name="address"'), 'Studio ohne Creator-Recht: nur Hinweis');
    $tc = $token(req('GET', '/creator.php?u=' . $slug, null, [], $jc)['body']);
    req('POST', '/creator.php', ['action' => 'item_del', 'id' => (string)$it1['id'], 'tab' => 'portfolio', 'cr_t' => $tc], [], $jc);
    t(cr_item($it1['id']) !== null, 'ohne Creator-Recht kein Löschen fremder Bilder');
    $pg = req('GET', '/creator.php?u=' . $slug, null, [], $jc);
    t(str_contains($pg['body'], 'Du bist auf Platz 2'), 'Warteliste: Person sieht ihren Platz');
    req('POST', '/creator.php', ['action' => 'wait_leave', 'slug' => $slug, 'cr_t' => $tc], [], $jc);
    t(cr_wait_position($cid, $U['cara']) === 0, 'Warteliste verlassen über die Seite');
    // Board
    t(req('GET', '/creatorboard.php')['code'] === 302, 'Board ohne Anmeldung: weiter zur Anmeldung');
    $b = req('GET', '/creatorboard.php?r=' . $r1, null, [], $jc);
    t($b['code'] === 200 && str_contains($b['body'], 'Geändert: ab 55 €.') && str_contains($b['body'], 'Creator-Seite ansehen'), 'Board: Fragende sieht Angebote');
    $jd = $login('dan');
    $b = req('GET', '/creatorboard.php?r=' . $r1, null, [], $jd);
    t($b['code'] === 200 && !str_contains($b['body'], 'Geändert: ab 55 €.') && str_contains($b['body'], 'Angebote sieht nur'), 'Board: andere sehen keine Angebote');
    t(req('GET', '/creatorboard.php?r=' . $r2, null, [], $jd)['code'] === 404, 'Board: entfernter Auftrag 404 für andere');
    $l = req('GET', '/creatorboard.php?cat=world', null, [], $jd);
    t($l['code'] === 200 && !str_contains($l['body'], 'onerror=alert') && str_contains($l['body'], 'nx-masonry'), 'Board-Liste: entfernte fehlen, alles escaped, 4er-Raster');
    $td = $token($l['body']);
    req('POST', '/creatorboard.php', ['action' => 'req_add', 'cr_t' => $td] + $good, [], $jd);
    t(count(cr_req_list('', 100, $U['dan'])) === 1, 'Board: Auftrag über das Formular eingestellt');
    req('POST', '/creatorboard.php', ['action' => 'req_close', 'r' => (string)$r1, 'cr_t' => $td], [], $jd);
    t(cr_req($r1)['status'] === 'open', 'Board: fremden Auftrag schließen geht nicht');
    // Admin-Reiter nur mit Recht
    $jm = $login('mod');
    $a = req('GET', '/admin.php?tab=creator', null, [], $jm);
    t($a['code'] === 200 && str_contains($a['body'], 'Offene Meldungen'), 'Admin-Reiter mit creator.moderate');
    $a = req('GET', '/admin.php?tab=creator', null, [], $jd);
    t(!str_contains($a['body'], 'Offene Meldungen'), 'Admin-Reiter ohne Recht unsichtbar');
    $r = req('POST', '/admin.php', ['action' => 'cr_ban', 'tab' => 'creator', 'user' => (string)$U['cara'], 'ban' => '1'], [], $jd);
    t(!cr_banned($U['cara']), 'Admin-Aktion ohne Recht verweigert');
    // Profilseite verlinkt die Creator-Seite
    me_profile_save($cid, ['public' => 1, 'slug' => $slug, 'bio' => 'Hi', 'pub' => ['bio']]);
    $pu = req('GET', '/u.php?n=' . $slug);
    t($pu['code'] === 200 && str_contains($pu['body'], 'Creator-Seite öffnen'), 'Profil /u/… zeigt die Creator-Seite');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . implode("\n", array_slice(preg_grep('/Accepted|Closing|started/', explode("\n", (string)@file_get_contents($tmp . '/srv.log')), PREG_GREP_INVERT), -30)) . "\n";
}

// ---------- Datenschutz ----------
$ex = cr_export($cid);
t(count($ex['portfolio']) >= 2 && count($ex['links']) === 3 && isset($ex['page']['headline']), 'Datenexport enthält Creator-Daten');
$files = array_map(fn($i) => cr_img_dir() . '/' . $i['file'] . '.f', cr_items($cid, '', true));
cr_user_deleted($cid);
$left = 0; foreach (['creator_pages WHERE user_id', 'creator_items WHERE user_id', 'creator_links WHERE user_id', 'creator_wait WHERE creator_id', 'creator_stats WHERE creator_id', 'creator_offers WHERE user_id'] as $q) { $st = $db->prepare('SELECT COUNT(*) FROM ' . $q . ' = ?'); $st->execute([$cid]); $left += (int)$st->fetchColumn(); $st->closeCursor(); }
t($left === 0 && !array_filter($files, 'is_file'), 'Konto gelöscht: Creator-Daten und Bilddateien weg');
cr_user_deleted($U['cara']);
t(cr_req($r1) === null && (int)$db->query('SELECT COUNT(*) FROM creator_offers WHERE request_id = ' . (int)$r1)->fetchColumn() === 0, 'Konto gelöscht: eigene Aufträge samt Angeboten weg');

// ---------- Quelltext-Regeln ----------
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/creator.php') . file_get_contents(__DIR__ . '/../../creator.php') . file_get_contents(__DIR__ . '/../../creatorboard.php');
t(!str_contains($src, '__test') && str_contains((string)file_get_contents(__DIR__ . '/../../.htaccess'), 'RewriteRule ^c/([A-Za-z0-9][A-Za-z0-9_-]{2,23})/?$ creator.php?u=$1'), 'kein Test-Schalter aus Formulardaten, Kurzadresse /c/<adresse>');
t(!preg_match('/image\/svg|IMAGETYPE_SVG|\.svg[\'"]/i', $src) && !str_contains($src, 'move_uploaded_file'), 'kein SVG erlaubt, Bilder nie unverändert übernommen');
t(!preg_match('/REMOTE_ADDR|client_ip\(\)\s*[,)]\s*\]/', (string)file_get_contents(__DIR__ . '/../../creator.php')) && substr_count($src, 'client_ip()') === 1, 'IP nur im Tages-Hash verwendet');

// ---------- Wörterbuch ----------
$seen = []; $dup = [];
foreach (file(__DIR__ . '/../../assets/i18n/site.tsv', FILE_IGNORE_NEW_LINES) as $line) {
    if ($line === '' || strpos($line, '//') === 0) continue;
    $de = trim(explode("\t", $line)[0]);
    if (isset($seen[$de])) $dup[] = $de; $seen[$de] = 1;
}
t(!$dup, 'site.tsv ohne doppelte Einträge ' . implode(' | ', array_slice($dup, 0, 5)));
foreach (['Auftrags-Board', 'Creator-Studio', 'Warteliste', 'Käufe laufen direkt über die Shops der Creator – GhostNode nimmt keine Provision.', 'Portfolio filtern'] as $k) t(isset($seen[$k]), 'site.tsv: „' . $k . '“ übersetzt');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
