<?php
/**
 * Tests für 9.3: Wettbewerbe & Game-Jams (contests.php), Showcase (showcase.php), Tutorials (tutorials.php), Bilder (media.php),
 * Admin → 🏆 Community-Inhalte – nur Testkonten und Testbilder, keine echten Daten.
 *   php tools/tests/community93_test.php           (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/community93_test.php    (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnc93-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/sitenav.php';
require __DIR__ . '/../../inc/admin/c93_tab.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (InvalidArgumentException $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
$GLOBALS['__gm_test_upload'] = true;
// gemeinsame Test-Datenbank (MySQL) kann Einstellungen eines früheren Laufs enthalten → zurücksetzen
foreach (['ct_min_age_vote' => '7', 'ct_min_age_submit' => '1', 'gm_img_per_day' => '40', 'sc_suggest' => '1', 'tu_categories' => TU_DEFAULT_CATS] as $k => $v) set_setting($k, $v);

// ---------- Schema / Registrierung ----------
c93_schema();
$tables = db_tables($db);
t(count(array_intersect(['gm_images', 'gm_reports', 'ct_contests', 'ct_categories', 'ct_entries', 'ct_votes', 'sc_items', 'tu_tutorials', 'tu_steps', 'tu_feedback', 'tu_seen'], $tables)) === 11 && setting('c93_schema') === C93_SCHEMA, 'Migration 1: alle 11 Tabellen (' . $engine . ')');
t(isset(PERMISSIONS['contests.create'], PERMISSIONS['contests.manage'], PERMISSIONS['showcase.edit'], PERMISSIONS['tutorials.write'], PERMISSIONS['tutorials.review']), 'neue Rechte registriert');
t(isset(PAGE_DEFAULTS['contests.php'], PAGE_DEFAULTS['showcase.php'], PAGE_DEFAULTS['tutorials.php']) && in_array('media.php', PAGE_IGNORE, true) && in_array('media.php', SITENAV_SKIP, true), 'Seitenregister: drei Seiten, media.php ausgeblendet');
$grp = array_merge(...array_map(fn($g) => $g[3], array_values(SITENAV_GROUPS)));
t(!array_intersect(['contests.php', 'showcase.php', 'tutorials.php'], array_column(SITENAV_MAIN, 0)) && count(array_intersect(['contests.php', 'showcase.php', 'tutorials.php'], $grp)) === 3, 'Menü: drei Einträge stehen gruppiert unter „Mehr“ (Leiste nur das Wichtigste)');
t(isset(C93_ADMIN_TABS['community']) && strpos((string)file_get_contents(__DIR__ . '/../../admin.php'), 'admin_c93_view()') !== false, 'Admin-Reiter „Community-Inhalte“ eingebunden');

// ---------- Testkonten ----------
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rMember = $role('C93Mitglied', []);
$rCreator = $role('C93Veranstalter', ['contests.create']);
$rManager = $role('C93Moderation', ['contests.manage', 'showcase.edit', 'admin.access']);
$rWriter = $role('C93Autor', ['tutorials.write']);
$rReviewer = $role('C93Redaktion', ['tutorials.review', 'tutorials.write']);
$U = [];
foreach (['creator' => $rCreator, 'manager' => $rManager, 'b' => $rMember, 'c' => $rMember, 'd' => $rMember, 'e' => $rMember, 'f' => $rMember, 'g' => $rMember, 'new' => $rMember, 'writer' => $rWriter, 'reviewer' => $rReviewer] as $k => $r) {
    $U[$k] = auth_create('c93' . $k . $tag, 'Test-Passwort-123!', $r, 'C93 ' . strtoupper($k));
    if ($k !== 'new') $db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $U[$k]]);
}
$u = fn(string $k) => user_load($U[$k]);

// Testbilder
$png = function (int $w = 64, int $h = 48, string $name = 'a') use ($tmp): array {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 30, 200, 220)); $f = $tmp . '/' . $name . bin2hex(random_bytes(3)) . '.png'; imagepng($im, $f); imagedestroy($im);
    return ['name' => 'bild.png', 'type' => 'image/png', 'tmp_name' => $f, 'error' => UPLOAD_ERR_OK, 'size' => filesize($f)];
};

// ---------- Bilder ----------
$fake = $tmp . '/fake.png'; file_put_contents($fake, '<?php echo 1; ?>' . str_repeat('x', 100));
t(throws(fn() => gm_img_store($U['b'], ['tmp_name' => $fake, 'error' => 0, 'size' => 100]), 'PNG, JPG oder WebP'), 'Bild: kein Bild (PHP-Code als .png) abgelehnt');
$gif = $tmp . '/a.gif'; $im = imagecreatetruecolor(20, 20); imagegif($im, $gif);
t(throws(fn() => gm_img_store($U['b'], ['tmp_name' => $gif, 'error' => 0, 'size' => filesize($gif)])), 'Bild: GIF abgelehnt');
t(throws(fn() => gm_img_store($U['b'], $png(8, 8)), 'Bildgröße'), 'Bild: zu klein abgelehnt');
t(gm_img_store($U['b'], ['error' => UPLOAD_ERR_NO_FILE, 'tmp_name' => '']) === '', 'Bild: kein Upload = leer');
$img1 = gm_img_store($U['b'], $png(2000, 1000));
$row = $db->query("SELECT * FROM gm_images WHERE id = '" . $img1 . "'")->fetch();
t(gm_img_id_ok($img1) && (int)$row['w'] === 1600 && (int)$row['h'] === 800 && in_array($row['mime'], ['image/webp', 'image/png'], true) && is_file(DATA_DIR . '/uploads/gnmedia/' . $img1), 'Bild: neu kodiert und auf 1600 px verkleinert (' . $row['mime'] . ')');
t(is_file(DATA_DIR . '/uploads/gnmedia/.htaccess'), 'Bild-Ordner per .htaccess gesperrt (Auslieferung nur über media.php)');

// ---------- Formatierung / Links / Video ----------
$f = gm_format("**fett** und *kursiv* <script>alert(1)</script> [ok](https://example.org/a?b=1&c=2) [böse](javascript:alert(1)) `<b>`\n\n- eins\n- zwei\n\n1. a\n2. b");
t(str_contains($f, '<strong>fett</strong>') && str_contains($f, '<em>kursiv</em>') && str_contains($f, '&lt;script&gt;') && !str_contains($f, '<script'), 'Formatierung: fett/kursiv, HTML bleibt Text');
t(str_contains($f, 'href="https://example.org/a?b=1&amp;c=2"') && str_contains($f, 'rel="noopener noreferrer nofollow ugc"') && !str_contains($f, 'href="javascript'), 'Formatierung: nur https-Links, nofollow ugc');
t(str_contains($f, '<ul><li>eins</li><li>zwei</li></ul>') && str_contains($f, '<ol><li>a</li><li>b</li></ol>') && str_contains($f, '<code>&lt;b&gt;</code>'), 'Formatierung: Listen und Code');
t(!str_contains(gm_format('[x](https://a.example/" onmouseover="alert(1))'), 'onmouseover="'), 'Formatierung: kein Ausbruch aus href');
t(gm_vrc_link('wrld_12345678-1234-1234-1234-123456789abc', 'world') === 'https://vrchat.com/home/world/wrld_12345678-1234-1234-1234-123456789abc'
  && gm_vrc_link('https://vrchat.com/home/avatar/avtr_12345678-1234-1234-1234-123456789ABC', 'avatar') === 'https://vrchat.com/home/avatar/avtr_12345678-1234-1234-1234-123456789abc', 'VRChat-Links: ID oder vrchat.com → einheitlicher Link');
t(throws(fn() => gm_vrc_link('https://evil.example/wrld_12345678-1234-1234-1234-123456789abc', 'world')) && throws(fn() => gm_vrc_link('avtr_12345678-1234-1234-1234-123456789abc', 'world')), 'VRChat-Links: fremde Seite / falsche Art abgelehnt');
t(throws(fn() => gm_https('javascript:alert(1)')) && throws(fn() => gm_https('http://example.org')) && throws(fn() => gm_https('https://127.0.0.1/x')) && throws(fn() => gm_https('https://user:pw@example.org')) && gm_https('https://example.org/x') === 'https://example.org/x', 'Externe Links: nur öffentliches https, keine Zugangsdaten');
$vids = ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=5', 'https://youtu.be/dQw4w9WgXcQ', 'https://www.youtube.com/shorts/dQw4w9WgXcQ', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'];
t(array_unique(array_map('gm_video_parse', $vids)) === ['youtube:dQw4w9WgXcQ'] && gm_video_parse('https://vimeo.com/76979871') === 'vimeo:76979871' && gm_video_parse('https://player.vimeo.com/video/76979871') === 'vimeo:76979871', 'Video: YouTube-/Vimeo-Links erkannt');
t(throws(fn() => gm_video_parse('https://evil.example/watch?v=dQw4w9WgXcQ')) && throws(fn() => gm_video_parse('https://www.dailymotion.com/video/x7')), 'Video: andere Anbieter abgelehnt');
$vh = gm_video_html('youtube:dQw4w9WgXcQ', 'Test');
t(!str_contains($vh, '<iframe') && !str_contains($vh, '<img') && str_contains($vh, 'data-src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ') && str_contains($vh, 'Video laden'), 'Video: nur Platzhalter (kein iframe, kein Vorschaubild), Quelle youtube-nocookie');
t(str_contains(gm_video_html('vimeo:76979871', 'x'), 'player.vimeo.com/video/76979871?dnt=1') && gm_video_html('evil:1', 'x') === '', 'Video: Vimeo mit dnt=1, Unbekanntes leer');
t(gm_week('2026-W53') === '2026-W53' && gm_week('2025-W53') === '' && gm_week('2026-W00') === '' && gm_week('x') === '' && gm_week_shift('2026-W53', 1) === '2027-W01', 'ISO-Wochen geprüft (53. Woche nur, wenn es sie gibt)');
t(gm_fill([1, 1, 1]) === [1, 1, 2] && gm_fill([2, 1]) === [2, 2] && gm_fill([1]) === [4] && array_sum(gm_fill([1, 1, 1, 1, 1])) % 4 === 0, 'Raster: Kartenbreiten füllen die Reihe');

// ---------- Wettbewerb anlegen ----------
$now = time();
$in = ['title' => 'Neon Jam ' . $tag, 'kind' => 'jam', 'theme' => 'Unterwasser', 'rules' => "- eigenes Werk\n- **keine** 18+", 'starts' => date('Y-m-d\TH:i', $now - 3600), 'sub_end' => date('Y-m-d\TH:i', $now + 86400),
       'vote_end' => date('Y-m-d\TH:i', $now + 2 * 86400), 'categories' => "Welt\nAvatar\nwelt", 'max_entries' => 1, 'points' => 1, 'status' => 'draft'];
t(throws(fn() => ct_contest_save($u('b'), $in), 'Recht'), 'Anlegen ohne Recht abgelehnt');
t(throws(fn() => ct_contest_save($u('creator'), ['sub_end' => $in['starts'], 'starts' => $in['sub_end']] + $in), 'Einsendeschluss'), 'Zeitplan: Einsendeschluss vor Beginn abgelehnt');
t(throws(fn() => ct_contest_save($u('creator'), ['vote_end' => $in['sub_end']] + $in), 'Abstimmung'), 'Zeitplan: Abstimmungsende vor Einsendeschluss abgelehnt');
$cid = ct_contest_save($u('creator'), $in);
$c = ct_contest($cid);
t($c['slug'] === gm_slug('Neon Jam ' . $tag) && $c['kind'] === 'jam' && array_column(ct_categories($cid), 'name') === ['Welt', 'Avatar'], 'Angelegt: Kurzadresse, Art, Kategorien ohne Doppelte');
t(throws(fn() => ct_contest_save($u('creator'), $in), 'gibt es schon'), 'gleiche Kurzadresse abgelehnt');
t(!ct_visible($u('b'), $c) && ct_visible($u('creator'), $c) && ct_visible($u('manager'), $c) && !ct_visible(null, $c), 'Entwurf: nur Veranstalter und Moderation sehen ihn');
t(ct_contest_save($u('creator'), ['id' => $cid, 'theme' => 'Tiefsee'] + $in) === $cid && ct_contest($cid)['theme'] === 'Tiefsee', 'Veranstalter darf eigenen Wettbewerb ändern');
$db->prepare('UPDATE ct_contests SET created_by = ? WHERE id = ?')->execute([$U['manager'], $cid]);
t(!ct_can_edit($u('creator'), ct_contest($cid)) && ct_can_edit($u('manager'), ct_contest($cid)), 'fremde Wettbewerbe nur mit contests.manage');
$db->prepare('UPDATE ct_contests SET created_by = ? WHERE id = ?')->execute([$U['creator'], $cid]);
t(throws(fn() => ct_entry_save($u('b'), ct_contest($cid), ['title' => 'Werk', 'rules_ok' => 1], $png())), 'Einreichen beim Entwurf nicht möglich');
$cid = ct_contest_save($u('creator'), ['id' => $cid, 'status' => 'published', 'title' => 'Neon Jam ' . $tag] + $in);
$c = ct_contest($cid);
t(ct_phase($c) === 'submit' && ct_visible(null, $c), 'veröffentlicht: Phase „Einreichen“, für alle sichtbar');

// ---------- Einreichen ----------
$e = [];
t(throws(fn() => ct_entry_save($u('b'), $c, ['title' => 'Ohne Bild', 'rules_ok' => 1]), 'Bild'), 'Einreichen ohne Bild abgelehnt');
t(throws(fn() => ct_entry_save($u('b'), $c, ['title' => 'Werk B', 'rules_ok' => 1, 'link_ext' => 'javascript:alert(1)'], $png())), 'javascript-Link abgelehnt');
t(throws(fn() => ct_entry_save($u('b'), $c, ['title' => 'Werk B'], $png()), 'Regeln'), 'ohne Bestätigung der Regeln abgelehnt');
t(throws(fn() => ct_entry_save($u('new'), $c, ['title' => 'Neu', 'rules_ok' => 1], $png()), 'zu neu'), 'Mindest-Kontoalter beim Einreichen (1 Tag)');
$p = ['preview' => 4] + $u('b');
t(throws(fn() => ct_entry_save($p, $c, ['title' => 'Werk', 'rules_ok' => 1], $png()), 'Ansicht als Rolle'), 'nicht während „Ansicht als Rolle“');
foreach (['b', 'c', 'd', 'e'] as $k) $e[$k] = ct_entry_save($u($k), $c, ['title' => 'Werk ' . strtoupper($k), 'description' => 'Beschreibung <b>x</b>', 'rules_ok' => 1, 'link_world' => 'wrld_12345678-1234-1234-1234-123456789abc'], $png());
t(count(ct_entries($cid)) === 4 && ct_entry($e['b'])['link_world'] === 'https://vrchat.com/home/world/wrld_12345678-1234-1234-1234-123456789abc', 'vier Einreichungen, Welt-Link normalisiert');
t(throws(fn() => ct_entry_save($u('b'), $c, ['title' => 'Zweites', 'rules_ok' => 1], $png()), 'höchste Zahl'), 'max. Einreichungen je Konto');
t(throws(fn() => ct_entry_save($u('c'), $c, ['id' => $e['b'], 'title' => 'Fremd'], null), 'nicht gefunden'), 'fremde Einreichung ändern abgelehnt');
ct_entry_save($u('b'), $c, ['id' => $e['b'], 'title' => 'Werk B2'], null);
t(ct_entry($e['b'])['title'] === 'Werk B2', 'eigene Einreichung geändert (Bild bleibt)');
t(throws(fn() => ct_vote($u('c'), $c, (int)ct_categories($cid)[0]['id'], [$e['b']]), 'nicht offen'), 'Abstimmen in der Einreich-Phase nicht möglich');
$extra = ct_entry_save($u('f'), $c, ['title' => 'Werk F', 'rules_ok' => 1], $png());
ct_entry_withdraw($u('f'), $extra);
t(ct_entry($extra) === null, 'eigene Einreichung zurückgezogen');

// ---------- Abstimmung ----------
$subPast = gm_parse_dt(date('Y-m-d\TH:i', $now - 60), 'x');   // minutengenau wie aus dem Formular
$db->prepare('UPDATE ct_contests SET sub_end = ? WHERE id = ?')->execute([$subPast, $cid]);
$c = ct_contest($cid);
[$cat1, $cat2] = array_map(fn($x) => (int)$x['id'], ct_categories($cid));
t(ct_phase($c) === 'vote' && throws(fn() => ct_entry_save($u('g'), $c, ['title' => 'Zu spät', 'rules_ok' => 1], $png())), 'Phase „Abstimmung“: Einreichen geschlossen');
t(throws(fn() => ct_vote(null, $c, $cat1, [$e['c']]), 'angemeldete'), 'Gäste können nicht abstimmen');
t(throws(fn() => ct_vote($u('new'), $c, $cat1, [$e['c']]), 'zu neu'), 'neues Konto (< 7 Tage) kann nicht abstimmen');
t(throws(fn() => ct_vote($u('b'), $c, $cat1, [$e['b']]), 'eigene'), 'keine Stimme für die eigene Einreichung');
t(throws(fn() => ct_vote($u('b'), $c, $cat1, [$e['c'], $e['d']]), 'Stimme'), 'nur eine Stimme je Kategorie (points = 1)');
t(throws(fn() => ct_vote($u('b'), $c, 999999, [$e['c']]), 'Kategorie'), 'fremde Kategorie abgelehnt');
ct_vote($u('b'), $c, $cat1, [$e['d']]);
ct_vote($u('b'), $c, $cat1, [$e['c']]);   // umentschieden
t(ct_my_votes($cid, $U['b']) === [$cat1 => [$e['c']]], 'Stimme änderbar – nur die letzte zählt');
ct_vote($u('c'), $c, $cat1, [$e['b']]);
ct_vote($u('d'), $c, $cat1, [$e['c']]);
ct_vote($u('e'), $c, $cat1, [$e['b']]);
ct_vote($u('f'), $c, $cat1, [$e['d']]);
ct_vote($u('g'), $c, $cat1, [$e['d']]);
ct_vote($u('b'), $c, $cat2, [$e['e']]);
ct_vote($u('c'), $c, $cat2, [$e['e']]);
$before = ct_my_votes($cid, $U['e']);
t(throws(fn() => ct_vote_all($u('e'), $c, [$cat1 => [$e['c']], $cat2 => [$e['e'], $e['b']]]), 'Stimme') && ct_my_votes($cid, $U['e']) === $before, 'Formular mit mehreren Kategorien: ein Fehler → keine Stimme geändert (alles oder nichts)');
t(throws(fn() => ct_vote_all($u('e'), $c, [999999 => [$e['c']]]), 'Kategorie'), 'Formular: fremde Kategorie abgelehnt');
t(ct_results($c) === null, 'Ergebnis vor dem Ende geheim (auch für die Moderation)');
$voters = ct_voters($cid);
t(count($voters) === 6 && !array_key_exists('entry_id', $voters[0]) && !str_contains(json_encode($voters), '"entry'), 'Moderation sieht Abstimmende, aber nicht ihre Wahl');
t(throws(fn() => ct_voter_void($u('b'), $cid, $U['g'], true), 'Recht'), 'Stimmen ungültig machen nur mit Recht');
t(ct_voter_void($u('creator'), $cid, $U['g'], true) === 1 && throws(fn() => ct_vote($u('g'), $c, $cat1, [$e['b']]), 'gesperrt'), 'Stimmen eines Kontos ungültig → gesperrt für weitere Stimmen');
t(throws(fn() => ct_entry_moderate($u('manager'), $e['d'], true, ''), 'Grund'), 'Disqualifizieren nur mit Grund');
ct_entry_moderate($u('manager'), $e['d'], true, 'fremdes Werk');
t(ct_entry($e['d'])['status'] === 'disqualified' && count(ct_entries($cid)) === 3, 'Einreichung disqualifiziert');
t(throws(fn() => ct_vote($u('e'), $c, $cat1, [$e['d']]), 'gibt es nicht'), 'keine Stimme für disqualifizierte Einreichung');
// 3 Punkte-Variante: Höchstzahl
$db->prepare('UPDATE ct_contests SET points = 2 WHERE id = ?')->execute([$cid]);
t(throws(fn() => ct_vote($u('f'), ct_contest($cid), $cat2, [$e['b'], $e['c'], $e['e']]), 'Stimmen'), 'N Stimmen: höchstens N je Kategorie');
$db->prepare('UPDATE ct_contests SET points = 1 WHERE id = ?')->execute([$cid]);
t(throws(fn() => ct_contest_save($u('creator'), ['id' => $cid, 'points' => 3, 'status' => 'published', 'title' => 'Neon Jam ' . $tag] + $in), 'Punkte'), 'nach ersten Stimmen: Punkte nicht mehr änderbar');
t(throws(fn() => ct_contest_save($u('creator'), ['id' => $cid, 'categories' => 'Welt', 'status' => 'published', 'title' => 'Neon Jam ' . $tag, 'sub_end' => date('Y-m-d\TH:i', $now - 60)] + $in), 'Stimmen'), 'Kategorie mit Stimmen lässt sich nicht entfernen');
$pub = ['id' => $cid, 'status' => 'published', 'title' => 'Neon Jam ' . $tag, 'sub_end' => date('Y-m-d\TH:i', $now - 60)] + $in;
t(throws(fn() => ct_contest_save($u('creator'), ['vote_end' => date('Y-m-d\TH:i', $now + 600)] + $pub), 'frühestens'), 'Abstimmung läuft: Ende nicht vorziehen (Ergebnis nicht vorab sichtbar)');
t(throws(fn() => ct_contest_save($u('creator'), ['sub_end' => date('Y-m-d\TH:i', $now + 3600)] + $pub), 'Einsendeschluss'), 'Abstimmung läuft: Einsendeschluss gesperrt');

// ---------- Ergebnis ----------
$db->prepare('UPDATE ct_contests SET vote_end = ? WHERE id = ?')->execute([$now - 30, $cid]);
$c = ct_contest($cid);
$res = ct_results($c);
$r1 = $res[0]['rows'];
$pl = array_map(fn($r) => [$r['entry']['title'], $r['points'], $r['place'], $r['tie']], $r1);
// Kategorie Welt: B 2 (c, e), C 2 (b, d); D disqualifiziert (f), g ungültig → B und C teilen Platz 1, E Platz 3
t($pl === [['Werk B2', 2, 1, true], ['Werk C', 2, 1, true], ['Werk E', 0, 3, false]], 'Gleichstand: geteilter Platz 1, nächster Platz 3; disqualifiziert/ungültig zählt nicht ' . json_encode($pl));
t($res[1]['rows'][0]['entry']['title'] === 'Werk E' && $res[1]['rows'][0]['place'] === 1 && !$res[1]['rows'][0]['tie'], 'Kategorie 2: eindeutiger Sieger');
t(throws(fn() => ct_contest_save($u('creator'), ['vote_end' => date('Y-m-d\TH:i', $now + 86400)] + $pub), 'beendet'), 'beendet: Abstimmung lässt sich nach dem Ergebnis nicht wieder öffnen');
$win = ct_recent_winners();
t(count(array_filter($win, fn($w) => (int)$w['contest']['id'] === $cid)) === 3, 'Gewinner für Showcase-Vorschläge (zwei geteilt + einer)');

// ---------- Showcase ----------
$wk = gm_week_now();
t(throws(fn() => sc_save($u('b'), ['week' => $wk, 'kind' => 'link', 'title' => 'x', 'url' => 'https://example.org']), 'Recht'), 'Showcase: ohne Recht abgelehnt');
$sug = sc_suggestions($wk);
t(in_array('entry:' . $e['e'], array_column($sug, 'src'), true), 'Vorschläge enthalten Wettbewerbs-Gewinner');
$sid = sc_save($u('manager'), ['week' => $wk, 'src' => 'entry:' . $e['e'], 'title' => '', 'kind' => 'link', 'url' => 'https://evil.example']);
$it = sc_item($sid);
t($it['kind'] === 'contest' && str_starts_with($it['url'], 'contests.php?c=') && $it['image'] === ct_entry($e['e'])['image'] && $it['title'] === 'Werk E', 'Übernahme aus Quelle: Daten vom Server (Link/Bild/Titel), nicht aus dem Formular');
t(!in_array('entry:' . $e['e'], array_column(sc_suggestions($wk), 'src'), true) && throws(fn() => sc_save($u('manager'), ['week' => $wk, 'src' => 'entry:' . $e['e']]), 'schon'), 'gewählte Quelle nicht doppelt');
t(throws(fn() => sc_save($u('manager'), ['week' => $wk, 'src' => 'entry:' . $e['d']]), 'Quelle'), 'disqualifizierte Einreichung nicht übernehmbar');
t(throws(fn() => sc_save($u('manager'), ['week' => $wk, 'kind' => 'contest', 'title' => 'Fake', 'url' => 'https://example.org']), 'Vorschläge'), 'Gewinner nicht von Hand erfindbar');
t(throws(fn() => sc_save($u('manager'), ['week' => '2025-W53', 'kind' => 'link', 'title' => 'x', 'url' => 'https://example.org']), 'Woche'), 'ungültige Woche abgelehnt');
t(throws(fn() => sc_save($u('manager'), ['week' => $wk, 'kind' => 'link', 'title' => 'x', 'url' => 'javascript:alert(1)'])), 'javascript-Link abgelehnt');
$w2 = sc_save($u('manager'), ['week' => $wk, 'kind' => 'world', 'title' => 'Schöne Welt', 'url' => 'wrld_12345678-1234-1234-1234-123456789abc'], $png());
$w3 = sc_save($u('manager'), ['week' => gm_week_shift($wk, -1), 'kind' => 'link', 'title' => 'Portfolio', 'url' => 'https://example.org/p']);
$fut = sc_save($u('manager'), ['week' => gm_week_shift($wk, 2), 'kind' => 'link', 'title' => 'Zukunft', 'url' => 'https://example.org/f']);
t(sc_item($w2)['url'] === 'https://vrchat.com/home/world/wrld_12345678-1234-1234-1234-123456789abc' && sc_item($w2)['image'] !== '', 'Welt-Link normalisiert, eigenes Bild');
$wks = array_column(sc_weeks(), 'week');
t(in_array($wk, $wks, true) && in_array(gm_week_shift($wk, -1), $wks, true) && !in_array(gm_week_shift($wk, 2), $wks, true) && in_array(gm_week_shift($wk, 2), array_column(sc_weeks(true), 'week'), true), 'Archiv: vergangene Wochen, künftige nur für die Redaktion');
sc_move($u('manager'), $w2, -1);
$ord = array_map('intval', array_column(sc_items($wk), 'id'));   // Test-MySQL kann Einträge früherer Läufe enthalten → nur die Nachbarschaft prüfen
t(array_search($w2, $ord, true) + 1 === array_search($sid, $ord, true), 'Reihenfolge änderbar');
sc_delete($u('manager'), $fut);
t(sc_item($fut) === null, 'Eintrag entfernt');

// ---------- Tutorials ----------
t(throws(fn() => tu_save($u('b'), ['title' => 'Mein Tutorial']), 'Recht'), 'Tutorial: ohne Recht abgelehnt');
$tid = tu_save($u('writer'), ['title' => 'Welt bauen ' . $tag, 'summary' => 'Kurz', 'category' => 'Avatare', 'difficulty' => 'mittel']);
$tt = tu_get($tid);
t($tt['status'] === 'draft' && $tt['category'] === 'Avatare' && $tt['difficulty'] === 'mittel' && !tu_can_view(null, $tt) && !tu_can_view($u('b'), $tt) && tu_can_view($u('reviewer'), $tt), 'Entwurf: nur Autor:in und Redaktion');
t(throws(fn() => tu_submit($u('writer'), $tt), 'Schritt'), 'ohne Schritte nicht einreichbar');
t(throws(fn() => tu_step_save($u('writer'), $tt, ['title' => 'S', 'video' => 'https://evil.example/v']), 'YouTube'), 'Video nur YouTube/Vimeo');
$s1 = tu_step_save($u('writer'), $tt, ['title' => 'Unity öffnen', 'body' => "**Wichtig:** Version 2022\n\n- a\n- b", 'video' => 'https://youtu.be/dQw4w9WgXcQ'], $png());
$s2 = tu_step_save($u('writer'), $tt, ['title' => 'Hochladen', 'body' => 'Fertig.']);
$s3 = tu_step_save($u('writer'), $tt, ['title' => 'Testen', 'body' => 'Los.']);
t(array_column(tu_steps($tid), 'id') === [$s1, $s2, $s3] && tu_steps($tid)[0]['video'] === 'youtube:dQw4w9WgXcQ' && tu_steps($tid)[0]['image'] !== '', 'drei Schritte, Video und Bild gespeichert');
tu_step_move($u('writer'), $tt, $s3, -1);
t(array_column(tu_steps($tid), 'id') === [$s1, $s3, $s2], 'Schritt verschoben');
tu_step_delete($u('writer'), $tt, $s2);
t(array_column(tu_steps($tid), 'id') === [$s1, $s3], 'Schritt gelöscht');
t(throws(fn() => tu_step_save($u('b'), $tt, ['title' => 'x'])), 'fremde Person kann keine Schritte ändern');
tu_submit($u('writer'), tu_get($tid));
t(tu_get($tid)['status'] === 'review' && !tu_can_view(null, tu_get($tid)) && in_array($tid, array_map('intval', array_column(tu_queue(), 'id')), true), 'eingereicht: in der Prüf-Warteschlange, nicht öffentlich');
t(throws(fn() => tu_review($u('writer'), tu_get($tid), 'publish'), 'Recht'), 'Autor:in kann nicht selbst veröffentlichen');
t(throws(fn() => tu_review($u('reviewer'), tu_get($tid), 'reject', ''), 'Hinweis'), 'Ablehnen nur mit Hinweis');
tu_review($u('reviewer'), tu_get($tid), 'reject', 'Bitte Bild zu Schritt 2');
t(tu_get($tid)['status'] === 'rejected' && tu_get($tid)['review_note'] === 'Bitte Bild zu Schritt 2', 'zur Überarbeitung zurück mit Hinweis');
tu_submit($u('writer'), tu_get($tid));
tu_review($u('reviewer'), tu_get($tid), 'publish');
$tt = tu_get($tid);
t($tt['status'] === 'published' && (int)$tt['published'] > 0 && tu_can_view(null, $tt) && in_array($tid, array_map('intval', array_column(tu_list(['cat' => 'Avatare']), 'id')), true), 'veröffentlicht und in der Liste (Filter Kategorie)');
t(!in_array($tid, array_map('intval', array_column(tu_list(['diff' => 'leicht']), 'id')), true) && in_array($tid, array_map('intval', array_column(tu_list(['q' => 'bauen ' . $tag]), 'id')), true), 'Filter Schwierigkeit und Suche');
tu_step_save($u('reviewer'), $tt, ['step' => $s3, 'title' => 'Testen!', 'body' => 'Los.']);
t(tu_get($tid)['status'] === 'published', 'Änderung durch die Redaktion bleibt veröffentlicht');
tu_step_save($u('writer'), tu_get($tid), ['step' => $s3, 'title' => 'Testen?', 'body' => 'Los.']);
t(tu_get($tid)['status'] === 'review', 'Änderung durch die Autorin → erneut in Prüfung (unsichtbar)');
tu_review($u('reviewer'), tu_get($tid), 'publish');
$tt = tu_get($tid);
t(throws(fn() => tu_feedback($u('writer'), $tt, true), 'eigene'), 'kein „hat geholfen“ für das eigene Tutorial');
t(throws(fn() => tu_feedback(null, $tt, true), 'anmelden'), 'Rückmeldung nur angemeldet');
tu_feedback($u('b'), $tt, true); tu_feedback($u('c'), $tt, true); tu_feedback($u('d'), $tt, false); tu_feedback($u('d'), $tt, true);
$tt = tu_get($tid);
t((int)$tt['helpful_yes'] === 3 && (int)$tt['helpful_no'] === 0 && tu_my_feedback($u('d'), $tid) === true, 'Rückmeldung je Konto, änderbar, Zähler stimmen');
tu_count_view($u('b'), $tt); tu_count_view($u('b'), $tt); tu_count_view($u('c'), $tt); tu_count_view($u('writer'), $tt);
t((int)tu_get($tid)['views'] === 2, 'Aufrufe: je Besucher höchstens einmal in 6 h, Autor:in zählt nicht');
$sug = sc_suggestions($wk);
t(in_array('tutorial:' . $tid, array_column($sug, 'src'), true), 'Showcase-Vorschläge enthalten hilfreiche Tutorials');

// ---------- Meldungen + Admin ----------
t(throws(fn() => gm_report($u('b'), 'entry', $e['c'], ''), 'Grund'), 'Melden nur mit Grund');
gm_report($u('b'), 'entry', $e['c'], 'Sieht kopiert aus');
gm_report($u('b'), 'entry', $e['c'], 'nochmal');
gm_report($u('c'), 'tutorial', $tid, 'Link kaputt');
$rep = array_values(array_filter(gm_reports_open(), fn($r) => (int)$r['ref'] === $e['c'] && $r['kind'] === 'entry'));
t(count($rep) === 1, 'Meldung gespeichert, doppelte Meldung derselben Person ignoriert');
$audit = $db->query("SELECT COUNT(*) FROM audit_log WHERE action IN ('Einreichung disqualifiziert', 'Stimmen ungültig gemacht', 'Tutorial veröffentlicht', 'Inhalt gemeldet', 'Wettbewerb angelegt')")->fetchColumn();
t((int)$audit >= 5, 'Protokoll (audit_log): Anlegen, Disqualifizieren, Stimmen, Veröffentlichen, Meldungen');

// ---------- eingebauter PHP-Server ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if (!in_array($f, ["contests.php", "showcase.php", "tutorials.php", "media.php", "search.php", "admin.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function http(string $method, string $path, string $jar = '', array $post = [], array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr];
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $jar; $o[CURLOPT_COOKIEFILE] = $jar; }
    if ($method === 'POST') $o[CURLOPT_POSTFIELDS] = $post;
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; http('GET', '/__testlogin/' . $U[$k], $jar); return $jar; };
$token = fn(string $html) => preg_match('/name="_t" value="([0-9a-f]{48})"/', $html, $m) ? $m[1] : '';
$origin = ['Origin: http://127.0.0.1:' . $port];

try {
    $r = http('GET', '/contests.php');
    t($r['code'] === 200 && str_contains($r['body'], 'Neon Jam ' . $tag) && str_contains($r['body'], 'nx-masonry') && preg_match('/cm-card sz-(s|m|l|xl)/', $r['body']) && !str_contains($r['head'], 'GHOSTNODE='), 'contests.php: Gast sieht Liste im 4er-Raster, ohne Cookie');
    t(str_contains($r['body'], 'class="gn-nav"') && str_contains($r['body'], 'href="contests.php"') && str_contains($r['body'], 'href="tutorials.php"'), 'Menü mit Wettbewerbe/Showcase/Tutorials');
    $r = http('GET', '/contests.php?c=' . $c['slug']);
    t($r['code'] === 200 && str_contains($r['body'], 'Ergebnis') && str_contains($r['body'], 'geteilt') && !str_contains($r['body'], 'Werk D') && str_contains($r['body'], '<strong>keine</strong>'), 'Ergebnis-Seite: Plätze, geteilt, ohne disqualifizierte Einreichung, Regeln formatiert');
    t(!str_contains($r['body'], '<b>x</b>') && str_contains($r['body'], '&lt;b&gt;x&lt;/b&gt;'), 'Beschreibung escaped');
    // Entwurf und laufende Abstimmung über HTTP
    $draft = ct_contest_save($u('creator'), ['title' => 'Geheim ' . $tag, 'status' => 'draft'] + $in);
    t(http('GET', '/contests.php?c=' . ct_contest($draft)['slug'])['code'] === 404, 'Entwurf: Gast bekommt 404');
    $vc = ct_contest_save($u('creator'), ['title' => 'Vote ' . $tag, 'status' => 'published', 'points' => 2] + $in);
    $vcc = ct_contest($vc);
    $ve = [];
    array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*') ?: []);   // Bremse je Minute für den zweiten Teil zurücksetzen
    foreach (['b', 'c', 'd'] as $k) $ve[$k] = ct_entry_save($u($k), $vcc, ['title' => 'V ' . $k, 'rules_ok' => 1], $png());
    $db->prepare('UPDATE ct_contests SET sub_end = ? WHERE id = ?')->execute([time() - 60, $vc]);
    $vcat = (int)ct_categories($vc)[0]['id'];
    $jb = $login('b');
    $page = http('GET', '/contests.php?c=' . $vcc['slug'], $jb);
    $tk = $token($page['body']);
    t($page['code'] === 200 && $tk !== '' && str_contains($page['body'], 'data-max="2"') && preg_match('/value="' . $ve['b'] . '"[^>]*disabled data-own/', $page['body']), 'Abstimm-Formular: Formular-Schlüssel, Höchstzahl, eigene Einreichung gesperrt');
    $r = http('POST', '/contests.php', $jb, ['action' => 'vote', 'contest' => $vc, 'v[' . $vcat . '][]' => $ve['c']], $origin);
    t($r['code'] === 403 && ct_my_votes($vc, $U['b']) === [], 'POST ohne Formular-Schlüssel: 403');
    $r = http('POST', '/contests.php', $jb, ['action' => 'vote', 'contest' => $vc, '_t' => $tk, 'v[' . $vcat . '][]' => $ve['c']], ['Origin: https://evil.example']);
    t($r['code'] === 403 && ct_my_votes($vc, $U['b']) === [], 'POST von fremder Herkunft: 403');
    $r = http('POST', '/contests.php', '', ['action' => 'vote', 'contest' => $vc, 'v[' . $vcat . '][]' => $ve['c']], $origin);
    t(in_array($r['code'], [302, 303, 403], true) && ct_my_votes($vc, $U['b']) === [], 'POST ohne Anmeldung: abgelehnt');
    $r = http('POST', '/contests.php', $jb, ['action' => 'vote', 'contest' => $vc, '_t' => $tk, 'v[' . $vcat . '][0]' => $ve['c'], 'v[' . $vcat . '][1]' => $ve['d']], $origin);
    t($r['code'] === 303 && ct_my_votes($vc, $U['b']) === [$vcat => [$ve['c'], $ve['d']]], 'Abstimmen per Formular (2 Stimmen) → 303');
    $page = http('GET', '/contests.php?c=' . $vcc['slug'], $jb);
    t(str_contains($page['body'], 'Deine Stimmen sind gespeichert') && !str_contains($page['body'], 'Ergebnis:') && !preg_match('/\b[12] Punkte\b/', $page['body']), 'während der Abstimmung keine Zwischenstände');
    $r = http('POST', '/contests.php', $jb, ['action' => 'vote', 'contest' => $vc, '_t' => $tk, 'v[' . $vcat . '][]' => $ve['b']], $origin);
    $page = http('GET', '/contests.php?c=' . $vcc['slug'], $jb);
    t(str_contains($page['body'], 'eigene Einreichungen') && ct_my_votes($vc, $U['b']) === [$vcat => [$ve['c'], $ve['d']]], 'eigene Einreichung per Formular abgelehnt, alte Stimmen bleiben');
    // Moderation über die Seite
    $jm = $login('manager');
    $ed = http('GET', '/contests.php?edit=' . $vc, $jm);
    t($ed['code'] === 200 && str_contains($ed['body'], 'Abstimmende (1)') && !str_contains($ed['body'], 'V c</b>' . 'x'), 'Moderations-Ansicht für contests.manage');
    t(http('GET', '/contests.php?edit=' . $vc, $jb)['code'] === 403, 'Moderations-Ansicht ohne Recht: 403');

    // Tutorial-Seiten
    $r = http('GET', '/tutorials.php?t=' . tu_get($tid)['slug']);
    t($r['code'] === 200 && str_contains($r['body'], 'gm-video') && !str_contains($r['body'], '<iframe') && !preg_match('#<(img|script|link)[^>]+(youtube|ytimg|vimeo)#i', $r['body']), 'Tutorial: Video nur als Platzhalter, nichts von YouTube/Vimeo geladen');
    t(stripos($r['head'], 'frame-src https://www.youtube-nocookie.com https://player.vimeo.com') !== false && str_contains($r['body'], '<strong>Wichtig:</strong>'), 'CSP erlaubt nur youtube-nocookie/Vimeo als Rahmen; Schritt formatiert');
    t(preg_match('/<img src="media\.php\?i=([0-9a-f]{24})"/', $r['body'], $mm) === 1, 'Schritt-Bild über media.php');
    $im = http('GET', '/media.php?i=' . $mm[1]);
    t($im['code'] === 200 && stripos($im['head'], 'X-Content-Type-Options: nosniff') !== false && stripos($im['head'], 'sandbox') !== false && preg_match('#Content-Type: image/(webp|png)#i', $im['head']), 'media.php: Bild mit nosniff + Sandbox-CSP');
    t(http('GET', '/media.php?i=../../etc/passwd')['code'] === 404 && http('GET', '/media.php?i=' . str_repeat('0', 24))['code'] === 404, 'media.php: ungültige/unbekannte ID → 404');
    $hid = tu_save($u('writer'), ['title' => 'Unfertig ' . $tag]);
    t(http('GET', '/tutorials.php?t=' . tu_get($hid)['slug'])['code'] === 404, 'Entwurf eines Tutorials: Gast bekommt 404');
    $jw = $login('writer');
    $ep = http('GET', '/tutorials.php?edit=' . $hid, $jw);
    $tk = $token($ep['body']);
    $up = new CURLFile($png()['tmp_name'], 'image/png', 'schritt.png');
    $r = http('POST', '/tutorials.php', $jw, ['action' => 'step_save', 'tid' => $hid, '_t' => $tk, 'title' => 'Per Formular', 'body' => 'Text', 'video' => 'https://vimeo.com/76979871', 'image' => $up], $origin);
    $st = tu_steps($hid);
    t($r['code'] === 303 && count($st) === 1 && $st[0]['video'] === 'vimeo:76979871' && gm_img_id_ok((string)$st[0]['image']), 'Schritt per Formular mit Bild-Upload und Vimeo-Video');
    $bad = $tmp . '/bad.png'; file_put_contents($bad, "\x89PNG\r\n\x1a\n" . 'kaputt');
    http('POST', '/tutorials.php', $jw, ['action' => 'step_save', 'tid' => $hid, '_t' => $tk, 'title' => 'Kaputt', 'image' => new CURLFile($bad, 'image/png', 'x.png')], $origin);
    t(count(tu_steps($hid)) === 1, 'kaputtes Bild per Formular abgelehnt');
    $jx = $login('c');
    $r = http('GET', '/tutorials.php?t=' . tu_get($tid)['slug'], $jx);
    $r = http('POST', '/tutorials.php', $jx, ['action' => 'feedback', 'tid' => $tid, '_t' => $token($r['body']), 'helpful' => '0'], $origin);
    t($r['code'] === 303 && tu_my_feedback($u('c'), $tid) === false, '„Hat geholfen“ per Formular');

    // Showcase-Seite
    $r = http('GET', '/showcase.php');
    t($r['code'] === 200 && str_contains($r['body'], 'Werk E') && str_contains($r['body'], 'Schöne Welt') && str_contains($r['body'], 'Archiv') && !str_contains($r['body'], 'Zukunft') && !str_contains($r['body'], 'Highlight hinzufügen'), 'Showcase: Woche mit Highlights + Archiv, ohne Redaktions-Formular für Gäste');
    $r = http('GET', '/showcase.php?w=' . gm_week_shift($wk, 3));
    t(str_contains($r['body'], e(gm_week_label($wk))), 'künftige Woche für Gäste → aktuelle Woche');
    $r = http('GET', '/showcase.php', $jm);
    t(str_contains($r['body'], 'Highlight hinzufügen') && str_contains($r['body'], 'Vorschläge'), 'Redaktion sieht Formular und Vorschläge');

    // Suche
    $r = http('GET', '/search.php?q=' . rawurlencode('bauen ' . $tag) . '&json=1');
    $j = json_decode($r['body'], true);
    t(in_array('📘 Tutorial', array_column($j['items'] ?? [], 'k'), true), 'Suche findet Tutorials');
    $r = http('GET', '/search.php?q=' . rawurlencode('Geheim ' . $tag) . '&json=1');
    t(!in_array('🏆 Wettbewerb', array_column(json_decode($r['body'], true)['items'] ?? [], 'k'), true), 'Suche zeigt keine Entwürfe');

    // Admin-Reiter
    $r = http('GET', '/admin.php?tab=community', $jm);
    t($r['code'] === 200 && str_contains($r['body'], 'Meldungen') && str_contains($r['body'], 'Sieht kopiert aus') && str_contains($r['body'], 'Schutz vor Missbrauch') && !str_contains($r['body'], 'Link kaputt'), 'Admin: Meldungen nur passend zum Recht (Tutorial-Meldung nicht ohne tutorials.review)');
    $r = http('POST', '/admin.php', $jm, ['action' => 'c93_ct_settings', 'tab' => 'community', 'min_vote' => '14', 'min_submit' => '2', 'img_day' => '10'], $origin);
    $sv = fn(string $k) => (string)$db->query("SELECT value FROM settings WHERE " . ($db->mysql ? '`key`' : 'key') . " = '" . $k . "'")->fetchColumn();
    t($r['code'] === 302 && $sv('ct_min_age_vote') === '14' && $sv('ct_min_age_submit') === '2' && $sv('gm_img_per_day') === '10', 'Admin: Einstellungen gespeichert');
    $r = http('POST', '/admin.php', $jm, ['action' => 'c93_tu_settings', 'tab' => 'community', 'categories' => 'Hack'], $origin);
    t(str_contains($r['head'], 'error=') && $sv('tu_categories') === TU_DEFAULT_CATS, 'Admin: Tutorial-Kategorien ohne tutorials.review abgelehnt');
    $rid = (int)$rep[0]['id'];
    http('POST', '/admin.php', $jm, ['action' => 'c93_report_done', 'tab' => 'community', 'id' => $rid], $origin);
    t(!in_array($rid, array_map('intval', array_column(gm_reports_open(), 'id')), true), 'Admin: Meldung erledigt');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log (Fehler) ---\n" . implode("\n", preg_grep('/Accepted|Closing|speculative|started/', explode("\n", (string)@file_get_contents($tmp . '/srv.log')), PREG_GREP_INVERT)) . "\n";
}

// ---------- Wörterbuch ----------
$seen = []; $dup = [];
foreach (file(__DIR__ . '/../../assets/i18n/site.tsv', FILE_IGNORE_NEW_LINES) as $line) {
    if ($line === '' || strpos($line, '//') === 0) continue;
    $de = trim(explode("\t", $line)[0]);
    if (isset($seen[$de])) $dup[] = $de; $seen[$de] = 1;
}
t(!$dup, 'site.tsv ohne doppelte Einträge ' . implode(' | ', array_slice($dup, 0, 5)));
foreach (['Wettbewerbe', 'Showcase', 'Tutorials', 'Hat dir das geholfen?', 'Video laden', 'Abstimmen'] as $k) t(isset($seen[$k]), 'site.tsv: „' . $k . '“ übersetzt');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
