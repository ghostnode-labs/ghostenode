<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLinks – Scanner: Produktbilder über den eigenen Server (die IP der Nutzer geht nicht an Dritte, keine Lockerung der CSP).
 * Der Browser nennt nur Nummer und Bildart; die Adresse kommt aus dem Zwischenspeicher des Nachschlagens. Nur die vier Bild-Server,
 * keine Weiterleitung, Größengrenze, Art am Inhalt geprüft (JPEG/PNG/WebP), mit GD neu gezeichnet. Bilder: CC BY-SA. Eigene Umsetzung.
 */
const GL_ART_IMG_KINDS = ['front', 'ingredients', 'nutrition'];
const GL_ART_IMG_HOSTS = ['images.openfoodfacts.org', 'images.openbeautyfacts.org', 'images.openpetfoodfacts.org', 'images.openproductsfacts.org'];
const GL_ART_IMG_MAX = 614400;          // 600 kB je Bild
const GL_ART_IMG_FILES = 1500;          // Zwischenspeicher: höchstens so viele Bilder …
const GL_ART_IMG_BYTES = 157286400;     // … und höchstens 150 MB
const GL_ART_IMG_ASK_USER = 40;         // Abrufe je Minute: je Person, und beim Anbieter insgesamt
const GL_ART_IMG_FETCH_ALL = 40;

/** Bildtyp am Inhalt (nie am Namen oder an Kopfzeilen) → Endung oder '' */
function gl_art_img_type(string $b): string {
    if (str_starts_with($b, "\xff\xd8\xff")) return 'jpg';
    if (str_starts_with($b, "\x89PNG\r\n\x1a\n")) return 'png';
    return str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP' ? 'webp' : '';
}
/** geprüftes, möglichst neu gezeichnetes Bild → [Endung, Bytes] oder null */
function gl_art_img_clean(string $b): ?array {
    $type = gl_art_img_type($b);
    if ($type === '' || strlen($b) > GL_ART_IMG_MAX || !function_exists('getimagesizefromstring')) return null;
    $i = @getimagesizefromstring($b);
    if (!$i || $i[0] < 1 || $i[1] < 1 || $i[0] > 2000 || $i[1] > 2000 || !in_array($i[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return null;
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return [$type, $b];
    $src = @imagecreatefromstring($b);
    if (!$src) return null;
    $im = imagecreatetruecolor($i[0], $i[1]);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imagecopy($im, $src, 0, 0, 0, 0, $i[0], $i[1]);
    ob_start(); $ok = imagejpeg($im, null, 85); $out = (string)ob_get_clean();
    return $ok && $out !== '' ? ['jpg', $out] : null;
}
function gl_art_img_dir(): string { return DATA_DIR . '/cache/gl_article_img'; }
/** abgelaufene Bilder weg, dann die ältesten, bis Anzahl und Gesamtgröße passen */
function gl_art_img_trim(int $now, int $max = GL_ART_IMG_FILES, int $bytes = GL_ART_IMG_BYTES): void {
    $files = []; $sum = 0;
    foreach (glob(gl_art_img_dir() . '/*') ?: [] as $f) {
        $age = $now - (int)@filemtime($f);
        if ($age >= GL_ART_FOUND || (str_ends_with($f, '.tmp') && $age >= 3600)) { @unlink($f); continue; }
        if (str_ends_with($f, '.tmp')) continue;
        $files[$f] = (int)@filemtime($f); $sum += (int)@filesize($f);
    }
    asort($files);
    foreach (array_keys($files) as $f) {
        if (count($files) <= $max && $sum <= $bytes) break;
        $sum -= (int)@filesize($f); unset($files[$f]); @unlink($f);
    }
}
/** → ['ok' => true, 'type' => Inhaltstyp, 'body' => Bytes] oder ['ok' => false, 'error' => …, 'status' => HTTP] */
function gl_art_image(string $number, string $kind, ?array $me, string $ip, ?int $now = null): array {
    $now = $now ?? time();
    $fail = fn(int $status, string $error = 'Dieses Bild ist nicht verfügbar.') => ['ok' => false, 'error' => $error, 'status' => $status];
    if (!in_array($kind, GL_ART_IMG_KINDS, true) || !gl_art_valid('product', $number)) return $fail(400);
    require_once __DIR__ . '/nexuswarn.php';
    $who = !empty($me['id']) ? 'u' . (int)$me['id'] : gl_ip_key($ip);
    $busy = $fail(429, 'Gerade sind zu viele Anfragen unterwegs – bitte in einer Minute noch einmal.');
    if (nw_rate_over('gl-art-img|' . $who, GL_ART_IMG_ASK_USER)) return $busy;
    $c = gl_art_cache_get('product', $number, $now);
    $url = gl_art_img_url($c['data']['img'][$kind] ?? null);
    if ($url === '') return $fail(404);
    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $base = gl_art_img_dir() . '/' . $number . '_' . $kind . '_' . substr(hash('sha256', $url), 0, 12);
    foreach ($types as $ext => $mime) if (is_file($base . '.' . $ext) && $now - (int)filemtime($base . '.' . $ext) < GL_ART_FOUND) return ['ok' => true, 'type' => $mime, 'body' => (string)file_get_contents($base . '.' . $ext)];
    if (nw_rate_over('gl-art-all|img', GL_ART_IMG_FETCH_ALL)) return $busy;
    $r = net_fetch($url, ['schemes' => ['https'], 'ports' => [443], 'redirects' => 0, 'max' => GL_ART_IMG_MAX, 'timeout' => 10, 'connect' => 5, 'deadline' => microtime(true) + 12,
        'host_ok' => fn(string $h): bool => in_array($h, GL_ART_IMG_HOSTS, true), 'agent' => 'GhostNode (+' . gl_site() . ')']);
    if ((int)$r['code'] !== 200 || ($clean = gl_art_img_clean((string)$r['body'])) === null) return $fail(502);
    [$ext, $body] = $clean;
    $dir = gl_art_img_dir();
    if (is_dir($dir) || @mkdir($dir, 0700, true)) {
        $tmp = $base . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $base . '.' . $ext)) @unlink($tmp);
        if (random_int(1, 30) === 1) gl_art_img_trim($now);
    }
    return ['ok' => true, 'type' => $types[$ext], 'body' => $body];
}
