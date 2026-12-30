<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien-Quelle „Telegram“ (Besitzerin, Grauzone): Bilder und Videos aus ausgewählten Kanälen/Gruppen ihres eigenen Telegram-Kontos – nur lesen.
 * Die Verbindung zu Telegram hat NUR der eigene Dienst (server/tgmedien/, `ghostnode medien-telegram`); die Webseite spricht mit ihm über einen
 * Unix-Socket und kennt weder Zugang noch Sitzung. Welche Kanäle es gibt und ihre Stufe (sfw/18) legt die Konsole fest; der Dienst prüft die
 * Kennungen selbst.
 *
 * Sichtbar nur mit dem Einzelrecht medien.telegram (Besitzerin automatisch, andere nur einzeln durch sie, nie Rolle, nie „Ansicht als Rolle“).
 * „18“-Kanäle nur im NSFW-Modus hinter dem vollen Tor. Minderjährigenschutz (mbx_blocked) auf Kanalname, Beschriftung, Hashtags, Dateiname – immer.
 * Nichts wird gespeichert; kein Teil davon gehört in Suche, Feeds, Webhooks, Export, APIs, Connector oder Apps.
 * Test-Haken: $GLOBALS['__mtg_socket'] (wie die Haken der anderen Quellen; aus einer Anfrage nicht setzbar).
 */
require_once __DIR__ . '/medien.php';
require_once __DIR__ . '/age18acc.php';
require_once __DIR__ . '/medien_box.php';   // mbx_blocked: Namensprüfung mit Homoglyphen
require_once __DIR__ . '/nsfwsocial.php';
require_once __DIR__ . '/nexusacct.php';    // nx_panic_on

const MTG_PERM = 'medien.telegram';
const MTG_ID = 'tg';                       // nur an Berechtigte ausgegeben; die öffentlichen Skripte kennen ihn nicht
const MTG_SOCKET = '/run/ghostnode-tgmedien/api.sock';
const MTG_WARTEN = 15;                      // Sekunden je Anfrage an den Dienst (Listen, Angaben, Vorschaubilder)
const MTG_STROM_WARTEN = 20;                // Dateien: so lange ohne neue Daten (der Dienst bricht nach 12 s ab)
/** so viele Abrufe gleichzeitig je Webseite (jeder hält einen PHP-Prozess, Pool 24): kurz = Listen/Vorschauen, lang = Dateien */
const MTG_PLAETZE = ['kurz' => 6, 'lang' => 3];
const MTG_MIME = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'video/mp4', 'video/webm'];

// ---------------------------------------------------------------- Tor

/** Recht (die Besitzerin hat es immer) */
function mtg_has_perm(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
    return acc18_is_real_owner($u) || in_array(MTG_PERM, (array)($u['permissions'] ?? []), true);
}

/**
 * Was darf diese Person JETZT sehen? '' = nichts (die Quelle gibt es dann nicht), 'sfw' = nur „sfw“-Kanäle, 'all' = auch „18“.
 * „all“ nur im NSFW-Modus mit vollem Tor (angemeldet, nsfw.browse, Verified 18+, NSFW an, kein Not-Aus/Ein-Klick-Privat/Auszeit).
 * Not-Aus schließt für alle außer der Besitzerin auch den SFW-Teil. Jede Anfrage neu; jeder Fehler = ''.
 */
function mtg_scope(?array $u, array $G): string {
    try {
        if (!mtg_has_perm($u) || (int)($G['uid'] ?? 0) !== (int)$u['id']) return '';
        if (($G['mode'] ?? '') === 'nsfw') return v18_allowed($u) ? 'all' : '';
        return nx_panic_on() && !acc18_is_real_owner($u) ? '' : 'sfw';
    } catch (Throwable $e) { error_log('mtg_scope: ' . get_class($e)); return ''; }
}

// ---------------------------------------------------------------- Dienst

/** Platz unter den gleichzeitigen Abrufen (Sperrdatei, frei beim Schließen) oder null. $warte: so lange darauf warten. */
function mtg_ticket(string $art, float $warte = 0) {
    $d = DATA_DIR . '/medien-tg';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    $ende = microtime(true) + $warte;
    do {
        for ($i = 0; $i < MTG_PLAETZE[$art]; $i++) {
            $h = @fopen($d . '/' . $art . '-' . $i . '.lock', 'c');
            if ($h && flock($h, LOCK_EX | LOCK_NB)) return $h;
            if ($h) fclose($h);
        }
        if (microtime(true) >= $ende) return null;
        usleep(100000);
    } while (true);
}

function mtg_socket(): string { return (string)($GLOBALS['__mtg_socket'] ?? MTG_SOCKET); }
/** Ist der Dienst eingerichtet und eingeschaltet? (ohne ihn steht die Quelle nirgends) */
function mtg_available(): bool { clearstatcache(true, mtg_socket()); return @filetype(mtg_socket()) === 'socket'; }

/** Eine Anfrage an den Dienst → [Status, Köpfe (klein), Strom mit dem Rumpf] oder null. Pfad nur aus geprüften Teilen. */
function mtg_open(string $method, string $path, string $range = '', int $warten = MTG_WARTEN): ?array {
    if (preg_match('/[\x00-\x20]/', $path)) return null;
    $fp = @stream_socket_client('unix://' . mtg_socket(), $no, $err, 5);
    if (!$fp) return null;
    stream_set_timeout($fp, $warten);
    $req = $method . ' ' . $path . " HTTP/1.1\r\n" . ($range !== '' && preg_match('/^bytes=[0-9]{0,18}-[0-9]{0,18}$/D', $range) ? "Range: $range\r\n" : '') . "\r\n";
    if (@fwrite($fp, $req) !== strlen($req)) { fclose($fp); return null; }
    $line = fgets($fp, 200);
    if (!is_string($line) || !preg_match('/^HTTP\/1\.1 (\d{3}) /', $line, $m)) { fclose($fp); return null; }
    $head = [];
    for ($i = 0; $i < 20; $i++) {
        $l = fgets($fp, 500);
        if ($l === false || rtrim($l, "\r\n") === '') break;
        [$k, $v] = array_pad(explode(':', $l, 2), 2, '');
        $head[strtolower(trim($k))] = trim($v);
    }
    return [(int)$m[1], $head, $fp];
}

/** Verständliche Meldung (bekommen nur Berechtigte zu sehen) */
function mtg_message(string $code, int $sec): string {
    return match ($code) {
        'sitzung' => 'Die Telegram-Sitzung ist abgelaufen – auf dem Server neu anmelden: ghostnode medien-telegram login',
        'warte' => 'Telegram verlangt eine Pause – in ' . mtg_dauer($sec) . ' wieder probieren.',
        'zuviel' => 'Zu viele Abrufe in kurzer Zeit – in ' . mtg_dauer($sec) . ' wieder probieren.',
        'nichts' => 'Nicht gefunden.',
        default => 'Der Telegram-Dienst antwortet gerade nicht.',
    };
}
function mtg_dauer(int $s): string { return $s < 120 ? max(1, $s) . ' Sekunden' : (int)ceil($s / 60) . ' Minuten'; }

/** GET mit JSON-Antwort; Fehler als NsfwError mit Meldung */
function mtg_json(string $path): array {
    $r = mtg_open('GET', $path);
    if ($r === null) throw new NsfwError(mtg_message('netz', 0));
    [$status, , $fp] = $r;
    $body = stream_get_contents($fp, 4 * 1048576);
    fclose($fp);
    $j = json_decode((string)$body, true);
    if (!is_array($j)) throw new NsfwError(mtg_message('netz', 0));
    if ($status !== 200) throw new NsfwError(mtg_message((string)($j['fehler'] ?? ''), (int)($j['sekunden'] ?? 0)));
    return $j;
}

// ---------------------------------------------------------------- Prüfung

/** nur diese Quelle (fremde Kanäle): „is/ist 10–17“ auch ohne Personenwort, vor Textende, Satzzeichen, Zeilenumbruch oder and/und/but/aber */
const MTG_AGE_BARE = '/(?<![\p{L}\p{N}])(?:is|ist)[\s_\-]+1[0-7](?![\p{N}]|[.,:]\p{N}|[ \t]*%)(?=[ \t]*(?:$|\R|\p{P}|\||(?:and|und|but|aber)(?!\p{L})))/iu';
/** nur diese Quelle: „f10“–„f17“ als eigenes Wort auch ohne Zusatz (in der gemeinsamen Liste nur mit „dm“, „pics“ …) */
const MTG_AGE_F = '/(?<![\p{L}\p{N}#\-])f1[0-7](?![\p{L}\p{N}])/iu';
function mtg_bare_age(string $t): bool {
    if (class_exists('Normalizer') && is_string($n = Normalizer::normalize($t, Normalizer::FORM_KC))) $t = $n;
    $t = (string)preg_replace('/\p{Cf}+/u', '', $t);
    return preg_match(MTG_AGE_BARE, $t) !== 0 || preg_match(MTG_AGE_F, $t) !== 0;   // Treffer oder nicht prüfbar
}

/** Minderjährigenschutz für jeden Text dieser Quelle: ganz und jeder Hashtag für sich. Im Zweifel gesperrt – auch für die Besitzerin. */
function mtg_blocked(string ...$texte): bool {
    foreach ($texte as $t) {
        if ($t === '') continue;
        if (!mb_check_encoding($t, 'UTF-8') || mbx_blocked($t) || strip_text_blocked($t) || mtg_bare_age($t)) return true;
        if (preg_match_all('/#([\p{L}\p{M}\p{N}_]+)/u', $t, $m)) foreach ($m[1] as $tag) if (mbx_blocked($tag)) return true;
    }
    return false;
}
/** alles, was zu einem Beitrag gehört (Kanalname, Beschriftung des ganzen Albums, Dateinamen) */
function mtg_post_blocked(array $b, string $titel): bool {
    $texte = array_values(array_filter((array)($b['pruef'] ?? []), 'is_string'));
    return mtg_blocked($titel, (string)($b['kanal'] ?? ''), (string)($b['name'] ?? ''), (string)($b['text'] ?? ''), ...$texte);
}

/** ausgewählte, unbedenklich benannte Kanäle: [['id','titel','stufe']] */
function mtg_channels(string $scope): array {
    if ($scope !== 'sfw' && $scope !== 'all') return [];
    $out = [];
    foreach ((array)(mtg_json('/v1/kanaele?umfang=' . $scope)['kanaele'] ?? []) as $k) {
        $id = (string)($k['id'] ?? ''); $stufe = (string)($k['stufe'] ?? '');
        // doppelt gesichert: die Stufe prüft der Dienst
        if (!preg_match('/^[cg][0-9]{1,19}$/D', $id) || ($stufe !== 'sfw' && ($stufe !== '18' || $scope !== 'all')) || mtg_blocked((string)($k['titel'] ?? ''))) continue;
        $out[] = ['id' => $id, 'titel' => (string)($k['titel'] ?? ''), 'stufe' => $stufe];
    }
    return $out;
}

// ---------------------------------------------------------------- Galerie

/** Quelle für die Galerie – null = steht nirgends (kein Recht, Tor zu oder Dienst aus) */
function mtg_source(?array $u, array $G): ?array {
    $scope = mtg_scope($u, $G);
    if ($scope === '' || !mtg_available()) return null;
    $lists = [];
    try { foreach (mtg_channels($scope) as $k) $lists[] = ['id' => $k['id'], 'name' => $k['titel'] . ($k['stufe'] === '18' ? ' (18+)' : '')]; }
    catch (NsfwError $e) { /* Meldung kommt beim Öffnen */ }
    return ['name' => 'Telegram', 'icon' => '', 'hint' => 'Deine ausgewählten Kanäle und Gruppen – nur lesen. Das Suchfeld filtert die geladenen Beiträge.',
        'priv' => true, 'lists' => $lists, 'listlabel' => 'Kanal', 'nsfw' => true, 'sfw' => true, 'fmt' => 'priv', 'auto' => false, 'cats' => null,
        'needs_key' => false, 'user' => '', 'has_key' => false, 'img' => quellbild_url(MTG_ID)];
}

/** Ein Beitrag im Format der Galerie */
function mtg_gallery_post(array $b, string $cid, string $titel, string $stufe): ?array {
    $nr = (int)($b['id'] ?? 0);
    $mime = (string)($b['mime'] ?? '');
    if ($nr < 1 || !in_array($mime, MTG_MIME, true)) return null;
    $id = $cid . '_' . $nr;
    $u = 'medien.php?tg=' . $id;
    $video = str_starts_with($mime, 'video/');
    $v = $u . '&k=v';
    $t = !empty($b['vorschau']) ? $u . '&k=t' : ($video ? 'assets/img/box-video.svg' : $v);
    return ['key' => MTG_ID . ':' . $id, 'provider' => MTG_ID, 'id' => $id, 'url' => $v, 'sample' => $video ? $t : $v, 'preview' => $t,
        'v_url' => $v, 'v_sample' => $video ? $t : $v, 'v_preview' => $t, 'x_url' => $v, 'x_sample' => $video ? $t : $v, 'x_preview' => $t,
        'ext' => (string)($b['art'] ?? '') === 'gif' ? 'gif' : substr($mime, 6), 'video' => $video, 'w' => (int)($b['w'] ?? 0), 'h' => (int)($b['h'] ?? 0),
        'rating' => $stufe === '18' ? 'e' : 's', 'score' => 0, 'favs' => 0, 'tags' => [], 'artists' => [], 'sources' => [], 'page' => '', 'priv' => true,
        'title' => mb_substr((string)($b['text'] ?? ''), 0, 1000), 'folder' => $titel, 'size' => (int)($b['size'] ?? 0),
        'at' => gmdate('Y-m-d', (int)($b['zeit'] ?? 0)), 'fav' => false];
}

/** Antwort auf act=search&provider=tg oder null (wie unbekannte Quelle). „folder“ = Kanal, „cursor“ = ab hier weiter. */
function mtg_search_api(?array $u, array $G, array $in): ?array {
    $scope = mtg_scope($u, $G);
    if ($scope === '' || !mtg_available()) return null;
    $platz = mtg_ticket('kurz', 3);
    if ($platz === null) throw new NsfwError(mtg_message('zuviel', 5));
    $lists = mtg_channels($scope);
    $out = ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => '', 'why' => []];
    if (!$lists) return $out + ['empty' => 'Keine Kanäle ausgewählt – auf dem Server: ghostnode medien-telegram kanaele'];
    $want = (string)($in['folder'] ?? '');
    $k = $lists[0];
    if ($want !== '') {
        $k = null;
        foreach ($lists as $x) if ($x['id'] === $want) $k = $x;
        if ($k === null) throw new NsfwError(mtg_message('nichts', 0));
    }
    $cursor = (string)($in['cursor'] ?? '');
    $j = mtg_json('/v1/kanaele/' . $k['id'] . '/beitraege?umfang=' . $scope . '&anzahl=40' . (preg_match('/^[1-9][0-9]{0,9}$/D', $cursor) ? '&vor=' . $cursor : ''));
    $words = array_slice(preg_split('/\s+/u', mbx_lower(mb_substr(trim((string)($in['q'] ?? '')), 0, 200))) ?: [], 0, 8);
    $own = ($G['mode'] ?? '') === 'nsfw' ? nsfw_user_blacklist_active() : [];
    foreach ((array)($j['beitraege'] ?? []) as $b) {
        if (!is_array($b)) continue;
        $text = (string)($b['text'] ?? ''); $name = (string)($b['name'] ?? '');
        if (mtg_post_blocked($b, $k['titel']) || ($own && nsfw_social_blocked([$k['titel'] . ' ' . $text . ' ' . $name], [], [], $own))) { $out['hidden']++; continue; }
        $hay = mbx_lower($text . "\n" . $name);
        foreach ($words as $w) {
            $neg = strlen($w) > 1 && $w[0] === '-';
            if ($w !== '' && str_contains($hay, $neg ? substr($w, 1) : $w) === $neg) continue 2;
        }
        if ($p = mtg_gallery_post($b, $k['id'], $k['titel'], $k['stufe'])) $out['posts'][] = $p;
    }
    $next = (int)($j['weiter'] ?? 0);
    $out['more'] = $next > 0;
    $out['cursor'] = $next > 0 ? (string)$next : '';
    return $out;
}

// ---------------------------------------------------------------- Ausliefern (medien.php?tg=…)

/** gilt alles noch? (während eines langen Abrufs) */
function mtg_still_may(int $uid, string $scope): bool {
    ma_refresh();
    $u = user_load($uid);
    if ($u === null || empty($u['active'])) return false;
    $now = mtg_scope($u, medien_gate($u));
    return $scope === 'sfw' ? $now !== '' : $now === 'all';
}

/** Vorschau oder Datei durchreichen. Kein Zwischenspeicher auf der Platte. $send: false = nur Status/Köpfe zurückgeben (Tests). */
function mtg_serve(?array $u, array $G, string $ref, string $k, string $range = '', bool $probe = false): array {
    $head = ['Cache-Control: private, no-store', 'X-Content-Type-Options: nosniff', "Content-Security-Policy: default-src 'none'; sandbox",
        'Cross-Origin-Resource-Policy: same-origin', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, noimageindex'];
    $out = fn(int $st, array $h = [], $fp = null, int $len = 0) => ['status' => $st, 'headers' => array_merge($head, $h), 'fp' => $fp, 'len' => $len, 'scope' => ''];
    $scope = mtg_scope($u, $G);
    if ($scope === '' || !preg_match('/^([cg][0-9]{1,19})_([1-9][0-9]{0,9})$/D', $ref, $m) || !in_array($k, ['t', 'v'], true)) return $out(404);
    $base = '/v1/kanaele/' . $m[1];
    $platz = mtg_ticket($k === 'v' ? 'lang' : 'kurz');   // gilt bis zum Ende der Auslieferung (steckt im Ergebnis)
    if ($platz === null) return $out(503, ['Retry-After: 2']);
    try {
        $channel = null;
        foreach (mtg_channels($scope) as $x) if ($x['id'] === $m[1]) $channel = $x;
        if ($channel === null) return $out(404);
        $info = mtg_json($base . '/beitrag/' . $m[2] . '?umfang=' . $scope);
    } catch (NsfwError $e) { return $out($e->getMessage() === mtg_message('nichts', 0) ? 404 : 503, ['Retry-After: 30']); }
    if (mtg_post_blocked($info, $channel['titel']) || mtg_blocked((string)($info['titel'] ?? ''))) return $out(404);
    $r = mtg_open($probe ? 'HEAD' : 'GET', $base . ($k === 't' ? '/vorschau/' : '/datei/') . $m[2] . '?umfang=' . $scope, $k === 'v' ? $range : '', $k === 'v' ? MTG_STROM_WARTEN : MTG_WARTEN);
    if ($r === null) return $out(503, ['Retry-After: 30']);
    [$status, $h, $fp] = $r;
    $mime = (string)($h['content-type'] ?? '');
    if (!in_array($status, [200, 206], true) || !in_array($mime, MTG_MIME, true)) {
        fclose($fp);
        if ($status === 416) return $out(416, preg_match('#^bytes \*/\d+$#D', $h['content-range'] ?? '') ? ['Content-Range: ' . $h['content-range']] : []);
        return $status === 429 ? $out(429, ['Retry-After: 30']) : $out($status === 404 ? 404 : 503);
    }
    $len = max(0, (int)($h['content-length'] ?? 0));
    $add = ['Content-Type: ' . $mime, 'Content-Length: ' . $len, 'Content-Disposition: inline'];
    if ($k === 'v') $add[] = 'Accept-Ranges: bytes';
    if ($status === 206 && preg_match('#^bytes \d+-\d+/\d+$#D', $h['content-range'] ?? '')) $add[] = 'Content-Range: ' . $h['content-range'];
    return ['scope' => $scope, 'platz' => $platz] + $out($status, $add, $fp, $len);
}

function mtg_emit(array $res, bool $body = true, ?callable $still = null): void {
    header_remove('Expires');
    header_remove('Pragma');
    $fp = $res['fp'];
    if ($fp && $still !== null && !$still()) {   // während des Wartens entzogen, umgestuft, Not-Aus: nichts, auch keine Köpfe
        fclose($fp);
        http_response_code(404);
        header('Cache-Control: no-store');
        return;
    }
    http_response_code($res['status']);
    foreach ($res['headers'] as $h) header($h);
    if (!$fp) return;
    $left = $body ? $res['len'] : 0;
    $next = microtime(true) + 2;
    while ($left > 0 && !feof($fp) && !connection_aborted()) {
        if ($still !== null && microtime(true) >= $next) { if (!$still()) break; $next = microtime(true) + 2; }
        $d = fread($fp, (int)min(262144, $left));
        if ($d === false || $d === '') break;
        echo $d;
        $left -= strlen($d);
        if (ob_get_level()) @ob_flush();
        flush();
    }
    fclose($fp);
}
