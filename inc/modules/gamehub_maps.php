<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – Phase 2: interaktive Spielkarten (Bildkarten mit Markern, Sammel-Fortschritt, JSON-Import/-Export).
 *
 *  - Eigene Tabellen im Modul „gamehub“ (gh_migrate_v2, nur hinzufügend): maps, map_cats, map_markers, map_found, map_imports.
 *  - Kartenbilder werden hochgeladen (nie Spiel-Assets im Repo): Moderation (Recht gamehub.moderate) direkt freigegeben, Community-Vorschläge
 *    warten auf Prüfung. Pflicht: Quelle/Lizenz-Hinweis + Bestätigung „ich darf dieses Bild verwenden“. Das Bild wird mit GD neu kodiert
 *    (entfernt EXIF/XMP und eingebettete Fremdinhalte) und liegt unter data/uploads/gamehub/maps/ (nicht direkt abrufbar, Auslieferung über gamehub.php?mapimg=…).
 *  - Marker: Kategorie (je Karte frei: Name, Farbe, Symbol), Titel, Beschreibung (Klartext, beim Anzeigen escaped), x/y in Bildpunkten, Spoiler-Flag.
 *    Vorschläge der Community → Prüf-Warteschlange (wie Cheats), Moderation setzt direkt frei.
 *  - Fortschritt „gefunden“: je Konto in der Datenbank (map_found); Gäste nur im Browser (localStorage, siehe assets/js/gamehub-map.js).
 *  - Austauschformat „gn-gamemap-v1“ (docs/gamehub-maps-json.md): streng geprüft, Import nur Moderation, Export für alle (nur freigegebene Marker).
 *  - Kein 18+-Inhalt. Panik/Wartung sperren neue Beiträge wie bei den Cheats; Lesen und eigener Fortschritt bleiben möglich.
 * Studiert (nur Ideen, nichts kopiert): Leaflet-Dokumentation (CRS.Simple, ImageOverlay), PHP-Handbuch zu getimagesize/GD, PNG-/JPEG-Spezifikation (Metadaten).
 */
require_once __DIR__ . '/gamehub.php';

const GH_MAP_FORMAT = 'gn-gamemap-v1';
const GH_MAP_MAX_BYTES = 20971520;          // 20 MB je Bild
const GH_MAP_MIN_SIDE = 64;
const GH_MAP_MAX_SIDE = 8192;
const GH_MAP_MAX_PIXELS = 40000000;         // 40 Megapixel (GD braucht ~5 Byte je Pixel)
const GH_MAP_NAME_MAX = 80;
const GH_MAP_SOURCE_MIN = 8;
const GH_MAP_SOURCE_MAX = 300;
const GH_MAPS_PER_GAME = 30;
const GH_MAP_CATS_MAX = 40;
const GH_MAP_CAT_NAME_MAX = 40;
const GH_MARKER_TITLE_MAX = 100;
const GH_MARKER_BODY_MAX = 1000;
const GH_MAP_MARKERS_MAX = 3000;            // je Karte (freigegebene + wartende)
const GH_MAP_PROPOSALS_PER_DAY = 3;         // Kartenvorschläge je Konto in 24 Stunden
const GH_MARKER_PROPOSALS_PER_DAY = 30;
const GH_MARKER_PENDING_MAX = 100;          // wartende Marker je Konto
const GH_MIO_MAX_BYTES = 2097152;
const GH_MIO_MAX_ROWS = 3000;
const GH_MIO_DEPTH = 6;
const GH_MAP_DEFAULT_COLORS = ['#e8a33d', '#3aa0ff', '#e5736a', '#50c878', '#b48cf2', '#2ec4b6', '#f06fb0', '#c9c9c9'];
const GH_MAP_STATUS = ['pending' => 'In Prüfung', 'approved' => 'Freigegeben', 'rejected' => 'Abgelehnt', 'removed' => 'Entfernt'];

// ---------------------------------------------------------------- Prüfen von Texten, Farben, Symbolen, Koordinaten

/** Freitext eines Markers/einer Karte: Länge, keine Steuer-/Richtungszeichen, keine Links oder Adressen (Anzeige immer escaped) → bereinigter Text; wirft GhRule */
function gh_map_text(string $s, int $min, int $max, string $what, bool $multiline = false): string {
    $s = $multiline ? gm_text($s, $max + 1) : gm_line($s, $max + 1);
    $s = (string)preg_replace('/[\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s);   // unsichtbare Richtungs-/Breitenzeichen
    if (mb_strlen($s) < $min) throw new GhRule($what . ' ist zu kurz (mindestens ' . $min . ' Zeichen).');
    if (mb_strlen($s) > $max) throw new GhRule($what . ' ist zu lang (höchstens ' . $max . ' Zeichen).');
    if ($s !== '' && gh_text_has_link(mb_strtolower((string)preg_replace('/\s+/u', ' ', $s)))) throw new GhRule($what . ': Links und Webadressen sind nicht erlaubt – bitte nur Text.');
    return $s;
}
/** Quelle/Lizenz-Hinweis: Freitext (darf eine Adresse nennen, wird nie als Link ausgegeben) */
function gh_map_source(string $s): string {
    $s = gm_line($s, GH_MAP_SOURCE_MAX + 1);
    $s = (string)preg_replace('/[\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s);
    if (mb_strlen($s) < GH_MAP_SOURCE_MIN) throw new GhRule('Bitte Quelle und Lizenz des Bildes angeben (mindestens ' . GH_MAP_SOURCE_MIN . ' Zeichen).');
    if (mb_strlen($s) > GH_MAP_SOURCE_MAX) throw new GhRule('Die Quellenangabe ist zu lang (höchstens ' . GH_MAP_SOURCE_MAX . ' Zeichen).');
    return $s;
}
function gh_map_color(string $c): string {
    $c = strtolower(trim($c));
    if (!preg_match('/^#[0-9a-f]{6}$/', $c)) throw new GhRule('Farbe ungültig – erwartet wird z. B. #e8a33d.');
    return $c;
}
/** Symbol einer Kategorie: ein einzelnes Emoji/Zeichen (höchstens 2 Zeichen-Einheiten), nichts, was Markup sein könnte; leer → 📍 */
function gh_map_icon(string $s): string {
    $s = trim(gm_line($s, 24));
    if ($s === '') return '📍';
    if (strlen($s) > 32 || preg_match('/[<>&"\'`\\\\]/u', $s)) throw new GhRule('Symbol ungültig – bitte ein einzelnes Emoji oder Zeichen.');
    if (preg_match('/[\p{Z}\p{C}]/u', str_replace(["\u{200D}", "\u{FE0F}"], '', $s))) throw new GhRule('Symbol ungültig – keine Leer- oder Steuerzeichen.');
    $n = function_exists('grapheme_strlen') ? (int)grapheme_strlen($s) : mb_strlen($s);
    if ($n < 1 || $n > 2) throw new GhRule('Symbol ungültig – ein einzelnes Emoji oder Zeichen (höchstens 2).');
    return $s;
}
/** Koordinate in Bildpunkten (Zahl oder Zahl als Text) → ganze Zahl innerhalb 0…$max */
function gh_map_coord($v, int $max, string $what): int {
    if (is_string($v)) {
        $v = trim($v);
        if (!preg_match('/^\d{1,5}(?:[.,]\d{1,4})?$/', $v)) throw new GhRule($what . ' muss eine Zahl sein.');
        $v = (float)str_replace(',', '.', $v);
    } elseif (is_int($v)) $v = (float)$v;
    elseif (!is_float($v)) throw new GhRule($what . ' muss eine Zahl sein.');
    if (!is_finite($v) || $v < 0 || $v > $max) throw new GhRule($what . ' liegt außerhalb des Bildes (0 bis ' . $max . ').');
    return (int)round($v);
}

// ---------------------------------------------------------------- Bilder: prüfen, Metadaten entfernen, ablegen, ausliefern

function gh_map_dir(): string {
    $d = DATA_DIR . '/uploads/gamehub/maps';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    $h = dirname($d) . '/.htaccess';
    if (!is_file($h)) @file_put_contents($h, "Require all denied\n");
    return $d;
}
function gh_map_file_ok(string $f): bool { return (bool)preg_match('/^m[0-9a-f]{24}$/', $f); }

/**
 * Upload prüfen und neu kodiert ablegen → ['file','mime','w','h','size']. Nur PNG/JPEG/WebP, höchstens 20 MB, 64–8192 Pixel je Seite, höchstens 40 Megapixel.
 * Mit GD neu kodiert: EXIF/XMP/Kommentare und angehängte Fremddaten sind danach weg; die Auflösung bleibt erhalten.
 * $file ist ein Eintrag aus $_FILES; Tests setzen $GLOBALS['__gm_test_upload'] statt is_uploaded_file.
 */
function gh_map_img_store($file): array {
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || (string)($file['tmp_name'] ?? '') === '') throw new GhRule('Bitte ein Kartenbild wählen.');
    $tmp = (string)$file['tmp_name'];
    $uploaded = !empty($GLOBALS['__gm_test_upload']) ? is_file($tmp) : is_uploaded_file($tmp);
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$uploaded) throw new GhRule('Upload fehlgeschlagen oder Datei zu groß (höchstens 20 MB).');
    $size = (int)@filesize($tmp);
    if ($size <= 0 || $size > GH_MAP_MAX_BYTES) throw new GhRule('Das Bild ist zu groß (höchstens 20 MB).');
    $info = @getimagesize($tmp);
    $types = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_WEBP => 'image/webp'];
    if (!$info || !isset($types[$info[2]])) throw new GhRule('Nur Bilder im Format PNG, JPEG oder WebP.');
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < GH_MAP_MIN_SIDE || $h < GH_MAP_MIN_SIDE || $w > GH_MAP_MAX_SIDE || $h > GH_MAP_MAX_SIDE) throw new GhRule('Ungültige Bildgröße (' . GH_MAP_MIN_SIDE . '–' . GH_MAP_MAX_SIDE . ' Pixel je Seite).');
    if ($w * $h > GH_MAP_MAX_PIXELS) throw new GhRule('Das Bild hat zu viele Pixel (höchstens 40 Megapixel).');
    if (!function_exists('imagecreatefromstring')) throw new GhRule('Die Bildverarbeitung (GD) ist auf diesem Server nicht verfügbar.');
    $need = $w * $h * 5 + 48 * 1048576;   // Bild + Kopie + Reserve
    $lim = ini_get('memory_limit');
    if ($lim !== '-1' && $lim !== false) {
        $b = (int)$lim; $u = strtolower(substr((string)$lim, -1));
        $b *= $u === 'g' ? 1073741824 : ($u === 'm' ? 1048576 : ($u === 'k' ? 1024 : 1));
        if ($b < $need) { @ini_set('memory_limit', (string)$need); if ((int)ini_get('memory_limit') < $need && ini_get('memory_limit') !== '-1') throw new GhRule('Das Bild ist für die Verarbeitung auf diesem Server zu groß.'); }
    }
    $im = @imagecreatefromstring((string)file_get_contents($tmp));
    if (!$im) throw new GhRule('Das Bild ist beschädigt oder nicht lesbar.');
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {   // Drehung aus den Metadaten übernehmen, bevor diese wegfallen
        $ex = @exif_read_data($tmp);
        $o = is_array($ex) ? (int)($ex['Orientation'] ?? 1) : 1;
        $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($rot !== 0 && ($r = @imagerotate($im, $rot, 0))) { imagedestroy($im); $im = $r; if ($rot !== 180) [$w, $h] = [$h, $w]; }
    }
    $file24 = 'm' . bin2hex(random_bytes(12));
    $dest = gh_map_dir() . '/' . $file24;
    $ok = false; $mime = $types[$info[2]];
    if ($info[2] === IMAGETYPE_PNG) { imagealphablending($im, false); imagesavealpha($im, true); $ok = @imagepng($im, $dest, 6); }
    elseif ($info[2] === IMAGETYPE_WEBP) { imagealphablending($im, false); imagesavealpha($im, true); $ok = @imagewebp($im, $dest, defined('IMG_WEBP_LOSSLESS') ? IMG_WEBP_LOSSLESS : 92); }
    else { imageinterlace($im, true); $ok = @imagejpeg($im, $dest, 92); }
    imagedestroy($im);
    if (!$ok || !is_file($dest)) { @unlink($dest); throw new GhRule('Das Bild konnte nicht gespeichert werden.'); }
    @chmod($dest, 0640);
    return ['file' => $file24, 'mime' => $mime, 'w' => $w, 'h' => $h, 'size' => (int)filesize($dest)];
}
function gh_map_img_delete(string $file): void { if (gh_map_file_ok($file)) @unlink(gh_map_dir() . '/' . $file); }

// ---------------------------------------------------------------- Lesen

function gh_map(int $id, ?Db $db = null): ?array {
    if ($id <= 0) return null;
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT m.*, g.title AS game_title FROM maps m LEFT JOIN games g ON g.qid = m.game WHERE m.id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
/** Darf diese Person die Karte (und das Bild) sehen? Freigegeben: alle; wartend/abgelehnt/entfernt: Moderation und Einreichende(r) */
function gh_map_visible(array $m, ?array $u): bool {
    if ($m['status'] === 'approved') return true;
    if (!$u) return false;
    if (gh_is_moderator($u)) return true;
    return $m['status'] !== 'removed' && (int)$m['author'] > 0 && (int)$m['author'] === (int)$u['id'];
}
function gh_maps_for_game(int $qid, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT m.*, (SELECT COUNT(*) FROM map_markers k WHERE k.map = m.id AND k.status = 'approved') AS n_markers FROM maps m WHERE m.game = ? AND m.status = 'approved' ORDER BY m.name, m.id LIMIT " . GH_MAPS_PER_GAME);
    $st->execute([$qid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_maps_latest(int $n = 6, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT m.id, m.name, m.game, g.title AS game_title, (SELECT COUNT(*) FROM map_markers k WHERE k.map = m.id AND k.status = 'approved') AS n_markers FROM maps m JOIN games g ON g.qid = m.game WHERE m.status = 'approved' AND g.deleted = 0 ORDER BY m.reviewed DESC, m.id DESC LIMIT " . max(1, min(50, $n)));
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_map_cats(int $map, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM map_cats WHERE map = ? ORDER BY sort, id LIMIT ' . GH_MAP_CATS_MAX); $st->execute([$map]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['id']] = $r;
    return $o;
}
/** Freigegebene Marker einer Karte (Reihenfolge: Kategorie, Titel) – für die Seite */
function gh_markers(int $map, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT k.* FROM map_markers k LEFT JOIN map_cats c ON c.id = k.cat WHERE k.map = ? AND k.status = 'approved' ORDER BY COALESCE(c.sort, 9999), k.cat, k.title, k.id LIMIT " . GH_MAP_MARKERS_MAX);
    $st->execute([$map]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_marker(int $id, ?Db $db = null): ?array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT k.*, m.name AS map_name, m.game AS game, g.title AS game_title FROM map_markers k JOIN maps m ON m.id = k.map LEFT JOIN games g ON g.qid = m.game WHERE k.id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
function gh_map_queue(?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT m.*, g.title AS game_title FROM maps m LEFT JOIN games g ON g.qid = m.game WHERE m.status = 'pending' ORDER BY m.created ASC LIMIT 100"); $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Wartende Marker (alle Karten oder eine) */
function gh_marker_queue(int $map = 0, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT k.*, m.name AS map_name, c.name AS cat_name, c.icon AS cat_icon FROM map_markers k JOIN maps m ON m.id = k.map LEFT JOIN map_cats c ON c.id = k.cat WHERE k.status = 'pending' AND m.status = 'approved'" . ($map > 0 ? ' AND k.map = ?' : '') . ' ORDER BY k.created ASC LIMIT 200');
    $st->execute($map > 0 ? [$map] : []);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_marker_queue_by_map(?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT m.id, m.name, g.title AS game_title, COUNT(*) AS n FROM map_markers k JOIN maps m ON m.id = k.map LEFT JOIN games g ON g.qid = m.game WHERE k.status = 'pending' AND m.status = 'approved' GROUP BY m.id, m.name, g.title ORDER BY m.id LIMIT 100"); $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_maps_mine(int $uid, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT m.*, g.title AS game_title FROM maps m LEFT JOIN games g ON g.qid = m.game WHERE m.author = ? ORDER BY m.id DESC LIMIT 30'); $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_markers_mine(int $uid, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT k.*, m.name AS map_name, m.game AS game FROM map_markers k JOIN maps m ON m.id = k.map WHERE k.author = ? ORDER BY k.id DESC LIMIT 30'); $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Rechte-Prüfung für Moderations-Aktionen (mit Protokoll bei Verweigerung) */
function gh_map_mod_only(?array $u, string $what): array {
    $u = gm_require_user($u);
    if (!gh_is_moderator($u)) {
        audit('Aktion verweigert', 'Fehlendes Recht: gamehub.moderate (' . $what . ')', 'warn', $u);
        throw new GhRule('Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS['gamehub.moderate'][0] ?? 'gamehub.moderate') . '“.');
    }
    return $u;
}

// ---------------------------------------------------------------- Karten anlegen und prüfen

/** Karte hochladen: Moderation → sofort freigegeben, sonst Vorschlag in der Prüf-Warteschlange → Karten-ID */
function gh_map_create(?array $u, int $qid, array $in, $file, ?Db $db = null): int {
    $u = gm_require_user($u);
    if (($why = gh_pause_reason()) !== '') throw new GhRule($why);
    $db = $db ?: gh_db();
    if (!gh_game($qid, $db)) throw new GhRule('Spiel nicht gefunden.');
    if (empty($in['rights'])) throw new GhRule('Bitte bestätigen, dass du dieses Bild verwenden darfst.');
    $name = gh_map_text((string)($in['name'] ?? ''), 2, GH_MAP_NAME_MAX, 'Der Kartenname');
    $source = gh_map_source((string)($in['source'] ?? ''));
    $mod = gh_is_moderator($u); $uid = (int)$u['id'];
    gm_rate('ghmap', $uid, 3);
    if (!$mod) {
        $st = $db->prepare('SELECT COUNT(*) FROM maps WHERE author = ? AND created > ?'); $st->execute([$uid, time() - 86400]);
        if ((int)$st->fetchColumn() >= GH_MAP_PROPOSALS_PER_DAY) throw new GhRule('Heute schon ' . GH_MAP_PROPOSALS_PER_DAY . ' Karten vorgeschlagen – bitte morgen weiter.');
    }
    $st = $db->prepare("SELECT COUNT(*) FROM maps WHERE game = ? AND status IN ('pending', 'approved')"); $st->execute([$qid]);
    if ((int)$st->fetchColumn() >= GH_MAPS_PER_GAME) throw new GhRule('Für dieses Spiel gibt es schon ' . GH_MAPS_PER_GAME . ' Karten.');
    $st = $db->prepare("SELECT 1 FROM maps WHERE game = ? AND status IN ('pending', 'approved') AND name = ?"); $st->execute([$qid, $name]);
    if ($st->fetchColumn()) throw new GhRule('Eine Karte mit diesem Namen gibt es für das Spiel schon.');
    $img = gh_map_img_store($file);   // erst zuletzt speichern, damit bei einem Regelfehler keine Datei liegen bleibt
    try {
        $now = time();
        $db->prepare('INSERT INTO maps (game, name, file, mime, w, h, size, source, rights, status, author, created, reviewed_by, reviewed) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)')
           ->execute([$qid, $name, $img['file'], $img['mime'], $img['w'], $img['h'], $img['size'], $source, $mod ? 'approved' : 'pending', $uid, $now, $mod ? $uid : 0, $mod ? $now : 0]);
        $id = (int)$db->lastInsertId();
    } catch (Throwable $e) { gh_map_img_delete($img['file']); throw new GhRule('Die Karte konnte nicht gespeichert werden.'); }
    audit('GhostGames: Karte ' . ($mod ? 'angelegt' : 'vorgeschlagen'), '#' . $id . ' · ' . gh_qid_label($qid) . ' · ' . mb_substr($name, 0, 60) . ' · ' . $img['w'] . '×' . $img['h'], 'info', $u);
    return $id;
}

function gh_map_moderate(?array $u, int $id, string $decision, string $note = '', ?Db $db = null): void {
    $u = gh_map_mod_only($u, 'Karte prüfen');
    if (!in_array($decision, ['approve', 'reject'], true)) throw new GhRule('Unbekannte Entscheidung.');
    $db = $db ?: gh_db();
    $m = gh_map($id, $db);
    if (!$m || $m['status'] !== 'pending') throw new GhRule('Karte nicht gefunden oder schon entschieden.');
    $note = gm_line($note, 300);
    if ($decision === 'reject' && mb_strlen($note) < 3) throw new GhRule('Bitte kurz den Grund der Ablehnung angeben.');
    $db->prepare('UPDATE maps SET status = ?, reviewed_by = ?, reviewed = ?, note = ?' . ($decision === 'reject' ? ", file = ''" : '') . ' WHERE id = ?')
       ->execute([$decision === 'approve' ? 'approved' : 'rejected', (int)$u['id'], time(), $note, $id]);
    if ($decision === 'reject') gh_map_img_delete((string)$m['file']);   // abgelehnte Bilder werden nicht aufbewahrt
    audit('GhostGames: Karte ' . ($decision === 'approve' ? 'freigegeben' : 'abgelehnt'), '#' . $id . ' · ' . gh_qid_label((int)$m['game']) . ($note !== '' ? ' · ' . $note : ''), $decision === 'approve' ? 'info' : 'warn', $u);
}
/** Karte ausblenden (Moderation). Marker und Fortschritt bleiben erhalten; die Karte ist nur nicht mehr öffentlich. */
function gh_map_remove(?array $u, int $id, ?Db $db = null): void {
    $u = gh_map_mod_only($u, 'Karte entfernen');
    $db = $db ?: gh_db();
    $m = gh_map($id, $db);
    if (!$m || $m['status'] !== 'approved') throw new GhRule('Karte nicht gefunden.');
    $db->prepare("UPDATE maps SET status = 'removed', reviewed_by = ?, reviewed = ? WHERE id = ?")->execute([(int)$u['id'], time(), $id]);
    audit('GhostGames: Karte entfernt', '#' . $id . ' · ' . gh_qid_label((int)$m['game']) . ' · ' . mb_substr((string)$m['name'], 0, 60), 'warn', $u);
}

// ---------------------------------------------------------------- Kategorien (nur Moderation)

/** Kategorie anlegen ($in['id'] > 0: ändern) → ID */
function gh_map_cat_save(?array $u, int $map, array $in, ?Db $db = null): int {
    $u = gh_map_mod_only($u, 'Kategorie');
    $db = $db ?: gh_db();
    $m = gh_map($map, $db);
    if (!$m || $m['status'] !== 'approved') throw new GhRule('Karte nicht gefunden.');
    $name = gh_map_text((string)($in['name'] ?? ''), 1, GH_MAP_CAT_NAME_MAX, 'Der Kategoriename');
    $color = gh_map_color((string)($in['color'] ?? ''));
    $icon = gh_map_icon((string)($in['icon'] ?? ''));
    $cats = gh_map_cats($map, $db);
    $id = (int)($in['id'] ?? 0);
    if ($id > 0 && !isset($cats[$id])) throw new GhRule('Kategorie nicht gefunden.');
    foreach ($cats as $cid => $c) if ($cid !== $id && gh_norm((string)$c['name']) === gh_norm($name)) throw new GhRule('Eine Kategorie mit diesem Namen gibt es schon.');
    if ($id > 0) {
        $db->prepare('UPDATE map_cats SET name = ?, color = ?, icon = ? WHERE id = ? AND map = ?')->execute([$name, $color, $icon, $id, $map]);
        audit('GhostGames: Kategorie geändert', '#' . $id . ' · Karte #' . $map . ' · ' . $name, 'info', $u);
        return $id;
    }
    if (count($cats) >= GH_MAP_CATS_MAX) throw new GhRule('Höchstens ' . GH_MAP_CATS_MAX . ' Kategorien je Karte.');
    $db->prepare('INSERT INTO map_cats (map, name, color, icon, sort) VALUES (?, ?, ?, ?, ?)')->execute([$map, $name, $color, $icon, count($cats)]);
    $id = (int)$db->lastInsertId();
    audit('GhostGames: Kategorie angelegt', '#' . $id . ' · Karte #' . $map . ' · ' . $name, 'info', $u);
    return $id;
}
function gh_map_cat_delete(?array $u, int $id, ?Db $db = null): void {
    $u = gh_map_mod_only($u, 'Kategorie löschen');
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM map_cats WHERE id = ?'); $st->execute([$id]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new GhRule('Kategorie nicht gefunden.');
    $st = $db->prepare('SELECT COUNT(*) FROM map_markers WHERE cat = ?'); $st->execute([$id]);
    if ((int)$st->fetchColumn() > 0) throw new GhRule('Die Kategorie wird noch von Markern verwendet – erst die Marker entfernen.');
    $db->prepare('DELETE FROM map_cats WHERE id = ?')->execute([$id]);
    audit('GhostGames: Kategorie gelöscht', '#' . $id . ' · Karte #' . (int)$c['map'] . ' · ' . $c['name'], 'warn', $u);
}

// ---------------------------------------------------------------- Marker

/** Titel, Beschreibung, Koordinaten prüfen → [title, body, x, y]; wirft GhRule */
function gh_marker_clean(array $map, $title, $body, $x, $y): array {
    if (!is_string($title)) throw new GhRule('Titel fehlt oder ist kein Text.');
    if ($body !== null && !is_string($body)) throw new GhRule('Beschreibung ist kein Text.');
    return [gh_map_text($title, 2, GH_MARKER_TITLE_MAX, 'Der Titel'), gh_map_text((string)($body ?? ''), 0, GH_MARKER_BODY_MAX, 'Die Beschreibung', true),
        gh_map_coord($x, (int)$map['w'], 'x'), gh_map_coord($y, (int)$map['h'], 'y')];
}
function gh_marker_count(int $map, ?Db $db = null): int {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT COUNT(*) FROM map_markers WHERE map = ? AND status IN ('pending', 'approved')"); $st->execute([$map]);
    return (int)$st->fetchColumn();
}
function gh_marker_key(string $title, int $x, int $y): string { return gh_norm($title) . '|' . $x . '|' . $y; }

/** Marker einreichen (Moderation: sofort freigegeben, sonst Prüf-Warteschlange) → ID */
function gh_marker_submit(?array $u, int $mapId, array $in, ?Db $db = null): int {
    $u = gm_require_user($u);
    if (($why = gh_pause_reason()) !== '') throw new GhRule($why);
    $db = $db ?: gh_db();
    $m = gh_map($mapId, $db);
    if (!$m || $m['status'] !== 'approved') throw new GhRule('Karte nicht gefunden.');
    $cats = gh_map_cats($mapId, $db);
    $cat = (int)($in['cat'] ?? 0);
    if (!isset($cats[$cat])) throw new GhRule('Bitte eine Kategorie wählen.');
    [$title, $body, $x, $y] = gh_marker_clean($m, (string)($in['title'] ?? ''), (string)($in['body'] ?? ''), (string)($in['x'] ?? ''), (string)($in['y'] ?? ''));
    $spoiler = !empty($in['spoiler']) && $in['spoiler'] !== '0' ? 1 : 0;
    $uid = (int)$u['id']; $mod = gh_is_moderator($u);
    gm_rate('ghmarker', $uid, 6);
    if (!$mod) {
        $st = $db->prepare('SELECT COUNT(*) FROM map_markers WHERE author = ? AND created > ?'); $st->execute([$uid, time() - 86400]);
        if ((int)$st->fetchColumn() >= GH_MARKER_PROPOSALS_PER_DAY) throw new GhRule('Heute schon ' . GH_MARKER_PROPOSALS_PER_DAY . ' Marker vorgeschlagen – bitte morgen weiter.');
        $st = $db->prepare("SELECT COUNT(*) FROM map_markers WHERE author = ? AND status = 'pending'"); $st->execute([$uid]);
        if ((int)$st->fetchColumn() >= GH_MARKER_PENDING_MAX) throw new GhRule('Es warten schon ' . GH_MARKER_PENDING_MAX . ' deiner Marker auf Prüfung – bitte etwas Geduld.');
    }
    if (gh_marker_count($mapId, $db) >= GH_MAP_MARKERS_MAX) throw new GhRule('Diese Karte hat schon die höchste Zahl an Markern (' . GH_MAP_MARKERS_MAX . ').');
    $key = gh_marker_key($title, $x, $y);
    $st = $db->prepare("SELECT title, x, y FROM map_markers WHERE map = ? AND status <> 'rejected' AND x = ? AND y = ?"); $st->execute([$mapId, $x, $y]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (gh_marker_key((string)$r['title'], (int)$r['x'], (int)$r['y']) === $key) throw new GhRule('Diesen Marker gibt es schon.');
    $now = time();
    $db->prepare('INSERT INTO map_markers (map, cat, title, body, x, y, spoiler, status, author, created, reviewed_by, reviewed) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$mapId, $cat, $title, $body, $x, $y, $spoiler, $mod ? 'approved' : 'pending', $uid, $now, $mod ? $uid : 0, $mod ? $now : 0]);
    $id = (int)$db->lastInsertId();
    audit('GhostGames: Marker ' . ($mod ? 'angelegt' : 'vorgeschlagen'), '#' . $id . ' · Karte #' . $mapId . ' · ' . mb_substr($title, 0, 60), 'info', $u);
    return $id;
}
function gh_marker_moderate(?array $u, int $id, string $decision, string $note = '', ?Db $db = null): void {
    $u = gh_map_mod_only($u, 'Marker prüfen');
    if (!in_array($decision, ['approve', 'reject'], true)) throw new GhRule('Unbekannte Entscheidung.');
    $db = $db ?: gh_db();
    $k = gh_marker($id, $db);
    if (!$k || $k['status'] !== 'pending') throw new GhRule('Marker nicht gefunden oder schon entschieden.');
    $note = gm_line($note, 300);
    if ($decision === 'reject' && mb_strlen($note) < 3) throw new GhRule('Bitte kurz den Grund der Ablehnung angeben.');
    $db->prepare('UPDATE map_markers SET status = ?, reviewed_by = ?, reviewed = ?, note = ? WHERE id = ?')->execute([$decision === 'approve' ? 'approved' : 'rejected', (int)$u['id'], time(), $note, $id]);
    audit('GhostGames: Marker ' . ($decision === 'approve' ? 'freigegeben' : 'abgelehnt'), '#' . $id . ' · Karte #' . (int)$k['map'] . ($note !== '' ? ' · ' . $note : ''), $decision === 'approve' ? 'info' : 'warn', $u);
}
/** Marker endgültig entfernen (samt Fortschritts-Häkchen) – nur Moderation */
function gh_marker_delete(?array $u, int $id, ?Db $db = null): void {
    $u = gh_map_mod_only($u, 'Marker löschen');
    $db = $db ?: gh_db();
    $k = gh_marker($id, $db);
    if (!$k) throw new GhRule('Marker nicht gefunden.');
    $db->prepare('DELETE FROM map_found WHERE marker = ?')->execute([$id]);
    $db->prepare('DELETE FROM map_markers WHERE id = ?')->execute([$id]);
    audit('GhostGames: Marker gelöscht', '#' . $id . ' · Karte #' . (int)$k['map'] . ' · ' . mb_substr((string)$k['title'], 0, 60), 'warn', $u);
}

// ---------------------------------------------------------------- Fortschritt „gefunden“ (angemeldet: Datenbank, Gäste: nur im Browser)

function gh_map_found_ids(int $uid, int $map, ?Db $db = null): array {
    if ($uid <= 0) return [];
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT f.marker FROM map_found f JOIN map_markers k ON k.id = f.marker WHERE f.uid = ? AND k.map = ?'); $st->execute([$uid, $map]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
/** Einen Marker abhaken oder zurücknehmen */
function gh_map_found_set(?array $u, int $markerId, bool $on, ?Db $db = null): void {
    $u = gm_require_user($u);
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT k.id FROM map_markers k JOIN maps m ON m.id = k.map WHERE k.id = ? AND k.status = 'approved' AND m.status = 'approved'"); $st->execute([$markerId]);
    if (!$st->fetchColumn()) throw new GhRule('Marker nicht gefunden.');
    $uid = (int)$u['id'];
    gm_rate('ghfound', $uid, 240);
    if ($on) $db->prepare('INSERT OR IGNORE INTO map_found (uid, marker, created) VALUES (?, ?, ?)')->execute([$uid, $markerId, time()]);
    else $db->prepare('DELETE FROM map_found WHERE uid = ? AND marker = ?')->execute([$uid, $markerId]);
}
/** Formular ohne Skript: genau die übergebenen Marker sind danach „gefunden“ (nur freigegebene Marker dieser Karte) */
function gh_map_found_sync(?array $u, int $map, array $ids, ?Db $db = null): int {
    $u = gm_require_user($u);
    $db = $db ?: gh_db();
    $m = gh_map($map, $db);
    if (!$m || $m['status'] !== 'approved') throw new GhRule('Karte nicht gefunden.');
    $uid = (int)$u['id'];
    gm_rate('ghfound', $uid, 30);
    $st = $db->prepare("SELECT id FROM map_markers WHERE map = ? AND status = 'approved' LIMIT " . GH_MAP_MARKERS_MAX); $st->execute([$map]);
    $valid = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    $want = []; foreach ($ids as $i) { $i = (int)$i; if ($i > 0 && isset($valid[$i])) $want[$i] = 1; }
    $have = array_flip(gh_map_found_ids($uid, $map, $db));
    $db->beginTransaction();
    try {
        foreach ($have as $i => $_) if (!isset($want[$i])) $db->prepare('DELETE FROM map_found WHERE uid = ? AND marker = ?')->execute([$uid, $i]);
        foreach ($want as $i => $_) if (!isset($have[$i])) $db->prepare('INSERT OR IGNORE INTO map_found (uid, marker, created) VALUES (?, ?, ?)')->execute([$uid, $i, time()]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw new GhRule('Speichern fehlgeschlagen.'); }
    return count($want);
}
/** Fortschritt dieser Karte zurücksetzen (nur das eigene Konto) */
function gh_map_reset(?array $u, int $map, ?Db $db = null): int {
    $u = gm_require_user($u);
    $db = $db ?: gh_db();
    $ids = gh_map_found_ids((int)$u['id'], $map, $db);
    foreach ($ids as $i) $db->prepare('DELETE FROM map_found WHERE uid = ? AND marker = ?')->execute([(int)$u['id'], $i]);
    audit('GhostGames: Karten-Fortschritt zurückgesetzt', 'Karte #' . $map . ' · ' . count($ids) . ' Häkchen', 'info', $u);
    return count($ids);
}
/** Zahlen für die Fortschrittsanzeige → ['total', 'found', 'cats' => [catId => [total, found]]] */
function gh_map_progress(array $markers, array $foundIds): array {
    $f = array_flip($foundIds);
    $o = ['total' => 0, 'found' => 0, 'cats' => []];
    foreach ($markers as $k) {
        $c = (int)$k['cat']; $o['cats'][$c] = $o['cats'][$c] ?? [0, 0];
        $o['total']++; $o['cats'][$c][0]++;
        if (isset($f[(int)$k['id']])) { $o['found']++; $o['cats'][$c][1]++; }
    }
    return $o;
}

// ---------------------------------------------------------------- JSON-Austauschformat „gn-gamemap-v1“

/** JSON sicher lesen und das Gerüst streng prüfen → ['source', 'size' => [w, h]|null, 'cats' => [[name, color, icon]], 'rows']; wirft GhRule */
function gh_mio_parse(string $raw): array {
    if (strlen($raw) > GH_MIO_MAX_BYTES) throw new GhRule('Die Datei ist zu groß (höchstens 2 MB).');
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
    try { $j = json_decode($raw, true, GH_MIO_DEPTH, JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { throw new GhRule(stripos($e->getMessage(), 'depth') !== false ? 'Das JSON ist zu tief verschachtelt (höchstens ' . GH_MIO_DEPTH . ' Ebenen).' : 'Kein gültiges JSON.'); }
    if (!is_array($j) || array_is_list($j) || ($j['format'] ?? null) !== GH_MAP_FORMAT) throw new GhRule('Falsches Format – erwartet wird „' . GH_MAP_FORMAT . '“.');
    foreach (array_keys($j) as $k) if (!in_array($k, ['format', 'quelle', 'karte', 'kategorien', 'marker'], true)) throw new GhRule('Unbekanntes Feld „' . mb_substr((string)$k, 0, 40) . '“ im Kopf der Datei.');
    $src = $j['quelle'] ?? 'JSON-Import';
    if (!is_string($src) || trim($src) === '' || mb_strlen($src) > 100 || preg_match('/[\x00-\x1F]/', $src)) throw new GhRule('„quelle“ muss ein Text mit höchstens 100 Zeichen ohne Steuerzeichen sein.');
    $size = null;
    if (isset($j['karte'])) {
        $k = $j['karte'];
        if (!is_array($k) || array_is_list($k)) throw new GhRule('„karte“ muss ein Objekt sein.');
        foreach (array_keys($k) as $kk) if (!in_array($kk, ['name', 'breite', 'hoehe'], true)) throw new GhRule('Unbekanntes Feld in „karte“.');
        if (isset($k['name']) && !is_string($k['name'])) throw new GhRule('„karte.name“ muss ein Text sein.');
        foreach (['breite', 'hoehe'] as $d) if (isset($k[$d]) && !(is_int($k[$d]) && $k[$d] > 0 && $k[$d] <= GH_MAP_MAX_SIDE)) throw new GhRule('„karte.' . $d . '“ muss eine ganze Zahl von 1 bis ' . GH_MAP_MAX_SIDE . ' sein.');
        if (isset($k['breite']) !== isset($k['hoehe'])) throw new GhRule('„karte“ braucht „breite“ und „hoehe“ zusammen.');
        if (isset($k['breite'])) $size = [(int)$k['breite'], (int)$k['hoehe']];
    }
    $cats = [];
    $cin = $j['kategorien'] ?? [];
    if (!is_array($cin) || !array_is_list($cin)) throw new GhRule('„kategorien“ muss eine Liste sein.');
    if (count($cin) > GH_MAP_CATS_MAX) throw new GhRule('Zu viele Kategorien (höchstens ' . GH_MAP_CATS_MAX . ').');
    $seen = [];
    foreach ($cin as $i => $c) {
        $at = 'Kategorie ' . ($i + 1) . ': ';
        if (!is_array($c) || array_is_list($c)) throw new GhRule($at . 'kein Objekt.');
        foreach (array_keys($c) as $kk) if (!in_array($kk, ['name', 'farbe', 'symbol'], true)) throw new GhRule($at . 'unbekanntes Feld „' . mb_substr((string)$kk, 0, 30) . '“.');
        if (!isset($c['name']) || !is_string($c['name'])) throw new GhRule($at . '„name“ fehlt oder ist kein Text.');
        foreach (['farbe', 'symbol'] as $kk) if (isset($c[$kk]) && !is_string($c[$kk])) throw new GhRule($at . '„' . $kk . '“ ist kein Text.');
        try {
            $name = gh_map_text($c['name'], 1, GH_MAP_CAT_NAME_MAX, 'Der Kategoriename');
            $color = isset($c['farbe']) ? gh_map_color($c['farbe']) : GH_MAP_DEFAULT_COLORS[$i % count(GH_MAP_DEFAULT_COLORS)];
            $icon = gh_map_icon((string)($c['symbol'] ?? ''));
        } catch (GhRule $e) { throw new GhRule($at . $e->getMessage()); }
        $key = gh_norm($name);
        if (isset($seen[$key])) throw new GhRule($at . 'der Name „' . $name . '“ kommt doppelt vor.');
        $seen[$key] = 1;
        $cats[] = ['name' => $name, 'color' => $color, 'icon' => $icon];
    }
    $rows = $j['marker'] ?? null;
    if (!is_array($rows) || !array_is_list($rows)) throw new GhRule('„marker“ muss eine Liste sein.');
    if (count($rows) > GH_MIO_MAX_ROWS) throw new GhRule('Zu viele Marker (höchstens ' . GH_MIO_MAX_ROWS . ').');
    return ['source' => trim($src), 'size' => $size, 'cats' => $cats, 'rows' => $rows];
}

/**
 * Trockenlauf: je Marker new | dup | rejected (+Grund); nichts wird geschrieben.
 * → ['source', 'map', 'items' => [n, status, reason, cat, title, body, x, y, spoiler], 'new', 'dup', 'rejected', 'cats_new' => [Name, …], 'cats' => [...]]
 */
function gh_mio_plan(string $raw, int $mapId, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $m = gh_map($mapId, $db);
    if (!$m || $m['status'] !== 'approved') throw new GhRule('Bitte zuerst eine freigegebene Karte wählen.');
    $p = gh_mio_parse($raw);
    if ($p['size'] !== null && $p['size'] !== [(int)$m['w'], (int)$m['h']]) throw new GhRule('Die Bildmaße der Datei (' . $p['size'][0] . '×' . $p['size'][1] . ') passen nicht zur Karte (' . (int)$m['w'] . '×' . (int)$m['h'] . ') – die Koordinaten würden verrutschen.');
    $have = []; foreach (gh_map_cats($mapId, $db) as $c) $have[gh_norm((string)$c['name'])] = $c;
    $byNorm = []; $catsNew = [];
    foreach ($p['cats'] as $c) { $k = gh_norm($c['name']); $byNorm[$k] = $c; if (!isset($have[$k])) $catsNew[] = $c['name']; }
    if (count($have) + count($catsNew) > GH_MAP_CATS_MAX) throw new GhRule('Mit den neuen Kategorien wären es mehr als ' . GH_MAP_CATS_MAX . ' je Karte.');
    $existing = [];
    $st = $db->prepare("SELECT title, x, y FROM map_markers WHERE map = ? AND status <> 'rejected'"); $st->execute([$mapId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) $existing[gh_marker_key((string)$e['title'], (int)$e['x'], (int)$e['y'])] = 1;
    $room = GH_MAP_MARKERS_MAX - gh_marker_count($mapId, $db);
    $items = []; $seen = []; $cnt = ['new' => 0, 'dup' => 0, 'rejected' => 0];
    foreach ($p['rows'] as $i => $r) {
        $it = ['n' => $i + 1, 'status' => 'rejected', 'reason' => '', 'cat' => '', 'title' => '', 'body' => '', 'x' => 0, 'y' => 0, 'spoiler' => 0];
        try {
            if (!is_array($r) || array_is_list($r)) throw new GhRule('Eintrag ist kein Objekt');
            foreach (array_keys($r) as $kk) if (!in_array($kk, ['kategorie', 'titel', 'beschreibung', 'x', 'y', 'spoiler'], true)) throw new GhRule('Unbekanntes Feld „' . mb_substr((string)$kk, 0, 30) . '“');
            foreach (['kategorie', 'titel'] as $kk) if (!isset($r[$kk]) || !is_string($r[$kk])) throw new GhRule('Feld „' . $kk . '“ fehlt oder ist kein Text');
            if (isset($r['beschreibung']) && !is_string($r['beschreibung'])) throw new GhRule('Feld „beschreibung“ ist kein Text');
            if (!isset($r['x'], $r['y'])) throw new GhRule('Felder „x“ und „y“ sind Pflicht');
            if (!(is_int($r['x']) || is_float($r['x'])) || !(is_int($r['y']) || is_float($r['y']))) throw new GhRule('„x“ und „y“ müssen Zahlen sein (kein Text)');
            if (isset($r['spoiler']) && !is_bool($r['spoiler']) && !in_array($r['spoiler'], [0, 1], true)) throw new GhRule('Feld „spoiler“ muss wahr/falsch sein');
            $ck = gh_norm(gh_map_text($r['kategorie'], 1, GH_MAP_CAT_NAME_MAX, 'Kategorie'));
            if (!isset($have[$ck]) && !isset($byNorm[$ck])) throw new GhRule('Kategorie „' . mb_substr($r['kategorie'], 0, 40) . '“ ist weder auf der Karte noch in „kategorien“ aufgeführt');
            [$t, $b, $x, $y] = gh_marker_clean($m, $r['titel'], $r['beschreibung'] ?? '', $r['x'], $r['y']);
            [$it['cat'], $it['title'], $it['body'], $it['x'], $it['y'], $it['spoiler']] = [$have[$ck]['name'] ?? $byNorm[$ck]['name'], $t, $b, $x, $y, !empty($r['spoiler']) ? 1 : 0];
            $key = gh_marker_key($t, $x, $y);
            if (isset($existing[$key]) || isset($seen[$key])) { $it['status'] = 'dup'; $it['reason'] = 'gibt es schon'; $cnt['dup']++; }
            elseif ($cnt['new'] >= $room) throw new GhRule('Höchstzahl an Markern je Karte erreicht');
            else { $it['status'] = 'new'; $seen[$key] = 1; $cnt['new']++; }
        } catch (GhRule $e) { $it['status'] = 'rejected'; $it['reason'] = $e->getMessage(); $cnt['rejected']++; }
        $items[] = $it;
    }
    return ['source' => $p['source'], 'map' => $mapId, 'items' => $items, 'cats_new' => $catsNew, 'cats' => $byNorm] + $cnt;
}

/** Importieren (nur Moderation): neue Marker → Warteschlange oder, wenn ausdrücklich gewählt, sofort freigegeben; fehlende Kategorien werden angelegt. → Bericht + 'import_id' */
function gh_mio_commit(?array $u, string $raw, int $mapId, bool $approve = false, ?Db $db = null): array {
    $u = gh_map_mod_only($u, 'Karten-Import');
    if (($why = gh_pause_reason()) !== '') throw new GhRule($why);
    $db = $db ?: gh_db();
    $plan = gh_mio_plan($raw, $mapId, $db);
    $now = time(); $uid = (int)$u['id'];
    $db->prepare('INSERT INTO map_imports (uid, map, source, created, n_new, n_dup, n_rejected, approved, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'active\')')
       ->execute([$uid, $mapId, $plan['source'], $now, $plan['new'], $plan['dup'], $plan['rejected'], $approve ? 1 : 0]);
    $iid = (int)$db->lastInsertId();
    $db->beginTransaction();
    try {
        $ids = []; foreach (gh_map_cats($mapId, $db) as $c) $ids[gh_norm((string)$c['name'])] = (int)$c['id'];
        $order = count($ids);
        foreach ($plan['cats'] as $k => $c) if (!isset($ids[$k]) && in_array($c['name'], $plan['cats_new'], true)) {
            $db->prepare('INSERT INTO map_cats (map, name, color, icon, sort) VALUES (?, ?, ?, ?, ?)')->execute([$mapId, $c['name'], $c['color'], $c['icon'], $order++]);
            $ids[$k] = (int)$db->lastInsertId();
        }
        $ins = $db->prepare('INSERT INTO map_markers (map, cat, title, body, x, y, spoiler, status, author, created, reviewed_by, reviewed, import_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($plan['items'] as $it) if ($it['status'] === 'new')
            $ins->execute([$mapId, $ids[gh_norm($it['cat'])], $it['title'], $it['body'], $it['x'], $it['y'], $it['spoiler'], $approve ? 'approved' : 'pending', $uid, $now, $approve ? $uid : 0, $approve ? $now : 0, $iid]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $db->prepare("UPDATE map_imports SET status = 'failed' WHERE id = ?")->execute([$iid]); throw new GhRule('Import fehlgeschlagen – nichts übernommen.'); }
    audit('GhostGames: Karten-Import', '#' . $iid . ' · Karte #' . $mapId . ' · Quelle „' . mb_substr($plan['source'], 0, 80) . '“ · ' . $plan['new'] . ' neu, ' . $plan['dup'] . ' doppelt, ' . $plan['rejected'] . ' abgelehnt' . ($approve ? ' · direkt freigegeben' : ''), 'info', $u);
    return $plan + ['import_id' => $iid];
}
function gh_mio_list(int $mapId = 0, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM map_imports' . ($mapId > 0 ? ' WHERE map = ?' : '') . ' ORDER BY id DESC LIMIT 30'); $st->execute($mapId > 0 ? [$mapId] : []);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Import zurücknehmen: alle seine Marker (samt Häkchen) weg; angelegte Kategorien bleiben (leer, löschbar) */
function gh_mio_undo(?array $u, int $id, ?Db $db = null): int {
    $u = gh_map_mod_only($u, 'Karten-Import rückgängig');
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM map_imports WHERE id = ?'); $st->execute([$id]);
    $imp = $st->fetch(PDO::FETCH_ASSOC);
    if (!$imp || $imp['status'] !== 'active') throw new GhRule('Import nicht gefunden oder schon rückgängig gemacht.');
    $st = $db->prepare('SELECT id FROM map_markers WHERE import_id = ?'); $st->execute([$id]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $kid) foreach (['DELETE FROM map_found WHERE marker = ?', 'DELETE FROM map_markers WHERE id = ?'] as $sql) $db->prepare($sql)->execute([(int)$kid]);
    $db->prepare("UPDATE map_imports SET status = 'undone' WHERE id = ?")->execute([$id]);
    audit('GhostGames: Karten-Import rückgängig', '#' . $id . ' · ' . count($ids) . ' Marker entfernt', 'warn', $u);
    return count($ids);
}
/** Export der freigegebenen Marker einer Karte im selben Format → JSON-Text (für jeden) */
function gh_mio_export(int $mapId, ?Db $db = null): ?string {
    $db = $db ?: gh_db();
    $m = gh_map($mapId, $db);
    if (!$m || $m['status'] !== 'approved') return null;
    $cats = gh_map_cats($mapId, $db);
    $oc = []; foreach ($cats as $c) $oc[] = ['name' => $c['name'], 'farbe' => $c['color'], 'symbol' => $c['icon']];
    $om = [];
    foreach (gh_markers($mapId, $db) as $k) {
        $row = ['kategorie' => $cats[(int)$k['cat']]['name'] ?? '', 'titel' => $k['title'], 'beschreibung' => $k['body'], 'x' => (int)$k['x'], 'y' => (int)$k['y']];
        if ((int)$k['spoiler'] === 1) $row['spoiler'] = true;
        if ($row['kategorie'] !== '') $om[] = $row;
    }
    return json_encode(['format' => GH_MAP_FORMAT, 'quelle' => mb_substr('GhostGames Export ' . date('Y-m-d') . ' – ' . $m['game_title'] . ' / ' . $m['name'], 0, 100), 'karte' => ['name' => $m['name'], 'breite' => (int)$m['w'], 'hoehe' => (int)$m['h']], 'kategorien' => $oc, 'marker' => $om],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}

// ---------------------------------------------------------------- Datenschutz: Export und Löschen (Konto)

function gh_maps_export_user(int $uid, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $q = function (string $sql) use ($db, $uid) { $st = $db->prepare($sql); $st->execute([$uid]); return $st->fetchAll(PDO::FETCH_ASSOC); };
    return [
        'maps' => $q('SELECT id, game AS wikidata_id, name, source, w, h, status, created, note FROM maps WHERE author = ? ORDER BY id'),
        'markers' => $q('SELECT id, map, cat, title, body, x, y, spoiler, status, created, note FROM map_markers WHERE author = ? ORDER BY id'),
        'found' => $q('SELECT marker, created FROM map_found WHERE uid = ? ORDER BY created'),
    ];
}
/** Konto gelöscht: Häkchen weg; wartende/abgelehnte Karten (samt Bild) und Marker weg; freigegebene bleiben ohne Namen (Konto 0) */
function gh_maps_delete_user(int $uid, ?Db $db = null): void {
    if ($uid <= 0) return;
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT id, file FROM maps WHERE author = ? AND status <> 'approved'"); $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        gh_map_img_delete((string)$m['file']);
        $s2 = $db->prepare('SELECT id FROM map_markers WHERE map = ?'); $s2->execute([(int)$m['id']]);
        foreach ($s2->fetchAll(PDO::FETCH_COLUMN) as $kid) $db->prepare('DELETE FROM map_found WHERE marker = ?')->execute([(int)$kid]);
        foreach (['DELETE FROM map_markers WHERE map = ?', 'DELETE FROM map_cats WHERE map = ?', 'DELETE FROM maps WHERE id = ?'] as $sql) $db->prepare($sql)->execute([(int)$m['id']]);
    }
    $st = $db->prepare("SELECT id FROM map_markers WHERE author = ? AND status <> 'approved'"); $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $kid) $db->prepare('DELETE FROM map_found WHERE marker = ?')->execute([(int)$kid]);
    foreach (['DELETE FROM map_found WHERE uid = ?', "DELETE FROM map_markers WHERE author = ? AND status <> 'approved'", 'UPDATE map_markers SET author = 0 WHERE author = ?',
              'UPDATE maps SET author = 0 WHERE author = ?', 'UPDATE map_imports SET uid = 0 WHERE uid = ?'] as $sql) $db->prepare($sql)->execute([$uid]);
}
