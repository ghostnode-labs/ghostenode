<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia-Webhooks: Ziel-Treiber (eigene Umsetzung). Eine kleine Schnittstelle, damit später weitere Ziele (z. B. GhostChat) dazukommen.
 * Bisher nur Discord-Webhooks (Aufbau nach der öffentlichen Doku https://discord.com/developers/docs/resources/webhook – nur gelesen).
 * Discord ist ein US-Anbieter (US CLOUD Act/FISA) – die Oberfläche kennzeichnet das.
 *
 * Alle Abrufe nur über net_fetch (inc/core/netguard.php): nur https, Port 443, feste Rechner, KEINE Weiterleitung.
 * Die Adresse ist ein Geheimnis: sie erscheint in keiner Meldung, keinem Protokoll und keiner Ausnahme.
 */
require_once __DIR__ . '/../core/netguard.php';

interface MwhZiel {
    public function name(): string;
    /** streng zerlegen → ['url' (neu aufgebaut), 'id', 'thread'] oder null */
    public function parse(string $url): ?array;
    /** Angaben zum Ziel → ['st' => 'ok'|'weg'|'unklar', 'channel' => '', 'guild' => ''] */
    public function info(array $z): array;
    /** $files: [['name','mime','data']] → ['st' => 'ok'|'bremse'|'weg'|'gross'|'nicht'|'spaeter'|'fehler', 'warten' => Sekunden, 'global' => bool, 'text' => fester Text] */
    public function send(array $z, array $payload, array $files): array;
}

final class MwhDiscord implements MwhZiel {
    public const HOSTS = ['discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com'];

    public function name(): string { return 'Discord'; }

    public function parse(string $url): ?array {
        $url = trim($url);
        if (strlen($url) > 300 || !preg_match('#^https://(discord\.com|discordapp\.com|ptb\.discord\.com|canary\.discord\.com)/api(?:/v\d{1,2})?/webhooks/(\d{15,22})/([A-Za-z0-9_-]{30,150})(?:\?thread_id=(\d{15,22}))?$#D', $url, $m)) return null;
        $thread = $m[4] ?? '';
        return ['url' => 'https://' . $m[1] . '/api/webhooks/' . $m[2] . '/' . $m[3], 'id' => $m[2], 'thread' => $thread];
    }

    /** Adresse in der gespeicherten Form (mit Thread) */
    public static function full(array $z): string { return $z['url'] . ($z['thread'] !== '' ? '?thread_id=' . $z['thread'] : ''); }

    private function fetch(string $url, array $o): array {
        return net_fetch($url, $o + ['schemes' => ['https'], 'ports' => [443], 'redirects' => 0, 'max' => 1048576, 'timeout' => 60, 'connect' => 8,
            'host_ok' => fn(string $h): bool => in_array($h, self::HOSTS, true), 'agent' => 'GhostNode-Medien/1 (+https://ghostnode-labs.dev)']);
    }

    public function info(array $z): array {
        $r = $this->fetch($z['url'], []);
        $code = (int)$r['code'];
        if ($code === 401 || $code === 404) return ['st' => 'weg', 'channel' => '', 'guild' => ''];
        $j = $code === 200 ? json_decode((string)$r['body'], true) : null;
        if (!is_array($j)) return ['st' => 'unklar', 'channel' => '', 'guild' => ''];
        $id = fn($v): string => is_string($v) && preg_match('/^\d{15,22}$/D', $v) ? $v : '';
        return ['st' => 'ok', 'channel' => $id($j['channel_id'] ?? ''), 'guild' => $id($j['guild_id'] ?? '')];
    }

    public function send(array $z, array $payload, array $files): array {
        $payload['allowed_mentions'] = ['parse' => []];   // nie Erwähnungen
        $url = $z['url'] . '?wait=true' . ($z['thread'] !== '' ? '&thread_id=' . $z['thread'] : '');
        if (!$files) {
            $headers = ['Content-Type: application/json'];
            $body = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $b = 'gn' . bin2hex(random_bytes(16));
            $payload['attachments'] = [];
            foreach (array_values($files) as $i => $f) $payload['attachments'][] = ['id' => $i, 'filename' => $f['name']];
            $body = '--' . $b . "\r\nContent-Disposition: form-data; name=\"payload_json\"\r\nContent-Type: application/json\r\n\r\n"
                . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\r\n";
            foreach (array_values($files) as $i => $f) $body .= '--' . $b . "\r\nContent-Disposition: form-data; name=\"files[" . $i . "]\"; filename=\""
                . preg_replace('/[^A-Za-z0-9_.-]/', '_', $f['name']) . "\"\r\nContent-Type: " . $f['mime'] . "\r\n\r\n" . $f['data'] . "\r\n";
            $body .= '--' . $b . "--\r\n";
            $headers = ['Content-Type: multipart/form-data; boundary=' . $b, 'Expect:'];
        }
        return self::answer($this->fetch($url, ['method' => 'POST', 'headers' => $headers, 'body' => $body]));
    }

    /** Antwort einordnen (nur feste Texte – nie etwas aus der Antwort oder die Adresse) */
    public static function answer(array $r): array {
        $code = (int)$r['code'];
        $h = (array)$r['headers'];
        $out = fn(string $st, string $text = '', float $wait = 0, bool $global = false) => ['st' => $st, 'text' => $text, 'warten' => (int)ceil($wait), 'global' => $global];
        if ($code >= 200 && $code < 300) {
            // Kontingent aufgebraucht: bis zum Ende des Fensters warten
            return $out('ok', '', ($h['x-ratelimit-remaining'] ?? '') === '0' ? min(3600.0, (float)($h['x-ratelimit-reset-after'] ?? 0)) : 0);
        }
        if ($code === 429) {
            $j = json_decode((string)$r['body'], true);
            $wait = max((float)($h['retry-after'] ?? 0), (float)(is_array($j) ? ($j['retry_after'] ?? 0) : 0), 1.0);
            return $out('bremse', 'Discord bremst – es wird später erneut versucht.', min(3600.0, $wait), !empty($h['x-ratelimit-global']) || (is_array($j) && !empty($j['global'])));
        }
        if ($code === 401 || $code === 404) return $out('weg', 'Discord kennt diesen Webhook nicht mehr – er ist jetzt ausgeschaltet.');
        if ($code === 413) return $out('gross', 'Für Discord zu groß.');
        if ($code === 0 && str_contains((string)($r['error'] ?? ''), 'Weiterleitung')) return $out('fehler', 'Discord hat umgeleitet – abgebrochen.');   // nie folgen
        // sicher nichts abgeschickt (Name, Verbindung, TLS): wiederholen ist gefahrlos
        if ($code === 0 && !empty($r['unsent'])) return $out('nicht', 'Discord ist gerade nicht erreichbar.');
        if ($code === 0 || $code >= 500) return $out('spaeter', 'Discord ist gerade nicht erreichbar.');
        return $out('fehler', 'Discord hat die Nachricht abgelehnt (Fehler ' . $code . ').');
    }
}

function mwh_ziel(): MwhZiel { return new MwhDiscord(); }
