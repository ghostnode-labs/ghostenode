<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia-Webhooks: Adapter „Telegram-Bot“ und „eigene HTTPS-Adresse“ (eigene Umsetzung, Schnittstelle MwhZiel in medien_webhook_ziel.php).
 * Beide Ziele sind ausschließlich SFW: Weder Telegram noch eine freie Adresse hat ein prüfbares Altersmerkmal.
 *
 * Telegram nach der öffentlichen Bot-API (https://core.telegram.org/bots/api – sendPhoto, sendAnimation, sendDocument, sendMediaGroup,
 * sendMessage, getChat; nur gelesen). Eigener Bot-Token je Ziel: Den Token des GhostBots kennt nur der Bot-Dienst (bot.env), nicht die Webseite.
 */

/** kanonische https-Anfrage ohne Weiterleitung; feste Grenzen */
function mwh_netz(string $url, array $o): array {
    return net_fetch($url, $o + ['schemes' => ['https'], 'ports' => [443], 'redirects' => 0, 'max' => 65536, 'timeout' => 60, 'connect' => 8,
        'agent' => 'GhostNode-Medien/1 (+https://ghostnode-labs.dev)']);
}

final class MwhTelegram implements MwhZiel {
    public const HOST = 'api.telegram.org';

    public function art(): string { return 'telegram'; }
    public function name(): string { return 'Telegram'; }

    /** Speicherwert bzw. geprüfte Eingabe → Ziel */
    private function ziel(string $token, string $chat, string $thema): ?array {
        if (!preg_match('/^\d{5,15}:[A-Za-z0-9_-]{30,64}$/D', $token) || !preg_match('/^(-?\d{5,20}|@[A-Za-z][A-Za-z0-9_]{3,31})$/D', $chat) || !preg_match('/^([1-9]\d{0,11})?$/D', $thema)) return null;
        return ['art' => 'telegram', 'token' => $token, 'chat' => str_starts_with($chat, '@') ? strtolower($chat) : $chat, 'thema' => $thema];
    }
    public function eingabe(array $in, ?array $alt): ?array {
        $token = trim((string)($in['token'] ?? '')); $chat = trim((string)($in['chat'] ?? '')); $thema = trim((string)($in['thema'] ?? ''));
        if ($token === '' && $chat === '' && $thema === '') return null;
        if ($alt !== null) { $token = $token !== '' ? $token : $alt['token']; if ($chat === '') { $chat = $alt['chat']; $thema = $thema !== '' ? $thema : $alt['thema']; } }
        return $this->ziel($token, $chat, $thema) ?? throw new NsfwError('Bitte Bot-Token (von @BotFather) und Chat-ID oder @Kanalname prüfen.');
    }
    public function laden(string $plain): ?array {
        $j = json_decode($plain, true);
        return is_array($j) ? $this->ziel((string)($j['token'] ?? ''), (string)($j['chat'] ?? ''), (string)($j['thema'] ?? '')) : null;
    }
    public function speichern(array $z): string { return (string)json_encode(['token' => $z['token'], 'chat' => $z['chat'], 'thema' => $z['thema']]); }
    public static function kennung(array $z): string { return $z['chat'] . '|' . $z['thema']; }
    public function grenzen(): array { return ['text' => 1024, 'spoiler' => true, 'takte' => [[3, 1], [60, 20]]]; }

    /** wie geht die Datei hinaus: photo (auch im Album), animation (GIF) oder document */
    private static function typ(array $f): string {
        if ($f['mime'] === 'image/gif') return 'animation';
        if ($f['mime'] === 'image/webp' && mwh_webp_anim($f['data'])) return 'document';
        $g = @getimagesizefromstring($f['data']);
        if (!$g || $g[0] < 1 || $g[1] < 1 || max($g[0], $g[1]) / min($g[0], $g[1]) > 20) return 'document';
        return 'photo';
    }
    public function passt(array $files, array $file): bool { return self::typ($files[0]) === 'photo' && self::typ($file) === 'photo'; }

    /** WebP/AVIF als JPEG (Telegram zeigt nur JPEG/PNG sicher als Foto); zu große Kanten verkleinern. Scheitert das: als Datei */
    private static function foto(array $f): array {
        $g = @getimagesizefromstring($f['data']);
        if (in_array($f['mime'], ['image/jpeg', 'image/png'], true) && $g && $g[0] + $g[1] <= 10000) return $f + ['typ' => 'photo'];
        $im = function_exists('imagecreatefromstring') ? @imagecreatefromstring($f['data']) : false;
        if (!$im) return $f + ['typ' => 'document'];
        foreach ([1.0, 0.7, 0.5] as $k) {
            $fit = min(1.0, 9000 / max(1, imagesx($im) + imagesy($im))) * $k;
            $w = max(1, (int)(imagesx($im) * $fit)); $h = max(1, (int)(imagesy($im) * $fit));
            $to = imagecreatetruecolor($w, $h);
            imagefill($to, 0, 0, imagecolorallocate($to, 255, 255, 255));
            imagecopyresampled($to, $im, 0, 0, 0, 0, $w, $h, imagesx($im), imagesy($im));
            ob_start(); imagejpeg($to, null, 90); $d = (string)ob_get_clean();
            if ($d !== '' && strlen($d) <= 10485760) return ['name' => preg_replace('/\.[a-z0-9]+$/i', '', $f['name']) . '.jpg', 'mime' => 'image/jpeg', 'data' => $d, 'typ' => 'photo'];
        }
        return $f + ['typ' => 'document'];
    }

    public function nachricht(string $text, array $quellen, string $absender, bool $spoiler, array &$files): array {
        foreach ($files as &$f) {
            $t = self::typ($f);
            $f = $t === 'photo' ? self::foto($f) : $f + ['typ' => $t];
        }
        unset($f);
        return ['caption' => mwh_mit_quellen($text, $quellen, 1024), 'spoiler' => $spoiler];
    }

    private function ruf(array $z, string $methode, array $o): array {
        return mwh_netz('https://' . self::HOST . '/bot' . $z['token'] . '/' . $methode, $o + ['host_ok' => fn(string $h): bool => $h === self::HOST]);
    }

    public function info(array $z): array {
        $r = $this->ruf($z, 'getChat', ['method' => 'POST', 'headers' => ['Content-Type: application/json'], 'body' => (string)json_encode(['chat_id' => $z['chat']])]);
        $st = in_array((int)$r['code'], [400, 401, 403, 404], true) ? 'weg' : ((int)$r['code'] === 200 ? 'ok' : 'unklar');
        return ['st' => $st, 'channel' => '', 'guild' => '', 'maske' => '…' . substr($z['chat'], -4)];
    }

    public function send(array $z, array $payload, array $files): array {
        $base = ['chat_id' => $z['chat']] + ($z['thema'] !== '' ? ['message_thread_id' => $z['thema']] : []);
        $caption = (string)($payload['caption'] ?? ($payload['text'] ?? ''));
        $spoiler = !empty($payload['spoiler']);
        if (!$files) {
            return self::answer($this->ruf($z, 'sendMessage', ['method' => 'POST', 'headers' => ['Content-Type: application/json'], 'body' => (string)json_encode($base + ['text' => $caption], JSON_UNESCAPED_UNICODE)]), 0);
        }
        foreach ($files as $f) if ($spoiler && ($f['typ'] ?? '') === 'document') return mwh_erg('fehler', 'Als Spoiler geht diese Datei bei Telegram nicht.');
        $b = 'gn' . bin2hex(random_bytes(16));
        $body = '';
        foreach ($base as $k => $v) $body .= mwh_teil($b, $k, (string)$v);
        if (count($files) === 1) {
            $f = $files[0]; $typ = $f['typ'] ?? 'document';
            $methode = ['photo' => 'sendPhoto', 'animation' => 'sendAnimation', 'document' => 'sendDocument'][$typ];
            if ($caption !== '') $body .= mwh_teil($b, 'caption', $caption);
            if ($spoiler) $body .= mwh_teil($b, 'has_spoiler', 'true');
            $body .= mwh_teil($b, $typ, $f['data'], $f['name'], $f['mime']);
        } else {
            $methode = 'sendMediaGroup';
            $media = [];
            foreach (array_values($files) as $i => $f) $media[] = ['type' => 'photo', 'media' => 'attach://f' . $i] + ($i === 0 && $caption !== '' ? ['caption' => $caption] : []) + ($spoiler ? ['has_spoiler' => true] : []);
            $body .= mwh_teil($b, 'media', (string)json_encode($media, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            foreach (array_values($files) as $i => $f) $body .= mwh_teil($b, 'f' . $i, $f['data'], $f['name'], $f['mime']);
        }
        $body .= '--' . $b . "--\r\n";
        return self::answer($this->ruf($z, $methode, ['method' => 'POST', 'headers' => ['Content-Type: multipart/form-data; boundary=' . $b, 'Expect:'], 'body' => $body]), count($files));
    }

    /** Antwort einordnen; aus ihr wird nur die Wartezeit gelesen bzw. „Chat unbekannt“ erkannt, nie Text übernommen */
    public static function answer(array $r, int $anzahl): array {
        $code = (int)$r['code'];
        $j = json_decode((string)($r['body'] ?? ''), true);
        if ($code === 200 && !empty($j['ok'])) return mwh_erg('ok');
        if ($code === 429) return mwh_erg('bremse', 'Telegram bremst – es wird später erneut versucht.', min(3600.0, max(1.0, (float)($j['parameters']['retry_after'] ?? 30))));
        $weg = 'Telegram: Bot oder Chat nicht mehr erreichbar – das Ziel ist jetzt ausgeschaltet.';
        if ($code === 401 || $code === 403 || $code === 404) return mwh_erg('weg', $weg);
        if ($code === 400 && stripos((string)($j['description'] ?? ''), 'chat not found') !== false) return mwh_erg('weg', $weg);
        // ein Album wird als Ganzes abgelehnt: dann jedes Bild einzeln (sicher nichts angekommen)
        if ($code === 413 || ($code === 400 && $anzahl > 1)) return mwh_erg('gross', 'Für Telegram zu groß oder nicht annehmbar.');
        if ($code === 0 && str_contains((string)($r['error'] ?? ''), 'Weiterleitung')) return mwh_erg('fehler', 'Telegram hat umgeleitet – abgebrochen.');
        if ($code === 0 && !empty($r['unsent'])) return mwh_erg('nicht', 'Telegram ist gerade nicht erreichbar.');
        if ($code === 0 || $code >= 500 || $code === 200) return mwh_erg('spaeter', 'Telegram ist gerade nicht erreichbar.');
        return mwh_erg('fehler', 'Telegram hat die Nachricht abgelehnt (Fehler ' . $code . ').');
    }

    public function test(array $z, string $absender): array { return $this->send($z, ['text' => 'Testnachricht von GhostMedia.'], []); }
}

// ---------------------------------------------------------------- eigene Adresse

/** Namen der eigenen Dienste (Webseite, GhostChat und alles darunter) */
function mwh_eigene_namen(): array {
    require_once __DIR__ . '/me.php';
    require_once __DIR__ . '/matrix.php';
    $out = ['ghostnode-labs.dev', strtolower((string)parse_url(me_site(), PHP_URL_HOST)), mx_host(), strtolower((string)setting('matrix_server_name', ''))];
    $out[] = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['SERVER_NAME'] ?? '')));
    return array_values(array_unique(array_filter($out, fn($h) => str_contains($h, '.') && !filter_var($h, FILTER_VALIDATE_IP))));
}
function mwh_eigener_name(string $host): bool {
    $host = rtrim(strtolower($host), '.');
    foreach (mwh_eigene_namen() as $n) if ($host === $n || str_ends_with($host, '.' . $n)) return true;
    return false;
}
/** Adressen dieses Servers (Netzwerkkarten, SERVER_ADDR und wohin die eigenen Namen zeigen) */
function mwh_eigene_ips(): array {
    static $seen = [];
    $key = implode(',', mwh_eigene_namen()) . '|' . ($_SERVER['SERVER_ADDR'] ?? '') . '|' . (isset($GLOBALS['__net_resolve']) ? spl_object_id($GLOBALS['__net_resolve']) : 0);
    if (isset($seen[$key])) return $seen[$key];
    $ips = [(string)($_SERVER['SERVER_ADDR'] ?? '')];
    foreach ((array)(function_exists('net_get_interfaces') ? @net_get_interfaces() : []) as $if)
        foreach ((array)($if['unicast'] ?? []) as $a) if (!empty($a['address'])) $ips[] = (string)$a['address'];
    foreach (mwh_eigene_namen() as $n) $ips = array_merge($ips, net_resolve($n));
    $bin = [];
    foreach ($ips as $ip) if (($b = @inet_pton((string)$ip)) !== false) $bin[] = $b;
    return $seen[$key] = array_values(array_unique($bin));
}

final class MwhWeb implements MwhZiel {
    private const NEIN = 'Diese Adresse ist nicht erlaubt (nur öffentliche https-Adressen mit Namen, Port 443, nicht auf GhostNode selbst).';

    public function art(): string { return 'web'; }
    public function name(): string { return 'Eigene Adresse'; }

    /** Form prüfen (ohne Netz): https, Port 443, Rechnername (nie IP-Zahlen), keine Zugangsdaten, nie ein eigener Name */
    private static function form(string $url): bool {
        if (strlen($url) > 500 || !preg_match('#^https://[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\.[a-z][a-z0-9-]*[a-z0-9](:443)?(/[^\s\#"<>\\\\]*)?$#iD', $url)) return false;
        return !mwh_eigener_name((string)parse_url($url, PHP_URL_HOST));
    }
    private static function optionen(): array {
        $eigene = mwh_eigene_ips();
        return ['schemes' => ['https'], 'ports' => [443], 'host_ok' => fn(string $h): bool => !filter_var($h, FILTER_VALIDATE_IP) && !mwh_eigener_name($h),
            'ip_ok' => fn(string $ip): bool => !in_array(@inet_pton($ip), $eigene, true)];
    }
    /** Adresse JETZT erlaubt (mit Namensauflösung)? */
    private static function erlaubt(string $url): bool { return self::form($url) && net_url_ok($url, self::optionen()); }

    public function eingabe(array $in, ?array $alt): ?array {
        $url = trim((string)($in['url'] ?? '')); $geheim = trim((string)($in['geheim'] ?? '')); $ohne = !empty($in['ohne_sig']);
        if ($url === '' && $geheim === '' && !$ohne) return null;
        if ($geheim !== '' && !preg_match('/^[\x21-\x7e]{16,200}$/D', $geheim)) throw new NsfwError('Das Signatur-Schlüssel braucht 16 bis 200 Zeichen ohne Leerzeichen.');
        if ($url === '') { if ($alt === null) return null; $url = $alt['url']; }
        elseif (!self::erlaubt($url)) throw new NsfwError(self::NEIN);
        return ['art' => 'web', 'url' => $url, 'geheim' => $ohne ? '' : ($geheim !== '' ? $geheim : (string)($alt['geheim'] ?? ''))];
    }
    public function laden(string $plain): ?array {
        $j = json_decode($plain, true);
        return is_array($j) && is_string($j['url'] ?? null) && $j['url'] !== '' ? ['art' => 'web', 'url' => $j['url'], 'geheim' => (string)($j['geheim'] ?? '')] : null;
    }
    public function speichern(array $z): string { return (string)json_encode(['url' => $z['url'], 'geheim' => $z['geheim']], JSON_UNESCAPED_SLASHES); }
    public static function kennung(array $z): string { return $z['url']; }
    public function info(array $z): array {
        return ['st' => 'ok', 'channel' => '', 'guild' => '', 'maske' => '…' . substr((string)parse_url($z['url'], PHP_URL_HOST), -12)];
    }
    public function grenzen(): array { return ['text' => 1500, 'spoiler' => true, 'takte' => [[5, 5], [60, 30]]]; }
    public function passt(array $files, array $file): bool { return true; }

    public function nachricht(string $text, array $quellen, string $absender, bool $spoiler, array &$files): array {
        return ['v' => 1, 'typ' => 'bilder', 'text' => $text, 'quellen' => array_map(fn($s) => str_replace(['<', '>'], '', $s), $quellen), 'absender' => $absender, 'spoiler' => $spoiler];
    }

    public function send(array $z, array $payload, array $files): array {
        // vor dem Senden frisch auflösen: interne oder eigene Adresse ist endgültig, ein nicht auflösbarer Name nur vorübergehend
        $weg = 'Die Adresse ist nicht (mehr) erlaubt – nicht gesendet.';
        if (!self::form($z['url'])) return mwh_erg('fehler', $weg);
        try { net_target($z['url'], self::optionen()); }
        catch (NetGuardError $e) { return $e->getMessage() === 'Host nicht auflösbar.' ? mwh_erg('nicht', 'Das Ziel ist gerade nicht erreichbar.') : mwh_erg('fehler', $weg); }
        $b = 'gn' . bin2hex(random_bytes(16));
        $payload['bilder'] = [];
        foreach (array_values($files) as $i => $f) $payload['bilder'][] = ['feld' => 'files[' . $i . ']', 'name' => $f['name'], 'typ' => $f['mime'], 'bytes' => strlen($f['data']), 'sha256' => hash('sha256', $f['data'])];
        $body = mwh_teil($b, 'payload_json', (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '', 'application/json');
        foreach (array_values($files) as $i => $f) $body .= mwh_teil($b, 'files[' . $i . ']', $f['data'], $f['name'], $f['mime']);
        $body .= '--' . $b . "--\r\n";
        $headers = ['Content-Type: multipart/form-data; boundary=' . $b, 'Expect:'];
        if ($z['geheim'] !== '') {
            $t = (string)mwh_now();
            $headers[] = 'X-GhostNode-Zeit: ' . $t;
            $headers[] = 'X-GhostNode-Signatur: v1=' . hash_hmac('sha256', $t . '.' . $body, $z['geheim']);
        }
        $r = mwh_netz($z['url'], self::optionen() + ['method' => 'POST', 'headers' => $headers, 'body' => $body, 'timeout' => 45]);
        return self::answer($r);
    }

    /** nur der Status zählt – der Antworttext wird nie gelesen oder angezeigt */
    public static function answer(array $r): array {
        $code = (int)$r['code'];
        if ($code >= 200 && $code < 300) return mwh_erg('ok');
        if ($code === 429) return mwh_erg('bremse', 'Das Ziel bremst – es wird später erneut versucht.', min(3600.0, max(1.0, (float)($r['headers']['retry-after'] ?? 30))));
        if ($code === 404 || $code === 410) return mwh_erg('weg', 'Die Adresse gibt es nicht mehr – das Ziel ist jetzt ausgeschaltet.');
        if ($code === 413) return mwh_erg('gross', 'Für das Ziel zu groß.');
        // nie folgen: net_fetch meldet eine nicht verfolgte Weiterleitung als Fehler ohne Status
        if (($code >= 300 && $code < 400) || ($code === 0 && str_contains((string)($r['error'] ?? ''), 'Weiterleitung'))) return mwh_erg('fehler', 'Das Ziel hat umgeleitet – abgebrochen.');
        if ($code === 0 && !empty($r['unsent'])) return mwh_erg('nicht', 'Das Ziel ist gerade nicht erreichbar.');
        if ($code === 0 || $code >= 500) return mwh_erg('spaeter', 'Das Ziel ist gerade nicht erreichbar.');
        return mwh_erg('fehler', 'Das Ziel hat die Nachricht abgelehnt (Fehler ' . $code . ').');
    }

    public function test(array $z, string $absender): array {
        return $this->send($z, ['v' => 1, 'typ' => 'test', 'text' => 'Testnachricht von GhostMedia.', 'quellen' => [], 'absender' => $absender, 'spoiler' => false], []);
    }
}
