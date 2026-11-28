<?php
/**
 * 🎮 Gameserver – Anbindung an das Pelican-Panel (optional, `ghostnode pelican install` auf dem Root-Server).
 *
 *  - Panel-Adresse: Einstellung „pelican_url“ (schreibt ghostnode-root.sh, z. B. https://panel.<domain>) – nur https.
 *  - Client-API des Panels mit dem persönlichen API-Schlüssel des Kontos („pacc_…“, im Panel unter Profil → API-Schlüssel):
 *    verschlüsselt (AES-256-GCM, crypto „pelican“) in user_kv gespeichert, nie wieder angezeigt, nie in Protokollen.
 *    Das Panel prüft selbst, welche Server der Schlüssel sehen und schalten darf – die Webseite reicht nur weiter.
 *  - Keine Autologin-Brücke: Anmeldung am Panel über dessen eigene Anmeldung (+ 2FA) oder „Mit GhostNode anmelden“ (OIDC, siehe oidc.php).
 */
require_once __DIR__ . '/../core/crypto.php';

const PEL_KEY_RX = '/^pacc_[A-Za-z0-9]{43}$/';   // Pelican: Kennung (16, mit „pacc_“) + Schlüssel (32)
const PEL_ID_RX = '/^[a-f0-9]{8}$/';              // kurze Server-Kennung (identifier)
const PEL_SIGNALS = ['start' => 'Start', 'stop' => 'Stopp', 'restart' => 'Neustart'];   // „kill“ bewusst nicht (Datenverlust)
const PEL_MAX_SERVERS = 12;

/** Panel-Adresse oder '' (nicht eingerichtet / ungültig). http nur für 127.0.0.1 in Tests (PEL_ALLOW_LOCAL=1). */
function pel_url(): string {
    return pel_clean_url(setting('pelican_url', ''));
}
function pel_clean_url(string $u): string {
    $u = rtrim(trim($u), '/');
    if ($u === '' || strlen($u) > 200) return '';
    $p = parse_url($u);
    if (!$p || empty($p['host']) || isset($p['query']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass'])) return '';
    $local = getenv('PEL_ALLOW_LOCAL') === '1' && $p['host'] === '127.0.0.1';
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    if ($scheme !== 'https' && !($local && $scheme === 'http')) return '';
    if (!preg_match('/^[a-z0-9.-]+$/i', $p['host'])) return '';
    return $u;
}

// ---------------------------------------------------------------- Schlüssel je Konto (verschlüsselt)
function pel_key_get(int $uid): string {
    $raw = user_pref($uid, 'pelican_key', '');
    if ($raw === '') return '';
    $k = crypto_decrypt('pelican', $raw);
    return is_string($k) && preg_match(PEL_KEY_RX, $k) ? $k : '';
}
function pel_key_set(int $uid, string $key): void {
    $key = trim($key);
    if (!preg_match(PEL_KEY_RX, $key)) throw new InvalidArgumentException('Das ist kein Client-API-Schlüssel des Panels (beginnt mit „pacc_“, 48 Zeichen). Anwendungs-Schlüssel („papp_“) bitte nie hier eintragen.');
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('Verschlüsselung (OpenSSL) fehlt – Schlüssel wird nicht gespeichert.');
    user_pref_set($uid, 'pelican_key', crypto_encrypt('pelican', $key));
}
function pel_key_delete(int $uid): void { user_pref_delete($uid, 'pelican_key'); }

// ---------------------------------------------------------------- Client-API
/** HTTP-Aufruf an das Panel → [Status, JSON|null]. Tests setzen $GLOBALS['pel_http_mock'] = fn($method, $url, $key, $body). */
function pel_http(string $method, string $path, string $key, ?array $body = null): array {
    $base = pel_url();
    if ($base === '') throw new RuntimeException('Das Gameserver-Panel ist auf dieser Webseite nicht eingerichtet.');
    $url = $base . $path;
    if (isset($GLOBALS['pel_http_mock']) && is_callable($GLOBALS['pel_http_mock'])) return ($GLOBALS['pel_http_mock'])($method, $url, $key, $body);
    $ch = curl_init($url);
    $hdr = ['Authorization: Bearer ' . $key, 'Accept: application/json', 'User-Agent: GhostNode-Webseite'];
    if ($body !== null) $hdr[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $r = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($r === false) throw new RuntimeException('Das Panel antwortet nicht.');
    $j = json_decode((string)$r, true);
    return [$code, is_array($j) ? $j : null];
}
function pel_err(int $code): string {
    if ($code === 401) return 'Der API-Schlüssel ist ungültig oder wurde im Panel widerrufen – bitte neu eintragen.';
    if ($code === 403 || $code === 404) return 'Kein Zugriff auf diesen Server (das Panel hat es abgelehnt).';
    if ($code === 409) return 'Der Server ist gerade beschäftigt (z. B. Installation läuft) – bitte gleich noch einmal.';
    if ($code === 429) return 'Zu viele Anfragen an das Panel – bitte kurz warten.';
    return 'Das Panel meldet einen Fehler (HTTP ' . $code . ').';
}

/** Server des Kontos mit Status (läuft/aus …), CPU und RAM – höchstens PEL_MAX_SERVERS. */
function pel_servers(string $key): array {
    [$code, $j] = pel_http('GET', '/api/client?per_page=' . PEL_MAX_SERVERS, $key);
    if ($code !== 200 || !$j) throw new RuntimeException(pel_err($code));
    $out = [];
    foreach (array_slice((array)($j['data'] ?? []), 0, PEL_MAX_SERVERS) as $row) {
        $a = (array)($row['attributes'] ?? []);
        $id = (string)($a['identifier'] ?? '');
        if (!preg_match(PEL_ID_RX, $id)) continue;
        $s = ['id' => $id, 'name' => mb_substr((string)($a['name'] ?? $id), 0, 80), 'node' => mb_substr((string)($a['node'] ?? ''), 0, 60),
              'mem_limit' => (int)(($a['limits']['memory'] ?? 0)) * 1048576, 'state' => !empty($a['is_suspended']) ? 'suspended' : (!empty($a['is_installing']) || in_array($a['status'] ?? null, ['installing', 'install_failed', 'reinstall_failed'], true) ? 'installing' : 'unknown'),
              'cpu' => null, 'mem' => null, 'uptime' => null];
        if ($s['state'] === 'unknown') {
            [$c2, $r] = pel_http('GET', '/api/client/servers/' . $id . '/resources', $key);
            if ($c2 === 200 && $r) {
                $ra = (array)($r['attributes'] ?? []);
                $st = (string)($ra['current_state'] ?? '');
                if ($st === 'stopped') $st = 'offline';
                $s['state'] = in_array($st, ['running', 'starting', 'stopping', 'offline'], true) ? $st : 'unknown';
                $s['cpu'] = isset($ra['resources']['cpu_absolute']) ? round((float)$ra['resources']['cpu_absolute'], 1) : null;
                $s['mem'] = isset($ra['resources']['memory_bytes']) ? (int)$ra['resources']['memory_bytes'] : null;
                $s['uptime'] = isset($ra['resources']['uptime']) ? intdiv((int)$ra['resources']['uptime'], 1000) : null;
            }
        }
        $out[] = $s;
    }
    return $out;
}

/** Start/Stopp/Neustart – das Panel prüft, ob der Schlüssel diesen Server schalten darf. */
function pel_power(string $key, string $id, string $signal): void {
    if (!preg_match(PEL_ID_RX, $id)) throw new InvalidArgumentException('Ungültige Server-Kennung.');
    if (!isset(PEL_SIGNALS[$signal])) throw new InvalidArgumentException('Unbekannte Aktion.');
    [$code] = pel_http('POST', '/api/client/servers/' . $id . '/power', $key, ['signal' => $signal]);
    if ($code !== 204 && $code !== 200) throw new RuntimeException(pel_err($code));
}

function pel_state_label(string $s): array {
    return ['running' => ['läuft', 'ok'], 'starting' => ['startet …', 'warn'], 'stopping' => ['stoppt …', 'warn'], 'offline' => ['aus', 'off'],
            'installing' => ['wird installiert', 'warn'], 'suspended' => ['gesperrt', 'bad']][$s] ?? ['unbekannt', 'off'];
}
function pel_bytes(?int $b): string {
    if ($b === null) return '–';
    foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) { if ($b < 1024 || $u === 'TB') return ($u === 'B' ? $b : number_format($b, 1, ',', '.')) . ' ' . $u; $b /= 1024; }
    return '';
}
