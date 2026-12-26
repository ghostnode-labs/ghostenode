<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5: verschlüsselter Privat-Chat im Browser – Server-Regeln zu gchatapi.php (Briefkasten-Kern: nexuschat_core.php).
 *   - Schalter „gchat_enabled“, Standard AUS. Eigene Adresse (Standard dm.<Domain der Webseite>, gcc_host()).
 *   - Nur mit verbundenem VRChat-Konto. „Ansicht als Rolle“ liest nur die eigenen Stände (kein Senden, Anmelden, Abholen, Bestätigen).
 *   - Sicherungen: nur der verschlüsselte Block „GCB1“ (Passwort und Schlüssel kennt der Server nie). Kopplung: nur versiegelte Nachrichten.
 *   - Protokolle ohne Inhalte und ohne Gegenüber.
 */
require_once __DIR__ . '/nexuschat_core.php';
require_once __DIR__ . '/ghostid.php';

const GCC_HOST_PREFIX = 'dm.';                 // die EINE Stelle für den Namen der Chat-Adresse
const GCC_COOKIE = '__Host-gn-gchat';          // eigenes Cookie der Chat-Adresse (Einlass: inc/modules/gchat_tor.php)
const GCC_SETTING = 'gchat_enabled';
const GCC_REQ_PER_MIN = 240;
const GCC_FRESH = 600;                         // so lange gilt eine Anmeldung als „frisch“ (App-Gerät aus dem Browser entfernen)
/** größte JSON-Anfrage je Aktion (sonst 1 MB): Anhang 7 MB, gemeldetes Album-Bild (Klartext) bzw. Sicherung 2 MB als Base64 */
const GCC_BODY_MAX = ['blob_put' => 10 * 1048576, 'album_report' => 18 * 1048576, 'backup_put' => 4 * 1048576];
const GCC_BLOB_PER_HOUR = 120;                 // Bilder und Sprachnachrichten je Konto aus dem Browser (dazu 200 MB je Tag im Briefkasten-Kern)
const GCC_BACKUP_MAX = 2097152;                // Byte (entschlüsselt aus Base64); Spalte: TEXT → unter MySQL MEDIUMTEXT
const GCC_BACKUP_COUNT = 4;
const GCC_BACKUP_PUT_PER_DAY = 60;
const GCC_BACKUP_GET_PER_DAY = 10;
const GCC_PAIR_TTL = 180;
const GCC_PAIR_OPEN_PER_HOUR = 10;
const GCC_PAIR_GET_PER_MIN = 120;
const GCC_PAIR_MSG_MAX = 16384;
const GCC_PAIR_M4_MAX = 524288;

/** Aktionen der Browser-Schnittstelle (Räume/Alben: enc_…/album_… kommen über gid_action) */
const GCC_WEB_ACTS = ['state', 'publish', 'devices', 'devices_many', 'bundles', 'send', 'fetch', 'ack', 'remove', 'blob_put', 'blob_get', 'blob_del', 'blocks', 'block',
    'pair_put', 'pair_get', 'backup_list', 'backup_put', 'backup_get', 'backup_del', 'report'];
/** Server-/Kanal-Liste für die 🔒-Ansichten (nur lesen; läuft wie in community.php über gid_action) */
const GCC_ROOM_ACTS = ['room_list'];
/** in „Ansicht als Rolle“ erlaubt (nichts wird verändert, verbraucht oder gelesen, was Inhalt ist) */
const GCC_PREVIEW_ACTS = ['state', 'devices', 'devices_many', 'blocks', 'backup_list'];

function gcc_enabled(): bool { return setting(GCC_SETTING, '0') === '1'; }

/** Name der Chat-Adresse ('' = nicht eingerichtet → Schnittstelle gibt es nicht). Nie die Hauptadresse der Webseite, auch nicht durch eine falsche Einstellung. */
function gcc_host(): string {
    $d = preg_replace('/^www\./', '', strtolower((string)parse_url((string)setting('site_url', ''), PHP_URL_HOST)));
    $h = strtolower(trim((string)getenv('GN_GCHAT_HOST')));
    if ($h === '') return $d === '' ? '' : GCC_HOST_PREFIX . $d;
    return $d !== '' && preg_replace('/^www\.|:\d+$/', '', $h) === $d ? '' : $h;
}

/** Kommt die Anfrage von einer Seite dieser Adresse? Origin ist Pflicht, Sec-Fetch-Site (falls da) muss „same-origin“ sein. */
function gcc_origin_ok(): bool {
    $o = strtolower((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $s = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    return $o !== '' && $o === (websec_https() ? 'https://' : 'http://') . gcc_host() && ($s === '' || $s === 'same-origin');
}

/**
 * Anmeldung dieser Anfrage: ['user' => Konto wie current_user() | null, 'csrf' => erwartetes Token, 'fresh' => Zeitpunkt der letzten echten
 * Anmeldung (Passwort/2FA/Passkey) auf der Hauptseite]. Die eigene Adresse bekommt das Cookie der Hauptseite nie – dort meldet ein Einlass
 * (inc/modules/gchat_tor.php, wie beim Darkroom) an und stellt gcc_tor_session() bereit. Ohne ihn kommt niemand hinein; das Cookie der Hauptseite zählt hier nie.
 */
function gcc_session(): array {
    $s = function_exists('gcc_tor_session') ? gcc_tor_session() : [];
    $u = $s['user'] ?? null;
    if (!is_array($u) || empty($u['id']) || empty($u['active']) || user_expired($u)) $u = null;
    return ['user' => $u, 'csrf' => $u ? (string)($s['csrf'] ?? '') : '', 'fresh' => (int)($s['fresh'] ?? 0)];
}

/**
 * „Wer fragt?“ im Browser: angemeldet, community.use, kein Dienst-Konto, VRChat verbunden, nicht gesperrt.
 * → Konto wie bei nx_auth plus '_web' => ['uid', 'preview', 'linked' = VRChat jetzt verbunden, 'fresh' = gerade erst angemeldet (RootAdmin: immer)].
 */
function gcc_who(array $user, int $freshAt = 0): array {
    try { gid_need_person($user); }
    catch (GidError $e) { throw new CcError(empty($user['active']) ? 401 : 403, $e->getMessage(), empty($user['active']) ? 'locked' : 'forbidden'); }
    $uid = (int)$user['id'];
    $preview = !empty($user['preview']);
    $vid = gid_linked_vid($uid);
    $linked = $vid !== '';
    if (!$linked) {   // nur die VRChat-Sitzung der Webseite ist abgelaufen: ein vorhandenes Browser-Gerät zählt weiter (wie App-Geräte)
        $st = ch_db()->prepare("SELECT vrc_id FROM chat_devices WHERE gn_uid = ? AND kind = 'web' ORDER BY last_seen DESC"); $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) if (nx_gn_device_ok($uid, (string)$v)) { $vid = (string)$v; break; }
    }
    if ($vid === '') throw new CcError(403, 'Verbinde zuerst dein VRChat-Konto (Dashboard → VRC Nexus → mit VRChat anmelden).', 'need_vrc');
    $a = nx_account($vid);
    try { $ban = ($a && !empty($a['banned'])) || nc_person_banned($vid); }
    catch (NcError $e) { throw new CcError(503, $e->getMessage(), 'busy'); }   // Sperren gerade nicht prüfbar: kein Zugang, aber später noch einmal
    if ($ban) throw new CcError(403, 'Dieses Konto ist gesperrt.', 'locked');
    if ($linked && !$preview) { gid_who($user); $a = nx_account($vid); }   // Konto anlegen/abgleichen wie überall in GhostCommunity
    elseif ($a && !$preview) ch_db()->prepare('UPDATE nexus_accounts SET last_seen = ? WHERE vrc_id = ?')->execute([time(), $vid]);
    $fresh = roles_is_superuser($user) || ($freshAt > time() - GCC_FRESH && $freshAt <= time());
    return ['vrc_id' => $vid, '_web' => ['uid' => $uid, 'preview' => $preview, 'linked' => $linked, 'fresh' => $fresh]] + ($a ?: []);
}

/** Aktion der Browser-Schnittstelle (ohne enc_/album_). Rückgabe wie ch_action. */
function gcc_web_action(array $acc, string $a, array $in): array {
    if (!in_array($a, GCC_WEB_ACTS, true)) throw new CcError(400, 'Unbekannte Aktion.');
    $web = $acc['_web'];
    if ($web['preview'] && !in_array($a, GCC_PREVIEW_ACTS, true)) throw new CcError(403, 'Nicht während „Ansicht als Rolle“.', 'preview');
    if (in_array($a, ['blob_put', 'blob_get'], true) && nx_panic_on()) throw new CcError(503, 'Not-Aus: Bilder und Sprachnachrichten sind gerade gesperrt.', 'panic');
    $db = ch_db();
    ch_sweep($db);
    if ($a === 'blob_put' && ch_over($db, 'blob_web', (string)$acc['vrc_id'], GCC_BLOB_PER_HOUR, 3600)) throw new CcError(429, 'Zu viele Bilder und Sprachnachrichten – später noch einmal.', 'rate');
    switch ($a) {
        case 'state': return gcc_state($db, $acc);
        case 'backup_list': return ['items' => gcc_backup_list($db, $web['uid'], (string)$acc['vrc_id'])];
        case 'backup_put': return gcc_backup_put($db, $acc, $in);
        case 'backup_get': return gcc_backup_get($db, $acc, $in);
        case 'backup_del': return gcc_backup_del($db, $web['uid'], (string)$acc['vrc_id'], $in);
        case 'report': require_once __DIR__ . '/encreport.php'; return er_dm_report($acc, $in);   // ausgewählte Nachrichten unverschlüsselt ans Team
        case 'block': return gid_block($acc, (string)($in['uid'] ?? ''), !empty($in['on']));   // wie community.php: beendet auch Folgen, die Besitzerin geht nicht
    }
    return ch_action($acc, $a, $in);
}

function gcc_state(PDO $db, array $acc): array {
    $vid = (string)$acc['vrc_id']; $uid = $acc['_web']['uid'];
    return ['me' => $vid, 'name' => ch_name_clean((string)($acc['display_name'] ?? '')),   // eigener Name, nur an die Person selbst
        'preview' => $acc['_web']['preview'], 'panic' => nx_panic_on(),
        'devices' => array_map(fn($d) => ['device' => $d['device_id'], 'kind' => (string)$d['kind'], 'mine' => $d['kind'] === 'web' && (int)$d['gn_uid'] === $uid,
            'created' => (int)$d['created'], 'last_seen' => (int)$d['last_seen'], 'shared' => (bool)(int)$d['shared']], ch_devices($vid)),
        'backups' => gcc_backup_list($db, $uid, $vid),
        'limits' => ['web_devices' => CH_WEB_DEVICES, 'backups' => GCC_BACKUP_COUNT, 'backup_bytes' => GCC_BACKUP_MAX]];
}

// ---------------------------------------------------------------- Sicherungen (nur Chiffretext)

/** Alle Sicherungen des Kontos; other = gehört zu einem früher verbundenen VRChat-Konto (nur noch löschbar, zählt aber mit) */
function gcc_backup_list(PDO $db, int $uid, string $vid): array {
    gcc_backup_sizes($db, $uid);
    $st = $db->prepare('SELECT device_id, vrc_id, ver, created, updated, size FROM gcc_backup WHERE user_id = ? ORDER BY created');   // ohne den Block selbst: state fragt oft
    $st->execute([$uid]);
    return array_map(fn($r) => ['device' => $r['device_id'], 'ver' => (int)$r['ver'], 'created' => (int)$r['created'], 'updated' => (int)$r['updated'],
        'size' => (int)$r['size']] + ((string)$r['vrc_id'] !== $vid ? ['other' => true] : []), $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Altbestand ohne Größe (vor Migration 30) einmal nachtragen */
function gcc_backup_sizes(PDO $db, int $uid): void {
    $st = $db->prepare('SELECT device_id FROM gcc_backup WHERE user_id = ? AND size = 0'); $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $dev) {
        $one = $db->prepare('SELECT data FROM gcc_backup WHERE user_id = ? AND device_id = ?'); $one->execute([$uid, $dev]);
        $len = strlen((string)base64_decode((string)$one->fetchColumn(), true)); $one->closeCursor();
        $db->prepare('UPDATE gcc_backup SET size = ? WHERE user_id = ? AND device_id = ? AND size = 0')->execute([$len, $uid, $dev]);
    }
}
function gcc_dev_id(array $in): string {
    $d = $in['device'] ?? '';
    if (!is_string($d) || !preg_match('/^[0-9a-f]{16}$/D', $d)) throw new CcError(400, 'Gerät fehlt.', 'device');
    return $d;
}
/** Block „GCB1“: Kopf (41 Byte) prüfen – keine schwachen Vorgaben, Gerät im Kopf = Gerät der Ablage */
function gcc_backup_check(string $bin, string $dev): void {
    if (strlen($bin) < 64 || strlen($bin) > GCC_BACKUP_MAX || substr($bin, 0, 4) !== 'GCB1' || ord($bin[4]) < 17 || ord($bin[4]) > 20
        || ord($bin[5]) !== 8 || ord($bin[6]) < 1 || ord($bin[6]) > 4 || bin2hex(substr($bin, 25, 8)) !== $dev) throw new CcError(400, 'Sicherung ungültig.', 'format');
}
/** base = bisherige Version (0 = neu) → {ver}; passt sie nicht, 409 mit der gespeicherten Version */
function gcc_backup_put(PDO $db, array $acc, array $in): array {
    $uid = $acc['_web']['uid']; $vid = (string)$acc['vrc_id'];
    $dev = gcc_dev_id($in);
    $data = $in['data'] ?? null; $base = $in['base'] ?? null;
    if (!is_string($data) || strlen($data) > intdiv(GCC_BACKUP_MAX, 3) * 4 + 8 || !is_int($base) || $base < 0) throw new CcError(400, 'Sicherung ungültig.', 'format');
    $bin = base64_decode($data, true);
    if ($bin === false) throw new CcError(400, 'Sicherung ungültig.', 'format');
    gcc_backup_check($bin, $dev);
    $data = base64_encode($bin);
    if (cw_day_over($db, 'gccd|' . hash('sha256', 'bput|' . $uid), GCC_BACKUP_PUT_PER_DAY)) throw new CcError(429, 'Zu viele Änderungen an der Sicherung heute.', 'rate');
    $size = strlen($bin);
    return ch_locked('bak|' . $uid, function () use ($db, $uid, $vid, $dev, $data, $base, $size): array {
        $st = $db->prepare('SELECT vrc_id, ver FROM gcc_backup WHERE user_id = ? AND device_id = ?'); $st->execute([$uid, $dev]);
        $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if ($row && (string)$row['vrc_id'] !== $vid) throw new CcError(403, 'Diese Sicherung gehört zu einem früher verbundenen VRChat-Konto.', 'foreign');
        $have = $row ? (int)$row['ver'] : 0;
        if ($base !== $have && $have === $base + 1) {   // Wiederholung nach verlorener Antwort: genau dieser Block liegt schon da
            $st = $db->prepare('SELECT data FROM gcc_backup WHERE user_id = ? AND device_id = ?'); $st->execute([$uid, $dev]);
            $old = (string)$st->fetchColumn(); $st->closeCursor();
            if (hash_equals($old, $data)) return ['ver' => $have];
        }
        if ($base !== $have) throw new CcError(409, 'Die Sicherung wurde inzwischen geändert – neu laden.', 'conflict', ['ver' => $have]);
        if ($row) $db->prepare('UPDATE gcc_backup SET data = ?, size = ?, ver = ?, updated = ? WHERE user_id = ? AND device_id = ? AND ver = ?')->execute([$data, $size, $have + 1, time(), $uid, $dev, $have]);
        else {
            $c = $db->prepare('SELECT COUNT(*) FROM gcc_backup WHERE user_id = ?'); $c->execute([$uid]);
            $n = (int)$c->fetchColumn(); $c->closeCursor();
            if ($n >= GCC_BACKUP_COUNT) throw new CcError(400, 'Höchstens ' . GCC_BACKUP_COUNT . ' Sicherungen – erst eine löschen.', 'limit');
            $db->prepare('INSERT INTO gcc_backup (device_id, vrc_id, user_id, ver, data, size, created, updated) VALUES (?, ?, ?, 1, ?, ?, ?, ?)')->execute([$dev, $vid, $uid, $data, $size, time(), time()]);
            nw_log($vid, 'Chat-Sicherung angelegt', '', $dev);
        }
        return ['ver' => $have + 1];
    });
}
function gcc_backup_get(PDO $db, array $acc, array $in): array {
    $uid = $acc['_web']['uid']; $vid = (string)$acc['vrc_id'];
    $dev = gcc_dev_id($in);
    $st = $db->prepare('SELECT data, ver FROM gcc_backup WHERE device_id = ? AND user_id = ? AND vrc_id = ?'); $st->execute([$dev, $uid, $vid]);
    $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$row) throw new CcError(404, 'Keine Sicherung gefunden.', 'missing');
    if (cw_day_over($db, 'gccd|' . hash('sha256', 'bget|' . $uid), GCC_BACKUP_GET_PER_DAY)) throw new CcError(429, 'Sicherungen lassen sich nur ' . GCC_BACKUP_GET_PER_DAY . '-mal am Tag abrufen.', 'rate');
    nw_log($vid, 'Chat-Sicherung abgerufen', '', $dev);
    gcc_notify($uid, 'Chat-Sicherung abgerufen', "Gerade wurde die verschlüsselte Sicherung deines Browser-Chats abgerufen.\n\nWarst du das nicht? Melde alle Sitzungen ab, ändere dein Passwort und erneuere im Chat deinen Schlüssel.");
    return ['data' => (string)$row['data'], 'ver' => (int)$row['ver']];
}
/** eigene Sicherung löschen (device) oder alle (all = 1) – geht immer */
function gcc_backup_del(PDO $db, int $uid, string $actor, array $in): array {
    $all = !empty($in['all']);
    $sql = 'DELETE FROM gcc_backup WHERE user_id = ?'; $p = [$uid];
    if (!$all) { $sql .= ' AND device_id = ?'; $p[] = gcc_dev_id($in); }
    $st = $db->prepare($sql); $st->execute($p);
    $n = $st->rowCount();
    if ($n) nw_log($actor, 'Chat-Sicherung gelöscht', '', (string)$n);
    return ['deleted' => $n];
}
/** Hinweis ins interne Postfach; Fehler halten nichts auf */
function gcc_notify(int $uid, string $subject, string $text): void {
    try {
        require_once __DIR__ . '/inbox.php';
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $raw = 'From: ' . $enc('GhostNode') . ' <noreply@' . inbox_domain() . ">\r\nTo: <" . inbox_address($uid) . ">\r\nSubject: " . $enc($subject)
            . "\r\nMessage-ID: <gcc-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\nDate: " . date('r') . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text));
        inbox_deliver($raw, inbox_address($uid), time());
    } catch (Throwable $e) { error_log('gcc_notify: ' . get_class($e)); }
}

// ---------------------------------------------------------------- Kopplung (nexus-pair-v1): der Server reicht nur versiegelte Nachrichten weiter

/**
 * App: pair_open {device, pid}, pair_cancel {pid} (Abbruch, und nach Schritt 5 zum Wegräumen); beide: pair_put {pid, step 1–5, msg}, pair_get {pid}.
 * Schritte 1, 3, 5 Browser; 2, 4 App (mit device). Jeder Aufruf darf nach verlorener Antwort genau so wiederholt werden; nach 3 Minuten ist alles weg.
 */
function gcc_pair(PDO $db, array $acc, string $a, array $in): array {
    $web = $acc['_web'] ?? null;
    if (!gcc_enabled()) throw new CcError(503, 'Der Browser-Chat ist noch nicht freigeschaltet.', 'off');
    if ($web && in_array($a, ['pair_open', 'pair_cancel'], true)) throw new CcError(400, 'Unbekannte Aktion.');
    $vid = (string)$acc['vrc_id'];
    $pid = $in['pid'] ?? '';
    if (!is_string($pid) || !preg_match('/^[0-9a-f]{32}$/D', $pid)) throw new CcError(400, 'Kopplungs-Kennung fehlt.', 'pid');
    if ($a === 'pair_open') {
        $dev = ch_dev($acc, (string)($in['device'] ?? ''));
        if (ch_over($db, 'pair_open', $vid, GCC_PAIR_OPEN_PER_HOUR, 3600)) throw new CcError(429, 'Zu viele Kopplungen – später noch einmal.', 'rate');
        ch_locked('pair|' . $vid, function () use ($db, $vid, $pid, $dev) {
            $db->prepare('DELETE FROM gcc_pair WHERE vrc_id = ? OR expires < ?')->execute([$vid, time()]);   // höchstens ein offener Code je Konto
            $st = $db->prepare('INSERT OR IGNORE INTO gcc_pair (pid, vrc_id, app_device, state, m1, m2, m3, m4, m5, created, expires) VALUES (?, ?, ?, 0, \'\', \'\', \'\', \'\', \'\', ?, ?)');
            $st->execute([$pid, $vid, $dev['device_id'], time(), time() + GCC_PAIR_TTL]);
            if ($st->rowCount() !== 1) throw new CcError(409, 'Dieser Code ist schon vergeben – bitte neu erzeugen.', 'used');
        });
        nw_log($vid, 'Chat-Kopplung begonnen', '', $dev['device_id']);
        return ['ok' => true, 'expires' => time() + GCC_PAIR_TTL];
    }
    if ($a === 'pair_cancel') {
        $st = $db->prepare('DELETE FROM gcc_pair WHERE pid = ? AND vrc_id = ? AND state = 5'); $st->execute([$pid, $vid]);   // fertig, nur aufräumen
        $st = $db->prepare('DELETE FROM gcc_pair WHERE pid = ? AND vrc_id = ?'); $st->execute([$pid, $vid]);
        if ($st->rowCount()) nw_log($vid, 'Chat-Kopplung abgebrochen', '', '');
        return ['ok' => true];
    }
    if ($a === 'pair_get' && nw_rate_over('gccp|' . $vid, GCC_PAIR_GET_PER_MIN)) throw new CcError(429, 'Zu viele Anfragen – kurz warten.', 'rate');
    $st = $db->prepare('SELECT * FROM gcc_pair WHERE pid = ? AND vrc_id = ?'); $st->execute([$pid, $vid]);
    $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$row) throw new CcError(404, 'Diesen Code gibt es nicht (mehr).', 'gone');
    if ((int)$row['expires'] <= time()) { $db->prepare('DELETE FROM gcc_pair WHERE pid = ?')->execute([$pid]); throw new CcError(410, 'Der Code ist abgelaufen – bitte neu erzeugen.', 'expired'); }
    $isApp = !$web && (string)($in['device'] ?? '') === (string)$row['app_device'];
    if ($a === 'pair_get') {
        $msgs = [];
        for ($i = 1; $i <= 5; $i++) if ($row['m' . $i] !== '') $msgs[(string)$i] = (string)$row['m' . $i];
        return ['state' => (int)$row['state'], 'expires' => (int)$row['expires'], 'msgs' => (object)$msgs];
    }
    $step = $in['step'] ?? null; $msg = $in['msg'] ?? null;
    if (!is_int($step) || $step < 1 || $step > 5 || !is_string($msg) || $msg === '' || strlen($msg) > ($step === 4 ? GCC_PAIR_M4_MAX : GCC_PAIR_MSG_MAX)) throw new CcError(400, 'Kopplungs-Nachricht ungültig.', 'msg');
    $appStep = $step === 2 || $step === 4;
    if ($appStep ? !$isApp : !$web) throw new CcError(403, 'Dieser Schritt gehört zur anderen Seite.', 'side');
    $up = $db->prepare('UPDATE gcc_pair SET m' . $step . ' = ?, state = ? WHERE pid = ? AND vrc_id = ? AND state = ? AND expires > ?');   // $step ist geprüft (1–5)
    $up->execute([$msg, $step, $pid, $vid, $step - 1, time()]);
    if ($up->rowCount() !== 1) {
        $st = $db->prepare('SELECT m' . $step . ' FROM gcc_pair WHERE pid = ? AND vrc_id = ? AND state >= ?'); $st->execute([$pid, $vid, $step]);
        $old = $st->fetchColumn(); $st->closeCursor();
        if (is_string($old) && hash_equals($old, $msg)) return ['ok' => true, 'state' => $step];   // dieselbe Nachricht noch einmal (Antwort ging verloren)
        throw new CcError(409, 'Dieser Code wurde schon benutzt.', 'used');
    }
    if ($step === 5) nw_log($vid, 'Chat-Kopplung fertig', '', '');
    return ['ok' => true, 'state' => $step];
}

// ---------------------------------------------------------------- Datenexport (me_export)

/**
 * Alles zum verschlüsselten Chat dieses Kontos: Geräte (öffentliche Angaben), Sicherungen (nur der verschlüsselte Block), Entfern-Vermerke,
 * Kopplungen, Anhänge (Metadaten – Inhalte sind Ende-zu-Ende verschlüsselt), Sitzungen auf der Chat-Adresse. Inhalte kennt der Server nicht.
 * Angaben, die an der VRChat-Kennung hängen, nur für die JETZT verbundene; Browser-Geräte und Sicherungen gehören zum Konto selbst.
 */
function gcc_export(int $uid): array {
    $vid = '';
    try { $vid = gid_linked_vid($uid); } catch (Throwable $e) { /* Verbindung uneindeutig: nur was am Konto hängt */ }
    $db = ch_db();
    $rows = function (string $sql, array $p) use ($db): array { $st = $db->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); };
    $out = [
        'devices' => $rows('SELECT device_id, kind, created, last_seen, shared, protos, cert_by, cert_at FROM chat_devices WHERE gn_uid = ? OR (? <> \'\' AND vrc_id = ?) ORDER BY created', [$uid, $vid, $vid]),
        'backups' => $rows('SELECT device_id, ver, created, updated, data FROM gcc_backup WHERE user_id = ? ORDER BY created', [$uid]),
        'removed_devices' => $vid === '' ? [] : $rows('SELECT device_id, kind, at FROM chat_dev_gone WHERE vrc_id = ? ORDER BY at', [$vid]),
        'pairings' => $vid === '' ? [] : $rows('SELECT app_device, state, created, expires FROM gcc_pair WHERE vrc_id = ?', [$vid]),
        'attachments' => $vid === '' ? [] : $rows('SELECT id, size, created FROM chat_blobs WHERE owner = ? ORDER BY created', [$vid]),
    ];
    if (setting('gchat_schema', '0') === '1') {
        $st = site_db()->prepare('SELECT created, seen FROM gct_sessions WHERE user_id = ?'); $st->execute([$uid]);
        $out['chat_address_sessions'] = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($vid !== '') { require_once __DIR__ . '/encreport.php'; $out['reports'] = er_dm_export($vid); }   // nur die eigenen Meldungen
    if (!array_filter($out)) return [];
    return $out + ['note' => 'Nachrichten sind Ende-zu-Ende verschlüsselt und liegen nur bis zur Zustellung auf dem Server; die Sicherung ist nur mit deinem Sicherungs-Passwort lesbar.'];
}

// ---------------------------------------------------------------- Löschen auf der Hauptseite (Mein Bereich → Datenschutz), unabhängig vom Schalter

/** Liegen Daten des Browser-Chats bei diesem Konto? → ['devices' => Browser-Geräte, 'backups' => Sicherungen] (App-Geräte zählen nicht) */
function gcc_web_data(int $uid): array {
    $db = ch_db(); $n = [];
    foreach (['devices' => "SELECT COUNT(*) FROM chat_devices WHERE gn_uid = ? AND kind = 'web'", 'backups' => 'SELECT COUNT(*) FROM gcc_backup WHERE user_id = ?'] as $k => $sql) {
        $st = $db->prepare($sql); $st->execute([$uid]); $n[$k] = (int)$st->fetchColumn(); $st->closeCursor();
    }
    return $n;
}
/** Liegen überhaupt noch Daten des Browser-Chats auf dem Server? (Datenschutzabschnitt bleibt dann sichtbar) */
function gcc_data_stored(): bool {
    try {
        $db = ch_db();
        if (setting('er_team', '0') === '1') {
            require_once __DIR__ . '/encreport.php';
            $st = er_db()->query("SELECT 1 FROM comm_team_reports WHERE kind = 'dm' LIMIT 1"); $v = $st->fetchColumn(); $st->closeCursor();
            if ($v !== false) return true;
        }
        foreach (['SELECT 1 FROM gcc_backup LIMIT 1', "SELECT 1 FROM chat_devices WHERE kind = 'web' LIMIT 1"] as $sql) {
            $st = $db->query($sql); $v = $st->fetchColumn(); $st->closeCursor();
            if ($v !== false) return true;
        }
        return false;
    } catch (Throwable $e) { error_log('gcc_data_stored: ' . get_class($e)); return true; }   // lieber beschreiben als verschweigen
}
/** Browser-Geräte (mit Briefkasten), alle Sicherungen und die Anmeldungen auf der Chat-Adresse löschen; App-Geräte bleiben → gelöschte Zahlen */
function gcc_web_erase(int $uid): array {
    $db = ch_db(); $n = ['devices' => 0, 'backups' => 0];
    // zuerst die Anmeldungen auf der Chat-Adresse: sonst legte ein offener Tab während des Löschens wieder etwas an
    if (setting('gchat_schema', '0') === '1') foreach (['gct_sessions', 'gct_tickets'] as $t) site_db()->prepare('DELETE FROM ' . $t . ' WHERE user_id = ?')->execute([$uid]);
    $st = $db->prepare("SELECT device_id, vrc_id FROM chat_devices WHERE gn_uid = ? AND kind = 'web'"); $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        ch_locked((string)$r['vrc_id'], function () use ($db, $r, &$n) {
            // Vermerk wie beim Entfernen: der Browser meldet sich nicht von selbst wieder an
            $db->prepare("INSERT OR IGNORE INTO chat_dev_gone (device_id, vrc_id, at, kind) VALUES (?, ?, ?, 'web')")->execute([$r['device_id'], $r['vrc_id'], time()]);
            ch_delete_device($db, (string)$r['device_id']);
            $n['devices']++;
        });
    }
    ch_locked('bak|' . $uid, function () use ($db, $uid, &$n) {
        $st = $db->prepare('DELETE FROM gcc_backup WHERE user_id = ?'); $st->execute([$uid]); $n['backups'] = $st->rowCount();
    });
    if ($n['devices'] || $n['backups']) gcc_notify($uid, 'Chat-Daten gelöscht', "Gerade wurden deine Browser-Geräte und Sicherungen des verschlüsselten Chats gelöscht (" . $n['devices'] . " Geräte, " . $n['backups'] . " Sicherungen).\n\nWarst du das nicht? Melde alle Sitzungen ab und ändere dein Passwort.");
    return $n;
}
