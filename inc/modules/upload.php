<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 📤 GhostNode Upload – eigener Bild-/Datei-Host (Besitzerin 2026-12-09: „wie directupload.eu, auf einer Subdomain“).
 *
 *  • Hochladen nur angemeldet (upload.php), ausgeliefert NUR von https://up.<DOMAIN> – eigene Herkunft ohne die Cookies der Webseite,
 *    nginx liefert dort ausschließlich statische Dateien aus (kein PHP, kein Proxy; Block „gn-upload“ in server/module/62-upload.sh).
 *  • Erlaubt: PNG, JPEG, WebP, GIF (auch animiert) – sonst nichts (PDF bewusst nicht: Prüfung 2026-12-09; später ggf. mit qpdf neu).
 *    Erkannt an den ersten Bytes + Dekodieren, nie an Dateiname oder Browser-Angabe. Bilder werden mit GD NEU KODIERT (entfernt
 *    EXIF/GPS/Metadaten und angehängte Daten). GIFs werden vollständig neu erzeugt: jedes Einzelbild wird mit einem eigenen LZW-Dekoder
 *    ganz dekodiert (genau Breite × Höhe Farbindizes) und mit einem eigenen LZW-Kodierer neu kodiert; übernommen werden nur Paletten,
 *    Farbindizes, Position/Größe, Zeitsteuerung/Transparenz und die Wiederholung – keine Bytes, die die hochladende Person frei wählt
 *    (keine Kommentare, keine fremden Blöcke, keine Original-LZW-Daten, nichts nach dem Ende). So bleibt die Animation erhalten.
 *    SVG/HTML/alles andere: abgelehnt.
 *  • Ablage: UPL_DIR (Standard /var/lib/ghostnode-upload, außerhalb des Web-Ordners) – pub/ ist der Ordner, den nginx ausliefert:
 *      pub/f/<ab>/<id>.<ext>   Datei            → https://up.<DOMAIN>/<id>.<ext>
 *      pub/t/<ab>/<id>.<ext>   Vorschaubild     → https://up.<DOMAIN>/t/<id>.<ext>
 *      pub/v/<ab>/<id>.html    Ansichtsseite    → https://up.<DOMAIN>/v/<id>     (statisches HTML, hier erzeugt)
 *      pub/b/<ab>/<id>         Sperr-Marke      → 451 (Moderation)
 *      pub/g/<ab>/<id>         Weg-Marke        → 410 (gelöscht/abgelaufen; nach 90 Tagen 404)
 *    q/ (Quarantäne gesperrter Dateien, nie ausgeliefert). <ab> = die ersten zwei Zeichen der ID (Verteilung auf Unterordner).
 *    🗄 Später als Zusatzspeicher-Bereich: nur UPL_DIR (bzw. GN_UPLOAD_DIR) auf den Speicher zeigen lassen – sonst ändert sich nichts.
 *  • Grenzen: Dateigröße, Kontingent je Rolle; mehr nur mit genehmigtem „Mehr Speicher“-Antrag, Uploads je Tag, Bremse je Konto und IP (Admin → 📤 Upload).
 *  • Missbrauch/DSA: „Melden“ auf jeder Ansichtsseite (ohne Anmeldung, Honigtopf + Zeitprüfung, gebremst) → Warteschlange (Recht
 *    upload.moderate): sperren (451), freigeben, löschen (410), Konto vom Hochladen ausschließen. Ab N Meldungen automatisch gesperrt.
 *    Gespeichert: Konto-ID + Upload-IP als HMAC mit Server-Schlüssel (nach UPL_IP_DAYS Tagen gelöscht). Alles im Protokoll.
 *  • Nur jugendfrei (Hinweis beim Hochladen); Not-Aus (Panik) und Wartung sperren neue Uploads, vorhandene Dateien bleiben.
 *
 * Eigene Umsetzung für GhostNode Labs (Ansatz „Bilder neu kodieren statt filtern“ nach der OWASP File Upload Cheat Sheet; GIF-Aufbau nach
 * der GIF89a-Spezifikation von CompuServe, 1990). Tabellen in der Site-Datenbank, additiv beim ersten Gebrauch angelegt (SQLite + MySQL).
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over (Bremse je Minute)

if (!defined('UPL_DIR')) define('UPL_DIR', (string)(getenv('GN_UPLOAD_DIR') ?: '/var/lib/ghostnode-upload'));
const UPL_SCHEMA = '2';
const UPL_ID_LEN = 12;                       // Base62 → 62^12 ≈ 3·10^21 Möglichkeiten
const UPL_TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif'];
const UPL_TYPE_NAMES = ['png' => 'PNG', 'jpg' => 'JPEG', 'webp' => 'WebP', 'gif' => 'GIF'];
const UPL_EXPIRY = ['1d' => [86400, '1 Tag'], '7d' => [604800, '7 Tage'], '30d' => [2592000, '30 Tage'], 'never' => [0, 'nie']];
const UPL_MAX_SIDE = 10000;                  // Kantenlänge laut Kopfdaten (vor dem Dekodieren)
const UPL_MAX_PIXELS = 24000000;             // Pixel je Bild – Schutz vor Dekompressionsbomben (GD braucht ~4 Byte je Pixel)
const UPL_GIF_MAX_FRAMES = 300;
const UPL_GIF_MAX_TOTAL = 40000000;          // Summe Breite × Höhe aller Einzelbilder (eigener LZW-Dekoder/-Kodierer in PHP: ~0,1 s je Megapixel)
const UPL_DECODE_SLOTS = 3;                  // gleichzeitige Dekodierungen je Server (Speicher/CPU)
const UPL_AUTO_REVIEWED_FACTOR = 2;          // nach einer Moderations-Freigabe: doppelte Schwelle, nur angemeldete Meldende
const UPL_THUMB = 320;                       // Vorschaubild: längste Seite
const UPL_IP_DAYS = 30;                      // Upload-/Melde-IP (als HMAC) so lange aufheben
const UPL_GONE_DAYS = 90;                    // gelöschte Einträge (410) so lange, danach 404
const UPL_REPORT_REASONS = ['illegal' => 'rechtswidriger Inhalt', 'nsfw' => 'nicht jugendfrei / 18+', 'copyright' => 'Urheberrecht verletzt', 'privacy' => 'persönliche Daten / Bild einer Person ohne Zustimmung',
    'hate' => 'Hass, Gewalt, Belästigung', 'spam' => 'Spam / Schadsoftware', 'other' => 'Sonstiges'];
const UPL_DEFAULTS = ['upl_paused' => '0', 'upl_max_mb' => '10', 'upl_quota_mb' => '500', 'upl_day_limit' => '100', 'upl_auto_block' => '3', 'upl_quota_roles' => '{}',
    'upl_auto_hour' => '10', 'upl_min_free_mb' => '2048', 'upl_total_gb' => '50'];
const UPL_QUARANTINE_DAYS = 30;              // gesperrte Dateien nach Ablauf/Kontolöschung noch so lange in der Quarantäne (Beweis), dann gelöscht
const UPL_QUOTA_SUPPORTER_MB = 2048;         // Standard-Kontingent bei genehmigtem „Mehr Speicher“ (Einstellung gsa_upload_mb; der frühere Supporter-Wert) – die Rolle „Supporter“ gibt nichts mehr
const UPL_QUOTA_ADMIN_MB = 10240;            // Standard für Systemrollen

class UplError extends RuntimeException {
    public int $http;
    public function __construct(string $m, int $http = 400) { parent::__construct($m); $this->http = $http; }
}

// ---------------------------------------------------------------- Schema

function upl_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('upl_schema', '0') === UPL_SCHEMA && in_array('upload_files', db_tables($db), true)) return;
    // Migration 1 (additiv, idempotent)
    $db->exec("CREATE TABLE IF NOT EXISTS upload_files (
        id         TEXT PRIMARY KEY,
        user_id    INTEGER NOT NULL DEFAULT 0,
        ext        TEXT NOT NULL DEFAULT '',
        mime       TEXT NOT NULL DEFAULT '',
        size       INTEGER NOT NULL DEFAULT 0,
        width      INTEGER NOT NULL DEFAULT 0,
        height     INTEGER NOT NULL DEFAULT 0,
        frames     INTEGER NOT NULL DEFAULT 1,
        thumb_ext  TEXT NOT NULL DEFAULT '',
        thumb_size INTEGER NOT NULL DEFAULT 0,
        orig_name  TEXT NOT NULL DEFAULT '',
        del_hash   TEXT NOT NULL DEFAULT '',
        ip_hash    TEXT NOT NULL DEFAULT '',
        created    INTEGER NOT NULL DEFAULT 0,
        expires    INTEGER NOT NULL DEFAULT 0,
        status     TEXT NOT NULL DEFAULT 'active',
        mod_by     INTEGER NOT NULL DEFAULT 0,
        mod_at     INTEGER NOT NULL DEFAULT 0,
        mod_reason TEXT NOT NULL DEFAULT ''
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_upload_files_user ON upload_files (user_id, status)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_upload_files_exp ON upload_files (status, expires)');
    $db->exec("CREATE TABLE IF NOT EXISTS upload_reports (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        file_id    TEXT NOT NULL DEFAULT '',
        reason     TEXT NOT NULL DEFAULT 'other',
        note       TEXT NOT NULL DEFAULT '',
        contact    TEXT NOT NULL DEFAULT '',
        user_id    INTEGER NOT NULL DEFAULT 0,
        ip_hash    TEXT NOT NULL DEFAULT '',
        created    INTEGER NOT NULL DEFAULT 0,
        status     TEXT NOT NULL DEFAULT 'open',
        handled_by INTEGER NOT NULL DEFAULT 0,
        handled_at INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_upload_reports_st ON upload_reports (status, created)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_upload_reports_file ON upload_reports (file_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS upload_bans (
        user_id INTEGER PRIMARY KEY,
        reason  TEXT NOT NULL DEFAULT '',
        by_id   INTEGER NOT NULL DEFAULT 0,
        created INTEGER NOT NULL DEFAULT 0
    )");
    // Migration 2 (Prüfung 2026-12-09): „von der Moderation geprüft“ (Auto-Sperre danach nur noch durch angemeldete Meldende)
    if (!in_array('reviewed', db_columns($db, 'upload_files'), true)) $db->exec('ALTER TABLE upload_files ADD COLUMN reviewed INTEGER NOT NULL DEFAULT 0');
    set_setting('upl_schema', UPL_SCHEMA);
}
function upl_db(): PDO { upl_schema(); return site_db(); }

// ---------------------------------------------------------------- Einstellungen, Herkunft, Ordner

function upl_set(string $k): string { return setting($k, UPL_DEFAULTS[$k] ?? ''); }
function upl_settings(): array {
    $s = [];
    foreach (UPL_DEFAULTS as $k => $d) $s[substr($k, 4)] = setting($k, $d);
    $roles = json_decode($s['quota_roles'], true);
    return ['paused' => $s['paused'] === '1', 'max_mb' => max(1, min(100, (int)$s['max_mb'])), 'quota_mb' => max(0, min(1048576, (int)$s['quota_mb'])),
        'day_limit' => max(1, min(10000, (int)$s['day_limit'])), 'auto_block' => max(0, min(50, (int)$s['auto_block'])), 'quota_roles' => is_array($roles) ? $roles : [],
        'auto_hour' => max(0, min(1000, (int)$s['auto_hour'])), 'min_free_mb' => max(0, min(1048576, (int)$s['min_free_mb'])), 'total_gb' => max(0, min(100000, (int)$s['total_gb']))];
}
/** Einstellungen speichern (Admin, Recht system.manage) – nur bekannte Werte, begrenzt */
function upl_settings_save(array $in, array $actor): string {
    $int = fn(string $k, int $lo, int $hi, int $d) => (string)max($lo, min($hi, (int)($in[$k] ?? $d)));
    set_setting('upl_paused', !empty($in['paused']) ? '1' : '0');
    set_setting('upl_max_mb', $int('max_mb', 1, 100, 10));
    set_setting('upl_quota_mb', $int('quota_mb', 0, 1048576, 500));
    set_setting('upl_day_limit', $int('day_limit', 1, 10000, 100));
    set_setting('upl_auto_block', $int('auto_block', 0, 50, 3));
    set_setting('upl_auto_hour', $int('auto_hour', 0, 1000, 10));
    set_setting('upl_min_free_mb', $int('min_free_mb', 0, 1048576, 2048));
    set_setting('upl_total_gb', $int('total_gb', 0, 100000, 50));
    $roles = [];
    foreach ((array)($in['role_quota'] ?? []) as $rid => $mb) {
        if (!ctype_digit((string)$rid) || trim((string)$mb) === '') continue;
        $roles[(string)(int)$rid] = max(0, min(1048576, (int)$mb));
    }
    set_setting('upl_quota_roles', json_encode($roles, JSON_FORCE_OBJECT));
    $s = upl_settings();
    audit('Upload: Einstellungen geändert', 'Pause ' . ($s['paused'] ? 'an' : 'aus') . ' · ' . $s['max_mb'] . ' MB je Datei · ' . $s['quota_mb'] . ' MB je Konto · '
        . $s['day_limit'] . '/Tag · automatisch sperren ab ' . $s['auto_block'] . ' Meldungen, höchstens ' . $s['auto_hour'] . '/Std. · frei mindestens ' . $s['min_free_mb'] . ' MB · gesamt höchstens '
        . $s['total_gb'] . ' GB · Rollen ' . json_encode($roles), 'info', $actor);
    return 'Upload-Einstellungen gespeichert.';
}

/** Einrichtung durch das Root-Script: UPL_DIR/upload.conf (host=up.<domain>, site=https://<domain>) – ohne Datei ist der Dienst aus */
function upl_conf(bool $reset = false): array {
    static $c = null;
    if ($reset) $c = null;
    if ($c !== null) return $c;
    $c = ['host' => '', 'site' => ''];
    $raw = @file_get_contents(UPL_DIR . '/upload.conf', false, null, 0, 4096);
    if (!is_string($raw)) return $c;
    foreach (preg_split('/\R/', $raw) ?: [] as $l) {
        if (preg_match('/^host=([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+)$/', trim($l), $m)) $c['host'] = $m[1];
        if (preg_match('#^site=(https://[a-z0-9.-]+(:\d{1,5})?)/?$#', trim($l), $m)) $c['site'] = $m[1];
    }
    return $c;
}
function upl_configured(): bool { return upl_conf()['host'] !== ''; }
function upl_base(): string { return 'https://' . upl_conf()['host']; }
/** Adresse der Webseite (für Links auf den Ansichtsseiten: Melden, Kontakt, Datenschutz) */
function upl_site(): string {
    $s = upl_conf()['site'];
    if ($s !== '') return $s;
    if (function_exists('acc_base_url')) return rtrim(acc_base_url(), '/');
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return 'https://' . $host;
}

function upl_valid_id(string $id): bool { return (bool)preg_match('/^[0-9A-Za-z]{' . UPL_ID_LEN . '}$/', $id); }
function upl_shard(string $id): string { return substr($id, 0, 2); }
/** Pfad im ausgelieferten Ordner: Art f|t|v|b|g */
function upl_path(string $kind, string $id, string $ext = ''): string {
    $base = UPL_DIR . '/pub/' . $kind . '/' . upl_shard($id) . '/' . $id;
    return $kind === 'v' ? $base . '.html' : ($ext !== '' ? $base . '.' . $ext : $base);
}
function upl_mkdir(string $d, int $mode = 0755): void {
    if (!is_dir($d) && !@mkdir($d, $mode, true) && !is_dir($d)) throw new UplError('Speicherordner fehlt oder ist nicht beschreibbar.', 503);
    @chmod($d, $mode);
}
/** Datei atomar schreiben (Temp + rename) mit festen Rechten */
function upl_write(string $path, string $bytes, int $mode = 0644): void {
    upl_mkdir(dirname($path), str_contains($path, '/q/') ? 0700 : 0755);
    $tmp = dirname($path) . '/.tmp-' . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, $bytes, LOCK_EX) !== strlen($bytes)) { @unlink($tmp); throw new UplError('Datei konnte nicht gespeichert werden.', 503); }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $path)) { @unlink($tmp); throw new UplError('Datei konnte nicht gespeichert werden.', 503); }
}
/** statische Teile der Ansichtsseiten (Stil, Fehlerseiten) – legt das Root-Script an; hier nur, falls sie fehlen (Test, eigener Server) */
function upl_assets_ensure(): void {
    $dst = UPL_DIR . '/pub/assets';
    $src = APP_ROOT . '/server/upload-web';
    if (is_file($dst . '/up.css') || !is_dir($src)) return;
    try { upl_mkdir($dst); } catch (UplError $e) { return; }
    foreach (['up.css', '404.html', '410.html', '451.html'] as $f) {
        $b = (string)@file_get_contents($src . '/' . $f);
        if ($b === '') continue;
        if (str_ends_with($f, '.html')) $b = str_replace('@SITE@', htmlspecialchars(upl_site(), ENT_QUOTES), $b);
        @file_put_contents($dst . '/' . $f, $b); @chmod($dst . '/' . $f, 0644);
    }
}

// ---------------------------------------------------------------- Hilfen

function upl_rand62(int $n): string {
    $abc = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    $s = '';
    while (strlen($s) < $n) foreach (str_split(random_bytes($n * 2)) as $c) { $v = ord($c); if ($v < 248) { $s .= $abc[$v % 62]; if (strlen($s) === $n) break; } }   // 248 = 4·62: ohne Verzerrung
    return $s;
}
/** IP als HMAC mit Server-Schlüssel (nicht umkehrbar, gleich für dieselbe IP → Missbrauch zuordenbar) */
function upl_ip_hash(string $ip): string {
    if ($ip === '') return '';
    // IPv6: ein Anschluss bekommt meist ein ganzes /64 → zusammenfassen (sonst umgeht jede neue Adresse Bremse und Auto-Sperre)
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && ($bin = @inet_pton($ip)) !== false && strlen($bin) === 16) $ip = bin2hex(substr($bin, 0, 8)) . '::/64';
    return substr(hash_hmac('sha256', 'upload-ip-v1|' . $ip, crypto_key('upload')), 0, 32);
}
/**
 * Protokoll-Eintrag OHNE Klar-IP (Hochladen, Melden, Löschen durch Personen): datenschutz.php nennt für diese Vorgänge nur die
 * IP-Prüfsumme. Die Moderation schreibt weiter normal (mit ihrer eigenen IP).
 */
function upl_audit(string $action, string $detail, string $level = 'info', ?array $user = null): void {
    $had = array_key_exists('REMOTE_ADDR', $_SERVER); $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $_SERVER['REMOTE_ADDR'] = '';
    try { audit($action, $detail, $level, $user); }
    finally { if ($had) $_SERVER['REMOTE_ADDR'] = $ip; else unset($_SERVER['REMOTE_ADDR']); }
}
/** Speichergrenze von PHP mindestens $mb MB (nie verkleinern; -1 = unbegrenzt bleibt) */
function upl_memory(int $mb): void {
    $v = trim((string)ini_get('memory_limit'));
    if ($v === '' || $v === '-1') return;
    $n = (int)$v; $u = strtolower(substr($v, -1));
    $bytes = $u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n));
    if ($bytes < $mb * 1048576) @ini_set('memory_limit', $mb . 'M');
}
function upl_human(int $b): string { return $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : ($b >= 1024 ? number_format($b / 1024, 0, ',', '.') . ' KB' : $b . ' B'); }
function upl_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }   // Not-Aus der Webseite (wie uf_panic/nx_panic_on)
function upl_maintenance(): bool { return setting('maintenance', '0') === '1' && maintenance_window_active(); }
function upl_can_moderate(?array $u): bool { return $u && in_array('upload.moderate', (array)($u['permissions'] ?? []), true); }

/** Warum darf $u gerade nicht hochladen? '' = darf */
function upl_block_reason(?array $u): string {
    if (!$u) return 'Zum Hochladen bitte anmelden.';
    if (!upl_configured()) return 'Der Upload-Dienst ist auf diesem Server noch nicht eingerichtet (Subdomain up.<Domain>, ghostnode update).';
    if (upl_panic()) return 'Not-Aus ist an – neue Uploads sind gesperrt. Vorhandene Dateien bleiben erreichbar.';
    if (upl_maintenance()) return 'Wartung – neue Uploads sind gerade gesperrt.';
    if (upl_settings()['paused']) return 'Uploads sind gerade pausiert.';
    $st = upl_db()->prepare('SELECT reason FROM upload_bans WHERE user_id = ?');
    $st->execute([(int)$u['id']]);
    $r = $st->fetchColumn();
    if ($r !== false) return 'Dein Konto ist vom Hochladen ausgeschlossen' . ((string)$r !== '' ? ' (' . $r . ')' : '') . '. Einspruch über die Moderation.';
    return '';
}

// ---------------------------------------------------------------- Kontingent

/**
 * Kontingent in Byte: das größte aus Standard, den Werten der eigenen Rollen (Systemrolle hat einen höheren Standard; eine ausdrücklich je Rolle
 * eingestellte Zahl zählt) und – bei genehmigtem Antrag „Mehr Speicher“ (inc/modules/gsantrag.php) – dem Mehr-Speicher-Wert.
 * Die Rolle „Supporter“ (Dank-Abzeichen für freiwillige Beiträge) gibt kein Kontingent mehr, auch nicht über eine je Rolle gesetzte Zahl.
 */
function upl_quota(int $uid): int {
    $s = upl_settings();
    $mb = $s['quota_mb'];
    try {
        require_once __DIR__ . '/../core/roles.php';
        foreach (roles_user_rows($uid) as $r) {
            if ((string)($r['slug'] ?? '') === 'supporter') continue;   // nur Dank-Abzeichen
            $rid = (string)(int)$r['id'];
            if (isset($s['quota_roles'][$rid])) $cand = (int)$s['quota_roles'][$rid];
            elseif ((int)$r['is_system']) $cand = UPL_QUOTA_ADMIN_MB;
            else continue;
            $mb = max($mb, $cand);
        }
    } catch (Throwable $e) { /* ohne Rollen-Tabellen: Standard */ }
    try { require_once __DIR__ . '/gsantrag.php'; if (gsa_active($uid, 'speicher')) $mb = max($mb, gsa_upload_mb()); } catch (Throwable $e) { /* ohne Antrags-Tabelle: Standard */ }
    return $mb * 1048576;
}
function upl_used(int $uid): int {
    $st = upl_db()->prepare("SELECT COALESCE(SUM(size + thumb_size), 0) FROM upload_files WHERE user_id = ? AND status IN ('active', 'blocked')");
    $st->execute([$uid]);
    return (int)$st->fetchColumn();
}
function upl_count_24h(int $uid, ?int $now = null): int {
    $st = upl_db()->prepare('SELECT COUNT(*) FROM upload_files WHERE user_id = ? AND created > ?');
    $st->execute([$uid, ($now ?? time()) - 86400]);
    return (int)$st->fetchColumn();
}

// ---------------------------------------------------------------- Prüfen + neu kodieren

/** Art an den ersten Bytes (nie Name/Browser-Angabe) → png|jpg|gif|webp|'' */
function upl_sniff(string $b): string {
    if (strncmp($b, "\x89PNG\r\n\x1a\n", 8) === 0) return 'png';
    if (strncmp($b, "\xFF\xD8\xFF", 3) === 0) return 'jpg';
    if (strncmp($b, 'GIF87a', 6) === 0 || strncmp($b, 'GIF89a', 6) === 0) return 'gif';
    if (strlen($b) >= 16 && substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WEBP') return 'webp';
    return '';
}

/** Ausrichtung aus dem EXIF-Block einer JPEG-Datei (1–8, 1 = normal) – eigener kleiner Leser, damit gedrehte Handy-Fotos richtig stehen */
function upl_jpeg_orientation(string $b): int {
    $n = strlen($b); $p = 2;
    while ($p + 4 <= $n && $b[$p] === "\xFF") {
        $mk = ord($b[$p + 1]); $len = (ord($b[$p + 2]) << 8) | ord($b[$p + 3]);
        if ($mk === 0xDA || $len < 2) break;
        if ($mk === 0xE1 && substr($b, $p + 4, 6) === "Exif\0\0") {
            $t = substr($b, $p + 10, $len - 8);
            if (strlen($t) < 8) return 1;
            $le = substr($t, 0, 2) === 'II';
            $u16 = fn(int $o) => strlen($t) >= $o + 2 ? ($le ? unpack('v', substr($t, $o, 2))[1] : unpack('n', substr($t, $o, 2))[1]) : 0;
            $u32 = fn(int $o) => strlen($t) >= $o + 4 ? ($le ? unpack('V', substr($t, $o, 4))[1] : unpack('N', substr($t, $o, 4))[1]) : 0;
            $ifd = $u32(4); $cnt = $u16($ifd);
            for ($i = 0; $i < min($cnt, 200); $i++) {
                $e = $ifd + 2 + $i * 12;
                if ($u16($e) === 0x0112) { $v = $u16($e + 8); return $v >= 1 && $v <= 8 ? $v : 1; }
            }
            return 1;
        }
        $p += 2 + $len;
    }
    return 1;
}
function upl_orient(GdImage $im, int $o): GdImage {
    if ($o <= 1) return $im;
    if (in_array($o, [2, 4, 5, 7], true)) imageflip($im, $o === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
    $deg = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$o] ?? 0;   // imagerotate dreht gegen den Uhrzeigersinn (5/7: erst gespiegelt)
    if ($deg) { $r = imagerotate($im, $deg, 0); if ($r) { imagedestroy($im); $im = $r; } }
    return $im;
}

/**
 * LZW-Daten eines GIF-Einzelbildes vollständig dekodieren (eigene Umsetzung nach GIF89a, Anhang F) → genau $count Farbindizes (je ein Byte).
 * Streng: unbekannte Codes, zu wenige oder zu viele Bildpunkte und Daten nach dem Ende (außer Füll-Nullen) werden abgelehnt.
 */
function upl_lzw_decode(string $d, int $min, int $count): string {
    $clear = 1 << $min; $eoi = $clear + 1;
    $size = $min + 1; $mask = (1 << $size) - 1; $next = $eoi + 1;
    $tab = []; for ($i = 0; $i < $clear; $i++) $tab[$i] = chr($i);
    $out = ''; $len = 0; $prev = -1; $bit = 0; $nbits = strlen($d) * 8; $eoiSeen = false;
    $d .= "\0\0\0";
    while ($bit + $size <= $nbits) {
        $byte = $bit >> 3;
        $code = ((ord($d[$byte]) | (ord($d[$byte + 1]) << 8) | (ord($d[$byte + 2]) << 16)) >> ($bit & 7)) & $mask;
        $bit += $size;
        if ($code === $clear) { $size = $min + 1; $mask = (1 << $size) - 1; $next = $eoi + 1; $tab = array_slice($tab, 0, $clear); $prev = -1; continue; }
        if ($code === $eoi) { $eoiSeen = true; break; }
        if ($len >= $count) throw new UplError('Die GIF-Datei enthält mehr Bilddaten als Bildpunkte.');
        if ($prev < 0) {
            if ($code >= $clear) throw new UplError('Die GIF-Datei ist beschädigt (Bilddaten).');
            $entry = $tab[$code];
        } elseif ($code < $next && isset($tab[$code])) {
            $entry = $tab[$code];
            if ($next < 4096) $tab[$next++] = $tab[$prev] . $entry[0];
        } elseif ($code === $next && $next < 4096) {
            $entry = $tab[$prev] . $tab[$prev][0];
            $tab[$next++] = $entry;
        } else throw new UplError('Die GIF-Datei ist beschädigt (Bilddaten).');
        $out .= $entry; $len += strlen($entry);
        $prev = $code;
        if ($next >= (1 << $size) && $size < 12) { $size++; $mask = (1 << $size) - 1; }
    }
    if ($len !== $count) throw new UplError('Die GIF-Datei ist beschädigt (falsche Zahl an Bildpunkten).');
    $rest = substr($d, intdiv($bit + 7, 8), max(0, $nbits / 8 - intdiv($bit + 7, 8)));
    if (!$eoiSeen && $nbits - $bit >= $size) throw new UplError('Die GIF-Datei ist beschädigt (Daten nach dem Bild).');
    if (strlen($rest) > 2 || trim($rest, "\0") !== '') throw new UplError('Die GIF-Datei enthält Daten nach dem Bild.');
    return $out;
}

/** Farbindizes mit eigenem LZW-Kodierer neu kodieren → Datenblöcke (je ≤ 255 Byte, mit 0-Block am Ende) */
function upl_lzw_encode(string $px, int $min): string {
    $clear = 1 << $min; $eoi = $clear + 1;
    $size = $min + 1; $next = $eoi + 1; $dict = [];
    $out = ''; $acc = 0; $nb = 0;
    $emit = function (int $code) use (&$out, &$acc, &$nb, &$size) {
        $acc |= $code << $nb; $nb += $size;
        while ($nb >= 8) { $out .= chr($acc & 0xFF); $acc >>= 8; $nb -= 8; }
    };
    $emit($clear);
    $n = strlen($px);
    if ($n === 0) { $emit($eoi); }
    else {
        $w = ord($px[0]);
        for ($i = 1; $i < $n; $i++) {
            $c = ord($px[$i]);
            $k = ($w << 8) | $c;
            if (isset($dict[$k])) { $w = $dict[$k]; continue; }
            $emit($w);
            if ($next < 4096) {
                $dict[$k] = $next++;
                if ($next - 1 >= (1 << $size) && $size < 12) $size++;   // der Dekoder liest ab hier mit einem Bit mehr
            } else {
                $emit($clear); $dict = []; $next = $eoi + 1; $size = $min + 1;
            }
            $w = $c;
        }
        $emit($w);
        $emit($eoi);
    }
    if ($nb > 0) $out .= chr($acc & 0xFF);
    $blocks = '';
    foreach (str_split($out, 255) as $part) if ($part !== '') $blocks .= chr(strlen($part)) . $part;
    return $blocks . "\0";
}

/**
 * GIF prüfen und vollständig neu erzeugen (Animation bleibt). Übernommen werden nur: Bildschirmgröße, Paletten, je Einzelbild Position,
 * Größe, Zeilensprung-Kennung, Farbindizes (dekodiert + neu kodiert), Zeitsteuerung/Entsorgung/Transparenz und die Wiederholungszahl.
 * Einzelbilder müssen im logischen Bildschirm liegen; Summe der Einzelbild-Pixel ≤ UPL_GIF_MAX_TOTAL. → [Bytes, Breite, Höhe, Bilder]
 */
function upl_gif_clean(string $b): array {
    $n = strlen($b); $p = 0;
    $need = function (int $k) use (&$p, $n) { if ($p + $k > $n) throw new UplError('Die GIF-Datei ist unvollständig oder beschädigt.'); };
    $need(13);
    $w = unpack('v', substr($b, 6, 2))[1]; $h = unpack('v', substr($b, 8, 2))[1]; $pk = ord($b[10]);
    if ($w < 1 || $h < 1 || $w > UPL_MAX_SIDE || $h > UPL_MAX_SIDE || $w * $h > UPL_MAX_PIXELS) throw new UplError('Das Bild hat zu viele Pixel (höchstens ' . UPL_MAX_SIDE . ' px Kantenlänge, ' . (UPL_MAX_PIXELS / 1000000) . ' Megapixel).', 413);
    $p = 13;
    $out = 'GIF89a' . pack('vv', $w, $h) . chr($pk) . chr(ord($b[11])) . "\0";   // Hintergrund-Index bleibt, Seitenverhältnis 0
    if ($pk & 0x80) { $k = 3 * (1 << (($pk & 7) + 1)); $need($k); $out .= substr($b, $p, $k); $p += $k; }
    $subs = function () use ($b, &$p, $need): string {   // Datenblöcke bis zum 0-Block → nur die Nutzdaten
        $s = '';
        while (true) { $need(1); $l = ord($b[$p]); $need(1 + $l); $s .= substr($b, $p + 1, $l); $p += 1 + $l; if ($l === 0) return $s; if (strlen($s) > 64 * 1048576) throw new UplError('Die GIF-Datei ist zu groß.'); }
    };
    $frames = 0; $total = 0; $loop = ''; $gce = ''; $body = ''; $end = false;
    while ($p < $n) {
        $c = ord($b[$p]);
        if ($c === 0x3B) { $end = true; break; }
        if ($c === 0x21) {
            $need(2); $label = ord($b[$p + 1]); $p += 2;
            $data = $subs();
            if ($label === 0xF9) {
                if (strlen($data) !== 4) throw new UplError('Die GIF-Datei ist beschädigt (Bildsteuerung).');
                $gce = "\x21\xF9\x04" . chr(ord($data[0]) & 0x1F) . substr($data, 1, 3) . "\0";   // Entsorgung, Eingabe, Transparenz, Dauer, Index
            } elseif ($label === 0xFF && $loop === '' && strlen($data) >= 14 && in_array(substr($data, 0, 11), ['NETSCAPE2.0', 'ANIMEXTS1.0'], true) && ord($data[11]) === 1) {
                $loop = "\x21\xFF\x0BNETSCAPE2.0\x03\x01" . pack('v', unpack('v', substr($data, 12, 2))[1]) . "\0";
            }
            continue;   // 0xFE Kommentar, 0x01 Text, fremde Anwendungs-Blöcke: weg
        }
        if ($c === 0x2C) {
            $need(10);
            $d = unpack('vl/vt/vw/vh', substr($b, $p + 1, 8)); $fl = $d['l']; $ft = $d['t']; $fw = $d['w']; $fh = $d['h'];
            $fpk = ord($b[$p + 9]);
            if ($fw < 1 || $fh < 1 || $fl + $fw > $w || $ft + $fh > $h) throw new UplError('Die GIF-Datei ist beschädigt (Einzelbild liegt außerhalb des Bildes).');
            $p += 10;
            $lct = '';
            if ($fpk & 0x80) { $k = 3 * (1 << (($fpk & 7) + 1)); $need($k); $lct = substr($b, $p, $k); $p += $k; }
            elseif (!($pk & 0x80)) throw new UplError('Die GIF-Datei hat keine Farbtabelle.');
            $need(1); $lzw = ord($b[$p]); $p++;
            if ($lzw < 2 || $lzw > 8) throw new UplError('Die GIF-Datei ist beschädigt (Bilddaten).');
            $frames++; $total += $fw * $fh;
            if ($frames > UPL_GIF_MAX_FRAMES || $total > UPL_GIF_MAX_TOTAL) throw new UplError('Die Animation ist zu groß (höchstens ' . UPL_GIF_MAX_FRAMES . ' Bilder und ' . (UPL_GIF_MAX_TOTAL / 1000000) . ' Megapixel zusammen).', 413);
            $px = upl_lzw_decode($subs(), $lzw, $fw * $fh);
            $body .= $gce . "\x2C" . pack('vvvv', $fl, $ft, $fw, $fh) . chr($fpk & 0xC7) . $lct . chr($lzw) . upl_lzw_encode($px, $lzw);
            $gce = '';
            continue;
        }
        throw new UplError('Die GIF-Datei ist beschädigt (unbekannter Block).');
    }
    if (!$end || $frames < 1) throw new UplError('Die GIF-Datei ist unvollständig oder beschädigt.');
    return [$out . ($frames > 1 ? $loop : '') . $body . "\x3B", $w, $h, $frames];
}

/** Gleichzeitige Dekodierungen begrenzen (UPL_DECODE_SLOTS Sperr-Dateien, bis zu 10 s warten) → Sperre; freigeben mit upl_slot_release() */
function upl_slot_take() {
    $dir = DATA_DIR . '/cache';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $tries = (int)($GLOBALS['__upl_slot_tries'] ?? 100);   // Tests: kürzer
    for ($t = 0; $t < $tries; $t++) {
        for ($i = 0; $i < UPL_DECODE_SLOTS; $i++) {
            $h = @fopen($dir . '/upl-slot-' . $i . '.lock', 'c');
            if ($h && flock($h, LOCK_EX | LOCK_NB)) return $h;
            if ($h) fclose($h);
        }
        usleep(100000);
    }
    throw new UplError('Der Upload-Dienst ist gerade ausgelastet – bitte gleich noch einmal versuchen.', 503);
}
function upl_slot_release($h): void { if (is_resource($h)) { flock($h, LOCK_UN); fclose($h); } }

/**
 * Datei prüfen und sicher neu erzeugen → ['bytes', 'ext', 'mime', 'w', 'h', 'frames', 'thumb' => [bytes, ext] | null]
 * Wirft UplError mit deutschem Text.
 */
function upl_process(string $bytes): array {
    $n = strlen($bytes);
    if ($n === 0) throw new UplError('Leere Datei.');
    $head = ltrim(substr($bytes, 0, 1024));
    $kind = upl_sniff($bytes);
    if ($kind === '') {
        if (preg_match('/^(<\?xml|<svg|<!doctype|<html|<script|<\?php)/i', $head) || stripos($head, '<svg') !== false) throw new UplError('SVG, HTML und andere Text-Formate werden nicht angenommen – bitte PNG, JPEG, WebP oder GIF.', 415);
        throw new UplError('Dateityp nicht erlaubt – nur PNG, JPEG, WebP oder GIF.', 415);
    }
    if (!function_exists('imagecreatefromstring')) throw new UplError('Bildbearbeitung (GD) fehlt auf dem Server.', 503);
    $info = @getimagesizefromstring($bytes);
    $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if (!$info || ($types[$info[2]] ?? '') !== $kind) throw new UplError('Die Datei passt nicht zu ihrem Bildformat (beschädigt oder getarnt).', 415);
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < 1 || $h < 1 || $w > UPL_MAX_SIDE || $h > UPL_MAX_SIDE || $w * $h > UPL_MAX_PIXELS) throw new UplError('Das Bild hat zu viele Pixel (höchstens ' . UPL_MAX_SIDE . ' px Kantenlänge, ' . (UPL_MAX_PIXELS / 1000000) . ' Megapixel).', 413);
    if ($kind === 'webp' && strlen($bytes) >= 21 && substr($bytes, 12, 4) === 'VP8X' && (ord($bytes[20]) & 0x02)) throw new UplError('Animierte WebP-Dateien gehen nicht – bitte als GIF hochladen.', 415);
    upl_memory(512);
    @set_time_limit(120);
    $slot = upl_slot_take();
    try {
        if ($kind === 'gif') {
            [$out, $w, $h, $frames] = upl_gif_clean($bytes);
            $im = @imagecreatefromstring($out);
            if (!$im || imagesx($im) !== $w || imagesy($im) !== $h) throw new UplError('Die GIF-Datei ließ sich nicht lesen.');
            $thumb = upl_thumb($im);
            imagedestroy($im);
            return ['bytes' => $out, 'ext' => 'gif', 'mime' => UPL_TYPES['gif'], 'w' => $w, 'h' => $h, 'frames' => $frames, 'thumb' => $thumb];
        }
        $im = @imagecreatefromstring($bytes);
        if (!$im) throw new UplError('Das Bild ließ sich nicht lesen.');
        if (imagesx($im) !== $w || imagesy($im) !== $h) { imagedestroy($im); throw new UplError('Das Bild ist beschädigt.'); }
        if (!imageistruecolor($im)) imagepalettetotruecolor($im);
        if ($kind === 'jpg') { $im = upl_orient($im, upl_jpeg_orientation($bytes)); $w = imagesx($im); $h = imagesy($im); }
        ob_start();
        if ($kind === 'png') { imagealphablending($im, false); imagesavealpha($im, true); $ok = imagepng($im, null, 6); }
        elseif ($kind === 'jpg') { imageinterlace($im, true); $ok = imagejpeg($im, null, 90); }
        else { imagealphablending($im, false); imagesavealpha($im, true); $ok = function_exists('imagewebp') && imagewebp($im, null, 90); }
        $out = (string)ob_get_clean();
        if (!$ok || $out === '') { imagedestroy($im); throw new UplError('Das Bild konnte nicht gespeichert werden.', 500); }
        $thumb = upl_thumb($im);
        imagedestroy($im);
        return ['bytes' => $out, 'ext' => $kind, 'mime' => UPL_TYPES[$kind], 'w' => $w, 'h' => $h, 'frames' => 1, 'thumb' => $thumb];
    } finally { upl_slot_release($slot); }
}

/** Vorschaubild (längste Seite UPL_THUMB, WebP, ohne WebP-Unterstützung PNG) → [Bytes, Endung] */
function upl_thumb(GdImage $im): ?array {
    $w = imagesx($im); $h = imagesy($im);
    $f = min(1, UPL_THUMB / max($w, $h));
    $tw = max(1, (int)round($w * $f)); $th = max(1, (int)round($h * $f));
    $t = imagecreatetruecolor($tw, $th);
    imagealphablending($t, false); imagesavealpha($t, true);
    imagefill($t, 0, 0, imagecolorallocatealpha($t, 0, 0, 0, 127));
    imagecopyresampled($t, $im, 0, 0, 0, 0, $tw, $th, $w, $h);
    ob_start();
    $webp = function_exists('imagewebp');
    $ok = $webp ? imagewebp($t, null, 80) : imagepng($t, null, 7);
    $b = (string)ob_get_clean();
    imagedestroy($t);
    return $ok && $b !== '' ? [$b, $webp ? 'webp' : 'png'] : null;
}

// ---------------------------------------------------------------- Speichern

function upl_clean_name(string $n): string {
    $n = (string)preg_replace('/[\x00-\x1F\x7F<>"\\\\\/]/u', '', $n);
    return mb_substr(trim($n), 0, 120);
}

/**
 * Hochladen (Bytes) für $u → Zeile + einmaliger Lösch-Schlüssel. Prüft Sperren, Grenzen, Kontingent, Bremse.
 * $ip = Absender-IP (nur als HMAC gespeichert).
 */
function upl_store(array $u, string $bytes, string $origName, string $expiry, string $ip): array {
    $uid = (int)$u['id'];
    if (($why = upl_block_reason($u)) !== '') throw new UplError($why, 403);
    $s = upl_settings();
    if (!isset(UPL_EXPIRY[$expiry])) $expiry = '30d';
    if (strlen($bytes) > $s['max_mb'] * 1048576) throw new UplError('Die Datei ist zu groß (höchstens ' . $s['max_mb'] . ' MB).', 413);
    $iph = upl_ip_hash($ip);
    if (nw_rate_over('upl|u' . $uid, 20) || ($iph !== '' && nw_rate_over('upl|i' . $iph, 40))) throw new UplError('Zu viele Uploads in kurzer Zeit – bitte kurz warten.', 429);
    if (upl_count_24h($uid) >= $s['day_limit']) throw new UplError('Tagesgrenze erreicht (' . $s['day_limit'] . ' Uploads in 24 Stunden).', 429);
    $p = upl_process($bytes);
    $size = strlen($p['bytes']); $tsize = $p['thumb'] ? strlen($p['thumb'][0]) : 0;
    // Prüfen + Eintragen unter einer Sperre je Konto (gleichzeitige Uploads können Kontingent/Tagesgrenze nicht überholen)
    $lock = upl_lock('u' . $uid);
    try {
        if (upl_count_24h($uid) >= $s['day_limit']) throw new UplError('Tagesgrenze erreicht (' . $s['day_limit'] . ' Uploads in 24 Stunden).', 429);
        $quota = upl_quota($uid); $used = upl_used($uid);
        if ($used + $size + $tsize > $quota) throw new UplError('Speicher voll: ' . upl_human($used) . ' von ' . upl_human($quota) . ' belegt – lösche alte Uploads in „Meine Uploads“.', 413);
        $free = @disk_free_space(UPL_DIR);
        if ($free !== false && $free - $size - $tsize < $s['min_free_mb'] * 1048576) throw new UplError('Der Upload-Speicher des Servers ist fast voll – bitte später noch einmal versuchen.', 507);
        if ($s['total_gb'] > 0 && upl_stats_bytes() + $size + $tsize > $s['total_gb'] * 1073741824) throw new UplError('Der Upload-Dienst hat seine Gesamtgrenze erreicht – bitte später noch einmal versuchen.', 507);
        return upl_store_locked($u, $p, $size, $tsize, $origName, $expiry, $iph);
    } finally { upl_unlock($lock); }
}
/** Sperre (flock) je Schlüssel → Handle */
function upl_lock(string $key) {
    $dir = DATA_DIR . '/cache';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $h = @fopen($dir . '/upl-' . preg_replace('/[^a-z0-9]/i', '', $key) . '.lock', 'c');
    if (!$h || !flock($h, LOCK_EX)) throw new UplError('Bitte noch einmal versuchen.', 503);
    return $h;
}
function upl_unlock($h): void { if (is_resource($h)) { flock($h, LOCK_UN); fclose($h); } }
function upl_stats_bytes(): int { return (int)upl_db()->query("SELECT COALESCE(SUM(size + thumb_size), 0) FROM upload_files WHERE status IN ('active', 'blocked')")->fetchColumn(); }
function upl_store_locked(array $u, array $p, int $size, int $tsize, string $origName, string $expiry, string $iph): array {
    $uid = (int)$u['id'];
    $db = upl_db();
    $chk = $db->prepare('SELECT COUNT(*) FROM upload_files WHERE id = ?');
    for ($i = 0; ; $i++) {   // MySQL vergleicht ohne Groß/Klein – auch solche Doppel vermeiden
        $id = upl_rand62(UPL_ID_LEN);
        $chk->execute([$id]);
        if (!(int)$chk->fetchColumn() && !is_file(upl_path('g', $id)) && !is_file(upl_path('b', $id))) break;
        if ($i > 8) throw new UplError('Bitte noch einmal versuchen.', 500);
    }
    $token = upl_rand62(32);
    $now = time();
    $written = [];
    try {
        upl_write(upl_path('f', $id, $p['ext']), $p['bytes']); $written[] = upl_path('f', $id, $p['ext']);
        if ($p['thumb']) { upl_write(upl_path('t', $id, $p['thumb'][1]), $p['thumb'][0]); $written[] = upl_path('t', $id, $p['thumb'][1]); }
        $db->prepare('INSERT INTO upload_files (id, user_id, ext, mime, size, width, height, frames, thumb_ext, thumb_size, orig_name, del_hash, ip_hash, created, expires, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$id, $uid, $p['ext'], $p['mime'], $size, $p['w'], $p['h'], $p['frames'], $p['thumb'][1] ?? '', $tsize, upl_clean_name($origName), hash('sha256', $token), $iph, $now,
               UPL_EXPIRY[$expiry][0] ? $now + UPL_EXPIRY[$expiry][0] : 0, 'active']);
        $row = upl_row($id);
        upl_write_viewer($row);
        $written[] = upl_path('v', $id);
    } catch (Throwable $e) {
        foreach ($written as $f) @unlink($f);
        try { $db->prepare('DELETE FROM upload_files WHERE id = ?')->execute([$id]); } catch (Throwable $e2) { /* nichts angelegt */ }
        throw $e instanceof UplError ? $e : new UplError('Speichern fehlgeschlagen.', 500);
    }
    upl_audit('Upload hochgeladen', $id . '.' . $p['ext'] . ' · ' . upl_human($size) . ' · Ablauf ' . UPL_EXPIRY[$expiry][1], 'info', $u);
    return ['row' => $row, 'token' => $token, 'links' => upl_links($row, $token)];
}

/** Upload aus $_FILES-Eintrag */
function upl_store_upload(array $u, array $file, string $expiry, string $ip): array {
    $s = upl_settings();
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new UplError('Die Datei ist zu groß (höchstens ' . $s['max_mb'] . ' MB).', 413);
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) throw new UplError('Upload fehlgeschlagen.');
    if ((int)@filesize((string)$file['tmp_name']) > $s['max_mb'] * 1048576) throw new UplError('Die Datei ist zu groß (höchstens ' . $s['max_mb'] . ' MB).', 413);
    $bytes = (string)file_get_contents((string)$file['tmp_name'], false, null, 0, $s['max_mb'] * 1048576 + 1);
    return upl_store($u, $bytes, (string)($file['name'] ?? ''), $expiry, $ip);
}

/** Zeile lesen (genau diese ID – MySQL vergleicht sonst ohne Groß/Klein) */
function upl_row(string $id): ?array {
    if (!upl_valid_id($id)) return null;
    $st = upl_db()->prepare('SELECT * FROM upload_files WHERE id = ?');
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (hash_equals((string)$r['id'], $id)) {
        foreach (['user_id', 'size', 'width', 'height', 'frames', 'thumb_size', 'created', 'expires', 'mod_by', 'mod_at', 'reviewed'] as $k) $r[$k] = (int)($r[$k] ?? 0);
        return $r;
    }
    return null;
}

/** Adressen und fertige Einbett-Codes */
function upl_links(array $r, string $token = ''): array {
    $b = upl_base(); $id = $r['id'];
    $direct = $b . '/' . $id . '.' . $r['ext'];
    $viewer = $b . '/v/' . $id;
    $thumb = $r['thumb_ext'] !== '' ? $b . '/t/' . $id . '.' . $r['thumb_ext'] : '';
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    {
        $codes = ['bbcode' => '[img]' . $direct . '[/img]', 'bbthumb' => '[url=' . $viewer . '][img]' . ($thumb ?: $direct) . '[/img][/url]',
            'html' => '<a href="' . $h($viewer) . '"><img src="' . $h($direct) . '" alt="Bild ' . $id . '" width="' . (int)$r['width'] . '" height="' . (int)$r['height'] . '"></a>',
            'md' => '[![Bild ' . $id . '](' . ($thumb ?: $direct) . ')](' . $viewer . ')'];
    }
    $out = ['id' => $id, 'direct' => $direct, 'viewer' => $viewer, 'thumb' => $thumb] + $codes;
    // Schlüssel im Fragment (#t=…): geht nie an einen Server, steht also in keinem Zugriffsprotokoll und keinem Referer
    if ($token !== '') $out['delete'] = upl_site() . '/upload.php?del=' . $id . '#t=' . $token;
    return $out;
}

/** statische Ansichtsseite (ohne Skript; CSP am Server: default-src 'none'; img-src 'self'; style-src 'self') */
function upl_viewer_html(array $r): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $l = upl_links($r); $site = upl_site(); $id = $r['id'];
    $meta = UPL_TYPE_NAMES[$r['ext']] . ' · ' . (int)$r['width'] . ' × ' . (int)$r['height'] . ' px' . ((int)$r['frames'] > 1 ? ' · animiert (' . (int)$r['frames'] . ' Bilder)' : '')
        . ' · ' . upl_human((int)$r['size']) . ' · hochgeladen am ' . date('d.m.Y', (int)$r['created']) . ((int)$r['expires'] ? ' · läuft ab am ' . date('d.m.Y', (int)$r['expires']) : '');
    $field = fn(string $label, string $v) => '<label class="up-f"><span>' . $h($label) . '</span><input type="text" readonly value="' . $h($v) . '" spellcheck="false"></label>';
    $o = '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>Bild ' . $h($id) . ' · GhostNode Upload</title>'
        . '<link rel="stylesheet" href="/assets/up.css"></head><body><main class="up-v" id="main">'
        . '<header class="up-bar"><a class="up-brand" href="' . $h($site) . '/upload.php">GhostNode Upload</a><span class="up-tag">nur mit Link sichtbar</span></header>'
        . '<section class="up-card up-media">';
    $self = '/' . $id . '.' . $r['ext'];   // gleiche Herkunft: relativ (unabhängig vom Hostnamen)
    $o .= '<a href="' . $h($self) . '"><img src="' . $h($self) . '" width="' . (int)$r['width'] . '" height="' . (int)$r['height'] . '" alt="Hochgeladenes Bild ' . $h($id) . '"></a>';
    $o .= '<p class="up-muted">' . $h($meta) . '</p></section>'
        . '<section class="up-card up-links"><h1>Links</h1>' . $field('Direktlink', $l['direct']) . $field('Ansichtsseite', $l['viewer'])
        . $field('BBCode (Bild)', $l['bbcode']) . $field('BBCode (Vorschau mit Link)', $l['bbthumb']) . $field('HTML', $l['html']) . $field('Markdown', $l['md']) . '</section>'
        . '<footer class="up-foot"><a href="' . $h($site) . '/upload.php?melden=' . $h($id) . '">⚑ Melden</a><a href="' . $h($site) . '/datenschutz.php#verantwortlicher">Kontakt &amp; Impressum</a>'
        . '<a href="' . $h($site) . '/datenschutz.php#upload">Datenschutz</a><span>Nur jugendfreie Inhalte. Rechtswidrige Inhalte bitte melden.</span></footer></main></body></html>';
    return $o;
}
function upl_write_viewer(array $r): void { upl_assets_ensure(); upl_write(upl_path('v', $r['id']), upl_viewer_html($r)); }

function upl_marker(string $kind, string $id, bool $on): void {
    $f = upl_path($kind, $id);
    if ($on) upl_write($f, '', 0644); else @unlink($f);
}
/** Dateien aus pub/ entfernen (Datei, Vorschau, Ansicht) */
function upl_unlink_pub(array $r): void {
    @unlink(upl_path('f', $r['id'], $r['ext']));
    if ($r['thumb_ext'] !== '') @unlink(upl_path('t', $r['id'], $r['thumb_ext']));
    @unlink(upl_path('v', $r['id']));
}
function upl_quarantine_paths(array $r): array {
    $q = UPL_DIR . '/q/' . upl_shard($r['id']) . '/' . $r['id'];
    return [$q . '.' . $r['ext'], $r['thumb_ext'] !== '' ? $q . '.t.' . $r['thumb_ext'] : ''];
}

// ---------------------------------------------------------------- Löschen, Sperren

/** endgültig löschen → 410 (Marke bleibt UPL_GONE_DAYS Tage). $why: own|token|mod|expired|account */
function upl_delete(string $id, string $why, ?array $actor = null, string $reason = ''): bool {
    $r = upl_row($id);
    if (!$r || $r['status'] === 'deleted') return false;
    upl_unlink_pub($r);
    foreach (upl_quarantine_paths($r) as $q) if ($q !== '') @unlink($q);
    upl_marker('b', $id, false);
    upl_marker('g', $id, true);
    upl_db()->prepare("UPDATE upload_files SET status = 'deleted', del_hash = '', mod_by = ?, mod_at = ?, mod_reason = ? WHERE id = ?")
            ->execute([(int)($actor['id'] ?? 0), time(), mb_substr($why . ($reason !== '' ? ': ' . $reason : ''), 0, 300), $id]);
    upl_db()->prepare("UPDATE upload_reports SET status = 'closed', handled_by = ?, handled_at = ? WHERE file_id = ? AND status = 'open'")->execute([(int)($actor['id'] ?? 0), time(), $id]);
    $what = ['own' => 'von der Person selbst', 'token' => 'über den Lösch-Link', 'mod' => 'durch die Moderation', 'expired' => 'abgelaufen', 'account' => 'Konto gelöscht'][$why] ?? $why;
    $log = $why === 'mod' ? 'audit' : 'upl_audit';
    if ($why !== 'expired') $log('Upload gelöscht', $id . '.' . $r['ext'] . ' · ' . $what . ($reason !== '' ? ' · ' . $reason : ''), $why === 'mod' ? 'warn' : 'info', $actor);
    return true;
}
function upl_delete_own(array $u, string $id): string {
    $r = upl_row($id);
    if (!$r || (int)$r['user_id'] !== (int)$u['id'] || $r['status'] === 'deleted') throw new UplError('Upload nicht gefunden.', 404);
    if ($r['status'] === 'blocked') throw new UplError('Gesperrte Dateien kann nur die Moderation löschen (Beweissicherung).', 409);
    upl_delete($id, 'own', $u);
    return 'Upload ' . $id . ' gelöscht.';
}
/** Löschen mit dem einmal angezeigten Schlüssel (ohne Anmeldung) */
function upl_delete_token(string $id, string $token, string $ip): string {
    if (nw_rate_over('upldel|' . upl_ip_hash($ip), 10)) throw new UplError('Zu viele Versuche – bitte kurz warten.', 429);
    $r = upl_row($id);
    if (!$r || $r['status'] === 'deleted' || $r['del_hash'] === '' || !preg_match('/^[0-9A-Za-z]{32}$/', $token) || !hash_equals($r['del_hash'], hash('sha256', $token)))
        throw new UplError('Lösch-Link ungültig oder Datei schon gelöscht.', 404);
    if ($r['status'] === 'blocked') throw new UplError('Diese Datei ist von der Moderation gesperrt – löschen kann sie nur die Moderation.', 409);
    upl_delete($id, 'token', ['id' => (int)$r['user_id'], 'username' => 'Lösch-Link']);
    return 'Die Datei ' . $id . ' wurde gelöscht.';
}

/** sperren → 451 (Datei in die Quarantäne, nie mehr ausgeliefert; Freigeben holt sie zurück) */
function upl_block(string $id, ?array $mod, string $reason, bool $auto = false): string {
    $r = upl_row($id);
    if (!$r || $r['status'] === 'deleted') throw new UplError('Upload nicht gefunden.', 404);
    if ($r['status'] === 'blocked') return 'Schon gesperrt.';
    [$qf, $qt] = upl_quarantine_paths($r);
    upl_mkdir(dirname($qf), 0700);
    upl_marker('b', $id, true);   // zuerst die Marke: nginx antwortet sofort mit 451
    if (is_file(upl_path('f', $id, $r['ext'])) && !@rename(upl_path('f', $id, $r['ext']), $qf)) @unlink(upl_path('f', $id, $r['ext']));
    if ($qt !== '' && is_file(upl_path('t', $id, $r['thumb_ext'])) && !@rename(upl_path('t', $id, $r['thumb_ext']), $qt)) @unlink(upl_path('t', $id, $r['thumb_ext']));
    @unlink(upl_path('v', $id));
    $reason = mb_substr(trim($reason), 0, 300);
    upl_db()->prepare("UPDATE upload_files SET status = 'blocked', mod_by = ?, mod_at = ?, mod_reason = ? WHERE id = ?")->execute([(int)($mod['id'] ?? 0), time(), $reason, $id]);
    $line = [$auto ? 'Upload automatisch gesperrt (451)' : 'Upload gesperrt (451)', $id . '.' . $r['ext'] . ' · Konto #' . $r['user_id'] . ($reason !== '' ? ' · ' . $reason : ''), 'warn', $mod];
    if ($auto) upl_audit(...$line); else audit(...$line);   // automatisch = in der Anfrage einer meldenden Person → ohne IP
    return 'Upload ' . $id . ' gesperrt – ausgeliefert wird jetzt 451.';
}
/** freigeben: Datei zurück, offene Meldungen erledigt */
function upl_unblock(string $id, array $mod): string {
    $r = upl_row($id);
    if (!$r || $r['status'] === 'deleted') throw new UplError('Upload nicht gefunden.', 404);
    if ($r['status'] === 'blocked') {
        [$qf, $qt] = upl_quarantine_paths($r);
        if (!is_file($qf)) throw new UplError('Die gesperrte Datei fehlt in der Quarantäne – bitte löschen.', 409);
        upl_mkdir(dirname(upl_path('f', $id, $r['ext'])));
        if (!@rename($qf, upl_path('f', $id, $r['ext']))) throw new UplError('Datei konnte nicht zurückgeholt werden.', 500);
        @chmod(upl_path('f', $id, $r['ext']), 0644);
        if ($qt !== '' && is_file($qt)) { upl_mkdir(dirname(upl_path('t', $id, $r['thumb_ext']))); @rename($qt, upl_path('t', $id, $r['thumb_ext'])); @chmod(upl_path('t', $id, $r['thumb_ext']), 0644); }
        upl_db()->prepare("UPDATE upload_files SET status = 'active', mod_by = ?, mod_at = ?, mod_reason = '', reviewed = 1 WHERE id = ?")->execute([(int)$mod['id'], time(), $id]);
        upl_write_viewer(upl_row($id));
        upl_marker('b', $id, false);
    }
    upl_db()->prepare("UPDATE upload_reports SET status = 'dismissed', handled_by = ?, handled_at = ? WHERE file_id = ? AND status = 'open'")->execute([(int)$mod['id'], time(), $id]);
    // „geprüft“: ab jetzt sperren nur noch angemeldete Meldende mit doppelter Schwelle automatisch (gegen Sperren als Waffe)
    upl_db()->prepare('UPDATE upload_files SET reviewed = 1, mod_at = ? WHERE id = ?')->execute([time(), $id]);
    audit('Upload freigegeben', $id . '.' . $r['ext'] . ' · Meldungen erledigt', 'info', $mod);
    return 'Upload ' . $id . ' ist (wieder) freigegeben.';
}

function upl_ban(int $uid, array $mod, string $reason): string {
    if ($uid <= 0 || !user_load($uid)) throw new UplError('Konto nicht gefunden.', 404);
    if ($uid === (int)$mod['id']) throw new UplError('Das eigene Konto kann man nicht sperren.');
    try {   // Rangfolge wie beim Bearbeiten von Konten: Besitzerin und gleich hohe/höhere Rollen nicht
        require_once __DIR__ . '/../core/roles.php';
        if (($w = roles_user_why($mod, user_load($uid))) !== '') throw new UplError($w, 403);
    } catch (UplError $e) { throw $e; } catch (Throwable $e) { throw new UplError('Rangfolge nicht prüfbar – nichts geändert.', 500); }
    $db = upl_db();
    $db->prepare('DELETE FROM upload_bans WHERE user_id = ?')->execute([$uid]);
    $db->prepare('INSERT INTO upload_bans (user_id, reason, by_id, created) VALUES (?, ?, ?, ?)')->execute([$uid, mb_substr(trim($reason), 0, 200), (int)$mod['id'], time()]);
    audit('Upload: Konto vom Hochladen ausgeschlossen', 'Konto #' . $uid . ($reason !== '' ? ' · ' . $reason : ''), 'warn', $mod);
    return 'Konto #' . $uid . ' darf nicht mehr hochladen.';
}
function upl_unban(int $uid, array $mod): string {
    upl_db()->prepare('DELETE FROM upload_bans WHERE user_id = ?')->execute([$uid]);
    audit('Upload: Ausschluss aufgehoben', 'Konto #' . $uid, 'info', $mod);
    return 'Konto #' . $uid . ' darf wieder hochladen.';
}
function upl_bans(): array {
    return upl_db()->query('SELECT b.user_id, b.reason, b.created, u.username FROM upload_bans b LEFT JOIN users u ON u.id = b.user_id ORDER BY b.created DESC')->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Melden (ohne Anmeldung)

/** Formular-Siegel: Zeitpunkt + HMAC (Zeitprüfung ohne Sitzung) */
function upl_form_sig(string $id, int $ts): string { return substr(hash_hmac('sha256', 'upl-report|' . $id . '|' . $ts, crypto_key('upload')), 0, 32); }
/**
 * Meldung annehmen. $in: reason, note, contact, website (Honigtopf, muss leer sein), ts + sig (Formular ≥ 3 s und ≤ 2 Std. alt).
 * Gibt immer einen freundlichen Text zurück; Bots (Honigtopf/zu schnell) bekommen dieselbe Antwort, es wird aber nichts gespeichert.
 */
function upl_report(string $id, array $in, string $ip, ?array $u = null, ?int $now = null): string {
    $now = $now ?? time();
    $ok = 'Danke – die Meldung ist bei der Moderation. Rechtswidrige Inhalte werden schnell gesperrt.';
    $r = upl_row($id);
    if (!$r || $r['status'] === 'deleted') throw new UplError('Die Datei gibt es nicht (mehr).', 404);
    $ts = (int)($in['ts'] ?? 0);
    if (trim((string)($in['website'] ?? '')) !== '') return $ok;                                                  // Honigtopf
    if (!hash_equals(upl_form_sig($id, $ts), (string)($in['sig'] ?? ''))) throw new UplError('Das Formular ist abgelaufen – bitte die Seite neu laden.', 400);
    if ($now - $ts < 3) return $ok;                                                                              // zu schnell = Skript
    if ($now - $ts > 7200) throw new UplError('Das Formular ist abgelaufen – bitte die Seite neu laden.', 400);
    $reason = (string)($in['reason'] ?? '');
    if (!isset(UPL_REPORT_REASONS[$reason])) throw new UplError('Bitte einen Grund wählen.');
    $iph = upl_ip_hash($ip);
    if (nw_rate_over('uplrep|' . $iph, 5)) throw new UplError('Zu viele Meldungen in kurzer Zeit – bitte kurz warten.', 429);
    $db = upl_db();
    $st = $db->prepare('SELECT COUNT(*) FROM upload_reports WHERE ip_hash = ? AND created > ?');
    $st->execute([$iph, $now - 86400]);
    if ((int)$st->fetchColumn() >= 20) throw new UplError('Tagesgrenze für Meldungen erreicht.', 429);
    $st = $db->prepare("SELECT COUNT(*) FROM upload_reports WHERE file_id = ? AND status = 'open' AND (ip_hash = ? OR (user_id > 0 AND user_id = ?))");
    $st->execute([$id, $iph, (int)($u['id'] ?? 0)]);
    if ((int)$st->fetchColumn() > 0) return 'Du hast diese Datei schon gemeldet – die Moderation schaut sie sich an.';
    $note = mb_substr(trim(str_replace("\r", '', (string)($in['note'] ?? ''))), 0, 1000);
    $contact = mb_substr(trim((string)($in['contact'] ?? '')), 0, 200);
    $db->prepare('INSERT INTO upload_reports (file_id, reason, note, contact, user_id, ip_hash, created, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$id, $reason, $note, $contact, (int)($u['id'] ?? 0), $iph, $now, 'open']);
    upl_audit('Upload gemeldet', $id . '.' . $r['ext'] . ' · ' . UPL_REPORT_REASONS[$reason], 'warn', $u);
    // ab N verschiedenen Meldenden (IP-Prüfsumme, IPv6 je /64): sperren, bis die Moderation entscheidet. Nach einer Freigabe durch die
    // Moderation („geprüft“) zählen nur noch angemeldete Konten, mit doppelter Schwelle. Höchstens upl_auto_hour automatische Sperren je Stunde.
    $s = upl_settings(); $n = $s['auto_block'];
    if ($n > 0 && $r['status'] === 'active') {
        if ($r['reviewed']) {
            $st = $db->prepare("SELECT COUNT(DISTINCT user_id) FROM upload_reports WHERE file_id = ? AND status = 'open' AND user_id > 0 AND created >= ?");
            $st->execute([$id, $r['mod_at']]); $need = $n * UPL_AUTO_REVIEWED_FACTOR;
        } else {
            $st = $db->prepare("SELECT COUNT(DISTINCT ip_hash) FROM upload_reports WHERE file_id = ? AND status = 'open'");
            $st->execute([$id]); $need = $n;
        }
        if ((int)$st->fetchColumn() >= $need) {
            if (upl_auto_budget($now)) upl_block($id, null, 'automatisch: ' . $need . ' Meldungen' . ($r['reviewed'] ? ' (angemeldet, nach Prüfung)' : '') . ' – wartet auf Prüfung', true);
            else { set_setting('upl_auto_capped', (string)$now); upl_audit('Upload: Grenze für automatische Sperren erreicht', $id . ' nicht gesperrt – bitte die Meldungen prüfen', 'warn', ['id' => 0, 'username' => 'Upload']); }
        }
    }
    return $ok;
}
/** Darf jetzt noch automatisch gesperrt werden? (höchstens upl_auto_hour je Stunde, Zähler in den Einstellungen) – zählt mit */
function upl_auto_budget(int $now): bool {
    $max = upl_settings()['auto_hour'];
    if ($max <= 0) return false;
    $lk = upl_lock('autobudget');   // zwei gleichzeitige Meldungen dürfen das Stundenbudget nicht überziehen
    try {
    $ts = array_values(array_filter(array_map('intval', (array)json_decode(setting('upl_auto_ts', '[]'), true)), fn($t) => $t > $now - 3600));
    if (count($ts) >= $max) return false;
    $ts[] = $now;
    set_setting('upl_auto_ts', json_encode($ts));
    return true;
    } finally { upl_unlock($lk); }
}
/** Zeitpunkt, zu dem die Grenze zuletzt erreicht wurde (0 = in den letzten 24 Std. nicht) – Hinweis in der Zentrale */
function upl_auto_capped(): int { $t = (int)setting('upl_auto_capped', '0'); return $t > time() - 86400 ? $t : 0; }

/** offene Meldungen gruppiert je Datei (neueste zuerst) */
function upl_reports_open(int $limit = 100): array {
    $rows = upl_db()->query("SELECT r.*, f.ext, f.status AS fstatus, f.user_id AS owner, f.thumb_ext, f.width, f.height, f.created AS fcreated, u.username
        FROM upload_reports r LEFT JOIN upload_files f ON f.id = r.file_id LEFT JOIN users u ON u.id = f.user_id WHERE r.status = 'open' ORDER BY r.created DESC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $x) {
        $fid = (string)$x['file_id'];
        if (!isset($out[$fid])) {
            if (count($out) >= $limit) continue;
            $out[$fid] = ['id' => $fid, 'ext' => (string)$x['ext'], 'status' => (string)$x['fstatus'], 'owner' => (int)$x['owner'], 'username' => (string)($x['username'] ?? ''),
                'thumb_ext' => (string)$x['thumb_ext'], 'created' => (int)$x['fcreated'], 'reports' => []];
        }
        $out[$fid]['reports'][] = ['reason' => UPL_REPORT_REASONS[$x['reason']] ?? $x['reason'], 'note' => (string)$x['note'], 'contact' => (string)$x['contact'], 'created' => (int)$x['created'], 'by_user' => (int)$x['user_id'] > 0];
    }
    return array_values($out);
}
function upl_open_count(): int { return (int)upl_db()->query("SELECT COUNT(DISTINCT file_id) FROM upload_reports WHERE status = 'open'")->fetchColumn(); }

// ---------------------------------------------------------------- Listen, Statistik, Aufräumen

function upl_list_user(int $uid, int $limit = 200, int $offset = 0, string $status = ''): array {
    $only = $status === 'active' || $status === 'blocked' ? "status = '" . $status . "'" : "status IN ('active', 'blocked')";
    $st = upl_db()->prepare("SELECT * FROM upload_files WHERE user_id = ? AND " . $only . " ORDER BY created DESC, id LIMIT " . max(1, min(1000, $limit)) . ' OFFSET ' . max(0, $offset));
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function upl_stats(): array {
    $db = upl_db();
    $s = ['files' => 0, 'bytes' => 0, 'blocked' => 0, 'reports' => 0, 'day' => 0, 'users' => 0, 'deleted' => 0, 'bans' => 0];
    foreach ($db->query('SELECT status, COUNT(*) AS n, COALESCE(SUM(size + thumb_size), 0) AS b FROM upload_files GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['status'] === 'active') { $s['files'] = (int)$r['n']; $s['bytes'] += (int)$r['b']; }
        elseif ($r['status'] === 'blocked') { $s['blocked'] = (int)$r['n']; $s['bytes'] += (int)$r['b']; }
        else $s['deleted'] = (int)$r['n'];
    }
    $s['reports'] = upl_open_count();
    $st = $db->prepare('SELECT COUNT(*) FROM upload_files WHERE created > ?'); $st->execute([time() - 86400]); $s['day'] = (int)$st->fetchColumn();
    $s['users'] = (int)$db->query("SELECT COUNT(DISTINCT user_id) FROM upload_files WHERE status IN ('active', 'blocked')")->fetchColumn();
    $s['bans'] = (int)$db->query('SELECT COUNT(*) FROM upload_bans')->fetchColumn();
    return $s;
}

/** Aufgabe „upload“: Abgelaufenes löschen, IP-Prüfsummen nach UPL_IP_DAYS leeren, alte 410-Marken und Meldungen entfernen */
function upl_cleanup(?int $now = null): string {
    $now = $now ?? time();
    $db = upl_db();
    // abgelaufen: aktive sofort weg; gesperrte bleiben UPL_QUARANTINE_DAYS Tage länger in der Quarantäne (Beweis für Behörden/Moderation)
    $st = $db->prepare("SELECT id FROM upload_files WHERE ((status = 'active' AND expires <= ?) OR (status = 'blocked' AND expires <= ?)) AND expires > 0 LIMIT 500");
    $exp = 0;
    for ($round = 0; $round < 40; $round++) {
        $st->execute([$now, $now - UPL_QUARANTINE_DAYS * 86400]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) break;
        foreach ($ids as $id) if (upl_delete((string)$id, 'expired')) $exp++;
    }
    $cut = $now - UPL_IP_DAYS * 86400;
    $db->prepare("UPDATE upload_files SET ip_hash = '' WHERE created < ? AND ip_hash <> ''")->execute([$cut]);
    $db->prepare("UPDATE upload_reports SET ip_hash = '' WHERE created < ? AND ip_hash <> '' AND status <> 'open'")->execute([$cut]);
    $db->prepare("DELETE FROM upload_reports WHERE status <> 'open' AND created < ?")->execute([$now - 365 * 86400]);
    $old = $db->prepare("SELECT id FROM upload_files WHERE status = 'deleted' AND mod_at < ? LIMIT 2000");
    $old->execute([$now - UPL_GONE_DAYS * 86400]);
    $gone = 0;
    foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $id) { upl_marker('g', (string)$id, false); $db->prepare('DELETE FROM upload_files WHERE id = ?')->execute([$id]); $gone++; }
    if ($exp) audit('Upload: abgelaufene Dateien gelöscht', $exp . ' Datei(en)', 'info', ['id' => 0, 'username' => 'Aufgabe']);
    return $exp . ' abgelaufen gelöscht, ' . $gone . ' alte Einträge entfernt';
}

// ---------------------------------------------------------------- Datenschutz-Center

function upl_export_user(int $uid): array {
    $out = [];
    for ($off = 0; ($batch = upl_list_user($uid, 500, $off)); $off += 500) foreach ($batch as $r) {   // in Stapeln, ohne Obergrenze
        $l = upl_configured() ? upl_links(upl_row((string)$r['id'])) : ['direct' => '', 'viewer' => ''];
        $out[] = ['id' => $r['id'], 'file' => $l['direct'], 'viewer' => $l['viewer'], 'name' => $r['orig_name'], 'type' => $r['mime'], 'bytes' => (int)$r['size'],
            'uploaded' => date('c', (int)$r['created']), 'expires' => (int)$r['expires'] ? date('c', (int)$r['expires']) : null, 'status' => $r['status']];
    }
    return $out;
}
function upl_delete_user(int $uid): void {
    $db = upl_db();
    // aktive Dateien in Stapeln löschen (jede gelöschte fällt aus der Liste – Schleife endet sicher)
    for ($round = 0; $round < 100000 && ($batch = upl_list_user($uid, 500, 0, 'active')); $round++) {
        $done = 0;
        foreach ($batch as $r) if (upl_delete((string)$r['id'], 'account', ['id' => $uid, 'username' => 'Kontolöschung'])) $done++;
        if (!$done) break;
    }
    // gesperrte Dateien: bleiben UPL_QUARANTINE_DAYS Tage in der Quarantäne (Ablauf ab jetzt), ohne Bezug zum Konto
    $now = time();
    $db->prepare("UPDATE upload_files SET expires = ? WHERE user_id = ? AND status = 'blocked' AND (expires = 0 OR expires > ?)")->execute([$now, $uid, $now]);
    $db->prepare("UPDATE upload_reports SET user_id = 0, contact = '' WHERE user_id = ?")->execute([$uid]);   // eigene Meldungen: Konto + Kontakt weg
    $db->prepare("UPDATE upload_files SET user_id = 0, orig_name = '', ip_hash = '' WHERE user_id = ?")->execute([$uid]);
    $db->prepare('DELETE FROM upload_bans WHERE user_id = ?')->execute([$uid]);
}
