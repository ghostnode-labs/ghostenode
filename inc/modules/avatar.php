<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.6 „Profilbilder überall“ – EIN Profilbild je GhostID. GhostNode ist die einzige Quelle (Besitzerin, 2026-12-01):
 * Mastodon und das Gameserver-Panel bekommen das Bild von hier (server/ghostnode-root.sh, Block „gn-avatar“); dort selbst
 * geänderte Bilder werden beim nächsten Abgleich wieder ersetzt.
 *
 *  • Quellen: eigenes Bild (Upload, im Browser quadratisch zugeschnitten), Fursona-Bild aus dem Furry Hub (im Browser gerastert),
 *    Discord-Bild (verknüpftes Konto, cdn.discordapp.com), VRChat-Bild (nur, wenn die Webseite das VRChat-Konto schon kennt – über
 *    denselben angemeldeten Datei-Abruf wie nexus.php?img, keine neuen VRChat-Abfragen), Standard „Geistling“ in der Rollenfarbe.
 *  • Jedes Bild wird mit GD neu kodiert (entfernt Metadaten und versteckte Inhalte): 512/128/64 px als WebP + PNG.
 *    Vor dem Dekodieren: Typ aus den Kopfdaten (nur PNG/JPEG/WebP/GIF, nie SVG), Größe, Kantenlänge und Pixelzahl (Dekompressionsbombe).
 *  • Ablage: data/uploads/avatars/<Zufall>_<px>.(webp|png) – data/ ist gesperrt; ausgeliefert nur über avatar.php
 *    (signierter Link je Konto: keine Aufzählung über Konto-Nummern, Version im Link → lange zwischenspeicherbar).
 *  • Nie 18+ (öffentlich sichtbar): melden, Entfernen durch die Moderation (Recht avatars.moderate), höchstens AV_DAY_LIMIT Wechsel
 *    in 24 Stunden, alles im Protokoll.
 *
 * Eigene Umsetzung für GhostNode Labs. Tabellen in der Site-Datenbank, additiv und beim ersten Gebrauch angelegt (SQLite + MySQL).
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';

const AV_SIZES = [512, 128, 64];
const AV_MAX_BYTES = 5 * 1024 * 1024;     // hochgeladene Datei
const AV_MAX_SIDE = 4096;                 // Kantenlänge (Kopfdaten, vor dem Dekodieren)
const AV_MAX_PIXELS = 4096 * 4096;        // Pixelzahl – Schutz vor Dekompressionsbomben
const AV_MIN_SIDE = 32;
const AV_DAY_LIMIT = 5;                   // Wechsel je 24 Stunden (Zurück auf Standard zählt nicht)
const AV_FETCH_MAX = 3 * 1024 * 1024;     // Discord/VRChat-Bild
const AV_SOURCES = ['default' => 'Geistling (Standard in deiner Rollenfarbe)', 'upload' => 'Eigenes Bild', 'fursona' => 'Fursona aus dem Furry Hub',
    'discord' => 'Discord-Bild', 'vrchat' => 'VRChat-Bild'];
const AV_REPORT_REASONS = ['nsfw' => 'nicht jugendfrei / 18+', 'abuse' => 'beleidigend / Hass', 'impersonation' => 'gibt sich als jemand anderes aus', 'other' => 'Sonstiges'];

class AvError extends RuntimeException {}

function av_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('av_schema', '0') === '1') return;
    $db = site_db();
    $db->exec("CREATE TABLE IF NOT EXISTS user_avatar (
        user_id        INTEGER PRIMARY KEY,
        source         TEXT NOT NULL DEFAULT 'default',
        file           TEXT NOT NULL DEFAULT '',
        updated        INTEGER NOT NULL DEFAULT 0,
        removed_at     INTEGER NOT NULL DEFAULT 0,
        removed_by     INTEGER NOT NULL DEFAULT 0,
        removed_reason TEXT NOT NULL DEFAULT ''
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS avatar_log (
        id      INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        ts      INTEGER NOT NULL DEFAULT 0,
        action  TEXT NOT NULL DEFAULT ''
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_avatar_log_user ON avatar_log(user_id, ts)');
    $db->exec("CREATE TABLE IF NOT EXISTS avatar_report (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id    INTEGER NOT NULL,
        reporter   INTEGER NOT NULL,
        file       TEXT NOT NULL DEFAULT '',
        reason     TEXT NOT NULL DEFAULT '',
        note       TEXT NOT NULL DEFAULT '',
        created    INTEGER NOT NULL DEFAULT 0,
        status     TEXT NOT NULL DEFAULT 'open',
        handled_by INTEGER NOT NULL DEFAULT 0,
        handled_at INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_avatar_report_status ON avatar_report(status, created)');
    set_setting('av_schema', '1');
}

function av_dir(): string {
    $d = DATA_DIR . '/uploads/avatars';
    if (!is_dir($d)) @mkdir($d, 0750, true);
    return $d;
}

// ---------------------------------------------------------------- Lesen (eine Abfrage je Aufruf für alle Konten)

/** alle Profilbild-Zeilen + Rollenfarben (je Anfrage einmal; $reset nach Änderungen) */
function av_rows(bool $reset = false): array {
    static $rows = null;
    if ($reset) { $rows = null; return []; }
    if ($rows !== null) return $rows;
    av_schema();
    $rows = [];
    foreach (site_db()->query('SELECT u.id, r.color, a.source, a.file, a.updated, a.removed_at FROM users u JOIN roles r ON r.id = u.role_id LEFT JOIN user_avatar a ON a.user_id = u.id') as $r) {
        $rows[(int)$r['id']] = ['color' => av_color_clean((string)$r['color']), 'source' => (string)($r['source'] ?? 'default') ?: 'default', 'file' => (string)($r['file'] ?? ''),
            'updated' => (int)($r['updated'] ?? 0), 'removed_at' => (int)($r['removed_at'] ?? 0)];
    }
    return $rows;
}
function av_color_clean(string $c): string { return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : '#38d5e6'; }

/** Stand eines Kontos: ['source', 'file' (leer = Geistling), 'color', 'v' (Version, steckt im Link)] */
function av_state(int $uid): array {
    $r = av_rows()[$uid] ?? ['color' => '#38d5e6', 'source' => 'default', 'file' => '', 'updated' => 0, 'removed_at' => 0];
    $file = preg_match('/^[0-9a-f]{32}$/', $r['file']) ? $r['file'] : '';
    $src = $file === '' ? 'default' : $r['source'];
    return ['source' => $src, 'file' => $file, 'color' => $r['color'], 'updated' => $r['updated'], 'removed_at' => $r['removed_at'],
        'v' => $file !== '' ? substr($file, 0, 12) : 'g' . substr($r['color'], 1)];
}

/** Signatur im Link (16 Hex) – verhindert, dass jemand alle Konto-Nummern durchprobiert */
function av_sig(int $uid): string { return substr(hash_hmac('sha256', 'avatar-v1|' . $uid, crypto_key('avatar')), 0, 16); }

function av_size(int $size): int { foreach ([64, 128, 512] as $s) if ($size <= $s) return $s; return 512; }

/** öffentliche Adresse der Webseite ohne „/“ am Ende (CLI: Einstellung site_url bzw. GN_SITE_URL) */
function av_base(): string {
    $s = setting('site_url', '');
    if (preg_match('#^https://[\w.\-]+(:\d+)?(/[\w./\-]*)?$#', $s)) return rtrim($s, '/');
    $env = (string)getenv('GN_SITE_URL');
    if (preg_match('#^https://[\w.\-]+(:\d+)?(/[\w./\-]*)?$#', $env)) return rtrim($env, '/');
    if (PHP_SAPI === 'cli') return 'https://ghostnode-labs.dev';
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/**
 * Adresse des Profilbilds – überall auf der Webseite, in OIDC und in den App-Schnittstellen.
 * $size wird auf 64/128/512 gerundet, $fmt '' (Browser entscheidet: WebP oder PNG) | 'png' | 'webp', $abs = mit https://domain.
 */
function user_avatar_url(int $uid, int $size = 128, bool $abs = false, string $fmt = ''): string {
    $st = av_state($uid);
    $q = 'avatar.php?u=' . $uid . '&s=' . av_size($size) . '&v=' . $st['v'] . '&k=' . av_sig($uid) . (in_array($fmt, ['png', 'webp'], true) ? '&f=' . $fmt : '');
    return $abs ? av_base() . '/' . $q : $q;
}

/** <img> mit dem Profilbild (rund über die Klasse; Größe fest, damit nichts springt) */
function user_avatar_img(int $uid, int $px = 32, string $cls = 'gn-av', string $alt = ''): string {
    $u = htmlspecialchars(user_avatar_url($uid, $px * 2), ENT_QUOTES, 'UTF-8');
    return '<img class="' . htmlspecialchars($cls, ENT_QUOTES, 'UTF-8') . '" src="' . $u . '" width="' . $px . '" height="' . $px . '" alt="' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . '" loading="lazy" decoding="async">';
}

/**
 * VRChat-IDs (Nexus-Community, App) → absolute Bild-Adresse – nur für IDs, die mit einer aktiven GhostID verbunden sind
 * (Tabelle accounts der VRC-Nexus-Verbindung der Webseite). Unbekannte IDs fehlen in der Antwort.
 */
function av_urls_for_vrc(array $vrcIds, int $size = 128): array {
    $ids = array_values(array_unique(array_filter(array_map(fn($v) => strtolower((string)$v), $vrcIds), fn($v) => $v !== '' && strlen($v) <= 64)));
    if (!$ids) return [];
    try {
        require_once __DIR__ . '/vrchat.php';
        $out = [];
        // GhostCommunity (docs/ghostid-zugang.md): „gn_<Konto>“ ist die Community-Kennung eines Kontos ohne VRChat → direkt dessen Profilbild
        foreach ($ids as $v) if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $v, $m) && isset(av_rows()[(int)$m[1]])) $out[$v] = user_avatar_url((int)$m[1], $size, true);
        foreach (array_chunk($ids, 200) as $chunk) {
            $st = vrc_db()->prepare('SELECT user_id, vrc_id FROM accounts WHERE LOWER(vrc_id) IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            $rows = av_rows();
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($rows[(int)$r['user_id']])) $out[strtolower((string)$r['vrc_id'])] = user_avatar_url((int)$r['user_id'], $size, true);
        }
        return $out;
    } catch (Throwable $e) { return []; }
}

/**
 * Postfach: Absender-Adresse eines lokalen Kontos (u<ID>@post.<domain> oder <name>@<domain>) → Konto-Nummer, sonst 0.
 * Rollen-Adressen (postmaster, abuse …) nie – die gehören keiner einzelnen Person.
 */
function av_uid_for_mail(string $addr): int {
    $addr = strtolower(trim($addr));
    if ($addr === '' || !preg_match('/^([^@\s+]{1,64})(\+[^@\s]*)?@([a-z0-9.-]{1,253})$/', $addr, $m)) return 0;
    try {
        require_once __DIR__ . '/inbox.php';
        if (in_array($m[1], MAIL_RESERVED, true)) return 0;
        $ids = inbox_resolve($addr);
        return count($ids) === 1 && (int)$ids[0] > 0 ? (int)$ids[0] : 0;
    } catch (Throwable $e) { return 0; }
}

// ---------------------------------------------------------------- Prüfen + neu kodieren

/** Kopfdaten prüfen, BEVOR dekodiert wird → [Breite, Höhe, MIME]. Wirft AvError mit deutschem Text. */
function av_check_bytes(string $bytes): array {
    $n = strlen($bytes);
    if ($n === 0) throw new AvError('Leere Datei.');
    if ($n > AV_MAX_BYTES) throw new AvError('Das Bild ist zu groß (höchstens 5 MB).');
    $head = ltrim(substr($bytes, 0, 512));
    if (stripos($head, '<svg') !== false || stripos($head, '<?xml') === 0 || stripos($head, '<!doctype') === 0 || stripos($head, '<html') === 0)
        throw new AvError('SVG und andere Text-Formate gehen nicht – bitte PNG, JPG, WebP oder GIF.');
    $info = @getimagesizefromstring($bytes);
    $types = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_WEBP => 'image/webp', IMAGETYPE_GIF => 'image/gif'];
    if (!$info || !isset($types[$info[2]])) throw new AvError('Nur PNG, JPG, WebP oder GIF.');
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < AV_MIN_SIDE || $h < AV_MIN_SIDE) throw new AvError('Das Bild ist zu klein (mindestens ' . AV_MIN_SIDE . ' × ' . AV_MIN_SIDE . ' Pixel).');
    if ($w > AV_MAX_SIDE || $h > AV_MAX_SIDE || $w * $h > AV_MAX_PIXELS) throw new AvError('Das Bild hat zu viele Pixel (höchstens ' . AV_MAX_SIDE . ' × ' . AV_MAX_SIDE . ').');
    return [$w, $h, $types[$info[2]]];
}

/** Zuschnitt (Quelle, Pixel) säubern: Quadrat innerhalb des Bildes; ohne Angabe mittig das größte Quadrat */
function av_crop_rect(int $w, int $h, ?array $crop): array {
    $side = min($w, $h);
    $x = intdiv($w - $side, 2); $y = intdiv($h - $side, 2);
    if ($crop && isset($crop['size'])) {
        $s = (int)round((float)$crop['size']);
        $cx = (int)round((float)($crop['x'] ?? 0)); $cy = (int)round((float)($crop['y'] ?? 0));
        $s = max(AV_MIN_SIDE, min($side, $s));
        $x = max(0, min($w - $s, $cx)); $y = max(0, min($h - $s, $cy)); $side = $s;
    }
    return [$x, $y, $side];
}

/** neu kodieren → Dateiname (32 Hex); legt <name>_<px>.webp|.png für alle Größen an */
function av_encode(string $bytes, ?array $crop = null): string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) throw new AvError('Bildbearbeitung (GD) fehlt auf dem Server.');
    [$w, $h] = av_check_bytes($bytes);
    $im = @imagecreatefromstring($bytes);
    if (!$im) throw new AvError('Das Bild ließ sich nicht lesen.');
    if (imagesx($im) !== $w || imagesy($im) !== $h) { imagedestroy($im); throw new AvError('Das Bild ist beschädigt.'); }
    if (!imageistruecolor($im)) imagepalettetotruecolor($im);
    [$x, $y, $side] = av_crop_rect($w, $h, $crop);
    $name = bin2hex(random_bytes(16));
    $dir = av_dir();
    $written = [];
    try {
        foreach (AV_SIZES as $px) {
            $dst = imagecreatetruecolor($px, $px);
            imagealphablending($dst, false); imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagecopyresampled($dst, $im, 0, 0, $x, $y, $px, $px, $side, $side);
            $base = $dir . '/' . $name . '_' . $px;
            if (!@imagepng($dst, $base . '.png', 7)) throw new AvError('Bild konnte nicht gespeichert werden.');
            $written[] = $base . '.png';
            if (function_exists('imagewebp') && @imagewebp($dst, $base . '.webp', 86)) $written[] = $base . '.webp';
            imagedestroy($dst);
        }
    } catch (Throwable $e) {
        foreach ($written as $f) @unlink($f);
        imagedestroy($im);
        throw $e instanceof AvError ? $e : new AvError('Bild konnte nicht gespeichert werden.');
    }
    imagedestroy($im);
    return $name;
}

function av_files_delete(string $name): void {
    if (!preg_match('/^[0-9a-f]{32}$/', $name)) return;
    foreach (AV_SIZES as $px) foreach (['png', 'webp'] as $ext) @unlink(av_dir() . '/' . $name . '_' . $px . '.' . $ext);
}

// ---------------------------------------------------------------- Ändern (eigenes Konto)

/** Wechsel in den letzten 24 Stunden */
function av_changes_24h(int $uid, ?int $now = null): int {
    av_schema();
    $st = site_db()->prepare("SELECT COUNT(*) FROM avatar_log WHERE user_id = ? AND ts > ? AND action IN ('upload', 'fursona', 'discord', 'vrchat')");
    $st->execute([$uid, ($now ?? time()) - 86400]);
    return (int)$st->fetchColumn();
}
function av_changes_left(int $uid): int { return max(0, AV_DAY_LIMIT - av_changes_24h($uid)); }

function av_log(int $uid, string $action): void {
    site_db()->prepare('INSERT INTO avatar_log (user_id, ts, action) VALUES (?, ?, ?)')->execute([$uid, time(), $action]);
}

function av_row_put(int $uid, string $source, string $file): void {
    $db = site_db();
    $db->prepare('DELETE FROM user_avatar WHERE user_id = ?')->execute([$uid]);
    $db->prepare('INSERT INTO user_avatar (user_id, source, file, updated) VALUES (?, ?, ?, ?)')->execute([$uid, $source, $file, time()]);
    av_rows(true);
}

/**
 * Neues Bild aus Bytes setzen (Upload, Fursona, Discord, VRChat). Prüft die Wechsel-Grenze, kodiert neu, löscht das alte Bild.
 * $actor = Person, die es auslöst (für das Protokoll).
 */
function av_set_bytes(int $uid, string $bytes, string $source, ?array $crop = null, ?array $actor = null): array {
    if (!in_array($source, ['upload', 'fursona', 'discord', 'vrchat'], true)) throw new AvError('Unbekannte Quelle.');
    av_schema();
    if (av_changes_24h($uid) >= AV_DAY_LIMIT) throw new AvError('Du hast dein Profilbild heute schon ' . AV_DAY_LIMIT . '-mal gewechselt – bitte morgen wieder.');
    $old = av_state($uid);
    $name = av_encode($bytes, $crop);
    av_row_put($uid, $source, $name);
    if ($old['file'] !== '') av_files_delete($old['file']);
    av_log($uid, $source);
    audit('Profilbild geändert', 'Quelle: ' . $source . ' · Konto #' . $uid, 'info', $actor);
    return av_state($uid);
}

/** zurück auf den Geistling (immer erlaubt, zählt nicht zur Grenze) */
function av_reset(int $uid, ?array $actor = null): array {
    $old = av_state($uid);
    av_row_put($uid, 'default', '');
    if ($old['file'] !== '') av_files_delete($old['file']);
    av_log($uid, 'default');
    if ($old['file'] !== '') audit('Profilbild entfernt', 'zurück auf den Geistling · Konto #' . $uid, 'info', $actor);
    return av_state($uid);
}

/** Upload aus $_FILES + Zuschnitt (x, y, size in Pixeln des Originals) */
function av_upload(int $uid, array $file, array $crop = [], ?array $actor = null, string $source = 'upload'): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE) throw new AvError('Das Bild ist zu groß (höchstens 5 MB).');
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) throw new AvError('Upload fehlgeschlagen.');
    if ((int)($file['size'] ?? 0) > AV_MAX_BYTES || (int)@filesize($file['tmp_name']) > AV_MAX_BYTES) throw new AvError('Das Bild ist zu groß (höchstens 5 MB).');
    $bytes = (string)file_get_contents($file['tmp_name'], false, null, 0, AV_MAX_BYTES + 1);
    $c = isset($crop['size']) && (float)$crop['size'] > 0 ? ['x' => (float)($crop['x'] ?? 0), 'y' => (float)($crop['y'] ?? 0), 'size' => (float)$crop['size']] : null;
    return av_set_bytes($uid, $bytes, $source === 'fursona' ? 'fursona' : 'upload', $c, $actor);
}

// ---------------------------------------------------------------- Andere Quellen

/** Datei holen (nur https, feste Hosts, Größe begrenzt). Tests ersetzen das über $GLOBALS['__av_fetch']. */
function av_fetch(string $url, array $headers = []): string {
    if (isset($GLOBALS['__av_fetch']) && is_callable($GLOBALS['__av_fetch'])) return (string)($GLOBALS['__av_fetch'])($url, $headers);
    if (!preg_match('#^https://#', $url) || !function_exists('curl_init')) throw new AvError('Bild nicht erreichbar.');
    $buf = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf) { $buf .= $d; return strlen($buf) > AV_FETCH_MAX ? 0 : strlen($d); }]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code !== 200 || $buf === '' || strlen($buf) > AV_FETCH_MAX) throw new AvError('Bild nicht erreichbar oder zu groß.');
    return $buf;
}

/** Discord-Bild des verknüpften Kontos (users.discord_avatar, gesetzt beim Verknüpfen – inc/core/accounts.php) */
function av_discord_url(int $uid): string {
    try {
        $st = site_db()->prepare('SELECT discord_avatar FROM users WHERE id = ?');
        $st->execute([$uid]);
        $u = (string)$st->fetchColumn();
    } catch (Throwable $e) { return ''; }   // Spalte fehlt (Discord-Anmeldung nie benutzt)
    if (!preg_match('#^https://cdn\.discordapp\.com/avatars/(\d{15,22})/((?:a_)?[0-9a-f]{6,40})\.png(\?size=\d+)?$#', $u, $m)) return '';
    return 'https://cdn.discordapp.com/avatars/' . $m[1] . '/' . $m[2] . '.png?size=512';
}

/** VRChat-Bild, das die Webseite schon kennt (accounts.avatar aus der vorhandenen Verbindung) → [Adresse, Cookie-Kopf] oder null */
function av_vrchat_source(int $uid): ?array {
    try {
        require_once __DIR__ . '/vrchat.php';
        $a = vrc_account($uid);
    } catch (Throwable $e) { return null; }
    if (!vrc_session_ok($a)) return null;
    $img = (string)($a['avatar'] ?? '');
    if ($img === '' && is_array($a['me'] ?? null)) $img = vrc_user_image($a['me']);
    if (preg_match('#/file/(file_[0-9a-f\-]{36})/(\d+)#i', $img, $m)) {   // VRChat-Datei: derselbe angemeldete Abruf wie vrc_proxy_file()
        $jar = [];
        foreach ((array)($a['cookie_jar'] ?? []) as $k => $v) if ($v !== '') $jar[] = $k . '=' . $v;
        return [vrc_api_base() . '/file/' . $m[1] . '/' . $m[2] . '/file', $jar ? ['Cookie: ' . implode('; ', $jar), 'User-Agent: ' . vrc_user_agent()] : ['User-Agent: ' . vrc_user_agent()]];
    }
    if (preg_match('#^https://(assets\.vrchat\.com|[a-z0-9\-]+\.vrchat\.cloud|files\.vrchat\.cloud)/#i', $img)) return [$img, ['User-Agent: ' . vrc_user_agent()]];
    return null;
}

/** Welche anderen Quellen gibt es für dieses Konto? (für die Auswahl in me.php) */
function av_sources(int $uid): array {
    $out = ['discord' => av_discord_url($uid) !== '', 'vrchat' => av_vrchat_source($uid) !== null, 'fursona' => false];
    try { require_once __DIR__ . '/furhub.php'; $out['fursona'] = fh_avatar_url($uid) !== ''; } catch (Throwable $e) { /* Furry Hub nie benutzt */ }
    return $out;
}

/** Discord- oder VRChat-Bild übernehmen (serverseitig geholt, dann wie ein Upload geprüft und neu kodiert) */
function av_use_source(int $uid, string $src, ?array $actor = null): array {
    if ($src === 'discord') {
        $url = av_discord_url($uid);
        if ($url === '') throw new AvError('Kein Discord-Konto verknüpft (Mein Konto → Discord verbinden).');
        return av_set_bytes($uid, av_fetch($url), 'discord', null, $actor);
    }
    if ($src === 'vrchat') {
        $v = av_vrchat_source($uid);
        if (!$v) throw new AvError('Kein VRChat-Bild bekannt – verbinde dein VRChat-Konto im VRC Nexus.');
        return av_set_bytes($uid, av_fetch($v[0], $v[1]), 'vrchat', null, $actor);
    }
    throw new AvError('Unbekannte Quelle.');
}

// ---------------------------------------------------------------- Geistling (Standardbild, eigene Zeichnung mit GD)

/** Geistling in der Rollenfarbe als PNG/WebP-Bytes (4-fach gezeichnet und verkleinert = glatte Kanten), auf der Platte zwischengespeichert */
function av_geistling(string $color, int $px, string $fmt): string {
    $color = av_color_clean($color); $px = av_size($px); $fmt = $fmt === 'webp' && function_exists('imagewebp') ? 'webp' : 'png';
    $file = av_dir() . '/g_' . substr($color, 1) . '_' . $px . '.' . $fmt;
    if (is_file($file)) return (string)file_get_contents($file);
    $S = $px * 4;
    $im = imagecreatetruecolor($S, $S);
    [$r, $g, $b] = sscanf($color, '#%02x%02x%02x');
    $bg = imagecolorallocate($im, 11, 18, 27);                                  // --gn-surface
    imagefilledrectangle($im, 0, 0, $S, $S, $bg);
    $ring = imagecolorallocate($im, (int)($r * .35 + 11 * .65), (int)($g * .35 + 18 * .65), (int)($b * .35 + 27 * .65));
    imagefilledellipse($im, intdiv($S, 2), intdiv($S, 2), (int)($S * .96), (int)($S * .96), $ring);
    imagefilledellipse($im, intdiv($S, 2), intdiv($S, 2), (int)($S * .86), (int)($S * .86), $bg);
    $body = imagecolorallocate($im, $r, $g, $b);
    $cx = $S / 2; $top = $S * .22; $wd = $S * .46; $bot = $S * .78;
    imagefilledellipse($im, (int)$cx, (int)($top + $wd / 2), (int)$wd, (int)$wd, $body);                    // Kopf
    imagefilledrectangle($im, (int)($cx - $wd / 2), (int)($top + $wd / 2), (int)($cx + $wd / 2), (int)($bot - $S * .05), $body);
    $wave = $wd / 3;                                                                                        // Saum: drei Bögen
    for ($i = 0; $i < 3; $i++) imagefilledellipse($im, (int)($cx - $wd / 2 + $wave * ($i + .5)), (int)($bot - $S * .05), (int)$wave, (int)($S * .12), $body);
    $eye = imagecolorallocate($im, 4, 6, 9);
    imagefilledellipse($im, (int)($cx - $wd * .18), (int)($top + $wd * .48), (int)($S * .06), (int)($S * .085), $eye);
    imagefilledellipse($im, (int)($cx + $wd * .18), (int)($top + $wd * .48), (int)($S * .06), (int)($S * .085), $eye);
    $out = imagecreatetruecolor($px, $px);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $px, $px, $S, $S);
    imagedestroy($im);
    ob_start();
    $fmt === 'webp' ? imagewebp($out, null, 90) : imagepng($out, null, 7);
    $bytes = (string)ob_get_clean();
    imagedestroy($out);
    @file_put_contents($file . '.tmp', $bytes) && @rename($file . '.tmp', $file);
    return $bytes;
}

/** Bytes des aktuellen Bildes (für avatar.php und den Abgleich mit Mastodon) → [Bytes, MIME] */
function av_bytes(int $uid, int $px, string $fmt): array {
    $st = av_state($uid);
    $px = av_size($px); $fmt = $fmt === 'webp' ? 'webp' : 'png';
    if ($st['file'] !== '') {
        $f = av_dir() . '/' . $st['file'] . '_' . $px . '.' . $fmt;
        if (!is_file($f) && $fmt === 'webp') { $fmt = 'png'; $f = av_dir() . '/' . $st['file'] . '_' . $px . '.png'; }
        if (is_file($f)) return [(string)file_get_contents($f), 'image/' . $fmt];
    }
    $fmt = $fmt === 'webp' && function_exists('imagewebp') ? 'webp' : 'png';
    return [av_geistling($st['color'], $px, $fmt), 'image/' . $fmt];
}

/** avatar.php: Bild ausliefern (signierter Link; passende Version → ein Jahr zwischenspeichern) */
function av_serve(array $q, array $server): void {
    $uid = (int)($q['u'] ?? 0);
    if ($uid <= 0 || !hash_equals(av_sig($uid), (string)($q['k'] ?? ''))) { http_response_code(404); header('Cache-Control: no-store'); exit; }
    $px = av_size((int)($q['s'] ?? 128));
    $fmt = (string)($q['f'] ?? '');
    if (!in_array($fmt, ['png', 'webp'], true)) $fmt = stripos((string)($server['HTTP_ACCEPT'] ?? ''), 'image/webp') !== false ? 'webp' : 'png';
    $st = av_state($uid);
    [$bytes, $mime] = av_bytes($uid, $px, $fmt);
    $etag = '"' . $st['v'] . '-' . $px . '-' . substr($mime, 6) . '"';
    $current = (string)($q['v'] ?? '') === $st['v'];
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'");
    header('Cross-Origin-Resource-Policy: cross-origin');   // Mastodon, Panel und Apps laden das Bild von hier
    header('Vary: Accept');
    header('ETag: ' . $etag);
    header('Cache-Control: ' . ($current ? 'public, max-age=31536000, immutable' : 'public, max-age=60'));
    if (trim((string)($server['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($bytes));
    echo $bytes;
    exit;
}

// ---------------------------------------------------------------- Melden + Moderation

function av_can_moderate(?array $u = null): bool {
    $u = $u ?? current_user();
    $p = (array)($u['permissions'] ?? []);
    return $u !== null && in_array('avatars.moderate', $p, true);
}

/** Bild melden (angemeldet; eine offene Meldung je Person und Bild; nicht das eigene, nicht den Geistling) */
function av_report(int $target, array $reporter, string $reason, string $note = ''): string {
    av_schema();
    $rid = (int)($reporter['id'] ?? 0);
    if ($rid <= 0) throw new AvError('Bitte anmelden.');
    if ($rid === $target) throw new AvError('Das eigene Bild kannst du selbst ändern.');
    if (!isset(AV_REPORT_REASONS[$reason])) throw new AvError('Bitte einen Grund wählen.');
    $st = av_state($target);
    if ($st['file'] === '') throw new AvError('Dieses Konto zeigt das Standardbild – nichts zu melden.');
    $db = site_db();
    $q = $db->prepare("SELECT COUNT(*) FROM avatar_report WHERE user_id = ? AND reporter = ? AND file = ? AND status = 'open'");
    $q->execute([$target, $rid, $st['file']]);
    if ((int)$q->fetchColumn() > 0) return 'Schon gemeldet – danke, die Moderation schaut es sich an.';
    $q = $db->prepare('SELECT COUNT(*) FROM avatar_report WHERE reporter = ? AND created > ?');
    $q->execute([$rid, time() - 86400]);
    if ((int)$q->fetchColumn() >= 20) throw new AvError('Zu viele Meldungen heute – bitte morgen wieder.');
    $db->prepare('INSERT INTO avatar_report (user_id, reporter, file, reason, note, created) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$target, $rid, $st['file'], $reason, mb_substr(trim($note), 0, 300), time()]);
    audit('Profilbild gemeldet', 'Konto #' . $target . ' · ' . AV_REPORT_REASONS[$reason], 'warn', $reporter);
    return 'Danke für die Meldung – die Moderation schaut es sich an.';
}

/** offene Meldungen (je Bild zusammengefasst) für die Moderation */
function av_reports_open(int $limit = 100): array {
    av_schema();
    $st = site_db()->prepare("SELECT r.id, r.user_id, r.reporter, r.file, r.reason, r.note, r.created, u.username, u.display_name FROM avatar_report r LEFT JOIN users u ON u.id = r.user_id
        WHERE r.status = 'open' ORDER BY r.created DESC LIMIT " . max(1, min(500, $limit)));
    $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cur = av_state((int)$r['user_id'])['file'];
        if ($cur !== (string)$r['file']) { av_report_close((int)$r['id'], 'outdated', 0); continue; }   // Bild ist inzwischen ein anderes
        $k = (int)$r['user_id'];
        if (!isset($out[$k])) $out[$k] = ['user_id' => $k, 'name' => (string)(($r['display_name'] ?? '') !== '' ? $r['display_name'] : ($r['username'] ?? '#' . $k)), 'reports' => [], 'ids' => []];
        $out[$k]['reports'][] = ['reason' => AV_REPORT_REASONS[$r['reason']] ?? $r['reason'], 'note' => (string)$r['note'], 'created' => (int)$r['created']];
        $out[$k]['ids'][] = (int)$r['id'];
    }
    return array_values($out);
}
function av_report_close(int $id, string $status, int $by): void {
    site_db()->prepare('UPDATE avatar_report SET status = ?, handled_by = ?, handled_at = ? WHERE id = ?')->execute([$status, $by, time(), $id]);
}
function av_open_count(): int {
    try { av_schema(); return (int)site_db()->query("SELECT COUNT(DISTINCT user_id) FROM avatar_report WHERE status = 'open'")->fetchColumn(); } catch (Throwable $e) { return 0; }
}

/** Moderation: Bild entfernen (zurück auf den Geistling, Grund Pflicht, offene Meldungen zu diesem Bild erledigt) */
function av_mod_remove(int $target, array $mod, string $reason): string {
    if (!av_can_moderate($mod)) throw new AvError('Dafür fehlt das Recht „avatars.moderate“.');
    $reason = mb_substr(trim($reason), 0, 200);
    if ($reason === '') throw new AvError('Bitte einen Grund angeben (die Person sieht ihn).');
    $old = av_state($target);
    if ($old['file'] === '') throw new AvError('Das Konto zeigt schon das Standardbild.');
    av_row_put($target, 'default', '');
    site_db()->prepare('UPDATE user_avatar SET removed_at = ?, removed_by = ?, removed_reason = ? WHERE user_id = ?')->execute([time(), (int)$mod['id'], $reason, $target]);
    av_rows(true);
    av_files_delete($old['file']);
    site_db()->prepare("UPDATE avatar_report SET status = 'removed', handled_by = ?, handled_at = ? WHERE user_id = ? AND status = 'open'")->execute([(int)$mod['id'], time(), $target]);
    av_log($target, 'removed');
    audit('Profilbild entfernt (Moderation)', 'Konto #' . $target . ' · Grund: ' . $reason, 'warn', $mod);
    return 'Profilbild entfernt – das Konto zeigt jetzt den Geistling.';
}
/** Moderation: Meldungen ohne Folgen schließen */
function av_mod_dismiss(int $target, array $mod): string {
    if (!av_can_moderate($mod)) throw new AvError('Dafür fehlt das Recht „avatars.moderate“.');
    av_schema();
    $st = site_db()->prepare("UPDATE avatar_report SET status = 'dismissed', handled_by = ?, handled_at = ? WHERE user_id = ? AND status = 'open'");
    $st->execute([(int)$mod['id'], time(), $target]);
    audit('Profilbild-Meldungen abgewiesen', 'Konto #' . $target . ' · ' . $st->rowCount() . ' Meldung(en)', 'info', $mod);
    return 'Meldungen geschlossen – das Bild bleibt.';
}

/** Hinweis für die Person selbst (me.php), wenn die Moderation das Bild entfernt hat */
function av_removed_notice(int $uid): ?array {
    av_schema();
    $st = site_db()->prepare('SELECT source, file, removed_at, removed_reason FROM user_avatar WHERE user_id = ?');
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || (int)$r['removed_at'] <= 0 || (string)$r['file'] !== '') return null;
    return ['at' => (int)$r['removed_at'], 'reason' => (string)$r['removed_reason']];
}

// ---------------------------------------------------------------- Abgleich mit den Diensten (tools/avatar-sync.php, Root-Script)

/** alle aktiven Konten: sub (= Konto-Nummer, wie im OIDC-„sub“) → [v, Pfad] – nur Daten, die ohnehin im Link stecken */
function av_sync_list(): array {
    av_schema();
    $out = [];
    foreach (site_db()->query('SELECT id FROM users WHERE active = 1 ORDER BY id') as $r) {
        $uid = (int)$r['id'];
        $out[(string)$uid] = ['v' => av_state($uid)['v'], 'path' => '/' . user_avatar_url($uid, 128)];
    }
    return $out;
}

/** Daten für den Export „Meine Daten“ */
function av_export_user(int $uid): array {
    $st = av_state($uid);
    return ['source' => $st['source'], 'url' => user_avatar_url($uid, 512, true, 'png'), 'changes_24h' => av_changes_24h($uid)];
}
/** Konto gelöscht → Bild + Zeilen weg */
function av_delete_user(int $uid): void {
    try {
        $st = av_state($uid);
        if ($st['file'] !== '') av_files_delete($st['file']);
        site_db()->prepare('DELETE FROM user_avatar WHERE user_id = ?')->execute([$uid]);
        site_db()->prepare('DELETE FROM avatar_log WHERE user_id = ?')->execute([$uid]);
        site_db()->prepare('DELETE FROM avatar_report WHERE user_id = ? OR reporter = ?')->execute([$uid, $uid]);
        av_rows(true);
    } catch (Throwable $e) { error_log('av_delete_user: ' . $e->getMessage()); }
}
