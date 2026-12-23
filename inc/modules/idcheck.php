<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🪪 18+ per Ausweis-Upload mit MANUELLER Prüfung durch die Besitzerin oder einen RootAdmin (Besitzerin 2026-12-11; RootAdmin seit der Hauptregel 2026-12-19).
 *
 * Ablauf
 *  1. alter18.php (angemeldet, VRChat verbunden, nicht bei Panik/Not-Aus): Erklärung + Einwilligung (§ 20 PAuswG, Art. 6 Abs. 1 lit. a DSGVO).
 *     Im Browser (assets/js/alter18.js, Canvas) schwärzt die Person alles Unnötige; das Wasserzeichen „KOPIE – nur zur Altersprüfung
 *     GhostNode“ wird ins Bild gerendert. Hochgeladen wird nur das bearbeitete Canvas-Bild. Ohne JavaScript kein Upload.
 *  2. Server (idc_submit): Größe/Typ prüfen, mit GD NEU kodieren (EXIF/GPS/alles andere weg, nur Pixel), zusätzliches Wasserzeichen,
 *     SOFORT mit AES-256-GCM verschlüsseln – je Anfrage ein eigener Zufallsschlüssel, der nur verschlüsselt (crypto_key('idcheck'))
 *     in der Datenbank liegt („crypto-shredding“: Löschen = Schlüssel + Datei weg). Ablage IDC_DIR (data/idcheck, 0700/0600,
 *     .htaccess „Require all denied“, NICHT im täglichen Server-Backup – server/libexec/ghostnode-backup.sh schließt den Ordner aus).
 *     Unverschlüsselt liegt das Bild nur kurz als Zwischendatei beim Hochladen auf der Platte (Puffer von nginx, PHPs upload_tmp_dir) –
 *     PHPs Upload-Datei wird gleich nach dem Lesen überschrieben und gelöscht (auf SSDs ist Überschreiben nicht garantiert).
 *     Protokoll: Einzelheiten nur im Ereignis-/Audit-Log (18+-markiert, maskiert); das alte audit_log bekommt nur „🔞 ***“ (idc_log).
 *     Je Konto höchstens 1 offene Anfrage, höchstens IDC_DAY_LIMIT Anfragen in 24 Stunden.
 *  3. Zentrale → 🪪 Ausweis-Prüfung (inc/admin/idcheck_tab.php) – NUR die Besitzerin (nx_age_is_owner: nie weitere Admins, RootAdmin,
 *     „Ansicht als Rolle“, Bot, Admin-App oder API). Ansehen nur nach frischem Step-up (Passwort + 2FA, 5 Minuten) über einen
 *     Einmal-Link (IDC_VIEW_TTL Sekunden, an die Sitzung gebunden, nach einem Abruf verbraucht); entschlüsselt wird nur im Speicher,
 *     Antwort mit no-store/nosniff/CSP sandbox; jeder Abruf im Protokoll.
 *  4. Entscheidung: „✅ 18+ bestätigen“ → der BESTEHENDE manuelle Weg admin_nexus_age_grant() (Besitzerin, Step-up, Geräte-Freigabe,
 *     höchstens NX_MANUAL_MAX_DAYS (183) Tage, Protokolle; Nachweis-Notiz automatisch „Ausweis-Prüfung (Upload) am …“). „❌ ablehnen“ mit Grund.
 *     Danach wird das Bild SOFORT gelöscht (überschreiben + unlink, Schlüssel aus der Datenbank entfernt). Ohne Entscheidung:
 *     automatisch nach IDC_KEEP_DAYS Tagen (Aufgabe „idcheck“) + Hinweis an das Konto (internes Postfach).
 *  5. Gespeichert bleibt nur: Ergebnis, Methode „ausweis_upload“, Datum, Prüferin, Ablauf (bei Ablehnung der Grund).
 *  6. Nie automatisch freigeben, keine Weitergabe. PFLICHT (Besitzerin 2026-12-13, vorher optional; eigene, getrennte Einwilligung nach
 *     Art. 9 DSGVO): Video-Hilfe (inc/modules/videocheck.php) – 10–20 Einzelbilder mit zufälliger Kopf-Aufgabe, lokal auf dem eigenen Server
 *     ausgewertet („Aufgabe erfüllt“ als Hinweis, Gesichtsabgleich mit dem Passbild, Alter aus dem Geburtsdatum). idc_submit nimmt keine
 *     Kopie ohne gültiges Video an; fehlt der Auswerte-Dienst (vc_unavailable_reason), ist der Ausweis-Weg ganz geschlossen (IDC_CLOSED).
 *     Das Ergebnis ist NUR eine Hilfe für die Besitzerin; gespeichert und gelöscht wie die Kopie selbst.
 *
 * Hinweis (ehrlich, auch im Seitentext): Eine Sichtprüfung einer Ausweiskopie ist KEIN von der KJM positiv bewertetes
 * Altersverifikationssystem (AVS) – sie ist die persönliche Prüfung der Besitzerin als Rückfall-Weg.
 *
 * Eigene Umsetzung für GhostNode Labs. Orientierung: OWASP File Upload Cheat Sheet (Bilder neu kodieren statt filtern),
 * Personalausweisgesetz § 20 Abs. 2 (Kopie nur mit Einwilligung, als Kopie erkennbar, Schwärzen erlaubt). Tabellen additiv beim
 * ersten Gebrauch (SQLite + MySQL/MariaDB).
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/upload.php';      // upl_sniff, upl_jpeg_orientation, upl_orient, upl_slot_take, upl_memory (Bildprüfung wie beim Upload)
require_once __DIR__ . '/nexusacct.php';   // nx_*, vrc_account, nx_panic_on

if (!defined('IDC_DIR')) define('IDC_DIR', (string)(getenv('GN_IDCHECK_DIR') ?: DATA_DIR . '/idcheck'));
const IDC_SCHEMA = '2';
/**
 * Fassung der Einwilligung zur Ausweis-Kopie (Spalte consent_ver). Fassung 1 nannte „nur die Besitzerin“ und wurde nicht gespeichert (Wert 0);
 * Fassung 2 nennt Besitzerin und RootAdmins. Anfragen mit älterem/fehlendem Wert öffnet weiterhin NUR die Besitzerin (idc_may_open).
 */
const IDC_CONSENT_VER = 2;
const IDC_METHOD = 'ausweis_upload';
const IDC_MAX_BYTES = 8 * 1048576;   // hochgeladenes Canvas-Bild (JPEG/PNG/WebP)
const IDC_MAX_SIDE = 6000;           // Kantenlänge laut Kopfdaten (vor dem Dekodieren)
const IDC_MAX_PIXELS = 24000000;     // Schutz vor Dekompressionsbomben
const IDC_OUT_SIDE = 2400;           // längste Seite der gespeicherten Kopie
const IDC_DAY_LIMIT = 3;             // Anfragen je Konto in 24 Stunden
const IDC_KEEP_DAYS = 7;             // ohne Entscheidung nach 7 Tagen gelöscht
const IDC_VIEW_TTL = 120;            // Einmal-Link zum Ansehen (Sekunden)
const IDC_PURGE_DAYS = 90;           // abgelehnte/abgelaufene/zurückgezogene Einträge (ohne Bild) danach ganz weg
const IDC_WATERMARK = 'KOPIE – nur zur Altersprüfung GhostNode';
const IDC_FILE_MAGIC = "GNIDC1";
/** 🎥 Video ist Pflicht (Besitzerin 2026-12-13): ohne Auswerte-Dienst ist der Ausweis-Weg geschlossen – kein Upload ohne Video */
const IDC_CLOSED = 'Ausweis-Prüfung gerade nicht verfügbar – bitte später oder über VRChat.';
const IDC_VC_NEEDED = 'Das kurze Video ist Pflicht – bitte zuerst das Video aufnehmen (Schritt 4), dann hochladen.';
const IDC_VC_CONSENT = 'Bitte ausdrücklich in die Auswertung des Videos einwilligen (Art. 9 DSGVO) – ohne Video wird keine Kopie angenommen.';
const IDC_FILE_GONE = 'Die Datei fehlt oder ist nicht lesbar – bitte ablehnen (Datei fehlt); die Person kann neu hochladen.';

class IdcError extends RuntimeException {
    public int $http;
    public function __construct(string $m, int $http = 400) { parent::__construct($m); $this->http = $http; }
}

function idc_now(): int { return isset($GLOBALS['__idc_now']) ? (int)$GLOBALS['__idc_now'] : time(); }

// ---------------------------------------------------------------- Schema
function idc_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('idc_schema', '0') === IDC_SCHEMA && in_array('idcheck_requests', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS idcheck_requests (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        rid         TEXT NOT NULL DEFAULT '',
        user_id     INTEGER NOT NULL DEFAULT 0,
        vrc_id      TEXT NOT NULL DEFAULT '',
        created     INTEGER NOT NULL DEFAULT 0,
        status      TEXT NOT NULL DEFAULT 'open',
        method      TEXT NOT NULL DEFAULT 'ausweis_upload',
        file        TEXT NOT NULL DEFAULT '',
        wkey        TEXT NOT NULL DEFAULT '',
        size        INTEGER NOT NULL DEFAULT 0,
        views       INTEGER NOT NULL DEFAULT 0,
        decided_at  INTEGER NOT NULL DEFAULT 0,
        decided_by  TEXT NOT NULL DEFAULT '',
        reason      TEXT NOT NULL DEFAULT '',
        valid_until INTEGER NOT NULL DEFAULT 0,
        consent_ver INTEGER NOT NULL DEFAULT 0
    )");
    if (!in_array('consent_ver', db_columns($db, 'idcheck_requests'), true)) {
        try { $db->exec('ALTER TABLE idcheck_requests ADD COLUMN consent_ver INTEGER NOT NULL DEFAULT 0'); }
        catch (Throwable $e) { if (!in_array('consent_ver', db_columns($db, 'idcheck_requests'), true)) throw $e; }   // zwei Anfragen gleichzeitig: Spalte ist schon da
    }
    $db->exec('CREATE INDEX IF NOT EXISTS idx_idcheck_user ON idcheck_requests (user_id, status)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_idcheck_status ON idcheck_requests (status, created)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_idcheck_rid ON idcheck_requests (rid)');
    set_setting('idc_schema', IDC_SCHEMA);
}
function idc_db(): PDO { idc_schema(); return site_db(); }

// ---------------------------------------------------------------- Ablage
function idc_dir(): string {
    $d = IDC_DIR;
    if (!is_dir($d)) { $old = umask(0077); @mkdir($d, 0700, true); umask($old); }
    @chmod($d, 0700);
    if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
    return $d;
}
function idc_valid_rid(string $rid): bool { return (bool)preg_match('/^[0-9a-f]{20}$/', $rid); }
function idc_path(string $file): string {
    if (!preg_match('/^[0-9a-f]{40}\.bin$/', $file)) throw new IdcError('Ungültiger Dateiname.', 500);
    return idc_dir() . '/' . $file;
}
/** Datei überschreiben (Zufall, gleiche Länge), auf die Platte schreiben, löschen. Auf SSDs/Journalen ist Überschreiben nicht sicher – deshalb verschlüsselt + Schlüssel weg. */
function idc_wipe_file(string $path): void {
    if (!is_file($path)) return;
    $n = (int)@filesize($path);
    $h = @fopen($path, 'r+b');
    if ($h) {
        $left = $n;
        while ($left > 0) { $c = min($left, 65536); fwrite($h, random_bytes($c)); $left -= $c; }
        fflush($h);
        if (function_exists('fsync')) @fsync($h);
        fclose($h);
    }
    @unlink($path);
}

// ---------------------------------------------------------------- Verschlüsselung (AES-256-GCM, eigener Schlüssel je Anfrage)
function idc_aad(string $rid, int $uid): string { return 'gn-idcheck-v1|' . $rid . '|' . $uid; }
function idc_encrypt(string $plain, string $key, string $aad): string {
    if (!function_exists('openssl_encrypt')) throw new IdcError('Verschlüsselung (OpenSSL) fehlt auf dem Server.', 503);
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if ($ct === false || strlen($tag) !== 16) throw new IdcError('Verschlüsseln fehlgeschlagen.', 500);
    return IDC_FILE_MAGIC . $iv . $tag . $ct;
}
function idc_decrypt(string $blob, string $key, string $aad): ?string {
    $m = strlen(IDC_FILE_MAGIC);
    if (strlen($blob) < $m + 28 || strncmp($blob, IDC_FILE_MAGIC, $m) !== 0) return null;
    $p = openssl_decrypt(substr($blob, $m + 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, $m, 12), substr($blob, $m + 12, 16), $aad);
    return $p === false ? null : $p;
}
/** Anfrage-Schlüssel (32 Byte) aus der Datenbank – nur mit dem Server-Schlüssel „idcheck“ lesbar */
/** Liegt die verschlüsselte Datei samt Schlüssel vor? (sonst in der Zentrale nur „ablehnen (Datei fehlt)“) */
function idc_file_ok(array $r): bool {
    try { $p = idc_path((string)$r['file']); } catch (Throwable $e) { return false; }
    if (!is_file($p) || idc_row_key($r) === null) return false;
    $h = @fopen($p, 'rb'); $m = $h ? (string)fread($h, strlen(IDC_FILE_MAGIC)) : ''; if ($h) fclose($h);
    return $m === IDC_FILE_MAGIC;
}
function idc_row_key(array $r): ?string {
    if ((string)$r['wkey'] === '') return null;
    $k = crypto_decrypt('idcheck', (string)$r['wkey']);
    $k = is_string($k) ? base64_decode($k, true) : false;
    return is_string($k) && strlen($k) === 32 ? $k : null;
}

// ---------------------------------------------------------------- Bild prüfen + neu erzeugen
/** Text-Wasserzeichen mit der eingebauten GD-Schrift (nur ASCII), hochskaliert auf ~70 % der Bildbreite, OBEN auf einem schmalen dunklen
 *  Band (höchstens ~9 % der Höhe: oben über dem Passbild, das auf Ausweisen erst bei ~20 % beginnt; die maschinenlesbare Zone unten bleibt frei) */
function idc_stamp(GdImage $im, string $text): void {
    $w = imagesx($im); $h = imagesy($im);
    $font = 5; $fw = imagefontwidth($font) * strlen($text); $fh = imagefontheight($font);
    $t = imagecreatetruecolor($fw + 4, $fh + 4);
    imagealphablending($t, false); imagesavealpha($t, true);
    imagefill($t, 0, 0, imagecolorallocatealpha($t, 0, 0, 0, 127));
    imagealphablending($t, true);
    imagestring($t, $font, 2, 2, $text, imagecolorallocatealpha($t, 255, 255, 255, 0));
    $tw = max(40, (int)round($w * 0.7)); $th = max(8, (int)round(($fh + 4) * $tw / ($fw + 4)));
    if ($th > $h / 16) { $th = max(8, (int)($h / 16)); $tw = (int)round(($fw + 4) * $th / ($fh + 4)); }
    $band = $th + (int)round($th * 0.4);
    imagealphablending($im, true);
    imagefilledrectangle($im, 0, 0, $w - 1, $band - 1, imagecolorallocatealpha($im, 0, 0, 0, 45));
    imagecopyresampled($im, $t, (int)(($w - $tw) / 2), (int)(($band - $th) / 2), 0, 0, $tw, $th, $fw + 4, $fh + 4);
    imagedestroy($t);
}
/** Hochgeladenes Bild prüfen und mit GD neu als JPEG erzeugen (ohne Metadaten) → JPEG-Bytes */
function idc_process_image(string $bytes): string {
    $n = strlen($bytes);
    if ($n === 0) throw new IdcError('Leere Datei.');
    if ($n > IDC_MAX_BYTES) throw new IdcError('Das Bild ist zu groß (höchstens ' . (IDC_MAX_BYTES / 1048576) . ' MB).', 413);
    $kind = upl_sniff($bytes);
    if (!in_array($kind, ['jpg', 'png', 'webp'], true)) throw new IdcError('Nur Bilder als JPEG, PNG oder WebP.', 415);
    if (!function_exists('imagecreatefromstring')) throw new IdcError('Bildbearbeitung (GD) fehlt auf dem Server.', 503);
    $info = @getimagesizefromstring($bytes);
    $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
    if (!$info || ($types[$info[2]] ?? '') !== $kind) throw new IdcError('Die Datei passt nicht zu ihrem Bildformat (beschädigt oder getarnt).', 415);
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < 200 || $h < 120) throw new IdcError('Das Bild ist zu klein, um etwas zu erkennen (mindestens 200 × 120 Pixel).');
    if ($w > IDC_MAX_SIDE || $h > IDC_MAX_SIDE || $w * $h > IDC_MAX_PIXELS) throw new IdcError('Das Bild hat zu viele Pixel.', 413);
    if ($kind === 'webp' && strlen($bytes) >= 21 && substr($bytes, 12, 4) === 'VP8X' && (ord($bytes[20]) & 0x02)) throw new IdcError('Animierte Bilder gehen nicht.', 415);
    upl_memory(512);
    try { $slot = upl_slot_take(); }
    catch (UplError $e) { throw new IdcError('Der Server ist gerade ausgelastet – bitte gleich noch einmal versuchen.', 503); }
    try {
        $im = @imagecreatefromstring($bytes);
        if (!$im || imagesx($im) !== $w || imagesy($im) !== $h) throw new IdcError('Das Bild ließ sich nicht lesen.');
        if (!imageistruecolor($im)) imagepalettetotruecolor($im);
        if ($kind === 'jpg') $im = upl_orient($im, upl_jpeg_orientation($bytes));
        $w = imagesx($im); $h = imagesy($im);
        $s = min(1.0, IDC_OUT_SIDE / max($w, $h));
        $nw = max(1, (int)round($w * $s)); $nh = max(1, (int)round($h * $s));
        $out = imagecreatetruecolor($nw, $nh);   // neue Fläche: Transparenz wird weiß, nichts aus der Datei wird übernommen außer Pixeln
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($im);
        idc_stamp($out, 'KOPIE - NUR ZUR ALTERSPRUEFUNG GHOSTNODE - ' . date('d.m.Y', idc_now()));
        ob_start();
        $ok = imagejpeg($out, null, 88);
        $jpg = (string)ob_get_clean();
        imagedestroy($out);
        if (!$ok || $jpg === '') throw new IdcError('Das Bild konnte nicht verarbeitet werden.', 500);
        return $jpg;
    } finally { upl_slot_release($slot); }
}

// ---------------------------------------------------------------- Abfragen
function idc_row(string $rid): ?array {
    if (!idc_valid_rid($rid)) return null;
    $st = idc_db()->prepare('SELECT * FROM idcheck_requests WHERE rid = ?');
    $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r && hash_equals((string)$r['rid'], $rid) ? $r : null;
}
function idc_open_for(int $uid): ?array {
    $st = idc_db()->prepare("SELECT * FROM idcheck_requests WHERE user_id = ? AND status IN ('open', 'deciding') ORDER BY id DESC");
    $st->execute([$uid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function idc_last_for(int $uid): ?array {
    $st = idc_db()->prepare('SELECT * FROM idcheck_requests WHERE user_id = ? ORDER BY id DESC');
    $st->execute([$uid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function idc_count_24h(int $uid): int {
    $st = idc_db()->prepare('SELECT COUNT(*) FROM idcheck_requests WHERE user_id = ? AND created > ?');
    $st->execute([$uid, idc_now() - 86400]);
    return (int)$st->fetchColumn();
}
function idc_open_list(): array {
    return idc_db()->query("SELECT id, rid, user_id, vrc_id, created, views, consent_ver FROM idcheck_requests WHERE status = 'open' ORDER BY created ASC")->fetchAll(PDO::FETCH_ASSOC);
}
function idc_open_count(): int { try { return (int)idc_db()->query("SELECT COUNT(*) FROM idcheck_requests WHERE status = 'open'")->fetchColumn(); } catch (Throwable $e) { return 0; } }
function idc_recent(int $n = 20): array {
    $st = idc_db()->prepare("SELECT rid, user_id, created, status, decided_at, decided_by, reason, valid_until FROM idcheck_requests WHERE status <> 'open' ORDER BY decided_at DESC, id DESC LIMIT " . max(1, min(200, $n)));
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function idc_expired(array $r): bool { return (int)$r['created'] < idc_now() - IDC_KEEP_DAYS * 86400; }

/** Stand für die Seite: VRChat-Verbindung + Verified 18+ (nx_web_age_state) */
/** Ist der Ausweis-Weg gerade geschlossen? '' = offen; sonst IDC_CLOSED (Video ist Pflicht, der lokale Auswerte-Dienst fehlt oder ist aus) */
function idc_closed_reason(): string {
    if (!function_exists('vc_available')) require_once __DIR__ . '/videocheck.php';
    return vc_available() ? '' : IDC_CLOSED;
}

function idc_age_state(int $uid): array { try { return nx_web_age_state($uid); } catch (Throwable $e) { return ['linked' => false]; } }

/** Warum kann dieses Konto gerade keine Anfrage stellen? '' = kann */
function idc_block_reason(?array $u): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (!empty($u['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if (nx_panic_on()) return 'Der 18+-Bereich ist gerade per Not-Aus (Panik) abgeschaltet – Ausweis-Prüfungen sind bis dahin gesperrt.';
    $uid = (int)$u['id'];
    $st = idc_age_state($uid);
    if (empty($st['linked'])) return 'Verbinde zuerst dein VRChat-Konto mit der Webseite – „Verified 18+“ hängt an deinem Nexus-Konto (VRChat-ID).';
    if (!vrc_session_ok(vrc_account($uid))) return 'Bitte zuerst bei VRChat neu anmelden (Dashboard → VRC Nexus) – deine VRChat-Sitzung ist abgelaufen.';
    if (!empty($st['banned'])) return 'Dein Nexus-Konto ist gesperrt.';
    if (!empty($st['verified'])) return 'Du bist schon „Verified 18+“ – eine Ausweis-Prüfung ist nicht nötig.';
    if (idc_open_for($uid)) return 'Du hast schon eine offene Anfrage – sie wird persönlich geprüft (höchstens ' . IDC_KEEP_DAYS . ' Tage).';
    if (idc_count_24h($uid) >= IDC_DAY_LIMIT) return 'Höchstens ' . IDC_DAY_LIMIT . ' Anfragen in 24 Stunden – bitte morgen noch einmal.';
    return '';
}

// ---------------------------------------------------------------- Benachrichtigung (internes Postfach)
function idc_notify(int $uid, string $subject, string $text): bool {
    if ($uid <= 0) return false;
    try {
        require_once __DIR__ . '/inbox.php';
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $raw = 'From: ' . $enc('GhostNode Ausweis-Prüfung') . ' <noreply@' . inbox_domain() . ">\r\n"
            . 'To: <' . inbox_address($uid) . ">\r\nSubject: " . $enc($subject) . "\r\nMessage-ID: <idc-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\n"
            . 'Date: ' . date('r', idc_now()) . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text));
        return inbox_deliver($raw, inbox_address($uid), idc_now()) === INBOX_EX_OK;
    } catch (Throwable $e) { return false; }   // Postfach fehlt: Stand steht trotzdem auf alter18.php
}
/**
 * Protokoll der Ausweis-Prüfung: Einzelheiten (Anfrage, Konto, Grund) NUR ins Ereignis-Log und – $admin – ins Audit-Log, beide als 18+
 * markiert (maskiert für alle ohne 18+-Sicht, nach Discord nur „🔞 ***“). Ins alte audit_log (für audit.view unmaskiert sichtbar) nur
 * „🔞 ***“ – ohne handelnde Person, Konto oder Grund.
 */
function idc_log(string $action, array $o = [], bool $admin = true): void {
    require_once __DIR__ . '/../core/logs.php';
    log_record_nsfw($action, $o, $admin);
}
function idc_owner_id(): int { try { $o = auth_account(); return $o ? (int)$o['id'] : 0; } catch (Throwable $e) { return 0; } }

// ---------------------------------------------------------------- Anfrage stellen
/** aus einem PHP-Upload ($_FILES): lesen, PHPs Zwischendatei sofort überschreiben + löschen, dann idc_submit() */
function idc_submit_upload(array $u, array $in, array $file, string $ip): array {
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    $tmp = (string)($file['tmp_name'] ?? '');
    $up = $tmp !== '' && is_uploaded_file($tmp);   // nur PHPs eigene Upload-Datei wird angefasst
    try {
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new IdcError('Das Bild ist zu groß (höchstens ' . (IDC_MAX_BYTES / 1048576) . ' MB).', 413);
        if ($err !== UPLOAD_ERR_OK || !$up) throw new IdcError('Upload fehlgeschlagen – bitte noch einmal versuchen.');
        if ((int)@filesize($tmp) > IDC_MAX_BYTES) throw new IdcError('Das Bild ist zu groß (höchstens ' . (IDC_MAX_BYTES / 1048576) . ' MB).', 413);
        $bytes = (string)file_get_contents($tmp, false, null, 0, IDC_MAX_BYTES + 1);
    } finally { if ($up && is_file($tmp)) idc_wipe_file($tmp); }   // Klartext-Zwischendatei sofort überschreiben + löschen
    return idc_submit($u, $in, $bytes, $ip);
}
/**
 * Anfrage anlegen. $in: consent=1 (Einwilligung), own=1 (eigener Ausweis), canvas=1 (im Browser bearbeitet) und – PFLICHT seit 2026-12-13 –
 * das Video: vc=1, vc_consent=1 (Art. 9 DSGVO, eigenes Häkchen), vc_task (Aufgabe vom Server), vc_frames (Einzelbilder) – siehe
 * inc/modules/videocheck.php. Ohne Video oder ohne Auswerte-Dienst wird nichts gespeichert.
 * → ['rid' => …, 'msg' => Text, 'video' => bool]. Wirft IdcError.
 */
function idc_submit(array $u, array $in, string $bytes, string $ip = ''): array {
    if (empty($in['consent'])) throw new IdcError('Bitte willige ein, dass die Kopie zur Altersprüfung gespeichert und von der Besitzerin oder einem RootAdmin angesehen wird.');
    if (empty($in['own'])) throw new IdcError('Bitte bestätige, dass es dein eigener Ausweis ist.');
    if (($in['canvas'] ?? '') !== '1') throw new IdcError('Bitte das Bild im Bearbeitungsfeld vorbereiten (JavaScript nötig) – nur das bearbeitete Bild wird hochgeladen.');
    if (idc_closed_reason() !== '') throw new IdcError(IDC_CLOSED, 503);   // 🎥 Video ist Pflicht – ohne Dienst kein Ausweis-Weg
    $why = idc_block_reason($u);
    if ($why !== '') throw new IdcError($why, 403);
    if (($in['vc'] ?? '') !== '1' || (string)($in['vc_task'] ?? '') === '' || (string)($in['vc_frames'] ?? '') === '') throw new IdcError(IDC_VC_NEEDED);
    if (empty($in['vc_consent'])) throw new IdcError(IDC_VC_CONSENT);
    $uid = (int)$u['id'];
    if (nw_rate_over('idc|' . $uid, 4)) throw new IdcError('Zu viele Versuche – bitte kurz warten.', 429);
    $jpg = idc_process_image($bytes);
    $bytes = '';
    $video = vc_prepare($u, $in);   // 🎥 Pflicht: Einwilligung, Aufgabe (einmalig), Einzelbilder – vor dem Speichern geprüft
    $st = idc_age_state($uid);
    $vid = strtolower((string)($st['vrc_id'] ?? ''));
    if (!nx_uid_ok($vid)) throw new IdcError('VRChat-Verbindung nicht gefunden.', 403);
    $lock = @fopen(idc_dir() . '/.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    try {
        if (($why = idc_block_reason($u)) !== '') throw new IdcError($why, 403);   // unter Sperre noch einmal (gleichzeitige Anfragen)
        $rid = bin2hex(random_bytes(10));
        $file = bin2hex(random_bytes(20)) . '.bin';   // ohne Bezug zu Konto oder Anfrage-Nummer
        $key = random_bytes(32);
        $blob = idc_encrypt($jpg, $key, idc_aad($rid, $uid));
        $jpg = '';
        $path = idc_path($file);
        $old = umask(0077);
        $okw = @file_put_contents($path . '.tmp', $blob, LOCK_EX);
        umask($old);
        if ($okw !== strlen($blob) || !@rename($path . '.tmp', $path)) { @unlink($path . '.tmp'); throw new IdcError('Speichern fehlgeschlagen.', 500); }
        @chmod($path, 0600);
        $ver = (string)($in['consent_ver'] ?? '') === (string)IDC_CONSENT_VER ? IDC_CONSENT_VER : 0;   // altes Formular (vor der neuen Fassung geladen) → nur Besitzerin
        idc_db()->prepare("INSERT INTO idcheck_requests (rid, user_id, vrc_id, created, status, method, file, wkey, size, consent_ver) VALUES (?, ?, ?, ?, 'open', ?, ?, ?, ?, ?)")
            ->execute([$rid, $uid, $vid, idc_now(), IDC_METHOD, $file, crypto_encrypt('idcheck', base64_encode($key)), strlen($blob), $ver]);
        // 🎥 Einzelbilder verschlüsselt an dieselbe Anfrage – scheitert das, wird die ganze Anfrage zurückgenommen (nie eine Kopie ohne Video)
        try { vc_store((int)idc_row($rid)['id'], $uid, $video); }
        catch (Throwable $e) {
            idc_wipe_file($path);
            idc_db()->prepare('DELETE FROM idcheck_requests WHERE rid = ?')->execute([$rid]);
            throw $e instanceof IdcError ? $e : new IdcError('Speichern fehlgeschlagen.', 500);
        }
        $video = true;
    } finally { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } }
    idc_log('Ausweis-Prüfung: Anfrage gestellt', ['actor_id' => $uid, 'actor' => (string)($u['username'] ?? ''), 'target' => '#' . $rid, 'detail' => 'wartet auf die Prüfung' . ($video ? ' · mit Video-Hilfe' : '')], false);
    idc_notify(idc_owner_id(), 'Neue Ausweis-Prüfung wartet', "Konto @" . ($u['username'] ?? '?') . " hat eine Ausweis-Kopie zur 18+-Prüfung hochgeladen.\n\n"
        . "Ansehen und entscheiden: Zentrale → Nexus & Apps → Ausweis-Prüfung (Besitzerin oder RootAdmin, Anmeldung mit 2FA).\n"
        . "Ohne Entscheidung wird das Bild nach " . IDC_KEEP_DAYS . " Tagen automatisch gelöscht.");
    return ['rid' => $rid, 'video' => (bool)$video, 'msg' => 'Hochgeladen und verschlüsselt. Die Besitzerin oder ein RootAdmin prüft deine Kopie' . ($video ? ' (mit Video-Hilfe)' : '') . ' persönlich – spätestens nach ' . IDC_KEEP_DAYS . ' Tagen wird ' . ($video ? 'alles' : 'sie') . ' gelöscht, mit oder ohne Entscheidung.'];
}

// ---------------------------------------------------------------- Löschen
/** Bild + Schlüssel einer Anfrage entfernen und neuen Stand setzen */
function idc_purge_file(array $r, string $status, array $set = []): void {
    require_once __DIR__ . '/videocheck.php';
    vc_purge_request($r);   // 🎥 Einzelbilder, Schlüssel und Ergebnis der Video-Hilfe gleich mit
    if ((string)$r['file'] !== '') { try { idc_wipe_file(idc_path((string)$r['file'])); } catch (Throwable $e) { /* ungültiger Name: nichts auf der Platte */ } }
    $cols = ['status' => $status, 'file' => '', 'wkey' => '', 'size' => 0] + $set;
    $sql = 'UPDATE idcheck_requests SET ' . implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($cols))) . ' WHERE id = ?';
    idc_db()->prepare($sql)->execute(array_merge(array_values($cols), [(int)$r['id']]));
}
/**
 * Atomar übernehmen: offen → „deciding“. Nur wer den Wechsel gewinnt (rowCount 1), entscheidet/löscht – Doppelklick, zwei Tabs,
 * Zurückziehen und die Aufgabe laufen so nie gleichzeitig auf derselben Anfrage.
 */
function idc_claim(array $r): bool {
    $st = idc_db()->prepare("UPDATE idcheck_requests SET status = 'deciding' WHERE id = ? AND status = 'open'");
    $st->execute([(int)$r['id']]);
    return $st->rowCount() === 1;
}
function idc_release(array $r): void { idc_db()->prepare("UPDATE idcheck_requests SET status = 'open' WHERE id = ? AND status = 'deciding'")->execute([(int)$r['id']]); }
const IDC_BUSY = 'Diese Anfrage wird gerade schon bearbeitet oder ist nicht mehr offen – bitte die Seite neu laden.';
/** Person zieht ihre offene Anfrage zurück → Bild sofort weg */
function idc_withdraw(array $u): string {
    $r = idc_open_for((int)$u['id']);
    if (!$r) throw new IdcError('Keine offene Anfrage.');
    if (!idc_claim($r)) throw new IdcError(IDC_BUSY, 409);
    idc_purge_file($r, 'withdrawn', ['decided_at' => idc_now(), 'decided_by' => 'selbst zurückgezogen']);
    idc_log('Ausweis-Prüfung: Anfrage zurückgezogen', ['actor_id' => (int)$u['id'], 'actor' => (string)($u['username'] ?? ''), 'target' => '#' . $r['rid'], 'detail' => 'Bild gelöscht'], false);
    return 'Zurückgezogen – die Kopie ist gelöscht.';
}
/** Kontolöschung: alle Bilder sofort weg, alle Einträge weg */
function idc_delete_user(int $uid): void {
    $st = idc_db()->prepare('SELECT * FROM idcheck_requests WHERE user_id = ?');
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) idc_purge_file($r, 'deleted');
    require_once __DIR__ . '/videocheck.php';
    vc_delete_user($uid);   // 🎥 auch Einträge der Video-Hilfe
    idc_db()->prepare('DELETE FROM idcheck_requests WHERE user_id = ?')->execute([$uid]);
}
/** Datenexport: nur Ergebnis-Daten, nie Bild, Dateiname oder Schlüssel */
function idc_export_user(int $uid): array {
    $st = idc_db()->prepare('SELECT rid, created, status, method, decided_at, decided_by, reason, valid_until FROM idcheck_requests WHERE user_id = ? ORDER BY id');
    $st->execute([$uid]);
    return array_map(fn($r) => ['request' => $r['rid'], 'created' => date('c', (int)$r['created']), 'status' => $r['status'], 'method' => $r['method'],
        'decided' => (int)$r['decided_at'] ? date('c', (int)$r['decided_at']) : null, 'reviewer' => $r['decided_by'], 'reason' => $r['reason'],
        'valid_until' => (int)$r['valid_until'] ? date('c', (int)$r['valid_until']) : null, 'image_stored' => $r['status'] === 'open'], $st->fetchAll(PDO::FETCH_ASSOC));
}

/** Aufgabe „idcheck“: offene Anfragen nach IDC_KEEP_DAYS Tagen löschen (+ Hinweis), alte Einträge und verwaiste Dateien entfernen */
function idc_task(): string {
    $db = idc_db();
    $st = $db->prepare("SELECT * FROM idcheck_requests WHERE status = 'open' AND created < ?");
    $st->execute([idc_now() - IDC_KEEP_DAYS * 86400]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!idc_claim($r)) continue;   // gerade in Bearbeitung (Entscheidung/Zurückziehen)
        idc_purge_file($r, 'expired', ['decided_at' => idc_now(), 'decided_by' => 'automatisch (' . IDC_KEEP_DAYS . ' Tage ohne Entscheidung)']);
        idc_notify((int)$r['user_id'], 'Deine Ausweis-Prüfung wurde gelöscht', "Deine hochgeladene Ausweis-Kopie wurde nach " . IDC_KEEP_DAYS . " Tagen ohne Entscheidung automatisch gelöscht.\n"
            . "Du kannst es auf der Webseite unter „18+ verifizieren“ erneut versuchen – oder dich über VRChat bestätigen (Mein Bereich → Verified 18+).");
            idc_log('Ausweis-Prüfung: nach ' . IDC_KEEP_DAYS . ' Tagen gelöscht', ['target' => '#' . $r['rid'], 'detail' => 'ohne Entscheidung, Bild gelöscht'], false);
        $n++;
    }
    // hängen gebliebene Übernahmen (Abbruch mitten in einer Entscheidung) – spätestens eine Stunde nach Ablauf
    $st = $db->prepare("SELECT * FROM idcheck_requests WHERE status = 'deciding' AND created < ?");
    $st->execute([idc_now() - IDC_KEEP_DAYS * 86400 - 3600]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { idc_purge_file($r, 'expired', ['decided_at' => idc_now(), 'decided_by' => 'automatisch (Bearbeitung abgebrochen)']); $n++; }
    // bestätigt, aber die Geräte-Freigabe kam nie (abgelehnt/abgelaufen): nach IDC_KEEP_DAYS Tagen „abgelaufen“ + Hinweis
    $st = $db->prepare("SELECT * FROM idcheck_requests WHERE status = 'approved' AND valid_until = 0 AND decided_at < ?");
    $st->execute([idc_now() - IDC_KEEP_DAYS * 86400]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $a = nx_uid_ok((string)$r['vrc_id']) ? nx_account((string)$r['vrc_id']) : null;
        if ($a && nx_verified18($a) && ($a['age_src'] ?? '') === 'manual') {   // doch noch eingetragen → Ablauf nachtragen
            $db->prepare('UPDATE idcheck_requests SET valid_until = ?, reason = ? WHERE id = ?')->execute([(int)$a['age_manual_until'], '', (int)$r['id']]);
            continue;
        }
        $db->prepare("UPDATE idcheck_requests SET status = 'expired', reason = ? WHERE id = ? AND status = 'approved' AND valid_until = 0")->execute(['Geräte-Freigabe nicht erteilt', (int)$r['id']]);
        idc_notify((int)$r['user_id'], 'Ausweis-Prüfung: nicht eingetragen', "Deine Ausweis-Prüfung wurde nicht abgeschlossen (die Bestätigung auf dem Gerät der Besitzerin blieb aus). Verified 18+ wurde nicht eingetragen.\n"
            . "Deine Kopie war schon gelöscht. Du kannst es unter „18+ verifizieren“ erneut versuchen oder dich über VRChat bestätigen.");
        idc_log('Ausweis-Prüfung: Geräte-Freigabe nicht erteilt', ['target' => '#' . $r['rid'], 'detail' => 'nicht eingetragen, als abgelaufen markiert'], false);
    }
    $db->prepare("DELETE FROM idcheck_requests WHERE status IN ('rejected', 'expired', 'withdrawn', 'deleted') AND decided_at < ?")->execute([idc_now() - IDC_PURGE_DAYS * 86400]);
    $db->prepare("DELETE FROM idcheck_requests WHERE status = 'approved' AND valid_until > 0 AND valid_until < ?")->execute([idc_now() - IDC_PURGE_DAYS * 86400]);   // Nachweis bis 90 Tage nach Ablauf der Freigabe
    // verwaiste Dateien (z. B. nach einem Absturz zwischen Schreiben und Eintragen) – nur ältere als eine Stunde
    $known = array_flip($db->query("SELECT file FROM idcheck_requests WHERE status IN ('open', 'deciding') AND file <> ''")->fetchAll(PDO::FETCH_COLUMN));
    $orph = 0;
    foreach (glob(idc_dir() . '/*') ?: [] as $f) {
        $b = basename($f);
        if (!preg_match('/^[0-9a-f]{40}\.bin(\.tmp)?$/', $b) || isset($known[$b])) continue;
        if ((int)@filemtime($f) < idc_now() - 3600) { idc_wipe_file($f); $orph++; }
    }
    require_once __DIR__ . '/videocheck.php';
    $vt = vc_task();   // 🎥 Video-Hilfe: offene Auswertungen, Reste ohne offene Anfrage
    set_setting('idc_task_last', (string)idc_now());
    return $n . ' abgelaufen gelöscht' . ($orph ? ', ' . $orph . ' verwaiste Dateien' : '') . ($vt !== '' ? ', ' . $vt : '');
}
/** gedrosselt (höchstens alle 5 Minuten) – auch beim Öffnen der Zentrale und von alter18.php, falls der Aufgabenplaner ruht */
function idc_task_maybe(): void {
    try { if ((int)setting('idc_task_last', '0') < idc_now() - 300) idc_task(); } catch (Throwable $e) { /* Seite läuft weiter */ }
}

// ---------------------------------------------------------------- Besitzerin/RootAdmin: prüfen, ansehen, entscheiden
/** abgelehnter Zugriff → protokollieren + IdcError 403 */
function idc_deny(?array $me, string $what, string $rid = ''): void {
    $why = !$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'weder Besitzerin noch RootAdmin');
    $key = 'idcdeny|' . (isset($me['id']) ? 'u' . (int)$me['id'] : client_ip());
    if (!nw_rate_over($key, 20)) idc_log('Ausweis-Prüfung: Zugriff abgelehnt', ['actor_id' => isset($me['id']) ? (int)$me['id'] : null, 'actor' => (string)($me['username'] ?? 'unbekannt'),
        'target' => $rid !== '' ? '#' . $rid : '', 'detail' => $what . ' – ' . $why, 'level' => 'warn', 'result' => 'abgelehnt']);
    throw new IdcError('Nur die Besitzerin und RootAdmins prüfen Ausweis-Kopien.', 403);
}
function idc_is_owner(?array $me): bool {
    if (!function_exists('nx_age_is_owner')) require_once __DIR__ . '/../admin/nexus_tabs.php';
    return nx_age_is_owner($me);
}
/** Die Besitzerin selbst (ältestes Administrator-Konto), nicht nur ein RootAdmin */
function idc_real_owner(?array $me): bool {
    if (!idc_is_owner($me)) return false;
    $o = auth_account();
    return $o !== null && (int)$o['id'] === (int)$me['id'];
}
/** Darf $me Kopie/Video DIESER Anfrage öffnen? Alte oder unbekannte Einwilligungs-Fassung → nur die Besitzerin. Zusätzlich gilt idc_need_owner(). */
function idc_may_open(?array $me, array $r): bool {
    return idc_is_owner($me) && ((int)($r['consent_ver'] ?? 0) >= IDC_CONSENT_VER || idc_real_owner($me));
}
function idc_need_consent(?array $me, array $r, string $what): void {
    if (idc_may_open($me, $r)) return;
    idc_log('Ausweis-Prüfung: Zugriff abgelehnt', ['actor_id' => (int)($me['id'] ?? 0) ?: null, 'actor' => (string)($me['username'] ?? 'unbekannt'), 'target' => '#' . $r['rid'],
        'detail' => $what . ' – ältere Einwilligung, nur Besitzerin', 'level' => 'warn', 'result' => 'abgelehnt']);
    throw new IdcError('Diese Anfrage wurde unter der früheren Einwilligung gestellt – öffnen und bestätigen kann sie nur die Besitzerin.', 403);
}
function idc_need_owner(?array $me, string $what, string $rid = '', bool $stepup = true): void {
    if (!idc_is_owner($me)) idc_deny($me, $what, $rid);
    if (!$stepup) return;
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/../admin/server_tab.php';
    if (!sv_stepup_ok($me)) throw new IdcError(twofa_admin_reason($me), 403);   // 🔐 2026-12-19: 2FA-Anmeldung statt erneuter Abfrage
    require_once __DIR__ . '/age18acc.php';
    if (!adult_mod_ok($me)) throw new IdcError('Dafür brauchst du das Recht „18+-Moderator“.', 403);
}
function idc_open_row(string $rid): array {
    $r = idc_row($rid);
    if (!$r || $r['status'] !== 'open') throw new IdcError('Diese Anfrage ist nicht (mehr) offen.', 404);
    if (idc_expired($r)) { idc_task(); throw new IdcError('Diese Anfrage ist abgelaufen und wurde gelöscht.', 404); }
    return $r;
}
/** Einmal-Link zum Ansehen erzeugen (an die Sitzung gebunden, IDC_VIEW_TTL Sekunden, ein Abruf) → Nonce */
function idc_view_token(?array $me, string $rid): string {
    idc_need_owner($me, 'Ansehen vorbereiten', $rid);
    idc_need_consent($me, idc_open_row($rid), 'Ansehen vorbereiten');
    $n = bin2hex(random_bytes(16));
    $v = array_filter((array)($_SESSION['idc_view'] ?? []), fn($x) => (int)($x['until'] ?? 0) > idc_now());
    $v[$rid] = ['n' => hash('sha256', $n), 'until' => idc_now() + IDC_VIEW_TTL];
    $_SESSION['idc_view'] = $v;
    return $n;
}
/**
 * Bild ausliefern (admin.php?idc_img=<rid>&n=<nonce>) → [HTTP-Code, Header, Inhalt]. Entschlüsselt nur im Speicher.
 * Nicht-Besitzerin/ohne Step-up/ohne gültigen Einmal-Link → 403, unbekannt/geschlossen → 404.
 */
function idc_image_response(?array $me, string $rid, string $nonce): array {
    $base = ['Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0', 'Pragma: no-cache', 'Expires: 0', 'X-Content-Type-Options: nosniff',
        "Content-Security-Policy: default-src 'none'; sandbox; frame-ancestors 'self'", 'Cross-Origin-Resource-Policy: same-origin', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, nofollow'];
    $fail = fn(int $c, string $t) => [$c, array_merge($base, ['Content-Type: text/plain; charset=utf-8']), $t];
    try {
        idc_need_owner($me, 'Bild ansehen', idc_valid_rid($rid) ? $rid : '');
        $v = $_SESSION['idc_view'][$rid] ?? null;
        unset($_SESSION['idc_view'][$rid]);   // ein Abruf – danach neu (Seite neu laden)
        if (!is_array($v) || (int)$v['until'] < idc_now() || !preg_match('/^[0-9a-f]{32}$/', $nonce) || !hash_equals((string)$v['n'], hash('sha256', $nonce)))
            throw new IdcError('Der Ansichts-Link ist abgelaufen – bitte die Seite neu laden.', 403);
        $r = idc_open_row($rid);
        idc_need_consent($me, $r, 'Bild ansehen');
        $key = idc_row_key($r);
        $blob = $key ? @file_get_contents(idc_path((string)$r['file'])) : false;
        $jpg = is_string($blob) && $key ? idc_decrypt($blob, $key, idc_aad($rid, (int)$r['user_id'])) : null;
        if ($jpg === null) throw new IdcError(IDC_FILE_GONE, 410);
        idc_db()->prepare('UPDATE idcheck_requests SET views = views + 1 WHERE id = ?')->execute([(int)$r['id']]);
            idc_log('Ausweis-Prüfung: Bild angesehen', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $rid, 'detail' => 'Konto #' . (int)$r['user_id'] . ' · Abruf ' . ((int)$r['views'] + 1), 'level' => 'warn']);
        return [200, array_merge($base, ['Content-Type: image/jpeg', 'Content-Disposition: inline', 'Content-Length: ' . strlen($jpg)]), $jpg];
    } catch (IdcError $e) { return $fail($e->http, $e->getMessage()); }
}

/** Funktion der prüfenden Person für „Prüfer:in“ */
function idc_who(array $me): string { return idc_real_owner($me) ? 'Besitzerin' : 'RootAdmin'; }

/** Gültige Tage für die Bestätigung (1–NX_MANUAL_MAX_DAYS, Standard: Höchstwert) */
function idc_days(array $in): int {
    $d = trim((string)($in['days'] ?? (string)NX_MANUAL_MAX_DAYS));
    if (!preg_match('/^\d{1,3}$/', $d) || (int)$d < 1 || (int)$d > NX_MANUAL_MAX_DAYS) throw new IdcError('Gültigkeit: 1 bis ' . NX_MANUAL_MAX_DAYS . ' Tage.');
    return (int)$d;
}
/** ✅ bestätigen → bestehender manueller Weg (admin_nexus_age_grant), danach Bild sofort löschen */
function idc_approve(?array $me, string $rid, array $in): string {
    idc_need_owner($me, 'bestätigen', $rid);
    if (nx_panic_on()) throw new IdcError('Not-Aus (Panik) ist an – solange werden keine 18+-Freigaben vergeben. Ablehnen geht.', 423);
    $r = idc_open_row($rid);
    idc_need_consent($me, $r, 'bestätigen');
    $days = idc_days($in);
    if (empty($in['confirm'])) throw new IdcError('Bitte bestätigen, dass du das Alter auf der Kopie selbst geprüft hast (mindestens 18 Jahre, Ausweis gültig).');
    if ((int)$r['views'] < 1) throw new IdcError('Bitte die Kopie zuerst ansehen – bestätigt wird nur, was du gesehen hast.', 409);
    if (!idc_claim($r)) throw new IdcError(IDC_BUSY, 409);
    try { return idc_approve_claimed($me, $r, $rid, $days); }
    catch (Throwable $e) { idc_release($r); throw $e; }   // nichts eingetragen → wieder offen (Bild bleibt, bis abgelehnt wird oder es abläuft)
}
function idc_approve_claimed(array $me, array $r, string $rid, int $days): string {
    $u = user_load((int)$r['user_id']);
    if (!$u) throw new IdcError('Das Konto gibt es nicht mehr.', 404);
    $acc = vrc_account((int)$r['user_id']);
    $vid = strtolower((string)($acc['vrc_id'] ?? ''));
    if ($vid === '' || !hash_equals((string)$r['vrc_id'], $vid)) throw new IdcError('Die VRChat-Verbindung des Kontos hat sich seit der Anfrage geändert – bitte ablehnen; die Person kann neu anfragen.', 409);
    if (!vrc_session_ok($acc)) throw new IdcError('Die VRChat-Sitzung des Kontos ist abgelaufen – die Person muss sich erst neu bei VRChat anmelden. Die Anfrage bleibt offen.', 409);
    nx_account_ensure($vid, (string)($acc['display_name'] ?? ''), 'Ausweis-Prüfung');
    if (!function_exists('admin_nexus_age_grant')) require_once __DIR__ . '/../admin/nexus_tabs.php';
    $note = 'Nachweis per Upload geprüft am ' . date('d.m.Y', idc_now()) . ', Anfrage #' . substr($rid, 0, 8);   // neutral, ohne „Ausweis“
    try { $msg = admin_nexus_age_grant($me, ['vrc_id' => $vid, 'note' => $note, 'confirm' => '1', 'days' => (string)$days]); }
    catch (InvalidArgumentException $e) { throw new IdcError($e->getMessage(), 409); }
    $a = nx_account($vid);
    $until = $a && nx_verified18($a) && ($a['age_src'] ?? '') === 'manual' ? (int)$a['age_manual_until'] : 0;   // 0 = wartet auf die Geräte-Freigabe
    idc_purge_file($r, 'approved', ['decided_at' => idc_now(), 'decided_by' => idc_who($me) . ' (' . user_label($me) . ')', 'valid_until' => $until, 'reason' => $until ? '' : 'wartet auf Geräte-Freigabe']);
    idc_log('Ausweis-Prüfung: 18+ bestätigt', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $rid,
        'detail' => 'Konto #' . (int)$r['user_id'] . ' · ' . $days . ' Tage · ' . ($until ? 'bis ' . date('d.m.Y', $until) : 'wartet auf Geräte-Freigabe') . ' · Bild gelöscht', 'level' => 'warn']);
    idc_notify((int)$r['user_id'], 'Ausweis-Prüfung: 18+ bestätigt', $until
        ? (idc_real_owner($me) ? 'Die Besitzerin' : 'Ein RootAdmin') . " hat deine Ausweis-Kopie geprüft: Verified 18+ gilt bis " . date('d.m.Y', $until) . ".\nDie Kopie ist gelöscht. NSFW schaltest du selbst in der App oder in Nexus Web ein."
        : (idc_real_owner($me) ? 'Die Besitzerin' : 'Ein RootAdmin') . " hat deine Ausweis-Kopie geprüft. Verified 18+ wird eingetragen, sobald die Besitzerin es auf ihrem Gerät bestätigt hat.\nDie Kopie ist gelöscht.");
    return $msg . ' · Die Ausweis-Kopie ist gelöscht.';
}
/** ❌ ablehnen (mit Grund) → Bild sofort löschen, Hinweis an das Konto */
function idc_reject(?array $me, string $rid, array $in): string {
    idc_need_owner($me, 'ablehnen', $rid);
    $r = idc_open_row($rid);
    $why = trim((string)preg_replace('/\s+/u', ' ', (string)($in['reason'] ?? '')));
    if (mb_strlen($why) < 5 || mb_strlen($why) > 300) throw new IdcError('Bitte einen kurzen Grund angeben (5 bis 300 Zeichen) – die Person sieht ihn.');
    if (preg_match('~data:[a-z]+/|base64,|[A-Za-z0-9+/=]{120,}|\b\d{1,2}\.\d{1,2}\.\d{2,4}\b|\b\d{4}-\d{2}-\d{2}\b~i', $why) || preg_match('~[A-Z0-9]{9,}~', $why))
        throw new IdcError('Nur einen Grund – keine Ausweisdaten (kein Datum, keine Ausweis- oder Zugangsnummer) in den Text.');
    if (!idc_claim($r)) throw new IdcError(IDC_BUSY, 409);
    idc_purge_file($r, 'rejected', ['decided_at' => idc_now(), 'decided_by' => idc_who($me) . ' (' . user_label($me) . ')', 'reason' => $why]);
    idc_log('Ausweis-Prüfung: abgelehnt', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $rid, 'detail' => 'Konto #' . (int)$r['user_id'] . ' · ' . $why . ' · Bild gelöscht', 'level' => 'warn']);
    idc_notify((int)$r['user_id'], 'Ausweis-Prüfung: nicht bestätigt', (idc_real_owner($me) ? 'Die Besitzerin' : 'Ein RootAdmin') . " konnte dein Alter mit der hochgeladenen Kopie nicht bestätigen.\nGrund: " . $why . "\n\nDie Kopie ist gelöscht. Du kannst es unter „18+ verifizieren“ erneut versuchen oder dich über VRChat bestätigen.");
    return 'Abgelehnt – die Ausweis-Kopie ist gelöscht, die Person bekommt den Grund.';
}
