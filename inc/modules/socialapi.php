<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostNode Social API – Anbindung der Webseite (Konzept: docs/social-api.md, Dienst: server/socialapi/).
 * Der Dienst läuft nur auf demselben Server (127.0.0.1) und ist optional: ohne Einrichtung (`ghostnode socialapi install`)
 * liefert sa_ready() false und alle Aufrufer nutzen ihren bisherigen Weg.
 * Zugang NUR aus /etc/ghostnode/socialapi-web.env (0640 root:<Web-Benutzer>, vom Root-Script geschrieben) oder aus der Umgebung
 * (GN_SOCIALAPI_URL, GN_SOCIALAPI_KEY, GN_SOCIALAPI_OWNER_KEY) – nie im Git, nie in der Datenbank, nie im HTML.
 *  - GN_SOCIALAPI_KEY:       für alle Konten (read, adult, panic). 18+ nur, wenn der Aufrufer die Freigabe der Person geprüft hat.
 *  - GN_SOCIALAPI_OWNER_KEY: Grauzonen-Wege – NUR für Superuser-Sitzungen (sa_owner_ok), nie für andere, nie in gemeinsame Zwischenspeicher.
 */
const SA_ENV_FILE = '/etc/ghostnode/socialapi-web.env';

/** Einstellungen (einmal je Anfrage gelesen): ['url' => …, 'key' => …, 'owner' => …]; leer = nicht eingerichtet */
function sa_cfg(bool $fresh = false): array {
    static $c = null;
    if ($c !== null && !$fresh) return $c;
    $v = ['GN_SOCIALAPI_URL' => (string)getenv('GN_SOCIALAPI_URL'), 'GN_SOCIALAPI_KEY' => (string)getenv('GN_SOCIALAPI_KEY'), 'GN_SOCIALAPI_OWNER_KEY' => (string)getenv('GN_SOCIALAPI_OWNER_KEY')];
    $f = (string)(getenv('GN_SOCIALAPI_ENV') ?: SA_ENV_FILE);
    if ($v['GN_SOCIALAPI_KEY'] === '' && @is_readable($f)) {
        foreach ((array)@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {   // Format des Root-Scripts: NAME='wert' – wird gelesen, nie ausgeführt
            if (preg_match("/^(GN_SOCIALAPI_(?:URL|KEY|OWNER_KEY))='([^']*)'$/", (string)$line, $m)) $v[$m[1]] = $m[2];
        }
    }
    $url = rtrim($v['GN_SOCIALAPI_URL'], '/');
    // nur der eigene Server: der Schlüssel darf nie an eine fremde Adresse gehen
    if (!preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\]):[0-9]{2,5}$#', $url)) $url = '';
    $ok = fn(string $k) => preg_match('/^[A-Za-z0-9_-]{40,128}$/', $k) ? $k : '';
    return $c = ['url' => $url, 'key' => $ok($v['GN_SOCIALAPI_KEY']), 'owner' => $ok($v['GN_SOCIALAPI_OWNER_KEY'])];
}
function sa_ready(): bool { $c = sa_cfg(); return $c['url'] !== '' && $c['key'] !== ''; }

/** Grauzone – nur Besitzerin: true nur in einer Superuser-Sitzung (wie nsfw_provider_on() bei Iwara) */
function sa_owner_ok(): bool {
    if (isset($GLOBALS['__sa_superuser'])) return (bool)$GLOBALS['__sa_superuser'];   // Test-Haken
    if (sa_cfg()['owner'] === '' || !function_exists('current_user')) return false;
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/../admin/server_tab.php';
    $u = current_user();
    return $u !== null && sv_is_superuser($u);
}

/**
 * Aufruf der Social API → [HTTP-Status, Antwort als Feld]. Wirft nie; 0 = nicht eingerichtet/nicht erreichbar.
 * $opt: 'owner' => true (Besitzerin-Schlüssel – nur wenn sa_owner_ok(), oder 'owner_verified' => true: der Server-Code hat die Besitzerin selbst geprüft,
 *       z. B. Nexus Pulse über das Nexus-Konto der App – nie aus Eingaben des Clients setzen), 'post' => Feld (JSON-Körper), 'timeout' => Sekunden
 */
function sa_call(string $path, array $query = [], array $opt = []): array {
    $c = sa_cfg();
    $key = !empty($opt['owner']) ? ((!empty($opt['owner_verified']) || sa_owner_ok()) ? $c['owner'] : '') : $c['key'];
    if ($c['url'] === '' || $key === '' || strpos($path, '..') !== false || !preg_match('#^/v1/[A-Za-z0-9%._~@:+/-]{1,400}$#', $path)) return [0, []];
    $url = $c['url'] . $path . ($query ? '?' . http_build_query($query) : '');
    $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
    $body = isset($opt['post']) ? json_encode($opt['post']) : null;
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    $t = $GLOBALS['__sa_transport'] ?? null;   // Test-Haken: fn(url, headers, body) → [code, raw]
    if (is_callable($t)) [$code, $raw] = $t($url, $headers, $body);
    else {
        $ch = curl_init($url);
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => (int)($opt['timeout'] ?? 15), CURLOPT_HTTPHEADER => $headers,
              CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_PROXY => ''];
        if ($body !== null) $o += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body];
        curl_setopt_array($ch, $o);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    }
    $j = json_decode((string)$raw, true);
    return [(int)$code, is_array($j) ? $j : []];
}

/** 18+-Not-Aus an den Dienst melden (zusätzlich zum Tor jedes Aufrufers); true = angekommen */
function sa_panic(bool $panic): bool {
    if (!sa_ready()) return false;
    [$code, $j] = sa_call('/v1/admin/panic', [], ['post' => ['on' => $panic], 'timeout' => 5]);
    return $code === 200 && !empty($j['ok']);
}
