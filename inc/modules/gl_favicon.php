<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLinks – Symbol (Favicon) der verlinkten Webseite, zwischengespeichert je Host. Eigene Umsetzung.
 * ICO-Aufbau nach der öffentlichen Beschreibung (ICONDIR/BITMAPINFOHEADER, Microsoft-Doku „Icons“), nichts übernommen.
 *  - Abruf nur durch den Server (net_fetch: nur öffentliche Adressen, IP festgenagelt, jede Weiterleitung neu geprüft), beim Anlegen/Ändern
 *    bzw. im Hintergrund-Takt (Aufgabe „glfavicon“), NIE beim Aufruf eines Kurzlinks oder beim Ausliefern des Symbols.
 *  - Abgefragt werden nur /favicon.ico bzw. die Startseite des Hosts – nie der Ziel-Link selbst (Pfade/Parameter können geheim sein).
 *  - Gespeichert je Host (kein Bezug zu Konten oder Links): 30 Tage, Fehlschlag 1 Tag, begrenzt. Ausgeliefert wird nur das neu kodierte
 *    PNG (höchstens 64×64), nie die fremde Datei, nie SVG.
 *  - Nichts bei Links mit Altersprüfung, Passwort oder begrenzten Aufrufen, bei gesperrten oder auffälligen Zielen und bei noch nicht
 *    freigegebenen Zielen neuer Konten. Eine offene Meldung ändert nichts (sonst wäre sie am Symbol erkennbar) – erst das Sperren.
 *  - Die Namensauflösung hat in PHP keine eigene Zeitgrenze: vor jeder (auch bei Weiterleitungen) wird die Restzeit geprüft,
 *    dazu RES_OPTIONS (kürzere Wartezeit des Systems-Auflösers, soweit er es beachtet).
 */
require_once __DIR__ . '/ghostlinks.php';

const GL_FAV_OK = 30 * 86400;
const GL_FAV_FAIL = 86400;
const GL_FAV_MAX_FILES = 3000;
const GL_FAV_SIDE = 64;
const GL_FAV_IMG_MAX = 262144;
const GL_FAV_PAGE_MAX = 1048576;
/** Abrufe: je Konto und Tag bzw. Minute, gesamt je Minute, je Lauf der Aufgabe */
const GL_FAV_USER_DAY = 40;
const GL_FAV_USER_MIN = 3;
const GL_FAV_ALL_MIN = 10;
const GL_FAV_RUN = 10;
/** Gesamtzeit je Lauf bzw. je Host (Sekunden); darunter beginnt nichts Neues mehr */
const GL_FAV_BUDGET = 20.0;
const GL_FAV_HOST_TIME = 12.0;
const GL_FAV_REST = 1.0;
/** eigenes neutrales Zeichen (Weltkugel aus Linien) */
const GL_FAV_NEUTRAL = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="64" height="64" fill="none" stroke="#8696ab" stroke-width="1.2"><circle cx="8" cy="8" r="6.4"/><ellipse cx="8" cy="8" rx="2.8" ry="6.4"/><path d="M1.6 8h12.8"/></svg>';

function gl_fav_on(): bool { return setting('ghostlinks_favicon', GL_DEFAULTS['ghostlinks_favicon']) === '1'; }
function gl_fav_dir(): string { return DATA_DIR . '/cache/gl_favicon'; }
function gl_fav_file(string $host, string $ext = 'png'): string { return gl_fav_dir() . '/' . hash('sha256', $host) . '.' . $ext; }

/** darf zu diesem Link (Zeile aus gl_find) ein Symbol geholt/gezeigt werden? → ['scheme', 'host'] oder null */
function gl_fav_target(?array $r, ?int $now = null): ?array {
    if (!$r || !gl_fav_on() || (int)$r['adult'] || $r['pass_hash'] !== '' || (int)$r['max_hits'] || gl_state($r, $now) !== '' || gl_needs_preview($r, $now)) return null;
    $p = parse_url((string)$r['target']);
    $scheme = strtolower((string)($p['scheme'] ?? '')); $host = strtolower((string)($p['host'] ?? ''));
    // auffällig: nackte IP, Sonderzeichen-Namen (Punycode), ungewöhnlicher Port
    if (!in_array($scheme, ['http', 'https'], true) || isset($p['port']) || !gl_hostname_ok($host) || preg_match('/(^|\.)xn--/', $host)) return null;
    try { if (gl_target_check((string)$r['target'])['adult']) return null; } catch (GlError $e) { return null; }
    return ['scheme' => $scheme, 'host' => $host];
}
/** Zwischenspeicher noch gültig? (auch ein gemerkter Fehlschlag zählt) */
function gl_fav_fresh(string $host, ?int $now = null): bool {
    $now = $now ?? time();
    foreach (['png' => GL_FAV_OK, 'none' => GL_FAV_FAIL] as $ext => $ttl) { $f = gl_fav_file($host, $ext); if (is_file($f) && $now - (int)filemtime($f) < $ttl) return true; }
    return false;
}

// ---------------------------------------------------------------- Bild prüfen und neu kodieren

/** ICO → GD-Bild (ein Eintrag: PNG oder BMP ohne Kopf); null bei allem Unerwarteten */
function gl_fav_ico(string $b): ?GdImage {
    $len = strlen($b);
    if ($len < 22 || substr($b, 0, 4) !== "\0\0\1\0") return null;
    $n = unpack('v', $b, 4)[1];
    if ($n < 1 || $n > 64 || 6 + 16 * $n > $len) return null;
    $best = null;
    for ($i = 0; $i < $n; $i++) {
        $e = unpack('Cw/Ch/Cc/Cr/vplanes/vbpp/Vsize/Voff', $b, 6 + 16 * $i);
        $w = $e['w'] ?: 256;
        if ($e['size'] < 40 || $e['off'] > $len || $e['size'] > $len - $e['off']) continue;
        $rank = [$w >= 32 ? 1 : 0, $w >= 32 ? -$w : $w, $e['bpp']];   // kleinstes ab 32 Pixel, sonst das größte; mehr Farben zuerst
        if ($best === null || $rank > $best[0]) $best = [$rank, substr($b, $e['off'], $e['size'])];
    }
    if ($best === null) return null;
    $d = $best[1];
    if (str_starts_with($d, "\x89PNG\r\n\x1a\n")) {
        $i = @getimagesizefromstring($d);
        return $i && $i[0] >= 1 && $i[1] >= 1 && $i[0] <= 256 && $i[1] <= 256 ? (@imagecreatefromstring($d) ?: null) : null;
    }
    $h = unpack('Vhs/Vw/Vh/vplanes/vbpp/Vcomp/Vsize/Vx/Vy/Vused/Vimp', $d);
    $w = $h['w']; $ht = intdiv($h['h'], 2); $bpp = $h['bpp'];
    if ($h['hs'] !== 40 || $h['comp'] !== 0 || $w < 1 || $ht < 1 || $w > 256 || $ht > 256 || !in_array($bpp, [1, 4, 8, 24, 32], true)) return null;
    $colors = $bpp <= 8 ? min($h['used'] ?: (1 << $bpp), 1 << $bpp) : 0;
    $off = 40 + 4 * $colors; $stride = intdiv($w * $bpp + 31, 32) * 4; $mask = intdiv($w + 31, 32) * 4;
    if (strlen($d) < $off + $stride * $ht) return null;
    $hasMask = strlen($d) >= $off + ($stride + $mask) * $ht;
    $alpha = false;
    if ($bpp === 32) for ($k = $off + 3; $k < $off + $stride * $ht; $k += 4) if ($d[$k] !== "\0") { $alpha = true; break; }
    $im = imagecreatetruecolor($w, $ht); imagealphablending($im, false); imagesavealpha($im, true);
    for ($y = 0; $y < $ht; $y++) {
        $row = $off + $stride * ($ht - 1 - $y);   // von unten nach oben
        for ($x = 0; $x < $w; $x++) {
            $a = 255;
            if ($bpp >= 24) {
                $p = $row + $x * intdiv($bpp, 8);
                [$bl, $gr, $re] = [ord($d[$p]), ord($d[$p + 1]), ord($d[$p + 2])];
                if ($alpha) $a = ord($d[$p + 3]);
            } else {
                $byte = ord($d[$row + intdiv($x * $bpp, 8)]);
                $idx = ($byte >> (8 - $bpp - ($x * $bpp) % 8)) & ((1 << $bpp) - 1);
                if ($idx >= $colors) $idx = 0;
                [$bl, $gr, $re] = [ord($d[40 + 4 * $idx]), ord($d[41 + 4 * $idx]), ord($d[42 + 4 * $idx])];
            }
            if (!$alpha && $hasMask && (ord($d[$off + $stride * $ht + $mask * ($ht - 1 - $y) + intdiv($x, 8)]) & (0x80 >> ($x % 8)))) $a = 0;
            imagesetpixel($im, $x, $y, ((127 - ($a >> 1)) << 24) | ($re << 16) | ($gr << 8) | $bl);
        }
    }
    return $im;
}
/** fremde Bilddaten → eigenes PNG (höchstens 64×64) oder null. Nur PNG, ICO, WebP, JPEG, GIF – am Inhalt erkannt. */
function gl_fav_convert(string $b): ?string {
    if ($b === '' || strlen($b) > GL_FAV_IMG_MAX || !function_exists('imagecreatefromstring')) return null;
    if (str_starts_with($b, "\0\0\1\0")) $im = gl_fav_ico($b);
    else {
        if (!str_starts_with($b, "\x89PNG\r\n\x1a\n") && !str_starts_with($b, "\xff\xd8\xff") && !str_starts_with($b, 'GIF8') && !(str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP')) return null;
        $i = @getimagesizefromstring($b);
        if (!$i || $i[0] < 1 || $i[1] < 1 || $i[0] > 1024 || $i[1] > 1024) return null;
        $im = @imagecreatefromstring($b) ?: null;
    }
    if (!$im) return null;
    $w = imagesx($im); $h = imagesy($im); $f = min(1, GL_FAV_SIDE / max($w, $h));
    $nw = max(1, (int)round($w * $f)); $nh = max(1, (int)round($h * $f));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
    ob_start(); $ok = imagepng($dst, null, 9); $png = (string)ob_get_clean();
    imagedestroy($im); imagedestroy($dst);
    return $ok && $png !== '' ? $png : null;
}

// ---------------------------------------------------------------- Abruf

/** <link rel="icon" href="…"> der Startseite → höchstens 2 Adressen (kein SVG, keine data:-Adressen) */
function gl_fav_links(string $html, string $base): array {
    $out = [];
    preg_match_all('/<link\b[^>]{0,1000}>/i', substr($html, 0, 200000), $m);
    foreach ($m[0] as $tag) {
        $a = [];
        preg_match_all('/\b(rel|href|type)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $tag, $x, PREG_SET_ORDER);
        foreach ($x as $k) $a[strtolower($k[1])] = html_entity_decode(($k[2] ?? '') . ($k[3] ?? '') . ($k[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $rel = preg_split('/\s+/', strtolower(trim($a['rel'] ?? '')));
        if (!array_intersect($rel, ['icon', 'apple-touch-icon'])) continue;
        $href = trim($a['href'] ?? '');
        if ($href === '' || str_starts_with(strtolower($href), 'data:') || str_contains(strtolower($a['type'] ?? ''), 'svg') || preg_match('/\.svg($|[?#])/i', $href)) continue;
        $out[] = net_join($base, $href);
        if (count($out) >= 2) break;
    }
    return $out;
}
/** → PNG oder null. Fragt nur /favicon.ico, sonst die Startseite und deren Symbol-Angabe. */
function gl_fav_fetch(string $scheme, string $host, ?float $end = null): ?string {
    $end = $end ?? microtime(true) + GL_FAV_HOST_TIME;
    @putenv('RES_OPTIONS=timeout:2 attempts:1');
    // host_ok läuft vor jeder Namensauflösung (auch je Weiterleitung): ist die Zeit um, beginnt keine mehr
    $o = ['schemes' => ['http', 'https'], 'ports' => [80, 443], 'redirects' => 3, 'timeout' => 6, 'connect' => 4, 'deadline' => $end,
        'agent' => 'GhostNode (+' . gl_site() . ')', 'host_ok' => fn(string $h): bool => $end - microtime(true) >= GL_FAV_REST && !gl_blocked_target('https://' . $h . '/', $h)];
    $root = $scheme . '://' . $host . '/';
    $img = function (string $url) use ($o): ?string {
        $r = net_fetch($url, $o + ['max' => GL_FAV_IMG_MAX, 'headers' => ['Accept: image/png,image/x-icon,image/webp,image/jpeg,image/gif']]);
        return (int)$r['code'] === 200 ? gl_fav_convert((string)$r['body']) : null;
    };
    if (($png = $img($root . 'favicon.ico')) !== null) return $png;
    $r = net_fetch($root, $o + ['max' => GL_FAV_PAGE_MAX, 'headers' => ['Accept: text/html']]);
    if ((int)$r['code'] !== 200 || $r['type'] !== 'text/html') return null;
    foreach (gl_fav_links((string)$r['body'], (string)$r['url']) as $url) if (($png = $img($url)) !== null) return $png;
    return null;
}
/** Tageszähler je Konto (nur der heutige Tag bleibt) */
function gl_fav_quota(int $uid, int $now): bool {
    $f = gl_fav_dir() . '/quota.json';
    $h = @fopen($f, 'c+');
    if (!$h) return false;
    flock($h, LOCK_EX);
    $d = json_decode((string)stream_get_contents($h), true);
    if (!is_array($d) || ($d['day'] ?? '') !== date('Y-m-d', $now)) $d = ['day' => date('Y-m-d', $now), 'n' => []];
    $ok = ($d['n'][$uid] ?? 0) < GL_FAV_USER_DAY;
    if ($ok) $d['n'][$uid] = ($d['n'][$uid] ?? 0) + 1;
    ftruncate($h, 0); rewind($h); fwrite($h, json_encode($d)); flock($h, LOCK_UN); fclose($h);
    return $ok;
}
/** holt das Symbol für einen Link, wenn erlaubt, nötig und die Bremse es zulässt. true = es gab einen Abruf */
function gl_fav_update(?array $r, ?int $now = null, ?float $runEnd = null): bool {
    $now = $now ?? time();
    if ($runEnd !== null && $runEnd - microtime(true) < GL_FAV_REST) return false;
    $t = gl_fav_target($r, $now);
    if (!$t || gl_fav_fresh($t['host'], $now)) return false;
    if (!is_dir(gl_fav_dir()) && !@mkdir(gl_fav_dir(), 0700, true)) return false;
    require_once __DIR__ . '/nexuswarn.php';
    if (nw_rate_over('gl-fav|u' . (int)$r['user_id'], GL_FAV_USER_MIN) || nw_rate_over('gl-fav-all', GL_FAV_ALL_MIN) || !gl_fav_quota((int)$r['user_id'], $now)) return false;
    @touch(gl_fav_file($t['host'], 'none'), $now);   // zuerst merken: parallele Läufe und Abbrüche fragen nicht erneut
    $own = microtime(true) + GL_FAV_HOST_TIME;
    $short = $runEnd !== null && $runEnd < $own;   // weniger als die volle Zeit für diesen Host
    $png = gl_fav_fetch($t['scheme'], $t['host'], $short ? $runEnd : $own);
    if ($png !== null) {
        $f = gl_fav_file($t['host']); $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $png) !== false && @rename($tmp, $f)) { @touch($f, $now); @unlink(gl_fav_file($t['host'], 'none')); }
        else @unlink($tmp);
    } elseif ($short && $runEnd - microtime(true) < GL_FAV_REST) @unlink(gl_fav_file($t['host'], 'none'));   // am Budget gescheitert: später mit voller Zeit
    else @unlink(gl_fav_file($t['host']));
    return true;
}
/** nach dem Anlegen/Ändern: erst die Antwort ausliefern, dann holen (nur unter PHP-FPM – sonst übernimmt die Aufgabe) */
function gl_fav_later(string $code): void {
    if (!function_exists('fastcgi_finish_request')) return;
    register_shutdown_function(function () use ($code) {
        try { if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); fastcgi_finish_request(); gl_fav_update(gl_find($code)); }
        catch (Throwable $e) { error_log('gl_fav_later: ' . get_class($e)); }
    });
}
/** Abgelaufenes weg, danach die ältesten */
function gl_fav_trim(?int $now = null, int $max = GL_FAV_MAX_FILES): void {
    $now = $now ?? time(); $files = [];
    foreach (glob(gl_fav_dir() . '/*.{png,none,tmp}', GLOB_BRACE) ?: [] as $f) {
        $age = $now - (int)@filemtime($f);
        if ($age >= (str_ends_with($f, '.png') ? GL_FAV_OK : GL_FAV_FAIL)) @unlink($f); else $files[$f] = -$age;
    }
    $q = gl_fav_dir() . '/quota.json';   // Tageszähler je Konto: nach einem Tag weg
    if (is_file($q) && $now - (int)@filemtime($q) >= GL_FAV_FAIL) @unlink($q);
    if (count($files) <= $max) return;
    asort($files);
    foreach (array_slice(array_keys($files), 0, count($files) - $max) as $f) @unlink($f);
}
/** Hintergrund-Takt: fehlende oder abgelaufene Symbole nachholen, neueste Links zuerst */
function gl_fav_task(?int $now = null, float $budget = GL_FAV_BUDGET): int {
    gl_fav_trim($now);   // Fristen gelten auch bei abgeschaltetem Abruf
    if (!gl_fav_on()) return 0;
    $end = microtime(true) + $budget;
    $rows = site_db()->query("SELECT l.*, u.active AS u_active, u.expires_at AS u_expires, u.created_at AS u_created FROM gl_links l JOIN users u ON u.id = l.user_id
                              WHERE l.adult = 0 AND l.pass_hash = '' AND l.max_hits = 0 AND l.blocked = 0 AND l.active = 1 ORDER BY l.updated DESC, l.id DESC LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
    $n = 0;
    foreach ($rows as $r) {
        if ($n >= GL_FAV_RUN || $end - microtime(true) < GL_FAV_REST) break;
        if (gl_fav_update($r, $now, $end)) $n++;
    }
    return $n;
}
/** Ausliefern (l.php ?icon=1): nur das eigene PNG aus dem Zwischenspeicher, sonst das neutrale Zeichen – nie ein Abruf */
function gl_fav_response(string $code): array {
    $t = gl_fav_target(gl_find($code));
    $f = $t ? gl_fav_file($t['host']) : '';
    if ($f !== '' && is_file($f) && time() - (int)filemtime($f) < GL_FAV_OK) return ['image/png', (string)file_get_contents($f)];
    return ['image/svg+xml', GL_FAV_NEUTRAL];
}
function gl_fav_send(string $code): void {
    [$type, $body] = gl_fav_response($code);
    header('Content-Type: ' . $type);
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Cache-Control: private, max-age=3600');
    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
}
