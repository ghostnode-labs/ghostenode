<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die interaktiven Spielkarten des 🎮 GhostGames (Phase 2: inc/modules/gamehub_maps*.php, gamehub.php?map=…, assets/js/gamehub-map.js) – NUR mit Attrappen
 * (selbst gezeichnete Testbilder per GD, Testkonten im Wegwerf-Ordner, kein Netz).
 *   php tools/tests/gamehub_maps_test.php            (SQLite)      ·      php tools/ci/my.php tools/tests/gamehub_maps_test.php   (MySQL/MariaDB)
 * Geprüft: Tabellen/Migration, Prüfregeln (Text, Links, Farbe, Symbol, Koordinaten), Bild-Upload (Typ, Größe, Metadaten, Fremddaten), Rechte, Prüf-Warteschlange,
 * Fortschritt (Konto, Formular, Zurücksetzen), JSON-Import/-Export (Angriffs- und Grenzfälle, Rückgängig), Datenschutz (Export/Löschen), Seite über HTTP (CSRF, Escaping, Bild-Auslieferung, Raster).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngm-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/gamehub_maps_view.php';
require_once $root . '/inc/admin/gamehub_tab.php';
$GLOBALS['__gm_test_upload'] = true;

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $needle = '', string $cls = InvalidArgumentException::class): bool { try { $f(); return false; } catch (Throwable $e) { return $e instanceof $cls && ($needle === '' || mb_stripos($e->getMessage(), $needle) !== false); } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = gh_db(); $sdb = site_db(); $tag = bin2hex(random_bytes(3));
foreach (['discord_nsfw_off' => '0', 'maintenance' => '0', 'maintenance_from' => '', 'maintenance_until' => ''] as $k => $v) set_setting($k, $v);

// ---------- Tabellen, Migration, Dateien ----------
$tables = db_tables($db);
t(count(array_intersect(['maps', 'map_cats', 'map_markers', 'map_found', 'map_imports'], $tables)) === 5, 'neue Tabellen angelegt (' . $engine . ')');
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 2, 'Schema-Version ≥ 2 (Karten-Tabellen aus Version 2, Titelbild-Spalte aus Version 3)');
gh_migrate_v2($db); gh_migrate($db);
t(count(array_intersect(['games', 'cheats', 'watch', 'maps'], db_tables($db))) === 4, 'Migration ist wiederholbar (CREATE … IF NOT EXISTS), alte Tabellen bleiben');
t(!preg_match('/\b(nsfw|adult|18)/i', implode(' ', db_tables($db))), 'keine 18+-Tabellen');
$lv = $root . '/assets/vendor/leaflet-1.9.4';
t(is_file($lv . '/leaflet.js') && is_file($lv . '/leaflet.css') && is_file($lv . '/LICENSE') && is_dir($lv . '/images')
  && hash_file('sha256', $lv . '/leaflet.js') === 'db49d009c841f5ca34a888c96511ae936fd9f5533e90d8b2c4d57596f4e5641a'
  && hash_file('sha256', $lv . '/leaflet.css') === 'a7837102824184820dfa198d1ebcd109ff6d0ff9a2672a074b9a1b4d147d04c6'
  && strpos((string)file_get_contents($lv . '/LICENSE'), 'BSD 2-Clause') === 0, 'Leaflet 1.9.4 selbst gehostet: unverändert (SHA-256), Lizenz BSD-2-Clause liegt daneben');
$tp = (string)file_get_contents($root . '/docs/third-party.md');
t(strpos($tp, 'Leaflet 1.9.4') !== false && strpos($tp, 'db49d009c841f5ca34a888c96511ae936fd9f5533e90d8b2c4d57596f4e5641a') !== false, 'Leaflet in docs/third-party.md dokumentiert');
t(is_file($root . '/docs/gamehub-maps-json.md') && strpos((string)file_get_contents($root . '/docs/gamehub-maps-json.md'), GH_MAP_FORMAT) !== false, 'Format in docs/gamehub-maps-json.md beschrieben');
$js = (string)file_get_contents($root . '/assets/js/gamehub-map.js');
t(!preg_match('/\.innerHTML\s*=|insertAdjacentHTML|document\.write|eval\(/', $js) && strpos($js, 'cdn') === false && !preg_match('~https?://(?!leafletjs\.com)~', $js), 'Kartenskript: kein innerHTML/eval, keine fremden Adressen');
t(!preg_match('~https?://[^"\')]*(tile|openstreetmap|unpkg|cdn)~i', (string)file_get_contents($root . '/inc/modules/gamehub_maps_view.php')), 'Kartenseite nutzt keine Kachel-Server oder CDNs');

// ---------- Konten und Spiele ----------
$role = function (string $name, array $perms) use ($sdb, $tag): int {
    $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$sdb->lastInsertId();
    foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rMember = $role('GMMitglied', []); $rMod = $role('GMModeration', ['gamehub.moderate']);
$U = [];
foreach (['a' => $rMember, 'b' => $rMember, 'c' => $rMember, 'd' => $rMember, 'mod' => $rMod] as $k => $r) {
    $U[$k] = auth_create('gm' . $k . $tag, 'Test-Passwort-123!', $r, 'GM ' . strtoupper($k));
    $sdb->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $U[$k]]);
}
$u = fn(string $k) => user_load($U[$k]);
$resetRate = fn() => array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*') ?: []);
foreach ([1 => 'Testspiel Eins', 2 => 'Testspiel Zwei'] as $q => $title) $db->prepare('INSERT INTO games (qid, title, title_en, norm, n_en, tsort, solo, updated) VALUES (?, ?, ?, ?, ?, ?, 1, 1)')->execute([$q, $title, $title, gh_norm($title), gh_norm($title), gh_norm($title)]);

// ---------- Testbilder (selbst gezeichnet) ----------
$img = function (string $type, int $w, int $h) use ($tmp): string {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 30, 60, 90));
    for ($x = 0; $x < $w; $x += 64) imageline($im, $x, 0, $x, $h, imagecolorallocate($im, 200, 200, 200));
    for ($y = 0; $y < $h; $y += 64) imageline($im, 0, $y, $w, $y, imagecolorallocate($im, 200, 200, 200));
    $f = $tmp . '/img_' . bin2hex(random_bytes(3)) . '.' . $type;
    ob_start(); match ($type) { 'png' => imagepng($im), 'jpg' => imagejpeg($im, null, 85), 'webp' => imagewebp($im, null, 80) }; file_put_contents($f, ob_get_clean()); imagedestroy($im);
    return $f;
};
$up = fn(string $path) => ['name' => basename($path), 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path), 'type' => 'x'];
$png = $img('png', 640, 480);

// ---------- Prüfregeln ----------
t(throws(fn() => gh_map_text('Schau auf www.example.com', 2, 100, 'Der Titel'), 'Links') && throws(fn() => gh_map_text('https://x.test/a', 2, 100, 'Der Titel'), 'Links') && throws(fn() => gh_map_text('[a](b)', 2, 100, 'Der Titel'), 'Links'), 'Texte: Links/Adressen abgelehnt');
t(gh_map_text("Waffenhändler (Shop) – kaufen\u{200B}", 2, 100, 'T') === 'Waffenhändler (Shop) – kaufen' && gh_map_text("a\u{202E}b c", 2, 100, 'T') === 'ab c', 'Texte: Wörter wie Shop/kaufen erlaubt, Richtungs-/Breite-null-Zeichen entfernt');
t(throws(fn() => gh_map_text('x', 2, 100, 'T'), 'kurz') && throws(fn() => gh_map_text(str_repeat('a', 101), 2, 100, 'T'), 'lang'), 'Texte: Mindest-/Höchstlänge');
t(gh_map_text("Zeile1\r\n\r\n\r\n\r\nZeile2\x00\x07", 0, 100, 'B', true) === "Zeile1\n\nZeile2", 'Mehrzeilig: Umbrüche bleiben, Steuerzeichen weg');
t(gh_map_color(' #E8A33D ') === '#e8a33d' && throws(fn() => gh_map_color('red')) && throws(fn() => gh_map_color('#fff')) && throws(fn() => gh_map_color('#12345g')) && throws(fn() => gh_map_color('url(x)')), 'Farbe: nur #rrggbb');
t(gh_map_icon('') === '📍' && gh_map_icon('📦') === '📦' && gh_map_icon('👨‍👩‍👧') === '👨‍👩‍👧' && gh_map_icon('A') === 'A' && throws(fn() => gh_map_icon('<b>')) && throws(fn() => gh_map_icon('abc')) && throws(fn() => gh_map_icon('"')) && throws(fn() => gh_map_icon('a b')) && throws(fn() => gh_map_icon('📦📦📦')), 'Symbol: ein Emoji (auch zusammengesetzt), kein Markup, nicht mehr als 2');
t(gh_map_coord('12', 100, 'x') === 12 && gh_map_coord('12,6', 100, 'x') === 13 && gh_map_coord(0, 100, 'x') === 0 && gh_map_coord(100, 100, 'x') === 100 && gh_map_coord(99.4, 100, 'x') === 99
  && throws(fn() => gh_map_coord(101, 100, 'x'), 'außerhalb') && throws(fn() => gh_map_coord(-1, 100, 'x'), 'außerhalb') && throws(fn() => gh_map_coord('1e3', 1000, 'x')) && throws(fn() => gh_map_coord(NAN, 100, 'x')) && throws(fn() => gh_map_coord(INF, 100, 'x'))
  && throws(fn() => gh_map_coord(true, 100, 'x')) && throws(fn() => gh_map_coord(null, 100, 'x')) && throws(fn() => gh_map_coord([1], 100, 'x')) && throws(fn() => gh_map_coord('', 100, 'x')) && throws(fn() => gh_map_coord('0x10', 100, 'x')) && throws(fn() => gh_map_coord('99999999999', 100, 'x')), 'Koordinaten: Grenzen, NaN/INF, Texte, Listen');
t(throws(fn() => gh_map_source('kurz'), 'Quelle') && gh_map_source('Selbst gezeichnet, CC0 – https://example.org/x') !== '', 'Quelle: Pflicht, Adresse als Text erlaubt (wird nie als Link ausgegeben)');

// ---------- Bild-Upload ----------
$s = gh_map_img_store($up($png));
t($s['w'] === 640 && $s['h'] === 480 && $s['mime'] === 'image/png' && gh_map_file_ok($s['file']) && is_file(gh_map_dir() . '/' . $s['file']) && is_file(DATA_DIR . '/uploads/gamehub/.htaccess'), 'PNG gespeichert (Maße, Dateiname, Zugriffssperre)');
t(!is_dir(DATA_DIR . '/uploads/gamehub/maps') || (decoct(fileperms(gh_map_dir() . '/' . $s['file']) & 0777) === '640'), 'Datei nicht weltweit lesbar');
$j = $img('jpg', 700, 300); $wp = $img('webp', 300, 700);
t(gh_map_img_store($up($j))['mime'] === 'image/jpeg' && gh_map_img_store($up($wp))['mime'] === 'image/webp', 'JPEG und WebP werden angenommen');
// Metadaten und angehängte Fremddaten
$raw = (string)file_get_contents($j);
$exif = "\xFF\xE1" . pack('n', 2 + 6 + 17) . "Exif\0\0GEHEIMGPSMARKER";
file_put_contents($tmp . '/exif.jpg', substr($raw, 0, 2) . $exif . substr($raw, 2) . '<?php system($_GET[0]); ?>');
$se = gh_map_img_store($up($tmp . '/exif.jpg')); $out = (string)file_get_contents(gh_map_dir() . '/' . $se['file']);
t(strpos($out, 'GEHEIMGPSMARKER') === false && strpos($out, '<?php') === false && $se['w'] === 700, 'JPEG: EXIF und angehängter Code werden beim Neukodieren entfernt');
file_put_contents($tmp . '/poly.png', (string)file_get_contents($png) . '<?php evil(); ?>GIF89a');
$sp = gh_map_img_store($up($tmp . '/poly.png')); t(strpos((string)file_get_contents(gh_map_dir() . '/' . $sp['file']), '<?php') === false, 'PNG: angehängte Daten nach IEND entfernt');
file_put_contents($tmp . '/fake.png', '<?php echo 1; ?>'); file_put_contents($tmp . '/fake.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'); file_put_contents($tmp . '/gif.png', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
t(throws(fn() => gh_map_img_store($up($tmp . '/fake.png')), 'PNG, JPEG') && throws(fn() => gh_map_img_store($up($tmp . '/fake.svg')), 'PNG, JPEG') && throws(fn() => gh_map_img_store($up($tmp . '/gif.png')), 'PNG, JPEG'), 'Upload: Text, SVG und GIF in Bild-Verkleidung abgelehnt');
t(throws(fn() => gh_map_img_store($up($img('png', 50, 400))), 'Bildgröße') && throws(fn() => gh_map_img_store($up($img('png', 9000, 100))), 'Bildgröße'), 'Upload: zu klein/zu breit abgelehnt');
$bomb = $tmp . '/bomb.png'; $im = imagecreate(7000, 7000); imagecolorallocate($im, 0, 0, 0); imagepng($im, $bomb, 9); imagedestroy($im);
t(throws(fn() => gh_map_img_store($up($bomb)), 'Pixel'), 'Upload: zu viele Pixel (Dekompressionsbombe) abgelehnt, ohne das Bild zu entpacken');
t(throws(fn() => gh_map_img_store(null), 'wählen') && throws(fn() => gh_map_img_store(['tmp_name' => $png, 'error' => UPLOAD_ERR_INI_SIZE]), 'fehlgeschlagen') && throws(fn() => gh_map_img_store(['tmp_name' => $tmp . '/gibtesnicht.png', 'error' => 0]), 'fehlgeschlagen'), 'Upload: fehlend/Fehlercode/falscher Pfad');
$GLOBALS['__gm_test_upload'] = false;
t(throws(fn() => gh_map_img_store($up($png)), 'fehlgeschlagen'), 'Upload: nur echte HTTP-Uploads (is_uploaded_file)');
$GLOBALS['__gm_test_upload'] = true;
$files0 = count(glob(gh_map_dir() . '/*') ?: []);

// ---------- Karten anlegen und prüfen ----------
$ok = ['name' => 'Nordland', 'source' => 'Selbst gezeichnet (CC0)', 'rights' => '1'];
$resetRate();
t(throws(fn() => gh_map_create(null, 1, $ok, $up($png)), 'anmelden'), 'Karte: nur angemeldet');
t(throws(fn() => gh_map_create($u('a'), 1, ['rights' => ''] + $ok, $up($png)), 'darfst'), 'Karte: Bestätigung „ich darf dieses Bild verwenden“ ist Pflicht');
t(throws(fn() => gh_map_create($u('a'), 1, ['source' => ''] + $ok, $up($png)), 'Quelle') && throws(fn() => gh_map_create($u('a'), 1, ['name' => 'x'] + $ok, $up($png)), 'kurz') && throws(fn() => gh_map_create($u('a'), 99, $ok, $up($png)), 'Spiel'), 'Karte: Quelle, Name und Spiel müssen stimmen');
t(count(glob(gh_map_dir() . '/*') ?: []) === $files0, 'abgelehnte Vorschläge hinterlassen keine Datei');
$m1 = gh_map_create($u('a'), 1, $ok, $up($png));
$mp = gh_map($m1);
t($mp['status'] === 'pending' && (int)$mp['w'] === 640 && $mp['source'] === 'Selbst gezeichnet (CC0)' && (int)$mp['rights'] === 1 && (int)$mp['author'] === $U['a'], 'Vorschlag eines Mitglieds: wartet auf Prüfung (mit Quelle und Bestätigung)');
t(gh_maps_for_game(1) === [] && gh_maps_latest() === [], 'wartende Karte ist nicht öffentlich gelistet');
t(gh_map_visible($mp, $u('a')) && gh_map_visible($mp, $u('mod')) && !gh_map_visible($mp, $u('b')) && !gh_map_visible($mp, null), 'Sichtbarkeit: Einreichende(r) und Moderation, sonst niemand');
$resetRate();
t(throws(fn() => gh_map_create($u('a'), 1, $ok, $up($png)), 'schon'), 'Karte: gleicher Name im selben Spiel nur einmal');
t(throws(fn() => gh_map_moderate($u('a'), $m1, 'approve'), 'fehlt') && throws(fn() => gh_map_moderate(null, $m1, 'approve'), 'anmelden'), 'Karte prüfen: Mitglieder und Gäste dürfen nicht');
t(throws(fn() => gh_map_moderate($u('mod'), $m1, 'reject', ''), 'Grund') && throws(fn() => gh_map_moderate($u('mod'), $m1, 'maybe'), 'Entscheidung'), 'Karte prüfen: Ablehnung braucht Grund, nur approve/reject');
gh_map_moderate($u('mod'), $m1, 'approve');
t(gh_map($m1)['status'] === 'approved' && count(gh_maps_for_game(1)) === 1 && throws(fn() => gh_map_moderate($u('mod'), $m1, 'approve'), 'schon entschieden'), 'Freigabe: Karte erscheint, zweite Entscheidung nicht möglich');
$resetRate();
$m2 = gh_map_create($u('b'), 1, ['name' => 'Südland'] + $ok, $up($j)); $f2 = gh_map($m2)['file'];
gh_map_moderate($u('mod'), $m2, 'reject', 'Quelle unklar');
t(gh_map($m2)['status'] === 'rejected' && gh_map($m2)['file'] === '' && !is_file(gh_map_dir() . '/' . $f2), 'Ablehnung: Bild wird gelöscht, Grund gespeichert');
$resetRate();
$m3 = gh_map_create($u('mod'), 1, ['name' => 'Moderations-Karte'] + $ok, $up($j));
t(gh_map($m3)['status'] === 'approved' && (int)gh_map($m3)['reviewed_by'] === $U['mod'], 'Moderation: Karte sofort freigegeben');
$resetRate();
for ($i = 0; $i < GH_MAP_PROPOSALS_PER_DAY; $i++) { $resetRate(); gh_map_create($u('c'), 2, ['name' => 'K' . $i] + $ok, $up($png)); }
$resetRate();
t(throws(fn() => gh_map_create($u('c'), 2, ['name' => 'Zuviel'] + $ok, $up($png)), 'Heute schon'), 'Tageslimit für Kartenvorschläge');
set_setting('discord_nsfw_off', '1'); $resetRate();
t(throws(fn() => gh_map_create($u('d'), 1, ['name' => 'Panik'] + $ok, $up($png)), 'Not-Aus') && throws(fn() => gh_map_create($u('mod'), 1, ['name' => 'Panik'] + $ok, $up($png)), 'Not-Aus'), 'Panik/Not-Aus sperrt neue Karten (auch für Moderation)');
set_setting('discord_nsfw_off', '0');

// ---------- Kategorien ----------
$resetRate();
t(throws(fn() => gh_map_cat_save($u('a'), $m1, ['name' => 'Truhe', 'color' => '#e8a33d', 'icon' => '📦']), 'fehlt'), 'Kategorie: nur Moderation');
$c1 = gh_map_cat_save($u('mod'), $m1, ['name' => 'Truhe', 'color' => '#E8A33D', 'icon' => '📦']);
$c2 = gh_map_cat_save($u('mod'), $m1, ['name' => 'Händler', 'color' => '#3aa0ff', 'icon' => '🛒']);
t(count(gh_map_cats($m1)) === 2 && gh_map_cats($m1)[$c1]['color'] === '#e8a33d', 'Kategorien angelegt (Farbe normalisiert)');
t(throws(fn() => gh_map_cat_save($u('mod'), $m1, ['name' => 'truhe', 'color' => '#000000', 'icon' => '📦']), 'schon') && throws(fn() => gh_map_cat_save($u('mod'), $m1, ['name' => 'X', 'color' => 'rot', 'icon' => '📦']), 'Farbe') && throws(fn() => gh_map_cat_save($u('mod'), $m1, ['name' => 'X', 'color' => '#000000', 'icon' => '<i>']), 'Symbol'), 'Kategorie: Doppelte, Farbe, Symbol geprüft');
gh_map_cat_save($u('mod'), $m1, ['id' => $c2, 'name' => 'Händler & Shops', 'color' => '#3aa0ff', 'icon' => '🛒']);
t(gh_map_cats($m1)[$c2]['name'] === 'Händler & Shops', 'Kategorie ändern');
$c3 = gh_map_cat_save($u('mod'), $m3, ['name' => 'Truhe', 'color' => '#e8a33d', 'icon' => '📦']);
t(throws(fn() => gh_map_cat_save($u('mod'), $m1, ['id' => $c3, 'name' => 'Q', 'color' => '#e8a33d', 'icon' => '📦']), 'nicht gefunden'), 'Kategorie einer anderen Karte lässt sich nicht über diese ändern');

// ---------- Marker ----------
$mk = ['cat' => $c1, 'title' => 'Versteckte Truhe', 'body' => 'Hinter dem Wasserfall.', 'x' => '120', 'y' => '300'];
$resetRate();
t(throws(fn() => gh_marker_submit(null, $m1, $mk), 'anmelden') && throws(fn() => gh_marker_submit($u('a'), $mp['id'] + 999, $mk), 'Karte nicht') && throws(fn() => gh_marker_submit($u('a'), $m2, $mk), 'Karte nicht'), 'Marker: angemeldet, Karte muss freigegeben sein');
t(throws(fn() => gh_marker_submit($u('a'), $m1, ['cat' => 0] + $mk), 'Kategorie') && throws(fn() => gh_marker_submit($u('a'), $m1, ['cat' => $c3] + $mk), 'Kategorie'), 'Marker: Kategorie Pflicht und aus dieser Karte');
foreach ([['x' => '641'], ['y' => '481'], ['x' => '-1'], ['x' => 'abc'], ['y' => ''], ['title' => 'a'], ['title' => 'siehe www.test.de'], ['body' => 'http://x.y/z'], ['body' => str_repeat('a', 1001)]] as $bad) { $resetRate(); if (!throws(fn() => gh_marker_submit($u('a'), $m1, $bad + $mk))) t(false, 'Marker ungültig angenommen: ' . json_encode($bad)); }
t(true, 'Marker: Koordinaten außerhalb des Bildes, Texte, Links, Längen werden abgelehnt');
$resetRate(); $k1 = gh_marker_submit($u('a'), $m1, $mk);
t(gh_marker($k1)['status'] === 'pending' && gh_markers($m1) === [] && count(gh_marker_queue($m1)) === 1, 'Marker eines Mitglieds: wartet auf Prüfung, nicht öffentlich');
$resetRate(); t(throws(fn() => gh_marker_submit($u('b'), $m1, $mk), 'schon'), 'Marker: gleicher Titel + Position nur einmal');
t(throws(fn() => gh_marker_moderate($u('a'), $k1, 'approve'), 'fehlt') && throws(fn() => gh_marker_moderate($u('mod'), $k1, 'reject', ''), 'Grund'), 'Marker prüfen: Rechte, Ablehnungsgrund');
gh_marker_moderate($u('mod'), $k1, 'approve');
t(count(gh_markers($m1)) === 1 && throws(fn() => gh_marker_moderate($u('mod'), $k1, 'approve'), 'entschieden'), 'Marker freigegeben');
$resetRate(); $k2 = gh_marker_submit($u('mod'), $m1, ['title' => 'Händler am Tor', 'cat' => $c2, 'x' => '640', 'y' => '0', 'spoiler' => '1', 'body' => '']);
t(gh_marker($k2)['status'] === 'approved' && (int)gh_marker($k2)['spoiler'] === 1 && (int)gh_marker($k2)['x'] === 640, 'Moderation: Marker sofort sichtbar (Rand 0/Breite erlaubt, Spoiler)');
$resetRate(); $k3 = gh_marker_submit($u('mod'), $m1, ['title' => 'Abgelehnt', 'cat' => $c1, 'x' => '5', 'y' => '5']);
$resetRate(); $k4 = gh_marker_submit($u('b'), $m1, ['title' => 'Falscher Ort', 'cat' => $c1, 'x' => '9', 'y' => '9']);
gh_marker_moderate($u('mod'), $k4, 'reject', 'Position falsch');
$resetRate(); t(gh_marker_submit($u('b'), $m1, ['title' => 'Falscher Ort', 'cat' => $c1, 'x' => '9', 'y' => '9']) > 0, 'abgelehnter Marker blockiert einen neuen Vorschlag nicht');
t(throws(fn() => gh_map_cat_delete($u('mod'), $c1), 'verwendet') && throws(fn() => gh_map_cat_delete($u('a'), $c1), 'fehlt'), 'Kategorie mit Markern nicht löschbar, nur Moderation');
for ($i = 0; $i < GH_MARKER_PROPOSALS_PER_DAY + 1; $i++) { $resetRate(); try { gh_marker_submit($u('d'), $m1, ['title' => 'Viele ' . $i, 'cat' => $c1, 'x' => (string)(10 + $i), 'y' => '7']); } catch (GhRule $e) { $lim = $e->getMessage(); break; } }
t(isset($lim) && (strpos($lim, 'Heute') !== false || strpos($lim, 'warten') !== false), 'Limits für Marker-Vorschläge je Konto (Tag/wartend)');
set_setting('maintenance', '0');

// ---------- Fortschritt ----------
$mkAll = gh_markers($m1);
t(count($mkAll) === 3 && (int)$mkAll[2]['id'] === $k2, 'Liste: nur freigegebene Marker, nach Kategorie sortiert');
$resetRate();
t(throws(fn() => gh_map_found_set(null, $k1, true), 'anmelden') && throws(fn() => gh_map_found_set($u('a'), 999999, true), 'nicht gefunden') && throws(fn() => gh_map_found_set($u('a'), $k3 + 1000, true)), 'Fortschritt: angemeldet, nur existierende Marker');
$pend = gh_marker_submit($u('c'), $m1, ['title' => 'Wartet noch', 'cat' => $c1, 'x' => '33', 'y' => '33']);
t(throws(fn() => gh_map_found_set($u('a'), $pend, true), 'nicht gefunden'), 'Fortschritt: wartender Marker lässt sich nicht abhaken');
gh_map_found_set($u('a'), $k1, true); gh_map_found_set($u('a'), $k1, true); gh_map_found_set($u('b'), $k2, true);
t(gh_map_found_ids($U['a'], $m1) === [$k1] && gh_map_found_ids($U['b'], $m1) === [$k2] && gh_map_found_ids($U['c'], $m1) === [], 'Häkchen je Konto, doppeltes Abhaken ändert nichts');
$pr = gh_map_progress(gh_markers($m1), gh_map_found_ids($U['a'], $m1));
t($pr['total'] === 3 && $pr['found'] === 1 && $pr['cats'][$c1] === [2, 1] && $pr['cats'][$c2] === [1, 0], 'Fortschritt je Kategorie und gesamt');
gh_map_found_set($u('a'), $k1, false); t(gh_map_found_ids($U['a'], $m1) === [], 'Häkchen zurücknehmen');
$resetRate(); t(gh_map_found_sync($u('a'), $m1, [$k1, $k2, $pend, 999999, 0, -4]) === 2 && count(gh_map_found_ids($U['a'], $m1)) === 2, 'Formular ohne Skript: setzt genau die Häkchen (wartende/fremde Marker ignoriert)');
gh_map_found_sync($u('a'), $m1, [$k2]); t(gh_map_found_ids($U['a'], $m1) === [$k2], 'Formular: nicht angehakte Marker werden abgewählt');
t(throws(fn() => gh_map_found_sync($u('a'), $m2, []), 'Karte nicht'), 'Formular: nur freigegebene Karten');
t(gh_map_reset($u('a'), $m1) === 1 && gh_map_found_ids($U['a'], $m1) === [] && gh_map_found_ids($U['b'], $m1) === [$k2], 'Zurücksetzen löscht nur den eigenen Fortschritt dieser Karte');
t(throws(fn() => gh_map_reset(null, $m1), 'anmelden'), 'Zurücksetzen: nur angemeldet');
$a = $db->query("SELECT COUNT(*) FROM map_found")->fetchColumn(); gh_marker_delete($u('mod'), $k3); t((int)$db->query("SELECT COUNT(*) FROM map_found")->fetchColumn() === (int)$a, 'Marker löschen (Moderation)'); 
t(throws(fn() => gh_marker_delete($u('a'), $k1), 'fehlt'), 'Marker löschen: nur Moderation');

// ---------- JSON-Import / -Export ----------
$doc = fn(array $over = []) => json_encode($over + ['format' => GH_MAP_FORMAT, 'quelle' => 'Test', 'karte' => ['name' => 'Nordland', 'breite' => 640, 'hoehe' => 480],
    'kategorien' => [['name' => 'Ruine', 'farbe' => '#aa3300', 'symbol' => '🏚'], ['name' => 'Truhe']],
    'marker' => [['kategorie' => 'Ruine', 'titel' => 'Alte Ruine', 'beschreibung' => 'Zeile 1', 'x' => 100.4, 'y' => 200, 'spoiler' => true], ['kategorie' => 'truhe', 'titel' => 'Kiste', 'x' => 5, 'y' => 6]]], JSON_UNESCAPED_UNICODE);
$P = fn(string $raw) => gh_mio_plan($raw, $m1);
$pl = $P($doc());
t($pl['new'] === 2 && $pl['dup'] === 0 && $pl['rejected'] === 0 && $pl['cats_new'] === ['Ruine'] && $pl['items'][0]['x'] === 100 && $pl['items'][0]['spoiler'] === 1 && $pl['items'][1]['cat'] === 'Truhe', 'Plan: neue Marker, neue Kategorie „Ruine“, vorhandene „Truhe“ (Groß/Klein egal), Rundung');
t($db->query("SELECT COUNT(*) FROM map_markers WHERE title = 'Alte Ruine'")->fetchColumn() == 0, 'Trockenlauf schreibt nichts');
$bad = [
    'kein JSON' => ['{', 'JSON'], 'Liste statt Objekt' => ['[]', 'Format'], 'falsches Format' => [$doc(['format' => 'x']), 'Format'], 'unbekanntes Feld im Kopf' => [$doc(['evil' => 1]), 'Unbekanntes'],
    'quelle falsch' => [$doc(['quelle' => ['a']]), 'quelle'], 'Maße passen nicht' => [$doc(['karte' => ['breite' => 641, 'hoehe' => 480]]), 'passen nicht'], 'Maße als Text' => [$doc(['karte' => ['breite' => '640', 'hoehe' => 480]]), 'ganze Zahl'],
    'nur Breite' => [$doc(['karte' => ['breite' => 640]]), 'zusammen'], 'kategorien kein Array' => [$doc(['kategorien' => 'x']), 'Liste'], 'Kategorie doppelt' => [$doc(['kategorien' => [['name' => 'A'], ['name' => 'a']]]), 'doppelt'],
    'Kategorie Farbe' => [$doc(['kategorien' => [['name' => 'A', 'farbe' => 'javascript:x']]]), 'Farbe'], 'Kategorie Symbol' => [$doc(['kategorien' => [['name' => 'A', 'symbol' => '<script>']]]), 'Symbol'],
    'Kategorie Feld' => [$doc(['kategorien' => [['name' => 'A', 'css' => 'x']]]), 'unbekanntes'], 'zu viele Kategorien' => [$doc(['kategorien' => array_map(fn($i) => ['name' => 'K' . $i], range(1, 41))]), 'Zu viele'],
    'marker fehlt' => [json_encode(['format' => GH_MAP_FORMAT]), 'Liste'], 'marker Objekt' => [$doc(['marker' => ['a' => 1]]), 'Liste'], 'zu tief' => ['{"format":"gn-gamemap-v1","marker":[],"kategorien":[[[[[[1]]]]]]}', 'tief'],
];
foreach ($bad as $name => [$raw, $needle]) t(throws(fn() => $P($raw), $needle, GhRule::class), 'Import abgelehnt: ' . $name);
t(throws(fn() => $P(str_repeat(' ', GH_MIO_MAX_BYTES + 1)), 'zu groß', GhRule::class) && throws(fn() => $P($doc(['marker' => array_fill(0, GH_MIO_MAX_ROWS + 1, [])])), 'Zu viele', GhRule::class), 'Import: Dateigröße und Zeilenzahl begrenzt');
t(throws(fn() => gh_mio_plan($doc(), $m2), 'freigegebene Karte', GhRule::class) && throws(fn() => gh_mio_plan($doc(), 99999), 'freigegebene Karte', GhRule::class), 'Import: nur in freigegebene Karten');
$rows = ['Zeile ist Liste' => [1, 2], 'x fehlt' => ['kategorie' => 'Truhe', 'titel' => 'Ohne x', 'y' => 1], 'x Text' => ['kategorie' => 'Truhe', 'titel' => 'Text x', 'x' => '5', 'y' => 1] , 'x bool' => ['kategorie' => 'Truhe', 'titel' => 'Bool x', 'x' => true, 'y' => 1],
    'x außerhalb' => ['kategorie' => 'Truhe', 'titel' => 'Weit weg', 'x' => 641, 'y' => 1], 'y negativ' => ['kategorie' => 'Truhe', 'titel' => 'Negativ', 'x' => 1, 'y' => -1], 'Kategorie unbekannt' => ['kategorie' => 'Gibtesnicht', 'titel' => 'Kat', 'x' => 1, 'y' => 1],
    'Titel Zahl' => ['kategorie' => 'Truhe', 'titel' => 123, 'x' => 1, 'y' => 1], 'Titel Link' => ['kategorie' => 'Truhe', 'titel' => 'Gehe zu evil.com/x', 'x' => 1, 'y' => 1], 'Beschreibung Liste' => ['kategorie' => 'Truhe', 'titel' => 'Liste', 'beschreibung' => ['a'], 'x' => 1, 'y' => 1],
    'unbekanntes Feld' => ['kategorie' => 'Truhe', 'titel' => 'Extra', 'x' => 1, 'y' => 1, 'html' => '<b>'], 'spoiler Text' => ['kategorie' => 'Truhe', 'titel' => 'Spoil', 'x' => 1, 'y' => 1, 'spoiler' => 'ja'],
    'Beschreibung zu lang' => ['kategorie' => 'Truhe', 'titel' => 'Lang', 'beschreibung' => str_repeat('a', 1001), 'x' => 1, 'y' => 1]];
$pl = $P($doc(['marker' => array_values($rows)]));
t($pl['new'] === 0 && $pl['rejected'] === count($rows) && count(array_filter($pl['items'], fn($i) => $i['reason'] !== '')) === count($rows), 'Import: alle ' . count($rows) . ' fehlerhaften Zeilen einzeln abgelehnt, mit Grund');
$pl = $P($doc(['marker' => [['kategorie' => 'Truhe', 'titel' => 'Versteckte Truhe', 'x' => 120, 'y' => 300], ['kategorie' => 'Truhe', 'titel' => 'Neu', 'x' => 1, 'y' => 1], ['kategorie' => 'Truhe', 'titel' => 'neu', 'x' => 1.2, 'y' => 1]]]));
t($pl['dup'] === 2 && $pl['new'] === 1, 'Import: Dubletten (vorhanden und innerhalb der Datei, normalisierter Titel) übersprungen');
$xss = '<img src=x onerror=alert(1)>';
$pl = $P($doc(['marker' => [['kategorie' => 'Truhe', 'titel' => $xss, 'beschreibung' => '</script><script>alert(2)</script>', 'x' => 3, 'y' => 3]]]));
t($pl['new'] === 1 && $pl['items'][0]['title'] === $xss, 'Import: Markup bleibt Text (wird nur beim Anzeigen escaped)');
$resetRate();
t(throws(fn() => gh_mio_commit($u('a'), $doc(), $m1), 'fehlt', GhRule::class) && throws(fn() => gh_mio_commit(null, $doc(), $m1), 'anmelden'), 'Import: Mitglieder und Gäste dürfen nicht');
t(throws(fn() => gh_mio_undo($u('a'), 1), 'fehlt', GhRule::class), 'Import rückgängig: nur Moderation');
$rep = gh_mio_commit($u('mod'), $doc(), $m1);
t($rep['new'] === 2 && $rep['import_id'] > 0 && count(gh_map_cats($m1)) === 3 && (int)$db->query("SELECT COUNT(*) FROM map_markers WHERE import_id = " . (int)$rep['import_id'] . " AND status = 'pending'")->fetchColumn() === 2, 'Import: 2 Marker in der Warteschlange, Kategorie „Ruine“ angelegt');
$rep2 = gh_mio_commit($u('mod'), $doc(), $m1, true);
t($rep2['new'] === 0 && $rep2['dup'] === 2, 'zweiter Import derselben Datei: alles doppelt (idempotent)');
$rep3 = gh_mio_commit($u('mod'), $doc(['marker' => [['kategorie' => 'Truhe', 'titel' => 'Direkt sichtbar', 'x' => 77, 'y' => 78]]]), $m1, true);
t($rep3['new'] === 1 && (int)$db->query("SELECT COUNT(*) FROM map_markers WHERE import_id = " . (int)$rep3['import_id'] . " AND status = 'approved'")->fetchColumn() === 1, 'Import mit „Direkt freigeben“');
$ex = json_decode((string)gh_mio_export($m1), true);
t($ex['format'] === GH_MAP_FORMAT && $ex['karte']['breite'] === 640 && count($ex['marker']) === 3 && $ex['marker'][0]['kategorie'] !== '' && count($ex['kategorien']) === 3 && !isset($ex['marker'][0]['id']) && !str_contains(json_encode($ex), 'author'), 'Export: nur freigegebene Marker, gültiges Format, keine Konten');
t(gh_mio_plan(json_encode($ex), $m1)['new'] === 0, 'Export lässt sich unverändert wieder prüfen (alles doppelt)');
t(gh_mio_export($m2) === null && gh_mio_export(99999) === null, 'Export: nur freigegebene Karten');
$imp = $db->query("SELECT COUNT(*) FROM map_markers WHERE import_id = " . (int)$rep['import_id'])->fetchColumn();
gh_map_found_set($u('b'), $k1, true);
t(gh_mio_undo($u('mod'), $rep['import_id']) === (int)$imp && throws(fn() => gh_mio_undo($u('mod'), $rep['import_id']), 'schon', GhRule::class), 'Import rückgängig: seine Marker weg, zweites Mal nicht möglich');
// Limit je Karte
$db->exec("UPDATE maps SET id = id WHERE id = 0");
$tmpl = $doc(['marker' => array_map(fn($i) => ['kategorie' => 'Truhe', 'titel' => 'Masse ' . $i, 'x' => $i % 600, 'y' => intdiv($i, 600)], range(0, 59))]);
t(gh_mio_plan($tmpl, $m1)['new'] === 60, 'Import: 60 Marker geplant');
// ---------- Datenschutz ----------
$resetRate(); $uidX = $U['d']; gh_map_found_set($u('d'), $k1, true);
$exp = gh_export_user($uidX);
t(count($exp['maps']['found']) === 1 && count($exp['maps']['markers']) >= 1, 'Export „Meine Daten“: Fortschritt und eigene Marker');
$resetRate(); $mD = gh_map_create($u('d'), 2, ['name' => 'Datenschutz-Karte'] + $ok, $up($png)); $fD = gh_map($mD)['file'];
gh_delete_user($uidX);
t(gh_map_found_ids($uidX, $m1) === [] && gh_map($mD) === null && !is_file(gh_map_dir() . '/' . $fD) && (int)$db->query("SELECT COUNT(*) FROM map_markers WHERE author = $uidX AND status <> 'approved'")->fetchColumn() === 0, 'Konto gelöscht: Häkchen, wartende Karten (samt Bild) und Marker weg');
gh_delete_user($U['mod']);
t((int)$db->query("SELECT COUNT(*) FROM maps WHERE author = {$U['mod']}")->fetchColumn() === 0 && gh_map($m3) !== null && (int)gh_map($m3)['author'] === 0, 'Freigegebene Karten bleiben ohne Namen (Konto 0)');
$U['mod'] = auth_create('gmmod2' . $tag, 'Test-Passwort-123!', $rMod, 'GM MOD2');

// ---------- Seite über HTTP ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if (!in_array($f, ["gamehub.php", "admin.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function http(string $method, string $path, string $jar = '', array $post = [], array $hdr = [], bool $csrfHdr = true): array {
    global $port;
    if ($csrfHdr) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr];
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $jar; $o[CURLOPT_COOKIEFILE] = $jar; }
    if ($method === 'POST') $o[CURLOPT_POSTFIELDS] = $post;   // Feld-Liste (auch mit CURLFile → multipart)
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; http('GET', '/__testlogin/' . $U[$k], $jar); return $jar; };
$token = fn(string $html) => preg_match('/name="_t" value="([0-9a-f]{48})"/', $html, $m) ? $m[1] : '';
$origin = ['Origin: http://127.0.0.1:' . $port];
$resetRate();
try {
    // Karte freundlich vorbereiten: Marker mit Markup im Titel
    $resetRate(); gh_marker_submit($u('mod'), $m1, ['title' => '<script>alert(9)</script> & "x"', 'body' => "</script><b>fett</b>\nZeile", 'cat' => $c1, 'x' => '200', 'y' => '200']);
    $r = http('GET', '/gamehub.php?map=' . $m1);
    $b = $r['body'];
    t($r['code'] === 200 && str_contains($b, 'nx-masonry') && preg_match('/cm-card sz-(s|m|l|xl)/', $b) && str_contains($b, 'assets/vendor/leaflet-1.9.4/leaflet.js') && str_contains($b, 'assets/js/gamehub-map.js') && str_contains($b, 'id="gh-map"'), 'Kartenseite: 4er-Raster, eigenes Leaflet und Skript, Kartenfläche');
    t(!preg_match('~<(script|link)[^>]+(src|href)="https?://~i', $b) && !preg_match('~<img[^>]+src="https?://~i', $b), 'Kartenseite: nichts von fremden Servern');
    t(!str_contains($b, '<script>alert(9)') && !str_contains($b, '<b>fett</b>') && str_contains($b, '&lt;script&gt;alert(9)'), 'Liste: Titel und Beschreibung escaped');
    preg_match('~<script type="application/json" id="gh-map-data">(.*?)</script>~s', $b, $mm);
    $jd = json_decode($mm[1] ?? '', true);
    t(is_array($jd) && $jd['id'] === $m1 && $jd['w'] === 640 && count($jd['markers']) >= 3 && !str_contains($mm[1], '<') && !str_contains($mm[1], '</script') && in_array('<script>alert(9)</script> & "x"', array_column($jd['markers'], 't'), true), 'JSON-Block: gültig, kein „<“ (kein Ausbruch aus dem Skript-Element), Text unverändert');
    t(str_contains($b, '<caption') && str_contains($b, 'scope="col"') && preg_match('/<input type="checkbox" class="gh-fchk" name="f_\d+"[^>]+aria-label="Gefunden:/', $b) && str_contains($b, 'details class="gh-spoil"'), 'Liste: Tabelle mit Beschriftung, beschriftete Häkchen, Spoiler eingeklappt');
    t(str_contains($b, 'Fortschritt') && str_contains($b, '<progress') && str_contains($b, 'nur in diesem Browser'), 'Gast: Fortschrittsanzeige und Hinweis auf lokalen Speicher');
    t(!str_contains($b, 'name="map_found_sync"') && !str_contains($b, 'value="marker_submit"') && !str_contains($b, 'id="moderation"'), 'Gast: keine Formulare, keine Moderation');
    t(str_contains($b, 'Quelle') && str_contains($b, 'Selbst gezeichnet (CC0)') && !str_contains($b, 'href="Selbst'), 'Quelle/Lizenz wird gezeigt (als Text)');
    t(str_contains($r['head'], 'Content-Security-Policy') && str_contains($r['head'], "object-src 'none'"), 'CSP-Kopf gesetzt');
    foreach (['/gamehub.php?map[]=1', '/gamehub.php?mapimg[]=1', '/gamehub.php?mapexport[]=1'] as $arr) { $r = http('GET', $arr); if (str_contains($r['body'], 'Warning') || str_contains($r['body'], 'Fatal')) t(false, 'Liste statt Zahl: ' . $arr); }
    t(http('GET', '/gamehub.php?map=999999')['code'] === 404 && http('GET', '/gamehub.php?map=abc')['code'] === 404 && http('GET', '/gamehub.php?map=' . $m2)['code'] === 404, 'unbekannte/abgelehnte Karte: 404');
    $r = http('GET', '/gamehub.php?mapimg=' . $m1);
    t($r['code'] === 200 && str_contains($r['head'], 'Content-Type: image/png') && str_contains($r['head'], 'nosniff') && str_contains($r['head'], "default-src 'none'") && str_contains($r['head'], 'Cross-Origin-Resource-Policy') && str_contains($r['head'], 'public') && strlen($r['body']) === filesize(gh_map_dir() . '/' . gh_map($m1)['file']) && str_starts_with($r['body'], "\x89PNG"), 'Kartenbild: richtiger Content-Type, nosniff, CSP, Cache öffentlich');
    t(http('GET', '/gamehub.php?mapimg=' . $m2)['code'] === 404 && http('GET', '/gamehub.php?mapimg=0')['code'] === 404, 'Kartenbild: abgelehnte/unbekannte → 404');
    $resetRate(); $mPend = gh_map_create($u('a'), 2, ['name' => 'HTTP-Wartend'] + $ok, $up($png));
    t(http('GET', '/gamehub.php?mapimg=' . $mPend)['code'] === 404 && http('GET', '/gamehub.php?map=' . $mPend)['code'] === 404, 'wartende Karte: für Gäste weder Bild noch Seite');
    $ja = $login('a'); $jb = $login('b'); $jm = $login('mod');
    $r = http('GET', '/gamehub.php?mapimg=' . $mPend, $ja); $r2 = http('GET', '/gamehub.php?mapimg=' . $mPend, $jb); $r3 = http('GET', '/gamehub.php?mapimg=' . $mPend, $jm);
    t($r['code'] === 200 && $r2['code'] === 404 && $r3['code'] === 200 && str_contains($r['head'], 'no-store'), 'wartendes Kartenbild: nur Einreichende(r) und Moderation, nicht zwischenspeicherbar');
    $r = http('GET', '/gamehub.php?mapexport=' . $m1);
    t($r['code'] === 200 && str_contains($r['head'], 'application/json') && str_contains($r['head'], 'attachment') && str_contains($r['head'], 'nosniff') && json_decode($r['body'], true)['format'] === GH_MAP_FORMAT, 'Export: für Gäste, JSON als Download');
    t(http('GET', '/gamehub.php?mapexport=' . $m2)['code'] === 404, 'Export wartender/abgelehnter Karte: 404');
    $r = http('GET', '/gamehub.php?g=Q1');
    t($r['code'] === 200 && str_contains($r['body'], 'Interaktive Karten') && str_contains($r['body'], 'gamehub.php?map=' . $m1) && !str_contains($r['body'], 'HTTP-Wartend') && !str_contains($r['body'], 'karte-form'), 'Spielseite: Kartenliste, Gast sieht kein Formular');
    $r = http('GET', '/gamehub.php');
    t($r['code'] === 200 && str_contains($r['body'], 'Interaktive Karten') && str_contains($r['body'], 'gamehub.php?map=' . $m1), 'Startseite: Karte „Interaktive Karten“');
    // Angemeldet
    $r = http('GET', '/gamehub.php?map=' . $m1, $ja); $tk = $token($r['body']); $jd = null;
    t($tk !== '' && str_contains($r['body'], 'name="_csrf"') && str_contains($r['body'], 'value="map_found_sync"') && str_contains($r['body'], 'value="marker_submit"') && str_contains($r['body'], 'id="mk-x"') && !str_contains($r['body'], 'id="moderation"'), 'Mitglied: Formulare mit beiden Schlüsseln, Marker-Vorschlag, keine Moderation');
    $ids = array_map('intval', array_column(array_filter(gh_markers($m1), fn($k) => true), 'id'));
    $one = $ids[0];
    $post = ['action' => 'map_found', 'ajax' => '1', 'm' => (string)$one, 'on' => '1', '_t' => $tk];
    $r = http('POST', '/gamehub.php', $ja, $post, $origin, false);
    t($r['code'] === 403, 'Abhaken ohne CSRF-Kopf/-Feld: 403');
    $r = http('POST', '/gamehub.php', $ja, ['_t' => ''] + $post, $origin);
    t($r['code'] === 403, 'Abhaken ohne Formular-Schlüssel (_t): 403');
    $r = http('POST', '/gamehub.php', $ja, $post, ['Origin: https://evil.example']);
    t($r['code'] === 403, 'Abhaken von fremder Herkunft: 403');
    $r = http('POST', '/gamehub.php', '', $post, $origin);
    t(in_array($r['code'], [302, 303, 400, 403], true) && gh_map_found_ids($U['a'], $m1) === [], 'Abhaken als Gast per POST: nichts gespeichert');
    $r = http('POST', '/gamehub.php', $ja, $post, $origin);
    $j2 = json_decode($r['body'], true);
    t($r['code'] === 200 && ($j2['ok'] ?? false) === true && str_contains($r['head'], 'application/json') && gh_map_found_ids($U['a'], $m1) === [$one], 'Abhaken (ajax): JSON-Antwort, im Konto gespeichert');
    $r = http('POST', '/gamehub.php', $ja, ['m' => (string)$pend, 'on' => '1'] + $post, $origin);
    t($r['code'] === 400 && (json_decode($r['body'], true)['ok'] ?? true) === false, 'Abhaken eines wartenden Markers: 400 mit Fehlertext');
    $r = http('GET', '/gamehub.php?map=' . $m1, $ja);
    t(preg_match('/<tr data-id="' . $one . '" class="is-found">.*?checked/s', $r['body']) === 1 && str_contains($r['body'], '1 / 3') , 'Seite zeigt gespeicherten Fortschritt (Häkchen, 1 / 3)');
    // Formular ohne Skript
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'map_found_sync', 'map' => (string)$m1, '_t' => $tk, 'f_' . $ids[1] => '1', 'f_999999' => '1', 'back' => 'gamehub.php?map=' . $m1 . '#liste'], $origin);
    t($r['code'] === 303 && str_contains($r['head'], 'gamehub.php?map=' . $m1) && gh_map_found_ids($U['a'], $m1) === [$ids[1]], 'Formular ohne Skript: setzt die Häkchen, Weiterleitung zurück auf die Karte');
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'map_found_sync', 'map' => (string)$m1, '_t' => $tk, 'f_x' => '1', 'back' => 'https://evil.example/'], $origin);
    t($r['code'] === 303 && !str_contains($r['head'], 'evil.example'), 'Rücksprung nur auf gamehub.php (keine offene Weiterleitung)');
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'map_reset', 'map' => (string)$m1, '_t' => $tk], $origin);
    t($r['code'] === 303 && gh_map_found_ids($U['a'], $m1) === [], 'Zurücksetzen über die Seite');
    $r = http('GET', '/gamehub.php?map=' . $m1, $ja); $r = str_contains($r['body'], 'data-confirm="Den Fortschritt dieser Karte wirklich zurücksetzen');
    t($r, 'Zurücksetzen fragt vorher nach (data-confirm)');
    // Marker vorschlagen über die Seite
    $resetRate();
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'marker_submit', 'map' => (string)$m1, '_t' => $tk, 'cat' => (string)$c1, 'title' => 'HTTP-Marker', 'body' => 'ok', 'x' => '10', 'y' => '20'], $origin);
    t($r['code'] === 303 && (int)$db->query("SELECT COUNT(*) FROM map_markers WHERE title = 'HTTP-Marker' AND status = 'pending'")->fetchColumn() === 1, 'Marker-Vorschlag über die Seite: wartet auf Prüfung');
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'marker_moderate', 'id' => (string)$db->query("SELECT id FROM map_markers WHERE title = 'HTTP-Marker'")->fetchColumn(), 'decision' => 'approve', '_t' => $tk], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM map_markers WHERE title = 'HTTP-Marker' AND status = 'approved'")->fetchColumn() === 0, 'Marker freigeben per POST als Mitglied: nichts passiert (Rechte)');
    foreach (['cat_save' => ['name' => 'Evil', 'color' => '#000000'], 'map_remove' => [], 'mio_check' => ['json' => '{}'], 'marker_delete' => ['id' => '1'], 'map_moderate' => ['id' => (string)$mPend, 'decision' => 'approve']] as $act => $extra)
        http('POST', '/gamehub.php', $ja, ['action' => $act, 'map' => (string)$m1, '_t' => $tk] + $extra, $origin);
    t(count(gh_map_cats($m1)) === 3 && gh_map($m1)['status'] === 'approved' && gh_map($mPend)['status'] === 'pending', 'Moderations-Aktionen per POST als Mitglied: wirkungslos');
    // Hochladen über die Seite (echte multipart-Anfrage)
    $r = http('GET', '/gamehub.php?g=Q2', $ja); $tk = $token($r['body']);
    t(str_contains($r['body'], 'karte-form') && str_contains($r['body'], 'name="rights"') && str_contains($r['body'], 'name="source"') && str_contains($r['body'], 'enctype="multipart/form-data"'), 'Spielseite (angemeldet): Formular mit Quelle und Rechte-Bestätigung');
    $resetRate(); $sdb->exec("DELETE FROM audit_log WHERE 1=0");
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'map_create', 'g' => 'Q2', '_t' => $tk, 'name' => 'HTTP-Upload', 'source' => 'Eigenes Werk', 'rights' => '1', 'image' => new CURLFile($img('png', 300, 200), 'image/png', 'x.png')], $origin);
    $up1 = $db->query("SELECT * FROM maps WHERE name = 'HTTP-Upload'")->fetch(PDO::FETCH_ASSOC);
    t($r['code'] === 303 && $up1 && $up1['status'] === 'pending' && (int)$up1['w'] === 300, 'Hochladen (multipart): Vorschlag wartet auf Prüfung');
    $resetRate();
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'map_create', 'g' => 'Q2', '_t' => $tk, 'name' => 'HTTP-Fake', 'source' => 'Eigenes Werk', 'rights' => '1', 'image' => new CURLFile($tmp . '/fake.svg', 'image/png', 'x.png')], $origin);
    t($r['code'] === 303 && !$db->query("SELECT 1 FROM maps WHERE name = 'HTTP-Fake'")->fetchColumn(), 'Hochladen einer SVG-Datei mit Bild-Typ: abgelehnt');
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'map_create', 'g' => 'Q2', '_t' => $tk, 'name' => 'HTTP-Ohne', 'source' => 'Eigenes Werk', 'image' => new CURLFile($img('png', 300, 200), 'image/png', 'x.png')], $origin);
    t(!$db->query("SELECT 1 FROM maps WHERE name = 'HTTP-Ohne'")->fetchColumn(), 'Hochladen ohne Rechte-Bestätigung: abgelehnt');
    // Moderation
    $jm = $login('mod'); $r = http('GET', '/gamehub.php?map=' . $m1, $jm); $tkm = $token($r['body']);
    t(str_contains($r['body'], 'id="moderation"') && str_contains($r['body'], 'value="cat_save"') && str_contains($r['body'], 'value="mio_check"') && str_contains($r['body'], 'gn-gamemap-v1'), 'Moderation: Bereich mit Kategorien und Import/Export');
    $r = http('GET', '/gamehub.php', $jm);
    t(str_contains($r['body'], 'HTTP-Upload') && str_contains($r['body'], 'value="map_moderate"') && str_contains($r['body'], 'gamehub.php?mapimg=' . $up1['id']) && str_contains($r['body'], 'Quelle/Lizenz laut Einreichung'), 'Prüf-Karte der Startseite: Kartenvorschlag mit Vorschau, Quelle und Entscheidung');
    $r = http('POST', '/gamehub.php', $jm, ['action' => 'map_moderate', 'id' => $up1['id'], 'decision' => 'approve', '_t' => $tkm], $origin);
    t(gh_map((int)$up1['id'])['status'] === 'approved', 'Moderation gibt Kartenvorschlag über die Seite frei');
    // Import über die Seite
    $json = $doc(['marker' => [['kategorie' => 'Truhe', 'titel' => 'HTTP-Import', 'x' => 50, 'y' => 60]]]);
    $r = http('POST', '/gamehub.php', $jm, ['action' => 'mio_check', 'map' => (string)$m1, '_t' => $tkm, 'json' => $json], $origin);
    $r = http('GET', '/gamehub.php?map=' . $m1, $jm);
    t(str_contains($r['body'], '1 neu') && preg_match('/name="token" value="([0-9a-f]{32})"/', $r['body'], $tm) === 1, 'Import: Vorschau zeigt „1 neu“ und bietet „Importieren“ an');
    $r = http('POST', '/gamehub.php', $jm, ['action' => 'mio_run', 'map' => (string)$m1, 'token' => 'x' . substr($tm[1], 1), '_t' => $tkm], $origin);
    t(!$db->query("SELECT 1 FROM map_markers WHERE title = 'HTTP-Import'")->fetchColumn(), 'Import mit falschem Vorschau-Schlüssel: nichts übernommen');
    $r = http('POST', '/gamehub.php', $jm, ['action' => 'mio_run', 'map' => (string)$m1, 'token' => $tm[1], '_t' => $tkm, 'approve' => '1'], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM map_markers WHERE title = 'HTTP-Import' AND status = 'approved'")->fetchColumn() === 1, 'Import über die Seite: Marker freigegeben');
    $r = http('POST', '/gamehub.php', $jm, ['action' => 'mio_run', 'map' => (string)$m1, 'token' => $tm[1], '_t' => $tkm], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM map_markers WHERE title = 'HTTP-Import'")->fetchColumn() === 1, 'Vorschau-Schlüssel gilt nur einmal');
    // Panik
    set_setting('discord_nsfw_off', '1');
    $r = http('GET', '/gamehub.php?map=' . $m1, $ja);
    t(str_contains($r['body'], 'Not-Aus') && !str_contains($r['body'], 'value="marker_submit"') && $r['code'] === 200, 'Panik: Lesen bleibt möglich, Vorschlagsformular gesperrt');
    $resetRate(); $r = http('POST', '/gamehub.php', $ja, ['action' => 'map_found', 'ajax' => '1', 'm' => (string)$one, 'on' => '1', '_t' => $tk], $origin);
    t($r['code'] === 200, 'Panik: eigener Fortschritt bleibt speicherbar');
    set_setting('discord_nsfw_off', '0');
    // Admin
    $jad = $login('mod');
    $r = http('GET', '/admin.php?tab=gamehub', $jad);
    t($r['code'] === 200 && (str_contains($r['body'], 'Karten &amp; Marker') || str_contains($r['body'], 'Karten in Prüfung')), 'Admin → GhostGames: Karten-Kennzahlen und Hinweis (mit Recht gamehub.moderate)');
    $st = gh_stats();
    t($st['maps'] >= 2 && $st['markers'] >= 3 && isset($st['maps_pending'], $st['markers_pending']), 'gh_stats liefert Karten-/Marker-Zahlen');
    $ge = (string)file_get_contents($root . '/gamehub.php');
    t(!preg_match('/nsfw|adult|hentai|erotik/i', (string)file_get_contents($root . '/inc/modules/gamehub_maps.php') . (string)file_get_contents($root . '/inc/modules/gamehub_maps_view.php') . $js), 'Karten-Code kennt kein 18+');
} finally {
    if (isset($proc)) { proc_terminate($proc); proc_close($proc); }
}
$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f); } @rmdir($d); };
$rm($tmp);
echo "\n$n Tests, $fails fehlgeschlagen ($engine)\n";
exit($fails ? 1 : 0);
