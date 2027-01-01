<?php
/**
 * 8.1: 🩺 Status-Seite für alle Dienste – Website, Datenbank, Nexus-Schnittstelle, HypeRate-Weiterleitung, Discord-Bot.
 * Geprüft von der Aufgabe „status“ (alle 15 min, Admin → System → Aufgaben). Verlauf und Störungen liegen in DATA_DIR/status.json.
 * Bei einem Wechsel (gestört ↔ wieder da) geht eine Meldung an den Status-Webhook (Einstellung „status_webhook“, z. B. Discord) – signiert wie die Mitglieder-Webhooks.
 * 9.6: Alle öffentlichen Dienste (Live, Mastodon, Mail, Webmail, Panel, Mumble, F-Droid, D2-Vermittlung …) – nur wenn eingerichtet (Stand des Server-Agents
 * /var/lib/ghostnode/status.json + Module); 90-Tage-Verlauf in Tabelle status_days (Tageszähler, alt wird gelöscht), Hinweise der Verwaltung in status_notes.
 * Öffentlich sind nur Name, Zustand, Antwortzeit und Verfügbarkeit – nie Rechner-Namen, Ports oder Fehlertexte (st_public_msg).
 * Externe Adressen sind einstellbar (Einstellung „status_targets“, JSON); ohne Einstellung die bekannten GhostNode-Dienste.
 */
require_once APP_ROOT . '/inc/core/common.php';

const ST_KEEP = 672;   // 7 Tage à 15 min
const ST_DEFAULT_TARGETS = [
    'hr'  => ['💓', 'HypeRate-Weiterleitung', 'https://hr.ghostnode-labs.dev/health'],
    'bot' => ['🤖', 'Discord-Bot & Dashboard', 'https://discord.ghostnode-labs.dev/health'],
];

function st_file(): string { return DATA_DIR . '/status.json'; }
function st_load(): array { $f = st_file(); $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null; return is_array($j) ? $j + ['hist' => [], 'last' => [], 'incidents' => [], 'at' => 0] : ['hist' => [], 'last' => [], 'incidents' => [], 'at' => 0]; }
function st_save(array $s): void { $tmp = st_file() . '.tmp'; file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX); rename($tmp, st_file()); }

/** Ziele: [id => [icon, name, url]] – nur https */
function st_targets(): array {
    $t = json_decode(setting('status_targets', ''), true);
    $out = [];
    foreach ((is_array($t) ? $t : ST_DEFAULT_TARGETS) as $id => $v) {
        if (!preg_match('/^[a-z0-9_-]{1,20}$/', (string)$id) || !is_array($v) || count($v) < 3 || !preg_match('#^https://[^\s]+$#', (string)$v[2])) continue;
        $out[$id] = [mb_substr((string)$v[0], 0, 4), mb_substr((string)$v[1], 0, 40), (string)$v[2]];
    }
    return $out;
}
/** einen externen Dienst abfragen → [ok, ms, msg]. $fetch(url) → [httpCode, body] (für Tests austauschbar) */
function st_probe(string $url, ?callable $fetch = null): array {
    $t0 = microtime(true);
    try {
        if ($fetch) [$code, $body] = $fetch($url);
        else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'GhostNode-Status']);
            $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
            if ($code === 0) return [false, (int)round((microtime(true) - $t0) * 1000), $err !== '' ? mb_substr($err, 0, 80) : 'keine Antwort'];
        }
    } catch (Throwable $e) { return [false, (int)round((microtime(true) - $t0) * 1000), mb_substr($e->getMessage(), 0, 80)]; }
    $ms = (int)round((microtime(true) - $t0) * 1000);
    if ($code < 200 || $code >= 300) return [false, $ms, 'HTTP ' . $code];
    $j = json_decode((string)$body, true);
    if (is_array($j) && array_key_exists('ok', $j) && !$j['ok']) return [false, $ms, 'meldet Störung'];
    return [true, $ms, $ms > 3000 ? 'langsam' : 'ok'];
}
/** alle Prüfungen → [id => [icon, name, ok, ms, msg]] */
function st_check(?callable $fetch = null, ?callable $tcp = null): array {
    $r = [];
    $t0 = microtime(true);
    try { site_db()->query('SELECT 1')->fetchColumn(); $r['db'] = ['🗄', 'Datenbank', true, (int)round((microtime(true) - $t0) * 1000), 'ok']; }
    catch (Throwable $e) { $r['db'] = ['🗄', 'Datenbank', false, 0, 'nicht erreichbar']; }
    $w = is_writable(DATA_DIR);
    $r['site'] = ['🌐', 'Website', $w, 0, $w ? 'ok' : 'Datenordner nicht beschreibbar'];
    $r['api'] = ['🥽', 'Nexus-Schnittstelle (App ↔ Website)', $r['db'][2] && is_file(APP_ROOT . '/client.php'), 0, $r['db'][2] ? 'ok' : 'Datenbank fehlt'];
    foreach (st_targets() as $id => [$ic, $name, $url]) { [$ok, $ms, $msg] = st_probe($url, $fetch); $r[$id] = [$ic, $name, $ok, $ms, $msg]; }
    // 9.6: weitere öffentliche Dienste (nur wenn eingerichtet); mit Test-$fetch ohne $tcp keine echten Verbindungen
    foreach (st_public_services() as $id => [$ic, $name, $kind, $a, $b]) {
        if (isset($r[$id])) continue;
        if ($kind === 'unit') { $r[$id] = [$ic, $name, (bool)$a, 0, $a ? 'ok' : 'nicht aktiv']; continue; }
        if ($kind === 'http') { [$ok, $ms, $msg] = st_http($a, $b, $fetch); }
        elseif ($fetch && !$tcp) continue;
        else { [$ok, $ms, $msg] = st_tcp($a, (int)$b, $tcp); }
        $r[$id] = [$ic, $name, $ok, $ms, $msg];
    }
    return $r;
}
/** Stand des Server-Agents (status.json) oder null; frisch = nicht älter als 15 min */
function st_agent(): ?array {
    if (isset($GLOBALS['__st_agent'])) return $GLOBALS['__st_agent'] ?: null;
    $f = (defined('SV_DIR') ? SV_DIR : '/var/lib/ghostnode') . '/status.json';
    if (!@is_readable($f)) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) && (int)($j['time'] ?? 0) > time() - 900 ? $j : null;
}
/** Kennzeichen: Dienst aus der Liste des Agents laufend? true/false, null = unbekannt/nicht eingerichtet */
function st_agent_unit(?array $ag, string $unit): ?bool {
    foreach ((array)($ag['services'] ?? []) as $sv) if (is_array($sv) && ($sv['name'] ?? '') === $unit) return (bool)($sv['active'] ?? false);
    return null;
}
/**
 * Öffentliche Dienste, die hier eingerichtet sind: id => [icon, name, art, a, b]
 *   art 'http' → a = URL, b = erlaubte Codes ('2xx' | '2xx3xx' | '405'); 'tcp' → a = Host, b = Port; 'unit' → a = läuft? (nur Agent-Angabe)
 * Erkennung wie die Module: Agent (Pelican, Mastodon, Pixelfed, Mail, Dienste), Mailcow-Datei, F-Droid-Stand, D2-Zugang.
 */
function st_public_services(): array {
    $out = []; $ag = st_agent();
    $base = rtrim(me_site_url_safe(), '/');
    $host = (string)parse_url($base, PHP_URL_HOST);
    $out['live'] = null;
    if (st_agent_unit($ag, 'ghostnode-live') !== null) $out['live'] = ['⚡', 'Nexus Live (Echtzeit)', 'http', $base . '/live/health', '2xx'];
    else unset($out['live']);
    $m = $ag['mastodon'] ?? null;
    if (is_array($m) && !empty($m['installed']) && preg_match('#^https://[a-z0-9.-]+$#i', (string)($m['url'] ?? ''))) $out['mastodon'] = ['🐘', 'GhostSocials (Mastodon)', 'http', $m['url'] . '/health', '2xx'];
    // Mail: Mailcow (Datei) oder eigener Stack (Agent); Webmail/SOGo nur mit Mailcow
    $mh = '';
    if (function_exists('mcow_host') && function_exists('mcow_installed') && mcow_installed()) $mh = mcow_host();
    elseif (is_array($ag['mail'] ?? null) && !empty($ag['mail']['on']) && $host !== '') $mh = 'mail.' . preg_replace('/^www\./', '', $host);
    if ($mh !== '' && preg_match('/^[a-z0-9.-]{4,200}$/i', $mh)) {
        $out['smtp'] = ['✉️', 'GhostMail senden (SMTP)', 'tcp', $mh, 465];
        $out['imap'] = ['📥', 'GhostMail abrufen (IMAP)', 'tcp', $mh, 993];
        if (function_exists('mcow_installed') && mcow_installed()) $out['webmail'] = ['📬', 'GhostMail Webmail (SOGo)', 'http', 'https://' . $mh . '/SOGo/', '2xx3xx'];
    }
    $p = $ag['pelican'] ?? null;
    if (is_array($p) && !empty($p['installed']) && preg_match('#^https://[a-z0-9.-]+$#i', (string)($p['url'] ?? ''))) {
        $out['panel'] = ['🎮', 'GhostServers (Pelican)', 'http', $p['url'] . '/', '2xx3xx'];
        if (array_key_exists('wings', $p) && $p['wings'] !== null) $out['wings'] = ['🛰', 'Gameserver-Wings', 'unit', (bool)$p['wings'], null];
    }
    $px = $ag['pixelfed'] ?? null;   // 📸 Pixelfed (Block gn-pixelfed): /api/v1/instance antwortet ohne Anmeldung (bei Not-Aus/Wartung 503 → „gestört“)
    if (is_array($px) && !empty($px['installed']) && preg_match('#^https://[a-z0-9.-]+$#i', (string)($px['url'] ?? ''))) $out['pixelfed'] = ['📸', 'GhostPictures (Pixelfed)', 'http', $px['url'] . '/api/v1/instance', '2xx'];
    $mx = $ag['matrix'] ?? null;   // 💬 GhostChat (Block gn-matrix): /_matrix/client/versions antwortet ohne Anmeldung (bei Not-Aus 503 → „gestört“)
    if (is_array($mx) && !empty($mx['installed']) && preg_match('#^https://[a-z0-9.-]+$#i', (string)($mx['url'] ?? ''))) $out['matrix'] = ['💬', 'GhostChat (Matrix)', 'http', $mx['url'] . '/_matrix/client/versions', '2xx'];
    // ☁️ GhostCloud (Nextcloud, Block gn-nextcloud): öffentliches status.php (JSON installed/maintenance) – Wartung gilt als gestört
    $nc = $ag['nextcloud'] ?? null;
    if (is_array($nc) && !empty($nc['installed']) && preg_match('#^https://[a-z0-9.-]+$#i', (string)($nc['url'] ?? ''))) $out['nextcloud'] = ['☁️', 'GhostCloud (Nextcloud)', 'http', $nc['url'] . '/status.php', 'nextcloud'];
    // GhostDocs (Collabora): nur wenn Office an ist
    if (is_array($nc) && !empty($nc['installed']) && !empty($nc['office']) && preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/i', (string)($nc['office_host'] ?? ''))) $out['ghostdocs'] = ['📝', 'GhostDocs (Collabora)', 'http', 'https://' . $nc['office_host'] . '/hosting/discovery', '2xx3xx'];
    // 📝 GhostPad (CryptPad, Block gn-docs): Startseite des CryptPad-Hosts
    $dc = $ag['docs'] ?? null;
    if (is_array($dc) && !empty($dc['installed']) && preg_match('#^https://[a-z0-9.-]+$#i', (string)($dc['url'] ?? ''))) $out['cryptpad'] = ['📝', 'GhostPad (CryptPad)', 'http', $dc['url'] . '/', '2xx3xx'];
    // 📤 GhostDrop (Block gn-upload): eingerichtet = upload.conf da; geprüft wird die statische Stilvorlage (/assets/up.css) der eigenen Herkunft up.<domain>
    if (is_file(APP_ROOT . '/inc/modules/upload.php')) {
        try {
            require_once APP_ROOT . '/inc/modules/upload.php';
            if (function_exists('upl_configured') && upl_configured()) $out['ghostdrop'] = ['📤', 'GhostDrop', 'http', upl_base() . '/assets/up.css', '2xx'];
        } catch (Throwable $e) { /* nicht eingerichtet */ }
    }
    // GhostPush (Block gn-push): nur wenn eingerichtet; nginx gibt dort nur /v1/health und die Geräte-Themen frei
    if (is_file(APP_ROOT . '/inc/modules/ghostpush.php')) {
        require_once APP_ROOT . '/inc/modules/ghostpush.php';
        if ($gp = gpush_conf()) $out['push'] = ['🔔', 'GhostPush', 'http', $gp['PUSH_URL'] . '/v1/health', '2xx'];
    }
    // GhostSky (Block gn-sky): nur wenn eingerichtet; /xrpc/_health antwortet ohne Anmeldung
    if (is_file(APP_ROOT . '/inc/modules/ghostsky.php')) {
        require_once APP_ROOT . '/inc/modules/ghostsky.php';
        if ($sky = gsky_conf()) $out['sky'] = ['🌤', 'GhostSky', 'http', $sky['SKY_URL'] . '/xrpc/_health', '2xx'];
    }
    // GhostLabels: nur wenn eingerichtet; /xrpc/_health antwortet ohne Anmeldung
    if (is_file(APP_ROOT . '/inc/modules/ghostlabels.php')) {
        require_once APP_ROOT . '/inc/modules/ghostlabels.php';
        if ($lb = lbl_conf()) $out['ghostlabels'] = ['🏷', 'GhostLabels', 'http', 'https://' . $lb['host'] . '/xrpc/_health', '2xx'];
    }
    // 🔗 GhostLinks (Block gn-links): Meldeseite der Kurz-Domain („/“ leitet auf die Webseite weiter)
    $gl = strtolower((string)($_SERVER['GN_LINKS_HOST'] ?? getenv('GN_LINKS_HOST')));
    if (preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $gl)) $out['ghostlinks'] = ['🔗', 'GhostLinks', 'http', 'https://' . $gl . '/_melden', '2xx'];
    if (st_agent_unit($ag, 'mumble-server') !== null && $host !== '') $out['mumble'] = ['🎙', 'GhostVoice (Mumble)', 'tcp', $host, 64738];
    if (function_exists('fd_info') || is_file(APP_ROOT . '/inc/modules/fdroid.php')) {
        require_once APP_ROOT . '/inc/modules/fdroid.php';
        try { $fd = fd_info(); if (!empty($fd['published'])) $out['fdroid'] = ['📲', 'F-Droid-Paketquelle', 'http', $fd['repo_url'] . '/index-v2.json', '2xx']; } catch (Throwable $e) { /* nicht eingerichtet */ }
    }
    if (is_file(APP_ROOT . '/inc/modules/d2.php')) {
        require_once APP_ROOT . '/inc/modules/d2.php';
        try { if (function_exists('d2_oauth') && d2_oauth()) $out['d2'] = ['🛡', 'D2-Nexus-Anmeldung', 'http', $base . '/d2auth.php', '405']; } catch (Throwable $e) { /* nicht eingerichtet */ }
    }
    return $out;
}
function me_site_url_safe(): string { require_once APP_ROOT . '/inc/modules/me.php'; return me_site(); }
/** HTTP-Prüfung mit erlaubten Codes → [ok, ms, msg]; $fetch(url) → [code, body] zum Austauschen */
function st_http(string $url, string $codes, ?callable $fetch = null): array {
    if (!preg_match('#^https://[^\s]+$#', $url)) return [false, 0, 'ungültig'];
    $t0 = microtime(true);
    try {
        $body = '';
        if ($fetch) { $fr = $fetch($url); $code = (int)($fr[0] ?? 0); $body = (string)($fr[1] ?? ''); }
        else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOBODY => false, CURLOPT_USERAGENT => 'GhostNode-Status',
                // ganz normaler Abruf ohne Range (sonst 206 bzw. Fehler je nach Dienst), nach 16 KB wird abgebrochen
                CURLOPT_WRITEFUNCTION => function ($c, string $d) use (&$body): int { $body .= $d; return strlen($body) > 16384 ? 0 : strlen($d); }]);
            curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
            if ($code === 0) return [false, (int)round((microtime(true) - $t0) * 1000), $err !== '' ? mb_substr($err, 0, 80) : 'keine Antwort'];
        }
    } catch (Throwable $e) { return [false, (int)round((microtime(true) - $t0) * 1000), mb_substr($e->getMessage(), 0, 80)]; }
    $ms = (int)round((microtime(true) - $t0) * 1000);
    if ($codes === 'nextcloud') {   // GhostCloud: öffentliches status.php (JSON) – installed:true + maintenance:false = ok; Wartung (auch als 503) = gestört
        $j = json_decode(substr($body, 0, 16384), true);
        if (is_array($j) && !empty($j['maintenance'])) return [false, $ms, 'Wartung'];
        if (($code === 200 || $code === 206) && is_array($j) && ($j['installed'] ?? null) === true && ($j['maintenance'] ?? null) === false) return [true, $ms, $ms > 3000 ? 'langsam' : 'ok'];
        return [false, $ms, $code === 200 ? 'ungültig' : 'HTTP ' . $code];
    }
    $good = $codes === '405' ? $code === 405 : ($code >= 200 && $code < ($codes === '2xx3xx' ? 400 : 300) || $code === 206);
    // 503 mit Wartungsseite (z. B. Laravel/Pelican „artisan down“): als Wartung kennzeichnen statt als unbekannter Fehler
    if ($code === 503 && preg_match('/\b(maintenance|wartung|wartungsmodus)\b/i', substr($body, 0, 16384))) return [false, $ms, 'Wartung'];
    if (!$good) return [false, $ms, 'HTTP ' . $code];
    return [true, $ms, $ms > 3000 ? 'langsam' : 'ok'];
}
/** TCP-Verbindung → [ok, ms, msg]; $tcp(host, port) → bool zum Austauschen */
function st_tcp(string $host, int $port, ?callable $tcp = null): array {
    $t0 = microtime(true);
    try {
        if ($tcp) $ok = (bool)$tcp($host, $port);
        else { $fp = @stream_socket_client('tcp://' . $host . ':' . $port, $en, $es, 3); $ok = (bool)$fp; if ($fp) fclose($fp); }
    } catch (Throwable $e) { $ok = false; }
    $ms = (int)round((microtime(true) - $t0) * 1000);
    return [$ok, $ms, $ok ? ($ms > 3000 ? 'langsam' : 'ok') : 'keine Verbindung'];
}
/** Zustand für die Anzeige: up | degraded | down */
function st_state(bool $ok, string $msg): string { return !$ok ? 'down' : ($msg === 'langsam' ? 'degraded' : 'up'); }
/** Text ohne Rechner-Namen, Ports, Fehlertexte – nur das, was öffentlich sein darf */
function st_public_msg(bool $ok, string $msg): string {
    if ($ok) return $msg === 'langsam' ? 'langsam' : 'ok';
    if ($msg === 'Wartung') return 'Wartung (503)';
    return preg_match('/^HTTP (\d{3})$/', $msg, $m) ? 'Fehler (' . $m[1] . ')' : 'nicht erreichbar';
}

// ---------- 9.6: Tabellen (nur hinzufügen, beim ersten Gebrauch) ----------
const ST_DAYS_KEEP = 90;
function st_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    $db->exec("CREATE TABLE IF NOT EXISTS status_days (
        svc     TEXT NOT NULL,
        daynum  INTEGER NOT NULL,
        n       INTEGER NOT NULL DEFAULT 0,
        up      INTEGER NOT NULL DEFAULT 0,
        deg     INTEGER NOT NULL DEFAULT 0,
        down    INTEGER NOT NULL DEFAULT 0,
        ms_sum  INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (svc, daynum)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS status_notes (
        id      INTEGER PRIMARY KEY AUTOINCREMENT,
        svc     TEXT NOT NULL DEFAULT '',
        title   TEXT NOT NULL DEFAULT '',
        body    TEXT NOT NULL DEFAULT '',
        state   TEXT NOT NULL DEFAULT 'open',
        created INTEGER NOT NULL DEFAULT 0,
        updated INTEGER NOT NULL DEFAULT 0,
        author  TEXT NOT NULL DEFAULT ''
    )");
}
function st_daynum(int $t): int { return (int)date('Ymd', $t); }
/** Messung in den Tageszähler eintragen; alte Tage und lang erledigte Hinweise löschen */
function st_days_add(array $res, int $now): void {
    st_schema();
    $db = site_db(); $d = st_daynum($now);
    $up = $db->prepare('UPDATE status_days SET n = n + 1, up = up + ?, deg = deg + ?, down = down + ?, ms_sum = ms_sum + ? WHERE svc = ? AND daynum = ?');
    $in = $db->prepare('INSERT INTO status_days (svc, daynum, n, up, deg, down, ms_sum) VALUES (?, ?, 1, ?, ?, ?, ?)');
    foreach ($res as $id => [$ic, $name, $ok, $ms, $msg]) {
        $st = st_state((bool)$ok, (string)$msg);
        $a = [$st === 'up' ? 1 : 0, $st === 'degraded' ? 1 : 0, $st === 'down' ? 1 : 0, max(0, (int)$ms)];
        $up->execute(array_merge($a, [(string)$id, $d]));
        if ($up->rowCount() === 0) $in->execute(array_merge([(string)$id, $d], $a));
    }
    $db->prepare('DELETE FROM status_days WHERE daynum < ?')->execute([st_daynum($now - (ST_DAYS_KEEP + 1) * 86400)]);
    $db->prepare("DELETE FROM status_notes WHERE state = 'resolved' AND updated < ?")->execute([$now - 180 * 86400]);
}
/** Verlauf je Dienst: [daynum, …] 90 Werte (alt → neu): -1 keine Daten, 0 ok, 1 teils/langsam, 2 gestört; dazu Verfügbarkeit 90 Tage */
function st_days(string $svc, int $now): array {
    st_schema();
    $first = st_daynum($now - (ST_DAYS_KEEP - 1) * 86400);
    $q = site_db()->prepare('SELECT daynum, n, up, deg, down FROM status_days WHERE svc = ? AND daynum >= ?');
    $q->execute([$svc, $first]);
    $by = []; $n = 0; $good = 0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $by[(int)$r['daynum']] = $r; $n += (int)$r['n']; $good += (int)$r['up'] + (int)$r['deg'];
    }
    $bars = [];
    for ($i = ST_DAYS_KEEP - 1; $i >= 0; $i--) {
        $r = $by[st_daynum($now - $i * 86400)] ?? null;
        if (!$r || !(int)$r['n']) { $bars[] = -1; continue; }
        $bars[] = (int)$r['down'] > 0 ? ((int)$r['down'] * 10 >= (int)$r['n'] ? 2 : 1) : ((int)$r['deg'] > 0 ? 1 : 0);
    }
    return ['bars' => $bars, 'up90' => $n ? round($good / $n * 100, 2) : null];
}

// ---------- 9.6: Hinweise der Verwaltung ----------
const ST_NOTE_STATES = ['open' => 'Wir untersuchen', 'monitoring' => 'Behoben – wird beobachtet', 'resolved' => 'Erledigt'];
function st_note_add(string $svc, string $title, string $body, string $state, string $author, int $now = 0): int {
    st_schema();
    $title = trim(mb_substr($title, 0, 120)); $body = trim(mb_substr($body, 0, 2000)); $now = $now ?: time();
    if ($title === '') throw new InvalidArgumentException('Bitte einen Titel angeben.');
    if (!isset(ST_NOTE_STATES[$state])) $state = 'open';
    if ($svc !== '' && !preg_match('/^[a-z0-9_-]{1,20}$/', $svc)) $svc = '';
    site_db()->prepare('INSERT INTO status_notes (svc, title, body, state, created, updated, author) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$svc, $title, $body, $state, $now, $now, mb_substr($author, 0, 60)]);
    return (int)site_db()->lastInsertId();
}
function st_note_state(int $id, string $state, int $now = 0): void {
    st_schema();
    if (!isset(ST_NOTE_STATES[$state])) throw new InvalidArgumentException('Unbekannter Zustand.');
    site_db()->prepare('UPDATE status_notes SET state = ?, updated = ? WHERE id = ?')->execute([$state, $now ?: time(), $id]);
}
function st_note_delete(int $id): void { st_schema(); site_db()->prepare('DELETE FROM status_notes WHERE id = ?')->execute([$id]); }
/** Hinweise: offene + in den letzten 14 Tagen erledigte (öffentlich: ohne Verfasser); $all = alle (Verwaltung) */
function st_notes(int $now = 0, bool $all = false): array {
    st_schema(); $now = $now ?: time();
    $q = site_db()->prepare($all ? 'SELECT * FROM status_notes ORDER BY created DESC, id DESC LIMIT 100'
        : "SELECT * FROM status_notes WHERE state <> 'resolved' OR updated > ? ORDER BY created DESC, id DESC LIMIT 20");
    $q->execute($all ? [] : [$now - 14 * 86400]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'svc' => (string)$r['svc'], 'title' => (string)$r['title'], 'body' => (string)$r['body'], 'state' => (string)$r['state'],
        'created' => (int)$r['created'], 'updated' => (int)$r['updated']] + ($all ? ['author' => (string)$r['author']] : []), $q->fetchAll(PDO::FETCH_ASSOC));
}
/** Ergebnis speichern, Störungen öffnen/schließen → Liste der Wechsel [[id, name, ok]] */
function st_record(array $res, int $now = 0): array {
    $now = $now ?: time();
    $s = st_load(); $changes = [];
    foreach ($res as $id => [$ic, $name, $ok, $ms, $msg]) {
        $h = $s['hist'][$id] ?? [];
        $h[] = [$now, $ok ? 1 : 0, $ms];
        $s['hist'][$id] = array_slice($h, -ST_KEEP);
        $was = $s['last'][$id]['ok'] ?? null;
        if ($was !== null && (bool)$was !== (bool)$ok) {
            $changes[] = [$id, $name, $ok, $msg];
            if (!$ok) array_unshift($s['incidents'], ['id' => $id, 'name' => $name, 'start' => $now, 'end' => 0, 'msg' => $msg]);
            else foreach ($s['incidents'] as &$inc) if ($inc['id'] === $id && !$inc['end']) { $inc['end'] = $now; break; }
            unset($inc);
        }
        $s['last'][$id] = ['icon' => $ic, 'name' => $name, 'ok' => $ok, 'ms' => $ms, 'msg' => $msg, 'at' => $now];
    }
    $s['incidents'] = array_slice($s['incidents'], 0, 30);
    foreach (array_keys($s['last']) as $id) if (!isset($res[$id])) { unset($s['last'][$id], $s['hist'][$id]); }   // entfernte Dienste
    $s['at'] = $now;
    st_save($s);
    try { st_days_add($res, $now); } catch (Throwable $e) { /* Verlauf ist ergänzend – Prüfung nie daran scheitern lassen */ }
    return $changes;
}
/** Verfügbarkeit in % über die letzten $sec Sekunden */
function st_uptime(array $hist, int $sec, int $now = 0): ?float {
    $now = $now ?: time(); $n = 0; $ok = 0;
    foreach ($hist as [$t, $v]) if ($t >= $now - $sec) { $n++; $ok += $v; }
    return $n ? round($ok / $n * 100, 2) : null;
}
/** öffentliche Zusammenfassung (Seite + JSON) – nur öffentliche Felder (keine Rechner, Ports, Fehlertexte) */
function st_summary(int $now = 0): array {
    $now = $now ?: time(); $s = st_load(); $svc = [];
    foreach ($s['last'] as $id => $l) {
        $h = $s['hist'][$id] ?? [];
        $d = ['bars' => [], 'up90' => null];
        try { $d = st_days((string)$id, $now); } catch (Throwable $e) { /* Tabelle fehlt: nur 7-Tage-Verlauf */ }
        $svc[] = ['id' => $id, 'icon' => $l['icon'], 'name' => $l['name'], 'ok' => (bool)$l['ok'], 'state' => st_state((bool)$l['ok'], (string)$l['msg']), 'ms' => (int)$l['ms'],
            'msg' => st_public_msg((bool)$l['ok'], (string)$l['msg']), 'at' => (int)$l['at'],
            'up24' => st_uptime($h, 86400, $now), 'up7' => st_uptime($h, 604800, $now), 'up90' => $d['up90'], 'days' => $d['bars'],
            'bars' => array_map(fn($x) => (int)$x[1], array_slice($h, -96))];
    }
    $down = count(array_filter($svc, fn($x) => $x['state'] === 'down'));
    $deg = count(array_filter($svc, fn($x) => $x['state'] === 'degraded'));
    $inc = array_map(fn($i) => ['id' => $i['id'], 'name' => $i['name'], 'start' => (int)$i['start'], 'end' => (int)$i['end'], 'msg' => ''], array_slice($s['incidents'], 0, 15));
    try { $notes = st_notes($now); } catch (Throwable $e) { $notes = []; }
    return ['ok' => $down === 0, 'down' => $down, 'degraded' => $deg, 'checked' => (int)$s['at'], 'stale' => $s['at'] && $now - $s['at'] > 3600, 'days_end' => st_daynum($now),
        'services' => $svc, 'incidents' => $inc, 'notes' => $notes];
}
/** 8.1: Störungsmeldung per E-Mail (PHP mail() – unter Plesk ohne weitere Einrichtung). Adresse aus Einstellung „status_email“. */
function st_mail(string $to, string $text, ?callable $send = null): bool {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) return false;
    $host = preg_replace('/[^a-z0-9.\-]/', '', strtolower(parse_url(me_site(), PHP_URL_HOST) ?: 'ghostnode-labs.dev'));
    $subj = '=?UTF-8?B?' . base64_encode((strpos($text, '⚠') !== false ? '⚠ Störung' : '✅ Wieder da') . ' – GhostNode-Status') . '?=';
    $body = str_replace(['**'], '', $text) . "\n\n– Diese Nachricht kommt von der Status-Seite (Admin → System → Aufgaben → Status-Webhook/E-Mail).\n";
    $hdr = "From: GhostNode Status <noreply@" . $host . ">\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nAuto-Submitted: auto-generated";
    return $send ? (bool)$send($to, $subj, $body, $hdr) : @mail($to, $subj, $body, $hdr);
}
/** Aufgabe „status“ */
function st_task(?callable $fetch = null, ?callable $notify = null, ?callable $send = null): string {
    $res = st_check($fetch);
    $changes = st_record($res);
    if ($changes) {   // GhostPush an die Besitzerin – zusätzlich zu Webhook und E-Mail, ohne Fehlertext
        try { require_once APP_ROOT . '/inc/modules/ghostpush.php'; foreach ($changes as $c) gpush_melden($c[2] ? 'dienst_ok' : 'dienst_aus', (string)$c[0]); } catch (Throwable $e) { /* optional */ }
    }
    $hook = trim(setting('status_webhook', '')) ?: (string)(getenv('STATUS_WEBHOOK') ?: '');
    $mail = trim(setting('status_email', ''));
    if ($changes && ($hook !== '' || $notify || $mail !== '')) {
        require_once APP_ROOT . '/inc/modules/me.php';
        $txt = implode("\n", array_map(fn($c) => ($c[2] ? '✅ **' . $c[1] . '** läuft wieder.' : '⚠ **' . $c[1] . '** ist gestört (' . $c[3] . ').'), $changes)) . "\nStatus: " . me_site() . '/status.php';
        if ($mail !== '') st_mail($mail, $txt, $send);
        if ($notify) $notify($txt);
        elseif ($hook !== '') { me_hook_send($hook, $txt, [], setting('status_webhook_secret', '')); }
    }
    $down = count(array_filter($res, fn($x) => !$x[2]));
    return count($res) . ' Dienste geprüft' . ($down ? ' · ' . $down . ' gestört' : ' · alle ok') . ($changes ? ' · ' . count($changes) . ' Wechsel gemeldet' : '');
}
