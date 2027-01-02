<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPush: zentrale Sendeschicht. E1: Server-Warnungen an die Besitzerin bzw. RootAdmins (eigener ntfy-Dienst, „ghostnode push install“).
 * E2: Benachrichtigungen für alle Mitglieder mit dem Recht „push.use“ – gpush_send($uid, ART) mit ART aus GPUSH_MEMBER_ARTEN, zugestellt
 * über den Browser (Web-Push, inc/core/webpush.php, auch ohne ntfy) und/oder die ntfy-App. Zwei getrennte Wege: Warnungen gehen nur an
 * Geräte, die von einem berechtigten Konto (Zwei-Faktor) angelegt wurden (gp_devices.warn), nie in den Browser.
 * Eigene Umsetzung. Gelesen, nichts übernommen: ntfy-Doku (docs.ntfy.sh/publish, /config) und der Quelltext von ntfy 2.39.0
 * (server/server_admin.go – /v1/users, /v1/users/access). ntfy selbst (Apache-2.0 / GPL-2.0) läuft unverändert als eigener Dienst.
 *
 * Eine zentrale Sendestelle: Aufrufer übergeben nur eine ART aus der festen Liste GPUSH_ARTEN (und für Dienste eine Kennung aus GPUSH_DIENSTE) –
 * nie freien Text, nie Protokollzeilen, nie Namen, Chat-Inhalte oder 18+-Hinweise. gpush_melden() schreibt nur in die Warteschlange und wirft
 * nie; zugestellt wird danach (nach der Antwort bzw. vom Server-Timer) mit Wiederholung und Obergrenzen.
 * Zugang: /etc/ghostnode/ntfy.env (0640 root:<Web-Benutzer>), nur 127.0.0.1. Ohne Datei ist GhostPush nicht installiert.
 * Geräte-Passwörter werden nur einmal angezeigt und nirgends gespeichert; das Thema liegt verschlüsselt (crypto „ghostpush“).
 * Test-Haken: GN_PUSH_ENV (Datei), $GLOBALS['__gp_http'] (ntfy-Attrappe), $GLOBALS['__gp_now'], $GLOBALS['__gp_web'] (= Webanfrage).
 */
require_once __DIR__ . '/../core/site.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/../core/webpush.php';

const GPUSH_ENV_FILE = '/etc/ghostnode/ntfy.env';
const GPUSH_CATS = ['backup' => 'Backup', 'update' => 'Updates', 'dienst' => 'Dienste', 'platte' => 'Speicherplatz', 'login' => 'Anmeldung und Angriffe'];
/** art => [Kategorie ('' = immer), Text (fest, neutral), dringend (kommt auch in der Ruhezeit), Mindestabstand in Sekunden] */
const GPUSH_ARTEN = [
    'backup_fehler'   => ['backup', 'Das Server-Backup ist fehlgeschlagen oder braucht Aufmerksamkeit.', true, 21600],
    'backup_alt'      => ['backup', 'Das letzte Server-Backup ist zu alt.', true, 21600],
    'backup_warnung'  => ['backup', 'Beim Server-Backup gibt es eine Warnung.', false, 21600],
    'backup_ok'       => ['backup', 'Das Server-Backup ist wieder in Ordnung.', false, 21600],
    'update_da'       => ['update', 'Ein Sicherheitsupdate ist verfügbar.', false, 86400],
    'update_fehler'   => ['update', 'Ein Server-Update ist fehlgeschlagen.', true, 21600],
    'dienst_aus'      => ['dienst', '%s ist ausgefallen.', true, 900],
    'dienst_ok'       => ['dienst', '%s läuft wieder.', false, 900],
    'platte_voll'     => ['platte', 'Eine Platte ist zu mehr als 85 % belegt.', false, 21600],
    'platte_kritisch' => ['platte', 'Eine Platte ist fast voll (mehr als 95 % belegt).', true, 21600],
    'login_angriff'   => ['login', 'Viele fehlgeschlagene Anmeldungen.', false, 21600],   // kann jeder von außen auslösen: wartet in der Ruhezeit
    'login_faktor'    => ['login', 'Viele falsche Codes bei der Anmeldung.', true, 3600],   // Passwort war richtig
    'server_angriff'  => ['login', 'Der Server hat viele Zugriffe gesperrt.', false, 21600],
    'live_meldung'    => ['', 'Eine Meldung zum Livestream wartet auf Prüfung.', true, 900],   // GhostLive: nie Namen oder Inhalte
    'test'            => ['', 'Testmeldung: GhostPush funktioniert.', true, 10],
];
/** Dienst-Kennung (Wächter auf dem Server, Status-Seite) => Name; Unbekanntes heißt „Ein Dienst“ */
const GPUSH_DIENSTE = [
    'nginx' => 'Webserver', 'webseite' => 'Webseite', 'site' => 'Webseite', 'db' => 'Datenbank', 'datenbank' => 'Datenbank', 'api' => 'Nexus-Schnittstelle',
    'hyperate' => 'HypeRate-Weiterleitung', 'bot' => 'Discord-Bot', 'live' => 'Nexus Live', 'turn' => 'Anruf-Server', 'nexus' => 'Nexus', 'mastodon' => 'GhostSocials',
    'smtp' => 'GhostMail (Senden)', 'imap' => 'GhostMail (Abrufen)', 'webmail' => 'GhostMail Webmail', 'panel' => 'GhostServers', 'wings' => 'Gameserver-Wings',
    'pixelfed' => 'GhostPictures', 'matrix' => 'GhostChat', 'nextcloud' => 'GhostCloud', 'cryptpad' => 'GhostPad', 'ghostdrop' => 'GhostDrop',
    'mumble' => 'GhostVoice', 'push' => 'GhostPush',
];
/** Kategorien, die jedes Mitglied an- und abschalten kann (weitere Quellen folgen) */
const GPUSH_MEMBER_CATS = ['nachricht' => 'Neue Nachricht im Postfach'];
/** art => [Kategorie ('' = immer), fester neutraler Text, dringend (kommt auch in der Ruhezeit), Mindestabstand, Klickziel] – nie 18+ */
const GPUSH_MEMBER_ARTEN = [
    'post_neu' => ['nachricht', 'Neue Nachricht im Postfach.', false, 300, 'postfach.php'],
    'probe'    => ['', 'Testmeldung: GhostPush funktioniert.', true, 60, 'me.php?tab=push'],
    // GhostSky: Schalter je Verbindung dort (Standard aus); Text zusätzlich nur Art und Anzahl (gpush_sky_text), nie Namen oder Inhalte
    'sky_neu'  => ['', 'GhostSky: neue Mitteilungen.', false, 240, 'ghostsky.php#mitteilungen'],
];
/** Zählarten in gp_web/gp_queue.ref (z. B. „r2m1“) => [Einzahl, Mehrzahl] */
const GPUSH_SKY_ARTEN = ['r' => ['Antwort', 'Antworten'], 'm' => ['Erwähnung', 'Erwähnungen'], 'q' => ['Zitat', 'Zitate'], 'a' => ['abonnierter Beitrag', 'abonnierte Beiträge'],
    'l' => ['„Gefällt mir“', '„Gefällt mir“'], 'p' => ['Mal geteilt', 'Mal geteilt'], 'f' => ['neuer Follower', 'neue Follower']];
const GPUSH_BUDGET = 20;          // Sekunden je Zustell-Lauf; der Rest bleibt in der Warteschlange
const GPUSH_BUDGET_MAIL = 5;      // bei der Postfach-Zustellung (Kommandozeile)
const GPUSH_TEST_DAY_CAP = 20;    // Testmeldungen je Person und Tag, eigener Zähler
const GPUSH_MEMBER_DAY_CAP = 30;   // je Person und Tag, eigener Zähler (verbraucht nie das Kontingent der Server-Warnungen)
const GPUSH_DAY_CAP = 40;          // je Person und Tag, dringende bis GPUSH_DAY_CAP_URGENT
const GPUSH_DAY_CAP_URGENT = 60;
const GPUSH_QUEUE_MAX = 100;       // je Gerät; ältere Einträge fallen weg
const GPUSH_QUEUE_TTL = 43200;     // 12 h wie die Aufbewahrung in ntfy
const GPUSH_BACKOFF = [60, 300, 900, 3600, 10800];
const GPUSH_TZ = 'Europe/Berlin';

function gpush_now(): int { return (int)($GLOBALS['__gp_now'] ?? time()); }
/** Stoppuhr für das Zeitbudget eines Laufs (Test-Haken $GLOBALS['__gp_clock']) */
function gpush_clock(): float { return (float)($GLOBALS['__gp_clock'] ?? microtime(true)); }

/** Einstellungen aus ntfy.env (Format VAR='wert' wie save_kv) oder null = nicht installiert */
function gpush_conf(): ?array {
    $f = (string)(getenv('GN_PUSH_ENV') ?: GPUSH_ENV_FILE);
    if (!@is_file($f) || !@is_readable($f)) return null;
    $c = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line) if (preg_match("/^(PUSH_URL|PUSH_LOCAL|PUSH_ADMIN_TOKEN|PUSH_SEND_TOKEN|PUSH_SITE)='([^']*)'$/", $line, $m)) $c[$m[1]] = $m[2];
    if (!preg_match('~^https://[a-z0-9.-]+$~', $c['PUSH_URL'] ?? '') || !preg_match('~^http://127\.0\.0\.1:[0-9]{2,5}$~', $c['PUSH_LOCAL'] ?? '')
        || !preg_match('/^tk_[a-z0-9]{29}$/', $c['PUSH_ADMIN_TOKEN'] ?? '') || !preg_match('/^tk_[a-z0-9]{29}$/', $c['PUSH_SEND_TOKEN'] ?? '')) return null;
    return $c;
}
function gpush_installed(): bool { return gpush_conf() !== null; }

/** Anfrage an ntfy, nur 127.0.0.1 → [HTTP-Status (0 = nicht erreichbar), Antwort] */
function gpush_http(string $method, string $path, string $token, ?array $json = null): array {
    $c = gpush_conf();
    if (!$c) return [0, ''];
    $url = $c['PUSH_LOCAL'] . $path;
    $headers = ['Authorization: Bearer ' . $token];
    $body = null;
    if ($json !== null) { $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $headers[] = 'Content-Type: application/json'; }
    if (isset($GLOBALS['__gp_http'])) return $GLOBALS['__gp_http']($method, $url, $headers, (string)$body);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '']);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $res];
}
function gpush_admin(string $method, string $path, ?array $json = null): array { $c = gpush_conf(); return $c ? gpush_http($method, $path, $c['PUSH_ADMIN_TOKEN'], $json) : [0, '']; }

// ---------------------------------------------------------------- wer darf

/** Besitzerin oder RootAdmin (echtes Konto, nie „Ansicht als Rolle“) – dürfen den Bereich sehen */
function gpush_may(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
    require_once __DIR__ . '/../core/roles.php';
    return (int)$u['id'] === auth_owner_id() || roles_is_superuser($u);
}
/** Darf dieses Konto JETZT Meldungen bekommen? (aktiv, nicht abgelaufen, Besitzerin/RootAdmin, Zwei-Faktor) – Fehler → nein */
function gpush_eligible(int $uid): bool {
    try {
        require_once __DIR__ . '/../core/webauthn.php';
        $u = user_load($uid);
        return $u !== null && !empty($u['active']) && !user_expired($u) && gpush_may($u) && user_has_2fa($u);
    } catch (Throwable $e) { return false; }
}

/** Darf dieses Konto JETZT eigene Benachrichtigungen bekommen? (aktiv, nicht abgelaufen, kein Dienst-Konto, Recht „push.use“) – Fehler → nein */
function gpush_member_ok(int $uid): bool {
    try {
        $u = user_load($uid);
        if ($u === null || empty($u['active']) || user_expired($u) || !empty($u['service_account'])) return false;
        return gpush_may($u) || in_array('push.use', (array)$u['permissions'], true);
    } catch (Throwable $e) { return false; }
}
/** Sieht diese Anmeldung den Bereich? (auch in „Ansicht als Rolle“ – dort nur lesend) */
function gpush_view_ok(?array $u): bool {
    return $u !== null && !empty($u['id']) && (gpush_may($u) || in_array('push.use', (array)($u['permissions'] ?? []), true));
}
/** Zahl der Geräte eines Kontos (ntfy-App + Browser) */
function gpush_device_count(int $uid): int { return count(gpush_devices($uid)) + count(webpush_list($uid)); }

// ---------------------------------------------------------------- Einstellungen je Konto

function gpush_prefs_raw(int $uid): array {
    $p = json_decode(setting('gp_prefs_' . $uid, ''), true);
    return is_array($p) ? $p : [];
}
function gpush_prefs(int $uid): array {
    $p = gpush_prefs_raw($uid);
    $member = [];
    foreach (GPUSH_MEMBER_CATS as $k => $_) $member[$k] = !isset($p['member'][$k]) || !empty($p['member'][$k]);
    $cats = [];
    foreach (GPUSH_CATS as $k => $_) $cats[$k] = !isset($p['cats'][$k]) || !empty($p['cats'][$k]);
    $t = fn($v) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v) ? (string)$v : '';
    return ['cats' => $cats, 'member' => $member, 'web' => !isset($p['web']) || !empty($p['web']), 'app' => !isset($p['app']) || !empty($p['app']),
        'quiet_from' => $t($p['quiet_from'] ?? ''), 'quiet_to' => $t($p['quiet_to'] ?? '')];
}
function gpush_prefs_save(int $uid, array $in): void {
    $cats = [];
    foreach (GPUSH_CATS as $k => $_) $cats[$k] = !empty($in['cat_' . $k]);
    $from = (string)($in['quiet_from'] ?? ''); $to = (string)($in['quiet_to'] ?? '');
    set_setting('gp_prefs_' . $uid, json_encode(['cats' => $cats, 'quiet_from' => $from, 'quiet_to' => $to] + gpush_prefs_raw($uid)));
    gpush_cache_write();
}
/** Einstellungen eines Mitglieds: Kategorien, Kanäle, Ruhezeit (die Server-Warnungen bleiben unberührt) */
function gpush_member_prefs_save(int $uid, array $in): void {
    $member = [];
    foreach (GPUSH_MEMBER_CATS as $k => $_) $member[$k] = !empty($in['m_' . $k]);
    set_setting('gp_prefs_' . $uid, json_encode(['member' => $member, 'web' => !empty($in['ch_web']), 'app' => !empty($in['ch_app']),
        'quiet_from' => (string)($in['quiet_from'] ?? ''), 'quiet_to' => (string)($in['quiet_to'] ?? '')] + gpush_prefs_raw($uid)));
}
/** Ende der laufenden Ruhezeit (Zeitstempel) oder 0 */
function gpush_quiet_end(array $prefs, int $now): int {
    $f = $prefs['quiet_from']; $t = $prefs['quiet_to'];
    if ($f === '' || $t === '' || $f === $t) return 0;
    $d = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(GPUSH_TZ));
    $hm = $d->format('H:i');
    $in = $f < $t ? ($hm >= $f && $hm < $t) : ($hm >= $f || $hm < $t);
    if (!$in) return 0;
    [$h, $m] = array_map('intval', explode(':', $t));
    $end = $d->setTime($h, $m);
    if ($end <= $d) $end = $end->modify('+1 day');
    return $end->getTimestamp();
}

// ---------------------------------------------------------------- Geräte

function gpush_devices(int $uid): array {
    $st = site_db()->prepare("SELECT id, name, created, last_ok, state, warn FROM gp_devices WHERE user_id = ? AND state = 'ok' ORDER BY id");
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gpush_name_clean(string $n): string {
    $n = trim((string)preg_replace('/[\x00-\x1F\x7F<>]/u', '', $n));
    return mb_substr($n === '' ? 'Handy' : $n, 0, 40);
}
/** Zufälliges Geräte-Passwort (24 Zeichen, gut abtippbar: ohne 0/O/1/l/I) */
function gpush_password(): string {
    $abc = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $p = '';
    for ($i = 0; $i < 24; $i++) $p .= $abc[random_int(0, strlen($abc) - 1)];
    return $p;
}
/**
 * Neues Gerät: eigener ntfy-Benutzer, eigenes Zufalls-Thema, nur lesen. Gibt die Zugangsdaten GENAU EINMAL zurück (nicht gespeichert).
 * Die Berechtigung (und bei Besitzerin/RootAdmin die Zwei-Faktor-Anmeldung) prüft der Aufrufer, hier noch einmal das Konto (gpush_member_ok).
 * Nur ein Gerät, das ein für Warnungen berechtigtes Konto anlegt (gpush_eligible), bekommt später Server-Warnungen (warn = 1).
 */
function gpush_device_add(int $uid, string $name): array {
    $c = gpush_conf();
    if (!$c) throw new RuntimeException('GhostPush ist auf diesem Server nicht eingerichtet.');
    if (!gpush_member_ok($uid)) throw new RuntimeException('Dafür fehlt deinem Konto das Recht „GhostPush“.');
    $max = webpush_max($uid);
    if (gpush_device_count($uid) >= $max) throw new RuntimeException('Höchstens ' . $max . ' Geräte – erst eines entfernen.');
    $name = gpush_name_clean($name);
    $user = 'gn-geraet-' . bin2hex(random_bytes(8));
    $pass = gpush_password();
    $topic = 'gn_' . bin2hex(random_bytes(16));
    $db = site_db();
    $db->prepare("INSERT INTO gp_devices (user_id, name, ntfy_user, topic, created, state, warn) VALUES (?, ?, ?, ?, ?, 'neu', ?)")->execute([$uid, $name, $user, crypto_encrypt('ghostpush', $topic), gpush_now(), gpush_eligible($uid) ? 1 : 0]);
    $id = (int)$db->lastInsertId();
    [$a] = gpush_admin('POST', '/v1/users', ['username' => $user, 'password' => $pass]);
    [$b] = $a === 200 ? gpush_admin('PUT', '/v1/users/access', ['username' => $user, 'topic' => $topic, 'permission' => 'read-only']) : [0];
    if ($a !== 200 || $b !== 200) {
        gpush_ntfy_delete($user);
        $db->prepare('DELETE FROM gp_devices WHERE id = ?')->execute([$id]);
        throw new RuntimeException('GhostPush antwortet gerade nicht – bitte später noch einmal (auf dem Server: ghostnode push status).');
    }
    $db->prepare("UPDATE gp_devices SET state = 'ok' WHERE id = ?")->execute([$id]);
    gpush_cache_write();
    audit('GhostPush: Gerät hinzugefügt', $name, 'security');
    $host = (string)parse_url($c['PUSH_URL'], PHP_URL_HOST);
    return ['server' => $c['PUSH_URL'], 'topic' => $topic, 'user' => $user, 'pass' => $pass, 'name' => $name, 'link' => 'ntfy://' . $host . '/' . $topic];
}
/** ntfy-Benutzer löschen (offene Verbindungen enden damit sofort) – „gibt es nicht“ zählt als erledigt */
function gpush_ntfy_delete(string $user): bool {
    [$code, $body] = gpush_admin('DELETE', '/v1/users', ['username' => $user]);
    return $code === 200 || ($code === 400 && str_contains($body, 'does not exist'));
}
/** ein Gerät des Kontos entfernen (fremde Nummern sind wirkungslos) */
function gpush_device_remove(int $uid, int $id): bool {
    $db = site_db();
    $st = $db->prepare('SELECT id, ntfy_user FROM gp_devices WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    $d = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$d) return false;
    $db->prepare('DELETE FROM gp_queue WHERE device_id = ?')->execute([$d['id']]);
    if (gpush_ntfy_delete((string)$d['ntfy_user'])) $db->prepare('DELETE FROM gp_devices WHERE id = ?')->execute([$d['id']]);
    else $db->prepare("UPDATE gp_devices SET state = 'weg' WHERE id = ?")->execute([$d['id']]);   // Dienst nicht erreichbar: keine Meldungen mehr, der Lauf holt es nach
    gpush_cache_write();
    return true;
}
/** alle Geräte eines Kontos sofort entziehen (Sperre, Löschung, Abmelden aller Sitzungen) – ntfy und Browser; wirft nie; hängt der Dienst, wartet nur EIN Versuch */
function gpush_revoke_user(int $uid): void {
    try {
        $db = site_db();
        webpush_delete_all($uid);
        $db->prepare('DELETE FROM gp_web WHERE user_id = ?')->execute([$uid]);
        $st = $db->prepare('SELECT id, ntfy_user FROM gp_devices WHERE user_id = ?');
        $st->execute([$uid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;
        $db->prepare("UPDATE gp_devices SET state = 'weg' WHERE user_id = ?")->execute([$uid]);   // ab hier keine Meldung mehr; was unten nicht klappt, holt der Lauf nach
        foreach ($rows as $d) $db->prepare('DELETE FROM gp_queue WHERE device_id = ?')->execute([$d['id']]);
        gpush_cache_write();   // Notfall-Datei sofort neu, auch wenn der Dienst unten hängt
        foreach ($rows as $d) {
            if (!gpush_ntfy_delete((string)$d['ntfy_user'])) break;
            $db->prepare('DELETE FROM gp_devices WHERE id = ?')->execute([$d['id']]);
        }
        gpush_cache_write();
    } catch (Throwable $e) { error_log('gpush_revoke_user: ' . get_class($e)); }
}
/** Rechte eines Kontos haben sich geändert (Rollen, Zwei-Faktor): Notfall-Datei sofort neu – die Geräte selbst bleiben */
function gpush_rights_changed(int $uid): void {
    try {
        $st = site_db()->prepare('SELECT COUNT(*) FROM gp_devices WHERE user_id = ?');
        $st->execute([$uid]);
        if ((int)$st->fetchColumn() > 0) gpush_cache_write();
    } catch (Throwable $e) { error_log('gpush_rights_changed: ' . get_class($e)); }
}
/** „Alle anderen abmelden“: sofort nur in der Datenbank sperren – die Zugänge im Meldedienst räumt der Lauf auf (nichts wartet auf den Dienst) */
function gpush_revoke_all_except(int $keepUid): void {
    $db = site_db();
    webpush_db()->prepare('DELETE FROM push_subs WHERE user_id <> ?')->execute([$keepUid]);
    $db->prepare('DELETE FROM gp_web WHERE user_id <> ?')->execute([$keepUid]);
    $db->prepare('DELETE FROM gp_queue WHERE device_id IN (SELECT id FROM gp_devices WHERE user_id <> ?)')->execute([$keepUid]);
    $db->prepare("UPDATE gp_devices SET state = 'weg' WHERE user_id <> ?")->execute([$keepUid]);
    gpush_cache_write();
}
/** Kontolöschung: Geräte, Zähler (Einstellungen räumt konto_loeschen über KL_EINSTELLUNGEN ab) */
function gpush_delete_user(int $uid): void {
    gpush_revoke_user($uid);
    site_db()->prepare('DELETE FROM gp_throttle WHERE user_id = ?')->execute([$uid]);
}
/** „Meine Daten“: nie Thema, Benutzername oder Passwort */
function gpush_export(int $uid): array {
    $st = site_db()->prepare('SELECT name, created, last_ok FROM gp_devices WHERE user_id = ? ORDER BY id');
    $st->execute([$uid]);
    $dev = array_map(fn($r) => ['name' => $r['name'], 'angelegt' => date('c', (int)$r['created']), 'zuletzt_zugestellt' => (int)$r['last_ok'] ? date('c', (int)$r['last_ok']) : null], $st->fetchAll(PDO::FETCH_ASSOC));
    $web = array_map(fn($r) => ['browser' => $r['ua'], 'fuer' => array_values(array_filter([(int)$r['gp'] ? 'GhostPush' : '', (int)$r['nexus'] ? 'VRC Nexus' : ''])), 'angelegt' => date('c', (int)$r['created']), 'zuletzt_zugestellt' => (int)$r['last_ok'] ? date('c', (int)$r['last_ok']) : null], webpush_list($uid));
    if (!$dev && !$web && setting('gp_prefs_' . $uid, '') === '') return [];
    return ['geraete' => $dev, 'browser' => $web, 'einstellungen' => gpush_prefs($uid)];
}

// ---------------------------------------------------------------- Melden und Zustellen

/** Eintrag einer Art (Warnung oder Mitglied) oder null */
function gpush_art(string $art): ?array { return GPUSH_ARTEN[$art] ?? GPUSH_MEMBER_ARTEN[$art] ?? null; }
/** „r2m1“ → ['r' => 2, 'm' => 1]; Unbekanntes fällt weg */
function gpush_sky_counts(string $ref): array {
    $o = [];
    if (preg_match_all('/([rmqalpf])(\d{1,3})/', $ref, $m, PREG_SET_ORDER)) foreach ($m as [, $k, $n]) if ((int)$n > 0) $o[$k] = min(999, ($o[$k] ?? 0) + (int)$n);
    return $o;
}
function gpush_sky_ref(array $counts): string {
    $o = '';
    foreach (GPUSH_SKY_ARTEN as $k => $_) if (($n = (int)($counts[$k] ?? 0)) > 0) $o .= $k . min(999, $n);
    return $o;
}
function gpush_sky_add(string $a, string $b): string {
    $x = gpush_sky_counts($a);
    foreach (gpush_sky_counts($b) as $k => $n) $x[$k] = ($x[$k] ?? 0) + $n;
    return gpush_sky_ref($x);
}
/** Quelle einer Art darf (noch) melden? Fehler → nein */
function gpush_source_ok(int $uid, string $art): bool {
    if ($art !== 'sky_neu') return true;
    try { require_once __DIR__ . '/ghostsky_notify.php'; return gsn_push_may($uid); }
    catch (Throwable $e) { error_log('gpush_source_ok: ' . get_class($e)); return false; }
}
function gpush_text(string $art, string $ref): string {
    $t = gpush_art($art)[1];
    if ($art === 'sky_neu') {
        $o = [];
        foreach (gpush_sky_counts($ref) as $k => $n) $o[] = $n . ' ' . GPUSH_SKY_ARTEN[$k][$n === 1 ? 0 : 1];
        return $o ? 'GhostSky: ' . implode(', ', $o) . '.' : $t;
    }
    return str_contains($t, '%s') ? sprintf($t, GPUSH_DIENSTE[$ref] ?? 'Ein Dienst') : $t;
}
/** Zähler je Person: 1 = darf gesendet werden (und merkt sich den Zeitpunkt), 0 = gedrosselt */
function gpush_throttle(int $uid, string $key, int $gap, int $now): bool {
    $db = site_db();
    $st = $db->prepare('SELECT last FROM gp_throttle WHERE user_id = ? AND k = ?');
    $st->execute([$uid, $key]);
    $last = $st->fetchColumn();
    $st->closeCursor();
    if ($last !== false && $now - (int)$last < $gap) return false;
    $db->prepare('INSERT INTO gp_throttle (user_id, k, last, n) VALUES (?, ?, ?, 0) ON CONFLICT(user_id, k) DO UPDATE SET last = excluded.last')->execute([$uid, $key, $now]);
    return true;
}
/**
 * Ausfall/„läuft wieder“ ist ein ZUSTAND, der letzte Stand darf nie verloren gehen: wartet noch die gegenteilige Meldung, heben sich beide auf;
 * ist der Mindestabstand noch nicht um, kommt die Meldung danach. → Zeitpunkt der Zustellung, 0 = nichts zu melden
 */
function gpush_state_at(int $uid, array $ids, string $art, string $ref, int $gap, int $now): int {
    $db = site_db();
    $in = implode(',', array_map('intval', $ids));
    $del = $db->prepare("DELETE FROM gp_queue WHERE device_id IN ($in) AND art = ? AND ref = ? AND state = 'neu'");
    $del->execute([$art === 'dienst_aus' ? 'dienst_ok' : 'dienst_aus', $ref]);
    if ($del->rowCount() > 0) return 0;
    $st = $db->prepare("SELECT COUNT(*) FROM gp_queue WHERE device_id IN ($in) AND art = ? AND ref = ?");
    $st->execute([$art, $ref]);
    if ((int)$st->fetchColumn() > 0) return 0;
    if (gpush_throttle($uid, $art . '|' . $ref, $gap, $now)) return $now;
    $st = $db->prepare('SELECT last FROM gp_throttle WHERE user_id = ? AND k = ?');
    $st->execute([$uid, $art . '|' . $ref]);
    $at = (int)$st->fetchColumn() + $gap;
    $db->prepare('UPDATE gp_throttle SET last = ? WHERE user_id = ? AND k = ?')->execute([$at, $uid, $art . '|' . $ref]);
    return $at;
}
/** Tageszähler je Person (k = 'tag' für Warnungen, 'tagm' für Mitglieder-Meldungen): false = Obergrenze erreicht */
function gpush_day_cap(int $uid, bool $urgent, int $now, string $k = 'tag', ?int $cap = null): bool {
    $db = site_db();
    $day = (int)date('Ymd', $now);
    $st = $db->prepare('SELECT last, n FROM gp_throttle WHERE user_id = ? AND k = ?');
    $st->execute([$uid, $k]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    $n = $r && (int)$r['last'] === $day ? (int)$r['n'] : 0;
    if ($n >= ($cap ?? ($urgent ? GPUSH_DAY_CAP_URGENT : GPUSH_DAY_CAP))) return false;
    $db->prepare('INSERT INTO gp_throttle (user_id, k, last, n) VALUES (?, ?, ?, ?) ON CONFLICT(user_id, k) DO UPDATE SET last = excluded.last, n = excluded.n')->execute([$uid, $k, $day, $n + 1]);
    return true;
}
/**
 * Benachrichtigung an EIN Mitglied: nur eine Art aus GPUSH_MEMBER_ARTEN, nie Text, Absender oder Betreff. Legt je Ziel höchstens einen
 * wartenden Eintrag an → Zahl der Einträge. Wirft nie; in Webanfragen wird erst nach der Antwort zugestellt. $app = false: nur Browser.
 */
function gpush_send(int $uid, string $art, bool $app = true, string $ref = '', ?bool &$gedrosselt = null): int {
    $gedrosselt = false;
    try {
        if (!isset(GPUSH_MEMBER_ARTEN[$art]) || !gpush_member_ok($uid)) return 0;
        [$cat, , $urgent, $gap] = GPUSH_MEMBER_ARTEN[$art];
        $p = gpush_prefs($uid);
        if ($cat !== '' && !$p['member'][$cat]) return 0;
        $db = site_db();
        $merged = 0;   // mit Anzahl: wartende Einträge zählen mit (z. B. nach der Ruhezeit eine Summe)
        if ($ref !== '') foreach (['gp_web' => 'user_id = ?', 'gp_queue' => 'device_id IN (SELECT id FROM gp_devices WHERE user_id = ?)'] as $table => $mine) {
            $st = $db->prepare("SELECT id, ref FROM $table WHERE art = ? AND state = 'neu' AND $mine");
            $st->execute([$art, $uid]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $db->prepare("UPDATE $table SET ref = ? WHERE id = ? AND state = 'neu'")->execute([gpush_sky_add((string)$r['ref'], $ref), $r['id']]);
                $merged++;
            }
        }
        // zuerst die Ziele ohne wartenden Eintrag – sonst verbraucht eine Meldung, die nichts anlegt, Abstand und Tageskontingent
        $subs = [];
        if ($p['web']) {
            $st = $db->prepare('SELECT COUNT(*) FROM gp_web WHERE sub_id = ? AND art = ? AND user_id = ?');
            foreach (webpush_list($uid, 'gp') as $s) { $st->execute([(int)$s['id'], $art, $uid]); if (!(int)$st->fetchColumn()) $subs[] = (int)$s['id']; }
        }
        $devs = [];
        if ($app && $p['app']) {
            $st = $db->prepare("SELECT id FROM gp_devices d WHERE user_id = ? AND state = 'ok' AND NOT EXISTS (SELECT 1 FROM gp_queue q WHERE q.device_id = d.id AND q.art = ?)");
            $st->execute([$uid, $art]);
            $devs = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        }
        if (!$subs && !$devs) return $merged;
        $now = gpush_now();
        // GhostSky mit eigenem Tageszähler: ein reger Feed verbraucht nie das Kontingent der Postfach-Hinweise
        [$k, $cap] = $art === 'probe' ? ['tagp', GPUSH_TEST_DAY_CAP] : [$art === 'sky_neu' ? 'tagsky' : 'tagm', GPUSH_MEMBER_DAY_CAP];
        if (!gpush_throttle($uid, 'm|' . $art, $gap, $now) || !gpush_day_cap($uid, $urgent, $now, $k, $cap)) { gpush_count('gedrosselt'); $gedrosselt = !$merged; return $merged; }
        // created = frühester Versand: so lässt eine lange Ruhezeit die Meldung nicht verfallen
        $at = $urgent ? $now : max($now, gpush_quiet_end($p, $now));
        foreach ($subs as $id) $db->prepare("INSERT INTO gp_web (user_id, sub_id, art, ref, created, not_before, state) VALUES (?, ?, ?, ?, ?, ?, 'neu')")->execute([$uid, $id, $art, $ref, $at, $at]);
        foreach ($devs as $id) $db->prepare("INSERT INTO gp_queue (device_id, art, ref, created, not_before, tries, state) VALUES (?, ?, ?, ?, ?, 0, 'neu')")->execute([$id, $art, $ref, $at, $at]);
        if (gpush_cli()) gpush_flush(10, $uid, GPUSH_BUDGET_MAIL); else gpush_flush_later();
        return $merged + count($subs) + count($devs);
    } catch (Throwable $e) { error_log('gpush_send: ' . get_class($e)); return 0; }
}
/**
 * EINZIGE Stelle zum Melden: nur eine Art aus GPUSH_ARTEN und bei Diensten eine Kennung. Legt Einträge für alle Geräte der berechtigten Konten
 * an (höchstens eine je Art und Mindestabstand) → Zahl der Einträge. Wirft nie und wartet nie auf den Dienst.
 */
function gpush_melden(string $art, string $ref = '', ?int $nurUid = null): int {
    try {
        if (!isset(GPUSH_ARTEN[$art]) || !gpush_installed()) return 0;
        $ref = preg_match('/^[a-z0-9_-]{1,32}$/D', $ref) ? $ref : '';
        if (gpush_cli() && !gpush_db_ok()) return gpush_melden_ohne_db($art, $ref);
        [$cat, , $urgent, $gap] = GPUSH_ARTEN[$art];
        $now = gpush_now();
        $db = site_db();
        $st = $db->prepare("SELECT id, user_id FROM gp_devices WHERE state = 'ok' AND warn = 1" . ($nurUid !== null ? ' AND user_id = ?' : '') . ' ORDER BY user_id, id');
        $st->execute($nurUid !== null ? [$nurUid] : []);
        $per = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) $per[(int)$d['user_id']][] = (int)$d['id'];
        $added = 0;
        foreach ($per as $uid => $ids) {
            if (!gpush_eligible($uid)) { gpush_cache_write(); continue; }   // Recht verloren: Notfall-Datei sofort neu
            $p = gpush_prefs($uid);
            if ($cat !== '' && !$p['cats'][$cat]) continue;
            if ($cat === 'dienst') $at = gpush_state_at($uid, $ids, $art, $ref, $gap, $now);
            else $at = gpush_throttle($uid, $art . ($ref !== '' ? '|' . $ref : ''), $gap, $now) ? $now : 0;
            if ($at === 0 || !gpush_day_cap($uid, $urgent, $now)) { gpush_count('gedrosselt'); continue; }
            if (!$urgent) $at = max($at, gpush_quiet_end($p, $at));
            foreach ($ids as $id) {
                $db->prepare("INSERT INTO gp_queue (device_id, art, ref, created, not_before, tries, state) VALUES (?, ?, ?, ?, ?, 0, 'neu')")->execute([$id, $art, $ref, $at, $at]);   // die 12-Stunden-Frist zählt ab dem Ende der Ruhezeit
                $added++;
                $c = $db->prepare('SELECT id FROM gp_queue WHERE device_id = ? ORDER BY id DESC LIMIT 1 OFFSET ' . GPUSH_QUEUE_MAX);
                $c->execute([$id]);
                $old = $c->fetchColumn();
                $c->closeCursor();
                if ($old !== false) $db->prepare('DELETE FROM gp_queue WHERE device_id = ? AND id <= ?')->execute([$id, (int)$old]);
            }
        }
        if ($added && !gpush_cli()) gpush_flush_later();
        return $added;
    } catch (Throwable $e) { error_log('gpush_melden: ' . get_class($e)); return gpush_cli() ? gpush_melden_ohne_db($art, $ref) : 0; }   // direkt senden (wartet auf den Dienst) nur im Server-Lauf, nie in einer Webanfrage
}
function gpush_cli(): bool { return PHP_SAPI === 'cli' && empty($GLOBALS['__gp_web']); }
/** Antwortet die Datenbank? (site_db() beendet bei MySQL das Programm, wenn sie weg ist – gerade dann muss die Warnung aber hinaus) */
function gpush_db_ok(): bool {
    if (db_driver() !== 'mysql') return true;
    try { db_mysql_connect(db_cfg()); return true; } catch (Throwable $e) { return false; }
}
/** Webanfragen: erst die Antwort ausliefern, dann zustellen */
function gpush_flush_later(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) { session_write_close(); fastcgi_finish_request(); } else return;   // ohne FPM übernimmt der Server-Timer
        gpush_flush(10);
    });
}
function gpush_count(string $col, int $n = 1): void {
    if (!in_array($col, ['gesendet', 'fehler', 'gedrosselt'], true)) return;
    $day = date('Y-m-d', gpush_now());
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO gp_daily (day, gesendet, fehler, gedrosselt) VALUES (?, 0, 0, 0)')->execute([$day]);
    $db->prepare("UPDATE gp_daily SET $col = $col + ? WHERE day = ?")->execute([$n, $day]);
}
/** Mitglieder-Meldungen ruhen im Wartungsmodus (Server-Warnungen laufen weiter) */
function gpush_member_paused(): bool {
    try { return site_settings()['maintenance']; } catch (Throwable $e) { return true; }
}
/**
 * fällige Einträge zustellen (ntfy-App – Server-Warnungen zuerst –, dann Browser) → Zahl zugestellter; $nurUid begrenzt auf ein Konto.
 * Nach $budget Sekunden wird nichts Neues mehr angefangen, der Rest bleibt in der Warteschlange.
 */
function gpush_flush(int $limit = 50, ?int $nurUid = null, float $budget = GPUSH_BUDGET): int {
    $end = gpush_clock() + $budget;
    return gpush_flush_app($limit, $nurUid, $end) + gpush_flush_web($limit, $nurUid, $end);
}
/** hängen gebliebene Einträge (abgebrochener Lauf) wieder freigeben; der Versuch zählt schon seit dem Belegen */
function gpush_unstick(string $table, int $now): void {
    $db = site_db();
    $st = $db->prepare("DELETE FROM $table WHERE state = 'senden' AND claimed < ? AND tries > ?");
    $st->execute([$now - 300, count(GPUSH_BACKOFF)]);
    if ($st->rowCount() > 0) gpush_count('fehler', $st->rowCount());
    $db->prepare("UPDATE $table SET state = 'neu' WHERE state = 'senden' AND claimed < ?")->execute([$now - 300]);
}
/** Eintrag für diesen Lauf belegen: Zeitpunkt frisch lesen (sonst gäbe ein langer Lauf ihn sofort wieder frei), Versuch mitzählen */
function gpush_claim(string $table, int $id): bool {
    $st = site_db()->prepare("UPDATE $table SET state = 'senden', claimed = ?, tries = tries + 1 WHERE id = ? AND state = 'neu'");
    $st->execute([gpush_now(), $id]);
    return $st->rowCount() === 1;
}
/** ntfy-Weg: bricht beim ersten „nicht erreichbar“ ab */
function gpush_flush_app(int $limit, ?int $nurUid, float $end): int {
    $c = gpush_conf();
    if (!$c) return 0;
    $sent = 0;
    try {
        $db = site_db();
        $now = gpush_now();
        gpush_unstick('gp_queue', $now);
        $member = "q.art IN ('" . implode("','", array_keys(GPUSH_MEMBER_ARTEN)) . "')";
        $skip = gpush_member_paused() ? " AND NOT ($member)" : '';
        $st = $db->prepare("SELECT q.id, q.art, q.ref, q.created, q.device_id, d.user_id, d.topic, d.warn, d.state AS dstate FROM gp_queue q JOIN gp_devices d ON d.id = q.device_id
                            WHERE q.state = 'neu' AND q.not_before <= ?" . $skip . ($nurUid !== null ? ' AND d.user_id = ?' : '') . " ORDER BY CASE WHEN $member THEN 1 ELSE 0 END, q.id LIMIT " . max(1, min(200, $limit)));
        $st->execute($nurUid !== null ? [$now, $nurUid] : [$now]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $ok = [];
        foreach ($rows as $r) {
            if (gpush_clock() >= $end) break;
            if (!gpush_claim('gp_queue', (int)$r['id'])) continue;
            $uid = (int)$r['user_id'];
            $art = (string)$r['art'];
            if (isset(GPUSH_MEMBER_ARTEN[$art])) {
                $p = gpush_prefs($uid);
                $cat = GPUSH_MEMBER_ARTEN[$art][0];
                $may = ($ok['m' . $uid] ??= gpush_member_ok($uid)) && $p['app'] && ($cat === '' || $p['member'][$cat]) && gpush_source_ok($uid, $art);
            } else $may = isset(GPUSH_ARTEN[$art]) && (int)$r['warn'] === 1 && ($ok[$uid] ??= gpush_eligible($uid));
            $topic = (string)crypto_decrypt('ghostpush', (string)$r['topic']);
            if (!$may || $r['dstate'] !== 'ok' || !preg_match('/^gn_[0-9a-f]{32}$/D', $topic) || gpush_now() - (int)$r['created'] > GPUSH_QUEUE_TTL) {
                $db->prepare('DELETE FROM gp_queue WHERE id = ?')->execute([$r['id']]);
                continue;
            }
            [$code] = gpush_publish($c, $topic, $art, (string)$r['ref']);
            if ($code === 200) {
                $db->prepare('DELETE FROM gp_queue WHERE id = ?')->execute([$r['id']]);
                $db->prepare('UPDATE gp_devices SET last_ok = ? WHERE id = ?')->execute([gpush_now(), $r['device_id']]);
                gpush_count('gesendet');
                $sent++;
                continue;
            }
            gpush_retry('gp_queue', (int)$r['id']);
            if ($code === 0) break;
        }
    } catch (Throwable $e) { error_log('gpush_flush: ' . get_class($e)); }
    return $sent;
}
/** nach einem Fehlschlag: später noch einmal oder aufgeben (der Versuch ist seit dem Belegen gezählt) */
function gpush_retry(string $table, int $id): void {
    $db = site_db();
    $st = $db->prepare("SELECT tries FROM $table WHERE id = ?");
    $st->execute([$id]);
    $tries = (int)$st->fetchColumn();
    $st->closeCursor();
    if ($tries > count(GPUSH_BACKOFF)) { $db->prepare("DELETE FROM $table WHERE id = ?")->execute([$id]); gpush_count('fehler'); }
    else $db->prepare("UPDATE $table SET state = 'neu', not_before = ? WHERE id = ?")->execute([gpush_now() + GPUSH_BACKOFF[max(1, $tries) - 1], $id]);
}
/** Web-Push an EIN Abo (Test-Haken $GLOBALS['__gp_webpush']) → zugestellt? */
function gpush_web_deliver(array $sub, array $payload): bool {
    return isset($GLOBALS['__gp_webpush']) ? (int)$GLOBALS['__gp_webpush']((int)$sub['user_id'], $payload) > 0 : webpush_deliver_sub($sub, $payload);
}
/** Browser-Weg: braucht kein ntfy; je Abo ein Eintrag, damit nichts doppelt ankommt */
function gpush_flush_web(int $limit, ?int $nurUid, float $end): int {
    $sent = 0;
    try {
        if (gpush_member_paused()) return 0;
        $db = site_db();
        $now = gpush_now();
        gpush_unstick('gp_web', $now);
        $st = $db->prepare("SELECT id, user_id, sub_id, art, ref, created FROM gp_web WHERE state = 'neu' AND not_before <= ?" . ($nurUid !== null ? ' AND user_id = ?' : '') . ' ORDER BY id LIMIT ' . max(1, min(200, $limit)));
        $st->execute($nurUid !== null ? [$now, $nurUid] : [$now]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (gpush_clock() >= $end) break;
            if (!gpush_claim('gp_web', (int)$r['id'])) continue;
            $uid = (int)$r['user_id'];
            $art = (string)$r['art'];
            $a = GPUSH_MEMBER_ARTEN[$art] ?? null;
            $p = gpush_prefs($uid);
            $s = webpush_db()->prepare('SELECT * FROM push_subs WHERE id = ? AND user_id = ? AND gp = 1');
            $s->execute([(int)$r['sub_id'], $uid]);
            $sub = $s->fetch(PDO::FETCH_ASSOC);
            $s->closeCursor();
            if (!$a || !$sub || gpush_now() - (int)$r['created'] > GPUSH_QUEUE_TTL || !$p['web'] || ($a[0] !== '' && !$p['member'][$a[0]]) || !gpush_member_ok($uid) || !gpush_source_ok($uid, $art)) {
                $db->prepare('DELETE FROM gp_web WHERE id = ?')->execute([$r['id']]);
                continue;
            }
            try { $done = gpush_web_deliver($sub, ['title' => 'GhostNode', 'body' => gpush_text($art, (string)$r['ref']), 'tag' => $art, 'url' => $a[4]]); } catch (Throwable $e) { $done = false; }
            if ($done) { $db->prepare('DELETE FROM gp_web WHERE id = ?')->execute([$r['id']]); gpush_count('gesendet'); $sent++; }
            else gpush_retry('gp_web', (int)$r['id']);   // ist das Abo abgelaufen und entfernt, fällt der Eintrag beim nächsten Lauf weg
        }
    } catch (Throwable $e) { error_log('gpush_flush_web: ' . get_class($e)); }
    return $sent;
}
/** eine Meldung an ein Thema: Titel immer „GhostNode“, Text aus der Liste, Klick führt zur Seite (Inhalt dort erst nach Anmeldung) */
function gpush_publish(array $c, string $topic, string $art, string $ref): array {
    $msg = ['topic' => $topic, 'title' => 'GhostNode', 'message' => gpush_text($art, $ref), 'priority' => gpush_art($art)[2] ? 5 : 3];
    if (preg_match('~^https://[a-z0-9.-]+$~', $c['PUSH_SITE'] ?? '')) $msg['click'] = $c['PUSH_SITE'] . '/' . (GPUSH_MEMBER_ARTEN[$art][4] ?? 'me.php?tab=push');
    return gpush_http('POST', '/', $c['PUSH_SEND_TOKEN'], $msg);
}

// ---------------------------------------------------------------- Notfall ohne Datenbank

function gpush_cache_file(): string { return DATA_DIR . '/ghostpush_ziele.php'; }
/** Ziele (nur berechtigte Konten, Thema verschlüsselt) für den Fall, dass die Datenbank selbst ausgefallen ist */
function gpush_cache_write(): void {
    try {
        $rows = site_db()->query("SELECT id, user_id, topic FROM gp_devices WHERE state = 'ok' AND warn = 1")->fetchAll(PDO::FETCH_ASSOC);
        $list = [];
        foreach ($rows as $r) if (gpush_eligible((int)$r['user_id'])) $list[] = ['topic' => $r['topic'], 'cats' => array_keys(array_filter(gpush_prefs((int)$r['user_id'])['cats']))];
        secure_save(gpush_cache_file(), ['ziele' => $list]);
        @chmod(gpush_cache_file(), 0600);
    } catch (Throwable $e) { error_log('gpush_cache_write: ' . get_class($e)); }
}
/** direkt zustellen, wenn die Datenbank nicht antwortet (nur dringende Arten, je Art höchstens alle 15 Minuten) */
function gpush_melden_ohne_db(string $art, string $ref): int {
    try {
        if (!isset(GPUSH_ARTEN[$art]) || !GPUSH_ARTEN[$art][2] || $art === 'test') return 0;
        $c = gpush_conf();
        $f = gpush_cache_file();
        if (!$c || !is_file($f)) return 0;
        $mark = $f . '.' . $art . ($ref !== '' && isset(GPUSH_DIENSTE[$ref]) ? '.' . $ref : '') . '.zeit';
        if (is_file($mark) && gpush_now() - (int)filemtime($mark) < 900) return 0;
        @touch($mark, gpush_now());
        $n = 0;
        foreach ((array)(secure_load($f, [])['ziele'] ?? []) as $z) {
            $topic = (string)crypto_decrypt('ghostpush', (string)($z['topic'] ?? ''));
            if (!preg_match('/^gn_[0-9a-f]{32}$/D', $topic) || !in_array(GPUSH_ARTEN[$art][0], (array)($z['cats'] ?? []), true)) continue;
            [$code] = gpush_publish($c, $topic, $art, $ref);
            if ($code !== 200) break;
            $n++;
        }
        return $n;
    } catch (Throwable $e) { error_log('gpush_melden_ohne_db: ' . get_class($e)); return 0; }
}

// ---------------------------------------------------------------- Abgleich (Server-Timer)

/** Zugang aller Konten entfernen, die nicht (mehr) berechtigt sind, Warn-Kennzeichen zurücknehmen, verwaiste ntfy-Benutzer löschen – und Geräte, die der Dienst nicht (mehr) kennt */
function gpush_reconcile(): int {
    if (!gpush_installed()) return 0;
    $db = site_db();
    $removed = 0;
    $known = [];
    $elig = [];
    $rows = $db->query('SELECT id, user_id, ntfy_user, state, created, warn FROM gp_devices')->fetchAll(PDO::FETCH_ASSOC);
    // zuerst Warn-Kennzeichen zurücknehmen und die Notfall-Datei neu schreiben – vor jeder Anfrage an den (vielleicht hängenden) Dienst
    $lost = false;
    foreach ($rows as $d) {
        $uid = (int)$d['user_id'];
        $elig[$uid] ??= gpush_member_ok($uid);
        if ((int)$d['warn'] === 1 && !gpush_eligible($uid)) { $db->prepare('UPDATE gp_devices SET warn = 0 WHERE id = ?')->execute([$d['id']]); $lost = true; }
    }
    if ($lost) gpush_cache_write();
    foreach ($rows as $d) {
        $uid = (int)$d['user_id'];
        if ($d['state'] === 'weg' || !$elig[$uid] || ($d['state'] === 'neu' && gpush_now() - (int)$d['created'] > 600)) { gpush_device_remove($uid, (int)$d['id']); $removed++; }
        else $known[(string)$d['ntfy_user']] = true;
    }
    [$code, $body] = gpush_admin('GET', '/v1/users');
    $list = $code === 200 ? (array)json_decode($body, true) : [];
    $there = array_column($list, 'username');
    if (in_array('gn-admin', $there, true)) {   // z. B. nach Neueinrichtung oder Wiederherstellung: solche Geräte bekämen nie etwas, stünden aber als „in Ordnung“ da
        $st = $db->prepare('DELETE FROM gp_devices WHERE ntfy_user = ? AND created < ?');
        foreach (array_diff(array_keys($known), $there) as $name) {
            $st->execute([$name, gpush_now() - 600]);
            if ($st->rowCount() > 0) { $removed++; audit('GhostPush: Gerät ohne Zugang im Meldedienst entfernt', 'bitte neu hinzufügen', 'security', []); }
        }
    }
    foreach ($list as $u) {
        $name = (string)($u['username'] ?? '');
        if (!str_starts_with($name, 'gn-geraet-') || isset($known[$name])) continue;
        $st = $db->prepare('SELECT 1 FROM gp_devices WHERE ntfy_user = ?');   // gerade eben angelegt?
        $st->execute([$name]);
        $exists = $st->fetchColumn() !== false;
        $st->closeCursor();
        if (!$exists && gpush_ntfy_delete($name)) $removed++;
    }
    return $removed;
}
/** Aufräumen, unabhängig von ntfy und vom Zustellen: abgelaufene Einträge, Tageszähler nach 30 Tagen, Abstände nach 7 Tagen */
function gpush_cleanup(): void {
    try {
        $db = site_db();
        $now = gpush_now();
        foreach (['gp_web', 'gp_queue'] as $t) $db->prepare("DELETE FROM $t WHERE created < ?")->execute([$now - GPUSH_QUEUE_TTL]);
        $db->prepare('DELETE FROM gp_daily WHERE day < ?')->execute([date('Y-m-d', $now - 30 * 86400)]);
        $db->prepare("DELETE FROM gp_throttle WHERE k IN ('tag', 'tagm', 'tagp', 'tagsky', 'add') AND last < ?")->execute([(int)date('Ymd', $now - 30 * 86400)]);   // last = Tag als JJJJMMTT
        $db->prepare("DELETE FROM gp_throttle WHERE k NOT IN ('tag', 'tagm', 'tagp', 'tagsky', 'add') AND last < ?")->execute([$now - 7 * 86400]);
    } catch (Throwable $e) { error_log('gpush_cleanup: ' . get_class($e)); }
}
/** ein Lauf: Aufräumen (immer zuerst), Abgleich, Zustellung */
function gpush_tick(): array {
    gpush_cleanup();
    if (!gpush_installed()) { gpush_flush(100); return ['installed' => false]; }
    $removed = gpush_reconcile();
    $sent = gpush_flush(100);
    gpush_cache_write();
    return ['installed' => true, 'entfernt' => $removed, 'gesendet' => $sent];
}
