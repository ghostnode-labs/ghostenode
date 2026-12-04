<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostNode MCP-Server (Obsidian-Vault) – Anbindung der Zentrale an die Verwaltung des Dienstes (server/mcpvault/, „ghostnode mcp install“).
 * Der Dienst läuft auf demselben Server (127.0.0.1); die Webseite spricht nur mit seiner Verwaltung (/admin/…), nie mit dem Vault selbst.
 * Zugang NUR aus /etc/ghostnode/mcp-web.env (0640 root:<Web-Benutzer>, vom Root-Script geschrieben) – nie im Git, nie in der Datenbank, nie im HTML.
 * Tokens für KI-Clients stellen ausschließlich Superuser aus (Prüfung in inc/admin/mcp_tab.php); der Dienst speichert nur ihren SHA-256.
 */
const MCP_ENV_FILE = '/etc/ghostnode/mcp-web.env';

/** ['url' => …, 'key' => …] – leer = nicht eingerichtet */
function mcp_cfg(bool $fresh = false): array {
    static $c = null;
    if ($c !== null && !$fresh) return $c;
    $v = ['GN_MCP_URL' => '', 'GN_MCP_ADMIN_KEY' => ''];
    $f = (string)(getenv('GN_MCP_ENV') ?: MCP_ENV_FILE);
    if (@is_readable($f)) {
        foreach ((array)@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {   // Format des Root-Scripts: NAME='wert' – gelesen, nie ausgeführt
            if (preg_match("/^(GN_MCP_(?:URL|ADMIN_KEY))='([^']*)'$/", (string)$line, $m)) $v[$m[1]] = $m[2];
        }
    }
    $url = rtrim($v['GN_MCP_URL'], '/');
    if (!preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\]):[0-9]{2,5}$#', $url)) $url = '';   // der Schlüssel geht nie an eine fremde Adresse
    $key = preg_match('/^[A-Za-z0-9_-]{40,128}$/', $v['GN_MCP_ADMIN_KEY']) ? $v['GN_MCP_ADMIN_KEY'] : '';
    return $c = ['url' => $url, 'key' => $key];
}
function mcp_ready(): bool { $c = mcp_cfg(); return $c['url'] !== '' && $c['key'] !== ''; }

/** Verwaltungs-Aufruf → [HTTP-Status, Antwort]; wirft nie; 0 = nicht eingerichtet/nicht erreichbar */
function mcp_admin_call(string $method, string $path, ?array $body = null): array {
    $c = mcp_cfg();
    if ($c['url'] === '' || $c['key'] === '' || !preg_match('#^(tokens|tokens/revoke|status|audit)(\?limit=[0-9]{1,3})?$#', $path)) return [0, []];
    $url = $c['url'] . '/admin/' . $path;
    $headers = ['Authorization: Bearer ' . $c['key'], 'Accept: application/json'];
    $raw = $body !== null ? json_encode($body) : null;
    if ($raw !== null) $headers[] = 'Content-Type: application/json';
    $t = $GLOBALS['__mcp_transport'] ?? null;   // Test-Haken: fn(method, url, headers, body) → [code, raw]
    if (is_callable($t)) [$code, $out] = $t($method, $url, $headers, $raw);
    else {
        $ch = curl_init($url);
        $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
              CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_PROXY => ''];
        if ($raw !== null) $o[CURLOPT_POSTFIELDS] = $raw;
        curl_setopt_array($ch, $o);
        $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    }
    $j = json_decode((string)$out, true);
    return [(int)$code, is_array($j) ? $j : []];
}

/** Öffentliche Adresse für KI-Clients (aus der Domain der Webseite) */
function mcp_public_url(): string {
    $host = strtolower(preg_replace('/:[0-9]+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $host = preg_replace('/^www\./', '', $host);
    return preg_match('/^[a-z0-9.-]{3,200}$/', $host) ? 'https://mcp.' . $host . '/mcp' : 'https://mcp.<domain>/mcp';
}

const MCP_NAME_RE = '/^[\p{L}\p{N} ._()-]{1,40}$/u';
