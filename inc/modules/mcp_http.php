<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Kleiner, eigener MCP-Server-Kern (JSON-RPC 2.0 über „Streamable HTTP“) für die Claude-Konnektoren (mcpconn.php: /mcp/social|server|medien).
 * Kein SDK, kein fremder Code. Gelesen (Form, nicht Code): MCP-Spezifikation 2025-11-25 (Basic → Transports → Streamable HTTP, Lifecycle,
 * Server → Tools) und 2026-07-28 (Changelog: zustandslos, server/discover, resultType); zum Vergleich der eigene Vault-Server server/mcpvault/lib/mcp.js.
 *
 * Verhalten:
 *  - Nur POST (eine JSON-RPC-Nachricht je Anfrage, keine Stapel); GET/DELETE → 405 (kein Server-Strom, keine Sitzungen – zustandslos).
 *  - Anfrage → Antwort als application/json; nimmt der Client nur text/event-stream an, kommt dieselbe Antwort als ein SSE-Ereignis.
 *  - Benachrichtigungen/Antworten des Clients → 202 ohne Inhalt.
 *  - Version: initialize handelt aus (2025-11-25, 2025-06-18, 2025-03-26); Kopf MCP-Protocol-Version wird geprüft (unbekannt → 400).
 *    2026-07-28 (ohne initialize, Version in _meta): server/discover, resultType „complete“.
 *  - tools/list mit JSON-Schemas in fester Reihenfolge; tools/call prüft die Eingabe gegen das Schema (eigener kleiner Prüfer) und den Scope.
 *  - Fehler im Werkzeug → Ergebnis mit isError (Text für das Modell, ohne Interna); unerwartete Fehler → nur „Interner Fehler“.
 * Anmeldung, Origin, Größe und Not-Aus prüft der Aufrufer (mcpconn.php) VOR diesem Kern.
 */

const MCPH_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
const MCPH_STATELESS = ['2026-07-28'];
const MCPH_LATEST = '2025-11-25';

/** Fehler im Werkzeug: Text geht als isError-Ergebnis an das Modell (deutsch, ohne Geheimnisse) */
class McpToolError extends RuntimeException {}

function mcph_json(array $o): string { return (string)json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); }
function mcph_out(int $status, ?array $body, array $headers = []): array {
    return ['status' => $status, 'headers' => $headers + ($body !== null ? ['Content-Type' => 'application/json; charset=utf-8'] : []), 'body' => $body !== null ? mcph_json($body) : ''];
}
function mcph_rpc_error($id, int $code, string $msg, int $status = 200): array {
    return mcph_out($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]]);
}
function mcph_all_versions(): array { return array_merge(MCPH_STATELESS, MCPH_VERSIONS); }

/**
 * Eine HTTP-Anfrage an einen MCP-Endpunkt beantworten.
 * $req: ['method' => GET|POST|…, 'headers' => [kleingeschrieben => Wert], 'body' => string]
 * $srv: ['name', 'title', 'version', 'instructions', 'tools' => [Werkzeug, …], 'scopes' => [erteilt …],
 *        'insufficient' => fn(string $scope): array (HTTP-Antwort 403), 'audit' => fn(string $tool, bool $ok, string $detail): void]
 * Werkzeug: ['name', 'title', 'description', 'inputSchema', 'scope', 'annotations' => […], 'handler' => fn(array $args): array ['text' => …, 'data' => …]]
 * → ['status' => int, 'headers' => [Name => Wert], 'body' => string]
 */
function mcph_handle(array $req, array $srv): array {
    $method = strtoupper((string)($req['method'] ?? ''));
    $h = (array)($req['headers'] ?? []);
    if ($method !== 'POST') return mcph_out(405, ['error' => 'method_not_allowed', 'error_description' => 'Nur POST (kein Server-Strom, keine Sitzungen).'], ['Allow' => 'POST']);
    $ctype = strtolower(trim(explode(';', (string)($h['content-type'] ?? ''))[0]));
    if ($ctype !== 'application/json') return mcph_rpc_error(null, -32700, 'Content-Type muss application/json sein.', 415);
    $hv = trim((string)($h['mcp-protocol-version'] ?? ''));
    if ($hv !== '' && !in_array($hv, mcph_all_versions(), true)) return mcph_rpc_error(null, -32600, 'Nicht unterstützte MCP-Protokollversion. Möglich: ' . implode(', ', mcph_all_versions()), 400);
    $msg = json_decode((string)($req['body'] ?? ''), true, 64);
    if (!is_array($msg)) return mcph_rpc_error(null, -32700, 'Ungültiges JSON.', 400);
    if (array_is_list($msg)) return mcph_rpc_error(null, -32600, 'Stapel (Batch) werden nicht unterstützt – eine Nachricht je Anfrage.', 400);
    if (($msg['jsonrpc'] ?? '') !== '2.0') return mcph_rpc_error($msg['id'] ?? null, -32600, 'jsonrpc muss „2.0“ sein.', 400);
    $hasId = array_key_exists('id', $msg);
    $id = $msg['id'] ?? null;
    if ($hasId && !is_string($id) && !is_int($id)) return mcph_rpc_error(null, -32600, 'Ungültige id.', 400);
    if (!isset($msg['method'])) {   // Antwort des Clients (z. B. auf eine Server-Anfrage – gibt es hier nicht) → angenommen
        return $hasId && (array_key_exists('result', $msg) || array_key_exists('error', $msg)) ? mcph_out(202, null) : mcph_rpc_error($id, -32600, 'Ungültige Nachricht.', 400);
    }
    if (!is_string($msg['method'])) return mcph_rpc_error($id, -32600, 'method muss Text sein.', 400);
    if (!$hasId) return mcph_out(202, null);   // Benachrichtigung (notifications/initialized, cancelled …) – nichts zu tun
    $params = $msg['params'] ?? [];
    if (!is_array($params)) return mcph_rpc_error($id, -32602, 'params muss ein Objekt sein.');
    $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
    $mv = (string)($meta['io.modelcontextprotocol/protocolVersion'] ?? '');
    if ($mv !== '' && !in_array($mv, mcph_all_versions(), true)) return mcph_rpc_error($id, -32022, 'Nicht unterstützte MCP-Protokollversion.');
    $stateless = in_array($mv !== '' ? $mv : $hv, MCPH_STATELESS, true);
    $info = ['name' => (string)$srv['name'], 'title' => (string)($srv['title'] ?? $srv['name']), 'version' => (string)($srv['version'] ?? '1')];
    $tools = (array)($srv['tools'] ?? []);
    $result = null;
    switch ($msg['method']) {
        case 'initialize':
            $want = (string)($params['protocolVersion'] ?? '');
            $ver = in_array($want, MCPH_VERSIONS, true) ? $want : MCPH_LATEST;
            $result = ['protocolVersion' => $ver, 'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => $info];
            if (($srv['instructions'] ?? '') !== '') $result['instructions'] = (string)$srv['instructions'];
            break;
        case 'server/discover':   // 2026-07-28
            $result = ['supportedVersions' => mcph_all_versions(), 'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => $info,
                'instructions' => (string)($srv['instructions'] ?? ''), 'ttlMs' => 300000, 'cacheScope' => 'private'];
            break;
        case 'ping':
            $result = [];
            break;
        case 'tools/list':
            $list = [];
            foreach ($tools as $t) {
                $d = ['name' => $t['name'], 'title' => $t['title'] ?? $t['name'], 'description' => $t['description'], 'inputSchema' => $t['inputSchema']];
                if (!empty($t['annotations'])) $d['annotations'] = $t['annotations'] + ['title' => $t['title'] ?? $t['name']];
                $list[] = $d;
            }
            $result = ['tools' => $list];
            if ($stateless) $result += ['ttlMs' => 300000, 'cacheScope' => 'private'];
            break;
        case 'tools/call':
            $name = $params['name'] ?? null;
            $tool = null;
            foreach ($tools as $t) if ($t['name'] === $name) { $tool = $t; break; }
            if (!is_string($name) || !$tool) return mcph_rpc_error($id, -32602, 'Unbekanntes Werkzeug.');
            $scope = (string)($tool['scope'] ?? '');
            if ($scope !== '' && !in_array($scope, (array)($srv['scopes'] ?? []), true)) {
                if (isset($srv['audit'])) ($srv['audit'])($name, false, 'fehlender Scope ' . $scope);
                return ($srv['insufficient'])($scope);
            }
            $args = $params['arguments'] ?? [];
            if ($args === [] || $args === null) $args = [];
            if (!is_array($args) || (array_is_list($args) && $args !== [])) $err = 'arguments muss ein Objekt sein.';
            else $err = mcph_validate($tool['inputSchema'], $args, 'arguments');
            if ($err !== null) {
                if (isset($srv['audit'])) ($srv['audit'])($name, false, 'Eingabe: ' . $err);
                $result = mcph_tool_error('Eingabe ungültig: ' . $err);
                break;
            }
            try {
                $r = ($tool['handler'])($args);
                $text = (string)($r['text'] ?? '');
                $result = ['content' => [['type' => 'text', 'text' => $text !== '' ? $text : 'OK']], 'isError' => false];
                if (isset($r['data']) && is_array($r['data'])) {
                    $result['structuredContent'] = (object)$r['data'];
                    if ($text === '') $result['content'][0]['text'] = mcph_json($r['data']);
                }
                if (isset($srv['audit'])) ($srv['audit'])($name, true, (string)($r['audit'] ?? ''));
            } catch (McpToolError $e) {
                if (isset($srv['audit'])) ($srv['audit'])($name, false, $e->getMessage());
                $result = mcph_tool_error($e->getMessage());
            } catch (Throwable $e) {
                error_log('mcp ' . $srv['name'] . '/' . $name . ': ' . get_class($e) . ' @' . basename($e->getFile()) . ':' . $e->getLine());   // ohne Meldungstext (könnte Daten enthalten)
                if (isset($srv['audit'])) ($srv['audit'])($name, false, 'interner Fehler (' . get_class($e) . ')');
                $result = mcph_tool_error('Interner Fehler – bitte später noch einmal oder im Protokoll der Webseite nachsehen.');
            }
            break;
        default:
            return mcph_rpc_error($id, -32601, 'Methode nicht gefunden: ' . mb_substr($msg['method'], 0, 60));
    }
    if ($stateless) { $result['resultType'] = 'complete'; $result['_meta'] = ['io.modelcontextprotocol/serverInfo' => $info]; }
    $resp = ['jsonrpc' => '2.0', 'id' => $id, 'result' => (object)$result];
    $accept = strtolower((string)($h['accept'] ?? ''));
    if (strpos($accept, 'text/event-stream') !== false && strpos($accept, 'application/json') === false && strpos($accept, '*/*') === false)
        return ['status' => 200, 'headers' => ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-store'], 'body' => "event: message\ndata: " . mcph_json($resp) . "\n\n"];
    return mcph_out(200, $resp);
}
function mcph_tool_error(string $msg): array { return ['content' => [['type' => 'text', 'text' => $msg]], 'isError' => true]; }

/**
 * Kleiner JSON-Schema-Prüfer (die Teilmenge, die die eigenen Werkzeuge nutzen): type, properties, required, additionalProperties:false,
 * enum, minLength/maxLength, pattern, minimum/maximum, items, minItems/maxItems. → null (passt) oder Fehlertext.
 */
function mcph_validate(array $s, $v, string $path) {
    $type = $s['type'] ?? null;
    $is = [
        'object' => fn($x) => is_array($x) && (!array_is_list($x) || $x === []),
        'array' => fn($x) => is_array($x) && array_is_list($x),
        'string' => 'is_string', 'boolean' => 'is_bool',
        'integer' => fn($x) => is_int($x) || (is_float($x) && floor($x) === $x && abs($x) < 9e15),
        'number' => fn($x) => is_int($x) || is_float($x),
    ];
    if ($type !== null && isset($is[$type]) && !$is[$type]($v)) return $path . ': erwartet ' . $type;
    if (isset($s['enum']) && !in_array($v, $s['enum'], true)) return $path . ': erlaubt sind ' . implode(', ', array_map('strval', $s['enum']));
    if (is_string($v)) {
        $len = mb_strlen($v);
        if (isset($s['minLength']) && $len < $s['minLength']) return $path . ': mindestens ' . $s['minLength'] . ' Zeichen';
        if (isset($s['maxLength']) && $len > $s['maxLength']) return $path . ': höchstens ' . $s['maxLength'] . ' Zeichen';
        if (isset($s['pattern']) && !preg_match('~' . str_replace('~', '\~', $s['pattern']) . '~u', $v)) return $path . ': Format passt nicht';
    }
    if (is_int($v) || is_float($v)) {
        if (isset($s['minimum']) && $v < $s['minimum']) return $path . ': mindestens ' . $s['minimum'];
        if (isset($s['maximum']) && $v > $s['maximum']) return $path . ': höchstens ' . $s['maximum'];
    }
    if ($type === 'array') {
        if (isset($s['minItems']) && count($v) < $s['minItems']) return $path . ': mindestens ' . $s['minItems'] . ' Einträge';
        if (isset($s['maxItems']) && count($v) > $s['maxItems']) return $path . ': höchstens ' . $s['maxItems'] . ' Einträge';
        if (isset($s['items'])) foreach ($v as $i => $x) if (($e = mcph_validate($s['items'], $x, $path . '[' . $i . ']')) !== null) return $e;
    }
    if ($type === 'object') {
        $props = (array)($s['properties'] ?? []);
        foreach ((array)($s['required'] ?? []) as $r) if (!array_key_exists($r, $v)) return $path . '.' . $r . ': fehlt';
        foreach ($v as $k => $x) {
            if (!isset($props[$k])) { if (($s['additionalProperties'] ?? true) === false) return $path . ': unbekanntes Feld „' . mb_substr((string)$k, 0, 40) . '“'; continue; }
            if (($e = mcph_validate($props[$k], $x, $path . '.' . $k)) !== null) return $e;
        }
    }
    return null;
}
