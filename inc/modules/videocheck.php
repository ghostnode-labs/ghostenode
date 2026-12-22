<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🎥 Video-Hilfe zur 18+-Prüfung per Ausweis-Upload (Besitzerin 2026-12-11) – NUR eine Hilfe, NIE eine automatische Freigabe.
 *
 * Ablauf
 *  1. alter18.php: nach dem Ausweis-Bild PFLICHT (Besitzerin 2026-12-13, vorher optional) – eigene, ausdrückliche Einwilligung (Art. 9 Abs. 2
 *     lit. a DSGVO, biometrische Daten), getrennt vom Häkchen für die Ausweis-Kopie; idc_submit nimmt ohne Video nichts an.
 *     Der Server vergibt je Aufnahme eine zufällige Aufgabe (3 verschiedene aus: Kopf links, rechts, nach oben, nach unten) mit zufälligen
 *     Einsatzfenstern (vc_task_new), gültig VC_TASK_TTL Sekunden, nur einmal (an Sitzung + Konto gebunden), höchstens VC_TASK_DAY je Konto
 *     in 24 Stunden (Tabelle idcheck_vctask; die Zahl steht an der Video-Zeile). Der Browser (assets/js/alter18.js, getUserMedia) nimmt
 *     ca. 7 Sekunden auf und schickt statt einer Videodatei 10–20 JPEG-Einzelbilder (≤ 640 px, alle VC_STEP_MS, Zeitstempel in ms – vom
 *     Browser, also nur ein Hinweis) zusammen mit der Ausweis-Kopie. Im Browser
 *     wird nichts gespeichert (nur Arbeitsspeicher, Kamera wird gleich nach der Aufnahme ausgeschaltet). Ohne Video: kein Upload.
 *  2. Ablage wie die Ausweis-Kopie (inc/modules/idcheck.php): jedes Bild mit GD neu kodiert (ohne Metadaten), alle zusammen SOFORT mit
 *     AES-256-GCM verschlüsselt, eigener Zufallsschlüssel je Anfrage, nur verschlüsselt (crypto_key('idcheck')) in der Datenbank; Datei
 *     v<zufall>.bin in IDC_DIR (0600, nicht im Backup). Gelöscht mit der Ausweis-Kopie: nach der Entscheidung sofort, ohne Entscheidung
 *     nach IDC_KEEP_DAYS Tagen, beim Zurückziehen und bei Kontolöschung (idc_purge_file → vc_purge_request).
 *  3. Auswertung LOKAL auf dem Server (server/libexec/ghostnode-videocheck.py als gehärteter systemd-Dienst ohne Netz und ohne
 *     Schreibrechte, Unix-Socket VC_SOCK): PHP entschlüsselt nur im Speicher und schickt Ausweis-Bild + Einzelbilder über den Socket.
 *     Zurück kommen nur Zahlen/Flags und das Alter in Jahren (nie das Geburtsdatum, nie Gesichtsmerkmale) – vc_clean_result() lässt nur
 *     bekannte Felder durch. Läuft direkt nach dem Hochladen (nach fastcgi_finish_request), sonst in der Aufgabe „idcheck“ oder per
 *     Knopf in der Zentrale. Fehlt der Dienst (z. B. Plesk), ist der Ausweis-Weg geschlossen (IDC_CLOSED) – dann nur über VRChat.
 *  4. Zentrale → 🪪 Ausweis-Prüfung (Besitzerin und RootAdmins; alte Einwilligung: nur Besitzerin): Ergebnis-Karte mit Ampel und Klartext, Einzelbilder nur nach Step-up über
 *     einen Einmal-Link (vc_image_response, im Speicher zu einem Übersichtsbild zusammengesetzt). Bestätigen bleibt der bestehende Weg.
 *
 * Eigene Umsetzung für GhostNode Labs. Tabelle additiv beim ersten Gebrauch (SQLite + MySQL/MariaDB), Protokoll über idc_log (18+-markiert).
 */
require_once __DIR__ . '/idcheck.php';

if (!defined('VC_SOCK')) define('VC_SOCK', (string)(getenv('GN_VIDEOCHECK_SOCK') ?: '/run/ghostnode-videocheck.sock'));
if (!defined('VC_APACHE_CONF')) define('VC_APACHE_CONF', (string)(getenv('GN_APACHE_SEC_CONF') ?: '/etc/apache2/conf-enabled/ghostnode-security.conf'));
const VC_SCHEMA = '2';
const VC_FRAMES_MIN = 10;
const VC_FRAMES_MAX = 20;
const VC_TASK_LEN = 3;                // Bewegungen je Aufgabe
const VC_TASK_DAY = 3;                // Aufgaben je Konto in 24 Stunden (dauerhaft gezählt, Tabelle idcheck_vctask)
const VC_STEP_MS = 400;               // Abstand der Einzelbilder (Browser)
const VC_FRAME_MAX_BYTES = 300 * 1024;
const VC_FRAME_MAX_SIDE = 640;
const VC_FIELD_MAX = 9 * 1048576;     // Feld vc_frames (JSON mit Base64)
const VC_TASK_TTL = 600;              // Aufgabe gilt 10 Minuten (Zeit für Schwärzen + Aufnahme), nur einmal
const VC_TIMEOUT = 75;                // Sekunden für eine Auswertung
const VC_TRIES = 3;
const VC_FILE_MAGIC = 'GNVCF1';
const VC_MOVES = ['left' => ['⬅', 'Kopf nach links drehen'], 'right' => ['➡', 'Kopf nach rechts drehen'], 'up' => ['⬆', 'Kopf nach oben neigen'], 'down' => ['⬇', 'Kopf nach unten neigen']];
const VC_MOVES_ASCII = ['left' => 'LINKS', 'right' => 'RECHTS', 'up' => 'HOCH', 'down' => 'RUNTER'];   // für das Übersichtsbild (GD-Schrift nur ASCII)
const VC_AMPEL = ['gruen' => ['🟢', 'passt'], 'gelb' => ['🟡', 'unsicher'], 'rot' => ['🔴', 'passt nicht']];
const VC_SRC = ['mrz' => 'maschinenlesbare Zone – Lesefehler unwahrscheinlich, Echtheit nicht geprüft', 'label' => 'Datum neben „Geburtstag“ gelesen', 'earliest' => 'frühestes Datum auf der Kopie (nur Hinweis)', 'none' => 'nicht sicher lesbar'];
const VC_ERR = ['kurz' => 'Anfrage unvollständig', 'kopf' => 'Anfrage ungültig', 'aufgabe' => 'Aufgabe ungültig', 'ausweis' => 'Ausweis-Bild fehlt', 'bilder' => 'Einzelbilder ungültig',
    'gross' => 'zu groß', 'dekodieren' => 'Bild nicht lesbar', 'modell' => 'Modelle fehlen oder sind verändert (ghostnode update)', 'speicher' => 'zu wenig Arbeitsspeicher',
    'intern' => 'interner Fehler des Dienstes', 'dienst' => 'Dienst nicht erreichbar', 'antwort' => 'unerwartete Antwort des Dienstes', 'unlesbar' => 'Ergebnis nicht mehr lesbar', 'selbsttest' => 'Selbsttest fehlgeschlagen'];

// ---------------------------------------------------------------- Schema
function vc_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('vc_schema', '0') === VC_SCHEMA && in_array('idcheck_video', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS idcheck_video (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        req_id      INTEGER NOT NULL DEFAULT 0,
        user_id     INTEGER NOT NULL DEFAULT 0,
        created     INTEGER NOT NULL DEFAULT 0,
        task        TEXT NOT NULL DEFAULT '',
        nframes     INTEGER NOT NULL DEFAULT 0,
        file        TEXT NOT NULL DEFAULT '',
        wkey        TEXT NOT NULL DEFAULT '',
        size        INTEGER NOT NULL DEFAULT 0,
        status      TEXT NOT NULL DEFAULT 'stored',
        tries       INTEGER NOT NULL DEFAULT 0,
        err         TEXT NOT NULL DEFAULT '',
        result      TEXT NOT NULL DEFAULT '',
        analysed_at INTEGER NOT NULL DEFAULT 0,
        views       INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_idcheck_video_req ON idcheck_video (req_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_idcheck_video_status ON idcheck_video (status)');
    // v2: Zahl der geholten Aufgaben an der Video-Zeile (additiv) + dauerhafte Zählung der Aufgaben je Konto
    try { $db->query('SELECT fetches FROM idcheck_video WHERE 1 = 0')->fetchAll(); }
    catch (Throwable $e) { $db->exec('ALTER TABLE idcheck_video ADD COLUMN fetches INTEGER NOT NULL DEFAULT 0'); }
    vc_migrate_v2($db);
    $db->exec("CREATE TABLE IF NOT EXISTS idcheck_vctask (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id     INTEGER NOT NULL DEFAULT 0,
        created     INTEGER NOT NULL DEFAULT 0
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_idcheck_vctask_user ON idcheck_vctask (user_id, created)');
    set_setting('vc_schema', VC_SCHEMA);
}
/** v2: Ergebnisse nur noch verschlüsselt („vr1:“) – ältere Klartext-Ergebnisse leeren (Bilder bleiben, „Jetzt auswerten“ geht wieder) */
function vc_migrate_v2(PDO $db): int {
    return (int)$db->exec("UPDATE idcheck_video SET result = '', status = CASE WHEN status = 'done' THEN 'stored' ELSE status END, tries = 0 WHERE result <> '' AND result NOT LIKE 'vr1:%'");
}
function vc_db(): PDO { vc_schema(); return idc_db(); }

// ---------------------------------------------------------------- Not-Aus frisch aus der Datenbank
/** Not-Aus (Panik) ohne den Zwischenspeicher von setting() – eine Auswertung dauert bis zu VC_TIMEOUT Sekunden, ein anderer Prozess kann ihn
 *  inzwischen eingeschaltet haben. Schlüsselspalte wie in inc/core/site.php (settings.key, die DB-Schicht übersetzt für MySQL). Fehler → Panik. */
function vc_panic_fresh(): bool {
    try {
        $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?');
        $st->execute(['discord_nsfw_off']);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v === '1';
    } catch (Throwable $e) { return true; }   // im Zweifel nicht auswerten
}

// ---------------------------------------------------------------- Dienst
/** Steht die Auswertung zur Verfügung? (Socket vorhanden, Kamera für alter18.php in Apache freigegeben, nicht abgeschaltet) */
function vc_available(): bool { return vc_unavailable_reason() === ''; }
/** Warum gibt es kein Video-Angebot? '' = verfügbar */
function vc_unavailable_reason(): string {
    if (setting('vc_off', '0') === '1') return 'abgeschaltet mit ghostnode videocheck aus';
    if (!vc_camera_allowed()) return 'Apache erlaubt die Kamera für alter18.php nicht (Permissions-Policy) – ghostnode update stellt das um';
    if (isset($GLOBALS['__vc_transport'])) return '';   // Tests: Attrappe
    return @filetype(VC_SOCK) === 'socket' ? '' : 'der lokale Auswerte-Dienst ist auf diesem Server nicht eingerichtet (unter Plesk nicht möglich; auf dem Root-Server richtet ghostnode update ihn ein)';
}
/** Apache-Einstellung der Webseite: setzt sie Permissions-Policy, muss es die Kamera-Ausnahme für alter18.php geben (sonst blockiert der Browser) */
function vc_camera_allowed(): bool {
    $f = VC_APACHE_CONF;
    if (!@is_file($f) || !@is_readable($f)) return true;   // kein Apache mit GhostNode-Einstellung (Kopfzeile kommt dann nur aus PHP, siehe alter18.php)
    $c = (string)@file_get_contents($f, false, null, 0, 65536);
    return stripos($c, 'Permissions-Policy') === false || strpos($c, 'camera=(self)') !== false;
}
/** Anfrage an den Dienst schicken → Antwort (eine JSON-Zeile). Wirft IdcError('dienst'). */
function vc_transport(string $payload): string {
    if (isset($GLOBALS['__vc_transport']) && is_callable($GLOBALS['__vc_transport'])) return (string)($GLOBALS['__vc_transport'])($payload);
    $s = @stream_socket_client('unix://' . VC_SOCK, $no, $err, 5);
    if (!$s) throw new IdcError('dienst', 503);
    try {
        stream_set_timeout($s, VC_TIMEOUT);
        $off = 0; $n = strlen($payload);
        while ($off < $n) {
            $w = @fwrite($s, substr($payload, $off, 65536));
            if ($w === false || $w === 0) throw new IdcError('dienst', 503);
            $off += $w;
        }
        @stream_socket_shutdown($s, STREAM_SHUT_WR);
        $out = '';
        $until = time() + VC_TIMEOUT;
        while (!feof($s) && strlen($out) < 65536 && time() <= $until) {
            $c = fread($s, 8192);
            if ($c === false) break;
            if ($c === '' && !empty(stream_get_meta_data($s)['timed_out'])) break;
            $out .= $c;
        }
        return $out;
    } finally { fclose($s); }
}
/** Selbsttest über den Socket (Modelle + Tesseract), höchstens alle 10 Minuten → ['ok' => bool, 'ocr' => bool, 'err' => …] */
function vc_ping(bool $fresh = false): array {
    $c = json_decode(setting('vc_ping', ''), true);
    if (!$fresh && is_array($c) && (int)($c['at'] ?? 0) > idc_now() - 600) return $c;
    $r = ['ok' => false, 'ocr' => false, 'err' => 'dienst', 'at' => idc_now()];
    if (vc_available()) {
        try {
            $j = json_decode(trim(vc_transport("GNVC1 {\"ping\":1}\n")), true);
            if (is_array($j)) $r = ['ok' => !empty($j['ok']), 'ocr' => !empty($j['ocr']), 'err' => (string)preg_replace('/[^a-z]/', '', (string)($j['err'] ?? '')), 'at' => idc_now()];
        } catch (Throwable $e) { /* bleibt „dienst“ */ }
    }
    set_setting('vc_ping', json_encode($r));
    return $r;
}

// ---------------------------------------------------------------- Aufgabe (zufällig, kurz gültig, einmalig)
/** Wie viele Aufgaben hat das Konto in den letzten 24 Stunden geholt? (dauerhaft gezählt – Neu-Würfeln ist begrenzt und sichtbar) */
function vc_task_count(int $uid): int {
    $st = vc_db()->prepare('SELECT COUNT(*) FROM idcheck_vctask WHERE user_id = ? AND created > ?');
    $st->execute([$uid, idc_now() - 86400]);
    return (int)$st->fetchColumn();
}
/** Zufällige Einsatzfenster [[von, bis], …] in ms: nach 1 s Grundhaltung je Bewegung 1,2 s, Abstände zufällig (Server gibt sie vor) */
function vc_windows(int $n): array {
    $w = []; $t = 1000 + random_int(0, 6) * 100;
    for ($i = 0; $i < $n; $i++) { $w[] = [$t, $t + 1200]; $t += 1200 + random_int(4, 9) * 100; }
    return $w;
}
/** Neue Aufgabe für die Aufnahme → ['id', 'moves' => [a, b, c], 'win' => [[von, bis], …], 'steps' => [[Pfeil, Text], …], 'ttl', 'left'] */
function vc_task_new(?array $u): array {
    if (($why = idc_block_reason($u)) !== '') throw new IdcError($why, 403);
    if (!vc_available()) throw new IdcError(IDC_CLOSED, 503);
    if (nw_rate_over('vctask|' . (int)$u['id'], 8)) throw new IdcError('Zu viele Versuche – bitte kurz warten.', 429);
    $uid = (int)$u['id'];
    // erst eintragen, dann zählen (gleichzeitige Anfragen können die Grenze so nicht überholen); zu viele → eigene Zeile wieder weg
    $db = vc_db();
    $db->prepare('INSERT INTO idcheck_vctask (user_id, created) VALUES (?, ?)')->execute([$uid, idc_now()]);
    $mine = (int)$db->lastInsertId();
    if (vc_task_count($uid) > VC_TASK_DAY) {
        $db->prepare('DELETE FROM idcheck_vctask WHERE id = ?')->execute([$mine]);
        throw new IdcError('Höchstens ' . VC_TASK_DAY . ' Video-Aufgaben in 24 Stunden – bitte morgen noch einmal oder über VRChat bestätigen.', 429);
    }
    $keys = array_keys(VC_MOVES);
    for ($i = count($keys) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$keys[$i], $keys[$j]] = [$keys[$j], $keys[$i]]; }   // Fisher-Yates mit random_int
    $moves = array_slice($keys, 0, VC_TASK_LEN);
    $win = vc_windows(VC_TASK_LEN);
    $id = bin2hex(random_bytes(16));
    $_SESSION['vc_task'] = ['h' => hash('sha256', $id), 'moves' => $moves, 'win' => $win, 'until' => idc_now() + VC_TASK_TTL, 'uid' => $uid];
    return ['id' => $id, 'moves' => $moves, 'win' => $win, 'steps' => array_map(fn($m) => VC_MOVES[$m], $moves), 'ttl' => VC_TASK_TTL,
        'step' => VC_STEP_MS, 'left' => max(0, VC_TASK_DAY - vc_task_count($uid))];
}
/** Aufgabe einlösen (genau einmal) → ['moves' => […], 'win' => […]]. Wirft IdcError. */
function vc_task_take(array $u, string $id): array {
    $t = $_SESSION['vc_task'] ?? null;
    unset($_SESSION['vc_task']);   // einmalig – auch bei Fehlern
    if (!is_array($t) || !preg_match('/^[0-9a-f]{32}$/', $id) || !hash_equals((string)($t['h'] ?? ''), hash('sha256', $id)) || (int)($t['uid'] ?? 0) !== (int)$u['id'])
        throw new IdcError('Die Aufgabe für das Video ist ungültig – bitte das Video neu aufnehmen.');
    if ((int)$t['until'] < idc_now()) throw new IdcError('Die Aufgabe für das Video ist abgelaufen – bitte das Video neu aufnehmen.');
    $m = array_values((array)($t['moves'] ?? [])); $w = array_values((array)($t['win'] ?? []));
    if (count($m) !== VC_TASK_LEN || count(array_unique($m)) !== VC_TASK_LEN || array_diff($m, array_keys(VC_MOVES)) || count($w) !== VC_TASK_LEN)
        throw new IdcError('Die Aufgabe für das Video ist ungültig.');
    return ['moves' => $m, 'win' => array_map(fn($x) => [(int)$x[0], (int)$x[1]], $w)];
}
/** gespeicherte Aufgabe einer Video-Zeile → ['moves' => […], 'win' => […]] (JSON; ältere Zeilen: „a,b“) */
function vc_task_of(array $v): array {
    $j = json_decode((string)$v['task'], true);
    if (is_array($j)) return ['moves' => array_values(array_filter((array)($j['m'] ?? []), fn($m) => isset(VC_MOVES[$m]))), 'win' => (array)($j['w'] ?? [])];
    return ['moves' => array_values(array_filter(explode(',', (string)$v['task']), fn($m) => isset(VC_MOVES[$m]))), 'win' => []];
}

// ---------------------------------------------------------------- Einzelbilder prüfen + neu kodieren
/** ein Einzelbild (JPEG aus dem Canvas) prüfen und mit GD neu erzeugen → JPEG-Bytes ohne Metadaten */
function vc_process_frame(string $bytes): string {
    $n = strlen($bytes);
    if ($n < 200 || $n > VC_FRAME_MAX_BYTES) throw new IdcError('Ein Einzelbild des Videos ist zu groß oder leer.', 413);
    if (upl_sniff($bytes) !== 'jpg') throw new IdcError('Die Einzelbilder des Videos müssen JPEG sein.', 415);
    $info = @getimagesizefromstring($bytes);
    if (!$info || $info[2] !== IMAGETYPE_JPEG) throw new IdcError('Ein Einzelbild des Videos ist beschädigt.', 415);
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if (max($w, $h) > VC_FRAME_MAX_SIDE || min($w, $h) < 120) throw new IdcError('Die Einzelbilder des Videos haben eine ungültige Größe (höchstens ' . VC_FRAME_MAX_SIDE . ' px).', 415);
    $im = @imagecreatefromstring($bytes);
    if (!$im || imagesx($im) !== $w || imagesy($im) !== $h) throw new IdcError('Ein Einzelbild des Videos ließ sich nicht lesen.');
    $out = imagecreatetruecolor($w, $h);
    imagecopy($out, $im, 0, 0, 0, 0, $w, $h);
    imagedestroy($im);
    ob_start(); $ok = imagejpeg($out, null, 85); $jpg = (string)ob_get_clean();
    imagedestroy($out);
    if (!$ok || $jpg === '') throw new IdcError('Ein Einzelbild des Videos konnte nicht verarbeitet werden.', 500);
    return $jpg;
}
/**
 * Video-Teil einer Anfrage prüfen (vor dem Speichern): Einwilligung, Aufgabe, 10–15 Einzelbilder mit steigenden Zeitstempeln über
 * 3,5–9,5 Sekunden → ['moves', 'win', 'frames' => [[ms, jpg], …], 'fetches' (Aufgaben in 24 h)]. $in['vc_frames'] = JSON [{"t": ms, "d": base64}, …].
 */
function vc_prepare(array $u, array $in): array {
    if (empty($in['vc_consent'])) throw new IdcError(IDC_VC_CONSENT);
    if (!vc_available()) throw new IdcError(IDC_CLOSED, 503);
    $task = vc_task_take($u, (string)($in['vc_task'] ?? ''));
    $raw = (string)($in['vc_frames'] ?? '');
    if ($raw === '' || strlen($raw) > VC_FIELD_MAX) throw new IdcError('Die Einzelbilder des Videos fehlen oder sind zu groß.', 413);
    $list = json_decode($raw, true);
    if (!is_array($list) || !array_is_list($list) || count($list) < VC_FRAMES_MIN || count($list) > VC_FRAMES_MAX)
        throw new IdcError('Das Video braucht ' . VC_FRAMES_MIN . ' bis ' . VC_FRAMES_MAX . ' Einzelbilder – bitte neu aufnehmen.');
    $frames = []; $last = -1;
    upl_memory(512);
    foreach ($list as $f) {
        $t = $f['t'] ?? null; $d = $f['d'] ?? null;
        if (!is_int($t) || !is_string($d) || $t <= $last || $t > 15000) throw new IdcError('Die Zeitstempel des Videos sind ungültig – bitte neu aufnehmen.');
        $b = base64_decode($d, true);
        if ($b === false) throw new IdcError('Ein Einzelbild des Videos ist beschädigt.');
        $frames[] = [$t, vc_process_frame($b)];
        $last = $t;
    }
    $span = $frames[count($frames) - 1][0] - $frames[0][0];
    if ($span < 3500 || $span > 9500) throw new IdcError('Die Aufnahme muss etwa 6–8 Sekunden dauern – bitte neu aufnehmen.');
    return ['moves' => $task['moves'], 'win' => $task['win'], 'frames' => $frames, 'fetches' => vc_task_count((int)$u['id'])];
}

// ---------------------------------------------------------------- Ablage (verschlüsselt wie die Ausweis-Kopie)
function vc_aad(int $reqId, int $uid): string { return 'gn-idcheck-video-v1|' . $reqId . '|' . $uid; }
function vc_valid_file(string $f): bool { return (bool)preg_match('/^v[0-9a-f]{40}\.bin$/', $f); }
function vc_path(string $file): string {
    if (!vc_valid_file($file)) throw new IdcError('Ungültiger Dateiname.', 500);
    return idc_dir() . '/' . $file;
}
/** Einzelbilder → ein Block (JSON-Kopf + JPEGs) */
function vc_pack(array $frames): string {
    $head = ['t' => array_map(fn($f) => (int)$f[0], $frames), 'n' => array_map(fn($f) => strlen($f[1]), $frames)];
    return json_encode($head) . "\n" . implode('', array_map(fn($f) => $f[1], $frames));
}
/** Block → [[ms, jpg], …] oder null */
function vc_unpack(string $blob): ?array {
    $p = strpos($blob, "\n");
    if ($p === false || $p > 4096) return null;
    $h = json_decode(substr($blob, 0, $p), true);
    if (!is_array($h) || !is_array($h['t'] ?? null) || !is_array($h['n'] ?? null) || count($h['t']) !== count($h['n'])) return null;
    $off = $p + 1; $out = [];
    foreach ($h['n'] as $i => $n) {
        $n = (int)$n;
        if ($n <= 0 || $off + $n > strlen($blob)) return null;
        $out[] = [(int)$h['t'][$i], substr($blob, $off, $n)];
        $off += $n;
    }
    return $off === strlen($blob) ? $out : null;
}
/** unter der Sperre von idc_submit: verschlüsselt speichern (Datei + Zeile). Wirft IdcError (dann löscht idc_submit alles). */
function vc_store(int $reqId, int $uid, array $video): void {
    $key = random_bytes(32);
    $blob = vc_pack($video['frames']);
    $enc = VC_FILE_MAGIC . substr(idc_encrypt($blob, $key, vc_aad($reqId, $uid)), strlen(IDC_FILE_MAGIC));
    $blob = '';
    $file = 'v' . bin2hex(random_bytes(20)) . '.bin';
    $path = vc_path($file);
    $old = umask(0077);
    $okw = @file_put_contents($path . '.tmp', $enc, LOCK_EX);
    umask($old);
    if ($okw !== strlen($enc) || !@rename($path . '.tmp', $path)) { @unlink($path . '.tmp'); throw new IdcError('Speichern des Videos fehlgeschlagen.', 500); }
    @chmod($path, 0600);
    vc_db()->prepare("INSERT INTO idcheck_video (req_id, user_id, created, task, nframes, file, wkey, size, status, fetches) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'stored', ?)")
        ->execute([$reqId, $uid, idc_now(), json_encode(['m' => $video['moves'], 'w' => $video['win']]), count($video['frames']), $file, crypto_encrypt('idcheck', base64_encode($key)), strlen($enc), (int)($video['fetches'] ?? 0)]);
}
function vc_row_key(array $v): ?string {
    if ((string)$v['wkey'] === '') return null;
    $k = crypto_decrypt('idcheck', (string)$v['wkey']);
    $k = is_string($k) ? base64_decode($k, true) : false;
    return is_string($k) && strlen($k) === 32 ? $k : null;
}
/** Einzelbilder einer Video-Zeile nur im Speicher entschlüsseln → [[ms, jpg], …] oder null */
function vc_frames(array $v): ?array {
    try { $p = vc_path((string)$v['file']); } catch (Throwable $e) { return null; }
    $key = vc_row_key($v);
    $enc = $key ? @file_get_contents($p) : false;
    if (!is_string($enc) || strncmp($enc, VC_FILE_MAGIC, strlen(VC_FILE_MAGIC)) !== 0) return null;
    $plain = idc_decrypt(IDC_FILE_MAGIC . substr($enc, strlen(VC_FILE_MAGIC)), $key, vc_aad((int)$v['req_id'], (int)$v['user_id']));
    return $plain === null ? null : vc_unpack($plain);
}
/** Ausweis-Kopie einer Anfrage nur im Speicher entschlüsseln → JPEG oder null */
function vc_id_image(array $r): ?string {
    $key = idc_row_key($r);
    if (!$key) return null;
    try { $blob = @file_get_contents(idc_path((string)$r['file'])); } catch (Throwable $e) { return null; }
    return is_string($blob) ? idc_decrypt($blob, $key, idc_aad((string)$r['rid'], (int)$r['user_id'])) : null;
}

// ---------------------------------------------------------------- Abfragen
function vc_for_request(int $reqId): ?array {
    $st = vc_db()->prepare('SELECT * FROM idcheck_video WHERE req_id = ? ORDER BY id DESC');
    $st->execute([$reqId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
/**
 * Ergebnis verschlüsselt: Schlüssel je Video in einer eigenen Datei v….rk neben den Bildern (data/idcheck, NIE im Backup). In der Datenbank –
 * und damit in Datenbank-Backups – steht nur Chiffretext; mit dem Löschen der .rk-Datei ist er auch in alten Backups unlesbar.
 */
function vc_rk_path(array $v): string { return substr(vc_path((string)$v['file']), 0, -4) . '.rk'; }
function vc_result_aad(array $v): string { return 'gn-idcheck-video-result-v1|' . (int)$v['id'] . '|' . (int)$v['user_id']; }
/** Ergebnis verschlüsseln → [Chiffretext für die Datenbank, Schlüssel] – der Schlüssel wird erst NACH dem gespeicherten Ergebnis abgelegt */
function vc_result_seal(array $v, array $res): array {
    $k = random_bytes(32);
    return ['vr1:' . base64_encode(idc_encrypt(json_encode($res), $k, vc_result_aad($v))), $k];
}
/** Schlüsseldatei atomar ablegen (tmp + rename, 0600) */
function vc_rk_write(array $v, string $k): bool {
    $p = vc_rk_path($v);
    $old = umask(0077); $ok = @file_put_contents($p . '.tmp', $k, LOCK_EX); umask($old);
    if ($ok !== 32 || !@rename($p . '.tmp', $p)) { @unlink($p . '.tmp'); return false; }
    @chmod($p, 0600);
    return true;
}
function vc_result(array $v): ?array {
    $raw = (string)$v['result'];
    if (strncmp($raw, 'vr1:', 4) !== 0 || (string)$v['file'] === '') return null;
    try { $k = @file_get_contents(vc_rk_path($v)); } catch (Throwable $e) { return null; }
    $blob = base64_decode(substr($raw, 4), true);
    $j = is_string($k) && strlen($k) === 32 && is_string($blob) ? idc_decrypt($blob, $k, vc_result_aad($v)) : null;
    $r = $j !== null ? json_decode($j, true) : null;
    return is_array($r) ? $r : null;
}

// ---------------------------------------------------------------- Löschen (zusammen mit der Ausweis-Kopie)
function vc_wipe_row(array $v, string $status = 'deleted'): void {
    if ((string)$v['file'] !== '') { try { idc_wipe_file(vc_rk_path($v)); idc_wipe_file(vc_path((string)$v['file'])); } catch (Throwable $e) { /* ungültiger Name: nichts auf der Platte */ } }
    vc_db()->prepare("UPDATE idcheck_video SET status = ?, file = '', wkey = '', size = 0, result = '', err = '' WHERE id = ?")->execute([$status, (int)$v['id']]);
}
/** von idc_purge_file: Einzelbilder, Schlüssel und Ergebnis sofort weg (übrig bleibt nur „Video-Hilfe genutzt“) */
function vc_purge_request(array $r): void {
    $st = vc_db()->prepare("SELECT * FROM idcheck_video WHERE req_id = ? AND (file <> '' OR result <> '' OR status <> 'deleted')");
    $st->execute([(int)$r['id']]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) vc_wipe_row($v);
}
function vc_delete_user(int $uid): void {
    $st = vc_db()->prepare('SELECT * FROM idcheck_video WHERE user_id = ?');
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) vc_wipe_row($v);
    vc_db()->prepare('DELETE FROM idcheck_video WHERE user_id = ?')->execute([$uid]);
    vc_db()->prepare('DELETE FROM idcheck_vctask WHERE user_id = ?')->execute([$uid]);
}
/** Datenexport: nur ob die Video-Hilfe genutzt wurde und ob noch Bilder liegen – nie Bilder, Schlüssel, Werte */
function vc_export_user(int $uid): array {
    $st = vc_db()->prepare('SELECT v.created, v.status, v.nframes, r.rid FROM idcheck_video v LEFT JOIN idcheck_requests r ON r.id = v.req_id WHERE v.user_id = ? ORDER BY v.id');
    $st->execute([$uid]);
    return array_map(fn($v) => ['request' => (string)($v['rid'] ?? ''), 'created' => date('c', (int)$v['created']), 'frames' => (int)$v['nframes'],
        'frames_stored' => in_array($v['status'], ['stored', 'analysing', 'done', 'error'], true), 'evaluated' => $v['status'] === 'done'], $st->fetchAll(PDO::FETCH_ASSOC));
}

// ---------------------------------------------------------------- Auswertung
/** Antwort des Dienstes auf bekannte Felder und Typen beschränken (nichts sonst wird gespeichert – v. a. kein Datum) */
function vc_clean_result(array $j): array {
    $b = fn($k) => is_bool($j[$k] ?? null) ? $j[$k] : null;
    $i = fn($v, $lo, $hi) => is_int($v) && $v >= $lo && $v <= $hi ? $v : null;
    $f = fn($v) => (is_float($v) || is_int($v)) && $v >= -1 && $v <= 1 ? round((float)$v, 3) : null;
    $mv = fn($l) => array_values(array_slice(array_filter(is_array($l) ? $l : [], fn($x) => is_string($x) && isset(VC_MOVES[$x])), 0, 6));
    $r = ['v' => $i($j['v'] ?? null, 1, 99), 'frames' => $i($j['frames'] ?? null, 0, 50), 'one_face' => $i($j['one_face'] ?? null, 0, 50), 'multi_face' => $i($j['multi_face'] ?? null, 0, 50),
        'all_one_face' => $b('all_one_face'), 'timing_ok' => $b('timing_ok'), 'task' => $mv($j['task'] ?? []), 'task_ok' => $b('task_ok'), 'seen' => $mv($j['seen'] ?? []),
        'mirrored' => $b('mirrored'), 'base_ok' => $b('base_ok'), 'win_ok' => $b('win_ok'), 'same_person' => $b('same_person'), 'same_min' => $f($j['same_min'] ?? null), 'id_face' => $b('id_face'),
        'best' => $i($j['best'] ?? null, 0, 50), 'live_hint' => $b('live_hint'), 'ms' => $i($j['ms'] ?? null, 0, 600000), 'match' => null, 'age' => null];
    $m = $j['match'] ?? null;
    if (is_array($m) && $f($m['cos'] ?? null) !== null && isset(VC_AMPEL[$m['ampel'] ?? '']))
        $r['match'] = ['cos' => $f($m['cos']), 'pct' => $i($m['pct'] ?? null, 0, 100) ?? 0, 'ampel' => (string)$m['ampel']];
    $a = $j['age'] ?? null;
    if (is_array($a)) $r['age'] = ['years' => $i($a['years'] ?? null, 0, 130), 'adult' => is_bool($a['adult'] ?? null) ? $a['adult'] : null,
        'src' => isset(VC_SRC[$a['src'] ?? '']) ? (string)$a['src'] : 'none', 'conflict' => !empty($a['conflict']), 'doc_expired' => is_bool($a['doc_expired'] ?? null) ? $a['doc_expired'] : null];
    if (($r['age']['years'] ?? null) === null && $r['age']) $r['age']['adult'] = null;
    return $r;
}
/** Anfrage an den Dienst zusammensetzen (nur im Speicher) */
function vc_payload(array $task, string $idJpg, array $frames): string {
    $meta = ['task' => $task['moves'], 'win' => $task['win'], 'id' => strlen($idJpg), 'frames' => array_map(fn($f) => [(int)$f[0], strlen($f[1])], $frames)];
    return 'GNVC1 ' . json_encode($meta) . "\n" . $idJpg . implode('', array_map(fn($f) => $f[1], $frames));
}
/**
 * Video einer offenen Anfrage auswerten (atomar übernommen, höchstens VC_TRIES Versuche) → Video-Zeile danach.
 * Fehlt der Dienst: zurück auf „stored“ (später erneut). Ergebnis nur Zahlen/Flags/Alter in Jahren.
 */
function vc_analyse(array $r): ?array {
    $v = vc_for_request((int)$r['id']);
    if (!$v || !in_array($v['status'], ['stored', 'analysing', 'error'], true) || (string)$v['file'] === '') return $v;
    if (!in_array((string)$r['status'], ['open', 'deciding'], true)) return $v;
    if (vc_panic_fresh()) return $v;   // Not-Aus: keine 18+-Auswertung (bleibt „wartet“)
    $db = vc_db();
    $st = $db->prepare("UPDATE idcheck_video SET status = 'analysing', analysed_at = ?, tries = tries + 1 WHERE id = ? AND file <> '' AND tries < ? AND (status IN ('stored', 'error') OR (status = 'analysing' AND analysed_at < ?))");
    $st->execute([idc_now(), (int)$v['id'], VC_TRIES, idc_now() - 300]);
    if ($st->rowCount() !== 1) return vc_for_request((int)$r['id']);
    $set = function (string $status, string $err = '', string $res = '') use ($db, $v): bool {
        $u = $db->prepare("UPDATE idcheck_video SET status = ?, err = ?, result = ?, analysed_at = ? WHERE id = ? AND status = 'analysing'");
        $u->execute([$status, $err, $res, idc_now(), (int)$v['id']]);
        return $u->rowCount() === 1;
    };
    $panicBack = function () use ($db, $v) {   // Not-Aus: zurück auf „wartet“, zählt nicht als Versuch
        $db->prepare("UPDATE idcheck_video SET status = 'stored', err = '', result = '', tries = CASE WHEN tries > 0 THEN tries - 1 ELSE 0 END WHERE id = ? AND status = 'analysing'")->execute([(int)$v['id']]);
    };
    $id = null; $frames = null; $payload = '';
    try {
        if (vc_panic_fresh()) { $panicBack(); return vc_for_request((int)$r['id']); }
        $frames = vc_frames($v);
        $id = vc_id_image($r);
        if (!$frames || $id === null) { $set('error', 'dekodieren'); return vc_for_request((int)$r['id']); }
        $payload = vc_payload(vc_task_of($v), $id, $frames);
        $id = null; $frames = null;
        try { $out = vc_transport($payload); }
        catch (IdcError $e) { $set((int)$v['tries'] + 1 >= VC_TRIES ? 'error' : 'stored', 'dienst'); return vc_for_request((int)$r['id']); }
        $payload = '';
        $j = json_decode(trim($out), true);
        if (!is_array($j)) { $set('error', 'antwort'); return vc_for_request((int)$r['id']); }
        if (empty($j['ok'])) { $set('error', (string)preg_replace('/[^a-z]/', '', (string)($j['err'] ?? 'intern')) ?: 'intern'); return vc_for_request((int)$r['id']); }
        if (vc_panic_fresh()) { $panicBack(); return vc_for_request((int)$r['id']); }   // Not-Aus während der Auswertung → Ergebnis verwerfen
        $res = vc_clean_result($j);
        [$sealed, $rk] = vc_result_seal($v, $res);
        if (!$set('done', '', $sealed)) return vc_for_request((int)$r['id']);   // inzwischen gelöscht/entschieden → keine Schlüsseldatei
        if (!vc_rk_write($v, $rk)) { $db->prepare("UPDATE idcheck_video SET status = 'error', err = 'intern', result = '' WHERE id = ?")->execute([(int)$v['id']]); return vc_for_request((int)$r['id']); }
        $rk = '';
        idc_log('Ausweis-Prüfung: Video-Hilfe ausgewertet', ['target' => '#' . $r['rid'], 'detail' => 'ausgewertet'], false);   // keine Werte ins Protokoll
    } finally { $payload = ''; $id = null; $frames = null; }
    return vc_for_request((int)$r['id']);
}
/** nach dem Hochladen (Antwort schon gesendet) oder per Knopf: Video der Anfrage $rid auswerten, Fehler still */
function vc_analyse_rid(string $rid): void {
    try { $r = idc_row($rid); if ($r && vc_available()) vc_analyse($r); } catch (Throwable $e) { /* später: Aufgabe „idcheck“ */ }
}

/** Teil der Aufgabe „idcheck“: offene Auswertungen (höchstens 2 je Lauf), hängengebliebene zurücksetzen, Waisen entfernen */
function vc_task(): string {
    $db = vc_db();
    $n = 0; $orph = 0;
    // Bilder ohne offene Anfrage (Absturz zwischen Entscheidung und Löschen) → sofort weg
    foreach ($db->query("SELECT v.*, r.status AS rstatus FROM idcheck_video v LEFT JOIN idcheck_requests r ON r.id = v.req_id WHERE v.file <> '' OR v.result <> ''")->fetchAll(PDO::FETCH_ASSOC) as $v)
        if (!in_array((string)($v['rstatus'] ?? ''), ['open', 'deciding'], true)) { vc_wipe_row($v); $orph++; }
    $db->exec('DELETE FROM idcheck_video WHERE req_id NOT IN (SELECT id FROM idcheck_requests)');
    $db->prepare('DELETE FROM idcheck_vctask WHERE created < ?')->execute([idc_now() - 86400]);   // Zählung der Aufgaben gilt nur 24 Stunden
    if (vc_available() && !vc_panic_fresh()) {   // Not-Aus frisch aus der Datenbank
        $st = $db->prepare("SELECT r.* FROM idcheck_video v JOIN idcheck_requests r ON r.id = v.req_id WHERE r.status = 'open' AND v.file <> '' AND v.tries < ? AND (v.status = 'stored' OR (v.status = 'analysing' AND v.analysed_at < ?)) ORDER BY v.id LIMIT 2");
        $st->execute([VC_TRIES, idc_now() - 300]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { vc_analyse($r); $n++; }
    }
    $known = array_flip($db->query("SELECT file FROM idcheck_video WHERE file <> ''")->fetchAll(PDO::FETCH_COLUMN));
    foreach (glob(idc_dir() . '/v*') ?: [] as $f) {
        $b = basename($f);
        if (!preg_match('/^(v[0-9a-f]{40})\.(bin|bin\.tmp|rk|rk\.tmp)$/', $b, $mm) || isset($known[$mm[1] . '.bin'])) continue;
        if ((int)@filemtime($f) < idc_now() - 3600) { idc_wipe_file($f); $orph++; }
    }
    return ($n ? $n . ' Video ausgewertet' : '') . ($orph ? ($n ? ', ' : '') . $orph . ' Video-Reste gelöscht' : '');
}

// ---------------------------------------------------------------- Zentrale: Klartext + Einzelbilder
/** Ergebnis → Zeilen für die Karte [[Symbol, Text, Klasse], …] und Kurzfassung */
function vc_summary(array $res): array {
    $rows = [];
    $m = $res['match'] ?? null;
    if ($m) { [$ic, $txt] = VC_AMPEL[$m['ampel']]; $rows[] = [$ic, 'Gesicht ' . $txt . ' (' . (int)$m['pct'] . ' %)', $m['ampel']]; }
    elseif (!empty($res['one_face'])) $rows[] = ['⚪', 'Kein Gesicht auf der Ausweis-Kopie gefunden – Abgleich nicht möglich', 'gelb'];
    else $rows[] = ['⚪', 'Im Video wurde kein Gesicht gefunden – Abgleich nicht möglich', 'rot'];
    $live = !empty($res['live_hint']);
    $why = [];
    if (empty($res['task_ok'])) $why[] = !empty($res['mirrored']) ? 'Bewegungen spiegelverkehrt' : (($res['win_ok'] ?? null) === false ? 'Bewegungen nicht in den vorgegebenen Zeitfenstern' : 'Aufgabe nicht erkannt');
    if (empty($res['all_one_face'])) $why[] = !empty($res['multi_face']) ? 'mehrere Gesichter im Bild' : 'nicht in jedem Bild ein Gesicht';
    if (empty($res['same_person'])) $why[] = 'nicht sicher dieselbe Person in allen Bildern';
    if (empty($res['timing_ok'])) $why[] = 'Aufnahmedauer ungewöhnlich';
    $rows[] = [$live ? '✔' : '✖', 'Aufgabe ' . ($live ? 'erfüllt' : 'nicht erfüllt') . ' (Hinweis' . ($why ? ': ' . implode(', ', $why) : ', kein Beweis für eine lebende Person') . ')', $live ? 'gruen' : 'rot'];
    $a = $res['age'] ?? null;
    if ($a && $a['years'] !== null) {
        $rows[] = [$a['adult'] ? '✔' : '✖', 'Geburtsdatum ergibt ' . (int)$a['years'] . ' Jahre (' . VC_SRC[$a['src']] . ')' . ($a['conflict'] ? ' – ⚠ widersprüchliche Daten auf der Kopie' : ''),
            !$a['adult'] ? 'rot' : ($a['conflict'] || $a['src'] !== 'mrz' ? 'gelb' : 'neutral')];   // MRZ nie grün: Lesefehler unwahrscheinlich, Echtheit nicht geprüft
    } else $rows[] = ['?', 'Geburtsdatum: unsicher – bitte selbst lesen' . (!empty($a['conflict']) ? ' (mehrere Daten gefunden)' : ''), 'gelb'];
    if (($a['doc_expired'] ?? null) === true) $rows[] = ['✖', 'Ausweis laut maschinenlesbarer Zone abgelaufen', 'rot'];
    // Kurzfassung: „Gesicht passt (92 %), Aufgabe erfüllt (Hinweis), Geburtsdatum ergibt 23 Jahre“
    $short = ($m ? 'Gesicht ' . VC_AMPEL[$m['ampel']][1] . ' (' . (int)$m['pct'] . ' %)' : 'Gesicht: kein Abgleich') . ', Aufgabe ' . ($live ? 'erfüllt' : 'nicht erfüllt') . ' (Hinweis)'
        . ', ' . ($a && $a['years'] !== null ? 'Geburtsdatum ergibt ' . (int)$a['years'] . ' Jahre' : 'Geburtsdatum unsicher');
    return ['rows' => $rows, 'short' => $short];
}
/** Einmal-Link für das Übersichtsbild der Einzelbilder (wie idc_view_token) */
function vc_view_token(?array $me, string $rid): string {
    idc_need_owner($me, 'Video ansehen vorbereiten', $rid);
    $r = idc_open_row($rid);
    idc_need_consent($me, $r, 'Video ansehen vorbereiten');
    $v = vc_for_request((int)$r['id']);
    if (!$v || (string)$v['file'] === '') throw new IdcError('Zu dieser Anfrage gibt es keine Video-Bilder.', 404);
    $n = bin2hex(random_bytes(16));
    $vv = array_filter((array)($_SESSION['vc_view'] ?? []), fn($x) => (int)($x['until'] ?? 0) > idc_now());
    $vv[$rid] = ['n' => hash('sha256', $n), 'until' => idc_now() + IDC_VIEW_TTL];
    $_SESSION['vc_view'] = $vv;
    return $n;
}
/** Einzelbilder als ein Übersichtsbild (5 je Reihe, Nummer + Zeit), nur im Speicher → JPEG */
function vc_montage(array $frames, array $moves): string {
    $cw = 240; $cols = 5; $pad = 6; $lab = 18;
    $cells = [];
    foreach ($frames as [$t, $jpg]) {
        $im = @imagecreatefromstring($jpg);
        if (!$im) continue;
        $w = imagesx($im); $h = imagesy($im); $ch = (int)round($h * $cw / max(1, $w));
        $c = imagecreatetruecolor($cw, $ch); imagecopyresampled($c, $im, 0, 0, 0, 0, $cw, $ch, $w, $h); imagedestroy($im);
        $cells[] = [$t, $c];
    }
    $chMax = max(1, ...array_map(fn($c) => imagesy($c[1]), $cells ?: [[0, imagecreatetruecolor(1, 1)]]));
    $rows = (int)ceil(max(1, count($cells)) / $cols);
    $W = $cols * ($cw + $pad) + $pad; $H = $rows * ($chMax + $lab + $pad) + $pad + 22;
    $out = imagecreatetruecolor($W, $H);
    $bg = imagecolorallocate($out, 16, 20, 28); $fg = imagecolorallocate($out, 235, 240, 245); imagefill($out, 0, 0, $bg);
    imagestring($out, 4, $pad, 4, 'NUR ZUR ALTERSPRUEFUNG GHOSTNODE - Aufgabe: ' . implode(' -> ', array_map(fn($m) => VC_MOVES_ASCII[$m] ?? '?', $moves)), $fg);
    foreach ($cells as $i => [$t, $c]) {
        $x = $pad + ($i % $cols) * ($cw + $pad); $y = 22 + $pad + intdiv($i, $cols) * ($chMax + $lab + $pad);
        imagecopy($out, $c, $x, $y + $lab, 0, 0, imagesx($c), imagesy($c)); imagedestroy($c);
        imagestring($out, 3, $x, $y + 2, '#' . ($i + 1) . '  ' . number_format($t / 1000, 2) . ' s', $fg);
    }
    ob_start(); imagejpeg($out, null, 85); $jpg = (string)ob_get_clean(); imagedestroy($out);
    return $jpg;
}
/** Übersichtsbild ausliefern (admin.php?vc_img=<rid>&n=<nonce>) → [HTTP-Code, Header, Inhalt] – Regeln wie idc_image_response */
function vc_image_response(?array $me, string $rid, string $nonce): array {
    $base = ['Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0', 'Pragma: no-cache', 'Expires: 0', 'X-Content-Type-Options: nosniff',
        "Content-Security-Policy: default-src 'none'; sandbox; frame-ancestors 'self'", 'Cross-Origin-Resource-Policy: same-origin', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, nofollow'];
    $fail = fn(int $c, string $t) => [$c, array_merge($base, ['Content-Type: text/plain; charset=utf-8']), $t];
    try {
        idc_need_owner($me, 'Video ansehen', idc_valid_rid($rid) ? $rid : '');
        $vv = $_SESSION['vc_view'][$rid] ?? null;
        unset($_SESSION['vc_view'][$rid]);
        if (!is_array($vv) || (int)$vv['until'] < idc_now() || !preg_match('/^[0-9a-f]{32}$/', $nonce) || !hash_equals((string)$vv['n'], hash('sha256', $nonce)))
            throw new IdcError('Der Ansichts-Link ist abgelaufen – bitte die Seite neu laden.', 403);
        $r = idc_open_row($rid);
        idc_need_consent($me, $r, 'Video ansehen');
        $v = vc_for_request((int)$r['id']);
        $frames = $v ? vc_frames($v) : null;
        if (!$frames) throw new IdcError('Die Video-Bilder fehlen oder sind nicht lesbar.', 410);
        $jpg = vc_montage($frames, vc_task_of($v)['moves']);
        $frames = null;
        vc_db()->prepare('UPDATE idcheck_video SET views = views + 1 WHERE id = ?')->execute([(int)$v['id']]);
        idc_log('Ausweis-Prüfung: Video-Bilder angesehen', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $rid, 'detail' => 'Konto #' . (int)$r['user_id'] . ' · Abruf ' . ((int)$v['views'] + 1), 'level' => 'warn']);
        return [200, array_merge($base, ['Content-Type: image/jpeg', 'Content-Disposition: inline', 'Content-Length: ' . strlen($jpg)]), $jpg];
    } catch (IdcError $e) { return $fail($e->http, $e->getMessage()); }
}
/** „fertig“, aber das Ergebnis ist nicht mehr lesbar (Schlüsseldatei fehlt, beschädigt)? → zurück auf „wartet“, neuer Versuch möglich */
function vc_unreadable_reset(array $v): array {
    if ($v['status'] !== 'done' || vc_result($v) !== null) return $v;
    vc_db()->prepare("UPDATE idcheck_video SET status = 'stored', result = '', err = 'unlesbar', tries = 0 WHERE id = ? AND status = 'done'")->execute([(int)$v['id']]);
    try { idc_wipe_file(vc_rk_path($v)); } catch (Throwable $e) { /* nichts */ }
    return ['status' => 'stored', 'result' => '', 'err' => 'unlesbar', 'tries' => 0] + $v;
}
/** Besitzerin/RootAdmin: Auswertung jetzt (erneut) anstoßen – Step-up nötig */
function vc_analyse_now(?array $me, string $rid): string {
    idc_need_owner($me, 'Video auswerten', $rid);
    $r = idc_open_row($rid);
    idc_need_consent($me, $r, 'Video auswerten');
    $v = vc_for_request((int)$r['id']);
    if (!$v || (string)$v['file'] === '') throw new IdcError('Zu dieser Anfrage gibt es kein Video.', 404);
    if (vc_panic_fresh()) throw new IdcError('Not-Aus (Panik) ist an – solange wird nichts ausgewertet.', 423);
    if (!vc_available()) throw new IdcError('Der Auswerte-Dienst ist auf diesem Server nicht eingerichtet (auf dem Root-Server: ghostnode update).', 503);
    $v = vc_unreadable_reset($v);
    if ($v['status'] === 'done') return 'Schon ausgewertet.';
    if ((int)$v['tries'] >= VC_TRIES) vc_db()->prepare("UPDATE idcheck_video SET tries = ? WHERE id = ?")->execute([VC_TRIES - 1, (int)$v['id']]);   // ein weiterer Versuch von Hand
    $v = vc_analyse($r);
    return ($v && $v['status'] === 'done') ? 'Ausgewertet – das Ergebnis steht in der Karte „🎥 Video-Hilfe“.' : 'Auswertung fehlgeschlagen: ' . (VC_ERR[(string)($v['err'] ?? '')] ?? 'unbekannt') . '.';
}
