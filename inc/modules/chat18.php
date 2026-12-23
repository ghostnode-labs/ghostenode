<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 GhostStrip Chat – 18+-Räume in GhostChat (Matrix/Synapse, Rolle „ghostnode matrix“). Webseiten-Seite; ausgeführt wird alles vom
 * Root-Script („ghostnode matrix strip …“, server/module/71-matrix.sh) mit dem System-Konto gnsystem. Eigene Umsetzung; Details zu den
 * Synapse-Schnittstellen stehen am Python-Teil im Root-Script. Änderungen: CHANGELOG-NSFW.md (öffentliche Notizen schreiben nur „🔞 ***“).
 *
 * Grundsätze (fail closed):
 *   - Wer in die Räume darf, entscheidet NUR diese Datei: ch18_deny_reason() = Darkroom-Tor (dr_deny_reason: Verified 18+ mit eigenem
 *     NSFW-Schalter, aktiv, nicht gebannt/abgelaufen, Recht darkroom.access bei Sperre „hart“) + Zwei-Faktor am Konto + Recht chat.access
 *     + ausdrückliche Zustimmung (Opt-in „🔞-Räume beitreten“ auf chat18.php, jederzeit widerrufbar). Ohne Opt-in wird NIE eingeladen.
 *   - Mitglieder verwaltet allein das System-Konto: Der Abgleich (jede Minute) lädt genau die erlaubten Konten ein und wirft alle anderen
 *     hinaus – auch wer auf einem anderen Weg hineinkam. Einladen dürfen nur das System-Konto (Machtstufe invite = 100).
 *   - Moderation: nur Konten mit Recht chat18.moderate (vergibt nur die Besitzerin, nie über „Verified 18+“), die selbst durchs Tor kommen
 *     und zugestimmt haben → Stufe 50 (hinauswerfen, bannen, löschen); alle anderen werden bei jedem Abgleich zurückgestuft.
 *   - Not-Aus (Webseite, Darkroom, Rückfall-Stand des Agents) → Sperre „chat18_lock“: alle hinaus, Räume in Synapse blockiert (niemand kann
 *     beitreten, auch nicht über eine Einladung). Aufheben NUR die Besitzerin (Zentrale, Passwort + 2FA), und nur ohne Not-Aus.
 *   - Brücken/Bots: Räume dieser Liste sind für jede Brücke und jeden Ankündigungs-Bot gesperrt – mx_bridge_allowed() (inc/modules/matrix.php)
 *     bzw. die Datei des Root-Scripts (matrix-ausschluss.json) und das Zustands-Ereignis CH18_FLAG in jedem Raum. Fehler → gesperrt.
 * Tabellen (additiv, SQLite + MySQL, einmal angelegt): chat18_optin (Zustimmung je Konto), chat18_rooms (Space + Räume, Wunsch + Raum-ID).
 */
require_once __DIR__ . '/darkroom.php';

const CH18_NAME = '18+ GhostStrip Chat';
const CH18_PERM_MOD = 'chat18.moderate';
/** Zustands-Ereignis in jedem 🔞-Raum (Matrix-Seite der Ausschluss-Markierung, siehe CHANGELOG-NSFW.md) */
const CH18_FLAG = 'dev.ghostnode-labs.adult';
const CH18_ROOM_MAX = 20;
/** frisch zugestimmt (Sekunden): der Abgleich lädt auch ein, wer einen Raum vorher selbst verlassen hat („Einladungen erneut senden“) */
const CH18_FRESH = 900;
/** Freigabe-Anfrage „Räume nach Not-Aus freigeben“ (Geräte-Freigabe der Besitzerin, inc/modules/freigabe.php; Argument „frei <Freigabe-Nummer>“) */
const CH18_FG_ACTION = 'chat18_frei';

/**
 * Protokoll für 🔞-Vorgänge mit Personen- oder Raumbezug (Zustimmung, Raum-Namen, Raum-IDs, Abgleich): NUR ins 18+-markierte Ereignis-/Audit-Log
 * (log_record_nsfw – maskiert für alle ohne 18+-Zugang, nach Discord nur „🔞 ***“); das alte audit_log bekommt nur „🔞 ***“.
 */
function ch18_log(string $action, string $detail, string $level, ?array $actor): void {
    try {
        require_once __DIR__ . '/../core/logs.php';
        log_record_nsfw($action, ['actor_id' => isset($actor['id']) ? (int)$actor['id'] : null, 'actor' => (string)($actor['username'] ?? ''),
            'detail' => mb_substr($detail, 0, 500), 'level' => $level === 'info' ? 'info' : 'warn'], $actor !== null && !empty($actor['id']));
    } catch (Throwable $e) { error_log('chat18: Protokoll – ' . $e->getMessage()); }
}

/** eigene Tabellen (additiv, SQLite + MySQL) */
function ch18_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('chat18_schema', '0') !== '1' || !in_array('chat18_rooms', db_tables($db), true)) {
        $db->exec('CREATE TABLE IF NOT EXISTS chat18_optin (user_id INTEGER PRIMARY KEY, created INTEGER NOT NULL DEFAULT 0)');
        $db->exec("CREATE TABLE IF NOT EXISTS chat18_rooms (rkey TEXT PRIMARY KEY, kind TEXT NOT NULL DEFAULT 'room', name TEXT NOT NULL DEFAULT '',
            room_id TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'wunsch', created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
        set_setting('chat18_schema', '1');
    }
    $done = true;
}

/** Raum-Name: 1–60 Zeichen, keine Steuerzeichen, keine spitzen Klammern → bereinigt oder '' */
function ch18_name_clean(string $n): string {
    $n = trim(preg_replace('/\s+/u', ' ', $n) ?? '');
    if ($n === '' || mb_strlen($n) > 60 || preg_match('/[\x00-\x1f\x7f<>]/u', $n) || !mb_check_encoding($n, 'UTF-8')) return '';
    return $n;
}
function ch18_key_ok(string $k): bool { return $k === 'space' || (bool)preg_match('/^[wr][0-9a-f]{8}$/', $k); }
/** Matrix-Raum-ID (!opaque:server) – nur prüfen, nie auflösen */
/** Raum-ID: ab Raumversion 12 (Synapse-Standard, MSC4291) „!“ + 43 Zeichen Hash ohne Server, ältere Räume „!lokal:server“ */
function ch18_room_id_ok(string $id): bool { return strlen($id) <= 255 && (bool)preg_match('/^!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+\/-]{1,200}:[a-z0-9.-]{1,200}(:[0-9]{1,5})?)$/D', $id); }

/** Sperre aktiv? Fehler beim Lesen → ja (fail closed) */
function ch18_locked(): bool {
    try { return setting('chat18_lock', '0') !== '0'; } catch (Throwable $e) { return true; }
}
function ch18_serial(): int { try { return max(0, (int)setting('chat18_serial', '0')); } catch (Throwable $e) { return 0; } }

/** Sperre setzen (Not-Aus) – idempotent, Audit nur beim ersten Mal */
function ch18_lock_set(string $why, ?array $actor = null): void {
    if (setting('chat18_lock', '0') !== '0') return;
    set_setting('chat18_lock', '1');
    set_setting('chat18_lock_info', json_encode(['time' => time(), 'why' => mb_substr($why, 0, 120)], JSON_UNESCAPED_UNICODE));
    audit('18+ GhostStrip Chat: Sperre (Not-Aus)', $why . ' – alle werden aus den Räumen entfernt, Räume blockiert; aufheben nur die Besitzerin', 'security', $actor ?? ['id' => null, 'username' => 'system']);
}

/**
 * Sperre aufheben – NUR die Besitzerin und nur ohne Not-Aus. Aufrufer: ch18_release_request (Zentrale, nur über das eigene GhostVPN-Gerät der Besitzerin #115, ohne eingetragenes
 * Freigabe-Gerät) bzw. fg_ch18_apply (nach der signierten Geräte-Freigabe der Besitzerin). $via steht im Audit-Log.
 * Erhöht die Freigabe-Nummer: das Root-Script hebt seine eigene Sperr-Marke erst bei einer neueren Nummer auf.
 */
function ch18_unlock(array $owner, string $via = 'Zentrale (Passwort + 2FA)'): string {
    require_once __DIR__ . '/oidc.php';
    if (oidc_site_panic()) throw new InvalidArgumentException('Der Not-Aus der Webseite ist noch an – erst ausschalten, dann die Räume freigeben.');
    if (!ch18_locked()) return 'Die Räume sind nicht gesperrt.';
    set_setting('chat18_serial', (string)(ch18_serial() + 1));
    set_setting('chat18_lock', '0');
    audit('18+ GhostStrip Chat: Sperre aufgehoben', 'durch die Besitzerin (' . mb_substr($via, 0, 160) . ') – Einladungen gehen beim nächsten Abgleich (≤ 1 min) wieder an alle, die zugestimmt haben und durchs Tor kommen', 'security', $owner);
    return 'Sperre aufgehoben – der nächste Abgleich (≤ 1 min) gibt die Räume frei und lädt wieder ein.';
}

/** Argument (= signierter Text) der Geräte-Freigabe: an die aktuelle Freigabe-Nummer gebunden – gilt nur für DIESE Sperre */
function ch18_fg_arg(): string { return 'frei ' . ch18_serial(); }

/**
 * „Räume wieder freigeben“ (Zentrale, Besitzerin + Passwort/2FA prüft der Aufrufer). Schutz sinkt → wie Darkroom „weich“ und der 2FA-Hebel:
 * ist auf dem Server ein Freigabe-Gerät eingetragen, NUR mit Geräte-Freigabe der Besitzerin (Anfrage CH18_FG_ACTION, fg_decide → fg_ch18_apply);
 * Liste der Freigabe-Geräte fehlerhaft → abgelehnt (fail closed); ohne eingetragenes Gerät sofort. Nie während Not-Aus. → Meldung
 */
function ch18_release_request(array $owner): string {
    require_once __DIR__ . '/oidc.php';
    if (oidc_site_panic()) throw new InvalidArgumentException('Der Not-Aus der Webseite ist noch an – erst ausschalten, dann die Räume freigeben.');
    if (!ch18_locked()) return 'Die Räume sind nicht gesperrt.';
    if (!function_exists('fg_create')) require_once __DIR__ . '/freigabe.php';
    if (!function_exists('sv_status')) require_once __DIR__ . '/../admin/server_tab.php';   // fg_approvers liest den Stand des Root-Agents über sv_status
    $ap = function_exists('sv_status') ? fg_approvers_for($owner) : ['state' => 'fehler'];   // ohne Stand nie „kein Gerät“ annehmen (fail closed); 👑 RootAdmin-Sitzung ohne Geräte-Freigabe
    if ($ap['state'] === 'fehler') {
        audit('18+ GhostStrip Chat: Freigabe abgelehnt', 'Liste der Freigabe-Geräte fehlerhaft – ohne Geräte-Freigabe nicht möglich', 'security', $owner);
        throw new InvalidArgumentException('Die Liste der Freigabe-Geräte auf dem Server ist fehlerhaft – die Räume bleiben gesperrt, bis sie wieder lesbar ist (als root: ghostnode freigabe status).');
    }
    if ($ap['state'] !== 'an') return ch18_unlock($owner, !empty($ap['root']) ? 'Zentrale, RootAdmin/Besitzerin (2FA-Anmeldung) – ohne Geräte-Freigabe' : 'Zentrale, Besitzerin (2FA-Anmeldung) – kein Freigabe-Gerät eingetragen');
    $r = fg_create($owner, CH18_FG_ACTION, ch18_fg_arg(), true);
    if (!empty($r['existing'])) return 'Die Anfrage „Räume freigeben“ wartet schon auf deine Freigabe in der Admin-App (bis ' . date('H:i', (int)$r['expires']) . ').';
    audit('18+ GhostStrip Chat: Freigabe angefragt', 'wartet auf die Geräte-Freigabe der Besitzerin (Anfrage ' . $r['rid'] . ')', 'security', $owner);
    return 'Bestätige in der Admin-App auf deinem Gerät („Freigaben“, gültig bis ' . date('H:i', (int)$r['expires']) . '). Erst dann werden die Räume freigegeben.';
}

/** offene Anfrage „Räume freigeben“ (Ablauf-Zeit) oder 0 – nur Anzeige */
function ch18_release_pending(): int {
    try {
        if (!function_exists('fg_schema')) require_once __DIR__ . '/freigabe.php';
        fg_schema();
        $st = site_db()->prepare("SELECT MAX(expires) FROM admin_approvals WHERE action = ? AND status = 'offen' AND expires >= ?"); $st->execute([CH18_FG_ACTION, fg_now()]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/** Konto gelöscht: Zustimmung entfernen (Konto-Nummern werden nie wieder vergeben – trotzdem keine Zustimmung „erben“ lassen) */
function ch18_delete_user(int $uid): void {
    try {
        if (setting('chat18_schema', '0') !== '1') return;
        site_db()->prepare('DELETE FROM chat18_optin WHERE user_id = ?')->execute([$uid]);
    } catch (Throwable $e) { error_log('chat18: Zustimmung beim Löschen nicht entfernt – ' . $e->getMessage()); }
}

/**
 * Darf dieses Konto JETZT in die 🔞-Räume? '' = ja, sonst Grund (Text: ch18_reason_text).
 * $session = true: Prüfung mit der laufenden Anmeldung (Seite chat18.php: dr_issue_reason – auch diese Anmeldung mit zweitem Faktor,
 * Sicherheitsstufe, Not-Aus, Wartung); sonst für den Abgleich (dr_deny_reason im Abgleich-Modus – Not-Aus regelt die Sperre).
 * Ohne Zustimmung (Opt-in) prüft das nicht – das macht ch18_plan().
 */
function ch18_deny_reason(?array $u, bool $session = false): string {
    try {
        if (!$u || empty($u['id'])) return 'login';
        $r = $session ? dr_issue_reason($u) : dr_deny_reason($u, true);
        if ($r !== '') return $r;
        $full = user_load((int)$u['id']);
        if (!$full) return 'login';
        if (!$session && ($z = dr_2fa_reason($full)) !== '') return $z;   // Zwei-Faktor am Konto ist immer Pflicht
        $perms = isset($full['permissions']) ? (array)$full['permissions'] : roles_user_permissions((int)$full['id']);
        if (!in_array('chat.access', $perms, true)) return 'chat';
        if (ch18_locked()) return 'sperre';
        return '';
    } catch (Throwable $e) {
        error_log('chat18: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}
function ch18_reason_text(string $why): string {
    if ($why === 'chat') return 'Deinem Konto fehlt das Recht „GhostChat“.';
    if ($why === 'sperre') return 'Die 18+-Räume sind nach einem Not-Aus gesperrt – nur die Besitzerin gibt sie wieder frei.';
    if ($why === 'recht') return 'Deinem Konto fehlt das Recht „18+ Darkroom“ (vergibt nur die Besitzerin).';
    return dr_reason_text($why);
}

function ch18_is_mod(array $u): bool {
    $perms = isset($u['permissions']) ? (array)$u['permissions'] : roles_user_permissions((int)$u['id']);
    if (in_array(CH18_PERM_MOD, $perms, true)) return true;
    // 🔞 18+-Moderator (adult.moderate, Besitzerin 2026-12-19): moderiert auch die 🔞-Räume – nur mit eigenem gültigem Verified 18+ (automatisch
    // oder manuell, v18_valid_uid) und ohne Not-Aus; Mitglied/Tor prüft ch18_deny_reason wie bei allen anderen
    if (!in_array('adult.moderate', $perms, true)) return false;
    try { require_once __DIR__ . '/age18acc.php'; return !nx_panic_on() && v18_valid_uid((int)$u['id']); } catch (Throwable $e) { return false; }
}

/** Zustimmung (Opt-in) des Kontos: Zeitpunkt oder 0 */
function ch18_optin_time(int $uid): int {
    ch18_schema();
    $st = site_db()->prepare('SELECT created FROM chat18_optin WHERE user_id = ?'); $st->execute([$uid]);
    $v = $st->fetchColumn(); $st->closeCursor();
    return $v === false ? 0 : max(1, (int)$v);
}

/**
 * Zustimmen / widerrufen (Seite chat18.php, POST mit Formular-Schlüssel). Zustimmen nur mit ch18_deny_reason($me, true) === ''; widerrufen
 * geht immer (auch ohne 18+). Erneut zustimmen = „Einladungen erneut senden“ (auch in Räume, die man selbst verlassen hat). → Meldung
 */
function ch18_optin_set(array $me, bool $on): string {
    ch18_schema();
    $uid = (int)($me['id'] ?? 0);
    if ($uid <= 0) throw new InvalidArgumentException(ch18_reason_text('login'));
    if ($on && !empty($me['preview'])) throw new InvalidArgumentException(ch18_reason_text('vorschau'));   // widerrufen geht auch in „Ansicht als Rolle“
    $db = site_db();
    if (!$on) {
        $had = ch18_optin_time($uid) > 0;
        $db->prepare('DELETE FROM chat18_optin WHERE user_id = ?')->execute([$uid]);
        if ($had) ch18_log('18+ GhostStrip Chat: Zustimmung widerrufen', 'keine Einladungen mehr; der nächste Abgleich (≤ 1 min) entfernt das Konto aus allen Räumen', 'security', $me);
        return 'Zustimmung widerrufen – du wirst innerhalb einer Minute aus allen 18+-Räumen entfernt und nicht mehr eingeladen. '
            . 'Nachrichten, die schon auf deinen Geräten geladen sind, bleiben dort, bis du sie in deinem Chat-Programm löschst.';
    }
    $why = ch18_deny_reason($me, true);
    if ($why !== '') {
        ch18_log('18+ GhostStrip Chat: Beitritt abgelehnt', ch18_reason_text($why), 'security', $me);
        throw new InvalidArgumentException(ch18_reason_text($why));
    }
    $again = ch18_optin_time($uid) > 0;
    $db->prepare('DELETE FROM chat18_optin WHERE user_id = ?')->execute([$uid]);
    $db->prepare('INSERT INTO chat18_optin (user_id, created) VALUES (?, ?)')->execute([$uid, time()]);
    ch18_log('18+ GhostStrip Chat: ' . ($again ? 'Einladungen erneut angefragt' : 'Zustimmung (Beitritt)'), 'Einladung beim nächsten Abgleich (≤ 1 min), solange das Konto durchs Tor kommt', 'security', $me);
    return $again ? 'Einladungen werden innerhalb einer Minute erneut gesendet – auch in Räume, die du vorher verlassen hast.'
        : 'Zugestimmt – die Einladungen kommen innerhalb einer Minute in GhostChat (Space „' . CH18_NAME . '“).';
}

/** Space + Räume (Webseiten-Stand) */
function ch18_rooms(): array {
    ch18_schema();
    $rows = site_db()->query("SELECT rkey, kind, name, room_id, status, created, updated FROM chat18_rooms ORDER BY CASE WHEN kind = 'space' THEN 0 ELSE 1 END, created, rkey")->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_filter($rows, fn($r) => ch18_key_ok((string)$r['rkey'])));
}

/** Space anlegen lassen (Wunsch; das Root-Script legt ihn beim nächsten Abgleich an) – Prüfung der Person macht der Aufrufer */
function ch18_space_wish(?array $actor): bool {
    ch18_schema();
    $db = site_db();
    $st = $db->prepare("SELECT COUNT(*) FROM chat18_rooms WHERE rkey = 'space'"); $st->execute();
    if ((int)$st->fetchColumn() > 0) return false;
    $db->prepare("INSERT INTO chat18_rooms (rkey, kind, name, room_id, status, created, updated) VALUES ('space', 'space', ?, '', 'wunsch', ?, ?)")->execute([CH18_NAME, time(), time()]);
    ch18_log('18+ GhostStrip Chat: Space angefragt', 'wird beim nächsten Abgleich (≤ 1 min) vom System-Konto angelegt', 'security', $actor);
    return true;
}

/** Raum anlegen lassen (Wunsch) → Schlüssel; legt den Space mit an */
function ch18_room_wish(?array $actor, string $name): string {
    $n = ch18_name_clean($name);
    if ($n === '') throw new InvalidArgumentException('Raum-Name: 1–60 Zeichen, ohne Steuerzeichen und ohne < >.');
    ch18_schema();
    $db = site_db();
    if ((int)$db->query("SELECT COUNT(*) FROM chat18_rooms WHERE kind = 'room'")->fetchColumn() >= CH18_ROOM_MAX) throw new InvalidArgumentException('Höchstens ' . CH18_ROOM_MAX . ' Räume.');
    foreach (ch18_rooms() as $r) if ($r['kind'] === 'room' && mb_strtolower((string)$r['name']) === mb_strtolower($n)) throw new InvalidArgumentException('Einen Raum mit diesem Namen gibt es schon.');
    ch18_space_wish($actor);
    $key = 'w' . bin2hex(random_bytes(4));
    $db->prepare("INSERT INTO chat18_rooms (rkey, kind, name, room_id, status, created, updated) VALUES (?, 'room', ?, '', 'wunsch', ?, ?)")->execute([$key, $n, time(), time()]);
    ch18_log('18+ GhostStrip Chat: Raum angefragt', '„' . $n . '“ – wird beim nächsten Abgleich (≤ 1 min) angelegt', 'security', $actor);
    return $key;
}

/**
 * Plan für den Abgleich des Root-Scripts (php tools/matrix-oidc.php strip-plan). Not-Aus der Webseite → Sperre (bleibt bis zur Freigabe
 * durch die Besitzerin). Mitglieder = zugestimmt UND ch18_deny_reason = ''; Moderation = Mitglied mit Recht chat18.moderate.
 * Gesperrt → keine Mitglieder, keine Moderation. Konten-Kennung = „sub“ (Konto-Nummer wie in der OIDC-App „matrix“).
 */
function ch18_plan(): array {
    require_once __DIR__ . '/oidc.php';
    ch18_schema();
    $panic = oidc_site_panic();
    if ($panic) ch18_lock_set('Not-Aus der Webseite');
    $lock = ch18_locked();
    $members = []; $mods = []; $fresh = [];
    if (!$lock) {
        $rows = site_db()->query('SELECT user_id, created FROM chat18_optin ORDER BY user_id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $u = user_load((int)$r['user_id']);
            if (!$u || ch18_deny_reason($u) !== '') continue;
            $sub = (string)(int)$u['id'];
            $members[] = $sub;
            if (ch18_is_mod($u)) $mods[] = $sub;
            if ((int)$r['created'] >= time() - CH18_FRESH) $fresh[] = $sub;
        }
    }
    $space = false; $space_id = ''; $rooms = [];
    foreach (ch18_rooms() as $r) {
        $id = ch18_room_id_ok((string)$r['room_id']) ? (string)$r['room_id'] : '';
        if ($r['kind'] === 'space') { $space = true; $space_id = $id; continue; }
        $n = ch18_name_clean((string)$r['name']);
        if ($n === '') continue;
        $rooms[] = ['key' => (string)$r['rkey'], 'name' => $n, 'id' => $id];
    }
    return ['v' => 1, 'ok' => true, 'lock' => $lock, 'panik' => $panic, 'serial' => ch18_serial(), 'name' => CH18_NAME,
        'members' => $members, 'mods' => $mods, 'fresh' => $fresh, 'space' => $space || $rooms !== [], 'space_id' => $space_id, 'rooms' => $rooms];
}

/**
 * Bericht des Root-Scripts nach einem Abgleich (php tools/matrix-oidc.php strip-melden, JSON auf stdin). Übernimmt Raum-IDs und Zustand
 * (auch Räume, die root auf der Kommandozeile angelegt hat), meldet „notaus“ (Not-Aus des Darkrooms / Rückfall-Stand) als Sperre.
 * → Anzahl übernommener Räume. Ungültiges wird verworfen (Ausnahme).
 */
function ch18_report(array $r): int {
    if (($r['v'] ?? null) !== 1) throw new InvalidArgumentException('Bericht: falsche Version.');
    ch18_schema();
    $db = site_db();
    if (!empty($r['notaus'])) ch18_lock_set('Not-Aus (Server: Darkroom oder Rückfall-Stand)');
    $n = 0;
    $list = [];
    if (isset($r['space']) && is_array($r['space'])) $list[] = ['key' => 'space', 'kind' => 'space', 'name' => CH18_NAME] + $r['space'];
    foreach ((array)($r['rooms'] ?? []) as $x) if (is_array($x)) $list[] = $x + ['kind' => 'room'];
    foreach (array_slice($list, 0, CH18_ROOM_MAX + 1) as $x) {
        $key = (string)($x['key'] ?? ''); $id = (string)($x['id'] ?? ''); $kind = (string)($x['kind'] ?? 'room');
        if (!ch18_key_ok($key) || !ch18_room_id_ok($id) || !in_array($kind, ['space', 'room'], true) || ($kind === 'space') !== ($key === 'space')) continue;
        $name = $kind === 'space' ? CH18_NAME : ch18_name_clean((string)($x['name'] ?? ''));
        if ($name === '') continue;
        $status = !empty($x['ok']) ? 'aktiv' : 'unsicher';
        $st = $db->prepare('SELECT room_id FROM chat18_rooms WHERE rkey = ?'); $st->execute([$key]);
        $cur = $st->fetchColumn(); $st->closeCursor();
        if ($cur === false) $db->prepare('INSERT INTO chat18_rooms (rkey, kind, name, room_id, status, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$key, $kind, $name, $id, $status, time(), time()]);
        else $db->prepare('UPDATE chat18_rooms SET room_id = ?, status = ?, updated = ? WHERE rkey = ?')->execute([$id, $status, time(), $key]);
        $n++;
    }
    $num = fn($k) => isset($r[$k]) && is_int($r[$k]) && $r[$k] >= 0 ? $r[$k] : 0;
    $ohne = array_values(array_filter((array)($r['ohne_konto'] ?? []), fn($s) => is_string($s) && preg_match('/^[0-9]{1,12}$/', $s)));
    $fehler = array_values(array_map(fn($s) => mb_substr((string)$s, 0, 120), array_slice(array_filter((array)($r['fehler'] ?? []), 'is_string'), 0, 10)));
    $stat = ['time' => time(), 'lock' => !empty($r['lock']), 'invited' => $num('invited'), 'kicked' => $num('kicked'), 'promoted' => $num('promoted'),
        'demoted' => $num('demoted'), 'fixed' => $num('fixed'), 'fremd' => $num('fremd'), 'ohne_konto' => array_slice($ohne, 0, 500), 'fehler' => $fehler];
    set_setting('chat18_status', json_encode($stat, JSON_UNESCAPED_UNICODE));
    if ($stat['invited'] + $stat['kicked'] + $stat['promoted'] + $stat['demoted'] + $stat['fixed'] + $stat['fremd'] > 0 || $fehler) {   // Raum-IDs/Fehler nur ins 18+-Protokoll
        ch18_log('18+ GhostStrip Chat: Abgleich', sprintf('%d eingeladen · %d entfernt · %d Moderation vergeben · %d entzogen · %d Einstellungen korrigiert%s%s', $stat['invited'], $stat['kicked'],
            $stat['promoted'], $stat['demoted'], $stat['fixed'], $stat['fremd'] ? ' · ' . $stat['fremd'] . ' Änderung(en) nicht vom System-Konto' : '', $fehler ? ' · Fehler: ' . implode('; ', $fehler) : ''),
            $stat['kicked'] + $stat['demoted'] + $stat['fixed'] + $stat['fremd'] > 0 || $fehler ? 'security' : 'info', ['id' => null, 'username' => 'ghostnode-root']);
    }
    return $n;
}

/** letzter Bericht (Anzeige) oder [] */
function ch18_status(): array {
    $d = json_decode((string)setting('chat18_status', ''), true);
    return is_array($d) ? $d : [];
}

/**
 * Darf eine Brücke / ein Ankündigungs-Bot diesen Raum benutzen? Nein für jeden 🔞-Raum und Space (auch nur angefragte), für ungültige IDs und
 * bei jedem Fehler (fail closed). Jede künftige Brücke und jeder Bot MUSS das prüfen (mx_bridge_allowed in inc/modules/matrix.php ruft das).
 */
function ch18_bridge_allowed(string $roomId): bool {
    try {
        if (!ch18_room_id_ok($roomId)) return false;
        ch18_schema();
        $st = site_db()->prepare('SELECT COUNT(*) FROM chat18_rooms WHERE room_id = ?'); $st->execute([$roomId]);
        return (int)$st->fetchColumn() === 0;
    } catch (Throwable $e) {
        error_log('chat18: Brücken-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return false;
    }
}
