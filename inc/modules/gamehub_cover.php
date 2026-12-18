<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – Titelbild-Quellen (neben dem Steam-Abruf in gamehub.php). Grundsatz bei jeder Quelle: nur der SERVER holt ein Bild einmal
 * (net_fetch mit fester Adresse und strengem host_ok, Größen-/Typ-/Maß-Prüfung, Stundenbudget, Fehlschlag-Merker), legt es unter
 * data/uploads/gamehub/covers/ ab und liefert es über gamehub.php?cover=Q… selbst aus; Besucher sprechen nie mit einem Dritten.
 * Reihenfolge (gh_cover_response): 1. Upload der Moderation, 2. GOG, 3. Steam, 4. Wikimedia Commons, 5. Platzhalter-SVG.
 *
 *  - Upload (Recht gamehub.moderate): PNG/JPEG/WebP bis 5 MB, mit GD zu JPEG neu kodiert (Metadaten weg), Pflicht-Quellenzeile (≤ 200 Zeichen,
 *    wird unter dem Bild als „Bild: …“ gezeigt); Ablage q<QID>.jpg + q<QID>.json.
 *  - GOG (CD PROJEKT, Polen – EU): Wikidata P2725 ist der „Slug“ (z. B. the_witcher_2), keine Zahl. Studiert: öffentliche GOG-Schnittstellen
 *    https://api.gog.com/products/<Zahl-ID> (Feld images.*, braucht die numerische ID) und den Katalog https://catalog.gog.com/v1/catalog?query=…
 *    (Felder id, slug, coverHorizontal; vom GOG-Shop selbst genutzt, ohne Anmeldung). Da nur der Slug bekannt ist, wird der Katalog nach dem Titel
 *    (Slug mit Leerzeichen) gefragt und das Produkt mit EXAKT gleichem Slug genommen; Bild nur von images[-N].gog-statics.com.
 *  - Wikimedia Commons (Stiftung in den USA): Wikidata P18 (Bild) bzw. P154 (Logo) → games.img_wd = Dateiname. Studiert: MediaWiki-Pfadschema
 *    upload.wikimedia.org/wikipedia/commons/thumb/<a>/<ab>/<Datei>/<Breite>px-<Datei> (a/ab = Anfang von md5 des Dateinamens mit „_“) und die
 *    Vorgabe, dass dort nur Standardbreiten (z. B. 500/960) erlaubt sind; Fallback: das Original, auf dem Server verkleinert.
 */

const GH_COVER_UPLOAD_MAX = 5242880;      // 5 MB
const GH_COVER_CREDIT_MAX = 200;
const GH_COVER_BUDGET_PER_HOUR = 40;

// ---------------------------------------------------------------- Bild prüfen und neu kodieren

/**
 * Bilddaten (PNG/JPEG/WebP, bei $allowGif auch GIF) prüfen und mit GD als JPEG neu kodieren (Metadaten und angehängte Daten fallen weg, Transparenz → weiß,
 * höchstens $maxW Pixel breit). null = unbrauchbar (zu klein/groß, kein Bild, beschädigt).
 */
function gh_cover_encode(string $bin, int $maxW = 800, bool $allowGif = true): ?string {
    if ($bin === '' || strlen($bin) > 12582912 || !function_exists('imagecreatefromstring')) return null;
    $info = @getimagesizefromstring($bin);
    $types = $allowGif ? [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF] : [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];
    if (!$info || !in_array($info[2], $types, true)) return null;
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < 100 || $h < 50 || $w > 8000 || $h > 8000 || $w * $h > 25000000) return null;
    $need = $w * $h * 5 + 48 * 1048576;
    $lim = ini_get('memory_limit');
    if ($lim !== '-1' && $lim !== false) {
        $b = (int)$lim; $u = strtolower(substr((string)$lim, -1));
        $b *= $u === 'g' ? 1073741824 : ($u === 'm' ? 1048576 : ($u === 'k' ? 1024 : 1));
        if ($b < $need) { @ini_set('memory_limit', (string)$need); if ((int)ini_get('memory_limit') < $need && ini_get('memory_limit') !== '-1') return null; }
    }
    $im = @imagecreatefromstring($bin);
    if (!$im) return null;
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data') && ($m = @fopen('php://memory', 'r+'))) {   // Drehung übernehmen, bevor die Metadaten wegfallen
        fwrite($m, $bin); rewind($m);
        $ex = @exif_read_data($m); fclose($m);
        $rot = [3 => 180, 6 => -90, 8 => 90][is_array($ex) ? (int)($ex['Orientation'] ?? 1) : 1] ?? 0;
        if ($rot !== 0 && ($r = @imagerotate($im, $rot, 0))) { imagedestroy($im); $im = $r; if ($rot !== 180) [$w, $h] = [$h, $w]; }
    }
    $tw = min($w, $maxW); $th = max(1, (int)round($h * $tw / $w));
    $out = imagecreatetruecolor($tw, $th);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
    imagecopyresampled($out, $im, 0, 0, 0, 0, $tw, $th, $w, $h);
    imagedestroy($im);
    imageinterlace($out, true);
    ob_start(); $okw = imagejpeg($out, null, 85); $jpg = (string)ob_get_clean();
    imagedestroy($out);
    return $okw && strlen($jpg) > 500 ? $jpg : null;
}

// ---------------------------------------------------------------- Ablage, Fehlschlag-Merker, Stundenbudget

function gh_cover_none_active(string $file): bool {
    if (!is_file($file)) return false;
    $c = trim((string)@file_get_contents($file));
    if (preg_match('/^(\d+):(\d+)$/', $c, $m)) return time() < (int)$m[1] + (int)$m[2];
    return time() - (int)@filemtime($file) < 7 * 86400;   // Steam-Format (nur Zeitstempel): 7 Tage
}
function gh_cover_none_set(string $file, int $ttl): void { @file_put_contents($file, time() . ':' . $ttl); }
/** Eine Abruf-Marke aus dem Stundenbudget nehmen (höchstens 40 neue Abrufe je Stunde für alle Quellen zusammen) */
function gh_cover_budget_take(): bool {
    $budget = DATA_DIR . '/cache/gamehub_cover_budget.json';
    $b = is_file($budget) ? (json_decode((string)file_get_contents($budget), true) ?: []) : [];
    $hr = (int)floor(time() / 3600);
    if (($b['h'] ?? 0) !== $hr) $b = ['h' => $hr, 'n' => 0];
    if ((int)$b['n'] >= GH_COVER_BUDGET_PER_HOUR) return false;
    $b['n'] = (int)$b['n'] + 1; @mkdir(DATA_DIR . '/cache', 0755, true); @file_put_contents($budget, json_encode($b), LOCK_EX);
    return true;
}
function gh_cover_write(string $path, string $data): bool {
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $data, LOCK_EX) === false) return false;
    @chmod($tmp, 0640);
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

// ---------------------------------------------------------------- Upload der Moderation

function gh_cover_up_file(int $qid): string { return gh_cover_dir() . '/q' . $qid . '.jpg'; }
function gh_cover_up_meta_file(int $qid): string { return gh_cover_dir() . '/q' . $qid . '.json'; }
function gh_cover_up_exists(int $qid): bool { return $qid > 0 && is_file(DATA_DIR . '/uploads/gamehub/covers/q' . $qid . '.jpg'); }
/** Quellenzeile des hochgeladenen Bildes oder null */
function gh_cover_up_credit(int $qid): ?string {
    if (!gh_cover_up_exists($qid)) return null;
    $j = json_decode((string)@file_get_contents(DATA_DIR . '/uploads/gamehub/covers/q' . $qid . '.json'), true);
    $c = is_array($j) ? gm_line((string)($j['credit'] ?? ''), GH_COVER_CREDIT_MAX) : '';
    return $c !== '' ? $c : null;
}
/** Nur Moderation (gamehub.moderate); Verweigerung im Protokoll */
function gh_cover_mod_only(?array $u, string $what): array {
    $u = gm_require_user($u);
    if (!gh_is_moderator($u)) {
        audit('Aktion verweigert', 'Fehlendes Recht: gamehub.moderate (' . $what . ')', 'warn', $u);
        throw new GhRule('Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS['gamehub.moderate'][0] ?? 'gamehub.moderate') . '“.');
    }
    return $u;
}
/** Titelbild hochladen ($file = Eintrag aus $_FILES; Tests setzen $GLOBALS['__gm_test_upload']) */
function gh_cover_upload(?array $u, int $qid, string $credit, $file, ?Db $db = null): void {
    $u = gh_cover_mod_only($u, 'Titelbild hochladen');
    if (!gh_game($qid, $db)) throw new GhRule('Dieses Spiel gibt es nicht.');
    gm_rate('cover', (int)$u['id'], 10);
    $credit = gm_line($credit, GH_COVER_CREDIT_MAX);
    if (mb_strlen($credit) < 3) throw new GhRule('Bitte Quelle bzw. Urheber des Bildes angeben (mindestens 3 Zeichen, höchstens ' . GH_COVER_CREDIT_MAX . ').');
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || (string)($file['tmp_name'] ?? '') === '') throw new GhRule('Bitte ein Bild wählen.');
    $tmp = (string)$file['tmp_name'];
    $uploaded = !empty($GLOBALS['__gm_test_upload']) ? is_file($tmp) : is_uploaded_file($tmp);
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$uploaded) throw new GhRule('Upload fehlgeschlagen oder Datei zu groß (höchstens 5 MB).');
    $size = (int)@filesize($tmp);
    if ($size <= 0 || $size > GH_COVER_UPLOAD_MAX) throw new GhRule('Das Bild ist zu groß (höchstens 5 MB).');
    $info = @getimagesize($tmp);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) throw new GhRule('Nur Bilder im Format PNG, JPEG oder WebP.');
    if (!function_exists('imagecreatefromstring')) throw new GhRule('Die Bildverarbeitung (GD) ist auf diesem Server nicht verfügbar.');
    $jpg = gh_cover_encode((string)file_get_contents($tmp), 1000, false);
    if ($jpg === null) throw new GhRule('Das Bild ist ungültig oder hat eine unpassende Größe (mindestens 100 × 50, höchstens 8000 Pixel je Seite).');
    $dir = gh_cover_dir();
    if (!gh_cover_write($dir . '/q' . $qid . '.jpg', $jpg) || !gh_cover_write($dir . '/q' . $qid . '.json', json_encode(['credit' => $credit, 'by' => (int)$u['id'], 'at' => time()], JSON_UNESCAPED_UNICODE)))
        throw new GhRule('Das Bild konnte nicht gespeichert werden.');
    audit('GhostGames: Titelbild hochgeladen', 'Q' . $qid . ' – Quelle: ' . $credit, 'info', $u);
}
function gh_cover_remove(?array $u, int $qid): void {
    $u = gh_cover_mod_only($u, 'Titelbild entfernen');
    if (!gh_cover_up_exists($qid)) throw new GhRule('Für dieses Spiel gibt es kein hochgeladenes Titelbild.');
    @unlink(gh_cover_up_file($qid)); @unlink(gh_cover_up_meta_file($qid));
    audit('GhostGames: Titelbild entfernt', 'Q' . $qid, 'info', $u);
}

// ---------------------------------------------------------------- Quellen je Spiel (in der Reihenfolge des Abrufs)

/** Dateiname auf Commons prüfen (Länge, Zeichen, Endung) → bereinigter Name oder '' */
function gh_commons_name(string $f): string {
    $f = trim(str_replace('_', ' ', $f));
    if ($f === '' || mb_strlen($f) > 200 || preg_match('/[\x00-\x1F\x7F\/\\\\<>"{}|^`#?%]/u', $f)) return '';
    return preg_match('/\.(jpe?g|png|webp|gif|svg)$/i', $f) ? $f : '';
}
/** Wikidata-Wert (Special:FilePath-Adresse oder Dateiname) → Dateiname auf Commons oder '' */
function gh_wd_commons_file(string $v): string {
    if (preg_match('~^https?://commons\.wikimedia\.org/wiki/Special:FilePath/(.+)$~i', $v, $m)) $v = rawurldecode($m[1]);
    return gh_commons_name($v);
}
/**
 * Quellen, die für dieses Spiel in Frage kommen (Schalter an und Kennung vorhanden), in der Abruf-Reihenfolge GOG → Steam → Commons.
 * @return array<int,array{kind:string,file:string,none:string}> file/none = lokale Dateien
 */
function gh_cover_sources(array $g): array {
    $d = DATA_DIR . '/uploads/gamehub/covers';
    $out = [];
    $gog = (string)($g['gog_id'] ?? '');
    if (gh_gog_covers_on() && preg_match('/^[a-z0-9_]{1,80}$/', $gog)) $out[] = ['kind' => 'gog', 'id' => $gog, 'file' => $d . '/gog-' . $gog . '.jpg', 'none' => $d . '/gog-' . $gog . '.none'];
    $app = (string)($g['steam_id'] ?? '');
    if (gh_covers_on() && preg_match('/^\d{1,10}$/', $app)) $out[] = ['kind' => 'steam', 'id' => $app, 'file' => $d . '/' . $app . '.jpg', 'none' => $d . '/' . $app . '.none'];
    $wd = gh_commons_name((string)($g['img_wd'] ?? ''));
    if (gh_commons_covers_on() && $wd !== '') { $k = substr(sha1($wd), 0, 16); $out[] = ['kind' => 'commons', 'id' => $wd, 'file' => $d . '/wc-' . $k . '.jpg', 'none' => $d . '/wc-' . $k . '.none']; }
    return $out;
}
/** Kann für dieses Spiel irgendein Bild ausgeliefert werden? (steuert, ob das <img> ausgegeben wird) */
function gh_cover_possible(array $g): bool { return gh_cover_up_exists((int)$g['qid']) || gh_cover_sources($g) !== []; }
/**
 * Quellenangabe unter dem Bild: ['text' => Zeile, 'url' => Link oder ''] – nur für Upload und Commons; null = keine (oder noch nicht entschieden).
 * Entscheidet wie gh_cover_response: erste Quelle mit lokaler Datei; eine noch nicht geholte, nicht gesperrte Quelle davor → unbekannt.
 */
function gh_cover_credit(array $g): ?array {
    $q = (int)$g['qid'];
    if ($c = gh_cover_up_credit($q)) return ['kind' => 'upload', 'text' => $c, 'url' => ''];
    foreach (gh_cover_sources($g) as $s) {
        if (is_file($s['file'])) return $s['kind'] === 'commons' ? ['kind' => 'commons', 'text' => 'Wikimedia Commons', 'url' => 'https://commons.wikimedia.org/wiki/File:' . rawurlencode(str_replace(' ', '_', $s['id']))] : null;
        if (!gh_cover_none_active($s['none'])) return null;
    }
    return null;
}
function gh_cover_credit_html(array $g): string {
    $c = gh_cover_credit($g);
    if (!$c) return '';
    return '<p class="cm-hint gh-credit"><span>Bild:</span> ' . ($c['url'] !== '' ? '<a href="' . e($c['url']) . '" target="_blank" rel="noopener noreferrer nofollow" data-no-i18n>' . e($c['text']) . ' ↗</a>' : '<span data-no-i18n>' . e($c['text']) . '</span>') . '</p>';
}
/** Moderation: Upload-/Entfernen-Formular (eingeklappt) */
function gh_cover_admin_html(array $g, ?array $me, string $back): string {
    if (!gh_is_moderator($me)) return '';
    $q = (int)$g['qid'];
    $h = '<details class="cm-report gh-covermod"><summary class="small muted">🖼 Titelbild verwalten</summary>'
        . gm_form('cover_upload', ['g' => gh_qid_label($q), 'back' => $back], ' class="cm-form"', true)
        . '<label class="field" for="cvf' . $q . '">Bild (PNG, JPEG oder WebP, höchstens 5 MB)</label><input id="cvf' . $q . '" type="file" name="image" accept="image/png,image/jpeg,image/webp" required>'
        . '<label class="field" for="cvc' . $q . '">Quelle / Urheber (Pflicht, wird unter dem Bild gezeigt)</label><input id="cvc' . $q . '" name="credit" maxlength="' . GH_COVER_CREDIT_MAX . '" minlength="3" required placeholder="z. B. Pressekit des Studios, CC BY 4.0">'
        . '<p class="cm-hint">Nur Bilder, die ihr verwenden dürft. Das Bild wird auf dem Server neu kodiert (Metadaten entfernt) und von dort ausgeliefert.</p>'
        . '<button class="btn btn-sm btn-gold">Hochladen</button></form>';
    if (gh_cover_up_exists($q)) $h .= gm_form('cover_remove', ['g' => gh_qid_label($q), 'back' => $back], ' class="cm-row"') . '<button class="btn btn-sm btn-danger">Hochgeladenes Bild entfernen</button></form>';
    return $h . '</details>';
}

// ---------------------------------------------------------------- Abruf: GOG und Commons

/** Antwort eines Bild-Abrufs prüfen → [JPEG|null, Fehlerart 'none'|'transient'|''] */
function gh_cover_image_result(array $r, int $maxW): array {
    $code = (int)$r['code'];
    if ($code === 0 || $code === 429 || $code >= 500) return [null, 'transient'];
    if ($code !== 200 || !in_array($r['type'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return [null, 'none'];
    $jpg = gh_cover_encode((string)$r['body'], $maxW);
    return $jpg === null ? [null, 'none'] : [$jpg, ''];
}
/**
 * GOG-Titelbild: Katalog nach dem Titel fragen, Produkt mit gleichem Slug nehmen, dessen coverHorizontal laden.
 * @return array [JPEG|null, 'none'|'transient'|'budget'|'']
 */
function gh_cover_fetch_gog(string $slug): array {
    if (!preg_match('/^[a-z0-9_]{1,80}$/', $slug)) return [null, 'none'];
    if (!gh_cover_budget_take()) return [null, 'budget'];
    $r = net_fetch('https://catalog.gog.com/v1/catalog?query=' . rawurlencode(str_replace('_', ' ', $slug)) . '&limit=48&locale=en-US', ['max' => 3145728, 'timeout' => 12, 'redirects' => 0, 'agent' => GH_UA,
        'headers' => ['Accept: application/json'], 'host_ok' => fn($h) => $h === 'catalog.gog.com']);
    $code = (int)$r['code'];
    if ($code === 0 || $code === 429 || $code >= 500) return [null, 'transient'];
    $j = $code === 200 ? json_decode((string)$r['body'], true) : null;
    if (!is_array($j) || !is_array($j['products'] ?? null)) return [null, 'none'];
    $url = '';
    foreach ($j['products'] as $p) {
        if (is_array($p) && ($p['slug'] ?? null) === $slug && preg_match('~^https://images(?:-\d)?\.gog-statics\.com/[0-9a-f]{64}\.(?:png|jpe?g|webp)$~', (string)($p['coverHorizontal'] ?? ''))) { $url = (string)$p['coverHorizontal']; break; }
    }
    if ($url === '') return [null, 'none'];
    if (!gh_cover_budget_take()) return [null, 'budget'];
    $r = net_fetch($url, ['max' => 3145728, 'timeout' => 12, 'redirects' => 0, 'agent' => GH_UA, 'headers' => ['Accept: image/*'],
        'host_ok' => fn($h) => (bool)preg_match('/^images(-\d)?\.gog-statics\.com$/', $h)]);
    return gh_cover_image_result($r, 800);
}
/** Commons-Adressen einer Datei: [Vorschaubild (500 px), Original] – nur upload.wikimedia.org */
function gh_commons_urls(string $name): array {
    $n = str_replace(' ', '_', $name); $h = md5($n);
    $base = 'https://upload.wikimedia.org/wikipedia/commons/';
    $svg = (bool)preg_match('/\.svg$/i', $n);
    return [$base . 'thumb/' . $h[0] . '/' . substr($h, 0, 2) . '/' . rawurlencode($n) . '/500px-' . rawurlencode($n) . ($svg ? '.png' : ''), $svg ? '' : $base . $h[0] . '/' . substr($h, 0, 2) . '/' . rawurlencode($n)];
}
/** Commons-Titelbild: Vorschaubild, sonst Original (auf dem Server verkleinert). @return array [JPEG|null, 'none'|'transient'|'budget'|''] */
function gh_cover_fetch_commons(string $name): array {
    $name = gh_commons_name($name);
    if ($name === '') return [null, 'none'];
    [$thumb, $orig] = gh_commons_urls($name);
    foreach ([[$thumb, 2097152], [$orig, 4194304]] as $i => [$url, $max]) {
        if ($url === '') break;
        if (!gh_cover_budget_take()) return [null, 'budget'];
        $r = net_fetch($url, ['max' => $max, 'timeout' => 15, 'redirects' => 0, 'agent' => GH_UA, 'headers' => ['Accept: image/*'], 'host_ok' => fn($h) => $h === 'upload.wikimedia.org']);
        [$jpg, $err] = gh_cover_image_result($r, 800);
        if ($jpg !== null || $err === 'transient') return [$jpg, $err];
        if ((int)$r['code'] === 200) break;   // Antwort war da, aber unbrauchbar: das Original bringt nichts Besseres
    }
    return [null, 'none'];
}
