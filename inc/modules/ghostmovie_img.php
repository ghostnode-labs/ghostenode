<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Bild-Proxy mit eigenem Zwischenspeicher (Etappe P1b, Plan §2.9).
 *
 *  - Besucher laden Bilder NUR von unserer Seite (ghostmovie.php?img=<größe>/<datei>) – nie von TMDB. Der Server holt ein Bild einmal von
 *    https://image.tmdb.org/t/p/<größe>/<datei> (fester Host, keine Weiterleitungen) und legt es unter DATA_DIR/cache/movie/img/<größe>/<datei> ab.
 *  - Zur Anfrage an TMDB gehört nichts vom Besucher: kein Cookie, keine Kennung, keine IP, kein Referer, kein Schlüssel – nur Adresse und ein ehrlicher User-Agent.
 *  - Größen nur aus einer festen Liste, Dateiname nur ^[A-Za-z0-9_-]{8,48}\.(jpg|png)$, nur image/jpeg|png (Kopf der Datei wird geprüft), höchstens 2 MB.
 *  - Nichts liegt länger als 150 Tage (TMDB: höchstens 6 Monate); zusätzlich Größenobergrenze (Einstellung movie_img_max_mb, Standard 2048), älteste zuerst.
 *  - Bremse: Bilder, die noch nicht im Speicher liegen, höchstens je IP-Kennwert und insgesamt je Tag; Speichertreffer sind frei.
 *  - Ausgabe mit nosniff, CSP „sandbox“, CORP same-origin, Cache-Control public 7 Tage. Fehlbild / aus / gebremst → Platzhalter-SVG (kein kaputtes Layout).
 * Studiert (nur Ideen, nichts kopiert): TMDB-Bilddokumentation (Größen, Pfadform), Stand 2026-12-18.
 */
require_once __DIR__ . '/ghostmovie.php';
require_once __DIR__ . '/../core/crypto.php';   // crypto_key() für den Kennwert der IP

const MV_IMG_SIZES = ['w92', 'w154', 'w185', 'w342', 'w500', 'w780', 'w1280'];
const MV_IMG_HOST = 'image.tmdb.org';
const MV_IMG_BASE = 'https://image.tmdb.org/t/p/';
const MV_IMG_MAX_BYTES = 2 * 1024 * 1024;
/** neue Bilder (nicht im Speicher) je IP-Kennwert und Tag / insgesamt je Tag */
const MV_IMG_LIMIT_IP_DAY = 600;
const MV_IMG_LIMIT_ALL_DAY = 30000;

function mv_img_dir(): string { return DATA_DIR . '/cache/movie/img'; }
/** „w342/abcdefgh.jpg“ → ['w342', 'abcdefgh.jpg'] oder null */
function mv_img_parse(string $spec): ?array {
    if (!preg_match('~^(w\d{2,4})/([A-Za-z0-9_-]{8,48}\.(?:jpg|png))$~D', $spec, $m) || !in_array($m[1], MV_IMG_SIZES, true)) return null;
    return [$m[1], $m[2]];
}
/** Dateiname aus einem TMDB-Pfad („/abc.jpg“) oder null – so landet nie etwas anderes in der Datenbank oder im HTML */
function mv_img_file($p): ?string {
    if (!is_string($p) || !preg_match('~^/([A-Za-z0-9_-]{8,48}\.(?:jpg|png))$~D', $p, $m)) return null;
    return $m[1];
}
/** Adresse für <img src> (leer, wenn kein Bild) */
function mv_img_url(?string $file, string $size): string {
    if ($file === null || $file === '' || !in_array($size, MV_IMG_SIZES, true) || mv_img_parse($size . '/' . $file) === null) return '';
    return 'ghostmovie.php?img=' . $size . '/' . $file;
}
/** Bilder-Modus: 'proxy' (Standard) oder 'off' (nur Platzhalter). „direkt von TMDB“ gibt es bewusst nicht (Besucher-IP würde an TMDB gehen). */
function mv_img_mode(): string { return setting('movie_img_mode', 'proxy') === 'off' ? 'off' : 'proxy'; }

/** Kennwert der IP (nicht umkehrbar; nur für die Bremse) */
function mv_ip_hash(): string { return substr(hash_hmac('sha256', client_ip(), crypto_key('movie')), 0, 16); }
/** Zähler hochsetzen; wahr = Grenze überschritten. $bucket = Tag oder Minute (Unix-Zeit geteilt durch Länge) */
function mv_rate_over(string $k, int $bucket, int $limit, ?int $now = null): bool {
    $db = mv_db(); $now = $now ?? time(); $k = substr($k, 0, 48);
    try {
        $db->prepare('INSERT OR IGNORE INTO rate_hits (k, bucket, n, ts) VALUES (?, ?, 0, ?)')->execute([$k, $bucket, $now]);
        $db->prepare('UPDATE rate_hits SET n = n + 1, ts = ? WHERE k = ? AND bucket = ?')->execute([$now, $k, $bucket]);
        $st = $db->prepare('SELECT n FROM rate_hits WHERE k = ? AND bucket = ?'); $st->execute([$k, $bucket]);
        return (int)$st->fetchColumn() > $limit;
    } catch (Throwable $e) { return false; }   // eine kaputte Bremse darf die Seite nicht lahmlegen
}

/** Platzhalter-SVG (Rahmen mit Filmklappe-Strichen, ohne Text) */
function mv_img_placeholder_svg(): string {
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 154 231" width="154" height="231" role="img" aria-label="Kein Bild"><rect width="154" height="231" fill="#10161f"/>'
        . '<rect x="1.5" y="1.5" width="151" height="228" fill="none" stroke="#8696ab" stroke-opacity=".45" stroke-width="3"/>'
        . '<path d="M42 96h70v58H42z M42 108h70 M58 96l-8 12 M78 96l-8 12 M98 96l-8 12" fill="none" stroke="#8696ab" stroke-width="3" stroke-linejoin="round"/></svg>';
}

/**
 * Entscheidet über eine Bildanfrage, ohne etwas auszugeben (testbar):
 * ['status' => 200|404, 'path' => Datei oder '', 'mime' => …, 'mtime' => …, 'placeholder' => bool, 'why' => 'hit'|'fetched'|'off'|'limit'|'error'|'bad']
 */
function mv_img_resolve(string $spec, ?int $now = null): array {
    $now = $now ?? time();
    $ph = static fn(string $why): array => ['status' => 200, 'path' => '', 'mime' => 'image/svg+xml', 'mtime' => 0, 'placeholder' => true, 'why' => $why];
    $p = mv_img_parse($spec);
    if ($p === null) return ['status' => 404, 'path' => '', 'mime' => '', 'mtime' => 0, 'placeholder' => false, 'why' => 'bad'];
    [$size, $file] = $p;
    $dir = mv_img_dir() . '/' . $size;
    $path = $dir . '/' . $file;
    if (is_link($path)) { @unlink($path); }
    if (is_file($path)) {
        $mt = (int)@filemtime($path);
        if ($mt >= $now - MV_HARD_MAX_SECONDS && ($mime = mv_img_sniff((string)@file_get_contents($path, false, null, 0, 16))) !== '') return ['status' => 200, 'path' => $path, 'mime' => $mime, 'mtime' => $mt, 'placeholder' => false, 'why' => 'hit'];
        @unlink($path);   // zu alt oder kein Bild → neu holen
    }
    if (mv_img_mode() === 'off' || !mv_enabled() || mv_pause_reason() !== '') return $ph('off');
    if (mv_rate_over('img|' . mv_ip_hash(), intdiv($now, 86400), MV_IMG_LIMIT_IP_DAY, $now) || mv_rate_over('img|*', intdiv($now, 86400), MV_IMG_LIMIT_ALL_DAY, $now)) return $ph('limit');
    $f = mv_img_fetch($size, $file);
    if ($f === null) return $ph('error');
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return $ph('error');
    $ht = mv_img_dir() . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n");
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, $f['body']) === false) { @unlink($tmp); return $ph('error'); }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) { @unlink($tmp); return $ph('error'); }
    @touch($path, $now);
    return ['status' => 200, 'path' => $path, 'mime' => $f['mime'], 'mtime' => $now, 'placeholder' => false, 'why' => 'fetched'];
}
/** Bildart an den ersten Bytes erkennen ('' = weder JPEG noch PNG) */
function mv_img_sniff(string $head): string {
    if (str_starts_with($head, "\xFF\xD8\xFF")) return 'image/jpeg';
    if (str_starts_with($head, "\x89PNG\r\n\x1a\n")) return 'image/png';
    return '';
}
/** Ein Abruf bei image.tmdb.org: ['body', 'mime'] oder null. Nichts vom Besucher geht mit. */
function mv_img_fetch(string $size, string $file): ?array {
    if (mv_img_parse($size . '/' . $file) === null) return null;
    $r = net_fetch(MV_IMG_BASE . $size . '/' . $file, ['headers' => ['Accept: image/jpeg, image/png'], 'agent' => MV_UA, 'timeout' => 10, 'connect' => 5,
        'max' => MV_IMG_MAX_BYTES, 'redirects' => 0, 'host_ok' => static fn(string $h): bool => $h === MV_IMG_HOST]);
    if ((int)$r['code'] !== 200) { if ((int)$r['code'] !== 404) error_log('GhostMovie: Bild HTTP ' . (int)$r['code']); return null; }
    $body = (string)$r['body'];
    $type = (string)($r['type'] ?? '');
    $mime = mv_img_sniff(substr($body, 0, 16));
    if ($body === '' || strlen($body) > MV_IMG_MAX_BYTES || $mime === '' || !in_array($type, ['image/jpeg', 'image/png'], true) || $type !== $mime) return null;
    return ['body' => $body, 'mime' => $mime];
}
/** Antwort ausgeben und beenden */
function mv_img_serve(string $spec): void {
    $r = mv_img_resolve($spec);
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Referrer-Policy: no-referrer');
    if ($r['status'] === 404) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); echo 'nicht gefunden'; return; }
    if ($r['placeholder']) {
        header('Content-Type: image/svg+xml'); header('Cache-Control: private, max-age=60');
        echo mv_img_placeholder_svg(); return;
    }
    $etag = '"' . dechex($r['mtime']) . '-' . dechex((int)@filesize($r['path'])) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=604800');
    header('Content-Type: ' . $r['mime']);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); return; }
    header('Content-Length: ' . (int)@filesize($r['path']));
    @readfile($r['path']);
}
/** Alles löschen, was älter als 150 Tage ist, und bei Überschreiten der Größengrenze die ältesten → Anzahl gelöschter Dateien */
function mv_img_purge(?int $now = null): int {
    $now = $now ?? time(); $n = 0;
    $root = mv_img_dir();
    if (!is_dir($root)) return 0;
    $files = [];
    foreach ((array)@glob($root . '/w*/*') as $f) {
        if (!is_file($f) && !is_link($f)) continue;
        $mt = (int)@filemtime($f);
        if (is_link($f) || $mt < $now - MV_HARD_MAX_SECONDS || str_contains(basename($f), '.tmp-')) { if (@unlink($f)) $n++; continue; }
        $files[] = [$mt, (int)@filesize($f), $f];
    }
    $capMb = (int)setting('movie_img_max_mb', '2048'); $cap = max(50, min(20000, $capMb)) * 1048576;
    $sum = array_sum(array_column($files, 1));
    if ($sum > $cap) {
        usort($files, static fn($a, $b) => $a[0] <=> $b[0]);
        foreach ($files as [$mt, $sz, $f]) { if ($sum <= $cap) break; if (@unlink($f)) { $sum -= $sz; $n++; } }
    }
    return $n;
}
/** Größe des Bild-Speichers in Bytes (für die Admin-Karte, später) */
function mv_img_size(): int {
    $s = 0;
    foreach ((array)@glob(mv_img_dir() . '/w*/*') as $f) if (is_file($f)) $s += (int)@filesize($f);
    return $s;
}
