<?php
/**
 * Tests für 9.9 Seiten-Baukasten (inc/modules/pageblocks.php, Mein Bereich → 🧱, Anzeige in u.php) – nur Testdaten.
 *   php tools/tests/pageblocks_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/pageblocks_test.php          (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('UPL_DIR', $tmp . '/upload');
mkdir(UPL_DIR, 0755, true);
file_put_contents(UPL_DIR . '/upload.conf', "host=up.gn.example.test\nsite=https://gn.example.test\n");
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/pageblocks.php';
require_once __DIR__ . '/../../inc/modules/automod.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); } catch (Throwable $e) { return $e->getMessage() ?: '!'; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
me_schema(); upl_schema(); pb_schema();
t(in_array('gn_page_blocks', db_tables($db), true) && setting('pageblocks_schema') === PB_SCHEMA, 'Migration: Tabelle angelegt (' . $engine . ')');

$tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PbMember' . $tag]); $rid = (int)$db->lastInsertId();
$A = auth_create('pba' . $tag, 'Test-Passwort-123!', $rid, 'Pb Ana'); $B = auth_create('pbb' . $tag, 'Test-Passwort-123!', $rid, 'Pb Ben');
$old = fn(int ...$ids) => array_map(fn($i) => $db->prepare("UPDATE users SET created_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', time() - 30 * 86400), $i]), $ids);   // Links neuer Konten hält die Auto-Moderation sonst zurück
$old($A, $B);
$id = fn(string $c) => substr(str_pad($c . $tag, 12, 'A'), 0, 12);
$up = function (int $uid, string $id, string $status = 'active', string $ext = 'png') use ($db) {
    $db->prepare("INSERT INTO upload_files (id, user_id, ext, mime, size, width, height, frames, thumb_ext, orig_name, created, status) VALUES (?, ?, ?, ?, 1000, 800, 600, 1, 'webp', ?, ?, ?)")
       ->execute([$id, $uid, $ext, 'image/' . $ext, 'bild-' . $id . '.png', time(), $status]);
};
$i1 = $id('i1'); $i2 = $id('i2'); $iB = $id('ib'); $iX = $id('ix');
$up($A, $i1); $up($A, $i2); $up($B, $iB); $up($A, $iX, 'blocked');

// ---------- Block-Prüfung ----------
t(err(fn() => pb_clean_block($A, ['t' => 'script'])) !== '' && err(fn() => pb_clean_block($A, ['t' => 'html', 'text' => '<b>x</b>'])) !== '', 'unbekannte Block-Arten (auch „html“) abgelehnt');
t(err(fn() => pb_clean_block($A, ['t' => 'text'])) !== '', 'leerer Text-Block abgelehnt');
$b = pb_clean_block($A, ['t' => 'text', 'title' => "Hallo\x00<i>", 'text' => "Zeile <script>alert(1)</script>\u{202E}\n\n\n\nEnde", 'sz' => 'bogus']);
t($b['sz'] === 'm' && !str_contains($b['text'], "\u{202E}") && !str_contains($b['title'], "\x00"), 'Text: Steuer-/Richtungszeichen weg, ungültige Größe → M');
t(err(fn() => pb_clean_block($A, ['t' => 'image', 'upload' => $iB, 'alt' => 'x'])) !== '', 'Bild: fremder Upload abgelehnt');
t(err(fn() => pb_clean_block($A, ['t' => 'image', 'upload' => $iX, 'alt' => 'x'])) !== '', 'Bild: gesperrter Upload abgelehnt');
t(err(fn() => pb_clean_block($A, ['t' => 'image', 'upload' => 'https://evil.test/x.png', 'alt' => 'x'])) !== '', 'Bild: freie Adresse abgelehnt');
t(str_contains(err(fn() => pb_clean_block($A, ['t' => 'image', 'upload' => $i1, 'alt' => ''])), 'Alt-Text'), 'Bild: Alt-Text ist Pflicht (Barrierefreiheit)');
t(pb_clean_block($A, ['t' => 'image', 'upload' => $i1, 'alt' => 'Ein Fuchs'])['upload'] === $i1, 'Bild: eigener aktiver Upload ok');
foreach (["Label | http://shop.test/x", "Label | javascript:alert(1)", "Label | https://127.0.0.1/x", "Label | https://user:pw@booth.pm/", "nur ein Feld"] as $bad)
    t(err(fn() => pb_clean_block($A, ['t' => 'links', 'items' => $bad])) !== '', 'Link abgelehnt: ' . $bad);
$l = pb_clean_block($A, ['t' => 'links', 'items' => "Mein Booth | https://ana.booth.pm/items/1\n\nKo-fi | https://ko-fi.com/ana"]);
t(count($l['items']) === 2 && $l['items'][0]['label'] === 'Mein Booth', 'Links: Zeilen geparst');
t(err(fn() => pb_clean_block($A, ['t' => 'links', 'items' => implode("\n", array_fill(0, 9, 'A | https://ko-fi.com/ana'))])) !== '', 'Links: höchstens ' . PB_MAX_LINKS);
$future = date('Y-m-d', time() + 5 * 86400); $past = date('Y-m-d', time() - 40 * 86400);
t(err(fn() => pb_clean_block($A, ['t' => 'events', 'items' => '31.12.2030 | Party'])) !== '' && err(fn() => pb_clean_block($A, ['t' => 'events', 'items' => '2026-02-30 | Party'])) !== '' && err(fn() => pb_clean_block($A, ['t' => 'events', 'items' => $future . ' | '])) !== '', 'Events: Datum JJJJ-MM-TT und Titel Pflicht');
$ev = pb_clean_block($A, ['t' => 'events', 'items' => "$future | Tanzabend | Welt A | https://vrchat.com/home/world/wrld_1\n$past | Altes Event"]);
t(count($ev['items']) === 2, 'Events gespeichert (auch vergangene)');
t(err(fn() => pb_clean_block($A, ['t' => 'gallery', 'uploads' => [$i1, $iB]])) !== '' && err(fn() => pb_clean_block($A, ['t' => 'gallery', 'uploads' => []])) !== '', 'Galerie: nur eigene aktive Bilder, mindestens eins');
t(pb_clean_block($A, ['t' => 'gallery', 'uploads' => [$i1, $i2, $i1]])['uploads'] === [$i1, $i2], 'Galerie: Dopplungen entfernt');

// ---------- Speichern & Reihenfolge ----------
$p = pb_save($A, null, ['t' => 'text', 'title' => 'Über <b>mich</b>', 'text' => 'Ich baue Avatare & "Welten".', 'sz' => 'l']);
pb_save($A, null, ['t' => 'links', 'items' => 'Booth | https://ana.booth.pm/items/1', 'sz' => 's']);
pb_save($A, null, ['t' => 'events', 'items' => "$future | Tanzabend | Welt A\n$past | Altes Event", 'title' => 'Termine']);
pb_save($A, null, ['t' => 'image', 'upload' => $i1, 'alt' => 'Fuchs <img onerror=1>', 'caption' => 'Mein "Fuchs"', 'sz' => 'm']);
pb_save($A, null, ['t' => 'gallery', 'uploads' => [$i1, $i2], 'title' => 'Bilder']);
$pg = pb_get('profile', (string)$A);
t(count($pg['blocks']) === 5 && array_column($pg['blocks'], 't') === ['text', 'links', 'events', 'image', 'gallery'], 'fünf Blöcke gespeichert');
pb_move($A, 4, -1); pb_move($A, 0, -1); pb_move($A, 4, 1);
t(array_column(pb_get('profile', (string)$A)['blocks'], 't') === ['text', 'links', 'events', 'gallery', 'image'], 'Reihenfolge ändern (Ränder bleiben stabil)');
pb_save($A, 3, ['t' => 'gallery', 'uploads' => [$i2], 'title' => 'Bilder']); pb_move($A, 3, 1);
t(err(fn() => pb_save($A, 0, ['t' => 'links', 'items' => 'A | https://ko-fi.com/ana'])) !== '', 'Art eines Blocks nicht änderbar');
t(err(fn() => pb_save($A, 99, ['t' => 'text', 'text' => 'x'])) !== '', 'unbekannter Block');
t(pb_get('profile', (string)$B)['blocks'] === [], 'andere Konten sehen/ändern nichts (Besitzer = eigenes Konto)');
for ($k = count(pb_get('profile', (string)$A)['blocks']); $k < PB_MAX_BLOCKS; $k++) pb_save($A, null, ['t' => 'text', 'text' => 'Block ' . $k]);
t(str_contains(err(fn() => pb_save($A, null, ['t' => 'text', 'text' => 'zu viel'])), 'Höchstens'), 'höchstens ' . PB_MAX_BLOCKS . ' Blöcke');
// Gesamtgröße
$big = str_repeat('ä', 1500);
$P2 = auth_create('pbc' . $tag, 'Test-Passwort-123!', $rid, 'Pb Cy'); $old($P2);
$e2 = ''; for ($k = 0; $k < PB_MAX_BLOCKS && $e2 === ''; $k++) $e2 = err(fn() => pb_save($P2, null, ['t' => 'text', 'text' => $big . $k]));
t($e2 === '' || str_contains($e2, 'zu groß'), 'Gesamtgröße der Seite begrenzt (passt in TEXT)');
t(strlen((string)$db->query("SELECT data FROM gn_page_blocks WHERE owner_ref = '" . $P2 . "'")->fetchColumn()) <= PB_MAX_JSON, 'gespeicherte Daten ≤ ' . PB_MAX_JSON . ' Byte');

// ---------- Anzeige ----------
t(pb_cards($A) === [], 'nicht veröffentlicht: keine Karten');
t(err(fn() => pb_publish($B, true)) !== '', 'Veröffentlichen ohne Blöcke abgelehnt');
pb_publish($A, true);
$cards = pb_cards($A);
$all = implode("\n", array_column($cards, 'html'));
if (getenv('PB_DEBUG')) { echo json_encode(array_column($cards,'sz')), "\n", $all, "\n"; }
t(count($cards) >= 5 && $cards[0]['sz'] === 'l' && $cards[1]['sz'] === 's', 'Karten mit Größe aus dem Block');
t(!str_contains($all, '<script') && !str_contains($all, '<b>') && !str_contains($all, 'onerror=1>') && str_contains($all, '&lt;b&gt;mich&lt;/b&gt;') && str_contains($all, 'Fuchs &lt;img onerror=1&gt;'), 'Ausgabe: alle Werte maskiert, kein HTML/Skript');
t(str_contains($all, 'https://up.gn.example.test/' . $i1 . '.png') && str_contains($all, 'alt="Fuchs') && str_contains($all, 'width="800"'), 'Bild: aus dem Upload-Dienst, mit Alt-Text und Größe');
t(str_contains($all, 'Tanzabend') && !str_contains($all, 'Altes Event') && str_contains($all, date('d.m.Y', time() + 5 * 86400)), 'Events: vergangene ausgeblendet, Datum deutsch');
t(substr_count($all, 'rel="noopener noreferrer nofollow ugc"') >= 1 && !preg_match('#href="http://#', $all), 'Links: nur https, rel gesetzt');
// Upload später gesperrt → verschwindet
$db->prepare("UPDATE upload_files SET status = 'blocked' WHERE id = ?")->execute([$i1]);
$all2 = implode("\n", array_column(pb_cards($A), 'html'));
t(!str_contains($all2, $i1 . '.png') && str_contains($all2, $i2), 'gesperrter Upload verschwindet von der Seite');
$db->prepare("UPDATE upload_files SET status = 'active' WHERE id = ?")->execute([$i1]);
$db->prepare('UPDATE upload_files SET user_id = ? WHERE id = ?')->execute([$B, $i2]);
t(!str_contains(implode("\n", array_column(pb_cards($A), 'html')), $i2 . '.png'), 'Upload, der nicht mehr dem Konto gehört, wird nicht gezeigt');
unlink(UPL_DIR . '/upload.conf'); upl_conf(true);
t(!str_contains(implode("\n", array_column(pb_cards($A), 'html')), '<img'), 'ohne Upload-Dienst keine Bilder');
file_put_contents(UPL_DIR . '/upload.conf', "host=up.gn.example.test\nsite=https://gn.example.test\n"); upl_conf(true);

// ---------- Auto-Moderation ----------
$rMod = (function () use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PbMod' . $tag]); $id = (int)$db->lastInsertId(); $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, 'automod.review']); return $id; })();
$M = auth_create('pbm' . $tag, 'Test-Passwort-123!', $rMod, 'Pb Mod');
$C = auth_create('pbd' . $tag, 'Test-Passwort-123!', $rid, 'Pb Dee'); $old($C, $M);
set_setting('community_wordfilter', 'verbotenwort');   // Standardregeln der Auto-Moderation (Wortliste der Webseite)
pb_save($C, null, ['t' => 'text', 'text' => 'Harmloser Text für die Seite']); pb_publish($C, true);
t(count(pb_cards($C)) === 1, 'harmloser Text: sofort sichtbar');
pb_save($C, null, ['t' => 'text', 'text' => 'Das ist ein verbotenwort hier']);
t(pb_held(pb_get('profile', (string)$C)) && pb_cards($C) === [], 'Wortliste: ganze Seite bis zur Prüfung verborgen (zurückgehalten)');
$q = $db->query("SELECT id FROM am_queue WHERE kind = 'pageblocks' AND ref = " . $C . " AND status = 'open'")->fetchColumn();
t((int)$q > 0, 'Eintrag in der Prüf-Warteschlange (Art pageblocks)');
t(str_contains(err(fn() => am_decide((int)$q, user_load($C), 'approve', '')), 'Prüfrechte') && pb_cards($C) === [], 'ohne Prüfrecht keine Freigabe');
am_decide((int)$q, user_load($M), 'approve', '');
t(!pb_held(pb_get('profile', (string)$C)) && count(pb_cards($C)) === 2, 'Freigabe: Seite wieder sichtbar');
pb_save($C, 1, ['t' => 'text', 'text' => 'noch ein verbotenwort']);
$q2 = (int)$db->query("SELECT id FROM am_queue WHERE kind = 'pageblocks' AND ref = " . $C . " AND status = 'open'")->fetchColumn();
am_decide($q2, user_load($M), 'reject', 'Nicht erlaubt');
t(pb_held(pb_get('profile', (string)$C)) && pb_cards($C) === [], 'Ablehnung: bleibt verborgen (nie gelöscht)');
pb_save($C, 1, ['t' => 'text', 'text' => 'Jetzt ist es wieder in Ordnung']);
t(!pb_held(pb_get('profile', (string)$C)) && count(pb_cards($C)) === 2, 'Text geändert und unauffällig: Seite wieder sichtbar');
pb_delete($C, 1);
t(count(pb_get('profile', (string)$C)['blocks']) === 1, 'Block löschen');

// ---------- Editor-Oberfläche ----------
$html = pb_editor_html($A, 'ana-' . $tag, true);
t(str_contains($html, 'name="do" value="save"') && str_contains($html, 'Seite verbergen') && str_contains($html, 'data-confirm') && !preg_match('/<script(?![^>]*\ssrc=)/i', $html), 'Editor: Formulare, kein Inline-Skript');
t(str_contains(pb_editor_html($B, '', false), 'noch nicht öffentlich'), 'Editor weist darauf hin, wenn das Profil nicht öffentlich ist');
t(str_contains(pb_new_html($A, 'image'), 'required') && pb_new_html($A, 'bogus') === '', 'Formular für neue Blöcke');
t(pb_editor_post($A, ['do' => 'unpublish']) !== '' && !pb_get('profile', (string)$A)['published'], 'Seite verbergen');
t(err(fn() => pb_editor_post($A, ['do' => 'hack'])) !== '', 'unbekannte Editor-Aktion abgelehnt');

// ---------- Datenschutz ----------
t(count(pb_export($A)['page_blocks']['blocks']) === PB_MAX_BLOCKS, 'Datenexport enthält die Blöcke');
pb_user_deleted($A);
t(pb_get('profile', (string)$A)['blocks'] === [] && pb_export($A) === [], 'Konto gelöscht: Seite weg');

// ---------- Quelltext-Regeln ----------
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/pageblocks.php');
t(!preg_match('/\binnerHTML\b|\beval\s*\(|<script(?![^>]*src)/i', preg_replace('#<script src="[^"]+" defer></script>#', '', $src) ?? $src), 'Modul erzeugt keine Inline-Skripte, kein eval/innerHTML');
t(str_contains((string)file_get_contents(__DIR__ . '/../../u.php'), 'pb_cards($puid)') && str_contains((string)file_get_contents(__DIR__ . '/../../me.php'), "case 'pb':") && str_contains((string)file_get_contents(__DIR__ . '/../../inc/modules/automod.php'), "'pageblocks'"), 'in Profilseite, Mein Bereich und Auto-Moderation eingebunden');

// ---------- Wörterbuch ----------
$seen = [];
foreach (['site.tsv', 'site-99f.tsv'] as $f) foreach (is_file(__DIR__ . '/../../assets/i18n/' . $f) ? file(__DIR__ . '/../../assets/i18n/' . $f, FILE_IGNORE_NEW_LINES) : [] as $line) {
    if ($line === '' || strpos($line, '//') === 0) continue;
    $de = trim(explode("\t", $line)[0]);
    $seen[$de] = ($seen[$de] ?? 0) + 1;
}
t(!array_filter($seen, fn($c) => $c > 1), 'Wörterbuch ohne doppelte Einträge');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
